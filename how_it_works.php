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
 * RTO Compliance plugin — how_it_works.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * HOW IT WORKS (v5.9.399)
 *
 * A plain-language, high-level explainer of the whole RTO Compliance system for
 * someone who has never seen it before. No jargon. This is the first thing a new
 * user should read.
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_howitworks');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/rtocompliance/how_it_works.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('howitworks_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('howitworks_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

echo $OUTPUT->header();
// Render the plugin's own left sidebar + breadcrumb, consistent with every
// other RTO Compliance page.
echo local_rtocompliance_render_nav_header(get_string('howitworks_title', 'local_rtocompliance'));

// Page links used inside the help text.
$links = (object) [
    'qbuilder' => (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(),
    'coursemap' => (new moodle_url('/local/rtocompliance/course_map.php'))->out(),
    'results' => (new moodle_url('/local/rtocompliance/qualbuilder_results.php'))->out(),
    'dataimport' => (new moodle_url('/local/rtocompliance/data_import.php'))->out(),
    'health' => (new moodle_url('/local/rtocompliance/compliance_health.php'))->out(),
    'natvalidate' => (new moodle_url('/local/rtocompliance/nat_validate.php'))->out(),
    'mycerts' => (new moodle_url('/local/rtocompliance/mycerts.php'))->out(),
    'asqamap' => (new moodle_url('/local/rtocompliance/asqa_standards_map.php'))->out(),
    'students' => (new moodle_url('/local/rtocompliance/students.php'))->out(),
    'qualcerthub' => (new moodle_url('/local/rtocompliance/qual_cert_hub.php'))->out(),
    'soaissue' => (new moodle_url('/local/rtocompliance/soa_issue.php'))->out(),
    'natexport' => (new moodle_url('/local/rtocompliance/natexport.php'))->out(),
    'rpl' => (new moodle_url('/local/rtocompliance/rpl.php'))->out(),
    'nominalhours' => (new moodle_url('/local/rtocompliance/nominalhours_import.php'))->out(),
];
$steps = [];
for ($i = 1; $i <= 5; $i++) {
    $steps[] = get_string('hhiw_do' . $i, 'local_rtocompliance', $links);
}
$questions = [];
for ($i = 1; $i <= 13; $i++) {
    $questions[] = [
        'q' => get_string('hhiw_q' . $i, 'local_rtocompliance'),
        'a' => get_string('hhiw_a' . $i, 'local_rtocompliance', $links),
    ];
}

echo $OUTPUT->render_from_template('local_rtocompliance/help_howitworks', [
    'faqurl' => (new moodle_url('/local/rtocompliance/faq.php'))->out(false),
    'steps' => $steps,
    'questions' => $questions,
]);

echo $OUTPUT->footer();
