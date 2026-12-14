/**
 * Renewal Plan plugin for GLPI - MIT License, see LICENSE file.
 *
 * Served as a static file (add_javascript hook) instead of inline scripts,
 * so it complies with GLPI's Content Security Policy on every GLPI 11.0.x.
 * Listeners are delegated: the setup tab is loaded by AJAX after this runs.
 */

/* global $, glpi_toast_error */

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
    const showError = (message) => {
        if (typeof glpi_toast_error === 'function') {
            glpi_toast_error(message);
        } else {
            window.alert(message);
        }
    };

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

// Park by computer type: add up the ticked types (remembered in the browser)
$(() => {
    const box = document.querySelector('[data-renewalplan-type-summary]');
    if (!box) {
        return;
    }
    const storageKey = 'renewalplan.typeSummary';
    const decimal    = box.dataset.renewalplanDecimal || ',';
    const rows       = [...box.querySelectorAll('tr[data-renewalplan-type]')];
    const selection  = box.querySelector('[data-renewalplan-type-selection]');
    const pct = (part, whole) => (whole > 0 ? `${(part * 100 / whole).toFixed(1).replace('.', decimal)} %` : '—');

    const update = () => {
        const picked = rows.filter((row) => row.querySelector('[data-renewalplan-type-pick]').checked);
        const sums   = {total: 0, expired: 0, soon: 0, renew: 0};
        picked.forEach((row) => {
            Object.keys(sums).forEach((key) => {
                sums[key] += parseInt(row.dataset[key], 10) || 0;
            });
        });
        Object.keys(sums).forEach((key) => {
            const cell = selection.querySelector(`[data-sum="${key}"]`);
            if (cell) {
                cell.textContent = sums[key];
            }
        });
        ['expired', 'soon', 'renew'].forEach((key) => {
            selection.querySelector(`[data-pct="${key}"]`).textContent = pct(sums[key], sums.total);
        });
        selection.classList.toggle('d-none', picked.length === 0);
        try {
            localStorage.setItem(storageKey, JSON.stringify(picked.map((row) => row.dataset.renewalplanType)));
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
        row.querySelector('[data-renewalplan-type-pick]').checked = saved.includes(row.dataset.renewalplanType);
    });
    update();

    box.addEventListener('change', (event) => {
        if (event.target.matches('[data-renewalplan-type-pick]')) {
            update();
        }
    });

    // Filter the list by the ticked types
    box.addEventListener('click', (event) => {
        const link = event.target.closest('[data-renewalplan-type-show]');
        if (!link) {
            return;
        }
        event.preventDefault();
        const params = new URLSearchParams(window.location.search);
        [...params.keys()].filter((key) => key === 'type' || key.startsWith('type[')).forEach((key) => params.delete(key));
        rows.filter((row) => row.querySelector('[data-renewalplan-type-pick]').checked)
            .forEach((row) => params.append('type[]', row.dataset.renewalplanType));
        params.set('page', '1');
        window.location.href = `${link.dataset.baseUrl}?${params.toString()}`;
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
