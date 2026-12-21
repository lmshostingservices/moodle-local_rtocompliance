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
 * RTO Compliance plugin — student_support.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_student_support');
require_login();

// SUPPORT-SERVER-PERSIST (v5.9.419) — the organisation-level support/adjustment/
// wellbeing selections on this page were previously saved only in the browser
// (localStorage), so they were device-specific and invisible to an auditor on
// another machine — an ASQA Std 2.1/2.3 evidence gap. They now persist server-side
// in plugin config so the selections are shared, durable and auditable.
if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && confirm_sesskey()
        && optional_param('action', '', PARAM_ALPHANUMEXT) === 'save_support_state'
) {
    require_capability('local/rtocompliance:manage', context_system::instance());
    $state = optional_param('state', '', PARAM_ALPHANUMEXT);
    // Validate it is well-formed JSON before storing; cap size defensively.
    $decoded = json_decode((string) $state, true);
    if (is_array($decoded) && strlen((string) $state) < 65535) {
        set_config('support_state', json_encode($decoded), 'local_rtocompliance');
        echo json_encode(['ok' => true]);
    } else {
        echo json_encode(['ok' => false, 'error' => get_string('ssup_invalidstate', 'local_rtocompliance')]);
    }
    exit;
}
$rtocsupportstate = get_config('local_rtocompliance', 'support_state');
if ($rtocsupportstate === false || $rtocsupportstate === null || $rtocsupportstate === '') {
    $rtocsupportstate = '{}';
}

$PAGE->set_url('/local/rtocompliance/student_support.php');
$PAGE->set_title(get_string('ssup_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('ssup_title', 'local_rtocompliance'));

$PAGE->add_body_class("path-local-rtocompliance");

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('ssup_title', 'local_rtocompliance'), null, null, 'student_support');

// Standard 2.5 policies are managed via the Diversity and Inclusion Policies card
// on the Marketing Information (Standard 2.1) page which links to the RTO website.
echo $OUTPUT->render_from_template('local_rtocompliance/student_support', [
    'state' => $rtocsupportstate,
    'studentsurl' => (new moodle_url('/local/rtocompliance/students.php'))->out(false),
    'inputurl' => (new moodle_url('/local/rtocompliance/student_support_input.php'))->out(false),
]);

// Standard 2.3-2.6 checklists: state is loaded from the server (data-state on the dashboard)
// and saved back to this page, so it is shared and auditable.
$PAGE->requires->js_call_amd(
    'local_rtocompliance/student_support',
    'init',
    [(new moodle_url('/local/rtocompliance/student_support.php'))->out(false)]
);
echo $OUTPUT->footer();
