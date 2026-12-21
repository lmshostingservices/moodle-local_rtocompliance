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
 * RTO Compliance plugin — trainers.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
ini_set('memory_limit', '512M');

require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

// Safe mb_ wrappers — mb_strlen/mb_substr are uncatchable fatals if mbstring missing.
function local_rtocompliance_mb_strlen($s) {
    return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
}
function local_rtocompliance_mb_substr($s, $start, $len) {
    return function_exists('mb_substr') ? mb_substr($s, $start, $len) : substr($s, $start, $len);
}

/**
 * Safely decode the vocationalqualifications field for display.
 *
 * The field is a free-text textarea but may contain JSON objects/arrays
 * if populated via a TGA qualification lookup or data import (e.g.
 * {"code":"BSB50420","title":"Diploma of Business"}).
 * Returns a plain-text string ready for display, or '' on unrecoverable data.
 *
 * @param  string $raw  Raw DB value
 * @return array  ['text' => string, 'error' => bool]
 *   'error' is true only when the value is clearly corrupt/unreadable JSON.
 */
function local_rtocompliance_decode_vocqual(string $raw): array {
    $raw = trim($raw);
    if ($raw === '') {
        return ['text' => '', 'error' => false];
    }

    // Only attempt decode if it starts like a JSON value
    if ($raw[0] === '{' || $raw[0] === '[') {
        $decoded = @json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE || $decoded === null) {
            // Malformed JSON — the "funny text" case
            return ['text' => '', 'error' => true];
        }

        // Helper to format one qualification object
        $fmt = function ($item): string {
            if (is_string($item)) {
                return trim($item);
            }
            if (!is_array($item)) {
                return '';
            }
            $code  = trim($item['code'] ?? $item['qualcode'] ?? '');
            $title = trim($item['title'] ?? $item['qualname'] ?? $item['name'] ?? '');
            if ($code && $title) {
                return $code . ' — ' . $title;
            }
            return $code ?: $title;
        };

        // Array of quals vs single qual object
        if (isset($decoded[0]) || (is_array($decoded) && array_keys($decoded) === range(0, count($decoded) - 1))) {
            // Indexed array of qualification items
            $parts = array_filter(array_map($fmt, $decoded));
            $text  = implode('; ', $parts);
        } else {
            // Single associative object
            $text = $fmt($decoded);
        }

        if (trim($text) === '') {
            // JSON decoded OK but produced no readable text
            return ['text' => '', 'error' => true];
        }
        return ['text' => $text, 'error' => false];
    }

    // Plain text — return as-is
    return ['text' => $raw, 'error' => false];
}

admin_externalpage_setup('local_rtocompliance_trainers');
require_login();
require_capability('local/rtocompliance:managetrainers', context_system::instance());

// ── v4.4.20 HARDENING ─────────────────────────────────────────────────────────
// Production sites have debugdisplay=0, so any uncaught exception in the heavy
// stat queries or per-row rendering produces a blank 500 (chrome-error). This
// helper captures exceptions per-query so the page always renders, and the
// captured messages are surfaced to site admins below.
$rtoccapturederrors = [];
$rtocisadmin        = is_siteadmin();

/**
 * Run a count_records_sql safely. Returns int. Captures any exception for admins.
 * @param mixed $sql
 * @param mixed $params
 * @param mixed $label
 */
function local_rtocompliance_safe_count($sql, $params, $label) {
    global $DB, $rtoccapturederrors;
    try {
        return (int)$DB->count_records_sql($sql, $params);
    } catch (\Throwable $e) {
        $rtoccapturederrors[] = '[' . $label . '] ' . $e->getMessage();
        return 0;
    }
}

// ── Optional schema repair: re-runs critical column-add blocks idempotently.
// Triggered by ?rtocrepair=1&sesskey=... by a site admin. Safe — every
// add_field is guarded by field_exists().
$rtocrepair = optional_param('rtocrepair', 0, PARAM_INT);
if ($rtocrepair && $rtocisadmin && confirm_sesskey()) {
    $dbman = $DB->get_manager();
    $repairs = [];
    try {
        $tbl = new xmldb_table('local_rtocompliance_trainers');
        $colstoensure = [
            ['taeexpirydate', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'taedateachieved'],
            ['industrycurrencydate', XMLDB_TYPE_INTEGER, '10', null, null, null, null, null],
            ['industrycurrencyevidence', XMLDB_TYPE_CHAR, '255', null, null, null, null, null],
            ['wwccnumber', XMLDB_TYPE_CHAR, '30', null, null, null, null, null],
            ['policecheckexpiry', XMLDB_TYPE_INTEGER, '10', null, null, null, null, null],
            ['policecheckstatus', XMLDB_TYPE_CHAR, '20', null, null, null, null, null],
            ['scopenotes', XMLDB_TYPE_TEXT, null, null, null, null, null, null],
            ['industryexperienceyears', XMLDB_TYPE_INTEGER, '3', null, null, null, null, null],
            ['llncapability', XMLDB_TYPE_CHAR, '100', null, null, null, null, null],
            ['vetcurrencyyears', XMLDB_TYPE_INTEGER, '3', null, null, null, null, null],
            ['vetcurrencydate', XMLDB_TYPE_INTEGER, '10', null, null, null, null, null],
            ['credentialrole', XMLDB_TYPE_TEXT, null, null, null, null, null, null],
            ['managersignoffdate', XMLDB_TYPE_INTEGER, '10', null, null, null, null, null],
        ];
        foreach ($colstoensure as $c) {
            $f = new xmldb_field($c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $c[7]);
            if (!$dbman->field_exists($tbl, $f)) {
                $dbman->add_field($tbl, $f);
                $repairs[] = get_string('trs_repair_added', 'local_rtocompliance', $c[0]);
            }
        }
        // OPcache reset if available — fixes stale-bytecode 500s after deploy.
        if (function_exists('opcache_reset')) {
            @opcache_reset();
            $repairs[] = get_string('trs_repair_opcache', 'local_rtocompliance');
        }
    } catch (\Throwable $e) {
        $repairs[] = get_string('trs_repair_error', 'local_rtocompliance', $e->getMessage());
    }
    redirect(
        new moodle_url('/local/rtocompliance/trainers.php'),
        get_string(
            'trs_repair_done',
            'local_rtocompliance',
            empty($repairs) ? get_string('trs_repair_nochanges', 'local_rtocompliance') : implode('; ', $repairs)
        ),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$action  = optional_param('action', '', PARAM_ALPHA);
$id      = optional_param('id', 0, PARAM_INT);
$page    = optional_param('page', 0, PARAM_INT);
$perpage = optional_param('perpage', 25, PARAM_INT);
$status  = optional_param('status', '', PARAM_ALPHA);
// SORT: clickable Name column header.
$sort    = optional_param('sort', 'name', PARAM_ALPHA);
$sortdir = optional_param('sortdir', 'asc', PARAM_ALPHA);
if (!in_array($sort, ['name'], true)) {
    $sort = 'name';
}
if (!in_array($sortdir, ['asc', 'desc'], true)) {
    $sortdir = 'asc';
}

// ---- Import Moodle teachers with no RTO profile ----
if ($action === 'importtrainers' && confirm_sesskey()) {
    require_sesskey();

    $unregistered = $DB->get_records_sql(
        "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email,
                u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
         FROM {user} u
         JOIN {role_assignments} ra ON ra.userid = u.id
         JOIN {role} r ON r.id = ra.roleid
         WHERE r.shortname IN ('editingteacher', 'teacher', 'manager')
           AND u.deleted = 0 AND u.suspended = 0 AND u.id > 1
           AND NOT EXISTS (
               SELECT 1 FROM {local_rtocompliance_trainers} t WHERE t.userid = u.id
           )
         ORDER BY u.lastname, u.firstname"
    );

    $now = time();
    $imported = 0;
    foreach ($unregistered as $teacher) {
        if ($DB->record_exists('local_rtocompliance_trainers', ['userid' => $teacher->id])) {
            continue;
        }
        $rec = new stdClass();
        $rec->userid            = $teacher->id;
        $rec->cpdhours          = 0;
        $rec->wwccstatus        = 'pending';
        $rec->policecheckstatus = 'pending';
        $rec->managersignoff    = 0;
        $rec->compliancestatus  = 'pending';
        $rec->timecreated       = $now;
        $rec->timemodified      = $now;
        $DB->insert_record('local_rtocompliance_trainers', $rec);
        $imported++;
    }

    redirect(
        new moodle_url('/local/rtocompliance/trainers.php'),
        get_string('trainers_imported', 'local_rtocompliance', ['imported' => $imported]),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->set_url(new moodle_url('/local/rtocompliance/trainers.php', ['page' => $page, 'perpage' => $perpage, 'status' => $status, 'sort' => $sort, 'sortdir' => $sortdir]));
$PAGE->set_title(get_string('trainers', 'local_rtocompliance'));
$PAGE->set_heading(get_string('trainers', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('trainers', 'local_rtocompliance'), null, null, 'trainers');

// ---- Detect Moodle teachers without an RTO compliance profile ----
try {
    $unregisteredteachers = $DB->get_records_sql(
        "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email,
                u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
           FROM {user} u
           JOIN {role_assignments} ra ON ra.userid = u.id
           JOIN {role} r ON r.id = ra.roleid
          WHERE r.shortname IN ('editingteacher', 'teacher', 'manager')
            AND u.deleted = 0 AND u.suspended = 0 AND u.id > 1
            AND NOT EXISTS (
                SELECT 1 FROM {local_rtocompliance_trainers} t WHERE t.userid = u.id
            )
          ORDER BY u.lastname, u.firstname"
    );
} catch (\Throwable $e) {
    $unregisteredteachers = [];
    $rtoccapturederrors[] = '[unregistered_teachers] ' . $e->getMessage();
}
$ctx = [
    'addurl' => (new moodle_url('/local/rtocompliance/trainer_edit.php'))->out(false),
];
if (!empty($unregisteredteachers)) {
    $count = count($unregisteredteachers);
    $ctx['hasunregistered'] = true;
    $ctx['unregisteredheading'] = get_string($count > 1 ? 'trs_unreg_many' : 'trs_unreg_one', 'local_rtocompliance', $count);
    $ctx['unregistered'] = [];
    foreach ($unregisteredteachers as $t) {
        $ctx['unregistered'][] = ['label' => fullname($t) . ' (' . $t->email . ')'];
    }
    $ctx['importurl'] = (new moodle_url(
        '/local/rtocompliance/trainers.php',
        [
            'action'  => 'importtrainers',
            'sesskey' => sesskey(),
        ]
    ))->out(false);
    $ctx['importlabel'] = get_string($count > 1 ? 'trs_import_many' : 'trs_import_one', 'local_rtocompliance', $count);
}

// ── Quick Statistics cards ────────────────────────────────────────────────────
$now30      = strtotime('+30 days');
$tmpnow        = time();
try {
    $totalt = (int)$DB->count_records('local_rtocompliance_trainers');
} catch (\Throwable $e) {
    $totalt = 0;
    $rtoccapturederrors[] = '[total] ' . $e->getMessage();
}
// TAE status based on taeexpirydate (not nextreviewdate which is for general credential review)
$currentt  = local_rtocompliance_safe_count(
    "SELECT COUNT(*) FROM {local_rtocompliance_trainers} WHERE taecredential != '' AND taecredential != 'Working Towards' AND (taeexpirydate IS NULL OR taeexpirydate = 0 OR taeexpirydate >= :now)",
    ['now' => $tmpnow],
    'tae_current'
);
$expiringt = local_rtocompliance_safe_count(
    "SELECT COUNT(*) FROM {local_rtocompliance_trainers} WHERE taecredential != '' AND taecredential != 'Working Towards' AND taeexpirydate IS NOT NULL AND taeexpirydate != 0 AND taeexpirydate >= :now AND taeexpirydate < :d30",
    ['now' => $tmpnow, 'd30' => $now30],
    'tae_expiring'
);
$expiredt  = local_rtocompliance_safe_count(
    "SELECT COUNT(*) FROM {local_rtocompliance_trainers} WHERE taecredential != '' AND taecredential != 'Working Towards' AND taeexpirydate IS NOT NULL AND taeexpirydate != 0 AND taeexpirydate < :now",
    ['now' => $tmpnow],
    'tae_expired'
);
$missingt  = count($unregisteredteachers);
$tae116t   = local_rtocompliance_safe_count("SELECT COUNT(*) FROM {local_rtocompliance_trainers} WHERE taecredential LIKE :tae", ['tae' => '%TAE40116%'], 'tae116');
$tae122t   = local_rtocompliance_safe_count("SELECT COUNT(*) FROM {local_rtocompliance_trainers} WHERE taecredential LIKE :tae", ['tae' => '%TAE40122%'], 'tae122');
$tae110t   = local_rtocompliance_safe_count("SELECT COUNT(*) FROM {local_rtocompliance_trainers} WHERE taecredential LIKE :tae", ['tae' => '%TAE40110%'], 'tae110');
$notaet    = local_rtocompliance_safe_count("SELECT COUNT(*) FROM {local_rtocompliance_trainers} WHERE taecredential IS NULL OR taecredential = '' OR taecredential = 'Working Towards'", [], 'tae_missing');
try {
    $wwcct = (int)$DB->count_records('local_rtocompliance_trainers', ['wwccstatus' => 'current']);
} catch (\Throwable $e) {
    $wwcct = 0;
    $rtoccapturederrors[] = '[wwcc] ' . $e->getMessage();
}

$statcardshtml = local_rtocompliance_render_stat_cards([
    [
        'label' => get_string('trainers_card1', 'local_rtocompliance'),
        'value' => $totalt,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('users'),
        'tip' => get_string('trainers_card1_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card2', 'local_rtocompliance'),
        'value' => $currentt,
        'color' => 'green',
        'icon' => local_rtocompliance_stat_icon('check'),
        'tip' => get_string('trainers_card2_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card3', 'local_rtocompliance'),
        'value' => $expiringt,
        'color' => $expiringt > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('clock'),
        'tip' => get_string('trainers_card3_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card4', 'local_rtocompliance'),
        'value' => $expiredt,
        'color' => $expiredt > 0 ? 'rose' : 'green',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('trainers_card4_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card5', 'local_rtocompliance'),
        'value' => $notaet,
        'color' => $notaet > 0 ? 'rose' : 'green',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('trainers_card5_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card6', 'local_rtocompliance'),
        'value' => $missingt,
        'color' => $missingt > 0 ? 'amber' : 'green',
        'icon' => local_rtocompliance_stat_icon('user'),
        'tip' => get_string('trainers_card6_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card7', 'local_rtocompliance'),
        'value' => $tae116t,
        'color' => 'purple',
        'icon' => local_rtocompliance_stat_icon('book'),
        'tip' => get_string('trainers_card7_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card8', 'local_rtocompliance'),
        'value' => $tae122t,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('book'),
        'tip' => get_string('trainers_card8_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card9', 'local_rtocompliance'),
        'value' => $tae110t,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('book'),
        'tip' => get_string('trainers_card9_tip', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('trainers_card10', 'local_rtocompliance'),
        'value' => $wwcct,
        'color' => $wwcct > 0 ? 'green' : 'amber',
        'icon' => local_rtocompliance_stat_icon('shield'),
        'tip' => get_string('trainers_card10_tip', 'local_rtocompliance'),
    ],
], 'stats-cards mb-4');
$ctx['statcards'] = $statcardshtml;
$ctx['statusoptions'] = [];
foreach (
    [
        '' => get_string('all'),
        'current' => get_string('status_current', 'local_rtocompliance'),
        'expiring' => get_string('status_expiring', 'local_rtocompliance'),
        'expired' => get_string('status_expired', 'local_rtocompliance'),
        'policyapproved' => get_string('trs_filter_policy', 'local_rtocompliance'),
    ] as $optvalue => $optlabel
) {
    $ctx['statusoptions'][] = [
        'optvalue' => $optvalue,
        'optlabel' => $optlabel,
        'selected' => $optvalue === '' ? empty($status) : $status === $optvalue,
    ];
}

$sql = "SELECT t.*, u.firstname, u.lastname, u.email, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
        FROM {local_rtocompliance_trainers} t
        JOIN {user} u ON u.id = t.userid";

$params = [];
// FIX: countsql must JOIN {user} to exclude orphaned trainer records (userid
// no longer in the users table). Previously the JOIN was missing, causing the
// paging bar to show inflated page counts whenever trainer records outlive
// their associated Moodle user accounts.
$countsql = "SELECT COUNT(*) FROM {local_rtocompliance_trainers} t
              JOIN {user} u ON u.id = t.userid";

if (!empty($status)) {
    $now = time();
    $thirtydays = strtotime('+30 days');

    if ($status === 'current') {
        $sql .= " WHERE t.taecredential != '' AND t.taecredential != 'Working Towards' AND (t.taeexpirydate IS NULL OR t.taeexpirydate = 0 OR t.taeexpirydate >= :now)";
        $countsql .= " WHERE t.taecredential != '' AND t.taecredential != 'Working Towards' AND (t.taeexpirydate IS NULL OR t.taeexpirydate = 0 OR t.taeexpirydate >= :now)";
        $params['now'] = $now;
    } else if ($status === 'expiring') {
        $sql .= " WHERE t.taecredential != '' AND t.taecredential != 'Working Towards' AND t.taeexpirydate IS NOT NULL AND t.taeexpirydate != 0 AND t.taeexpirydate >= :now AND t.taeexpirydate < :thirtydays";
        $countsql .= " WHERE t.taecredential != '' AND t.taecredential != 'Working Towards' AND t.taeexpirydate IS NOT NULL AND t.taeexpirydate != 0 AND t.taeexpirydate >= :now AND t.taeexpirydate < :thirtydays";
        $params['now'] = $now;
        $params['thirtydays'] = $thirtydays;
    } else if ($status === 'expired') {
        $sql .= " WHERE t.taecredential != '' AND t.taecredential != 'Working Towards' AND t.taeexpirydate IS NOT NULL AND t.taeexpirydate != 0 AND t.taeexpirydate < :now";
        $countsql .= " WHERE t.taecredential != '' AND t.taecredential != 'Working Towards' AND t.taeexpirydate IS NOT NULL AND t.taeexpirydate != 0 AND t.taeexpirydate < :now";
        $params['now'] = $now;
    } else if ($status === 'policyapproved') {
        // FIX-TRAINERS-FILTER: "Credential Policy Approved" shows trainers who have been
        // explicitly signed off under the RTO's Credential Policy (managersignoff is set).
        // These trainers may have expired TGA credentials but are still authorised to deliver.
        // FIX-MISSING-TAE-FILTER: Trainers with NO TAE credential (or "Working Towards")
        // must NOT appear under this filter — "Approved" implies they have at least a credential
        // that the RTO has authorised via policy. Missing TAE belongs in the "Missing" view only.
        $sql .= " WHERE t.managersignoff IS NOT NULL AND t.managersignoff <> 0"
              . " AND t.taecredential IS NOT NULL AND t.taecredential != '' AND t.taecredential != 'Working Towards'";
        $countsql .= " WHERE t.managersignoff IS NOT NULL AND t.managersignoff <> 0"
                   . " AND t.taecredential IS NOT NULL AND t.taecredential != '' AND t.taecredential != 'Working Towards'";
    }
}
$totalcount = local_rtocompliance_safe_count($countsql, $params, 'totalcount');

$sortsqldir = ($sortdir === 'desc') ? 'DESC' : 'ASC';
$sql .= " ORDER BY u.lastname $sortsqldir, u.firstname $sortsqldir";

try {
    $trainers = $DB->get_records_sql($sql, $params, $page * $perpage, $perpage);
} catch (\Throwable $e) {
    $trainers = [];
    $rtoccapturederrors[] = '[trainers_fetch] ' . $e->getMessage();
}

// Trainer/Assessor role badges with ASQA practice guide tooltips (full descriptions per ASQA
// Trainer & Assessor Qualifications Practice Guide and Standards for RTOs 2015 / 2025 Standard 3).
$roletips = [];
foreach (['1A', '1B', '1C', '1D', '1E', '2A', '2B', '2C', '3A', '3B'] as $rolecode) {
    $rolekey = 'trs_role_' . strtolower($rolecode);
    $roletips[$rolecode] = implode("\n\n", [
        get_string($rolekey . '_title', 'local_rtocompliance'),
        get_string($rolekey . '_p1', 'local_rtocompliance'),
        get_string($rolekey . '_p2', 'local_rtocompliance'),
        get_string($rolekey . '_ref', 'local_rtocompliance'),
    ]);
}
$notset = get_string('trs_notset', 'local_rtocompliance');

$rows = [];
foreach ($trainers as $trainer) {
    try {
        // TAE STATUS CALCULATION - CRITICAL LOGIC (v3.7.42).
        // Status under TGA is calculated from the TAE qualification ONLY — not from
        // nextreviewdate, CPD hours, industry currency or credential policy.
        // TAE status = "Current" if the TAE expiry date is empty (no expiry) or in the future.
        $now = time();
        $thirtydays = strtotime('+30 days');
        $displaystatus = 'current';
        $statusdebug = [];

        $hastaecredential = !empty($trainer->taecredential) && $trainer->taecredential !== 'Working Towards';
        $taeexpirydate = isset($trainer->taeexpirydate) ? $trainer->taeexpirydate : null;

        $statusdebug['tae_credential'] = $trainer->taecredential ?: $notset;
        $statusdebug['tae_date_achieved'] = $trainer->taedateachieved ? userdate($trainer->taedateachieved, '%d %b %Y') : $notset;
        $statusdebug['tae_expiry_date'] = $taeexpirydate
            ? userdate($taeexpirydate, '%d %b %Y')
            : get_string('trs_noexpiry', 'local_rtocompliance');
        $statusdebug['next_review_date'] = $trainer->nextreviewdate ? userdate($trainer->nextreviewdate, '%d %b %Y') : $notset;
        $statusdebug['today'] = userdate($now, '%d %b %Y');

        // FIX-TAE-VERSION: TAE40110 and TAE40116 are superseded qualifications under ASQA.
        // Only TAE40122 (the 2022 version) is the current accepted standard.
        $supersededtaeversions = ['TAE40110', 'TAE40116'];

        if (!$hastaecredential) {
            $displaystatus = 'missing';
            $statusdebug['calculation'] = get_string('trs_calc_missing', 'local_rtocompliance');
        } else if (in_array($trainer->taecredential, $supersededtaeversions)) {
            $displaystatus = 'expired';
            $statusdebug['calculation'] = get_string('trs_calc_superseded', 'local_rtocompliance', $trainer->taecredential);
        } else if ($taeexpirydate === null || $taeexpirydate === 0) {
            $displaystatus = 'current';
            $statusdebug['calculation'] = get_string('trs_calc_noexpiry', 'local_rtocompliance');
        } else if ($taeexpirydate >= $now) {
            if ($taeexpirydate < $thirtydays) {
                $displaystatus = 'expiring';
                $statusdebug['calculation'] = get_string('trs_calc_expiring', 'local_rtocompliance', userdate($taeexpirydate, '%d %b %Y'));
            } else {
                $displaystatus = 'current';
                $statusdebug['calculation'] = get_string('trs_calc_current', 'local_rtocompliance', userdate($taeexpirydate, '%d %b %Y'));
            }
        } else {
            $displaystatus = 'expired';
            $statusdebug['calculation'] = get_string('trs_calc_expired', 'local_rtocompliance', userdate($taeexpirydate, '%d %b %Y'));
        }

        $debugtooltip = implode("\n", [
            get_string('trs_dbg_title', 'local_rtocompliance'),
            '========================',
            get_string('trs_dbg_credential', 'local_rtocompliance', $statusdebug['tae_credential']),
            get_string('trs_dbg_achieved', 'local_rtocompliance', $statusdebug['tae_date_achieved']),
            get_string('trs_dbg_expiry', 'local_rtocompliance', $statusdebug['tae_expiry_date']),
            get_string('trs_dbg_review', 'local_rtocompliance', $statusdebug['next_review_date']),
            get_string('trs_dbg_today', 'local_rtocompliance', $statusdebug['today']),
            '------------------------',
            get_string('trs_dbg_calc', 'local_rtocompliance', $statusdebug['calculation']),
            get_string('trs_dbg_result', 'local_rtocompliance', strtoupper($displaystatus)),
        ]);

        $credentialpolicy = !empty($trainer->managersignoff) ? 'approved' : 'notapproved';
        $currencycount = $DB->count_records('local_rtocompliance_trainer_currency', ['trainerid' => $trainer->id]);

        $row = [
            'name' => fullname($trainer),
            'email' => $trainer->email,
            'taeachieved' => !empty($trainer->taedateachieved) ? userdate($trainer->taedateachieved, '%d %b %Y') : '-',
            'cpd' => get_string('trs_pts', 'local_rtocompliance', $trainer->cpdhours),
            'nextreview' => $trainer->nextreviewdate ? userdate($trainer->nextreviewdate, '%d %b %Y') : '-',
        ];

        // Industry Currency — show industrycurrencydate from trainer record.
        if (!empty($trainer->industrycurrencydate)) {
            $row['currency'] = [
                'label' => userdate($trainer->industrycurrencydate, '%d %b %Y'),
                'badgeclass' => 'badge trs-bg-green',
                'tip' => get_string('trs_currency_date_t', 'local_rtocompliance'),
            ];
        } else if ($currencycount > 0) {
            $row['currency'] = [
                'label' => get_string('trs_activities', 'local_rtocompliance', $currencycount),
                'badgeclass' => 'badge trs-bg-grey',
                'tip' => get_string('trs_currency_count_t', 'local_rtocompliance'),
            ];
        } else {
            $row['currency'] = [
                'label' => get_string('trs_none', 'local_rtocompliance'),
                'badgeclass' => 'badge badge-warning trs-bg-amber',
                'tip' => get_string('trs_currency_none_t', 'local_rtocompliance'),
            ];
        }

        $row['roles'] = [];
        if (!empty($trainer->credentialrole)) {
            foreach (array_filter(array_map('trim', explode(',', $trainer->credentialrole))) as $r) {
                $row['roles'][] = ['code' => $r, 'tip' => $roletips[$r] ?? $r];
            }
        }
        $row['hasroles'] = !empty($row['roles']);

        if (!empty($trainer->vocationalqualifications)) {
            $vocresult = local_rtocompliance_decode_vocqual($trainer->vocationalqualifications);
            if ($vocresult['error'] || trim($vocresult['text']) === '') {
                $row['vocerror'] = true;
            } else {
                $displaytext = $vocresult['text'];
                $row['voc'] = [
                    'short' => local_rtocompliance_mb_strlen($displaytext) > 60
                        ? local_rtocompliance_mb_substr($displaytext, 0, 60) . '…'
                        : $displaytext,
                    'full' => $displaytext,
                ];
            }
        }

        $row['signoffapproved'] = $credentialpolicy === 'approved';
        if ($credentialpolicy === 'approved' && !empty($trainer->managersignoffdate)) {
            $row['signoffdate'] = userdate($trainer->managersignoffdate, '%d %b %Y');
        }

        // Units being delivered (truncated for table readability).
        if (!empty($trainer->scopenotes)) {
            $row['scope'] = [
                'short' => local_rtocompliance_mb_strlen($trainer->scopenotes) > 60
                    ? local_rtocompliance_mb_substr($trainer->scopenotes, 0, 60) . '…'
                    : $trainer->scopenotes,
                'full' => $trainer->scopenotes,
            ];
        }

        // LLN Capability.
        if (!empty($trainer->llncapability) && $trainer->llncapability !== 'na') {
            $llnlabels = [
                'ACSF 1-2'  => get_string('trs_lln_12', 'local_rtocompliance'),
                'ACSF 3'    => get_string('trs_lln_3', 'local_rtocompliance'),
                'ACSF 4-5'  => get_string('trs_lln_45', 'local_rtocompliance'),
                'qualified' => get_string('trs_lln_qualified', 'local_rtocompliance'),
                'trained'   => get_string('trs_lln_trained', 'local_rtocompliance'),
            ];
            $row['lln'] = $llnlabels[$trainer->llncapability] ?? $trainer->llncapability;
        } else if (!empty($trainer->llncapability) && $trainer->llncapability === 'na') {
            $row['llnna'] = true;
        }

        if (!empty($trainer->vetcurrencydate)) {
            $row['vetcurrency'] = userdate($trainer->vetcurrencydate, '%d %b %Y');
        }

        // Status with debug tooltip. FIX-TRAINERS-BADGE: expired under TGA but approved under
        // the Credential Policy uses amber styling; missing TAE is styled as expired.
        $statusclass = 'trainer-status ' . $displaystatus;
        if ($displaystatus === 'expired' && $credentialpolicy === 'approved') {
            $statusclass = 'trainer-status expired-policy';
        } else if ($displaystatus === 'missing') {
            $statusclass = 'trainer-status expired';
        }
        $statuslabel = $displaystatus === 'missing'
            ? get_string('trs_status_missing', 'local_rtocompliance')
            : ucfirst($displaystatus);
        if ($displaystatus === 'expired' && $credentialpolicy === 'approved') {
            $statuslabel = get_string('trs_status_expiredpolicy', 'local_rtocompliance');
        }
        $row['statusclass'] = $statusclass;
        $row['statuslabel'] = $statuslabel;
        $row['debugtip'] = $debugtooltip;

        if (!empty($trainer->taecredential)) {
            $row['tae'] = [
                'short' => local_rtocompliance_mb_strlen($trainer->taecredential) > 30
                    ? local_rtocompliance_mb_substr($trainer->taecredential, 0, 30) . '…'
                    : $trainer->taecredential,
                'full' => $trainer->taecredential,
            ];
        }

        // Edit / Delete: hidden delete form (JS submits it on confirm) + menu button.
        $row['editurl'] = (new moodle_url('/local/rtocompliance/trainer_edit.php', ['id' => $trainer->id]))->out(false);
        $row['delformid'] = 'rtoc-del-t-' . (int)$trainer->id;
        $row['trainerid'] = (int)$trainer->id;
        $rows[] = $row;
    } catch (\Throwable $e) {
        $rtoccapturederrors[] = '[row id=' . (int)($trainer->id ?? 0) . '] ' . $e->getMessage();
        $rows[] = [
            'failed' => true,
            'failtext' => get_string('trs_rowfailed', 'local_rtocompliance', fullname($trainer) ?: ('id=' . (int)($trainer->id ?? 0)))
                . ($rtocisadmin ? ' — ' . $e->getMessage() : ''),
        ];
    }
}

// Surface captured errors to site admins so prod (debugdisplay=0) is debuggable.
if ($rtocisadmin && !empty($rtoccapturederrors)) {
    $ctx['hasdiagnostics'] = true;
    $ctx['diagnostics'] = array_map(function ($err) {
        return ['message' => $err];
    }, $rtoccapturederrors);
    $ctx['repairurl'] = (new moodle_url(
        '/local/rtocompliance/trainers.php',
        ['rtocrepair' => 1, 'sesskey' => sesskey()]
    ))->out(false);
}

$ctx['hastrainers'] = !empty($trainers);
$ctx['rows'] = $rows;
$trainernamenextdir = ($sort === 'name' && $sortdir === 'asc') ? 'desc' : 'asc';
$ctx['namesorturl'] = (new moodle_url(
    '/local/rtocompliance/trainers.php',
    [
        'page' => 0, 'perpage' => $perpage, 'status' => $status,
        'sort' => 'name', 'sortdir' => $trainernamenextdir,
    ]
))->out(false);
$ctx['sortasc'] = $sort === 'name' && $sortdir === 'asc';
$ctx['sortdesc'] = $sort === 'name' && $sortdir === 'desc';
$ctx['deleteaction'] = (new moodle_url('/local/rtocompliance/trainer_edit.php'))->out(false);
$ctx['sesskey'] = sesskey();
$ctx['pagingbar'] = $trainers ? $OUTPUT->paging_bar($totalcount, $page, $perpage, $PAGE->url) : '';

echo $OUTPUT->render_from_template('local_rtocompliance/trainers', $ctx);

// Trainers page JS (action menu + role-badge tooltips), loaded as an AMD module (CSP-safe).
$PAGE->requires->js_call_amd('local_rtocompliance/trainers', 'init');

echo $OUTPUT->footer();
