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

    /** Report of the "List" tab: a saved filter and columns */
    public const KIND_LIST = 'list';

    /** Report of the "Summaries" tab: boxes and lines of the park boxes */
    public const KIND_SUMMARIES = 'summaries';

    public static function getTypeName($nb = 0): string
    {
        return _n('Saved report', 'Saved reports', $nb, 'renewalplan');
    }

    /**
     * Whether the current user may create, change or delete saved reports:
     * only super-admins (GLPI setup right). Everyone may print them.
     */
    public static function canManage(): bool
    {
        return Session::haveRight('config', UPDATE);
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
     * Valid settings of a summaries report: boxes in their order (all if
     * none) and the lines of the park boxes (ids, -1 = without; none = all).
     *
     * @param array<string, mixed> $summaries
     *
     * @return array{reports: array<int, string>, pick_type: array<int, int>, pick_area: array<int, int>}
     */
    private static function cleanSummaries(array $summaries): array
    {
        $boxes   = array_keys(Renewal::getPdfReportTitles());
        $reports = array_values(array_intersect($boxes, (array) ($summaries['reports'] ?? [])));
        $ids     = static fn(string $key): array => array_values(array_unique(array_filter(
            array_map('intval', array_filter((array) ($summaries[$key] ?? []), 'is_scalar')),
            static fn(int $id): bool => $id > 0 || $id === -1,
        )));

        return [
            'reports'   => $reports !== [] ? $reports : $boxes,
            'pick_type' => $ids('pick_type'),
            'pick_area' => $ids('pick_area'),
            // Park by age: only the lines chosen for the park boxes (default, as
            // before this option) and / or only the computers marked to renew
            'age_picked' => !array_key_exists('age_picked', $summaries) || !empty($summaries['age_picked']),
            'age_marked' => !empty($summaries['age_marked']),
        ];
    }

    /**
     * One saved report as an array (null if it does not exist).
     *
     * @return array{id: int, kind: string, name: string, savedfilters_id: int, filter_name: ?string, filter_missing: bool, filters: array<string, mixed>, columns: array<int, string>, group_by: string, summaries: array{reports: array<int, string>, pick_type: array<int, int>, pick_area: array<int, int>}, format: string, orientation: string, can_manage: bool, author: string}|null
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
     * @return array<int, array{id: int, kind: string, name: string, savedfilters_id: int, filter_name: ?string, filter_missing: bool, filters: array<string, mixed>, columns: array<int, string>, group_by: string, summaries: array{reports: array<int, string>, pick_type: array<int, int>, pick_area: array<int, int>}, format: string, orientation: string, can_manage: bool, author: string}>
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
     * @return array{id: int, kind: string, name: string, savedfilters_id: int, filter_name: ?string, filter_missing: bool, filters: array<string, mixed>, columns: array<int, string>, group_by: string, summaries: array{reports: array<int, string>, pick_type: array<int, int>, pick_area: array<int, int>}, format: string, orientation: string, can_manage: bool, author: string}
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
        $summaries = json_decode((string) ($row['summaries'] ?? ''), true);

        return [
            'id'              => (int) $row['id'],
            'kind'            => ($row['kind'] ?? '') === self::KIND_SUMMARIES ? self::KIND_SUMMARIES : self::KIND_LIST,
            'name'            => (string) $row['name'],
            'savedfilters_id' => $filter_id,
            'filter_name'     => $found ? (string) $filter->fields['name'] : null,
            'filter_missing'  => $filter_id > 0 && !$found,
            'filters'         => is_array($filters) ? $filters : [],
            'columns'         => self::cleanColumns(is_array($columns) ? $columns : []),
            'group_by'        => array_key_exists((string) ($row['group_by'] ?? ''), Renewal::getReportGroups()) ? (string) $row['group_by'] : '',
            'summaries'       => self::cleanSummaries(is_array($summaries) ? $summaries : []),
            'format'          => in_array($row['format'], Renewal::PDF_FORMATS, true) ? (string) $row['format'] : 'A4',
            'orientation'     => in_array($row['orientation'], Renewal::PDF_ORIENTATIONS, true) ? (string) $row['orientation'] : 'L',
            'can_manage'      => self::canManage(),
            'author'          => (int) $row['users_id'] > 0 ? User::getFriendlyNameById((int) $row['users_id']) : '',
        ];
    }

    /**
     * Create (id 0) or change a saved report: of the list (saved filter and
     * columns) or of the summaries (boxes and lines).
     *
     * @param array<int, mixed>    $columns   list report
     * @param array<string, mixed> $summaries summaries report: reports[], pick_type[], pick_area[]
     *
     * @return string|null error message, null on success
     */
    public static function saveReport(int $id, string $kind, string $name, int $savedfilters_id, array $columns, array $summaries, string $format, string $orientation, string $group_by = ''): ?string
    {
        $failed = __('The change could not be saved.', 'renewalplan');
        if (!self::canManage()) {
            return __('Only super-admins can create or change saved reports.', 'renewalplan');
        }
        $name   = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return sprintf(__('The name is required and cannot exceed %d characters.', 'renewalplan'), self::NAME_MAX_LENGTH);
        }
        if ($savedfilters_id < 0 || ($savedfilters_id > 0 && !(new SavedFilter())->getFromDB($savedfilters_id))) {
            return $failed;
        }
        $kind = $kind === self::KIND_SUMMARIES ? self::KIND_SUMMARIES : self::KIND_LIST;
        if ($kind === self::KIND_SUMMARIES) {
            if (array_intersect(array_keys(Renewal::getPdfReportTitles()), (array) ($summaries['reports'] ?? [])) === []) {
                return __('Tick at least one summary to print.', 'renewalplan');
            }
            $savedfilters_id = 0;
            $columns         = Renewal::DEFAULT_REPORT_COLUMNS;
            $summaries       = self::cleanSummaries($summaries);
        } else {
            $columns = array_values(array_intersect(array_keys(Renewal::getReportColumns()), $columns));
            if ($columns === []) {
                return __('Tick at least one column.', 'renewalplan');
            }
            $summaries = [];
        }
        $group_by = $kind === self::KIND_LIST && array_key_exists($group_by, Renewal::getReportGroups()) ? $group_by : '';

        $other = new self();
        if ($other->getFromDBByCrit(['name' => $name]) && $other->getID() !== $id) {
            return __('A saved report with this name already exists.', 'renewalplan');
        }

        $input = [
            'kind'                            => $kind,
            'name'                            => $name,
            SavedFilter::getForeignKeyField() => $savedfilters_id,
            'summaries'                       => json_encode($summaries),
            'group_by'                        => $group_by,
            'columns'                         => json_encode($columns),
            'format'                          => in_array($format, Renewal::PDF_FORMATS, true) ? $format : 'A4',
            'orientation'                     => in_array($orientation, Renewal::PDF_ORIENTATIONS, true) ? $orientation : 'L',
        ];

        $report = new self();
        if ($id > 0) {
            if (!$report->getFromDB($id)) {
                return $failed;
            }

            return $report->update(['id' => $id] + $input) ? null : $failed;
        }

        return $report->add(['users_id' => Session::getLoginUserID()] + $input) !== false ? null : $failed;
    }

    public static function deleteManageable(int $id): bool
    {
        $report = new self();

        return self::canManage() && $id > 0 && $report->getFromDB($id)
            && $report->delete(['id' => $id], true);
    }

    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = self::getTable();
        if ($DB->tableExists($table)) {
            // 0.20.0: reports of the "Summaries" tab
            if (!$DB->fieldExists($table, 'kind', false)) {
                $DB->doQuery("ALTER TABLE `$table` ADD `kind` varchar(20) NOT NULL DEFAULT 'list' AFTER `users_id`, ADD `summaries` text AFTER `columns`, ADD KEY `kind` (`kind`)");
            }
            // 0.23.0: list reports split into blocks
            if (!$DB->fieldExists($table, 'group_by', false)) {
                $DB->doQuery("ALTER TABLE `$table` ADD `group_by` varchar(20) NOT NULL DEFAULT '' AFTER `columns`");
            }

            return;
        }
        $sign = \DBConnection::getDefaultPrimaryKeySignOption();
        $fk   = SavedFilter::getForeignKeyField();
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `kind` varchar(20) NOT NULL DEFAULT 'list',
                `name` varchar(255) NOT NULL DEFAULT '',
                `$fk` int {$sign} NOT NULL DEFAULT '0',
                `columns` text,
                `group_by` varchar(20) NOT NULL DEFAULT '',
                `summaries` text,
                `format` varchar(10) NOT NULL DEFAULT 'A4',
                `orientation` varchar(1) NOT NULL DEFAULT 'L',
                `date_mod` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `users_id` (`users_id`),
                KEY `kind` (`kind`),
                KEY `name` (`name`),
                KEY `$fk` (`$fk`),
                KEY `date_mod` (`date_mod`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
            . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
        );
    }
}
