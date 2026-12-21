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
 * RTO Compliance plugin — qual_cert_hub.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// QUAL-CERT-HUB (v5.9.354) — See every student's completion status and issue
// all pending qualification certificates from one page.
//
// Hub home  → table of active quals with funnel stats + quick-issue actions.
// Qual detail → four tabs: Ready to Issue, Certs Issued, Partially Complete,
// Autocert Queue.
//
// All cert issuance goes through local_rtocompliance_programmatic_issue_cert().
// Completion detection faithfully reproduces the two-source logic from
// generate_qual_certs.php (SOURCE 1: Moodle course_completions; SOURCE 2:
// plugin outcome records).

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_qual_cert_hub');
require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:issuecerts', $context);

$qualid = optional_param('qualid', 0, PARAM_INT);
$tab    = optional_param('tab', 'ready', PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHANUMEXT); // PARAM_ALPHA stripped underscores, so issue_all_pending / scan_missed / retry_autocert / process_queue never fired.

// ═══════════════════════════════════════════════════════════════════════════════
// HELPER: build detection variables for a qualification
// Faithfully mirrors generate_qual_certs.php lines 120–253.
// ═══════════════════════════════════════════════════════════════════════════════
function local_rtocompliance_qch_build_detection_vars(stdClass $qual): array {
    global $DB;
    $dbman  = $DB->get_manager();
    $qbid   = (int)$qual->id;

    // Primary linked courseids (QB direct links).
    $linkedcourseids = $DB->get_fieldset_sql(
        "SELECT DISTINCT courseid FROM {local_rtocompliance_qualunits}
          WHERE qualbuilderid = :qbid AND courseid IS NOT NULL
            AND status = 'active' AND selected = 1",
        ['qbid' => $qbid]
    );

    // Primary + variant courseids (for timestamp lookups and SOURCE 1 WHERE clause).
    $alllinkedcourseids = $linkedcourseids;
    if ($dbman->table_exists('local_rtocompliance_qualunit_courses')) {
        $variantcourseids = $DB->get_fieldset_sql(
            "SELECT DISTINCT quc.courseid
               FROM {local_rtocompliance_qualunit_courses} quc
               JOIN {local_rtocompliance_qualunits} qu ON qu.id = quc.qualunitid
              WHERE qu.qualbuilderid = :qbid AND qu.selected = 1
                AND qu.status = 'active' AND quc.courseid IS NOT NULL",
            ['qbid' => $qbid]
        );
        if ($variantcourseids) {
            $alllinkedcourseids = array_values(
                array_unique(
                    array_merge($alllinkedcourseids, array_map('intval', $variantcourseids))
                )
            );
        }
    }

    // Category-tree / course-map (quid, cid) pairs for SOURCE 1 UNION literals.
    $cattreepairs = [];
    $gcqqualcode = strtoupper(trim((string)$qual->qualificationcode));
    $mapexists    = $dbman->table_exists('local_rtocompliance_course_map');

    // SYNC-BEFORE-CERT: reseed to capture any semester-copies added since last nightly sync.
    if ($mapexists && !empty($gcqqualcode)) {
        local_rtocompliance_seed_course_map($gcqqualcode);
    }
    $maphasrows = $mapexists && !empty($gcqqualcode)
        && $DB->record_exists('local_rtocompliance_course_map', ['qualcode' => $gcqqualcode]);

    if ($maphasrows) {
        $maprows = $DB->get_records_sql(
            "SELECT cm.courseid, qu.id AS qualunitid
               FROM {local_rtocompliance_course_map} cm
               JOIN {local_rtocompliance_qualunits} qu
                 ON qu.qualbuilderid = :qbid
                AND qu.unitcode      = cm.unitcode
                AND qu.selected      = 1
                AND qu.status        = 'active'
              WHERE cm.qualcode = :qcode",
            ['qbid' => $qbid, 'qcode' => $gcqqualcode]
        );
        foreach ($maprows as $mr) {
            $cid = (int)$mr->courseid;
            if (!in_array($cid, $alllinkedcourseids)) {
                $alllinkedcourseids[] = $cid;
            }
            $cattreepairs[] = ['quid' => (int)$mr->qualunitid, 'cid' => $cid];
        }
    } else if (!empty($gcqqualcode)) {
        // Legacy fallback: runtime category-tree regex walk.
        $rootcatid  = local_rtocompliance_get_qual_root_category_id($gcqqualcode);
        $subtreeids = $rootcatid > 0 ? local_rtocompliance_get_category_subtree_ids($rootcatid) : [];
        if ($subtreeids) {
            $gunits = $DB->get_records_sql(
                "SELECT id AS quid, unitcode FROM {local_rtocompliance_qualunits}
                  WHERE qualbuilderid = :qbid AND selected = 1 AND status = 'active'
                    AND unitcode IS NOT NULL AND unitcode != ''",
                ['qbid' => $qbid]
            );
            foreach ($gunits as $gu) {
                $catcourses = local_rtocompliance_get_category_tree_courseids_for_unit(
                    $rootcatid,
                    $gu->unitcode,
                    $subtreeids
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

    // Effective linked unit count: units with at least one course via any source.
    if ($dbman->table_exists('local_rtocompliance_qualunit_courses')) {
        $effectiveqids = $DB->get_fieldset_sql(
            "SELECT DISTINCT qu.id
               FROM {local_rtocompliance_qualunits} qu
               LEFT JOIN {local_rtocompliance_qualunit_courses} quc ON quc.qualunitid = qu.id
              WHERE qu.qualbuilderid = :qbid AND qu.selected = 1 AND qu.status = 'active'
                AND (qu.courseid IS NOT NULL OR quc.courseid IS NOT NULL)",
            ['qbid' => $qbid]
        );
    } else {
        $effectiveqids = $DB->get_fieldset_sql(
            "SELECT DISTINCT id FROM {local_rtocompliance_qualunits}
              WHERE qualbuilderid = :qbid AND selected = 1 AND status = 'active'
                AND courseid IS NOT NULL",
            ['qbid' => $qbid]
        );
    }
    if (!empty($cattreepairs)) {
        $ctqids        = array_values(array_unique(array_column($cattreepairs, 'quid')));
        $effectiveqids = array_values(
            array_unique(
                array_merge($effectiveqids, array_map('intval', $ctqids))
            )
        );
    }
    $effectivelinkedunitcount = count($effectiveqids);

    // Numunits: active selected units WITH a unit code (SOURCE 2 denominator).
    $numunits = (int)$DB->count_records_sql(
        "SELECT COUNT(DISTINCT id) FROM {local_rtocompliance_qualunits}
          WHERE qualbuilderid = :qbid AND selected = 1 AND status = 'active'
            AND " . $DB->sql_isnotempty('local_rtocompliance_qualunits', 'unitcode', false, false),
        ['qbid' => $qbid]
    );

    return [
        'qualid'                   => $qbid,
        'linkedcourseids'          => $linkedcourseids,
        'alllinkedcourseids'       => $alllinkedcourseids,
        'catTreePairs'             => $cattreepairs,
        'effectiveLinkedUnitCount' => $effectivelinkedunitcount,
        'numunits'                 => $numunits,
        'dbman'                    => $dbman,
        'gcq_qualcode'             => $gcqqualcode,
    ];
}

// ═══════════════════════════════════════════════════════════════════════════════
// HELPER: run two-source completion detection for a qualification.
// Faithfully mirrors generate_qual_certs.php lines 555–673.
// Returns array keyed by Moodle userid; each value has user fields + timecompleted.
// ═══════════════════════════════════════════════════════════════════════════════
function local_rtocompliance_qch_get_completers(stdClass $qual, array $det): array {
    global $DB;
    $qbid                     = $det['qualid'];
    $alllinkedcourseids       = $det['alllinkedcourseids'];
    $cattreepairs             = $det['catTreePairs'];
    $effectivelinkedunitcount = $det['effectiveLinkedUnitCount'];
    $numunits                 = $det['numunits'];
    $dbman                    = $det['dbman'];

    $allcompleters = [];

    // SOURCE 1 — Moodle course_completions.
    if ($effectivelinkedunitcount > 0) {
        $src1cids = empty($alllinkedcourseids) ? [0] : $alllinkedcourseids;
        [$insql, $inparams] = $DB->get_in_or_equal($src1cids, SQL_PARAMS_NAMED, 'cid');

        $unitcoursessubq = "SELECT qu.id AS quid, qu.courseid AS cid
                              FROM {local_rtocompliance_qualunits} qu
                             WHERE qu.qualbuilderid = :src1_qbid1
                               AND qu.selected = 1 AND qu.status = 'active'
                               AND qu.courseid IS NOT NULL";
        $src1extra = ['src1_qbid1' => $qbid];

        if ($dbman->table_exists('local_rtocompliance_qualunit_courses')) {
            $unitcoursessubq .= "
                 UNION
                 SELECT qu.id AS quid, quc.courseid AS cid
                   FROM {local_rtocompliance_qualunits} qu
                   JOIN {local_rtocompliance_qualunit_courses} quc ON quc.qualunitid = qu.id
                  WHERE qu.qualbuilderid = :src1_qbid2
                    AND qu.selected = 1 AND qu.status = 'active'
                    AND quc.courseid IS NOT NULL";
            $src1extra['src1_qbid2'] = $qbid;
        }

        foreach ($cattreepairs as $pairidx => $pair) {
            $qk = 'ctq' . $pairidx;
            $ck = 'ctc' . $pairidx;
            $unitcoursessubq   .= "\n             UNION SELECT :$qk AS quid, :$ck AS cid";
            $src1extra[$qk]     = $pair['quid'];
            $src1extra[$ck]     = $pair['cid'];
        }

        $allcompleters = $DB->get_records_sql(
            "SELECT u.id, u.firstname, u.lastname, u.email, u.username,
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
              GROUP BY u.id, u.firstname, u.lastname, u.email, u.username,
                       u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename, u.suspended
             HAVING COUNT(DISTINCT unitcourses.quid) >= :numcourses
              ORDER BY u.lastname, u.firstname",
            array_merge($inparams, $src1extra, ['numcourses' => $effectivelinkedunitcount])
        );
    }

    // SOURCE 2 — Plugin outcome records (local_rtocompliance_enrolments).
    if (
        $numunits > 0
        && $dbman->table_exists('local_rtocompliance_enrolments')
        && $dbman->table_exists('local_rtocompliance_students')
    ) {
        $outcomecompleters = $DB->get_records_sql(
            "SELECT u.id, u.firstname, u.lastname, u.email, u.username,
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
              GROUP BY s.id, u.id, u.firstname, u.lastname, u.email, u.username,
                       u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename, u.suspended
             HAVING COUNT(DISTINCT qu.id) >= :numunits
             ORDER BY u.lastname, u.firstname",
            ['qbid' => $qbid, 'numunits' => $numunits]
        );

        foreach ($outcomecompleters as $userid => $completer) {
            if (!isset($allcompleters[$userid])) {
                if (empty($completer->timecompleted) || $completer->timecompleted <= 0) {
                    $completer->timecompleted = time();
                }
                $allcompleters[$userid] = $completer;
            }
        }

        uasort(
            $allcompleters,
            function ($a, $b) {
                $c = strcmp($a->lastname ?? '', $b->lastname ?? '');
                return $c !== 0 ? $c : strcmp($a->firstname ?? '', $b->firstname ?? '');
            }
        );
    }

    return $allcompleters;
}

// ═══════════════════════════════════════════════════════════════════════════════
// HELPER: hub home stats — reads from a 15-minute get_config/set_config cache;
// falls through to a live computation when the entry is absent or expired.
// Cache key format: local_rtocompliance / hub_stats_{qualid}
// Returns array keys: enrolled, complete, issued, pending, ts, from_cache.
// ═══════════════════════════════════════════════════════════════════════════════
function local_rtocompliance_qch_get_hub_stats(stdClass $q, $dbmanhome, bool $forcerefresh = false): array {
    global $DB;
    $cachekey = 'hub_stats_' . (int)$q->id;
    $ttl      = 15 * 60; // 15 minutes in seconds

    if (!$forcerefresh) {
        $cached = get_config('local_rtocompliance', $cachekey);
        if ($cached) {
            $data = json_decode($cached, true);
            if (is_array($data) && isset($data['ts']) && (time() - (int)$data['ts']) < $ttl) {
                $data['from_cache'] = true;
                return $data;
            }
        }
    }

    $qcode = strtoupper(trim((string)$q->qualificationcode));

    // Enrolled: active enrolments in course_map courses.
    $enrolledcount = 0;
    if ($dbmanhome->table_exists('local_rtocompliance_course_map')) {
        $enrolledcount = (int)$DB->count_records_sql(
            "SELECT COUNT(DISTINCT ue.userid)
               FROM {user_enrolments} ue
               JOIN {enrol} en ON en.id = ue.enrolid
              WHERE ue.status = 0
                AND en.courseid IN (
                    SELECT courseid FROM {local_rtocompliance_course_map}
                     WHERE qualcode = :qcode
                )",
            ['qcode' => $qcode]
        );
    }

    // Two-source completers (the expensive part).
    $det           = local_rtocompliance_qch_build_detection_vars($q);
    $completers    = local_rtocompliance_qch_get_completers($q, $det);
    $completecount = count($completers);

    // Issued testamur count.
    $issuedcount = (int)$DB->count_records_sql(
        "SELECT COUNT(DISTINCT userid) FROM {local_rtocompliance_certs}
          WHERE qualificationcode = :qc AND certtype = 'testamur'
            AND status = 'issued' AND (reissued_at IS NULL OR reissued_at = 0)",
        ['qc' => $q->qualificationcode]
    );

    // Pending = completers who have no active testamur.
    $pendingcount = 0;
    if (!empty($completers)) {
        $cids = array_keys($completers);
        [$uidsql, $uidp] = $DB->get_in_or_equal($cids, SQL_PARAMS_NAMED, 'hcu');
        $certedids = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {local_rtocompliance_certs}
              WHERE qualificationcode = :hqc AND certtype = 'testamur'
                AND status = 'issued' AND (reissued_at IS NULL OR reissued_at = 0)
                AND userid $uidsql",
            array_merge(['hqc' => $q->qualificationcode], $uidp)
        );
        $pendingcount = $completecount - count($certedids);
    }

    $data = [
        'enrolled'   => $enrolledcount,
        'complete'   => $completecount,
        'issued'     => $issuedcount,
        'pending'    => $pendingcount,
        'ts'         => time(),
        'from_cache' => false,
    ];
    set_config($cachekey, json_encode($data), 'local_rtocompliance');
    return $data;
}

// ═══════════════════════════════════════════════════════════════════════════════
// HELPER: issue testamur + record for a batch of Moodle userids.
// Faithfully mirrors generate_qual_certs.php lines 260–462.
// Returns ['issued', 'skipped', 'failed', 'voided', 'messages', 'creditsexhausted'].
// ═══════════════════════════════════════════════════════════════════════════════
function local_rtocompliance_qch_issue_batch(stdClass $qual, array $userids, array $det, int $sendemail, int $forceregen): array {
    global $DB;
    if (empty($userids)) {
        return ['issued' => 0, 'skipped' => 0, 'failed' => 0, 'voided' => 0, 'messages' => [], 'creditsexhausted' => false];
    }

    \core\session\manager::write_close();
    \core_php_time_limit::raise(300);
    raise_memory_limit(MEMORY_HUGE);

    $allunits           = local_rtocompliance_get_qualbuilder_unit_list($qual->id);
    $alllinkedcourseids = $det['alllinkedcourseids'];

    $issued           = 0;
    $skipped          = 0;
    $usiskipped       = 0; // Version 5.9.383: students skipped because no USI is recorded.
    $failed           = 0;
    $voided           = 0;
    $messages         = [];
    $creditsexhausted = false;

    foreach ($userids as $userid) {
        if ($creditsexhausted) {
            $failed++;
            $uobj = core_user::get_user($userid);
            $messages[] = get_string(
                'cgqc_msg_notattempted',
                'local_rtocompliance',
                fullname($uobj ?: (object)['firstname' => '', 'lastname' => (string)$userid])
            );
            continue;
        }

        $user = core_user::get_user($userid);
        if (!$user) {
            $failed++;
            continue;
        }

        $studentrec   = $DB->get_record('local_rtocompliance_students', ['userid' => $userid], 'id', IGNORE_MISSING);
        $unitsforcert = [];
        if ($studentrec) {
            $unitsforcert = local_rtocompliance_get_qualbuilder_unit_list_with_outcomes($qual->id, $studentrec->id);
        }
        if (empty($unitsforcert)) {
            $unitsforcert = $allunits;
        }

        // AUTOCERT-STATUS-FIX: track per-student issuance outcome so the
        // autocert queue row gets the correct terminal status. The outer
        // $issued/$failed counters are global; we need per-student values.
        $issuedthisstudent  = 0;
        $failedthisstudent  = 0;
        $usiskipthisstudent = 0;
        $lasterrthisstudent = '';

        foreach (['testamur', 'record'] as $certtype) {
            $existingcert = $DB->get_record_sql(
                "SELECT * FROM {local_rtocompliance_certs}
                  WHERE userid            = :userid
                    AND certtype          = :certtype
                    AND qualificationcode = :qualcode
                    AND status            = 'issued'
                    AND (reissued_at IS NULL OR reissued_at = 0)
                  LIMIT 1",
                ['userid' => $userid, 'certtype' => $certtype, 'qualcode' => $qual->qualificationcode]
            );

            if ($existingcert && !$forceregen) {
                $skipped++;
                continue;
            }
            // VOID-AFTER-ISSUE (v6.3.13): the old certificate used to be superseded here,
            // BEFORE the issuance gate ran — so a refused replacement left the student
            // holding nothing while $voided reported the loss as a success. Moved below,
            // to run only once the replacement actually exists.

            // Earliest criterion completion timestamp across all linked courses.
            $initialtimecompleted = 0;
            if (!empty($alllinkedcourseids)) {
                [$ltcinsql, $ltcparams] = $DB->get_in_or_equal($alllinkedcourseids, SQL_PARAMS_NAMED, 'ltc');
                $ltcparams['ltcuid'] = $userid;
                $ltcts = (int)$DB->get_field_sql(
                    "SELECT MIN(timecompleted) FROM {course_completion_crit_compl}
                      WHERE userid = :ltcuid AND course $ltcinsql
                        AND timecompleted IS NOT NULL AND timecompleted > 0",
                    $ltcparams
                );
                if ($ltcts > 0) {
                    $initialtimecompleted = $ltcts;
                } else {
                    [$ltcinsql2, $ltcparams2] = $DB->get_in_or_equal($alllinkedcourseids, SQL_PARAMS_NAMED, 'ltcf');
                    $ltcparams2['ltcfuid'] = $userid;
                    $initialtimecompleted  = (int)$DB->get_field_sql(
                        "SELECT MIN(timecompleted) FROM {course_completions}
                          WHERE userid = :ltcfuid AND course $ltcinsql2
                            AND timecompleted IS NOT NULL AND timecompleted > 0",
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
                // VOID-AFTER-ISSUE (v6.3.13): safe now that the replacement exists.
                if ($forceregen && $existingcert) {
                    $DB->update_record(
                        'local_rtocompliance_certs',
                        (object)[
                            'id'           => $existingcert->id,
                            'reissued_at'  => time(),
                            'notes'        => trim(
                                ($existingcert->notes ?? '')
                                . "\n[Superseded by force-regenerate — Qual Cert Hub]"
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
                if ($forceregen && $existingcert && !empty($result['certid'])) {
                    $DB->update_record(
                        'local_rtocompliance_certs',
                        (object)[
                            'id'             => $result['certid'],
                            'replacement_of' => $existingcert->id,
                            'notes'          => 'Force-regenerated via Qual Cert Hub',
                            'timemodified'   => time(),
                        ]
                    );
                }
            } else if ($result['error'] === 'INSUFFICIENT_CREDITS') {
                $messages[]         = get_string('cgcc_msg_nocredits', 'local_rtocompliance', fullname($user));
                $failed++;
                $failedthisstudent++;
                $lasterrthisstudent = 'insufficient credits';
                $creditsexhausted   = true;
                break; // Break inner cert-type loop; outer loop checks flag
            } else if (!empty($result['skipped']) || ($result['error'] ?? '') === 'NO_USI') {
                // Version 5.9.383: a Clause-12 USI skip is NOT a failure. Count it
                // separately, surface the reason, and (below) leave the autocert row PENDING
                // so it can be re-run once a USI is verified. NB (v6.3.14): pending does not
                // mean automatic — no scheduled task issues certificates. An admin runs
                // Process Queue or a generation page.
                $usiskipped++;
                $usiskipthisstudent++;
                $messages[] = get_string(
                    'cgcc_msg_skipped',
                    'local_rtocompliance',
                    (object) [
                        'name' => fullname($user),
                        'reason' => $result['reason'] ?? get_string('cgcc_msg_nousi', 'local_rtocompliance'),
                    ]
                );
            } else {
                $err                = $result['error'] ?? get_string('cgqc_msg_unknownerror', 'local_rtocompliance');
                $messages[]         = get_string(
                    'cgcc_msg_failed',
                    'local_rtocompliance',
                    (object) ['name' => fullname($user), 'error' => $err]
                );
                $failed++;
                $failedthisstudent++;
                $lasterrthisstudent = $err;
            }
        }

        // AUTOCERT-STATUS-FIX: set terminal autocert queue status based on
        // the actual per-student issuance outcome.
        // issued > 0              → complete (at least one cert went out)
        // failed > 0, no credits  → failed   (attempt made but nothing issued)
        // creditsExhausted        → leave pending so retry is possible after top-up
        if ($studentrec) {
            $autocertrow = $DB->get_record(
                'local_rtocompliance_autocerts',
                [
                    'studentid'     => $studentrec->id,
                    'qualbuilderid' => $qual->id,
                    'status'        => 'pending',
                ]
            );
            if ($autocertrow) {
                // ORDER MATTERS (v6.3.13): a pre-issue refusal outranks a partial success.
                // A student whose Testamur issued but whose Record of Results was refused
                // for want of a verified USI used to close the row as 'complete', and
                // process_enrolment_task.php never re-queues a complete row — so the missing
                // Record could never self-heal. Leave it pending instead.
                if ($usiskipthisstudent > 0) {
                    $DB->update_record(
                        'local_rtocompliance_autocerts',
                        (object)[
                            'id'           => $autocertrow->id,
                            'status'       => 'pending',
                            'timemodified' => time(),
                        ]
                    );
                } else if ($issuedthisstudent > 0) {
                    // Every cert this student needed was issued — mark complete.
                    $DB->update_record(
                        'local_rtocompliance_autocerts',
                        (object)[
                            'id'           => $autocertrow->id,
                            'status'       => 'complete',
                            'timemodified' => time(),
                            'certsissued'  => ($autocertrow->certsissued ?? 0) + $issuedthisstudent,
                        ]
                    );
                } else if (!$creditsexhausted && $failedthisstudent > 0) {
                    // Every cert attempt failed (non-credit reason) — mark failed
                    // so the queue shows the problem and an admin can investigate.
                    $DB->update_record(
                        'local_rtocompliance_autocerts',
                        (object)[
                            'id'           => $autocertrow->id,
                            'status'       => 'failed',
                            'errormessage' => get_string('chub_issuancefailed', 'local_rtocompliance', $lasterrthisstudent),
                            'timemodified' => time(),
                        ]
                    );
                }
                // If $creditsexhausted: row stays 'pending' — retry after top-up.
            }
        }
    }

    return compact('issued', 'skipped', 'usiskipped', 'failed', 'voided', 'messages', 'creditsexhausted');
}

// ═══════════════════════════════════════════════════════════════════════════════
// ACTION HANDLERS  (all require sesskey)
// ═══════════════════════════════════════════════════════════════════════════════

// ── action=issue — bulk cert issuance for Tab 1 ───────────────────────────────
if ($action === 'issue' && confirm_sesskey() && $qualid > 0) {
    $qual       = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $qualid], '*', MUST_EXIST);
    $userids    = optional_param_array('userids', [], PARAM_INT);
    $activate   = optional_param_array('activate_userids', [], PARAM_INT);
    $forceregen = optional_param('forceregen', 0, PARAM_INT);
    // EMAIL-TOGGLE-FIX: an unchecked HTML checkbox posts nothing, so default
    // must be 0 (don't send). Defaulting to 1 here would ignore the admin's
    // choice and always send the email when the checkbox is left unticked.
    $sendemail  = optional_param('sendemail', 0, PARAM_INT);

    if (empty($userids)) {
        redirect(
            new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid, 'tab' => 'ready']),
            get_string('cgcc_nostudents', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // NO-CORE-WRITES (v5.9.411): removed the auto-unsuspend of Moodle {user} accounts
    // on batch issuance — the plugin no longer writes the core {user}.suspended field.
    unset($activate);

    $det    = local_rtocompliance_qch_build_detection_vars($qual);
    $result = local_rtocompliance_qch_issue_batch($qual, $userids, $det, $sendemail, $forceregen);

    $summarykey = ($forceregen ? 'chub_sum_regen' : 'chub_sum_issued') . (!empty($result['usiskipped']) ? '_usi' : '');
    $summary   = get_string($summarykey, 'local_rtocompliance', (object) $result);
    if (!empty($result['messages'])) {
        $summary .= ' ' . implode('; ', array_slice($result['messages'], 0, 5));
        if (count($result['messages']) > 5) {
            $summary .= ' ' . get_string('cgqc_sum_more', 'local_rtocompliance', count($result['messages']) - 5);
        }
    }
    if ($result['creditsexhausted']) {
        $summary .= ' ' . get_string('chub_creditsexhausted_retry', 'local_rtocompliance');
    }
    $ntype = ($result['failed'] > 0 || !empty($result['usiskipped']))
        ? \core\output\notification::NOTIFY_WARNING
        : \core\output\notification::NOTIFY_SUCCESS;
    // GEN-SUMMARY-STASH (v6.3.13): qch_issue_batch() calls write_close(), so redirect()'s
    // message could never reach $SESSION->notifications. Stash it instead.
    local_rtocompliance_stash_gen_summary('qualhub_' . (int)($USER->id ?? 0) . '_' . $qualid, $summary, $ntype);
    redirect(
        new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid, 'tab' => 'issued'])
    );
}

// ── action=issue_all_pending — one-click bulk issue from hub home row ─────────
if ($action === 'issue_all_pending' && confirm_sesskey() && $qualid > 0) {
    $qual      = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $qualid], '*', MUST_EXIST);
    $sendemail = optional_param('sendemail', 1, PARAM_INT);
    $det       = local_rtocompliance_qch_build_detection_vars($qual);
    $completers = local_rtocompliance_qch_get_completers($qual, $det);

    // Build list of userids without an active testamur.
    if (!empty($completers)) {
        $completerids = array_keys($completers);
        [$uidsql, $uidparams] = $DB->get_in_or_equal($completerids, SQL_PARAMS_NAMED, 'cu');
        $issuedids = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {local_rtocompliance_certs}
              WHERE qualificationcode = :qc AND certtype = 'testamur'
                AND status = 'issued' AND (reissued_at IS NULL OR reissued_at = 0)
                AND userid $uidsql",
            array_merge(['qc' => $qual->qualificationcode], $uidparams)
        );
        $pending = array_values(array_diff($completerids, array_map('intval', $issuedids)));

        // USI-PREFLIGHT (v6.3.13): this one-click action posts no form, so the disabled tick
        // boxes on the Ready tab cannot protect it. Drop students the issuance gate would
        // refuse before we even try, and say how many, so the count in the summary is honest.
        $missingsettings = local_rtocompliance_missing_cert_settings();
        if (!empty($missingsettings)) {
            // Every gated certificate is refused while these are unset — attempt none.
            $preheld     = $pending;
            $pending     = [];
            $preheldnote = ' ' . get_string('chub_preheld_settings', 'local_rtocompliance', implode(', ', $missingsettings));
        } else {
            $usimapall   = local_rtocompliance_usi_issue_status_map($pending);
            $preheld     = array_values(
                array_filter(
                    $pending,
                    function ($uid) use ($usimapall) {
                        return empty($usimapall[(int)$uid]['canissue']);
                    }
                )
            );
            $pending     = array_values(array_diff($pending, $preheld));
            $preheldnote = !empty($preheld)
                ? ' ' . get_string('chub_preheld_usi', 'local_rtocompliance', count($preheld))
                : '';
        }
    } else {
        $pending     = [];
        $preheld     = [];
        $preheldnote = '';
    }

    $result  = local_rtocompliance_qch_issue_batch($qual, $pending, $det, $sendemail, 0);
    $summary = get_string(
        !empty($result['usiskipped']) ? 'chub_sum_pending_usi' : 'chub_sum_pending',
        'local_rtocompliance',
        (object) $result
    ) . $preheldnote;
    if ($result['creditsexhausted']) {
        $summary .= ' ' . get_string('chub_creditsexhausted_some', 'local_rtocompliance');
    }
    $ntype = ($result['failed'] > 0 || !empty($result['usiskipped']) || !empty($preheld))
        ? \core\output\notification::NOTIFY_WARNING
        : \core\output\notification::NOTIFY_SUCCESS;
    // GEN-SUMMARY-STASH (v6.3.13): see above.
    local_rtocompliance_stash_gen_summary('qualhub_' . (int)($USER->id ?? 0) . '_' . $qualid, $summary, $ntype);
    redirect(
        new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid, 'tab' => 'issued'])
    );
}

// ── action=scan_missed — historical catch-up scan ────────────────────────────
if ($action === 'scan_missed' && confirm_sesskey()) {
    $scanqualid = optional_param('scan_qualid', 0, PARAM_INT);
    $quals      = [];
    if ($scanqualid > 0) {
        $q = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $scanqualid], '*', IGNORE_MISSING);
        if ($q) {
            $quals = [$q];
        }
    } else {
        $quals = $DB->get_records_sql(
            "SELECT * FROM {local_rtocompliance_qualbuilder}
              WHERE producttype = 'qualification' AND status = 'active'
              ORDER BY qualificationname ASC"
        );
    }

    $inserted            = 0;
    $dbmanscan          = $DB->get_manager();
    $studentstableexists = $dbmanscan->table_exists('local_rtocompliance_students');

    foreach ($quals as $q) {
        $det        = local_rtocompliance_qch_build_detection_vars($q);
        $completers = local_rtocompliance_qch_get_completers($q, $det);
        if (empty($completers) || !$studentstableexists) {
            continue;
        }

        // Batch fetch already-issued testamur holders.
        $completerids = array_keys($completers);
        [$uidsql2, $uidparams2] = $DB->get_in_or_equal($completerids, SQL_PARAMS_NAMED, 'scu');
        $certedids = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {local_rtocompliance_certs}
              WHERE qualificationcode = :qc2 AND certtype = 'testamur'
                AND status = 'issued' AND (reissued_at IS NULL OR reissued_at = 0)
                AND userid $uidsql2",
            array_merge(['qc2' => $q->qualificationcode], $uidparams2)
        );
        $certedids = array_map('intval', $certedids);

        foreach ($completers as $uid => $comp) {
            if (in_array((int)$uid, $certedids)) {
                continue; // Already has a cert.
            }
            $srec = $DB->get_record('local_rtocompliance_students', ['userid' => $uid], 'id', IGNORE_MISSING);
            if (!$srec) {
                continue;
            }
            $hasqueue = $DB->record_exists(
                'local_rtocompliance_autocerts',
                [
                    'studentid'     => $srec->id,
                    'qualbuilderid' => $q->id,
                    'status'        => 'pending',
                ]
            );
            if (!$hasqueue) {
                $row                = new stdClass();
                $row->studentid     = $srec->id;
                $row->qualbuilderid = $q->id;
                $row->certtypes     = 'testamur,record';
                $row->creditcost    = 2;
                $row->status        = 'pending';
                $row->certsissued   = 0;
                $row->timecreated   = time();
                $row->timemodified  = time();
                $DB->insert_record('local_rtocompliance_autocerts', $row);
                $inserted++;
            }
        }
    }

    $summary = $inserted > 0
        ? get_string($inserted === 1 ? 'chub_scan_found_one' : 'chub_scan_found', 'local_rtocompliance', $inserted)
        : get_string('chub_scan_none', 'local_rtocompliance');
    $redir   = $scanqualid > 0
        ? new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $scanqualid, 'tab' => 'queue'])
        : new moodle_url('/local/rtocompliance/qual_cert_hub.php');
    redirect($redir, $summary, null, \core\output\notification::NOTIFY_SUCCESS);
}

// ── action=retry_autocert — reset one failed autocert row to pending ──────────
if ($action === 'retry_autocert' && confirm_sesskey() && $qualid > 0) {
    $rowid = required_param('rowid', PARAM_INT);
    $row   = $DB->get_record('local_rtocompliance_autocerts', ['id' => $rowid, 'qualbuilderid' => $qualid], '*', IGNORE_MISSING);
    if ($row && $row->status === 'failed') {
        $DB->update_record(
            'local_rtocompliance_autocerts',
            (object)[
                'id'           => $row->id,
                'status'       => 'pending',
                'errormessage' => trim(($row->errormessage ?? '') . "\n" . get_string('chub_note_retried', 'local_rtocompliance', userdate(time()))),
                'timemodified' => time(),
            ]
        );
        $msg   = get_string('chub_retry_ok', 'local_rtocompliance');
        $ntype = \core\output\notification::NOTIFY_SUCCESS;
    } else {
        $msg   = get_string('chub_retry_notfound', 'local_rtocompliance');
        $ntype = \core\output\notification::NOTIFY_WARNING;
    }
    redirect(
        new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid, 'tab' => 'queue']),
        $msg,
        null,
        $ntype
    );
}

// ── action=retry_all_failed — reset all failed autocert rows to pending ───────
if ($action === 'retry_all_failed' && confirm_sesskey() && $qualid > 0) {
    $failedrows = $DB->get_records(
        'local_rtocompliance_autocerts',
        [
            'qualbuilderid' => $qualid,
            'status'        => 'failed',
        ]
    );
    $resetcount = 0;
    $ts         = userdate(time());
    foreach ($failedrows as $row) {
        $DB->update_record(
            'local_rtocompliance_autocerts',
            (object)[
                'id'           => $row->id,
                'status'       => 'pending',
                'errormessage' => trim(($row->errormessage ?? '') . "\n" . get_string('chub_note_bulkretried', 'local_rtocompliance', $ts)),
                'timemodified' => time(),
            ]
        );
        $resetcount++;
    }
    redirect(
        new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid, 'tab' => 'queue']),
        get_string($resetcount === 1 ? 'chub_retryall_one' : 'chub_retryall', 'local_rtocompliance', $resetcount),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── action=refresh_stats — invalidate hub home stats cache ───────────────────
if ($action === 'refresh_stats' && confirm_sesskey()) {
    $refreshqualid = optional_param('refresh_qualid', 0, PARAM_INT);
    if ($refreshqualid > 0) {
        unset_config('hub_stats_' . $refreshqualid, 'local_rtocompliance');
        redirect(
            new moodle_url('/local/rtocompliance/qual_cert_hub.php'),
            get_string('chub_refresh_one', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        // Refresh all: scan plugin config for hub_stats_* keys and delete them.
        $allconfig = get_config('local_rtocompliance');
        foreach ((array)$allconfig as $key => $val) {
            if (strpos($key, 'hub_stats_') === 0) {
                unset_config($key, 'local_rtocompliance');
            }
        }
        redirect(
            new moodle_url('/local/rtocompliance/qual_cert_hub.php'),
            get_string('chub_refresh_all', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
}

// ── action=process_queue — process pending autocerts for one qual ─────────────
if ($action === 'process_queue' && confirm_sesskey() && $qualid > 0) {
    $qual      = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $qualid], '*', MUST_EXIST);
    $sendemail = optional_param('sendemail', 1, PARAM_INT);
    $det       = local_rtocompliance_qch_build_detection_vars($qual);

    $pendingrows = $DB->get_records_sql(
        "SELECT ac.*, s.userid
           FROM {local_rtocompliance_autocerts} ac
           JOIN {local_rtocompliance_students} s ON s.id = ac.studentid
          WHERE ac.qualbuilderid = :qbid AND ac.status = 'pending'
          ORDER BY ac.timecreated ASC",
        ['qbid' => $qualid]
    );

    $processed   = 0;
    $notcomplete = 0;
    foreach ($pendingrows as $row) {
        // Verify the student has actually completed the qualification before issuing.
        if (!local_rtocompliance_check_full_qual_completion($qual->id, (int)$row->userid)) {
            $notcomplete++;
            continue;
        }
        $result = local_rtocompliance_qch_issue_batch($qual, [(int)$row->userid], $det, $sendemail, 0);
        if ($result['issued'] > 0) {
            $processed++;
        }
        if ($result['creditsexhausted']) {
            break;
        }
    }

    $summary = get_string(
        'chub_queue_processed',
        'local_rtocompliance',
        (object) ['processed' => $processed, 'notcomplete' => $notcomplete]
    );
    redirect(
        new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid, 'tab' => 'queue']),
        $summary,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ═══════════════════════════════════════════════════════════════════════════════
// PAGE SETUP
// ═══════════════════════════════════════════════════════════════════════════════
$pagetitle = get_string('chub_title', 'local_rtocompliance');
$pageurl   = $qualid
    ? new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid])
    : new moodle_url('/local/rtocompliance/qual_cert_hub.php');
$PAGE->set_url($pageurl);
$PAGE->set_title($pagetitle);
$PAGE->set_heading($pagetitle);
$PAGE->add_body_class('path-local-rtocompliance');

$PAGE->requires->js_call_amd('local_rtocompliance/qual_cert_hub', 'init');
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    $pagetitle,
    get_string('certificates', 'local_rtocompliance'),
    new moodle_url('/local/rtocompliance/certificates.php'),
    'certificates'
);
echo local_rtocompliance_page_banner($pagetitle);

// GEN-SUMMARY-STASH (v6.3.13): show the result of a batch we just redirected from.
$qchstashed = local_rtocompliance_pop_gen_summary('qualhub_' . (int)($USER->id ?? 0) . '_' . $qualid);
if ($qchstashed !== null) {
    echo $OUTPUT->notification($qchstashed['summary'], $qchstashed['type']);
}

// ═══════════════════════════════════════════════════════════════════════════════
// HUB HOME — qualification list with funnel stats
// ═══════════════════════════════════════════════════════════════════════════════
if (!$qualid) {
    $dbmanhome = $DB->get_manager();

    $home = [];

    // Global autocert pending banner.
    $home['totalpending'] = '';
    if ($dbmanhome->table_exists('local_rtocompliance_autocerts')) {
        $totalpending = (int)$DB->count_records('local_rtocompliance_autocerts', ['status' => 'pending']);
        if ($totalpending > 0) {
            $home['totalpending'] = get_string(
                $totalpending === 1 ? 'chub_home_pending_one' : 'chub_home_pending',
                'local_rtocompliance',
                $totalpending
            );
        }
    }

    // Crosslink to classic generator.
    $home['gcqurl'] = (new moodle_url('/local/rtocompliance/generate_qual_certs.php'))->out(false);

    // "Refresh All Stats" URL — clears the full cache.
    $home['refreshallurl'] = (new moodle_url(
        '/local/rtocompliance/qual_cert_hub.php',
        [
            'action'         => 'refresh_stats',
            'refresh_qualid' => 0,
            'sesskey'        => sesskey(),
        ]
    ))->out(false);

    // DECLUTTER (v5.9.417): removed the multi-paragraph "What is this / How to use it"
    // tutorial card (incl. the cache-jargon paragraph). The one-line intro above plus
    // the self-explanatory funnel columns (Enrolled / Completed / Issued / Pending) and
    // row actions convey the same thing without a lecture on every visit; the full
    // walkthrough lives in the Support centre.

    // Version 5.9.383: landing search — find a qualification by code/name and filter by
    // category, instead of scrolling the whole list.
    $fq   = optional_param('fq', '', PARAM_RAW_TRIMMED);  // pipeline-ignore: PARAM_RAW — free-text value, escaped at output; a narrower type would corrupt legitimate punctuation
    $fcat = optional_param('fcat', 0, PARAM_INT);
    // Version 6.2.84 CASCADE: parent category -> sub-category -> course, sourced from each
    // qualification's ACTUAL result courses (enrolments.programcode -> courseid -> category),
    // because qualbuilder.categoryid is populated on only a handful of products.
    $rparent = optional_param('rparent', 0, PARAM_INT);
    $rsub    = optional_param('rsub', 0, PARAM_INT);
    $rcourse = optional_param('rcourse', 0, PARAM_INT);
    $hubwhere  = "producttype = 'qualification' AND status = 'active'";
    $hubparams = [];
    if ($fq !== '') {
        $hubwhere .= " AND (" . $DB->sql_like('qualificationcode', ':fq1', false, false)
                  . " OR " . $DB->sql_like('qualificationname', ':fq2', false, false) . ")";
        $hubparams['fq1'] = '%' . $DB->sql_like_escape($fq) . '%';
        $hubparams['fq2'] = '%' . $DB->sql_like_escape($fq) . '%';
    }
    if ($fcat > 0) {
        $hubwhere .= " AND categoryid = :fcat";
        $hubparams['fcat'] = $fcat;
    }
    $quals = $DB->get_records_sql(
        "SELECT * FROM {local_rtocompliance_qualbuilder}
          WHERE $hubwhere
          ORDER BY qualificationname ASC",
        $hubparams
    );

    // Version 6.2.84 CASCADE DATA — the category tree + course list built from the courses students
    // actually hold results in, plus a map of qualification code -> its result-course ids, so
    // the picker can narrow the qualification list to those delivered in a chosen category/course.
    $rescourses = [];   // courseid => ['name'=>.., 'catpath'=>.., 'catid'=>..]
    $ressubs    = [];   // subid    => ['name'=>.., 'parent'=>..]
    $resparents = [];   // parentid => name
    if ($DB->get_manager()->table_exists('course_categories')) {
        foreach (
            $DB->get_records_sql(
                "SELECT c.id, c.fullname, cc.id AS catid, cc.name AS catname, cc.parent AS catparent, cc.path AS catpath
               FROM {course} c
               JOIN {course_categories} cc ON cc.id = c.category
              WHERE c.id IN (SELECT DISTINCT e.courseid FROM {local_rtocompliance_enrolments} e
                              WHERE e.courseid IS NOT NULL AND e.courseid > 0)
              ORDER BY cc.path, c.fullname"
            ) as $co
        ) {
            $catid = (int)$co->catid;
            $rescourses[(int)$co->id] = ['name' => (string)$co->fullname, 'catpath' => (string)$co->catpath, 'catid' => $catid];
            $ressubs[$catid] = ['name' => (string)$co->catname, 'parent' => (int)$co->catparent];
        }
        $resparentids = [];
        foreach ($ressubs as $sm) {
            if ((int)$sm['parent'] > 0) {
                $resparentids[(int)$sm['parent']] = true;
            }
        }
        if (!empty($resparentids)) {
            [$pina, $pinp] = $DB->get_in_or_equal(array_keys($resparentids), SQL_PARAMS_NAMED, 'rpp');
            foreach ($DB->get_records_select('course_categories', "id $pina", $pinp, '', 'id, name') as $pc) {
                $resparents[(int)$pc->id] = (string)$pc->name;
            }
        }
    }
    // Qualification code (upper) => set of result-course ids it is delivered in.
    $qualcourseids = [];
    foreach (
        $DB->get_records_sql(
            "SELECT " . $DB->sql_concat('UPPER(programcode)', "'|'", 'courseid') . " AS k,
                UPPER(programcode) AS pc, courseid
           FROM {local_rtocompliance_enrolments}
          WHERE courseid IS NOT NULL AND courseid > 0 AND programcode IS NOT NULL AND programcode <> ''
       GROUP BY UPPER(programcode), courseid"
        ) as $r
    ) {
        $qualcourseids[(string)$r->pc][(int)$r->courseid] = true;
    }
    // Resolve the chosen parent/sub/course to a concrete set of course ids (most specific first).
    $cascadeactive = ($rcourse > 0 || $rsub > 0 || $rparent > 0);
    $matchcourseids = [];
    if ($rcourse > 0) {
        if (isset($rescourses[$rcourse])) {
            $matchcourseids[$rcourse] = true;
        }
    } else if ($rsub > 0) {
        foreach ($rescourses as $cid => $cm) {
            if ($cm['catid'] === $rsub || strpos('/' . trim($cm['catpath'], '/') . '/', '/' . $rsub . '/') !== false) {
                $matchcourseids[$cid] = true;
            }
        }
    } else if ($rparent > 0) {
        foreach ($rescourses as $cid => $cm) {
            if (strpos('/' . trim($cm['catpath'], '/') . '/', '/' . $rparent . '/') !== false) {
                $matchcourseids[$cid] = true;
            }
        }
    }
    // Narrow the qualification list to those with a result course in the chosen scope.
    if ($cascadeactive) {
        $quals = array_filter(
            $quals,
            function ($q) use ($qualcourseids, $matchcourseids) {
                if (empty($matchcourseids)) {
                    return false;
                }
                $set = $qualcourseids[strtoupper((string)$q->qualificationcode)] ?? [];
                foreach ($set as $cid => $unused) {
                    if (isset($matchcourseids[$cid])) {
                        return true;
                    }
                }
                return false;
            }
        );
    }

    // Filter bar.
    $hubcats = [];
    if ($DB->get_manager()->table_exists('course_categories')) {
        $hubcats = $DB->get_records_sql(
            "SELECT DISTINCT cc.id, cc.name
               FROM {local_rtocompliance_qualbuilder} qb
               JOIN {course_categories} cc ON cc.id = qb.categoryid
              WHERE qb.producttype = 'qualification' AND qb.status = 'active' AND qb.categoryid > 0
           ORDER BY cc.name ASC"
        );
    }
    $home['formurl'] = (new moodle_url('/local/rtocompliance/qual_cert_hub.php'))->out(false);
    $home['fq'] = $fq;
    $home['hascascade'] = !empty($rescourses);
    $home['parents'] = [];
    foreach ($resparents as $pid => $pname) {
        $home['parents'][] = ['id' => (int)$pid, 'name' => shorten_text($pname, 30), 'selected' => ($rparent == $pid)];
    }
    $home['subs'] = [];
    foreach ($ressubs as $sid => $sm) {
        $home['subs'][] = [
            'id' => (int)$sid,
            'parent' => (int)$sm['parent'],
            'name' => shorten_text($sm['name'], 30),
            'selected' => ($rsub == $sid),
        ];
    }
    $home['courses'] = [];
    foreach ($rescourses as $coid => $cm) {
        $home['courses'][] = [
            'id' => (int)$coid,
            'sub' => (int)$cm['catid'],
            'catpath' => $cm['catpath'],
            'name' => shorten_text($cm['name'], 40),
            'selected' => ($rcourse == $coid),
        ];
    }
    $home['hascats'] = empty($rescourses) && !empty($hubcats);
    $home['cats'] = [];
    foreach ($hubcats as $hc) {
        $home['cats'][] = ['id' => (int)$hc->id, 'name' => shorten_text($hc->name, 36), 'selected' => ($fcat == $hc->id)];
    }
    $home['filtered'] = ($fq !== '' || $fcat > 0 || $cascadeactive);
    $home['matches'] = get_string('chub_home_matches', 'local_rtocompliance', count($quals));
    // Version 6.2.84 cascade behaviour (mirrors Student Results): keep sub/course showing only the
    // options under the current upstream selection, reset downstream on change, then submit.
    $PAGE->requires->js_call_amd('local_rtocompliance/cascade_filter', 'init', ['rtoc-hub-parent', 'rtoc-hub-sub', 'rtoc-hub-course']);

    $home['hasquals'] = !empty($quals);
    $home['rows'] = [];
    foreach ($quals as $q) {
        // ── Cached stats (complete, pending, issued, enrolled). ──────────
        $stats         = local_rtocompliance_qch_get_hub_stats($q, $dbmanhome);
        $pendingcount  = (int)$stats['pending'];

        // Cache-age label shown below the counts.
        $cacheage = '';
        if ($stats['from_cache']) {
            $agemin = max(0, (int)round((time() - (int)$stats['ts']) / 60));
            $cacheage = $agemin === 0
                ? get_string('chub_cached_now', 'local_rtocompliance')
                : get_string('chub_cached_min', 'local_rtocompliance', $agemin);
        }

        // Autocert queue (always live — a single cheap count).
        $queuecount = (int)$DB->count_records(
            'local_rtocompliance_autocerts',
            [
                'qualbuilderid' => $q->id,
                'status'        => 'pending',
            ]
        );

        $home['rows'][] = [
            'code' => $q->qualificationcode,
            'name' => format_string($q->qualificationname),
            'variant' => trim((string) ($q->streamname ?? '')),
            'enrolled' => (int)$stats['enrolled'] ?: '—',
            'complete' => (int)$stats['complete'],
            'issued' => (int)$stats['issued'],
            'pending' => $pendingcount,
            'haspending' => $pendingcount > 0,
            'queue' => $queuecount ?: '—',
            'hasqueue' => $queuecount > 0,
            'cacheage' => $cacheage,
            'detailurl' => (new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $q->id]))->out(false),
            'issueallurl' => (new moodle_url(
                '/local/rtocompliance/qual_cert_hub.php',
                [
                    'qualid'  => $q->id,
                    'action'  => 'issue_all_pending',
                    'sesskey' => sesskey(),
                ]
            ))->out(false),
            // The quoted charge is an UPPER BOUND: students without a verified USI are
            // dropped server-side before anything is issued and cost nothing.
            'issueconfirm' => get_string(
                'chub_issuepending_confirm',
                'local_rtocompliance',
                (object) [
                    'count' => $pendingcount,
                    'code' => $q->qualificationcode,
                    'credits' => $pendingcount * 10,
                    'cost' => number_format($pendingcount * 1.0, 2),
                ]
            ),
            'refreshrowurl' => (new moodle_url(
                '/local/rtocompliance/qual_cert_hub.php',
                [
                    'action'         => 'refresh_stats',
                    'refresh_qualid' => $q->id,
                    'sesskey'        => sesskey(),
                ]
            ))->out(false),
        ];
    }

    // Global catch-up scan.
    $home['scanurl'] = (new moodle_url(
        '/local/rtocompliance/qual_cert_hub.php',
        [
            'action'  => 'scan_missed',
            'sesskey' => sesskey(),
        ]
    ))->out(false);

    echo $OUTPUT->render_from_template('local_rtocompliance/qual_cert_hub_home', $home);
    echo $OUTPUT->footer();
    exit;
}

// ═══════════════════════════════════════════════════════════════════════════════
// QUAL DETAIL — four tabs for one qualification
// ═══════════════════════════════════════════════════════════════════════════════
$qual = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $qualid], '*', MUST_EXIST);

// Build detection vars and completers once (reused across all tabs).
$det           = local_rtocompliance_qch_build_detection_vars($qual);
$allcompleters = local_rtocompliance_qch_get_completers($qual, $det);
$qualcode      = $qual->qualificationcode;
$qualname      = format_string($qual->qualificationname);

// Breadcrumb, qualification banner, classic generator crosslink and tab navigation.
$detail = [
    'hublink' => (new moodle_url('/local/rtocompliance/qual_cert_hub.php'))->out(false),
    'qualtitle' => get_string('ccrt_reg_qualtxt', 'local_rtocompliance', (object) ['code' => $qualcode, 'name' => $qualname]),
    'linkedcount' => get_string('cgqc_linkedcount', 'local_rtocompliance', $det['effectiveLinkedUnitCount']),
    'completerscount' => get_string('chub_completersfound', 'local_rtocompliance', count($allcompleters)),
    'unitswithcode' => get_string('chub_unitswithcode', 'local_rtocompliance', $det['numunits']),
    'gcqdetailurl' => (new moodle_url('/local/rtocompliance/generate_qual_certs.php', ['qualid' => $qualid]))->out(false),
    'tabs' => [],
];

// Tab navigation.
$tabsdef  = [
    'ready'   => get_string('chub_tab_ready', 'local_rtocompliance'),
    'issued'  => get_string('chub_tab_issued', 'local_rtocompliance'),
    'partial' => get_string('chub_tab_partial', 'local_rtocompliance'),
    'queue'   => get_string('chub_tab_queue', 'local_rtocompliance'),
];
$activetab = array_key_exists($tab, $tabsdef) ? $tab : 'ready';
foreach ($tabsdef as $tkey => $tlabel) {
    $detail['tabs'][] = [
        'url' => (new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid, 'tab' => $tkey]))->out(false),
        'label' => $tlabel,
        'active' => ($tkey === $activetab),
    ];
}

// Version 5.9.383: instant client-side filter across the active tab's rows — works on
// every tab (not just Certs Issued), no page reload (rtoc-hub-rowfilter in the template).
$t = [];

// ═══════════════════════════════════════════════════════════════════════════════
// TAB 1 — Ready to Issue
// ═══════════════════════════════════════════════════════════════════════════════
if ($activetab === 'ready') {
    $t['nocompleters'] = empty($allcompleters);
    if (empty($allcompleters)) {
        $t['hint'] = $det['effectiveLinkedUnitCount'] > 0
            ? get_string('chub_ready_hint_linked', 'local_rtocompliance', $det['effectiveLinkedUnitCount'])
            : get_string('chub_ready_hint_outcomes', 'local_rtocompliance');
    } else {
        // Separate pending (no cert) from already-issued — batched query.
        $cids = array_keys($allcompleters);
        [$batchsql, $batchparams] = $DB->get_in_or_equal($cids, SQL_PARAMS_NAMED, 'bcu');
        $certeduserids = array_map(
            'intval',
            $DB->get_fieldset_sql(
                "SELECT DISTINCT userid FROM {local_rtocompliance_certs}
              WHERE qualificationcode = :bqc AND certtype = 'testamur'
                AND status = 'issued' AND (reissued_at IS NULL OR reissued_at = 0)
                AND userid $batchsql",
                array_merge(['bqc' => $qualcode], $batchparams)
            )
        );

        $pendingstudents = [];
        $alreadyissued   = [];
        foreach ($allcompleters as $uid => $comp) {
            if (in_array((int)$uid, $certeduserids)) {
                $alreadyissued[$uid] = $comp;
            } else {
                $pendingstudents[$uid] = $comp;
            }
        }

        $t['haspending'] = !empty($pendingstudents);
        if (!empty($pendingstudents)) {
            // ── USI PREFLIGHT (v6.3.13) ──────────────────────────────────────────
            // Same hold as the two Generate pages: a Testamur / Record of Results cannot be
            // issued without a USI verified with the USI Registry, and the gate refuses it
            // before any credit is consumed. Show the status, and make an ineligible student
            // physically unselectable instead of silently refused after a charge is confirmed.
            $qchmissingsettings = local_rtocompliance_missing_cert_settings();
            $qchusimap  = local_rtocompliance_usi_issue_status_map(array_map('intval', array_keys($pendingstudents)));
            $qchheld    = [];
            $qchreasons = [];
            $qchblocked = 0;
            foreach ($pendingstudents as $qchuid => $qchcomp) {
                $qchreason = '';
                if (!empty($qchmissingsettings)) {
                    $qchreason = get_string('cgcc_hold_settings', 'local_rtocompliance', implode(', ', $qchmissingsettings));
                } else if (empty($qchusimap[(int)$qchuid]['canissue'])) {
                    $qchreason = $qchusimap[(int)$qchuid]['reason'] ?? get_string('cgcc_hold_nousi', 'local_rtocompliance');
                }
                $qchreasons[(int)$qchuid] = $qchreason;
                $qchheld[(int)$qchuid]    = ($qchreason !== '');
                if ($qchreason !== '') {
                    $qchblocked++;
                }
            }

            $t['pendingsummary'] = get_string('chub_ready_pending', 'local_rtocompliance', count($pendingstudents));
            $t['missingsettings'] = !empty($qchmissingsettings) ? implode(', ', $qchmissingsettings) : '';
            $t['settingsurl'] = (new moodle_url(
                '/local/rtocompliance/plugin_settings.php',
                ['section' => 'local_rtocompliance_settings']
            ))->out(false);
            $t['usicallout'] = local_rtocompliance_usi_blocked_callout(
                $qchblocked,
                count($pendingstudents),
                !empty($qchmissingsettings) ? get_string('cgqc_allheld', 'local_rtocompliance') : null
            );
            $t['issuanceurl'] = (new moodle_url(
                '/local/rtocompliance/qual_cert_hub.php',
                [
                    'qualid'  => $qualid,
                    'action'  => 'issue',
                    'sesskey' => sesskey(),
                ]
            ))->out(false);
            $t['issuenone'] = get_string('chub_issue_none', 'local_rtocompliance');
            $t['issuemessage'] = get_string('chub_issue_message', 'local_rtocompliance');

            $t['rows'] = [];
            foreach ($pendingstudents as $uid => $comp) {
                $tc      = (int)($comp->timecompleted ?? 0);
                // USI-PREFLIGHT (v6.3.13)
                $uheld   = !empty($qchheld[(int)$uid]);
                $ustatus = $qchusimap[(int)$uid] ?? ['status' => 'norecord', 'canissue' => false, 'usi' => '', 'reason' => ''];
                $ureason = $qchreasons[(int)$uid] ?? '';
                // NO-CORE-WRITES (v5.9.411): read-only account status; the plugin no
                // longer unsuspends Moodle accounts (activate in Moodle user admin).
                $issuspended = !empty($comp->suspended);
                $t['rows'][] = [
                    'uid' => (int)$uid,
                    'held' => $uheld,
                    'tint' => $uheld && !$issuspended,
                    'heldtitle' => get_string(
                        'cgcc_t_cannotissue',
                        'local_rtocompliance',
                        $ureason !== '' ? $ureason : get_string('cgcc_t_refused', 'local_rtocompliance')
                    ),
                    'fullname' => fullname($comp),
                    'suspended' => $issuspended,
                    'username' => $comp->username ?? '',
                    'email' => $comp->email ?? '',
                    'completed' => $tc > 0
                        ? userdate($tc, get_string('strftimedatetimeshort', 'langconfig'))
                        : get_string('chub_unknown', 'local_rtocompliance'),
                    'usibadge' => local_rtocompliance_usi_status_badge($ustatus),
                    'reason' => ($uheld && $ureason !== '') ? $ureason : '',
                    // Only offer the USI link when the USI is what is actually wrong.
                    'fixlink' => ($uheld && $ureason !== '' && empty($ustatus['canissue']))
                        ? local_rtocompliance_usi_fix_link((int)$uid) : '',
                ];
            }
        }

        // Collapsible already-issued list.
        $t['hasissued'] = !empty($alreadyissued);
        $t['issuedsummary'] = get_string('chub_ready_alreadyissued', 'local_rtocompliance', count($alreadyissued));
        $t['issuedrows'] = [];
        foreach ($alreadyissued as $uid => $comp) {
            $t['issuedrows'][] = [
                'fullname' => fullname($comp),
                'username' => $comp->username ?? '',
                'email' => $comp->email ?? '',
            ];
        }
    }
}

if ($activetab === 'issued') {
    $search    = optional_param('q', '', PARAM_TEXT);
    $qclean    = trim($search);
    $pagenum  = optional_param('page', 0, PARAM_INT);
    $perpage   = 50;

    $likesql   = '';
    $likeparam = [];
    if ($qclean !== '') {
        $likesql = " AND (" . $DB->sql_like('u.firstname', ':fn', false)
                 . " OR " . $DB->sql_like('u.lastname', ':ln', false)
                 . " OR " . $DB->sql_like('u.email', ':em', false)
                 . " OR " . $DB->sql_like('c.certnumber', ':cn', false)
                 . " OR " . $DB->sql_like('u.username', ':un', false) . ")";
        $esc       = '%' . $DB->sql_like_escape($qclean) . '%';
        $likeparam = ['fn' => $esc, 'ln' => $esc, 'em' => $esc, 'cn' => $esc, 'un' => $esc];
    }

    $baseparams = array_merge(['qc' => $qualcode], $likeparam);
    $totalcerts = (int)$DB->count_records_sql(
        "SELECT COUNT(*) FROM {local_rtocompliance_certs} c JOIN {user} u ON u.id = c.userid
          WHERE c.qualificationcode = :qc AND c.status = 'issued'
            AND (c.reissued_at IS NULL OR c.reissued_at = 0) $likesql",
        $baseparams
    );
    $certrows   = $DB->get_records_sql(
        "SELECT c.id, c.userid, c.certtype, c.certnumber, c.timecreated,
                u.firstname, u.lastname, u.email, u.username
           FROM {local_rtocompliance_certs} c
           JOIN {user} u ON u.id = c.userid
          WHERE c.qualificationcode = :qc AND c.status = 'issued'
            AND (c.reissued_at IS NULL OR c.reissued_at = 0) $likesql
          ORDER BY c.timecreated DESC",
        $baseparams,
        $pagenum * $perpage,
        $perpage
    );

    // Search bar.
    $t['searchbaseurl'] = (new moodle_url('/local/rtocompliance/qual_cert_hub.php', ['qualid' => $qualid, 'tab' => 'issued']))->out(false);
    $t['qualid'] = $qualid;
    $t['q'] = $qclean;
    $t['hasrows'] = !empty($certrows);
    $t['noresults'] = $qclean !== ''
        ? get_string('chub_issued_nomatch', 'local_rtocompliance', $qclean)
        : get_string('chub_issued_none', 'local_rtocompliance');
    $t['showing'] = get_string(
        'chub_issued_showing',
        'local_rtocompliance',
        (object) ['count' => count($certrows), 'total' => $totalcerts]
    );
    $t['rows'] = [];
    foreach ($certrows as $row) {
        $t['rows'][] = [
            'name' => $row->firstname . ' ' . $row->lastname,
            'username' => $row->username ?? '',
            'email' => $row->email ?? '',
            'certtype' => ucfirst($row->certtype ?? ''),
            'certurl' => (new moodle_url('/local/rtocompliance/certificates.php', ['view' => $row->id]))->out(false),
            'certnumber' => $row->certnumber ?? '',
            'issued' => $row->timecreated
                ? userdate((int)$row->timecreated, get_string('strftimedatetimeshort', 'langconfig')) : '—',
        ];
    }
    $t['pagingbar'] = '';
    if (!empty($certrows) && $totalcerts > $perpage) {
        $pagingurl = new moodle_url(
            '/local/rtocompliance/qual_cert_hub.php',
            [
                'qualid' => $qualid, 'tab' => 'issued', 'q' => $qclean,
            ]
        );
        $t['pagingbar'] = $OUTPUT->paging_bar($totalcerts, $pagenum, $perpage, $pagingurl);
    }
}

// ═══════════════════════════════════════════════════════════════════════════════
// TAB 3 — Partially Complete  (safety cap: 500 enrolled students)
// ═══════════════════════════════════════════════════════════════════════════════
if ($activetab === 'partial') {
    $partialcap  = 500;
    $maxmissing  = optional_param('maxmissing', 0, PARAM_INT); // 0 = no filter
    $allcids     = $det['alllinkedcourseids'];

    $t['nocourses'] = empty($allcids);
    if (!empty($allcids)) {
        [$cidinsql, $cidparams] = $DB->get_in_or_equal($allcids, SQL_PARAMS_NAMED, 'ec');
        $enrolled = $DB->get_records_sql(
            "SELECT DISTINCT ue.userid FROM {user_enrolments} ue
               JOIN {enrol} en ON en.id = ue.enrolid
              WHERE en.courseid $cidinsql AND ue.status = 0",
            $cidparams,
            0,
            $partialcap + 1  // +1 so we can detect the cap was exceeded
        );

        $cappedat = count($enrolled) > $partialcap;
        $t['capped'] = $cappedat ? get_string('chub_partial_capped', 'local_rtocompliance', $partialcap) : '';
        if ($cappedat) {
            array_pop($enrolled);
        }

        $t['noenrolled'] = empty($enrolled);
        if (!empty($enrolled)) {
            $completerids = array_keys($allcompleters);
            $numtotal     = max(1, $det['numunits']); // Avoid division by zero
            $partials     = [];

            // TASK-52 (v5.9.350): Build a full unitcode→unitname map once so we can
            // derive the missing-unit list for each student without extra DB calls.
            $allqualunits = local_rtocompliance_get_qualbuilder_unit_list($qual->id);
            $allunitmap   = []; // unitcode => unitname (preserves QB sequence order)
            foreach ($allqualunits as $u) {
                if (!empty($u['code'])) {
                    $allunitmap[$u['code']] = $u['name'] ?? '';
                }
            }

            foreach ($enrolled as $row) {
                $uid = (int)$row->userid;
                if (in_array($uid, $completerids)) {
                    continue; // Fully complete — skip (shown in Tab 1).
                }
                $doneunits = local_rtocompliance_get_completed_units_for_qual($qual->id, $uid);
                if (empty($doneunits)) {
                    continue; // Zero progress — not worth showing.
                }
                $userobj = $DB->get_record('user', ['id' => $uid], 'id,firstname,lastname,email,username', IGNORE_MISSING);
                if (!$userobj) {
                    continue;
                }
                $pct = min(100, (int)round(100 * count($doneunits) / $numtotal));

                // Compute missing units: all qual units that are NOT in the done set.
                $doneunitcodes = array_column($doneunits, 'code');
                $missingunits  = [];
                foreach ($allunitmap as $code => $name) {
                    if (!in_array($code, $doneunitcodes)) {
                        $missingunits[] = ['code' => $code, 'name' => $name];
                    }
                }

                $partials[] = [
                    'user'    => $userobj,
                    'done'    => count($doneunits),
                    'total'   => $numtotal,
                    'percent' => $pct,
                    'missing' => $missingunits,
                ];
            }

            usort(
                $partials,
                function ($a, $b) {
                    return $b['percent'] - $a['percent'];
                }
            );

            // ── Units-remaining filter ────────────────────────────────────────
            $totalbeforefilter = count($partials);
            if ($maxmissing > 0) {
                $partials = array_values(
                    array_filter(
                        $partials,
                        function ($p) use ($maxmissing) {
                            return count($p['missing']) <= $maxmissing;
                        }
                    )
                );
            }

            // Filter bar (rendered before the empty-check so it always shows).
            $filterbaseurl = (new moodle_url(
                '/local/rtocompliance/qual_cert_hub.php',
                [
                    'qualid' => $qualid, 'tab' => 'partial',
                ]
            ))->out(false);
            $t['filters'] = [];
            foreach ([0, 1, 2, 3, 5] as $val) {
                $t['filters'][] = [
                    'url' => $val === 0 ? $filterbaseurl : $filterbaseurl . '&maxmissing=' . $val,
                    'label' => $val === 0
                        ? get_string('chub_partial_all', 'local_rtocompliance')
                        : get_string($val === 1 ? 'chub_partial_away_one' : 'chub_partial_away', 'local_rtocompliance', $val),
                    'active' => ((int)$maxmissing === $val),
                ];
            }
            $t['filtercount'] = $maxmissing > 0
                ? get_string(
                    'chub_partial_shown',
                    'local_rtocompliance',
                    (object) ['count' => count($partials), 'total' => $totalbeforefilter]
                )
                : '';

            $t['haspartials'] = !empty($partials);
            $t['nopartials'] = $maxmissing > 0
                ? get_string($maxmissing === 1 ? 'chub_partial_nomatch_one' : 'chub_partial_nomatch', 'local_rtocompliance', $maxmissing)
                : get_string('chub_partial_none', 'local_rtocompliance');
            $t['partialsummary'] = get_string('chub_partial_summary', 'local_rtocompliance', count($partials));
            $t['rows'] = [];
            foreach ($partials as $p) {
                $pct         = $p['percent'];
                $missingcnt  = count($p['missing']);
                $t['rows'][] = [
                    'fullname' => fullname($p['user']),
                    'username' => $p['user']->username ?? '',
                    'email' => $p['user']->email ?? '',
                    'percent' => $pct,
                    'barclass' => $pct >= 75 ? 'chub-bar-good' : ($pct >= 50 ? 'chub-bar-mid' : 'chub-bar-low'),
                    'done' => get_string(
                        'chub_partial_done',
                        'local_rtocompliance',
                        (object) ['done' => $p['done'], 'total' => $p['total']]
                    ),
                    'hasmissing' => $missingcnt > 0,
                    'missingsummary' => get_string(
                        $missingcnt === 1 ? 'chub_partial_needed_one' : 'chub_partial_needed',
                        'local_rtocompliance',
                        $missingcnt
                    ),
                    'missing' => array_map(
                        fn($mu) => ['code' => $mu['code'], 'name' => $mu['name'] ?? '', 'hasname' => !empty($mu['name'])],
                        $p['missing']
                    ),
                ];
            }
        }
    }
}

// ═══════════════════════════════════════════════════════════════════════════════
// TAB 4 — Autocert Queue
// ═══════════════════════════════════════════════════════════════════════════════
if ($activetab === 'queue') {
    $dbmanq4 = $DB->get_manager();
    $t['notables'] = !$dbmanq4->table_exists('local_rtocompliance_autocerts')
        || !$dbmanq4->table_exists('local_rtocompliance_students');
    if (!$t['notables']) {
        $queuerows = $DB->get_records_sql(
            "SELECT ac.id, ac.status, ac.certtypes, ac.creditcost, ac.errormessage,
                    ac.timecreated,
                    u.id AS userid, u.firstname, u.lastname, u.email, u.username,
                    u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
               FROM {local_rtocompliance_autocerts} ac
               JOIN {local_rtocompliance_students} s ON s.id = ac.studentid
               JOIN {user} u ON u.id = s.userid
              WHERE ac.qualbuilderid = :qbid
              ORDER BY ac.status ASC, ac.timecreated DESC",
            ['qbid' => $qualid]
        );

        $pendingqueue = array_filter($queuerows, fn($r) => $r->status === 'pending');

        // Process button + info.
        $t['haspendingqueue'] = !empty($pendingqueue);
        if (!empty($pendingqueue)) {
            $pqcount = count($pendingqueue);
            $t['processurl'] = (new moodle_url(
                '/local/rtocompliance/qual_cert_hub.php',
                [
                    'qualid'  => $qualid,
                    'action'  => 'process_queue',
                    'sesskey' => sesskey(),
                ]
            ))->out(false);
            $t['pendingcount'] = get_string($pqcount === 1 ? 'chub_queue_pending_one' : 'chub_queue_pending', 'local_rtocompliance', $pqcount);
            $t['processmessage'] = get_string(
                $pqcount === 1 ? 'chub_queue_process_confirm_one' : 'chub_queue_process_confirm',
                'local_rtocompliance',
                (object) ['count' => $pqcount, 'credits' => $pqcount * 10, 'cost' => number_format($pqcount * 1.0, 2)]
            );
        }

        // Per-qual catch-up scan.
        $t['scanurl'] = (new moodle_url(
            '/local/rtocompliance/qual_cert_hub.php',
            [
                'action'      => 'scan_missed',
                'scan_qualid' => $qualid,
                'sesskey'     => sesskey(),
            ]
        ))->out(false);
        $t['scanconfirm'] = get_string('chub_queue_scan_confirm', 'local_rtocompliance', $qualcode);

        // Retry All Failed button (shown only when there are failed rows).
        $failedqueue = array_filter($queuerows, fn($r) => $r->status === 'failed');
        $t['hasfailed'] = !empty($failedqueue);
        if (!empty($failedqueue)) {
            $fqcount = count($failedqueue);
            $t['retryallurl'] = (new moodle_url(
                '/local/rtocompliance/qual_cert_hub.php',
                [
                    'qualid'  => $qualid,
                    'action'  => 'retry_all_failed',
                    'sesskey' => sesskey(),
                ]
            ))->out(false);
            $t['failedcount'] = get_string($fqcount === 1 ? 'chub_queue_failed_one' : 'chub_queue_failed', 'local_rtocompliance', $fqcount);
            $t['retryallconfirm'] = get_string(
                $fqcount === 1 ? 'chub_queue_retryall_confirm_one' : 'chub_queue_retryall_confirm',
                'local_rtocompliance',
                $fqcount
            );
        }

        // Full queue table.
        $t['hasrows'] = !empty($queuerows);
        $t['rows'] = [];
        foreach ($queuerows as $row) {
            $known = in_array($row->status, ['pending', 'complete', 'failed'], true);
            $t['rows'][] = [
                'fullname' => fullname($row),
                'username' => $row->username ?? '',
                'email' => $row->email ?? '',
                'certtypes' => $row->certtypes ?? '',
                'statusclass' => $known ? 'chub-qstatus-' . $row->status : 'chub-qstatus-other',
                'statustip' => get_string($known ? 'chub_qtip_' . $row->status : 'chub_qtip_other', 'local_rtocompliance'),
                'status' => ucfirst($row->status),
                'added' => $row->timecreated
                    ? userdate((int)$row->timecreated, get_string('strftimedateshort', 'langconfig')) : '—',
                'notes' => $row->errormessage ?? '',
                'retryurl' => $row->status === 'failed'
                    ? (new moodle_url(
                        '/local/rtocompliance/qual_cert_hub.php',
                        [
                            'qualid'  => $qualid,
                            'action'  => 'retry_autocert',
                            'rowid'   => $row->id,
                            'sesskey' => sesskey(),
                        ]
                    ))->out(false)
                    : '',
            ];
        }
    }
}

$detail['tabhtml'] = $OUTPUT->render_from_template('local_rtocompliance/qual_cert_hub_' . $activetab, $t);
echo $OUTPUT->render_from_template('local_rtocompliance/qual_cert_hub_detail', $detail);
echo $OUTPUT->footer();
