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
 * Restore support for RTO Compliance course data.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_rtocompliance_plugin extends restore_local_plugin {
    /**
     * Paths handled at course level.
     *
     * @return restore_path_element[]
     */
    protected function define_course_plugin_structure() {
        $paths = [
            new restore_path_element('rtoc_coursesettings', $this->get_pathfor('/coursesettings')),
            new restore_path_element('rtoc_coursemap', $this->get_pathfor('/coursemaps/coursemap')),
        ];
        if ($this->get_setting_value('users')) {
            $paths[] = new restore_path_element('rtoc_enrolment', $this->get_pathfor('/enrolments/enrolment'));
            $paths[] = new restore_path_element('rtoc_fee', $this->get_pathfor('/fees/fee'));
        }
        return $paths;
    }

    /**
     * Restore the course settings row (one per course).
     *
     * @param array $data
     */
    public function process_rtoc_coursesettings($data) {
        global $DB;
        $data = (object)$data;
        $courseid = $this->task->get_courseid();
        unset($data->id);
        $data->courseid = $courseid;
        if ($existing = $DB->get_record('local_rtocompliance_courses', ['courseid' => $courseid])) {
            $data->id = $existing->id;
            $DB->update_record('local_rtocompliance_courses', $data);
        } else {
            $DB->insert_record('local_rtocompliance_courses', $data);
        }
    }

    /**
     * Restore the course to qualification map row (one per course).
     *
     * The category is kept only when it exists on this site.
     *
     * @param array $data
     */
    public function process_rtoc_coursemap($data) {
        global $DB;
        $data = (object)$data;
        unset($data->id);
        $data->courseid = $this->task->get_courseid();
        if (!empty($data->categoryid) && !$DB->record_exists('course_categories', ['id' => $data->categoryid])) {
            $data->categoryid = 0;
        }
        $data->usermodified = $this->get_mappingid('user', $data->usermodified, 0);
        if ($existing = $DB->get_record('local_rtocompliance_course_map', ['courseid' => $data->courseid])) {
            $data->id = $existing->id;
            $DB->update_record('local_rtocompliance_course_map', $data);
        } else {
            $DB->insert_record('local_rtocompliance_course_map', $data);
        }
    }

    /**
     * Restore an AVETMISS enrolment result.
     *
     * The learner's AVETMISS profile is site-level personal data and is not part of a
     * course backup, so a row is restored only when the learner already has a profile
     * on this site. Rows that would duplicate an existing result are skipped.
     *
     * @param array $data
     */
    public function process_rtoc_enrolment($data) {
        global $DB;
        $data = (object)$data;
        $userid = $this->get_mappingid('user', $data->studentuserid);
        if (!$userid) {
            return;
        }
        $studentid = $DB->get_field('local_rtocompliance_students', 'id', ['userid' => $userid]);
        if (!$studentid) {
            return;
        }
        $courseid = $this->task->get_courseid();
        if (
            $DB->record_exists(
                'local_rtocompliance_enrolments',
                ['studentid' => $studentid, 'courseid' => $courseid, 'unitcode' => $data->unitcode]
            )
        ) {
            return;
        }
        unset($data->id, $data->studentuserid);
        $data->studentid = $studentid;
        $data->courseid = $courseid;
        $data->assessoruserid = $this->get_mappingid('user', $data->assessoruserid, 0);
        $DB->insert_record('local_rtocompliance_enrolments', $data);
    }

    /**
     * Restore a fee record.
     *
     * @param array $data
     */
    public function process_rtoc_fee($data) {
        global $DB;
        $data = (object)$data;
        $userid = $this->get_mappingid('user', $data->userid);
        if (!$userid) {
            return;
        }
        unset($data->id);
        $data->userid = $userid;
        $data->courseid = $this->task->get_courseid();
        $data->studentid = (int)$DB->get_field('local_rtocompliance_students', 'id', ['userid' => $userid]);
        $data->createdby = $this->get_mappingid('user', $data->createdby, 0);
        $DB->insert_record('local_rtocompliance_fees', $data);
    }
}
