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
 * RTO Compliance plugin — trainer_currency.php.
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

$trainerid = required_param('trainerid', PARAM_INT);
$id = optional_param('id', 0, PARAM_INT);
$delete = optional_param('delete', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

$trainer = $DB->get_record('local_rtocompliance_trainers', ['id' => $trainerid], '*', MUST_EXIST);
$traineruser = $DB->get_record('user', ['id' => $trainer->userid], 'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename');

$PAGE->set_url('/local/rtocompliance/trainer_currency.php', ['trainerid' => $trainerid, 'id' => $id]);
$PAGE->set_title(get_string('trc_pagetitle', 'local_rtocompliance', fullname($traineruser)));
$PAGE->set_heading(get_string('trc_heading', 'local_rtocompliance'));

$activitytypes = [
    '' => get_string('trc_type_select', 'local_rtocompliance'),
    'employment' => get_string('trc_type_employment', 'local_rtocompliance'),
    'consulting' => get_string('trc_type_consulting', 'local_rtocompliance'),
    'projects' => get_string('trc_type_projects', 'local_rtocompliance'),
    'professional_membership' => get_string('trc_type_professional_membership', 'local_rtocompliance'),
    'conferences' => get_string('trc_type_conferences', 'local_rtocompliance'),
    'research' => get_string('trc_type_research', 'local_rtocompliance'),
    'mentoring' => get_string('trc_type_mentoring', 'local_rtocompliance'),
    'cpd' => get_string('trc_type_cpd', 'local_rtocompliance'),
    'work_experience' => get_string('trc_type_work_experience', 'local_rtocompliance'),
    'other' => get_string('trc_type_other', 'local_rtocompliance'),
];

$evidencetypes = [
    '' => get_string('trc_ev_select', 'local_rtocompliance'),
    'employment_contract' => get_string('trc_ev_employment_contract', 'local_rtocompliance'),
    'letter_employer' => get_string('trc_ev_letter_employer', 'local_rtocompliance'),
    'payslips' => get_string('trc_ev_payslips', 'local_rtocompliance'),
    'abn_invoices' => get_string('trc_ev_abn_invoices', 'local_rtocompliance'),
    'membership_card' => get_string('trc_ev_membership_card', 'local_rtocompliance'),
    'conference_cert' => get_string('trc_ev_conference_cert', 'local_rtocompliance'),
    'publication' => get_string('trc_ev_publication', 'local_rtocompliance'),
    'log_hours' => get_string('trc_ev_log_hours', 'local_rtocompliance'),
    'photos' => get_string('trc_ev_photos', 'local_rtocompliance'),
    'reference' => get_string('trc_ev_reference', 'local_rtocompliance'),
    'other' => get_string('trc_ev_other', 'local_rtocompliance'),
];

if ($delete && $id && confirm_sesskey()) {
    $activity = $DB->get_record('local_rtocompliance_trainer_currency', ['id' => $id, 'trainerid' => $trainerid]);
    if ($activity) {
        $DB->delete_records('local_rtocompliance_trainer_currency', ['id' => $id]);

        $log = new stdClass();
        $log->action = 'delete';
        $log->component = 'trainer_currency';
        $log->itemid = $id;
        $log->userid = $USER->id;
        $log->targetuserid = $trainer->userid;
        $log->details = json_encode(['activity_title' => $activity->title, 'type' => $activity->activitytype]);
        $log->ipaddress = getremoteaddr();
        $log->timecreated = time();
        $DB->insert_record('local_rtocompliance_log', $log);
    }
    // FIX-CURRENCY-AUTOSYNC (v4.4.64): keep industrycurrencydate on the trainer
    // record in sync with the most recent activity startdate after delete.
    $latestdate = $DB->get_field_sql(
        'SELECT MAX(startdate) FROM {local_rtocompliance_trainer_currency} WHERE trainerid = ?',
        [$trainerid]
    );
    if (!empty($latestdate)) {
        $DB->set_field('local_rtocompliance_trainers', 'industrycurrencydate', (int)$latestdate, ['id' => $trainerid]);
    }

    redirect(
        new moodle_url('/local/rtocompliance/trainer_currency.php', ['trainerid' => $trainerid]),
        get_string('trc_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

class trainer_currency_form extends moodleform {
    protected function definition() {
        global $DB;
        $mform = $this->_form;
        $activity = $this->_customdata['activity'] ?? null;
        $activitytypes = $this->_customdata['activitytypes'];
        $evidencetypes = $this->_customdata['evidencetypes'];
        $trainerid = $this->_customdata['trainerid'];

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('hidden', 'trainerid', $trainerid);
        $mform->setType('trainerid', PARAM_INT);

        $mform->addElement('header', 'activityheader', get_string('trc_hdr_activity', 'local_rtocompliance'));

        $mform->addElement('select', 'activitytype', get_string('trc_activitytype', 'local_rtocompliance'), $activitytypes);
        $mform->addRule('activitytype', get_string('required'), 'required', null, 'client');

        $mform->addElement('text', 'title', get_string('trc_activitytitle', 'local_rtocompliance'), ['size' => 50]);
        $mform->setType('title', PARAM_TEXT);
        $mform->addRule('title', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('title', 'currency_title', 'local_rtocompliance');

        $mform->addElement('text', 'organisation', get_string('trc_organisation', 'local_rtocompliance'), ['size' => 50]);
        $mform->setType('organisation', PARAM_TEXT);

        $mform->addElement('header', 'datesheader', get_string('trc_hdr_dates', 'local_rtocompliance'));

        $mform->addElement('date_selector', 'startdate', get_string('trc_startdate', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement(
            'advcheckbox',
            'ongoing',
            get_string('trc_ongoing_q', 'local_rtocompliance'),
            get_string('trc_ongoing_desc', 'local_rtocompliance')
        );

        $mform->addElement('date_selector', 'enddate', get_string('trc_enddate', 'local_rtocompliance'), ['optional' => true]);
        $mform->hideIf('enddate', 'ongoing', 'checked');

        $mform->addElement('text', 'hoursperweek', get_string('trc_hoursperweek', 'local_rtocompliance'), ['size' => 5]);
        $mform->setType('hoursperweek', PARAM_INT);

        $mform->addElement('header', 'detailsheader', get_string('trc_hdr_details', 'local_rtocompliance'));

        $mform->addElement(
            'textarea',
            'description',
            get_string('trc_description', 'local_rtocompliance'),
            ['rows' => 4, 'cols' => 60, 'placeholder' => get_string('trc_description_ph', 'local_rtocompliance')]
        );
        $mform->setType('description', PARAM_TEXT);

        $mform->addElement('header', 'evidenceheader', get_string('trc_hdr_evidence', 'local_rtocompliance'));

        $mform->addElement('select', 'evidencetype', get_string('trc_evidencetype', 'local_rtocompliance'), $evidencetypes);

        $mform->addElement(
            'filepicker',
            'evidencefile',
            get_string('trc_uploadevidence', 'local_rtocompliance'),
            null,
            [
                'maxbytes' => 10485760,
                'accepted_types' => ['.pdf', '.doc', '.docx', '.jpg', '.jpeg', '.png'],
            ]
        );

        $mform->addElement('textarea', 'notes', get_string('trc_additionalnotes', 'local_rtocompliance'), ['rows' => 2, 'cols' => 60]);
        $mform->setType('notes', PARAM_TEXT);

        $this->add_action_buttons(true, get_string($activity ? 'trc_updateactivity' : 'trc_addactivity', 'local_rtocompliance'));
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (empty($data['activitytype'])) {
            $errors['activitytype'] = get_string('trc_err_type', 'local_rtocompliance');
        }

        if (empty($data['title'])) {
            $errors['title'] = get_string('trc_err_title', 'local_rtocompliance');
        }

        if (!empty($data['startdate']) && !empty($data['enddate']) && $data['enddate'] < $data['startdate']) {
            $errors['enddate'] = get_string('trc_err_enddate', 'local_rtocompliance');
        }

        return $errors;
    }
}

$activity = null;
if ($id) {
    $activity = $DB->get_record('local_rtocompliance_trainer_currency', ['id' => $id, 'trainerid' => $trainerid], '*', MUST_EXIST);
}

$form = new trainer_currency_form(
    null,
    [
        'activity' => $activity,
        'activitytypes' => $activitytypes,
        'evidencetypes' => $evidencetypes,
        'trainerid' => $trainerid,
    ]
);

if ($activity) {
    $formdata = (object)[
        'id' => $activity->id,
        'trainerid' => $trainerid,
        'activitytype' => $activity->activitytype,
        'title' => $activity->title,
        'organisation' => $activity->organisation,
        'startdate' => $activity->startdate,
        'enddate' => $activity->enddate,
        'ongoing' => $activity->ongoing,
        'hoursperweek' => $activity->hoursperweek,
        'description' => $activity->description,
        'evidencetype' => $activity->evidencetype,
        'notes' => $activity->notes,
    ];
    $form->set_data($formdata);
}

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/rtocompliance/trainer_currency.php', ['trainerid' => $trainerid]));
} else if ($data = $form->get_data()) {
    $record = new stdClass();
    $record->trainerid = $trainerid;
    $record->activitytype = $data->activitytype;
    $record->title = $data->title;
    $record->organisation = $data->organisation ?? '';
    $record->description = $data->description ?? '';
    $record->startdate = $data->startdate ?? 0;
    $record->ongoing = !empty($data->ongoing) ? 1 : 0;
    $record->enddate = $record->ongoing ? 0 : ($data->enddate ?? 0);
    $record->hoursperweek = $data->hoursperweek ?? 0;
    $record->evidencetype = $data->evidencetype ?? '';
    $record->notes = $data->notes ?? '';
    $record->timemodified = time();

    $evidenceitemid = file_get_submitted_draft_itemid('evidencefile');
    if ($evidenceitemid) {
        $fs = get_file_storage();
        $usercontext = context_user::instance($USER->id);
        $files = $fs->get_area_files($usercontext->id, 'user', 'draft', $evidenceitemid, 'id', false);
        if ($files) {
            $file = reset($files);
            $record->evidencefilename = $file->get_filename();
            $record->evidencefileid = $evidenceitemid;
        }
    }

    if (!empty($data->id)) {
        $record->id = $data->id;
        $DB->update_record('local_rtocompliance_trainer_currency', $record);
        $logaction = 'update';
    } else {
        $record->timecreated = time();
        $record->id = $DB->insert_record('local_rtocompliance_trainer_currency', $record);
        $logaction = 'create';
    }

    // EVIDENCE-PERSIST (v5.9.415): the uploaded evidence file was only ever read from
    // the USER'S DRAFT area — file_save_draft_area_files() was never called — so the
    // file was discarded when Moodle cleaned the draft area (~4 days) and the stored
    // evidencefileid (a draft itemid) pointed at nothing. Now persist the draft into
    // the permanent, pluginfile-served 'trainer_evidence' filearea keyed by the record
    // id, and store that record id as the durable evidencefileid.
    if (!empty($evidenceitemid)) {
        file_save_draft_area_files(
            $evidenceitemid,
            context_system::instance()->id,
            'local_rtocompliance',
            'trainer_evidence',
            $record->id,
            ['maxfiles' => 1]
        );
        $DB->set_field('local_rtocompliance_trainer_currency', 'evidencefileid', $record->id, ['id' => $record->id]);
    }

    $log = new stdClass();
    $log->action = $logaction;
    $log->component = 'trainer_currency';
    $log->itemid = $record->id;
    $log->userid = $USER->id;
    $log->targetuserid = $trainer->userid;
    $log->details = json_encode(['activity_title' => $record->title, 'type' => $record->activitytype]);
    $log->ipaddress = getremoteaddr();
    $log->timecreated = time();
    $DB->insert_record('local_rtocompliance_log', $log);

    // FIX-CURRENCY-AUTOSYNC (v4.4.64): keep industrycurrencydate on the trainer
    // record in sync with the most recent activity startdate after save.
    $latestdate = $DB->get_field_sql(
        'SELECT MAX(startdate) FROM {local_rtocompliance_trainer_currency} WHERE trainerid = ?',
        [$trainerid]
    );
    if (!empty($latestdate)) {
        $DB->set_field('local_rtocompliance_trainers', 'industrycurrencydate', (int)$latestdate, ['id' => $trainerid]);
    }

    redirect(
        new moodle_url('/local/rtocompliance/trainer_currency.php', ['trainerid' => $trainerid]),
        get_string('trc_saved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");

$templatedata = [
    'trainername' => fullname($traineruser),
    'isform' => false,
];
if ($action === 'add' || $id) {
    $templatedata['isform'] = true;
    $templatedata['formheading'] = get_string($id ? 'trc_editcurrency' : 'trc_addcurrency', 'local_rtocompliance');
    $templatedata['formhtml'] = $form->render();
} else {
    $templatedata['addurl'] = (new moodle_url(
        '/local/rtocompliance/trainer_currency.php',
        ['trainerid' => $trainerid, 'action' => 'add']
    ))->out(false);
    $templatedata['backurl'] = (new moodle_url('/local/rtocompliance/trainer_edit.php', ['id' => $trainerid]))->out(false);

    $activities = $DB->get_records('local_rtocompliance_trainer_currency', ['trainerid' => $trainerid], 'ongoing DESC, startdate DESC');

    // BUG-MAY1-AUDIT-PASS2 #4 (v4.2.45): simple no-box list (ul.rtoc-vc-list), the same
    // flat pattern used in trainer_voccomp.php (styles.css owns the look).
    $items = [];
    $ongoingcount = 0;
    $evidencecount = 0;
    foreach ($activities as $act) {
        $start = $act->startdate ? userdate($act->startdate, '%b %Y') : '';
        if ($act->ongoing) {
            $period = $start !== ''
                ? get_string('trc_period_ongoing', 'local_rtocompliance', $start)
                : get_string('trc_ongoing', 'local_rtocompliance');
        } else if ($act->enddate) {
            $end = userdate($act->enddate, '%b %Y');
            $period = $start !== ''
                ? get_string('trc_period_range', 'local_rtocompliance', (object)['start' => $start, 'end' => $end])
                : $end;
        } else {
            $period = $start;
        }
        $hasevidence = !empty($act->evidencefilename);
        if ($act->ongoing) {
            $ongoingcount++;
        }
        if ($hasevidence) {
            $evidencecount++;
        }
        $items[] = [
            'title' => $act->title,
            'typelabel' => $activitytypes[$act->activitytype] ?? $act->activitytype,
            'organisation' => $act->organisation,
            'period' => $period,
            'ongoing' => !empty($act->ongoing),
            'hasevidence' => $hasevidence,
            'editurl' => (new moodle_url(
                '/local/rtocompliance/trainer_currency.php',
                ['trainerid' => $trainerid, 'id' => $act->id]
            ))->out(false),
            'deleteurl' => (new moodle_url(
                '/local/rtocompliance/trainer_currency.php',
                ['trainerid' => $trainerid, 'id' => $act->id, 'delete' => 1, 'sesskey' => sesskey()]
            ))->out(false),
        ];
    }
    $templatedata['activities'] = $items;
    $templatedata['hasactivities'] = !empty($items);
    $templatedata['hasongoing'] = $ongoingcount > 0;
    $templatedata['summary'] = get_string('trc_summary', 'local_rtocompliance', (object)[
        'total' => count($items),
        'ongoing' => $ongoingcount,
        'evidence' => $evidencecount,
    ]);
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('trc_heading', 'local_rtocompliance'),
    get_string('trc_edittrainer', 'local_rtocompliance'),
    '/local/rtocompliance/trainer_edit.php?id=' . $trainerid,
    'trainers'
);
echo local_rtocompliance_page_banner(get_string('trc_heading', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/trainer_currency', $templatedata);
echo $OUTPUT->footer();
