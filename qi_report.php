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
 * RTO Compliance plugin — qi_report.php.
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

$year = optional_param('year', date('Y'), PARAM_INT);

$PAGE->set_url(new moodle_url('/local/rtocompliance/qi_report.php', ['year' => $year]));
$PAGE->set_title(get_string('qi_title', 'local_rtocompliance'));
$PAGE->navbar->add(get_string('surveys', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/surveys.php'));
$PAGE->navbar->add(get_string('qi_navtitle', 'local_rtocompliance'));

// AQTF Quality Indicator questionnaire item bank (official ACER standard wording).
// Learner Questionnaire (LQ) and Employer Questionnaire (EQ), each item tagged to
// its diagnostic scale and to the reportable Quality Indicator. Answered on the
// standard AQTF 4-point agreement scale (1 = Strongly Disagree .. 4 = Strongly Agree).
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

/**
 * Compute AQTF QI scale- and indicator-level averages from completed survey records.
 *
 * Scale average  = mean of all item responses in the scale, pooled across respondents.
 * Indicator score = mean of that indicator's scale averages (equal weight per scale).
 * Robust to missing/invalid JSON and to zero responses (no divide-by-zero).
 *
 * @param array $surveys completed survey records with a `responses` JSON column
 * @param array $bank    output of local_rtocompliance_qi_item_bank()
 * @return array [ 'respondents' => int,
 *                 'scales'      => [ scalekey => ['label','indicator','avg'|null,'items','responses'] ],
 *                 'indicators'  => [ indicatorkey => ['label','avg'|null,'scalecount'] ] ]
 */
function local_rtocompliance_qi_compute($surveys, $bank) {
    $scalestats = [];
    foreach ($bank['scales'] as $sk => $scale) {
        $scalestats[$sk] = ['sum' => 0, 'count' => 0];
    }
    $respondents = 0;
    foreach ($surveys as $s) {
        if (empty($s->responses)) {
            continue;
        }
        $decoded = json_decode($s->responses, true);
        if (!is_array($decoded)) {
            continue; // Guard against malformed JSON.
        }
        $respondents++;
        foreach ($decoded as $itemid => $ans) {
            if (!is_array($ans) || !isset($ans['value'])) {
                continue;
            }
            $v = (int)$ans['value'];
            if ($v < 1 || $v > 4) {
                continue;
            }
            // Prefer the stored scale tag; fall back to the bank if absent.
            $sk = isset($ans['scale']) ? $ans['scale'] : null;
            if ($sk === null || !isset($scalestats[$sk])) {
                $sk = null;
                foreach ($bank['scales'] as $k => $scale) {
                    if (isset($scale['items'][$itemid])) {
                        $sk = $k;
                        break;
                    }
                }
            }
            if ($sk !== null && isset($scalestats[$sk])) {
                $scalestats[$sk]['sum'] += $v;
                $scalestats[$sk]['count']++;
            }
        }
    }

    $scales = [];
    foreach ($bank['scales'] as $sk => $scale) {
        $count = $scalestats[$sk]['count'];
        $scales[$sk] = [
            'label'     => $scale['label'],
            'indicator' => $scale['indicator'],
            'avg'       => $count > 0 ? $scalestats[$sk]['sum'] / $count : null,
            'items'     => count($scale['items']),
            'responses' => $count,
        ];
    }

    $indicators = [];
    foreach ($bank['indicators'] as $ik => $ilabel) {
        $sum = 0.0;
        $n = 0;
        foreach ($scales as $sc) {
            if ($sc['indicator'] === $ik && $sc['avg'] !== null) {
                $sum += $sc['avg'];
                $n++;
            }
        }
        $indicators[$ik] = [
            'label'      => $ilabel,
            'avg'        => $n > 0 ? $sum / $n : null,
            'scalecount' => $n,
        ];
    }

    return ['respondents' => $respondents, 'scales' => $scales, 'indicators' => $indicators];
}

$learnercount = $DB->count_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => 'learner',
        'year' => $year,
        'status' => 'completed',
    ]
);

$employercount = $DB->count_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => 'employer',
        'year' => $year,
        'status' => 'completed',
    ]
);

$learnersurveys = $DB->get_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => 'learner', 'year' => $year, 'status' => 'completed',
    ]
);
$employersurveys = $DB->get_records(
    'local_rtocompliance_surveys',
    [
        'surveytype' => 'employer', 'year' => $year, 'status' => 'completed',
    ]
);

$learnerbank   = local_rtocompliance_qi_item_bank('learner');
$employerbank  = local_rtocompliance_qi_item_bank('employer');
$learnerstats  = local_rtocompliance_qi_compute($learnersurveys, $learnerbank);
$employerstats = local_rtocompliance_qi_compute($employersurveys, $employerbank);

// Response-rate denominators: all invited surveys for the year (any status).
$learnertotal  = $DB->count_records('local_rtocompliance_surveys', ['surveytype' => 'learner', 'year' => $year]);
$employertotal = $DB->count_records('local_rtocompliance_surveys', ['surveytype' => 'employer', 'year' => $year]);
$learnerrate   = $learnertotal > 0 ? round(($learnercount / $learnertotal) * 100) : 0;
$employerrate  = $employertotal > 0 ? round(($employercount / $employertotal) * 100) : 0;

/**
 * Template data for one questionnaire's Quality Indicator block: the headline cards, the indicator scores
 * and the scale-level average scores that make each one up.
 *
 * @param array $bank Item bank.
 * @param array $stats Output of local_rtocompliance_qi_compute().
 * @param int $completed Completed questionnaires.
 * @param int $total Invited questionnaires.
 * @param int|float $rate Response rate in percent.
 * @return array
 */
function local_rtocompliance_qi_indicator_data($bank, $stats, $completed, $total, $rate) {
    $fmt = function ($v) {
        return $v === null ? get_string('qi_notapplicable', 'local_rtocompliance')
            : get_string('qi_score_outof4', 'local_rtocompliance', number_format($v, 2));
    };
    $label = function (string $prefix, string $key, string $fallback): string {
        return get_string_manager()->string_exists($prefix . $key, 'local_rtocompliance')
            ? get_string($prefix . $key, 'local_rtocompliance') : $fallback;
    };

    // Headline: first indicator score (Learner Engagement / Employer Satisfaction).
    $firstkey = array_key_first($stats['indicators']);
    $first = $firstkey !== null ? $stats['indicators'][$firstkey] : null;
    $statcards = local_rtocompliance_render_stat_cards([
        [
            'color' => 'blue',
            'icon' => 'check',
            'value' => $completed,
            'label' => get_string('qi_completed_responses', 'local_rtocompliance'),
        ],
        [
            'color' => 'amber',
            'icon' => 'star',
            'value' => $first ? $fmt($first['avg']) : get_string('qi_notapplicable', 'local_rtocompliance'),
            'label' => $first ? get_string('qi_indicator_avg', 'local_rtocompliance', $label('qi_ind_', $firstkey, $first['label']))
                : get_string('qi_indicator', 'local_rtocompliance'),
        ],
        [
            'color' => 'green',
            'icon' => 'percent',
            'value' => $rate . '%',
            'label' => get_string(
                'qi_response_rate',
                'local_rtocompliance',
                (object)['completed' => $completed, 'total' => $total]
            ),
        ],
    ], 'stats-cards mb-3');

    $indicators = [];
    foreach ($bank['indicators'] as $ik => $ilabel) {
        $scales = [];
        foreach ($stats['scales'] as $sk => $sc) {
            if ($sc['indicator'] !== $ik) {
                continue;
            }
            $scales[] = [
                'label' => $label('qi_scale_', $sk, $sc['label']),
                'score' => $fmt($sc['avg']),
                'items' => (int)$sc['items'],
                'responses' => (int)$sc['responses'],
            ];
        }
        $indicators[] = [
            'label' => $label('qi_ind_', $ik, $ilabel),
            'score' => $fmt($stats['indicators'][$ik]['avg']),
            'scales' => $scales,
        ];
    }
    return ['statcards' => $statcards, 'indicators' => $indicators];
}

$PAGE->add_body_class("path-local-rtocompliance");

$yearstart = mktime(0, 0, 0, 1, 1, $year);
$yearend   = mktime(0, 0, 0, 1, 1, $year + 1);

// QI-COMPLETION-RATE-FIX (v5.9.415): the competency completion rate was computed
// as (competions by activity END date) / (enrolments by activity START date) — two
// different cohorts, so the ratio wasn't a true rate — and the "completion" set
// wrongly included 52 (RPL NOT granted), 70 (continuing) and other non-competent
// codes, inflating it. It is now "of the units that reached a FINAL outcome this
// year, what fraction were competent": both numerator and denominator key on
// activityenddate within the year, the denominator counts every terminal outcome,
// and the numerator counts only the competent ones (20/51/60/81).
$terminalset = "('20','30','40','41','51','52','60','61','81','82')";
$totalenrolments = $DB->count_records_sql(
    "SELECT COUNT(*) FROM {local_rtocompliance_enrolments}
     WHERE outcomeidentifier IN $terminalset
       AND activityenddate >= ? AND activityenddate < ?",
    [$yearstart, $yearend]
);

$completions = $DB->count_records_sql(
    "SELECT COUNT(*) FROM {local_rtocompliance_enrolments}
     WHERE outcomeidentifier IN ('20', '51', '60', '81')
       AND activityenddate >= ? AND activityenddate < ?",
    [$yearstart, $yearend]
);

$completionrate = $totalenrolments > 0 ? round(($completions / $totalenrolments) * 100, 1) : 0;

$questionnaires = [];
$questionnairesets = [
    'learner' => [$learnerbank, $learnerstats, $learnercount, $learnertotal, $learnerrate],
    'employer' => [$employerbank, $employerstats, $employercount, $employertotal, $employerrate],
];
foreach ($questionnairesets as $type => [$bank, $stats, $count, $total, $rate]) {
    $section = [
        'title' => get_string('qi_' . $type . '_title', 'local_rtocompliance'),
        'hasresponses' => $count > 0,
        'emptytext' => get_string(
            'qi_' . $type . '_none',
            'local_rtocompliance',
            (object)['year' => $year, 'rate' => $rate, 'completed' => $count, 'total' => $total]
        ),
        'responsesurl' => (new moodle_url(
            '/local/rtocompliance/survey_responses.php',
            ['type' => $type, 'year' => $year]
        ))->out(false),
        'responsestitle' => get_string('qi_' . $type . '_responses_tip', 'local_rtocompliance'),
    ];
    if ($count > 0) {
        $section += local_rtocompliance_qi_indicator_data($bank, $stats, $count, $total, $rate);
    }
    $questionnaires[] = $section;
}

$yearoptions = [];
foreach (range(date('Y'), date('Y') - 5) as $y) {
    $yearoptions[$y] = $y;
}
$yearselect = new single_select(new moodle_url('/local/rtocompliance/qi_report.php'), 'year', $yearoptions, $year, null);
$yearselect->set_label(get_string('year'), ['class' => 'sr-only']);

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('qi_navtitle', 'local_rtocompliance'),
    get_string('surveys', 'local_rtocompliance'),
    '/local/rtocompliance/surveys.php',
    'surveys'
);
echo $OUTPUT->render_from_template('local_rtocompliance/qi_report', [
    'year' => $year,
    'yearselect' => $OUTPUT->render($yearselect),
    'questionnaires' => $questionnaires,
    'completiontiles' => local_rtocompliance_render_summary_tiles([
        ['value' => $totalenrolments, 'label' => get_string('qi_totalenrolments', 'local_rtocompliance')],
        ['value' => $completions, 'label' => get_string('qi_competencies', 'local_rtocompliance')],
        ['value' => $completionrate . '%', 'label' => get_string('qi_completionrate', 'local_rtocompliance')],
    ], 'inner'),
    'surveysurl' => (new moodle_url('/local/rtocompliance/surveys.php'))->out(false),
    'exporturl' => (new moodle_url('/local/rtocompliance/qi_export.php', ['year' => $year]))->out(false),
]);
echo $OUTPUT->footer();
