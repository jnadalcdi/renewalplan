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
            if (field.dataset.renewalplanField === 'review') {
                // Live "To renew" counter (the row is in the counted list)
                document.querySelectorAll('[data-renewalplan-renew-count]').forEach((counter) => {
                    counter.textContent = Math.max(0, parseInt(counter.textContent, 10) + (field.checked ? 1 : -1));
                });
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

// Summaries tab: park by type / by area, add up the ticked lines
// (remembered in the browser, one selection per box)
$(() => {
    document.querySelectorAll('[data-renewalplan-group-summary]').forEach((box) => {
        const group      = box.dataset.renewalplanGroupSummary; // 'type' or 'area', also the list filter
        const storageKey = `renewalplan.summary.${group}`;
        const decimal    = box.dataset.renewalplanDecimal || ',';
        const rows       = [...box.querySelectorAll('tr[data-renewalplan-group-id]')];
        const selection  = box.querySelector('[data-renewalplan-group-selection]');
        const pick       = (row) => row.querySelector('[data-renewalplan-group-pick]');
        const pickedIds  = () => rows.filter((row) => pick(row).checked).map((row) => row.dataset.renewalplanGroupId);
        const pct = (part, whole) => (whole > 0 ? `${(part * 100 / whole).toFixed(1).replace('.', decimal)} %` : '—');

        const update = () => {
            const picked = rows.filter((row) => pick(row).checked);
            const sums   = {total: 0, expired: 0, soon: 0, renew: 0};
            picked.forEach((row) => {
                Object.keys(sums).forEach((key) => {
                    sums[key] += parseInt(row.dataset[key], 10) || 0;
                });
            });
            Object.keys(sums).forEach((key) => {
                selection.querySelector(`[data-sum="${key}"]`).textContent = sums[key];
            });
            ['expired', 'soon', 'renew'].forEach((key) => {
                selection.querySelector(`[data-pct="${key}"]`).textContent = pct(sums[key], sums.total);
            });
            selection.classList.toggle('d-none', picked.length === 0);
            try {
                localStorage.setItem(storageKey, JSON.stringify(pickedIds()));
            } catch (e) {
                // storage unavailable: selection is simply not remembered
            }
        };

        let saved = [];
        try {
            saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        } catch (e) {
            saved = [];
        }
        rows.forEach((row) => {
            pick(row).checked = Array.isArray(saved) && saved.includes(row.dataset.renewalplanGroupId);
        });
        update();

        box.addEventListener('change', (event) => {
            if (event.target.matches('[data-renewalplan-group-pick]')) {
                update();
            }
        });

        box.addEventListener('click', (event) => {
            // Filter the list by the ticked lines
            const link = event.target.closest('[data-renewalplan-group-show]');
            if (!link) {
                return;
            }
            event.preventDefault();
            // Only the ticked lines: the summaries do not use the list filters
            const params = new URLSearchParams();
            pickedIds().forEach((id) => params.append(`${group}[]`, id));
            rememberTab('list');
            window.location.href = `${link.dataset.baseUrl}?${params.toString()}`;
        });
    });
});

// List / Summaries tabs: reopen the last one, except after a link that
// opens the list (summary numbers, "Show in the list")
const rememberTab = (tab) => {
    try {
        sessionStorage.setItem('renewalplan.tab', tab);
    } catch (e) {
        // storage unavailable
    }
};
$(() => {
    const tabs = document.querySelector('[data-renewalplan-tabs]');
    if (!tabs) {
        return;
    }
    tabs.addEventListener('shown.bs.tab', (event) => rememberTab(event.target.dataset.renewalplanTab));
    document.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-renewalplan-to-list]')) {
            rememberTab('list');
        }
    });

    let last = null;
    try {
        last = sessionStorage.getItem('renewalplan.tab');
    } catch (e) {
        last = null;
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
            checkAll(form, 'columns[]', columns);
        });
        modal.addEventListener('shown.bs.modal', () => form.elements.name.focus());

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
                if (data.reports.length === 0) {
                    showRenewalplanError(form.dataset.empty);
                    return;
                }
            } else {
                data.filter  = form.elements.filter.value;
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
