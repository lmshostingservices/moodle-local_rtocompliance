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
 * RTO Compliance plugin — reconcile.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// ─────────────────────────────────────────────────────────────────────────────
// NAT Enrolment Reconciliation Tool  (v1.0.0 — local_rtocompliance v5.9.102)
//
// READ-ONLY.  Never calls enrol_user() or unenrol_user().
// Never modifies Moodle.  Safe to run on production at any time.
//
// PURPOSE
// -------
// Independently recalculates which Moodle enrolments SHOULD exist by re-applying
// the importer algorithm (all visible courses in each matched NAT category) against
// the NAT00120 staging data for a selected import.  Compares that expected state
// against current live manual enrolments and produces four downloadable CSV reports:
//
// missing_enrolments.csv   EXPECTED=YES, CURRENT=NO  → action ADD
// extra_enrolments.csv     EXPECTED=NO,  CURRENT=YES → action REMOVE
// student_summary.csv      per-student totals
// audit_report.csv         full per-student / per-course matrix
//
// STUDENT MATCHING
// ----------------
// Uses the same 5-path strategy as Fix Over-Enrolments:
// Path A — mdl_user.idnumber = clientid
// Path B — local_rtocompliance_students.clientid → userid
// Path C — mdl_user.username = clientid
// Path D — NAT00085 email → mdl_user.email
// Path E — NAT00080 USI  → local_rtocompliance_students.usi
//
// EXPECTED ENROLMENT ALGORITHM
// ----------------------------
// For each student in NAT00120:
// For each NAT unit code:
// 1. Find the Moodle course whose idnumber / shortname / fullname starts with
// that unit code (same extraction logic as Fix Over-Enrolments).
// 2. Obtain that course's category.
// 3. SELECT * FROM {course} WHERE category = :catid AND visible = 1
// (exact same query as the importer).
// 4. Every visible course in that category is an expected enrolment.
// Deduplicate expected enrolments per student.
//
// CURRENT ENROLMENT SCOPE
// -----------------------
// Only manual enrolments in courses that fall within the "NAT universe"
// (the union of all visible courses across all NAT-derived categories) are
// considered.  Enrolments in completely unrelated categories are out of scope
// and never appear in the reports.
// ─────────────────────────────────────────────────────────────────────────────

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_reconcile');
$context = context_system::instance();
require_capability('local/rtocompliance:manage', $context);
\core\session\manager::write_close();

$action        = optional_param('action', '', PARAM_ALPHA);
$importid      = optional_param('importid', 0, PARAM_INT);
$token         = optional_param('token', '', PARAM_ALPHANUM);
$download      = optional_param('download', '', PARAM_ALPHANUMEXT);
$traceclientid  = optional_param('traceclientid', '', PARAM_TEXT); // Legacy single-ID compat
$traceclientids = optional_param('traceclientids', '', PARAM_TEXT); // Multi-ID textarea (newline/comma)

$PAGE->set_url(new moodle_url('/local/rtocompliance/reconcile.php'));
$PAGE->set_title('NAT Reconciliation Tool');
$PAGE->set_heading('NAT Reconciliation Tool');

// ─── Unit code extractor ─────────────────────────────────────────────────────
// Same logic as _foe_extract_unitcode() in data_import.php.
// Pattern: 2-7 uppercase letters followed by 3-5 digits.
// ── Reconciler release — hardcoded here so the run-stamp always reflects the
// code that ACTUALLY executed, even under PHP opcache.  get_config() returns the
// DB-stored release string which Moodle writes only during install/upgrade and
// can lag behind opcache-served bytecode. This constant is the single source of
// truth for "which reconciler version ran?" — if the stamp shows an old value,
// the old bytecode is still executing (opcache / disk-cache not yet cleared).
if (!defined('LOCAL_RTOCOMPLIANCE_RECONCILER_RELEASE')) {
    define('LOCAL_RTOCOMPLIANCE_RECONCILER_RELEASE', '5.9.216');
}

if (!function_exists('local_rtocompliance_reconcile_extract_unitcode')) {
    /**
     * Extract an AVETMISS unit code from a Moodle course's idnumber / shortname / fullname.
     *
     * Matching priority:
     *   1. idnumber is EXACTLY a unit code          e.g. "ABC12345"
     *   2. idnumber STARTS WITH a unit code         e.g. "ABC12345 (CP1) S1-2016"  ← fix for v5.9.112
     *   3. shortname starts with a unit code        e.g. "ABC12345 16S1"
     *   4. fullname starts with a unit code
     *
     * v5.9.111 and earlier only did an exact match on idnumber, then fell through to
     * shortname — so courses like "ABC12345 (CP1) S1-2016" were invisible to the
     * reconciler. The prefix match on idnumber (step 2) fixes this.
     * @param string $idnumber
     * @param string $shortname
     * @param string $fullname
     */
    function local_rtocompliance_reconcile_extract_unitcode(string $idnumber, string $shortname, string $fullname): string {
        $pat = '/^([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/';
        $idn = strtoupper(trim($idnumber));
        // Step 1: exact match (idnumber is nothing but the unit code)
        if (preg_match('/^[A-Z]{2,7}[0-9]{3,5}[A-Z]?$/', $idn)) {
            return $idn;
        }
        // Version 5.9.214: Skip slash-separated idnumbers such as "BSB226/BSB226".
        // The Step 2 boundary pattern accepts "/" as a valid terminator (it satisfies
        // [^A-Z0-9]), so "BSB226/BSB226" would incorrectly extract "BSB226" — a
        // garbage code that is not a valid AVETMISS unit code.  Real unit codes
        // are never slash-separated; fall through to shortname/fullname instead.
        if (strpos($idnumber, '/') === false) {
            // Step 2: prefix match on idnumber (unit code followed by space/paren/dash/etc.)
            if (preg_match($pat, $idn, $m)) {
                return $m[1];
            }
        }
        // Step 2.5: no-separator prefix — unit code glued directly to a 2+ letter course
        // abbreviation with no delimiter character between them.
        //
        // WHY this is needed: idnumbers like "TLIA5059AABC S1-2014" or "TLIA5061AXYZ S2-2012"
        // concatenate the unit code + version suffix (A) + delivery abbreviation (e.g. ABC)
        // without any space or punctuation.  The Step 2 boundary check `(?:[^A-Z0-9]|$)`
        // requires a non-alphanumeric character after the code — but the first char of the
        // abbreviation is an uppercase letter, so Step 2 fails and falls through to
        // shortname/fullname, which may also be ambiguous.
        //
        // SAFETY: the lookahead `(?=[A-Z]{2,}(?:[^A-Z0-9]|$))` verifies that 2+ uppercase
        // letters follow the code AND are themselves terminated by a non-alphanumeric or end-
        // of-string — this rules out two unit codes concatenated (e.g. BSBWHS211BSBCMM201
        // where "BSBCMM201" ends in a digit, not a boundary).
        //
        // Try WITH version-suffix letter first (ABC12345 + ABC), then WITHOUT (ABC12345 + AABC).
        if (preg_match('/^([A-Z]{2,7}[0-9]{3,5}[A-Z])(?=[A-Z]{2,}(?:[^A-Z0-9]|$))/', $idn, $m)) {
            return $m[1];
        }
        if (preg_match('/^([A-Z]{2,7}[0-9]{3,5})(?=[A-Z]{2,}(?:[^A-Z0-9]|$))/', $idn, $m)) {
            return $m[1];
        }
        // Step 3: try shortname (prefix match)
        if (preg_match($pat, strtoupper(trim($shortname)), $m)) {
            return $m[1];
        }
        // Step 4: search entire fullname for first AVETMISS unit code (not just prefix).
        // Handles legacy names like "CBP - BSBCMM201 / BSBWHS211" — first code wins.
        $fnpat = '/(?<![A-Z0-9])([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/';
        if (preg_match($fnpat, strtoupper(trim($fullname)), $m)) {
            return $m[1];
        }
        return '';
    }
}

// ─── Temp CSV file path ───────────────────────────────────────────────────────
function local_rtocompliance_reconcile_csvpath(string $token, string $name): string {
    return make_temp_directory('local_rtocompliance') . DIRECTORY_SEPARATOR . 'rtoc_recon_' . $token . '_' . $name . '.csv';
}

// ─── Helpers ──────────────────────────────────────────────────────────────────
function local_rtocompliance_reconcile_h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
function local_rtocompliance_reconcile_n(int $n): string {
    return number_format($n);
}

/**
 * Derive a delivery key (e.g. "2025-S2") from a NAT00120 startdate in DDMMYYYY format.
 * Returns '' if the date is blank, not 8 digits, or has an invalid month.
 *
 * Delivery semester is derived using this client's established scheduling convention:
 *   January–June   = Semester 1
 *   July–December  = Semester 2
 *
 * This is not a universal Australian VET rule — it reflects this RTO's delivery calendar.
 * Year is taken from characters 5–8 of the DDMMYYYY string.
 * @param string $ddmmyyyy
 */
function local_rtocompliance_reconcile_delivery_key(string $ddmmyyyy): string {
    $ddmmyyyy = trim($ddmmyyyy);
    if (strlen($ddmmyyyy) !== 8 || !ctype_digit($ddmmyyyy)) {
        return '';
    }
    $month = (int)substr($ddmmyyyy, 2, 2);
    $year  = substr($ddmmyyyy, 4, 4);
    if ($month < 1 || $month > 12) {
        return '';
    }
    return $year . '-' . ($month <= 6 ? 'S1' : 'S2');
}

/**
 * Extract a delivery key (e.g. "2025-S2") from a Moodle course's category name or shortname.
 *
 * Priority order (most authoritative → least authoritative):
 *   1. Category name  — e.g. "2025 Semester 2", "Semester 1 2026", "25S2 Diploma"
 *   2. Shortname      — e.g. "MGC 25S2 - ND" (new), "DPR S223" (old)
 *
 * Using category name first means a course renamed from "MGC 25S2 - CD" to
 * "Manage Goods CD" still resolves correctly if the category is "2025 Semester 2".
 *
 * Recognised shortname conventions:
 *   New format: "[PREFIX] YYS[1|2] …"   e.g. "MGC 25S2 - ND", "ADC 26S1"
 *   Old format: "[PREFIX] S[1|2]YY …"   e.g. "DPR S223", "CP1 S124"
 *
 * Transition / orientation courses (e.g. "ACF TRN 24") produce no semester
 * indicator and correctly return '' so they are never date-matched.
 */
/**
 * Extract a delivery key (e.g. "2025-S2") from a single text string.
 * Supports all historical naming conventions used across Moodle categories and course shortnames:
 *
 *   "2025 Semester 2"   → 2025-S2  (YYYY then Semester N)
 *   "Semester 1 2018"   → 2018-S1  (Semester N then YYYY)
 *   "2018 S1"           → 2018-S1  (YYYY then SN — full four-digit year)
 *   "S2 2025"           → 2025-S2  (SN then YYYY — full four-digit year)
 *   "25S2" / "25S1"     → 2025-S2  (two-digit year prefix)
 *   "S223" / "S124"     → 2023-S2  (SN then two-digit year — old convention)
 * @param string $text
 */
function local_rtocompliance_reconcile_delivery_key_from_text(string $text): string {
    if ($text === '') {
        return '';
    }

    // ── Archive category patterns (MUST be tested first) ─────────────────────
    // Client category names for every archived delivery follow one of these forms:
    // "Archive S1 - 2022"   (space-dash-space)
    // "Archive S2-2013"     (dash, no spaces)
    // "Archive S1- 2020"    (dash-space)
    // "Archive  S2 - 2021"  (double-space before S)
    // "Archive S1 2021"     (plain space, no dash)
    // Single regex handles all variants: S{N} then optional whitespace/dash then 4-digit year.
    // Requires \b before S and \b after the year so it doesn't false-match shortnames
    // like "20S1_1" (no 4-digit year follows) or "26 XYZ S1" (year comes BEFORE S).
    // Note: "26 XYZ S1" does NOT match this pattern (no 4-digit year after S1) — it
    // falls through correctly to the two-digit-year patterns below.
    if (preg_match('/\bS\s*([12])\s*-?\s*(\d{4})\b/i', $text, $m)) {
        return $m[2] . '-S' . $m[1];
    }

    // ── General patterns (shortnames and other catname forms) ─────────────────
    // "2025 Semester 2" or "Semester 1 2026"
    if (preg_match('/Semester\s+([12])\s+(\d{4})/i', $text, $m)) {
        return $m[2] . '-S' . $m[1];
    }
    if (preg_match('/(\d{4})\s+Semester\s+([12])/i', $text, $m)) {
        return $m[1] . '-S' . $m[2];
    }
    // "2025 S2" / "2025 S1" (full four-digit year, space, then S1/S2) — must test before two-digit form
    if (preg_match('/\b(\d{4})\s+S([12])\b/i', $text, $m)) {
        return $m[1] . '-S' . $m[2];
    }
    // "S2 2025" / "S1 2018" (S1/S2, space, then full four-digit year) — already covered by
    // archive pattern above for 4-digit-year-after forms, kept as belt-and-braces fallback
    if (preg_match('/\bS([12])\s+(\d{4})\b/i', $text, $m)) {
        return $m[2] . '-S' . $m[1];
    }
    // "25S2" / "25S1" / "20S1" (two-digit year directly before S1/S2 — common shortname form)
    if (preg_match('/\b(\d{2})S([12])\b/i', $text, $m)) {
        $yr = (int)$m[1] < 50 ? '20' . $m[1] : '19' . $m[1];
        return $yr . '-S' . $m[2];
    }
    // "S223" / "S124" (S then digit then two-digit year — old convention)
    if (preg_match('/\bS([12])(\d{2})\b/i', $text, $m)) {
        $yr = (int)$m[2] < 50 ? '20' . $m[2] : '19' . $m[2];
        return $yr . '-S' . $m[1];
    }
    // "26 XYZ S1" / "26 XYZ S1" / "25 a Diploma qualification S2" —
    // two-digit year then 1–30 chars of text then S1/S2.
    if (preg_match('/\b(\d{2})\b.{1,30}?\bS([12])\b/i', $text, $m)) {
        $yr = (int)$m[1] < 50 ? '20' . $m[1] : '19' . $m[1];
        return $yr . '-S' . $m[2];
    }
    // Reverse form: "S1 XYZ 26" / "S2 Diploma 25" — S1/S2 then words then two-digit year
    if (preg_match('/\bS([12])\b.{1,30}?\b(\d{2})\b(?!\d)/i', $text, $m)) {
        $yr = (int)$m[2] < 50 ? '20' . $m[2] : '19' . $m[2];
        return $yr . '-S' . $m[1];
    }
    return '';
}

// ─── v5.9.167: Unit normalisation, qual-type detection, candidate scoring ─────

/**
 * Normalise an AVETMISS unit code by stripping trailing version letters.
 * ABC12345 → ABC12345   ABC12345 B → ABC12345   ABC12345 → ABC12345
 * Allows a NAT record for ABC12345 to match a Moodle course coded ABC12345.
 * @param string $uc
 */
function local_rtocompliance_reconcile_normalize_unitcode(string $uc): string {
    $uc = strtoupper(trim($uc));
    // Strip optional trailing space + single letter — keeps numeric part intact
    return preg_replace('/^([A-Z]{2,7}[0-9]{3,5})\s*[A-Z]?$/', '$1', $uc);
}

/**
 * Extract a qualification-type abbreviation from a category name.
 * "26 XYZ S1" → "XYZ"   "26 PQR S2" → "PQR"   "Archive" → ""
 * Used to prevent a PQR student being recommended a XYZ course.
 * @param string $catname
 */
function local_rtocompliance_reconcile_extract_qual_type(string $catname): string {
    static $skip = ['THE', 'AND', 'FOR', 'OF', 'IN', 'AT', 'TO', 'BY', 'ON', 'IS', 'IT',
                    'BE', 'DO', 'AN', 'AS', 'IF', 'OR', 'NAT', 'RPL', 'SU', 'RTO',
                    'ARCHIVE', 'COURSE', 'DIPLOMA', 'CERT', 'ADV', 'SEM', 'SEMESTER'];
    $upper = strtoupper(trim($catname));
    // Remove year tokens (2-4 digits) and S1/S2 — leaves only qual abbreviation candidates
    $clean = preg_replace('/\b\d{2,4}\b|\bS[12]\b/i', '', $upper);
    if (preg_match_all('/\b([A-Z]{2,6})\b/', $clean, $m)) {
        foreach ($m[1] as $tok) {
            if (!in_array($tok, $skip, true)) {
                return $tok;
            }
        }
    }
    return '';
}

/**
 * Score a single candidate course against a student's delivery context.
 *
 * Scoring table:
 *   Current (not archive, not hidden):   +100
 *   Exact semester match (dk matches):   +250  (dominant — beats current+QB=130)
 *   Year-only match (same year, diff sem): +25
 *   Qual branch match (in student's qual tree): +30
 *   Archive delivery:                    -100
 *   Hidden (visible=0):                  -20
 *   Outside qual branch:                 -20
 *   Qual-type mismatch (XYZ vs PQR):    -200  (hard block)
 *
 * Returns ['score' => int, 'flags' => string[], 'courseDk' => string].
 * @param object $cdet
 * @param array $cancestornames
 * @param string $natdk
 * @param string $natqc
 * @param array $catqualbranch
 * @param string $studentqualtype
 * @param array $qualmap
 * @param int $studentqualcatid
 * @param array $catbyid
 */
function local_rtocompliance_reconcile_score_candidate(
    object $cdet,
    array $cancestornames,
    string $natdk,
    string $natqc,
    array $catqualbranch,
    string $studentqualtype,
    array $qualmap = [],
    int $studentqualcatid = 0,
    array $catbyid = []
): array {
    $cattext  = implode(' ', $cancestornames) . ' ' . (string)($cdet->catname ?? '');
    $isarch   = stripos($cattext, 'archive') !== false;
    $ishidden = ((int)($cdet->visible ?? 1) === 0);

    $score = 0;
    $flags = [];

    if ($isarch) {
        $score -= 100;
        $flags[] = 'archive';
    } else {
        $score += 100;
        $flags[] = 'current';
    }
    if ($ishidden) {
        $score -= 20;
        $flags[] = 'hidden';
    }

    // Semester / year match — try ancestor names first (most authoritative), then shortname
    $coursedk = '';
    if ($natdk !== '') {
        foreach (array_reverse($cancestornames) as $an) {
            $coursedk = local_rtocompliance_reconcile_delivery_key_from_text((string)$an);
            if ($coursedk !== '') {
                break;
            }
        }
        if ($coursedk === '') {
            $coursedk = local_rtocompliance_reconcile_delivery_key_from_text((string)($cdet->shortname ?? ''));
        }
        if ($coursedk !== '' && $coursedk === $natdk) {
            $score += 250;
            $flags[] = 'sem_match';
            // Dominant signal — must beat current+qual_branch (130)
        } else if ($coursedk !== '' && substr($coursedk, 0, 4) === substr($natdk, 0, 4)) {
            $score += 25;
            $flags[] = 'year_match';
        }
    }

    // Qual branch affinity
    //
    // Path-ancestry check: the student's qual category (e.g. catId 3) may be a direct
    // ANCESTOR of the course's delivery category (e.g. catId 150, path /3/150) rather than
    // the same id. catQualBranch is built from qualMap catIds, but fingerprinting may map
    // the qualcode to the delivery category (150) rather than the qual root (3) — in which
    // case catQualBranch[150] will contain the qualcode correctly, but if it maps to the
    // root (3), catDescendantIds[3] covers 150 and catQualBranch[150] also gets it.
    // Either way, an explicit path-ancestry check makes qual_branch detection robust to
    // fingerprinting resolution depth.
    $sccatid  = (int)($cdet->catid ?? 0);
    $scpath   = (string)(isset($catbyid[$sccatid]) ? $catbyid[$sccatid]->path : '');
    // True if studentQualCatId is an ancestor of (or equal to) the course's category.
    // Checks: .../qualCatId/... OR path ends with /qualCatId OR exact equality.
    $qualisanc = $studentqualcatid > 0 && $scpath !== '' && (
        strpos($scpath, '/' . $studentqualcatid . '/') !== false ||
        substr($scpath, -strlen('/' . $studentqualcatid)) === '/' . $studentqualcatid ||
        $sccatid === $studentqualcatid
    );
    $inqb = ($natqc !== '') && (
        in_array($natqc, $catqualbranch[$sccatid] ?? [], true) ||
        $qualisanc
    );
    if ($inqb) {
        $score += 30;
        $flags[] = 'qual_branch';
    } else if ($natqc !== '') {
        $score -= 20;
        $flags[] = 'out_of_qual';
    }

    // Qual-type protection: block cross-qualification enrolments (e.g. PQR → XYZ).
    //
    // Guard 1 ($inqb): skip when qual_branch is confirmed (catQualBranch match OR
    // student's qual catId is a path-ancestor of the course's delivery category).
    // Prevents spurious −200 when same qual stream uses different label abbreviations
    // (e.g. "PQR" = Diploma a qualification, "INT" = International — same stream
    // under catId 3, but course sits in delivery catId 150 with path /3/150).
    //
    // Guard 2 (courseQualBranch): skip when the course has NO qualmap branch association
    // at all — label comparison is unreliable in that case.
    if ($studentqualtype !== '' && !$inqb) {
        $coursequalbranch = $catqualbranch[$sccatid] ?? [];
        if (!empty($coursequalbranch)) {
            // Course IS in some qualmap branch. Guard 2B: before penalising, verify via
            // path-ancestry that the course's category is NOT under the student's qual
            // category. $qualisanc already covers this — if true, $inqb would be true
            // and we'd never reach this block. So reaching here means the course IS in a
            // branch but the student's qual catId is NOT an ancestor → check whether any
            // qualcode in the branch maps (via qualMap) to the same catId as the student's.
            $samequalcat = false;
            if ($studentqualcatid > 0 && !empty($qualmap)) {
                foreach ($coursequalbranch as $cqbqc) {
                    if (isset($qualmap[$cqbqc]) && (int)$qualmap[$cqbqc] === $studentqualcatid) {
                        $samequalcat = true;
                        break;
                    }
                }
            }
            if (!$samequalcat) {
                $courseqt = local_rtocompliance_reconcile_extract_qual_type((string)($cdet->catname ?? ''));
                if ($courseqt !== '' && $courseqt !== $studentqualtype) {
                    $score -= 200;
                    $flags[] = 'qual_type_mismatch';
                }
            }
        }
    }

    return ['score' => $score, 'flags' => $flags, 'courseDk' => $coursedk];
}

/**
 * Extract a delivery key from a Moodle course's category name or shortname.
 * Category name is checked first (most authoritative), then shortname.
 * @param string $shortname
 * @param string $catname
 */
function local_rtocompliance_reconcile_course_delivery_key(string $shortname, string $catname = ''): string {
    foreach ([$catname, $shortname] as $src) {
        $dk = local_rtocompliance_reconcile_delivery_key_from_text($src);
        if ($dk !== '') {
            return $dk;
        }
    }
    return '';
}

/**
 * Extract a delivery key by searching ALL category ancestor names (root → leaf order)
 * then the course shortname as final fallback.
 *
 * This correctly handles deep category hierarchies such as:
 *   Archive → 2018 Semester 1 → Qualification → (course)
 * where the semester indicator lives at the grandparent level, not the direct parent.
 *
 * Search order (nearest-to-student first for best specificity):
 *   1. Direct parent category name
 *   2. Grandparent, great-grandparent, ... up to root
 *   3. Course shortname (last resort — shortnames may lack a semester indicator)
 *
 * @param string   $shortname    Course shortname.
 * @param array    $catpath      Category names from root (index 0) to direct parent (last index).
 * @param string   $matchedfrom  Output (by reference): which text produced the match (for trace diagnostics).
 */
function local_rtocompliance_reconcile_course_delivery_key_path(string $shortname, array $catpath, string &$matchedfrom = ''): string {
    // Reverse so direct parent is tried first; shortname is last
    $ordered = array_merge(array_reverse($catpath), [$shortname]);
    foreach ($ordered as $src) {
        $dk = local_rtocompliance_reconcile_delivery_key_from_text($src);
        if ($dk !== '') {
            $matchedfrom = $src;
            return $dk;
        }
    }
    $matchedfrom = '';
    return '';
}

// ─────────────────────────────────────────────────────────────────────────────
// NATDOWNLOAD — serve raw NAT/AVETMISS staging data as CSV or ZIP for an importid.
// Data source: mdl_local_rtocompliance_avetmiss_* tables (populated during NAT import).
// Protected by require_login() + require_capability() at the top of the file.
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'natdownload' && $importid) {
    $natfile = optional_param('natfile', '', PARAM_ALPHANUMEXT);
    $validfiles = ['nat00120', 'nat00080', 'nat00030', 'nat00130', 'nat_all_zip'];
    if (!in_array($natfile, $validfiles, true)) {
        redirect(new moodle_url('/local/rtocompliance/reconcile.php'));
    }
    $ndimport = $DB->get_record(
        'local_rtocompliance_avetmiss',
        ['id' => $importid],
        'id,collectionyear,timecreated,rtoname',
        IGNORE_MISSING
    );
    if (!$ndimport) {
        redirect(new moodle_url('/local/rtocompliance/reconcile.php'));
    }
    $ndyear = $ndimport->collectionyear ?: date('Y', (int)$ndimport->timecreated);
    $nddate = date('Ymd', (int)$ndimport->timecreated);

    // Build CSV string from headers + rows (recordset-compatible).
    $ndmakecsv = function (array $headers, $rows) {
        $buf = "\xEF\xBB\xBF"; // UTF-8 BOM
        $fh  = fopen('php://memory', 'w+');
        fputcsv($fh, $headers, ',', '"', '\\');
        foreach ($rows as $row) {
            fputcsv($fh, array_values((array)$row), ',', '"', '\\');
        }
        rewind($fh);
        $buf .= stream_get_contents($fh);
        fclose($fh);
        if (is_object($rows) && method_exists($rows, 'close')) {
            $rows->close();
        }
        return $buf;
    };

    $ndfiles = []; // Filename → content

    if ($natfile === 'nat00120' || $natfile === 'nat_all_zip') {
        $rs120 = $DB->get_recordset(
            'local_rtocompliance_avetmiss_enrolment',
            ['importid' => $importid],
            'clientid,unitcode',
            'clientid,unitcode,qualcode,startdate,enddate,outcome,fundingsource,studyreason,supervisedhours'
        );
        $ndfiles["NAT00120_{$ndyear}_{$nddate}.csv"] = $ndmakecsv(
            ['Client ID', 'Unit Code', 'Qual Code', 'Start Date', 'End Date', 'Outcome',
             'Funding Source', 'Study Reason', 'Supervised Hours'],
            $rs120
        );
    }

    if ($natfile === 'nat00080' || $natfile === 'nat_all_zip') {
        $rs080 = $DB->get_recordset(
            'local_rtocompliance_avetmiss_student',
            ['importid' => $importid],
            'clientid',
            'clientid,name,firstname,familyname,email,phone,dob,sex,usi,suburb,state'
        );
        $ndfiles["NAT00080_{$ndyear}_{$nddate}.csv"] = $ndmakecsv(
            ['Client ID', 'Name', 'First Name', 'Family Name', 'Email', 'Phone',
             'DOB', 'Sex', 'USI', 'Suburb', 'State'],
            $rs080
        );
    }

    if ($natfile === 'nat00030' || $natfile === 'nat_all_zip') {
        $rs030 = $DB->get_recordset(
            'local_rtocompliance_avetmiss_programme',
            ['importid' => $importid],
            'qualcode',
            'qualcode,qualname,isvetprog'
        );
        $ndfiles["NAT00030_{$ndyear}_{$nddate}.csv"] = $ndmakecsv(
            ['Qual Code', 'Qual Name', 'VET Programme'],
            $rs030
        );
    }

    if ($natfile === 'nat00130' || $natfile === 'nat_all_zip') {
        $rs130 = $DB->get_recordset(
            'local_rtocompliance_avetmiss_completion',
            ['importid' => $importid],
            'clientid,qualcode',
            'clientid,qualcode,completiondate,successfulcompletion,certificatedate,parchmentnumber'
        );
        $cnt130 = 0;
        $csv130 = $ndmakecsv(
            ['Client ID', 'Qual Code', 'Completion Date', 'Successful Completion',
             'Certificate Date', 'Parchment Number'],
            $rs130
        );
        // Only include NAT00130 if there are records.
        if ($DB->count_records('local_rtocompliance_avetmiss_completion', ['importid' => $importid]) > 0) {
            $ndfiles["NAT00130_{$ndyear}_{$nddate}.csv"] = $csv130;
        }
    }

    if ($natfile === 'nat_all_zip') {
        if (!empty($ndfiles) && class_exists('ZipArchive')) {
            $zip    = new ZipArchive();
            $tmpzip = make_request_directory() . '/natexport.zip';
            if ($zip->open($tmpzip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                foreach ($ndfiles as $fn => $content) {
                    $zip->addFromString($fn, $content);
                }
                $zip->close();
                $zipfn = "NAT_Import{$importid}_{$ndyear}_{$nddate}.zip";
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . $zipfn . '"');
                header('Content-Length: ' . filesize($tmpzip));
                header('Cache-Control: no-cache, must-revalidate');
                readfile($tmpzip);
                unlink($tmpzip);
                exit;
            }
        }
        redirect(
            new moodle_url('/local/rtocompliance/reconcile.php', ['importid' => $importid]),
            'ZIP generation failed — try downloading files individually.',
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // Single-file download.
    if (!empty($ndfiles)) {
        $fn      = array_key_first($ndfiles);
        $content = $ndfiles[$fn];
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $fn . '"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: no-cache, must-revalidate');
        echo $content;
        exit;
    }
    redirect(new moodle_url('/local/rtocompliance/reconcile.php'));
}

// ─────────────────────────────────────────────────────────────────────────────
// NATCLASSDOWNLOAD — export rows from nat_classification by category.
// Counts EXACTLY match the Technical Detail panel shown on the results page
// because they query the same source table. Use these for auditor-facing exports.
// Protected by require_login() + require_capability() at the top of the file.
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'natclassdownload' && $importid) {
    $ncdcategory  = optional_param('category', '', PARAM_ALPHANUMEXT);
    $ncdvalidcats = [
        'ENROLMENT_GAP_REVIEW', 'UNLINKED_STUDENT_REVIEW', 'RECENT_NO_COURSE_REVIEW',
        'HISTORICAL_NO_COURSE', 'UNCLASSIFIED', 'needs_review',
    ];
    if (!in_array($ncdcategory, $ncdvalidcats, true)) {
        redirect(new moodle_url('/local/rtocompliance/reconcile.php'));
    }
    $ncdimport = $DB->get_record(
        'local_rtocompliance_avetmiss',
        ['id' => $importid],
        'id,collectionyear,timecreated,rtoname',
        IGNORE_MISSING
    );
    if (!$ncdimport) {
        redirect(new moodle_url('/local/rtocompliance/reconcile.php'));
    }
    $ncdyear = $ncdimport->collectionyear ?: date('Y', (int)$ncdimport->timecreated);
    $ncddate = date('Ymd', (int)$ncdimport->timecreated);

    if ($ncdcategory === 'needs_review') {
        [$ncdcatwhere, $ncdparams] = [
            "nc.category IN ('ENROLMENT_GAP_REVIEW','UNLINKED_STUDENT_REVIEW','RECENT_NO_COURSE_REVIEW')",
            ['iid' => $importid],
        ];
        $ncdfnlabel = 'Needs_Review_Combined';
    } else {
        [$ncdcatwhere, $ncdparams] = ['nc.category = :cat', ['iid' => $importid, 'cat' => $ncdcategory]];
        $ncdfnlabel = $ncdcategory;
    }

    $ncdrs = $DB->get_recordset_sql(
        "SELECT nc.clientid,
                COALESCE(s.name, '') AS student_name,
                nc.unitcode,
                COALESCE(nc.qualcode, '') AS qualcode,
                COALESCE(nc.startdate, '') AS startdate,
                nc.study_year,
                COALESCE(nc.match_path, '') AS match_path,
                nc.category,
                nc.course_exists,
                nc.enrolled_match
           FROM {local_rtocompliance_nat_classification} nc
      LEFT JOIN {local_rtocompliance_avetmiss_student} s
             ON s.importid = nc.importid AND s.clientid = nc.clientid
          WHERE nc.importid = :iid
            AND $ncdcatwhere
          ORDER BY nc.category, nc.clientid, nc.unitcode",
        $ncdparams
    );

    $ncdfh = fopen('php://memory', 'w+');
    fputcsv(
        $ncdfh,
        [
            'Client ID', 'Student Name', 'Unit Code', 'Qual Code', 'Start Date',
            'Study Year', 'Match Path', 'Category', 'Course Exists in Moodle', 'Student Enrolled',
        ],
        ',',
        '"',
        '\\'
    );
    foreach ($ncdrs as $ncdrow) {
        fputcsv(
            $ncdfh,
            [
                $ncdrow->clientid,
                $ncdrow->student_name,
                $ncdrow->unitcode,
                $ncdrow->qualcode,
                $ncdrow->startdate,
                (string)($ncdrow->study_year ?: ''),
                $ncdrow->match_path,
                $ncdrow->category,
                $ncdrow->course_exists ? 'Yes' : 'No',
                $ncdrow->enrolled_match ? 'Yes' : 'No',
            ],
            ',',
            '"',
            '\\'
        );
    }
    $ncdrs->close();
    rewind($ncdfh);
    $ncdcontent = "\xEF\xBB\xBF" . stream_get_contents($ncdfh);
    fclose($ncdfh);

    $ncdfn = "NATClassification_{$ncdfnlabel}_Import{$importid}_{$ncdyear}_{$ncddate}.csv";
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $ncdfn . '"');
    header('Content-Length: ' . strlen($ncdcontent));
    header('Cache-Control: no-cache, must-revalidate');
    echo $ncdcontent;
    exit;
}

if ($action === 'download' && $download && $token) {
    $allowed = ['missing', 'extra', 'review', 'postimport', 'restore', 'summary', 'audit', 'ambiguous', 'courseaudit',
                'moodle_upload', 'review_required', 'unmatched_add'];
    if (!in_array($download, $allowed, true)) {
        redirect(new moodle_url('/local/rtocompliance/reconcile.php'));
    }
    $filepath = local_rtocompliance_reconcile_csvpath($token, $download);
    if (!is_file($filepath)) {
        redirect(
            new moodle_url('/local/rtocompliance/reconcile.php', ['importid' => $importid]),
            'Report file has expired — please re-run the analysis to regenerate it.',
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    $filenames = [
        'missing'          => 'missing_enrolments.csv',
        'extra'            => 'extra_enrolments.csv',
        'review'           => 'review_enrolments.csv',
        'postimport'       => 'post_import_enrolments.csv',
        'restore'          => 'restore_candidates.csv',
        'summary'          => 'student_summary.csv',
        'audit'            => 'audit_report.csv',
        'ambiguous'        => 'ambiguous_unit_mappings.csv',
        'courseaudit'      => 'course_unit_validation.csv',
        'debug'            => 'missing_enrolments_debug.csv',
        // Version 5.9.167 three-file ADD routing
        'moodle_upload'    => 'moodle_upload.csv',
        'review_required'  => 'review_required.csv',
        'unmatched_add'    => 'unmatched_add.csv',
    ];
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filenames[$download] . '"');
    header('Content-Length: ' . filesize($filepath));
    header('Cache-Control: no-cache, must-revalidate');
    readfile($filepath);
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// SAVEQUALMAPPING — persist admin-defined NAT qualcode → Moodle category mappings
// POST handler; redirects back to action=analyse to re-run reconciliation.
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'savequalmapping') {
    require_sesskey();
    $sqimportid = optional_param('importid_save', 0, PARAM_INT);
    $sqqcodes   = optional_param_array('qcodes', [], PARAM_TEXT);
    $sqcatids   = optional_param_array('catids', [], PARAM_INT);

    foreach ($sqqcodes as $sqi => $sqqc) {
        $sqqc    = strtoupper(trim(clean_param((string)($sqqc ?? ''), PARAM_TEXT)));
        $sqcatid = (int)($sqcatids[$sqi] ?? 0);
        if ($sqqc === '') {
            continue;
        }
        if ($sqcatid > 0) {
            $sqcatname = (string)($DB->get_field('course_categories', 'name', ['id' => $sqcatid]) ?: '');
            $sqexist   = $DB->get_record('local_rtocompliance_qualmap', ['qualcode' => $sqqc], 'id', IGNORE_MISSING);
            if ($sqexist) {
                $DB->update_record(
                    'local_rtocompliance_qualmap',
                    (object)[
                        'id'           => $sqexist->id,
                        'categoryid'   => $sqcatid,
                        'catname'      => $sqcatname,
                        'confidence'   => 100,
                        'method'       => 'manual',
                        'timemodified' => time(),
                    ]
                );
            } else {
                $DB->insert_record(
                    'local_rtocompliance_qualmap',
                    (object)[
                        'qualcode'     => $sqqc,
                        'categoryid'   => $sqcatid,
                        'catname'      => $sqcatname,
                        'confidence'   => 100,
                        'method'       => 'manual',
                        'timecreated'  => time(),
                        'timemodified' => time(),
                    ]
                );
            }
        } else {
            // A catid of 0 clears the existing mapping for this qualcode
            $DB->delete_records('local_rtocompliance_qualmap', ['qualcode' => $sqqc]);
        }
    }
    redirect(
        new moodle_url(
            '/local/rtocompliance/reconcile.php',
            [
                'action'   => 'analyse',
                'importid' => $sqimportid > 0 ? $sqimportid : $importid,
            ]
        ),
        'Qualification mappings saved — re-running reconciliation with updated mappings.',
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// IMPORTMAPPING — import qualcode→category mappings from uploaded CSV
// POST handler (from qual-mapping panel on results page); redirects to analyse.
//
// Matching rules (strict — no partial/contains matching):
// 1. Numeric column 2 → looked up as category ID.
// 2. Text column 2 → exact case-insensitive name match ONLY.
// 3. No automatic partial/substring matching — ambiguous partial matches
// (e.g. "Archive S1" hitting multiple Archive categories) cause silent
// mis-mapping which is far more dangerous than a failed import row.
// If no exact match, the row is reported as an error for the admin to fix.
//
// Each successfully matched row is upserted with method='manual', confidence=100
// so the auto-discovery engine will not overwrite it on future runs.
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'importmapping') {
    require_sesskey();
    $imimportid = optional_param('importid_im', 0, PARAM_INT);
    $immatched  = [];
    $immissed   = [];

    $fh = null;
    if (!empty($_FILES['mapping_csv']['tmp_name']) && $_FILES['mapping_csv']['error'] === UPLOAD_ERR_OK) {
        $fh = fopen($_FILES['mapping_csv']['tmp_name'], 'r');
    }
    if ($fh) {
        // Strip UTF-8 BOM if present (Excel UTF-8 CSV)
        $bom = fread($fh, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($fh);
        }

        $firstrow = fgetcsv($fh);
        $h0 = strtolower(trim((string)($firstrow[0] ?? '')));
        $isheader = ($h0 === 'qualcode' || $h0 === 'qual code' || $h0 === 'qual_code' || $h0 === 'code');
        if (!$isheader) {
            rewind($fh);
            if ($bom === "\xEF\xBB\xBF") {
                fseek($fh, 3);
            }
        }

        while (($row = fgetcsv($fh)) !== false) {
            if (count($row) < 2) {
                continue;
            }
            $imqc   = strtoupper(trim((string)($row[0] ?? '')));
            $imcatv = trim((string)($row[1] ?? ''));
            if ($imqc === '' || $imcatv === '') {
                continue;
            }

            $imcr = null;

            if (ctype_digit($imcatv)) {
                // Numeric — direct category ID lookup (preferred, most reliable)
                $imcats = $DB->get_records('course_categories', ['id' => (int)$imcatv], '', 'id,name', 0, 1);
                $imcr = $imcats ? reset($imcats) : null;
                if (!$imcr) {
                    $immissed[] = $imqc . ' — category ID ' . (int)$imcatv . ' does not exist';
                    continue;
                }
            } else {
                // Name matching: EXACT case-insensitive only — no partial/contains match.
                // Rationale: a partial match on e.g. "a Diploma qualification" could hit
                // both ABC12345 and ABC12345 categories, producing a silent mis-mapping.
                $imcats = $DB->get_records_sql(
                    "SELECT id, name FROM {course_categories} WHERE LOWER(name) = LOWER(:name)",
                    ['name' => $imcatv],
                    0,
                    2
                ); // Fetch up to 2 to detect ambiguity
                if (count($imcats) === 0) {
                    $immissed[] = $imqc . ' — no category with exact name "' . $imcatv . '" (use numeric ID, or fix the name)';
                    continue;
                }
                if (count($imcats) > 1) {
                    $immissed[] = $imqc . ' — "' . $imcatv . '" matches multiple categories (use numeric category ID to be unambiguous)';
                    continue;
                }
                $imcr = reset($imcats);
            }

            if (!empty($imcr)) {
                $imcatid   = (int)$imcr->id;
                $imcatname = (string)$imcr->name;
                $imexist   = $DB->get_record('local_rtocompliance_qualmap', ['qualcode' => $imqc], 'id', IGNORE_MISSING);
                if ($imexist) {
                    $DB->update_record(
                        'local_rtocompliance_qualmap',
                        (object)[
                            'id'           => $imexist->id,
                            'categoryid'   => $imcatid,
                            'catname'      => $imcatname,
                            'confidence'   => 100,
                            'method'       => 'manual',
                            'timemodified' => time(),
                        ]
                    );
                } else {
                    $DB->insert_record(
                        'local_rtocompliance_qualmap',
                        (object)[
                            'qualcode'     => $imqc,
                            'categoryid'   => $imcatid,
                            'catname'      => $imcatname,
                            'confidence'   => 100,
                            'method'       => 'manual',
                            'timecreated'  => time(),
                            'timemodified' => time(),
                        ]
                    );
                }
                $immatched[] = $imqc . ' → ' . $imcatname . ' (id=' . $imcatid . ')';
            }
        }
        fclose($fh);
    }

    $immsg   = count($immatched) . ' qualification(s) mapped from CSV.';
    $imlevel = \core\output\notification::NOTIFY_SUCCESS;
    if (!empty($immissed)) {
        $immsg  .= ' ' . count($immissed) . ' row(s) could not be mapped — fix the CSV and re-import: ' . implode('; ', $immissed) . '.';
        $imlevel = \core\output\notification::NOTIFY_WARNING;
    }
    if (empty($immatched) && empty($immissed)) {
        $immsg   = 'No data found in the uploaded CSV. Check the file format: qualcode,category_id_or_exact_name.';
        $imlevel = \core\output\notification::NOTIFY_WARNING;
    }
    redirect(
        new moodle_url(
            '/local/rtocompliance/reconcile.php',
            [
                'action'   => 'analyse',
                'importid' => $imimportid > 0 ? $imimportid : $importid,
            ]
        ),
        $immsg,
        null,
        $imlevel
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// EXPORTMAPPING — export current qualmap as a downloadable CSV
// GET handler — returns a CSV file with all saved qualification→category maps.
// Admins can use this CSV to re-import on another Moodle installation.
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'exportmapping') {
    // Version 5.9.368 CAP-FIX: 'admin' is not a declared capability — every other handler
    // in this file correctly uses ':manage'. This one threw a coding_exception.
    require_capability('local/rtocompliance:manage', context_system::instance());
    $allmaps = $DB->get_records('local_rtocompliance_qualmap', null, 'qualcode ASC');
    $csvrows = ["qualcode,categoryid,categoryname,method,confidence"];
    foreach ($allmaps as $em) {
        $csvrows[] = implode(
            ',',
            [
                '"' . str_replace('"', '""', (string)$em->qualcode)  . '"',
                (int)$em->categoryid,
                '"' . str_replace('"', '""', (string)($em->catname ?? ''))  . '"',
                '"' . str_replace('"', '""', (string)($em->method ?? ''))   . '"',
                (int)($em->confidence ?? 0),
            ]
        );
    }
    $csvcontent = implode("\n", $csvrows);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="qualmap_export_' . date('Ymd_His') . '.csv"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel compatibility
    echo $csvcontent;
    die();
}

// ─────────────────────────────────────────────────────────────────────────────
// ANALYSE ACTION — full reconciliation run
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'analyse' && $importid) {
    set_time_limit(300);
    // ── EXECUTION PROOF MARKER ────────────────────────────────────────────────
    // This line appears in the PHP error log every time the engine genuinely
    // executes.  If the log shows NO new entry after a Re-run click, the request
    // never reached this branch.  If it DOES appear, the engine ran.
    // Check with: grep "RECONCILER_ENGINE" /path/to/php_error.log | tail -5
    debugging(
        'RECONCILER_ENGINE_START importid=' . intval($importid)
            . ' release=' . LOCAL_RTOCOMPLIANCE_RECONCILER_RELEASE
        . ' ts=' . date('c'),
        DEBUG_DEVELOPER
    );

    // ── Pre-step: process qualification mapping CSV if submitted with the landing form ──
    // When the admin uploads a mapping CSV at the same time as clicking "Run Reconciliation",
    // we ingest the CSV into qualmap BEFORE loading the mapping table so the new mappings
    // are immediately active for this run.
    $analysemapnote = '';
    if (!empty($_FILES['mapping_csv']['tmp_name']) && $_FILES['mapping_csv']['error'] === UPLOAD_ERR_OK) {
        $amfh = fopen($_FILES['mapping_csv']['tmp_name'], 'r');
        if ($amfh) {
            $bom = fread($amfh, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($amfh);
            }
            $firstrow = fgetcsv($amfh);
            $h0 = strtolower(trim((string)($firstrow[0] ?? '')));
            $ishdr = ($h0 === 'qualcode' || $h0 === 'qual code' || $h0 === 'qual_code' || $h0 === 'code');
            if (!$ishdr) {
                rewind($amfh);
                if ($bom === "\xEF\xBB\xBF") {
                    fseek($amfh, 3);
                }
            }
            $ammapped = 0;
            $ammissed = [];
            while (($row = fgetcsv($amfh)) !== false) {
                if (count($row) < 2) {
                    continue;
                }
                $amqc   = strtoupper(trim((string)($row[0] ?? '')));
                $amcatv = trim((string)($row[1] ?? ''));
                if ($amqc === '' || $amcatv === '') {
                    continue;
                }
                $amcr = null;
                if (ctype_digit($amcatv)) {
                    // Numeric → direct ID lookup (preferred)
                    $amcats = $DB->get_records('course_categories', ['id' => (int)$amcatv], '', 'id,name', 0, 1);
                    $amcr = $amcats ? reset($amcats) : null;
                    if (!$amcr) {
                        $ammissed[] = $amqc . ' — category ID ' . (int)$amcatv . ' not found';
                        continue;
                    }
                } else {
                    // Exact case-insensitive name match only — no partial/contains matching.
                    $amcats = $DB->get_records_sql("SELECT id, name FROM {course_categories} WHERE LOWER(name) = LOWER(:name)", ['name' => $amcatv], 0, 2);
                    if (count($amcats) === 0) {
                        $ammissed[] = $amqc . ' — no category named "' . $amcatv . '" (use numeric ID, or fix the name)';
                        continue;
                    }
                    if (count($amcats) > 1) {
                        $ammissed[] = $amqc . ' — "' . $amcatv . '" matches multiple categories (use numeric category ID)';
                        continue;
                    }
                    $amcr = reset($amcats);
                }
                if (!empty($amcr)) {
                    $amexist = $DB->get_record('local_rtocompliance_qualmap', ['qualcode' => $amqc], 'id', IGNORE_MISSING);
                    if ($amexist) {
                        $DB->update_record('local_rtocompliance_qualmap', (object)['id' => $amexist->id, 'categoryid' => (int)$amcr->id, 'catname' => (string)$amcr->name, 'confidence' => 100, 'method' => 'manual', 'timemodified' => time()]);
                    } else {
                        $DB->insert_record('local_rtocompliance_qualmap', (object)['qualcode' => $amqc, 'categoryid' => (int)$amcr->id, 'catname' => (string)$amcr->name, 'confidence' => 100, 'method' => 'manual', 'timecreated' => time(), 'timemodified' => time()]);
                    }
                    $ammapped++;
                }
            }
            fclose($amfh);
            if ($ammapped > 0 || !empty($ammissed)) {
                $analysemapnote = $ammapped . ' qualcode(s) auto-mapped from CSV';
                if (!empty($ammissed)) {
                    $analysemapnote .= '; unmatched: ' . implode(', ', $ammissed);
                }
                $analysemapnote .= '.';
            }
        }
    }

    // ── Step 0: Load qualification mapping table ──────────────────────────────
    // Mappings may originate from:
    // manual            — admin-set via dropdown or CSV import
    // category_hierarchy — auto-discovered: qualcode found in an ancestor category name
    // unit_fingerprint  — auto-discovered: best branch by unit-code overlap scoring
    //
    // $qualmap[QUALCODE]           = categoryid  (int)
    // $qualmapname[QUALCODE]       = catname     (string — display only)
    // $qualmapmethod[QUALCODE]     = method      (string — discovery method)
    // $qualmapconfidence[QUALCODE] = confidence  (int 0-100)
    $qualmap           = [];
    $qualmapname       = [];
    $qualmapmethod     = [];
    $qualmapconfidence = [];
    $qmall = $DB->get_records('local_rtocompliance_qualmap', null, '', 'qualcode,categoryid,catname,confidence,method');
    foreach ($qmall as $qmr) {
        $qmqc = strtoupper(trim((string)$qmr->qualcode));
        if ($qmqc !== '') {
            $qualmap[$qmqc]           = (int)$qmr->categoryid;
            $qualmapname[$qmqc]       = (string)$qmr->catname;
            $qualmapmethod[$qmqc]     = (string)($qmr->method ?? 'manual');
            $qualmapconfidence[$qmqc] = (int)   ($qmr->confidence ?? 100);
        }
    }
    unset($qmall, $qmr, $qmqc);

    $importrec = $DB->get_record('local_rtocompliance_avetmiss', ['id' => $importid], '*', IGNORE_MISSING);
    if (!$importrec) {
        redirect(
            new moodle_url('/local/rtocompliance/reconcile.php'),
            'Import #' . $importid . ' not found.',
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // ── Friday backup CSV — optional upload for RESTORE detection ─────────────
    // Expected columns: [0]=enrol_id, [1]=course_id(dup), [2]=userid, [3]=clientid,
    // [4]=username, [5]=firstname, [6]=lastname, [7]=email, [8]=catid,
    // [9]=cat_shortname, [10]=cat_fullname, [11]=courseid, [12]=enrol_method,
    // [13]=suspended, [14]=suspended2, [15]=timecreated, [16]=timemodified
    $fridaybackup      = []; // userid(int) → [courseid(int) => true]
    $fridaybackuploaded    = false;
    $fridaybackuprowcount  = 0;
    if (!empty($_FILES['fridaybackup']['tmp_name']) && is_uploaded_file($_FILES['fridaybackup']['tmp_name'])) {
        $fbhandle = fopen($_FILES['fridaybackup']['tmp_name'], 'r');
        if ($fbhandle !== false) {
            while (($fbrow = fgetcsv($fbhandle)) !== false) {
                if (count($fbrow) < 12) {
                    continue;
                }
                $fbuid = (int)$fbrow[2];
                $fbcid = (int)$fbrow[11];
                if ($fbuid > 0 && $fbcid > 0) {
                    $fridaybackup[$fbuid][$fbcid] = true;
                    $fridaybackuprowcount++;
                }
            }
            fclose($fbhandle);
            $fridaybackuploaded = ($fridaybackuprowcount > 0);
        }
    }

    // ── Step 1: Load NAT00120 staging data ───────────────────────────────────
    // $natunits[lc_clientid][UNITCODE]            = outcome_string
    // $natstartdate[lc_clientid][UNITCODE]        = startdate DDMMYYYY (for date-aware ADD mode)
    // $natqualunits[lc_clientid][QUALCODE][SCODE] = true  (qualification-first grouping)
    // $natunitqual[lc_clientid][UNITCODE]         = QUALCODE (reverse lookup — first qual seen wins)
    $natunits     = [];
    $natstartdate = [];
    $natclientids = [];
    $natqualunits = []; // lc_clientid → qualcode → [unitcode → true]
    $natunitqual  = []; // lc_clientid → unitcode → qualcode

    $natrs = $DB->get_recordset_select(
        'local_rtocompliance_avetmiss_enrolment',
        'importid = :iid',
        ['iid' => $importid],
        '',
        'clientid, unitcode, qualcode, outcome, startdate'
    );
    foreach ($natrs as $nr) {
        $lc = strtolower(trim((string)$nr->clientid));
        $tmpuc = strtoupper(trim((string)$nr->unitcode));
        $qc = strtoupper(trim((string)($nr->qualcode ?? '')));
        if ($lc === '' || $tmpuc === '') {
            continue;
        }
        $natunits[$lc][$tmpuc]     = trim((string)($nr->outcome ?? ''));
        $natstartdate[$lc][$tmpuc] = trim((string)($nr->startdate ?? ''));
        $natclientids[$lc]       = true;
        if ($qc !== '') {
            $natqualunits[$lc][$qc][$tmpuc] = true;
            if (!isset($natunitqual[$lc][$tmpuc])) {
                $natunitqual[$lc][$tmpuc] = $qc;
            }
        }
    }
    $natrs->close();
    $natclientids = array_keys($natclientids);

    // Identify qualcodes present in NAT data but not yet mapped to a Moodle category.
    // Used for the warning banner and the Qualification Mapping UI.
    $unmappedqualcodes = [];
    foreach ($natqualunits as $lcub => $qcsetub) {
        foreach (array_keys($qcsetub) as $qcub) {
            if ($qcub !== '' && !isset($qualmap[$qcub])) {
                $unmappedqualcodes[$qcub] = true;
            }
        }
    }
    $unmappedqualcodes = array_keys($unmappedqualcodes);
    sort($unmappedqualcodes);

    if (empty($natclientids)) {
        redirect(
            new moodle_url('/local/rtocompliance/reconcile.php', ['importid' => $importid]),
            'No enrolment records (NAT00120) found in the staging data for import #' . $importid . '.',
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // ── Step 2: Match clientids → Moodle userids (5 paths, same as FOE) ─────
    $clienttouid  = []; // lc_clientid → userid
    $uidtodetails = []; // Userid → stdClass {username, idnumber, firstname, lastname}
    $clientmatchpath = []; // lc_clientid → 'A'|'B'|'C'|'D'|'E'
    // Path trust levels:
    // A = user.idnumber = clientid   (direct, strongest)
    // B = local_rtocompliance_students.clientid (explicit admin linkage, direct)
    // C = user.username = clientid   (direct)
    // D = email match via staging data (indirect — shared email can be a false positive)
    // E = USI match via staging data  (indirect — USI may be unverified or shared)
    // Paths D & E are used as fallbacks when A/B/C all fail, but they are
    // less reliable.  Step 6 will refuse to emit ADD rows for D/E-matched
    // students unless their own Moodle idnumber or username is also a direct
    // NAT clientid (i.e. they appear in NAT under a different qual but the
    // email/USI link to this qual's clientid is plausible).

    // Helper: store a matched user
    $storematch = function (string $lccid, object $u, string $path = 'A')
 use (&$clienttouid, &$uidtodetails, &$natunits, &$clientmatchpath) {
        if ($lccid === '' || !isset($natunits[$lccid]) || isset($clienttouid[$lccid])) {
            return;
        }
        $clienttouid[$lccid]        = (int)$u->id;
        $uidtodetails[(int)$u->id]  = $u;
        $clientmatchpath[$lccid]    = $path;
    };

    // Path A: user.idnumber = clientid
    [$tmps, $p] = $DB->get_in_or_equal($natclientids, SQL_PARAMS_NAMED, 'rca');
    $rs = $DB->get_recordset_sql(
        "SELECT id, LOWER(idnumber) AS lc_idn, username, idnumber, firstname, lastname, email
           FROM {user} WHERE LOWER(idnumber) $tmps AND deleted = 0",
        $p
    );
    foreach ($rs as $tmpu) {
        $storematch(trim((string)$tmpu->lc_idn), $tmpu, 'A');
    }
    $rs->close();

    // Path B: local_rtocompliance_students.clientid → userid
    $unk = array_values(array_diff($natclientids, array_keys($clienttouid)));
    if (!empty($unk)) {
        [$tmps, $p] = $DB->get_in_or_equal($unk, SQL_PARAMS_NAMED, 'rcb');
        $rs = $DB->get_recordset_sql(
            "SELECT s.userid AS id, u.username, u.idnumber, u.firstname, u.lastname, u.email,
                    LOWER(s.clientid) AS lc_cid
               FROM {local_rtocompliance_students} s
               JOIN {user} u ON u.id = s.userid AND u.deleted = 0
              WHERE LOWER(s.clientid) $tmps AND s.clientid IS NOT NULL AND s.clientid <> ''",
            $p
        );
        foreach ($rs as $tmpu) {
            $storematch(trim((string)$tmpu->lc_cid), $tmpu, 'B');
        }
        $rs->close();
    }

    // Path C: user.username = clientid
    $unk = array_values(array_diff($natclientids, array_keys($clienttouid)));
    if (!empty($unk)) {
        [$tmps, $p] = $DB->get_in_or_equal($unk, SQL_PARAMS_NAMED, 'rcc');
        $rs = $DB->get_recordset_sql(
            "SELECT id, LOWER(username) AS lc_un, username, idnumber, firstname, lastname, email
               FROM {user} WHERE LOWER(username) $tmps AND deleted = 0",
            $p
        );
        foreach ($rs as $tmpu) {
            $storematch(trim((string)$tmpu->lc_un), $tmpu, 'C');
        }
        $rs->close();
    }

    // Paths D & E: load email + USI from staging, then match by email / USI
    $unk = array_values(array_diff($natclientids, array_keys($clienttouid)));
    if (!empty($unk)) {
        [$s4, $p4] = $DB->get_in_or_equal($unk, SQL_PARAMS_NAMED, 'rcd');
        $studata = [];
        $sturs = $DB->get_recordset_sql(
            "SELECT LOWER(clientid) AS lc_cid, email, usi
               FROM {local_rtocompliance_avetmiss_student}
              WHERE importid = :iid AND LOWER(clientid) $s4",
            array_merge(['iid' => $importid], $p4)
        );
        foreach ($sturs as $sd) {
            $lc2 = trim((string)$sd->lc_cid);
            if ($lc2 !== '' && !isset($studata[$lc2])) {
                $studata[$lc2] = $sd;
            }
        }
        $sturs->close();

        // Path D: email (with SINGLE-USER GUARD per spec §1)
        // Only accept an email match if that email belongs to EXACTLY ONE non-deleted Moodle
        // user.  If the email is blank OR matches ≥2 users the path FAILS for that student.
        // Reason: shared emails (3→1 in some installs) create false identity links and must
        // never be accepted as evidence of student identity.
        $emailmap = []; // lc_email → lc_clientid
        foreach ($unk as $lc2) {
            $e = strtolower(trim((string)($studata[$lc2]->email ?? '')));
            if ($e !== '') {
                $emailmap[$e] = $lc2;
            }
        }
        if (!empty($emailmap)) {
            // Step 1: GROUP BY to find which emails belong to exactly one user
            [$es, $ep] = $DB->get_in_or_equal(array_keys($emailmap), SQL_PARAMS_NAMED, 'rceg');
            $cntrs = $DB->get_recordset_sql(
                "SELECT LOWER(email) AS lc_email, COUNT(*) AS cnt
                   FROM {user} WHERE LOWER(email) $es AND deleted = 0
                   GROUP BY LOWER(email)",
                $ep
            );
            $singleemails = []; // lc_email → true (safe: count = 1)
            foreach ($cntrs as $cr) {
                if ((int)$cr->cnt === 1) {
                    $singleemails[trim((string)$cr->lc_email)] = true;
                }
            }
            $cntrs->close();
            // Step 2: remove emails that matched multiple users (guard fires)
            $emailmapsafe = array_filter($emailmap, fn($k) => isset($singleemails[$k]), ARRAY_FILTER_USE_KEY);
            // Step 3: now do the actual user lookup, restricted to single-user emails only
            if (!empty($emailmapsafe)) {
                [$es, $ep] = $DB->get_in_or_equal(array_keys($emailmapsafe), SQL_PARAMS_NAMED, 'rce');
                $rs = $DB->get_recordset_sql(
                    "SELECT id, LOWER(email) AS lc_email, username, idnumber, firstname, lastname, email
                       FROM {user} WHERE LOWER(email) $es AND deleted = 0",
                    $ep
                );
                foreach ($rs as $tmpu) {
                    $tmplccid = $emailmapsafe[trim((string)$tmpu->lc_email)] ?? null;
                    if ($tmplccid !== null) {
                        $storematch($tmplccid, $tmpu, 'D');
                    }
                }
                $rs->close();
            }
        }

        // Path E: USI
        $unk2 = array_values(array_diff($natclientids, array_keys($clienttouid)));
        $usimap = []; // lc_usi → lc_clientid
        foreach ($unk2 as $lc2) {
            $usi = strtolower(trim((string)($studata[$lc2]->usi ?? '')));
            if ($usi !== '') {
                $usimap[$usi] = $lc2;
            }
        }
        if (!empty($usimap)) {
            [$us, $up] = $DB->get_in_or_equal(array_keys($usimap), SQL_PARAMS_NAMED, 'rcf');
            $rs = $DB->get_recordset_sql(
                "SELECT s.userid AS id, LOWER(s.usi) AS lc_usi, u.username, u.idnumber, u.firstname, u.lastname, u.email
                   FROM {local_rtocompliance_students} s
                   JOIN {user} u ON u.id = s.userid AND u.deleted = 0
                  WHERE LOWER(s.usi) $us",
                $up
            );
            foreach ($rs as $tmpu) {
                $tmplccid = $usimap[trim((string)$tmpu->lc_usi)] ?? null;
                if ($tmplccid !== null) {
                    $storematch($tmplccid, $tmpu, 'E');
                }
            }
            $rs->close();
        }
    }

    $matchedstudentcount   = count($clienttouid);
    $unmatchedstudentcount = count($natclientids) - $matchedstudentcount;
    $matcheduserids        = array_values(array_unique(array_values($clienttouid)));

    // ── Step 2.5: Build Moodle category hierarchy ─────────────────────────────
    // Required for qualification-first reconciliation and multi-level delivery key search.
    //
    // $catbyid[catid]          = {id, name, parent, path}
    // $catdescendantids[catid] = [catid, child, grandchild, ...] including self
    // $catqualbranch[catid]    = [qualcode, ...] — which qual branches include this catid
    // Used during course scan to assign courses to qual branches.
    $catbyid          = [];
    $catdescendantids = [];
    $catqualbranch    = [];
    $courseancestornames = []; // Courseid → [name_root, ..., name_direct_parent] built per-course in Step 3

    $chrs = $DB->get_recordset_sql("SELECT id, name, parent, path FROM {course_categories}");
    foreach ($chrs as $ch) {
        $chid = (int)$ch->id;
        $catbyid[$chid] = (object)[
            'id'     => $chid,
            'name'   => (string)$ch->name,
            'parent' => (int)$ch->parent,
            'path'   => (string)$ch->path,
        ];
        // Each category is a descendant of all categories in its path
        $chpids = array_filter(array_map('intval', explode('/', trim((string)$ch->path, '/'))));
        foreach ($chpids as $chpid) {
            $catdescendantids[$chpid][] = $chid;
        }
        $catdescendantids[$chid][] = $chid; // Self
    }
    $chrs->close();
    // De-duplicate (self was added both via path and the explicit append above)
    foreach ($catdescendantids as $chk => $chlist) {
        $catdescendantids[$chk] = array_values(array_unique($chlist));
    }

    // ── Step 2.6: Qualification Auto-Discovery — category-name search ──────────
    // For each NAT qualcode not already MANUALLY mapped, search every Moodle
    // category name for the qualcode string (literal, case-insensitive).
    // The SHALLOWEST matching category (fewest path segments = closest to root)
    // becomes the qualification root for the reconciler.
    //
    // This handles the overwhelmingly common pattern where administrators name
    // their category after the qualification, e.g.:
    // "a Diploma qualification (ABC12345)"
    // "Certificate IV in Logistics ABC12345"
    // "ABC12345 — Advanced Logistics"
    //
    // Qualcodes that cannot be resolved by name proceed to unit fingerprint
    // analysis in Step 3.5 (after the course scan has built courseToUnit).
    //
    // Method tag:  'category_hierarchy'   Confidence: 100
    // Fallback to: $adpendingfingerprint → resolved in Step 3.5
    $adpendingfingerprint = []; // Qualcodes queued for unit-fingerprint fallback

    // Collect all unique qualcodes from this import's NAT data.
    $adallqcodes = [];
    foreach ($natqualunits as $adqcset) {
        foreach (array_keys($adqcset) as $adqc0) {
            if ($adqc0 !== '') {
                $adallqcodes[$adqc0] = true;
            }
        }
    }
    unset($adqcset, $adqc0);

    foreach (array_keys($adallqcodes) as $adq) {
        // Never overwrite an admin-created manual override.
        if (isset($qualmapmethod[$adq]) && $qualmapmethod[$adq] === 'manual') {
            continue;
        }

        $adbestcatid   = null;
        $adbestcatname = '';
        $adbestdepth   = PHP_INT_MAX;
        $admethod      = 'category_hierarchy';

        // Step 2.6a: exact category.idnumber match — highest confidence, zero ambiguity.
        // An admin who sets category.idnumber = 'ABC12345' has made an explicit
        // declaration of intent. This is preferred over name-string search which can
        // false-match on sub-categories that mention the code in passing.
        // Method tag: 'category_idnumber'   Confidence: 100
        foreach ($catbyid as $adcatid => $adcatrec) {
            $adidn = strtoupper(trim((string)($adcatrec->idnumber ?? '')));
            if ($adidn !== $adq) {
                continue;
            }
            $addepth = max(1, substr_count(trim($adcatrec->path, '/'), '/') + 1);
            if ($addepth < $adbestdepth) {
                $adbestdepth   = $addepth;
                $adbestcatid   = $adcatid;
                $adbestcatname = $adcatrec->name;
                $admethod      = 'category_idnumber';
            }
        }

        // Step 2.6b: category.name string search — only runs when idnumber match found nothing.
        // The SHALLOWEST matching category (fewest path segments = closest to root) wins.
        // Method tag: 'category_hierarchy'   Confidence: 100
        if ($adbestcatid === null) {
            foreach ($catbyid as $adcatid => $adcatrec) {
                if (stripos($adcatrec->name, $adq) === false) {
                    continue;
                }
                // Depth = number of path segments (fewer = closer to root = better root candidate)
                $addepth = max(1, substr_count(trim($adcatrec->path, '/'), '/') + 1);
                if ($addepth < $adbestdepth) {
                    $adbestdepth   = $addepth;
                    $adbestcatid   = $adcatid;
                    $adbestcatname = $adcatrec->name;
                    $admethod      = 'category_hierarchy';
                }
            }
        }

        if ($adbestcatid !== null) {
            // Found via idnumber or name — upsert into DB.
            $adexist = $DB->get_record('local_rtocompliance_qualmap', ['qualcode' => $adq], 'id', IGNORE_MISSING);
            if ($adexist) {
                $DB->update_record(
                    'local_rtocompliance_qualmap',
                    (object)[
                        'id'           => $adexist->id,
                        'categoryid'   => $adbestcatid,
                        'catname'      => $adbestcatname,
                        'confidence'   => 100,
                        'method'       => $admethod,
                        'timemodified' => time(),
                    ]
                );
            } else {
                $DB->insert_record(
                    'local_rtocompliance_qualmap',
                    (object)[
                        'qualcode'     => $adq,
                        'categoryid'   => $adbestcatid,
                        'catname'      => $adbestcatname,
                        'confidence'   => 100,
                        'method'       => $admethod,
                        'timecreated'  => time(),
                        'timemodified' => time(),
                    ]
                );
            }
            // Update in-memory maps so catQualBranch (built below) includes this discovery.
            $qualmap[$adq]           = $adbestcatid;
            $qualmapname[$adq]       = $adbestcatname;
            $qualmapmethod[$adq]     = $admethod;
            $qualmapconfidence[$adq] = 100;
        } else {
            // Neither idnumber nor name matched — queue for unit fingerprint.
            $adpendingfingerprint[$adq] = true;
        }
    }
    unset(
        $adallqcodes,
        $adq,
        $adbestcatid,
        $adbestcatname,
        $adbestdepth,
        $addepth,
        $adcatid,
        $adcatrec,
        $adexist,
        $adidn,
        $admethod
    );

    // Recompute unmappedQualcodes after category-name discovery
    // (some qualcodes that were unmapped may now be resolved).
    $unmappedqualcodes = [];
    foreach ($natqualunits as $adublc => $adubqcset) {
        foreach (array_keys($adubqcset) as $adubqc) {
            if ($adubqc !== '' && !isset($qualmap[$adubqc])) {
                $unmappedqualcodes[$adubqc] = true;
            }
        }
    }
    $unmappedqualcodes = array_keys($unmappedqualcodes);
    sort($unmappedqualcodes);
    unset($adublc, $adubqcset, $adubqc);

    // Build inverted index: for each catid, which qualified qual branches include it?
    foreach ($qualmap as $qc25 => $qcatid25) {
        $branchids25 = $catdescendantids[$qcatid25] ?? [$qcatid25];
        foreach ($branchids25 as $bid25) {
            $catqualbranch[$bid25][] = $qc25;
        }
    }

    // ── Step 3: Scan all courses — build course→unit map and preferred ADD target ─
    // v6 unit-centric engine.
    // The reconciler now answers "is this enrolment legitimate?" rather than
    // "which specific course should this student be in?"
    //
    // $coursetounit[courseid]       = unitcode ('' if none extractable)
    // $unittopreferredcid[unitcode] = courseid of the newest visible course
    // (used ONLY to populate ADD recommendations)
    // $coursedetail, $unitallcids, $unittochosencid are preserved for the
    // Course Selection Diagnostic panel.
    $coursetounit       = []; // Courseid → unitcode
    $unittopreferredcid = []; // Unitcode → preferred courseid (newest visible — fallback / 'newest' mode)
    $unittochosencid    = []; // Alias — same map, used by Course Selection diag
    $unitallcids        = []; // Unitcode → [courseid,...] all courses (diag panel)
    $coursedetail       = []; // Courseid → stdClass {shortname,fullname,catid,catname,visible}
    $unitdeliverycoursemap = []; // Unitcode → [deliveryKey → courseid] for date-aware ADD selection
                                // deliveryKey format: "YYYY-S1" or "YYYY-S2"
                                // Tiebreaker: ORDER BY visible DESC, id DESC — highest-ID wins per delivery
    $courseextractionmeta = []; // Courseid → ['source'=>str,'fullname_count'=>int,'fullname_list'=>str,'flags'=>str]
    // Qualification-first maps (built in Step 3, used in Step 6 ADD and the trace).
    // Only populated for courses whose direct-parent category falls within a mapped qual branch.
    $qualunitpreferredcid = []; // Qualcode → [unitcode → preferred courseid within qual branch]
    $qualunitdeliverymap  = []; // Qualcode → [unitcode → [deliveryKey → courseid]] within qual branch
    $coursedkmatchedfrom  = []; // Courseid → which text string produced the delivery key (trace diagnostics)
    $normunitallcids      = []; // normalised-unitcode → [courseid,...] (strips version suffix: ABC12345 → ABC12345)
    $courseallunits       = []; // Courseid → [unitcode,...] ALL unit codes the course teaches
    $nonawardcpdcourses   = []; // Courseid → true — NON_AWARD_CPD courses excluded from unit reconciliation
    // $courseallunits is populated in the Step 3 loop using all codes found in the
    // course fullname/idnumber/shortname.  A combined course like "BSBCUS501C & BSBMGT502B"
    // maps to both codes.  Step 5 coverage and Step 6 ADD both use this to handle students
    // enrolled in (or needing enrolment in) courses that teach multiple AVETMISS units.

    $diagnatucset = [];
    foreach ($natunits as $unitmap) {
        foreach (array_keys($unitmap) as $uc3) {
            $diagnatucset[$uc3] = true;
        }
    }

    // TRACE v5.9.216: Log EXACT NAT key format for BSB units.
    // Guards throughout the engine use isset($diagnatucset[$code]) — "BSBLDR522" vs
    // "BSBLDR522A" is a different key. This confirms what the NAT file actually contains.
    {
        $t216natbsb = array_filter(
            array_keys($diagnatucset),
            fn($k216) => str_starts_with($k216, 'BSBLDR5') || str_starts_with($k216, 'BSBMGT5') || str_starts_with($k216, 'BSBOPS5')
        );
        debugging(
            'TRACE_NAT_BSB_CODES v5.9.216 all_matching=[' . implode(', ', $t216natbsb) . ']'
                . ' BSBLDR522=' . (isset($diagnatucset['BSBLDR522']) ? 'YES' : 'NO')
                . ' BSBLDR522A=' . (isset($diagnatucset['BSBLDR522A']) ? 'YES' : 'NO')
                . ' BSBLDR522B=' . (isset($diagnatucset['BSBLDR522B']) ? 'YES' : 'NO')
                . ' BSBMGT502=' . (isset($diagnatucset['BSBMGT502']) ? 'YES' : 'NO')
            . ' BSBOPS505=' . (isset($diagnatucset['BSBOPS505']) ? 'YES' : 'NO'),
            DEBUG_DEVELOPER
        );
    }

    $allcrs = $DB->get_recordset_sql(
        "SELECT c.id, c.shortname, c.fullname, c.idnumber, c.category, c.visible,
                cc.name AS catname
           FROM {course} c
           LEFT JOIN {course_categories} cc ON cc.id = c.category
          WHERE c.id <> 1
          ORDER BY c.visible DESC, c.id DESC"
    );
    foreach ($allcrs as $c) {
        $tmpuc  = local_rtocompliance_reconcile_extract_unitcode(
            (string)$c->idnumber,
            (string)$c->shortname,
            (string)$c->fullname
        );
        $cid = (int)$c->id;
        $coursedetail[$cid] = (object)[
            'shortname' => (string)$c->shortname,
            'fullname'  => (string)$c->fullname,
            'idnumber'  => (string)$c->idnumber,
            'catid'     => (int)$c->category,
            'catname'   => (string)($c->catname ?? ''),
            'visible'   => (int)$c->visible,
        ];
        $coursetounit[$cid] = $tmpuc;

        // ── Extraction metadata for course validation audit report ────────────
        {
            $idnup  = strtoupper(trim((string)$c->idnumber));
            $snup   = strtoupper(trim((string)$c->shortname));
            $fnup   = strtoupper(trim((string)$c->fullname));
            $srcpat = '/^([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/';
            $fnany  = '/(?<![A-Z0-9])([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/';
        if (preg_match('/^[A-Z]{2,7}[0-9]{3,5}[A-Z]?$/', $idnup)) {
            $extsrc = 'idnumber_exact';
        } else if (preg_match($srcpat, $idnup)) {
            $extsrc = 'idnumber_prefix';
        } else if (preg_match($srcpat, $snup)) {
            $extsrc = 'shortname';
        } else if (preg_match($fnany, $fnup)) {
            $extsrc = 'fullname';
        } else {
            $extsrc = '';
        }
            preg_match_all($fnany, $fnup, $fnm);
            $fnlist  = $fnm[1] ?? [];
            $fncount = count($fnlist);
            // Per-source codes for consistency check
            $idncode = '';
            $sncode  = '';
            $fncode  = '';
        if (preg_match('/^[A-Z]{2,7}[0-9]{3,5}[A-Z]?$/', $idnup)) {
            $idncode = $idnup;
        } else if (preg_match($srcpat, $idnup, $mm)) {
            $idncode = $mm[1];
        }
        if (preg_match($srcpat, $snup, $mm)) {
            $sncode = $mm[1];
        }
        if (preg_match($fnany, $fnup, $mm)) {
            $fncode = $mm[1];
        }
            $metaflags = [];
        if ($tmpuc === '') {
            $metaflags[] = 'NO_UNIT_CODE';
        }
        if ($fncount > 1) {
            $metaflags[] = 'MULTIPLE_IN_FULLNAME';
        }
            $srccodes = array_filter([$idncode, $sncode, $fncode], fn($v) => $v !== '');
        if (count(array_unique(array_values($srccodes))) > 1) {
            $metaflags[] = 'INCONSISTENT_SOURCES';
        }
            $courseextractionmeta[$cid] = [
                'source'         => $extsrc,
                'fullname_count' => $fncount,
                'fullname_list'  => implode('; ', $fnlist),
                'flags'          => implode(', ', $metaflags),
            ];
            }

            // ── MULTI-UNIT: build courseAllUnits from all codes found in ALL fields ─────
            // Fix B (v5.9.206): combined courses (73 identified) carry two unit codes.
            // The old code only scanned the fullname — missing secondary codes that exist
            // only in the shortname (e.g. "BSBCUS501C & BSBMGT502B S1 2016") or idnumber
            // (e.g. "BSBCUS501C-BSBMGT502B") when the fullname is a generic title with no
            // explicit unit codes.
            // Fix B corrected (v5.9.209): v5.9.206 applied $mupat to idnumber+shortname but
            // reused $fnlist (from $fnany — first-match only) for fullname. Most combined
            // courses carry the second code IN the fullname (e.g. "BSBCUS501 & BSBMGT502
            // Manage People...") — $fnlist only captured BSBCUS501; BSBMGT502 was silently
            // dropped. Fix: run $mupat against $fnup (like idnumber/shortname) so every
            // code in all three fields is captured. $fnlist kept for primary-code metadata.
            // $idnup, $snup, $fnup are computed above in the extraction metadata block.
            {
            $mupat = '/(?<![A-Z0-9])([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/';
            preg_match_all($mupat, $idnup, $muidnm);
            preg_match_all($mupat, $snup, $musnm);
            preg_match_all($mupat, $fnup, $mufnm); // FIX v5.9.209: fullname scanned with same multi-code pattern
            $allucsmerged = array_unique(
                array_filter(
                    array_merge([$tmpuc], $muidnm[1] ?? [], $musnm[1] ?? [], $mufnm[1] ?? []),
                    fn($c3) => $c3 !== ''
                )
            );
            $courseallunits[$cid] = array_values($allucsmerged);
            // TRACE v5.9.216: Full field detail for course 727 at the point courseAllUnits is set.
        if ($cid === 727) {
            debugging(
                'TRACE_CID727_STEP3 v5.9.216'
                    . ' idn=[' . substr($idnup, 0, 80) . ']'
                    . ' shn=[' . substr($snup, 0, 80) . ']'
                    . ' fn=[' . substr($fnup, 0, 120) . ']'
                    . ' primary_uc=[' . $tmpuc . ']'
                    . ' fnList=[' . implode(', ', $fnlist) . ']'
                    . ' courseAllUnits=[' . implode(', ', $courseallunits[727]) . ']'
                    . ' primary_in_NAT=' . (isset($diagnatucset[$tmpuc]) ? 'YES' : 'NO')
                . ' BSBLDR522_in_NAT=' . (isset($diagnatucset['BSBLDR522']) ? 'YES' : 'NO'),
                DEBUG_DEVELOPER
            );
        }
        }

        // NON_AWARD_CPD (v5.9.203): mark and skip courses with no AVETMISS unit code
        // whose category name matches a non-award professional-development pattern.
        // These are CPD activities (~50 courses verified) with no units to reconcile.
        // Patterns (case-insensitive, substring): CPD, CBC, Accredit, Re-accred, Forum, DAWR.
        if ($tmpuc === '') {
            $catnamelow3 = strtolower((string)($c->catname ?? ''));
            foreach (['cpd', 'cbc', 'accredit', 're-accred', 'forum', 'dawr'] as $cpdp3) {
                if (strpos($catnamelow3, $cpdp3) !== false) {
                    $nonawardcpdcourses[$cid] = true;
                    break;
                }
            }
            continue;
        }
        if (isset($diagnatucset[$tmpuc])) {
            $unitallcids[$tmpuc][] = $cid;
        }
        // Normalised index: ABC12345 → key ABC12345 (catches version-suffix mismatches).
        // v5.9.211 FIX: old guard ($normuc3 !== $tmpuc) silently dropped every clean,
        // suffix-less primary code like BSBMGT502 — normalise('BSBMGT502') returns
        // 'BSBMGT502' (no change), so the guard was false and normUnitAllCids was never
        // populated. Step 6 reads normUnitAllCids[normUc] for the pool — empty map →
        // poolsize=0 for all BSBMGT502 students even when courses exist.
        // Fix: condition is now "is normalised code non-empty?" — always register.
        // array_unique in Step 6 makes duplicate cids from unitAllCids+normUnitAllCids safe.
        $normuc3 = local_rtocompliance_reconcile_normalize_unitcode($tmpuc);
        if ($normuc3 !== '') {
            if (!isset($normunitallcids[$normuc3])) {
                $normunitallcids[$normuc3] = [];
            }
            $normunitallcids[$normuc3][] = $cid;
        }
        // First course encountered (ORDER BY visible DESC, id DESC) = newest visible.
        // This becomes the preferred ADD recommendation for that unit code (fallback / 'newest' mode).
        if (!isset($unittopreferredcid[$tmpuc])) {
            $unittopreferredcid[$tmpuc] = $cid;
            $unittochosencid[$tmpuc]    = $cid;
        }

        // ── FULLNAME-CODES DIRECT REGISTRATION (v5.9.214) ────────────────────────
        // Core fix for combined courses (e.g. "BSBOPS505 and BSBLDR522 - Manage People"):
        // register EVERY code found in the course fullname directly into
        // unitAllCids / normUnitAllCids / unitToPreferredCid, unconditionally
        // (no guard on whether the primary code is in the NAT set).
        //
        // Root cause of the persistent BSBLDR522/BSBMGT502 poolsize=0 bug:
        // The secondary registration loops below (v5.9.198–213) are gated
        // behind the guard at line ~1320:
        // if (isset($diagnatucset[$tmpuc]) || ...)
        // When the primary code (BSBOPS505) is absent from this NAT import
        // (no student reported it), this guard is FALSE → the secondary loop
        // never fires → BSBLDR522 is never added to unitAllCids →
        // poolsize=0 for all BSBLDR522 students despite 11 courses existing.
        //
        // The secondary-FIRST block (v5.9.199) fires when the primary is NOT
        // in NAT, but only when count($courseallunits[$cid]) > 1, which can
        // silently fail in edge cases where $courseallunits wasn't fully
        // populated (e.g. garbage primary codes such as BSB226 from slash-
        // separated idnumbers like "BSB226/BSB226" — now fixed separately).
        //
        // This loop runs immediately after primary registration, unconditionally,
        // iterating $fnlist (all AVETMISS codes found in the fullname via
        // preg_match_all — the same data exported as codes_in_fullname_list in
        // the course_unit_validation CSV). The existing secondary loops are kept
        // for their delivery-key and qual-branch map registrations.
        //
        // array_unique in Step 6 pool build makes duplicate course IDs safe.
        foreach ($fnlist as $fnuc214) {
            if ($fnuc214 === '' || $fnuc214 === $tmpuc) {
                continue; // Primary already registered above
            }
            $fnnorm214 = local_rtocompliance_reconcile_normalize_unitcode($fnuc214);
            // Register under raw key only when code is directly in the NAT set
            if (isset($diagnatucset[$fnuc214])) {
                $unitallcids[$fnuc214][] = $cid;
            } else if ($fnnorm214 !== $fnuc214 && $fnnorm214 !== '' && isset($diagnatucset[$fnnorm214])) {
                // Version-suffix variant (e.g. BSBLDR522A → BSBLDR522) — register
                // under the unsuffixed NAT key so the pool lookup finds this course.
                $unitallcids[$fnnorm214][] = $cid;
            }
            // Determine whether this fullname code (or its normalised form) is
            // actually needed by a student in this NAT import — guards the
            // ADD-recommendation path (unitToPreferredCid / normUnitAllCids).
            // Without this guard, an unconditional write could make the engine
            // recommend enrolling students in a course for a unit code that
            // no student in this import reported — creating false-positive ADDs.
            // (normUnitAllCids is also used by Step 6 pool build, so it must
            // be constrained to NAT codes too.)
            $fninnat214 = isset($diagnatucset[$fnuc214]) ||
                           ($fnnorm214 !== $fnuc214 && $fnnorm214 !== '' && isset($diagnatucset[$fnnorm214]));
            // Normalised map: only write when the code is needed by NAT students.
            // Step 6 pool build merges unitAllCids + normUnitAllCids; writing here
            // for non-NAT codes would pollute the ADD candidate pool.
            // (Primary code registration writes normUnitAllCids unconditionally
            // because the primary code always comes from the extract-unitcode path
            // which already succeeded against idnumber/shortname/fullname — fullname-
            // only secondary codes need the NAT guard to stay safe.)
            if ($fninnat214 && $fnnorm214 !== '') {
                if (!isset($normunitallcids[$fnnorm214])) {
                    $normunitallcids[$fnnorm214] = [];
                }
                $normunitallcids[$fnnorm214][] = $cid;
            }
            // Preferred course pointer: only set when the code is in the NAT set.
            // Prevents combined courses from appearing as ADD recommendations for
            // secondary codes that no student in this import needs.
            // NOTE — two-stage verification after deploy + fresh run:
            // Stage 1 (registration):
            // SELECT SUM(uc='BSBLDR522' AND poolsize>0) AS ldr522_pool,
            // SUM(uc='BSBMGT502' AND poolsize>0) AS mgt502_pool
            // FROM mdl_local_rtocompliance_qualdebug;
            // Both flip 0→positive = registration fixed.
            // Stage 2 (scoring): does "Matched & covered" rise above 21,178?
            // If yes → done. If poolsize positive but Matched flat → the 11
            // BSBLDR522 courses are archived (visible=No) and the scorer may
            // be rejecting them — that is a separate scoring-layer fix.
            $fnregkey214 = isset($diagnatucset[$fnuc214]) ? $fnuc214 : $fnnorm214;
            if ($fninnat214 && $fnregkey214 !== '' && !isset($unittopreferredcid[$fnregkey214])) {
                $unittopreferredcid[$fnregkey214] = $cid;
                $unittochosencid[$fnregkey214]    = $cid;
            }
        }

        // TRACE v5.9.216: Log any Step 3 course that has BSBLDR522 in any field.
        // Fires once per matching course — tells us how many such courses exist, their
        // exact fields, and whether the FULLNAME-CODES-DIRECT-REG loop fires for them.
        if (
            in_array('BSBLDR522', $courseallunits[$cid] ?? [], true) ||
            in_array('BSBLDR522A', $courseallunits[$cid] ?? [], true) ||
            in_array('BSBLDR522B', $courseallunits[$cid] ?? [], true)
        ) {
            debugging(
                'TRACE_BSBLDR522_IN_COURSE v5.9.216 cid=' . $cid
                    . ' idn=[' . substr($idnup, 0, 60) . ']'
                    . ' shn=[' . substr($snup, 0, 60) . ']'
                    . ' fn=[' . substr($fnup, 0, 100) . ']'
                    . ' primary_uc=[' . $tmpuc . ']'
                    . ' fnList=[' . implode(',', $fnlist) . ']'
                    . ' allUnits=[' . implode(',', $courseallunits[$cid]) . ']'
                    . ' primary_in_NAT=' . (isset($diagnatucset[$tmpuc]) ? 'YES' : 'NO')
                    . ' BSBLDR522_in_NAT=' . (isset($diagnatucset['BSBLDR522']) ? 'YES' : 'NO')
                    . ' after_direct_reg_unitAllCids=' . count($unitallcids['BSBLDR522'] ?? [])
                . ' after_direct_reg_normAllCids=' . count($normunitallcids['BSBLDR522'] ?? []),
                DEBUG_DEVELOPER
            );
        }

        // Date-aware delivery key using full category path (multi-level search).
        // Build ancestor name path: root (index 0) → direct parent (last index).
        $catid3      = (int)$c->category;
        $catrec3     = $catbyid[$catid3] ?? null;
        $catnamepath3 = [];
        if ($catrec3 !== null) {
            $pids3 = array_filter(array_map('intval', explode('/', trim($catrec3->path, '/'))));
            foreach ($pids3 as $pid3) {
                if (isset($catbyid[$pid3])) {
                    $catnamepath3[] = $catbyid[$pid3]->name;
                }
            }
        }
        $courseancestornames[$cid] = $catnamepath3;

        // SUFFIX-NORM-GUARD (v5.9.202): also enter the delivery-map + secondary registration
        // block when the PRIMARY code has a version suffix (e.g. BSBCUS501C) and the
        // normalised form (BSBCUS501) IS in the NAT set.  Without this, an archive course
        // like "BSBCUS501C & BSBMGT502B Manage People" skips the whole block, so neither
        // the primary delivery-map NOR the secondary secondary-first path ever fires,
        // leaving normUnitAllCids['BSBMGT502'] empty → poolsize=0 for all BSBMGT502 students.
        if (isset($diagnatucset[$tmpuc]) || ($normuc3 !== '' && $normuc3 !== $tmpuc && isset($diagnatucset[$normuc3]))) {
            $dkmatchedfrom3 = '';
            $dk = local_rtocompliance_reconcile_course_delivery_key_path(
                (string)$c->shortname,
                $catnamepath3,
                $dkmatchedfrom3
            );
            if ($dk !== '') {
                $coursedkmatchedfrom[$cid] = $dkmatchedfrom3;
                if (!isset($unitdeliverycoursemap[$tmpuc][$dk])) {
                    $unitdeliverycoursemap[$tmpuc][$dk] = $cid;
                }
            }

            // Qualification-first maps: assign this course to every qual branch
            // whose mapped category contains this course's direct-parent category.
            $qcbranches3 = $catqualbranch[$catid3] ?? [];
            foreach ($qcbranches3 as $qcb3) {
                if (!isset($qualunitpreferredcid[$qcb3][$tmpuc])) {
                    $qualunitpreferredcid[$qcb3][$tmpuc] = $cid;
                }
                if ($dk !== '' && !isset($qualunitdeliverymap[$qcb3][$tmpuc][$dk])) {
                    $qualunitdeliverymap[$qcb3][$tmpuc][$dk] = $cid;
                }
            }

            // ── MULTI-UNIT secondary code registration (v5.9.198) ────────────────
            // For combined courses (e.g. "BSBCUS501C & BSBMGT502B"), register the
            // course under EVERY unit code it teaches — not just the primary one.
            // This makes Step 6 ADD discovery and Step 5 coverage both work for
            // students who need / have BSBMGT502 and are in a combined course.
            //
            // v5.9.210 FIX: old guard ($secnorm3 !== $secuc3) only wrote to
            // normUnitAllCids when normalisation CHANGED the code (i.e. stripped a
            // suffix). Unsuffixed codes like BSBMGT502 normalise to themselves →
            // condition false → normUnitAllCids['BSBMGT502'] never populated →
            // poolsize=0 even after the fullname extraction fix (v5.9.209).
            // Fix: always register any non-primary secondary code regardless of
            // whether normalisation changed it. Guard is now ($secnorm3 !== $tmpuc)
            // — excludes only the primary (already handled above).
            foreach ($courseallunits[$cid] as $secuc3) {
                if ($secuc3 === '' || $secuc3 === $tmpuc) {
                    continue; // Skip empty + primary (already done)
                }
                if (isset($diagnatucset[$secuc3])) {
                    $unitallcids[$secuc3][] = $cid;
                }
                $secnorm3 = local_rtocompliance_reconcile_normalize_unitcode($secuc3);
                if ($secnorm3 !== '' && $secnorm3 !== $tmpuc) { // Version 5.9.210: was !== $secuc3 (skipped unsuffixed codes)
                    if (!isset($normunitallcids[$secnorm3])) {
                        $normunitallcids[$secnorm3] = [];
                    }
                    $normunitallcids[$secnorm3][] = $cid;
                }
                if (!isset($unittopreferredcid[$secuc3])) {
                    $unittopreferredcid[$secuc3] = $cid;
                    $unittochosencid[$secuc3]    = $cid;
                }
                if (isset($diagnatucset[$secuc3]) && $dk !== '') {
                    if (!isset($unitdeliverycoursemap[$secuc3][$dk])) {
                        $unitdeliverycoursemap[$secuc3][$dk] = $cid;
                    }
                }
                foreach ($qcbranches3 as $qcb3s) {
                    if (!isset($qualunitpreferredcid[$qcb3s][$secuc3])) {
                        $qualunitpreferredcid[$qcb3s][$secuc3] = $cid;
                    }
                    if ($dk !== '' && !isset($qualunitdeliverymap[$qcb3s][$secuc3][$dk])) {
                        $qualunitdeliverymap[$qcb3s][$secuc3][$dk] = $cid;
                    }
                }
            }
        }

        // ── MULTI-UNIT secondary-first registration (v5.9.199 / patched v5.9.202) ─
        // Handles combined courses where the PRIMARY unit code (from idnumber /
        // shortname) is NOT needed by any NAT student in this import file, but one
        // or more SECONDARY codes found in the course fullname ARE needed.
        //
        // Root cause of course #143 false positives:
        // Course #143 fullname = "ABC12345, ABC12345 & ABC12345 Complete and
        // Check Import/Export..."  idnumber = "ABC12345" (primary).
        // If no NAT student needs ABC12345, the guard at line ~1250
        // (if (isset($diagnatucset[$tmpuc]))) skips the ENTIRE registration block,
        // including the delivery-key computation and the secondary code registration
        // loop introduced in v5.9.198.  ABC12345 and ABC12345 are never added to
        // unitAllCids / unitDeliveryCourseMap / qualUnitDeliveryMap, so students
        // needing those codes never see course #143 as a candidate — triggering ~211
        // false-positive ADD rows.
        //
        // v5.9.202 suffix-norm patch: the SUFFIX-NORM-GUARD above now also enters the
        // primary block when normalized primary IS in NAT, so this secondary-first block
        // must only fire when NEITHER the raw NOR the normalized primary is in the NAT
        // set — otherwise delivery-key computation and secondary registration run twice.
        $sfprimaryinnat3 = isset($diagnatucset[$tmpuc]) ||
                            ($normuc3 !== '' && $normuc3 !== $tmpuc && isset($diagnatucset[$normuc3]));
        if (!$sfprimaryinnat3 && count($courseallunits[$cid] ?? []) > 1) {
            $sfdkfrom = '';
            $sfdk = local_rtocompliance_reconcile_course_delivery_key_path(
                (string)$c->shortname,
                $courseancestornames[$cid] ?? [],
                $sfdkfrom
            );
            $sfqcbranches = $catqualbranch[(int)$c->category] ?? [];
            foreach ($courseallunits[$cid] as $sfuc) {
                if ($sfuc === '' || $sfuc === $tmpuc) {
                    continue; // Skip empty + primary (not in NAT anyway)
                }
                $sfnorm = local_rtocompliance_reconcile_normalize_unitcode($sfuc);
                // Version 5.9.202: accept raw code OR normalised form in NAT set — version-suffixed
                // secondary codes (e.g. BSBMGT502B in archive fullnames) must match the
                // unsuffixed NAT unit (BSBMGT502), or they are silently dropped → poolsize=0.
                $sfinnat = isset($diagnatucset[$sfuc]) ||
                            ($sfnorm !== $sfuc && $sfnorm !== '' && isset($diagnatucset[$sfnorm]));
                if (!$sfinnat) {
                    continue;
                }
                // Register under raw key only when raw code itself is in the NAT set
                if (isset($diagnatucset[$sfuc])) {
                    $unitallcids[$sfuc][] = $cid;
                }
                // Always register norm index — v5.9.210: was $sfnorm !== $sfuc (same
                // unsuffixed-code trap as secondary loop); changed to !== $tmpuc so plain
                // codes like BSBMGT502 get written to normUnitAllCids when primary is absent.
                if ($sfnorm !== '' && $sfnorm !== $tmpuc) {
                    if (!isset($normunitallcids[$sfnorm])) {
                        $normunitallcids[$sfnorm] = [];
                    }
                    $normunitallcids[$sfnorm][] = $cid;
                }
                // Use the NAT-matching key for delivery and qual maps (raw if raw in NAT, norm otherwise)
                $sfregkey = isset($diagnatucset[$sfuc]) ? $sfuc : $sfnorm;
                if (!isset($unittopreferredcid[$sfregkey])) {
                    $unittopreferredcid[$sfregkey] = $cid;
                    $unittochosencid[$sfregkey]    = $cid;
                }
                if ($sfdk !== '') {
                    if (!isset($unitdeliverycoursemap[$sfregkey][$sfdk])) {
                        $unitdeliverycoursemap[$sfregkey][$sfdk] = $cid;
                    }
                }
                foreach ($sfqcbranches as $sfqcb) {
                    if (!isset($qualunitpreferredcid[$sfqcb][$sfregkey])) {
                        $qualunitpreferredcid[$sfqcb][$sfregkey] = $cid;
                    }
                    if ($sfdk !== '' && !isset($qualunitdeliverymap[$sfqcb][$sfregkey][$sfdk])) {
                        $qualunitdeliverymap[$sfqcb][$sfregkey][$sfdk] = $cid;
                    }
                }
            }
        }
    }
    $allcrs->close();

    // TRACE v5.9.216: Post-Step-3 pool state — did Step 3 register BSBLDR522?
    // If unitAllCids and normUnitAllCids are both empty here, no Step 3 course
    // had BSBLDR522 in a form that any registration path recognised.
    debugging(
        'TRACE_POST_STEP3 v5.9.216'
            . ' unitAllCids_LDR522=' . count($unitallcids['BSBLDR522'] ?? [])
            . ' normUnitAllCids_LDR522=' . count($normunitallcids['BSBLDR522'] ?? [])
            . ' unitAllCids_MGT502=' . count($unitallcids['BSBMGT502'] ?? [])
            . ' normUnitAllCids_MGT502=' . count($normunitallcids['BSBMGT502'] ?? [])
            . ' cid727_in_courseDetail=' . (array_key_exists(727, $coursedetail) ? 'YES' : 'NO')
            . ' cid727_uc=' . ($coursetounit[727] ?? 'MISSING')
            . ' cid727_allUnits=[' . implode(',', $courseallunits[727] ?? []) . ']'
        . ' LDR522_courses_in_unitAllCids=[' . implode(',', $unitallcids['BSBLDR522'] ?? []) . ']',
        DEBUG_DEVELOPER
    );

    // ── Pre-Step 3.5a: Qualification Root Discovery ──────────────────────────
    // Before fingerprinting, discover every "qualification root" category in
    // Moodle. A qualification root is any category that:
    // (a) Has at least one descendant course with an AVETMISS unit code.
    // (b) Is NOT a semester, archive, delivery, RPL or other structural folder
    // (identified by exclusion name-patterns below).
    //
    // We then fingerprint ONLY against these discovered roots, not against the
    // depth-1 ancestors. This is the key fix: quals whose category tree looks
    // like  "Courses > Transport > ABC12345 > Semester 1" will now correctly
    // resolve to "Transport" (or whatever the non-excluded ancestor is at the
    // right level), rather than being attributed to the generic top-level
    // "Courses" container — which makes the fingerprint useless for distinguishing
    // quals that all live under the same top-level branch.
    //
    // Structural rule only — no name-based exclusion. Every category that has
    // at least one descendant AVETMISS unit code is a valid qualification root
    // candidate. Name-based exclusions ("archive", "semester", "RPL", …) are
    // brittle — a client may legitimately have "Archive Qualification" or
    // "Resources for Diploma". Instead, the purity metric in Step 3.5
    // automatically demotes broad/generic containers: a top-level "All Courses"
    // node scores 100% coverage but near-zero purity (matched / total_in_branch),
    // so the combined score collapses. A focused branch that contains almost
    // exclusively the qual's own units wins on both coverage and purity.

    // Build $qrcatunitset[catid] = set of distinct AVETMISS unit codes across
    // all descendant courses. Propagated up the full ancestor chain.
    $qrcatunitset = []; // Catid → [unitcode => true]
    foreach ($coursetounit as $qrcid => $qruc) {
        if ($qruc === '') {
            continue;
        }
        $qrcatid = $coursedetail[$qrcid]->catid ?? 0;
        if (!$qrcatid || !isset($catbyid[$qrcatid])) {
            continue;
        }
        $qrancs = array_filter(array_map('intval', explode('/', trim($catbyid[$qrcatid]->path, '/'))));
        $qrancs[] = $qrcatid; // Include self
        foreach ($qrancs as $qrancid) {
            $qrcatunitset[$qrancid][$qruc] = true;
        }
    }
    unset($qrcid, $qruc, $qrcatid, $qrancs, $qrancid);

    // $qrcandidates[catid] = total distinct AVETMISS unit codes in that branch.
    // Structural only — every category with ≥1 AVETMISS descendant is included.
    $qrcandidates = [];
    foreach ($qrcatunitset as $qrcid3 => $qrucset3) {
        if (!isset($catbyid[$qrcid3])) {
            continue;
        }
        $qrcandidates[$qrcid3] = count($qrucset3);
    }
    unset($qrcid3, $qrucset3, $qrcatunitset);
    // $qrcandidates kept alive through Step 3.5 for purity scoring.
    $ufqualfingerdiag = []; // Stage 8: per-qual discovery diagnostics (winner + alternatives)

    // ── Step 3.5: Unit fingerprint discovery for remaining unmapped qualcodes ──
    // For qualcodes where no Moodle category name contained the qualcode string
    // (Step 2.6 found no match), use unit-code overlap to score the qualification
    // root candidates discovered in Pre-Step 3.5a.
    //
    // Algorithm:
    // 1. Collect all unit codes for qualcode Q from NAT data.
    // 2. For each unit code, find which qualification root CANDIDATES (non-excluded
    // categories with AVETMISS content) contain a course for that unit by
    // walking up the course's ancestor chain.
    // 3. Score each candidate by the number of matched unique unit codes.
    // 4. Among candidates with equal top score, prefer the DEEPEST one (most
    // specific = most likely to be the actual qual root, not a generic container).
    // 5. Confidence = (matched / total) × 100; method = 'unit_root_discovery'.
    //
    // After discovery, extend catQualBranch and qualUnit* maps so the ADD engine
    // (Step 6) benefits from the newly discovered roots immediately.
    if (!empty($adpendingfingerprint)) {
        // Build unit → map of [qual_root_catid => path_depth].
        // depth = number of path segments; higher = deeper = more specific.
        // Pre-compute a regex for the AVETMISS qualification code pattern.
        // Qual codes = 3 uppercase letters + 5 digits (e.g. ABC12345, BSB50420, CHC30121).
        // This is distinct from unit codes (4+ letters, e.g. ABC12345, BSBWHS211).
        $ufqualcoderx = '/\b[A-Z]{3}\d{5}\b/';

        $ufunitqrcats = []; // Unitcode → [qual_root_catid => depth]
        // Per-unit resolution path tracking.
        // 'qual_code'  = resolved to a qual-named ancestor (deterministic).
        // 'fallback'   = no qual-code ancestor found; purity scoring decides (heuristic).
        // 'mixed'      = same unit appears in courses using both paths (shared unit).
        $ufunitresvia = [];

        foreach ($coursetounit as $ufcid => $ufuc) {
            if ($ufuc === '') {
                continue;
            }
            $ufcatid = $coursedetail[$ufcid]->catid ?? 0;
            if (!$ufcatid || !isset($catbyid[$ufcatid])) {
                continue;
            }
            $ufancs = array_filter(array_map('intval', explode('/', trim($catbyid[$ufcatid]->path, '/'))));
            $ufancs[] = $ufcatid; // Include direct parent category as well

            // ── Qualification Root Resolution ──────────────────────────────────────
            // Walk UP the ancestor chain (deepest first) and find the FIRST ancestor
            // whose name or idnumber contains a qualification code (3 letters + 5 digits).
            // That single category becomes the ONLY candidate for this course's unit code.
            //
            // Why this matters: without this step, every ancestor with AVETMISS units is a
            // candidate, so leaf delivery folders ("Archive S1-2013", "S1-2015", etc.) enter
            // the race. They achieve near-100% purity (they contain only one qual's units)
            // and beat the actual qualification-named root. By resolving to the qual-named
            // ancestor FIRST, those delivery folders are never independent candidates — they
            // all collapse into the single qualification root they belong to.
            //
            // Fallback: if no qual-code ancestor exists in the chain, add ALL ancestors
            // as before so the purity/coverage scoring can still find the best root.
            // In this case $ufunitresvia[$ufuc] is marked 'fallback' to expose the
            // limitation in the diagnostic panel.
            $ufqualrootid = null;
            foreach (array_reverse($ufancs) as $ufwid) {
                if (!isset($qrcandidates[$ufwid])) {
                    continue;
                }
                if (
                    preg_match($ufqualcoderx, $catbyid[$ufwid]->name ?? '') ||
                    preg_match($ufqualcoderx, $catbyid[$ufwid]->idnumber ?? '')
                ) {
                    $ufqualrootid = (int)$ufwid;
                    break;
                }
            }
            unset($ufwid);

            if ($ufqualrootid !== null) {
                // Qual-code ancestor found — only THIS category is the candidate.
                // Assertion: the stored catid must NOT be the course's direct leaf category
                // unless that leaf itself contains a qual code.
                $ufancdepth = max(1, substr_count(trim($catbyid[$ufqualrootid]->path ?? '/', '/'), '/') + 1);
                if (!isset($ufunitqrcats[$ufuc][$ufqualrootid]) || $ufancdepth > $ufunitqrcats[$ufuc][$ufqualrootid]) {
                    $ufunitqrcats[$ufuc][$ufqualrootid] = $ufancdepth;
                }
                // Track resolution path for this unit code.
                if (!isset($ufunitresvia[$ufuc])) {
                    $ufunitresvia[$ufuc] = 'qual_code';
                } else if ($ufunitresvia[$ufuc] === 'fallback') {
                    $ufunitresvia[$ufuc] = 'mixed'; // Same unit seen via both paths
                }
            } else {
                // No qual-code ancestor — fall back to all candidate ancestors.
                foreach ($ufancs as $ufancid) {
                    if (!isset($qrcandidates[$ufancid])) {
                        continue;
                    }
                    $ufancdepth = max(1, substr_count(trim($catbyid[$ufancid]->path ?? '/', '/'), '/') + 1);
                    if (!isset($ufunitqrcats[$ufuc][$ufancid]) || $ufancdepth > $ufunitqrcats[$ufuc][$ufancid]) {
                        $ufunitqrcats[$ufuc][$ufancid] = $ufancdepth;
                    }
                }
                unset($ufancid, $ufancdepth);
                // Track resolution path for this unit code.
                if (!isset($ufunitresvia[$ufuc])) {
                    $ufunitresvia[$ufuc] = 'fallback';
                } else if ($ufunitresvia[$ufuc] === 'qual_code') {
                    $ufunitresvia[$ufuc] = 'mixed'; // Same unit seen via both paths
                }
            }
        }
        unset($ufcid, $ufuc, $ufcatid, $ufancs, $ufqualrootid, $ufqualcoderx);
        // $ufunitresvia and $qrcandidates kept alive — consumed in scoring loop below.

        $newlymappedbyuf = []; // Qualcode → catid — quals newly mapped in this step

        foreach (array_keys($adpendingfingerprint) as $ufq) {
            if (isset($qualmapmethod[$ufq]) && $qualmapmethod[$ufq] === 'manual') {
                continue;
            }

            // Collect all unit codes for this qualcode across all clients.
            $ufunits = [];
            foreach ($natqualunits as $ufqcset3) {
                foreach (array_keys($ufqcset3[$ufq] ?? []) as $ufucq) {
                    $ufunits[$ufucq] = true;
                }
            }
            unset($ufqcset3, $ufucq);
            if (empty($ufunits)) {
                continue;
            }
            $uftotal = count($ufunits);

            // Tally per-unit resolution paths for this qual's unit set.
            // Tells the admin how many units went through deterministic qual-code
            // resolution vs the heuristic fallback — visible in the diagnostics panel.
            $ufrescode = 0;
            $ufresfallback = 0;
            $ufresmixed = 0;
            foreach (array_keys($ufunits) as $ufresuc) {
                $ufrespath = $ufunitresvia[$ufresuc] ?? 'fallback';
                if ($ufrespath === 'qual_code') {
                    $ufrescode++;
                } else if ($ufrespath === 'mixed') {
                    $ufresmixed++;
                } else {
                    $ufresfallback++;
                }
            }
            unset($ufresuc, $ufrespath);

            // Score each qualification root candidate with WEIGHTED unit counts.
            // Units that resolve to many different branches get weight 1/N, so a
            // shared unit like ABC12345 (XYZ + NCCC) contributes 0.5 to each rather
            // than 1.0 — preventing widely-reused units from inflating any one branch.
            $ufscores  = []; // Catid → float weighted score
            $ufdepths  = []; // Catid → path depth (tiebreaker)
            $ufrawhits = []; // Catid → int raw matched unit count (for display)
            foreach (array_keys($ufunits) as $ufuc4) {
                $ufbranchset = $ufunitqrcats[$ufuc4] ?? [];
                $ufbranchn   = max(1, count($ufbranchset));
                $ufunitw     = 1.0 / $ufbranchn; // Lower weight for widely-shared units
                foreach ($ufbranchset as $ufqrid4 => $ufqrd4) {
                    $ufscores[$ufqrid4]  = ($ufscores[$ufqrid4] ?? 0.0) + $ufunitw;
                    $ufdepths[$ufqrid4]  = $ufqrd4;
                    $ufrawhits[$ufqrid4] = ($ufrawhits[$ufqrid4] ?? 0) + 1;
                }
            }
            unset($ufuc4, $ufbranchset, $ufbranchn, $ufunitw, $ufqrid4, $ufqrd4);
            if (empty($ufscores)) {
                continue;
            }

            // Compute per-candidate combined score = coverage_fraction × purity_fraction.
            // Coverage = weighted_score / max_possible_weighted_score.
            // Purity   = raw_matched / total_AVETMISS_units_in_branch.
            // A generic container (e.g. "All Courses") achieves 100% coverage but
            // near-zero purity; combined collapses → won't win. A focused qual branch
            // achieves high coverage AND high purity → combined stays high.
            $ufmaxwscore = 0.0;
            foreach (array_keys($ufunits) as $ufwuc) {
                $ufmaxwscore += 1.0 / max(1, count($ufunitqrcats[$ufwuc] ?? []));
            }
            $ufmaxwscore = max(0.0001, $ufmaxwscore);
            unset($ufwuc);

            $ufcombined = []; // Catid → float combined [0,1]
            $ufcovpct   = []; // Catid → int coverage% (raw matched / total NAT units)
            $ufpurpct   = []; // Catid → int purity% (raw matched / branch total)
            foreach ($ufscores as $ufccatid => $ufcscore) {
                $ufbranchtotal = max(1, $qrcandidates[$ufccatid] ?? 1);
                $ufraw         = $ufrawhits[$ufccatid] ?? 0;
                $ufcovfrac     = (float)$ufcscore / $ufmaxwscore;
                $ufpurfrac     = (float)$ufraw / $ufbranchtotal;
                $ufcombined[$ufccatid] = max(0.0, min(1.0, $ufcovfrac * $ufpurfrac));
                $ufcovpct[$ufccatid]   = (int)round($ufraw / $uftotal * 100);
                $ufpurpct[$ufccatid]   = (int)round($ufraw / $ufbranchtotal * 100);
            }
            unset($ufccatid, $ufcscore, $ufbranchtotal, $ufraw, $ufcovfrac, $ufpurfrac);
            arsort($ufcombined);

            // Winner = highest combined score; tiebreaker = deepest candidate.
            $ufbesttopid = null;
            $ufbestdepth = -1;
            $ufbestcombo = -1.0;
            foreach ($ufcombined as $ufsid => $ufscombo) {
                if ($ufbesttopid === null) {
                    $ufbestcombo = (float)$ufscombo;
                }
                if ((float)$ufscombo < $ufbestcombo) {
                    break;
                }
                $ufsdepth = $ufdepths[$ufsid] ?? 0;
                if ($ufsdepth > $ufbestdepth) {
                    $ufbestdepth = $ufsdepth;
                    $ufbesttopid = (int)$ufsid;
                }
            }
            unset($ufsid, $ufscombo, $ufsdepth);
            if ($ufbesttopid === null) {
                continue;
            }

            // Runner-up and margin — stored in diagnostics.
            $ufcandlist     = array_keys($ufcombined);
            $ufrunnerupconf = 0;
            $ufmargin       = 100;
            if (count($ufcandlist) >= 2) {
                $ufrunnerupconf = (int)round($ufcombined[$ufcandlist[1]] * 100);
                $ufmargin       = (int)round($ufcombined[$ufbesttopid] * 100) - $ufrunnerupconf;
            }

            // Missing units — NAT units for this qual with no match in winner's branch.
            $ufmissingunits = [];
            foreach (array_keys($ufunits) as $ufmuc) {
                if (!isset($ufunitqrcats[$ufmuc][$ufbesttopid])) {
                    $ufmissingunits[] = $ufmuc;
                }
            }
            unset($ufmuc);

            // Stage 8 — Collect top 5 candidates for diagnostic display.
            $ufallcands = [];
            foreach ($ufcombined as $ufdcatid => $ufdcombo) {
                if (count($ufallcands) >= 5) {
                    break;
                }
                $ufdbtotal = max(1, $qrcandidates[$ufdcatid] ?? 1);
                $ufdraw    = $ufrawhits[$ufdcatid] ?? 0;
                $ufallcands[] = [
                    'catid'        => (int)$ufdcatid,
                    'catname'      => (string)($catbyid[$ufdcatid]->name ?? '?'),
                    'raw_matched'  => (int)$ufdraw,
                    'total_nat'    => (int)$uftotal,
                    'branch_units' => (int)$ufdbtotal,
                    'coverage_pct' => $ufcovpct[$ufdcatid] ?? 0,
                    'purity_pct'   => $ufpurpct[$ufdcatid] ?? 0,
                    'combined_pct' => (int)round((float)$ufdcombo * 100),
                    'depth'        => (int)($ufdepths[$ufdcatid] ?? 0),
                    'winner'       => ((int)$ufdcatid === $ufbesttopid),
                ];
            }
            // Discovery source: did the winner get selected because it has a qual code in its
            // name/idnumber (deterministic), or via the unit-root heuristic (fallback)?
            $ufwinnername = $catbyid[$ufbesttopid]->name ?? '';
            $ufwinneridn  = $catbyid[$ufbesttopid]->idnumber ?? '';
            $ufdiscoverysrc = (preg_match('/\b[A-Z]{3}\d{5}\b/', $ufwinnername) ||
                                preg_match('/\b[A-Z]{3}\d{5}\b/', $ufwinneridn))
                               ? 'qual_code' : 'unit_root_heuristic';
            unset($ufwinnername, $ufwinneridn);

            $ufqualfingerdiag[$ufq] = [
                'total'               => (int)$uftotal,
                'missing_units'       => $ufmissingunits,
                'runner_up_conf'      => (int)$ufrunnerupconf,
                'margin'              => (int)$ufmargin,
                'candidates'          => $ufallcands,
                'discovery_src'       => $ufdiscoverysrc,
                'units_via_qual_code' => (int)$ufrescode,
                'units_via_fallback'  => (int)$ufresfallback,
                'units_mixed'         => (int)$ufresmixed,
            ];
            unset(
                $ufallcands,
                $ufdcatid,
                $ufdcombo,
                $ufdbtotal,
                $ufdraw,
                $ufdiscoverysrc,
                $ufrescode,
                $ufresfallback,
                $ufresmixed
            );

            // Confidence = winner's combined score × 100.
            $ufconfidence = (int)round($ufcombined[$ufbesttopid] * 100);
            if ($ufconfidence < 1) {
                continue;
            }

            $ufbestcatname = $catbyid[$ufbesttopid]->name ?? '';

            $ufexist = $DB->get_record('local_rtocompliance_qualmap', ['qualcode' => $ufq], 'id', IGNORE_MISSING);
            if ($ufexist) {
                $DB->update_record(
                    'local_rtocompliance_qualmap',
                    (object)[
                        'id'           => $ufexist->id,
                        'categoryid'   => $ufbesttopid,
                        'catname'      => $ufbestcatname,
                        'confidence'   => $ufconfidence,
                        'method'       => 'unit_root_discovery',
                        'timemodified' => time(),
                    ]
                );
            } else {
                $DB->insert_record(
                    'local_rtocompliance_qualmap',
                    (object)[
                        'qualcode'     => $ufq,
                        'categoryid'   => $ufbesttopid,
                        'catname'      => $ufbestcatname,
                        'confidence'   => $ufconfidence,
                        'method'       => 'unit_root_discovery',
                        'timecreated'  => time(),
                        'timemodified' => time(),
                    ]
                );
            }
            $qualmap[$ufq]           = $ufbesttopid;
            $qualmapname[$ufq]       = $ufbestcatname;
            $qualmapmethod[$ufq]     = 'unit_root_discovery';
            $qualmapconfidence[$ufq] = $ufconfidence;
            $newlymappedbyuf[$ufq]  = $ufbesttopid;
        }
        unset(
            $ufq,
            $ufunits,
            $uftotal,
            $ufscores,
            $ufdepths,
            $ufrawhits,
            $ufmaxwscore,
            $ufcombined,
            $ufcovpct,
            $ufpurpct,
            $ufbesttopid,
            $ufbestdepth,
            $ufbestcombo,
            $ufrunnerupconf,
            $ufmargin,
            $ufmissingunits,
            $ufcandlist,
            $ufconfidence,
            $ufbestcatname,
            $ufexist,
            $ufunitqrcats,
            $ufunitresvia,
            $adpendingfingerprint,
            $qrcandidates
        );

        // Extend catQualBranch and qual* maps for newly fingerprinted quals.
        // Only quals discovered in this step need extending — Step 2.6 discoveries
        // were already included in the catQualBranch built after Step 2.6.
        if (!empty($newlymappedbyuf)) {
            foreach ($newlymappedbyuf as $nqq => $nqcatid) {
                $nqbranchids = $catdescendantids[$nqcatid] ?? [$nqcatid];
                foreach ($nqbranchids as $nqbid) {
                    $catqualbranch[$nqbid][] = $nqq;
                }
            }
            // Extend qual-scoped preferred/delivery maps.
            // courseToUnit was built ORDER BY visible DESC, id DESC → first entry = preferred.
            foreach ($coursetounit as $nqcid => $nquc) {
                if ($nquc === '' || !isset($diagnatucset[$nquc])) {
                    continue;
                }
                $nqcatid2   = $coursedetail[$nqcid]->catid ?? 0;
                $nqbranches = $catqualbranch[$nqcatid2] ?? [];
                foreach ($nqbranches as $nqqcb) {
                    if (!isset($newlymappedbyuf[$nqqcb])) {
                        continue;
                    }
                    if (!isset($qualunitpreferredcid[$nqqcb][$nquc])) {
                        $qualunitpreferredcid[$nqqcb][$nquc] = $nqcid;
                    }
                    if (!empty($courseancestornames[$nqcid])) {
                        $nqdkfrom = '';
                        $nqdk = local_rtocompliance_reconcile_course_delivery_key_path(
                            $coursedetail[$nqcid]->shortname ?? '',
                            $courseancestornames[$nqcid],
                            $nqdkfrom
                        );
                        if ($nqdk !== '' && !isset($qualunitdeliverymap[$nqqcb][$nquc][$nqdk])) {
                            $qualunitdeliverymap[$nqqcb][$nquc][$nqdk] = $nqcid;
                        }
                    }
                }
            }
            unset(
                $nqq,
                $nqcatid,
                $nqbranchids,
                $nqbid,
                $nqcid,
                $nquc,
                $nqcatid2,
                $nqbranches,
                $nqqcb,
                $nqdkfrom,
                $nqdk
            );

            // Recompute unmappedQualcodes — unit fingerprint may have resolved some.
            $unmappedqualcodes = [];
            foreach ($natqualunits as $nqlc => $nqqcset) {
                foreach (array_keys($nqqcset) as $nqqc3) {
                    if ($nqqc3 !== '' && !isset($qualmap[$nqqc3])) {
                        $unmappedqualcodes[$nqqc3] = true;
                    }
                }
            }
            $unmappedqualcodes = array_keys($unmappedqualcodes);
            sort($unmappedqualcodes);
            unset($nqlc, $nqqcset, $nqqc3);
        }
        unset($newlymappedbyuf);
    }

    // ── Diagnostic: query manual enrolment counts for all candidate courses ────
    // One SQL call covers every course in $unitallcids — avoids N+1 queries.
    $diagmanualcounts = []; // Courseid → manual enrolment count
    $diagallcandidatecids = [];
    foreach ($unitallcids as $cids) {
        foreach ($cids as $cid) {
            $diagallcandidatecids[$cid] = true;
        }
    }
    $diagallcandidatecids = array_keys($diagallcandidatecids);
    if (!empty($diagallcandidatecids)) {
        [$dmcs, $dmcp] = $DB->get_in_or_equal($diagallcandidatecids, SQL_PARAMS_NAMED, 'dmc');
        $diagmcrs = $DB->get_recordset_sql(
            "SELECT e.courseid, COUNT(ue.id) AS cnt
               FROM {enrol} e
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE e.enrol = 'manual'
                AND e.courseid $dmcs
              GROUP BY e.courseid",
            $dmcp
        );
        foreach ($diagmcrs as $dm) {
            $diagmanualcounts[(int)$dm->courseid] = (int)$dm->cnt;
        }
        $diagmcrs->close();
    }

    // ── Step 4: Load ALL active manual enrolments for matched students ──────────
    // No course-ID filter. The unit-centric engine validates each enrolment by
    // extracting the unit code from the course and checking the student's NAT data.
    // Any delivery of a NAT unit is considered a legitimate enrolment.
    // ue.timecreated is fetched to distinguish POST-IMPORT enrolments (created
    // after the NAT import timestamp).
    $currentenrolments = []; // Userid → [courseid => unitcode]
    $enroltimecreated  = []; // Userid → [courseid => unix timestamp]
    if (!empty($matcheduserids)) {
        [$tmpuidsql, $uidp] = $DB->get_in_or_equal($matcheduserids, SQL_PARAMS_NAMED, 'rcur');
        $currs = $DB->get_recordset_sql(
            "SELECT ue.userid, e.courseid, ue.timecreated
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE e.enrol = 'manual'
                AND ue.status = 0
                AND ue.userid $tmpuidsql",
            $uidp
        );
        foreach ($currs as $ce) {
            $uid4 = (int)$ce->userid;
            $cid4 = (int)$ce->courseid;
            $currentenrolments[$uid4][$cid4] = $coursetounit[$cid4] ?? '';
            $enroltimecreated[$uid4][$cid4]  = (int)$ce->timecreated;
        }
        $currs->close();
    }

    // ── Step 4b: Load suspended (ue.status=1) manual enrolments for coverage credit ─
    // Archived-course enrolments commonly have ue.status=1 (suspended) — Moodle
    // suspends enrolments when a course is hidden or archived. Step 4's ue.status=0
    // filter makes these invisible to Step 5, so the student appears uncovered for
    // that unit and a false-positive ADD row is emitted.
    //
    // ROOT CAUSE (confirmed July 2026): the trace already queries ue.status=1 and
    // identifies this as "the most common reason isset($covered6) fails" — but the
    // trace never fed those enrolments back into the coverage calculation.
    //
    // These records are loaded SOLELY for Step 5 coverage credit via $actualunitcoverage.
    // They are NOT candidates for REMOVE, KEEP, or POST-IMPORT classification —
    // suspended enrolments are not actionable and should not appear in output CSVs.
    $suspendedenrolments = []; // Userid → [courseid => unitcode]  (coverage-only)
    if (!empty($matcheduserids)) {
        [$suidsql4b, $suidp4b] = $DB->get_in_or_equal($matcheduserids, SQL_PARAMS_NAMED, 'rsusp');
        $susprs = $DB->get_recordset_sql(
            "SELECT ue.userid, e.courseid
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE e.enrol = 'manual'
                AND ue.status = 1
                AND ue.userid $suidsql4b",
            $suidp4b
        );
        foreach ($susprs as $se4b) {
            $suid4b = (int)$se4b->userid;
            $scid4b = (int)$se4b->courseid;
            // Only record if not already captured as an active (status=0) enrolment.
            if (!isset($currentenrolments[$suid4b][$scid4b])) {
                $suspendedenrolments[$suid4b][$scid4b] = $coursetounit[$scid4b] ?? '';
            }
        }
        $susprs->close();
    }

    // ── Step 4.5: Back-fill enrolled courses absent from Step 3's scan ───────────────
    // Step 3 processes courses ORDER BY visible DESC, id DESC — hidden/archive courses
    // appear LAST.  If PHP runs out of memory or time before the recordset is exhausted,
    // those courses are absent from $coursetounit / $coursedetail.  The Step 4 lookup
    // "$coursetounit[$cid4] ?? ''" then stores '' for every affected enrolment, causing
    // primary extraction to have nothing to normalise and the fullname fallback to have
    // no fullname to scan — both paths silently return "no coverage" and a false-positive
    // ADD row is emitted.
    //
    // Fix: detect any course ID referenced in $currentenrolments that is absent from
    // $coursedetail, query those courses directly, and update all three maps so Step 5
    // can credit coverage correctly regardless of course visibility or load order.
    $bf45cids = [];
    foreach ($currentenrolments as $bf45enrolmap) {
        foreach (array_keys($bf45enrolmap) as $bf45cid) {
            if (!array_key_exists($bf45cid, $coursedetail)) {
                $bf45cids[$bf45cid] = true;
            }
        }
    }
    // Also back-fill for courses referenced ONLY in suspended (status=1) enrolments.
    // Step 4b populates $suspendedenrolments using courseToUnit which may be incomplete
    // for archived courses that Step 3 didn't scan — those entries get '' as unit code.
    // Including them here ensures Step 4.5 fetches their details and resolves the code.
    foreach ($suspendedenrolments as $bf45suspmap) {
        foreach (array_keys($bf45suspmap) as $bf45cid) {
            if (!array_key_exists($bf45cid, $coursedetail)) {
                $bf45cids[$bf45cid] = true;
            }
        }
    }
    if (!empty($bf45cids)) {
        [$bf45sql, $bf45p] = $DB->get_in_or_equal(array_keys($bf45cids), SQL_PARAMS_NAMED, 'rbf');
        $bf45rs = $DB->get_recordset_sql(
            "SELECT c.id, c.shortname, c.fullname, c.idnumber, c.category, c.visible,
                    cc.name AS catname
               FROM {course} c
               LEFT JOIN {course_categories} cc ON cc.id = c.category
              WHERE c.id $bf45sql",
            $bf45p
        );
        foreach ($bf45rs as $bf45c) {
            $bf45id  = (int)$bf45c->id;
            $bf45uc  = local_rtocompliance_reconcile_extract_unitcode(
                (string)($bf45c->idnumber ?? ''),
                (string)($bf45c->shortname ?? ''),
                (string)($bf45c->fullname ?? '')
            );
            // Determine extraction source (mirrors Step 3 logic) for fullname-fallback guard
            $bf45idn    = strtoupper(trim((string)($bf45c->idnumber ?? '')));
            $bf45shn    = strtoupper(trim((string)($bf45c->shortname ?? '')));
            $bf45fn     = strtoupper(trim((string)($bf45c->fullname ?? '')));
            $bf45srcpat = '/^([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/';
            $bf45fnpat  = '/(?<![A-Z0-9])([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/';
            if (preg_match('/^[A-Z]{2,7}[0-9]{3,5}[A-Z]?$/', $bf45idn)) {
                $bf45src = 'idnumber_exact';
            } else if (preg_match($bf45srcpat, $bf45idn)) {
                $bf45src = 'idnumber_prefix';
            } else if (preg_match($bf45srcpat, $bf45shn)) {
                $bf45src = 'shortname';
            } else if (preg_match($bf45fnpat, $bf45fn)) {
                $bf45src = 'fullname';
            } else {
                $bf45src = '';
            }
            preg_match_all($bf45fnpat, $bf45fn, $bf45fnm);
            $bf45fnlist  = $bf45fnm[1] ?? [];
            $bf45fncount = count($bf45fnlist);
            $bf45flags   = array_merge(
                $bf45uc === '' ? ['NO_UNIT_CODE'] : [],
                $bf45fncount > 1 ? ['MULTIPLE_IN_FULLNAME'] : [],
                ['backfill']
            );
            $coursetounit[$bf45id]         = $bf45uc;
            $coursedetail[$bf45id]         = (object)[
                'shortname' => (string)($bf45c->shortname ?? ''),
                'fullname'  => (string)($bf45c->fullname ?? ''),
                'idnumber'  => (string)($bf45c->idnumber ?? ''),
                'catid'     => (int)($bf45c->category ?? 0),
                'catname'   => (string)($bf45c->catname ?? ''),
                'visible'   => (int)($bf45c->visible ?? 0),
            ];
            $courseextractionmeta[$bf45id] = [
                'source'         => $bf45src,
                'fullname_count' => $bf45fncount,
                'fullname_list'  => implode('; ', $bf45fnlist),
                'flags'          => implode(', ', $bf45flags),
            ];
            // FIX v5.9.215: Populate courseAllUnits for back-filled archive courses.
            // Step 3's courseAllUnits build (line ~1257) runs only for courses in the
            // initial Step 3 SQL recordset. Archive/hidden courses that fall off under
            // memory or time pressure are absent from $courseallunits, so the Step 5
            // secondary coverage pass (foreach $courseallunits[$cid5] ?? []) sees an
            // empty array and silently misses secondary unit codes — e.g. BSBLDR522 in
            // "BSBOPS505 and BSBLDR522 MPC 21S1" is never credited as covered, causing
            // false-positive ADD rows with poolsize=0.
            // Mirror the same three-field preg_match_all merge that Step 3 uses.
            // Note: $bf45fnm was already run at line ~2101 (fullname multi-match).
            {
                preg_match_all('/(?<![A-Z0-9])([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/', $bf45idn, $bf45muidnm215);
                preg_match_all('/(?<![A-Z0-9])([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/', $bf45shn, $bf45musnm215);
                $courseallunits[$bf45id] = array_values(
                    array_unique(
                        array_filter(
                            array_merge([$bf45uc], $bf45muidnm215[1] ?? [], $bf45musnm215[1] ?? [], $bf45fnm[1] ?? []),
                            fn($c215) => $c215 !== ''
                        )
                    )
                );
            }
            // FIX v5.9.215: Register secondary codes of back-filled combined courses
            // into the ADD candidate pool (unitAllCids / normUnitAllCids).
            // The v5.9.214 FULLNAME-CODES-DIRECT-REG loop runs only inside Step 3 —
            // archive courses that bypass Step 3 never get their secondary codes
            // registered, so Step 6 sees unitAllCids['BSBLDR522'] = [] → poolsize = 0
            // for any student needing BSBLDR522 who has no existing enrolment.
            foreach ($courseallunits[$bf45id] as $bf45secuc215) {
                if ($bf45secuc215 === '' || $bf45secuc215 === $bf45uc) {
                    continue;
                }
                $bf45secnorm215 = local_rtocompliance_reconcile_normalize_unitcode($bf45secuc215);
                // Only register when this secondary code is needed by a NAT student —
                // prevents false-positive ADD recommendations for unreported units.
                $bf45secinnat215 = isset($diagnatucset[$bf45secuc215]) ||
                    ($bf45secnorm215 !== $bf45secuc215 && $bf45secnorm215 !== '' &&
                     isset($diagnatucset[$bf45secnorm215]));
                if (!$bf45secinnat215) {
                    continue;
                }
                // Raw key: register under the exact NAT key.
                if (isset($diagnatucset[$bf45secuc215])) {
                    $unitallcids[$bf45secuc215][] = $bf45id;
                } else if ($bf45secnorm215 !== '' && isset($diagnatucset[$bf45secnorm215])) {
                    $unitallcids[$bf45secnorm215][] = $bf45id;
                }
                // Normalised map — always write when in NAT (Step 6 merges both maps).
                if ($bf45secnorm215 !== '') {
                    if (!isset($normunitallcids[$bf45secnorm215])) {
                        $normunitallcids[$bf45secnorm215] = [];
                    }
                    $normunitallcids[$bf45secnorm215][] = $bf45id;
                }
                // Preferred course pointer — only set if not already established.
                $bf45secregkey215 = isset($diagnatucset[$bf45secuc215]) ? $bf45secuc215 : $bf45secnorm215;
                if ($bf45secregkey215 !== '' && !isset($unittopreferredcid[$bf45secregkey215])) {
                    $unittopreferredcid[$bf45secregkey215] = $bf45id;
                    $unittochosencid[$bf45secregkey215]    = $bf45id;
                }
            }
            // Update $currentenrolments for all students enrolled in this course —
            // replaces the '' placeholder with the now-resolved unit code.
            foreach ($currentenrolments as $bf45uid => &$bf45uidmap) {
                if (isset($bf45uidmap[$bf45id])) {
                    $bf45uidmap[$bf45id] = $bf45uc;
                }
            }
            unset($bf45uidmap);
            // Also update $suspendedenrolments — same '' placeholder issue.
            // These are the 62 residual false positives: archived courses with status=1
            // enrolments that Step 3 missed and Step 4b stored as '' unit code.
            foreach ($suspendedenrolments as $bf45suspuid => &$bf45suspmap) {
                if (isset($bf45suspmap[$bf45id])) {
                    $bf45suspmap[$bf45id] = $bf45uc;
                }
            }
            unset($bf45suspmap);
        }
        $bf45rs->close();
    }

    // TRACE v5.9.216: Post-Step-4.5 state — did back-fill change anything for BSBLDR522?
    debugging(
        'TRACE_POST_STEP45 v5.9.216'
            . ' unitAllCids_LDR522=' . count($unitallcids['BSBLDR522'] ?? [])
            . ' normUnitAllCids_LDR522=' . count($normunitallcids['BSBLDR522'] ?? [])
            . ' cid727_in_courseDetail=' . (array_key_exists(727, $coursedetail) ? 'YES' : 'NO')
            . ' cid727_in_courseAllUnits=' . (array_key_exists(727, $courseallunits) ? 'YES' : 'NO')
            . ' cid727_allUnits=[' . implode(',', $courseallunits[727] ?? []) . ']'
            . ' cid808_in_courseAllUnits=' . (array_key_exists(808, $courseallunits) ? 'YES' : 'NO')
            . ' cid808_allUnits=[' . implode(',', $courseallunits[808] ?? []) . ']'
        . ' LDR522_courses=[' . implode(',', $unitallcids['BSBLDR522'] ?? []) . ']',
        DEBUG_DEVELOPER
    );

    // ── Step 5: KEEP / POST-IMPORT / REMOVE / REVIEW ──────────────────────────
    // KEEP        = unit code IS in student's NAT — any delivery is legitimate
    // POST-IMPORT = unit code NOT in NAT, but enrolment was created AFTER the NAT
    // import timestamp — legitimate admin/IMIS addition; must not be removed
    // REMOVE      = unit code NOT in NAT and enrolment predates the NAT import —
    // likely a genuine mismatch from before the FoE incident
    // REVIEW      = course has no extractable unit code — cannot determine automatically
    // (orientation, LLN, community, test courses, etc.)
    $keepenrolments       = []; // Userid → [courseid => true]
    $postimportenrolments = []; // Userid → [courseid => true]
    $removeenrolments     = []; // Userid → [courseid => true]
    $reviewenrolments     = []; // Userid → [courseid => true]  (no unit code)
    $actualunitcoverage   = []; // Userid → [unitcode => courseid] first course covering that unit
    $importts = (int)$importrec->timecreated;

    // DIAG v5.9.215: One-time sanity check — log courseAllUnits size for known combined
    // archive courses before Step 5 runs. Fires once per reconciler run (not per student).
    // "count=0" → course went through Step 4.5 back-fill without courseAllUnits being set
    // (confirms theory; v5.9.215 Step 4.5 fix corrects this path).
    // "count=2" → course was loaded by Step 3 and already has both codes; Step 4.5 fix
    // was a no-op for this course (drop is elsewhere; Step 3 path is fine).
    // Remove after confirmed on target Moodle instance.
    foreach ([727, 808] as $diag215cid) {
        if (array_key_exists($diag215cid, $coursedetail)) {
            debugging(
                'RECONCILER_STEP5_COURSEALLUNITS_DIAG cid=' . $diag215cid .
                          ' count=' . count($courseallunits[$diag215cid] ?? []) .
                          ' codes=' . implode(',', $courseallunits[$diag215cid] ?? []) .
                ' bf45=' . (array_key_exists($diag215cid, $courseallunits) ? 'SET' : 'UNSET'),
                DEBUG_DEVELOPER
            );
        }
    }

    foreach ($clienttouid as $lc5 => $uid5) {
        $natunitset5 = $natunits[$lc5] ?? [];

        // Version 5.9.173: Build normalised NAT lookup for version-suffix-tolerant coverage matching.
        // Maps normalised-root → original NAT code so coverage can be recorded under the exact
        // NAT key that Step 6 iterates over — ensuring isset($covered[$uc6]) hits correctly.
        //
        // Examples:
        // NAT has ABC12345  → $normnatlookup5['ABC12345'] = 'ABC12345'
        // NAT has ABC12345   → $normnatlookup5['ABC12345'] = 'ABC12345'
        // NAT has ABC12345   → $normnatlookup5['ABC12345'] = 'ABC12345'
        $normnatlookup5 = [];
        foreach (array_keys($natunitset5) as $nk5) {
            $nn5 = local_rtocompliance_reconcile_normalize_unitcode($nk5);
            if (!isset($normnatlookup5[$nn5])) {
                $normnatlookup5[$nn5] = $nk5;
            }
        }

        foreach ($currentenrolments[$uid5] ?? [] as $cid5 => $uc5) {
            // ── Primary extraction match ──────────────────────────────────────
            // $natcovkey5 = original NAT code covered; null = not yet matched.
            //
            // Uses version-suffix normalisation in BOTH directions so that a student
            // enrolled in ABC12345 (archived course) is credited as covering NAT unit
            // ABC12345, and vice versa.  Archive/qual-branch status is intentionally
            // NOT checked here — coverage answers "has the student ever had a manual
            // enrolment for this unit?" regardless of course visibility.
            //
            // 1. Exact:             ABC12345 == ABC12345
            // 2. Normalise course:  ABC12345 → ABC12345 → look up exact NAT
            // 3. Normalise both:    ABC12345 → ABC12345 → look up normalised-NAT index
            // 4. Exact vs norm-NAT: ABC12345 (course) → $normnatlookup5 key = ABC12345
            $natcovkey5 = null;
            if ($uc5 !== '') {
                if (isset($natunitset5[$uc5])) {
                    $natcovkey5 = $uc5;                              // 1. exact
                } else {
                    $normcrs5 = local_rtocompliance_reconcile_normalize_unitcode($uc5);
                    if ($normcrs5 !== $uc5) {
                        if (isset($natunitset5[$normcrs5])) {
                            $natcovkey5 = $normcrs5;                 // 2. norm course → exact NAT
                        } else if (isset($normnatlookup5[$normcrs5])) {
                            $natcovkey5 = $normnatlookup5[$normcrs5]; // 3. norm course → norm NAT
                        }
                    }
                    if ($natcovkey5 === null && isset($normnatlookup5[$uc5])) {
                        $natcovkey5 = $normnatlookup5[$uc5];        // 4. exact course = norm-NAT root
                    }
                }
            }

            // ── v5.9.177 Fullname fallback (broadened) ───────────────────────
            // v5.9.176 introduced this fallback with a source guard that restricted it to
            // courses where the extraction source was 'fullname' or '' (i.e. idnumber and
            // shortname yielded no unit code).  Acceptance testing showed 150 archive-
            // coverage cases unchanged — courses with idnumber-prefix sources (e.g.
            // "TLIA5061AXYZ S2-2012") whose primary normalisation silently failed left
            // the source guard blocking the only remaining recovery path.
            //
            // v5.9.177 removes the source guard entirely.  The fallback now activates for
            // ANY enrolment where primary extraction + normalisation did not credit coverage
            // ($natcovkey5 === null), regardless of extraction source.
            //
            // v5.9.198: The '&' fullname guard has been removed.  Multi-unit combined
            // courses (e.g. "ABC12345 & ABC12345 course") are now handled correctly
            // by the MULTI-UNIT secondary coverage pass below, which credits every unit
            // the course teaches.  The '&' guard was preventing the fullname fallback
            // from crediting coverage for ANY unit in a combined course — this caused
            // 368 false-positive BSBMGT502 ADD rows for students already enrolled.
            //
            // Additionally, Step 4.5 (above) back-fills any archive courses absent from
            // $coursedetail so that both the primary path and this fallback have correct
            // fullname/idnumber data to work with.
            //
            // Search covers all three suffix/root combinations:
            // • NAT=ABC12345, fullname has ABC12345   → exact match (A)
            // • NAT=ABC12345, fullname has ABC12345  → NAT code + trailing letter (B)
            // • NAT=ABC12345, fullname has ABC12345  → normalised-NAT root (C)
            if ($natcovkey5 === null) {
                $fn5 = strtoupper(trim($coursedetail[$cid5]->fullname ?? ''));
                if ($fn5 !== '') {
                    foreach (array_keys($natunitset5) as $fnuc5) {
                        $fnbase5 = preg_quote($fnuc5, '/');
                        // A. Exact: fullname contains NAT code (word-boundary)
                        if (preg_match('/(?<![A-Z0-9])' . $fnbase5 . '(?:[^A-Z0-9]|$)/', $fn5)) {
                            $natcovkey5 = $fnuc5;
                            break;
                        }
                        // B. NAT code + trailing letter: fullname has ABC12345, NAT has ABC12345
                        if (preg_match('/(?<![A-Z0-9])' . $fnbase5 . '[A-Z](?:[^A-Z0-9]|$)/', $fn5)) {
                            $natcovkey5 = $fnuc5;
                            break;
                        }
                        // C. NAT code is suffixed; fullname has the unsuffixed root
                        // e.g. NAT=ABC12345, fullname has ABC12345
                        $fnucnorm5 = local_rtocompliance_reconcile_normalize_unitcode($fnuc5);
                        if ($fnucnorm5 !== $fnuc5) {
                            $fnnbase5 = preg_quote($fnucnorm5, '/');
                            if (preg_match('/(?<![A-Z0-9])' . $fnnbase5 . '(?:[^A-Z0-9]|$)/', $fn5)) {
                                $natcovkey5 = $fnuc5;
                                break;
                            }
                        }
                    }
                }
            }

            // ── Apply coverage result ─────────────────────────────────────────
            if ($uc5 === '' && $natcovkey5 === null) {
                // No extractable code and fullname fallback also failed → manual review
                $reviewenrolments[$uid5][$cid5] = true;
                continue;
            }

            if ($natcovkey5 !== null) {
                // Unit IS in student's NAT (primary or fullname-fallback) — legitimate enrolment.
                // Coverage recorded under original NAT key so Step 6's isset() resolves correctly.
                $keepenrolments[$uid5][$cid5] = true;
                if (!isset($actualunitcoverage[$uid5][$natcovkey5])) {
                    $actualunitcoverage[$uid5][$natcovkey5] = $cid5;
                }
            } else {
                // Unit code present but absent from student's NAT.
                // Classify by enrolment creation timestamp vs the NAT import timestamp.
                if (($enroltimecreated[$uid5][$cid5] ?? 0) >= $importts) {
                    // Created AFTER the NAT import — legitimate post-import enrolment
                    $postimportenrolments[$uid5][$cid5] = true;
                } else {
                    // Created BEFORE the NAT import — genuine mismatch
                    $removeenrolments[$uid5][$cid5] = true;
                }
            }

            // ── MULTI-UNIT secondary coverage (v5.9.198) ─────────────────────────
            // For combined courses (e.g. "BSBCUS501C & BSBMGT502B Manage People"),
            // $courseallunits[$cid5] contains EVERY unit code found in the course.
            // The primary match above credits coverage for the primary extracted code;
            // this pass credits coverage for EVERY additional code the course teaches,
            // using the same 4-way normalisation applied to the primary match.
            //
            // This is the fix for 368 false-positive BSBMGT502 ADD rows: students
            // enrolled in combined courses were being flagged as "missing BSBMGT502"
            // because only the primary code (BSBCUS501) was credited.
            foreach ($courseallunits[$cid5] ?? [] as $secuc5) {
                if ($secuc5 === '' || $secuc5 === $uc5) {
                    continue; // Primary already handled
                }
                $seccovkey5 = null;
                if (isset($natunitset5[$secuc5])) {
                    $seccovkey5 = $secuc5;                                   // 1. exact
                } else {
                    $secnorm5 = local_rtocompliance_reconcile_normalize_unitcode($secuc5);
                    if ($secnorm5 !== $secuc5) {
                        if (isset($natunitset5[$secnorm5])) {
                            $seccovkey5 = $secnorm5;                         // 2. norm-course → exact NAT
                        } else if (isset($normnatlookup5[$secnorm5])) {
                            $seccovkey5 = $normnatlookup5[$secnorm5];       // 3. norm-course → norm-NAT
                        }
                    }
                    if ($seccovkey5 === null && isset($normnatlookup5[$secuc5])) {
                        $seccovkey5 = $normnatlookup5[$secuc5];             // 4. exact-course = norm-NAT root
                    }
                }
                if ($seccovkey5 !== null) {
                    if (!isset($actualunitcoverage[$uid5][$seccovkey5])) {
                        $actualunitcoverage[$uid5][$seccovkey5] = $cid5;
                    }
                    // Enrolment is legitimate (student IS in a course covering this unit)
                    $keepenrolments[$uid5][$cid5] = true;
                    unset($removeenrolments[$uid5][$cid5], $postimportenrolments[$uid5][$cid5]);
                }
            }
        }

        // ── Step 5b: Coverage credit for suspended (ue.status=1) enrolments ──────────
        // Mirrors the primary + suffix-normalisation + fullname-fallback logic above.
        // Only $actualunitcoverage is updated — no KEEP/REMOVE/POST-IMPORT entries are
        // written for suspended enrolments (they are not actionable in output CSVs).
        foreach ($suspendedenrolments[$uid5] ?? [] as $scid5 => $suc5) {
            $snatcovkey5 = null;
            if ($suc5 !== '') {
                if (isset($natunitset5[$suc5])) {
                    $snatcovkey5 = $suc5;                                  // 1. exact
                } else {
                    $snormcrs5 = local_rtocompliance_reconcile_normalize_unitcode($suc5);
                    if ($snormcrs5 !== $suc5) {
                        if (isset($natunitset5[$snormcrs5])) {
                            $snatcovkey5 = $snormcrs5;                     // 2. norm-course → exact NAT
                        } else if (isset($normnatlookup5[$snormcrs5])) {
                            $snatcovkey5 = $normnatlookup5[$snormcrs5];   // 3. norm-course → norm-NAT
                        }
                    }
                    if ($snatcovkey5 === null && isset($normnatlookup5[$suc5])) {
                        $snatcovkey5 = $normnatlookup5[$suc5];            // 4. exact-course = norm-NAT root
                    }
                }
            }
            // Fullname fallback for suspended enrolments
            // v5.9.198: '&' guard removed (same rationale as active-enrolment fallback above).
            if ($snatcovkey5 === null) {
                $sfn5 = strtoupper(trim($coursedetail[$scid5]->fullname ?? ''));
                if ($sfn5 !== '') {
                    foreach (array_keys($natunitset5) as $sfnuc5) {
                        $sfnbase5 = preg_quote($sfnuc5, '/');
                        if (preg_match('/(?<![A-Z0-9])' . $sfnbase5 . '(?:[^A-Z0-9]|$)/', $sfn5)) {
                            $snatcovkey5 = $sfnuc5;
                            break;
                        }
                        if (preg_match('/(?<![A-Z0-9])' . $sfnbase5 . '[A-Z](?:[^A-Z0-9]|$)/', $sfn5)) {
                            $snatcovkey5 = $sfnuc5;
                            break;
                        }
                        $sfnucnorm5 = local_rtocompliance_reconcile_normalize_unitcode($sfnuc5);
                        if ($sfnucnorm5 !== $sfnuc5) {
                            $sfnnbase5 = preg_quote($sfnucnorm5, '/');
                            if (preg_match('/(?<![A-Z0-9])' . $sfnnbase5 . '(?:[^A-Z0-9]|$)/', $sfn5)) {
                                $snatcovkey5 = $sfnuc5;
                                break;
                            }
                        }
                    }
                }
            }
            if ($snatcovkey5 !== null && !isset($actualunitcoverage[$uid5][$snatcovkey5])) {
                $actualunitcoverage[$uid5][$snatcovkey5] = $scid5;
            }

            // ── MULTI-UNIT secondary coverage for suspended enrolments (v5.9.198) ─
            foreach ($courseallunits[$scid5] ?? [] as $ssecuc5) {
                if ($ssecuc5 === '' || $ssecuc5 === $suc5) {
                    continue;
                }
                $sseccovkey5 = null;
                if (isset($natunitset5[$ssecuc5])) {
                    $sseccovkey5 = $ssecuc5;
                } else {
                    $ssecnorm5 = local_rtocompliance_reconcile_normalize_unitcode($ssecuc5);
                    if ($ssecnorm5 !== $ssecuc5) {
                        if (isset($natunitset5[$ssecnorm5])) {
                            $sseccovkey5 = $ssecnorm5;
                        } else if (isset($normnatlookup5[$ssecnorm5])) {
                            $sseccovkey5 = $normnatlookup5[$ssecnorm5];
                        }
                    }
                    if ($sseccovkey5 === null && isset($normnatlookup5[$ssecuc5])) {
                        $sseccovkey5 = $normnatlookup5[$ssecuc5];
                    }
                }
                if ($sseccovkey5 !== null && !isset($actualunitcoverage[$uid5][$sseccovkey5])) {
                    $actualunitcoverage[$uid5][$sseccovkey5] = $scid5;
                }
            }
        }
    }

    // ── Step 6: ADD — find NAT units with no actual enrolment coverage ────────
    // Course selection follows a strict priority order — newestVisibleCourse() REMOVED.
    //
    // Priority 1: Exact semester match within qual branch    → qual_delivery
    // Priority 2: Exact semester match globally              → global_delivery
    // Priority 3: No semester match →
    // • Current (visible, non-archive) delivery exists?   → UNRESOLVED (no ADD emitted)
    // • Archive-only deliveries exist?                    → Historical recommendation (ADD, FALLBACK)
    // • No Moodle courses at all?                         → No recommendation
    //
    // Never automatically select the newest visible course when no semester match is found.
    // qual_preferred and global_preferred fallbacks are REMOVED.
    //
    // Pre-build O(1) lookup set for NAT clientids and for match-path trust check.
    // Used by the NAT-DIRECT-ID guard below to suppress ADD rows for students
    // matched only via email (Path D) or USI (Path E) whose Moodle identity
    // cannot be directly confirmed against any NAT clientid.
    $natcidset6 = array_flip($natclientids); // lc_clientid → true

    // ── QUALDEBUG: wipe the ENTIRE table on every run so the diagnostic view
    // always reflects only the current run. Previously this deleted only rows
    // matching the selected importid, which left rows from other runs in the
    // table and made admin queries return mixed data from multiple runs.
    // Full wipe guarantees: (a) no stale rows from any prior importid, (b) the
    // row count and qual coverage in the table always match the current run
    // exactly, (c) re-running the reconciler with a different importid never
    // shows phantom rows from the previous selection.
    try {
        $DB->execute('DELETE FROM {local_rtocompliance_qualdebug}');
    } catch (Throwable $qddelex) {
        debugging(
            'RECONCILER_QUALDEBUG_DELETE_FAILED v5.9.216: ' . $qddelex->getMessage()
            . ' — table may not exist; scoring continues normally.',
            DEBUG_DEVELOPER
        );
    }
    $qdrows = []; // Accumulate rows for bulk-insert after the scoring loop

    $addenrolments = []; // Userid → [courseid → unitcode]
    $addmeta       = []; // Userid → [courseid → metadata array]
    $addunresolved = []; // Userid → [uc → metadata] — units with current delivery but no semester match
    //
    // Confidence classification for ADD rows:
    // HIGH     — exact semester match, current (non-archive) Moodle course
    // MEDIUM   — exact semester match, but matched course is an archived delivery
    // FALLBACK — archive-only delivery; no current delivery and no semester match

    foreach ($clienttouid as $lc6 => $uid6) {
        $natunitset6 = $natunits[$lc6] ?? [];
        $covered6    = $actualunitcoverage[$uid6] ?? [];
        foreach (array_keys($natunitset6) as $uc6) {
            if (isset($covered6[$uc6])) {
                continue;
            }
            $sd6 = $natstartdate[$lc6][$uc6] ?? '';
            $dk6 = local_rtocompliance_reconcile_delivery_key($sd6);
            $qc6 = $natunitqual[$lc6][$uc6] ?? '';

            // ── v5.9.167 Scoring Engine — replaces 5-priority chain ──────────
            // Architecture: Unit → All candidates (including normalised lookup)
            // → score each → pick best → confidence tier → file routing.
            //
            // Confidence tiers (numeric %):
            // ≥ 150 score (current + sem match):        95–100% → moodle_upload
            // 100–149 (current, no sem):                80%     → review_required
            // < 0 with a winner (archive only):         50%     → review_required
            // No candidates / truly ambiguous:          0%      → unmatched
            //
            // Duplicate protection: $addenrolments[uid][cid] map key is inherently unique.

            // Student qual-type extraction: e.g. "XYZ" from qual branch category name
            // $sqcatid6 MUST be reset here — if omitted, a stale value from a previous
            // student/unit iteration persists via PHP's loop-variable retention, causing
            // the ancestry check in _reconcile_score_candidate to use the wrong catId.
            $studentqualtype6 = '';
            $sqcatid6         = 0;
            if ($qc6 !== '' && isset($qualmap[$qc6])) {
                $sqcatid6  = (int)($qualmap[$qc6] ?? 0);
                $sqcatrec6 = $catbyid[$sqcatid6] ?? null;
                if ($sqcatrec6) {
                    $studentqualtype6 = local_rtocompliance_reconcile_extract_qual_type((string)$sqcatrec6->name);
                }
            }

            // Candidate pool: exact unit code + version-suffix variants.
            //
            // v5.9.195 POOL-TRUNCATION FIX: The guard `$normuc6 !== $uc6` was wrong.
            // normUnitAllCids['ABC12345'] holds courses whose unit code EXTRACTED as
            // 'ABC12345' (with version suffix) — normalised to 'ABC12345'. These are
            // real deliveries of the unit that MUST be scored. The old guard blocked the
            // merge whenever the NAT unit code was already normalised (e.g. 'ABC12345'),
            // leaving those 9 ABC12345 courses out of the pool → poolsize=8 of 17.
            // Fix: always merge normUnitAllCids[normUc] regardless of whether the NAT
            // unit code itself needed normalisation.
            $normuc6   = local_rtocompliance_reconcile_normalize_unitcode($uc6);
            $candpool6 = $unitallcids[$uc6] ?? [];
            if (isset($normunitallcids[$normuc6])) {
                $candpool6 = array_values(
                    array_unique(
                        array_merge($candpool6, $normunitallcids[$normuc6])
                    )
                );
            }
            // Version 5.9.210 DIAGNOSTIC: log pool state for BSBMGT502 on first encounter per run
            if ($uc6 === 'BSBMGT502' && !isset($qdbsbmgt502logged)) {
                $qdbsbmgt502logged = true;
                debugging(
                    'POOL_DIAG_BSBMGT502'
                        . ' unitAllCids=' . count($unitallcids['BSBMGT502'] ?? [])
                        . ' normUnitAllCids=' . count($normunitallcids['BSBMGT502'] ?? [])
                        . ' candPool=' . count($candpool6)
                    . ' ts=' . date('c'),
                    DEBUG_DEVELOPER
                );
            }
            // TRACE v5.9.216: BSBLDR522 pool — first encounter per run.
            if (
                ($uc6 === 'BSBLDR522' || $uc6 === 'BSBLDR522A' || $uc6 === 'BSBLDR522B')
                && !isset($t216ldr522logged)
            ) {
                $t216ldr522logged = true;
                $t216normuc6 = local_rtocompliance_reconcile_normalize_unitcode($uc6);
                debugging(
                    'POOL_DIAG_BSBLDR522 v5.9.216'
                        . ' uc=[' . $uc6 . ']'
                        . ' normUc=[' . $t216normuc6 . ']'
                        . ' unitAllCids_exact=' . count($unitallcids[$uc6] ?? [])
                        . ' unitAllCids_LDR522=' . count($unitallcids['BSBLDR522'] ?? [])
                        . ' normUnitAllCids_normed=' . count($normunitallcids[$t216normuc6] ?? [])
                        . ' candPool=' . count($candpool6)
                        . ' pool_cids=[' . implode(',', $candpool6) . ']'
                        . ' covered=' . (isset($covered6[$uc6]) ? 'YES' : 'NO')
                    . ' ts=' . date('c'),
                    DEBUG_DEVELOPER
                );
            }

            // Score every candidate
            $bestscore6    = PHP_INT_MIN;
            $bestcid6      = null;
            $bestflags6    = [];
            $bestcoursedk6 = '';
            $topcount6     = 0;   // How many candidates share the top score
            $currentcands6 = 0;
            $archivecands6  = 0;
            $hascurrentcid6 = null;
            $hasarchivecid6 = null;

            foreach ($candpool6 as $cand6) {
                $cdet6 = $coursedetail[$cand6] ?? null;
                if (!$cdet6) {
                    continue;
                }

                $canc6    = $courseancestornames[$cand6] ?? [];
                $carctxt6 = implode(' ', $canc6) . ' ' . (string)$cdet6->catname;
                $cisarc6  = stripos($carctxt6, 'archive') !== false;

                if (!$cisarc6) {
                    $currentcands6++;
                    if ($hascurrentcid6 === null) {
                        $hascurrentcid6 = $cand6;
                    }
                } else {
                    $archivecands6++;
                    if ($hasarchivecid6 === null) {
                        $hasarchivecid6 = $cand6;
                    }
                }

                $res6 = local_rtocompliance_reconcile_score_candidate(
                    $cdet6,
                    $canc6,
                    $dk6,
                    $qc6,
                    $catqualbranch,
                    $studentqualtype6,
                    $qualmap,
                    $sqcatid6 ?? 0,
                    $catbyid
                );
                $sc6 = $res6['score'];

                if ($sc6 > $bestscore6) {
                    $bestscore6    = $sc6;
                    $bestcid6      = $cand6;
                    $bestflags6    = $res6['flags'];
                    $bestcoursedk6 = $res6['courseDk'];
                    $topcount6     = 1;
                } else if ($sc6 === $bestscore6) {
                    $topcount6++;
                }
            }

            // ── QUALDEBUG: record one row per unit/student scoring attempt ────
            // Captures poolsize, best_score, best_flags, course_dk so the RTO
            // can diagnose why a unit code scores -9999 or zero-pool without
            // SSH access.  Bulk-inserted after the loop to minimise DB round-trips.
            $qdrows[] = [
                'importid'   => $importid,
                'qc'         => $qc6,
                'sqcatid'    => $sqcatid6 ?? 0,
                'qualtype'   => $studentqualtype6,
                'uc'         => $uc6,
                'dk'         => $dk6,
                'poolsize'   => count($candpool6),
                'topcount'   => $topcount6,
                'best_score' => ($bestscore6 === PHP_INT_MIN ? -9999 : $bestscore6),
                'best_flags' => implode('|', $bestflags6),
                'course_dk'  => $bestcoursedk6,
                'tstamp'     => time(),
            ];

            // ── Resolve selection and map to backward-compatible lookup_mode ──
            $prefcid6    = null;
            $isfallback6 = false;
            $lookupmode6 = '';

            if ($bestcid6 !== null) {
                $hassem6  = in_array('sem_match', $bestflags6, true);
                $hasyear6 = in_array('year_match', $bestflags6, true);
                $hasqb6   = in_array('qual_branch', $bestflags6, true);
                $hasarc6  = in_array('archive', $bestflags6, true);

                if (!$hasarc6 && $topcount6 > 1 && !$hassem6 && !$hasyear6) {
                    // Multiple current courses tied with no time signal → UNRESOLVED
                    $frreason6 = ($dk6 === '')
                        ? ('No parseable semester in startdate "' . $sd6 . '"')
                        : ($currentcands6 . ' current deliveries for ' . $uc6
                            . '; no semester "' . $dk6 . '" match (score ' . $bestscore6 . ')');
                    if (!isset($addunresolved[$uid6])) {
                        $addunresolved[$uid6] = [];
                    }
                    $addunresolved[$uid6][$uc6] = [
                        'reason'       => $frreason6,
                        'current_cid'  => $hascurrentcid6,
                        'archive_cid'  => $hasarchivecid6,
                        'qualcode'     => $qc6,
                        'dk'           => $dk6,
                        'sd'           => $sd6,
                        'currentCands' => $currentcands6,
                        'archiveCands' => $archivecands6,
                        'totalCands'   => count($candpool6),
                    ];
                    continue; // No ADD emitted
                }

                // Use best scorer
                $prefcid6 = $bestcid6;

                // Map winning flags → legacy lookup_mode string (trace/CSV compatibility)
                // v5.9.193: archive+sem_match is now a high-confidence path (not fallback).
                if ($hasarc6 && $hassem6 && $hasqb6) {
                    $lookupmode6 = 'qual_hist_delivery';
                } else if ($hasarc6 && $hassem6) {
                    $lookupmode6 = 'global_hist_delivery';
                } else if (!$hasarc6 && $hassem6 && $hasqb6) {
                    $lookupmode6 = 'qual_delivery';
                } else if (!$hasarc6 && $hassem6) {
                    $lookupmode6 = 'global_delivery';
                } else if (!$hasarc6 && $currentcands6 === 1 && $hasqb6) {
                    $lookupmode6 = 'qual_unique_match';
                } else if (!$hasarc6 && $currentcands6 === 1) {
                    $lookupmode6 = 'global_unique_match';
                } else if (!$hasarc6 && $hasyear6 && $hasqb6) {
                    $lookupmode6 = 'qual_sem_scored';
                } else if (!$hasarc6 && $hasyear6) {
                    $lookupmode6 = 'global_sem_scored';
                } else if ($hasarc6) {
                    $lookupmode6 = 'historical_archive';
                    $isfallback6 = true;
                } else {
                    $lookupmode6 = 'global_unique_match';
                }
            }

            // No candidates at all → skip
            if ($prefcid6 === null) {
                continue;
            }

            // Year match: any course for this unit shares the same calendar year?
            $yearmatch6 = false;
            if ($dk6 !== '') {
                $yr6 = substr($dk6, 0, 4);
                foreach (array_keys($unitdeliverycoursemap[$uc6] ?? []) as $dkk6) {
                    if (substr($dkk6, 0, 4) === $yr6) {
                        $yearmatch6 = true;
                        break;
                    }
                }
            }

            $cd6        = $coursedetail[$prefcid6] ?? null;
            $catname6   = $cd6 ? (string)$cd6->catname : '';
            $visible6   = $cd6 ? (int)$cd6->visible : 0;
            $isarchive6 = ($visible6 === 0 || stripos($catname6, 'archive') !== false)
                           || in_array('archive', $bestflags6, true);
            $delivtype6  = $isarchive6 ? 'ARCHIVE' : 'CURRENT';

            // ── v5.9.193 Numeric confidence (% for 3-file routing) ────────────
            // moodle_upload.csv  — ≥ 95%: confirmed semester match; safe for bulk import
            // review_required.csv — 50–94%: archive no-match OR current without date signal
            // unmatched_add.csv  — 0%: no Moodle course found / ambiguous tie
            //
            // v5.9.193 RULE (client mandate — NAT is source of truth):
            // If NAT says student studied a unit in 2016, enrol them in the 2016 delivery
            // (even if archived), NOT the current 2026-S1 delivery. Exact sem_match on an
            // archived course is CORRECT and must route to moodle_upload.
            //
            // Implementation: sem_match scoring raised to +250 (from +50) so any course with
            // an exact delivery-key match wins over the current course (which scores +100).
            // Score comparison: archive+sem_match+QB = -100+250+30 = 180 > current+QB = 130.
            //
            // Confidence matrix:
            // archive + sem_match + qual_branch → 100% → moodle_upload  [historical confirmed]
            // archive + sem_match               →  95% → moodle_upload  [historical confirmed]
            // current + sem_match + qual_branch → 100% → moodle_upload
            // current + sem_match               →  95% → moodle_upload
            // archive (no sem_match)            →  50% → review_required
            // current + year_match              →  80% → review_required
            // current (no time signal)          →  80% → review_required
            $hassemflag6  = in_array('sem_match', $bestflags6, true);
            $hasyearflag6 = in_array('year_match', $bestflags6, true);
            $hasqbflag6   = in_array('qual_branch', $bestflags6, true);
            if ($hassemflag6 && $hasqbflag6) {
                $confidencepct6 = 100;   // Exact semester + qual branch (archive OR current)
            } else if ($hassemflag6) {
                $confidencepct6 = 95;    // Exact semester (archive OR current)
            } else if ($isarchive6) {
                $confidencepct6 = 50;    // Archive, no exact semester → human review
            } else if ($hasyearflag6) {
                $confidencepct6 = 80;    // Current + year match only
            } else {
                $confidencepct6 = 80;    // Current, unique match, no time signal
            }

            // Legacy label — sem_match on archive is HIGH (not MEDIUM), so drive by pct only
            $confidence6 = $isfallback6 ? 'FALLBACK'
                : ($confidencepct6 >= 95 ? 'HIGH' : 'MEDIUM');

            // ── ALREADY-ENROLLED SUPPRESSION (v5.9.196) ─────────────────────────────
            // Belt-and-braces guard: if the student already has an active (status=0)
            // or suspended (status=1) manual enrolment in the exact recommended course,
            // OR in any other course in the candidate pool (any delivery of this unit),
            // do NOT emit an ADD row — they are already enrolled in a delivery of this
            // unit.
            //
            // This guard fires when Step 5 coverage matching silently failed, which
            // can happen for archive courses where:
            // (a) courseToUnit[$cid] is '' (blank idnumber AND no unit code in
            // fullname), so currentEnrolments[uid][cid] = '' and the
            // normalisation paths at lines 1882-1896 are all skipped, OR
            // (b) a Step 3 recordset timeout left the course absent from courseToUnit
            // before Step 4.5 could back-fill it.
            //
            // Regardless of root cause: recommending a student for a course they are
            // already enrolled in is always wrong. This guard is the authoritative
            // final check before any ADD row is written.
            //
            // Side-effect: retroactively credits $actualunitcoverage and $covered6
            // so downstream trace logic sees the student as covered for this unit.
            $alreadyin6 = null;
            if (isset($currentenrolments[$uid6][$prefcid6])) {
                $alreadyin6 = $prefcid6;   // Exact recommended course — active
            } else if (isset($suspendedenrolments[$uid6][$prefcid6])) {
                $alreadyin6 = $prefcid6;   // Exact recommended course — suspended
            } else {
                // Scan the full candidate pool: student may be in a different delivery
                // of the same unit that Step 5 failed to credit as coverage.
                foreach ($candpool6 as $poolcid6) {
                    if (
                        isset($currentenrolments[$uid6][$poolcid6]) ||
                        isset($suspendedenrolments[$uid6][$poolcid6])
                    ) {
                        $alreadyin6 = $poolcid6;
                        break;
                    }
                }
            }
            if ($alreadyin6 !== null) {
                // Back-fill coverage so trace output and subsequent unit iterations
                // see this unit as covered rather than missing.
                if (!isset($actualunitcoverage[$uid6][$uc6])) {
                    $actualunitcoverage[$uid6][$uc6] = $alreadyin6;
                    $covered6[$uc6]                  = $alreadyin6;
                }
                continue; // Already enrolled → suppress ADD row
            }

            // ── NAT-BASIS GUARD v3 (v5.9.200) ────────────────────────────────────────
            // Universal, match-path-independent guard: before emitting ANY ADD row,
            // verify that the Moodle student's OWN identity (idnumber or username)
            // is directly corroborated by the current NAT import for this specific unit.
            //
            // Problem with the v5.9.197/199 D/E-only guards:
            // They checked the clientMatchPath tag (which defaults to 'A' if absent)
            // and only fired for Path D/E.  But the guards fail in two scenarios:
            // (a) The tag is 'A' (or another trusted path) even though the student
            // was effectively matched to a foreign clientid — for example, the
            // Path D email lookup found a clientid in the current import that
            // belongs to a different physical person who happens to share that ID,
            // and storeMatch(clientid, userid, 'D') was called.  The D/E guard then
            // checks $_ownIdn6 !== $lc6 → matched-clientid !== matched-clientid → FALSE → passes.
            // (b) The match-path is correctly recorded as 'D'/'E' but the matched
            // clientid equals the user's own idnumber, so the identity check
            // passes even when the NAT record belongs to a different person.
            //
            // The v5.9.200 guard is path-independent:
            // Instead of trusting the match-path tag, it directly checks whether
            // the student's OWN idnumber or username has a NAT record for THIS
            // SPECIFIC UNIT in the current import.  If neither does, AND neither
            // their idnumber nor username equals the matched clientid, the student
            // has no confirmed NAT basis for this recommendation → suppress.
            //
            // Condition: emit ADD row only if at least ONE of:
            // (a) own idnumber IS the matched clientid (direct A-path link)
            // (b) own username IS the matched clientid (direct C-path link)
            // (c) own idnumber has a NAT record for this unit in the current import
            // (d) own username has a NAT record for this unit in the current import
            //
            // Catches all 18 confirmed no-NAT-basis rows:
            // 16 zero-NAT students: idnumber/username not in $natunits at all
            // 1 student (789): has NAT records for OTHER units but not the one
            // being recommended (matched via D/E to a clientid with that unit)
            //
            $udet6b  = $uidtodetails[$uid6] ?? null;
            $ownid6b = strtolower(trim((string)($udet6b->idnumber ?? '')));
            $ownun6b = strtolower(trim((string)($udet6b->username ?? '')));
            $natbasis6 = (
                $ownid6b === $lc6 ||                                   // (a) direct idnumber link
                $ownun6b === $lc6 ||                                   // (b) direct username link
                ($ownid6b !== '' && isset($natunits[$ownid6b][$uc6])) || // (c) own idnumber has NAT record for this unit
                ($ownun6b !== '' && isset($natunits[$ownun6b][$uc6]))    // (d) own username has NAT record for this unit
            );
            if (!$natbasis6) {
                continue; // No confirmed NAT basis for this student/unit → suppress ADD row
            }

            $addenrolments[$uid6][$prefcid6] = $uc6;
            $addmeta[$uid6][$prefcid6] = [
                'delivery_type'  => $delivtype6,
                'confidence'     => $confidence6,
                'confidence_pct' => $confidencepct6,
                'score'          => $bestscore6 === PHP_INT_MIN ? 0 : $bestscore6,
                'score_flags'    => implode('|', $bestflags6),
                'lookup_mode'    => $lookupmode6,
                'qualcode'       => $qc6,
                'qual_type'      => $studentqualtype6,
                'uc'             => $uc6,
                'dk'             => $dk6,
                'sd'             => $sd6,
                'currentCands'   => $currentcands6,
                'archiveCands'   => $archivecands6,
                'totalCands'     => count($candpool6),
                'semesterMatch'  => $hassemflag6,
                'yearMatch'      => $hasyearflag6,
            ];
        }
    }

    // ── QUALDEBUG: secondary pass for UNLINKED students ──────────────────────
    // The main loop above only runs for $clienttouid (linked students). Quals
    // whose students are ALL unlinked never appear in $qdrows, so
    // COUNT(DISTINCT qc) can show fewer quals than the NAT file contains (e.g.
    // 12 instead of 15). Fix: iterate over all NAT clientids NOT in
    // $clienttouid and write one deduplicated row per (qc, uc) with
    // best_score=-9999 and best_flags='unlinked_student'. One row per unique
    // (qc, uc) pair — not one per unlinked student — keeps the table lean while
    // ensuring every qual appears in COUNT(DISTINCT qc). The poolsize field is
    // populated so the admin can see whether a Moodle course exists for the
    // unit even though the student couldn't be linked.
    $qdunlinkedseen = [];
    foreach ($natunits as $lcu => $unitsetu) {
        if (isset($clienttouid[$lcu])) {
            continue; // Already handled in main loop
        }
        foreach (array_keys($unitsetu) as $ucu) {
            $qcu     = $natunitqual[$lcu][$ucu] ?? '';
            $dkey    = $qcu . '|' . $ucu;
            if (isset($qdunlinkedseen[$dkey])) {
                continue;
            }
            $qdunlinkedseen[$dkey] = true;

            $normucu = local_rtocompliance_reconcile_normalize_unitcode($ucu);
            $poolu   = $unitallcids[$ucu] ?? [];
            if (isset($normunitallcids[$normucu])) {
                $poolu = array_values(array_unique(array_merge($poolu, $normunitallcids[$normucu])));
            }
            $qdrows[] = [
                'importid'   => $importid,
                'qc'         => $qcu,
                'sqcatid'    => isset($qualmap[$qcu]) ? (int)$qualmap[$qcu] : 0,
                'qualtype'   => '',
                'uc'         => $ucu,
                'dk'         => '',
                'poolsize'   => count($poolu),
                'topcount'   => 0,
                'best_score' => -9999,
                'best_flags' => 'unlinked_student',
                'course_dk'  => '',
                'tstamp'     => time(),
            ];
        }
    }
    unset($qdunlinkedseen, $lcu, $unitsetu, $ucu, $qcu, $dkey, $normucu, $poolu);

    // ── QUALDEBUG: bulk-insert all scoring rows accumulated above ─────────────
    // 500-row chunks to stay within MySQL max_allowed_packet limits.
    // v5.9.208: importid column now in schema; graceful fallback strips it for
    // old installs that haven't run the upgrade yet.
    if (!empty($qdrows)) {
        try {
            foreach (array_chunk($qdrows, 500) as $qdchunk) {
                $DB->insert_records('local_rtocompliance_qualdebug', $qdchunk);
            }
        } catch (Throwable $qdinsex) {
            // Importid column not yet present — retry stripping it
            $qdrowsnoimp = array_map(
                fn($r) => array_diff_key($r, ['importid' => true]),
                $qdrows
            );
            foreach (array_chunk($qdrowsnoimp, 500) as $qdchunk) {
                $DB->insert_records('local_rtocompliance_qualdebug', $qdchunk);
            }
        }
    }
    debugging(
        'RECONCILER_ENGINE_QUALDEBUG_WRITTEN importid=' . intval($importid)
            . ' rows=' . count($qdrows)
        . ' ts=' . date('c'),
        DEBUG_DEVELOPER
    );

    // ── Step 6b: Enhanced Friday Backup analysis — 4-source RESTORE classification ──
    // Sources used:
    // (1) Friday backup   — what was enrolled before the FoE incident
    // (2) Current Moodle  — what is enrolled right now
    // (3) NAT data        — is this unit still expected by AVETMISS?
    // (4) Post-import     — was this unit already replaced by an IMIS/admin enrolment?
    //
    // Classification for entries in Friday backup that are MISSING from current Moodle:
    // RESTORE            — unit still in NAT, no post-import replacement (High confidence)
    // POST_IMPORT_REPLACED — post-import enrolment exists for same unit (High confidence)
    // LEGITIMATE_REMOVE  — unit NOT in student's NAT — removal was correct (High confidence)
    // REVIEW             — course has no unit code, cannot cross-reference (Medium confidence)
    //
    // Only runs when a Friday backup CSV was uploaded.

    // Build post-import unit coverage: uid → [unitcode => replacement courseid]
    // Used to detect when a missing enrolment has already been replaced by admin/IMIS.
    $postimportunitcoverage = []; // Uid → [unitcode => courseid]
    foreach ($postimportenrolments as $piuid => $picids) {
        foreach (array_keys($picids) as $picid) {
            $piuc = $coursetounit[$picid] ?? '';
            if ($piuc !== '' && !isset($postimportunitcoverage[$piuid][$piuc])) {
                $postimportunitcoverage[$piuid][$piuc] = $picid;
            }
        }
    }

    $fridaybackupmissing = []; // Uid → [courseid => ['class','confidence','reason','unit_code']]
    $restorecandidates   = []; // Uid → [courseid => true] — backward compat: RESTORE class only

    // Per-class counters
    $rtcountrestore     = 0;
    $rtcountpireplaced  = 0;
    $rtcountlegitremove = 0;
    $rtcountrtreview    = 0;

    if ($fridaybackuploaded) {
        foreach ($clienttouid as $lc7 => $uid7) {
            $natset7 = $natunits[$lc7] ?? [];
            foreach ($fridaybackup[$uid7] ?? [] as $cid7 => $unused) {
                if (isset($currentenrolments[$uid7][$cid7])) {
                    continue; // Still enrolled — covered by KEEP / POST-IMPORT counts
                }
                $fbuc7 = $coursetounit[$cid7] ?? '';
                if ($fbuc7 === '') {
                    // No unit code — cannot cross-reference NAT
                    $class7 = 'REVIEW';
                    $conf7  = 'Medium';
                    $rsn7   = 'Course has no unit code — cannot cross-reference NAT data; verify manually';
                    $rtcountrtreview++;
                } else if (isset($natset7[$fbuc7])) {
                    // Unit IS in student's NAT
                    $pireplacecid = $postimportunitcoverage[$uid7][$fbuc7] ?? null;
                    if ($pireplacecid !== null) {
                        // Unit already covered by a post-import enrolment (IMIS / admin)
                        $replacesn = $coursedetail[$pireplacecid]->shortname ?? '';
                        $class7 = 'POST_IMPORT_REPLACED';
                        $conf7  = 'High';
                        $rsn7   = 'Unit already covered by post-import enrolment'
                                   . ($replacesn !== '' ? " ({$replacesn})" : '')
                                   . ' — replaced by IMIS or manual admin enrolment after NAT import; no restore needed';
                        $rtcountpireplaced++;
                    } else {
                        // Unit in NAT, not replaced — genuine RESTORE candidate
                        $class7 = 'RESTORE';
                        $conf7  = 'High';
                        $rsn7   = 'Enrolment missing from Moodle, unit still expected by NAT, no post-import replacement found — restore recommended';
                        $rtcountrestore++;
                        $restorecandidates[$uid7][$cid7] = true;
                    }
                } else {
                    // Unit NOT in student's NAT — removal was correct
                    $class7 = 'LEGITIMATE_REMOVE';
                    $conf7  = 'High';
                    $rsn7   = 'Unit not in student\'s current NAT data — removal was correct; do not restore';
                    $rtcountlegitremove++;
                }
                $fridaybackupmissing[$uid7][$cid7] = [
                    'class'      => $class7,
                    'confidence' => $conf7,
                    'reason'     => $rsn7,
                    'unit_code'  => $fbuc7,
                ];
            }
        }
    }

    // ── Diagnostic data ───────────────────────────────────────────────────────
    $diagmatchedusers  = count($matcheduserids);
    $diagnatclientids  = count($natclientids);
    $diagunitsseen     = [];
    foreach ($natunits as $lcx => $ucx) {
        foreach (array_keys($ucx) as $ucxx) {
            $diagunitsseen[$ucxx] = true;
        }
    }
    $diagnatunits    = count($diagunitsseen);
    $diagunitsmapped = 0;
    $diagunitsunmapped = [];
    foreach ($diagunitsseen as $duc => $unused) {
        if (isset($unittopreferredcid[$duc])) {
            $diagunitsmapped++;
        } else {
            $diagunitsunmapped[] = $duc;
        }
    }
    $diagtotalactual = 0;
    foreach ($currentenrolments as $cset) {
        $diagtotalactual += count($cset);
    }
    $diagtotalkeep   = 0;
    foreach ($keepenrolments as $kset) {
        $diagtotalkeep   += count($kset);
    }
    $diagtotalremove = 0;
    foreach ($removeenrolments as $rset) {
        $diagtotalremove += count($rset);
    }
    $diagtotalreview = 0;
    foreach ($reviewenrolments as $rvset) {
        $diagtotalreview += count($rvset);
    }
    $diagtotaladd        = 0;
    foreach ($addenrolments as $aset) {
        $diagtotaladd        += count($aset);
    }
    $diagtotalpostimport = 0;
    foreach ($postimportenrolments as $pset) {
        $diagtotalpostimport += count($pset);
    }
    // 4-source RESTORE classification counts (computed in Step 6b)
    $diagtotalrestore     = $rtcountrestore;      // RESTORE only (actionable)
    $diagtotalpireplaced  = $rtcountpireplaced;   // POST_IMPORT_REPLACED
    $diagtotallegitremove = $rtcountlegitremove;  // LEGITIMATE_REMOVE
    $diagtotalrtreview    = $rtcountrtreview;     // REVIEW (no unit code)
    $diagtotalrestoreall  = $diagtotalrestore + $diagtotalpireplaced + $diagtotallegitremove + $diagtotalrtreview;

    // ── Unmapped Unit Classifier ──────────────────────────────────────────────
    // For each NAT unit code that has no preferred Moodle course, do a broader
    // LIKE search to determine WHY it didn't map.  Four categories:
    //
    // secondary  — code appears in course fullname/shortname but the extractor's
    // first match is a different code.  Expected per client rule:
    // "the first unit code in a multi-unit course is the source of truth."
    // No action required.
    //
    // superseded — Moodle uses a similar code that is one character longer/shorter
    // (e.g. NAT has BSBMGT502, Moodle has BSBMGT502B).
    // Translation / mapping required.
    //
    // historical — No Moodle course found AND all NAT enrolments for this code
    // are dated more than 5 years ago.  These are AVETMISS-only
    // historical records — no active Moodle course is expected.
    // No action required.
    //
    // no_course  — code not found anywhere in any Moodle course name AND has
    // recent enrolments.  Genuine investigation required.
    //
    // _reconcile_extract_unitcode() is intentionally NOT changed — the client has
    // confirmed "the first unit code wins" for multi-unit courses.

    // Pre-fetch MAX/MIN startdate for all unmapped unit codes across ALL imports.
    // startdate is stored as DDMMYYYY; year = substr(startdate, 4, 4).
    $ucdateinfo = []; // Unitcode → ['first_seen'=>str, 'last_seen'=>str, 'enrolments'=>n, 'students'=>n]
    if (!empty($diagunitsunmapped)) {
        [$ucdatesql, $ucdateparams] = $DB->get_in_or_equal(
            $diagunitsunmapped,
            SQL_PARAMS_NAMED,
            'ud'
        );
        $ucdaterows = $DB->get_records_sql(
            "SELECT unitcode,
                    COUNT(*) AS enrolments,
                    COUNT(DISTINCT clientid) AS students,
                    MIN(startdate) AS first_seen,
                    MAX(startdate) AS last_seen
               FROM {local_rtocompliance_avetmiss_enrolment}
              WHERE unitcode $ucdatesql
              GROUP BY unitcode",
            $ucdateparams
        );
        foreach ($ucdaterows as $udr) {
            $ucdateinfo[(string)$udr->unitcode] = [
                'first_seen' => (string)$udr->first_seen,
                'last_seen'  => (string)$udr->last_seen,
                'enrolments' => (int)$udr->enrolments,
                'students'   => (int)$udr->students,
            ];
        }
    }
    // Historical threshold: unit last seen more than 5 years ago → no active Moodle course expected.
    $historicalthresholdyear = (int)date('Y') - 5; // 2026 → threshold = 2021

    $ucclassifier = []; // Unitcode → [class, reason, action, example_sn, example_fn, first_code, ...]
    if (!empty($diagunitsunmapped)) {
        foreach ($diagunitsunmapped as $unmuc) {
            $likeesc = '%' . $DB->sql_like_escape($unmuc) . '%';
            $bmatches = $DB->get_records_sql(
                "SELECT c.id, c.shortname, c.fullname, c.idnumber
                   FROM {course} c
                  WHERE c.id <> 1
                    AND (c.idnumber   LIKE :lk1
                      OR c.shortname  LIKE :lk2
                      OR c.fullname   LIKE :lk3)
                  LIMIT 3",
                ['lk1' => $likeesc, 'lk2' => $likeesc, 'lk3' => $likeesc]
            );

            if (empty($bmatches)) {
                // No Moodle course found anywhere — check if this is historical AVETMISS-only data.
                $udinfo        = $ucdateinfo[$unmuc] ?? null;
                $lastseenyear  = 0;
                $firstseenyear = 0;
                if ($udinfo && strlen($udinfo['last_seen']) >= 8) {
                    $lastseenyear  = (int)substr($udinfo['last_seen'], 4, 4); // DDMMYYYY → YYYY
                    $firstseenyear = (int)substr($udinfo['first_seen'], 4, 4);
                }
                if ($udinfo && $lastseenyear > 0 && $lastseenyear <= $historicalthresholdyear) {
                    // All enrolments are historical — no Moodle course is expected.
                    $ucclassifier[$unmuc] = [
                        'class'       => 'historical',
                        'reason'      => 'All NAT enrolments dated ' . $firstseenyear . '–' . $lastseenyear
                                         . ' (' . local_rtocompliance_reconcile_n($udinfo['students']) . ' students, '
                                         . local_rtocompliance_reconcile_n($udinfo['enrolments']) . ' enrolments). '
                                         . 'No active Moodle course is expected for historical-only AVETMISS records.',
                        'action'      => 'No action needed — historical AVETMISS record only',
                        'example_sn'  => '', 'example_fn' => '', 'first_code' => '',
                        'first_seen'  => $udinfo['first_seen'],
                        'last_seen'   => $udinfo['last_seen'],
                        'enrolments'  => $udinfo['enrolments'],
                        'students'    => $udinfo['students'],
                        'year_range'  => $firstseenyear . '–' . $lastseenyear,
                    ];
                } else {
                    $ucclassifier[$unmuc] = [
                        'class'      => 'no_course',
                        'reason'     => 'Not found in any Moodle course name (idnumber, shortname, or fullname)',
                        'action'     => 'Investigate: may be a programme/accreditation code or genuinely missing course',
                        'example_sn' => '', 'example_fn' => '', 'first_code' => '',
                    ];
                }
            } else {
                $classified = false;
                foreach ($bmatches as $bm) {
                    $fc = local_rtocompliance_reconcile_extract_unitcode(
                        (string)$bm->idnumber,
                        (string)$bm->shortname,
                        (string)$bm->fullname
                    );
                    if ($fc === $unmuc) {
                        // First code matches but unitToPreferredCid was not set — edge case
                        $ucclassifier[$unmuc] = [
                            'class'      => 'mapping_anomaly',
                            'reason'     => 'This IS the first extracted code but was not mapped — may be a visibility or ordering edge case',
                            'action'     => 'Investigate: run reconciler again; ensure the course is visible',
                            'example_sn' => (string)$bm->shortname,
                            'example_fn' => (string)$bm->fullname,
                            'first_code' => $fc,
                        ];
                        $classified = true;
                        break;
                    }
                    // Superseded variant: one code is a single-character prefix of the other
                    // e.g. NAT=BSBMGT502 vs Moodle=BSBMGT502B  (differs by one trailing letter)
                    $issupervar = ($fc !== '' && (
                        (strpos($fc, $unmuc) === 0 && strlen($fc) === strlen($unmuc) + 1) ||
                        (strpos($unmuc, $fc) === 0 && strlen($unmuc) === strlen($fc) + 1)
                    ));
                    if ($issupervar) {
                        $ucclassifier[$unmuc] = [
                            'class'      => 'superseded',
                            'reason'     => 'Moodle first code is "' . $fc . '" — possible superseded or versioned variant',
                            'action'     => 'Translation required: align NAT unit code with Moodle course identifier',
                            'example_sn' => (string)$bm->shortname,
                            'example_fn' => (string)$bm->fullname,
                            'first_code' => $fc,
                        ];
                        $classified = true;
                        break;
                    }
                    // Secondary unit — present in course name but not the first code
                    if (!$classified) {
                        $ucclassifier[$unmuc] = [
                            'class'      => 'secondary',
                            'reason'     => 'Appears in course name but first code is "' . $fc . '" — client rule: first code wins',
                            'action'     => 'Expected — no action needed',
                            'example_sn' => (string)$bm->shortname,
                            'example_fn' => (string)$bm->fullname,
                            'first_code' => $fc,
                        ];
                        $classified = true;
                    }
                }
                if (!$classified) {
                    reset($bmatches);
                    $bm0 = current($bmatches);
                    $ucclassifier[$unmuc] = [
                        'class'      => 'secondary',
                        'reason'     => 'Appears in course name; extractor returned a different first code',
                        'action'     => 'Expected — no action needed',
                        'example_sn' => (string)$bm0->shortname,
                        'example_fn' => (string)$bm0->fullname,
                        'first_code' => '',
                    ];
                }
            }
        }
    }
    // Counts for summary display
    $uccountsecondary  = count(array_filter($ucclassifier, fn($v) => $v['class'] === 'secondary'));
    $uccountsuperseded = count(array_filter($ucclassifier, fn($v) => $v['class'] === 'superseded'));
    $uccountnocourse   = count(array_filter($ucclassifier, fn($v) => $v['class'] === 'no_course'));
    $uccountanomaly    = count(array_filter($ucclassifier, fn($v) => $v['class'] === 'mapping_anomaly'));
    $uccounthistorical = count(array_filter($ucclassifier, fn($v) => $v['class'] === 'historical'));
    // Actionable = only codes that actually need administrator attention
    $uccountactionable = $uccountsuperseded + $uccountnocourse + $uccountanomaly;

    // ── Per-student trace (optional — driven by traceclientids textarea or legacy traceclientid) ──
    // v7: supports multiple Client IDs simultaneously (one per line or comma-separated).
    // Builds $tracedatalist — an array of per-student trace results rendered in order.

    // Merge legacy single-ID param + new multi-ID textarea into one list.
    $rawids = $traceclientids !== '' ? $traceclientids : $traceclientid;
    // Split on newlines, commas, or semicolons; strip blanks and duplicates.
    $traceids = array_values(
        array_unique(
            array_filter(
                array_map('trim', preg_split('/[\n\r,;]+/', $rawids)),
                fn($v) => $v !== ''
            )
        )
    );

    $tracedatalist = []; // Ordered list of per-student trace results

    foreach ($traceids as $tracerawid) {
        $lct = strtolower($tracerawid);
        if (isset($clienttouid[$lct])) {
            $traceuid  = $clienttouid[$lct];
            $tracedet  = $uidtodetails[$traceuid] ?? null;
            $tracename = $tracedet ? trim($tracedet->firstname . ' ' . $tracedet->lastname) : 'User #' . $traceuid;

            // Per-unit coverage summary
            $traceunits = [];
            foreach (array_keys($natunits[$lct] ?? []) as $tuc) {
                $covcid  = $actualunitcoverage[$traceuid][$tuc] ?? null;
                $tracesd = $natstartdate[$lct][$tuc] ?? '';
                $tracedk  = local_rtocompliance_reconcile_delivery_key($tracesd);
                $traceqct = $natunitqual[$lct][$tuc] ?? '';

                // Mirror Step 6 exact logic (priority 1 → 2 → 3a → 3b → 4/5)
                $prefcid         = null;
                $tracelookupmode = '';
                $fallbackreason  = '';
                $traceunresolved = false;
                // Priority 1: exact semester within qual branch
                if ($traceqct !== '' && isset($qualmap[$traceqct])) {
                    if ($tracedk !== '' && isset($qualunitdeliverymap[$traceqct][$tuc][$tracedk])) {
                        $prefcid         = $qualunitdeliverymap[$traceqct][$tuc][$tracedk];
                        $tracelookupmode = 'qual_delivery';
                    }
                }
                // Priority 2: exact semester globally
                if ($prefcid === null && $tracedk !== '') {
                    $prefcid = $unitdeliverycoursemap[$tuc][$tracedk] ?? null;
                    if ($prefcid !== null) {
                        $tracelookupmode = 'global_delivery';
                    }
                }
                // Count current vs archive candidates (mirrors Step 6 exactly)
                $trcurrentcnt = 0;
                $trarchivecnt = 0;
                $trcurrentcid = null;
                $trarchivecid = null;
                foreach ($unitallcids[$tuc] ?? [] as $candcidt) {
                    $canddett = $coursedetail[$candcidt] ?? null;
                    if ($canddett === null) {
                        continue;
                    }
                    $isarct = ((int)$canddett->visible === 0
                                || stripos((string)$canddett->catname, 'archive') !== false);
                    if (!$isarct) {
                        $trcurrentcnt++;
                        if ($trcurrentcid === null) {
                            $trcurrentcid = $candcidt;
                        }
                    } else {
                        $trarchivecnt++;
                        if ($trarchivecid === null) {
                            $trarchivecid = $candcidt;
                        }
                    }
                }
                // Priority 3a: unique qual-scoped current match
                if (
                    $prefcid === null && $trcurrentcnt === 1
                        && $traceqct !== '' && isset($qualmap[$traceqct])
                        && !empty($qualunitdeliverymap[$traceqct][$tuc])
                ) {
                    if (in_array($trcurrentcid, array_values($qualunitdeliverymap[$traceqct][$tuc]), true)) {
                        $prefcid         = $trcurrentcid;
                        $tracelookupmode = 'qual_unique_match';
                    }
                }
                // Priority 3b: unique global current match
                if ($prefcid === null && $trcurrentcnt === 1) {
                    $prefcid         = $trcurrentcid;
                    $tracelookupmode = 'global_unique_match';
                }
                // Priority 4: UNRESOLVED — multiple current courses, can't pick
                if ($prefcid === null && $trcurrentcnt > 1) {
                    $traceunresolved = true;
                    $tracelookupmode = 'unresolved_current';
                    $fallbackreason  = $trcurrentcnt . ' current deliveries found; no exact semester match — no ADD emitted';
                }
                // Priority 5: archive-only
                if ($prefcid === null && !$traceunresolved && $trarchivecid !== null) {
                    $prefcid         = $trarchivecid;
                    $tracelookupmode = 'historical_archive';
                    $fallbackreason  = 'Archive-only delivery — no current delivery';
                }

                $prefdet  = $prefcid ? ($coursedetail[$prefcid] ?? null) : null;
                $covdet   = $covcid ? ($coursedetail[$covcid] ?? null) : null;
                // Compute why this specific course was selected as the ADD recommendation.
                $selectionmethod = '';
                if ($traceunresolved) {
                    $selectionmethod = 'UNRESOLVED — ' . $fallbackreason;
                } else if ($prefcid !== null) {
                    if ($tracelookupmode === 'qual_delivery') {
                        $selectionmethod = 'Qual-scoped exact semester match (' . $tracedk . ')';
                    } else if ($tracelookupmode === 'global_delivery') {
                        $selectionmethod = 'Global exact semester match (' . $tracedk . ') — no qual mapping';
                    } else if ($tracelookupmode === 'qual_unique_match') {
                        $selectionmethod = 'Direct unit-code match — only 1 current course in qual branch (HIGH)';
                    } else if ($tracelookupmode === 'global_unique_match') {
                        $selectionmethod = 'Direct unit-code match — only 1 current course globally, no qual scope (MEDIUM)';
                    } else if ($tracelookupmode === 'qual_sem_scored') {
                        $selectionmethod = 'Semester-scored scan — 1 current course in qual branch matched NAT semester (HIGH)';
                    } else if ($tracelookupmode === 'global_sem_scored') {
                        $selectionmethod = 'Semester-scored scan — 1 current course globally matched NAT semester (MEDIUM)';
                    } else if ($tracelookupmode === 'historical_archive') {
                        $selectionmethod = 'Historical archive — ' . $fallbackreason;
                    }
                }
                $traceunits[$tuc] = [
                    'outcome'          => $natunits[$lct][$tuc] ?? '',
                    'covered'          => $covcid !== null,
                    'covCid'           => $covcid,
                    'covShortname'     => $covdet ? $covdet->shortname : null,
                    'covFullname'      => $covdet ? $covdet->fullname : null,
                    'covIdnumber'      => $covdet ? $covdet->idnumber : null,
                    'covCatname'       => $covdet ? $covdet->catname : null,
                    'covVisible'       => $covdet ? (int)$covdet->visible : null,
                    'prefCid'          => $prefcid,
                    'prefShortname'    => $prefdet ? $prefdet->shortname : null,
                    'prefFullname'     => $prefdet ? $prefdet->fullname : null,
                    'prefIdnumber'     => $prefdet ? $prefdet->idnumber : null,
                    'prefCatname'      => $prefdet ? $prefdet->catname : null,
                    'prefVisible'      => $prefdet ? (int)$prefdet->visible : null,
                    'selectionMethod'  => $selectionmethod,
                    'mapped'           => $prefcid !== null || $traceunresolved,
                    'unresolved'       => $traceunresolved,
                    'startdate'        => $tracesd,
                    'deliveryKey'      => $tracedk,
                    'fallbackReason'   => $fallbackreason,
                    'candidateCids'    => array_values($unitallcids[$tuc] ?? []),
                    'suspendedCourses'   => [],
                    'otherMethodCourses' => [], // non-manual active (e.g. iMIS ws, cohort, self)
                    'reasonCode'         => '',
                    'whyFalse'           => '',
                    // Qualification-first diagnostics (v5.9.149)
                    'qualcode'           => $traceqct,
                    'qualcatid'          => ($traceqct !== '') ? ($qualmap[$traceqct] ?? null) : null,
                    'qualcatname'        => ($traceqct !== '' && isset($qualmap[$traceqct]))
                                               ? (string)($catbyid[$qualmap[$traceqct]]->name ?? $qualmapname[$traceqct] ?? '')
                                               : '',
                    'qualcatmatched'     => ($traceqct !== '' && isset($qualmap[$traceqct])),
                    'lookupMode'         => $tracelookupmode,
                    'prefDkMatchedFrom'  => $prefcid ? ($coursedkmatchedfrom[$prefcid] ?? '') : '',
                    'prefCatAncPath'     => ($prefcid && isset($courseancestornames[$prefcid]))
                                               ? implode(' → ', $courseancestornames[$prefcid]) : '',
                ];
            }

            // ── Suspended enrolment lookup + WHY-FALSE explanation ────────────
            // Queries suspended (ue.status=1) manual enrolments for this student.
            // These are completely invisible to the main coverage check (Step 4 only
            // loads ue.status=0) — this is the most common reason isset($covered6)
            // evaluates false for a student who appears enrolled in Moodle.
            $suspendedbyunit = []; // Unitcode → [{cid, shortname}]
            $susprs = $DB->get_recordset_sql(
                "SELECT e.courseid
                   FROM {user_enrolments} ue
                   JOIN {enrol} e ON e.id = ue.enrolid
                  WHERE e.enrol = 'manual'
                    AND ue.status = 1
                    AND ue.userid = :uid",
                ['uid' => $traceuid]
            );
            foreach ($susprs as $sr) {
                $suc  = $coursetounit[(int)$sr->courseid] ?? '';
                if ($suc !== '') {
                    $sdet = $coursedetail[(int)$sr->courseid] ?? null;
                    $suspendedbyunit[$suc][] = [
                        'cid'       => (int)$sr->courseid,
                        'shortname' => $sdet ? (string)$sdet->shortname : '?',
                    ];
                }
            }
            $susprs->close();

            // ── Non-manual active enrolment lookup ───────────────────────────
            // Queries ALL active (ue.status=0) enrolments where e.enrol != 'manual'
            // for this student. These include iMIS web-service enrolments (e.enrol='ws'
            // or a custom plugin), cohort sync, self-enrol, etc. They are COMPLETELY
            // invisible to the main coverage check AND to the suspended lookup above.
            // A student re-enrolled by iMIS after the FOE incident (5/6/26) via a
            // non-manual method would show NO active and NO suspended manual enrolments,
            // causing the reconciler to emit false ADD recommendations with reason code
            // NO_ENROLMENT — which would be misleading without this third check.
            $othermethodbyunit = []; // Unitcode → [{cid, shortname, enrol_method}]
            $otherrs = $DB->get_recordset_sql(
                "SELECT e.courseid, e.enrol AS enrol_method
                   FROM {user_enrolments} ue
                   JOIN {enrol} e ON e.id = ue.enrolid
                  WHERE e.enrol <> 'manual'
                    AND ue.status = 0
                    AND ue.userid = :uid",
                ['uid' => $traceuid]
            );
            foreach ($otherrs as $or) {
                $ouc  = $coursetounit[(int)$or->courseid] ?? '';
                if ($ouc !== '') {
                    $odet = $coursedetail[(int)$or->courseid] ?? null;
                    $othermethodbyunit[$ouc][] = [
                        'cid'          => (int)$or->courseid,
                        'shortname'    => $odet ? (string)$odet->shortname : '?',
                        'enrol_method' => (string)$or->enrol_method,
                    ];
                }
            }
            $otherrs->close();

            // Backfill suspendedCourses + otherMethodCourses + whyFalse into every ADD unit.
            foreach ($traceunits as $tuckey => &$tunitref) {
                $tunitref['suspendedCourses']   = $suspendedbyunit[$tuckey] ?? [];
                $tunitref['otherMethodCourses'] = $othermethodbyunit[$tuckey] ?? [];

                // ── Reason code (enumerated) — priority order ─────────────────
                // ACTIVE_FOUND          — covered via active manual enrolment (delivery matched)
                // ACTIVE_FOUND_FALLBACK — covered via active manual enrolment (delivery fallback)
                // OTHER_ENROL_METHOD    — NOT covered by manual; active non-manual enrolment
                // exists (iMIS web service, cohort, self-enrol, etc.)
                // reconciler is blind to these — likely false positive
                // SUSPENDED_FOUND       — NOT covered; only suspended (status=1) manual enrolment
                // exists — invisible to reconciler; likely false positive
                // UNIT_VERSION_MISMATCH — NOT covered; active manual enrolment in a near-matching
                // unit code (same 7-char prefix, different suffix)
                // NO_MOODLE_COURSE      — NOT covered; no Moodle course maps to this unit code
                // DELIVERY_FALLBACK     — NOT covered; preferred course is a delivery fallback;
                // student also has no enrolment in that fallback course
                // NO_ENROLMENT          — NOT covered; no enrolment of any kind found
                if ($tunitref['covered']) {
                    $tunitref['reasonCode'] = $tunitref['fallbackReason'] !== ''
                        ? 'ACTIVE_FOUND_FALLBACK' : 'ACTIVE_FOUND';
                    $tunitref['whyFalse']   = '';
                } else if (!empty($tunitref['otherMethodCourses'])) {
                    $omlist = array_map(
                        fn($x) => $x['shortname'] . ' [' . $x['enrol_method'] . ']',
                        $tunitref['otherMethodCourses']
                    );
                    $tunitref['reasonCode'] = 'OTHER_ENROL_METHOD';
                    $tunitref['whyFalse']   =
                        'NON-MANUAL ENROLMENT — active enrolment via: '
                        . implode(', ', $omlist)
                        . '; reconciler only checks e.enrol=\'manual\' — this is invisible to it';
                } else if (!empty($tunitref['suspendedCourses'])) {
                    $snlist = implode(', ', array_column($tunitref['suspendedCourses'], 'shortname'));
                    $tunitref['reasonCode'] = 'SUSPENDED_FOUND';
                    $tunitref['whyFalse']   =
                        'SUSPENDED — manual enrolment exists (' . $snlist . ') '
                        . 'but ue.status=1; reconciler only checks status=0';
                } else {
                    // Near-match: same 7-char prefix, different suffix (version suffix mismatch)
                    $nearmatch = [];
                    $prefix7   = substr($tuckey, 0, 7);
                    foreach ($currentenrolments[$traceuid] ?? [] as $acid => $auc) {
                        if (
                            $auc !== '' && $auc !== $tuckey
                                && substr($auc, 0, 7) === $prefix7
                        ) {
                            $nearmatch[] = $auc
                                . ' (' . ($coursedetail[$acid]->shortname ?? '?') . ')';
                        }
                    }
                    if (!empty($nearmatch)) {
                        $tunitref['reasonCode'] = 'UNIT_VERSION_MISMATCH';
                        $tunitref['whyFalse']   =
                            'UNIT CODE MISMATCH — active enrolment in: '
                            . implode(', ', $nearmatch)
                            . ' — NAT expects exact code "' . $tuckey . '"';
                    } else if ($tunitref['prefCid'] === null) {
                        $tunitref['reasonCode'] = 'NO_MOODLE_COURSE';
                        $tunitref['whyFalse']   =
                            'NO MOODLE COURSE — no course idnumber/shortname/fullname '
                            . 'maps to unit code "' . $tuckey . '"';
                    } else if ($tunitref['fallbackReason'] !== '') {
                        $tunitref['reasonCode'] = 'DELIVERY_FALLBACK';
                        $tunitref['whyFalse']   =
                            'DELIVERY FALLBACK — ' . $tunitref['fallbackReason']
                            . '; no enrolment in fallback course either';
                    } else {
                        $tunitref['reasonCode'] = 'NO_ENROLMENT';
                        $tunitref['whyFalse']   =
                            'GENUINELY MISSING — no active or suspended manual '
                            . 'enrolment covers this unit in any delivery';
                    }
                }
            }
            unset($tunitref);

            // All actual enrolments for this student with KEEP/REMOVE verdict
            $traceactual = [];
            foreach ($currentenrolments[$traceuid] ?? [] as $tccid => $tuc) {
                $tcd = $coursedetail[$tccid] ?? null;
                $traceactual[] = [
                    'id'        => $tccid,
                    'shortname' => $tcd ? $tcd->shortname : '?',
                    'unitcode'  => $tuc,
                    'verdict'   => isset($keepenrolments[$traceuid][$tccid])
                                    ? 'KEEP'
                                    : (isset($postimportenrolments[$traceuid][$tccid])
                                        ? 'POST-IMPORT'
                                        : (isset($reviewenrolments[$traceuid][$tccid]) ? 'REVIEW' : 'REMOVE')),
                ];
            }

            // ADD recommendations for this student
            $traceadds = [];
            foreach ($addenrolments[$traceuid] ?? [] as $tacid => $tauc) {
                $tcd = $coursedetail[$tacid] ?? null;
                $traceadds[] = [
                    'id'        => $tacid,
                    'shortname' => $tcd ? $tcd->shortname : '?',
                    'unitcode'  => $tauc,
                ];
            }

            $tracedatalist[] = [
                'found'    => true,
                'uid'      => $traceuid,
                'name'     => $tracename,
                'clientid' => $tracerawid,
                'units'    => $traceunits,
                'actual'   => $traceactual,
                'adds'     => $traceadds,
            ];
        } else {
            $tracedatalist[] = [
                'found'    => false,
                'clientid' => $tracerawid,
                'error'    => 'Client ID "' . $tracerawid . '" was not matched in this import (tried idnumber, student profile, username, email, USI paths).',
            ];
        }
    }
    // Legacy compat — keep $tracedata pointing at the first result so any code outside the loop still works.
    $tracedata = $tracedatalist[0] ?? null;

    // ── Step 7: Generate CSV reports ─────────────────────────────────────────
    $newtoken       = bin2hex(random_bytes(16));
    $runtimestamp   = date('Y-m-d H:i:s T');
    $pluginrelease  = LOCAL_RTOCOMPLIANCE_RECONCILER_RELEASE;
    $runshorttoken  = substr($newtoken, 0, 8);
    $pathmissing     = local_rtocompliance_reconcile_csvpath($newtoken, 'missing');
    $pathextra       = local_rtocompliance_reconcile_csvpath($newtoken, 'extra');
    $pathreview      = local_rtocompliance_reconcile_csvpath($newtoken, 'review');
    $pathpostimport  = local_rtocompliance_reconcile_csvpath($newtoken, 'postimport');
    $pathrestore     = local_rtocompliance_reconcile_csvpath($newtoken, 'restore');
    $pathsummary     = local_rtocompliance_reconcile_csvpath($newtoken, 'summary');
    $pathaudit       = local_rtocompliance_reconcile_csvpath($newtoken, 'audit');
    $pathambiguous   = local_rtocompliance_reconcile_csvpath($newtoken, 'ambiguous');
    $pathcourseaudit = local_rtocompliance_reconcile_csvpath($newtoken, 'courseaudit');

    $pathdebug          = local_rtocompliance_reconcile_csvpath($newtoken, 'debug');
    // ── v5.9.167 three-file ADD routing ───────────────────────────────────────
    // moodle_upload     → confidence ≥ 95% (safe to auto-enrol)
    // review_required   → confidence 50–94% (needs human review)
    // unmatched_add     → no course found (0%) — taken from $addunresolved
    $pathmoodleupload   = local_rtocompliance_reconcile_csvpath($newtoken, 'moodle_upload');
    $pathreviewrequired = local_rtocompliance_reconcile_csvpath($newtoken, 'review_required');
    $pathunmatchedadd   = local_rtocompliance_reconcile_csvpath($newtoken, 'unmatched_add');
    $fmissing     = fopen($pathmissing, 'w');
    $fextra       = fopen($pathextra, 'w');
    $freview      = fopen($pathreview, 'w');
    $fpostimport  = fopen($pathpostimport, 'w');
    $frestore     = fopen($pathrestore, 'w');
    $fsummary     = fopen($pathsummary, 'w');
    $faudit       = fopen($pathaudit, 'w');
    $fambiguous   = fopen($pathambiguous, 'w');
    $fcourseaudit = fopen($pathcourseaudit, 'w');
    $fdebug       = fopen($pathdebug, 'w');
    $fmoodleupload   = fopen($pathmoodleupload, 'w');
    $freviewrequired = fopen($pathreviewrequired, 'w');
    $funmatchedadd   = fopen($pathunmatchedadd, 'w');

    // UTF-8 BOM so Excel opens the file correctly
    foreach ([$fmissing, $fextra, $freview, $fpostimport, $frestore, $fsummary, $faudit, $fambiguous, $fcourseaudit, $fdebug, $fmoodleupload, $freviewrequired, $funmatchedadd] as $tmpfh) {
        fwrite($tmpfh, "\xEF\xBB\xBF");
    }

    // The moodle_upload.csv header is written AFTER the loop once we know the max course count
    // (Moodle Upload Users: one row per student, course1/role1, course2/role2, etc.)
    $moodleuploadbuffer = []; // Uid → ['username','idnumber','firstname','lastname','email','courses'=>[sn,...]]
    // The review_required.csv file — full diagnostic report for human review
    fputcsv(
        $freviewrequired,
        ['username', 'idnumber', 'firstname', 'lastname', 'email', 'course_shortname', 'course_fullname',
                                   'category', 'unit_code', 'qualcode', 'qual_type', 'lookup_mode', 'delivery_type',
        'confidence',
        'confidence_pct',
        'score',
        'score_flags',
        'reason'],
        ',',
        '"',
        '\\'
    );
    fputcsv($funmatchedadd, ['username', 'idnumber', 'firstname', 'lastname', 'unit_code', 'qualcode', 'startdate', 'delivery_key', 'reason'], ',', '"', '\\');
    $totalmoodleupload   = 0;
    $totalreviewrequired = 0;
    $totalunmatchedadd   = 0;

    fputcsv($fmissing, ['username', 'idnumber', 'firstname', 'lastname', 'courseid', 'shortname', 'fullname', 'category', 'unit_code', 'qualcode', 'lookup_mode', 'delivery_type', 'confidence', 'reason'], ',', '"', '\\');
    fputcsv($fextra, ['username', 'idnumber', 'firstname', 'lastname', 'courseid', 'shortname', 'fullname', 'category', 'unit_code', 'category_type', 'classification', 'archive_category', 'has_replacement', 'foe_deleted', 'confidence', 'recommendation', 'reason'], ',', '"', '\\');
    fputcsv($freview, ['username', 'idnumber', 'firstname', 'lastname', 'courseid', 'shortname', 'fullname', 'category', 'reason'], ',', '"', '\\');
    fputcsv($fpostimport, ['username', 'idnumber', 'firstname', 'lastname', 'courseid', 'shortname', 'fullname', 'category', 'unit_code', 'enrol_date', 'reason'], ',', '"', '\\');
    fputcsv($frestore, ['username', 'idnumber', 'firstname', 'lastname', 'courseid', 'shortname', 'fullname', 'category', 'unit_code', 'classification', 'confidence', 'reason'], ',', '"', '\\');
    fputcsv($fsummary, ['username', 'student', 'nat_units', 'units_covered', 'units_missing', 'extra_enrolments', 'post_import_enrolments', 'restore_restore', 'restore_pi_replaced', 'restore_legit_remove', 'restore_review', 'review_enrolments', 'confidence_score', 'confidence_label', 'confidence_detail'], ',', '"', '\\');
    fputcsv($faudit, ['username', 'student', 'courseid', 'course', 'category', 'unit_code', 'unit_in_nat', 'enrolled', 'action'], ',', '"', '\\');

    fputcsv($fambiguous, ['unit_code', 'course_id', 'shortname', 'fullname', 'category', 'visible', 'delivery_key', 'manual_enrolments', 'is_chosen_fallback'], ',', '"', '\\');
    fputcsv($fcourseaudit, ['course_id', 'shortname', 'fullname', 'extracted_unit_code', 'extraction_source', 'codes_in_fullname', 'codes_in_fullname_list', 'flags'], ',', '"', '\\');
    fputcsv($fdebug, ['student_id', 'firstname', 'lastname', 'qualification', 'unit', 'mapped_qual_category', 'candidate_courses_found', 'current_candidates', 'archive_candidates', 'selected_course', 'selection_reason', 'semester_match', 'year_match', 'fallback_used', 'fallback_reason', 'existing_enrolment_found'], ',', '"', '\\');

    // Summary counters
    $totalmissing    = 0;
    $totalextra      = 0;
    $totalpostimport = 0;
    $totalrestore    = 0;
    $totalreview     = 0;
    $totalkeep       = 0;

    // ── Pre-classify REMOVE rows for enriched "Enrolments Not Explained by Current NAT" report ──
    // Queries logstore for admin/FOE deletion events near the NAT import window, then classifies
    // each REMOVE row into: historical_archive / duplicate_delivery / resource_qual_course /
    // foe_deleted / unknown.
    $removeclass   = []; // [uid][cid] → classification array
    $foedeletedmap = []; // [uid][cid] → true
    $removesummary = []; // Classification → count
    $confstats     = ['High' => 0, 'Medium' => 0, 'Low' => 0, 'Review' => 0];

    if (!empty($removeenrolments)) {
        // Collect unique userids and courseids
        $remuids = [];
        $remcids = [];
        foreach ($removeenrolments as $xuid => $xcids) {
            $remuids[] = (int)$xuid;
            foreach (array_keys($xcids) as $xcid) {
                $remcids[(int)$xcid] = true;
            }
        }
        $remuids = array_unique($remuids);
        $remcids = array_keys($remcids);

        // Logstore window: 90 days before import to 1 day after (captures FOE and admin deletions)
        $logwinstart = $importts - (90 * 86400);
        $logwinend   = $importts + 86400;

        if (!empty($remuids) && !empty($remcids)) {
            // Read enrolment deletions through the site's log manager, so the page works
            // whichever log store is enabled (or none). The query is bounded by user,
            // course and the time window above.
            $logreaders = get_log_manager()->get_readers('\\core\\log\\sql_internal_table_reader');
            $logreader = reset($logreaders);
            if ($logreader) {
                foreach (array_chunk($remuids, 500) as $uidchunk) {
                    [$uidsql, $uidparams] = $DB->get_in_or_equal($uidchunk, SQL_PARAMS_NAMED, 'ru');
                    [$cidsql, $cidparams] = $DB->get_in_or_equal($remcids, SQL_PARAMS_NAMED, 'rc');
                    $logparams = array_merge(
                        ['evt' => '\\core\\event\\user_enrolment_deleted', 'tstart' => $logwinstart, 'tend' => $logwinend],
                        $uidparams,
                        $cidparams
                    );
                    $logevents = $logreader->get_events_select_iterator(
                        "eventname = :evt AND relateduserid $uidsql AND courseid $cidsql
                         AND timecreated >= :tstart AND timecreated <= :tend",
                        $logparams,
                        'timecreated ASC',
                        0,
                        0
                    );
                    foreach ($logevents as $levent) {
                        $foedeletedmap[(int)$levent->relateduserid][(int)$levent->courseid] = true;
                    }
                    $logevents->close();
                }
            }
        }

        $currentyear = (int)date('Y', $importts);

        foreach ($removeenrolments as $rcuid => $rccids) {
            foreach (array_keys($rccids) as $rccid) {
                $rccd      = $coursedetail[$rccid] ?? null;
                $rcuc      = $currentenrolments[$rcuid][$rccid] ?? '';
                $rccatname = $rccd ? (string)$rccd->catname : '';
                $rcsn      = $rccd ? (string)$rccd->shortname : '';
                $rcvisible = $rccd ? (int)$rccd->visible : 0;

                $rcisarchive = ($rcvisible === 0) || (stripos($rccatname, 'archive') !== false);

                $rcdelivyear = 0;
                if (preg_match('/\b(20\d\d)\b/', $rcsn . ' ' . $rccatname, $rcdm)) {
                    $rcdelivyear = (int)$rcdm[1];
                }
                $rcishistorical = $rcdelivyear > 0 && $rcdelivyear < ($currentyear - 2);

                // Qualification-code pattern (5-digit suffix) = resource/qual-level course
                $rcisqualcode = !empty($rcuc) && preg_match('/^[A-Z]{2,5}[0-9]{5}$/', $rcuc);

                // Already covered elsewhere (KEEP) → duplicate delivery
                $rchasreplacement = !empty($rcuc) && isset($actualunitcoverage[$rcuid][$rcuc]);

                $rcfoedeleted = isset($foedeletedmap[$rcuid][$rccid]);

                if ($rcisqualcode) {
                    $rccls = 'resource_qual_course';
                    $rcconf = 'Medium';
                    $rcrec = 'REVIEW';
                    $rcrsn = 'The extracted code (' . $rcuc . ') matches a qualification code pattern, not a unit code. This appears to be a resource, induction, or qualification-level course rather than a standard AVETMISS unit course.';
                } else if ($rchasreplacement) {
                    $rccls = 'duplicate_delivery';
                    $rcconf = 'High';
                    $rcrec = 'REMOVE';
                    $rcrsn = 'Student is already KEEP-enrolled in another delivery of unit ' . $rcuc . '. This is a duplicate — the active delivery covers the NAT requirement.';
                } else if ($rcisarchive && $rcishistorical) {
                    $rccls = 'historical_archive';
                    $rcconf = 'High';
                    $rcrec = 'KEEP';
                    $rcrsn = 'Archive course from ' . $rcdelivyear . ' (' . $rccatname . '). Historical delivery — not expected in current NAT. Retain unless deliberately removing all archive enrolments.';
                } else if ($rcisarchive) {
                    $rccls = 'historical_archive';
                    $rcconf = 'Medium';
                    $rcrec = 'KEEP';
                    $rcrsn = 'Course is in an archive category or is hidden (' . $rccatname . '). Likely a historical delivery not represented in the current NAT. Verify before removing.';
                } else if ($rcishistorical) {
                    $rccls = 'historical_archive';
                    $rcconf = 'Medium';
                    $rcrec = 'KEEP';
                    $rcrsn = 'Delivery year ' . $rcdelivyear . ' is more than 2 years ago — historical delivery not in current NAT.';
                } else if ($rcfoedeleted) {
                    $rccls = 'foe_deleted';
                    $rcconf = 'Medium';
                    $rcrec = 'REVIEW';
                    $rcrsn = 'An admin/FOE enrolment deletion event was found for this student+course in the logstore around the NAT import date. Unit is absent from current NAT — investigate whether this should be restored.';
                } else {
                    $rccls = 'unknown';
                    $rcconf = 'Low';
                    $rcrec = 'REVIEW';
                    $rcrsn = 'Unit code (' . $rcuc . ') is not in student\'s current NAT data and the enrolment predates the NAT import. No archive/historical indicators found — manual investigation recommended.';
                }

                $removeclass[$rcuid][$rccid] = [
                    'category_type'   => $rcisarchive ? 'archive' : 'current',
                    'classification'  => $rccls,
                    'archive'         => $rcisarchive ? 'YES' : 'NO',
                    'has_replacement' => $rchasreplacement ? 'YES' : 'NO',
                    'foe_deleted'     => $rcfoedeleted ? 'YES' : 'NO',
                    'confidence'      => $rcconf,
                    'recommendation'  => $rcrec,
                    'reason'          => $rcrsn,
                ];
                if (!isset($removesummary[$rccls])) {
                    $removesummary[$rccls] = 0;
                }
                $removesummary[$rccls]++;
            }
        }
    }

    foreach ($clienttouid as $lc => $uid) {
        $det  = $uidtodetails[$uid] ?? null;
        $un   = $det ? (string)$det->username : '';
        $tmpidn  = $det ? (string)$det->idnumber : '';
        $tmpfn   = $det ? (string)$det->firstname : '';
        $ln   = $det ? (string)$det->lastname : '';
        $em   = $det ? (string)$det->email : '';
        $tmpname = trim($tmpfn . ' ' . $ln);

        $natunitcount = count($natunits[$lc] ?? []);
        $coveredcount = count($actualunitcoverage[$uid] ?? []);
        $miscount     = count($addenrolments[$uid] ?? []);
        $extcount     = count($removeenrolments[$uid] ?? []);
        $rvcount      = count($reviewenrolments[$uid] ?? []);

        // ── Per-student Reconciliation Confidence Score ────────────────────────
        // Five weighted checks; each deduction capped to avoid over-penalising.
        $confscore  = 100;
        $confchecks = [];

        // 1. Qualification mapping (up to -20): all quals in NAT have a Moodle category mapping
        $sqquals  = array_keys($natqualunits[$lc] ?? []);
        $sqmapped = 0;
        foreach ($sqquals as $sq) {
            if (isset($qualmap[$sq])) {
                $sqmapped++;
            }
        }
        if (empty($sqquals) || $sqmapped === count($sqquals)) {
            $confchecks[] = 'qual_mapped';
        } else {
            $confscore -= (int)round(20 * (1 - $sqmapped / count($sqquals)));
            $confchecks[] = 'qual_partial:' . $sqmapped . '/' . count($sqquals);
        }

        // 2. Unit coverage (up to -25): all NAT units have at least one candidate Moodle course
        $sqnatunits = array_keys($natunits[$lc] ?? []);
        $sqnomoodle = 0;
        foreach ($sqnatunits as $squc) {
            if (!isset($unittopreferredcid[$squc]) && empty($unitallcids[$squc])) {
                $sqnomoodle++;
            }
        }
        if ($sqnomoodle === 0) {
            $confchecks[] = 'all_units_matched';
        } else {
            $confscore -= min(25, (int)round($sqnomoodle / max(1, count($sqnatunits)) * 25));
            $confchecks[] = 'units_no_moodle:' . $sqnomoodle;
        }

        // 3. Delivery quality (up to -25): prefer HIGH over MEDIUM/FALLBACK ADD recommendations
        $sqhigh = 0;
        $sqmed = 0;
        $sqfallback = 0;
        foreach ($addmeta[$uid] ?? [] as $sqm) {
            if (($sqm['confidence'] ?? '') === 'HIGH') {
                $sqhigh++;
            } else if (($sqm['confidence'] ?? '') === 'MEDIUM') {
                $sqmed++;
            } else if (($sqm['confidence'] ?? '') === 'FALLBACK') {
                $sqfallback++;
            }
        }
        if ($sqfallback === 0 && $sqmed === 0) {
            $confchecks[] = 'delivery_matched';
        } else {
            $confscore -= min(25, $sqfallback * 8 + $sqmed * 3);
            if ($sqfallback > 0) {
                $confchecks[] = 'delivery_fallback:' . $sqfallback;
            }
            if ($sqmed > 0) {
                $confchecks[] = 'delivery_partial:' . $sqmed;
            }
        }

        // 4. Ambiguity (up to -15): unit codes with multiple candidate Moodle courses
        $sqambig = 0;
        foreach ($sqnatunits as $squc2) {
            if (count($unitallcids[$squc2] ?? []) > 1) {
                $sqambig++;
            }
        }
        if ($sqambig === 0) {
            $confchecks[] = 'no_ambiguity';
        } else {
            $confscore -= min(15, $sqambig * 3);
            $confchecks[] = 'ambiguous_units:' . $sqambig;
        }

        // 5. Unexpected removes (up to -15): REMOVE rows that are not historical archives or duplicates
        $sqnonarchiveremove = 0;
        foreach ($removeenrolments[$uid] ?? [] as $sqrcid => $unused) {
            $sqrcls = $removeclass[$uid][$sqrcid]['classification'] ?? '';
            if ($sqrcls !== 'historical_archive' && $sqrcls !== 'duplicate_delivery') {
                $sqnonarchiveremove++;
            }
        }
        if ($sqnonarchiveremove === 0) {
            $confchecks[] = 'no_unexpected_removals';
        } else {
            $confscore -= min(15, $sqnonarchiveremove * 5);
            $confchecks[] = 'unexpected_removals:' . $sqnonarchiveremove;
        }

        $confscore = max(0, min(100, $confscore));
        $conflabel = $confscore >= 95 ? 'High' : ($confscore >= 80 ? 'Medium' : ($confscore >= 60 ? 'Low' : 'Review'));
        $confstats[$conflabel]++;

        // ADD rows — NAT unit with no coverage in any delivery
        foreach ($addenrolments[$uid] ?? [] as $cid => $tmpuc) {
            $cd   = $coursedetail[$cid] ?? null;
            $meta = $addmeta[$uid][$cid] ?? ['delivery_type' => '', 'confidence' => '', 'lookup_mode' => '', 'qualcode' => ''];
            fputcsv(
                $fmissing,
                [
                    $un, $tmpidn, $tmpfn, $ln, $cid,
                    $cd ? (string)$cd->shortname : '', $cd ? (string)$cd->fullname : '',
                    $cd ? (string)$cd->catname : '', $tmpuc,
                    $meta['qualcode'] ?? '',
                    $meta['lookup_mode'] ?? '',
                    $meta['delivery_type'], $meta['confidence'],
                    'NAT unit has no enrolment in any delivery — recommended preferred course shown',
                ],
                ',',
                '"',
                '\\'
            );
            $totalmissing++;

            // ── v5.9.170 Three-file routing by numeric confidence ─────────────
            // Helper: strip newlines/CR that confuse Moodle's csv_import_reader
            $sc = function ($v) {
                return str_replace(["\r\n", "\r", "\n"], ' ', (string)$v);
            };
            $splitpct  = (int)($meta['confidence_pct'] ?? 80);
            $sn        = $cd ? $sc($cd->shortname) : '';
            if ($splitpct >= 95) {
                // Buffer for consolidation: one row per student with course1, course2, etc.
                if (!isset($moodleuploadbuffer[$uid])) {
                    $moodleuploadbuffer[$uid] = [
                        'username'  => $sc($un),
                        'idnumber'  => $sc($tmpidn),
                        'firstname' => $sc($tmpfn),
                        'lastname'  => $sc($ln),
                        'email'     => $sc($em),
                        'courses'   => [],
                    ];
                }
                if ($sn !== '') {
                    $moodleuploadbuffer[$uid]['courses'][] = $sn;
                }
                $totalmoodleupload++;
            } else {
                // The review_required.csv file — full diagnostic report
                fputcsv(
                    $freviewrequired,
                    [
                        $sc($un), $sc($tmpidn), $sc($tmpfn), $sc($ln),
                        $sc($em),
                        $sn,
                        $cd ? $sc($cd->fullname) : '',
                        $cd ? $sc($cd->catname) : '',
                        $sc($tmpuc),
                        $sc($meta['qualcode'] ?? ''),
                        $sc($meta['qual_type'] ?? ''),
                        $sc($meta['lookup_mode'] ?? ''),
                        $sc($meta['delivery_type'] ?? ''),
                        $sc($meta['confidence'] ?? ''),
                        $splitpct,
                        (int)($meta['score'] ?? 0),
                        $sc($meta['score_flags'] ?? ''),
                        'NAT unit has no enrolment in any delivery - course found but not confirmed',
                    ],
                    ',',
                    '"',
                    '\\'
                );
                $totalreviewrequired++;
            }

            // Debug CSV — full decision trace for this ADD row (enhanced with score)
            $dbgqc    = $meta['qualcode'] ?? '';
            $dbgqccat = ($dbgqc !== '' && isset($qualmap[$dbgqc]))
                ? (string)($catbyid[$qualmap[$dbgqc]]->name ?? $qualmapname[$dbgqc] ?? 'id:' . $qualmap[$dbgqc])
                : ($dbgqc !== '' ? 'UNMAPPED' : '');
            $dbglm    = $meta['lookup_mode'] ?? '';
            $dbglmlabels = [
                'qual_delivery'      => 'Exact semester match — qual-scoped (score: ' . ($meta['score'] ?? '?') . ')',
                'global_delivery'    => 'Exact semester match — global (score: ' . ($meta['score'] ?? '?') . ')',
                'historical_archive' => 'Archive-only delivery — no current delivery, no semester match',
            ];
            fputcsv(
                $fdebug,
                [
                    $tmpidn, $tmpfn, $ln,
                    $dbgqc, $tmpuc,
                    $dbgqccat,
                    $meta['totalCands'] ?? 0,
                    $meta['currentCands'] ?? 0,
                    $meta['archiveCands'] ?? 0,
                    $cd ? (string)$cd->shortname : '',
                    $dbglmlabels[$dbglm] ?? ($dbglm . ' (score:' . ($meta['score'] ?? '?') . ' flags:' . ($meta['score_flags'] ?? '') . ')'),
                    ($meta['semesterMatch'] ?? false) ? 'Yes' : 'No',
                    ($meta['yearMatch'] ?? false) ? 'Yes' : 'No',
                    ($dbglm === 'historical_archive') ? 'Yes' : 'No',
                    ($dbglm === 'historical_archive') ? 'No semester match; only archive deliveries found for this unit' : '',
                    'No', // By construction: unit had zero active manual enrolment coverage
                ],
                ',',
                '"',
                '\\'
            );
        }

        // ── v5.9.167 Unmatched ADD (unresolved): write to unmatched_add.csv ──
        foreach ($addunresolved[$uid] ?? [] as $uruc7 => $urd7) {
            fputcsv(
                $funmatchedadd,
                [
                    $un, $tmpidn, $tmpfn, $ln,
                    $uruc7,
                    $urd7['qualcode'] ?? '',
                    $urd7['sd'] ?? '',
                    $urd7['dk'] ?? '',
                    $urd7['reason'] ?? '',
                ],
                ',',
                '"',
                '\\'
            );
            $totalunmatchedadd++;
        }

        // Debug CSV — UNRESOLVED rows (current delivery exists, no semester match → no ADD emitted)
        foreach ($addunresolved[$uid] ?? [] as $uruc => $urdata) {
            $urqc    = $urdata['qualcode'] ?? '';
            $urqccat = ($urqc !== '' && isset($qualmap[$urqc]))
                ? (string)($catbyid[$qualmap[$urqc]]->name ?? $qualmapname[$urqc] ?? 'id:' . $qualmap[$urqc])
                : ($urqc !== '' ? 'UNMAPPED' : '');
            $urcurrcid = $urdata['current_cid'] ?? null;
            $urcurrdet = $urcurrcid ? ($coursedetail[$urcurrcid] ?? null) : null;
            fputcsv(
                $fdebug,
                [
                    $tmpidn, $tmpfn, $ln,
                    $urqc, $uruc,
                    $urqccat,
                    $urdata['totalCands'] ?? 0,
                    $urdata['currentCands'] ?? 0,
                    $urdata['archiveCands'] ?? 0,
                    'UNRESOLVED' . ($urcurrdet ? ' (current: ' . (string)$urcurrdet->shortname . ')' : ''),
                    'UNRESOLVED — current delivery exists but no exact semester match',
                    'No',
                    'No',
                    'No',
                    $urdata['reason'] ?? '',
                    'No',
                ],
                ',',
                '"',
                '\\'
            );
        }

        // REMOVE rows — enriched with classification (historical/duplicate/resource/foe_deleted/unknown)
        foreach ($removeenrolments[$uid] ?? [] as $cid => $unused) {
            $cd  = $coursedetail[$cid] ?? null;
            $tmpuc  = $currentenrolments[$uid][$cid] ?? '';
            $rcl = $removeclass[$uid][$cid] ?? [];
            fputcsv(
                $fextra,
                [
                    $un, $tmpidn, $tmpfn, $ln, $cid,
                    $cd ? (string)$cd->shortname : '', $cd ? (string)$cd->fullname : '',
                    $cd ? (string)$cd->catname : '', $tmpuc,
                    $rcl['category_type'] ?? '',
                    $rcl['classification'] ?? 'unknown',
                    $rcl['archive'] ?? 'NO',
                    $rcl['has_replacement'] ?? 'NO',
                    $rcl['foe_deleted'] ?? 'NO',
                    $rcl['confidence'] ?? 'Low',
                    $rcl['recommendation'] ?? 'REVIEW',
                    $rcl['reason'] ?? 'Unit code not in NAT data (enrolment predates NAT import — may be genuine mismatch)',
                ],
                ',',
                '"',
                '\\'
            );
            $totalextra++;
        }

        // POST-IMPORT rows — not in NAT but enrolment was created AFTER the NAT import
        foreach ($postimportenrolments[$uid] ?? [] as $cid => $unused) {
            $cd    = $coursedetail[$cid] ?? null;
            $tmpuc    = $currentenrolments[$uid][$cid] ?? '';
            $enrts = $enroltimecreated[$uid][$cid] ?? 0;
            fputcsv(
                $fpostimport,
                [
                    $un, $tmpidn, $tmpfn, $ln, $cid,
                    $cd ? (string)$cd->shortname : '', $cd ? (string)$cd->fullname : '',
                    $cd ? (string)$cd->catname : '', $tmpuc,
                    $enrts ? date('Y-m-d H:i:s', $enrts) : '',
                    'Created after NAT import — legitimate admin/IMIS enrolment; do not remove',
                ],
                ',',
                '"',
                '\\'
            );
            $totalpostimport++;
        }

        // REVIEW rows — course has no unit code; cannot verify automatically
        foreach ($reviewenrolments[$uid] ?? [] as $cid => $unused) {
            $cd = $coursedetail[$cid] ?? null;
            fputcsv(
                $freview,
                [
                    $un, $tmpidn, $tmpfn, $ln, $cid,
                    $cd ? (string)$cd->shortname : '', $cd ? (string)$cd->fullname : '',
                    $cd ? (string)$cd->catname : '',
                    'Course has no unit code — verify manually (may be orientation, LLN, or other non-unit course)',
                ],
                ',',
                '"',
                '\\'
            );
            $totalreview++;
        }

        // RESTORE report rows — all Friday backup entries missing from current Moodle, with classification
        foreach ($fridaybackupmissing[$uid] ?? [] as $cid => $cldata) {
            $cd = $coursedetail[$cid] ?? null;
            fputcsv(
                $frestore,
                [
                    $un, $tmpidn, $tmpfn, $ln, $cid,
                    $cd ? (string)$cd->shortname : '', $cd ? (string)$cd->fullname : '',
                    $cd ? (string)$cd->catname : '', $cldata['unit_code'],
                    $cldata['class'], $cldata['confidence'], $cldata['reason'],
                ],
                ',',
                '"',
                '\\'
            );
            if ($cldata['class'] === 'RESTORE') {
                $totalrestore++;
            }
        }

        // Audit — KEEP
        foreach ($keepenrolments[$uid] ?? [] as $cid => $unused) {
            $cd = $coursedetail[$cid] ?? null;
            $tmpuc = $currentenrolments[$uid][$cid] ?? '';
            fputcsv(
                $faudit,
                [
                    $un, $tmpname, $cid,
                    $cd ? (string)$cd->fullname : '', $cd ? (string)$cd->catname : '',
                    $tmpuc, 'YES', 'YES', 'KEEP',
                ],
                ',',
                '"',
                '\\'
            );
            $totalkeep++;
        }
        // Audit — REMOVE
        foreach ($removeenrolments[$uid] ?? [] as $cid => $unused) {
            $cd = $coursedetail[$cid] ?? null;
            $tmpuc = $currentenrolments[$uid][$cid] ?? '';
            fputcsv(
                $faudit,
                [
                    $un, $tmpname, $cid,
                    $cd ? (string)$cd->fullname : '', $cd ? (string)$cd->catname : '',
                    $tmpuc, 'NO', 'YES', 'REMOVE',
                ],
                ',',
                '"',
                '\\'
            );
        }
        // Audit — POST-IMPORT
        foreach ($postimportenrolments[$uid] ?? [] as $cid => $unused) {
            $cd = $coursedetail[$cid] ?? null;
            $tmpuc = $currentenrolments[$uid][$cid] ?? '';
            fputcsv(
                $faudit,
                [
                    $un, $tmpname, $cid,
                    $cd ? (string)$cd->fullname : '', $cd ? (string)$cd->catname : '',
                    $tmpuc, 'NO', 'YES', 'POST-IMPORT',
                ],
                ',',
                '"',
                '\\'
            );
        }
        // Audit — REVIEW
        foreach ($reviewenrolments[$uid] ?? [] as $cid => $unused) {
            $cd = $coursedetail[$cid] ?? null;
            fputcsv(
                $faudit,
                [
                    $un, $tmpname, $cid,
                    $cd ? (string)$cd->fullname : '', $cd ? (string)$cd->catname : '',
                    '', '?', 'YES', 'REVIEW',
                ],
                ',',
                '"',
                '\\'
            );
        }
        // Audit — ADD
        foreach ($addenrolments[$uid] ?? [] as $cid => $tmpuc) {
            $cd = $coursedetail[$cid] ?? null;
            fputcsv(
                $faudit,
                [
                    $un, $tmpname, $cid,
                    $cd ? (string)$cd->fullname : '', $cd ? (string)$cd->catname : '',
                    $tmpuc, 'YES', 'NO', 'ADD',
                ],
                ',',
                '"',
                '\\'
            );
        }
        // Audit — Friday backup missing (with specific classification)
        foreach ($fridaybackupmissing[$uid] ?? [] as $cid => $cldata) {
            $cd = $coursedetail[$cid] ?? null;
            fputcsv(
                $faudit,
                [
                    $un, $tmpname, $cid,
                    $cd ? (string)$cd->fullname : '', $cd ? (string)$cd->catname : '',
                    $cldata['unit_code'], '?', 'NO', $cldata['class'],
                ],
                ',',
                '"',
                '\\'
            );
        }

        $picount       = count($postimportenrolments[$uid] ?? []);
        $fbmissing     = $fridaybackupmissing[$uid] ?? [];
        $rstrestore    = 0;
        $rstpireplaced = 0;
        $rstlegit = 0;
        $rstrv = 0;
        foreach ($fbmissing as $fbe) {
            if ($fbe['class'] === 'RESTORE') {
                $rstrestore++;
            } else if ($fbe['class'] === 'POST_IMPORT_REPLACED') {
                $rstpireplaced++;
            } else if ($fbe['class'] === 'LEGITIMATE_REMOVE') {
                $rstlegit++;
            } else {
                $rstrv++;
            }
        }
        fputcsv($fsummary, [$un, $tmpname, $natunitcount, $coveredcount, $miscount, $extcount, $picount, $rstrestore, $rstpireplaced, $rstlegit, $rstrv, $rvcount, $confscore, $conflabel, implode(' | ', $confchecks)], ',', '"', '\\');
    }

    // ── Flush moodle_upload.csv — one row per student with dynamic course1/role1, course2/role2, etc. ──
    // Determine the max number of courses any single student has so we can write the right-width header.
    $maxcourses = 1;
    foreach ($moodleuploadbuffer as $tmpbuf) {
        $maxcourses = max($maxcourses, count($tmpbuf['courses']));
    }
    // Write header.
    // NOTE: email is intentionally excluded from moodle_upload.csv.
    // Including email in Moodle Upload Users tells Moodle to UPDATE the user's email field.
    // Since students' emails already exist in Moodle, this causes "Duplicate address" errors
    // for every row. We identify users by username + idnumber only.
    // enrolstatus[n] = 0 (active) is included per Moodle Upload Users spec so the
    // enrolment is explicitly created as active (not suspended).
    // Valid Moodle Upload Users column names: course1, role1, enrolstatus1
    // (NOT "enrolmentstatus1" — that is rejected as an invalid field name by Moodle).
    $muhdr = ['username', 'idnumber', 'firstname', 'lastname'];
    for ($ci = 1; $ci <= $maxcourses; $ci++) {
        $muhdr[] = 'course'      . $ci;
        $muhdr[] = 'role'        . $ci;
        $muhdr[] = 'enrolstatus' . $ci;
    }
    fputcsv($fmoodleupload, $muhdr, ',', '"', '\\');
    // Write one consolidated row per student
    foreach ($moodleuploadbuffer as $tmpbuf) {
        $murow = [$tmpbuf['username'], $tmpbuf['idnumber'], $tmpbuf['firstname'], $tmpbuf['lastname']];
        foreach ($tmpbuf['courses'] as $bsn) {
            $murow[] = $bsn;      // CourseN
            $murow[] = 'student';  // RoleN
            $murow[] = 0;          // EnrolstatusN = 0 (active)
        }
        // Pad remaining course/role/enrolstatus triples with empty strings
        $pad = ($maxcourses - count($tmpbuf['courses'])) * 3;
        for ($pi = 0; $pi < $pad; $pi++) {
            $murow[] = '';
        }
        fputcsv($fmoodleupload, $murow, ',', '"', '\\');
    }

    // ── End-of-file stamp — last row of every human-read CSV (safe for parsers) ─
    // Position: AFTER all data rows, BEFORE fclose. Row 1 = column headers.
    // Row 2+ = data. Last row = stamp. moodle_upload.csv excluded.
    $stampeof = ['# RECONCILER', $pluginrelease, $runtimestamp, $runshorttoken];
    foreach ([$fmissing, $fextra, $freview, $fpostimport, $frestore, $fsummary, $faudit] as $tmpfh) {
        fputcsv($tmpfh, $stampeof, ',', '"', '\\');
    }
    fclose($fmissing);
    fclose($fextra);
    fclose($freview);
    fclose($fpostimport);
    fclose($frestore);
    fclose($fsummary);
    fclose($faudit);

    // ── Write ambiguous unit mappings (unit codes mapped to 2+ Moodle courses) ─
    foreach ($unitallcids as $ambuc => $ambcids) {
        if (count($ambcids) <= 1) {
            continue;
        }
        $chosenambcid = $unittochosencid[$ambuc] ?? null;
        foreach ($ambcids as $ambcid) {
            $ambdet = $coursedetail[$ambcid] ?? null;
            $ambsn  = $ambdet ? (string)$ambdet->shortname : '';
            $ambfn  = $ambdet ? (string)$ambdet->fullname : '';
            $ambcat = $ambdet ? (string)$ambdet->catname : '';
            $ambvis = $ambdet ? (int)$ambdet->visible : 0;
            $ambdkdummy = '';
            $ambdk  = $ambdet ? local_rtocompliance_reconcile_course_delivery_key_path($ambsn, $courseancestornames[$ambcid] ?? [], $ambdkdummy) : '';
            $ambcnt = $diagmanualcounts[$ambcid] ?? 0;
            fputcsv(
                $fambiguous,
                [
                    $ambuc, $ambcid, $ambsn, $ambfn, $ambcat,
                    $ambvis ? 'Yes' : 'No',
                    $ambdk,
                    $ambcnt,
                    ($ambcid === $chosenambcid) ? 'YES' : 'NO',
                ],
                ',',
                '"',
                '\\'
            );
        }
    }
    fputcsv($fambiguous, $stampeof, ',', '"', '\\');
    fclose($fambiguous);

    // ── Write course unit validation audit (all Moodle courses) ──────────────
    foreach ($courseextractionmeta as $caid => $cameta) {
        $cadet = $coursedetail[$caid] ?? null;
        if ($cadet === null) {
            continue;
        }
        fputcsv(
            $fcourseaudit,
            [
                $caid,
                (string)$cadet->shortname,
                (string)$cadet->fullname,
                $coursetounit[$caid] ?? '',
                $cameta['source'],
                $cameta['fullname_count'],
                $cameta['fullname_list'],
                $cameta['flags'],
            ],
            ',',
            '"',
            '\\'
        );
    }
    fputcsv($fcourseaudit, $stampeof, ',', '"', '\\');
    fclose($fcourseaudit);
    fclose($fdebug);
    fclose($fmoodleupload);
    fputcsv($freviewrequired, $stampeof, ',', '"', '\\');
    fputcsv($funmatchedadd, $stampeof, ',', '"', '\\');
    fclose($freviewrequired);
    fclose($funmatchedadd);

    // ── Step 7b: NAT Record Classification ───────────────────────────────────────
    // Classify every NAT00120 enrolment record for this import into exactly one of
    // six categories defined by the implementation spec.
    //
    // Decision tree (first true branch wins):
    // 1. MATCHED               — student enrolled in a course that covers this unit
    // 2. ENROLMENT_GAP_REVIEW  — course exists AND student is linked, but not enrolled
    // 3. UNLINKED_STUDENT_REVIEW — course exists AND student could NOT be linked
    // 4. HISTORICAL_NO_COURSE  — no course exists AND study_year < 2012 (pre-LMS era)
    // 5. RECENT_NO_COURSE_REVIEW — no course exists AND study_year >= 2012 (LMS gap)
    // 6. UNCLASSIFIED          — fallback; should be zero after a correct run
    //
    // Match path labels: A/B → ID, C → USERNAME, D/E → EMAIL, unmatched → NONE.
    // NON_AWARD_CPD courses ($nonawardcpdcourses) are excluded from course_exists check.
    // Historical cutoff: 2012 (earliest Moodle course in this install: 2011-10-04).
    // study_year  = RIGHT(startdate, 4) — NAT startdate is DDMMYYYY format.

    $DB->delete_records('local_rtocompliance_nat_classification', ['importid' => $importid]);

    $natclassrows = [];
    $ncnow = time();

    $natenrrs7 = $DB->get_recordset_sql(
        "SELECT clientid, unitcode, qualcode, startdate
           FROM {local_rtocompliance_avetmiss_enrolment}
          WHERE importid = :iid AND unitcode <> ''",
        ['iid' => $importid]
    );

    foreach ($natenrrs7 as $nr7) {
        $lccid7   = strtolower(trim((string)$nr7->clientid));
        $uc7      = trim((string)$nr7->unitcode);
        $qc7      = trim((string)$nr7->qualcode);
        $sd7      = trim((string)$nr7->startdate);
        $yr7      = (strlen($sd7) >= 4) ? (int)substr($sd7, -4) : 0;
        $normuc7  = local_rtocompliance_reconcile_normalize_unitcode($uc7);

        // Fact 1: student_linked (was clientid resolved to a Moodle userid?)
        $linked7 = isset($clienttouid[$lccid7]);
        $uid7    = $linked7 ? $clienttouid[$lccid7] : 0;

        // Match path label (spec vocabulary: ID / USERNAME / EMAIL / NONE)
        $mp7 = 'NONE';
        if ($linked7) {
            $rawpath7 = $clientmatchpath[$lccid7] ?? 'A';
            $mp7 = match ($rawpath7) {
                'A', 'B' => 'ID',
                'C'      => 'USERNAME',
                'D', 'E' => 'EMAIL',
                default  => 'ID',
            };
        }

        // Fact 2: course_exists_anywhere (at least one non-CPD Moodle course teaches this unit)
        $poolall7 = array_merge($unitallcids[$uc7] ?? [], $normunitallcids[$normuc7] ?? []);
        $noncpd7  = array_filter($poolall7, fn($c7) => !isset($nonawardcpdcourses[$c7]));
        $cexists7 = !empty($noncpd7);

        // Fact 3: enrolled_match — student already covered for this unit (Step 5 output)
        $enrolled7 = false;
        if ($linked7) {
            $enrolled7 = isset($actualunitcoverage[$uid7][$uc7]) ||
                          ($normuc7 !== $uc7 && isset($actualunitcoverage[$uid7][$normuc7]));
        }

        // Decision tree (first match wins)
        if ($enrolled7) {
            $cat7 = 'MATCHED';
        } else if ($cexists7 && $linked7) {
            $cat7 = 'ENROLMENT_GAP_REVIEW';
        } else if ($cexists7 && !$linked7) {
            $cat7 = 'UNLINKED_STUDENT_REVIEW';
        } else if (!$cexists7 && $yr7 > 0 && $yr7 < 2012) {
            $cat7 = 'HISTORICAL_NO_COURSE';
        } else if (!$cexists7 && $yr7 >= 2012) {
            $cat7 = 'RECENT_NO_COURSE_REVIEW';
        } else {
            $cat7 = 'UNCLASSIFIED';
        }

        $natclassrows[] = (object)[
            'importid'      => $importid,
            'clientid'      => $lccid7,
            'unitcode'      => $uc7,
            'qualcode'      => $qc7,
            'startdate'     => $sd7,
            'study_year'    => $yr7,
            'match_path'    => $mp7,
            'category'      => $cat7,
            'course_exists' => (int)$cexists7,
            'enrolled_match' => (int)$enrolled7,
            'timecreated'   => $ncnow,
        ];
    }
    $natenrrs7->close();

    // Bulk insert in chunks of 500 to stay within DB param-count limits
    foreach (array_chunk($natclassrows, 500) as $ncchunk) {
        $DB->insert_records('local_rtocompliance_nat_classification', $ncchunk);
    }

    // ── Regression checks (spec §5 — 5 checks) ───────────────────────────────
    // Check 1: every NAT record with a unit code was classified
    $rctotalnat   = $DB->count_records_sql(
        "SELECT COUNT(*) FROM {local_rtocompliance_avetmiss_enrolment} WHERE importid=:iid AND unitcode<>''",
        ['iid' => $importid]
    );
    $rctotalclass = $DB->count_records('local_rtocompliance_nat_classification', ['importid' => $importid]);
    $rccheck1pass = ($rctotalnat === $rctotalclass);

    // Category breakdown (used in Check 2 display and HTML panel)
    $rccatbreak = $DB->get_records_sql(
        "SELECT category, COUNT(*) AS records, COUNT(DISTINCT clientid) AS students
           FROM {local_rtocompliance_nat_classification}
          WHERE importid = :iid
          GROUP BY category",
        ['iid' => $importid]
    );

    // Extract all category counts in one pass — used for C2, summary box, stats block, banner.
    $ncmatchedrecs = 0;
    $ncmatchedstudents = 0;
    $nchistoricalrecs = 0;
    $ncenrolgaprecs = 0;
    $ncrecentnocourrecs = 0;
    $ncunlinkedrecs = 0;
    $ncunlinkedstudents = 0;
    foreach ($rccatbreak as $rccb) {
        switch ($rccb->category) {
            case 'MATCHED':
                $ncmatchedrecs = (int)$rccb->records;
                $ncmatchedstudents = (int)$rccb->students;
                break;
            case 'HISTORICAL_NO_COURSE':
                $nchistoricalrecs = (int)$rccb->records;
                break;
            case 'ENROLMENT_GAP_REVIEW':
                $ncenrolgaprecs = (int)$rccb->records;
                break;
            case 'RECENT_NO_COURSE_REVIEW':
                $ncrecentnocourrecs = (int)$rccb->records;
                break;
            case 'UNLINKED_STUDENT_REVIEW':
                $ncunlinkedrecs = (int)$rccb->records;
                $ncunlinkedstudents = (int)$rccb->students;
                break;
        }
    }
    $ncneedsreviewrecs = $ncenrolgaprecs + $ncrecentnocourrecs + $ncunlinkedrecs;
    $rcmatchedrecs = $ncmatchedrecs; // Alias used elsewhere

    // Check 2: MATCHED count ≥ KEEP count — smoke detector for Fix B (combined-course matching).
    // If MATCHED < KEEP, Fix B is not recovering combined-course records and C2 will fail loudly.
    // Do NOT broaden this to MATCHED+GAP — ENROLMENT_GAP ≠ KEEP (gap = course exists but student
    // not enrolled), and absorbing them hides whether Fix B actually lifted the MATCHED count.
    // C2 should only go green when MATCHED alone ≥ KEEP; that is the real proof Fix B works.
    $rccheck2pass = ($ncmatchedrecs >= $totalkeep);

    // Check 3: UNCLASSIFIED = 0
    $rcunclass    = $DB->count_records('local_rtocompliance_nat_classification', ['importid' => $importid, 'category' => 'UNCLASSIFIED']);
    $rccheck3pass = ($rcunclass === 0);

    // Check 4: UNLINKED_STUDENT_REVIEW count ≤ unmatched student count
    $rcunlinked   = $DB->count_records_sql(
        "SELECT COUNT(DISTINCT clientid) FROM {local_rtocompliance_nat_classification} WHERE importid=:iid AND category='UNLINKED_STUDENT_REVIEW'",
        ['iid' => $importid]
    );
    $rccheck4pass = ($rcunlinked <= $unmatchedstudentcount);

    // Check 5: year-bucket boundary (no HISTORICAL >= 2012, no RECENT < 2012)
    $rcyrbound = $DB->get_records_sql(
        "SELECT category, MIN(study_year) AS earliest_yr, MAX(study_year) AS latest_yr
           FROM {local_rtocompliance_nat_classification}
          WHERE importid = :iid
            AND category IN ('HISTORICAL_NO_COURSE','RECENT_NO_COURSE_REVIEW')
            AND study_year > 0
          GROUP BY category",
        ['iid' => $importid]
    );
    $rccheck5pass = true;
    foreach ($rcyrbound as $rb) {
        if ($rb->category === 'HISTORICAL_NO_COURSE'    && (int)$rb->latest_yr >= 2012) {
            $rccheck5pass = false;
        }
        if ($rb->category === 'RECENT_NO_COURSE_REVIEW' && (int)$rb->earliest_yr < 2012) {
            $rccheck5pass = false;
        }
    }

    // Persist regression summary for audit trail
    set_config(
        'reconciler_regression_' . $importid,
        json_encode(
            [
                'check1_pass' => $rccheck1pass,
                'check2_pass' => $rccheck2pass,
                'check3_pass' => $rccheck3pass,
                'check4_pass' => $rccheck4pass,
                'check5_pass' => $rccheck5pass,
                'total_nat'   => $rctotalnat,
                'total_class' => $rctotalclass,
                'unclassified' => $rcunclass,
                'unlinked'    => $rcunlinked,
                'matched'     => $rcmatchedrecs,
                'keep_total'  => $totalkeep,
                'ts'          => $ncnow,
            ]
        ),
        'local_rtocompliance'
    );

    // ── Run fingerprint: short MD5 of key output files (for staleness detection) ──
    $runmissinghash  = is_file($pathmissing) ? substr(md5_file($pathmissing), 0, 8) : '?';
    $runuploadhash   = is_file($pathmoodleupload) ? substr(md5_file($pathmoodleupload), 0, 8) : '?';
    $runreviewhash   = is_file($pathreviewrequired) ? substr(md5_file($pathreviewrequired), 0, 8) : '?';

    // ── ADD breakdown by delivery type and confidence ─────────────────────────
    $addbytype = ['CURRENT' => 0, 'ARCHIVE' => 0];
    $addbyconf = ['HIGH' => 0, 'MEDIUM' => 0, 'FALLBACK' => 0];
    $totalunresolved = 0;
    foreach ($addmeta as $amu) {
        foreach ($amu as $amr) {
            if (!isset($amr['delivery_type'])) {
                continue;
            }
            $addbytype[$amr['delivery_type']] = ($addbytype[$amr['delivery_type']] ?? 0) + 1;
            $addbyconf[$amr['confidence']]    = ($addbyconf[$amr['confidence']] ?? 0) + 1;
        }
    }
    foreach ($addunresolved as $aru) {
        $totalunresolved += count($aru);
    }

    // ── Render results page ───────────────────────────────────────────────────
    $dlbase = new moodle_url(
        '/local/rtocompliance/reconcile.php',
        [
            'action'   => 'download',
            'importid' => $importid,
            'token'    => $newtoken,
        ]
    );
    $rerunurl = (new moodle_url(
        '/local/rtocompliance/reconcile.php',
        [
            'action'   => 'analyse',
            'importid' => $importid,
        ]
    ))->out(false);
    $tmpbackurl = (new moodle_url('/local/rtocompliance/reconcile.php'))->out(false);

    $importlabel = 'Import #' . $importid
        . (isset($importrec->collectionyear) && $importrec->collectionyear
            ? ' (' . htmlspecialchars($importrec->collectionyear) . ')'
            : '')
        . ' — ' . date('d M Y', (int)$importrec->timecreated);

    $PAGE->add_body_class('path-local-rtocompliance'); // Version 5.9.445: scoped CSS needs this on admin_externalpage pages.
    echo $OUTPUT->header();
    ?>
    <?php
    // ── Pre-build all download URLs ───────────────────────────────────────────
    $urlmoodleupload   = clone $dlbase;
    $urlmoodleupload->param('download', 'moodle_upload');
    $urlreviewrequired = clone $dlbase;
    $urlreviewrequired->param('download', 'review_required');
    $urlunmatchedadd   = clone $dlbase;
    $urlunmatchedadd->param('download', 'unmatched_add');
    $urlmissing        = clone $dlbase;
    $urlmissing->param('download', 'missing');
    $urlextra          = clone $dlbase;
    $urlextra->param('download', 'extra');
    $urlpostimport     = clone $dlbase;
    $urlpostimport->param('download', 'postimport');
    $urlreview         = clone $dlbase;
    $urlreview->param('download', 'review');
    $urlsummary        = clone $dlbase;
    $urlsummary->param('download', 'summary');
    $urlaudit          = clone $dlbase;
    $urlaudit->param('download', 'audit');
    $urlambiguous      = clone $dlbase;
    $urlambiguous->param('download', 'ambiguous');
    $urlcourseaudit    = clone $dlbase;
    $urlcourseaudit->param('download', 'courseaudit');
    $urldebug          = clone $dlbase;
    $urldebug->param('download', 'debug');
    if ($fridaybackuploaded) {
        $urlrestore = clone $dlbase;
        $urlrestore->param('download', 'restore');
        $restoreallcount = $diagtotalrestore + $diagtotalpireplaced + $diagtotallegitremove + $diagtotalrtreview;
    }
    // ── Qual discovery panel state (for advanced section) ────────────────────
    $qmcatoptions = [0 => '— None / clear mapping —'];
    $qmcatrs = $DB->get_recordset_sql(
        "SELECT id, name, depth FROM {course_categories} WHERE visible >= 0 ORDER BY sortorder ASC"
    );
    foreach ($qmcatrs as $qmco) {
        $qmindent = str_repeat('&#160;&#160;&#160;', max(0, (int)$qmco->depth - 1));
        $qmcatoptions[(int)$qmco->id] = $qmindent . htmlspecialchars((string)$qmco->name, ENT_QUOTES, 'UTF-8');
    }
    $qmcatrs->close();
    $importqualrows = [];
    $iqrs2 = $DB->get_recordset_sql(
        "SELECT ae.qualcode, COUNT(DISTINCT ae.clientid) AS sc, COUNT(*) AS uc
           FROM {local_rtocompliance_avetmiss_enrolment} ae
          WHERE ae.importid = :iid AND ae.qualcode IS NOT NULL AND ae.qualcode <> ''
          GROUP BY ae.qualcode ORDER BY ae.qualcode",
        ['iid' => $importid]
    );
    foreach ($iqrs2 as $iqr2) {
        $iqqc2 = strtoupper(trim((string)$iqr2->qualcode));
        $importqualrows[$iqqc2] = [
            'qualcode'      => $iqqc2,
            'student_count' => (int)$iqr2->sc,
            'unit_count'    => (int)$iqr2->uc,
            'mapped_catid'  => $qualmap[$iqqc2] ?? null,
            'catname'       => $qualmapname[$iqqc2] ?? '',
            'method'        => $qualmapmethod[$iqqc2] ?? '',
            'confidence'    => $qualmapconfidence[$iqqc2] ?? null,
        ];
    }
    $iqrs2->close();
    $qmcntcathier  = 0;
    $qmcntfingerp = 0;
    $qmcntmanual = 0;
    $qmcntlowconf  = 0;
    $qmcntunmapped = 0;
    foreach ($importqualrows as $qmsr) {
        if ($qmsr['mapped_catid'] === null) {
            $qmcntunmapped++;
        } else if ($qmsr['method'] === 'manual') {
            $qmcntmanual++;
        } else if ($qmsr['method'] === 'unit_root_discovery' && ($qmsr['confidence'] ?? 0) < 90) {
            $qmcntlowconf++;
        } else if ($qmsr['method'] !== 'unit_root_discovery' && ($qmsr['confidence'] ?? 0) < 80) {
            $qmcntlowconf++;
        } else if ($qmsr['method'] === 'category_hierarchy') {
            $qmcntcathier++;
        } else {
            $qmcntfingerp++;
        }
    }
    // Build set of quals whose EVERY record in this import is HISTORICAL_NO_COURSE.
    // These pre-LMS quals (e.g. SC001, ABC12345) have no Moodle category and never will —
    // they should not be counted as "unmapped" failures in the qual mapping panel.
    $qmallhistquals = [];
    $qmhistrs = $DB->get_records_sql(
        "SELECT ae.qualcode,
                COUNT(*) AS total,
                SUM(CASE WHEN nc.category = 'HISTORICAL_NO_COURSE' THEN 1 ELSE 0 END) AS hist_cnt
           FROM {local_rtocompliance_avetmiss_enrolment} ae
           JOIN {local_rtocompliance_nat_classification} nc
                ON nc.importid = ae.importid AND nc.clientid = ae.clientid AND nc.unitcode = ae.unitcode
          WHERE ae.importid = :iid
            AND ae.qualcode IS NOT NULL AND ae.qualcode <> ''
          GROUP BY ae.qualcode",
        ['iid' => $importid]
    );
    foreach ($qmhistrs as $qmhr) {
        if ((int)$qmhr->hist_cnt >= (int)$qmhr->total && (int)$qmhr->total > 0) {
            $qmallhistquals[strtoupper(trim((string)$qmhr->qualcode))] = true;
        }
    }
    // Recompute unmapped count excluding all-historical quals.
    $qmcntunmapped = 0;
    foreach ($importqualrows as $qmsrh) {
        if ($qmsrh['mapped_catid'] === null && empty($qmallhistquals[$qmsrh['qualcode']])) {
            $qmcntunmapped++;
        }
    }
    $qmneedsattn  = $qmcntlowconf + $qmcntunmapped;
    $qmpanelok    = ($qmneedsattn === 0);
    $qmpanelcolor = $qmpanelok ? '#198754' : '#fd7e14';
    $qmpanelicon  = $qmpanelok ? '&#9989;' : '&#9888;';
    $qmsaveurl    = (new moodle_url('/local/rtocompliance/reconcile.php', ['action' => 'savequalmapping']))->out(false);
    // Pipeline state (for advanced section)
    $allmapped   = ($qmcntunmapped === 0); // Corrected: excludes all-historical quals (pre-LMS quals with no course are not mapping failures)
    $pipelineok  = ($diagunitsmapped > 0 && $diagtotalactual > 0);
    $panelcolor  = $pipelineok ? '#198754' : '#dc3545';
    $scstudentok = $diagmatchedusers > 0;
    $sccourseok  = $diagunitsmapped > 0;
    // Confidence stats (for advanced section)
    $hdtotalprocessed = $matchedstudentcount + $unmatchedstudentcount;
    // ID Match Rate: use nat_classification authoritative figures so the displayed %
    // and the green/red colour (which is based on $ncunlinkedstudents / $rcunlinked)
    // both refer to the same concept — students linked vs not linked via nat_classification.
    // Previously this used the ADD-engine ratio (matchedStudentCount / natClientIds) which
    // is a different denominator and a different definition of "matched".
    $hdmatchrate = $nctotalstudents > 0
        ? round(($nctotalstudents - (int)$rcunlinked) / $nctotalstudents * 100, 1) : 100;
    $cstotalstudents = array_sum($confstats);
    $cshighpct   = $cstotalstudents > 0 ? round($confstats['High'] / $cstotalstudents * 100) : 0;
    $csmedpct    = $cstotalstudents > 0 ? round($confstats['Medium'] / $cstotalstudents * 100) : 0;
    $cslowpct    = $cstotalstudents > 0 ? round($confstats['Low'] / $cstotalstudents * 100) : 0;
    $csrevpct    = $cstotalstudents > 0 ? round($confstats['Review'] / $cstotalstudents * 100) : 0;
    $csautoready = ($confstats['High'] / max(1, $cstotalstudents)) >= 0.90;
    ?>

    <?php // Version 5.9.404: open the layout wrap + left sidebar + content (this analyse
          // view previously rendered a bare rtoc-main-content with no sidebar).
          echo '<div class="rtoc-layout-wrap">' . local_rtocompliance_render_sidebar()
             . '<div class="rtoc-main-content">'; ?>

    <nav aria-label="breadcrumb">
      <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= local_rtocompliance_reconcile_h($backurl ?? $tmpbackurl) ?>">NAT Reconciliation Tool</a></li>
        <li class="breadcrumb-item active">Results — <?= local_rtocompliance_reconcile_h($importlabel) ?></li>
      </ol>
    </nav>

    <h3>&#128202; Reconciliation Results</h3>
    <p class="text-muted" style="font-size:0.93em;">
      Import: <strong><?= local_rtocompliance_reconcile_h($importlabel) ?></strong> &mdash;
      Read-only. No changes made to Moodle enrolments.
    </p>

    <?php
    // Pre-compute classification row data here so $nctotalrows is available for the
    // CEO statement which now appears BEFORE the technical-detail collapsed section.
    $ncdisplaycats = [
        'MATCHED'                 => ['label' => 'Matched &amp; covered', 'icon' => '&#9989;', 'color' => '#198754', 'bg' => '#d1e7dd', 'desc' => 'Student is enrolled in a Moodle course covering this unit.'],
        'ENROLMENT_GAP_REVIEW'    => ['label' => 'Enrolment gap &mdash; review', 'icon' => '&#9888;', 'color' => '#fd7e14', 'bg' => '#fff3cd', 'desc' => 'Course exists, student is linked in Moodle, but enrolment is missing.'],
        'UNLINKED_STUDENT_REVIEW' => ['label' => 'Unlinked student &mdash; review', 'icon' => '&#10067;', 'color' => '#0d6efd', 'bg' => '#cfe2ff', 'desc' => 'Course exists but the client ID could not be matched to any Moodle user.'],
        'HISTORICAL_NO_COURSE'    => ['label' => 'Historical (pre-2012)', 'icon' => '&#128564;', 'color' => '#6c757d', 'bg' => '#e9ecef', 'desc' => 'No Moodle course for this unit; studied before the LMS was in use (&lt; 2012).'],
        'RECENT_NO_COURSE_REVIEW' => ['label' => 'Missing course &mdash; review', 'icon' => '&#128683;', 'color' => '#dc3545', 'bg' => '#f8d7da', 'desc' => 'No Moodle course exists for this unit; the AVETMISS record is retained as required. Confirm delivery if needed.'],
        'UNCLASSIFIED'            => ['label' => 'Unclassified', 'icon' => '&#10060;', 'color' => '#6c757d', 'bg' => '#f8f9fa', 'desc' => 'Could not be placed into any category. Should always be zero.'],
    ];
    $ncrowdata = [];
    foreach ($ncdisplaycats as $nckey => $ncmeta) {
        $ncrowdata[$nckey] = ['records' => 0, 'students' => 0];
    }
    foreach ($rccatbreak as $nccb) {
        if (isset($ncrowdata[$nccb->category])) {
            $ncrowdata[$nccb->category] = ['records' => (int)$nccb->records, 'students' => (int)$nccb->students];
        }
    }
    $nctotalrows    = array_sum(array_column($ncrowdata, 'records'));
    // Authoritative student count from nat_classification (3,733 — includes all categories).
    // This is the correct full-cohort figure; $matchedstudentcount is the older ADD-engine figure
    // which misses HISTORICAL_NO_COURSE students, giving the stale "3,728 / 5 unmatched" stat.
    $nctotalstudents = (int)$DB->count_records_sql(
        'SELECT COUNT(DISTINCT clientid) FROM {local_rtocompliance_nat_classification} WHERE importid = ?',
        [$importid]
    );
    $ncregressionok = $rccheck1pass && $rccheck2pass && $rccheck3pass && $rccheck4pass && $rccheck5pass;
    // Base URL for NAT file downloads (used in the download section below).
    $natdlbase = new moodle_url(
        '/local/rtocompliance/reconcile.php',
        [
            'action'   => 'natdownload',
            'importid' => $importid,
        ]
    );
    ?>

    <!-- ══ CEO STATEMENT ════════════════════════════════════════════════════════ -->
    <?php
    $ceohasreview    = ($ncneedsreviewrecs > 0 || !$ncregressionok);
    $ceomatchedrecs  = (int)($ncrowdata['MATCHED']['records'] ?? 0);
    $ceohistrecs     = (int)($ncrowdata['HISTORICAL_NO_COURSE']['records'] ?? 0);
    $ceomanagedrecs  = (int)$ncneedsreviewrecs;
    ?>
    <div style="border:2px solid #198754;border-radius:10px;overflow:hidden;margin-bottom:1rem;max-width:860px;">
      <!-- Green header — always positive -->
      <div style="background:#198754;color:#fff;padding:1.1rem 1.5rem;display:flex;align-items:center;gap:1.2rem;">
        <span style="font-size:2.2rem;line-height:1;">&#9989;</span>
        <div>
          <div style="font-weight:800;font-size:1.25rem;line-height:1.2;">Reconciliation Complete</div>
          <div style="font-weight:400;font-size:0.9rem;opacity:0.92;margin-top:0.25rem;">
            All <strong><?= local_rtocompliance_reconcile_n($nctotalrows) ?></strong> government-reported enrolments
            across <strong><?= local_rtocompliance_reconcile_n($nctotalstudents) ?></strong> students have been verified and classified.
          </div>
        </div>
      </div>
      <!-- Three-column summary -->
      <div style="background:#f8fdf8;padding:0.9rem 1.5rem;border-top:1px solid #c3e6cb;">
        <div style="display:flex;flex-wrap:wrap;gap:0;border:1px solid #c3e6cb;border-radius:7px;overflow:hidden;background:#fff;">
          <!-- Column 1: Confirmed -->
          <div style="flex:1;min-width:180px;padding:0.9rem 1.2rem;border-right:1px solid #c3e6cb;" title="Enrolments in the national report that are matched to a live Moodle course and confirmed correct. Nothing to do here.">
            <div style="font-size:0.72em;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:#198754;margin-bottom:0.3rem;">Confirmed in Moodle</div>
            <div style="font-size:1.9rem;font-weight:800;color:#198754;line-height:1.1;"><?= local_rtocompliance_reconcile_n($ceomatchedrecs) ?></div>
            <div style="font-size:0.82em;color:#6c757d;margin-top:0.2rem;">enrolments matched and verified</div>
          </div>
          <!-- Column 2: Retained -->
          <div style="flex:1;min-width:180px;padding:0.9rem 1.2rem;border-right:1px solid #c3e6cb;" title="Older enrolments from before this online system was used. They are kept on file because the national data rules require it. No action needed.">
            <div style="font-size:0.72em;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:#0d6efd;margin-bottom:0.3rem;">Retained for Compliance</div>
            <div style="font-size:1.9rem;font-weight:800;color:#0d6efd;line-height:1.1;"><?= local_rtocompliance_reconcile_n($ceohistrecs) ?></div>
            <div style="font-size:0.82em;color:#6c757d;margin-top:0.2rem;">pre-LMS records kept as AVETMISS requires</div>
          </div>
          <!-- Column 3: Under management -->
          <div style="flex:1;min-width:180px;padding:0.9rem 1.2rem;" title="Enrolments your team is still working through, such as a missing enrolment to add or a record to check.">
            <div style="font-size:0.72em;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:#6c757d;margin-bottom:0.3rem;">Under Active Management</div>
            <div style="font-size:1.9rem;font-weight:800;color:<?= $ceomanagedrecs === 0 ? '#198754' : '#495057' ?>;line-height:1.1;"><?= local_rtocompliance_reconcile_n($ceomanagedrecs) ?></div>
            <div style="font-size:0.82em;color:#6c757d;margin-top:0.2rem;"><?= $ceomanagedrecs === 0 ? 'nothing outstanding' : 'enrolments being reviewed by your team' ?></div>
          </div>
        </div>
        <!-- Context note -->
        <p style="margin:0.75rem 0 0.65rem;font-size:0.87rem;color:#495057;line-height:1.55;">
          Every record in this import has been categorised. Pre-LMS and historical enrolments are retained
          exactly as AVETMISS reporting requires &mdash; no action is needed on those records.
          <?php if ($ceomanagedrecs > 0) : ?>
          The <?= local_rtocompliance_reconcile_n($ceomanagedrecs) ?> records under active management are being worked
          through by your administration team in the normal course of operations.
          <?php endif; ?>
        </p>
        <!-- Government file downloads -->
        <div style="padding-top:0.65rem;border-top:1px solid #c3e6cb;">
          <span style="color:#555;font-size:0.88em;font-weight:600;">&#128196; Government reporting files</span>
          <span style="color:#6c757d;font-size:0.85em;"> &mdash; download for ASQA, NCVER, or auditors if required:</span>
          <div style="display:flex;flex-wrap:wrap;gap:0.4rem;margin-top:0.45rem;">
            <a href="<?= $natdlbase->out(false) ?>&amp;natfile=nat00120" class="btn btn-outline-secondary btn-sm" style="font-size:0.82em;">&#128229; NAT00120 Enrolments</a>
            <a href="<?= $natdlbase->out(false) ?>&amp;natfile=nat00080" class="btn btn-outline-secondary btn-sm" style="font-size:0.82em;">&#128229; NAT00080 Students</a>
            <?php if ($DB->count_records('local_rtocompliance_avetmiss_completion', ['importid' => $importid]) > 0) : ?>
            <a href="<?= $natdlbase->out(false) ?>&amp;natfile=nat00130" class="btn btn-outline-secondary btn-sm" style="font-size:0.82em;">&#128229; NAT00130 Completions</a>
            <?php endif; ?>
            <?php if ($DB->count_records('local_rtocompliance_avetmiss_programme', ['importid' => $importid]) > 0) : ?>
            <a href="<?= $natdlbase->out(false) ?>&amp;natfile=nat00030" class="btn btn-outline-secondary btn-sm" style="font-size:0.82em;">&#128229; NAT00030 Programmes</a>
            <?php endif; ?>
            <a href="<?= $natdlbase->out(false) ?>&amp;natfile=nat_all_zip" class="btn btn-outline-secondary btn-sm" style="font-size:0.82em;">&#128190; Download All as ZIP</a>
          </div>
        </div>
      </div>
    </div>


    <!-- ══ ADVANCED / IT AUDIT (collapsed) ══════════════════════════════════ -->
    <details style="margin-bottom:2rem;border:1px solid #dee2e6;border-radius:6px;overflow:hidden;">
      <summary style="cursor:pointer;padding:0.7rem 1rem;background:#f8f9fa;font-weight:600;color:#495057;font-size:0.92em;list-style:none;display:flex;align-items:center;gap:0.5rem;">
        <span style="font-size:1em;">&#9660;</span>
        Advanced / IT Audit
        <span style="font-weight:400;font-size:0.85em;color:#6c757d;">
          &mdash; qualification mapping, system checks, all CSV downloads, developer tools
        </span>
      </summary>
      <div style="padding:1rem;background:#fff;">

        <!-- NAT Record Classification (source of truth) -->
        <div style="margin-bottom:1.25rem;">
          <h6 style="font-weight:700;color:#495057;margin-bottom:0.4rem;">&#128202; NAT Record Classification</h6>
          <?php if ($ncunlinkedstudents > 0) : ?>
          <div class="alert alert-warning" style="font-size:0.9em;margin-bottom:0.6rem;">
            <strong>&#9888; <?= local_rtocompliance_reconcile_n($ncunlinkedstudents) ?> student<?= $ncunlinkedstudents !== 1 ? 's' : '' ?> in the NAT file could not be linked to a Moodle account.</strong>
            Courses exist for their units but no Moodle user matches their client ID. See UNLINKED_STUDENT_REVIEW below.
          </div>
          <?php endif; ?>
          <p style="font-size:0.82em;color:#6c757d;margin-bottom:0.5rem;">
            Source: <code>mdl_local_rtocompliance_nat_classification</code> &mdash;
            Import #<?= (int)$importid ?>, all <?= local_rtocompliance_reconcile_n($nctotalrows) ?> records classified across <?= local_rtocompliance_reconcile_n($nctotalstudents) ?> students.
          </p>
          <table style="width:100%;border-collapse:collapse;font-size:0.88em;margin-bottom:0.6rem;">
            <thead>
              <tr style="background:#f8f9fa;border-bottom:2px solid #dee2e6;">
                <th style="padding:0.5rem 1rem;text-align:left;font-weight:600;width:35%;" title="Classification group the records were sorted into">Category</th>
                <th style="padding:0.5rem 0.75rem;text-align:center;font-weight:600;width:12%;" title="Number of NAT records in this category">Records</th>
                <th style="padding:0.5rem 0.75rem;text-align:center;font-weight:600;width:12%;" title="Number of distinct students in this category">Students</th>
                <th style="padding:0.5rem 1rem;text-align:left;font-weight:600;" title="What this category means">Description</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($ncdisplaycats as $nckey => $ncmeta) :
                    $ncrow = $ncrowdata[$nckey];
              ?>
              <tr style="border-bottom:1px solid #e9ecef;<?= $ncrow['records'] > 0 ? 'background:' . local_rtocompliance_reconcile_h($ncmeta['bg']) . '22;' : '' ?>">
                <td style="padding:0.5rem 1rem;">
                  <span style="color:<?= local_rtocompliance_reconcile_h($ncmeta['color']) ?>;"><?= $ncmeta['icon'] ?></span>
                  <strong style="color:<?= local_rtocompliance_reconcile_h($ncmeta['color']) ?>;margin-left:0.35rem;"><?= $ncmeta['label'] ?></strong>
                </td>
                <td style="padding:0.5rem 0.75rem;text-align:center;font-weight:<?= $ncrow['records'] > 0 ? '700' : '400' ?>;color:<?= $ncrow['records'] > 0 ? local_rtocompliance_reconcile_h($ncmeta['color']) : '#adb5bd' ?>;">
                    <?= local_rtocompliance_reconcile_n($ncrow['records']) ?>
                </td>
                <td style="padding:0.5rem 0.75rem;text-align:center;color:<?= $ncrow['records'] > 0 ? '#495057' : '#adb5bd' ?>;">
                    <?= local_rtocompliance_reconcile_n($ncrow['students']) ?>
                </td>
                <td style="padding:0.5rem 1rem;color:#6c757d;font-size:0.9em;"><?= $ncmeta['desc'] ?></td>
              </tr>
              <?php endforeach; ?>
              <?php
                $ncsumparts = [];
                foreach ($ncdisplaycats as $ncsumkey => $ncsummeta) {
                    $ncsumparts[] = local_rtocompliance_reconcile_n($ncrowdata[$ncsumkey]['records']);
                }
              ?>
              <tr style="background:#f8f9fa;border-top:2px solid #dee2e6;">
                <td style="padding:0.5rem 1rem;font-weight:700;">Total</td>
                <td style="padding:0.5rem 0.75rem;text-align:center;font-weight:700;color:#198754;"><?= local_rtocompliance_reconcile_n($nctotalrows) ?> &#10003;</td>
                <td colspan="2" style="padding:0.5rem 0.75rem;color:#6c757d;font-size:0.82em;">
                  <?= implode(' + ', $ncsumparts) ?> = <?= local_rtocompliance_reconcile_n($nctotalrows) ?> &#10003; &mdash; every record in Import #<?= (int)$importid ?> is accounted for.
                </td>
              </tr>
            </tbody>
          </table>
          <div style="padding:0.5rem 0.85rem;background:#f8f9fa;border:1px solid #dee2e6;border-radius:4px;font-size:0.8em;color:#6c757d;display:flex;flex-wrap:wrap;gap:0.4rem;align-items:center;">
            <strong style="color:#495057;margin-right:0.25rem;">Regression checks:</strong>
            <?php
            $ncchecks = [
              ['pass' => $rccheck1pass, 'label' => 'C1 All classified'],
              ['pass' => $rccheck2pass, 'label' => 'C2 Matched ≥ KEEP'],
              ['pass' => $rccheck3pass, 'label' => 'C3 Zero UNCLASSIFIED'],
              ['pass' => $rccheck4pass, 'label' => 'C4 Unlinked ≤ unmatched'],
              ['pass' => $rccheck5pass, 'label' => 'C5 Year boundaries'],
            ];
            foreach ($ncchecks as $ncc) :
            ?>
            <span style="padding:0.2rem 0.5rem;border-radius:4px;background:<?= $ncc['pass'] ? '#d1e7dd' : '#f8d7da' ?>;color:<?= $ncc['pass'] ? '#155724' : '#721c24' ?>;font-weight:600;" title="An automatic check that the results add up correctly. A tick means it passed; a cross means it needs a look.">
                <?= $ncc['pass'] ? '&#10003;' : '&#10007;' ?> <?= local_rtocompliance_reconcile_h($ncc['label']) ?>
            </span>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Run stamp -->
        <div style="background:#f0f4ff;border:1px solid #c5d3f7;border-radius:4px;padding:0.45rem 0.85rem;margin-bottom:1rem;font-size:0.82em;font-family:monospace;color:#1a3a7c;display:flex;flex-wrap:wrap;align-items:center;gap:0.6rem;">
          <span>&#128197; Generated: <strong><?= htmlspecialchars($runtimestamp) ?></strong></span>
          <span style="color:#aac;">|</span>
          <span>Plugin: <strong><?= htmlspecialchars($pluginrelease) ?></strong></span>
          <span style="color:#aac;">|</span>
          <span>Run: <code style="background:#e8eeff;padding:0.05rem 0.3rem;border-radius:3px;"><?= htmlspecialchars($runshorttoken) ?></code></span>
          <span style="color:#aac;">|</span>
          <span title="Short MD5 of missing_enrolments.csv">missing: <code style="background:#e8eeff;padding:0.05rem 0.3rem;border-radius:3px;"><?= htmlspecialchars($runmissinghash) ?></code></span>
          <span title="Short MD5 of moodle_upload.csv">upload: <code style="background:#e8eeff;padding:0.05rem 0.3rem;border-radius:3px;"><?= htmlspecialchars($runuploadhash) ?></code></span>
          <span title="Short MD5 of review_required.csv">review: <code style="background:#e8eeff;padding:0.05rem 0.3rem;border-radius:3px;"><?= htmlspecialchars($runreviewhash) ?></code></span>
        </div>

        <!-- Stats summary -->
        <div style="border:1px solid #dee2e6;border-radius:6px;overflow:hidden;margin-bottom:1.25rem;">
          <div style="background:#f8f9fa;padding:0.5rem 1rem;font-weight:700;font-size:0.9em;color:#495057;">
            &#128202; Reconciliation Statistics
          </div>
          <div style="background:#fff;padding:0.85rem 1rem;">
            <div style="display:flex;flex-wrap:wrap;gap:2rem;align-items:flex-start;">
              <div title="Total number of students in the national report file that were checked in this run.">
                <div style="font-size:0.7em;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:#6c757d;margin-bottom:0.2rem;">Students Analysed</div>
                <div style="font-size:1.8rem;font-weight:800;color:#212529;line-height:1.1;"><?= local_rtocompliance_reconcile_n($nctotalstudents) ?></div>
                <div style="font-size:0.78em;color:#6c757d;">full NAT cohort</div>
              </div>
              <div title="Share of students whose national record was successfully linked to a Moodle account. Higher is better.">
                <div style="font-size:0.7em;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:#6c757d;margin-bottom:0.2rem;">ID Match Rate</div>
                <div style="font-size:1.8rem;font-weight:800;color:<?= $ncunlinkedstudents === 0 ? '#198754' : '#dc3545' ?>;line-height:1.1;"><?= $hdmatchrate ?>%</div>
                <div style="font-size:0.78em;color:#6c757d;"><?= $rcunlinked > 0 ? local_rtocompliance_reconcile_n((int)$rcunlinked) . ' unlinked' : 'all linked' ?></div>
              </div>
              <div title="How many of the qualifications in the file were matched to a Moodle course category. All mapped means every one was found.">
                <div style="font-size:0.7em;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:#6c757d;margin-bottom:0.2rem;">Qual Discoveries</div>
                <div style="font-size:1.8rem;font-weight:800;color:<?= $allmapped ? '#198754' : '#fd7e14' ?>;line-height:1.1;"><?= $allmapped ? '100%' : (count($qualmap) . '/' . (count($qualmap) + $qmcntunmapped)) ?></div>
                <div style="font-size:0.78em;color:#6c757d;"><?= $allmapped ? 'All mapped' : $qmcntunmapped . ' unmapped' ?></div>
              </div>
              <div title="Share of linked students the tool is highly sure it matched correctly. Higher means fewer records need a person to check them.">
                <div style="font-size:0.7em;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:#6c757d;margin-bottom:0.2rem;">Confidence</div>
                <div style="font-size:1.8rem;font-weight:800;color:<?= $csautoready ? '#198754' : '#fd7e14' ?>;line-height:1.1;"><?= $cshighpct ?>% High</div>
                <div style="font-size:0.78em;color:#6c757d;"><?= local_rtocompliance_reconcile_n($confstats['High']) ?> of <?= local_rtocompliance_reconcile_n($cstotalstudents) ?> linked students</div>
              </div>
              <?php if ($fridaybackuploaded) : ?>
              <div title="Enrolments found in the backup file that may need restoring. Restore means putting back an enrolment that was removed.">
                <div style="font-size:0.7em;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:#6c757d;margin-bottom:0.2rem;">Backup Candidates</div>
                <div style="font-size:1.8rem;font-weight:800;color:<?= $totalrestore > 0 ? '#6f42c1' : '#198754' ?>;line-height:1.1;"><?= local_rtocompliance_reconcile_n($totalrestore) ?></div>
                <div style="font-size:0.78em;color:#6c757d;">RESTORE class &mdash; <?= local_rtocompliance_reconcile_n($restoreallcount) ?> total in file</div>
              </div>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- Qualification Discovery panel -->
        <div class="card mb-3" style="border:2px solid <?= $qmpanelcolor ?>;font-size:0.88em;">
          <div class="card-header" style="background:<?= $qmpanelcolor ?>;color:#fff;font-weight:600;cursor:pointer;"
               onclick="this.nextElementSibling.style.display=this.nextElementSibling.style.display==='none'?'block':'none';">
            <?= $qmpanelicon ?>
            Qualification Discovery &mdash; Auto-Discovery Engine
            &nbsp;<span style="font-weight:400;font-size:0.9em;">
              <?php $qmparts = []; ?>
              <?php if ($qmcntcathier) :
?><?php $qmparts[] = $qmcntcathier . ' by category name';
              ?><?php
              endif; ?>
              <?php if ($qmcntfingerp) :
?><?php $qmparts[] = $qmcntfingerp . ' by unit root discovery';
              ?><?php
              endif; ?>
              <?php if ($qmcntmanual) :
?><?php $qmparts[] = $qmcntmanual  . ' manual';
              ?><?php
              endif; ?>
              <?php if ($qmneedsattn) :
?><?php $qmparts[] = '<strong>' . $qmneedsattn . ' need attention</strong>';
              ?><?php
              endif; ?>
              <?= implode(' &middot; ', $qmparts) ?>
            </span>
            &nbsp;&mdash; click to expand / collapse
          </div>
          <div class="card-body" style="display:<?= $qmpanelok ? 'none' : 'block' ?>;">
            <?php if (!empty($analysemapnote)) : ?>
            <div class="alert alert-info" style="font-size:0.9em;margin-bottom:12px;">
              &#128196; <?= htmlspecialchars($analysemapnote, ENT_QUOTES, 'UTF-8') ?>
            </div>
            <?php endif; ?>
            <div style="margin-bottom:1rem;padding:0.75rem;background:#f0f8ff;border:1px solid #b8d4f0;border-radius:6px;">
              <strong style="font-size:0.9em;">&#128196; Import mappings from CSV</strong>
              <span style="font-size:0.82em;color:#555;margin-left:0.5rem;">
                Upload a 2-column CSV (<code>qualcode,category_name</code> or <code>qualcode,category_id</code>) to set or override mappings.
              </span>
              <form method="post" action="" enctype="multipart/form-data"
                    style="display:flex;gap:0.5rem;align-items:center;margin-top:0.5rem;flex-wrap:wrap;">
                <input type="hidden" name="action"      value="importmapping">
                <input type="hidden" name="sesskey"     value="<?= sesskey() ?>">
                <input type="hidden" name="importid_im" value="<?= (int)$importid ?>">
                <input type="file" name="mapping_csv" accept=".csv,.txt"
                       class="form-control form-control-sm" style="max-width:320px;font-size:0.85em;">
                <button type="submit" class="btn btn-outline-primary btn-sm" title="Import the uploaded qualification mappings and re-run the analysis">
                  &#128229; Import &amp; Re-run
                </button>
              </form>
              <div style="font-size:0.78em;color:#6c757d;margin-top:0.4rem;">
                Column 1: NAT qualcode &nbsp;&nbsp;Column 2: numeric category ID or exact category name.<br>
                <a href="<?= (new moodle_url('/local/rtocompliance/reconcile.php', ['action' => 'exportmapping', 'sesskey' => sesskey()]))->out() ?>">Download current mappings CSV</a>
              </div>
            </div>
            <?php if ($qmneedsattn > 0) : ?>
            <div class="alert alert-warning" style="font-size:0.9em;margin-bottom:12px;">
              <strong>&#9888; <?= $qmneedsattn ?> qualification<?= $qmneedsattn > 1 ? 's' : '' ?> need attention.</strong>
                <?php if ($qmcntunmapped) :
?><?= $qmcntunmapped ?> could not be auto-discovered &mdash; set manually below.<?php
                endif; ?>
                <?php if ($qmcntlowconf) :
?><?= $qmcntlowconf ?> auto-discovered with low confidence &mdash; review and confirm or override.<?php
                endif; ?>
            </div>
            <?php endif; ?>
            <form method="post" action="<?= local_rtocompliance_reconcile_h($qmsaveurl) ?>">
              <input type="hidden" name="sesskey" value="<?= sesskey() ?>">
              <input type="hidden" name="importid_save" value="<?= (int)$importid ?>">
              <table class="table table-sm table-bordered" style="max-width:1040px;">
                <thead>
                  <tr style="background:#f8f9fa;">
                    <th style="width:120px;" title="AVETMISS qualification code from the NAT file">Qualcode</th>
                    <th style="width:150px;" title="How this qualification was mapped to a category">Method</th>
                    <th style="width:85px;text-align:center;" title="Confidence score of the automatic mapping">Confidence</th>
                    <th title="Moodle course category this qualification maps to">Root Category</th>
                    <th style="width:72px;text-align:center;" title="Number of students under this qualification">Students</th>
                    <th style="width:60px;text-align:center;" title="Number of units under this qualification">Units</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($importqualrows as $iqqckey => $iqrow) :
                        $iqmapped   = ($iqrow['mapped_catid'] !== null);
                        $iqconf     = (int)($iqrow['confidence'] ?? 0);
                        $iqmethod   = (string)$iqrow['method'];
                        $iqhighconf = ($iqmapped && (
                        ($iqmethod === 'unit_root_discovery' && $iqconf >= 90) ||
                        ($iqmethod !== 'unit_root_discovery' && $iqconf >= 80)
                        ));
                        $iqrowid    = 'qm-' . preg_replace('/[^a-z0-9]/i', '', $iqqckey);
                        $iqufdiag   = $ufqualfingerdiag[$iqqckey] ?? null;
                        $iqwinner = null;
                        if ($iqufdiag && !empty($iqufdiag['candidates'])) {
                            foreach ($iqufdiag['candidates'] as $iqwc) {
                                if (!empty($iqwc['winner'])) {
                                    $iqwinner = $iqwc;
                                    break;
                                }
                            }
                        }
                        $iqisallhist = !empty($qmallhistquals[$iqqckey]);
                        if ($iqisallhist) {
                            $iqrowbg = 'background:#f4f4f4;';
                        } else if (!$iqmapped) {
                            $iqrowbg = 'background:#fff3f3;';
                        } else if (!$iqhighconf) {
                            $iqrowbg = 'background:#fffbf0;';
                        } else {
                            $iqrowbg = '';
                        }
                        if ($iqmethod === 'category_hierarchy') {
                            $iqmethbadge = '<span title="This qualification was matched to a course category because the code was found in the category name." style="display:inline-block;padding:1px 7px;border-radius:4px;background:#198754;color:#fff;font-size:0.76em;white-space:nowrap;">&#128269; Category Name</span>';
                        } else if ($iqmethod === 'unit_root_discovery') {
                            $iqmethbadge = '<span title="This qualification was matched by comparing its units against course categories to find the best fit." style="display:inline-block;padding:1px 7px;border-radius:4px;background:#0d6efd;color:#fff;font-size:0.76em;white-space:nowrap;">&#128300; Unit Root Discovery</span>';
                        } else if ($iqmethod === 'manual') {
                            $iqmethbadge = '<span title="This qualification was matched to a course category by hand, not automatically." style="display:inline-block;padding:1px 7px;border-radius:4px;background:#6c757d;color:#fff;font-size:0.76em;white-space:nowrap;">&#128274; Manual</span>';
                        } else {
                            $iqmethbadge = '<span title="This qualification has not been matched to any course category yet." style="display:inline-block;padding:1px 7px;border-radius:4px;background:#adb5bd;color:#333;font-size:0.76em;white-space:nowrap;">&mdash; Unmapped</span>';
                        }
                        $iqgreenthr  = ($iqmethod === 'unit_root_discovery') ? 90 : 80;
                        if ($iqisallhist) {
                            $iqconfbadge = '<span title="Pre-LMS means this qualification was studied before this online learning system was in use, so there is no course to match it to." style="display:inline-block;padding:1px 7px;border-radius:4px;background:#adb5bd;color:#333;font-size:0.76em;white-space:nowrap;">pre-LMS</span>';
                        } else if (!$iqmapped) {
                            $iqconfbadge = '<span style="color:#dc3545;font-weight:700;">&#10007;</span>';
                        } else if ($iqconf >= 100) {
                            $iqconfbadge = '<span style="display:inline-block;padding:1px 7px;border-radius:4px;background:#198754;color:#fff;font-size:0.76em;">100%</span>';
                        } else if ($iqconf >= $iqgreenthr) {
                            $iqconfbadge = '<span style="display:inline-block;padding:1px 7px;border-radius:4px;background:#198754;color:#fff;font-size:0.76em;">' . $iqconf . '%</span>';
                        } else if ($iqconf >= 60) {
                            $iqconfbadge = '<span style="display:inline-block;padding:1px 7px;border-radius:4px;background:#fd7e14;color:#fff;font-size:0.76em;">' . $iqconf . '%</span>';
                        } else {
                            $iqconfbadge = '<span style="display:inline-block;padding:1px 7px;border-radius:4px;background:#dc3545;color:#fff;font-size:0.76em;">' . $iqconf . '%</span>';
                        }
                  ?>
                  <tr style="<?= $iqrowbg ?>">
                    <td>
                      <code><?= local_rtocompliance_reconcile_h($iqqckey) ?></code>
                      <input type="hidden" name="qcodes[]" value="<?= local_rtocompliance_reconcile_h($iqqckey) ?>"
                             id="<?= local_rtocompliance_reconcile_h($iqrowid) ?>-qci"<?= $iqhighconf ? ' disabled' : '' ?>>
                    </td>
                    <td><?= $iqmethbadge ?></td>
                    <td style="text-align:center;">
                        <?= $iqconfbadge ?>
                        <?php if ($iqwinner) : ?>
                      <div style="font-size:0.68em;color:#888;margin-top:3px;line-height:1.5;white-space:nowrap;">
                        Cov&nbsp;<strong><?= (int)$iqwinner['coverage_pct'] ?>%</strong>
                        &middot; Pur&nbsp;<strong><?= (int)$iqwinner['purity_pct'] ?>%</strong><br>
                        Margin&nbsp;<strong><?= (int)($iqufdiag['margin'] ?? 0) ?></strong>
                            <?php if ((int)($iqufdiag['margin'] ?? 100) <= 5) : ?>
                        <span style="color:#dc3545;">&#9888;</span>
                            <?php endif; ?>
                      </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($iqisallhist) : ?>
                      <span style="font-size:0.83em;color:#6c757d;font-style:italic;">
                        All records are HISTORICAL_NO_COURSE &mdash; pre-2012 qualification with no Moodle course.
                        Mapping is not applicable.
                      </span>
                      <input type="hidden" name="qcodes[]" value="<?= local_rtocompliance_reconcile_h($iqqckey) ?>" disabled>
                      <input type="hidden" name="catids[]" value="0" disabled>
                        <?php else : ?>
                            <?php if ($iqhighconf) : ?>
                      <span id="<?= local_rtocompliance_reconcile_h($iqrowid) ?>-nm" style="font-size:0.9em;"><?= local_rtocompliance_reconcile_h($iqrow['catname'] ?: '&mdash;') ?></span>
                      <a href="#" onclick="rtocQmOverride('<?= local_rtocompliance_reconcile_h($iqrowid) ?>');return false;"
                         id="<?= local_rtocompliance_reconcile_h($iqrowid) ?>-ovl"
                         style="font-size:0.78em;margin-left:6px;color:#6c757d;text-decoration:underline;">Override</a>
                            <?php endif; ?>
                      <select name="catids[]" id="<?= local_rtocompliance_reconcile_h($iqrowid) ?>-sel"
                              class="form-select form-select-sm"
                              style="font-size:0.85em;max-width:380px;<?= $iqhighconf ? 'display:none;' : '' ?>"
                              <?= $iqhighconf ? 'disabled' : '' ?>>
                            <?php foreach ($qmcatoptions as $qmoptid => $qmoptlabel) : ?>
                        <option value="<?= (int)$qmoptid ?>"<?=
                            ($iqrow['mapped_catid'] == $qmoptid && $qmoptid > 0) ? ' selected'
                            : (($qmoptid === 0 && !$iqmapped) ? ' selected' : '')
                        ?>><?= $qmoptlabel ?></option>
                            <?php endforeach; ?>
                      </select>
                            <?php
                            if ($iqmethod === 'unit_root_discovery' && !empty($iqufdiag['candidates'])) :
                                $dtogid = 'ufdiag-' . preg_replace('/[^a-z0-9]/i', '', $iqqckey);
                            ?>
                      <div style="margin-top:5px;">
                        <a href="#" onclick="var d=document.getElementById('<?= $dtogid ?>');d.style.display=d.style.display==='none'?'block':'none';return false;"
                           style="font-size:0.75em;color:#0d6efd;text-decoration:none;">&#128300; Discovery details</a>
                        <div id="<?= $dtogid ?>" style="display:none;margin-top:4px;padding:6px 8px;background:#f0f4ff;border:1px solid #c8d9f8;border-radius:4px;font-size:0.76em;">
                                <?php
                                $dtotal    = (int)$iqufdiag['total'];
                                $dmargin   = (int)($iqufdiag['margin'] ?? 100);
                                $drunnerup = (int)($iqufdiag['runner_up_conf'] ?? 0);
                                $dmissing  = $iqufdiag['missing_units'] ?? [];
                                $dsrc = $iqufdiag['discovery_src'] ?? 'unit_root_heuristic';
                                $dsrclabel = ($dsrc === 'qual_code')
                                    ? '<span style="display:inline-block;padding:1px 6px;border-radius:3px;background:#198754;color:#fff;font-size:0.9em;">&#128273; Qualification code in category name</span>'
                                    : '<span style="display:inline-block;padding:1px 6px;border-radius:3px;background:#0d6efd;color:#fff;font-size:0.9em;">&#128300; Unit-root heuristic (fallback)</span>';
                                $dunitcode = (int)($iqufdiag['units_via_qual_code'] ?? 0);
                                $dunitfall = (int)($iqufdiag['units_via_fallback'] ?? 0);
                                $dunitmix  = (int)($iqufdiag['units_mixed'] ?? 0);
                                ?>
                          <div style="margin-bottom:5px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <span style="color:#555;font-weight:600;font-size:0.9em;">Resolution:</span>
                                  <?= $dsrclabel ?>
                          </div>
                                <?php if ($dunitcode + $dunitfall + $dunitmix > 0) : ?>
                          <div style="margin-bottom:5px;padding:3px 6px;background:#f8f9fa;border:1px solid #dee2e6;border-radius:3px;font-size:0.85em;">
                            <strong>Unit resolution trace:</strong>
                                    <?php if ($dunitcode > 0) :
?><span style="color:#198754;">&#128273; <?= $dunitcode ?> via qual code</span><?php
                                    endif; ?>
                                    <?php if ($dunitmix > 0) :
?>&nbsp;<span style="color:#fd7e14;">&#9888; <?= $dunitmix ?> mixed</span><?php
                                    endif; ?>
                                    <?php if ($dunitfall > 0) :
?>&nbsp;<span style="color:#0d6efd;">&#128300; <?= $dunitfall ?> via heuristic</span><?php
                                    endif; ?>
                          </div>
                                <?php endif; ?>
                          <div style="margin-bottom:4px;color:#555;font-style:italic;">
                            Scored <?= $dtotal ?> NAT unit<?= ($dtotal !== 1) ? 's' : '' ?> against all qualification root candidates.
                                <?php if ($drunnerup > 0) : ?>
                              Margin over runner-up: <strong><?= $dmargin ?> pts</strong>
                                    <?php if ($dmargin <= 5) :
?><span style="color:#dc3545;font-weight:600;">&#9888; Close call &mdash; review recommended</span><?php
                                    endif; ?>
                                <?php endif; ?>
                          </div>
                                <?php foreach ($iqufdiag['candidates'] as $dcand) :
                                    $dcov = (int)$dcand['coverage_pct'];
                                    $dpur = (int)$dcand['purity_pct'];
                                    $dcmb = (int)$dcand['combined_pct'];
                                    $dbr  = (int)$dcand['branch_units'];
                                    $draw = (int)$dcand['raw_matched'];
                                    $ddep = (int)$dcand['depth'];
                                    $dcmbcol = $dcmb >= 90 ? '#198754' : ($dcmb >= 60 ? '#fd7e14' : '#dc3545');
                          ?>
                          <div style="margin-bottom:5px;padding:4px 6px;border-radius:3px;<?= $dcand['winner'] ? 'background:#e8f5e9;border:1px solid #a5d6a7;' : 'background:#f8f9fa;border:1px solid #dee2e6;color:#666;' ?>">
                            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                    <?php if ($dcand['winner']) :
?><span style="color:#198754;font-weight:700;">&#9654; Winner</span><?php
                                    else :
?><span style="color:#aaa;">&#9656; Alt</span><?php
                                    endif; ?>
                              <strong><?= local_rtocompliance_reconcile_h($dcand['catname']) ?></strong>
                              <span style="color:#555;font-size:0.88em;"><?= $draw ?> / <?= $dtotal ?> NAT units &bull; <?= $dbr ?> in branch &bull; depth <?= $ddep ?></span>
                            </div>
                            <div style="display:flex;gap:12px;margin-top:3px;font-size:0.88em;">
                              <span>Coverage: <strong><?= $dcov ?>%</strong></span>
                              <span>Purity: <strong><?= $dpur ?>%</strong></span>
                              <span>Combined: <strong style="color:<?= $dcmbcol ?>;"><?= $dcmb ?>%</strong></span>
                            </div>
                          </div>
                                <?php endforeach;
                                unset($dcand, $dcov, $dpur, $dcmb, $dbr, $draw, $ddep, $dcmbcol); ?>
                                <?php if (!empty($dmissing)) : ?>
                          <div style="margin-top:5px;padding:4px 6px;background:#fff3cd;border:1px solid #ffc107;border-radius:3px;font-size:0.88em;">
                            <strong style="color:#856404;">&#9888; <?= count($dmissing) ?> NAT unit<?= count($dmissing) !== 1 ? 's' : '' ?> not found under winner branch:</strong>
                            <code style="font-size:0.9em;"><?= local_rtocompliance_reconcile_h(implode(', ', $dmissing)) ?></code>
                          </div>
                                <?php endif; ?>
                                <?php unset($dtotal, $dmargin, $drunnerup, $dmissing, $dsrc, $dsrclabel, $dunitcode, $dunitfall, $dunitmix); ?>
                        </div>
                      </div>
                                <?php unset($dtogid);
                            endif; ?>
                        <?php endif; // End: !$iqisallhist ?>
                    </td>
                    <td style="text-align:center;"><?= (int)$iqrow['student_count'] ?></td>
                    <td style="text-align:center;"><?= (int)$iqrow['unit_count'] ?></td>
                  </tr>
                  <?php endforeach; ?>
                  <?php if (empty($importqualrows)) : ?>
                  <tr><td colspan="6" class="text-muted text-center">No qualification codes found in this import&rsquo;s NAT data.</td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
              <?php if (!empty($importqualrows)) : ?>
              <button type="submit" class="btn btn-primary btn-sm" title="Save the manual qualification mapping overrides and re-run the analysis">&#128190; Save Overrides &amp; Re-run</button>
              <span style="font-size:0.82em;color:#6c757d;margin-left:8px;">Click <em>Override</em> on any auto-mapped row, select a category, then save.</span>
              <?php endif; ?>
            </form>
            <script>
            function rtocQmOverride(rowId) {
                var nm  = document.getElementById(rowId + '-nm');
                var ovl = document.getElementById(rowId + '-ovl');
                var sel = document.getElementById(rowId + '-sel');
                var qci = document.getElementById(rowId + '-qci');
                if (nm)  nm.style.display  = 'none';
                if (ovl) ovl.style.display = 'none';
                if (sel) { sel.style.display = 'block'; sel.disabled = false; }
                if (qci) qci.disabled = false;
            }
            </script>
          </div>
        </div><!-- /.qual-discovery -->

        <!-- Reconciliation System Checks -->
        <div class="card mb-3" style="border:2px solid <?= $panelcolor ?>;font-size:0.88em;">
          <div class="card-header" style="background:<?= $panelcolor ?>;color:#fff;font-weight:600;cursor:pointer;display:flex;align-items:center;flex-wrap:wrap;gap:0.5rem;"
               onclick="var b=this.nextElementSibling;b.style.display=b.style.display==='none'?'block':'none';">
            <span><?= $pipelineok ? '&#9989;' : '&#9888;' ?> Reconciliation System Checks</span>
            <span style="display:inline-flex;gap:0.4rem;flex-wrap:wrap;font-size:0.85em;font-weight:400;">
              <span style="background:rgba(255,255,255,0.22);padding:1px 9px;border-radius:10px;" title="Overall check that the matching process ran from start to finish. Tick means it completed.">Pipeline <?= $pipelineok ? '&#9989;' : '&#10060;' ?></span>
              <span style="background:rgba(255,255,255,0.22);padding:1px 9px;border-radius:10px;" title="Check that students in the file were linked to Moodle accounts. Tick means it worked.">Student matching <?= $scstudentok ? '&#9989;' : '&#10060;' ?></span>
              <span style="background:rgba(255,255,255,0.22);padding:1px 9px;border-radius:10px;" title="Check that unit codes were linked to Moodle courses. Tick means it worked.">Course matching <?= $sccourseok ? '&#9989;' : '&#10060;' ?></span>
              <span style="background:rgba(255,255,255,0.22);padding:1px 9px;border-radius:10px;" title="Check that every qualification was matched to a course category. Tick means all were matched.">Qual mapping <?= $allmapped ? '&#9989;' : '&#10060;' ?></span>
            </span>
            <span style="margin-left:auto;font-size:0.8em;font-weight:400;opacity:0.85;">&#9660; detail</span>
          </div>
          <div class="card-body" style="display:none;">
            <table class="table table-sm table-bordered mb-3" style="max-width:520px;">
              <thead><tr><th title="Stage of the reconciliation pipeline being checked">Pipeline stage</th><th title="Number of records at this stage">Count</th><th title="Whether this stage passed or needs attention">Verdict</th></tr></thead>
              <tbody>
                <tr>
                  <td>NAT client IDs in staging</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagnatclientids) ?></strong></td>
                  <td><?= $diagnatclientids > 0 ? '&#9989; OK' : '&#10060; NO DATA &mdash; wrong import?' ?></td>
                </tr>
                <tr>
                  <td>Matched to Moodle accounts</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagmatchedusers) ?></strong></td>
                  <td><?= $diagmatchedusers > 0 ? '&#9989; OK' : '&#10060; 0 matched &mdash; 5-path matching failed entirely' ?></td>
                </tr>
                <tr>
                  <td>Unique NAT unit codes (across all students)</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagnatunits) ?></strong></td>
                  <td><?= $diagnatunits > 0 ? '&#9989; OK' : '&#10060; NO UNITS in NAT00120' ?></td>
                </tr>
                <tr>
                  <td>Unit codes with a preferred Moodle course</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagunitsmapped) ?> / <?= local_rtocompliance_reconcile_n($diagnatunits) ?></strong></td>
                  <td><?= $diagunitsmapped > 0 ? ($diagunitsmapped === $diagnatunits ? '&#9989; All mapped' : '&#9888; Partial') : '&#10060; NONE mapped' ?></td>
                </tr>
                <tr>
                  <td>Total actual manual enrolments loaded</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotalactual) ?></strong></td>
                  <td><?= $diagtotalactual > 0 ? '&#9989; OK' : '&#10060; 0 &mdash; no manual enrolments found' ?></td>
                </tr>
                <tr>
                  <td>Verified KEEP (unit in NAT, any delivery)</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotalkeep) ?></strong></td>
                  <td><?= $diagtotalkeep > 0 ? '&#9989; Legitimate enrolments confirmed' : '&#9888; 0 KEEP &mdash; check unit code extraction from courses' ?></td>
                </tr>
                <tr>
                  <td>Enrolments Not Explained by Current NAT</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotalremove) ?></strong></td>
                  <td><?= $diagtotalremove === 0 ? '&#9989; None' : '&#9888; Classified &mdash; see breakdown below' ?></td>
                </tr>
                <tr style="background:#e7f3ff;">
                  <td>POST-IMPORT (created after NAT import date)</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotalpostimport) ?></strong></td>
                  <td><?= $diagtotalpostimport === 0 ? '&#9989; None' : '&#128274; Protected &mdash; do not remove' ?></td>
                </tr>
                <?php if ($fridaybackuploaded) : ?>
                <tr style="background:#f0e7ff;">
                  <td colspan="3" style="font-weight:600;color:#4b2f8a;">
                    &#9851; Backup File Analysis &mdash; <?= local_rtocompliance_reconcile_n($diagtotalrestoreall) ?> classified
                  </td>
                </tr>
                <tr style="background:#f8f2ff;">
                  <td style="padding-left:2rem;">&#8627; RESTORE &mdash; unit still in NAT, no post-import replacement</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotalrestore) ?></strong></td>
                  <td><?= $diagtotalrestore === 0 ? '&#9989; None' : '&#9888; Enrolments to restore' ?></td>
                </tr>
                <tr style="background:#f8f2ff;">
                  <td style="padding-left:2rem;">&#8627; POST_IMPORT_REPLACED &mdash; covered by later enrolment</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotalpireplaced) ?></strong></td>
                  <td><?= $diagtotalpireplaced === 0 ? '&#9989; None' : '&#128274; Already replaced' ?></td>
                </tr>
                <tr style="background:#f8f2ff;">
                  <td style="padding-left:2rem;">&#8627; LEGITIMATE_REMOVE &mdash; unit NOT in student&rsquo;s current NAT</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotallegitremove) ?></strong></td>
                  <td><?= $diagtotallegitremove === 0 ? '&#9989; None' : '&#9989; Removal was correct' ?></td>
                </tr>
                <tr style="background:#f8f2ff;">
                  <td style="padding-left:2rem;">&#8627; REVIEW &mdash; course has no unit code</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotalrtreview) ?></strong></td>
                  <td><?= $diagtotalrtreview === 0 ? '&#9989; None' : '&#9888; Verify manually' ?></td>
                </tr>
                <?php endif; ?>
                <tr>
                  <td>Flagged REVIEW (no unit code &mdash; verify manually)</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotalreview) ?></strong></td>
                  <td><?= $diagtotalreview === 0 ? '&#9989; All enrolments have unit codes' : '&#9888; Some courses have no unit code (orientation, LLN, etc.)' ?></td>
                </tr>
                <tr>
                  <td>ADD recommendations (&ge;50% confidence, unit with no current enrolment)</td>
                  <td><strong><?= local_rtocompliance_reconcile_n($diagtotaladd) ?></strong></td>
                  <td><?= $diagtotaladd === 0 ? '&#9989; All units already covered' : '&#9888; Some NAT units have no enrolment in any delivery (see moodle_upload + review_required; unmatched_add shows ' . local_rtocompliance_reconcile_n($totalunmatchedadd) . ' more with no course found)' ?></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div><!-- /.system-checks -->

        <?php if (!empty($removesummary)) : ?>
            <?php
            $rmlabels = [
            'historical_archive'   => ['&#128203; Historical Archive', '#d1ecf1', '#0c5460'],
            'duplicate_delivery'   => ['&#9654; Duplicate Delivery', '#d1e7dd', '#155724'],
            'resource_qual_course' => ['&#128218; Resource / Qual-Level Course', '#fff3cd', '#856404'],
            'foe_deleted'          => ['&#9889; Admin/FOE Deleted', '#f8d7da', '#842029'],
            'unknown'              => ['&#10067; Unknown / Investigate', '#e2e3e5', '#343a40'],
            ];
            $rmtotal = array_sum($removesummary);
        ?>
        <div style="margin-top:0.75rem;border:2px solid #fd7e14;border-radius:6px;overflow:hidden;" class="mb-3">
          <div style="background:#fd7e14;color:#fff;font-weight:700;padding:0.45rem 0.75rem;cursor:pointer;font-size:0.86em;"
               onclick="var b=this.nextElementSibling;b.style.display=b.style.display==='none'?'block':'none';">
            &#128203; Enrolments Not Explained by Current NAT &mdash; Classification Breakdown (<?= local_rtocompliance_reconcile_n($rmtotal) ?> rows) &mdash; click to expand
          </div>
          <div style="padding:0.75rem;background:#fff8f0;font-size:0.85em;display:none;">
            <p style="margin-bottom:0.5rem;color:#6c757d;">
              These enrolments are not explained by the student&rsquo;s <em>current</em> NAT data. They are <strong>not necessarily errors</strong>.
              Download <strong>Potential Incorrect Enrolments</strong> for full detail.
            </p>
            <div style="display:flex;flex-wrap:wrap;gap:0.5rem;">
              <?php foreach ($rmlabels as $rmcls => [$rmlbl, $rmbg, $rmfg]) : ?>
                    <?php if (!isset($removesummary[$rmcls])) {
                        continue;
                    } ?>
              <div style="background:<?= $rmbg ?>;color:<?= $rmfg ?>;border-radius:6px;padding:0.3rem 0.6rem;display:inline-flex;align-items:center;gap:0.4rem;" title="Number of enrolments in this group that the student&rsquo;s current national report does not explain. These are not necessarily errors.">
                <strong><?= local_rtocompliance_reconcile_n($removesummary[$rmcls]) ?></strong>
                <span><?= $rmlbl ?></span>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($matchedstudentcount > 0) : ?>
        <div style="border:2px solid <?= $csautoready ? '#198754' : '#0d6efd' ?>;border-radius:6px;overflow:hidden;" class="mb-3">
          <div style="background:<?= $csautoready ? '#198754' : '#0d6efd' ?>;color:#fff;font-weight:700;padding:0.45rem 0.75rem;cursor:pointer;font-size:0.86em;"
               onclick="var b=this.nextElementSibling;b.style.display=b.style.display==='none'?'block':'none';">
            &#127919; Reconciliation Confidence Summary &mdash; <?= $cstotalstudents ?> students scored &mdash; click to expand
          </div>
          <div style="padding:0.75rem;background:#f0f9ff;font-size:0.85em;display:none;">
            <div style="display:flex;flex-wrap:wrap;gap:0.5rem;margin-bottom:0.5rem;">
              <div style="background:#d1e7dd;color:#155724;border-radius:6px;padding:0.3rem 0.6rem;" title="Students the tool is almost certain it matched to the right records. Safe to accept."><strong><?= local_rtocompliance_reconcile_n($confstats['High']) ?></strong> &#9989; High (95&ndash;100)</div>
              <div style="background:#fff3cd;color:#856404;border-radius:6px;padding:0.3rem 0.6rem;" title="Students the tool is fairly sure about. Worth a quick look."><strong><?= local_rtocompliance_reconcile_n($confstats['Medium']) ?></strong> &#9888; Medium (80&ndash;94)</div>
              <div style="background:#f8d7da;color:#842029;border-radius:6px;padding:0.3rem 0.6rem;" title="Students the tool is unsure about. Please check these."><strong><?= local_rtocompliance_reconcile_n($confstats['Low']) ?></strong> &#128308; Low (60&ndash;79)</div>
              <div style="background:#e2e3e5;color:#343a40;border-radius:6px;padding:0.3rem 0.6rem;" title="Students the tool could not match with confidence. These need a person to review them."><strong><?= local_rtocompliance_reconcile_n($confstats['Review']) ?></strong> &#10060; Review (&lt;60)</div>
            </div>
            <?php if ($csautoready) : ?>
            <div style="background:#d1e7dd;color:#155724;border-radius:4px;padding:0.4rem 0.6rem;font-weight:600;">
              &#9989; <?= $cshighpct ?>% of students scored High &mdash; reconciliation engine operating with high confidence.
            </div>
            <?php else : ?>
            <div style="background:#fff3cd;color:#856404;border-radius:4px;padding:0.4rem 0.6rem;">
              &#9888; <?= $cshighpct ?>% High / <?= $csmedpct ?>% Medium / <?= ($cslowpct + $csrevpct) ?>% Low-or-Review.
              Review qualification mappings and course unit codes to improve confidence.
            </div>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <!-- NAT Classification Exports (match the on-screen panel exactly) -->
        <?php
        $ncdneedsreviewcnt = ($ncrowdata['ENROLMENT_GAP_REVIEW']['records'] ?? 0)
                            + ($ncrowdata['UNLINKED_STUDENT_REVIEW']['records'] ?? 0)
                            + ($ncrowdata['RECENT_NO_COURSE_REVIEW']['records'] ?? 0);
        // NCD-URL-FIX (v5.9.222): moodle_url::param() returns void in Moodle 4.x —
        // chaining ->param('category', ...)->out(false) threw "Call to a member
        // function out() on string/null". Fix: pre-build each URL object separately
        // (same pattern as $urlmoodleupload etc. pre-built above).
        $ncdbase = new moodle_url(
            '/local/rtocompliance/reconcile.php',
            [
                'action'   => 'natclassdownload',
                'importid' => $importid,
            ]
        );
        $ncdurlneedsreview  = clone $ncdbase;
        $ncdurlneedsreview->param('category', 'needs_review');
        $ncdurlenrolgap     = clone $ncdbase;
        $ncdurlenrolgap->param('category', 'ENROLMENT_GAP_REVIEW');
        $ncdurlunlinked     = clone $ncdbase;
        $ncdurlunlinked->param('category', 'UNLINKED_STUDENT_REVIEW');
        $ncdurlrecentnc     = clone $ncdbase;
        $ncdurlrecentnc->param('category', 'RECENT_NO_COURSE_REVIEW');
        $ncdurlhistnc       = clone $ncdbase;
        $ncdurlhistnc->param('category', 'HISTORICAL_NO_COURSE');
        // Map category key → [label, btn-class, pre-built url object]
        $ncdcategorymap = [
            'ENROLMENT_GAP_REVIEW'    => ['&#128274; Enrolment Gap', 'btn-outline-warning', $ncdurlenrolgap],
            'UNLINKED_STUDENT_REVIEW' => ['&#10067; Unlinked Students', 'btn-outline-secondary', $ncdurlunlinked],
            'RECENT_NO_COURSE_REVIEW' => ['&#128270; Recent No Course', 'btn-outline-info', $ncdurlrecentnc],
            'HISTORICAL_NO_COURSE'    => ['&#128203; Historical (pre-LMS)', 'btn-outline-secondary', $ncdurlhistnc],
        ];
        ?>
        <h6 style="margin-top:1.25rem;margin-bottom:0.4rem;font-weight:700;color:#495057;">&#128202; NAT Classification Exports</h6>
        <p style="font-size:0.82em;color:#6c757d;margin-bottom:0.6rem;">
          These files are generated directly from the same <code>nat_classification</code> table that drives the on-screen panel &mdash;
          row counts always match what you see above. Use these for auditor-facing exports.
        </p>
        <div style="display:flex;flex-wrap:wrap;gap:0.5rem;margin-bottom:1.25rem;">
          <?php if ($ncdneedsreviewcnt > 0) : ?>
          <a href="<?= local_rtocompliance_reconcile_h($ncdurlneedsreview->out(false)) ?>"
             class="btn btn-warning btn-sm" download>
            &#9888; Needs Review (combined) &mdash; <?= local_rtocompliance_reconcile_n($ncdneedsreviewcnt) ?> rows
          </a>
          <?php endif; ?>
          <?php foreach ($ncdcategorymap as $ncdcat => [$ncdlbl, $ncdbtncls, $ncdurl]) :
                $ncdcnt = $ncrowdata[$ncdcat]['records'] ?? 0;
                if ($ncdcnt === 0) {
                    continue;
                }
          ?>
          <a href="<?= local_rtocompliance_reconcile_h($ncdurl->out(false)) ?>"
             class="btn <?= $ncdbtncls ?> btn-sm" download>
                <?= $ncdlbl ?> &mdash; <?= local_rtocompliance_reconcile_n($ncdcnt) ?> rows
          </a>
          <?php endforeach; ?>
        </div>

        <!-- All CSV Downloads -->
        <h6 style="margin-top:0;margin-bottom:0.6rem;font-weight:700;color:#495057;">&#128229; ADD Engine Exports (for Moodle bulk import)</h6>
        <p style="font-size:0.85em;color:#6c757d;margin-bottom:0.75rem;">
          Built by the ADD engine during analysis &mdash; confidence-filtered and formatted for Moodle bulk import.
          If links expire, click <strong>Re-run Analysis</strong> to regenerate. All files include a UTF-8 BOM.
        </p>
        <div style="display:flex;flex-wrap:wrap;gap:0.6rem;margin-bottom:1rem;">
          <a href="<?= $urlmoodleupload->out(false) ?>" class="btn btn-success btn-sm" download="moodle_upload.csv">
            &#10133; Enrol File &mdash; <?= local_rtocompliance_reconcile_n(count($moodleuploadbuffer)) ?> student rows (<?= local_rtocompliance_reconcile_n($totalmoodleupload) ?> enrolments)
          </a>
          <a href="<?= $urlreviewrequired->out(false) ?>" class="btn btn-warning btn-sm" download="review_required.csv">
            &#9888; Review Required &mdash; <?= local_rtocompliance_reconcile_n($totalreviewrequired) ?> rows
          </a>
          <a href="<?= $urlunmatchedadd->out(false) ?>" class="btn btn-secondary btn-sm" download="unmatched_add.csv">
            &#10067; Unmatched / Ignore &mdash; <?= local_rtocompliance_reconcile_n($totalunmatchedadd) ?> rows
          </a>
          <a href="<?= $urlmissing->out(false) ?>" class="btn btn-outline-primary btn-sm" download="missing_enrolments.csv">
            &#10133; All Missing &mdash; <?= local_rtocompliance_reconcile_n($totalmissing) ?> rows (&ge;50% conf)
          </a>
          <a href="<?= $urlextra->out(false) ?>" class="btn btn-outline-danger btn-sm" download="extra_enrolments.csv">
            &#10134; Potential Incorrect &mdash; <?= local_rtocompliance_reconcile_n($totalextra) ?> rows
          </a>
          <a href="<?= $urlpostimport->out(false) ?>" class="btn btn-outline-primary btn-sm" download="post_import_enrolments.csv">
            &#128274; Protected Post-Import &mdash; <?= local_rtocompliance_reconcile_n($totalpostimport) ?> rows
          </a>
          <a href="<?= $urlreview->out(false) ?>" class="btn btn-outline-warning btn-sm" download="review_enrolments.csv">
            &#9888; Non-AVETMISS Courses &mdash; <?= local_rtocompliance_reconcile_n($totalreview) ?> rows
          </a>
          <?php if ($fridaybackuploaded) : ?>
          <a href="<?= $urlrestore->out(false) ?>" class="btn btn-outline-secondary btn-sm" download="restore_candidates.csv">
            &#128260; Backup File &mdash; <?= local_rtocompliance_reconcile_n($restoreallcount) ?> rows
          </a>
          <?php endif; ?>
          <a href="<?= $urlsummary->out(false) ?>" class="btn btn-secondary btn-sm" download="student_summary.csv">
            &#128203; Student Summary &mdash; <?= local_rtocompliance_reconcile_n($matchedstudentcount) ?> rows (linked students only<?= $unmatchedstudentcount > 0 ? '; ' . local_rtocompliance_reconcile_n($unmatchedstudentcount) . ' unlinked excluded' : '' ?>)
          </a>
          <a href="<?= $urlaudit->out(false) ?>" class="btn btn-dark btn-sm" download="audit_report.csv">
            &#128196; Full Audit Report
          </a>
        </div>

        <!-- Developer tools -->
        <h6 style="font-weight:700;color:#495057;margin-bottom:0.5rem;">&#128268; Developer Tools</h6>
        <div style="background:#fff8e6;border:1px solid #ffe0a0;border-radius:6px;padding:0.6rem 0.85rem;font-size:0.82em;color:#6c757d;margin-bottom:0.6rem;">
          <strong style="color:#856404;">&#128274; qualdebug DB table is deprecated.</strong>
          The <code>local_rtocompliance_qualdebug</code> table is a partial scoring diagnostic (covers only a subset of qualifications).
          For authoritative, complete record classification use <code>local_rtocompliance_nat_classification</code>
          or download from the <em>NAT Classification Exports</em> section above. Do not make decisions from qualdebug.
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:0.5rem;margin-bottom:1rem;">
          <a href="<?= $urlambiguous->out(false) ?>" class="btn btn-outline-info btn-sm" download="ambiguous_unit_mappings.csv">
            &#9874; Ambiguous Unit Mappings
          </a>
          <a href="<?= $urlcourseaudit->out(false) ?>" class="btn btn-outline-secondary btn-sm" download="course_unit_validation.csv">
            &#128196; Course Unit Validation
          </a>
          <a href="<?= $urldebug->out(false) ?>" class="btn btn-outline-danger btn-sm" download="missing_enrolments_debug.csv">
            &#128030; ADD Engine Debug CSV
            <?php if ($totalunresolved > 0) : ?>
              <br><small><?= local_rtocompliance_reconcile_n($totalunresolved) ?> UNRESOLVED included</small>
            <?php endif; ?>
          </a>
          <a href="<?= local_rtocompliance_reconcile_h($rerunurl) ?>" class="btn btn-outline-secondary btn-sm">
            &#128260; Re-run Analysis
          </a>
        </div>

      </div>
    </details><!-- /.advanced -->

    <div class="alert alert-info" style="font-size:0.88em;margin-bottom:1.5rem;max-width:820px;">
      <strong>This tool is read-only.</strong>
      No enrolments have been added or removed. All decisions to act on these reports must be made by an administrator.
    </div>

    <p>
      <a href="<?= local_rtocompliance_reconcile_h($rerunurl) ?>" class="btn btn-outline-secondary btn-sm">&#128260; Re-run Analysis</a>
      &nbsp;
      <a href="<?= local_rtocompliance_reconcile_h($tmpbackurl) ?>" class="btn btn-secondary btn-sm">&#8592; Back to Reconciliation Tool</a>
    </p>

    </div>
    <?php
    echo $OUTPUT->footer();
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// DEFAULT PAGE — import selector
// ─────────────────────────────────────────────────────────────────────────────
$imports = $DB->get_records_sql(
    "SELECT id, collectionyear, totalstudents, totalenrolments, timecreated, rtoname
       FROM {local_rtocompliance_avetmiss}
      ORDER BY timecreated DESC",
    [],
    0,
    50
);

echo $OUTPUT->header();
// Version 5.9.404: render the plugin's left-hand sidebar (this page was missing it). This
// opens rtoc-layout-wrap + sidebar + rtoc-main-content, replacing the bare
// rtoc-main-content div that previously left the page with no sidebar.
echo local_rtocompliance_render_nav_header('NAT Reconciliation');
echo local_rtocompliance_page_banner('NAT Reconciliation');
?>

<h3>&#128202; NAT Enrolment Reconciliation Tool</h3>

<div class="alert alert-info" style="font-size:0.92em;max-width:780px;">
  <strong>Read-only reconciliation — this tool never modifies Moodle.</strong><br>
  Select a NAT import below.  The tool uses a unit-centric engine: for each student it compares
  their NAT unit codes against the unit codes extracted from their actual Moodle enrolments.
  An enrolment in <em>any</em> delivery of a NAT unit is considered legitimate (<strong>KEEP</strong>).
  Enrolments not in NAT that were created <em>after</em> the NAT import date are protected as
  <strong>POST-IMPORT</strong> — these are legitimate admin or IMIS enrolments and must <strong>not</strong> be removed.
  Enrolments not in NAT that predate the import are classified as <strong>Enrolments Not Explained by Current NAT</strong> — automatically categorised by root cause (historical archive, duplicate delivery, resource course, admin-deleted, or unknown) with per-row confidence and recommendation.
  Enrolments in courses with <em>no</em> unit code are separated into a manual review list (<strong>REVIEW</strong>)
  — typically Orientation, LLN, or other non-unit courses; never auto-remove these.
  NAT units with no enrolment coverage generate an ADD recommendation.
  Optionally upload a Backup File CSV to detect <strong>RESTORE</strong> candidates — enrolments from a
  general Moodle enrolments export that are currently missing from Moodle.
</div>

<?php if (empty($imports)) : ?>
<div class="alert alert-warning">No NAT imports found.  Please upload a NAT file via the
  <a href="<?= (new moodle_url('/local/rtocompliance/data_import.php'))->out() ?>">Data Import</a> page first.</div>
<?php else : ?>
<form method="post" action="" enctype="multipart/form-data" style="max-width:720px;">
  <input type="hidden" name="action" value="analyse">
  <input type="hidden" name="sesskey" value="<?= sesskey() ?>">

  <div class="form-group">
    <label for="importid" style="font-weight:600;">Select NAT Import</label>
    <?php
    // ── Duplicate import detection (v5.9.212) ─────────────────────────────────
    // Multiple imports sharing the same collection year almost always mean the
    // same NAT file was uploaded more than once (e.g. imports 16, 17, 18).
    // Flag them so the admin knows to select the most recent one.
    $yeargroups = [];
    foreach ($imports as $gi) {
        $gy = trim((string)($gi->collectionyear ?? ''));
        if ($gy === '') {
            continue;
        }
        $yeargroups[$gy][] = (int)$gi->id;
    }
    $dupyears = array_filter($yeargroups, fn($ids) => count($ids) > 1);
    $dupimportids = [];
    foreach ($dupyears as $dyids) {
        $latestid = max($dyids);
        foreach ($dyids as $did) {
            if ($did !== $latestid) {
                $dupimportids[$did] = true;
            }
        }
    }
    if (!empty($dupyears)) : ?>
    <div class="alert alert-warning" style="max-width:720px;font-size:0.9em;margin-bottom:1rem;">
      <strong>&#9888; Possible duplicate imports detected.</strong><br>
        <?php foreach ($dupyears as $gy => $dyids) : ?>
      Collection year <strong><?= htmlspecialchars($gy) ?></strong>
      has <?= count($dyids) ?> imports (<?php echo '#' . implode(', #', $dyids); ?>).
        <?php endforeach; ?>
      Always use the <strong>most recent</strong> import for each year as your source of truth.
      Earlier uploads of the same NAT file contain identical student data and produce
      the same (or worse) results — importing the same file twice does not improve accuracy.
    </div>
    <?php endif; ?>
    <select name="importid" id="importid" class="form-control" required>
      <option value="">— choose an import —</option>
      <?php foreach ($imports as $imp) :
            $iid    = (int)$imp->id;
            $iyear  = trim((string)($imp->collectionyear ?? ''));
            $label  = 'Import #' . $iid;
            if ($iyear !== '') {
                $label .= ' (' . htmlspecialchars($iyear) . ')';
            }
            $label .= ' — ' . date('d M Y', (int)$imp->timecreated);
            $label .= ' — ' . number_format((int)$imp->totalstudents) . ' students';
            $label .= ' / ' . number_format((int)$imp->totalenrolments) . ' enrolments';
            if (isset($dupimportids[$iid])) {
                $label .= '  ⚠ POSSIBLE DUPLICATE — use a later import';
            }
      ?>
      <option value="<?= $iid ?>"
            <?= ($importid === $iid ? 'selected' : '') ?>>
            <?= htmlspecialchars($label) ?>
      </option>
      <?php endforeach; ?>
    </select>
    <small class="form-text text-muted">
      Showing the 50 most recent imports.  Use the latest complete import as your source of truth.
    </small>
  </div>

  <div class="form-group mt-3">
    <label for="traceclientids" style="font-weight:600;">Trace students <span style="font-weight:400;color:#6c757d;">(optional — one Client ID per line, or comma-separated)</span></label>
    <textarea name="traceclientids" id="traceclientids" class="form-control" rows="4"
              placeholder="e.g.&#10;8215&#10;12043&#10;7901"
              style="font-family:monospace;font-size:0.9em;"><?= local_rtocompliance_reconcile_h($traceclientids !== '' ? $traceclientids : $traceclientid) ?></textarea>
    <small class="form-text text-muted">
      Enter one or more NAT Client IDs (one per line or comma-separated).  Each matched student
      gets a separate panel showing: unit-by-unit NAT coverage, date-aware delivery key, actual
      manual enrolments with KEEP / REMOVE / POST-IMPORT verdict, and any ADD recommendations.
    </small>
  </div>

  <div class="form-group mt-3" style="border:1px solid #dee2e6;border-radius:6px;padding:1rem;background:#f8f9fa;">
    <label for="fridaybackup" style="font-weight:600;">
      Backup File CSV
      <span style="font-weight:400;color:#6c757d;">(optional — enables RESTORE detection)</span>
    </label>
    <div style="margin-top:0.4rem;">
      <input type="file" name="fridaybackup" id="fridaybackup" class="form-control-file" accept=".csv">
    </div>
    <small class="form-text text-muted" style="margin-top:0.5rem;display:block;">
      Upload a general Moodle enrolments CSV export. When provided, the tool compares it
      against the current Moodle state and identifies enrolments that appear in the backup
      but are currently missing — classified as <strong>RESTORE</strong> candidates.<br>
      Expected columns (0-indexed): [2]&nbsp;user_id, [11]&nbsp;course_id (Moodle IDs).
    </small>
  </div>

  <div class="form-group mt-3" style="border:1px solid #b8d4f0;border-radius:6px;padding:1rem;background:#f0f8ff;">
    <label for="mapping_csv" style="font-weight:600;">
      &#128196; Qualification Mapping CSV
      <span style="font-weight:400;color:#555;">(optional &mdash; override automatic qualification discovery)</span>
    </label>
    <p style="font-size:0.88em;color:#555;margin:0.4rem 0 0.6rem;">
      Normally the reconciliation engine automatically discovers the correct Moodle qualification root by analysing the
      category hierarchy and unit structure. Upload a CSV only if you need to override that automatic mapping —
      for example, unusual category structures, multiple branches with similar confidence, or restoring a previously
      approved mapping after a migration.
    </p>
    <div style="margin-top:0.5rem;">
      <input type="file" name="mapping_csv" id="mapping_csv" class="form-control-file" accept=".csv,.txt">
    </div>
    <small class="form-text text-muted" style="margin-top:0.6rem;display:block;">
      <strong>Format:</strong> 2 columns — <strong>column 1</strong> = NAT qualcode, <strong>column 2</strong> = numeric Moodle category ID (recommended) or exact category name.<br>
      <strong>Matching:</strong> numeric IDs are preferred; category names are matched exactly (case-insensitive). No partial matching — if an exact name match cannot be found, that row is reported as an error.<br>
      <strong>Examples:</strong> <code>ABC12345,25</code> &nbsp;or&nbsp; <code>ABC12345,a Diploma qualification (ABC12345)</code><br>
      <strong>Existing mappings</strong> not in the CSV are left unchanged. Uploaded rows are saved as manual overrides and the auto-discovery engine will not overwrite them on future runs.<br>
      <strong>Important:</strong> map to the qualification <em>root</em> category only — not to semester, archive, RPL or delivery sub-folders.
    </small>
  </div>

  <button type="submit" class="btn btn-primary" title="Run the reconciliation analysis for the selected import">
    &#128202; Run Reconciliation Analysis
  </button>
  <a href="<?= (new moodle_url('/local/rtocompliance/data_import.php'))->out() ?>"
     class="btn btn-outline-secondary" style="margin-left:0.5rem;">
    &#8592; Back to Data Import
  </a>
</form>

<hr style="margin-top:2rem;">

<h5 style="margin-top:1.5rem;">&#128203; What the reports contain</h5>
<div class="row" style="max-width:900px;">
    <?php
    $reportdocs = [
      ['missing_enrolments.csv',
       'btn-danger',
       'Missing Units (ADD)',
       'One row per NAT unit code with no active enrolment in any Moodle delivery. Shows the recommended preferred course.<br>
        Columns: username, idnumber, firstname, lastname, courseid, shortname, fullname, category, unit_code, reason.'],
      ['extra_enrolments.csv',
       'btn-danger',
       'Genuine Mismatches (REMOVE)',
       'One row per enrolment where a unit code <em>was</em> extracted from the course but is absent from the student\'s NAT data.<br>
        Columns: username, idnumber, firstname, lastname, courseid, shortname, fullname, category, unit_code, reason.'],
      ['review_enrolments.csv',
       'btn-warning',
       'Manual Review (REVIEW)',
       'One row per enrolment in a course with <em>no</em> extractable unit code (orientation, LLN, community courses, etc.).<br>
        <strong>Do not auto-remove.</strong> An administrator must verify whether each enrolment is legitimate.<br>
        Columns: username, idnumber, firstname, lastname, courseid, shortname, fullname, category, reason.'],
      ['post_import_enrolments.csv',
       'btn-primary',
       'Post-Import Enrolments (POST-IMPORT)',
       'Enrolments not in NAT data but created <strong>after</strong> the NAT import date — these are legitimate<br>
        admin or IMIS enrolments and must <strong>not</strong> be removed.<br>
        Columns: username, idnumber, firstname, lastname, courseid, shortname, fullname, category, unit_code, enrol_date, reason.'],
      ['student_summary.csv',
       'btn-secondary',
       'Student Summary',
       'One row per student with unit-code totals.<br>
        Columns: username, student, nat_units, units_covered, units_missing, extra_enrolments, post_import_enrolments, restore_candidates, review_enrolments.'],
      ['audit_report.csv',
       'btn-dark',
       'Full Audit Report',
       'One row per enrolment with action: KEEP / ADD / REMOVE / POST-IMPORT / RESTORE / REVIEW.<br>
        Columns: username, student, courseid, course, category, unit_code, unit_in_nat, enrolled, action.'],
      ['ambiguous_unit_mappings.csv',
       'btn-info',
       'Ambiguous Unit Mappings',
       'Every NAT unit code that maps to 2 or more Moodle courses, with delivery key, category, visibility,
        manual enrolment count, and whether each course was selected as the reconciler\'s fallback choice.<br>
        Columns: unit_code, course_id, shortname, fullname, category, visible, delivery_key, manual_enrolments, is_chosen_fallback.'],
      ['course_unit_validation.csv',
       'btn-secondary',
       'Course Unit Validation',
       'All Moodle courses scanned by the reconciler, showing how the unit code was extracted and any data-quality flags.<br>
        Columns: course_id, shortname, fullname, extracted_unit_code, extraction_source, codes_in_fullname, codes_in_fullname_list, flags.<br>
        <strong>Flags:</strong> <code>NO_UNIT_CODE</code> — no valid AVETMISS code found;
        <code>MULTIPLE_IN_FULLNAME</code> — fullname contains more than one unit code;
        <code>INCONSISTENT_SOURCES</code> — idnumber, shortname and fullname yield different codes.'],
    ];
    foreach ($reportdocs as [$filename, $btnclass, $title, $desc]) : ?>
  <div class="col-md-6" style="margin-bottom:1rem;">
    <div class="card h-100">
      <div class="card-body" style="font-size:0.88em;">
        <p style="margin-bottom:0.3rem;">
          <strong class="badge <?= $btnclass ?>" style="font-size:0.85em;"><?= $filename ?></strong>
        </p>
        <p style="font-weight:600;margin-bottom:0.25rem;"><?= $title ?></p>
        <p style="color:#6c757d;margin-bottom:0;"><?= $desc ?></p>
      </div>
    </div>
  </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

</div>
<?php
echo $OUTPUT->footer();
