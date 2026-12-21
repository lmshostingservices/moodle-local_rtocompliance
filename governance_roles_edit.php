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
 * RTO Compliance plugin — governance_roles_edit.php.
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
$PAGE->set_url('/local/rtocompliance/governance_roles_edit.php', ['id' => $id]);
$PAGE->set_title(get_string($id ? 'govr_edit_title' : 'gov_add_roles', 'local_rtocompliance'));
$PAGE->set_heading(get_string($id ? 'govr_edit_title' : 'gov_add_roles', 'local_rtocompliance'));

$dbman = $DB->get_manager();

$record = null;
if ($id && $dbman->table_exists('local_rtocompliance_roles')) {
    $record = $DB->get_record('local_rtocompliance_roles', ['id' => $id]);
    if (!$record) {
        redirect(
            new moodle_url('/local/rtocompliance/governance.php', ['tab' => 'roles']),
            get_string('govr_notfound', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

$action = optional_param('action', '', PARAM_ALPHA);

if ($action === 'save' && confirm_sesskey()) {
    $data = new stdClass();
    $data->rolename              = required_param('rolename', PARAM_TEXT);
    $data->roleowner             = optional_param('roleowner', '', PARAM_TEXT);
    $data->department            = optional_param('department', '', PARAM_TEXT);
    $data->responsibilities      = optional_param('responsibilities', '', PARAM_TEXT);
    $data->reportsto             = optional_param('reportsto', '', PARAM_TEXT);
    $data->regulatoryobligations = optional_param('regulatoryobligations', '', PARAM_TEXT);
    $revdateraw                  = optional_param('reviewdate', '', PARAM_TEXT);
    $data->reviewdate            = $revdateraw ? strtotime($revdateraw) : null;
    $data->notes                 = optional_param('notes', '', PARAM_TEXT);
    $data->timemodified          = time();

    if ($dbman->table_exists('local_rtocompliance_roles')) {
        if ($id && $record) {
            $data->id = $id;
            $DB->update_record('local_rtocompliance_roles', $data);
            local_rtocompliance_log_action('update', 'governance', $id, ['role' => $data->rolename]);
        } else {
            $data->timecreated = time();
            $DB->insert_record('local_rtocompliance_roles', $data);
            local_rtocompliance_log_action('create', 'governance', 0, ['role' => $data->rolename]);
        }
    }
    redirect(
        new moodle_url('/local/rtocompliance/governance.php', ['tab' => 'roles']),
        get_string('govr_saved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'delete' && $id && confirm_sesskey()) {
    if ($dbman->table_exists('local_rtocompliance_roles')) {
        $DB->delete_records('local_rtocompliance_roles', ['id' => $id]);
    }
    redirect(
        new moodle_url('/local/rtocompliance/governance.php', ['tab' => 'roles']),
        get_string('govr_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");

$f = $record ?: new stdClass();
$backurl = new moodle_url('/local/rtocompliance/governance.php', ['tab' => 'roles']);

$fields = [];
foreach (['rolename' => true, 'roleowner' => false, 'department' => false, 'reportsto' => false] as $name => $req) {
    $fields[] = [
        'groupclass' => 'form-group govr-group',
        'label' => get_string('govr_' . $name, 'local_rtocompliance'),
        'fieldname' => $name,
        'fieldid' => $name,
        'istext' => true,
        'inputtype' => 'text',
        'value' => (string)($f->$name ?? ''),
        'placeholder' => get_string('govr_' . $name . '_ph', 'local_rtocompliance'),
        'required' => $req,
    ];
}
foreach (['responsibilities' => 5, 'regulatoryobligations' => 4, 'notes' => 3] as $name => $rows) {
    $fields[] = [
        'groupclass' => 'form-group govr-group',
        'label' => get_string('govr_' . $name, 'local_rtocompliance'),
        'fieldname' => $name,
        'fieldid' => $name,
        'isarea' => true,
        'rows' => $rows,
        'value' => (string)($f->$name ?? ''),
        'placeholder' => get_string('govr_' . $name . '_ph', 'local_rtocompliance'),
        'required' => false,
    ];
}
$fields[] = [
    'groupclass' => 'form-group govr-group',
    'label' => get_string('govr_reviewdate', 'local_rtocompliance'),
    'fieldname' => 'reviewdate',
    'fieldid' => 'reviewdate',
    'istext' => true,
    'inputtype' => 'date',
    'value' => !empty($f->reviewdate) ? date('Y-m-d', $f->reviewdate) : '',
    'placeholder' => '',
    'required' => false,
];

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('governance', 'local_rtocompliance'), null, null, 'governance');
echo $OUTPUT->render_from_template('local_rtocompliance/trainers_simple_form', [
    'wrapcontainer' => true,
    'headerheading' => get_string($id ? 'govr_edit' : 'govr_add', 'local_rtocompliance'),
    'backbutton' => ['url' => $backurl->out(false), 'label' => get_string('govr_back', 'local_rtocompliance')],
    'formaction' => $PAGE->url->out_omit_querystring(),
    'formclass' => 'govr-form',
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
        '/local/rtocompliance/governance_roles_edit.php',
        ['id' => $id, 'action' => 'delete', 'sesskey' => sesskey()]
    ))->out(false) : '',
    'deletelabel' => get_string('delete'),
    'deleteconfirm' => get_string('govr_delete_confirm', 'local_rtocompliance'),
]);
echo $OUTPUT->footer();
