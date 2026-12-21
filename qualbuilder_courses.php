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
 * RTO Compliance plugin — qualbuilder_courses.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\audit_logger;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHANUMEXT); // PARAM_ALPHA stripped underscores, so add_archive / remove_archive never matched.

admin_externalpage_setup('local_rtocompliance_qualbuilder');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$context = context_system::instance();

$product = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $id], '*', MUST_EXIST);
$units = $DB->get_records('local_rtocompliance_qualunits', ['qualbuilderid' => $id], 'unittype ASC, sequenceorder ASC');

$PAGE->set_url(new moodle_url('/local/rtocompliance/qualbuilder_courses.php', ['id' => $id]));
$PAGE->set_title(get_string('link_courses', 'local_rtocompliance'));
$PAGE->set_heading(get_string('link_courses', 'local_rtocompliance') . ': ' . $product->qualificationcode);

$PAGE->navbar->add(get_string('pluginname', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/index.php'));
$PAGE->navbar->add(get_string('qualbuilder', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/qualbuilder.php'));
$PAGE->navbar->add($product->qualificationcode, new moodle_url('/local/rtocompliance/qualbuilder_edit.php', ['id' => $id]));
$PAGE->navbar->add(get_string('link_courses', 'local_rtocompliance'));


if ($action === 'autodetect') {
    require_sesskey();
    $linked = 0;
    foreach ($units as $unit) {
        if (!empty($unit->courseid)) {
            continue;
        }

        $sql = "SELECT c.id FROM {course} c
                JOIN {local_rtocompliance_courses} lrc ON lrc.courseid = c.id
                WHERE (c.shortname LIKE :code1 OR c.shortname LIKE :code2 OR lrc.qualificationcode LIKE :code3)
                LIMIT 1";

        $course = $DB->get_record_sql(
            $sql,
            [
                'code1' => $unit->unitcode . '%',
                'code2' => '%' . $unit->unitcode . '%',
                'code3' => '%' . $unit->unitcode . '%',
            ]
        );

        if (!$course && $product->categoryid) {
            $course = $DB->get_record_sql(
                "SELECT c.id FROM {course} c 
                 WHERE c.category = :catid AND (c.shortname LIKE :code1 OR c.shortname LIKE :code2)
                 LIMIT 1",
                ['catid' => $product->categoryid, 'code1' => $unit->unitcode . '%', 'code2' => '%' . $unit->unitcode . '%']
            );
        }

        if ($course) {
            $DB->set_field('local_rtocompliance_qualunits', 'courseid', $course->id, ['id' => $unit->id]);
            $linked++;
        }
    }

    if ($linked > 0) {
        audit_logger::log_update(
            'qualbuilder',
            $id,
            "Auto-detect linked $linked courses",
            null,
            ['linked_count' => $linked]
        );
    }

    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder_courses.php', ['id' => $id]),
        get_string('autodetect_complete', 'local_rtocompliance', $linked),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save') {
    require_sesskey();

    $courselinks = optional_param_array('courseid', [], PARAM_INT);
    $updated = 0;

    foreach ($courselinks as $unitid => $courseid) {
        $unit = $DB->get_record('local_rtocompliance_qualunits', ['id' => $unitid, 'qualbuilderid' => $id]);
        if ($unit) {
            $newcourseid = $courseid > 0 ? $courseid : null;
            if ($unit->courseid !== $newcourseid) {
                $DB->set_field('local_rtocompliance_qualunits', 'courseid', $newcourseid, ['id' => $unitid]);
                $DB->set_field('local_rtocompliance_qualunits', 'timemodified', time(), ['id' => $unitid]);
                $updated++;
            }
        }
    }

    if ($updated > 0) {
        $DB->set_field('local_rtocompliance_qualbuilder', 'validationpassed', 0, ['id' => $id]);
        $DB->set_field('local_rtocompliance_qualbuilder', 'timemodified', time(), ['id' => $id]);

        audit_logger::log_update(
            'qualbuilder',
            $id,
            "Course links updated: $updated units",
            null,
            ['updated_count' => $updated]
        );
    }

    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder_courses.php', ['id' => $id]),
        get_string('links_saved', 'local_rtocompliance', $updated),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ─── Add archive course link ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add_archive') {
    require_sesskey();
    $unitid          = required_param('unitid', PARAM_INT);
    $archivecourseid = required_param('archivecourseid', PARAM_INT);
    $semesterlabel   = optional_param('semester_label', '', PARAM_TEXT);

    $unit = $DB->get_record('local_rtocompliance_qualunits', ['id' => $unitid, 'qualbuilderid' => $id], '*', MUST_EXIST);

    $added = false;
    if ($archivecourseid > 0 && $DB->get_manager()->table_exists('local_rtocompliance_qualunit_courses')) {
        if (!$DB->record_exists('local_rtocompliance_qualunit_courses', ['qualunitid' => $unitid, 'courseid' => $archivecourseid])) {
            $DB->insert_record(
                'local_rtocompliance_qualunit_courses',
                (object)[
                    'qualunitid'     => $unitid,
                    'courseid'       => $archivecourseid,
                    'semester_label' => substr(trim($semesterlabel), 0, 100),
                    'is_archive'     => 1,
                    'timecreated'    => time(),
                ]
            );
            audit_logger::log_update('qualbuilder', $id, "Archive course linked: unit={$unitid} course={$archivecourseid} label={$semesterlabel}", null, ['unitid' => $unitid, 'courseid' => $archivecourseid]);
            $added = true;
        }
    }
    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder_courses.php', ['id' => $id]),
        get_string($added ? 'dqb_c_archive_linked' : 'dqb_c_archive_invalid', 'local_rtocompliance'),
        null,
        $added ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

// ─── Remove archive course link ───────────────────────────────────────────────
if ($action === 'remove_archive' && confirm_sesskey()) {
    $archiveid = required_param('archiveid', PARAM_INT);

    if ($DB->get_manager()->table_exists('local_rtocompliance_qualunit_courses')) {
        $rec = $DB->get_record_sql(
            "SELECT quc.id FROM {local_rtocompliance_qualunit_courses} quc
               JOIN {local_rtocompliance_qualunits} qu ON qu.id = quc.qualunitid
              WHERE quc.id = :archiveid AND qu.qualbuilderid = :qbid",
            ['archiveid' => $archiveid, 'qbid' => $id]
        );
        if ($rec) {
            $DB->delete_records('local_rtocompliance_qualunit_courses', ['id' => $archiveid]);
            audit_logger::log_update('qualbuilder', $id, "Archive course unlinked: record={$archiveid}", null, ['archiveid' => $archiveid]);
        }
    }
    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder_courses.php', ['id' => $id]),
        get_string('dqb_c_archive_removed', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('link_courses', 'local_rtocompliance'),
    get_string('qualificationbuilder', 'local_rtocompliance'),
    '/local/rtocompliance/qualbuilder.php',
    'qualbuilder'
);

$tpl = [
    // FIX: sesskey must be embedded in the autodetect URL so require_sesskey()
    // above can validate the request and prevent CSRF.
    'autodetecturl' => (new moodle_url(
        '/local/rtocompliance/qualbuilder_courses.php',
        [
            'id'      => $id,
            'action'  => 'autodetect',
            'sesskey' => sesskey(),
        ]
    ))->out(false),
    'editurl'       => (new moodle_url('/local/rtocompliance/qualbuilder_edit.php', ['id' => $id]))->out(false),
    'saveurl'       => (new moodle_url('/local/rtocompliance/qualbuilder_courses.php', ['id' => $id, 'action' => 'save']))->out(false),
    'sesskey'       => sesskey(),
    'catname'       => '',
    'nocategory'    => empty($product->categoryid),
    'units'         => [],
    'hasarchive'    => false,
];

// Category context notice / warning.
if (!empty($product->categoryid)) {
    $catname = $DB->get_field('course_categories', 'name', ['id' => $product->categoryid]);
    if ($catname) {
        $tpl['catname'] = $catname;
    }
}

$linkedcount = 0;
foreach ($units as $unit) {
    if (!empty($unit->courseid)) {
        $linkedcount++;
    }
}

$totalcount = count($units);
$tpl['progressclass'] = $linkedcount === $totalcount ? 'text-success' : ($linkedcount > 0 ? 'text-warning' : 'text-danger');
$tpl['linkedlabel'] = get_string('dqb_c_linked_count', 'local_rtocompliance', (object) [
    'linked' => $linkedcount,
    'total' => $totalcount,
]);

if ($product->categoryid) {
    $courses = $DB->get_records_sql(
        "SELECT c.id, c.shortname, c.fullname 
         FROM {course} c 
         WHERE c.category = :categoryid 
         ORDER BY c.sortorder ASC",
        ['categoryid' => $product->categoryid]
    );
} else {
    $courses = $DB->get_records_sql(
        "SELECT c.id, c.shortname, c.fullname 
         FROM {course} c 
         WHERE c.id > 1 
         ORDER BY c.fullname ASC 
         LIMIT 500"
    );
}

$courseoptions = [0 => '-- ' . get_string('not_linked', 'local_rtocompliance') . ' --'];
foreach ($courses as $course) {
    $courseoptions[$course->id] = $course->shortname . ' - ' . substr($course->fullname, 0, 50) . (strlen($course->fullname) > 50 ? '...' : '');
}

$typebadges = [
    'core' => 'badge-primary',
    'elective' => 'badge-info',
    'imported' => 'badge-secondary',
];
$typelabels = [
    'core' => get_string('unit_type_core', 'local_rtocompliance'),
    'elective' => get_string('unit_type_elective', 'local_rtocompliance'),
    'imported' => get_string('unit_type_imported', 'local_rtocompliance'),
];
foreach ($units as $unit) {
    $current = (int) ($unit->courseid ?: 0);
    $options = [];
    foreach ($courseoptions as $value => $label) {
        $options[] = ['value' => $value, 'label' => $label, 'selected' => (int) $value === $current];
    }
    $tpl['units'][] = [
        'typeclass'  => $typebadges[$unit->unittype] ?? 'badge-secondary',
        'typelabel'  => $typelabels[$unit->unittype] ?? ucfirst((string) $unit->unittype),
        'unitcode'   => $unit->unitcode,
        'unitname'   => $unit->unitname,
        'selectid'   => 'menucourseid' . $unit->id,
        'selectname' => 'courseid[' . $unit->id . ']',
        'options'    => $options,
    ];
}

// ─── Archive Courses section ──────────────────────────────────────────────────
// Only shown when the junction table exists (i.e. after the v5.2.37 DB upgrade).
if ($DB->get_manager()->table_exists('local_rtocompliance_qualunit_courses')) {
    $tpl['hasarchive'] = true;
    // Fetch all archive links for units in this qual, keyed by qualunitid.
    $archivelinks = [];
    $unitids = array_keys((array) $units);
    if (!empty($unitids)) {
        [$insql, $inparams] = $DB->get_in_or_equal($unitids, SQL_PARAMS_NAMED, 'uid');
        $rawlinks = $DB->get_records_sql(
            "SELECT quc.id, quc.qualunitid, quc.courseid, quc.semester_label,
                    c.fullname AS coursefullname, c.shortname AS courseshortname
               FROM {local_rtocompliance_qualunit_courses} quc
               JOIN {course} c ON c.id = quc.courseid
              WHERE quc.qualunitid $insql
              ORDER BY quc.qualunitid ASC, quc.timecreated ASC",
            $inparams
        );
        foreach ($rawlinks as $link) {
            $archivelinks[$link->qualunitid][] = $link;
        }
    }

    // Build all-courses options for the add picker (same scope as primary dropdown).
    if ($product->categoryid) {
        // Include all courses in the qual category and its child categories.
        $allarchivecourses = $DB->get_records_sql(
            "SELECT c.id, c.shortname, c.fullname, cat.name AS catname
               FROM {course} c
               JOIN {course_categories} cat ON cat.id = c.category
              WHERE c.category = :catid
                 OR cat.parent = :catid2
              ORDER BY c.fullname ASC",
            ['catid' => $product->categoryid, 'catid2' => $product->categoryid]
        );
    } else {
        $allarchivecourses = $DB->get_records_sql(
            "SELECT c.id, c.shortname, c.fullname, cat.name AS catname
               FROM {course} c
               JOIN {course_categories} cat ON cat.id = c.category
              WHERE c.id > 1
              ORDER BY c.fullname ASC
              LIMIT 500"
        );
    }

    $tpl['archiveoptions'] = [];
    foreach ($allarchivecourses as $ac) {
        $tpl['archiveoptions'][] = ['value' => (int) $ac->id, 'label' => $ac->shortname . ' — ' . substr($ac->fullname, 0, 60)];
    }

    $addurl = (new moodle_url('/local/rtocompliance/qualbuilder_courses.php', ['id' => $id, 'action' => 'add_archive']))->out(false);
    $tpl['archiverows'] = [];
    foreach ($units as $unit) {
        $links = [];
        foreach ($archivelinks[$unit->id] ?? [] as $link) {
            $links[] = [
                'label'     => $link->courseshortname,
                'semester'  => (string) $link->semester_label,
                'removeurl' => (new moodle_url(
                    '/local/rtocompliance/qualbuilder_courses.php',
                    [
                        'id'        => $id,
                        'action'    => 'remove_archive',
                        'archiveid' => $link->id,
                        'sesskey'   => sesskey(),
                    ]
                ))->out(false),
            ];
        }
        $tpl['archiverows'][] = [
            'unitcode' => $unit->unitcode,
            'unitname' => $unit->unitname,
            'haslinks' => !empty($links),
            'links'    => $links,
            'addurl'   => $addurl,
            'unitid'   => (int) $unit->id,
        ];
    }
}

echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_courses_page', $tpl);
echo $OUTPUT->footer();
