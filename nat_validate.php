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
 * RTO Compliance plugin — nat_validate.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// ─────────────────────────────────────────────────────────────────────────────
// AVETMISS Pre-Submission Validation Report  (local_rtocompliance)
//
// READ-ONLY.  Performs NO database writes of any kind.  Safe to run on
// production at any time.
//
// PURPOSE
// -------
// Checks every reportable student and every enrolment against the NCVER /
// AVETMISS edit rules BEFORE the RTO exports their NAT files, so that a
// quarterly submission is not rejected at the collection gateway.  Findings are
// classified as ERROR (will fail / be rejected at NCVER) or WARNING (should be
// reviewed).  The whole finding set can be streamed as CSV via ?export=csv.
// ─────────────────────────────────────────────────────────────────────────────

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\avetmiss_codes;

admin_externalpage_setup('local_rtocompliance_natvalidate');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

raise_memory_limit(MEMORY_EXTRA);
\core_php_time_limit::raise(300);

$export = optional_param('export', '', PARAM_ALPHA);

$strtitle = (get_string_manager()->string_exists('natvalidate', 'local_rtocompliance'))
    ? get_string('natvalidate', 'local_rtocompliance')
    : get_string('dnv_title', 'local_rtocompliance');

$PAGE->set_url(new moodle_url('/local/rtocompliance/nat_validate.php'));
$PAGE->set_title($strtitle);
$PAGE->set_heading($strtitle);

// ─── Sensible working-set caps (process with recordsets, not one giant load) ──
const LOCAL_RTOCOMPLIANCE_NATVAL_MAX_STUDENTS = 8000;    // Reportable students processed
const LOCAL_RTOCOMPLIANCE_NATVAL_MAX_ENROL    = 30000;   // Enrolments processed
const LOCAL_RTOCOMPLIANCE_NATVAL_ROWS_PER_CARD = 100;    // Rows shown per finding card

// ─── Validation code sets ────────────────────────────────────────────────────
$sexcodes        = avetmiss_codes::get_sex_codes();               // M / F / @
$indigcodes      = avetmiss_codes::get_indigenous_status_codes(); // 1-4 / @
$langcodes       = avetmiss_codes::get_language_codes();
$countrycodes    = avetmiss_codes::get_country_codes();
$labourcodes     = avetmiss_codes::get_labour_force_status_codes();
$schoolcodes     = avetmiss_codes::get_school_level_codes();
$atschoolcodes   = avetmiss_codes::get_at_school_flag_codes();    // Y / N
$statecodes      = avetmiss_codes::get_state_codes();
$deliverycodes   = avetmiss_codes::get_delivery_mode_nat_codes(); // 10/20/30/40/90
$fundingcodes    = avetmiss_codes::get_funding_source_national_codes();

// AVETMISS 2.3 outcome set that NCVER accepts on a training-activity record.
$validoutcomes = ['20', '30', '40', '51', '52', '60', '61', '70', '81', '82', '85', '90'];
// Outcomes that represent a FINAL result — these REQUIRE an activity end date.
$finaloutcomes = ['20', '30', '40', '51', '52', '60', '61', '81', '82'];

// ─── Small helpers ────────────────────────────────────────────────────────────
if (!function_exists('local_rtocompliance_natval_blank')) {
    function local_rtocompliance_natval_blank($v): bool {
        return $v === null || trim((string)$v) === '';
    }
}
if (!function_exists('local_rtocompliance_natval_valid_code')) {
    // A value is valid if it is a key in the supplied code=>label map. The maps
    // already carry the accepted "not stated" placeholders (@, @@, @@@@) for the
    // fields where NCVER permits them, so isset() covers "not stated is valid".
    function local_rtocompliance_natval_valid_code($v, array $codes): bool {
        return isset($codes[trim((string)$v)]);
    }
}
if (!function_exists('local_rtocompliance_natval_fullname')) {
    // Lazily resolve userid -> display name with a static cache so we never fire
    // one query per row. Read-only.
    function local_rtocompliance_natval_fullname($userid): string {
        static $cache = [];
        global $DB;
        $userid = (int)$userid;
        if (!$userid) {
            return '';
        }
        if (array_key_exists($userid, $cache)) {
            return $cache[$userid];
        }
        try {
            $u = $DB->get_record('user', ['id' => $userid], 'id, ' . implode(', ', \core_user\fields::get_name_fields()));
            $cache[$userid] = $u ? fullname($u) : '';
        } catch (\Throwable $e) {
            $cache[$userid] = '';
        }
        return $cache[$userid];
    }
}

// ─── Finding collector ────────────────────────────────────────────────────────
$blank = get_string('dnv_blank', 'local_rtocompliance');
$sevlabels = [
    'ERROR' => get_string('dnv_sev_error', 'local_rtocompliance'),
    'WARNING' => get_string('dnv_sev_warning', 'local_rtocompliance'),
];
$findings = [];   // Flat list: each = severity, category, ref, field, message
$add = function (string $severity, string $category, string $ref, string $field, string $message) use (&$findings) {
    $findings[] = [
        'severity' => $severity,
        'category' => $category,
        'ref'      => $ref,
        'field'    => $field,
        'message'  => $message,
    ];
};

$studentschecked   = 0;
$enrolmentschecked = 0;
$studentstruncated = false;
$enroltruncated    = false;
$dataerror         = '';   // Surfaced non-fatally in the UI

$studenttable   = 'local_rtocompliance_students';
$enrolmenttable = 'local_rtocompliance_enrolments';

$studentmeta = [];   // studentid => ['clientid'=>.., 'userid'=>..]
$reportable  = [];   // studentid => true (has >= 1 enrolment row)

// ─── Pass 0: which students are reportable + lightweight id->clientid map ──────
if ($DB->get_manager()->table_exists($enrolmenttable)) {
    try {
        $rs = $DB->get_recordset_sql(
            "SELECT DISTINCT studentid FROM {" . $enrolmenttable . "} WHERE studentid > 0"
        );
        foreach ($rs as $row) {
            $reportable[(int)$row->studentid] = true;
        }
        $rs->close();
    } catch (\Throwable $e) {
        $dataerror .= get_string('dnv_err_ownership', 'local_rtocompliance', $e->getMessage()) . ' ';
    }
}

if ($DB->get_manager()->table_exists($studenttable)) {
    try {
        $rs = $DB->get_recordset($studenttable, null, 'id ASC', 'id, clientid, userid', 0, LOCAL_RTOCOMPLIANCE_NATVAL_MAX_STUDENTS + 5000);
        foreach ($rs as $s) {
            $studentmeta[(int)$s->id] = ['clientid' => $s->clientid, 'userid' => (int)$s->userid];
        }
        $rs->close();
    } catch (\Throwable $e) {
        $dataerror .= get_string('dnv_err_studentindex', 'local_rtocompliance', $e->getMessage()) . ' ';
    }
}

// ─── Pass 1: STUDENT rules (reportable students only) ─────────────────────────
if ($DB->get_manager()->table_exists($studenttable)) {
    try {
        $fields = 'id, userid, clientid, usi, usiverified, dateofbirth, sex, suburb, statecode, '
            . 'postcode, indigenousstatus, languageathome, countryofbirth, labourforcestatus, '
            . 'highestschoollevel, atschoolflag, disabilityflag, disabilitytypes, prioreducationflag, '
            . 'priorachevement1, priorachevement2, priorachevement3, priorachevement4, profilecomplete';
        $rs = $DB->get_recordset($studenttable, null, 'id ASC', $fields);
        foreach ($rs as $s) {
            $sid = (int)$s->id;
            if (empty($reportable[$sid])) {
                continue;   // prospect-only record — do not flag
            }
            if ($studentschecked >= LOCAL_RTOCOMPLIANCE_NATVAL_MAX_STUDENTS) {
                $studentstruncated = true;
                break;
            }
            $studentschecked++;

            $clientid = !local_rtocompliance_natval_blank($s->clientid) ? trim($s->clientid) : ('student#' . $sid);
            $name = local_rtocompliance_natval_fullname($s->userid);
            $ref = $clientid . ($name !== '' ? ' (' . $name . ')' : '');

            // USI --------------------------------------------------------------
            $usires = avetmiss_codes::validate_usi($s->usi);
            if (local_rtocompliance_natval_blank($s->usi) || empty($usires['valid'])) {
                $msg = local_rtocompliance_natval_blank($s->usi)
                    ? get_string('dnv_msg_usi_missing', 'local_rtocompliance')
                    : get_string('dnv_msg_usi_invalid', 'local_rtocompliance', $usires['error'] ?? get_string('dnv_bad_format', 'local_rtocompliance'));
                $add('ERROR', get_string('dnv_cat_usi', 'local_rtocompliance'), $ref, 'usi', $msg);
            } else if ((int)$s->usiverified === 0) {
                $add('WARNING', get_string('dnv_cat_usi', 'local_rtocompliance'), $ref, 'usiverified', get_string('dnv_msg_usi_unverified', 'local_rtocompliance'));
            }

            // Date of birth ----------------------------------------------------
            // v6.3.10: pre-1970 DOBs are NEGATIVE timestamps and are valid; only
            // 0, a pre-1900 date (clearly bad data) or a future date is an error.
            if (
                local_rtocompliance_natval_blank($s->dateofbirth) || !is_numeric($s->dateofbirth) || (int)$s->dateofbirth === 0
                    || (int)$s->dateofbirth < -2208988800 || (int)$s->dateofbirth > time()
            ) {
                $add('ERROR', get_string('dnv_cat_dob', 'local_rtocompliance'), $ref, 'dateofbirth', get_string('dnv_msg_dob', 'local_rtocompliance'));
            }

            // Sex (real value required; '@' Not stated is an ERROR here) --------
            $sexval = trim((string)$s->sex);
            if ($sexval !== 'M' && $sexval !== 'F') {
                $add('ERROR', get_string('dnv_cat_sex', 'local_rtocompliance'), $ref, 'sex', get_string('dnv_msg_sex', 'local_rtocompliance', $sexval === '' ? $blank : $sexval));
            }

            // Postcode (4 digits unless overseas '99' / placeholder) -----------
            $pc = trim((string)$s->postcode);
            $isoverseas = (trim((string)$s->statecode) === '99');
            $pcplaceholder = ($pc === '' || $pc === '0000' || $pc === '9999');
            if (!$isoverseas && !preg_match('/^\d{4}$/', $pc)) {
                $add('ERROR', get_string('dnv_cat_postcode', 'local_rtocompliance'), $ref, 'postcode', get_string('dnv_msg_postcode', 'local_rtocompliance', $pc === '' ? $blank : $pc));
            } else if ($isoverseas && !$pcplaceholder && !preg_match('/^\d{4}$/', $pc)) {
                $add('ERROR', get_string('dnv_cat_postcode', 'local_rtocompliance'), $ref, 'postcode', get_string('dnv_msg_postcode_os', 'local_rtocompliance', $pc));
            }

            // State code -------------------------------------------------------
            if (local_rtocompliance_natval_blank($s->statecode) || !local_rtocompliance_natval_valid_code($s->statecode, $statecodes)) {
                $add('ERROR', get_string('dnv_cat_state', 'local_rtocompliance'), $ref, 'statecode', get_string('dnv_msg_state', 'local_rtocompliance', trim((string)$s->statecode)));
            }

            // Country of birth -------------------------------------------------
            if (local_rtocompliance_natval_blank($s->countryofbirth) || !local_rtocompliance_natval_valid_code($s->countryofbirth, $countrycodes)) {
                $add('ERROR', get_string('dnv_cat_country', 'local_rtocompliance'), $ref, 'countryofbirth', get_string('dnv_msg_country', 'local_rtocompliance', trim((string)$s->countryofbirth)));
            }

            // Language at home -------------------------------------------------
            if (local_rtocompliance_natval_blank($s->languageathome) || !local_rtocompliance_natval_valid_code($s->languageathome, $langcodes)) {
                $add('ERROR', get_string('dnv_cat_language', 'local_rtocompliance'), $ref, 'languageathome', get_string('dnv_msg_language', 'local_rtocompliance', trim((string)$s->languageathome)));
            }

            // Indigenous status (‘@’ Not stated is permitted) ------------------
            if (!local_rtocompliance_natval_valid_code($s->indigenousstatus, $indigcodes)) {
                $add('ERROR', get_string('dnv_cat_indigenous', 'local_rtocompliance'), $ref, 'indigenousstatus', get_string('dnv_msg_indigenous', 'local_rtocompliance', trim((string)$s->indigenousstatus)));
            }

            // Labour force status (‘@@’ Not stated permitted) ------------------
            if (!local_rtocompliance_natval_valid_code($s->labourforcestatus, $labourcodes)) {
                $add('ERROR', get_string('dnv_cat_labour', 'local_rtocompliance'), $ref, 'labourforcestatus', get_string('dnv_msg_labour', 'local_rtocompliance', trim((string)$s->labourforcestatus)));
            }

            // Highest school level (‘@@’ Not stated permitted) -----------------
            if (!local_rtocompliance_natval_valid_code($s->highestschoollevel, $schoolcodes)) {
                $add('ERROR', get_string('dnv_cat_school', 'local_rtocompliance'), $ref, 'highestschoollevel', get_string('dnv_msg_school', 'local_rtocompliance', trim((string)$s->highestschoollevel)));
            }

            // At-school flag (Y/N only) ----------------------------------------
            if (!local_rtocompliance_natval_valid_code($s->atschoolflag, $atschoolcodes)) {
                $add('ERROR', get_string('dnv_cat_atschool', 'local_rtocompliance'), $ref, 'atschoolflag', get_string('dnv_msg_atschool', 'local_rtocompliance', trim((string)$s->atschoolflag)));
            }

            // Disability flag = Y but no disability-type detail (NAT00090) -----
            $distypes = isset($s->disabilitytypes) ? trim((string)$s->disabilitytypes) : '';
            if (trim((string)$s->disabilityflag) === 'Y' && $distypes === '') {
                $add('WARNING', get_string('dnv_cat_disability', 'local_rtocompliance'), $ref, 'disabilitytypes', get_string('dnv_msg_disability', 'local_rtocompliance'));
            }

            // Prior-education flag = Y but no prior-ed detail (NAT00100) --------
            $haspriored = false;
            foreach (['priorachevement1', 'priorachevement2', 'priorachevement3', 'priorachevement4'] as $pf) {
                if (isset($s->$pf) && !local_rtocompliance_natval_blank($s->$pf)) {
                    $haspriored = true;
                    break;
                }
            }
            if (trim((string)$s->prioreducationflag) === 'Y' && !$haspriored) {
                $add('WARNING', get_string('dnv_cat_priored', 'local_rtocompliance'), $ref, 'prioreducationflag', get_string('dnv_msg_priored', 'local_rtocompliance'));
            }
        }
        $rs->close();
    } catch (\Throwable $e) {
        $dataerror .= get_string('dnv_err_students', 'local_rtocompliance', $e->getMessage()) . ' ';
    }
}

// ─── Pass 2: ENROLMENT rules ──────────────────────────────────────────────────
if ($DB->get_manager()->table_exists($enrolmenttable)) {
    try {
        $fields = 'id, studentid, programcode, unitcode, unitname, activitystartdate, activityenddate, '
            . 'scheduledhours, outcomeidentifier, deliverymode, fundingsourcenat, vetflag, status, assessmentdate';
        $rs = $DB->get_recordset($enrolmenttable, null, 'id ASC', $fields);
        $now = time();
        foreach ($rs as $en) {
            if ($enrolmentschecked >= LOCAL_RTOCOMPLIANCE_NATVAL_MAX_ENROL) {
                $enroltruncated = true;
                break;
            }
            $enrolmentschecked++;

            $unit = !local_rtocompliance_natval_blank($en->unitcode) ? trim($en->unitcode) : get_string('dnv_blank_unit', 'local_rtocompliance');
            $sidmeta = $studentmeta[(int)$en->studentid] ?? null;
            $cid = ($sidmeta && !local_rtocompliance_natval_blank($sidmeta['clientid'])) ? trim($sidmeta['clientid']) : ('student#' . (int)$en->studentid);
            $ref = $unit . ' / ' . $cid;

            $outcome  = trim((string)$en->outcomeidentifier);
            $start    = (int)$en->activitystartdate;
            $end      = (int)$en->activityenddate;
            $delivery = trim((string)$en->deliverymode);

            // Outcome identifier -----------------------------------------------
            if ($outcome === '' || !in_array($outcome, $validoutcomes, true)) {
                $add('ERROR', get_string('dnv_cat_outcome', 'local_rtocompliance'), $ref, 'outcomeidentifier', get_string('dnv_msg_outcome', 'local_rtocompliance', $outcome === '' ? $blank : $outcome));
            }

            // Final outcome with no end date -----------------------------------
            if (in_array($outcome, $finaloutcomes, true) && $end <= 0) {
                $add('ERROR', get_string('dnv_cat_enddate', 'local_rtocompliance'), $ref, 'activityenddate', get_string('dnv_msg_enddate', 'local_rtocompliance', $outcome));
            }

            // Start date missing -----------------------------------------------
            if ($start <= 0) {
                $add('ERROR', get_string('dnv_cat_startdate', 'local_rtocompliance'), $ref, 'activitystartdate', get_string('dnv_msg_startdate', 'local_rtocompliance'));
            }

            // End before start -------------------------------------------------
            if ($start > 0 && $end > 0 && $end < $start) {
                $add('ERROR', get_string('dnv_cat_dateorder', 'local_rtocompliance'), $ref, 'activityenddate', get_string('dnv_msg_dateorder', 'local_rtocompliance'));
            }

            // Program code blank -----------------------------------------------
            if (local_rtocompliance_natval_blank($en->programcode)) {
                $add('ERROR', get_string('dnv_cat_programcode', 'local_rtocompliance'), $ref, 'programcode', get_string('dnv_msg_programcode', 'local_rtocompliance'));
            }

            // Unit code blank --------------------------------------------------
            if (local_rtocompliance_natval_blank($en->unitcode)) {
                $add('ERROR', get_string('dnv_cat_unitcode', 'local_rtocompliance'), $ref, 'unitcode', get_string('dnv_msg_unitcode', 'local_rtocompliance'));
            }

            // Continuing (70) but end date already in the past -----------------
            if ($outcome === '70' && $end > 0 && $end < $now) {
                $add('WARNING', get_string('dnv_cat_continuing', 'local_rtocompliance'), $ref, 'outcomeidentifier', get_string('dnv_msg_continuing', 'local_rtocompliance'));
            }

            // Delivery mode invalid --------------------------------------------
            if (!local_rtocompliance_natval_valid_code($en->deliverymode, $deliverycodes)) {
                $add('WARNING', get_string('dnv_cat_delivery', 'local_rtocompliance'), $ref, 'deliverymode', get_string('dnv_msg_delivery', 'local_rtocompliance', $delivery));
            }

            // Funding source (national) invalid --------------------------------
            if (!local_rtocompliance_natval_valid_code($en->fundingsourcenat, $fundingcodes)) {
                $add('WARNING', get_string('dnv_cat_funding', 'local_rtocompliance'), $ref, 'fundingsourcenat', get_string('dnv_msg_funding', 'local_rtocompliance', trim((string)$en->fundingsourcenat)));
            }

            // Scheduled hours empty for a delivered unit -----------------------
            $hoursempty = ($en->scheduledhours === null || (string)$en->scheduledhours === '' || (int)$en->scheduledhours <= 0);
            $isrplorct  = ($outcome === '51' || $outcome === '60');
            if ($hoursempty && !$isrplorct && $delivery !== '90') {
                $add('WARNING', get_string('dnv_cat_hours', 'local_rtocompliance'), $ref, 'scheduledhours', get_string('dnv_msg_hours', 'local_rtocompliance'));
            }
        }
        $rs->close();
    } catch (\Throwable $e) {
        $dataerror .= get_string('dnv_err_enrolments', 'local_rtocompliance', $e->getMessage()) . ' ';
    }
}

// ─── Program recognition (v6.4.4) ─────────────────────────────────────────────
//
// WHY THIS IS HERE AND NOT IN THE EXPORT.
//
// A program nobody has classified is a program we cannot say is nationally
// recognised training. There were two ways to handle that, and the wrong one is
// tempting: hold its activity OUT of the NAT file. That would be a SILENT
// under-report of delivered training, which is itself a breach and is invisible
// until an auditor finds the gap. So nothing is held back - the export reports
// everything it always did - and the unclassified programs are raised HERE, at
// the one moment somebody is looking at the data before lodging it.
//
// One finding per program code, not per enrolment: 1,700 rows saying the same
// thing about one qualification would bury the rest of the report.
if (
    class_exists('\local_rtocompliance\local\recognition')
        && \local_rtocompliance\local\recognition::table_ready()
) {
    try {
        $unclassified = $DB->get_records_sql(
            "SELECT r.qualificationcode AS code,
                    COUNT(e.id)                AS enrolments,
                    COUNT(DISTINCT e.studentid) AS students
               FROM {local_rtocompliance_recognition} r
               JOIN {local_rtocompliance_enrolments} e
                 ON UPPER(TRIM(e.programcode)) = r.qualificationcode
              WHERE r.state = :unknown
           GROUP BY r.qualificationcode
           ORDER BY COUNT(DISTINCT e.studentid) DESC, r.qualificationcode",
            ['unknown' => \local_rtocompliance\local\recognition::STATE_UNKNOWN]
        );

        foreach ($unclassified as $row) {
            $add(
                'WARNING',
                get_string('dnv_cat_unclassified', 'local_rtocompliance'),
                $row->code,
                'programcode',
                get_string('dnv_msg_unclassified', 'local_rtocompliance', (object)[
                    'enrolments' => (int)$row->enrolments,
                    'students' => (int)$row->students,
                ])
            );
        }

        // Enrolments whose program code is blank never reach the check above,
        // because there is no code to join on. They are counted per enrolment as
        // ERRORs elsewhere in this report; this is the one-line summary.
        $noprogram = (int)$DB->count_records_select(
            'local_rtocompliance_enrolments',
            "programcode IS NULL OR TRIM(programcode) = ''"
        );
        if ($noprogram > 0) {
            $nostudents = (int)$DB->get_field_sql(
                "SELECT COUNT(DISTINCT studentid) FROM {local_rtocompliance_enrolments}
                  WHERE programcode IS NULL OR TRIM(programcode) = ''"
            );
            $add(
                'ERROR',
                get_string('dnv_cat_unclassified', 'local_rtocompliance'),
                'ALL',
                'programcode',
                get_string('dnv_msg_noprogram', 'local_rtocompliance', (object)[
                    'enrolments' => $noprogram,
                    'students' => $nostudents,
                ])
            );
        }
    } catch (\Throwable $e) {
        // table_ready() above already covers the not-yet-upgraded case, so anything
        // reaching here is a real fault worth surfacing - but not worth aborting the
        // rest of the report for.
        $dataerror .= get_string('dnv_err_recognition', 'local_rtocompliance', $e->getMessage()) . ' ';
    }
}

// ─── Tally ────────────────────────────────────────────────────────────────────
$errorcount   = 0;
$warningcount = 0;
$bycategory   = [];   // category => ['ERROR'=>n,'WARNING'=>n,'rows'=>[...]]
foreach ($findings as $f) {
    if ($f['severity'] === 'ERROR') {
        $errorcount++;
    } else {
        $warningcount++;
    }
    $cat = $f['category'];
    if (!isset($bycategory[$cat])) {
        $bycategory[$cat] = ['ERROR' => 0, 'WARNING' => 0, 'rows' => []];
    }
    $bycategory[$cat][$f['severity']]++;
    $bycategory[$cat]['rows'][] = $f;
}
// Order categories: those containing errors first, then by total count desc.
uasort(
    $bycategory,
    function ($a, $b) {
        $ae = $a['ERROR'] > 0 ? 1 : 0;
        $be = $b['ERROR'] > 0 ? 1 : 0;
        if ($ae !== $be) {
            return $be - $ae;
        }
        $at = $a['ERROR'] + $a['WARNING'];
        $bt = $b['ERROR'] + $b['WARNING'];
        return $bt - $at;
    }
);

// ─── CSV EXPORT — must happen BEFORE any HTML output ──────────────────────────
if ($export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nat_validation_' . date('Ymd_His') . '.csv"');
    header('Cache-Control: no-cache, must-revalidate');
    $fh = fopen('php://output', 'w');
    fputcsv($fh, [
        get_string('dnv_th_severity', 'local_rtocompliance'),
        get_string('dnv_csv_category', 'local_rtocompliance'),
        get_string('dnv_th_ref', 'local_rtocompliance'),
        get_string('dnv_th_field', 'local_rtocompliance'),
        get_string('dnv_th_message', 'local_rtocompliance'),
    ], ',', '"', '\\');
    foreach ($findings as $f) {
        fputcsv($fh, [$sevlabels[$f['severity']], $f['category'], $f['ref'], $f['field'], $f['message']], ',', '"', '\\');
    }
    fclose($fh);
    exit;
}

// ─── HTML OUTPUT ──────────────────────────────────────────────────────────────
$ready       = ($errorcount === 0);
$csvurl      = new moodle_url('/local/rtocompliance/nat_validate.php', ['export' => 'csv', 'sesskey' => sesskey()]);
$refreshurl  = new moodle_url('/local/rtocompliance/nat_validate.php');

$caps = [];
if ($studentstruncated) {
    $caps[] = get_string('dnv_cap_students', 'local_rtocompliance', LOCAL_RTOCOMPLIANCE_NATVAL_MAX_STUDENTS);
}
if ($enroltruncated) {
    $caps[] = get_string('dnv_cap_enrol', 'local_rtocompliance', LOCAL_RTOCOMPLIANCE_NATVAL_MAX_ENROL);
}
$cards = [];
foreach ($bycategory as $cat => $grp) {
    $rows = [];
    $total = count($grp['rows']);
    $shown = min($total, LOCAL_RTOCOMPLIANCE_NATVAL_ROWS_PER_CARD);
    for ($i = 0; $i < $shown; $i++) {
        $f = $grp['rows'][$i];
        $rows[] = [
            'severity' => $f['severity'],
            'severitylabel' => $sevlabels[$f['severity']],
            'ref' => $f['ref'],
            'field' => $f['field'],
            'message' => $f['message'],
        ];
    }
    $cards[] = [
        'category' => $cat,
        'open' => $grp['ERROR'] > 0,
        'errors' => $grp['ERROR'] > 0
            ? get_string($grp['ERROR'] === 1 ? 'dnv_pill_error' : 'dnv_pill_errors', 'local_rtocompliance', $grp['ERROR']) : '',
        'warnings' => $grp['WARNING'] > 0
            ? get_string($grp['WARNING'] === 1 ? 'dnv_pill_warning' : 'dnv_pill_warnings', 'local_rtocompliance', $grp['WARNING']) : '',
        'rows' => $rows,
        'more' => $total > $shown ? get_string('dnv_more', 'local_rtocompliance', $total - $shown) : '',
    ];
}

$PAGE->add_body_class('path-local-rtocompliance'); // Version 5.9.445: scoped CSS needs this on admin_externalpage pages.
echo $OUTPUT->header();
// Version 5.9.404: render the plugin's left-hand sidebar (this page was missing it).
echo local_rtocompliance_render_nav_header($strtitle);
echo local_rtocompliance_page_banner($strtitle);
echo $OUTPUT->render_from_template('local_rtocompliance/nat_validate_page', [
    'ready' => $ready,
    'heading' => $ready
        ? get_string('dnv_ready', 'local_rtocompliance')
        : get_string($errorcount === 1 ? 'dnv_tofix_one' : 'dnv_tofix', 'local_rtocompliance', $errorcount),
    'studentschecked' => $studentschecked,
    'enrolmentschecked' => $enrolmentschecked,
    'errorcount' => $errorcount,
    'warningcount' => $warningcount,
    'csvurl' => $csvurl->out(false),
    'refreshurl' => $refreshurl->out(false),
    'dataerror' => trim($dataerror),
    'caps' => $caps ? get_string('dnv_cap', 'local_rtocompliance', implode(' ', $caps)) : '',
    'hasfindings' => !empty($findings),
    'cards' => $cards,
]);
echo $OUTPUT->footer();
