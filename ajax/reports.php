<?php

/**
 * -------------------------------------------------------------------------
 * Renewal Plan plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * MIT License
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2026 by the Renewal Plan plugin team.
 * @license   MIT https://opensource.org/licenses/mit-license.php
 * @link      https://github.com/jnadalcdi/renewalplan
 * -------------------------------------------------------------------------
 */


use GlpiPlugin\Renewalplan\Renewal;
use GlpiPlugin\Renewalplan\SavedReport;
use Symfony\Component\HttpFoundation\JsonResponse;

// Saved reports of the renewal plan ("Saved reports" menu): create or change
// one (name; saved filter and columns, or summary boxes and lines; paper),
// delete one.
// POST only; GLPI checks the CSRF token sent in the X-Glpi-Csrf-Token header.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    return new JsonResponse(['error' => 'Method not allowed'], 405, ['Allow' => 'POST']);
}

if (!Renewal::canView()) {
    throw new Glpi\Exception\Http\AccessDeniedHttpException();
}

$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$id     = is_scalar($_POST['id'] ?? null) ? (int) $_POST['id'] : 0;
$failed = __('The change could not be saved.', 'renewalplan');

switch ($action) {
    case 'save':
        // paper: "A4-L", "A3-P"...
        [$format, $orientation] = array_pad(explode('-', is_string($_POST['paper'] ?? null) ? $_POST['paper'] : '', 2), 2, '');
        $error = SavedReport::saveReport(
            $id,
            is_string($_POST['kind'] ?? null) ? $_POST['kind'] : SavedReport::KIND_LIST,
            is_string($_POST['name'] ?? null) ? $_POST['name'] : '',
            is_scalar($_POST['filter'] ?? null) ? (int) $_POST['filter'] : 0,
            array_values(array_filter((array) ($_POST['columns'] ?? []), 'is_string')),
            [
                'reports'   => array_values(array_filter((array) ($_POST['reports'] ?? []), 'is_string')),
                'pick_type' => (array) ($_POST['pick_type'] ?? []),
                'pick_area' => (array) ($_POST['pick_area'] ?? []),
                'age_picked' => ($_POST['age_picked'] ?? '1') === '1',
                'age_marked' => ($_POST['age_marked'] ?? '0') === '1',
            ],
            $format,
            $orientation,
            is_string($_POST['group_by'] ?? null) ? $_POST['group_by'] : '',
        );

        return $error === null ? new JsonResponse(['ok' => true]) : new JsonResponse(['error' => $error], 422);

    case 'delete':
        return SavedReport::deleteManageable($id)
            ? new JsonResponse(['ok' => true])
            : new JsonResponse(['error' => $failed], 422);
}

return new JsonResponse(['error' => $failed], 400);
