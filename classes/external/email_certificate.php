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

namespace local_rtocompliance\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Email an issued certificate to its student.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class email_certificate extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'id' => new external_value(PARAM_INT, 'Certificate id'),
        ]);
    }

    /**
     * Send the certificate email.
     *
     * @param int $id
     * @return array
     */
    public static function execute(int $id): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), ['id' => $id]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/rtocompliance:issuecerts', $context);

        $cert = $DB->get_record('local_rtocompliance_certs', ['id' => $params['id']], '*', MUST_EXIST);
        $user = $DB->get_record('user', ['id' => $cert->userid], '*', MUST_EXIST);

        if ($cert->emailsent) {
            return [
                'ok' => false,
                'error' => get_string('certificate_already_emailed', 'local_rtocompliance'),
                'email' => '',
                'warning' => '',
            ];
        }

        $warning = '';
        if (in_array($cert->certtype, ['testamur', 'statement'])) {
            $student = $DB->get_record('local_rtocompliance_students', ['userid' => $cert->userid]);
            if (!$student || !local_rtocompliance_usi_is_verified($student->usiverified)) {
                $warning = get_string('certemail_usinotverified', 'local_rtocompliance');
            }
        }

        $result = local_rtocompliance_send_certificate_email($cert, $user);
        return [
            'ok' => !empty($result['ok']),
            'error' => empty($result['ok']) ? (string)($result['error'] ?? '') : '',
            'email' => (string)($result['email'] ?? ''),
            'warning' => $warning,
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether the email was sent'),
            'error' => new external_value(PARAM_TEXT, 'Error message'),
            'email' => new external_value(PARAM_TEXT, 'Address the email went to'),
            'warning' => new external_value(PARAM_TEXT, 'Advisory shown with the result'),
        ]);
    }
}
