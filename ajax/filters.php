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
use GlpiPlugin\Renewalplan\SavedFilter;
use GlpiPlugin\Renewalplan\UserPreference;
use Symfony\Component\HttpFoundation\JsonResponse;

// Saved filters of the renewal plan (buttons above the filters): save the
// current filters under a name, update, rename, delete, open one by default;
// and the columns of the list reports chosen by the user.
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
        // query: the query string of the page (current filters)
        $params = [];
        parse_str(is_string($_POST['query'] ?? null) ? ltrim($_POST['query'], '?') : '', $params);
        $error = SavedFilter::saveForCurrentUser(
            is_string($_POST['name'] ?? null) ? $_POST['name'] : '',
            Renewal::getFilters($params),
        );

        return $error === null ? new JsonResponse(['ok' => true]) : new JsonResponse(['error' => $error], 422);

    case 'update':
        // Replace the saved filters by the current ones
        $params = [];
        parse_str(is_string($_POST['query'] ?? null) ? ltrim($_POST['query'], '?') : '', $params);

        return SavedFilter::updateFiltersForCurrentUser($id, Renewal::getFilters($params))
            ? new JsonResponse(['ok' => true])
            : new JsonResponse(['error' => $failed], 422);

    case 'rename':
        $error = SavedFilter::renameForCurrentUser($id, is_string($_POST['name'] ?? null) ? $_POST['name'] : '');

        return $error === null ? new JsonResponse(['ok' => true]) : new JsonResponse(['error' => $error], 422);

    case 'columns':
        // Columns of the list reports (PDF / CSV); none = default columns
        return UserPreference::saveReportColumns(array_values(array_filter((array) ($_POST['columns'] ?? []), 'is_string')))
            ? new JsonResponse(['ok' => true])
            : new JsonResponse(['error' => $failed], 422);

    case 'delete':
        return SavedFilter::deleteForCurrentUser($id)
            ? new JsonResponse(['ok' => true])
            : new JsonResponse(['error' => $failed], 422);

    case 'default':
        return SavedFilter::toggleDefaultForCurrentUser($id)
            ? new JsonResponse(['ok' => true])
            : new JsonResponse(['error' => $failed], 422);
}

return new JsonResponse(['error' => $failed], 400);
