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

/**
 * Reissue a certificate (formerly reissue_cert.php).
 *
 * Called by the matching web service in classes/external, which checks the context,
 * capability and session key before run() is reached.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reissue_cert {
    /**
     * Run the request.
     *
     * @param array $params Request parameters.
     * @return array Response.
     */
    public static function run(array $params): array {
        global $CFG, $DB, $USER, $PAGE, $OUTPUT;
        require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

        $sourceid = clean_param($params['id'] ?? '', PARAM_INT);

        try {
            $source = $DB->get_record('local_rtocompliance_certs', ['id' => $sourceid], '*', MUST_EXIST);
        } catch (\Throwable $e) {
            return (['ok' => false, 'error' => get_string('ccrt_err_sourcenotfound', 'local_rtocompliance')]);
        }

        if ($source->status !== 'issued') {
            return (['ok' => false, 'error' => get_string('ccrt_err_sourcenotissued', 'local_rtocompliance', s($source->status))]);
        }

        // USI compliance gate (Clause 12) — testamur and statement reissues require
        // verified USI just like fresh issuances.
        if (in_array($source->certtype, ['testamur', 'statement'], true)) {
            $dbman = $DB->get_manager();
            if ($dbman->table_exists('local_rtocompliance_students')) {
                $student = $DB->get_record('local_rtocompliance_students', ['userid' => $source->userid]);
                if (!$student || !local_rtocompliance_usi_is_verified($student->usiverified)) {
                    return (
                        [
                            'ok' => false,
                            'error' => get_string('ccrt_err_reissueusi', 'local_rtocompliance'),
                        ]);
                }
            }
        }

        // Generate new cert number (type-aware: ABC-<TYPE>-YYYY-NNNN). v5.9.361.
        $newcertnumber = local_rtocompliance_generate_cert_number($source->certtype);

        // Charge 5 credits BEFORE the DB insert so a credit failure does not leave
        // orphan cert records (same pattern as issue_certificate.php).
        $platformclient = new \local_rtocompliance\usi\usi_platform_client();
        $creditresult = $platformclient->consume_credits(
            5,
            'certificate_reissue',
            'local_rtocompliance',
            [
                'certtype'        => $source->certtype,
                'studentid'       => $source->userid,
                'newcertnumber'   => $newcertnumber,
                'sourcecertid'    => $source->id,
                'sourcecertnumber' => $source->certnumber,
            ]
        );
        if (!$creditresult['ok']) {
            $errmsg = ($creditresult['error'] ?? '') === 'INSUFFICIENT_CREDITS'
                ? get_string(
                    'ccrt_err_reissuecredits',
                    'local_rtocompliance',
                    ['cost' => 5, 'balance' => (int)($creditresult['credits'] ?? 0)]
                )
                : get_string(
                    'ccrt_err_creditcharge',
                    'local_rtocompliance',
                    s($creditresult['error'] ?? get_string('ccrt_bulk_unknownerror', 'local_rtocompliance'))
                );
            return (['ok' => false, 'error' => $errmsg, 'buyUrl' => $creditresult['buyUrl'] ?? null]);
        }

        // Insert the new cert record (clone of source with fresh number/date/token,
        // emailsent reset to 0, replacement_of pointing to source).
        $now = time();
        $newcert = new \stdClass();
        $newcert->userid            = $source->userid;
        $newcert->certnumber        = $newcertnumber;
        $newcert->certtype          = $source->certtype;
        $newcert->qualificationcode = $source->qualificationcode;
        $newcert->qualificationname = $source->qualificationname;
        $newcert->units             = $source->units;
        // C-P2-1 / F1 (v5.9.394): a reissue is a FAITHFUL COPY — preserve the original
        // as-issued USI snapshot and RTO-identity snapshot so the reissued document shows
        // exactly what the original showed, not the student's current USI or today's settings.
        $newcert->usi               = $source->usi ?? null;
        $newcert->issuesnapshot     = $source->issuesnapshot ?? null;
        $newcert->issuedate         = $now;
        $newcert->expirydate        = $source->expirydate;
        $newcert->verifytoken       = local_rtocompliance_generate_certificate_token();
        $newcert->status            = 'issued';
        $newcert->issuedby          = $USER->id;
        $newcert->notes             = trim(($source->notes ? $source->notes . "\n\n" : '') . get_string(
            'ccrt_note_reissuedfrom',
            'local_rtocompliance',
            ['cert' => $source->certnumber, 'date' => userdate($source->issuedate, '%d %b %Y')]
        ));
        $newcert->emailsent         = 0;
        $newcert->emailsentdate     = null;
        $newcert->replacement_of    = $source->id;
        $newcert->reissued_at       = null;
        $newcert->timecreated       = $now;
        $newcert->timemodified      = $now;

        try {
            $newcert->id = $DB->insert_record('local_rtocompliance_certs', $newcert);
        } catch (\Throwable $e) {
            return (['ok' => false, 'error' => get_string('ccrt_err_dbinsert', 'local_rtocompliance', s($e->getMessage()))]);
        }

        // Mark the source cert as superseded — ORIGINAL row is preserved untouched
        // for ASQA audit trail (Clause 14 record-keeping); only reissued_at is set.
        $DB->set_field('local_rtocompliance_certs', 'reissued_at', $now, ['id' => $source->id]);
        $DB->set_field('local_rtocompliance_certs', 'timemodified', $now, ['id' => $source->id]);

        // FIX-REISSUE-REGISTRY (v5.9.274): mark the SOURCE cert's verifytoken as
        // 'superseded' in the registry so its QR code shows "Superseded / Replaced"
        // instead of "Valid" when scanned after reissue.  Bulk generation paths
        // (generate_course_certs.php, generate_qual_certs.php) already called this;
        // the single reissue_cert.php endpoint was the only missing call site.
        // SELF-REVIEW (v5.9.277): wrapped in try/catch so a registry API timeout or
        // network failure does NOT abort the page before the audit log is written.
        // The registry update is best-effort — the reissue itself is already committed.
        try {
            local_rtocompliance_update_registry_status($source->verifytoken, 'superseded');
        } catch (\Throwable $ereg) {
            debugging(
                'reissue_cert: registry supersede failed (non-fatal): '
                . $ereg->getMessage(),
                DEBUG_DEVELOPER
            );
        }

        // REISSUE-REGISTRY-PUBLISH-FIX (v5.9.300): the old cert's token was correctly
        // marked 'superseded' above, but the NEW cert's verifytoken was never published
        // to the registry.  Without this call the new cert's QR code returns "not found"
        // until the cert is emailed or downloaded through a path that triggers publish.
        // Registry publish is best-effort — failure must not abort the reissue itself.
        try {
            $certowner = \core_user::get_user($newcert->userid);
            if ($certowner) {
                local_rtocompliance_publish_cert_to_registry($newcert, $certowner);
            }
        } catch (\Throwable $ereg2) {
            debugging(
                'reissue_cert: registry publish for new cert failed (non-fatal): '
                . $ereg2->getMessage(),
                DEBUG_DEVELOPER
            );
        }

        // Log the action.
        $DB->insert_record(
            'local_rtocompliance_log',
            [
                'action'       => 'reissue_certificate',
                'component'    => 'certificates',
                'itemid'       => $newcert->id,
                'userid'       => $USER->id,
                'targetuserid' => $source->userid,
                'details'      => json_encode(
                    [
                        'newcertnumber'    => $newcertnumber,
                        'sourcecertid'     => $source->id,
                        'sourcecertnumber' => $source->certnumber,
                        'certtype'         => $source->certtype,
                    ]
                ),
                'ipaddress'    => getremoteaddr(),
                'timecreated'  => $now,
            ]
        );

        return (
            [
                'ok'             => true,
                'new_id'         => (int)$newcert->id,
                'new_certnumber' => $newcertnumber,
                'source_id'      => (int)$source->id,
                'message'        => get_string(
                    'ccrt_reissued_msg',
                    'local_rtocompliance',
                    ['new' => $newcertnumber, 'old' => $source->certnumber]
                ),
            ]);
        return ['ok' => false, 'error' => get_string('ccrt_err_noresponse', 'local_rtocompliance')];
    }
}
