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

use CommonDropdown;
use Session;

/**
 * Renewal category (e.g. Office, Technical office, Production) with its
 * renewal period in years. Managed in Setup > Dropdowns.
 */
final class Category extends CommonDropdown
{
    public const YEARS_MIN = 1;
    public const YEARS_MAX = 50;

    public static $rightname = 'dropdown';

    public static function getTypeName($nb = 0): string
    {
        return _n('Renewal category', 'Renewal categories', $nb, 'renewalplan');
    }

    public static function getIcon(): string
    {
        return 'ti ti-category';
    }

    public function getAdditionalFields(): array
    {
        return [
            [
                'name'  => 'renewal_years',
                'label' => __('Renewal period (years)', 'renewalplan'),
                'type'  => 'integer',
                'min'   => self::YEARS_MIN,
                'max'   => self::YEARS_MAX,
                'step'  => 1,
            ],
        ];
    }

    public function rawSearchOptions(): array
    {
        $options = parent::rawSearchOptions();

        $options[] = [
            'id'       => '101',
            'table'    => $this->getTable(),
            'field'    => 'renewal_years',
            'name'     => __('Renewal period (years)', 'renewalplan'),
            'datatype' => 'integer',
            'min'      => self::YEARS_MIN,
            'max'      => self::YEARS_MAX,
        ];

        return $options;
    }

    public function cleanDBonPurge(): void
    {
        // Computers of a purged category become "without category"
        (new ComputerRenewal())->deleteByCriteria([self::getForeignKeyField() => $this->getID()], true);
    }

    public function prepareInputForAdd($input)
    {
        $input = $this->checkYears($input, true);

        return $input === false ? false : parent::prepareInputForAdd($input);
    }

    public function prepareInputForUpdate($input)
    {
        $input = $this->checkYears($input, false);

        return $input === false ? false : parent::prepareInputForUpdate($input);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>|false
     */
    private function checkYears(array $input, bool $required): array|false
    {
        if (!array_key_exists('renewal_years', $input)) {
            if (!$required) {
                return $input;
            }
            $input['renewal_years'] = null;
        }

        $years = filter_var($input['renewal_years'], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => self::YEARS_MIN, 'max_range' => self::YEARS_MAX],
        ]);
        if ($years === false) {
            Session::addMessageAfterRedirect(
                htmlescape(sprintf(
                    __('The renewal period must be between %1$d and %2$d years.', 'renewalplan'),
                    self::YEARS_MIN,
                    self::YEARS_MAX,
                )),
                false,
                ERROR,
            );

            return false;
        }

        $input['renewal_years'] = $years;

        return $input;
    }
}
