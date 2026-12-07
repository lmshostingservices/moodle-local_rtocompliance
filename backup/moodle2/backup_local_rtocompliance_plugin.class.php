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
 * Backup support for RTO Compliance course data.
 *
 * Course settings (national recognition, qualification, CRICOS) and the course to
 * qualification map are always included. Learner data (AVETMISS enrolment results and
 * fee records) is included only when the backup includes user data.
 *
 * Not backed up, on purpose: local_rtocompliance_enrol_rollback and
 * local_rtocompliance_foe_pending hold the temporary state of one data-import run
 * (enrolment instance ids, batch ids) and mean nothing outside that run on that site.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_local_rtocompliance_plugin extends backup_local_plugin {
    /**
     * Define the course-level structure.
     *
     * @return backup_plugin_element
     */
    protected function define_course_plugin_structure() {
        $userinfo = $this->get_setting_value('users');

        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);

        $settings = new backup_nested_element('coursesettings', ['id'], [
            'nationallyrecognised', 'qualificationcode', 'qualificationname', 'nominalhours',
            'cricosregistered', 'cricoscode', 'timecreated', 'timemodified',
        ]);
        $maps = new backup_nested_element('coursemaps');
        $map = new backup_nested_element('coursemap', ['id'], [
            'categoryid', 'qualcode', 'unitcode', 'source', 'confirmed', 'timecreated', 'timemodified',
            'usermodified',
        ]);
        $enrolments = new backup_nested_element('enrolments');
        $enrolment = new backup_nested_element('enrolment', ['id'], [
            'studentuserid',
            'programid', 'programcode', 'programname', 'subjectid', 'unitcode', 'unitname',
            'activitystartdate', 'activityenddate', 'scheduledhours', 'outcomeidentifier', 'manualoutcome',
            'deliverymode', 'fundingsourcenat', 'fundingsourcestate', 'trainingcontractid',
            'concessionstatus', 'purchasingcontract1', 'purchasingcontract2', 'purchasingcontract3',
            'deliverylocationid', 'vetflag', 'vetinschoolsflag', 'commencingprogramid',
            'programcompletedyear', 'programoutcome', 'tuitionfee', 'feecharged', 'feeexemption',
            'govtcontribution', 'purchasedfrom', 'supersededfrom', 'assessoruserid', 'assessmentdate',
            'status', 'holduntil', 'holdreason', 'validationerrors', 'exportedinnat', 'timecreated',
            'timemodified', 'prerpldeliverymode', 'prerplscheduledhours',
        ]);
        $fees = new backup_nested_element('fees');
        $fee = new backup_nested_element('fee', ['id'], [
            'userid', 'qualificationcode', 'feetype', 'description', 'amount', 'paymentdate',
            'paymentmethod', 'receiptref', 'isprotected', 'protectionmethod', 'thresholdalert',
            'runningtotal', 'refunded', 'refunddate', 'refundamount', 'notes', 'timecreated', 'timemodified',
            'createdby',
        ]);

        $wrapper->add_child($settings);
        $wrapper->add_child($maps);
        $maps->add_child($map);
        $wrapper->add_child($enrolments);
        $enrolments->add_child($enrolment);
        $wrapper->add_child($fees);
        $fees->add_child($fee);

        $settings->set_source_table('local_rtocompliance_courses', ['courseid' => backup::VAR_COURSEID]);
        $map->set_source_table('local_rtocompliance_course_map', ['courseid' => backup::VAR_COURSEID]);

        if ($userinfo) {
            $enrolment->set_source_sql(
                'SELECT e.*, s.userid AS studentuserid
                   FROM {local_rtocompliance_enrolments} e
                   JOIN {local_rtocompliance_students} s ON s.id = e.studentid
                  WHERE e.courseid = ?',
                [backup::VAR_COURSEID]
            );
            $fee->set_source_table('local_rtocompliance_fees', ['courseid' => backup::VAR_COURSEID]);
        }

        $map->annotate_ids('user', 'usermodified');
        $enrolment->annotate_ids('user', 'studentuserid');
        $enrolment->annotate_ids('user', 'assessoruserid');
        $fee->annotate_ids('user', 'userid');
        $fee->annotate_ids('user', 'createdby');

        return $plugin;
    }
}
