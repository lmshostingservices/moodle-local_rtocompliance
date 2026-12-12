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
 * RTO Compliance plugin — feeprotection.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_feeprotection');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_title(get_string('feeprotection', 'local_rtocompliance'));
$PAGE->set_heading(get_string('feeprotection', 'local_rtocompliance'));


// Check if table exists first.
$tableexists = $DB->get_manager()->table_exists('local_rtocompliance_fees');

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('feeprotection', 'local_rtocompliance'), null, null, 'feeprotection');

$protectiontype = get_config('local_rtocompliance', 'feeprotectiontype');
$protectiondetails = get_config('local_rtocompliance', 'feeprotectiondetails');
$types = [
    'protected_account' => get_string('fp_type_protected_account', 'local_rtocompliance'),
    'bank_guarantee' => get_string('fp_type_bank_guarantee', 'local_rtocompliance'),
    'tas_arrangement' => get_string('fp_type_tas_arrangement', 'local_rtocompliance'),
    'threshold_compliant' => get_string('fp_type_threshold_compliant', 'local_rtocompliance'),
];

$fees = [];
if ($tableexists) {
    $fees = $DB->get_records_sql(
        "SELECT f.*, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
                c.fullname as coursename
         FROM {local_rtocompliance_fees} f
         JOIN {user} u ON u.id = f.userid
         LEFT JOIN {course} c ON c.id = f.courseid
         WHERE f.amount > 1200 OR f.thresholdalert = 1
         ORDER BY f.paymentdate DESC",
        [],
        0,
        50
    );
}

$rows = [];
foreach ($fees as $fee) {
    if ($fee->amount > 1500 && !$fee->isprotected) {
        $statusclass = 'badge-danger';
        $status = get_string('fp_status_exceeds', 'local_rtocompliance');
    } else if ($fee->amount > 1200) {
        $statusclass = 'badge-warning';
        $status = get_string('fp_status_approaching', 'local_rtocompliance');
    } else {
        $statusclass = 'badge-success';
        $status = get_string('fp_status_ok', 'local_rtocompliance');
    }
    $rows[] = [
        'student' => fullname($fee),
        'course' => format_string($fee->coursename ?? '-'),
        'amount' => '$' . number_format($fee->amount, 2),
        'date' => userdate($fee->paymentdate, get_string('strftimedate', 'langconfig')),
        'status' => $status,
        'statusclass' => $statusclass,
        'viewurl' => (new moodle_url('/local/rtocompliance/feeprotection_edit.php', ['id' => $fee->id]))->out(false),
    ];
}

echo $OUTPUT->render_from_template('local_rtocompliance/feeprotection', [
    'addurl' => (new moodle_url('/local/rtocompliance/feeprotection_edit.php'))->out(false),
    'arrangement' => !empty($protectiontype),
    'typelabel' => $types[$protectiontype] ?? (string)$protectiontype,
    'details' => format_string((string)$protectiondetails),
    'canconfigure' => has_capability('moodle/site:config', context_system::instance()),
    'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_asqa2025']))->out(false),
    'hasfees' => !empty($rows),
    'fees' => $rows,
    'emptyicon' => $OUTPUT->pix_icon('i/grade_correct', '', 'moodle', ['class' => 'empty-state-icon']),
]);

echo $OUTPUT->footer();
