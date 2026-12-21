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
 * RTO Compliance plugin — student_declaration_send.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Send a Student Declaration to selected students (student_declaration_send.php).
// FIX-RTO-DECL-SELECT (v4.0.78): replaced "send to all N students" button with a
// checkbox-selection table so admin can target 1 or more specific students.
// Declarations status (Not Sent / Pending / Completed) is shown per row.
// POST now accepts userids[] (selected array) instead of userid=0 (all).

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_students');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

// Userid is kept for single-student shortcut (called from student profile page).
$userid       = optional_param('userid', 0, PARAM_INT);
$declfilter   = optional_param('declfilter', 'all', PARAM_ALPHA); // all|notsent|pending|completed
$search       = trim((string) optional_param('search', '', PARAM_TEXT));
$page         = max(0, optional_param('page', 0, PARAM_INT));
$perpage      = 50;

$PAGE->set_url(
    new moodle_url(
        '/local/rtocompliance/student_declaration_send.php',
        [
            'userid'     => $userid,
            'declfilter' => $declfilter,
            'search'     => $search,
            'page'       => $page,
        ]
    )
);
$PAGE->set_title(get_string('sdecl_send_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('sdecl_send_title', 'local_rtocompliance'));
$PAGE->navbar->add(get_string('students', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/students.php'));
$PAGE->navbar->add(get_string('sdecl_send_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// The fixed declaration checklist items (ASQA compliance requirement).
$declarationitems = [];
for ($di = 1; $di <= 7; $di++) {
    $declarationitems[] = get_string('sdecl_item_' . $di, 'local_rtocompliance');
}
$declarationfootnote = get_string('sdecl_footnote', 'local_rtocompliance');

// ── Build site-admin exclusion list ─────────────────────────────────────────
$siteadminlist = '0';
if (!empty($CFG->siteadmins)) {
    $ids = array_filter(array_map('intval', explode(',', $CFG->siteadmins)));
    if (!empty($ids)) {
        $siteadminlist = implode(',', $ids);
    }
}

// ── Ensure declarations table exists ────────────────────────────────────────
$dbman = $DB->get_manager();
if (!$dbman->table_exists('local_rtocompliance_declarations')) {
    $xmldb = new xmldb_table('local_rtocompliance_declarations');
    $xmldb->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
    $xmldb->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $xmldb->add_field('token', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
    $xmldb->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'sent');
    $xmldb->add_field('fullname', XMLDB_TYPE_CHAR, '200', null, null);
    $xmldb->add_field('signature', XMLDB_TYPE_CHAR, '200', null, null);
    $xmldb->add_field('agreed', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
    $xmldb->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $xmldb->add_field('timecompleted', XMLDB_TYPE_INTEGER, '10', null, null);
    $xmldb->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $dbman->create_table($xmldb);
}

// ── Handle POST (confirmed send to selected userids[]) ───────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    $now     = time();
    $sent    = 0;
    $skipped = 0;
    $errs    = [];

    // Accept either userids[] (new multi-select) or legacy single userid.
    $rawids = [];
    $postedids = optional_param_array('userids', [], PARAM_INT);
    if (!empty($postedids)) {
        foreach ($postedids as $raw) {
            $i = (int)$raw;
            if ($i > 0) {
                $rawids[] = $i;
            }
        }
    } else if ($userid > 0) {
        $rawids = [$userid];
    }

    if (empty($rawids)) {
        redirect(
            new moodle_url('/local/rtocompliance/student_declaration_send.php'),
            get_string('sdecl_noneselected', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // Load only the selected users (validate they exist + not deleted/suspended)
    [$insql, $inparams] = $DB->get_in_or_equal($rawids, SQL_PARAMS_NAMED);
    $users = $DB->get_records_sql(
        "SELECT u.id, u.firstname, u.lastname, u.username, u.email,
                u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
           FROM {user} u
          WHERE u.id $insql AND u.deleted = 0 AND u.suspended = 0",
        $inparams
    );

    foreach ($users as $u) {
        // Skip if already pending or completed (same deduplication as before).
        $existing = $DB->get_record_select(
            'local_rtocompliance_declarations',
            'userid = ? AND (status = ? OR agreed = 1)',
            [$u->id, 'sent']
        );
        if ($existing) {
            $skipped++;
            continue;
        }

        $token = bin2hex(random_bytes(32));
        $rec              = new stdClass();
        $rec->userid      = $u->id;
        $rec->token       = $token;
        $rec->status      = 'sent';
        $rec->agreed      = 0;
        $rec->timecreated = $now;
        $DB->insert_record('local_rtocompliance_declarations', $rec);

        $respondurl = (new moodle_url('/local/rtocompliance/student_declaration_respond.php', ['token' => $token]))->out(false);
        $firstname  = $u->firstname ?: get_string('sdecl_student', 'local_rtocompliance');

        $subject = get_string('sdecl_email_subject', 'local_rtocompliance');
        $body = get_string('sdecl_email_body', 'local_rtocompliance', (object) [
            'firstname' => htmlspecialchars($firstname),
            'url' => $respondurl,
        ]);

        $tempuser                    = new stdClass();
        $tempuser->id                = $u->id;
        $tempuser->email             = $u->email;
        $tempuser->firstname         = $u->firstname;
        $tempuser->lastname          = $u->lastname;
        $tempuser->firstnamephonetic = $u->firstnamephonetic ?? '';
        $tempuser->lastnamephonetic  = $u->lastnamephonetic ?? '';
        $tempuser->middlename        = $u->middlename ?? '';
        $tempuser->alternatename     = $u->alternatename ?? '';
        $tempuser->mailformat        = 1;
        $tempuser->emailstop         = 0;
        $tempuser->maildisplay       = 1;
        $tempuser->auth              = 'manual';
        $tempuser->confirmed         = 1;
        $tempuser->suspended         = 0;
        $tempuser->deleted           = 0;
        $tempuser->mnethostid        = $CFG->mnet_localhost_id ?? 1;
        $tempuser->lang              = current_language();
        $tempuser->timezone          = '99';
        $noreply = core_user::get_noreply_user();

        try {
            $result = email_to_user($tempuser, $noreply, $subject, html_to_text($body), $body);
            if ($result) {
                $sent++;
            } else {
                $errs[] = get_string('sdecl_deliveryfailed', 'local_rtocompliance', $u->email);
            }
        } catch (Exception $e) {
            $errs[] = get_string(
                'sdecl_senderror',
                'local_rtocompliance',
                (object) ['email' => $u->email, 'error' => $e->getMessage()]
            );
        }
    }

    $msg = get_string('sdecl_sent', 'local_rtocompliance', $sent);
    if ($skipped > 0) {
        $msg .= ' ' . get_string('sdecl_skipped', 'local_rtocompliance', $skipped);
    }
    if (!empty($errs)) {
        $msg .= ' ' . get_string(
            'sdecl_failed',
            'local_rtocompliance',
            (object) ['count' => count($errs), 'list' => implode('; ', array_slice($errs, 0, 3))]
        );
    }
    $level = $sent > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING;
    redirect(new moodle_url('/local/rtocompliance/students.php'), $msg, null, $level);
}

// ── Render the page (after the data is loaded; see the template call below) ──
// ── Load students + declaration status ──────────────────────────────────────
// Get latest declaration record per student.
$declrecords = $DB->get_records_sql(
    "SELECT d.userid,
            d.status,
            d.agreed,
            d.timecreated,
            d.timecompleted
       FROM {local_rtocompliance_declarations} d
       JOIN (
           SELECT userid, MAX(id) AS maxid
             FROM {local_rtocompliance_declarations}
            GROUP BY userid
       ) latest ON latest.userid = d.userid AND latest.maxid = d.id"
);

// Build student query (same exclusions as students.php)
// v6.3.32: u.username is selected here as well as searched. The listing SELECT was
// left untouched when the username column was added to the table, so every rendered
// row read an undefined $student->username - a PHP warning per student, and an empty
// column. Only the POST branch's SELECT had been updated.
$sql = "SELECT u.id, u.firstname, u.lastname, u.username, u.email,
               u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
          FROM {user} u
          LEFT JOIN (
              SELECT DISTINCT ra.userid
                FROM {role_assignments} ra
                JOIN {role} r ON r.id = ra.roleid
               WHERE r.shortname IN ('editingteacher','teacher','manager','coursecreator',
                                     'trainer','assessor','trainerassessor')
                  OR r.archetype IN ('editingteacher','teacher','manager')
          ) staff ON staff.userid = u.id
          LEFT JOIN (
              SELECT DISTINCT userid FROM {local_rtocompliance_trainers}
          ) rtoc_trainer ON rtoc_trainer.userid = u.id
         WHERE u.deleted = 0 AND u.suspended = 0 AND u.id > 1
           AND u.id NOT IN ($siteadminlist)
           AND staff.userid IS NULL
           AND rtoc_trainer.userid IS NULL";

$params = [];

if ($userid > 0) {
    // Single-student shortcut from profile page.
    $sql .= " AND u.id = :userid";
    $params['userid'] = $userid;
} else {
    // Apply declaration status filter.
    if ($declfilter === 'notsent') {
        // Students with NO declaration record at all.
        $sql .= " AND u.id NOT IN (SELECT DISTINCT userid FROM {local_rtocompliance_declarations})";
    } else if ($declfilter === 'pending') {
        // Students with a sent-but-not-agreed declaration.
        $sql .= " AND u.id IN (
            SELECT d.userid FROM {local_rtocompliance_declarations} d
            JOIN (SELECT userid, MAX(id) AS maxid FROM {local_rtocompliance_declarations} GROUP BY userid) lx
              ON lx.userid = d.userid AND lx.maxid = d.id
           WHERE d.agreed = 0
        )";
    } else if ($declfilter === 'completed') {
        // Students who have agreed.
        $sql .= " AND u.id IN (
            SELECT DISTINCT userid FROM {local_rtocompliance_declarations} WHERE agreed = 1
        )";
    }
}

// Search filter
if (!empty($search)) {
    $s1 = $DB->sql_like('u.firstname', ':s1', false, false);
    $s2 = $DB->sql_like('u.lastname', ':s2', false, false);
    $s3 = $DB->sql_like('u.email', ':s3', false, false);
    $s4 = $DB->sql_like('u.username', ':s4', false, false);
    $sql .= " AND ($s1 OR $s2 OR $s3 OR $s4)";
    $searchlike = '%' . $DB->sql_like_escape($search) . '%';
    $params['s1'] = $searchlike;
    $params['s2'] = $searchlike;
    $params['s3'] = $searchlike;
    $params['s4'] = $searchlike;
}

$countsql   = "SELECT COUNT(DISTINCT u.id) " . substr($sql, strpos($sql, 'FROM'));
$totalcount = $DB->count_records_sql($countsql, $params);

$sql .= " ORDER BY u.lastname, u.firstname";
$students = $DB->get_records_sql($sql, $params, $page * $perpage, $perpage);

// Status summary counts (for filter bar badges). The current result count
// already includes the live search term; the other badges remain the page's
// existing unscoped status totals.
$countnotsent   = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT u.id)
       FROM {user} u
       LEFT JOIN (SELECT DISTINCT ra.userid FROM {role_assignments} ra JOIN {role} r ON r.id = ra.roleid
                   WHERE r.shortname IN ('editingteacher','teacher','manager','coursecreator','trainer','assessor','trainerassessor')
                      OR r.archetype IN ('editingteacher','teacher','manager')) staff ON staff.userid = u.id
       LEFT JOIN (SELECT DISTINCT userid FROM {local_rtocompliance_trainers}) rtoc_trainer ON rtoc_trainer.userid = u.id
      WHERE u.deleted = 0 AND u.suspended = 0 AND u.id > 1
        AND u.id NOT IN ($siteadminlist)
        AND staff.userid IS NULL AND rtoc_trainer.userid IS NULL
        AND u.id NOT IN (SELECT DISTINCT userid FROM {local_rtocompliance_declarations})"
);
$countpending   = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT d.userid)
       FROM {local_rtocompliance_declarations} d
       JOIN (SELECT userid, MAX(id) AS maxid FROM {local_rtocompliance_declarations} GROUP BY userid) lx
         ON lx.userid = d.userid AND lx.maxid = d.id
      WHERE d.agreed = 0"
);
$countcompleted = $DB->count_records_sql(
    "SELECT COUNT(DISTINCT userid) FROM {local_rtocompliance_declarations} WHERE agreed = 1"
);

// ── Filter bar ───────────────────────────────────────────────────────────────
$baseurl = new moodle_url('/local/rtocompliance/student_declaration_send.php');
$filterbtns = [];
foreach (
    [
    ['sdecl_f_all', 'all', $totalcount],
    ['sdecl_f_notsent', 'notsent', $countnotsent],
    ['sdecl_f_pending', 'pending', $countpending],
    ['sdecl_f_completed', 'completed', $countcompleted],
    ] as $fb
) {
    $url = clone $baseurl;
    $url->param('declfilter', $fb[1]);
    if ($search) {
        $url->param('search', $search);
    }
    $filterbtns[] = [
        'label' => get_string($fb[0], 'local_rtocompliance'),
        'url' => $url->out(false),
        'count' => (int) $fb[2],
        'active' => ($declfilter === $fb[1]),
    ];
}
$clearurl = clone $baseurl;
$clearurl->param('declfilter', $declfilter);

// ── Student selection form ───────────────────────────────────────────────────
$sendurl = new moodle_url(
    '/local/rtocompliance/student_declaration_send.php',
    [
        'userid'  => 0,
        'sesskey' => sesskey(),
    ]
);
$rows = [];
foreach ($students as $student) {
    $decl = $declrecords[$student->id] ?? null;
    $row = [
        'id' => (int) $student->id,
        'fullname' => fullname($student),
        'username' => (string) $student->username,
        'email' => (string) $student->email,
        'sentdate' => '-',
        'completeddate' => '-',
        'disabled' => false,
    ];
    if (!$decl) {
        $row['badgeclass'] = 'badge-secondary';
        $row['badge'] = get_string('sdecl_f_notsent', 'local_rtocompliance');
    } else if ($decl->agreed) {
        $row['badgeclass'] = 'badge-success';
        $row['badge'] = get_string('sdecl_f_completed', 'local_rtocompliance');
        $row['disabled'] = true; // Don't re-send to students who already completed.
        $row['completeddate'] = $decl->timecompleted ? userdate($decl->timecompleted, get_string('strftimedatefullshort')) : '-';
        $row['sentdate'] = $decl->timecreated ? userdate($decl->timecreated, get_string('strftimedatefullshort')) : '-';
    } else {
        $row['badgeclass'] = 'badge-warning';
        $row['badge'] = get_string('sdecl_f_pending', 'local_rtocompliance');
        $row['sentdate'] = $decl->timecreated ? userdate($decl->timecreated, get_string('strftimedatefullshort')) : '-';
    }
    $rows[] = $row;
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('sdecl_send_title', 'local_rtocompliance'),
    get_string('students', 'local_rtocompliance'),
    '/local/rtocompliance/students.php',
    'students'
);
echo local_rtocompliance_page_banner(get_string('sdecl_send_title', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/student_declaration_send', [
    'items' => $declarationitems,
    'footnote' => $declarationfootnote,
    'filterbtns' => $filterbtns,
    'searchurl' => $baseurl->out(false),
    'declfilter' => $declfilter,
    'search' => $search,
    'clearurl' => $clearurl->out(false),
    'sendurl' => $sendurl->out(false),
    'sesskey' => sesskey(),
    'countspan' => get_string('sdecl_sendbtn', 'local_rtocompliance', '<span id="decl-count">0</span>'),
    'hasrows' => !empty($rows),
    'noresults' => empty($rows) ? $OUTPUT->notification(get_string('noresults'), \core\output\notification::NOTIFY_INFO) : '',
    'rows' => $rows,
    'pagingbar' => !empty($rows) ? $OUTPUT->paging_bar($totalcount, $page, $perpage, $PAGE->url) : '',
    'cancelurl' => (new moodle_url('/local/rtocompliance/students.php'))->out(false),
]);

// ── JS for checkbox counter ───────────────────────────────────────────────────
$PAGE->requires->js_call_amd('local_rtocompliance/pages', 'declarationCount');

echo $OUTPUT->footer();
