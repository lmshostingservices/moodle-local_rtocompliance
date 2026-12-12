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
 * Privacy tests for CRICOS student records.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use local_rtocompliance\privacy\provider;

/**
 * Privacy export and erasure of a CRICOS student's own records.
 *
 * @package    local_rtocompliance
 * @category   test
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_rtocompliance\privacy\provider
 */
final class privacy_cricos_test extends \core_privacy\tests\provider_testcase {
    /**
     * Insert a row, filling every NOT NULL column without a default.
     *
     * @param string $table
     * @param array $values
     * @return int new id
     */
    private function insert(string $table, array $values): int {
        global $DB;
        $row = [];
        foreach ($DB->get_columns($table) as $name => $col) {
            if ($name === 'id' || array_key_exists($name, $values)) {
                continue;
            }
            if ($col->not_null && !$col->has_default) {
                $row[$name] = in_array($col->meta_type, ['I', 'R', 'N', 'F']) ? 1 : 'x';
            }
        }
        return (int) $DB->insert_record($table, (object) ($values + $row));
    }

    /**
     * Give a user a student record, a CRICOS record and one row in each CRICOS child table.
     *
     * @param int $userid
     * @return array table => id
     */
    private function make_cricos_student(int $userid): array {
        $ids = [];
        $ids['students'] = $this->insert('local_rtocompliance_students', ['userid' => $userid]);
        $ids['cricos'] = $this->insert(
            'local_rtocompliance_cricos_students',
            ['userid' => $userid, 'studentid' => $ids['students']]
        );
        $ids['coe'] = $this->insert(
            'local_rtocompliance_cricos_coe',
            ['cricosstudentid' => $ids['cricos'], 'coenumber' => 'E' . $userid]
        );
        foreach (['cricos_attendance', 'cricos_progress', 'cricos_events'] as $t) {
            $ids[$t] = $this->insert(
                'local_rtocompliance_' . $t,
                ['cricosstudentid' => $ids['cricos'], 'coeid' => $ids['coe']]
            );
        }
        $ids['cricos_scv'] = $this->insert('local_rtocompliance_cricos_scv', ['coeid' => $ids['coe']]);
        return $ids;
    }

    /**
     * The CRICOS child tables are declared in the metadata.
     */
    public function test_metadata_declares_cricos_tables(): void {
        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('local_rtocompliance'));
        $names = array_map(fn($item) => $item->get_name(), $collection->get_collection());
        foreach (['coe', 'attendance', 'progress', 'events', 'scv'] as $t) {
            $this->assertContains('local_rtocompliance_cricos_' . $t, $names);
        }
    }

    /**
     * A data export includes the student's CRICOS records.
     */
    public function test_export_includes_cricos_records(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->make_cricos_student((int) $user->id);

        $this->export_context_data_for_user((int) $user->id, \context_system::instance(), 'local_rtocompliance');
        $writer = writer::with_context(\context_system::instance());
        $root = get_string('pluginname', 'local_rtocompliance');
        foreach (['cricos_coe', 'cricos_attendance', 'cricos_progress', 'cricos_events', 'cricos_scv'] as $t) {
            $data = $writer->get_data([$root, $t]);
            $this->assertNotEmpty($data, $t);
            $this->assertCount(1, $data->{$t}, $t);
        }
    }

    /**
     * Erasing one student removes their CRICOS records and keeps another student's.
     */
    public function test_delete_for_user_removes_cricos_records(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $mine = $this->make_cricos_student((int) $user->id);
        $theirs = $this->make_cricos_student((int) $other->id);

        $list = new approved_contextlist($user, 'local_rtocompliance', [\context_system::instance()->id]);
        provider::delete_data_for_user($list);

        foreach (
            ['cricos_coe' => 'coe', 'cricos_attendance' => 'cricos_attendance',
                'cricos_progress' => 'cricos_progress', 'cricos_events' => 'cricos_events',
                'cricos_scv' => 'cricos_scv', 'cricos_students' => 'cricos'] as $t => $key
        ) {
            $this->assertFalse($DB->record_exists('local_rtocompliance_' . $t, ['id' => $mine[$key]]), $t);
            $this->assertTrue($DB->record_exists('local_rtocompliance_' . $t, ['id' => $theirs[$key]]), $t);
        }
    }
}
