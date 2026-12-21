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
 * RTO Compliance plugin — transitions.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_transitions');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_title(get_string('transitions', 'local_rtocompliance'));
$PAGE->set_heading(get_string('transitions', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};

$transitions = [];
if ($DB->get_manager()->table_exists('local_rtocompliance_transitions')) {
    $transitions = $DB->get_records('local_rtocompliance_transitions', null, 'teachoutdeadline ASC');
}

// Pre-fetch linked course names for display.
$linkedcoursenames = [];
if ($transitions) {
    $linkedids = array_filter(array_column((array)$transitions, 'linkedcourseid'));
    if ($linkedids) {
        $courses = $DB->get_records_list('course', 'id', array_unique($linkedids), '', 'id,fullname,shortname');
        foreach ($courses as $c) {
            $linkedcoursenames[$c->id] = $str('gtr_coursename', (object)[
                'fullname' => format_string($c->fullname),
                'shortname' => $c->shortname,
            ]);
        }
    }
}

$templatedata = [
    'pageheading' => $str('gtr_heading'),
    'addbutton' => [
        'url' => (new moodle_url('/local/rtocompliance/transition_edit.php'))->out(false),
        'label' => $str('gtr_add'),
        'tooltip' => $str('gtr_add_t'),
    ],
    'intro' => ['introtitle' => $str('gtr_intro_title'), 'introtext' => $str('gtr_intro_text')],
    'sections' => [],
];

if ($transitions) {
    $rows = [];
    foreach ($transitions as $trans) {
        $daysuntil = ceil(($trans->teachoutdeadline - time()) / 86400);
        $statusclass = 'badge-info';
        $status = ucfirst(str_replace('_', ' ', $trans->status));
        $statustitle = $str('gtr_status_t');

        if ($trans->status == 'completed') {
            $statusclass = 'badge-success';
            $statustitle = $str('gtr_status_completed_t');
        } else if ($daysuntil < 0) {
            $statusclass = 'badge-danger';
            $status = $str('gtr_overdue');
            $statustitle = $str('gtr_status_overdue_t');
        } else if ($daysuntil < 90) {
            $statusclass = 'badge-warning';
            $status = $str('gtr_daysleft', $daysuntil);
            $statustitle = $str('gtr_status_soon_t');
        }

        $issuperseded = $trans->transitiontype == 'superseded';

        // Enrolment status cell — show whether new self-enrolments are blocked in
        // Moodle (via the linked course) or just flagged as closed manually.
        $linkedcourseid = !empty($trans->linkedcourseid) ? (int)$trans->linkedcourseid : 0;
        if ($linkedcourseid && isset($linkedcoursenames[$linkedcourseid])) {
            $coursename = $linkedcoursenames[$linkedcourseid];
            if ($trans->enrolmentsclosed) {
                $enrolcell = ['badgeclass' => 'badge-success', 'text' => $str('gtr_closedmoodle'),
                    'badgetitle' => $str('gtr_closedmoodle_t', $coursename)];
            } else if ($daysuntil < 0) {
                // Past deadline and enrolments still open — highlight as a risk.
                $enrolcell = ['badgeclass' => 'badge-danger', 'text' => $str('gtr_stillopen'),
                    'badgetitle' => $str('gtr_stillopen_t', $coursename)];
            } else {
                $enrolcell = ['badgeclass' => 'badge-secondary', 'text' => $str('gtr_open'),
                    'badgetitle' => $str('gtr_open_t', $coursename)];
            }
            $enrolcell['badge'] = true;
            $enrolcell['sub'] = $coursename;
        } else if ($trans->enrolmentsclosed) {
            // No linked course — show manual flag only.
            $enrolcell = ['badge' => true, 'badgeclass' => 'badge-secondary', 'text' => $str('gtr_closedmanual'),
                'badgetitle' => $str('gtr_closedmanual_t')];
        } else if ($daysuntil < 0) {
            $enrolcell = ['badge' => true, 'badgeclass' => 'badge-warning', 'text' => $str('gtr_nocontrol'),
                'badgetitle' => $str('gtr_nocontrol_t')];
        } else {
            $enrolcell = ['text' => '—'];
        }

        $rows[] = ['cells' => [
            ['codeline' => $trans->oldproductcode, 'small' => true, 'html' => format_string($trans->oldproductname)],
            $trans->newproductcode
                ? ['codeline' => $trans->newproductcode, 'small' => true, 'html' => format_string($trans->newproductname)]
                : ['text' => '-'],
            [
                'badge' => true,
                'badgeclass' => $issuperseded ? 'badge-info' : 'badge-danger',
                'badgetitle' => $str($issuperseded ? 'gtr_type_superseded_t' : 'gtr_type_deleted_t'),
                'text' => ucfirst($trans->transitiontype),
            ],
            ['text' => userdate($trans->teachoutdeadline, '%d %b %Y')],
            ['text' => $trans->studentsaffected],
            ['badge' => true, 'badgeclass' => $statusclass, 'badgetitle' => $statustitle, 'text' => $status],
            $enrolcell,
            ['links' => [[
                'url' => (new moodle_url('/local/rtocompliance/transition_edit.php', ['id' => $trans->id]))->out(false),
                'label' => $str('gtr_manage'),
                'class' => 'btn btn-sm btn-secondary',
                'linktitle' => $str('gtr_th_actions_t'),
            ]]],
        ]];
    }
    $headers = [];
    foreach (['old', 'new', 'type', 'deadline', 'students', 'status', 'enrol', 'actions'] as $col) {
        $headers[] = ['label' => $str('gtr_th_' . $col), 'title' => $str('gtr_th_' . $col . '_t')];
    }
    $templatedata['sections'][] = ['table' => [
        'scroll' => true,
        'tableclass' => 'data-table',
        'headers' => $headers,
        'rows' => $rows,
    ]];
} else {
    $templatedata['sections'][] = ['empty' => [
        'iconhtml' => $OUTPUT->pix_icon('i/switchrole', '', 'moodle', ['class' => 'empty-state-icon']),
        'emptytitle' => $str('gtr_empty'),
        'emptytext' => $str('gtr_empty_text'),
        'emptybutton' => [
            'url' => (new moodle_url('/local/rtocompliance/transition_edit.php'))->out(false),
            'label' => $str('gtr_add'),
            'tooltip' => $str('gtr_addfirst_t'),
        ],
    ]];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('transitions', 'local_rtocompliance'), null, null, 'transitions');
echo $OUTPUT->render_from_template('local_rtocompliance/trainers_register_page', $templatedata);
echo $OUTPUT->footer();
