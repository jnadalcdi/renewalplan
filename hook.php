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

use GlpiPlugin\Renewalplan\Area;
use GlpiPlugin\Renewalplan\AreaTypePeriod;
use GlpiPlugin\Renewalplan\ComputerArea;
use GlpiPlugin\Renewalplan\Config;
use GlpiPlugin\Renewalplan\LicenseAlert;
use GlpiPlugin\Renewalplan\ReviewMark;
use GlpiPlugin\Renewalplan\SavedFilter;
use GlpiPlugin\Renewalplan\SavedReport;
use GlpiPlugin\Renewalplan\UserPreference;

/** Itemtype of the 0.1.x "renewal category" dropdown, renamed to Area in 0.3.0. */
const PLUGIN_RENEWALPLAN_OLD_CATEGORY_ITEMTYPE = 'GlpiPlugin\Renewalplan\Category';

/**
 * Plugin install / upgrade process (idempotent: safe to run again).
 */
function plugin_renewalplan_install(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    $areas = Area::getTable();
    $links = ComputerArea::getTable();
    $fk    = Area::getForeignKeyField();

    // Upgrade from 0.1.x: its "renewal categories" were areas of use; keep
    // them and the computer assignments. Each step is checked on its own so
    // that a migration interrupted halfway can be resumed by running it again.
    if ($DB->tableExists('glpi_plugin_renewalplan_computerrenewals') && !$DB->tableExists($links)) {
        $DB->doQuery("RENAME TABLE `glpi_plugin_renewalplan_computerrenewals` TO `$links`");
    }
    if ($DB->tableExists($links) && $DB->fieldExists($links, 'plugin_renewalplan_categories_id', false)) {
        $DB->doQuery(
            "ALTER TABLE `$links`
                CHANGE `plugin_renewalplan_categories_id` `$fk` int "
                . DBConnection::getDefaultPrimaryKeySignOption() . " NOT NULL DEFAULT '0',
                DROP INDEX `plugin_renewalplan_categories_id`,
                ADD KEY `$fk` (`$fk`)",
        );
    }

    if (!$DB->tableExists($areas)) {
        if ($DB->tableExists('glpi_plugin_renewalplan_categories')) {
            $DB->doQuery("RENAME TABLE `glpi_plugin_renewalplan_categories` TO `$areas`");
            $DB->update('glpi_displaypreferences', ['itemtype' => Area::class], ['itemtype' => PLUGIN_RENEWALPLAN_OLD_CATEGORY_ITEMTYPE]);
            $DB->update('glpi_savedsearches', ['itemtype' => Area::class], ['itemtype' => PLUGIN_RENEWALPLAN_OLD_CATEGORY_ITEMTYPE]);
        } else {
            plugin_renewalplan_create_areas();
        }
    }

    ComputerArea::install();
    AreaTypePeriod::install();
    ReviewMark::install();
    UserPreference::install();
    SavedFilter::install(); // after UserPreference: moves the default filters there
    SavedReport::install();
    LicenseAlert::install();

    // 0.2.x periods per computer type, replaced by areas of use
    $DB->dropTable('glpi_plugin_renewalplan_typeperiods', true);

    // Drop example settings of version 0.0.1
    Config::deleteObsoleteValues();
    Config::install();

    return true;
}

/**
 * Create the areas table with the default areas of use.
 */
function plugin_renewalplan_create_areas(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $table = Area::getTable();
    $sign  = DBConnection::getDefaultPrimaryKeySignOption();
    $DB->doQuery(
        "CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `renewal_years` int NOT NULL DEFAULT '6',
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `name` (`name`),
            KEY `date_mod` (`date_mod`),
            KEY `date_creation` (`date_creation`)
        ) ENGINE=InnoDB DEFAULT CHARSET=" . DBConnection::getDefaultCharset()
        . ' COLLATE=' . DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
    );

    $area = new Area();
    foreach (
        [
            [__('Office', 'renewalplan'), 6],
            [__('Technical office', 'renewalplan'), 8],
            [__('Production', 'renewalplan'), 10],
        ] as [$name, $years]
    ) {
        $area->add(['name' => $name, 'renewal_years' => $years]);
    }
}

/**
 * Plugin uninstall process: removes the plugin tables and settings.
 * Computers, computer types and states are not modified.
 */
function plugin_renewalplan_uninstall(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach (
        [
            AreaTypePeriod::getTable(),
            ComputerArea::getTable(),
            ReviewMark::getTable(),
            SavedFilter::getTable(),
            SavedReport::getTable(),
            UserPreference::getTable(),
            Area::getTable(),
            // older versions
            'glpi_plugin_renewalplan_typeperiods',
            'glpi_plugin_renewalplan_computerrenewals',
            'glpi_plugin_renewalplan_categories',
        ] as $table
    ) {
        $DB->dropTable($table, true);
    }

    LicenseAlert::uninstall();

    (new DisplayPreference())->deleteByCriteria(['OR' => [
        ['itemtype' => Computer::class, 'num' => ComputerArea::SEARCH_OPTION],
        ['itemtype' => [Area::class, PLUGIN_RENEWALPLAN_OLD_CATEGORY_ITEMTYPE]],
    ]]);
    (new SavedSearch())->deleteByCriteria(['itemtype' => [Area::class, PLUGIN_RENEWALPLAN_OLD_CATEGORY_ITEMTYPE]], true);

    Config::uninstall();

    return true;
}

/**
 * Dropdowns managed in Setup > Dropdowns.
 *
 * @return array<class-string, string>
 */
function plugin_renewalplan_getDropdown(): array
{
    return [Area::class => Area::getTypeName(Session::getPluralNumber())];
}

/**
 * Massive actions added to core itemtypes.
 *
 * @return array<string, string>
 */
function plugin_renewalplan_MassiveActions($itemtype): array
{
    if ($itemtype === Computer::class && Computer::canUpdate()) {
        return [
            ComputerArea::class . MassiveAction::CLASS_ACTION_SEPARATOR . ComputerArea::MA_ASSIGN
                => __s('Assign area of use', 'renewalplan'),
        ];
    }

    return [];
}

/**
 * Search options added to core itemtypes.
 *
 * @return array<int, array<string, mixed>>
 */
function plugin_renewalplan_getAddSearchOptionsNew($itemtype): array
{
    if ($itemtype === Computer::class) {
        return ComputerArea::getComputerSearchOptions();
    }

    return [];
}

/**
 * ITEM_PURGE hook for computers.
 */
function plugin_renewalplan_item_purge_computer(CommonDBTM $item): void
{
    if ($item instanceof Computer) {
        ComputerArea::cleanForComputer($item);
        ReviewMark::cleanForComputer($item);
    }
}

/**
 * ITEM_PURGE hook for computer types.
 */
function plugin_renewalplan_item_purge_softwarelicense(CommonDBTM $item): void
{
    if ($item instanceof SoftwareLicense) {
        LicenseAlert::cleanForLicense($item);
    }
}

function plugin_renewalplan_item_purge_computertype(CommonDBTM $item): void
{
    if ($item instanceof ComputerType) {
        AreaTypePeriod::cleanForType($item);
    }
}
