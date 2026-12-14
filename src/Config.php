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
use CommonGLPI;
use ComputerType;
use Config as GlpiConfig;
use Glpi\Application\View\TemplateRenderer;
use Session;
use State;

/**
 * Plugin configuration: warning period stored in glpi_configs (context
 * "plugin:renewalplan"), default years per area of use (Area) and
 * exceptions per area and computer type (AreaTypePeriod).
 *
 * The form posts to the core Config form, which checks the "config" UPDATE right
 * and the CSRF token, then calls configUpdate() to filter the input.
 */
final class Config extends CommonDBTM
{
    public const CONTEXT = 'plugin:renewalplan';

    public const WARNING_MONTHS_MIN = 1;
    public const WARNING_MONTHS_MAX = 60;

    public const LICENSE_WARNING_DAYS_MIN = 1;
    public const LICENSE_WARNING_DAYS_MAX = 365;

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
            // GLPI states (glpi_states.id, 0 = no state) left out of the plan, JSON list.
            // Stored as exclusions so that new states are included by default.
            'excluded_states' => '[]',
            // A license is "expiring soon" (and e-mailed) within this many days of its expiry date.
            'license_warning_days' => '30',
        ];
    }

    /**
     * States left out of the plan (0 = computers without state).
     *
     * @return array<int, int>
     */
    public static function getExcludedStates(): array
    {
        $ids = json_decode(self::getValues()['excluded_states'], true);

        return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
    }

    /**
     * GLPI states that can be chosen, plus "no state" (id 0).
     *
     * @return array<int, string> id => name
     */
    private static function getSelectableStates(): array
    {
        $states = [0 => __('Without state', 'renewalplan')];
        foreach ((new State())->find([], ['completename']) as $state) {
            $states[(int) $state['id']] = (string) $state['completename'];
        }

        return $states;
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

        $types = [];
        foreach ((new ComputerType())->find([], ['name']) as $type) {
            $types[] = ['id' => (int) $type['id'], 'name' => (string) $type['name']];
        }

        $excluded = self::getExcludedStates();
        $states   = [];
        foreach (self::getSelectableStates() as $id => $name) {
            $states[] = ['id' => $id, 'name' => $name, 'included' => !in_array($id, $excluded, true)];
        }

        TemplateRenderer::getInstance()->display('@renewalplan/config.html.twig', [
            'states'         => $states,
            'states_url'     => State::getSearchURL(),
            'can_states'     => State::canView(),
            'action'         => GlpiConfig::getFormURL(),
            'config'         => self::getValues(),
            'areas'          => array_values(Area::getList()),
            'area_counts'    => Area::getComputerCounts(),
            'name_max'       => Area::NAME_MAX_LENGTH,
            'exceptions'     => AreaTypePeriod::getAll(),
            'types'          => $types,
            'area_label'     => Area::getTypeName(1),
            'types_url'      => ComputerType::getSearchURL(),
            'can_add_type'   => ComputerType::canCreate(),
            'years_min'      => AreaTypePeriod::YEARS_MIN,
            'years_max'      => AreaTypePeriod::YEARS_MAX,
            'config_context' => self::CONTEXT,
            'config_class'   => self::class,
            'months_min'     => self::WARNING_MONTHS_MIN,
            'months_max'     => self::WARNING_MONTHS_MAX,
            'license_days_min' => self::LICENSE_WARNING_DAYS_MIN,
            'license_days_max' => self::LICENSE_WARNING_DAYS_MAX,
            'license_alerts'   => LicenseAlert::getSetupState(),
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

        // Areas (add / rename / delete / years) and exceptions per area + type:
        // everything is validated first and saved only if the whole form is
        // valid. Stored in the plugin tables, not in glpi_configs.
        $area_changes = null;
        $exceptions   = null;
        if (!empty($input['_areas_form'])) {
            $area_changes = Area::validateSetupForm($input);
            if (is_string($area_changes)) {
                Session::addMessageAfterRedirect(htmlescape($area_changes), false, ERROR);

                return [];
            }
            $remaining  = array_diff(array_keys(Area::getList()), $area_changes['delete']);
            $exceptions = AreaTypePeriod::validate($input['exceptions'] ?? [], array_values($remaining));
            if ($exceptions === false) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('Renewal periods must be between %1$d and %2$d years. Each area needs a period; exceptions can be left empty.', 'renewalplan'),
                        AreaTypePeriod::YEARS_MIN,
                        AreaTypePeriod::YEARS_MAX,
                    )),
                    false,
                    ERROR,
                );

                return [];
            }
        }

        // States: the form sends the checked (included) ones; store the others.
        if (!empty($input['_states_form'])) {
            $included = $input['included_states'] ?? [];
            if (!is_array($included)) {
                return [];
            }
            $shown    = $input['states_shown'] ?? [];
            if (!is_array($shown)) {
                return [];
            }
            $included = array_map('intval', array_filter($included, 'is_scalar'));
            $shown    = array_map('intval', array_filter($shown, 'is_scalar'));
            $existing = array_keys(self::getSelectableStates());
            // Only the states shown in the form are changed: a state created
            // meanwhile stays included, as new states are by default.
            $excluded = array_values(array_intersect(
                $existing,
                array_merge(
                    array_diff(self::getExcludedStates(), $shown),
                    array_diff($shown, $included),
                ),
            ));
            sort($excluded);
            $clean['excluded_states'] = json_encode($excluded);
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

        if (array_key_exists('license_warning_days', $input)) {
            $days = is_scalar($input['license_warning_days'])
                ? filter_var($input['license_warning_days'], FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => self::LICENSE_WARNING_DAYS_MIN, 'max_range' => self::LICENSE_WARNING_DAYS_MAX],
                ])
                : false;
            if ($days === false) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('The license warning period must be between %1$d and %2$d days.', 'renewalplan'),
                        self::LICENSE_WARNING_DAYS_MIN,
                        self::LICENSE_WARNING_DAYS_MAX,
                    )),
                    false,
                    ERROR,
                );

                return [];
            }
            $clean['license_warning_days'] = (string) $days;
        }

        // Apply area and exception changes in one transaction: if any write
        // fails, nothing is saved (neither the plugin settings returned below).
        if ($area_changes !== null || is_array($exceptions)) {
            /** @var \DBmysql $DB */
            global $DB;

            $DB->beginTransaction();
            $ok = ($area_changes === null || Area::applySetupForm($area_changes))
                && (!is_array($exceptions) || AreaTypePeriod::saveAll($exceptions));
            if (!$ok) {
                $DB->rollBack();
                Session::addMessageAfterRedirect(
                    __s('The renewal plan setup could not be saved. No change has been made.', 'renewalplan'),
                    false,
                    ERROR,
                );

                return [];
            }
            $DB->commit();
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
