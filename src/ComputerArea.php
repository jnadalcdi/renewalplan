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
use Computer;
use Html;
use MassiveAction;

/**
 * Area of use assigned to a computer (one row per computer).
 * Provides the "Assign area of use" massive action and the
 * "Area of use" column in the computer list.
 */
final class ComputerArea extends CommonDBTM
{
    public const MA_ASSIGN = 'assign_area';

    /** Search option id added to computers. */
    public const SEARCH_OPTION = 98101;

    public static $rightname = 'computer';

    public static function getTypeName($nb = 0): string
    {
        return Area::getTypeName($nb);
    }

    public static function getAreaIdForComputer(int $computers_id): int
    {
        $link = new self();
        if ($link->getFromDBByCrit(['computers_id' => $computers_id])) {
            return (int) $link->fields[Area::getForeignKeyField()];
        }

        return 0;
    }

    /**
     * Assign (or clear, with $areas_id = 0) the area of use of a computer.
     */
    public static function setAreaForComputer(int $computers_id, int $areas_id): bool
    {
        $fk = Area::getForeignKeyField();

        if ($areas_id > 0 && !(new Area())->getFromDB($areas_id)) {
            return false;
        }

        $link = new self();
        if ($link->getFromDBByCrit(['computers_id' => $computers_id])) {
            if ($areas_id === 0) {
                return $link->delete(['id' => $link->getID()], true);
            }
            if ((int) $link->fields[$fk] === $areas_id) {
                return true; // unchanged: CommonDBTM::update() would return false
            }

            return $link->update(['id' => $link->getID(), $fk => $areas_id]);
        }

        if ($areas_id === 0) {
            return true;
        }

        return $link->add(['computers_id' => $computers_id, $fk => $areas_id]) !== false;
    }

    /**
     * ITEM_PURGE hook: remove the link when a computer is purged.
     */
    public static function cleanForComputer(Computer $computer): void
    {
        (new self())->deleteByCriteria(['computers_id' => $computer->getID()], true);
    }

    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        if ($ma->getAction() === self::MA_ASSIGN) {
            Area::dropdown([
                'name'                => Area::getForeignKeyField(),
                'display_emptychoice' => true,
                'emptylabel'          => __('None (remove area)', 'renewalplan'),
            ]);
            echo '<br><br>' . Html::submit(_x('button', 'Post'), ['name' => 'massiveaction']);

            return true;
        }

        return parent::showMassiveActionsSubForm($ma);
    }

    public static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids)
    {
        if ($ma->getAction() !== self::MA_ASSIGN || !($item instanceof Computer)) {
            parent::processMassiveActionsForOneItemtype($ma, $item, $ids);

            return;
        }

        $input    = $ma->getInput();
        $areas_id = (int) ($input[Area::getForeignKeyField()] ?? 0);

        foreach ($ids as $id) {
            $id = (int) $id;
            if (!$item->can($id, UPDATE)) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                $ma->addMessage($item->getErrorMessage(ERROR_RIGHT));
                continue;
            }

            $ok = self::setAreaForComputer($id, $areas_id);
            $ma->itemDone($item->getType(), $id, $ok ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
        }
    }

    /**
     * "Area of use" column/filter in the computer list.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getComputerSearchOptions(): array
    {
        return [
            [
                'id'            => (string) self::SEARCH_OPTION,
                'table'         => Area::getTable(),
                'field'         => 'name',
                'name'          => Area::getTypeName(1),
                'datatype'      => 'dropdown',
                'massiveaction' => false,
                'joinparams'    => [
                    'beforejoin' => [
                        'table'      => self::getTable(),
                        'joinparams' => ['jointype' => 'child'],
                    ],
                ],
            ],
        ];
    }

    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = self::getTable();
        if ($DB->tableExists($table)) {
            return;
        }

        $sign = \DBConnection::getDefaultPrimaryKeySignOption();
        $fk   = Area::getForeignKeyField();
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `computers_id` int {$sign} NOT NULL DEFAULT '0',
                `$fk` int {$sign} NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `computers_id` (`computers_id`),
                KEY `$fk` (`$fk`)
            ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
            . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
        );
    }
}
