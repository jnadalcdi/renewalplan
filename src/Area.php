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

use CommonDropdown;
use Glpi\DBAL\QueryFunction;
use Session;

/**
 * Area of use of a computer (e.g. Office, Technical office, Production) with
 * its default renewal period in years. Managed in Setup > Dropdowns; the
 * years (and per computer type exceptions) are also editable in the plan setup.
 */
final class Area extends CommonDropdown
{
    public const YEARS_MIN = 1;
    public const YEARS_MAX = 50;

    public static $rightname = 'dropdown';

    public static function getTypeName($nb = 0): string
    {
        return _n('Area of use', 'Areas of use', $nb, 'renewalplan');
    }

    public static function getIcon(): string
    {
        return 'ti ti-building-factory-2';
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
        // Computers of a purged area become "without area"; its exceptions go away
        (new ComputerArea())->deleteByCriteria([self::getForeignKeyField() => $this->getID()], true);
        (new AreaTypePeriod())->deleteByCriteria([self::getForeignKeyField() => $this->getID()], true);
    }

    public const NAME_MAX_LENGTH = 255;

    /**
     * Number of computers assigned to each area.
     *
     * @return array<int, int> areas_id => count
     */
    public static function getComputerCounts(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $fk     = self::getForeignKeyField();
        $counts = [];
        foreach (
            $DB->request([
                'SELECT'  => [$fk, QueryFunction::count('id', alias: 'cpt')],
                'FROM'    => ComputerArea::getTable(),
                'GROUPBY' => $fk,
            ]) as $row
        ) {
            $counts[(int) $row[$fk]] = (int) $row['cpt'];
        }

        return $counts;
    }

    /**
     * Validate the areas part of the plan setup form.
     *
     * Inputs: area_names[id], area_years[id], delete_areas[] (ids),
     * new_area_name, new_area_years.
     *
     * @param array<string, mixed> $input
     *
     * @return array{rename: array<int, string>, years: array<int, int>, delete: array<int, int>, new: ?array{name: string, years: int}}|string
     *         changes to apply, or an error message
     */
    public static function validateSetupForm(array $input): array|string
    {
        $areas   = self::getList();
        $changes = ['rename' => [], 'years' => [], 'delete' => [], 'new' => null];

        $delete = $input['delete_areas'] ?? [];
        if (!is_array($delete)) {
            return __('Invalid form.', 'renewalplan');
        }
        foreach ($delete as $id) {
            if (is_scalar($id) && isset($areas[(int) $id])) {
                $changes['delete'][] = (int) $id;
            }
        }

        $names = $input['area_names'] ?? [];
        $years = $input['area_years'] ?? [];
        if (!is_array($names) || !is_array($years)) {
            return __('Invalid form.', 'renewalplan');
        }

        // Final name of each remaining area; only names changed in this form
        // (renamed or new) are checked for duplicates, so areas created with
        // the same name elsewhere (Setup > Dropdowns) never block a save.
        $final_names   = [];
        $changed_names = [];
        foreach ($areas as $id => $area) {
            if (in_array($id, $changes['delete'], true)) {
                continue;
            }

            $name = $area['name'];
            if (array_key_exists($id, $names)) {
                $name = is_string($names[$id]) ? trim($names[$id]) : '';
                if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
                    return __('Each area of use needs a name.', 'renewalplan');
                }
                if ($name !== $area['name']) {
                    $changes['rename'][$id] = $name;
                    $changed_names[]        = mb_strtolower($name);
                }
            }
            $final_names[] = mb_strtolower($name);

            if (array_key_exists($id, $years)) {
                $value = AreaTypePeriod::validateYears($years[$id]);
                if (!is_int($value)) {
                    return self::yearsError();
                }
                if ($value !== $area['years']) {
                    $changes['years'][$id] = $value;
                }
            }
        }

        $new_name = is_string($input['new_area_name'] ?? null) ? trim($input['new_area_name']) : '';
        if ($new_name !== '') {
            if (mb_strlen($new_name) > self::NAME_MAX_LENGTH) {
                return __('Each area of use needs a name.', 'renewalplan');
            }
            $new_years = AreaTypePeriod::validateYears($input['new_area_years'] ?? '');
            if (!is_int($new_years)) {
                return self::yearsError();
            }
            $changes['new']  = ['name' => $new_name, 'years' => $new_years];
            $final_names[]   = mb_strtolower($new_name);
            $changed_names[] = mb_strtolower($new_name);
        }

        $occurrences = array_count_values($final_names);
        foreach ($changed_names as $name) {
            if ($occurrences[$name] > 1) {
                return __('Two areas of use cannot have the same name.', 'renewalplan');
            }
        }

        return $changes;
    }

    private static function yearsError(): string
    {
        return sprintf(
            __('Renewal periods must be between %1$d and %2$d years. Each area needs a period; exceptions can be left empty.', 'renewalplan'),
            AreaTypePeriod::YEARS_MIN,
            AreaTypePeriod::YEARS_MAX,
        );
    }

    /**
     * Apply the output of validateSetupForm(). Deleting an area purges it:
     * its computers become "without area" and its exceptions are removed.
     *
     * @param array{rename: array<int, string>, years: array<int, int>, delete: array<int, int>, new: ?array{name: string, years: int}} $changes
     *
     * @return bool false if any write failed (the caller rolls back)
     */
    public static function applySetupForm(array $changes): bool
    {
        $area = new self();
        foreach ($changes['delete'] as $id) {
            if (!$area->delete(['id' => $id], true)) {
                return false;
            }
        }
        foreach (array_keys($changes['rename'] + $changes['years']) as $id) {
            $update = ['id' => $id];
            if (isset($changes['rename'][$id])) {
                $update['name'] = $changes['rename'][$id];
            }
            if (isset($changes['years'][$id])) {
                $update['renewal_years'] = $changes['years'][$id];
            }
            if (!$area->update($update)) {
                return false;
            }
        }
        if ($changes['new'] !== null) {
            return $area->add(['name' => $changes['new']['name'], 'renewal_years' => $changes['new']['years']]) !== false;
        }

        return true;
    }

    /**
     * Areas sorted by name.
     *
     * @return array<int, array{id: int, name: string, years: int}>
     */
    public static function getList(): array
    {
        $areas = [];
        foreach ((new self())->find([], ['name']) as $area) {
            $areas[(int) $area['id']] = [
                'id'    => (int) $area['id'],
                'name'  => (string) $area['name'],
                'years' => (int) $area['renewal_years'],
            ];
        }

        return $areas;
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
