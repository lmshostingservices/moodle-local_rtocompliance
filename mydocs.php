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
 * RTO Compliance plugin — mydocs.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Version 4.9.108 STUDENT-DOC-REPOSITORY — Central student document & certificate portal.
//
// One page per student that combines:
// (1) All issued certificates (from local_rtocompliance_certs) with download/verify links.
// (2) Teacher-uploaded documents (from local_rtocompliance_student_docs) — RPL decisions,
// USI letters, suitability evidence, credit transfer records, enrolment agreements,
// third-party workplace records, AVETMISS exports, and other evidence.
// (3) Upload form (admins/trainers with issuecerts or viewall capability).
// (4) Delete uploaded documents (admins/trainers only, with confirmation).
//
// Access:
// - Students: their own page only (local/rtocompliance:viewown on user context).
// - Admins/trainers: any student's page (?userid=X) via local/rtocompliance:viewall.
// - Upload/delete: local/rtocompliance:issuecerts OR local/rtocompliance:viewall.
//
// File storage: Moodle file API, component='local_rtocompliance', filearea='student_doc',
// contextid=system context, itemid=local_rtocompliance_student_docs.id.

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

require_login();

$userid  = optional_param('userid', $USER->id, PARAM_INT);
$action  = optional_param('action', '', PARAM_ALPHA);
$docid   = optional_param('docid', 0, PARAM_INT);

$syscontext  = context_system::instance();
$usercontext = context_user::instance($userid);

if ($userid != $USER->id) {
    require_capability('local/rtocompliance:viewall', $syscontext);
}
require_capability('local/rtocompliance:viewown', $usercontext);

$user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);

$canupload = has_capability('local/rtocompliance:issuecerts', $syscontext) ||
             has_capability('local/rtocompliance:viewall', $syscontext);

// ── POST: Upload document ─────────────────────────────────────────────────
if ($action === 'upload' && $canupload && confirm_sesskey()) {
    $doctype = required_param('doctype', PARAM_ALPHANUMEXT);
    $notes   = optional_param('notes', '', PARAM_TEXT);

    if (empty($_FILES['docfile']['tmp_name']) || $_FILES['docfile']['error'] !== UPLOAD_ERR_OK) {
        redirect(
            new moodle_url('/local/rtocompliance/mydocs.php', ['userid' => $userid]),
            get_string('ccrt_docs_nofile', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $originalname = clean_filename(basename($_FILES['docfile']['name']));
    $filesize     = (int) $_FILES['docfile']['size'];
    $mimetype     = $_FILES['docfile']['type'] ?: 'application/octet-stream';
    $contents     = file_get_contents($_FILES['docfile']['tmp_name']);

    if ($contents === false || $filesize > 20 * 1024 * 1024) {
        redirect(
            new moodle_url('/local/rtocompliance/mydocs.php', ['userid' => $userid]),
            $filesize > 20 * 1024 * 1024
                ? get_string('ccrt_docs_toobig', 'local_rtocompliance')
                : get_string('ccrt_docs_unreadable', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Insert DB record first — need the ID as file itemid.
    $doc               = new stdClass();
    $doc->userid       = $userid;
    $doc->uploaderid   = $USER->id;
    $doc->doctype      = $doctype;
    $doc->notes        = $notes;
    $doc->filename     = $originalname;
    $doc->filesize     = $filesize;
    $doc->mimetype     = $mimetype;
    $doc->contextid    = $syscontext->id;
    $doc->timecreated  = time();
    $doc->timemodified = time();
    $doc->id           = $DB->insert_record('local_rtocompliance_student_docs', $doc);

    $fs       = get_file_storage();
    $fileinfo = [
        'contextid' => $syscontext->id,
        'component' => 'local_rtocompliance',
        'filearea'  => 'student_doc',
        'itemid'    => $doc->id,
        'filepath'  => '/',
        'filename'  => $originalname,
    ];
    $existing = $fs->get_file(
        $fileinfo['contextid'],
        $fileinfo['component'],
        $fileinfo['filearea'],
        $fileinfo['itemid'],
        $fileinfo['filepath'],
        $fileinfo['filename']
    );
    if ($existing) {
        $existing->delete();
    }
    $fs->create_file_from_string($fileinfo, $contents);

    redirect(
        new moodle_url('/local/rtocompliance/mydocs.php', ['userid' => $userid]),
        get_string('ccrt_docs_uploaded', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── POST: Delete document ─────────────────────────────────────────────────
if ($action === 'delete' && $canupload && $docid > 0 && confirm_sesskey()) {
    $doc = $DB->get_record('local_rtocompliance_student_docs', ['id' => $docid, 'userid' => $userid]);
    if ($doc) {
        $fs = get_file_storage();
        $fs->delete_area_files($syscontext->id, 'local_rtocompliance', 'student_doc', $docid);
        $DB->delete_records('local_rtocompliance_student_docs', ['id' => $docid]);
    }
    redirect(
        new moodle_url('/local/rtocompliance/mydocs.php', ['userid' => $userid]),
        get_string('ccrt_docs_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── Page setup ────────────────────────────────────────────────────────────
$PAGE->set_url('/local/rtocompliance/mydocs.php', ['userid' => $userid]);
$PAGE->set_context($usercontext);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('mydocuments', 'local_rtocompliance') . ' — ' . fullname($user));
$PAGE->set_heading(fullname($user) . ' — ' . get_string('mydocuments', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// ── Fetch data ────────────────────────────────────────────────────────────
$certs = $DB->get_records_sql(
    "SELECT * FROM {local_rtocompliance_certs}
     WHERE userid = :userid AND status = :status
     ORDER BY issuedate DESC",
    ['userid' => $userid, 'status' => 'issued']
);

$docs = $DB->get_records_sql(
    "SELECT d.*, " . $DB->sql_fullname('u.firstname', 'u.lastname') . " AS uploadername
     FROM {local_rtocompliance_student_docs} d
     JOIN {user} u ON u.id = d.uploaderid
     WHERE d.userid = :userid
     ORDER BY d.timecreated DESC",
    ['userid' => $userid]
);

$certtypes = local_rtocompliance_get_certificate_types();

$doctypelabels = [];
foreach (['rpl', 'usi_letter', 'suitability', 'credit_transfer', 'enrolment_agreement', 'third_party', 'nat_export', 'other'] as $dt) {
    $doctypelabels[$dt] = get_string('ccrt_doctype_' . $dt, 'local_rtocompliance');
}

$dash = get_string('cqr_dash', 'local_rtocompliance');
$typebadges = ['testamur' => 'badge-success', 'statement' => 'badge-info', 'record' => 'badge-secondary',
    'completion' => 'badge-warning'];
$certrows = [];
foreach ($certs as $cert) {
    $qualparts = array_filter([(string)($cert->qualificationcode ?? ''), (string)($cert->qualificationname ?? '')]);
    $certrows[] = [
        'typelabel' => $certtypes[$cert->certtype] ?? $cert->certtype,
        'badge' => $typebadges[$cert->certtype] ?? 'badge-light',
        'qual' => $qualparts ? implode(' — ', $qualparts) : $dash,
        'certnumber' => $cert->certnumber ?? $dash,
        'issued' => $cert->issuedate ? date('d M Y', $cert->issuedate) : $dash,
        'downloadurl' => (new moodle_url('/local/rtocompliance/download_cert.php', ['certid' => $cert->id]))->out(false),
        'verifyurl' => (new moodle_url('/local/rtocompliance/verify.php', ['token' => $cert->verifytoken]))->out(false),
    ];
}
$docrows = [];
foreach ($docs as $doc) {
    $docrows[] = [
        'typelabel' => $doctypelabels[$doc->doctype] ?? $doc->doctype,
        'filename' => $doc->filename,
        'filesize' => $doc->filesize > 0
            ? get_string('ccrt_docs_kb', 'local_rtocompliance', round($doc->filesize / 1024, 1)) : '',
        'notes' => $doc->notes ?: $dash,
        'uploadername' => $doc->uploadername,
        'date' => date('d M Y', $doc->timecreated),
        'downloadurl' => (new moodle_url(
            '/local/rtocompliance/student_docs_download.php',
            ['docid' => $doc->id, 'sesskey' => sesskey()]
        ))->out(false),
        'deleteurl' => $canupload ? (new moodle_url(
            '/local/rtocompliance/mydocs.php',
            ['userid' => $userid, 'action' => 'delete', 'docid' => $doc->id, 'sesskey' => sesskey()]
        ))->out(false) : '',
    ];
}
$doctypeoptions = [];
foreach ($doctypelabels as $k => $v) {
    $doctypeoptions[] = ['value' => $k, 'label' => $v];
}

$data = [
    'viewingother' => ($userid != $USER->id),
    'viewing' => get_string('ccrt_my_viewing', 'local_rtocompliance', fullname($user)),
    'totalcerts' => count($certs),
    'totaldocs' => count($docs),
    'hascerts' => !empty($certrows),
    'certs' => $certrows,
    'hasdocs' => !empty($docrows),
    'docs' => $docrows,
    'canupload' => $canupload,
    'uploadheading' => get_string('ccrt_docs_uploadfor', 'local_rtocompliance', fullname($user)),
    'uploadurl' => (new moodle_url('/local/rtocompliance/mydocs.php', ['userid' => $userid]))->out(false),
    'sesskey' => sesskey(),
    'doctypes' => $doctypeoptions,
];

// ── Output ────────────────────────────────────────────────────────────────
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('mydocuments', 'local_rtocompliance'), null, null, 'certificates');
echo $OUTPUT->render_from_template('local_rtocompliance/mydocs', $data);
echo $OUTPUT->footer();
