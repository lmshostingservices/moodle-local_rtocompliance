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
 * Moodle Course Map — admin page.
 *
 * The single source of truth that maps every Moodle course to an AVETMISS
 * qualification code + unit code.  All completion detection and certificate
 * generation paths read from this table; no runtime regex or category-tree
 * walking occurs after the initial seed.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir  . '/adminlib.php');   // COURSE-MAP-ADMINLIB-FIX: admin_externalpage_setup() requires this; without it PHP throws "Call to undefined function" when navigating to course_map.php directly.
require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

require_login();
require_capability('moodle/site:config', context_system::instance());
admin_externalpage_setup('local_rtocompliance_course_map');

$action  = optional_param('action', '', PARAM_ALPHA);
$mapid   = optional_param('mapid', 0, PARAM_INT);
$filterq = optional_param('filterq', '', PARAM_ALPHANUMEXT);

$PAGE->set_url('/local/rtocompliance/course_map.php');
$PAGE->set_title(get_string('dcm_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('dcm_heading', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

$tableexists = $DB->get_manager()->table_exists('local_rtocompliance_course_map');

// ── POST ACTIONS ──────────────────────────────────────────────────────────────

$seedresult = null;
if ($action === 'seed' && confirm_sesskey()) {
    $seedqual   = optional_param('seedqual', '', PARAM_ALPHANUMEXT);
    $seedresult = local_rtocompliance_seed_course_map($seedqual);
    redirect(
        new moodle_url(
            '/local/rtocompliance/course_map.php',
            [
                'seeded'    => 1,
                'inserted'  => $seedresult['inserted'],
                'skipped'   => $seedresult['skipped'],
                'nscanned'  => count($seedresult['quals_scanned']),
            ]
        )
    );
}

if ($action === 'delete' && confirm_sesskey() && $mapid > 0 && $tableexists) {
    $DB->delete_records('local_rtocompliance_course_map', ['id' => $mapid]);
    redirect(new moodle_url('/local/rtocompliance/course_map.php', ['filterq' => $filterq]));
}

if ($action === 'confirm' && confirm_sesskey() && $mapid > 0 && $tableexists) {
    $DB->set_field('local_rtocompliance_course_map', 'confirmed', 1, ['id' => $mapid]);
    $DB->set_field('local_rtocompliance_course_map', 'timemodified', time(), ['id' => $mapid]);
    redirect(new moodle_url('/local/rtocompliance/course_map.php', ['filterq' => $filterq]));
}

if ($action === 'add' && confirm_sesskey() && $tableexists) {
    $newcourseid = optional_param('newcourseid', 0, PARAM_INT);
    $newqualcode = optional_param('newqualcode', '', PARAM_ALPHANUMEXT);
    $newunitcode = optional_param('newunitcode', '', PARAM_ALPHANUMEXT);
    if ($newcourseid > 0 && !empty($newqualcode) && !empty($newunitcode)) {
        // Validate the course actually exists in Moodle before inserting.
        if (!$DB->record_exists('course', ['id' => $newcourseid])) {
            \core\notification::error(get_string('dcm_err_nocourse', 'local_rtocompliance', $newcourseid));
        } else if ($DB->record_exists('local_rtocompliance_course_map', ['courseid' => $newcourseid])) {
            // Duplicate: show a friendly message instead of a silent no-op or DB exception.
            \core\notification::warning(get_string('dcm_err_duplicate', 'local_rtocompliance', $newcourseid));
        } else {
            try {
                $course           = $DB->get_record('course', ['id' => $newcourseid], 'category');
                $row              = new stdClass();
                $row->courseid    = $newcourseid;
                $row->categoryid  = $course ? (int)$course->category : 0;
                $row->qualcode    = strtoupper(trim($newqualcode));
                $row->unitcode    = strtoupper(trim($newunitcode));
                $row->source      = 'manual';
                $row->confirmed   = 1;
                $row->timecreated  = time();
                $row->timemodified = time();
                $row->usermodified = (int)$USER->id;
                $DB->insert_record('local_rtocompliance_course_map', $row);
                \core\notification::success(get_string('dcm_added', 'local_rtocompliance', (object) [
                    'courseid' => $newcourseid,
                    'qualcode' => strtoupper(trim($newqualcode)),
                    'unitcode' => strtoupper(trim($newunitcode)),
                ]));
            } catch (\dml_exception $e) {
                // Concurrent add raced us to the unique key.
                \core\notification::warning(get_string('dcm_err_race', 'local_rtocompliance', $newcourseid));
            }
        }
    }
    redirect(new moodle_url('/local/rtocompliance/course_map.php', ['filterq' => $newqualcode]));
}

// ── RENDER ────────────────────────────────────────────────────────────────────
echo $OUTPUT->header();
// Version 5.9.404: render the plugin's left-hand sidebar (this page was missing it).
echo local_rtocompliance_render_nav_header(get_string('dcm_title', 'local_rtocompliance'));
echo local_rtocompliance_page_banner(get_string('dcm_title', 'local_rtocompliance'));

$tpl = [
    'seeded'   => '',
    'notable'  => !$tableexists,
    'filterq'  => $filterq,
    'filtered' => !empty($filterq),
    'sesskey'  => sesskey(),
];

// Seed result flash.
$seededflash = optional_param('seeded', 0, PARAM_INT);
if ($seededflash) {
    $tpl['seeded'] = get_string('dcm_seeded', 'local_rtocompliance', (object) [
        'inserted' => optional_param('inserted', 0, PARAM_INT),
        'skipped'  => optional_param('skipped', 0, PARAM_INT),
        'scanned'  => optional_param('nscanned', 0, PARAM_INT),
    ]);
}

if (!$tableexists) {
    echo $OUTPUT->render_from_template('local_rtocompliance/course_map_page', $tpl);
    echo $OUTPUT->footer();
    exit;
}

// Stats.
$total     = $DB->count_records('local_rtocompliance_course_map');
$confirmed = $DB->count_records('local_rtocompliance_course_map', ['confirmed' => 1]);
$nauto     = $DB->count_records('local_rtocompliance_course_map', ['source'    => 'auto']);
$nqb       = $DB->count_records('local_rtocompliance_course_map', ['source'    => 'qb']);
$nmanual   = $DB->count_records('local_rtocompliance_course_map', ['source'    => 'manual']);
$nunconf   = $total - $confirmed;

$tpl += [
    'seedurl'        => (new moodle_url('/local/rtocompliance/course_map.php', ['action' => 'seed', 'sesskey' => sesskey()]))->out(false),
    'clearurl'       => (new moodle_url('/local/rtocompliance/course_map.php'))->out(false),
    'total'          => $total,
    'confirmed'      => $confirmed,
    'unconfirmed'    => $nunconf,
    'hasunconfirmed' => $nunconf > 0,
    'qb'             => $nqb,
    'auto'           => $nauto,
    'manual'         => $nmanual,
];

// ── MAPPING TABLE ─────────────────────────────────────────────────────────────
$filterwhere  = '';
$filterparams = [];
if (!empty($filterq)) {
    $filterwhere        = ' WHERE cm.qualcode = :fq';
    $filterparams['fq'] = strtoupper(trim($filterq));
}

$maps = $DB->get_records_sql(
    "SELECT cm.id, cm.courseid, cm.qualcode, cm.unitcode, cm.source, cm.confirmed,
            c.fullname AS coursename
       FROM {local_rtocompliance_course_map} cm
       LEFT JOIN {course} c ON c.id = cm.courseid
      $filterwhere
      ORDER BY cm.qualcode ASC, cm.unitcode ASC, cm.courseid ASC",
    $filterparams
);

$tpl['empty'] = empty($maps);
$tpl['maps'] = [];
foreach ($maps as $m) {
    $known = in_array($m->source, ['qb', 'auto', 'manual'], true);
    $tpl['maps'][] = [
        'qualcode'   => $m->qualcode,
        'unitcode'   => $m->unitcode,
        'hascourse'  => !empty($m->coursename),
        'coursename' => (string) $m->coursename,
        'courseurl'  => (new moodle_url('/course/view.php', ['id' => $m->courseid]))->out(false),
        'courseid'   => (int)$m->courseid,
        'isqb'       => $m->source === 'qb',
        'isauto'     => $m->source === 'auto',
        'ismanual'   => $m->source === 'manual',
        'isother'    => !$known,
        'source'     => (string) $m->source,
        'confirmed'  => !empty($m->confirmed),
        'confirmurl' => (new moodle_url(
            '/local/rtocompliance/course_map.php',
            [
                'action' => 'confirm', 'mapid' => $m->id, 'sesskey' => sesskey(), 'filterq' => $filterq,
            ]
        ))->out(false),
        'deleteurl'  => (new moodle_url(
            '/local/rtocompliance/course_map.php',
            [
                'action' => 'delete', 'mapid' => $m->id, 'sesskey' => sesskey(), 'filterq' => $filterq,
            ]
        ))->out(false),
    ];
}

echo $OUTPUT->render_from_template('local_rtocompliance/course_map_page', $tpl);
echo $OUTPUT->footer();
