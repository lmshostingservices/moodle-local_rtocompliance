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
 * RTO Compliance plugin — ai_usage_report.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/filelib.php');

admin_externalpage_setup('local_rtocompliance_ai_usage_report');
require_login();

require_capability('local/rtocompliance:manage', context_system::instance());
$PAGE->set_url('/local/rtocompliance/ai_usage_report.php');
$PAGE->set_title(get_string('ai_usage_report', 'local_rtocompliance'));
$PAGE->set_heading(get_string('ai_usage_report', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// Date range filter (days=0 = all time).
$days = optional_param('days', 0, PARAM_INT);
$alloweddays = [0, 7, 30, 90, 365];
if (!in_array($days, $alloweddays)) {
    $days = 0;
}

// Resolve API base URL and API key.
$lib = $CFG->dirroot . '/local/aiconfig/lib.php';
if (file_exists($lib) && !function_exists('local_aiconfig_get_apikey')) {
    require_once($lib);
}
$apikey  = function_exists('local_aiconfig_get_apikey')
    ? (local_aiconfig_get_apikey('local_rtocompliance') ?: get_config('local_rtocompliance', 'apikey') ?: '')
    : (get_config('local_rtocompliance', 'apikey') ?: '');
$apibase = rtrim(get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com', '/');

// Fetch full historical usage data from /api/rto/credit-usage-history.
$report      = null;
$fetcherror = '';
if ($apikey) {
    // The API key goes in a header, not the address, so it is not written to web or proxy logs.
    $url  = $apibase . '/api/rto/credit-usage-history?days=' . $days;
    $curl = new \curl(['ignoresecurity' => false]);
    $curl->setHeader(['Accept: application/json', 'X-API-Key: ' . $apikey]);
    $raw = $curl->get($url, [], ['CURLOPT_TIMEOUT' => 10, 'CURLOPT_CONNECTTIMEOUT' => 5]);
    $err = $curl->get_errno() ? $curl->error : '';
    if ($err) {
        $fetcherror = get_string('aiusage_connerror', 'local_rtocompliance', $err);
    } else {
        $decoded = json_decode($raw, true);
        if (!empty($decoded['success'])) {
            $report = $decoded;
        } else {
            $fetcherror = !empty($decoded['error']) ? (string)$decoded['error'] : get_string('aiusage_badresponse', 'local_rtocompliance');
        }
    }
} else {
    $fetcherror = get_string('aiusage_nokey', 'local_rtocompliance');
}

// Local DB audit log summary.
$haslogtable = $DB->get_manager()->table_exists('local_rtocompliance_log');
$dbbreakdown  = [];
$dbtotal      = 0;
if ($haslogtable) {
    $logrows = $DB->get_records_sql(
        "SELECT component, COUNT(*) AS calls
         FROM {local_rtocompliance_log}
         GROUP BY component
         ORDER BY calls DESC
         LIMIT 20"
    );
    foreach ($logrows as $row) {
        $dbbreakdown[] = [
            'component' => $row->component,
            'label'     => ucwords(str_replace('_', ' ', $row->component)),
            'calls'     => (int)$row->calls,
        ];
        $dbtotal += (int)$row->calls;
    }
}

// ── Output ────────────────────────────────────────────────────────────────────
$baseurl = new moodle_url('/local/rtocompliance/ai_usage_report.php');
$rangekeys = [0 => 'aiusage_alltime', 7 => 'aiusage_last7', 30 => 'aiusage_last30', 90 => 'aiusage_last90',
    365 => 'aiusage_lastyear'];
$ranges = [];
foreach ($rangekeys as $d => $key) {
    $ranges[] = [
        'label' => get_string($key, 'local_rtocompliance'),
        'url' => (new moodle_url($baseurl, ['days' => $d]))->out(false),
        'active' => $days === $d,
    ];
}

$templatedata = [
    'description' => get_string('ai_usage_report_desc', 'local_rtocompliance'),
    'ranges' => $ranges,
    'error' => $fetcherror,
    'report' => false,
    'haslogtable' => $haslogtable,
    'haslog' => !empty($dbbreakdown),
    'log' => [],
];

if (!$fetcherror) {
    $totalcalls = (int)($report['totalCalls'] ?? 0);
    $totalcredits = (int)($report['totalCredits'] ?? 0);
    $remaining = (int)($report['creditsRemaining'] ?? 0);
    $audcost = number_format(($report['estimatedAUD'] ?? $totalcredits * 0.10), 2);
    $cards = [];
    $cardvalues = [
        'totalcalls' => number_format($totalcalls),
        'creditsused' => number_format($totalcredits),
        'creditsremaining' => number_format($remaining),
        'estcost' => '$' . $audcost,
    ];
    foreach ($cardvalues as $key => $value) {
        $cards[] = [
            'label' => get_string('aiusage_card_' . $key, 'local_rtocompliance'),
            'value' => $value,
            'tip' => get_string('aiusage_card_' . $key . '_tip', 'local_rtocompliance'),
        ];
    }
    $breakdown = [];
    foreach (($report['breakdown'] ?? []) as $row) {
        $credits = (int)($row['credits'] ?? 0);
        $breakdown[] = [
            'label' => (string)($row['label'] ?? ($row['usageType'] ?? '')),
            'calls' => number_format((int)($row['calls'] ?? 0)),
            'credits' => number_format($credits),
            'cost' => '$' . number_format($credits * 0.10, 2),
            'pct' => $totalcredits > 0 ? (int)round($credits / $totalcredits * 100) : 0,
        ];
    }
    $daily = $report['daily'] ?? [];
    $recent = [];
    foreach (($report['recent'] ?? []) as $row) {
        $recent[] = [
            'ts' => (string)($row['ts'] ?? ''),
            'label' => (string)($row['label'] ?? ($row['usageType'] ?? '')),
            'credits' => number_format((int)($row['credits'] ?? 0)),
        ];
    }
    $templatedata['report'] = [
        'rangelabel' => get_string($rangekeys[$days], 'local_rtocompliance'),
        'cards' => $cards,
        'hasbreakdown' => !empty($breakdown),
        'breakdown' => $breakdown,
        'hasdaily' => !empty($daily),
        'dailyjson' => json_encode([
            'labels' => array_column($daily, 'day'),
            'calls' => array_column($daily, 'calls'),
            'credits' => array_column($daily, 'credits'),
        ]),
        'hasrecent' => !empty($recent),
        'recent' => $recent,
    ];
    if (!empty($daily)) {
        $PAGE->requires->js_call_amd('local_rtocompliance/ai_usage_chart', 'init', ['ai-usage-daily-chart']);
    }
}

foreach ($dbbreakdown as $row) {
    $templatedata['log'][] = [
        'label' => $row['label'],
        'calls' => number_format($row['calls']),
        'pct' => $dbtotal > 0 ? (int)round($row['calls'] / $dbtotal * 100) : 0,
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('ai_usage_report', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/ai_usage_report', $templatedata);
echo $OUTPUT->footer();
