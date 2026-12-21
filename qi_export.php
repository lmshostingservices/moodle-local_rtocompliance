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
 * RTO Compliance plugin — qi_export.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Export the AQTF Quality Indicator Annual Summary as CSV (qi_export.php).
//
// PRIVACY FIX (audit S-P1-2): this export previously dumped identifiable
// per-respondent rows (names + emails + individual answers). It now exports
// only the AGGREGATE QI summary — scale-level average scores per indicator,
// plus respondent counts and response rates — with no personal data.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_surveys');
require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:managesurveys', $context);

$year = optional_param('year', date('Y'), PARAM_INT);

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
 * Robust to missing/invalid JSON and to zero responses (no divide-by-zero).
 */
if (!function_exists('local_rtocompliance_qi_compute')) {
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
                continue;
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
}

// Gather aggregate data per survey type (no identifiable rows are read).
$data = [];
foreach (['learner', 'employer'] as $type) {
    $label = get_string('qi_' . $type . '_title', 'local_rtocompliance');
    $bank = local_rtocompliance_qi_item_bank($type);
    $completedrecs = $DB->get_records(
        'local_rtocompliance_surveys',
        [
            'surveytype' => $type, 'year' => $year, 'status' => 'completed',
        ]
    );
    $stats = local_rtocompliance_qi_compute($completedrecs, $bank);
    $completed = count($completedrecs);
    $invited = $DB->count_records('local_rtocompliance_surveys', ['surveytype' => $type, 'year' => $year]);
    $rate = $invited > 0 ? round(($completed / $invited) * 100) : 0;
    $data[$type] = [
        'label' => $label, 'bank' => $bank, 'stats' => $stats,
        'completed' => $completed, 'invited' => $invited, 'rate' => $rate,
    ];
}

// Discard any buffered output before sending raw CSV headers.
while (ob_get_level()) {
    ob_end_clean();
}

$filename = 'qi_annual_summary_' . $year . '_' . date('Ymd_His') . '.csv';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Transfer-Encoding: binary');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel.

$fmt = function ($v) {
    return $v === null ? '' : number_format($v, 2);
};

// Title / context rows.
fputcsv($out, ['AQTF Quality Indicator Annual Summary Report'], ',', '"', '\\');
fputcsv($out, ['Year', $year], ',', '"', '\\');
fputcsv($out, ['Scale scale', '1 = Strongly Disagree .. 4 = Strongly Agree (aggregate averages only; no personal data)'], ',', '"', '\\');
fputcsv($out, [], ',', '"', '\\');

// Section 1: response summary.
fputcsv($out, ['Response Summary'], ',', '"', '\\');
fputcsv($out, ['Questionnaire', 'Completed Responses', 'Invited', 'Response Rate %'], ',', '"', '\\');
foreach ($data as $d) {
    fputcsv($out, [$d['label'], $d['completed'], $d['invited'], $d['rate'] . '%'], ',', '"', '\\');
}
fputcsv($out, [], ',', '"', '\\');

// Section 2: indicator + scale scores.
fputcsv($out, ['Quality Indicator Scores'], ',', '"', '\\');
fputcsv($out, ['Questionnaire', 'Quality Indicator', 'Scale', 'Average Score (1-4)', 'Items In Scale', 'Item Responses', 'Completed Respondents'], ',', '"', '\\');
foreach ($data as $d) {
    $bank = $d['bank'];
    $stats = $d['stats'];
    foreach ($bank['indicators'] as $ik => $ilabel) {
        $ind = $stats['indicators'][$ik];
        // Indicator overall row.
        fputcsv(
            $out,
            [
                $d['label'],
                $ilabel,
                'INDICATOR OVERALL',
                $fmt($ind['avg']),
                '',
                '',
                $d['completed'],
            ],
            ',',
            '"',
            '\\'
        );
        // Constituent scale rows.
        foreach ($stats['scales'] as $sc) {
            if ($sc['indicator'] !== $ik) {
                continue;
            }
            fputcsv(
                $out,
                [
                    $d['label'],
                    $ilabel,
                    $sc['label'],
                    $fmt($sc['avg']),
                    $sc['items'],
                    $sc['responses'],
                    $d['completed'],
                ],
                ',',
                '"',
                '\\'
            );
        }
    }
}

fclose($out);
exit;
