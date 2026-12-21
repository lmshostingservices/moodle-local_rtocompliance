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
 * RTO Compliance plugin — trainer_edit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/formslib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_trainers');
require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:managetrainers', $context);

$id = optional_param('id', 0, PARAM_INT);
$delete = optional_param('delete', 0, PARAM_INT);

$PAGE->set_url('/local/rtocompliance/trainer_edit.php', ['id' => $id]);

$trainer = null;
if ($id) {
    $trainer = $DB->get_record('local_rtocompliance_trainers', ['id' => $id], '*', MUST_EXIST);
    $PAGE->set_title(get_string('edit_trainer', 'local_rtocompliance'));
    $PAGE->set_heading(get_string('edit_trainer', 'local_rtocompliance'));
} else {
    $PAGE->set_title(get_string('add_trainer', 'local_rtocompliance'));
    $PAGE->set_heading(get_string('add_trainer', 'local_rtocompliance'));
}


if ($delete && $id && confirm_sesskey()) {
    $DB->delete_records('local_rtocompliance_trainers', ['id' => $id]);

    $log = new stdClass();
    $log->action = 'delete';
    $log->component = 'trainers';
    $log->itemid = $id;
    $log->userid = $USER->id;
    $log->targetuserid = $trainer->userid;
    $traineruser = $DB->get_record('user', ['id' => $trainer->userid], 'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename');
    $log->details = json_encode(['trainer_name' => fullname($traineruser)]);
    $log->ipaddress = getremoteaddr();
    $log->timecreated = time();
    $DB->insert_record('local_rtocompliance_log', $log);

    redirect(
        new moodle_url('/local/rtocompliance/trainers.php'),
        get_string('trainer_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

class trainer_edit_form extends moodleform {
    protected function definition() {
        global $DB;

        $mform = $this->_form;
        $trainer = $this->_customdata['trainer'] ?? null;

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('header', 'general', get_string('trainer_name', 'local_rtocompliance'));

        $users = $DB->get_records_sql(
            "SELECT id, firstname, lastname, email, firstnamephonetic, lastnamephonetic, middlename, alternatename FROM {user} 
             WHERE deleted = 0 AND suspended = 0 AND id > 1
             ORDER BY lastname, firstname",
            [],
            0,
            500
        );

        $useroptions = ['' => get_string('tre_selectuser', 'local_rtocompliance')];
        foreach ($users as $user) {
            $useroptions[$user->id] = fullname($user) . ' (' . $user->email . ')';
        }

        if ($trainer) {
            $traineruser = $DB->get_record('user', ['id' => $trainer->userid], 'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename');
            $mform->addElement(
                'static',
                'username',
                get_string('trainer_name', 'local_rtocompliance'),
                fullname($traineruser)
            );
            $mform->addElement('hidden', 'userid');
            $mform->setType('userid', PARAM_INT);
        } else {
            $mform->addElement('select', 'userid', get_string('trainer_name', 'local_rtocompliance'), $useroptions);
            $mform->addRule('userid', null, 'required', null, 'client');
        }

        $mform->addElement('header', 'credentials', get_string('trainer_taecredential', 'local_rtocompliance'));
        $mform->addHelpButton('credentials', 'trainers', 'local_rtocompliance');

        $taeoptions = [
            '' => get_string('tre_selecttaecredenti', 'local_rtocompliance'),
            'TAE40110' => get_string('tre_tae40110certificivtraini', 'local_rtocompliance'),
            'TAE40116' => get_string('tre_tae40116certificivtraini', 'local_rtocompliance'),
            'TAE40122' => get_string('tre_tae40122certificivtraini', 'local_rtocompliance'),
            'TAE50116' => get_string('tre_tae50116diplomavocatione', 'local_rtocompliance'),
            'TAE50122' => get_string('tre_tae50122diplomavocatione', 'local_rtocompliance'),
            'TAE50216' => get_string('tre_tae50216diplomatrainingd', 'local_rtocompliance'),
            'TAESS00011' => get_string('tre_taess000assessorskillset2', 'local_rtocompliance'),
            'TAESS00024' => get_string('tre_taess000assessorskillset', 'local_rtocompliance'),
            'TAESS00019' => get_string('tre_taess000enterpritrainers', 'local_rtocompliance'),
            'Working Towards' => get_string('tre_tae_wt', 'local_rtocompliance'),
            'Other' => get_string('tre_tae_other', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'taecredential', get_string('trainer_taecredential', 'local_rtocompliance'), $taeoptions);
        $mform->addHelpButton('taecredential', 'taecredential_help_long', 'local_rtocompliance');

        // Std 3.2 (T-P1-3): Working Towards trainers must complete their TAE within 2 years.
        // Capture the commencement date; the 2-year deadline is computed on save (wtstartdate + 2 years).
        $mform->addElement(
            'date_selector',
            'wtstartdate',
            get_string('tre_workingtowardscommenceda', 'local_rtocompliance'),
            ['optional' => true]
        );
        $mform->addElement(
            'static',
            'wtstartdatehelp',
            '',
            \html_writer::div(get_string('tre_alert1', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );
        if ($trainer && ($trainer->taecredential ?? '') === 'Working Towards' && !empty($trainer->wtdeadline)) {
            $deadlineclass = ($trainer->wtdeadline < time()) ? 'alert-danger' : 'alert-warning';
            $mform->addElement(
                'static',
                'wtdeadlinedisplay',
                '',
                html_writer::div(
                    get_string(
                        ($trainer->wtdeadline < time()) ? 'tre_wtdeadline_overdue' : 'tre_wtdeadline',
                        'local_rtocompliance',
                        userdate($trainer->wtdeadline, '%d %b %Y')
                    ),
                    'alert ' . $deadlineclass . ' tre-alert'
                )
            );
        }

        $mform->addElement('date_selector', 'taedateachieved', get_string('tre_dateachieved', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('taedateachieved', 'taedateachieved', 'local_rtocompliance');

        $mform->addElement('date_selector', 'taeexpirydate', get_string('tre_taeexpirydateleave', 'local_rtocompliance'), ['optional' => true]);
        $mform->addElement(
            'static',
            'taeexpiryhelp',
            '',
            \html_writer::div(get_string('tre_alert2', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );

        $credentialroles = [
            '1A' => get_string('tre_1afulltaevocation', 'local_rtocompliance'),
            '1B' => get_string('tre_1bfulltaeindustry', 'local_rtocompliance'),
            '1C' => get_string('tre_1cworkingtowardstae', 'local_rtocompliance'),
            '1D' => get_string('tre_1dworkingtowardstae', 'local_rtocompliance'),
            '1E' => get_string('tre_1esecondarteachingqualif', 'local_rtocompliance'),
            '2A' => get_string('tre_2aindustryexpertno', 'local_rtocompliance'),
            '2B' => get_string('tre_2bindustryexpertassistin', 'local_rtocompliance'),
            '2C' => get_string('tre_2cindustryexpertassessme', 'local_rtocompliance'),
            '3A' => get_string('tre_3avalidatotaequalific', 'local_rtocompliance'),
            '3B' => get_string('tre_3bindustryexpertvalidato', 'local_rtocompliance'),
        ];
        // FIX-RTO-TESTER-FEEDBACK-MAY1 #2/3/4: replaced the addGroup('<br>'...)
        // checkbox stack (which produced a boxed list with uneven spacing because
        // each <br> was rendered as a separate visual line different from the
        // form-row label height) with a clean .rtoc-checkbox-list container.
        // Each checkbox + label is its own <div> with consistent 8px row spacing,
        // hanging indent for wrapped labels, no borders/background.
        // v4.2.57 #2/#3/#4: separator changed from broken-HTML
        // `</div><div class="rtoc-checkbox-list-row">` (which closed the
        // .felement mid-stream and caused the first row to render inside
        // a box while every following row rendered outside it, giving the
        // misaligned look reported) to a clean `<br>` so all rows
        // flow naturally as a single plain vertical list inside .felement.
        // CSS in styles.css (#fgroup_id_credentialrolesgroup .felement)
        // strips background + border so there is no box at all — this is
        // the "plain list, no boxes" requested in item #4.
        $rolegroup = [];
        foreach ($credentialroles as $code => $label) {
            $rolegroup[] = $mform->createElement('advcheckbox', "role_{$code}", '', $label, ['class' => 'rtoc-checkbox-list-item'], ['0', $code]);
        }
        $mform->addGroup(
            $rolegroup,
            'credentialrolesgroup',
            get_string('credential_role', 'local_rtocompliance'),
            '<br>',
            false
        );
        $mform->addHelpButton('credentialrolesgroup', 'credential_role', 'local_rtocompliance');

        $mform->addElement(
            'static',
            'roleshelp',
            '',
            \html_writer::div(get_string('tre_alert3', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );

        $mform->addElement(
            'static',
            'asqalink',
            '',
            html_writer::link(
                'https://www.asqa.gov.au/how-we-regulate/revised-standards-rtos/practice-guides/practice-guide-credential-policy',
                get_string('tre_asqaguide', 'local_rtocompliance'),
                ['target' => '_blank', 'rel' => 'noopener noreferrer', 'class' => 'btn btn-sm btn-outline-secondary']
            )
        );

        $mform->addElement('header', 'vocational', get_string('tre_vocationqualific', 'local_rtocompliance'));

        $mform->addElement(
            'static',
            'vocqualhelp',
            '',
            \html_writer::div(get_string('tre_alert4', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );

        $mform->addElement(
            'textarea',
            'vocationalqualifications',
            get_string('tre_vocationqualifictga', 'local_rtocompliance'),
            ['rows' => 4, 'cols' => 60, 'placeholder' => implode("\n", [
                get_string('tre_vocqual_ph1', 'local_rtocompliance'),
                get_string('tre_vocqual_ph2', 'local_rtocompliance'),
                get_string('tre_vocqual_ph3', 'local_rtocompliance'),
            ])]
        );
        $mform->setType('vocationalqualifications', PARAM_TEXT);
        $mform->addHelpButton('vocationalqualifications', 'vocationalqualifications_help_long', 'local_rtocompliance');

        $mform->addElement(
            'static',
            'voccomphelp',
            '',
            \html_writer::div(get_string('tre_alert5', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );

        $vocationalevidencetypes = [
            'qual_level' => get_string('tre_relevantvocationqualific', 'local_rtocompliance'),
            'industry_employment' => get_string('tre_currentindustryemploymer', 'local_rtocompliance'),
            'resume_cv' => get_string('tre_detailedresumecvoutlinin', 'local_rtocompliance'),
            'position_descriptions' => get_string('tre_positiondescriptalignedi', 'local_rtocompliance'),
            'employer_references' => get_string('tre_employerreferencstatemen', 'local_rtocompliance'),
            'industry_licences' => get_string('tre_industrylicencesregistra', 'local_rtocompliance'),
            'professional_membership' => get_string('tre_membershrelevantindustry', 'local_rtocompliance'),
            'industry_pd' => get_string('tre_participindustrybasedpro', 'local_rtocompliance'),
            'workplace_projects' => get_string('tre_engagemeworkplacprojects', 'local_rtocompliance'),
            'industry_consultation' => get_string('tre_industryconsultarecordsm', 'local_rtocompliance'),
            'currency_updates' => get_string('tre_evidencemaintaincurrency', 'local_rtocompliance'),
            'vocational_hours' => get_string('tre_logvocationpracticehours', 'local_rtocompliance'),
            'cpd_vocational' => get_string('tre_cpdrecordsrelatedvocatio', 'local_rtocompliance'),
            'current_practices' => get_string('tre_evidenceapplyingcurrenti', 'local_rtocompliance'),
        ];

        // FIX-RTO-TESTER-FEEDBACK-MAY1 #2/3/4: see credentialrolesgroup above.
        $evidencegroup = [];
        foreach ($vocationalevidencetypes as $key => $label) {
            $evidencegroup[] = $mform->createElement('advcheckbox', "vocevidence_{$key}", '', $label, ['class' => 'rtoc-checkbox-list-item'], ['0', $key]);
        }
        // Version 4.2.57 #2/#3/#4: see credentialrolesgroup above for separator rationale.
        $mform->addGroup(
            $evidencegroup,
            'vocationalcompetencygroup',
            get_string('tre_vocationcompetenevidence', 'local_rtocompliance'),
            '<br>',
            false
        );
        $mform->addHelpButton('vocationalcompetencygroup', 'vocationalcompetency_evidence', 'local_rtocompliance');

        $mform->addElement(
            'textarea',
            'vocationalcompetencynotes',
            get_string('tre_additionvocationcompeten', 'local_rtocompliance'),
            ['rows' => 2, 'cols' => 60, 'placeholder' => get_string('tre_additionnotesaboutvocati', 'local_rtocompliance')]
        );
        $mform->setType('vocationalcompetencynotes', PARAM_TEXT);

        $mform->addElement('date_selector', 'vocationalcompetencydate', get_string('tre_competenverifieddate', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement(
            'static',
            'voccompactivities',
            get_string('tre_vocationcompetenactiviti', 'local_rtocompliance'),
            html_writer::div('', '', ['id' => 'voccomp-activities-summary']) .
                html_writer::link('#', get_string('tre_managevoccomp', 'local_rtocompliance'), [
                    'id' => 'manage-voccomp-btn',
                    'class' => 'btn btn-primary tre-mt10',
                ]) .
                html_writer::tag(
                    'p',
                    html_writer::tag('small', get_string('tre_managevoccomp_help', 'local_rtocompliance')),
                    ['class' => 'text-muted tre-mt8']
                )
        );

        $mform->addElement('header', 'industry', get_string('trainer_industrycurrency', 'local_rtocompliance'));

        $mform->addElement(
            'text',
            'industryexperienceyears',
            get_string('tre_industryexperienyears', 'local_rtocompliance'),
            ['size' => 5, 'placeholder' => get_string('tre_industryexp_ph', 'local_rtocompliance')]
        );
        $mform->setType('industryexperienceyears', PARAM_INT);
        $mform->addHelpButton('industryexperienceyears', 'industryexperienceyears', 'local_rtocompliance');
        $mform->addElement(
            'static',
            'industryexphelp',
            '',
            html_writer::tag('small', get_string('tre_industryexp_help', 'local_rtocompliance'), ['class' => 'text-muted'])
        );

        $mform->addElement(
            'static',
            'currencyexplain',
            '',
            \html_writer::div(get_string('tre_alert6', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );

        $mform->addElement(
            'static',
            'currencyactivities',
            get_string('tre_currencyactiviti', 'local_rtocompliance'),
            html_writer::div('', '', ['id' => 'currency-activities-summary']) .
                html_writer::link('#', get_string('tre_managecurrency', 'local_rtocompliance'), [
                    'id' => 'manage-currency-btn',
                    'class' => 'btn btn-primary tre-mt10',
                ]) .
                html_writer::tag(
                    'p',
                    html_writer::tag('small', get_string('tre_managecurrency_help', 'local_rtocompliance')),
                    ['class' => 'text-muted tre-mt8']
                )
        );

        $mform->addElement('header', 'llnvet', get_string('tre_llncapabiliampvet', 'local_rtocompliance'));

        $mform->addElement(
            'select',
            'llncapability',
            get_string('tre_llncapabili', 'local_rtocompliance'),
            [
                ''          => get_string('tre_notrecorded', 'local_rtocompliance'),
                'ACSF 1-2'  => get_string('tre_acsflevel12', 'local_rtocompliance'),
                'ACSF 3'    => get_string('tre_acsflevel3can', 'local_rtocompliance'),
                'ACSF 4-5'  => get_string('tre_acsflevel45', 'local_rtocompliance'),
                'qualified' => get_string('tre_formallyqualifiellnpract', 'local_rtocompliance'),
                'trained'   => get_string('tre_llnawarenestrainingcompl', 'local_rtocompliance'),
                'na'        => get_string('tre_notapplicabtrainers', 'local_rtocompliance'),
            ]
        );
        $mform->setType('llncapability', PARAM_TEXT);
        $mform->addHelpButton('llncapability', 'llncapability', 'local_rtocompliance');

        $mform->addElement('date_selector', 'vetcurrencydate', get_string('tre_vetcurrencydatedate', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('vetcurrencydate', 'vetcurrencydate', 'local_rtocompliance');

        $mform->addElement('date_selector', 'industrycurrencydate', get_string('tre_industrycurrencydatedate', 'local_rtocompliance'), ['optional' => true]);
        $mform->addHelpButton('industrycurrencydate', 'industrycurrencydate', 'local_rtocompliance');

        $mform->addElement('header', 'resume', get_string('tre_resumecvupload', 'local_rtocompliance'));

        $mform->addElement(
            'static',
            'resumehelp',
            '',
            \html_writer::div(get_string('tre_alert7', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );

        $mform->addElement(
            'filepicker',
            'resumefile',
            get_string('tre_resumecvdocument', 'local_rtocompliance'),
            null,
            [
                'maxbytes' => 10485760,
                'accepted_types' => ['.pdf', '.doc', '.docx'],
            ]
        );
        $mform->addHelpButton('resumefile', 'resumefile', 'local_rtocompliance');

        $mform->addElement('header', 'cpd', get_string('trainer_cpdhours', 'local_rtocompliance'));

        $mform->addElement('text', 'cpdhours', get_string('trainer_cpdhours', 'local_rtocompliance'), ['size' => 5]);
        $mform->setType('cpdhours', PARAM_INT);
        $mform->setDefault('cpdhours', 0);
        $mform->addHelpButton('cpdhours', 'cpdhours_help_long', 'local_rtocompliance');

        $mform->addElement('date_selector', 'nextreviewdate', get_string('trainer_expirydate', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement('header', 'signoff', get_string('manager_signoff', 'local_rtocompliance'));

        $mform->addElement(
            'static',
            'signoffhelp',
            '',
            \html_writer::div(get_string('tre_alert8', 'local_rtocompliance'), 'alert alert-warning tre-alert')
        );

        $mform->addElement(
            'advcheckbox',
            'managersignoff',
            get_string('manager_signoff', 'local_rtocompliance'),
            get_string('tre_iconfirmcredentihave', 'local_rtocompliance')
        );
        $mform->addHelpButton('managersignoff', 'manager_signoff', 'local_rtocompliance');

        $mform->addElement('header', 'wwcc', get_string('tre_workingchildrencheckwwcc', 'local_rtocompliance'));
        $mform->addElement(
            'static',
            'wwcchelp',
            '',
            \html_writer::div(get_string('tre_alert9', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );
        $mform->addElement(
            'select',
            'wwccstatus',
            get_string('tre_wwccstatus', 'local_rtocompliance'),
            [
                '' => get_string('tre_notrecorded', 'local_rtocompliance'),
                'current'  => get_string('tre_current', 'local_rtocompliance'),
                'pending'  => get_string('tre_pendingapplied', 'local_rtocompliance'),
                'expired'  => get_string('tre_expired', 'local_rtocompliance'),
                'na'       => get_string('tre_notapplicabn', 'local_rtocompliance'),
            ]
        );
        $mform->setType('wwccstatus', PARAM_ALPHA);
        $mform->addElement('text', 'wwccnumber', get_string('tre_wwcccardnumber', 'local_rtocompliance'), ['size' => 30, 'maxlength' => 30]);
        $mform->setType('wwccnumber', PARAM_TEXT);
        $mform->addElement(
            'select',
            'wwccstate',
            get_string('tre_issuingstate', 'local_rtocompliance'),
            [
                '' => get_string('tre_selectstate', 'local_rtocompliance'),
                '01' => 'NSW', '02' => 'VIC', '03' => 'QLD',
                '04' => 'SA', '05' => 'WA', '06' => 'TAS',
                '07' => 'NT', '08' => 'ACT',
            ]
        );
        $mform->setType('wwccstate', PARAM_ALPHANUMEXT);
        $mform->addElement('date_selector', 'wwccexpiry', get_string('tre_wwccexpirydate', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement('header', 'policecheck', get_string('tre_nationalpolicecertific', 'local_rtocompliance'));
        $mform->addElement(
            'static',
            'pchelp',
            '',
            \html_writer::div(get_string('tre_alert10', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );
        $mform->addElement(
            'select',
            'policecheckstatus',
            get_string('tre_policecheckstatus', 'local_rtocompliance'),
            [
                '' => get_string('tre_notrecorded', 'local_rtocompliance'),
                'current'  => get_string('tre_current', 'local_rtocompliance'),
                'pending'  => get_string('tre_pending', 'local_rtocompliance'),
                'expired'  => get_string('tre_expired', 'local_rtocompliance'),
                'na'       => get_string('tre_notapplicabn', 'local_rtocompliance'),
            ]
        );
        $mform->setType('policecheckstatus', PARAM_ALPHA);
        $mform->addElement('text', 'policechecknumber', get_string('tre_policecheckreferencnumbe', 'local_rtocompliance'), ['size' => 50, 'maxlength' => 50]);
        $mform->setType('policechecknumber', PARAM_TEXT);
        $mform->addElement('date_selector', 'policecheckdate', get_string('tre_datepolicecheck', 'local_rtocompliance'), ['optional' => true]);
        $mform->addElement('date_selector', 'policecheckexpiry', get_string('tre_policecheckexpirydate', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement('header', 'deliveryscope', get_string('tre_deliveryscope', 'local_rtocompliance'));
        $mform->addElement(
            'static',
            'scopehelp',
            '',
            \html_writer::div(get_string('tre_alert11', 'local_rtocompliance'), 'alert alert-info tre-alert')
        );
        $mform->addElement(
            'textarea',
            'scopenotes',
            get_string('tre_approveddeliveryscope', 'local_rtocompliance'),
            ['rows' => 4, 'cols' => 60,
            'placeholder' => get_string('tre_egbsb50420diploma', 'local_rtocompliance')]
        );
        $mform->setType('scopenotes', PARAM_TEXT);

        $mform->addElement('textarea', 'notes', get_string('tre_notes', 'local_rtocompliance'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('notes', PARAM_TEXT);

        $this->add_action_buttons(true, $trainer ? get_string('savechanges') : get_string('add'));
    }

    public function validation($data, $files) {
        global $DB;
        $errors = parent::validation($data, $files);

        if (empty($data['id']) && empty($data['userid'])) {
            $errors['userid'] = get_string('tre_pleaseselectuser', 'local_rtocompliance');
        }

        if (empty($data['id']) && !empty($data['userid'])) {
            $existing = $DB->get_record('local_rtocompliance_trainers', ['userid' => $data['userid']]);
            if ($existing) {
                $errors['userid'] = get_string('tre_useralreadyregistertrain', 'local_rtocompliance');
            }
        }

        return $errors;
    }
}

$form = new trainer_edit_form(null, ['trainer' => $trainer]);

if ($trainer) {
    $formdata = (object)[
        'id' => $trainer->id,
        'userid' => $trainer->userid,
        'taecredential' => $trainer->taecredential,
        'wtstartdate' => $trainer->wtstartdate ?? 0,
        'taedateachieved' => $trainer->taedateachieved,
        'taeexpirydate' => $trainer->taeexpirydate ?? null,
        'vocationalqualifications' => $trainer->vocationalqualifications,
        'vocationalcompetencynotes' => $trainer->vocationalcompetency ?? '',
        'vocationalcompetencydate' => $trainer->vocationalcompetencydate,
        'cpdhours' => $trainer->cpdhours,
        'nextreviewdate' => $trainer->nextreviewdate,
        'managersignoff' => $trainer->managersignoff ?? 0,
        'notes' => $trainer->notes,
        'resumefilename' => $trainer->resumefilename ?? '',
        'wwccstatus' => $trainer->wwccstatus ?? '',
        'wwccnumber' => $trainer->wwccnumber ?? '',
        'wwccstate'  => $trainer->wwccstate ?? '',
        'wwccexpiry' => $trainer->wwccexpiry ?? 0,
        'policecheckstatus' => $trainer->policecheckstatus ?? '',
        'policechecknumber' => $trainer->policechecknumber ?? '',
        'policecheckdate'   => $trainer->policecheckdate ?? 0,
        'policecheckexpiry' => $trainer->policecheckexpiry ?? 0,
        'scopenotes' => $trainer->scopenotes ?? '',
        'industryexperienceyears' => $trainer->industryexperienceyears ?? '',
        'llncapability' => $trainer->llncapability ?? '',
        'vetcurrencydate' => $trainer->vetcurrencydate ?? 0,
        'industrycurrencydate' => $trainer->industrycurrencydate ?? 0,
    ];

    // Handle multi-select credential roles
    $selectedroles = !empty($trainer->credentialrole) ? explode(',', $trainer->credentialrole) : [];
    foreach ($selectedroles as $role) {
        $role = trim($role);
        if (!empty($role)) {
            $formdata->{"role_{$role}"} = $role;
        }
    }

    // Handle vocational evidence checkboxes
    $vocevidence = !empty($trainer->vocationalevidence) ? explode(',', $trainer->vocationalevidence) : [];
    foreach ($vocevidence as $evidence) {
        $evidence = trim($evidence);
        if (!empty($evidence)) {
            $formdata->{"vocevidence_{$evidence}"} = $evidence;
        }
    }

    $form->set_data($formdata);
}

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/rtocompliance/trainers.php'));
} else if ($data = $form->get_data()) {
    $record = new stdClass();
    $record->userid = $data->userid;
    $record->taecredential = $data->taecredential ?? '';
    $record->taedateachieved = $data->taedateachieved ?? 0;
    $record->taeexpirydate = !empty($data->taeexpirydate) ? (int)$data->taeexpirydate : null;

    // Std 3.2 (T-P1-3): Working Towards trainers must complete their full TAE within 2 years.
    // Store the commencement date and compute the 2-year deadline (wtstartdate + 2 years).
    // If the credential is not "Working Towards", clear both fields.
    if ($record->taecredential === 'Working Towards' && !empty($data->wtstartdate)) {
        $record->wtstartdate = (int)$data->wtstartdate;
        $record->wtdeadline = (int)$data->wtstartdate + (2 * 365 * 86400);
    } else {
        $record->wtstartdate = null;
        $record->wtdeadline = null;
    }

    // Collect selected credential roles from checkboxes
    $rolekeys = ['1A', '1B', '1C', '1D', '1E', '2A', '2B', '2C', '3A', '3B'];
    $selectedroles = [];
    foreach ($rolekeys as $rolekey) {
        $fieldname = "role_{$rolekey}";
        if (!empty($data->$fieldname)) {
            $selectedroles[] = $rolekey;
        }
    }
    $record->credentialrole = implode(',', $selectedroles);

    $record->vocationalqualifications = $data->vocationalqualifications ?? '';

    // Collect selected vocational evidence from checkboxes
    $evidencekeys = ['qual_level', 'industry_employment', 'resume_cv', 'position_descriptions',
                     'employer_references', 'industry_licences', 'professional_membership',
                     'industry_pd', 'workplace_projects', 'industry_consultation',
                     'currency_updates', 'vocational_hours', 'cpd_vocational', 'current_practices'];
    $selectedevidence = [];
    foreach ($evidencekeys as $ekey) {
        $fieldname = "vocevidence_{$ekey}";
        if (!empty($data->$fieldname)) {
            $selectedevidence[] = $ekey;
        }
    }
    $record->vocationalevidence = implode(',', $selectedevidence);
    $record->vocationalcompetency = $data->vocationalcompetencynotes ?? '';
    $record->vocationalcompetencydate = $data->vocationalcompetencydate ?? 0;
    $record->cpdhours = $data->cpdhours ?? 0;
    $record->nextreviewdate = $data->nextreviewdate ?? 0;
    $record->notes = $data->notes ?? '';
    $record->wwccstatus = $data->wwccstatus ?? '';
    $record->wwccnumber = $data->wwccnumber ?? '';
    $record->wwccstate  = $data->wwccstate ?? '';
    $record->wwccexpiry = !empty($data->wwccexpiry) ? $data->wwccexpiry : null;
    $record->policecheckstatus = $data->policecheckstatus ?? '';
    $record->policechecknumber = $data->policechecknumber ?? '';
    $record->policecheckdate   = !empty($data->policecheckdate) ? $data->policecheckdate : null;
    $record->policecheckexpiry = !empty($data->policecheckexpiry) ? $data->policecheckexpiry : null;
    $record->scopenotes = $data->scopenotes ?? '';
    $record->industryexperienceyears = !empty($data->industryexperienceyears) ? (int)$data->industryexperienceyears : null;
    $record->llncapability = $data->llncapability ?? '';
    $record->vetcurrencydate = !empty($data->vetcurrencydate) ? (int)$data->vetcurrencydate : null;
    $record->industrycurrencydate = !empty($data->industrycurrencydate) ? (int)$data->industrycurrencydate : null;
    $record->timemodified = time();

    // Handle resume file upload
    $resumeitemid = file_get_submitted_draft_itemid('resumefile');
    if ($resumeitemid) {
        $fs = get_file_storage();
        $usercontext = context_user::instance($USER->id);
        $files = $fs->get_area_files($usercontext->id, 'user', 'draft', $resumeitemid, 'id', false);
        if ($files) {
            $file = reset($files);
            $record->resumefilename = $file->get_filename();
            $record->resumefileid = $resumeitemid;
        }
    }

    // Std 3.2 / Credential Policy: manager "Approved" sign-off must NOT be recorded when the
    // trainer has no TAE credential, or is Working Towards and their 2-year deadline has passed.
    $signoffblocked = false;
    $signoffblockmsg = '';
    if (!empty($data->managersignoff)) {
        if (empty($record->taecredential)) {
            $signoffblocked = true;
            $signoffblockmsg = get_string('tre_managersignoffwas2', 'local_rtocompliance');
        } else if (
            $record->taecredential === 'Working Towards'
                && !empty($record->wtdeadline) && $record->wtdeadline < time()
        ) {
            $signoffblocked = true;
            $signoffblockmsg = get_string('tre_managersignoffwas', 'local_rtocompliance');
        }
    }

    if (!empty($data->managersignoff) && !$signoffblocked) {
        $record->managersignoff = 1;
        if (empty($trainer->managersignoff)) {
            $record->managersignoffby = $USER->id;
            $record->managersignoffdate = time();
        }
    } else {
        $record->managersignoff = 0;
    }

    if ($record->nextreviewdate && $record->nextreviewdate < time()) {
        $record->status = 'expired';
    } else if ($record->nextreviewdate && $record->nextreviewdate < strtotime('+30 days')) {
        $record->status = 'expiring';
    } else {
        $record->status = 'current';
    }

    // Set fullname from user record
    $traineruser = $DB->get_record('user', ['id' => $record->userid], 'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename');
    if ($traineruser) {
        $record->fullname = fullname($traineruser);
    }

    if (!empty($data->id)) {
        $record->id = $data->id;
        $DB->update_record('local_rtocompliance_trainers', $record);
        $action = 'update';
    } else {
        $record->timecreated = time();
        $record->id = $DB->insert_record('local_rtocompliance_trainers', $record);
        $action = 'create';
    }

    $log = new stdClass();
    $log->action = $action;
    $log->component = 'trainers';
    $log->itemid = $record->id;
    $log->userid = $USER->id;
    $log->targetuserid = $record->userid;
    $log->details = json_encode(['taecredential' => $record->taecredential, 'status' => $record->status]);
    $log->ipaddress = getremoteaddr();
    $log->timecreated = time();
    $DB->insert_record('local_rtocompliance_log', $log);

    if ($signoffblocked) {
        redirect(
            new moodle_url('/local/rtocompliance/trainers.php'),
            $signoffblockmsg,
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    redirect(
        new moodle_url('/local/rtocompliance/trainers.php'),
        get_string('trainer_saved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");
$PAGE->requires->js_call_amd('local_rtocompliance/ai_suggest', 'init');
echo $OUTPUT->header();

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
        'id'            => 'rtoc-ai-config',
        'data-api-base' => $rtocapibase,
        'style'         => 'display:none',
        'aria-hidden'   => 'true',
    ]
);

echo local_rtocompliance_render_nav_header($id ? get_string('edit_trainer', 'local_rtocompliance') : get_string('add_trainer', 'local_rtocompliance'), get_string('trainers', 'local_rtocompliance'), '/local/rtocompliance/trainers.php', 'trainers');
echo local_rtocompliance_page_banner($id ? get_string('edit_trainer', 'local_rtocompliance') : get_string('add_trainer', 'local_rtocompliance'));

echo html_writer::start_div('tre-wrap');

if ($trainer) {
    echo html_writer::start_div('tre-mb20');
    echo html_writer::link(
        new moodle_url('/local/rtocompliance/trainer_edit.php', ['id' => $id, 'delete' => 1, 'sesskey' => sesskey()]),
        get_string('tre_delete', 'local_rtocompliance'),
        [
            'class' => 'btn btn-sm btn-outline-danger',
            'data-rtoc-confirm' => get_string('tre_delete_confirm', 'local_rtocompliance'),
        ]
    );
    echo html_writer::end_div();

    $currencyactivities = $DB->get_records('local_rtocompliance_trainer_currency', ['trainerid' => $trainer->id], 'ongoing DESC, startdate DESC');
    $ongoingcount = 0;
    $items = [];
    foreach ($currencyactivities as $act) {
        if ($act->ongoing) {
            $ongoingcount++;
        }
        $items[] = [
            'ongoing' => !empty($act->ongoing),
            'itemtitle' => $act->title,
            'suffixhtml' => $act->organisation
                ? ' ' . get_string('tre_at', 'local_rtocompliance', s($act->organisation))
                : '',
        ];
    }
    $currencysummaryhtml = $OUTPUT->render_from_template('local_rtocompliance/trainer_edit_summary', [
        'hasitems' => !empty($items),
        'headline' => get_string(
            $ongoingcount > 0 ? 'tre_currency_summary_ongoing' : 'tre_currency_summary',
            'local_rtocompliance',
            (object) ['count' => count($items), 'ongoing' => $ongoingcount]
        ),
        'items' => $items,
        'emptytext' => get_string('tre_currency_none', 'local_rtocompliance'),
    ]);

    $voccompactivities = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_trainer_voccomp')) {
        $voccompactivities = $DB->get_records('local_rtocompliance_trainer_voccomp', ['trainerid' => $trainer->id], 'ongoing DESC, startdate DESC');
    }
    $voccompongoing = 0;
    $items = [];
    foreach ($voccompactivities as $act) {
        if ($act->ongoing) {
            $voccompongoing++;
        }
        $items[] = [
            'ongoing' => !empty($act->ongoing),
            'itemtitle' => $act->title,
            'code' => $act->qualification,
        ];
    }
    $voccompsummaryhtml = $OUTPUT->render_from_template('local_rtocompliance/trainer_edit_summary', [
        'hasitems' => !empty($items),
        'headline' => get_string(
            $voccompongoing > 0 ? 'tre_voccomp_summary_ongoing' : 'tre_voccomp_summary',
            'local_rtocompliance',
            (object) ['count' => count($items), 'ongoing' => $voccompongoing]
        ),
        'items' => $items,
        'emptytext' => get_string('tre_voccomp_none', 'local_rtocompliance'),
    ]);
}

$form->display();

if ($trainer) {
    $currencyurl = (new moodle_url('/local/rtocompliance/trainer_currency.php', ['trainerid' => $trainer->id]))->out(false);
    $voccompurl = (new moodle_url('/local/rtocompliance/trainer_voccomp.php', ['trainerid' => $trainer->id]))->out(false);
    // The summaries are rendered here and moved into the form by the module.
    echo html_writer::div($currencysummaryhtml, '', ['id' => 'rtoc-currency-summary-src', 'hidden' => 'hidden']);
    echo html_writer::div($voccompsummaryhtml, '', ['id' => 'rtoc-voccomp-summary-src', 'hidden' => 'hidden']);
    $PAGE->requires->js_call_amd('local_rtocompliance/trainer_edit', 'init', [$currencyurl, $voccompurl]);
}

echo html_writer::end_div();

echo $OUTPUT->footer();
