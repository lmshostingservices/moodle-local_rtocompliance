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
 * RTO Compliance plugin — verify.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
// Version 4.2.39 hotfix: lib.php must be explicitly included so that
// local_rtocompliance_get_certificate_types() (defined in lib.php) is
// available.  Moodle does NOT auto-load a plugin's lib.php for standalone
// scripts; every other caller (mycerts.php, download_cert.php, etc.)
// already requires it explicitly — verify.php was the only one missing
// the include, which broke the public certificate-verification page with
// "Call to undefined function local_rtocompliance_get_certificate_types()".
require_once(__DIR__ . '/lib.php');

// Public certificate verification is via a token (from the QR code). If no token is
// supplied this is not a legitimate public access — require a Moodle login instead.
$token = optional_param('token', '', PARAM_ALPHANUM);
if ($token === '') {
    require_login();
    throw new moodle_exception('missingparam', 'error', '', 'token');
}

$PAGE->set_url('/local/rtocompliance/verify.php', ['token' => $token]);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('embedded');
$PAGE->set_title(get_string('verify_certificate', 'local_rtocompliance'));


/**
 * Format an AVETMISS DDMMYYYY date as DD/MM/YYYY for the staff cross-reference panel.
 *
 * Same rules as the Data Import page: not-stated (@@@@@@@@) and all-zero dates show a dash,
 * a compact 4-digit year is shown as is.
 *
 * @param string|null $raw Raw AVETMISS date.
 * @return string
 */
function local_rtocompliance_verify_format_ddmmyyyy(?string $raw): string {
    if (!$raw || preg_match('/^[@\s0]+$/', $raw)) {
        return get_string('cqr_dash', 'local_rtocompliance');
    }
    if (strlen($raw) === 4 && ctype_digit($raw)) {
        return $raw;
    }
    if (strlen($raw) < 8) {
        return get_string('cqr_dash', 'local_rtocompliance');
    }
    return substr($raw, 0, 2) . '/' . substr($raw, 2, 2) . '/' . substr($raw, 4, 4);
}

$PAGE->add_body_class("path-local-rtocompliance");

// SUPERSEDED-VERIFY-FIX (v5.9.406): a reissued/superseded ORIGINAL keeps
// status='issued' and is distinguished ONLY by reissued_at being set. The old
// lookup filtered on status='issued' alone, so a superseded (voided) certificate
// still verified as fully authentic — a learner could keep presenting an
// out-of-date certificate indefinitely. Fetch by token, then decide the state:
// only an issued, non-superseded certificate is authentic; superseded and revoked
// certificates are surfaced explicitly.
$certrow = $DB->get_record('local_rtocompliance_certs', ['verifytoken' => $token]);
$verifystate = 'invalid';
if ($certrow) {
    if ($certrow->status === 'issued' && empty($certrow->reissued_at)) {
        $verifystate = 'valid';
    } else if (!empty($certrow->reissued_at)) {
        $verifystate = 'superseded';
    } else if ($certrow->status === 'revoked') {
        $verifystate = 'revoked';
    }
}
$cert = ($verifystate === 'valid') ? $certrow : false;

$data = ['valid' => (bool)$cert];

if ($cert) {
    $user = core_user::get_user($cert->userid);
    $rtoname = get_config('local_rtocompliance', 'rtoname');
    $rtocode = get_config('local_rtocompliance', 'rtocode');

    $certtypes = local_rtocompliance_get_certificate_types();

    // Bug H fix: This page is publicly accessible (no login -- intentional for QR
    // scanning). Showing the student's full legal name to anyone with the URL
    // unnecessarily exposes PII. Display first name + last-name initial only,
    // which is sufficient to confirm the certificate belongs to the right person
    // while limiting data exposure. The 128-bit random token makes brute-force
    // enumeration infeasible, but we still minimise PII shown on a public page.
    $displayname = '';
    if ($user) {
        $firstname = $user->firstname ?? '';
        $lastname  = $user->lastname ?? '';
        $lastinit  = $lastname !== '' ? (mb_strtoupper(mb_substr($lastname, 0, 1)) . '.') : '';
        $displayname = trim($firstname . ' ' . $lastinit);
    }

    $details = [
        ['label' => get_string('cval_v_certnumber', 'local_rtocompliance'), 'value' => $cert->certnumber],
        ['label' => get_string('cval_v_certtype', 'local_rtocompliance'), 'value' => $certtypes[$cert->certtype] ?? $cert->certtype],
        ['label' => get_string('cval_v_studentname', 'local_rtocompliance'), 'value' => $displayname],
        ['label' => get_string('cval_v_issuedate', 'local_rtocompliance'), 'value' => userdate($cert->issuedate, '%d %B %Y')],
    ];

    if ($cert->qualificationcode) {
        $details[] = [
            'label' => get_string('cval_v_qualification', 'local_rtocompliance'),
            'value' => $cert->qualificationcode . ' ' . $cert->qualificationname,
        ];
    }

    if ($cert->units) {
        $units = json_decode($cert->units, true);
        if ($units) {
            $details[] = [
                'label' => get_string('cval_v_units', 'local_rtocompliance'),
                'value' => get_string('cval_v_unitcount', 'local_rtocompliance', count($units)),
            ];
        }
    }

    if ($rtoname) {
        $details[] = [
            'label' => get_string('cval_v_issuedby', 'local_rtocompliance'),
            'value' => $rtocode
                ? get_string('cval_v_rtowithcode', 'local_rtocompliance', ['name' => $rtoname, 'code' => $rtocode])
                : $rtoname,
        ];
    }
    $data['details'] = $details;

    // ── AVETMISS cross-reference (staff only) ──────────────────────────────
    // v4.9.115: For staff with issuecerts capability, cross-reference the
    // AVETMISS import data to confirm this qualification was reported to NCVER.
    // Join chain: cert.userid → local_rtocompliance_students.usi →
    // local_rtocompliance_avetmiss_student.clientid →
    // local_rtocompliance_avetmiss_completion (by clientid + qualcode).
    // No schema change — pure read-only query of existing import tables.
    $sysctx = context_system::instance();
    $isstaff = isloggedin() && !isguestuser() && has_capability('local/rtocompliance:issuecerts', $sysctx);
    $data['isstaff'] = $isstaff;
    if ($isstaff) {
        $dbman = $DB->get_manager();
        $usi   = null;
        if ($dbman->table_exists('local_rtocompliance_students')) {
            $studentrec = $DB->get_record('local_rtocompliance_students', ['userid' => $cert->userid]);
            $usi = (!empty($studentrec->usi)) ? trim($studentrec->usi) : null;
        }

        $avetmissrecord = null;
        if (
            $usi && $cert->qualificationcode
                && $dbman->table_exists('local_rtocompliance_avetmiss_student')
                && $dbman->table_exists('local_rtocompliance_avetmiss_completion')
        ) {
            $avetmissstudent = $DB->get_record('local_rtocompliance_avetmiss_student', ['usi' => $usi]);
            if ($avetmissstudent) {
                $avetmissrecord = $DB->get_record_sql(
                    "SELECT c.*
                       FROM {local_rtocompliance_avetmiss_completion} c
                      WHERE c.clientid = :clientid
                        AND c.qualcode  = :qualcode
                   ORDER BY c.id DESC",
                    ['clientid' => $avetmissstudent->clientid,
                     'qualcode'  => $cert->qualificationcode],
                    IGNORE_MULTIPLE
                );
            }
        }

        $data['avetmissfound'] = (bool)$avetmissrecord;
        if ($avetmissrecord) {
            $parchment = trim((string)$avetmissrecord->parchmentnumber);
            $data['parchment'] = $parchment;
            $data['completiondate'] = $avetmissrecord->completiondate
                ? local_rtocompliance_verify_format_ddmmyyyy($avetmissrecord->completiondate) : '';
            $data['certificatedate'] = $avetmissrecord->certificatedate
                ? local_rtocompliance_verify_format_ddmmyyyy($avetmissrecord->certificatedate) : '';
        } else {
            if (!$usi) {
                $data['notfoundreason'] = get_string('cval_v_nousi', 'local_rtocompliance');
            } else if (!$cert->qualificationcode) {
                $data['notfoundreason'] = get_string('cval_v_noqualcode', 'local_rtocompliance');
            } else {
                $data['notfoundreason'] = get_string(
                    'cval_v_nomatch',
                    'local_rtocompliance',
                    ['usi' => $usi, 'qual' => $cert->qualificationcode]
                );
            }
        }

        // BUG-MAY1-AUDIT #11/#14 (v4.2.44): when an authenticated staff member
        // with the issuecerts capability lands on this page (e.g. by clicking
        // "Verify" on the Certificates list), give them quick action buttons so
        // they don't have to bounce back to the list to download or email the
        // certificate.  Public visitors (anonymous QR scans) see only the
        // verification result — no action buttons.
        // BUG-MAY2-USI-WARN-NOT-BLOCK (v4.2.55): when the USI is unverified the
        // Download / Email buttons still point at the real action URLs; the shared
        // actions module shows the Clause 12 reminder (data-rtoc-confirm) before
        // the browser follows the link, so the action is not blocked.
        $usirequired = in_array($cert->certtype, ['testamur', 'statement']);
        $usiverified = true;
        if ($usirequired) {
            if ($dbman->table_exists('local_rtocompliance_students')) {
                $student = $DB->get_record('local_rtocompliance_students', ['userid' => $cert->userid]);
                $usiverified = ($student && local_rtocompliance_usi_is_verified($student->usiverified));
            }
        }
        $data['usiverified'] = $usiverified;
        $data['usiwarning'] = $usiverified ? '' : get_string('cval_v_usiwarning', 'local_rtocompliance');
        $data['certsurl'] = (new moodle_url('/local/rtocompliance/certificates.php'))->out(false);
        $data['downloadurl'] = (new moodle_url('/local/rtocompliance/download_cert.php', ['id' => $cert->id]))->out(false);
        // The email_cert.php page exposes a legacy GET path that shows a confirm
        // dialog before sending — perfect for a manual click here.
        $data['emailurl'] = (new moodle_url('/local/rtocompliance/email_cert.php', ['id' => $cert->id]))->out(false);
    }
} else {
    if ($verifystate === 'superseded') {
        $data['failmsg'] = get_string('cval_v_superseded', 'local_rtocompliance');
    } else if ($verifystate === 'revoked') {
        $data['failmsg'] = get_string('cval_v_revoked', 'local_rtocompliance');
    } else {
        $data['failmsg'] = get_string('cval_v_invalid', 'local_rtocompliance');
    }
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_rtocompliance/verify', $data);
echo $OUTPUT->footer();
