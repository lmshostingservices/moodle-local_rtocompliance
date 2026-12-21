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
 * Skipped Qualification Codes Report (v5.9.347)
 *
 * Shows all enrolment records that still have no programcode after running
 * "Sync Qualification Codes", grouped by course.  For each course:
 *   – displays the Moodle category path the sync walked (so admins can see why it failed)
 *   – offers "Link to QB" when a Qual Builder record matches the unit or course
 *   – offers "Mark as non-VET" to exclude courses that are genuinely not AVETMISS-reportable
 *   – offers "Show excluded courses" toggle and "Undo exclusion" to reverse a non-VET mark
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

require_login();
require_capability('moodle/site:config', context_system::instance());
admin_externalpage_setup('local_rtocompliance_students');

$action        = optional_param('action', '', PARAM_ALPHANUMEXT);
$courseid      = optional_param('courseid', 0, PARAM_INT);
$updated       = optional_param('updated', 0, PARAM_INT); // Count from the just-run sync
$showexcluded  = optional_param('showexcluded', 0, PARAM_INT); // Toggle: 1 = show non-VET section

// ── POST ACTION: link_to_qb ─────────────────────────────────────────────────
// Find the best-matching QB record for a given course and set programcode on
// all blank enrolments for that course.
if ($action === 'link_to_qb' && $courseid > 0 && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());

    $qualcode = '';

    // First preference: a qualunit row that directly maps this courseid.
    $qbrow = $DB->get_record_sql(
        "SELECT qb.qualificationcode
           FROM {local_rtocompliance_qualunits} qu
           JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
          WHERE qu.courseid = :cid
            AND qb.status != 'superseded'
          ORDER BY qb.timecreated DESC
          LIMIT 1",
        ['cid' => $courseid]
    );
    if ($qbrow) {
        $qualcode = $qbrow->qualificationcode;
    }

    // Second preference: match on unit code — find QB units whose unitcode
    // matches any unitcode on the blank enrolments for this course.
    if ($qualcode === '') {
        $unitcodes = $DB->get_fieldset_sql(
            "SELECT DISTINCT unitcode
               FROM {local_rtocompliance_enrolments}
              WHERE courseid = :cid
                AND (unitcode IS NOT NULL AND unitcode != '')
                AND (programcode IS NULL OR programcode = '')
                AND vetflag != 'N'",
            ['cid' => $courseid]
        );
        foreach ($unitcodes as $uc) {
            $qbrow2 = $DB->get_record_sql(
                "SELECT qb.qualificationcode
                   FROM {local_rtocompliance_qualunits} qu
                   JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
                  WHERE qu.unitcode = :uc
                    AND qb.status != 'superseded'
                  ORDER BY qb.timecreated DESC
                  LIMIT 1",
                ['uc' => $uc]
            );
            if ($qbrow2) {
                $qualcode = $qbrow2->qualificationcode;
                break;
            }
        }
    }

    if ($qualcode !== '') {
        $DB->execute(
            "UPDATE {local_rtocompliance_enrolments}
                SET programcode = :qc, timemodified = :now
              WHERE courseid = :cid
                AND (programcode IS NULL OR programcode = '')
                AND vetflag != 'N'",
            ['qc' => $qualcode, 'now' => time(), 'cid' => $courseid]
        );
        redirect(
            new moodle_url('/local/rtocompliance/skipped_programcodes.php'),
            get_string('dsp_linked', 'local_rtocompliance', $qualcode),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        redirect(
            new moodle_url('/local/rtocompliance/skipped_programcodes.php'),
            get_string('dsp_noqbmatch', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
}

// ── POST ACTION: exclude_course ──────────────────────────────────────────────
// Mark all blank-programcode enrolments for this course as non-VET (vetflag='N').
// These records are excluded from AVETMISS reporting and no longer trigger the
// blank-programcode warning banner.
if ($action === 'exclude_course' && $courseid > 0 && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());
    $DB->execute(
        "UPDATE {local_rtocompliance_enrolments}
            SET vetflag = 'N', timemodified = :now
          WHERE courseid = :cid
            AND (programcode IS NULL OR programcode = '')
            AND vetflag != 'N'",
        ['now' => time(), 'cid' => $courseid]
    );
    redirect(
        new moodle_url('/local/rtocompliance/skipped_programcodes.php'),
        get_string('dsp_excluded_done', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── POST ACTION: undo_exclude ────────────────────────────────────────────────
// Reverse a non-VET exclusion: reset vetflag to 'Y' and blank the programcode
// so the enrolments reappear in the main skipped-codes list for further action.
if ($action === 'undo_exclude' && $courseid > 0 && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());
    $DB->execute(
        "UPDATE {local_rtocompliance_enrolments}
            SET vetflag = 'Y', programcode = NULL, timemodified = :now
          WHERE courseid = :cid
            AND vetflag = 'N'
            AND (programcode IS NULL OR programcode = '')",
        ['now' => time(), 'cid' => $courseid]
    );
    redirect(
        new moodle_url('/local/rtocompliance/skipped_programcodes.php', ['showexcluded' => 1]),
        get_string('dsp_undo_done', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── PAGE SETUP ────────────────────────────────────────────────────────────────
$PAGE->set_url(new moodle_url('/local/rtocompliance/skipped_programcodes.php'));
$PAGE->set_title(get_string('dsp_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('dsp_heading', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// ── LOAD DATA ─────────────────────────────────────────────────────────────────
// All categories, loaded once, for path-building.
$allcats = $DB->get_records('course_categories', null, '', 'id, name, parent');

// Build a human-readable ancestor path for a given Moodle course.
$getcatpath = function (int $cid) use ($DB, $allcats): string {
    $course = $DB->get_record('course', ['id' => $cid], 'category');
    if (!$course) {
        return '(course not found)';
    }
    $catid   = (int)$course->category;
    $visited = [];
    $parts   = [];
    while ($catid > 0 && !isset($visited[$catid])) {
        $visited[$catid] = true;
        if (!isset($allcats[$catid])) {
            break;
        }
        $parts[] = trim((string)$allcats[$catid]->name);
        $catid   = (int)$allcats[$catid]->parent;
    }
    return empty($parts) ? '(top-level / no category)' : implode(' › ', array_reverse($parts));
};

// Fetch every blank-programcode enrolment with student + course info.
// vetflag='N' records are already excluded (user already marked them).
$rows = $DB->get_records_sql(
    "SELECT e.id       AS enrolid,
            e.courseid,
            e.unitcode,
            e.vetflag,
            s.userid,
            COALESCE(u.firstname, s.firstname, '') AS firstname,
            COALESCE(u.lastname,  s.lastname,  '') AS lastname
       FROM {local_rtocompliance_enrolments} e
       JOIN {local_rtocompliance_students}   s ON s.id = e.studentid
       LEFT JOIN {user} u                       ON u.id = s.userid
      WHERE (e.programcode IS NULL OR e.programcode = '')
        AND e.courseid IS NOT NULL
        AND e.courseid > 0
        AND (e.vetflag IS NULL OR e.vetflag != 'N')
      ORDER BY e.courseid ASC, s.lastname ASC, s.firstname ASC"
);

// Group by courseid.
$groups = [];
foreach ($rows as $row) {
    $cid = (int)$row->courseid;
    if (!isset($groups[$cid])) {
        $groups[$cid] = [];
    }
    $groups[$cid][] = $row;
}

// ── EXCLUDED COURSES (vetflag='N', no programcode) ────────────────────────────
// Fetch courses that were explicitly marked as non-VET so we can offer an undo.
$excludedrows = $DB->get_records_sql(
    "SELECT e.courseid,
            COUNT(e.id) AS enrolcount
       FROM {local_rtocompliance_enrolments} e
      WHERE e.vetflag = 'N'
        AND (e.programcode IS NULL OR e.programcode = '')
        AND e.courseid IS NOT NULL
        AND e.courseid > 0
      GROUP BY e.courseid
      ORDER BY e.courseid ASC"
);
// Build course names for excluded courses.
$excludedinfo = [];
foreach ($excludedrows as $er) {
    $cid2 = (int)$er->courseid;
    $c2   = $DB->get_record('course', ['id' => $cid2], 'id, fullname', IGNORE_MISSING);
    $excludedinfo[$cid2] = [
        'name'       => $c2 ? $c2->fullname : get_string('dsp_coursegone', 'local_rtocompliance', $cid2),
        'enrolcount' => (int)$er->enrolcount,
    ];
}

// For each course: get name + category path + QB match.
$courseinfo = [];
foreach (array_keys($groups) as $cid) {
    $c = $DB->get_record('course', ['id' => $cid], 'id, fullname, shortname', IGNORE_MISSING);
    $coursename = $c ? $c->fullname : get_string('dsp_coursegone', 'local_rtocompliance', $cid);
    $catpath    = $getcatpath($cid);

    // Look for a QB unit with this courseid.
    $qbmatch = $DB->get_record_sql(
        "SELECT qb.qualificationcode, qb.qualificationname
           FROM {local_rtocompliance_qualunits} qu
           JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
          WHERE qu.courseid = :cid
            AND qb.status != 'superseded'
          ORDER BY qb.timecreated DESC
          LIMIT 1",
        ['cid' => $cid]
    );

    // If no direct course match, try by unit code.
    if (!$qbmatch) {
        $unitcodes = array_filter(array_unique(array_column($groups[$cid], 'unitcode')));
        foreach ($unitcodes as $uc) {
            $qbmatch = $DB->get_record_sql(
                "SELECT qb.qualificationcode, qb.qualificationname
                   FROM {local_rtocompliance_qualunits} qu
                   JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
                  WHERE qu.unitcode = :uc
                    AND qb.status != 'superseded'
                  ORDER BY qb.timecreated DESC
                  LIMIT 1",
                ['uc' => $uc]
            );
            if ($qbmatch) {
                break;
            }
        }
    }

    // Plain-English suggestion when there is no QB match.
    $topcat = '';
    if (!$qbmatch) {
        // Identify the top-level category name for the suggestion text.
        $course2 = $DB->get_record('course', ['id' => $cid], 'category');
        if ($course2) {
            $catid2   = (int)$course2->category;
            $visited2 = [];
            $topcatid = $catid2;
            while ($catid2 > 0 && !isset($visited2[$catid2])) {
                $visited2[$catid2] = true;
                if (!isset($allcats[$catid2])) {
                    break;
                }
                $topcatid = $catid2;
                $catid2   = (int)$allcats[$catid2]->parent;
            }
            $topcat = isset($allcats[$topcatid]) ? trim((string)$allcats[$topcatid]->name) : '';
        }
    }

    $courseinfo[$cid] = [
        'name'    => $coursename,
        'catpath' => $catpath,
        'qbmatch' => $qbmatch ?: null,
        'topcat'  => $topcat,
    ];
}

// ── HTML OUTPUT ───────────────────────────────────────────────────────────────
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('dsp_navtitle', 'local_rtocompliance')); // Version 5.9.404: add sidebar.

// REGISTER-ONLY BLANK PROGRAMCODE (v6.3.30): this page groups by Moodle course, so every query
// on it filters courseid > 0 — which silently excluded RPL and credit-transfer results, written
// with courseid 0 by design. A credited unit with no program code is exactly as broken as a
// delivered one (it is left out of qualification completion, of a partial SoA issued by
// qualification, and it exports a blank program identifier to NAT00120), but it could not be
// seen here at all, and the course-based repair below cannot fix it because there is no course
// to resolve the code from. Surface it, and point at the record that CAN be fixed.
$rocount = (int) $DB->count_records_select(
    'local_rtocompliance_enrolments',
    "(programcode IS NULL OR programcode = '') AND courseid = 0 AND manualoutcome = 1
         AND outcomeidentifier IN (:o51, :o60)",
    ['o51' => '51', 'o60' => '60']
);
if ($rocount > 0) {
    echo $OUTPUT->notification(
        get_string($rocount === 1 ? 'dsp_rpl_noqual_one' : 'dsp_rpl_noqual', 'local_rtocompliance', $rocount),
        \core\output\notification::NOTIFY_WARNING
    );
}

$tpl = [
    'backurl'     => (new moodle_url('/local/rtocompliance/students.php'))->out(false),
    'allclear'    => empty($groups),
    'hasgroups'   => !empty($groups),
    'updatedmsg'  => '',
    'summary'     => '',
    'courses'     => [],
    'hasexcluded' => false,
];

if (!empty($groups)) {
    $totalskipped = count($rows);
    $coursecount  = count($groups);
    $qbmatchcount = count(array_filter($courseinfo, fn($ci) => $ci['qbmatch'] !== null));

    // Show updated count if we just came from a sync.
    if ($updated > 0) {
        $tpl['updatedmsg'] = get_string('dsp_updated', 'local_rtocompliance', (object) [
            'updated' => $updated,
            'remaining' => $totalskipped,
        ]);
    }
    $a = (object) ['records' => $totalskipped, 'courses' => $coursecount, 'qbmatches' => $qbmatchcount];
    $tpl['summary'] = get_string($qbmatchcount > 0 ? 'dsp_summary_qb' : 'dsp_summary', 'local_rtocompliance', $a);
}

// Per-course groups.
foreach ($groups as $cid => $enrolments) {
    $info  = $courseinfo[$cid];
    $hasqb = $info['qbmatch'] !== null;
    $qb    = $info['qbmatch'];
    $n     = count($enrolments);

    $card = [
        'name'           => $info['name'],
        'url'            => (new moodle_url('/course/view.php', ['id' => $cid]))->out(false),
        'catpath'        => $info['catpath'],
        'hasqb'          => $hasqb,
        'qbtext'         => $hasqb ? $qb->qualificationcode . ' ' . $qb->qualificationname : '',
        'nomatch'        => $hasqb ? '' : get_string(
            'dsp_nomatch',
            'local_rtocompliance',
            s($info['topcat'] ?: get_string('dsp_thiscategory', 'local_rtocompliance'))
        ),
        'excludeurl'     => (new moodle_url(
            '/local/rtocompliance/skipped_programcodes.php',
            [
                'action'   => 'exclude_course',
                'courseid' => $cid,
                'sesskey'  => sesskey(),
            ]
        ))->out(false),
        'excludeconfirm' => get_string('dsp_exclude_confirm', 'local_rtocompliance', $n),
        'rows'           => [],
    ];
    if ($hasqb) {
        $card['linkurl'] = (new moodle_url(
            '/local/rtocompliance/skipped_programcodes.php',
            [
                'action'   => 'link_to_qb',
                'courseid' => $cid,
                'sesskey'  => sesskey(),
            ]
        ))->out(false);
        $card['linktitle']   = get_string('dsp_link_title', 'local_rtocompliance', $qb->qualificationcode);
        $card['linkconfirm'] = get_string('dsp_link_confirm', 'local_rtocompliance', (object) [
            'count' => $n,
            'code' => $qb->qualificationcode,
        ]);
        $card['linklabel']   = get_string('dsp_link', 'local_rtocompliance', $qb->qualificationcode);
    }
    foreach ($enrolments as $enrol) {
        $studentname = trim($enrol->firstname . ' ' . $enrol->lastname);
        if ($studentname === '') {
            $studentname = get_string('dsp_unknown', 'local_rtocompliance');
        }
        $card['rows'][] = [
            'student'  => $studentname,
            'unitcode' => (string) $enrol->unitcode,
            'hasunit'  => !empty($enrol->unitcode),
        ];
    }
    $tpl['courses'][] = $card;
}

// ── EXCLUDED COURSES SECTION ─────────────────────────────────────────────────
$excludedcount = count($excludedinfo);
if ($excludedcount > 0) {
    $tpl['hasexcluded']  = true;
    $tpl['showexcluded'] = (bool) $showexcluded;
    $tpl['togglelabel']  = $showexcluded
        ? get_string('dsp_hide_excluded', 'local_rtocompliance')
        : get_string('dsp_show_excluded', 'local_rtocompliance', $excludedcount);
    $tpl['toggleurl']    = (new moodle_url(
        '/local/rtocompliance/skipped_programcodes.php',
        [
            'showexcluded' => $showexcluded ? 0 : 1,
        ]
    ))->out(false);
    $tpl['excluded'] = [];
    if ($showexcluded) {
        foreach ($excludedinfo as $cid2 => $exinfo) {
            $tpl['excluded'][] = [
                'name'        => $exinfo['name'],
                'url'         => (new moodle_url('/course/view.php', ['id' => $cid2]))->out(false),
                'countlabel'  => get_string('dsp_excluded_count', 'local_rtocompliance', $exinfo['enrolcount']),
                'undourl'     => (new moodle_url(
                    '/local/rtocompliance/skipped_programcodes.php',
                    [
                        'action'       => 'undo_exclude',
                        'courseid'     => $cid2,
                        'sesskey'      => sesskey(),
                    ]
                ))->out(false),
                'undoconfirm' => get_string('dsp_undo_confirm', 'local_rtocompliance', $exinfo['enrolcount']),
            ];
        }
    }
}

echo $OUTPUT->render_from_template('local_rtocompliance/skipped_programcodes_page', $tpl);
echo $OUTPUT->footer();
