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
 * RTO Compliance plugin — governance_edit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\form\governance_form;

admin_externalpage_setup('local_rtocompliance_governancepage');
require_login();
// ACCESS (v6.3.7): admin_externalpage_setup() above already enforces the capability this
// page was registered with in settings.php ('local/rtocompliance:manage'). Stating it
// explicitly as well makes the requirement visible in this file rather than only in the
// settings registration, and costs nothing — it is the same check.
require_capability('local/rtocompliance:manage', context_system::instance());
$context = context_system::instance();

$id = optional_param('id', 0, PARAM_INT);
$delete = optional_param('delete', 0, PARAM_INT);
$type = optional_param('type', 'persons', PARAM_ALPHA);
if (!in_array($type, ['persons', 'changes', 'adc'], true)) {
    $type = 'persons';
}

$PAGE->set_url(new moodle_url('/local/rtocompliance/governance_edit.php', ['id' => $id, 'type' => $type]));

// GOVERNANCE-TYPE-ROUTING (v5.9.414): governance.php links to this page with
// type=changes (Material Changes) and type=adc (Annual Declaration of Compliance),
// but the editor previously ignored $type and always read/wrote the govpersons
// table — so those two records could never be created and clicking "Edit" on one
// threw a fatal MUST_EXIST ("can not find data record") because the id belonged to
// a different table. These two branches handle their own tables and then exit,
// leaving the original governing-person flow (type=persons) below untouched.
if ($type === 'changes' || $type === 'adc') {
    $backurl = new moodle_url(
        '/local/rtocompliance/governance.php',
        ['tab' => $type === 'changes' ? 'changes' : 'adc']
    );
    $table   = $type === 'changes' ? 'local_rtocompliance_materialchanges' : 'local_rtocompliance_adc';
    $record  = $id ? $DB->get_record($table, ['id' => $id], '*', MUST_EXIST) : null;

    // Delete.
    if ($delete && $id && confirm_sesskey()) {
        $DB->delete_records($table, ['id' => $id]);
        if (function_exists('local_rtocompliance_log_action')) {
            local_rtocompliance_log_action('delete', $type === 'changes' ? 'materialchange' : 'adc', $id, []);
        }
        redirect($backurl, get_string('gove_deleted', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    // Save.
    if (optional_param('savegov', 0, PARAM_INT) && confirm_sesskey()) {
        $now = time();
        $rec = new stdClass();
        if ($type === 'changes') {
            $effective = strtotime(optional_param('effectivedate', '', PARAM_TEXT)) ?: $now;
            $rec->reference             = trim(optional_param('reference', '', PARAM_TEXT)) ?: ('MC-' . date('Y') . '-' . substr((string)$now, -4));
            $rec->changetype            = optional_param('changetype', 'other', PARAM_ALPHA);
            $rec->changedescription     = optional_param('changedescription', '', PARAM_TEXT);
            $rec->effectivedate         = $effective;
            // ASQA notification deadline: 10 business days ≈ 14 calendar days from effective date.
            $rec->notificationdeadline  = $effective + (14 * DAYSECS);
            $rec->asqanotified          = optional_param('asqanotified', 0, PARAM_INT) ? 1 : 0;
            $ndate                      = optional_param('asqanotificationdate', '', PARAM_TEXT);
            $rec->asqanotificationdate  = ($rec->asqanotified && $ndate) ? strtotime($ndate) : null;
            $rec->asqaacknowledged      = optional_param('asqaacknowledged', 0, PARAM_INT) ? 1 : 0;
            $rec->asqareference         = optional_param('asqareference', '', PARAM_TEXT);
            $rec->status                = optional_param('status', 'pending', PARAM_ALPHA);
            $rec->impactassessment      = optional_param('impactassessment', '', PARAM_TEXT);
            $rec->mitigationactions     = optional_param('mitigationactions', '', PARAM_TEXT);
            $rec->evidence              = optional_param('evidence', '', PARAM_TEXT);
            $rec->notes                 = optional_param('notes', '', PARAM_TEXT);
        } else { // Adc
            $rec->year                  = optional_param('year', (int) date('Y'), PARAM_INT);
            $rec->duedate               = strtotime(optional_param('duedate', '', PARAM_TEXT)) ?: $now;
            $sdate                      = optional_param('submissiondate', '', PARAM_TEXT);
            $rec->submissiondate        = $sdate ? strtotime($sdate) : null;
            $rec->submittedby           = $rec->submissiondate ? $USER->id : null;
            $rec->declarantname         = optional_param('declarantname', '', PARAM_TEXT);
            $rec->declarantposition     = optional_param('declarantposition', '', PARAM_TEXT);
            $rec->declarationtext       = optional_param('declarationtext', '', PARAM_TEXT);
            $rec->evidencecount         = optional_param('evidencecount', 0, PARAM_INT);
            $rec->status                = optional_param('status', 'due', PARAM_ALPHA);
            $rec->asqaconfirmationref   = optional_param('asqaconfirmationref', '', PARAM_TEXT);
            $rec->notes                 = optional_param('notes', '', PARAM_TEXT);
        }
        $rec->timemodified = $now;
        if ($id > 0) {
            $rec->id = $id;
            $DB->update_record($table, $rec);
            $msg = get_string('gove_updated', 'local_rtocompliance');
        } else {
            $rec->timecreated = $now;
            if ($type === 'adc') {
                $rec->createdby = $USER->id;
            }
            $DB->insert_record($table, $rec);
            $msg = get_string('gove_saved', 'local_rtocompliance');
        }
        if (function_exists('local_rtocompliance_log_action')) {
            local_rtocompliance_log_action(
                $id ? 'update' : 'create',
                $type === 'changes' ? 'materialchange' : 'adc',
                $id,
                []
            );
        }
        redirect($backurl, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
    }

    // Render.
    $heading = $type === 'changes'
        ? get_string($id ? 'gove_edit_change' : 'gove_record_change', 'local_rtocompliance')
        : get_string($id ? 'gove_edit_adc' : 'gove_start_adc', 'local_rtocompliance');
    $PAGE->set_title($heading);
    $PAGE->add_body_class('path-local-rtocompliance');

    $fdate = function ($ts) {
        return (!empty($ts)) ? date('Y-m-d', (int) $ts) : '';
    };
    $gs = function (string $key): string {
        return get_string($key, 'local_rtocompliance');
    };
    // Field builders for local_rtocompliance/trainers_simple_form.
    $text = function ($name, $labelkey, $val, $ph = '', $inputtype = 'text') use ($gs) {
        return ['groupclass' => 'form-group gove-group', 'labelclass' => 'gove-label', 'label' => $gs($labelkey),
            'fieldname' => $name, 'istext' => true, 'inputtype' => $inputtype, 'value' => (string)$val, 'placeholder' => $ph];
    };
    $area = function ($name, $labelkey, $val) use ($gs) {
        return ['groupclass' => 'form-group gove-group', 'labelclass' => 'gove-label', 'label' => $gs($labelkey),
            'fieldname' => $name, 'isarea' => true, 'rows' => 3, 'value' => (string)$val, 'placeholder' => ''];
    };
    $select = function ($name, $labelkey, $optkeys, $prefix, $val) use ($gs) {
        $options = [];
        foreach ($optkeys as $opt) {
            $options[] = ['value' => $opt, 'label' => $gs($prefix . $opt), 'selected' => (string)$opt === (string)$val];
        }
        return ['groupclass' => 'form-group gove-group', 'labelclass' => 'gove-label', 'label' => $gs($labelkey),
            'fieldname' => $name, 'isselect' => true, 'options' => $options];
    };
    $check = function ($name, $labelkey, $val) use ($gs) {
        return ['groupclass' => 'form-group gove-group', 'label' => $gs($labelkey), 'fieldname' => $name,
            'ischeck' => true, 'checked' => (bool)$val];
    };

    if ($type === 'changes') {
        $fields = [
            $text('reference', 'gove_reference', $record->reference ?? '', $gs('gove_reference_ph')),
            $select(
                'changetype',
                'gove_changetype',
                ['governance', 'ownership', 'location', 'scope', 'other'],
                'gove_ct_',
                $record->changetype ?? 'governance'
            ),
            $area('changedescription', 'gove_changedesc', $record->changedescription ?? ''),
            $text('effectivedate', 'gove_effectivedate', $fdate($record->effectivedate ?? 0), '', 'date'),
            ['isnote' => true, 'notetext' => $gs('gove_10day_note')],
            $check('asqanotified', 'gove_asqanotified', !empty($record->asqanotified)),
            $text('asqanotificationdate', 'gove_asqanotifieddate', $fdate($record->asqanotificationdate ?? 0), '', 'date'),
            $check('asqaacknowledged', 'gove_asqaack', !empty($record->asqaacknowledged)),
            $text('asqareference', 'gove_asqaref', $record->asqareference ?? ''),
            $select(
                'status',
                'gove_status',
                ['pending', 'notified', 'acknowledged', 'completed', 'overdue'],
                'gove_st_',
                $record->status ?? 'pending'
            ),
            $area('impactassessment', 'gove_impact', $record->impactassessment ?? ''),
            $area('mitigationactions', 'gove_mitigation', $record->mitigationactions ?? ''),
            $area('evidence', 'gove_evidence', $record->evidence ?? ''),
            $area('notes', 'gove_notes', $record->notes ?? ''),
        ];
    } else { // Adc.
        $fields = [
            $text('year', 'gove_year', $record->year ?? date('Y'), '', 'number'),
            $text('duedate', 'gove_duedate', $fdate($record->duedate ?? 0), '', 'date'),
            $text('declarantname', 'gove_declarantname', $record->declarantname ?? ''),
            $text('declarantposition', 'gove_declarantposition', $record->declarantposition ?? ''),
            $area('declarationtext', 'gove_declaration', $record->declarationtext ?? ''),
            $text('evidencecount', 'gove_evidencecount', $record->evidencecount ?? 0, '', 'number'),
            $text('submissiondate', 'gove_submissiondate', $fdate($record->submissiondate ?? 0), '', 'date'),
            $select(
                'status',
                'gove_status',
                ['due', 'inprogress', 'submitted', 'confirmed'],
                'gove_st_',
                $record->status ?? 'due'
            ),
            $text('asqaconfirmationref', 'gove_asqaconfref', $record->asqaconfirmationref ?? ''),
            $area('notes', 'gove_notes', $record->notes ?? ''),
        ];
    }

    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        $heading,
        get_string('governance', 'local_rtocompliance'),
        '/local/rtocompliance/governance.php',
        'governance'
    );
    echo local_rtocompliance_page_banner($heading);
    echo $OUTPUT->render_from_template('local_rtocompliance/trainers_simple_form', [
        'wrapcontainer' => false,
        'formaction' => (new moodle_url('/local/rtocompliance/governance_edit.php', ['id' => $id, 'type' => $type]))->out(false),
        'formclass' => 'gove-form',
        'hiddens' => [['name' => 'sesskey', 'value' => sesskey()], ['name' => 'savegov', 'value' => '1']],
        'fields' => $fields,
        'actionsclass' => 'gove-actions',
        'submitlabel' => $gs($id ? 'gove_update' : 'gove_save'),
        'cancelurl' => $backurl->out(false),
        'cancellabel' => get_string('cancel'),
        'deleteurl' => $id ? (new moodle_url(
            '/local/rtocompliance/governance_edit.php',
            ['id' => $id, 'type' => $type, 'delete' => 1, 'sesskey' => sesskey()]
        ))->out(false) : '',
        'deletelabel' => get_string('delete'),
        'deleteconfirm' => $gs('gove_delete_confirm'),
    ]);
    echo $OUTPUT->footer();
    exit;
}

$person = null;
if ($id) {
    $person = $DB->get_record('local_rtocompliance_govpersons', ['id' => $id], '*', MUST_EXIST);
    $PAGE->set_title(get_string('gove_edit_person', 'local_rtocompliance'));
    $PAGE->navbar->add(get_string('governance', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/governance.php'));
    $PAGE->navbar->add(get_string('gove_edit_person_nav', 'local_rtocompliance'));
} else {
    $PAGE->set_title(get_string('gove_new_person', 'local_rtocompliance'));
    $PAGE->navbar->add(get_string('governance', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/governance.php'));
    $PAGE->navbar->add(get_string('gove_new_person_nav', 'local_rtocompliance'));
}

if ($delete && $id && confirm_sesskey()) {
    $DB->delete_records('local_rtocompliance_govpersons', ['id' => $id]);
    redirect(
        new moodle_url('/local/rtocompliance/governance.php'),
        get_string('governance_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$form = new governance_form(null, ['person' => $person]);

if ($person) {
    $form->set_data($person);
}

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/rtocompliance/governance.php'));
} else if ($data = $form->get_data()) {
    $now = time();

    $record = new stdClass();
    $record->fullname = $data->fullname;
    $record->positiontype = $data->positiontype;
    $record->position = $data->positiontitle ?? '';
    $record->email = $data->email ?? '';
    $record->phone = $data->phone ?? '';
    $record->appointmentdate = $data->appointmentdate;
    $record->cessationdate = $data->cessationdate ?? null;
    $record->fitproperdeclared = $data->fitproperdeclared;
    $record->fitproperdeclareddate = $data->fitproperdeclared ? ($data->fitproperdeclareddate ?? null) : null;
    $record->suitabilityassessed = $data->suitabilityassessed;
    $record->suitabilityassesseddate = $data->suitabilityassessed ? ($data->suitabilityassesseddate ?? null) : null;
    // Note: suitabilityevidencefile stored in notes if no dedicated column exists
    if (!empty($data->suitabilityevidencefile)) {
        $evidencenote = get_string('gove_suitevidence', 'local_rtocompliance', $data->suitabilityevidencefile);
        $record->notes = !empty($data->notes) ? ($evidencenote . "\n" . $data->notes) : $evidencenote;
    } else {
        $record->notes = $data->notes ?? '';
    }
    $record->policecheckdate = $data->policecheckdate ?? null;
    $record->policecheckstatus = $data->policecheckstatus ?? '';
    $record->status = $data->status;
    $record->timemodified = $now;

    if ($id > 0) {
        $record->id = $id;
        $DB->update_record('local_rtocompliance_govpersons', $record);
        $message = get_string('governance_updated', 'local_rtocompliance');
    } else {
        $record->timecreated = $now;
        $record->createdby = $USER->id;
        $DB->insert_record('local_rtocompliance_govpersons', $record);
        $message = get_string('governance_created', 'local_rtocompliance');
    }

    redirect(
        new moodle_url('/local/rtocompliance/governance.php'),
        $message,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string($id ? 'gove_edit_person' : 'gove_new_person', 'local_rtocompliance'), get_string('governance', 'local_rtocompliance'), '/local/rtocompliance/governance.php', 'governance');
echo local_rtocompliance_page_banner(get_string($id ? 'gove_edit_person' : 'gove_new_person', 'local_rtocompliance'));

$form->display();

echo $OUTPUT->footer();
