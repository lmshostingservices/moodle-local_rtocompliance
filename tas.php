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
 * RTO Compliance plugin — tas.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_tas');
require_login();

// Handle TAS delete action (site:config required)
$delete = optional_param('delete', 0, PARAM_INT);
if ($delete && confirm_sesskey()) {
    require_capability('moodle/site:config', context_system::instance());
    if ($DB->get_manager()->table_exists('local_rtocompliance_tas')) {
        $DB->delete_records('local_rtocompliance_tas', ['id' => $delete]);
    }
    redirect(
        new moodle_url('/local/rtocompliance/tas.php'),
        get_string('tas_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->set_title(get_string('tas', 'local_rtocompliance'));
$PAGE->set_heading(get_string('tas', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('tas', 'local_rtocompliance'), null, null, 'tas');

$tasediturl = new moodle_url('/local/rtocompliance/tas_edit.php');
$modulecolours = ['teal', 'blue', 'amber', 'green', 'rose', 'purple'];
$sections = [];
for ($num = 1; $num <= 9; $num++) {
    $sections[] = [
        'num' => $num,
        'colour' => $modulecolours[($num - 1) % count($modulecolours)],
        'url' => $tasediturl->out(false) . '#tas-section-' . $num,
        'anchorid' => $num === 7 ? 'tas-section-7' : '',
        'sectiontitle' => get_string('tasl_sec' . $num . '_title', 'local_rtocompliance'),
        'sectiondesc' => get_string('tasl_sec' . $num . '_desc', 'local_rtocompliance'),
    ];
}

$documents = [];
if ($DB->get_manager()->table_exists('local_rtocompliance_tas')) {
    $documents = $DB->get_records('local_rtocompliance_tas', null, 'timemodified DESC', '*', 0, 20);
}

$candelete = has_capability('moodle/site:config', context_system::instance());
$docrows = [];
foreach ($documents as $doc) {
    $statusclass = 'badge-success';
    $statuskey = 'tasl_status_approved_t';
    if ($doc->status == 'draft') {
        $statusclass = 'badge-warning';
        $statuskey = 'tasl_status_draft_t';
    }
    if ($doc->status == 'review') {
        $statusclass = 'badge-info';
        $statuskey = 'tasl_status_review_t';
    }

    $completeness = $doc->completeness ?? 0;
    $completenessclass = 'badge-danger';
    if ($completeness >= 80) {
        $completenessclass = 'badge-success';
    } else if ($completeness >= 50) {
        $completenessclass = 'badge-warning';
    }

    $docrows[] = [
        'qualcode' => $doc->qualificationcode,
        'qualname' => format_string($doc->qualificationname),
        'versionlabel' => get_string('tasl_version', 'local_rtocompliance', $doc->version),
        'completelabel' => get_string('tasl_percent', 'local_rtocompliance', $completeness),
        'completeclass' => $completenessclass,
        'modified' => userdate($doc->timemodified, '%d %b %Y'),
        'statuslabel' => ucfirst($doc->status),
        'statusclass' => $statusclass,
        'statustitle' => get_string($statuskey, 'local_rtocompliance'),
        'editurl' => (new moodle_url('/local/rtocompliance/tas_edit.php', ['id' => $doc->id]))->out(false),
        'exporturl' => (new moodle_url('/local/rtocompliance/tas_export.php', ['id' => $doc->id]))->out(false),
        'deleteurl' => $candelete
            ? (new moodle_url('/local/rtocompliance/tas.php', ['delete' => $doc->id, 'sesskey' => sesskey()]))->out(false)
            : '',
    ];
}

echo $OUTPUT->render_from_template('local_rtocompliance/tas', [
    'createurl' => $tasediturl->out(false),
    'sections' => $sections,
    'hasdocuments' => !empty($docrows),
    'documents' => $docrows,
    'emptyicon' => $OUTPUT->pix_icon('i/manual_item', '', 'moodle', ['class' => 'empty-state-icon']),
]);

echo $OUTPUT->footer();
