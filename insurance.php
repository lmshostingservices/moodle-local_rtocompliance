<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * RTO Compliance plugin — insurance.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_insurance');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_title(get_string('insurance', 'local_rtocompliance'));
$PAGE->set_heading(get_string('insurance', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};

$policies = [];
if ($DB->get_manager()->table_exists('local_rtocompliance_insurance')) {
    $policies = $DB->get_records('local_rtocompliance_insurance', null, 'expirydate ASC');
}

$requiredtypes = [
    'public_liability' => [
        'name' => get_string('insurance_publicliability', 'local_rtocompliance'),
        'icon' => 'i/warning',
        'found' => false,
    ],
    'professional_indemnity' => [
        'name' => get_string('insurance_profindemnity', 'local_rtocompliance'),
        'icon' => 'i/checkpermissions',
        'found' => false,
    ],
    // FIX-INSURANCE-TYPE-MISMATCH (v5.9.276): the form (insurance_form.php)
    // stores the value 'workers_comp' in the DB but this lookup key was
    // 'workers_compensation' — causing Workers Compensation to always show
    // as "Missing" on the insurance dashboard regardless of what was saved.
    'workers_comp' => ['name' => get_string('insurance_workerscomp', 'local_rtocompliance'), 'icon' => 'i/user', 'found' => false],
];

foreach ($policies as $policy) {
    if (isset($requiredtypes[$policy->insurancetype])) {
        $requiredtypes[$policy->insurancetype]['found'] = true;
    }
}

$insurancecards = [];
foreach ($requiredtypes as $key => $type) {
    $insurancecards[] = [
        'label' => $type['name'],
        'value' => get_string($type['found'] ? 'insurance_active' : 'insurance_missing', 'local_rtocompliance'),
        'color' => $type['found'] ? 'green' : 'rose',
        'icon' => 'shield',
    ];
}
$templatedata = [
    'pageheading' => $str('gins_heading'),
    'addbutton' => [
        'url' => (new moodle_url('/local/rtocompliance/insurance_edit.php'))->out(false),
        'label' => $str('gins_add'),
        'tooltip' => $str('gins_add_t'),
    ],
    'intro' => ['introtitle' => $str('gins_intro_title'), 'introtext' => $str('gins_intro_text')],
    'sections' => [],
];
$section = ['sectionhtml' => local_rtocompliance_render_stat_cards($insurancecards, 'stats-cards mb-4')];

if ($policies) {
    $rows = [];
    foreach ($policies as $policy) {
        $daysuntil = ceil(($policy->expirydate - time()) / 86400);
        $statusclass = 'badge-success';
        $status = $str('gins_current');

        if ($daysuntil < 0) {
            $statusclass = 'badge-danger';
            $status = $str('gins_expired');
        } else if ($daysuntil < 30) {
            $statusclass = 'badge-warning';
            $status = $str('gins_expiring');
        } else if ($daysuntil < 60) {
            $statusclass = 'badge-info';
            $status = $str('gins_days', $daysuntil);
        }

        $rows[] = ['cells' => [
            ['strong' => true, 'text' => ucwords(str_replace('_', ' ', $policy->insurancetype))],
            ['html' => format_string($policy->provider)],
            ['html' => html_writer::tag('code', s($policy->policynumber))],
            ['text' => $str('gins_amount', number_format($policy->coverageamount, 0))],
            ['text' => userdate($policy->expirydate, '%d %b %Y')],
            ['badge' => true, 'badgeclass' => $statusclass, 'text' => $status],
            ['links' => [[
                'url' => (new moodle_url('/local/rtocompliance/insurance_edit.php', ['id' => $policy->id]))->out(false),
                'label' => get_string('edit'),
                'class' => 'btn btn-sm btn-secondary',
                'linktitle' => $str('gins_edit_t'),
            ]]],
        ]];
    }
    $headers = [];
    foreach (['type', 'provider', 'number', 'coverage', 'expiry', 'status', 'actions'] as $col) {
        $headers[] = ['label' => $str('gins_th_' . $col), 'title' => $str('gins_th_' . $col . '_t')];
    }
    $section['table'] = ['tableclass' => 'data-table', 'headers' => $headers, 'rows' => $rows];
} else {
    $section['empty'] = [
        'iconhtml' => $OUTPUT->pix_icon('i/checkpermissions', '', 'moodle', ['class' => 'empty-state-icon']),
        'emptytitle' => $str('gins_empty'),
        'emptytext' => $str('gins_empty_text'),
        'emptybutton' => [
            'url' => (new moodle_url('/local/rtocompliance/insurance_edit.php'))->out(false),
            'label' => $str('gins_add'),
            'tooltip' => $str('gins_add_t'),
        ],
    ];
}
$templatedata['sections'][] = $section;

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('insurance', 'local_rtocompliance'), null, null, 'insurance');
echo $OUTPUT->render_from_template('local_rtocompliance/trainers_register_page', $templatedata);
echo $OUTPUT->footer();
