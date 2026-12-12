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
 * Privacy metadata tests.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use local_rtocompliance\privacy\provider;

/**
 * Checks that every table and user field is declared in the privacy metadata.
 *
 * @package    local_rtocompliance
 * @category   test
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_rtocompliance\privacy\provider
 */
final class privacy_metadata_test extends \advanced_testcase {

    /**
     * The declared tables and fields.
     *
     * @return array table => list of field names
     */
    private function declared(): array {
        $collection = provider::get_metadata(new collection('local_rtocompliance'));
        $tables = [];
        foreach ($collection->get_collection() as $item) {
            if ($item instanceof database_table) {
                $tables[$item->get_name()] = array_keys($item->get_privacy_fields());
            }
        }
        return $tables;
    }

    /**
     * Every user-id style field in install.xml is declared, and every declared
     * field and language string exists.
     */
    public function test_every_user_field_is_declared(): void {
        global $CFG;
        $declared = $this->declared();
        $xml = simplexml_load_file($CFG->dirroot . '/local/rtocompliance/db/install.xml');
        $pattern = '/^(userid|requestedby|createdby|modifiedby|usermodified|targetuserid|'
            . 'acknowledgedby|resolvedby|revieweruserid|appellantuserid|assessoruserid|uploaderid|'
            . 'recordedby|overriddenby|responsibleuserid|managervalidatedby|managersignoffby|'
            . 'issuedby|exportedby|approvedby|verifiedby|setby|completedby|reportedby|reviewedby|'
            . 'respondentid|complainantuserid|relatedtrainerid|submittedby|assignedto)$/';
        foreach ($xml->TABLES->TABLE as $table) {
            $name = (string)$table['NAME'];
            foreach ($table->FIELDS->FIELD as $field) {
                $fieldname = (string)$field['NAME'];
                if (!preg_match($pattern, $fieldname)) {
                    continue;
                }
                $this->assertArrayHasKey($name, $declared, "$name.$fieldname is not declared");
                $this->assertContains($fieldname, $declared[$name], "$name.$fieldname is not declared");
            }
        }
        $sm = get_string_manager();
        foreach ($declared as $name => $fields) {
            $nodes = $xml->xpath("//TABLE[@NAME='$name']/FIELDS/FIELD") ?: [];
            if (!$nodes) {
                // Tables that only exist on sites upgraded from older releases.
                continue;
            }
            $columns = [];
            foreach ($nodes as $node) {
                $columns[] = (string)$node['NAME'];
            }
            foreach ($fields as $field) {
                $this->assertContains($field, $columns, "$name.$field does not exist");
                $short = str_replace('local_rtocompliance_', '', $name);
                $this->assertTrue($sm->string_exists("privacy:metadata:$short:$field", 'local_rtocompliance'));
            }
        }
    }
}
