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
 * RTO Compliance plugin — qualbuilder_autocreate.php.
 *
 * Auto-Create Qualifications from the Moodle category tree. Reads the category tree
 * (parent category = qualification code + title, leaf category = unit code + name, with
 * the delivery courses underneath), previews the qualifications it can build, and — on
 * confirmation — creates the selected Qual Builder products. Writes ONLY to the plugin's
 * own qualbuilder / qualunits / qualunit_courses tables: no Moodle categories, courses,
 * accounts or enrolments are ever created or changed.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_qualbuilder');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHANUMEXT);
// Version 5.9.443: default to the Course Map — it is the already-seeded source of truth (course →
// qual → unit), whereas the category-tree walk only works when units are named sub-categories
// (this RTO delivers units as courses, so that source finds nothing).
$source = optional_param('source', 'coursemap', PARAM_ALPHA);
if (!in_array($source, ['categories', 'coursemap'], true)) {
    $source = 'coursemap';
}

$PAGE->set_url('/local/rtocompliance/qualbuilder_autocreate.php');
$PAGE->set_title(get_string('dqb_ac_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('dqb_ac_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');
$PAGE->navbar->add(
    get_string('qualbuilder', 'local_rtocompliance'),
    new moodle_url('/local/rtocompliance/qualbuilder.php')
);
$PAGE->navbar->add(get_string('dqb_ac_title', 'local_rtocompliance'));

// ── CREATE (POST) ─────────────────────────────────────────────────────────────
if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    \core_php_time_limit::raise(300);
    $codes  = optional_param_array('codes', [], PARAM_ALPHANUMEXT);
    $usetga = optional_param('usetga', 0, PARAM_INT) ? true : false;

    $summary = local_rtocompliance_autocreate_quals_from_scan($codes, $usetga, $source);

    $created = count($summary['created']);
    $units   = array_sum(
        array_map(
            function ($c) {
                    return (int)$c['unitcount'];
            },
            $summary['created']
        )
    );
    $skipped = count($summary['skipped']);
    $errors  = count($summary['errors']);

    // One string per combination, so no translated fragments are joined into a sentence.
    $msgkey = 'dqb_ac_done' . ($skipped ? '_skip' : '') . ($errors ? '_err' : '');
    $msg = get_string($msgkey, 'local_rtocompliance', (object) [
        'created' => $created,
        'units' => $units,
        'skipped' => $skipped,
        'errors' => $errors,
    ]);

    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder.php'),
        $msg,
        null,
        $errors ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── PREVIEW (GET) ─────────────────────────────────────────────────────────────
\core_php_time_limit::raise(120);
$scan = ($source === 'coursemap')
    ? local_rtocompliance_scan_coursemap_for_quals()
    : local_rtocompliance_scan_categories_for_quals();

$newquals = array_values(
    array_filter(
        $scan,
        function ($q) {
            return empty($q['exists']);
        }
    )
);
$existing = array_values(
    array_filter(
        $scan,
        function ($q) {
            return !empty($q['exists']);
        }
    )
);

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('dqb_ac_title', 'local_rtocompliance'), null, null, 'qualbuilder');
echo local_rtocompliance_page_banner(
    get_string('dqb_ac_title', 'local_rtocompliance'),
    get_string('dqb_ac_subtitle', 'local_rtocompliance')
);

// Source selector — build from the Course Map you already have, or from the category tree.
// ARCHIVE-ROUTE (v5.9.448): this tool builds ONE product per national qualification
// code — every S1/S2 archive (semester) copy of a qualification collapses into that
// single code, so they show as one row (and skip if already built). Point the admin
// at the Semester Intake Builder, which lists every semester/archive sub-category as
// its own product. This is the #1 point of confusion ("where are my archive versions?").
$tpl = [
    'caturl'       => (new moodle_url('/local/rtocompliance/qualbuilder_autocreate.php', ['source' => 'categories']))->out(false),
    'mapurl'       => (new moodle_url('/local/rtocompliance/qualbuilder_autocreate.php', ['source' => 'coursemap']))->out(false),
    'iscat'        => $source === 'categories',
    'ismap'        => $source === 'coursemap',
    'semesterurl'  => (new moodle_url('/local/rtocompliance/qualbuilder_semester.php'))->out(false),
    'coursemapurl' => (new moodle_url('/local/rtocompliance/course_map.php'))->out(false),
    'cancelurl'    => (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false),
    'sesskey'      => sesskey(),
    'source'       => $source,
    'nothing'      => empty($newquals) && empty($existing),
    'hasnew'       => !empty($newquals),
    'hasexisting'  => !empty($existing),
    'newquals'     => [],
    'existing'     => [],
];

// ── New qualifications form ───────────────────────────────────────────────────
if (!empty($newquals)) {
    $tpl['newcount'] = get_string('dqb_ac_newcount', 'local_rtocompliance', count($newquals));
    foreach ($newquals as $q) {
        $tpl['newquals'][] = [
            'code'     => $q['qualcode'],
            'name'     => $q['qualname'],
            'units'    => (int)$q['unitcount'],
            'linked'   => (int)$q['linkedcount'] . '/' . (int)$q['unitcount'],
            'linkedok' => $q['linkedcount'] >= $q['unitcount'],
            'catname'  => $q['catname'],
        ];
    }
}

// ── Already-existing qualifications (informational) ───────────────────────────
if (!empty($existing)) {
    $tpl['existingcount'] = get_string('dqb_ac_existingcount', 'local_rtocompliance', count($existing));
    foreach ($existing as $q) {
        $tpl['existing'][] = ['code' => $q['qualcode'], 'name' => $q['qualname'], 'units' => (int)$q['unitcount']];
    }
}

echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_autocreate_page', $tpl);
echo $OUTPUT->footer();
