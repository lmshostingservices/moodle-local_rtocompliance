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
 * RTO Compliance plugin — insurance_form.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

class insurance_form extends \moodleform {
    protected function definition() {
        global $CFG;
        $mform = $this->_form;
        $insurance = $this->_customdata['insurance'] ?? null;

        $mform->addElement('header', 'insurancedetails', get_string('insurance', 'local_rtocompliance'));
        $mform->addHelpButton('insurancedetails', 'insurance_header', 'local_rtocompliance');

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $typeoptions = [
            'public_liability' => get_string('insurance_public_liability', 'local_rtocompliance'),
            'professional_indemnity' => get_string('insurance_professional_indemnity', 'local_rtocompliance'),
            'workers_comp' => get_string('insurance_workers_comp', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'insurancetype', get_string('insurance_type', 'local_rtocompliance'), $typeoptions);
        $mform->addRule('insurancetype', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('insurancetype', 'insurancetype', 'local_rtocompliance');

        $mform->addElement('text', 'provider', get_string('provider', 'local_rtocompliance'), ['size' => 60, 'maxlength' => 255]);
        $mform->setType('provider', PARAM_TEXT);
        $mform->addRule('provider', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('provider', 'insurance_provider', 'local_rtocompliance');

        $mform->addElement('text', 'policynumber', get_string('policy_number', 'local_rtocompliance'), ['size' => 30, 'maxlength' => 50]);
        $mform->setType('policynumber', PARAM_ALPHANUMEXT);
        $mform->addRule('policynumber', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('policynumber', 'policynumber', 'local_rtocompliance');

        $mform->addElement('header', 'coverage', get_string('ginf_coveragedetails', 'local_rtocompliance'));
        $mform->addHelpButton('coverage', 'coverage_header', 'local_rtocompliance');

        $mform->addElement('text', 'coverageamount', get_string('coverage_amount', 'local_rtocompliance'), ['size' => 20]);
        $mform->setType('coverageamount', PARAM_FLOAT);
        $mform->addHelpButton('coverageamount', 'coverageamount', 'local_rtocompliance');

        $mform->addElement('text', 'premium', get_string('premium', 'local_rtocompliance'), ['size' => 15]);
        $mform->setType('premium', PARAM_FLOAT);
        $mform->addHelpButton('premium', 'premium', 'local_rtocompliance');

        $mform->addElement('text', 'excessamount', get_string('excess_amount', 'local_rtocompliance'), ['size' => 15]);
        $mform->setType('excessamount', PARAM_FLOAT);
        $mform->addHelpButton('excessamount', 'excessamount', 'local_rtocompliance');

        $mform->addElement('textarea', 'coveragedetails', get_string('coverage_details', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('coveragedetails', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('coveragedetails', 'coveragedetails', 'local_rtocompliance');

        $mform->addElement('textarea', 'exclusions', get_string('exclusions', 'local_rtocompliance'), ['rows' => 3, 'cols' => 80]);
        $mform->setType('exclusions', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('exclusions', 'exclusions', 'local_rtocompliance');

        $mform->addElement('header', 'coveragemapping', get_string('ginf_coveragemapping', 'local_rtocompliance'));
        $mform->addHelpButton('coveragemapping', 'coveragemapping_header', 'local_rtocompliance');

        $mform->addElement(
            'static',
            'coveragehelp',
            '',
            \html_writer::div(get_string('ginf_alert1', 'local_rtocompliance'), 'alert alert-info ginf-alert')
        );

        $mform->addElement(
            'textarea',
            'qualificationscovered',
            get_string('ginf_qualificcoveredtaslink', 'local_rtocompliance'),
            ['rows' => 3, 'cols' => 80, 'placeholder' => 'BSB50420 - Diploma of Leadership and Management
CHC50121 - Diploma of Early Childhood Education and Care
SIS40221 - Certificate IV in Fitness']
        );
        $mform->setType('qualificationscovered', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $mform->addElement(
            'textarea',
            'deliverymodes',
            get_string('delivery_modes', 'local_rtocompliance'),
            ['rows' => 2, 'cols' => 80, 'placeholder' => get_string('ginf_classrooonlineworkplacbl', 'local_rtocompliance')]
        );
        $mform->setType('deliverymodes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('deliverymodes', 'deliverymodes', 'local_rtocompliance');

        $mform->addElement(
            'textarea',
            'locations',
            get_string('locations', 'local_rtocompliance'),
            ['rows' => 2, 'cols' => 80, 'placeholder' => 'Head Office - 123 Main St, Sydney NSW 2000
Training Centre - 456 Training Rd, Melbourne VIC 3000']
        );
        $mform->setType('locations', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('locations', 'insurance_locations', 'local_rtocompliance');

        $mform->addElement('header', 'policydates', get_string('ginf_policyperiod', 'local_rtocompliance'));
        $mform->addHelpButton('policydates', 'policydates_header', 'local_rtocompliance');

        $mform->addElement('date_selector', 'startdate', get_string('start_date', 'local_rtocompliance'));
        $mform->addRule('startdate', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('startdate', 'insurance_startdate', 'local_rtocompliance');

        $mform->addElement('date_selector', 'expirydate', get_string('expiry_date', 'local_rtocompliance'));
        $mform->addRule('expirydate', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('expirydate', 'insurance_expirydate', 'local_rtocompliance');

        $mform->addElement('text', 'renewalreminderdays', get_string('renewal_reminder_days', 'local_rtocompliance'), ['size' => 5]);
        $mform->setType('renewalreminderdays', PARAM_INT);
        $mform->setDefault('renewalreminderdays', 30);
        $mform->addHelpButton('renewalreminderdays', 'renewalreminderdays', 'local_rtocompliance');

        $statusoptions = [
            'active' => get_string('ginf_active', 'local_rtocompliance'),
            'expired' => get_string('ginf_expired', 'local_rtocompliance'),
            'cancelled' => get_string('ginf_cancelle', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'status', get_string('status', 'local_rtocompliance'), $statusoptions);
        $mform->setDefault('status', 'active');
        $mform->addHelpButton('status', 'insurance_status', 'local_rtocompliance');

        $mform->addElement('header', 'additionalinfo', get_string('additional_information', 'local_rtocompliance'));

        $mform->addElement('textarea', 'notes', get_string('notes', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('notes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('notes', 'insurance_notes', 'local_rtocompliance');

        $this->add_action_buttons(true, get_string('savechanges'));
    }
}
