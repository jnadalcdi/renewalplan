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
use CronTask;
use Notification;
use Notification_NotificationTemplate;
use NotificationEvent;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;
use SoftwareLicense;

/**
 * E-mail alerts of the license renewal plan: an automatic action checks
 * every day the licenses that expire within the warning days (or have
 * expired) and raises the "expiring" notification, one per entity, with
 * the list of licenses. Each license is alerted once when it starts to
 * expire soon and once when it expires; a new expiry date (renewal) is
 * alerted again. This table keeps the alerts already sent.
 */
final class LicenseAlert extends CommonDBTM
{
    public const EVENT = 'expiring';

    public const CRON_NAME = 'LicenseExpiry';

    public static $rightname = 'license';

    public static function getTypeName($nb = 0): string
    {
        return __('License renewal plan', 'renewalplan');
    }

    /**
     * Description of the automatic action (Setup > Automatic actions).
     *
     * @return array{description: string}
     */
    public static function cronInfo(string $name): array
    {
        return ['description' => __('Renewal plan: e-mail alert of the licenses about to expire', 'renewalplan')];
    }

    /**
     * Automatic action: alert the licenses that expire soon or have expired
     * and were not alerted yet for their current expiry date.
     *
     * @return int 1 if something was sent, 0 if there was nothing to do
     */
    public static function cronLicenseExpiry(CronTask $task): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $sent = [];
        foreach (
            $DB->request(['FROM' => self::getTable()]) as $row
        ) {
            $sent[$row['softwarelicenses_id'] . '|' . $row['status'] . '|' . $row['expire']] = true;
        }

        // New alerts, per entity
        $by_entity = [];
        foreach (LicenseRenewal::fetchLicenses(false) as $license) {
            if (!in_array($license['status'], [LicenseRenewal::STATUS_SOON, LicenseRenewal::STATUS_EXPIRED], true)) {
                continue;
            }
            if (isset($sent[$license['id'] . '|' . $license['status'] . '|' . $license['expire']])) {
                continue;
            }
            $by_entity[$license['entities_id']][] = $license;
        }

        $count = 0;
        foreach ($by_entity as $entities_id => $licenses) {
            if (!NotificationEvent::raiseEvent(self::EVENT, new self(), ['entities_id' => $entities_id, 'licenses' => $licenses])) {
                $task->log(__('The alert could not be sent: check that notifications are enabled.', 'renewalplan'));

                continue;
            }
            foreach ($licenses as $license) {
                $DB->insert(self::getTable(), [
                    'softwarelicenses_id' => $license['id'],
                    'status'              => $license['status'],
                    'expire'              => $license['expire'],
                    'date_creation'       => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
                ]);
            }
            $count += count($licenses);
            $task->addVolume(count($licenses));
        }

        return $count > 0 ? 1 : 0;
    }

    /**
     * Forget the alerts of a purged license.
     */
    public static function cleanForLicense(SoftwareLicense $license): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(self::getTable(), ['softwarelicenses_id' => $license->getID()]);
    }

    /**
     * State of the alerts for the dashboard: e-mail notifications of GLPI,
     * the notification and the automatic action, with their links.
     *
     * @return array{use_notifications: bool, notification_active: bool, notification_url: string, cron_active: bool, cron_url: string}
     */
    public static function getSetupState(): array
    {
        /** @var array<string, mixed> $CFG_GLPI */
        global $CFG_GLPI;

        $notification = new Notification();
        $found        = $notification->getFromDBByCrit(['itemtype' => self::class, 'event' => self::EVENT]);
        $cron         = new CronTask();
        $cron_found   = $cron->getFromDBbyName(self::class, self::CRON_NAME);

        return [
            'use_notifications'   => !empty($CFG_GLPI['use_notifications']) && !empty($CFG_GLPI['notifications_mailing']),
            'notification_active' => $found && (bool) $notification->fields['is_active'],
            'notification_url'    => $found ? Notification::getFormURLWithID($notification->getID()) : Notification::getSearchURL(),
            'cron_active'         => $cron_found && (int) $cron->fields['state'] !== CronTask::STATE_DISABLE,
            'cron_url'            => $cron_found ? CronTask::getFormURLWithID($cron->getID()) : CronTask::getSearchURL(),
        ];
    }

    /**
     * Table of sent alerts, automatic action and notification (template in
     * Spanish and English, sent to the administrators; recipients can be
     * changed in Setup > Notifications).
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
                    `softwarelicenses_id` int {$sign} NOT NULL DEFAULT '0',
                    `status` varchar(20) NOT NULL DEFAULT '',
                    `expire` date DEFAULT NULL,
                    `date_creation` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `softwarelicenses_id` (`softwarelicenses_id`),
                    KEY `date_creation` (`date_creation`)
                ) ENGINE=InnoDB DEFAULT CHARSET=" . \DBConnection::getDefaultCharset()
                . ' COLLATE=' . \DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC',
            );
        }

        CronTask::register(self::class, self::CRON_NAME, DAY_TIMESTAMP, [
            'state'   => CronTask::STATE_WAITING,
            'mode'    => CronTask::MODE_INTERNAL, // also runs without the server cron (on GLPI use)
            'comment' => '',
        ]);

        self::installNotification();
    }

    private static function installNotification(): void
    {
        if ((new \DbUtils())->countElementsInTable(Notification::getTable(), ['itemtype' => self::class, 'event' => self::EVENT]) > 0) {
            return;
        }

        $name        = 'Renewal plan - licenses about to expire';
        $template_id = (new NotificationTemplate())->add([
            'name'     => $name,
            'itemtype' => self::class,
            'comment'  => '',
        ]);
        if (!$template_id) {
            return;
        }

        $text = "##lang.license.entity##: ##license.entity##\n"
            . "##license.intro##\n\n"
            . "##FOREACHlicenses##\n"
            . "- ##license.software## ##license.name## (##license.status##): ##license.expire## – ##license.remaining##\n"
            . "  ##license.url##\n"
            . "##ENDFOREACHlicenses##\n\n"
            . "##license.planurl##\n";
        $html = '<p>##lang.license.entity##: <b>##license.entity##</b></p>'
            . '<p>##license.intro##</p>'
            . '<table border="1" cellpadding="4" style="border-collapse:collapse">'
            . '<tr><th>##lang.license.software##</th><th>##lang.license.name##</th><th>##lang.license.serial##</th>'
            . '<th>##lang.license.status##</th><th>##lang.license.expire##</th><th>##lang.license.remaining##</th></tr>'
            . '##FOREACHlicenses##'
            . '<tr><td>##license.software##</td><td><a href="##license.url##">##license.name##</a></td><td>##license.serial##</td>'
            . '<td>##license.status##</td><td>##license.expire##</td><td>##license.remaining##</td></tr>'
            . '##ENDFOREACHlicenses##'
            . '</table>'
            . '<p><a href="##license.planurl##">##lang.license.planurl##</a></p>';

        (new NotificationTemplateTranslation())->add([
            'notificationtemplates_id' => $template_id,
            'language'                 => '',
            'subject'                  => '##license.action## – ##license.entity##',
            'content_text'             => $text,
            'content_html'             => $html,
        ]);

        $notification_id = (new Notification())->add([
            'name'         => $name,
            'entities_id'  => 0,
            'is_recursive' => 1,
            'is_active'    => 1,
            'itemtype'     => self::class,
            'event'        => self::EVENT,
        ]);
        if (!$notification_id) {
            return;
        }
        (new Notification_NotificationTemplate())->add([
            'notifications_id'         => $notification_id,
            'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
            'notificationtemplates_id' => $template_id,
        ]);
        foreach ([Notification::GLOBAL_ADMINISTRATOR, Notification::ENTITY_ADMINISTRATOR] as $recipient) {
            (new NotificationTarget())->add([
                'notifications_id' => $notification_id,
                'type'             => Notification::USER_TYPE,
                'items_id'         => $recipient,
            ]);
        }
    }

    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $notification = new Notification();
        foreach ($notification->find(['itemtype' => self::class]) as $row) {
            $notification->delete(['id' => $row['id']], true);
        }
        $template = new NotificationTemplate();
        foreach ($template->find(['itemtype' => self::class]) as $row) {
            $template->delete(['id' => $row['id']], true);
        }
        $DB->delete(CronTask::getTable(), ['itemtype' => self::class]);
        $DB->dropTable(self::getTable(), true);
    }
}
