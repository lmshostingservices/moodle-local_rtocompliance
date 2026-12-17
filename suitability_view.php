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
 * RTO Compliance plugin — suitability_view.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Admin view: review a completed suitability submission and (optionally)
// override the system-generated outcome.
//
// AUDIT-REWRITE (v4.2.47): rebuilt for the new evidence-based flow.  The
// trainer can now override to any of the three outcomes (Suitable /
// Suitable with Support / Not Suitable) with a mandatory reason — meeting
// PI 2(b) "documented advice" expectation that human judgement is on the
// record.  Backward-compat: if the record has legacy answer rows the old
// 16-question table is shown.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);

admin_externalpage_setup('local_rtocompliance_students');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();

$PAGE->set_url(new moodle_url('/local/rtocompliance/suitability_view.php', ['id' => $id]));
$PAGE->set_title(get_string('suitability_view_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('suitability_view_title', 'local_rtocompliance'));
$PAGE->navbar->add(get_string('students', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/students.php'));
$PAGE->navbar->add(get_string('suitability_view_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

$suit    = $DB->get_record('local_rtocompliance_suitability', ['id' => $id], '*', MUST_EXIST);
$student = core_user::get_user($suit->userid, '*', MUST_EXIST);
$tas     = $DB->get_record('local_rtocompliance_tas', ['id' => $suit->tasid], '*', MUST_EXIST);
$answers = $DB->get_records('local_rtocompliance_suitability_answers', ['suitabilityid' => $suit->id], 'displayorder ASC');
$islegacy = !empty($answers);
$rtoname  = get_config('local_rtocompliance', 'rtoname') ?: get_string('suitview_yourrto', 'local_rtocompliance');

// ─── Handle trainer decision (v4.4.42 new form) ──────────────────────────────
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()
        && optional_param('trainer_action', '', PARAM_ALPHA) === 'decision'
) {
    $decision   = optional_param('trainer_decision_val', '', PARAM_ALPHANUMEXT);
    $advicetxt  = trim(optional_param('trainer_advice_text', '', PARAM_TEXT));
    $justif     = trim(optional_param('trainer_justification', '', PARAM_TEXT));
    $decltick  = optional_param('trainer_declaration_tick', '', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — presence-only check; the value itself is never stored or printed
    $validdec   = ['suitable', 'suitable_with_support', 'not_suitable'];

    if (!in_array($decision, $validdec, true)) {
        redirect($PAGE->url, get_string('suitview_err_decision', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (empty($advicetxt)) {
        redirect($PAGE->url, get_string('suitview_err_advice', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (empty($justif)) {
        redirect($PAGE->url, get_string('suitview_err_justif', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (!$decltick) {
        redirect($PAGE->url, get_string('suitview_err_tick', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }

    $suit->trainer_decision      = $decision;
    $suit->trainer_advice        = substr($advicetxt, 0, 5000);
    $suit->trainer_justification = substr($justif, 0, 2000);
    $suit->trainer_declaration   = 1;
    $suit->trainer_declared_at   = time();
    $suit->trainerid             = $USER->id;
    $suit->status                = $decision;
    $suit->timemodified          = time();
    $DB->update_record('local_rtocompliance_suitability', $suit);

    local_rtocompliance_log_action(
        'suitability_trainer_decision',
        'suitability',
        $suit->id,
        [
            'decision'  => $decision,
            'trainerid' => $USER->id,
        ]
    );

    // Email the student with the decision and advice.
    $rtonamen = get_config('local_rtocompliance', 'rtoname') ?: get_string('suitview_yourprovider', 'local_rtocompliance');
    $subj = get_string('suitview_mail_subject', 'local_rtocompliance', $rtonamen);
    $bodytext = get_string('suitview_mail_body', 'local_rtocompliance', (object)[
        'name' => fullname($student),
        'qualification' => $tas->qualificationcode . ' ' . $tas->qualificationname,
        'decision' => get_string('suitview_dec_' . $decision, 'local_rtocompliance'),
        'advice' => $suit->trainer_advice,
        'rto' => $rtonamen,
    ]);
    email_to_user($student, core_user::get_support_user(), $subj, $bodytext);

    redirect($PAGE->url, get_string('suitview_saved', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
}

// ─── Handle legacy override submission ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    $newoutcome = required_param('override_outcome', PARAM_ALPHANUMEXT);
    $notes      = required_param('overridenotes', PARAM_TEXT);
    $validout   = ['suitable', 'suitable_with_support', 'not_suitable'];

    if (!in_array($newoutcome, $validout, true)) {
        redirect($PAGE->url, get_string('suitview_err_outcome', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (trim($notes) === '') {
        redirect($PAGE->url, get_string('suitability_override_notes_required', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }

    $statusmap = [
        'suitable'              => 'override_suitable',
        'suitable_with_support' => 'override_suitable_with_support',
        'not_suitable'          => 'override_not_suitable',
    ];
    $suit->status           = $statusmap[$newoutcome];
    $suit->override_outcome = $newoutcome;
    $suit->overridenotes    = trim($notes);
    $suit->overriddenby     = $USER->id;
    $suit->overriddentime   = time();
    $suit->timemodified     = time();

    // Refresh the student-facing advice to reflect the override decision.
    $reasons = !empty($suit->reasons) ? json_decode($suit->reasons, true) : [];
    $support = !empty($suit->support_required) ? json_decode($suit->support_required, true) : [];
    $support[] = get_string('suitview_overrideapplied', 'local_rtocompliance', trim($notes));
    $suit->support_required = json_encode($support);
    $suit->advice = local_rtocompliance_format_suitability_advice(
        $suit->status,
        $reasons,
        $support,
        $tas,
        $rtoname
    );

    $DB->update_record('local_rtocompliance_suitability', $suit);
    local_rtocompliance_log_action(
        'suitability_overridden',
        'suitability',
        $suit->id,
        [
            'outcome' => $newoutcome,
            'notes'   => $notes,
        ]
    );
    redirect($PAGE->url, get_string('suitability_overridden_ok', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$statuslabels = [
    'pending' => ['suitview_st_pending', 'badge-info'],
    'submitted' => ['suitview_st_submitted', 'badge-warning'],
    'suitable' => ['suitview_st_suitable', 'badge-success'],
    'suitable_with_support' => ['suitview_st_support', 'badge-warning'],
    'not_suitable' => ['suitview_st_notsuitable', 'badge-danger'],
    'override_suitable' => ['suitview_st_ovsuitable', 'badge-warning'],
    'override_suitable_with_support' => ['suitview_st_ovsupport', 'badge-warning'],
    'override_not_suitable' => ['suitview_st_ovnotsuitable', 'badge-secondary'],
];
[$statuskey, $statusclass] = $statuslabels[$suit->status] ?? ['', 'badge-secondary'];
$decisionlabels = [];
foreach (['suitable', 'suitable_with_support', 'not_suitable'] as $dec) {
    $decisionlabels[$dec] = get_string('suitview_dec_' . $dec, 'local_rtocompliance');
}
$levellabel = function (string $prefix, ?string $value): string {
    $value = (string)$value;
    return ($value !== '' && get_string_manager()->string_exists($prefix . $value, 'local_rtocompliance'))
        ? get_string($prefix . $value, 'local_rtocompliance') : '-';
};

$data = [
    'student' => fullname($student),
    'email' => $student->email,
    'qualification' => $tas->qualificationcode . ' ' . $tas->qualificationname,
    'statuslabel' => $statuskey ? get_string($statuskey, 'local_rtocompliance') : $suit->status,
    'statusclass' => $statusclass,
    'sent' => $suit->timesent ? userdate($suit->timesent) : '-',
    'completed' => $suit->timecompleted ? userdate($suit->timecompleted) : '-',
    'pending' => $suit->status === 'pending',
    'pdfurl' => $suit->status !== 'pending'
        ? (new moodle_url('/local/rtocompliance/suitability_pdf.php', ['id' => $suit->id]))->out(false) : '',
    'pdftestid' => 'link-suit-pdf-' . $suit->id,
    'backurl' => (new moodle_url('/local/rtocompliance/students.php'))->out(false),
];

// FIX-MAY2026-VIEW-NOLEGACY (v4.4.49): every record renders in the Student Eligibility Checklist structure.
// Fields absent on pre-v4.4.42 records show "-".
if ($suit->status !== 'pending') {
    $supportneeds = [];
    $snselected = !empty($suit->support_needs) ? json_decode($suit->support_needs, true) : [];
    foreach ((array)$snselected as $snkey) {
        $snkey = (string)$snkey;
        $supportneeds[] = [
            'label' => get_string_manager()->string_exists('suitview_sn_' . $snkey, 'local_rtocompliance')
                ? get_string('suitview_sn_' . $snkey, 'local_rtocompliance') : $snkey,
            'disclosure' => $snkey === 'disability' ? trim((string)($suit->disability_disclosure ?? '')) : '',
        ];
    }
    $data += [
        'llnlevel' => (string)($suit->req_lln_level ?? ''),
        'llnevidence' => trim((string)($suit->lln_evidence ?? '')),
        'digital' => $levellabel('suitview_dl_', $suit->digital_literacy ?? ''),
        'digitalevidence' => trim((string)($suit->digital_literacy_evidence ?? '')),
        'prior' => $levellabel('suitview_ps_', $suit->prior_skills ?? ''),
        'priorevidence' => trim((string)($suit->prior_skills_evidence ?? '')),
        'gapnote' => trim((string)($suit->course_req_note ?? '')),
        'supportneeds' => $supportneeds,
        'declaration' => $OUTPUT->render_from_template('local_rtocompliance/suitability_declaration', [
            'olclass' => 'rtoc-suit-declaration rtoc-suit-declaration-staff',
            'showsignature' => true,
            'signed' => !empty($suit->declaration_name),
            'signame' => (string)($suit->declaration_name ?? ''),
            'signedat' => !empty($suit->declaration_signed_at) ? userdate((int)$suit->declaration_signed_at) : '',
        ]),
    ];
    if (!empty($suit->trainer_decision)) {
        $traineruser = $suit->trainerid ? core_user::get_user($suit->trainerid) : null;
        $data['decided'] = [
            'decision' => $decisionlabels[$suit->trainer_decision] ?? $suit->trainer_decision,
            'trainer' => $traineruser ? fullname($traineruser) : get_string('suitview_unknowntrainer', 'local_rtocompliance'),
            'declaredat' => !empty($suit->trainer_declared_at) ? userdate((int)$suit->trainer_declared_at) : '',
            'justification' => (string)($suit->trainer_justification ?? ''),
            'advice' => (string)($suit->trainer_advice ?? ''),
        ];
    } else if ($suit->status === 'submitted') {
        $data['showform'] = true;
        $data['formaction'] = (new moodle_url('/local/rtocompliance/suitability_view.php', ['id' => $id]))->out(false);
        $data['sesskey'] = sesskey();
        $data['decisions'] = [];
        foreach ($decisionlabels as $value => $label) {
            $data['decisions'][] = ['value' => $value, 'label' => $label];
        }
    }
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('students', 'local_rtocompliance'), null, null, 'students');
echo local_rtocompliance_page_banner(get_string('students', 'local_rtocompliance'));
echo $OUTPUT->heading(get_string('suitability_view_title', 'local_rtocompliance'), 2);
echo $OUTPUT->render_from_template('local_rtocompliance/suitability_view', $data);
echo $OUTPUT->footer();
