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

/**
 * Pins the units-per-page figures the template editor shows an RTO.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance;

/**
 * WHY THIS TEST EXISTS (v6.8.2): the editor told RTOs a Statement of Attainment box
 * "fits approximately 20 rows" when the PDF held 14 one-line or 8 two-line units, because
 * the hint used its own formula. The figures now come from the renderer; this keeps them
 * honest and keeps the default SoA able to hold a full 13-unit qualification on page 1.
 *
 * @covers \local_rtocompliance\cert_template_renderer::estimate_table_capacity
 */
final class table_capacity_test extends \advanced_testcase {
    /**
     * The default portrait SoA holds 13 two-line units on its first page.
     */
    public function test_default_statement_fits_thirteen_two_line_units(): void {
        $design = cert_template::build_starter_design('statement', 'P');
        $table = null;
        foreach ($design['fields'] as $f) {
            if (($f['dynamickey'] ?? '') === 'qualification.units') {
                $table = $f;
            }
        }
        $this->assertNotNull($table);
        $cap = cert_template_renderer::estimate_table_capacity($table, 210.0, 297.0, [], 13);
        $this->assertGreaterThanOrEqual(13, $cap['page1_twoline']);
        $this->assertGreaterThan($cap['page1_twoline'], $cap['page1_oneline']);
        $this->assertGreaterThan(0, $cap['target_height']);
        $this->assertLessThanOrEqual((float)$table['h_mm'], $cap['target_height']);
    }

    /**
     * Every real unit is placed on some page, and the target height really fits.
     */
    public function test_real_rows_all_placed_and_target_height_fits(): void {
        $field = ['kind' => 'dynamic', 'dynamickey' => 'qualification.units', 'x_mm' => 15, 'y_mm' => 106.5,
            'w_mm' => 180, 'h_mm' => 105, 'font' => 'helvetica', 'fontsize' => 10];
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = ['code' => 'BSBTST' . (300 + $i),
                'title' => str_repeat('Apply workplace skills ', ($i % 3) + 1)];
        }
        $cap = cert_template_renderer::estimate_table_capacity($field, 210.0, 297.0, $rows, 12);
        $this->assertSame(30, array_sum($cap['real_pages']));
        $this->assertGreaterThan(1, count($cap['real_pages']));
        $this->assertLessThan(12, $cap['page1_twoline']);

        $field['h_mm'] = $cap['target_height'];
        $again = cert_template_renderer::estimate_table_capacity($field, 210.0, 297.0, [], 0);
        $this->assertGreaterThanOrEqual(12, $again['page1_twoline']);
    }

    /**
     * Fields that are not units tables are not measured.
     */
    public function test_non_table_field_returns_null(): void {
        $this->assertNull(cert_template_renderer::estimate_table_capacity(
            ['kind' => 'text', 'x_mm' => 0, 'y_mm' => 0, 'w_mm' => 50, 'h_mm' => 10],
            210.0,
            297.0
        ));
    }

    /**
     * A Statement of Attainment is measured for one unit fewer than the qualification.
     *
     * @covers \local_rtocompliance\external\estimate_table_capacity::execute
     */
    public function test_statement_target_is_one_fewer_than_qualification(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $now = time();
        $qb = $DB->insert_record('local_rtocompliance_qualbuilder', (object)[
            'qualificationcode' => 'BSB30120', 'qualificationname' => 'Certificate III in Business',
            'status' => 'active', 'timecreated' => $now, 'timemodified' => $now]);
        for ($i = 0; $i < 13; $i++) {
            $DB->insert_record('local_rtocompliance_qualunits', (object)[
                'qualbuilderid' => $qb, 'unitcode' => 'BSBTST' . (301 + $i), 'unitname' => 'Apply workplace skills',
                'unittype' => 'core', 'sequenceorder' => $i, 'selected' => 1, 'status' => 'active',
                'timecreated' => $now, 'timemodified' => $now]);
        }
        $field = json_encode(['kind' => 'dynamic', 'dynamickey' => 'qualification.units', 'x_mm' => 15,
            'y_mm' => 96, 'w_mm' => 180, 'h_mm' => 117, 'font' => 'helvetica', 'fontsize' => 10]);

        $soa = external\estimate_table_capacity::execute($field, 210.0, 297.0, 'statement');
        $this->assertSame(13, $soa['qualunits']);
        $this->assertSame(12, $soa['targetunits']);
        $this->assertLessThanOrEqual(117.0, $soa['targetheight']);

        $ror = external\estimate_table_capacity::execute($field, 210.0, 297.0, 'ror');
        $this->assertSame(13, $ror['targetunits']);
        $this->assertGreaterThan($soa['targetheight'], $ror['targetheight']);
    }
}
