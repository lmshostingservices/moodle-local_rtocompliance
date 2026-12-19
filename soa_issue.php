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
$PAGE->set_title('Issue Multi-Unit Statement of Attainment');
$PAGE->set_heading('Issue Multi-Unit SOA');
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

// Build the hidden <option> markup with data-quals / data-cats for JS filtering,
// and a richer label including USI + qualification codes.
$soaoptionshtml = '<option value=""></option>';
foreach ($soastudents as $st) {
    $uid   = (int)$st->userid;
    $quals = $soauserquals[$uid] ?? [];
    $cats  = [];
    foreach ($quals as $qc) {
        if (isset($soaqualmeta[$qc]['cat']) && $soaqualmeta[$qc]['cat'] > 0) {
            $cats[$soaqualmeta[$qc]['cat']] = true;
        }
    }
    $label = trim($st->lastname) . ', ' . trim($st->firstname)
        . ' (' . $st->username . ' · ' . $st->email . ')';
    $catpaths = $soausercatpaths[$uid] ?? [];
    $ucourses = $soausercourses[$uid] ?? [];
    $soaoptionshtml .= '<option value="' . $uid . '"'
        . ' data-quals="' . s(implode(' ', $quals)) . '"'
        . ' data-cats="' . s(implode(' ', array_keys($cats))) . '"'
        . ' data-catpath="' . s(implode(' ', $catpaths)) . '"'
        . ' data-courses="' . s(implode(' ', array_map('strval', $ucourses))) . '"'
        . ' data-username="' . s($st->username) . '"'
        . ' data-email="' . s($st->email) . '">'
        . s($label) . '</option>';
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
    'Issue Multi-Unit SOA',
    'Certificates',
    '/local/rtocompliance/certificates.php',
    'certificates'
);
echo local_rtocompliance_page_banner('Issue Multi-Unit SOA');

// ── RTO config warning ────────────────────────────────────────────────────────
if (empty($rtoname) || empty($rtocode)) {
    echo $OUTPUT->notification(
        'Please configure your RTO name and code before issuing certificates. ' .
        html_writer::link(
            new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_settings']),
            'Configure RTO Settings',
            ['class' => 'btn btn-sm btn-primary ml-2', 'title' => 'Open plugin settings to set the RTO name and code']
        ),
        'warning'
    );
}

// ── Credit balance panel ──────────────────────────────────────────────────────
$balval  = $credbalance['balance'] ?? 0;
$unlim   = $credbalance['unlimited'] ?? false;
$cfgd    = $credbalance['configured'] ?? false;
if ($unlim) {
    $balbadge = '<span style="background:#d1fae5;color:#065f46;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700;">UNLIMITED</span>';
} else if ($cfgd) {
    $ok = $balval >= 5;
    $bg = $ok ? '#d1fae5' : '#fee2e2';
    $fg = $ok ? '#065f46' : '#991b1b';
    $balbadge = '<span style="background:' . $bg . ';color:' . $fg . ';padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700;">' . number_format($balval) . ' credits</span>';
} else {
    $balbadge = '<span style="background:#f3f4f6;color:#6b7280;padding:2px 10px;border-radius:999px;font-size:12px;">Not configured</span>';
}
echo '<div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:12px 16px;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">';
echo '<div><strong style="color:#0369a1;">Credit Cost:</strong> <span style="color:#374151;">Each SOA costs <strong>5 credits</strong></span></div>';
echo '<div style="display:flex;align-items:center;gap:10px;">Current balance: ' . $balbadge;
if ($cfgd && !$unlim) {
    $buyurl = local_rtocompliance_credits_info_url();
    echo ' <a href="' . s($buyurl) . '" target="_blank" rel="noopener" style="font-size:13px;color:#0369a1;text-decoration:underline;">How credits work</a>';
}
echo '</div></div>';

// ── Main 2-column layout ──────────────────────────────────────────────────────
// v6.2.83: single full-width column, steps in order — Student (1) -> Units (2) -> Options (3).
echo '<div id="rtoc-soa-wrap" style="display:flex;flex-direction:column;gap:16px;max-width:1400px;">';

// Version 6.2.81 SELECT STUDENT ACROSS THE TOP: the picker card now spans the full grid width
// (grid-column:1/-1) with horizontal filters; Step 3 (options) + Step 2 (units) sit below.
echo '<div class="rtoc-soa-card" style="background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:18px;grid-column:1 / -1;">';
echo '<h3 style="margin:0 0 14px;font-size:1rem;color:#1e3a5f;display:flex;align-items:center;gap:8px;">';
echo '<span style="background:#1e3a5f;color:#fff;border-radius:50%;width:22px;height:22px;display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;flex-shrink:0;">1</span> Select Student</h3>';

echo '<label style="display:block;font-size:0.85rem;font-weight:600;color:#374151;margin-bottom:6px;">Find a student</label>';

// Version 5.9.382: qualification + category filters — narrow the student list by the
// qualification or category they belong to (via the course→qualification map).
// v6.2.81 CLEAN FILTER STACK: in the narrow picker panel, four dropdowns crammed 2-across
// truncated their labels. They are now a full-width labelled vertical stack.
// Cascade: Parent category -> Sub-category -> Course (parent/sub narrow by category path,
// course by the student's result courses); Qualification narrows by qual code.
$soagrp = 'display:flex;flex-direction:column;gap:3px;flex:1;min-width:190px;';
$soalbl = 'font-size:0.68rem;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:0.04em;';
$soasel = 'width:100%;box-sizing:border-box;padding:7px 9px;border:1px solid #d1d5db;border-radius:6px;font-size:0.82rem;background:#fff;color:#374151;';
echo '<div style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:12px;align-items:flex-end;">';

echo '<div style="' . $soagrp . '"><span style="' . $soalbl . '">Qualification</span>';
echo '<select id="rtoc-soa-filter-qual" title="Filter students by qualification" style="' . $soasel . '">';
echo '<option value="">All qualifications</option>';
foreach ($soaqualmeta as $code => $m) {
    echo '<option value="' . s($code) . '">' . s($code) . ' — ' . s(shorten_text($m['name'], 42)) . '</option>';
}
echo '</select></div>';

if (!empty($soaparents)) {
    echo '<div style="' . $soagrp . '"><span style="' . $soalbl . '">Parent category</span>';
    echo '<select id="rtoc-soa-filter-parent" title="Filter by parent category" style="' . $soasel . '">';
    echo '<option value="">All parent categories</option>';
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
        echo '<option value="' . (int)$pid . '"'
            . ' data-qualcode="' . s($pqcode) . '"'
            . ' data-qualname="' . s($pqname) . '">'
            . s(shorten_text($pname, 42)) . '</option>';
    }
    echo '</select></div>';
}
if (!empty($soasubs)) {
    echo '<div style="' . $soagrp . '"><span style="' . $soalbl . '">Sub-category</span>';
    echo '<select id="rtoc-soa-filter-sub" title="Filter by sub-category" style="' . $soasel . '">';
    echo '<option value="">All sub-categories</option>';
    foreach ($soasubs as $sid => $sm) {
        echo '<option value="' . (int)$sid . '" data-parent="' . (int)$sm['parent'] . '">' . s(shorten_text($sm['name'], 42)) . '</option>';
    }
    echo '</select></div>';
}
if (!empty($soacourses)) {
    echo '<div style="' . $soagrp . '"><span style="' . $soalbl . '">Course</span>';
    echo '<select id="rtoc-soa-filter-course" title="Filter by course" style="' . $soasel . '">';
    echo '<option value="">All courses</option>';
    foreach ($soacourses as $coid => $cm) {
        echo '<option value="' . (int)$coid . '" data-catpath="' . s($cm['catpath']) . '">' . s(shorten_text($cm['name'], 46)) . '</option>';
    }
    echo '</select></div>';
}
echo '</div>';

// Hidden native select — JS typeahead reads its options (incl. data-quals /
// data-cats) and writes the chosen value back.
echo '<select id="rtoc-soa-userid" name="userid" style="display:none;" aria-hidden="true">';
echo $soaoptionshtml;
echo '</select>';
// Typeahead container — populated by JS below.
echo '<div id="rtoc-picker-wrap" style="position:relative;"></div>';
echo '<div id="rtoc-soa-picker-hint" style="font-size:0.72rem;color:#9ca3af;margin-top:5px;">Only students with recorded results are listed. Use the filters above to narrow by qualification or category.</div>';

echo '<div id="rtoc-student-card" style="display:none;margin-top:14px;padding:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;font-size:0.85rem;"></div>';
echo '</div>'; // Step 1 card


// ═══════════════════════════════════════════════════════════════════════════════
// LEFT PANEL — Step 1: Student Picker + Step 3: SOA Options + Generate
// ═══════════════════════════════════════════════════════════════════════════════
echo '<div id="rtoc-soa-left" style="order:3;">';

// Step 1 card

// Step 3 card (SOA options — hidden until units loaded)
echo '<div id="rtoc-soa-options-card" style="display:none;background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:18px;margin-bottom:16px;max-width:620px;">';
echo '<h3 style="margin:0 0 14px;font-size:1rem;color:#1e3a5f;display:flex;align-items:center;gap:8px;">';
echo '<span style="background:#1e3a5f;color:#fff;border-radius:50%;width:22px;height:22px;display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;flex-shrink:0;">3</span> SOA Options</h3>';

echo '<label style="display:block;font-size:0.85rem;font-weight:600;color:#374151;margin-bottom:4px;">Document Type</label>';
echo '<select id="rtoc-soa-doctype" style="width:100%;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;margin-bottom:10px;box-sizing:border-box;">';
echo '<option value="qualification">Part of Qualification</option>';
echo '<option value="skillset">Part of Skill Set</option>';
echo '<option value="standalone">Standalone Units (no qual/skill set)</option>';
echo '</select>';
echo '<div id="rtoc-soa-ref-fields">';
echo '<label id="rtoc-soa-refcode-label" style="display:block;font-size:0.85rem;font-weight:600;color:#374151;margin-bottom:4px;">Qualification Code</label>';
echo '<input type="text" id="rtoc-soa-qualcode" placeholder="e.g. CHC33021" style="width:100%;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;margin-bottom:8px;box-sizing:border-box;">';
echo '<label id="rtoc-soa-refname-label" style="display:block;font-size:0.85rem;font-weight:600;color:#374151;margin-bottom:4px;">Qualification Name</label>';
echo '<input type="text" id="rtoc-soa-qualname" placeholder="e.g. Certificate III in Early Childhood Education" style="width:100%;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;margin-bottom:8px;box-sizing:border-box;">';
echo '</div>';

echo '<label style="display:block;font-size:0.85rem;font-weight:600;color:#374151;margin-bottom:4px;">Notes (internal)</label>';
echo '<textarea id="rtoc-soa-notes" rows="2" placeholder="Optional internal notes" style="width:100%;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;resize:vertical;box-sizing:border-box;"></textarea>';

echo '<div style="margin-top:10px;">';
echo '<label style="display:flex;align-items:center;gap:8px;font-size:0.8rem;color:#6b7280;cursor:pointer;">';
echo '<input type="checkbox" id="rtoc-soa-bypass"> Override compliance warnings (not recommended)';
echo '</label></div>';

echo '</div>'; // Options card

// Generate button card (hidden until units loaded)
echo '<div id="rtoc-soa-generate-card" style="display:none;background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:18px;">';
echo '<div id="rtoc-soa-selection-summary" style="font-size:0.85rem;color:#374151;margin-bottom:12px;padding:8px 10px;background:#f0f9ff;border-radius:5px;border:1px solid #bae6fd;">No units selected</div>';
echo '<div id="rtoc-soa-compliance-summary" style="margin-bottom:12px;"></div>';
echo '<button id="rtoc-soa-generate-btn" class="btn btn-primary" style="width:100%;" disabled title="Run compliance checks and generate the Statement of Attainment PDF for the selected units">';
echo 'Generate SOA';
echo '</button>';
echo '<div id="rtoc-soa-result" style="margin-top:12px;display:none;"></div>';
echo '</div>'; // Generate card

echo '</div>'; // Left panel

// ═══════════════════════════════════════════════════════════════════════════════
// RIGHT PANEL — Step 2: Eligible Units Table + Suggested Groups
// ═══════════════════════════════════════════════════════════════════════════════
echo '<div id="rtoc-soa-right" style="order:2;">';

// Step 2 placeholder
echo '<div id="rtoc-soa-units-placeholder" class="rtoc-soa-card" style="background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:40px;text-align:center;color:#9ca3af;">';
echo '<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="margin:0 auto 12px;display:block;opacity:0.3;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>';
echo '<div style="font-size:1rem;font-weight:600;margin-bottom:4px;">Select a student to load eligible units</div>';
echo '<div style="font-size:0.85rem;">Only competency-achieved units will be shown.</div>';
echo '</div>';

// Step 2 panel (hidden until loaded)
echo '<div id="rtoc-soa-units-panel" style="display:none;">';

// Version 5.9.369: auto-detection banner — filled by JS once units load. Tells the user which
// qualification(s) were recognised and, for the single-qual case, that Step 3 was pre-filled.
echo '<div id="rtoc-soa-autodetect" style="display:none;margin-bottom:14px;"></div>';

echo '<div class="rtoc-soa-card" style="background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:18px;margin-bottom:16px;">';
echo '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px;">';
echo '<h3 style="margin:0;font-size:1rem;color:#1e3a5f;display:flex;align-items:center;gap:8px;">';
echo '<span style="background:#1e3a5f;color:#fff;border-radius:50%;width:22px;height:22px;display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;flex-shrink:0;">2</span>';
echo '<span id="rtoc-unit-heading">Eligible Units</span></h3>';
echo '<div style="display:flex;flex-direction:column;gap:8px;width:100%;">';
echo '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">';
echo '<input type="text" id="rtoc-unit-search" placeholder="Search unit code, name or TP prefix&hellip;" style="padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;flex:1;min-width:180px;">';
echo '<select id="rtoc-unit-filter-group" style="padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;"><option value="">All qualifications</option></select>';
echo '<select id="rtoc-unit-filter-compliance" style="padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;">';
echo '<option value="">All compliance</option>';
echo '<option value="ok">Compliant only</option>';
echo '<option value="warn">Has warnings</option>';
echo '<option value="err">Has errors</option>';
echo '</select>';
echo '</div>';
echo '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">';
echo '<select id="rtoc-unit-filter-outcome" style="padding:5px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:0.82rem;">';
echo '<option value="">All outcomes</option>';
echo '<option value="20">Competency achieved (20)</option>';
echo '<option value="51">RPL — granted (51)</option>';
echo '<option value="60">Credit transfer (60)</option>';
echo '<option value="8x">Non-assessable enrolment (81/82)</option>';
echo '</select>';
echo '<label style="display:flex;align-items:center;gap:5px;font-size:0.82rem;color:#374151;cursor:pointer;white-space:nowrap;">';
echo '<input type="checkbox" id="rtoc-unit-hide-issued"> Hide already on SOA';
echo '</label>';
echo '<label style="font-size:0.82rem;color:#6b7280;white-space:nowrap;">Completed from:</label>';
echo '<input type="date" id="rtoc-unit-date-from" style="padding:4px 7px;border:1px solid #d1d5db;border-radius:6px;font-size:0.81rem;">';
echo '<label style="font-size:0.82rem;color:#6b7280;white-space:nowrap;">to:</label>';
echo '<input type="date" id="rtoc-unit-date-to" style="padding:4px 7px;border:1px solid #d1d5db;border-radius:6px;font-size:0.81rem;">';
echo '<button id="rtoc-unit-clear-filters" class="btn btn-sm btn-secondary" title="Clear all filters" style="white-space:nowrap;">&#10005; Clear filters</button>';
echo '</div>';
echo '</div></div>'; // Filter rows + header row

// Plain-English explainer card for the eligible units table.
echo '<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:14px 18px;margin-bottom:16px;">'
    . '<div style="font-weight:700;color:#1e3a8a;margin-bottom:6px;font-size:15px;">About this units table</div>'
    . '<div style="font-size:14.5px;color:#334155;line-height:1.55;margin-bottom:8px;">These are the completed units for the selected learner that can go on a Statement of Attainment. Tick the units to include, then generate the SOA. Here is what each column means:</div>'
    . '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px 22px;font-size:14.5px;color:#334155;line-height:1.5;">'
    . '<div><strong>Unit Code</strong> &mdash; the unit of competency code.</div>'
    . '<div><strong>Unit Title</strong> &mdash; the full name of the unit.</div>'
    . '<div><strong>Qualification</strong> &mdash; the qualification the unit belongs to.</div>'
    . '<div><strong>Completed</strong> &mdash; the date the unit result was recorded.</div>'
    . '<div><strong>Outcome</strong> &mdash; the AVETMISS outcome, such as competency achieved, RPL or credit transfer.</div>'
    . '<div><strong>Compliance</strong> &mdash; whether the unit passes the checks needed to appear on a Statement of Attainment.</div>'
    . '</div></div>';

// Unit table
echo '<div style="overflow-x:auto;">';
echo '<table id="rtoc-unit-table" style="width:100%;border-collapse:collapse;font-size:0.85rem;">';
echo '<thead>';
echo '<tr style="background:#f8fafc;border-bottom:2px solid #e5e7eb;">';
echo '<th style="padding:8px 10px;text-align:left;width:36px;" title="Tick the units to include on this Statement of Attainment"><input type="checkbox" id="rtoc-select-all" title="Select all visible units" style="cursor:pointer;"></th>';
echo '<th style="padding:8px 10px;text-align:left;cursor:pointer;white-space:nowrap;" data-sort="code" title="The unit of competency code; click to sort">Unit Code <span class="rtoc-sort-icon">↕</span></th>';
echo '<th style="padding:8px 10px;text-align:left;cursor:pointer;" data-sort="title" title="The unit name; click to sort">Unit Title <span class="rtoc-sort-icon">↕</span></th>';
echo '<th style="padding:8px 10px;text-align:left;cursor:pointer;" data-sort="group" title="The qualification the unit belongs to; click to sort">Qualification <span class="rtoc-sort-icon">↕</span></th>';
echo '<th style="padding:8px 10px;text-align:left;cursor:pointer;white-space:nowrap;" data-sort="date" title="The date the unit was completed; click to sort">Completed <span class="rtoc-sort-icon">↕</span></th>';
echo '<th style="padding:8px 10px;text-align:left;cursor:pointer;white-space:nowrap;" data-sort="outcome" title="The AVETMISS outcome for the unit; click to sort">Outcome <span class="rtoc-sort-icon">↕</span></th>';
echo '<th style="padding:8px 10px;text-align:left;white-space:nowrap;" title="Whether the unit passes the checks required to appear on a Statement of Attainment">Compliance</th>';
echo '</tr></thead>';
echo '<tbody id="rtoc-unit-tbody"></tbody>';
echo '</table>';
echo '</div>'; // overflow-x

// Table actions
echo '<div style="display:flex;align-items:center;justify-content:space-between;margin-top:10px;flex-wrap:wrap;gap:8px;">';
echo '<div id="rtoc-table-counter" style="font-size:0.82rem;color:#6b7280;"></div>';
echo '<div style="display:flex;gap:6px;">';
echo '<button id="rtoc-select-compliant" class="btn btn-sm btn-secondary" title="Tick every unit that passes the compliance checks">Select all compliant</button>';
echo '<button id="rtoc-deselect-all" class="btn btn-sm btn-secondary" title="Clear the selection of all units">Deselect all</button>';
echo '</div></div>';

echo '</div>'; // Card

// ── Suggested SOA Groups ────────────────────────────────────────────────────
echo '<div id="rtoc-soa-groups-panel" class="rtoc-soa-card" style="background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:18px;">';
echo '<h3 style="margin:0 0 4px;font-size:1rem;color:#1e3a5f;">Suggested SOA Groups</h3>';
echo '<p style="margin:0 0 12px;font-size:0.82rem;color:#6b7280;">Units are grouped by the qualification they belong to (resolved from your Course&nbsp;&rarr;&nbsp;Category&nbsp;&rarr;&nbsp;Qualification map). Picking a group selects its units and auto-fills the qualification code &amp; name in Step&nbsp;3.</p>';
echo '<div id="rtoc-groups-list"></div>';
echo '</div>';

echo '</div>'; // Units panel

echo '</div>'; // Right panel
echo '</div>'; // soa-wrap

// ── Loading spinner ───────────────────────────────────────────────────────────
echo '<div id="rtoc-soa-loading" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.3);z-index:9999;display:none;align-items:center;justify-content:center;">';
echo '<div style="background:#fff;border-radius:8px;padding:24px 32px;text-align:center;box-shadow:0 4px 24px rgba(0,0,0,0.18);">';
echo '<div style="font-size:1.1rem;font-weight:600;color:#1e3a5f;margin-bottom:8px;">Generating SOA...</div>';
echo '<div style="color:#6b7280;font-size:0.9rem;">Running compliance checks and building PDF.</div>';
echo '</div></div>';

// ═══════════════════════════════════════════════════════════════════════════════
// JavaScript
// ═══════════════════════════════════════════════════════════════════════════════
// The page script lives in amd/src/soa_issue.js and calls the local_rtocompliance_soa_action web service.
$PAGE->requires->js_call_amd('local_rtocompliance/soa_issue', 'init');

echo $OUTPUT->footer();
