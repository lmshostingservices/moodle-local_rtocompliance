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
 * RTO Compliance plugin — qualbuilder_recover.php.
 *
 * Recover Unmapped Completions. Scans the Moodle completions the sync could not match to a
 * unit, proposes how each unrecognised (superseded / renumbered) unit code maps to a CURRENT
 * unit in a Qual Builder product, and — on confirmation — writes those old→current lines into
 * the plugin's supersededunitmap setting so the next Sync credits the affected completions.
 * Writes ONLY plugin config; touches no Moodle categories, courses, accounts or enrolments.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_qualbuilder');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHANUMEXT);

$PAGE->set_url('/local/rtocompliance/qualbuilder_recover.php');
$PAGE->set_title(get_string('dqb_rc_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('dqb_rc_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');
$PAGE->navbar->add(
    get_string('qualbuilder', 'local_rtocompliance'),
    new moodle_url('/local/rtocompliance/qualbuilder.php')
);
$PAGE->navbar->add(get_string('dqb_rc_title', 'local_rtocompliance'));

// ── APPLY (POST) ──────────────────────────────────────────────────────────────
if ($action === 'apply' && $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    $pairs = optional_param_array('map', [], PARAM_ALPHANUMEXT); // Values "OLD:CURRENT"
    $mappings = [];
    foreach ($pairs as $p) {
        $bits = explode(':', $p, 2);
        if (count($bits) === 2 && $bits[0] !== '' && $bits[1] !== '') {
            $mappings[$bits[0]] = $bits[1];
        }
    }
    $res = local_rtocompliance_recover_apply($mappings);
    $n   = count($res['added']);
    $msg = $n
        ? get_string('dqb_rc_added', 'local_rtocompliance', $n)
        : get_string('dqb_rc_noneadded', 'local_rtocompliance');
    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder_recover.php'),
        $msg,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── SCAN (GET) ────────────────────────────────────────────────────────────────
\core_php_time_limit::raise(300);
raise_memory_limit(MEMORY_HUGE);
$scan       = local_rtocompliance_recover_scan();
$proposals  = $scan['proposals'];
$unresolved = $scan['unresolved'];

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('dqb_rc_title', 'local_rtocompliance'), null, null, 'qualbuilder');
echo local_rtocompliance_page_banner(
    get_string('dqb_rc_title', 'local_rtocompliance'),
    get_string('dqb_rc_subtitle', 'local_rtocompliance')
);

$tpl = [
    'hasproposals'  => !empty($proposals),
    'hasunresolved' => !empty($unresolved),
    'sesskey'       => sesskey(),
    'resultsurl'    => (new moodle_url('/local/rtocompliance/qualbuilder_results.php'))->out(false),
    'autocreateurl' => (new moodle_url('/local/rtocompliance/qualbuilder_autocreate.php'))->out(false),
    'proposals'     => [],
    'unresolved'    => [],
];

// ── PROPOSALS ─────────────────────────────────────────────────────────────────
if (!empty($proposals)) {
    $tpl['proposalcount'] = get_string('dqb_rc_proposalcount', 'local_rtocompliance', count($proposals));
    foreach ($proposals as $old => $p) {
        $tpl['proposals'][] = [
            'value'       => $old . ':' . $p['current'],
            'isversion'   => $p['conf'] === 'version',
            'old'         => $old,
            'current'     => $p['current'],
            'unitname'    => $p['unitname'],
            'qualcode'    => $p['qualcode'],
            'completions' => (int)$p['completions'],
            'example'     => $p['examples'][0] ?? '',
        ];
    }
}

// ── UNRESOLVED ────────────────────────────────────────────────────────────────
if (!empty($unresolved)) {
    $totalcompl = array_sum(
        array_map(
            function ($u) {
                    return (int)$u['completions'];
            },
            $unresolved
        )
    );
    $tpl['unresolvedcount'] = get_string('dqb_rc_unresolvedcount', 'local_rtocompliance', (object) [
        'codes' => count($unresolved),
        'completions' => $totalcompl,
    ]);
    foreach ($unresolved as $old => $u) {
        $tpl['unresolved'][] = ['old' => $old, 'completions' => (int)$u['completions'], 'example' => $u['examples'][0] ?? ''];
    }
}

echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_recover_page', $tpl);
echo $OUTPUT->footer();
