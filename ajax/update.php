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
use GlpiPlugin\Renewalplan\ReviewMark;
use Symfony\Component\HttpFoundation\JsonResponse;

// Inline edit of the renewal plan list (area, type, location, user,
// purchase date, "to renew" mark) and removal of all review marks.
// POST only; GLPI checks the CSRF token sent in the X-Glpi-Csrf-Token header.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    return new JsonResponse(['error' => 'Method not allowed'], 405, ['Allow' => 'POST']);
}

if (!Renewal::canView()) {
    throw new Glpi\Exception\Http\AccessDeniedHttpException();
}

// End of a review: remove every mark the user can see
if (($_POST['action'] ?? '') === 'clear_reviews') {
    return ReviewMark::clearVisible()
        ? new JsonResponse(['ok' => true])
        : new JsonResponse(['error' => __('The change could not be saved.', 'renewalplan')], 500);
}

$computers_id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$field        = is_string($_POST['field'] ?? null) ? $_POST['field'] : '';

$error = Renewal::updateField($computers_id === false ? 0 : $computers_id, $field, $_POST['value'] ?? '');
if ($error !== null) {
    return new JsonResponse(['error' => $error], 422);
}

// Recalculated row (renewal date, status, color); null if no longer in the plan.
// unmarked: the "to renew" mark was removed (new purchase date within the period)
return new JsonResponse(['html' => Renewal::renderRow((int) $computers_id), 'unmarked' => Renewal::$review_unmarked]);
