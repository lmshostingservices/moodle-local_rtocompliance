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
 * RTO Compliance plugin — ai_analysis.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\ai\survey_analyzer;

admin_externalpage_setup('local_rtocompliance_surveys');
require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:managesurveys', $context);

$action = optional_param('action', '', PARAM_ALPHA);
$type = optional_param('type', 'learner', PARAM_ALPHA);
$year = optional_param('year', date('Y'), PARAM_INT);
$id = optional_param('id', 0, PARAM_INT);

if (!in_array($type, ['learner', 'employer'])) {
    $type = 'learner';
}

$PAGE->set_url(new moodle_url('/local/rtocompliance/ai_analysis.php', ['type' => $type, 'year' => $year]));
$PAGE->set_title(get_string('qai_title', 'local_rtocompliance'));
$PAGE->navbar->add(get_string('surveys', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/surveys.php'));
$PAGE->navbar->add(get_string('qai_nav', 'local_rtocompliance'));

$analyzer = new survey_analyzer();

// BUG-SURVEY-AI-NOSHOW (v4.2.29, 30 Apr 2026): the v4.2.25 flow was
// POST→analyze→insert→redirect-with-id→GET→fetch-by-id→render.  Server-side
// platform logs confirmed the analyze API was returning 200 OK with full
// JSON and credits were being deducted, but users still reported "Run AI
// Analysis does nothing" — root cause was the silent fall-through in
// survey_analyzer::analyze_survey_responses() at the inner DB insert: if the
// local_rtocompliance_ai_survey table is missing or has a column-type mismatch
// on the user's installation, the catch{} block swallows the error and returns
// analysis_id=0.  The redirect then carried ?id=0 and the "if ($id > 0)"
// rendering block never fired, so the page reloaded showing only the green
// "completed successfully" toast and an empty results area.  v4.2.29 fixed
// the analysis_id=0 case by setting $inlineanalysis but kept the redirect on
// the success-with-id path.
//
// BUG-SURVEY-AI-NOSHOW-2 (v4.2.35, 1 May 2026): a customer reported "just goes
// back to the screen after the button is clicked and after 30 seconds" with
// platform logs showing 5 successful POSTs to
// /api/rto/ai-survey-analyze (200 OK, credits deducted).  The
// redirect-on-success path was the culprit: any post-redirect failure mode
// (silent get_analysis() returning null because of theme-injected output
// before the redirect, session lock conflicts, browser not following the 303
// because the form was submitted via JS .form.submit() inside an onclick that
// returned false too late, or simply the green success toast being below the
// theme's nav bar) presented as "nothing happened".  v4.2.35 ELIMINATES the
// redirect entirely on success — the analysis result is ALWAYS rendered
// inline on the same request that produced it, regardless of whether DB
// persistence succeeded.  Credits are already spent; the user MUST see what
// they paid for, and the rendering must not depend on a second HTTP round
// trip that can fail in any number of theme/session/cookie ways.  Persistence
// becomes a side effect that only feeds the "Previous Analyses" table on
// subsequent page loads.
$inlineanalysis = null;
$inlinenotice   = null;

if ($action === 'analyze') {
    // BUG-SURVEY-AI-NOOP (v4.2.24): require_sesskey() instead of confirm_sesskey().
    // The previous "&& confirm_sesskey()" silently skipped the entire analyze
    // block when the sesskey didn't match (e.g. session changed since page load,
    // or POST-vs-GET sesskey mismatch on the new $OUTPUT->single_button form),
    // making the button appear to do nothing with NO error message at all.
    // require_sesskey() throws a clear "Invalid sesskey submitted" error page
    // instead, which is far better UX than the silent no-op.
    require_sesskey();

    if (!$analyzer->is_configured()) {
        redirect(
            $PAGE->url,
            get_string('qai_notconfigured', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $periodstart = strtotime("$year-01-01");
    $periodend = strtotime("$year-12-31 23:59:59");

    $result = $analyzer->analyze_survey_responses($type, $periodstart, $periodend);

    if ($result['success']) {
        // BUG-SURVEY-AI-NOSHOW-2 (v4.2.35): always render the analysis blob
        // inline on this same request — never redirect on success.  The
        // analysis_id (if persisted) only feeds the Previous Analyses table.
        $analysisdata    = $result['analysis'] ?? [];
        $inlineanalysis  = (object) [
            'id'                => (int) ($result['analysis_id'] ?? 0),
            'status'            => 'completed',
            'overallsentiment'  => $analysisdata['sentiment'] ?? null,
            'satisfactionindex' => $analysisdata['satisfaction_index'] ?? null,
            'responsecount'     => (int) ($result['responses_analysed'] ?? 0),
            'timecompleted'     => time(),
            'trendsummary'      => $analysisdata['trend_summary'] ?? '',
            'strengths'         => json_encode($analysisdata['strengths'] ?? []),
            'improvements'      => json_encode($analysisdata['improvements'] ?? []),
            'recommendations'   => json_encode($analysisdata['recommendations'] ?? []),
            'keythemes'         => json_encode($analysisdata['themes'] ?? []),
            'fullanalysis'      => $analysisdata['full_report'] ?? '',
        ];
        if (empty($result['analysis_id'])) {
            $inlinenotice = get_string('qai_notpersisted', 'local_rtocompliance');
        }
    } else {
        // BUG-SURVEY-AI-MSG: show the underlying error message verbatim — the plugin's
        // call_platform_api now throws plain \Exception with a single-layer message
        // (e.g. "AI analysis failed (HTTP 500): OpenAI API key not configured") so we
        // no longer add a "Analysis failed:" prefix on top of an already-prefixed
        // string.  This is the same pattern as the v4.2.18 USI verification fix.
        $errmsg = trim((string) ($result['error'] ?? ''));
        if ($errmsg === '') {
            $errmsg = get_string('qai_noerror', 'local_rtocompliance');
        }
        redirect(
            $PAGE->url,
            $errmsg,
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

// BUG-SURVEY-AI FIX: Wrap count_records in try/catch — if the surveys table or year column
// is missing on an older installation the page would crash before showing any content.
try {
    $responsecount = $DB->count_records(
        'local_rtocompliance_surveys',
        [
            'surveytype' => $type,
            'year' => $year,
            'status' => 'completed',
        ]
    );
} catch (\Throwable $ignored) {
    $responsecount = 0;
}

// RESULTS-FIRST (v4.4.6): Determine and render analysis results ABOVE the
// info/form cards so the user sees output immediately after the POST completes
// without having to scroll down past the form. No auto-scroll JS needed —
// the results appear at the top of the page content area.
$analysistorender = null;
$notice = '';
if ($inlineanalysis !== null) {
    $analysistorender = $inlineanalysis;
    if ($inlinenotice !== null) {
        $notice = $OUTPUT->notification($inlinenotice, \core\output\notification::NOTIFY_WARNING);
    }
} else if ($id > 0) {
    $maybe = $analyzer->get_analysis($id);
    if ($maybe && $maybe->status === 'completed') {
        $analysistorender = $maybe;
    }
}

$results = false;
if ($analysistorender !== null) {
    $analysis = $analysistorender;
    $sentimentcardcolor = 'blue';
    if ($analysis->overallsentiment === 'positive') {
        $sentimentcardcolor = 'green';
    } else if ($analysis->overallsentiment === 'negative') {
        $sentimentcardcolor = 'rose';
    }

    $sentimentkey = in_array($analysis->overallsentiment, ['positive', 'negative', 'neutral', 'mixed'], true)
        ? 'aianalysis_sentiment_' . $analysis->overallsentiment : '';
    $donecount = (int) $analysis->responsecount;
    $results = [
        'donetext' => get_string(
            'qai_done_' . $type . '_' . ($donecount === 1 ? 'one' : 'many'),
            'local_rtocompliance',
            (object)['count' => $donecount, 'year' => (int) $year]
        ),
        'statcards' => local_rtocompliance_render_stat_cards([
            ['label' => get_string('aianalysis_card_sentiment', 'local_rtocompliance'),
                'value' => $sentimentkey ? get_string($sentimentkey, 'local_rtocompliance')
                    : ($analysis->overallsentiment ? ucfirst($analysis->overallsentiment)
                        : get_string('notapplicable', 'local_rtocompliance')),
                'color' => $sentimentcardcolor, 'icon' => 'activity'],
            ['label' => get_string('aianalysis_card_satisfaction', 'local_rtocompliance'),
                'value' => round($analysis->satisfactionindex ?? 0) . '%', 'color' => 'amber', 'icon' => 'star'],
            ['label' => get_string('aianalysis_card_responses', 'local_rtocompliance'),
                'value' => $analysis->responsecount ?: $responsecount, 'color' => 'blue', 'icon' => 'bar'],
            ['label' => get_string('aianalysis_card_date', 'local_rtocompliance'),
                'value' => userdate($analysis->timecompleted, get_string('strftimedate', 'langconfig')), 'color' => 'purple',
                'icon' => 'calendar'],
        ], 'stats-cards mb-3'),
        'trendsummary' => !empty($analysis->trendsummary) ? format_text($analysis->trendsummary, FORMAT_PLAIN) : '',
        'fullanalysis' => !empty($analysis->fullanalysis) ? format_text($analysis->fullanalysis, FORMAT_MARKDOWN) : '',
    ];
    $listfields = ['strengths' => 'strengths', 'improvements' => 'improvements', 'recommendations' => 'recommendations',
        'keythemes' => 'themes'];
    foreach ($listfields as $field => $key) {
        $list = json_decode($analysis->$field, true) ?: [];
        $results[$key] = array_map('format_string', array_values($list));
        $results['has' . $key] = !empty($list);
    }
}

$ownai = \local_rtocompliance\byok::uses();
$creditcost = $analyzer->get_credit_cost();
$configured = $analyzer->is_configured();

// BUG-SURVEY-AI-NOOP-2 (v4.2.25): a plain <form method="post"> with a hidden sesskey and a
// native submit button, no confirm modal: the credit cost is shown in the badge and the label.
// BUG-SURVEY-AI-NORESP-2 (v4.2.33): data-rtoc-spin disables the button and shows a
// "please wait" label for the 15-60 second round trip, so a double click cannot resubmit.
// BUG-SURVEY-AI-NORESP (v4.2.32): with no responses (or no API key) a full-width warning says why.
$recentrows = [];
foreach ($analyzer->get_recent_analyses($type, 5) as $a) {
    $sentimentbadge = 'badge-secondary';
    if ($a->overallsentiment === 'positive') {
        $sentimentbadge = 'badge-success';
    } else if ($a->overallsentiment === 'negative') {
        $sentimentbadge = 'badge-danger';
    }
    $skey = 'aianalysis_sentiment_' . (string) $a->overallsentiment;
    $recentrows[] = [
        'date' => userdate($a->timecreated, '%d %b %Y'),
        'period' => date('Y', $a->periodstart),
        'responses' => $a->responsecount,
        'sentiment' => $a->overallsentiment
            ? (get_string_manager()->string_exists($skey, 'local_rtocompliance')
                ? get_string($skey, 'local_rtocompliance') : ucfirst($a->overallsentiment))
            : get_string('notapplicable', 'local_rtocompliance'),
        'badge' => $sentimentbadge,
        'satisfaction' => round($a->satisfactionindex ?? 0) . '%',
        'viewurl' => (new moodle_url(
            '/local/rtocompliance/ai_analysis.php',
            ['type' => $type, 'year' => date('Y', $a->periodstart), 'id' => $a->id]
        ))->out(false),
    ];
}

$yearoptions = [];
foreach (range(date('Y'), date('Y') - 5) as $y) {
    $yearoptions[] = ['value' => $y, 'selected' => ($y == $year)];
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('qai_title', 'local_rtocompliance'),
    get_string('surveys', 'local_rtocompliance'),
    '/local/rtocompliance/surveys.php',
    'surveys'
);
echo $OUTPUT->render_from_template('local_rtocompliance/ai_analysis', [
    'typegoto' => '?year=' . rawurlencode($year) . '&type=',
    'yeargoto' => '?type=' . rawurlencode($type) . '&year=',
    'learnerselected' => $type === 'learner',
    'employerselected' => $type === 'employer',
    'years' => $yearoptions,
    'notice' => $notice,
    'results' => $results,
    'notconfigured' => !$configured,
    'notconfiguredtext' => get_string('qai_notconfigured_text', 'local_rtocompliance', survey_analyzer::CREDIT_COST),
    'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_settings']))->out(false),
    'insightstitle' => $ownai ? get_string('qai_insights', 'local_rtocompliance')
        : get_string('qai_insights_credits', 'local_rtocompliance', survey_analyzer::CREDIT_COST),
    'insightstext' => $ownai ? get_string('qai_insights_byok', 'local_rtocompliance', s(get_string('byok_survey', 'local_rtocompliance')))
        : get_string('qai_insights_cost', 'local_rtocompliance', survey_analyzer::CREDIT_COST),
    'formtitle' => get_string('qai_formtitle_' . $type, 'local_rtocompliance', $year),
    'available' => get_string('qai_available', 'local_rtocompliance', $responsecount),
    'costbadge' => $ownai ? get_string('byok_ownai', 'local_rtocompliance') : get_string('qai_percost', 'local_rtocompliance', $creditcost),
    'canrun' => $configured && $responsecount > 0,
    'formaction' => (new moodle_url('/local/rtocompliance/ai_analysis.php'))->out(false),
    'sesskey' => sesskey(),
    'type' => $type,
    'year' => (string)$year,
    'runlabel' => get_string('qai_run', 'local_rtocompliance', $creditcost),
    'noresptext' => get_string('qai_noresp_' . $type, 'local_rtocompliance', (int)$year),
    'sendurl' => (new moodle_url('/local/rtocompliance/survey_send.php', ['type' => $type]))->out(false),
    'sendlabel' => get_string('qai_send_' . $type, 'local_rtocompliance'),
    'hasrecent' => !empty($recentrows),
    'recent' => $recentrows,
    'surveysurl' => (new moodle_url('/local/rtocompliance/surveys.php'))->out(false),
]);
echo $OUTPUT->footer();
