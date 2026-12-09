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

use GlpiPlugin\Renewalplan\Category;
use GlpiPlugin\Renewalplan\ComputerRenewal;

// Save the renewal category from the "Renewal" tab of a computer.
Session::checkRight(Computer::$rightname, UPDATE);

if (isset($_POST['update'])) {
    $computers_id  = (int) ($_POST['computers_id'] ?? 0);
    $categories_id = (int) ($_POST[Category::getForeignKeyField()] ?? 0);

    $computer = new Computer();
    $computer->check($computers_id, UPDATE);

    if (ComputerRenewal::setCategoryForComputer($computers_id, $categories_id)) {
        Session::addMessageAfterRedirect(__s('Renewal category saved.', 'renewalplan'));
    } else {
        Session::addMessageAfterRedirect(__s('The renewal category could not be saved.', 'renewalplan'), false, ERROR);
    }
}

Html::back();
