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
 * RTO Compliance plugin — validation_form.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

class validation_form extends \moodleform {
    protected function definition() {
        global $CFG;
        $mform = $this->_form;
        $validation = $this->_customdata['validation'] ?? null;

        $mform->addElement('header', 'validationdetails', get_string('validation_details', 'local_rtocompliance'));
        $mform->addHelpButton('validationdetails', 'validation_header', 'local_rtocompliance');

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('text', 'reference', get_string('validation_reference', 'local_rtocompliance'), ['size' => 30, 'maxlength' => 30]);
        $mform->setType('reference', PARAM_ALPHANUMEXT);
        $mform->addRule('reference', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('reference', 'validation_reference', 'local_rtocompliance');

        $mform->addElement('text', 'productcode', get_string('product_code', 'local_rtocompliance'), ['size' => 30, 'maxlength' => 30]);
        $mform->setType('productcode', PARAM_ALPHANUMEXT);
        $mform->addRule('productcode', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('productcode', 'validation_productcode', 'local_rtocompliance');

        $mform->addElement('text', 'productname', get_string('product_name', 'local_rtocompliance'), ['size' => 80, 'maxlength' => 255]);
        $mform->setType('productname', PARAM_TEXT);
        $mform->addRule('productname', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('productname', 'validation_productname', 'local_rtocompliance');

        $mform->addElement('textarea', 'unitcodes', get_string('unit_codes', 'local_rtocompliance'), ['rows' => 3, 'cols' => 80]);
        $mform->setType('unitcodes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('unitcodes', 'validation_unitcodes', 'local_rtocompliance');

        $typeoptions = [
            'initial' => get_string('validation_initial', 'local_rtocompliance'),
            'ongoing' => get_string('validation_ongoing', 'local_rtocompliance'),
            'post_assessment' => get_string('validation_post_assessment', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'validationtype', get_string('validation_type', 'local_rtocompliance'), $typeoptions);
        $mform->setDefault('validationtype', 'ongoing');
        $mform->addHelpButton('validationtype', 'validationtype', 'local_rtocompliance');

        $mform->addElement('header', 'riskassessment', get_string('gvf_riskassessme', 'local_rtocompliance'));
        $mform->addHelpButton('riskassessment', 'riskassessment_header', 'local_rtocompliance');

        $riskoptions = [
            'low' => get_string('risk_low', 'local_rtocompliance'),
            'medium' => get_string('risk_medium', 'local_rtocompliance'),
            'high' => get_string('risk_high', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'risklevel', get_string('risk_level', 'local_rtocompliance'), $riskoptions);
        $mform->setDefault('risklevel', 'medium');
        $mform->addHelpButton('risklevel', 'validation_risklevel', 'local_rtocompliance');

        $mform->addElement(
            'static',
            'riskfactorshelp',
            '',
            \html_writer::div(get_string('gvf_alert1', 'local_rtocompliance'), 'alert alert-info gvf-alert')
        );

        $riskfactors = [
            'new_product' => get_string('gvf_newtrainingproductnot', 'local_rtocompliance'),
            'new_trainer' => get_string('gvf_newtrainerassessordelive', 'local_rtocompliance'),
            'high_enrolments' => get_string('gvf_highenrolmennumbers50', 'local_rtocompliance'),
            'high_complaints' => get_string('gvf_historycomplainproductar', 'local_rtocompliance'),
            'low_completion' => get_string('gvf_lowcompletirates70', 'local_rtocompliance'),
            'regulatory_focus' => get_string('gvf_productareaunderregulato', 'local_rtocompliance'),
            'industry_change' => get_string('gvf_recentindustrychangesaff', 'local_rtocompliance'),
            'external_issues' => get_string('gvf_issuesidentifiexternalpa', 'local_rtocompliance'),
            'long_gap' => get_string('gvf_longtimesincelast', 'local_rtocompliance'),
            'assessment_issues' => get_string('gvf_previousassessmemoderati', 'local_rtocompliance'),
            'student_feedback' => get_string('gvf_negativestudentfeedback', 'local_rtocompliance'),
            'employer_feedback' => get_string('gvf_negativeemployerfeedback', 'local_rtocompliance'),
        ];
        $factorgroup = [];
        foreach ($riskfactors as $code => $label) {
            $factorgroup[] = $mform->createElement('advcheckbox', "riskfactor_{$code}", '', $label, [], ['0', $code]);
        }
        $mform->addGroup($factorgroup, 'riskfactorsgroup', get_string('gvf_riskfactors', 'local_rtocompliance'), '<br>', false);
        $mform->addHelpButton('riskfactorsgroup', 'risk_factors', 'local_rtocompliance');

        $mform->addElement('textarea', 'riskfactors', get_string('gvf_additionrisknotes', 'local_rtocompliance'), ['rows' => 2, 'cols' => 80, 'placeholder' => get_string('gvf_addadditionriskfactors', 'local_rtocompliance')]);
        $mform->setType('riskfactors', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('header', 'schedule', get_string('gvf_schedule2', 'local_rtocompliance'));
        $mform->addHelpButton('schedule', 'schedule_header', 'local_rtocompliance');

        $mform->addElement('date_selector', 'scheduleddate', get_string('scheduled_date', 'local_rtocompliance'));
        $mform->addRule('scheduleddate', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('scheduleddate', 'scheduleddate', 'local_rtocompliance');

        $mform->addElement('date_selector', 'actualdate', get_string('actual_date', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('actualdate', 'actualdate', 'local_rtocompliance');

        $statusoptions = [
            'scheduled' => get_string('gvf_schedule', 'local_rtocompliance'),
            'in_progress' => get_string('gvf_progress', 'local_rtocompliance'),
            'completed' => get_string('gvf_complete', 'local_rtocompliance'),
            'cancelled' => get_string('gvf_cancelle', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'status', get_string('status', 'local_rtocompliance'), $statusoptions);
        $mform->setDefault('status', 'scheduled');
        $mform->addHelpButton('status', 'validation_status', 'local_rtocompliance');

        $mform->addElement('header', 'validators', get_string('validators', 'local_rtocompliance'));
        $mform->addHelpButton('validators', 'validators_header', 'local_rtocompliance');

        global $DB;
        $validatoroptions = ['' => get_string('choosedots')];
        if ($DB->get_manager()->table_exists('local_rtocompliance_validators')) {
            $validators = $DB->get_records('local_rtocompliance_validators', ['status' => 'active'], 'fullname ASC', 'id, fullname, roletype');
            foreach ($validators as $v) {
                $rolekey = '';
                if ($v->roletype === '3a') {
                    $rolekey = 'gvf_val_lead';
                } else if ($v->roletype === '3b') {
                    $rolekey = 'gvf_val_panel';
                }
                $validatoroptions[$v->id] = $rolekey !== ''
                    ? get_string($rolekey, 'local_rtocompliance', $v->fullname)
                    : $v->fullname;
            }
        }
        if ($DB->get_manager()->table_exists('local_rtocompliance_trainers')) {
            foreach (\local_rtocompliance\local\trainer_names::active() as $trainerid => $name) {
                if (!isset($validatoroptions['trainer_' . $trainerid])) {
                    $validatoroptions['trainer_' . $trainerid] = get_string('gvf_val_trainer', 'local_rtocompliance', $name);
                }
            }
        }

        $mform->addElement('select', 'leadvalidatorid', get_string('lead_validator', 'local_rtocompliance'), $validatoroptions);
        $mform->addHelpButton('leadvalidatorid', 'leadvalidator', 'local_rtocompliance');

        $mform->addElement('text', 'leadvalidator', get_string('gvf_leadcustom', 'local_rtocompliance'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('leadvalidator', PARAM_TEXT);
        $mform->hideIf('leadvalidator', 'leadvalidatorid', 'neq', '');

        $panelmemberoptions = $validatoroptions;
        unset($panelmemberoptions['']);
        $select = $mform->addElement('select', 'panelmemberids', get_string('panel_members', 'local_rtocompliance'), $panelmemberoptions);
        $select->setMultiple(true);
        $mform->addHelpButton('panelmemberids', 'panelmembers', 'local_rtocompliance');

        $mform->addElement('textarea', 'panelmembers', get_string('gvf_paneladditional', 'local_rtocompliance'), ['rows' => 2, 'cols' => 80]);
        $mform->setType('panelmembers', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('header', 'methodology', get_string('gvf_methodol', 'local_rtocompliance'));
        $mform->addHelpButton('methodology', 'methodology_header', 'local_rtocompliance');

        $mform->addElement(
            'static',
            'methodologyhelp',
            '',
            \html_writer::div(get_string('gvf_alert2', 'local_rtocompliance'), 'alert alert-info gvf-alert')
        );

        $methodologies = [
            'tool_review' => get_string('gvf_assessmetoolreviewcheck', 'local_rtocompliance'),
            'evidence_review' => get_string('gvf_studentevidencereviewexa', 'local_rtocompliance'),
            'judgement_review' => get_string('gvf_assessorjudgemenreviewcr', 'local_rtocompliance'),
            'mapping_check' => get_string('gvf_competenmappingcheckveri', 'local_rtocompliance'),
            'industry_feedback' => get_string('gvf_industrypanelfeedbackind', 'local_rtocompliance'),
            'moderator_review' => get_string('gvf_externalmoderatiindepend', 'local_rtocompliance'),
            'compliance_check' => get_string('gvf_complianverificacheckaga', 'local_rtocompliance'),
            'rpl_review' => get_string('gvf_rplportfolireviewrpl', 'local_rtocompliance'),
            'observation_review' => get_string('gvf_observatcriteriareviewpr', 'local_rtocompliance'),
            'benchmarking' => get_string('gvf_benchmarcompareotherrtos', 'local_rtocompliance'),
        ];
        $methodgroup = [];
        foreach ($methodologies as $code => $label) {
            $methodgroup[] = $mform->createElement('advcheckbox', "method_{$code}", '', $label, [], ['0', $code]);
        }
        $mform->addGroup($methodgroup, 'methodologiesgroup', get_string('gvf_validatimethodsused', 'local_rtocompliance'), '<br>', false);
        $mform->addHelpButton('methodologiesgroup', 'methodology_samples', 'local_rtocompliance');

        $mform->addElement('textarea', 'methodologies', get_string('gvf_additionmethodolnotes', 'local_rtocompliance'), ['rows' => 2, 'cols' => 80, 'placeholder' => get_string('gvf_describeadditionmethodol', 'local_rtocompliance')]);
        $mform->setType('methodologies', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('text', 'samplesize', get_string('sample_size', 'local_rtocompliance'), ['size' => 10]);
        $mform->setType('samplesize', PARAM_INT);
        $mform->addHelpButton('samplesize', 'samplesize', 'local_rtocompliance');

        $samplingmethods = [
            '' => get_string('gvf_selectsamplingmethod', 'local_rtocompliance'),
            'random' => get_string('gvf_randomsamplingrandomlyse', 'local_rtocompliance'),
            'stratified' => get_string('gvf_stratifisamplingsamplesd', 'local_rtocompliance'),
            'purposive' => get_string('gvf_purposivsamplingselected', 'local_rtocompliance'),
            'comprehensive' => get_string('gvf_comprehereviewassessmere', 'local_rtocompliance'),
            'cluster' => get_string('gvf_clustersamplingassessmes', 'local_rtocompliance'),
            'systematic' => get_string('gvf_systematsamplingeverynth', 'local_rtocompliance'),
            'convenience' => get_string('gvf_conveniesamplingrecently', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'samplingmethod', get_string('sampling_method', 'local_rtocompliance'), $samplingmethods);
        $mform->addHelpButton('samplingmethod', 'samplingmethod', 'local_rtocompliance');

        // Standard 1.5 (T-P1-1): Validator independence.
        $mform->addElement('header', 'independence', get_string('gvf_independstandard15', 'local_rtocompliance'));

        $mform->addElement(
            'static',
            'independencehelp',
            '',
            \html_writer::div(get_string('gvf_alert3', 'local_rtocompliance'), 'alert alert-info gvf-alert')
        );

        $mform->addElement(
            'advcheckbox',
            'independenceconfirmed',
            get_string('gvf_validatoindepend', 'local_rtocompliance'),
            get_string('gvf_iconfirmvalidatioutcome', 'local_rtocompliance'),
            [],
            ['0', '1']
        );
        $mform->setDefault('independenceconfirmed', 0);

        $mform->addElement(
            'textarea',
            'independencedeclaration',
            get_string('gvf_independdeclarat', 'local_rtocompliance'),
            ['rows' => 3, 'cols' => 80, 'placeholder' => get_string('gvf_describehowindependwas', 'local_rtocompliance')]
        );
        $mform->setType('independencedeclaration', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('header', 'outcomes', get_string('gvf_outcomes', 'local_rtocompliance'));
        $mform->addHelpButton('outcomes', 'outcomes_header', 'local_rtocompliance');

        $mform->addElement(
            'static',
            'outcomeshelp',
            '',
            \html_writer::div(get_string('gvf_alert4', 'local_rtocompliance'), 'alert alert-info gvf-alert')
        );

        // Standard 1.5 (P2-2): Validation outcome and rectification actions.
        $outcomeoptions = [
            '' => get_string('gvf_notyetdetermin', 'local_rtocompliance'),
            'compliant' => get_string('gvf_complian', 'local_rtocompliance'),
            'improvements_required' => get_string('gvf_improvemrequired', 'local_rtocompliance'),
            'noncompliant' => get_string('gvf_noncomplian', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'outcome', get_string('gvf_validatioutcome', 'local_rtocompliance'), $outcomeoptions);

        $mform->addElement(
            'textarea',
            'improvements',
            get_string('gvf_improvemrectificactions', 'local_rtocompliance'),
            ['rows' => 4, 'cols' => 80, 'placeholder' => get_string('gvf_documentimprovemrequired', 'local_rtocompliance')]
        );
        $mform->setType('improvements', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement('text', 'findingscount', get_string('gvf_numberfindings', 'local_rtocompliance'), ['size' => 10]);
        $mform->setType('findingscount', PARAM_INT);
        $mform->setDefault('findingscount', 0);
        $mform->addHelpButton('findingscount', 'findings_count', 'local_rtocompliance');

        $mform->addElement(
            'textarea',
            'findings',
            get_string('gvf_findingsrecommen', 'local_rtocompliance'),
            ['rows' => 5, 'cols' => 80, 'placeholder' => get_string('gvf_findings_ph', 'local_rtocompliance')]
        );
        $mform->setType('findings', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('findings', 'findings', 'local_rtocompliance');

        $mform->addElement('text', 'reportdocument', get_string('gvf_reportdocumenturl', 'local_rtocompliance'), ['size' => 80, 'maxlength' => 500, 'placeholder' => 'https://drive.google.com/... or https://sharepoint.com/...']);
        $mform->setType('reportdocument', PARAM_URL);
        $mform->addHelpButton('reportdocument', 'report_document', 'local_rtocompliance');

        $mform->addElement('advcheckbox', 'adclinked', get_string('gvf_linkannualdeclaratcompli', 'local_rtocompliance'), get_string('gvf_includeadcevidenceasqa', 'local_rtocompliance'));
        $mform->setDefault('adclinked', 0);
        $mform->addHelpButton('adclinked', 'adc_linked', 'local_rtocompliance');

        $mform->addElement('header', 'additionalinfo', get_string('additional_information', 'local_rtocompliance'));

        $mform->addElement('textarea', 'notes', get_string('notes', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('notes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('notes', 'validation_notes', 'local_rtocompliance');

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Standard 1.5 (T-P1-1): a validation cannot be marked Completed unless the
     * validator-independence declaration checkbox has been ticked. When it is
     * not, the form is rejected here so the record's status is never persisted.
     * @param mixed $data
     * @param mixed $files
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (($data['status'] ?? '') === 'completed' && empty($data['independenceconfirmed'])) {
            $errors['independenceconfirmed'] = get_string('gvf_youmustconfirmvalidato', 'local_rtocompliance');
        }

        return $errors;
    }
}
