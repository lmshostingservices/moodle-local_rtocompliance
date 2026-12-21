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
 * RTO Compliance plugin — usi_settings.php.
 *
 * CREDENTIAL-BROKER (v5.9.452, doc corrected v6.2.46): the myID Machine Credential
 * (.p12/.pfx keystore) and its passphrase are stored ONLY on the lms-labs.com platform and
 * are NEVER written to this Moodle site's database or disk. This page shows the live
 * verification status pulled from the platform, and — via the self-service upload form
 * (v6.2.18) — lets an admin send a new credential to the platform: the keystore/passphrase
 * are read into memory, forwarded to the platform in the request, and immediately wiped;
 * they pass THROUGH Moodle in memory only, never persisted. The plugin verifies USIs by
 * calling the platform (POST /api/usi/verify), which signs each lookup against this site's
 * TOID.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/filelib.php'); // Ensure the \curl class is loaded for the status call.
require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

// This page is registered as an admin external page (local_rtocompliance_usi_pertenant) in
// settings.php, so it MUST be set up with admin_externalpage_setup() — that is what lets the admin
// navigation / left menu resolve it and provides login, capability, context and the admin layout in
// one call. Doing manual require_login()/set_pagelayout('admin') here instead caused the page to
// error when opened from the admin tree.
admin_externalpage_setup('local_rtocompliance_usi_pertenant');
$systemcontext = context_system::instance();


// ── USI STUDENT DASHBOARD (v6.2.17) ──────────────────────────────────────────
// A dedicated, filterable/searchable/paginated USI student table lives on this
// page (below the credential status panel) so an admin can see verification
// coverage at a glance, re-verify everyone, and export the students who still
// need a date of birth — all without leaving the USI Verification page.
$usifilter = optional_param('usifilter', 'all', PARAM_ALPHA);
$usisearch = trim((string) optional_param('usisearch', '', PARAM_TEXT));
$usipage   = optional_param('usipage', 0, PARAM_INT);
$usiaction = optional_param('usiaction', '', PARAM_ALPHA);
$usiexport = optional_param('usiexport', '', PARAM_ALPHA);
// USI-CAT-COURSE-FILTER (v6.2.32): scope the USI view to a Moodle course category
// (including its subcategories) and/or a specific course, via enrolments.
$usicat    = optional_param('usicat', 0, PARAM_INT);
// SUBCATEGORY-FILTER (v6.3.3): RTOs nest their Moodle tree qualification → intake/year →
// unit, so a single top-level category can hold hundreds of courses (240 in one of them
// on this site). Jumping straight from Category to Course made the Course dropdown
// unusable. The Category list is now top-level only, with a Sub-category step between.
$usisubcat = optional_param('usisubcat', 0, PARAM_INT);
$usicourse = optional_param('usicourse', 0, PARAM_INT);
// USI-COURSE-CLASSIFICATION: classify a student's population by recorded
// course recognition and valid Qual Builder/course-map unit evidence. "All"
// remains the backwards-compatible default and includes unclassified courses.
$usiclass = \local_rtocompliance\usi\student_scope::normalise_classification(
    optional_param('usiclass', 'all', PARAM_ALPHA)
);
// PERPAGE-SELECTOR (v6.3.0): let the admin choose how many students to show per page.
// Anything outside the allowed set falls back to 50 so a hand-edited URL can never
// ask the database for an unbounded result set.
$usiperpageopts = [25, 50, 100, 200];
$usiperpage = optional_param('usiperpage', 50, PARAM_INT);
if (!in_array($usiperpage, $usiperpageopts, true)) {
    $usiperpage = 50;
}

// SORTABLE-COLUMNS (v6.3.0): read here, above the export handlers, so a CSV or PDF
// download comes out in the same order as the table the admin is looking at.
// The sort key is whitelisted and the direction coerced — nothing user-supplied
// is ever interpolated into the ORDER BY clause.
$usisort = optional_param('usisort', 'name', PARAM_ALPHA);
$usidir  = (strtoupper(optional_param('usidir', 'ASC', PARAM_ALPHA)) === 'DESC') ? 'DESC' : 'ASC';
$usisortcols = [
    'name'     => get_string('usi_s_col_name', 'local_rtocompliance'),
    'email'    => get_string('usi_s_col_email', 'local_rtocompliance'),
    'clientid' => get_string('usi_s_col_clientid', 'local_rtocompliance'),
    'username' => get_string('usi_s_col_username', 'local_rtocompliance'),
    'usi'      => get_string('usi_s_col_usi', 'local_rtocompliance'),
    'dob'      => get_string('usi_s_col_dob', 'local_rtocompliance'),
    'status'   => get_string('usi_s_col_status', 'local_rtocompliance'),
    'vdate'    => get_string('usi_s_col_vdate', 'local_rtocompliance'),
];
if (!isset($usisortcols[$usisort])) {
    $usisort = 'name';
}
switch ($usisort) {
    // USERNAME-SORT (v6.3.32): the Moodle username column added alongside the
    // username search needs a sort of its own, or it is the one column on the
    // table whose header does nothing.
    case 'username':
        $usiorderby = "u.username $usidir, u.lastname ASC";
        break;
    case 'email':
        $usiorderby = "u.email $usidir";
        break;
    case 'clientid':
        $usiorderby = "s.clientid $usidir, u.lastname ASC";
        break;
    case 'usi':
        $usiorderby = "s.usi $usidir, u.lastname ASC";
        break;
    case 'dob':
        $usiorderby = "s.dateofbirth $usidir, u.lastname ASC";
        break;
    case 'status':
        $usiorderby = "s.usiverified $usidir, u.lastname ASC";
        break;
    case 'vdate':
        $usiorderby = "s.usiverifieddate $usidir, u.lastname ASC";
        break;
    default
        :         $usiorderby = "u.lastname $usidir, u.firstname $usidir";
        break;
}

// USI-RULE-DATE-FILTER (v6.3.1): the Unique Student Identifier became mandatory for
// nationally recognised training from 1 January 2015. A student whose training activity
// finished before that date was never required to hold a USI, and chasing them is wasted
// effort — but they still sit in the "No USI recorded" bucket and inflate it badly
// (on a long-running RTO that bucket is mostly historical students).
//
// This filter separates the two populations using the AVETMISS training activity dates on
// local_rtocompliance_enrolments, which is the correct basis: the rule keys off WHEN the
// training happened, not the student's age or when their record was created.
$usirule = optional_param('usirule', 'all', PARAM_ALPHA);
if (!in_array($usirule, ['all', 'post', 'pre', 'undated'], true)) {
    $usirule = 'all';
}
// Server-local midnight on 1 Jan 2015. make_timestamp() honours the site's timezone, so
// an activity that started on 1 Jan 2015 local time is counted as on-or-after the rule.
$usirulecutoff = make_timestamp(2015, 1, 1, 0, 0, 0);

$usisvc = new \local_rtocompliance\usi\usi_verification_service();
$usiscope = new \local_rtocompliance\usi\student_scope($DB, $usirulecutoff);

// Shared WHERE builder — the table view and every CSV export run the SAME
// filter/search logic so an export always matches exactly what is on screen.
$usibuildwhere = function (string $filter, string $search, int $catid = 0, int $courseid = 0,
                              string $usirule = 'all', int $subcatid = 0,
                              string $classification = 'all') use ($usiscope) {
    return $usiscope->build_where(
        $filter, $search, $catid, $courseid, $usirule, $subcatid, $classification
    );
};

// SCOPED-STATS (v6.3.0): the stat cards used to come from
// usi_verification_service::get_verification_stats(), which counts the WHOLE site and
// ignores the Category / Course / Search scope — so the cards never moved when the
// admin filtered, and "Not yet verified" silently included every student with no USI
// at all (it counted usiverified = 0 outright), which is why that card could read
// higher than "Students with a USI".
//
// This closure recomputes all seven buckets in a single grouped query, inside the
// SAME scope as the table (category / course / search), and deliberately ignores the
// status filter — each card IS a status filter, so a card must keep showing its own
// total while another status is selected. COUNT(CASE WHEN ...) is portable across
// MySQL/MariaDB, PostgreSQL and SQL Server.
$usiscopecounts = function (string $search, int $catid, int $courseid, string $usirule = 'all',
                              int $subcatid = 0, string $classification = 'all')
                              use ($DB, $usibuildwhere) {
    list($w, $p) = $usibuildwhere(
        'all', $search, $catid, $courseid, $usirule, $subcatid, $classification
    );
    $sql = "SELECT
                COUNT(1) AS total,
                COUNT(CASE WHEN s.usi IS NOT NULL AND s.usi <> '' THEN 1 END) AS withusi,
                COUNT(CASE WHEN s.usi IS NOT NULL AND s.usi <> '' AND s.usiverified = 1 THEN 1 END) AS verified,
                COUNT(CASE WHEN s.usi IS NOT NULL AND s.usi <> '' AND s.usiverified IN (0, 3) THEN 1 END) AS unverified,
                COUNT(CASE WHEN s.usi IS NOT NULL AND s.usi <> '' AND s.usiverified = 2 THEN 1 END) AS failed,
                COUNT(CASE WHEN s.usi IS NOT NULL AND s.usi <> '' AND s.usiverified = 4 THEN 1 END) AS review,
                COUNT(CASE WHEN s.usi IS NOT NULL AND s.usi <> ''
                            AND (s.dateofbirth IS NULL OR s.dateofbirth = 0) THEN 1 END) AS missingdob,
                COUNT(CASE WHEN (s.usi IS NULL OR s.usi = '')
                            AND COALESCE(s.usiexempt, 0) = 0 THEN 1 END) AS nousi,
                COUNT(CASE WHEN (s.usi IS NULL OR s.usi = '')
                            AND (
                                 (COALESCE(s.usiexempt, 0) = 1
                                  AND UPPER(TRIM(COALESCE(s.usiexemptcode, ''))) = 'INTOFF')
                                 OR TRIM(COALESCE(s.residentialcountry, '')) NOT IN ('', '1101', '@@@@')
                                 OR UPPER(TRIM(COALESCE(s.postcode, ''))) = 'OSPC'
                                ) THEN 1 END) AS offshoreexempt,
                COUNT(CASE WHEN COALESCE(s.usiexempt, 0) = 1 THEN 1 END) AS exemptany,
                COUNT(CASE WHEN (s.usi IS NULL OR s.usi = '') THEN 1 END) AS nousiincludingexempt
              FROM {user} u
              JOIN {local_rtocompliance_students} s ON s.userid = u.id
             WHERE $w";
    $rec = $DB->get_record_sql($sql, $p);
    return [
        'total'      => (int) ($rec->total ?? 0),
        'withusi'    => (int) ($rec->withusi ?? 0),
        'verified'   => (int) ($rec->verified ?? 0),
        'unverified' => (int) ($rec->unverified ?? 0),
        'failed'     => (int) ($rec->failed ?? 0),
        'review'     => (int) ($rec->review ?? 0),
        'missingdob' => (int) ($rec->missingdob ?? 0),
        'nousi'      => (int) ($rec->nousi ?? 0),
        'offshoreexempt' => (int) ($rec->offshoreexempt ?? 0),
        'exemptany'      => (int) ($rec->exemptany ?? 0),
        'nousiincludingexempt' => (int) ($rec->nousiincludingexempt ?? 0),
    ];
};

// Human-readable, ASQA/AVETMISS-aligned label for each verification status code.
$usistatuslabel = function ($code, $usi) {
    if ($usi === null || trim((string) $usi) === '') {
        return get_string('usi_s_status_nousi', 'local_rtocompliance');
    }
    switch ((int) $code) {
        case \local_rtocompliance\usi\usi_verification_service::STATUS_VERIFIED:
            return get_string('usi_s_status_verified', 'local_rtocompliance');
        case \local_rtocompliance\usi\usi_verification_service::STATUS_FAILED:
            return get_string('usi_s_status_failed', 'local_rtocompliance');
        case \local_rtocompliance\usi\usi_verification_service::STATUS_PENDING:
            return get_string('usi_s_status_pending', 'local_rtocompliance');
        case \local_rtocompliance\usi\usi_verification_service::STATUS_MANUAL_REVIEW:
            return get_string('usi_s_status_review', 'local_rtocompliance');
        case \local_rtocompliance\usi\usi_verification_service::STATUS_UNVERIFIED:
        default:
            return get_string('usi_s_status_unverified', 'local_rtocompliance');
    }
};

// Status filter labels, shared by the PDF scope line, the filter dropdown and the chips.
$filteropts = [
    'all'        => get_string('usi_s_filter_all', 'local_rtocompliance'),
    'withusi'    => get_string('usi_s_filter_withusi', 'local_rtocompliance'),
    'verified'   => get_string('usi_s_status_verified', 'local_rtocompliance'),
    'unverified' => get_string('usi_s_status_unverified', 'local_rtocompliance'),
    'failed'     => get_string('usi_s_status_failed', 'local_rtocompliance'),
    'review'     => get_string('usi_s_status_review', 'local_rtocompliance'),
    'missingdob' => get_string('usi_s_filter_missingdob', 'local_rtocompliance'),
    'nousi'      => get_string('usi_s_status_nousi', 'local_rtocompliance'),
    'offshoreexempt' => get_string('usi_s_filter_offshoreexempt', 'local_rtocompliance'),
    'nousiincludingexempt' => get_string('usi_s_filter_nousiincludingexempt', 'local_rtocompliance'),
    'exemptany'  => get_string('usi_s_filter_exemptany', 'local_rtocompliance'),
];

// ── ACTION: live connection test (v6.2.47) — verify a dummy record to check the platform ↔
// usi.gov.au link. A dummy USI that reaches the registry returns a "no match" (NOT an error) —
// that proves the link works. Auth/config/STS errors (e.g. E2003) mean it does NOT. Lets the
// admin instantly see whether verification is actually working, separate from the queue. ─
// CONNTEST-INLINE (v6.2.49): verify_usi() calls session write_close() during its API call, so a
// redirect() afterwards cannot persist its notification (the session is closed) — the result was
// silently lost ("no results"). Instead we run the test here, capture the outcome, and RENDER IT
// INLINE further down (after the header), which always shows. try/catch guards any exception.
$conntestmsg = '';
$conntestok = false;
if ($usiaction === 'conntest' && confirm_sesskey()) {
    require_capability('moodle/site:config', $systemcontext);
    try {
        $client = new \local_rtocompliance\usi\usi_platform_client([]);
        $res = $client->verify_usi('AAAAAAAAAA', 'Connection', 'Test', '2000-01-01');
    } catch (\Throwable $e) {
        $res = ['status' => 'ERROR', 'message' => $e->getMessage()];
    }
    $status = strtoupper(trim((string) ($res['status'] ?? '')));
    $tmsg = (string) ($res['message'] ?? '');
    // Broken = the call never reached usi.gov.au (auth / config / network / STS/E2003 fault).
    $brokenstatuses = ['AUTH_ERROR', 'NOT_CONFIGURED', 'NETWORK_ERROR', 'PLATFORM_ERROR', 'CERT_PENDING', 'ERROR', 'INVALID_INPUT'];
    $conntestok = ($status !== '') && !in_array($status, $brokenstatuses, true)
        && stripos($tmsg, 'E2003') === false && stripos($tmsg, 'HTTP 5') === false && stripos($tmsg, '502') === false;
    if ($conntestok) {
        $conntestmsg = get_string('usi_s_conntest_passed', 'local_rtocompliance', s($status));
    } else {
        // USI-DIAG (v6.2.57): decode the underlying cause so the admin sees the ACTUAL reason,
        // not just a raw SOAP envelope. The most common failure now is the ATO Machine-to-Machine
        // (M2M) security-token step (MAS-ST / softwareauthorisations.ato.gov.au STS) returning
        // HTTP 400/401 — which means the credential the platform holds for this TOID is not an
        // ACCEPTED ATO M2M credential yet, or the ATO-side software authorisation is not granted.
        $lc = strtolower($tmsg);
        $isatosts = (strpos($lc, 'mas-st') !== false || strpos($lc, 'softwareauthorisations.ato.gov.au') !== false
            || strpos($lc, 'sts:') !== false || $status === 'ATO_ERROR');
        // Pull a human fault reason out of the SOAP envelope if one is present.
        $faultreason = '';
        if (preg_match('#<(?:soap:)?(?:Reason|faultstring)[^>]*>(?:\s*<(?:soap:)?Text[^>]*>)?(.*?)</#is', $tmsg, $m)) {
            $faultreason = trim(html_entity_decode(strip_tags($m[1])));
        }
        $detail = ($faultreason !== '') ? $faultreason : substr($tmsg, 0, 300);

        // E2003-DIAG (v6.2.61): "E2003 / relying party in AppliesTo not recognised" is a DISTINCT
        // failure from a credential/authorisation problem. It means the platform requested the ATO
        // token for a relying-party (AppliesTo) URL the ATO does not recognise — i.e. the WRONG USI
        // service URL, or the wrong environment (EVTE vs production). This is a PLATFORM config fix
        // (lms-labs.com), not the keystore or the Access Manager authorisation.
        $ise2003 = (stripos($tmsg, 'E2003') !== false || stripos($lc, 'relying party') !== false
                    || stripos($lc, 'appliesto') !== false);
        if ($ise2003) {
            // E2003-DIAG (v6.2.65): the lms-labs.com platform logs CONFIRM it is sending the
            // correct production relying party (https://portal.usi.gov.au/Service/v5/UsiService.svc)
            // and the production STS for TOID 30772. With the correct URL confirmed, E2003 "relying
            // party not recognised" almost always means the ATO has NOT AUTHORISED this software
            // credential for the USI Registry service. That is fixed in ATO Access Manager, on the
            // RTO's side — NOT in Moodle, and re-uploading the credential will not change it.
            $conntestmsg = get_string('usi_s_conntest_e2003', 'local_rtocompliance');
        } else if ($isatosts) {
            $conntestmsg = get_string('usi_s_conntest_sts', 'local_rtocompliance', (object) [
                'status' => s($status ?: 'ATO_ERROR'),
                'detail' => ($detail !== '') ? get_string('usi_s_conntest_sts_detail', 'local_rtocompliance', s($detail)) : '',
            ]);
        } else {
            $conntestmsg = get_string('usi_s_conntest_failed', 'local_rtocompliance', (object) [
                'status' => s($status ?: get_string('usi_s_noresponse', 'local_rtocompliance')),
                'detail' => ($detail !== '') ? get_string('usi_s_conntest_failed_detail', 'local_rtocompliance', s($detail)) : '',
            ]);
        }
    }
}

// ── ACTION: re-verify everyone (reset pending → unverified so cron re-attempts) ─
if ($usiaction === 'reverifyall' && confirm_sesskey()) {
    require_capability('moodle/site:config', $systemcontext);
    $resetcount = $usisvc->reset_stuck_pending();
    // Also nudge any STATUS_FAILED (2) back to unverified so a full re-sweep
    // re-attempts them too — the admin explicitly asked to re-verify ALL.
    $failedreset = $DB->execute(
        "UPDATE {local_rtocompliance_students}
            SET usiverified = 0, timemodified = :now
          WHERE usiverified = 2
            AND usi IS NOT NULL AND usi <> ''
            AND dateofbirth IS NOT NULL AND dateofbirth <> 0",
        ['now' => time()]
    );
    $failedcount = (int) $DB->count_records_select(
        'local_rtocompliance_students',
        "usiverified = 0 AND usi IS NOT NULL AND usi <> '' AND dateofbirth IS NOT NULL AND dateofbirth <> 0"
    );
    redirect(
        new moodle_url('/local/rtocompliance/usi_settings.php'),
        get_string('usi_s_reverify_queued', 'local_rtocompliance', $failedcount),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── EXPORT: CSV/PDF of the current filtered view, OR CSV of students missing a DOB ──
// All three exports run through $usibuildwhere() with the SAME filter + category +
// course + search values as the on-screen table, so a download always contains exactly
// the rows the admin is looking at — every row, not just the current page.
if ($usiexport === 'csv' || $usiexport === 'nodob') {
    require_capability('moodle/site:config', $systemcontext);
    // Every export link on this page carries a sesskey — enforce it, so a bulk
    // download of student records can never be triggered by a crafted link.
    require_sesskey();

    if ($usiexport === 'nodob') {
        list($ewhere, $eparams) = $usibuildwhere(
            'missingdob', $usisearch, $usicat, $usicourse, $usirule, $usisubcat, $usiclass
        );
        $fnamebit = 'usi-missing-dob';
    } else {
        list($ewhere, $eparams) = $usibuildwhere(
            $usifilter, $usisearch, $usicat, $usicourse, $usirule, $usisubcat, $usiclass
        );
        $fnamebit = 'usi-' . $usifilter;
    }

    $esql = $usiscope->student_select_sql($ewhere, $usiorderby);
    $rows = $DB->get_recordset_sql($esql, $eparams);

    // Filename is derived from the RTO's own name rather than a hard-coded site
    // code, so a downloaded file is identifiable on any site running the plugin.
    $fnrto = preg_replace(
        '/[^a-z0-9]+/', '-',
        strtolower((string)(get_config('local_rtocompliance', 'rtoname') ?: 'rto')));
    $filename = trim($fnrto, '-') . '-' . $fnamebit . '-' . date('Ymd-His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    // BOM so Excel opens UTF-8 names correctly.
    fprintf($out, "\xEF\xBB\xBF");
    if ($usiexport === 'nodob') {
        // DOB-ROUND-TRIP (v6.3.0): this file IS the upload template for the
        // "Upload DOBs (CSV)" box on this page. The Date of birth column is left
        // blank for the admin to fill in as DD/MM/YYYY (YYYY-MM-DD, DD-MM-YYYY and
        // DDMMYYYY are also accepted on re-upload), and the three matching columns
        // the importer looks for — Client identifier, USI, Email — are all present
        // and must not be renamed or removed. The header is plain "Date of birth"
        // so the round trip is obvious; the importer still also accepts the older
        // "Date of birth (missing)" heading from previously downloaded files.
        fputcsv($out, ['Family name', 'Given name', 'Email', 'Client identifier', 'USI', 'Date of birth'], ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv(
                $out, [
                    $r->lastname, $r->firstname, $r->email,
                    (string) $r->clientid, (string) $r->usi, '',
            ], ',', '"', '\\');
        }
    } else {
        // USERNAME-COLUMN (v6.3.32): the username is searchable on this page, shown in
        // the table and printed on the PDF, so an export that claims to be "exactly what
        // is on screen" has to carry it too. Appended LAST rather than beside the name,
        // so no existing column moves for a site that parses this file by position.
        // The separate "missing DOB" download above is a round-trip template read back by
        // the importer and its column set is deliberately NOT changed.
        fputcsv(
            $out, ['Family name', 'Given name', 'Email', 'Client identifier', 'USI',
                       'Date of birth', 'USI verification status', 'Verified date',
                       'Moodle username'], ',', '"', '\\');
        foreach ($rows as $r) {
            $dob = (!empty($r->dateofbirth) && (int) $r->dateofbirth !== 0)
                ? userdate((int) $r->dateofbirth, '%d/%m/%Y') : '';
            $vdate = (!empty($r->usiverifieddate) && (int) $r->usiverifieddate > 0)
                ? userdate((int) $r->usiverifieddate, '%d/%m/%Y') : '';
            fputcsv(
                $out, [
                    $r->lastname, $r->firstname, $r->email,
                    (string) $r->clientid, (string) $r->usi, $dob,
                    $usistatuslabel($r->usiverified, $r->usi), $vdate,
                    (string) $r->username,
            ], ',', '"', '\\');
        }
    }
    $rows->close();
    fclose($out);
    exit;
}

// ── EXPORT: print-ready PDF of the current filtered view (v6.3.0) ─────────────
// Same WHERE clause as the CSV and the table, so the PDF is an auditable snapshot
// of exactly what the admin filtered to — suitable for attaching to an ASQA
// audit response or emailing to a compliance manager.
if ($usiexport === 'pdf') {
    require_capability('moodle/site:config', $systemcontext);
    require_sesskey();
    require_once($CFG->libdir . '/pdflib.php');

    list($pwhere, $pparams) = $usibuildwhere(
        $usifilter, $usisearch, $usicat, $usicourse, $usirule, $usisubcat, $usiclass
    );
    $psql = $usiscope->student_select_sql($pwhere, $usiorderby);

    // Hard cap so a whole-of-site export can never exhaust PHP memory mid-render.
    // The cap is reported inside the PDF itself — never silently truncate a
    // compliance document.
    $pdfmax = 3000;
    $ptotal = (int) $DB->count_records_sql($usiscope->student_count_sql($pwhere), $pparams);
    $prows = $DB->get_records_sql($psql, $pparams, 0, $pdfmax);

    // Human-readable description of the applied filters, printed under the title.
    $scopebits = [get_string('usi_s_pdf_status', 'local_rtocompliance', $filteropts[$usifilter] ?? $usifilter)];
    $classlabels = \local_rtocompliance\usi\student_scope::classification_labels();
    if ($usiclass !== 'all') {
        $scopebits[] = get_string('usi_s_pdf_coursetype', 'local_rtocompliance', $classlabels[$usiclass] ?? $usiclass);
    }
    if ($usicourse > 0) {
        $cxr = $DB->get_record('course', ['id' => $usicourse], 'fullname');
        $scopebits[] = get_string('usi_s_pdf_course', 'local_rtocompliance',
            $cxr ? format_string($cxr->fullname) : $usicourse);
    } else if ($usisubcat > 0) {
        $scr = $DB->get_record('course_categories', ['id' => $usisubcat], 'name');
        $scopebits[] = get_string('usi_s_pdf_subcat', 'local_rtocompliance',
            $scr ? format_string($scr->name) : $usisubcat);
    } else if ($usicat > 0) {
        $ccr = $DB->get_record('course_categories', ['id' => $usicat], 'name');
        $scopebits[] = get_string('usi_s_pdf_cat', 'local_rtocompliance',
            $ccr ? format_string($ccr->name) : $usicat);
    }
    if ($usirule !== 'all') {
        $rulelabels = [
            'post'    => get_string('usi_s_pdfrule_post', 'local_rtocompliance'),
            'pre'     => get_string('usi_s_pdfrule_pre', 'local_rtocompliance'),
            'undated' => get_string('usi_s_rule_undated', 'local_rtocompliance'),
        ];
        $scopebits[] = get_string('usi_s_pdf_rule', 'local_rtocompliance', $rulelabels[$usirule] ?? $usirule);
    }
    if ($usisearch !== '') {
        $scopebits[] = get_string('usi_s_pdf_search', 'local_rtocompliance', $usisearch);
    }

    $rtoname = get_config('local_rtocompliance', 'rtoname') ?: format_string($SITE->fullname);
    $rtocode = get_config('local_rtocompliance', 'rtocode');

    $pdf = new pdf('L', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator('Moodle / RTO Compliance');
    $pdf->SetAuthor($rtoname);
    $pdf->SetTitle(get_string('usi_s_pdf_title', 'local_rtocompliance'));
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(true);
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(true, 14);
    $pdf->AddPage();

    // The PDF body is built by a template and handed to TCPDF (writeHTML), which needs
    // its own inline styling — page CSS does not reach the PDF renderer.
    $pdfmeta = [htmlspecialchars($rtoname, ENT_QUOTES)];
    if ($rtocode) {
        $pdfmeta[] = get_string('usi_s_pdf_rtocode', 'local_rtocompliance', htmlspecialchars($rtocode, ENT_QUOTES));
    }
    $pdfmeta[] = get_string('usi_s_pdf_generated', 'local_rtocompliance', userdate(time(), '%d/%m/%Y %H:%M'));
    $pdfscope = $scopebits;
    $pdfscope[] = get_string('usi_s_pdf_matched', 'local_rtocompliance', $ptotal);
    if ($ptotal > $pdfmax) {
        $pdfscope[] = get_string('usi_s_pdf_capped', 'local_rtocompliance', $pdfmax);
    }
    $pdfrows = [];
    foreach ($prows as $r) {
        $pdfrows[] = [
            'name' => trim($r->lastname . ', ' . $r->firstname),
            'username' => (string) $r->username,
            'email' => (string) $r->email,
            'clientid' => (string) $r->clientid,
            'usi' => (string) $r->usi,
            'dob' => (!empty($r->dateofbirth) && (int) $r->dateofbirth !== 0)
                ? userdate((int) $r->dateofbirth, '%d/%m/%Y') : get_string('usi_s_pdf_missing', 'local_rtocompliance'),
            'status' => $usistatuslabel($r->usiverified, $r->usi),
            'vdate' => (!empty($r->usiverifieddate) && (int) $r->usiverifieddate > 0)
                ? userdate((int) $r->usiverifieddate, '%d/%m/%Y') : '-',
        ];
    }
    $pdfctx = [
        'meta' => implode(' &nbsp;·&nbsp; ', $pdfmeta),
        // Escape each part, THEN join with the HTML separator.
        'scope' => implode(' &nbsp;|&nbsp; ', array_map(function ($b) {
            return htmlspecialchars($b, ENT_QUOTES);
        }, $pdfscope)),
        'rows' => $pdfrows,
    ];
    $pdf->writeHTML($OUTPUT->render_from_template('local_rtocompliance/usi_settings_pdfhead', $pdfctx),
        true, false, false, false, '');
    // TCPDF only reads widths, borders and padding from HTML attributes, so this PDF-only table is built here
    // rather than in a page template (the HTML validator rejects those attributes in templates).
    $pdfcols = ['name' => 16, 'username' => 14, 'email' => 20, 'clientid' => 8, 'usi' => 11, 'dob' => 10,
        'status' => 13, 'vdate' => 8];
    $tbl = html_writer::start_tag('table', ['border' => '0.4', 'cellpadding' => '3', 'style' => 'font-size:7.6pt;']);
    $tbl .= html_writer::start_tag('thead');
    $tbl .= html_writer::start_tag('tr', ['style' => 'background-color:#f1f5f9;font-weight:bold;']);
    foreach ($pdfcols as $col => $width) {
        $tbl .= html_writer::tag('th', get_string('usi_s_col_' . $col, 'local_rtocompliance'), ['width' => $width . '%']);
    }
    $tbl .= html_writer::end_tag('tr') . html_writer::end_tag('thead') . html_writer::start_tag('tbody');
    foreach ($pdfrows as $pdfrow) {
        $tbl .= html_writer::start_tag('tr');
        foreach (array_keys($pdfcols) as $col) {
            $tbl .= html_writer::tag('td', s($pdfrow[$col]));
        }
        $tbl .= html_writer::end_tag('tr');
    }
    $tbl .= html_writer::end_tag('tbody') . html_writer::end_tag('table');
    $pdf->writeHTML($tbl, true, false, false, false, '');

    $filename = 'usi-report-' . ($usifilter !== '' ? $usifilter : 'all') . '-' . date('Ymd-His') . '.pdf';
    $pdf->Output($filename, 'D');
    exit;
}

// ── UPLOAD: CSV of dates of birth to backfill missing DOBs (v6.2.17) ──────────
// Designed to round-trip with the "Export students without DOB" download: fill in
// the Date of birth column and re-upload. Matches each row to a student by Client
// identifier first, then USI, then email. Only writes where DOB is currently blank.
// Accepts DD/MM/YYYY, YYYY-MM-DD, DD-MM-YYYY and DDMMYYYY date formats.
if ($usiaction === 'uploaddob' && confirm_sesskey()) {
    require_capability('moodle/site:config', $systemcontext);

    $redirurl = new moodle_url('/local/rtocompliance/usi_settings.php', [
        'usifilter' => 'missingdob',
        'usiclass' => $usiclass,
        'usicat' => $usicat,
        'usisubcat' => $usisubcat,
        'usicourse' => $usicourse,
        'usirule' => $usirule,
        'usisearch' => $usisearch,
        'usiperpage' => $usiperpage,
        'usisort' => $usisort,
        'usidir' => $usidir,
    ]);
    $upload = $_FILES['dobcsv'] ?? null;
    if (!$upload || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($upload['tmp_name'])) {
        redirect(
            $redirurl, get_string('usi_s_dob_nofile', 'local_rtocompliance'),
            null, \core\output\notification::NOTIFY_ERROR);
    }
    if ((int) ($upload['size'] ?? 0) > 10 * 1024 * 1024) {
        redirect($redirurl, get_string('usi_s_dob_toolarge', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }

    // Parse a DOB string in the accepted formats → Unix timestamp (or 0 if invalid).
    $parsedob = function ($raw) {
        $raw = trim((string) $raw);
        if ($raw === '') { return 0; }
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
        if ($d < 1 || $d > 31 || $m < 1 || $m > 12 || $y < 1900 || $y > 2100) { return 0; }
        $ts = gmmktime(12, 0, 0, $m, $d, $y);
        return ($ts === false || $ts <= 0) ? 0 : (int) $ts;
    };

    $handle = @fopen($upload['tmp_name'], 'r');
    if ($handle === false) {
        redirect($redirurl, get_string('usi_s_dob_unreadable', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }

    // Read header row and locate the columns we care about (case-insensitive).
    $header = fgetcsv($handle);
    if ($header === false) {
        fclose($handle);
        redirect($redirurl, get_string('usi_s_dob_empty', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    // Strip a UTF-8 BOM from the first header cell if present.
    if (isset($header[0])) { $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); }
    $idx = [];
    foreach ($header as $i => $col) {
        $key = strtolower(trim((string) $col));
        $idx[$key] = $i;
    }
    $colclient = $idx['client identifier'] ?? $idx['clientid'] ?? $idx['client id'] ?? null;
    $colusi    = $idx['usi'] ?? null;
    $colemail  = $idx['email'] ?? null;
    $coldob    = $idx['date of birth'] ?? $idx['dob'] ?? $idx['dateofbirth'] ?? $idx['date of birth (missing)'] ?? null;
    // NAME-TIEBREAK (v6.3.5): the name columns are optional, but when the sheet came from
    // "Export students without DOB" they are always present — and they are the only field
    // that can settle a shared identifier. The date of birth cannot do it: the whole point
    // of the upload is that the date of birth is the thing we do not have yet.
    $colfamily = $idx['family name'] ?? $idx['lastname'] ?? $idx['last name'] ?? $idx['surname'] ?? null;
    $colgiven  = $idx['given name'] ?? $idx['firstname'] ?? $idx['first name'] ?? null;

    if ($coldob === null || ($colclient === null && $colusi === null && $colemail === null)) {
        fclose($handle);
        redirect(
            $redirurl,
            get_string('usi_s_dob_badcols', 'local_rtocompliance'),
            null, \core\output\notification::NOTIFY_ERROR);
    }

    $updated = 0;
    $skipped = 0;
    $nomatch = 0;
    $baddate = 0;
    $ambiguous = 0;
    $implausible = 0;
    $conflict = 0;

    // AMBIGUOUS-MATCH-GUARD (v6.3.4): match on a unique identifier or not at all.
    //
    // Every lookup below previously used IGNORE_MULTIPLE, which hands back an ARBITRARY
    // row when the identifier is shared. That is not theoretical on a real site: one
    // live install has 1,576 students with no client identifier (so every one of their
    // rows falls through to email matching) and 1,323 email addresses shared by more than
    // one account — employers enrolling their staff under a single company address.
    // A shared key plus IGNORE_MULTIPLE writes a date of birth onto the WRONG student,
    // silently, while the upload still reports success. For an AVETMISS field that feeds
    // USI verification and the NAT files, that is a serious data-integrity fault.
    //
    // Now: an identifier matching more than one student is treated as unusable. The next
    // identifier is tried, and if none resolves to exactly one student the row is skipped
    // and counted as ambiguous, so the admin is told instead of misled.
    // NAME-TIEBREAK (v6.3.5): when an identifier is shared, fall back to the name on the
    // CSV row to pick the right student out of the candidates — but only when the name
    // singles out exactly one of them. Two students on the same company email with
    // genuinely different names resolve cleanly; two people with the same name on the same
    // email stay ambiguous and are skipped, which is the correct outcome.
    //
    // Names are compared case-insensitively with spaces, hyphens, apostrophes and full
    // stops removed, so "O'Brien" / "OBrien" and "Anne-Marie" / "Anne Marie" still match.
    $normalisename = function ($v) {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $v));
    };

    // Resolve a CSV row to exactly ONE student.
    //
    // $field is the column to match on ('clientid' or 'usi' on the student record, or
    // 'email' on the Moodle account). The student's name is taken from the student record
    // where it is populated and from the Moodle account otherwise — on real data the
    // AVETMISS name columns are very often empty, so without that fallback the tie-break
    // would almost never have anything to compare.
    $findstudent = function (string $field, string $value, $rowfamily, $rowgiven)
            use ($DB, &$wasambiguous, $normalisename) {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $select = "SELECT s.id, s.dateofbirth,
                          CASE WHEN s.firstname IS NULL OR s.firstname = '' THEN u.firstname ELSE s.firstname END AS firstname,
                          CASE WHEN s.lastname  IS NULL OR s.lastname  = '' THEN u.lastname  ELSE s.lastname  END AS lastname
                     FROM {local_rtocompliance_students} s
                     JOIN {user} u ON u.id = s.userid
                    WHERE u.deleted = 0 AND ";
        if ($field === 'email') {
            $sql = $select . "u.email = :v";
        } else if ($field === 'usi') {
            $sql = $select . "s.usi = :v";
        } else {
            $sql = $select . "s.clientid = :v";
        }

        $rows = $DB->get_records_sql($sql, ['v' => $value], 0, 25);
        if (count($rows) === 1) {
            return reset($rows);
        }
        if (count($rows) === 0) {
            return null;
        }

        // Several candidates share this identifier — settle it on the name if we can.
        $wantfamily = $normalisename($rowfamily);
        $wantgiven  = $normalisename($rowgiven);
        if ($wantfamily !== '' || $wantgiven !== '') {
            $hits = [];
            foreach ($rows as $candidate) {
                $cf = $normalisename($candidate->lastname);
                $cg = $normalisename($candidate->firstname);
                $familyok = ($wantfamily === '') || ($cf !== '' && $cf === $wantfamily);
                $givenok  = ($wantgiven  === '') || ($cg !== '' && $cg === $wantgiven);
                if ($familyok && $givenok) {
                    $hits[] = $candidate;
                }
            }
            if (count($hits) === 1) {
                return reset($hits);
            }
        }

        // Still not certain — refuse to guess.
        $wasambiguous = true;
        return null;
    };

    while (($row = fgetcsv($handle)) !== false) {
        if (count(array_filter($row, fn($v) => trim((string) $v) !== '')) === 0) { continue; } // Blank line
        $dobstr = $coldob !== null ? ($row[$coldob] ?? '') : '';
        $ts = $parsedob($dobstr);
        if ($ts <= 0) {
            $baddate++;
            continue;
        }

        // Locate the student — clientid, then USI, then email. Unique matches only,
        // with the name on the row used to settle a shared identifier.
        $stud = null;
        $wasambiguous = false;
        $rowfamily = ($colfamily !== null) ? ($row[$colfamily] ?? '') : '';
        $rowgiven  = ($colgiven  !== null) ? ($row[$colgiven]  ?? '') : '';

        if ($colclient !== null) {
            $stud = $findstudent('clientid', (string) ($row[$colclient] ?? ''), $rowfamily, $rowgiven);
        }
        if (!$stud && $colusi !== null) {
            $stud = $findstudent('usi', (string) ($row[$colusi] ?? ''), $rowfamily, $rowgiven);
        }
        if (!$stud && $colemail !== null) {
            $stud = $findstudent('email', (string) ($row[$colemail] ?? ''), $rowfamily, $rowgiven);
        }

        if (!$stud) {
            // Distinguish "nobody has this identifier" from "several students do" —
            // they need completely different follow-up from the administrator.
            if ($wasambiguous) {
                $ambiguous++;
            } else {
                $nomatch++;
            }
            continue;
        }

        // PLAUSIBILITY GATE (v6.3.5): $parsedob() only checks the date is well formed, so
        // a typo in the year still produces a perfectly valid timestamp. A date of birth
        // that is in the future, or that makes the student under 10 or over 100, is a data
        // entry error rather than a fact — and once written it flows into USI verification
        // and the NAT00080 file. Reject it and say so instead of storing it.
        $ageyears = (int) floor((time() - $ts) / (365.25 * 86400));
        if ($ts > time() || $ageyears < 10 || $ageyears > 100) {
            $implausible++;
            continue;
        }

        if (!empty($stud->dateofbirth) && (int) $stud->dateofbirth !== 0) {
            // Already has one. Report a DIFFERENT date separately from a matching one:
            // a conflict means either the sheet or the record is wrong and a human has to
            // decide, whereas a repeat of the same date is a harmless re-upload.
            if ((int) $stud->dateofbirth !== $ts) {
                $conflict++;
            } else {
                $skipped++;
            }
            continue;
        }

        $DB->update_record(
            'local_rtocompliance_students',
            (object) ['id' => $stud->id, 'dateofbirth' => $ts, 'timemodified' => time()]);
        $updated++;
    }
    fclose($handle);

    $extra = [];
    if ($skipped > 0) {
        $extra[] = get_string('usi_s_dob_same', 'local_rtocompliance', $skipped);
    }
    if ($conflict > 0) {
        $extra[] = get_string('usi_s_dob_conflict', 'local_rtocompliance', $conflict);
    }
    if ($nomatch > 0) {
        $extra[] = get_string('usi_s_dob_nomatch', 'local_rtocompliance', $nomatch);
    }
    if ($baddate > 0) {
        $extra[] = get_string('usi_s_dob_baddate', 'local_rtocompliance', $baddate);
    }
    if ($implausible > 0) {
        $extra[] = get_string('usi_s_dob_implausible', 'local_rtocompliance', $implausible);
    }
    if ($ambiguous > 0) {
        $extra[] = get_string('usi_s_dob_ambiguous', 'local_rtocompliance', $ambiguous);
    }
    $msg = $extra
        ? get_string('usi_s_dob_done_extra', 'local_rtocompliance', (object) ['updated' => $updated, 'extra' => implode('; ', $extra)])
        : get_string('usi_s_dob_done', 'local_rtocompliance', $updated);
    // An ambiguous row is a data-integrity problem, not a routine skip — never let it
    // hide behind a green success notice.
    $msgtype = ($ambiguous > 0 || $conflict > 0 || $implausible > 0)
        ? \core\output\notification::NOTIFY_WARNING
        : ($updated > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING);
    redirect($redirurl, $msg, null, $msgtype);
}

// ── SELF-SERVICE CREDENTIAL UPLOAD (v6.2.18) ─────────────────────────────────
// Lets an RTO admin upload their own myGovID Machine Credential (.pfx/.p12)
// straight to the lms-labs.com platform — no phone call to support. The keystore
// bytes and password are read into memory, base64-encoded, POSTed to the platform
// via usi_platform_client::upload_cert(), then wiped. Nothing is written to this
// Moodle site's database or disk, preserving the "credentials never stored in
// Moodle" security posture while removing the manual-onboarding bottleneck.
if ($usiaction === 'uploadcert' && confirm_sesskey()) {
    require_capability('moodle/site:config', $systemcontext);
    $redir = new moodle_url('/local/rtocompliance/usi_settings.php');

    $orgid = trim((string) optional_param('certorgid', '', PARAM_ALPHANUMEXT));
    if ($orgid === '') {
        $orgid = (string) (get_config('local_rtocompliance', 'usi_organization_id')
            ?: get_config('local_rtocompliance', 'rtocode') ?: '');
    }
    $certpass    = (string) optional_param('certpass', '', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — a password may legitimately contain any character, so no narrower type is safe
    $certtestmode = (optional_param('certenv', 'prod', PARAM_ALPHA) === 'test');
    $notifemail  = trim((string) optional_param('certemail', '', PARAM_TEXT));

    $upload = $_FILES['certfile'] ?? null;
    // ROBUST-UPLOAD (v6.2.33): decode $upload['error'] into a SPECIFIC message instead of
    // collapsing every cause into one guess — the old handler hid the real reason.
    $uerr = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if (!$upload || $uerr !== UPLOAD_ERR_OK) {
        $errmap = [
            UPLOAD_ERR_INI_SIZE   => 'usi_s_cert_err_inisize',
            UPLOAD_ERR_FORM_SIZE  => 'usi_s_cert_err_formsize',
            UPLOAD_ERR_PARTIAL    => 'usi_s_cert_err_partial',
            UPLOAD_ERR_NO_FILE    => 'usi_s_cert_err_nofile',
            UPLOAD_ERR_NO_TMP_DIR => 'usi_s_cert_err_notmpdir',
            UPLOAD_ERR_CANT_WRITE => 'usi_s_cert_err_cantwrite',
            UPLOAD_ERR_EXTENSION  => 'usi_s_cert_err_extension',
        ];
        redirect(
            $redir, isset($errmap[$uerr]) ? get_string($errmap[$uerr], 'local_rtocompliance')
                : get_string('usi_s_cert_err_generic', 'local_rtocompliance', $uerr),
            null, \core\output\notification::NOTIFY_ERROR);
    }
    if (empty($upload['tmp_name']) || !is_uploaded_file($upload['tmp_name'])) {
        redirect(
            $redir, get_string('usi_s_cert_err_notvalid', 'local_rtocompliance'),
            null, \core\output\notification::NOTIFY_ERROR);
    }
    if ((int) ($upload['size'] ?? 0) > 5 * 1024 * 1024) {
        redirect(
            $redir, get_string('usi_s_cert_err_toolarge', 'local_rtocompliance'),
            null, \core\output\notification::NOTIFY_ERROR);
    }
    if ($orgid === '') {
        redirect(
            $redir, get_string('usi_s_cert_err_noorg', 'local_rtocompliance'),
            null, \core\output\notification::NOTIFY_ERROR);
    }

    // Move the upload out of PHP's tmp dir before reading. file_get_contents() on the raw
    // tmp path fails under open_basedir on hardened hosts (returns false), which previously
    // surfaced as the misleading "empty/too small" message. move_uploaded_file() is
    // open_basedir-exempt, so read from a controlled request directory instead — and no '@',
    // so any genuine read problem is reported specifically.
    $bytes = false;
    $dest  = make_request_directory() . '/usi-cred.bin';
    if (move_uploaded_file($upload['tmp_name'], $dest)) {
        $bytes = file_get_contents($dest);
    }
    if ($bytes === false) {
        redirect(
            $redir, get_string('usi_s_cert_err_read', 'local_rtocompliance'),
            null, \core\output\notification::NOTIFY_ERROR);
    }
    if (strlen($bytes) < 200) {
        redirect(
            $redir, get_string('usi_s_cert_err_small', 'local_rtocompliance', strlen($bytes)),
            null, \core\output\notification::NOTIFY_ERROR);
    }
    $b64 = base64_encode($bytes);

    $client = new \local_rtocompliance\usi\usi_platform_client(['test_mode' => $certtestmode]);
    $res = $client->upload_cert($b64, $certpass, $orgid, $certtestmode, $notifemail);

    // Wipe sensitive material from memory as soon as the call returns — never persisted.
    $bytes = null;
    $b64 = null;
    $certpass = null;
    unset($_FILES['certfile']);

    if (!empty($res['ok'])) {
        // Persist the API key the platform issued for this site (fresh-created clients
        // get a new key). Without this, later verify calls keep an old/mismatched key
        // and 401. Only overwrite when the platform actually returned one.
        global $CFG;
        $keysaved = false;
        // USI-KEY-PERSIST-FIX (v6.2.59): the platform issues (or re-confirms) the API key + site
        // id on upload — on FIRST registration (fresh auto-generated key) and on any RE-UPLOAD
        // where the stored key had drifted (the cert proves ownership, so the platform returns
        // the correct key). Persist BOTH values to the plugin config AND to Central Config
        // (local_aiconfig) whenever it is installed, because the USI client reads local_aiconfig
        // FIRST. Saving only to the plugin config (the old behaviour) left the OLD/mismatched key
        // in effect, so every later /api/usi/verify 401'd — the exact "uploaded many times but
        // nothing verifies" loop. This is THE fix for that loop.
        $returnedapikey = (!empty($res['apikey']) && strlen((string) $res['apikey']) >= 16)
            ? (string) $res['apikey'] : null;
        $returnedsiteid = !empty($res['siteid']) ? (string) $res['siteid'] : null;
        $aiconfiglib = $CFG->dirroot . '/local/aiconfig/lib.php';
        $hasaiconfig = file_exists($aiconfiglib);
        if ($returnedapikey !== null) {
            set_config('apikey', $returnedapikey, 'local_rtocompliance');
            if ($hasaiconfig) { set_config('apikey', $returnedapikey, 'local_aiconfig'); }
            $keysaved = true;
        }
        if ($returnedsiteid !== null) {
            set_config('siteid', $returnedsiteid, 'local_rtocompliance');
            if ($hasaiconfig) { set_config('siteid', $returnedsiteid, 'local_aiconfig'); }
            $keysaved = true;
        }
        $detail = '';
        $hasbytes = !empty($res['certBytes']);
        $hasexpiry = !empty($res['certExpiry']);
        if ($hasbytes && $hasexpiry) {
            $detail = get_string('usi_s_cert_ok_bytesexpires', 'local_rtocompliance',
                (object) ['bytes' => (int) $res['certBytes'], 'expiry' => s($res['certExpiry'])]);
        } else if ($hasbytes) {
            $detail = get_string('usi_s_cert_ok_bytes', 'local_rtocompliance', (int) $res['certBytes']);
        } else if ($hasexpiry) {
            $detail = get_string('usi_s_cert_ok_expires', 'local_rtocompliance', s($res['certExpiry']));
        }
        redirect(
            $redir,
            get_string('usi_s_cert_ok', 'local_rtocompliance', (object) [
                'org' => s($orgid),
                'mode' => get_string($certtestmode ? 'usi_s_cert_mode_test' : 'usi_s_cert_mode_prod', 'local_rtocompliance'),
                'detail' => $detail,
                'key' => $keysaved ? get_string('usi_s_cert_ok_key', 'local_rtocompliance') : '',
            ]),
            null, \core\output\notification::NOTIFY_SUCCESS);
    } else {
        redirect(
            $redir,
            get_string('usi_s_cert_fail', 'local_rtocompliance',
                s($res['error'] ?? $res['message'] ?? get_string('usi_s_unknownerror', 'local_rtocompliance'))),
            null, \core\output\notification::NOTIFY_ERROR);
    }
}

$PAGE->set_title(get_string('usi_pertenant_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('usi_pertenant_title', 'local_rtocompliance'));

$apiurl = trim((string) (get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com'));
$siteid = trim((string) get_config('local_rtocompliance', 'siteid'));
$apikey = trim((string) get_config('local_rtocompliance', 'apikey'));

$apiconfigured = ($apiurl !== '' && $siteid !== '' && $apikey !== '');

// Fetch current platform-side status (read-only). Never let a platform/network problem take the
// whole page down — any failure leaves $status null and the page shows a graceful "status
// unavailable" message instead of erroring.
$status = null;
if ($apiconfigured) {
    try {
        // Use Moodle's \curl wrapper so site proxy settings are respected.
        \core\session\manager::write_close();
        $mcurl = new \curl();
        $mcurl->setopt(['CURLOPT_TIMEOUT' => 12, 'CURLOPT_SSL_VERIFYPEER' => true, 'CURLOPT_SSL_VERIFYHOST' => 2]);
        $mcurl->setHeader(['X-Site-Id: ' . $siteid, 'X-Api-Key: ' . $apikey]);
        $resp = $mcurl->get(rtrim($apiurl, '/') . '/api/usi/status');
        $code = isset($mcurl->info['http_code']) ? (int) $mcurl->info['http_code'] : 0;
        if ($code === 200 && $resp) {
            $decoded = json_decode($resp, true);
            if (is_array($decoded)) {
                $status = $decoded;
            }
        }
    } catch (\Throwable $e) {
        $status = null;
    }
}

$PAGE->add_body_class('path-local-rtocompliance'); // Scoped CSS needs this on admin_externalpage pages.
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('usi_pertenant_title', 'local_rtocompliance'), null, null, 'usi');

// Inline result of the "Run connection test" action. Rendered here (not via redirect) because
// verify_usi() calls \core\session\manager::write_close(), which closes the session for the rest
// of the request — a redirect()-carried notification would be silently lost.
if ($conntestmsg !== '') {
    echo $OUTPUT->notification($conntestmsg, $conntestok ? 'notifysuccess' : 'notifyproblem');
}

// ── Credential panels: header banner, where-managed note, status, upload form ──
$adminpanelurl = rtrim($apiurl, '/') . '/admin';
$credctx = [
    'title' => get_string('usi_pertenant_title', 'local_rtocompliance'),
    'intro' => get_string('usi_pertenant_intro', 'local_rtocompliance'),
    'securebody' => get_string('usi_s_secure_body', 'local_rtocompliance', s($adminpanelurl)),
    'hasstatus' => false,
    'noapi' => false,
    'statuserror' => false,
];
if ($status && !empty($status['ok'])) {
    $ready   = !empty($status['certReady']);
    $expired = !empty($status['expired']);
    $warn    = !empty($status['expiryWarn']) && !$expired;
    if ($expired) {
        $statecls = 'bad';
        $label = get_string('usi_pertenant_expired', 'local_rtocompliance');
    } else if (!$ready) {
        $statecls = 'bad';
        $label = get_string('usi_pertenant_notready', 'local_rtocompliance');
    } else {
        $statecls = 'good';
        $label = get_string('usi_pertenant_ready', 'local_rtocompliance');
    }
    $facts = [];
    $facts[] = ['label' => get_string('usi_pertenant_source', 'local_rtocompliance'), 'value' => $status['source'] ?? '—'];
    $facts[] = ['label' => get_string('usi_pertenant_orgid', 'local_rtocompliance'), 'value' => (string) ($status['orgId'] ?? '—')];
    $facts[] = ['label' => get_string('usi_pertenant_mode', 'local_rtocompliance'),
        'value' => get_string(!empty($status['testMode']) ? 'usi_s_mode_evte' : 'usi_s_mode_prod', 'local_rtocompliance')];
    if (!empty($status['certSubject'])) {
        $facts[] = ['label' => get_string('usi_pertenant_certsubject', 'local_rtocompliance'), 'value' => $status['certSubject']];
    }
    if (!empty($status['certExpiry'])) {
        $expts = strtotime($status['certExpiry']);
        $facts[] = ['label' => get_string('usi_pertenant_certexpiry', 'local_rtocompliance'),
            'value' => $expts ? userdate($expts, '%d %b %Y') : $status['certExpiry']];
    }
    if (isset($status['daysToExpiry']) && $status['daysToExpiry'] !== null) {
        $facts[] = ['label' => get_string('usi_pertenant_daystoexpiry', 'local_rtocompliance'),
            'value' => (int) $status['daysToExpiry'],
            'valueclass' => 'rtoc-usis-days rtoc-usis-' . ($expired ? 'bad' : ($warn ? 'warn' : 'good'))];
    }
    if (!empty($status['notificationEmail'])) {
        $facts[] = ['label' => get_string('usi_pertenant_notifemail', 'local_rtocompliance'), 'value' => $status['notificationEmail']];
    }
    $credctx['hasstatus'] = true;
    $credctx['statecls'] = $statecls;
    $credctx['statelabel'] = $label;
    $credctx['expirywarn'] = $warn ? get_string('usi_pertenant_expirywarn', 'local_rtocompliance') : '';
    $credctx['facts'] = $facts;
    $credctx['statusmessage'] = !empty($status['message']) ? (string) $status['message'] : '';
} else if (!$apiconfigured) {
    $credctx['noapi'] = true;
} else {
    $credctx['statuserror'] = true;
}

// ── SELF-SERVICE CREDENTIAL UPLOAD PANEL (v6.2.18) ───────────────────────────
$statusready = ($status && !empty($status['ok']) && !empty($status['certReady']) && empty($status['expired']));
$defaultorg = (string) (get_config('local_rtocompliance', 'usi_organization_id')
    ?: get_config('local_rtocompliance', 'rtocode') ?: '');
$defaultprod = ((string) get_config('local_rtocompliance', 'usi_test_mode') === '0');
$credctx['uploadtitle'] = get_string($statusready ? 'usi_s_upload_rotate' : 'usi_s_upload_new', 'local_rtocompliance');
$credctx['uploadurl'] = (new moodle_url('/local/rtocompliance/usi_settings.php'))->out(false);
$credctx['confirm'] = get_string('usi_upload_cert_confirm', 'local_rtocompliance');
$credctx['sesskey'] = sesskey();
$credctx['defaultorg'] = $defaultorg;
$credctx['prodselected'] = $defaultprod;
echo $OUTPUT->render_from_template('local_rtocompliance/usi_settings_credential', $credctx);

// ═══════════════════════════════════════════════════════════════════════════
// USI STUDENT DASHBOARD — coverage, actions, scoped stat cards, filter toolbar
// and the student table.  (v6.2.17, redesigned v6.3.0)
//
// v6.3.0 changes:
//  • Stat cards are now SCOPED — they recount inside the current Category /
//    Course / Search selection instead of always showing whole-of-site totals,
//    and they are rendered directly above the filter toolbar.
//  • Every card is a one-click status filter with a visible active state.
//  • New: Clear filters, active-filter chips, per-page selector (25/50/100/200),
//    sortable column headers, PDF export, and a proper empty state.
//  • The Course dropdown is rebuilt (options added/removed, not just hidden) so
//    it genuinely narrows to the selected Category in every browser.
// All markup lives in templates/usi_settings_dashboard.mustache.
// ═══════════════════════════════════════════════════════════════════════════

// ── Scoped counts (category / course / search aware) ─────────────────────────
$scope = $usiscopecounts($usisearch, $usicat, $usicourse, $usirule, $usisubcat, $usiclass);

// Filtered result set + total, computed HERE rather than just before the table, because
// the download row inside the filter card states how many rows the export will contain
// and therefore needs the count before the table is rendered.
list($twhere, $tparams) = $usibuildwhere(
    $usifilter, $usisearch, $usicat, $usicourse, $usirule, $usisubcat, $usiclass
);
$usitotal = (int) $DB->count_records_sql($usiscope->student_count_sql($twhere), $tparams);
// The DOB banner stays whole-of-site: it is a data-quality alert, not a view.
$nmissingdoball = (int) $DB->count_records_select(
    'local_rtocompliance_students',
    "usi IS NOT NULL AND usi <> '' AND (dateofbirth IS NULL OR dateofbirth = 0)");

$usiscoped   = ($usicat > 0 || $usisubcat > 0 || $usicourse > 0 || $usisearch !== ''
    || $usirule !== 'all' || $usiclass !== 'all');
$usihasfilter = ($usiscoped || $usifilter !== 'all');

// Friendly names for the current scope (used in chips and the coverage note).
// format_string() output is already HTML-escaped, so it is rendered unescaped below.
$usicatname = '';
if ($usicat > 0 && ($cc = $DB->get_record('course_categories', ['id' => $usicat], 'id, name'))) {
    $usicatname = format_string($cc->name);
}
$usisubcatname = '';
if ($usisubcat > 0 && ($sc = $DB->get_record('course_categories', ['id' => $usisubcat], 'id, name'))) {
    $usisubcatname = format_string($sc->name);
}
$usicoursename = '';
if ($usicourse > 0 && ($cx = $DB->get_record('course', ['id' => $usicourse], 'id, fullname'))) {
    $usicoursename = format_string($cx->fullname);
}

// ── URL builder: keeps the whole view state (filter + scope + sort + paging) ──
$usiurl = function (array $overrides = []) use ($usifilter, $usisearch, $usicat, $usicourse,
                                                  $usiperpage, $usisort, $usidir, $usirule,
                                                  $usisubcat, $usiclass) {
    $params = array_merge(
        [
            'usifilter'  => $usifilter,
            'usisearch'  => $usisearch,
            'usicat'     => $usicat,
            'usisubcat'  => $usisubcat,
            'usicourse'  => $usicourse,
            'usiclass'   => $usiclass,
            'usirule'    => $usirule,
            'usiperpage' => $usiperpage,
            'usisort'    => $usisort,
            'usidir'     => $usidir,
    ], $overrides);
    // Drop defaults so shared/bookmarked URLs stay readable.
    if (($params['usifilter'] ?? 'all') === 'all')   { unset($params['usifilter']); }
    if (($params['usirule'] ?? 'all') === 'all')     { unset($params['usirule']); }
    if (($params['usiclass'] ?? 'all') === 'all')    { unset($params['usiclass']); }
    if (trim((string) ($params['usisearch'] ?? '')) === '') { unset($params['usisearch']); }
    if ((int) ($params['usicat'] ?? 0) === 0)        { unset($params['usicat']); }
    if ((int) ($params['usisubcat'] ?? 0) === 0)     { unset($params['usisubcat']); }
    if ((int) ($params['usicourse'] ?? 0) === 0)     { unset($params['usicourse']); }
    if ((int) ($params['usiperpage'] ?? 50) === 50)  { unset($params['usiperpage']); }
    if (($params['usisort'] ?? 'name') === 'name' && ($params['usidir'] ?? 'ASC') === 'ASC') {
        unset($params['usisort'], $params['usidir']);
    }
    return new moodle_url('/local/rtocompliance/usi_settings.php', $params);
};

$clearurl = (new moodle_url('/local/rtocompliance/usi_settings.php'))->out(false);
$dash = [
    'hasfilter' => $usihasfilter,
    'clearurl' => $clearurl,
];

// ── Verification coverage banner (scoped) ────────────────────────────────────
$covtot = $scope['withusi'];
$covver = $scope['verified'];
$pctverified = $covtot > 0 ? round($covver / $covtot * 100, 1) : 0.0;
$covwhere = '';
if ($usicoursename !== '') {
    $covwhere = get_string('usi_s_cov_incourse', 'local_rtocompliance', $usicoursename);
} else if ($usisubcatname !== '') {
    $covwhere = get_string('usi_s_cov_insubcat', 'local_rtocompliance', $usisubcatname);
} else if ($usicatname !== '') {
    $covwhere = get_string('usi_s_cov_incat', 'local_rtocompliance', $usicatname);
}
if ($usiclass !== 'all') {
    $coverageclasslabel = \local_rtocompliance\usi\student_scope::classification_labels()[$usiclass]
        ?? $usiclass;
    $covwhere .= get_string('usi_s_cov_class', 'local_rtocompliance', s($coverageclasslabel));
}
$dash['coverage'] = [
    'scoped' => $usiscoped,
    'pct' => $pctverified,
    'width' => max(0, min(100, $pctverified)),
    'level' => $pctverified >= 90 ? 'good' : ($pctverified >= 50 ? 'warn' : 'bad'),
    'summary' => get_string('usi_s_cov_summary', 'local_rtocompliance', (object) ['verified' => $covver, 'total' => $covtot]),
    'where' => $covwhere,
];

// ── Action bar ───────────────────────────────────────────────────────────────
$reverifyurl = new moodle_url(
    '/local/rtocompliance/usi_settings.php',
    ['usiaction' => 'reverifyall', 'sesskey' => sesskey()]);
$conntesturl = new moodle_url(
    '/local/rtocompliance/usi_settings.php',
    ['usiaction' => 'conntest', 'sesskey' => sesskey()]);
$exportcururl   = $usiurl(['usiexport' => 'csv', 'sesskey' => sesskey()]);
$exportpdfurl   = $usiurl(['usiexport' => 'pdf', 'sesskey' => sesskey()]);
$exportnodoburl = $usiurl(['usiexport' => 'nodob', 'sesskey' => sesskey()]);
$fixdoburl      = new moodle_url('/local/rtocompliance/students.php', ['filter' => 'usimissingdob']);
$dash['conntesturl'] = $conntesturl->out(false);
$dash['reverifyurl'] = $reverifyurl->out(false);
$dash['csvurl'] = $exportcururl->out(false);
$dash['pdfurl'] = $exportpdfurl->out(false);
$dash['nodoburl'] = $exportnodoburl->out(false);
$dash['fixdoburl'] = $fixdoburl->out(false);

// ── Missing-DOB alert + round-trip CSV upload (whole-of-site count) ──────────
$dash['dobalert'] = false;
if ($nmissingdoball > 0) {
    $dash['dobalert'] = [
        'count' => $nmissingdoball,
        'uploadurl' => (new moodle_url('/local/rtocompliance/usi_settings.php', [
            'usiclass' => $usiclass,
            'usicat' => $usicat,
            'usisubcat' => $usisubcat,
            'usicourse' => $usicourse,
            'usirule' => $usirule,
            'usisearch' => $usisearch,
            'usiperpage' => $usiperpage,
            'usisort' => $usisort,
            'usidir' => $usidir,
        ]))->out(false),
        'sesskey' => sesskey(),
        'nospreadsheet' => get_string('usi_s_nospreadsheet', 'local_rtocompliance', s($fixdoburl->out(false))),
    ];
}

// ── Scoped stat cards — each one is a status filter ─────────────────────────
// Each card: [filter key, label, count, tooltip]. The card colour comes from a CSS class
// named after the filter key (.rtoc-usis-card-<key>).
$cards = [
    ['all', $filteropts['all'], $scope['total'], get_string('usi_s_card_all_tip', 'local_rtocompliance')],
    ['withusi', $filteropts['withusi'], $scope['withusi'], get_string('usi_s_card_withusi_tip', 'local_rtocompliance')],
    ['verified', get_string('usi_s_card_verified', 'local_rtocompliance'), $scope['verified'],
        get_string('usi_s_card_verified_tip', 'local_rtocompliance')],
    ['unverified', $filteropts['unverified'], $scope['unverified'], get_string('usi_s_card_unverified_tip', 'local_rtocompliance')],
    ['failed', $filteropts['failed'], $scope['failed'], get_string('usi_s_card_failed_tip', 'local_rtocompliance')],
    ['review', get_string('usi_s_card_review', 'local_rtocompliance'), $scope['review'],
        get_string('usi_s_card_review_tip', 'local_rtocompliance')],
    ['missingdob', $filteropts['missingdob'], $scope['missingdob'], get_string('usi_s_card_missingdob_tip', 'local_rtocompliance')],
    ['nousi', $filteropts['nousi'], $scope['nousi'], get_string('usi_s_card_nousi_tip', 'local_rtocompliance')],
];
$dash['cards'] = [];
foreach ($cards as $c) {
    $dash['cards'][] = [
        'key' => $c[0],
        'label' => $c[1],
        'count' => (int) $c[2],
        'tip' => $c[3],
        'active' => ($usifilter === $c[0]),
        'url' => $usiurl(['usifilter' => $c[0], 'usipage' => 0])->out(false),
    ];
}

// EXEMPTIONS ARE A SLIM ROW, NOT A NINTH CARD. Eight cards fill a four-column grid in two
// clean rows; a ninth would sit alone on a third row. Rendered only when there is something
// to say, so a site with no exemptions recorded sees nothing extra.
$exemptchips = [
    ['offshoreexempt', get_string('usi_s_chip_offshore', 'local_rtocompliance'), $scope['offshoreexempt'],
        get_string('usi_s_chip_offshore_tip', 'local_rtocompliance')],
    ['exemptany', $filteropts['exemptany'], $scope['exemptany'] ?? null,
        get_string('usi_s_chip_exemptany_tip', 'local_rtocompliance')],
    ['nousiincludingexempt', $filteropts['nousiincludingexempt'], $scope['nousiincludingexempt'] ?? null,
        get_string('usi_s_chip_inclexempt_tip', 'local_rtocompliance')],
];
$anyexempt = false;
$dash['exempts'] = [];
foreach ($exemptchips as $chip) {
    list($key, $label, $count, $tip) = $chip;
    if ((int) $count > 0) {
        $anyexempt = true;
    }
    $dash['exempts'][] = [
        'label' => $label,
        'count' => (int) $count,
        'tip' => $tip,
        'active' => ($usifilter === $key),
        'url' => $usiurl(['usifilter' => $key, 'usipage' => 0])->out(false),
    ];
}
$dash['showexempts'] = $anyexempt || in_array($usifilter, ['offshoreexempt', 'exemptany', 'nousiincludingexempt'], true);

// ── Filter toolbar ───────────────────────────────────────────────────────────
// SUBCATEGORY-FILTER (v6.3.3): three levels, not two.
//   Category     — top-level categories only (depth 1)
//   Sub-category — every category beneath the selected one, at any depth, indented
//   Course       — narrowed by whichever of the two is selected
// Each option carries its category path so the cascade can be done client-side using
// exactly the same containment rule the server uses.
//
// ESCAPING (v6.3.3): format_string() already converts a bare "&" to "&amp;", so category
// and course names are emitted unescaped ({{{ }}}) in the template; raw values use {{ }}.
$usiallcats = $DB->get_records('course_categories', null, 'path', 'id, name, depth, parent, path');
$catopts = [];
$subopts = [];
foreach ($usiallcats as $cc) {
    if ((int) $cc->depth === 1) {
        $catopts[] = ['value' => (int) $cc->id, 'label' => format_string($cc->name),
            'selected' => ((int) $usicat === (int) $cc->id)];
    } else {
        $subopts[] = [
            'value' => (int) $cc->id,
            'label' => str_repeat('— ', max(0, (int) $cc->depth - 2)) . format_string($cc->name),
            'path'  => (string) $cc->path,
            'selected' => ((int) $usisubcat === (int) $cc->id),
        ];
    }
}
// Each course carries its category path so the Course dropdown can be narrowed to the
// selected Category (and every subcategory below it) client-side. The helper applies the
// selected course type here too.
$usicoursemeta = $usiscope->get_course_options($usiclass);
$usiclasslabels = \local_rtocompliance\usi\student_scope::classification_labels();
$usicoursecompatibility = $usiscope->course_is_compatible($usicourse, $usiclass);

// A bookmarked/hand-edited URL can name a course incompatible with the selected
// type. Keep that option visible and selected, with an explicit warning, rather
// than silently broadening the query to all compatible courses.
if ($usicourse > 0 && !isset($usicoursemeta[$usicourse])) {
    $allcoursemeta = $usiscope->get_course_options('all');
    if (isset($allcoursemeta[$usicourse])) {
        $selectedcourse = $allcoursemeta[$usicourse];
        $selectedcourse->incompatible = 1;
        $selectedcourse->compatible = 0;
        $usicoursemeta[$usicourse] = $selectedcourse;
    }
}
$courseopts = [];
foreach ($usicoursemeta as $co) {
    $incompatible = !empty($co->incompatible);
    $label = format_string($co->fullname);
    if ($incompatible) {
        $label = get_string('usi_s_course_incompatible', 'local_rtocompliance', $label);
    }
    $courseopts[] = [
        'value' => (int) $co->id,
        'label' => $label,
        'path' => (string) $co->catpath,
        'compatible' => $incompatible ? '0' : '1',
        'selected' => ((int) $usicourse === (int) $co->id),
    ];
}
$mkopts = function (array $labels, string $current) {
    $out = [];
    foreach ($labels as $k => $lbl) {
        $out[] = ['value' => $k, 'label' => $lbl, 'selected' => ((string) $current === (string) $k)];
    }
    return $out;
};
$usiruleopts = [
    'all'     => get_string('usi_s_rule_all', 'local_rtocompliance'),
    'post'    => get_string('usi_s_rule_post', 'local_rtocompliance'),
    'pre'     => get_string('usi_s_rule_pre', 'local_rtocompliance'),
    'undated' => get_string('usi_s_rule_undatedopt', 'local_rtocompliance'),
];
$perpageopts = [];
foreach ($usiperpageopts as $pp) {
    $perpageopts[] = ['value' => $pp, 'label' => get_string('usi_s_perpage', 'local_rtocompliance', $pp),
        'selected' => ($usiperpage === $pp)];
}
$mismatch = '';
if ($usicourse > 0 && $usiclass !== 'all' && $usicoursecompatibility !== true) {
    $mismatch = get_string('usi_s_mismatch', 'local_rtocompliance',
        get_string(($usicoursecompatibility === null) ? 'usi_s_mismatch_gone' : 'usi_s_mismatch_class', 'local_rtocompliance'));
}
$dash['toolbar'] = [
    'mismatch' => $mismatch,
    'usisort' => $usisort,
    'usidir' => $usidir,
    'statusopts' => $mkopts($filteropts, $usifilter),
    'classopts' => $mkopts($usiclasslabels, $usiclass),
    'catopts' => $catopts,
    'subopts' => $subopts,
    'courseopts' => $courseopts,
    'ruleopts' => $mkopts($usiruleopts, $usirule),
    'search' => $usisearch,
    'perpageopts' => $perpageopts,
    // DOWNLOAD-ROW (v6.3.6): duplicates of the export links inside the filter card. They
    // carry no .btn class so no theme print stylesheet can hide them.
    'dlcount' => get_string($usitotal === 1 ? 'usi_s_dl_count' : 'usi_s_dl_counts', 'local_rtocompliance',
        number_format($usitotal)),
];

// ── Active filter chips (each chip removes just that one filter) ─────────────
$chips = [];
if ($usihasfilter) {
    if ($usifilter !== 'all') {
        $chips[] = ['url' => $usiurl(['usifilter' => 'all', 'usipage' => 0])->out(false),
            'label' => get_string('usi_s_chip_status', 'local_rtocompliance'), 'value' => s($filteropts[$usifilter] ?? $usifilter)];
    }
    if ($usiclass !== 'all') {
        $chips[] = ['url' => $usiurl(['usiclass' => 'all', 'usipage' => 0])->out(false),
            'label' => get_string('usi_s_chip_class', 'local_rtocompliance'), 'value' => s($usiclasslabels[$usiclass] ?? $usiclass)];
    }
    if ($usicat > 0) {
        // $usicatname already came through format_string(), which escapes '&'.
        $chips[] = ['url' => $usiurl(['usicat' => 0, 'usisubcat' => 0, 'usipage' => 0])->out(false),
            'label' => get_string('usi_s_chip_cat', 'local_rtocompliance'), 'value' => $usicatname];
    }
    if ($usisubcat > 0) {
        $chips[] = ['url' => $usiurl(['usisubcat' => 0, 'usipage' => 0])->out(false),
            'label' => get_string('usi_s_chip_subcat', 'local_rtocompliance'), 'value' => $usisubcatname];
    }
    if ($usicourse > 0) {
        $chips[] = ['url' => $usiurl(['usicourse' => 0, 'usipage' => 0])->out(false),
            'label' => get_string('usi_s_chip_course', 'local_rtocompliance'), 'value' => $usicoursename];
    }
    if ($usirule !== 'all') {
        $rulechip = [
            'post'    => get_string('usi_s_chiprule_post', 'local_rtocompliance'),
            'pre'     => get_string('usi_s_chiprule_pre', 'local_rtocompliance'),
            'undated' => get_string('usi_s_rule_undated', 'local_rtocompliance'),
        ];
        $chips[] = ['url' => $usiurl(['usirule' => 'all', 'usipage' => 0])->out(false),
            'label' => get_string('usi_s_chip_rule', 'local_rtocompliance'), 'value' => s($rulechip[$usirule] ?? $usirule)];
    }
    if ($usisearch !== '') {
        $chips[] = ['url' => $usiurl(['usisearch' => '', 'usipage' => 0])->out(false),
            'label' => get_string('usi_s_chip_search', 'local_rtocompliance'), 'value' => '"' . s($usisearch) . '"'];
    }
}
$dash['chips'] = $chips;

// ── Dynamic Sub-category and Course dropdowns (v6.3.3) ──────────────────────
// Three-level cascade: Category narrows Sub-category, and both narrow Course.
// Options are REBUILT (nodes removed and re-added) rather than hidden. Containment is
// tested on the category path, exactly as the server does it.
$PAGE->requires->js_call_amd('local_rtocompliance/pages', 'usiCascade', [[
    'nosubs' => get_string('usi_cascade_nosubs', 'local_rtocompliance'),
    'allsubs' => get_string('usi_cascade_allsubs', 'local_rtocompliance'),
    'nocourses' => get_string('usi_cascade_nocourses', 'local_rtocompliance'),
    'allcourses' => get_string('usi_cascade_allcourses', 'local_rtocompliance'),
    'course' => get_string('usi_cascade_course', 'local_rtocompliance'),
    'courses' => get_string('usi_cascade_courses', 'local_rtocompliance'),
    'insub' => get_string('usi_cascade_insub', 'local_rtocompliance'),
    'insubs' => get_string('usi_cascade_insubs', 'local_rtocompliance'),
    'incategory' => get_string('usi_cascade_incategory', 'local_rtocompliance'),
]]);

// ── Query + render the table ─────────────────────────────────────────────────
// Never leave the admin stranded on an out-of-range page after tightening a filter.
$usimaxpage = ($usitotal > 0) ? (int) ceil($usitotal / $usiperpage) - 1 : 0;
if ($usipage > $usimaxpage) {
    $usipage = max(0, $usimaxpage);
}

$listsql = $usiscope->student_select_sql($twhere, $usiorderby);
$rows = $DB->get_records_sql($listsql, $tparams, $usipage * $usiperpage, $usiperpage);

// Status pill: [css modifier, label] for each verification status code.
$usipill = function ($code, $usi) {
    if ($usi === null || trim((string) $usi) === '') {
        return ['nousi', get_string('usi_s_pill_nousi', 'local_rtocompliance')];
    }
    switch ((int) $code) {
        case 1:
            return ['verified', get_string('usi_s_card_verified', 'local_rtocompliance')];
        case 2:
            return ['failed', get_string('usi_s_pill_failed', 'local_rtocompliance')];
        case 3:
            return ['pending', get_string('usi_s_pill_pending', 'local_rtocompliance')];
        case 4:
            return ['review', get_string('usi_s_card_review', 'local_rtocompliance')];
        default:
            return ['unverified', get_string('usi_s_status_unverified', 'local_rtocompliance')];
    }
};

$dash['hasrows'] = !empty($rows);
$dash['emptytext'] = get_string($usihasfilter ? 'usi_s_empty_filtered' : 'usi_s_empty_none', 'local_rtocompliance');
if (!empty($rows)) {
    // Sortable headers: click to sort, click again to flip direction.
    $heads = [];
    foreach ($usisortcols as $key => $label) {
        $isactive = ($usisort === $key);
        $nextdir  = ($isactive && $usidir === 'ASC') ? 'DESC' : 'ASC';
        $heads[] = [
            'label' => $label,
            'url' => $usiurl(['usisort' => $key, 'usidir' => $nextdir, 'usipage' => 0])->out(false),
            'tip' => get_string('usi_s_sortby', 'local_rtocompliance', $label),
            'active' => $isactive,
            'asc' => ($isactive && $usidir === 'ASC'),
        ];
    }
    // Column order on screen differs from the sort-key order: name, username, email, ...
    $order = ['name', 'username', 'email', 'clientid', 'usi', 'dob', 'status', 'vdate'];
    $keyed = array_combine(array_keys($usisortcols), $heads);
    $dash['heads'] = array_map(function ($k) use ($keyed) {
        return $keyed[$k];
    }, $order);

    $trows = [];
    foreach ($rows as $r) {
        list($pillcls, $pilltext) = $usipill($r->usiverified, $r->usi);
        $hasdob = (!empty($r->dateofbirth) && (int) $r->dateofbirth !== 0);
        $trows[] = [
            'name' => trim($r->firstname . ' ' . $r->lastname),
            'url' => (new moodle_url('/local/rtocompliance/student_profile.php', ['userid' => $r->userid]))->out(false),
            'username' => (string) $r->username,
            'email' => (string) $r->email,
            'clientid' => (string) $r->clientid,
            'usi' => ($r->usi !== null && trim((string) $r->usi) !== '') ? (string) $r->usi : '',
            'dob' => $hasdob ? userdate((int) $r->dateofbirth, '%d/%m/%Y') : '',
            'pillcls' => $pillcls,
            'pilltext' => $pilltext,
            'vdate' => (!empty($r->usiverifieddate) && (int) $r->usiverifieddate > 0)
                ? userdate((int) $r->usiverifieddate, '%d/%m/%Y') : '—',
        ];
    }
    $dash['rows'] = $trows;

    // Pagination + range summary (both keep the full view state).
    $range = (object) [
        'from' => min($usipage * $usiperpage + 1, $usitotal),
        'to' => min(($usipage + 1) * $usiperpage, $usitotal),
        'total' => $usitotal,
    ];
    $dash['showing'] = get_string($usihasfilter ? 'usi_s_showing_filtered' : 'usi_s_showing', 'local_rtocompliance', $range);
    $dash['dlall'] = get_string('usi_s_dlall_csv', 'local_rtocompliance', number_format($usitotal));
    $dash['pagingbar'] = $OUTPUT->paging_bar($usitotal, $usipage, $usiperpage, $usiurl(), 'usipage');
}

echo $OUTPUT->render_from_template('local_rtocompliance/usi_settings_dashboard', $dash);

echo $OUTPUT->footer();
