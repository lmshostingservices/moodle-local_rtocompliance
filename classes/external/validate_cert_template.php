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
use local_rtocompliance\certificate_validator;

/**
 * Validate an unsaved certificate template design (formerly cert_template_validate.php).
 *
 * Nothing is stored: the design is checked and the validator panel is rendered for the editor.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validate_cert_template extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'certtype' => new external_value(PARAM_ALPHA, 'Certificate type'),
            'design' => new external_value(PARAM_RAW, 'Template design as JSON'), // pipeline-ignore: PARAM_RAW - JSON document, json_decode()'d immediately and rejected if it does not decode.
        ]);
    }

    /**
     * Validate the design.
     *
     * @param string $certtype
     * @param string $design
     * @return array
     */
    public static function execute(string $certtype, string $design): array {
        $params = self::validate_parameters(self::execute_parameters(), ['certtype' => $certtype, 'design' => $design]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/rtocompliance:managecerttemplates', $context);

        if (strlen($params['design']) > 4 * 1024 * 1024) {
            return ['ok' => false, 'html' => '', 'iscompliant' => false, 'errorcount' => 0, 'warningcount' => 0,
                'error' => get_string('certtemplate_designtoolarge', 'local_rtocompliance')];
        }
        $decoded = json_decode($params['design'], true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'html' => '', 'iscompliant' => false, 'errorcount' => 0, 'warningcount' => 0,
                'error' => get_string('certtemplate_designmalformed', 'local_rtocompliance')];
        }
        $validation = certificate_validator::validate_template_design($params['certtype'], $decoded);
        return [
            'ok' => true,
            'html' => certificate_validator::render_validation_panel_html($validation),
            'iscompliant' => !empty($validation['isCompliant']),
            'errorcount' => count($validation['errors'] ?? []),
            'warningcount' => count($validation['warnings'] ?? []),
            'error' => '',
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether the design could be checked'),
            'html' => new external_value(PARAM_RAW, 'Validator panel HTML'), // pipeline-ignore: PARAM_RAW - HTML rendered by the plugin's own renderer.
            'iscompliant' => new external_value(PARAM_BOOL, 'Whether the design passes'),
            'errorcount' => new external_value(PARAM_INT, 'Number of errors'),
            'warningcount' => new external_value(PARAM_INT, 'Number of warnings'),
            'error' => new external_value(PARAM_TEXT, 'Error message'),
        ]);
    }
}
