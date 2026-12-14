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
            // PDF of this box: add the ticked lines (pick[]) to the link
            const pdf = event.target.closest('[data-renewalplan-summary-pdf]');
            if (pdf) {
                const url = new URL(pdf.href, window.location.href);
                url.searchParams.delete('pick[]');
                pickedIds().forEach((id) => url.searchParams.append('pick[]', id));
                pdf.href = url.toString();
                return;
            }

            // Filter the list by the ticked lines
            const link = event.target.closest('[data-renewalplan-group-show]');
            if (!link) {
                return;
            }
            event.preventDefault();
            const params = new URLSearchParams(window.location.search);
            [...params.keys()]
                .filter((key) => key === group || key.startsWith(`${group}[`))
                .forEach((key) => params.delete(key));
            pickedIds().forEach((id) => params.append(`${group}[]`, id));
            params.set('page', '1');
            rememberTab('list');
            window.location.href = `${link.dataset.baseUrl}?${params.toString()}`;
        });
    });
});

// List / Summaries tabs: reopen the last one, except after a link that
// filters the list (summary numbers, "Show in the list")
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
        if (item.dataset.confirm && !window.confirm(item.dataset.confirm)) {
            return;
        }
        send({action: item.dataset.renewalplanFilterAction, id: item.dataset.id});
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
