/**
 * Renewal Plan plugin for GLPI - MIT License, see LICENSE file.
 *
 * Served as a static file (add_javascript hook) instead of inline scripts,
 * so it complies with GLPI's Content Security Policy on every GLPI 11.0.x.
 * Listeners are delegated: the setup tab is loaded by AJAX after this runs.
 */

/* global $, glpi_toast_error */

// Error message as a GLPI toast (alert if not available)
const showRenewalplanError = (message) => {
    if (typeof glpi_toast_error === 'function') {
        glpi_toast_error(message);
    } else {
        window.alert(message);
    }
};

// Setup tab: ask before deleting an area that still has computers
document.addEventListener('change', (event) => {
    const checkbox = event.target;
    if (!(checkbox instanceof HTMLInputElement) || !checkbox.dataset.renewalplanConfirm) {
        return;
    }
    if (checkbox.checked && !window.confirm(checkbox.dataset.renewalplanConfirm)) {
        checkbox.checked = false;
    }
});

// Renewal plan list: inline edit of area of use, type and purchase date
(() => {
    const showError = showRenewalplanError;

    // Back to the value the field had when the row was rendered
    const isCheckbox = (field) => field instanceof HTMLInputElement && field.type === 'checkbox';

    const valueOf = (field) => (isCheckbox(field) ? (field.checked ? '1' : '0') : field.value);

    const isUnchanged = (field) => {
        if (isCheckbox(field)) {
            return field.checked === field.defaultChecked;
        }
        if (field instanceof HTMLSelectElement) {
            return field.value === [...field.options].find((option) => option.defaultSelected)?.value;
        }
        return field.value === field.defaultValue;
    };

    const revert = (field) => {
        if (isCheckbox(field)) {
            field.checked = field.defaultChecked;
        } else if (field instanceof HTMLSelectElement) {
            for (const option of field.options) {
                option.selected = option.defaultSelected;
            }
            $(field).trigger('change.select2'); // refresh GLPI searchable dropdowns only
        } else {
            field.value = field.defaultValue;
        }
    };

    const setBusy = (row, busy) => {
        // Also guards against a second save: disabling a focused field fires focusout
        if (busy) {
            row.dataset.renewalplanBusy = '1';
        } else {
            delete row.dataset.renewalplanBusy;
        }
        row.style.opacity = busy ? '0.5' : '';
        row.querySelectorAll('[data-renewalplan-field]').forEach((el) => {
            el.disabled = busy;
        });
    };

    const save = (field) => {
        const row   = field.closest('tr[data-renewalplan-id]');
        const table = field.closest('[data-renewalplan-update-url]');
        if (!row || !table || row.dataset.renewalplanBusy) {
            return;
        }
        if (isUnchanged(field)) {
            return;
        }
        if (field.type === 'date' && !field.validity.valid) {
            revert(field); // incomplete or out of range date
            showError(table.dataset.renewalplanError);
            return;
        }

        setBusy(row, true);
        $.ajax({
            url: table.dataset.renewalplanUpdateUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                id: row.dataset.renewalplanId,
                field: field.dataset.renewalplanField,
                value: valueOf(field),
            },
        }).done((response) => {
            const countRenew = (delta) => {
                // Live "To renew" counter (the row is in the counted list)
                document.querySelectorAll('[data-renewalplan-renew-count]').forEach((counter) => {
                    counter.textContent = Math.max(0, parseInt(counter.textContent, 10) + delta);
                });
            };
            if (field.dataset.renewalplanField === 'review') {
                countRenew(field.checked ? 1 : -1);
            } else if (response.unmarked) {
                countRenew(-1); // new purchase date within the period: mark removed
            }
            if (!response.html) {
                row.remove(); // no longer in the plan
            } else {
                // jQuery runs the scripts of the row (GLPI dropdowns of user and location)
                $(row).replaceWith(response.html);
            }
            document.querySelectorAll('[data-renewalplan-stale]').forEach((el) => el.classList.remove('d-none'));
        }).fail((xhr) => {
            revert(field);
            setBusy(row, false);
            showError(xhr.responseJSON?.error || table.dataset.renewalplanError);
        });
    };

    const isField = (el) => el instanceof HTMLElement && el.dataset.renewalplanField !== undefined;

    // Selects: save on change. jQuery delegation, because GLPI searchable
    // dropdowns (select2) notify changes with jQuery events only.
    // Dates: browsers fire "change" while the year is being typed (0002,
    // 0020...), so save when leaving the field or on Enter.
    $(document).on('change', 'select[data-renewalplan-field], input[type="checkbox"][data-renewalplan-field]', (event) => {
        save(event.currentTarget);
    });

    // End of a review: remove every mark, then reload counters and list
    $(document).on('click', '[data-renewalplan-clear-reviews]', (event) => {
        const button = event.currentTarget;
        if (!window.confirm(button.dataset.renewalplanConfirmText)) {
            return;
        }
        button.disabled = true;
        $.ajax({
            url: button.dataset.renewalplanClearReviews,
            type: 'POST',
            dataType: 'json',
            data: {action: 'clear_reviews'},
        }).done(() => {
            window.location.reload();
        }).fail((xhr) => {
            button.disabled = false;
            showError(xhr.responseJSON?.error || button.dataset.renewalplanError);
        });
    });
    document.addEventListener('focusout', (event) => {
        if (isField(event.target) && event.target.type === 'date') {
            save(event.target);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && isField(event.target) && event.target.type === 'date') {
            event.preventDefault();
            event.target.blur(); // triggers focusout -> save
        }
    });

    document.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-renewalplan-reload]')) {
            event.preventDefault();
            window.location.reload();
        }
    });
})();

// Summaries tab: park by type / by area. Ticked lines are added up
// (remembered in the browser, one selection per box), and each box counts
// only the computers of the lines ticked in the other one (from the cells
// of the area x type matrix)
$(() => {
    const pane = document.querySelector('[data-renewalplan-cells]');
    const boxes = {};
    document.querySelectorAll('[data-renewalplan-group-summary]').forEach((box) => {
        boxes[box.dataset.renewalplanGroupSummary] = box; // 'type' or 'area', also the list filter
    });
    if (!pane || Object.keys(boxes).length === 0) {
        return;
    }
    let cells = [];
    try {
        cells = JSON.parse(pane.dataset.renewalplanCells || '[]'); // [area, type, total, expired, soon, renew]
    } catch (e) {
        cells = [];
    }
    const KEYS = ['total', 'expired', 'soon', 'renew'];
    const rowsOf  = (group) => (boxes[group] ? [...boxes[group].querySelectorAll('tr[data-renewalplan-group-id]')] : []);
    const pick    = (row) => row.querySelector('[data-renewalplan-group-pick]');
    const picked  = (group) => rowsOf(group).filter((row) => pick(row).checked);
    const otherOf = (group) => (group === 'type' ? 'area' : 'type');

    // Sums of the computers of one line, only in the ticked lines of the other box
    const lineSums = (group, id, otherIds) => {
        const sums = {total: 0, expired: 0, soon: 0, renew: 0};
        cells.forEach(([area, type, ...values]) => {
            const [own, other] = group === 'type' ? [type, area] : [area, type];
            if (String(own) !== id || (otherIds.length > 0 && !otherIds.includes(String(other)))) {
                return;
            }
            KEYS.forEach((key, index) => {
                sums[key] += values[index];
            });
        });
        return sums;
    };

    const fill = (box, row, sums) => {
        const decimal = box.dataset.renewalplanDecimal || ',';
        const pct     = (part, whole) => (whole > 0 ? `${(part * 100 / whole).toFixed(1).replace('.', decimal)} %` : '—');
        const set     = (key, value) => {
            const cell = row.querySelector(`[data-cell="${key}"], [data-sum="${key}"]`);
            if (cell) {
                cell.textContent = value;
            }
        };
        KEYS.forEach((key) => set(key, sums[key]));
        ['expired', 'soon', 'renew'].forEach((key) => {
            const cell = row.querySelector(`[data-cell="${key}_pct"]`) || row.querySelector(`[data-pct="${key}"]`);
            if (cell) {
                cell.textContent = pct(sums[key], sums.total);
            }
        });
        row.querySelectorAll('[data-cell="renew"], [data-cell="renew_pct"]').forEach((cell) => {
            cell.classList.toggle('renewalplan-renew-cell', sums.renew > 0);
        });
    };

    const add = (list) => list.reduce((total, sums) => {
        KEYS.forEach((key) => {
            total[key] += sums[key];
        });
        return total;
    }, {total: 0, expired: 0, soon: 0, renew: 0});

    // Park by age: only the types / areas ticked in the park boxes; type lines
    // and total added up again from the area lines shown
    const ageBox = document.querySelector('[data-renewalplan-age-summary]');
    const updateAge = () => {
        if (!ageBox) {
            return;
        }
        const decimal = ageBox.dataset.renewalplanDecimal || ',';
        const onlyMarked = ageBox.querySelector('[data-renewalplan-age-marked]')?.checked ?? false;
        const types   = picked('type').map((row) => row.dataset.renewalplanGroupId);
        const areas   = picked('area').map((row) => row.dataset.renewalplanGroupId);
        const empty   = () => ({ages: [], no_age: 0, total: 0, due: 0, renew: 0});
        const addTo   = (sums, values) => {
            values.ages.forEach((count, index) => {
                sums.ages[index] = (sums.ages[index] || 0) + count;
            });
            ['no_age', 'total', 'due', 'renew'].forEach((key) => {
                sums[key] += values[key];
            });
        };
        const fillRow = (row, sums, dot = '·') => {
            const set = (key, value) => {
                const cell = row.querySelector(`[data-age="${key}"]`);
                if (cell) {
                    cell.textContent = value;
                }
            };
            sums.ages.forEach((count, index) => {
                set(index, count || dot);
                if (dot !== 0) {
                    row.querySelector(`[data-age="${index}"]`)?.classList.toggle('text-muted', !count);
                }
            });
            set('no_age', sums.no_age || dot);
            set('total', sums.total);
            set('due', sums.due);
            set('due_pct', sums.total > 0 ? `${(sums.due * 100 / sums.total).toFixed(1).replace('.', decimal)} %` : '—');
            set('renew', sums.renew);
            row.querySelector('[data-age="renew"]')?.classList.toggle('renewalplan-renew-cell', sums.renew > 0);
        };

        const groups = {};
        const total  = empty();
        ageBox.querySelectorAll('tr[data-renewalplan-age-line]').forEach((row) => {
            const shown = (types.length === 0 || types.includes(row.dataset.type))
                && (areas.length === 0 || areas.includes(row.dataset.area));
            row.hidden = !shown;
            if (!shown) {
                return;
            }
            let values;
            try {
                values = JSON.parse(row.dataset.values);
            } catch (e) {
                return;
            }
            if (onlyMarked) {
                // Only the computers marked to renew; lines without any are hidden
                values = {...values.marked, total: values.renew, renew: values.renew};
                if (values.total === 0) {
                    row.hidden = true;
                    return;
                }
            }
            fillRow(row, values); // its own numbers: all computers or only the marked ones
            groups[row.dataset.type] ??= empty();
            addTo(groups[row.dataset.type], values);
            addTo(total, values);
        });
        ageBox.querySelectorAll('tr[data-renewalplan-age-group]').forEach((row) => {
            const sums = groups[row.dataset.renewalplanAgeGroup];
            row.hidden = !sums;
            if (sums) {
                fillRow(row, sums);
            }
        });
        const totalRow = ageBox.querySelector('[data-renewalplan-age-total]');
        total.ages = Array.from({length: totalRow.querySelectorAll('td[data-age]').length - 5}, (_, index) => total.ages[index] || 0);
        fillRow(totalRow, total, 0);

        // "Counting only ..." note with the ticked lines
        const note = ageBox.querySelector('[data-renewalplan-age-filter]');
        if (note) {
            const parts = ['type', 'area']
                .filter((group) => boxes[group] && picked(group).length > 0)
                .map((group) => `${boxes[group].dataset.only} ${picked(group).map((row) => row.querySelector('td.text-start')?.textContent.trim()).join(', ')}`);
            note.querySelector('span').textContent = parts.join(' · ');
            note.classList.toggle('d-none', parts.length === 0);
        }
    };

    const update = () => {
        updateAge();
        Object.entries(boxes).forEach(([group, box]) => {
            const other    = otherOf(group);
            const otherIds = picked(other).map((row) => row.dataset.renewalplanGroupId);
            const lines    = new Map();
            rowsOf(group).forEach((row) => {
                const sums = lineSums(group, row.dataset.renewalplanGroupId, otherIds);
                lines.set(row, sums);
                fill(box, row, sums);
                row.classList.toggle('opacity-50', otherIds.length > 0 && sums.total === 0);
            });
            fill(box, box.querySelector('[data-renewalplan-group-total]'), add([...lines.values()]));

            const mine      = picked(group);
            const selection = box.querySelector('[data-renewalplan-group-selection]');
            fill(box, selection, add(mine.map((row) => lines.get(row))));
            selection.classList.toggle('d-none', mine.length === 0);

            // "Counting only ..." note with the lines ticked in the other box
            const note = box.querySelector('[data-renewalplan-group-filter]');
            if (note && boxes[other]) {
                const names = picked(other).map((row) => row.querySelector('td.text-start')?.textContent.trim());
                note.querySelector('span').textContent = `${boxes[other].dataset.only} ${names.join(', ')}`;
                note.classList.toggle('d-none', names.length === 0);
            }

            try {
                localStorage.setItem(`renewalplan.summary.${group}`, JSON.stringify(mine.map((row) => row.dataset.renewalplanGroupId)));
            } catch (e) {
                // storage unavailable: selection is simply not remembered
            }
        });
    };

    // "Only marked to renew" in the park by age, remembered in the browser
    const ageMarked = ageBox?.querySelector('[data-renewalplan-age-marked]');
    if (ageMarked) {
        try {
            ageMarked.checked = localStorage.getItem('renewalplan.summary.age_marked') === '1';
        } catch (e) {
            // storage unavailable
        }
        ageMarked.addEventListener('change', () => {
            try {
                localStorage.setItem('renewalplan.summary.age_marked', ageMarked.checked ? '1' : '0');
            } catch (e) {
                // storage unavailable
            }
            updateAge();
        });
    }

    Object.keys(boxes).forEach((group) => {
        let saved = [];
        try {
            saved = JSON.parse(localStorage.getItem(`renewalplan.summary.${group}`) || '[]');
        } catch (e) {
            saved = [];
        }
        rowsOf(group).forEach((row) => {
            pick(row).checked = Array.isArray(saved) && saved.includes(row.dataset.renewalplanGroupId);
        });
    });
    update();

    Object.values(boxes).forEach((box) => {
        box.addEventListener('change', (event) => {
            if (event.target.matches('[data-renewalplan-group-pick]')) {
                update();
            }
        });

        box.addEventListener('click', (event) => {
            // Filter the list by the ticked lines of both boxes
            const link = event.target.closest('[data-renewalplan-group-show]');
            if (!link) {
                return;
            }
            event.preventDefault();
            // Only the ticked lines: the summaries do not use the list filters
            const params = new URLSearchParams();
            Object.keys(boxes).forEach((group) => {
                picked(group).forEach((row) => params.append(`${group}[]`, row.dataset.renewalplanGroupId));
            });
            openInList(`${link.dataset.baseUrl}?${params.toString()}`);
        });
    });

    // Click a number: the list filtered by its line (and the lines ticked in
    // the other box, which it counts) and by what the column counts
    const STATUS_OF = {expired: 'expired', soon: 'soon'};
    const openList = (baseUrl, filters) => {
        const params = new URLSearchParams();
        Object.entries(filters).forEach(([key, value]) => {
            if (Array.isArray(value)) {
                value.forEach((item) => params.append(`${key}[]`, item));
            } else if (value !== undefined && value !== '') {
                params.append(key, value);
            }
        });
        openInList(`${baseUrl}?${params.toString()}`);
    };
    const columnFilters = (key) => {
        const column = key.replace(/_pct$/, '');
        if (column === 'renew') {
            return {review: 1};
        }
        return STATUS_OF[column] ? {status: [STATUS_OF[column]]} : {};
    };
    const isEmpty = (cell) => ['', '·', '0', '—'].includes(cell.textContent.trim());

    Object.entries(boxes).forEach(([group, box]) => {
        box.addEventListener('click', (event) => {
            const cell = event.target.closest('td[data-cell], td[data-sum], td[data-pct]');
            if (!cell || isEmpty(cell)) {
                return;
            }
            const row     = cell.closest('tr');
            const other   = otherOf(group);
            const filters = {[other]: picked(other).map((line) => line.dataset.renewalplanGroupId)};
            if (row.matches('[data-renewalplan-group-id]')) {
                filters[group] = [row.dataset.renewalplanGroupId];
            } else if (row.matches('[data-renewalplan-group-selection]')) {
                filters[group] = picked(group).map((line) => line.dataset.renewalplanGroupId);
            }
            openList(box.dataset.baseUrl, {...filters, ...columnFilters(cell.dataset.cell || cell.dataset.sum || cell.dataset.pct)});
        });
    });

    // Park by age: the type / area of the line (only areas, as it leaves
    // out computers without area) and the age of the column
    ageBox?.addEventListener('click', (event) => {
        const cell = event.target.closest('td[data-age]');
        if (!cell || isEmpty(cell)) {
            return;
        }
        const row   = cell.closest('tr');
        const shown = [...ageBox.querySelectorAll('tr[data-renewalplan-age-line]')].filter((line) => !line.hidden);
        let lines   = shown;
        if (row.matches('[data-renewalplan-age-line]')) {
            lines = [row];
        } else if (row.matches('[data-renewalplan-age-group]')) {
            lines = shown.filter((line) => line.dataset.type === row.dataset.renewalplanAgeGroup);
        }
        const unique  = (values) => [...new Set(values)];
        const key     = cell.dataset.age;
        const filters = {
            type: unique(lines.map((line) => line.dataset.type)),
            area: unique(lines.map((line) => line.dataset.area)),
        };
        if (ageBox.querySelector('[data-renewalplan-age-marked]')?.checked) {
            filters.review = 1;
        }
        if (/^\d+$/.test(key)) {
            filters.age = key;
        } else if (key === 'no_age') {
            filters.age = 'none';
        } else if (key === 'due' || key === 'due_pct') {
            filters.status = ['expired'];
        } else if (key === 'renew') {
            filters.review = 1;
        }
        openList(ageBox.dataset.baseUrl, filters);
    });
});

// List / Summaries tabs: reopen the last one. Links of the summaries
// (numbers, names, "Show in the list") open the list in a new window, on
// the List tab (#renewalplan-list), and this one stays on the summaries.
const rememberTab = (tab) => {
    try {
        sessionStorage.setItem('renewalplan.tab', tab);
    } catch (e) {
        // storage unavailable
    }
};
const LIST_HASH = '#renewalplan-list';
const openInList = (url) => {
    window.open(`${url}${LIST_HASH}`, '_blank', 'noopener');
};
$(() => {
    const tabs = document.querySelector('[data-renewalplan-tabs]');
    if (!tabs) {
        return;
    }
    tabs.addEventListener('shown.bs.tab', (event) => rememberTab(event.target.dataset.renewalplanTab));
    document.addEventListener('click', (event) => {
        const link = event.target instanceof Element && event.target.closest('a[data-renewalplan-to-list]');
        if (link) {
            event.preventDefault();
            openInList(link.href);
        }
    });

    let last = null;
    if (window.location.hash === LIST_HASH) {
        last = 'list';
        rememberTab('list');
        history.replaceState(null, '', window.location.pathname + window.location.search);
    } else {
        try {
            last = sessionStorage.getItem('renewalplan.tab');
        } catch (e) {
            last = null;
        }
    }
    const button = last && tabs.querySelector(`[data-renewalplan-tab="${last}"]`);
    if (button && !button.classList.contains('active') && window.bootstrap?.Tab) {
        window.bootstrap.Tab.getOrCreateInstance(button).show();
    }
});

// List headers: Shift/Ctrl + click adds the column as next sort level
document.addEventListener('click', (event) => {
    const link = event.target instanceof Element && event.target.closest('[data-renewalplan-sort-multi]');
    if (link && (event.shiftKey || event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        window.location.href = link.dataset.renewalplanSortMulti;
    }
});

// Columns of the list ("Columns" menu), saved for the user
$(() => {
    const form = document.querySelector('[data-renewalplan-list-columns]');
    if (!form) {
        return;
    }
    const save = (columns) => $.ajax({
        url: form.dataset.renewalplanListColumns,
        type: 'POST',
        dataType: 'json',
        data: {action: 'list_columns', columns},
    }).done(() => {
        window.location.reload();
    }).fail((xhr) => {
        showRenewalplanError(xhr.responseJSON?.error || form.dataset.error);
    });

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const columns = [...form.querySelectorAll('input[name="columns[]"]:checked')].map((input) => input.value);
        if (columns.length === 0) {
            showRenewalplanError(form.dataset.empty);
            return;
        }
        save(columns);
    });
    form.querySelector('[data-renewalplan-list-columns-reset]').addEventListener('click', () => save([]));
});

// Saved filters: save the current filters under a name, delete, open by default
$(() => {
    const bar = document.querySelector('[data-renewalplan-saved-filters]');
    if (!bar) {
        return;
    }
    const send = (data) => $.ajax({
        url: bar.dataset.renewalplanSavedFilters,
        type: 'POST',
        dataType: 'json',
        data,
    }).done(() => {
        window.location.reload();
    }).fail((xhr) => {
        showRenewalplanError(xhr.responseJSON?.error || bar.dataset.error);
    });

    bar.addEventListener('click', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }
        if (event.target.closest('[data-renewalplan-filter-save]')) {
            const button = event.target.closest('[data-renewalplan-filter-save]');
            const name   = window.prompt(button.dataset.prompt, '');
            if (name !== null && name.trim() !== '') {
                send({action: 'save', name: name.trim(), query: bar.dataset.currentQuery});
            }
            return;
        }
        const item = event.target.closest('[data-renewalplan-filter-action]');
        if (!item) {
            return;
        }
        const action = item.dataset.renewalplanFilterAction;
        if (item.dataset.confirm && !window.confirm(item.dataset.confirm)) {
            return;
        }
        if (action === 'rename') {
            const name = window.prompt(item.dataset.prompt, item.dataset.name);
            if (name !== null && name.trim() !== '' && name.trim() !== item.dataset.name) {
                send({action, id: item.dataset.id, name: name.trim()});
            }
            return;
        }
        // update: current filters and sort of the page
        send({action, id: item.dataset.id, query: bar.dataset.currentQuery});
    });
});

// Saved reports: the menu shows the reports of the open tab (list or
// summaries); configurators (new / edit) and delete
$(() => {
    const menu = document.querySelector('[data-renewalplan-saved-reports]');
    if (!menu) {
        return;
    }
    const activeTab = () => document.querySelector('[data-renewalplan-tab].active')?.dataset.renewalplanTab || 'list';
    const showTab   = () => {
        const tab = activeTab();
        menu.querySelectorAll('[data-renewalplan-report-kind]').forEach((item) => {
            item.hidden = item.dataset.renewalplanReportKind !== tab;
        });
    };
    showTab();
    document.addEventListener('shown.bs.tab', showTab);
    menu.closest('.dropdown')?.addEventListener('show.bs.dropdown', showTab);

    const checkAll = (form, name, values) => {
        form.querySelectorAll(`input[name="${name}"]`).forEach((check) => {
            check.checked = values.includes(check.value);
        });
    };
    const checked = (form, name) => [...form.querySelectorAll(`input[name="${name}"]:checked`)].map((check) => check.value);

    document.querySelectorAll('[data-renewalplan-report-form]').forEach((form) => {
        const modal   = form.closest('.modal');
        const title   = modal.querySelector('.modal-title');
        const summary = form.dataset.kind === 'summaries';

        // Fill the form: the report being edited, or a new one
        modal.addEventListener('show.bs.modal', (event) => {
            const button = event.relatedTarget instanceof Element ? event.relatedTarget.closest('[data-renewalplan-report-edit]') : null;
            let report   = null;
            try {
                report = button ? JSON.parse(button.dataset.renewalplanReportEdit) : null;
            } catch (e) {
                report = null;
            }
            title.textContent        = report ? form.dataset.titleEdit : form.dataset.titleNew;
            form.elements.id.value   = report ? report.id : 0;
            form.elements.name.value = report ? report.name : '';

            if (summary) {
                // New: every box, and the lines ticked now in the park boxes
                const ticked = (group) => [...document.querySelectorAll(`[data-renewalplan-group-summary="${group}"] tr[data-renewalplan-group-id]`)]
                    .filter((row) => row.querySelector('[data-renewalplan-group-pick]').checked)
                    .map((row) => row.dataset.renewalplanGroupId);
                checkAll(form, 'reports[]', report ? report.reports : [...form.querySelectorAll('input[name="reports[]"]')].map((c) => c.value));
                checkAll(form, 'pick_type[]', (report ? report.pick_type : ticked('type')).map(String));
                checkAll(form, 'pick_area[]', (report ? report.pick_area : ticked('area')).map(String));
                // Park by age: new report as on screen (chosen lines, switch "only marked")
                form.elements.age_picked.checked = report ? report.age_picked !== false : true;
                form.elements.age_marked.checked = report
                    ? Boolean(report.age_marked)
                    : Boolean(document.querySelector('[data-renewalplan-age-marked]')?.checked);
                form.elements.paper.value = report ? report.paper : 'A4-P';
                return;
            }
            let columns = [];
            try {
                columns = report ? report.columns : JSON.parse(form.dataset.defaultColumns || '[]');
            } catch (e) {
                columns = [];
            }
            form.elements.filter.value = String(report ? report.filter : (form.dataset.activeFilter || 0));
            if (form.elements.filter.selectedIndex < 0) {
                form.elements.filter.value = '0';
            }
            form.elements.paper.value = report ? report.paper : 'A4-L';
            form.elements.group_by.value = report ? (report.group_by || '') : '';
            checkAll(form, 'columns[]', columns);
        });
        modal.addEventListener('shown.bs.modal', () => form.elements.name.focus());

        // List report: tick the default columns again
        form.querySelector('[data-renewalplan-report-columns-reset]')?.addEventListener('click', () => {
            try {
                checkAll(form, 'columns[]', JSON.parse(form.dataset.defaultColumns || '[]'));
            } catch (e) {
                // keep the current choice
            }
        });

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const data = {
                action: 'save',
                kind: form.dataset.kind,
                id: form.elements.id.value,
                name: form.elements.name.value.trim(),
                paper: form.elements.paper.value,
            };
            if (summary) {
                data.reports   = checked(form, 'reports[]');
                data.pick_type = checked(form, 'pick_type[]');
                data.pick_area = checked(form, 'pick_area[]');
                data.age_picked = form.elements.age_picked.checked ? '1' : '0';
                data.age_marked = form.elements.age_marked.checked ? '1' : '0';
                if (data.reports.length === 0) {
                    showRenewalplanError(form.dataset.empty);
                    return;
                }
            } else {
                data.filter   = form.elements.filter.value;
                data.group_by = form.elements.group_by.value;
                data.columns = checked(form, 'columns[]');
                if (data.columns.length === 0) {
                    showRenewalplanError(form.dataset.empty);
                    return;
                }
            }
            $.ajax({
                url: form.dataset.renewalplanReportForm,
                type: 'POST',
                dataType: 'json',
                data,
            }).done(() => {
                window.location.reload();
            }).fail((xhr) => {
                showRenewalplanError(xhr.responseJSON?.error || form.dataset.error);
            });
        });
    });

    menu.addEventListener('click', (event) => {
        const button = event.target instanceof Element && event.target.closest('[data-renewalplan-report-delete]');
        if (!button || !window.confirm(button.dataset.confirm)) {
            return;
        }
        $.ajax({
            url: menu.dataset.renewalplanSavedReports,
            type: 'POST',
            dataType: 'json',
            data: {action: 'delete', id: button.dataset.renewalplanReportDelete},
        }).done(() => {
            window.location.reload();
        }).fail((xhr) => {
            showRenewalplanError(xhr.responseJSON?.error || menu.dataset.error);
        });
    });
});

// Renewal plan filters: several areas / types, with GLPI's select2 when available
$(() => {
    if (typeof $.fn.select2 !== 'function') {
        return; // native multiple select still works
    }
    $('select[data-renewalplan-multi]').each((index, select) => {
        $(select).select2({
            width: '100%',
            closeOnSelect: false,
            placeholder: select.dataset.placeholder || '',
        });
    });
});
