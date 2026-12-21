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
 * RTO Compliance plugin — audit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\audit_logger;

admin_externalpage_setup('local_rtocompliance_dashboard');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());
$context = context_system::instance();

$entitytype = optional_param('entitytype', '', PARAM_ALPHAEXT);
$action = optional_param('action', '', PARAM_ALPHA);
$userid = optional_param('userid', 0, PARAM_INT);
$from = optional_param('from', 0, PARAM_INT);
$to = optional_param('to', 0, PARAM_INT);
$page = optional_param('page', 0, PARAM_INT);

$PAGE->set_url(
    new moodle_url(
        '/local/rtocompliance/audit.php',
        [
            'entitytype' => $entitytype,
            'action' => $action,
            'userid' => $userid,
            'from' => $from,
            'to' => $to,
            'page' => $page,
        ]
    )
);
$PAGE->set_title(get_string('gaud_title', 'local_rtocompliance'));

$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};

$perpage = 50;
$offset = $page * $perpage;

$filters = [];
if ($entitytype) {
    $filters['entitytype'] = $entitytype;
}
if ($action) {
    $filters['action'] = $action;
}
if ($userid) {
    $filters['userid'] = $userid;
}
if ($from) {
    $filters['from'] = $from;
}
if ($to) {
    $filters['to'] = $to;
}

$entityoptions = [['value' => '', 'label' => $str('gaud_et_all'), 'selected' => $entitytype === '']];
foreach (
    ['student', 'enrolment', 'trainer', 'certificate', 'nat_export', 'tas', 'validation', 'governance',
        'thirdparty', 'deadline', 'alert', 'survey', 'fee'] as $et
) {
    $entityoptions[] = ['value' => $et, 'label' => $str('gaud_et_' . $et), 'selected' => $entitytype === $et];
}
$actionoptions = [['value' => '', 'label' => $str('gaud_ac_all'), 'selected' => $action === '']];
foreach (['create', 'update', 'delete', 'view', 'export', 'approve', 'reject'] as $ac) {
    $actionoptions[] = ['value' => $ac, 'label' => $str('gaud_ac_' . $ac), 'selected' => $action === $ac];
}

$logs = audit_logger::get_logs($filters, $perpage + 1, $offset);
$hasmore = count($logs) > $perpage;
if ($hasmore) {
    array_pop($logs);
}

$actionclasses = ['create' => 'badge-success', 'delete' => 'badge-danger', 'update' => 'badge-warning', 'export' => 'badge-purple'];
$table = null;
$prevurl = '';
$nexturl = '';
if ($logs) {
    $rows = [];
    foreach ($logs as $log) {
        $rows[] = ['cells' => [
            ['tdclass' => 'text-nowrap', 'text' => userdate($log->timecreated, '%d %b %Y %H:%M')],
            ['text' => $log->firstname
                ? $str('gaud_username', (object)['firstname' => $log->firstname, 'lastname' => $log->lastname])
                : $str('gaud_system')],
            [
                'badge' => true,
                'badgeclass' => $actionclasses[$log->action] ?? 'badge-info',
                'text' => audit_logger::format_action_label($log->action),
            ],
            ['text' => audit_logger::format_entity_label($log->entitytype)],
            ['text' => $log->entityid ?: '-'],
            ['html' => $log->description ? format_string(substr($log->description, 0, 100)) : '-'],
            ['html' => html_writer::tag('code', s($log->ipaddress ?: '-'), ['class' => 'gaud-ip'])],
        ]];
    }
    $headers = [];
    foreach (['time', 'user', 'action', 'entity', 'id', 'desc', 'ip'] as $col) {
        $headers[] = ['label' => $str('gaud_th_' . $col), 'title' => $str('gaud_th_' . $col . '_t')];
    }
    $table = ['tableclass' => 'data-table', 'headers' => $headers, 'rows' => $rows];
    if ($page > 0) {
        $prevurl = (new moodle_url('/local/rtocompliance/audit.php', array_merge($filters, ['page' => $page - 1])))->out(false);
    }
    if ($hasmore) {
        $nexturl = (new moodle_url('/local/rtocompliance/audit.php', array_merge($filters, ['page' => $page + 1])))->out(false);
    }
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header($str('gaud_title'));
echo $OUTPUT->render_from_template('local_rtocompliance/audit', [
    'formaction' => $PAGE->url->out_omit_querystring(),
    'entityoptions' => $entityoptions,
    'actionoptions' => $actionoptions,
    'userid' => $userid ?: '',
    'clearurl' => (new moodle_url('/local/rtocompliance/audit.php'))->out(false),
    'table' => $table,
    'prevurl' => $prevurl,
    'nexturl' => $nexturl,
    'emptyiconhtml' => $logs ? '' : $OUTPUT->pix_icon('i/log', '', 'moodle', ['class' => 'empty-state-icon']),
]);
echo $OUTPUT->footer();
