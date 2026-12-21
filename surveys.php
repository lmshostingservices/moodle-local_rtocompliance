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
 * RTO Compliance plugin — surveys.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_surveys');
require_login();
require_capability('local/rtocompliance:managesurveys', context_system::instance());
$PAGE->set_title(get_string('surveys', 'local_rtocompliance'));
$PAGE->set_heading(get_string('surveys', 'local_rtocompliance'));

/**
 * BUG-SURVEY-AI-2CLICK (v4.2.34): template data for the one-click POST form that submits
 * directly to ai_analysis.php?action=analyze with sesskey + type + year, so the user no
 * longer has to click through to a confirmation page first. A confirm dialog guards the
 * 5-credit spend, and the same spinner UX as the ai_analysis.php submit button runs during
 * the 30-60s round-trip so the button never feels dead.
 *
 * @param string $type   'learner' or 'employer'
 * @param int    $year   Survey period year (e.g. 2026)
 * @param int    $count  Number of completed responses available for analysis
 * @return array
 */
function local_rtocompliance_run_analysis_form_data($type, $year, $count) {
    $type = $type === 'employer' ? 'employer' : 'learner';
    $plural = ((int)$count === 1) ? 'one' : 'many';
    return [
        'action' => (new \moodle_url('/local/rtocompliance/ai_analysis.php'))->out(false),
        'sesskey' => sesskey(),
        'type' => $type,
        'year' => (string)$year,
        'label' => get_string('qsv_run_' . $plural, 'local_rtocompliance', (int)$count),
        // The question and the cost note are two paragraphs of the confirmation dialog.
        'confirm' => get_string(
            'qsv_confirm_' . $type . '_' . $plural,
            'local_rtocompliance',
            (object)['count' => (int)$count, 'year' => $year]
        ) . "\n\n" . get_string('qsv_confirm_cost', 'local_rtocompliance'),
    ];
}


$currentyear = date('Y');

$learnercount = $DB->count_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => 'learner',
        'year' => $currentyear,
        'status' => 'completed',
    ]
);

$employercount = $DB->count_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => 'employer',
        'year' => $currentyear,
        'status' => 'completed',
    ]
);

$learnerpending = $DB->count_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => 'learner',
        'year' => $currentyear,
        'status' => 'sent',
    ]
);

$employerpending = $DB->count_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => 'employer',
        'year' => $currentyear,
        'status' => 'sent',
    ]
);

$learnertotal  = $DB->count_records('local_rtocompliance_surveys', ['surveytype' => 'learner', 'year' => $currentyear]);
$employertotal = $DB->count_records('local_rtocompliance_surveys', ['surveytype' => 'employer', 'year' => $currentyear]);
$learnerrate   = ($learnertotal > 0) ? round($learnercount / $learnertotal * 100) : 0;
$employerrate  = ($employertotal > 0) ? round($employercount / $employertotal * 100) : 0;
$alltimecount  = $DB->count_records('local_rtocompliance_surveys', ['status' => 'completed']);

// ── Quick Statistics cards ────────────────────────────────────────────────────
$icosend   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>';
$icocheck  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>';
$icobuild  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>';
$icoclock  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>';
$icobar    = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>';
$icoaward  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>';

$statcards = local_rtocompliance_render_stat_cards([
    [
        'label' => get_string('surveys_card1', 'local_rtocompliance', $currentyear),
        'value' => $learnertotal,
        'color' => 'blue',
        'icon' => $icosend,
    ],
    [
        'label' => get_string('surveys_card2', 'local_rtocompliance'),
        'value' => $learnercount,
        'color' => 'green',
        'icon' => $icocheck,
    ],
    [
        'label' => get_string('surveys_card3', 'local_rtocompliance', $currentyear),
        'value' => $employertotal,
        'color' => 'purple',
        'icon' => $icobuild,
    ],
    [
        'label' => get_string('surveys_card4', 'local_rtocompliance'),
        'value' => $employercount,
        'color' => 'green',
        'icon' => $icocheck,
    ],
    [
        'label' => get_string('surveys_card5', 'local_rtocompliance'),
        'value' => $learnerpending + $employerpending,
        'color' => ($learnerpending + $employerpending) > 0 ? 'amber' : 'green',
        'icon' => $icoclock,
    ],
    [
        'label' => get_string('surveys_card6', 'local_rtocompliance'),
        'value' => $learnerrate . '%',
        'color' => $learnerrate >= 50 ? 'green' : 'amber',
        'icon' => $icobar,
    ],
    [
        'label' => get_string('surveys_card7', 'local_rtocompliance'),
        'value' => $employerrate . '%',
        'color' => $employerrate >= 50 ? 'green' : 'amber',
        'icon' => $icobar,
    ],
    [
        'label' => get_string('surveys_card8', 'local_rtocompliance'),
        'value' => $alltimecount,
        'color' => 'blue',
        'icon' => $icoaward,
    ],
], 'stats-cards');

// BUG-SURVEY-AI-NORESP (v4.2.32): when there are zero completed responses for the year, the
// per-type AI button is shown disabled with a tooltip so the reason is obvious without
// navigating. BUG-SURVEY-AI-2CLICK (v4.2.34): when there are responses, the button is a
// real POST form that goes straight to action=analyze (see the helper above).
$typecards = [];
foreach (['learner' => $learnercount, 'employer' => $employercount] as $type => $completedcount) {
    $typecards[] = [
        'title' => get_string('survey_' . $type, 'local_rtocompliance'),
        'description' => get_string('qsv_' . $type . '_desc', 'local_rtocompliance'),
        'sendurl' => (new moodle_url('/local/rtocompliance/survey_send.php', ['type' => $type]))->out(false),
        'sendtip' => get_string('qsv_send_tip_' . $type, 'local_rtocompliance'),
        'responsesurl' => (new moodle_url('/local/rtocompliance/survey_responses.php', ['type' => $type]))->out(false),
        'responsestip' => get_string('qsv_responses_tip_' . $type, 'local_rtocompliance'),
        'runform' => $completedcount > 0 ? local_rtocompliance_run_analysis_form_data($type, $currentyear, $completedcount) : false,
        'norespstip' => get_string('qsv_noresp_tip_' . $type, 'local_rtocompliance'),
        'responses' => $completedcount,
        'pending' => $DB->count_records(
            'local_rtocompliance_surveys',
            [
                'surveytype' => $type,
                'year' => $currentyear,
                'status' => 'pending',
            ]
        ),
    ];
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('surveys', 'local_rtocompliance'), null, null, 'surveys');
echo $OUTPUT->render_from_template('local_rtocompliance/surveys', [
    'statcards' => $statcards,
    'year' => $currentyear,
    'typecards' => $typecards,
    'summaryurl' => (new moodle_url('/local/rtocompliance/qi_report.php'))->out(false),
    'aiurl' => (new moodle_url('/local/rtocompliance/ai_analysis.php'))->out(false),
]);
echo $OUTPUT->footer();
