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
 * RTO Compliance plugin — trainer_voccomp.php.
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
$saved = optional_param('saved', 0, PARAM_INT);
$deleted = optional_param('deleted', 0, PARAM_INT);

$trainer = $DB->get_record('local_rtocompliance_trainers', ['id' => $trainerid], '*', MUST_EXIST);
$traineruser = $DB->get_record('user', ['id' => $trainer->userid], 'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename');

$PAGE->set_url('/local/rtocompliance/trainer_voccomp.php', ['trainerid' => $trainerid, 'id' => $id]);
$PAGE->set_title(get_string('tvc_pagetitle', 'local_rtocompliance', fullname($traineruser)));
$PAGE->set_heading(get_string('tvc_register', 'local_rtocompliance'));

$activitytypes = [
    '' => get_string('tvc_selectactivitytype', 'local_rtocompliance'),
    'vocational_qualification' => get_string('tvc_relevantvocationqualific', 'local_rtocompliance'),
    'industry_employment' => get_string('tvc_currentrecentindustryemp', 'local_rtocompliance'),
    'workplace_projects' => get_string('tvc_workplacprojectsconsulti', 'local_rtocompliance'),
    'vocational_cpd' => get_string('tvc_vocationcpdrelatedskills', 'local_rtocompliance'),
    'industry_licences' => get_string('tvc_industrylicensestickets', 'local_rtocompliance'),
    'professional_logbook' => get_string('tvc_professipracticelogbook', 'local_rtocompliance'),
    'training_delivery' => get_string('tvc_applicatskillstrainingde', 'local_rtocompliance'),
    'supervisor_work' => get_string('tvc_supervismentorinindustry', 'local_rtocompliance'),
    'other' => get_string('tvc_othervocationevidence', 'local_rtocompliance'),
];

$evidencetypes = [
    '' => get_string('tvc_selectevidencetype', 'local_rtocompliance'),
    'resume_cv' => get_string('tvc_resumecv', 'local_rtocompliance'),
    'statement_service' => get_string('tvc_statemenserviceemployerl', 'local_rtocompliance'),
    'logbook' => get_string('tvc_logbookactivitylog', 'local_rtocompliance'),
    'licence_card' => get_string('tvc_licenceregistracard', 'local_rtocompliance'),
    'cpd_record' => get_string('tvc_ev_cpd', 'local_rtocompliance'),
    'qualification_cert' => get_string('tvc_qualificcertifictranscri', 'local_rtocompliance'),
    'position_description' => get_string('tvc_positiondescriptjobspec', 'local_rtocompliance'),
    'industry_reference' => get_string('tvc_industryreferenctestimon', 'local_rtocompliance'),
    'project_portfolio' => get_string('tvc_projectportfolisamples', 'local_rtocompliance'),
    'payslips' => get_string('tvc_payslipsinvoices', 'local_rtocompliance'),
    'other' => get_string('tvc_otherdocument', 'local_rtocompliance'),
];

$tablename = 'local_rtocompliance_trainer_voccomp';
$tableexists = $DB->get_manager()->table_exists($tablename);

if (!$tableexists) {
    $PAGE->add_body_class("path-local-rtocompliance");
    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('tvc_register', 'local_rtocompliance'),
        get_string('tvc_edittrainer', 'local_rtocompliance'),
        '/local/rtocompliance/trainer_edit.php?id=' . $trainerid,
        'trainers'
    );
    echo html_writer::div(
        get_string('tvc_upgrade_required', 'local_rtocompliance'),
        'alert alert-warning'
    );
    echo html_writer::link(
        new moodle_url('/local/rtocompliance/trainer_edit.php', ['id' => $trainerid]),
        get_string('tvc_backtotrainer', 'local_rtocompliance'),
        ['class' => 'btn btn-secondary tvc-mt15']
    );
    echo $OUTPUT->footer();
    return;
}

if ($delete && $id && confirm_sesskey()) {
    $activity = $DB->get_record($tablename, ['id' => $id, 'trainerid' => $trainerid]);
    if ($activity) {
        $DB->delete_records($tablename, ['id' => $id]);

        $log = new stdClass();
        $log->action = 'delete';
        $log->component = 'trainer_voccomp';
        $log->itemid = $id;
        $log->userid = $USER->id;
        $log->targetuserid = $trainer->userid;
        $log->details = json_encode(['activity_title' => $activity->title, 'type' => $activity->activitytype]);
        $log->ipaddress = getremoteaddr();
        $log->timecreated = time();
        $DB->insert_record('local_rtocompliance_log', $log);
    }
    // FIX-VOCCOMP-AUTOSYNC (v4.4.64): keep vocationalcompetencydate on the trainer
    // record in sync with the most recent activity startdate after delete.
    $latestdate = $DB->get_field_sql(
        'SELECT MAX(startdate) FROM {local_rtocompliance_trainer_voccomp} WHERE trainerid = ?',
        [$trainerid]
    );
    if (!empty($latestdate)) {
        $DB->set_field('local_rtocompliance_trainers', 'vocationalcompetencydate', (int)$latestdate, ['id' => $trainerid]);
    }

    redirect(new moodle_url('/local/rtocompliance/trainer_voccomp.php', ['trainerid' => $trainerid, 'deleted' => 1]));
}

class trainer_voccomp_form extends moodleform {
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

        $mform->addElement('header', 'activityheader', get_string('tvc_vocationcompetenactivity', 'local_rtocompliance'));

        $mform->addElement('select', 'activitytype', get_string('tvc_activitytype', 'local_rtocompliance'), $activitytypes);
        $mform->addRule('activitytype', get_string('required'), 'required', null, 'client');

        $mform->addElement('text', 'title', get_string('tvc_activitytitlecontext', 'local_rtocompliance'), ['size' => 50, 'placeholder' => get_string('tvc_egowneroperator', 'local_rtocompliance')]);
        $mform->setType('title', PARAM_TEXT);
        $mform->addRule('title', get_string('required'), 'required', null, 'client');

        $mform->addElement('text', 'qualification', get_string('tvc_relatedqualifics', 'local_rtocompliance'), ['size' => 50, 'placeholder' => get_string('tvc_qual_ph', 'local_rtocompliance')]);
        $mform->setType('qualification', PARAM_TEXT);
        $mform->addHelpButton('qualification', 'voccomp_qualification', 'local_rtocompliance');

        $mform->addElement('text', 'organisation', get_string('tvc_organisaemployer', 'local_rtocompliance'), ['size' => 50]);
        $mform->setType('organisation', PARAM_TEXT);

        $mform->addElement('header', 'datesheader', get_string('tvc_activitydates', 'local_rtocompliance'));

        $mform->addElement('date_selector', 'startdate', get_string('tvc_startdate', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement('advcheckbox', 'ongoing', get_string('tvc_stillongoing', 'local_rtocompliance'), get_string('tvc_activitycurrentlongoing', 'local_rtocompliance'));

        $mform->addElement('date_selector', 'enddate', get_string('tvc_enddate', 'local_rtocompliance'), ['optional' => true]);
        $mform->hideIf('enddate', 'ongoing', 'checked');

        $mform->addElement('text', 'totalhours', get_string('tvc_totalhoursifapplicab', 'local_rtocompliance'), ['size' => 5]);
        $mform->setType('totalhours', PARAM_INT);

        $mform->addElement('header', 'detailsheader', get_string('tvc_activitydetails', 'local_rtocompliance'));

        // FIX-RTO-TESTER-FEEDBACK-MAY1 #5: add an "AI Generate" button next to
        // the Description of Vocational Practice textarea.  The button calls
        // ajax.php?action=ai_voccomp_description and pipes the seed fields
        // (activity title, qualification, organisation, dates) so the backend
        // can produce a tailored draft the trainer can edit.
        $mform->addElement(
            'textarea',
            'description',
            get_string('tvc_descriptvocationpractice', 'local_rtocompliance'),
            [
                'rows'        => 5,
                'cols'        => 60,
                'placeholder' => get_string('tvc_describewhatvocationskil', 'local_rtocompliance'),
            ]
        );
        $mform->setType('description', PARAM_TEXT);
        $mform->addElement(
            'static',
            'voccompaihelp',
            '',
            // FIX-MAY4-AI-BUTTON-STYLE (v4.4.44): btn-outline-primary rendered as a
            // hollow/ghost button that appeared visually broken inside the rtoc-ai-box
            // div when the form was loaded in edit mode.  Changed to btn-primary to
            // match the solid AI buttons used throughout the rest of the plugin.
            html_writer::div(
                html_writer::tag(
                    'button',
                    '<i class="fa fa-magic" aria-hidden="true"></i> ' . get_string('tvc_ai_generate', 'local_rtocompliance'),
                    [
                        'type' => 'button',
                        'id' => 'rtoc-ai-voccomp-desc',
                        'class' => 'btn btn-sm btn-primary',
                        'title' => get_string('tvc_ai_generate_t', 'local_rtocompliance'),
                    ]
                ) .
                html_writer::span('', 'rtoc-ai-status', ['id' => 'rtoc-ai-voccomp-desc-status']) .
                html_writer::tag('small', get_string('tvc_ai_hint', 'local_rtocompliance'), ['class' => 'rtoc-ai-hint d-block mt-1 text-muted']),
                'rtoc-ai-box'
            )
        );

        $mform->addElement('header', 'evidenceheader', get_string('tvc_evidence', 'local_rtocompliance'));

        $mform->addElement('select', 'evidencetype', get_string('tvc_evidencetype', 'local_rtocompliance'), $evidencetypes);

        $mform->addElement(
            'filepicker',
            'evidencefile',
            get_string('tvc_uploadevidence', 'local_rtocompliance'),
            null,
            [
                'maxbytes' => 10485760,
                'accepted_types' => ['*'],
            ]
        );
        // FIX-MAY4-FILETYPE-HINT (v4.4.44): same as tas_consultation.php fix —
        // addElement('static') wrapped the text in fitem/felement divs that render
        // as a bordered box.  addElement('html') injects the text directly.
        $mform->addElement(
            'html',
            html_writer::tag('p', get_string('tasc_filetypes', 'local_rtocompliance'), ['class' => 'text-muted tvc-filetypes'])
        );

        $mform->addElement('textarea', 'notes', get_string('tvc_additionnotes', 'local_rtocompliance'), ['rows' => 2, 'cols' => 60]);
        $mform->setType('notes', PARAM_TEXT);

        $this->add_action_buttons(true, $activity ? get_string('tvc_updateactivity', 'local_rtocompliance') : get_string('tvc_addactivity', 'local_rtocompliance'));
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (empty($data['activitytype'])) {
            $errors['activitytype'] = get_string('tvc_pleaseselectactivitytype', 'local_rtocompliance');
        }

        if (empty($data['title'])) {
            $errors['title'] = get_string('tvc_pleaseenteractivitytitle', 'local_rtocompliance');
        }

        if (!empty($data['startdate']) && !empty($data['enddate']) && $data['enddate'] < $data['startdate']) {
            $errors['enddate'] = get_string('tvc_enddatecannotbefore', 'local_rtocompliance');
        }

        return $errors;
    }
}

$activity = null;
if ($id) {
    $activity = $DB->get_record($tablename, ['id' => $id, 'trainerid' => $trainerid], '*', MUST_EXIST);
}

$form = new trainer_voccomp_form(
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
        'qualification' => $activity->qualification,
        'organisation' => $activity->organisation,
        'startdate' => $activity->startdate,
        'enddate' => $activity->enddate,
        'ongoing' => $activity->ongoing,
        'totalhours' => $activity->totalhours,
        'description' => $activity->description,
        'evidencetype' => $activity->evidencetype,
        'notes' => $activity->notes,
    ];
    $form->set_data($formdata);
}

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/rtocompliance/trainer_voccomp.php', ['trainerid' => $trainerid]));
} else if ($data = $form->get_data()) {
    $record = new stdClass();
    $record->trainerid = $trainerid;
    $record->activitytype = $data->activitytype;
    $record->title = $data->title;
    $record->qualification = $data->qualification ?? '';
    $record->organisation = $data->organisation ?? '';
    $record->description = $data->description ?? '';
    $record->startdate = $data->startdate ?? 0;
    $record->ongoing = !empty($data->ongoing) ? 1 : 0;
    $record->enddate = $record->ongoing ? 0 : ($data->enddate ?? 0);
    $record->totalhours = $data->totalhours ?? 0;
    $record->evidencetype = $data->evidencetype ?? '';
    $record->notes = $data->notes ?? '';
    $record->timemodified = time();

    // Close session before file operations to prevent "session mutated after close" warning.
    // File storage API may call write_close() internally; we must not write to $SESSION after this.
    \core\session\manager::write_close();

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
        $DB->update_record($tablename, $record);
        $logaction = 'update';
    } else {
        $record->timecreated = time();
        $record->id = $DB->insert_record($tablename, $record);
        $logaction = 'create';
    }

    // EVIDENCE-PERSIST (v5.9.415): persist the uploaded evidence from the transient
    // draft area into the permanent, pluginfile-served 'trainer_voccomp_evidence'
    // filearea (its own area, so its record ids can't collide with trainer_currency's
    // in a shared area). file_save_draft_area_files() was previously never called, so
    // the file was lost on draft cleanup.
    if (!empty($evidenceitemid)) {
        file_save_draft_area_files(
            $evidenceitemid,
            context_system::instance()->id,
            'local_rtocompliance',
            'trainer_voccomp_evidence',
            $record->id,
            ['maxfiles' => 1]
        );
        $DB->set_field($tablename, 'evidencefileid', $record->id, ['id' => $record->id]);
    }

    $log = new stdClass();
    $log->action = $logaction;
    $log->component = 'trainer_voccomp';
    $log->itemid = $record->id;
    $log->userid = $USER->id;
    $log->targetuserid = $trainer->userid;
    $log->details = json_encode(['activity_title' => $record->title, 'type' => $record->activitytype]);
    $log->ipaddress = getremoteaddr();
    $log->timecreated = time();
    $DB->insert_record('local_rtocompliance_log', $log);

    // FIX-VOCCOMP-AUTOSYNC (v4.4.64): keep vocationalcompetencydate on the trainer
    // record in sync with the most recent activity startdate after save.
    // session was already closed above (write_close) so use direct DB call only.
    $latestdate = $DB->get_field_sql(
        'SELECT MAX(startdate) FROM {local_rtocompliance_trainer_voccomp} WHERE trainerid = ?',
        [$trainerid]
    );
    if (!empty($latestdate)) {
        $DB->set_field('local_rtocompliance_trainers', 'vocationalcompetencydate', (int)$latestdate, ['id' => $trainerid]);
    }

    // Use URL param for success message — avoids writing to $SESSION after write_close().
    redirect(new moodle_url('/local/rtocompliance/trainer_voccomp.php', ['trainerid' => $trainerid, 'saved' => 1]));
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('tvc_register', 'local_rtocompliance'),
    get_string('tvc_edittrainer', 'local_rtocompliance'),
    '/local/rtocompliance/trainer_edit.php?id=' . $trainerid,
    'trainers'
);
echo local_rtocompliance_page_banner(get_string('tvc_register', 'local_rtocompliance'));

$notices = '';
if ($saved) {
    $notices .= $OUTPUT->notification(get_string('tvc_saved', 'local_rtocompliance'), 'success');
}
if ($deleted) {
    $notices .= $OUTPUT->notification(get_string('tvc_deleted', 'local_rtocompliance'), 'success');
}

$ctx = [
    'trainername' => fullname($traineruser),
    'notices' => $notices,
    'showform' => ($action === 'add' || $id),
    'backurl' => (new moodle_url('/local/rtocompliance/trainer_edit.php', ['id' => $trainerid]))->out(false),
];

if ($ctx['showform']) {
    $ctx['formheading'] = get_string($id ? 'tvc_form_edit' : 'tvc_form_add', 'local_rtocompliance');
    $ctx['formhtml'] = $form->render();
} else {
    $ctx['addurl'] = (new moodle_url(
        '/local/rtocompliance/trainer_voccomp.php',
        ['trainerid' => $trainerid, 'action' => 'add']
    ))->out(false);

    $activities = $DB->get_records($tablename, ['trainerid' => $trainerid], 'ongoing DESC, startdate DESC');
    $items = [];
    $ongoingcount = 0;
    $evidencecount = 0;
    foreach ($activities as $act) {
        $period = '';
        if ($act->startdate) {
            $period = userdate($act->startdate, '%b %Y');
        }
        if ($act->ongoing) {
            $period = get_string('tvc_period_ongoing', 'local_rtocompliance', $period);
        } else if ($act->enddate) {
            $period = get_string('tvc_period_range', 'local_rtocompliance', (object) [
                'start' => $period,
                'end' => userdate($act->enddate, '%b %Y'),
            ]);
        }
        if ($act->ongoing) {
            $ongoingcount++;
        }
        $hasevidence = !empty($act->evidencefilename);
        if ($hasevidence) {
            $evidencecount++;
        }
        $items[] = [
            'activitytitle' => $act->title,
            'typelabel' => $activitytypes[$act->activitytype] ?? $act->activitytype,
            'qualification' => $act->qualification,
            'period' => $period,
            'ongoing' => !empty($act->ongoing),
            'hasevidence' => $hasevidence,
            'editurl' => (new moodle_url(
                '/local/rtocompliance/trainer_voccomp.php',
                ['trainerid' => $trainerid, 'id' => $act->id]
            ))->out(false),
            'deleteurl' => (new moodle_url(
                '/local/rtocompliance/trainer_voccomp.php',
                ['trainerid' => $trainerid, 'id' => $act->id, 'delete' => 1, 'sesskey' => sesskey()]
            ))->out(false),
        ];
    }
    $ctx['hasactivities'] = !empty($items);
    $ctx['activities'] = $items;
    if ($items) {
        $ctx['summaryclass'] = $ongoingcount > 0 ? 'success' : 'warning';
        $ctx['summary'] = get_string('tvc_summary', 'local_rtocompliance', (object) [
            'total' => count($items),
            'ongoing' => $ongoingcount,
            'evidence' => $evidencecount,
        ]);
        $ctx['missingevidence'] = $evidencecount < count($items);
    }
}

echo $OUTPUT->render_from_template('local_rtocompliance/trainer_voccomp', $ctx);

// FIX-RTO-TESTER-FEEDBACK-MAY1 #5 (v4.2.42): wire the "AI Generate Description"
// button.  Posts seed fields to ajax.php?action=ai_draft_text and writes the
// returned text into the textarea.
$PAGE->requires->js_call_amd('local_rtocompliance/ai_draft', 'voccomp', [[
    'replace' => get_string('ai_replace_confirm', 'local_rtocompliance'),
    'generating' => get_string('ai_generating', 'local_rtocompliance'),
    'inserted' => get_string('ai_draft_inserted', 'local_rtocompliance'),
    'failed' => get_string('ai_draft_failed', 'local_rtocompliance'),
    'network' => get_string('ai_draft_network', 'local_rtocompliance'),
]]);

echo $OUTPUT->footer();
