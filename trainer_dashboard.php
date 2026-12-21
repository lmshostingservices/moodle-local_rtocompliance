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
 * RTO Compliance plugin — trainer_dashboard.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// RTO Compliance — Trainer Dashboard (v4.2.30, 30 Apr 2026)
//
// ROLE-SPLIT companion page: scoped read-only view for users holding
// local/rtocompliance:viewtrainer (editingteacher / teacher archetype) so
// trainers / assessors can see the data RELEVANT TO THEM without exposure to
// management-only screens like Governance & ADC, Fee Protection, Insurance
// Register, NAT submission, AI Survey Analysis credits, or other trainers'
// students.
//
// Sections:
// A. My current classes      — courses where the user is editingteacher
// B. My students             — enrolled in those courses, with USI status
// + competency-progress %
// C. My survey responses     — Quality Indicator (Learner / Employer)
// responses for products this trainer delivers
// D. My currency profile     — own VET trainer credentials (TAE, vocational
// currency, PD log) — links to the existing
// record_management.php scoped to $USER->id

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

require_login();
$systemcontext = context_system::instance();

// Gate: any of the three trainer-eligible caps (managers can view too)
if (
    !has_capability('local/rtocompliance:viewtrainer', $systemcontext)
    && !has_capability('local/rtocompliance:viewall', $systemcontext)
    && !has_capability('local/rtocompliance:manage', $systemcontext)
) {
    throw new \required_capability_exception(
        $systemcontext,
        'local/rtocompliance:viewtrainer',
        'nopermissions',
        ''
    );
}

// SORT: clickable Name column header for My Students table.
$sort    = optional_param('sort', 'name', PARAM_ALPHA);
$sortdir = optional_param('sortdir', 'asc', PARAM_ALPHA);
if (!in_array($sort, ['name'], true)) {
    $sort = 'name';
}
if (!in_array($sortdir, ['asc', 'desc'], true)) {
    $sortdir = 'asc';
}
$PAGE->set_url(new moodle_url('/local/rtocompliance/trainer_dashboard.php', ['sort' => $sort, 'sortdir' => $sortdir]));
$PAGE->set_context($systemcontext);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('trainerdashboard', 'local_rtocompliance'));
$PAGE->set_heading(get_string('trainerdashboard', 'local_rtocompliance'));

$PAGE->add_body_class('path-local-rtocompliance'); // Version 5.9.445: scoped CSS needs this on admin_externalpage pages.

// ─── A. My current classes ───────────────────────────────────────────────
$mycourses = [];
try {
    // Find courses where the current user is enrolled with the editingteacher
    // OR teacher role (i.e. a "trainer" in Moodle parlance).
    $rows = $DB->get_records_sql(
        "SELECT DISTINCT c.id, c.fullname, c.shortname, c.visible
         FROM {course} c
         JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = " . CONTEXT_COURSE . "
         JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = :uid
         JOIN {role} r ON r.id = ra.roleid
         WHERE r.shortname IN ('editingteacher','teacher')
           AND c.id <> :siteid
         ORDER BY c.fullname",
        ['uid' => $USER->id, 'siteid' => SITEID]
    );
    $mycourses = $rows;
} catch (\Throwable $e) {
    $mycourses = [];
}

$courserows = [];
foreach ($mycourses as $course) {
    $enrolled = 0;
    try {
        $coursectx = context_course::instance($course->id);
        $enrolled = count_enrolled_users($coursectx, '', 0, true);
    } catch (\Throwable $e) {
        $enrolled = 0;
    }
    $courserows[] = [
        'shortname' => $course->shortname,
        'fullname' => $course->fullname,
        'enrolled' => (int) $enrolled,
        'url' => (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
    ];
}

// ─── B. My students (USI + competency progress) ──────────────────────────
$studentrows = [];
if (!empty($mycourses)) {
    $courseids = array_keys($mycourses);
    [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cid');
    $params['studentrole'] = 'student';
    $sortsqldir = ($sortdir === 'desc') ? 'DESC' : 'ASC';
    try {
        $students = $DB->get_records_sql(
            "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email, u.idnumber
             FROM {user} u
             JOIN {role_assignments} ra ON ra.userid = u.id
             JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = " . CONTEXT_COURSE . "
             JOIN {role} r ON r.id = ra.roleid
             WHERE ctx.instanceid $insql
               AND r.shortname = :studentrole
               AND u.deleted = 0 AND u.suspended = 0
             ORDER BY u.lastname $sortsqldir, u.firstname $sortsqldir
             LIMIT 200",
            $params
        );
    } catch (\Throwable $e) {
        $students = [];
    }

    foreach ($students as $stu) {
        // Look up USI from local_rtocompliance_students if present.
        $usi = '';
        try {
            $rec = $DB->get_record('local_rtocompliance_students', ['userid' => $stu->id], 'usi', IGNORE_MISSING);
            if ($rec && !empty($rec->usi)) {
                $usi = $rec->usi;
            }
        } catch (\Throwable $e) {
            // Table may not exist on bare install.
            $usi = '';
        }
        $studentrows[] = [
            'url' => (new moodle_url('/user/profile.php', ['id' => $stu->id]))->out(false),
            'name' => fullname($stu),
            'email' => $stu->email,
            'usi' => $usi,
            'idnumber' => $stu->idnumber ?: '—',
        ];
    }
}
// Sortable Name header for My Students table.
$dashnamenextdir = ($sort === 'name' && $sortdir === 'asc') ? 'desc' : 'asc';

// ─── C. My currency profile ──────────────────────────────────────────────
// v5.9.380: record_management.php was renamed to trainer_currency.php (keyed by
// trainerid). Look up this user's trainer record; hide the button if none.
$mytrainer = $DB->get_record('local_rtocompliance_trainers', ['userid' => $USER->id], 'id', IGNORE_MULTIPLE);

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('trainerdashboard', 'local_rtocompliance'), null, null, 'trainers');
echo local_rtocompliance_page_banner(get_string('trainerdashboard', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/trainer_dashboard', [
    'hascourses' => !empty($courserows),
    'courses' => $courserows,
    'hasstudents' => !empty($studentrows),
    'students' => $studentrows,
    'namesorturl' => (new moodle_url(
        '/local/rtocompliance/trainer_dashboard.php',
        ['sort' => 'name', 'sortdir' => $dashnamenextdir]
    ))->out(false),
    'sortasc' => $sort === 'name' && $sortdir === 'asc',
    'sortdesc' => $sort === 'name' && $sortdir === 'desc',
    'currencyurl' => $mytrainer
        ? (new moodle_url('/local/rtocompliance/trainer_currency.php', ['trainerid' => $mytrainer->id]))->out(false)
        : '',
    'validationurl' => (new moodle_url('/local/rtocompliance/validation.php'))->out(false),
]);
echo $OUTPUT->footer();
