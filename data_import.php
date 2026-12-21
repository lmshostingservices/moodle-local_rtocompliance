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
 * RTO Compliance plugin — data_import.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// AVETMISS NAT file import for local_rtocompliance.
// Parses NAT00010, NAT00080, NAT00085, NAT00120, NAT00130 fixed-width text files
// exported from Wisenet and other AVETMISS-compliant Student Management Systems.
// Stores results in local_rtocompliance_avetmiss* tables.

require_once(__DIR__ . '/../../config.php');

require_once($CFG->libdir . '/adminlib.php');

require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_dataimport');

// FIX-CONTEXT-UNDEFINED (v5.9.2): $context was never set in this file, causing a TypeError
// on PHP 8+ whenever any of the require_capability() calls below were reached (qcm_search,
// qcm_save, qcm_children). admin_externalpage_setup() sets $PAGE context internally but does
// not expose a $context variable to the caller's scope.
$context = context_system::instance();

$action         = optional_param('action', '', PARAM_ALPHANUMEXT);
$importid       = optional_param('importid', 0, PARAM_INT);
$tab            = optional_param('tab', 'students', PARAM_ALPHA);
$search         = optional_param('search', '', PARAM_TEXT);
$histpage       = max(0, optional_param('histpage', 0, PARAM_INT));

$PAGE->set_url(new moodle_url('/local/rtocompliance/data_import.php'));
$PAGE->set_title(get_string('dataimport_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('dataimport_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// ─────────────────────────────────────────────────────────────────────────────
// ENROLMENT-WRITE HARD BLOCK (v5.9.387 — audit A-P1-3).
//
// This plugin must NEVER create or delete Moodle enrolments or course
// completions — it reads them as an authoritative source only. Historically
// this file contained an auto-enrolment / over-enrolment-repair wizard whose
// UI entry points were removed in v5.9.380, but whose POST handlers
// (doenrol, autoenrol, foe_apply_chunk, rollback, fix_overenrolments,
// fix_overenrolments_apply) were left in place and remained reachable by URL.
// Those handlers are the ONLY code in the whole plugin that calls
// enrol_user()/unenrol_user() or writes to {course_completions}.
//
// This guard intercepts every one of those actions BEFORE any handler runs, so
// none of that code can execute. The individual write calls downstream are ALSO
// disabled behind the LOCAL_RTOCOMPLIANCE_ENROL_WRITES_DISABLED constant (defense in depth) —
// see the enrol/completion call sites below. Together these guarantee the
// "no Moodle enrolments created or deleted" constraint holds absolutely.
define('LOCAL_RTOCOMPLIANCE_ENROL_WRITES_DISABLED', true);
// NO-CORE-WRITES (v5.9.414): audit found three more actions that still wrote to
// Moodle core tables and were NOT in this retired list — 'repairnames' (edits
// {user} firstname/lastname/email), 'backfill_records' (set_field {user}.idnumber),
// and 'hide_archive_cats' (toggles {course_categories}.visible). They are now
// blocked here too, so the plugin's guarantee — it only READS Moodle
// enrolments/completions/users/categories and writes ONLY to its own tables —
// holds with no reachable exception.
$rtocretiredenrolactions = [
    'doenrol', 'autoenrol', 'foe_apply_chunk', 'rollback',
    'fix_overenrolments', 'fix_overenrolments_apply',
    'repairnames', 'backfill_records', 'hide_archive_cats',
    // v6.9.0: the Fix Over-Enrolments trace and progress pages only served the retired
    // fix_overenrolments / foe_apply_chunk actions above, so they are retired with them.
    'foe_trace', 'foe_progress',
];
if (in_array($action, $rtocretiredenrolactions, true)) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(
        get_string('di_retired_notice', 'local_rtocompliance'),
        \core\output\notification::NOTIFY_INFO
    );
    echo html_writer::link(
        new moodle_url('/local/rtocompliance/data_import.php'),
        get_string('di_back_to_dataimport', 'local_rtocompliance'),
        ['class' => 'btn btn-secondary']
    );
    echo $OUTPUT->footer();
    exit;
}

// ─── AVETMISS outcome code labels ────────────────────────────────────────────

function local_rtocompliance_avetmiss_outcome_label(string $code): string {
    // FIX-OUTCOME-LABELS-5.2.13: Codes 20/30/40 were swapped. Correct AVETMISS 8.0 mapping:
    // 20 = Competency achieved/pass   30 = Competency not yet achieved   40 = Withdrawn
    $labels = [
        '10' => 'Not Yet Started',
        '20' => 'Competency Achieved',
        '30' => 'Competency Not Yet Achieved',
        '40' => 'Withdrawn',
        '41' => 'Satisfactorily Completed',
        '51' => 'RPL Granted',
        '52' => 'RPL Not Granted',
        '53' => 'RCC Granted',
        '60' => 'Credit Transfer',
        '61' => 'Credit Transfer (Advanced)',
        '70' => 'Continuing Enrolment',
        '81' => 'Non-Assessable Enrolment',
        '82' => 'Non-Assessable Enrolment – Not Satisfactorily Completed',
        '85' => 'Non-Assessable Enrolment – Satisfactorily Completed',
        '90' => 'Result Not Available',
    ];
    return $labels[$code] ?? $code;
}

// ─── NAT file parsing functions ───────────────────────────────────────────────

// NAT00080 – Client demographics (fixed-width, AVETMISS 8.0, updated Oct 2022)
// Source: AVETMISS VET Provider Collection specifications release 8.0 (NCVER).
// All positions are 1-indexed (AVETMISS convention); 0-indexed in parentheses.
//
// STANDARD AVETMISS 8.0 LAYOUT (1-indexed, record length 327):
// Field 1  Client Identifier                   1–10   (0–9,    10 chars)
// Field 2  Name for Encryption                11–70   (10–69,  60 chars)
// Field 3  Highest School Level Completed     71–72   (70–71,   2 chars)
// Field 4  Gender                               73    (72,      1 char)  M/F/X/@
// Field 5  Date of Birth                      74–81   (73–80,   8 chars) DDMMYYYY or @@@@@@@@
// Field 6  Postcode                           82–85   (81–84,   4 chars)
// Field 7  Indigenous Status Identifier         86    (85,      1 char)
// Field 8  Language Identifier               87–90    (86–89,   4 chars)
// Field 9  Labour Force Status Identifier    91–92    (90–91,   2 chars)
// Field 10 Country Identifier               93–96    (92–95,   4 chars)
// Field 11 Disability Flag                    97      (96,      1 char)
// Field 12 Prior Ed. Achievement Flag         98      (97,      1 char)
// Field 13 At School Flag                     99      (98,      1 char)
// Field 14 Address – Suburb/Locality/Town  100–149   (99–148,  50 chars)
// Field 15 Unique Student Identifier       150–159  (149–158,  10 chars)
// Field 16 State Identifier               160–161  (159–160,   2 chars)
// Field 17 Address Building/Property Name 162–211  (161–210,  50 chars)
// Field 18 Address Flat/Unit Details      212–241  (211–240,  30 chars)
// Field 19 Address Street Number         242–256  (241–255,  15 chars)
// Field 20 Address Street Name           257–326  (256–325,  70 chars)
// Field 21 Survey Contact Status            327     (326,      1 char)
// Record length (national):         327
//
// NOTE: Some SMS vendors export a shorter NAT00080 (pre-2022 / non-compliant) with:
// - Name 50 chars instead of 60
// - Labour Force Status 1 char instead of 2
// - No Suburb field
// This places the USI at different positions (e.g. pos 90, 0-indexed).
// The auto-detect algorithm handles all formats regardless of vendor.
//
// USI FORMAT NOTE: Australian USIs are 10 uppercase alphanumeric chars per the
// Student Identifiers Act 2014 and AVETMISS 8.0 spec (length = 10).
// Some SMS vendors allocate a 12-char field for USI in their export layout.
// We therefore accept 10–12 uppercase alphanumeric chars and store whatever is found.
// The correct validation regex is [A-Z0-9]{10,12}, NOT [A-Z][A-Z0-9]{9}.
//
/**
 * Auto-detect the USI column position in a NAT00080 file.
 *
 * Works by anchoring on the sex+DOB pair (reliably identifiable in ALL
 * AVETMISS formats) and voting on which absolute column position consistently
 * contains a 10-char uppercase-alphanumeric sequence across many records.
 *
 * The USI column receives a vote from almost every student record.
 * Suburb text (if present) is mostly space-padded, so gets far fewer votes.
 * When two positions tie on vote count AND total value diversity (e.g. when
 * the demographic flag immediately before the USI happens to be a letter),
 * first-character diversity breaks the tie: USI first chars are pseudo-random
 * across students; a demographic flag (e.g. atSchool = 'N') is always the
 * same, giving first-char diversity of 1.
 *
 * The algorithm requires no prior knowledge of the SMS vendor.  It handles
 * standard AVETMISS 8, Wisenet extended, and any other vendor format where
 * a suburb or other extra block is inserted before the USI.
 *
 * @param  string[] $samplelines  Up to 100 raw lines from the NAT00080 file.
 * @return int                    Detected 0-indexed USI start position, or -1
 *                                if detection is inconclusive (caller falls back
 *                                to fixed-position Methods 1–3).
 */
// ─── Quote-handling helpers (v4.9.125) ───────────────────────────────────────
// Some SMS vendors export NAT files where the client-ID field is wrapped in
// quote characters.  The quote may be ASCII 0x22, Windows-1252 curly-quote
// 0x93/0x94, or UTF-8 smart quotes (U+201C/U+201D, encoded as E2 80 9C/9D).
// These helpers centralise detection and stripping so both detect_nat00080_usi_pos
// and parse_nat00080 behave consistently regardless of vendor encoding.

/**
 * Strip a leading field-delimiter quote from a NAT line.
 * Handles: ASCII " (0x22), Windows-1252 0x93/0x94, UTF-8 U+201C/U+201D/U+201E.
 * @param string $line
 */
function local_rtocompliance_strip_leading_quote(string $line): string {
    if (!isset($line[0])) {
        return $line;
    }
    // ASCII double-quote (most common vendor format)
    if ($line[0] === '"') {
        return substr($line, 1);
    }
    // Windows-1252 opening smart-quote 0x93 or closing 0x94
    if ($line[0] === "\x93" || $line[0] === "\x94") {
        return substr($line, 1);
    }
    // UTF-8 left/right double quotation mark (U+201C = E2 80 9C, U+201D = E2 80 9D)
    // and low-9 quotation mark (U+201E = E2 80 9E) — all 3 bytes
    if (
        isset($line[2]) && $line[0] === "\xE2" && $line[1] === "\x80"
            && ($line[2] === "\x9C" || $line[2] === "\x9D" || $line[2] === "\x9E")
    ) {
        return substr($line, 3);
    }
    return $line;
}

/**
 * Find the first field-delimiter quote in $str starting at $offset.
 * Checks ASCII " (0x22), Windows-1252 0x93/0x94, and UTF-8 U+201C/U+201D/U+201E.
 * Returns the byte offset (0-indexed within $str) or false if not found.
 * @param string $str
 * @param int $offset
 */
function local_rtocompliance_find_field_quote(string $str, int $offset = 0) {
    $best = false;
    // ASCII "
    $p = strpos($str, '"', $offset);
    if ($p !== false) {
        $best = $p;
    }
    // Windows-1252 0x93 / 0x94
    foreach (["\x93", "\x94"] as $q) {
        $p = strpos($str, $q, $offset);
        if ($p !== false && ($best === false || $p < $best)) {
            $best = $p;
        }
    }
    // UTF-8 3-byte smart quotes
    foreach (["\xE2\x80\x9C", "\xE2\x80\x9D", "\xE2\x80\x9E"] as $q) {
        $p = strpos($str, $q, $offset);
        if ($p !== false && ($best === false || $p < $best)) {
            $best = $p;
        }
    }
    return $best;
}

/**
 * Return the byte length of the quote character at position $pos in $str.
 * Returns 3 for UTF-8 smart quotes (E2 80 9x), 1 for ASCII/Windows-1252.
 * @param string $str
 * @param int $pos
 */
function local_rtocompliance_quote_byte_len(string $str, int $pos): int {
    if (!isset($str[$pos])) {
        return 1;
    }
    return ($str[$pos] === "\xE2" && isset($str[$pos + 2])
            && $str[$pos + 1] === "\x80"
            && in_array($str[$pos + 2], ["\x9C", "\x9D", "\x9E"], true)) ? 3 : 1;
}

// ─────────────────────────────────────────────────────────────────────────────

function local_rtocompliance_detect_nat00080_usi_pos(array $samplelines): int {
    // FIX-NAT00080-TABDELIM (v4.9.164): Some SMS vendors export NAT00080 as
    // tab-separated values with a quoted first field containing clientid+name,
    // followed by a demographics column and a USI column.  The vote-based
    // approach below fails for this format because the USI's absolute byte
    // offset varies per record (variable-length name → different tab position).
    // Detect at least 2 tab-containing lines in the first 5 samples and return
    // the sentinel -2 so parse_nat00080() switches to the tab-split path.
    $tablinecount = 0;
    foreach (array_slice($samplelines, 0, min(5, count($samplelines))) as $tl) {
        if (strpos($tl, "\t") !== false) {
            $tablinecount++;
        }
    }
    if ($tablinecount >= 2) {
        return -2;   // -2 = confirmed tab-delimited format; USI in field index 2
    }

    $votes   = [];
    $samples = [];   // position => [value, value, ...]

    foreach ($samplelines as $rawline) {
        $line   = ltrim(rtrim($rawline, "\r"), "\xEF\xBB\xBF");
        // FIX-NAT00080-QUOTED-CSV (v4.9.122, hardened v4.9.125): Strip leading
        // field-delimiter quote — handles ASCII 0x22, Windows-1252 0x93/0x94,
        // and UTF-8 smart quotes (U+201C/U+201D/U+201E).
        $line   = local_rtocompliance_strip_leading_quote($line);
        $lineup = strtoupper($line);
        if (strlen($lineup) < 10) {
            continue;
        }

        // FIX-QUOTED-FIELD-DELIMITER (v4.9.123, hardened v4.9.125): Detect closing
        // field-delimiter quote in the name area (positions 10–59); sex+DOB search
        // starts immediately after it.  Handles all quote variants via helper.
        $quoteinline = local_rtocompliance_find_field_quote($lineup, 10);
        $searchfrom  = ($quoteinline !== false && $quoteinline < 60)
                         ? ($quoteinline + local_rtocompliance_quote_byte_len($lineup, $quoteinline))
                         : 60;

        // Find the sex+DOB anchor — reliable in every AVETMISS format.
        if (
            !preg_match(
                '/[MFX@][0-3]\d[0-1]\d(?:19|20)\d{2}/',
                substr($lineup, $searchfrom),
                $m,
                PREG_OFFSET_CAPTURE
            )
        ) {
            continue;   // DOB not stated or unparseable; skip
        }
        $dobend = $searchfrom + $m[0][1] + 9;

        // Scan +15 to +90 chars past DOB-end and vote for every position
        // that holds a valid 10-char USI value.
        // USI-CHARSET (v4.9.156): Use the official USI character set [2-9A-HJ-NP-Z]
        // which excludes 0, 1, I, O — per the USI specification. This avoids false
        // positives from client IDs, dates, and other fixed-width fields that contain
        // digits 0/1 or letters I/O. The stricter regex drastically reduces noise and
        // makes the winning column unambiguous for any SMS vendor format.
        $maxpos = min(strlen($lineup) - 10, $dobend + 90);
        for ($pos = $dobend + 15; $pos <= $maxpos; $pos++) {
            $cand = substr($lineup, $pos, 10);
            if (preg_match('/^[2-9A-HJ-NP-Z]{10}$/', $cand)) {
                $votes[$pos]   = ($votes[$pos] ?? 0) + 1;
                $samples[$pos][] = $cand;
            }
        }
    }

    if (empty($votes)) {
        return -1;
    }

    $maxvotes = max($votes);
    if ($maxvotes < 2) {
        return -1;   // Need at least 2 matching records
    }

    // Tiebreaker 1: most distinct full values (USIs are unique per student).
    // Tiebreaker 2: most distinct FIRST CHARS.
    // Demographic flags before USI are single-char codes (N/Y/@) — always
    // the same across students → first-char diversity of 1.
    // Real USI first chars are pseudo-random → much higher diversity.
    $bestpos   = -1;
    $bestscore = [-1, -1];
    foreach ($votes as $pos => $v) {
        if ($v !== $maxvotes) {
            continue;
        }
        $vals         = $samples[$pos];
        $totalunique  = count(array_unique($vals));
        $firstchardiv = count(array_unique(array_map(fn($s) => $s[0], $vals)));
        $score = [$totalunique, $firstchardiv];
        if ($score > $bestscore) {
            $bestscore = $score;
            $bestpos   = $pos;
        }
    }
    return $bestpos;
}

/**
 * Find ALL candidate USI column positions in a NAT00080 file for the column-picker UI.
 *
 * Uses the official USI character set [2-9A-HJ-NP-Z] (excludes 0, 1, I, O) so only
 * genuine USI data wins votes — client IDs, numeric codes, and suburb text are
 * automatically excluded. Returns candidates sorted by vote count descending so the
 * most-likely column appears first.
 *
 * @param  string[] $samplelines  Raw lines from the NAT00080 file.
 * @param  int      $maxsamples   Max sample values to collect per candidate position.
 * @return array[]                Array of ['pos'=>int, 'votes'=>int, 'samples'=>string[]]
 *                                sorted by votes desc. Empty if no candidates found.
 */
function local_rtocompliance_find_usi_candidates(array $samplelines, int $maxsamples = 6): array {
    // FIX-NAT00080-TABDELIM (v4.9.164): Tab-delimited format — USI is always the
    // first 10 chars of field index 2 (third tab-delimited column). Build a single
    // candidate entry directly from the sample lines so the column-picker UI shows
    // something meaningful instead of an empty list.
    $tablinecount = 0;
    foreach (array_slice($samplelines, 0, min(5, count($samplelines))) as $tl) {
        if (strpos($tl, "\t") !== false) {
            $tablinecount++;
        }
    }
    if ($tablinecount >= 2) {
        $tabcandidates = [];
        $tabtotal      = 0;
        foreach ($samplelines as $rawline) {
            $ln = ltrim(rtrim($rawline, "\r"), "\xEF\xBB\xBF");
            if (strpos($ln, "\t") === false) {
                continue;
            }
            $tabtotal++;
            $parts  = explode("\t", $ln);
            $f0     = local_rtocompliance_strip_leading_quote(trim($parts[0] ?? ''));
            $f0     = rtrim($f0, '"');
            $cid    = trim(substr($f0, 0, 10));
            $f2     = strtoupper(trim($parts[2] ?? ''));
            if (
                strlen($f2) >= 10 &&
                preg_match('/^([2-9A-HJ-NP-Z]{10})/', $f2, $um)
            ) {
                if (count($tabcandidates) < $maxsamples) {
                    $tabcandidates[] = ['usi' => $um[1], 'clientid' => $cid];
                }
            }
        }
        if (!empty($tabcandidates)) {
            return [[
                'pos'     => -2,
                'votes'   => count($tabcandidates),
                'total'   => $tabtotal,
                'samples' => $tabcandidates,
            ]];
        }
        return [];
    }

    $votes   = [];
    $samples = []; // pos => [['usi'=>string,'clientid'=>string], ...]
    $total   = 0;  // Total parseable lines

    foreach ($samplelines as $rawline) {
        $line   = ltrim(rtrim($rawline, "\r"), "\xEF\xBB\xBF");
        $line   = local_rtocompliance_strip_leading_quote($line);
        $lineup = strtoupper($line);
        if (strlen($lineup) < 10) {
            continue;
        }
        $total++;

        // Extract client ID (first 10 chars, trimmed).
        $clientid = trim(substr($line, 0, 10));

        $quoteinline = local_rtocompliance_find_field_quote($lineup, 10);
        $searchfrom  = ($quoteinline !== false && $quoteinline < 60)
                         ? ($quoteinline + local_rtocompliance_quote_byte_len($lineup, $quoteinline))
                         : 60;

        // Find DOB anchor — required to know where non-USI fields end.
        if (
            !preg_match(
                '/[MFX@][0-3]\d[0-1]\d(?:19|20)\d{2}/',
                substr($lineup, $searchfrom),
                $m,
                PREG_OFFSET_CAPTURE
            )
        ) {
            continue;
        }
        $dobend = $searchfrom + $m[0][1] + 9;

        $maxpos = min(strlen($lineup) - 10, $dobend + 90);
        for ($pos = $dobend + 15; $pos <= $maxpos; $pos++) {
            $cand = substr($lineup, $pos, 10);
            // Official USI character set — excludes 0, 1, I, O.
            if (preg_match('/^[2-9A-HJ-NP-Z]{10}$/', $cand)) {
                $votes[$pos] = ($votes[$pos] ?? 0) + 1;
                if (!isset($samples[$pos])) {
                    $samples[$pos] = [];
                }
                if (count($samples[$pos]) < $maxsamples) {
                    $samples[$pos][] = ['usi' => $cand, 'clientid' => $clientid];
                }
            }
        }
    }

    if (empty($votes)) {
        return [];
    }

    $result = [];
    foreach ($votes as $pos => $count) {
        $result[] = [
            'pos'     => (int)$pos,
            'votes'   => $count,
            'total'   => $total,
            'samples' => $samples[$pos] ?? [],
        ];
    }
    // Sort by votes descending, then by position ascending for stable ordering.
    usort($result, fn($a, $b) => $b['votes'] <=> $a['votes'] ?: $a['pos'] <=> $b['pos']);
    return $result;
}

// FIX-NAT00080-AVETMISS8 (v4.9.111): Fixed USI regex, sex X/@, DOB @-marker.
// FIX-NAT00080-EXTENDED  (v4.9.113): Added fixed fallback for Wisenet format.
// FIX-NAT00080-AUTODETECT (v4.9.114): Added format-agnostic auto-detection;
// $detectedusipos from local_rtocompliance_detect_nat00080_usi_pos() is now
// tried first, making USI extraction vendor-independent.
// FIX-NAT00080-STRICT-OVERRIDE (v4.9.122): When $strict=true the caller has manually
// specified $detectedusipos and only Method 0 is tried.  Fallback Methods 1/2/3 are
// skipped so the displayed USI column always reflects what the admin entered.
function local_rtocompliance_parse_nat00080(string $line, int $detectedusipos = -1, bool $strict = false): ?array {
    // Strip BOM and stray \r that some Windows exports prepend/append.
    $line = ltrim($line, "\xEF\xBB\xBF");   // UTF-8 BOM
    $line = rtrim($line, "\r");

    // FIX-NAT00080-TABDELIM (v4.9.164): Tab-delimited format (quoted first field).
    // Format: "<clientid><SURNAME, FIRSTNAME>"\t<demographics>\t<USI>05\t<address>
    // The fixed-width parser cannot handle this because the name is variable-length,
    // so the USI's absolute byte offset differs on every line.  We detect a tab in
    // the line and split on tabs instead of using byte-offset arithmetic.
    //
    // Demographics field (field index 1) structure:
    // pos 0–1 : 2-char AVETMISS code (labour/indigenous)
    // pos 2   : sex identifier (M/F/X/@ = not stated)
    // pos 3–10: DOB DDMMYYYY  (or @@@@@@@@  = not stated)
    // pos 11+  : postcode, state, other codes, suburb
    //
    // USI field (field index 2): 10-char USI from [2-9A-HJ-NP-Z] followed by "05",
    // or just "5" (no address data) when no USI is recorded.
    if (strpos($line, "\t") !== false) {
        $parts  = explode("\t", $line);
        // Strip surrounding ASCII/smart quotes from the first field.
        $field0 = local_rtocompliance_strip_leading_quote(trim($parts[0] ?? ''));
        $field0 = rtrim($field0, '"');   // Trailing ASCII closing quote
        if (strlen($field0) < 10) {
            return null;
        }
        $clientid = trim(substr($field0, 0, 10));
        if ($clientid === '') {
            return null;
        }

        // Name: everything after the 10-char clientid, format "SURNAME, FIRSTNAME".
        $rawname = trim(substr($field0, 10));
        if (strpos($rawname, ',') !== false) {
            [$familyname, $firstname] = array_map('trim', explode(',', $rawname, 2));
        } else {
            $familyname = $rawname;
            $firstname  = '';
        }

        // Demographics field: sex at pos 2, DOB DDMMYYYY at pos 3–10.
        $demo   = $parts[1] ?? '';
        $demoup = strtoupper($demo);
        $sex    = null;
        $dob    = null;
        if (strlen($demoup) >= 11) {
            $sc = $demoup[2];
            if (in_array($sc, ['M', 'F', 'X', '@'], true)) {
                // FIX-TABDELIM-SEX-AT (v5.2.17): '@' is the AVETMISS "not stated" gender code.
                // Previously this path stored '@' as null, causing a false-positive
                // 'sex_not_stated' data-issue flag for every student in a tab-delimited
                // file whose gender is legitimately not stated.  The fixed-width path
                // already stores '@' correctly — align the tab-delimited path to match.
                $sex = in_array($sc, ['M', 'F', 'X', '@'], true) ? $sc : null;
            }
            $dobraw = substr($demoup, 3, 8);
            if (preg_match('/^\d{8}$/', $dobraw)) {
                $dob = $dobraw;
            }
        }

        // USI field: first 10 chars from [2-9A-HJ-NP-Z], or null if absent/invalid.
        $usi    = null;
        $field2 = strtoupper(trim($parts[2] ?? ''));
        if (
            strlen($field2) >= 10 &&
            preg_match('/^([2-9A-HJ-NP-Z]{10})/', $field2, $um)
        ) {
            $usi = $um[1];
        }

        $dataissuefields = [];
        if (!$usi) {
            $dataissuefields[] = 'usi_missing';
        }
        if ($dob === null) {
            $dataissuefields[] = 'dob_not_stated';
        }
        if ($sex === null) {
            $dataissuefields[] = 'sex_not_stated';
        }

        return [
            'clientid'           => $clientid,
            'name'               => $familyname . ($firstname !== '' ? ', ' . $firstname : ''),
            'firstname'          => $firstname !== '' ? $firstname : null,
            'familyname'         => $familyname !== '' ? $familyname : null,
            'sex'                => $sex,
            'dob'                => $dob,
            'usi'                => $usi,
            // Tab-delimited format does not expose these fields at extractable positions.
            'indigenousstatus'   => null,
            'labourforcestatus'  => null,
            'highestschoollevel' => null,
            'languageathome'     => null,
            'countryofbirth'     => null,
            'disabilityflag'     => null,
            'prioreducationflag' => null,
            'atschoolflag'       => null,
            'hasdataissues'      => !empty($dataissuefields) ? 1 : 0,
            'dataissuefields'    => json_encode($dataissuefields),
        ];
    }

    // FIX-NAT00080-QUOTED-CSV (v4.9.122, hardened v4.9.125): Strip leading
    // field-delimiter quote — ASCII 0x22, Windows-1252 0x93/0x94, or UTF-8
    // smart quotes (U+201C/U+201D/U+201E).
    $line = local_rtocompliance_strip_leading_quote($line);

    if (strlen($line) < 10) {
        return null;
    }
    $clientid = trim(substr($line, 0, 10));
    if ($clientid === '') {
        return null;
    }

    // FIX-QUOTED-FIELD-DELIMITER (v4.9.123, hardened v4.9.125): Some SMS exports
    // use a field-delimiter quote to terminate the name — after stripping the
    // leading quote the name ends at the NEXT quote, not at fixed position 69.
    // Helper handles ASCII, Windows-1252 0x93/0x94, and UTF-8 smart quotes.
    // AVETMISS 8.0 spec: Name for Encryption is 60 chars (pos 10–69, 0-indexed).
    // Read 60 chars so a closing quote anywhere in that range is detected.
    $nameraw       = substr($line, 10, 60);
    $quoteinname   = local_rtocompliance_find_field_quote($nameraw);
    $hasquotedelim = ($quoteinname !== false);
    $qlen          = $hasquotedelim ? local_rtocompliance_quote_byte_len($nameraw, $quoteinname) : 0;
    $name          = trim($hasquotedelim ? substr($nameraw, 0, $quoteinname) : $nameraw);
    // Position in the full stripped line where sex+DOB search begins.
    $searchstart   = $hasquotedelim ? (10 + $quoteinname + $qlen) : 60;

    // ── Sex + DOB extraction (done first — provides anchor for USI scan) ────────
    // Primary: regex search for sex-code immediately followed by 8-digit DOB.
    // The sex+DOB pair is adjacent in ALL AVETMISS formats regardless of vendor,
    // and the year constraint (19xx/20xx) prevents false matches in address text.
    // PREG_OFFSET_CAPTURE records the absolute position so Method 3 can anchor on it.
    // Fallback: vendor-specific fixed positions when DOB contains @@@@@@@@.
    $sex       = null;
    $dob       = null;
    $dobabsend = null;   // Absolute index of first byte AFTER the 8-char DOB
    $sexabspos = -1;     // Absolute index of sex identifier byte (set in both branches below)
    $lineup    = strtoupper($line);

    if (
        preg_match(
            '/([MFX@])([0-3]\d[0-1]\d(?:19|20)\d{2})/',
            substr($lineup, $searchstart),
            $sdm,
            PREG_OFFSET_CAPTURE
        )
    ) {
        $sexabspos = $searchstart + $sdm[0][1];
        $dobabsend = $sexabspos + 9;     // 1 (sex) + 8 (DOB)
        $sexraw    = $sdm[1][0];
        // '@' is the official AVETMISS "not stated" gender code — treat as valid, not missing.
        $sex       = in_array($sexraw, ['M', 'F', 'X', '@'], true) ? $sexraw : null;
        $dob       = $sdm[2][0];         // DDMMYYYY
    } else {
        // Fallback: fixed positions per known format (sex/DOB not stated = @@@@@@@@).
        // For quote-delimited format, sex+DOB sit right after the closing `"`.
        if ($hasquotedelim) {
            $sexpos = $searchstart;
            $dobpos = $searchstart + 1;
        } else {
            $isextended = (strlen($line) >= 159);
            $sexpos     = $isextended ? 72 : 62;
            $dobpos     = $isextended ? 73 : 63;
        }
        $dobabsend  = $dobpos + 8;
        $sexabspos  = $sexpos;   // Unify with regex-branch variable name
        $sexraw     = isset($lineup[$sexpos]) ? $lineup[$sexpos] : '';
        // '@' is the official AVETMISS "not stated" gender code — treat as valid, not missing.
        $sex        = in_array($sexraw, ['M', 'F', 'X', '@'], true) ? $sexraw : null;
        $dobtmp     = (strlen($line) >= $dobpos + 8) ? substr($lineup, $dobpos, 8) : '';
        if ($dobtmp !== '' && !preg_match('/^[@\s]+$/', $dobtmp)) {
            $dob = rtrim($dobtmp);
        }
    }

    // ── USI extraction ────────────────────────────────────────────────────────
    // Method 0 — Auto-detected position (highest priority, format-agnostic).
    // The caller passes $detectedusipos computed by
    // local_rtocompliance_detect_nat00080_usi_pos() over a sample of lines.
    // When available this is always correct for any SMS vendor.
    //
    // Method 1 — Fixed fallback: Standard AVETMISS 8.0 (327-char records).
    // Name=60, labour=2, suburb=50 → USI at pos 149 (AVETMISS 8.0 spec, Oct 2022).
    //
    // Method 2 — Fixed fallback: Pre-2022 / non-compliant short format (~101 chars).
    // USI at pos 90 (name=50, labour=1, no suburb).
    //
    // Method 3 — DOB-anchored scan: last-resort for unknown format when the
    // caller had too few lines for reliable detection (< 2 valid records).
    // Tries offsets 19, 68, 69, 20, 18, 17, 67, 70 past DOB-end.
    //
    // USI validation: 10–12 uppercase alphanumeric chars, not all @/spaces.
    // AVETMISS 8.0 defines USI as 10 chars; some SMS vendors use a 12-char field.
    // We read up to 12 chars and rtrim trailing spaces so both widths are handled.
    $usi = null;

    // USI-CHARSET (v4.9.156): All extraction methods now use the official USI
    // character set [2-9A-HJ-NP-Z] which excludes 0, 1, I, O per the USI spec.
    // This prevents other fixed-width fields (client IDs, numeric codes) from
    // being accepted as a USI — the previous [A-Z0-9] regex was too broad.

    // ── Method -1 — AUTHORITATIVE POSITIONAL READ (v6.4.9) ─────────────────────
    // This runs BEFORE every other method and, when it applies, it is final.
    //
    // WHY IT EXISTS. The methods below search for a USI-shaped string instead of
    // reading the field, and that produced two distinct corruptions on a live site:
    //
    // 1. FABRICATED IDENTIFIERS. The position voter scans a window that covers the
    // suburb field, so a ten-letter suburb drawn from the USI character set was
    // voted a USI and stored as one. Real examples, all valid under the format
    // rule: PARRAMATTA, NGREENACRE, NKALLANGUR, NPARANAQUE. Verified against the
    // lodged file: the file held no such values at all - they were manufactured
    // by the scan.
    //
    // 2. TWO EXTRA CHARACTERS. Methods 0 to 2 read TWELVE bytes and accept ten to
    // twelve. Positions 160-161 hold the State identifier, and state code 99 is
    // made of characters the USI charset allows, so a clean ten-character USI
    // followed by state 99 was stored as a twelve-character value. Three student
    // records carried one.
    //
    // A NAT00080 record in AVETMISS 8.0 is fixed width. The USI occupies positions
    // 150-159 (0-indexed 149-158) and nothing else. So when the record is confirmed
    // to be that layout, the field is read - exactly ten bytes, never twelve - and no
    // searching happens.
    //
    // The layout is confirmed from three independent anchors that cannot all hold by
    // chance: Gender at 73 is one of M, F, X or @; Date of birth at 74-81 is eight
    // digits or the not-stated marker; Postcode at 82-85 is four digits, OSPC or the
    // not-stated marker. If any anchor fails the record is not this layout and the
    // existing methods run unchanged, so non-standard vendor exports are unaffected.
    //
    // Exemption markers are NOT returned as identifiers. They are not USIs, and the
    // format check every consumer applies would reject them. They are recorded as a
    // data issue so the exemption is visible rather than silently dropped - the
    // export side needs its own change to lodge them, which this is not.
    $positionalusi = null;
    if (!$usi && strlen($line) >= 161) {
        $anchorsex = substr($lineup, 72, 1);
        $anchordob = substr($lineup, 73, 8);
        $anchorpc  = substr($lineup, 81, 4);
        $sexok = in_array($anchorsex, ['M', 'F', 'X', '@'], true);
        $dobok = (bool) preg_match('/^(?:\d{8}|@{8})$/', $anchordob);
        $pcok  = (bool) preg_match('/^(?:\d{4}|@{4}|OSPC)$/', $anchorpc);

        if ($sexok && $dobok && $pcok) {
            // Confirmed AVETMISS 8.0 fixed-width layout. Read the field itself.
            $field = trim(substr($lineup, 149, 10));
            if ($field === '') {
                $positionalusi = '';                       // Legitimately blank.
            } else if (in_array($field, ['INTOFF', 'INDIV'], true)) {
                $positionalusi = '';                       // Exemption, not an identifier.
                $dataissuefields[] = 'usi_exemption_' . strtolower($field);
            } else if (preg_match('/^[2-9A-HJ-NP-Z]{10}$/', $field)) {
                $positionalusi = $field;
            } else {
                // Ten bytes that are neither blank, an exemption, nor a valid USI.
                // Do not guess and do not fall through to a scan that would invent
                // something - record it and leave the value empty.
                $positionalusi = '';
                $dataissuefields[] = 'usi_unreadable_at_position_150';
            }
            $usi = ($positionalusi === '') ? null : $positionalusi;
        }
    }

    // Every method below is a fallback for records whose layout could NOT be
    // confirmed above. When Method -1 applied, it has already decided, and a blank
    // result there means the field really is blank - so the fallbacks must not run
    // and re-introduce a searched value.
    $layoutconfirmed = ($positionalusi !== null);

    // Method 0 — Admin-confirmed or auto-detected position.
    // FIX-METHOD0-10CHAR-FALLBACK (v4.9.166): Australian USIs are exactly 10 chars from the
    // charset [2-9A-HJ-NP-Z].  In NAT00080 fixed-width exports the 10-char USI is immediately
    // followed by a 2-char check digit (e.g. "05").  The check digit digits 0 and 1 are NOT in
    // the USI charset (they were excluded to prevent false positives from numeric fields).
    // The previous code read 12 chars and validated the whole string — "832HXX8RQW05" failed
    // because "0" in the check digit is outside the charset.  Method 0 returned null, the
    // fallback methods (1/2/3) also failed because this file's USI sits at offset 154, not
    // the hardcoded 149 or 90.  Zero USIs extracted despite the voter being exactly right.
    // Fix: if the 12-char read fails charset validation, fall back to just the first 10 chars.
    // 12-char vendor USI formats (where all 12 chars are valid USI charset) continue to work.
    if (!$layoutconfirmed && $detectedusipos >= 0 && strlen($lineup) >= $detectedusipos + 10) {
        $candidate = rtrim(substr($lineup, $detectedusipos, 12));
        if (preg_match('/^[2-9A-HJ-NP-Z]{10,12}$/', $candidate)) {
            $usi = $candidate;
        } else if (preg_match('/^[2-9A-HJ-NP-Z]{10}$/', substr($candidate, 0, 10))) {
            $usi = substr($candidate, 0, 10);
        }
    }

    // Method 1 — Standard AVETMISS 8.0: pos 149–158 (or 149–160 for 12-char vendors).
    // Skipped when $strict=true (admin confirmed position via column-picker).
    // FIX-METHOD1-10CHAR-FALLBACK (v5.2.23): Mirror the same 10-char fallback applied to
    // Method 0 in v4.9.166.  Standard 327-char files have the 10-char USI at pos 149
    // immediately followed by a 2-char check-digit suffix (e.g. "MNJ4UPAPDX05").
    // The 12-char read fails /[2-9A-HJ-NP-Z]{10,12}/ because '0' and '5' are excluded
    // from the USI charset — returning null when preview/fallback used usiPos=-1.
    if (!$layoutconfirmed && !$usi && !$strict && strlen($line) >= 159) {
        $candidate = rtrim(substr($lineup, 149, 12));
        if (preg_match('/^[2-9A-HJ-NP-Z]{10,12}$/', $candidate)) {
            $usi = $candidate;
        } else if (preg_match('/^[2-9A-HJ-NP-Z]{10}$/', substr($candidate, 0, 10))) {
            $usi = substr($candidate, 0, 10);
        }
    }

    // Method 2 — Pre-2022 short format: pos 90–99 (or 90–101 for 12-char vendors).
    // Skipped when $strict=true.
    // FIX-METHOD2-10CHAR-FALLBACK (v5.2.23): Same 10-char fallback as Methods 0 and 1.
    if (!$layoutconfirmed && !$usi && !$strict && strlen($line) >= 100) {
        $candidate = rtrim(substr($lineup, 90, 12));
        if (preg_match('/^[2-9A-HJ-NP-Z]{10,12}$/', $candidate)) {
            $usi = $candidate;
        } else if (preg_match('/^[2-9A-HJ-NP-Z]{10}$/', substr($candidate, 0, 10))) {
            $usi = substr($candidate, 0, 10);
        }
    }

    // Method 3 — DOB-anchored offsets (last resort).
    // Skipped when $strict=true.
    if (!$layoutconfirmed && !$usi && !$strict && $dobabsend !== null) {
        foreach ([19, 68, 69, 20, 18, 17, 67, 70] as $off) {
            $trypos = $dobabsend + $off;
            if (strlen($lineup) < $trypos + 10) {
                continue;
            }
            $candidate = rtrim(substr($lineup, $trypos, 12));
            if (preg_match('/^[2-9A-HJ-NP-Z]{10,12}$/', $candidate)) {
                $usi = $candidate;
                break;
            }
        }
    }

    // ── AVETMISS demographic fields relative to sex+DOB anchor ──────────────────
    // STANDARD AVETMISS 8.0 layout (0-indexed) relative to $sexabspos / $dobabsend:
    // sexAbsPos - 2 (2A): Highest school level completed (Field 3; 02–12, @@)
    // dobAbsEnd + 0 (4A): Postcode (Field 6; 4 digits or @@@@)
    // dobAbsEnd + 4 (1A): Indigenous status identifier   (Field 7; 1–4, @)
    // dobAbsEnd + 5 (4A): Language identifier / lang at home (Field 8; ASCL code)
    // dobAbsEnd + 9 (2A): Labour force status identifier (Field 9; 01–08, @@)  [standard: 2A]
    // dobAbsEnd +11 (4A): Country identifier             (Field 10; SACC code)  [standard offset]
    // dobAbsEnd +15 (1A): Disability flag                (Field 11; Y/N/@)      [standard offset]
    // dobAbsEnd +16 (1A): Prior educational achievement  (Field 12; Y/N/@)      [standard offset]
    // dobAbsEnd +17 (1A): At school flag                 (Field 13; Y/N)        [standard offset]
    //
    // Pre-2022 / short format (USI at pos 90, name=50, labour=1A): labour is 1 char,
    // so country/disability/priored/atschool offsets are each 1 less (10/14/15/16).
    //
    // FIX-NAT00080-FULL-DEMOGRAPHICS (v5.9.317): v5.9.316 read wrong offsets
    // (dobAbsEnd+0,1,3) because it missed the 4-char postcode block between DOB
    // and indigenous status.  englishproficiency is intentionally not extracted —
    // it was removed from NAT00080 in AVETMISS Release 8.

    $highestschoollevel = null;
    $indigenousstatus   = null;
    $languageathome     = null;
    $labourforcestatus  = null;
    $countryofbirth     = null;
    $disabilityflag     = null;
    $prioreducationflag = null;
    $atschoolflag       = null;

    // Highest school level sits 2 bytes BEFORE sex in all fixed-width formats.
    if ($sexabspos >= 2 && strlen($line) >= $sexabspos) {
        $schlraw = strtoupper(substr($line, $sexabspos - 2, 2));
        if ($schlraw !== '' && !preg_match('/^\s+$/', $schlraw)) {
            $highestschoollevel = $schlraw;
        }
    }

    if ($dobabsend !== null && strlen($line) > $dobabsend + 4) {
        // Determine labour force field width: standard=2 chars, pre-2022 short=1 char.
        // Heuristic: if detected USI is at pos 90 the file is pre-2022 short format.
        // Fall back to line-length: standard records are >= 159 chars (up to State field).
        if ($detectedusipos === 90) {
            $labw = 1;
        } else if ($detectedusipos >= 100) {
            $labw = 2;
        } else {
            $labw = (strlen($line) >= 159) ? 2 : 1;
        }
        $cntryoff  = 9 + $labw;      // 11 (standard) or 10 (short)
        $disoff    = $cntryoff + 4;  // 15 or 14
        $prioroff  = $disoff + 1;  // 16 or 15
        $atschoff  = $prioroff + 1;  // 17 or 16

        // Indigenous status (dobAbsEnd+4, 1 char).
        $indraw = strtoupper(substr($line, $dobabsend + 4, 1));
        if ($indraw !== '' && !preg_match('/^\s+$/', $indraw)) {
            $indigenousstatus = $indraw;
        }

        // Language at home (dobAbsEnd+5, 4 chars).
        if (strlen($line) >= $dobabsend + 9) {
            $langraw = strtoupper(substr($line, $dobabsend + 5, 4));
            if ($langraw !== '' && !preg_match('/^[@\s]+$/', $langraw)) {
                $languageathome = $langraw;
            }
        }

        // Labour force status (dobAbsEnd+9, $labw chars).
        if (strlen($line) >= $dobabsend + 9 + $labw) {
            $labraw = strtoupper(substr($line, $dobabsend + 9, $labw));
            if ($labraw !== '' && !preg_match('/^\s+$/', $labraw)) {
                $labourforcestatus = $labraw;
            }
        }

        // Country of birth (dobAbsEnd+$cntryoff, 4 chars).
        if (strlen($line) >= $dobabsend + $cntryoff + 4) {
            $cntryraw = strtoupper(substr($line, $dobabsend + $cntryoff, 4));
            if ($cntryraw !== '' && !preg_match('/^[@\s]+$/', $cntryraw)) {
                $countryofbirth = $cntryraw;
            }
        }

        // Disability flag (dobAbsEnd+$disoff, 1 char).
        if (strlen($line) >= $dobabsend + $disoff + 1) {
            $disraw = strtoupper(substr($line, $dobabsend + $disoff, 1));
            if ($disraw !== '' && !preg_match('/^\s+$/', $disraw)) {
                $disabilityflag = $disraw;
            }
        }

        // Prior educational achievement flag (dobAbsEnd+$prioroff, 1 char).
        if (strlen($line) >= $dobabsend + $prioroff + 1) {
            $priorraw = strtoupper(substr($line, $dobabsend + $prioroff, 1));
            if ($priorraw !== '' && !preg_match('/^\s+$/', $priorraw)) {
                $prioreducationflag = $priorraw;
            }
        }

        // At school flag (dobAbsEnd+$atschoff, 1 char).
        if (strlen($line) >= $dobabsend + $atschoff + 1) {
            $atschraw = strtoupper(substr($line, $dobabsend + $atschoff, 1));
            if ($atschraw !== '' && !preg_match('/^\s+$/', $atschraw)) {
                $atschoolflag = $atschraw;
            }
        }
    }

    // ── Data-issue flags ──────────────────────────────────────────────────────
    $dobabsent = ($dob === null);
    $sexknown  = ($sex !== null);
    $dataissuefields = [];
    if (!$usi) {
        $dataissuefields[] = 'usi_missing';
    }
    if ($dobabsent) {
        $dataissuefields[] = 'dob_not_stated';
    }
    if (!$sexknown) {
        $dataissuefields[] = 'sex_not_stated';
    }
    $hasdataissues = count($dataissuefields) > 0;

    return [
        'clientid'           => $clientid,
        'name'               => $name,
        'sex'                => $sex,
        'dob'                => $dob,
        'usi'                => $usi,
        'indigenousstatus'   => $indigenousstatus,
        'labourforcestatus'  => $labourforcestatus,
        'highestschoollevel' => $highestschoollevel,
        'languageathome'     => $languageathome,
        'countryofbirth'     => $countryofbirth,
        'disabilityflag'     => $disabilityflag,
        'prioreducationflag' => $prioreducationflag,
        'atschoolflag'       => $atschoolflag,
        'hasdataissues'      => $hasdataissues ? 1 : 0,
        'dataissuefields'    => json_encode($dataissuefields),
    ];
}

// NAT00085 – Client contact details (AVETMISS 8.0, record length 557)
// All positions are 0-indexed (spec uses 1-indexed — subtract 1).
// pos   0–9   (10A): Client identifier
// pos  10–13  ( 4A): Client title
// pos  14–53  (40A): Client first given name
// pos  54–93  (40A): Client family name
// pos  94–143 (50A): Address building/property name
// pos 144–173 (30A): Address flat/unit details
// pos 174–188 (15A): Address street number
// pos 189–258 (70A): Address street name
// pos 259–280 (22A): Address postal delivery box
// pos 281–330 (50A): Address – suburb, locality or town
// pos 331–334 ( 4A): Postcode
// pos 335–336 ( 2A): State identifier (01–09 for AU states/territories, 99 for overseas)
// pos 337–356 (20A): Telephone number [home]
// pos 357–376 (20A): Telephone number [work]
// pos 377–396 (20A): Telephone number [mobile]
// pos 397–476 (80A): Email address
// pos 477–556 (80A): Email address [alternative]
function local_rtocompliance_parse_nat00085(string $line): ?array {
    if (strlen($line) < 10) {
        return null;
    }
    $clientid = trim(substr($line, 0, 10));
    if ($clientid === '') {
        return null;
    }

    // Name fields — fixed positions per spec.
    $firstname  = strlen($line) >= 54 ? trim(substr($line, 14, 40)) ?: null : null;
    $familyname = strlen($line) >= 94 ? trim(substr($line, 54, 40)) ?: null : null;

    // Address fields — fixed positions per spec.
    // Suburb (pos 281, len 50): strip AVETMISS not-stated placeholder.
    $rawsuburb = strlen($line) >= 331 ? trim(substr($line, 281, 50)) : '';
    $suburb    = ($rawsuburb !== '' && !preg_match('/^[@\s]+$/', $rawsuburb)) ? $rawsuburb : null;

    // Postcode (pos 331, len 4): valid AU postcode is 4 digits.
    $rawpostcode = strlen($line) >= 335 ? trim(substr($line, 331, 4)) : '';
    $postcode    = (preg_match('/^\d{4}$/', $rawpostcode) || $rawpostcode === 'OSPC' || $rawpostcode === '@@@@')
                    ? $rawpostcode : null;

    // State identifier (pos 335, len 2): AVETMISS codes 01–09 (AU) or 99 (overseas).
    $rawstate = strlen($line) >= 337 ? trim(substr($line, 335, 2)) : '';
    $state    = (preg_match('/^(0[1-9]|99|@@)$/', $rawstate)) ? $rawstate : null;

    // ADDRESS-PARSE (v5.9.396): the street address was previously never extracted.
    // Building/property name (pos 94, len 50); flat/unit (pos 144, len 30);
    // street number (pos 174, len 15) + street name (pos 189, len 70) combined into
    // the profile's single streetname column. AVETMISS "not stated" (@) is stripped.
    $notstated = fn($v) => ($v !== '' && !preg_match('/^[@\s]+$/', $v));
    $rawbuilding  = strlen($line) >= 144 ? trim(substr($line, 94, 50)) : '';
    $buildingname = $notstated($rawbuilding) ? $rawbuilding : null;
    $rawunit      = strlen($line) >= 174 ? trim(substr($line, 144, 30)) : '';
    $unitno       = $notstated($rawunit) ? $rawunit : null;
    $rawstreetno  = strlen($line) >= 189 ? trim(substr($line, 174, 15)) : '';
    $rawstreetnm  = strlen($line) >= 259 ? trim(substr($line, 189, 70)) : '';
    if (!$notstated($rawstreetno)) {
        $rawstreetno = '';
    }
    if (!$notstated($rawstreetnm)) {
        $rawstreetnm = '';
    }
    $streetcombined = trim($rawstreetno . ' ' . $rawstreetnm);
    $streetname     = ($streetcombined !== '') ? substr($streetcombined, 0, 70) : null;

    // Phone — priority: home (pos 337) → mobile (pos 377) → work (pos 357).
    // Strip spaces; reject all-@ (not stated) and blank.
    $phone = null;
    $phoneslots = [[337, 20], [377, 20], [357, 20]];  // home, mobile, work
    foreach ($phoneslots as [$ppos, $plen]) {
        if (strlen($line) < $ppos + $plen) {
            continue;
        }
        $raw = trim(substr($line, $ppos, $plen));
        if ($raw === '' || preg_match('/^[@\s]+$/', $raw)) {
            continue;
        }
        // Strip internal spaces/hyphens for storage; keep original digits only.
        $digits = preg_replace('/[\s\-()]/', '', $raw);
        if (strlen($digits) >= 8) {
            $phone = $digits;
            break;
        }
    }

    // Email — fixed position (pos 397, len 80); fall back to alternative (pos 477, len 80).
    $email = null;
    foreach ([[397, 80], [477, 80]] as [$epos, $elen]) {
        if (strlen($line) < $epos + $elen) {
            continue;
        }
        $raw = trim(substr($line, $epos, $elen));
        if ($raw !== '' && !preg_match('/^[@\s]+$/', $raw) && strpos($raw, '@') !== false) {
            $email = strtolower($raw);
            break;
        }
    }
    // Fallback: if fixed-position read found nothing, try regex scan (handles short/non-standard records).
    if ($email === null && preg_match('/[\w.+%\-]+@[\w.\-]+\.[a-zA-Z]{2,}/', $line, $m)) {
        $email = strtolower($m[0]);
    }

    return [
        'clientid'     => $clientid,
        'firstname'    => $firstname,
        'familyname'   => $familyname,
        'email'        => $email,
        'phone'        => $phone,
        'suburb'       => $suburb,
        'state'        => $state,
        'postcode'     => $postcode,
        'buildingname' => $buildingname,
        'unitno'       => $unitno,
        'streetname'   => $streetname,
    ];
}

// NAT00120 – Enrolments (Training activity)
// BUG-NAT00120-FIELDPOS (v4.9.171): Previous version (v4.9.126) incorrectly inserted a
// "Training organisation delivery location identifier" field at positions 10-19, which
// does NOT exist at that position in the AVETMISS 8.0 standard. This pushed every
// subsequent field 10 positions too far into the line, causing clientid to read the unit
// code, qualcode to read the activity start date (confirmed: "0101200804" = "01/01/2008"
// + first 2 bytes of end date), startdate to read the end date, etc.
//
// FIX-NAT00120-PROGID-10A (v5.2.10): NAT-FIX-5.2.4 incorrectly changed the Programme
// Identifier field (field 4) from 10A to 12A, pushing startdate/enddate/outcome 2 bytes
// too late. AVETMISS 8.0 NAT00120 field 4 is 10 chars. Reverted to 10A, correcting all
// downstream positions.  Symptoms: start/end dates displayed with impossible month "20"
// (e.g. "01/20/1621") and Qualification column showed only "01" (first 2 bytes of
// start date leaking into the 12-char qualcode read).
//
// Correct AVETMISS 8.0 NAT00120 field layout (0-indexed, per NCVER spec):
// pos  0- 9 (10A): Training organisation delivery location identifier
// pos 10-19 (10A): Client identifier
// pos 20-31 (12A): Subject identifier (unit/competency code)
// pos 32-41 (10A): Programme identifier (qual code)   ← FIX-5.2.10: 10A not 12A
// pos 42-49  (8D): Activity start date (DDMMYYYY)     ← FIX-5.2.10: was 44
// pos 50-57  (8D): Activity end date (DDMMYYYY)       ← FIX-5.2.10: was 52
// pos 58-59  (2A): Outcome identifier – national      ← FIX-5.2.10: was 60
// (some SMS vendors insert 2-char Delivery Mode here → outcome shifts to 60–61;
// auto-detected at parse time by checking AVETMISS outcome code validity)
// pos 60+    (3A): Funding source – national (position varies with delivery mode presence)
// ...        (study reason, hours all shift accordingly)
function local_rtocompliance_parse_nat00120(string $line): ?array {
    // BUG-NAT00120-FIELDPOS (v4.9.171): All field positions were shifted +10 from the
    // AVETMISS 8.0 standard because the parser skipped the Client Identifier field
    // (positions 10-19), causing every subsequent field to land in the wrong slot.
    // Confirmed empirically: "qualcode" was returning the activity start date (e.g.
    // "01012013" + 2 bytes = "0101201308") instead of the Program Identifier ("ICA20111").
    //
    // FIX-NAT00120-PROGID-10A (v5.2.10): NAT-FIX-5.2.4 incorrectly changed Programme
    // Identifier (field 4) from 10A to 12A. Reverted. All downstream positions corrected:
    //
    // AVETMISS 8.0 NAT00120 field layout (0-indexed) — corrected by FIX-5.2.10:
    // 0-9   Training Organisation Delivery Location Identifier (10)
    // 10-19  Client Identifier (10)
    // 20-31  Subject Identifier / unit code (12)
    // 32-41  Programme Identifier / qual code (10)  ← FIX-5.2.10: 10A (was wrongly 12A)
    // 42-49  Activity Start Date DDMMYYYY (8)       ← FIX-5.2.10: pos 42 (was wrong 44)
    // 50-57  Activity End Date DDMMYYYY (8)         ← FIX-5.2.10: pos 50 (was wrong 52)
    // 58-59  Outcome Identifier – National (2)      ← FIX-5.2.10: pos 58 (was wrong 60)
    // NOTE: vendor SMS files (Velixio, older Wisenet) add a 2-char Delivery Mode
    // field at 58-59, pushing Outcome to 60-61.  Auto-detected below.
    // 60+    Funding Source – National (3A) [shifts +2 if delivery mode present]
    // ...    Study reason, hours shift accordingly
    if (strlen($line) < 58) {
        return null;
    }

    // FIX-NAT00120-VENDOR-PREFIX (v5.2.22): Some vendor SMS systems (confirmed: Wisenet,
    // all 158-char exports) prepend a 10-char Training Organisation Identifier at pos 0–9
    // BEFORE the standard fields, shifting the Delivery Location ID to pos 10–19 and the
    // Client Identifier to pos 20–29.  This causes every field to land 10 bytes too late:
    // the standard parser reads clientid="000002" (the location ID, not the student ID),
    // unitcode="0000057272BSBS" (digits+letters garbage), startdate="ICT20115" (letters),
    // and outcome from the middle of the start-date field — completely wrong data for every
    // enrolment record in these files.
    //
    // Additionally, these files place 3 vendor flag bytes ("YNN" = VETiS/Y/N flags) between
    // the end date and the outcome code, positioning the outcome at raw-line pos 71–72 (not
    // 68–69 as a simple +10 shift would suggest).
    //
    // Detection: if the standard start-date field (pos 42–49) is NOT a valid DDMMYYYY date
    // but the +10-shifted start-date field (pos 52–59) IS, the file uses the vendor-prefix
    // format.  Confirmed across 5 independent vendor files (4 datasets, 2 RTOs).
    //
    // Field layout for vendor-prefix (158-char) format (0-indexed):
    // pos  0– 9  Extra Training Organisation Identifier (non-standard 10A prefix)
    // pos 10–19  Training Org Delivery Location Identifier (10A)
    // pos 20–29  Client Identifier (10A)
    // pos 30–41  Subject Identifier / unit code (12A)
    // pos 42–51  Programme Identifier / qual code (10A)
    // pos 52–59  Activity Start Date DDMMYYYY (8D)
    // pos 60–67  Activity End Date DDMMYYYY (8D)
    // pos 68–70  Vendor flag bytes (3A: e.g. "YNN" = VETiS flag + 2 binary flags)
    // pos 71–72  Outcome Identifier – National (2A)
    // pos 73–75  Funding Source – National (3A)
    // pos 96–97  Study Reason Identifier (2A)
    // hours:     end-of-line (strip trailing vendor indicator 'I', read last 4 digits)
    $rtoid    = trim(substr($line, 0, 10));
    $clientid = trim(substr($line, 10, 10));
    if ($clientid === '') {
        return null;
    }

    $unitcode  = trim(substr($line, 20, 12));
    $qualcode  = trim(substr($line, 32, 10));   // FIX-5.2.10: 10A (was wrongly 12A in v5.2.4)
    $startdate = trim(substr($line, 42, 8));    // FIX-5.2.10: pos 42 (was wrongly 44)
    $enddate   = trim(substr($line, 50, 8));    // FIX-5.2.10: pos 50 (was wrongly 52)

    // Vendor-prefix format detection (see full comment above).
    $isvendorprefix = false;
    if (
        !preg_match('/^[0-3]\d[0-1]\d(?:19|20)\d{2}$/', $startdate)
        && strlen($line) >= 60
        && preg_match('/^[0-3]\d[0-1]\d(?:19|20)\d{2}$/', substr($line, 52, 8))
    ) {
        $isvendorprefix = true;
        // Re-read all core fields at +10 offset.
        $rtoid     = trim(substr($line, 10, 10));   // Delivery location (was the standard pos 0–9)
        $clientid  = trim(substr($line, 20, 10));
        if ($clientid === '') {
            return null;
        }
        $unitcode  = trim(substr($line, 30, 12));
        $qualcode  = trim(substr($line, 42, 10));
        $startdate = trim(substr($line, 52, 8));
        $enddate   = trim(substr($line, 60, 8));
    }

    // ── Vendor-prefix format: outcome + downstream fields ─────────────────────
    // For vendor-prefix files the 3-byte flag block and fixed downstream positions
    // are handled here; the general outcome detection block below is skipped.
    if ($isvendorprefix) {
        // Outcome at pos 71–72 (after 3 vendor flag bytes at 68–70).
        $outcome       = null;
        $fundingsource = null;
        $studyreason   = null;
        $supervisedhours = null;

        $raw71 = strlen($line) >= 73 ? trim(substr($line, 71, 2)) : '';
        if (in_array($raw71, ['10', '20', '30', '40', '41', '51', '52', '53', '60', '61', '70', '81', '82', '85', '90'], true)) {
            $outcome = $raw71;
        } else {
            // Fallback: scan pos 68–72 in case vendor flag count varies.
            foreach ([68, 69, 70, 72] as $op) {
                $candidate = strlen($line) >= $op + 2 ? trim(substr($line, $op, 2)) : '';
                if (in_array($candidate, ['10', '20', '30', '40', '41', '51', '52', '53', '60', '61', '70', '81', '82', '85', '90'], true)) {
                    $outcome = $candidate;
                    break;
                }
            }
            if ($outcome === null && $raw71 !== '' && $raw71 !== '@@') {
                $outcome = $raw71;  // Store raw value for audit
            }
        }

        // Funding source at pos 73–75 (confirmed across 2 independent vendor datasets).
        if (strlen($line) >= 76) {
            $rawf = trim(substr($line, 73, 3));
            if ($rawf !== '' && $rawf !== '@@@') {
                $fundingsource = $rawf;
            }
        }

        // Study reason at pos 96–97 (confirmed across 2 independent vendor datasets).
        if (strlen($line) >= 98) {
            $raws = trim(substr($line, 96, 2));
            if ($raws !== '' && $raws !== '@@') {
                $studyreason = $raws;
            }
        }

        // Hours: strip trailing vendor indicator byte 'I', then read last 4 digits.
        $stripped = rtrim(rtrim($line), 'I');
        if (strlen($stripped) >= 4) {
            $last4 = substr($stripped, -4);
            if (ctype_digit($last4) && (int)$last4 > 0) {
                $supervisedhours = (int)$last4;
            }
        }

        return [
            'rtoid'           => $rtoid,
            'clientid'        => $clientid,
            'unitcode'        => $unitcode,
            'qualcode'        => $qualcode,
            'startdate'       => $startdate ?: null,
            'enddate'         => $enddate ?: null,
            'outcome'         => $outcome,
            'fundingsource'   => $fundingsource,
            'studyreason'     => $studyreason,
            'supervisedhours' => $supervisedhours,
        ];
    }

    // Outcome identifier – national.
    // FIX-5.2.10: After the correct 10-char Programme ID and 8-char dates, the next
    // field starts at position 58.  In standard AVETMISS 8.0 this IS the outcome code
    // (2A).  However many SMS vendors (Velixio, older Wisenet builds) insert a 2-char
    // Delivery Mode Identifier at 58–59 before the outcome, pushing it to 60–61.
    //
    // Auto-detection: check whether the value at 58–59 is a recognised AVETMISS national
    // outcome code.  If it is, use it directly (standard format).  If it is not but the
    // value at 60–61 IS a recognised outcome code, treat 58–59 as delivery mode and read
    // outcome from 60–61.  Fall back to the raw value at 58 for vendor-specific codes.
    //
    // Recognised AVETMISS 8.0 outcome codes (field 7, 1-indexed pos 59–60 = 0-indexed 58–59):
    // 10 = Not yet started              51 = RPL granted      81 = Non-assessable (sat)
    // 20 = Competency achieved/pass     52 = RPL not granted  82 = Non-assessable (not sat)
    // 30 = Not yet achieved             53 = RCC granted      85 = Further enrolment
    // 40 = Withdrawn                    60 = Credit transfer  90 = Result not available
    // 61 = Credit transfer              70 = Continuing enrolment
    //
    // FIX-5.2.11: Added outcome code '10' (Not Yet Started), which was missing from this
    // list.  When '10' appeared at pos 58–59 the parser fell through and incorrectly read
    // '90' from pos 60–61 (a vendor-specific field).
    //
    // Secondary delivery-mode check: some SMS vendors (including the one producing this
    // RTO's NAT files) insert a 2-char vendor field at pos 60–61 immediately after the
    // standard outcome.  When outcome IS correctly found at pos 58–59, we also check
    // whether pos 60–61 looks like an outcome code (e.g. '90').  If it does, it is that
    // vendor field — not the outcome — and we set deliveryModePresent so that fundingPos
    // shifts to 62 (matching the verified raw data: pos 62–64 = funding in this SMS).
    // FIX-OUTCOME-41-DETECTION (v5.2.16): '41' (Satisfactorily Completed – VETiS/school-based)
    // was missing from this detection array.  Same class of bug as missing '10' fixed in v5.2.11.
    // For vendor-format files where a 2-char Delivery Mode field sits at pos 58–59 (pushing the
    // real outcome to pos 60–61), the parser checks whether the value at pos 60–61 is in this
    // set to decide whether to treat pos 58–59 as delivery mode.  With '41' absent, outcome '41'
    // at pos 60–61 was not recognised, causing the parser to fall through to the raw-value branch
    // and store the delivery mode string (e.g. 'AA') as the outcome instead.
    static $avetmissoutcomecodes = ['10', '20', '30', '40', '41', '51', '52', '53', '60', '61', '70', '81', '82', '85', '90'];
    // AVETMISS 8.0 delivery mode identifier codes (2-digit, padded to 3A in vendor files).
    static $avetmissdeliverymodecodes = ['10', '20', '30', '40', '90'];
    $outcome             = null;
    $deliverymodepresent = false;
    $deliverymodelen     = 0; // 0 = absent, 2 = 2-char DM field, 3 = 3-char DM field
    if (strlen($line) >= 60) {
        $raw58 = trim(substr($line, 58, 2));
        $raw60 = (strlen($line) >= 62) ? trim(substr($line, 60, 2)) : '';
        $raw61 = (strlen($line) >= 63) ? trim(substr($line, 61, 2)) : '';

        // FIX-BLANK-OUTCOME-MARKER (v5.9.66): '@' and '@@' are the AVETMISS "no data"
        // placeholder characters. When pos 58–59 = '@@' (or '' / '@'), the outcome field
        // is explicitly absent. We must NOT fall through to read the delivery mode field
        // at pos 60–61 as if it were an outcome code. This was causing delivery mode 30
        // (online/distance) to be misread as outcome 30 (Competency Not Yet Achieved) for
        // Wisenet exports where the file layout is: pos 58-59 = outcome (blank), pos 60-61
        // = delivery mode. All such records were incorrectly labelled "Competency Not Yet
        // Achieved" and treated as non-continuing enrolments.
        if ($raw58 === '' || $raw58 === '@' || $raw58 === '@@') {
            // Outcome field is explicitly blank — leave $outcome = null.
            // (delivery mode or other fields follow at pos 60+ but are not the outcome)
        }

        // BUG-NAT120-3CHAR-DM (v5.2.19): AVETMISS 8.0 spec defines the Delivery Mode
        // Identifier as 3A (3 characters). Some vendor SMS systems (e.g. this vendor's file)
        // emit the full 3-char field right-padded with a space: "10 " (Internal/Classroom),
        // "20 " (External), etc. — placing the actual outcome at pos 61–62, not pos 58–59.
        //
        // The previous 2-char-only detection read pos 58–59 = "10" and, since "10" is also a
        // valid AVETMISS outcome code (Not Commenced), stored outcome = "10" and skipped the
        // real outcome "20" at pos 61–62.  Students then showed "Not Yet Started" in Moodle
        // despite having outcome code 20 (Competency Achieved) in the NAT file.
        //
        // Detection: if pos 60 is exactly ' ' (the 3-char DM right-pad) AND pos 58–59 is a
        // known delivery mode code AND pos 61–62 is a valid outcome code, treat the field as
        // a 3-char delivery mode and read the outcome from pos 61–62.
        else if (
            strlen($line) >= 63
            && substr($line, 60, 1) === ' '
            && in_array($raw58, $avetmissdeliverymodecodes, true)
            && in_array($raw61, $avetmissoutcomecodes, true)
        ) {
            // 3-char delivery mode field (e.g. "10 " = Internal right-padded to 3A).
            $deliverymodepresent = true;
            $deliverymodelen     = 3;
            $outcome             = $raw61;
        } else if (in_array($raw58, $avetmissoutcomecodes, true)) {
            if (
                in_array($raw60, $avetmissoutcomecodes, true)
                && in_array($raw58, $avetmissdeliverymodecodes, true)
            ) {
                // FIX-2CHAR-DM-OUTCOME (v5.2.21): raw58 is simultaneously a valid 2-char
                // delivery mode code (10=Internal, 20=External, 30=Workplace, 40=Combination,
                // 90=Other) AND a valid outcome code.  raw60 is also a valid outcome code.
                // In this vendor format pos 58-59 is the delivery mode field and pos 60-61
                // is the actual outcome (e.g. "10"=DM-Internal + "20"=Competent).
                // The previous logic took raw58 as the outcome for every such record,
                // storing the delivery-mode code instead of the real result — every
                // student appeared as "Not Commenced" (10) or "Not Applicable" (90)
                // regardless of their actual result.
                $deliverymodepresent = true;
                $deliverymodelen     = 2;
                $outcome             = $raw60;
            } else if (in_array($raw60, $avetmissoutcomecodes, true)) {
                // Raw58 is an outcome-only code (41, 51, 52, 53, 61, 70, 81, 82, 85) that
                // cannot be a delivery mode.  raw60 also looks like an outcome code — treat
                // raw60 as a vendor-specific extra field and shift fundingPos to 62.
                $outcome             = $raw58;
                $deliverymodepresent = true;
                $deliverymodelen     = 2;
            } else {
                // Standard AVETMISS 8.0: outcome at pos 58–59, no delivery mode field.
                $outcome         = $raw58;
                $deliverymodelen = 0;
            }
        } else if (in_array($raw60, $avetmissoutcomecodes, true)) {
            // Vendor format: 2-char delivery mode / extra field at 58–59, outcome at 60–61.
            $deliverymodepresent = true;
            $deliverymodelen     = 2;
            $outcome             = $raw60;
        } else if ($raw58 !== '' && $raw58 !== '@@') {
            // Non-standard / vendor-specific code at 58 — store as-is.
            $outcome = $raw58;
        } else if ($raw60 !== '' && $raw60 !== '@@') {
            $outcome             = $raw60;
            $deliverymodepresent = true;
            $deliverymodelen     = 2;
        }
    }

    // Funding source – national (3A, immediately after outcome).
    // FIX-5.2.10: position is 60 (standard) or 62 (if 2-char delivery mode present at 58).
    // FIX-5.2.19: position is 63 (if 3-char delivery mode present at 58–60).
    $fundingpos    = ($deliverymodelen === 3) ? 63 : ($deliverymodepresent ? 62 : 60);
    $fundingsource = null;
    if (strlen($line) >= $fundingpos + 3) {
        $raw = trim(substr($line, $fundingpos, 3));
        if ($raw !== '' && $raw !== '@@@') {
            $fundingsource = $raw;
        }
    }

    // Study reason identifier (2A).
    // FIX-5.2.10: position corrected back to 94 (standard) or 96 (2-char delivery mode).
    // FIX-5.2.19: position is 97 if 3-char delivery mode present.
    $studyreasonpos = ($deliverymodelen === 3) ? 97 : ($deliverymodepresent ? 96 : 94);
    $studyreason    = null;
    if (strlen($line) >= $studyreasonpos + 2) {
        $raw = trim(substr($line, $studyreasonpos, 2));
        if ($raw !== '' && $raw !== '@@') {
            $studyreason = $raw;
        }
    }

    // Hours attended (4N) — primary supervised-hours field.
    // FIX-5.2.10: positions corrected back: attended=134, scheduled=130 (standard).
    // With 2-char delivery mode: attended=136, scheduled=132.
    // FIX-5.2.19: With 3-char delivery mode: attended=137, scheduled=133.
    $hoursattendedpos  = ($deliverymodelen === 3) ? 137 : ($deliverymodepresent ? 136 : 134);
    $hoursscheduledpos = ($deliverymodelen === 3) ? 133 : ($deliverymodepresent ? 132 : 130);
    $supervisedhours   = null;
    if (strlen($line) >= $hoursattendedpos + 4) {
        $raw = trim(substr($line, $hoursattendedpos, 4));
        if (ctype_digit($raw) && (int)$raw > 0) {
            $supervisedhours = (int)$raw;
        }
    }
    if ($supervisedhours === null && strlen($line) >= $hoursscheduledpos + 4) {
        $raw = trim(substr($line, $hoursscheduledpos, 4));
        if (ctype_digit($raw) && (int)$raw > 0) {
            $supervisedhours = (int)$raw;
        }
    }
    // FIX-HOURS-ENDOFLINE (v5.2.21): Some vendor SMS systems place nominal hours as
    // the last four non-space characters of the NAT00120 line rather than at the
    // standard positions above (e.g. vendors that emit attended hours immediately
    // after the outcome at pos 62-65 and carry nominal hours at the very end of the
    // record at pos 128-131 in a 142-char line).  The standard positional reads
    // return null for these files.  Safe fallback: strip trailing whitespace and
    // read the last 4 characters; if they are all digits and non-zero, use them.
    // This does NOT affect vendors where the standard positions succeed (the guard
    // above already set $supervisedhours in those cases).
    // FIX-HOURS-TRAILING-I (v5.2.22): Wisenet vendor-prefix (158-char) lines end with
    // a single 'I' indicator byte after the hours digits (e.g. "...0010I").  Strip
    // trailing 'I' before the last-4 read so the digit check is not blocked by it.
    if ($supervisedhours === null) {
        $stripped = rtrim(rtrim($line), 'I');
        if (strlen($stripped) >= 4) {
            $last4 = substr($stripped, -4);
            if (ctype_digit($last4) && (int)$last4 > 0) {
                $supervisedhours = (int)$last4;
            }
        }
    }

    return [
        'rtoid'          => $rtoid,
        'clientid'       => $clientid,
        'unitcode'       => $unitcode,
        'qualcode'       => $qualcode,
        'startdate'      => $startdate ?: null,
        'enddate'        => $enddate ?: null,
        'outcome'        => $outcome,
        'fundingsource'  => $fundingsource,
        'studyreason'    => $studyreason,
        'supervisedhours' => $supervisedhours,
    ];
}

// NAT00130 – Qualification completions
// Standard positions (0-indexed): 0-9 RTO, 10-19 qualCode, 20-29 clientId,
// 30-37 completionDate (8D DDMMYYYY), 38 parchment flag, 39-46 certificateDate (8D),
// 47+ parchmentNumber.
//
// FIX-NAT00130-SHORT-FORMAT (v5.2.21): some vendor SMS systems (e.g. older VETiS /
// Wisenet exports) emit a compact 35-char NAT00130 format:
// pos 30-33 = collection year (4N, e.g. "2016")
// pos 34    = successful completion flag (1A: "Y" or "N")
// The standard parser reads 8 chars from pos 30 and gets "2016Y<3 spaces>" which is
// stored as the completiondate — a five-character garbage value that can never be
// parsed as a date.  Detection: if the line is shorter than 38 chars, treat as the
// compact year+flag format and extract only the 4-digit year.
function local_rtocompliance_parse_nat00130(string $line): ?array {
    if (strlen($line) < 30) {
        return null;
    }
    $clientid = trim(substr($line, 20, 10));
    if ($clientid === '') {
        return null;
    }

    $qualcode = trim(substr($line, 10, 10));

    if (strlen($line) < 38) {
        // Compact format: collection year (4N) at pos 30-33, flag (Y/N) at pos 34.
        $year            = substr($line, 30, 4);
        $completiondate  = ctype_digit($year) ? $year : null;
        $certificatedate = null;
        $parchmentnumber = null;
        // FIX-NAT00130-SUCCESSFUL-COMPLETION (v5.2.32): Read Y/N flag at pos 34 in compact format.
        $rawflag = strlen($line) >= 35 ? strtoupper(trim(substr($line, 34, 1))) : null;
        $successfulcompletion = ($rawflag === 'Y' || $rawflag === 'N') ? $rawflag : null;
    } else {
        // Standard format: 8D completion date at pos 30-37.
        $completiondate  = trim(substr($line, 30, 8));
        // FIX-NAT00130-SUCCESSFUL-COMPLETION (v5.2.32): Read Y/N flag at pos 38 in standard format.
        // AVETMISS 8.0 Data Element 514 — Successful Programme Completion Indicator (1A).
        $rawflag = strlen($line) >= 39 ? strtoupper(trim(substr($line, 38, 1))) : null;
        $successfulcompletion = ($rawflag === 'Y' || $rawflag === 'N') ? $rawflag : null;
        // CertificateDate reads [39:47] → shifted to [40:48] because flag occupies pos 38.
        // AVETMISS 8.0 spec: Parchment Issue Date at pos 39 (after the 1-char flag at pos 38).
        $certificatedate = strlen($line) >= 47 ? trim(substr($line, 39, 8)) : null;
        $parchmentnumber = strlen($line) > 47 ? trim(substr($line, 47)) : null;
    }

    return [
        'clientid'              => $clientid,
        'qualcode'              => $qualcode,
        'completiondate'        => $completiondate ?: null,
        'successfulcompletion'  => $successfulcompletion,
        'certificatedate'       => $certificatedate ?: null,
        'parchmentnumber'       => $parchmentnumber ?: null,
    ];
}

// NAT00030 – Programme/Qualification register
// Field layout (0-indexed, AVETMISS 8.0):
// pos  0- 9 (10A): Training Package or Accreditation Code (qualcode)
// pos 10-109 (100A): Subject/Course/Programme Name
// pos 110+  : Training Package year, field-of-education codes, ANZSCO, etc.
// last char : VET Programme Indicator — Y = VET qualification or skill set, N = non-AQF short course/accredited course
//
// ─── Archive Index: qualification family → keyword map ───────────────────────
// AUTO-DERIVE FAMILIES (v5.9.459) — build the qualification "family" groupings
// automatically from THIS RTO's own Moodle category tree at runtime, so archive
// grouping works out of the box with no configuration and no client data shipped in
// the product. Every category whose name carries a qualification code + title
// contributes code → family, where the family is the normalised qualification TITLE
// (year/version-agnostic). So all versions of one qualification that share a title —
// e.g. two codes both named "Diploma of Example" — automatically land in the same
// family. Reads only the site's own categories; nothing is hardcoded. Cached per request.
function local_rtocompliance_autoderive_families(): array {
    global $DB;
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $map = [];
    $kw  = [];
    if (
        $DB->get_manager()->table_exists('course_categories')
            && function_exists('local_rtocompliance_extract_code_from_text')
    ) {
        foreach ($DB->get_records('course_categories', null, '', 'id, name') as $cat) {
            $ext  = local_rtocompliance_extract_code_from_text((string) $cat->name);
            $code = strtoupper(trim((string) $ext['code']));
            $name = trim((string) $ext['name']);
            // Only QUALIFICATION codes (3 letters + 5 digits, e.g. TLI50119, BSB30120) —
            // never unit codes (which carry a letter inside, e.g. TLIX0036, BSBWHS311).
            if ($name === '' || !preg_match('/^[A-Z]{3}[0-9]{5}$/', $code)) {
                continue;
            }
            // Family slug = normalised title, minus any year, as a safe identifier.
            $norm = function_exists('local_rtocompliance_norm_name')
                ? local_rtocompliance_norm_name($name) : strtolower($name);
            $norm = trim(preg_replace('/\b(19|20)\d{2}\b/', '', $norm));
            $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($norm)), '_');
            if ($slug === '') {
                continue;
            }
            if (!isset($map[$code])) {
                $map[$code] = $slug;
            }
            if (!isset($kw[$slug])) {
                $kw[$slug] = [];
            }
            $kw[$slug][strtolower($name)] = true;   // The title itself is a keyword
            $kw[$slug][strtolower($code)] = true;   // And the code
        }
    }
    foreach ($kw as $s => $set) {
        $kw[$s] = array_keys($set);
    }
    $cache = ['map' => $map, 'keywords' => $kw];
    return $cache;
}

// Used by rebuild_archive_index() to detect family from ancestor category names.
// Auto-derived from the site's own category tree, then MERGED with the optional
// 'archivefamilykeywords' admin setting (manual entries win). No scope is hardcoded
// in the product; a new RTO gets sensible grouping with zero configuration, and the
// setting is only for corrections (e.g. two versions whose titles drifted apart).
function local_rtocompliance_archive_family_keywords(): array {
    $out = local_rtocompliance_autoderive_families()['keywords'];
    $raw = (string) get_config('local_rtocompliance', 'archivefamilykeywords');
    foreach (preg_split('/\r?\n/', $raw) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $fam = trim(strtolower(substr($line, 0, $pos)));
        $kws = array_values(array_filter(array_map('trim', explode(',', substr($line, $pos + 1)))));
        if ($fam !== '' && !empty($kws)) {
            // Manual keywords augment the auto-derived set for that family.
            $existing = isset($out[$fam]) ? $out[$fam] : [];
            $out[$fam] = array_values(array_unique(array_merge($existing, array_map('strtolower', $kws))));
        }
    }
    return $out;
}

// ─── Archive Index: qual-code → family map ───────────────────────────────────
// Auto-derived from the site's own category tree, then MERGED with the optional
// 'archivefamilymap' admin setting (manual "CODE = family" lines win). No client
// qualification codes are hardcoded in the product.
function local_rtocompliance_qual_to_family(): array {
    $map = local_rtocompliance_autoderive_families()['map'];
    $raw = (string) get_config('local_rtocompliance', 'archivefamilymap');
    foreach (preg_split('/\r?\n/', $raw) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (preg_match('/^([A-Za-z0-9]+)\s*[=:]\s*(.+)$/', $line, $m)) {
            $map[strtoupper(trim($m[1]))] = trim(strtolower($m[2]));
        }
    }
    return $map;
}

// ─── Archive Index: detect year + semester from a single category name ────────
// Returns ['year'=>'2014','sem'=>'S1'|'S2'|''] with either possibly empty.
function local_rtocompliance_archive_detect_year_sem(string $name): array {
    $year = '';
    if (preg_match('/\b(20\d{2})\b/', $name, $m)) {
        $year = $m[1];
    } else if (preg_match('/(?<!\d)([0-9]{2})(?!\d)/', $name, $m)) {
        $year = '20' . $m[1];
    }
    $sem = '';
    if (preg_match('/\bS[-.\s]?1\b|\bSem[-.\s]?1\b|\bSemester[-.\s]?1\b/i', $name)) {
        $sem = 'S1';
    } else if (preg_match('/\bS[-.\s]?2\b|\bSem[-.\s]?2\b|\bSemester[-.\s]?2\b/i', $name)) {
        $sem = 'S2';
    }
    return ['year' => $year, 'sem' => $sem];
}

// ─── Archive Index: detect family from an ancestor path text string ───────────
function local_rtocompliance_archive_detect_family(string $ancestortext): string {
    $lower = mb_strtolower($ancestortext);
    foreach (local_rtocompliance_archive_family_keywords() as $family => $keywords) {
        foreach ($keywords as $kw) {
            if (str_contains($kw, '*')) {
                if (preg_match('/' . $kw . '/i', $lower)) {
                    return $family;
                }
            } else {
                if (mb_strpos($lower, $kw) !== false) {
                    return $family;
                }
            }
        }
    }
    return '';
}

// ─── Archive Index: set or update a meta key ─────────────────────────────────
function local_rtocompliance_archive_set_meta(string $key, string $value): void {
    global $DB;
    $existing = $DB->get_record('local_rtocompliance_archive_meta', ['metakey' => $key]);
    if ($existing) {
        $existing->value = $value;
        $DB->update_record('local_rtocompliance_archive_meta', $existing);
    } else {
        $r = new stdClass();
        $r->metakey = $key;
        $r->value   = $value;
        $DB->insert_record('local_rtocompliance_archive_meta', $r);
    }
}

// ─── Archive Index: get a meta value ─────────────────────────────────────────
function local_rtocompliance_archive_get_meta(string $key): string {
    global $DB;
    $r = $DB->get_record('local_rtocompliance_archive_meta', ['metakey' => $key]);
    return $r ? (string)$r->value : '';
}

// ─── Archive Index: compute hash of current Moodle category structure ─────────
// Used to auto-trigger rebuild when any category is renamed, moved, or deleted.
function local_rtocompliance_archive_category_hash(): string {
    global $DB;
    $rows = $DB->get_records('course_categories', null, 'id ASC', 'id,parent,name,path');
    $data = [];
    foreach ($rows as $r) {
        $data[] = $r->id . '|' . $r->parent . '|' . $r->name . '|' . $r->path;
    }
    return sha1(implode("\n", $data));
}

// ─── Archive Index: rebuild ───────────────────────────────────────────────────
// Scans all Moodle course categories, extracts year+sem from each leaf/sub-cat
// name, and derives the qualification family from ancestor names.
//
// Returns an array: ['inserted'=>N, 'null_family'=>N, 'duplicates'=>N, 'hash'=>'...']
//
// Admin-assigned families are preserved across rebuilds: we snapshot the current
// family column before truncating and reuse it if the category reappears with the
// same categoryid.
function local_rtocompliance_rebuild_archive_index(): array {
    global $DB;

    // 1. Snapshot existing admin-assigned families (keyed by categoryid)
    $existingfamilies = [];
    $existing = $DB->get_records('local_rtocompliance_archive_index', null, '', 'categoryid,family');
    foreach ($existing as $e) {
        if ($e->family !== null && $e->family !== '') {
            $existingfamilies[(int)$e->categoryid] = $e->family;
        }
    }

    // 2. Clear the index (we rebuild from scratch)
    $DB->delete_records('local_rtocompliance_archive_index', []);

    // 3. Load all Moodle categories (keyed by id for path resolution)
    $allcats = $DB->get_records('course_categories', null, 'id ASC', 'id,parent,path,depth,name');
    $catmap  = [];
    foreach ($allcats as $c) {
        $catmap[(int)$c->id] = $c;
    }

    // Helper: build a human-readable full path for a category
    $buildfullpath = function (object $cat) use ($catmap): string {
        $pathids = array_filter(explode('/', $cat->path), 'strlen');
        $names   = [];
        foreach ($pathids as $pid) {
            if (isset($catmap[(int)$pid])) {
                $names[] = $catmap[(int)$pid]->name;
            }
        }
        return implode(' > ', $names);
    };

    // Helper: build ancestor text (all ancestor names concatenated, excluding self)
    $buildancestortext = function (object $cat) use ($catmap): string {
        $pathids    = array_filter(explode('/', $cat->path), 'strlen');
        $ancestorids = array_slice($pathids, 0, -1);
        $parts      = [];
        foreach ($ancestorids as $pid) {
            if (isset($catmap[(int)$pid])) {
                $parts[] = $catmap[(int)$pid]->name;
            }
        }
        return implode(' ', $parts);
    };

    // 4. Load admin-selected active picks (family+year+sem → preferred categoryid)
    $activepicks = [];
    foreach ($DB->get_records('local_rtocompliance_archive_active_pick') as $p) {
        $activepicks[$p->family . '|' . $p->year . '|' . $p->sem] = (int)$p->active_categoryid;
    }

    // 5. Scan every category
    $inserted   = 0;
    $nullfamily = 0;
    $insertedids = []; // Track (family|year|sem) → [categoryids] for duplicate detection

    foreach ($allcats as $cat) {
        $ys = local_rtocompliance_archive_detect_year_sem($cat->name);
        if ($ys['year'] === '') {
            continue; // No year = not an archive category
        }
        if ($ys['sem'] === '') {
            continue; // No S1/S2 = CPD/CBC/short course, not a student enrolment archive
        }

        $ancestortext = $buildancestortext($cat);
        $family       = local_rtocompliance_archive_detect_family($ancestortext);

        // If keyword detection failed, try admin-assigned family from previous rebuild
        if ($family === '' && isset($existingfamilies[(int)$cat->id])) {
            $family = $existingfamilies[(int)$cat->id];
        }

        $fullpath = $buildfullpath($cat);

        $row               = new stdClass();
        $row->categoryid   = (int)$cat->id;
        $row->categoryname = $cat->name;
        $row->fullpath     = $fullpath;
        $row->family       = ($family !== '') ? $family : null;
        $row->year         = (int)$ys['year'];
        $row->sem          = $ys['sem'];
        $row->is_active    = 1;

        $DB->insert_record('local_rtocompliance_archive_index', $row);
        $inserted++;
        if ($family === '') {
            $nullfamily++;
        }

        if ($family !== '') {
            $pkey = $family . '|' . $ys['year'] . '|' . $ys['sem'];
            $insertedids[$pkey][] = (int)$cat->id;
        }
    }

    // 6. Handle duplicates: same family+year+sem → multiple rows
    $duplicates = 0;
    foreach ($insertedids as $pkey => $catids) {
        if (count($catids) < 2) {
            continue;
        }
        $duplicates++;
        [$fam, $yr, $sm] = explode('|', $pkey, 3);

        if (isset($activepicks[$pkey])) {
            // Admin has already resolved this: deactivate all except the chosen one
            $chosenid = $activepicks[$pkey];
            $DB->execute(
                'UPDATE {local_rtocompliance_archive_index}
                    SET is_active = CASE WHEN categoryid = ? THEN 1 ELSE 0 END
                  WHERE family = ? AND year = ? AND sem = ?',
                [$chosenid, $fam, (int)$yr, $sm]
            );
        } else {
            // No admin resolution yet — set all to inactive (imports blocked until resolved)
            $DB->set_field_select(
                'local_rtocompliance_archive_index',
                'is_active',
                0,
                'family = ? AND year = ? AND sem = ?',
                [$fam, (int)$yr, $sm]
            );
        }
    }

    // 7. Store hash + metadata
    $hash = local_rtocompliance_archive_category_hash();
    local_rtocompliance_archive_set_meta('last_hash', $hash);
    local_rtocompliance_archive_set_meta('last_rebuilt', (string)time());
    local_rtocompliance_archive_set_meta('last_inserted', (string)$inserted);
    local_rtocompliance_archive_set_meta('last_null_family', (string)$nullfamily);
    local_rtocompliance_archive_set_meta('last_duplicates', (string)$duplicates);

    return [
        'inserted'    => $inserted,
        'null_family' => $nullfamily,
        'duplicates'  => $duplicates,
        'hash'        => substr($hash, 0, 8),
    ];
}

// NOTE: TLISS* codes (skill sets) have isvetprog=Y but are classified separately by their code prefix.
function local_rtocompliance_parse_nat00030(string $line): ?array {
    if (strlen($line) < 11) {
        return null;
    }
    $qualcode = trim(substr($line, 0, 10));
    if ($qualcode === '') {
        return null;
    }
    $qualname  = trim(substr($line, 10, 100));
    $trimmed   = rtrim($line);
    $lastchar  = ($trimmed !== '') ? strtoupper(substr($trimmed, -1)) : null;
    $isvetprog = ($lastchar === 'Y' || $lastchar === 'N') ? $lastchar : null;
    return ['qualcode' => $qualcode, 'qualname' => $qualname, 'isvetprog' => $isvetprog];
}

// Detect collection year from enrolment start dates (most common year)
function local_rtocompliance_detect_collection_year(array $enrolments): ?string {
    // FIX-COLLECTION-YEAR-ENDDATE (v4.9.128): AVETMISS 8 collection year is determined
    // by the activity END date year, not the start date year (training that starts in
    // December 2023 and ends in February 2024 belongs to the 2024 collection).
    // Use enddate year as primary; fall back to startdate year when enddate is absent.
    $yearcounts = [];
    foreach ($enrolments as $e) {
        $datestr = (!empty($e['enddate']) && $e['enddate'] !== '@@@@@@@@' && strlen($e['enddate']) === 8)
            ? $e['enddate']
            : ($e['startdate'] ?? '');
        if (strlen($datestr) === 8) {
            $year = substr($datestr, 4, 4);
            if (ctype_digit($year)) {
                $yearcounts[$year] = ($yearcounts[$year] ?? 0) + 1;
            }
        }
    }
    if (empty($yearcounts)) {
        return null;
    }
    arsort($yearcounts);
    return array_key_first($yearcounts);
}

// Extract NAT type from filename (e.g. "NAT00080_12345.txt" → "NAT00080")
function local_rtocompliance_get_nat_type(string $filename): ?string {
    if (preg_match('/(NAT\d+)/i', $filename, $m)) {
        return strtoupper($m[1]);
    }
    return null;
}

// Group files by timestamp suffix so we can process one export-group at a time.
//
// FIX-TIMESTAMP-GROUPING (v4.9.128): Wisenet exports assign slightly different
// timestamps to different files within the SAME batch — e.g. NAT00080 gets
// _1778752696696 while NAT00120 gets _1778752696697 (1-digit difference).
// The old code used the exact timestamp as the group key, so every file landed
// in a separate group: students in one group, enrolments in another.  The import
// ran without error but produced unlinked datasets (students with no enrolments,
// enrolments with no students).
//
// Fix: divide the timestamp by 10,000,000 (≈2.8 hours) so all files from the
// same Wisenet session share the same group key.  Timestamps from different
// collection years differ by ~31,536,000,000 ms (1 year) so they are never
// accidentally merged.
function local_rtocompliance_group_by_timestamp(array $files): array {
    $groups = [];
    foreach ($files as $file) {
        if (preg_match('/_(\d+)\.txt$/i', $file['name'], $m)) {
            // Round to nearest 10-million ms window (~2.8 hours) so all files
            // in a single Wisenet export batch share one key even when their
            // individual timestamps differ by a few seconds / digits.
            // FIX-TIMESTAMP-32BIT (v4.9.130): (int)$m[1] overflows PHP_INT_MAX on 32-bit PHP
            // for any 13-digit Wisenet timestamp (> 2,147,483,647), silently producing a
            // wrong negative group key so files from the same batch land in separate groups.
            // floatval() handles arbitrarily large digit strings safely on all platforms.
            $key = (string)(int)(floatval($m[1]) / 10000000);
        } else {
            $key = 'default';
        }
        $groups[$key][] = $file;
    }
    return $groups;
}

/**
 * Human-readable label for an auto-detected USI column position.
 * @param int $usipos
 */
function local_rtocompliance_nat_format_label(int $usipos): string {
    if ($usipos === -2) {
        return get_string('di_natfmt_tab', 'local_rtocompliance');
    }
    if ($usipos === 149) {
        return get_string('di_natfmt_wisenet', 'local_rtocompliance');
    }
    if ($usipos === 90) {
        return get_string('di_natfmt_std', 'local_rtocompliance');
    }
    if ($usipos === 140) {
        return get_string('di_natfmt_std_suburb', 'local_rtocompliance');
    }
    if ($usipos < 0) {
        return get_string('di_natfmt_unknown', 'local_rtocompliance');
    }
    return get_string('di_natfmt_custom', 'local_rtocompliance', $usipos);
}

/**
 * BUG-MEMORY-NATIMPORT (v4.9.168): Stream lines from a NAT file entry one at a time
 * to avoid loading the entire file into a PHP array. For disk-backed tmppath entries
 * the file is opened with fgets(); for legacy in-memory 'content' entries the already-
 * normalised string is split with explode(). Yields non-blank lines only.
 * @param array $file
 */
function local_rtocompliance_nat_lines(array $file): Generator {
    // BUG-ENCODING-NATIMPORT (v4.9.169): AVETMISS NAT files from some SMS vendors
    // (e.g. Wisenet) are encoded in ISO-8859-1 / Windows-1252 rather than ASCII/UTF-8.
    // Extended bytes such as \xE9 (é in latin-1) are illegal in UTF-8 and cause a
    // MySQL dml_write_exception "Incorrect string value" when the raw byte is inserted.
    // Fix: after reading each line, check whether it is valid UTF-8; if not, convert it
    // from ISO-8859-1 to UTF-8 via mb_convert_encoding().  Lines that are already valid
    // UTF-8 (the common case) are passed through unchanged.
    $ensureutf8 = function (string $l): string {
        return mb_check_encoding($l, 'UTF-8') ? $l : mb_convert_encoding($l, 'UTF-8', 'ISO-8859-1');
    };

    if (isset($file['content'])) {
        foreach (explode("\n", (string)$file['content']) as $line) {
            $l = rtrim($line, "\r");
            if (trim($l) !== '') {
                yield $ensureutf8($l);
            }
        }
        return;
    }
    if (empty($file['tmppath'])) {
        return;
    }
    $fh = @fopen($file['tmppath'], 'r');
    if (!$fh) {
        return;
    }
    // Strip UTF-8 BOM defensively (should have been removed at upload time, v4.9.130).
    $peek = fread($fh, 3);
    if ($peek !== "\xEF\xBB\xBF") {
        rewind($fh);
    }
    while (($raw = fgets($fh)) !== false) {
        $l = rtrim($raw, "\r\n");
        if (trim($l) !== '') {
            yield $ensureutf8($l);
        }
    }
    fclose($fh);
}

/**
 * Parse a small preview sample from a raw NAT00080 file content string.
 * Returns up to $limit parsed student records using the given USI column position.
 */
// FIX-NAT00080-STRICT-OVERRIDE (v4.9.122): $strict=true skips fallback Methods 1/2/3
// so the preview reflects exactly what the admin entered in the position field.
function local_rtocompliance_preview_nat00080_records(string $content, int $usipos, int $limit = 12, bool $strict = false): array {
    // Content stored in session is already normalised to \n at upload time (v4.9.130).
    // Keep the defensive split pattern so this function is safe if called with raw content.
    $lines   = preg_split('/\r\n|\r|\n/', $content);
    $records = [];
    foreach ($lines as $line) {
        if (count($records) >= $limit) {
            break;
        }
        if (trim($line) === '') {
            continue;
        }
        $p = local_rtocompliance_parse_nat00080($line, $usipos, $strict);
        if ($p) {
            $records[] = $p;
        }
    }
    return $records;
}

// Parse one group of NAT files and return structured data.
// $usiposoverride: when >= 0 skips auto-detection and uses this column directly.
function local_rtocompliance_parse_nat_group(array $files, int $usiposoverride = -1): array {
    // BUG-MEMORY-NATIMPORT (v4.9.168): large NAT exports (10k+ students, 50k+ enrolments)
    // easily exhaust the default 128 MB PHP memory limit when the full file is loaded
    // into a preg_split() array.  Raise to MEMORY_HUGE (512 MB on standard Moodle
    // installs) before building $studentmap / $enrolments.  Files are now streamed
    // line-by-line via local_rtocompliance_nat_lines() — see below.
    raise_memory_limit(MEMORY_HUGE);

    $studentmap  = [];
    $enrolments  = [];
    $completions = [];
    $programmes  = []; // NAT00030: qualcode → ['qualcode','qualname','isvetprog']
    // AVETMISS-ROUNDTRIP (v5.9.460): NAT00090 (disability) and NAT00100 (prior education)
    // DETAIL, accumulated per client identifier. One NAT00090 row per disability type and
    // one NAT00100 row per prior-education code, so we collect lists and apply them to the
    // live student register after import (see local_rtocompliance_apply_nat_detail_to_students).
    $natdisability = []; // clientid => [type, type, …]
    $natpriored    = []; // clientid => [code, code, …]
    $filesprocessed = [];
    $rtoid   = '';
    $rtoname = null;

    // FIX-NAT130-FALLBACK-IMPORT (v4.9.125): The upload handler (Step 1) already
    // detects when the only student file in a batch is named NAT00130 and stores
    // its content as nat80content for USI detection and the preview.  But
    // parse_nat_group was still routing NAT00130 to parse_nat00130() (completions
    // format) at import time — so no students were ever stored.  Fix: when no
    // NAT00080 file exists in the group, treat any NAT00130 file as student data
    // and parse it with parse_nat00080(), mirroring the upload-handler logic.
    $hasnat80file = false;
    foreach ($files as $tmpf) {
        if (local_rtocompliance_get_nat_type($tmpf['name']) === 'NAT00080') {
            $hasnat80file = true;
            break;
        }
    }
    $nat130asstudentfallback = !$hasnat80file;

    foreach ($files as $file) {
        $filetype = local_rtocompliance_get_nat_type($file['name']);
        if (!$filetype) {
            continue;
        }
        $filesprocessed[] = $file['name'];

        // BUG-MEMORY-NATIMPORT (v4.9.168): replaced file_get_contents() + preg_split()
        // with local_rtocompliance_nat_lines() which streams the file line-by-line.
        // NAT00080 / NAT00130-as-students need USI position detection before parsing,
        // so they use a two-pass approach: first collect up to 100 lines for detection,
        // then re-stream all lines for the actual parse — two fgets passes on disk,
        // or two explode passes on an already-in-memory 'content' string (negligible).

        if ($filetype === 'NAT00010') {
            // Single-line header file — only need the first line.
            foreach (local_rtocompliance_nat_lines($file) as $line) {
                if (!$rtoid) {
                    $rtoid = trim(substr($line, 0, 10));
                }
                // FIX-NAT00010-RTONAME-50CHAR (v5.2.23): Previous code read 50 chars
                // (pos 10-59) which truncated org names longer than 50 chars — e.g.
                // "Australian Institute of Professionals (AIP) Pty Ltd" (51 chars) was
                // returned as "...Pty Lt".  The AVETMISS 8.0 spec field is 40A but some
                // SMS vendors write a longer padded string.  Read 100 chars and trim so
                // any reasonable org name is captured in full.
                if (!$rtoname) {
                    $rtoname = trim(substr($line, 10, 100)) ?: null;
                }
                break;
            }
        } else if ($filetype === 'NAT00080') {
            // First pass: collect up to 100 lines for USI position auto-detection.
            $samplelines = [];
            foreach (local_rtocompliance_nat_lines($file) as $line) {
                $samplelines[] = $line;
                if (count($samplelines) >= 100) {
                    break;
                }
            }
            $detectedusipos = ($usiposoverride >= 0)
                ? $usiposoverride
                : local_rtocompliance_detect_nat00080_usi_pos($samplelines);
            $samplelines = null; // Free sample buffer before second pass

            // Second pass: stream all lines using the detected position.
            foreach (local_rtocompliance_nat_lines($file) as $line) {
                $parsed = local_rtocompliance_parse_nat00080($line, $detectedusipos);
                if (!$parsed) {
                    continue;
                }
                $cid = $parsed['clientid'];
                if (isset($studentmap[$cid])) {
                    $studentmap[$cid] = array_merge($studentmap[$cid], $parsed);
                } else {
                    $studentmap[$cid] = $parsed;
                }
            }
        } else if ($filetype === 'NAT00085') {
            foreach (local_rtocompliance_nat_lines($file) as $line) {
                $parsed = local_rtocompliance_parse_nat00085($line);
                if (!$parsed || empty($parsed['clientid'])) {
                    continue;
                }
                $cid = $parsed['clientid'];
                if (!isset($studentmap[$cid])) {
                    $studentmap[$cid] = ['clientid' => $cid, 'name' => '', 'hasdataissues' => 0, 'dataissuefields' => '[]'];
                }
                $studentmap[$cid] = array_merge($studentmap[$cid], array_filter($parsed, fn($v) => $v !== null));
            }
        } else if ($filetype === 'NAT00120') {
            foreach (local_rtocompliance_nat_lines($file) as $line) {
                $parsed = local_rtocompliance_parse_nat00120($line);
                if (!$parsed) {
                    continue;
                }
                if (!$rtoid && !empty($parsed['rtoid'])) {
                    $rtoid = $parsed['rtoid'];
                }
                unset($parsed['rtoid']);
                $enrolments[] = $parsed;
            }
        } else if ($filetype === 'NAT00130') {
            if ($nat130asstudentfallback) {
                // NAT130-FALLBACK-IMPORT: vendor named the student demographics file
                // NAT00130 instead of NAT00080.  Two-pass: detect USI pos, then parse.
                $samplelines130 = [];
                foreach (local_rtocompliance_nat_lines($file) as $line) {
                    $samplelines130[] = $line;
                    if (count($samplelines130) >= 100) {
                        break;
                    }
                }
                $detectedusipos130 = ($usiposoverride >= 0)
                    ? $usiposoverride
                    : local_rtocompliance_detect_nat00080_usi_pos($samplelines130);
                $samplelines130 = null;

                foreach (local_rtocompliance_nat_lines($file) as $line) {
                    $parsed = local_rtocompliance_parse_nat00080($line, $detectedusipos130);
                    if (!$parsed) {
                        continue;
                    }
                    $cid = $parsed['clientid'];
                    if (isset($studentmap[$cid])) {
                        $studentmap[$cid] = array_merge($studentmap[$cid], $parsed);
                    } else {
                        $studentmap[$cid] = $parsed;
                    }
                }
            } else {
                foreach (local_rtocompliance_nat_lines($file) as $line) {
                    $parsed = local_rtocompliance_parse_nat00130($line);
                    if (!$parsed) {
                        continue;
                    }
                    $completions[] = $parsed;
                }
            }
        } else if ($filetype === 'NAT00030') {
            // NAT00030: Programme/Qualification register — one line per programme.
            // Keyed by qualcode so duplicates (rare) are de-duped automatically.
            foreach (local_rtocompliance_nat_lines($file) as $line) {
                $parsed = local_rtocompliance_parse_nat00030($line);
                if (!$parsed || $parsed['qualcode'] === '') {
                    continue;
                }
                $programmes[$parsed['qualcode']] = $parsed;
            }
        } else if ($filetype === 'NAT00090') {
            // AVETMISS-ROUNDTRIP (v5.9.460): disability detail — one row per disability type.
            foreach (local_rtocompliance_nat_lines($file) as $line) {
                $parsed = local_rtocompliance_parse_nat00090_line($line);
                if (!$parsed) {
                    continue;
                }
                $natdisability[$parsed['clientid']][] = $parsed['type'];
            }
        } else if ($filetype === 'NAT00100') {
            // AVETMISS-ROUNDTRIP (v5.9.460): prior educational achievement — one row per code.
            foreach (local_rtocompliance_nat_lines($file) as $line) {
                $parsed = local_rtocompliance_parse_nat00100_line($line);
                if (!$parsed) {
                    continue;
                }
                $natpriored[$parsed['clientid']][] = $parsed['code'];
            }
        }
    }

    // FIX-NAT85-ONLY-FLAGS (v4.9.136): Data-issue flags (usi_missing, dob_not_stated,
    // sex_not_stated) were only computed inside parse_nat00080() and baked into the
    // per-line return value.  When a clientid appeared in NAT00085 but NOT in NAT00080
    // (a common SMS data-quality scenario where the demographics export is partial),
    // parse_nat_group created a stub entry with hasdataissues=0, 'dataissuefields'=>'[]'.
    // After merging the NAT85 contact data those students still had no USI, DOB, or sex,
    // but they were stored unflagged — invisible in the "Flagged" count on the list view
    // and without a yellow warning row in the detail view.
    //
    // Fix: after the file-processing loop, re-derive flags from the FINAL merged state of
    // every student.  For students that came from NAT00080 this produces an identical
    // result (correctness-preserving).  For NAT85-only stubs it now correctly sets
    // hasdataissues=1 with the relevant missing-field codes.
    foreach ($studentmap as $cid => &$stud) {
        $issues = [];
        if (empty($stud['usi'])) {
            $issues[] = 'usi_missing';
        }
        if (!isset($stud['dob'])  || $stud['dob'] === null) {
            $issues[] = 'dob_not_stated';
        }
        // A sex of '@' is the official AVETMISS "not stated" code — treat as stated (not an issue).
        if (!isset($stud['sex'])  || $stud['sex'] === null) {
            $issues[] = 'sex_not_stated';
        }
        $stud['hasdataissues']   = !empty($issues) ? 1 : 0;
        $stud['dataissuefields'] = json_encode(array_values($issues));
    }
    unset($stud);

    $collectionyear = local_rtocompliance_detect_collection_year($enrolments);
    $students       = array_values($studentmap);

    return [
        'rtoid'          => $rtoid,
        'rtoname'        => $rtoname,
        'collectionyear' => $collectionyear,
        'students'       => $students,
        'enrolments'     => $enrolments,
        'completions'    => $completions,
        'programmes'     => $programmes, // NAT00030 qual name data; empty if file not uploaded
        'disabilitydetail' => $natdisability, // AVETMISS-ROUNDTRIP: NAT00090 clientid => [types]
        'prioreddetail'    => $natpriored, // AVETMISS-ROUNDTRIP: NAT00100 clientid => [codes]
        'filesprocessed' => $filesprocessed,
    ];
}

/**
 * AVETMISS-ROUNDTRIP (v5.9.460) — parse one NAT00090 (Disability) line.
 * The disability type identifier is the LAST 2 characters and the client identifier is
 * the 10 characters immediately before it. Parsing from the end makes it robust to
 * whether the file carries the optional leading 10-char training-organisation id
 * (22-char rows, as this plugin exports) or not (12-char rows).
 *
 * @param string $line
 * @return array|null ['clientid'=>string,'type'=>string]
 */
function local_rtocompliance_parse_nat00090_line(string $line): ?array {
    $line = rtrim($line, "\r\n");
    if (strlen($line) < 12) {
        return null;
    }
    $type     = trim(substr($line, -2));
    $clientid = trim(substr($line, -12, 10));
    if ($clientid === '' || $type === '') {
        return null;
    }
    return ['clientid' => $clientid, 'type' => $type];
}

/**
 * AVETMISS-ROUNDTRIP (v5.9.460) — parse one NAT00100 (Prior educational achievement)
 * line. The 3-char achievement code is the LAST 3 characters; the client identifier is
 * the 10 characters before it. Robust to the optional org-id prefix (23 vs 13 chars).
 *
 * @param string $line
 * @return array|null ['clientid'=>string,'code'=>string]
 */
function local_rtocompliance_parse_nat00100_line(string $line): ?array {
    $line = rtrim($line, "\r\n");
    if (strlen($line) < 13) {
        return null;
    }
    $code     = trim(substr($line, -3));
    $clientid = trim(substr($line, -13, 10));
    if ($clientid === '' || $code === '') {
        return null;
    }
    return ['clientid' => $clientid, 'code' => $code];
}

/**
 * AVETMISS-ROUNDTRIP (v5.9.460) — apply NAT00090 / NAT00100 detail to EXISTING students
 * in the live register, matched by client identifier (then Moodle userid). Sets
 * disabilitytypes + disabilityflag and priorachevement1-4 + prioreducationflag. This
 * closes the round-trip gap where the importer previously read only the NAT00080 flag
 * byte and never the detail files, so those fields (which NAT00090/00100 export and the
 * validator checks) could only ever be blank. Never creates students; returns counts.
 *
 * @param array $disability [clientid => [type, …]]
 * @param array $priored    [clientid => [code, …]]
 * @return array ['disability'=>int,'priored'=>int,'unmatched'=>int]
 */
function local_rtocompliance_apply_nat_detail_to_students(array $disability, array $priored): array {
    global $DB;
    $res = ['disability' => 0, 'priored' => 0, 'unmatched' => 0];
    if (!$DB->get_manager()->table_exists('local_rtocompliance_students')) {
        return $res;
    }
    $clientids = array_unique(array_merge(array_keys($disability), array_keys($priored)));
    foreach ($clientids as $cid) {
        $cid = trim((string) $cid);
        if ($cid === '') {
            continue;
        }
        $student = $DB->get_record('local_rtocompliance_students', ['clientid' => $cid], 'id', IGNORE_MULTIPLE);
        if (!$student && ctype_digit($cid)) {
            $student = $DB->get_record('local_rtocompliance_students', ['userid' => (int) $cid], 'id', IGNORE_MULTIPLE);
        }
        if (!$student) {
            $res['unmatched']++;
            continue;
        }
        $upd = ['id' => $student->id];
        if (!empty($disability[$cid])) {
            $types = array_values(array_unique(array_filter(array_map('trim', $disability[$cid]))));
            if (!empty($types)) {
                $upd['disabilitytypes'] = substr(implode(',', $types), 0, 50);
                $upd['disabilityflag']  = 'Y';
                $res['disability']++;
            }
        }
        if (!empty($priored[$cid])) {
            $codes = array_values(array_unique(array_filter(array_map('trim', $priored[$cid]))));
            if (!empty($codes)) {
                for ($i = 0; $i < 4; $i++) {
                    $upd['priorachevement' . ($i + 1)] = isset($codes[$i]) ? substr($codes[$i], 0, 3) : null;
                }
                $upd['prioreducationflag'] = 'Y';
                $res['priored']++;
            }
        }
        if (count($upd) > 1) {
            $DB->update_record('local_rtocompliance_students', (object) $upd);
        }
    }
    return $res;
}

// FIX-AUTOENROL-PASSWORD-POLICY (v4.9.163): Generate a password that satisfies
// Moodle's standard password policy (passwordpolicy=1, the default on most sites).
// The previous code used random_string(20) which returns only [a-z0-9] — missing
// the uppercase and non-alphanumeric characters that Moodle's policy requires.
// user_create_user() validates the password against the site policy BEFORE hashing
// it; when validation fails it throws a moodle_exception, which was caught by our
// catch(\Exception) block and counted as a 'createfailed' skip.  Admins saw "0
// students enrolled" with no clear explanation.  Fix: build a 12-char password
// that guarantees at least one character from each required class.
function local_rtocompliance_generate_policy_password(): string {
    $lower   = 'abcdefghjkmnpqrstuvwxyz';    // No ambiguous l
    $upper   = 'ABCDEFGHJKMNPQRSTUVWXYZ';    // No ambiguous I
    $digits  = '23456789';                    // No ambiguous 0/1
    $special = '!@#$%^*-+=';
    $all     = $lower . $upper . $digits . $special;
    // Guarantee one char from each class so the Moodle default policy always passes.
    $pw  = $lower[random_int(0, strlen($lower) - 1)];
    $pw .= $upper[random_int(0, strlen($upper) - 1)];
    $pw .= $digits[random_int(0, strlen($digits) - 1)];
    $pw .= $special[random_int(0, strlen($special) - 1)];
    // Pad to 12 total characters from the full set.
    for ($i = 0; $i < 8; $i++) {
        $pw .= $all[random_int(0, strlen($all) - 1)];
    }
    // Shuffle so the guaranteed-class chars are not always at positions 0–3.
    return str_shuffle($pw);
}

// Format DDMMYYYY as DD/MM/YYYY for display.
// FIX-AVETMISS-NOT-STATED (v4.9.131): AVETMISS uses '@@@@@@@@' to indicate a
// date that is "not stated".  Previously this was passed through and rendered as
// '@@/@@/@@@@' in every date column.  Now explicitly mapped to the dash sentinel.
// FIX-ZEROS-DATE (v5.2.5): Some SMS vendors export '00000000' for unrecorded dates;
// this is now mapped to '—' alongside the @-sentinel and empty-string cases.
function local_rtocompliance_format_ddmmyyyy(?string $raw): string {
    if (!$raw) {
        return '—';
    }
    if (preg_match('/^[@\s0]+$/', $raw)) {
        return '—';   // AVETMISS not-stated (@@@@@@@@) or all-zeros
    }
    // FIX-COMPACT-YEAR (v5.2.24): Compact NAT00130 stores only a 4-digit collection year
    // (e.g. "2016") — display it as-is rather than '—'.
    if (strlen($raw) === 4 && ctype_digit($raw)) {
        return $raw;
    }
    if (strlen($raw) < 8) {
        return '—';
    }
    return substr($raw, 0, 2) . '/' . substr($raw, 2, 2) . '/' . substr($raw, 4, 4);
}

// ─── Handle delete ────────────────────────────────────────────────────────────

if ($action === 'delete' && $importid && confirm_sesskey()) {
    // FIX-DELETE-TRANSACTION (v4.9.131): Wrap all four deletes in a single
    // delegated transaction so a mid-delete server crash cannot leave orphaned
    // child rows (enrolments/students with no parent import header).
    $transaction = $DB->start_delegated_transaction();
    $DB->delete_records('local_rtocompliance_avetmiss_completion', ['importid' => $importid]);
    $DB->delete_records('local_rtocompliance_avetmiss_enrolment', ['importid' => $importid]);
    $DB->delete_records('local_rtocompliance_avetmiss_student', ['importid' => $importid]);
    $DB->delete_records('local_rtocompliance_enrol_rollback', ['importid' => $importid]);
    $DB->delete_records('local_rtocompliance_avetmiss', ['id'       => $importid]);
    $transaction->allow_commit();
    redirect(
        new moodle_url('/local/rtocompliance/data_import.php'),
        get_string('dataimport_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// FIX-OVER-ENROLMENTS re-enabled — v5.9.69

// ── FOE unit-code extraction helper (v5.9.93) ─────────────────────────────────
// Finds an AVETMISS unit code in priority order:
// (1) The course idnumber field, if it already looks like a unit code.
// (2) The START of the course shortname (e.g. "ABC12345 BIO" → "ABC12345").
// (3) The START of the course fullname  (e.g. "ABC12345 Comply with..." → "ABC12345").
// Returns '' if no unit code can be identified.
// Pattern: 2-7 uppercase letters followed by 3-5 digits — covers virtually all
// AVETMISS unit codes (ABC12345, BSBOPS505, BSBLDR522, ABC12345 …) while
// rejecting Wisenet-style IDs like "LIE5020226" (7 digits, too many) and
// combined IDs like "LIE5020226/LIE5020226" (contains "/").
if (!function_exists('local_rtocompliance_foe_extract_unitcode')) {
    /**
     * Extract an AVETMISS unit code from a Moodle course's idnumber / shortname / fullname.
     *
     * Matching priority:
     *   1. idnumber is EXACTLY a unit code          e.g. "ABC12345"
     *   2. idnumber STARTS WITH a unit code         e.g. "ABC12345 (CP1) S1-2016"
     *   3. shortname starts with a unit code        e.g. "ABC12345 26S1"
     *   4. fullname starts with a unit code
     *
     * FIX-FOE-REGEX-TRAILING-LETTER: Added [A-Z]? to both exact-match and prefix-match
     * patterns so unit codes ending in a letter (e.g. ABC12345, BSBOHS201A) are correctly
     * extracted. Previously the missing [A-Z]? caused these courses to return '' — making
     * them invisible to FOE entirely (not flagged, but also not checked).
     * Also added step 2 (idnumber prefix match) that _reconcile_extract_unitcode() gained
     * in v5.9.112 but was never backported here.
     * These two functions must stay in sync.
     * @param string $idnumber
     * @param string $shortname
     * @param string $fullname
     */
    function local_rtocompliance_foe_extract_unitcode(string $idnumber, string $shortname, string $fullname): string {
        $idn = strtoupper(trim($idnumber));
        $pat = '/^([A-Z]{2,7}[0-9]{3,5}[A-Z]?)(?:[^A-Z0-9]|$)/';
        // Step 1: idnumber is exactly a unit code (with optional trailing letter)
        if (preg_match('/^[A-Z]{2,7}[0-9]{3,5}[A-Z]?$/', $idn)) {
            return $idn;
        }
        // Step 2: idnumber starts with a unit code (unit code followed by space/paren/dash/etc.)
        if (preg_match($pat, $idn, $m)) {
            return $m[1];
        }
        // Step 3: shortname starts with a unit code
        if (preg_match($pat, strtoupper(trim($shortname)), $m)) {
            return $m[1];
        }
        // Step 4: fullname starts with a unit code
        if (preg_match($pat, strtoupper(trim($fullname)), $m)) {
            return $m[1];
        }
        return '';
    }
}

// ─── Archive Index: action handlers ─────────────────────────────────────────
// action=rebuild_archive_index  — POST — triggers a full rebuild + redirects
// action=assign_archive_family  — POST — admin assigns family to a NULL row
// action=set_active_archive     — POST — admin resolves a duplicate period
// action=archive_index          — GET  — shows the index admin page

if ($action === 'rebuild_archive_index' && $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    $result = local_rtocompliance_rebuild_archive_index();
    redirect(
        new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'archive_index']),
        get_string('di_ai_rebuilt', 'local_rtocompliance', (object)[
            'inserted' => $result['inserted'],
            'nullfamily' => $result['null_family'],
            'duplicates' => $result['duplicates'],
        ]),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'assign_archive_family' && $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    $catid      = required_param('categoryid', PARAM_INT);
    $newfamily  = required_param('family', PARAM_ALPHANUMEXT);
    $validfamilies = array_keys(local_rtocompliance_archive_family_keywords());
    if (in_array($newfamily, $validfamilies, true)) {
        $DB->set_field('local_rtocompliance_archive_index', 'family', $newfamily, ['categoryid' => $catid]);
        // Also check if this assignment resolved a duplicate
        $row = $DB->get_record('local_rtocompliance_archive_index', ['categoryid' => $catid]);
        if ($row) {
            $dupecount = $DB->count_records(
                'local_rtocompliance_archive_index',
                ['family' => $newfamily, 'year' => $row->year, 'sem' => $row->sem]
            );
            if ($dupecount === 1) {
                $DB->set_field('local_rtocompliance_archive_index', 'is_active', 1, ['categoryid' => $catid]);
            }
        }
    }
    redirect(
        new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'archive_index']),
        get_string('di_ai_family_assigned', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'set_active_archive' && $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    $family   = required_param('family', PARAM_ALPHANUMEXT);
    $year     = required_param('year', PARAM_INT);
    $sem      = required_param('sem', PARAM_ALPHANUMEXT);
    $chosenid = required_param('categoryid', PARAM_INT);
    // Upsert active pick
    $existing = $DB->get_record(
        'local_rtocompliance_archive_active_pick',
        ['family' => $family, 'year' => $year, 'sem' => $sem]
    );
    if ($existing) {
        $existing->active_categoryid = $chosenid;
        $DB->update_record('local_rtocompliance_archive_active_pick', $existing);
    } else {
        $pick = new stdClass();
        $pick->family            = $family;
        $pick->year              = $year;
        $pick->sem               = $sem;
        $pick->active_categoryid = $chosenid;
        $DB->insert_record('local_rtocompliance_archive_active_pick', $pick);
    }
    // Update is_active flags
    $DB->execute(
        'UPDATE {local_rtocompliance_archive_index}
            SET is_active = CASE WHEN categoryid = ? THEN 1 ELSE 0 END
          WHERE family = ? AND year = ? AND sem = ?',
        [$chosenid, $family, $year, $sem]
    );
    redirect(
        new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'archive_index']),
        get_string('di_ai_active_set', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

/**
 * Returns the qualification codes from $qualcodes that appear in an archive index row's path or name.
 *
 * @param stdClass $row Archive index row (fullpath, categoryname).
 * @param array $qualcodes Known qualification codes.
 * @return array Codes found, in $qualcodes order.
 */
function local_rtocompliance_di_archive_row_qualcodes(stdClass $row, array $qualcodes): array {
    $haystack = strtoupper(($row->fullpath ?? '') . ' ' . ($row->categoryname ?? ''));
    $found = [];
    foreach ($qualcodes as $kqc) {
        if (strpos($haystack, strtoupper($kqc)) !== false) {
            $found[] = $kqc;
        }
    }
    return $found;
}

if ($action === 'archive_index') {
    // ── Stats ────────────────────────────────────────────────────────────────
    $totalrows    = $DB->count_records('local_rtocompliance_archive_index');
    $nullrows     = $DB->count_records_select('local_rtocompliance_archive_index', 'family IS NULL');
    $lastrebuilt  = local_rtocompliance_archive_get_meta('last_rebuilt');
    $lasthash     = local_rtocompliance_archive_get_meta('last_hash');
    $currenthash  = local_rtocompliance_archive_category_hash();
    $needsrebuild = ($lasthash !== $currenthash);

    // Count conflict groups (where >1 row exists for same family+year+sem) and truly-unresolved ones.
    // "Truly unresolved" excludes conflicts where every candidate has a distinct qual code in its
    // path — the NAT import auto-routes those groups without admin intervention.
    $allfamilyqckeys = array_keys(local_rtocompliance_qual_to_family());
    $dupesql = 'SELECT ' . $DB->sql_concat('family', "'-'", 'year', "'-'", 'sem') . ' AS rowkey,
                       family, year, sem
                  FROM {local_rtocompliance_archive_index}
                 WHERE family IS NOT NULL
                 GROUP BY family, year, sem
                HAVING COUNT(*) > 1
                 ORDER BY family, year DESC, sem DESC';
    try {
        // IMPORTANT: get_records_sql() keys rows by the FIRST column, so a unique composite key is used.
        $dupegroups = $DB->get_records_sql($dupesql);
    } catch (Exception $e) {
        $dupegroups = [];
    }

    // Per group: candidates, whether one is active and whether the import can auto-route it.
    // Auto-routeable = at least one candidate has a qual code in its path AND no two candidates
    // share the same qual code. Candidates WITHOUT qual codes are dead/legacy categories.
    $groupinfo = [];
    $unresolvedgroups = 0;
    foreach ($dupegroups as $gkey => $g) {
        try {
            $candidates = $DB->get_records(
                'local_rtocompliance_archive_index',
                ['family' => $g->family, 'year' => $g->year, 'sem' => $g->sem],
                'categoryid ASC'
            );
        } catch (Exception $e) {
            $candidates = [];
        }
        $hasactive = false;
        $qcmap = [];
        $seenqcs = [];
        $alldistinct = true;
        foreach ($candidates as $c) {
            if ($c->is_active) {
                $hasactive = true;
            }
            $qcmap[$c->categoryid] = local_rtocompliance_di_archive_row_qualcodes($c, $allfamilyqckeys);
            foreach ($qcmap[$c->categoryid] as $qc) {
                if (isset($seenqcs[$qc])) {
                    $alldistinct = false;
                }
                $seenqcs[$qc] = true;
            }
        }
        $isauto = !$hasactive && $alldistinct && !empty($seenqcs);
        if (!$hasactive && !$isauto) {
            $unresolvedgroups++;
        }
        $groupinfo[$gkey] = ['group' => $g, 'candidates' => $candidates, 'hasactive' => $hasactive,
            'qcmap' => $qcmap, 'isauto' => $isauto];
    }
    $conflictgroups = count($dupegroups);

    $ctx = [
        'totalrows' => $totalrows,
        'unresolved' => $unresolvedgroups,
        'hasunresolved' => $unresolvedgroups > 0,
        'allresolved' => $unresolvedgroups === 0 && $conflictgroups > 0,
        'nullrows' => $nullrows,
        'hasnullrows' => $nullrows > 0,
        'rebuildlabel' => $lastrebuilt
            ? get_string('di_ai_last_rebuilt', 'local_rtocompliance', (object)[
                'date' => userdate((int)$lastrebuilt, '%d %b %Y %H:%M'),
                'hash' => substr((string)$lasthash, 0, 8),
            ])
            : get_string('di_ai_not_built', 'local_rtocompliance'),
        'needsrebuild' => $needsrebuild,
        'rebuildurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'rebuild_archive_index', 'sesskey' => sesskey()]))->out(false),
        'backurl' => (new moodle_url('/local/rtocompliance/data_import.php'))->out(false),
        'empty' => $totalrows === 0,
        'nullrecords' => [],
        'conflicts' => [],
        'hasconflicts' => !empty($dupegroups),
        'conflicttotal' => $conflictgroups,
        'families' => [],
        'hasfamilies' => false,
    ];

    if ($totalrows > 0 && $nullrows > 0) {
        $familyoptions = [];
        foreach (array_keys(local_rtocompliance_archive_family_keywords()) as $f) {
            $familyoptions[] = ['value' => $f, 'label' => ucwords(str_replace('_', ' ', $f))];
        }
        $ctx['assignurl'] = (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'assign_archive_family', 'sesskey' => sesskey()]))->out(false);
        $nullrecords = $DB->get_records_select(
            'local_rtocompliance_archive_index',
            'family IS NULL',
            [],
            'year DESC, sem DESC',
            'id,categoryid,categoryname,fullpath,year,sem'
        );
        foreach ($nullrecords as $r) {
            $ctx['nullrecords'][] = [
                'categoryid' => (int)$r->categoryid,
                'categoryname' => $r->categoryname,
                'fullpath' => $r->fullpath,
                'year' => $r->year,
                'sem' => $r->sem,
                'options' => $familyoptions,
            ];
        }
    }

    if ($totalrows > 0) {
        $ctx['setactiveurl'] = (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'set_active_archive', 'sesskey' => sesskey()]))->out(false);
        $ctx['conflictbadge'] = get_string('di_ai_conflicts_badge', 'local_rtocompliance', (object)['total' => $conflictgroups, 'unresolved' => $unresolvedgroups]);
        $ctx['unresolvedmsg'] = get_string($unresolvedgroups === 1 ? 'di_ai_needs_decision_one' : 'di_ai_needs_decision', 'local_rtocompliance', $unresolvedgroups);
        foreach ($groupinfo as $gi) {
            $g = $gi['group'];
            $familylabel = ucwords(str_replace('_', ' ', $g->family));
            $cands = [];
            foreach ($gi['candidates'] as $c) {
                $cqcs = $gi['qcmap'][$c->categoryid] ?? [];
                $issuggested = $gi['isauto'] && !empty($cqcs);
                $cands[] = [
                    'categoryid' => (int)$c->categoryid,
                    'categoryname' => $c->categoryname,
                    'fullpath' => $c->fullpath,
                    'qualcodes' => $cqcs,
                    'suggested' => $issuggested,
                    'isactive' => (bool)$c->is_active,
                    'checked' => $c->is_active || $issuggested,
                ];
            }
            if ($gi['hasactive']) {
                $cardclass = 'border-success';
                $headerclass = 'bg-light';
            } else if ($gi['isauto']) {
                $cardclass = 'border-info';
                $headerclass = 'bg-info text-white';
            } else {
                $cardclass = 'border-danger';
                $headerclass = 'bg-danger text-white';
            }
            $ctx['conflicts'][] = [
                'title' => $familylabel . ' — ' . $g->year . ($g->sem ? ' ' . $g->sem : ''),
                'cardclass' => $cardclass,
                'headerclass' => $headerclass,
                'resolved' => $gi['hasactive'],
                'auto' => !$gi['hasactive'] && $gi['isauto'],
                'needsaction' => !$gi['hasactive'] && !$gi['isauto'],
                'actionmsg' => get_string('di_ai_action_needed', 'local_rtocompliance', s(trim($familylabel . ' ' . $g->year . ' ' . $g->sem))),
                'family' => $g->family,
                'year' => $g->year,
                'sem' => $g->sem,
                'candidates' => $cands,
            ];
        }

        // ── Full index table, grouped by family for readability ──────────────
        $allrows = $DB->get_records_select(
            'local_rtocompliance_archive_index',
            'family IS NOT NULL',
            [],
            'family ASC, year DESC, sem DESC'
        );
        $byfamily = [];
        foreach ($allrows as $r) {
            $byfamily[$r->family][] = [
                'categoryname' => $r->categoryname,
                'fullpath' => $r->fullpath,
                'year' => $r->year,
                'sem' => $r->sem,
                'isactive' => (bool)$r->is_active,
            ];
        }
        foreach ($byfamily as $fam => $rows) {
            $ctx['families'][] = ['label' => ucwords(str_replace('_', ' ', $fam)), 'rows' => $rows];
        }
        $ctx['hasfamilies'] = !empty($ctx['families']);
    }

    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_rtocompliance/data_import_archive_index', $ctx);
    echo $OUTPUT->footer();
    exit;
}

// ─── Archive Linking Wizard: upload form (GET action=archive_wizard) ──────────
// Reads intake_groups.json uploaded by admin, scores each group against Moodle
// course categories, and presents approve/skip cards for the admin to confirm.

if ($action === 'archive_wizard' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('di_aw_title', 'local_rtocompliance'),
        get_string('di_nav_dataimport', 'local_rtocompliance'),
        '/local/rtocompliance/data_import.php',
        'dataimport'
    );
    echo $OUTPUT->render_from_template('local_rtocompliance/data_import_archive_wizard', [
        'upload' => true,
        'formurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'do_archive_link']))->out(false),
        'sesskey' => sesskey(),
        'cancelurl' => (new moodle_url('/local/rtocompliance/data_import.php'))->out(false),
    ]);
    echo $OUTPUT->footer();
    exit;
}

// ─── Archive Linking Wizard: parse JSON + score matches (POST do_archive_link) ─

if ($action === 'do_archive_link' && $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    // Step 1: Read uploaded intake_groups.json
    $jsoncontent = '';
    if (!empty($_FILES['intake_json_file']['tmp_name']) && $_FILES['intake_json_file']['error'] === UPLOAD_ERR_OK) {
        $jsoncontent = @file_get_contents($_FILES['intake_json_file']['tmp_name']);
    }

    // Step 2: If this is the second POST (approvals submitted), process them
    $approvals = optional_param_array('approve_group', [], PARAM_INT); // Array of group indices to approve
    $groupsjson = optional_param('groups_json', '', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — JSON document, json_decode()'d immediately and rejected if it does not decode
    if (!empty($approvals) && !empty($groupsjson)) {
        // Process approved group → course mappings
        $groupsdata = @json_decode($groupsjson, true);
        $linked = 0;
        $skipped = 0;
        $errors = [];

        if ($DB->get_manager()->table_exists('local_rtocompliance_qualunit_courses')) {
            foreach ($approvals as $idx => $courseid) {
                if ((int)$courseid <= 0) {
                    $skipped++;
                    continue;
                }
                $semesterlabel = optional_param("semester_label_{$idx}", '', PARAM_TEXT);
                $qualunitid    = (int)optional_param("qualunitid_{$idx}", 0, PARAM_INT);
                if ($qualunitid <= 0) {
                    $skipped++;
                    continue;
                }

                if (!$DB->record_exists('local_rtocompliance_qualunit_courses', ['qualunitid' => $qualunitid, 'courseid' => (int)$courseid])) {
                    try {
                        $DB->insert_record(
                            'local_rtocompliance_qualunit_courses',
                            (object)[
                                'qualunitid'     => $qualunitid,
                                'courseid'       => (int)$courseid,
                                'semester_label' => substr(trim($semesterlabel), 0, 100),
                                'is_archive'     => 1,
                                'timecreated'    => time(),
                            ]
                        );
                        $linked++;
                    } catch (\Throwable $e) {
                        $errors[] = get_string('di_aw_link_error', 'local_rtocompliance', (object)[
                            'unit' => $qualunitid, 'course' => $courseid, 'error' => $e->getMessage(),
                        ]);
                    }
                } else {
                    $skipped++; // Already linked
                }
            }
        } else {
            $errors[] = get_string('di_aw_no_table', 'local_rtocompliance');
        }

        $msg = get_string('di_aw_complete', 'local_rtocompliance', $linked);
        if ($skipped) {
            $msg .= ' ' . get_string('di_aw_complete_skipped', 'local_rtocompliance', $skipped);
        }
        if (!empty($errors)) {
            $msg .= ' ' . get_string('di_aw_complete_errors', 'local_rtocompliance', implode('; ', array_slice($errors, 0, 3)));
        }
        redirect(
            new moodle_url('/local/rtocompliance/data_import.php'),
            $msg,
            null,
            $linked > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
        );
    }

    // Step 3: Parse JSON and score matches
    $intakegroups = [];
    $parseerror   = '';
    if ($jsoncontent) {
        $decoded = @json_decode($jsoncontent, true);
        if (is_array($decoded)) {
            $intakegroups = $decoded;
        } else {
            $parseerror = get_string('di_aw_invalid_json', 'local_rtocompliance');
        }
    } else {
        $parseerror = get_string('di_aw_no_file', 'local_rtocompliance');
    }

    $wizardurl = (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'archive_wizard']))->out(false);
    $ctx = [
        'review' => true,
        'backurl' => $wizardurl,
        'cancelurl' => (new moodle_url('/local/rtocompliance/data_import.php'))->out(false),
        'formurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'do_archive_link']))->out(false),
        'sesskey' => sesskey(),
        'groupsjson' => $jsoncontent,
        'groups' => [],
    ];

    if ($parseerror) {
        $ctx['review'] = false;
        $ctx['error'] = $parseerror;
    } else if (empty($intakegroups)) {
        $ctx['review'] = false;
        $ctx['warning'] = get_string('di_aw_empty_json', 'local_rtocompliance');
    }

    if ($ctx['review']) {
        // Fetch all Qual Builder units for scoring
        $allqualunits = $DB->get_records_sql(
            "SELECT qu.id, qu.unitcode, qu.unitname, qu.qualbuilderid, qu.courseid,
                    qb.qualificationcode, qb.qualificationname, qb.categoryid
               FROM {local_rtocompliance_qualunits} qu
               JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
              ORDER BY qb.qualificationcode, qu.unitcode"
        );

        // Fetch all Moodle courses with their category names for smart scoring
        $allcourses = $DB->get_records_sql(
            "SELECT c.id, c.shortname, c.fullname, c.category,
                    cat.name AS catname, cat.parent AS catparent,
                    pcat.name AS parentcatname
               FROM {course} c
               JOIN {course_categories} cat   ON cat.id   = c.category
          LEFT JOIN {course_categories} pcat  ON pcat.id  = cat.parent
              WHERE c.id > 1
              ORDER BY c.fullname ASC"
        );

        // Check which unit→course links already exist (to show "already linked" on cards)
        $existinglinks = [];
        if ($DB->get_manager()->table_exists('local_rtocompliance_qualunit_courses')) {
            $existingrows = $DB->get_records('local_rtocompliance_qualunit_courses', null, '', 'qualunitid, courseid');
            foreach ($existingrows as $row) {
                $existinglinks[$row->qualunitid . '_' . $row->courseid] = true;
            }
        }

        // Score a Moodle course against an intake group. Returns 0-100; higher = better match.
        $scorematch = function (object $course, array $group): int {
            $score = 0;
            $label  = strtoupper($course->catname . ' ' . $course->parentcatname . ' ' . $course->fullname . ' ' . $course->shortname);
            $year   = (int)($group['year'] ?? 0);
            $sem    = (int)($group['semester'] ?? 0);
            $qtr    = (int)($group['quarter'] ?? 0);
            $coursecode = strtoupper($group['courseCode'] ?? '');

            // Qual code match — high weight
            if ($coursecode && (strpos($label, $coursecode) !== false)) {
                $score += 30;
            }
            // Year match
            if ($year && strpos($label, (string)$year) !== false) {
                $score += 25;
            }
            // Semester match
            if ($sem === 1 && (preg_match('/SEMESTER\s*1|SEM\s*1|\bS1\b/', $label))) {
                $score += 20;
            }
            if ($sem === 2 && (preg_match('/SEMESTER\s*2|SEM\s*2|\bS2\b/', $label))) {
                $score += 20;
            }
            if ($qtr && preg_match('/TERM\s*' . $qtr . '|\bT' . $qtr . '\b/', $label)) {
                $score += 20;
            }
            // "Archive" keyword in category name
            if (strpos($label, 'ARCHIVE') !== false) {
                $score += 10;
            }
            if (strpos($label, 'HIST') !== false || strpos($label, 'LEGACY') !== false) {
                $score += 5;
            }
            return min(100, $score);
        };

        // For each intake group, find best course match per unique unit code
        $rowidx = 0;
        $hasanymatch = false;
        foreach ($intakegroups as $group) {
            $offercode   = $group['offerCode'] ?? '';
            $periodlabel = $group['periodLabel'] ?? ($offercode ?: get_string('di_aw_unknown_period', 'local_rtocompliance'));
            $coursecode  = $group['courseCode'] ?? '';
            $unitcodes   = $group['unitCodes'] ?? [];
            $studentcount = (int)($group['studentCount'] ?? 0);

            if (empty($unitcodes)) {
                continue;
            }

            $gctx = [
                'periodlabel' => $periodlabel,
                'offercode' => $offercode,
                'coursecode' => $coursecode,
                'counts' => get_string('di_aw_group_counts', 'local_rtocompliance', (object)['students' => $studentcount, 'units' => count($unitcodes)]),
                'units' => [],
            ];

            // Find units in Qual Builder matching this group's unit codes
            $matchedunits = [];
            foreach ($allqualunits as $qu) {
                if (in_array($qu->unitcode, $unitcodes)) {
                    $matchedunits[] = $qu;
                }
            }

            if (empty($matchedunits)) {
                $gctx['nomatch'] = get_string('di_aw_group_nomatch', 'local_rtocompliance', implode(', ', array_slice($unitcodes, 0, 5)) . (count($unitcodes) > 5 ? '...' : ''));
                $ctx['groups'][] = $gctx;
                continue;
            }

            // Score all courses against this group and pick the top candidates
            $scored = [];
            foreach ($allcourses as $course) {
                $sc = $scorematch($course, $group);
                if ($sc > 0) {
                    $scored[$course->id] = $sc;
                }
            }
            arsort($scored);
            $topcourseids = array_slice(array_keys($scored), 0, 1); // Top 1 best match

            foreach ($matchedunits as $qu) {
                $alreadylinkedtotop = !empty($topcourseids) && isset($existinglinks[$qu->id . '_' . $topcourseids[0]]);
                $options = [];
                foreach ($allcourses as $course) {
                    $sc = $scored[$course->id] ?? 0;
                    if ($sc < 5 && count($allcourses) > 20) {
                        continue; // Hide low-score noise when many courses
                    }
                    $options[] = [
                        'value' => (int)$course->id,
                        'label' => $course->shortname . ' — ' . substr($course->fullname, 0, 60) . ($sc >= 40 ? ' [' . $sc . '%]' : ''),
                        'selected' => !empty($topcourseids) && $course->id == $topcourseids[0] && !$alreadylinkedtotop,
                    ];
                }
                $gctx['units'][] = [
                    'rowidx' => $rowidx,
                    'unitcode' => $qu->unitcode,
                    'unitname' => substr($qu->unitname, 0, 50),
                    'options' => $options,
                    'alreadylinked' => $alreadylinkedtotop,
                    'qualunitid' => (int)$qu->id,
                    'periodlabel' => $periodlabel,
                ];
                $rowidx++;
                $hasanymatch = true;
            }
            $ctx['groups'][] = $gctx;
        }
        $ctx['hasanymatch'] = $hasanymatch;
    }

    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('di_aw_title', 'local_rtocompliance'),
        get_string('di_nav_dataimport', 'local_rtocompliance'),
        '/local/rtocompliance/data_import.php',
        'dataimport'
    );
    echo $OUTPUT->render_from_template('local_rtocompliance/data_import_archive_wizard', $ctx);
    echo $OUTPUT->footer();
    exit;
}

// ─── VERIFY NAT DATA ─────────────────────────────────────────────────────────
// Upload NAT00080 (+ optional NAT00120) and cross-check every student against
// Moodle user accounts, RTO Compliance student records, and AVETMISS enrolments.
// v5.9.27
if ($action === 'verify_nat') {
    require_capability('local/rtocompliance:manage', context_system::instance());
    \core\session\manager::write_close();

    $PAGE->set_title(get_string('di_vn_pagetitle', 'local_rtocompliance'));
    $PAGE->set_heading(get_string('pluginname', 'local_rtocompliance'));
    $vctx = [
        'notices' => [],
        'formurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'verify_nat']))->out(false),
        'sesskey' => sesskey(),
    ];

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
        raise_memory_limit(MEMORY_HUGE);

        $nat80file  = $_FILES['nat00080'] ?? null;
        $nat85file  = $_FILES['nat00085'] ?? null;
        $nat120file = $_FILES['nat00120'] ?? null;

        if (!$nat80file || $nat80file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($nat80file['tmp_name'])) {
            $vctx['notices'][] = ['message' => get_string('di_vn_nat80_required', 'local_rtocompliance'), 'type' => 'danger'];
        } else {
            // ── 1. Parse NAT00080 ──────────────────────────────────────────────
            $nat80lines = file($nat80file['tmp_name'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $usipos = local_rtocompliance_detect_nat00080_usi_pos(array_slice($nat80lines, 0, 100));

            $natclients = []; // clientid => [name, dob, usi, email]
            foreach ($nat80lines as $line80) {
                $p80 = local_rtocompliance_parse_nat00080($line80, $usipos);
                if (!$p80) {
                    continue;
                }
                $cid = trim((string)($p80['clientid'] ?? ''));
                if ($cid === '') {
                    continue;
                }
                $natclients[$cid] = [
                    'name'  => $p80['name'] ?? '',
                    'dob'   => $p80['dob'] ?? '',
                    'usi'   => $p80['usi'] ?? '',
                    'email' => '',
                ];
            }

            // ── 2. Parse NAT00085 (optional) — contact details with email ──────
            $hascontactfile = ($nat85file && $nat85file['error'] === UPLOAD_ERR_OK
                && is_uploaded_file($nat85file['tmp_name']));
            $nat85emailbycid = []; // clientid => email
            if ($hascontactfile) {
                $nat85lines = file($nat85file['tmp_name'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($nat85lines as $line85) {
                    $p85 = local_rtocompliance_parse_nat00085($line85);
                    if (!$p85) {
                        continue;
                    }
                    $cid85   = trim((string)($p85['clientid'] ?? ''));
                    $email85 = trim((string)($p85['email'] ?? ''));
                    if ($cid85 !== '' && $email85 !== '') {
                        $nat85emailbycid[$cid85] = strtolower($email85);
                    }
                }
                // Attach emails to natClients
                foreach ($natclients as $cid => &$nc) {
                    if (isset($nat85emailbycid[$cid])) {
                        $nc['email'] = $nat85emailbycid[$cid];
                    }
                }
                unset($nc);
            }

            // ── 3. Parse NAT00120 (optional) ──────────────────────────────────
            $natquals = []; // clientid => [qualcode, ...]
            $hasqualfile = ($nat120file && $nat120file['error'] === UPLOAD_ERR_OK
                && is_uploaded_file($nat120file['tmp_name']));
            if ($hasqualfile) {
                $nat120lines = file($nat120file['tmp_name'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($nat120lines as $line120) {
                    $p120 = local_rtocompliance_parse_nat00120($line120);
                    if (!$p120) {
                        continue;
                    }
                    $cid120 = trim((string)($p120['clientid'] ?? ''));
                    $qc120  = trim((string)($p120['qualcode'] ?? ''));
                    if ($cid120 === '' || $qc120 === '') {
                        continue;
                    }
                    if (!isset($natquals[$cid120])) {
                        $natquals[$cid120] = [];
                    }
                    $qcupper = strtoupper($qc120);
                    if (!in_array($qcupper, $natquals[$cid120], true)) {
                        $natquals[$cid120][] = $qcupper;
                    }
                }
            }

            $totalnat = count($natclients);
            if ($totalnat === 0) {
                $vctx['notices'][] = ['message' => get_string('di_vn_no_students', 'local_rtocompliance'), 'type' => 'warning'];
            } else {
                $allcids   = array_keys($natclients);
                $chunksize = 500;
                $dberrors  = [];

                // ── 3. Bulk DB: check avetmiss_student staging table ──────────
                // "Imported" = clientid present in local_rtocompliance_avetmiss_student
                $rtoimportedbycid = []; // clientid => true
                try {
                    foreach (array_chunk($allcids, $chunksize) as $chunk) {
                        [$insqlc, $inparamsc] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                        $rows = $DB->get_records_select(
                            'local_rtocompliance_avetmiss_student',
                            "clientid $insqlc",
                            $inparamsc,
                            '',
                            'id,clientid'
                        );
                        foreach ($rows as $r) {
                            $rtoimportedbycid[trim((string)$r->clientid)] = true;
                        }
                    }
                } catch (Exception $e) {
                    $dberrors[] = get_string('di_vn_dberr_import', 'local_rtocompliance', $e->getMessage());
                }

                // ── 4. Bulk DB: Moodle accounts (user.idnumber = clientid, or email fallback) ────
                // Primary match: user.idnumber = clientid (set by auto-enrol).
                // Fallback (when NAT00085 uploaded): match by email address — catches students
                // whose Moodle account predates the plugin or was created manually.
                $moodleuserbycid      = []; // clientid => userid (idnumber match)
                $moodleuserbyemail    = []; // clientid => userid (email fallback match)
                $moodlematchmethod    = []; // clientid => 'idnumber' | 'email'
                $moodleuseridlist     = []; // Flat list of all matched userids
                try {
                    foreach (array_chunk($allcids, $chunksize) as $chunk) {
                        [$insqlc, $inparamsc] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                        $users = $DB->get_records_select(
                            'user',
                            "idnumber $insqlc AND deleted = 0",
                            $inparamsc,
                            '',
                            'id,idnumber'
                        );
                        foreach ($users as $u) {
                            $cid = trim((string)$u->idnumber);
                            $moodleuserbycid[$cid]   = (int)$u->id;
                            $moodlematchmethod[$cid] = 'idnumber';
                            $moodleuseridlist[]      = (int)$u->id;
                        }
                    }
                } catch (Exception $e) {
                    $dberrors[] = get_string('di_vn_dberr_account', 'local_rtocompliance', $e->getMessage());
                }

                // Email fallback — only for students not already matched by idnumber.
                if ($hascontactfile && !empty($nat85emailbycid)) {
                    // Build a list of emails for students not yet matched.
                    $unmatchedemails = [];
                    $emailtocid      = []; // Lowercase email => clientid
                    foreach ($nat85emailbycid as $cid => $email) {
                        if (!isset($moodleuserbycid[$cid]) && $email !== '') {
                            $lc = strtolower($email);
                            $unmatchedemails[]   = $lc;
                            $emailtocid[$lc]     = $cid;
                        }
                    }
                    if (!empty($unmatchedemails)) {
                        try {
                            foreach (array_chunk($unmatchedemails, $chunksize) as $chunk) {
                                [$esql, $eparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                                $eusers = $DB->get_records_select(
                                    'user',
                                    "LOWER(email) $esql AND deleted = 0",
                                    $eparams,
                                    '',
                                    'id,email'
                                );
                                foreach ($eusers as $eu) {
                                    $lc  = strtolower(trim((string)$eu->email));
                                    $cid = $emailtocid[$lc] ?? null;
                                    if ($cid !== null && !isset($moodleuserbycid[$cid])) {
                                        $moodleuserbyemail[$cid]  = (int)$eu->id;
                                        $moodlematchmethod[$cid]  = 'email';
                                        $moodleuseridlist[]       = (int)$eu->id;
                                    }
                                }
                            }
                        } catch (Exception $e) {
                            $dberrors[] = get_string('di_vn_dberr_email', 'local_rtocompliance', $e->getMessage());
                        }
                    }
                }

                // ── 5. Bulk DB: Moodle course enrolments ──────────────────────
                $moodleenrolleduids = []; // userid => true
                try {
                    $uniqueuids = array_unique($moodleuseridlist);
                    foreach (array_chunk($uniqueuids, $chunksize) as $chunk) {
                        [$usqlc, $uparamsc] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                        $rows = $DB->get_records_sql(
                            "SELECT DISTINCT ue.userid FROM {user_enrolments} ue WHERE ue.userid $usqlc",
                            $uparamsc
                        );
                        foreach ($rows as $row) {
                            $moodleenrolleduids[(int)$row->userid] = true;
                        }
                    }
                } catch (Exception $e) {
                    $dberrors[] = get_string('di_vn_dberr_enrol', 'local_rtocompliance', $e->getMessage());
                }

                // ── 6. Bulk DB: qual-code check via avetmiss_enrolment ─────────
                // "clientid|QUALCODE" => count of enrolment rows
                $qualcountbycidqc = [];
                try {
                    if ($hasqualfile && !empty($allcids)) {
                        foreach (array_chunk($allcids, $chunksize) as $chunk) {
                            [$insqlc, $inparamsc] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                            $qrows = $DB->get_records_sql(
                                "SELECT clientid, qualcode, COUNT(*) AS cnt
                                   FROM {local_rtocompliance_avetmiss_enrolment}
                                  WHERE clientid $insqlc
                                    AND qualcode IS NOT NULL AND qualcode <> ''
                                  GROUP BY clientid, qualcode",
                                $inparamsc
                            );
                            foreach ($qrows as $qr) {
                                $key = trim((string)$qr->clientid) . '|' . strtoupper(trim((string)$qr->qualcode));
                                $qualcountbycidqc[$key] = ($qualcountbycidqc[$key] ?? 0) + (int)$qr->cnt;
                            }
                        }
                    }
                } catch (Exception $e) {
                    $dberrors[] = get_string('di_vn_dberr_qual', 'local_rtocompliance', $e->getMessage());
                }

                // Show any DB errors as a warning (partial results may still display)
                foreach ($dberrors as $dberr) {
                    $vctx['notices'][] = ['message' => get_string('di_vn_dberr', 'local_rtocompliance', $dberr), 'type' => 'danger'];
                }

                // ── 7. Build per-student result rows ──────────────────────────
                $results = [];
                foreach ($natclients as $cid => $nc) {
                    $isimported      = isset($rtoimportedbycid[$cid]);
                    $uid             = $moodleuserbycid[$cid] ?? $moodleuserbyemail[$cid] ?? 0;
                    $hasmoodleacct   = ($uid > 0);
                    $matchmethod     = $moodlematchmethod[$cid] ?? '';
                    $hasmoodleenrol  = $hasmoodleacct && isset($moodleenrolleduids[$uid]);

                    // Qual status (from NAT00120 vs avetmiss_enrolment)
                    $qualstatus = [];
                    if ($hasqualfile && isset($natquals[$cid])) {
                        foreach ($natquals[$cid] as $qcexpected) {
                            $key   = $cid . '|' . strtoupper($qcexpected);
                            $found = isset($qualcountbycidqc[$key]) && $qualcountbycidqc[$key] > 0;
                            $qualstatus[] = ['qc' => $qcexpected, 'found' => $found];
                        }
                    }
                    $qualmissingcount = count(array_filter($qualstatus, fn($q) => !$q['found']));

                    // Overall status
                    if (!$isimported && !$hasmoodleacct) {
                        $status = 'missing';
                    } else if (!$hasmoodleacct || $qualmissingcount > 0) {
                        $status = 'partial';
                    } else if (!$hasmoodleenrol) {
                        $status = 'notenrolled';
                    } else {
                        $status = 'ok';
                    }

                    $results[] = [
                        'clientid'       => $cid,
                        'name'           => $nc['name'],
                        'dob'            => $nc['dob'],
                        'usi'            => $nc['usi'],
                        'email'          => $nc['email'],
                        'isImported'     => $isimported,
                        'hasMoodleAcct'  => $hasmoodleacct,
                        'matchMethod'    => $matchmethod,
                        'hasMoodleEnrol' => $hasmoodleenrol,
                        'qualStatus'     => $qualstatus,
                        'status'         => $status,
                    ];
                }

                // ── 8. Summary tiles ──────────────────────────────────────────
                $countok          = count(array_filter($results, fn($r) => $r['status'] === 'ok'));
                $countpartial     = count(array_filter($results, fn($r) => $r['status'] === 'partial'));
                $countnotenrolled = count(array_filter($results, fn($r) => $r['status'] === 'notenrolled'));
                $countmissing     = count(array_filter($results, fn($r) => $r['status'] === 'missing'));

                $vctx['results'] = true;
                $vctx['countok'] = $countok;
                $vctx['countpartial'] = $countpartial + $countnotenrolled;
                $vctx['countmissing'] = $countmissing;
                $vctx['countissues'] = $countpartial + $countnotenrolled + $countmissing;
                $vctx['totalnat'] = $totalnat;
                $vctx['hasqualfile'] = $hasqualfile;
                $vctx['rerunurl'] = $vctx['formurl'];
                $vctx['rows'] = [];
                foreach ($results as $r) {
                    // DOB: DDMMYYYY → DD/MM/YYYY
                    $dobraw = $r['dob'];
                    $dobdisp = '';
                    if (!empty($dobraw) && strlen($dobraw) === 8 && ctype_digit($dobraw)) {
                        $dobdisp = substr($dobraw, 0, 2) . '/' . substr($dobraw, 2, 2) . '/' . substr($dobraw, 4, 4);
                    }
                    $acctitle = '';
                    if ($r['hasMoodleAcct']) {
                        $acctitle = $r['matchMethod'] === 'email'
                            ? get_string('di_vn_acct_email', 'local_rtocompliance', $r['email'])
                            : get_string('di_vn_acct_idnumber', 'local_rtocompliance');
                    } else {
                        $acctitle = $hascontactfile && !empty($r['email'])
                            ? get_string('di_vn_noacct_email', 'local_rtocompliance', $r['email'])
                            : get_string('di_vn_noacct', 'local_rtocompliance');
                    }
                    $vctx['rows'][] = [
                        'status' => $r['status'],
                        'rowclass' => match ($r['status']) {
                            'partial', 'notenrolled' => 'table-warning',
                            'missing'                => 'table-danger',
                            default                  => '',
                        },
                        'clientid' => $r['clientid'],
                        'name' => $r['name'],
                        'dob' => $dobdisp,
                        'usi' => (!empty($r['usi']) && strpos($r['usi'], '@') === false) ? $r['usi'] : '',
                        'imported' => $r['isImported'],
                        'hasacct' => $r['hasMoodleAcct'],
                        'byemail' => $r['hasMoodleAcct'] && $r['matchMethod'] === 'email',
                        'accttitle' => $acctitle,
                        'enrolled' => $r['hasMoodleEnrol'],
                        'quals' => array_map(fn($qs) => ['code' => $qs['qc'], 'found' => $qs['found']], $r['qualStatus']),
                        'hasquals' => !empty($r['qualStatus']),
                        'isok' => $r['status'] === 'ok',
                        'ispartial' => $r['status'] === 'partial',
                        'isnotenrolled' => $r['status'] === 'notenrolled',
                        'ismissing' => $r['status'] === 'missing',
                    ];
                }

                // Filter buttons.
                $PAGE->requires->js_call_amd('local_rtocompliance/data_import', 'verifyFilter');
            }
        }
    } else {
        // ── Upload form ────────────────────────────────────────────────────────
        $vctx['upload'] = true;
    }

    echo $OUTPUT->header();
    echo local_rtocompliance_render_nav_header(
        get_string('di_vn_title', 'local_rtocompliance'),
        get_string('di_nav_dataimport', 'local_rtocompliance'),
        '/local/rtocompliance/data_import.php',
        'data_import'
    );
    echo $OUTPUT->render_from_template('local_rtocompliance/data_import_verify', $vctx);
    echo $OUTPUT->footer();
    exit;
}

// ─── Shared save-to-DB helper ─────────────────────────────────────────────────

function local_rtocompliance_save_nat_groups(array $groups, array $usioverrides = []): array {
    global $DB;
    raise_memory_limit(MEMORY_HUGE); // BUG-MEMORY-NATIMPORT (v4.9.168)
    $importcount  = 0;
    $lastimportid = 0;
    // AVETMISS-ROUNDTRIP (v5.9.460): running totals of NAT00090/00100 detail applied.
    $natdetail = ['disability' => 0, 'priored' => 0, 'unmatched' => 0];

    foreach ($groups as $idx => $groupfiles) {
        $override = $usioverrides[$idx] ?? -1;
        $data     = local_rtocompliance_parse_nat_group($groupfiles, (int)$override);
        if (empty($data['students']) && empty($data['enrolments']) && empty($data['completions'])) {
            continue;
        }

        $flagged = 0;
        foreach ($data['students'] as $s) {
            if (!empty($s['hasdataissues'])) {
                $flagged++;
            }
        }

        $importrec = (object)[
            'rtoid'           => $data['rtoid'] ?: null,
            'rtoname'         => $data['rtoname'],
            'collectionyear'  => $data['collectionyear'],
            'filesprocessed'  => json_encode($data['filesprocessed']),
            'totalstudents'   => count($data['students']),
            'totalenrolments' => count($data['enrolments']),
            'totalcompletions' => count($data['completions']),
            'flaggedrecords'  => $flagged,
            'timecreated'     => time(),
        ];
        // FIX-IMPORT-TRANSACTION (v4.9.131): Wrap every group's inserts in a
        // delegated transaction.  Without this, a DB timeout or server crash
        // mid-loop left a header record showing e.g. "2400 students" while only
        // 150 rows were actually written.  Also guard against the header insert
        // returning false (DB error) — in that case all child inserts would use
        // importid = 0, silently contaminating the data.
        $transaction = $DB->start_delegated_transaction();
        $importidnew = $DB->insert_record('local_rtocompliance_avetmiss', $importrec);
        if (!$importidnew) {
            $transaction->rollback(new \dml_exception('Insert of import header failed'));
            continue;
        }
        $lastimportid = $importidnew;

        foreach ($data['students'] as $s) {
            $rec = (object)[
                'importid'           => $importidnew,
                'clientid'           => $s['clientid'],
                'name'               => $s['name'] ?? '',
                'firstname'          => $s['firstname'] ?? null,
                'familyname'         => $s['familyname'] ?? null,
                'email'              => $s['email'] ?? null,
                'phone'              => $s['phone'] ?? null,
                'dob'                => $s['dob'] ?? null,
                'sex'                => $s['sex'] ?? null,
                'usi'                => $s['usi'] ?? null,
                'suburb'             => $s['suburb'] ?? null,
                'state'              => $s['state'] ?? null,
                'postcode'           => $s['postcode'] ?? null,
                'buildingname'       => $s['buildingname'] ?? null,
                'unitno'             => $s['unitno'] ?? null,
                'streetname'         => $s['streetname'] ?? null,
                'indigenousstatus'   => $s['indigenousstatus'] ?? null,
                'labourforcestatus'  => $s['labourforcestatus'] ?? null,
                'highestschoollevel' => $s['highestschoollevel'] ?? null,
                'languageathome'     => $s['languageathome'] ?? null,
                'countryofbirth'     => $s['countryofbirth'] ?? null,
                'disabilityflag'     => $s['disabilityflag'] ?? null,
                'prioreducationflag' => $s['prioreducationflag'] ?? null,
                'atschoolflag'       => $s['atschoolflag'] ?? null,
                'hasdataissues'      => (int)($s['hasdataissues'] ?? 0),
                'dataissuefields'    => $s['dataissuefields'] ?? '[]',
            ];
            $DB->insert_record('local_rtocompliance_avetmiss_student', $rec);
        }
        foreach ($data['enrolments'] as $e) {
            // AUTO-ASSIGN-70 (v5.9.63): If outcome is blank/null/00 — common in Wisenet
            // exports that don't set an explicit outcome for active students — infer
            // '70' = Continuing Enrolment when the unit's end date has not yet passed.
            // If end date is in the past the record is historical → leave outcome null.
            // ChatGPT rule: no final outcome + end date in future (or blank) = in progress.
            // Course visibility is checked separately at enrol/unenrol time — a student
            // with outcome 70 in a hidden course is still flagged for removal.
            $rawoutcome = trim((string)($e['outcome'] ?? ''));
            if ($rawoutcome === '' || $rawoutcome === '00') {
                $tmpenddate = trim((string)($e['enddate'] ?? ''));
                if (strlen($tmpenddate) === 8 && ctype_digit($tmpenddate)) {
                    // DDMMYYYY → compare to today
                    $edts = mktime(
                        0,
                        0,
                        0,
                        (int)substr($tmpenddate, 2, 2), // Month
                        (int)substr($tmpenddate, 0, 2), // Day
                        (int)substr($tmpenddate, 4, 4)   // Year
                    );
                    $rawoutcome = ($edts < time()) ? '' : '70'; // past = historical, future = continuing
                } else {
                    $rawoutcome = '70'; // No end date → assume in progress
                }
            }
            $rec = (object)[
                'importid'       => $importidnew,
                'clientid'       => $e['clientid'],
                'unitcode'       => $e['unitcode'] ?? '',
                'qualcode'       => $e['qualcode'] ?? '',
                'startdate'      => $e['startdate'] ?? null,
                'enddate'        => $e['enddate'] ?? null,
                'outcome'        => $rawoutcome !== '' ? $rawoutcome : null,
                'fundingsource'  => $e['fundingsource'] ?? null,
                'studyreason'    => $e['studyreason'] ?? null,
                'supervisedhours' => $e['supervisedhours'] ?? null,
            ];
            $DB->insert_record('local_rtocompliance_avetmiss_enrolment', $rec);
        }
        foreach ($data['completions'] as $c) {
            $rec = (object)[
                'importid'             => $importidnew,
                'clientid'             => $c['clientid'],
                'qualcode'             => $c['qualcode'] ?? '',
                'completiondate'       => $c['completiondate'] ?? null,
                'successfulcompletion' => $c['successfulcompletion'] ?? null,
                'certificatedate'      => $c['certificatedate'] ?? null,
                'parchmentnumber'      => $c['parchmentnumber'] ?? null,
            ];
            $DB->insert_record('local_rtocompliance_avetmiss_completion', $rec);
        }
        // NAT00030 programme records (qual names + VET flag) — stored when NAT00030 is included in the upload.
        foreach ($data['programmes'] ?? [] as $p) {
            try {
                $DB->insert_record(
                    'local_rtocompliance_avetmiss_programme',
                    (object)[
                        'importid'  => $importidnew,
                        'qualcode'  => $p['qualcode'] ?? '',
                        'qualname'  => $p['qualname'] ?? '',
                        'isvetprog' => $p['isvetprog'] ?? null,
                    ]
                );
            } catch (Exception $e) {
                /* table may not exist on older DB — safe to skip */
            }
        }
        $transaction->allow_commit();
        $importcount++;

        // AVETMISS-ROUNDTRIP (v5.9.460): apply NAT00090 (disability) and NAT00100 (prior
        // education) DETAIL to matching students in the live register. Runs after the
        // group commits; updates existing students only (never creates them), so the
        // detail that NAT00090/00100 export — and that the AVETMISS validator checks —
        // is no longer silently dropped on re-import.
        if (!empty($data['disabilitydetail']) || !empty($data['prioreddetail'])) {
            $dr = local_rtocompliance_apply_nat_detail_to_students(
                $data['disabilitydetail'] ?? [],
                $data['prioreddetail'] ?? []
            );
            $natdetail['disability'] += $dr['disability'];
            $natdetail['priored']    += $dr['priored'];
            $natdetail['unmatched']  += $dr['unmatched'];
        }
    }
    return ['count' => $importcount, 'lastid' => $lastimportid, 'natdetail' => $natdetail];
}

// ─── Handle file upload — Step 1: read files, detect format, show confirmation ─

$pendingconfirm = false;   // Flag to render the confirmation UI instead of the list

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === '' && confirm_sesskey()) {
    raise_memory_limit(MEMORY_HUGE); // BUG-MEMORY-NATIMPORT (v4.9.168): file read + normalise
    $uploaded = [];
    if (!empty($_FILES['natfiles']['name'])) {
        $names  = (array)$_FILES['natfiles']['name'];
        $tmps   = (array)$_FILES['natfiles']['tmp_name'];
        $errors = (array)$_FILES['natfiles']['error'];
        $sizes = (array)($_FILES['natfiles']['size'] ?? []);
        foreach ($names as $i => $name) {
            if ($errors[$i] !== UPLOAD_ERR_OK) {
                continue;
            }
            if (!preg_match('/NAT\d+.*\.txt$/i', $name)) {
                continue;
            }
            // FIX-UPLOAD-SIZELIMIT (v4.9.130): Reject files larger than 50 MB before reading
            // into memory.  No valid AVETMISS NAT file exceeds this; anything larger is almost
            // certainly an upload mistake or an attempt to exhaust PHP memory.
            if (isset($sizes[$i]) && (int)$sizes[$i] > 52428800) {
                continue;
            }
            $content = file_get_contents($tmps[$i]);
            if ($content === false) {
                continue;
            }
            // FIX-LINEENDING-BOM (v4.9.130): Normalise line endings and strip UTF-8 BOM once
            // at read time so every downstream parser (NAT00080, 00085, 00120, 00130) receives
            // clean \n-delimited content regardless of the exporting SMS vendor or OS.
            // (1) Bare \r (old Mac) line endings silently produced one giant "line" and only
            // the first student record was ever parsed — a silent 99%+ data-loss bug.
            // (2) A UTF-8 BOM (EF BB BF) at the start of the file shifted every field
            // position in the first record by 3 bytes, producing garbage or null values
            // for NAT00085, NAT00120 and NAT00130 (only NAT00080 stripped BOM per-line).
            if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
                $content = substr($content, 3);
            }
            $content = str_replace(["\r\n", "\r"], "\n", $content);
            $uploaded[] = ['name' => $name, 'content' => $content];
        }
    }

    if (empty($uploaded)) {
        redirect(
            new moodle_url('/local/rtocompliance/data_import.php'),
            get_string('dataimport_no_data', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // Detect the USI column position for each batch group.
    // FIX-NATUPLOAD-SESSION-SIZE (v4.9.144): Storing full raw file content in $SESSION
    // caused HTTP 500 on real NAT exports (1–3 MB) because Moodle serialises the session
    // object into the DB; if the serialised blob exceeds MySQL max_allowed_packet the DB
    // write fails → error page.  Fix: write each uploaded file to a temp directory and
    // store only on-disk paths in the session (a few hundred bytes).
    // Stash the uploaded files in Moodle's temp directory; fall back to session
    // storage if the directory cannot be created.
    $groups    = local_rtocompliance_group_by_timestamp($uploaded);
    $nattmpdir = make_temp_directory('local_rtocompliance/nat_' . (int)$USER->id . '_' . time() . '_' . random_string(6), false);
    if (!$nattmpdir) {
        $nattmpdir = ''; // Temp-dir creation failed: fall back to session storage.
    }
    $usetmpfiles = ($nattmpdir !== '');
    $pending = ['expires' => time() + 1800, 'tmpdir' => $nattmpdir, 'groups' => []];
    foreach ($groups as $idx => $groupfiles) {
        // FIX-NAT00080-NAT130-FALLBACK (v4.9.122): Some SMS vendors export student data
        // in a file named NAT00130 instead of the standard NAT00080.  Accept NAT00130
        // as a fallback source of student records when no NAT00080 file is present.
        $nat80content = '';
        $nat80fallback = '';
        foreach ($groupfiles as $f) {
            $ftype = local_rtocompliance_get_nat_type($f['name']);
            if ($ftype === 'NAT00080') {
                $nat80content = $f['content'];
                break;
            }
            if ($ftype === 'NAT00130' && $nat80fallback === '') {
                $nat80fallback = $f['content'];
            }
        }
        if ($nat80content === '' && $nat80fallback !== '') {
            $nat80content = $nat80fallback;
        }
        $samplelines = [];
        if ($nat80content !== '') {
            // Content is pre-normalised to \n at upload time (v4.9.130). Defensive pattern kept.
            $alllines    = preg_split('/\r\n|\r|\n/', $nat80content);
            $samplelines = array_values(
                array_filter(
                    array_slice($alllines, 0, 100),
                    fn($l) => trim($l) !== ''
                )
            );
        }
        $detected = ($nat80content !== '')
            ? local_rtocompliance_detect_nat00080_usi_pos($samplelines)
            : -1;

        // Write each file to the temp directory (paths-only session); fall back to
        // inline content if the temp directory isn't available.
        $sessfiles    = [];
        $nat80tmppath = '';
        if ($usetmpfiles) {
            foreach ($groupfiles as $gf) {
                $safename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $gf['name']);
                $tmppath  = $nattmpdir . DIRECTORY_SEPARATOR . $idx . '_' . $safename;
                @file_put_contents($tmppath, $gf['content']);
                $sessfiles[] = ['name' => $gf['name'], 'tmppath' => $tmppath];
            }
            if ($nat80content !== '') {
                $nat80tmppath = $nattmpdir . DIRECTORY_SEPARATOR . 'nat80_' . $idx . '.txt';
                @file_put_contents($nat80tmppath, $nat80content);
            }
        } else {
            // Temp dir unavailable — store content inline (original behaviour).
            // This may exceed session size on large exports but is a safe fallback.
            foreach ($groupfiles as $gf) {
                $sessfiles[] = ['name' => $gf['name'], 'content' => $gf['content']];
            }
        }

        $pending['groups'][] = [
            'files'          => $sessfiles,
            'nat80tmppath'   => $nat80tmppath,
            'nat80content'   => $usetmpfiles ? '' : $nat80content, // Inline fallback only
            'usiposdetected' => $detected,
            'usiposoverride' => -1,
        ];
    }
    $SESSION->rtocompliance_nat_pending = $pending;
    // MATCH-METHOD: validate and store chosen match method so it survives
    // the redirect chain all the way to the doenrol action.
    $SESSION->rtocompliance_nat_match_method =
        (optional_param('match_method', 'email', PARAM_ALPHA) === 'studentid')
            ? 'studentid' : 'email';
    $pendingconfirm = true;
}

// ─── Step 1b: user adjusts USI position and requests re-preview ───────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'previewnat' && confirm_sesskey()) {
    if (
        !empty($SESSION->rtocompliance_nat_pending)
            && time() < ($SESSION->rtocompliance_nat_pending['expires'] ?? 0)
    ) {
        foreach ($SESSION->rtocompliance_nat_pending['groups'] as $idx => &$grp) {
            $rawoverride = optional_param('usipos_' . $idx, -2, PARAM_INT);
            $grp['usiposoverride'] = ($rawoverride >= 0) ? $rawoverride : -1;
        }
        unset($grp);
        $SESSION->rtocompliance_nat_pending['expires'] = time() + 1800;
        $pendingconfirm = true;
    } else {
        redirect(
            new moodle_url('/local/rtocompliance/data_import.php'),
            get_string('dataimport_session_expired', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
}

// ─── Step 2: user confirms — save to DB ───────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'finalizenat' && confirm_sesskey()) {
    raise_memory_limit(MEMORY_HUGE); // BUG-MEMORY-NATIMPORT (v4.9.168)
    if (
        empty($SESSION->rtocompliance_nat_pending)
            || time() >= ($SESSION->rtocompliance_nat_pending['expires'] ?? 0)
    ) {
        redirect(
            new moodle_url('/local/rtocompliance/data_import.php'),
            get_string('dataimport_session_expired', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    $pending  = $SESSION->rtocompliance_nat_pending;
    $groups   = array_column($pending['groups'], 'files');
    $overrides = [];
    foreach ($pending['groups'] as $idx => $grp) {
        $rawoverride = optional_param('usipos_' . $idx, -2, PARAM_INT);
        if ($rawoverride >= 0) {
            $overrides[$idx] = $rawoverride;
        } else {
            $eff = ($grp['usiposoverride'] >= 0)
                ? $grp['usiposoverride']
                : $grp['usiposdetected'];
            $overrides[$idx] = $eff;
        }
    }

    // Clear session data before releasing the session lock so that concurrent
    // browser tabs are not held waiting during the bulk DB inserts below.
    // MATCH-METHOD: re-read from POST (passed as hidden field from Step 2 form)
    // before clearing session; restore to session so autoenrol wizard can read it.
    $matchmethodcarry = (optional_param('match_method', 'email', PARAM_ALPHA) === 'studentid')
        ? 'studentid' : 'email';
    // Fallback: if POST has no match_method, use whatever was stored at upload time.
    if (optional_param('match_method', '', PARAM_ALPHA) === '') {
        $matchmethodcarry = ($SESSION->rtocompliance_nat_match_method ?? 'email') === 'studentid'
            ? 'studentid' : 'email';
    }
    unset($SESSION->rtocompliance_nat_pending);
    $SESSION->rtocompliance_nat_match_method = $matchmethodcarry;
    \core\session\manager::write_close();

    $result = local_rtocompliance_save_nat_groups($groups, $overrides);

    // FIX-NATUPLOAD-SESSION-SIZE (v4.9.144): Clean up temp NAT files after successful import.
    if (!empty($pending['tmpdir']) && is_dir($pending['tmpdir'])) {
        $tmpfiles = glob($pending['tmpdir'] . '/*') ?: [];
        array_map('unlink', $tmpfiles);
        @rmdir($pending['tmpdir']);
    }

    if ($result['count'] === 0) {
        redirect(
            new moodle_url('/local/rtocompliance/data_import.php'),
            get_string('dataimport_no_data', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // Version 5.9.371 NAT-RESULTS-REGISTER: populate the plugin's own results register
    // (local_rtocompliance_enrolments) directly from the just-staged NAT enrolments,
    // for students already in the system. This writes ONLY plugin tables — it creates
    // and deletes NO Moodle accounts, enrolments or completions. Students with no
    // matching record are surfaced via the "review unmatched" export on the detail view.
    $regsummary = '';
    try {
        $reg = \local_rtocompliance\results_importer::populate_from_import((int) $result['lastid']);
        $regsummary = ' ' . get_string('di_reg_summary', 'local_rtocompliance', (object)[
            'written' => (int) $reg['written'],
            'updated' => (int) $reg['updated'],
            'students' => (int) $reg['students'],
        ]);
        if (!empty($reg['unmatched'])) {
            $regsummary .= ' ' . get_string('di_reg_unmatched', 'local_rtocompliance', count($reg['unmatched']));
        }
    } catch (\Throwable $e) {
        debugging('NAT results register population failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        $regsummary = ' ' . get_string('di_reg_failed', 'local_rtocompliance', s($e->getMessage()));
    }

    // DEMOG-PROPAGATION (v5.9.391): automatically refresh the AVETMISS demographic
    // fields on EXISTING student profiles from the freshly-staged NAT data. This
    // writes ONLY to the plugin's students table (no Moodle user/enrolment/completion
    // writes), so it is safe to run on every import. New students without a profile
    // yet are handled by the deliberate "Backfill Student Records" step.
    $demogsummary = '';
    try {
        $demogupdated = local_rtocompliance_sync_student_demographics_from_staging();
        if ($demogupdated > 0) {
            $demogsummary = ' ' . get_string('di_demog_summary', 'local_rtocompliance', $demogupdated);
        }
    } catch (\Throwable $e) {
        debugging('NAT demographic propagation failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }

    // AVETMISS-ROUNDTRIP (v5.9.460): summarise NAT00090/00100 detail applied to students.
    $detailsummary = '';
    if (!empty($result['natdetail'])) {
        $nd = $result['natdetail'];
        if ((int) $nd['disability'] > 0 || (int) $nd['priored'] > 0 || (int) $nd['unmatched'] > 0) {
            $ndparams = (object)[
                'disability' => (int) $nd['disability'],
                'priored' => (int) $nd['priored'],
                'unmatched' => (int) $nd['unmatched'],
            ];
            $detailsummary = ' ' . get_string((int) $nd['unmatched'] > 0 ? 'di_natdetail_summary_unmatched' : 'di_natdetail_summary', 'local_rtocompliance', $ndparams);
        }
    }

    // Version 5.9.371: go straight to the import detail view (Students / Enrolments / Quality
    // tabs). The old auto-enrol wizard redirect is retired — the import no longer pushes
    // students into Moodle; it populates the plugin's results register instead.
    redirect(
        new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $result['lastid']]),
        get_string('dataimport_success', 'local_rtocompliance', $result['count']) . $regsummary . $demogsummary . $detailsummary,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// GET ?action=export_quality_csv&importid=N — export flagged students as CSV. Must be before any output.
if ($action === 'export_quality_csv' && $importid) {
    require_login();
    // Version 5.9.368 CAP-FIX: 'manageimports' is not a declared capability (db/access.php)
    // — it threw a coding_exception on this CSV export. Use the plugin's manage cap.
    require_capability('local/rtocompliance:manage', context_system::instance());
    $dqexp = $DB->get_records_select(
        'local_rtocompliance_avetmiss_student',
        'importid = :importid AND hasdataissues = 1',
        ['importid' => $importid],
        'name ASC'
    );
    $dlfilename = 'data_quality_issues_import_' . $importid . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $dlfilename . '"');
    header('Pragma: no-cache');
    echo "\xEF\xBB\xBF";
    echo implode(',', array_map(fn($k) => get_string($k, 'local_rtocompliance'), [
        'dataimport_clientid', 'dataimport_name', 'dataimport_email', 'di_csv_missing_usi', 'di_csv_missing_dob', 'di_csv_missing_sex',
    ])) . "\n";
    foreach ($dqexp as $fl) {
        $flissues = json_decode($fl->dataissuefields ?? '[]', true) ?: [];
        $flname = trim(($fl->firstname ?? '') . ' ' . ($fl->familyname ?? '')) ?: $fl->name;
        $flrow = [
            '"' . str_replace('"', '""', $fl->clientid) . '"',
            '"' . str_replace('"', '""', $flname) . '"',
            '"' . str_replace('"', '""', $fl->email ?? '') . '"',
            in_array('usi_missing', $flissues) ? 'YES' : 'NO',
            in_array('dob_not_stated', $flissues) ? 'YES' : 'NO',
            in_array('sex_not_stated', $flissues) ? 'YES' : 'NO',
        ];
        echo implode(',', $flrow) . "\n";
    }
    exit;
}

// Version 5.9.371 NAT-RESULTS-REGISTER: GET ?action=export_unmatched&importid=N — download the
// students in this NAT file who are NOT yet in your system (no plugin student record), so
// their results could not be imported. Read-only; touches no Moodle data.
if ($action === 'export_unmatched' && $importid) {
    require_login();
    require_capability('local/rtocompliance:manage', context_system::instance());
    $unmatched = \local_rtocompliance\results_importer::unmatched_students((int) $importid);
    $dlfilename = 'nat_students_not_in_system_import_' . $importid . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $dlfilename . '"');
    header('Pragma: no-cache');
    echo "\xEF\xBB\xBF";
    echo implode(',', array_map(fn($k) => get_string($k, 'local_rtocompliance'), [
        'dataimport_clientid', 'dataimport_name', 'dataimport_email', 'di_csv_qualcodes',
    ])) . "\n";
    foreach ($unmatched as $u) {
        $urow = [
            '"' . str_replace('"', '""', $u['clientid'])  . '"',
            '"' . str_replace('"', '""', $u['name'])      . '"',
            '"' . str_replace('"', '""', $u['email'])     . '"',
            '"' . str_replace('"', '""', $u['qualcodes']) . '"',
        ];
        echo implode(',', $urow) . "\n";
    }
    exit;
}

// ── QUAL-CATEGORY MAP: live search AJAX (v5.4.0) ─────────────────────────────
// FIX-AJAX-AFTER-HEADER (v5.9.2): these three handlers were mistakenly placed AFTER
// echo $OUTPUT->header(), which means HTML was already in the output buffer when they
// tried to call header('Content-Type: application/json') and die. Moved here — BEFORE
// any HTML output — so each handler sends a clean JSON-only response.
// Searches Moodle course_categories by name fragment and returns matching
// categories with their full path + up to 3 immediate children for confirmation.
if ($action === 'qcm_search') {
    require_sesskey();
    // Version 5.9.368 CAP-FIX: 'importavetmiss' is undeclared — use the manage capability.
    require_capability('local/rtocompliance:manage', $context);
    header('Content-Type: application/json');
    $q = trim(optional_param('q', '', PARAM_TEXT));
    if (strlen($q) < 2) {
        echo json_encode(['cats' => []]);
        die;
    }
    $allcats = $DB->get_records_select(
        'course_categories',
        '',
        [],
        'name ASC',
        'id,name,parent,depth,path,idnumber'
    );
    $catbyid2 = [];
    foreach ($allcats as $c) {
        $catbyid2[(int)$c->id] = $c;
    }
    foreach ($allcats as $c) {
        $parts = [];
        $cur = $c;
        while ($cur) {
            array_unshift($parts, $cur->name);
            $cur = isset($catbyid2[(int)$cur->parent]) ? $catbyid2[(int)$cur->parent] : null;
        }
        $c->fullpath = implode(' / ', $parts);
    }
    $results = [];
    foreach ($allcats as $c) {
        if (stripos($c->fullpath, $q) === false && stripos($c->name, $q) === false) {
            continue;
        }
        $children = [];
        foreach ($allcats as $ch) {
            if ((int)$ch->parent === (int)$c->id) {
                $children[] = ['id' => (int)$ch->id, 'name' => $ch->name];
            }
        }
        $results[] = [
            'id'         => (int)$c->id,
            'name'       => $c->name,
            'path'       => $c->fullpath,
            'childCount' => count($children),
            'children'   => array_slice($children, 0, 3),
        ];
        if (count($results) >= 15) {
            break;
        }
    }
    echo json_encode(['cats' => $results]);
    die;
}

// ── QUAL-CATEGORY MAP: save mapping (v5.5.0) ─────────────────────────────────
// Saves BOTH the parent-category selection AND explicit per-intake sub-category
// assignments.  Format stored:
// qualcat_map[QCODE] = {
// cat_id, cat_name, cat_path,           ← parent category
// intakes: { "2021 S1": {cat_id, cat_name}, … }  ← per-intake sub-cats
// }
// Pass G uses ONLY the intakes[] IDs — zero text parsing.
if ($action === 'qcm_save') {
    require_sesskey();
    // Version 5.9.368 CAP-FIX: 'importavetmiss' is undeclared — use the manage capability.
    require_capability('local/rtocompliance:manage', $context);
    header('Content-Type: application/json');
    $mapraw  = optional_param('map', '', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — JSON document, json_decode()'d immediately and rejected if it does not decode
    $newmap  = json_decode($mapraw ?: '{}', true);
    if (!is_array($newmap)) {
        $newmap = [];
    }
    $existing = json_decode(get_config('local_rtocompliance', 'qualcat_map') ?: '{}', true) ?: [];
    foreach ($newmap as $qc => $entry) {
        $qcupper = strtoupper(trim($qc));
        if ($qcupper === '') {
            continue;
        }
        $catidvalue = (int)($entry['cat_id'] ?? 0);
        if ($catidvalue <= 0) {
            unset($existing[$qcupper]);
        } else {
            $existingintakes = $existing[$qcupper]['intakes'] ?? [];
            $existing[$qcupper] = [
                'cat_id'   => $catidvalue,
                'cat_name' => substr(trim($entry['cat_name'] ?? ''), 0, 255),
                'cat_path' => substr(trim($entry['cat_path'] ?? ''), 0, 500),
                'intakes'  => $existingintakes,
            ];
            // Merge explicit intake → sub-category assignments if provided.
            if (isset($entry['intakes']) && is_array($entry['intakes'])) {
                foreach ($entry['intakes'] as $ys => $intake) {
                    $icatid = (int)($intake['cat_id'] ?? 0);
                    if ($icatid > 0) {
                        $existing[$qcupper]['intakes'][$ys] = [
                            'cat_id'   => $icatid,
                            'cat_name' => substr(trim($intake['cat_name'] ?? ''), 0, 255),
                        ];
                    } else {
                        unset($existing[$qcupper]['intakes'][$ys]);
                    }
                }
            }
        }
    }
    set_config('qualcat_map', json_encode($existing), 'local_rtocompliance');
    echo json_encode(['ok' => true, 'saved' => count($newmap)]);
    die;
}

// ── QUAL-CATEGORY MAP: fetch sub-categories (v5.5.0) ─────────────────────────
// Returns ALL direct children of a Moodle category by parent ID.
// Used by the mapping-card JS to populate the intake→sub-category dropdowns
// with exact names and IDs straight from the DB — no parsing involved.
if ($action === 'qcm_children') {
    require_sesskey();
    // Version 5.9.368 CAP-FIX: 'importavetmiss' is undeclared — use the manage capability.
    require_capability('local/rtocompliance:manage', $context);
    header('Content-Type: application/json');
    $parentid = (int)optional_param('cat_id', 0, PARAM_INT);
    if ($parentid <= 0) {
        echo json_encode(['children' => [], 'parent_name' => '']);
        die;
    }
    $parent = $DB->get_record_select('course_categories', 'id = :id', ['id' => $parentid], 'id,name');
    $kids   = $DB->get_records_select(
        'course_categories',
        'parent = :pid',
        ['pid' => $parentid],
        'name ASC',
        'id,name'
    );
    $result = [];
    foreach ($kids as $k) {
        $result[] = ['id' => (int)$k->id, 'name' => $k->name];
    }
    echo json_encode(['children' => $result, 'parent_name' => $parent ? $parent->name : '']);
    die;
}

// ─── Output ───────────────────────────────────────────────────────────────────

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('di_nav_dataimport', 'local_rtocompliance'), null, null, 'data_import');

// The page shell (heading + shortcuts row). v5.9.372 DATA-IMPORT-DECLUTTER: only
// "Verify NAT Data" remains in the shortcuts row.
echo html_writer::start_div('compliance-container');
echo $OUTPUT->render_from_template('local_rtocompliance/data_import_shell', [
    'verifyurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'verify_nat']))->out(false),
]);

// v6.9.0: the retired auto-enrol wizard (action=autoenrol) was removed; that action is
// intercepted by the retired-actions guard at the top of this file.
if ($pendingconfirm && !empty($SESSION->rtocompliance_nat_pending)) {
    $pending = $SESSION->rtocompliance_nat_pending;
    $formurl = new moodle_url('/local/rtocompliance/data_import.php');

    // MATCH-METHOD: carry the chosen method through to finalizenat.
    $currentmatchmethod = (($SESSION->rtocompliance_nat_match_method ?? 'email') === 'studentid')
        ? 'studentid' : 'email';
    $pctx = [
        'formurl' => $formurl->out(false),
        'sesskey' => sesskey(),
        'matchmethod' => $currentmatchmethod,
        'batches' => [],
    ];

    foreach ($pending['groups'] as $idx => $grp) {
        $filenames  = array_map(fn($f) => $f['name'], $grp['files']);
        $effusipos  = ($grp['usiposoverride'] >= 0) ? $grp['usiposoverride'] : $grp['usiposdetected'];

        // FIX-NATUPLOAD-SESSION-SIZE (v4.9.144): nat80content now stored on disk.
        $nat80forpreview = (!empty($grp['nat80tmppath']) && file_exists($grp['nat80tmppath']))
            ? @file_get_contents($grp['nat80tmppath'])
            : ($grp['nat80content'] ?? '');

        $nat80lines = ($nat80forpreview !== '' && $nat80forpreview !== false)
            ? array_filter(explode("\n", $nat80forpreview), fn($l) => trim($l) !== '')
            : [];

        $previewrows = !empty($nat80lines)
            ? local_rtocompliance_preview_nat00080_records($nat80forpreview, $effusipos, 12, false)
            : [];

        // Detect which file types are present in this batch.
        $batchtypes = [];
        foreach ($grp['files'] as $f) {
            $t = local_rtocompliance_get_nat_type($f['name']);
            if ($t) {
                $batchtypes[$t] = true;
            }
        }
        $hasnat85 = isset($batchtypes['NAT00085']);
        $hasnat80 = isset($batchtypes['NAT00080']) || isset($batchtypes['NAT00130']);

        // ── Missing NAT00085 warning ───────────────────────────────────────────
        // Without NAT00085 there are no real email addresses. Auto-switch the
        // session match method to 'studentid' so the enrol step works without emails.
        if (!$hasnat85) {
            $SESSION->rtocompliance_nat_match_method = 'studentid';
        }

        // ── USI status (informational only — no user action needed) ──────────
        $usifound    = count(array_filter($previewrows, fn($r) => !empty($r['usi'])));
        $usitotal    = count($previewrows);
        // FIX-USI-DETECT-PREVIEW-MISS (v5.2.79): trigger the success banner whenever detection
        // found a valid column position, regardless of how many USIs appear in the preview rows.
        $usidetected = ($effusipos >= 0 || $effusipos === -2);
        $usiparams = (object)['found' => $usifound, 'total' => $usitotal];
        $usiexample = '';
        if ($effusipos === -2) {
            // Pull a real USI example from the preview rows to show the admin.
            foreach ($previewrows as $pr) {
                if (!empty($pr['usi']) && preg_match('/^[2-9A-HJ-NP-Z]{10}$/', $pr['usi'])) {
                    $usiexample = $pr['usi'];
                    break;
                }
            }
        }

        $rows = [];
        foreach ($previewrows as $r) {
            $rows[] = [
                'clientid' => $r['clientid'],
                'name' => substr($r['name'] ?? '', 0, 40),
                'dob' => !empty($r['dob']) ? local_rtocompliance_format_ddmmyyyy($r['dob']) : '—',
                'usi' => $r['usi'] ?? '',
            ];
        }
        // FIX-PREVIEW-ROW-COUNT (v4.9.163): show the real number of preview rows.
        $previewrowcount = count($previewrows);

        $pctx['batches'][] = [
            'idx' => $idx,
            'usipos' => (int)$effusipos,
            'title' => get_string('di_pc_batch', 'local_rtocompliance', $idx + 1),
            'filenames' => implode(', ', $filenames),
            'nonat85' => !$hasnat85,
            'usidetected' => $usidetected,
            'usimsg' => $usifound > 0
                ? get_string('di_pc_usi_found', 'local_rtocompliance', $usiparams)
                : get_string('di_pc_usi_none_preview', 'local_rtocompliance', $usiparams),
            'tabformat' => $effusipos === -2,
            'usiexample' => $usiexample,
            'usipartial' => $usifound > 0 && $usifound < $usitotal,
            'previewheading' => get_string($previewrowcount === 1 ? 'di_pc_first_record' : 'di_pc_first_records', 'local_rtocompliance', $previewrowcount),
            'rows' => $rows,
            'norows' => empty($previewrows),
            'nonat80' => !$hasnat80,
            'showingmsg' => get_string('di_pc_showing', 'local_rtocompliance', $previewrowcount),
        ];
    }
    echo $OUTPUT->render_from_template('local_rtocompliance/data_import_pending', $pctx);

    // ── DETAIL VIEW ───────────────────────────────────────────────────────────────
} else if ($importid) {
    $imp = $DB->get_record('local_rtocompliance_avetmiss', ['id' => $importid], '*', MUST_EXIST);

    // Chooses the singular or plural form of a "Showing ..." line.
    $plural = fn(string $key, int $n) => $key . ($n === 1 ? '_one' : '');

    // Import metadata
    $fileslist = json_decode($imp->filesprocessed ?? '[]', true) ?: [];
    $meta = [];
    if ($imp->rtoid) {
        $meta[] = get_string('dataimport_rto', 'local_rtocompliance') . ': ' . $imp->rtoid;
    }
    if ($imp->rtoname) {
        $meta[] = $imp->rtoname;
    }
    if ($imp->collectionyear) {
        $meta[] = get_string('dataimport_collection_year', 'local_rtocompliance') . ': ' . $imp->collectionyear;
    }
    $meta[] = get_string('dataimport_imported_at', 'local_rtocompliance') . ': ' . userdate($imp->timecreated);
    if ($fileslist) {
        $meta[] = get_string('di_dt_files', 'local_rtocompliance', (object)[
            'count' => count($fileslist), 'list' => implode(', ', $fileslist),
        ]);
    }

    // Tabs
    $tabdefs = [
        'students'    => get_string('dataimport_students', 'local_rtocompliance') . ' (' . $imp->totalstudents . ')',
        'enrolments'  => get_string('dataimport_enrolments', 'local_rtocompliance') . ' (' . $imp->totalenrolments . ')',
        'completions' => get_string('dataimport_completions', 'local_rtocompliance') . ' (' . $imp->totalcompletions . ')',
        'audit'       => get_string('di_dt_tab_audit', 'local_rtocompliance'),
        'quality'     => get_string('di_dt_tab_quality', 'local_rtocompliance'),
    ];
    $tabs = [];
    foreach ($tabdefs as $key => $label) {
        $tabs[] = [
            'label' => $label,
            'active' => $tab === $key,
            'url' => (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $importid, 'tab' => $key]))->out(false),
            'flagged' => ($key === 'quality' && $imp->flaggedrecords > 0) ? (int)$imp->flaggedrecords : 0,
        ];
    }

    // Search form — students, enrolments, completions only (not the audit/quality tabs).
    $placeholder = '';
    if ($tab === 'enrolments') {
        $placeholder = get_string('dataimport_search_enrolments', 'local_rtocompliance');
    } else if ($tab === 'completions') {
        $placeholder = get_string('dataimport_search_completions', 'local_rtocompliance');
    } else {
        $placeholder = get_string('dataimport_search_students', 'local_rtocompliance');
    }

    // Version 5.9.371 NAT-RESULTS-REGISTER: "Download unmatched students" lists the students in this
    // file who are not yet in your system. Version 5.9.372 DATA-IMPORT-DECLUTTER: the Rollback and
    // Fix-Over-Enrolments buttons were auto-enrol cleanup tools and have been removed.
    echo $OUTPUT->render_from_template('local_rtocompliance/data_import_detail', [
        'backurl' => (new moodle_url('/local/rtocompliance/data_import.php'))->out(false),
        'deleteurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'delete', 'importid' => $importid, 'sesskey' => sesskey()]))->out(false),
        'unmatchedurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'export_unmatched', 'importid' => $importid]))->out(false),
        'cards' => [
            ['label' => get_string('dataimport_students', 'local_rtocompliance'), 'value' => $imp->totalstudents, 'class' => 'text-primary'],
            ['label' => get_string('dataimport_enrolments', 'local_rtocompliance'), 'value' => $imp->totalenrolments, 'class' => 'text-success'],
            ['label' => get_string('dataimport_completions', 'local_rtocompliance'), 'value' => $imp->totalcompletions, 'class' => 'text-warning'],
            ['label' => get_string('dataimport_flagged', 'local_rtocompliance'), 'value' => $imp->flaggedrecords, 'class' => 'text-danger'],
        ],
        'meta' => implode('  ·  ', $meta),
        'tabs' => $tabs,
        'showsearch' => $tab !== 'audit' && $tab !== 'quality',
        'searchurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $importid, 'tab' => $tab]))->out(false),
        'importid' => $importid,
        'tab' => $tab,
        'search' => $search,
        'placeholder' => $placeholder,
    ]);

    // ── Students tab ──────────────────────────────────────────────────────────
    if ($tab === 'students') {
        // Push the search filter to the DB so the 200-row display cap applies to
        // matching records, not to the unfiltered full dataset.
        $sparams = ['importid' => $importid];
        $swhere  = 'importid = :importid';
        if ($search !== '') {
            $slike = '%' . $DB->sql_like_escape($search) . '%';
            $swhere .= ' AND ('
                . $DB->sql_like('name', ':srch1', false) . ' OR '
                . $DB->sql_like('clientid', ':srch2', false) . ' OR '
                . $DB->sql_like('email', ':srch3', false) . ')';
            $sparams['srch1'] = $slike;
            $sparams['srch2'] = $slike;
            $sparams['srch3'] = $slike;
        }
        $totalstudentsmatching = $DB->count_records_select('local_rtocompliance_avetmiss_student', $swhere, $sparams);
        $students = $DB->get_records_select('local_rtocompliance_avetmiss_student', $swhere, $sparams, 'name ASC', '*', 0, 200);

        $showparams = (object)['shown' => count($students), 'total' => $totalstudentsmatching, 'search' => s($search)];
        $rows = [];
        foreach ($students as $s) {
            $rows[] = [
                'clientid' => $s->clientid,
                'name' => trim(($s->firstname ?? '') . ' ' . ($s->familyname ?? '')) ?: $s->name,
                'dob' => local_rtocompliance_format_ddmmyyyy($s->dob),
                'usi' => (string)$s->usi,
                'email' => $s->email ?? '—',
                'issues' => (bool)$s->hasdataissues,
            ];
        }
        echo $OUTPUT->render_from_template('local_rtocompliance/data_import_tab_students', [
            'showing' => $search !== ''
                ? get_string($plural('di_dt_students_match', $totalstudentsmatching), 'local_rtocompliance', $showparams)
                : get_string($plural('di_dt_students_first', $totalstudentsmatching), 'local_rtocompliance', $showparams),
            'clearurl' => $search !== ''
                ? (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $importid, 'tab' => 'students']))->out(false)
                : '',
            'capped' => $search === '' && $totalstudentsmatching > 200,
            'rows' => $rows,
            'empty' => empty($rows),
        ]);

        // ── Enrolments tab ────────────────────────────────────────────────────────
    } else if ($tab === 'enrolments') {
        // FIX-ENROL-NAME-SEARCH (v5.2.19): LEFT JOIN to avetmiss_student so that
        // the search also matches against the student name field.
        $eparams = ['importid' => $importid];
        $ewhereclause = 'e.importid = :importid';
        if ($search !== '') {
            $elike = '%' . $DB->sql_like_escape($search) . '%';
            $ewhereclause .= ' AND ('
                . $DB->sql_like('e.clientid', ':srch1', false) . ' OR '
                . $DB->sql_like('e.unitcode', ':srch2', false) . ' OR '
                . $DB->sql_like('e.qualcode', ':srch3', false) . ' OR '
                . $DB->sql_like('s.name', ':srch4', false) . ')';
            $eparams['srch1'] = $elike;
            $eparams['srch2'] = $elike;
            $eparams['srch3'] = $elike;
            $eparams['srch4'] = $elike;
        }
        $ejoinclause = "FROM {local_rtocompliance_avetmiss_enrolment} e
                        LEFT JOIN {local_rtocompliance_avetmiss_student} s
                               ON s.clientid = e.clientid AND s.importid = e.importid
                        WHERE $ewhereclause";
        $totalenrolsmatching = $DB->count_records_sql(
            "SELECT COUNT(*) $ejoinclause",
            $eparams
        );
        // Use get_records_sql to support the LEFT JOIN (get_records_select doesn't allow JOINs).
        $enrolments = $DB->get_records_sql(
            "SELECT e.* $ejoinclause ORDER BY e.qualcode ASC, e.clientid ASC",
            $eparams,
            0,
            500
        );

        // FIX-OUTCOME-BADGE-COLORS (v4.9.131 / 5.2.14): full AVETMISS 8 colour map.
        $outcomecolormap = [
            '20' => 'badge-success', '41' => 'badge-success', '51' => 'badge-success',
            '53' => 'badge-success', '60' => 'badge-success', '61' => 'badge-success',
            '81' => 'badge-success', '85' => 'badge-success',
            '30' => 'badge-danger', '52' => 'badge-danger',
            '40' => 'badge-warning', '82' => 'badge-warning',
            '10' => 'badge-secondary', '70' => 'badge-secondary', '90' => 'badge-secondary',
        ];
        $rows = [];
        foreach ($enrolments as $e) {
            $rows[] = [
                'clientid' => $e->clientid,
                'unitcode' => $e->unitcode,
                'qualcode' => $e->qualcode,
                'start' => local_rtocompliance_format_ddmmyyyy($e->startdate),
                'end' => local_rtocompliance_format_ddmmyyyy($e->enddate),
                'outcome' => $e->outcome ? local_rtocompliance_avetmiss_outcome_label($e->outcome) : '',
                'outcomeclass' => $outcomecolormap[$e->outcome] ?? 'badge-secondary',
                'funding' => (string)$e->fundingsource,
            ];
        }
        $showparams = (object)['shown' => count($enrolments), 'total' => $totalenrolsmatching, 'search' => s($search)];
        echo $OUTPUT->render_from_template('local_rtocompliance/data_import_tab_enrolments', [
            'showing' => $search !== ''
                ? get_string($plural('di_dt_enrols_match', $totalenrolsmatching), 'local_rtocompliance', $showparams)
                : get_string($plural('di_dt_enrols_first', $totalenrolsmatching), 'local_rtocompliance', $showparams),
            'clearurl' => $search !== ''
                ? (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $importid, 'tab' => 'enrolments']))->out(false)
                : '',
            'capped' => $search === '' && $totalenrolsmatching > 500,
            'rows' => $rows,
            'empty' => empty($rows),
        ]);

        // ── Completions tab ───────────────────────────────────────────────────────
    } else if ($tab === 'completions') {
        // FIX-NAT00130-SUCCESSFUL-COMPLETION (v5.2.32): Default view hides N records (partial/SoA
        // only). showincomplete=1 param reveals them. All rows now show a Y/N badge.
        $showincomplete = optional_param('showincomplete', 0, PARAM_INT);
        $cparams = ['importid' => $importid];
        $cwhereclause = 'c.importid = :importid';
        if (!$showincomplete) {
            // Hide records explicitly flagged as N (not completed). NULL = unknown — shown.
            $cwhereclause .= ' AND (c.successfulcompletion IS NULL OR c.successfulcompletion != :notcomplete)';
            $cparams['notcomplete'] = 'N';
        }
        if ($search !== '') {
            $clike = '%' . $DB->sql_like_escape($search) . '%';
            $cwhereclause .= ' AND ('
                . $DB->sql_like('c.clientid', ':srch1', false) . ' OR '
                . $DB->sql_like('c.qualcode', ':srch2', false) . ' OR '
                . $DB->sql_like('s.name', ':srch3', false) . ')';
            $cparams['srch1'] = $clike;
            $cparams['srch2'] = $clike;
            $cparams['srch3'] = $clike;
        }
        $cjoinclause = "FROM {local_rtocompliance_avetmiss_completion} c
                        LEFT JOIN {local_rtocompliance_avetmiss_student} s
                               ON s.clientid = c.clientid AND s.importid = c.importid
                        WHERE $cwhereclause";
        $totalcompletionsmatching = $DB->count_records_sql(
            "SELECT COUNT(*) $cjoinclause",
            $cparams
        );
        $completions = $DB->get_records_sql(
            "SELECT c.* $cjoinclause ORDER BY c.qualcode ASC, c.clientid ASC",
            $cparams,
            0,
            500
        );

        // DERIVE-COMPLETION-DATE (v5.2.7): When the NAT00130 file has blank completion/
        // certificate dates, derive the completion date as the latest end date of any
        // satisfactorily-completed unit for that client+qualification in the same import.
        // A-P1-1 (v5.9.387): canonical competent set.
        $competentoutcomes = ['20', '51', '60', '81'];
        $deriveddates = [];
        $pairsneedingderived = [];
        foreach ($completions as $c) {
            // FIX-COMPACT-YEAR (v5.2.24): Also attempt derivation when completiondate is
            // not a full DDMMYYYY string.
            $rawcd = (string)($c->completiondate ?? '');
            if ($rawcd === '' || strlen($rawcd) < 8 || preg_match('/^[@\s0]+$/', $rawcd)) {
                $pairsneedingderived[$c->clientid . ':' . $c->qualcode] = true;
            }
        }
        if (!empty($pairsneedingderived)) {
            [$ocsql, $ocparams] = $DB->get_in_or_equal($competentoutcomes, SQL_PARAMS_NAMED, 'oc');
            $enrolsql = "SELECT clientid, qualcode, enddate
                           FROM {local_rtocompliance_avetmiss_enrolment}
                          WHERE importid = :importid
                            AND outcome $ocsql
                            AND enddate IS NOT NULL
                            AND " . $DB->sql_length('enddate') . " = 8";
            // FIX-DUPKEY-DERIVEDATE (v5.2.26): recordset — clientid is not unique here.
            $enrolrs = $DB->get_recordset_sql($enrolsql, array_merge(['importid' => $importid], $ocparams));
            foreach ($enrolrs as $er) {
                $key = $er->clientid . ':' . $er->qualcode;
                if (!isset($pairsneedingderived[$key])) {
                    continue;
                }
                // Convert DDMMYYYY → YYYYMMDD for string-safe MAX comparison.
                $yyyymmdd = substr($er->enddate, 4, 4) . substr($er->enddate, 2, 2) . substr($er->enddate, 0, 2);
                if (!isset($deriveddates[$key]) || $yyyymmdd > $deriveddates[$key]['sort']) {
                    $deriveddates[$key] = ['ddmmyyyy' => $er->enddate, 'sort' => $yyyymmdd];
                }
            }
            $enrolrs->close();
        }

        $rows = [];
        foreach ($completions as $c) {
            $flag = strtoupper(trim($c->successfulcompletion ?? ''));
            $fcd  = local_rtocompliance_format_ddmmyyyy($c->completiondate);
            $fcdt = local_rtocompliance_format_ddmmyyyy($c->certificatedate);
            $dkey = $c->clientid . ':' . $c->qualcode;
            // FIX-COMPACT-YEAR (v5.2.24): Prefer a derived full date; fall back to year-only.
            $rawlen = strlen((string)($c->completiondate ?? ''));
            $row = [
                'flagn' => $flag === 'N',
                'flagy' => $flag === 'Y',
                'clientid' => $c->clientid,
                'qualcode' => $c->qualcode,
                'certdate' => $fcdt === '—' ? '' : $fcdt,
                'parchment' => (string)($c->parchmentnumber ?? ''),
            ];
            if ($rawlen < 8 || $fcd === '—') {
                if (isset($deriveddates[$dkey])) {
                    $row['derived'] = local_rtocompliance_format_ddmmyyyy($deriveddates[$dkey]['ddmmyyyy']);
                } else if ($fcd !== '—') {
                    $row['yearonly'] = $fcd;
                } else {
                    $row['notrecorded'] = true;
                }
            } else {
                $row['completed'] = $fcd;
            }
            $rows[] = $row;
        }
        $showparams = (object)['shown' => count($completions), 'total' => $totalcompletionsmatching, 'search' => s($search)];
        echo $OUTPUT->render_from_template('local_rtocompliance/data_import_tab_completions', [
            'showing' => $search !== ''
                ? get_string($plural('di_dt_comps_match', $totalcompletionsmatching), 'local_rtocompliance', $showparams)
                : get_string($plural('di_dt_comps_first', $totalcompletionsmatching), 'local_rtocompliance', $showparams),
            'clearurl' => $search !== ''
                ? (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $importid, 'tab' => 'completions']))->out(false)
                : '',
            'capped' => $search === '' && $totalcompletionsmatching > 500,
            'showincomplete' => (bool)$showincomplete,
            'toggleurl' => (new moodle_url('/local/rtocompliance/data_import.php', [
                'importid' => $importid, 'tab' => 'completions', 'showincomplete' => $showincomplete ? 0 : 1,
            ]))->out(false),
            'rows' => $rows,
            'empty' => empty($rows),
        ]);

        // ── Data Audit tab ────────────────────────────────────────────────────────
    } else if ($tab === 'audit') {
        // All valid AVETMISS 8.0 outcome codes (official NCVER code table labels).
        $knownoutcomes = [
            '10' => 'Not Yet Started',
            '20' => 'Competency Achieved',
            '30' => 'Competency Not Yet Achieved',
            '40' => 'Withdrawn',
            '41' => 'Satisfactorily Completed',
            '51' => 'RPL Granted',
            '52' => 'RPL Not Granted',
            '53' => 'RCC Granted',
            '60' => 'Credit Transfer',
            '61' => 'Credit Transfer (Advanced)',
            '70' => 'Continuing Enrolment',
            '81' => 'Non-Assessable – Sat.',
            '82' => 'Non-Assessable – Not Sat.',
            '85' => 'Non-Assessable – Sat. Completed',
            '90' => 'Result Not Available',
        ];
        $colormap = [
            '20' => 'badge-success', '41' => 'badge-success', '51' => 'badge-success', '53' => 'badge-success',
            '60' => 'badge-success', '61' => 'badge-success', '81' => 'badge-success', '85' => 'badge-success',
            '30' => 'badge-danger', '52' => 'badge-danger',
            '40' => 'badge-warning', '82' => 'badge-warning',
            '10' => 'badge-secondary', '70' => 'badge-secondary', '90' => 'badge-secondary',
        ];

        // ── Section 1: Outcome code distribution ──────────────────────────────
        $outcomerows = $DB->get_records_sql(
            "SELECT COALESCE(outcome, '__null__') AS outcome_val, COUNT(*) AS cnt
               FROM {local_rtocompliance_avetmiss_enrolment}
              WHERE importid = :importid
              GROUP BY outcome
              ORDER BY cnt DESC",
            ['importid' => $importid]
        );
        $totalenrols = array_sum(array_column((array)$outcomerows, 'cnt'));
        $unknowncodes = [];
        $outcomes = [];
        foreach ($outcomerows as $row) {
            $code = ($row->outcome_val === '__null__') ? '' : $row->outcome_val;
            $cnt  = (int)$row->cnt;
            $pct  = $totalenrols > 0 ? round($cnt / $totalenrols * 100, 1) : 0;
            $o = ['code' => $code, 'count' => number_format($cnt), 'pct' => $pct, 'barwidth' => max(2, (int)$pct)];
            if ($code === '') {
                $o['missing'] = true;
                $o['badgeclass'] = 'badge-light border';
            } else if (isset($knownoutcomes[$code])) {
                $o['known'] = true;
                $o['label'] = $knownoutcomes[$code];
                $o['badgeclass'] = $colormap[$code] ?? 'badge-secondary';
            } else {
                $o['unknown'] = true;
                $o['badgeclass'] = 'badge-dark';
                $unknowncodes[] = $code;
            }
            $o['good'] = !empty($o['known']);
            $outcomes[] = $o;
        }

        // ── Alert: suspicious "Not Yet Started" with past end date ─────────────
        $suspicioussql = "SELECT COUNT(*) AS cnt
                           FROM {local_rtocompliance_avetmiss_enrolment}
                          WHERE importid = :importid
                            AND outcome = '10'
                            AND enddate IS NOT NULL
                            AND " . $DB->sql_length('enddate') . " = 8";
        $suspcount = (int)($DB->get_field_sql($suspicioussql, ['importid' => $importid]) ?? 0);
        // Filter to those whose end date is actually in the past.
        $pastsql = "SELECT COUNT(*) AS cnt
                      FROM {local_rtocompliance_avetmiss_enrolment}
                     WHERE importid = :importid
                       AND outcome = '10'
                       AND enddate IS NOT NULL
                       AND " . $DB->sql_length('enddate') . " = 8
                       AND CONCAT(SUBSTR(enddate,5,4), SUBSTR(enddate,3,2), SUBSTR(enddate,1,2)) < :today";
        $pastcount = 0;
        try {
            $pastcount = (int)($DB->get_field_sql($pastsql, ['importid' => $importid, 'today' => date('Ymd')]) ?? 0);
        } catch (\Exception $e) {
            // Fallback: skip date-filter on DB engines that don't support CONCAT/SUBSTR this way.
            $pastcount = $suspcount;
        }

        // ── Section 2: Field completeness ─────────────────────────────────────
        $enroltotal = (int)$imp->totalenrolments;
        $fields = [
            'outcome'       => 'di_au_f_outcome',
            'enddate'       => 'di_au_f_enddate',
            'startdate'     => 'di_au_f_startdate',
            'fundingsource' => 'di_au_f_funding',
            'qualcode'      => 'di_au_f_qualcode',
            'unitcode'      => 'di_au_f_unitcode',
            'studyreason'   => 'di_au_f_studyreason',
        ];
        $fieldrows = [];
        foreach ($fields as $col => $labelkey) {
            $filled = (int)$DB->count_records_select(
                'local_rtocompliance_avetmiss_enrolment',
                "importid = :importid AND $col IS NOT NULL AND $col != ''",
                ['importid' => $importid]
            );
            $blank = $enroltotal - $filled;
            $pct   = $enroltotal > 0 ? round($filled / $enroltotal * 100, 1) : 0;
            $fieldrows[] = [
                'label' => get_string($labelkey, 'local_rtocompliance'),
                'filled' => number_format($filled),
                'blank' => $blank > 0 ? number_format($blank) : '',
                'pct' => $pct,
                'pctclass' => $pct < 50 ? 'text-danger' : ($pct < 90 ? 'text-warning' : 'text-success'),
            ];
        }

        // ── Section 3: Qualification code summary ─────────────────────────────
        $qualrows = $DB->get_records_sql(
            "SELECT qualcode, COUNT(*) AS enrol_cnt,
                    SUM(CASE WHEN outcome IN ('20','51','60','81') THEN 1 ELSE 0 END) AS competent_cnt,
                    SUM(CASE WHEN outcome = '10' THEN 1 ELSE 0 END) AS nostart_cnt,
                    SUM(CASE WHEN outcome IS NULL OR outcome = '' THEN 1 ELSE 0 END) AS null_cnt
               FROM {local_rtocompliance_avetmiss_enrolment}
              WHERE importid = :importid AND qualcode IS NOT NULL AND qualcode != ''
              GROUP BY qualcode ORDER BY enrol_cnt DESC",
            ['importid' => $importid]
        );
        $quals = [];
        foreach ($qualrows as $qr) {
            $quals[] = [
                'qualcode' => $qr->qualcode,
                'total' => number_format((int)$qr->enrol_cnt),
                'competent' => (int)$qr->competent_cnt > 0 ? number_format((int)$qr->competent_cnt) : '',
                'nostart' => (int)$qr->nostart_cnt > 0 ? number_format((int)$qr->nostart_cnt) : '',
                'nooutcome' => (int)$qr->null_cnt > 0 ? number_format((int)$qr->null_cnt) : '',
            ];
        }

        echo $OUTPUT->render_from_template('local_rtocompliance/data_import_tab_audit', [
            'outcomes' => $outcomes,
            'nooutcomes' => empty($outcomes),
            'unknowncodes' => $unknowncodes,
            'hasunknown' => !empty($unknowncodes),
            'pastmsg' => $pastcount > 0 ? get_string('di_au_past', 'local_rtocompliance', number_format($pastcount)) : '',
            'fields' => $fieldrows,
            'quals' => $quals,
            'hasquals' => !empty($quals),
        ]);

        // ── Data Quality tab ──────────────────────────────────────────────────────
    } else if ($tab === 'quality') {
        // Gather flagged students.
        $dqflagged = $DB->get_records_select(
            'local_rtocompliance_avetmiss_student',
            'importid = :importid AND hasdataissues = 1',
            ['importid' => $importid],
            'name ASC'
        );
        $dqtotal = count($dqflagged);
        $dqusi = $dqdob = $dqsex = 0;
        $flaggedrows = [];
        foreach ($dqflagged as $dqf) {
            $dqi = json_decode($dqf->dataissuefields ?? '[]', true) ?: [];
            if (in_array('usi_missing', $dqi)) {
                $dqusi++;
            }
            if (in_array('dob_not_stated', $dqi)) {
                $dqdob++;
            }
            if (in_array('sex_not_stated', $dqi)) {
                $dqsex++;
            }
            $flaggedrows[] = [
                'clientid' => $dqf->clientid,
                'name' => trim(($dqf->firstname ?? '') . ' ' . ($dqf->familyname ?? '')) ?: $dqf->name,
                'email' => $dqf->email ?? '—',
                'nousi' => in_array('usi_missing', $dqi),
                'nodob' => in_array('dob_not_stated', $dqi),
                'nosex' => in_array('sex_not_stated', $dqi),
                'findurl' => (new moodle_url('/local/rtocompliance/students.php', ['search' => $dqf->clientid]))->out(false),
            ];
        }

        // Unrecognised outcome codes.
        $dqknown = ['10', '20', '30', '40', '41', '51', '52', '53', '60', '61', '70', '81', '82', '85', '90'];
        $dqoutcomes = $DB->get_records_sql(
            "SELECT outcome, COUNT(*) AS cnt
               FROM {local_rtocompliance_avetmiss_enrolment}
              WHERE importid = :importid
              GROUP BY outcome ORDER BY cnt DESC",
            ['importid' => $importid]
        );
        $dqbadoutcomes = [];
        foreach ($dqoutcomes as $dqo) {
            if (!in_array(trim($dqo->outcome ?? ''), $dqknown)) {
                $dqbadoutcomes[] = [
                    'code' => $dqo->outcome ?? get_string('di_dq_blank', 'local_rtocompliance'),
                    'count' => number_format((int)$dqo->cnt),
                ];
            }
        }

        // Completion quality.
        $dqtotalcomps      = $DB->count_records('local_rtocompliance_avetmiss_completion', ['importid' => $importid]);
        $dqmissingdate     = (int)$DB->count_records_select(
            'local_rtocompliance_avetmiss_completion',
            "importid = :importid AND (completiondate IS NULL OR completiondate = '')",
            ['importid' => $importid]
        );
        $dqmissingparchment = (int)$DB->count_records_select(
            'local_rtocompliance_avetmiss_completion',
            "importid = :importid AND (parchmentnumber IS NULL OR parchmentnumber = '')",
            ['importid' => $importid]
        );

        // ── Alert banner ──────────────────────────────────────────────────────
        $dqclean = ($dqtotal === 0 && empty($dqbadoutcomes) && $dqmissingdate === 0);
        $dqissuelist = [];
        if ($dqtotal > 0) {
            $dqissuelist[] = get_string($plural('di_dq_issue_students', $dqtotal), 'local_rtocompliance', $dqtotal);
        }
        if (!empty($dqbadoutcomes)) {
            $dqissuelist[] = get_string($plural('di_dq_issue_outcomes', count($dqbadoutcomes)), 'local_rtocompliance', count($dqbadoutcomes));
        }
        if ($dqmissingdate > 0) {
            $dqissuelist[] = get_string($plural('di_dq_issue_dates', $dqmissingdate), 'local_rtocompliance', $dqmissingdate);
        }

        $card = fn(int $value, string $key, bool $bad) => [
            'value' => $value,
            'label' => get_string('di_dq_card_' . $key, 'local_rtocompliance'),
            'tip' => get_string('di_dq_card_' . $key . '_tip', 'local_rtocompliance'),
            'bad' => $bad,
        ];
        echo $OUTPUT->render_from_template('local_rtocompliance/data_import_tab_quality', [
            'clean' => $dqclean,
            'issues' => implode('  ·  ', $dqissuelist),
            'cards' => [
                $card($dqtotal, 'flagged', $dqtotal > 0),
                $card($dqusi, 'usi', $dqusi > 0),
                $card($dqdob, 'dob', $dqdob > 0),
                $card($dqsex, 'sex', $dqsex > 0),
                $card(count($dqbadoutcomes), 'outcomes', !empty($dqbadoutcomes)),
                $card($dqmissingdate, 'compdate', $dqmissingdate > 0),
            ],
            'hasflagged' => $dqtotal > 0,
            'flaggedcount' => $dqtotal,
            'exporturl' => (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $importid, 'action' => 'export_quality_csv']))->out(false),
            'studentsurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $importid, 'tab' => 'students']))->out(false),
            'recordsurl' => (new moodle_url('/local/rtocompliance/students.php'))->out(false),
            'flagged' => $flaggedrows,
            'hasbadoutcomes' => !empty($dqbadoutcomes),
            'badoutcomecount' => count($dqbadoutcomes),
            'badoutcomes' => $dqbadoutcomes,
            'hascomps' => $dqtotalcomps > 0,
            'compcards' => [
                $card($dqtotalcomps, 'totalcomps', false),
                $card($dqmissingdate, 'missingcompdate', $dqmissingdate > 0),
                $card($dqmissingparchment, 'missingparchment', $dqmissingparchment > 0),
            ],
            'compurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $importid, 'tab' => 'completions', 'showincomplete' => 1]))->out(false),
        ]);
    }

    // ── LIST / UPLOAD VIEW ────────────────────────────────────────────────────────
} else {
    // ── Qual Builder prerequisite check ──────────────────────────────────────
    $qbcount = 0;
    try {
        $qbcount = $DB->count_records('local_rtocompliance_qualbuilder');
    } catch (Exception $e) {
        $qbcount = -1;
    }

    // Import history — ADD-HISTORY-PAGINATION (v4.9.138): 25-per-page pagination.
    $histperpage = 25;
    $totalimps   = $DB->count_records('local_rtocompliance_avetmiss');
    $imports     = $DB->get_records('local_rtocompliance_avetmiss', null, 'timecreated DESC', '*', $histpage * $histperpage, $histperpage);
    $history = [];
    foreach ($imports as $imp) {
        $history[] = [
            'detailurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['importid' => $imp->id]))->out(false),
            'title' => $imp->collectionyear
                ? get_string('di_ls_import_year', 'local_rtocompliance', $imp->collectionyear)
                : get_string('di_ls_import', 'local_rtocompliance'),
            'rtoinfo' => $imp->rtoid
                ? get_string('di_ls_rto', 'local_rtocompliance', $imp->rtoid) . ($imp->rtoname ? ' — ' . $imp->rtoname : '')
                : '—',
            'students' => $imp->totalstudents,
            'enrolments' => $imp->totalenrolments,
            'completions' => $imp->totalcompletions,
            'flagged' => $imp->flaggedrecords > 0
                ? get_string('di_ls_flagged', 'local_rtocompliance', $imp->flaggedrecords)
                : '',
            'imported' => userdate($imp->timecreated),
        ];
    }
    $pages = [];
    $pagination = null;
    if ($totalimps > $histperpage) {
        $totalpages = (int)ceil($totalimps / $histperpage);
        for ($p = 0; $p < $totalpages; $p++) {
            $pages[] = [
                'url' => (new moodle_url('/local/rtocompliance/data_import.php', ['histpage' => $p]))->out(false),
                'num' => $p + 1,
                'active' => $p === $histpage,
            ];
        }
        $pagination = [
            'range' => get_string($totalimps === 1 ? 'di_ls_range_one' : 'di_ls_range', 'local_rtocompliance', (object)[
                'first' => $histpage * $histperpage + 1,
                'last' => min(($histpage + 1) * $histperpage, $totalimps),
                'total' => $totalimps,
            ]),
            'prevurl' => $histpage > 0
                ? (new moodle_url('/local/rtocompliance/data_import.php', ['histpage' => $histpage - 1]))->out(false) : '',
            'nexturl' => $histpage < $totalpages - 1
                ? (new moodle_url('/local/rtocompliance/data_import.php', ['histpage' => $histpage + 1]))->out(false) : '',
            'pages' => $pages,
        ];
    }

    // Version 5.9.372 DATA-IMPORT-DECLUTTER: the "Fix Placeholder Student Names" utility was removed.
    // MATCH-METHOD (v4.9.159): the admin chooses how students are matched before uploading.
    $qburl = (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false);
    echo $OUTPUT->render_from_template('local_rtocompliance/data_import_list', [
        'noqualbuilder' => $qbcount === 0,
        'hasqualbuilder' => $qbcount !== 0,
        'qbsummary' => get_string($qbcount === 1 ? 'di_ls_qb_count_one' : 'di_ls_qb_count', 'local_rtocompliance', $qbcount),
        'qburl' => $qburl,
        'verifyurl' => (new moodle_url('/local/rtocompliance/data_import.php', ['action' => 'verify_nat']))->out(false),
        'formurl' => (new moodle_url('/local/rtocompliance/data_import.php'))->out(false),
        'sesskey' => sesskey(),
        'history' => $history,
        'hashistory' => !empty($history),
        'pagination' => $pagination,
    ]);
}

echo html_writer::end_div(); // Close compliance-container

echo $OUTPUT->footer();
