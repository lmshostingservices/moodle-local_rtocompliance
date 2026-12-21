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
 * RTO Compliance plugin — auditlog.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_dashboard');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());
$context = context_system::instance();

$PAGE->set_url('/local/rtocompliance/auditlog.php');
$PAGE->set_title(get_string('auditlog', 'local_rtocompliance'));
$PAGE->set_heading(get_string('auditlog', 'local_rtocompliance'));


$page = optional_param('page', 0, PARAM_INT);
$perpage = 50;

$PAGE->add_body_class("path-local-rtocompliance");

$totalcount = $DB->count_records('local_rtocompliance_log');

$logs = $DB->get_records_sql(
    "SELECT l.*, u.firstname, u.lastname,
            u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
     FROM {local_rtocompliance_log} l
     LEFT JOIN {user} u ON u.id = l.userid
     ORDER BY l.timecreated DESC",
    [],
    $page * $perpage,
    $perpage
);

$rows = [];
foreach ($logs as $log) {
    $details = '';
    if ($log->details) {
        $detailsarr = json_decode($log->details, true);
        if ($detailsarr) {
            // Bug O fix: values are escaped by the template ({{text}}), never output raw.
            $details = implode(
                ', ',
                array_map(
                    function ($k, $v) {
                        if (is_array($v)) {
                            $v = json_encode($v);
                        }
                        return (string)$k . ': ' . (string)$v;
                    },
                    array_keys($detailsarr),
                    array_values($detailsarr)
                )
            );
        }
    }
    $rows[] = ['cells' => [
        ['text' => userdate($log->timecreated, '%d %b %Y %H:%M')],
        ['text' => $log->firstname ? fullname($log) : get_string('galog_system', 'local_rtocompliance')],
        ['pill' => 'status-badge status-ok', 'text' => ucfirst($log->component)],
        ['text' => $log->action],
        ['small' => true, 'muted' => true, 'text' => $details],
    ]];
}

$headers = [
    ['label' => get_string('auditlog_time', 'local_rtocompliance'), 'title' => get_string('galog_th_time_t', 'local_rtocompliance')],
    ['label' => get_string('auditlog_user', 'local_rtocompliance'), 'title' => get_string('galog_th_user_t', 'local_rtocompliance')],
    ['label' => get_string('galog_th_component', 'local_rtocompliance'),
        'title' => get_string('galog_th_component_t', 'local_rtocompliance')],
    ['label' => get_string('auditlog_action', 'local_rtocompliance'), 'title' => get_string('galog_th_action_t', 'local_rtocompliance')],
    ['label' => get_string('auditlog_details', 'local_rtocompliance'),
        'title' => get_string('galog_th_details_t', 'local_rtocompliance')],
];

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('auditlog', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/auditlog', [
    'heading' => get_string('auditlog', 'local_rtocompliance'),
    'haslogs' => !empty($rows),
    'table' => $rows ? ['tableclass' => 'table galog-table', 'headers' => $headers, 'rows' => $rows] : null,
    'pagingbar' => $rows ? $OUTPUT->paging_bar($totalcount, $page, $perpage, $PAGE->url) : '',
]);
echo $OUTPUT->footer();
