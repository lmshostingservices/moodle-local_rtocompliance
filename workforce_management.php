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
 * RTO Compliance plugin — workforce_management.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_workforce_management');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_url('/local/rtocompliance/workforce_management.php');
$PAGE->set_title(get_string('gwf_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('gwf_title', 'local_rtocompliance'));

$PAGE->add_body_class("path-local-rtocompliance");
$PAGE->requires->js_call_amd('local_rtocompliance/workforce_management', 'init');

$related = [];
foreach (
    ['trainers' => 'trainers', 'supervision' => 'supervision', 'thirdparty' => 'thirdparty',
        'qualbuilder' => 'qualbuilder', 'tas' => 'tas'] as $key => $page
) {
    $related[] = [
        'url' => (new moodle_url('/local/rtocompliance/' . $page . '.php'))->out(false),
        'label' => get_string('gwf_rel_' . $key, 'local_rtocompliance'),
        'tooltip' => get_string('gwf_rel_' . $key . '_t', 'local_rtocompliance'),
    ];
}
$doclist = [];
for ($i = 1; $i <= 6; $i++) {
    $doclist[] = get_string('gwf_doc_' . $i, 'local_rtocompliance');
}
// Example unit map: unit codes and sample trainer names (one unit per line).
$gap = get_string('gwf_unitmap_gap', 'local_rtocompliance');
$unitmapplaceholder = implode("\n", [
    'BSBCRT511 | Sarah Jones',
    'BSBOPS501 | Sarah Jones',
    'BSBSUS511 | Daniel Smith',
    'BSBPEF502 | ' . $gap,
    'BSBTWK502 | Daniel Smith',
]);

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('gwf_title', 'local_rtocompliance'), null, null, 'workforce_management');
echo $OUTPUT->render_from_template('local_rtocompliance/workforce_management', [
    'doclist' => $doclist,
    'unitmapplaceholder' => $unitmapplaceholder,
    'related' => $related,
]);
echo $OUTPUT->footer();
