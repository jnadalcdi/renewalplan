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

use GlpiPlugin\Renewalplan\Category;
use GlpiPlugin\Renewalplan\ComputerRenewal;
use GlpiPlugin\Renewalplan\Config;

/**
 * Plugin install / upgrade process (idempotent: safe to run again).
 */
function plugin_renewalplan_install(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();

    $categories = Category::getTable();
    $links      = ComputerRenewal::getTable();
    $fk         = Category::getForeignKeyField();

    if (!$DB->tableExists($categories)) {
        $DB->doQuery(
            "CREATE TABLE `$categories` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC",
        );

        // Default categories (editable in Setup > Dropdowns > Renewal categories)
        $category = new Category();
        foreach (
            [
                [__('Office', 'renewalplan'), 6],
                [__('Technical office', 'renewalplan'), 8],
                [__('Production', 'renewalplan'), 10],
            ] as [$name, $years]
        ) {
            $category->add(['name' => $name, 'renewal_years' => $years]);
        }
    }

    if (!$DB->tableExists($links)) {
        $DB->doQuery(
            "CREATE TABLE `$links` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `computers_id` int {$sign} NOT NULL DEFAULT '0',
                `$fk` int {$sign} NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `computers_id` (`computers_id`),
                KEY `$fk` (`$fk`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC",
        );
    }

    // Drop example settings of version 0.0.1
    Config::deleteObsoleteValues();
    Config::install();

    return true;
}

/**
 * Plugin uninstall process: removes the plugin tables and settings.
 */
function plugin_renewalplan_uninstall(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach ([ComputerRenewal::getTable(), Category::getTable()] as $table) {
        if ($DB->tableExists($table)) {
            $DB->dropTable($table);
        }
    }

    // Columns added to lists by the plugin
    (new DisplayPreference())->deleteByCriteria(['OR' => [
        ['itemtype' => Computer::class, 'num' => 98101],
        ['itemtype' => Category::class],
    ]]);
    (new SavedSearch())->deleteByCriteria(['itemtype' => Category::class], true);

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
    return [Category::class => Category::getTypeName(Session::getPluralNumber())];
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
            ComputerRenewal::class . MassiveAction::CLASS_ACTION_SEPARATOR . ComputerRenewal::MA_ASSIGN
                => __s('Assign renewal category', 'renewalplan'),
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
        return ComputerRenewal::getComputerSearchOptions();
    }

    return [];
}

/**
 * ITEM_PURGE hook for computers.
 */
function plugin_renewalplan_item_purge_computer(CommonDBTM $item): void
{
    if ($item instanceof Computer) {
        ComputerRenewal::cleanForComputer($item);
    }
}
