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

use CommonGLPI;
use Computer;
use ComputerType;
use Glpi\Application\View\TemplateRenderer;
use Html;
use Session;

/**
 * "Renewal" tab on computers: area of use (editable), computer type,
 * purchase date, renewal period, renewal date and status.
 */
final class ComputerRenewal extends CommonGLPI
{
    public static $rightname = 'computer';

    public static function getTypeName($nb = 0): string
    {
        return __('Renewal', 'renewalplan');
    }

    public static function getIcon(): string
    {
        return Renewal::getIcon();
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
        $info = Renewal::computeForComputer($computer->getID());
        if ($info !== null) {
            $info['buy_date_display'] = $info['buy_date'] !== null ? Html::convDate($info['buy_date']) : '';
            $info['expiry_display']   = $info['expiry'] !== null ? Html::convDate($info['expiry']) : '';
        }

        TemplateRenderer::getInstance()->display('@renewalplan/computer_tab.html.twig', [
            'action'        => \Toolbox::getItemTypeFormURL(ComputerArea::class),
            'computers_id'  => $computer->getID(),
            'areas_id'      => ComputerArea::getAreaIdForComputer($computer->getID()),
            'area_type'     => Area::class,
            'area_fk'       => Area::getForeignKeyField(),
            'area_label'    => Area::getTypeName(1),
            'can_edit'      => $computer->canUpdateItem(),
            'info'          => $info,
            'type_label'    => ComputerType::getTypeName(1),
            'status_labels' => Renewal::getStatusLabels(),
            'status_colors' => Renewal::getStatusColors(),
            'panel_url'     => Renewal::getSearchURL(),
            'can_config'    => Session::haveRight('config', UPDATE),
            'config_url'    => Config::getConfigPageURL(),
        ]);
    }
}
