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
 * RTO Compliance plugin — supervision.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_supervision');
require_login();
require_capability('local/rtocompliance:managetrainers', context_system::instance());
$PAGE->set_title(get_string('supervision_log', 'local_rtocompliance'));
$PAGE->set_heading(get_string('supervision_log', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};

// Std 3.2 (T-P1-3): read-only alert for Working Towards trainers whose 2-year TAE deadline has
// passed (OVERDUE) or is within the next 90 days (DUE SOON).
$wtnow = time();
$wtsoon = $wtnow + (90 * 86400);
$wtalerts = [];
if ($DB->get_manager()->table_exists('local_rtocompliance_trainers')) {
    try {
        $wtalerts = $DB->get_records_sql(
            "SELECT t.id, t.wtdeadline,
                    u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                    u.middlename, u.alternatename
             FROM {local_rtocompliance_trainers} t
             JOIN {user} u ON u.id = t.userid
             WHERE t.taecredential = 'Working Towards'
               AND t.wtdeadline IS NOT NULL
               AND t.wtdeadline > 0
               AND t.wtdeadline <= :wtsoon
             ORDER BY t.wtdeadline ASC",
            ['wtsoon' => $wtsoon]
        );
    } catch (Exception $e) {
        $wtalerts = [];
    }
}

$wtrows = [];
$hasoverdue = false;
if ($wtalerts) {
    $overdue = [];
    $duesoon = [];
    foreach ($wtalerts as $wt) {
        if ($wt->wtdeadline < $wtnow) {
            $overdue[] = $wt;
        } else {
            $duesoon[] = $wt;
        }
    }
    $hasoverdue = !empty($overdue);
    foreach ([[$overdue, true], [$duesoon, false]] as [$group, $isoverdue]) {
        foreach ($group as $wt) {
            $name = (object)[
                'firstname' => $wt->firstname,
                'lastname' => $wt->lastname,
                'firstnamephonetic' => $wt->firstnamephonetic,
                'lastnamephonetic' => $wt->lastnamephonetic,
                'middlename' => $wt->middlename,
                'alternatename' => $wt->alternatename,
            ];
            $wtrows[] = [
                'badgeclass' => $isoverdue ? 'badge-danger' : 'badge-warning',
                'badgetext' => $str($isoverdue ? 'gsup_overdue' : 'gsup_duesoon'),
                'url' => (new moodle_url('/local/rtocompliance/trainer_edit.php', ['id' => $wt->id]))->out(false),
                'name' => fullname($name),
                'deadline' => $str('gsup_wt_deadline', userdate($wt->wtdeadline, '%d %b %Y')),
            ];
        }
    }
}

$filter = optional_param('filter', 'all', PARAM_ALPHA);

$filterbuttons = [];
foreach (['all', 'pending', 'validated', 'overdue'] as $key) {
    $url = new moodle_url('/local/rtocompliance/supervision.php', ['filter' => $key]);
    $filterbuttons[] = [
        'url' => $url->out(false) . '#filters',
        'label' => $str('gsup_f_' . $key),
        'tooltip' => $str('gsup_ft_' . $key),
        'active' => $filter == $key,
    ];
}

$sql = "SELECT s.*, 
        t.userid as trainer_userid, 
        sup.userid as supervisor_userid,
        tu.firstname as trainer_firstname, tu.lastname as trainer_lastname,
        tu.firstnamephonetic as trainer_firstnamephonetic, tu.lastnamephonetic as trainer_lastnamephonetic,
        tu.middlename as trainer_middlename, tu.alternatename as trainer_alternatename,
        su.firstname as supervisor_firstname, su.lastname as supervisor_lastname,
        su.firstnamephonetic as supervisor_firstnamephonetic, su.lastnamephonetic as supervisor_lastnamephonetic,
        su.middlename as supervisor_middlename, su.alternatename as supervisor_alternatename
        FROM {local_rtocompliance_supervision} s
        JOIN {local_rtocompliance_trainers} t ON t.id = s.trainerid
        JOIN {local_rtocompliance_trainers} sup ON sup.id = s.supervisorid
        JOIN {user} tu ON tu.id = t.userid
        JOIN {user} su ON su.id = sup.userid";

$params = [];
$whereclauses = [];

if ($filter == 'pending') {
    $whereclauses[] = "s.managervalidated = 0";
} else if ($filter == 'validated') {
    $whereclauses[] = "s.managervalidated = 1";
} else if ($filter == 'overdue') {
    $whereclauses[] = "s.actionscompleted = 0 AND s.actionsduedate < :now AND s.actionsduedate > 0";
    $params['now'] = time();
}

if (!empty($whereclauses)) {
    $sql .= " WHERE " . implode(' AND ', $whereclauses);
}

$sql .= " ORDER BY s.supervisiondate DESC"; // Version 5.9.368: LIMIT moved to get_records_sql for cross-DB portability

$logs = [];
$tableexists = $DB->get_manager()->table_exists('local_rtocompliance_supervision');
$trainertableexists = $DB->get_manager()->table_exists('local_rtocompliance_trainers');

if ($tableexists && $trainertableexists) {
    try {
        $logs = $DB->get_records_sql($sql, $params, 0, 50);
    } catch (Exception $e) {
        // Handle case where columns may not exist yet
        $logs = [];
    }
}

$supervisiontypes = [];
foreach (['observation', 'feedback', 'assessment_review', 'qa_check', 'mentoring'] as $type) {
    $supervisiontypes[$type] = $str('gsup_type_' . $type);
}

$table = null;
if ($logs) {
    $rows = [];
    foreach ($logs as $log) {
        $trainername = (object)[
            'firstname' => $log->trainer_firstname,
            'lastname' => $log->trainer_lastname,
            'firstnamephonetic' => $log->trainer_firstnamephonetic,
            'lastnamephonetic' => $log->trainer_lastnamephonetic,
            'middlename' => $log->trainer_middlename,
            'alternatename' => $log->trainer_alternatename,
        ];
        $supervisorname = (object)[
            'firstname' => $log->supervisor_firstname,
            'lastname' => $log->supervisor_lastname,
            'firstnamephonetic' => $log->supervisor_firstnamephonetic,
            'lastnamephonetic' => $log->supervisor_lastnamephonetic,
            'middlename' => $log->supervisor_middlename,
            'alternatename' => $log->supervisor_alternatename,
        ];

        $statusclass = 'badge-warning';
        $status = $str('gsup_st_pending');
        if ($log->managervalidated) {
            $statusclass = 'badge-success';
            $status = $str('gsup_st_validated');
        }
        if (!$log->actionscompleted && $log->actionsduedate && $log->actionsduedate < time()) {
            $statusclass = 'badge-danger';
            $status = $str('gsup_st_overdue');
        }

        $rows[] = ['cells' => [
            ['text' => userdate($log->supervisiondate, '%d %b %Y')],
            ['strong' => true, 'text' => fullname($trainername)],
            ['text' => fullname($supervisorname)],
            ['text' => $supervisiontypes[$log->supervisiontype] ?? $log->supervisiontype],
            ['text' => $log->qualificationcode ? $log->qualificationcode : '-'],
            ['text' => $log->duration ? $str('gsup_mins', $log->duration) : '-'],
            ['badge' => true, 'badgeclass' => $statusclass, 'text' => $status],
            ['links' => [[
                'url' => (new moodle_url('/local/rtocompliance/supervision_edit.php', ['id' => $log->id]))->out(false),
                'label' => $str('gsup_view'),
                'class' => 'btn btn-sm btn-secondary',
                'linktitle' => $str('gsup_th_actions_t'),
            ]]],
        ]];
    }
    $headers = [];
    foreach (['date', 'trainer', 'supervisor', 'type', 'qual', 'duration', 'status', 'actions'] as $col) {
        $headers[] = ['label' => $str('gsup_th_' . $col), 'title' => $str('gsup_th_' . $col . '_t')];
    }
    $table = ['tableclass' => 'data-table', 'headers' => $headers, 'rows' => $rows];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('supervision_log', 'local_rtocompliance'), null, null, 'supervision');
echo $OUTPUT->render_from_template('local_rtocompliance/supervision', [
    'pageheading' => get_string('supervision_log', 'local_rtocompliance'),
    'addurl' => (new moodle_url('/local/rtocompliance/supervision_edit.php'))->out(false),
    'addlabel' => get_string('add_supervision', 'local_rtocompliance'),
    'policyurl' => 'https://www.asqa.gov.au/how-we-regulate/revised-standards-rtos/practice-guides/practice-guide-credential-policy',
    'haswtalerts' => !empty($wtrows),
    'wtalertclass' => $hasoverdue ? 'alert-danger' : 'alert-warning',
    'wtrows' => $wtrows,
    'filters' => $filterbuttons,
    'table' => $table,
    'emptyiconhtml' => $logs ? '' : $OUTPUT->pix_icon('i/user', '', 'moodle', ['class' => 'empty-state-icon']),
]);
echo $OUTPUT->footer();
