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

namespace local_rtocompliance;

use backup;
use backup_controller;
use restore_controller;
use restore_dbops;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/local/rtocompliance/backup/moodle2/backup_local_rtocompliance_plugin.class.php');
require_once($CFG->dirroot . '/local/rtocompliance/backup/moodle2/restore_local_rtocompliance_plugin.class.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\backup_local_rtocompliance_plugin::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_local_rtocompliance_plugin::class)]
/**
 * Tests course backup and restore of RTO Compliance course data.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_local_rtocompliance_plugin
 * @covers     \restore_local_rtocompliance_plugin
 */
final class backup_restore_test extends \advanced_testcase {
    /**
     * Create a course with RTO Compliance data and return the ids.
     *
     * @return array [course, user, student profile id]
     */
    private function make_course(): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        $now = time();
        $sid = $DB->insert_record('local_rtocompliance_students', (object)[
            'userid' => $user->id, 'firstname' => 'Ada', 'lastname' => 'Lovelace',
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        $DB->insert_record('local_rtocompliance_courses', (object)[
            'courseid' => $course->id, 'nationallyrecognised' => 1, 'qualificationcode' => 'BSB30120',
            'qualificationname' => 'Certificate III in Business', 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $DB->insert_record('local_rtocompliance_course_map', (object)[
            'courseid' => $course->id, 'categoryid' => $course->category, 'qualcode' => 'BSB30120',
            'unitcode' => 'BSBWHS211', 'source' => 'manual', 'confirmed' => 1,
            'timecreated' => $now, 'timemodified' => $now, 'usermodified' => 0,
        ]);
        $DB->insert_record('local_rtocompliance_enrolments', (object)[
            'studentid' => $sid, 'courseid' => $course->id, 'unitcode' => 'BSBWHS211', 'unitname' => 'WHS',
            'outcomeidentifier' => '20', 'deliverymode' => 'YNN', 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $DB->insert_record('local_rtocompliance_fees', (object)[
            'studentid' => $sid, 'userid' => $user->id, 'courseid' => $course->id, 'feetype' => 'tuition',
            'amount' => 100, 'paymentdate' => $now, 'timecreated' => $now, 'timemodified' => $now, 'createdby' => 0,
        ]);
        return [$course, $user, $sid];
    }

    /**
     * Back up a course and restore it into a new course.
     *
     * @param int $courseid
     * @param bool $users Whether to include user data.
     * @return int New course id.
     */
    private function backup_and_restore(int $courseid, bool $users): int {
        global $USER, $CFG;
        $CFG->backup_file_logger_level = backup::LOG_NONE;
        // MODE_IMPORT keeps the backup in the temp directory for the restore below.
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $courseid,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($users);
        $bc->execute_plan();
        $backupid = $bc->get_backupid();
        $bc->destroy();

        $course = get_course($courseid);
        $newid = restore_dbops::create_new_course('Restored', 'RESTORED' . $courseid, $course->category);
        $rc = new restore_controller(
            $backupid,
            $newid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        if ($rc->get_plan()->setting_exists('users')) {
            $rc->get_plan()->get_setting('users')->set_value($users);
        }
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();
        return $newid;
    }

    /**
     * Course settings, the course map, results and fees come back with user data.
     */
    public function test_restore_with_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $user, $sid] = $this->make_course();

        $newid = $this->backup_and_restore($course->id, true);

        $this->assertEquals(
            'BSB30120',
            $DB->get_field('local_rtocompliance_courses', 'qualificationcode', ['courseid' => $newid])
        );
        $this->assertEquals(
            'BSBWHS211',
            $DB->get_field('local_rtocompliance_course_map', 'unitcode', ['courseid' => $newid])
        );
        $enrolment = $DB->get_record('local_rtocompliance_enrolments', ['courseid' => $newid], '*', MUST_EXIST);
        $this->assertEquals($sid, $enrolment->studentid);
        $this->assertEquals('20', $enrolment->outcomeidentifier);
        $fee = $DB->get_record('local_rtocompliance_fees', ['courseid' => $newid], '*', MUST_EXIST);
        $this->assertEquals($user->id, $fee->userid);
        $this->assertEquals(100, (float)$fee->amount);
    }

    /**
     * Without user data only the course settings and course map are restored.
     */
    public function test_restore_without_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course] = $this->make_course();

        $newid = $this->backup_and_restore($course->id, false);

        $this->assertTrue($DB->record_exists('local_rtocompliance_courses', ['courseid' => $newid]));
        $this->assertTrue($DB->record_exists('local_rtocompliance_course_map', ['courseid' => $newid]));
        $this->assertFalse($DB->record_exists('local_rtocompliance_enrolments', ['courseid' => $newid]));
        $this->assertFalse($DB->record_exists('local_rtocompliance_fees', ['courseid' => $newid]));
    }
}
