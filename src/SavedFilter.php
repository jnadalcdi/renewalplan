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

/**
 * Filters of the renewal plan saved by a user under a name, shown as
 * buttons above the filters. One of them can open by default.
 */
final class SavedFilter extends CommonDBTM
{
    public const NAME_MAX_LENGTH = 100;

    /** Filter keys stored (not the page, rows per page or edit mode). */
    public const KEYS = ['q', 'area', 'type', 'locations_id', 'status', 'year', 'review', 'sort'];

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
     * Saved filters of the current user, sorted by name.
     *
     * @return array<int, array{id: int, name: string, filters: array<string, mixed>, is_default: bool}>
     */
    public static function getForCurrentUser(): array
    {
        $list = [];
        foreach ((new self())->find(['users_id' => Session::getLoginUserID()], ['name']) as $row) {
            $filters = json_decode((string) $row['filters'], true);
            $list[]  = [
                'id'         => (int) $row['id'],
                'name'       => (string) $row['name'],
                'filters'    => is_array($filters) ? $filters : [],
                'is_default' => (bool) $row['is_default'],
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
        foreach (self::getForCurrentUser() as $saved) {
            if ($saved['is_default']) {
                return $saved['filters'];
            }
        }

        return null;
    }

    /**
     * Save filters under a name for the current user (replaces a filter of the same name).
     *
     * @param array<string, mixed> $filters sanitized filters
     *
     * @return string|null error message, null on success
     */
    public static function saveForCurrentUser(string $name, array $filters): ?string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return sprintf(__('The name is required and cannot exceed %d characters.', 'renewalplan'), self::NAME_MAX_LENGTH);
        }

        $input = [
            'users_id' => Session::getLoginUserID(),
            'name'     => $name,
            'filters'  => json_encode(self::extract($filters)),
        ];

        $saved = new self();
        if ($saved->getFromDBByCrit(['users_id' => $input['users_id'], 'name' => $name])) {
            return $saved->update(['id' => $saved->getID()] + $input) ? null : __('The change could not be saved.', 'renewalplan');
        }

        return $saved->add($input) !== false ? null : __('The change could not be saved.', 'renewalplan');
    }

    /**
     * A saved filter of the current user, or null.
     */
    private static function getOwn(int $id): ?self
    {
        $saved = new self();
        if ($id > 0 && $saved->getFromDBByCrit(['id' => $id, 'users_id' => Session::getLoginUserID()])) {
            return $saved;
        }

        return null;
    }

    /**
     * Replace the filters of a saved filter by the current ones (same name).
     *
     * @param array<string, mixed> $filters sanitized filters
     */
    public static function updateFiltersForCurrentUser(int $id, array $filters): bool
    {
        $saved = self::getOwn($id);

        return $saved !== null && $saved->update([
            'id'      => $id,
            'filters' => json_encode(self::extract($filters)),
        ]);
    }

    /**
     * @return string|null error message, null on success
     */
    public static function renameForCurrentUser(int $id, string $name): ?string
    {
        $name  = trim($name);
        $saved = self::getOwn($id);
        if ($saved === null) {
            return __('The change could not be saved.', 'renewalplan');
        }
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return sprintf(__('The name is required and cannot exceed %d characters.', 'renewalplan'), self::NAME_MAX_LENGTH);
        }
        $other = new self();
        if ($other->getFromDBByCrit(['users_id' => Session::getLoginUserID(), 'name' => $name]) && $other->getID() !== $id) {
            return __('You already have a saved filter with this name.', 'renewalplan');
        }

        return $saved->update(['id' => $id, 'name' => $name]) ? null : __('The change could not be saved.', 'renewalplan');
    }

    public static function deleteForCurrentUser(int $id): bool
    {
        $saved = self::getOwn($id);

        return $saved !== null && $saved->delete(['id' => $id], true);
    }

    /**
     * Open this filter by default (or stop doing so); only one default per user.
     */
    public static function toggleDefaultForCurrentUser(int $id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $saved = self::getOwn($id);
        if ($saved === null) {
            return false;
        }
        $make_default = !$saved->fields['is_default'];

        $DB->update(self::getTable(), ['is_default' => 0], ['users_id' => Session::getLoginUserID()]);
        if ($make_default) {
            $DB->update(self::getTable(), ['is_default' => 1], ['id' => $id]);
        }

        return true;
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
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `name` varchar(255) NOT NULL DEFAULT '',
                `filters` text,
                `is_default` tinyint NOT NULL DEFAULT '0',
                `date_mod` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `user_name` (`users_id`, `name`),
                KEY `date_mod` (`date_mod`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
            . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
        );
    }
}
