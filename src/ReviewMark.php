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
use Computer;
use DbUtils;
use Glpi\DBAL\QuerySubQuery;
use Session;

/**
 * "To review" mark of a computer in the renewal plan (one row per marked
 * computer). Shared by all users: it records who marked it and when.
 */
final class ReviewMark extends CommonDBTM
{
    public static function getTypeName($nb = 0): string
    {
        return _n('Review mark', 'Review marks', $nb, 'renewalplan');
    }

    /**
     * Who may mark a computer: anyone who sees the renewal plan and the computer.
     */
    public static function canMark(int $computers_id): bool
    {
        return Renewal::canView() && $computers_id > 0 && (new Computer())->can($computers_id, READ);
    }

    /**
     * Mark (or unmark) a computer for review.
     */
    public static function setForComputer(int $computers_id, bool $marked): bool
    {
        $mark = new self();
        $exists = $mark->getFromDBByCrit(['computers_id' => $computers_id]);

        if (!$marked) {
            return !$exists || $mark->delete(['id' => $mark->getID()], true);
        }
        if ($exists) {
            return true;
        }

        return $mark->add([
            'computers_id' => $computers_id,
            'users_id'     => Session::getLoginUserID(),
        ]) !== false;
    }

    /**
     * Criteria matching the marks of the computers in the active entities of the user.
     *
     * @return array<string, mixed>
     */
    private static function getVisibleCriteria(): array
    {
        return [
            'computers_id' => new QuerySubQuery([
                'SELECT' => 'id',
                'FROM'   => Computer::getTable(),
                'WHERE'  => (new DbUtils())->getEntitiesRestrictCriteria(Computer::getTable(), '', '', true),
            ]),
        ];
    }

    /**
     * Number of marked computers the user can see.
     */
    public static function countVisible(): int
    {
        return (new DbUtils())->countElementsInTable(self::getTable(), self::getVisibleCriteria());
    }

    /**
     * Remove the marks of every computer the user can see (end of a review).
     */
    public static function clearVisible(): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        return (bool) $DB->delete(self::getTable(), self::getVisibleCriteria());
    }

    /**
     * ITEM_PURGE hook: remove the mark when a computer is purged.
     */
    public static function cleanForComputer(Computer $computer): void
    {
        (new self())->deleteByCriteria(['computers_id' => $computer->getID()], true);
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
                `computers_id` int {$sign} NOT NULL DEFAULT '0',
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `computers_id` (`computers_id`),
                KEY `users_id` (`users_id`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
            . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
        );
    }
}
