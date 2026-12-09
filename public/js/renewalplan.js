/**
 * Renewal Plan plugin for GLPI - MIT License, see LICENSE file.
 *
 * Ask before deleting an area that still has computers (setup tab).
 * Delegated listener: the setup tab is loaded by AJAX after this file runs.
 * Served as a static file instead of an inline script, so it complies with
 * GLPI's Content Security Policy on every GLPI 11.0.x version.
 */
document.addEventListener('change', (event) => {
    const checkbox = event.target;
    if (!(checkbox instanceof HTMLInputElement) || !checkbox.dataset.renewalplanConfirm) {
        return;
    }
    if (checkbox.checked && !window.confirm(checkbox.dataset.renewalplanConfirm)) {
        checkbox.checked = false;
    }
});
