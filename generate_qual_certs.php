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
 * RTO Compliance plugin — generate_qual_certs.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// GEN-BY-QUAL (v5.2.72) — Suspended students now appear in the completion list with a
// SUSPENDED badge. Certificate generation works regardless of account status — completing
// a qualification is a historical fact independent of current account state. Admins can
// tick the "Activate account" checkbox per student to unsuspend as part of the generation.
// GEN-BY-QUAL (v5.2.0) — Bulk-generate Testamur + Record of Results for all students
// who have completed every linked unit-of-competency course in a full qualification.
//
// Flow:
// 1. No qualid param  → show picker: lists active qualifications from qualbuilder.
// 2. qualid given     → find all students who completed ALL linked unit-courses.
// 3. POST action=generate → issue testamur + record for each selected student.
//
// This is the qualification-level counterpart to generate_course_certs.php.
// That page operates on a single Moodle course (unit of competency).
// This page operates on a full qualification entry in the Qualification Builder
// and always issues Testamur + Record of Results — never SoA or Completion Cert.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_generate_qual_certs');
require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:issuecerts', $context);

$qualid     = optional_param('qualid', 0, PARAM_INT);
$action     = optional_param('action', '', PARAM_ALPHA);
$sendemail  = optional_param('sendemail', 1, PARAM_INT);
$forceregen = optional_param('forceregen', 0, PARAM_INT);

// ── No qualification selected — show picker ───────────────────────────────────
if (!$qualid) {
    $PAGE->set_url('/local/rtocompliance/generate_qual_certs.php');
    $PAGE->set_title(get_string('cgqc_title', 'local_rtocompliance'));
    $PAGE->set_heading(get_string('cgqc_title', 'local_rtocompliance'));
    $PAGE->add_body_class('path-local-rtocompliance');

    // The same qualification code is legitimately held more than once — one row per
    // semester intake, distinguished by streamname (e.g. "26 DCB S1" / "26 DCB S2").
    // Select streamname and the linked unit count so the picker can tell them apart;
    // code + name alone renders identical options.
    $quals = $DB->get_records_sql(
        "SELECT q.id, q.qualificationcode, q.qualificationname, q.streamname,
                q.totalunits,
                (SELECT COUNT(1)
                   FROM {local_rtocompliance_qualunits} qu
                  WHERE qu.qualbuilderid = q.id
                    AND qu.selected = 1
                    AND qu.status = 'active') AS linkedunits
         FROM {local_rtocompliance_qualbuilder} q
         WHERE q.producttype = 'qualification'
           AND q.status = 'active'
         ORDER BY q.qualificationcode ASC, q.streamname ASC, q.qualificationname ASC"
    );

    $options = [];
    foreach ($quals as $q) {
        // Intake/stream is what actually separates two rows sharing a code.
        $stream = trim((string) ($q->streamname ?? ''));
        // Unit count makes an unpopulated or short-linked intake obvious before selection.
        $units = (int) ($q->linkedunits ?? 0);
        $total = (int) ($q->totalunits ?? 0);
        $a = (object) [
            'code' => s($q->qualificationcode),
            'name' => format_string($q->qualificationname),
            'stream' => format_string($stream),
            'units' => $units,
            'total' => $total,
            'id' => (int) $q->id,
        ];
        $unitkey = ($units === 1 ? 'cgqc_units_one' : 'cgqc_units') . (($total > 0 && $total !== $units) ? '_of' : '');
        $a->unitstext = get_string($unitkey, 'local_rtocompliance', $a);
        $options[] = [
            'id' => (int) $q->id,
            'label' => get_string($stream !== '' ? 'cgqc_qualoption_stream' : 'cgqc_qualoption', 'local_rtocompliance', $a),
        ];
    }

    $data = [
        'hasquals' => !empty($quals),
        'options' => $options,
        'formurl' => (new moodle_url('/local/rtocompliance/generate_qual_certs.php'))->out(false),
        'qualbuilderurl' => (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false),
        'courseurl' => (new moodle_url('/local/rtocompliance/generate_course_certs.php'))->out(false),
    ];

    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('generate_qual_certs', 'local_rtocompliance'),
        get_string('certificates', 'local_rtocompliance'),
        new moodle_url('/local/rtocompliance/certificates.php'),
        'certificates'
    );
    echo local_rtocompliance_page_banner(get_string('generate_qual_certs', 'local_rtocompliance'));
    echo $OUTPUT->render_from_template('local_rtocompliance/generate_qual_certs_picker', $data);
    echo $OUTPUT->footer();
    exit;
}

// ── Qualification selected ────────────────────────────────────────────────────
$qual = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $qualid], '*', MUST_EXIST);

$PAGE->set_url('/local/rtocompliance/generate_qual_certs.php', ['qualid' => $qualid]);
$PAGE->set_title(get_string('cgqc_title_qual', 'local_rtocompliance', format_string($qual->qualificationname)));
$PAGE->set_heading(get_string('cgqc_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// All unit-courses linked to this qualification (for completion detection).
// BUG-D-FIX (v5.9.221): added AND selected = 1 so the SOURCE 1 HAVING check
// requires completion of courses linked to REQUIRED units only, not all active units.
// BUG-VARIANT-UNION-FIX (v5.9.293): also collect variant courses from qualunit_courses
// so that SOURCE 1's completion timestamp lookup (course_completion_crit_compl) and the
// {course_completions} fallback capture students who completed via a variant course.
// NOTE: SOURCE 1's HAVING check uses $effectivelinkedunitcount (primary + variant + cat-tree
// unit count) so that pure category-tree QBs (where $numlinkedcourses = 0) are not silently
// skipped.  SOURCE 2 (enrolment-based) is always the authoritative completers fallback.
$dbmangcq = $DB->get_manager();
$linkedcourseids = $DB->get_fieldset_sql(
    "SELECT DISTINCT courseid
     FROM {local_rtocompliance_qualunits}
     WHERE qualbuilderid = :qbid
       AND courseid IS NOT NULL
       AND status = 'active'
       AND selected = 1",
    ['qbid' => $qualid]
);
$numlinkedcourses = count($linkedcourseids);

// Build the full set of all delivery courseids (primary + variants) for timestamp
// lookups.  Do NOT use this expanded set for the SOURCE 1 HAVING COUNT check.
$alllinkedcourseids = $linkedcourseids;
if ($dbmangcq->table_exists('local_rtocompliance_qualunit_courses')) {
    $variantcourseids = $DB->get_fieldset_sql(
        "SELECT DISTINCT quc.courseid
           FROM {local_rtocompliance_qualunit_courses} quc
           JOIN {local_rtocompliance_qualunits} qu ON qu.id = quc.qualunitid
          WHERE qu.qualbuilderid = :qbid
            AND qu.selected = 1
            AND qu.status = 'active'
            AND quc.courseid IS NOT NULL",
        ['qbid' => $qualid]
    );
    if ($variantcourseids) {
        $alllinkedcourseids = array_values(
            array_unique(
                array_merge($alllinkedcourseids, array_map('intval', $variantcourseids))
            )
        );
    }
}

// COURSE-MAP-TABLE (v5.9.335): replaced the runtime category-tree regex walk with a
// single JOIN against local_rtocompliance_course_map (the admin-managed source of truth).
// $cattreepairs still accumulates (qualunitid, courseid) tuples for SOURCE 1; the data
// now comes from the table rather than regex-parsing category/course names on every page
// load.
//
// Fallback: if the map table doesn't exist (pre-upgrade) OR has no rows for this qual
// (not yet seeded), the legacy regex walk fires so nothing breaks during transition.
$cattreepairs    = [];   // [['quid' => int, 'cid' => int], …]
$gcqmapexists   = $dbmangcq->table_exists('local_rtocompliance_course_map');
$gcqqualcode    = strtoupper(trim((string)$qual->qualificationcode));

// SYNC-BEFORE-CERT (v5.9.337): Run a targeted reseed for this specific qualification
// before the map lookup so that any semester-copy courses added since the last nightly
// sync are captured before this certificate is generated. Passing $gcqqualcode scopes
// the BFS walk to one qual's category tree — typically < 100ms even on large installs.
// Existing confirmed/manual entries are never overwritten (INSERT-or-skip semantics).
if ($gcqmapexists && !empty($gcqqualcode)) {
    local_rtocompliance_seed_course_map($gcqqualcode);
}

$gcqmaphasrows  = $gcqmapexists && !empty($gcqqualcode)
    && $DB->record_exists('local_rtocompliance_course_map', ['qualcode' => $gcqqualcode]);

if ($gcqmaphasrows) {
    // New path: one JOIN query, sub-millisecond on indexed table.
    $maprows = $DB->get_records_sql(
        "SELECT cm.courseid, qu.id AS qualunitid
           FROM {local_rtocompliance_course_map} cm
           JOIN {local_rtocompliance_qualunits} qu
             ON qu.qualbuilderid = :qbid
            AND qu.unitcode      = cm.unitcode
            AND qu.selected      = 1
            AND qu.status        = 'active'
          WHERE cm.qualcode = :qcode",
        ['qbid' => $qualid, 'qcode' => $gcqqualcode]
    );
    foreach ($maprows as $mr) {
        $cid = (int)$mr->courseid;
        if (!in_array($cid, $alllinkedcourseids)) {
            $alllinkedcourseids[] = $cid;
        }
        $cattreepairs[] = ['quid' => (int)$mr->qualunitid, 'cid' => $cid];
    }
} else if (!empty($gcqqualcode)) {
    // Legacy fallback: runtime regex walk (used when map not yet seeded).
    $gcqrootcatid  = local_rtocompliance_get_qual_root_category_id($gcqqualcode);
    $gcqsubtreeids = $gcqrootcatid > 0
        ? local_rtocompliance_get_category_subtree_ids($gcqrootcatid)
        : [];
    if ($gcqsubtreeids) {
        $gcqunits = $DB->get_records_sql(
            "SELECT id AS quid, unitcode FROM {local_rtocompliance_qualunits}
              WHERE qualbuilderid = :qbid AND selected = 1 AND status = 'active'
                AND unitcode IS NOT NULL AND unitcode != ''",
            ['qbid' => $qualid]
        );
        foreach ($gcqunits as $gu) {
            $catcourses = local_rtocompliance_get_category_tree_courseids_for_unit(
                $gcqrootcatid,
                $gu->unitcode,
                $gcqsubtreeids
            );
            foreach ($catcourses as $cid) {
                if (!in_array($cid, $alllinkedcourseids)) {
                    $alllinkedcourseids[] = (int)$cid;
                }
                $cattreepairs[] = ['quid' => (int)$gu->quid, 'cid' => (int)$cid];
            }
        }
    }
}

// SOURCE-1-EFFECTIVE-UNIT-COUNT: units with at least one linked course (primary,
// variant, OR course-map). $numlinkedcourses only counts QB primary links; for
// map-only QBs it would be 0, silently skipping SOURCE 1.
if ($dbmangcq->table_exists('local_rtocompliance_qualunit_courses')) {
    $effectivelinkedunitqids = $DB->get_fieldset_sql(
        "SELECT DISTINCT qu.id
           FROM {local_rtocompliance_qualunits} qu
           LEFT JOIN {local_rtocompliance_qualunit_courses} quc ON quc.qualunitid = qu.id
          WHERE qu.qualbuilderid = :qbid AND qu.selected = 1 AND qu.status = 'active'
            AND (qu.courseid IS NOT NULL OR quc.courseid IS NOT NULL)",
        ['qbid' => $qualid]
    );
} else {
    $effectivelinkedunitqids = $DB->get_fieldset_sql(
        "SELECT DISTINCT id FROM {local_rtocompliance_qualunits}
          WHERE qualbuilderid = :qbid AND selected = 1 AND status = 'active'
            AND courseid IS NOT NULL",
        ['qbid' => $qualid]
    );
}
if (!empty($cattreepairs)) {
    $cattreeqids             = array_values(array_unique(array_column($cattreepairs, 'quid')));
    $effectivelinkedunitqids = array_values(
        array_unique(
            array_merge($effectivelinkedunitqids, array_map('intval', $cattreeqids))
        )
    );
}
$effectivelinkedunitcount = count($effectivelinkedunitqids);

// All units for the certificate Record of Results.
$allunits = local_rtocompliance_get_qualbuilder_unit_list($qualid);

// ── POST: bulk generation ─────────────────────────────────────────────────────
if ($action === 'generate' && confirm_sesskey()) {
    // FIX-CERT-TIMEOUT (v5.2.33): Same fix as generate_course_certs.php — release session
    // lock and extend time limit. Bulk testamur + record generation (2 certs per student)
    // is the slowest cert operation; without these guards it reliably hits the 30s limit.
    $userids         = optional_param_array('userids', [], PARAM_INT);
    $activateuserids = optional_param_array('activate_userids', [], PARAM_INT);
    $forceregen      = optional_param('forceregen', 0, PARAM_INT);
    $sendemail       = optional_param('sendemail', 1, PARAM_INT);

    // This check must run BEFORE write_close(), or its redirect message is queued into a
    // session that can no longer be written and the admin sees a bare page reload.
    if (empty($userids)) {
        redirect($PAGE->url, get_string('cgcc_nostudents', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_WARNING);
    }

    \core\session\manager::write_close();
    \core_php_time_limit::raise(300);
    raise_memory_limit(MEMORY_HUGE);

    // NO-CORE-WRITES (v5.9.411): removed the auto-unsuspend of Moodle {user}
    // accounts on certificate generation. Activating an account is an explicit
    // admin decision in Moodle user management, not a side-effect of issuing a
    // certificate — the plugin no longer writes to the core {user} table.
    unset($activateuserids);

    $issued              = 0;
    $skipped             = 0;
    $usiskipped          = 0; // USI-SKIP-REPORTING (v6.3.13)
    $failed              = 0;
    $voided              = 0;
    $messages            = [];
    $creditsexhausted    = false; // CERT-CREDITS-BREAK-FIX (v5.9.297)
    // ROR-PAGE-ALERT (v5.9.350): count students whose Record of Results
    // required continuation pages so we can surface a notice at the end.
    $multipagerorcount   = 0;
    $multipagerornames   = [];

    foreach ($userids as $userid) {
        if ($creditsexhausted) {
            // CERT-CREDITS-BREAK-FIX (v5.9.297): old code used 'break 2' which silently
            // killed both the cert-type loop and the student loop, giving the admin no
            // indication of how many students were skipped.  Now we track the flag and
            // break cleanly at the outer loop boundary so the summary counts are correct.
            $failed++;
            $messages[] = get_string(
                'cgqc_msg_notattempted',
                'local_rtocompliance',
                fullname(core_user::get_user($userid) ?: (object)['firstname' => '', 'lastname' => $userid])
            );
            continue;
        }

        $user = core_user::get_user($userid);
        if (!$user) {
            $failed++;
            continue;
        }

        // BUG-C-FIX (v5.9.221): Look up this student's actual AVETMISS outcome per unit
        // (Competent, RPL, Credit Transfer, etc.) from their enrolment records so the
        // Record of Results cert shows the real outcome, not a hardcoded "Competent".
        // Requires local_rtocompliance_students.id (studentid), not the Moodle userid.
        // UNITS-BLEED-FIX (v6.3.13): $unitsforcert was never reset inside this loop, so a
        // student with no local_rtocompliance_students row inherited the PREVIOUS student's
        // per-unit outcomes on their Record of Results. qual_cert_hub.php and ajax.php both
        // initialise it per iteration; this page did not.
        $unitsforcert       = [];
        $issuedthisstudent  = 0;
        $heldthisstudent    = 0;
        $skippedthisstudent = 0;
        $failedthisstudent  = 0;

        $studentrec = $DB->get_record('local_rtocompliance_students', ['userid' => $userid], 'id', IGNORE_MISSING);
        if ($studentrec) {
            $unitsforcert = local_rtocompliance_get_qualbuilder_unit_list_with_outcomes($qual->id, $studentrec->id);
        }
        // Fall back to the qual-level list (outcome='20' for all) when no student record exists.
        if (empty($unitsforcert)) {
            $unitsforcert = $allunits;
        }

        foreach (['testamur', 'record'] as $certtype) {
            // Look for an existing active (non-superseded) cert for this qual + type.
            $existingcert = $DB->get_record_sql(
                "SELECT * FROM {local_rtocompliance_certs}
                 WHERE userid           = :userid
                   AND certtype         = :certtype
                   AND qualificationcode = :qualcode
                   AND status           = 'issued'
                   AND (reissued_at IS NULL OR reissued_at = 0)
                 LIMIT 1",
                ['userid' => $userid, 'certtype' => $certtype, 'qualcode' => $qual->qualificationcode]
            );

            if ($existingcert && !$forceregen) {
                $skipped++;
                $skippedthisstudent++;
                continue;
            }
            // VOID-AFTER-ISSUE (v6.3.13): the old certificate used to be superseded HERE,
            // before the issuance gate ran. When the gate then refused the replacement
            // (no verified USI, missing RTO details, no units) the student was left holding
            // nothing at all, and $voided reported the loss as a success. The void now
            // happens only after the replacement exists — see below.

            // INITIAL-COMPLETION-DATE-FIX (v5.9.232): look up the EARLIEST
            // criterion completion timestamp from {course_completion_crit_compl}
            // across all linked courses for this qualification.  $allcompleters
            // is not yet in scope here (it is built for the display path below),
            // so we query directly.  $linkedcourseids IS in scope (line 117).
            $initialtimecompleted = 0;
            // Use $alllinkedcourseids (primary + variants) so a student who
            // completed via a variant course gets the correct earliest timestamp.
            if (!empty($alllinkedcourseids)) {
                [$ltcinsql, $ltcparams] = $DB->get_in_or_equal(
                    $alllinkedcourseids,
                    SQL_PARAMS_NAMED,
                    'ltc'
                );
                $ltcparams['ltcuid'] = $userid;
                $ltcts = (int) $DB->get_field_sql(
                    "SELECT MIN(timecompleted)
                       FROM {course_completion_crit_compl}
                      WHERE userid = :ltcuid
                        AND course $ltcinsql
                        AND timecompleted IS NOT NULL
                        AND timecompleted > 0",
                    $ltcparams
                );
                if ($ltcts > 0) {
                    $initialtimecompleted = $ltcts;
                } else {
                    // Fallback: MIN from {course_completions} when no
                    // crit_compl rows exist (e.g. manual completion mode).
                    [$ltcinsql2, $ltcparams2] = $DB->get_in_or_equal(
                        $alllinkedcourseids,
                        SQL_PARAMS_NAMED,
                        'ltcf'
                    );
                    $ltcparams2['ltcfuid'] = $userid;
                    $initialtimecompleted = (int) $DB->get_field_sql(
                        "SELECT MIN(timecompleted)
                           FROM {course_completions}
                          WHERE userid = :ltcfuid
                            AND course $ltcinsql2
                            AND timecompleted IS NOT NULL
                            AND timecompleted > 0",
                        $ltcparams2
                    );
                }
            }
            $result = local_rtocompliance_programmatic_issue_cert(
                $userid,
                $certtype,
                $qual->qualificationcode,
                $qual->qualificationname,
                $unitsforcert,
                time(),
                'default',
                $sendemail,
                $initialtimecompleted
            );

            if ($result['ok']) {
                // VOID-AFTER-ISSUE (v6.3.13): the replacement exists, so it is now safe to
                // supersede the certificate it replaces.
                if ($forceregen && $existingcert) {
                    $DB->update_record(
                        'local_rtocompliance_certs',
                        (object)[
                            'id'           => $existingcert->id,
                            'reissued_at'  => time(),
                            'notes'        => trim(
                                ($existingcert->notes ?? '')
                                . "\n[Superseded by force-regenerate — Generate Qualification Certificates]"
                            ),
                            'timemodified' => time(),
                        ]
                    );
                    if (!empty($existingcert->verifytoken)) {
                        local_rtocompliance_update_registry_status($existingcert->verifytoken, 'superseded');
                    }
                    $voided++;
                }
                $issued++;
                $issuedthisstudent++;
                $messages[] = get_string(
                    'cgcc_msg_issued',
                    'local_rtocompliance',
                    (object) ['name' => fullname($user), 'certtype' => $certtype, 'certnumber' => $result['certnumber']]
                );
                // ROR-PAGE-ALERT (v5.9.350): after the 'record' cert is inserted,
                // render it in-memory so cert_template_renderer::$lastrorpagecount
                // is populated from this student's actual unit list.  programmatic_issue_cert()
                // only writes a DB row — no PDF is produced until download time — so we
                // must trigger an explicit render here to count continuation pages reliably.
                // Memory and time limits are already raised by the block above (MEMORY_HUGE /
                // 300 s), so the extra render is safe.  The returned bytes are discarded.
                if ($certtype === 'record' && !empty($result['certid'])) {
                    try {
                        $rorcert = $DB->get_record('local_rtocompliance_certs', ['id' => $result['certid']]);
                        if ($rorcert) {
                            local_rtocompliance_render_certificate_pdf_string($rorcert, $user);
                            $rorpages = \local_rtocompliance\cert_template_renderer::$lastrorpagecount;
                            if ($rorpages > 1) {
                                $multipagerorcount++;
                                $multipagerornames[] = fullname($user) . ' (' . $rorpages . ' pages)';
                            }
                        }
                    } catch (\Throwable $rorex) {
                        // Non-fatal: page-count probe failed, skip the alert for this student.
                        debugging('ROR-PAGE-ALERT render probe failed for cert ' . $result['certid'] . ': ' . $rorex->getMessage(), DEBUG_DEVELOPER);
                    }
                }
                if ($forceregen && $existingcert && !empty($result['certid'])) {
                    $DB->update_record(
                        'local_rtocompliance_certs',
                        (object)[
                            'id'             => $result['certid'],
                            'replacement_of' => $existingcert->id,
                            'notes'          => 'Force-regenerated via Generate Qualification Certificates',
                            'timemodified'   => time(),
                        ]
                    );
                }
            } else if ($result['error'] === 'INSUFFICIENT_CREDITS') {
                // CERT-CREDITS-BREAK-FIX (v5.9.297): replaced 'break 2' with a flag so
                // the outer loop counts remaining students as failed and the summary shows
                // exactly how many were skipped due to credit exhaustion.
                $messages[] = get_string('cgcc_msg_nocredits', 'local_rtocompliance', fullname($user));
                $failed++;
                $creditsexhausted = true;
                break; // Break inner (cert-type) loop only; outer loop checks flag
            } else if (
                !empty($result['skipped'])
                || in_array(($result['error'] ?? ''), ['NO_USI', 'USI_UNVERIFIED', 'MISSING_RTO_SETTINGS', 'NO_UNITS'], true)
            ) {
                // USI-SKIP-REPORTING (v6.3.13): a Clause-12 USI refusal is not a failure and it
                // costs nothing — the gate runs before credits are consumed. Previously this page
                // had no skipped branch at all (generate_course_certs.php and qual_cert_hub.php
                // both do), so the plain-English $result['reason'] was thrown away and the admin
                // saw only 'FAILED: NO_USI' buried in a truncated summary.
                $usiskipped++;
                $heldthisstudent++;
                $messages[] = get_string(
                    'cgqc_msg_notissued',
                    'local_rtocompliance',
                    (object) [
                        'name' => fullname($user),
                        'certtype' => $certtype,
                        'reason' => $result['reason'] ?? get_string('cgqc_msg_refused', 'local_rtocompliance'),
                    ]
                );
            } else {
                $messages[] = get_string(
                    'cgcc_msg_failed',
                    'local_rtocompliance',
                    (object) [
                        'name' => fullname($user),
                        'error' => $result['error'] ?? get_string('cgqc_msg_unknownerror', 'local_rtocompliance'),
                    ]
                );
                $failed++;
                $failedthisstudent++;
            }
        }

        // AUTOCERT-COMPLETE-FIX (v5.9.297): mark the autocert queue row 'complete' after
        // certs are issued for this student.  Previously the row stayed 'pending' forever
        // causing the admin queue to show historical completions as still outstanding.
        // We only do this when: a studentrec exists, credits were not exhausted mid-loop
        // (which would mean zero certs were issued for this student), and at least one
        // cert was successfully issued during this entire POST run so far.
        // AUTOCERT-FALSE-COMPLETE-FIX (v6.3.13): the condition below used to be
        // "$studentrec && !$creditsexhausted", which flipped the queue row to 'complete'
        // even when every certificate was refused by the USI gate. process_enrolment_task.php
        // then never re-queues a student whose row is 'complete', so the certificate stayed
        // missing forever — even after the USI was later verified — and certsissued was
        // inflated by 1 despite zero certificates existing. Mirrors qual_cert_hub.php.
        if (
            $studentrec && !$creditsexhausted
            && ($issuedthisstudent > 0 || $skippedthisstudent > 0
                || $heldthisstudent > 0 || $failedthisstudent > 0)
        ) {
            $autocertrow = $DB->get_record(
                'local_rtocompliance_autocerts',
                [
                    'studentid'     => $studentrec->id,
                    'qualbuilderid' => $qualid,
                    'status'        => 'pending',
                ]
            );
            if ($autocertrow) {
                $autocertupdate = (object)[
                    'id'            => $autocertrow->id,
                    'timeprocessed' => time(),
                ];
                // ORDER MATTERS: a hold outranks "already had one". A student who holds
                // their Testamur but whose Record of Results was refused sets BOTH
                // $skippedthisstudent and $heldthisstudent — closing the row there would
                // strand the missing Record exactly as the original bug did.
                if ($heldthisstudent > 0 || $failedthisstudent > 0) {
                    // Refused before any credit was charged, or a hard error (DB insert,
                    // credit service). Either way this student is not finished, so leave the
                    // row re-runnable rather than closing it over a missing certificate.
                    // NB: nothing issues it automatically — an admin re-runs this page or uses
                    // Process Queue in the Qual Cert Hub.
                    $autocertupdate->status = 'pending';
                } else if ($issuedthisstudent > 0) {
                    $autocertupdate->status      = 'complete';
                    $autocertupdate->certsissued = ($autocertrow->certsissued ?? 0) + $issuedthisstudent;
                } else {
                    // Already holds every certificate — the queue row is genuinely done.
                    // This is the v5.9.297 case and must keep closing, or the admin queue
                    // shows historical completions as outstanding forever. certsissued is
                    // left alone: nothing new was issued.
                    $autocertupdate->status = 'complete';
                }
                $DB->update_record('local_rtocompliance_autocerts', $autocertupdate);
            }
        }
    }

    $summarya = (object) [
        'issued' => $issued,
        'voided' => $voided,
        'skipped' => $skipped,
        'usiskipped' => $usiskipped,
        'failed' => $failed,
    ];
    $summarykey = ($forceregen ? 'cgqc_sum_regen' : 'cgqc_sum_issued') . ($usiskipped > 0 ? '_usi' : '');
    $summary   = get_string($summarykey, 'local_rtocompliance', $summarya);
    if (!empty($messages)) {
        $summary .= ' ' . implode('; ', array_slice($messages, 0, 5));
        if (count($messages) > 5) {
            $summary .= ' ' . get_string('cgqc_sum_more', 'local_rtocompliance', count($messages) - 5);
        }
    }
    $notiftype = ($failed > 0 || $usiskipped > 0)
        ? \core\output\notification::NOTIFY_WARNING
        : \core\output\notification::NOTIFY_SUCCESS;

    // ROR-PAGE-ALERT (v5.9.350): when at least one student's Record of Results
    // required continuation pages, append a plain-English notice so admins can
    // audit why a cert is multi-page and tune the ror_table field height or font
    // size on the template.  The PDFs themselves are fully complete — this is
    // informational only.  Single-page batches are completely unchanged.
    if ($multipagerorcount > 0) {
        $rornames = implode(', ', array_slice($multipagerornames, 0, 5));
        if (count($multipagerornames) > 5) {
            $rornames = get_string(
                'cgqc_ror_namesmore',
                'local_rtocompliance',
                (object) ['names' => $rornames, 'more' => count($multipagerornames) - 5]
            );
        }
        $summary .= ' ' . get_string(
            $multipagerorcount === 1 ? 'cgqc_ror_notice_one' : 'cgqc_ror_notice',
            'local_rtocompliance',
            (object) ['count' => $multipagerorcount, 'names' => $rornames]
        );
        // Upgrade to WARNING so the notice stands out even when no certs failed.
        $notiftype = \core\output\notification::NOTIFY_WARNING;
    }

    // GEN-SUMMARY-STASH (v6.3.13): \core\session\manager::write_close() was called at the
    // top of this handler, so redirect()'s message — which Moodle queues into
    // $SESSION->notifications for the next request — could never be persisted and the admin
    // got a bare page reload with no result whatsoever. Stash it in the application cache
    // and render it on the following GET instead.
    local_rtocompliance_stash_gen_summary(
        'qualcerts_' . (int)($USER->id ?? 0) . '_' . $qualid,
        $summary,
        $notiftype
    );
    redirect($PAGE->url);
}

// ── GET: display UI ───────────────────────────────────────────────────────────

/**
 * Print the Generate Certificates by Qualification page around its template context.
 *
 * @param array $data Context for the local_rtocompliance/generate_qual_certs template.
 * @return void
 */
function local_rtocompliance_generate_qual_certs_output(array $data): void {
    global $OUTPUT;
    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('cgqc_title', 'local_rtocompliance'),
        get_string('certificates', 'local_rtocompliance'),
        new moodle_url('/local/rtocompliance/certificates.php'),
        'certificates'
    );
    echo local_rtocompliance_page_banner(get_string('cgqc_title', 'local_rtocompliance'));
    echo $OUTPUT->render_from_template('local_rtocompliance/generate_qual_certs', $data);
    echo $OUTPUT->footer();
}

$data = [];

// GEN-SUMMARY-STASH (v6.3.13): show the result of the generation run we just redirected from.
$gqstashed = local_rtocompliance_pop_gen_summary('qualcerts_' . (int)($USER->id ?? 0) . '_' . $qualid);
$data['stashed'] = ($gqstashed !== null) ? $OUTPUT->notification($gqstashed['summary'], $gqstashed['type']) : '';

// HUB-LINK (v5.9.339): crosslink to Qual Cert Hub for the unified view.
$data['hubdetailurl'] = (new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid]))->out(false);

// ── Qualification summary banner ──────────────────────────────────────────────
// Confirm the intake on the detail page too: with several active streams per code,
// the heading alone cannot tell the admin which one they picked.
$data['qualheading'] = get_string(
    'cgqc_heading',
    'local_rtocompliance',
    (object) ['code' => s($qual->qualificationcode), 'name' => format_string($qual->qualificationname)]
);
$data['streamname'] = trim((string) ($qual->streamname ?? '')) !== '' ? format_string($qual->streamname) : '';
$data['linkedcount'] = get_string('cgqc_linkedcount', 'local_rtocompliance', $effectivelinkedunitcount);
$data['unitcount'] = get_string('cgqc_unitcount', 'local_rtocompliance', count($allunits));
$data['nolinked'] = ($effectivelinkedunitcount === 0);
$data['qualbuilderurl'] = (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false);

// FIX-QUAL-COMPLETION (v5.2.71): Count selected active units that have a unitcode.
// This is used for the outcome-based completion check (SOURCE 2 below) which does NOT
// require Moodle course completion tracking to be configured.
$numunits = (int)$DB->count_records_sql(
    "SELECT COUNT(DISTINCT id)
       FROM {local_rtocompliance_qualunits}
      WHERE qualbuilderid = :qbid
        AND selected = 1
        AND status = 'active'
        AND " . $DB->sql_isnotempty('local_rtocompliance_qualunits', 'unitcode', false, false),
    ['qbid' => $qualid]
);

$data['cannotdetermine'] = ($effectivelinkedunitcount === 0 && $numunits === 0);
if ($data['cannotdetermine']) {
    local_rtocompliance_generate_qual_certs_output($data);
    exit;
}

// ── Find all students who completed EVERY unit of this qualification ───────────
// FIX-QUAL-COMPLETION (v5.2.71): Two complementary sources are checked and merged.
//
// SOURCE 1 — Moodle course_completions: works when Moodle completion criteria are
// configured for each linked course and timecompleted has been calculated.
//
// SOURCE 2 — Plugin outcome records (local_rtocompliance_enrolments): works when
// the RTO Compliance plugin has recorded competent outcomes (20=Competent,
// 51=RPL, 60=Credit transfer, 81=Non-assessable satisfactory) for every unit.
// This is the same source the auto-cert trigger uses and is the ground truth
// for RTO competency — works regardless of Moodle completion tracking.
//
// Result: a student appears if they are complete in EITHER source. Students found
// in both are de-duplicated (SOURCE 1 record preferred to preserve timecompleted).

$allcompleters = [];

// SOURCE 1: Moodle course_completions
// FIX-FULLNAME-DEBUG (v5.2.33): include phonetic/middle/alternate name fields so
// fullname($comp) in the table below doesn't trigger Moodle debug warnings.
// These fields must also appear in GROUP BY (MySQL ONLY_FULL_GROUP_BY compliance).
//
// SOURCE1-VARIANT-FIX (v5.9.331): Changed from counting primary-course completions to
// counting per-UNIT completions. Previously used $linkedcourseids (primary courses only)
// with HAVING COUNT(DISTINCT cc.course) = numlinkedcourses — a student who completed all
// units via semester-variant courses (never primary) would never satisfy the HAVING.
//
// New approach: a derived subquery maps each courseid (primary OR variant) back to its
// qualunit id, so HAVING COUNT(DISTINCT unitcourses.quid) counts ONE unit per student
// regardless of which delivery course was used. Uses $alllinkedcourseids in the IN
// clause so variant courses are visible to the WHERE filter.
if ($effectivelinkedunitcount > 0) {
    // If no primary-linked courses exist but category-tree courses were found, $alllinkedcourseids
    // may only contain cat-tree courseids. get_in_or_equal handles a non-empty array fine.
    if (empty($alllinkedcourseids)) {
        $alllinkedcourseids = [0]; // Safe sentinel — no real course has id=0
    }
    [$insql, $inparams] = $DB->get_in_or_equal($alllinkedcourseids, SQL_PARAMS_NAMED, 'cid');

    // Build the unit↔course mapping subquery. UNION in variants only when the table exists.
    $unitcoursessubq = "SELECT qu.id AS quid, qu.courseid AS cid
                          FROM {local_rtocompliance_qualunits} qu
                         WHERE qu.qualbuilderid = :src1_qbid1
                           AND qu.selected = 1 AND qu.status = 'active'
                           AND qu.courseid IS NOT NULL";
    $src1extra = ['src1_qbid1' => $qualid];
    if ($dbmangcq->table_exists('local_rtocompliance_qualunit_courses')) {
        $unitcoursessubq .= "
             UNION
             SELECT qu.id AS quid, quc.courseid AS cid
               FROM {local_rtocompliance_qualunits} qu
               JOIN {local_rtocompliance_qualunit_courses} quc ON quc.qualunitid = qu.id
              WHERE qu.qualbuilderid = :src1_qbid2
                AND qu.selected = 1 AND qu.status = 'active'
                AND quc.courseid IS NOT NULL";
        $src1extra['src1_qbid2'] = $qualid;
    }
    // CATEGORY-TREE-DETECTION (v5.9.332): append category-tree (quid, cid) pairs as
    // additional UNION SELECT literals so SOURCE 1 counts semester-copy completions
    // per unit. Values are always cast to int — no SQL injection risk.
    foreach ($cattreepairs as $pairidx => $pair) {
        $qk = 'ctq' . $pairidx;
        $ck = 'ctc' . $pairidx;
        $unitcoursessubq       .= "\n             UNION SELECT :$qk AS quid, :$ck AS cid";
        $src1extra[$qk]         = $pair['quid'];
        $src1extra[$ck]         = $pair['cid'];
    }

    // FIX-SUSPENDED-CERTS (v5.2.72): Removed u.suspended = 0. u.suspended added to SELECT/GROUP BY.
    $allcompleters = $DB->get_records_sql(
        "SELECT u.id, u.username, u.firstname, u.lastname, u.email,
                u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
                u.suspended,
                MIN(cc.timecompleted) AS timecompleted
           FROM {user} u
           JOIN {course_completions} cc ON cc.userid = u.id
           JOIN ($unitcoursessubq) unitcourses ON unitcourses.cid = cc.course
          WHERE cc.course {$insql}
            AND cc.timecompleted IS NOT NULL
            AND cc.timecompleted > 0
            AND u.deleted = 0
          GROUP BY u.id, u.username, u.firstname, u.lastname, u.email,
                   u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename, u.suspended
         HAVING COUNT(DISTINCT unitcourses.quid) >= :numcourses
          ORDER BY u.lastname, u.firstname",
        array_merge($inparams, $src1extra, ['numcourses' => $effectivelinkedunitcount])
    );
}

// SOURCE 2: Plugin outcome records (local_rtocompliance_enrolments)
// Mirror of queue_autocert_if_all_units_complete() — finds students who have a
// competent outcome code for every selected active unit in the qualification.
$dbman = $DB->get_manager();
if (
    $numunits > 0
    && $dbman->table_exists('local_rtocompliance_enrolments')
    && $dbman->table_exists('local_rtocompliance_students')
) {
    // FIX-SUSPENDED-CERTS (v5.2.72): Removed u.suspended = 0. u.suspended added to SELECT/GROUP BY.
    $outcomecompleters = $DB->get_records_sql(
        "SELECT u.id, u.username, u.firstname, u.lastname, u.email,
                u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
                u.suspended,
                MAX(COALESCE(e.activityenddate, e.timecreated)) AS timecompleted
         FROM {local_rtocompliance_students} s
         JOIN {user} u ON u.id = s.userid AND u.deleted = 0
         JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
              AND e.outcomeidentifier IN ('20','51','60','81')
         JOIN {local_rtocompliance_qualunits} qu ON qu.unitcode = e.unitcode
              AND qu.qualbuilderid = :qbid
              AND qu.selected = 1
              AND qu.status = 'active'
         GROUP BY s.id, u.id, u.username, u.firstname, u.lastname, u.email,
                  u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename, u.suspended
         HAVING COUNT(DISTINCT qu.id) >= :numunits
         ORDER BY u.lastname, u.firstname",
        ['qbid' => $qualid, 'numunits' => $numunits]
    );

    foreach ($outcomecompleters as $userid => $completer) {
        if (!isset($allcompleters[$userid])) {
            // Ensure timecompleted is a usable timestamp for display.
            if (empty($completer->timecompleted) || $completer->timecompleted <= 0) {
                $completer->timecompleted = time();
            }
            $allcompleters[$userid] = $completer;
        }
    }

    // Re-sort merged results alphabetically by lastname, firstname.
    uasort(
        $allcompleters,
        function ($a, $b) {
            $c = strcmp($a->lastname ?? '', $b->lastname ?? '');
            return $c !== 0 ? $c : strcmp($a->firstname ?? '', $b->firstname ?? '');
        }
    );
}

$data['nocompleters'] = empty($allcompleters);
if (empty($allcompleters)) {
    $data['nocompletershint'] = $effectivelinkedunitcount > 0
        ? get_string('cgqc_hint_linked', 'local_rtocompliance', $effectivelinkedunitcount)
        : get_string('cgqc_hint_outcomes', 'local_rtocompliance');
    local_rtocompliance_generate_qual_certs_output($data);
    exit;
}

// ── USI PREFLIGHT (v6.3.13) ───────────────────────────────────────────────────
// This page issues a Testamur + Record of Results, both of which the issuance gate in
// local_rtocompliance_programmatic_issue_cert() refuses outright unless the student has a
// USI that is VERIFIED with the USI Registry. Resolve the status for the whole list in one
// query and make an ineligible student visibly, physically unselectable.
$gqusimap     = local_rtocompliance_usi_issue_status_map(array_keys($allcompleters));
// The other pre-credit refusal: missing RTO identity fields. It blocks EVERY student, so it
// has to hold the tick boxes too — a red banner over a page of enabled boxes would leave the
// silent "confirm a charge, get nothing" path wide open.
$gqmissingsettings = local_rtocompliance_missing_cert_settings();
$gqblocked    = 0;
$gqeligible   = 0;
foreach ($allcompleters as $gqstudent) {
    if (empty($gqmissingsettings) && !empty($gqusimap[(int)$gqstudent->id]['canissue'])) {
        $gqeligible++;
    } else {
        $gqblocked++;
    }
}
$data['missingsettings'] = !empty($gqmissingsettings) ? implode(', ', $gqmissingsettings) : '';
$data['settingsurl'] = (new moodle_url(
    '/local/rtocompliance/plugin_settings.php',
    ['section' => 'local_rtocompliance_settings']
))->out(false);
$data['usicallout'] = local_rtocompliance_usi_blocked_callout(
    $gqblocked,
    count($allcompleters),
    !empty($gqmissingsettings) ? get_string('cgqc_allheld', 'local_rtocompliance') : null
);

// ── Generation form ───────────────────────────────────────────────────────────
$data['formurl'] = (new moodle_url(
    '/local/rtocompliance/generate_qual_certs.php',
    [
        'qualid'  => $qualid,
        'action'  => 'generate',
        'sesskey' => sesskey(),
    ]
))->out(false);
$controla = (object) [
    'count' => count($allcompleters),
    'units' => $effectivelinkedunitcount,
    'eligible' => $gqeligible,
    'blocked' => $gqblocked,
];
$data['controlsummary'] = get_string($gqblocked > 0 ? 'cgqc_controls_held' : 'cgqc_controls', 'local_rtocompliance', $controla);
$data['anyeligible'] = ($gqeligible > 0);

$data['rows'] = [];
foreach ($allcompleters as $student) {
    $existingtestamur = $DB->record_exists_sql(
        "SELECT 1 FROM {local_rtocompliance_certs}
         WHERE userid = :uid AND certtype = 'testamur' AND qualificationcode = :qcode
           AND status = 'issued' AND (reissued_at IS NULL OR reissued_at = 0)",
        ['uid' => $student->id, 'qcode' => $qual->qualificationcode]
    );
    $existingrecord = $DB->record_exists_sql(
        "SELECT 1 FROM {local_rtocompliance_certs}
         WHERE userid = :uid AND certtype = 'record' AND qualificationcode = :qcode
           AND status = 'issued' AND (reissued_at IS NULL OR reissued_at = 0)",
        ['uid' => $student->id, 'qcode' => $qual->qualificationcode]
    );
    $hasboth = $existingtestamur && $existingrecord;

    // USI-PREFLIGHT (v6.3.13)
    $usistatus = $gqusimap[(int)$student->id] ?? ['status' => 'norecord', 'canissue' => false, 'usi' => '', 'reason' => ''];
    $canissue  = empty($gqmissingsettings) && !empty($usistatus['canissue']);
    $issuspended = !empty($student->suspended);

    // USI-PREFLIGHT (v6.3.13): a held row is tinted amber and its tick box is DISABLED, so
    // the admin cannot submit a student the issuance gate would refuse. The server-side gate
    // remains the real enforcement — this is the warning, not the lock.
    // Suspended keeps its own (stronger) tint; the USI hold is still conveyed by the
    // disabled tick box, the badge and the reason text in the USI column.
    $rowclass = $hasboth ? 'cgqc-row-hasboth' : '';
    if ($issuspended) {
        $rowclass .= ' cgqc-row-suspended';
    } else if (!$canissue) {
        $rowclass .= ' cgqc-row-held';
    }
    if (!$canissue) {
        $rowclass .= ' cgqc-row-dim';
    }

    $data['rows'][] = [
        'id' => (int)$student->id,
        'search' => fullname($student) . ' ' . $student->username . ' ' . $student->email,
        'rowclass' => trim($rowclass),
        'canissue' => $canissue,
        'checked' => $canissue && !$hasboth,
        'checktitle' => $canissue
            ? get_string('cgcc_t_selectstudent', 'local_rtocompliance')
            : get_string('cgcc_t_cannotissue', 'local_rtocompliance', $usistatus['reason'] ?? get_string('cgqc_nousi', 'local_rtocompliance')),
        'fullname' => fullname($student),
        // NO-CORE-WRITES (v5.9.411): activate-account checkbox removed; the plugin no
        // longer unsuspends Moodle accounts. Certs still issue for suspended students.
        'suspended' => $issuspended,
        'username' => $student->username,
        'email' => $student->email,
        'completed' => userdate($student->timecompleted, '%d %b %Y'),
        'usibadge' => local_rtocompliance_usi_status_badge($usistatus),
        'usireason' => $canissue ? '' : ($usistatus['reason'] ?? ''),
        'fixlink' => $canissue ? '' : local_rtocompliance_usi_fix_link((int)$student->id),
        'hastestamur' => $existingtestamur,
        'hasrecord' => $existingrecord,
        'hasnone' => !$existingtestamur && !$existingrecord,
    ];
}
$PAGE->requires->js_call_amd(
    'local_rtocompliance/widgets',
    'rowFilter',
    ['gq-student-search', 'gq-student-table', 'gq-student-count', 'tbody tr[data-student-search]', 'data-student-search',
        get_string('js_widgets_studentsshown', 'local_rtocompliance')]
);

// CERT-COST-CONFIRM: state the credit/dollar cost before generating. Each student issued gets a
// Testamur + Record of Results (2 certificates), and every certificate is charged 5 credits
// (~A$0.50) through the central issuer — including nothing that generates for free.
$data['confirmnone'] = get_string('cgqc_confirm_none', 'local_rtocompliance');
$data['confirmmessage'] = get_string('cgqc_confirm_message', 'local_rtocompliance');
$data['refreshurl'] = $PAGE->url->out(false);
$data['changeurl'] = (new moodle_url('/local/rtocompliance/generate_qual_certs.php'))->out(false);

local_rtocompliance_generate_qual_certs_output($data);
