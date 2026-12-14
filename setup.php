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

use Glpi\Plugin\Hooks;
use GlpiPlugin\Renewalplan\ComputerRenewal;
use GlpiPlugin\Renewalplan\Config;
use GlpiPlugin\Renewalplan\LicenseAlert;
use GlpiPlugin\Renewalplan\LicenseRenewal;
use GlpiPlugin\Renewalplan\Renewal;

/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define('PLUGIN_RENEWALPLAN_VERSION', '0.23.1');

// Minimal GLPI version, inclusive
/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define("PLUGIN_RENEWALPLAN_MIN_GLPI_VERSION", "11.0.0");

// Maximum GLPI version, exclusive
/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define("PLUGIN_RENEWALPLAN_MAX_GLPI_VERSION", "11.0.99");

/**
 * Init hooks of the plugin.
 * REQUIRED
 */
function plugin_init_renewalplan(): void
{
    /** @var array<string, array<string, mixed>> $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    Plugin::registerClass(Config::class, ['addtabon' => \Config::class]);
    Plugin::registerClass(ComputerRenewal::class, ['addtabon' => Computer::class]);
    // E-mail alert of the licenses about to expire (Setup > Notifications)
    Plugin::registerClass(LicenseAlert::class, ['notificationtemplates_types' => true]);

    // Assets > Computer renewal plan / License renewal plan
    $menu = array_values(array_filter([
        Renewal::canView() ? Renewal::class : null,
        LicenseRenewal::canView() ? LicenseRenewal::class : null,
    ]));
    if ($menu !== []) {
        $PLUGIN_HOOKS['menu_toadd']['renewalplan'] = ['assets' => $menu];
    }

    // "Assign area of use" on the computer list (see plugin_renewalplan_MassiveActions)
    $PLUGIN_HOOKS['use_massive_action']['renewalplan'] = 1;

    // Confirmation when deleting an area with computers (setup tab).
    // Static file in public/js instead of an inline script: CSP compliant
    // without the csp_nonce() Twig function, missing in early GLPI 11.0.x.
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['renewalplan'] = ['js/renewalplan.js'];
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['renewalplan']        = ['css/renewalplan.css'];

    // Clean plugin data when a computer or a computer type is purged
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['renewalplan'] = [
        Computer::class     => 'plugin_renewalplan_item_purge_computer',
        ComputerType::class => 'plugin_renewalplan_item_purge_computertype',
        SoftwareLicense::class => 'plugin_renewalplan_item_purge_softwarelicense',
    ];

    // Wrench icon in Setup > Plugins
    if (Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS['config_page']['renewalplan'] = 'front/config.php';
    }
}

/**
 * Get the name and the version of the plugin
 * REQUIRED
 *
 * @return array{
 *      name: string,
 *      version: string,
 *      author: string,
 *      license: string,
 *      homepage: string,
 *      requirements: array{
 *          glpi: array{
 *              min: string,
 *              max: string,
 *          }
 *      }
 * }
 */
function plugin_version_renewalplan(): array
{
    return [
        'name'           => 'Renewal Plan',
        'version'        => PLUGIN_RENEWALPLAN_VERSION,
        'author'         => 'Javier Nadal',
        'license'        => 'MIT',
        // No inline scripts without nonce: keeps GLPI's Content Security Policy enabled
        'csp_compliant'  => true,
        'homepage'       => '',
        'requirements'   => [
            'glpi' => [
                'min' => PLUGIN_RENEWALPLAN_MIN_GLPI_VERSION,
                'max' => PLUGIN_RENEWALPLAN_MAX_GLPI_VERSION,
            ],
        ],
    ];
}

/**
 * Check pre-requisites before install
 * OPTIONAL
 */
function plugin_renewalplan_check_prerequisites(): bool
{
    return true;
}

/**
 * Check configuration process
 * OPTIONAL
 *
 * @param bool $verbose Whether to display message on failure. Defaults to false.
 */
function plugin_renewalplan_check_config(bool $verbose = false): bool
{
    // Your configuration check
    return true;

    // Example:
    // if ($verbose) {
    //    echo __('Installed / not configured', 'renewalplan');
    // }
    // return false;
}
