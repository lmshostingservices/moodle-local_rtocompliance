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
use local_rtocompliance\cert_template_renderer;

/**
 * TABLE-CAPACITY (v6.8.2): how many units a template's units table holds per page.
 *
 * The figures come from drawing the table with the real PDF renderer on a scratch
 * document, so the editor states exactly what the issued certificate will do.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class estimate_table_capacity extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'field' => new external_value(PARAM_RAW, 'Field JSON'), // pipeline-ignore: PARAM_RAW - JSON, decoded below.
            'pagew' => new external_value(PARAM_FLOAT, 'Page width in mm'),
            'pageh' => new external_value(PARAM_FLOAT, 'Page height in mm'),
            'certtype' => new external_value(PARAM_ALPHANUMEXT, 'Template certificate type', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Measure the table.
     *
     * @param string $field
     * @param float $pagew
     * @param float $pageh
     * @param string $certtype
     * @return array
     */
    public static function execute(string $field, float $pagew, float $pageh, string $certtype = ''): array {
        global $DB;
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['field' => $field, 'pagew' => $pagew, 'pageh' => $pageh, 'certtype' => $certtype]
        );
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/rtocompliance:managecerttemplates', $context);

        $empty = ['ok' => false, 'page1_oneline' => 0, 'page1_twoline' => 0, 'cont_oneline' => 0,
            'cont_twoline' => 0, 'qualcode' => '', 'qualname' => '', 'qualunits' => 0,
            'qualpages' => [], 'qualmaxlines' => 0, 'targetunits' => 0, 'targetheight' => 0.0];
        $f = json_decode($params['field'], true);
        $pw = (float)$params['pagew'];
        $ph = (float)$params['pageh'];
        if (!is_array($f) || $pw < 50 || $ph < 50 || $pw > 1000 || $ph > 1000) {
            return $empty;
        }

        // The active qualification with the most selected units — the one most likely to
        // overflow — measured with its real unit titles.
        $rows = [];
        $qual = null;
        try {
            $quals = $DB->get_records_sql(
                "SELECT qb.id, qb.qualificationcode AS code, qb.qualificationname AS name, COUNT(qu.id) AS n
                   FROM {local_rtocompliance_qualbuilder} qb
                   JOIN {local_rtocompliance_qualunits} qu ON qu.qualbuilderid = qb.id
                  WHERE qb.status = 'active' AND qu.selected = 1
               GROUP BY qb.id, qb.qualificationcode, qb.qualificationname
               ORDER BY n DESC, qb.id ASC",
                [],
                0,
                1
            );
            $qual = reset($quals) ?: null;
            if ($qual) {
                $units = $DB->get_records(
                    'local_rtocompliance_qualunits',
                    ['qualbuilderid' => $qual->id, 'selected' => 1],
                    'sequenceorder ASC, id ASC',
                    'id, unitcode, unitname'
                );
                foreach ($units as $u) {
                    $code = trim((string)$u->unitcode);
                    $name = trim((string)$u->unitname);
                    // Same code-prefix strip the certificate payload applies.
                    if ($code !== '' && $name !== '' && strpos($name, $code) === 0) {
                        $name = ltrim(substr($name, strlen($code)), " \t-\xe2\x80\x94\xe2\x80\x93");
                    }
                    $rows[] = ['code' => $code, 'title' => ($name !== '' ? $name : $code)];
                }
            }
        } catch (\Throwable $e) {
            $rows = [];
            $qual = null;
        }

        // Target: the most units this certificate can list for the largest qualification.
        // SOA-TARGET (v6.8.3): a Statement of Attainment is for partial completion, so it lists
        // at most one unit fewer than the qualification (completing every unit earns the
        // testamur). Other types list the full qualification. 12 when there is no qualification.
        $n = count($rows);
        if ($n === 0) {
            $target = 12;
        } else if ($params['certtype'] === 'statement') {
            $target = max(1, $n - 1);
        } else {
            $target = $n;
        }
        $cap = cert_template_renderer::estimate_table_capacity($f, $pw, $ph, $rows, $target);
        if ($cap === null) {
            return $empty;
        }
        return [
            'ok' => true,
            'page1_oneline' => $cap['page1_oneline'],
            'page1_twoline' => $cap['page1_twoline'],
            'cont_oneline' => $cap['cont_oneline'],
            'cont_twoline' => $cap['cont_twoline'],
            'qualcode' => $qual ? (string)$qual->code : '',
            'qualname' => $qual ? (string)$qual->name : '',
            'qualunits' => count($rows),
            'qualpages' => $cap['real_pages'],
            'qualmaxlines' => $cap['real_maxlines'],
            'targetunits' => $cap['target_units'],
            'targetheight' => (float)$cap['target_height'],
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether the field could be measured'),
            'page1_oneline' => new external_value(PARAM_INT, 'Units on the first page when every title is one line'),
            'page1_twoline' => new external_value(PARAM_INT, 'Units on the first page when every title wraps to two lines'),
            'cont_oneline' => new external_value(PARAM_INT, 'Units per continuation page, one-line titles'),
            'cont_twoline' => new external_value(PARAM_INT, 'Units per continuation page, two-line titles'),
            'qualcode' => new external_value(PARAM_TEXT, 'Largest qualification code'),
            'qualname' => new external_value(PARAM_TEXT, 'Largest qualification name'),
            'qualunits' => new external_value(PARAM_INT, 'Selected units in that qualification'),
            'qualpages' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Units on this page'),
                'Units per page with the real titles'
            ),
            'qualmaxlines' => new external_value(PARAM_INT, 'Most lines any one of its titles wraps to'),
            'targetunits' => new external_value(PARAM_INT, 'Units the target height is measured for'),
            'targetheight' => new external_value(PARAM_FLOAT, 'Height (mm) for targetunits on page 1, 0 if none'),
        ]);
    }
}
