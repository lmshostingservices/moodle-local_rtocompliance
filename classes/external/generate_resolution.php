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
 * Draft complaint or appeal text with AI.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_resolution extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'contexttype' => new external_value(PARAM_ALPHANUMEXT, 'What to draft', VALUE_DEFAULT, 'complaint'),
            'category' => new external_value(PARAM_TEXT, 'Category', VALUE_DEFAULT, ''),
            'subcategory' => new external_value(PARAM_TEXT, 'Subcategory', VALUE_DEFAULT, ''),
            'subject' => new external_value(PARAM_TEXT, 'Subject', VALUE_DEFAULT, ''),
            'description' => new external_value(PARAM_TEXT, 'Description', VALUE_DEFAULT, ''),
            'priority' => new external_value(PARAM_TEXT, 'Priority', VALUE_DEFAULT, ''),
            'status' => new external_value(PARAM_TEXT, 'Status', VALUE_DEFAULT, ''),
            'appealtype' => new external_value(PARAM_TEXT, 'Appeal type', VALUE_DEFAULT, ''),
            'groundsforappeal' => new external_value(PARAM_TEXT, 'Grounds for appeal', VALUE_DEFAULT, ''),
            'originaldecision' => new external_value(PARAM_TEXT, 'Original decision', VALUE_DEFAULT, ''),
            'reference' => new external_value(PARAM_TEXT, 'Reference', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Run the action.
     *
     * @param string $contexttype
     * @param string $category
     * @param string $subcategory
     * @param string $subject
     * @param string $description
     * @param string $priority
     * @param string $status
     * @param string $appealtype
     * @param string $groundsforappeal
     * @param string $originaldecision
     * @param string $reference
     * @return array
     */
    public static function execute(
        string $contexttype = 'complaint',
        string $category = '',
        string $subcategory = '',
        string $subject = '',
        string $description = '',
        string $priority = '',
        string $status = '',
        string $appealtype = '',
        string $groundsforappeal = '',
        string $originaldecision = '',
        string $reference = ''
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'contexttype' => $contexttype,
            'category' => $category,
            'subcategory' => $subcategory,
            'subject' => $subject,
            'description' => $description,
            'priority' => $priority,
            'status' => $status,
            'appealtype' => $appealtype,
            'groundsforappeal' => $groundsforappeal,
            'originaldecision' => $originaldecision,
            'reference' => $reference,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/rtocompliance:manage', $context);
        return \local_rtocompliance\local\ajax_actions::generate_resolution($params) + ['error' => ''];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the action succeeded'),
            'error' => new external_value(PARAM_TEXT, 'Error message when it failed', VALUE_DEFAULT, ''),
            'text' => new external_value(PARAM_RAW, 'Drafted text', VALUE_DEFAULT, ''), // pipeline-ignore: PARAM_RAW - AI text, shown with textContent.
        ]);
    }
}
