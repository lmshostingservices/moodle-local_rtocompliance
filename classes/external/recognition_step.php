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
use local_rtocompliance\local\recognition;
use local_rtocompliance\local\register_lookup;

/**
 * One step of the program recognition register check (formerly recognition_ajax.php).
 *
 * 'start' discovers the codes in use and opens a run; 'batch' checks a few codes against
 * training.gov.au. Work is saved per batch, so closing the browser halfway loses nothing.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recognition_step extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'step' => new external_value(PARAM_ALPHA, 'start or batch', VALUE_DEFAULT, 'batch'),
            'runstart' => new external_value(PARAM_INT, 'When the run began (batch only)', VALUE_DEFAULT, 0),
            'batch' => new external_value(PARAM_INT, 'Codes to check in this batch, 1 to 10', VALUE_DEFAULT, 5),
        ]);
    }

    /**
     * Run one step.
     *
     * @param string $step
     * @param int $runstart
     * @param int $batch
     * @return array
     */
    public static function execute(string $step = 'batch', int $runstart = 0, int $batch = 5): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['step' => $step, 'runstart' => $runstart, 'batch' => $batch]
        );
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/rtocompliance:manage', $context);

        $empty = ['ok' => false, 'error' => '', 'discovered' => 0, 'runstart' => 0, 'total' => 0, 'processed' => 0,
            'tally' => ['found' => 0, 'notfound' => 0, 'error' => 0], 'results' => [], 'remaining' => 0,
            'counts' => ['recognised' => 0, 'notrecognised' => 0, 'unknown' => 0]];
        if (!recognition::table_ready()) {
            return ['error' => 'not_upgraded'] + $empty;
        }
        \core\session\manager::write_close();

        if ($params['step'] === 'start') {
            $discovered = register_lookup::discover_codes();
            $runstart = time();
            return ['ok' => true, 'discovered' => (int) $discovered, 'runstart' => $runstart,
                'total' => (int) register_lookup::count_pending($runstart), 'counts' => self::counts()] + $empty;
        }

        $runstart = (int) $params['runstart'];
        if ($runstart <= 0 || $runstart > time() + 300) {
            return ['error' => 'bad_runstart'] + $empty;
        }
        $batchsize = max(1, min(10, (int) $params['batch']));
        $results = [];
        $counts = register_lookup::classify_batch($runstart, $batchsize, function ($res) use (&$results) {
            $results[] = [
                'code' => (string) $res['code'],
                'result' => (string) $res['result'],
                'state' => (string) $res['state'],
                'title' => (string) ($res['title'] ?? ''),
                'detail' => (string) ($res['detail'] ?? ''),
            ];
        });
        return [
            'ok' => true,
            'runstart' => $runstart,
            'processed' => (int) $counts['total'],
            'tally' => ['found' => (int) $counts['found'], 'notfound' => (int) $counts['notfound'],
                'error' => (int) $counts['error']],
            'results' => $results,
            'remaining' => (int) register_lookup::count_pending($runstart),
            'counts' => self::counts(),
        ] + $empty;
    }

    /**
     * The three state counts, for the cards on the page.
     *
     * @return array
     */
    protected static function counts(): array {
        $c = recognition::count_by_state();
        return [
            'recognised' => (int) $c[recognition::STATE_RECOGNISED],
            'notrecognised' => (int) $c[recognition::STATE_NOT_RECOGNISED],
            'unknown' => (int) $c[recognition::STATE_UNKNOWN],
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether the step ran'),
            'error' => new external_value(PARAM_ALPHANUMEXT, 'Error code'),
            'discovered' => new external_value(PARAM_INT, 'Codes discovered (start only)'),
            'runstart' => new external_value(PARAM_INT, 'When the run began'),
            'total' => new external_value(PARAM_INT, 'Codes to check (start only)'),
            'processed' => new external_value(PARAM_INT, 'Codes checked in this batch'),
            'tally' => new external_single_structure([
                'found' => new external_value(PARAM_INT, 'Found on the register'),
                'notfound' => new external_value(PARAM_INT, 'Not found on the register'),
                'error' => new external_value(PARAM_INT, 'Could not be checked'),
            ]),
            'results' => new external_multiple_structure(new external_single_structure([
                'code' => new external_value(PARAM_TEXT, 'Program code'),
                'result' => new external_value(PARAM_ALPHANUMEXT, 'Lookup result'),
                'state' => new external_value(PARAM_ALPHANUMEXT, 'Recognition state'),
                'title' => new external_value(PARAM_TEXT, 'Title on the register'),
                'detail' => new external_value(PARAM_TEXT, 'Detail'),
            ])),
            'remaining' => new external_value(PARAM_INT, 'Codes still to check'),
            'counts' => new external_single_structure([
                'recognised' => new external_value(PARAM_INT, 'Recognised programs'),
                'notrecognised' => new external_value(PARAM_INT, 'Programs not recognised'),
                'unknown' => new external_value(PARAM_INT, 'Programs not yet classified'),
            ]),
        ]);
    }
}
