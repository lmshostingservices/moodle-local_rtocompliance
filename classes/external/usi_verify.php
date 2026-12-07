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
 * Verify a student's USI with the USI Registry.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class usi_verify extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'profileid' => new external_value(PARAM_INT, 'Student profile id'),
            'confirmnamemismatch' => new external_value(PARAM_BOOL, 'Staff confirmed the name mismatch', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Run the verification.
     *
     * @param int $profileid
     * @param bool $confirmnamemismatch
     * @return array
     */
    public static function execute(int $profileid, bool $confirmnamemismatch = false): array {
        global $CFG;
        require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), [
            'profileid' => $profileid,
            'confirmnamemismatch' => $confirmnamemismatch,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/rtocompliance:manage', $context);

        $result = \local_rtocompliance\local\endpoints\usi_verify::run($params['profileid'], $params['confirmnamemismatch']);
        return [
            'success' => !empty($result['success']),
            'confirmation_required' => !empty($result['confirmation_required']),
            'html' => (string)$result['html'],
            'message' => (string)$result['message'],
            'servicemessage' => (string)($result['servicemessage'] ?? ''),
            'rto_firstname' => (string)($result['rto_firstname'] ?? ''),
            'rto_lastname' => (string)($result['rto_lastname'] ?? ''),
            'moodle_firstname' => (string)($result['moodle_firstname'] ?? ''),
            'moodle_lastname' => (string)($result['moodle_lastname'] ?? ''),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the USI was verified'),
            'confirmation_required' => new external_value(PARAM_BOOL, 'Staff must confirm a name mismatch first'),
            'html' => new external_value(PARAM_RAW, 'Updated USI cell HTML'), // pipeline-ignore: PARAM_RAW - HTML built by the plugin with s() escaping.
            'message' => new external_value(PARAM_TEXT, 'Message for staff'),
            'servicemessage' => new external_value(PARAM_TEXT, 'Message from the verification service'),
            'rto_firstname' => new external_value(PARAM_TEXT, 'First name held by the RTO'),
            'rto_lastname' => new external_value(PARAM_TEXT, 'Last name held by the RTO'),
            'moodle_firstname' => new external_value(PARAM_TEXT, 'First name on the Moodle account'),
            'moodle_lastname' => new external_value(PARAM_TEXT, 'Last name on the Moodle account'),
        ]);
    }
}
