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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Ask the RTO Compliance assistant a question (formerly assistant.php).
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assistant_ask extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'messages' => new external_multiple_structure(new external_single_structure([
                'role' => new external_value(PARAM_ALPHA, 'user or assistant'),
                'content' => new external_value(PARAM_TEXT, 'Message text'),
            ]), 'Conversation so far, oldest first'),
            'page' => new external_value(PARAM_FILE, 'The plugin page the question is asked on', VALUE_DEFAULT, ''),
            'pageparams' => new external_multiple_structure(new external_single_structure([
                'name' => new external_value(PARAM_ALPHANUMEXT, 'Parameter name'),
                'value' => new external_value(PARAM_INT, 'Record id'),
            ]), 'Ids of the record on screen', VALUE_DEFAULT, []),
        ]);
    }

    /**
     * Ask the question.
     *
     * @param array $messages
     * @param string $page
     * @param array $pageparams
     * @return array
     */
    public static function execute(array $messages, string $page = '', array $pageparams = []): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/local/rtocompliance/lib.php');
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['messages' => $messages, 'page' => $page, 'pageparams' => $pageparams]
        );
        $context = \context_system::instance();
        self::validate_context($context);
        // Any staff member who can see the plugin may use the assistant.
        if (
            !has_any_capability(['local/rtocompliance:viewall', 'local/rtocompliance:manage',
                'local/rtocompliance:viewreports'], $context)
        ) {
            require_capability('local/rtocompliance:viewall', $context);
        }

        if (empty($params['messages'])) {
            return ['ok' => false, 'reply' => '', 'credits' => null, 'mode' => '',
                'error' => get_string('assistant_emptyquestion', 'local_rtocompliance')];
        }

        // Lightweight per-user rate limit: max 20 questions per 60s window.
        $cache = \cache::make('local_rtocompliance', 'dashboard_metrics');
        $rlkey = 'assistant_rl_' . (int) $USER->id;
        $bucket = $cache->get($rlkey);
        $now = time();
        if (!is_array($bucket) || ($bucket['reset'] ?? 0) < $now) {
            $bucket = ['count' => 0, 'reset' => $now + 60];
        }
        if ($bucket['count'] >= 20) {
            return ['ok' => false, 'reply' => '', 'credits' => null, 'mode' => '',
                'error' => get_string('assistant_ratelimited', 'local_rtocompliance')];
        }
        $bucket['count']++;
        $cache->set($rlkey, $bucket);

        $ids = [];
        foreach ($params['pageparams'] as $pair) {
            $ids[$pair['name']] = $pair['value'];
        }
        $ids = \local_rtocompliance\assistant\knowledge::filter_page_params($ids);

        $result = local_rtocompliance_assistant_ask($params['messages'], $params['page'], $ids);
        return [
            'ok' => (bool) $result['ok'],
            'reply' => (string) ($result['reply'] ?? ''),
            'credits' => isset($result['credits']) ? (int) $result['credits'] : null,
            'mode' => (string) ($result['mode'] ?? ''),
            'error' => (string) ($result['error'] ?? ''),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether an answer was produced'),
            'reply' => new external_value(PARAM_RAW, 'Answer as Markdown'), // pipeline-ignore: PARAM_RAW - Markdown, escaped by the widget before display.
            'credits' => new external_value(PARAM_INT, 'Credits remaining', VALUE_OPTIONAL),
            'mode' => new external_value(PARAM_ALPHANUMEXT, 'Which AI answered'),
            'error' => new external_value(PARAM_TEXT, 'Error message'),
        ]);
    }
}
