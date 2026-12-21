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
 * RTO Compliance plugin — validation.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_validation');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();

$tab = optional_param('tab', 'schedule', PARAM_ALPHA);

$PAGE->set_url('/local/rtocompliance/validation.php', ['tab' => $tab]);
$PAGE->set_title(get_string('validation', 'local_rtocompliance'));
$PAGE->set_heading(get_string('validation', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};
// Column header: label key, tooltip key.
$th = function (string $key, ?string $titlekey = null) use ($str): array {
    return ['label' => $str($key), 'title' => $str($titlekey ?? $key . '_t')];
};
// True when a stored report reference is an absolute http(s) URL.
$isweburl = function (string $url): bool {
    return $url && (strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0);
};

$templatedata = [
    'pageheading' => $str('gval_heading'),
    'addbutton' => [
        'url' => (new moodle_url('/local/rtocompliance/validation_edit.php'))->out(false),
        'label' => $str('gval_schedule'),
        'tooltip' => $str('gval_schedule_t'),
    ],
    'intro' => ['introtitle' => $str('gval_intro_title'), 'introtext' => $str('gval_intro_text')],
    'hastabs' => true,
    'tabs' => [],
    'sections' => [],
];
foreach (['schedule', 'events', 'validators'] as $tabkey) {
    $templatedata['tabs'][] = [
        'url' => (new moodle_url('/local/rtocompliance/validation.php', ['tab' => $tabkey]))->out(false),
        'label' => $str('gval_tab_' . $tabkey),
        'active' => $tab == $tabkey,
    ];
}

if ($tab == 'schedule') {
    $scheduled = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_validations')) {
        $scheduled = $DB->get_records_sql(
            "SELECT * FROM {local_rtocompliance_validations} WHERE status IN ('scheduled', 'in_progress') ORDER BY scheduleddate ASC"
        );
    }

    if ($scheduled) {
        $rows = [];
        foreach ($scheduled as $item) {
            $daysuntil = ceil(($item->scheduleddate - time()) / 86400);
            $statusclass = 'badge-info';
            if ($daysuntil < 0) {
                $statusclass = 'badge-danger';
            } else if ($daysuntil < 14) {
                $statusclass = 'badge-warning';
            }

            $riskclass = 'badge-success';
            if ($item->risklevel == 'high') {
                $riskclass = 'badge-danger';
            }
            if ($item->risklevel == 'medium') {
                $riskclass = 'badge-warning';
            }

            $links = [[
                'url' => (new moodle_url('/local/rtocompliance/validation_edit.php', ['id' => $item->id]))->out(false),
                'label' => $str('gval_manage'),
                'class' => 'btn btn-sm btn-secondary',
                'linktitle' => $str('gval_manage_t'),
            ]];
            $reporturl = trim($item->reportdocument ?? '');
            if ($isweburl($reporturl)) {
                $links[] = [
                    'url' => $reporturl,
                    'label' => $str('gval_viewreport'),
                    'class' => 'btn btn-sm btn-outline-primary',
                    'linktitle' => $str('gval_viewreport_t'),
                    'newtab' => true,
                ];
            }
            $rows[] = ['cells' => [
                ['html' => format_string($item->productname)],
                ['text' => userdate($item->scheduleddate, '%d %b %Y')],
                ['badge' => true, 'badgeclass' => $riskclass, 'badgetitle' => $str('gval_risk_t'), 'text' => ucfirst($item->risklevel)],
                ['html' => format_string($item->leadvalidator ?? '') ?: s($str('gval_unassigned'))],
                [
                    'badge' => true,
                    'badgeclass' => $statusclass,
                    'badgetitle' => $str('gval_status_t'),
                    'text' => ucfirst(str_replace('_', ' ', $item->status)),
                ],
                ['links' => $links],
            ]];
        }
        $templatedata['sections'][] = ['table' => [
            'scroll' => true,
            'tableclass' => 'data-table',
            'headers' => [
                $th('gval_th_product'), $th('gval_th_scheduled'), $th('gval_th_risk'),
                $th('gval_th_validator'), $th('gval_th_status'), $th('gval_th_actions'),
            ],
            'rows' => $rows,
        ]];
    } else {
        $templatedata['sections'][] = ['empty' => [
            'iconhtml' => $OUTPUT->pix_icon('i/calendar', '', 'moodle', ['class' => 'empty-state-icon']),
            'emptytitle' => $str('gval_empty_sched'),
            'emptytext' => $str('gval_empty_sched_text'),
            'emptybutton' => [
                'url' => (new moodle_url('/local/rtocompliance/validation_edit.php'))->out(false),
                'label' => $str('gval_schedule_first'),
                'tooltip' => $str('gval_schedule_first_t'),
            ],
        ]];
    }
} else if ($tab == 'events') {
    $completed = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_validations')) {
        $completed = $DB->get_records_sql(
            "SELECT * FROM {local_rtocompliance_validations} WHERE status = 'completed' ORDER BY actualdate DESC",
            [],
            0,
            50
        );
    }

    if ($completed) {
        $rows = [];
        foreach ($completed as $item) {
            $findingsclass = 'badge-success';
            if ($item->findingscount > 5) {
                $findingsclass = 'badge-danger';
            } else if ($item->findingscount > 0) {
                $findingsclass = 'badge-warning';
            }

            // Standard 1.5 (T-P1-2): next-due date with OVERDUE / DUE SOON flags.
            $nextdue = !empty($item->nextduedate) ? (int) $item->nextduedate : 0;
            if ($nextdue <= 0) {
                $nextduecell = ['text' => '-'];
            } else {
                $nextduecell = ['text' => userdate($nextdue, '%d %b %Y')];
                $daysleft = ceil(($nextdue - time()) / 86400);
                if ($daysleft < 0) {
                    $nextduecell['extrabadges'] = [[
                        'badgeclass' => 'badge-danger', 'badgetitle' => $str('gval_overdue_t'), 'text' => $str('gval_overdue'),
                    ]];
                } else if ($daysleft <= 180) {
                    $nextduecell['extrabadges'] = [[
                        'badgeclass' => 'badge-warning', 'badgetitle' => $str('gval_duesoon_t'), 'text' => $str('gval_duesoon'),
                    ]];
                }
            }

            $links = [];
            $completedreporturl = trim($item->reportdocument ?? '');
            if ($isweburl($completedreporturl)) {
                $links[] = [
                    'url' => $completedreporturl,
                    'label' => $str('gval_viewreport'),
                    'class' => 'btn btn-sm btn-primary',
                    'linktitle' => $str('gval_viewreport_t'),
                    'newtab' => true,
                ];
            }
            $links[] = [
                'url' => (new moodle_url('/local/rtocompliance/validation_edit.php', ['id' => $item->id]))->out(false),
                'label' => get_string('edit'),
                'class' => 'btn btn-sm btn-outline-secondary',
                'linktitle' => $str('gval_edit_done_t'),
            ];

            $rows[] = ['cells' => [
                ['html' => format_string($item->productname)],
                ['text' => $item->actualdate ? userdate($item->actualdate, '%d %b %Y') : '-'],
                ['html' => format_string($item->leadvalidator ?? '') ?: '-'],
                ['text' => $str('gval_samples', $item->samplesize ?: 0)],
                [
                    'badge' => true,
                    'badgeclass' => $findingsclass,
                    'badgetitle' => $str('gval_findings_t'),
                    'text' => $str('gval_items', $item->findingscount),
                ],
                $nextduecell,
                ['links' => $links],
            ]];
        }
        $templatedata['sections'][] = ['table' => [
            'scroll' => true,
            'tableclass' => 'data-table',
            'headers' => [
                $th('gval_th_product', 'gval_th_product_done_t'), $th('gval_th_completed'), $th('gval_th_lead'),
                $th('gval_th_sample'), $th('gval_th_findings'), $th('gval_th_nextdue'),
                $th('gval_th_actions', 'gval_th_actions_done_t'),
            ],
            'rows' => $rows,
        ]];
    } else {
        $templatedata['sections'][] = ['empty' => [
            'iconhtml' => $OUTPUT->pix_icon('i/checkedcircle', '', 'moodle', ['class' => 'empty-state-icon']),
            'emptytitle' => $str('gval_empty_done'),
            'emptytext' => $str('gval_empty_done_text'),
        ]];
    }

    // Standard 1.5 (T-P1-2): Coverage gaps. Read-only list of every training
    // product on scope (active qualifications in the Qual Builder) that has no
    // completed validation, or whose latest next-due date has already passed.
    // Products on scope come from {local_rtocompliance_qualbuilder}
    // (qualificationcode / qualificationname, status = 'active') and are matched
    // to validations by productcode.
    $onscope = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_qualbuilder')) {
        $onscope = $DB->get_records(
            'local_rtocompliance_qualbuilder',
            ['status' => 'active'],
            'qualificationcode ASC',
            'id, qualificationcode, qualificationname'
        );
    }

    // Latest next-due date per product code across completed validations.
    $latestdue = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_validations')) {
        $completedvals = $DB->get_records_sql(
            "SELECT id, productcode, nextduedate FROM {local_rtocompliance_validations} WHERE status = 'completed'"
        );
        foreach ($completedvals as $cv) {
            $code = trim((string) $cv->productcode);
            if ($code === '') {
                continue;
            }
            $due = (int) ($cv->nextduedate ?? 0);
            if (!array_key_exists($code, $latestdue) || $due > $latestdue[$code]) {
                $latestdue[$code] = $due;
            }
        }
    }

    $now = time();
    $gaps = [];
    foreach ($onscope as $q) {
        $code = trim((string) $q->qualificationcode);
        if (!array_key_exists($code, $latestdue)) {
            $gaps[] = ['q' => $q, 'reason' => $str('gval_gap_none'), 'class' => 'badge-danger'];
        } else if ($latestdue[$code] > 0 && $latestdue[$code] < $now) {
            $gaps[] = [
                'q' => $q,
                'reason' => $str('gval_gap_lapsed', userdate($latestdue[$code], '%d %b %Y')),
                'class' => 'badge-warning',
            ];
        }
    }

    $gapsection = [
        'subheading' => $str('gval_gaps'),
        'notices' => [['noticeclass' => 'warning', 'noticetext' => $str('gval_gaps_text')]],
    ];
    $gapsection2 = [];
    if ($gaps) {
        $rows = [];
        foreach ($gaps as $gap) {
            $rows[] = ['cells' => [
                ['html' => format_string($gap['q']->qualificationcode)],
                ['html' => format_string($gap['q']->qualificationname)],
                ['badge' => true, 'badgeclass' => $gap['class'], 'badgetitle' => $str('gval_gap_t'), 'text' => $gap['reason']],
            ]];
        }
        $gapsection['table'] = [
            'scroll' => true,
            'tableclass' => 'data-table',
            'headers' => [$th('gval_th_code'), $th('gval_th_name'), $th('gval_th_coverage')],
            'rows' => $rows,
        ];
    } else {
        $gapsection2 = ['notices' => [['noticetext' => $str($onscope ? 'gval_gaps_ok' : 'gval_gaps_noscope')]]];
    }
    $templatedata['sections'][] = $gapsection;
    if ($gapsection2) {
        $templatedata['sections'][] = $gapsection2;
    }
} else {
    $validators = [];
    if ($DB->get_manager()->table_exists('local_rtocompliance_validators')) {
        $validators = $DB->get_records('local_rtocompliance_validators', null, 'fullname ASC');
    }

    $section = [
        'notices' => [['noticeclass' => 'warning', 'noticetitle' => $str('gval_cred_title'), 'noticetext' => $str('gval_cred_text')]],
    ];

    if ($validators) {
        $rows = [];
        foreach ($validators as $val) {
            $rows[] = ['cells' => [
                ['strong' => true, 'html' => format_string($val->fullname)],
                [
                    'badge' => true,
                    'badgeclass' => strtoupper($val->roletype) == '3A' ? 'badge-info' : 'badge-purple',
                    'text' => strtoupper($val->roletype),
                ],
                $val->isinternal ? ['text' => $str('gval_internal')] : ['html' => format_string($val->organisation)],
                ['text' => $val->taecredential ?: '-'],
                [
                    'badge' => true,
                    'badgeclass' => $val->status == 'active' ? 'badge-success' : 'badge-warning',
                    'text' => ucfirst($val->status),
                ],
                ['links' => [[
                    'url' => (new moodle_url('/local/rtocompliance/validator_edit.php', ['id' => $val->id]))->out(false),
                    'label' => get_string('edit'),
                    'class' => 'btn btn-sm btn-secondary',
                    'linktitle' => $str('gval_th_vactions_t'),
                ]]],
            ]];
        }
        $section['table'] = [
            'scroll' => true,
            'tableclass' => 'data-table',
            'headers' => [
                $th('gval_th_vname'), $th('gval_th_roletype'), $th('gval_th_internal'), $th('gval_th_tae'),
                $th('gval_th_status', 'gval_th_vstatus_t'), $th('gval_th_actions', 'gval_th_vactions_t'),
            ],
            'rows' => $rows,
        ];
    } else {
        $section['empty'] = [
            'iconhtml' => $OUTPUT->pix_icon('i/user', '', 'moodle', ['class' => 'empty-state-icon']),
            'emptytitle' => $str('gval_empty_validators'),
            'emptytext' => $str('gval_empty_validators_text'),
            'emptybutton' => [
                'url' => (new moodle_url('/local/rtocompliance/validator_edit.php'))->out(false),
                'label' => $str('gval_addvalidator'),
                'tooltip' => $str('gval_addvalidator_t'),
            ],
        ];
    }
    $templatedata['sections'][] = $section;
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('validation', 'local_rtocompliance'), null, null, 'validation');
echo $OUTPUT->render_from_template('local_rtocompliance/trainers_register_page', $templatedata);
echo $OUTPUT->footer();
