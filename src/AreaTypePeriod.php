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
use ComputerType;
use DBConnection;

/**
 * Exceptions to the renewal period of an area for a given computer type
 * (e.g. Office = 6 years, but Office + Laptop = 5 years).
 * Edited from the plan setup (Setup > General > Renewal plan).
 */
final class AreaTypePeriod extends CommonDBTM
{
    public const YEARS_MIN = 1;
    public const YEARS_MAX = 50;

    public static $rightname = 'config';

    public static function getTypeName($nb = 0): string
    {
        return _n('Renewal period exception', 'Renewal period exceptions', $nb, 'renewalplan');
    }

    /**
     * @return array<int, array<int, int>> areas_id => [computertypes_id => years]
     */
    public static function getAll(): array
    {
        $fk         = Area::getForeignKeyField();
        $exceptions = [];
        foreach ((new self())->find() as $row) {
            $exceptions[(int) $row[$fk]][(int) $row['computertypes_id']] = (int) $row['renewal_years'];
        }

        return $exceptions;
    }

    /**
     * Renewal years of a computer: exception for (area, type) if any, else the area default.
     *
     * @param array<int, array<int, int>> $exceptions output of getAll()
     *
     * @return array{years: ?int, source: string} source: 'exception', 'area' or 'none'
     */
    public static function resolve(?int $area_years, int $areas_id, int $types_id, array $exceptions): array
    {
        if ($areas_id > 0 && $types_id > 0 && isset($exceptions[$areas_id][$types_id])) {
            return ['years' => $exceptions[$areas_id][$types_id], 'source' => 'exception'];
        }
        if ($areas_id > 0 && $area_years !== null && $area_years > 0) {
            return ['years' => $area_years, 'source' => 'area'];
        }

        return ['years' => null, 'source' => 'none'];
    }

    /**
     * Validate a years value: '' or '0' => null, integer in range => int, else false.
     */
    public static function validateYears(mixed $years): int|null|false
    {
        if (!is_scalar($years)) {
            return false;
        }
        $years = trim((string) $years);
        if ($years === '' || $years === '0') {
            return null;
        }

        return filter_var($years, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => self::YEARS_MIN, 'max_range' => self::YEARS_MAX],
        ]);
    }

    /**
     * Validate posted exceptions[areas_id][computertypes_id] = years.
     * Unknown areas or types (deleted meanwhile) are ignored.
     *
     * @param array<int, int> $area_ids existing area ids
     *
     * @return array<int, array<int, int|null>>|false null = remove the exception
     */
    public static function validate(mixed $input, array $area_ids): array|false
    {
        if (!is_array($input)) {
            return false;
        }

        $type_ids = array_map('intval', array_column((new ComputerType())->find(), 'id'));
        $clean    = [];
        foreach ($input as $areas_id => $by_type) {
            $areas_id = filter_var($areas_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($areas_id === false || !is_array($by_type)) {
                return false;
            }
            if (!in_array($areas_id, $area_ids, true)) {
                continue;
            }
            foreach ($by_type as $types_id => $years) {
                $types_id = filter_var($types_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $years    = self::validateYears($years);
                if ($types_id === false || $years === false) {
                    return false;
                }
                if (in_array($types_id, $type_ids, true)) {
                    $clean[$areas_id][$types_id] = $years;
                }
            }
        }

        return $clean;
    }

    /**
     * Save validated exceptions (output of validate()).
     *
     * @param array<int, array<int, int|null>> $exceptions
     *
     * @return bool false if any write failed (the caller rolls back)
     */
    public static function saveAll(array $exceptions): bool
    {
        $fk      = Area::getForeignKeyField();
        $current = self::getAll();
        $item    = new self();

        foreach ($exceptions as $areas_id => $by_type) {
            foreach ($by_type as $types_id => $years) {
                $crit   = [$fk => $areas_id, 'computertypes_id' => $types_id];
                $exists = isset($current[$areas_id][$types_id]);
                if ($years === null) {
                    if ($exists) {
                        if (!$item->deleteByCriteria($crit, true)) {
                            return false;
                        }
                    }
                } elseif (!$exists) {
                    if ($item->add($crit + ['renewal_years' => $years]) === false) {
                        return false;
                    }
                } elseif ($current[$areas_id][$types_id] !== $years && $item->getFromDBByCrit($crit)) {
                    if (!$item->update(['id' => $item->getID(), 'renewal_years' => $years])) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * ITEM_PURGE hook: forget the exceptions of a purged computer type.
     */
    public static function cleanForType(ComputerType $type): void
    {
        (new self())->deleteByCriteria(['computertypes_id' => $type->getID()], true);
    }

    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = self::getTable();
        if ($DB->tableExists($table)) {
            return;
        }

        $sign = DBConnection::getDefaultPrimaryKeySignOption();
        $fk   = Area::getForeignKeyField();
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `$fk` int {$sign} NOT NULL DEFAULT '0',
                `computertypes_id` int {$sign} NOT NULL DEFAULT '0',
                `renewal_years` int NOT NULL DEFAULT '6',
                PRIMARY KEY (`id`),
                UNIQUE KEY `area_type` (`$fk`, `computertypes_id`),
                KEY `computertypes_id` (`computertypes_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=" . DBConnection::getDefaultCharset()
            . ' COLLATE=' . DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
        );
    }
}
