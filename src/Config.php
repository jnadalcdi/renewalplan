<?php

/**
 * -------------------------------------------------------------------------
 * Myplugin plugin for GLPI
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
 * @copyright Copyright (C) 2026 by the Myplugin plugin team.
 * @license   MIT https://opensource.org/licenses/mit-license.php
 * @link      https://github.com/pluginsGLPI/myplugin
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Myplugin;

use CommonDBTM;
use CommonGLPI;
use Config as GlpiConfig;
use Glpi\Application\View\TemplateRenderer;
use Session;

/**
 * Plugin configuration, stored in glpi_configs under the "plugin:myplugin" context.
 *
 * The form posts to the core Config form, which checks the "config" UPDATE right
 * and the CSRF token, then calls configUpdate() to filter the input.
 */
final class Config extends CommonDBTM
{
    public const CONTEXT = 'plugin:myplugin';

    public const MESSAGE_MAX_LENGTH = 255;
    public const MAX_ITEMS_MIN = 1;
    public const MAX_ITEMS_MAX = 1000;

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
            'enabled'   => '1',
            'message'   => '',
            'max_items' => '50',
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
        return __('Myplugin', 'myplugin');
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

        TemplateRenderer::getInstance()->display('@myplugin/config.html.twig', [
            'action'         => GlpiConfig::getFormURL(),
            'config'         => self::getValues(),
            'config_context' => self::CONTEXT,
            'config_class'   => self::class,
            'max_length'     => self::MESSAGE_MAX_LENGTH,
            'max_items_min'  => self::MAX_ITEMS_MIN,
            'max_items_max'  => self::MAX_ITEMS_MAX,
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

        if (array_key_exists('enabled', $input) && is_scalar($input['enabled'])) {
            $clean['enabled'] = ((string) $input['enabled'] === '1') ? '1' : '0';
        }

        if (array_key_exists('message', $input) && is_string($input['message'])) {
            $clean['message'] = mb_substr(trim($input['message']), 0, self::MESSAGE_MAX_LENGTH);
        }

        if (array_key_exists('max_items', $input)) {
            $max_items = filter_var($input['max_items'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => self::MAX_ITEMS_MIN, 'max_range' => self::MAX_ITEMS_MAX],
            ]);
            if ($max_items === false) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('Max items must be between %1$d and %2$d.', 'myplugin'),
                        self::MAX_ITEMS_MIN,
                        self::MAX_ITEMS_MAX,
                    )),
                    false,
                    ERROR,
                );

                return [];
            } else {
                $clean['max_items'] = (string) $max_items;
            }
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

    public static function uninstall(): void
    {
        $existing = GlpiConfig::getConfigurationValues(self::CONTEXT);
        if ($existing !== []) {
            GlpiConfig::deleteConfigurationValues(self::CONTEXT, array_keys($existing));
        }
    }
}
