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
 * RTO Compliance plugin — complaint_form.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

class complaint_form extends \moodleform {
    protected function definition() {
        global $CFG, $DB, $PAGE, $OUTPUT;
        $PAGE->requires->js_call_amd('local_rtocompliance/ai_resolution', 'init', [[
            'button' => 'rtoc-resolution-ai-btn',
            'status' => 'rtoc-resolution-ai-status',
            'target' => 'id_resolution',
            'contexttype' => 'complaint',
            'fields' => [
                'category' => 'select[name="category"]',
                'subcategory' => 'select[name="subcategory"]',
                'subject' => 'input[name="subject"]',
                'description' => '#id_description',
                'priority' => 'select[name="priority"]',
                'status' => 'select[name="status"]',
            ],
        ]]);
        $mform = $this->_form;
        $complaint = $this->_customdata['complaint'] ?? null;

        $mform->addElement('header', 'complaintdetails', get_string('complaint_details', 'local_rtocompliance'));
        $mform->addHelpButton('complaintdetails', 'complaint_header', 'local_rtocompliance');

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('text', 'reference', get_string('complaint_reference', 'local_rtocompliance'), ['size' => 30, 'maxlength' => 30]);
        $mform->setType('reference', PARAM_TEXT);
        $mform->addRule('reference', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('reference', 'complaint_reference', 'local_rtocompliance');

        $typeoptions = [
            'student' => get_string('complainant_student', 'local_rtocompliance'),
            'employer' => get_string('complainant_employer', 'local_rtocompliance'),
            'public' => get_string('complainant_public', 'local_rtocompliance'),
            'anonymous' => get_string('complainant_anonymous', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'complainanttype', get_string('complainant_type', 'local_rtocompliance'), $typeoptions);
        $mform->addHelpButton('complainanttype', 'complainanttype', 'local_rtocompliance');
        $mform->setDefault('complainanttype', 'student');

        $mform->addElement('advcheckbox', 'isanonymous', get_string('is_anonymous', 'local_rtocompliance'));
        $mform->setDefault('isanonymous', 0);
        $mform->addHelpButton('isanonymous', 'isanonymous', 'local_rtocompliance');

        $mform->addElement('text', 'complainantname', get_string('complainant_name', 'local_rtocompliance'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('complainantname', PARAM_TEXT);
        $mform->hideIf('complainantname', 'isanonymous', 'checked');
        $mform->addHelpButton('complainantname', 'complainantname', 'local_rtocompliance');

        $mform->addElement('text', 'complainantemail', get_string('complainant_email', 'local_rtocompliance'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('complainantemail', PARAM_EMAIL);
        $mform->hideIf('complainantemail', 'isanonymous', 'checked');
        $mform->addHelpButton('complainantemail', 'complainantemail', 'local_rtocompliance');

        $mform->addElement('text', 'complainantphone', get_string('complainant_phone', 'local_rtocompliance'), ['size' => 20, 'maxlength' => 30]);
        $mform->setType('complainantphone', PARAM_TEXT);
        $mform->hideIf('complainantphone', 'isanonymous', 'checked');
        $mform->addHelpButton('complainantphone', 'complainantphone', 'local_rtocompliance');

        $mform->addElement('header', 'issueinformation', get_string('issue_information', 'local_rtocompliance'));
        $mform->addHelpButton('issueinformation', 'issueinformation_header', 'local_rtocompliance');

        $categoryoptions = [
            'training' => get_string('category_training', 'local_rtocompliance'),
            'assessment' => get_string('category_assessment', 'local_rtocompliance'),
            'service' => get_string('category_service', 'local_rtocompliance'),
            'conduct' => get_string('category_conduct', 'local_rtocompliance'),
            'facilities' => get_string('category_facilities', 'local_rtocompliance'),
            'other' => get_string('category_other', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'category', get_string('complaint_category', 'local_rtocompliance'), $categoryoptions);
        $mform->addRule('category', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('category', 'complaint_category', 'local_rtocompliance');

        $subcategoryoptions = ['' => get_string('choosedots')];
        foreach (
            [
                'training_quality', 'training_content', 'training_delivery', 'training_schedule',
                'assessment_fairness', 'assessment_feedback', 'assessment_timing', 'assessment_methods',
                'service_communication', 'service_admin', 'service_support', 'service_fees',
                'conduct_staff', 'conduct_student', 'conduct_discrimination',
                'facilities_equipment', 'facilities_access', 'facilities_safety', 'other',
            ] as $sub
        ) {
            $subcategoryoptions[$sub] = get_string('kcmp_f_sub_' . $sub, 'local_rtocompliance');
        }
        $mform->addElement('select', 'subcategory', get_string('complaint_subcategory', 'local_rtocompliance'), $subcategoryoptions);
        $mform->addHelpButton('subcategory', 'complaint_subcategory', 'local_rtocompliance');

        $mform->addElement('text', 'subject', get_string('complaint_subject', 'local_rtocompliance'), ['size' => 80, 'maxlength' => 255]);
        $mform->setType('subject', PARAM_TEXT);
        $mform->addRule('subject', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('subject', 'complaint_subject', 'local_rtocompliance');

        $mform->addElement('textarea', 'description', get_string('complaint_description', 'local_rtocompliance'), ['rows' => 8, 'cols' => 80]);
        $mform->setType('description', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addRule('description', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('description', 'complaint_description', 'local_rtocompliance');

        // Standard 2.7 procedural fairness: respondent and opportunity to respond.
        $mform->addElement('text', 'respondentname', get_string('kcmp_f_respondentname', 'local_rtocompliance'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('respondentname', PARAM_TEXT);

        $mform->addElement('textarea', 'respondentresponse', get_string('kcmp_f_respondentresponse', 'local_rtocompliance'), ['rows' => 5, 'cols' => 80]);
        $mform->setType('respondentresponse', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $priorityoptions = [
            'low' => get_string('priority_low', 'local_rtocompliance'),
            'medium' => get_string('priority_medium', 'local_rtocompliance'),
            'high' => get_string('priority_high', 'local_rtocompliance'),
            'critical' => get_string('priority_critical', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'priority', get_string('priority', 'local_rtocompliance'), $priorityoptions);
        $mform->setDefault('priority', 'medium');
        $mform->addHelpButton('priority', 'complaint_priority', 'local_rtocompliance');

        $statusoptions = [
            'received' => get_string('status_received', 'local_rtocompliance'),
            'investigating' => get_string('status_investigating', 'local_rtocompliance'),
            'resolved' => get_string('status_resolved', 'local_rtocompliance'),
            'closed' => get_string('status_closed', 'local_rtocompliance'),
            'withdrawn' => get_string('status_withdrawn', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'status', get_string('status', 'local_rtocompliance'), $statusoptions);
        $mform->setDefault('status', 'received');
        $mform->addHelpButton('status', 'complaint_status', 'local_rtocompliance');

        $useroptions = ['' => get_string('choosedots')];
        $managers = $DB->get_records_sql(
            "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email,
                    u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
             FROM {user} u
             JOIN {role_assignments} ra ON ra.userid = u.id
             JOIN {role} r ON r.id = ra.roleid
             WHERE u.deleted = 0 AND u.suspended = 0 
             AND r.shortname IN ('manager', 'editingteacher', 'coursecreator')
             ORDER BY u.lastname, u.firstname",
            [],
            0,
            200
        );
        foreach ($managers as $u) {
            $useroptions[$u->id] = fullname($u) . ' (' . $u->email . ')';
        }
        $mform->addElement('select', 'assignedto', get_string('assigned_to', 'local_rtocompliance'), $useroptions);
        $mform->addHelpButton('assignedto', 'complaint_assignedto', 'local_rtocompliance');

        $mform->addElement('date_selector', 'datereceived', get_string('date_received', 'local_rtocompliance'));
        $mform->addRule('datereceived', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('datereceived', 'datereceived', 'local_rtocompliance');

        $mform->addElement('date_selector', 'targetresolutiondate', get_string('target_resolution_date', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('targetresolutiondate', 'targetresolutiondate', 'local_rtocompliance');

        $mform->addElement('header', 'resolutiondetails', get_string('resolution_details', 'local_rtocompliance'));
        $mform->addHelpButton('resolutiondetails', 'resolutiondetails_header', 'local_rtocompliance');

        $mform->addElement('date_selector', 'dateacknowledged', get_string('date_acknowledged', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('dateacknowledged', 'dateacknowledged', 'local_rtocompliance');

        $mform->addElement('date_selector', 'actualresolutiondate', get_string('actual_resolution_date', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('actualresolutiondate', 'actualresolutiondate', 'local_rtocompliance');

        // Standard 2.7 procedural fairness: outcome communicated to all parties.
        $mform->addElement('date_selector', 'dateoutcomecommunicated', get_string('kcmp_f_dateoutcomecommunicated', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement('textarea', 'resolution', get_string('resolution', 'local_rtocompliance'), ['rows' => 5, 'cols' => 80]);
        $mform->setType('resolution', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('resolution', 'resolution', 'local_rtocompliance');

        $mform->addElement('html', $OUTPUT->render_from_template('local_rtocompliance/complaint_form_ai', [
            'buttonid' => 'rtoc-resolution-ai-btn',
            'statusid' => 'rtoc-resolution-ai-status',
        ]));

        $satisfactoryoptions = [
            '' => get_string('choosedots'),
            '1' => get_string('yes'),
            '0' => get_string('no'),
        ];
        $mform->addElement('select', 'outcomesatisfactory', get_string('outcome_satisfactory', 'local_rtocompliance'), $satisfactoryoptions);
        $mform->addHelpButton('outcomesatisfactory', 'outcomesatisfactory', 'local_rtocompliance');

        $mform->addElement('advcheckbox', 'issystemic', get_string('is_systemic', 'local_rtocompliance'));
        $mform->setDefault('issystemic', 0);
        $mform->addHelpButton('issystemic', 'issystemic', 'local_rtocompliance');

        $mform->addElement('header', 'additionalinfo', get_string('additional_information', 'local_rtocompliance'));

        $mform->addElement('textarea', 'notes', get_string('notes', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('notes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('notes', 'complaint_notes', 'local_rtocompliance');

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        global $DB;

        if (!empty($data['id'])) {
            $existing = $DB->get_record('local_rtocompliance_complaints', ['reference' => $data['reference']]);
            if ($existing && $existing->id != $data['id']) {
                $errors['reference'] = get_string('error_duplicate_reference', 'local_rtocompliance');
            }
        } else {
            if ($DB->record_exists('local_rtocompliance_complaints', ['reference' => $data['reference']])) {
                $errors['reference'] = get_string('error_duplicate_reference', 'local_rtocompliance');
            }
        }

        return $errors;
    }
}
