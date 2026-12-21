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
 * RTO Compliance plugin — students.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->libdir . '/tablelib.php');

use local_rtocompliance\avetmiss_codes;

$filter      = optional_param('filter', 'all', PARAM_ALPHA);
$state       = optional_param('state', '', PARAM_ALPHANUMEXT);
$search      = optional_param('search', '', PARAM_TEXT);
$page        = max(0, optional_param('page', 0, PARAM_INT)); // Guard: PARAM_INT allows negatives
$perpage     = optional_param('perpage', 50, PARAM_INT);
$perpage     = max(10, min(200, $perpage)); // Guard: prevent crafted URLs loading unlimited rows
$action      = optional_param('action', '', PARAM_ALPHANUMEXT); // FIX-BULK-UNSUSPEND-PARAM: PARAM_ALPHA strips underscores so 'bulk_unsuspend' was silently cleaned to 'bulkunsuspend', never matching, handler never ran.
$actionuserid = optional_param('actionuserid', 0, PARAM_INT);
// SORT: only 'name' is supported for now; default ascending.
$sort        = optional_param('sort', 'name', PARAM_ALPHA);
$sortdir     = optional_param('sortdir', 'asc', PARAM_ALPHA);
if (!in_array($sort, ['name'], true)) {
    $sort = 'name';
}
if (!in_array($sortdir, ['asc', 'desc'], true)) {
    $sortdir = 'asc';
}

admin_externalpage_setup('local_rtocompliance_students');
require_login();

// FIX-SUSPENDED-UNSUSPEND (v5.2.38): Handle unsuspend action before any output.
if ($action === 'unsuspend' && $actionuserid > 0 && confirm_sesskey()) {
    require_capability('moodle/user:update', context_system::instance());
    $DB->set_field('user', 'suspended', 0, ['id' => $actionuserid]);
    \core\session\manager::gc(); // Clear any stale session locks for this user
    redirect(
        new moodle_url(
            '/local/rtocompliance/students.php',
            [
                'filter' => 'all',
                'sesskey' => sesskey(),
            ]
        ),
        get_string('user_unsuspended', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// BULK-UNSUSPEND (v5.2.78): Root-cause fix — replaced fragile JS-hidden-form
// approach (built userids[] inputs dynamically; could silently POST nothing) with
// a native HTML form wrapping the student table.  The existing students[] checkboxes
// are submitted directly — no JS input-building needed.  Also switched from raw
// set_field() to user_update_user() to clear Moodle's user cache after each update.
if ($action === 'bulk_unsuspend' && confirm_sesskey()) {
    require_capability('moodle/user:update', context_system::instance());
    $userids = optional_param_array('students', [], PARAM_INT);
    $count   = 0;
    foreach ($userids as $uid) {
        if ($uid > 1) { // Never touch guest/admin id 1
            $updateuser            = new stdClass();
            $updateuser->id        = $uid;
            $updateuser->suspended = 0;
            user_update_user($updateuser, false, false); // Update DB + clear user cache
            $count++;
        }
    }
    redirect(
        new moodle_url(
            '/local/rtocompliance/students.php',
            [
                'filter' => 'suspended',
            ]
        ),
        get_string('stu_activated', 'local_rtocompliance', $count),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// USI-STUCK-PENDING-FIX (v5.9.302): admin action to reset all usiverified=3 students
// back to usiverified=0 so the next scheduled batch task re-attempts their verification.
// This is needed when the machine credential was first accepted AFTER the batch had
// already tried (and set everyone to STATUS_PENDING=3 due to CERT_PENDING/503 responses).
if ($action === 'retry_pending_usi' && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());
    $usiservice = new \local_rtocompliance\usi\usi_verification_service();
    $resetcount = $usiservice->reset_stuck_pending();
    redirect(
        new moodle_url('/local/rtocompliance/students.php', ['filter' => $filter]),
        get_string('stu_retry_reset', 'local_rtocompliance', $resetcount),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// DOB-FROM-NAT: Bulk backfill DOBs from all uploaded NAT00080 data into student records.
// Two-path matching: (1) local_rtocompliance_students.clientid, (2) mdl_user.idnumber.
// Many students have clientid='' in local_rtocompliance_students (enrolled before doenrol
// ran, profile created by the retroactive-profiles fix which leaves clientid empty).
// When doenrol creates a NEW Moodle user it sets mdl_user.idnumber = clientid, so the
// idnumber path catches those cases.  Only writes dateofbirth where currently 0/NULL.
if ($action === 'sync_dobs_from_nat' && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());

    // Step 1: Load all (clientid → DOB) pairs from every uploaded NAT00080.
    $dobrs = $DB->get_recordset_select(
        'local_rtocompliance_avetmiss_student',
        $DB->sql_isnotempty('local_rtocompliance_avetmiss_student', 'dob', false, false)
        . ' AND ' . $DB->sql_isnotempty('local_rtocompliance_avetmiss_student', 'clientid', false, false),
        [],
        '',
        'clientid, dob'
    );
    $clienttodob = [];
    foreach ($dobrs as $dr) {
        if (!isset($clienttodob[$dr->clientid]) && strlen($dr->dob) === 8 && ctype_digit($dr->dob)) {
            $clienttodob[$dr->clientid] = $dr->dob;
        }
    }
    $dobrs->close();

    // Helper: DDMMYYYY -> validated noon-UTC Unix timestamp (0 if invalid).
    $dobtots = function ($dobstr) {
        if (strlen((string)$dobstr) !== 8 || !ctype_digit((string)$dobstr)) {
            return 0;
        }
        $dd = (int)substr($dobstr, 0, 2);
        $mm = (int)substr($dobstr, 2, 2);
        $yy = (int)substr($dobstr, 4, 4);
        if ($dd < 1 || $dd > 31 || $mm < 1 || $mm > 12 || $yy < 1900 || $yy > 2100) {
            return 0;
        }
        $ts = gmmktime(12, 0, 0, $mm, $dd, $yy);
        // Version 6.3.10: pre-1970 DOBs are NEGATIVE timestamps and valid — the
        // 1900-2100 year gate above bounds the range; only false is invalid.
        return ($ts === false) ? 0 : (int)$ts;
    };

    // Step 2: Build clientid -> timestamp map (validate + convert DDMMYYYY -> Unix).
    $clienttots = [];
    foreach ($clienttodob as $clientid => $dobstr) {
        $ts = $dobtots($dobstr);
        if ($ts !== 0) {
            $clienttots[$clientid] = $ts;
        }
    }

    $filledbyid = 0;        // Path A: local_rtocompliance_students.clientid
    $filledbyidnumber = 0;  // Path B: mdl_user.idnumber
    if (!empty($clienttots)) {
        $clientids = array_values(array_keys($clienttots));
        $chunks    = array_chunk($clientids, 200); // Keep IN() params well under DB limits

        foreach ($chunks as $chunk) {
            // Path A: match directly by local_rtocompliance_students.clientid.
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cida');
            $rowsa = $DB->get_records_select(
                'local_rtocompliance_students',
                "clientid $insql AND (dateofbirth IS NULL OR dateofbirth = 0)",
                $inparams,
                '',
                'id, clientid'
            );
            foreach ($rowsa as $row) {
                $ts = $clienttots[$row->clientid] ?? 0;
                if ($ts === 0) {
                    continue;
                }
                $DB->update_record(
                    'local_rtocompliance_students',
                    (object)[
                        'id'           => $row->id,
                        'dateofbirth'  => $ts,
                        'timemodified' => time(),
                    ]
                );
                $filledbyid++;
            }

            // Path B: match via mdl_user.idnumber = clientid.
            // Catches students whose local_rtocompliance_students.clientid is '' because
            // their profile was created by the retroactive-profiles fix, not by doenrol.
            // doenrol sets mdl_user.idnumber = clientid when it creates the Moodle account.
            [$insql2, $inparams2] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cidb');
            $userrows = $DB->get_records_sql(
                "SELECT u.id AS userid, u.idnumber
                   FROM {user} u
                  WHERE u.idnumber $insql2
                    AND u.deleted = 0",
                $inparams2
            );
            foreach ($userrows as $ur) {
                $ts = $clienttots[trim($ur->idnumber)] ?? 0;
                if ($ts === 0) {
                    continue;
                }
                $stud = $DB->get_record(
                    'local_rtocompliance_students',
                    ['userid' => (int)$ur->userid],
                    'id, clientid, dateofbirth'
                );
                if (!$stud) {
                    continue;
                }
                if (!empty($stud->dateofbirth) && (int)$stud->dateofbirth !== 0) {
                    continue;
                }
                // Also backfill clientid so future syncs can use Path A.
                $upd = (object)['id' => $stud->id, 'dateofbirth' => $ts, 'timemodified' => time()];
                if (empty($stud->clientid)) {
                    $upd->clientid = trim($ur->idnumber);
                }
                $DB->update_record('local_rtocompliance_students', $upd);
                $filledbyidnumber++;
            }
        }
    }

    // Path C (v6.2.22): validated full-name match. The NAT client-identifier numbering
    // does not line up with newer students (5-digit clientid / blank idnumber), so the
    // ID paths alone miss most of them. Match mdl_user first+last name to the NAT
    // firstname+familyname, case- and word-order-insensitive. ONLY accept a name that
    // maps to exactly ONE date of birth in the NAT data; if a name has conflicting DOBs,
    // skip it and never guess. Also skip when two students share the same name.
    $normname = function ($first, $last) {
        $toks = preg_split('/[^a-z]+/', strtolower(trim((string)$first . ' ' . (string)$last)), -1, PREG_SPLIT_NO_EMPTY);
        if (empty($toks)) {
            return '';
        }
        sort($toks);
        return implode(' ', $toks);
    };

    // Build normalized-name -> set of distinct DOB timestamps from the NAT staging data.
    $namers = $DB->get_recordset_select(
        'local_rtocompliance_avetmiss_student',
        $DB->sql_isnotempty('local_rtocompliance_avetmiss_student', 'dob', false, false),
        [],
        '',
        'firstname, familyname, name, dob'
    );
    $nametotsset = [];
    foreach ($namers as $nr) {
        $ts = $dobtots($nr->dob);
        if ($ts === 0) {
            continue;
        }
        $first = (string)($nr->firstname ?? '');
        $last  = (string)($nr->familyname ?? '');
        if (trim($first . $last) === '' && !empty($nr->name)) {
            // NAT "name" is stored as one string; word-order-insensitive norm handles it.
            $last  = (string)$nr->name;
            $first = '';
        }
        $key = $normname($first, $last);
        if ($key === '') {
            continue;
        }
        if (!isset($nametotsset[$key])) {
            $nametotsset[$key] = [];
        }
        $nametotsset[$key][$ts] = true;
    }
    $namers->close();

    // Reduce to unambiguous name -> single timestamp; remember ambiguous names.
    $nametots = [];
    $ambiguousnames = [];
    foreach ($nametotsset as $key => $tsset) {
        if (count($tsset) === 1) {
            $nametots[$key] = (int)array_key_first($tsset);
        } else {
            $ambiguousnames[$key] = true;
        }
    }
    unset($nametotsset);

    // Students still missing a DOB after the two ID paths.
    $missing = $DB->get_records_sql(
        "SELECT s.id, u.firstname, u.lastname
           FROM {local_rtocompliance_students} s
           JOIN {user} u ON u.id = s.userid
          WHERE (s.dateofbirth IS NULL OR s.dateofbirth = 0)
            AND u.deleted = 0"
    );
    // Guard against student-side name collisions: if two students share a normalized
    // name, we cannot safely assign either, so skip both.
    $missingnamecount = [];
    foreach ($missing as $ms) {
        $k = $normname($ms->firstname ?? '', $ms->lastname ?? '');
        if ($k === '') {
            continue;
        }
        $missingnamecount[$k] = ($missingnamecount[$k] ?? 0) + 1;
    }

    $filledbyname = 0;
    $skippedambiguous = 0;
    $stillunmatched = 0;
    foreach ($missing as $ms) {
        $key = $normname($ms->firstname ?? '', $ms->lastname ?? '');
        if ($key !== '' && isset($nametots[$key]) && ($missingnamecount[$key] ?? 0) === 1) {
            $DB->update_record(
                'local_rtocompliance_students',
                (object)[
                    'id'           => $ms->id,
                    'dateofbirth'  => $nametots[$key],
                    'timemodified' => time(),
                ]
            );
            $filledbyname++;
        } else if ($key !== '' && (isset($ambiguousnames[$key]) || ($missingnamecount[$key] ?? 0) > 1)) {
            $skippedambiguous++;
        } else {
            $stillunmatched++;
        }
    }

    $totalfilled = $filledbyid + $filledbyidnumber + $filledbyname;
    $msg = get_string('stu_dobsync_done', 'local_rtocompliance', (object) [
        'total' => $totalfilled,
        'byid' => $filledbyid,
        'byidnumber' => $filledbyidnumber,
        'byname' => $filledbyname,
        'ambiguous' => $skippedambiguous,
        'unmatched' => $stillunmatched,
    ]);
    redirect(
        new moodle_url('/local/rtocompliance/students.php', ['filter' => 'usimissingdob']),
        $msg,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// INLINE-NAT-UPLOAD (v5.9.307): Accept a NAT00080 file uploaded directly from the
// Students page DOB-sync bar. Parses clientid+DOB from the fixed-width record and
// applies them using the same two-path matching as sync_dobs_from_nat — without
// requiring the user to navigate to the full Data Import wizard.
if ($action === 'upload_nat_dobs' && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());

    $upload = $_FILES['nat00080file'] ?? null;
    if (!$upload || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($upload['tmp_name'])) {
        $errcodes = [
            UPLOAD_ERR_INI_SIZE => 'stu_upl_inisize',
            UPLOAD_ERR_FORM_SIZE => 'stu_upl_formsize',
            UPLOAD_ERR_PARTIAL => 'stu_upl_partial',
            UPLOAD_ERR_NO_FILE => 'stu_upl_nofile',
            UPLOAD_ERR_NO_TMP_DIR => 'stu_upl_notmpdir',
            UPLOAD_ERR_CANT_WRITE => 'stu_upl_cantwrite',
            UPLOAD_ERR_EXTENSION => 'stu_upl_extension',
        ];
        $errkey = $errcodes[$upload['error'] ?? UPLOAD_ERR_NO_FILE] ?? null;
        $errmsg = $errkey ? get_string($errkey, 'local_rtocompliance')
            : get_string('stu_upl_code', 'local_rtocompliance', $upload['error'] ?? '?');
        redirect(
            new moodle_url('/local/rtocompliance/students.php'),
            get_string('stu_upl_failed', 'local_rtocompliance', $errmsg),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Safety: cap at 20 MB to prevent memory exhaustion on very large exports.
    if ((int)($upload['size'] ?? 0) > 20 * 1024 * 1024) {
        redirect(
            new moodle_url('/local/rtocompliance/students.php'),
            get_string('stu_nat_toolarge', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Parse NAT00080 — fixed-width format only (AVETMISS 8.0 Provider Collection).
    // Tab-delimited variants and multi-format detection are handled by the full
    // Data Import wizard; this inline parser handles the common standard format.
    //
    // Field positions (0-indexed):
    // 0–9   : Client identifier (10 chars)
    // 73–80 : Date of birth (8 chars, DDMMYYYY)
    $lines       = @file($upload['tmp_name'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $parsedrows  = 0;
    $skippedrows = 0;
    $clienttodob = [];

    if ($lines === false || count($lines) === 0) {
        redirect(
            new moodle_url('/local/rtocompliance/students.php'),
            get_string('stu_nat_unreadable', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    foreach ($lines as $line) {
        // Need at least 81 chars to read the DOB field (positions 73-80 inclusive).
        if (strlen($line) < 81) {
            $skippedrows++;
            continue;
        }
        $clientid = trim(substr($line, 0, 10));
        $dobstr   = trim(substr($line, 73, 8));
        if ($clientid === '' || strlen($dobstr) !== 8 || !ctype_digit($dobstr)) {
            $skippedrows++;
            continue;
        }
        // First DOB seen for this client ID wins (same policy as sync_dobs_from_nat).
        if (!isset($clienttodob[$clientid])) {
            $clienttodob[$clientid] = $dobstr; // DDMMYYYY
        }
        $parsedrows++;
    }

    if (empty($clienttodob)) {
        redirect(
            new moodle_url('/local/rtocompliance/students.php'),
            get_string('stu_nat_novalid', 'local_rtocompliance', (object) ['parsed' => $parsedrows, 'skipped' => $skippedrows]),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // Convert DDMMYYYY → Unix timestamps (same validation as sync_dobs_from_nat).
    $clienttots = [];
    foreach ($clienttodob as $clientid => $dobstr) {
        $dd = (int)substr($dobstr, 0, 2);
        $mm = (int)substr($dobstr, 2, 2);
        $yy = (int)substr($dobstr, 4, 4);
        if ($dd < 1 || $dd > 31 || $mm < 1 || $mm > 12 || $yy < 1900 || $yy > 2100) {
            continue;
        }
        $ts = gmmktime(12, 0, 0, $mm, $dd, $yy);
        if ($ts === false) {
            continue; // Version 6.3.10: negative (pre-1970) is valid.
        }
        $clienttots[$clientid] = (int)$ts;
    }

    $updated = 0;
    if (!empty($clienttots)) {
        $chunks = array_chunk(array_values(array_keys($clienttots)), 200);
        foreach ($chunks as $chunk) {
            // Path A: match directly by local_rtocompliance_students.clientid.
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cida');
            $rowsa = $DB->get_records_select(
                'local_rtocompliance_students',
                "clientid $insql AND (dateofbirth IS NULL OR dateofbirth = 0)",
                $inparams,
                '',
                'id, clientid'
            );
            foreach ($rowsa as $row) {
                $ts = $clienttots[$row->clientid] ?? 0;
                if ($ts === 0) {
                    continue;
                }
                $DB->update_record(
                    'local_rtocompliance_students',
                    (object)[
                        'id' => $row->id, 'dateofbirth' => $ts, 'timemodified' => time(),
                    ]
                );
                $updated++;
            }
            // Path B: match via mdl_user.idnumber = clientid (catches students whose
            // local_rtocompliance_students.clientid is '' — created by retroactive-profiles
            // fix; doenrol sets mdl_user.idnumber when it creates the Moodle account).
            [$insql2, $inparams2] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cidb');
            $userrows = $DB->get_records_sql(
                "SELECT u.id AS userid, u.idnumber FROM {user} u WHERE u.idnumber $insql2 AND u.deleted = 0",
                $inparams2
            );
            foreach ($userrows as $ur) {
                $ts = $clienttots[trim($ur->idnumber)] ?? 0;
                if ($ts === 0) {
                    continue;
                }
                $stud = $DB->get_record(
                    'local_rtocompliance_students',
                    ['userid' => (int)$ur->userid],
                    'id, clientid, dateofbirth'
                );
                if (!$stud || (!empty($stud->dateofbirth) && (int)$stud->dateofbirth !== 0)) {
                    continue;
                }
                $upd = (object)['id' => $stud->id, 'dateofbirth' => $ts, 'timemodified' => time()];
                if (empty($stud->clientid)) {
                    $upd->clientid = trim($ur->idnumber); // Backfill clientid for future Path A
                }
                $DB->update_record('local_rtocompliance_students', $upd);
                $updated++;
            }
        }
    }

    $fname = s(basename($upload['name']));
    redirect(
        new moodle_url('/local/rtocompliance/students.php', ['filter' => 'usimissingdob']),
        get_string('stu_nat_done', 'local_rtocompliance', (object) ['updated' => $updated, 'parsed' => $parsedrows, 'file' => $fname]),
        null,
        $updated > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

// ── EXPORT: CSV of students who have a USI but no date of birth (v6.2.21) ──────
// A simple, editable template: the admin fills the "Date of birth" column and
// re-uploads it via the "Upload DOB CSV" action below.
if ($action === 'export_dob_csv' && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());
    $rs = $DB->get_recordset_sql(
        "SELECT u.firstname, u.lastname, u.email, s.clientid, s.usi
           FROM {user} u
           JOIN {local_rtocompliance_students} s ON s.userid = u.id
          WHERE u.deleted = 0 AND s.usi IS NOT NULL AND s.usi <> ''
            AND (s.dateofbirth IS NULL OR s.dateofbirth = 0)
          ORDER BY u.lastname ASC, u.firstname ASC"
    );
    $filename = 'italc-students-missing-dob-' . date('Ymd-His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fprintf($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
    fputcsv($out, ['Family name', 'Given name', 'Email', 'Client identifier', 'USI', 'Date of birth'], ',', '"', '\\');
    foreach ($rs as $r) {
        fputcsv($out, [$r->lastname, $r->firstname, $r->email, (string) $r->clientid, (string) $r->usi, ''], ',', '"', '\\');
    }
    $rs->close();
    fclose($out);
    exit;
}

// ── UPLOAD: CSV of dates of birth to backfill the missing ones (v6.2.21) ───────
// Round-trips with the export above. Matches each row to a student by Client
// identifier first, then USI, then email; only writes where DOB is blank.
// Accepts DD/MM/YYYY, YYYY-MM-DD, DD-MM-YYYY and DDMMYYYY date formats.
if ($action === 'upload_dob_csv' && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());
    $redirurl = new moodle_url('/local/rtocompliance/students.php', ['filter' => 'usimissingdob']);

    $upload = $_FILES['dobcsv'] ?? null;
    if (!$upload || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($upload['tmp_name'])) {
        redirect(
            $redirurl,
            get_string('usi_s_dob_nofile', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if ((int) ($upload['size'] ?? 0) > 10 * 1024 * 1024) {
        redirect($redirurl, get_string('usi_s_dob_toolarge', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }

    $parsedob = function ($raw) {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return 0;
        }
        $d = $m = $y = 0;
        if (preg_match('#^(\d{1,2})[/\-](\d{1,2})[/\-](\d{4})$#', $raw, $mm)) {
            $d = (int) $mm[1];
            $m = (int) $mm[2];
            $y = (int) $mm[3];
        } else if (preg_match('#^(\d{4})[/\-](\d{1,2})[/\-](\d{1,2})$#', $raw, $mm)) {
            $y = (int) $mm[1];
            $m = (int) $mm[2];
            $d = (int) $mm[3];
        } else if (preg_match('#^(\d{2})(\d{2})(\d{4})$#', $raw, $mm)) {
            $d = (int) $mm[1];
            $m = (int) $mm[2];
            $y = (int) $mm[3];
        } else {
            return 0;
        }
        if ($d < 1 || $d > 31 || $m < 1 || $m > 12 || $y < 1900 || $y > 2100) {
            return 0;
        }
        $ts = gmmktime(12, 0, 0, $m, $d, $y);
        return ($ts === false) ? 0 : (int) $ts; // Version 6.3.10: negative (pre-1970) is valid.
    };

    $handle = @fopen($upload['tmp_name'], 'r');
    if ($handle === false) {
        redirect($redirurl, get_string('usi_s_dob_unreadable', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    $header = fgetcsv($handle);
    if ($header === false) {
        fclose($handle);
        redirect($redirurl, get_string('usi_s_dob_empty', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (isset($header[0])) {
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
    }
    $idx = [];
    foreach ($header as $i => $col) {
        $idx[strtolower(trim((string) $col))] = $i;
    }
    $colclient = $idx['client identifier'] ?? $idx['clientid'] ?? $idx['client id'] ?? null;
    $colusi    = $idx['usi'] ?? null;
    $colemail  = $idx['email'] ?? null;
    $coldob    = $idx['date of birth'] ?? $idx['dob'] ?? $idx['dateofbirth'] ?? null;

    if ($coldob === null || ($colclient === null && $colusi === null && $colemail === null)) {
        fclose($handle);
        redirect(
            $redirurl,
            get_string('stu_dobcsv_badcols', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $updated = 0;
    $skipped = 0;
    $nomatch = 0;
    $baddate = 0;
    while (($row = fgetcsv($handle)) !== false) {
        if (count(array_filter($row, fn($v) => trim((string) $v) !== '')) === 0) {
            continue;
        }
        $ts = $parsedob($coldob !== null ? ($row[$coldob] ?? '') : '');
        if ($ts === 0) {
            $baddate++;
            continue;
        } // Version 6.3.10: negative (pre-1970) is valid.

        $stud = null;
        if ($colclient !== null && trim((string) ($row[$colclient] ?? '')) !== '') {
            $stud = $DB->get_record(
                'local_rtocompliance_students',
                ['clientid' => trim((string) $row[$colclient])],
                'id, dateofbirth',
                IGNORE_MULTIPLE
            );
        }
        if (!$stud && $colusi !== null && trim((string) ($row[$colusi] ?? '')) !== '') {
            $stud = $DB->get_record(
                'local_rtocompliance_students',
                ['usi' => trim((string) $row[$colusi])],
                'id, dateofbirth',
                IGNORE_MULTIPLE
            );
        }
        if (!$stud && $colemail !== null && trim((string) ($row[$colemail] ?? '')) !== '') {
            $u = $DB->get_record('user', ['email' => trim((string) $row[$colemail]), 'deleted' => 0], 'id', IGNORE_MULTIPLE);
            if ($u) {
                $stud = $DB->get_record(
                    'local_rtocompliance_students',
                    ['userid' => (int) $u->id],
                    'id, dateofbirth',
                    IGNORE_MULTIPLE
                );
            }
        }
        if (!$stud) {
            $nomatch++;
            continue;
        }
        if (!empty($stud->dateofbirth) && (int) $stud->dateofbirth !== 0) {
            $skipped++;
            continue;
        }

        $DB->update_record(
            'local_rtocompliance_students',
            (object) ['id' => $stud->id, 'dateofbirth' => $ts, 'timemodified' => time()]
        );
        $updated++;
    }
    fclose($handle);

    $extra = [];
    if ($skipped > 0) {
        $extra[] = get_string('stu_dobcsv_hasdob', 'local_rtocompliance', $skipped);
    }
    if ($nomatch > 0) {
        $extra[] = get_string('usi_s_dob_nomatch', 'local_rtocompliance', $nomatch);
    }
    if ($baddate > 0) {
        $extra[] = get_string('usi_s_dob_baddate', 'local_rtocompliance', $baddate);
    }
    $msg = $extra
        ? get_string('stu_dobcsv_done_extra', 'local_rtocompliance', (object) ['updated' => $updated, 'extra' => implode(', ', $extra)])
        : get_string('stu_dobcsv_done', 'local_rtocompliance', $updated);
    redirect(
        $redirurl,
        $msg,
        null,
        $updated > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

// SYNC-AVETMISS-FIELDS (v5.9.316): Back-fill sex, indigenousstatus, labourforcestatus,
// highestschoollevel, suburb, statecode from the avetmiss_student staging table into
// local_rtocompliance_students for every student whose profile fields are still at the
// hardcoded '@'/'@@' defaults (i.e. they were enrolled before this fix shipped).
// Matches by clientid — only overwrites fields that are still at "not stated" defaults.
if ($action === 'sync_avetmiss_fields' && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());

    // Load the most-recent staging row per clientid (latest importid wins).
    $stagingrs = $DB->get_recordset_sql(
        "SELECT s.clientid, s.sex, s.suburb, s.state,
                s.indigenousstatus, s.labourforcestatus, s.highestschoollevel,
                s.languageathome, s.countryofbirth, s.disabilityflag, s.prioreducationflag, s.atschoolflag
           FROM {local_rtocompliance_avetmiss_student} s
           JOIN (
                 SELECT clientid, MAX(importid) AS maxid
                   FROM {local_rtocompliance_avetmiss_student}
                  WHERE clientid IS NOT NULL AND clientid <> ''
                  GROUP BY clientid
                ) mx ON mx.clientid = s.clientid AND mx.maxid = s.importid
          WHERE s.clientid IS NOT NULL AND s.clientid <> ''"
    );

    $updated = 0;
    foreach ($stagingrs as $stg) {
        // Find the matching student record.
        $stud = $DB->get_record(
            'local_rtocompliance_students',
            ['clientid' => trim((string)$stg->clientid)],
            'id, sex, indigenousstatus, labourforcestatus, highestschoollevel, suburb, statecode, languageathome, countryofbirth, disabilityflag, prioreducationflag, atschoolflag',
            IGNORE_MISSING
        );
        if (!$stud) {
            continue;
        }

        $upd = (object)['id' => $stud->id];
        $changed = false;

        // Sex: update only if currently '@' (not stated) and staging has M/F/X.
        $sexraw = strtoupper(trim((string)($stg->sex ?? '')));
        if (in_array($sexraw, ['M', 'F', 'X'], true) && (empty($stud->sex) || $stud->sex === '@')) {
            $upd->sex = $sexraw;
            $changed  = true;
        }
        // Indigenous status: update if currently '@' and staging has a real code.
        $indraw = trim((string)($stg->indigenousstatus ?? ''));
        if ($indraw !== '' && $indraw !== '@' && (empty($stud->indigenousstatus) || $stud->indigenousstatus === '@')) {
            $upd->indigenousstatus = $indraw;
            $changed = true;
        }
        // Labour force: update if currently '@@' and staging has a real code.
        $labraw = trim((string)($stg->labourforcestatus ?? ''));
        if ($labraw !== '' && $labraw !== '@@' && (empty($stud->labourforcestatus) || $stud->labourforcestatus === '@@')) {
            $upd->labourforcestatus = $labraw;
            $changed = true;
        }
        // Highest school level: update if currently '@@' and staging has a real code.
        $schlraw = trim((string)($stg->highestschoollevel ?? ''));
        if ($schlraw !== '' && $schlraw !== '@@' && (empty($stud->highestschoollevel) || $stud->highestschoollevel === '@@')) {
            $upd->highestschoollevel = $schlraw;
            $changed = true;
        }
        // Suburb: update if currently blank and staging has a value.
        $suburbraw = trim((string)($stg->suburb ?? ''));
        if ($suburbraw !== '' && empty($stud->suburb)) {
            $upd->suburb = $suburbraw;
            $changed = true;
        }
        // State code: update if currently blank and staging has a value.
        $stateraw = trim((string)($stg->state ?? ''));
        if ($stateraw !== '' && empty($stud->statecode)) {
            $upd->statecode = $stateraw;
            $changed = true;
        }
        // Language at home: update if currently '1201' (default English) and staging has a different real code.
        $langraw = trim((string)($stg->languageathome ?? ''));
        if ($langraw !== '' && !preg_match('/^[@\s]+$/', $langraw) && (empty($stud->languageathome) || $stud->languageathome === '1201')) {
            $upd->languageathome = $langraw;
            $changed = true;
        }
        // Country of birth: update if currently '1101' (default Australia) and staging has a different real code.
        $cntryraw = trim((string)($stg->countryofbirth ?? ''));
        if ($cntryraw !== '' && $cntryraw !== '@@@@' && !preg_match('/^[@\s]+$/', $cntryraw) && (empty($stud->countryofbirth) || $stud->countryofbirth === '1101')) {
            $upd->countryofbirth = $cntryraw;
            $changed = true;
        }
        // Disability flag: update if currently 'N' (default) and staging has 'Y'.
        $disraw = trim((string)($stg->disabilityflag ?? ''));
        if ($disraw === 'Y' && (empty($stud->disabilityflag) || $stud->disabilityflag === 'N')) {
            $upd->disabilityflag = 'Y';
            $changed = true;
        }
        // Prior educational achievement flag: update if currently '@' and staging has a real value.
        $priorraw = trim((string)($stg->prioreducationflag ?? ''));
        if ($priorraw !== '' && $priorraw !== '@' && (empty($stud->prioreducationflag) || $stud->prioreducationflag === '@')) {
            $upd->prioreducationflag = $priorraw;
            $changed = true;
        }
        // At school flag: update only if staging says 'Y' (default is 'N', no reason to overwrite a real 'N').
        $atschraw = trim((string)($stg->atschoolflag ?? ''));
        if ($atschraw === 'Y' && (empty($stud->atschoolflag) || $stud->atschoolflag !== 'Y')) {
            $upd->atschoolflag = 'Y';
            $changed = true;
        }

        if ($changed) {
            $upd->timemodified = time();
            $DB->update_record('local_rtocompliance_students', $upd);
            $updated++;
        }
    }
    $stagingrs->close();

    redirect(
        new moodle_url('/local/rtocompliance/students.php'),
        get_string('stu_avetmiss_done', 'local_rtocompliance', $updated),
        null,
        $updated > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

// SYNC-PROGRAMCODES (v5.9.329): Back-fill programcode on enrolment records where it is
// blank, by walking the Moodle category ancestor chain for each course.
// The RTO's top-level Moodle category name contains the qualification code
// (e.g. "ABC12345 — a Diploma qualification") — any course nested anywhere under
// that category inherits that qualification code. This replaces all previous fallbacks.
if ($action === 'rebuild_course_map' && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());
    $result = local_rtocompliance_seed_course_map();
    $notice = get_string('stu_coursemap_done', 'local_rtocompliance', (object) [
        'inserted' => $result['inserted'],
        'skipped' => $result['skipped'],
        'quals' => count($result['quals_scanned']),
        'url' => '/local/rtocompliance/course_map.php',
    ]);
    \core\notification::success(html_entity_decode($notice));
    redirect(new moodle_url('/local/rtocompliance/students.php'));
}

if ($action === 'sync_programcodes' && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());

    // Load every category once — avoids per-row DB queries during the walk.
    $allcats = $DB->get_records('course_categories', null, '', 'id, name, parent');

    // AVETMISS qual code at start of category name.
    $pcrx = '/^([A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2})(?:\s|$|-|—|:)/u';

    $detectqualcode = function (int $courseid) use ($DB, $allcats, $pcrx): string {
        $course = $DB->get_record('course', ['id' => $courseid], 'category');
        if (!$course) {
            return '';
        }
        $catid   = (int)$course->category;
        $visited = [];
        while ($catid > 0 && !isset($visited[$catid])) {
            $visited[$catid] = true;
            if (!isset($allcats[$catid])) {
                break;
            }
            $cat = $allcats[$catid];
            if (preg_match($pcrx, strtoupper(trim((string)$cat->name)), $m)) {
                return $m[1];
            }
            $catid = (int)$cat->parent;
        }
        return '';
    };

    // Stream all enrolments with blank programcode — use recordset to avoid OOM on large sites.
    $blankrs = $DB->get_recordset_sql(
        "SELECT id, courseid
           FROM {local_rtocompliance_enrolments}
          WHERE programcode IS NULL OR programcode = ''
          ORDER BY courseid ASC"
    );

    $updated     = 0;
    $skipped     = 0;
    $coursecache = [];   // Courseid → detected qual code (avoid duplicate walks)

    foreach ($blankrs as $row) {
        $cid = (int)$row->courseid;
        if (!array_key_exists($cid, $coursecache)) {
            $coursecache[$cid] = $detectqualcode($cid);
        }
        $qualcode = $coursecache[$cid];
        if ($qualcode === '') {
            $skipped++;
            continue;
        }
        $DB->set_field('local_rtocompliance_enrolments', 'programcode', $qualcode, ['id' => $row->id]);
        $updated++;
    }
    $blankrs->close();

    // TASK-46 (v5.9.346): When records were skipped, redirect to the detailed
    // skipped-programcodes report so admins can see which students/courses were
    // affected and take corrective action (Link to QB or Mark as non-VET).
    if ($skipped > 0) {
        redirect(
            new moodle_url('/local/rtocompliance/skipped_programcodes.php', ['updated' => $updated]),
            get_string('stu_pc_partial', 'local_rtocompliance', (object) ['updated' => $updated, 'skipped' => $skipped]),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    redirect(
        new moodle_url('/local/rtocompliance/students.php'),
        get_string('stu_pc_done', 'local_rtocompliance', $updated),
        null,
        $updated > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

$PAGE->set_url(
    new moodle_url(
        '/local/rtocompliance/students.php',
        [
            'filter'  => $filter,
            'state'   => $state,
            'search'  => $search,
            'sort'    => $sort,
            'sortdir' => $sortdir,
        ]
    )
);
$PAGE->set_title(get_string('students', 'local_rtocompliance'));
$PAGE->set_heading(get_string('students', 'local_rtocompliance'));

$PAGE->navbar->add(get_string('pluginname', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/index.php'));
$PAGE->navbar->add(get_string('students', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");
// ── USI Verification setup check ─────────────────────────────────────────────
// Read same config keys used by usi_settings.php so we can detect if
// the API connection (and cert upload) has been done.
$usiapiurl = trim((string) get_config('local_rtocompliance', 'apiurl'));
$usisiteid = trim((string) get_config('local_rtocompliance', 'siteid'));
$usiapikey = trim((string) get_config('local_rtocompliance', 'apikey'));
$usiapiconfigured = ($usiapiurl !== '' && $usisiteid !== '' && $usiapikey !== '');

// Check for a stored cert status flag (set by usi_settings.php on successful upload).
// Falls back to a lightweight /api/usi/status ping when API is connected.
$usicertok = false;
if ($usiapiconfigured) {
    // Quick status ping — short timeout so it doesn't slow the page.
    $curl = new \curl();
    $curl->setHeader([
        'X-Site-Id: ' . $usisiteid,
        'X-Api-Key: ' . $usiapikey,
    ]);
    $resp = $curl->get(
        rtrim($usiapiurl, '/') . '/api/usi/status',
        [],
        ['CURLOPT_TIMEOUT' => 5, 'CURLOPT_CONNECTTIMEOUT' => 3]
    );
    $code = (int)($curl->get_info()['http_code'] ?? 0);
    if ($code === 200 && $resp) {
        $decoded = json_decode($resp, true);
        // Platform returns 'certReady' (not 'hasCert' — hasCert was a typo that
        // caused the banner to show as "not uploaded" even after a successful
        // credential upload). Fixed v5.9.315.
        if (is_array($decoded) && !empty($decoded['certReady'])) {
            $usicertok = true;
            // Cache locally so a transient ping timeout doesn't re-show the banner.
            set_config('usi_cert_uploaded', 1, 'local_rtocompliance');
        }
    }
    // Fallback: trust the locally-cached flag set on last successful upload or ping.
    if (!$usicertok && get_config('local_rtocompliance', 'usi_cert_uploaded')) {
        $usicertok = true;
    }
}

$usisettingsurl = (new moodle_url('/local/rtocompliance/usi_settings.php'))->out(false);

$ctx = [
    'usinotconfigured' => !$usiapiconfigured,
    'usinocert' => $usiapiconfigured && !$usicertok,
    'usisettingsurl' => $usisettingsurl,
    'nameurl' => (new moodle_url('/local/rtocompliance/usi_name_mismatches.php'))->out(false),
];

// ── Site admin exclusion list (used by stats AND the main query below) ────────
// In Moodle, site admins are stored in $CFG->siteadmins (comma-separated IDs),
// NOT in role_assignments. Must be built before the stats queries run.
$siteadminlist = '0';
if (!empty($CFG->siteadmins)) {
    $ids = array_filter(array_map('intval', explode(',', $CFG->siteadmins)));
    if (!empty($ids)) {
        $siteadminlist = implode(',', $ids);
    }
}

// ── Quick Statistics cards ────────────────────────────────────────────────────
// PROBLEM 2 FIX: exclude teacher/manager/admin roles from student count
// so teachers never inflate the headline "Total Students" figure.
$stats = [];
// LEFT JOIN derived-table instead of NOT IN (SELECT ...) — avoids a correlated
// subquery that MySQL re-executes for every outer row; equivalent result, much
// faster on installs with thousands of users.
$stats['total'] = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT u.id)
       FROM {user} u
       LEFT JOIN (
           SELECT DISTINCT ra.userid
             FROM {role_assignments} ra
             JOIN {role} r ON r.id = ra.roleid
            WHERE r.shortname IN ('editingteacher','teacher','manager','coursecreator',
                                  'trainer','assessor','trainerassessor')
               OR r.archetype IN ('editingteacher','teacher','manager')
       ) staff ON staff.userid = u.id
       LEFT JOIN (
           SELECT DISTINCT userid FROM {local_rtocompliance_trainers}
       ) rtoc_trainer ON rtoc_trainer.userid = u.id
      WHERE u.deleted = 0 AND u.suspended = 0
        AND u.id NOT IN ($siteadminlist)
        AND staff.userid IS NULL
        AND rtoc_trainer.userid IS NULL"
);
// Apply same trainer exclusion so "with profile" never exceeds "total students" headline.
$stats['withprofile']     = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT s.userid)
       FROM {local_rtocompliance_students} s
       LEFT JOIN (
           SELECT DISTINCT userid FROM {local_rtocompliance_trainers}
       ) rtoc_trainer ON rtoc_trainer.userid = s.userid
      WHERE rtoc_trainer.userid IS NULL"
);
$stats['complete']        = $DB->count_records('local_rtocompliance_students', ['profilecomplete' => 1]);
$stats['withusi']         = $DB->count_records_sql("SELECT COUNT(*) FROM {local_rtocompliance_students} WHERE usi IS NOT NULL AND usi != ''");
// USI-ONLY-FOR-RECOGNISED (v6.3.36): counted directly rather than as
// withprofile - withusi. The subtraction counted every profiled student without a
// USI, including the ones enrolled solely in non-accredited short courses who do
// not need one, so the tile overstated the real workload and the clamp above was
// papering over the mismatch. Now it counts students who have no USI AND are
// enrolled in at least one nationally recognised program - the actual list of
// people somebody has to chase.
$stats['missing_usi'] = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT s.userid)
       FROM {local_rtocompliance_students} s
       LEFT JOIN (SELECT DISTINCT userid FROM {local_rtocompliance_trainers}) rtoc_trainer
              ON rtoc_trainer.userid = s.userid
      WHERE rtoc_trainer.userid IS NULL
        AND (s.usi IS NULL OR s.usi = '')
        AND " . \local_rtocompliance\local\recognition::usi_required_sql('s')
);

// The students with no USI who do NOT need one - shown so the difference is
// explained rather than looking like records went missing.
$stats['usi_notrequired'] = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT s.userid)
       FROM {local_rtocompliance_students} s
       LEFT JOIN (SELECT DISTINCT userid FROM {local_rtocompliance_trainers}) rtoc_trainer
              ON rtoc_trainer.userid = s.userid
      WHERE rtoc_trainer.userid IS NULL
        AND (s.usi IS NULL OR s.usi = '')
        AND NOT " . \local_rtocompliance\local\recognition::usi_required_sql('s')
);
// DOB-MISSING-USI-FIX (v5.2.88): count of students who have a USI but are missing DOB
// (verification cannot proceed without DOB).
$stats['usi_missing_dob'] = $DB->count_records_sql(
    "SELECT COUNT(*) FROM {local_rtocompliance_students}
      WHERE usi IS NOT NULL AND usi != ''
        AND (dateofbirth IS NULL OR dateofbirth = 0)"
);
// USI-STUCK-PENDING-FIX (v5.9.302): count students whose verification is stuck
// at STATUS_PENDING (3) — transient error (CERT_PENDING/NETWORK_ERROR) from an
// earlier attempt that will be re-tried on the next batch run now that the query
// includes usiverified IN (0, 3).  Shown to the admin as an actionable banner.
$stats['usi_pending_retry'] = $DB->count_records_select(
    'local_rtocompliance_students',
    "usiverified = 3 AND usi IS NOT NULL AND usi != '' AND dateofbirth IS NOT NULL AND dateofbirth != 0"
);
$stats['enrolments']      = $DB->count_records('local_rtocompliance_enrolments');
$stats['certs_issued']    = $DB->count_records('local_rtocompliance_certs', ['status' => 'issued']);
// RPL-CT-COMPETENT-COUNT (v5.9.410): count ALL competent AVETMISS outcomes, not just 20 —
// RPL (51), Credit Transfer (60) and non-assessable-satisfactory (81) are competent too, so
// the "Competency Achieved (Units)" card no longer under-counts RTOs that use RPL/CT.
$stats['competent_units'] = $DB->count_records_sql(
    "SELECT COUNT(*) FROM {local_rtocompliance_enrolments} WHERE outcomeidentifier IN ('20','51','60','81')"
);

$iconusers   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>';
$icondoc     = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>';
$iconcheck   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>';
$iconkey     = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg>';
$iconalert   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>';
$iconbook    = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>';
$iconaward   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>';
$iconbar     = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>';

$summarystats = [
    [
        'label' => get_string('total_students', 'local_rtocompliance'),
        'value' => $stats['total'],
        'color' => 'blue',
        'icon' => $iconusers,
        'tip' => get_string('stat_tipeverylearneronrecordherecurrentand', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_studentswithavetmissprofile', 'local_rtocompliance'),
        'value' => $stats['withprofile'],
        'color' => 'purple',
        'icon' => $icondoc,
        'tip' => get_string('stat_tiplearnerswhohaveanationalvetdatapro', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stu_stat_complete', 'local_rtocompliance'),
        'value' => $stats['complete'],
        'color' => 'green',
        'icon' => $iconcheck,
        'tip' => get_string('stat_tipprofileswitheverymandatoryreportin', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stu_stat_usirecorded', 'local_rtocompliance'),
        'value' => $stats['withusi'],
        'color' => 'amber',
        'icon' => $iconkey,
        'tip' => get_string('stat_tiplearnerswhohaveausionfiletheusiist', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_programsunclassified', 'local_rtocompliance'),
        'value' => \local_rtocompliance\local\recognition::count_by_state()[\local_rtocompliance\local\recognition::STATE_UNKNOWN],
        'color' => 'amber',
        'icon' => $iconalert,
        'tip' => get_string('stat_tipprogramcodesnobodyhasclassifiedyet', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_usinotrequired', 'local_rtocompliance'),
        'value' => $stats['usi_notrequired'],
        'color' => 'slate',
        'icon' => $iconalert,
        'tip' => get_string('stat_tiplearnerswithnousiwhodonotneedonebe', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_usimissing', 'local_rtocompliance'),
        'value' => $stats['missing_usi'],
        'color' => $stats['missing_usi'] > 0 ? 'rose' : 'green',
        'icon' => $iconalert,
        'tip' => get_string('stat_tiplearnerswithnousiwhoneedoneastuden', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_usihasnodobcantverify', 'local_rtocompliance'),
        'value' => $stats['usi_missing_dob'],
        'color' => $stats['usi_missing_dob'] > 0 ? 'rose' : 'green',
        'icon' => $iconalert,
        'tip' => get_string('stat_tiplearnerswhohaveausibutnodateofbirt', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_totalenrolments', 'local_rtocompliance'),
        'value' => $stats['enrolments'],
        'color' => 'blue',
        'icon' => $iconbook,
        'tip' => get_string('stat_tipcountofeveryenrolmentrecordonelear', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_certificatesissued', 'local_rtocompliance'),
        'value' => $stats['certs_issued'],
        'color' => 'green',
        'icon' => $iconaward,
        'tip' => get_string('stat_tiptestamursandstatementsalreadyissue', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_competencyachievedunits', 'local_rtocompliance'),
        'value' => $stats['competent_units'],
        'color' => 'amber',
        'icon' => $iconbar,
        'tip' => get_string('stat_tipnumberofindividualunitslearnershav', 'local_rtocompliance'),
    ],
];
$ctx['statcards'] = local_rtocompliance_render_stat_cards($summarystats);

$filteropts = [
    'all' => get_string('allstudents', 'local_rtocompliance'),
    'incomplete' => get_string('incompleteonly', 'local_rtocompliance'),
    'nousi' => get_string('missingusionly', 'local_rtocompliance'),
    'usiverified' => get_string('stu_f_usiverified', 'local_rtocompliance'),
    'usiunverified' => get_string('stu_f_usiunverified', 'local_rtocompliance'),
    'usifailed' => get_string('stu_f_usifailed', 'local_rtocompliance'),
    'usimissingdob' => get_string('stu_f_usimissingdob', 'local_rtocompliance'),
    'suspended' => get_string('stu_f_suspended', 'local_rtocompliance'),
];
$ctx['filteropts'] = [];
foreach ($filteropts as $k => $lbl) {
    $ctx['filteropts'][] = ['value' => $k, 'label' => $lbl, 'selected' => ($filter === $k)];
}
$states = avetmiss_codes::get_state_codes();
$ctx['stateopts'] = [];
foreach ($states as $code => $name) {
    $ctx['stateopts'][] = ['value' => $code, 'label' => $name, 'selected' => ($state === $code)];
}
$ctx['search'] = $search;

// DOB-FROM-NAT: Show a "Sync DOBs from NAT" button when any students are missing DOB.
// This one-click backfill reads all previously uploaded NAT00080 data and writes
// dateofbirth into every student record that is currently missing it.
if ($stats['usi_missing_dob'] > 0) {
    $syncurl      = new moodle_url(
        '/local/rtocompliance/students.php',
        [
            'action'  => 'sync_dobs_from_nat',
            'sesskey' => sesskey(),
        ]
    );
    $importurl = new moodle_url('/local/rtocompliance/data_import.php');
    // Check whether any NAT00080 data has been previously uploaded so we can
    // tailor the message: if there is no NAT data yet, the Sync button is useless
    // and we should lead with the Upload link instead.
    $hasnatdata = $DB->record_exists('local_rtocompliance_avetmiss_student', []);
    if ($hasnatdata) {
        $dobmsg = $stats['usi_missing_dob'] . ' student(s) have a USI but no date of birth — USI verification will be skipped. '
            . 'Click <strong>Sync DOBs</strong> to fill from your uploaded NAT00080 data, '
            . 'or <strong>Upload NAT00080</strong> if you have a newer export.';
    } else {
        $dobmsg = $stats['usi_missing_dob'] . ' student(s) have a USI but no date of birth — USI verification will be skipped. '
            . 'Upload a NAT00080 file first, then click <strong>Sync DOBs</strong> to automatically fill their date of birth.';
    }
    // INLINE-NAT-UPLOAD (v5.9.307): the DOB-sync bar carries an inline file upload form
    // (POSTs to students.php?action=upload_nat_dobs) so the admin can pick a NAT00080 file
    // right here, plus the simple DOB CSV round-trip (v6.2.21).
    $ctx['dobbar'] = [
        'msg' => get_string(
            $hasnatdata ? 'stu_dob_msg_nat' : 'stu_dob_msg_nonat',
            'local_rtocompliance',
            $stats['usi_missing_dob']
        ),
        'uploadurl' => (new moodle_url('/local/rtocompliance/students.php'))->out(false),
        'sesskey' => sesskey(),
        'syncurl' => $hasnatdata ? $syncurl->out(false) : '',
        'csvurl' => (new moodle_url(
            '/local/rtocompliance/students.php',
            ['action' => 'export_dob_csv', 'sesskey' => sesskey()]
        ))->out(false),
    ];
}

// SYNC-AVETMISS-FIELDS (v5.9.316): Show a "Sync AVETMISS Fields" button when NAT data
// has been imported but student profiles still have the hardcoded '@'/'@@' defaults
// for sex, indigenous status, labour force, school level, suburb or state code.
//
// AVETMISS-COLUMN-GUARD (v5.9.328): indigenousstatus / labourforcestatus /
// highestschoollevel were added to local_rtocompliance_avetmiss_student in
// v5.9.316.  On sites where Moodle's upgrade notification has not yet been
// triggered the columns don't exist yet, which threw "Error reading from
// database" and crashed the entire students.php page.  Wrap both queries in
// a try-catch so the page degrades gracefully — the sync banner is simply
// hidden until after the admin visits Site Administration → Notifications.
$hasnatwithdemo   = false;
$needsavetmisssync = false;
try {
    $hasnatwithdemo = $DB->record_exists_sql(
        "SELECT 1 FROM {local_rtocompliance_avetmiss_student}
          WHERE (indigenousstatus IS NOT NULL AND indigenousstatus <> '')
             OR (labourforcestatus IS NOT NULL AND labourforcestatus <> '')
             OR (highestschoollevel IS NOT NULL AND highestschoollevel <> '')
             OR (sex IS NOT NULL AND sex <> '' AND sex <> '@')
         LIMIT 1"
    );
    if ($hasnatwithdemo) {
        $needsavetmisssync = $DB->record_exists_sql(
            "SELECT 1 FROM {local_rtocompliance_students}
              WHERE (indigenousstatus = '@' OR indigenousstatus IS NULL)
                AND clientid IS NOT NULL AND clientid <> ''
             LIMIT 1"
        );
    }
} catch (\dml_exception $e) {
    // Columns not yet added (upgrade pending) — skip the sync banner silently.
    $hasnatwithdemo   = false;
    $needsavetmisssync = false;
}
if ($needsavetmisssync) {
    $syncavetmissurl = new moodle_url(
        '/local/rtocompliance/students.php',
        [
            'action'  => 'sync_avetmiss_fields',
            'sesskey' => sesskey(),
        ]
    );
    $ctx['avetmissurl'] = $syncavetmissurl->out(false);
}

// COURSE-MAP-TABLE (v5.9.335): Show a banner prompting the admin to seed the course map
// if the table is empty. When the table is not seeded, completion detection falls back
// to the old runtime regex walk — correct but slower. Once seeded, all paths are fast.
try {
    $coursemapempty = $DB->get_manager()->table_exists('local_rtocompliance_course_map')
        && !$DB->record_exists('local_rtocompliance_course_map', []);
} catch (\Throwable $e) {
    $coursemapempty = false;
}
if ($coursemapempty) {
    $rebuildurl = new moodle_url(
        '/local/rtocompliance/students.php',
        [
            'action'  => 'rebuild_course_map',
            'sesskey' => sesskey(),
        ]
    );
    $ctx['coursemapurl'] = $rebuildurl->out(false);
    $ctx['coursemapviewurl'] = '/local/rtocompliance/course_map.php';
}

// SYNC-PROGRAMCODES (v5.9.329 / updated v5.9.346): Show a banner when enrolment records
// have a blank programcode — these students will not appear as completers in
// generate_qual_certs.php SOURCE 2, so certificates cannot be generated for them.
// TASK-46 (v5.9.346): exclude vetflag='N' enrolments — those have been explicitly
// marked non-VET by the admin via the skipped-programcodes report and do not need
// a qualification code.
$hasblankprogramcodes = false;
try {
    $hasblankprogramcodes = $DB->record_exists_sql(
        "SELECT 1 FROM {local_rtocompliance_enrolments}
          WHERE (programcode IS NULL OR programcode = '')
            AND courseid IS NOT NULL AND courseid > 0
            AND (vetflag IS NULL OR vetflag != 'N')
         LIMIT 1"
    );
} catch (\dml_exception $e) {
    $hasblankprogramcodes = false;
}
if ($hasblankprogramcodes) {
    $syncpcurl     = new moodle_url(
        '/local/rtocompliance/students.php',
        [
            'action'  => 'sync_programcodes',
            'sesskey' => sesskey(),
        ]
    );
    $skippedrpturl = new moodle_url('/local/rtocompliance/skipped_programcodes.php');
    $ctx['pcbar'] = [
        'syncurl' => $syncpcurl->out(false),
        'reporturl' => $skippedrpturl->out(false),
        'repairurl' => (new moodle_url('/local/rtocompliance/repair_programcodes.php'))->out(false),
    ];
}

// USI-STUCK-PENDING-FIX (v5.9.302): Show a "Retry pending USI verifications" button
// when students are stuck at usiverified=3 (CERT_PENDING or transient error). These
// students have a USI and DOB but were never successfully verified because the machine
// credential was not yet active when the batch last ran. Resetting them to usiverified=0
// causes the next scheduled batch to re-attempt them automatically.
if ($stats['usi_pending_retry'] > 0) {
    $retryurl = new moodle_url(
        '/local/rtocompliance/students.php',
        [
            'action'  => 'retry_pending_usi',
            'sesskey' => sesskey(),
        ]
    );
    $ctx['retrybar'] = [
        'msg' => get_string('stu_retry_msg', 'local_rtocompliance', $stats['usi_pending_retry']),
        'url' => $retryurl->out(false),
    ];
}

// Exclude site administrators (stored in $CFG->siteadmins, not in role_assignments)
// $siteadminlist already built at top of file (before stats queries).

// FIX-SUSPENDED-ACCOUNTS (v5.2.38): Include u.suspended in SELECT so rows
// can be badged; use :suspendedfilter param so the WHERE clause works for
// both the normal view (0 = active only) and the "Suspended accounts" filter (1).
$suspendedfilter = ($filter === 'suspended') ? 1 : 0;

$sql = "SELECT u.id, u.firstname, u.lastname, u.username, u.email,
               u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
               u.suspended,
               s.id as profileid, s.usi, s.usiverified, s.usiverifieddate, s.usiexempt, s.profilecomplete,
               s.firstname AS rtofirstname, s.lastname AS rtolastname,
               s.statecode, s.postcode, s.suburb, s.dateofbirth,
               suit.id as suitabilityid, suit.status as suitabilitystatus
        FROM {user} u
        LEFT JOIN {local_rtocompliance_students} s ON s.userid = u.id
        LEFT JOIN (
            SELECT userid, MAX(id) AS maxid
              FROM {local_rtocompliance_suitability}
             GROUP BY userid
        ) lsuit ON lsuit.userid = u.id
        LEFT JOIN {local_rtocompliance_suitability} suit ON suit.id = lsuit.maxid
        LEFT JOIN (
            SELECT DISTINCT ra.userid
              FROM {role_assignments} ra
              JOIN {role} r ON r.id = ra.roleid
             WHERE r.shortname IN ('editingteacher','teacher','manager','coursecreator',
                                   'trainer','assessor','trainerassessor')
                OR r.archetype IN ('editingteacher','teacher','manager')
        ) staff ON staff.userid = u.id
        LEFT JOIN (
            SELECT DISTINCT userid FROM {local_rtocompliance_trainers}
        ) rtoc_trainer ON rtoc_trainer.userid = u.id
        WHERE u.deleted = 0 AND u.suspended = :suspendedfilter
          AND u.id NOT IN ($siteadminlist)
          AND staff.userid IS NULL
          AND rtoc_trainer.userid IS NULL";

$params = ['suspendedfilter' => $suspendedfilter];

if (!empty($search)) {
    // FIX-SEARCH-FULLNAME (v5.9.80): also match "Firstname Lastname" and "Lastname Firstname"
    // so full-name searches return results (previously only single-field searches worked).
    $fullnamefwd = $DB->sql_concat('u.firstname', "' '", 'u.lastname');
    $fullnamerev = $DB->sql_concat('u.lastname', "' '", 'u.firstname');
    // Escape LIKE wildcards so a search for "%" or "_" remains a literal search
    // term rather than broadening the existing name/email/USI search.
    $searchlike = '%' . $DB->sql_like_escape($search) . '%';
    $searchsql  = $DB->sql_like('u.firstname', ':search1', false, false);
    $searchsql .= ' OR ' . $DB->sql_like('u.lastname', ':search2', false, false);
    $searchsql .= ' OR ' . $DB->sql_like('u.email', ':search3', false, false);
    $searchsql .= ' OR ' . $DB->sql_like('s.usi', ':search4', false, false);
    $searchsql .= ' OR ' . $DB->sql_like($fullnamefwd, ':search5', false, false);
    $searchsql .= ' OR ' . $DB->sql_like($fullnamerev, ':search6', false, false);
    $searchsql .= ' OR ' . $DB->sql_like('u.username', ':search7', false, false);
    $sql .= " AND ($searchsql)";
    $params['search1'] = $searchlike;
    $params['search2'] = $searchlike;
    $params['search3'] = $searchlike;
    $params['search4'] = $searchlike;
    $params['search5'] = $searchlike;
    $params['search6'] = $searchlike;
    $params['search7'] = $searchlike;
}

if ($filter === 'incomplete') {
    $sql .= " AND (s.profilecomplete = 0 OR s.profilecomplete IS NULL)";
} else if ($filter === 'nousi') {
    // USI-ONLY-FOR-RECOGNISED (v6.3.36): a USI attaches to nationally recognised
    // training, so a student enrolled only in non-accredited or not-yet-classified
    // programs is no longer listed here. On one live site 1,064 of a 1,875-strong
    // no-USI list were people who never needed one - 57% of the backlog was noise,
    // and the real 811 were buried in it.
    $sql .= " AND (s.usi IS NULL OR s.usi = '')";
    $sql .= " AND " . \local_rtocompliance\local\recognition::usi_required_sql('s');
} else if ($filter === 'usiverified') {
    $sql .= " AND s.usiverified = 1";
} else if ($filter === 'usiunverified') {
    // USI-PENDING-FILTER-FIX (v5.9.304): previously only showed usiverified=0; students
    // stuck at usiverified=3 (STATUS_PENDING — transient error on first attempt) were
    // invisible in the "Unverified USI" view even though they still need verification.
    $sql .= " AND s.usi IS NOT NULL AND s.usi != '' AND s.usiverified IN (0, 3)";
} else if ($filter === 'usifailed') {
    $sql .= " AND s.usiverified = 2";
} else if ($filter === 'usimissingdob') {
    // DOB-MISSING-USI-FIX (v5.2.88): students who have a USI but are missing DOB.
    $sql .= " AND s.usi IS NOT NULL AND s.usi != '' AND (s.dateofbirth IS NULL OR s.dateofbirth = 0)";
}

if (!empty($state)) {
    $sql .= " AND s.statecode = :state";
    $params['state'] = $state;
}

$countsql   = "SELECT COUNT(DISTINCT u.id) " . substr($sql, strpos($sql, 'FROM'));
$totalcount = $DB->count_records_sql($countsql, $params);

// SORT: build ORDER BY from user-selected column + direction.
$sortsqldir = ($sortdir === 'desc') ? 'DESC' : 'ASC';
if ($sort === 'name') {
    $sql .= " ORDER BY u.lastname $sortsqldir, u.firstname $sortsqldir";
} else {
    $sql .= " ORDER BY u.lastname ASC, u.firstname ASC";
}

$students = $DB->get_records_sql($sql, $params, $page * $perpage, $perpage);

// Load TAS options for the bulk-send bar
$tasrecords = $DB->get_records_sql(
    "SELECT id, qualificationcode, qualificationname
       FROM {local_rtocompliance_tas}
      WHERE status IN ('approved','review')
        AND entryrequirements IS NOT NULL AND entryrequirements != ''
      ORDER BY qualificationcode",
    []
);
$tasoptionsbulk = [];
foreach ($tasrecords as $t) {
    $tasoptionsbulk[$t->id] = get_string(
        'stu_tasopt',
        'local_rtocompliance',
        (object) ['code' => $t->qualificationcode, 'name' => $t->qualificationname]
    );
}

// ── Bulk action bar ────────────────────────────────────────────────────────────
$bulkformurl = (new moodle_url(
    '/local/rtocompliance/suitability_bulk.php',
    [
        'action'  => 'bulk_send',
        'sesskey' => sesskey(),
    ]
))->out(false);

$fillgapsurl = (new moodle_url(
    '/local/rtocompliance/suitability_bulk.php',
    [
        'action' => 'fill_gaps',
    ]
))->out(false);

$ctx['tasopts'] = [];
foreach ($tasoptionsbulk as $tid => $tlabel) {
    $ctx['tasopts'][] = ['value' => $tid, 'label' => $tlabel];
}
$ctx['hastas'] = !empty($tasoptionsbulk);
$ctx['fillgapsurl'] = $fillgapsurl;
// BULK-UNSUSPEND (v5.2.72): Show "Activate Selected" button when viewing suspended accounts.
$ctx['showactivate'] = ($filter === 'suspended');
// Hidden bulk-send form (submitted via JS).
$ctx['bulkformurl'] = $bulkformurl;
// Student action form (v5.2.78): wraps the table so students[] checkboxes POST natively
// when "Activate Selected Accounts" is clicked — no JS form-building.
$ctx['actionurl'] = (new moodle_url('/local/rtocompliance/students.php'))->out(false);
$ctx['sesskey'] = sesskey();

// ── Student table ─────────────────────────────────────────────────────────────
// Sortable "Name" column header.
$namenextdir   = ($sort === 'name' && $sortdir === 'asc') ? 'desc' : 'asc';
$ctx['namesorturl'] = (new moodle_url(
    '/local/rtocompliance/students.php',
    [
        'filter'  => $filter,
        'state'   => $state,
        'search'  => $search,
        'sort'    => 'name',
        'sortdir' => $namenextdir,
        'page'    => 0,
    ]
))->out(false);
$ctx['sortasc'] = ($sort === 'name' && $sortdir === 'asc');
$ctx['sortdesc'] = ($sort === 'name' && $sortdir === 'desc');

$rows = [];
foreach ($students as $student) {
    $editurl  = new moodle_url('/local/rtocompliance/student_profile.php', ['userid' => $student->id]);
    $enrolurl = new moodle_url('/local/rtocompliance/student_enrolments.php', ['userid' => $student->id]);
    $row = [
        'id' => (int) $student->id,
        // Display as "Surname, Firstname" so the list reads surname-first.
        'fullname' => get_string(
            'stu_namefmt',
            'local_rtocompliance',
            (object) ['last' => trim($student->lastname), 'first' => trim($student->firstname)]
        ),
        'editurl' => $editurl->out(false),
        'username' => (string) $student->username,
        'email' => (string) $student->email,
        'statename' => !empty($student->statecode) ? ($states[$student->statecode] ?? $student->statecode) : '',
    ];
    $namecomparison = \local_rtocompliance\local\student_name_comparison::compare_values(
        $student->rtofirstname,
        $student->rtolastname,
        $student->firstname,
        $student->lastname
    );
    $row['namemismatch'] = !empty($namecomparison['mismatch']);
    $row['nameediturl'] = (new moodle_url(
        '/local/rtocompliance/student_profile.php',
        ['userid' => $student->id],
        'id_firstname'
    ))->out(false);

    // ── USI cell: rich verification status display (shared with the USI verify web service).
    $usirecord = (object) [
        'usi' => $student->usi,
        'usiverified' => $student->usiverified,
        'usiverifieddate' => $student->usiverifieddate,
        'usiexempt' => $student->usiexempt,
        'dateofbirth' => $student->dateofbirth,
    ];
    $row['usicell'] = \local_rtocompliance\local\endpoints\usi_verify::usi_cell_context($usirecord, (int) $student->profileid);

    // Profile status badge.
    if (!empty($student->suspended)) {
        $row['status'] = ['cls' => 'badge-danger', 'text' => get_string('stu_suspended', 'local_rtocompliance'),
            'tip' => get_string('stu_suspended_tip', 'local_rtocompliance')];
    } else if ($student->profileid && $student->profilecomplete) {
        $row['status'] = ['cls' => 'badge-success', 'text' => get_string('complete', 'local_rtocompliance'),
            'tip' => get_string('stu_complete_tip', 'local_rtocompliance')];
    } else if ($student->profileid) {
        $row['status'] = ['cls' => 'badge-warning', 'text' => get_string('incomplete', 'local_rtocompliance'),
            'tip' => get_string('stu_incomplete_tip', 'local_rtocompliance')];
    } else {
        $row['status'] = ['cls' => 'badge-secondary', 'text' => get_string('noprofile', 'local_rtocompliance'),
            'tip' => get_string('stu_noprofile_tip', 'local_rtocompliance')];
    }

    // FIX-SUSPENDED-UNSUSPEND (v5.2.38): for suspended accounts show an Unsuspend button
    // instead of the normal Actions menu (suspended users can't be enrolled/edited anyway).
    $row['suspended'] = !empty($student->suspended);
    if ($row['suspended']) {
        $row['unsuspendurl'] = (new moodle_url(
            '/local/rtocompliance/students.php',
            [
                'action'       => 'unsuspend',
                'actionuserid' => $student->id,
                'sesskey'      => sesskey(),
            ]
        ))->out(false);
    } else {
        // Body-appended custom menu (rtoc-act-btn) — escapes overflow/transform clipping.
        $row['enrolurl'] = $enrolurl->out(false);
        $row['certsurl'] = (new moodle_url('/local/rtocompliance/mycerts.php', ['userid' => $student->id]))->out(false);
        $row['resultsurl'] = $enrolurl->out(false);
    }

    // Suitability column + checkbox logic.
    // BUG-MAY1-AUDIT #8 (v4.2.44): hide the send button when the row obviously cannot
    // receive email (no address, root@localhost, or guest user id 1).
    $cannotemail = empty($student->email)
        || strpos($student->email, '@') === false
        || $student->email === 'root@localhost'
        || (int)$student->id === 1;
    $cbdisabled = false;
    $suit = [];
    $sendurl = (new moodle_url('/local/rtocompliance/suitability_send.php', ['userid' => $student->id]))->out(false);
    if ($cannotemail) {
        $suit['noemail'] = true;
    } else if (empty($student->suitabilityid)) {
        $suit['sendurl'] = $sendurl;
    } else {
        $viewurl = (new moodle_url('/local/rtocompliance/suitability_view.php', ['id' => $student->suitabilityid]))->out(false);
        $ststatus = $student->suitabilitystatus;
        if ($ststatus === 'pending') {
            $suit['badge'] = ['cls' => 'badge-info', 'text' => get_string('suitability_status_pending', 'local_rtocompliance'),
                'tip' => get_string('stu_suit_pending_tip', 'local_rtocompliance')];
            $suit['link'] = [
                'url' => (new moodle_url(
                    '/local/rtocompliance/suitability_send.php',
                    [
                        'userid'   => $student->id,
                        'resendid' => $student->suitabilityid,
                        'sesskey'  => sesskey(),
                    ]
                ))->out(false),
                'cls' => 'btn-outline-secondary',
                'text' => get_string('suitability_resend', 'local_rtocompliance'),
                'tip' => get_string('stu_suit_resend_tip', 'local_rtocompliance'),
            ];
        } else if ($ststatus === 'suitable') {
            $cbdisabled = true;
            $suit['badge'] = ['cls' => 'badge-success', 'text' => get_string('suitability_status_suitable', 'local_rtocompliance'),
                'tip' => get_string('stu_suit_suitable_tip', 'local_rtocompliance')];
            $suit['link'] = ['url' => $viewurl, 'cls' => 'btn-outline-success', 'text' => get_string('view'),
                'tip' => get_string('stu_suit_view_tip', 'local_rtocompliance')];
        } else if ($ststatus === 'not_suitable') {
            $suit['badge'] = ['cls' => 'badge-danger', 'text' => get_string('suitability_status_not_suitable', 'local_rtocompliance'),
                'tip' => get_string('stu_suit_notsuitable_tip', 'local_rtocompliance')];
            $suit['link'] = ['url' => $viewurl, 'cls' => 'btn-outline-danger',
                'text' => get_string('suitability_view_override', 'local_rtocompliance'),
                'tip' => get_string('stu_suit_override_view_tip', 'local_rtocompliance')];
        } else if ($ststatus === 'override_suitable') {
            $cbdisabled = true;
            $suit['badge'] = ['cls' => 'badge-warning', 'text' => get_string('suitability_status_override', 'local_rtocompliance'),
                'tip' => get_string('stu_suit_override_tip', 'local_rtocompliance')];
            $suit['link'] = ['url' => $viewurl, 'cls' => 'btn-outline-warning', 'text' => get_string('view'),
                'tip' => get_string('stu_suit_overridden_view_tip', 'local_rtocompliance')];
        } else {
            $suit['sendurl'] = $sendurl;
        }
    }
    $row['suit'] = $suit;
    $row['cbdisabled'] = $cbdisabled;
    $rows[] = $row;
}
$ctx['rows'] = $rows;
$ctx['hasrows'] = !empty($rows);
$ctx['noresults'] = empty($rows) ? $OUTPUT->notification(get_string('noresults'), \core\output\notification::NOTIFY_INFO) : '';
$ctx['pagingbar'] = !empty($rows) ? $OUTPUT->paging_bar($totalcount, $page, $perpage, $PAGE->url) : '';

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('student_records', 'local_rtocompliance'), null, null, 'students');
echo $OUTPUT->render_from_template('local_rtocompliance/students', $ctx);

// ── JS for checkboxes + bulk send ─────────────────────────────────────────────
$PAGE->requires->js_call_amd('local_rtocompliance/students', 'init', [[
    'selecttas' => get_string('suitability_bulk_select_tas', 'local_rtocompliance'),
    'noneselected' => get_string('suitability_bulk_none_selected', 'local_rtocompliance'),
    'selectone' => get_string('students_js_selectone', 'local_rtocompliance'),
    'activate' => get_string('students_js_activate', 'local_rtocompliance'),
    'verifying' => get_string('students_js_verifying', 'local_rtocompliance'),
    'unreachable' => get_string('students_js_unreachable', 'local_rtocompliance'),
    'failed' => get_string('students_js_failed', 'local_rtocompliance'),
    'rtoname' => get_string('students_js_rtoname', 'local_rtocompliance'),
    'moodlename' => get_string('students_js_moodlename', 'local_rtocompliance'),
]]);

echo $OUTPUT->footer();
