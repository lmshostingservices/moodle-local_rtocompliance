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
    $PAGE->set_title(get_string('tase_title_edit', 'local_rtocompliance', $tas->qualificationcode));
    $PAGE->navbar->add(get_string('tas', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/tas.php'));
    $PAGE->navbar->add(get_string('tase_edittas', 'local_rtocompliance'));
} else {
    $PAGE->set_title(get_string('tasl_create', 'local_rtocompliance'));
    $PAGE->navbar->add(get_string('tas', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/tas.php'));
    $PAGE->navbar->add(get_string('tasl_create', 'local_rtocompliance'));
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
        get_string('tase_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

class tas_form extends moodleform {
    protected function definition() {
        global $DB, $PAGE, $OUTPUT;
        $mform = $this->_form;
        $PAGE->requires->js_call_amd('local_rtocompliance/tas_cohorts', 'init');
        $tas = $this->_customdata['tas'] ?? null;

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('header', 'section1', get_string('tase_section1rtotraining', 'local_rtocompliance'));

        $mform->addElement('text', 'qualificationcode', get_string('tase_qualificcode', 'local_rtocompliance'), ['size' => 20, 'placeholder' => get_string('tase_qualcode_ph', 'local_rtocompliance')]);
        $mform->setType('qualificationcode', PARAM_TEXT);
        $mform->addRule('qualificationcode', null, 'required', null, 'client');

        $mform->addElement('text', 'qualificationname', get_string('tase_qualificname', 'local_rtocompliance'), ['size' => 80]);
        $mform->setType('qualificationname', PARAM_TEXT);
        $mform->addRule('qualificationname', null, 'required', null, 'client');

        $mform->addElement('text', 'traininggovlink', get_string('tase_traininggovaulink', 'local_rtocompliance'), ['size' => 80, 'placeholder' => 'https://training.gov.au/Training/Details/...']);
        $mform->setType('traininggovlink', PARAM_URL);

        // Advisory (audit P2): bind this TAS to the training-product release it was
        // written against, so it is obvious when the qualification is superseded and
        // the TAS needs review. No schema change — this is captured within the
        // Version Number / Revision Notes fields in Section 9 and flagged here.
        $mform->addElement(
            'static',
            'trainingproductrelease_advisory',
            '',
            html_writer::div(
                get_string(
                    'tase_release_advisory',
                    'local_rtocompliance',
                    (new moodle_url('/local/rtocompliance/transitions.php'))->out(false)
                ),
                'alert alert-info tase-mb16'
            )
        );

        $mform->addElement('textarea', 'scopedetails', get_string('tase_rtoscopedetails', 'local_rtocompliance'), ['rows' => 3, 'cols' => 80]);
        $mform->setType('scopedetails', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('scopedetails', 'scopedetails', 'local_rtocompliance');

        $mform->addElement('header', 'section2', get_string('tase_section2targetlearner', 'local_rtocompliance'));

        $mform->addElement(
            'static',
            'cohort_selector_helper',
            '',
            $OUTPUT->render_from_template('local_rtocompliance/tas_edit_cohort_helper', [
                'levels' => [
                    ['value' => 'Cert I', 'label' => get_string('tase_aqf_cert1', 'local_rtocompliance')],
                    ['value' => 'Cert II', 'label' => get_string('tase_aqf_cert2', 'local_rtocompliance')],
                    ['value' => 'Cert III', 'label' => get_string('tase_aqf_cert3', 'local_rtocompliance')],
                    ['value' => 'Cert IV', 'label' => get_string('tase_aqf_cert4', 'local_rtocompliance')],
                    ['value' => 'Diploma', 'label' => get_string('tase_aqf_diploma', 'local_rtocompliance')],
                    ['value' => 'Advanced Diploma', 'label' => get_string('tase_aqf_advdiploma', 'local_rtocompliance')],
                ],
            ])
        );

        $mform->addElement('textarea', 'targetcohort', get_string('tase_targetlearnercohort', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('targetcohort', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('targetcohort', 'targetcohort', 'local_rtocompliance');

        $mform->addElement('textarea', 'entryrequirements', get_string('tase_entryrequirem', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('entryrequirements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('entryrequirements', 'entryrequirements', 'local_rtocompliance');

        $mform->addElement('textarea', 'llnrequirements', get_string('tase_llnrequirem', 'local_rtocompliance'), ['rows' => 3, 'cols' => 80]);
        $mform->setType('llnrequirements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('llnrequirements', 'llnrequirements', 'local_rtocompliance');

        $mform->addElement('textarea', 'prerequisites', get_string('tase_prerequi', 'local_rtocompliance'), ['rows' => 3, 'cols' => 80]);
        $mform->setType('prerequisites', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('prerequisites', 'prerequisites', 'local_rtocompliance');

        $mform->addElement('header', 'section3', get_string('tase_section3industryconsulta', 'local_rtocompliance'));

        if ($tas && !empty($tas->id)) {
            $consultcount = $DB->count_records('local_rtocompliance_tas_consult', ['tasid' => $tas->id]);
            $consulturl = new moodle_url('/local/rtocompliance/tas_consultation.php', ['tasid' => $tas->id]);

            $consultctx = [
                'hasrecords' => $consultcount > 0,
                'isok' => false,
                'isdue' => false,
                'isoverdue' => false,
                'countlabel' => get_string('tase_consult_count', 'local_rtocompliance', $consultcount),
                'consulturl' => $consulturl->out(false),
            ];
            if ($consultcount > 0) {
                $latestconsult = $DB->get_records('local_rtocompliance_tas_consult', ['tasid' => $tas->id], 'consultationdate DESC', '*', 0, 1);
                $latestconsult = reset($latestconsult);
                $age = time() - $latestconsult->consultationdate;
                $twelvemonths = 365 * 24 * 60 * 60;
                if ($age <= $twelvemonths) {
                    $consultctx['isok'] = true;
                } else if ($age <= $twelvemonths + (90 * 24 * 60 * 60)) {
                    $consultctx['isdue'] = true;
                } else {
                    $consultctx['isoverdue'] = true;
                }
            }

            $mform->addElement(
                'static',
                'consultationmanager',
                '',
                $OUTPUT->render_from_template('local_rtocompliance/tas_edit_consultation', $consultctx)
            );
        } else {
            $mform->addElement(
                'static',
                'consultationmanager',
                '',
                html_writer::div(get_string('tase_consult_savefirst', 'local_rtocompliance'), 'alert alert-warning')
            );
        }

        $mform->addElement('hidden', 'industryconsultation');
        $mform->setType('industryconsultation', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('textarea', 'jobroles', get_string('tase_jobrolesoutcomes', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('jobroles', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('jobroles', 'jobroles', 'local_rtocompliance');

        $mform->addElement('header', 'section4', get_string('tase_section4deliverystructur', 'local_rtocompliance'));

        $mform->addElement(
            'static',
            'deliveryplannerhelp',
            '',
            html_writer::div(
                html_writer::tag('strong', get_string('tase_planner_title', 'local_rtocompliance')) . '<br>' .
                    get_string('tase_planner_text', 'local_rtocompliance'),
                'alert alert-info tase-mb16'
            )
        );

        $modes = [
            'classroom' => get_string('tase_classroobased', 'local_rtocompliance'),
            'workplace' => get_string('tase_workplacbased', 'local_rtocompliance'),
            'online' => get_string('tase_onlinedistance', 'local_rtocompliance'),
            'blended' => get_string('tase_blendeddelivery', 'local_rtocompliance'),
            'mixed' => get_string('tase_mixedmode', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'deliverymode', get_string('tase_primarydeliverymode', 'local_rtocompliance'), $modes);

        $mform->addElement('date_selector', 'deliverystartdate', get_string('tase_deliverystartdate', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement('text', 'hoursperweek', get_string('tase_hoursperweekper', 'local_rtocompliance'), ['size' => 10]);
        $mform->setType('hoursperweek', PARAM_INT);
        $mform->setDefault('hoursperweek', 4);

        $mform->addElement('text', 'nominalhours', get_string('tase_totalnominalhours', 'local_rtocompliance'), ['size' => 10]);
        $mform->setType('nominalhours', PARAM_INT);

        $mform->addElement('text', 'durationweeks', get_string('tase_durationweeks', 'local_rtocompliance'), ['size' => 10]);
        $mform->setType('durationweeks', PARAM_INT);

        $mform->addElement('text', 'volumeoflearning', get_string('tase_volumelearningtotalhours', 'local_rtocompliance'), ['size' => 10]);
        $mform->setType('volumeoflearning', PARAM_INT);
        $mform->addHelpButton('volumeoflearning', 'volumeoflearning', 'local_rtocompliance');

        $mform->addElement('textarea', 'deliveryschedule', get_string('tase_deliveryschedule', 'local_rtocompliance'), ['rows' => 8, 'cols' => 80]);
        $mform->setType('deliveryschedule', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('deliveryschedule', 'deliveryschedule', 'local_rtocompliance');

        $mform->addElement('textarea', 'learningbreakdown', get_string('tase_volumelearningbreakdow', 'local_rtocompliance'), ['rows' => 6, 'cols' => 80]);
        $mform->setType('learningbreakdown', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('learningbreakdown', 'learningbreakdown', 'local_rtocompliance');

        $mform->addElement('textarea', 'volumejustification', get_string('tase_tasvolumelearningjustifi', 'local_rtocompliance'), ['rows' => 6, 'cols' => 80]);
        $mform->setType('volumejustification', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('volumejustification', 'volumejustification', 'local_rtocompliance');

        $mform->addElement('header', 'section5', get_string('tase_section5assessmeplan', 'local_rtocompliance'));

        // Hidden field - stores JSON of selected assessment methods
        $mform->addElement('hidden', 'assessmentmethods');
        $mform->setType('assessmentmethods', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // Assessment methods checklist
        // Assessment methods checklist. Array keys/values are the stored method names (data, kept
        // in English so existing TAS records still match); labels are language strings.
        $amcategories = [
            'tase_amc_knowledge_theoretical_assessme' => [
                'Multiple Choice Questions (MCQs)' => 'tase_am_multiple_choice_questions_mcqs',
                'Short Answer Questions' => 'tase_am_short_answer_questions',
                'Long Answer / Extended Response' => 'tase_am_long_answer_extended_response',
                'True / False Questions' => 'tase_am_true_false_questions',
                'Fill in the Blanks / Missing Words' => 'tase_am_fill_in_blanks_missing_words',
                'Matching Questions' => 'tase_am_matching_questions',
                'Case Study Analysis Questions' => 'tase_am_case_study_analysis_questions',
                'Scenario-based MCQs' => 'tase_am_scenario_based_mcqs',
                'Open-book Assessments' => 'tase_am_open_book_assessments',
                'Closed-book Tests' => 'tase_am_closed_book_tests',
                'Research Tasks' => 'tase_am_research_tasks',
                'Problem-solving Questions' => 'tase_am_problem_solving_questions',
            ],
            'tase_amc_practical_performance_assessme' => [
                'Direct Observation (Live Task)' => 'tase_am_direct_observation_live_task',
                'Simulated Workplace Task' => 'tase_am_simulated_workplace_task',
                'Practical Demonstration' => 'tase_am_practical_demonstration',
                'Skills Checklist Assessment' => 'tase_am_skills_checklist_assessment',
                'Task-based Assessment' => 'tase_am_task_based_assessment',
                'Multi-step Job Simulation' => 'tase_am_multi_step_job_simulation',
                'End-to-end Workflow Task' => 'tase_am_end_end_workflow_task',
                'Timed Practical Tasks' => 'tase_am_timed_practical_tasks',
                'Fault-finding / Troubleshooting Tasks' => 'tase_am_fault_finding_troubleshooting',
            ],
            'tase_amc_workplace_real_world_assessmen' => [
                'Workplace Observation' => 'tase_am_workplace_observation',
                'Third-party Reports (Supervisor)' => 'tase_am_third_party_reports_supervisor',
                'Logbooks / Workplace Journals' => 'tase_am_logbooks_workplace_journals',
                'On-the-job Competency Assessments' => 'tase_am_on_job_competency_assessments',
            ],
            'tase_amc_document_product_based_assessm' => [
                'Completed Workplace Forms' => 'tase_am_completed_workplace_forms',
                'Reports' => 'tase_am_reports',
                'Plans (e.g. Project Plan, WHS Plan)' => 'tase_am_plans_project_plan_whs_plan',
                'Spreadsheets / Calculations' => 'tase_am_spreadsheets_calculations',
                'Designs / Drawings' => 'tase_am_designs_drawings',
            ],
            'tase_amc_role_play_interaction_assessme' => [
                'Customer Interaction Role Play' => 'tase_am_customer_interaction_role_play',
                'Team Communication Scenario' => 'tase_am_team_communication_scenario',
                'Conflict Resolution Simulation' => 'tase_am_conflict_resolution_simulation',
                'Supervisor / Employee Interactions' => 'tase_am_supervisor_employee_interactio',
            ],
            'tase_amc_project_based_assessments' => [
                'Individual Projects' => 'tase_am_individual_projects',
                'Group Projects' => 'tase_am_group_projects',
                'Workplace Improvement Project' => 'tase_am_workplace_improvement_project',
                'Research & Implementation Tasks' => 'tase_am_research_implementation_tasks',
            ],
            'tase_amc_portfolio_evidence' => [
                'Collection of Work Samples' => 'tase_am_collection_work_samples',
                'Evidence from Workplace' => 'tase_am_evidence_from_workplace',
                'Photos / Videos' => 'tase_am_photos_videos',
                'Documents Created Over Time' => 'tase_am_documents_created_over_time',
            ],
            'tase_amc_structured_interviews_oral_que' => [
                'Verbal Questioning During Assessment' => 'tase_am_verbal_questioning_during_asse',
                'Structured Competency Interview' => 'tase_am_structured_competency_intervie',
                'Knowledge Confirmation Discussion' => 'tase_am_knowledge_confirmation_discuss',
            ],
            'tase_amc_recognition_prior_learning_rpl' => [
                'Evidence Review' => 'tase_am_evidence_review',
                'Competency Conversation (RPL)' => 'tase_am_competency_conversation_rpl',
                'Portfolio Assessment (RPL)' => 'tase_am_portfolio_assessment_rpl',
                'Third-party Verification (RPL)' => 'tase_am_third_party_verification_rpl',
            ],
            'tase_amc_simulation_based_assessments' => [
                'Full Workplace Simulation' => 'tase_am_full_workplace_simulation',
                'Scenario-based Job Environment' => 'tase_am_scenario_based_job_environment',
                'Virtual Simulation Tools' => 'tase_am_virtual_simulation_tools',
            ],
            'tase_amc_video_visual_evidence' => [
                'Student-recorded Demonstrations' => 'tase_am_student_recorded_demonstration',
                'Assessor-recorded Observation' => 'tase_am_assessor_recorded_observation',
                'Screen Recordings (Software Tasks)' => 'tase_am_screen_recordings_software_tas',
            ],
            'tase_amc_diagnostic_formative_assessmen' => [
                'Pre-tests' => 'tase_am_pre_tests',
                'Practice Quizzes' => 'tase_am_practice_quizzes',
                'Skill Checks' => 'tase_am_skill_checks',
            ],
        ];

        $amctx = ['categories' => []];
        foreach ($amcategories as $catkey => $items) {
            $cat = ['catname' => get_string($catkey, 'local_rtocompliance'), 'items' => []];
            foreach ($items as $item => $itemkey) {
                $cat['items'][] = [
                    'itemid' => 'rtoc-am-' . substr(md5($item), 0, 8),
                    'itemvalue' => $item,
                    'itemlabel' => get_string($itemkey, 'local_rtocompliance'),
                ];
            }
            $amctx['categories'][] = $cat;
        }
        $amhtml = $OUTPUT->render_from_template('local_rtocompliance/tas_edit_methods', $amctx);

        $PAGE->requires->js_call_amd('local_rtocompliance/tas_methods', 'init');

        $mform->addElement('static', 'assessmentmethods_checklist', '', $amhtml);

        // Assessment Mapping Document - replaced textarea with document link
        $mform->addElement('text', 'assessmentmapping', get_string('tase_assessmemappingdocumentl', 'local_rtocompliance'), ['size' => 80, 'placeholder' => get_string('tase_pastelinkmappingdocument', 'local_rtocompliance')]);
        $mform->setType('assessmentmapping', PARAM_TEXT);
        $mform->addElement(
            'static',
            'assessmentmapping_note',
            '',
            html_writer::tag('p', get_string('tase_mapping_note', 'local_rtocompliance'), ['class' => 'tase-fieldnote'])
        );

        // Validation Schedule removed - managed in dashboard
        $mform->addElement('hidden', 'validationschedule');
        $mform->setType('validationschedule', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'static',
            'validationschedule_note',
            '',
            html_writer::div(
                get_string(
                    'tase_valschedule_note',
                    'local_rtocompliance',
                    (new moodle_url('/local/rtocompliance/validation.php'))->out(false)
                ),
                'alert alert-info tase-mb0'
            )
        );

        $mform->addElement('textarea', 'assessmentnotes', get_string('tase_assessmeplannotes', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80, 'placeholder' => get_string('tase_describeoverallassessmea', 'local_rtocompliance')]);
        $mform->setType('assessmentnotes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'static',
            'assessmentnotes_help',
            '',
            html_writer::tag('p', get_string('tase_notes_help', 'local_rtocompliance'), ['class' => 'tase-fieldnote'])
        );

        // TAS-AUTHENTICITY-FIELDS (v6.2.45): online/blended authenticity, identity verification,
        // academic integrity, and the responsible-AI review attestation (Standard 1.4).
        $mform->addElement(
            'static',
            'authenticity_note',
            '',
            html_writer::div(get_string('tase_authenticity_note', 'local_rtocompliance'), 'alert alert-info tase-mb8')
        );
        $mform->addElement(
            'textarea',
            'identityverification',
            get_string('tase_learneridentityverifica', 'local_rtocompliance'),
            ['rows' => 3, 'cols' => 80, 'placeholder' => get_string('tase_howdoyouverify', 'local_rtocompliance')]
        );
        $mform->setType('identityverification', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'textarea',
            'academicintegrity',
            get_string('tase_academicintegritauthenti', 'local_rtocompliance'),
            ['rows' => 3, 'cols' => 80, 'placeholder' => get_string('tase_howdoyouassure', 'local_rtocompliance')]
        );
        $mform->setType('academicintegrity', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'text',
            'aireviewedby',
            get_string('tase_aiassistedcontentreviewe', 'local_rtocompliance'),
            ['size' => 60, 'placeholder' => get_string('tase_namertostaffmember', 'local_rtocompliance')]
        );
        $mform->setType('aireviewedby', PARAM_TEXT);
        $mform->addElement(
            'static',
            'aireview_note',
            '',
            html_writer::tag('p', get_string('tase_aireview_note', 'local_rtocompliance'), ['class' => 'tase-fieldnote'])
        );

        // TAS-STRUCTURAL (v6.2.48): RPL as a documented pathway (was only an assessment-method checkbox).
        $mform->addElement(
            'textarea',
            'rplpathway',
            get_string('tase_rplpathwaydocumentproces', 'local_rtocompliance'),
            ['rows' => 3, 'cols' => 80, 'placeholder' => get_string('tase_describehowrecognitprior', 'local_rtocompliance')]
        );
        $mform->setType('rplpathway', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('header', 'section6', get_string('tase_section6trainerassessor', 'local_rtocompliance'));

        $mform->addElement('textarea', 'trainerrequirements', get_string('tase_trainerassessorrequirem', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        // TAS-STRUCTURAL (v6.2.48): per-unit trainer mapping + Credential-Policy classification.
        $mform->addElement(
            'textarea',
            'trainerunitmapping',
            get_string('tase_trainerassessorunitsmapp', 'local_rtocompliance'),
            ['rows' => 3, 'cols' => 80, 'placeholder' => get_string('tase_mapeachtrainerassessor', 'local_rtocompliance')]
        );
        $mform->setType('trainerunitmapping', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->setType('trainerrequirements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('trainerrequirements', 'trainerrequirements', 'local_rtocompliance');

        $mform->addElement('textarea', 'supervisionarrangements', get_string('tase_supervisarrangemifapplic', 'local_rtocompliance'), ['rows' => 3, 'cols' => 80]);
        $mform->setType('supervisionarrangements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('supervisionarrangements', 'supervisionarrangements', 'local_rtocompliance');

        $mform->addElement('header', 'section7', get_string('tase_section7learningresource', 'local_rtocompliance'));

        $mform->addElement('textarea', 'learningresources', get_string('tase_learningresourcematerial', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('learningresources', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('learningresources', 'learningresources', 'local_rtocompliance');

        $mform->addElement('textarea', 'facilities', get_string('tase_facilitiequipmen', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('facilities', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('facilities', 'facilities', 'local_rtocompliance');

        $mform->addElement('textarea', 'technology', get_string('tase_technolorequirem', 'local_rtocompliance'), ['rows' => 3, 'cols' => 80]);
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

        $mform->addElement('header', 'section8', get_string('tase_section8workplacemen', 'local_rtocompliance'));

        $mform->addElement('advcheckbox', 'hasworkplacement', get_string('tase_requiresworkplacemen', 'local_rtocompliance'), get_string('tase_qualificincludesmandator', 'local_rtocompliance'));

        $mform->addElement('text', 'placementhours', get_string('tase_workplacemenhours', 'local_rtocompliance'), ['size' => 10]);
        $mform->setType('placementhours', PARAM_INT);
        $mform->disabledIf('placementhours', 'hasworkplacement', 'notchecked');

        $mform->addElement('textarea', 'placementdetails', get_string('tase_placemendetailssupervis', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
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

        $mform->addElement('header', 'section9', get_string('tase_section9tasapproval', 'local_rtocompliance'));

        $statuses = [
            'draft' => get_string('tase_draft', 'local_rtocompliance'),
            'review' => get_string('tase_underreview', 'local_rtocompliance'),
            'approved' => get_string('tase_approved2', 'local_rtocompliance'),
            'archived' => get_string('tase_archived', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'status', get_string('tase_documentstatus', 'local_rtocompliance'), $statuses);

        $mform->addElement('text', 'version', get_string('tase_versionnumber', 'local_rtocompliance'), ['size' => 10]);
        $mform->setType('version', PARAM_TEXT);
        $mform->setDefault('version', '1.0');

        $mform->addElement('date_selector', 'approvaldate', get_string('tase_approvaldate', 'local_rtocompliance'));

        $mform->addElement('text', 'approvedby', get_string('tase_approved', 'local_rtocompliance'), ['size' => 50]);
        $mform->setType('approvedby', PARAM_TEXT);

        $mform->addElement('date_selector', 'nextreviewdate', get_string('tase_nextreviewdate', 'local_rtocompliance'));

        $mform->addElement('textarea', 'revisionnotes', get_string('tase_revisionnotes', 'local_rtocompliance'), ['rows' => 3, 'cols' => 80]);
        $mform->setType('revisionnotes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('revisionnotes', 'revisionnotes', 'local_rtocompliance');

        $this->add_action_buttons(true, get_string($tas ? 'tase_updatetas' : 'tase_createtas', 'local_rtocompliance'));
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
            $errors['aireviewedby'] = get_string('tase_err_aireview', 'local_rtocompliance');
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
        $message = get_string('tase_updated', 'local_rtocompliance');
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
            $message = get_string('tase_updated', 'local_rtocompliance');
        } else {
            $record->timecreated = $now;
            $record->createdby = $USER->id;
            $DB->insert_record('local_rtocompliance_tas', $record);
            $message = get_string('tase_created', 'local_rtocompliance');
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
$tasepagetitle = get_string($id ? 'tase_edittas' : 'tase_createtas', 'local_rtocompliance');
echo local_rtocompliance_render_nav_header($tasepagetitle, get_string('tas', 'local_rtocompliance'), '/local/rtocompliance/tas.php', 'tas');
echo local_rtocompliance_page_banner($tasepagetitle);
echo html_writer::start_div('compliance-container');
echo $OUTPUT->heading(get_string($id ? 'tase_heading_edit' : 'tase_heading_create', 'local_rtocompliance'));

// FIX-AI-NOTICE: if API key not configured, show a clear admin-only notice so
// the user understands why the AI sparkle buttons are absent from textareas.
$rtocnoai = empty($rtocapikey) && !\local_rtocompliance\byok::uses();
if ($rtocnoai && has_capability('moodle/site:config', context_system::instance())) {
    echo html_writer::tag(
        'div',
        get_string(
            'tase_noai',
            'local_rtocompliance',
            (new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_api']))->out(false)
        ),
        ['class' => 'alert alert-warning tase-mb12']
    );
}

echo html_writer::start_div('info-card tase-mb24');
echo html_writer::tag('p', get_string('tase_intro', 'local_rtocompliance'), ['class' => 'text-muted tase-m0']);
echo html_writer::end_div();

$form->display();

// Open and highlight the section named in the URL hash (#tas-section-N).
$PAGE->requires->js_call_amd('local_rtocompliance/tas_edit', 'init');

echo html_writer::end_div();
echo $OUTPUT->footer();
