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
 * Repair Missing Qualification Codes (TASK-81, v5.9.359)
 *
 * Lists all Qual Builder records that have enrolment rows with a blank programcode,
 * showing the count of affected rows.  For each qualification the admin can
 * bulk-apply the correct programcode to all matching blank enrolments with one
 * click (after a confirmation prompt).
 *
 * This closes the gap left by the semester-copy outcome fallback (v5.9.345):
 * that fallback recovers the right outcome at cert-issue time, but the underlying
 * enrolment rows still have no programcode, so NAT export queries silently exclude
 * them and debugging() fires on every partial SoA render.
 *
 * Affected enrolment rows are those where:
 *   - (programcode IS NULL OR programcode = '')
 *   - vetflag != 'N'  (i.e. AVETMISS-reportable)
 *   - courseid is linked to the qualification via qualunits.courseid OR
 *     qualunit_courses.courseid (both primary and variant/archive courses)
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
admin_externalpage_setup('local_rtocompliance_repair_programcodes');

$action        = optional_param('action', '', PARAM_ALPHANUMEXT);
$qualbuilderid = optional_param('qualbuilderid', 0, PARAM_INT);

// ── POST ACTION: bulk_apply ────────────────────────────────────────────────
// Set programcode on every blank enrolment whose course belongs to this qual.
if ($action === 'bulk_apply' && $qualbuilderid > 0 && confirm_sesskey()) {
    $qb = $DB->get_record(
        'local_rtocompliance_qualbuilder',
        ['id' => $qualbuilderid],
        'id, qualificationcode, qualificationname',
        MUST_EXIST
    );

    $qualcode = trim((string)$qb->qualificationcode);
    if ($qualcode === '') {
        redirect(
            new moodle_url('/local/rtocompliance/repair_programcodes.php'),
            get_string('repair_programcodes_no_qualcode', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Collect all course IDs linked to this qual (primary + variant/archive).
    $courseids = $DB->get_fieldset_sql(
        "SELECT DISTINCT qu.courseid
           FROM {local_rtocompliance_qualunits} qu
          WHERE qu.qualbuilderid = :qbid
            AND qu.courseid IS NOT NULL
            AND qu.courseid > 0
         UNION
         SELECT DISTINCT quc.courseid
           FROM {local_rtocompliance_qualunit_courses} quc
           JOIN {local_rtocompliance_qualunits} qu2 ON qu2.id = quc.qualunitid
          WHERE qu2.qualbuilderid = :qbid2
            AND quc.courseid IS NOT NULL
            AND quc.courseid > 0",
        ['qbid' => $qualbuilderid, 'qbid2' => $qualbuilderid]
    );

    if (empty($courseids)) {
        redirect(
            new moodle_url('/local/rtocompliance/repair_programcodes.php'),
            get_string(
                'repair_programcodes_no_courses',
                'local_rtocompliance',
                s($qb->qualificationcode)
            ),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // Update all blank enrolments for those courses.
    [$insql, $inparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cid');
    $inparams['qcode'] = $qualcode;
    $updated = 0;

    // Chunk the course IDs to avoid hitting DB IN() limits on large sites.
    $chunks = array_chunk($courseids, 200);
    foreach ($chunks as $chunk) {
        [$chunksql, $chunkparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'chk');
        // Count before (for this chunk).
        $chunkcount = (int)$DB->count_records_sql(
            "SELECT COUNT(*)
               FROM {local_rtocompliance_enrolments}
              WHERE courseid $chunksql
                AND (programcode IS NULL OR programcode = '')
                AND (vetflag IS NULL OR vetflag != 'N')",
            $chunkparams
        );
        if ($chunkcount === 0) {
            continue;
        }
        // Update.
        $DB->execute(
            "UPDATE {local_rtocompliance_enrolments}
                SET programcode   = :qcode,
                    timemodified  = :tmod
              WHERE courseid $chunksql
                AND (programcode IS NULL OR programcode = '')
                AND (vetflag IS NULL OR vetflag != 'N')",
            array_merge(['qcode' => $qualcode, 'tmod' => time()], $chunkparams)
        );
        $updated += $chunkcount;
    }

    // Log the repair action.
    $log = new stdClass();
    $log->action      = 'repair_programcodes';
    $log->component   = 'enrolments';
    $log->itemid      = $qualbuilderid;
    $log->userid      = $USER->id;
    $log->targetuserid = null;
    $log->details     = json_encode(
        [
            'qualbuilderid'    => $qualbuilderid,
            'qualificationcode' => $qualcode,
            'rows_updated'     => $updated,
        ]
    );
    $log->ipaddress   = getremoteaddr();
    $log->timecreated = time();
    $DB->insert_record('local_rtocompliance_log', $log);

    $msg = get_string(
        'repair_programcodes_applied',
        'local_rtocompliance',
        [
            'count'    => $updated,
            'qualcode' => s($qualcode),
            'qualname' => s($qb->qualificationname),
        ]
    );
    redirect(
        new moodle_url('/local/rtocompliance/repair_programcodes.php'),
        $msg,
        null,
        $updated > 0
            ? \core\output\notification::NOTIFY_SUCCESS
            : \core\output\notification::NOTIFY_WARNING
    );
}

// ── PAGE RENDER ──────────────────────────────────────────────────────────────

$PAGE->set_title(get_string('repair_programcodes_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('repair_programcodes_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

$navheader = local_rtocompliance_render_nav_header(
    get_string('repair_programcodes_title', 'local_rtocompliance'),
    get_string('student_records', 'local_rtocompliance'),
    (new moodle_url('/local/rtocompliance/students.php'))->out(false)
);

echo $OUTPUT->header();
echo $navheader;

// ── Query: which quals have blank enrolments? ────────────────────────────────
// For each active/draft qualbuilder record, count enrolments that are:
// (a) linked to a course in that qual (primary or variant/archive)
// (b) missing a programcode
// (c) AVETMISS-reportable (vetflag != 'N')
$rows = $DB->get_records_sql(
    "SELECT qb.id,
            qb.qualificationcode,
            qb.qualificationname,
            qb.status,
            COUNT(DISTINCT e.id) AS blankcount
       FROM {local_rtocompliance_qualbuilder} qb
       JOIN {local_rtocompliance_qualunits} qu  ON qu.qualbuilderid = qb.id
       JOIN {local_rtocompliance_enrolments} e
            ON (e.courseid = qu.courseid
                OR e.courseid IN (
                    SELECT quc.courseid
                      FROM {local_rtocompliance_qualunit_courses} quc
                     WHERE quc.qualunitid = qu.id
                )
               )
      WHERE qb.status != 'superseded'
        AND qu.courseid IS NOT NULL
        AND qu.courseid > 0
        AND (e.programcode IS NULL OR e.programcode = '')
        AND (e.vetflag IS NULL OR e.vetflag != 'N')
      GROUP BY qb.id, qb.qualificationcode, qb.qualificationname, qb.status
      HAVING COUNT(DISTINCT e.id) > 0
      ORDER BY blankcount DESC, qb.qualificationcode ASC"
);

$tpl = ['clean' => empty($rows), 'rows' => []];
if (!empty($rows)) {
    $totalblank = array_sum(array_column((array)$rows, 'blankcount'));
    $tpl['summary'] = get_string('dpr_summary', 'local_rtocompliance', (object) [
        'quals' => count($rows),
        'rows' => $totalblank,
    ]);
    foreach ($rows as $row) {
        $tpl['rows'][] = [
            'code'     => $row->qualificationcode,
            'name'     => $row->qualificationname,
            'isdraft'  => $row->status === 'draft',
            'count'    => number_format($row->blankcount),
            'applyurl' => (new moodle_url(
                '/local/rtocompliance/repair_programcodes.php',
                [
                    'action'        => 'bulk_apply',
                    'qualbuilderid' => $row->id,
                    'sesskey'       => sesskey(),
                ]
            ))->out(false),
            'confirm'  => get_string(
                'repair_programcodes_confirm',
                'local_rtocompliance',
                [
                    'count'    => $row->blankcount,
                    'qualcode' => $row->qualificationcode,
                ]
            ),
        ];
    }
}

echo $OUTPUT->render_from_template('local_rtocompliance/repair_programcodes_page', $tpl);
echo $OUTPUT->footer();
