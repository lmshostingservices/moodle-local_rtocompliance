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
$PAGE->set_title('VET Workforce Management');
$PAGE->set_heading('VET Workforce Management');

$PAGE->add_body_class("path-local-rtocompliance");

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header('VET Workforce Management', null, null, 'workforce_management');

echo html_writer::start_div('compliance-container');

echo html_writer::start_div('compliance-header');
echo html_writer::tag('h2', 'VET Workforce Management');
echo html_writer::end_div();

echo html_writer::start_div('info-card');
echo html_writer::tag('h4', 'Standard 3.1 — VET Workforce Management');
echo html_writer::tag(
    'p',
    '
    <strong>Standard 3.1:</strong> The RTO must ensure it has sufficient trainers and assessors to deliver quality training and assessment to its students.
    This requires workforce planning, capability assessment, and maintaining appropriate staffing ratios aligned to student load and scope of registration.<br><br>
    The RTO must be able to demonstrate it has the right number of suitably qualified and experienced trainers and assessors to deliver every training product on its scope of registration.
'
);
echo html_writer::end_div();

echo html_writer::start_div('info-card', ['style' => 'margin-top:1.5rem;']);
echo html_writer::tag('h4', 'What to document here');
echo '<ul style="margin:0.5rem 0 0 1.2rem;line-height:1.8;">';
echo '<li>Current workforce summary — trainers and assessors by qualification scope</li>';
echo '<li>Student-to-trainer ratios by program</li>';
echo '<li>Workforce planning records and succession arrangements</li>';
echo '<li>Casual and sessional staff onboarding and credential verification</li>';
echo '<li>Gaps in workforce capacity and mitigation strategies</li>';
echo '<li>Third-party delivery workforce arrangements</li>';
echo '</ul>';
echo html_writer::end_div();

echo html_writer::start_div('info-card', ['style' => 'margin-top:1.5rem;']);
echo html_writer::tag('h4', 'Comprehensive Workforce Check System');
echo html_writer::tag('p', 'Enter your current workforce data to generate a trainer-load analysis and a workforce-planning summary you can use as a starting point for your own evidence. <strong>The ratios below are indicative planning figures, not ASQA-mandated ratios</strong> — ASQA does not set a single mandated ratio and instead expects each RTO to demonstrate <strong>sufficient</strong> staffing for the load it carries. Adjust the benchmarks to whatever your own TAS and workforce plan justify. This tool does not verify trainer credentials or vocational competency; that verification is done in the Trainer &amp; Assessor Register.');
echo <<<'HTML'

<div class="wfm-section">
  <h5>Step 1 — Core Workforce Inputs</h5>
  <div class="wfm-input-row">
    <div>
      <label>Number of active trainers/assessors</label>
      <input type="number" id="wfm-trainers" class="wfm-input" min="1" value="2">
    </div>
    <div>
      <label>Total enrolled students (current intake)</label>
      <input type="number" id="wfm-students" class="wfm-input" min="1" value="20">
    </div>
  </div>
  <div class="wfm-input-row">
    <div>
      <label>Primary delivery mode</label>
      <select id="wfm-mode" class="wfm-input">
        <option value="face-to-face">Face-to-Face (benchmark 1:20)</option>
        <option value="online">Online (benchmark 1:12 — higher support)</option>
        <option value="workplace">Workplace-Based (benchmark 1:15)</option>
        <option value="mixed">Mixed/Blended (benchmark 1:25)</option>
      </select>
    </div>
    <div>
      <label>FTE teaching hours per trainer per week</label>
      <input type="number" id="wfm-fte" class="wfm-input" min="1" max="40" value="20">
      <small style="color:#6b7280;">Teaching only — exclude prep, admin, meetings</small>
    </div>
  </div>
</div>

<div class="wfm-section">
  <h5>Step 2 — Assessment Load Calculator</h5>
  <div class="wfm-input-row">
    <div>
      <label>Number of qualifications/skill sets delivered</label>
      <input type="number" id="wfm-quals" class="wfm-input" min="1" value="1">
    </div>
    <div>
      <!-- BUG-WFD-FIELD FIX: renamed from "Number of hours in each assessment" to clarify
           this field is the count of assessments per qualification (not hours), matching
           the wfmRun() variable "assessPerQual". -->
      <label>Number of assessments per qualification</label>
      <input type="number" id="wfm-assess" class="wfm-input" min="1" value="5">
    </div>
  </div>
  <div class="wfm-input-row">
    <div>
      <!-- BUG-WFD-FIELD FIX: "Primary assessment type" select converted to a direct number
           input so trainers can enter their actual average marking hours per assessment
           rather than selecting from preset category approximations. -->
      <label>Number of hours in each assessment</label>
      <input type="number" id="wfm-assess-type" class="wfm-input" min="0.5" max="20" step="0.5" value="2">
    </div>
    <div>
      <label>Delivery weeks (course duration)</label>
      <input type="number" id="wfm-weeks" class="wfm-input" min="1" max="52" value="10">
      <small style="color:#6b7280;">Total teaching weeks in the delivery period (used to calculate weekly marking load)</small>
    </div>
  </div>
  <div class="wfm-input-row">
    <div>
      <label>Trainer capacity (hrs/week — all tasks)</label>
      <input type="number" id="wfm-capacity" class="wfm-input" min="1" value="30">
      <small style="color:#6b7280;">Delivery + marking + support + admin</small>
    </div>
    <div></div>
  </div>
</div>

<div class="wfm-section">
  <h5>Step 3 — Unit-to-Trainer Assignment Checker</h5>
  <p style="font-size:0.88rem;color:#6b7280;margin:0 0 0.75rem;">List the units being delivered and the assigned trainer. The system will flag any units with no trainer assigned. Enter one unit per row: <strong>UNIT CODE | Trainer Name</strong> (or leave Trainer blank to mark as a gap).</p>
  <textarea id="wfm-unit-map" class="wfm-input" rows="6" style="resize:vertical;font-family:monospace;font-size:0.88rem;" placeholder="BSBCRT511 | Sarah Jones&#10;BSBOPS501 | Sarah Jones&#10;BSBSUS511 | Daniel Smith&#10;BSBPEF502 | (no trainer assigned)&#10;BSBTWK502 | Daniel Smith"></textarea>
  <div id="wfm-mapping-output"></div>
</div>

<div id="wfm-result" class="wfm-result-card" style="background:#f9fafb;border:2px solid #e5e7eb;">
  <p style="color:#6b7280;font-style:italic;margin:0;">Complete the inputs above to run the workforce check.</p>
</div>

<div id="wfm-alerts"></div>

<div id="wfm-trainer-output" style="margin-top:1rem;"></div>

<div id="wfm-compliance-section" style="display:none;">
  <h5 style="margin:1.25rem 0 0.5rem;font-weight:700;color:#374151;">Workforce Planning Summary</h5>
  <p style="font-size:0.88rem;color:#6b7280;margin:0 0 0.5rem;">A draft summary of the figures you entered, to use as a starting point for your own workforce plan or TAS (Section 6). Review it, confirm the numbers, and verify every trainer&#39;s vocational competency in the Trainer &amp; Assessor Register before treating it as evidence.</p>
  <div id="wfm-compliance-text" class="wfm-compliance-text"></div>
</div>

HTML;
$PAGE->requires->js_call_amd('local_rtocompliance/workforce_management', 'init');
echo html_writer::end_div();

echo html_writer::start_div('', ['style' => 'margin-top:2rem;padding:1.5rem;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;']);
echo html_writer::tag('h4', 'Related pages', ['style' => 'margin:0 0 0.75rem;color:#0369a1;']);
echo '<div style="display:flex;flex-wrap:wrap;gap:0.75rem;">';
echo '<a href="' . (new moodle_url('/local/rtocompliance/trainers.php'))->out() . '" class="btn btn-outline-primary btn-sm" title="Open the Trainer and Assessor Register, where vocational competency is verified">Trainer & Assessor Register</a>';
echo '<a href="' . (new moodle_url('/local/rtocompliance/supervision.php'))->out() . '" class="btn btn-outline-primary btn-sm" title="Open the Supervision and Direction Log">Supervision Log</a>';
echo '<a href="' . (new moodle_url('/local/rtocompliance/thirdparty.php'))->out() . '" class="btn btn-outline-primary btn-sm" title="Open Third-Party Arrangements">Third-Party Arrangements</a>';
echo '<a href="' . (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out() . '" class="btn btn-outline-primary btn-sm" title="Open the Qualification Builder">Qualification Builder</a>';
echo '<a href="' . (new moodle_url('/local/rtocompliance/tas.php'))->out() . '" class="btn btn-outline-primary btn-sm" title="Open the TAS Generator">TAS Generator</a>';
echo '</div>';
echo html_writer::end_div();

echo html_writer::end_div();

echo $OUTPUT->footer();
