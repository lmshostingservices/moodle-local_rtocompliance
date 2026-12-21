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
 * RTO Compliance plugin — email_cert.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Version 4.2.36 CERTIFICATES-REDESIGN — One-click email certificate.
//
// The certificates.php "Email" button uses the local_rtocompliance_email_certificate
// web service. This page is the non-JavaScript fallback:
// 1. GET (no confirm): show the $OUTPUT->confirm dialog.
// 2. GET with confirm=1 + sesskey: send the email and redirect.
//
// Reissue support: when cert.replacement_of IS NOT NULL, uses the
// email_reissue_subject / email_reissue_body strings which name the
// replaced original certificate (requested wording: "(replaces CERT-...)").

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/pdflib.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:issuecerts', $context);

$cert = $DB->get_record('local_rtocompliance_certs', ['id' => $id], '*', MUST_EXIST);
$user = $DB->get_record('user', ['id' => $cert->userid], '*', MUST_EXIST);

$returnurl = new moodle_url('/local/rtocompliance/certificates.php');

// USI compliance advisory (Clause 12) — was a hard block in earlier
// releases; downgraded to a soft notification in v4.2.55 so a verified-
// USI hiccup does not prevent legitimate emails.  The send still goes
// ahead and is recorded in the audit log; the JS-side popup on the
// certificates list / verify page surfaces the Clause 12 reminder
// before the click.  For the AJAX path we attach a `warning` field
// that the client can surface alongside the success message.
if (in_array($cert->certtype, ['testamur', 'statement'])) {
    $dbman = $DB->get_manager();
    if ($dbman->table_exists('local_rtocompliance_students')) {
        $student = $DB->get_record('local_rtocompliance_students', ['userid' => $cert->userid]);
        if (!$student || !local_rtocompliance_usi_is_verified($student->usiverified)) {
            \core\notification::add(get_string('certemail_usinotverified', 'local_rtocompliance'), \core\notification::WARNING);
        }
    }
}

// Already-emailed guard.
if ($cert->emailsent) {
    redirect($returnurl, get_string('certificate_already_emailed', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_WARNING);
}


// ── Legacy non-AJAX path ─────────────────────────────────────────────────
$PAGE->set_url('/local/rtocompliance/email_cert.php', ['id' => $id]);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('email_certificate', 'local_rtocompliance'));
$PAGE->set_heading(get_string('email_certificate', 'local_rtocompliance'));

if ($confirm && confirm_sesskey()) {
    $result = local_rtocompliance_send_certificate_email($cert, $user);
    if (!$result['ok']) {
        redirect($returnurl, get_string('ccrt_emailfailed', 'local_rtocompliance', $result['error']), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($returnurl, get_string('certificate_emailed', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('email_certificate', 'local_rtocompliance'),
    get_string('certificates', 'local_rtocompliance'),
    new moodle_url('/local/rtocompliance/certificates.php')
);
echo local_rtocompliance_page_banner(get_string('email_certificate', 'local_rtocompliance'));

$certtypes = local_rtocompliance_get_certificate_types();

echo $OUTPUT->confirm(
    html_writer::tag(
        'p',
        get_string(
            'email_certificate_confirm',
            'local_rtocompliance',
            [
                'fullname'   => fullname($user),
                'email'      => $user->email,
                'certtype'   => $certtypes[$cert->certtype] ?? $cert->certtype,
                'certnumber' => $cert->certnumber,
            ]
        )
    ),
    new moodle_url('/local/rtocompliance/email_cert.php', ['id' => $id, 'confirm' => 1]),
    $returnurl
);

echo $OUTPUT->footer();
