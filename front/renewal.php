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
use GlpiPlugin\Renewalplan\SavedReport;

// Renewal plan dashboard (Assets > Renewal plan).
if (!Renewal::canView()) {
    throw new Glpi\Exception\Http\AccessDeniedHttpException();
}

// Opened from the menu (no parameter): default saved filter of the user, if any.
// "Clear filters" links with ?clear=1 so it really shows everything.
$params = $_GET;
if ($params === []) {
    $params = SavedFilter::getDefaultParams() ?? [];
}

$filters = Renewal::getFilters(Renewal::applyRememberedPageSize($params));

// Printing (PDF) only through saved reports. Saved report: the filters of its saved filter (or every computer), its
// columns and paper, its name as title
if (in_array($_GET['export'] ?? '', ['pdf', 'csv'], true) && isset($_GET['savedreport'])) {
    $report = SavedReport::getReport(is_scalar($_GET['savedreport']) ? (int) $_GET['savedreport'] : 0);
    if ($report === null || $report['filter_missing']) {
        throw new Glpi\Exception\Http\NotFoundHttpException();
    }
    $report_filters = Renewal::getFilters($report['filters']);

    return $_GET['export'] === 'csv'
        ? Renewal::getCsvResponse($report_filters, $report)
        : Renewal::getPdfResponse($report_filters, $report);
}

if (($_GET['export'] ?? '') === 'csv') {
    return Renewal::getCsvResponse($filters);
}

Html::header(Renewal::getTypeName(), '', 'assets', Renewal::class);
Renewal::showDashboard($filters);
Html::footer();
