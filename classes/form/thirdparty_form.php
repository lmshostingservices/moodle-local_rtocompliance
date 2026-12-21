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
 * RTO Compliance plugin — thirdparty_form.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

class thirdparty_form extends \moodleform {
    protected function definition() {
        global $CFG;
        $mform = $this->_form;
        $arrangement = $this->_customdata['arrangement'] ?? null;

        $mform->addElement('header', 'organisationdetails', get_string('thirdparty_details', 'local_rtocompliance'));
        $mform->addHelpButton('organisationdetails', 'thirdparty_header', 'local_rtocompliance');

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('text', 'organisationname', get_string('organisation_name', 'local_rtocompliance'), ['size' => 60, 'maxlength' => 255]);
        $mform->setType('organisationname', PARAM_TEXT);
        $mform->addRule('organisationname', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('organisationname', 'organisationname', 'local_rtocompliance');

        $mform->addElement('text', 'tradingname', get_string('trading_name', 'local_rtocompliance'), ['size' => 60, 'maxlength' => 255]);
        $mform->setType('tradingname', PARAM_TEXT);
        $mform->addHelpButton('tradingname', 'tradingname', 'local_rtocompliance');

        $mform->addElement('text', 'abn', get_string('abn', 'local_rtocompliance'), ['size' => 20, 'maxlength' => 11]);
        $mform->setType('abn', PARAM_ALPHANUMEXT);
        $mform->addHelpButton('abn', 'abn', 'local_rtocompliance');

        $typeoptions = [
            'partnership' => get_string('arrangement_partnership', 'local_rtocompliance'),
            'subcontract' => get_string('arrangement_subcontract', 'local_rtocompliance'),
            'auspice' => get_string('arrangement_auspice', 'local_rtocompliance'),
            'venue' => get_string('arrangement_venue', 'local_rtocompliance'),
            'recruitment' => get_string('gtpf_recruitmbrokeragagent', 'local_rtocompliance'),
            'employer_host' => get_string('gtpf_employerhostworkplactrai', 'local_rtocompliance'),
            'licensing' => get_string('gtpf_licensinfranchisarrangem', 'local_rtocompliance'),
            'assessment_only' => get_string('gtpf_assessmeservicesonly', 'local_rtocompliance'),
            'rpl_services' => get_string('gtpf_rplassessmeservices', 'local_rtocompliance'),
            'resource_development' => get_string('gtpf_trainingresourcedevelopm', 'local_rtocompliance'),
            'online_platform' => get_string('gtpf_onlinelmsplatformprovide', 'local_rtocompliance'),
            'other' => get_string('gtpf_otherspecifynotes', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'arrangementtype', get_string('arrangement_type', 'local_rtocompliance'), $typeoptions);
        $mform->addRule('arrangementtype', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('arrangementtype', 'arrangementtype', 'local_rtocompliance');

        $mform->addElement('header', 'contactinfo', get_string('contactdetails', 'local_rtocompliance'));
        $mform->addHelpButton('contactinfo', 'contactinfo_header', 'local_rtocompliance');

        $mform->addElement('text', 'contactname', get_string('contact_name', 'local_rtocompliance'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('contactname', PARAM_TEXT);
        $mform->addHelpButton('contactname', 'contactname', 'local_rtocompliance');

        $mform->addElement('text', 'contactemail', get_string('contact_email', 'local_rtocompliance'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('contactemail', PARAM_EMAIL);
        $mform->addHelpButton('contactemail', 'contactemail', 'local_rtocompliance');

        $mform->addElement('text', 'contactphone', get_string('contact_phone', 'local_rtocompliance'), ['size' => 20, 'maxlength' => 30]);
        $mform->setType('contactphone', PARAM_TEXT);
        $mform->addHelpButton('contactphone', 'contactphone', 'local_rtocompliance');

        $mform->addElement('header', 'agreementinfo', get_string('gtpf_agreemendetails', 'local_rtocompliance'));
        $mform->addHelpButton('agreementinfo', 'agreementinfo_header', 'local_rtocompliance');

        $mform->addElement('date_selector', 'agreementstartdate', get_string('agreement_start_date', 'local_rtocompliance'));
        $mform->addRule('agreementstartdate', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('agreementstartdate', 'agreementstartdate', 'local_rtocompliance');

        $mform->addElement('date_selector', 'agreementenddate', get_string('agreement_end_date', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('agreementenddate', 'agreementenddate', 'local_rtocompliance');

        $mform->addElement('textarea', 'qualificationscovered', get_string('qualifications_covered', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('qualificationscovered', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('qualificationscovered', 'qualificationscovered', 'local_rtocompliance');

        $mform->addElement('header', 'asqanotification', get_string('gtpf_asqanotifica30day', 'local_rtocompliance'));
        $mform->addHelpButton('asqanotification', 'asqanotification_header', 'local_rtocompliance');

        $mform->addElement('advcheckbox', 'asqanotified', get_string('asqa_notified', 'local_rtocompliance'));
        $mform->setDefault('asqanotified', 0);
        $mform->addHelpButton('asqanotified', 'asqanotified', 'local_rtocompliance');

        $mform->addElement('date_selector', 'asqanotificationdate', get_string('asqa_notification_date', 'local_rtocompliance'), ['optional' => true]);
        $mform->hideIf('asqanotificationdate', 'asqanotified', 'notchecked');
        $mform->addHelpButton('asqanotificationdate', 'asqanotificationdate', 'local_rtocompliance');

        $mform->addElement('header', 'mandatoryclauses', get_string('mandatory_clauses', 'local_rtocompliance'));
        $mform->addHelpButton('mandatoryclauses', 'mandatoryclauses_header', 'local_rtocompliance');

        $mform->addElement('static', 'mandatoryclauses_intro', '', \html_writer::div(get_string('gtpf_alert1', 'local_rtocompliance'), 'alert alert-warning gtpf-alert'));

        // --- Existing 3 mandatory clauses ---
        $mform->addElement('advcheckbox', 'mandatoryclausesnrtlogo', get_string('clause_nrt_logo', 'local_rtocompliance'));
        $mform->addHelpButton('mandatoryclausesnrtlogo', 'mandatoryclausesnrtlogo', 'local_rtocompliance');

        $mform->addElement('advcheckbox', 'mandatoryclausesaqf', get_string('clause_aqf', 'local_rtocompliance'));
        $mform->addHelpButton('mandatoryclausesaqf', 'mandatoryclausesaqf', 'local_rtocompliance');

        $mform->addElement('advcheckbox', 'mandatoryclausestransparency', get_string('clause_transparency', 'local_rtocompliance'));
        $mform->addHelpButton('mandatoryclausestransparency', 'mandatoryclausestransparency', 'local_rtocompliance');

        // --- Additional mandatory clauses (stored as JSON in mandatoryclausesextra) ---
        $mform->addElement(
            'advcheckbox',
            'clause_priortodelivery',
            get_string('gtpf_agreemenenteredintoprior', 'local_rtocompliance'),
            get_string('gtpf_confirmewrittenagreemenw', 'local_rtocompliance')
        );
        $mform->setDefault('clause_priortodelivery', 0);

        $mform->addElement(
            'advcheckbox',
            'clause_cooperateregulator',
            get_string('gtpf_cooperatnationalvetregul', 'local_rtocompliance'),
            get_string('gtpf_confirmethirdpartyagrees2', 'local_rtocompliance')
        );
        $mform->setDefault('clause_cooperateregulator', 0);

        $mform->addElement(
            'advcheckbox',
            'clause_accurateresponses',
            get_string('gtpf_provideaccurateresponser', 'local_rtocompliance'),
            get_string('gtpf_confirmethirdpartyagrees', 'local_rtocompliance')
        );
        $mform->setDefault('clause_accurateresponses', 0);

        $mform->addElement(
            'advcheckbox',
            'clause_rtocertification',
            get_string('gtpf_rtomaintainsoleresponsi', 'local_rtocompliance'),
            get_string('gtpf_confirmeagreemenspecifie', 'local_rtocompliance')
        );
        $mform->setDefault('clause_rtocertification', 0);

        $mform->addElement(
            'advcheckbox',
            'clause_partiesnames',
            get_string('gtpf_agreemencontainsfullbusi', 'local_rtocompliance'),
            get_string('gtpf_confirmewrittenagreemeni', 'local_rtocompliance')
        );
        $mform->setDefault('clause_partiesnames', 0);

        $mform->addElement(
            'advcheckbox',
            'clause_datesincluded',
            get_string('gtpf_agreemencontainscommence', 'local_rtocompliance'),
            get_string('gtpf_confirmewrittenagreemens', 'local_rtocompliance')
        );
        $mform->setDefault('clause_datesincluded', 0);

        $mform->addElement(
            'advcheckbox',
            'clause_obligations',
            get_string('gtpf_agreemencontainsobligati', 'local_rtocompliance'),
            get_string('gtpf_confirmewrittenagreemenc', 'local_rtocompliance')
        );
        $mform->setDefault('clause_obligations', 0);

        $mform->addElement(
            'advcheckbox',
            'clause_monitorquality',
            get_string('gtpf_rtoregularlmonitorsthird', 'local_rtocompliance'),
            get_string('gtpf_confirmeagreemenincludes', 'local_rtocompliance')
        );
        $mform->setDefault('clause_monitorquality', 0);

        // Hidden field stores the extra clauses as JSON for DB persistence
        $mform->addElement('hidden', 'mandatoryclausesextra');
        $mform->setType('mandatoryclausesextra', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // Copy of Agreement document
        $mform->addElement('header', 'agreementdocheader', get_string('gtpf_copyagreemen', 'local_rtocompliance'));
        $mform->addElement(
            'text',
            'agreementdocument',
            get_string('gtpf_agreemendocumentlinkrefe', 'local_rtocompliance'),
            ['size' => 80, 'maxlength' => 255, 'placeholder' => get_string('gtpf_egsharepoilink', 'local_rtocompliance')]
        );
        $mform->setType('agreementdocument', PARAM_TEXT);
        $mform->addElement(
            'static',
            'agreementdocument_note',
            '',
            \html_writer::tag('p', get_string('gtpf_agreementnote', 'local_rtocompliance'), ['class' => 'gtpf-note'])
        );

        $mform->addElement('header', 'monitoring', get_string('gtpf_monitoririsk', 'local_rtocompliance'));
        $mform->addHelpButton('monitoring', 'monitoring_header', 'local_rtocompliance');

        $frequencyoptions = [
            'monthly' => get_string('frequency_monthly', 'local_rtocompliance'),
            'quarterly' => get_string('frequency_quarterly', 'local_rtocompliance'),
            'biannual' => get_string('frequency_biannual', 'local_rtocompliance'),
            'annual' => get_string('frequency_annual', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'monitoringfrequency', get_string('monitoring_frequency', 'local_rtocompliance'), $frequencyoptions);
        $mform->setDefault('monitoringfrequency', 'quarterly');
        $mform->addHelpButton('monitoringfrequency', 'monitoringfrequency', 'local_rtocompliance');

        $mform->addElement('date_selector', 'lastmonitoringdate', get_string('last_monitoring_date', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('lastmonitoringdate', 'lastmonitoringdate', 'local_rtocompliance');

        $mform->addElement('date_selector', 'nextmonitoringdate', get_string('next_monitoring_date', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('nextmonitoringdate', 'nextmonitoringdate', 'local_rtocompliance');

        $riskoptions = [
            'low' => get_string('risk_low', 'local_rtocompliance'),
            'medium' => get_string('risk_medium', 'local_rtocompliance'),
            'high' => get_string('risk_high', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'riskrating', get_string('risk_rating', 'local_rtocompliance'), $riskoptions);
        $mform->setDefault('riskrating', 'low');
        $mform->addHelpButton('riskrating', 'riskrating', 'local_rtocompliance');

        $mform->addElement(
            'static',
            'credentialshelp',
            '',
            \html_writer::div(get_string('gtpf_alert2', 'local_rtocompliance'), 'alert alert-info gtpf-alert')
        );

        $mform->addElement('advcheckbox', 'staffcredentialsverified', get_string('gtpf_staffcredentiverified', 'local_rtocompliance'), get_string('gtpf_thirdpartytrainersassess', 'local_rtocompliance'));
        $mform->setDefault('staffcredentialsverified', 0);
        $mform->addHelpButton('staffcredentialsverified', 'staffcredentialsverified', 'local_rtocompliance');

        $mform->addElement('date_selector', 'staffcredentialsverifieddate', get_string('gtpf_credentiverificadate', 'local_rtocompliance'), ['optional' => true]);
        $mform->hideIf('staffcredentialsverifieddate', 'staffcredentialsverified', 'notchecked');

        $mform->addElement('text', 'staffcredentialsdocument', get_string('gtpf_credentievidencedocument', 'local_rtocompliance'), ['size' => 80, 'maxlength' => 255, 'placeholder' => get_string('gtpf_egthirdparstaff', 'local_rtocompliance')]);
        $mform->setType('staffcredentialsdocument', PARAM_TEXT);
        $mform->hideIf('staffcredentialsdocument', 'staffcredentialsverified', 'notchecked');

        $statusoptions = [
            'active' => get_string('gtpf_active', 'local_rtocompliance'),
            'inactive' => get_string('gtpf_inactive', 'local_rtocompliance'),
            'expired' => get_string('gtpf_expired', 'local_rtocompliance'),
            'terminated' => get_string('gtpf_terminat', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'status', get_string('status', 'local_rtocompliance'), $statusoptions);
        $mform->setDefault('status', 'active');
        $mform->addHelpButton('status', 'thirdparty_status', 'local_rtocompliance');

        $mform->addElement('header', 'additionalinfo', get_string('additional_information', 'local_rtocompliance'));

        $mform->addElement('textarea', 'notes', get_string('notes', 'local_rtocompliance'), ['rows' => 4, 'cols' => 80]);
        $mform->setType('notes', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addHelpButton('notes', 'thirdparty_notes', 'local_rtocompliance');

        $this->add_action_buttons(true, get_string('savechanges'));
    }
}
