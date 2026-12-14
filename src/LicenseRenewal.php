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
use DateTimeImmutable;
use DbUtils;
use Glpi\Application\View\TemplateRenderer;
use Html;
use Session;
use Software;
use SoftwareLicense;
use SoftwareLicenseType;

/**
 * License renewal plan (Assets > License renewal plan): software licenses
 * of GLPI with their expiry date, expired or expiring soon first. The
 * e-mail alerts are sent by LicenseAlert (automatic action).
 */
final class LicenseRenewal extends CommonGLPI
{
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_SOON    = 'soon';
    public const STATUS_OK      = 'ok';
    public const STATUS_NODATE  = 'nodate';

    public static $rightname = 'license';

    public static function getTypeName($nb = 0): string
    {
        return __('License renewal plan', 'renewalplan');
    }

    public static function getMenuName(): string
    {
        return self::getTypeName();
    }

    public static function getIcon(): string
    {
        return 'ti ti-license';
    }

    public static function canView(): bool
    {
        return Session::haveRight('license', READ);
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
            self::STATUS_NODATE  => __('Without expiry date', 'renewalplan'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getStatusColors(): array
    {
        return [
            self::STATUS_EXPIRED => 'danger',
            self::STATUS_SOON    => 'warning',
            self::STATUS_OK      => 'success',
            self::STATUS_NODATE  => 'secondary',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getStatusIcons(): array
    {
        return [
            self::STATUS_EXPIRED => 'ti ti-alert-octagon',
            self::STATUS_SOON    => 'ti ti-alert-triangle',
            self::STATUS_OK      => 'ti ti-circle-check',
            self::STATUS_NODATE  => 'ti ti-help-circle',
        ];
    }

    /**
     * Days before the expiry date when a license is "expiring soon" (and alerted).
     */
    public static function getWarningDays(): int
    {
        return (int) Config::getValues()['license_warning_days'];
    }

    /**
     * Status of a license from its expiry date.
     */
    public static function getStatus(?string $expire, string $today, string $limit): string
    {
        return match (true) {
            $expire === null || $expire === '' => self::STATUS_NODATE,
            $expire < $today                   => self::STATUS_EXPIRED,
            $expire <= $limit                  => self::STATUS_SOON,
            default                            => self::STATUS_OK,
        };
    }

    /**
     * Sanitized filters of the dashboard.
     *
     * @param array<string, mixed> $params
     *
     * @return array{q: string, status: string, type: int, software: int}
     */
    public static function getFilters(array $params): array
    {
        $q      = is_string($params['q'] ?? null) ? trim(mb_substr($params['q'], 0, 100)) : '';
        $status = is_string($params['status'] ?? null) && array_key_exists($params['status'], self::getStatusLabels())
            ? $params['status'] : '';
        $type   = is_scalar($params['type'] ?? null) ? max(0, (int) $params['type']) : 0;

        $software = is_scalar($params['software'] ?? null) ? max(0, (int) $params['software']) : 0;

        return ['q' => $q, 'status' => $status, 'type' => $type, 'software' => $software];
    }

    /**
     * Licenses (not deleted, not templates) with their software, type,
     * entity, cost, assigned items and status, the soonest expiry first
     * (without date last).
     *
     * @param bool $restrict_entities only the active entities of the session (dashboard)
     *
     * @return array<int, array<string, mixed>>
     */
    public static function fetchLicenses(bool $restrict_entities = true): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $where = [
            'glpi_softwarelicenses.is_deleted'  => 0,
            'glpi_softwarelicenses.is_template' => 0,
        ];
        if ($restrict_entities) {
            $where[] = (new DbUtils())->getEntitiesRestrictCriteria('glpi_softwarelicenses', '', '', true);
        }

        $iterator = $DB->request([
            'SELECT'    => [
                'glpi_softwarelicenses.id',
                'glpi_softwarelicenses.name',
                'glpi_softwarelicenses.serial',
                'glpi_softwarelicenses.number',
                'glpi_softwarelicenses.expire',
                'glpi_softwarelicenses.entities_id',
                'glpi_softwarelicenses.softwares_id',
                'glpi_softwarelicenses.softwarelicensetypes_id',
                'glpi_softwares.name AS software',
                'glpi_softwarelicensetypes.name AS licensetype',
                'glpi_entities.completename AS entity',
                'glpi_infocoms.value AS cost',
            ],
            'FROM'      => 'glpi_softwarelicenses',
            'LEFT JOIN' => [
                'glpi_softwares'            => ['ON' => ['glpi_softwares' => 'id', 'glpi_softwarelicenses' => 'softwares_id']],
                'glpi_softwarelicensetypes' => ['ON' => ['glpi_softwarelicensetypes' => 'id', 'glpi_softwarelicenses' => 'softwarelicensetypes_id']],
                'glpi_entities'             => ['ON' => ['glpi_entities' => 'id', 'glpi_softwarelicenses' => 'entities_id']],
                'glpi_infocoms'             => ['ON' => [
                    'glpi_infocoms'         => 'items_id',
                    'glpi_softwarelicenses' => 'id',
                    ['AND' => ['glpi_infocoms.itemtype' => SoftwareLicense::class]],
                ]],
            ],
            'WHERE'     => $where,
        ]);

        // Items (computers...) using each license
        $assigned = [];
        foreach (
            $DB->request([
                'SELECT'  => ['softwarelicenses_id'],
                'COUNT'   => 'cpt',
                'FROM'    => 'glpi_items_softwarelicenses',
                'WHERE'   => ['is_deleted' => 0],
                'GROUPBY' => 'softwarelicenses_id',
            ]) as $row
        ) {
            $assigned[(int) $row['softwarelicenses_id']] = (int) $row['cpt'];
        }

        $today = date('Y-m-d');
        $limit = date('Y-m-d', strtotime('+' . self::getWarningDays() . ' days'));
        $now   = new DateTimeImmutable($today);

        $licenses = [];
        foreach ($iterator as $row) {
            $expire = $row['expire'] !== null && $row['expire'] !== '' ? (string) $row['expire'] : null;
            $days   = $expire !== null ? (int) $now->diff(new DateTimeImmutable($expire))->format('%r%a') : null;
            $licenses[] = [
                'id'          => (int) $row['id'],
                'name'        => (string) ($row['name'] ?? ''),
                'serial'      => (string) ($row['serial'] ?? ''),
                'number'      => (int) $row['number'],
                'assigned'    => $assigned[(int) $row['id']] ?? 0,
                'expire'      => $expire,
                'days'        => $days,
                'status'      => self::getStatus($expire, $today, $limit),
                'entities_id' => (int) $row['entities_id'],
                'entity'      => (string) ($row['entity'] ?? ''),
                'softwares_id' => (int) $row['softwares_id'],
                'software'    => (string) ($row['software'] ?? ''),
                'type_id'     => (int) $row['softwarelicensetypes_id'],
                'type'        => (string) ($row['licensetype'] ?? ''),
                'cost'        => $row['cost'] !== null ? (float) $row['cost'] : null,
            ];
        }

        usort($licenses, static fn(array $a, array $b): int => [
            $a['expire'] === null, $a['expire'], mb_strtolower($a['software']), mb_strtolower($a['name']),
        ] <=> [
            $b['expire'] === null, $b['expire'], mb_strtolower($b['software']), mb_strtolower($b['name']),
        ]);

        return $licenses;
    }

    /**
     * "Expires in 12 days", "Expired 3 days ago", "Expires today".
     */
    public static function getRemainingText(?int $days): string
    {
        return match (true) {
            $days === null => '',
            $days === 0    => __('Expires today', 'renewalplan'),
            $days > 0      => sprintf(_n('In %d day', 'In %d days', $days, 'renewalplan'), $days),
            default        => sprintf(_n('%d day ago', '%d days ago', -$days, 'renewalplan'), -$days),
        };
    }

    /**
     * Licenses added up per software (whole list, not the list filters):
     * number of licenses, seats (unlimited if any license is), items using
     * them, licenses per status, next expiry and cost. Alphabetical.
     *
     * @param array<int, array<string, mixed>> $licenses
     *
     * @return array{lines: array<int, array<string, mixed>>, total: array<string, mixed>}
     */
    private static function buildSoftwareSummary(array $licenses): array
    {
        $today  = date('Y-m-d');
        $empty  = static fn(): array => [
            'licenses'  => 0,
            'number'    => 0,
            'unlimited' => false,
            'assigned'  => 0,
            'cost'      => 0.0,
            'next'      => null,
            self::STATUS_EXPIRED => 0,
            self::STATUS_SOON    => 0,
            self::STATUS_OK      => 0,
            self::STATUS_NODATE  => 0,
        ];
        $add = static function (array $line, array $license) use ($today): array {
            $line['licenses']++;
            if ($license['number'] < 0) {
                $line['unlimited'] = true;
            } else {
                $line['number'] += $license['number'];
            }
            $line['assigned'] += $license['assigned'];
            $line['cost']     += $license['cost'] ?? 0.0;
            $line[$license['status']]++;
            // Next expiry still to come
            if ($license['expire'] !== null && $license['expire'] >= $today && ($line['next'] === null || $license['expire'] < $line['next'])) {
                $line['next'] = $license['expire'];
            }

            return $line;
        };

        $lines = [];
        $total = $empty();
        foreach ($licenses as $license) {
            $id         = $license['softwares_id'];
            $lines[$id] ??= ['id' => $id, 'name' => $license['software']] + $empty();
            $lines[$id] = $add($lines[$id], $license);
            $total      = $add($total, $license);
        }
        $lines = array_values($lines);
        usort($lines, static fn(array $a, array $b): int => mb_strtolower($a['name']) <=> mb_strtolower($b['name']));

        $format = static function (array $line): array {
            $line['number_text'] = $line['unlimited'] ? __('Unlimited', 'renewalplan') : (string) $line['number'];
            $line['cost_text']   = $line['cost'] > 0 ? Html::formatNumber($line['cost']) : '';
            $line['next_text']   = $line['next'] !== null ? Html::convDate($line['next']) : '';
            $line['over']        = !$line['unlimited'] && $line['assigned'] > $line['number'];

            return $line;
        };

        return ['lines' => array_map($format, $lines), 'total' => $format($total)];
    }

    /**
     * @param array{q: string, status: string, type: int, software: int} $filters
     */
    public static function showDashboard(array $filters): void
    {
        $all      = self::fetchLicenses();
        $counters = array_fill_keys(array_keys(self::getStatusLabels()), 0);
        $types    = [];
        foreach ($all as $license) {
            $counters[$license['status']]++;
            if ($license['type_id'] > 0) {
                $types[$license['type_id']] = $license['type'];
            }
        }
        asort($types);

        $q    = mb_strtolower($filters['q']);
        $rows = array_values(array_filter($all, static function (array $license) use ($filters, $q): bool {
            if ($filters['status'] !== '' && $license['status'] !== $filters['status']) {
                return false;
            }
            if ($filters['type'] > 0 && $license['type_id'] !== $filters['type']) {
                return false;
            }
            if ($filters['software'] > 0 && $license['softwares_id'] !== $filters['software']) {
                return false;
            }
            if ($q !== '') {
                $text = mb_strtolower($license['software'] . ' ' . $license['name'] . ' ' . $license['serial'] . ' ' . $license['entity']);

                return str_contains($text, $q);
            }

            return true;
        }));

        foreach ($rows as $index => $license) {
            $rows[$index] += [
                'software_url' => $license['softwares_id'] > 0 ? Software::getFormURLWithID($license['softwares_id']) : '',
                'license_url'  => SoftwareLicense::getFormURLWithID($license['id']),
                'expire_text'  => $license['expire'] !== null ? Html::convDate($license['expire']) : '',
                'remaining'    => self::getRemainingText($license['days']),
                'cost_text'    => $license['cost'] !== null ? Html::formatNumber($license['cost']) : '',
                'number_text'  => $license['number'] < 0 ? __('Unlimited', 'renewalplan') : (string) $license['number'],
            ];
        }

        $software_name = '';
        foreach ($all as $license) {
            if ($filters['software'] > 0 && $license['softwares_id'] === $filters['software']) {
                $software_name = $license['software'];
                break;
            }
        }

        TemplateRenderer::getInstance()->display('@renewalplan/licenserenewal.html.twig', [
            'filters'        => $filters,
            'software_name'  => $software_name,
            'summary'        => self::buildSoftwareSummary($all),
            'rows'           => $rows,
            'total'          => count($all),
            'counters'       => $counters,
            'types'          => $types,
            'status_labels'  => self::getStatusLabels(),
            'status_colors'  => self::getStatusColors(),
            'status_icons'   => self::getStatusIcons(),
            'warning_days'   => self::getWarningDays(),
            'base_url'       => self::getSearchURL(),
            'licenses_url'   => SoftwareLicense::getSearchURL(),
            'license_type_label' => SoftwareLicenseType::getTypeName(1),
            'can_config'     => Session::haveRight('config', UPDATE),
            'config_url'     => Config::getConfigPageURL(),
            'alerts'         => LicenseAlert::getSetupState(),
        ]);
    }
}
