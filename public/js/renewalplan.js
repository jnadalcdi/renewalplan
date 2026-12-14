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

// Print (PDF) menu: what the open tab shows (the list, or the chosen summary
// boxes, remembered, with the ticked lines of the park boxes)
$(() => {
    const panel = document.querySelector('[data-renewalplan-print]');
    if (!panel) {
        return;
    }
    const activeTab = () => document.querySelector('[data-renewalplan-tab].active')?.dataset.renewalplanTab || 'list';
    const showTab   = () => {
        const tab = activeTab();
        panel.querySelectorAll('[data-renewalplan-print-tab]').forEach((part) => {
            part.hidden = part.dataset.renewalplanPrintTab !== tab;
        });
    };
    showTab();
    document.addEventListener('shown.bs.tab', showTab);
    panel.closest('.dropdown')?.addEventListener('show.bs.dropdown', showTab);

    const storageKey = 'renewalplan.print.summaries';
    const checks     = [...panel.querySelectorAll('[data-renewalplan-report]')];
    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || 'null');
        if (Array.isArray(saved) && saved.length > 0) {
            checks.forEach((check) => {
                check.checked = saved.includes(check.value);
            });
        }
    } catch (e) {
        // nothing remembered
    }
    panel.addEventListener('change', () => {
        try {
            localStorage.setItem(storageKey, JSON.stringify(checks.filter((c) => c.checked).map((c) => c.value)));
        } catch (e) {
            // storage unavailable
        }
    });

    panel.addEventListener('click', (event) => {
        const link = event.target instanceof Element && event.target.closest('[data-renewalplan-print-pdf]');
        if (!link) {
            return;
        }
        const url = new URL(link.href, window.location.href);
        ['reports[]', 'pick_type[]', 'pick_area[]'].forEach((key) => url.searchParams.delete(key));
        if (activeTab() === 'list') {
            url.searchParams.append('reports[]', 'list');
        } else {
            const reports = checks.filter((c) => c.checked).map((c) => c.value);
            if (reports.length === 0) {
                event.preventDefault();
                showRenewalplanError(panel.dataset.error);
                return;
            }
            reports.forEach((report) => url.searchParams.append('reports[]', report));
            document.querySelectorAll('[data-renewalplan-group-summary]').forEach((box) => {
                const group = box.dataset.renewalplanGroupSummary;
                box.querySelectorAll('tr[data-renewalplan-group-id]').forEach((row) => {
                    if (row.querySelector('[data-renewalplan-group-pick]').checked) {
                        url.searchParams.append(`pick_${group}[]`, row.dataset.renewalplanGroupId);
                    }
                });
            });
        }
        link.href = url.toString(); // read by the browser after this handler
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

// Columns of the list reports (PDF / CSV), saved for the user
$(() => {
    const form = document.querySelector('[data-renewalplan-report-columns]');
    if (!form) {
        return;
    }
    const save = (columns) => $.ajax({
        url: form.dataset.renewalplanReportColumns,
        type: 'POST',
        dataType: 'json',
        data: {action: 'columns', columns},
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
    form.querySelector('[data-renewalplan-columns-reset]').addEventListener('click', () => save([]));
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

// Saved reports: configurator (new / edit) and delete
$(() => {
    const form = document.querySelector('[data-renewalplan-report-form]');
    if (!form) {
        return;
    }
    const modal = form.closest('.modal');
    const title = modal.querySelector('.modal-title');

    // Fill the form: the report being edited, or a new one with the columns
    // chosen by the user and the active saved filter, if any
    modal.addEventListener('show.bs.modal', (event) => {
        const button = event.relatedTarget instanceof Element ? event.relatedTarget.closest('[data-renewalplan-report-edit]') : null;
        let report   = null;
        try {
            report = button ? JSON.parse(button.dataset.renewalplanReportEdit) : null;
        } catch (e) {
            report = null;
        }
        let columns  = [];
        try {
            columns = report ? report.columns : JSON.parse(form.dataset.defaultColumns || '[]');
        } catch (e) {
            columns = [];
        }
        title.textContent         = report ? form.dataset.titleEdit : form.dataset.titleNew;
        form.elements.id.value    = report ? report.id : 0;
        form.elements.name.value  = report ? report.name : '';
        form.elements.filter.value = String(report ? report.filter : (form.dataset.activeFilter || 0));
        if (form.elements.filter.selectedIndex < 0) {
            form.elements.filter.value = '0';
        }
        form.elements.paper.value = report ? report.paper : 'A4-L';
        form.querySelectorAll('input[name="columns[]"]').forEach((check) => {
            check.checked = columns.includes(check.value);
        });
    });
    modal.addEventListener('shown.bs.modal', () => form.elements.name.focus());

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const columns = [...form.querySelectorAll('input[name="columns[]"]:checked')].map((check) => check.value);
        if (columns.length === 0) {
            showRenewalplanError(form.dataset.empty);
            return;
        }
        $.ajax({
            url: form.dataset.renewalplanReportForm,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'save',
                id: form.elements.id.value,
                name: form.elements.name.value.trim(),
                filter: form.elements.filter.value,
                paper: form.elements.paper.value,
                columns,
            },
        }).done(() => {
            window.location.reload();
        }).fail((xhr) => {
            showRenewalplanError(xhr.responseJSON?.error || form.dataset.error);
        });
    });

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element && event.target.closest('[data-renewalplan-report-delete]');
        if (!button || !window.confirm(button.dataset.confirm)) {
            return;
        }
        const menu = button.closest('[data-renewalplan-saved-reports]');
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
