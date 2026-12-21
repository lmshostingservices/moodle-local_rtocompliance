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
 * RTO Compliance plugin — student_support_input.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_student_support_input');
require_login();

// Capability gate — consistent with the rest of the plugin (manage).
$context = context_system::instance();
require_capability('local/rtocompliance:manage', $context);

$PAGE->set_url('/local/rtocompliance/student_support_input.php');
$PAGE->set_title(get_string('ssup_in_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('ssup_in_title', 'local_rtocompliance'));

// API credentials — same resolution chain as tas_edit.php.
$rtocapikey  = function_exists('local_aiconfig_get_apikey')
    ? (local_aiconfig_get_apikey('local_rtocompliance') ?: get_config('local_rtocompliance', 'apikey') ?: '')
    : (get_config('local_rtocompliance', 'apikey') ?: '');
$rtocapibase = rtrim(get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com', '/');

// =====================================================================
// Allowed value sets (mirror the local_rtocompliance_supportnotes schema).
// =====================================================================
$notetypes = [];
foreach (['lln', 'reasonable_adjustment', 'diversity', 'wellbeing', 'referral', 'at_risk', 'support', 'other'] as $nt) {
    $notetypes[$nt] = get_string('ssup_in_type_' . $nt, 'local_rtocompliance');
}
$outcomes = [];
foreach (['open', 'inprogress', 'closed'] as $oc) {
    $outcomes[$oc] = get_string('ssup_in_outcome_' . $oc, 'local_rtocompliance');
}

// Currently selected student (per-student records).
$studentid = optional_param('studentid', 0, PARAM_INT);

$returnurl = new moodle_url(
    '/local/rtocompliance/student_support_input.php',
    $studentid ? ['studentid' => $studentid] : []
);

// =====================================================================
// POST handlers (server-side persistence) — sesskey guarded.
// =====================================================================
$action = optional_param('action', '', PARAM_ALPHA);

if ($action === 'save' && confirm_sesskey()) {
    $sid = required_param('studentid', PARAM_INT);
    $student = $DB->get_record('local_rtocompliance_students', ['id' => $sid], '*', MUST_EXIST);

    $notetype     = optional_param('notetype', 'other', PARAM_ALPHAEXT);
    $category     = trim(optional_param('category', '', PARAM_TEXT));
    $detail       = trim(optional_param('detail', '', PARAM_TEXT));
    $actiontaken  = trim(optional_param('actiontaken', '', PARAM_TEXT));
    $outcomestatus = optional_param('outcomestatus', '', PARAM_ALPHA);
    $confidential = optional_param('confidential', 0, PARAM_INT) ? 1 : 0;

    if (!isset($notetypes[$notetype])) {
        $notetype = 'other';
    }
    if ($outcomestatus !== '' && !isset($outcomes[$outcomestatus])) {
        $outcomestatus = '';
    }

    if ($detail === '') {
        redirect(
            new moodle_url('/local/rtocompliance/student_support_input.php', ['studentid' => $sid]),
            get_string('ssup_in_err_detail', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $record = new stdClass();
    $record->studentid    = $sid;
    $record->userid       = !empty($student->userid) ? $student->userid : null;
    $record->notetype     = $notetype;
    $record->category     = $category !== '' ? $category : null;
    $record->detail       = $detail;
    $record->actiontaken  = $actiontaken !== '' ? $actiontaken : null;
    $record->outcomestatus = $outcomestatus !== '' ? $outcomestatus : null;
    $record->confidential = $confidential;
    $record->recordedby   = $USER->id;
    $record->timecreated  = time();
    $record->timemodified = time();
    $DB->insert_record('local_rtocompliance_supportnotes', $record);

    redirect(
        new moodle_url('/local/rtocompliance/student_support_input.php', ['studentid' => $sid]),
        get_string('ssup_in_saved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'delete' && confirm_sesskey()) {
    $sid    = required_param('studentid', PARAM_INT);
    $noteid = required_param('noteid', PARAM_INT);
    // Ensure the note belongs to this student before deleting.
    if ($DB->record_exists('local_rtocompliance_supportnotes', ['id' => $noteid, 'studentid' => $sid])) {
        $DB->delete_records('local_rtocompliance_supportnotes', ['id' => $noteid, 'studentid' => $sid]);
    }
    redirect(
        new moodle_url('/local/rtocompliance/student_support_input.php', ['studentid' => $sid]),
        get_string('ssup_in_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// =====================================================================
// Build the student list for the selector.
// =====================================================================
$studentoptions = [];
$studentrows = $DB->get_records_sql(
    "SELECT s.id, s.userid, s.firstname AS sfn, s.lastname AS sln,
            u.firstname AS ufn, u.lastname AS uln, u.username, u.email
       FROM {local_rtocompliance_students} s
       LEFT JOIN {user} u ON u.id = s.userid
   ORDER BY COALESCE(NULLIF(s.lastname, ''), u.lastname),
            COALESCE(NULLIF(s.firstname, ''), u.firstname)"
);
foreach ($studentrows as $row) {
    $first = $row->sfn !== null && $row->sfn !== '' ? $row->sfn : $row->ufn;
    $last  = $row->sln !== null && $row->sln !== '' ? $row->sln : $row->uln;
    $name  = trim($first . ' ' . $last);
    if ($name === '') {
        $name = get_string('ssup_in_studentn', 'local_rtocompliance', $row->id);
    }
    $identifiers = [];
    if (!empty($row->username)) {
        $identifiers[] = (string)$row->username;
    }
    if (!empty($row->email)) {
        $identifiers[] = (string)$row->email;
    }
    $studentoptions[$row->id] = !empty($identifiers)
        ? get_string(
            'ssup_in_studentopt',
            'local_rtocompliance',
            (object) ['name' => $name, 'ids' => implode(' · ', $identifiers)]
        )
        : $name;
}

// Resolve the selected student record.
$selectedstudent = null;
$selectedname = '';
if ($studentid && isset($studentoptions[$studentid])) {
    $selectedstudent = $DB->get_record('local_rtocompliance_students', ['id' => $studentid]);
    $selectedname = $studentoptions[$studentid];
}

$PAGE->add_body_class("path-local-rtocompliance");

$pageurl = (new moodle_url('/local/rtocompliance/student_support_input.php'))->out(false);
$opts = [];
foreach ($studentoptions as $sid => $label) {
    $opts[] = ['value' => $sid, 'label' => $label, 'selected' => ((int) $studentid === (int) $sid)];
}
$ctx = [
    'pageurl' => $pageurl,
    'students' => $opts,
    'hasselected' => (bool) $selectedstudent,
    'supporturl' => (new moodle_url('/local/rtocompliance/student_support.php'))->out(false),
    'studentsurl' => (new moodle_url('/local/rtocompliance/students.php'))->out(false),
];

if ($selectedstudent) {
    $mkopts = function (array $labels) {
        $out = [];
        foreach ($labels as $val => $lbl) {
            $out[] = ['value' => $val, 'label' => $lbl];
        }
        return $out;
    };
    $ctx['selectedname'] = $selectedname;
    $ctx['studentid'] = (int) $studentid;
    $ctx['sesskey'] = sesskey();
    $ctx['notetypes'] = $mkopts($notetypes);
    $ctx['outcomes'] = $mkopts($outcomes);
    $ctx['apibase'] = $rtocapibase;
    // Extra data-* attributes for the AI client (built by the BYOK helper, already escaped).
    $ctx['byokattrs'] = \local_rtocompliance\byok::page_attributes_html();
    $ctx['costlabel'] = \local_rtocompliance\byok::uses()
        ? get_string('byok_ownai', 'local_rtocompliance')
        : get_string('ssup_in_cost', 'local_rtocompliance');

    // SAVED RECORDS — loaded from the server, most recent first.
    $notes = $DB->get_records(
        'local_rtocompliance_supportnotes',
        ['studentid' => $studentid],
        'timecreated DESC'
    );
    $usercache = [];
    $noterows = [];
    foreach ($notes as $note) {
        if (!array_key_exists($note->recordedby, $usercache)) {
            $usercache[$note->recordedby] = $DB->get_record(
                'user',
                ['id' => $note->recordedby],
                '*',
                IGNORE_MISSING
            );
        }
        $noterows[] = [
            'id' => (int) $note->id,
            'date' => userdate($note->timecreated, '%d %b %Y'),
            'type' => isset($notetypes[$note->notetype]) ? $notetypes[$note->notetype] : $note->notetype,
            'category' => (string) $note->category,
            'detail' => format_text($note->detail, FORMAT_PLAIN),
            'actiontaken' => $note->actiontaken ? format_text($note->actiontaken, FORMAT_PLAIN) : '',
            'confidential' => ((int) $note->confidential === 1),
            'outcome' => ($note->outcomestatus !== null && isset($outcomes[$note->outcomestatus]))
                ? $outcomes[$note->outcomestatus] : '—',
            'recordedby' => $usercache[$note->recordedby]
                ? fullname($usercache[$note->recordedby]) : get_string('ssup_in_unknownuser', 'local_rtocompliance'),
        ];
    }
    $ctx['notes'] = $noterows;
    $ctx['hasnotes'] = !empty($noterows);
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('ssup_in_title', 'local_rtocompliance'), null, null, 'student_support');
echo $OUTPUT->render_from_template('local_rtocompliance/student_support_input', $ctx);

$PAGE->requires->js_call_amd('local_rtocompliance/student_support_input', 'init');
echo $OUTPUT->footer();
