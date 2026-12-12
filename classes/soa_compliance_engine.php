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
 * RTO Compliance plugin — soa_compliance_engine.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Version 4.6.101 MULTI-UNIT-SOA — Backend compliance engine.
// Fetches eligible units for a student from Moodle course completions,
// runs per-unit AQF/ASQA compliance checks, groups units into suggested
// SOA bundles, and writes immutable compliance snapshots at issue time.
//
// Moodle object mapping:
// Category   → Qualification / Training Package
// Course     → Unit of Competency  (course shortname = unit code)
// Completion → Competency outcome

namespace local_rtocompliance;

defined('MOODLE_INTERNAL') || die();

class soa_compliance_engine {
    // AVETMISS (NAT00120) outcome identifiers that mean "competency achieved"
    // and therefore make a unit eligible for inclusion on a Statement of Attainment.
    // 20 = Competency achieved / pass
    // 51 = RPL granted
    // 60 = Credit transfer / national recognition
    // 81 = Non-assessable enrolment — satisfactorily completed
    const COMPETENT_OUTCOMES = ['20', '51', '60', '81'];

    // Full AVETMISS 8.0 national outcome identifier labels.
    const OUTCOME_LABELS = [
        '20' => 'Competency achieved/pass',
        '30' => 'Competency not achieved/fail',
        '40' => 'Withdrawn/discontinued',
        '51' => 'RPL granted',
        '52' => 'RPL not granted',
        '60' => 'Credit transfer/national recognition',
        '61' => 'Superseded subject',
        '70' => 'Continuing activity',
        '81' => 'Non-assessable enrolment — satisfactorily completed',
        '82' => 'Non-assessable enrolment — withdrawn/not satisfactorily completed',
        // v6.3.30: aligned with avetmiss_codes::get_outcome_identifiers() (AVETMISS 2.3).
        '41' => 'Incomplete due to RTO closure',
        '85' => 'Not yet started',
        '00' => 'Result not finalised',
    ];

    /**
     * Return every unit the student has completed that is eligible for SOA inclusion.
     *
     * Each element is a stdClass with:
     *   courseid, unitcode, unittitle, categoryid, categoryname,
     *   completiondate, outcomeidentifier, outcomeLabel,
     *   compliance['errors'], compliance['warnings'],
     *   compliant (bool), already_on_soa (bool)
     *
     * @param int  $userid
     * @param bool $override   When true, include units with non-competent outcomes
     * @return stdClass[]
     */
    /**
     * Resolve a course's national unit-of-competency code from the course itself, in the order
     * that survives semester course-copying: the course ID number when it is a valid code, else
     * the national code prefix in the course full name (e.g. "TLIX5049 Determine indirect taxes
     * (DIT) 20S2" -> TLIX5049), else the shortname as a last resort. Read from the course — never
     * the courseid — because every semester copy is a new courseid but keeps the same code in its
     * name, so this is the key that lets duplicate semester copies de-dup back to one unit.
     *
     * @param  string|null $idnumber  course.idnumber
     * @param  string|null $fullname  course.fullname
     * @param  string|null $shortname course.shortname
     * @return string  the national unit code (upper-cased), or '' if none can be found
     */
    private static function resolve_national_unit_code($idnumber, $fullname, $shortname): string {
        // A nationally recognised unit/qual code: 2–8 letters then 3–6 digits, optional 0–2
        // trailing letters (TLIX5049, TLIR4001, BSBOPS505, TLIX0008, TLI50816). Same shape as the
        // canonical local_rtocompliance_extract_unit_code_from_name() so both agree on what a code is.
        $id = strtoupper(trim((string)$idnumber));
        if ($id !== '' && preg_match('/^([A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2})$/', $id)) {
            return $id;
        }
        $fn = strtoupper(trim((string)$fullname));
        if ($fn !== '' && preg_match('/^([A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2})\b/', $fn, $m)) {
            return $m[1];
        }
        return strtoupper(trim((string)$shortname));
    }

    /**
     * REGISTER-ONLY-UNITS (v6.3.29): the label shown in place of a Moodle category for a unit
     * that exists only in the results register (no delivery course at this RTO).
     *
     * @param  string $outcome AVETMISS national outcome identifier
     * @return string
     */
    private static function registeronly_label(string $outcome): string {
        if ($outcome === '60') {
            return 'Credit transfer (national recognition)';
        }
        if ($outcome === '51') {
            return 'Recognition of prior learning';
        }
        return 'Results register (not delivered by this RTO)';
    }

    public static function get_eligible_units(int $userid, bool $override = false): array {
        global $DB;

        $dbman = $DB->get_manager();

        // ── Course completions ───────────────────────────────────────────────
        // SOA-DELETED-COL-FIX (v5.9.254): removed AND c.deleted = 0 — Moodle's {course}
        // table has NO deleted column (courses are hard-deleted from the table). This
        // condition caused a dml_read_exception on every getstudent and getunits AJAX
        // call, producing "Student not found" and "Error reading from database" for
        // every student regardless of their actual data.
        $completions = $DB->get_records_sql(
            "SELECT cc.id AS ccid,
                    cc.course AS courseid,
                    cc.timecompleted,
                    c.shortname, c.fullname, c.idnumber AS courseidnumber,
                    c.category,
                    cat.name  AS catname,
                    cat.idnumber AS catidnumber
             FROM   {course_completions} cc
             JOIN   {course} c            ON c.id   = cc.course
             JOIN   {course_categories} cat ON cat.id = c.category
             WHERE  cc.userid = :uid
               AND  cc.timecompleted IS NOT NULL
               AND  cc.timecompleted > 0",
            ['uid' => $userid]
        );

        // REGISTER-ONLY-UNITS (v6.3.29): do NOT bail out when there are no Moodle course
        // completions. RPL (51) and Credit Transfer (60) are posted straight to the results
        // register by local_rtocompliance_apply_rpl_outcome() and deliberately never create a
        // {course_completions} row (the RTO did not deliver or assess the unit). A student whose
        // only competent results are credit transfers still has units eligible for a Statement of
        // Attainment, so the register sweep below must run even with zero completions.
        $completions = $completions ?: [];

        // ── AVETMISS outcome per course (from enrolments table if present) ───
        $outcomemap = [];  // courseid => outcomeidentifier
        if (
            $dbman->table_exists('local_rtocompliance_enrolments') &&
            $dbman->table_exists('local_rtocompliance_students')
        ) {
            $stud = $DB->get_record(
                'local_rtocompliance_students',
                ['userid' => $userid],
                'id',
                IGNORE_MISSING
            );
            if ($stud) {
                // FIRST-COLUMN-UNIQUENESS (v6.3.30): this map is keyed by courseid, and
                // get_records_sql() keys its result by the first column and silently drops
                // duplicates — so the id DESC ordering the "first wins" loop below relies on was
                // already being decided inside the DML layer, and on developer sites Moodle
                // emitted "Did you remember to make the first column something unique … Duplicate
                // value '0' found in column 'courseid'" on every load of the SoA wizard.
                //
                // courseid = 0 is the culprit: every granted RPL/credit transfer carries it, so a
                // student with two credits always collides. Those rows have no course, contribute
                // nothing to a map keyed BY course, and are handled by the register sweep further
                // down — exclude them. Selecting e.id keeps the first column genuinely unique for
                // the remaining rows, which is what the DML layer asks for.
                $rows = $DB->get_records_sql(
                    "SELECT id, courseid, outcomeidentifier
                     FROM {local_rtocompliance_enrolments}
                     WHERE studentid = :sid AND courseid > 0 ORDER BY id DESC",
                    ['sid' => $stud->id]
                );
                foreach ($rows as $row) {
                    if (!isset($outcomemap[$row->courseid])) {
                        $outcomemap[$row->courseid] = $row->outcomeidentifier;
                    }
                }
            }
        }

        // ── Student record for USI check ─────────────────────────────────────
        $student = null;
        if ($dbman->table_exists('local_rtocompliance_students')) {
            $student = $DB->get_record(
                'local_rtocompliance_students',
                ['userid' => $userid],
                'id, usi, usiverified, usiexempt',
                IGNORE_MISSING
            );
        }

        $moodleuser  = \core_user::get_user($userid);
        $useractive  = $moodleuser && !$moodleuser->deleted && !$moodleuser->suspended;

        // ── Units already on an issued SOA for this student ──────────────────
        $issuedcodes = [];
        $existingsoas = $DB->get_records_sql(
            "SELECT units FROM {local_rtocompliance_certs}
             WHERE userid = :uid AND certtype = 'statement' AND status = 'issued'",
            ['uid' => $userid]
        );
        foreach ($existingsoas as $soa) {
            if (!empty($soa->units)) {
                foreach ((json_decode($soa->units, true) ?: []) as $u) {
                    if (!empty($u['code'])) {
                        $issuedcodes[strtoupper(trim($u['code']))] = true;
                    }
                }
            }
        }
        if ($dbman->table_exists('local_rtocompliance_soa_snapshot')) {
            $snaps = $DB->get_records_sql(
                "SELECT sn.unitcode
                 FROM {local_rtocompliance_soa_snapshot} sn
                 JOIN {local_rtocompliance_certs} c ON c.id = sn.certid
                 WHERE sn.userid = :uid AND c.status = 'issued'",
                ['uid' => $userid]
            );
            foreach ($snaps as $sn) {
                $issuedcodes[strtoupper(trim($sn->unitcode))] = true;
            }
        }

        // ── Build unit list ──────────────────────────────────────────────────
        $units = [];
        foreach ($completions as $comp) {
            // Version 6.2.86 TREE-FIRST CODE: resolve the national unit code from the course (ID number ->
            // full-name prefix -> shortname) instead of blindly using the shortname, which at many
            // RTOs is a semester code ("DIT 20S2") rather than the national code (TLIX5049).
            $unitcode = self::resolve_national_unit_code(
                $comp->courseidnumber ?? '',
                $comp->fullname ?? '',
                $comp->shortname ?? ''
            );
            $outcome  = $outcomemap[$comp->courseid] ?? '20';

            if (!$override && !in_array($outcome, self::COMPETENT_OUTCOMES, true)) {
                continue;
            }

            $compliance = self::check_unit_compliance(
                $userid,
                $comp->courseid,
                $unitcode,
                $outcome,
                $student,
                $useractive
            );

            $u = new \stdClass();
            $u->courseid         = (int)$comp->courseid;
            $u->unitcode         = $unitcode;
            $u->unittitle        = $comp->fullname;
            $u->categoryid       = (int)$comp->category;
            $u->categoryname     = $comp->catname;
            $u->categoryidnumber = $comp->catidnumber ?? '';
            // Version 5.9.369 QUAL-RESOLVE: the immediate Moodle category is usually a
            // semester/archive folder ("Archive s21"), not the qualification. Keep it
            // as the semester label; the real qualification is resolved below.
            $u->semesterlabel    = $comp->catname;
            $u->completiondate   = (int)$comp->timecompleted;
            $u->outcomeidentifier = $outcome;
            $u->outcomeLabel     = self::OUTCOME_LABELS[$outcome] ?? $outcome;
            $u->compliance       = $compliance;
            $u->compliant        = empty($compliance['errors']);
            $u->already_on_soa  = isset($issuedcodes[$unitcode]);

            $units[] = $u;
        }

        // Version 6.2.86 DE-DUPLICATE ACROSS SEMESTER COPIES. The same national unit is delivered as a
        // fresh Moodle course every semester (course copy => new courseid), so a learner who did
        // TLIX5049 across two intakes has two completions in two courses. Collapse to ONE row per
        // resolved national unit code (the key that survives course-copying; courseid does not).
        // Keep policy: a competent outcome always beats a non-competent one; among equal competency
        // the latest completion date wins. semestercopies records how many copies were collapsed so
        // the UI can show "(latest of N intakes)" if wanted; the kept row's courseid/date/outcome is
        // the one that will appear on the SOA.
        $bycode = [];
        foreach ($units as $u) {
            // Never merge blank codes together (they are genuinely unidentified units).
            $key = ($u->unitcode !== '') ? $u->unitcode : ('COURSE:' . $u->courseid);
            if (!isset($bycode[$key])) {
                $u->semestercopies = 1;
                $bycode[$key] = $u;
                continue;
            }
            $cur = $bycode[$key];
            $copies = ($cur->semestercopies ?? 1) + 1;
            $incumbentcompetent  = in_array($cur->outcomeidentifier, self::COMPETENT_OUTCOMES, true);
            $challengercompetent = in_array($u->outcomeidentifier, self::COMPETENT_OUTCOMES, true);
            $take = false;
            if ($challengercompetent && !$incumbentcompetent) {
                $take = true;
            } else if (
                $challengercompetent === $incumbentcompetent
                    && (int)$u->completiondate > (int)$cur->completiondate
            ) {
                $take = true;
            }
            if ($take) {
                $u->semestercopies = $copies;
                $bycode[$key] = $u;
            } else {
                $cur->semestercopies = $copies;
            }
        }
        $units = array_values($bycode);

        // REGISTER-ONLY-UNITS (v6.3.29) — RPL / Credit Transfer.
        //
        // Everything above is driven by {course_completions}: a unit only becomes eligible if the
        // student completed a Moodle course for it. RPL (outcome 51) and Credit Transfer (outcome
        // 60) are, by definition, units this RTO did NOT deliver — apply_rpl_outcome() writes them
        // to {local_rtocompliance_enrolments} with courseid = 0 and explicitly never touches
        // {course_completions}. The result was that an approved credit transfer could never appear
        // in the multi-unit SoA wizard: correct data, correct outcome, invisible unit.
        //
        // Sweep the results register for competent outcomes whose unit code is not already present
        // from a course completion, and add them as first-class eligible units. Their qualification
        // comes from the register row's programcode (set from the RPL/CT record) rather than the
        // course map, because there is no course to map.
        if ($student && $dbman->table_exists('local_rtocompliance_enrolments')) {
            // SCOPE (v6.3.30): this sweep is deliberately confined to results that were GRANTED
            // rather than delivered — the rows local_rtocompliance_apply_rpl_outcome() writes,
            // whether it created them itself (courseid = 0, no Moodle course exists) or converted
            // an existing delivery enrolment. Both carry manualoutcome = 1 with outcome 51 or 60,
            // and that pair — not courseid — is the marker. It matches the predicate
            // skipped_programcodes.php and process_enrolment_task.php already use.
            //
            // courseid = 0 alone is NOT sufficient and must not be used here: results_importer.php
            // writes historical NAT-imported results with courseid = 0 and manualoutcome = 0
            // whenever the unit has no Moodle course. Sweeping on courseid alone would put every
            // such imported result into the wizard, labelled "not delivered by this RTO", and let
            // an admin issue an AQF Statement of Attainment for a unit with no completion evidence
            // behind it — removing the course-completion requirement that gates the whole screen.
            $scopesql = ' AND e.manualoutcome = 1
                          AND e.outcomeidentifier IN (:sc51, :sc60)';
            $outparams = ['sc51' => '51', 'sc60' => '60'];
            // With $override on, the wizard is explicitly showing non-competent results too, so
            // the outcome filter is dropped — but the scope predicate above still applies, so an
            // override can never turn this into a sweep of ordinary delivered enrolments.
            $outsql = '';
            if (!$override) {
                [$outsql, $outinparams] = $DB->get_in_or_equal(
                    self::COMPETENT_OUTCOMES,
                    SQL_PARAMS_NAMED,
                    'roc'
                );
                $outsql = ' AND e.outcomeidentifier ' . $outsql;
                $outparams = array_merge($outparams, $outinparams);
            }
            $outparams['rosid'] = $student->id;
            $regrows = $DB->get_records_sql(
                "SELECT e.id, e.courseid, e.unitcode, e.unitname, e.programcode, e.programname,
                        e.outcomeidentifier, e.assessmentdate, e.activityenddate, e.timemodified
                   FROM {local_rtocompliance_enrolments} e
                  WHERE e.studentid = :rosid
                    AND e.unitcode IS NOT NULL AND e.unitcode <> ''"
                    . $scopesql . $outsql . "
               ORDER BY CASE WHEN e.outcomeidentifier IN ('20','51','60','81') THEN 0 ELSE 1 END ASC,
                        e.timemodified DESC, e.id DESC",
                $outparams
            );
            foreach ($regrows as $r) {
                $code = strtoupper(trim((string)$r->unitcode));
                if ($code === '' || isset($bycode[$code])) {
                    continue; // Already surfaced from a Moodle course completion.
                }
                $outcome = (string)$r->outcomeidentifier;
                if (!$override && !in_array($outcome, self::COMPETENT_OUTCOMES, true)) {
                    continue;
                }
                $date = (int)($r->assessmentdate ?: $r->activityenddate ?: $r->timemodified);

                $u = new \stdClass();
                $u->courseid          = (int)$r->courseid;
                $u->unitcode          = $code;
                $u->unittitle         = trim((string)$r->unitname) !== '' ? trim((string)$r->unitname) : $code;
                $u->categoryid        = 0;
                $u->categoryname      = self::registeronly_label($outcome);
                $u->categoryidnumber  = '';
                $u->semesterlabel     = self::registeronly_label($outcome);
                $u->completiondate    = $date;
                $u->outcomeidentifier = $outcome;
                $u->outcomeLabel      = self::OUTCOME_LABELS[$outcome] ?? $outcome;
                $u->compliance        = self::check_unit_compliance(
                    $userid,
                    (int)$r->courseid,
                    $code,
                    $outcome,
                    $student,
                    $useractive
                );
                $u->compliant         = empty($u->compliance['errors']);
                $u->already_on_soa    = isset($issuedcodes[$code]);
                $u->semestercopies    = 1;
                // Marks a unit that exists only in the results register (no Moodle delivery
                // course). The wizard uses this to label the row and to skip course-based
                // qualification resolution.
                $u->registeronly      = true;
                $u->registerprogramcode = strtoupper(trim((string)$r->programcode));
                $u->registerprogramname = trim((string)$r->programname);

                $bycode[$code] = $u;
                $units[] = $u;
            }
        }

        if (empty($units)) {
            return [];
        }

        // Version 5.9.369 QUAL-RESOLVE: attach the real qualification to every unit from the
        // source-of-truth mapping (Course → Category → Qualification), so units group
        // by qualification (e.g. "ABC12345 — Certificate IV in ...") instead of the raw
        // semester category, and Step 3 can auto-fill the qual code + name.
        $qualmap = self::resolve_qualifications_for_courses(
            array_map(function ($u) {
                return $u->courseid;
            }, $units)
        );
        foreach ($units as $u) {
            $q = $qualmap[$u->courseid] ?? null;
            if ($q && $q['qualcode'] !== '') {
                $u->qualcode       = $q['qualcode'];
                $u->qualname       = $q['qualname'] !== '' ? $q['qualname'] : $q['qualcode'];
                $u->qualtype       = $q['qualtype'];
                $u->qualsource     = $q['source'];
                $u->qualgroupkey   = 'qual:' . $q['qualcode'];
                $u->qualgrouplabel = $q['qualname'] !== ''
                    ? ($q['qualcode'] . ' — ' . $q['qualname'])
                    : $q['qualcode'];
            } else if (!empty($u->registeronly) && $u->registerprogramcode !== '') {
                // REGISTER-ONLY-UNITS (v6.3.29): an RPL/CT unit has no Moodle course to map, so
                // the qualification comes from the programcode stored on the register row (set
                // from the RPL/Credit Transfer record at approval). This is what makes a credit
                // transfer group with the delivered units of the same qualification instead of
                // sitting alone in an "unmapped" bucket.
                $u->qualcode       = $u->registerprogramcode;
                $u->qualname       = $u->registerprogramname !== ''
                    ? $u->registerprogramname : $u->registerprogramcode;
                $u->qualtype       = '';
                $u->qualsource     = 'register';
                $u->qualgroupkey   = 'qual:' . $u->registerprogramcode;
                $u->qualgrouplabel = $u->registerprogramname !== ''
                    ? ($u->registerprogramcode . ' — ' . $u->registerprogramname)
                    : $u->registerprogramcode;
            } else {
                // Unmapped — fall back to the raw category so nothing disappears.
                $u->qualcode       = '';
                $u->qualname       = '';
                $u->qualtype       = '';
                $u->qualsource     = 'none';
                $u->qualgroupkey   = 'cat:' . $u->categoryid;
                $u->qualgrouplabel = $u->categoryname;
            }

            // SELECTION-KEY (v6.3.29): the wizard used to identify a selected row by its Moodle
            // courseid. RPL/CT units have courseid 0, so every one of them collided on the same
            // key and none could be ticked or posted back. unitkey is unique per row and survives
            // a unit that has no course at all.
            $u->unitkey = ($u->unitcode !== '') ? ('U:' . $u->unitcode) : ('C:' . (int)$u->courseid);
            if (!isset($u->registeronly)) {
                $u->registeronly = false;
            }
        }

        usort(
            $units,
            function ($a, $b) {
                $c = strcmp($a->qualgrouplabel, $b->qualgrouplabel);
                return $c !== 0 ? $c : strcmp($a->unitcode, $b->unitcode);
            }
        );

        return $units;
    }

    /**
     * v5.9.369 — Resolve the qualification each completed course (unit) belongs to,
     * using the RTO's source-of-truth mappings in priority order:
     *   1. course_map           (courseid → qualcode; confirmed rows preferred)
     *   2. Qualification Builder direct link (qualunits.courseid)
     *   3. Qualification Builder variant/archive courses (qualunit_courses.courseid)
     * The qualification NAME is taken from the Qualification Builder for the resolved
     * qualcode. Returns [courseid => ['qualcode','qualname','qualtype','source']].
     *
     * @param  int[] $courseids
     * @return array
     */
    public static function resolve_qualifications_for_courses(array $courseids): array {
        global $DB;
        $out = [];
        $courseids = array_values(array_unique(array_filter(array_map('intval', $courseids))));
        if (empty($courseids)) {
            return $out;
        }
        $dbman = $DB->get_manager();

        // Qualcode → {name,type} from the Qualification Builder (active products only).
        $qualnames = [];
        if ($dbman->table_exists('local_rtocompliance_qualbuilder')) {
            $qbs = $DB->get_records_select(
                'local_rtocompliance_qualbuilder',
                "status = 'active'",
                [],
                '',
                'id, qualificationcode, qualificationname, producttype'
            );
            foreach ($qbs as $qb) {
                $qualnames[strtoupper(trim($qb->qualificationcode))] = [
                    'name' => $qb->qualificationname,
                    'type' => $qb->producttype ?: 'qualification',
                ];
            }
        }

        $addhit = function (int $cid, string $qcode, string $source) use (&$out, $qualnames) {
            if (isset($out[$cid])) {
                return; // First (higher-priority) hit wins
            }
            $qcode = strtoupper(trim($qcode));
            if ($qcode === '') {
                return;
            }
            $out[$cid] = [
                'qualcode' => $qcode,
                'qualname' => $qualnames[$qcode]['name'] ?? '',
                'qualtype' => $qualnames[$qcode]['type'] ?? 'qualification',
                'source'   => $source,
            ];
        };

        // ── #1 course_map (source of truth) — confirmed rows first ───────────────
        if ($dbman->table_exists('local_rtocompliance_course_map')) {
            [$insql, $inparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cm');
            $rows = $DB->get_records_sql(
                "SELECT id, courseid, qualcode, confirmed
                   FROM {local_rtocompliance_course_map}
                  WHERE courseid $insql AND qualcode <> ''
                  ORDER BY confirmed DESC, id ASC",
                $inparams
            );
            foreach ($rows as $r) {
                $addhit((int)$r->courseid, (string)$r->qualcode, 'map');
            }
        }

        // ── #2 Qualification Builder direct link ─────────────────────────────────
        $need = array_values(array_diff($courseids, array_keys($out)));
        if (
            $need && $dbman->table_exists('local_rtocompliance_qualunits')
                  && $dbman->table_exists('local_rtocompliance_qualbuilder')
        ) {
            [$insql, $inparams] = $DB->get_in_or_equal($need, SQL_PARAMS_NAMED, 'qb');
            $rows = $DB->get_records_sql(
                "SELECT qu.id, qu.courseid, qb.qualificationcode
                   FROM {local_rtocompliance_qualunits} qu
                   JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
                  WHERE qu.courseid $insql AND qu.selected = 1 AND qb.status = 'active'
                  ORDER BY qb.id ASC",
                $inparams
            );
            foreach ($rows as $r) {
                $addhit((int)$r->courseid, (string)$r->qualificationcode, 'qualbuilder');
            }
        }

        // ── #3 Qualification Builder variant / archive (semester-copy) courses ───
        $need = array_values(array_diff($courseids, array_keys($out)));
        if (
            $need && $dbman->table_exists('local_rtocompliance_qualunit_courses')
                  && $dbman->table_exists('local_rtocompliance_qualbuilder')
        ) {
            [$insql, $inparams] = $DB->get_in_or_equal($need, SQL_PARAMS_NAMED, 'qc');
            $rows = $DB->get_records_sql(
                "SELECT quc.id, quc.courseid, qb.qualificationcode
                   FROM {local_rtocompliance_qualunit_courses} quc
                   JOIN {local_rtocompliance_qualunits} qu ON qu.id = quc.qualunitid
                   JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
                  WHERE quc.courseid $insql AND qb.status = 'active'
                  ORDER BY qb.id ASC",
                $inparams
            );
            foreach ($rows as $r) {
                $addhit((int)$r->courseid, (string)$r->qualificationcode, 'qualbuilder');
            }
        }

        return $out;
    }

    /**
     * Run per-unit AQF/ASQA compliance checks.
     *
     * @param int $userid
     * @param int $courseid
     * @param string $unitcode
     * @param string $outcome
     * @param mixed $student
     * @param bool $useractive
     * @return array ['errors' => string[], 'warnings' => string[]]
     */
    public static function check_unit_compliance(
        int $userid,
        int $courseid,
        string $unitcode,
        string $outcome,
        $student,
        bool $useractive
    ): array {
        $errors   = [];
        $warnings = [];

        if (!in_array($outcome, self::COMPETENT_OUTCOMES, true)) {
            $errors[] = 'Outcome is not competency achieved (' . $outcome . ')';
        }

        if (!$useractive) {
            $errors[] = 'Student account is suspended or deleted';
        }

        if ($student) {
            if (
                !empty($student->usiexempt)
                && (empty($student->usi) || (int) $student->usiverified !== 1)
            ) {
                // USI-EXEMPTION (v6.3.19): a student recorded as exempt from the USI
                // requirement (e.g. all study completed outside Australia) does not fail
                // the Clause 12 check. Noted as a warning so it stays visible on screen.
                $warnings[] = 'Student is recorded as exempt from the USI requirement';
            } else if (empty($student->usi)) {
                $errors[] = 'USI not recorded — Clause 12 requires a verified USI';
            } else {
                // USI_STATUS: 0=UNVERIFIED, 1=VERIFIED, 2=FAILED, 3=PENDING, 4=MANUAL_REVIEW.
                // Using empty() was wrong — it treated 2/3/4 as truthy (verified).
                // FAILED is a compliance error; PENDING/UNVERIFIED/REVIEW are warnings.
                $vstat = (int) $student->usiverified;
                if ($vstat === 2) { // STATUS_FAILED
                    $errors[] = 'USI verification failed — student details do not match the USI Registry record. The student must correct their USI or details (Clause 12).';
                } else if ($vstat !== 1) { // Anything other than STATUS_VERIFIED
                    $warnings[] = 'USI recorded but not yet verified with USI Registry (Clause 12)';
                }
            }
        } else {
            $warnings[] = 'Student not in RTO Compliance student register';
        }

        if (empty($unitcode) || strlen($unitcode) < 4) {
            $errors[] = 'Unit code missing — set Moodle course shortname to the unit code';
        } else if (!preg_match('/\d/', $unitcode)) {
            $warnings[] = 'Unit code has no digit — confirm this is a nationally recognised unit code';
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Group eligible units into suggested SOA bundles by qualification category.
     *
     * @param  stdClass[] $units  Result of get_eligible_units()
     * @return array              [{categoryid, categoryname, units: [...]}]
     */
    public static function get_suggested_groups(array $units): array {
        $groups = [];
        foreach ($units as $unit) {
            // Version 5.9.369: group by the resolved qualification, not the raw semester category.
            $key = $unit->qualgroupkey ?? ('cat:' . $unit->categoryid);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'groupkey'     => $key,
                    'qualcode'     => $unit->qualcode ?? '',
                    'qualname'     => $unit->qualname ?? '',
                    'qualtype'     => $unit->qualtype ?? '',
                    'source'       => $unit->qualsource ?? 'none',
                    'label'        => $unit->qualgrouplabel ?? $unit->categoryname,
                    'semesters'    => [],
                    // Back-compat: keep the (first) category for any legacy consumer.
                    'categoryid'   => $unit->categoryid,
                    'categoryname' => $unit->categoryname,
                    'units'        => [],
                ];
            }
            $groups[$key]['units'][] = $unit;
            $sem = $unit->semesterlabel ?? $unit->categoryname;
            if ($sem !== '' && !in_array($sem, $groups[$key]['semesters'], true)) {
                $groups[$key]['semesters'][] = $sem;
            }
        }
        // Resolved qualifications first, then by unit count (largest bundle first).
        usort(
            $groups,
            function ($a, $b) {
                $ar = ($a['source'] !== 'none') ? 0 : 1;
                $br = ($b['source'] !== 'none') ? 0 : 1;
                if ($ar !== $br) {
                    return $ar - $br;
                }
                return count($b['units']) - count($a['units']);
            }
        );
        return array_values($groups);
    }

    /**
     * Write immutable SOA compliance snapshots for a newly issued certificate.
     * Called immediately after the cert row is inserted so historical SOA
     * records survive Moodle course renames/deletions.
     *
     * @param int        $certid
     * @param int        $userid
     * @param int        $issuedby
     * @param stdClass[] $units    Selected units from get_eligible_units()
     */
    public static function save_soa_snapshot(int $certid, int $userid, int $issuedby, array $units): void {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_rtocompliance_soa_snapshot')) {
            return;
        }

        $now = time();
        // Wrap all inserts in a transaction so the snapshot is either complete
        // or entirely absent — no partial audit records on process death.
        $transaction = $DB->start_delegated_transaction();
        foreach ($units as $unit) {
            $snap = new \stdClass();
            $snap->certid              = $certid;
            $snap->userid              = $userid;
            $snap->issuedby            = $issuedby;
            $snap->unitcode            = $unit->unitcode;
            $snap->unittitle           = $unit->unittitle;
            $snap->moodlecourseid      = $unit->courseid;
            $snap->qualcategoryid      = $unit->categoryid;
            // Version 5.9.369: store the resolved qualification label when known (falls back to
            // the raw category) so the immutable snapshot names the qualification.
            $snap->qualcategoryname    = !empty($unit->qualgrouplabel) ? $unit->qualgrouplabel : $unit->categoryname;
            $snap->completiondate      = $unit->completiondate;
            $snap->outcomeidentifier   = $unit->outcomeidentifier;
            $snap->snapshottime        = $now;
            $DB->insert_record('local_rtocompliance_soa_snapshot', $snap);
        }
        $transaction->allow_commit();
    }

    /**
     * Return a summary object for the student info panel.
     *
     * @param int $userid
     * @return array
     */
    public static function get_student_summary(int $userid): array {
        global $DB;

        $moodleuser = \core_user::get_user($userid);
        if (!$moodleuser) {
            return ['error' => 'User not found'];
        }

        $dbman = $DB->get_manager();

        $result = [
            'userid'       => $userid,
            'fullname'     => fullname($moodleuser),
            'email'        => $moodleuser->email,
            'idnumber'     => $moodleuser->idnumber,
            'active'       => !$moodleuser->deleted && !$moodleuser->suspended,
            'usi'          => null,
            'usiverified'  => false,
            'usiexempt'    => false,
        ];

        if ($dbman->table_exists('local_rtocompliance_students')) {
            $stud = $DB->get_record(
                'local_rtocompliance_students',
                ['userid' => $userid],
                'id, usi, usiverified, usiexempt',
                IGNORE_MISSING
            );
            if ($stud) {
                $result['usi']         = $stud->usi;
                $result['usiverified'] = (int)$stud->usiverified === 1; // STATUS_VERIFIED only
                $result['usiexempt']   = !empty($stud->usiexempt);      // USI-EXEMPTION (v6.3.19)
            }
        }

        // SOA-DELETED-COL-FIX (v5.9.254): removed AND c.deleted = 0 (same fix as get_eligible_units).
        $result['completedunits'] = (int)$DB->count_records_sql(
            "SELECT COUNT(*) FROM {course_completions} cc
             JOIN {course} c ON c.id = cc.course
             WHERE cc.userid = :uid AND cc.timecompleted IS NOT NULL AND cc.timecompleted > 0",
            ['uid' => $userid]
        );

        $result['existingsoas'] = (int)$DB->count_records(
            'local_rtocompliance_certs',
            ['userid' => $userid, 'certtype' => 'statement', 'status' => 'issued']
        );

        return $result;
    }
}
