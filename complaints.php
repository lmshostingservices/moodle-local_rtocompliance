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
 * RTO Compliance plugin — complaints.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_complaints');
require_login();
// ACCESS (v6.3.7): admin_externalpage_setup() above already enforces the capability this
// page was registered with in settings.php ('local/rtocompliance:manage'). Stating it
// explicitly as well makes the requirement visible in this file rather than only in the
// settings registration, and costs nothing — it is the same check.
require_capability('local/rtocompliance:manage', context_system::instance());

$tab = optional_param('tab', 'complaints', PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url('/local/rtocompliance/complaints.php', ['tab' => $tab]);
$PAGE->set_title(get_string('complaints_appeals', 'local_rtocompliance'));
$PAGE->set_heading(get_string('complaints_appeals', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");
// ── Quick Statistics cards ────────────────────────────────────────────────────
// Complaints and appeals live in separate tables — no 'type' discriminator column.
$ctotal    = $DB->count_records('local_rtocompliance_complaints');
$copen     = $DB->count_records_sql("SELECT COUNT(*) FROM {local_rtocompliance_complaints} WHERE status NOT IN ('resolved','closed','withdrawn')");
$atotal    = $DB->count_records('local_rtocompliance_appeals');
$aopen     = $DB->count_records_sql("SELECT COUNT(*) FROM {local_rtocompliance_appeals} WHERE status NOT IN ('resolved','closed','withdrawn','decided')");
$citotal   = $DB->count_records('local_rtocompliance_improvements');
$ciopen    = $DB->count_records_sql("SELECT COUNT(*) FROM {local_rtocompliance_improvements} WHERE status NOT IN ('completed','closed')");
$chighpri  = $DB->count_records_sql("SELECT COUNT(*) FROM {local_rtocompliance_complaints} WHERE priority IN ('high','critical')");
$cthisyear = $DB->count_records_sql("SELECT COUNT(*) FROM {local_rtocompliance_complaints} WHERE datereceived >= :ys", ['ys' => mktime(0, 0, 0, 1, 1, (int)date('Y'))]);

$statcards = local_rtocompliance_render_stat_cards([
    [
        'label' => get_string('complaints_card1', 'local_rtocompliance'),
        'value' => $ctotal,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('list'),
        'tip' => get_string('complaints_card1_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('complaints_card2', 'local_rtocompliance'),
        'value' => $copen,
        'color' => $copen > 0 ? 'rose' : 'green',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('complaints_card2_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('complaints_card3', 'local_rtocompliance'),
        'value' => $atotal,
        'color' => 'purple',
        'icon' => local_rtocompliance_stat_icon('file'),
        'tip' => get_string('complaints_card3_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('complaints_card4', 'local_rtocompliance'),
        'value' => $aopen,
        'color' => $aopen > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('clock'),
        'tip' => get_string('complaints_card4_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('complaints_card5', 'local_rtocompliance'),
        'value' => $ciopen,
        'color' => $ciopen > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('clock'),
        'tip' => get_string('complaints_card5_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('complaints_card6', 'local_rtocompliance'),
        'value' => $citotal,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('check'),
        'tip' => get_string('complaints_card6_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('complaints_card7', 'local_rtocompliance'),
        'value' => $chighpri,
        'color' => $chighpri > 0 ? 'rose' : 'green',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('complaints_card7_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('complaints_card8', 'local_rtocompliance'),
        'value' => $cthisyear,
        'color' => 'purple',
        'icon' => local_rtocompliance_stat_icon('calendar'),
        'tip' => get_string('complaints_card8_tip', 'local_rtocompliance'),
    ],
], 'stats-cards');

$str = function (string $key, $a = null): string {
    return get_string('kcmp_' . $key, 'local_rtocompliance', $a);
};

/**
 * Build a table header cell for the complaints template.
 *
 * @param string $label Column label.
 * @param string $tip Column tooltip.
 * @return array Header: label, tip.
 */
function local_rtocompliance_complaints_th(string $label, string $tip): array {
    return ['label' => $label, 'tip' => $tip];
}

$section = [
    'tabheader' => null,
    'headers' => [],
    'rows' => [],
    'empty' => [],
];

if ($tab == 'complaints') {
    $complaints = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_complaints')) {
        $complaints = $DB->get_records('local_rtocompliance_complaints', null, 'datereceived DESC', '*', 0, 50);
    }
    $section['headers'] = [
        local_rtocompliance_complaints_th($str('th_ref'), $str('c_th_ref_tip')),
        local_rtocompliance_complaints_th($str('c_th_date'), $str('c_th_date_tip')),
        local_rtocompliance_complaints_th($str('c_th_cat'), $str('c_th_cat_tip')),
        local_rtocompliance_complaints_th($str('th_status'), $str('c_th_status_tip')),
        local_rtocompliance_complaints_th($str('c_th_priority'), $str('c_th_priority_tip')),
        local_rtocompliance_complaints_th($str('c_th_assigned'), $str('c_th_assigned_tip')),
        local_rtocompliance_complaints_th($str('th_actions'), $str('c_th_actions_tip')),
    ];
    foreach ($complaints as $complaint) {
        $statusclass = 'badge-info';
        if ($complaint->status == 'resolved') {
            $statusclass = 'badge-success';
        }
        if ($complaint->status == 'investigating') {
            $statusclass = 'badge-warning';
        }
        $known = in_array($complaint->status, ['investigating', 'resolved', 'closed', 'withdrawn'], true);
        $section['rows'][] = [
            'reference' => $complaint->reference,
            'cells' => [
                ['text' => userdate($complaint->datereceived, '%d %b %Y')],
                ['text' => ucfirst($complaint->category)],
                ['text' => ucfirst($complaint->status), 'badge' => true, 'cls' => $statusclass,
                    'tip' => $str('c_st_' . ($known ? $complaint->status : 'open'))],
                ['text' => ucfirst($complaint->priority)],
                ['text' => $complaint->assignedto ?: '-'],
            ],
            'url' => (new moodle_url('/local/rtocompliance/complaint_edit.php', ['id' => $complaint->id]))->out(false),
            'linklabel' => get_string('view'),
            'linktip' => $str('c_view_tip'),
        ];
    }
    $section['empty'] = [
        'icon' => $OUTPUT->pix_icon('i/warning', '', 'moodle', ['class' => 'empty-state-icon']),
        'heading' => $str('c_empty_h'),
        'text' => $str('c_empty_p'),
        'url' => (new moodle_url('/local/rtocompliance/complaint_edit.php'))->out(false),
        'btn' => $str('c_empty_btn'),
        'tip' => $str('c_empty_tip'),
    ];
} else if ($tab == 'appeals') {
    $section['tabheader'] = [
        'url' => (new moodle_url('/local/rtocompliance/appeal_edit.php'))->out(false),
        'label' => $str('a_lodge'),
        'tip' => $str('a_lodge_tip'),
    ];
    $appeals = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_appeals')) {
        $appeals = $DB->get_records('local_rtocompliance_appeals', null, 'datelodged DESC', '*', 0, 50);
    }
    $section['headers'] = [
        local_rtocompliance_complaints_th($str('th_ref'), $str('a_th_ref_tip')),
        local_rtocompliance_complaints_th($str('a_th_type'), $str('a_th_type_tip')),
        local_rtocompliance_complaints_th($str('a_th_date'), $str('a_th_date_tip')),
        local_rtocompliance_complaints_th($str('th_status'), $str('a_th_status_tip')),
        local_rtocompliance_complaints_th($str('a_th_outcome'), $str('a_th_outcome_tip')),
        local_rtocompliance_complaints_th($str('th_actions'), $str('a_th_actions_tip')),
    ];
    foreach ($appeals as $appeal) {
        $statusclass = 'badge-info';
        if ($appeal->status == 'decided') {
            $statusclass = 'badge-success';
        }
        if ($appeal->outcome == 'not_upheld') {
            $statusclass = 'badge-warning';
        }
        $known = in_array($appeal->status, ['decided', 'closed', 'withdrawn'], true);
        $section['rows'][] = [
            'reference' => $appeal->reference,
            'cells' => [
                ['text' => ucfirst(str_replace('_', ' ', $appeal->appealtype))],
                ['text' => userdate($appeal->datelodged, '%d %b %Y')],
                ['text' => ucfirst($appeal->status), 'badge' => true, 'cls' => $statusclass,
                    'tip' => $str('a_st_' . ($known ? $appeal->status : 'open'))],
                ['text' => $appeal->outcome ? ucfirst(str_replace('_', ' ', $appeal->outcome)) : '-'],
            ],
            'url' => (new moodle_url('/local/rtocompliance/appeal_edit.php', ['id' => $appeal->id]))->out(false),
            'linklabel' => get_string('view'),
            'linktip' => $str('a_view_tip'),
        ];
    }
    $section['empty'] = [
        'icon' => $OUTPUT->pix_icon('i/flagged', '', 'moodle', ['class' => 'empty-state-icon']),
        'heading' => $str('a_empty_h'),
        'text' => $str('a_empty_p'),
        'url' => (new moodle_url('/local/rtocompliance/appeal_edit.php'))->out(false),
        'btn' => $str('a_empty_btn'),
        'tip' => $str('a_empty_tip'),
    ];
} else {
    $improveurl = (new moodle_url('/local/rtocompliance/improvement_edit.php'))->out(false);
    $section['tabheader'] = [
        'url' => $improveurl,
        'label' => $str('i_add'),
        'tip' => $str('i_add_tip'),
    ];
    $improvements = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_improvements')) {
        $improvements = $DB->get_records('local_rtocompliance_improvements', null, 'dateidentified DESC', '*', 0, 50);
    }
    $section['headers'] = [
        local_rtocompliance_complaints_th($str('th_ref'), $str('i_th_ref_tip')),
        local_rtocompliance_complaints_th($str('i_th_title'), $str('i_th_title_tip')),
        local_rtocompliance_complaints_th($str('i_th_source'), $str('i_th_source_tip')),
        local_rtocompliance_complaints_th($str('i_th_identified'), $str('i_th_identified_tip')),
        local_rtocompliance_complaints_th($str('i_th_target'), $str('i_th_target_tip')),
        local_rtocompliance_complaints_th($str('th_status'), $str('i_th_status_tip')),
        local_rtocompliance_complaints_th($str('th_actions'), $str('i_edit_tip')),
    ];
    foreach ($improvements as $item) {
        $statusclass = 'badge-info';
        if ($item->status == 'completed' || $item->status == 'verified') {
            $statusclass = 'badge-success';
        }
        if ($item->status == 'inprogress') {
            $statusclass = 'badge-warning';
        }
        $known = in_array($item->status, ['inprogress', 'completed', 'verified'], true);
        $section['rows'][] = [
            'reference' => $item->reference,
            'cells' => [
                ['html' => format_string($item->title)],
                ['text' => ucfirst($item->sourcetype)],
                ['text' => userdate($item->dateidentified, '%d %b %Y')],
                ['text' => $item->targetdate ? userdate($item->targetdate, '%d %b %Y') : '-'],
                ['text' => ucfirst($item->status), 'badge' => true, 'cls' => $statusclass,
                    'tip' => $str('i_st_' . ($known ? $item->status : 'open'))],
            ],
            'url' => (new moodle_url('/local/rtocompliance/improvement_edit.php', ['id' => $item->id]))->out(false),
            'linklabel' => get_string('edit'),
            'linktip' => $str('i_edit_tip'),
        ];
    }
    $section['empty'] = [
        'icon' => $OUTPUT->pix_icon('i/reload', '', 'moodle', ['class' => 'empty-state-icon']),
        'heading' => $str('i_empty_h'),
        'text' => $str('i_empty_p'),
        'url' => $improveurl,
        'btn' => $str('i_add'),
        'tip' => $str('i_add_tip'),
    ];
}
$section['hasrows'] = !empty($section['rows']);

$tabs = [];
foreach (['complaints', 'appeals', 'improvement'] as $t) {
    $tabs[] = [
        'url' => (new moodle_url('/local/rtocompliance/complaints.php', ['tab' => $t]))->out(false),
        'label' => $str('tab_' . $t),
        'active' => $tab == $t,
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('complaints_appeals', 'local_rtocompliance'), null, null, 'complaints');
echo $OUTPUT->render_from_template('local_rtocompliance/complaints', [
    'lodgeurl' => (new moodle_url('/local/rtocompliance/complaint_edit.php'))->out(false),
    'statcards' => $statcards,
    'tabs' => $tabs,
    'section' => $section,
]);
echo $OUTPUT->footer();
