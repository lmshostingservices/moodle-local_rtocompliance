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
 * Program recognition — which programs are nationally recognised training.
 *
 * Most codes classify themselves against the National Register. This page exists
 * for the ones the register does not hold, which are the RTO's own non-accredited
 * short courses — a handful, not everything.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\local\recognition;
use local_rtocompliance\local\register_lookup;

// admin_externalpage_setup() does require_login() and the page's own capability
// check, and puts the page in the Site administration tree. It is what every other
// page in this plugin uses; doing it by hand is how this page ended up outside the
// plugin's own layout.
admin_externalpage_setup('local_rtocompliance_program_recognition');

$context = context_system::instance();
require_capability('local/rtocompliance:manage', $context);

$action = optional_param('action', '', PARAM_ALPHANUMEXT);

// THE UPGRADE WINDOW. The plugin's code is in place before the upgrade step that
// creates this table, so this page - and a form POST to it - is reachable before its
// table exists. Checked here rather than at render time, because an action must not
// be able to reach the table either: a posted lookup would otherwise throw.
$tableready = recognition::table_ready();

$PAGE->set_url(new moodle_url('/local/rtocompliance/program_recognition.php'));
$PAGE->set_title(get_string('recognition_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('recognition_title', 'local_rtocompliance'));

// The plugin's stylesheet is scoped to [class*="path-local-rtocompliance"], and
// admin_externalpage_setup() gives the body an admin-setting-* page type instead, so
// without this class the sidebar and every plugin style silently do not apply.
$PAGE->add_body_class('path-local-rtocompliance');

$returnurl = new moodle_url('/local/rtocompliance/program_recognition.php');

// ---------------------------------------------------------------- actions ----
if ($tableready && $action !== '' && confirm_sesskey()) {
    if ($action === 'lookup') {
        // THE NO-JAVASCRIPT PATH. With JavaScript on, the submit is intercepted by
        // js/recognition_progress.js and the work runs in small batches against
        // recognition_ajax.php with a progress bar.
        //
        // This path is CAPPED. It used to call classify_all() with no limit, which on
        // a site with 65 unclassified codes meant 65 sequential HTTP lookups inside
        // one page request - minutes of blank page, then usually a timeout, with the
        // operator unable to tell "working" from "dead". A capped run always comes
        // back and says how many are left, so the worst case is clicking again.
        // Safe to repeat: it only touches codes with no state, and a person's
        // decision is never overwritten.
        $found = register_lookup::discover_codes();
        $runstart = time();
        $counts = register_lookup::classify_batch($runstart, 10);
        $remaining = register_lookup::count_pending($runstart);

        $msg = get_string('recognition_lookupdone', 'local_rtocompliance', (object)[
            'checked'    => $counts['total'],
            'recognised' => $counts['found'],
            'notfound'   => $counts['notfound'],
            'errors'     => $counts['error'],
            'discovered' => $found,
        ]);
        if ($remaining > 0) {
            $msg .= ' ' . get_string(
                'recognition_lookupmore',
                'local_rtocompliance',
                $remaining
            );
        }
        redirect(
            $returnurl,
            $msg,
            null,
            ($counts['error'] > 0 || $remaining > 0)
                ? \core\output\notification::NOTIFY_WARNING
            : \core\output\notification::NOTIFY_SUCCESS
        );
    }

    if ($action === 'setstate') {
        // PARAM_TEXT rather than an unfiltered type: a qualification code needs no markup,
        // and the value is normalised by recognition::normalise_code() and only ever used
        // as a bound query parameter. Not PARAM_ALPHANUMEXT, because an RTO's own internal
        // codes follow no convention and must not be silently mangled - and a real code
        // like 22237VIC or a colon-bearing internal key has to survive intact.
        $code  = required_param('code', PARAM_TEXT);
        $state = required_param('state', PARAM_ALPHANUMEXT);
        $notes = optional_param('notes', '', PARAM_TEXT);
        if (recognition::set_manual($code, $state, $notes)) {
            redirect(
                $returnurl,
                get_string(
                    'recognition_saved',
                    'local_rtocompliance',
                    recognition::normalise_code($code)
                ),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
        redirect(
            $returnurl,
            get_string('recognition_savefailed', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

// ------------------------------------------------------------------ render ----
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('recognition_title', 'local_rtocompliance')
);

if (!$tableready) {
    echo $OUTPUT->notification(
        get_string('recognition_notupgraded', 'local_rtocompliance'),
        \core\output\notification::NOTIFY_WARNING
    );
    echo $OUTPUT->footer();
    exit;
}

$counts = recognition::count_by_state();
$unknown = $counts[recognition::STATE_UNKNOWN];

$cards = [];
foreach (
    [
    [recognition::STATE_RECOGNISED, $counts[recognition::STATE_RECOGNISED],
        'success', 'rtoc-count-recognised'],
    [recognition::STATE_NOT_RECOGNISED, $counts[recognition::STATE_NOT_RECOGNISED],
        'secondary', 'rtoc-count-notrecognised'],
    [recognition::STATE_UNKNOWN, $unknown,
        $unknown > 0 ? 'warning' : 'success', 'rtoc-count-unknown'],
    ] as [$state, $n, $colour, $countid]
) {
    // The id lets the progress script update the number live, so the cards are not
    // stale while a run is going.
    $cards[] = [
        'count' => $n,
        'colour' => $colour,
        'id' => $countid,
        'label' => get_string('recognition_state_' . $state, 'local_rtocompliance'),
    ];
}

// Config for the progress script. Emitted here, after the elements it addresses, so
// the script can run immediately without waiting on a load event. Strings are passed
// through rather than hardcoded in the JS so the page stays translatable.
$progressstrings = [
    'starting'      => get_string('recognition_prog_starting', 'local_rtocompliance'),
    'progress'      => get_string(
        'recognition_prog_progress',
        'local_rtocompliance',
        (object)['done' => '{$a->done}', 'total' => '{$a->total}']
    ),
    'done'          => get_string(
        'recognition_prog_done',
        'local_rtocompliance',
        (object)['checked' => '{$a->checked}',
                                    'recognised' => '{$a->recognised}',
                                    'notfound' => '{$a->notfound}',
        'errors' => '{$a->errors}']
    ),
    'nothingtodo'   => get_string('recognition_prog_nothingtodo', 'local_rtocompliance'),
    'failed'        => get_string(
        'recognition_prog_failed',
        'local_rtocompliance',
        (object)['error' => '{$a->error}']
    ),
    'failed_resume' => get_string('recognition_prog_failed_resume', 'local_rtocompliance'),
    'badresponse'   => get_string('recognition_prog_badresponse', 'local_rtocompliance'),
    'reload'        => get_string('recognition_prog_reload', 'local_rtocompliance'),
    'result_found'    => get_string('recognition_register_found', 'local_rtocompliance'),
    'result_notfound' => get_string('recognition_register_notfound', 'local_rtocompliance'),
    'result_error'    => get_string('recognition_register_error', 'local_rtocompliance'),
];
$PAGE->requires->js_call_amd('local_rtocompliance/recognition_progress', 'init', [[
    'endpoint' => 'local_rtocompliance_recognition_step',
    'sesskey'  => sesskey(),
    'strings'  => $progressstrings,
]]);

// The table. Unclassified first — that is the work.
$rows = $DB->get_records_sql(
    "SELECT r.*,
            (SELECT COUNT(DISTINCT e.studentid)
               FROM {local_rtocompliance_enrolments} e
              WHERE UPPER(TRIM(e.programcode)) = r.qualificationcode) AS students
       FROM {local_rtocompliance_recognition} r
      ORDER BY CASE r.state WHEN :unknown THEN 0 ELSE 1 END, r.qualificationcode",
    ['unknown' => recognition::STATE_UNKNOWN]
);

$tablerows = [];
$badges = [
    recognition::STATE_RECOGNISED     => 'badge-success',
    recognition::STATE_NOT_RECOGNISED => 'badge-secondary',
    recognition::STATE_UNKNOWN        => 'badge-warning',
];
$stateoptions = [];
foreach (recognition::get_states() as $st) {
    $stateoptions[$st] = get_string('recognition_state_' . $st, 'local_rtocompliance');
}

foreach ($rows as $row) {
    // What the register said, and when — so a stale or failed lookup is visible
    // rather than looking like a decision.
    $checked = !empty($row->registerresult) && $row->registerresult !== 'never';

    // Per-row set form. Three explicit choices, no default selected beyond the
    // current value — the operator says what is true, nothing is pre-guessed.
    $options = [];
    foreach ($stateoptions as $st => $label) {
        $options[] = ['value' => $st, 'label' => $label, 'selected' => (string)$st === (string)$row->state];
    }

    $tablerows[] = [
        'code' => $row->qualificationcode,
        'statelabel' => get_string('recognition_state_' . $row->state, 'local_rtocompliance'),
        'badge' => $badges[$row->state] ?? 'badge-light',
        'manual' => $row->source === recognition::SOURCE_MANUAL,
        'notes' => (string)($row->notes ?? ''),
        'checked' => $checked,
        'register' => $checked
            ? get_string('recognition_register_' . $row->registerresult, 'local_rtocompliance')
            : '',
        'registertitle' => $checked ? (string)($row->registertitle ?? '') : '',
        'registerdate' => $checked && !empty($row->registerchecked)
            ? userdate($row->registerchecked, get_string('strftimedate', 'langconfig'))
            : '',
        'students' => (int)$row->students,
        'options' => $options,
    ];
}

echo $OUTPUT->render_from_template('local_rtocompliance/program_recognition', [
    'cards' => $cards,
    'action' => $returnurl->out(false),
    'sesskey' => sesskey(),
    'hasrows' => !empty($tablerows),
    'rows' => $tablerows,
]);

if (!$rows) {
    echo $OUTPUT->notification(
        get_string('recognition_none', 'local_rtocompliance'),
        \core\output\notification::NOTIFY_INFO
    );
}
echo $OUTPUT->footer();
