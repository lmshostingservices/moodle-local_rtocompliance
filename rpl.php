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
 * RTO Compliance plugin — rpl.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

$tab = optional_param('tab', 'rpl', PARAM_ALPHA);

admin_externalpage_setup('local_rtocompliance_rpl');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_url('/local/rtocompliance/rpl.php', ['tab' => $tab]);
$PAGE->set_title(get_string('rpl_e_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('rpl_e_title', 'local_rtocompliance'));

$dbman = $DB->get_manager();

$PAGE->add_body_class("path-local-rtocompliance");

$totalrpl = 0;
$totalct = 0;
$totalapproved = 0;
$totalpending = 0;

$totalnotapproved = 0;
$totalpartial     = 0;
$totalstudentsrpl = 0;
$rplthisyear      = 0;

if ($dbman->table_exists('local_rtocompliance_rpl')) {
    $totalrpl         = $DB->count_records('local_rtocompliance_rpl', ['rpltype' => 'rpl']);
    $totalct          = $DB->count_records('local_rtocompliance_rpl', ['rpltype' => 'credit_transfer']);
    $totalapproved    = $DB->count_records('local_rtocompliance_rpl', ['decision' => 'approved']);
    $totalpending     = $DB->count_records('local_rtocompliance_rpl', ['decision' => 'pending']);
    $totalnotapproved = $DB->count_records('local_rtocompliance_rpl', ['decision' => 'not_approved']);
    $totalpartial     = $DB->count_records('local_rtocompliance_rpl', ['decision' => 'partially_approved']);
    $totalstudentsrpl = $DB->count_records_sql("SELECT COUNT(DISTINCT studentid) FROM {local_rtocompliance_rpl} WHERE studentid IS NOT NULL AND studentid > 0");
    $rplthisyear      = $DB->count_records_sql("SELECT COUNT(*) FROM {local_rtocompliance_rpl} WHERE timecreated >= :ys", ['ys' => mktime(0, 0, 0, 1, 1, (int)date('Y'))]);
}

$summarystats = [
    [
        'label' => get_string('stat_totalrplapplications', 'local_rtocompliance'),
        'value' => $totalrpl,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('bar'),
        'tip' => get_string('stat_tiptotalrequestsforrplrecognitionofpr', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_totalcredittransfers', 'local_rtocompliance'),
        'value' => $totalct,
        'color' => 'purple',
        'icon' => local_rtocompliance_stat_icon('file'),
        'tip' => get_string('stat_tiptotalcredittransfersndashgivingcre', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_approvedgranted', 'local_rtocompliance'),
        'value' => $totalapproved,
        'color' => 'green',
        'icon' => local_rtocompliance_stat_icon('check'),
        'tip' => get_string('stat_tipapplicationswherethecreditwasgrant', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_pendingdecision', 'local_rtocompliance'),
        'value' => $totalpending,
        'color' => $totalpending > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('clock'),
        'tip' => get_string('stat_tipapplicationsstillwaitingforadecisi', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_notapproved', 'local_rtocompliance'),
        'value' => $totalnotapproved,
        'color' => $totalnotapproved > 0 ? 'rose' : 'green',
        'icon' => local_rtocompliance_stat_icon('x'),
        'tip' => get_string('stat_tipapplicationswherenocreditwasgrante', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_partiallyapproved', 'local_rtocompliance'),
        'value' => $totalpartial,
        'color' => $totalpartial > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('clock'),
        'tip' => get_string('stat_tipapplicationswheresomeunitswerecred', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_studentswithrplct', 'local_rtocompliance'),
        'value' => $totalstudentsrpl,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('users'),
        'tip' => get_string('stat_tipnumberofseparatestudentswhohaveatl', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_submittedthisyear', 'local_rtocompliance'),
        'value' => $rplthisyear,
        'color' => 'purple',
        'icon' => local_rtocompliance_stat_icon('calendar'),
        'tip' => get_string('stat_tipapplicationssubmittedsince1january', 'local_rtocompliance'),
    ],
];
$statcards = local_rtocompliance_render_stat_cards($summarystats);

$records = [];
if ($dbman->table_exists('local_rtocompliance_rpl')) {
    $sql = "SELECT r.*, u.firstname, u.lastname
            FROM {local_rtocompliance_rpl} r
            LEFT JOIN {user} u ON u.id = r.assessoruserid";
    $params = [];
    if ($tab === 'rpl') {
        $sql .= " WHERE r.rpltype = 'rpl'";
    } else if ($tab === 'credit') {
        $sql .= " WHERE r.rpltype = 'credit_transfer'";
    }
    $sql .= " ORDER BY r.timecreated DESC";
    $records = $DB->get_records_sql($sql, $params, 0, 100);
}

// POSTED-TO-REGISTER (v6.3.30): the register used to show only the assessor's decision. An
// APPROVED record whose outcome never reached the results register — blocked by the credit
// transfer source gate, saved with no unit code, or with the student left unlinked — looked
// exactly like one that worked, and the first anyone knew of it was a Statement of Attainment
// that came out short. Resolve, for every listed record, whether the competency it granted is
// actually sitting in local_rtocompliance_enrolments, and say so in its own column.
$postedmap = [];   // rpl record id => true when the granted outcome is in the results register.
if ($records && $dbman->table_exists('local_rtocompliance_enrolments')) {
    $wanted = [];
    foreach ($records as $rec) {
        if (
            in_array($rec->decision, ['approved', 'partially_approved'], true)
                && !empty($rec->studentid) && trim((string)$rec->unitcode) !== ''
        ) {
            $wanted[(int)$rec->studentid][strtoupper(trim((string)$rec->unitcode))] = true;
        }
    }
    if ($wanted) {
        [$sin, $sinp] = $DB->get_in_or_equal(array_keys($wanted), SQL_PARAMS_NAMED, 'ps');
        $sinp['o51'] = '51';
        $sinp['o60'] = '60';
        // get_records_sql() keys by the FIRST column and silently drops duplicates, so the
        // first column must be unique per row — hence the composite key rather than studentid.
        // v6.3.30: keyed by (student, unit, OUTCOME), not just (student, unit). A student can
        // hold both a 51 and a 60 for one unit from two different decisions; keying on the pair
        // alone made MAX() pick one arbitrarily, so an RPL record could report "Recorded (60)"
        // on the strength of somebody else's credit transfer. Each decision is now matched
        // against the outcome IT grants. manualoutcome = 1 as well, so a NAT-imported historical
        // 51/60 cannot make an unposted decision report "Recorded" — which is the exact failure
        // this column exists to expose.
        $keyexpr = $DB->sql_concat(
            'e.studentid',
            "'|'",
            'UPPER(TRIM(e.unitcode))',
            "'|'",
            'e.outcomeidentifier'
        );
        $found = $DB->get_records_sql(
            "SELECT $keyexpr AS k, e.studentid, UPPER(TRIM(e.unitcode)) AS uc,
                    e.outcomeidentifier
               FROM {local_rtocompliance_enrolments} e
              WHERE e.studentid $sin
                AND e.manualoutcome = 1
                AND e.outcomeidentifier IN (:o51, :o60)
           GROUP BY $keyexpr, e.studentid, UPPER(TRIM(e.unitcode)), e.outcomeidentifier",
            $sinp
        );
        $have = [];
        foreach ($found as $f) {
            $have[(int)$f->studentid . '|' . $f->uc . '|' . (string)$f->outcomeidentifier] = true;
        }
        foreach ($records as $rec) {
            if (
                in_array($rec->decision, ['approved', 'partially_approved'], true)
                    && !empty($rec->studentid) && trim((string)$rec->unitcode) !== ''
            ) {
                $wantout = ($rec->rpltype === 'credit_transfer') ? '60' : '51';
                $k = (int)$rec->studentid . '|' . strtoupper(trim((string)$rec->unitcode))
                   . '|' . $wantout;
                $postedmap[(int)$rec->id] = isset($have[$k]) ? $wantout : false;
            }
        }
    }
}

$str = function (string $key, $a = null): string {
    return get_string('rpl_e_' . $key, 'local_rtocompliance', $a);
};
$showusi = ($tab === 'credit' || $tab === 'all');
$decisionclasses = [
    'approved' => 'badge-success',
    'partially_approved' => 'badge-warning',
    'not_approved' => 'badge-danger',
    'pending' => 'badge-secondary',
];

$rows = [];
foreach ($records as $rec) {
    $known = isset($decisionclasses[$rec->decision]);
    $decisionclass = $known ? $decisionclasses[$rec->decision] : 'badge-info';
    $decisionlabel = $known ? $str('dec_' . $rec->decision) : ucwords(str_replace('_', ' ', $rec->decision));
    $decisiontitle = $known ? $str('dt_' . $rec->decision) : $str('dt_default');

    $isrpl = $rec->rpltype === 'rpl';

    $unitdisplay = $rec->unitcode
        ? s($rec->unitcode) . ($rec->unitname ? ' ' . s(substr($rec->unitname, 0, 50)) : '')
        : ($rec->qualcode ? s($rec->qualcode) . ($rec->qualname ? ' - ' . s(substr($rec->qualname, 0, 40)) : '') : '-');

    $assessordisplay = $rec->assessorname
        ? s($rec->assessorname)
        : ($rec->firstname ? s($rec->firstname . ' ' . $rec->lastname) : '-');

    $evidence = '';
    if ($rec->evidencedescription) {
        $evidence = s(substr($rec->evidencedescription, 0, 60)) . (strlen($rec->evidencedescription) > 60 ? '...' : '');
    }

    // POSTED-TO-REGISTER (v6.3.30) — see the note above the table.
    $posted = ['muted' => false, 'label' => '', 'cls' => '', 'tip' => ''];
    if (!in_array($rec->decision, ['approved', 'partially_approved'], true)) {
        $posted = ['muted' => true, 'label' => '—', 'cls' => '', 'tip' => $str('post_none_tip')];
    } else if (empty($rec->studentid) || trim((string)$rec->unitcode) === '') {
        $posted['label'] = $str('cannotpost');
        $posted['cls'] = 'badge-danger';
        $posted['tip'] = empty($rec->studentid) ? $str('cannotpost_student_tip') : $str('cannotpost_unit_tip');
    } else if (!empty($postedmap[(int)$rec->id])) {
        $pout = (string)$postedmap[(int)$rec->id];
        $posted['label'] = $str('recorded', $pout);
        $posted['cls'] = 'badge-success';
        $posted['tip'] = $str('recorded_tip', (object)[
            'outcome' => $pout,
            'unit' => strtoupper(trim((string)$rec->unitcode)),
        ]);
    } else {
        $posted['label'] = $str('notrecorded');
        $posted['cls'] = 'badge-danger';
        $posted['tip'] = $str('notrecorded_tip');
    }

    // RPL-P2 (v5.9.421): procedural-fairness signal — has the student been told the
    // outcome? Only meaningful once a decision is finalised (not while pending).
    $notified = ['muted' => false, 'label' => '', 'cls' => '', 'tip' => ''];
    if ($rec->decision === 'pending') {
        $notified['muted'] = true;
        $notified['label'] = '—';
    } else if (!empty($rec->outcomecommunicated)) {
        $notified['label'] = !empty($rec->outcomecommunicateddate)
            ? $str('notified_on', userdate($rec->outcomecommunicateddate, '%d %b %Y'))
            : $str('notified');
        $notified['cls'] = 'badge-success';
        $notified['tip'] = $str('notified_tip');
    } else {
        $notified['label'] = $str('notnotified');
        $notified['cls'] = 'badge-warning';
        $notified['tip'] = $str('notnotified_tip');
    }

    $rows[] = [
        'student' => $rec->studentname ?: $str('unknown'),
        'unit' => $unitdisplay,
        'typelabel' => $isrpl ? $str('type_rpl') : $str('type_ct'),
        'typeclass' => $isrpl ? 'badge-blue' : 'badge-purple',
        'typetitle' => $isrpl ? $str('type_rpl_tip') : $str('type_ct_tip'),
        'assessor' => $assessordisplay,
        'evidence' => $evidence,
        'decisionlabel' => $decisionlabel,
        'decisionclass' => $decisionclass,
        'decisiontitle' => $decisiontitle,
        'decisiondate' => $rec->decisiondate ? userdate($rec->decisiondate, '%d %b %Y') : '',
        'posted' => $posted,
        'notified' => $notified,
        'usiverified' => !empty($rec->usitranscriptverified),
        'editurl' => (new moodle_url('/local/rtocompliance/rpl_edit.php', ['id' => $rec->id]))->out(false),
    ];
}

$emptykey = $tab === 'rpl' ? 'rpl' : ($tab === 'credit' ? 'ct' : 'all');
$emptyparams = $tab === 'rpl' || $tab === 'credit' ? ['tab' => $tab] : [];

$tabs = [];
foreach (['rpl', 'credit', 'all'] as $t) {
    $tabs[] = [
        'url' => (new moodle_url('/local/rtocompliance/rpl.php', ['tab' => $t]))->out(false),
        'label' => $str('tab_' . $t),
        'active' => $tab === $t,
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('rpl_credit', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/rpl', [
    'addurl' => (new moodle_url('/local/rtocompliance/rpl_edit.php', ['tab' => $tab]))->out(false),
    'addlabel' => $tab === 'credit' ? $str('addct') : $str('addrpl'),
    'statcards' => $statcards,
    'tabs' => $tabs,
    'hasrows' => !empty($rows),
    'rows' => $rows,
    'showusi' => $showusi,
    'emptyicon' => $OUTPUT->pix_icon('i/checkedcircle', '', 'moodle', ['class' => 'empty-state-icon']),
    'emptyheading' => $str('empty_' . $emptykey . '_h'),
    'emptytext' => $str('empty_' . $emptykey . '_p'),
    'emptyurl' => (new moodle_url('/local/rtocompliance/rpl_edit.php', $emptyparams))->out(false),
    'emptybtn' => $str('empty_' . $emptykey . '_btn'),
    'emptytip' => $str('empty_' . $emptykey . '_tip'),
]);

echo $OUTPUT->footer();
