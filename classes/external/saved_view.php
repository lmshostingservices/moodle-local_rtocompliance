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
use local_rtocompliance\local\saved_views;
use local_rtocompliance\local\saved_views_exception;

/**
 * List, save, remember, forget or delete the current user's saved table views (formerly saved_views_ajax.php).
 *
 * Saved views are private user preferences, so the service only ever acts on the signed-in user.
 * Access is checked per page with saved_views::can_access_page(), because saved views span pages
 * with different access rules.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class saved_view extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'action' => new external_value(PARAM_ALPHA, 'list, save, remember, forget or delete'),
            'page' => new external_value(PARAM_TEXT, 'Plugin page, checked against an allow-list'),
            'table' => new external_value(PARAM_TEXT, 'Table key, checked against an allow-list'),
            'name' => new external_value(PARAM_TEXT, 'View name (save)', VALUE_DEFAULT, ''),
            'state' => new external_value(PARAM_RAW, 'View state as JSON (save)', VALUE_DEFAULT, ''), // pipeline-ignore: PARAM_RAW - JSON, size-checked then json_decode()'d with a depth limit.
            'id' => new external_value(PARAM_ALPHANUM, 'View id', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Run the action.
     *
     * @param string $action
     * @param string $page
     * @param string $table
     * @param string $name
     * @param string $state
     * @param string $id
     * @return array
     */
    public static function execute(
        string $action,
        string $page,
        string $table,
        string $name = '',
        string $state = '',
        string $id = ''
    ): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), [
            'action' => $action, 'page' => $page, 'table' => $table, 'name' => $name, 'state' => $state, 'id' => $id,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        if (isguestuser()) {
            return self::failure('forbidden');
        }
        $userid = (int) $USER->id;
        $page = $params['page'];
        $table = $params['table'];

        try {
            $action = saved_views::validate_action($params['action']);
            if (!saved_views::is_supported_page($page)) {
                return self::failure('unsupported_page');
            }
            if (!saved_views::can_access_page($page)) {
                return self::failure('forbidden');
            }
            if ($action === 'save') {
                if (strlen($params['state']) > 8192) {
                    throw new saved_views_exception('state_too_large');
                }
                try {
                    $decoded = json_decode($params['state'], true, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException $exception) {
                    throw new saved_views_exception('invalid_state');
                }
                if (!is_array($decoded)) {
                    throw new saved_views_exception('invalid_state');
                }
                saved_views::save_view(
                    $userid,
                    $page,
                    $table,
                    $params['name'],
                    $decoded,
                    $params['id'] === '' ? null : $params['id']
                );
            } else if ($action === 'remember') {
                if ($params['id'] === '') {
                    throw new saved_views_exception('invalid_id');
                }
                saved_views::set_last_view($userid, $page, $table, $params['id']);
            } else if ($action === 'forget') {
                saved_views::clear_last_view($userid, $page, $table);
            } else if ($action === 'delete') {
                if ($params['id'] === '') {
                    throw new saved_views_exception('invalid_id');
                }
                saved_views::delete_view($userid, $page, $table, $params['id']);
            }
            $views = [];
            foreach (saved_views::list_views($userid, $page, $table) as $view) {
                $views[] = ['id' => (string) $view['id'], 'name' => (string) $view['name'],
                    'state' => json_encode($view['state'])];
            }
            return ['ok' => true, 'error' => '', 'message' => '', 'views' => $views,
                'lastview' => (string) (saved_views::get_last_view($userid, $page, $table) ?? '')];
        } catch (saved_views_exception $exception) {
            return self::failure($exception->get_errorcode());
        }
    }

    /**
     * A failed response.
     *
     * @param string $error Error code.
     * @return array
     */
    protected static function failure(string $error): array {
        $sm = get_string_manager();
        $key = 'savedview_error_' . $error;
        $message = $sm->string_exists($key, 'local_rtocompliance')
            ? get_string($key, 'local_rtocompliance')
            : get_string('savedview_error_invalid_request', 'local_rtocompliance');
        return ['ok' => false, 'error' => $error, 'message' => $message, 'views' => [], 'lastview' => ''];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether the action succeeded'),
            'error' => new external_value(PARAM_ALPHANUMEXT, 'Error code'),
            'message' => new external_value(PARAM_TEXT, 'Error message'),
            'views' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_ALPHANUM, 'View id'),
                'name' => new external_value(PARAM_TEXT, 'View name'),
                'state' => new external_value(PARAM_RAW, 'View state as JSON'), // pipeline-ignore: PARAM_RAW - JSON built by the plugin, parsed by the page.
            ])),
            'lastview' => new external_value(PARAM_ALPHANUM, 'Id of the view last applied, or empty'),
        ]);
    }
}
