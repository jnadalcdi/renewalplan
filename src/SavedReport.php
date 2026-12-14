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
use User;

/**
 * Saved report of the renewal plan, shared by all users: a saved filter (or
 * every computer), the columns of the list and the paper, under a name, to
 * print it in PDF or export it in CSV with one click.
 */
final class SavedReport extends CommonDBTM
{
    public const NAME_MAX_LENGTH = 100;

    public static function getTypeName($nb = 0): string
    {
        return _n('Saved report', 'Saved reports', $nb, 'renewalplan');
    }

    /**
     * Whether the current user may change or delete a saved report.
     */
    private static function canManage(int $users_id): bool
    {
        return $users_id === (int) Session::getLoginUserID() || Session::haveRight('config', UPDATE);
    }

    /**
     * Valid columns, in the order of the list; none = default columns.
     *
     * @param array<int, mixed> $columns
     *
     * @return array<int, string>
     */
    private static function cleanColumns(array $columns): array
    {
        $keys    = array_keys(Renewal::getReportColumns());
        $columns = array_values(array_intersect($keys, $columns));

        return $columns !== [] ? $columns : Renewal::DEFAULT_REPORT_COLUMNS;
    }

    /**
     * One saved report as an array (null if it does not exist).
     *
     * @return array{id: int, name: string, savedfilters_id: int, filter_name: ?string, filter_missing: bool, filters: array<string, mixed>, columns: array<int, string>, format: string, orientation: string, can_manage: bool, author: string}|null
     */
    public static function getReport(int $id): ?array
    {
        $report = new self();
        if ($id <= 0 || !$report->getFromDB($id)) {
            return null;
        }

        return self::toArray($report->fields);
    }

    /**
     * Every saved report, sorted by name.
     *
     * @return array<int, array{id: int, name: string, savedfilters_id: int, filter_name: ?string, filter_missing: bool, filters: array<string, mixed>, columns: array<int, string>, format: string, orientation: string, can_manage: bool, author: string}>
     */
    public static function getAll(): array
    {
        $list = [];
        foreach ((new self())->find([], ['name']) as $row) {
            $list[] = self::toArray($row);
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: int, name: string, savedfilters_id: int, filter_name: ?string, filter_missing: bool, filters: array<string, mixed>, columns: array<int, string>, format: string, orientation: string, can_manage: bool, author: string}
     */
    private static function toArray(array $row): array
    {
        // The filters of the saved filter as they are now: changing the
        // saved filter changes the report
        $filter_id = (int) $row[SavedFilter::getForeignKeyField()];
        $filter    = new SavedFilter();
        $found     = $filter_id > 0 && $filter->getFromDB($filter_id);
        $filters   = $found ? json_decode((string) $filter->fields['filters'], true) : [];
        $columns   = json_decode((string) $row['columns'], true);

        return [
            'id'              => (int) $row['id'],
            'name'            => (string) $row['name'],
            'savedfilters_id' => $filter_id,
            'filter_name'     => $found ? (string) $filter->fields['name'] : null,
            'filter_missing'  => $filter_id > 0 && !$found,
            'filters'         => is_array($filters) ? $filters : [],
            'columns'         => self::cleanColumns(is_array($columns) ? $columns : []),
            'format'          => in_array($row['format'], Renewal::PDF_FORMATS, true) ? (string) $row['format'] : 'A4',
            'orientation'     => in_array($row['orientation'], Renewal::PDF_ORIENTATIONS, true) ? (string) $row['orientation'] : 'L',
            'can_manage'      => self::canManage((int) $row['users_id']),
            'author'          => (int) $row['users_id'] > 0 ? User::getFriendlyNameById((int) $row['users_id']) : '',
        ];
    }

    /**
     * Create (id 0) or change a saved report.
     *
     * @param array<int, mixed> $columns
     *
     * @return string|null error message, null on success
     */
    public static function saveReport(int $id, string $name, int $savedfilters_id, array $columns, string $format, string $orientation): ?string
    {
        $failed = __('The change could not be saved.', 'renewalplan');
        $name   = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return sprintf(__('The name is required and cannot exceed %d characters.', 'renewalplan'), self::NAME_MAX_LENGTH);
        }
        if ($savedfilters_id < 0 || ($savedfilters_id > 0 && !(new SavedFilter())->getFromDB($savedfilters_id))) {
            return $failed;
        }
        $columns = array_values(array_intersect(array_keys(Renewal::getReportColumns()), $columns));
        if ($columns === []) {
            return __('Tick at least one column.', 'renewalplan');
        }

        $other = new self();
        if ($other->getFromDBByCrit(['name' => $name]) && $other->getID() !== $id) {
            return __('A saved report with this name already exists.', 'renewalplan');
        }

        $input = [
            'name'                            => $name,
            SavedFilter::getForeignKeyField() => $savedfilters_id,
            'columns'                         => json_encode($columns),
            'format'                          => in_array($format, Renewal::PDF_FORMATS, true) ? $format : 'A4',
            'orientation'                     => in_array($orientation, Renewal::PDF_ORIENTATIONS, true) ? $orientation : 'L',
        ];

        $report = new self();
        if ($id > 0) {
            if (!$report->getFromDB($id) || !self::canManage((int) $report->fields['users_id'])) {
                return __('You are not allowed to change this saved report.', 'renewalplan');
            }

            return $report->update(['id' => $id] + $input) ? null : $failed;
        }

        return $report->add(['users_id' => Session::getLoginUserID()] + $input) !== false ? null : $failed;
    }

    public static function deleteManageable(int $id): bool
    {
        $report = new self();

        return $id > 0 && $report->getFromDB($id) && self::canManage((int) $report->fields['users_id'])
            && $report->delete(['id' => $id], true);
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
        $fk   = SavedFilter::getForeignKeyField();
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `$fk` int {$sign} NOT NULL DEFAULT '0',
                `columns` text,
                `format` varchar(10) NOT NULL DEFAULT 'A4',
                `orientation` varchar(1) NOT NULL DEFAULT 'L',
                `date_mod` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `users_id` (`users_id`),
                KEY `name` (`name`),
                KEY `$fk` (`$fk`),
                KEY `date_mod` (`date_mod`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
            . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
        );
    }
}
