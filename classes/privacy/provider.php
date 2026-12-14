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
 * RTO Compliance plugin - privacy provider.
 *
 * PRIVACY-COMPLETE (v6.3.28): the provider previously declared 11 of the plugin's
 * tables and deleted from 8. A seeded-user test showed an erasure request left 28
 * tables still holding the person's data - suitability assessments, declarations,
 * uploaded documents, support notes, fees, SoA snapshots, audit rows and more.
 *
 * Every table is now classified, and the classification decides what happens:
 *
 *   SUBJECT     the person IS the record (their student profile, their certificate,
 *               their complaint). Declared, exported and DELETED on erasure.
 *
 *   FOREIGN KEY reached from a subject record through studentid / trainerid /
 *               suitabilityid. Declared, exported and DELETED with its parent.
 *
 *   AUTHORSHIP  the person merely ACTED on someone else\'s compliance record - the
 *               "created by" stamp on a third-party arrangement, the "approved by" on
 *               a TAS. Declared and exported, but RETAINED: deleting another person\'s
 *               compliance record because the staff member who typed it exercised
 *               erasure would destroy evidence the RTO is legally required to keep
 *               under the Standards for RTOs and the NVETR Act. Retention here rests
 *               on that legal obligation, and the field identifies a staff action
 *               rather than describing the staff member.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_rtocompliance\local\saved_views;

class provider implements \core_privacy\local\metadata\provider, \core_privacy\local\request\core_userlist_provider, \core_privacy\local\request\plugin\provider, \core_privacy\local\request\user_preference_provider {
    /**
     * Tables where the person IS the record. Deleted on erasure.
     *
     * @return array table => list of columns holding a Moodle user id
     */
    protected static function subject_tables(): array {
        return [
            'local_rtocompliance_students' => ['userid'],
            'local_rtocompliance_trainers' => ['userid'],
            'local_rtocompliance_certs' => ['userid'],
            'local_rtocompliance_surveys' => ['respondentid'],
            'local_rtocompliance_log' => ['userid', 'targetuserid'],
            'local_rtocompliance_audit' => ['userid'],
            'local_rtocompliance_ai_alerts' => ['targetuserid'],
            'local_rtocompliance_cricos_students' => ['userid'],
            'local_rtocompliance_complaints' => ['complainantuserid'],
            'local_rtocompliance_appeals' => ['appellantuserid'],
            'local_rtocompliance_fees' => ['userid'],
            'local_rtocompliance_supportnotes' => ['userid'],
            'local_rtocompliance_validators' => ['userid'],
            'local_rtocompliance_suitability' => ['userid'],
            'local_rtocompliance_declarations' => ['userid'],
            'local_rtocompliance_soa_snapshot' => ['userid'],
            'local_rtocompliance_student_docs' => ['userid'],
            'local_rtocompliance_enrol_rollback' => ['userid'],
            'local_rtocompliance_foe_pending' => ['userid'],
            'local_rtocompliance_recov_candidate' => ['userid'],
            'local_rtocompliance_recov_action' => ['userid'],
        ];
    }

    /**
     * Tables recording that the person ACTED on someone else\'s compliance record.
     * Declared and exported, but retained on erasure - see the class docblock.
     *
     * @return array table => list of columns holding a Moodle user id
     */
    protected static function authorship_tables(): array {
        return [
            'local_rtocompliance_supervision' => ['createdby'],
            'local_rtocompliance_cricos_scv' => ['approvedby'],
            'local_rtocompliance_cricos_progress' => ['reviewedby'],
            'local_rtocompliance_improvements' => ['createdby'],
            'local_rtocompliance_thirdparty' => ['createdby'],
            'local_rtocompliance_govpersons' => ['createdby'],
            'local_rtocompliance_materialchanges' => ['createdby'],
            'local_rtocompliance_adc' => ['createdby'],
            'local_rtocompliance_insurance' => ['createdby'],
            'local_rtocompliance_transitions' => ['createdby'],
            'local_rtocompliance_validations' => ['createdby'],
            // NOTE: tas.approvedby is a varchar holding the approver's NAME, not a user
            // id - it is declared through metadata_only_columns() instead. Treating it
            // as a user id made PostgreSQL refuse the discovery query outright
            // ("operator does not exist: character varying > integer").
            'local_rtocompliance_tas' => ['createdby'],
            'local_rtocompliance_tas_consult' => ['createdby'],
            'local_rtocompliance_qualbuilder' => ['createdby'],
            // PROGRAM-RECOGNITION (v6.3.36): setby records WHO decided that a program
            // is or is not nationally recognised. The decision is an audit trail an
            // ASQA auditor may ask about, so it is authorship, not subject data - the
            // table holds no student information at all.
            'local_rtocompliance_recognition' => ['setby'],
            'local_rtocompliance_certtmpl' => ['createdby', 'approvedby'],
            'local_rtocompliance_exports' => ['exportedby'],
            'local_rtocompliance_cricos_events' => ['reportedby'],
            'local_rtocompliance_deadlines' => ['completedby'],
            'local_rtocompliance_course_map' => ['usermodified'],
            // MMRT-166 round 3: requestedby records which staff member ran an AI survey
            // analysis. The analysis describes the whole RTO, not the person, so it is
            // exported and retained like any other authorship stamp.
            'local_rtocompliance_ai_survey' => ['requestedby'],
        ];
    }

    /**
     * Tables reached from a subject record through a foreign key. Deleted with it.
     *
     * @return array table => ['column' => fk column, 'via' => parent table]
     */
    protected static function foreignkey_tables(): array {
        return [
            'local_rtocompliance_enrolments' => ['column' => 'studentid', 'via' => 'local_rtocompliance_students'],
            'local_rtocompliance_usilog' => ['column' => 'studentid', 'via' => 'local_rtocompliance_students'],
            'local_rtocompliance_autocerts' => ['column' => 'studentid', 'via' => 'local_rtocompliance_students'],
            'local_rtocompliance_rpl' => ['column' => 'studentid', 'via' => 'local_rtocompliance_students'],
            'local_rtocompliance_trainer_currency' => ['column' => 'trainerid', 'via' => 'local_rtocompliance_trainers'],
            'local_rtocompliance_trainer_voccomp' => ['column' => 'trainerid', 'via' => 'local_rtocompliance_trainers'],
            'local_rtocompliance_tas_trainers' => ['column' => 'trainerid', 'via' => 'local_rtocompliance_trainers'],
            'local_rtocompliance_suitability_answers' => ['column' => 'suitabilityid', 'via' => 'local_rtocompliance_suitability'],
        ];
    }

    /**
     * Columns that name a person but must not drive discovery or erasure.
     *
     * Two kinds live here:
     *
     *   - the value is not a user id at all. tas.approvedby is a varchar holding the
     *     approver's typed name, so there is nothing to match a user against.
     *   - the value IS a user id, but it is a staff member's stamp on a record that
     *     belongs to SOMEONE ELSE (who issued this student's certificate, who granted
     *     this student's USI exemption, who verified this trainer's currency). Erasing
     *     the staff member must not take the student's certificate with it, and the
     *     record itself is already erased with its own subject.
     *
     * They are declared so the site's privacy registry is honest about them; they are
     * simply not used to find or delete anyone.
     *
     * @return array table => list of columns
     */
    protected static function metadata_only_columns(): array {
        return [
            'local_rtocompliance_students' => ['usiexemptby'],
            'local_rtocompliance_certs' => ['issuedby'],
            'local_rtocompliance_soa_snapshot' => ['issuedby'],
            'local_rtocompliance_complaints' => ['assignedto', 'createdby', 'modifiedby', 'acknowledgedby',
                'relatedtrainerid'],
            'local_rtocompliance_adc' => ['submittedby'],
            'local_rtocompliance_fees' => ['createdby'],
            'local_rtocompliance_validators' => ['createdby'],
            'local_rtocompliance_trainer_currency' => ['verifiedby'],
            'local_rtocompliance_trainer_voccomp' => ['verifiedby'],
            'local_rtocompliance_supervision' => ['trainerid', 'managervalidatedby'],
            'local_rtocompliance_suitability' => ['trainerid', 'overriddenby', 'lln_assessor'],
            // MMRT-166 round 3: staff stamps and named people on records that belong to
            // someone else. Declared so the registry lists every field naming a person.
            'local_rtocompliance_enrolments' => ['assessoruserid'],
            'local_rtocompliance_trainers' => ['managersignoffby'],
            'local_rtocompliance_ai_alerts' => ['acknowledgedby', 'resolvedby'],
            'local_rtocompliance_appeals' => ['createdby', 'revieweruserid', 'appellantname', 'appellantemail',
                'appellantphone'],
            'local_rtocompliance_improvements' => ['responsibleuserid'],
            'local_rtocompliance_supportnotes' => ['recordedby'],
            'local_rtocompliance_tas' => ['approvedby', 'aireviewedby'],
            'local_rtocompliance_rpl' => ['assessoruserid', 'assessorname'],
            'local_rtocompliance_student_docs' => ['uploaderid'],
        ];
    }

    /**
     * Extra links from a subject table back to the student record.
     *
     * These tables are already subject tables through their own userid, but they also
     * carry a studentid. A row written with only the studentid set - which the CRICOS,
     * fees and support-note screens can do - would otherwise survive an erasure that
     * matched on userid alone.
     *
     * @return array table => column holding local_rtocompliance_students.id
     */
    protected static function secondary_student_links(): array {
        return [
            'local_rtocompliance_cricos_students' => 'studentid',
            'local_rtocompliance_fees' => 'studentid',
            'local_rtocompliance_supportnotes' => 'studentid',
        ];
    }

    /**
     * Tables holding a CRICOS student's own records, linked only through the CRICOS
     * student record (local_rtocompliance_cricos_students.id) or through a CoE.
     *
     * These rows describe the overseas student - their CoE, weekly attendance with
     * free-text notes, course-progress reviews, reportable events and course
     * variations - so they are exported and deleted with that student. Some also
     * carry a staff stamp (reviewedby, reportedby, approvedby); that stamp is
     * declared through authorship_tables() and does not stop the student's erasure.
     *
     * @return array table => ['column' => link column, 'via' => 'cricos_students'|'cricos_coe']
     */
    protected static function cricos_child_tables(): array {
        return [
            'local_rtocompliance_cricos_coe' => ['column' => 'cricosstudentid', 'via' => 'cricos_students'],
            'local_rtocompliance_cricos_attendance' => ['column' => 'cricosstudentid', 'via' => 'cricos_students'],
            'local_rtocompliance_cricos_progress' => ['column' => 'cricosstudentid', 'via' => 'cricos_students'],
            'local_rtocompliance_cricos_events' => ['column' => 'cricosstudentid', 'via' => 'cricos_students'],
            'local_rtocompliance_cricos_scv' => ['column' => 'coeid', 'via' => 'cricos_coe'],
        ];
    }

    /**
     * Ids of the CRICOS student records belonging to a set of Moodle users.
     *
     * A CRICOS record is found through its own userid or through the student record
     * it hangs off (studentid), because the CRICOS screens can write either.
     *
     * @param array $userids Moodle user ids.
     * @param array $studentids local_rtocompliance_students ids of the same users.
     * @return array CRICOS student ids.
     */
    protected static function cricos_student_ids(array $userids, array $studentids): array {
        global $DB;
        if (!$userids || !$DB->get_manager()->table_exists('local_rtocompliance_cricos_students')) {
            return [];
        }
        [$usql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'cu');
        $where = "userid $usql";
        if ($studentids) {
            [$ssql, $sparams] = $DB->get_in_or_equal($studentids, SQL_PARAMS_NAMED, 'cs');
            $where .= " OR studentid $ssql";
            $params += $sparams;
        }
        return array_map('intval', $DB->get_fieldset_select('local_rtocompliance_cricos_students', 'id', $where, $params));
    }

    /**
     * Rows of every CRICOS child table for a set of CRICOS student ids.
     *
     * @param array $cricosids CRICOS student ids.
     * @return array table => [id => row]
     */
    protected static function cricos_child_rows(array $cricosids): array {
        global $DB;
        $result = [];
        if (!$cricosids) {
            return $result;
        }
        $coeids = [];
        if ($DB->get_manager()->table_exists('local_rtocompliance_cricos_coe')) {
            [$insql, $params] = $DB->get_in_or_equal($cricosids, SQL_PARAMS_NAMED, 'cc');
            $coeids = $DB->get_fieldset_select('local_rtocompliance_cricos_coe', 'id', "cricosstudentid $insql", $params);
        }
        foreach (self::cricos_child_tables() as $table => $link) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $ids = $link['via'] === 'cricos_coe' ? $coeids : $cricosids;
            if (!$ids) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'cr');
            $result[$table] = $DB->get_records_select($table, $link['column'] . ' ' . $insql, $params);
        }
        return $result;
    }

    /**
     * File areas holding personal uploads, and the table whose id is the itemid.
     *
     * Every area listed here is purged when the rows of its owning table go. Areas
     * belonging to authorship tables (supervision_evidence, consultation_evidence)
     * are deliberately absent: those records are retained, so their attachments are
     * too. Areas holding no personal data (certificate9b, the certificate-template
     * branding areas) are absent for the same reason they are not declared - they
     * describe a site, not a person.
     *
     * @return array filearea => owning table
     */
    protected static function personal_file_areas(): array {
        return [
            'rpl_evidence' => 'local_rtocompliance_rpl',
            'ct_sourcecert' => 'local_rtocompliance_rpl',
            'student_doc' => 'local_rtocompliance_student_docs',
            'trainer_evidence' => 'local_rtocompliance_trainer_currency',
            'trainer_voccomp_evidence' => 'local_rtocompliance_trainer_voccomp',
        ];
    }

    /**
     * Describe every category of personal data this plugin stores or sends.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        // Version 6.3.14: the AI assistant sends the staff member\'s question to the
        // lms-labs.com broker, and - when "Let the assistant see this site\'s data" is on -
        // a short read-only summary of this site with it. Turning the setting off removes it.
        $collection->add_external_location_link(
            'lms_labs_assistant',
            [
                'question'  => 'privacy:metadata:assistant:question',
                'sitefacts' => 'privacy:metadata:assistant:sitefacts',
            ],
            'privacy:metadata:assistant'
        );

        // Bring your own AI: with the site's own AI chosen, AI requests go to that provider instead of LMS Labs.
        $collection->add_external_location_link(
            'byok_ai',
            ['prompt' => 'privacy:metadata:byok_ai:prompt'],
            'privacy:metadata:byok_ai'
        );

        // Version 6.8.5: AI drafting, survey analysis, methodology suggestions and student support
        // auto-fill go to the lms-labs.com platform when the site does not bring its own AI.
        $collection->add_external_location_link(
            'lms_labs_ai',
            ['prompt' => 'privacy:metadata:lms_labs_ai:prompt'],
            'privacy:metadata:lms_labs_ai'
        );

        // USI checks are brokered by the lms-labs.com platform, which holds the USI Registry
        // machine credential and passes the request to the Australian Government USI Registry.
        $collection->add_external_location_link(
            'usi_verification',
            [
                'usi'         => 'privacy:metadata:usi_verification:usi',
                'firstname'   => 'privacy:metadata:usi_verification:firstname',
                'lastname'    => 'privacy:metadata:usi_verification:lastname',
                'dateofbirth' => 'privacy:metadata:usi_verification:dateofbirth',
            ],
            'privacy:metadata:usi_verification'
        );

        // Issued certificates are published to the lms-labs.com certificate register so that
        // an employer can check a certificate's QR code or verification link.
        $collection->add_external_location_link(
            'certificate_registry',
            [
                'certnumber'        => 'privacy:metadata:certificate_registry:certnumber',
                'firstname'         => 'privacy:metadata:certificate_registry:firstname',
                'lastinitial'       => 'privacy:metadata:certificate_registry:lastinitial',
                'qualification'     => 'privacy:metadata:certificate_registry:qualification',
                'dates'             => 'privacy:metadata:certificate_registry:dates',
            ],
            'privacy:metadata:certificate_registry'
        );

        // An LLN assessment provider, only when an administrator sets up the LLN webhook.
        $collection->add_external_location_link(
            'lln_provider',
            [
                'userid'        => 'privacy:metadata:lln_provider:userid',
                'email'         => 'privacy:metadata:lln_provider:email',
                'fullname'      => 'privacy:metadata:lln_provider:fullname',
                'qualification' => 'privacy:metadata:lln_provider:qualification',
            ],
            'privacy:metadata:lln_provider'
        );

        // A Microsoft Teams channel, only when an administrator turns on Teams notifications.
        $collection->add_external_location_link(
            'teams_webhook',
            [
                'fullname'      => 'privacy:metadata:teams_webhook:fullname',
                'certnumber'    => 'privacy:metadata:teams_webhook:certnumber',
                'qualification' => 'privacy:metadata:teams_webhook:qualification',
            ],
            'privacy:metadata:teams_webhook'
        );

        // Every plugin table holding personal data, written out in full so the declaration
        // can be read without running the code. tests/privacy_metadata_test.php checks
        // that this list still matches the tables used for export and erasure below.
        $collection->add_database_table('local_rtocompliance_students', [
            'userid' => 'privacy:metadata:students:userid',
            'usiexemptby' => 'privacy:metadata:students:usiexemptby',
        ], 'privacy:metadata:students');
        $collection->add_database_table('local_rtocompliance_trainers', [
            'userid' => 'privacy:metadata:trainers:userid',
            'managersignoffby' => 'privacy:metadata:trainers:managersignoffby',
        ], 'privacy:metadata:trainers');
        $collection->add_database_table('local_rtocompliance_certs', [
            'userid' => 'privacy:metadata:certs:userid',
            'issuedby' => 'privacy:metadata:certs:issuedby',
        ], 'privacy:metadata:certs');
        $collection->add_database_table('local_rtocompliance_surveys', [
            'respondentid' => 'privacy:metadata:surveys:respondentid',
        ], 'privacy:metadata:surveys');
        $collection->add_database_table('local_rtocompliance_log', [
            'userid' => 'privacy:metadata:log:userid',
            'targetuserid' => 'privacy:metadata:log:targetuserid',
        ], 'privacy:metadata:log');
        $collection->add_database_table('local_rtocompliance_audit', [
            'userid' => 'privacy:metadata:audit:userid',
        ], 'privacy:metadata:audit');
        $collection->add_database_table('local_rtocompliance_ai_alerts', [
            'targetuserid' => 'privacy:metadata:ai_alerts:targetuserid',
            'acknowledgedby' => 'privacy:metadata:ai_alerts:acknowledgedby',
            'resolvedby' => 'privacy:metadata:ai_alerts:resolvedby',
        ], 'privacy:metadata:ai_alerts');
        $collection->add_database_table('local_rtocompliance_cricos_students', [
            'userid' => 'privacy:metadata:cricos_students:userid',
            'studentid' => 'privacy:metadata:cricos_students:studentid',
        ], 'privacy:metadata:cricos_students');
        $collection->add_database_table('local_rtocompliance_complaints', [
            'complainantuserid' => 'privacy:metadata:complaints:complainantuserid',
            'assignedto' => 'privacy:metadata:complaints:assignedto',
            'createdby' => 'privacy:metadata:complaints:createdby',
            'modifiedby' => 'privacy:metadata:complaints:modifiedby',
            'acknowledgedby' => 'privacy:metadata:complaints:acknowledgedby',
            'relatedtrainerid' => 'privacy:metadata:complaints:relatedtrainerid',
        ], 'privacy:metadata:complaints');
        $collection->add_database_table('local_rtocompliance_appeals', [
            'appellantuserid' => 'privacy:metadata:appeals:appellantuserid',
            'createdby' => 'privacy:metadata:appeals:createdby',
            'revieweruserid' => 'privacy:metadata:appeals:revieweruserid',
            'appellantname' => 'privacy:metadata:appeals:appellantname',
            'appellantemail' => 'privacy:metadata:appeals:appellantemail',
            'appellantphone' => 'privacy:metadata:appeals:appellantphone',
        ], 'privacy:metadata:appeals');
        $collection->add_database_table('local_rtocompliance_fees', [
            'userid' => 'privacy:metadata:fees:userid',
            'createdby' => 'privacy:metadata:fees:createdby',
            'studentid' => 'privacy:metadata:fees:studentid',
        ], 'privacy:metadata:fees');
        $collection->add_database_table('local_rtocompliance_supportnotes', [
            'userid' => 'privacy:metadata:supportnotes:userid',
            'recordedby' => 'privacy:metadata:supportnotes:recordedby',
            'studentid' => 'privacy:metadata:supportnotes:studentid',
        ], 'privacy:metadata:supportnotes');
        $collection->add_database_table('local_rtocompliance_validators', [
            'userid' => 'privacy:metadata:validators:userid',
            'createdby' => 'privacy:metadata:validators:createdby',
        ], 'privacy:metadata:validators');
        $collection->add_database_table('local_rtocompliance_suitability', [
            'userid' => 'privacy:metadata:suitability:userid',
            'trainerid' => 'privacy:metadata:suitability:trainerid',
            'overriddenby' => 'privacy:metadata:suitability:overriddenby',
            'lln_assessor' => 'privacy:metadata:suitability:lln_assessor',
        ], 'privacy:metadata:suitability');
        $collection->add_database_table('local_rtocompliance_declarations', [
            'userid' => 'privacy:metadata:declarations:userid',
        ], 'privacy:metadata:declarations');
        $collection->add_database_table('local_rtocompliance_soa_snapshot', [
            'userid' => 'privacy:metadata:soa_snapshot:userid',
            'issuedby' => 'privacy:metadata:soa_snapshot:issuedby',
        ], 'privacy:metadata:soa_snapshot');
        $collection->add_database_table('local_rtocompliance_student_docs', [
            'userid' => 'privacy:metadata:student_docs:userid',
            'uploaderid' => 'privacy:metadata:student_docs:uploaderid',
        ], 'privacy:metadata:student_docs');
        $collection->add_database_table('local_rtocompliance_enrol_rollback', [
            'userid' => 'privacy:metadata:enrol_rollback:userid',
        ], 'privacy:metadata:enrol_rollback');
        $collection->add_database_table('local_rtocompliance_foe_pending', [
            'userid' => 'privacy:metadata:foe_pending:userid',
        ], 'privacy:metadata:foe_pending');
        $collection->add_database_table('local_rtocompliance_recov_candidate', [
            'userid' => 'privacy:metadata:recov_candidate:userid',
        ], 'privacy:metadata:recov_candidate');
        $collection->add_database_table('local_rtocompliance_recov_action', [
            'userid' => 'privacy:metadata:recov_action:userid',
        ], 'privacy:metadata:recov_action');
        $collection->add_database_table('local_rtocompliance_supervision', [
            'createdby' => 'privacy:metadata:supervision:createdby',
            'trainerid' => 'privacy:metadata:supervision:trainerid',
            'managervalidatedby' => 'privacy:metadata:supervision:managervalidatedby',
        ], 'privacy:metadata:supervision');
        $collection->add_database_table('local_rtocompliance_cricos_scv', [
            'approvedby' => 'privacy:metadata:cricos_scv:approvedby',
            'coeid' => 'privacy:metadata:cricos_scv:coeid',
        ], 'privacy:metadata:cricos_scv');
        $collection->add_database_table('local_rtocompliance_cricos_progress', [
            'reviewedby' => 'privacy:metadata:cricos_progress:reviewedby',
            'cricosstudentid' => 'privacy:metadata:cricos_progress:cricosstudentid',
        ], 'privacy:metadata:cricos_progress');
        $collection->add_database_table('local_rtocompliance_improvements', [
            'createdby' => 'privacy:metadata:improvements:createdby',
            'responsibleuserid' => 'privacy:metadata:improvements:responsibleuserid',
        ], 'privacy:metadata:improvements');
        $collection->add_database_table('local_rtocompliance_thirdparty', [
            'createdby' => 'privacy:metadata:thirdparty:createdby',
        ], 'privacy:metadata:thirdparty');
        $collection->add_database_table('local_rtocompliance_govpersons', [
            'createdby' => 'privacy:metadata:govpersons:createdby',
        ], 'privacy:metadata:govpersons');
        $collection->add_database_table('local_rtocompliance_materialchanges', [
            'createdby' => 'privacy:metadata:materialchanges:createdby',
        ], 'privacy:metadata:materialchanges');
        $collection->add_database_table('local_rtocompliance_adc', [
            'createdby' => 'privacy:metadata:adc:createdby',
            'submittedby' => 'privacy:metadata:adc:submittedby',
        ], 'privacy:metadata:adc');
        $collection->add_database_table('local_rtocompliance_insurance', [
            'createdby' => 'privacy:metadata:insurance:createdby',
        ], 'privacy:metadata:insurance');
        $collection->add_database_table('local_rtocompliance_transitions', [
            'createdby' => 'privacy:metadata:transitions:createdby',
        ], 'privacy:metadata:transitions');
        $collection->add_database_table('local_rtocompliance_validations', [
            'createdby' => 'privacy:metadata:validations:createdby',
        ], 'privacy:metadata:validations');
        $collection->add_database_table('local_rtocompliance_tas', [
            'createdby' => 'privacy:metadata:tas:createdby',
            'approvedby' => 'privacy:metadata:tas:approvedby',
            'aireviewedby' => 'privacy:metadata:tas:aireviewedby',
        ], 'privacy:metadata:tas');
        $collection->add_database_table('local_rtocompliance_tas_consult', [
            'createdby' => 'privacy:metadata:tas_consult:createdby',
        ], 'privacy:metadata:tas_consult');
        $collection->add_database_table('local_rtocompliance_qualbuilder', [
            'createdby' => 'privacy:metadata:qualbuilder:createdby',
        ], 'privacy:metadata:qualbuilder');
        $collection->add_database_table('local_rtocompliance_recognition', [
            'setby' => 'privacy:metadata:recognition:setby',
        ], 'privacy:metadata:recognition');
        $collection->add_database_table('local_rtocompliance_certtmpl', [
            'createdby' => 'privacy:metadata:certtmpl:createdby',
            'approvedby' => 'privacy:metadata:certtmpl:approvedby',
        ], 'privacy:metadata:certtmpl');
        $collection->add_database_table('local_rtocompliance_exports', [
            'exportedby' => 'privacy:metadata:exports:exportedby',
        ], 'privacy:metadata:exports');
        $collection->add_database_table('local_rtocompliance_cricos_events', [
            'reportedby' => 'privacy:metadata:cricos_events:reportedby',
            'cricosstudentid' => 'privacy:metadata:cricos_events:cricosstudentid',
        ], 'privacy:metadata:cricos_events');
        $collection->add_database_table('local_rtocompliance_deadlines', [
            'completedby' => 'privacy:metadata:deadlines:completedby',
        ], 'privacy:metadata:deadlines');
        $collection->add_database_table('local_rtocompliance_course_map', [
            'usermodified' => 'privacy:metadata:course_map:usermodified',
        ], 'privacy:metadata:course_map');
        $collection->add_database_table('local_rtocompliance_ai_survey', [
            'requestedby' => 'privacy:metadata:ai_survey:requestedby',
        ], 'privacy:metadata:ai_survey');
        $collection->add_database_table('local_rtocompliance_enrolments', [
            'studentid' => 'privacy:metadata:enrolments:studentid',
            'assessoruserid' => 'privacy:metadata:enrolments:assessoruserid',
        ], 'privacy:metadata:enrolments');
        $collection->add_database_table('local_rtocompliance_usilog', [
            'studentid' => 'privacy:metadata:usilog:studentid',
        ], 'privacy:metadata:usilog');
        $collection->add_database_table('local_rtocompliance_autocerts', [
            'studentid' => 'privacy:metadata:autocerts:studentid',
        ], 'privacy:metadata:autocerts');
        $collection->add_database_table('local_rtocompliance_rpl', [
            'studentid' => 'privacy:metadata:rpl:studentid',
            'assessoruserid' => 'privacy:metadata:rpl:assessoruserid',
            'assessorname' => 'privacy:metadata:rpl:assessorname',
        ], 'privacy:metadata:rpl');
        $collection->add_database_table('local_rtocompliance_trainer_currency', [
            'trainerid' => 'privacy:metadata:trainer_currency:trainerid',
            'verifiedby' => 'privacy:metadata:trainer_currency:verifiedby',
        ], 'privacy:metadata:trainer_currency');
        $collection->add_database_table('local_rtocompliance_trainer_voccomp', [
            'trainerid' => 'privacy:metadata:trainer_voccomp:trainerid',
            'verifiedby' => 'privacy:metadata:trainer_voccomp:verifiedby',
        ], 'privacy:metadata:trainer_voccomp');
        $collection->add_database_table('local_rtocompliance_tas_trainers', [
            'trainerid' => 'privacy:metadata:tas_trainers:trainerid',
        ], 'privacy:metadata:tas_trainers');
        $collection->add_database_table('local_rtocompliance_suitability_answers', [
            'suitabilityid' => 'privacy:metadata:suitability_answers:suitabilityid',
        ], 'privacy:metadata:suitability_answers');
        $collection->add_database_table('local_rtocompliance_cricos_coe', [
            'cricosstudentid' => 'privacy:metadata:cricos_coe:cricosstudentid',
        ], 'privacy:metadata:cricos_coe');
        $collection->add_database_table('local_rtocompliance_cricos_attendance', [
            'cricosstudentid' => 'privacy:metadata:cricos_attendance:cricosstudentid',
        ], 'privacy:metadata:cricos_attendance');

        // AVETMISS import staging: student details read from an uploaded NAT file before
        // they are matched to Moodle users. Rows are not linked to a user id, so they are
        // declared here and removed when the import they belong to is deleted.
        $collection->add_database_table('local_rtocompliance_avetmiss_student', [
            'firstname' => 'privacy:metadata:avetmiss_student:firstname',
            'familyname' => 'privacy:metadata:avetmiss_student:familyname',
            'email' => 'privacy:metadata:avetmiss_student:email',
            'phone' => 'privacy:metadata:avetmiss_student:phone',
            'dob' => 'privacy:metadata:avetmiss_student:dob',
            'usi' => 'privacy:metadata:avetmiss_student:usi',
            'postcode' => 'privacy:metadata:avetmiss_student:postcode',
        ], 'privacy:metadata:avetmiss_student');

        // RPL-FILE-ERASURE (v5.9.416): RPL evidence and credit-transfer source
        // certificates are stored as files against rpl records.
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');

        // SAVED-VIEWS (v6.3.32): a saved table view is a private user
        // preference, not a plugin table. The per-view and per-namespace
        // preference names carry a hash, so there is no single fixed name to
        // declare; the two families are declared here and the concrete rows
        // are enumerated at export and erasure time.
        $collection->add_user_preference(
            saved_views::VIEW_PREFERENCE_PREFIX . '*',
            'privacy:metadata:preference:savedviews'
        );
        $collection->add_user_preference(
            saved_views::MANIFEST_PREFERENCE_PREFIX . '*',
            'privacy:metadata:preference:savedviews'
        );
        // v6.4.8: the third family records WHICH view the user last applied in a
        // page/table namespace, so a chosen view survives a refresh and a logout.
        $collection->add_user_preference(
            saved_views::LAST_PREFERENCE_PREFIX . '*',
            'privacy:metadata:preference:savedviews'
        );

        return $collection;
    }

    /**
     * Every LIKE below matches a preference-name prefix that is full of
     * underscores - LIKE wildcards. sql_like() is used rather than a raw
     * "name LIKE :x" so the driver emits its own ESCAPE clause and the
     * escaped prefix cannot silently match unrelated preferences.
     *
     * @return array{0:string,1:array} SQL fragment and parameters.
     */
    protected static function saved_view_preference_like(): array {
        global $DB;
        $like = $DB->sql_like('name', ':savedviewprefix')
            . ' OR ' . $DB->sql_like('name', ':savedmanifestprefix')
            . ' OR ' . $DB->sql_like('name', ':savedlastprefix');
        return [$like, [
            'savedviewprefix' => $DB->sql_like_escape(saved_views::VIEW_PREFERENCE_PREFIX) . '%',
            'savedmanifestprefix' => $DB->sql_like_escape(saved_views::MANIFEST_PREFERENCE_PREFIX) . '%',
            'savedlastprefix' => $DB->sql_like_escape(saved_views::LAST_PREFERENCE_PREFIX) . '%',
        ]];
    }

    /**
     * Export this user\'s saved table-view preferences.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid) {
        foreach (saved_views::user_preference_names($userid) as $name) {
            $value = get_user_preferences($name, null, $userid);
            if ($value === null) {
                continue;
            }
            writer::export_user_preference(
                'local_rtocompliance',
                $name,
                $value,
                get_string('privacy:metadata:preference:savedviews', 'local_rtocompliance')
            );
        }
    }

    /**
     * Build the column => language-string map a table declaration needs.
     *
     * @param string $table
     * @param array $columns
     * @return array
     */
    protected static function field_map(string $table, array $columns): array {
        $short = str_replace('local_rtocompliance_', '', $table);
        $columns = array_unique(array_merge(
            $columns,
            self::metadata_only_columns()[$table] ?? [],
            isset(self::secondary_student_links()[$table])
                ? [self::secondary_student_links()[$table]] : [],
            isset(self::cricos_child_tables()[$table])
            ? [self::cricos_child_tables()[$table]['column']] : []
        ));
        $map = [];
        foreach ($columns as $column) {
            $map[$column] = 'privacy:metadata:' . $short . ':' . $column;
        }
        return $map;
    }

    /**
     * The language string summarising a table.
     *
     * @param string $table
     * @return string
     */
    protected static function summary_key(string $table): string {
        return 'privacy:metadata:' . str_replace('local_rtocompliance_', '', $table);
    }

    /**
     * This plugin stores its data at system level only.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_system_context();
        return $contextlist;
    }

    /**
     * Everyone who has data in the system context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        global $DB;
        $context = $userlist->get_context();
        if ($context->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        foreach (self::subject_tables() as $table => $columns) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            foreach ($columns as $column) {
                $userlist->add_from_sql(
                    $column,
                    "SELECT DISTINCT $column FROM {" . $table . "} WHERE $column IS NOT NULL AND $column > 0",
                    []
                );
            }
        }
        foreach (self::authorship_tables() as $table => $columns) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            foreach ($columns as $column) {
                $userlist->add_from_sql(
                    $column,
                    "SELECT DISTINCT $column FROM {" . $table . "} WHERE $column IS NOT NULL AND $column > 0",
                    []
                );
            }
        }
        // SAVED-VIEWS (v6.3.32): a staff member whose only plugin data is a
        // saved table view still has data here and must appear in the list.
        [$savedlike, $savedparams] = self::saved_view_preference_like();
        $userlist->add_from_sql(
            'userid',
            "SELECT DISTINCT userid FROM {user_preferences} WHERE $savedlike",
            $savedparams
        );
    }

    /**
     * Export everything held about this user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }
        $user = $contextlist->get_user();
        $context = \context_system::instance();
        $root = get_string('pluginname', 'local_rtocompliance');

        foreach (self::subject_tables() as $table => $columns) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $rows = [];
            foreach ($columns as $column) {
                foreach ($DB->get_records($table, [$column => $user->id]) as $row) {
                    $rows[$row->id] = $row;
                }
            }
            self::export_rows($context, $root, $table, $rows);
        }

        foreach (self::foreignkey_tables() as $table => $link) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $parentids = self::parent_ids_for_user($link['via'], (int) $user->id);
            if (!$parentids) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal($parentids, SQL_PARAMS_NAMED, 'p');
            $rows = $DB->get_records_select($table, $link['column'] . ' ' . $insql, $params);
            self::export_rows($context, $root, $table, $rows);
        }

        // CRICOS records of this person, reached through their CRICOS student record.
        $studentids = self::parent_ids_for_user('local_rtocompliance_students', (int) $user->id);
        $cricosids = self::cricos_student_ids([(int) $user->id], $studentids);
        foreach (self::cricos_child_rows($cricosids) as $table => $rows) {
            self::export_rows($context, $root, $table, $rows);
        }

        // Authorship rows are exported too: the user is entitled to see the records
        // that carry their name, even though those records are retained.
        foreach (self::authorship_tables() as $table => $columns) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $rows = [];
            foreach ($columns as $column) {
                foreach ($DB->get_records($table, [$column => $user->id]) as $row) {
                    $rows[$row->id] = $row;
                }
            }
            self::export_rows($context, $root, $table, $rows, 'recorded_by_this_user');
        }
    }

    /**
     * Write one table\'s rows into the export.
     *
     * @param \context $context
     * @param string $root
     * @param string $table
     * @param array $rows
     * @param string|null $subfolder
     */
    protected static function export_rows(
        \context $context,
        string $root,
        string $table,
        array $rows,
        ?string $subfolder = null
    ) {
        if (!$rows) {
            return;
        }
        $short = str_replace('local_rtocompliance_', '', $table);
        $path = $subfolder === null ? [$root, $short] : [$root, $subfolder, $short];
        writer::with_context($context)->export_data(
            $path,
            (object) [$short => array_values($rows)]
        );

        // Anything the person uploaded against these rows travels with the export.
        $areas = array_keys(array_filter(self::personal_file_areas(), fn($t) => $t === $table));
        foreach ($areas as $area) {
            foreach (array_keys($rows) as $itemid) {
                writer::with_context($context)->export_area_files(
                    array_merge($path, [$area]),
                    'local_rtocompliance',
                    $area,
                    (int) $itemid
                );
            }
        }
    }

    /**
     * Ids of a user\'s parent records (student / trainer / suitability) for FK lookups.
     *
     * @param string $parenttable
     * @param int $userid
     * @return array
     */
    protected static function parent_ids_for_user(string $parenttable, int $userid): array {
        global $DB;
        if (!$DB->get_manager()->table_exists($parenttable)) {
            return [];
        }
        return $DB->get_fieldset_select($parenttable, 'id', 'userid = :uid', ['uid' => $userid]);
    }

    /**
     * Erase everything in the system context - every user, every subject table.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        // PRIVACY-COMPLETE (v6.3.28): this previously truncated only the log table.
        self::delete_all_personal_files();
        foreach (array_keys(self::cricos_child_tables()) as $table) {
            if ($DB->get_manager()->table_exists($table)) {
                $DB->delete_records($table);
            }
        }
        foreach (array_keys(self::secondary_student_links()) as $table) {
            if ($DB->get_manager()->table_exists($table)) {
                $DB->delete_records($table);
            }
        }
        foreach (array_keys(self::foreignkey_tables()) as $table) {
            if ($DB->get_manager()->table_exists($table)) {
                $DB->delete_records($table);
            }
        }
        foreach (array_keys(self::subject_tables()) as $table) {
            if ($DB->get_manager()->table_exists($table)) {
                $DB->delete_records($table);
            }
        }
        // SAVED-VIEWS (v6.3.32): these live in {user_preferences} at system
        // level, so purging the system context purges everyone\'s.
        [$savedlike, $savedparams] = self::saved_view_preference_like();
        $DB->delete_records_select('user_preferences', $savedlike, $savedparams);
    }

    /**
     * Erase one user\'s data.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        if (empty($contextlist->count())) {
            return;
        }
        // CONTEXT GATE (v6.3.32): every table this provider owns, and every
        // saved-view preference, is held at system context. If the Privacy API
        // approved some other context, this plugin has nothing to erase there -
        // erase nothing rather than treating a non-empty list as consent.
        $hassystem = false;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                $hassystem = true;
                break;
            }
        }
        if (!$hassystem) {
            return;
        }
        self::delete_for_userids([(int) $contextlist->get_user()->id]);
    }

    /**
     * Erase data for a set of users in one context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        if ($userlist->get_context()->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        $userids = array_map('intval', $userlist->get_userids());
        if ($userids) {
            self::delete_for_userids($userids);
        }
    }

    /**
     * The single erasure implementation used by both delete entry points.
     *
     * Order matters: foreign-key children are removed before the parent rows they
     * point at, otherwise the parent ids needed to find them are already gone.
     *
     * @param array $userids
     */
    protected static function delete_for_userids(array $userids) {
        global $DB;
        if (!$userids) {
            return;
        }
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');

        // 1. Parent ids, gathered before anything is deleted.
        $parents = [];
        foreach (
            ['local_rtocompliance_students', 'local_rtocompliance_trainers',
                  'local_rtocompliance_suitability'] as $parenttable
        ) {
            if (!$DB->get_manager()->table_exists($parenttable)) {
                $parents[$parenttable] = [];
                continue;
            }
            $parents[$parenttable] = $DB->get_fieldset_select(
                $parenttable,
                'id',
                "userid $usql",
                $uparams
            );
        }

        // 2. Uploaded personal files, found while the rows that own them still exist.
        // Files attached to a child table are keyed by that child row's own id, so
        // the ids have to be gathered before step 3 deletes the rows.
        foreach (array_unique(array_values(self::personal_file_areas())) as $owningtable) {
            if (!$DB->get_manager()->table_exists($owningtable)) {
                continue;
            }
            if (isset(self::subject_tables()[$owningtable])) {
                $itemids = $DB->get_fieldset_select($owningtable, 'id', "userid $usql", $uparams);
            } else if (isset(self::foreignkey_tables()[$owningtable])) {
                $link = self::foreignkey_tables()[$owningtable];
                $ids = $parents[$link['via']] ?? [];
                if (!$ids) {
                    continue;
                }
                [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'a');
                $itemids = $DB->get_fieldset_select(
                    $owningtable,
                    'id',
                    $link['column'] . ' ' . $insql,
                    $inparams
                );
            } else {
                continue;
            }
            self::delete_files_for_items($owningtable, $itemids);
        }

        // 3. Foreign-key children.
        foreach (self::foreignkey_tables() as $table => $link) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $ids = $parents[$link['via']] ?? [];
            if (!$ids) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'f');
            $DB->delete_records_select($table, $link['column'] . ' ' . $insql, $params);
        }

        // 4. CRICOS records (CoE, attendance, progress, events, variations), found
        // through the CRICOS student record before that record is deleted.
        $studentids = $parents['local_rtocompliance_students'] ?? [];
        $cricosids = self::cricos_student_ids($userids, $studentids);
        foreach (self::cricos_child_rows($cricosids) as $table => $rows) {
            if ($rows) {
                $DB->delete_records_list($table, 'id', array_keys($rows));
            }
        }

        // 5. Rows reachable only through the student id, before the student row goes.
        if ($studentids) {
            [$ssql, $sparams] = $DB->get_in_or_equal($studentids, SQL_PARAMS_NAMED, 'sl');
            foreach (self::secondary_student_links() as $table => $column) {
                if ($DB->get_manager()->table_exists($table)) {
                    $DB->delete_records_select($table, "$column $ssql", $sparams);
                }
            }
        }

        // 6. Subject rows.
        foreach (self::subject_tables() as $table => $columns) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            foreach ($columns as $column) {
                $DB->delete_records_select($table, "$column $usql", $uparams);
            }
        }

        // 7. Saved table views (v6.3.32). These are the erasing person\'s own
        // private display preferences, not somebody else\'s compliance record,
        // so they are SUBJECT data and go with the rest.
        foreach ($userids as $userid) {
            saved_views::delete_user_preferences((int) $userid);
        }

        // 8. Authorship rows are deliberately NOT deleted - see the class docblock.
    }

    /**
     * Purge the file areas attached to a set of rpl record ids.
     *
     * @param string $owningtable
     * @param array $itemids
     */
    protected static function delete_files_for_items(string $owningtable, array $itemids) {
        global $DB;
        if (!$itemids || !$DB->get_manager()->table_exists($owningtable)) {
            return;
        }
        $areas = array_keys(array_filter(
            self::personal_file_areas(),
            fn($t) => $t === $owningtable
        ));
        if (!$areas) {
            return;
        }
        $fs = get_file_storage();
        $sysctxid = \context_system::instance()->id;
        foreach ($itemids as $itemid) {
            foreach ($areas as $area) {
                $fs->delete_area_files($sysctxid, 'local_rtocompliance', $area, (int) $itemid);
            }
        }
    }

    /**
     * Purge every personal file area outright, for the whole-context erasure path.
     */
    protected static function delete_all_personal_files() {
        $fs = get_file_storage();
        $sysctxid = \context_system::instance()->id;
        foreach (array_keys(self::personal_file_areas()) as $area) {
            foreach (
                $fs->get_area_files(
                    $sysctxid,
                    'local_rtocompliance',
                    $area,
                    false,
                    'id',
                    false
                ) as $file
            ) {
                $file->delete();
            }
        }
    }
}
