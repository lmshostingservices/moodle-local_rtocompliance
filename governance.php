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
 * RTO Compliance plugin — governance.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_governancepage');
require_login();
// ACCESS (v6.3.7): admin_externalpage_setup() above already enforces the capability this
// page was registered with in settings.php ('local/rtocompliance:manage'). Stating it
// explicitly as well makes the requirement visible in this file rather than only in the
// settings registration, and costs nothing — it is the same check.
require_capability('local/rtocompliance:manage', context_system::instance());

$tab = optional_param('tab', 'persons', PARAM_ALPHAEXT);

$PAGE->set_url('/local/rtocompliance/governance.php', ['tab' => $tab]);
$PAGE->set_title(get_string('governance', 'local_rtocompliance'));
$PAGE->set_heading(get_string('governance', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};
// Column header helper: label key + tooltip key (suffix _t).
$th = function (string $key) use ($str): array {
    return ['label' => $str($key), 'title' => $str($key . '_t')];
};
$editlink = function (moodle_url $url, string $label, string $title): array {
    return ['links' => [[
        'url' => $url->out(false),
        'label' => $label,
        'class' => 'btn btn-sm btn-secondary',
        'linktitle' => $title,
    ]]];
};

$addbtnurls = [
    'persons'  => new moodle_url('/local/rtocompliance/governance_edit.php', ['type' => 'persons']),
    'changes'  => new moodle_url('/local/rtocompliance/governance_edit.php', ['type' => 'changes']),
    'adc'      => new moodle_url('/local/rtocompliance/governance_edit.php', ['type' => 'adc']),
    'roles'    => new moodle_url('/local/rtocompliance/governance_roles_edit.php'),
    'minutes'  => new moodle_url('/local/rtocompliance/governance_minutes_edit.php'),
];
$knowntab = isset($addbtnurls[$tab]);
$templatedata = [
    'heading' => $str('gov_heading'),
    'addbutton' => [
        'url' => ($addbtnurls[$tab] ?? $addbtnurls['persons'])->out(false),
        'label' => $str($knowntab ? 'gov_add_' . $tab : 'gov_add_record'),
        'tooltip' => $str($knowntab ? 'gov_addt_' . $tab : 'gov_addt_record'),
    ],
    'tabs' => [],
    'notices' => [],
    'table' => null,
    'empty' => null,
];
foreach (['persons', 'roles', 'minutes', 'changes', 'adc'] as $tabkey) {
    $templatedata['tabs'][] = [
        'url' => (new moodle_url('/local/rtocompliance/governance.php', ['tab' => $tabkey]))->out(false),
        'label' => $str('gov_tab_' . $tabkey),
        'active' => $tab == $tabkey,
    ];
}
// Empty-state block helper.
$emptystate = function (string $icon, string $key, moodle_url $url, string $btnkey, string $tipkey) use ($str, $OUTPUT): array {
    return [
        'iconhtml' => $OUTPUT->pix_icon($icon, '', 'moodle', ['class' => 'empty-state-icon']),
        'heading' => $str('gov_empty_' . $key),
        'text' => $str('gov_empty_' . $key . '_text'),
        'url' => $url->out(false),
        'label' => $str($btnkey),
        'tooltip' => $str($tipkey),
    ];
};

if ($tab == 'persons') {
    $persons = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_govpersons')) {
        $persons = $DB->get_records('local_rtocompliance_govpersons', null, 'fullname ASC');
    }

    if ($persons) {
        $rows = [];
        foreach ($persons as $person) {
            $rows[] = ['cells' => [
                ['strong' => true, 'html' => format_string($person->fullname)],
                ['html' => format_string($person->position ?: ucfirst(str_replace('_', ' ', $person->positiontype)))],
                [
                    'badge' => true,
                    'badgeclass' => $person->fitproperdeclared ? 'badge-success' : 'badge-danger',
                    'badgetitle' => $str($person->fitproperdeclared ? 'gov_fp_done_t' : 'gov_fp_todo_t'),
                    'text' => $str($person->fitproperdeclared ? 'gov_completed' : 'gov_required'),
                ],
                [
                    'badge' => true,
                    'badgeclass' => $person->suitabilityassessed ? 'badge-success' : 'badge-warning',
                    'badgetitle' => $str($person->suitabilityassessed ? 'gov_suit_done_t' : 'gov_suit_todo_t'),
                    'text' => $str($person->suitabilityassessed ? 'gov_completed' : 'gov_pending'),
                ],
                ['text' => userdate($person->appointmentdate, '%d %b %Y')],
                $editlink(
                    new moodle_url('/local/rtocompliance/governance_edit.php', ['id' => $person->id]),
                    get_string('edit'),
                    $str('gov_edit_person_t')
                ),
            ]];
        }
        $templatedata['table'] = [
            'tableclass' => 'data-table',
            'headers' => [
                $th('gov_th_name'), $th('gov_th_position'), $th('gov_th_fitproper'),
                $th('gov_th_suitability'), $th('gov_th_appointment'), $th('gov_th_actions'),
            ],
            'rows' => $rows,
        ];
    } else {
        $templatedata['empty'] = $emptystate(
            'i/user',
            'persons',
            new moodle_url('/local/rtocompliance/governance_edit.php'),
            'gov_add_persons',
            'gov_addt_persons'
        );
    }
} else if ($tab == 'changes') {
    $changes = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_materialchanges')) {
        $changes = $DB->get_records('local_rtocompliance_materialchanges', null, 'effectivedate DESC', '*', 0, 50);
    }

    $templatedata['notices'][] = ['heading' => $str('gov_10day_title'), 'text' => $str('gov_10day_text')];

    if ($changes) {
        $statusclasses = ['completed' => 'badge-success', 'overdue' => 'badge-danger', 'pending' => 'badge-warning'];
        $rows = [];
        foreach ($changes as $change) {
            $known = isset($statusclasses[$change->status]);
            $rows[] = ['cells' => [
                ['html' => format_string($change->changetype)],
                ['text' => userdate($change->effectivedate, '%d %b %Y')],
                ['text' => userdate($change->notificationdeadline, '%d %b %Y')],
                ['text' => $change->asqanotificationdate ? userdate($change->asqanotificationdate, '%d %b %Y') : '-'],
                [
                    'badge' => true,
                    'badgeclass' => $statusclasses[$change->status] ?? 'badge-info',
                    'badgetitle' => $str($known ? 'gov_chg_' . $change->status . '_t' : 'gov_chg_status_t'),
                    'text' => ucfirst($change->status),
                ],
                $editlink(
                    new moodle_url('/local/rtocompliance/governance_edit.php', ['id' => $change->id, 'type' => 'changes']),
                    get_string('edit'),
                    $str('gov_edit_change_t')
                ),
            ]];
        }
        $templatedata['table'] = [
            'tableclass' => 'data-table',
            'headers' => [
                $th('gov_th_changetype'), $th('gov_th_effective'), $th('gov_th_deadline'),
                $th('gov_th_notified'), $th('gov_th_status'), $th('gov_th_actions'),
            ],
            'rows' => $rows,
        ];
    } else {
        $templatedata['empty'] = $emptystate(
            'i/switchrole',
            'changes',
            new moodle_url('/local/rtocompliance/governance_edit.php', ['type' => 'changes']),
            'gov_add_changes',
            'gov_addt_changes'
        );
    }
} else if ($tab == 'roles') {
    $roles = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_roles')) {
        $roles = $DB->get_records('local_rtocompliance_roles', null, 'rolename ASC');
    }

    $templatedata['notices'][] = ['heading' => $str('gov_roles_title'), 'text' => $str('gov_roles_text')];

    if ($roles) {
        $rows = [];
        foreach ($roles as $role) {
            $overdue = $role->reviewdate && $role->reviewdate < time();
            if (!$role->reviewdate) {
                $reviewcell = ['text' => '-'];
            } else if ($overdue) {
                $reviewcell = [
                    'badge' => true,
                    'badgeclass' => 'badge-danger',
                    'badgetitle' => $str('gov_review_overdue_t'),
                    'text' => $str('gov_review_overdue', userdate($role->reviewdate, '%d %b %Y')),
                ];
            } else {
                $reviewcell = ['text' => userdate($role->reviewdate, '%d %b %Y')];
            }
            $rows[] = ['cells' => [
                ['strong' => true, 'html' => format_string($role->rolename)],
                $role->roleowner ? ['html' => format_string($role->roleowner)] : ['muted' => true, 'text' => $str('gov_vacant')],
                ['html' => $role->department ? format_string($role->department) : '-'],
                ['html' => $role->reportsto ? format_string($role->reportsto) : '-'],
                $reviewcell,
                $editlink(
                    new moodle_url('/local/rtocompliance/governance_roles_edit.php', ['id' => $role->id]),
                    get_string('edit'),
                    $str('gov_edit_role_t')
                ),
            ]];
        }
        $templatedata['table'] = [
            'tableclass' => 'data-table',
            'headers' => [
                $th('gov_th_role'), $th('gov_th_holder'), $th('gov_th_department'),
                $th('gov_th_reportsto'), $th('gov_th_review'), $th('gov_th_actions'),
            ],
            'rows' => $rows,
        ];
    } else {
        $templatedata['empty'] = $emptystate(
            'i/user',
            'roles',
            new moodle_url('/local/rtocompliance/governance_roles_edit.php'),
            'gov_add_first_role',
            'gov_add_first_role_t'
        );
    }
} else if ($tab == 'minutes') {
    $minutes = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_minutes')) {
        $minutes = $DB->get_records('local_rtocompliance_minutes', null, 'meetingdate DESC', '*', 0, 50);
    }

    $templatedata['notices'][] = ['heading' => $str('gov_minutes_title'), 'text' => $str('gov_minutes_text')];

    if ($minutes) {
        $typecolors = [
            'board' => 'badge-purple',
            'management' => 'badge-blue',
            'quality' => 'badge-green',
            'staff' => 'badge-info',
            'other' => 'badge-secondary',
        ];
        $rows = [];
        foreach ($minutes as $min) {
            $knowntype = isset($typecolors[$min->meetingtype]);
            $rows[] = ['cells' => [
                ['strong' => true, 'html' => format_string($min->meetingtitle)],
                [
                    'badge' => true,
                    'badgeclass' => $typecolors[$min->meetingtype] ?? 'badge-secondary',
                    'text' => $knowntype ? $str('gov_mt_' . $min->meetingtype) : ucfirst($min->meetingtype),
                ],
                ['text' => userdate($min->meetingdate, '%d %b %Y')],
                ['html' => $min->location ? format_string($min->location) : '-'],
                $min->attendees
                    ? ['small' => true, 'html' => format_string(substr($min->attendees, 0, 60))]
                    : ['text' => '-'],
                $min->complianceitems
                    ? ['badge' => true, 'badgeclass' => 'badge-success', 'badgetitle' => $str('gov_ci_yes_t'), 'text' => $str('gov_ci_yes')]
                    : ['badge' => true, 'badgeclass' => 'badge-warning', 'badgetitle' => $str('gov_ci_no_t'), 'text' => $str('gov_ci_no')],
                $editlink(
                    new moodle_url('/local/rtocompliance/governance_minutes_edit.php', ['id' => $min->id]),
                    $str('gov_viewedit'),
                    $str('gov_viewedit_t')
                ),
            ]];
        }
        $templatedata['table'] = [
            'tableclass' => 'data-table',
            'headers' => [
                $th('gov_th_meeting'), $th('gov_th_type'), $th('gov_th_date'), $th('gov_th_location'),
                $th('gov_th_attendees'), $th('gov_th_compliance'), $th('gov_th_actions'),
            ],
            'rows' => $rows,
        ];
    } else {
        $templatedata['empty'] = $emptystate(
            'i/docs',
            'minutes',
            new moodle_url('/local/rtocompliance/governance_minutes_edit.php'),
            'gov_add_first_minutes',
            'gov_add_first_minutes_t'
        );
    }
} else {
    $declarations = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_adc')) {
        $declarations = $DB->get_records('local_rtocompliance_adc', null, 'year DESC', '*', 0, 10);
    }

    if ($declarations) {
        $rows = [];
        foreach ($declarations as $decl) {
            $isdraft = $decl->status == 'draft';
            $rows[] = ['cells' => [
                ['strong' => true, 'text' => $decl->year],
                ['html' => format_string($decl->submittedby)],
                // Version 5.9.368: column is submissiondate, not datesubmitted.
                ['text' => $decl->submissiondate ? userdate($decl->submissiondate, '%d %b %Y') : '-'],
                ['text' => $str('gov_documents', $decl->evidencecount)],
                [
                    'badge' => true,
                    'badgeclass' => $isdraft ? 'badge-warning' : 'badge-success',
                    'badgetitle' => $str($isdraft ? 'gov_decl_draft_t' : 'gov_decl_submitted_t'),
                    'text' => ucfirst($decl->status),
                ],
                $editlink(
                    new moodle_url('/local/rtocompliance/governance_edit.php', ['id' => $decl->id, 'type' => 'adc']),
                    $str('gov_view'),
                    $str('gov_view_t')
                ),
            ]];
        }
        $declstatus = $th('gov_th_status');
        $declstatus['title'] = $str('gov_th_declstatus_t');
        $templatedata['table'] = [
            'tableclass' => 'data-table',
            'headers' => [
                $th('gov_th_year'), $th('gov_th_submittedby'), $th('gov_th_datesubmitted'),
                $th('gov_th_evidence'), $declstatus, $th('gov_th_actions'),
            ],
            'rows' => $rows,
        ];
    } else {
        $templatedata['empty'] = $emptystate(
            'i/completion-auto-pass',
            'adc',
            new moodle_url('/local/rtocompliance/governance_edit.php', ['type' => 'adc']),
            'gov_add_adc',
            'gov_addt_adc'
        );
    }
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('governance', 'local_rtocompliance'), null, null, 'governance');
echo $OUTPUT->render_from_template('local_rtocompliance/governance', $templatedata);
echo $OUTPUT->footer();
