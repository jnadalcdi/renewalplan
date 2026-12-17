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

use CommonGLPI;
use Computer;
use ComputerModel;
use ComputerType;
use DateTimeImmutable;
use DbUtils;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;
use Html;
use Infocom;
use Location;
use Manufacturer;
use OperatingSystem;
use RuntimeException;
use Session;
use User;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renewal plan: computes the expiry date of each computer from its purchase
 * date (Financial information) and the renewal period of its area of use
 * (or the exception for its area + computer type), and
 * renders the renewal dashboard (Assets > Renewal plan).
 */
final class Renewal extends CommonGLPI
{
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_SOON    = 'soon';
    public const STATUS_OK      = 'ok';
    public const STATUS_NODATA  = 'nodata';

    /** Area / type filter value meaning "without area" / "without type". */
    public const AREA_NONE = -1;
    public const TYPE_NONE = -1;

    /** Default and allowed numbers of rows per page of the list. */
    public const PAGE_SIZE  = 50;
    public const PAGE_SIZES = [25, 50, 100, 200, 500];

    /** PDF export: paper sizes and orientations offered (GLPIPDF / TCPDF codes). */
    /** Highlighter yellow of the computers chosen to renew (as public/css/renewalplan.css) */
    public const RENEW_HIGHLIGHT = '#fff44f';

    /** "To renew" filter: all computers, only the marked ones, only the others */
    public const REVIEW_ALL        = 0;
    public const REVIEW_MARKED     = 1;
    public const REVIEW_NOT_MARKED = 2;

    public const PDF_FORMATS      = ['A4', 'A3'];
    public const PDF_ORIENTATIONS = ['L', 'P'];

    /** Session key remembering the rows per page chosen by the user. */
    private const SESSION_PAGE_SIZE = 'plugin_renewalplan_page_size';

    /** Sortable columns of the list (sort=area,-expiry: several levels, "-" = descending). */
    private const SORTS = ['review', 'status', 'name', 'area', 'type', 'location', 'user', 'serial', 'buy_date', 'age', 'expiry'];

    /** Maximum number of sort levels. */
    private const SORT_LEVELS = 4;

    public static $rightname = 'computer';

    public static function getTypeName($nb = 0): string
    {
        return __('Renewal plan', 'renewalplan');
    }

    public static function getMenuName(): string
    {
        return __('Computer renewal plan', 'renewalplan');
    }

    public static function getIcon(): string
    {
        return 'ti ti-calendar-repeat';
    }

    /**
     * Purchase and renewal dates come from Financial information, so the
     * infocom READ right is required in addition to computer READ.
     */
    public static function canView(): bool
    {
        return Session::haveRight('computer', READ) && Session::haveRight('infocom', READ);
    }

    /**
     * @return array<string, string>
     */
    public static function getStatusLabels(): array
    {
        return [
            self::STATUS_EXPIRED => __('Expired', 'renewalplan'),
            self::STATUS_SOON    => __('Expiring soon', 'renewalplan'),
            self::STATUS_OK      => __('Up to date', 'renewalplan'),
            self::STATUS_NODATA  => __('Missing data', 'renewalplan'),
        ];
    }

    /**
     * Bootstrap contextual color of each status (row and badge).
     *
     * @return array<string, string>
     */
    public static function getStatusColors(): array
    {
        return [
            self::STATUS_EXPIRED => 'danger',
            self::STATUS_SOON    => 'warning',
            self::STATUS_OK      => 'success',
            self::STATUS_NODATA  => 'secondary',
        ];
    }

    /**
     * Tabler icon of each status.
     *
     * @return array<string, string>
     */
    public static function getStatusIcons(): array
    {
        return [
            self::STATUS_EXPIRED => 'ti ti-alert-octagon',
            self::STATUS_SOON    => 'ti ti-alert-triangle',
            self::STATUS_OK      => 'ti ti-circle-check',
            self::STATUS_NODATA  => 'ti ti-help-circle',
        ];
    }

    /**
     * Rows per page: remembered in the session when chosen, so the list
     * keeps it when opened again from the menu.
     *
     * @param array<string, mixed> $params query string
     *
     * @return array<string, mixed>
     */
    public static function applyRememberedPageSize(array $params): array
    {
        $limit = is_scalar($params['limit'] ?? null) ? (int) $params['limit'] : 0;
        if (in_array($limit, self::PAGE_SIZES, true)) {
            $_SESSION[self::SESSION_PAGE_SIZE] = $limit;
        } elseif (in_array($_SESSION[self::SESSION_PAGE_SIZE] ?? null, self::PAGE_SIZES, true)) {
            $params['limit'] = $_SESSION[self::SESSION_PAGE_SIZE];
        }

        return $params;
    }

    /**
     * Sanitize dashboard filters coming from the query string.
     *
     * @param array<string, mixed> $params
     *
     * @return array{q: string, area: array<int, int>, type: array<int, int>, locations_id: int, os: string, os_not: bool, status: array<int, string>, year: int, review: int, edit: bool, sort: string, page: int, limit: int}
     */
    public static function getFilters(array $params): array
    {
        $string = static fn(string $key): string => is_string($params[$key] ?? null) ? trim($params[$key]) : '';
        $int    = static fn(string $key): int => is_scalar($params[$key] ?? null) ? (int) $params[$key] : 0;

        // Several areas / types: area[]=1&area[]=-1 (a single value is also accepted)
        $ids = static function (string $key) use ($params): array {
            $values = $params[$key] ?? [];
            $values = is_array($values) ? $values : [$values];
            $ids    = [];
            foreach ($values as $value) {
                $id = is_scalar($value) ? (int) $value : 0;
                if ($id > 0 || $id === -1) { // -1 = without area / type
                    $ids[$id] = $id;
                }
            }
            sort($ids);

            return array_values($ids);
        };

        // Several statuses: status[]=expired&status[]=soon (a single value is also accepted)
        $statuses = $params['status'] ?? [];
        $statuses = is_array($statuses) ? $statuses : [$statuses];
        $status   = array_values(array_intersect(array_keys(self::getStatusLabels()), array_filter($statuses, 'is_string')));
        $sort   = $string('sort');

        // Age in years: '' = all, 'none' = without purchase date, 0..AGE_COLUMNS
        // (the last one also holds the older ones)
        $age = $string('age');
        if ($age !== 'none') {
            $age = ctype_digit($age) ? (string) min((int) $age, self::AGE_COLUMNS) : '';
        }

        // Sort chosen in the filter form: sort_by[] / sort_dir[] (one pair per level)
        if (is_array($params['sort_by'] ?? null)) {
            $dirs   = is_array($params['sort_dir'] ?? null) ? $params['sort_dir'] : [];
            $levels = [];
            foreach ($params['sort_by'] as $i => $key) {
                if (is_string($key) && $key !== '') {
                    $levels[] = (($dirs[$i] ?? '') === 'desc' ? '-' : '') . $key;
                }
            }
            $sort = implode(',', $levels);
        }

        return [
            'q'            => mb_substr($string('q'), 0, 100),
            'area'         => $ids('area'),
            'type'         => $ids('type'),
            'locations_id' => max(0, $int('locations_id')),
            // Operating system: text it contains, or does not contain (os_not)
            'os'           => mb_substr($string('os'), 0, 100),
            'os_not'       => $int('os_not') === 1,
            'status'       => $status,
            'year'         => max(0, $int('year')),
            'age'          => $age,
            // 1 = only marked to renew, 2 = only not marked, 0 = all
            'review'       => in_array($int('review'), [self::REVIEW_MARKED, self::REVIEW_NOT_MARKED], true) ? $int('review') : self::REVIEW_ALL,
            'edit'         => $int('edit') === 1,
            'sort'         => self::parseSort($sort, $string('order')),
            'page'         => max(1, $int('page')),
            'limit'        => in_array($int('limit'), self::PAGE_SIZES, true) ? $int('limit') : self::PAGE_SIZE,
        ];
    }

    /**
     * Expiry date and status for a purchase date and a renewal period.
     *
     * @return array{expiry: ?string, status: string, months_left: ?int}
     */
    public static function compute(?string $buy_date, ?int $renewal_years, DateTimeImmutable $today, int $warning_months): array
    {
        if (empty($buy_date) || empty($renewal_years) || $renewal_years < 1) {
            return ['expiry' => null, 'status' => self::STATUS_NODATA, 'months_left' => null];
        }

        $purchase = DateTimeImmutable::createFromFormat('!Y-m-d', substr($buy_date, 0, 10));
        if ($purchase === false) {
            return ['expiry' => null, 'status' => self::STATUS_NODATA, 'months_left' => null];
        }

        $expiry = $purchase->modify(sprintf('+%d years', $renewal_years));
        if ($expiry->format('m') !== $purchase->format('m')) {
            // Bought on 29 February: renew on 28 February, not 1 March.
            $expiry = $expiry->modify('last day of previous month');
        }
        $diff   = $today->diff($expiry);
        $months = ($diff->y * 12 + $diff->m) * ($diff->invert ? -1 : 1);

        if ($expiry < $today) {
            $status = self::STATUS_EXPIRED;
        } elseif ($expiry <= $today->modify(sprintf('+%d months', $warning_months))) {
            $status = self::STATUS_SOON;
        } else {
            $status = self::STATUS_OK;
        }

        return ['expiry' => $expiry->format('Y-m-d'), 'status' => $status, 'months_left' => $months];
    }

    /**
     * Human readable remaining time, e.g. "2 years 3 months left" or "Expired 5 months ago".
     */
    public static function formatRemaining(?int $months, string $status): string
    {
        if ($months === null) {
            return '';
        }

        if ($months === 0) {
            return $status === self::STATUS_EXPIRED
                ? __('Expired less than a month ago', 'renewalplan')
                : __('Less than a month left', 'renewalplan');
        }

        $abs   = abs($months);
        $years = intdiv($abs, 12);
        $rest  = $abs % 12;
        $parts = [];
        if ($years > 0) {
            $parts[] = sprintf(_n('%d year', '%d years', $years, 'renewalplan'), $years);
        }
        if ($rest > 0) {
            $parts[] = sprintf(_n('%d month', '%d months', $rest, 'renewalplan'), $rest);
        }
        $duration = implode(' ', $parts);

        if ($status === self::STATUS_EXPIRED) {
            return sprintf(__('Expired %s ago', 'renewalplan'), $duration);
        }

        return sprintf(__('%s left', 'renewalplan'), $duration);
    }

    /**
     * Renewal data of a single computer (used by the computer tab).
     *
     * @return array<string, mixed>|null
     */
    public static function computeForComputer(int $computers_id): ?array
    {
        $rows = self::fetchRows(['glpi_computers.id' => $computers_id], false);

        return $rows[0] ?? null;
    }

    /**
     * Data of the "Summaries" tab: the whole park (entities of the user,
     * without the excluded states), whatever the filters of the list.
     *
     * @return array{matrix: array<string, mixed>, type_summary: array<int, array<string, mixed>>, area_summary: array<int, array<string, mixed>>}
     */
    public static function getSummaryData(): array
    {
        $rows = self::fetchRows([], true);

        return [
            'matrix'       => self::buildMatrix($rows),
            'type_summary' => self::buildGroupSummary($rows, 'type_id', 'type'),
            'area_summary' => self::buildGroupSummary($rows, 'area_id', 'area'),
            'age_summary'  => self::buildAgeSummary($rows),
        ];
    }

    /**
     * Percentage and colour of each age cell of a line of the age summary.
     *
     * @param array<string, mixed> $line
     *
     * @return array<string, mixed>
     */
    private static function finishAgeLine(array $line): array
    {
        $last            = self::AGE_COLUMNS;
        $line['due_pct'] = $line['total'] > 0 ? Html::formatNumber($line['due'] * 100 / $line['total'], false, 1) . ' %' : '—';
        $line['cells']   = [];
        foreach ($line['ages'] as $age => $count) {
            $years = $line['years'];
            $line['cells'][] = [
                'count' => $count,
                'state' => match (true) {
                    $years === null                                               => '',
                    $age >= $years                                                => 'due',
                    $age === $years - 1 || ($age === $last && $years - 1 > $last) => 'next',
                    default                                                       => '',
                },
            ];
        }

        return $line;
    }

    /**
     * A type line or the total of the age summary added up again from some lines.
     *
     * @param array<string, mixed>             $base
     * @param array<int, array<string, mixed>> $lines
     *
     * @return array<string, mixed>
     */
    private static function sumAgeLines(array $base, array $lines): array
    {
        $base['ages'] = array_fill(0, count($base['ages']), 0);
        foreach (['no_age', 'total', 'due', 'renew'] as $key) {
            $base[$key] = 0;
        }
        foreach ($lines as $line) {
            foreach ($line['ages'] as $age => $count) {
                $base['ages'][$age] += $count;
            }
            foreach (['no_age', 'total', 'due', 'renew'] as $key) {
                $base[$key] += $line[$key];
            }
        }

        return self::finishAgeLine($base);
    }

    /**
     * Age summary counting only the computers marked to renew: area lines
     * without any left out, type lines and total added up again.
     *
     * @param array{columns: array<int, string>, groups: array<int, array<string, mixed>>, total: array<string, mixed>} $summary
     *
     * @return array{columns: array<int, string>, groups: array<int, array<string, mixed>>, total: array<string, mixed>}
     */
    private static function markedAgeSummary(array $summary): array
    {
        $groups = [];
        $all    = [];
        foreach ($summary['groups'] as $group) {
            $lines = [];
            foreach ($group['lines'] as $line) {
                if ($line['renew'] > 0) {
                    $lines[] = self::finishAgeLine(array_merge($line, $line['marked'], ['total' => $line['renew']]));
                }
            }
            if ($lines !== []) {
                $group['lines'] = $lines;
                $groups[]       = self::sumAgeLines($group, $lines);
                array_push($all, ...$lines);
            }
        }

        return ['columns' => $summary['columns'], 'groups' => $groups, 'total' => self::sumAgeLines($summary['total'], $all)];
    }

    /**
     * Age summary with only the types and areas ticked in the park boxes
     * (all if none ticked): type lines and total added up again.
     *
     * @param array{columns: array<int, string>, groups: array<int, array<string, mixed>>, total: array<string, mixed>} $summary
     * @param array<int, int> $types ticked types (-1 = without type)
     * @param array<int, int> $areas ticked areas
     *
     * @return array{columns: array<int, string>, groups: array<int, array<string, mixed>>, total: array<string, mixed>}
     */
    private static function restrictAgeSummary(array $summary, array $types, array $areas): array
    {
        if ($types === [] && $areas === []) {
            return $summary;
        }
        $sum = [self::class, 'sumAgeLines'];

        $groups = [];
        foreach ($summary['groups'] as $group) {
            if ($types !== [] && !in_array($group['id'] === 0 ? self::TYPE_NONE : $group['id'], $types, true)) {
                continue;
            }
            $group['lines'] = array_values(array_filter(
                $group['lines'],
                static fn(array $line): bool => $areas === [] || in_array($line['id'], $areas, true),
            ));
            if ($group['lines'] !== []) {
                $groups[] = $sum($group, $group['lines']);
            }
        }

        return ['columns' => $summary['columns'], 'groups' => $groups, 'total' => $sum($summary['total'], $groups)];
    }

    /**
     * Values of the age filter: each age in years (the last one also holds
     * the older ones) and without purchase date.
     *
     * @return array<string, string>
     */
    public static function getAgeOptions(): array
    {
        $options = [];
        foreach (range(0, self::AGE_COLUMNS) as $age) {
            $options[(string) $age] = $age === self::AGE_COLUMNS ? $age . '+' : (string) $age;
        }
        $options['none'] = __('Without purchase date', 'renewalplan');

        return $options;
    }

    /** Age summary: one column per year of age up to this one, which also holds the older ones. */
    public const AGE_COLUMNS = 10;

    /**
     * Computers per age in years, per computer type and, below each type,
     * per area of use (computers without area left out): how many have each
     * age, how many have reached the renewal period of their area (or of
     * the exception of their type) and their percentage, and how many are
     * marked to renew. Each age cell of an area line says whether that age
     * is the renewal period or more ("due") or the year before ("next");
     * type lines have no period (it depends on the area).
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array{columns: array<int, string>, groups: array<int, array<string, mixed>>, total: array<string, mixed>}
     */
    private static function buildAgeSummary(array $rows): array
    {
        $last    = self::AGE_COLUMNS;
        $columns = array_map('strval', range(0, $last - 1));
        $columns[] = $last . '+';

        $empty = static fn(string $name, ?int $years, bool $exception = false): array => [
            'name'      => $name,
            'years'     => $years,
            'exception' => $exception,
            'ages'      => array_fill(0, $last + 1, 0),
            'no_age'    => 0,
            'total'     => 0,
            'due'       => 0,
            'renew'     => 0,
            // Only the computers marked to renew (check "Only marked to renew" on screen)
            'marked'    => ['ages' => array_fill(0, $last + 1, 0), 'no_age' => 0, 'due' => 0],
        ];
        $add = static function (array $line, array $row) use ($last): array {
            $line['total']++;
            if ($row['age'] === null) {
                $line['no_age']++;
            } else {
                $line['ages'][min($last, max(0, (int) $row['age']))]++;
            }
            if ($row['status'] === self::STATUS_EXPIRED) {
                $line['due']++;
            }
            if ($row['review']) {
                $line['renew']++;
                if ($row['age'] === null) {
                    $line['marked']['no_age']++;
                } else {
                    $line['marked']['ages'][min($last, max(0, (int) $row['age']))]++;
                }
                if ($row['status'] === self::STATUS_EXPIRED) {
                    $line['marked']['due']++;
                }
            }

            return $line;
        };

        // Type lines (no period: it depends on the area), area lines below
        $groups = [];
        $total  = $empty(__('Total', 'renewalplan'), null);
        foreach ($rows as $row) {
            $area_id = $row['area_id'];
            $type_id = $row['type_id'];
            if ($area_id === 0) {
                continue; // without area: no renewal period
            }
            $groups[$type_id] ??= $empty($row['type'], null) + ['id' => $type_id, 'lines' => []];
            $groups[$type_id]['lines'][$area_id] ??= $empty($row['area'], $row['renewal_years'], $row['years_source'] === 'exception') + ['id' => $area_id];
            $groups[$type_id]                     = $add($groups[$type_id], $row);
            $groups[$type_id]['lines'][$area_id]  = $add($groups[$type_id]['lines'][$area_id], $row);
            $total                                = $add($total, $row);
        }

        $finish = [self::class, 'finishAgeLine'];

        // Types by name, "without type" last; areas by name
        $by_name = static fn(array $a, array $b): int => [$a['id'] === 0, mb_strtolower($a['name'])] <=> [$b['id'] === 0, mb_strtolower($b['name'])];
        uasort($groups, $by_name);
        foreach ($groups as $id => $group) {
            uasort($group['lines'], $by_name);
            $group['lines'] = array_values(array_map($finish, $group['lines']));
            $groups[$id]    = $finish($group);
        }
        $total = $finish($total);

        return ['columns' => $columns, 'groups' => array_values($groups), 'total' => $total];
    }

    /**
     * Rows of the dashboard, with counters and pagination.
     *
     * @param array{q: string, area: array<int, int>, type: array<int, int>, locations_id: int, os: string, os_not: bool, status: array<int, string>, year: int, review: int, edit: bool, sort: string, page: int, limit: int} $filters
     *
     * @return array{rows: array<int, array<string, mixed>>, renew_count: int, total: int, page: int, pages: int, counters: array<string, int>, years: array<int, int>}
     */
    public static function getDashboardData(array $filters, bool $paginate = true): array
    {
        $rows = self::fetchRows(self::buildCriteria($filters), true);

        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => self::matchesId($row['area_id'], $filters['area'])
                && self::matchesId($row['type_id'], $filters['type']),
        ));

        // Age in years (the last value also holds the older ones), or without purchase date
        $age = $filters['age'] ?? '';
        if ($age !== '') {
            $rows = array_values(array_filter(
                $rows,
                static fn(array $row): bool => $age === 'none'
                    ? $row['age'] === null
                    : $row['age'] !== null && ((int) $age >= self::AGE_COLUMNS ? $row['age'] >= self::AGE_COLUMNS : $row['age'] === (int) $age),
            ));
        }

        // Operating system containing (or not) a text, e.g. not "windows 11"
        $os = mb_strtolower($filters['os'] ?? '');
        if ($os !== '') {
            $rows = array_values(array_filter(
                $rows,
                static fn(array $row): bool => str_contains(mb_strtolower($row['os']), $os) !== !empty($filters['os_not']),
            ));
        }

        $matches_status_year = static fn(array $row): bool => ($filters['status'] === [] || in_array($row['status'], $filters['status'], true))
            && ($filters['year'] === 0 || ($row['expiry'] !== null && (int) substr($row['expiry'], 0, 4) === $filters['year']));

        // Computers chosen to renew among the listed ones, whatever the
        // "only to renew" filter (e.g. how many of the expired ones are chosen).
        $renew_count = count(array_filter(
            $rows,
            static fn(array $row): bool => $row['review'] && $matches_status_year($row),
        ));

        if ($filters['review'] !== self::REVIEW_ALL) {
            $marked = $filters['review'] === self::REVIEW_MARKED;
            $rows   = array_values(array_filter($rows, static fn(array $row): bool => $row['review'] === $marked));
        }

        // Counters and year list reflect all filters except status and year,
        // so clicking a counter never shows "0 results" by surprise.
        $counters = array_fill_keys(array_keys(self::getStatusLabels()), 0);
        $years    = [];
        foreach ($rows as $row) {
            $counters[$row['status']]++;
            if ($row['expiry'] !== null) {
                $year         = (int) substr($row['expiry'], 0, 4);
                $years[$year] = $year;
            }
        }
        ksort($years);

        $rows = array_values(array_filter($rows, $matches_status_year));

        self::sortRows($rows, $filters['sort']);

        $total = count($rows);
        $pages = max(1, (int) ceil($total / $filters['limit']));
        $page  = min($filters['page'], $pages);
        if ($paginate) {
            $rows = array_slice($rows, ($page - 1) * $filters['limit'], $filters['limit']);
        }

        return [
            'rows'     => $rows,
            'renew_count' => $renew_count,
            'total'    => $total,
            'page'     => $page,
            'pages'    => $pages,
            'counters' => $counters,
            'years'    => array_values($years),
        ];
    }

    /**
     * Area / type filter: empty = all; -1 in the list matches "none" (id 0).
     *
     * @param array<int, int> $filter
     */
    private static function matchesId(int $id, array $filter): bool
    {
        return $filter === [] || in_array($id === 0 ? -1 : $id, $filter, true);
    }

    /**
     * Percentages of the park of each type (formatted with the user's number format),
     * plus a "total" line.
     *
     * @param array<int, array{id: int, name: string, total: int, expired: int, soon: int, renew: int}> $types
     *
     * @param array<int, int>|null $picks ids of the lines to add up in a "selection" line (-1 = none)
     *
     * @return array{lines: array<int, array<string, mixed>>, total: array<string, mixed>, selection: ?array<string, mixed>}
     */
    private static function addPercentages(array $types, ?array $picks = null): array
    {
        $pct = static fn(int $part, int $whole): string => $whole > 0
            ? Html::formatNumber($part * 100 / $whole, false, 1) . ' %'
            : '—';
        $with_pct = static function (array $line) use ($pct): array {
            foreach (['expired', 'soon', 'renew'] as $key) {
                $line[$key . '_pct'] = $pct($line[$key], $line['total']);
            }

            return $line;
        };

        $sum = static function (array $lines): array {
            $total = ['total' => 0, 'expired' => 0, 'soon' => 0, 'renew' => 0];
            foreach ($lines as $line) {
                foreach ($total as $key => $value) {
                    $total[$key] = $value + $line[$key];
                }
            }

            return $total;
        };

        $selection = null;
        if ($picks !== null && $picks !== []) {
            $selection = $with_pct($sum(array_filter(
                $types,
                static fn(array $line): bool => in_array($line['id'] === 0 ? -1 : $line['id'], $picks, true),
            )));
        }

        return [
            'lines'     => array_map($with_pct, $types),
            'total'     => $with_pct($sum($types)),
            'selection' => $selection,
        ];
    }

    /**
     * Lines of the park by type (or by area) counting only the computers of
     * the areas (or types) ticked in the other box; all if none ticked.
     *
     * @param array<int, array<string, mixed>>                  $lines       lines of buildGroupSummary()
     * @param array<int, array<int, array<string, int>>>        $cells       cells of the area x type matrix (id 0 = without)
     * @param string                                            $group       group of the lines: 'type' or 'area'
     * @param array<int, int>                                   $other_picks ticked lines of the other box (-1 = without)
     *
     * @return array<int, array<string, mixed>>
     */
    private static function restrictGroupLines(array $lines, array $cells, string $group, array $other_picks): array
    {
        if ($other_picks === []) {
            return $lines;
        }
        $other = array_flip($other_picks);
        foreach ($lines as $index => $line) {
            $sums = ['total' => 0, 'expired' => 0, 'soon' => 0, 'renew' => 0];
            foreach ($cells as $area_id => $by_type) {
                foreach ($by_type as $type_id => $cell) {
                    [$own, $other_id] = $group === 'type' ? [$type_id, $area_id] : [$area_id, $type_id];
                    if ((int) $own !== $line['id'] || !isset($other[(int) $other_id === 0 ? -1 : (int) $other_id])) {
                        continue;
                    }
                    foreach ($sums as $key => $value) {
                        $sums[$key] = $value + $cell[$key];
                    }
                }
            }
            $lines[$index] = array_merge($line, $sums);
        }

        return $lines;
    }

    /**
     * Cells of the area x type matrix for the park boxes of the "Summaries"
     * tab (public/js/renewalplan.js): [area id, type id, total, expired,
     * soon, renew], ids as in the boxes (-1 = without).
     *
     * @param array{cells: array<int, array<int, array<string, int>>>} $matrix
     *
     * @return array<int, array<int, int>>
     */
    private static function getSummaryCells(array $matrix): array
    {
        $list = [];
        foreach ($matrix['cells'] as $area_id => $by_type) {
            foreach ($by_type as $type_id => $cell) {
                $list[] = [
                    (int) $area_id === 0 ? self::AREA_NONE : (int) $area_id,
                    (int) $type_id === 0 ? self::TYPE_NONE : (int) $type_id,
                    $cell['total'],
                    $cell['expired'],
                    $cell['soon'],
                    $cell['renew'],
                ];
            }
        }

        return $list;
    }

    /**
     * Computers per group (type or area): park, expired, expiring soon and chosen to renew.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param string                           $id_key   'type_id' or 'area_id'
     * @param string                           $name_key 'type' or 'area'
     *
     * @return array<int, array{id: int, name: string, total: int, expired: int, soon: int, renew: int}>
     */
    private static function buildGroupSummary(array $rows, string $id_key, string $name_key): array
    {
        $types = [];
        foreach ($rows as $row) {
            $id = $row[$id_key];
            $types[$id] ??= ['id' => $id, 'name' => $row[$name_key], 'total' => 0, 'expired' => 0, 'soon' => 0, 'renew' => 0];
            $types[$id]['total']++;
            if ($row['status'] === self::STATUS_EXPIRED) {
                $types[$id]['expired']++;
            } elseif ($row['status'] === self::STATUS_SOON) {
                $types[$id]['soon']++;
            }
            if ($row['review']) {
                $types[$id]['renew']++;
            }
        }

        // Sorted by name, "without type" (id 0) last
        $types = array_values($types);
        usort($types, static fn(array $x, array $y): int => [$x['id'] === 0, $x['name']] <=> [$y['id'] === 0, $y['name']]);

        return $types;
    }

    /**
     * Count of computers per area (rows) and computer type (columns), with the
     * number of expired / expiring soon ones in each cell.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array{areas: array<int, array{id: int, name: string}>, types: array<int, array{id: int, name: string}>, cells: array<int, array<int, array{total: int, expired: int, soon: int, renew: int}>>, area_totals: array<int, int>, type_totals: array<int, int>, total: int}
     */
    private static function buildMatrix(array $rows): array
    {
        $areas = [];
        $types = [];
        $cells = [];
        $area_totals = [];
        $type_totals = [];
        foreach ($rows as $row) {
            $a = $row['area_id'];
            $t = $row['type_id'];
            $areas[$a] = $row['area'];
            $types[$t] = $row['type'];
            $cells[$a][$t] ??= ['total' => 0, 'expired' => 0, 'soon' => 0, 'renew' => 0];
            $cells[$a][$t]['total']++;
            if ($row['review']) {
                $cells[$a][$t]['renew']++;
            }
            if ($row['status'] === self::STATUS_EXPIRED) {
                $cells[$a][$t]['expired']++;
            } elseif ($row['status'] === self::STATUS_SOON) {
                $cells[$a][$t]['soon']++;
            }
            $area_totals[$a] = ($area_totals[$a] ?? 0) + 1;
            $type_totals[$t] = ($type_totals[$t] ?? 0) + 1;
        }

        // Sorted by name, "none" (id 0) last
        $axis = static function (array $items): array {
            $list = [];
            foreach ($items as $id => $name) {
                $list[] = ['id' => (int) $id, 'name' => (string) $name];
            }
            usort($list, static fn(array $x, array $y): int => [$x['id'] === 0, $x['name']] <=> [$y['id'] === 0, $y['name']]);

            return $list;
        };

        return [
            'areas'       => $axis($areas),
            'types'       => $axis($types),
            'cells'       => $cells,
            'area_totals' => $area_totals,
            'type_totals' => $type_totals,
            'total'       => count($rows),
        ];
    }

    /**
     * SQL criteria for the text and location filters (area and type are
     * filtered in PHP so the summary matrix can ignore them).
     *
     * @param array{q: string, locations_id: int} $filters
     *
     * @return array<int|string, mixed>
     */
    private static function buildCriteria(array $filters): array
    {
        $criteria = [];

        if ($filters['q'] !== '') {
            $like       = ['LIKE', '%' . $filters['q'] . '%'];
            $criteria[] = ['OR' => [
                'glpi_computers.name'        => $like,
                'glpi_computers.serial'      => $like,
                'glpi_computers.otherserial' => $like,
                'glpi_users.name'            => $like,
                'glpi_users.realname'        => $like,
                'glpi_users.firstname'       => $like,
            ]];
        }

        if ($filters['locations_id'] > 0) {
            $criteria['glpi_computers.locations_id'] = (new DbUtils())->getSonsOf('glpi_locations', $filters['locations_id']);
        }

        return $criteria;
    }

    /**
     * @param array<int|string, mixed> $criteria
     *
     * @return array<int, array<string, mixed>>
     */
    private static function fetchRows(array $criteria, bool $restrict_entities): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $links = ComputerArea::getTable();
        $areas = Area::getTable();
        $marks = ReviewMark::getTable();
        $fk    = Area::getForeignKeyField();

        // List of AND groups: avoids key collisions between criteria sets.
        $where = [
            [
                'glpi_computers.is_deleted'  => 0,
                'glpi_computers.is_template' => 0,
            ],
        ];
        if ($criteria !== []) {
            $where[] = $criteria;
        }
        $excluded_states = Config::getExcludedStates();
        if ($restrict_entities) {
            // Dashboard / export: entity restriction and states left out of the plan
            $where[] = (new DbUtils())->getEntitiesRestrictCriteria('glpi_computers', '', '', true);
            if ($excluded_states !== []) {
                $where[] = ['NOT' => ['glpi_computers.states_id' => $excluded_states]];
            }
        }

        $iterator = $DB->request([
            'SELECT'    => [
                'glpi_computers.id',
                'glpi_computers.name',
                'glpi_computers.serial',
                'glpi_computers.otherserial',
                'glpi_computers.users_id',
                'glpi_computers.locations_id',
                'glpi_computers.states_id',
                'glpi_computers.entities_id',
                'glpi_infocoms.id AS infocoms_id',
                'glpi_states.completename AS state',
                'glpi_locations.completename AS location',
                'glpi_users.name AS user_login',
                'glpi_users.realname AS user_realname',
                'glpi_users.firstname AS user_firstname',
                'glpi_infocoms.buy_date',
                'glpi_computers.computertypes_id',
                'glpi_computertypes.name AS type',
                'glpi_manufacturers.name AS manufacturer',
                'glpi_computermodels.name AS model',
                "$areas.id AS area_id",
                "$areas.name AS area",
                "$areas.renewal_years AS area_years",
                "$marks.id AS review_id",
                "$marks.users_id AS review_users_id",
                "$marks.date_creation AS review_date",
            ],
            'FROM'      => 'glpi_computers',
            'LEFT JOIN' => [
                'glpi_locations' => ['ON' => ['glpi_locations' => 'id', 'glpi_computers' => 'locations_id']],
                'glpi_states'    => ['ON' => ['glpi_states' => 'id', 'glpi_computers' => 'states_id']],
                'glpi_users'     => ['ON' => ['glpi_users' => 'id', 'glpi_computers' => 'users_id']],
                'glpi_infocoms'  => ['ON' => [
                    'glpi_infocoms'  => 'items_id',
                    'glpi_computers' => 'id',
                    ['AND' => ['glpi_infocoms.itemtype' => Computer::class]],
                ]],
                'glpi_computertypes' => ['ON' => ['glpi_computertypes' => 'id', 'glpi_computers' => 'computertypes_id']],
                'glpi_manufacturers' => ['ON' => ['glpi_manufacturers' => 'id', 'glpi_computers' => 'manufacturers_id']],
                'glpi_computermodels' => ['ON' => ['glpi_computermodels' => 'id', 'glpi_computers' => 'computermodels_id']],
                $links               => ['ON' => [$links => 'computers_id', 'glpi_computers' => 'id']],
                $areas               => ['ON' => [$areas => 'id', $links => $fk]],
                $marks               => ['ON' => [$marks => 'computers_id', 'glpi_computers' => 'id']],
            ],
            'WHERE'     => $where,
        ]);

        // Operating system of each computer ("name version"; the first one if several)
        $systems = [];
        foreach (
            $DB->request([
                'SELECT'    => [
                    'glpi_items_operatingsystems.items_id',
                    'glpi_operatingsystems.name AS os',
                    'glpi_operatingsystemversions.name AS version',
                ],
                'FROM'      => 'glpi_items_operatingsystems',
                'LEFT JOIN' => [
                    'glpi_operatingsystems'        => ['ON' => [
                        'glpi_operatingsystems'       => 'id',
                        'glpi_items_operatingsystems' => 'operatingsystems_id',
                    ]],
                    'glpi_operatingsystemversions' => ['ON' => [
                        'glpi_operatingsystemversions' => 'id',
                        'glpi_items_operatingsystems'  => 'operatingsystemversions_id',
                    ]],
                ],
                'WHERE'     => [
                    'glpi_items_operatingsystems.itemtype'   => Computer::class,
                    'glpi_items_operatingsystems.is_deleted' => 0,
                ],
                'ORDER'     => ['glpi_items_operatingsystems.id'],
            ]) as $os
        ) {
            $systems[(int) $os['items_id']] ??= trim(($os['os'] ?? '') . ' ' . ($os['version'] ?? ''));
        }

        $today          = new DateTimeImmutable('today');
        $warning_months = (int) Config::getValues()['warning_months'];

        $exceptions     = AreaTypePeriod::getAll();
        $no_area        = __('Without area', 'renewalplan');
        $no_type        = __('Without type', 'renewalplan');

        $rows = [];
        foreach ($iterator as $data) {
            $area_id  = (int) ($data['area_id'] ?? 0);
            $type_id  = (int) ($data['computertypes_id'] ?? 0);
            $period   = AreaTypePeriod::resolve(
                $data['area_years'] !== null ? (int) $data['area_years'] : null,
                $area_id,
                $type_id,
                $exceptions,
            );
            $years    = $period['years'];
            $computed = self::compute($data['buy_date'], $years, $today, $warning_months);

            $user = trim(($data['user_realname'] ?? '') . ' ' . ($data['user_firstname'] ?? ''));
            if ($user === '') {
                $user = (string) ($data['user_login'] ?? '');
            }

            $rows[] = [
                'id'            => (int) $data['id'],
                'name'          => (string) ($data['name'] ?? ''),
                'url'           => Computer::getFormURLWithID((int) $data['id']),
                'serial'        => (string) ($data['serial'] ?? ''),
                'otherserial'   => (string) ($data['otherserial'] ?? ''),
                'location'      => (string) ($data['location'] ?? ''),
                'state'         => (string) ($data['state'] ?? ''),
                'excluded'      => in_array((int) $data['states_id'], $excluded_states, true),
                'entities_id'   => (int) $data['entities_id'],
                'users_id'      => (int) $data['users_id'],
                'locations_id'  => (int) $data['locations_id'],
                'has_infocom'   => !empty($data['infocoms_id']),
                'user'          => $user,
                'area_id'       => $area_id,
                'area'          => $area_id > 0 ? (string) $data['area'] : $no_area,
                'type_id'       => $type_id,
                'type'          => $type_id > 0 ? (string) $data['type'] : $no_type,
                'manufacturer'  => (string) ($data['manufacturer'] ?? ''),
                'model'         => (string) ($data['model'] ?? ''),
                'os'            => $systems[(int) $data['id']] ?? '',
                'renewal_years' => $years,
                'years_source'  => $period['source'],
                'buy_date'      => $data['buy_date'] !== null ? substr((string) $data['buy_date'], 0, 10) : null,
                'age'           => self::computeAge($data['buy_date'], $today),
                'expiry'        => $computed['expiry'],
                'status'        => $computed['status'],
                'months_left'   => $computed['months_left'],
                'remaining'     => self::formatRemaining($computed['months_left'], $computed['status']),
                'review'        => !empty($data['review_id']),
                'review_by'     => (int) ($data['review_users_id'] ?? 0),
                'review_date'   => $data['review_date'] !== null ? (string) $data['review_date'] : null,
                'missing'       => self::describeMissing($area_id > 0, !empty($data['buy_date'])),
            ];
        }

        return $rows;
    }

    /**
     * Whole years from the purchase date to today (null without purchase date).
     */
    public static function computeAge(?string $buy_date, DateTimeImmutable $today): ?int
    {
        if (empty($buy_date)) {
            return null;
        }
        try {
            $bought = new DateTimeImmutable(substr($buy_date, 0, 10));
        } catch (\Exception) {
            return null;
        }

        return $bought > $today ? 0 : $bought->diff($today)->y;
    }

    private static function describeMissing(bool $has_area, bool $has_buy_date): string
    {
        $missing = [];
        if (!$has_area) {
            $missing[] = __('no area of use', 'renewalplan');
        }
        if (!$has_buy_date) {
            $missing[] = __('no purchase date', 'renewalplan');
        }

        return implode(', ', $missing);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    /**
     * Sort levels of the list from the "sort" parameter: "area,-expiry" =
     * area ascending, then renewal date descending. Unknown or repeated
     * columns are dropped. Also reads the old single-column form
     * (sort=area&order=desc) of links and saved filters of older versions.
     */
    public static function parseSort(string $sort, string $legacy_order = ''): string
    {
        if ($sort !== '' && !str_contains($sort, ',') && !str_starts_with($sort, '-') && $legacy_order === 'desc') {
            $sort = '-' . $sort;
        }

        $levels = [];
        foreach (explode(',', $sort) as $level) {
            $level = trim($level);
            $key   = ltrim($level, '-');
            if (in_array($key, self::SORTS, true) && !isset($levels[$key]) && count($levels) < self::SORT_LEVELS) {
                $levels[$key] = str_starts_with($level, '-') ? '-' . $key : $key;
            }
        }

        return $levels === [] ? 'expiry' : implode(',', $levels);
    }

    /**
     * Name of each sortable column, for the "Sort by" selects of the filter form.
     *
     * @return array<string, string>
     */
    private static function getSortLabels(): array
    {
        return [
            'expiry'   => __('Renewal date', 'renewalplan'),
            'buy_date' => __('Date of purchase'),
            'age'      => __('Age (years)', 'renewalplan'),
            'area'     => Area::getTypeName(1),
            'type'     => ComputerType::getTypeName(1),
            'status'   => __('Status', 'renewalplan'),
            'name'     => __('Name'),
            'location' => Location::getTypeName(1),
            'user'     => __('User'),
            'serial'   => __('Serial number'),
            'review'   => __('To renew', 'renewalplan'),
        ];
    }

    /**
     * Sort levels for the three "Sort by / then by" selects of the filter form.
     *
     * @return array<int, array{key: string, desc: bool}>
     */
    private static function getSortLevelsForForm(string $sort): array
    {
        $levels = [];
        foreach (explode(',', $sort) as $level) {
            $levels[] = ['key' => ltrim($level, '-'), 'desc' => str_starts_with($level, '-')];
        }

        return array_slice(array_pad($levels, 3, ['key' => '', 'desc' => false]), 0, 3);
    }

    /**
     * Header links to sort the list: a click sorts by that column only
     * (again: reverse order); Shift/Ctrl + click adds it as next level
     * (again: reverse, a third time: remove it).
     *
     * @return array<string, array{single: string, multi: string, level: ?int, desc: bool}>
     */
    private static function getSortLinks(string $sort): array
    {
        $levels = explode(',', $sort);
        $links  = [];
        foreach (self::SORTS as $key) {
            $position = null;
            foreach ($levels as $i => $level) {
                if (ltrim($level, '-') === $key) {
                    $position = $i;
                }
            }
            $desc = $position !== null && str_starts_with($levels[$position], '-');

            // Single click: only this column; reverse it if it is already the only one ascending
            $single = ($position === 0 && count($levels) === 1 && !$desc) ? '-' . $key : $key;

            // Shift + click: add as next level, or reverse, or remove
            $multi = $levels;
            if ($position === null) {
                $multi[] = $key;
            } elseif (!$desc) {
                $multi[$position] = '-' . $key;
            } else {
                unset($multi[$position]);
            }

            $links[$key] = [
                'single' => $single,
                'multi'  => self::parseSort(implode(',', $multi)),
                'level'  => $position !== null ? $position + 1 : null,
                'desc'   => $desc,
            ];
        }

        return $links;
    }

    /**
     * Sort the rows by several levels; empty values always last.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private static function sortRows(array &$rows, string $sort): void
    {
        // Status by severity, "to renew" first
        $status_rank = [self::STATUS_EXPIRED => 1, self::STATUS_SOON => 2, self::STATUS_OK => 3, self::STATUS_NODATA => 4];
        $value = static fn(array $row, string $key): mixed => match ($key) {
            'status' => $status_rank[$row['status']],
            'review' => $row['review'] ? 1 : 2,
            default  => $row[$key],
        };

        $levels = [];
        foreach (explode(',', $sort) as $level) {
            $levels[] = [ltrim($level, '-'), str_starts_with($level, '-') ? -1 : 1];
        }

        usort($rows, static function (array $a, array $b) use ($levels, $value): int {
            foreach ($levels as [$key, $direction]) {
                $va = $value($a, $key);
                $vb = $value($b, $key);
                $a_empty = $va === null || $va === '';
                $b_empty = $vb === null || $vb === '';
                if ($a_empty || $b_empty) {
                    if ($a_empty !== $b_empty) {
                        return $a_empty ? 1 : -1;
                    }
                    continue;
                }
                $cmp = is_int($va) && is_int($vb) ? $va <=> $vb : strnatcasecmp((string) $va, (string) $vb);
                if ($cmp !== 0) {
                    return $direction * $cmp;
                }
            }

            return strcasecmp($a['name'], $b['name']);
        });
    }

    /**
     * @param array{q: string, area: array<int, int>, type: array<int, int>, locations_id: int, os: string, os_not: bool, status: array<int, string>, year: int, review: int, edit: bool, sort: string, page: int, limit: int} $filters
     */
    public static function showDashboard(array $filters): void
    {
        $data    = self::getDashboardData($filters);
        $summary = self::getSummaryData();

        $rows = array_map(
            static fn(array $row): array => self::prepareRowForDisplay($row, $filters['edit']),
            $data['rows'],
        );

        TemplateRenderer::getInstance()->display('@renewalplan/renewal.html.twig', self::getRowContext() + [
            'filters'          => $filters,
            'rows'             => $rows,
            'total'            => $data['total'],
            'counters'         => $data['counters'],
            'renew_count'      => $data['renew_count'],
            'years'            => $data['years'],
            'age_options'      => self::getAgeOptions(),
            'matrix'           => $summary['matrix'],
            'age_summary'      => $summary['age_summary'],
            'summary_cells'    => self::getSummaryCells($summary['matrix']),
            'type_summary'     => self::addPercentages($summary['type_summary']),
            'area_summary'     => self::addPercentages($summary['area_summary']),
            'decimal_sep'      => substr(Html::formatNumber(0.5, false, 1), 1, 1),
            'area_none'        => self::AREA_NONE,
            'type_none'        => self::TYPE_NONE,
            'location_select'  => Location::dropdown([
                'name'    => 'locations_id',
                'value'   => $filters['locations_id'],
                'entity'  => $_SESSION['glpiactiveentities'] ?? [],
                'display' => false,
                'width'   => '100%',
            ]),
            'warning_months'   => (int) Config::getValues()['warning_months'],
            'page'             => $data['page'],
            'page_sizes'       => self::PAGE_SIZES,
            'pdf_options'      => self::getPdfOptions(),
            'can_manage_reports' => SavedReport::canManage(),
            'sort_links'       => self::getSortLinks($filters['sort']),
            'sort_options'     => self::getSortLabels(),
            'sort_levels'      => self::getSortLevelsForForm($filters['sort']),
            'report_columns'   => self::getReportColumns(),
            'default_columns'  => self::DEFAULT_REPORT_COLUMNS,
            'list_column_labels' => self::getListColumns(),
            'report_groups'    => self::getReportGroups(),
            'saved_filters'    => self::getSavedFiltersForDisplay($filters),
            'saved_reports'    => self::getSavedReportsForDisplay($summary),
            'summary_boxes'    => self::getPdfReportTitles(),
            'reports_url'      => self::getUpdateURL('reports.php'),
            'filters_url'      => self::getUpdateURL('filters.php'),
            'current_query'    => http_build_query(SavedFilter::extract($filters)),
            'pages'            => $data['pages'],
            'base_url'         => self::getSearchURL(),
            'can_config'       => Session::haveRight('config', UPDATE),
            'config_url'       => Config::getConfigPageURL(),
            'excluded_states'  => self::getStateNames(Config::getExcludedStates()),
            'can_mass_assign'  => Computer::canUpdate(),
            'computers_url'    => Computer::getSearchURL(),
            'update_url'       => self::getUpdateURL(),
            'review_count'     => ReviewMark::countVisible(),
            'can_edit_any'     => Computer::canUpdate(),
        ]);
    }

    /**
     * Template variables shared by the dashboard and a single row
     * (renewal_row.html.twig, also rendered after an inline edit).
     *
     * @return array<string, mixed>
     */
    /**
     * Columns of the list that each user can show or hide ("Columns" menu),
     * in their order. "To renew" and "Name" are always shown.
     *
     * @return array<string, string>
     */
    public static function getListColumns(): array
    {
        return [
            'status'        => __('Status', 'renewalplan'),
            'state'         => __('Computer status', 'renewalplan'),
            'area'          => Area::getTypeName(1),
            'renewal_years' => __('Renewal period (years)', 'renewalplan'),
            'type'          => ComputerType::getTypeName(1),
            'manufacturer'  => Manufacturer::getTypeName(1),
            'model'         => ComputerModel::getTypeName(1),
            'os'            => OperatingSystem::getTypeName(1),
            'location'      => Location::getTypeName(1),
            'user'          => __('User'),
            'serial'        => __('Serial number'),
            'otherserial'   => __('Inventory number'),
            'buy_date'      => __('Date of purchase'),
            'age'           => __('Age (years)', 'renewalplan'),
            'expiry'        => __('Renewal date', 'renewalplan'),
            'remaining'     => __('Remaining', 'renewalplan'),
        ];
    }

    /** Columns of the list shown until the user chooses others. */
    public const DEFAULT_LIST_COLUMNS = ['status', 'area', 'type', 'location', 'user', 'serial', 'buy_date', 'age', 'expiry', 'remaining'];

    private static function getRowContext(): array
    {
        $types = [];
        foreach ((new ComputerType())->find([], ['name']) as $type) {
            $types[] = ['id' => (int) $type['id'], 'name' => (string) $type['name']];
        }

        return [
            'areas'         => array_values(Area::getList()),
            'area_label'    => Area::getTypeName(1),
            'types'         => $types,
            'type_label'    => ComputerType::getTypeName(1),
            'status_labels' => self::getStatusLabels(),
            'status_colors' => self::getStatusColors(),
            'status_icons'  => self::getStatusIcons(),
            // Columns shown by the current user (also for a row redrawn after an edit)
            'list_columns'  => UserPreference::getListColumns(),
        ];
    }

    /**
     * Display dates and inline-edit permissions of a row.
     *
     * Only a hint for the template: every edit is checked again on the
     * computer itself by updateField().
     *
     * @param array<string, mixed> $row
     * @param bool                 $edit edit mode (read-only list otherwise)
     *
     * @return array<string, mixed>
     */
    private static function prepareRowForDisplay(array $row, bool $edit): array
    {
        $row['buy_date_display'] = $row['buy_date'] !== null ? Html::convDate($row['buy_date']) : '';
        $row['expiry_display']   = $row['expiry'] !== null ? Html::convDate($row['expiry']) : '';

        $row['review_title'] = '';
        if ($row['review']) {
            $row['review_title'] = sprintf(
                __('Marked to renew by %1$s on %2$s', 'renewalplan'),
                $row['review_by'] > 0 ? User::getFriendlyNameById($row['review_by']) : '?',
                $row['review_date'] !== null ? Html::convDateTime($row['review_date']) : '?',
            );
        }

        $row['can_mark'] = $edit; // rows listed are already visible to the user
        $row['can_edit'] = $edit && Computer::canUpdate() && Session::haveAccessToEntity($row['entities_id']);
        $row['can_edit_buy_date'] = $row['can_edit']
            && ($row['has_infocom'] ? Infocom::canUpdate() : Infocom::canCreate());

        // Searchable GLPI dropdowns (select2 + AJAX), as in the computer form
        if ($row['can_edit']) {
            $row['user_select'] = User::dropdown([
                'name'          => 'users_id',
                'value'         => $row['users_id'],
                'entity'        => $row['entities_id'],
                'right'         => 'all',
                'comments'      => false,
                'width'         => '100%',
                'display'       => false,
                'specific_tags' => ['data-renewalplan-field' => 'user'],
            ]);
            $row['location_select'] = Location::dropdown([
                'name'          => 'locations_id',
                'value'         => $row['locations_id'],
                'entity'        => $row['entities_id'],
                'comments'      => false,
                'width'         => '100%',
                'display'       => false,
                'specific_tags' => ['data-renewalplan-field' => 'location'],
            ]);
        }

        return $row;
    }

    /**
     * URL of an AJAX endpoint of the plugin (ajax/update.php by default).
     */
    public static function getUpdateURL(string $file = 'update.php'): string
    {
        /** @var array<string, mixed> $CFG_GLPI */
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/renewalplan/ajax/' . $file;
    }

    /**
     * Saved filters of the user as buttons: link query and whether they are applied now.
     *
     * @param array<string, mixed> $filters current filters
     *
     * @return array<int, array{id: int, name: string, query: string, is_default: bool, can_manage: bool, author: string, active: bool}>
     */
    private static function getSavedFiltersForDisplay(array $filters): array
    {
        $current = SavedFilter::extract($filters);
        $list    = [];
        foreach (SavedFilter::getAll() as $saved) {
            // Sanitize again: the filters may have been saved by an older version
            $stored = SavedFilter::extract(self::getFilters($saved['filters']));
            $list[] = [
                'id'         => $saved['id'],
                'name'       => $saved['name'],
                'query'      => http_build_query($stored),
                'is_default' => $saved['is_default'],
                'can_manage' => $saved['can_manage'],
                'author'     => $saved['author'],
                'active'     => $stored == $current,
            ];
        }

        return $list;
    }

    /**
     * Start of the name of an exported file: "renewal-plan", then the name
     * of the saved report in ASCII.
     */
    private static function getFileSlug(string $name): string
    {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);

        return 'renewal-plan-' . (trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii !== false ? $ascii : $name)), '-') ?: 'report');
    }

    /**
     * Saved reports for the "Saved reports" menu, with their print and
     * export links and their settings in words.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function getSavedReportsForDisplay(array $summary): array
    {
        $base   = self::getSearchURL();
        $labels = array_map(static fn(array $column): string => $column['label'], self::getReportColumns());
        $titles = self::getPdfReportTitles();
        // Names of the lines of the park boxes (id 0 "without" = -1 in reports)
        $line_names = [];
        foreach (['type' => $summary['type_summary'], 'area' => $summary['area_summary']] as $group => $lines) {
            foreach ($lines as $line) {
                $line_names[$group][$line['id'] === 0 ? -1 : $line['id']] = $line['name'];
            }
        }
        $list = [];
        foreach (SavedReport::getAll() as $report) {
            $paper = sprintf(
                '%s – %s',
                $report['format'],
                $report['orientation'] === 'L' ? __('Landscape', 'renewalplan') : __('Portrait', 'renewalplan'),
            );
            // Summaries report: its boxes, and the chosen lines of the park boxes
            $boxes = [];
            foreach ($report['summaries']['reports'] as $box) {
                $picks = in_array($box, ['type', 'area'], true) ? $report['summaries']['pick_' . $box] : [];
                $names = array_map(static fn(int $id): string => $line_names[$box][$id] ?? (string) $id, $picks);
                $boxes[] = $titles[$box] . ($names !== [] ? ' (' . implode(', ', $names) . ')' : '');
            }
            $list[] = $report + [
                'box_names'    => implode(' · ', $boxes),
                'pdf_url'      => $base . '?' . http_build_query(['export' => 'pdf', 'savedreport' => $report['id']]),
                'csv_url'      => $base . '?' . http_build_query(['export' => 'csv', 'savedreport' => $report['id']]),
                'paper'        => $paper,
                'group_name'   => self::getReportGroups()[$report['group_by']] ?? '',
                'column_names' => implode(', ', array_map(static fn(string $key): string => $labels[$key], $report['columns'])),
                'data'         => json_encode([
                    'id'          => $report['id'],
                    'kind'        => $report['kind'],
                    'name'        => $report['name'],
                    'reports'     => $report['summaries']['reports'],
                    'pick_type'   => $report['summaries']['pick_type'],
                    'pick_area'   => $report['summaries']['pick_area'],
                    'age_picked'  => $report['summaries']['age_picked'] ?? true,
                    'age_marked'  => $report['summaries']['age_marked'] ?? false,
                    'filter'      => $report['savedfilters_id'],
                    'columns'     => $report['columns'],
                    'group_by'    => $report['group_by'],
                    'paper'       => $report['format'] . '-' . $report['orientation'],
                ]),
            ];
        }

        return $list;
    }

    /**
     * HTML of one dashboard row, after an inline edit.
     * Null if the computer is no longer in the plan (other entity, excluded state...).
     */
    public static function renderRow(int $computers_id): ?string
    {
        $rows = self::fetchRows(['glpi_computers.id' => $computers_id], true);
        if ($rows === []) {
            return null;
        }

        return TemplateRenderer::getInstance()->render(
            '@renewalplan/renewal_row.html.twig',
            // Only called after an inline edit, so the list is in edit mode
            self::getRowContext() + ['row' => self::prepareRowForDisplay($rows[0], true)],
        );
    }

    /** Whether the last updateField() removed the "to renew" mark (new date within the period). */
    public static bool $review_unmarked = false;

    /**
     * Inline edit of the dashboard: change the area of use, type, user,
     * location or purchase date of a computer, or its "to renew" mark.
     *
     * @return string|null error message, null on success
     */
    public static function updateField(int $computers_id, string $field, mixed $value): ?string
    {
        $denied  = __('You are not allowed to edit this computer.', 'renewalplan');
        $invalid = __('Invalid value.', 'renewalplan');
        $failed  = __('The change could not be saved.', 'renewalplan');

        // "To renew" mark: plugin data, only needs to see the computer
        if ($field === 'review') {
            if (!ReviewMark::canMark($computers_id)) {
                return $denied;
            }
            if (!in_array($value, ['0', '1'], true)) {
                return $invalid;
            }

            return ReviewMark::setForComputer($computers_id, $value === '1') ? null : $failed;
        }

        $computer = new Computer();
        if ($computers_id <= 0 || !$computer->can($computers_id, UPDATE)) {
            return $denied;
        }
        if (!is_scalar($value)) {
            return $invalid;
        }
        $value = trim((string) $value);

        switch ($field) {
            case 'area':
                $areas_id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($areas_id === false || ($areas_id > 0 && !array_key_exists($areas_id, Area::getList()))) {
                    return $invalid;
                }

                return ComputerArea::setAreaForComputer($computers_id, $areas_id) ? null : $failed;

            case 'type':
            case 'user':
            case 'location':
                // Foreign key of the computer and class of the linked item
                [$fk, $class] = match ($field) {
                    'type'     => ['computertypes_id', ComputerType::class],
                    'user'     => ['users_id', User::class],
                    'location' => ['locations_id', Location::class],
                };
                $linked_id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($linked_id === false || ($linked_id > 0 && !(new $class())->getFromDB($linked_id))) {
                    return $invalid;
                }
                if ((int) $computer->fields[$fk] === $linked_id) {
                    return null;
                }

                return $computer->update([
                    'id'          => $computers_id,
                    $fk           => $linked_id,
                    '_no_message' => true,
                ]) ? null : $failed;

            case 'buy_date':
                $error = self::updateBuyDate($computers_id, $value, $denied, $invalid, $failed);
                if ($error !== null) {
                    return $error;
                }

                // New date within the renewal period: no longer to renew, the mark is removed
                $rows = self::fetchRows(['glpi_computers.id' => $computers_id], true);
                if (($rows[0]['status'] ?? null) === self::STATUS_OK && !empty($rows[0]['review'])) {
                    if (!ReviewMark::setForComputer($computers_id, false)) {
                        return $failed;
                    }
                    self::$review_unmarked = true;
                }

                return null;
        }

        return $invalid;
    }

    /**
     * Purchase date, stored in the financial information (infocom) of the computer.
     * Empty value clears the date.
     */
    private static function updateBuyDate(int $computers_id, string $value, string $denied, string $invalid, string $failed): ?string
    {
        $date = null;
        if ($value !== '') {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($parsed === false || $parsed->format('Y-m-d') !== $value || (int) $parsed->format('Y') < 1900) {
                return $invalid;
            }
            $date = $value;
        }

        $infocom = new Infocom();
        if ($infocom->getFromDBforDevice(Computer::class, $computers_id)) {
            if (!$infocom->can($infocom->getID(), UPDATE)) {
                return $denied;
            }
            $current = !empty($infocom->fields['buy_date']) ? substr((string) $infocom->fields['buy_date'], 0, 10) : null;
            if ($current === $date) {
                return null;
            }

            return $infocom->update([
                'id'          => $infocom->getID(),
                'buy_date'    => $date ?? 'NULL',
                '_no_message' => true,
            ]) ? null : $failed;
        }

        if ($date === null) {
            return null; // no financial information and no date: nothing to clear
        }

        $input = [
            'itemtype'    => Computer::class,
            'items_id'    => $computers_id,
            'buy_date'    => $date,
            '_no_message' => true,
        ];
        if (!$infocom->can(-1, CREATE, $input)) {
            return $denied;
        }

        return $infocom->add($input) !== false ? null : $failed;
    }

    /**
     * @param array<int, int> $ids glpi_states ids (0 = no state)
     *
     * @return array<int, string>
     */
    public static function getStateNames(array $ids): array
    {
        $names = [];
        if (in_array(0, $ids, true)) {
            $names[] = __('Without state', 'renewalplan');
        }
        $ids = array_values(array_filter($ids));
        if ($ids !== []) {
            foreach ((new \State())->find(['id' => $ids], ['completename']) as $state) {
                $names[] = (string) $state['completename'];
            }
        }

        return $names;
    }

    /** Columns of the list reports when the user has not chosen any (as on screen). */
    public const DEFAULT_REPORT_COLUMNS = [
        'review', 'status', 'name', 'area', 'type', 'location', 'user', 'serial', 'buy_date', 'age', 'expiry', 'remaining',
    ];

    /**
     * Columns available in the list reports (PDF and CSV), in their order,
     * with their relative width in the PDF.
     *
     * @return array<string, array{label: string, weight: int}>
     */
    public static function getReportColumns(): array
    {
        return [
            'review'        => ['label' => __('To renew', 'renewalplan'), 'weight' => 5],
            'status'        => ['label' => __('Renewal status', 'renewalplan'), 'weight' => 9],
            'name'          => ['label' => __('Name'), 'weight' => 12],
            'state'         => ['label' => __('Computer status', 'renewalplan'), 'weight' => 8],
            'area'          => ['label' => Area::getTypeName(1), 'weight' => 9],
            'renewal_years' => ['label' => __('Renewal period (years)', 'renewalplan'), 'weight' => 5],
            'type'          => ['label' => ComputerType::getTypeName(1), 'weight' => 8],
            'manufacturer'  => ['label' => Manufacturer::getTypeName(1), 'weight' => 8],
            'model'         => ['label' => ComputerModel::getTypeName(1), 'weight' => 10],
            'os'            => ['label' => OperatingSystem::getTypeName(1), 'weight' => 11],
            'location'      => ['label' => Location::getTypeName(1), 'weight' => 12],
            'user'          => ['label' => __('User'), 'weight' => 11],
            'serial'        => ['label' => __('Serial number'), 'weight' => 8],
            'otherserial'   => ['label' => __('Inventory number'), 'weight' => 8],
            'buy_date'      => ['label' => __('Date of purchase'), 'weight' => 7],
            'age'           => ['label' => __('Age (years)', 'renewalplan'), 'weight' => 4],
            'expiry'        => ['label' => __('Renewal date', 'renewalplan'), 'weight' => 7],
            'remaining'     => ['label' => __('Remaining', 'renewalplan'), 'weight' => 8],
            'missing'       => ['label' => __('Missing data', 'renewalplan'), 'weight' => 10],
        ];
    }

    /**
     * Plain value of a report column (CSV).
     *
     * @param array<string, mixed>  $row
     * @param array<string, string> $labels status labels
     */
    private static function getReportValue(array $row, string $key, array $labels): string
    {
        return match ($key) {
            'review'        => $row['review'] ? __('Yes') : '',
            'status'        => $labels[$row['status']],
            'name'          => $row['name'] !== '' ? $row['name'] : '(' . $row['id'] . ')',
            'renewal_years' => (string) ($row['renewal_years'] ?? ''),
            'buy_date'      => (string) ($row['buy_date'] ?? ''),
            'age'           => (string) ($row['age'] ?? ''),
            'expiry'        => (string) ($row['expiry'] ?? ''),
            default         => (string) ($row[$key] ?? ''),
        };
    }

    /**
     * HTML of a report column in the PDF (escaped), laid out as on screen.
     *
     * @param array<string, mixed>  $row
     * @param array<string, string> $labels status labels
     */
    private static function getReportPdfCell(array $row, string $key, array $labels): string
    {
        return match ($key) {
            'review'   => $row['review'] ? '<b>' . htmlescape(__('Yes')) . '</b>' : '',
            'status'   => '<b>' . htmlescape($labels[$row['status']]) . '</b>'
                . ($row['missing'] !== '' ? '<br><span style="color:#667382;font-size:smaller;">' . htmlescape($row['missing']) . '</span>' : ''),
            'name'     => '<b>' . htmlescape(self::getReportValue($row, 'name', $labels)) . '</b>',
            'buy_date' => $row['buy_date'] !== null ? htmlescape(Html::convDate($row['buy_date'])) : '—',
            'age'      => $row['age'] !== null ? (string) $row['age'] : '—',
            'expiry'   => '<b>' . ($row['expiry'] !== null ? htmlescape(Html::convDate($row['expiry'])) : '—') . '</b>',
            default    => htmlescape(self::getReportValue($row, $key, $labels)),
        };
    }

    /**
     * The filtered list (all pages) as a CSV file readable by Excel.
     *
     * @param array{q: string, area: array<int, int>, type: array<int, int>, locations_id: int, os: string, os_not: bool, status: array<int, string>, year: int, review: int, edit: bool, sort: string, page: int, limit: int} $filters
     */
    public static function getCsvResponse(array $filters, array $saved): Response
    {
        $data   = self::getDashboardData($filters, false);
        $labels = self::getStatusLabels();

        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new RuntimeException('Unable to open temporary stream.');
        }
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel detects the encoding

        $line = static fn(array $cells) => fputcsv($out, array_map([self::class, 'csvCell'], $cells), ';', '"', '\\');

        // Columns of the saved report
        $columns = array_intersect_key(self::getReportColumns(), array_flip($saved['columns']));

        // Split into blocks: a title line before each one, an empty line between them
        $blocks = self::groupRows($data['rows'], $saved['group_by']);
        $line(array_column($columns, 'label'));
        foreach ($blocks as $index => $block) {
            if ($block['label'] !== '') {
                if ($index > 0) {
                    $line([]);
                }
                $line([sprintf('%s (%d)', $block['label'], count($block['rows']))]);
            }
            foreach ($block['rows'] as $row) {
                $line(array_map(static fn(string $key): string => self::getReportValue($row, $key, $labels), array_keys($columns)));
            }
        }

        rewind($out);
        $content = (string) stream_get_contents($out);
        fclose($out);

        return new Response($content, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . self::getFileSlug($saved['name']) . '-' . date('Y-m-d') . '.csv"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * PDF variants offered in the list header: every paper size, landscape first.
     *
     * @return array<int, array{format: string, orientation: string, label: string, icon: string}>
     */
    public static function getPdfOptions(): array
    {
        $options = [];
        foreach (self::PDF_FORMATS as $format) {
            foreach (self::PDF_ORIENTATIONS as $orientation) {
                $options[] = [
                    'format'      => $format,
                    'orientation' => $orientation,
                    'label'       => sprintf(
                        '%s – %s',
                        $format,
                        $orientation === 'L' ? __('Landscape', 'renewalplan') : __('Portrait', 'renewalplan'),
                    ),
                    'icon'        => $orientation === 'L' ? 'ti ti-rectangle' : 'ti ti-rectangle-vertical',
                ];
            }
        }

        return $options;
    }

    /**
     * Fields a list report can be split into blocks by.
     *
     * @return array<string, string>
     */
    public static function getReportGroups(): array
    {
        return [
            'area'     => Area::getTypeName(1),
            'type'     => ComputerType::getTypeName(1),
            'location' => Location::getTypeName(1),
            'user'     => __('User'),
            'status'   => __('Renewal status', 'renewalplan'),
            'state'    => __('Computer status', 'renewalplan'),
            'year'     => __('Renewal year', 'renewalplan'),
            'review'   => __('To renew', 'renewalplan'),
        ];
    }

    /**
     * Rows split into blocks by a field, in a natural order (status from
     * expired to missing data, years ascending, names alphabetically, empty
     * values last), keeping the order of the rows within each block.
     * Without a field: one block without title.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array{label: string, rows: array<int, array<string, mixed>>}>
     */
    private static function groupRows(array $rows, string $group): array
    {
        if (!array_key_exists($group, self::getReportGroups())) {
            return [['label' => '', 'rows' => $rows]];
        }
        $labels   = self::getStatusLabels();
        $statuses = array_keys($labels);
        $empty    = __('(empty)', 'renewalplan');

        $blocks = [];
        foreach ($rows as $row) {
            [$sort, $label] = match ($group) {
                'status' => [(string) array_search($row['status'], $statuses, true), $labels[$row['status']]],
                'year'   => $row['expiry']
                    ? [substr((string) $row['expiry'], 0, 4), substr((string) $row['expiry'], 0, 4)]
                    : ['9999', __('Without renewal date', 'renewalplan')],
                'review' => $row['review'] ? ['0', __('To renew', 'renewalplan')] : ['1', __('Not marked to renew', 'renewalplan')],
                'area'   => [($row['area_id'] > 0 ? '0' : '1') . mb_strtolower((string) $row['area']), (string) $row['area']],
                'type'   => [($row['type_id'] > 0 ? '0' : '1') . mb_strtolower((string) $row['type']), (string) $row['type']],
                default  => (string) ($row[$group] ?? '') !== ''
                    ? ['0' . mb_strtolower((string) $row[$group]), (string) $row[$group]]
                    : ['1', $empty],
            };
            $blocks[$sort . "\0" . $label] ??= ['label' => $label, 'rows' => []];
            $blocks[$sort . "\0" . $label]['rows'][] = $row;
        }
        ksort($blocks, SORT_STRING);

        return array_values($blocks);
    }

    /**
     * PDF part with the filtered list (all pages): summary, filters in words
     * and the table with the report columns chosen by the user.
     *
     * @param array{q: string, area: array<int, int>, type: array<int, int>, locations_id: int, os: string, os_not: bool, status: array<int, string>, year: int, review: int, edit: bool, sort: string, page: int, limit: int} $filters
     *
     * @param array<int, string> $columns report columns
     *
     * @return array{0: string, 1: int, 2: array<int, string>} HTML of the top, number of computers, HTML of each block
     */
    private static function getListPdfSection(array $filters, array $columns, string $group = ''): array
    {
        $data   = self::getDashboardData($filters, false);
        $labels = self::getStatusLabels();

        // Light background of each status, as in the list
        $backgrounds = [
            self::STATUS_EXPIRED => '#f8d7da',
            self::STATUS_SOON    => '#fff3cd',
            self::STATUS_OK      => '#d1e7dd',
            self::STATUS_NODATA  => '#e9ecef',
        ];

        // Columns chosen by the user ("Columns" menu of the list), widths
        // proportional to their weight
        $columns = array_intersect_key(self::getReportColumns(), array_flip($columns));
        $weights = array_sum(array_column($columns, 'weight'));
        foreach ($columns as $key => $column) {
            $columns[$key]['width'] = round($column['weight'] * 100 / $weights, 2);
        }

        $counters = [];
        foreach ($labels as $status => $label) {
            $counters[] = sprintf('%s: %d', $label, $data['counters'][$status]);
        }
        $html = '<p>' . htmlescape(implode(' — ', [
            sprintf(_n('%d computer', '%d computers', $data['total'], 'renewalplan'), $data['total']),
            implode(' · ', $counters),
        ])) . '</p>';
        $filter_text = self::describeFilters($filters);
        if ($filter_text !== '') {
            $html .= '<p><b>' . htmlescape(__('Filters', 'renewalplan')) . ':</b> ' . htmlescape($filter_text) . '</p>';
        }

        $groups = self::getReportGroups();
        if (isset($groups[$group])) {
            $html .= '<p><b>' . htmlescape(__('Blocks by', 'renewalplan')) . ':</b> ' . htmlescape($groups[$group]) . '</p>';
        }

        // One table per block (one block without title if not split). The
        // title is in the table header: repeated if a block is longer than a page.
        $blocks = [];
        foreach (self::groupRows($data['rows'], $group) as $block) {
            $titled = $block['label'] !== '';
            $table  = '<table border="1" cellpadding="2"><thead>';
            if ($titled) {
                $table .= '<tr style="background-color:#c9d8ee;"><th colspan="' . count($columns) . '" width="100%">'
                    . '<b>' . htmlescape($block['label']) . '</b> ('
                    . htmlescape(sprintf(_n('%d computer', '%d computers', count($block['rows']), 'renewalplan'), count($block['rows'])))
                    . ')</th></tr>';
            }
            $table .= '<tr style="background-color:#dee2e6;font-weight:bold;">';
            foreach ($columns as $column) {
                $table .= '<th width="' . $column['width'] . '%">' . htmlescape($column['label']) . '</th>';
            }
            $table .= '</tr></thead><tbody>';

            foreach ($block['rows'] as $row) {
                $table .= '<tr style="background-color:' . ($row['review'] ? self::RENEW_HIGHLIGHT : $backgrounds[$row['status']]) . ';">';
                foreach ($columns as $key => $column) {
                    $table .= '<td width="' . $column['width'] . '%"' . ($key === 'review' ? ' align="center"' : '')
                        . '>' . self::getReportPdfCell($row, $key, $labels) . '</td>';
                }
                $table .= '</tr>';
            }
            $table .= '</tbody></table>';
            $blocks[] = $table;
        }

        return [$html, $data['total'], $blocks];
    }

    /**
     * Render HTML to a PDF with GLPI's PDF engine (GLPIPDF / TCPDF, user's
     * PDF font), shown in the browser. Then the blocks, each one whole on a
     * page when it fits.
     *
     * @param array<int, string> $blocks
     */
    private static function makePdfResponse(string $html, string $title, string $slug, string $orientation, string $format, int $count, array $blocks = []): Response
    {
        $orientation = in_array($orientation, self::PDF_ORIENTATIONS, true) ? $orientation : 'L';
        $format      = in_array($format, self::PDF_FORMATS, true) ? $format : 'A4';

        $pdf = new RenewalPdf(
            [
                'orientation' => $orientation,
                'format'      => $format,
                'font_size'   => match (true) {
                    $format === 'A3'     => 8,
                    $orientation === 'L' => 7,
                    default              => 6,
                },
                'font'        => $_SESSION['glpipdffont'] ?? 'helvetica',
            ],
            $count,
            $title,
        );
        $pdf->writeHTML($html, true, false, true);

        // Blocks kept whole: one that does not fit in what is left of the
        // page is written again at the top of the next one (unless it is
        // already at the top: longer than a page, it has to be split).
        // A space between blocks.
        // The block is first written on a copy of the PDF to see whether it
        // fits (TCPDF transactions break when writeHTML opens its own).
        $last = count($blocks) - 1;
        foreach (array_values($blocks) as $index => $block) {
            $margins = $pdf->getMargins();
            $page    = $pdf->getPage();
            $at_top  = $pdf->GetY() <= $margins['top'] + 1;
            if (!$at_top) {
                $test = clone $pdf; // as TCPDF does for its transactions
                $test->writeHTML($block, true, false, true);
                $breaks = $test->getPage() > $page;
                unset($test);
                if ($breaks) {
                    $pdf->forgetTableHeader();
                    $pdf->AddPage();
                }
            }
            $pdf->writeHTML($block, true, false, true);
            $pdf->forgetTableHeader();
            // Space before the next block, only if it does not open a page by itself
            if ($index < $last && $pdf->GetY() + 6 < $pdf->getPageHeight() - $margins['bottom']) {
                $pdf->Ln(6);
            }
        }

        $filename = sprintf('%s-%s-%s.pdf', $slug, date('Y-m-d'), strtolower($format . $orientation));

        return new Response($pdf->Output($filename, 'S'), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * PDF parts with boxes of the "Summaries" tab: the area x type matrix,
     * the park by type and the park by area (with only the ticked lines and
     * their "selection" sum, if any), laid out as on screen. Whole park, like
     * the tab: the list filters do not apply.
     *
     * @param array<int, string>             $reports boxes to print ('matrix', 'type', 'area')
     * @param array<string, array<int, int>> $picks   ticked lines per box: ['type' => [...], 'area' => [...]] (-1 = without)
     *
     * @param array{picked?: bool, marked?: bool} $age park by age: only the chosen lines of the park boxes (default), only the marked computers
     *
     * @return array{0: array<int, string>, 1: int} HTML of each box (kept whole on a page) and number of computers of the park
     */
    private static function getSummaryPdfSections(array $reports, array $picks, array $age = []): array
    {
        $data    = self::getSummaryData();
        $th   = static fn(string $text, string $extra = ''): string => '<th' . $extra . '>' . htmlescape($text) . '</th>';
        $td   = static fn(string $text, string $extra = ''): string => '<td' . $extra . '>' . htmlescape($text) . '</td>';
        $head = ' style="background-color:#dee2e6;font-weight:bold;"';

        $colors = ['expired' => '#d63939', 'soon' => '#f59f00', 'renew' => '#206bc4', 'muted' => '#667382', 'dark' => '#1d273b'];
        $color  = static fn(string $text, string $key, bool $bold = false): string => '<span style="color:' . $colors[$key] . ';'
            . ($bold ? 'font-weight:bold;' : '') . '">' . htmlescape($text) . '</span>';
        $labels = self::getStatusLabels();
        $marked = static fn(string $text): string => '<span style="background-color:' . self::RENEW_HIGHLIGHT . ';font-weight:bold;">'
            . htmlescape($text) . '</span>';
        $legend = '<p>' . $color($labels[self::STATUS_EXPIRED], 'expired', true) . ' · '
            . $color($labels[self::STATUS_SOON], 'soon', true) . ' · ' . $marked(__('To renew', 'renewalplan')) . '</p>';

        $matrix_html = static function () use ($data, $th, $td, $head, $color, $marked, $legend): string {
            // As on screen: total of each cell, expired (red) and expiring soon (orange) below
            $matrix = $data['matrix'];
            $html   = $legend . '<table border="1" cellpadding="3" align="center"><thead><tr' . $head . '>'
                . $th(Area::getTypeName(1) . ' \\ ' . ComputerType::getTypeName(1), ' align="left"');
            foreach ($matrix['types'] as $type) {
                $html .= $th($type['name']);
            }
            $html .= $th(__('Total', 'renewalplan')) . '</tr></thead><tbody>';
            foreach ($matrix['areas'] as $area) {
                $html .= '<tr>' . $th($area['name'], ' align="left"');
                foreach ($matrix['types'] as $type) {
                    $cell = $matrix['cells'][$area['id']][$type['id']] ?? null;
                    if ($cell === null) {
                        $html .= '<td>' . $color('·', 'muted') . '</td>';
                        continue;
                    }
                    $detail = array_filter([
                        $cell['expired'] ? $color((string) $cell['expired'], 'expired', true) : '',
                        $cell['soon'] ? $color((string) $cell['soon'], 'soon', true) : '',
                        $cell['renew'] ? $marked((string) $cell['renew']) : '',
                    ]);
                    $html .= '<td><b>' . $cell['total'] . '</b>' . ($detail !== [] ? '<br>' . implode(' ', $detail) : '') . '</td>';
                }
                $html .= $td((string) $matrix['area_totals'][$area['id']], ' style="font-weight:bold;"') . '</tr>';
            }
            $html .= '<tr style="font-weight:bold;">' . $th(__('Total', 'renewalplan'), ' align="left"');
            foreach ($matrix['types'] as $type) {
                $html .= $td((string) $matrix['type_totals'][$type['id']]);
            }
            $html .= $td((string) $matrix['total']) . '</tr></tbody></table>';

            return $html;
        };

        // Each park box counts only the computers of the lines ticked in the
        // other one (as on screen)
        $all_picks = ['type' => $picks['type'] ?? [], 'area' => $picks['area'] ?? []];
        $restricted = [
            'type' => self::restrictGroupLines($data['type_summary'], $data['matrix']['cells'], 'type', $all_picks['area']),
            'area' => self::restrictGroupLines($data['area_summary'], $data['matrix']['cells'], 'area', $all_picks['type']),
        ];
        $only_note = static function (string $other) use ($data, $all_picks): string {
            if ($all_picks[$other] === []) {
                return '';
            }
            $names = [];
            foreach ($data[$other . '_summary'] as $line) {
                if (in_array($line['id'] === 0 ? -1 : $line['id'], $all_picks[$other], true)) {
                    $names[] = $line['name'];
                }
            }
            $label = $other === 'type' ? ComputerType::getTypeName(1) : Area::getTypeName(1);

            return '<p><b>' . htmlescape(sprintf(__('Counting only %s:', 'renewalplan'), $label)) . '</b> ' . htmlescape(implode(', ', $names)) . '</p>';
        };

        $park_html = static function (bool $is_type, array $picks) use ($restricted, $only_note, $th, $head, $color, $labels): string {
            // Park by type / by area, as on screen. With ticked lines: only those
            // lines and their "Selection" sum; otherwise every line and the total.
            $summary = self::addPercentages($restricted[$is_type ? 'type' : 'area'], $picks);
            $lines   = $summary['lines'];
            $footer  = [__('Total', 'renewalplan'), $summary['total']];
            if ($summary['selection'] !== null) {
                $lines  = array_values(array_filter(
                    $lines,
                    static fn(array $line): bool => in_array($line['id'] === 0 ? -1 : $line['id'], $picks, true),
                ));
                $footer = [__('Selection', 'renewalplan'), $summary['selection']];
            }
            $months = (int) Config::getValues()['warning_months'];

            $html  = $only_note($is_type ? 'area' : 'type');
            $right = ' align="right"';
            $html .= '<table border="1" cellpadding="3"><thead><tr' . $head . '>'
                . $th($is_type ? ComputerType::getTypeName(1) : Area::getTypeName(1), ' width="28%"')
                . $th(__('Park', 'renewalplan'), ' width="9%"' . $right)
                . $th($labels[self::STATUS_EXPIRED], ' width="11%"' . $right) . $th('%', ' width="9%"' . $right)
                . '<th width="15%"' . $right . '>' . htmlescape($labels[self::STATUS_SOON])
                . ' <span style="font-weight:normal;">(' . htmlescape(sprintf(_n('%d month', '%d months', $months, 'renewalplan'), $months)) . ')</span></th>'
                . $th('%', ' width="9%"' . $right)
                . $th(__('To renew', 'renewalplan'), ' width="10%"' . $right) . $th('%', ' width="9%"' . $right)
                . '</tr></thead><tbody>';
            $line_html = static function (string $name, array $line, string $style = '') use ($color, $right): string {
                $cell = static fn(string $html, string $width, string $bg = ''): string => '<td width="' . $width . '"' . $right
                    . ($bg !== '' ? ' style="background-color:' . $bg . ';"' : '') . '>' . $html . '</td>';
                $renew_bg = $line['renew'] > 0 ? self::RENEW_HIGHLIGHT : '';

                return '<tr' . $style . '><td width="28%">' . htmlescape($name) . '</td>'
                    . $cell('<b>' . $line['total'] . '</b>', '9%')
                    . $cell($color((string) $line['expired'], 'expired'), '11%') . $cell($color($line['expired_pct'], 'expired'), '9%')
                    . $cell($color((string) $line['soon'], 'soon'), '15%') . $cell($color($line['soon_pct'], 'soon'), '9%')
                    . $cell($color((string) $line['renew'], 'renew'), '10%', $renew_bg) . $cell($color($line['renew_pct'], 'renew'), '9%', $renew_bg)
                    . '</tr>';
            };
            foreach ($lines as $line) {
                $html .= $line_html($line['name'], $line);
            }
            $html .= $line_html(
                $footer[0],
                $footer[1],
                $summary['selection'] !== null ? ' style="background-color:#dbe7f7;font-weight:bold;"' : ' style="font-weight:bold;"',
            );
            $html .= '</tbody></table>';

            return $html;
        };

        $age_html = static function () use ($data, $th, $head, $all_picks, $only_note, $age): string {
            // As on screen: one line per type and per area (with its period) below it,
            // only the types / areas ticked in the park boxes (unless the whole
            // park is asked), only the marked computers if asked;
            // red = renewal age reached, orange = reached next year
            $picked  = $age['picked'] ?? true;
            $summary = $picked ? self::restrictAgeSummary($data['age_summary'], $all_picks['type'], $all_picks['area']) : $data['age_summary'];
            if (!empty($age['marked'])) {
                $summary = self::markedAgeSummary($summary);
            }
            $bg      = ['due' => '#f8d7da', 'next' => '#fff3cd'];
            $html    = ($picked ? $only_note('type') . $only_note('area') : '')
                . (!empty($age['marked']) ? '<p><b>' . htmlescape(__('Only marked to renew', 'renewalplan')) . '</b></p>' : '')
                . '<p><span style="background-color:#f8d7da;"> ' . htmlescape(__('Renewal age reached', 'renewalplan')) . ' </span> · '
                . '<span style="background-color:#fff3cd;"> ' . htmlescape(__('Reaches it next year', 'renewalplan')) . ' </span></p>';
            $html   .= '<table border="1" cellpadding="2" align="center"><thead><tr' . $head . '>'
                . $th(ComputerType::getTypeName(1) . ' / ' . Area::getTypeName(1), ' width="22%" align="left"');
            $width = round(44 / count($summary['columns']), 2);
            foreach ($summary['columns'] as $column) {
                $html .= $th($column, ' width="' . $width . '%"');
            }
            $html .= $th(__('No date', 'renewalplan'), ' width="6%"') . $th(__('Park', 'renewalplan'), ' width="6%"')
                . $th(__('Renewal age reached', 'renewalplan'), ' width="9%"') . $th('%', ' width="6%"')
                . $th(__('To renew', 'renewalplan'), ' width="7%"') . '</tr></thead><tbody>';

            $line_html = static function (array $line, bool $is_group, bool $is_total = false) use ($bg, $width): string {
                $name = htmlescape($line['name']);
                if (!$is_total && $line['years'] !== null) {
                    $name .= ' <span style="color:#667382;font-weight:normal;">(' . htmlescape(sprintf(_n('%d year', '%d years', $line['years'], 'renewalplan'), $line['years'])
                        . ($line['exception'] ? ', ' . __('exception', 'renewalplan') : '')) . ')</span>';
                }
                $html = '<tr' . ($is_group || $is_total ? ' style="font-weight:bold;"' : '') . '><td width="22%" align="left">'
                    . ($is_group || $is_total ? '' : '&nbsp;&nbsp;&nbsp;') . $name . '</td>';
                foreach ($line['cells'] as $cell) {
                    $html .= '<td width="' . $width . '%"' . (isset($bg[$cell['state']]) ? ' style="background-color:' . $bg[$cell['state']] . ';"' : '')
                        . '>' . ($cell['count'] ?: '·') . '</td>';
                }

                return $html . '<td width="6%">' . ($line['no_age'] ?: '·') . '</td><td width="6%">' . $line['total'] . '</td>'
                    . '<td width="9%" style="color:#d63939;">' . $line['due'] . '</td><td width="6%" style="color:#d63939;">' . htmlescape($line['due_pct']) . '</td>'
                    . '<td width="7%"' . ($line['renew'] > 0 ? ' style="background-color:' . self::RENEW_HIGHLIGHT . ';"' : '') . '>' . $line['renew'] . '</td></tr>';
            };
            foreach ($summary['groups'] as $group) {
                $html .= $line_html($group, true);
                foreach ($group['lines'] as $line) {
                    $html .= $line_html($line, false);
                }
            }
            $html .= $line_html($summary['total'], false, true) . '</tbody></table>';

            return $html;
        };

        $titles = self::getPdfReportTitles();
        $total  = $data['matrix']['total'];
        $note   = '<p style="color:#667382;">' . htmlescape(
            sprintf(_n('%d computer', '%d computers', $total, 'renewalplan'), $total)
            . ' — ' . __('Whole park: the filters of the list do not apply here.', 'renewalplan'),
        ) . '</p>';

        // One block per box: title and table kept together on a page
        $blocks = [];
        foreach ($reports as $report) {
            $blocks[] = '<h3>' . htmlescape($titles[$report]) . '</h3>' . $note . match ($report) {
                'matrix' => $matrix_html(),
                'type'   => $park_html(true, $picks['type'] ?? []),
                'area'   => $park_html(false, $picks['area'] ?? []),
                'age'    => $age_html(),
            };
        }

        return [$blocks, $total];
    }

    /**
     * Boxes of the "Summaries" tab that a saved report can print, in their order.
     *
     * @return array<string, string>
     */
    public static function getPdfReportTitles(): array
    {
        return [
            'matrix' => __('Summary by area and type', 'renewalplan'),
            'type'   => __('Park by computer type', 'renewalplan'),
            'area'   => __('Park by area of use', 'renewalplan'),
            'age'    => __('Park by age', 'renewalplan'),
        ];
    }

    /**
     * PDF of a saved report: the list with the filters of its saved filter,
     * its columns and its name as title.
     *
     * @param array{q: string, area: array<int, int>, type: array<int, int>, locations_id: int, os: string, os_not: bool, status: array<int, string>, year: int, review: int, edit: bool, sort: string, page: int, limit: int} $filters
     * @param array{name: string, columns: array<int, string>, format: string, orientation: string} $saved saved report (SavedReport::getReport())
     */
    public static function getPdfResponse(array $filters, array $saved): Response
    {
        if ($saved['kind'] === SavedReport::KIND_SUMMARIES) {
            return self::getSummaryPdfResponse($saved);
        }

        [$html, $count, $blocks] = self::getListPdfSection($filters, $saved['columns'], $saved['group_by']);
        $printed        = '<p>' . htmlescape(sprintf(__('Printed on %s', 'renewalplan'), Html::convDateTime(date('Y-m-d H:i:s')))) . '</p>';

        return self::makePdfResponse(
            $printed . $html . ($saved['group_by'] !== '' ? '' : implode('', $blocks)),
            $saved['name'],
            self::getFileSlug($saved['name']),
            $saved['orientation'],
            $saved['format'],
            $count,
            $saved['group_by'] !== '' ? $blocks : [],
        );
    }

    /**
     * PDF of a saved report of the "Summaries" tab: its boxes together, with
     * its lines of the park boxes (all if none chosen), its name as title.
     *
     * @param array{name: string, format: string, orientation: string, summaries: array{reports: array<int, string>, pick_type: array<int, int>, pick_area: array<int, int>}} $saved
     */
    private static function getSummaryPdfResponse(array $saved): Response
    {
        $config         = $saved['summaries'];
        [$blocks, $count] = self::getSummaryPdfSections(
            $config['reports'],
            ['type' => $config['pick_type'], 'area' => $config['pick_area']],
            ['picked' => $config['age_picked'] ?? true, 'marked' => $config['age_marked'] ?? false],
        );
        $printed = '<p>' . htmlescape(sprintf(__('Printed on %s', 'renewalplan'), Html::convDateTime(date('Y-m-d H:i:s')))) . '</p>';

        return self::makePdfResponse(
            $printed,
            $saved['name'],
            self::getFileSlug($saved['name']),
            $saved['orientation'],
            $saved['format'],
            $count,
            $blocks,
        );
    }

    /**
     * Active filters in words, printed at the top of the PDF.
     *
     * @param array{q: string, area: array<int, int>, type: array<int, int>, locations_id: int, os: string, os_not: bool, status: array<int, string>, year: int, review: int} $filters
     */
    private static function describeFilters(array $filters): string
    {
        $parts = [];
        if ($filters['q'] !== '') {
            $parts[] = sprintf('%s: "%s"', __('Search'), $filters['q']);
        }

        $names = static function (array $ids, array $list, string $none): string {
            return implode(', ', array_map(
                static fn(int $id): string => $id === -1 ? $none : ($list[$id] ?? (string) $id),
                $ids,
            ));
        };
        if ($filters['area'] !== []) {
            $areas   = array_map(static fn(array $area): string => $area['name'], Area::getList());
            $parts[] = Area::getTypeName(1) . ': ' . $names($filters['area'], $areas, __('Without area', 'renewalplan'));
        }
        if ($filters['type'] !== []) {
            $types = [];
            foreach ((new ComputerType())->find(['id' => array_values(array_filter($filters['type'], static fn(int $id): bool => $id > 0)) ?: [0]]) as $type) {
                $types[(int) $type['id']] = (string) $type['name'];
            }
            $parts[] = ComputerType::getTypeName(1) . ': ' . $names($filters['type'], $types, __('Without type', 'renewalplan'));
        }
        if ($filters['locations_id'] > 0) {
            $parts[] = Location::getTypeName(1) . ': ' . Dropdown::getDropdownName(Location::getTable(), $filters['locations_id']);
        }
        if (($filters['os'] ?? '') !== '') {
            $parts[] = sprintf(
                '%s: %s "%s"',
                OperatingSystem::getTypeName(1),
                !empty($filters['os_not']) ? __('does not contain', 'renewalplan') : __('contains', 'renewalplan'),
                $filters['os'],
            );
        }
        if ($filters['status'] !== []) {
            $labels  = self::getStatusLabels();
            $parts[] = __('Status', 'renewalplan') . ': ' . implode(', ', array_map(static fn(string $status): string => $labels[$status], $filters['status']));
        }
        if ($filters['year'] > 0) {
            $parts[] = __('Renewal year', 'renewalplan') . ': ' . $filters['year'];
        }
        if (($filters['age'] ?? '') !== '') {
            $parts[] = __('Age (years)', 'renewalplan') . ': ' . self::getAgeOptions()[$filters['age']];
        }
        if ($filters['review'] === self::REVIEW_MARKED) {
            $parts[] = __('Only to renew', 'renewalplan');
        } elseif ($filters['review'] === self::REVIEW_NOT_MARKED) {
            $parts[] = __('Only not marked to renew', 'renewalplan');
        }

        return implode(' · ', $parts);
    }

    /**
     * Neutralize spreadsheet formulas (CSV injection): a cell starting with
     * = + - @ or a control char is prefixed with a quote.
     */
    public static function csvCell(mixed $value): string
    {
        $value = (string) $value;
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }
}
