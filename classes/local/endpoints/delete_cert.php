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
 * Revoke a certificate (formerly delete_cert.php).
 *
 * Called by the matching web service in classes/external, which checks the context,
 * capability and session key before run() is reached.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class delete_cert {
    /**
     * Run the request.
     *
     * @param array $params Request parameters.
     * @return array Response.
     */
    public static function run(array $params): array {
        global $CFG, $DB, $USER, $PAGE, $OUTPUT;
        require_once($CFG->dirroot . '/local/rtocompliance/lib.php');
        $certid = clean_param($params['id'] ?? '', PARAM_INT);

        $cert = $DB->get_record('local_rtocompliance_certs', ['id' => $certid]);
        if (!$cert) {
            return (['ok' => false, 'error' => get_string('ccrt_err_certnotfound', 'local_rtocompliance')]);
        }

        // Idempotent: if already revoked, treat as success (no double-error).
        if ($cert->status !== 'revoked') {
            $DB->set_field('local_rtocompliance_certs', 'status', 'revoked', ['id' => $certid]);

            // FIX-REVOKE-REGISTRY (v5.9.406): keep the external certificate registry in
            // sync so a revoked cert's public QR verifies as "Revoked" rather than
            // continuing to show "Valid". Best-effort and a no-op when no registry is
            // configured (mirrors the publish-on-issue call in programmatic_issue_cert()).
            if (!empty($cert->verifytoken)) {
                local_rtocompliance_update_registry_status($cert->verifytoken, 'revoked');
            }
        }

        // FIX-DELETE-AUDIT (v5.9.274): write to the plugin's structured audit log so
        // revocations appear in the admin audit trail alongside issuances and reissues.
        // Previously used error_log() which went only to the PHP error log and was
        // invisible in the Moodle admin UI.  (mtrace() is not used here because it
        // echoes to stdout in a web context, which would corrupt the JSON response.)
        $DB->insert_record(
            'local_rtocompliance_log',
            [
                'action'       => 'revoke_certificate',
                'component'    => 'certificates',
                'itemid'       => $certid,
                'userid'       => $USER->id,
                'targetuserid' => $cert->userid,
                'details'      => json_encode(
                    [
                        'certnumber' => $cert->certnumber,
                        'certtype'   => $cert->certtype ?? '',
                        'status_was' => $cert->status,
                    ]
                ),
                'ipaddress'    => getremoteaddr(),
                'timecreated'  => time(),
            ]
        );

        return (['ok' => true, 'certnumber' => $cert->certnumber]);
        return ['ok' => false, 'error' => get_string('ccrt_err_noresponse', 'local_rtocompliance')];
    }
}
