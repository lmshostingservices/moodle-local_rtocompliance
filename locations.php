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
 * RTO Compliance plugin — locations.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\audit_logger;

admin_externalpage_setup('local_rtocompliance_locations');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();

$action = optional_param('action', '', PARAM_ALPHA);
$id     = optional_param('id', 0, PARAM_INT);


if ($action === 'delete' && $id && confirm_sesskey()) {
    $loc = $DB->get_record('local_rtocompliance_locations', ['id' => $id], '*', MUST_EXIST);
    $DB->delete_records('local_rtocompliance_locations', ['id' => $id]);
    // Version 5.9.368 AUDIT-FIX: a deletion was being logged as a CREATE with empty data.
    // Use log_delete and capture the deleted record so the audit trail is correct.
    audit_logger::log_delete('location', $id, get_string('gloc_deletedlog', 'local_rtocompliance', $loc->locationname), (array) $loc);
    redirect(
        new moodle_url('/local/rtocompliance/locations.php'),
        get_string('location_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};

$locations = $DB->get_records('local_rtocompliance_locations', [], 'locationname ASC');

$headers = [
    ['label' => $str('location_id'), 'title' => $str('gloc_th_id_t')],
    ['label' => $str('location_name'), 'title' => $str('gloc_th_name_t')],
    ['label' => $str('suburb'), 'title' => $str('gloc_th_suburb_t')],
    ['label' => $str('postcode'), 'title' => $str('gloc_th_postcode_t')],
    ['label' => $str('state'), 'title' => $str('gloc_th_state_t')],
    ['label' => get_string('status'), 'title' => $str('gloc_th_status_t')],
    ['label' => $str('rule9b_col'), 'title' => $str('gloc_th_rule9b_t')],
    ['label' => get_string('actions'), 'title' => $str('gloc_th_actions_t')],
];

// AVETMISS state identifier codes (official code table, shown as abbreviations).
$statecodes = [
    '01' => 'NSW', '02' => 'VIC', '03' => 'QLD', '04' => 'SA',
    '05' => 'WA', '06' => 'TAS', '07' => 'NT', '08' => 'ACT',
    '99' => 'Other/OS',
];

$rows = [];
$fs = get_file_storage();
$syscontext = context_system::instance();
foreach ($locations as $loc) {
    $statename = $statecodes[$loc->statecode] ?? $loc->statecode;

    // 9B certificate download links (if uploaded).
    $certlinks = [];
    $certfiles = $fs->get_area_files($syscontext->id, 'local_rtocompliance', 'certificate9b', $loc->id, 'id', false);
    foreach ($certfiles as $certfile) {
        $certlinks[] = [
            'url' => moodle_url::make_pluginfile_url(
                $syscontext->id,
                'local_rtocompliance',
                'certificate9b',
                $loc->id,
                '/',
                $certfile->get_filename(),
                true
            )->out(false),
            'filename' => $certfile->get_filename(),
        ];
    }

    $rule9b = isset($loc->rule9b_approved) ? (int)$loc->rule9b_approved : 0;
    $rows[] = [
        'locationid' => $loc->locationid,
        'locationname' => $loc->locationname,
        'suburb' => $loc->suburb ?: '-',
        'postcode' => $loc->postcode ?: '-',
        'state' => $statename ?: '-',
        'active' => $loc->status === 'active',
        'rule9b' => (bool)$rule9b,
        'hascerts' => !empty($certlinks),
        'certs' => $certlinks,
        'editurl' => (new moodle_url('/local/rtocompliance/location_edit.php', ['id' => $loc->id]))->out(false),
        'deleteurl' => (new moodle_url(
            '/local/rtocompliance/locations.php',
            ['action' => 'delete', 'id' => $loc->id, 'sesskey' => sesskey()]
        ))->out(false),
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('delivery_locations', 'local_rtocompliance'),
    null,
    null,
    'locations'
);
echo $OUTPUT->render_from_template('local_rtocompliance/locations', [
    'addurl' => (new moodle_url('/local/rtocompliance/location_edit.php'))->out(false),
    'haslocations' => !empty($rows),
    'headers' => $headers,
    'locations' => $rows,
    // Version 5.9.368: keep the real #fragment on the TAS Section 7 link.
    'tas7url' => (new moodle_url('/local/rtocompliance/tas_edit.php'))->out(false) . '#tas-section-7',
    'tasurl' => (new moodle_url('/local/rtocompliance/tas.php'))->out(false),
    'guideurl' => (new moodle_url('/local/rtocompliance/practice_guides.php', ['guide' => 'facilities']))->out(false),
]);
echo $OUTPUT->footer();
