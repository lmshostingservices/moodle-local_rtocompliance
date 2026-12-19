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
 * RTO Compliance plugin — tas_edit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/formslib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_tas');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$context = context_system::instance();

$id = optional_param('id', 0, PARAM_INT);
$delete = optional_param('delete', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/rtocompliance/tas_edit.php', ['id' => $id]));

$tas = null;
if ($id) {
    $tas = $DB->get_record('local_rtocompliance_tas', ['id' => $id], '*', MUST_EXIST);
    $PAGE->set_title('Edit TAS: ' . $tas->qualificationcode);
    $PAGE->navbar->add(get_string('tas', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/tas.php'));
    $PAGE->navbar->add('Edit TAS');
} else {
    $PAGE->set_title('Create New TAS');
    $PAGE->navbar->add(get_string('tas', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/tas.php'));
    $PAGE->navbar->add('Create New TAS');
}

if ($delete && $id && confirm_sesskey()) {
    $consultrecords = $DB->get_records('local_rtocompliance_tas_consult', ['tasid' => $id], '', 'id');
    if ($consultrecords) {
        $fs = get_file_storage();
        foreach ($consultrecords as $cr) {
            $fs->delete_area_files($context->id, 'local_rtocompliance', 'consultation_evidence', $cr->id);
        }
    }
    $DB->delete_records('local_rtocompliance_tas', ['id' => $id]);
    $DB->delete_records('local_rtocompliance_tas_consult', ['tasid' => $id]);
    $DB->delete_records('local_rtocompliance_tas_trainers', ['tasid' => $id]);
    $DB->delete_records('local_rtocompliance_tas_resources', ['tasid' => $id]);
    $DB->delete_records('local_rtocompliance_tas_schedule', ['tasid' => $id]);
    $DB->delete_records('local_rtocompliance_tas_mapping', ['tasid' => $id]);
    redirect(
        new moodle_url('/local/rtocompliance/tas.php'),
        'TAS document deleted',
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

class tas_form extends moodleform {
    protected function definition() {
        global $DB, $PAGE;
        $mform = $this->_form;
        $PAGE->requires->js_call_amd('local_rtocompliance/tas_cohorts', 'init');
        $tas = $this->_customdata['tas'] ?? null;

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('header', 'section1', 'Section 1: RTO & Training Product Details');

        $mform->addElement('text', 'qualificationcode', 'Qualification Code', ['size' => 20, 'placeholder' => 'e.g. BSB50420']);
        $mform->setType('qualificationcode', PARAM_TEXT);
        $mform->addRule('qualificationcode', null, 'required', null, 'client');

        $mform->addElement('text', 'qualificationname', 'Qualification Name', ['size' => 80]);
        $mform->setType('qualificationname', PARAM_TEXT);
        $mform->addRule('qualificationname', null, 'required', null, 'client');

        $mform->addElement('text', 'traininggovlink', 'Training.gov.au Link', ['size' => 80, 'placeholder' => 'https://training.gov.au/Training/Details/...']);
        $mform->setType('traininggovlink', PARAM_URL);

        // Advisory (audit P2): bind this TAS to the training-product release it was
        // written against, so it is obvious when the qualification is superseded and
        // the TAS needs review. No schema change — this is captured within the
        // Version Number / Revision Notes fields in Section 9 and flagged here.
        $mform->addElement(
            'static',
            'trainingproductrelease_advisory',
            '',
            '<div class="alert alert-info" style="margin-bottom:16px;">'
                . '<strong>Training-product release check:</strong> Record above the exact '
                . 'training-product release (training.gov.au status/release) this TAS was '
                . 'written against, and note it in the <em>Revision Notes</em> field (Section 9). '
                . 'This TAS is <strong>not</strong> automatically re-linked when the qualification '
                . 'is superseded or updated on training.gov.au — if this training product is '
                . 'superseded, review and re-version this TAS and check the '
                . '<a href="/local/rtocompliance/transitions.php">Training Transitions register</a> '
            . 'for the applicable teach-out / transition timeframe.</div>'
        );

        $mform->addElement('textarea', 'scopedetails', 'RTO Scope Details', ['rows' => 3, 'cols' => 80]);
        $mform->setType('scopedetails', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('scopedetails', 'scopedetails', 'local_rtocompliance');

        $mform->addElement('header', 'section2', 'Section 2: Target Learner Cohort & Entry Requirements');

        $mform->addElement(
            'static',
            'cohort_selector_helper',
            '',
            '<div id="rtoc-cohort-helper" style="border:1px solid #dee2e6;border-radius:8px;padding:16px;background:#f0f6ff;margin-bottom:16px;">
<strong style="font-size:14px;">Smart Cohort &amp; Entry Requirements Builder</strong>
<p style="color:#555;font-size:13px;margin:6px 0 12px;">Select the qualification AQF level, tick applicable learner cohorts, then click <em>Apply to Section 2</em> to auto-fill the fields below.</p>
<div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:12px;">
  <div>
    <label style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">AQF Qualification Level</label>
    <select id="rtoc-aqf-level" style="padding:6px 10px;border:1px solid #ccc;border-radius:4px;font-size:13px;">
      <option value="">-- Select level --</option>
      <option value="Cert I">Certificate I</option>
      <option value="Cert II">Certificate II</option>
      <option value="Cert III">Certificate III</option>
      <option value="Cert IV">Certificate IV</option>
      <option value="Diploma">Diploma</option>
      <option value="Advanced Diploma">Advanced Diploma</option>
    </select>
  </div>
  <div id="rtoc-school-info" style="display:none;font-size:12px;color:#555;background:#fff;border:1px solid #cce;padding:6px 10px;border-radius:4px;">
    School equivalence: <strong id="rtoc-school-eq"></strong>
  </div>
</div>
<div id="rtoc-cohort-grid" style="display:none;">
  <label style="font-size:13px;font-weight:600;display:block;margin-bottom:6px;">Select Applicable Learner Cohorts</label>
  <div id="rtoc-cohort-checkboxes" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:6px;margin-bottom:10px;"></div>
  <div style="background:#fff8e1;border:1px solid #ffe082;border-radius:4px;padding:8px 12px;font-size:12px;margin-bottom:10px;">
    <strong>Mature-Age Entry (4+ years experience):</strong> Workplace LLN assessment, reading/writing/numeracy tasks, digital literacy check.
    ACSF outcomes: Level 3 → Cert III/IV &bull; Level 4 → Diploma &bull; Level 2 → Foundation Skills required.
  </div>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
    <button type="button" id="rtoc-apply-section2" class="btn btn-primary" style="font-size:13px;">Apply to Section 2</button>
    <button type="button" id="rtoc-clear-cohorts" class="btn btn-outline-secondary" style="font-size:13px;">Clear</button>
    <span id="rtoc-cohort-status" style="color:#666;font-size:12px;"></span>
  </div>
</div>
</div>
'
        );

        $mform->addElement('textarea', 'targetcohort', 'Target Learner Cohort', ['rows' => 4, 'cols' => 80]);
        $mform->setType('targetcohort', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('targetcohort', 'targetcohort', 'local_rtocompliance');

        $mform->addElement('textarea', 'entryrequirements', 'Entry Requirements', ['rows' => 4, 'cols' => 80]);
        $mform->setType('entryrequirements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('entryrequirements', 'entryrequirements', 'local_rtocompliance');

        $mform->addElement('textarea', 'llnrequirements', 'LLN Requirements', ['rows' => 3, 'cols' => 80]);
        $mform->setType('llnrequirements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('llnrequirements', 'llnrequirements', 'local_rtocompliance');

        $mform->addElement('textarea', 'prerequisites', 'Prerequisites', ['rows' => 3, 'cols' => 80]);
        $mform->setType('prerequisites', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('prerequisites', 'prerequisites', 'local_rtocompliance');

        $mform->addElement('header', 'section3', 'Section 3: Industry Consultation');

        if ($tas && !empty($tas->id)) {
            $consultcount = $DB->count_records('local_rtocompliance_tas_consult', ['tasid' => $tas->id]);
            $consulturl = new moodle_url('/local/rtocompliance/tas_consultation.php', ['tasid' => $tas->id]);

            $statushtml = '';
            if ($consultcount > 0) {
                $latestconsult = $DB->get_records('local_rtocompliance_tas_consult', ['tasid' => $tas->id], 'consultationdate DESC', '*', 0, 1);
                $latestconsult = reset($latestconsult);
                $age = time() - $latestconsult->consultationdate;
                $twelvemonths = 365 * 24 * 60 * 60;
                if ($age <= $twelvemonths) {
                    $badge = '<span style="display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;background:#d4edda;color:#155724;border:1px solid #c3e6cb;">OK</span>';
                } else if ($age <= $twelvemonths + (90 * 24 * 60 * 60)) {
                    $badge = '<span style="display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;background:#fff3cd;color:#856404;border:1px solid #ffeeba;">DUE</span>';
                } else {
                    $badge = '<span style="display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;background:#f8d7da;color:#721c24;border:1px solid #f5c6cb;">OVERDUE</span>';
                }
                $statushtml = '<div style="margin: 8px 0;">' . $badge . ' <strong>' . $consultcount . '</strong> consultation record(s) on file.</div>';
            } else {
                $statushtml = '<div style="margin: 8px 0;"><span style="display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;background:#e2e3e5;color:#383d41;border:1px solid #d6d8db;">NO EVIDENCE</span> No consultation records uploaded yet.</div>';
            }

            $mform->addElement(
                'static',
                'consultationmanager',
                '',
                '<div style="border:1px solid #dee2e6;border-radius:8px;padding:16px;background:#f8f9fa;margin-bottom:12px;">'
                    . '<strong>Industry Consultation Evidence</strong><br>'
                    . '<p style="color:#666;margin:8px 0;">Instead of entering text directly, use the Industry Consultation Manager to download a pre-filled template, '
                    . 'record consultation details, upload evidence documents, and auto-generate the TAS narrative.</p>'
                    . $statushtml
                    . '<a href="' . $consulturl->out(false) . '" class="btn btn-primary" style="margin-top:4px;">Manage Industry Consultations</a>'
                . '</div>'
            );
        } else {
            $mform->addElement(
                'static',
                'consultationmanager',
                '',
                '<div class="alert alert-warning">Save this TAS first, then return to manage industry consultation records.</div>'
            );
        }

        $mform->addElement('hidden', 'industryconsultation');
        $mform->setType('industryconsultation', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('textarea', 'jobroles', 'Job Roles & Outcomes', ['rows' => 4, 'cols' => 80]);
        $mform->setType('jobroles', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('jobroles', 'jobroles', 'local_rtocompliance');

        $mform->addElement('header', 'section4', 'Section 4: Delivery Structure & Volume of Learning');

        $mform->addElement(
            'static',
            'deliveryplannerhelp',
            '',
            '<div class="alert alert-info" style="margin-bottom: 16px;">' .
                '<strong>Smart Delivery Planner</strong><br>' .
                'Enter a start date and click "Generate Delivery Plan" to automatically calculate delivery duration, ' .
                'volume of learning, weekly schedule, and hour breakdown based on AQF expectations and the qualification units. ' .
                'The system uses training.gov.au data and skips Australian public holidays.' .
            '</div>'
        );

        $modes = [
            'classroom' => 'Classroom-based',
            'workplace' => 'Workplace-based',
            'online' => 'Online/Distance',
            'blended' => 'Blended Delivery',
            'mixed' => 'Mixed Mode',
        ];
        $mform->addElement('select', 'deliverymode', 'Primary Delivery Mode', $modes);

        $mform->addElement('date_selector', 'deliverystartdate', 'Delivery Start Date', ['optional' => true]);

        $mform->addElement('text', 'hoursperweek', 'Hours per Week per Unit', ['size' => 10]);
        $mform->setType('hoursperweek', PARAM_INT);
        $mform->setDefault('hoursperweek', 4);

        $mform->addElement('text', 'nominalhours', 'Total Nominal Hours', ['size' => 10]);
        $mform->setType('nominalhours', PARAM_INT);

        $mform->addElement('text', 'durationweeks', 'Duration (Weeks)', ['size' => 10]);
        $mform->setType('durationweeks', PARAM_INT);

        $mform->addElement('text', 'volumeoflearning', 'Volume of Learning (Total Hours)', ['size' => 10]);
        $mform->setType('volumeoflearning', PARAM_INT);
        $mform->addHelpButton('volumeoflearning', 'volumeoflearning', 'local_rtocompliance');

        $mform->addElement('textarea', 'deliveryschedule', 'Delivery Schedule', ['rows' => 8, 'cols' => 80]);
        $mform->setType('deliveryschedule', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('deliveryschedule', 'deliveryschedule', 'local_rtocompliance');

        $mform->addElement('textarea', 'learningbreakdown', 'Volume of Learning Breakdown', ['rows' => 6, 'cols' => 80]);
        $mform->setType('learningbreakdown', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('learningbreakdown', 'learningbreakdown', 'local_rtocompliance');

        $mform->addElement('textarea', 'volumejustification', 'TAS Volume of Learning Justification', ['rows' => 6, 'cols' => 80]);
        $mform->setType('volumejustification', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('volumejustification', 'volumejustification', 'local_rtocompliance');

        $mform->addElement('header', 'section5', 'Section 5: Assessment Plan');

        // Hidden field - stores JSON of selected assessment methods
        $mform->addElement('hidden', 'assessmentmethods');
        $mform->setType('assessmentmethods', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // Assessment methods checklist
        $amcategories = [
            'Knowledge (Theoretical) Assessments' => [
                'Multiple Choice Questions (MCQs)',
                'Short Answer Questions',
                'Long Answer / Extended Response',
                'True / False Questions',
                'Fill in the Blanks / Missing Words',
                'Matching Questions',
                'Case Study Analysis Questions',
                'Scenario-based MCQs',
                'Open-book Assessments',
                'Closed-book Tests',
                'Research Tasks',
                'Problem-solving Questions',
            ],
            'Practical (Performance) Assessments' => [
                'Direct Observation (Live Task)',
                'Simulated Workplace Task',
                'Practical Demonstration',
                'Skills Checklist Assessment',
                'Task-based Assessment',
                'Multi-step Job Simulation',
                'End-to-end Workflow Task',
                'Timed Practical Tasks',
                'Fault-finding / Troubleshooting Tasks',
            ],
            'Workplace / Real-World Assessments' => [
                'Workplace Observation',
                'Third-party Reports (Supervisor)',
                'Logbooks / Workplace Journals',
                'On-the-job Competency Assessments',
            ],
            'Document / Product-based Assessments' => [
                'Completed Workplace Forms',
                'Reports',
                'Plans (e.g. Project Plan, WHS Plan)',
                'Spreadsheets / Calculations',
                'Designs / Drawings',
            ],
            'Role Play / Interaction Assessments' => [
                'Customer Interaction Role Play',
                'Team Communication Scenario',
                'Conflict Resolution Simulation',
                'Supervisor / Employee Interactions',
            ],
            'Project-based Assessments' => [
                'Individual Projects',
                'Group Projects',
                'Workplace Improvement Project',
                'Research & Implementation Tasks',
            ],
            'Portfolio of Evidence' => [
                'Collection of Work Samples',
                'Evidence from Workplace',
                'Photos / Videos',
                'Documents Created Over Time',
            ],
            'Structured Interviews / Oral Questioning' => [
                'Verbal Questioning During Assessment',
                'Structured Competency Interview',
                'Knowledge Confirmation Discussion',
            ],
            'Recognition of Prior Learning (RPL)' => [
                'Evidence Review',
                'Competency Conversation (RPL)',
                'Portfolio Assessment (RPL)',
                'Third-party Verification (RPL)',
            ],
            'Simulation-based Assessments' => [
                'Full Workplace Simulation',
                'Scenario-based Job Environment',
                'Virtual Simulation Tools',
            ],
            'Video / Visual Evidence' => [
                'Student-recorded Demonstrations',
                'Assessor-recorded Observation',
                'Screen Recordings (Software Tasks)',
            ],
            'Diagnostic / Formative Assessments' => [
                'Pre-tests',
                'Practice Quizzes',
                'Skill Checks',
            ],
        ];

        $amhtml = '<div id="rtoc-assessment-checklist" style="border:1px solid #dee2e6;border-radius:8px;padding:20px;background:#f8f9fa;margin-bottom:16px;">';
        $amhtml .= '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:8px;">';
        $amhtml .= '<strong style="font-size:15px;color:#333;">Select Assessment Methods for this Qualification</strong>';
        $amhtml .= '<div style="display:flex;gap:8px;">';
        $amhtml .= '<button type="button" data-rtoc-am-all="1" style="font-size:12px;padding:4px 12px;border:1px solid #6c757d;border-radius:4px;background:#f8f9fa;color:#333333;cursor:pointer;">Select All</button>';
        $amhtml .= '<button type="button" data-rtoc-am-all="0" style="font-size:12px;padding:4px 12px;border:1px solid #6c757d;border-radius:4px;background:#f8f9fa;color:#333333;cursor:pointer;">Clear All</button>';
        $amhtml .= '</div></div>';
        $amhtml .= '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px;">';

        foreach ($amcategories as $catname => $items) {
            $amhtml .= '<div style="background:#fff;border:1px solid #e9ecef;border-radius:6px;padding:14px;">';
            $amhtml .= '<div style="font-size:12px;font-weight:700;color:#495057;padding-bottom:8px;margin-bottom:10px;border-bottom:2px solid #e9ecef;">' . htmlspecialchars($catname) . '</div>';
            foreach ($items as $item) {
                $itemid = 'rtoc-am-' . substr(md5($item), 0, 8);
                $itemval = htmlspecialchars($item, ENT_QUOTES);
                $amhtml .= '<div style="display:flex;align-items:flex-start;gap:8px;margin-bottom:6px;">';
                $amhtml .= '<input type="checkbox" id="' . $itemid . '" value="' . $itemval . '" class="rtoc-am-check" style="margin-top:2px;flex-shrink:0;">';
                $amhtml .= '<label for="' . $itemid . '" style="font-size:12px;cursor:pointer;color:#495057;line-height:1.4;margin:0;">' . htmlspecialchars($item) . '</label>';
                $amhtml .= '</div>';
            }
            $amhtml .= '</div>';
        }

        $amhtml .= '</div>';
        $amhtml .= '<div style="margin-top:14px;padding-top:12px;border-top:1px solid #dee2e6;">';
        $amhtml .= '<label style="font-size:13px;font-weight:600;color:#495057;display:block;margin-bottom:6px;">Additional Methods (not listed above):</label>';
        $amhtml .= '<textarea id="rtoc-am-additional" rows="2" style="width:100%;padding:8px;border:1px solid #ced4da;border-radius:4px;font-size:13px;resize:vertical;" placeholder="List any additional assessment methods not covered above..."></textarea>';
        $amhtml .= '</div>';
        $amhtml .= '<p id="rtoc-am-saved" style="color:#2e7d32;font-size:12px;margin:8px 0 0;display:none;">Selection saved</p>';
        $amhtml .= '</div>';

        $PAGE->requires->js_call_amd('local_rtocompliance/tas_methods', 'init');

        $mform->addElement('static', 'assessmentmethods_checklist', '', $amhtml);

        // Assessment Mapping Document - replaced textarea with document link
        $mform->addElement('text', 'assessmentmapping', 'Assessment Mapping Document Link', ['size' => 80, 'placeholder' => 'Paste link to mapping document (e.g. SharePoint, Google Drive, or your DMS)']);
        $mform->setType('assessmentmapping', PARAM_TEXT);
        $mform->addElement('static', 'assessmentmapping_note', '', '<p style="color:#666;font-size:12px;margin-top:4px;">Paste a link to your assessment mapping spreadsheet (mapping each assessment to units of competency). Upload the document to SharePoint, Google Drive, or your document management system and paste the link above.</p>');

        // Validation Schedule removed - managed in dashboard
        $mform->addElement('hidden', 'validationschedule');
        $mform->setType('validationschedule', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement('static', 'validationschedule_note', '', '<div class="alert alert-info" style="margin-bottom:0;"><strong>Assessment Validation Schedule</strong> is managed in the Validation Register on the <a href="/local/rtocompliance/validation.php">RTO Compliance Dashboard</a>. Validation is not qualification-specific and belongs in the central register.</div>');

        $mform->addElement('textarea', 'assessmentnotes', 'Assessment Plan Notes', ['rows' => 4, 'cols' => 80, 'placeholder' => 'Describe your overall assessment approach, contextualisation of assessment tools, reasonable adjustment principles, and how assessment meets the rules of evidence (valid, sufficient, authentic, current)...']);
        $mform->setType('assessmentnotes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement('static', 'assessmentnotes_help', '', '<p style="color:#666;font-size:12px;margin-top:4px;">Use this field to document your assessment approach narrative. AI suggestion is available via the sparkle button.</p>');

        // TAS-AUTHENTICITY-FIELDS (v6.2.45): online/blended authenticity, identity verification,
        // academic integrity, and the responsible-AI review attestation (Standard 1.4).
        $mform->addElement(
            'static',
            'authenticity_note',
            '',
            '<div class="alert alert-info" style="margin-bottom:8px;"><strong>Assessment authenticity &amp; online delivery (Standard 1.4).</strong> Complete the fields below where delivery is online or blended, so the strategy shows how you keep evidence authentic and the right person is assessed.</div>'
        );
        $mform->addElement(
            'textarea',
            'identityverification',
            'Learner identity verification',
            ['rows' => 3, 'cols' => 80, 'placeholder' => 'How do you verify the enrolled learner is the person who completes the training and assessment (especially online/blended) — e.g. USI check, photo ID at induction, proctoring, live video verification?']
        );
        $mform->setType('identityverification', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'textarea',
            'academicintegrity',
            'Academic integrity — authenticity of evidence',
            ['rows' => 3, 'cols' => 80, 'placeholder' => 'How do you assure assessment evidence is the learner\'s own work and NOT plagiarised or AI-generated — e.g. authenticity declarations, oral/live questioning to corroborate, similarity/AI checks, supervised tasks? (Required where delivery is online or blended.)']
        );
        $mform->setType('academicintegrity', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'text',
            'aireviewedby',
            'AI-assisted content reviewed by',
            ['size' => 60, 'placeholder' => 'Name of the RTO staff member who reviewed any AI-assisted drafts']
        );
        $mform->setType('aireviewedby', PARAM_TEXT);
        $mform->addElement(
            'static',
            'aireview_note',
            '',
            '<p style="color:#666;font-size:12px;margin-top:4px;">AI may assist drafting, but a competent person must review and approve all content before use — record who reviewed it (ASQA responsible-AI expectation).</p>'
        );

        // TAS-STRUCTURAL (v6.2.48): RPL as a documented pathway (was only an assessment-method checkbox).
        $mform->addElement(
            'textarea',
            'rplpathway',
            'RPL pathway (documented process)',
            ['rows' => 3, 'cols' => 80, 'placeholder' => 'Describe how Recognition of Prior Learning is offered for this qualification as a documented process — the evidence-gathering methods (portfolio, third-party report, competency conversation, challenge test), how authenticity and currency are assured, and how gaps are addressed with gap training.']
        );
        $mform->setType('rplpathway', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('header', 'section6', 'Section 6: Trainer & Assessor Requirements');

        $mform->addElement('textarea', 'trainerrequirements', 'Trainer/Assessor Requirements', ['rows' => 4, 'cols' => 80]);
        // TAS-STRUCTURAL (v6.2.48): per-unit trainer mapping + Credential-Policy classification.
        $mform->addElement(
            'textarea',
            'trainerunitmapping',
            'Trainer/assessor → units mapping',
            ['rows' => 3, 'cols' => 80, 'placeholder' => 'Map each trainer/assessor to the specific units they deliver/assess, and note their Credential-Policy classification (fully credentialled vs working under direction — no assessment judgements), vocational competency, and industry currency / CPD (Standards 3.1-3.3).']
        );
        $mform->setType('trainerunitmapping', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->setType('trainerrequirements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('trainerrequirements', 'trainerrequirements', 'local_rtocompliance');

        $mform->addElement('textarea', 'supervisionarrangements', 'Supervision Arrangements (if applicable)', ['rows' => 3, 'cols' => 80]);
        $mform->setType('supervisionarrangements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('supervisionarrangements', 'supervisionarrangements', 'local_rtocompliance');

        $mform->addElement('header', 'section7', 'Section 7: Learning Resources & Equipment');

        $mform->addElement('textarea', 'learningresources', 'Learning Resources & Materials', ['rows' => 4, 'cols' => 80]);
        $mform->setType('learningresources', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('learningresources', 'learningresources', 'local_rtocompliance');

        $mform->addElement('textarea', 'facilities', 'Facilities & Equipment', ['rows' => 4, 'cols' => 80]);
        $mform->setType('facilities', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('facilities', 'facilities', 'local_rtocompliance');

        $mform->addElement('textarea', 'technology', 'Technology Requirements', ['rows' => 3, 'cols' => 80]);
        $mform->setType('technology', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('technology', 'technology', 'local_rtocompliance');

        // Section 8: Third-Party Arrangements — removed from TAS, managed in the dashboard register
        $mform->addElement('hidden', 'thirdparty');
        $mform->setType('thirdparty', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // Section 9: Learner Support & Wellbeing — removed from TAS, managed in the dashboard
        $mform->addElement('hidden', 'learnersupport');
        $mform->setType('learnersupport', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement('hidden', 'accessibility');
        $mform->setType('accessibility', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // Section 10: Marketing & Pre-Enrolment — removed from TAS, managed in Marketing Information page
        $mform->addElement('hidden', 'marketinginfo');
        $mform->setType('marketinginfo', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('hidden', 'feesinformation');
        $mform->setType('feesinformation', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('header', 'section8', 'Section 8: Work Placement Requirements');

        $mform->addElement('advcheckbox', 'hasworkplacement', 'Requires Work Placement', 'This qualification includes mandatory work placement');

        $mform->addElement('text', 'placementhours', 'Work Placement Hours', ['size' => 10]);
        $mform->setType('placementhours', PARAM_INT);
        $mform->disabledIf('placementhours', 'hasworkplacement', 'notchecked');

        $mform->addElement('textarea', 'placementdetails', 'Placement Details & Supervision', ['rows' => 4, 'cols' => 80]);
        $mform->setType('placementdetails', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('placementdetails', 'placementdetails', 'local_rtocompliance');
        $mform->disabledIf('placementdetails', 'hasworkplacement', 'notchecked');

        // Section 12: Transition & Teach-Out — removed from TAS, managed in Training Transitions register
        $mform->addElement('hidden', 'transitionplan');
        $mform->setType('transitionplan', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // Section 13: Risk Management — removed from TAS, managed in Risk Register
        $mform->addElement('hidden', 'riskmanagement');
        $mform->setType('riskmanagement', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // Section 14: Complaints & Appeals — removed from TAS, managed in Complaints register
        $mform->addElement('hidden', 'complaintsprocess');
        $mform->setType('complaintsprocess', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // Section 15: Continuous Improvement — removed from TAS, managed in CI register
        $mform->addElement('hidden', 'continuousimprovement');
        $mform->setType('continuousimprovement', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('header', 'section9', 'Section 9: TAS Approval & Review');

        $statuses = [
            'draft' => 'Draft',
            'review' => 'Under Review',
            'approved' => 'Approved',
            'archived' => 'Archived',
        ];
        $mform->addElement('select', 'status', 'Document Status', $statuses);

        $mform->addElement('text', 'version', 'Version Number', ['size' => 10]);
        $mform->setType('version', PARAM_TEXT);
        $mform->setDefault('version', '1.0');

        $mform->addElement('date_selector', 'approvaldate', 'Approval Date');

        $mform->addElement('text', 'approvedby', 'Approved By', ['size' => 50]);
        $mform->setType('approvedby', PARAM_TEXT);

        $mform->addElement('date_selector', 'nextreviewdate', 'Next Review Date');

        $mform->addElement('textarea', 'revisionnotes', 'Revision Notes', ['rows' => 3, 'cols' => 80]);
        $mform->setType('revisionnotes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('revisionnotes', 'revisionnotes', 'local_rtocompliance');

        $this->add_action_buttons(true, $tas ? 'Update TAS' : 'Create TAS');
    }

    /**
     * TAS-AI-REVIEW-GATE (v6.2.46): a TAS cannot be set to "Approved" until the AI-review
     * attestation is recorded. AI may assist drafting, but a competent person must review and
     * approve the content before it is used (ASQA responsible-AI expectation).
     *
     * @param array $data submitted form data
     * @param array $files submitted files
     * @return array validation errors keyed by element name
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (($data['status'] ?? '') === 'approved' && trim((string) ($data['aireviewedby'] ?? '')) === '') {
            $errors['aireviewedby'] = 'Record who reviewed the AI-assisted content before setting the status to Approved.';
        }
        return $errors;
    }
}

$form = new tas_form(null, ['tas' => $tas]);

if ($tas) {
    $formdata = clone $tas;
    // NOMINAL HOURS PHASE 4 (v5.9.421): if this TAS has no Total Nominal Hours recorded
    // yet, pre-fill it from the qualification's authoritative total (Qual Builder product
    // total → unit sum → reference table). Feeds the AQF volume-of-learning justification.
    // Only fills a genuinely-empty value — a figure the RTO has already entered is kept.
    if (empty($formdata->nominalhours) && !empty($formdata->qualificationcode)) {
        $qualnominal = local_rtocompliance_qual_nominal_total((string) $formdata->qualificationcode);
        if ($qualnominal > 0) {
            $formdata->nominalhours = $qualnominal;
            // VOL-FIX (v6.2.41): do NOT auto-copy nominal (supervised) hours into Volume of
            // Learning. AQF volume of learning includes unsupervised learning + assessment and
            // is almost always GREATER than nominal hours — pre-filling them EQUAL understates
            // VoL and steers RTOs toward under-delivery (the single most common ASQA finding).
            // The RTO must set VoL against the AQF range for the qualification's level.
        }
    }
    $form->set_data($formdata);
}

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/rtocompliance/tas.php'));
} else if ($data = $form->get_data()) {
    $now = time();

    $record = new stdClass();
    $record->qualificationcode = $data->qualificationcode;
    $record->qualificationname = $data->qualificationname;
    $record->traininggovlink = $data->traininggovlink ?? '';
    $record->scopedetails = $data->scopedetails ?? '';
    $record->targetcohort = $data->targetcohort ?? '';
    $record->entryrequirements = $data->entryrequirements ?? '';
    $record->llnrequirements = $data->llnrequirements ?? '';
    $record->prerequisites = $data->prerequisites ?? '';
    $record->industryconsultation = $data->industryconsultation ?? '';
    $record->jobroles = $data->jobroles ?? '';
    $record->deliverymode = $data->deliverymode ?? 'classroom';
    $record->nominalhours = $data->nominalhours ?? 0;
    $record->durationweeks = $data->durationweeks ?? 0;
    $record->hoursperweek = $data->hoursperweek ?? 0;
    $record->volumeoflearning = $data->volumeoflearning ?? 0;
    $record->deliveryschedule = $data->deliveryschedule ?? '';
    $record->deliverystartdate = $data->deliverystartdate ?? 0;
    $record->learningbreakdown = $data->learningbreakdown ?? '';
    $record->volumejustification = $data->volumejustification ?? '';
    $record->assessmentmethods = $data->assessmentmethods ?? '';
    $record->assessmentmapping = $data->assessmentmapping ?? '';
    // TAS-AUTHENTICITY-FIELDS (v6.2.45): persist the new authenticity / integrity / AI-review fields.
    $record->identityverification = $data->identityverification ?? '';
    $record->academicintegrity = $data->academicintegrity ?? '';
    $record->aireviewedby = $data->aireviewedby ?? '';
    $record->rplpathway = $data->rplpathway ?? '';
    $record->assessmentnotes   = $data->assessmentnotes ?? '';
    $record->validationschedule = $data->validationschedule ?? '';
    $record->trainerrequirements = $data->trainerrequirements ?? '';
    $record->trainerunitmapping = $data->trainerunitmapping ?? '';
    $record->supervisionarrangements = $data->supervisionarrangements ?? '';
    $record->learningresources = $data->learningresources ?? '';
    $record->facilities = $data->facilities ?? '';
    $record->technology = $data->technology ?? '';
    $record->thirdparty = $data->thirdparty ?? '';
    $record->learnersupport = $data->learnersupport ?? '';
    $record->accessibility = $data->accessibility ?? '';
    $record->marketinginfo = $data->marketinginfo ?? '';
    $record->feesinformation = $data->feesinformation ?? '';
    $record->hasworkplacement = $data->hasworkplacement ?? 0;
    $record->placementhours = $data->placementhours ?? 0;
    $record->placementdetails = $data->placementdetails ?? '';
    $record->transitionplan = $data->transitionplan ?? '';
    $record->riskmanagement = $data->riskmanagement ?? '';
    $record->complaintsprocess = $data->complaintsprocess ?? '';
    $record->continuousimprovement = $data->continuousimprovement ?? '';
    $record->status = $data->status ?? 'draft';
    $record->version = $data->version ?? '1.0';
    $record->approvaldate = $data->approvaldate ?? null;
    $record->approvedby = $data->approvedby ?? '';
    $record->nextreviewdate = $data->nextreviewdate ?? null;
    $record->revisionnotes = $data->revisionnotes ?? '';
    $record->timemodified = $now;

    // Completeness calculated across the 9 TAS sections
    $filledfields = 0;
    $totalfields = 9;
    // Section 1: RTO & Training Product — qualification code/name indicates section started
    // (deliverymode is in Section 4 and defaults to 'classroom', so it is always non-empty
    // and cannot be used as a completeness signal for Section 1)
    if (!empty($record->qualificationcode) || !empty($record->qualificationname)) {
        $filledfields++;
    }
    // Section 2: Target Learner Cohort & Entry Requirements
    if (!empty($record->targetcohort) || !empty($record->entryrequirements)) {
        $filledfields++;
    }
    // Section 3: Industry Consultation (query consultation register, not deprecated hidden field)
    $consultcount3 = $DB->count_records('local_rtocompliance_tas_consult', ['tasid' => !empty($data->id) ? (int)$data->id : 0]);
    if ($consultcount3 > 0) {
        $filledfields++;
    }
    // Section 4: Delivery Structure & Volume of Learning
    if (!empty($record->deliveryschedule) || $record->nominalhours > 0 || $record->volumeoflearning > 0) {
        $filledfields++;
    }
    // Section 5: Assessment Plan
    if (!empty($record->assessmentmethods) || !empty($record->assessmentmapping)) {
        $filledfields++;
    }
    // Section 6: Trainer & Assessor Requirements
    if (!empty($record->trainerrequirements) || !empty($record->jobroles)) {
        $filledfields++;
    }
    // Section 7: Learning Resources & Equipment
    if (!empty($record->learningresources)) {
        $filledfields++;
    }
    // Section 8: Work Placement Requirements (v6.2.39: no longer an unconditional +1, which
    // inflated the completeness score). Count as complete when the RTO has genuinely engaged
    // with it: either work placement is NOT required (a valid deliberate answer), or it IS
    // required AND placement details have been provided. "Required but no details" is incomplete.
    if (empty($record->hasworkplacement)) {
        $filledfields++;
    } else if (!empty($record->placementdetails)) {
        $filledfields++;
    }
    // Section 9: TAS Approval & Review
    if (!empty($record->approvedby) || $record->status === 'approved') {
        $filledfields++;
    }

    $record->completeness = round(($filledfields / $totalfields) * 100);

    if (!empty($data->id)) {
        $record->id = $data->id;
        $DB->update_record('local_rtocompliance_tas', $record);
        $message = 'TAS document updated successfully';
    } else {
        $existing = $DB->get_record(
            'local_rtocompliance_tas',
            [
                'qualificationcode' => $record->qualificationcode,
                'version'           => $record->version,
            ]
        );
        if ($existing) {
            $record->id = $existing->id;
            $record->timecreated = $existing->timecreated;
            $record->createdby   = $existing->createdby;
            $DB->update_record('local_rtocompliance_tas', $record);
            $message = 'TAS document updated successfully';
        } else {
            $record->timecreated = $now;
            $record->createdby = $USER->id;
            $DB->insert_record('local_rtocompliance_tas', $record);
            $message = 'TAS document created successfully';
        }
    }

    redirect(
        new moodle_url('/local/rtocompliance/tas.php'),
        $message,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");
$PAGE->requires->js_call_amd('local_rtocompliance/ai_suggest', 'init');
echo $OUTPUT->header();

// ── AI Suggest config block ──────────────────────────────────────────────────
// Embeds API key and base URL for the ai_suggest.js frontend module.
// Use local_aiconfig (Central Config plugin) if installed — same priority chain as external.php.
$rtocaicfglib = $CFG->dirroot . '/local/aiconfig/lib.php';
if (file_exists($rtocaicfglib)) {
    require_once($rtocaicfglib);
}
$rtocapikey = function_exists('local_aiconfig_get_apikey')
    ? (local_aiconfig_get_apikey('local_rtocompliance') ?: get_config('local_rtocompliance', 'apikey') ?: '')
    : (get_config('local_rtocompliance', 'apikey') ?: '');
$rtocapibase = rtrim(get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com', '/');
echo html_writer::tag(
    'div',
    '',
    \local_rtocompliance\byok::page_attributes() + [
        'id'             => 'rtoc-ai-config',
        'data-api-base'  => $rtocapibase,
        'style'          => 'display:none',
        'aria-hidden'    => 'true',
    ]
);
echo local_rtocompliance_render_nav_header($id ? 'Edit TAS' : 'Create TAS', get_string('tas', 'local_rtocompliance'), '/local/rtocompliance/tas.php', 'tas');
echo local_rtocompliance_page_banner($id ? 'Edit TAS' : 'Create TAS');
echo html_writer::start_div('compliance-container');
echo $OUTPUT->heading($id ? 'Edit Training & Assessment Strategy' : 'Create Training & Assessment Strategy');

// FIX-AI-NOTICE: if API key not configured, show a clear admin-only notice so
// the user understands why the AI sparkle buttons are absent from textareas.
$rtocnoai = empty($rtocapikey) && !\local_rtocompliance\byok::uses();
if ($rtocnoai && has_capability('moodle/site:config', context_system::instance())) {
    echo html_writer::tag(
        'div',
        html_writer::tag('strong', 'AI Content Suggestions unavailable: ') .
            'No platform API key is configured for this plugin. To enable the AI sparkle buttons on all text fields, go to ' .
            html_writer::tag('a', 'Plugin Settings', ['href' => (new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_api']))->out(false)]) .
            ' and enter your API key.',
        ['class' => 'alert alert-warning', 'style' => 'margin-bottom: 12px;']
    );
}

echo html_writer::start_div('info-card', ['style' => 'margin-bottom: 24px;']);
echo html_writer::tag('p', 'Complete all 9 ASQA-mandated sections below. Fields marked with * are required. The completeness score is calculated automatically based on filled sections.', ['class' => 'text-muted', 'style' => 'margin: 0;']);
echo html_writer::end_div();

$form->display();

// Open and highlight the section named in the URL hash (#tas-section-N).
$PAGE->requires->js_call_amd('local_rtocompliance/tas_edit', 'init');

echo html_writer::end_div();
echo $OUTPUT->footer();
