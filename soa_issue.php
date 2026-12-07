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
//   - Searchable student picker with live student info card (USI status, completion count)
//   - Auto-detected eligible units from Moodle course completions (competency-achieved only)
//   - Searchable, sortable, filterable compliance-aware multi-select unit table
//   - Per-unit AQF/ASQA compliance indicators (green/amber/red)
//   - Suggested SOA Groups: one-click select all units from a qualification
//   - Blocking compliance validation before generation
//   - Single SOA PDF listing all selected units with immutable compliance snapshot
//
// Moodle mapping: Category = Qualification, Course = Unit, Completion = Outcome

// DIAG-v5.9.51: Step-by-step breadcrumb logging. Each marker writes to a file in
// /tmp AND to the PHP error log AND to Moodle DB config (fallback).
// Check /tmp/rtoc_soa_*.txt or PHP error log, or run in Moodle DB:
//   SELECT value FROM mdl_config WHERE plugin='local_rtocompliance' AND name='_soa_cp';
// Remove this block once the root cause of the HTTP 500 is identified.
// v5.9.368 DIAG-REMOVED: the HTTP-500 tracing instrumentation (per-request temp files,
// error_log spam, and a shutdown handler) has been removed. _soa_log() is kept as a
// no-op so the many call sites throughout this file stay valid without side effects.
if (!function_exists('local_rtocompliance_soa_log')) {
    function local_rtocompliance_soa_log(string $step): void { /* no-op */ }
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
$PAGE->requires->css('/local/rtocompliance/styles.css');

// SOA-SEARCH-OVERHAUL (v5.9.382): the picker now lists STUDENTS WHO HAVE RESULTS
// (the population that can actually receive an SoA), each tagged with the
// qualifications and categories they belong to — resolved through the
// course→qualification map — so an admin can find the right student by
// qualification or category, not only by name.
raise_memory_limit(MEMORY_HUGE);

// Qualification Builder metadata: code → [category id, name].
$soaQualMeta = [];
foreach ($DB->get_records(
    'local_rtocompliance_qualbuilder', null, '',
        'id, qualificationcode, qualificationname, categoryid') as $qb) {
    $code = strtoupper(trim((string)$qb->qualificationcode));
    if ($code !== '') {
        $soaQualMeta[$code] = ['cat' => (int)$qb->categoryid, 'name' => (string)$qb->qualificationname];
    }
}

// Students with at least one result row, surname-first.
$soaStudents = $DB->get_records_sql(
    "SELECT u.id AS userid, u.username, u.firstname, u.lastname, u.email
       FROM {local_rtocompliance_students} s
       JOIN {user} u ON u.id = s.userid AND u.deleted = 0
       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
   GROUP BY u.id, u.username, u.firstname, u.lastname, u.email
   ORDER BY u.lastname, u.firstname",
    [], 0, 10000
);

// Userid → distinct qualification codes they hold results in.
$soaUserQuals = [];
foreach ($DB->get_records_sql(
    "SELECT " . $DB->sql_concat('u.id', "'|'", 'UPPER(e.programcode)') . " AS k,
            u.id AS userid, UPPER(e.programcode) AS pc
       FROM {local_rtocompliance_students} s
       JOIN {user} u ON u.id = s.userid
       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
      WHERE e.programcode IS NOT NULL AND e.programcode <> ''
   GROUP BY u.id, UPPER(e.programcode)") as $r) {
    $soaUserQuals[(int)$r->userid][] = $r->pc;
}

// Category names for the filter dropdown (only categories used by a built qual).
$soaCatNames = [];
$soaCatPaths = [];   // v6.3.30: categoryid => category path, for register-only students below.
$soaUsedCats = array_values(
    array_unique(
    array_filter(
    array_map(
    function ($m) {
                    return $m['cat'];
                }, $soaQualMeta))));
if (!empty($soaUsedCats) && $DB->get_manager()->table_exists('course_categories')) {
    list($cin, $cinp) = $DB->get_in_or_equal($soaUsedCats, SQL_PARAMS_NAMED, 'sc');
    // v6.3.30: keep the category PATH too — used below to place register-only (RPL/credit
    // transfer) students, who have no course to derive a path from.
    foreach ($DB->get_records_select('course_categories', "id $cin", $cinp, '', 'id, name, path') as $cc) {
        $soaCatNames[(int)$cc->id] = $cc->name;
        $soaCatPaths[(int)$cc->id] = (string)$cc->path;
    }
}

// Version 6.2.80 CASCADE FILTER DATA — sourced from the students' ACTUAL result courses
// (enrolments.courseid), because most qualbuilder products have no Moodle categoryid.
$soaParents  = [];   // parentid => name
$soaSubs     = [];   // subid => ['name'=>.., 'parent'=>..]
$soaCourses  = [];   // courseid => ['name'=>.., 'catpath'=>..]
if ($DB->get_manager()->table_exists('course_categories')) {
    foreach ($DB->get_records_sql(
        "SELECT c.id, c.fullname, cc.id AS catid, cc.name AS catname, cc.parent AS catparent, cc.path AS catpath
           FROM {course} c
           JOIN {course_categories} cc ON cc.id = c.category
          WHERE c.id IN (SELECT DISTINCT e.courseid FROM {local_rtocompliance_enrolments} e
                          WHERE e.courseid IS NOT NULL AND e.courseid > 0)
          ORDER BY cc.path, c.fullname") as $co) {
        $catid = (int)$co->catid;
        $soaCourses[(int)$co->id] = ['name' => (string)$co->fullname, 'catpath' => (string)$co->catpath];
        $soaSubs[$catid] = ['name' => (string)$co->catname, 'parent' => (int)$co->catparent];
    }
    $soaParentIds = [];
    foreach ($soaSubs as $sm) { if ((int)$sm['parent'] > 0) { $soaParentIds[(int)$sm['parent']] = true; } }
    if (!empty($soaParentIds)) {
        list($pin_a, $pin_p) = $DB->get_in_or_equal(array_keys($soaParentIds), SQL_PARAMS_NAMED, 'pp');
        foreach ($DB->get_records_select('course_categories', "id $pin_a", $pin_p, '', 'id, name') as $pc) {
            $soaParents[(int)$pc->id] = (string)$pc->name;
        }
    }
}
// Maps userid => distinct course ids they hold results in (Course-level filter + catpaths).
$soaUserCourses = [];
foreach ($DB->get_records_sql(
    "SELECT " . $DB->sql_concat('u.id', "'|'", 'e.courseid') . " AS k, u.id AS userid, e.courseid
       FROM {local_rtocompliance_students} s
       JOIN {user} u ON u.id = s.userid
       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
      WHERE e.courseid IS NOT NULL AND e.courseid > 0
   GROUP BY u.id, e.courseid") as $r) {
    $soaUserCourses[(int)$r->userid][] = (int)$r->courseid;
}
// Maps userid => distinct category paths of their result courses (for parent/sub matching).
$soaUserCatpaths = [];
foreach ($soaUserCourses as $uid => $cids) {
    $paths = [];
    foreach ($cids as $cid) { if (isset($soaCourses[$cid])) { $paths[$soaCourses[$cid]['catpath']] = true; } }
    $soaUserCatpaths[$uid] = array_keys($paths);
}
// REGISTER-ONLY STUDENTS (v6.3.30): a result granted by RPL or credit transfer carries no Moodle
// course (courseid is 0 by design), so it contributes no category path above — and selecting ANY
// parent or sub-category made a student whose credit sits in that qualification disappear from
// the picker. Add the qualification's own category path, but ONLY for the qualifications the
// student actually holds a register-only result in, so this does not widen the filter for
// ordinary delivered results. The Course filter still cannot match a credited unit, which is
// correct: there is no delivery course to match.
if (!empty($soaCatPaths) && $DB->get_manager()->table_exists('local_rtocompliance_enrolments')) {
    // Scoped to GRANTED results — manualoutcome = 1 with outcome 51 or 60 — the same predicate
    // the eligible-unit sweep uses. courseid = 0 alone would also catch a NAT-imported historical
    // result, which is not what this is for.
    $regQuals = [];   // userid => [PROGRAMCODE, ...] held on a granted (RPL/CT) row.
    foreach ($DB->get_records_sql(
        "SELECT " . $DB->sql_concat('u.id', "'|'", 'UPPER(e.programcode)') . " AS k,
                u.id AS userid, UPPER(e.programcode) AS pc
           FROM {local_rtocompliance_students} s
           JOIN {user} u ON u.id = s.userid
           JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
          WHERE e.courseid = 0
            AND e.manualoutcome = 1
            AND e.outcomeidentifier IN ('51', '60')
            AND e.programcode IS NOT NULL AND e.programcode <> ''
       GROUP BY u.id, UPPER(e.programcode)") as $r) {
        $regQuals[(int)$r->userid][] = $r->pc;
    }
    foreach ($regQuals as $uid => $qcodes) {
        $paths = $soaUserCatpaths[$uid] ?? [];
        foreach ($qcodes as $qc) {
            $qcat = (int)($soaQualMeta[$qc]['cat'] ?? 0);
            if ($qcat > 0 && !empty($soaCatPaths[$qcat]) && !in_array($soaCatPaths[$qcat], $paths, true)) {
                $paths[] = $soaCatPaths[$qcat];
            }
        }
        $soaUserCatpaths[$uid] = $paths;
    }
}

// Build the hidden <option> markup with data-quals / data-cats for JS filtering,
// and a richer label including USI + qualification codes.
$soaOptionsHtml = '<option value=""></option>';
foreach ($soaStudents as $st) {
    $uid   = (int)$st->userid;
    $quals = $soaUserQuals[$uid] ?? [];
    $cats  = [];
    foreach ($quals as $qc) {
        if (isset($soaQualMeta[$qc]['cat']) && $soaQualMeta[$qc]['cat'] > 0) {
            $cats[$soaQualMeta[$qc]['cat']] = true;
        }
    }
    $label = trim($st->lastname) . ', ' . trim($st->firstname)
        . ' (' . $st->username . ' · ' . $st->email . ')';
    $catpaths = $soaUserCatpaths[$uid] ?? [];
    $ucourses = $soaUserCourses[$uid] ?? [];
    $soaOptionsHtml .= '<option value="' . $uid . '"'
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
$balval  = $credbalance['balance']   ?? 0;
$unlim   = $credbalance['unlimited'] ?? false;
$cfgd    = $credbalance['configured'] ?? false;
if ($unlim) {
    $balBadge = '<span style="background:#d1fae5;color:#065f46;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700;">UNLIMITED</span>';
} elseif ($cfgd) {
    $ok = $balval >= 5;
    $bg = $ok ? '#d1fae5' : '#fee2e2';
    $fg = $ok ? '#065f46' : '#991b1b';
    $balBadge = '<span style="background:' . $bg . ';color:' . $fg . ';padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700;">' . number_format($balval) . ' credits</span>';
} else {
    $balBadge = '<span style="background:#f3f4f6;color:#6b7280;padding:2px 10px;border-radius:999px;font-size:12px;">Not configured</span>';
}
echo '<div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:12px 16px;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">';
echo '<div><strong style="color:#0369a1;">Credit Cost:</strong> <span style="color:#374151;">Each SOA costs <strong>5 credits</strong></span></div>';
echo '<div style="display:flex;align-items:center;gap:10px;">Current balance: ' . $balBadge;
if ($cfgd && !$unlim) {
    $buyurl = 'https://lms-labs.com/pricing';
    echo ' <a href="' . s($buyurl) . '" target="_blank" style="font-size:13px;color:#0369a1;text-decoration:underline;">+ Purchase credits</a>';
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
$soa_grp = 'display:flex;flex-direction:column;gap:3px;flex:1;min-width:190px;';
$soa_lbl = 'font-size:0.68rem;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:0.04em;';
$soa_sel = 'width:100%;box-sizing:border-box;padding:7px 9px;border:1px solid #d1d5db;border-radius:6px;font-size:0.82rem;background:#fff;color:#374151;';
echo '<div style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:12px;align-items:flex-end;">';

echo '<div style="' . $soa_grp . '"><span style="' . $soa_lbl . '">Qualification</span>';
echo '<select id="rtoc-soa-filter-qual" title="Filter students by qualification" style="' . $soa_sel . '">';
echo '<option value="">All qualifications</option>';
foreach ($soaQualMeta as $code => $m) {
    echo '<option value="' . s($code) . '">' . s($code) . ' — ' . s(shorten_text($m['name'], 42)) . '</option>';
}
echo '</select></div>';

if (!empty($soaParents)) {
    echo '<div style="' . $soa_grp . '"><span style="' . $soa_lbl . '">Parent category</span>';
    echo '<select id="rtoc-soa-filter-parent" title="Filter by parent category" style="' . $soa_sel . '">';
    echo '<option value="">All parent categories</option>';
    foreach ($soaParents as $pid => $pname) {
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
if (!empty($soaSubs)) {
    echo '<div style="' . $soa_grp . '"><span style="' . $soa_lbl . '">Sub-category</span>';
    echo '<select id="rtoc-soa-filter-sub" title="Filter by sub-category" style="' . $soa_sel . '">';
    echo '<option value="">All sub-categories</option>';
    foreach ($soaSubs as $sid => $sm) {
        echo '<option value="' . (int)$sid . '" data-parent="' . (int)$sm['parent'] . '">' . s(shorten_text($sm['name'], 42)) . '</option>';
    }
    echo '</select></div>';
}
if (!empty($soaCourses)) {
    echo '<div style="' . $soa_grp . '"><span style="' . $soa_lbl . '">Course</span>';
    echo '<select id="rtoc-soa-filter-course" title="Filter by course" style="' . $soa_sel . '">';
    echo '<option value="">All courses</option>';
    foreach ($soaCourses as $coid => $cm) {
        echo '<option value="' . (int)$coid . '" data-catpath="' . s($cm['catpath']) . '">' . s(shorten_text($cm['name'], 46)) . '</option>';
    }
    echo '</select></div>';
}
echo '</div>';

// Hidden native select — JS typeahead reads its options (incl. data-quals /
// data-cats) and writes the chosen value back.
echo '<select id="rtoc-soa-userid" name="userid" style="display:none;" aria-hidden="true">';
echo $soaOptionsHtml;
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
$ajaxUrlJs  = json_encode($ajaxurl);
$sesskeyJs  = json_encode($sesskey);

// SOA-NOWDOC-FIX (v5.9.246): The original <<<'HTML' was a PHP nowdoc (single-quoted
// delimiter = no variable interpolation), so {$ajaxUrlJs} and {$sesskeyJs} were
// emitted literally into the JS, making AJAX={} and SESSKEY={} — every fetch()
// failed and units never loaded.
//
// We CANNOT switch to a heredoc (<<<HTML) because the JS contains regex characters
// like ${}  and \\$& that PHP would try to interpolate inside a heredoc, causing a
// parse error. Instead: inject the two runtime values in a tiny separate echo before
// the nowdoc block and reference them from the outer scope, then keep the large JS
// block as a nowdoc so PHP never touches the regex dollar signs.
echo '<script>var _SOA_AJAX=' . $ajaxUrlJs . ';var _SOA_SESSKEY=' . $sesskeyJs . ';</script>' . "\n";

echo <<<'HTML'
<style>
#rtoc-unit-table thead th[data-sort]:hover { background:#eef2ff; }
#rtoc-unit-table tbody tr:hover { background:#f8fafc; }
#rtoc-unit-table tbody tr { border-bottom:1px solid #f3f4f6; }
#rtoc-unit-table tbody td { padding:7px 10px; vertical-align:top; }
.rtoc-comp-badge { display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600;white-space:nowrap; }
.rtoc-comp-ok   { background:#d1fae5;color:#065f46; }
.rtoc-comp-warn { background:#fef3c7;color:#92400e; }
.rtoc-comp-err  { background:#fee2e2;color:#991b1b; }
.rtoc-group-chip { display:inline-block;padding:4px 12px;border-radius:999px;font-size:0.8rem;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;cursor:pointer;transition:background .15s; }
.rtoc-group-chip:hover { background:#dbeafe; }
.rtoc-group-card { border:1px solid #e5e7eb;border-radius:6px;margin-bottom:8px;overflow:hidden; }
.rtoc-group-card-head { display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#f8fafc;cursor:pointer;user-select:none; }
.rtoc-group-card-head:hover { background:#eef2ff; }
.rtoc-group-card-body { padding:10px 14px;border-top:1px solid #e5e7eb;display:none; }
.rtoc-group-card-body.open { display:block; }
#rtoc-soa-loading { display:none!important; }
#rtoc-soa-loading.active { display:flex!important; }
</style>
<script>
(function (){
  var AJAX     = _SOA_AJAX;
  var SESSKEY  = _SOA_SESSKEY;
  var allUnits = [];
  var allGroups = [];
  var sortCol  = 'code';
  var sortDir  = 1; // 1=asc, -1=desc
  // v4.6.103 FIX-SOA-STUDENT-PICKER — track selected user ID at outer IIFE
  // scope so the generate button handler can reliably read it.  The previous
  // approach relied on reading userSel.value (the hidden native <select>)
  // which is not reliable after the inner IIFE hides the element.
  var selectedUserId = '';

  // ── Helpers ───────────────────────────────────────────────────────────────
  function qs(sel) { return document.querySelector(sel); }
  function qsa(sel) { return Array.from(document.querySelectorAll(sel)); }
  // UNITKEY-LOOKUP (v6.3.30): find a checkbox by its unitkey WITHOUT building a CSS selector
  // from it. unitkey is 'U:' + the national unit code, which is DB text (a Moodle course
  // shortname, or a unitcode typed into the results register) — not the integer courseid this
  // replaced in v6.3.29. A value containing a quote used to break out of the selector string,
  // and out of the inline event-handler attribute it was pasted into. Comparing dataset values
  // is both injection-proof and immune to CSS-escaping rules.
  function cbByKey(cls, key) {
    var found = null;
    qsa(cls).some(function (el){
      if (String(el.dataset.unitkey) === String(key)) { found = el; return true; }
      return false;
    });
    return found;
  }

  function fmtDate(ts) {
    if (!ts) return '';
    var d = new Date(ts * 1000);
    return ('0'+d.getDate()).slice(-2) + '/' + ('0'+(d.getMonth()+1)).slice(-2) + '/' + d.getFullYear();
  }

  // Training Package prefix from unit code (e.g. HLTAID011 → "HLT")
  function tpPrefix(unitcode) {
    if (!unitcode) return '';
    var m = unitcode.match(/^([A-Z]{2,5})(?=\d)/);
    return m ? m[1] : '';
  }

  // Short coloured chip showing AVETMISS outcome code + label
  var OUTCOME_SHORT = {
    '20': {label:'Competent', bg:'#d1fae5', fg:'#065f46'},
    '51': {label:'RPL', bg:'#dbeafe', fg:'#1e40af'},
    '52': {label:'Credit', bg:'#ede9fe', fg:'#5b21b6'},
    '81': {label:'Superseded', bg:'#f3f4f6', fg:'#374151'},
    '82': {label:'Superseded', bg:'#f3f4f6', fg:'#374151'},
    '53': {label:'RPL denied', bg:'#fee2e2', fg:'#991b1b'},
  };
  function outcomeChip(oc) {
    var info = OUTCOME_SHORT[String(oc)];
    if (!info) return '<span style="font-size:11px;color:#9ca3af;">' + escHtml(oc || '—') + '</span>';
    return '<span style="font-size:11px;font-weight:600;padding:2px 7px;border-radius:999px;background:'+info.bg+';color:'+info.fg+';" title="Outcome '+escHtml(oc)+'">'+escHtml(info.label)+'</span>';
  }

  // v5.9.369: Auto-populate Step 3 (doc type + qual code + qual name) from the resolved
  // qualification for a group. Only fills empty fields so a manual override is respected.
  function autoPopulateQualFromGroup(groupkey) {
    var grp = allGroups.find(function (g){ return String(g.groupkey) === String(groupkey); });
    if (!grp) return;
    var qcEl = qs('#rtoc-soa-qualcode');
    var qnEl = qs('#rtoc-soa-qualname');
    var dtEl = qs('#rtoc-soa-doctype');
    // Choose the document type from the resolved product type (skillset vs qualification).
    if (dtEl && grp.qualcode) {
      var want = (grp.qualtype === 'skillset') ? 'skillset' : 'qualification';
      if (dtEl.value !== want) { dtEl.value = want; dtEl.dispatchEvent(new Event('change')); }
    }
    if (qcEl && !qcEl.value && grp.qualcode) { qcEl.value = grp.qualcode; flashField(qcEl); }
    if (qnEl && !qnEl.value && grp.qualname) { qnEl.value = grp.qualname; flashField(qnEl); }
    var oc = qs('#rtoc-soa-options-card');
    if (oc) oc.style.display = 'block';
  }

  function flashField(el) {
    el.style.background = '#f0fdf4';
    setTimeout(function (){ el.style.background = ''; }, 1200);
  }

  function complianceBadge(unit) {
    var errs  = (unit.compliance && unit.compliance.errors  ) ? unit.compliance.errors   : [];
    var warns = (unit.compliance && unit.compliance.warnings) ? unit.compliance.warnings : [];
    if (errs.length > 0) {
      var tip = errs.concat(warns).join(' | ');
      return '<span class="rtoc-comp-badge rtoc-comp-err" title="'+escHtml(tip)+'">&#10007; Blocked (' + errs.length + ')</span>';
    }
    if (warns.length > 0) {
      var tip2 = warns.join(' | ');
      return '<span class="rtoc-comp-badge rtoc-comp-warn" title="'+escHtml(tip2)+'">&#9888; Warning (' + warns.length + ')</span>';
    }
    return '<span class="rtoc-comp-badge rtoc-comp-ok">&#10003; Compliant</span>';
  }

  function escHtml(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }

  function post(params, cb) {
    var args = {};
    for (var k in params) { if (k !== 'action') { args[k] = params[k]; } }
    require(['core/ajax'], function (Ajax) {
      Ajax.call([{methodname: 'local_rtocompliance_soa_action',
        args: {action: params.action || '', args: JSON.stringify(args)}}])[0]
        .then(function (res) { cb(JSON.parse(res.result)); })
        .catch(function (e) { cb({ok:false, error:String(e && e.message ? e.message : e)}); });
    });
  }

  // ── Student picker ─────────────────────────────────────────────────────────
  // FIX-STUDENT-PICKER (v4.9.142): Rebuilt as a proper typeahead.
  //   • Surname first display ("Smith, John") — alphabetical by surname
  //   • Live search across surname, firstname, username and email
  //   • Two-line result rows — name bold/large, username/email muted below
  //   • Highlighted matching text in results
  //   • Keyboard navigation (↑ ↓ Enter Escape)
  //   • Result count shown at top of dropdown
  //   • × clear button to reset and pick a different student
  var userSel = qs('#rtoc-soa-userid');

  (function () {
    var wrap = qs('#rtoc-picker-wrap');

    // Search input
    var inputWrap = document.createElement('div');
    inputWrap.style.cssText = 'position:relative;';

    var searchInput = document.createElement('input');
    searchInput.type = 'text';
    searchInput.placeholder = 'Type surname, first name, username or email\u2026';
    searchInput.autocomplete = 'off';
    searchInput.style.cssText = 'width:100%;padding:7px 32px 7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.9rem;box-sizing:border-box;background:#fff;';
    inputWrap.appendChild(searchInput);

    // Clear (×) button — only visible once a student is selected
    var clearBtn = document.createElement('button');
    clearBtn.type = 'button';
    clearBtn.innerHTML = '&times;';
    clearBtn.title = 'Clear — pick a different student';
    clearBtn.style.cssText = 'position:absolute;right:8px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:#9ca3af;font-size:1.2rem;line-height:1;display:none;padding:2px 4px;';
    inputWrap.appendChild(clearBtn);
    wrap.appendChild(inputWrap);

    // Dropdown panel
    var dropdown = document.createElement('div');
    dropdown.style.cssText = 'position:absolute;z-index:9999;background:#fff;border:1px solid #d1d5db;border-radius:6px;box-shadow:0 6px 20px rgba(0,0,0,0.12);max-height:300px;overflow-y:auto;width:100%;display:none;left:0;top:calc(100% + 3px);';
    wrap.appendChild(dropdown);

    // Build option list from hidden native select. The data attributes keep
    // usernames/emails unambiguous even when a label contains punctuation.
    var opts = Array.from(userSel.options)
      .filter(function (o){ return o.value !== ''; })
      .map(function (o){
        var label = o.text;
        var email = o.getAttribute('data-email') || '';
        var username = o.getAttribute('data-username') || '';
        var emailMatch = label.match(/\(([^)]+)\)$/);
        var namePart = emailMatch ? label.slice(0, label.lastIndexOf('(')).trim() : label;
        var commaIdx = namePart.indexOf(',');
        var surname   = commaIdx > -1 ? namePart.slice(0, commaIdx).trim() : namePart;
        var firstname = commaIdx > -1 ? namePart.slice(commaIdx + 1).trim() : '';
        return {val: o.value, label: label, surname: surname, firstname: firstname,
                username: username, email: email,
                quals:   (o.getAttribute('data-quals')   || '').toUpperCase(),
                cats:    (o.getAttribute('data-cats')    || ''),
                catpath: (o.getAttribute('data-catpath') || ''),
                courses: (o.getAttribute('data-courses') || '')};
      });

    var activeIdx = -1;
    var visible   = [];

    // v5.9.382: qualification + category filters wired into the typeahead.
    var qualFilter   = qs('#rtoc-soa-filter-qual');
    var parentFilter = qs('#rtoc-soa-filter-parent');
    var subFilter    = qs('#rtoc-soa-filter-sub');
    var courseFilter = qs('#rtoc-soa-filter-course');
    // Cascade: parent -> sub (by data-parent) -> course (by data-catpath contains /sub/).
    function cascadeApply(resetChildren) {
      if (subFilter) {
        var pv = parentFilter ? String(parentFilter.value || '') : '';
        Array.prototype.forEach.call(subFilter.options, function (o) {
          if (!o.value) { o.hidden = false; return; }
          o.hidden = pv !== '' && String(o.getAttribute('data-parent') || '') !== pv;
        });
        if (resetChildren && subFilter.options[subFilter.selectedIndex] && subFilter.options[subFilter.selectedIndex].hidden) { subFilter.value = ''; }
      }
      if (courseFilter) {
        var sv = subFilter ? String(subFilter.value || '') : '';
        Array.prototype.forEach.call(courseFilter.options, function (o) {
          if (!o.value) { o.hidden = false; return; }
          var path = (o.getAttribute('data-catpath') || '') + '/';
          o.hidden = sv !== '' && path.indexOf('/' + sv + '/') === -1;
        });
        if (resetChildren && courseFilter.options[courseFilter.selectedIndex] && courseFilter.options[courseFilter.selectedIndex].hidden) { courseFilter.value = ''; }
      }
    }
    function matchesFilters(o) {
      if (qualFilter && qualFilter.value) {
        var want = qualFilter.value.toUpperCase();
        var have = (' ' + o.quals + ' ').indexOf(' ' + want + ' ') > -1;
        if (!have) return false;
      }
      // Category path match: use the deepest chosen level (sub if set, else parent).
      var wantCat = (subFilter && subFilter.value) ? String(subFilter.value)
                  : (parentFilter && parentFilter.value) ? String(parentFilter.value) : '';
      if (wantCat) {
        var paths = ' ' + (o.catpath || '').replace(/\//g, ' / ') + ' ';
        if (paths.indexOf(' ' + wantCat + ' ') === -1) return false;
      }
      if (courseFilter && courseFilter.value) {
        var wc = String(courseFilter.value);
        if ((' ' + (o.courses || '') + ' ').indexOf(' ' + wc + ' ') === -1) return false;
      }
      return true;
    }

    function esc(s) {
      return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    function hi(s, q) {
      if (!q) return esc(s);
      return esc(s).replace(new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g,'\\$&') + ')', 'gi'),
        '<mark style="background:#fef9c3;padding:0;border-radius:2px;font-style:normal;">$1</mark>');
    }

    function showDropdown(q) {
      var q2 = q.toLowerCase().trim();
      visible = opts.filter(function (o){
        if (!matchesFilters(o)) return false;
        return !q2 || o.label.toLowerCase().indexOf(q2) > -1;
      }).slice(0, 80);
      activeIdx = -1;
      render(q2);
      dropdown.style.display = 'block';
    }

    // Re-open the dropdown with the current filters when a filter changes.
    function onFilterChange(){ if (!searchInput.readOnly) showDropdown(searchInput.value); }
    if (qualFilter)   { qualFilter.addEventListener('change', onFilterChange); }
    // v6.2.84 AUTO-FILL STEP 3 from the chosen parent category. The parent categories are named
    // after the qualification they deliver, so selecting one pre-fills the SOA Options doc type
    // (Part of Qualification) + Qualification Code + Name, saving the user re-typing them.
    function autofillStepThreeFromParent() {
      if (!parentFilter) return;
      var opt = parentFilter.options[parentFilter.selectedIndex];
      if (!opt || !opt.value) return;
      var code = opt.getAttribute('data-qualcode') || '';
      var name = opt.getAttribute('data-qualname') || '';
      var dtEl = qs('#rtoc-soa-doctype');
      var qcEl = qs('#rtoc-soa-qualcode');
      var qnEl = qs('#rtoc-soa-qualname');
      // Keep it as a "Part of Qualification" SOA and reveal the code/name fields.
      if (dtEl && dtEl.value !== 'qualification') {
        dtEl.value = 'qualification';
        dtEl.dispatchEvent(new Event('change'));
      }
      if (qcEl && code) { qcEl.value = code; if (typeof flashField === 'function') flashField(qcEl); }
      if (qnEl && name) { qnEl.value = name; if (typeof flashField === 'function') flashField(qnEl); }
    }
    if (parentFilter) { parentFilter.addEventListener('change', function (){ cascadeApply(true); autofillStepThreeFromParent(); onFilterChange(); }); }
    if (subFilter)    { subFilter.addEventListener('change',    function (){ cascadeApply(true); onFilterChange(); }); }
    if (courseFilter) { courseFilter.addEventListener('change', onFilterChange); }
    cascadeApply(false);

    function render(q2) {
      dropdown.innerHTML = '';

      // Result count header
      var hdr = document.createElement('div');
      var count = visible.length;
      hdr.style.cssText = 'padding:5px 12px;font-size:0.73rem;color:#6b7280;background:#f9fafb;border-bottom:1px solid #f0f0f0;border-radius:6px 6px 0 0;letter-spacing:0.02em;';
      hdr.textContent = count === 0 ? 'No students found'
        : count + (count === 80 ? '+' : '') + ' student' + (count !== 1 ? 's' : '') + (q2 ? ' matching \u201c' + q2 + '\u201d' : '');
      dropdown.appendChild(hdr);

      visible.forEach(function (o, idx) {
        var item = document.createElement('div');
        item.style.cssText = 'padding:9px 12px;cursor:pointer;border-bottom:1px solid #f3f4f6;';
        item.setAttribute('data-idx', String(idx));
        item.innerHTML =
          '<div style="font-size:0.88rem;line-height:1.3;">' +
            '<strong style="color:#111827;">' + hi(o.surname, q2) + '</strong>' +
            (o.firstname ? '<span style="color:#4b5563;">, ' + hi(o.firstname, q2) + '</span>' : '') +
          '</div>' +
          '<div style="font-size:0.76rem;color:#9ca3af;margin-top:2px;">' +
            (o.username ? hi(o.username, q2) : '') +
            (o.username && o.email ? ' · ' : '') +
            hi(o.email, q2) +
          '</div>' +
          (o.quals ? '<div style="margin-top:3px;">' + o.quals.split(' ').filter(Boolean).slice(0,4).map(function (c){
              return '<span style="display:inline-block;background:#eef2ff;color:#3730a3;border:1px solid #e0e7ff;border-radius:4px;padding:0px 5px;font-size:0.68rem;margin:1px 2px 1px 0;">' + esc(c) + '</span>';
            }).join('') + '</div>' : '');

        item.addEventListener('mouseenter', function (){ setActive(idx); });
        var _md = false;
        item.addEventListener('mousedown', function (e){ e.preventDefault(); _md = true; selectOpt(o); });
        item.addEventListener('click', function (){ if (_md){ _md=false; return; } selectOpt(o); });
        dropdown.appendChild(item);
      });
    }

    function setActive(idx) {
      activeIdx = idx;
      Array.from(dropdown.querySelectorAll('[data-idx]')).forEach(function (el, i){
        el.style.background = (i === idx) ? '#eff6ff' : '';
      });
    }

    function selectOpt(o) {
      searchInput.value    = o.surname + ', ' + o.firstname
        + (o.username ? '  \u2014  ' + o.username : '')
        + (o.email ? '  \u2014  ' + o.email : '');
      searchInput.readOnly = true;
      searchInput.style.background = '#f0f9ff';
      searchInput.style.borderColor = '#93c5fd';
      clearBtn.style.display = 'block';
      dropdown.style.display = 'none';
      selectedUserId = o.val;
      userSel.value  = o.val;
      onStudentChange(o.val);
    }

    function clearPicker() {
      searchInput.value    = '';
      searchInput.readOnly = false;
      searchInput.style.background  = '#fff';
      searchInput.style.borderColor = '#d1d5db';
      clearBtn.style.display = 'none';
      dropdown.style.display = 'none';
      selectedUserId = '';
      userSel.value  = '';
      // Reset downstream panels
      var sc = qs('#rtoc-student-card');
      if (sc) { sc.style.display='none'; sc.innerHTML=''; }
      var up = qs('#rtoc-soa-units-placeholder');
      if (up) up.style.display = '';
      var upanel = qs('#rtoc-soa-units-panel');
      if (upanel) upanel.style.display = 'none';
      var oc = qs('#rtoc-soa-options-card');
      if (oc) oc.style.display = 'none';
      var gc = qs('#rtoc-soa-generate-card');
      if (gc) gc.style.display = 'none';
      searchInput.focus();
    }

    searchInput.addEventListener('focus', function (){
      if (!searchInput.readOnly) showDropdown(searchInput.value);
    });
    searchInput.addEventListener('input', function (){
      showDropdown(this.value);
    });
    searchInput.addEventListener('blur', function (){
      setTimeout(function (){ dropdown.style.display='none'; }, 200);
    });
    searchInput.addEventListener('keydown', function (e){
      if (dropdown.style.display === 'none' && !searchInput.readOnly) {
        showDropdown(searchInput.value); return;
      }
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        setActive(Math.min(activeIdx + 1, visible.length - 1));
        var el = dropdown.querySelector('[data-idx="' + activeIdx + '"]');
        if (el) el.scrollIntoView({block:'nearest'});
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        setActive(Math.max(activeIdx - 1, 0));
        var el2 = dropdown.querySelector('[data-idx="' + activeIdx + '"]');
        if (el2) el2.scrollIntoView({block:'nearest'});
      } else if (e.key === 'Enter') {
        e.preventDefault();
        if (activeIdx >= 0 && visible[activeIdx]) selectOpt(visible[activeIdx]);
      } else if (e.key === 'Escape') {
        dropdown.style.display = 'none';
      }
    });

    clearBtn.addEventListener('mousedown', function (e){ e.preventDefault(); clearPicker(); });
  })();

  function onStudentChange(userid) {
    if (!userid) return;
    loadStudentCard(userid);
    loadUnits(userid);
  }

  // ── Student card ──────────────────────────────────────────────────────────
  function loadStudentCard(userid) {
    var card = qs('#rtoc-student-card');
    card.style.display = 'block';
    card.innerHTML = '<div style="color:#6b7280;font-size:0.82rem;">Loading student info...</div>';
    post({action:'getstudent', userid:userid}, function (r){
      if (!r.ok || r.data.error) {
        card.innerHTML = '<div style="color:#dc2626;font-size:0.82rem;">Student not found</div>';
        return;
      }
      var d = r.data;
      var usiHtml;
      if (d.usiexempt && !d.usiverified) {
        usiHtml = '<span style="color:#1d4ed8;font-weight:600;">&#10003; USI exempt</span>';
      } else if (!d.usi) {
        usiHtml = '<span style="color:#dc2626;font-weight:600;">&#10007; USI not recorded</span>';
      } else if (!d.usiverified) {
        usiHtml = '<span style="color:#d97706;font-weight:600;">&#9888; USI not verified</span>';
      } else {
        usiHtml = '<span style="color:#059669;font-weight:600;">&#10003; USI verified</span>';
      }
      var activeHtml = d.active
        ? '<span style="color:#059669;">&#10003; Active</span>'
        : '<span style="color:#dc2626;">&#10007; Suspended/deleted</span>';
      card.innerHTML =
        '<div style="font-weight:700;font-size:0.95rem;color:#1e3a5f;margin-bottom:6px;">'+escHtml(d.fullname)+'</div>'+
        '<div style="color:#6b7280;font-size:0.8rem;margin-bottom:2px;">'+escHtml(d.email)+'</div>'+
        '<div style="display:grid;grid-template-columns:1fr 1fr;gap:4px 12px;margin-top:8px;font-size:0.82rem;">'+
          '<div>Status: '+activeHtml+'</div>'+
          '<div>USI: '+usiHtml+'</div>'+
          '<div style="color:#374151;">Completed units: <strong>'+d.completedunits+'</strong></div>'+
          '<div style="color:#374151;">Existing SOAs: <strong>'+d.existingsoas+'</strong></div>'+
        '</div>';
    });
  }

  // ── Load eligible units ───────────────────────────────────────────────────
  function loadUnits(userid) {
    qs('#rtoc-soa-units-placeholder').style.display = 'none';
    qs('#rtoc-soa-units-panel').style.display = 'none';
    qs('#rtoc-unit-heading').textContent = 'Loading eligible units...';
    qs('#rtoc-soa-units-panel').style.display = 'block';
    qs('#rtoc-unit-tbody').innerHTML = '<tr><td colspan="7" style="padding:20px;text-align:center;color:#9ca3af;">Loading...</td></tr>';

    post({action:'getunits', userid:userid}, function (r){
      if (!r.ok) {
        qs('#rtoc-unit-tbody').innerHTML = '<tr><td colspan="7" style="padding:20px;text-align:center;color:#dc2626;">'+escHtml(r.error)+'</td></tr>';
        return;
      }
      allUnits  = r.units  || [];
      allGroups = r.groups || [];

      qs('#rtoc-soa-options-card').style.display  = 'block';
      qs('#rtoc-soa-generate-card').style.display = 'block';

      populateGroupFilter();
      renderTable();
      renderGroups();
      updateSelectionSummary();
      autoDetectQualification();
    });
  }

  // v5.9.369: after units load, recognise the qualification automatically.
  // Single qualification  → auto-fill Step 3 + pre-select its compliant, not-yet-issued
  //                          units so the user can review and Generate in one glance.
  // Several qualifications → prompt the user to pick a group.
  // None mapped           → explain the SoA can still be issued manually.
  function autoDetectQualification() {
    var banner = qs('#rtoc-soa-autodetect');
    if (!banner) { return; }
    var resolved = allGroups.filter(function (g){ return g.source && g.source !== 'none'; });
    var unmapped = allUnits.filter(function (u){ return !u.qualcode; }).length;
    var unmappedNote = unmapped
      ? ' <span style="color:#b45309;">'+unmapped+' unit'+(unmapped!==1?'s are':' is')+' not mapped to a qualification.</span>'
      : '';

    if (!allUnits.length) { banner.style.display = 'none'; return; }

    if (resolved.length === 1) {
      var g = resolved[0];
      autoPopulateQualFromGroup(g.groupkey);
      var picked = 0;
      g.units.forEach(function (u){
        if (!u.compliant || u.already_on_soa) { return; }
        var cb  = cbByKey('.rtoc-unit-cb', u.unitkey);      if (cb)  cb.checked  = true;
        var cbg = cbByKey('.rtoc-unit-cb-grp', u.unitkey);  if (cbg) cbg.checked = true;
        picked++;
      });
      updateSelectionSummary();
      banner.style.display = 'block';
      banner.innerHTML =
        '<div style="background:#ecfdf5;border:1px solid #6ee7b7;border-radius:8px;padding:12px 14px;">'+
          '<div style="font-weight:700;color:#065f46;font-size:0.92rem;">&#10003; Qualification detected: '+
            '<span style="font-family:monospace;">'+escHtml(g.qualcode)+'</span> '+escHtml(g.qualname||'')+'</div>'+
          '<div style="color:#047857;font-size:0.83rem;margin-top:3px;">Step&nbsp;3 auto-filled and <strong>'+picked+'</strong> compliant unit'+(picked!==1?'s':'')+' pre-selected. Review below, then Generate.'+unmappedNote+'</div>'+
        '</div>';
    } else if (resolved.length > 1) {
      banner.style.display = 'block';
      banner.innerHTML =
        '<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px 14px;">'+
          '<div style="font-weight:700;color:#1d4ed8;font-size:0.92rem;">'+resolved.length+' qualifications detected</div>'+
          '<div style="color:#1e40af;font-size:0.83rem;margin-top:3px;">A Statement of Attainment covers one qualification &mdash; pick a group below to select its units and auto-fill Step&nbsp;3.'+unmappedNote+'</div>'+
        '</div>';
    } else {
      banner.style.display = 'block';
      banner.innerHTML =
        '<div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:12px 14px;">'+
          '<div style="font-weight:700;color:#92400e;font-size:0.92rem;">No qualification mapping found for these units</div>'+
          '<div style="color:#92400e;font-size:0.83rem;margin-top:3px;">You can still issue the SoA &mdash; select units and enter the qualification code &amp; name in Step&nbsp;3, or choose &ldquo;Standalone Units&rdquo;. To auto-recognise qualifications next time, map these courses in the Course Map / Qualification Builder.</div>'+
        '</div>';
    }
  }

  // ── Group filter dropdown ─────────────────────────────────────────────────
  function populateGroupFilter() {
    var sel = qs('#rtoc-unit-filter-group');
    sel.innerHTML = '<option value="">All qualifications</option>';
    var seen = {};
    allUnits.forEach(function (u){
      var key = u.qualgroupkey || ('cat:' + u.categoryid);
      if (!seen[key]) {
        seen[key] = true;
        var o = document.createElement('option');
        o.value = key;
        o.textContent = u.qualgrouplabel || u.categoryname;
        sel.appendChild(o);
      }
    });
  }

  // ── Render table ──────────────────────────────────────────────────────────
  function getFilteredUnits() {
    var q        = (qs('#rtoc-unit-search').value || '').toLowerCase().trim();
    var grp      = qs('#rtoc-unit-filter-group').value;
    var comp     = qs('#rtoc-unit-filter-compliance').value;
    var outcomeF = qs('#rtoc-unit-filter-outcome').value;
    var hideIssued = qs('#rtoc-unit-hide-issued').checked;
    var dateFrom = qs('#rtoc-unit-date-from').value; // 'YYYY-MM-DD' or ''
    var dateTo   = qs('#rtoc-unit-date-to').value;

    var tsFrom = dateFrom ? (new Date(dateFrom).getTime() / 1000) : 0;
    var tsTo   = dateTo   ? (new Date(dateTo + 'T23:59:59').getTime() / 1000) : 0;

    return allUnits.filter(function (u){
      // Text search — unit code, title, and TP prefix
      if (q) {
        var tp = tpPrefix(u.unitcode).toLowerCase();
        if (u.unitcode.toLowerCase().indexOf(q) === -1 &&
            u.unittitle.toLowerCase().indexOf(q) === -1 &&
            tp.indexOf(q) === -1) return false;
      }
      // Qualification group filter (by resolved qualification group key)
      if (grp && String(u.qualgroupkey || ('cat:' + u.categoryid)) !== String(grp)) return false;
      // Compliance filter
      if (comp === 'ok'   && (!u.compliant || (u.compliance.warnings && u.compliance.warnings.length))) return false;
      if (comp === 'warn' && (!u.compliance.warnings || !u.compliance.warnings.length)) return false;
      if (comp === 'err'  && (!u.compliance.errors   || !u.compliance.errors.length))   return false;
      // Outcome type filter
      if (outcomeF) {
        var oc = String(u.outcomeidentifier || '');
        if (outcomeF === '8x') { if (oc !== '81' && oc !== '82') return false; }
        else { if (oc !== outcomeF) return false; }
      }
      // Hide already-issued
      if (hideIssued && u.already_on_soa) return false;
      // Date range
      if (tsFrom && u.completiondate && u.completiondate < tsFrom) return false;
      if (tsTo   && u.completiondate && u.completiondate > tsTo)   return false;
      return true;
    });
  }

  function renderTable() {
    var filtered = getFilteredUnits();

    // Sort
    filtered.sort(function (a, b){
      var av, bv;
      if (sortCol === 'code')    { av = a.unitcode;          bv = b.unitcode; }
      else if (sortCol === 'title')   { av = a.unittitle;    bv = b.unittitle; }
      else if (sortCol === 'group')   { av = a.qualgrouplabel || a.categoryname; bv = b.qualgrouplabel || b.categoryname; }
      else if (sortCol === 'date')    { av = a.completiondate || 0; bv = b.completiondate || 0; }
      else if (sortCol === 'outcome') { av = String(a.outcomeidentifier || ''); bv = String(b.outcomeidentifier || ''); }
      else { av = a.unitcode; bv = b.unitcode; }
      if (av < bv) return -1 * sortDir;
      if (av > bv) return  1 * sortDir;
      return 0;
    });

    // Heading counter shows active filter count as a hint
    var activeFilters = 0;
    if ((qs('#rtoc-unit-search').value || '').trim()) activeFilters++;
    if (qs('#rtoc-unit-filter-group').value)     activeFilters++;
    if (qs('#rtoc-unit-filter-compliance').value) activeFilters++;
    if (qs('#rtoc-unit-filter-outcome').value)   activeFilters++;
    if (qs('#rtoc-unit-hide-issued').checked)    activeFilters++;
    if (qs('#rtoc-unit-date-from').value)        activeFilters++;
    if (qs('#rtoc-unit-date-to').value)          activeFilters++;

    qs('#rtoc-unit-heading').textContent = 'Eligible Units (' + allUnits.length + ')';
    qs('#rtoc-table-counter').textContent =
      'Showing ' + filtered.length + ' of ' + allUnits.length + ' units' +
      (activeFilters ? '  (' + activeFilters + ' filter' + (activeFilters > 1 ? 's' : '') + ' active)' : '');

    var tbody = qs('#rtoc-unit-tbody');
    if (!filtered.length) {
      tbody.innerHTML = '<tr><td colspan="7" style="padding:20px;text-align:center;color:#9ca3af;">No units match the current filters</td></tr>';
      return;
    }

    // Preserve checked state by unitkey (v6.3.29: was courseid, which is 0 for every RPL/CT unit)
    var checked = getCheckedCourseIds();

    tbody.innerHTML = filtered.map(function (u){
      var isChecked = checked[u.unitkey] ? 'checked' : '';
      var tp = tpPrefix(u.unitcode);
      var tpBadge = tp
        ? '<span style="font-size:10px;font-family:monospace;background:#f1f5f9;color:#475569;padding:1px 5px;border-radius:3px;margin-right:4px;vertical-align:middle;" title="Training Package: '+escHtml(tp)+'">'+escHtml(tp)+'</span>'
        : '';
      var alreadyHtml = u.already_on_soa
        ? ' <span style="font-size:10px;background:#e0e7ff;color:#4338ca;padding:1px 6px;border-radius:999px;">On existing SOA</span>'
        : '';
      // v5.9.369: Qualification column shows the resolved qual (code + name) with the
      // semester/category as a small sub-line; unmapped units are clearly flagged.
      var qualCell;
      if (u.qualcode) {
        qualCell = '<div style="color:#1e3a5f;font-size:0.82rem;"><span style="font-family:monospace;font-weight:700;">'+escHtml(u.qualcode)+'</span> '+escHtml(u.qualname||'')+'</div>'+
                   '<div style="color:#9ca3af;font-size:0.72rem;margin-top:1px;">'+escHtml(u.semesterlabel||'')+'</div>';
      } else {
        qualCell = '<div style="color:#b45309;font-size:0.8rem;">Unmapped</div>'+
                   '<div style="color:#9ca3af;font-size:0.72rem;margin-top:1px;">'+escHtml(u.semesterlabel||u.categoryname||'')+'</div>';
      }
      return '<tr data-unitkey="'+escHtml(u.unitkey)+'" data-courseid="'+u.courseid+'" data-compliant="'+(u.compliant?'1':'0')+'" data-haswarn="'+((u.compliance.warnings&&u.compliance.warnings.length)?'1':'0')+'" data-haserr="'+((u.compliance.errors&&u.compliance.errors.length)?'1':'0')+'" data-groupkey="'+escHtml(u.qualgroupkey||'')+'">' +
        '<td><input type="checkbox" class="rtoc-unit-cb" data-unitkey="'+escHtml(u.unitkey)+'" '+isChecked+'></td>'+
        '<td>'+tpBadge+'<strong style="color:#1e3a5f;font-family:monospace;font-size:0.83rem;">'+escHtml(u.unitcode)+'</strong>'+alreadyHtml+'</td>'+
        '<td>'+escHtml(u.unittitle)+'</td>'+
        '<td>'+qualCell+'</td>'+
        '<td style="white-space:nowrap;color:#6b7280;font-size:0.82rem;">'+fmtDate(u.completiondate)+'</td>'+
        '<td>'+outcomeChip(u.outcomeidentifier)+'</td>'+
        '<td>'+complianceBadge(u)+'</td>'+
        '</tr>';
    }).join('');

    // Bind row checkboxes
    qsa('.rtoc-unit-cb').forEach(function (cb){
      cb.addEventListener('change', updateSelectionSummary);
    });
  }

  function getCheckedCourseIds() {
    var map = {};
    qsa('.rtoc-unit-cb:checked').forEach(function (cb){ map[cb.dataset.unitkey] = true; });
    return map;
  }

  // ── Suggested groups ──────────────────────────────────────────────────────
  function renderGroups() {
    var container = qs('#rtoc-groups-list');
    if (!allGroups.length) {
      container.innerHTML = '<div style="color:#9ca3af;font-size:0.85rem;">No qualification groups detected. Ensure courses are placed inside category folders in Moodle.</div>';
      return;
    }
    container.innerHTML = allGroups.map(function (g){
      var compliantCount = g.units.filter(function (u){ return u.compliant; }).length;
      var totalCount = g.units.length;
      // Progress fraction for the group
      var progressPct = totalCount ? Math.round((compliantCount / totalCount) * 100) : 0;
      var progressColor = progressPct === 100 ? '#059669' : progressPct >= 60 ? '#d97706' : '#dc2626';
      // v5.9.369: header shows the resolved qualification (code + name). The semester /
      // archive folders the units actually live in are shown as a small "from:" sub-line.
      var qcode = g.qualcode || '';
      var qcodeBadge = qcode
        ? '<span style="font-size:11px;font-family:monospace;background:#eff6ff;color:#1d4ed8;padding:1px 7px;border-radius:3px;margin-right:6px;" title="Qualification code">'+escHtml(qcode)+'</span>'
        : '<span style="font-size:11px;background:#fef3c7;color:#92400e;padding:1px 7px;border-radius:3px;margin-right:6px;" title="These units are not mapped to a qualification in your Course Map / Qualification Builder">Unmapped</span>';
      var qtitle = qcode ? (g.qualname || '') : (g.categoryname || '');
      // GROUPKEY (v6.3.30): the group key used to be stripped of single quotes and pasted into
      // an inline onclick. It is DB text — 'qual:' + a qualification code, which since v6.3.29 can
      // come from a register row's programcode (PARAM_TEXT, so a double quote is possible) — and a
      // double quote would terminate the attribute and inject markup into an admin page. It is now
      // carried as an escaped data-groupkey and read by a delegated listener, same as unitkey.
      var gk = String(g.groupkey || '');
      var badge = '<span style="font-size:11px;background:#d1fae5;color:#065f46;padding:1px 8px;border-radius:999px;margin-left:6px;">'+compliantCount+'/'+totalCount+' compliant</span>';
      var warnBadge = (totalCount - compliantCount) > 0
        ? '<span style="font-size:11px;background:#fee2e2;color:#991b1b;padding:1px 8px;border-radius:999px;margin-left:4px;">'+(totalCount-compliantCount)+' blocked</span>'
        : '';
      var semLine = (g.semesters && g.semesters.length)
        ? '<div style="color:#9ca3af;font-size:0.72rem;margin-top:2px;">from: '+escHtml(g.semesters.join(', '))+'</div>'
        : '';
      return '<div class="rtoc-group-card">'+
        '<div class="rtoc-group-card-head" onclick="if(event.target.closest(\'button\'))return;this.nextElementSibling.classList.toggle(\'open\');this.querySelector(\'.rtoc-chevron\').style.transform=this.nextElementSibling.classList.contains(\'open\')?\'rotate(90deg)\':\'\'">'+
          '<div style="flex:1;min-width:0;">'+
            '<div style="font-weight:600;font-size:0.9rem;color:#1e3a5f;">'+qcodeBadge+escHtml(qtitle)+badge+warnBadge+'</div>'+
            semLine+
            '<div style="margin-top:5px;background:#e5e7eb;border-radius:999px;height:4px;width:100%;overflow:hidden;">'+
              '<div style="height:4px;border-radius:999px;background:'+progressColor+';width:'+progressPct+'%;transition:width .4s;"></div>'+
            '</div>'+
          '</div>'+
          '<div style="display:flex;align-items:center;gap:8px;flex-shrink:0;margin-left:12px;">'+
            '<button type="button" class="btn btn-sm btn-secondary rtoc-grp-select-btn" data-groupkey="'+escHtml(gk)+'" title="Select every unit in this qualification group">Select all</button>'+
            '<button type="button" class="btn btn-sm btn-primary rtoc-grp-select-ok-btn" data-groupkey="'+escHtml(gk)+'" title="Select only compliant units in this group">Select compliant</button>'+
            '<svg class="rtoc-chevron" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="color:#9ca3af;transition:transform .2s;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>'+
          '</div>'+
        '</div>'+
        '<div class="rtoc-group-card-body">'+
          g.units.map(function (u){
            var tp = tpPrefix(u.unitcode);
            var tpSpan = tp ? '<span style="font-size:10px;font-family:monospace;background:#f1f5f9;color:#475569;padding:1px 4px;border-radius:3px;margin-right:4px;">'+escHtml(tp)+'</span>' : '';
            return '<div style="display:flex;align-items:center;gap:8px;padding:4px 0;border-bottom:1px solid #f3f4f6;">'+
              '<input type="checkbox" class="rtoc-unit-cb-grp" data-unitkey="'+escHtml(u.unitkey)+'" style="cursor:pointer;">'+
              tpSpan+
              '<span style="font-family:monospace;font-weight:700;color:#1e3a5f;font-size:0.82rem;">'+escHtml(u.unitcode)+'</span>'+
              outcomeChip(u.outcomeidentifier)+
              '<span style="font-size:0.82rem;color:#374151;flex:1;">'+escHtml(u.unittitle)+'</span>'+
              complianceBadge(u)+
            '</div>';
          }).join('')+
        '</div>'+
      '</div>';
    }).join('');
  }

  // GROUP-CHECKBOX DELEGATION (v6.3.30): the group-card checkbox used to carry an inline
  // onchange built by string-concatenating the unit key into a CSS selector. One delegated
  // listener replaces every copy of it — no per-row handler, no interpolation, and it survives
  // the group cards being re-rendered.
  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t || !t.classList || !t.classList.contains('rtoc-unit-cb-grp')) { return; }
    var row = cbByKey('.rtoc-unit-cb', t.dataset.unitkey);
    if (row) { row.checked = t.checked; }
    updateSelectionSummary();
  });

  // Group "Select all" / "Select compliant" — delegated for the same reason (v6.3.30).
  document.addEventListener('click', function (ev) {
    var t = ev.target && ev.target.closest
      ? ev.target.closest('.rtoc-grp-select-btn, .rtoc-grp-select-ok-btn')
      : null;
    if (!t) { return; }
    ev.preventDefault();
    // The card header's own inline onclick fires first during bubbling, so stopPropagation()
    // here would be too late to prevent the card toggling — the header ignores clicks that
    // originated on a button instead.
    selectGroup(t.dataset.groupkey || '', t.classList.contains('rtoc-grp-select-ok-btn'));
  });

  window.selectGroup = function (groupkey, compliantOnly) {
    allUnits.forEach(function (u){
      if (String(u.qualgroupkey || ('cat:' + u.categoryid)) !== String(groupkey)) return;
      if (compliantOnly && !u.compliant) return;
      var cb = cbByKey('.rtoc-unit-cb', u.unitkey);
      if (cb) cb.checked = true;
      var cbg = cbByKey('.rtoc-unit-cb-grp', u.unitkey);
      if (cbg) cbg.checked = true;
    });
    // Auto-populate qualification code/name in Step 3 from the resolved qualification.
    autoPopulateQualFromGroup(groupkey);
    updateSelectionSummary();
  };

  // ── Selection summary + compliance gate ───────────────────────────────────
  window.updateSelectionSummary = function () {
    var checked = getCheckedCourseIds();
    var selected = allUnits.filter(function (u){ return checked[u.unitkey]; });
    var errCount  = 0;
    var warnCount = 0;
    selected.forEach(function (u){
      if (u.compliance.errors   && u.compliance.errors.length)   errCount++;
      if (u.compliance.warnings && u.compliance.warnings.length) warnCount++;
    });

    var sumEl = qs('#rtoc-soa-selection-summary');
    var bypass = qs('#rtoc-soa-bypass').checked;

    if (!selected.length) {
      sumEl.innerHTML = '<span style="color:#6b7280;">No units selected</span>';
    } else {
      sumEl.innerHTML =
        '<strong style="color:#1e3a5f;">' + selected.length + ' unit' + (selected.length!==1?'s':'') + ' selected</strong>' +
        (errCount  ? ' &nbsp;<span style="color:#dc2626;">&#10007; '+errCount+' blocked</span>' : '') +
        (warnCount ? ' &nbsp;<span style="color:#d97706;">&#9888; '+warnCount+' warning'+(warnCount!==1?'s':'')+'</span>' : '') +
        (!errCount && !warnCount ? ' &nbsp;<span style="color:#059669;">&#10003; All compliant</span>' : '');
    }

    var compSum = qs('#rtoc-soa-compliance-summary');
    if (errCount && !bypass) {
      compSum.innerHTML = '<div style="background:#fef2f2;border:1px solid #fca5a5;border-radius:5px;padding:8px 10px;font-size:0.82rem;color:#991b1b;">'+
        '&#10007; ' + errCount + ' selected unit' + (errCount!==1?'s have':' has') + ' compliance errors. Resolve errors or tick "Override" to proceed.</div>';
    } else if (warnCount) {
      compSum.innerHTML = '<div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:5px;padding:8px 10px;font-size:0.82rem;color:#92400e;">'+
        '&#9888; ' + warnCount + ' unit'+(warnCount!==1?'s have':' has')+' warnings. Review before generating.</div>';
    } else {
      compSum.innerHTML = '';
    }

    var btn = qs('#rtoc-soa-generate-btn');
    btn.disabled = (!selected.length) || (errCount > 0 && !bypass);
    btn.textContent = selected.length ? 'Generate SOA (' + selected.length + ' unit' + (selected.length!==1?'s':'') + ')' : 'Generate SOA';
  };

  // ── Table sorting ─────────────────────────────────────────────────────────
  qs('#rtoc-unit-table').addEventListener('click', function (e){
    var th = e.target.closest('th[data-sort]');
    if (!th) return;
    var col = th.dataset.sort;
    if (sortCol === col) sortDir = -sortDir;
    else { sortCol = col; sortDir = 1; }
    renderTable();
  });

  // ── Filters ───────────────────────────────────────────────────────────────
  ['#rtoc-unit-search','#rtoc-unit-filter-group','#rtoc-unit-filter-compliance',
   '#rtoc-unit-filter-outcome','#rtoc-unit-date-from','#rtoc-unit-date-to'].forEach(function (sel){
    var el = qs(sel);
    if (el) el.addEventListener('input', renderTable);
    if (el) el.addEventListener('change', renderTable);
  });
  var hideIssuedEl = qs('#rtoc-unit-hide-issued');
  if (hideIssuedEl) hideIssuedEl.addEventListener('change', renderTable);

  // Clear all filters button
  var clearFiltersBtn = qs('#rtoc-unit-clear-filters');
  if (clearFiltersBtn) {
    clearFiltersBtn.addEventListener('click', function (){
      var ids = ['#rtoc-unit-search','#rtoc-unit-filter-group','#rtoc-unit-filter-compliance','#rtoc-unit-filter-outcome','#rtoc-unit-date-from','#rtoc-unit-date-to'];
      ids.forEach(function (sel){ var el = qs(sel); if (el) el.value = ''; });
      var hie = qs('#rtoc-unit-hide-issued');
      if (hie) hie.checked = false;
      renderTable();
    });
  }

  // ── Document type selector — update labels and show/hide ref fields ────────
  var doctype = qs('#rtoc-soa-doctype');
  if (doctype) {
    doctype.addEventListener('change', function (){
      var val = this.value;
      var refFields = qs('#rtoc-soa-ref-fields');
      var codeLabel = qs('#rtoc-soa-refcode-label');
      var nameLabel = qs('#rtoc-soa-refname-label');
      var codeInput = qs('#rtoc-soa-qualcode');
      var nameInput = qs('#rtoc-soa-qualname');
      if (val === 'standalone') {
        if (refFields) refFields.style.display = 'none';
      } else {
        if (refFields) refFields.style.display = '';
        if (val === 'skillset') {
          if (codeLabel) codeLabel.textContent = 'Skill Set Code';
          if (nameLabel) nameLabel.textContent = 'Skill Set Name';
          if (codeInput) codeInput.placeholder = 'e.g. HLTSS00049';
          if (nameInput) nameInput.placeholder = 'e.g. Support Worker Skill Set';
        } else {
          if (codeLabel) codeLabel.textContent = 'Qualification Code';
          if (nameLabel) nameLabel.textContent = 'Qualification Name';
          if (codeInput) codeInput.placeholder = 'e.g. CHC33021';
          if (nameInput) nameInput.placeholder = 'e.g. Certificate III in Early Childhood Education';
        }
      }
    });
  }

  // ── Select all / deselect ─────────────────────────────────────────────────
  qs('#rtoc-select-all').addEventListener('change', function (){
    var on = this.checked;
    qsa('.rtoc-unit-cb').forEach(function (cb){ cb.checked = on; });
    updateSelectionSummary();
  });
  qs('#rtoc-select-compliant').addEventListener('click', function (){
    qsa('.rtoc-unit-cb').forEach(function (cb){
      var tr = cb.closest('tr');
      cb.checked = tr && tr.dataset.haserr === '0';
    });
    updateSelectionSummary();
  });
  qs('#rtoc-deselect-all').addEventListener('click', function (){
    qsa('.rtoc-unit-cb').forEach(function (cb){ cb.checked = false; });
    updateSelectionSummary();
  });

  // Bypass checkbox
  qs('#rtoc-soa-bypass').addEventListener('change', updateSelectionSummary);

  // ── Generate SOA ──────────────────────────────────────────────────────────
  qs('#rtoc-soa-generate-btn').addEventListener('click', function (){
    // Use outer-scope selectedUserId (set by the student picker) as the
    // reliable source; fall back to the hidden native select as a safety net.
    var userid = selectedUserId || qs('#rtoc-soa-userid').value;
    if (!userid) { alert('Please select a student first.'); return; }

    var checked = getCheckedCourseIds();
    var selected = allUnits.filter(function (u){ return checked[u.unitkey]; });
    if (!selected.length) { alert('Please select at least one unit.'); return; }

    var unitkeys  = JSON.stringify(selected.map(function (u){ return u.unitkey; }));
    var courseids = JSON.stringify(selected.map(function (u){ return u.courseid; }));

    var params = {
      action:    'generatesoa',
      userid:    userid,
      unitkeys:  unitkeys,
      courseids: courseids,
      audience:  'default',
      doctype:   qs('#rtoc-soa-doctype').value,
      qualcode:  (qs('#rtoc-soa-doctype').value === 'standalone') ? '' : qs('#rtoc-soa-qualcode').value.trim(),
      qualname:  (qs('#rtoc-soa-doctype').value === 'standalone') ? '' : qs('#rtoc-soa-qualname').value.trim(),
      notes:     qs('#rtoc-soa-notes').value.trim(),
      bypass:    qs('#rtoc-soa-bypass').checked ? 1 : 0,
    };

    var overlay = qs('#rtoc-soa-loading');
    overlay.classList.add('active');
    var btn = qs('#rtoc-soa-generate-btn');
    btn.disabled = true;

    post(params, function (r){
      overlay.classList.remove('active');
      btn.disabled = false;
      var resultEl = qs('#rtoc-soa-result');
      resultEl.style.display = 'block';

      if (r.ok) {
        resultEl.innerHTML =
          '<div style="background:#d1fae5;border:1px solid #6ee7b7;border-radius:6px;padding:14px;color:#065f46;">'+
          '<strong>&#10003; SOA Issued Successfully!</strong><br>'+
          'Certificate number: <strong>'+escHtml(r.certnumber)+'</strong><br>'+
          r.unitcount+' unit'+(r.unitcount!==1?'s':'')+' listed on SOA.<br><br>'+
          '<a href="'+r.downloadurl+'" class="btn btn-sm btn-primary" target="_blank" title="Download the generated Statement of Attainment PDF">Download PDF</a> &nbsp;'+
          '<a href="'+r.viewurl+'" class="btn btn-sm btn-secondary" title="View all certificates issued for this learner">View All Certificates</a>'+
          '</div>';
        // Clear selection
        qsa('.rtoc-unit-cb').forEach(function (cb){ cb.checked = false; });
        updateSelectionSummary();
        // Reload units to reflect newly issued SOA
        loadUnits(userid);
      } else {
        var detail = '';
        if (r.detail && r.detail.length) {
          detail = '<ul style="margin:6px 0 0;padding-left:16px;">'+r.detail.map(function (d){ return '<li>'+escHtml(d)+'</li>'; }).join('')+'</ul>';
        }
        resultEl.innerHTML =
          '<div style="background:#fee2e2;border:1px solid #fca5a5;border-radius:6px;padding:14px;color:#991b1b;">'+
          '<strong>&#10007; Could not generate SOA</strong><br>'+escHtml(r.error)+detail+
          (r.buyUrl ? '<br><br><a href="'+escHtml(r.buyUrl)+'" target="_blank" class="btn btn-sm btn-primary" title="Buy more certificate credits">Purchase Credits</a>' : '')+
          '</div>';
        updateSelectionSummary();
      }
    });
  });

})();
</script>
HTML;

echo $OUTPUT->footer();
