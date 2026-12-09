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
 * @link      https://github.com/pluginsGLPI/renewalplan
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Renewalplan\Config;
use GlpiPlugin\Renewalplan\TypePeriod;

/**
 * Plugin install / upgrade process (idempotent: safe to run again).
 */
function plugin_renewalplan_install(): bool
{
    TypePeriod::install();

    plugin_renewalplan_drop_categories();

    // Drop example settings of version 0.0.1
    Config::deleteObsoleteValues();
    Config::install();

    return true;
}

/**
 * Plugin uninstall process: removes the plugin tables and settings.
 * Computers and computer types are not modified.
 */
function plugin_renewalplan_uninstall(): bool
{
    TypePeriod::uninstall();

    plugin_renewalplan_drop_categories();

    Config::uninstall();

    return true;
}

/**
 * Remove the "renewal category" feature of version 0.1.0, replaced in 0.2.0
 * by renewal periods per computer type: its tables, list columns and saved searches.
 */
function plugin_renewalplan_drop_categories(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $old_category_itemtype = 'GlpiPlugin\Renewalplan\Category';

    // Best effort: keep the years of 0.1.0 categories named like a computer type
    // (e.g. category "Production" -> computer type "Production").
    if ($DB->tableExists('glpi_plugin_renewalplan_categories') && $DB->tableExists(TypePeriod::getTable())) {
        $periods = TypePeriod::getAll();
        $types   = [];
        foreach ((new ComputerType())->find() as $type) {
            $types[mb_strtolower(trim((string) $type['name']))] = (int) $type['id'];
        }
        $migrated = [];
        foreach ($DB->request(['FROM' => 'glpi_plugin_renewalplan_categories']) as $category) {
            $types_id = $types[mb_strtolower(trim((string) $category['name']))] ?? 0;
            $years    = (int) $category['renewal_years'];
            if ($types_id > 0 && !isset($periods[$types_id]) && $years >= TypePeriod::YEARS_MIN && $years <= TypePeriod::YEARS_MAX) {
                $migrated[$types_id] = $years;
            }
        }
        TypePeriod::saveAll($migrated);
    }

    foreach (['glpi_plugin_renewalplan_computerrenewals', 'glpi_plugin_renewalplan_categories'] as $table) {
        $DB->dropTable($table, true);
    }

    (new DisplayPreference())->deleteByCriteria(['OR' => [
        ['itemtype' => Computer::class, 'num' => 98101],
        ['itemtype' => $old_category_itemtype],
    ]]);
    (new SavedSearch())->deleteByCriteria(['itemtype' => $old_category_itemtype], true);
}

/**
 * ITEM_PURGE hook for computer types.
 */
function plugin_renewalplan_item_purge_computertype(CommonDBTM $item): void
{
    if ($item instanceof ComputerType) {
        TypePeriod::cleanForType($item);
    }
}
