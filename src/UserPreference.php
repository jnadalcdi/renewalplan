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

namespace GlpiPlugin\Renewalplan;

use CommonDBTM;
use Session;

/**
 * Preferences of a user in the renewal plan (one row per user): the saved
 * filter that opens by default and the columns of the list. (The report_columns field of 0.14–0.19 is
 * no longer used: the columns belong to the saved reports.)
 */
final class UserPreference extends CommonDBTM
{
    public static function getTypeName($nb = 0): string
    {
        return _n('Preference', 'Preferences', $nb, 'renewalplan');
    }

    /**
     * Preferences row of a user (current user by default), created if missing.
     */
    private static function getRow(?int $users_id = null): ?self
    {
        $users_id ??= (int) Session::getLoginUserID();
        $pref = new self();
        if ($pref->getFromDBByCrit(['users_id' => $users_id])) {
            return $pref;
        }
        if ($pref->add(['users_id' => $users_id, 'report_columns' => '[]']) === false) {
            return null;
        }
        $pref->getFromDB($pref->getID());

        return $pref;
    }

    /**
     * Saved filter that opens by default for the current user (0 = none).
     */
    public static function getDefaultFilterId(): int
    {
        $pref = new self();

        return $pref->getFromDBByCrit(['users_id' => Session::getLoginUserID()])
            ? (int) $pref->fields['plugin_renewalplan_savedfilters_id']
            : 0;
    }

    /**
     * Saved filter that opens by default (0 = none), for the current user or the given one.
     */
    public static function setDefaultFilterId(int $savedfilters_id, ?int $users_id = null): bool
    {
        $pref = self::getRow($users_id);

        return $pref !== null && (
            (int) $pref->fields['plugin_renewalplan_savedfilters_id'] === $savedfilters_id
            || $pref->update(['id' => $pref->getID(), 'plugin_renewalplan_savedfilters_id' => $savedfilters_id])
        );
    }

    /**
     * Columns of the list chosen by the current user, in the list order;
     * the default ones if none chosen.
     *
     * @return array<int, string>
     */
    public static function getListColumns(): array
    {
        $pref = new self();
        if ($pref->getFromDBByCrit(['users_id' => Session::getLoginUserID()])) {
            $columns = json_decode((string) ($pref->fields['list_columns'] ?? ''), true);
            if (is_array($columns)) {
                $columns = array_values(array_intersect(array_keys(Renewal::getListColumns()), $columns));
                if ($columns !== []) {
                    return $columns;
                }
            }
        }

        return Renewal::DEFAULT_LIST_COLUMNS;
    }

    /**
     * Save the columns of the list of the current user; none = default ones.
     *
     * @param array<int, mixed> $columns
     */
    public static function saveListColumns(array $columns): bool
    {
        $value = json_encode(array_values(array_intersect(array_keys(Renewal::getListColumns()), $columns)));
        $pref  = self::getRow();

        return $pref !== null && (
            ($pref->fields['list_columns'] ?? null) === $value
            || $pref->update(['id' => $pref->getID(), 'list_columns' => $value])
        );
    }

    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = self::getTable();
        $fk    = 'plugin_renewalplan_savedfilters_id';
        if ($DB->tableExists($table)) {
            // 0.14.x: no default saved filter yet
            if (!$DB->fieldExists($table, $fk, false)) {
                $DB->doQuery(
                    "ALTER TABLE `$table` ADD `$fk` int " . \DBConnection::getDefaultPrimaryKeySignOption()
                    . " NOT NULL DEFAULT '0' AFTER `report_columns`, ADD KEY `$fk` (`$fk`)",
                );
            }
            // 0.25.0: columns of the list
            if (!$DB->fieldExists($table, 'list_columns', false)) {
                $DB->doQuery("ALTER TABLE `$table` ADD `list_columns` text AFTER `report_columns`");
            }

            return;
        }

        $sign = \DBConnection::getDefaultPrimaryKeySignOption();
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `report_columns` text,
                `list_columns` text,
                `$fk` int {$sign} NOT NULL DEFAULT '0',
                `date_mod` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `users_id` (`users_id`),
                KEY `$fk` (`$fk`),
                KEY `date_mod` (`date_mod`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
            . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
        );
    }
}
