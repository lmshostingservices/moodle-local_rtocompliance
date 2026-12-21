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
 * RTO Compliance plugin — qualbuilder_results.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/tablelib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_results');
require_login();

// RESULTS-CAPABILITY-FIX (v5.9.300): admin_externalpage_setup enforces admin-area
// access but does not gate on the plugin-specific capability.  Any Moodle site
// admin could reach this page and read all student results.  Explicitly requiring
// local/rtocompliance:manage ensures only designated RTO compliance managers can
// view the student progress grid, matching the access model on every other page.
require_capability('local/rtocompliance:manage', context_system::instance());

$qualbuilderid = optional_param('id', 0, PARAM_INT);
$filter = optional_param('filter', 'all', PARAM_ALPHA);
$search = optional_param('search', '', PARAM_TEXT);
$page = optional_param('page', 0, PARAM_INT);
$perpage = optional_param('perpage', 50, PARAM_INT);
$export = optional_param('export', '', PARAM_ALPHA);

// ROSTER-OVERHAUL (v5.9.373): the no-id landing is now a full cross-qualification
// "Master Student Roster" — the single table an RTO looks at first.  These extra
// filters drive it.  They are ignored by the per-product (id=N) drill-down below.
$rqual = optional_param('rqual', '', PARAM_RAW_TRIMMED);  // Filter roster by a qualification code  // pipeline-ignore: PARAM_RAW — free-text value, escaped at output; a narrower type would corrupt legitimate punctuation
$rcat  = optional_param('rcat', 0, PARAM_INT);            // Filter roster by Moodle category (sub-category)
$rusi  = optional_param('rusi', 'all', PARAM_ALPHA);      // USI health filter: all|verified|unverified|missing
$rsort = optional_param('rsort', 'name', PARAM_ALPHA);    // name|progress|recent|units
// v6.2.84 CASCADE ROSTER FILTER — parent category -> sub-category -> course, sourced from
// the students' ACTUAL result courses (enrolments.courseid -> course -> course_categories),
// because most qualbuilder products have no Moodle categoryid so the old $rcat dropdown was
// nearly empty. These three narrow the roster (and every stat card, which reuses the same
// WHERE) to learners who hold a result in a matching course. Additive / narrowing only.
$rparent = optional_param('rparent', 0, PARAM_INT);       // Parent category id
$rsub    = optional_param('rsub', 0, PARAM_INT);          // sub-category id
$rcourse = optional_param('rcourse', 0, PARAM_INT);       // Specific course id

// BUG-RESULTS-NOID-BOUNCE (v4.2.29, 30 Apr 2026): the "Student Results" item in
// the Site Administration tree (settings.php) and the side nav (lib.php) both
// link to qualbuilder_results.php with NO ?id=N parameter — the only place that
// passed an id was the per-row "View Results" button on qualbuilder.php.  The
// previous behaviour for a missing id was redirect() → qualbuilder.php with the
// "invalidqualification" red error toast, which made every top-level click on
// "Student Results" appear to fail with a confusing error message.  Fixed by
// rendering an "All Training Products" picker view instead — lists every
// qualification / skill set / single unit with its enrolled-student count, a
// completion-rate hint, and a "View Results" button that drills into the
// per-product report.  The original per-id report below is unchanged.
if (empty($qualbuilderid)) {
    // ==================================================================
    // MASTER STUDENT ROSTER (v5.9.373)
    // The single, cross-qualification table an RTO looks at first.  Reads
    // straight from the results register (local_rtocompliance_enrolments) —
    // the one source of truth — so both historical (NAT/Wisenet import) and
    // current (Moodle completion) results appear side by side.  The {user}
    // join is a LEFT join with a name fallback to the plugin's own student
    // record, so once historical students are decoupled from Moodle accounts
    // (Phase 2) they show here automatically with no further change.
    // ==================================================================
    $PAGE->set_context(context_system::instance());
    $PAGE->set_url(new moodle_url('/local/rtocompliance/qualbuilder_results.php'));
    $PAGE->set_pagelayout('admin');
    $PAGE->set_title(get_string('student_results', 'local_rtocompliance'));
    $PAGE->set_heading(get_string('student_results', 'local_rtocompliance'));
    $PAGE->navbar->add(get_string('pluginname', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/index.php'));
    $PAGE->navbar->add(get_string('student_results', 'local_rtocompliance'));

    // RECONCILE-COMPLETIONS (v5.9.374): on-demand sync of the results register
    // from Moodle course completions (any category, incl. archived / semester-copy
    // variants). POST-only + sesskey; the page capability check at the top of the
    // file already gates access. Writes ONLY to the plugin register.
    // RECONCILE-ACTION-PARAM FIX: the button POSTs action="reconcile_completions",
    // but reading it with PARAM_ALPHA strips the underscore ("reconcilecompletions"),
    // so the comparison never matched and the sync silently did nothing. PARAM_ALPHANUMEXT
    // preserves the underscore so the button actually triggers the reconcile.
    if (
        optional_param('action', '', PARAM_ALPHANUMEXT) === 'reconcile_completions'
            && $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()
    ) {
        // The scan streams all completions; give it room on large sites. It is
        // idempotent, so a re-run after a timeout is safe. Very large sites can
        // instead enable the nightly reconcile_completions scheduled task.
        \core_php_time_limit::raise(600);
        raise_memory_limit(MEMORY_HUGE);
        $rsum = \local_rtocompliance\completion_reconciler::reconcile();
        $extra = ($rsum['skipped_nostudent']
                ? get_string('cqr_reconcile_nostudent', 'local_rtocompliance', $rsum['skipped_nostudent']) : '')
            . ($rsum['skipped_nomap'] ? get_string('cqr_reconcile_nomap', 'local_rtocompliance', $rsum['skipped_nomap']) : '');
        $msg = get_string('cqr_reconcile_done', 'local_rtocompliance', [
            'label' => get_string('reconcile_completions_btn', 'local_rtocompliance'),
            'created' => $rsum['created'],
            'updated' => $rsum['updated'],
            'competent' => $rsum['already_competent'],
            'manual' => $rsum['manual_preserved'],
            'extra' => $extra,
        ]);
        redirect(
            new moodle_url('/local/rtocompliance/qualbuilder_results.php'),
            $msg,
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    // UNMAPPED-COMPLETIONS REVIEW EXPORT (v5.9.374): the exact courses the sync
    // could not resolve to a unit, ranked by how many students they block, so the
    // RTO can link/rename precisely those. Streamed before any header output.
    if ($export === 'unmapped') {
        \core_php_time_limit::raise(600);
        raise_memory_limit(MEMORY_HUGE);
        $urows = \local_rtocompliance\completion_reconciler::unmapped_completions();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="unmapped_completions_' . date('Y-m-d') . '.csv"');
        $uout = fopen('php://output', 'w');
        fputcsv($uout, ['Course ID', 'Course Shortname', 'Course Fullname', 'Category', 'Completions', 'Students Affected'], ',', '"', '\\');
        foreach ($urows as $ur) {
            fputcsv($uout, [$ur->courseid, $ur->shortname, $ur->fullname, $ur->category, $ur->completions, $ur->students], ',', '"', '\\');
        }
        fclose($uout);
        exit;
    }

    // AVETMISS state + sex code maps for readable display.
    // AVETMISS-TERMINOLOGY (v6.2.9): official AVETMISS state-identifier labels. Codes 01–08
    // are the states/territories, 09 = "Other Australian territory". The AVETMISS not-stated
    // fills (@@, @, blank) and any legacy "99" placeholder are shown as "Not stated" rather
    // than leaking a raw code into the roster.
    $statelabels = [
        '01' => 'NSW', '02' => 'VIC', '03' => 'QLD', '04' => 'SA', '05' => 'WA',
        '06' => 'TAS', '07' => 'NT', '08' => 'ACT', '09' => 'Other Australian territory',
        '1'  => 'NSW', '2'  => 'VIC', '3'  => 'QLD', '4'  => 'SA', '5'  => 'WA',
        '6'  => 'TAS', '7'  => 'NT', '8'  => 'ACT', '9'  => 'Other Australian territory',
        '@@' => 'Not stated', '@' => 'Not stated', '99' => 'Not stated', '' => 'Not stated',
    ];
    // AVETMISS sex-identifier labels: M/F, X = "Other", @ (and blank) = "Not stated".
    $sexlabels = ['M' => 'Male', 'F' => 'Female', 'X' => 'Other', '@' => 'Not stated', '' => 'Not stated'];

    // "Competent / credit" AVETMISS outcome set — a unit genuinely achieved.
    $competentin = "('20','51','60','81')";

    // Version 6.2.84 CASCADE DATA — the category tree + course list built from the courses students
    // ACTUALLY hold results in (enrolments.courseid -> course -> course_categories). Mirrors the
    // SoA-issue cascade so both pages present the same parent/sub/course picker.
    $rescourses = [];   // courseid => ['name'=>.., 'catpath'=>.., 'catid'=>..]
    $ressubs    = [];   // subid    => ['name'=>.., 'parent'=>..]
    $resparents = [];   // parentid => name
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
            $rescourses[(int)$co->id] = ['name' => (string)$co->fullname, 'catpath' => (string)$co->catpath, 'catid' => $catid];
            $ressubs[$catid] = ['name' => (string)$co->catname, 'parent' => (int)$co->catparent];
        }
        $resparentids = [];
        foreach ($ressubs as $sm) {
            if ((int)$sm['parent'] > 0) {
                $resparentids[(int)$sm['parent']] = true;
            }
        }
        if (!empty($resparentids)) {
            [$pina, $pinp] = $DB->get_in_or_equal(array_keys($resparentids), SQL_PARAMS_NAMED, 'rpp');
            foreach ($DB->get_records_select('course_categories', "id $pina", $pinp, '', 'id, name') as $pc) {
                $resparents[(int)$pc->id] = (string)$pc->name;
            }
        }
    }
    // Given the selected parent/sub/course, resolve the concrete set of result-course ids the
    // roster must be narrowed to. Course wins over sub wins over parent (most specific first).
    // A sub/parent matches its own courses AND any in descendant categories, via the path prefix.
    $cascadeactive = ($rcourse > 0 || $rsub > 0 || $rparent > 0);
    $matchcourseids = [];
    if ($rcourse > 0) {
        if (isset($rescourses[$rcourse])) {
            $matchcourseids[] = $rcourse;
        }
    } else if ($rsub > 0) {
        foreach ($rescourses as $cid => $cm) {
            if (
                $cm['catid'] === $rsub
                    || strpos('/' . trim($cm['catpath'], '/') . '/', '/' . $rsub . '/') !== false
            ) {
                $matchcourseids[] = $cid;
            }
        }
    } else if ($rparent > 0) {
        foreach ($rescourses as $cid => $cm) {
            if (strpos('/' . trim($cm['catpath'], '/') . '/', '/' . $rparent . '/') !== false) {
                $matchcourseids[] = $cid;
            }
        }
    }

    // ---- Build the shared WHERE (filters) once; reused by count, data,
    // summary panels and CSV export so every number is consistent.
    // Parameterised by table alias + a param-name suffix so the same
    // filter set can be embedded a second time (with distinct aliases
    // and distinct placeholders) inside a status-restricting sub-select
    // without any placeholder being reused within one query. ----
    $buildfilters = function (string $sa, string $ua, string $ea, string $suffix)
 use ($DB, $search, $rqual, $rcat, $rusi, $cascadeactive, $matchcourseids) {
        $w = [];
        $p = [];
        // Version 6.2.84 cascade: narrow to students who hold a result in a matching result-course.
        // If a cascade level is chosen but resolves to no courses, force an empty roster
        // rather than silently ignoring the filter.
        if ($cascadeactive) {
            if (empty($matchcourseids)) {
                $w[] = '1 = 0';
            } else {
                $ph = [];
                $ci = 0;
                foreach ($matchcourseids as $cid) {
                    $k = 'cid' . $ci . $suffix;
                    $ph[] = ':' . $k;
                    $p[$k] = (int)$cid;
                    $ci++;
                }
                $w[] = "EXISTS (SELECT 1 FROM {local_rtocompliance_enrolments} exf$suffix
                                 WHERE exf$suffix.studentid = $sa.id
                                   AND exf$suffix.courseid IN (" . implode(',', $ph) . "))";
            }
        }
        if ($search !== '') {
            $w[] = '(' . $DB->sql_like("$ua.firstname", ":rs1$suffix", false, false)
                . ' OR ' . $DB->sql_like("$ua.lastname", ":rs2$suffix", false, false)
                . ' OR ' . $DB->sql_like("$sa.firstname", ":rs3$suffix", false, false)
                . ' OR ' . $DB->sql_like("$sa.lastname", ":rs4$suffix", false, false)
                . ' OR ' . $DB->sql_like("$ua.email", ":rs5$suffix", false, false)
                . ' OR ' . $DB->sql_like("$sa.usi", ":rs6$suffix", false, false)
                . ' OR ' . $DB->sql_like("$sa.clientid", ":rs7$suffix", false, false)
                . ' OR ' . $DB->sql_like("$ua.username", ":rs8$suffix", false, false) . ')';
            foreach (['rs1', 'rs2', 'rs3', 'rs4', 'rs5', 'rs6', 'rs7', 'rs8'] as $k) {
                $p[$k . $suffix] = '%' . $DB->sql_like_escape($search) . '%';
            }
        }
        if ($rqual !== '') {
            $w[] = "$ea.programcode = :rqual$suffix";
            $p["rqual$suffix"] = $rqual;
        }
        if ($rcat > 0) {
            $w[] = "$ea.programcode IN (SELECT qbx$suffix.qualificationcode
                                          FROM {local_rtocompliance_qualbuilder} qbx$suffix
                                         WHERE qbx$suffix.categoryid = :rcat$suffix)";
            $p["rcat$suffix"] = $rcat;
        }
        if ($rusi === 'verified') {
            $w[] = "($sa.usi IS NOT NULL AND $sa.usi <> :usiempty$suffix AND $sa.usiverified = 1)";
            $p["usiempty$suffix"] = '';
        } else if ($rusi === 'unverified') {
            $w[] = "($sa.usi IS NOT NULL AND $sa.usi <> :usiempty$suffix AND $sa.usiverified = 0)";
            $p["usiempty$suffix"] = '';
        } else if ($rusi === 'missing') {
            $w[] = "($sa.usi IS NULL OR $sa.usi = :usiempty$suffix)";
            $p["usiempty$suffix"] = '';
        }
        return [empty($w) ? '' : (' WHERE ' . implode(' AND ', $w)), $p];
    };

    [$rwheresql, $rparams] = $buildfilters('s', 'u', 'e', '');

    $rosterfrom = "FROM {local_rtocompliance_students} s
                   LEFT JOIN {user} u ON u.id = s.userid AND u.deleted = 0
                   JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id";

    $attexpr  = "COUNT(DISTINCT e.unitcode)";
    $compexpr = "COUNT(DISTINCT CASE WHEN e.outcomeidentifier IN $competentin THEN e.unitcode ELSE NULL END)";

    // Status filter → HAVING on the per-student aggregates.
    $rhaving = '';
    if ($filter === 'complete') {
        $rhaving = " HAVING $attexpr > 0 AND $attexpr = $compexpr";
    } else if ($filter === 'inprogress') {
        $rhaving = " HAVING $attexpr > $compexpr";
    }

    // When a status filter is active, the row-grained volume stats and the
    // outcome-mix pivot must be restricted to the SAME students that pass the
    // per-student HAVING — otherwise they'd contradict the Students count.
    // Build that restriction with distinct aliases (s2/u2/e2) and a 'b' param
    // suffix so nothing is reused within a single query.
    $scopewhere = $rwheresql;
    $scopeparams = $rparams;
    if ($rhaving !== '') {
        [$subwhere, $subparams] = $buildfilters('s2', 'u2', 'e2', 'b');
        $rhaving2 = str_replace('e.', 'e2.', $rhaving);
        $statusrestrict = " e.studentid IN (
            SELECT s2.id
              FROM {local_rtocompliance_students} s2
              LEFT JOIN {user} u2 ON u2.id = s2.userid AND u2.deleted = 0
              JOIN {local_rtocompliance_enrolments} e2 ON e2.studentid = s2.id
              $subwhere
          GROUP BY s2.id
              $rhaving2 )";
        $scopewhere  = ($rwheresql === '' ? ' WHERE ' : $rwheresql . ' AND ') . $statusrestrict;
        $scopeparams = $rparams + $subparams;
    }

    // ---- CSV export (full field set) ----
    if ($export === 'csv') {
        $csvsql = "SELECT s.id AS studentid, s.userid, s.clientid, s.usi, s.usiverified,
                          s.dateofbirth, s.sex, s.statecode,
                          COALESCE(NULLIF(u.firstname, ''), s.firstname) AS dfirst,
                          COALESCE(NULLIF(u.lastname, ''), s.lastname)  AS dlast,
                          u.email AS email, u.username AS username,
                          $attexpr  AS unitsattempted,
                          $compexpr AS unitscompetent,
                          COUNT(DISTINCT e.programcode) AS programcount,
                          MAX(e.timemodified) AS lastactivity
                     $rosterfrom
                     $rwheresql
                 GROUP BY s.id, s.userid, s.clientid, s.usi, s.usiverified, s.dateofbirth, s.sex, s.statecode,
                          COALESCE(NULLIF(u.firstname, ''), s.firstname),
                          COALESCE(NULLIF(u.lastname, ''), s.lastname), u.email, u.username
                          $rhaving
                 ORDER BY dlast ASC, dfirst ASC";
        $csvrows = $DB->get_records_sql($csvsql, $rparams);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="student_roster_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv(
            $out,
            ['Student Name', 'Username', 'Client ID', 'USI', 'USI Verified', 'Date of Birth', 'Sex',
            'State',
            'Qualifications',
            'Units Attempted',
            'Units Competent',
            'Progress %',
            'Status',
            'Last Activity'],
            ',',
            '"',
            '\\'
        );
        foreach ($csvrows as $r) {
            $name = trim(trim((string)$r->dfirst) . ' ' . trim((string)$r->dlast));
            if ($name === '') {
                $name = $r->clientid ? ('Client ' . $r->clientid) : ('Student #' . $r->studentid);
            }
            $progs = $DB->get_fieldset_sql(
                "SELECT DISTINCT programcode FROM {local_rtocompliance_enrolments}
                  WHERE studentid = :sid AND programcode IS NOT NULL AND programcode <> :pe
               ORDER BY programcode",
                ['sid' => $r->studentid, 'pe' => '']
            );
            $att  = (int)$r->unitsattempted;
            $comp = (int)$r->unitscompetent;
            $pct  = $att > 0 ? round($comp / $att * 100) : 0;
            fputcsv(
                $out,
                [
                    $name,
                    (string)$r->username,
                    (string)$r->clientid,
                    (string)$r->usi,
                    // USI-VERIFIED-ACCURACY (v6.2.8): only usiverified===1 (STATUS_VERIFIED, confirmed
                    // against usi.gov.au) is a real "Yes". The previous truthy test wrongly reported
                    // usiverified===3 (verification PENDING/stuck) as "Yes", overstating verified USIs
                    // in AVETMISS/compliance reporting. Pending, failed and unset all correctly read "No".
                    ((int)$r->usiverified === 1) ? 'Yes' : 'No',
                    $r->dateofbirth ? date('d/m/Y', (int)$r->dateofbirth) : '',
                    // AVETMISS-TERMINOLOGY (v6.2.9): fall back to "Not stated" for any null/blank
                    // value so the roster never shows an empty cell for sex or state.
                    ($r->sex === null || $r->sex === '') ? 'Not stated' : ($sexlabels[$r->sex] ?? (string)$r->sex),
                    ($r->statecode === null || $r->statecode === '') ? 'Not stated' : ($statelabels[$r->statecode] ?? (string)$r->statecode),
                    implode(' | ', $progs),
                    $att,
                    $comp,
                    $pct . '%',
                    ($att > 0 && $att === $comp) ? 'All competent' : 'In progress',
                    $r->lastactivity ? date('d/m/Y', (int)$r->lastactivity) : '',
                ],
                ',',
                '"',
                '\\'
            );
        }
        fclose($out);
        exit;
    }

    // ---- Count (respects filters + status HAVING) ----
    $rcountsql = "SELECT COUNT(*) FROM (
                    SELECT s.id
                    $rosterfrom
                    $rwheresql
                    GROUP BY s.id
                    $rhaving
                  ) subq";
    $rtotal = $DB->count_records_sql($rcountsql, $rparams);

    // ---- Sort ----
    switch ($rsort) {
        case 'progress':
            $orderby = "ORDER BY unitscompetent DESC, unitsattempted DESC";
            break;
        case 'recent':
            $orderby = "ORDER BY lastactivity DESC";
            break;
        case 'units':
            $orderby = "ORDER BY unitsattempted DESC";
            break;
        default:
            $orderby = "ORDER BY dlast ASC, dfirst ASC";
            break;
    }

    // ---- Page of roster rows ----
    $rostersql = "SELECT s.id AS studentid, s.userid, s.clientid, s.usi, s.usiverified,
                         s.dateofbirth, s.sex, s.statecode,
                         COALESCE(NULLIF(u.firstname, ''), s.firstname) AS dfirst,
                         COALESCE(NULLIF(u.lastname, ''), s.lastname)  AS dlast,
                         u.email AS email, u.username AS username,
                         $attexpr  AS unitsattempted,
                         $compexpr AS unitscompetent,
                         COUNT(DISTINCT e.programcode) AS programcount,
                         MAX(e.timemodified) AS lastactivity
                    $rosterfrom
                    $rwheresql
                GROUP BY s.id, s.userid, s.clientid, s.usi, s.usiverified, s.dateofbirth, s.sex, s.statecode,
                         COALESCE(NULLIF(u.firstname, ''), s.firstname),
                         COALESCE(NULLIF(u.lastname, ''), s.lastname), u.email, u.username
                         $rhaving
                    $orderby";
    $rosterrows = $DB->get_records_sql($rostersql, $rparams, $page * $perpage, $perpage);

    // Pre-load each rostered student's qualification codes (one query, keyed by studentid).
    $studentprograms = [];
    if (!empty($rosterrows)) {
        [$sidin, $sidparams] = $DB->get_in_or_equal(array_keys($rosterrows), SQL_PARAMS_NAMED, 'sp');
        $sidparams['spempty'] = '';
        $progrows = $DB->get_records_sql(
            "SELECT " . $DB->sql_concat('studentid', "'-'", 'programcode') . " AS ukey,
                    studentid, programcode
               FROM {local_rtocompliance_enrolments}
              WHERE studentid $sidin AND programcode IS NOT NULL AND programcode <> :spempty
           GROUP BY studentid, programcode
           ORDER BY programcode",
            $sidparams
        );
        foreach ($progrows as $pr) {
            $studentprograms[$pr->studentid][] = $pr->programcode;
        }
    }

    // ---- Summary / pivot data (all respect the active filters) ----
    // Headline totals (status-consistent: $scopewhere folds in the status filter).
    $totalunitresults = (int)$DB->get_field_sql(
        "SELECT COUNT(*) $rosterfrom $scopewhere",
        $scopeparams
    );
    $totalcompetent = (int)$DB->get_field_sql(
        "SELECT COUNT(*) $rosterfrom $scopewhere "
        . ($scopewhere ? 'AND' : 'WHERE') . " e.outcomeidentifier IN $competentin",
        $scopeparams
    );

    // USI health across the (filtered) roster.
    $usihealth = $DB->get_record_sql(
        "SELECT COUNT(*) AS total,
                SUM(CASE WHEN hasusi = 1 AND uv = 1 THEN 1 ELSE 0 END) AS verified,
                SUM(CASE WHEN hasusi = 1 AND uv <> 1 THEN 1 ELSE 0 END) AS unverified,
                SUM(CASE WHEN hasusi = 0 THEN 1 ELSE 0 END) AS missing
           FROM (
                SELECT s.id,
                       MAX(s.usiverified) AS uv,
                       MAX(CASE WHEN s.usi IS NOT NULL AND s.usi <> :uempty THEN 1 ELSE 0 END) AS hasusi
                  $rosterfrom
                  $rwheresql
              GROUP BY s.id
                  $rhaving
           ) sub",
        $rparams + ['uempty' => '']
    );

    // Outcome distribution (unit results) across the filtered roster.
    $outcomedist = $DB->get_records_sql(
        "SELECT e.outcomeidentifier AS oc, COUNT(*) AS cnt
           $rosterfrom
           $scopewhere
       GROUP BY e.outcomeidentifier
       ORDER BY cnt DESC",
        $scopeparams
    );

    // Students-per-qualification pivot (always global — this is the navigation map).
    $qualpivot = $DB->get_records_sql(
        "SELECT qb.id, qb.qualificationcode, qb.qualificationname, qb.producttype, qb.status, qb.categoryid,
                (SELECT COUNT(DISTINCT e.studentid)
                   FROM {local_rtocompliance_enrolments} e
                  WHERE e.programcode = qb.qualificationcode) AS studs
           FROM {local_rtocompliance_qualbuilder} qb
       ORDER BY studs DESC, qb.status ASC, qb.qualificationcode ASC"
    );

    // Dropdown data: qualifications + categories used.
    $qualoptions = $DB->get_records_sql(
        "SELECT id, qualificationcode, qualificationname FROM {local_rtocompliance_qualbuilder}
      ORDER BY qualificationcode ASC"
    );
    $catoptions = [];
    if ($DB->get_manager()->table_exists('course_categories')) {
        $catoptions = $DB->get_records_sql(
            "SELECT DISTINCT cc.id, cc.name
               FROM {local_rtocompliance_qualbuilder} qb
               JOIN {course_categories} cc ON cc.id = qb.categoryid
              WHERE qb.categoryid IS NOT NULL AND qb.categoryid > 0
           ORDER BY cc.name ASC"
        );
    }

    // AVETMISS outcome legend (shared with drill-down semantics).
    $outcomelegend = [
        '20' => ['Competent', 'badge-success'], '30' => ['Not Yet Competent', 'badge-danger'],
        '40' => ['Withdrawn', 'badge-warning'], '51' => ['RPL Granted', 'badge-success'],
        '52' => ['RPL Not Granted', 'badge-danger'], '60' => ['Credit Transfer', 'badge-success'],
        '70' => ['Continuing', 'badge-info'], '81' => ['Non-Assessed Satisfactory', 'badge-success'],
        '82' => ['Non-Assessed Unsatisfactory', 'badge-danger'], '85' => ['Not Yet Started', 'badge-secondary'],
        '00' => ['No Outcome', 'badge-secondary'],
    ];

    $PAGE->add_body_class('path-local-rtocompliance');
    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('student_results', 'local_rtocompliance'),
        get_string('qualificationbuilder', 'local_rtocompliance'),
        '/local/rtocompliance/qualbuilder.php',
        'qualresults'
    );

    $resultsurl = new moodle_url('/local/rtocompliance/qualbuilder_results.php');
    $dash = get_string('cqr_dash', 'local_rtocompliance');

    // ---- Headline stat cards ----
    $avgprogress = $totalunitresults > 0 ? round($totalcompetent / $totalunitresults * 100) : 0;
    $statcards = local_rtocompliance_render_stat_cards([
        [
            'label' => get_string('qbres_students', 'local_rtocompliance'),
            'value' => $rtotal,
            'color' => 'blue',
            'icon' => 'users',
            'tip' => get_string('qbres_tipnumberoflearnersshowninth', 'local_rtocompliance'),
        ],
        [
            'label' => get_string('qbres_unitresults', 'local_rtocompliance'),
            'value' => $totalunitresults,
            'color' => 'purple',
            'icon' => 'list',
            'tip' => get_string('qbres_tiptotalindividualunitoutcomes', 'local_rtocompliance'),
        ],
        [
            'label' => get_string('qbres_competentresults', 'local_rtocompliance'),
            'value' => $totalcompetent,
            'color' => 'green',
            'icon' => 'check',
            'tip' => get_string('qbres_tipunitoutcomesmarkedcompetent', 'local_rtocompliance'),
        ],
        [
            'label' => get_string('qbres_competencyrate', 'local_rtocompliance'),
            'value' => $avgprogress . '%',
            'color' => $avgprogress >= 50 ? 'green' : 'amber',
            'icon' => 'percent',
            'tip' => get_string('qbres_tipshareofallrecordedunitout', 'local_rtocompliance'),
        ],
        [
            'label' => get_string('qbres_usiverified', 'local_rtocompliance'),
            'value' => (int)($usihealth->verified ?? 0),
            'color' => 'green',
            'icon' => 'shield',
            'tip' => get_string('qbres_tiplearnerswhoseusithenation', 'local_rtocompliance'),
        ],
        [
            'label' => get_string('qbres_usimissing', 'local_rtocompliance'),
            'value' => (int)($usihealth->missing ?? 0),
            'color' => ((int)($usihealth->missing ?? 0) > 0) ? 'amber' : 'green',
            'icon' => 'alert',
            'tip' => get_string('qbres_tiplearnerswithnousionfile', 'local_rtocompliance'),
        ],
    ], 'stats-cards mb-4');

    // ---- Filter bar data ----
    $qualselect = [];
    foreach ($qualoptions as $qo) {
        $qualselect[] = [
            'value' => $qo->qualificationcode,
            'label' => $qo->qualificationcode . ' ' . shorten_text($qo->qualificationname, 40),
            'selected' => ($rqual === $qo->qualificationcode),
        ];
    }
    $parentselect = [];
    foreach ($resparents as $pid => $pname) {
        $parentselect[] = ['value' => (int)$pid, 'label' => shorten_text($pname, 30), 'selected' => ($rparent == $pid)];
    }
    $subselect = [];
    foreach ($ressubs as $sid => $sm) {
        $subselect[] = [
            'value' => (int)$sid,
            'parent' => (int)$sm['parent'],
            'label' => shorten_text($sm['name'], 30),
            'selected' => ($rsub == $sid),
        ];
    }
    $courseselect = [];
    foreach ($rescourses as $coid => $cm) {
        $courseselect[] = [
            'value' => (int)$coid,
            'sub' => (int)$cm['catid'],
            'catpath' => $cm['catpath'],
            'label' => shorten_text($cm['name'], 40),
            'selected' => ($rcourse == $coid),
        ];
    }
    $catselect = [];
    foreach ($catoptions as $co) {
        $catselect[] = ['value' => (int)$co->id, 'label' => shorten_text($co->name, 30), 'selected' => ($rcat == $co->id)];
    }
    $mkoptions = function (array $options, string $current): array {
        $out = [];
        foreach ($options as $value => $key) {
            $out[] = [
                'value' => $value,
                'label' => get_string($key, 'local_rtocompliance'),
                'selected' => ($current === $value),
            ];
        }
        return $out;
    };
    $statusselect = $mkoptions(
        ['all' => 'cqr_status_all', 'complete' => 'cqr_status_complete', 'inprogress' => 'cqr_status_inprogress'],
        $filter
    );
    $usiselect = $mkoptions(
        ['all' => 'cqr_usi_any', 'verified' => 'cqr_usi_verified', 'unverified' => 'cqr_usi_unverified',
            'missing' => 'cqr_usi_missing'],
        $rusi
    );
    $sortselect = $mkoptions(
        ['name' => 'cqr_sort_name', 'progress' => 'cqr_sort_progress', 'recent' => 'cqr_sort_recent',
            'units' => 'cqr_sort_units'],
        $rsort
    );
    $hasfilters = ($search !== '' || $rqual !== '' || $rcat > 0 || $rusi !== 'all' || $filter !== 'all'
        || $rsort !== 'name' || $rparent > 0 || $rsub > 0 || $rcourse > 0);
    $exporturl = new moodle_url(
        '/local/rtocompliance/qualbuilder_results.php',
        ['export' => 'csv', 'search' => $search, 'rqual' => $rqual, 'rcat' => $rcat, 'rusi' => $rusi, 'filter' => $filter,
        'rparent' => $rparent,
        'rsub' => $rsub,
        'rcourse' => $rcourse]
    );
    // Version 6.2.84 cascade behaviour: keep the sub/course dropdowns showing only options that belong
    // to the current upstream selection, and clear downstream picks when an upstream changes.
    // Runs on load (to apply the server-selected state) and on every change (then submits).
    $PAGE->requires->js_call_amd('local_rtocompliance/cascade_filter', 'init', ['rtoc-rf-parent', 'rtoc-rf-sub', 'rtoc-rf-course']);

    // ---- Roster rows ----
    $rows = [];
    foreach ($rosterrows as $r) {
        $name = trim(trim((string)$r->dfirst) . ' ' . trim((string)$r->dlast));
        if ($name === '') {
            $name = $r->clientid
                ? get_string('cqr_clientname', 'local_rtocompliance', $r->clientid)
                : get_string('cqr_studentnumber', 'local_rtocompliance', $r->studentid);
        }
        $progs = $studentprograms[$r->studentid] ?? [];
        $chips = [];
        foreach (array_slice($progs, 0, 3) as $pc) {
            $chips[] = [
                'code' => $pc,
                'url' => (new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['rqual' => $pc]))->out(false),
            ];
        }
        $att  = (int)$r->unitsattempted;
        $comp = (int)$r->unitscompetent;
        $pct  = $att > 0 ? round($comp / $att * 100) : 0;
        $unitsurl = '';
        if (!empty($progs)) {
            $firstqual = $DB->get_field('local_rtocompliance_qualbuilder', 'id', ['qualificationcode' => $progs[0]]);
            if ($firstqual) {
                $unitsurl = (new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['id' => $firstqual]))->out(false);
            }
        }
        $rows[] = [
            'name' => $name,
            'username' => (string)$r->username,
            'clientid' => (string)$r->clientid,
            'email' => (string)$r->email,
            'hasusi' => !empty($r->usi),
            'usi' => (string)$r->usi,
            'usiverified' => !empty($r->usi) && local_rtocompliance_usi_is_verified($r->usiverified),
            'dob' => $r->dateofbirth ? date('d/m/Y', (int)$r->dateofbirth) : '',
            'state' => $statelabels[$r->statecode] ?? ($r->statecode ? (string)$r->statecode : ''),
            'chips' => $chips,
            'haschips' => !empty($chips),
            'morecount' => count($progs) > 3 ? count($progs) - 3 : 0,
            'pct' => $pct,
            'barclass' => $pct >= 100 ? 'cqr-bar-good' : ($pct >= 50 ? 'cqr-bar-mid' : 'cqr-bar-low'),
            'unitsprogress' => get_string('cqr_unitsprogress', 'local_rtocompliance', ['comp' => $comp, 'att' => $att]),
            'last' => $r->lastactivity ? userdate((int)$r->lastactivity, get_string('strftimedate', 'core_langconfig')) : '',
            'profileurl' => $r->userid
                ? (new moodle_url('/local/rtocompliance/student_profile.php', ['userid' => $r->userid]))->out(false)
                : '',
            'unitsurl' => $unitsurl,
            'unitstitle' => $unitsurl !== '' ? get_string('cqr_unitsbtn_title', 'local_rtocompliance', $progs[0]) : '',
        ];
    }
    $pagingbar = '';
    if (!empty($rosterrows)) {
        $pagingbar = $OUTPUT->paging_bar(
            $rtotal,
            $page,
            $perpage,
            new moodle_url(
                '/local/rtocompliance/qualbuilder_results.php',
                ['search' => $search, 'rqual' => $rqual, 'rcat' => $rcat, 'rusi' => $rusi, 'filter' => $filter, 'rsort' => $rsort]
            )
        );
    }

    // ---- Pivots ----
    $pivot = [];
    $maxstuds = 1;
    foreach ($qualpivot as $qp) {
        $maxstuds = max($maxstuds, (int)$qp->studs);
    }
    foreach (array_slice($qualpivot, 0, 12) as $qp) {
        $w = round((int)$qp->studs / $maxstuds * 100);
        $pivot[] = [
            'url' => (new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['id' => $qp->id]))->out(false),
            'code' => $qp->qualificationcode,
            'name' => $qp->qualificationname,
            'studs' => (int)$qp->studs,
            'width' => max($w, 3),
            'barclass' => ($qp->status === 'active') ? 'cqr-bar-good' : (($qp->status === 'draft') ? 'cqr-bar-draft' : 'cqr-bar-mid'),
        ];
    }
    $uhtotal = (int)($usihealth->total ?? 0);
    $usibars = [];
    foreach (
        [
        ['cqr_uh_verified', (int)($usihealth->verified ?? 0), 'cqr-bar-good', 'verified'],
        ['cqr_uh_unverified', (int)($usihealth->unverified ?? 0), 'cqr-bar-mid', 'unverified'],
        ['cqr_uh_missing', (int)($usihealth->missing ?? 0), 'cqr-bar-low', 'missing'],
        ] as $uh
    ) {
        $w = $uhtotal > 0 ? round($uh[1] / $uhtotal * 100) : 0;
        $usibars[] = [
            'url' => (new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['rusi' => $uh[3]]))->out(false),
            'label' => get_string($uh[0], 'local_rtocompliance'),
            'count' => get_string('cqr_countpct', 'local_rtocompliance', ['count' => $uh[1], 'pct' => $w]),
            'width' => $w,
            'barclass' => $uh[2],
        ];
    }
    $outcomes = [];
    $maxoc = 1;
    foreach ($outcomedist as $od) {
        $maxoc = max($maxoc, (int)$od->cnt);
    }
    foreach ($outcomedist as $od) {
        $meta = $outcomelegend[$od->oc] ?? [$od->oc, 'badge-secondary'];
        $outcomes[] = [
            'label' => $meta[0],
            'badge' => $meta[1],
            'count' => (int)$od->cnt,
            'width' => max(round((int)$od->cnt / $maxoc * 100), 3),
        ];
    }

    $data = [
        'statcards' => $statcards,
        'formaction' => '',
        'search' => $search,
        'qualoptions' => $qualselect,
        'hascascade' => !empty($rescourses),
        'parentoptions' => $parentselect,
        'suboptions' => $subselect,
        'courseoptions' => $courseselect,
        'hascatfallback' => empty($rescourses) && !empty($catoptions),
        'catoptions' => $catselect,
        'statusoptions' => $statusselect,
        'usioptions' => $usiselect,
        'sortoptions' => $sortselect,
        'hasfilters' => $hasfilters,
        'clearurl' => $resultsurl->out(false),
        'exporturl' => $exporturl->out(false),
        'showing' => get_string('cqr_showing', 'local_rtocompliance', ['shown' => count($rosterrows), 'total' => $rtotal]),
        'hasrows' => !empty($rows),
        'rows' => $rows,
        'dash' => $dash,
        'pagingbar' => $pagingbar,
        'haspivot' => !empty($pivot),
        'pivot' => $pivot,
        'pivotmore' => count($qualpivot) > 12 ? count($qualpivot) - 12 : 0,
        'qualbuilderurl' => (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false),
        'coursemapurl' => (new moodle_url('/local/rtocompliance/course_map.php'))->out(false),
        'dataimporturl' => (new moodle_url('/local/rtocompliance/data_import.php'))->out(false),
        'usibars' => $usibars,
        'hasoutcomes' => !empty($outcomes),
        'outcomes' => $outcomes,
        'reconcileurl' => $resultsurl->out(false),
        'sesskey' => sesskey(),
        'unmappedurl' => (new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['export' => 'unmapped']))->out(false),
    ];
    echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_results_roster', $data);
    echo $OUTPUT->footer();
    exit;
}

$product = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $qualbuilderid]);
if (!$product) {
    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder.php'),
        get_string('qualificationnotfound', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['id' => $qualbuilderid]));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('student_results', 'local_rtocompliance') . ': ' . $product->qualificationcode);
$PAGE->set_heading(get_string('student_results', 'local_rtocompliance'));

$PAGE->navbar->add(get_string('pluginname', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/index.php'));
$PAGE->navbar->add(get_string('qualbuilder', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/qualbuilder.php'));
$PAGE->navbar->add($product->qualificationcode, new moodle_url('/local/rtocompliance/qualbuilder_edit.php', ['id' => $qualbuilderid]));
$PAGE->navbar->add(get_string('student_results', 'local_rtocompliance'));


// RESULTS-SELECTED-UNITS-FIX (v5.9.295): must filter selected=1 so that:
// (a) "Units in Product" stat matches Core+Elective counts (which both use selected=1),
// (b) the per-student progress grid only shows units the RTO has actually included,
// (c) the progress % denominator is not inflated by unselected/deselected unit rows.
$units = $DB->get_records('local_rtocompliance_qualunits', ['qualbuilderid' => $qualbuilderid, 'selected' => 1], 'unittype ASC, unitcode ASC');
$unitcodes = array_column($units, 'unitcode');
// Version 5.9.375: uppercased set of THIS product's selected unit codes, used to scope
// the per-student outcome grid by unit (see the grid lookup below).
$productunitcodes = array_values(
    array_filter(
        array_map(
            function ($uc) {
                        return strtoupper(trim((string)$uc));
            },
            $unitcodes
        ),
        function ($uc) {
            return $uc !== '';
        }
    )
);

// CROSS-CATEGORY-FIX (v5.9.373): the student LIST query below admits students
// who completed this product via a variant delivery course (any category) using
// `e.courseid IN (primary qualunits.courseid UNION qualunit_courses.courseid)`.
// But the per-student outcome grid used to re-filter strictly on
// `programcode = :programcode`, so a student pulled in by the courseid UNION —
// whose register rows carry a blank or different programcode because the unit
// was delivered from another Moodle category — showed every unit as "-" / 0%.
// We pre-compute the full set of delivery course IDs for this product (primary
// + active, non-archive variants, regardless of category) so the per-student
// lookup can match `programcode = :programcode OR courseid IN (...)` and the
// cross-category competencies actually render.
$productcourseids = $DB->get_fieldset_sql(
    "SELECT DISTINCT qu.courseid
       FROM {local_rtocompliance_qualunits} qu
      WHERE qu.qualbuilderid = :qbidpc
        AND qu.courseid IS NOT NULL
        AND qu.selected = 1
      UNION
     SELECT DISTINCT quc.courseid
       FROM {local_rtocompliance_qualunit_courses} quc
       JOIN {local_rtocompliance_qualunits} qu2 ON qu2.id = quc.qualunitid
      WHERE qu2.qualbuilderid = :qbidpc2
        AND quc.courseid IS NOT NULL",
    ['qbidpc' => $qualbuilderid, 'qbidpc2' => $qualbuilderid]
);
$productcourseids = array_values(array_filter(array_map('intval', $productcourseids)));

// TASK-72 (v5.9.356): Per-unit course discovery counts from the course_map table.
// Builds a map of unitcode → ['total', 'auto', 'qb', 'manual'] so unit column
// headers can show how many courses were found and whether they are QB-linked,
// auto-discovered, or manually added.  Units with zero map entries are highlighted
// so admins know completion falls back to raw enrolment outcome matching.
$unitmapcounts       = [];  // Uc → ['total'=>int,'auto'=>int,'qb'=>int,'manual'=>int]
$maptableexistsforresults = $DB->get_manager()->table_exists('local_rtocompliance_course_map');
if ($maptableexistsforresults && !empty($unitcodes)) {
    [$ucinsql, $ucinparams] = $DB->get_in_or_equal($unitcodes, SQL_PARAMS_NAMED, 'uc');
    $ucinparams['mapqcode'] = strtoupper(trim($product->qualificationcode));
    // DUPCOL (v6.3.32): this grouped on (unitcode, source) but selected unitcode FIRST,
    // and get_records_sql() keys the returned array on the first column and silently
    // drops duplicates. A unit mapped from more than one source - the normal case, a
    // Qual Builder link plus a manually added course - therefore lost every row but one,
    // so the auto/qb/manual breakdown in the unit column headers could never be right,
    // and every page load emitted "Did you remember to make the first column something
    // unique in your call to get_records?". Found by loading the page, not by reading it.
    // Same defect class as v6.3.30 item (21). The concatenated key is unique per group.
    $mapkeyexpr = $DB->sql_concat('unitcode', "'|'", 'source');
    $maprows = $DB->get_records_sql(
        "SELECT $mapkeyexpr AS mapkey, unitcode, source, COUNT(*) AS cnt
           FROM {local_rtocompliance_course_map}
          WHERE qualcode = :mapqcode
            AND unitcode $ucinsql
          GROUP BY unitcode, source",
        $ucinparams
    );
    foreach ($maprows as $mr) {
        $uc = strtoupper($mr->unitcode);
        if (!isset($unitmapcounts[$uc])) {
            $unitmapcounts[$uc] = ['total' => 0, 'auto' => 0, 'qb' => 0, 'manual' => 0];
        }
        $cnt = (int)$mr->cnt;
        $unitmapcounts[$uc]['total'] += $cnt;
        $src = $mr->source ?? 'auto';
        if (array_key_exists($src, $unitmapcounts[$uc])) {
            $unitmapcounts[$uc][$src] += $cnt;
        }
    }
}

// AVETMISS 2.3 Outcome Identifier - National codes.
// Source: NCVER AVETMISS Data Element Definitions Edition 2.3 (updated November 2022).
$outcomecodes = [
    '20' => ['label' => 'Competent', 'badge' => 'badge-success', 'short' => 'C'],
    '30' => ['label' => 'Not Yet Competent', 'badge' => 'badge-danger', 'short' => 'NYC'],
    '40' => ['label' => 'Withdrawn', 'badge' => 'badge-warning', 'short' => 'W'],
    '41' => ['label' => 'Incomplete - RTO Closure', 'badge' => 'badge-warning', 'short' => 'INC'],
    '51' => ['label' => 'RPL Granted', 'badge' => 'badge-success', 'short' => 'RPL'],
    '52' => ['label' => 'RPL Not Granted', 'badge' => 'badge-danger', 'short' => 'RPL-NG'],
    '60' => ['label' => 'Credit Transfer', 'badge' => 'badge-success', 'short' => 'CT'],
    '61' => ['label' => 'Superseded Subject', 'badge' => 'badge-secondary', 'short' => 'SUP'],
    '70' => ['label' => 'Continuing', 'badge' => 'badge-info', 'short' => 'CONT'],
    '81' => ['label' => 'Non-Assessed - Satisfactory', 'badge' => 'badge-success', 'short' => 'S'],
    '82' => ['label' => 'Non-Assessed - Unsatisfactory', 'badge' => 'badge-danger', 'short' => 'U'],
    '85' => ['label' => 'Not Yet Started', 'badge' => 'badge-secondary', 'short' => 'NYS'],
    // Version 5.9.440: an enrolment that exists but has no recorded AVETMISS outcome (blank / NULL /
    // '00') is "not yet assessed" — it must render as a clear dash, NOT a confusing "?".
    '00' => ['label' => 'Not yet assessed', 'badge' => 'badge-light', 'short' => '—'],
];

// Match students who either:
// (a) have an enrolment record with programcode set to this qualification, OR
// (b) are enrolled in any Moodle course that is a primary delivery course for this QB, OR
// (c) are enrolled in any variant delivery course for this QB (qualunit_courses).
// RESULTS-VARIANT-STUDENT-FIX (v5.9.295): added UNION with qualunit_courses so that
// students who completed via a variant course but whose enrolment was created before
// programcode auto-detection are not silently excluded from the results page.
$sql = "SELECT DISTINCT s.id as studentid, s.userid, s.usi, s.usiverified,
               s.clientid, s.dateofbirth, s.statecode,
               u.firstname, u.lastname, u.email, u.username,
               u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
        FROM {local_rtocompliance_students} s
        JOIN {user} u ON u.id = s.userid
        JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
        WHERE (
            e.programcode = :programcode
            OR e.courseid IN (
                SELECT DISTINCT qu2.courseid
                  FROM {local_rtocompliance_qualunits} qu2
                 WHERE qu2.qualbuilderid = :qbid_fallback
                   AND qu2.courseid IS NOT NULL
                   AND qu2.selected = 1
                UNION
                SELECT DISTINCT quc.courseid
                  FROM {local_rtocompliance_qualunit_courses} quc
                  JOIN {local_rtocompliance_qualunits} qu3 ON qu3.id = quc.qualunitid
                 WHERE qu3.qualbuilderid = :qbid_variant
                   AND quc.courseid IS NOT NULL
            )
        )
        AND u.deleted = 0";
$params = [
    'programcode'  => $product->qualificationcode,
    'qbid_fallback' => $qualbuilderid,
    'qbid_variant'  => $qualbuilderid,
];

if (!empty($search)) {
    $sql .= " AND (" . $DB->sql_like('u.firstname', ':search1', false, false) .
            " OR " . $DB->sql_like('u.lastname', ':search2', false, false) .
            " OR " . $DB->sql_like('u.email', ':search3', false, false) .
            " OR " . $DB->sql_like('s.usi', ':search4', false, false) .
            " OR " . $DB->sql_like('u.username', ':search5', false, false) . ")";
    $searchlike = '%' . $DB->sql_like_escape($search) . '%';
    $params['search1'] = $searchlike;
    $params['search2'] = $searchlike;
    $params['search3'] = $searchlike;
    $params['search4'] = $searchlike;
    $params['search5'] = $searchlike;
}

// RPL-CT-FIX (v5.9.331): Added '51' (RPL) and '60' (Credit Transfer) to all
// outcome-completion checks. Previously both were absent — a student who completed
// every unit via RPL or Credit Transfer would not appear in the "Completed" filter
// and their units would not count toward the completion percentage. '30' (NYC) and
// '40' (Withdrawn) are kept because they represent a FINAL outcome — from an AVETMISS
// perspective the assessment cycle for that enrolment is closed (even if the result
// was not competent). The filter therefore means "all units have a resolved outcome",
// not "all units are competent" — cert generation uses ('20','51','60','81') for the
// competent-only check.
if ($filter === 'complete') {
    $sql .= " AND NOT EXISTS (
        SELECT 1 FROM {local_rtocompliance_qualunits} qu
        WHERE qu.qualbuilderid = :qbid1
        AND NOT EXISTS (
            SELECT 1 FROM {local_rtocompliance_enrolments} e2
            WHERE e2.studentid = s.id
            AND e2.unitcode = qu.unitcode
            AND e2.outcomeidentifier IN ('20', '51', '60', '81')
        )
    )";
    $params['qbid1'] = $qualbuilderid;
} else if ($filter === 'inprogress') {
    $sql .= " AND EXISTS (
        SELECT 1 FROM {local_rtocompliance_qualunits} qu
        WHERE qu.qualbuilderid = :qbid2
        AND NOT EXISTS (
            SELECT 1 FROM {local_rtocompliance_enrolments} e2
            WHERE e2.studentid = s.id
            AND e2.unitcode = qu.unitcode
            AND e2.outcomeidentifier IN ('20', '51', '60', '81')
        )
    )";
    $params['qbid2'] = $qualbuilderid;
}

$sql .= " ORDER BY u.lastname, u.firstname";

// BUG-13 FIX: Strip ORDER BY before building countsql. The $sql ends with
// "ORDER BY u.lastname, u.firstname" which, when included in a COUNT query,
// is either an error (Postgres disallows ORDER BY in a non-wrapped subquery)
// or unnecessary overhead. Strip it to avoid a potential fatal SQL error.
$fromsql = substr($sql, strpos($sql, 'FROM'));
$fromsql = preg_replace('/\s+ORDER\s+BY\s+.+$/is', '', $fromsql);
$countsql = "SELECT COUNT(DISTINCT s.id) " . $fromsql;
$totalcount = $DB->count_records_sql($countsql, $params);

$students = $DB->get_records_sql($sql, $params, $page * $perpage, $perpage);

if ($export === 'csv') {
    $allstudents = $DB->get_records_sql($sql, $params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="student_results_' . $product->qualificationcode . '_' . date('Y-m-d') . '.csv"');

    $output = fopen('php://output', 'w');

    $headers = ['Student Name', 'Username', 'Email', 'USI', 'USI Verified'];
    foreach ($units as $unit) {
        $headers[] = $unit->unitcode;
    }
    $headers[] = 'Completion %';
    $headers[] = 'Status';
    fputcsv($output, $headers, ',', '"', '\\');

    foreach ($allstudents as $student) {
        // FIX: Build a unitcode→enrolment map that handles the case where a student
        // has multiple enrolments for the same unitcode (e.g. one withdrawn, one active).
        // We use get_records_sql with explicit ordering so the preferred row wins:
        // 1. active > completed > withdrawn/hold
        // 2. most recently modified within same status
        // Previously get_records() keyed by unitcode silently discarded duplicates.
        // CROSS-CATEGORY-FIX (v5.9.373 / v5.9.375): the grid shows THIS product's
        // units, so match every register row for the student whose unit code is
        // one of this product's selected units — regardless of programcode or
        // which (archived / cross-category / reconciler-created) course delivered
        // it. This keeps the grid consistent with the unit-scoped "complete"
        // filter, the Master Roster headline and autocert, so a synced completion
        // never shows "-" here while counting as complete elsewhere.
        $cparams = ['studentid' => $student->studentid];
        $unitclause = '1 = 0';
        if (!empty($productunitcodes)) {
            [$gucin, $gucinparams] = $DB->get_in_or_equal($productunitcodes, SQL_PARAMS_NAMED, 'gu');
            $unitclause = "UPPER(unitcode) $gucin";
            $cparams += $gucinparams;
        }
        $enrolmentrows = $DB->get_records_sql(
            "SELECT id, unitcode, outcomeidentifier, status, timemodified
               FROM {local_rtocompliance_enrolments}
              WHERE studentid = :studentid AND ($unitclause)
           ORDER BY CASE status
                    WHEN 'active'     THEN 1
                    WHEN 'completed'  THEN 2
                    WHEN 'hold'       THEN 3
                    WHEN 'withdrawn'  THEN 4
                    ELSE 5 END ASC,
                    timemodified DESC",
            $cparams
        );
        // Key by unitcode; first-wins preserves the priority ordering above.
        $enrolments = [];
        foreach ($enrolmentrows as $er) {
            $erkey = strtoupper(trim((string)$er->unitcode));
            if (!isset($enrolments[$erkey])) {
                $enrolments[$erkey] = $er;
            }
        }

        $completedunits = 0;
        $totalunits = count($units);

        $row = [
            fullname($student),
            (string)($student->username ?? ''),
            $student->email,
            $student->usi ?? '',
            // USI-VERIFIED-ACCURACY (v6.2.8): only STATUS_VERIFIED (1) is a real "Yes".
            local_rtocompliance_usi_is_verified($student->usiverified) ? 'Yes' : 'No',
        ];

        foreach ($units as $unit) {
            $enrolment = $enrolments[strtoupper(trim((string)$unit->unitcode))] ?? null;
            if ($enrolment) {
                // Version 5.9.440: blank/NULL outcome exports as the "Not yet assessed" dash, not empty.
                $ocode = trim((string)($enrolment->outcomeidentifier ?? ''));
                if ($ocode === '') {
                    $ocode = '00';
                }
                $code = $outcomecodes[$ocode]['short'] ?? $ocode;
                $row[] = $code;
                // RPL-CT-FIX (v5.9.331): '51' RPL and '60' CT now count toward completion %.
                if (in_array($enrolment->outcomeidentifier, ['20', '51', '60', '81'])) {
                    $completedunits++;
                }
            } else {
                $row[] = '-';
            }
        }

        $percentage = $totalunits > 0 ? round(($completedunits / $totalunits) * 100) : 0;
        $row[] = $percentage . '%';
        $row[] = ($completedunits >= $totalunits) ? 'Complete' : 'In Progress';

        fputcsv($output, $row, ',', '"', '\\');
    }

    fclose($output);
    exit;
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('student_results', 'local_rtocompliance') . ': ' . $product->qualificationcode,
    get_string('qualificationbuilder', 'local_rtocompliance'),
    '/local/rtocompliance/qualbuilder.php',
    'qualresults'
);

$producttypekeys = [
    'qualification' => 'cqr_ptype_qualification',
    'skillset' => 'cqr_ptype_skillset',
    'singleunit' => 'cqr_ptype_singleunit',
];
$producttypekey = $producttypekeys[$product->producttype] ?? 'cqr_ptype_product';


// ── Quick Statistics ──────────────────────────────────────────────────────────
// RESULTS-STATS-MATCH-FIX (v5.9.295): stats queries now use the same
// programcode-OR-courseid(primary+variant) pattern as the main student table
// query above so that "Total Enrolled" always equals the student table row count
// and Completed/In-Progress stats are never negative or inconsistent.
$statcoursesub = "(
    SELECT DISTINCT qu2.courseid
      FROM {local_rtocompliance_qualunits} qu2
     WHERE qu2.qualbuilderid = :statqbid1
       AND qu2.courseid IS NOT NULL
       AND qu2.selected = 1
    UNION
    SELECT DISTINCT quc.courseid
      FROM {local_rtocompliance_qualunit_courses} quc
      JOIN {local_rtocompliance_qualunits} qu3 ON qu3.id = quc.qualunitid
     WHERE qu3.qualbuilderid = :statqbid2
       AND quc.courseid IS NOT NULL
)";

$totalstudents = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT s.id)
       FROM {local_rtocompliance_students} s
       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
      WHERE (e.programcode = :programcode OR e.courseid IN $statcoursesub)",
    ['programcode' => $product->qualificationcode, 'statqbid1' => $qualbuilderid, 'statqbid2' => $qualbuilderid]
);

$completedstudents = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT s.id)
       FROM {local_rtocompliance_students} s
       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
      WHERE (e.programcode = :programcode OR e.courseid IN $statcoursesub)
        AND NOT EXISTS (
            SELECT 1 FROM {local_rtocompliance_qualunits} qu
             WHERE qu.qualbuilderid = :qbid
               AND qu.selected = 1
               AND NOT EXISTS (
                   SELECT 1 FROM {local_rtocompliance_enrolments} e2
                    WHERE e2.studentid = s.id
                      AND e2.unitcode = qu.unitcode
                                            AND e2.outcomeidentifier IN ('20', '51', '60', '81')
               )
        )",
    ['programcode' => $product->qualificationcode, 'statqbid1' => $qualbuilderid, 'statqbid2' => $qualbuilderid, 'qbid' => $qualbuilderid]
);

$inprogressstudents = $totalstudents - $completedstudents;
$completionrate     = ($totalstudents > 0) ? round($completedstudents / $totalstudents * 100) : 0;
$coreunits          = $DB->count_records('local_rtocompliance_qualunits', ['qualbuilderid' => $qualbuilderid, 'unittype' => 'core', 'selected' => 1]);
$electiveunits      = $DB->count_records('local_rtocompliance_qualunits', ['qualbuilderid' => $qualbuilderid, 'unittype' => 'elective', 'selected' => 1]);
$totalunitenrolments = $DB->count_records_sql("SELECT COUNT(*) FROM {local_rtocompliance_enrolments} WHERE programcode = :code", ['code' => $product->qualificationcode]);

// DECLUTTER (v5.9.420): cut from 8 stat tiles to the 4 that inform a roster decision
// (Enrolled / Completed / In Progress / Completion Rate). The four static
// qualification-structure counts (Units in Product, Core Units, Elective Units, Total
// Unit Enrolments) don't change per cohort and belong in the Qualification Builder
// detail, not on the results roster.
$statcards = local_rtocompliance_render_stat_cards([
    [
        'label' => get_string('qbres_totalenrolled', 'local_rtocompliance'),
        'value' => $totalstudents,
        'color' => 'blue',
        'icon' => 'users',
        'tip' => get_string('qbres_tiplearnersenrolledinthisqual', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('qbres_completed', 'local_rtocompliance'),
        'value' => $completedstudents,
        'color' => 'green',
        'icon' => 'check',
        'tip' => get_string('qbres_tiplearnerswhoarecompetentin', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('qbres_inprogress', 'local_rtocompliance'),
        'value' => $inprogressstudents,
        'color' => $inprogressstudents > 0 ? 'amber' : 'green',
        'icon' => 'clock',
        'tip' => get_string('qbres_tiplearnerswhohavestartedbut', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('qbres_completionrate', 'local_rtocompliance'),
        'value' => $completionrate . '%',
        'color' => $completionrate >= 50 ? 'green' : 'amber',
        'icon' => 'percent',
        'tip' => get_string('qbres_tipshareofenrolledlearnerswho', 'local_rtocompliance'),
    ],
], 'stats-cards mb-4');

// TASK-72 (v5.9.356): Course discovery summary panel.
// Shows which units have no mapped courses so admins can catch gaps before
// they affect certificate issuance, without having to scroll through the table.
$coverage = null;
if ($maptableexistsforresults && !empty($units)) {
    $zerounits    = [];  // Unit objects with no map entries
    $mappedtotal  = 0;
    foreach ($units as $unit) {
        $uc      = strtoupper($unit->unitcode);
        $mapinfo = $unitmapcounts[$uc] ?? null;
        if (!$mapinfo || $mapinfo['total'] === 0) {
            $zerounits[] = ['code' => (string)$unit->unitcode, 'name' => (string)$unit->unitname];
        } else {
            $mappedtotal++;
        }
    }
    $totalunitscount = count($units);
    $mapurl = new moodle_url('/local/rtocompliance/course_map.php', ['filterq' => strtoupper(trim($product->qualificationcode))]);
    $coverage = [
        'hasgap' => !empty($zerounits),
        'gapsummary' => get_string('cqr_gap_summary', 'local_rtocompliance', [
            'mapped' => $mappedtotal,
            'total' => $totalunitscount,
            'zero' => count($zerounits),
        ]),
        'zerounits' => $zerounits,
        'mapurl' => $mapurl->out(false),
        'openmap' => get_string('cqr_gap_openmap', 'local_rtocompliance', strtoupper(trim($product->qualificationcode))),
        'allmapped' => get_string('cqr_gap_allmapped', 'local_rtocompliance', $totalunitscount),
    ];
}

$unitheaders = [];
$studentrows = [];
if (!empty($students)) {
    // TASK-45 (v5.9.345): Pre-load existing issued certs for all students on this
    // page so the Actions column can show cert numbers without N+1 queries.
    // Keyed as [userid][certtype] = certnumber.
    $existingcertsmap = [];
    $pageuserids = array_column(array_values($students), 'userid');
    [$certinsql, $certinparams] = $DB->get_in_or_equal($pageuserids, SQL_PARAMS_NAMED, 'cu');
    $certinparams['certqcode'] = $product->qualificationcode;
    $issuedcerts = $DB->get_records_sql(
        "SELECT id, userid, certtype, certnumber, issuedate
           FROM {local_rtocompliance_certs}
          WHERE userid $certinsql
            AND qualificationcode = :certqcode
            AND status            = 'issued'
            AND (reissued_at IS NULL OR reissued_at = 0)",
        $certinparams
    );
    foreach ($issuedcerts as $ic) {
        $existingcertsmap[$ic->userid][$ic->certtype] = $ic;
    }

    // Determine which cert types this product requires.
    $isqualification = ($product->producttype === 'qualification');
    $requiredcerttypes = $isqualification ? ['testamur', 'record'] : ['statement'];

    foreach ($units as $unit) {
        $iscore = ($unit->unittype === 'core');
        // TASK-72 (v5.9.356): Course discovery badge per unit header.
        // Green = courses found (shows breakdown); amber = zero map entries.
        $uc = strtoupper($unit->unitcode);
        $mapinfo = $unitmapcounts[$uc] ?? null;
        $header = [
            'code' => (string)$unit->unitcode,
            'name' => (string)$unit->unitname,
            'iscore' => $iscore,
            'hasmap' => $maptableexistsforresults,
            'nomap' => false,
            'maplabel' => '',
            'maptip' => '',
        ];
        if ($maptableexistsforresults) {
            if (!$mapinfo || $mapinfo['total'] === 0) {
                $header['nomap'] = true;
            } else {
                $parts = [];
                if ($mapinfo['qb'] > 0) {
                    $parts[] = get_string('cqr_map_qb', 'local_rtocompliance', $mapinfo['qb']);
                }
                if ($mapinfo['auto'] > 0) {
                    $parts[] = get_string('cqr_map_auto', 'local_rtocompliance', $mapinfo['auto']);
                }
                if ($mapinfo['manual'] > 0) {
                    $parts[] = get_string('cqr_map_manual', 'local_rtocompliance', $mapinfo['manual']);
                }
                $header['maptip'] = get_string(
                    'cqr_map_tip',
                    'local_rtocompliance',
                    ['total' => $mapinfo['total'], 'breakdown' => implode(', ', $parts)]
                );
                $header['maplabel'] = get_string(
                    $mapinfo['total'] !== 1 ? 'cqr_map_courses' : 'cqr_map_course',
                    'local_rtocompliance',
                    $mapinfo['total']
                );
            }
        }
        $unitheaders[] = $header;
    }

    // Version 5.9.373: surface key AVETMISS identity fields inline so the RTO can
    // read client ID, DOB and state without leaving the grid.
    $ddstatelabels = ['01' => 'NSW', '02' => 'VIC', '03' => 'QLD', '04' => 'SA', '05' => 'WA',
                      '06' => 'TAS', '07' => 'NT', '08' => 'ACT', '09' => 'Other'];

    foreach ($students as $student) {
        // FIX: same duplicate-key handling as the CSV export above.
        // CROSS-CATEGORY-FIX (v5.9.373 / v5.9.375): the grid shows THIS product's
        // units, so match every register row for the student whose unit code is
        // one of this product's selected units — regardless of programcode or
        // which (archived / cross-category / reconciler-created) course delivered
        // it. This keeps the grid consistent with the unit-scoped "complete"
        // filter, the Master Roster headline and autocert, so a synced completion
        // never shows "-" here while counting as complete elsewhere.
        $cparams = ['studentid' => $student->studentid];
        $unitclause = '1 = 0';
        if (!empty($productunitcodes)) {
            [$gucin, $gucinparams] = $DB->get_in_or_equal($productunitcodes, SQL_PARAMS_NAMED, 'gu');
            $unitclause = "UPPER(unitcode) $gucin";
            $cparams += $gucinparams;
        }
        $enrolmentrows = $DB->get_records_sql(
            "SELECT id, unitcode, outcomeidentifier, status, timemodified
               FROM {local_rtocompliance_enrolments}
              WHERE studentid = :studentid AND ($unitclause)
           ORDER BY CASE status
                    WHEN 'active'     THEN 1
                    WHEN 'completed'  THEN 2
                    WHEN 'hold'       THEN 3
                    WHEN 'withdrawn'  THEN 4
                    ELSE 5 END ASC,
                    timemodified DESC",
            $cparams
        );
        $enrolments = [];
        foreach ($enrolmentrows as $er) {
            $erkey = strtoupper(trim((string)$er->unitcode));
            if (!isset($enrolments[$erkey])) {
                $enrolments[$erkey] = $er;
            }
        }

        $completedunits = 0;
        $totalunits = count($units);
        // TASK-89 (v5.9.361): Collect units with no resolved final outcome so the
        // Progress cell can show an expandable "X units still needed" callout for
        // in-progress students without any extra database queries.
        $missingunits = [];

        $ddmeta = [];
        if (!empty($student->clientid)) {
            $ddmeta[] = get_string('cqr_clientid', 'local_rtocompliance', $student->clientid);
        }
        if (!empty($student->dateofbirth)) {
            $ddmeta[] = get_string('cqr_dobvalue', 'local_rtocompliance', date('d/m/Y', (int)$student->dateofbirth));
        }
        if (!empty($student->statecode)) {
            $ddmeta[] = $ddstatelabels[$student->statecode] ?? $student->statecode;
        }

        $cells = [];
        foreach ($units as $unit) {
            $enrolment = $enrolments[strtoupper(trim((string)$unit->unitcode))] ?? null;
            if ($enrolment) {
                // Version 5.9.440: normalise a blank/NULL outcome to '00' ("Not yet assessed") and
                // show any unrecognised-but-present code as itself, so a cell is never "?".
                $ocode = trim((string)($enrolment->outcomeidentifier ?? ''));
                if ($ocode === '') {
                    $ocode = '00';
                }
                $outcome = $outcomecodes[$ocode] ?? [
                    'label' => get_string('cqr_outcomecode', 'local_rtocompliance', $ocode),
                    'badge' => 'badge-secondary',
                    'short' => $ocode,
                ];
                $cells[] = ['enrolled' => true, 'badge' => $outcome['badge'], 'label' => $outcome['label'],
                    'short' => $outcome['short']];
                // RPL-CT-FIX (v5.9.331): '51' RPL and '60' CT now count toward completion %.
                if (in_array($enrolment->outcomeidentifier, ['20', '51', '60', '81'])) {
                    $completedunits++;
                } else {
                    // TASK-89: outcome exists but is not a final resolved outcome — still needed.
                    $missingunits[] = ['code' => (string)$unit->unitcode, 'name' => (string)$unit->unitname];
                }
            } else {
                $cells[] = ['enrolled' => false];
                // TASK-89: no enrolment record for this unit — still needed.
                $missingunits[] = ['code' => (string)$unit->unitcode, 'name' => (string)$unit->unitname];
            }
        }

        $percentage = $totalunits > 0 ? round(($completedunits / $totalunits) * 100) : 0;
        $iscomplete = ($percentage >= 100 && $totalunits > 0);
        $mcount = count($missingunits);

        // TASK-45 (v5.9.345): Build the cert-issuance UI for this student row.
        // Complete students get an inline "Issue Certificate" button that calls the
        // AJAX endpoint and updates the row in-place.  If certs already exist we
        // show the cert numbers instead.
        $certbadges = [];
        $allcertsissued = false;
        if ($iscomplete) {
            $existingforstudent = $existingcertsmap[$student->userid] ?? [];
            $allcertsissued = true;
            foreach ($requiredcerttypes as $ct) {
                if (empty($existingforstudent[$ct])) {
                    $allcertsissued = false;
                    break;
                }
            }
            if ($allcertsissued) {
                foreach ($requiredcerttypes as $ct) {
                    $ic = $existingforstudent[$ct];
                    $certbadges[] = [
                        'number' => $ic->certnumber,
                        'tip' => get_string('cqr_certissued_tip', 'local_rtocompliance', [
                            'type' => ucfirst($ct),
                            'date' => userdate($ic->issuedate, get_string('strftimedate', 'core_langconfig')),
                        ]),
                    ];
                }
            }
        }

        $studentrows[] = [
            'userid' => (int)$student->userid,
            'fullname' => fullname($student),
            'username' => (string)($student->username ?? ''),
            'email' => (string)$student->email,
            'hasmeta' => !empty($ddmeta),
            'meta' => implode(' · ', $ddmeta),
            'hasusi' => !empty($student->usi),
            'usi' => (string)$student->usi,
            'usiverified' => !empty($student->usi) && local_rtocompliance_usi_is_verified($student->usiverified),
            'cells' => $cells,
            'pct' => $percentage,
            'barclass' => $percentage >= 100 ? 'cqr-bar-good' : ($percentage >= 50 ? 'cqr-bar-mid' : 'cqr-bar-low'),
            'showmissing' => (!$iscomplete && $mcount > 0),
            'missingsummary' => get_string($mcount !== 1 ? 'cqr_stillneeded_n' : 'cqr_stillneeded_1', 'local_rtocompliance', $mcount),
            'missingunits' => $missingunits,
            'iscomplete' => $iscomplete,
            'allcertsissued' => $allcertsissued,
            'certbadges' => $certbadges,
            'qualbuilderid' => $qualbuilderid,
            'profileurl' => (new moodle_url('/local/rtocompliance/student_profile.php', ['userid' => $student->userid]))->out(false),
            'enrolurl' => (new moodle_url('/local/rtocompliance/student_enrolments.php', ['userid' => $student->userid]))->out(false),
            'docsurl' => (new moodle_url('/local/rtocompliance/mydocs.php', ['userid' => $student->userid]))->out(false),
        ];
    }
}

// TASK-45 (v5.9.345): certificate issuance from this page (amd/src/qualbuilder_results.js) calls the
// local_rtocompliance_issue_cert_from_results web service and updates the cert-row div in place.
$PAGE->requires->js_call_amd('local_rtocompliance/qualbuilder_results', 'init');

$legend = [];
foreach ($outcomecodes as $code => $info) {
    $legend[] = ['badge' => $info['badge'], 'short' => $info['short'], 'label' => $info['label']];
}

$statusfilters = [];
foreach (['all' => 'cqr_pf_all', 'complete' => 'cqr_pf_complete', 'inprogress' => 'cqr_pf_inprogress'] as $fv => $fk) {
    $statusfilters[] = ['value' => $fv, 'label' => get_string($fk, 'local_rtocompliance'), 'selected' => ($filter === $fv)];
}

$data = [
    'producttype' => get_string($producttypekey, 'local_rtocompliance'),
    'productlower' => core_text::strtolower(get_string($producttypekey, 'local_rtocompliance')),
    'code' => $product->qualificationcode,
    'name' => $product->qualificationname,
    'rosterurl' => (new moodle_url('/local/rtocompliance/qualbuilder_results.php'))->out(false),
    'statcards' => $statcards,
    'qualbuilderid' => $qualbuilderid,
    'statusfilters' => $statusfilters,
    'search' => $search,
    'exporturl' => (new moodle_url(
        '/local/rtocompliance/qualbuilder_results.php',
        ['id' => $qualbuilderid, 'export' => 'csv', 'filter' => $filter, 'search' => $search]
    ))->out(false),
    'hascoverage' => $coverage !== null,
    'coverage' => $coverage,
    'hasstudents' => !empty($students),
    'showing' => get_string('cqr_showing', 'local_rtocompliance', ['shown' => count($students), 'total' => $totalcount]),
    'showbulk' => ($filter !== 'inprogress'),
    'unitheaders' => $unitheaders,
    'students' => $studentrows,
    'pagingbar' => !empty($students) ? $OUTPUT->paging_bar(
        $totalcount,
        $page,
        $perpage,
        new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['id' => $qualbuilderid, 'filter' => $filter, 'search' => $search])
    ) : '',
    'legend' => $legend,
    'qualbuilderurl' => (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false),
];
echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_results_product', $data);

echo $OUTPUT->footer();
