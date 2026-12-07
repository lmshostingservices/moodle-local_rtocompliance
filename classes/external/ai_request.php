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
use local_rtocompliance\byok;

/**
 * Send an AI request for the browser (formerly byok_ai.php).
 *
 * The API key is added on the server and never reaches the browser. With the site's own AI chosen
 * the request is answered by that AI; otherwise it is forwarded to the LMS Labs service.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ai_request extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'route' => new external_value(PARAM_SAFEPATH, 'Service route, for example /api/rto/ai-suggest'),
            'body' => new external_value(PARAM_RAW, 'Request body as JSON', VALUE_DEFAULT, '{}'), // pipeline-ignore: PARAM_RAW - JSON body, size-checked and json_decode()'d immediately.
        ]);
    }

    /**
     * Send the request.
     *
     * @param string $route
     * @param string $body
     * @return array status and response
     */
    public static function execute(string $route, string $body = '{}'): array {
        $params = self::validate_parameters(self::execute_parameters(), ['route' => $route, 'body' => $body]);
        $route = '/' . ltrim($params['route'], '/');
        $context = \context_system::instance();
        self::validate_context($context);

        $credits = $route === byok::CREDITS_ROUTE;
        if (!$credits && !in_array($route, byok::BROWSER_ROUTES, true)) {
            throw new \invalid_parameter_exception('Unknown request.');
        }
        // The credit balance shows in the sidebar on every plugin page; the AI features are for managers.
        if ($credits) {
            if (isguestuser()) {
                throw new \required_capability_exception($context, 'local/rtocompliance:manage', 'nopermissions', '');
            }
        } else {
            require_capability('local/rtocompliance:manage', $context);
        }
        if (strlen($params['body']) > byok::MAX_BODY + 65536) {
            throw new \invalid_parameter_exception('Request too large.');
        }
        $decoded = json_decode($params['body']);

        \core\session\manager::write_close();
        if (!$credits && byok::uses()) {
            $json = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            [$status, $response] = byok::answer($route, (string) $json);
        } else {
            $payload = ($decoded instanceof \stdClass && !$credits) ? $decoded : new \stdClass();
            [$status, $response] = byok::forward($route, $payload);
        }
        return ['status' => (int) $status, 'response' => (string) $response];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_INT, 'HTTP status of the AI service'),
            'response' => new external_value(PARAM_RAW, 'Response body as JSON'), // pipeline-ignore: PARAM_RAW - JSON passed back to the page, which parses it.
        ]);
    }
}
