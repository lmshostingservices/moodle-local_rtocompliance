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
                $repairs[] = 'Added column ' . $c[0];
            }
        }
        // OPcache reset if available — fixes stale-bytecode 500s after deploy.
        if (function_exists('opcache_reset')) {
            @opcache_reset();
            $repairs[] = 'OPcache reset';
        }
    } catch (\Throwable $e) {
        $repairs[] = 'REPAIR ERROR: ' . $e->getMessage();
    }
    redirect(
        new moodle_url('/local/rtocompliance/trainers.php'),
        'Schema repair complete: ' . (empty($repairs) ? 'no changes needed' : implode('; ', $repairs)),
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

echo html_writer::start_div('trainers-container');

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
if (!empty($unregisteredteachers)) {
    $importurl = new moodle_url(
        '/local/rtocompliance/trainers.php',
        [
            'action'  => 'importtrainers',
            'sesskey' => sesskey(),
        ]
    );
    $count = count($unregisteredteachers);

    echo html_writer::start_div('alert alert-info');
    echo html_writer::tag(
        'strong',
        $count . ' Moodle teacher' . ($count > 1 ? 's have' : ' has') . ' no RTO compliance profile yet.'
    );
    echo html_writer::tag(
        'p',
        'These Moodle users hold an editing teacher, teacher, or manager role in at least one course '
            . 'but have not been added to the Trainer Register. They are invisible in the trainer list below.'
    );
    echo html_writer::start_tag('ul');
    foreach ($unregisteredteachers as $t) {
        echo html_writer::tag('li', fullname($t) . ' (' . $t->email . ')');
    }
    echo html_writer::end_tag('ul');
    echo html_writer::link(
        $importurl->out(false),
        'Import ' . $count . ' Moodle Teacher' . ($count > 1 ? 's' : '') . ' as RTO Trainer Profile' . ($count > 1 ? 's' : ''),
        ['class' => 'btn btn-info', 'title' => 'Create RTO trainer profiles for these Moodle teachers so they appear in the register']
    );
    echo html_writer::end_div();
}

echo html_writer::start_div('trainers-header');
echo html_writer::tag('h2', get_string('trainers', 'local_rtocompliance'));
echo html_writer::link(
    new moodle_url('/local/rtocompliance/trainer_edit.php'),
    get_string('add_trainer', 'local_rtocompliance'),
    ['class' => 'btn btn-primary', 'title' => 'Add a new trainer or assessor profile to the register']
);
echo html_writer::end_div();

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

echo html_writer::start_div('stats-cards', ['style' => 'margin-bottom: 24px;']);
foreach (
    [
    ['label' => 'Total Trainer Profiles', 'value' => $totalt, 'color' => 'blue', 'icon' => local_rtocompliance_stat_icon('users'), 'tip' => 'The total number of trainers and assessors on your register.'],
    ['label' => 'TAE Current', 'value' => $currentt, 'color' => 'green', 'icon' => local_rtocompliance_stat_icon('check'), 'tip' => 'Trainers whose TAE (the trainer teaching qualification) is current and not expired.'],
    ['label' => 'TAE Expiring in 30 Days', 'value' => $expiringt, 'color' => $expiringt > 0 ? 'amber' : 'green', 'icon' => local_rtocompliance_stat_icon('clock'), 'tip' => 'Trainers whose TAE (the trainer teaching qualification) expires within the next 30 days. Plan to renew these soon.'],
    ['label' => 'TAE Expired', 'value' => $expiredt, 'color' => $expiredt > 0 ? 'rose' : 'green', 'icon' => local_rtocompliance_stat_icon('alert'), 'tip' => 'Trainers whose TAE (the trainer teaching qualification) has passed its expiry date. Check each one before they train or assess.'],
    ['label' => 'Missing TAE Credential', 'value' => $notaet, 'color' => $notaet > 0 ? 'rose' : 'green', 'icon' => local_rtocompliance_stat_icon('alert'), 'tip' => 'Trainers with no TAE (the trainer teaching qualification) recorded, or still working towards it. Add their qualification details.'],
    ['label' => 'Moodle Teachers Without Profile', 'value' => $missingt, 'color' => $missingt > 0 ? 'amber' : 'green', 'icon' => local_rtocompliance_stat_icon('user'), 'tip' => 'Moodle teachers who have no trainer profile yet. Import them so they appear on the register.'],
    ['label' => 'TAE40116 Qualified', 'value' => $tae116t, 'color' => 'purple', 'icon' => local_rtocompliance_stat_icon('book'), 'tip' => 'Trainers holding the TAE40116 teaching qualification (a superseded version; TAE40122 is the current one).'],
    ['label' => 'TAE40122 Qualified', 'value' => $tae122t, 'color' => 'blue', 'icon' => local_rtocompliance_stat_icon('book'), 'tip' => 'Trainers holding the TAE40122 teaching qualification, which is the current accepted version.'],
    ['label' => 'TAE40110 Qualified', 'value' => $tae110t, 'color' => 'blue', 'icon' => local_rtocompliance_stat_icon('book'), 'tip' => 'Trainers holding the TAE40110 teaching qualification (a superseded version; TAE40122 is the current one).'],
    ['label' => 'WWCC Cleared', 'value' => $wwcct, 'color' => $wwcct > 0 ? 'green' : 'amber', 'icon' => local_rtocompliance_stat_icon('shield'), 'tip' => 'Trainers with a current Working With Children Check (WWCC).'],
    ] as $s
) {
    echo html_writer::start_div('stat-card stat-' . $s['color'], ['title' => $s['tip']]);
    echo '<div class="stat-icon-wrap">' . $s['icon'] . '</div>';
    echo html_writer::start_div('stat-info');
    echo html_writer::tag('span', $s['value'], ['class' => 'stat-number']);
    echo html_writer::tag('span', $s['label'], ['class' => 'stat-label']);
    echo html_writer::end_div();
    echo html_writer::end_div();
}
echo html_writer::end_div();

echo html_writer::start_tag('form', ['method' => 'get', 'class' => 'mb-3']);
echo html_writer::start_div('form-inline');
echo html_writer::tag('label', get_string('filterbystatus', 'local_rtocompliance'), ['class' => 'mr-2']);
echo html_writer::start_tag('select', ['name' => 'status', 'class' => 'form-control mr-2', 'onchange' => 'this.form.submit()']);
$allattr = ['value' => ''];
if (empty($status)) {
    $allattr['selected'] = 'selected';
}
echo html_writer::tag('option', get_string('all'), $allattr);

$currentattr = ['value' => 'current'];
if ($status === 'current') {
    $currentattr['selected'] = 'selected';
}
echo html_writer::tag('option', get_string('status_current', 'local_rtocompliance'), $currentattr);

$expiringattr = ['value' => 'expiring'];
if ($status === 'expiring') {
    $expiringattr['selected'] = 'selected';
}
echo html_writer::tag('option', get_string('status_expiring', 'local_rtocompliance'), $expiringattr);

$expiredattr = ['value' => 'expired'];
if ($status === 'expired') {
    $expiredattr['selected'] = 'selected';
}
echo html_writer::tag('option', get_string('status_expired', 'local_rtocompliance'), $expiredattr);

$policyattr = ['value' => 'policyapproved'];
if ($status === 'policyapproved') {
    $policyattr['selected'] = 'selected';
}
echo html_writer::tag('option', 'Credential Policy Approved', $policyattr);
echo html_writer::end_tag('select');
echo html_writer::end_div();
echo html_writer::end_tag('form');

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

// ── Surface captured errors to site admins so prod (debugdisplay=0) is debuggable.
if ($rtocisadmin && !empty($rtoccapturederrors)) {
    echo html_writer::start_div('alert alert-danger', ['style' => 'margin-bottom:12px;']);
    echo html_writer::tag('strong', 'Diagnostic info (visible to site admins only):');
    echo html_writer::start_tag('ul', ['style' => 'margin:6px 0 6px 18px;font-family:monospace;font-size:12px;']);
    foreach ($rtoccapturederrors as $err) {
        echo html_writer::tag('li', s($err));
    }
    echo html_writer::end_tag('ul');
    $repairurl = new moodle_url(
        '/local/rtocompliance/trainers.php',
        ['rtocrepair' => 1, 'sesskey' => sesskey()]
    );
    echo html_writer::tag(
        'p',
        'If errors mention a missing column, click ' .
            html_writer::link(
                $repairurl->out(false),
                'Repair schema',
                ['class' => 'btn btn-sm btn-warning', 'title' => 'Add any missing database columns and reset the code cache']
            ) .
            ' to add any missing columns and reset OPcache.'
    );
    echo html_writer::end_div();
}

if ($trainers) {
    echo html_writer::tag(
        'div',
        html_writer::tag('strong', 'Note: ') .
            'A TAE credential may show as <strong>Expired</strong> under TGA yet the trainer may still be approved to deliver and assess under your RTO\'s Credential Policy. ' .
            'Always check the <strong>Status under Credential Policy</strong> column and verify against your Credential Policy document before making staffing decisions.',
        ['class' => 'alert alert-info', 'style' => 'margin-bottom: 12px;']
    );
    echo '<div class="rtoc-table-wrapper" style="overflow-x:auto;">';
    echo html_writer::start_tag('table', ['class' => 'trainers-table']);
    echo html_writer::start_tag('thead');
    echo html_writer::start_tag('tr');
    // Sortable Name column header.
    $trainernamenextdir = ($sort === 'name' && $sortdir === 'asc') ? 'desc' : 'asc';
    $trainernamesorturl = new moodle_url(
        '/local/rtocompliance/trainers.php',
        [
            'page' => 0, 'perpage' => $perpage, 'status' => $status,
            'sort' => 'name', 'sortdir' => $trainernamenextdir,
        ]
    );
    $trainernamearrow = ($sort === 'name')
        ? ($sortdir === 'asc'
            ? ' <svg style="width:10px;height:10px;vertical-align:middle" viewBox="0 0 10 10"><path d="M5 2L9 8H1z" fill="currentColor"/></svg>'
            : ' <svg style="width:10px;height:10px;vertical-align:middle" viewBox="0 0 10 10"><path d="M5 8L1 2h8z" fill="currentColor"/></svg>')
        : '';
    $trainernamelink = html_writer::link(
        $trainernamesorturl,
        get_string('trainer_name', 'local_rtocompliance') . $trainernamearrow,
        ['style' => 'white-space:nowrap;text-decoration:none;color:inherit;font-weight:bold']
    );
    echo html_writer::tag('th', $trainernamelink, ['class' => 'rtoc-col-trainer-name', 'title' => 'Trainer or assessor name and email — click to sort']);
    echo html_writer::tag('th', 'Role', ['title' => 'Credential role classification under the ASQA Trainer and Assessor Credential Policy']);
    echo html_writer::tag('th', 'TAE Credential', ['title' => 'Training and assessment (TAE) qualification held']);
    echo html_writer::tag('th', 'TAE Achieved', ['title' => 'Date the TAE qualification was achieved']);
    echo html_writer::tag('th', 'Status under TGA', ['title' => 'Whether the TAE qualification is current under training.gov.au']);
    echo html_writer::tag('th', 'Status under Credential Policy', ['title' => 'Whether the trainer is approved to deliver under the RTO Credential Policy']);
    echo html_writer::tag('th', 'Vocational Competency', ['title' => 'Vocational qualifications and competency held for the units delivered']);
    echo html_writer::tag('th', 'Units Being Delivered', ['title' => 'Units this trainer is currently delivering or assessing']);
    echo html_writer::tag('th', 'LLN Capability', ['title' => 'Language, literacy and numeracy capability level']);
    echo html_writer::tag('th', 'VET Currency', ['title' => 'Date of most recent VET training and assessment currency']);
    echo html_writer::tag('th', 'Industry Currency', ['title' => 'Date or record of recent industry currency activity']);
    echo html_writer::tag('th', 'CPD Points', ['title' => 'Continuing professional development points accrued']);
    echo html_writer::tag('th', 'Next Review Date', ['title' => 'Date the trainer credentials are next due for review']);
    echo html_writer::tag('th', '', ['class' => 'rtoc-sticky-right rtoc-col-actions-hdr', 'title' => 'Edit or delete this trainer']);
    echo html_writer::end_tag('tr');
    echo html_writer::end_tag('thead');
    echo html_writer::start_tag('tbody');

    foreach ($trainers as $trainer) {
        try {
            // ========================================================================
            // TAE STATUS CALCULATION - CRITICAL LOGIC (v3.7.42)
            // ========================================================================
            // Status under TGA is calculated from TAE qualification ONLY
            // NOT from nextreviewdate (which is for general credential review)
            // NOT from CPD hours, industry currency, or credential policy
            //
            // RULE: TAE status = "Current" if:
            // 1. TAE expiry date is NULL (no expiry = Current forever), OR
            // 2. TAE expiry date is in the future
            // ========================================================================

            $now = time();
            $thirtydays = strtotime('+30 days');
            $displaystatus = 'current';
            $statusreason = '';
            $statusdebug = [];

            // Check if TAE credential exists
            $hastaecredential = !empty($trainer->taecredential) && $trainer->taecredential !== 'Working Towards';

            // Get TAE expiry date (new field) - if null, TAE never expires
            $taeexpirydate = isset($trainer->taeexpirydate) ? $trainer->taeexpirydate : null;

            // Build debug info
            $statusdebug['tae_credential'] = $trainer->taecredential ?: 'Not set';
            $statusdebug['tae_date_achieved'] = $trainer->taedateachieved ? userdate($trainer->taedateachieved, '%d %b %Y') : 'Not set';
            $statusdebug['tae_expiry_date'] = $taeexpirydate ? userdate($taeexpirydate, '%d %b %Y') : 'No expiry (Current forever)';
            $statusdebug['next_review_date'] = $trainer->nextreviewdate ? userdate($trainer->nextreviewdate, '%d %b %Y') : 'Not set';
            $statusdebug['today'] = userdate($now, '%d %b %Y');

            // FIX-TAE-VERSION: TAE40110 and TAE40116 are superseded qualifications under ASQA.
            // Only TAE40122 (the 2022 version) is the current accepted standard.
            // Trainers holding superseded versions must display as "Expired" under TGA regardless
            // of any manually-entered expiry date — the qualification version itself is superseded.
            $supersededtaeversions = ['TAE40110', 'TAE40116'];

            if (!$hastaecredential) {
                // No TAE or Working Towards = show as pending/missing
                $displaystatus = 'missing';
                $statusreason = 'No TAE credential recorded (or "Working Towards")';
                $statusdebug['calculation'] = 'NO TAE credential → Status = Missing';
            } else if (in_array($trainer->taecredential, $supersededtaeversions)) {
                // Superseded TAE version → always Expired under TGA regardless of expiry date
                $displaystatus = 'expired';
                $statusreason = $trainer->taecredential . ' is a superseded qualification (TAE40122 is the current version). '
                          . 'Check the Credential Policy column — the RTO may still authorise delivery under policy.';
                $statusdebug['calculation'] = $trainer->taecredential . ' is superseded → Status = Expired (version-based, not date-based)';
            } else if ($taeexpirydate === null || $taeexpirydate === 0) {
                // TAE has no expiry date = CURRENT forever (this is the normal case!)
                $displaystatus = 'current';
                $statusreason = 'TAE has no expiry date (Current indefinitely)';
                $statusdebug['calculation'] = 'TAE expiry = NULL → Status = Current (no expiry)';
            } else if ($taeexpirydate >= $now) {
                // TAE expiry is in the future = CURRENT
                if ($taeexpirydate < $thirtydays) {
                    $displaystatus = 'expiring';
                    $statusreason = 'TAE expires within 30 days (' . userdate($taeexpirydate, '%d %b %Y') . ')';
                    $statusdebug['calculation'] = 'TAE expiry (' . userdate($taeexpirydate, '%d %b %Y') . ') < 30 days → Status = Expiring';
                } else {
                    $displaystatus = 'current';
                    $statusreason = 'TAE is current (expires ' . userdate($taeexpirydate, '%d %b %Y') . ')';
                    $statusdebug['calculation'] = 'TAE expiry (' . userdate($taeexpirydate, '%d %b %Y') . ') > today → Status = Current';
                }
            } else {
                // TAE expiry is in the past = EXPIRED
                $displaystatus = 'expired';
                $statusreason = 'TAE expired on ' . userdate($taeexpirydate, '%d %b %Y');
                $statusdebug['calculation'] = 'TAE expiry (' . userdate($taeexpirydate, '%d %b %Y') . ') < today → Status = Expired';
            }

            // Build debug tooltip HTML
            $debugtooltip = "STATUS CALCULATION DEBUG\n";
            $debugtooltip .= "========================\n";
            $debugtooltip .= "TAE Credential: " . $statusdebug['tae_credential'] . "\n";
            $debugtooltip .= "TAE Date Achieved: " . $statusdebug['tae_date_achieved'] . "\n";
            $debugtooltip .= "TAE Expiry: " . $statusdebug['tae_expiry_date'] . "\n";
            $debugtooltip .= "Next Review Date: " . $statusdebug['next_review_date'] . "\n";
            $debugtooltip .= "Today: " . $statusdebug['today'] . "\n";
            $debugtooltip .= "------------------------\n";
            $debugtooltip .= "Calculation: " . $statusdebug['calculation'] . "\n";
            $debugtooltip .= "Result: " . strtoupper($displaystatus);

            $credentialpolicy = !empty($trainer->managersignoff) ? 'approved' : 'notapproved';
            $currencyactivities = $DB->get_records('local_rtocompliance_trainer_currency', ['trainerid' => $trainer->id]);
            $currencycount = count($currencyactivities);
            $ongoingcount = 0;
            foreach ($currencyactivities as $act) {
                if (!empty($act->ongoing)) {
                    $ongoingcount++;
                }
            }

            // Industry Currency — show industrycurrencydate from trainer record
            if (!empty($trainer->industrycurrencydate)) {
                $currencybadge = html_writer::tag(
                    'span',
                    userdate($trainer->industrycurrencydate, '%d %b %Y'),
                    ['class' => 'badge', 'style' => 'background-color: #28a745; color: white;',
                    'title' => 'Date this trainer last did recent real-world work in their industry, which keeps their skills current.']
                );
            } else if ($currencycount > 0) {
                // Fallback: still show activity count if no date recorded yet
                $currencybadge = html_writer::tag(
                    'span',
                    $currencycount . ' activities',
                    ['class' => 'badge', 'style' => 'background-color: #6c757d; color: white;',
                    'title' => 'Number of industry currency activities on file. Add a currency date on the profile to confirm they are up to date.']
                );
            } else {
                $currencybadge = html_writer::tag(
                    'span',
                    'None',
                    ['class' => 'badge badge-warning', 'style' => 'background-color: #ffc107; color: #212529;',
                    'title' => 'No recent industry work recorded. Add industry currency activity to keep this trainer compliant.']
                );
            }

            // Compute extra register fields
            $taeachieved = !empty($trainer->taedateachieved) ? userdate($trainer->taedateachieved, '%d %b %Y') : '-';

            // ── Trainer/Assessor role badges with ASQA practice guide tooltips ────
            // Full descriptions per ASQA Trainer & Assessor Qualifications Practice Guide
            // and Standards for RTOs 2015 (Clauses 1.13–1.16) / 2025 Standard 3.
            static $roletips = [
            '1A' => "1A — Independent Trainer & Assessor\n\nHolds: TAE40116 or TAE40122 + vocational qualification at or above delivery level + current industry currency.\n\nCan train and assess independently. No supervision required.\n\nASQA ref: Clause 1.13 (RTO Standards 2015) / Standard 3 (2025).",
            '1B' => "1B — Trainer Only (Industry Expert Partnership)\n\nHolds: Full TAE + operates alongside a TAE-qualified assessor.\n\nCan deliver training but cannot assess independently. Requires pairing with a qualified assessor for all summative assessment.\n\nASQA ref: Clause 1.14 (2015) / Standard 3.3 (2025).",
            '1C' => "1C — Working Towards TAE (Vocational Qualification Held)\n\nCurrently completing TAE qualification. Holds relevant vocational qualification.\n\nMust have a supervision and support plan. Training delivery is supervised. Must complete TAE within the agreed timeframe.\n\nASQA ref: Clause 1.14 exception (2015) / Standard 3.4 (2025).",
            '1D' => "1D — Working Towards TAE (Industry Expert, No Independent Vocational Qualification)\n\nCurrently completing TAE. No independent vocational qualification but brings industry expertise.\n\nSupervision and support plan required for all delivery. Closely supervised by TAE-qualified trainer.\n\nASQA ref: Clause 1.14 exception (2015) / Standard 3.4 (2025).",
            '1E' => "1E — Secondary / Tertiary Teaching Qualification\n\nHolds a secondary or tertiary teaching qualification recognised as equivalent to TAE under the Standards.\n\nMust still hold vocational competency at/above the level being delivered and demonstrate current industry currency.\n\nASQA ref: Clause 1.13 equivalent provision (2015) / Standard 3.1 (2025).",
            '2A' => "2A — Industry Expert (Training Support, No TAE)\n\nDoes not hold a TAE qualification. Contributes subject-matter expertise to training delivery only.\n\nMust be paired with a TAE-qualified trainer at all times. Cannot deliver training independently. Supervision plan required.\n\nASQA ref: Clause 1.14 / Standard 3.3 (2025).",
            '2B' => "2B — Industry Expert (Assessment Support)\n\nAssists with assessment activities under the direct supervision of a qualified assessor.\n\nCannot make independent assessment decisions or sign off competency. Provides workplace evidence and observation support only.\n\nASQA ref: Clause 1.15 (2015) / Standard 3.5 (2025).",
            '2C' => "2C — Industry Expert (Assessment Judgement Only)\n\nProvides assessment judgements in their specific area of expertise under the supervision of a qualified assessor.\n\nMust be explicitly approved for this role. Cannot independently determine overall competency outcomes.\n\nASQA ref: Clause 1.15 (2015) / Standard 3.5 (2025).",
            '3A' => "3A — Validator (TAE Qualification Held)\n\nHolds a TAE qualification. Can lead or participate in validation activities.\n\nMeets the validation requirement for at least one TAE-qualified participant per validation panel. Clause 1.9 validation schedule compliance.\n\nASQA ref: Clause 1.9 (2015) / Standard 1.9 (2025).",
            '3B' => "3B — Industry Expert Validator\n\nParticipates in assessment validation as an industry representative.\n\nDoes not hold a TAE qualification. Must be part of a validation panel that includes at least one TAE-qualified validator (3A). Provides industry-currency perspective on assessment quality.\n\nASQA ref: Clause 1.9 (2015) / Standard 1.9 (2025).",
            ];

            $roledisplay = '-';
            if (!empty($trainer->credentialrole)) {
                $roles = array_filter(array_map('trim', explode(',', $trainer->credentialrole)));
                $rolebadges = [];
                foreach ($roles as $r) {
                    $tip = $roletips[$r] ?? $r;
                    $rolebadges[] = html_writer::tag(
                        'span',
                        htmlspecialchars($r),
                        [
                        'class'          => 'badge rtoc-role-badge',
                        'style'          => 'background:#7c3aed;color:#fff;margin:1px;',
                        'data-rtoc-tip'  => htmlspecialchars($tip, ENT_QUOTES),
                        'tabindex'       => '0',
                        'aria-label'     => htmlspecialchars($tip, ENT_QUOTES),
                        ]
                    );
                }
                $roledisplay = $rolebadges ? implode(' ', $rolebadges) : '-';
            }

            $voccompdisplay = '-';
            if (!empty($trainer->vocationalqualifications)) {
                $vocresult = local_rtocompliance_decode_vocqual($trainer->vocationalqualifications);
                if ($vocresult['error'] || trim($vocresult['text']) === '') {
                    // Corrupt / unreadable data — show a clear actionable message
                    $warnicon = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" '
                    . 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" '
                    . 'style="vertical-align:-2px;margin-right:3px;">'
                    . '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>'
                    . '<line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
                    $voccompdisplay = '<span class="rtoc-vocqual-missing" '
                    . 'title="The qualification data stored for this trainer is unreadable. Please open the trainer profile and re-enter the Vocational Qualifications field." '
                    . 'style="color:#b45309;font-size:0.8rem;font-style:italic;cursor:help;">'
                    . $warnicon . 'Qualification not recorded &mdash; update profile'
                    . '</span>';
                } else {
                    $displaytext  = $vocresult['text'];
                    $vocqualshort = local_rtocompliance_mb_strlen($displaytext) > 60
                    ? local_rtocompliance_mb_substr($displaytext, 0, 60) . '…'
                    : $displaytext;
                    $voccompdisplay = html_writer::tag(
                        'span',
                        htmlspecialchars($vocqualshort),
                        ['title' => htmlspecialchars($displaytext), 'style' => 'cursor:help;font-size:0.85rem;']
                    );
                }
            }

            $wwccdisplay = '-';
            if (!empty($trainer->wwccstatus)) {
                $wwcccolour = ['current' => '#28a745', 'pending' => '#ffc107', 'expired' => '#dc3545', 'na' => '#6c757d'];
                $wwcctext   = ['current' => 'Current', 'pending' => 'Pending', 'expired' => 'Expired', 'na' => 'N/A'];
                $wstatus = $trainer->wwccstatus;
                $col = $wwcccolour[$wstatus] ?? '#6c757d';
                $lbl = $wwcctext[$wstatus] ?? ucfirst($wstatus);
                $wwccdisplay = html_writer::tag('span', $lbl, ['class' => 'badge', 'style' => 'background:' . $col . ';color:' . ($wstatus === 'pending' ? '#212529' : '#fff') . ';']);
                if (!empty($trainer->wwccexpiry)) {
                    $wwccdisplay .= html_writer::empty_tag('br') . html_writer::tag('small', userdate($trainer->wwccexpiry, '%d %b %Y'), ['class' => 'text-muted']);
                }
                if (!empty($trainer->wwccnumber)) {
                    $wwccdisplay .= html_writer::empty_tag('br') . html_writer::tag('small', 'No. ' . htmlspecialchars($trainer->wwccnumber), ['class' => 'text-muted']);
                }
            }

            $policedisplay = '-';
            if (!empty($trainer->policecheckstatus)) {
                $pccolour = ['current' => '#28a745', 'pending' => '#ffc107', 'expired' => '#dc3545', 'na' => '#6c757d'];
                $pctext   = ['current' => 'Current', 'pending' => 'Pending', 'expired' => 'Expired', 'na' => 'N/A'];
                $pstatus = $trainer->policecheckstatus;
                $pcol = $pccolour[$pstatus] ?? '#6c757d';
                $plbl = $pctext[$pstatus] ?? ucfirst($pstatus);
                $policedisplay = html_writer::tag('span', $plbl, ['class' => 'badge', 'style' => 'background:' . $pcol . ';color:' . ($pstatus === 'pending' ? '#212529' : '#fff') . ';']);
                if (!empty($trainer->policecheckdate)) {
                    $policedisplay .= html_writer::empty_tag('br') . html_writer::tag('small', 'Done ' . userdate($trainer->policecheckdate, '%d %b %Y'), ['class' => 'text-muted']);
                }
                if (!empty($trainer->policecheckexpiry)) {
                    $policedisplay .= html_writer::empty_tag('br') . html_writer::tag('small', 'Exp ' . userdate($trainer->policecheckexpiry, '%d %b %Y'), ['class' => 'text-muted']);
                }
            }

            $signoffdisplay = html_writer::tag(
                'span',
                $credentialpolicy === 'approved' ? 'Approved' : 'Pending Review',
                ['class' => 'badge ' . ($credentialpolicy === 'approved' ? 'badge-success' : 'badge-secondary'),
                 'title' => $credentialpolicy === 'approved'
                     ? 'Trainer has been reviewed and approved under the RTO\'s Credential Policy'
                : 'Trainer has not yet been assessed under the Credential Policy — this does not mean they are rejected']
            );
            if ($credentialpolicy === 'approved' && !empty($trainer->managersignoffdate)) {
                $signoffdisplay .= html_writer::empty_tag('br') . html_writer::tag('small', userdate($trainer->managersignoffdate, '%d %b %Y'), ['class' => 'text-muted']);
            }

            // Units being delivered (truncated for table readability)
            $scopedisplay = '-';
            if (!empty($trainer->scopenotes)) {
                $scopeshort = local_rtocompliance_mb_strlen($trainer->scopenotes) > 60
                ? local_rtocompliance_mb_substr($trainer->scopenotes, 0, 60) . '…'
                : $trainer->scopenotes;
                $scopedisplay = html_writer::tag(
                    'span',
                    htmlspecialchars($scopeshort),
                    ['title' => htmlspecialchars($trainer->scopenotes), 'style' => 'cursor:help;font-size:0.85rem;']
                );
            }

            // Industry experience years
            $industryexpdisplay = !empty($trainer->industryexperienceyears)
            ? html_writer::tag(
                'span',
                $trainer->industryexperienceyears . ' yrs',
                ['class' => 'badge', 'style' => 'background:#0891b2;color:#fff;']
            )
            : '-';

            // LLN Capability
            $llndisplay = '-';
            if (!empty($trainer->llncapability) && $trainer->llncapability !== 'na') {
                $llnlabels = [
                'ACSF 1-2'  => 'ACSF 1–2',
                'ACSF 3'    => 'ACSF 3',
                'ACSF 4-5'  => 'ACSF 4–5',
                'qualified' => 'Qualified',
                'trained'   => 'Trained',
                ];
                $llnlabel = $llnlabels[$trainer->llncapability] ?? htmlspecialchars($trainer->llncapability);
                $llndisplay = html_writer::tag(
                    'span',
                    $llnlabel,
                    ['class' => 'badge', 'style' => 'background:#7c3aed;color:#fff;',
                    'title' => 'The level of language, literacy and numeracy (LLN) support this trainer can give learners.']
                );
            } else if (!empty($trainer->llncapability) && $trainer->llncapability === 'na') {
                $llndisplay = html_writer::tag('span', 'N/A', ['class' => 'text-muted']);
            }

            // VET Currency date
            $vetcurrencydisplay = !empty($trainer->vetcurrencydate)
            ? html_writer::tag(
                'span',
                userdate($trainer->vetcurrencydate, '%d %b %Y'),
                ['class' => 'badge', 'style' => 'background:#059669;color:#fff;',
                'title' => 'Date this trainer last kept their VET (vocational education) training and assessment skills current.']
            )
            : '-';

            // Status with debug tooltip - shows WHY the status was calculated
            // FIX-TRAINERS-BADGE: if TAE is expired BUT trainer is Credential Policy approved,
            // use amber (warning) styling rather than red — still expired under TGA, but
            // the credential policy approval means the trainer is authorised to continue.
            $statusclass = 'trainer-status ' . $displaystatus;
            if ($displaystatus === 'expired' && $credentialpolicy === 'approved') {
                $statusclass = 'trainer-status expired-policy';
            } else if ($displaystatus === 'missing') {
                $statusclass = 'trainer-status expired'; // Style missing as expired for visibility
            }
            $statuslabel = $displaystatus === 'missing' ? 'Missing TAE' : ucfirst($displaystatus);
            if ($displaystatus === 'expired' && $credentialpolicy === 'approved') {
                $statuslabel = 'Expired (Policy OK)';
            }

            // Create status badge with debug info icon
            $statusbadge = html_writer::tag(
                'span',
                $statuslabel,
                [
                'class' => $statusclass,
                'title' => $debugtooltip,
                'style' => 'cursor: help;',
                ]
            );

            // Add debug info icon with tooltip
            $debugicon = html_writer::tag(
                'span',
                ' ⓘ',
                [
                'class' => 'status-debug-icon',
                'title' => $debugtooltip,
                'style' => 'cursor: help; font-size: 14px; color: #6c757d;',
                ]
            );

            // Add reason text below status for maximum visibility
            $reasontext = html_writer::tag(
                'small',
                $statusreason,
                [
                'class' => 'text-muted d-block',
                'style' => 'font-size: 11px; margin-top: 4px; max-width: 200px; word-wrap: break-word;',
                ]
            );

            // ── Build reusable display values ────────────────────────────────────────
            $detailrowid = 'trainer-detail-' . (int)$trainer->id;

            // Truncate TAE credential for table (full text in detail row)
            $taecredshort = !empty($trainer->taecredential)
            ? (local_rtocompliance_mb_strlen($trainer->taecredential) > 30
                ? local_rtocompliance_mb_substr($trainer->taecredential, 0, 30) . '…'
                : $trainer->taecredential)
            : '-';
            $taecreddisplay = !empty($trainer->taecredential)
            ? html_writer::tag(
                'span',
                $taecredshort,
                [
                    'title' => htmlspecialchars($trainer->taecredential),
                    'style' => 'cursor:help;',
                ]
            )
            : '-';

            // ── Edit / Delete dropdown ────────────────────────────────────────────
            $editurl      = new moodle_url('/local/rtocompliance/trainer_edit.php', ['id' => $trainer->id]);
            $deleteaction = (new moodle_url('/local/rtocompliance/trainer_edit.php'))->out(false);
            $delformid    = 'rtoc-del-t-' . (int)$trainer->id;
            // Hidden delete form (stays in the row; JS submits it on confirm).
            $deleteform   = '<form id="' . $delformid . '" method="post" action="' . $deleteaction . '"'
            . ' style="display:none;">'
            . '<input type="hidden" name="id"      value="' . (int)$trainer->id . '">'
            . '<input type="hidden" name="delete"  value="1">'
            . '<input type="hidden" name="sesskey" value="' . sesskey() . '">'
            . '</form>';
            // Button only — no Bootstrap dropdown wrapper; JS builds and body-appends the menu.
            $actioncell = '<div class="rtoc-trainer-actions">'
            . $deleteform
            . '<button class="btn btn-sm btn-primary rtoc-action-btn" type="button"'
            . ' title="Edit or delete this trainer"'
            . ' data-edit-url="' . htmlspecialchars($editurl->out(false), ENT_QUOTES) . '"'
            . ' data-del-form="' . $delformid . '">'
            . 'Edit &#9660;'
            . '</button>'
            . '</div>';

            // ── Row (13 columns per document spec) ───────────────────────────────
            echo html_writer::start_tag('tr', ['class' => 'rtoc-trainer-primary-row']);
            echo html_writer::tag(
                'td',
                html_writer::tag('strong', fullname($trainer)) .
                html_writer::empty_tag('br') .
                html_writer::tag('small', $trainer->email, ['class' => 'text-muted'])
            );
            echo html_writer::tag('td', $roledisplay);
            echo html_writer::tag('td', $taecreddisplay);
            echo html_writer::tag('td', $taeachieved);
            echo html_writer::tag('td', $statusbadge . $debugicon);
            echo html_writer::tag('td', $signoffdisplay);
            echo html_writer::tag('td', $voccompdisplay);
            echo html_writer::tag('td', $scopedisplay);
            echo html_writer::tag('td', $llndisplay);
            echo html_writer::tag('td', $vetcurrencydisplay);
            echo html_writer::tag('td', $currencybadge);
            echo html_writer::tag('td', $trainer->cpdhours . ' pts');
            echo html_writer::tag('td', $trainer->nextreviewdate ? userdate($trainer->nextreviewdate, '%d %b %Y') : '-');
            echo html_writer::tag('td', $actioncell, ['class' => 'rtoc-sticky-right rtoc-actions-cell']);
            echo html_writer::end_tag('tr');
        } catch (\Throwable $e) {
            $rtoccapturederrors[] = '[row id=' . (int)($trainer->id ?? 0) . '] ' . $e->getMessage();
            echo html_writer::start_tag('tr');
            echo html_writer::tag(
                'td',
                'Row failed to render: ' . s(fullname($trainer) ?: ('id=' . (int)($trainer->id ?? 0))) .
                    ($rtocisadmin ? ' — ' . s($e->getMessage()) : ''),
                ['colspan' => 14, 'style' => 'background:#fef2f2;color:#b91c1c;']
            );
            echo html_writer::end_tag('tr');
        }
    }

    echo html_writer::end_tag('tbody');
    echo html_writer::end_tag('table');
    echo '</div>';

    echo $OUTPUT->paging_bar($totalcount, $page, $perpage, $PAGE->url);
} else {
    echo html_writer::div(
        html_writer::tag('p', 'No trainers have been added yet.') .
        html_writer::tag('p', 'Add trainers to track their TAE credentials, vocational competency, industry currency, and CPD hours.'),
        'no-deadlines'
    );
}

echo html_writer::end_div();

// ── Trainers page JS (action menu + role-badge tooltips) ─────────────────────
// Loaded as an external file (js/trainers.js) to comply with Moodle 4.3+ CSP.
// Moodle's Content-Security-Policy blocks inline <script> blocks that lack a
// server-issued nonce. Same-origin script files (served from /local/rtocompliance/)
// are always allowed by the 'self' directive in Moodle's CSP header.
$PAGE->requires->js_call_amd('local_rtocompliance/trainers', 'init');

// DEAD CODE REMOVED (v4.4.37): the if(false){...} block spanning ~200 lines
// contained Bootstrap's (apostrophe) inside a PHP single-quoted string, which
// caused a PHP parse error — preventing trainers.php from executing any line at all.
// The block was inert (if(false) never runs) and has been deleted entirely.


echo $OUTPUT->footer();
