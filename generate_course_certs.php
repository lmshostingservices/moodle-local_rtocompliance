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
 * RTO Compliance plugin — generate_course_certs.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Version 4.8.106 ARCHIVE-COURSE-PICKER — Course picker now groups courses by Moodle category path
// (shows archive courses organised under their Qualification > Archive label). A live search
// input lets admins type to narrow down hundreds of courses instantly. The filter bar on the
// student page gains a "Switch Course" selector showing sibling courses from the same parent
// category so admins can jump between archive versions without returning to the picker.
//
// v4.8.105 REGEN-BY-STUDENT-GROUP — Adds "Regenerate by Student / Group" tab to the course
// bulk certificate page. Admins can now:
// (1) Filter the student list to a specific Moodle course group.
// (2) Filter the student list to a single student.
// (3) Switch between "Issue Missing" mode (skip already-issued) and
// "Force Regenerate" mode (void existing cert and re-issue).
//
// Force-regenerate voids the existing cert record (sets reissued_at = now, keeps
// status = 'issued' for audit continuity) and creates a new cert with
// replacement_of pointing at the old record — matching the existing reissue
// convention used by issue_certificate.php. Credits are still deducted per new cert.
//
// Previous behaviour (v4.7.104 BULK-COURSE-CERTS):
// - Course NOT nationally recognised                         → Completion Certificate
// - Course IS nationally recognised + qualbuilder skillset/singleunit → Statement of Attainment
// - Course IS nationally recognised + qualification + student completed ALL linked unit-courses → Testamur + Record of Results
// - Course IS nationally recognised + qualification + student completed SOME unit-courses only  → Statement of Attainment

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

// USI-NAMESPACE-FIX (v5.9.246): class lives in local_rtocompliance\usi namespace;
// require_once alone does not import it into the global namespace.
use local_rtocompliance\usi\usi_platform_client;

admin_externalpage_setup('local_rtocompliance_generate_course_certs');
require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:issuecerts', $context);

$courseid   = optional_param('courseid', 0, PARAM_INT);
$action     = optional_param('action', '', PARAM_ALPHA);
$sendemail  = optional_param('sendemail', 1, PARAM_INT);
$groupid    = optional_param('groupid', 0, PARAM_INT);
$studentid  = optional_param('studentid', 0, PARAM_INT);
$forceregen = optional_param('forceregen', 0, PARAM_INT);

// ── No course selected — show picker ─────────────────────────────────────────
if (!$courseid) {
    $PAGE->set_url('/local/rtocompliance/generate_course_certs.php');
    $PAGE->set_title(get_string('cgcc_title', 'local_rtocompliance'));
    $PAGE->set_heading(get_string('cgcc_title', 'local_rtocompliance'));
    $PAGE->add_body_class('path-local-rtocompliance');

    // ── Fetch courses with two-level category hierarchy (parent > child) ──────
    // This lets archive courses appear grouped under their qualification category.
    $courses = $DB->get_records_sql(
        "SELECT c.id, c.fullname, c.shortname, c.category,
                cat.name AS catname, cat.parent AS catparent,
                COALESCE(parent.name, '') AS parentcatname
           FROM {course} c
           JOIN {course_categories} cat    ON cat.id    = c.category
      LEFT JOIN {course_categories} parent ON parent.id = cat.parent
          WHERE c.id <> :siteid
          ORDER BY parentcatname ASC, cat.name ASC, c.fullname ASC",
        ['siteid' => SITEID]
    );

    // Build grouped structure: key = "Parent > Category" (or just "Category").
    $grouped = [];
    foreach ($courses as $c) {
        $parent  = trim((string)$c->parentcatname);
        $cat     = format_string($c->catname);
        $grpkey  = ($parent !== '' && $parent !== 'Miscellaneous')
                   ? ($parent . ' > ' . $cat)
                   : $cat;
        $grouped[$grpkey][] = $c;
    }

    $totalcourses = 0;
    $groups = [];
    foreach ($grouped as $grplabel => $grpcourses) {
        $options = [];
        foreach ($grpcourses as $c) {
            $options[] = ['id' => (int)$c->id, 'name' => format_string($c->fullname)];
            $totalcourses++;
        }
        $groups[] = ['label' => $grplabel, 'options' => $options];
    }

    $data = [
        'formurl' => (new moodle_url('/local/rtocompliance/generate_course_certs.php'))->out(false),
        'groups' => $groups,
        'coursecount' => get_string(
            'cgcc_coursecount',
            'local_rtocompliance',
            (object) ['courses' => $totalcourses, 'categories' => count($grouped)]
        ),
        'qualurl' => (new moodle_url('/local/rtocompliance/generate_qual_certs.php'))->out(false),
    ];

    // Live filter and "select a course first" check for the course picker.
    $PAGE->requires->js_call_amd('local_rtocompliance/generate_course_certs', 'picker');

    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('generate_course_certs', 'local_rtocompliance'),
        get_string('certificates', 'local_rtocompliance'),
        new moodle_url('/local/rtocompliance/certificates.php'),
        'certificates'
    );
    echo local_rtocompliance_page_banner(get_string('generate_course_certs', 'local_rtocompliance'));
    echo $OUTPUT->render_from_template('local_rtocompliance/generate_course_certs_picker', $data);
    echo $OUTPUT->footer();
    exit;
}

$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

// ── Sibling courses in the same parent category (for archive course switcher) ─
// Find courses in categories that share the same parent as the current course's
// category. This surfaces other archive-period versions of the same unit so the
// admin can jump between them without returning to the picker.
$siblingcourses = [];
$coursecategoryrow = $DB->get_record('course_categories', ['id' => $course->category]);
if ($coursecategoryrow && (int)$coursecategoryrow->parent > 0) {
    $sibparentid = (int)$coursecategoryrow->parent;
    $siblingcourses = $DB->get_records_sql(
        "SELECT c.id, c.fullname, cat.id AS catid, cat.name AS catname
           FROM {course} c
           JOIN {course_categories} cat ON cat.id = c.category
          WHERE cat.parent = :parentcatid
            AND c.id <> :currentid
            AND c.id <> :siteid
          ORDER BY cat.name ASC, c.fullname ASC",
        ['parentcatid' => $sibparentid, 'currentid' => $courseid, 'siteid' => SITEID]
    );
}

$PAGE->set_url('/local/rtocompliance/generate_course_certs.php', ['courseid' => $courseid]);
$PAGE->set_title(get_string('cgcc_title_course', 'local_rtocompliance', format_string($course->fullname)));
$PAGE->set_heading(get_string('cgcc_title_course', 'local_rtocompliance', format_string($course->fullname)));
$PAGE->add_body_class('path-local-rtocompliance');

// ── POST: bulk generation (issue missing OR force-regenerate) ────────────────
if ($action === 'generate' && confirm_sesskey()) {
    // FIX-CERT-TIMEOUT (v5.2.33): Release session lock and extend time limit before bulk
    // cert generation. Without write_close() a concurrent request (e.g. the page reload
    // triggered by the redirect) blocks waiting for the session file lock and Moodle
    // returns a 500. Without raise() the 30s PHP default causes a fatal on large cohorts.
    $userids          = optional_param_array('userids', [], PARAM_INT);
    $activateuserids = optional_param_array('activate_userids', [], PARAM_INT);
    $forceregen       = optional_param('forceregen', 0, PARAM_INT);
    $sendemail        = optional_param('sendemail', 1, PARAM_INT);

    // Must run BEFORE write_close(), or this message is queued into a session that can no
    // longer be written and the admin sees a bare page reload.
    if (empty($userids)) {
        redirect($PAGE->url, get_string('cgcc_nostudents', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_WARNING);
    }

    \core\session\manager::write_close();
    \core_php_time_limit::raise(300);
    raise_memory_limit(MEMORY_HUGE);

    // NO-CORE-WRITES (v5.9.411): the plugin no longer unsuspends Moodle {user}
    // accounts as a side-effect of certificate generation. Toggling core
    // {user}.suspended coupled account activation to cert issuance and wrote to a
    // core table; activating an account is an admin identity decision that must be
    // made explicitly in Moodle's user management, not implicitly by issuing a
    // certificate. Suspended students are still shown (badged) and can still be
    // issued certificates — the account is simply left untouched.
    unset($activateuserids);

    $issued           = 0;
    $skipped          = 0;
    $usiskipped       = 0; // Version 5.9.383: skipped because no USI recorded (Clause 12).
    $failed           = 0;
    $voided           = 0;
    $messages         = [];
    // COURSE-CERT-CREDITS-BREAK-FIX (v5.9.299): break 2 on INSUFFICIENT_CREDITS
    // silently killed both loops, leaving all remaining students uncounted.
    // Use a flag instead so the outer loop can continue tallying failures.
    $creditsexhausted = false;

    foreach ($userids as $userid) {
        $user = core_user::get_user($userid);
        if (!$user) {
            $failed++;
            continue;
        }

        $resolution = local_rtocompliance_resolve_cert_types_for_course($courseid, $userid);
        if (empty($resolution['certtypes'])) {
            $skipped++;
            continue;
        }

        // Version 5.9.368 COMPLETION-DATE-FIX: the POST handler runs BEFORE the display-path
        // $allcompleters map is built, so the old $allcompleters[$userid]->timecompleted
        // read was always undefined (silently 0). Compute the earliest completion date
        // for this user+course inline, from the same authoritative source
        // (course_completion_crit_compl, immune to grade re-saves) so cert.timecompleted
        // now actually stores it.
        $usercompletion = (int) ($DB->get_field_sql(
            "SELECT COALESCE(
                (SELECT MIN(ccc.timecompleted)
                   FROM {course_completion_crit_compl} ccc
                  WHERE ccc.userid = :u1 AND ccc.course = :c1
                    AND ccc.timecompleted IS NOT NULL AND ccc.timecompleted > 0),
                (SELECT MIN(cc.timecompleted)
                   FROM {course_completions} cc
                  WHERE cc.userid = :u2 AND cc.course = :c2
                    AND cc.timecompleted IS NOT NULL AND cc.timecompleted > 0)
            )",
            ['u1' => $userid, 'c1' => $courseid, 'u2' => $userid, 'c2' => $courseid]
        ) ?? 0);

        foreach ($resolution['certtypes'] as $certtype) {
            // SUPERSEDED-LOOKUP-FIX (v6.3.13): this was the only existing-cert lookup in the
            // plugin without the "(reissued_at IS NULL OR reissued_at = 0)" guard that
            // generate_qual_certs.php, qual_cert_hub.php and ajax.php all carry. Without it a
            // second force-regenerate run re-finds the ALREADY superseded certificate (and
            // emits a "found more than one record" debugging notice), stamps reissued_at over
            // it again, appends the supersede note a second time, and points the new cert's
            // replacement_of at the original instead of the one it actually replaces.
            $existingsql    = "userid = :userid AND certtype = :certtype AND status = 'issued'
                               AND (reissued_at IS NULL OR reissued_at = 0)";
            $existingparams = ['userid' => $userid, 'certtype' => $certtype];
            if (!empty($resolution['qualificationcode'])) {
                $existingsql .= " AND qualificationcode = :qualcode";
                $existingparams['qualcode'] = $resolution['qualificationcode'];
            }
            $existingcert = $DB->get_record_select(
                'local_rtocompliance_certs',
                $existingsql,
                $existingparams,
                '*',
                IGNORE_MULTIPLE
            );

            if ($existingcert && !$forceregen) {
                // Issue-missing mode: skip already-issued.
                $skipped++;
                continue;
            }
            // VOID-AFTER-ISSUE (v6.3.13): the old certificate used to be superseded here,
            // BEFORE the issuance gate ran — so a refused replacement left the student
            // holding nothing while $voided reported the loss as a success. Moved below,
            // to run only once the replacement actually exists.

            // INITIAL-COMPLETION-DATE-FIX (v5.9.232): pass the MIN'd timecompleted
            // from $allcompleters (sourced from course_completion_crit_compl)
            // so the cert record stores the original completion date, not the
            // date of the latest grade re-save.
            $result = local_rtocompliance_programmatic_issue_cert(
                $userid,
                $certtype,
                $resolution['qualificationcode'],
                $resolution['qualificationname'],
                $resolution['units'] ?? [],
                time(),
                'default',
                $sendemail,
                $usercompletion
            );

            if ($result['ok']) {
                // VOID-AFTER-ISSUE (v6.3.13): safe now that the replacement exists.
                if ($forceregen && $existingcert) {
                    $DB->update_record(
                        'local_rtocompliance_certs',
                        (object)[
                            'id'           => $existingcert->id,
                            'reissued_at'  => time(),
                            'notes'        => trim(
                                ($existingcert->notes ?? '')
                                . "\n[Superseded by force-regenerate — Generate Course Certs]"
                            ),
                            'timemodified' => time(),
                        ]
                    );
                    // Update the old cert's registry entry so scanning its QR shows
                    // "Superseded" instead of "Valid".
                    if (!empty($existingcert->verifytoken)) {
                        local_rtocompliance_update_registry_status($existingcert->verifytoken, 'superseded');
                    }
                    $voided++;
                }
                $issued++;
                $messages[] = get_string(
                    'cgcc_msg_issued',
                    'local_rtocompliance',
                    (object) ['name' => fullname($user), 'certtype' => $certtype, 'certnumber' => $result['certnumber']]
                );

                // If this was a force-regen, link the new cert back to the old one.
                if ($forceregen && $existingcert && !empty($result['certid'])) {
                    $DB->update_record(
                        'local_rtocompliance_certs',
                        (object)[
                            'id'             => $result['certid'],
                            'replacement_of' => $existingcert->id,
                            'notes'          => 'Force-regenerated via Generate Course Certificates',
                            'timemodified'   => time(),
                        ]
                    );
                }
            } else if ($result['error'] === 'INSUFFICIENT_CREDITS') {
                $messages[] = get_string('cgcc_msg_nocredits', 'local_rtocompliance', fullname($user));
                $failed++;
                $creditsexhausted = true;
                break; // Exit inner certtype loop; outer loop will also exit via flag below
            } else if (!empty($result['skipped']) || ($result['error'] ?? '') === 'NO_USI') {
                // Version 5.9.383: a Clause-12 USI skip is not a failure — count it separately.
                $usiskipped++;
                $messages[] = get_string(
                    'cgcc_msg_skipped',
                    'local_rtocompliance',
                    (object) [
                        'name' => fullname($user),
                        'reason' => $result['reason'] ?? get_string('cgcc_msg_nousi', 'local_rtocompliance'),
                    ]
                );
            } else {
                $messages[] = get_string(
                    'cgcc_msg_failed',
                    'local_rtocompliance',
                    (object) ['name' => fullname($user), 'error' => $result['error']]
                );
                $failed++;
            }
        }
        if ($creditsexhausted) {
            // Count all remaining students as failed so summary is accurate.
            $remaining = array_slice($userids, array_search($userid, $userids) + 1);
            $failed   += count($remaining);
            if (!empty($remaining)) {
                $messages[] = get_string('cgcc_msg_remaining', 'local_rtocompliance', count($remaining));
            }
            break;
        }
    }

    $summarya = (object) [
        'issued' => $issued,
        'voided' => $voided,
        'skipped' => $skipped,
        'usiskipped' => $usiskipped,
        'failed' => $failed,
    ];
    $summarykey = ($forceregen ? 'cgcc_sum_regen' : 'cgcc_sum_issued') . ($usiskipped > 0 ? '_usi' : '');
    $summary   = get_string($summarykey, 'local_rtocompliance', $summarya);
    $notiftype = ($failed > 0 || $usiskipped > 0)
        ? \core\output\notification::NOTIFY_WARNING
        : \core\output\notification::NOTIFY_SUCCESS;

    // Redirect back preserving group/student filter.
    $redirectparams = ['courseid' => $courseid];
    $postgroupid   = optional_param('groupid', 0, PARAM_INT);
    $poststudentid = optional_param('studentid', 0, PARAM_INT);
    if ($postgroupid) {
        $redirectparams['groupid']   = $postgroupid;
    }
    if ($poststudentid) {
        $redirectparams['studentid'] = $poststudentid;
    }
    // GEN-SUMMARY-STASH (v6.3.13): \core\session\manager::write_close() was called at the
    // top of this handler, so redirect()'s message could never be written to the session and
    // the admin saw a bare page reload with no result. Stash it and render it on the GET.
    local_rtocompliance_stash_gen_summary(
        'coursecerts_' . (int)($USER->id ?? 0) . '_' . $courseid,
        $summary,
        $notiftype
    );
    redirect(new moodle_url('/local/rtocompliance/generate_course_certs.php', $redirectparams));
}

// ── GET: display generation UI ────────────────────────────────────────────────

// CERT-COST-POPUP: Fetch live credit balance for the total-cost preview modal.
// Balance values: -2 = not configured, -1 = unlimited, >= 0 = actual balance.
$gcpcreditclient  = new usi_platform_client();
$gcpcreditbalance = $gcpcreditclient->get_credit_balance();
$gcpbalanceval    = !$gcpcreditbalance['configured'] ? -2
    : ($gcpcreditbalance['unlimited'] ? -1 : (int)($gcpcreditbalance['balance'] ?? 0));

$data = ['courseid' => $courseid, 'sesskey' => sesskey()];

// GEN-SUMMARY-STASH (v6.3.13): show the result of the generation run we just redirected from.
// Must live in the real display section, NOT the no-courseid picker branch above — the POST
// handler always stashes under the real courseid, so a key built from courseid 0 never matches.
$gccstashed = local_rtocompliance_pop_gen_summary('coursecerts_' . (int)($USER->id ?? 0) . '_' . $courseid);
$data['stashed'] = ($gccstashed !== null) ? $OUTPUT->notification($gccstashed['summary'], $gccstashed['type']) : '';

// ── Course summary card ───────────────────────────────────────────────────────
$dummyresolution = local_rtocompliance_resolve_cert_types_for_course($courseid, 0);
// Derive nationally-recognised flag from resolution result — covers both DB flag and unit-code auto-detection.
$nationally      = ($dummyresolution['reason'] !== 'non_accredited');

$certtypelabels  = local_rtocompliance_get_certificate_types();
$predictedtypes  = array_map(
    function ($t) use ($certtypelabels) {
        return $certtypelabels[$t] ?? $t;
    },
    $dummyresolution['certtypes']
);

$data['coursename'] = format_string($course->fullname);
$data['nationally'] = $nationally;
$data['predictedtypes'] = array_map(fn($l) => ['label' => $l], array_values($predictedtypes));
$data['reason'] = local_rtocompliance_cert_reason_label($dummyresolution['reason'] ?? '');
$data['hasqual'] = !empty($dummyresolution['qualificationcode']);
if ($data['hasqual']) {
    // FIX-QUAL-LABEL (v4.9.141): choose the right label based on what was detected.
    // Unit-only courses must not say "Qualification:" — that would confuse RTO staff.
    $qualreason = $dummyresolution['reason'] ?? '';
    if ($qualreason === 'unit_code_detected') {
        $quallabelkey = 'cgcc_qlabel_unit';
    } else if ($qualreason === 'skillset_or_singleunit') {
        $quallabelkey = 'cgcc_qlabel_skillset';
    } else {
        $quallabelkey = 'cgcc_qlabel_qual';
    }

    // FIX-QUAL-DUPLICATE (v4.9.141): qualificationname often already starts with the
    // code (e.g. "MEM16006A - Organise and communicate information") — don't prefix
    // the code a second time or it reads "MEM16006A — MEM16006A - Organise...".
    $qcode = $dummyresolution['qualificationcode'];
    $qname = $dummyresolution['qualificationname'];
    if (strpos($qname, $qcode) !== false) {
        // Name already contains the code — just show the name.
        $qualvalue = $qname;
    } else {
        // Name doesn't include the code — show "CODE — Name" format.
        $qualvalue = get_string('ccrt_reg_qualtxt', 'local_rtocompliance', (object) ['code' => $qcode, 'name' => $qname]);
    }
    $data['qualline'] = get_string($quallabelkey, 'local_rtocompliance', s($qualvalue));
}

// ── Get ALL course completers (unfiltered — used for student picker + counts) ─
// FIX-SUSPENDED-CERTS (v5.2.72): Removed u.suspended = 0 — suspended students who
// completed a course are still completers; their account status doesn't change that fact.
// u.suspended is included in SELECT so the table can badge suspended accounts.
// INITIAL-COMPLETION-DATE-FIX (v5.9.232): use the EARLIEST criterion completion
// timestamp from {course_completion_crit_compl} instead of the raw
// {course_completions}.timecompleted, which Moodle updates every time grades are
// re-saved.  The correlated COALESCE subquery falls back to cc.timecompleted
// for sites that use manual completion (no crit_compl rows exist).
$allcompleters = $DB->get_records_sql(
    "SELECT cc.userid,
            COALESCE(
                (SELECT MIN(ccc.timecompleted)
                   FROM {course_completion_crit_compl} ccc
                  WHERE ccc.userid = cc.userid
                    AND ccc.course = cc.course
                    AND ccc.timecompleted IS NOT NULL
                    AND ccc.timecompleted > 0),
                cc.timecompleted
            ) AS timecompleted,
            u.username, u.firstname, u.lastname, u.email,
            u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
            u.suspended
     FROM {course_completions} cc
     JOIN {user} u ON u.id = cc.userid
     WHERE cc.course = :courseid
       AND cc.timecompleted IS NOT NULL
       AND cc.timecompleted > 0
       AND u.deleted = 0
     ORDER BY u.lastname, u.firstname",
    ['courseid' => $courseid]
);

// NAT-FIX-5.2.4 (NAT-COMPLETION): Fallback — if Moodle {course_completions} is empty,
// check the live RTO enrolments table for students who achieved competency against
// this course's unit code (course.idnumber).  This covers students whose completion
// was recorded via NAT import (after the doenrol run creates course_completions) but
// also guards legacy sites where Moodle course completion tracking is not configured.
if (empty($allcompleters) && !empty($course->idnumber)) {
    // FIX-FALLBACK-OUTCOMES (v5.2.29): '52' (RPL not granted) removed — a denied RPL
    // application is not a completion. See the v6.3.30 note below for the current set.
    // OUTCOME-SET (v6.3.30): this fallback carried its own list which included '85' (Not yet
    // started) and '53' (deleted from the AVETMISS standard in Edition 2.1 and unknown to this
    // plugin). On a site without Moodle completion tracking it therefore offered certificates to
    // students who had NOT STARTED the unit. Both are removed.
    //
    // '61' (superseded subject) is kept — it is treated as a completion by qi_report.php,
    // nat_validate.php and student_profile.php, and dropping it would make superseded units
    // vanish from this list. '41' is kept for the same reason of not changing behaviour
    // silently, but note the plugin contradicts itself about it: avetmiss_codes.php calls it
    // "Incomplete due to RTO closure" while the v4.9.127 release note documents it as the VETiS
    // "Satisfactorily completed" code covering 88% of an audited real dataset. That needs
    // deciding deliberately against the current NCVER definition, not changing in passing here.
    [$insql, $inparams] = $DB->get_in_or_equal(
        ['20', '41', '51', '60', '61', '81'],
        SQL_PARAMS_NAMED,
        'oc'
    );
    $inparams['uc'] = $course->idnumber;
    // FIX-SUSPENDED-CERTS (v5.2.72): Removed u.suspended = 0. u.suspended added to SELECT.
    $allcompleters  = $DB->get_records_sql(
        "SELECT s.userid,
                e.activityenddate AS timecompleted,
                u.username, u.firstname, u.lastname, u.email,
                u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
                u.suspended
           FROM {local_rtocompliance_enrolments} e
           JOIN {local_rtocompliance_students} s ON s.id = e.studentid
           JOIN {user} u ON u.id = s.userid
          WHERE e.unitcode = :uc
            AND e.outcomeidentifier $insql
            AND u.deleted = 0
          ORDER BY u.lastname, u.firstname",
        $inparams
    );
}

$data['nocompleters'] = empty($allcompleters);
if (empty($allcompleters)) {
    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('generate_course_certs', 'local_rtocompliance'),
        get_string('certificates', 'local_rtocompliance'),
        new moodle_url('/local/rtocompliance/certificates.php'),
        'certificates'
    );
    echo local_rtocompliance_page_banner(get_string('generate_course_certs', 'local_rtocompliance'));
    echo $OUTPUT->render_from_template('local_rtocompliance/generate_course_certs', $data);
    echo $OUTPUT->footer();
    exit;
}

// ── Moodle course groups for this course ──────────────────────────────────────
$coursegroups = groups_get_all_groups($courseid);

// ── Apply group filter ────────────────────────────────────────────────────────
$filteredcompleters = $allcompleters;

if ($groupid > 0 && !empty($coursegroups[$groupid])) {
    $groupmembers = groups_get_members($groupid, 'u.id');
    $groupmemberids = array_keys($groupmembers);
    $filteredcompleters = array_filter(
        $allcompleters,
        function ($c) use ($groupmemberids) {
            return in_array($c->userid, $groupmemberids);
        }
    );
}

// ── Apply individual student filter ──────────────────────────────────────────
if ($studentid > 0) {
    $filteredcompleters = array_filter(
        $allcompleters,
        function ($c) use ($studentid) {
            return (int)$c->userid === $studentid;
        }
    );
}

$completers = $filteredcompleters;

// ── Build "has cert" lookup for filtered students ─────────────────────────────
$hascert = [];
if (!empty($completers)) {
    $alluserids = array_keys($completers);
    [$insql, $inparams] = $DB->get_in_or_equal($alluserids, SQL_PARAMS_NAMED, 'u');
    // FIX-HASCERT-SUPERSEDED (v5.0.5): exclude certs that have been superseded by a
    // force-regenerate (reissued_at IS NOT NULL). Those rows keep status='issued' for
    // audit trail continuity but a fresh cert exists for the same student+type, so
    // showing the old cert number as "Already Issued" is misleading. Only pick the
    // current (non-superseded) cert per student+type.
    $existingcerts = $DB->get_records_sql(
        "SELECT id, userid, certtype, qualificationcode, certnumber
         FROM {local_rtocompliance_certs}
         WHERE userid {$insql}
           AND status = 'issued'
           AND (reissued_at IS NULL OR reissued_at = 0)
         ORDER BY id ASC",
        $inparams
    );
    foreach ($existingcerts as $ec) {
        if (!isset($hascert[$ec->userid])) {
            $hascert[$ec->userid] = [];
        }
        $hascert[$ec->userid][$ec->certtype] = $ec->certnumber;
    }
}

// ── Counts for stat cards ─────────────────────────────────────────────────────
$needscert   = 0;
$alreadydone = 0;
foreach ($completers as $comp) {
    $res     = local_rtocompliance_resolve_cert_types_for_course($courseid, $comp->userid);
    $missing = false;
    foreach ($res['certtypes'] as $ct) {
        if (empty($hascert[$comp->userid][$ct])) {
            $missing = true;
        }
    }
    if ($missing) {
        $needscert++;
    } else {
        $alreadydone++;
    }
}

// ── Stat summary ──────────────────────────────────────────────────────────────
$data['filterlabel'] = '';
if ($groupid > 0 && !empty($coursegroups[$groupid])) {
    $data['filterlabel'] = get_string(
        'cgcc_showing_group',
        'local_rtocompliance',
        (object) ['count' => count($completers), 'name' => format_string($coursegroups[$groupid]->name)]
    );
} else if ($studentid > 0 && !empty($allcompleters[$studentid])) {
    $data['filterlabel'] = get_string(
        'cgcc_showing_student',
        'local_rtocompliance',
        (object) ['count' => count($completers), 'name' => s(fullname($allcompleters[$studentid]))]
    );
}

$data['tiles'] = local_rtocompliance_render_summary_tiles([
    ['value' => count($completers),
        'label' => get_string($data['filterlabel'] ? 'gencerts_filtered' : 'gencerts_completers', 'local_rtocompliance')],
    ['value' => $needscert, 'label' => get_string('gencerts_needcert', 'local_rtocompliance'), 'valueclass' => 'text-warning'],
    ['value' => $alreadydone, 'label' => get_string('gencerts_issued', 'local_rtocompliance'), 'valueclass' => 'text-success'],
]);

// ── Archive course switcher — jump to sibling archive course ──────────────────
// Appears above the filter bar when the current course lives inside a category
// that has a parent category (e.g. Qual > Archive S2 2010 > TLJA5061). Shows all
// other courses in sibling categories so the admin can switch archive periods.
$data['hassiblings'] = !empty($siblingcourses);
if (!empty($siblingcourses)) {
    $data['siblinggotourl'] = (new moodle_url('/local/rtocompliance/generate_course_certs.php'))->out(false) . '?courseid=';
    $data['siblinggroups'] = [];
    $lastcat = null;
    foreach ($siblingcourses as $sc) {
        $sccat = format_string($sc->catname);
        if ($lastcat === null || $sccat !== $lastcat) {
            $data['siblinggroups'][] = ['label' => $sccat, 'options' => []];
            $lastcat = $sccat;
        }
        $data['siblinggroups'][count($data['siblinggroups']) - 1]['options'][] = [
            'id' => (int)$sc->id,
            'name' => format_string($sc->fullname),
        ];
    }
    $data['siblingcount'] = get_string(
        count($siblingcourses) === 1 ? 'cgcc_sibling_count_one' : 'cgcc_sibling_count',
        'local_rtocompliance',
        count($siblingcourses)
    );
}

// ── Filter bar ────────────────────────────────────────────────────────────────
$data['filterurl'] = (new moodle_url('/local/rtocompliance/generate_course_certs.php', ['courseid' => $courseid]))->out(false);
$data['groupall'] = ($groupid === 0);
$data['groups'] = [];
foreach ($coursegroups as $cg) {
    $data['groups'][] = ['id' => $cg->id, 'name' => format_string($cg->name), 'selected' => ($groupid === (int)$cg->id)];
}
$data['studentall'] = ($studentid === 0);
$data['students'] = [];
foreach ($allcompleters as $ac) {
    $data['students'][] = [
        'id' => $ac->userid,
        'label' => get_string(
            'cgcc_studentoption',
            'local_rtocompliance',
            (object) ['name' => fullname($ac), 'username' => $ac->username, 'email' => $ac->email]
        ),
        'selected' => ($studentid === (int)$ac->userid),
    ];
}
$data['hasfilter'] = ($groupid || $studentid);
$data['groupid'] = $groupid;
$data['studentid'] = $studentid;

// ── Bulk form ─────────────────────────────────────────────────────────────────
$data['formurl'] = (new moodle_url(
    '/local/rtocompliance/generate_course_certs.php',
    [
        'courseid' => $courseid,
        'action'   => 'generate',
        'sesskey'  => sesskey(),
    ]
))->out(false);
$data['issuemissing'] = ($forceregen == 0);
$data['forceregen'] = ($forceregen == 1);

// ── USI PREFLIGHT (v6.3.13) ───────────────────────────────────────────────────
// A Statement of Attainment / Testamur / Record of Results cannot be issued without a USI
// verified with the USI Registry — the issuance gate refuses them before any credit is
// consumed. A Completion Certificate for a non-accredited course is NOT gated, which is why
// this page appeared to work while Generate by Qualification did not. Resolve the cert types
// and the USI status for every listed student up front, so an ineligible row is visibly
// unselectable instead of silently refused after the admin confirms a charge.
$gccmissingsettings = local_rtocompliance_missing_cert_settings();
$gccusimap    = local_rtocompliance_usi_issue_status_map(
    array_map(
        function ($c) {
                return (int) $c->userid;
        },
        array_values($completers)
    )
);
$gcctypes     = [];
$gccblockedby = [];
$gccreasons   = [];
$gccblocked   = 0;
$gcceligible  = 0;
foreach ($completers as $gcccomp) {
    $gccuid            = (int) $gcccomp->userid;
    $gccres            = local_rtocompliance_resolve_cert_types_for_course($courseid, $gccuid);
    $gcctypes[$gccuid] = $gccres;
    $gccgated          = local_rtocompliance_usi_certtypes_are_gated($gccres['certtypes']);
    // The gate has THREE pre-credit refusals, not one. Model all of them, or the page keeps
    // a path where the admin confirms a charge and gets a silent no-op:
    // NO_USI / USI_UNVERIFIED   — no verified USI
    // MISSING_RTO_SETTINGS      — RTO legal name / provider code / signatory unset
    // NO_UNITS                  — a statement/record with no units AND no qualification code
    $gccemptydoc = !empty(array_intersect($gccres['certtypes'], ['statement', 'record']))
        && empty($gccres['units'])
        && trim((string) ($gccres['qualificationcode'] ?? '')) === '';

    $gccreason = '';
    if ($gccgated && !empty($gccmissingsettings)) {
        $gccreason = get_string('cgcc_hold_settings', 'local_rtocompliance', implode(', ', $gccmissingsettings));
    } else if ($gccgated && $gccemptydoc) {
        $gccreason = get_string('cgcc_hold_emptydoc', 'local_rtocompliance');
    } else if ($gccgated && empty($gccusimap[$gccuid]['canissue'])) {
        $gccreason = $gccusimap[$gccuid]['reason'] ?? get_string('cgcc_hold_nousi', 'local_rtocompliance');
    }

    $gccok                 = ($gccreason === '');
    $gccreasons[$gccuid]   = $gccreason;
    $gccblockedby[$gccuid] = !$gccok;
    if ($gccok) {
        $gcceligible++;
    } else {
        $gccblocked++;
    }
}

$data['missingsettings'] = !empty($gccmissingsettings) ? implode(', ', $gccmissingsettings) : '';
$data['settingsurl'] = (new moodle_url(
    '/local/rtocompliance/plugin_settings.php',
    ['section' => 'local_rtocompliance_settings']
))->out(false);
$data['usicallout'] = local_rtocompliance_usi_blocked_callout(
    $gccblocked,
    count($completers),
    get_string('cgcc_usicallout_extra', 'local_rtocompliance')
);
$data['selectable'] = ($gccblocked > 0)
    ? get_string('cgcc_selectable', 'local_rtocompliance', (object) ['eligible' => $gcceligible, 'total' => count($completers)])
    : '';

// ── Credit cost confirmation modal (CERT-COST-POPUP) ─────────────────────────
$PAGE->requires->js_call_amd(
    'local_rtocompliance/generate_course_certs',
    'confirm',
    [(int) $gcpbalanceval, local_rtocompliance_credits_info_url()]
);

// ── Student table ─────────────────────────────────────────────────────────────
$data['nomatch'] = empty($completers);
$data['rows'] = [];
foreach ($completers as $comp) {
    // USI-PREFLIGHT (v6.3.13): resolved once in the preflight pass above.
    $res    = $gcctypes[(int)$comp->userid] ?? local_rtocompliance_resolve_cert_types_for_course($courseid, $comp->userid);
    $types  = $res['certtypes'];
    $labels = array_map(
        function ($t) use ($certtypelabels) {
            return $certtypelabels[$t] ?? $t;
        },
        $types
    );

    $allissued = true;
    $certnums  = [];
    foreach ($types as $ct) {
        if (!empty($hascert[$comp->userid][$ct])) {
            $certnums[] = $hascert[$comp->userid][$ct];
        } else {
            $allissued = false;
        }
    }

    // In force-regen mode all rows are selectable; in issue-missing mode only unchecked by default
    // USI-PREFLIGHT (v6.3.13): hold students whose certificate types require a verified USI.
    $usistatus  = $gccusimap[(int)$comp->userid] ?? ['status' => 'norecord', 'canissue' => false, 'usi' => '', 'reason' => ''];
    $usigated   = local_rtocompliance_usi_certtypes_are_gated($types);
    $usiheld    = !empty($gccblockedby[(int)$comp->userid]);
    $holdreason = $gccreasons[(int)$comp->userid] ?? '';

    // FIX-SUSPENDED-CERTS (v5.2.72): Badge suspended accounts (read-only).
    // NO-CORE-WRITES (v5.9.411): the per-row "Activate account" checkbox was removed
    // — the plugin no longer unsuspends Moodle accounts. Suspended students can still
    // be issued certificates; activate the account (if wanted) in Moodle user admin.
    $issuspended = !empty($comp->suspended);

    // Highlight rows with existing certs differently if we might regenerate them.
    $rowclass = $issuspended ? 'table-danger' : '';
    if ($usiheld && !$issuspended) {
        // Suspended keeps its own (stronger) tint; the USI hold is still conveyed by the
        // disabled tick box, the badge and the reason text in the USI column.
        $rowclass = 'table-warning';
    } else if (!$issuspended) {
        if (!$allissued) {
            $rowclass = 'table-warning';
        } else if ($alreadydone > 0) {
            $rowclass = 'table-light';
        }
    }

    $studentidentifier = (string) $comp->username;
    if (!empty($comp->email)) {
        $studentidentifier .= ' · ' . $comp->email;
    }

    $data['rows'][] = [
        'userid' => (int)$comp->userid,
        'rowclass' => $rowclass,
        'needscert' => !$allissued,
        'allissued' => $allissued,
        'held' => $usiheld,
        'checked' => !$usiheld && !$allissued,
        'checktitle' => $usiheld
            ? get_string(
                'cgcc_t_cannotissue',
                'local_rtocompliance',
                $holdreason !== '' ? $holdreason : get_string('cgcc_t_refused', 'local_rtocompliance')
            )
            : get_string('cgcc_t_selectstudent', 'local_rtocompliance'),
        'profileurl' => (new moodle_url('/user/profile.php', ['id' => $comp->userid]))->out(false),
        'fullname' => fullname($comp),
        'suspended' => $issuspended,
        'identifier' => $studentidentifier,
        'completed' => userdate($comp->timecompleted, '%d %b %Y'),
        'usigated' => $usigated,
        'usibadge' => $usigated ? local_rtocompliance_usi_status_badge($usistatus) : '',
        'holdreason' => ($usigated && $usiheld) ? $holdreason : '',
        // Only offer the USI fix link when the USI is actually what is wrong — telling an
        // admin to fix a USI that is already verified is worse than saying nothing.
        'fixlink' => ($usigated && $usiheld && $holdreason !== '' && empty($usistatus['canissue']))
            ? local_rtocompliance_usi_fix_link((int)$comp->userid) : '',
        'types' => implode(' + ', $labels),
        'certnums' => $certnums ? implode(', ', $certnums) : '—',
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('generate_course_certs', 'local_rtocompliance'),
    get_string('certificates', 'local_rtocompliance'),
    new moodle_url('/local/rtocompliance/certificates.php'),
    'certificates'
);
echo local_rtocompliance_page_banner(get_string('generate_course_certs', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/generate_course_certs', $data);
echo $OUTPUT->footer();

// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Plain-language label for a certificate type resolution reason.
 *
 * @param string $reason Reason code from local_rtocompliance_resolve_cert_types_for_course().
 * @return string Label, or the code itself when unknown.
 */
function local_rtocompliance_cert_reason_label(string $reason): string {
    $known = [
        'non_accredited',
        'unit_code_detected',
        'nationally_recognised_no_qualbuilder',
        'nationally_recognised_course_settings_only',
        'skillset_or_singleunit',
        'full_qualification',
        'partial_qualification',
    ];
    return in_array($reason, $known, true)
        ? get_string('cgcc_reason_' . str_replace('_', '', $reason), 'local_rtocompliance')
        : $reason;
}
