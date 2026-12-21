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
 * RTO Compliance plugin — soa_issue.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Version 4.6.101 MULTI-UNIT-SOA — Issue a Statement of Attainment for multiple units.
//
// World-class multi-unit SOA wizard for Australian RTOs. Features:
// - Searchable student picker with live student info card (USI status, completion count)
// - Auto-detected eligible units from Moodle course completions (competency-achieved only)
// - Searchable, sortable, filterable compliance-aware multi-select unit table
// - Per-unit AQF/ASQA compliance indicators (green/amber/red)
// - Suggested SOA Groups: one-click select all units from a qualification
// - Blocking compliance validation before generation
// - Single SOA PDF listing all selected units with immutable compliance snapshot
//
// Moodle mapping: Category = Qualification, Course = Unit, Completion = Outcome

// DIAG-v5.9.51: Step-by-step breadcrumb logging. Each marker writes to a file in
// /tmp AND to the PHP error log AND to Moodle DB config (fallback).
// Check /tmp/rtoc_soa_*.txt or PHP error log, or run in Moodle DB:
// SELECT value FROM mdl_config WHERE plugin='local_rtocompliance' AND name='_soa_cp';
// Remove this block once the root cause of the HTTP 500 is identified.
// v5.9.368 DIAG-REMOVED: the HTTP-500 tracing instrumentation (per-request temp files,
// error_log spam, and a shutdown handler) has been removed. _soa_log() is kept as a
// no-op so the many call sites throughout this file stay valid without side effects.
if (!function_exists('local_rtocompliance_soa_log')) {
    function local_rtocompliance_soa_log(string $step): void {
        /* no-op */
    }
}
local_rtocompliance_soa_log('START pid=' . getmypid() . ' method=' . ($_SERVER['REQUEST_METHOD'] ?? '?') . ' uri=' . ($_SERVER['REQUEST_URI'] ?? '?'));

require_once(__DIR__ . '/../../config.php');
local_rtocompliance_soa_log('config.php loaded');

require_once($CFG->libdir . '/adminlib.php');
local_rtocompliance_soa_log('adminlib.php loaded');

require_once(__DIR__ . '/lib.php');
local_rtocompliance_soa_log('lib.php loaded');
// NOTE: Neither soa_compliance_engine nor usi_platform_client are require_once'd here.
// Both classes live in classes/ and are handled by Moodle's PSR-4 autoloader via the
// use statements below. Explicitly requiring classes/ files on an admin page that loads
// adminlib.php causes "Cannot redeclare class" PHP fatal errors (HTTP 500) on Moodle
// instances with symlinked dirs, because adminlib.php's admin-tree build registers the
// PSR-4 autoloader using a resolved path that differs from the __DIR__-relative path.
// soa_ajax.php does not load adminlib.php and therefore never hits this conflict.
// FIX-SOA-ISSUE-500 v5.2.89: soa_compliance_engine removed.
// FIX-SOA-ISSUE-500 v5.3.8: usi_platform_client removed (same pattern).

use local_rtocompliance\usi\usi_platform_client;

admin_externalpage_setup('local_rtocompliance_soa_issue');
require_login();
local_rtocompliance_soa_log('admin_externalpage_setup done');
$context = context_system::instance();
require_capability('local/rtocompliance:issuecerts', $context);

$PAGE->set_url('/local/rtocompliance/soa_issue.php');
$PAGE->set_title(get_string('csoa_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('csoa_heading', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// SOA-SEARCH-OVERHAUL (v5.9.382): the picker now lists STUDENTS WHO HAVE RESULTS
// (the population that can actually receive an SoA), each tagged with the
// qualifications and categories they belong to — resolved through the
// course→qualification map — so an admin can find the right student by
// qualification or category, not only by name.
raise_memory_limit(MEMORY_HUGE);

// Qualification Builder metadata: code → [category id, name].
$soaqualmeta = [];
foreach (
    $DB->get_records(
        'local_rtocompliance_qualbuilder',
        null,
        '',
        'id, qualificationcode, qualificationname, categoryid'
    ) as $qb
) {
    $code = strtoupper(trim((string)$qb->qualificationcode));
    if ($code !== '') {
        $soaqualmeta[$code] = ['cat' => (int)$qb->categoryid, 'name' => (string)$qb->qualificationname];
    }
}

// Students with at least one result row, surname-first.
$soastudents = $DB->get_records_sql(
    "SELECT u.id AS userid, u.username, u.firstname, u.lastname, u.email
       FROM {local_rtocompliance_students} s
       JOIN {user} u ON u.id = s.userid AND u.deleted = 0
       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
   GROUP BY u.id, u.username, u.firstname, u.lastname, u.email
   ORDER BY u.lastname, u.firstname",
    [],
    0,
    10000
);

// Userid → distinct qualification codes they hold results in.
$soauserquals = [];
foreach (
    $DB->get_records_sql(
        "SELECT " . $DB->sql_concat('u.id', "'|'", 'UPPER(e.programcode)') . " AS k,
            u.id AS userid, UPPER(e.programcode) AS pc
       FROM {local_rtocompliance_students} s
       JOIN {user} u ON u.id = s.userid
       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
      WHERE e.programcode IS NOT NULL AND e.programcode <> ''
   GROUP BY u.id, UPPER(e.programcode)"
    ) as $r
) {
    $soauserquals[(int)$r->userid][] = $r->pc;
}

// Category names for the filter dropdown (only categories used by a built qual).
$soacatnames = [];
$soacatpaths = [];   // v6.3.30: categoryid => category path, for register-only students below.
$soausedcats = array_values(
    array_unique(
        array_filter(
            array_map(
                function ($m) {
                                return $m['cat'];
                },
                $soaqualmeta
            )
        )
    )
);
if (!empty($soausedcats) && $DB->get_manager()->table_exists('course_categories')) {
    [$cin, $cinp] = $DB->get_in_or_equal($soausedcats, SQL_PARAMS_NAMED, 'sc');
    // v6.3.30: keep the category PATH too — used below to place register-only (RPL/credit
    // transfer) students, who have no course to derive a path from.
    foreach ($DB->get_records_select('course_categories', "id $cin", $cinp, '', 'id, name, path') as $cc) {
        $soacatnames[(int)$cc->id] = $cc->name;
        $soacatpaths[(int)$cc->id] = (string)$cc->path;
    }
}

// Version 6.2.80 CASCADE FILTER DATA — sourced from the students' ACTUAL result courses
// (enrolments.courseid), because most qualbuilder products have no Moodle categoryid.
$soaparents  = [];   // parentid => name
$soasubs     = [];   // subid => ['name'=>.., 'parent'=>..]
$soacourses  = [];   // courseid => ['name'=>.., 'catpath'=>..]
if ($DB->get_manager()->table_exists('course_categories')) {
    foreach (
        $DB->get_records_sql(
            "SELECT c.id, c.fullname, cc.id AS catid, cc.name AS catname, cc.parent AS catparent, cc.path AS catpath
           FROM {course} c
           JOIN {course_categories} cc ON cc.id = c.category
          WHERE c.id IN (SELECT DISTINCT e.courseid FROM {local_rtocompliance_enrolments} e
                          WHERE e.courseid IS NOT NULL AND e.courseid > 0)
          ORDER BY cc.path, c.fullname"
        ) as $co
    ) {
        $catid = (int)$co->catid;
        $soacourses[(int)$co->id] = ['name' => (string)$co->fullname, 'catpath' => (string)$co->catpath];
        $soasubs[$catid] = ['name' => (string)$co->catname, 'parent' => (int)$co->catparent];
    }
    $soaparentids = [];
    foreach ($soasubs as $sm) {
        if ((int)$sm['parent'] > 0) {
            $soaparentids[(int)$sm['parent']] = true;
        }
    }
    if (!empty($soaparentids)) {
        [$pina, $pinp] = $DB->get_in_or_equal(array_keys($soaparentids), SQL_PARAMS_NAMED, 'pp');
        foreach ($DB->get_records_select('course_categories', "id $pina", $pinp, '', 'id, name') as $pc) {
            $soaparents[(int)$pc->id] = (string)$pc->name;
        }
    }
}
// Maps userid => distinct course ids they hold results in (Course-level filter + catpaths).
$soausercourses = [];
foreach (
    $DB->get_records_sql(
        "SELECT " . $DB->sql_concat('u.id', "'|'", 'e.courseid') . " AS k, u.id AS userid, e.courseid
       FROM {local_rtocompliance_students} s
       JOIN {user} u ON u.id = s.userid
       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
      WHERE e.courseid IS NOT NULL AND e.courseid > 0
   GROUP BY u.id, e.courseid"
    ) as $r
) {
    $soausercourses[(int)$r->userid][] = (int)$r->courseid;
}
// Maps userid => distinct category paths of their result courses (for parent/sub matching).
$soausercatpaths = [];
foreach ($soausercourses as $uid => $cids) {
    $paths = [];
    foreach ($cids as $cid) {
        if (isset($soacourses[$cid])) {
            $paths[$soacourses[$cid]['catpath']] = true;
        }
    }
    $soausercatpaths[$uid] = array_keys($paths);
}
// REGISTER-ONLY STUDENTS (v6.3.30): a result granted by RPL or credit transfer carries no Moodle
// course (courseid is 0 by design), so it contributes no category path above — and selecting ANY
// parent or sub-category made a student whose credit sits in that qualification disappear from
// the picker. Add the qualification's own category path, but ONLY for the qualifications the
// student actually holds a register-only result in, so this does not widen the filter for
// ordinary delivered results. The Course filter still cannot match a credited unit, which is
// correct: there is no delivery course to match.
if (!empty($soacatpaths) && $DB->get_manager()->table_exists('local_rtocompliance_enrolments')) {
    // Scoped to GRANTED results — manualoutcome = 1 with outcome 51 or 60 — the same predicate
    // the eligible-unit sweep uses. courseid = 0 alone would also catch a NAT-imported historical
    // result, which is not what this is for.
    $regquals = [];   // userid => [PROGRAMCODE, ...] held on a granted (RPL/CT) row.
    foreach (
        $DB->get_records_sql(
            "SELECT " . $DB->sql_concat('u.id', "'|'", 'UPPER(e.programcode)') . " AS k,
                u.id AS userid, UPPER(e.programcode) AS pc
           FROM {local_rtocompliance_students} s
           JOIN {user} u ON u.id = s.userid
           JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
          WHERE e.courseid = 0
            AND e.manualoutcome = 1
            AND e.outcomeidentifier IN ('51', '60')
            AND e.programcode IS NOT NULL AND e.programcode <> ''
       GROUP BY u.id, UPPER(e.programcode)"
        ) as $r
    ) {
        $regquals[(int)$r->userid][] = $r->pc;
    }
    foreach ($regquals as $uid => $qcodes) {
        $paths = $soausercatpaths[$uid] ?? [];
        foreach ($qcodes as $qc) {
            $qcat = (int)($soaqualmeta[$qc]['cat'] ?? 0);
            if ($qcat > 0 && !empty($soacatpaths[$qcat]) && !in_array($soacatpaths[$qcat], $paths, true)) {
                $paths[] = $soacatpaths[$qcat];
            }
        }
        $soausercatpaths[$uid] = $paths;
    }
}

// Build the hidden <option> list with data-quals / data-cats for JS filtering,
// and a richer label including the username and email.
$soastudentoptions = [];
foreach ($soastudents as $st) {
    $uid   = (int)$st->userid;
    $quals = $soauserquals[$uid] ?? [];
    $cats  = [];
    foreach ($quals as $qc) {
        if (isset($soaqualmeta[$qc]['cat']) && $soaqualmeta[$qc]['cat'] > 0) {
            $cats[$soaqualmeta[$qc]['cat']] = true;
        }
    }
    $soastudentoptions[] = [
        'value' => $uid,
        'quals' => implode(' ', $quals),
        'cats' => implode(' ', array_keys($cats)),
        'catpath' => implode(' ', $soausercatpaths[$uid] ?? []),
        'courses' => implode(' ', array_map('strval', $soausercourses[$uid] ?? [])),
        'username' => $st->username,
        'email' => $st->email,
        'label' => get_string('csoa_studentoption', 'local_rtocompliance', [
            'last' => trim($st->lastname),
            'first' => trim($st->firstname),
            'username' => $st->username,
            'email' => $st->email,
        ]),
    ];
}

$ajaxurl  = 'local_rtocompliance_soa_action'; // Web service name; requests go through core/ajax.
$sesskey  = sesskey();
$rtoname  = get_config('local_rtocompliance', 'rtoname') ?: '';
$rtocode  = get_config('local_rtocompliance', 'rtocode') ?: '';

echo $OUTPUT->header();

// FIX-SOA-SESSION-500 (v5.2.38): Credit balance must be fetched AFTER
// $OUTPUT->header() because get_credit_balance() internally calls
// \core\session\manager::write_close().  Calling write_close() before
// $OUTPUT->header() prevented Moodle from writing session cookies/data
// and caused a blank HTTP 500 on production.
$credclient  = new usi_platform_client();
try {
    $credbalance = $credclient->get_credit_balance();
} catch (\Throwable $e) {
    $credbalance = ['ok' => false, 'balance' => null, 'unlimited' => false, 'configured' => false];
    debugging('SOA credit balance fetch failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
}
echo local_rtocompliance_render_nav_header(
    get_string('csoa_heading', 'local_rtocompliance'),
    get_string('certificates', 'local_rtocompliance'),
    '/local/rtocompliance/certificates.php',
    'certificates'
);
echo local_rtocompliance_page_banner(get_string('csoa_heading', 'local_rtocompliance'));

// ── RTO config warning ────────────────────────────────────────────────────────
if (empty($rtoname) || empty($rtocode)) {
    echo $OUTPUT->notification(
        get_string('csoa_configure_rto', 'local_rtocompliance') . ' ' .
        html_writer::link(
            new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_settings']),
            get_string('csoa_configure_rto_btn', 'local_rtocompliance'),
            ['class' => 'btn btn-sm btn-primary ml-2', 'title' => get_string('csoa_configure_rto_tip', 'local_rtocompliance')]
        ),
        'warning'
    );
}

// ── Credit balance panel ──────────────────────────────────────────────────────
$balval  = $credbalance['balance'] ?? 0;
$unlim   = $credbalance['unlimited'] ?? false;
$cfgd    = $credbalance['configured'] ?? false;
if ($unlim) {
    $balclass = 'csoa-bal-ok';
    $ballabel = get_string('csoa_unlimited', 'local_rtocompliance');
} else if ($cfgd) {
    $balclass = ($balval >= 5) ? 'csoa-bal-ok' : 'csoa-bal-low';
    $ballabel = get_string('csoa_credits', 'local_rtocompliance', number_format($balval));
} else {
    $balclass = 'csoa-bal-none';
    $ballabel = get_string('csoa_notconfigured', 'local_rtocompliance');
}

// ── Filter options ────────────────────────────────────────────────────────────
$qualfilter = [];
foreach ($soaqualmeta as $code => $m) {
    $qualfilter[] = ['value' => $code, 'label' => $code . ' — ' . shorten_text($m['name'], 42)];
}
$parentfilter = [];
foreach ($soaparents as $pid => $pname) {
    // Version 6.2.84 AUTO-FILL STEP 3: parent categories are named after the qualification they
    // deliver (e.g. "Diploma of Customs Broking (TLI50822)"). Parse the national code out of
    // the name so choosing a parent category can pre-fill Step 3's Qualification Code + Name.
    // If no code is present we still pass the cleaned name so the field isn't left blank.
    $pqcode = '';
    $pqname = (string)$pname;
    if (preg_match('/\b([A-Z]{2,6}\d{3,6}[A-Z]?)\b/', (string)$pname, $mcode)) {
        $pqcode = $mcode[1];
        $pqname = trim(preg_replace('/[\-\(\s]*\b' . preg_quote($pqcode, '/') . '\b[\)\s]*/', ' ', (string)$pname));
        $pqname = trim($pqname, " \t-–—()");
    }
    $parentfilter[] = ['value' => (int)$pid, 'qualcode' => $pqcode, 'qualname' => $pqname,
        'label' => shorten_text($pname, 42)];
}
$subfilter = [];
foreach ($soasubs as $sid => $sm) {
    $subfilter[] = ['value' => (int)$sid, 'parent' => (int)$sm['parent'], 'label' => shorten_text($sm['name'], 42)];
}
$coursefilter = [];
foreach ($soacourses as $coid => $cm) {
    $coursefilter[] = ['value' => (int)$coid, 'catpath' => $cm['catpath'], 'label' => shorten_text($cm['name'], 46)];
}

$data = [
    'balclass' => $balclass,
    'ballabel' => $ballabel,
    'showbuy' => ($cfgd && !$unlim),
    'buyurl' => ($cfgd && !$unlim) ? local_rtocompliance_credits_info_url() : '',
    'qualfilter' => $qualfilter,
    'hasparents' => !empty($parentfilter),
    'parentfilter' => $parentfilter,
    'hassubs' => !empty($subfilter),
    'subfilter' => $subfilter,
    'hascourses' => !empty($coursefilter),
    'coursefilter' => $coursefilter,
    'students' => $soastudentoptions,
];
echo $OUTPUT->render_from_template('local_rtocompliance/soa_issue', $data);

// ═══════════════════════════════════════════════════════════════════════════════
// JavaScript
// ═══════════════════════════════════════════════════════════════════════════════
// The page script lives in amd/src/soa_issue.js and calls the local_rtocompliance_soa_action web service.
$PAGE->requires->js_call_amd('local_rtocompliance/soa_issue', 'init');

echo $OUTPUT->footer();
