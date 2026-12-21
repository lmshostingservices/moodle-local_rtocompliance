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
 * RTO Compliance plugin — risk.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

$tab = optional_param('tab', 'register', PARAM_TEXT);
$tab = in_array($tab, ['all', 'register', 'financial', 'conflict_of_interest', 'conflicts', 'under18'], true) ? $tab : 'all';

admin_externalpage_setup('local_rtocompliance_risk');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_url('/local/rtocompliance/risk.php', ['tab' => $tab]);
$PAGE->set_title(get_string('grk_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('grk_title', 'local_rtocompliance'));

$dbman = $DB->get_manager();

$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};

// Pre-select the category that matches the active tab so the form opens ready to use.
$addriskurl = new moodle_url('/local/rtocompliance/risk_edit.php');
$addrisklabel = $str('grk_add');
if ($tab === 'financial') {
    $addriskurl = new moodle_url('/local/rtocompliance/risk_edit.php', ['category' => 'financial']);
    $addrisklabel = $str('grk_add_financial');
} else if ($tab === 'conflicts') {
    $addriskurl = new moodle_url('/local/rtocompliance/risk_edit.php', ['category' => 'conflict_of_interest']);
    $addrisklabel = $str('grk_add_conflicts');
} else if ($tab === 'under18') {
    $addriskurl = new moodle_url('/local/rtocompliance/risk_edit.php', ['category' => 'under18']);
    $addrisklabel = $str('grk_add_under18');
}

$totalrisks     = 0;
$criticalrisks  = 0;
$highrisks      = 0;
$openrisks      = 0;
$financialrisks = 0;
$conflicts      = 0;
$under18risks   = 0;

if ($dbman->table_exists('local_rtocompliance_risks')) {
    $totalrisks     = $DB->count_records('local_rtocompliance_risks');
    $openrisks      = $DB->count_records('local_rtocompliance_risks', ['status' => 'open']);
    $financialrisks = $DB->count_records('local_rtocompliance_risks', ['riskcategory' => 'financial']);
    $conflicts      = $DB->count_records('local_rtocompliance_risks', ['riskcategory' => 'conflict_of_interest']);
    $under18risks   = $DB->count_records('local_rtocompliance_risks', ['riskcategory' => 'under18']);

    $criticalrisks = $DB->count_records_sql(
        "SELECT COUNT(*) FROM {local_rtocompliance_risks} WHERE likelihood * impact >= 16 AND status = 'open'"
    );
    $highrisks = $DB->count_records_sql(
        "SELECT COUNT(*) FROM {local_rtocompliance_risks} WHERE likelihood * impact >= 9 AND likelihood * impact < 16 AND status = 'open'"
    );
}

$summarystats = [
    [
        'label' => get_string('stat_totalrisks', 'local_rtocompliance'),
        'value' => $totalrisks,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('shield'),
        'tip' => get_string('stat_tipeveryriskrecordedintheregisterwhet', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_openrisks', 'local_rtocompliance'),
        'value' => $openrisks,
        'color' => $openrisks > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('stat_tiprisksthatarestillactiveandbeingman', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_criticalrisksscore16', 'local_rtocompliance'),
        'value' => $criticalrisks,
        'color' => $criticalrisks > 0 ? 'rose' : 'green',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('stat_tipopenriskswiththemostseriousratingt', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_highrisksscore915', 'local_rtocompliance'),
        'value' => $highrisks,
        'color' => $highrisks > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('stat_tipopenrisksratedhighthescorelikeliho', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_financialrisks', 'local_rtocompliance'),
        'value' => $financialrisks,
        'color' => 'purple',
        'icon' => local_rtocompliance_stat_icon('dollar'),
        'tip' => get_string('stat_tiprisksaboutmoneysuchascashflowfeeso', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_conflictsofinterest', 'local_rtocompliance'),
        'value' => $conflicts,
        'color' => 'amber',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('stat_tipsituationswhereapersonalinterestco', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_under18safety', 'local_rtocompliance'),
        'value' => $under18risks,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('shield'),
        'tip' => get_string('stat_tipriskstothesafetyandwellbeingoflear', 'local_rtocompliance'),
    ],
];
$templatedata = [
    'pageheading' => $str('grk_title'),
    'addbutton' => ['url' => $addriskurl->out(false), 'label' => $addrisklabel, 'tooltip' => $str('grk_add_t')],
    'statcardshtml' => local_rtocompliance_render_stat_cards($summarystats),
    'tabs' => [],
    'guides' => [],
    'table' => null,
    'empty' => null,
];
foreach (['register', 'financial', 'conflicts', 'under18'] as $tabkey) {
    $templatedata['tabs'][] = [
        'url' => (new moodle_url('/local/rtocompliance/risk.php', ['tab' => $tabkey]))->out(false),
        'label' => $str('grk_tab_' . $tabkey),
        'active' => $tab === $tabkey,
    ];
}

$risks = [];
if ($dbman->table_exists('local_rtocompliance_risks')) {
    $sql = "SELECT * FROM {local_rtocompliance_risks}";
    $where = '';
    if ($tab === 'financial') {
        $where = " WHERE riskcategory = 'financial'";
    } else if ($tab === 'conflicts') {
        $where = " WHERE riskcategory = 'conflict_of_interest'";
    } else if ($tab === 'under18') {
        $where = " WHERE riskcategory = 'under18'";
    }
    $sql .= $where . " ORDER BY (likelihood * impact) DESC, timecreated DESC";
    $risks = $DB->get_records_sql($sql, [], 0, 100);
}

$categorylabels = [];
foreach (['operational', 'financial', 'compliance', 'safety', 'reputational', 'under18', 'conflict_of_interest'] as $cat) {
    $categorylabels[$cat] = $str('grk_cat_' . $cat);
}
$likelihoodlabels = [];
$impactlabels = [];
for ($i = 1; $i <= 5; $i++) {
    $likelihoodlabels[$i] = $str('grk_like_' . $i);
    $impactlabels[$i] = $str('grk_imp_' . $i);
}

/**
 * Risk level badge class and level key for a likelihood x impact score.
 *
 * @param int $likelihood Likelihood 1-5.
 * @param int $impact Impact 1-5.
 * @return array [badge class, level key (critical|high|medium|low)]
 */
function local_rtocompliance_risk_level_class($likelihood, $impact) {
    $score = $likelihood * $impact;
    if ($score >= 16) {
        return ['badge-danger', 'critical'];
    }
    if ($score >= 9) {
        return ['badge-warning', 'high'];
    }
    if ($score >= 4) {
        return ['badge-info', 'medium'];
    }
    return ['badge-success', 'low'];
}

if ($tab === 'financial' && empty($risks)) {
    $templatedata['guides'][] = [
        'guideclass' => 'info-card warning',
        'guidetitle' => $str('grk_fin_title'),
        'items' => [$str('grk_fin_1'), $str('grk_fin_2'), $str('grk_fin_3'), $str('grk_fin_4')],
        'guidebutton' => [
            'url' => (new moodle_url('/local/rtocompliance/risk_edit.php', ['category' => 'financial']))->out(false),
            'label' => $str('grk_add_financial'),
            'tooltip' => $str('grk_fin_btn_t'),
        ],
    ];
}

if ($tab === 'conflicts' && empty($risks)) {
    $templatedata['guides'][] = [
        'guideclass' => 'info-card warning',
        'guidetitle' => $str('grk_coi_title'),
        'items' => [$str('grk_coi_1'), $str('grk_coi_2'), $str('grk_coi_3')],
        'guidebutton' => [
            'url' => (new moodle_url('/local/rtocompliance/risk_edit.php', ['category' => 'conflict_of_interest']))->out(false),
            'label' => $str('grk_coi_btn'),
            'tooltip' => $str('grk_coi_btn_t'),
        ],
    ];
}

if ($tab === 'under18') {
    // FIX-UNDER18-NOTE: Prior to v4.2.8 the "Add Risk" button did not pre-select the active
    // category tab, so risks added from this tab may have been saved with riskcategory='operational'
    // instead of 'under18'. The count shown in the dashboard stat card may therefore be understated.
    // Check the Operational tab if you believe you have Under-18 risks that are not appearing here.
    $templatedata['headsup'] = $str(
        'grk_u18_headsup',
        (new moodle_url('/local/rtocompliance/risk.php', ['tab' => 'all']))->out()
    );
}

if ($tab === 'under18' && empty($risks)) {
    $templatedata['guides'][] = [
        'guideclass' => 'info-card',
        'guidetitle' => $str('grk_u18_title'),
        'guidetext' => $str('grk_u18_text'),
        'guidebutton' => [
            'url' => (new moodle_url('/local/rtocompliance/risk_edit.php', ['category' => 'under18']))->out(false),
            'label' => $str('grk_u18_btn'),
            'tooltip' => $str('grk_u18_btn_t'),
        ],
    ];
}

if ($risks) {
    $statusclasses = ['mitigated' => 'badge-success', 'open' => 'badge-warning', 'closed' => 'badge-secondary'];
    $rows = [];
    foreach ($risks as $risk) {
        [$levelclass, $levelkey] = local_rtocompliance_risk_level_class($risk->likelihood, $risk->impact);
        $knownstatus = isset($statusclasses[$risk->status]);
        $overduereview = $risk->reviewdate && $risk->reviewdate < time() && $risk->status === 'open';
        if (!$risk->reviewdate) {
            $reviewcell = ['text' => '-'];
        } else if ($overduereview) {
            $reviewcell = [
                'badge' => true,
                'badgeclass' => 'badge-danger',
                'badgetitle' => $str('grk_review_overdue_t'),
                'text' => $str('grk_review_overdue', userdate($risk->reviewdate, '%d %b %Y')),
            ];
        } else {
            $reviewcell = ['text' => userdate($risk->reviewdate, '%d %b %Y')];
        }
        $rows[] = ['cells' => [
            [
                'strong' => true,
                'text' => $risk->risktitle,
                'sub' => $risk->riskdescription ? substr($risk->riskdescription, 0, 80) : '',
            ],
            ['text' => $categorylabels[$risk->riskcategory] ?? ucfirst($risk->riskcategory)],
            ['text' => $likelihoodlabels[$risk->likelihood] ?? $risk->likelihood],
            ['text' => $impactlabels[$risk->impact] ?? $risk->impact],
            [
                'badge' => true,
                'badgeclass' => $levelclass,
                'badgetitle' => $str('grk_level_' . $levelkey . '_t'),
                'text' => $str('grk_level_' . $levelkey),
            ],
            $risk->riskowner ? ['text' => $risk->riskowner] : ['muted' => true, 'text' => $str('grk_unassigned')],
            $reviewcell,
            [
                'badge' => true,
                'badgeclass' => $statusclasses[$risk->status] ?? 'badge-info',
                'badgetitle' => $str($knownstatus ? 'grk_status_' . $risk->status . '_t' : 'grk_status_t'),
                'text' => ucfirst($risk->status),
            ],
            ['links' => [[
                'url' => (new moodle_url('/local/rtocompliance/risk_edit.php', ['id' => $risk->id]))->out(false),
                'label' => get_string('edit'),
                'class' => 'btn btn-sm btn-secondary',
                'linktitle' => $str('grk_edit_t'),
            ]]],
        ]];
    }
    $headers = [];
    foreach (['risk', 'category', 'likelihood', 'impact', 'level', 'owner', 'review', 'status', 'actions'] as $col) {
        $headers[] = ['label' => $str('grk_th_' . $col), 'title' => $str('grk_th_' . $col . '_t')];
    }
    $templatedata['table'] = ['tableclass' => 'data-table', 'headers' => $headers, 'rows' => $rows];
} else if ($tab === 'register') {
    $templatedata['empty'] = [
        'iconhtml' => $OUTPUT->pix_icon('i/warning', '', 'moodle', ['class' => 'empty-state-icon']),
        'emptytitle' => $str('grk_empty'),
        'emptytext' => $str('grk_empty_text'),
        'emptybutton' => [
            'url' => (new moodle_url('/local/rtocompliance/risk_edit.php'))->out(false),
            'label' => $str('grk_addfirst'),
            'tooltip' => $str('grk_addfirst_t'),
        ],
    ];
}

$templatedata['checklist'] = [];
for ($i = 1; $i <= 6; $i++) {
    $templatedata['checklist'][] = $str('grk_check_' . $i);
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header($str('grk_nav'));
echo $OUTPUT->render_from_template('local_rtocompliance/risk', $templatedata);
echo $OUTPUT->footer();
