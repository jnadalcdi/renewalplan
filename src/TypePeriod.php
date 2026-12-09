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
use ComputerType;
use DBConnection;

/**
 * Renewal period (in years) of each GLPI computer type (glpi_computertypes).
 * One row per configured type; types without a row are not in the plan.
 * Edited from the plugin tab in Setup > General.
 */
final class TypePeriod extends CommonDBTM
{
    public const YEARS_MIN = 1;
    public const YEARS_MAX = 50;

    public static $rightname = 'config';

    public static function getTypeName($nb = 0): string
    {
        return _n('Renewal period', 'Renewal periods', $nb, 'renewalplan');
    }

    /**
     * Configured periods.
     *
     * @return array<int, int> computertypes_id => years
     */
    public static function getAll(): array
    {
        $periods = [];
        foreach ((new self())->find() as $row) {
            $periods[(int) $row['computertypes_id']] = (int) $row['renewal_years'];
        }

        return $periods;
    }

    /**
     * Validate the posted periods. Empty value = type not in the plan.
     *
     * @param mixed $input computertypes_id => years
     *
     * @return array<int, int|null>|false computertypes_id => years (null to remove), false if invalid
     */
    public static function validate(mixed $input): array|false
    {
        if (!is_array($input)) {
            return false;
        }

        $existing_types = array_map('intval', array_column((new ComputerType())->find(), 'id'));
        $clean          = [];
        foreach ($input as $types_id => $years) {
            $types_id = filter_var($types_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($types_id === false || !is_scalar($years)) {
                return false;
            }
            if (!in_array($types_id, $existing_types, true)) {
                continue; // type deleted meanwhile: ignore it, keep the other edits
            }

            $years = trim((string) $years);
            if ($years === '' || $years === '0') {
                $clean[$types_id] = null;
                continue;
            }

            $years = filter_var($years, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => self::YEARS_MIN, 'max_range' => self::YEARS_MAX],
            ]);
            if ($years === false) {
                return false;
            }
            $clean[$types_id] = $years;
        }

        return $clean;
    }

    /**
     * Save validated periods (output of validate()).
     *
     * @param array<int, int|null> $periods
     */
    public static function saveAll(array $periods): void
    {
        $current = self::getAll();
        $period  = new self();

        foreach ($periods as $types_id => $years) {
            $exists = array_key_exists($types_id, $current);
            if ($years === null) {
                if ($exists) {
                    $period->deleteByCriteria(['computertypes_id' => $types_id], true);
                }
            } elseif (!$exists) {
                $period->add(['computertypes_id' => $types_id, 'renewal_years' => $years]);
            } elseif ($current[$types_id] !== $years && $period->getFromDBByCrit(['computertypes_id' => $types_id])) {
                $period->update(['id' => $period->getID(), 'renewal_years' => $years]);
            }
        }
    }

    /**
     * ITEM_PURGE hook: forget the period of a purged computer type.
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

        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();

        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `computertypes_id` int {$sign} NOT NULL DEFAULT '0',
                `renewal_years` int NOT NULL DEFAULT '6',
                PRIMARY KEY (`id`),
                UNIQUE KEY `computertypes_id` (`computertypes_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC",
        );
    }

    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->dropTable(self::getTable(), true);
    }
}
