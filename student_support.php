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
        echo json_encode(['ok' => false, 'error' => 'invalid state']);
    }
    exit;
}
$rtocsupportstate = get_config('local_rtocompliance', 'support_state');
if ($rtocsupportstate === false || $rtocsupportstate === null || $rtocsupportstate === '') {
    $rtocsupportstate = '{}';
}

$PAGE->set_url('/local/rtocompliance/student_support.php');
$PAGE->set_title('Student Support');
$PAGE->set_heading('Student Support');

$PAGE->add_body_class("path-local-rtocompliance");

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header('Student Support', null, null, 'student_support');

echo html_writer::start_div('compliance-container');

echo html_writer::start_div('compliance-header');
echo html_writer::tag('h2', 'Student Support System (Standards 2.3 – 2.6)');
echo html_writer::end_div();

// Intro card.
echo html_writer::start_div('info-card');
echo html_writer::tag('h4', 'Standards 2.3 to 2.6 — Training Support, Reasonable Adjustments, Diversity & Wellbeing');
echo html_writer::tag(
    'p',
    '
    This page is the organisation-level Student Support system. Selections made here form part of the
    RTO\'s standing evidence — the underlying lists are visible to prospective and current students and
    are the source of the support, adjustments, policy and wellbeing options offered to learners.
    Per-student support records are entered through the <strong>Trainer Input</strong> page and saved
    against individual student profiles.
'
);
echo html_writer::end_div();

// Compliance dashboard at top.
echo html_writer::start_div('info-card', ['style' => 'margin-top:1.5rem;background:#f0fdf4;border:1px solid #bbf7d0;']);
echo html_writer::tag('h4', 'Live Compliance Dashboard', ['style' => 'margin:0 0 0.75rem;color:#166534;']);
echo html_writer::div('Loading…', '', [
    'id' => 'rtoSupportDashboard',
    'style' => 'font-size:0.95rem;line-height:1.7;',
    'data-state' => $rtocsupportstate,
]);
echo html_writer::end_div();

// Cards grid.
echo html_writer::start_div('', ['style' => 'display:grid;grid-template-columns:repeat(auto-fit,minmax(360px,1fr));gap:1.25rem;margin-top:1.5rem;']);

// Standard 2.3 — Training Support Services.
echo html_writer::start_div('info-card', ['style' => 'margin:0;']);
echo html_writer::tag('h4', 'Training Support Services (Standard 2.3)');
echo html_writer::tag('p', 'Tick the support services this RTO offers. Selections persist locally and feed the dashboard.', ['style' => 'font-size:0.88rem;color:#6b7280;margin:0 0 0.75rem;']);
echo html_writer::div('', '', ['id' => 'rtoSupportServices']);
echo html_writer::end_div();

// Standard 2.4 — Reasonable Adjustments.
echo html_writer::start_div('info-card', ['style' => 'margin:0;']);
echo html_writer::tag('h4', 'Reasonable Adjustments (Standard 2.4)');
echo html_writer::tag('p', 'Select the standing list of reasonable adjustments available. Per-student application is recorded via Trainer Input.', ['style' => 'font-size:0.88rem;color:#6b7280;margin:0 0 0.75rem;']);
echo html_writer::div('', '', ['id' => 'rtoAdjustmentsList']);
echo html_writer::end_div();

// Standard 2.5 policies are managed via the Diversity and Inclusion Policies card
// on the Marketing Information (Standard 2.1) page which links to the RTO website.

// Standard 2.6 — Wellbeing Support.
echo html_writer::start_div('info-card', ['style' => 'margin:0;']);
echo html_writer::tag('h4', 'Wellbeing Support (Standard 2.6)');
echo html_writer::tag('p', 'Tick the wellbeing supports the RTO provides. Per-student wellbeing records are entered via Trainer Input.', ['style' => 'font-size:0.88rem;color:#6b7280;margin:0 0 0.75rem;']);
echo html_writer::div('', '', ['id' => 'rtoWellbeingSupport']);
echo html_writer::end_div();

echo html_writer::end_div(); // Grid

// Related pages.
echo html_writer::start_div('', ['style' => 'margin-top:2rem;padding:1.5rem;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;']);
echo html_writer::tag('h4', 'Related pages', ['style' => 'margin:0 0 0.75rem;color:#0369a1;']);
echo '<div style="display:flex;flex-wrap:wrap;gap:0.75rem;">';
echo '<a href="' . (new moodle_url('/local/rtocompliance/students.php'))->out() . '" class="btn btn-outline-primary btn-sm">Student Records</a>';
echo '<a href="' . (new moodle_url('/local/rtocompliance/student_support_input.php'))->out() . '" class="btn btn-outline-primary btn-sm">Trainer Input</a>';
echo '</div>';
echo html_writer::end_div();

echo html_writer::end_div(); // compliance-container

// Standard 2.3-2.6 checklists: state is loaded from the server (data-state on the dashboard)
// and saved back to this page, so it is shared and auditable.
$PAGE->requires->js_call_amd(
    'local_rtocompliance/student_support',
    'init',
    [(new moodle_url('/local/rtocompliance/student_support.php'))->out(false)]
);
echo $OUTPUT->footer();
