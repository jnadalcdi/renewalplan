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

namespace GlpiPlugin\Renewalplan;

use CommonDBTM;
use CommonGLPI;
use ComputerType;
use Config as GlpiConfig;
use Glpi\Application\View\TemplateRenderer;
use Session;

/**
 * Plugin configuration: warning period stored in glpi_configs (context
 * "plugin:renewalplan") and renewal years per computer type (TypePeriod).
 *
 * The form posts to the core Config form, which checks the "config" UPDATE right
 * and the CSRF token, then calls configUpdate() to filter the input.
 */
final class Config extends CommonDBTM
{
    public const CONTEXT = 'plugin:renewalplan';

    public const WARNING_MONTHS_MIN = 1;
    public const WARNING_MONTHS_MAX = 60;

    protected static $notable = true;

    public static $rightname = 'config';

    /**
     * Default values; also the whitelist of accepted configuration keys.
     *
     * @return array<string, string>
     */
    public static function getDefaults(): array
    {
        return [
            // A computer is "expiring soon" when its renewal date is within this many months.
            'warning_months' => '12',
        ];
    }

    /**
     * Current configuration, with defaults for missing keys.
     *
     * @return array<string, string>
     */
    public static function getValues(): array
    {
        $stored = GlpiConfig::getConfigurationValues(self::CONTEXT, array_keys(self::getDefaults()));

        return array_merge(self::getDefaults(), $stored);
    }

    public static function getTypeName($nb = 0): string
    {
        return __('Renewal plan', 'renewalplan');
    }

    /**
     * URL of the plugin tab in Setup > General.
     */
    public static function getConfigPageURL(): string
    {
        return GlpiConfig::getFormURL() . '?forcetab=' . urlencode(self::class . '$1');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$withtemplate && $item instanceof GlpiConfig && Session::haveRight('config', UPDATE)) {
            return self::createTabEntry(self::getTypeName(), 0, null, 'ti ti-puzzle');
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof GlpiConfig) {
            (new self())->showConfigForm();
        }

        return true;
    }

    public function showConfigForm(): bool
    {
        if (!Session::haveRight('config', UPDATE)) {
            return false;
        }

        $periods = TypePeriod::getAll();
        $types   = [];
        foreach ((new ComputerType())->find([], ['name']) as $type) {
            $types[] = [
                'id'    => (int) $type['id'],
                'name'  => (string) $type['name'],
                'years' => $periods[(int) $type['id']] ?? null,
            ];
        }

        TemplateRenderer::getInstance()->display('@renewalplan/config.html.twig', [
            'action'         => GlpiConfig::getFormURL(),
            'config'         => self::getValues(),
            'types'          => $types,
            'types_url'      => ComputerType::getSearchURL(),
            'can_add_type'   => ComputerType::canCreate(),
            'years_min'      => TypePeriod::YEARS_MIN,
            'years_max'      => TypePeriod::YEARS_MAX,
            'config_context' => self::CONTEXT,
            'config_class'   => self::class,
            'months_min'     => self::WARNING_MONTHS_MIN,
            'months_max'     => self::WARNING_MONTHS_MAX,
        ]);

        return true;
    }

    /**
     * Called by core Config::prepareInputForUpdate() before saving.
     * Only whitelisted keys are kept and each value is validated, so a
     * forged request cannot store arbitrary keys in the plugin context.
     * If any value is invalid nothing is saved (no partial updates).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, string>
     */
    public static function configUpdate($input): array
    {
        $clean = [];

        // Renewal years per computer type: validated first, saved only if
        // the whole form is valid. Stored in the plugin table, not in glpi_configs.
        $periods = null;
        if (array_key_exists('type_years', $input)) {
            $periods = TypePeriod::validate($input['type_years']);
            if ($periods === false) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('The renewal period must be between %1$d and %2$d years (leave it empty to exclude the type).', 'renewalplan'),
                        TypePeriod::YEARS_MIN,
                        TypePeriod::YEARS_MAX,
                    )),
                    false,
                    ERROR,
                );

                return [];
            }
        }

        if (array_key_exists('warning_months', $input)) {
            $months = is_scalar($input['warning_months'])
                ? filter_var($input['warning_months'], FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => self::WARNING_MONTHS_MIN, 'max_range' => self::WARNING_MONTHS_MAX],
                ])
                : false;
            if ($months === false) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('The warning period must be between %1$d and %2$d months.', 'renewalplan'),
                        self::WARNING_MONTHS_MIN,
                        self::WARNING_MONTHS_MAX,
                    )),
                    false,
                    ERROR,
                );

                return [];
            }
            $clean['warning_months'] = (string) $months;
        }

        if ($periods !== null) {
            TypePeriod::saveAll($periods);
        }

        return $clean;
    }

    /**
     * Store defaults for keys that are not yet set (keeps existing values on reinstall).
     */
    public static function install(): void
    {
        $existing = GlpiConfig::getConfigurationValues(self::CONTEXT);
        $missing  = array_diff_key(self::getDefaults(), $existing);
        if ($missing !== []) {
            GlpiConfig::setConfigurationValues(self::CONTEXT, $missing);
        }
    }

    /**
     * Remove settings that are no longer used (example settings of 0.0.1).
     */
    public static function deleteObsoleteValues(): void
    {
        GlpiConfig::deleteConfigurationValues(self::CONTEXT, ['enabled', 'message', 'max_items']);
    }

    public static function uninstall(): void
    {
        $existing = GlpiConfig::getConfigurationValues(self::CONTEXT);
        if ($existing !== []) {
            GlpiConfig::deleteConfigurationValues(self::CONTEXT, array_keys($existing));
        }
    }
}
