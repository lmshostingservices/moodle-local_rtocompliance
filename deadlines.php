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
 * RTO Compliance plugin — deadlines.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/formslib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_dashboard');
require_login();
// ACCESS (v6.3.7): admin_externalpage_setup() above already enforces the capability this
// page was registered with in settings.php ('local/rtocompliance:manage'). Stating it
// explicitly as well makes the requirement visible in this file rather than only in the
// settings registration, and costs nothing — it is the same check.
require_capability('local/rtocompliance:manage', context_system::instance());
$context = context_system::instance();

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url('/local/rtocompliance/deadlines.php');
$PAGE->set_title(get_string('upcoming_deadlines', 'local_rtocompliance'));
$PAGE->set_heading(get_string('upcoming_deadlines', 'local_rtocompliance'));


if ($action === 'complete' && $id && confirm_sesskey()) {
    $deadline = $DB->get_record('local_rtocompliance_deadlines', ['id' => $id], '*', MUST_EXIST);
    $deadline->status = 'completed';
    $deadline->completedby = $USER->id;
    $deadline->completeddate = time();
    $deadline->timemodified = time();

    if ($deadline->recurring && $deadline->recurringperiod) {
        $newduedate = $deadline->duedate;
        switch ($deadline->recurringperiod) {
            case 'yearly':
                $newduedate = strtotime('+1 year', $deadline->duedate);
                break;
            case 'quarterly':
                $newduedate = strtotime('+3 months', $deadline->duedate);
                break;
            case 'monthly':
                $newduedate = strtotime('+1 month', $deadline->duedate);
                break;
        }

        $newdeadline = clone $deadline;
        unset($newdeadline->id);
        $newdeadline->duedate = $newduedate;
        $newdeadline->title = preg_replace('/\d{4}/', date('Y', $newduedate), $deadline->title);
        $newdeadline->status = 'pending';
        $newdeadline->completedby = null;
        $newdeadline->completeddate = null;
        $newdeadline->timecreated = time();
        $newdeadline->timemodified = time();
        $DB->insert_record('local_rtocompliance_deadlines', $newdeadline);
    }

    $DB->update_record('local_rtocompliance_deadlines', $deadline);
    redirect($PAGE->url, get_string('tdl_completed', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
}

if ($action === 'delete' && $id && confirm_sesskey()) {
    $DB->delete_records('local_rtocompliance_deadlines', ['id' => $id]);
    redirect($PAGE->url, get_string('tdl_deleted', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
}

class deadline_form extends moodleform {
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('text', 'title', get_string('tdl_title', 'local_rtocompliance'), ['size' => 60]);
        $mform->setType('title', PARAM_TEXT);
        $mform->addRule('title', null, 'required', null, 'client');

        $mform->addElement('textarea', 'description', get_string('tdl_description', 'local_rtocompliance'), ['rows' => 2, 'cols' => 60]);
        $mform->setType('description', PARAM_TEXT);

        $types = [
            'tva' => get_string('tdl_type_tva', 'local_rtocompliance'),
            'qi' => get_string('tdl_type_qi', 'local_rtocompliance'),
            'declaration' => get_string('tdl_type_declaration', 'local_rtocompliance'),
            'audit' => get_string('tdl_type_audit', 'local_rtocompliance'),
            'other' => get_string('tdl_type_other', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'deadlinetype', get_string('tdl_type', 'local_rtocompliance'), $types);

        $mform->addElement('date_selector', 'duedate', get_string('tdl_duedate', 'local_rtocompliance'));
        $mform->addRule('duedate', null, 'required', null, 'client');

        $mform->addElement('text', 'reminderdays', get_string('tdl_reminderdays', 'local_rtocompliance'), ['size' => 5]);
        $mform->setType('reminderdays', PARAM_INT);
        $mform->setDefault('reminderdays', 30);

        $mform->addElement(
            'advcheckbox',
            'recurring',
            get_string('tdl_recurring', 'local_rtocompliance'),
            get_string('tdl_recurring_desc', 'local_rtocompliance')
        );

        $periods = [
            'yearly' => get_string('tdl_period_yearly', 'local_rtocompliance'),
            'quarterly' => get_string('tdl_period_quarterly', 'local_rtocompliance'),
            'monthly' => get_string('tdl_period_monthly', 'local_rtocompliance'),
        ];
        $mform->addElement('select', 'recurringperiod', get_string('tdl_repeatperiod', 'local_rtocompliance'), $periods);
        $mform->disabledIf('recurringperiod', 'recurring', 'notchecked');

        $this->add_action_buttons(true, get_string('tdl_savedeadline', 'local_rtocompliance'));
    }
}

// Check if table exists
$tableexists = $DB->get_manager()->table_exists('local_rtocompliance_deadlines');

$form = new deadline_form();

if ($form->is_cancelled()) {
    redirect($PAGE->url);
} else if ($data = $form->get_data()) {
    if (!$tableexists) {
        redirect(
            $PAGE->url,
            get_string('tdl_notable', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $record = new stdClass();
    $record->deadlinetype = $data->deadlinetype;
    $record->title = $data->title;
    $record->description = $data->description ?? '';
    $record->duedate = $data->duedate;
    $record->reminderdays = $data->reminderdays;
    $record->recurring = $data->recurring ?? 0;
    $record->recurringperiod = $data->recurring ? ($data->recurringperiod ?? 'yearly') : null;
    $record->status = 'pending';
    $record->timemodified = time();

    if (!empty($data->id)) {
        $record->id = $data->id;
        $DB->update_record('local_rtocompliance_deadlines', $record);
    } else {
        $record->timecreated = time();
        $DB->insert_record('local_rtocompliance_deadlines', $record);
    }

    redirect($PAGE->url, get_string('tdl_saved', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('upcoming_deadlines', 'local_rtocompliance'));

$deadlines = [];
if ($tableexists) {
    $deadlines = $DB->get_records('local_rtocompliance_deadlines', ['status' => 'pending'], 'duedate ASC');
}

$rows = [];
foreach ($deadlines as $deadline) {
    $daysuntil = ceil(($deadline->duedate - time()) / 86400);
    $statusclass = $daysuntil <= 0 ? 'status-urgent' : ($daysuntil <= 7 ? 'status-urgent' : ($daysuntil <= 30 ? 'status-warning' : 'status-ok'));
    $rows[] = [
        'title' => format_string($deadline->title),
        'description' => $deadline->description,
        'type' => ucfirst($deadline->deadlinetype),
        'duedate' => userdate($deadline->duedate, '%d %b %Y'),
        'daysleft' => $daysuntil <= 0
            ? get_string('tdl_overdue', 'local_rtocompliance')
            : get_string('tdl_days', 'local_rtocompliance', $daysuntil),
        'statusclass' => $statusclass,
        'completeurl' => (new moodle_url(
            '/local/rtocompliance/deadlines.php',
            ['action' => 'complete', 'id' => $deadline->id, 'sesskey' => sesskey()]
        ))->out(false),
        'deleteurl' => (new moodle_url(
            '/local/rtocompliance/deadlines.php',
            ['action' => 'delete', 'id' => $deadline->id, 'sesskey' => sesskey()]
        ))->out(false),
    ];
}

echo $OUTPUT->render_from_template('local_rtocompliance/deadlines', [
    'heading' => get_string('upcoming_deadlines', 'local_rtocompliance'),
    'hasdeadlines' => !empty($rows),
    'deadlines' => $rows,
    'formhtml' => $form->render(),
]);

echo $OUTPUT->footer();
