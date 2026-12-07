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
 * Look up a qualification and its units on training.gov.au.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tga_qualification extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'code' => new external_value(PARAM_TEXT, 'Qualification code', VALUE_REQUIRED),
        ]);
    }

    /**
     * Run the action.
     *
     * @param string $code
     * @return array
     */
    public static function execute(string $code): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'code' => $code,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/rtocompliance:manage', $context);
        return \local_rtocompliance\local\ajax_actions::tga_qualification($params) + ['error' => ''];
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
            'qualification' => new external_single_structure([
                'Code' => new external_value(PARAM_TEXT, 'Qualification code'),
                'Title' => new external_value(PARAM_TEXT, 'Qualification title'),
                'NominalHours' => new external_value(PARAM_INT, 'Total nominal hours'),
                'AQFLevel' => new external_value(PARAM_INT, 'AQF level, 0 if unknown'),
            ], 'Qualification', VALUE_OPTIONAL),
            'units' => new external_multiple_structure(new external_single_structure([
                'UnitCode' => new external_value(PARAM_TEXT, 'Unit code'),
                'UnitTitle' => new external_value(PARAM_TEXT, 'Unit title'),
                'CoreUnit' => new external_value(PARAM_BOOL, 'Core unit'),
                'NominalHours' => new external_value(PARAM_INT, 'Nominal hours'),
            ]), 'Units', VALUE_OPTIONAL),
        ]);
    }
}
