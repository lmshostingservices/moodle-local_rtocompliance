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
 * RTO Compliance plugin — qualbuilder_validate.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\packagingrules_validator;
use local_rtocompliance\audit_logger;

$id = required_param('id', PARAM_INT);

admin_externalpage_setup('local_rtocompliance_qualbuilder');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$context = context_system::instance();

// Bug S fix: this page writes DB state (validationpassed/date/errors) on every page load.
// Without sesskey validation an attacker could silently overwrite validation results
// for any qualification product by tricking an admin into visiting a crafted URL.
require_sesskey();

$product = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $id], '*', MUST_EXIST);
$units = $DB->get_records('local_rtocompliance_qualunits', ['qualbuilderid' => $id, 'selected' => 1], 'unittype ASC, sequenceorder ASC');

$PAGE->set_url(new moodle_url('/local/rtocompliance/qualbuilder_validate.php', ['id' => $id]));
$PAGE->set_title(get_string('check_packaging', 'local_rtocompliance'));
$PAGE->set_heading(get_string('check_packaging', 'local_rtocompliance') . ': ' . $product->qualificationcode);

$PAGE->navbar->add(get_string('pluginname', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/index.php'));
$PAGE->navbar->add(get_string('qualbuilder', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/qualbuilder.php'));
$PAGE->navbar->add($product->qualificationcode, new moodle_url('/local/rtocompliance/qualbuilder_edit.php', ['id' => $id]));
$PAGE->navbar->add(get_string('check_packaging', 'local_rtocompliance'));


$result = packagingrules_validator::validate($product, $units);

$now = time();
$DB->set_field('local_rtocompliance_qualbuilder', 'validationpassed', $result['passed'] ? 1 : 0, ['id' => $id]);
$DB->set_field('local_rtocompliance_qualbuilder', 'validationdate', $now, ['id' => $id]);
$DB->set_field('local_rtocompliance_qualbuilder', 'validationerrors', json_encode($result['errors']), ['id' => $id]);
$DB->set_field('local_rtocompliance_qualbuilder', 'timemodified', $now, ['id' => $id]);

audit_logger::log_update(
    'qualbuilder',
    $id,
    'Packaging rules validation: ' . ($result['passed'] ? 'PASSED' : 'FAILED'),
    null,
    ['validation_passed' => $result['passed'], 'checks' => $result['checks']]
);

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('check_packaging', 'local_rtocompliance'),
    get_string('qualificationbuilder', 'local_rtocompliance'),
    '/local/rtocompliance/qualbuilder.php',
    'qualbuilder'
);

// Source notes are already shown in the banner badge / amber box, so leave them out of the
// warnings list. The validator flags them, so no matching on (translated) text is needed.
$sourcenotes = [
    get_string('dqb_pv_tga_sourced', 'local_rtocompliance'),
    get_string('dqb_pv_tga_unavailable', 'local_rtocompliance'),
];
$displaywarnings = array_values(
    array_filter(
        $result['warnings'],
        function ($w) use ($sourcenotes) {
            return !in_array($w, $sourcenotes, true);
        }
    )
);

$checks = [];
foreach ($result['checks'] as $check) {
    $checks[] = [
        'name'     => $check['name'],
        'expected' => $check['expected'],
        'actual'   => $check['actual'],
        'passed'   => !empty($check['passed']),
    ];
}

echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_validate_page', [
    'product'        => $product->qualificationcode . ' ' . $product->qualificationname,
    'passed'         => (bool) $result['passed'],
    'tgasourced'     => !empty($result['tgasource']),
    'checks'         => $checks,
    'errors'         => array_values($result['errors']),
    'haserrors'      => !empty($result['errors']),
    'warnings'       => $displaywarnings,
    'haswarnings'    => !empty($displaywarnings),
    'tgaunavailable' => !empty($result['tgaunavailable']),
    'backurl'        => (new moodle_url('/local/rtocompliance/qualbuilder_edit.php', ['id' => $id]))->out(false),
]);

echo $OUTPUT->footer();
