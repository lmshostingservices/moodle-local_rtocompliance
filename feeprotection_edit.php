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
 * RTO Compliance plugin — feeprotection_edit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/formslib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_feeprotection');
require_login();
// ACCESS (v6.3.7): admin_externalpage_setup() above already enforces the capability this
// page was registered with in settings.php ('local/rtocompliance:manage'). Stating it
// explicitly as well makes the requirement visible in this file rather than only in the
// settings registration, and costs nothing — it is the same check.
require_capability('local/rtocompliance:manage', context_system::instance());
$context = context_system::instance();

$id = optional_param('id', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$delete = optional_param('delete', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/rtocompliance/feeprotection_edit.php', ['id' => $id]));

$fee = null;
if ($id) {
    $fee = $DB->get_record('local_rtocompliance_fees', ['id' => $id], '*', MUST_EXIST);
    $PAGE->set_title(get_string('gfpe_edit', 'local_rtocompliance'));
    $PAGE->navbar->add(get_string('feeprotection', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/feeprotection.php'));
    $PAGE->navbar->add(get_string('gfpe_edit', 'local_rtocompliance'));
} else {
    $PAGE->set_title(get_string('gfpe_add', 'local_rtocompliance'));
    $PAGE->navbar->add(get_string('feeprotection', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/feeprotection.php'));
    $PAGE->navbar->add(get_string('gfpe_add', 'local_rtocompliance'));
}

if ($delete && $id && confirm_sesskey()) {
    $DB->delete_records('local_rtocompliance_fees', ['id' => $id]);
    redirect(
        new moodle_url('/local/rtocompliance/feeprotection.php'),
        get_string('gfpe_feerecorddeleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$allusers = $DB->get_records_sql(
    "SELECT u.id, u.firstname, u.lastname, u.email,
            u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
     FROM {user} u
     WHERE u.deleted = 0 AND u.suspended = 0 AND u.id > 1
     ORDER BY u.lastname, u.firstname",
    [],
    0,
    500
);
$useroptions = ['' => get_string('gfpe_selectstudent', 'local_rtocompliance')];
foreach ($allusers as $u) {
    $useroptions[$u->id] = fullname($u) . ' (' . $u->email . ')';
}

$courses = $DB->get_records('course', ['visible' => 1], 'fullname', 'id, fullname, shortname');
$courseoptions = ['' => get_string('gfpe_selectcourse', 'local_rtocompliance')];
foreach ($courses as $c) {
    if ($c->id != SITEID) {
        $courseoptions[$c->id] = $c->shortname . ': ' . $c->fullname;
    }
}

class feeprotection_form extends moodleform {
    protected function definition() {
        $mform = $this->_form;
        $useroptions = $this->_customdata['useroptions'];
        $courseoptions = $this->_customdata['courseoptions'];

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('header', 'studentheader', get_string('gfpe_studentcourse', 'local_rtocompliance'));

        $mform->addElement('select', 'userid', get_string('gfpe_student', 'local_rtocompliance'), $useroptions);
        $mform->addRule('userid', null, 'required', null, 'client');

        $mform->addElement('select', 'courseid', get_string('gfpe_coursequalific', 'local_rtocompliance'), $courseoptions);
        $mform->addRule('courseid', null, 'required', null, 'client');

        $mform->addElement('header', 'feeheader', get_string('gfpe_feedetails', 'local_rtocompliance'));

        $mform->addElement('text', 'amount', get_string('gfpe_feeamount', 'local_rtocompliance'), ['size' => 15]);
        $mform->setType('amount', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addRule('amount', null, 'required', null, 'client');
        $mform->addRule('amount', get_string('gfpe_validamount', 'local_rtocompliance'), 'numeric', null, 'client');

        $mform->addElement('textarea', 'description', get_string('gfpe_descript', 'local_rtocompliance'), ['rows' => 2, 'cols' => 60]);
        $mform->setType('description', PARAM_TEXT);

        $feetypes = [
            'tuition' => get_string('gfpe_tuitionfee', 'local_rtocompliance'),
            'materials' => get_string('gfpe_materialfee', 'local_rtocompliance'),
            'admin' => get_string('gfpe_administfee', 'local_rtocompliance'),
            'deposit' => get_string('gfpe_deposit', 'local_rtocompliance'),
            'other' => get_string('gfpe_otherfee', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'feetype', get_string('gfpe_feetype', 'local_rtocompliance'), $feetypes);

        $mform->addElement('date_selector', 'paymentdate', get_string('gfpe_paymentdate', 'local_rtocompliance'));

        $paymentmethods = [
            'card' => get_string('gfpe_creditdebitcard', 'local_rtocompliance'),
            'bank' => get_string('gfpe_banktransfer', 'local_rtocompliance'),
            'cash' => get_string('gfpe_cash', 'local_rtocompliance'),
            'eftpos' => 'EFTPOS',
        ];
        $mform->addElement('select', 'paymentmethod', get_string('gfpe_paymentmethod', 'local_rtocompliance'), $paymentmethods);

        $mform->addElement('text', 'receiptref', get_string('gfpe_receiptreferenc', 'local_rtocompliance'), ['size' => 30]);
        $mform->setType('receiptref', PARAM_TEXT);

        $mform->addElement('header', 'protectionheader', get_string('gfpe_feeprotecti1500', 'local_rtocompliance'));

        $mform->addElement(
            'static',
            'thresholdwarning',
            '',
            html_writer::div(get_string('gfpe_threshold_html', 'local_rtocompliance'), 'alert alert-warning gfpe-alert')
        );

        $mform->addElement('advcheckbox', 'isprotected', get_string('gfpe_feeprotecte', 'local_rtocompliance'), get_string('gfpe_paymentprotecteunderfee', 'local_rtocompliance'));

        $protectionmethods = [
            '' => get_string('gfpe_notapplicab', 'local_rtocompliance'),
            'protected_account' => get_string('gfpe_protecteaccountrtoholds', 'local_rtocompliance'),
            'bank_guarantee' => get_string('gfpe_bankguaranterefundsecure', 'local_rtocompliance'),
            'tuition_assurance' => get_string('gfpe_tuitionassurancschemetas', 'local_rtocompliance'),
            'staged_payments' => get_string('gfpe_stagedpaymentsfeescollec', 'local_rtocompliance'),
            'government_funded' => get_string('gfpe_governmefundedfeesubsidy', 'local_rtocompliance'),
            'employer_funded' => get_string('gfpe_employerfundedemployerpa', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'protectionmethod', get_string('gfpe_protectimethod', 'local_rtocompliance'), $protectionmethods);
        $mform->disabledIf('protectionmethod', 'isprotected', 'notchecked');

        $mform->addElement('text', 'protectionreference', get_string('gfpe_protectireferencpolicynu', 'local_rtocompliance'), ['size' => 40, 'maxlength' => 100, 'placeholder' => get_string('gfpe_egtas2024', 'local_rtocompliance')]);
        $mform->setType('protectionreference', PARAM_TEXT);
        $mform->disabledIf('protectionreference', 'isprotected', 'notchecked');

        $mform->addElement('textarea', 'notes', get_string('gfpe_notes', 'local_rtocompliance'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('notes', PARAM_TEXT);

        $this->add_action_buttons(true, get_string('gfpe_savefeerecord', 'local_rtocompliance'));
    }
}

$form = new feeprotection_form(
    null,
    [
        'fee' => $fee,
        'useroptions' => $useroptions,
        'courseoptions' => $courseoptions,
    ]
);

if ($fee) {
    $formdata = clone $fee;
    $form->set_data($formdata);
} else if ($userid) {
    $form->set_data(['userid' => $userid]);
}

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/rtocompliance/feeprotection.php'));
} else if ($data = $form->get_data()) {
    $now = time();

    $studentid = 0;
    $student = $DB->get_record('local_rtocompliance_students', ['userid' => $data->userid]);
    if ($student) {
        $studentid = $student->id;
    } else {
        $newstudent = new stdClass();
        $newstudent->userid = $data->userid;
        // Set required AVETMISS defaults for NOT NULL fields
        $newstudent->indigenousstatus = '@';
        $newstudent->countryofbirth = '1101';
        $newstudent->languageathome = '1201';
        $newstudent->englishproficiency = '@';
        $newstudent->disabilityflag = 'N';
        $newstudent->highestschoollevel = '@@';
        $newstudent->atschoolflag = 'N';
        $newstudent->labourforcestatus = '@@';
        $newstudent->studyreason = '@@';
        $newstudent->prioreducationflag = '@';
        $newstudent->surveycontactstatus = 'N';
        $newstudent->profilecomplete = 0;
        $newstudent->usiverified = 0;
        $newstudent->timecreated = $now;
        $newstudent->timemodified = $now;
        $studentid = $DB->insert_record('local_rtocompliance_students', $newstudent);
    }

    $amount = floatval(str_replace(['$', ','], '', $data->amount));

    $record = new stdClass();
    $record->studentid = $studentid;
    $record->userid = $data->userid;
    $record->courseid = $data->courseid ?: null;
    $record->feetype = $data->feetype ?? 'tuition';
    $record->description = $data->description ?? '';
    $record->amount = $amount;
    $record->paymentdate = $data->paymentdate;
    $record->paymentmethod = $data->paymentmethod ?? '';
    $record->receiptref = $data->receiptref ?? '';
    $record->isprotected = $data->isprotected ?? 0;
    $record->protectionmethod = $data->isprotected ? ($data->protectionmethod ?? '') : '';
    $record->thresholdalert = ($amount > 1500) ? 1 : 0;
    // Protection reference stored in notes if no dedicated column
    $protectionnote = '';
    if (!empty($data->isprotected) && !empty($data->protectionreference)) {
        $protectionnote = get_string('gfpe_protref', 'local_rtocompliance', $data->protectionreference);
    }
    if (!empty($protectionnote)) {
        $record->notes = $protectionnote . (!empty($data->notes) ? "\n" . $data->notes : '');
    } else {
        $record->notes = $data->notes ?? '';
    }
    $record->timemodified = $now;

    if (!empty($data->id)) {
        $record->id = $data->id;
        $DB->update_record('local_rtocompliance_fees', $record);
        $message = get_string('gfpe_feerecordupdated', 'local_rtocompliance');
    } else {
        $record->timecreated = $now;
        $record->createdby = $USER->id;
        $DB->insert_record('local_rtocompliance_fees', $record);
        $message = get_string('gfpe_feerecordcreated', 'local_rtocompliance');
    }

    redirect(
        new moodle_url('/local/rtocompliance/feeprotection.php'),
        $message,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");

$templatedata = [
    'isnew' => !$id,
    'summary' => '',
    'overthreshold' => false,
    'formhtml' => $form->render(),
];
if ($id && $fee && $fee->userid) {
    $existingfees = $DB->get_records_sql(
        "SELECT SUM(amount) as total FROM {local_rtocompliance_fees} WHERE userid = ? AND id != ?",
        [$fee->userid, $fee->id]
    );
    $totalexisting = $existingfees ? reset($existingfees)->total : 0;

    if ($totalexisting > 0) {
        $templatedata['summary'] = get_string('gfpe_summary_text', 'local_rtocompliance', (object)[
            'existing' => number_format($totalexisting, 2),
            'total' => number_format($totalexisting + $fee->amount, 2),
        ]);
        $templatedata['overthreshold'] = ($totalexisting + $fee->amount > 1500 && !$fee->isprotected);
    }
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string($id ? 'gfpe_edit' : 'gfpe_add', 'local_rtocompliance'),
    get_string('feeprotection', 'local_rtocompliance'),
    '/local/rtocompliance/feeprotection.php',
    'feeprotection'
);
echo local_rtocompliance_page_banner(get_string($id ? 'gfpe_edit' : 'gfpe_add', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/feeprotection_edit', $templatedata);
echo $OUTPUT->footer();
