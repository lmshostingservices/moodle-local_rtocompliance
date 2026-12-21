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
 * RTO Compliance plugin — student_profile.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

use local_rtocompliance\form\student_profile_form;
use local_rtocompliance\avetmiss_codes;
use local_rtocompliance\audit_logger;

// Debug mode - set to true to enable diagnostic output
$debug = optional_param('debug', 0, PARAM_INT);

$userid = required_param('userid', PARAM_INT);
$returnurl = optional_param('returnurl', '', PARAM_LOCALURL);

require_login();

// Allow users to edit their own profile OR require viewall for editing others
$isownprofile = ($userid == $USER->id);
$context = context_system::instance();

if ($debug) {
    debugging("student_profile.php DEBUG: userid=$userid, USER->id={$USER->id}, isownprofile=" . ($isownprofile ? 'true' : 'false'), DEBUG_DEVELOPER);
}

if ($isownprofile) {
    // User editing their own profile - always allowed for authenticated users
    if ($debug) {
        debugging("student_profile.php DEBUG: User editing own profile - allowed", DEBUG_DEVELOPER);
    }
} else {
    // Admin editing another user's profile - require viewall OR manage capability
    $hasviewall = has_capability('local/rtocompliance:viewall', $context);
    $hasmanage = has_capability('local/rtocompliance:manage', $context);

    if (!$hasviewall && !$hasmanage) {
        if ($debug) {
            debugging("student_profile.php DEBUG: User lacks viewall/manage capability for userid=$userid", DEBUG_DEVELOPER);
        }
        throw new moodle_exception('nopermissions', 'error', '', get_string('rtocompliance:viewall', 'local_rtocompliance'));
    }
}

$user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
$caneditidentity = has_capability('local/rtocompliance:manage', $context);

$requiresavetmiss = local_rtocompliance_user_requires_avetmiss($userid);
$nrcourses = local_rtocompliance_get_user_nationally_recognised_courses($userid);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/rtocompliance/student_profile.php', ['userid' => $userid]));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('studentprofile', 'local_rtocompliance') . ': ' . fullname($user));
$PAGE->set_heading(get_string('studentprofile', 'local_rtocompliance'));

$PAGE->navbar->add(get_string('pluginname', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/index.php'));
$PAGE->navbar->add(get_string('students', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/students.php'));
$PAGE->navbar->add(fullname($user));

$student = $DB->get_record('local_rtocompliance_students', ['userid' => $userid]);

if (!$student) {
    $student = new stdClass();
    $student->id = 0;
    $student->userid = $userid;
    $student->indigenousstatus = '@';
    $student->countryofbirth = '1101';
    $student->languageathome = '1201';
    $student->englishproficiency = '@';
    $student->disabilityflag = 'N';
    $student->highestschoollevel = '@@';
    $student->atschoolflag = 'N';
    $student->labourforcestatus = '@@';
    $student->studyreason = '@@';
    $student->prioreducationflag = '@';
    $student->surveycontactstatus = 'N';
    $student->profilecomplete = 0;
    $student->usiverified = 0;
    $student->timecreated = 0;
    $student->timemodified = 0;
}

// Missing/blank local names are presented with the Moodle name as a staff-editable
// starting point. Nothing is written unless staff save this RTO profile.
if ($caneditidentity) {
    if (trim((string)($student->firstname ?? '')) === '') {
        $student->firstname = $user->firstname;
    }
    if (trim((string)($student->lastname ?? '')) === '') {
        $student->lastname = $user->lastname;
    }
}

// USI-EXEMPTION (v6.3.19) ---------------------------------------------------
// The USI Registrar exempts a student who completes all of their study outside
// Australia from holding a USI. Before this release the certificate gate refused
// every student without a verified USI and offered no exemption pathway, which
// blocked lawful issuance for offshore international students. The exemption is a
// deliberate, attributed act, so it is handled as its own posted action rather
// than as a checkbox buried in the AVETMISS form.
$usiexemptaction = optional_param('usiexemptaction', '', PARAM_ALPHA);
if ($usiexemptaction !== '' && confirm_sesskey()) {
    if (!has_capability('local/rtocompliance:manage', $context)) {
        throw new moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('sp_err_exemptcap', 'local_rtocompliance')
        );
    }
    if (empty($student->id)) {
        throw new moodle_exception(
            'invalidrecord',
            'error',
            '',
            get_string('sp_err_exemptsave', 'local_rtocompliance')
        );
    }
    $upd = new stdClass();
    $upd->id = $student->id;
    if ($usiexemptaction === 'grant') {
        $reason = trim(optional_param('usiexemptreason', '', PARAM_TEXT));
        if ($reason === '') {
            $reason = get_string('sp_exempt_defaultreason', 'local_rtocompliance');
        }
        // v6.6 Store the code the export has to lodge. Anything other than the two the
        // standard defines falls back to the offshore code, which is the only ground the
        // interface has ever described and the one the default reason text states.
        $code = strtoupper(trim(optional_param('usiexemptcode', 'INTOFF', PARAM_ALPHA)));
        if (!in_array($code, ['INTOFF', 'INDIV'], true)) {
            $code = 'INTOFF';
        }
        $upd->usiexempt       = 1;
        $upd->usiexemptcode   = $code;
        $upd->usiexemptreason = core_text::substr($reason, 0, 255);
        $upd->usiexemptby     = $USER->id;
        $upd->usiexemptdate   = time();
        $exemptmsg = get_string('sp_exempt_recorded', 'local_rtocompliance');
    } else {
        $upd->usiexempt       = 0;
        $upd->usiexemptcode   = null;
        $upd->usiexemptreason = null;
        $upd->usiexemptby     = null;
        $upd->usiexemptdate   = null;
        $exemptmsg = get_string('sp_exempt_removed', 'local_rtocompliance');
    }
    $upd->timemodified = time();
    $DB->update_record('local_rtocompliance_students', $upd);
    audit_logger::log_update(
        audit_logger::ENTITY_STUDENT,
        (int) $student->id,
        ($usiexemptaction === 'grant'
            ? 'USI exemption granted for user ' . $userid . ': ' . $upd->usiexemptreason
            : 'USI exemption removed for user ' . $userid),
        ['usiexempt' => (int)($student->usiexempt ?? 0),
         'usiexemptreason' => (string)($student->usiexemptreason ?? '')],
        ['usiexempt' => (int) $upd->usiexempt,
         'usiexemptreason' => (string) ($upd->usiexemptreason ?? '')]
    );
    redirect(
        new moodle_url('/local/rtocompliance/student_profile.php', ['userid' => $userid]),
        $exemptmsg,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$form = new student_profile_form(null, [
    'student' => $student,
    'caneditidentity' => $caneditidentity,
]);
$form->set_data($student);

if ($form->is_cancelled()) {
    if ($returnurl) {
        redirect(new moodle_url($returnurl));
    } else {
        redirect(new moodle_url('/local/rtocompliance/students.php'));
    }
} else if ($data = $form->get_submitted_data_with_disability_types()) {
    // WRITE-AUTH (v5.9.415): viewing another student's profile only requires the
    // read capability (viewall), but SAVING must require the write capability
    // (manage) — otherwise a read-only auditor with viewall could edit student
    // records. Editing your own profile stays allowed. (Moodle's form sesskey
    // already guards CSRF; this guards authorization.)
    if (!$isownprofile && !has_capability('local/rtocompliance:manage', $context)) {
        throw new moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('sp_err_editcap', 'local_rtocompliance')
        );
    }
    $now = time();
    $iscreate = empty($student->id);

    // Only include valid database columns - remove form-only fields
    $validcolumns = [
        // USI-VERIFY-PRESERVE-FIX (v5.9.304): usiverified and usiverifieddate are set
        // explicitly below based on whether the USI changed — never from form POST data.
        'id', 'userid', 'clientid', 'usi',
        'dateofbirth', 'sex', 'indigenousstatus',
        'countryofbirth', 'languageathome', 'englishproficiency', 'disabilityflag',
        'disabilitytypes', 'buildingname', 'unitno', 'streetno', 'streetname',
        'suburb', 'postcode', 'statecode', 'highestschoollevel', 'yearschoolcompleted',
        'priorachevement1', 'priorachevement2', 'priorachevement3', 'priorachevement4',
        'atschoolflag', 'labourforcestatus', 'studyreason', 'prioreducationflag',
        'surveycontactstatus', 'surveycontactemail', 'surveycontactphone',
        'qldlui', 'viccohortid', 'nswsmartskilled', 'waraptid', 'schooltype',
        'profilecomplete', 'validationerrors', 'timecreated', 'timemodified',
        // SCHOOLTYPE-VALIDCOLUMNS-FIX (v5.9.299): schooltype is a DB column shown in the form
        // but was missing from $validcolumns, so it was silently dropped on every admin save.
    ];
    // RTO profile names are editable only by staff with the manage capability.
    // Do not accept crafted name fields from a learner's self-profile request.
    if ($caneditidentity) {
        $validcolumns[] = 'firstname';
        $validcolumns[] = 'lastname';
    }
    $cleandata = new stdClass();
    foreach ($validcolumns as $col) {
        if (isset($data->$col)) {
            $cleandata->$col = $data->$col;
        }
    }
    $data = $cleandata;
    if ($caneditidentity) {
        $data->firstname = trim((string)($data->firstname ?? ''));
        $data->lastname = trim((string)($data->lastname ?? ''));
    }

    $olddata = $iscreate ? null : [
        'usi' => $student->usi ?? '',
        'dateofbirth' => $student->dateofbirth ?? '',
        'sex' => $student->sex ?? '@',
        'indigenousstatus' => $student->indigenousstatus ?? '@',
        'countryofbirth' => $student->countryofbirth ?? '',
        'languageathome' => $student->languageathome ?? '',
        'suburb' => $student->suburb ?? '',
        'postcode' => $student->postcode ?? '',
        'statecode' => $student->statecode ?? '',
        'profilecomplete' => $student->profilecomplete ?? 0,
    ];
    if ($caneditidentity && !$iscreate) {
        $olddata['firstname'] = $student->firstname ?? '';
        $olddata['lastname'] = $student->lastname ?? '';
    }

    $validationerrors = local_rtocompliance_validate_student_profile($data, !empty($student->usiexempt));
    $data->validationerrors = !empty($validationerrors) ? json_encode($validationerrors) : null;
    $data->timemodified = $now;

    // Ensure required default values for NOT NULL fields
    if (empty($data->indigenousstatus)) {
        $data->indigenousstatus = '@';
    }
    if (empty($data->countryofbirth)) {
        $data->countryofbirth = '1101';
    }
    if (empty($data->languageathome)) {
        $data->languageathome = '1201';
    }
    if (empty($data->englishproficiency)) {
        $data->englishproficiency = '@';
    }
    if (empty($data->disabilityflag)) {
        $data->disabilityflag = 'N';
    }
    if (empty($data->highestschoollevel)) {
        $data->highestschoollevel = '@@';
    }
    if (empty($data->atschoolflag)) {
        $data->atschoolflag = 'N';
    }
    if (empty($data->labourforcestatus)) {
        $data->labourforcestatus = '@@';
    }
    if (empty($data->studyreason)) {
        $data->studyreason = '@@';
    }
    if (empty($data->prioreducationflag)) {
        $data->prioreducationflag = '@';
    }
    if (empty($data->surveycontactstatus)) {
        $data->surveycontactstatus = 'N';
    }

    // SHARED-DEFINITION (v6.3.0): profilecomplete is computed by
    // local_rtocompliance_calculate_profilecomplete() — the same function the student
    // self-service form uses — so staff saves and student saves can never disagree
    // about whether a profile is complete.
    //
    // It is deliberately calculated HERE, after the NOT NULL sentinel defaults above
    // have been applied, so the flag describes the row as it is actually written to
    // the database. Calculating it earlier made a saved row look incomplete purely
    // because a blank field had not yet been defaulted.
    $data->profilecomplete = local_rtocompliance_calculate_profilecomplete($data);

    // DEPENDENT-FIELD-CLEAR-FIX (v5.9.306): Moodle's hideIf is client-side JS only.
    // A hidden form field still submits its cached value, so when an admin toggles a
    // parent flag (e.g. atschoolflag Y→N) the dependent child field silently persists
    // in the DB with a stale value. Since nat_generator.php always reads these fields,
    // stale values corrupt NAT files. Clear them server-side when the parent is off.
    //
    // schooltype → only valid when atschoolflag='Y' (school-based student).
    // NAT00120 maps schooltype (GOV→10/CAT→20/IND→30) at pos 110-111; a stale GOV
    // on a non-school student emits '10' there for every enrolment.
    if (($data->atschoolflag ?? 'N') !== 'Y') {
        $data->schooltype = null;
    }
    // Disabilitytypes → only valid when disabilityflag='Y'.
    // NAT00090 guards on disabilityflag='Y', so stale types don't corrupt the current
    // export — but if the flag is ever toggled back to 'Y', old types re-surface.
    if (($data->disabilityflag ?? 'N') !== 'Y') {
        $data->disabilitytypes = null;
    }
    // Surveycontactemail / surveycontactphone → only valid when status is 'A' (agrees)
    // or 'E' (valid excuse). Status 'N'/'M' means no contact requested; NAT00085
    // always exports these fields, so they should be blank for non-consenting students.
    if (in_array($data->surveycontactstatus ?? 'N', ['N', 'M'], true)) {
        $data->surveycontactemail = null;
        $data->surveycontactphone = null;
    }

    // USI-VERIFY-PRESERVE-FIX (v5.9.304): the form has no usiverified input, so
    // the old `if (!isset) → 0` path was ALWAYS firing, silently resetting every
    // verified student back to usiverified=0 the moment an admin clicked Save Profile.
    // Rule: if the USI value itself is unchanged, preserve the existing verification
    // status and date from the DB row captured in $student above.
    // If the admin entered a different USI, reset to 0 — the new code is unverified.
    // On new student create, always start unverified.
    if ($iscreate) {
        $data->usiverified    = 0;
        $data->usiverifieddate = null;
    } else {
        $usichanged = trim((string)($data->usi ?? '')) !== trim((string)($student->usi ?? ''));
        if ($usichanged) {
            // New USI entered — strip old verification.
            $data->usiverified    = 0;
            $data->usiverifieddate = null;
        } else {
            // USI unchanged — preserve whatever the registry verified.
            $data->usiverified    = (int)($student->usiverified ?? 0);
            $data->usiverifieddate = $student->usiverifieddate ?? null;
        }
    }

    // v6.4.8 DOB-TIMEZONE-DRIFT: date_selector encodes the chosen day as midnight in
    // the user's timezone, but the NAT export renders dates in Australia/Sydney, so a
    // user in any other zone had their date of birth lodged a day out. Snap it to
    // midday in the export timezone, keeping the calendar day the user actually picked.
    if (isset($data->dateofbirth)) {
        $data->dateofbirth = local_rtocompliance_normalise_dateonly($data->dateofbirth);
    }

    if (!$iscreate) {
        $DB->update_record('local_rtocompliance_students', $data);
        $message = get_string('profileupdated', 'local_rtocompliance');
    } else {
        // Remove id=0 for new record (auto-generated)
        unset($data->id);
        $data->timecreated = $now;
        $data->id = $DB->insert_record('local_rtocompliance_students', $data);
        $message = get_string('profilecreated', 'local_rtocompliance');
    }

    $newdata = [
        'usi' => $data->usi ?? '',
        'dateofbirth' => $data->dateofbirth ?? '',
        'sex' => $data->sex ?? '@',
        'indigenousstatus' => $data->indigenousstatus ?? '@',
        'countryofbirth' => $data->countryofbirth ?? '',
        'languageathome' => $data->languageathome ?? '',
        'suburb' => $data->suburb ?? '',
        'postcode' => $data->postcode ?? '',
        'statecode' => $data->statecode ?? '',
        'profilecomplete' => $data->profilecomplete,
    ];
    if ($caneditidentity) {
        $newdata['firstname'] = $data->firstname ?? '';
        $newdata['lastname'] = $data->lastname ?? '';
    }

    if ($iscreate) {
        audit_logger::log_create(
            audit_logger::ENTITY_STUDENT,
            $data->id,
            'Student profile created: User ID ' . $userid . ', USI: ' . ($data->usi ?? 'N/A'),
            $newdata
        );
    } else {
        audit_logger::log_update(
            audit_logger::ENTITY_STUDENT,
            $data->id,
            'Student profile updated: User ID ' . $userid . ', USI: ' . ($data->usi ?? 'N/A'),
            $olddata,
            $newdata
        );
    }

    // Auto-verify USI immediately if USI + DOB are both present and verification is enabled.
    // Non-fatal — profile is saved regardless of whether verification succeeds.
    if (
        !empty($data->usi) && !empty($data->dateofbirth)
        && get_config('local_rtocompliance', 'usi_verification_enabled')
    ) {
        try {
            $usiservice = new \local_rtocompliance\usi\usi_verification_service();
            $vstatus = $usiservice->is_service_available();
            if ($vstatus['available']) {
                $vresult = $usiservice->verify_student_usi($data->id);
                if (!empty($vresult['success'])) {
                    $message .= ' ' . get_string('usi_auto_verified', 'local_rtocompliance');
                } else if (!empty($vresult['confirmation_required'])) {
                    $message .= ' ' . get_string('usi_auto_name_mismatch', 'local_rtocompliance');
                }
            }
        } catch (\Throwable $e) {
            debugging('USI auto-verify on save failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    if ($returnurl) {
        redirect(new moodle_url($returnurl), $message, null, \core\output\notification::NOTIFY_SUCCESS);
    } else {
        redirect(new moodle_url('/local/rtocompliance/students.php'), $message, null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

function local_rtocompliance_validate_student_profile($data, $usiexempt = false) {
    $errors = [];

    if (empty($data->usi)) {
        // USI-EXEMPTION (v6.3.19): a student recorded as exempt from the USI requirement
        // (e.g. an offshore international student who completed all study outside
        // Australia) is not incomplete for want of a USI.
        if (empty($usiexempt)) {
            $errors[] = ['field' => 'usi', 'message' => get_string('error_usi_required', 'local_rtocompliance')];
        }
    } else {
        $result = avetmiss_codes::validate_usi($data->usi);
        if (!$result['valid']) {
            $errors[] = ['field' => 'usi', 'message' => $result['error']];
        }
    }

    if (empty($data->dateofbirth)) {
        $errors[] = ['field' => 'dateofbirth', 'message' => get_string('error_dob_required', 'local_rtocompliance')];
    }

    if (empty($data->sex) || $data->sex === '@') {
        $errors[] = ['field' => 'sex', 'message' => get_string('error_sex_required', 'local_rtocompliance')];
    }

    if (empty($data->postcode)) {
        $errors[] = ['field' => 'postcode', 'message' => get_string('error_postcode_required', 'local_rtocompliance')];
    }

    if (empty($data->statecode)) {
        $errors[] = ['field' => 'statecode', 'message' => get_string('error_state_required', 'local_rtocompliance')];
    }

    if (empty($data->suburb)) {
        $errors[] = ['field' => 'suburb', 'message' => get_string('error_suburb_required', 'local_rtocompliance')];
    }

    // PROFILECOMPLETE-ALIGN-FIX (v5.9.299): admin validate_student_profile() was checking only
    // 6 fields while my_profile.php (student self-service) checked 11. A profile marked
    // "complete" by admin would flip back to "incomplete" as soon as the student saved it,
    // because the 5 extra AVETMISS-required fields weren't in the admin validation.
    // Align both paths to the same 11-field AVETMISS definition.
    if (empty($data->indigenousstatus) || $data->indigenousstatus === '@' || $data->indigenousstatus === '@@') {
        $errors[] = ['field' => 'indigenousstatus', 'message' => get_string('error_indigenous_required', 'local_rtocompliance')];
    }

    if (empty($data->countryofbirth)) {
        $errors[] = ['field' => 'countryofbirth', 'message' => get_string('error_countryofbirth_required', 'local_rtocompliance')];
    }

    if (empty($data->languageathome)) {
        $errors[] = ['field' => 'languageathome', 'message' => get_string('error_languageathome_required', 'local_rtocompliance')];
    }

    // SENTINEL-FIX (v5.9.306): labourforcestatus and highestschoollevel use '@@'
    // (double-@) as their AVETMISS "not stated" sentinel, NOT single '@'.
    // The previous checks tested for '@' only, which never matched — so a student
    // with the factory defaults ('@@' for both) passed admin validation and was
    // marked profilecomplete=1. When the student then saved via my_profile.php
    // (which correctly checks for '@@'), the profile flipped back to incomplete.
    // Fix: test for '@@' as the primary not-stated value; also accept '@' so we
    // are robust to any corrupted single-@ values already in the DB.
    if (empty($data->labourforcestatus) || $data->labourforcestatus === '@@' || $data->labourforcestatus === '@') {
        $errors[] = ['field' => 'labourforcestatus', 'message' => get_string('error_labourforcestatus_required', 'local_rtocompliance')];
    }

    if (empty($data->highestschoollevel) || $data->highestschoollevel === '@@' || $data->highestschoollevel === '@') {
        $errors[] = ['field' => 'highestschoollevel', 'message' => get_string('error_highestschoollevel_required', 'local_rtocompliance')];
    }

    return $errors;
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('studentprofile', 'local_rtocompliance'), get_string('students', 'local_rtocompliance'), '/local/rtocompliance/students.php', 'students');
echo local_rtocompliance_page_banner(get_string('studentprofile', 'local_rtocompliance'));

if ($caneditidentity) {
    $namecomparison = \local_rtocompliance\local\student_name_comparison::compare_records($student, $user);
    if ($namecomparison['mismatch']) {
        $moodlename = trim($namecomparison['moodle_firstname'] . ' ' . $namecomparison['moodle_lastname']);
        $rtoname = trim($namecomparison['rto_firstname'] . ' ' . $namecomparison['rto_lastname']);
        $blank = get_string('unm_blank', 'local_rtocompliance');
        echo $OUTPUT->notification(
            $OUTPUT->render_from_template('local_rtocompliance/student_profile_namewarning', [
                'moodlename' => $moodlename === '' ? $blank : $moodlename,
                'rtoname' => $rtoname === '' ? $blank : $rtoname,
            ]),
            \core\output\notification::NOTIFY_WARNING
        );
    }
}

$studentinfo = new stdClass();
$studentinfo->fullname = fullname($user);
$studentinfo->email = $user->email;
$studentinfo->profilecomplete = !empty($student->id) && $student->profilecomplete;
$studentinfo->validationerrors = [];

if (!empty($student->validationerrors)) {
    $studentinfo->validationerrors = json_decode($student->validationerrors, true) ?: [];
}

echo $OUTPUT->heading(fullname($user), 3);

if (!empty($nrcourses)) {
    $nrlist = [];
    foreach ($nrcourses as $nrcourse) {
        $nrlist[] = [
            'name' => format_string($nrcourse->fullname),
            'code' => !empty($nrcourse->qualificationcode) ? (string) $nrcourse->qualificationcode : '',
        ];
    }
    echo $OUTPUT->notification(
        $OUTPUT->render_from_template('local_rtocompliance/student_profile_nrcourses', ['courses' => $nrlist]),
        \core\output\notification::NOTIFY_INFO
    );
} else {
    echo $OUTPUT->notification(
        get_string('no_avetmiss_required', 'local_rtocompliance'),
        \core\output\notification::NOTIFY_INFO
    );
}

if (!empty($studentinfo->validationerrors)) {
    echo $OUTPUT->notification(
        $OUTPUT->render_from_template('local_rtocompliance/student_profile_errors', [
            'errors' => array_values(array_column($studentinfo->validationerrors, 'message')),
        ]),
        \core\output\notification::NOTIFY_WARNING
    );
} else if ($studentinfo->profilecomplete) {
    echo $OUTPUT->notification(
        get_string('profilecomplete_msg', 'local_rtocompliance'),
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ============================================================================
// WORLD-CLASS READ-ONLY STUDENT SUMMARY
// Rendered ABOVE the edit form so admins see the full profile, results and
// certificates at a glance on load. All DB reads are guarded for the
// new-profile case ($student->id === 0). Coded AVETMISS fields are rendered as
// human labels via \local_rtocompliance\avetmiss_codes. Markup lives in
// templates/student_profile_summary.mustache.
// ============================================================================

$isnewprofile = empty($student->id);
$notstated = get_string('sp_notstated', 'local_rtocompliance');

// --- Human-label helper for coded AVETMISS fields --------------------------
// Placeholder values (@, @@, @@@@, blank) render as a muted "Not stated".
$avlabel = function ($value, array $map) use ($notstated): array {
    $v = trim((string)($value ?? ''));
    if ($v === '' || $v === '@' || $v === '@@' || $v === '@@@@') {
        return ['text' => $notstated, 'muted' => true];
    }
    if (isset($map[$v])) {
        return ['text' => $map[$v], 'muted' => false];
    }
    return ['text' => $v, 'muted' => false];
};

// --- Load code maps once ---------------------------------------------------
$mapsex      = avetmiss_codes::get_sex_codes();
$mapindig    = avetmiss_codes::get_indigenous_status_codes();
$maplang     = avetmiss_codes::get_language_codes();
$mapcountry  = avetmiss_codes::get_country_codes();
$maplabour   = avetmiss_codes::get_labour_force_status_codes();
$mapschool   = avetmiss_codes::get_school_level_codes();
$mapstate    = avetmiss_codes::get_state_codes();
$mapdisab    = avetmiss_codes::get_disability_codes();
$mapatschool = avetmiss_codes::get_at_school_flag_codes();
$mapprioredu = avetmiss_codes::get_prior_education_flag_codes();

$sum = ['isnew' => $isnewprofile];

// --- HEADER (a) ------------------------------------------------------------
$initials = strtoupper(
    mb_substr(trim((string)($user->firstname ?? '')), 0, 1)
    . mb_substr(trim((string)($user->lastname ?? '')), 0, 1)
);
if ($initials === '') {
    $initials = '?';
}

$usi       = trim((string)($student->usi ?? ''));
$usiverified = (int)($student->usiverified ?? 0);
$usiexempt = !empty($student->usiexempt);
if ($usiexempt && ($usi === '' || $usiverified !== 1)) {
    // USI-EXEMPTION (v6.3.19).
    $usipill = ['cls' => 'blue', 'text' => get_string('sp_pill_usiexempt', 'local_rtocompliance')];
} else if ($usi === '') {
    $usipill = ['cls' => 'grey', 'text' => get_string('usi_s_status_nousi', 'local_rtocompliance')];
} else if ($usiverified === 1) {
    $usipill = ['cls' => 'green', 'text' => !empty($student->usiverifieddate)
        ? get_string(
            'sp_pill_usiverified_on',
            'local_rtocompliance',
            userdate($student->usiverifieddate, get_string('strftimedate', 'langconfig'))
        )
        : get_string('sp_pill_usiverified', 'local_rtocompliance')];
} else {
    $usipill = ['cls' => 'amber', 'text' => get_string('sp_pill_usinotverified', 'local_rtocompliance')];
}

// Completeness pill computed from already-available validation data.
$missingmessages = array_values(array_column($studentinfo->validationerrors, 'message'));
if ($isnewprofile) {
    $completepill = ['cls' => 'grey', 'text' => get_string('sp_pill_new', 'local_rtocompliance')];
} else if (!empty($student->profilecomplete) && empty($missingmessages)) {
    $completepill = ['cls' => 'green', 'text' => get_string('sp_pill_complete', 'local_rtocompliance')];
} else {
    $n = count($missingmessages);
    $completepill = ['cls' => 'amber', 'text' => $n > 0
        ? get_string($n === 1 ? 'sp_pill_missing1' : 'sp_pill_missingn', 'local_rtocompliance', $n)
        : get_string('sp_pill_incomplete', 'local_rtocompliance')];
}
$clientid = trim((string)($student->clientid ?? ''));
$sum['hero'] = [
    'initials' => $initials,
    'name' => fullname($user),
    'username' => (string) $user->username,
    'clientid' => $clientid,
    'usi' => $usi,
    'email' => (string) $user->email,
    'pills' => [$usipill, $completepill],
];
// If incomplete, list the missing-field messages inline so gaps are visible on load.
$sum['missing'] = (!$isnewprofile && !empty($missingmessages)) ? $missingmessages : [];
$sum['hasmissing'] = !empty($sum['missing']);

// --- USI EXEMPTION (v6.3.19) ----------------------------------------------
// Shown only when it is relevant: the student is already exempt, or they have no
// verified USI and so are currently blocked from certificate issuance.
$sum['exemption'] = false;
if (!$isnewprofile && ($usiexempt || $usi === '' || $usiverified !== 1)) {
    $ex = [
        'exempt' => $usiexempt,
        'canexempt' => has_capability('local/rtocompliance:manage', $context),
        'sesskey' => sesskey(),
        'userid' => (int) $userid,
        'defaultreason' => get_string('sp_exempt_defaultreason', 'local_rtocompliance'),
    ];
    if ($usiexempt) {
        $byname = '';
        if (!empty($student->usiexemptby)) {
            $byuser = $DB->get_record('user', ['id' => $student->usiexemptby], '*', IGNORE_MISSING);
            $byname = $byuser ? fullname($byuser) : get_string('sp_usern', 'local_rtocompliance', (int) $student->usiexemptby);
        }
        $ex['reason'] = trim((string)($student->usiexemptreason ?? ''));
        $ex['byname'] = $byname;
        $ex['date'] = !empty($student->usiexemptdate)
            ? userdate($student->usiexemptdate, get_string('strftimedatetime', 'langconfig')) : '';
    }
    $sum['exemption'] = $ex;
}

// --- PRE-ENROLMENT READINESS (v5.9.423) -----------------------------------
// Consolidated view of the four ASQA pre-enrolment gates for this student. Read-only.
$sum['readiness'] = false;
if (!$isnewprofile && function_exists('local_rtocompliance_preenrolment_readiness')) {
    $pe = local_rtocompliance_preenrolment_readiness((int)$userid);
    $gates = [];
    foreach ($pe['gates'] as $g) {
        $gates[] = [
            'cls' => $g['ok'] ? 'green' : (!empty($g['warn']) ? 'amber' : 'grey'),
            'ok' => !empty($g['ok']),
            'warn' => empty($g['ok']) && !empty($g['warn']),
            'label' => $g['label'],
            'detail' => $g['detail'],
        ];
    }
    $sum['readiness'] = [
        'ready' => !empty($pe['ready']),
        'met' => get_string('sp_pe_met', 'local_rtocompliance', (object) ['met' => $pe['metcount'], 'total' => $pe['total']]),
        'gates' => $gates,
    ];
}

// --- DEMOGRAPHICS (b) ------------------------------------------------------
$dobval = !empty($student->dateofbirth) && (int)$student->dateofbirth !== 0
    ? ['text' => userdate((int)$student->dateofbirth, get_string('strftimedate', 'langconfig')), 'muted' => false]
    : ['text' => $notstated, 'muted' => true];

$suburb    = trim((string)($student->suburb ?? ''));
$statecode = trim((string)($student->statecode ?? ''));
$statename = ($statecode !== '' && isset($mapstate[$statecode])) ? $mapstate[$statecode] : $statecode;
// Version 5.9.396: the full street address (building / unit / street / postcode) now
// propagates from NAT00085, so show the whole address rather than just suburb+state.
$street    = trim((string)($student->streetname ?? ''));
$unit      = trim((string)($student->unitno ?? ''));
$building  = trim((string)($student->buildingname ?? ''));
$postcode  = trim((string)($student->postcode ?? ''));
$line1     = trim(($unit !== '' ? $unit . '/' : '') . $street);
$statepc   = trim($statename . ($postcode !== '' ? ' ' . $postcode : ''));
$addrparts = array_filter([$building, $line1, $suburb, $statepc], fn($p) => $p !== '');
if (empty($addrparts)) {
    $addrval = ['text' => $notstated, 'muted' => true];
} else {
    $addrval = ['text' => implode(', ', $addrparts), 'muted' => false];
}

// SENSITIVE-DATA (v5.9.401): disability is a sensitive disclosure. Staff need the
// dedicated viewsensitive capability to see it; the student always sees their own.
$cansensitive = ($userid == $USER->id)
    || has_capability('local/rtocompliance:viewsensitive', $context);
$disabilityval = $cansensitive
    ? $avlabel($student->disabilityflag ?? '', $mapdisab)
    : ['text' => get_string('sp_restricted', 'local_rtocompliance'), 'muted' => true];

$demorows = [
    ['sp_demo_dob', $dobval],
    ['sp_demo_sex', $avlabel($student->sex ?? '', $mapsex)],
    ['sp_demo_address', $addrval],
    ['sp_demo_indigenous', $avlabel($student->indigenousstatus ?? '', $mapindig)],
    ['sp_demo_language', $avlabel($student->languageathome ?? '', $maplang)],
    ['sp_demo_country', $avlabel($student->countryofbirth ?? '', $mapcountry)],
    ['sp_demo_labour', $avlabel($student->labourforcestatus ?? '', $maplabour)],
    ['sp_demo_school', $avlabel($student->highestschoollevel ?? '', $mapschool)],
    ['sp_demo_atschool', $avlabel($student->atschoolflag ?? '', $mapatschool)],
    ['sp_demo_disability', $disabilityval],
    ['sp_demo_prioredu', $avlabel($student->prioreducationflag ?? '', $mapprioredu)],
];
$sum['demographics'] = array_map(function ($row) {
    return ['label' => get_string($row[0], 'local_rtocompliance'), 'text' => $row[1]['text'], 'muted' => !empty($row[1]['muted'])];
}, $demorows);

// --- RESULTS (c) -----------------------------------------------------------
// Outcome map: every AVETMISS outcome code -> human label, short tag and colour.
// Codes 00 / 10 / blank are treated as "Not yet assessed" (grey — deliberately
// neither Competent nor NYC). The "competent" set drives progress + the SoA action.
$outcomemeta = [
    '20' => ['label' => get_string('sp_oc_20', 'local_rtocompliance'), 'short' => 'C', 'color' => 'green'],
    '30' => ['label' => get_string('sp_oc_30', 'local_rtocompliance'), 'short' => 'NYC', 'color' => 'red'],
    '40' => ['label' => get_string('sp_oc_40', 'local_rtocompliance'), 'short' => 'W', 'color' => 'amber'],
    '51' => ['label' => get_string('sp_oc_51', 'local_rtocompliance'), 'short' => 'RPL', 'color' => 'green'],
    '52' => ['label' => get_string('sp_oc_52', 'local_rtocompliance'), 'short' => 'RPL-', 'color' => 'red'],
    '60' => ['label' => get_string('sp_oc_60', 'local_rtocompliance'), 'short' => 'CT', 'color' => 'green'],
    '61' => ['label' => get_string('sp_oc_61', 'local_rtocompliance'), 'short' => 'SUP', 'color' => 'grey'],
    '70' => ['label' => get_string('sp_oc_70', 'local_rtocompliance'), 'short' => 'CONT', 'color' => 'blue'],
    '81' => ['label' => get_string('sp_oc_81', 'local_rtocompliance'), 'short' => 'SC', 'color' => 'green'],
    '82' => ['label' => get_string('sp_oc_82', 'local_rtocompliance'), 'short' => 'NSC', 'color' => 'red'],
    '85' => ['label' => get_string('sp_oc_85', 'local_rtocompliance'), 'short' => 'NYS', 'color' => 'grey'],
];
$competentset = ['20', '51', '60', '81'];

// Resolve any raw code to its display metadata (label/short/color/code).
$outcomeinfo = function ($code) use ($outcomemeta): array {
    $c = trim((string)$code);
    if ($c === '' || $c === '00' || $c === '10') {
        return ['label' => get_string('sp_oc_na', 'local_rtocompliance'), 'short' => 'NA', 'color' => 'grey',
                'code' => ($c === '' ? '—' : $c)];
    }
    if (isset($outcomemeta[$c])) {
        return $outcomemeta[$c] + ['code' => $c];
    }
    return ['label' => $c, 'short' => $c, 'color' => 'grey', 'code' => $c];
};

// --- Load results (read-only, guarded for new profiles) --------------------
$results = [];
if (!$isnewprofile) {
    $results = $DB->get_records(
        'local_rtocompliance_enrolments',
        ['studentid' => $student->id],
        'activityenddate DESC, unitcode ASC',
        'id, unitcode, unitname, outcomeidentifier, activityenddate, programcode, programname, courseid',
        0,
        200
    );
}

// Batch-load the delivery courses once (Source column) to avoid a query per row.
$coursecache = [];
if (!empty($results)) {
    $courseids = [];
    foreach ($results as $r) {
        $cid = (int)($r->courseid ?? 0);
        if ($cid > 0) {
            $courseids[$cid] = true;
        }
    }
    if (!empty($courseids)) {
        $coursecache = $DB->get_records_list(
            'course',
            'id',
            array_keys($courseids),
            '',
            'id, shortname, fullname'
        );
    }
}

// MOODLE-COMPLETION-LINK (v5.9.406): compute each unit's EFFECTIVE outcome, so a
// unit that is complete in its Moodle delivery course shows as Competent even before
// it has been synced into the AVETMISS register.
$completedcourses  = $isnewprofile ? [] : local_rtocompliance_moodle_completed_courses($userid);
$moodlederivedcount = 0;
foreach ($results as $r) {
    $eff = local_rtocompliance_effective_outcome(
        (string)($r->outcomeidentifier ?? ''),
        (int)($r->courseid ?? 0),
        $completedcourses
    );
    $r->_effcode    = $eff['code'];
    $r->_frommoodle = $eff['frommoodle'];
    if ($eff['frommoodle']) {
        $moodlederivedcount++;
    }
}

// Group results by qualification (programcode/programname).
$qualgroups = [];
foreach ($results as $r) {
    $pcode = trim((string)($r->programcode ?? ''));
    $pname = trim((string)($r->programname ?? ''));
    $key = $pcode !== '' ? $pcode : ($pname !== '' ? $pname : '__none__');
    if (!isset($qualgroups[$key])) {
        $qualgroups[$key] = ['code' => $pcode, 'name' => $pname, 'rows' => []];
    }
    $qualgroups[$key]['rows'][] = $r;
}

$totalunits = count($results);
$totalcompetent = 0;
foreach ($results as $r) {
    if (in_array($r->_effcode, $competentset, true)) {
        $totalcompetent++;
    }
}
// Does the student have any competent unit? (drives the SoA action button)
$hascompetent = $totalcompetent > 0;

// --- Results section header + consolidated actions -------------------------
$hubkey  = trim((string)($student->usi ?? '')) !== ''
    ? trim((string)$student->usi)
    : trim((string)($student->clientid ?? ''));
if ($isnewprofile) {
    $resultssub = get_string('sp_res_savefirst', 'local_rtocompliance');
} else if ($totalunits > 0) {
    $resultssub = get_string(
        count($qualgroups) === 1 ? 'sp_res_summary1' : 'sp_res_summaryn',
        'local_rtocompliance',
        (object) ['competent' => $totalcompetent, 'total' => $totalunits, 'quals' => count($qualgroups)]
    );
} else {
    $resultssub = get_string('sp_res_none', 'local_rtocompliance');
}
$sum['results'] = [
    'sub' => $resultssub,
    'hascompetent' => $hascompetent,
    'soaurl' => (new moodle_url('/local/rtocompliance/soa_issue.php'))->out(false),
    'huburl' => (new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['q' => $hubkey]))->out(false),
    'enrolurl' => (new moodle_url('/local/rtocompliance/student_enrolments.php', ['userid' => $userid]))->out(false),
    // MOODLE-COMPLETION-LINK (v5.9.406): prompt to persist Moodle-derived competencies.
    'moodlederived' => (!$isnewprofile && $moodlederivedcount > 0)
        ? get_string($moodlederivedcount === 1 ? 'sp_res_moodle1' : 'sp_res_moodlen', 'local_rtocompliance', (object) [
            'count' => (int) $moodlederivedcount,
            'url' => (new moodle_url('/local/rtocompliance/qualbuilder_results.php'))->out(false),
        ])
        : '',
    'showlegend' => (!$isnewprofile && $totalunits > 0),
    'legend' => [
        ['label' => $outcomemeta['20']['label'], 'color' => 'green'],
        ['label' => $outcomemeta['30']['label'], 'color' => 'red'],
        ['label' => $outcomemeta['70']['label'], 'color' => 'blue'],
        ['label' => $outcomemeta['40']['label'], 'color' => 'amber'],
        ['label' => get_string('sp_oc_na', 'local_rtocompliance'), 'color' => 'grey'],
    ],
];

// --- One progress block + unit table per qualification ---------------------
$quals = [];
foreach ($qualgroups as $g) {
    $rows = $g['rows'];
    $total = count($rows);
    $competent = 0;
    $breakdown = [];
    foreach ($rows as $r) {
        $code = $r->_effcode;
        if (in_array($code, $competentset, true)) {
            $competent++;
        }
        $info = $outcomeinfo($code);
        $lbl = $info['label'];
        if (!isset($breakdown[$lbl])) {
            $breakdown[$lbl] = ['label' => $lbl, 'count' => 0, 'color' => $info['color']];
        }
        $breakdown[$lbl]['count']++;
    }
    $pct = $total > 0 ? (int)round(($competent / $total) * 100) : 0;
    $qcode = trim((string)$g['code']);
    $qname = trim((string)$g['name']);
    if ($qname === '' && $qcode === '') {
        $qname = get_string('sp_res_unassigned', 'local_rtocompliance');
    }
    $units = [];
    foreach ($rows as $r) {
        $cid = (int)($r->courseid ?? 0);
        $info = $outcomeinfo($r->_effcode);
        $units[] = [
            'code' => trim((string)($r->unitcode ?? '')),
            'name' => trim((string)($r->unitname ?? '')) !== '' ? format_string($r->unitname) : '',
            'hascourse' => ($cid > 0 && isset($coursecache[$cid])),
            'coursefull' => ($cid > 0 && isset($coursecache[$cid])) ? format_string($coursecache[$cid]->fullname) : '',
            'courseshort' => ($cid > 0 && isset($coursecache[$cid])) ? format_string($coursecache[$cid]->shortname) : '',
            'oclabel' => $info['label'],
            'occolor' => $info['color'],
            'octip' => get_string('sp_oc_tip', 'local_rtocompliance', (object) ['code' => $info['code'], 'short' => $info['short']]),
            'frommoodle' => !empty($r->_frommoodle),
            'end' => !empty($r->activityenddate) && (int)$r->activityenddate > 0
                ? userdate((int)$r->activityenddate, get_string('strftimedate', 'langconfig')) : '',
        ];
    }
    $quals[] = [
        'code' => $qcode,
        'name' => $qname !== '' ? format_string($qname) : s($qcode),
        'count' => get_string(
            $total === 1 ? 'sp_res_count1' : 'sp_res_countn',
            'local_rtocompliance',
            (object) ['competent' => $competent, 'total' => $total]
        ),
        'pct' => $pct,
        'partial' => !($competent === $total && $total > 0),
        'chips' => array_values($breakdown),
        'units' => $units,
    ];
}
$sum['quals'] = $quals;
$sum['hasquals'] = !$isnewprofile && !empty($quals);

// --- CERTIFICATES (d) ------------------------------------------------------
$certtypelabels = [
    'testamur'   => get_string('sp_cert_testamur', 'local_rtocompliance'),
    'statement'  => get_string('sp_cert_statement', 'local_rtocompliance'),
    'record'     => get_string('sp_cert_record', 'local_rtocompliance'),
    'completion' => get_string('sp_cert_completion', 'local_rtocompliance'),
];

$certs = $DB->get_records(
    'local_rtocompliance_certs',
    ['userid' => $userid, 'status' => 'issued'],
    'issuedate DESC',
    'id, certtype, certnumber, qualificationcode, qualificationname, issuedate'
);
$sum['certs'] = [];
foreach ($certs as $c) {
    $sum['certs'][] = [
        'type' => $certtypelabels[$c->certtype] ?? ucfirst((string)$c->certtype),
        'qual' => trim((string)($c->qualificationname ?? '')) !== ''
            ? format_string($c->qualificationname)
            : s(trim((string)($c->qualificationcode ?? ''))),
        'number' => (string) $c->certnumber,
        'issued' => !empty($c->issuedate) && (int)$c->issuedate > 0
            ? userdate((int)$c->issuedate, get_string('strftimedate', 'langconfig')) : '',
        'url' => (new moodle_url('/local/rtocompliance/download_cert.php', ['id' => $c->id]))->out(false),
    ];
}
$sum['hascerts'] = !empty($sum['certs']);

echo $OUTPUT->render_from_template('local_rtocompliance/student_profile_summary', $sum);

$form->display();

echo $OUTPUT->footer();
