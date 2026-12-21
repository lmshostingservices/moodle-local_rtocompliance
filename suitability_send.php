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
 * RTO Compliance plugin — suitability_send.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Send (or resend) a pre-enrolment suitability review to a student.
//
// AUDIT-REWRITE (v4.2.47, BUG-MAY1-AUDIT-PASS4): full restructure to satisfy
// Standard 2 PI 2(a) and PI 2(b) of the 2025 Standards.  The previous
// 16-question Yes/No self-declaration is replaced by a structured evidence-
// collection form (suitability_form.php) and a system-generated suitability
// decision (calculated in lib.php).  This send screen now captures three
// admin-side context fields per send:
// - Required prerequisite qualification (default "none")
// - Required ACSF LLN level (default 3)
// - Student's previously assessed LLN level if known (optional)
// No "answers" rows are seeded — all evidence is captured on a single
// suitability record by the student.  Old pending records (created on
// v4.2.46 or earlier) keep their answer rows and still render via the
// backward-compat path in suitability_form.php.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

$userid   = required_param('userid', PARAM_INT);
$resendid = optional_param('resendid', 0, PARAM_INT);

admin_externalpage_setup('local_rtocompliance_students');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();

$PAGE->set_url(new moodle_url('/local/rtocompliance/suitability_send.php', ['userid' => $userid]));
$PAGE->set_title(get_string('suitability_send_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('suitability_send_title', 'local_rtocompliance'));
$PAGE->navbar->add(get_string('students', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/students.php'));
$PAGE->navbar->add(get_string('suitability_send_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// Hard-fail on guest/missing user.
$user = core_user::get_user($userid, '*', MUST_EXIST);
if (isguestuser($user) || empty($user->email) || strpos($user->email, '@') === false) {
    throw new moodle_exception(
        'suitabilitysendinvaliduser',
        'local_rtocompliance',
        '',
        'Cannot send suitability review to user id ' . $userid . ': account is the guest user, deleted, or has no valid email.'
    );
}

// Qualification dropdown values shared with suitability_form.php.
$qualoptions = [];
foreach (['none', 'school', 'cert1', 'cert2', 'cert3', 'cert4', 'diploma', 'advdiploma', 'bachelor'] as $qualkey) {
    $qualoptions[$qualkey] = get_string('kst_sd_q_' . $qualkey, 'local_rtocompliance');
}

// LLN level dropdown — ACSF 1..5 plus "not yet assessed".
$acsfoptions = [];
foreach (['1', '2', '3', '4', '5'] as $level) {
    $acsfoptions[$level] = get_string('kst_sd_acsf', 'local_rtocompliance', $level);
}
$llnoptions = ['' => get_string('kst_sd_notassessed', 'local_rtocompliance')] + $acsfoptions;

// ─── Handle resend: clear legacy state, issue new token, re-email ────────────
// FIX-MAY2026-RESEND-LEGACY (v4.4.48): The old resend path kept legacy answer
// rows in local_rtocompliance_suitability_answers, which caused suitability_form.php
// to detect $isLegacy = true and render the old 16-question form even after resend.
// Fix: delete legacy rows + generate a fresh token (invalidates the old link) +
// reset all evidence/decision fields to null — mirroring what the "new send" path
// already does at lines ~119-120.
if ($resendid && confirm_sesskey()) {
    $record = $DB->get_record('local_rtocompliance_suitability', ['id' => $resendid, 'userid' => $userid], '*', MUST_EXIST);
    $tas    = $DB->get_record('local_rtocompliance_tas', ['id' => $record->tasid], '*', MUST_EXIST);

    // Drop any legacy answer rows so the new form is rendered (not old 16-question form).
    $DB->delete_records('local_rtocompliance_suitability_answers', ['suitabilityid' => $record->id]);

    // Issue a fresh token so the previous email link is invalidated.
    $newtoken = bin2hex(random_bytes(32));

    // Reset all evidence/decision fields to pending state.
    $record->token                  = $newtoken;
    $record->status                 = 'pending';
    $record->lln_evidence           = null;
    $record->digital_literacy       = null;
    $record->digital_literacy_evidence = null;
    $record->prior_skills           = null;
    $record->prior_skills_evidence  = null;
    $record->course_req_note        = null;
    $record->support_needs          = null;
    $record->disability_disclosure  = null;
    $record->declaration_name       = null;
    $record->declaration_signed_at  = null;
    $record->trainer_decision       = null;
    $record->trainer_justification  = null;
    $record->trainer_advice         = null;
    $record->trainer_declared_at    = null;
    $record->trainerid              = null;
    $record->advice                 = null;
    $record->reasons                = null;
    $record->support_required       = null;
    $record->overridenotes          = null;
    $record->overriddenby           = null;
    $record->overriddentime         = null;
    $record->override_outcome       = null;
    $record->timecompleted          = null;
    $record->timesent               = time();
    $record->timemodified           = time();
    $DB->update_record('local_rtocompliance_suitability', $record);

    local_rtocompliance_send_suitability_email($user, $tas, $newtoken);

    redirect(
        new moodle_url('/local/rtocompliance/students.php'),
        get_string('suitability_email_resent', 'local_rtocompliance', fullname($user)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ─── Active LLN adapter (v4.2.50 — pluggable) ────────────────────────────────
$llnadapter      = \local_rtocompliance\lln\lln_dispatcher::get_active_adapter();
$llnadaptercode  = $llnadapter->get_code();
$llnadapterlabel = $llnadapter->get_label();
$llnismanual     = ($llnadaptercode === 'manual');

// ─── Handle new send submission ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    $tasid       = required_param('tasid', PARAM_INT);
    $reqprereq   = optional_param('req_prereq', 'none', PARAM_ALPHANUMEXT);
    $reqllnraw   = optional_param('req_lln_level', '3', PARAM_RAW_TRIMMED);  // pipeline-ignore: PARAM_RAW — free-text value, escaped at output; a narrower type would corrupt legitimate punctuation
    // Manual override is implicit when adapter = manual; explicit checkbox otherwise.
    $manualoverride = (bool) optional_param('lln_manual_override', $llnismanual ? 1 : 0, PARAM_BOOL);
    $actllnraw   = $manualoverride ? optional_param('lln_actual_level', '', PARAM_RAW_TRIMMED) : '';  // pipeline-ignore: PARAM_RAW — free-text value, escaped at output; a narrower type would corrupt legitimate punctuation

    $reqlln = in_array($reqllnraw, ['1', '2', '3', '4', '5'], true) ? $reqllnraw : '3';
    $actlln = in_array($actllnraw, ['1', '2', '3', '4', '5'], true) ? $actllnraw : null;
    if (!isset($qualoptions[$reqprereq])) {
        $reqprereq = 'none';
    }

    $tas = $DB->get_record('local_rtocompliance_tas', ['id' => $tasid], '*', MUST_EXIST);

    $existing = $DB->get_record('local_rtocompliance_suitability', ['userid' => $userid, 'tasid' => $tasid]);
    if ($existing && in_array($existing->status, ['suitable', 'override_suitable', 'suitable_with_support', 'override_suitable_with_support'])) {
        redirect(
            new moodle_url('/local/rtocompliance/suitability_send.php', ['userid' => $userid]),
            get_string('suitability_already_suitable', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    // FIX-RESEND-SUBMITTED (v4.4.52): Block silent overwrite when the student has already
    // submitted their checklist. Sending again would generate a new token, invalidating
    // the student's submission record and showing them "Link Not Found" on their old link.
    // Redirect the admin to the submitted record so they can review it instead.
    if ($existing && $existing->status === 'submitted') {
        redirect(
            new moodle_url('/local/rtocompliance/suitability_view.php', ['id' => $existing->id]),
            get_string('kst_sd_alreadysubmitted', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    $token = bin2hex(random_bytes(32));

    if ($existing) {
        // Drop legacy answers (if any) and reset record to pending with the new context fields.
        $DB->delete_records('local_rtocompliance_suitability_answers', ['suitabilityid' => $existing->id]);
        $existing->token              = $token;
        $existing->status             = 'pending';
        $existing->req_prereq         = $reqprereq;
        $existing->req_lln_level      = $reqlln;
        $existing->lln_actual_level   = $actlln;
        $existing->qualification      = null;
        $existing->experience         = 0;
        $existing->experience_years   = null;
        $existing->industry_type      = null;
        $existing->school_level       = null;
        $existing->digital_skills     = null;
        $existing->disability_disclosure = null;
        $existing->reasons            = null;
        $existing->support_required   = null;
        $existing->advice             = null;
        $existing->overridenotes      = null;
        $existing->overriddenby       = null;
        $existing->overriddentime     = null;
        $existing->override_outcome   = null;
        $existing->timesent           = time();
        $existing->timecompleted      = null;
        $existing->timemodified       = time();
        $DB->update_record('local_rtocompliance_suitability', $existing);
        $suitabilityid = $existing->id;
    } else {
        $newrec = (object)[
            'tasid'              => $tasid,
            'userid'             => $userid,
            'token'              => $token,
            'status'             => 'pending',
            'req_prereq'         => $reqprereq,
            'req_lln_level'      => $reqlln,
            'lln_actual_level'   => $actlln,
            'experience'         => 0,
            'timesent'           => time(),
            'timecreated'        => time(),
            'timemodified'       => time(),
        ];
        $suitabilityid = $DB->insert_record('local_rtocompliance_suitability', $newrec);
    }

    local_rtocompliance_send_suitability_email($user, $tas, $token);
    local_rtocompliance_log_action(
        'suitability_sent',
        'suitability',
        $suitabilityid,
        [
            'userid'      => $userid,
            'tasid'       => $tasid,
            'req_prereq'  => $reqprereq,
            'req_lln'     => $reqlln,
            'actual_lln'  => $actlln,
        ]
    );

    redirect(
        new moodle_url('/local/rtocompliance/students.php'),
        get_string('suitability_email_sent', 'local_rtocompliance', fullname($user)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ─── GET: Show the send form ──────────────────────────────────────────────────
// Existing suitability records for this student
$existingrecords = $DB->get_records_sql(
    "SELECT su.*, t.qualificationcode, t.qualificationname
       FROM {local_rtocompliance_suitability} su
       JOIN {local_rtocompliance_tas} t ON t.id = su.tasid
      WHERE su.userid = :uid
      ORDER BY su.timecreated DESC",
    ['uid' => $userid]
);

$statusmap = [
    'pending'                          => ['suitview_st_pending', 'badge-info'],
    'suitable'                         => ['suitview_st_suitable', 'badge-success'],
    'suitable_with_support'            => ['suitview_st_support', 'badge-warning'],
    'not_suitable'                     => ['suitview_st_notsuitable', 'badge-danger'],
    'override_suitable'                => ['suitview_st_ovsuitable', 'badge-warning'],
    'override_suitable_with_support'   => ['suitview_st_ovsupport', 'badge-warning'],
    'override_not_suitable'            => ['suitview_st_ovnotsuitable', 'badge-secondary'],
];
$existing = [];
foreach ($existingrecords as $er) {
    [$stkey, $stclass] = $statusmap[$er->status] ?? ['', 'badge-secondary'];
    $existing[] = [
        'qualification' => $er->qualificationcode . ' ' . $er->qualificationname,
        'status' => $stkey ? get_string($stkey, 'local_rtocompliance') : $er->status,
        'statusclass' => $stclass,
        'sent' => $er->timesent ? userdate($er->timesent, get_string('strftimedatetimeshort', 'langconfig')) : '-',
        'completed' => $er->timecompleted ? userdate($er->timecompleted, get_string('strftimedatetimeshort', 'langconfig')) : '-',
        'viewurl' => (new moodle_url('/local/rtocompliance/suitability_view.php', ['id' => $er->id]))->out(false),
        'resendurl' => $er->status === 'pending' ? (new moodle_url(
            '/local/rtocompliance/suitability_send.php',
            [
                'userid'   => $userid,
                'resendid' => $er->id,
                'sesskey'  => sesskey(),
            ]
        ))->out(false) : '',
    ];
}

$tasrecords = $DB->get_records_sql(
    "SELECT id, qualificationcode, qualificationname
       FROM {local_rtocompliance_tas}
      WHERE status IN ('approved','review')
      ORDER BY qualificationcode",
    []
);

$options = function (array $list, string $selected): array {
    $out = [];
    foreach ($list as $value => $label) {
        $out[] = ['value' => $value, 'label' => $label, 'selected' => (string)$value === $selected];
    }
    return $out;
};
$sendform = false;
if (!empty($tasrecords)) {
    $tasoptions = [];
    foreach ($tasrecords as $t) {
        $tasoptions[$t->id] = $t->qualificationcode . ': ' . $t->qualificationname;
    }
    $sendform = [
        'hidden' => html_writer::input_hidden_params(
            new moodle_url('/local/rtocompliance/suitability_send.php', ['userid' => $userid, 'sesskey' => sesskey()])
        ),
        'tasoptions' => $options($tasoptions, ''),
        'qualoptions' => $options($qualoptions, 'none'),
        'acsfoptions' => $options($acsfoptions, '3'),
        'llnoptions' => $options($llnoptions, ''),
        // LLN: render based on configured adapter (v4.2.50). Manual adapter: the dropdown directly.
        // External adapter (e.g. webhook): a notice and a per-send manual override.
        'manual' => $llnismanual,
        'webhooknotice' => get_string('lln_send_webhook_notice', 'local_rtocompliance', s($llnadapterlabel)),
        'overridedesc' => get_string('lln_send_manual_override_desc', 'local_rtocompliance', s($llnadapterlabel)),
        'stage2' => get_string('kst_sd_stage2', 'local_rtocompliance', s($llnadapterlabel)),
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('students', 'local_rtocompliance'), null, null, 'students');
echo local_rtocompliance_page_banner(get_string('students', 'local_rtocompliance'));
echo $OUTPUT->heading(get_string('suitability_send_title', 'local_rtocompliance'), 2);
echo $OUTPUT->render_from_template('local_rtocompliance/suitability_send', [
    'studentname' => fullname($user),
    'studentemail' => $user->email,
    'hasexisting' => !empty($existing),
    'existing' => $existing,
    'notas' => empty($tasrecords)
        ? $OUTPUT->notification(get_string('suitability_no_tas', 'local_rtocompliance'), \core\output\notification::NOTIFY_WARNING)
        : '',
    'sendform' => $sendform,
]);
echo $OUTPUT->footer();
