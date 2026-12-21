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
 * RTO Compliance plugin — survey_responses.php.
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
$context = context_system::instance();
require_capability('local/rtocompliance:managesurveys', $context);

$type = required_param('type', PARAM_ALPHA);
$year = optional_param('year', date('Y'), PARAM_INT);

if (!in_array($type, ['learner', 'employer'])) {
    throw new moodle_exception('invalidsurveytype', 'local_rtocompliance');
}

$PAGE->set_url(new moodle_url('/local/rtocompliance/survey_responses.php', ['type' => $type, 'year' => $year]));
$PAGE->set_title(get_string('qrs_title_' . $type, 'local_rtocompliance'));
$PAGE->navbar->add(get_string('surveys', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/surveys.php'));
$PAGE->navbar->add(get_string('qrs_nav_' . $type, 'local_rtocompliance'));

$completed = $DB->get_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => $type,
        'year' => $year,
        'status' => 'completed',
    ],
    'timecompleted DESC'
);

// RESPONSE-RATE-FIX (v5.9.381): "outstanding" is every invited survey that is
// not yet completed — regardless of whether its status is 'sent' (manual send),
// 'pending' (auto-task) or anything else. Counting only 'pending' made the rate
// read ~100% for manually-sent batches. Denominator = all invited for type+year.
$totalsurveys   = $DB->count_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => $type,
        'year' => $year,
    ]
);
$totalresponses = count($completed);
$pending        = max(0, $totalsurveys - $totalresponses);
$responserate   = $totalsurveys > 0 ? round(($totalresponses / $totalsurveys) * 100) : 0;

$avgsatisfaction = 0;
if ($completed) {
    $totalsat = 0;
    $satcount = 0;
    foreach ($completed as $survey) {
        if (!empty($survey->overallsatisfaction)) {
            $totalsat += $survey->overallsatisfaction;
            $satcount++;
        }
    }
    if ($satcount > 0) {
        $avgsatisfaction = round($totalsat / $satcount, 1);
    }
}

$statcards = local_rtocompliance_render_stat_cards([
    [
        'label' => get_string('surveyresp_card1', 'local_rtocompliance'),
        'value' => $totalresponses,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('check'),
    ],
    [
        'label' => get_string('surveyresp_card2', 'local_rtocompliance'),
        'value' => $pending,
        'color' => $pending > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('clock'),
    ],
    [
        'label' => get_string('surveyresp_card3', 'local_rtocompliance'),
        'value' => $responserate . '%',
        'color' => 'green',
        'icon' => local_rtocompliance_stat_icon('percent'),
    ],
    [
        'label' => get_string('surveyresp_card4', 'local_rtocompliance'),
        'value' => get_string('qrs_outof5', 'local_rtocompliance', $avgsatisfaction),
        'color' => 'amber',
        'icon' => local_rtocompliance_stat_icon('star'),
    ],
], 'stats-cards');

$rows = [];
foreach ($completed as $survey) {
    $satclass = 'badge-success';
    if ($survey->overallsatisfaction <= 2) {
        $satclass = 'badge-danger';
    } else if ($survey->overallsatisfaction <= 3) {
        $satclass = 'badge-warning';
    }
    $rows[] = [
        'name' => format_string($survey->respondentname) ?: get_string('qrs_anonymous', 'local_rtocompliance'),
        'email' => $survey->respondentemail ?: '-',
        'satisfaction' => get_string('qrs_outof5', 'local_rtocompliance', $survey->overallsatisfaction),
        'satclass' => $satclass,
        'completed' => userdate($survey->timecompleted, '%d %b %Y'),
    ];
}

$yearoptions = [];
foreach (range(date('Y'), date('Y') - 5) as $y) {
    $yearoptions[] = ['value' => $y, 'selected' => ($y == $year)];
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('qrs_title_' . $type, 'local_rtocompliance'),
    get_string('surveys', 'local_rtocompliance'),
    '/local/rtocompliance/surveys.php',
    'surveys'
);
echo $OUTPUT->render_from_template('local_rtocompliance/survey_responses', [
    'heading' => get_string('qrs_heading_' . $type, 'local_rtocompliance', $year),
    'yeargoto' => '?type=' . rawurlencode($type) . '&year=',
    'years' => $yearoptions,
    'statcards' => $statcards,
    'hasrows' => !empty($rows),
    'rows' => $rows,
    'emptytext' => get_string('qrs_empty', 'local_rtocompliance', $year),
    'sendurl' => (new moodle_url('/local/rtocompliance/survey_send.php', ['type' => $type]))->out(false),
    'surveysurl' => (new moodle_url('/local/rtocompliance/surveys.php'))->out(false),
    'aiurl' => (new moodle_url('/local/rtocompliance/ai_analysis.php', ['type' => $type, 'year' => $year]))->out(false),
    'emptyicon' => $OUTPUT->pix_icon('i/report', '', 'moodle', ['class' => 'empty-state-icon']),
]);
echo $OUTPUT->footer();
