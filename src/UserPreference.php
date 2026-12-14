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
 * Preferences of a user in the renewal plan (one row per user):
 * the columns of the list reports (PDF and CSV).
 */
final class UserPreference extends CommonDBTM
{
    public static function getTypeName($nb = 0): string
    {
        return _n('Preference', 'Preferences', $nb, 'renewalplan');
    }

    /**
     * Report columns chosen by the current user, in the order of
     * Renewal::getReportColumns(); the default ones if none chosen.
     *
     * @return array<int, string>
     */
    public static function getReportColumns(): array
    {
        $pref = new self();
        if ($pref->getFromDBByCrit(['users_id' => Session::getLoginUserID()])) {
            $columns = json_decode((string) $pref->fields['report_columns'], true);
            if (is_array($columns)) {
                $columns = self::cleanColumns($columns);
                if ($columns !== []) {
                    return $columns;
                }
            }
        }

        return Renewal::DEFAULT_REPORT_COLUMNS;
    }

    /**
     * Save the report columns of the current user; an empty list restores the defaults.
     *
     * @param array<int, mixed> $columns
     */
    public static function saveReportColumns(array $columns): bool
    {
        $value = json_encode(self::cleanColumns($columns)); // [] = default columns
        $pref  = new self();

        if ($pref->getFromDBByCrit(['users_id' => Session::getLoginUserID()])) {
            return $pref->fields['report_columns'] === $value
                || $pref->update(['id' => $pref->getID(), 'report_columns' => $value]);
        }

        return $pref->add([
            'users_id'       => Session::getLoginUserID(),
            'report_columns' => $value,
        ]) !== false;
    }

    /**
     * Known columns only, without repeats, in the reference order.
     *
     * @param array<int, mixed> $columns
     *
     * @return array<int, string>
     */
    private static function cleanColumns(array $columns): array
    {
        return array_values(array_intersect(array_keys(Renewal::getReportColumns()), $columns));
    }

    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = self::getTable();
        if ($DB->tableExists($table)) {
            return;
        }

        $sign = \DBConnection::getDefaultPrimaryKeySignOption();
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `report_columns` text,
                `date_mod` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `users_id` (`users_id`),
                KEY `date_mod` (`date_mod`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
            . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
        );
    }
}
