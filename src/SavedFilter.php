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
use Session;
use User;

/**
 * Filters of the renewal plan saved under a name, shown as buttons above
 * the filters. Global: every user of the plan sees and applies them.
 * Anyone can create one; only its creator or an administrator (config
 * UPDATE right) can update, rename or delete it. Which one opens by
 * default is a personal choice (UserPreference).
 */
final class SavedFilter extends CommonDBTM
{
    public const NAME_MAX_LENGTH = 100;

    /** Filter keys stored (not the page, rows per page or edit mode). */
    public const KEYS = ['q', 'area', 'type', 'locations_id', 'os', 'os_not', 'status', 'year', 'age', 'review', 'sort'];

    public static function getTypeName($nb = 0): string
    {
        return _n('Saved filter', 'Saved filters', $nb, 'renewalplan');
    }

    /**
     * The stored part of sanitized filters (Renewal::getFilters()).
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    public static function extract(array $filters): array
    {
        return array_intersect_key($filters, array_flip(self::KEYS));
    }

    /**
     * Whether the current user may update, rename or delete a saved filter.
     */
    private static function canManage(int $users_id): bool
    {
        return $users_id === (int) Session::getLoginUserID() || Session::haveRight('config', UPDATE);
    }

    /**
     * Every saved filter, sorted by name, with the default one of the current user.
     *
     * @return array<int, array{id: int, name: string, filters: array<string, mixed>, is_default: bool, can_manage: bool, author: string}>
     */
    public static function getAll(): array
    {
        $default = UserPreference::getDefaultFilterId();
        $list    = [];
        foreach ((new self())->find([], ['name']) as $row) {
            $filters = json_decode((string) $row['filters'], true);
            $list[]  = [
                'id'         => (int) $row['id'],
                'name'       => (string) $row['name'],
                'filters'    => is_array($filters) ? $filters : [],
                'is_default' => (int) $row['id'] === $default,
                'can_manage' => self::canManage((int) $row['users_id']),
                'author'     => (int) $row['users_id'] > 0 ? User::getFriendlyNameById((int) $row['users_id']) : '',
            ];
        }

        return $list;
    }

    /**
     * Query string params of the default saved filter of the current user, if any.
     *
     * @return array<string, mixed>|null
     */
    public static function getDefaultParams(): ?array
    {
        $saved = new self();
        $id    = UserPreference::getDefaultFilterId();
        if ($id > 0 && $saved->getFromDB($id)) {
            $filters = json_decode((string) $saved->fields['filters'], true);

            return is_array($filters) ? $filters : null;
        }

        return null;
    }

    private static function checkName(string $name): ?string
    {
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return sprintf(__('The name is required and cannot exceed %d characters.', 'renewalplan'), self::NAME_MAX_LENGTH);
        }

        return null;
    }

    /**
     * Save filters under a name. A filter of the same name is replaced if
     * the user may manage it.
     *
     * @param array<string, mixed> $filters sanitized filters
     *
     * @return string|null error message, null on success
     */
    public static function saveNew(string $name, array $filters): ?string
    {
        $name  = trim($name);
        $error = self::checkName($name);
        if ($error !== null) {
            return $error;
        }
        $json = json_encode(self::extract($filters));

        $saved = new self();
        if ($saved->getFromDBByCrit(['name' => $name])) {
            if (!self::canManage((int) $saved->fields['users_id'])) {
                return __('A saved filter with this name already exists.', 'renewalplan');
            }

            return $saved->update(['id' => $saved->getID(), 'filters' => $json]) ? null : __('The change could not be saved.', 'renewalplan');
        }

        return $saved->add([
            'users_id' => Session::getLoginUserID(),
            'name'     => $name,
            'filters'  => $json,
        ]) !== false ? null : __('The change could not be saved.', 'renewalplan');
    }

    /**
     * A saved filter the current user may manage, or null.
     */
    private static function getManageable(int $id): ?self
    {
        $saved = new self();
        if ($id > 0 && $saved->getFromDB($id) && self::canManage((int) $saved->fields['users_id'])) {
            return $saved;
        }

        return null;
    }

    /**
     * Replace the filters of a saved filter by the current ones (same name).
     *
     * @param array<string, mixed> $filters sanitized filters
     */
    public static function updateFilters(int $id, array $filters): bool
    {
        $saved = self::getManageable($id);

        return $saved !== null && $saved->update([
            'id'      => $id,
            'filters' => json_encode(self::extract($filters)),
        ]);
    }

    /**
     * @return string|null error message, null on success
     */
    public static function rename(int $id, string $name): ?string
    {
        $name  = trim($name);
        $saved = self::getManageable($id);
        if ($saved === null) {
            return __('You are not allowed to change this saved filter.', 'renewalplan');
        }
        $error = self::checkName($name);
        if ($error !== null) {
            return $error;
        }
        $other = new self();
        if ($other->getFromDBByCrit(['name' => $name]) && $other->getID() !== $id) {
            return __('A saved filter with this name already exists.', 'renewalplan');
        }

        return $saved->update(['id' => $id, 'name' => $name]) ? null : __('The change could not be saved.', 'renewalplan');
    }

    public static function deleteManageable(int $id): bool
    {
        $saved = self::getManageable($id);

        return $saved !== null && $saved->delete(['id' => $id], true);
    }

    /**
     * Open this filter by default for the current user (or stop doing so).
     */
    public static function toggleDefault(int $id): bool
    {
        if ($id <= 0 || !(new self())->getFromDB($id)) {
            return false;
        }

        return UserPreference::setDefaultFilterId(UserPreference::getDefaultFilterId() === $id ? 0 : $id);
    }

    /**
     * Create the table, or upgrade it from the per-user filters of 0.10–0.14:
     * the "default" flag moves to the preferences of each user.
     * Run after UserPreference::install().
     */
    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = self::getTable();
        if (!$DB->tableExists($table)) {
            $sign = \DBConnection::getDefaultPrimaryKeySignOption();
            $DB->doQuery(
                "CREATE TABLE `$table` (
                    `id` int {$sign} NOT NULL AUTO_INCREMENT,
                    `users_id` int {$sign} NOT NULL DEFAULT '0',
                    `name` varchar(255) NOT NULL DEFAULT '',
                    `filters` text,
                    `date_mod` timestamp NULL DEFAULT NULL,
                    `date_creation` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `users_id` (`users_id`),
                    KEY `name` (`name`),
                    KEY `date_mod` (`date_mod`),
                    KEY `date_creation` (`date_creation`)
                ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
                . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
            );

            return;
        }

        if ($DB->fieldExists($table, 'is_default', false)) {
            foreach ($DB->request(['FROM' => $table, 'WHERE' => ['is_default' => 1]]) as $row) {
                UserPreference::setDefaultFilterId((int) $row['id'], (int) $row['users_id']);
            }
            $DB->doQuery("ALTER TABLE `$table` DROP COLUMN `is_default`");
        }
        // Names were unique per user; now global (checked when saving)
        if ($DB->doQuery("SHOW INDEX FROM `$table` WHERE `Key_name` = 'user_name'")->num_rows > 0) {
            $DB->doQuery("ALTER TABLE `$table` DROP INDEX `user_name`, ADD KEY `users_id` (`users_id`), ADD KEY `name` (`name`)");
        }
    }
}
