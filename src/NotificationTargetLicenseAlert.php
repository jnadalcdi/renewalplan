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

use Dropdown;
use Html;
use NotificationTarget;

/**
 * Recipients and tags of the "licenses about to expire" notification
 * (LicenseAlert): one e-mail per entity with the list of licenses.
 */
final class NotificationTargetLicenseAlert extends NotificationTarget
{
    public function getEvents(): array
    {
        return [LicenseAlert::EVENT => __('Licenses about to expire', 'renewalplan')];
    }

    public function addDataForTemplate($event, $options = []): void
    {
        /** @var array<string, mixed> $CFG_GLPI */
        global $CFG_GLPI;

        $events   = $this->getAllEvents();
        $statuses = LicenseRenewal::getStatusLabels();
        $base     = rtrim((string) $CFG_GLPI['url_base'], '/');
        $days     = LicenseRenewal::getWarningDays();

        $this->data['##license.action##']  = $events[$event] ?? '';
        $this->data['##license.entity##']  = Dropdown::getDropdownName('glpi_entities', (int) ($options['entities_id'] ?? 0));
        $this->data['##license.intro##']   = sprintf(
            _n(
                'These licenses have expired or expire within %d day:',
                'These licenses have expired or expire within %d days:',
                $days,
                'renewalplan',
            ),
            $days,
        );
        $this->data['##license.planurl##'] = $base . '/plugins/renewalplan/front/licenserenewal.php';

        $this->data['licenses'] = [];
        foreach ($options['licenses'] ?? [] as $license) {
            $this->data['licenses'][] = [
                '##license.software##'  => $license['software'],
                '##license.name##'      => $license['name'] !== '' ? $license['name'] : '(' . $license['id'] . ')',
                '##license.serial##'    => $license['serial'],
                '##license.type##'      => $license['type'],
                '##license.status##'    => $statuses[$license['status']] ?? '',
                '##license.expire##'    => $license['expire'] !== null ? Html::convDate($license['expire']) : '',
                '##license.remaining##' => LicenseRenewal::getRemainingText($license['days']),
                '##license.url##'       => $base . '/front/softwarelicense.form.php?id=' . $license['id'],
            ];
        }

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            if (!isset($this->data[$tag])) {
                $this->data[$tag] = $values['label'];
            }
        }
    }

    public function getTags(): void
    {
        $tags = [
            'license.action'    => _n('Event', 'Events', 1),
            'license.entity'    => _n('Entity', 'Entities', 1),
            'license.intro'     => __('Introduction', 'renewalplan'),
            'license.planurl'   => __('License renewal plan', 'renewalplan'),
            'license.software'  => _n('Software', 'Software', 1),
            'license.name'      => _n('License', 'Licenses', 1),
            'license.serial'    => __('Serial number'),
            'license.type'      => _n('License type', 'License types', 1),
            'license.status'    => __('Renewal status', 'renewalplan'),
            'license.expire'    => __('Expiration'),
            'license.remaining' => __('Remaining', 'renewalplan'),
            'license.url'       => __('URL'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        $this->addTagToList([
            'tag'     => 'licenses',
            'label'   => _n('License', 'Licenses', 2),
            'value'   => false,
            'foreach' => true,
        ]);

        asort($this->tag_descriptions);
    }
}
