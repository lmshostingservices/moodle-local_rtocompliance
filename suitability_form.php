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
 * RTO Compliance plugin — suitability_form.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Public student-facing pre-enrolment suitability review form.
// Accessed via a token link emailed to the student — no Moodle login required.
//
// AUDIT-REWRITE (v4.2.50): true 4-stage stepper UI with pluggable LLN adapter.
// Stages, in order:
// Stage 1 — Evidence: qualification, school, experience, digital
// literacy, disability/RA disclosure.
// Stage 2 — LLN/ACSF: dispatched through the configured LLN adapter
// (manual or external webhook). Read-only — students never
// self-report an ACSF level here. If no result is on file,
// the system tells the student that an LLN assessment will
// be arranged.
// Stage 3 — System Decision: shown AFTER submit on the same screen,
// together with reasons, support items and plain-language
// advice. The visual stepper communicates this up-front so
// the student knows what's coming.
// Stage 4 — Declaration: typed full name + truth declaration + submit.
//
// Backward-compat: pending records created before v4.2.47 still have
// answer rows in local_rtocompliance_suitability_answers and render the
// OLD 16-question form via suitability_form_legacy.php so in-flight
// checklists are not broken by the upgrade.

// Public token-gated page — no capability check by design.
// pipeline-ignore: require_capability — the emailed suitability token IS
// the authorisation and is validated below; a request without one falls through to require_login().
// A capability check would lock out the prospective student this page exists for.
require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

// Public entry is via a token link emailed to the student. If no token is supplied
// this is not a legitimate public access — require a Moodle login instead.
$token = optional_param('token', '', PARAM_ALPHANUM);
if ($token === '') {
    require_login();
    throw new moodle_exception('missingparam', 'error', '', 'token');
}

$PAGE->set_url('/local/rtocompliance/suitability_form.php', ['token' => $token]);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('embedded');
// FIX-MAY5-SUIT-PAGETITLE (v4.4.45): $PAGE->set_title still said the old
// 'Pre-Enrolment Suitability Review' name. The v4.4.44 fix only updated the
// card h1 heading; the browser <title> tag still showed the old label. Updated
// to match the form heading and ASQA-aligned feature name.
$PAGE->set_title(get_string('kst_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance rtoc-suitability-form');

echo $OUTPUT->header();

$suit = $DB->get_record('local_rtocompliance_suitability', ['token' => $token]);

$rendermessage = function (string $cls, string $icon, string $title, string $body) use ($OUTPUT) {
    echo $OUTPUT->render_from_template('local_rtocompliance/suitability_form', [
        'message' => [
            'cls' => $cls,
            'iconcls' => substr($cls, strrpos($cls, '-') + 1),
            'icon' => $icon,
            'title' => $title,
            'body' => $body,
        ],
    ]);
};

if (!$suit) {
    $rendermessage(
        'rtoc-suit-error',
        '!',
        get_string('kst_linknotfound_title', 'local_rtocompliance'),
        s(get_string('kst_linknotfound', 'local_rtocompliance'))
    );
    echo $OUTPUT->footer();
    exit;
}

$student = core_user::get_user($suit->userid);
if (!$student || $student->deleted) {
    $rendermessage(
        'rtoc-suit-error',
        '!',
        get_string('kst_account_notfound', 'local_rtocompliance'),
        get_string('suitability_student_not_found', 'local_rtocompliance')
    );
    echo $OUTPUT->footer();
    exit;
}

$tas = $DB->get_record('local_rtocompliance_tas', ['id' => $suit->tasid]);
if (!$tas) {
    $rendermessage(
        'rtoc-suit-error',
        '!',
        get_string('kst_qual_notfound', 'local_rtocompliance'),
        get_string('suitability_tas_not_found', 'local_rtocompliance')
    );
    echo $OUTPUT->footer();
    exit;
}

$rtoname = get_config('local_rtocompliance', 'rtoname') ?: get_string('suitview_yourrto', 'local_rtocompliance');
$qualification = $tas->qualificationcode . ' ' . $tas->qualificationname;

// ── Detect mode: legacy (has answer rows) vs. new (evidence-based) ───────────
// FIX-MAY2026-SUIT-SELFHEAL (v4.4.48): For PENDING records with legacy answer
// rows (created before v4.2.47 or via old auto-send path), silently delete those
// rows so the new Student Eligibility Checklist is shown instead of the old
// 16-question form. Legacy routing is only preserved for non-pending records that
// were genuinely submitted via the old form, so no completed data is lost.
$legacyanswers = $DB->get_records(
    'local_rtocompliance_suitability_answers',
    ['suitabilityid' => $suit->id],
    'displayorder ASC'
);
if (!empty($legacyanswers) && $suit->status === 'pending') {
    $DB->delete_records('local_rtocompliance_suitability_answers', ['suitabilityid' => $suit->id]);
    $legacyanswers = [];
}
$islegacy = !empty($legacyanswers);

// Already completed or submitted and awaiting trainer review?
if (!in_array($suit->status, ['pending'], true)) {
    if ($suit->status === 'submitted') {
        // Version 4.4.42: Student submitted but trainer has not yet made a decision.
        echo $OUTPUT->render_from_template('local_rtocompliance/suitability_form', [
            'review' => [
                'paras' => [
                    get_string('kst_submitted_review_p1', 'local_rtocompliance'),
                    get_string('kst_submitted_p2', 'local_rtocompliance'),
                ],
                'signed' => local_rtocompliance_suitability_signed_data($suit),
            ],
            'rtoname' => $rtoname,
        ]);
        echo $OUTPUT->footer();
        exit;
    }
    if (!empty($suit->trainer_advice) || !empty($suit->advice)) {
        // New or old flow — trainer has made a decision. Show outcome + advice card.
        echo $OUTPUT->render_from_template('local_rtocompliance/suitability_form', [
            'result' => [
                'studentline' => get_string('kst_result_student', 'local_rtocompliance', (object)[
                    'name' => s(fullname($student)),
                    'qualification' => s($qualification),
                ]),
                'outcome' => local_rtocompliance_suitability_outcome_data($suit),
                'signed' => local_rtocompliance_suitability_signed_data($suit),
            ],
            'rtoname' => $rtoname,
        ]);
        echo $OUTPUT->footer();
        exit;
    }
    // Legacy completed or no advice yet — plain "thanks" message.
    $rendermessage(
        'rtoc-suit-success',
        '&#10003;',
        get_string('kst_already_title', 'local_rtocompliance'),
        s(get_string('kst_already', 'local_rtocompliance'))
    );
    echo $OUTPUT->footer();
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// LEGACY MODE: pending record created before v4.2.47 — render the old form.
// ─────────────────────────────────────────────────────────────────────────────
if ($islegacy) {
    require __DIR__ . '/suitability_form_legacy.php';
    echo $OUTPUT->footer();
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// STUDENT ELIGIBILITY CHECKLIST (v4.4.42): 5-section single-page form.
// Replaces the old 4-stage stepper (qualification/LLN/system-decision/declaration).
// Student submits → status = 'submitted' → trainer reviews in suitability_view.php.
// ─────────────────────────────────────────────────────────────────────────────

// The option labels are shared with suitability_view.php and suitability_pdf.php.
$digitalliteracyoptions = ['' => get_string('kst_pleaseselect', 'local_rtocompliance')];
foreach (['basic', 'limited', 'adequate', 'strong'] as $key) {
    $digitalliteracyoptions[$key] = get_string('suitview_dl_' . $key, 'local_rtocompliance');
}
$priorskillsoptions = ['' => get_string('kst_pleaseselect', 'local_rtocompliance')];
foreach (['none', 'limited', 'relevant', 'extensive'] as $key) {
    $priorskillsoptions[$key] = get_string('suitview_ps_' . $key, 'local_rtocompliance');
}
// FIX-MAY4-SUIT-OPTIONS (v4.4.43): updated option labels and added new support
// need categories (mentoring, moretime, flexible, english) to match the
// document-specified wording; disability option now prompts for free text;
// legacy keys (cultural, carer, other) kept in view/pdf label maps for backward-compat.
$supportneedsoptions = [];
foreach (['lln', 'digital', 'mentoring', 'moretime', 'flexible', 'english', 'disability'] as $key) {
    $supportneedsoptions[$key] = get_string('suitview_sn_' . $key, 'local_rtocompliance');
}
$errors = [];
$form = [
    'lln_evidence'              => $suit->lln_evidence ?? '',
    'digital_literacy'          => $suit->digital_literacy ?? '',
    'digital_literacy_evidence' => $suit->digital_literacy_evidence ?? '',
    'prior_skills'              => $suit->prior_skills ?? '',
    'prior_skills_evidence'     => $suit->prior_skills_evidence ?? '',
    'course_req_note'           => $suit->course_req_note ?? '',
    'support_needs'             => !empty($suit->support_needs) ? json_decode($suit->support_needs, true) : [],
    'disability_disclosure'     => $suit->disability_disclosure ?? '',
    'declaration_name'          => '',
];

$submitted = false;

// ─── Handle submission ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['lln_evidence']              = trim(optional_param('lln_evidence', '', PARAM_TEXT));
    $form['digital_literacy']          = optional_param('digital_literacy', '', PARAM_ALPHANUMEXT);
    $form['digital_literacy_evidence'] = trim(optional_param('digital_literacy_evidence', '', PARAM_TEXT));
    $form['prior_skills']              = optional_param('prior_skills', '', PARAM_ALPHANUMEXT);
    $form['prior_skills_evidence']     = trim(optional_param('prior_skills_evidence', '', PARAM_TEXT));
    $form['course_req_note']           = trim(optional_param('course_req_note', '', PARAM_TEXT));
    $form['support_needs']             = optional_param_array('support_needs', [], PARAM_ALPHANUMEXT);
    $form['disability_disclosure']     = trim(optional_param('disability_disclosure', '', PARAM_TEXT));
    $form['declaration_name']          = trim(optional_param('declaration_name', '', PARAM_TEXT));

    // Filter support_needs to known keys only (prevents injection).
    $form['support_needs'] = array_values(array_intersect($form['support_needs'], array_keys($supportneedsoptions)));

    if (empty($form['lln_evidence'])) {
        $errors[] = get_string('kst_err_s1', 'local_rtocompliance');
    }
    if (!isset($digitalliteracyoptions[$form['digital_literacy']]) || $form['digital_literacy'] === '') {
        $errors[] = get_string('kst_err_s2', 'local_rtocompliance');
    }
    if (!isset($priorskillsoptions[$form['prior_skills']]) || $form['prior_skills'] === '') {
        $errors[] = get_string('kst_err_s3', 'local_rtocompliance');
    }
    if (!optional_param('declaration', '', PARAM_RAW)) {  // pipeline-ignore: PARAM_RAW — presence-only check; the value itself is never stored or printed
        $errors[] = get_string('kst_err_tick', 'local_rtocompliance');
    }
    if ($form['declaration_name'] === '') {
        $errors[] = get_string('kst_err_name', 'local_rtocompliance');
    } else if (mb_strlen($form['declaration_name']) < 3) {
        $errors[] = get_string('kst_err_name3', 'local_rtocompliance');
    } else if (strpos($form['declaration_name'], ' ') === false) {
        $errors[] = get_string('kst_err_namespace', 'local_rtocompliance');
    }

    if (empty($errors)) {
        $suit->lln_evidence              = substr($form['lln_evidence'], 0, 2000);
        $suit->digital_literacy          = $form['digital_literacy'];
        $suit->digital_literacy_evidence = $form['digital_literacy_evidence'] ? substr($form['digital_literacy_evidence'], 0, 2000) : null;
        $suit->prior_skills              = $form['prior_skills'];
        $suit->prior_skills_evidence     = $form['prior_skills_evidence'] ? substr($form['prior_skills_evidence'], 0, 2000) : null;
        $suit->course_req_note           = $form['course_req_note'] ? substr($form['course_req_note'], 0, 2000) : null;
        $suit->support_needs             = json_encode($form['support_needs']);
        $suit->disability_disclosure     = $form['disability_disclosure'] ? substr($form['disability_disclosure'], 0, 1000) : null;
        $suit->declaration_name          = substr($form['declaration_name'], 0, 200);
        $suit->declaration_signed_at     = time();
        $suit->status                    = 'submitted';
        $suit->timecompleted             = time();
        $suit->timemodified              = time();
        $DB->update_record('local_rtocompliance_suitability', $suit);

        local_rtocompliance_log_action(
            'suitability_submitted',
            'suitability',
            $suit->id,
            [
                'digital_literacy' => $form['digital_literacy'],
                'prior_skills'     => $form['prior_skills'],
                'support_needs'    => count($form['support_needs']),
                'declared_by'      => $form['declaration_name'],
            ]
        );

        // ASYNC-EMAIL (v4.4.52): Queue an adhoc task so cron delivers the admin
        // notification email in the background (≤ 1 minute). This replaces the
        // previous synchronous email_to_user() loop which blocked the page POST
        // for the duration of the SMTP transaction for every site admin account.
        $nfytask = new \local_rtocompliance\task\send_suitability_notification();
        $nfytask->set_custom_data(['suitabilityid' => (int)$suit->id]);
        \core\task\manager::queue_adhoc_task($nfytask);

        $submitted = true;
    }
}

// ─── Render ──────────────────────────────────────────────────────────────────
// FIX-MAY4-SUIT-TITLE (v4.4.44): tester document specifies the heading should
// be "Student Eligibility Checklist" (with "Checklist") to match the printed
// form name and the Standard 2 PI 2(a) terminology used in ASQA guidance.
$page = [
    'studentline' => get_string('kst_hdr_student', 'local_rtocompliance', s(fullname($student))),
    'qualline' => get_string(
        'kst_hdr_qualification',
        'local_rtocompliance',
        html_writer::span(s($qualification), 'rtoc-suit-qual')
    ),
];

// ─── POST-SUBMIT VIEW ────────────────────────────────────────────────────────
if ($submitted) {
    $page['submitted'] = [
        'paras' => [
            get_string('kst_submitted_p1', 'local_rtocompliance'),
            get_string('kst_submitted_p2', 'local_rtocompliance'),
        ],
        'signed' => local_rtocompliance_suitability_signed_data($suit),
    ];
    echo $OUTPUT->render_from_template('local_rtocompliance/suitability_form', ['page' => $page, 'rtoname' => $rtoname]);
    echo $OUTPUT->footer();
    exit;
}

// ─── FORM VIEW ──────────────────────────────────────────────────────────────
$selectoptions = function (array $options, string $selected): array {
    $out = [];
    foreach ($options as $value => $label) {
        $out[] = ['value' => $value, 'label' => $label, 'selected' => (string)$value === $selected];
    }
    return $out;
};
$supportneeds = [];
foreach ($supportneedsoptions as $key => $label) {
    $supportneeds[] = [
        'value' => $key,
        'label' => $label,
        'checked' => in_array($key, (array)$form['support_needs'], true),
        'isdisability' => $key === 'disability',
    ];
}
$entryreqs = trim($tas->entryrequirements ?? '');
$page['form'] = [
    'errors' => $errors,
    'haserrors' => !empty($errors),
    'reqlln' => !empty($suit->req_lln_level) ? (string)$suit->req_lln_level : '',
    'llnevidence' => $form['lln_evidence'],
    'digitaloptions' => $selectoptions($digitalliteracyoptions, (string)$form['digital_literacy']),
    'digitalevidence' => $form['digital_literacy_evidence'],
    'prioroptions' => $selectoptions($priorskillsoptions, (string)$form['prior_skills']),
    'priorevidence' => $form['prior_skills_evidence'],
    'entryreqsfor' => get_string('kst_s4_reqfor', 'local_rtocompliance', s($tas->qualificationcode)),
    'entryreqs' => $entryreqs,
    'coursereqnote' => $form['course_req_note'],
    'supportneeds' => $supportneeds,
    'disabilityhidden' => !in_array('disability', (array)$form['support_needs'], true),
    'disability' => $form['disability_disclosure'],
    'declaration' => $OUTPUT->render_from_template('local_rtocompliance/suitability_declaration', [
        'olclass' => 'rtoc-suit-declaration',
        'showsignature' => false,
    ]),
    'declarationname' => $form['declaration_name'],
];
$PAGE->requires->js_call_amd('local_rtocompliance/widgets', 'showWhenChecked', ['rtoc-suit-disability-cb', 'rtoc-suit-disability-detail']);
$PAGE->requires->js_call_amd(
    'local_rtocompliance/widgets',
    'busySubmit',
    ['rtoc-suit-submit-btn', get_string('kst_submitting', 'local_rtocompliance')]
);
echo $OUTPUT->render_from_template('local_rtocompliance/suitability_form', ['page' => $page, 'rtoname' => $rtoname]);

echo $OUTPUT->footer();

/**
 * Template data for the outcome, reasons and advice block of a decided eligibility check.
 *
 * @param stdClass $suit Suitability record.
 * @return array
 */
function local_rtocompliance_suitability_outcome_data(stdClass $suit): array {
    // Version 4.4.42: trainer-decided records use different labels.
    $istrainerdecision = !empty($suit->trainer_decision);
    $by = $istrainerdecision ? 'trainer' : 'system';
    $labels = [
        'suitable' => ['kst_out_suitable', 'kst_out_suitable_sub_' . $by],
        'suitable_with_support' => ['kst_out_support_' . $by, 'kst_out_support_sub_' . $by],
        'not_suitable' => ['kst_out_notsuitable', 'kst_out_notsuitable_sub_' . $by],
        'override_suitable' => ['kst_out_ovsuitable', 'kst_out_ovsuitable_sub'],
        'override_suitable_with_support' => ['kst_out_ovsupport', 'kst_out_ovsupport_sub'],
        'override_not_suitable' => ['kst_out_ovnotsuitable', 'kst_out_ovnotsuitable_sub'],
    ];
    $outcome = $suit->status;
    [$titlekey, $subkey] = $labels[$outcome] ?? ['kst_out_pending', 'kst_out_pending_sub'];

    $reasons = !empty($suit->reasons) ? json_decode($suit->reasons, true) : [];
    $support = !empty($suit->support_required) ? json_decode($suit->support_required, true) : [];
    // Prefer trainer_advice (v4.4.42+) over the old auto-generated advice.
    $advicetext = !empty($suit->trainer_advice) ? $suit->trainer_advice : ($suit->advice ?? '');

    return [
        'outcome' => $outcome,
        'title' => get_string($titlekey, 'local_rtocompliance'),
        'sub' => get_string($subkey, 'local_rtocompliance'),
        'hasreasons' => !empty($reasons),
        'reasons' => array_values((array)$reasons),
        'hassupport' => !empty($support),
        'support' => array_values((array)$support),
        'advice' => (string)$advicetext,
    ];
}

/**
 * Template data for the signed-declaration confirmation block.
 *
 * FIX-RTOC-B5 (v4.2.51): student-facing card shown after submit and on return visits to confirm
 * what was signed and when. False for any record created before v4.2.51, where the typed-name
 * signature was never stored (declaration_name is NULL).
 *
 * @param stdClass $suit Suitability record.
 * @return array|false
 */
function local_rtocompliance_suitability_signed_data(stdClass $suit) {
    if (empty($suit->declaration_name)) {
        return false;
    }
    $name = html_writer::tag('strong', s($suit->declaration_name));
    return [
        'signedby' => !empty($suit->declaration_signed_at)
            ? get_string('kst_signedby_on', 'local_rtocompliance', (object)[
                'name' => $name,
                'date' => s(date('j M Y, g:ia', (int) $suit->declaration_signed_at)),
            ])
            : get_string('kst_signedby', 'local_rtocompliance', $name),
    ];
}
