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
use Computer;
use Glpi\Application\View\TemplateRenderer;
use Html;
use MassiveAction;

/**
 * Renewal category assigned to a computer (one row per computer).
 * Adds the "Renewal" tab on computers and the "Assign renewal category"
 * massive action on the computer list.
 */
final class ComputerRenewal extends CommonDBTM
{
    public const MA_ASSIGN = 'assign_category';

    public static $rightname = 'computer';

    public static function getTypeName($nb = 0): string
    {
        return __('Renewal', 'renewalplan');
    }

    public static function getIcon(): string
    {
        return Renewal::getIcon();
    }

    public static function getCategoryIdForComputer(int $computers_id): int
    {
        $link = new self();
        if ($link->getFromDBByCrit(['computers_id' => $computers_id])) {
            return (int) $link->fields[Category::getForeignKeyField()];
        }

        return 0;
    }

    /**
     * Assign (or clear, with $categories_id = 0) the renewal category of a computer.
     */
    public static function setCategoryForComputer(int $computers_id, int $categories_id): bool
    {
        $fk = Category::getForeignKeyField();

        if ($categories_id > 0 && !(new Category())->getFromDB($categories_id)) {
            return false;
        }

        $link = new self();
        if ($link->getFromDBByCrit(['computers_id' => $computers_id])) {
            if ($categories_id === 0) {
                return $link->delete(['id' => $link->getID()], true);
            }

            if ((int) $link->fields[$fk] === $categories_id) {
                return true; // unchanged: CommonDBTM::update() would return false
            }

            return $link->update(['id' => $link->getID(), $fk => $categories_id]);
        }

        if ($categories_id === 0) {
            return true;
        }

        return $link->add(['computers_id' => $computers_id, $fk => $categories_id]) !== false;
    }

    /**
     * ITEM_PURGE hook: remove the link when a computer is purged.
     */
    public static function cleanForComputer(Computer $computer): void
    {
        (new self())->deleteByCriteria(['computers_id' => $computer->getID()], true);
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$withtemplate && $item instanceof Computer && $item->getID() > 0 && Renewal::canView()) {
            return self::createTabEntry(self::getTypeName(), 0, null, self::getIcon());
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Computer) {
            self::showForComputer($item);
        }

        return true;
    }

    public static function showForComputer(Computer $computer): void
    {
        $computers_id  = $computer->getID();
        $categories_id = self::getCategoryIdForComputer($computers_id);
        $info          = Renewal::computeForComputer($computers_id);
        if ($info !== null) {
            $info['buy_date_display'] = $info['buy_date'] !== null ? Html::convDate($info['buy_date']) : '';
            $info['expiry_display']   = $info['expiry'] !== null ? Html::convDate($info['expiry']) : '';
        }

        TemplateRenderer::getInstance()->display('@renewalplan/computer_tab.html.twig', [
            'action'        => self::getFormURL(),
            'computers_id'  => $computers_id,
            'categories_id' => $categories_id,
            'category_type' => Category::class,
            'category_fk'   => Category::getForeignKeyField(),
            'can_edit'      => $computer->canUpdateItem(),
            'info'          => $info,
            'status_labels' => Renewal::getStatusLabels(),
            'status_colors' => Renewal::getStatusColors(),
            'panel_url'     => Renewal::getSearchURL(),
        ]);
    }

    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        if ($ma->getAction() === self::MA_ASSIGN) {
            Category::dropdown([
                'name'                => Category::getForeignKeyField(),
                'display_emptychoice' => true,
                'emptylabel'          => __('None (remove category)', 'renewalplan'),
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

        $input         = $ma->getInput();
        $categories_id = (int) ($input[Category::getForeignKeyField()] ?? 0);

        foreach ($ids as $id) {
            $id = (int) $id;
            if (!$item->can($id, UPDATE)) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                $ma->addMessage($item->getErrorMessage(ERROR_RIGHT));
                continue;
            }

            $ok = self::setCategoryForComputer($id, $categories_id);
            $ma->itemDone($item->getType(), $id, $ok ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
        }
    }

    /**
     * Search option added to the Computer list so the category can be
     * displayed, filtered and used to find computers without category.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getComputerSearchOptions(): array
    {
        return [
            [
                'id'            => '98101',
                'table'         => Category::getTable(),
                'field'         => 'name',
                'name'          => Category::getTypeName(1),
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
}
