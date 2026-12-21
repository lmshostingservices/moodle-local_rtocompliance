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
 * RTO Compliance plugin — survey_respond.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Token-based survey response page for QI surveys (survey_respond.php).
// This file is intentionally accessible WITHOUT Moodle login (token-gated).
// Created v4.0.64: was previously missing, causing "File not found" errors
// when recipients clicked their survey invitation email link.

// Public token-gated page — no capability check by design.
// pipeline-ignore: require_capability — the emailed survey token IS the
// authorisation and is validated below; a request without one falls through to require_login().
// A capability check would lock out the QI survey respondent this page exists for.
require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/weblib.php');

// Public entry is via a token link emailed to the respondent. If no token is supplied
// this is not a legitimate public access — require a Moodle login instead.
$token = optional_param('token', '', PARAM_ALPHANUM);
if ($token === '') {
    require_login();
    throw new moodle_exception('missingparam', 'error', '', 'token');
}

// Look up the survey record by access token.
$survey = $DB->get_record('local_rtocompliance_surveys', ['accesstoken' => $token]);

if (!$survey) {
    $PAGE->set_context(context_system::instance());
    $PAGE->set_url('/local/rtocompliance/survey_respond.php');
    $PAGE->set_title(get_string('qsr_notfound_title', 'local_rtocompliance'));
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('qsr_notfound', 'local_rtocompliance'), 'error');
    echo $OUTPUT->footer();
    die();
}

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/local/rtocompliance/survey_respond.php', ['token' => $token]);
$PAGE->set_title(get_string('qsr_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('qsr_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// Already completed?
if ($survey->status === 'completed') {
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_rtocompliance/survey_respond', [
        'thanks' => true,
        'thanksparas' => [get_string('qsr_already', 'local_rtocompliance')],
        'thanksnote' => get_string('qsr_contact', 'local_rtocompliance'),
    ]);
    echo $OUTPUT->footer();
    die();
}

// AQTF Quality Indicator questionnaire item bank (official ACER standard wording).
// Learner Questionnaire (LQ, 35 items) and Employer Questionnaire (EQ, 30 items),
// each item tagged to its diagnostic scale and to the reportable Quality Indicator.
// Answered on the standard AQTF 4-point agreement scale
// (1 = Strongly Disagree .. 4 = Strongly Agree).
if (!function_exists('local_rtocompliance_qi_item_bank')) {
    /**
     * The AQTF Quality Indicator item bank for one questionnaire, with its official wording from the language file.
     *
     * @param string $surveytype 'learner' or 'employer'.
     * @return array indicators (key => label), scales (key => label, indicator, items (id => text)) and overall_item.
     */
    function local_rtocompliance_qi_item_bank($surveytype) {
        if ($surveytype === 'employer') {
            $indicatorkeys = ['employer_satisfaction'];
            $layout = [
                'trainer_quality' => ['employer_satisfaction', ['eq17', 'eq19', 'eq21']],
                'effective_assessment' => ['employer_satisfaction', ['eq4', 'eq15', 'eq16', 'eq18']],
                'training_relevance' => ['employer_satisfaction', ['eq6', 'eq9', 'eq11', 'eq20', 'eq22', 'eq27']],
                'competency_development' => ['employer_satisfaction', ['eq10', 'eq24', 'eq26', 'eq28', 'eq29']],
                'training_resources' => ['employer_satisfaction', ['eq1', 'eq5', 'eq25']],
                'effective_support' => ['employer_satisfaction', ['eq2', 'eq3', 'eq7', 'eq8', 'eq23', 'eq30']],
                'overall_satisfaction' => ['employer_satisfaction', ['eq12', 'eq13', 'eq14']],
            ];
            $overall = 'eq12';
        } else {
            $indicatorkeys = ['learner_engagement', 'competency_development'];
            $layout = [
                'trainer_quality' => ['learner_engagement', ['lq1', 'lq2', 'lq3', 'lq4']],
                'effective_assessment' => ['learner_engagement', ['lq8', 'lq9', 'lq10', 'lq11']],
                'clarity_of_expectations' => ['learner_engagement', ['lq12', 'lq13', 'lq14']],
                'learning_stimulation' => ['learner_engagement', ['lq15', 'lq16', 'lq17']],
                'training_relevance' => ['learner_engagement', ['lq18', 'lq19', 'lq20']],
                'competency_development' => ['competency_development', ['lq21', 'lq22', 'lq23', 'lq24', 'lq25']],
                'learning_resources' => ['learner_engagement', ['lq26', 'lq27', 'lq28']],
                'effective_support' => ['learner_engagement', ['lq29', 'lq30', 'lq31']],
                'active_learning' => ['learner_engagement', ['lq32', 'lq33', 'lq34', 'lq35']],
                'overall_satisfaction' => ['learner_engagement', ['lq5', 'lq6', 'lq7']],
            ];
            $overall = 'lq5';
        }
        $indicators = [];
        foreach ($indicatorkeys as $ik) {
            $indicators[$ik] = get_string('qi_ind_' . $ik, 'local_rtocompliance');
        }
        $scales = [];
        foreach ($layout as $sk => [$indicator, $itemids]) {
            $items = [];
            foreach ($itemids as $itemid) {
                $items[$itemid] = get_string('qi_item_' . $itemid, 'local_rtocompliance');
            }
            $scales[$sk] = [
                'label' => get_string('qi_scale_' . $sk, 'local_rtocompliance'),
                'indicator' => $indicator,
                'items' => $items,
            ];
        }
        return ['indicators' => $indicators, 'scales' => $scales, 'overall_item' => $overall];
    }
}
$bank = local_rtocompliance_qi_item_bank($survey->surveytype);

// Standard AQTF 4-point agreement scale.
$scalelabels = [];
for ($i = 1; $i <= 4; $i++) {
    $scalelabels[$i] = get_string('qsr_scale_' . $i, 'local_rtocompliance');
}

// Handle form submission.
$submitted = optional_param('submit', '', PARAM_ALPHA);
if ($submitted === 'yes' && confirm_sesskey()) {
    // Store one entry per item, keyed by item id, carrying its scale tag + value.
    $responses = [];
    foreach ($bank['scales'] as $scalekey => $scale) {
        foreach ($scale['items'] as $itemid => $itemtext) {
            $val = optional_param($itemid, 0, PARAM_INT);
            if ($val >= 1 && $val <= 4) {
                $responses[$itemid] = ['scale' => $scalekey, 'value' => $val];
            }
        }
    }
    // Overall satisfaction is taken from the questionnaire's overall item.
    $overallitem = $bank['overall_item'];
    $overallsatisfaction = isset($responses[$overallitem]) ? (int)$responses[$overallitem]['value'] : null;
    $comments = optional_param('comments', '', PARAM_TEXT);

    $DB->update_record(
        'local_rtocompliance_surveys',
        (object)[
            'id'                  => $survey->id,
            'responses'           => json_encode($responses),
            'overallsatisfaction' => $overallsatisfaction ?: null,
            'comments'            => $comments,
            'status'              => 'completed',
            'timecompleted'       => time(),
        ]
    );

    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_rtocompliance/survey_respond', [
        'thanks' => true,
        'thanksparas' => [
            get_string('qsr_recorded', 'local_rtocompliance'),
            get_string($survey->surveytype === 'learner' ? 'qsr_helps_learner' : 'qsr_helps_employer', 'local_rtocompliance'),
        ],
        'thanksnote' => get_string('qsr_contact_further', 'local_rtocompliance'),
    ]);
    echo $OUTPUT->footer();
    die();
}

// Render survey form.
$qnum = 0;
$scales = [];
foreach ($bank['scales'] as $scalekey => $scale) {
    $items = [];
    foreach ($scale['items'] as $itemid => $itemtext) {
        $qnum++;
        $options = [];
        foreach ($scalelabels as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }
        $items[] = ['id' => $itemid, 'number' => $qnum, 'text' => $itemtext, 'options' => $options];
    }
    $scales[] = ['label' => $scale['label'], 'items' => $items];
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_rtocompliance/survey_respond', [
    'form' => true,
    'heading' => get_string($survey->surveytype === 'employer' ? 'qsr_heading_employer' : 'qsr_heading_learner', 'local_rtocompliance'),
    'subheading' => get_string('qsr_subheading', 'local_rtocompliance', date('Y', $survey->timecreated)),
    'hello' => !empty($survey->respondentname)
        ? get_string('qsr_hello', 'local_rtocompliance', html_writer::tag('strong', s($survey->respondentname))) : '',
    'action' => (new moodle_url('/local/rtocompliance/survey_respond.php', ['token' => $token]))->out(false),
    'sesskey' => sesskey(),
    'scales' => $scales,
]);
echo $OUTPUT->footer();
