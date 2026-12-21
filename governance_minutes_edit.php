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
 * RTO Compliance plugin — governance_minutes_edit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

$id = optional_param('id', 0, PARAM_INT);

admin_externalpage_setup('local_rtocompliance_governancepage');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_url('/local/rtocompliance/governance_minutes_edit.php', ['id' => $id]);
$PAGE->set_title(get_string($id ? 'govm_edit' : 'govm_add', 'local_rtocompliance'));
$PAGE->set_heading(get_string($id ? 'govm_edit' : 'govm_add', 'local_rtocompliance'));

$dbman = $DB->get_manager();

$record = null;
if ($id && $dbman->table_exists('local_rtocompliance_minutes')) {
    $record = $DB->get_record('local_rtocompliance_minutes', ['id' => $id]);
    if (!$record) {
        redirect(
            new moodle_url('/local/rtocompliance/governance.php', ['tab' => 'minutes']),
            get_string('govm_notfound', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

$action = optional_param('action', '', PARAM_ALPHA);

if ($action === 'save' && confirm_sesskey()) {
    $data = new stdClass();
    $data->meetingtitle     = required_param('meetingtitle', PARAM_TEXT);
    $data->meetingtype      = required_param('meetingtype', PARAM_ALPHA);
    $meetingdateraw         = required_param('meetingdate', PARAM_TEXT);
    $data->meetingdate      = $meetingdateraw ? strtotime($meetingdateraw) : time();
    $data->location         = optional_param('location', '', PARAM_TEXT);
    $data->attendees        = optional_param('attendees', '', PARAM_TEXT);
    $data->agendaitems      = optional_param('agendaitems', '', PARAM_TEXT);
    $data->decisions        = optional_param('decisions', '', PARAM_TEXT);
    $data->actionitems      = optional_param('actionitems', '', PARAM_TEXT);
    $data->complianceitems  = optional_param('complianceitems', '', PARAM_TEXT);
    $data->timemodified     = time();

    if ($dbman->table_exists('local_rtocompliance_minutes')) {
        if ($id && $record) {
            $data->id = $id;
            $DB->update_record('local_rtocompliance_minutes', $data);
            local_rtocompliance_log_action('update', 'governance', $id, ['meeting' => $data->meetingtitle]);
        } else {
            $data->timecreated = time();
            $DB->insert_record('local_rtocompliance_minutes', $data);
            local_rtocompliance_log_action('create', 'governance', 0, ['meeting' => $data->meetingtitle]);
        }
    }
    redirect(
        new moodle_url('/local/rtocompliance/governance.php', ['tab' => 'minutes']),
        get_string('govm_saved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'delete' && $id && confirm_sesskey()) {
    if ($dbman->table_exists('local_rtocompliance_minutes')) {
        $DB->delete_records('local_rtocompliance_minutes', ['id' => $id]);
    }
    redirect(
        new moodle_url('/local/rtocompliance/governance.php', ['tab' => 'minutes']),
        get_string('govm_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");

$f = $record ?: new stdClass();
$backurl = new moodle_url('/local/rtocompliance/governance.php', ['tab' => 'minutes']);

$typeoptions = [];
foreach (['board', 'management', 'quality', 'staff', 'other'] as $type) {
    $typeoptions[] = [
        'value' => $type,
        'label' => get_string('govm_type_' . $type, 'local_rtocompliance'),
        'selected' => ($f->meetingtype ?? 'board') === $type,
    ];
}

$fields = [
    [
        'groupclass' => 'form-group',
        'label' => get_string('govm_meetingtitle', 'local_rtocompliance'),
        'fieldname' => 'meetingtitle', 'fieldid' => 'meetingtitle',
        'istext' => true, 'inputtype' => 'text',
        'value' => (string)($f->meetingtitle ?? ''),
        'placeholder' => get_string('govm_meetingtitle_ph', 'local_rtocompliance'),
        'required' => true,
    ],
    ['isgrid' => true, 'gridclass' => 'govm-grid3', 'gridfields' => [
        [
            'groupclass' => 'form-group',
            'label' => get_string('govm_meetingtype', 'local_rtocompliance'),
            'fieldname' => 'meetingtype', 'fieldid' => 'meetingtype',
            'isselect' => true, 'options' => $typeoptions, 'required' => true,
        ],
        [
            'groupclass' => 'form-group',
            'label' => get_string('govm_meetingdate', 'local_rtocompliance'),
            'fieldname' => 'meetingdate', 'fieldid' => 'meetingdate',
            'istext' => true, 'inputtype' => 'date',
            'value' => !empty($f->meetingdate) ? date('Y-m-d', $f->meetingdate) : '',
            'placeholder' => '',
            'required' => true,
        ],
        [
            'groupclass' => 'form-group',
            'label' => get_string('govm_location', 'local_rtocompliance'),
            'fieldname' => 'location', 'fieldid' => 'location',
            'istext' => true, 'inputtype' => 'text',
            'value' => (string)($f->location ?? ''),
            'placeholder' => get_string('govm_location_ph', 'local_rtocompliance'),
            'required' => false,
        ],
    ]],
];
foreach (['attendees' => 3, 'agendaitems' => 4, 'decisions' => 4, 'actionitems' => 4, 'complianceitems' => 5] as $name => $rows) {
    $fields[] = [
        'groupclass' => 'form-group govm-group',
        'label' => get_string('govm_' . $name, 'local_rtocompliance'),
        'fieldname' => $name, 'fieldid' => $name,
        'isarea' => true, 'rows' => $rows,
        'value' => (string)($f->$name ?? ''),
        'placeholder' => get_string('govm_' . $name . '_ph', 'local_rtocompliance'),
        'required' => false,
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('governance', 'local_rtocompliance'), null, null, 'governance');
echo $OUTPUT->render_from_template('local_rtocompliance/trainers_simple_form', [
    'wrapcontainer' => true,
    'headerheading' => get_string($id ? 'govm_edit' : 'govm_add', 'local_rtocompliance'),
    'backbutton' => ['url' => $backurl->out(false), 'label' => get_string('govr_back', 'local_rtocompliance')],
    'formaction' => $PAGE->url->out_omit_querystring(),
    'formclass' => 'govm-form',
    'hiddens' => [
        ['name' => 'sesskey', 'value' => sesskey()],
        ['name' => 'action', 'value' => 'save'],
        ['name' => 'id', 'value' => $id],
    ],
    'fields' => $fields,
    'actionsclass' => 'govr-actions',
    'submitlabel' => get_string($id ? 'gove_update' : 'gove_save', 'local_rtocompliance'),
    'cancelurl' => $backurl->out(false),
    'cancellabel' => get_string('cancel'),
    'deleteurl' => $id ? (new moodle_url(
        '/local/rtocompliance/governance_minutes_edit.php',
        ['id' => $id, 'action' => 'delete', 'sesskey' => sesskey()]
    ))->out(false) : '',
    'deletelabel' => get_string('delete'),
    'deleteconfirm' => get_string('govm_delete_confirm', 'local_rtocompliance'),
]);
echo $OUTPUT->footer();
