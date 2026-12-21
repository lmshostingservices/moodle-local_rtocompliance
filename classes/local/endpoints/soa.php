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

namespace local_rtocompliance\local\endpoints;

use local_rtocompliance\soa_compliance_engine;
use local_rtocompliance\usi\usi_platform_client;

/**
 * Statement of Attainment issuing requests (formerly soa_ajax.php).
 *
 * Called by the matching web service in classes/external, which checks the context,
 * capability and session key before run() is reached.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class soa {
    /**
     * Run the request.
     *
     * @param array $params Request parameters.
     * @return array Response.
     */
    public static function run(array $params): array {
        global $CFG, $DB, $USER, $PAGE, $OUTPUT;
        require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

        $action = clean_param($params['action'] ?? '', PARAM_ALPHANUMEXT);

        try {
            switch ($action) {
                // ── getstudent: return student info card data ────────────────────────
                case 'getstudent': {
                    $userid = clean_param($params['userid'] ?? '', PARAM_INT);
                    $data   = soa_compliance_engine::get_student_summary($userid);
                    return (['ok' => true, 'data' => $data]);
                    break;
                }

                // ── getunits: return eligible units + suggested groups ───────────────
                case 'getunits': {
                    $userid   = clean_param($params['userid'] ?? '', PARAM_INT);
                    $override = clean_param($params['override'] ?? 0, PARAM_INT);
                    $units    = soa_compliance_engine::get_eligible_units($userid, (bool)$override);
                    $groups   = soa_compliance_engine::get_suggested_groups($units);
                    // Convert stdClass objects to arrays for JSON encoding
                    $unitsarr  = array_map(
                        function ($u) {
                            return (array)$u;
                        },
                        $units
                    );
                    $groupsarr = array_map(
                        function ($g) {
                            $g['units'] = array_map(
                                function ($u) {
                                        return (array)$u;
                                },
                                $g['units']
                            );
                            return $g;
                        },
                        $groups
                    );
                    return (['ok' => true, 'units' => $unitsarr, 'groups' => $groupsarr]);
                    break;
                }

                // ── generatesoa: validate, create cert, save snapshot ────────────────
                case 'generatesoa': {
                    global $DB, $USER;

                    $userid    = clean_param($params['userid'] ?? '', PARAM_INT);
                    // SELECTION-KEY (v6.3.29): the wizard now posts unitkeys (stable per unit, works for
                    // RPL/CT units that have no Moodle course). courseids stays accepted so an
                    // unrefreshed page — or any external caller — keeps working.
                    $unitkeys  = clean_param($params['unitkeys'] ?? '', PARAM_RAW); // JSON array of strings  // pipeline-ignore: PARAM_RAW — JSON document, json_decode()'d immediately and rejected if it does not decode
                    $courseids = clean_param($params['courseids'] ?? '', PARAM_RAW); // JSON array of ints  // pipeline-ignore: PARAM_RAW — JSON document, json_decode()'d immediately and rejected if it does not decode
                    $audience  = clean_param($params['audience'] ?? 'default', PARAM_ALPHA);
                    $qualcode  = clean_param($params['qualcode'] ?? '', PARAM_ALPHANUMEXT);
                    $qualname  = clean_param($params['qualname'] ?? '', PARAM_TEXT);
                    $notes     = clean_param($params['notes'] ?? '', PARAM_TEXT);
                    $bypassval = clean_param($params['bypass'] ?? 0, PARAM_INT);

                    $keyarray = $unitkeys !== '' ? json_decode($unitkeys, true) : null;
                    $cidarray = $courseids !== '' ? json_decode($courseids, true) : null;
                    if ((!is_array($keyarray) || empty($keyarray)) && (!is_array($cidarray) || empty($cidarray))) {
                        return (['ok' => false, 'error' => get_string('csoa_err_nounits', 'local_rtocompliance')]);
                        break;
                    }
                    $keyarray = is_array($keyarray) ? array_map('strval', $keyarray) : [];
                    $cidarray = is_array($cidarray) ? array_map('intval', $cidarray) : [];

                    // Load all eligible units for this student
                    $allunits = soa_compliance_engine::get_eligible_units($userid, (bool)$bypassval);

                    // Keep only the ones the admin selected. unitkey is authoritative when the wizard
                    // sent it; courseid is consulted ONLY as a fallback for a caller that sent no
                    // unitkeys (an unrefreshed page, or an external caller).
                    //
                    // v6.3.30: the two used to be OR-ed, and the wizard posts both. Since v6.3.29 two
                    // eligible units can legitimately share one courseid — a course completion supplying
                    // one unit code, and a converted register row on the same course supplying another —
                    // so an OR could add a unit the admin had not ticked to the issued Statement of
                    // Attainment and to its immutable snapshot. A courseid match also ignores courseid 0,
                    // which is the "no delivery course" marker on granted rows, not an id.
                    $selectedunits = array_values(
                        array_filter(
                            $allunits,
                            function ($u) use ($keyarray, $cidarray) {
                                if ($keyarray) {
                                    return in_array((string)($u->unitkey ?? ''), $keyarray, true);
                                }
                                return (int)$u->courseid > 0
                                    && in_array((int)$u->courseid, $cidarray, true);
                            }
                        )
                    );

                    if (empty($selectedunits)) {
                        return (['ok' => false, 'error' => get_string('csoa_err_noeligible', 'local_rtocompliance')]);
                        break;
                    }

                    // Compliance gate
                    if (!$bypassval) {
                        $blockingerrors = [];
                        foreach ($selectedunits as $u) {
                            foreach (($u->compliance['errors'] ?? []) as $err) {
                                $blockingerrors[] = get_string(
                                    'csoa_err_unitdetail',
                                    'local_rtocompliance',
                                    ['unit' => $u->unitcode, 'error' => $err]
                                );
                            }
                        }
                        if (!empty($blockingerrors)) {
                            return (
                                [
                                    'ok'     => false,
                                    'error'  => get_string('csoa_err_compliance', 'local_rtocompliance'),
                                    'detail' => $blockingerrors,
                                ]);
                            break;
                        }
                    }

                    // NO-GATE-BYPASS (v5.9.414): the multi-unit SoA path used to insert the
                    // certificate directly, skipping the hard compliance gates that
                    // local_rtocompliance_programmatic_issue_cert() enforces for every other
                    // cert type. Apply them here too — BEFORE consuming credits — so a
                    // Statement of Attainment can no longer be issued to a student with no /
                    // unverified USI or with mandatory RTO identity unset. These gates are
                    // deliberately NOT covered by the compliance $bypass (which only overrides
                    // unit-level checks): USI (Clause 12) and RTO identity are non-negotiable.
                    // USI-EXEMPTION (v6.3.30): this gate selected only usi/usiverified and had no
                    // exemption branch, so a student recorded as exempt from the USI requirement — the
                    // case v6.3.19 added, and the one credit-transfer cohorts most often fall into,
                    // study completed outside Australia — was refused with a message telling the admin
                    // to do the very thing they had already done. programmatic_issue_cert() and the
                    // compliance engine both honour usiexempt; this path now does too.
                    $stusi   = $DB->get_record(
                        'local_rtocompliance_students',
                        ['userid' => $userid],
                        'usi, usiverified, usiexempt'
                    );
                    $studusi = trim((string)($stusi->usi ?? ''));
                    $usiexempt = !empty($stusi->usiexempt);
                    if (!$usiexempt && $studusi === '') {
                        return (['ok' => false, 'error' => get_string('csoa_err_nousi', 'local_rtocompliance')]);
                        break;
                    }
                    if (!$usiexempt && !local_rtocompliance_usi_is_verified($stusi->usiverified)) {
                        return (['ok' => false, 'error' => get_string('csoa_err_usiunverified', 'local_rtocompliance')]);
                        break;
                    }
                    $missingset = local_rtocompliance_missing_cert_settings();
                    if (!empty($missingset)) {
                        return (['ok' => false, 'error' => get_string(
                            'csoa_err_missingsettings',
                            'local_rtocompliance',
                            implode(', ', $missingset)
                        )]);
                        break;
                    }

                    // Credit deduction (5 credits per certificate)
                    $platformclient = new usi_platform_client();
                    $creditresult   = $platformclient->consume_credits(
                        5,
                        'certificate',
                        'local_rtocompliance',
                        ['certtype' => 'statement', 'studentid' => $userid, 'unitcount' => count($selectedunits)]
                    );
                    if (!$creditresult['ok'] && ($creditresult['error'] ?? '') === 'INSUFFICIENT_CREDITS') {
                        return (
                            [
                                'ok'     => false,
                                'error'  => get_string(
                                    'csoa_err_credits',
                                    'local_rtocompliance',
                                    ['balance' => (int)($creditresult['credits'] ?? 0), 'cost' => 5]
                                ),
                                'buyUrl' => $creditresult['buyUrl'] ?? '',
                            ]);
                        break;
                    }

                    // Build units JSON (immutable snapshot inline on cert row)
                    // SOA-CLEAN-UNITNAME (v5.9.281): strip unit-code prefix from the Moodle
                    // course fullname before storage.  Moodle courses are commonly named
                    // "ABC12345 Apply knowledge…" or "ABC12345 - Apply knowledge…"; without
                    // this strip the rendered line becomes "ABC12345 — ABC12345 Apply
                    // knowledge…" (code shown twice).  resolve_payload() has a matching strip
                    // as a safety net for certs already in the DB.
                    $unitsjson = [];
                    foreach ($selectedunits as $u) {
                        $unitcode = trim((string)($u->unitcode ?? ''));
                        $unitname = trim((string)($u->unittitle ?? ''));
                        if ($unitcode !== '' && $unitname !== '' && strpos($unitname, $unitcode) === 0) {
                            $unitname = ltrim(substr($unitname, strlen($unitcode)), " \t-\xe2\x80\x94\xe2\x80\x93");
                        }
                        // Version 5.9.367 SOA-DATE-FIX: derive a Semester/Year value from the actual
                        // completion date. The renderer's Record-of-Results/date column reads
                        // 'semester' (or 'year'), never 'date' — so without this the column fell
                        // back to a semester derived from the cert ISSUE date instead of when the
                        // unit was actually completed. Keep 'date' too for any template using it.
                        $cdate = (int) ($u->completiondate ?? 0);
                        $semester = '';
                        if ($cdate > 0) {
                            $semester = ((int) date('n', $cdate) <= 6 ? 'Sem 1 ' : 'Sem 2 ') . date('Y', $cdate);
                        }
                        // Version 6.3.11 SOA-EPOCH-DATE-FIX: store the completion date as a UNIX
                        // TIMESTAMP, not a formatted 'd/m/Y' string. Every consumer of the
                        // units JSON (cert_template_renderer, and certificate_validator which
                        // already wrote a timestamp) treats 'date' as an integer timestamp, so
                        // the formatted string was cast with (int) — (int)'03/07/2026' === 3 —
                        // and every unit row on a multi-unit SoA printed "01 Jan 1970".
                        // 'datetext' keeps the human-readable form for anything that wants it.
                        $unitsjson[] = [
                            'code'           => $unitcode,
                            'name'           => $unitname,
                            'outcome'        => $u->outcomeidentifier,
                            'date'           => $cdate > 0 ? $cdate : '',
                            'completiondate' => $cdate > 0 ? $cdate : '',
                            'datetext'       => $cdate > 0 ? date('d/m/Y', $cdate) : '',
                            'semester'       => $semester,
                        ];
                    }

                    // SoA is always 'statement' → ABC-SOA-YYYY-NNNN. v5.9.361.
                    $certnumber = local_rtocompliance_generate_cert_number('statement');

                    // Resolve cert template
                    $certtmplid = null;
                    try {
                        $picked = \local_rtocompliance\cert_template::pick_for_audience('statement', $audience);
                        if (!$picked && $audience !== 'default') {
                            $picked = \local_rtocompliance\cert_template::pick_for_audience('statement', 'default');
                        }
                        if ($picked && !empty($picked->id)) {
                            $certtmplid = (int)$picked->id;
                        }
                    } catch (\Throwable $e) {
                        /* non-fatal */
                    }

                    // Insert cert record
                    $cert = new \stdClass();
                    $cert->userid            = $userid;
                    $cert->certnumber        = $certnumber;
                    $cert->certtype          = 'statement';
                    $cert->qualificationcode = $qualcode;
                    $cert->qualificationname = $qualname;
                    $cert->units             = json_encode($unitsjson);
                    $cert->issuedate         = time();
                    $cert->expirydate        = null;
                    $cert->verifytoken       = local_rtocompliance_generate_certificate_token();
                    $cert->status            = 'issued';
                    $cert->issuedby          = $USER->id;
                    $cert->notes             = $notes;
                    $cert->emailsent         = 0;
                    $cert->certtmplid        = $certtmplid;
                    // AS-ISSUED INTEGRITY (v5.9.414): snapshot the verified USI and the RTO
                    // identity settings at issue time so a later settings change cannot
                    // retroactively rewrite this already-issued SoA (matches every other path).
                    $cert->usi               = $studusi;
                    if (function_exists('local_rtocompliance_cert_issue_snapshot')) {
                        $cert->issuesnapshot = local_rtocompliance_cert_issue_snapshot();
                    }
                    $cert->timecreated       = time();
                    $cert->timemodified      = time();
                    $cert->id = $DB->insert_record('local_rtocompliance_certs', $cert);

                    // Write immutable compliance snapshot
                    soa_compliance_engine::save_soa_snapshot($cert->id, $userid, $USER->id, $selectedunits);

                    // REGISTRY-PUBLISH (v5.9.414): publish to the central verification registry
                    // (best-effort; no-op when the platform registry isn't configured) so the
                    // SoA's QR verifies centrally like every other issued certificate.
                    if (function_exists('local_rtocompliance_publish_cert_to_registry')) {
                        try {
                            $certpublishuser = $DB->get_record('user', ['id' => $userid]);
                            if ($certpublishuser) {
                                local_rtocompliance_publish_cert_to_registry($cert, $certpublishuser);
                            }
                        } catch (\Throwable $e) {
                            /* non-fatal */
                        }
                    }

                    // Audit log
                    $log = new \stdClass();
                    $log->action       = 'issue_multi_unit_soa';
                    $log->component    = 'certs';
                    $log->itemid       = $cert->id;
                    $log->userid       = $USER->id;
                    $log->targetuserid = $userid;
                    $log->details      = json_encode(
                        [
                            'certnumber' => $certnumber,
                            'unitcount'  => count($selectedunits),
                            'units'      => array_column($unitsjson, 'code'),
                            'bypass'     => (bool)$bypassval,
                        ]
                    );
                    $log->ipaddress   = getremoteaddr();
                    $log->timecreated = time();
                    $DB->insert_record('local_rtocompliance_log', $log);

                    return (
                        [
                            'ok'          => true,
                            'certnumber'  => $certnumber,
                            'certid'      => $cert->id,
                            'unitcount'   => count($selectedunits),
                            'viewurl'     => (new \moodle_url('/local/rtocompliance/certificates.php'))->out(false),
                            'downloadurl' => (new \moodle_url('/local/rtocompliance/download_cert.php', ['id' => $cert->id]))->out(false),
                        ]);
                    break;
                }

                default:
                    return (['ok' => false, 'error' => get_string('ccrt_bulk_unknownaction', 'local_rtocompliance', s($action))]);
            }
        } catch (\Throwable $e) {
            return (['ok' => false, 'error' => $e->getMessage()]);
        }
        return ['ok' => false, 'error' => get_string('ccrt_err_noresponse', 'local_rtocompliance')];
    }
}
