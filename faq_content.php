<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify it under the terms of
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * RTO Compliance plugin — FAQ content (single source of truth).
 *
 * 100 plain-English questions across 20 categories, written for a brand-new day-1 user.
 * Rendered by faq.php AND fed into the AI assistant's knowledge base, so the assistant is
 * automatically trained on every FAQ answer. Each item: q (question), a (answer, simple
 * language), page (optional plugin page-file the answer links to).
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * FAQ categories and their questions, answers and linked pages (text from the language pack).
 *
 * @return array List of ['cat' => string, 'icon' => string, 'items' => [['q','a','page'],...]]
 */
function local_rtocompliance_faq_data(): array {
    return [
        ['cat' => get_string('hfaq_gettingstarted_cat', 'local_rtocompliance'), 'icon' => 'rocket', 'items' => [
            [
                'q' => get_string('hfaq_gettingstarted_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_gettingstarted_1_a', 'local_rtocompliance'),
                'page' => 'index.php',
            ],
            [
                'q' => get_string('hfaq_gettingstarted_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_gettingstarted_2_a', 'local_rtocompliance'),
                'page' => 'how_it_works.php',
            ],
            [
                'q' => get_string('hfaq_gettingstarted_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_gettingstarted_3_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
            [
                'q' => get_string('hfaq_gettingstarted_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_gettingstarted_4_a', 'local_rtocompliance'),
                'page' => '',
            ],
            [
                'q' => get_string('hfaq_gettingstarted_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_gettingstarted_5_a', 'local_rtocompliance'),
                'page' => 'faq.php',
            ],
            [
                'q' => get_string('hfaq_gettingstarted_6_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_gettingstarted_6_a', 'local_rtocompliance'),
                'page' => '',
            ],
        ]],
        ['cat' => get_string('hfaq_qualificationsun_cat', 'local_rtocompliance'), 'icon' => 'award', 'items' => [
            [
                'q' => get_string('hfaq_qualificationsun_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_qualificationsun_1_a', 'local_rtocompliance'),
                'page' => 'qualbuilder.php',
            ],
            [
                'q' => get_string('hfaq_qualificationsun_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_qualificationsun_2_a', 'local_rtocompliance'),
                'page' => 'qualbuilder.php',
            ],
            [
                'q' => get_string('hfaq_qualificationsun_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_qualificationsun_3_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_semester.php',
            ],
            [
                'q' => get_string('hfaq_qualificationsun_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_qualificationsun_4_a', 'local_rtocompliance'),
                'page' => 'qualbuilder.php',
            ],
            [
                'q' => get_string('hfaq_qualificationsun_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_qualificationsun_5_a', 'local_rtocompliance'),
                'page' => 'qualbuilder.php',
            ],
        ]],
        ['cat' => get_string('hfaq_linkingmoodlecou_cat', 'local_rtocompliance'), 'icon' => 'link', 'items' => [
            [
                'q' => get_string('hfaq_linkingmoodlecou_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_linkingmoodlecou_1_a', 'local_rtocompliance'),
                'page' => 'course_map.php',
            ],
            [
                'q' => get_string('hfaq_linkingmoodlecou_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_linkingmoodlecou_2_a', 'local_rtocompliance'),
                'page' => 'course_map.php',
            ],
            [
                'q' => get_string('hfaq_linkingmoodlecou_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_linkingmoodlecou_3_a', 'local_rtocompliance'),
                'page' => 'course_map.php',
            ],
            [
                'q' => get_string('hfaq_linkingmoodlecou_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_linkingmoodlecou_4_a', 'local_rtocompliance'),
                'page' => 'course_map.php',
            ],
            [
                'q' => get_string('hfaq_linkingmoodlecou_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_linkingmoodlecou_5_a', 'local_rtocompliance'),
                'page' => 'course_map.php',
            ],
        ]],
        ['cat' => get_string('hfaq_studentsenrolmen_cat', 'local_rtocompliance'), 'icon' => 'users', 'items' => [
            [
                'q' => get_string('hfaq_studentsenrolmen_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_studentsenrolmen_1_a', 'local_rtocompliance'),
                'page' => 'students.php',
            ],
            [
                'q' => get_string('hfaq_studentsenrolmen_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_studentsenrolmen_2_a', 'local_rtocompliance'),
                'page' => 'student_enrolments.php',
            ],
            [
                'q' => get_string('hfaq_studentsenrolmen_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_studentsenrolmen_3_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_results.php',
            ],
            [
                'q' => get_string('hfaq_studentsenrolmen_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_studentsenrolmen_4_a', 'local_rtocompliance'),
                'page' => 'students.php',
            ],
            [
                'q' => get_string('hfaq_studentsenrolmen_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_studentsenrolmen_5_a', 'local_rtocompliance'),
                'page' => 'suitability_view.php',
            ],
        ]],
        ['cat' => get_string('hfaq_usiverification_cat', 'local_rtocompliance'), 'icon' => 'shield', 'items' => [
            [
                'q' => get_string('asst_q2', 'local_rtocompliance'),
                'a' => get_string('hfaq_usiverification_1_a', 'local_rtocompliance'),
                'page' => 'students.php',
            ],
            [
                'q' => get_string('hfaq_usiverification_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_usiverification_2_a', 'local_rtocompliance'),
                'page' => 'usi_settings.php',
            ],
            [
                'q' => get_string('hfaq_usiverification_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_usiverification_3_a', 'local_rtocompliance'),
                'page' => 'usi_settings.php',
            ],
            [
                'q' => get_string('hfaq_usiverification_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_usiverification_4_a', 'local_rtocompliance'),
                'page' => 'usi_settings.php',
            ],
            [
                'q' => get_string('hfaq_usiverification_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_usiverification_5_a', 'local_rtocompliance'),
                'page' => 'students.php',
            ],
            [
                'q' => get_string('hfaq_usiverification_6_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_usiverification_6_a', 'local_rtocompliance'),
                'page' => 'usi_settings.php',
            ],
        ]],
        ['cat' => get_string('hfaq_avetmissnatimpor_cat', 'local_rtocompliance'), 'icon' => 'upload', 'items' => [
            [
                'q' => get_string('hfaq_avetmissnatimpor_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_avetmissnatimpor_1_a', 'local_rtocompliance'),
                'page' => 'data_import.php',
            ],
            [
                'q' => get_string('hfaq_avetmissnatimpor_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_avetmissnatimpor_2_a', 'local_rtocompliance'),
                'page' => 'data_import.php',
            ],
            [
                'q' => get_string('hfaq_avetmissnatimpor_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_avetmissnatimpor_3_a', 'local_rtocompliance'),
                'page' => 'data_import.php',
            ],
            [
                'q' => get_string('hfaq_avetmissnatimpor_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_avetmissnatimpor_4_a', 'local_rtocompliance'),
                'page' => 'data_import.php',
            ],
            [
                'q' => get_string('hfaq_avetmissnatimpor_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_avetmissnatimpor_5_a', 'local_rtocompliance'),
                'page' => 'data_import.php',
            ],
        ]],
        ['cat' => get_string('hfaq_natexportreporti_cat', 'local_rtocompliance'), 'icon' => 'download', 'items' => [
            [
                'q' => get_string('hfaq_natexportreporti_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_natexportreporti_1_a', 'local_rtocompliance'),
                'page' => 'natexport.php',
            ],
            [
                'q' => get_string('hfaq_natexportreporti_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_natexportreporti_2_a', 'local_rtocompliance'),
                'page' => 'nat_validate.php',
            ],
            [
                'q' => get_string('hfaq_natexportreporti_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_natexportreporti_3_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
            [
                'q' => get_string('hfaq_natexportreporti_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_natexportreporti_4_a', 'local_rtocompliance'),
                'page' => 'nat_validate.php',
            ],
            [
                'q' => get_string('hfaq_natexportreporti_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_natexportreporti_5_a', 'local_rtocompliance'),
                'page' => 'reconcile.php',
            ],
        ]],
        ['cat' => get_string('hfaq_issuingcertifica_cat', 'local_rtocompliance'), 'icon' => 'certificate', 'items' => [
            [
                'q' => get_string('hfaq_issuingcertifica_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_1_a', 'local_rtocompliance'),
                'page' => 'generate_qual_certs.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_2_a', 'local_rtocompliance'),
                'page' => 'qual_cert_hub.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_3_a', 'local_rtocompliance'),
                'page' => 'qual_cert_hub.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_4_a', 'local_rtocompliance'),
                'page' => 'qual_cert_hub.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_5_a', 'local_rtocompliance'),
                'page' => 'qual_cert_hub.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_6_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_6_a', 'local_rtocompliance'),
                'page' => 'generate_qual_certs.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_7_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_7_a', 'local_rtocompliance'),
                'page' => 'generate_qual_certs.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_8_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_8_a', 'local_rtocompliance'),
                'page' => 'generate_course_certs.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_9_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_9_a', 'local_rtocompliance'),
                'page' => 'qual_cert_hub.php',
            ],
            [
                'q' => get_string('hfaq_issuingcertifica_10_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_issuingcertifica_10_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
        ]],
        ['cat' => get_string('hfaq_certificatetempl_cat', 'local_rtocompliance'), 'icon' => 'template', 'items' => [
            [
                'q' => get_string('hfaq_certificatetempl_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_certificatetempl_1_a', 'local_rtocompliance'),
                'page' => 'cert_templates.php',
            ],
            [
                'q' => get_string('hfaq_certificatetempl_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_certificatetempl_2_a', 'local_rtocompliance'),
                'page' => 'cert_templates.php',
            ],
            [
                'q' => get_string('hfaq_certificatetempl_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_certificatetempl_3_a', 'local_rtocompliance'),
                'page' => 'cert_test.php',
            ],
            [
                'q' => get_string('hfaq_certificatetempl_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_certificatetempl_4_a', 'local_rtocompliance'),
                'page' => 'cert_templates.php',
            ],
            [
                'q' => get_string('hfaq_certificatetempl_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_certificatetempl_5_a', 'local_rtocompliance'),
                'page' => 'cert_templates.php',
            ],
            [
                'q' => get_string('hfaq_certificatetempl_6_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_certificatetempl_6_a', 'local_rtocompliance'),
                'page' => 'cert_template_edit.php',
            ],
        ]],
        ['cat' => get_string('hfaq_statementsofatta_cat', 'local_rtocompliance'), 'icon' => 'document', 'items' => [
            [
                'q' => get_string('hfaq_statementsofatta_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_1_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_2_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_3_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_4_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_5_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_6_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_6_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_7_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_7_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_8_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_8_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_9_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_9_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_10_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_10_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
            [
                'q' => get_string('hfaq_statementsofatta_11_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statementsofatta_11_a', 'local_rtocompliance'),
                'page' => 'soa_issue.php',
            ],
        ]],
        ['cat' => get_string('hfaq_creditsbilling_cat', 'local_rtocompliance'), 'icon' => 'coin', 'items' => [
            [
                'q' => get_string('hfaq_creditsbilling_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_creditsbilling_1_a', 'local_rtocompliance'),
                'page' => 'ai_usage_report.php',
            ],
            [
                'q' => get_string('hfaq_creditsbilling_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_creditsbilling_2_a', 'local_rtocompliance'),
                'page' => 'ai_usage_report.php',
            ],
            [
                'q' => get_string('hfaq_creditsbilling_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_creditsbilling_3_a', 'local_rtocompliance'),
                'page' => 'ai_usage_report.php',
            ],
            [
                'q' => get_string('hfaq_creditsbilling_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_creditsbilling_4_a', 'local_rtocompliance'),
                'page' => 'qual_cert_hub.php',
            ],
            [
                'q' => get_string('hfaq_creditsbilling_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_creditsbilling_5_a', 'local_rtocompliance'),
                'page' => 'certificates.php',
            ],
        ]],
        ['cat' => get_string('hfaq_resultscompletio_cat', 'local_rtocompliance'), 'icon' => 'chart', 'items' => [
            [
                'q' => get_string('hfaq_resultscompletio_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_resultscompletio_1_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_results.php',
            ],
            [
                'q' => get_string('hfaq_resultscompletio_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_resultscompletio_2_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_results.php',
            ],
            [
                'q' => get_string('hfaq_resultscompletio_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_resultscompletio_3_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_results.php',
            ],
            [
                'q' => get_string('hfaq_resultscompletio_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_resultscompletio_4_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_results.php',
            ],
            [
                'q' => get_string('hfaq_resultscompletio_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_resultscompletio_5_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_results.php',
            ],
            [
                'q' => get_string('hfaq_resultscompletio_6_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_resultscompletio_6_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_results.php',
            ],
        ]],
        ['cat' => get_string('hfaq_rplcredittransfe_cat', 'local_rtocompliance'), 'icon' => 'transfer', 'items' => [
            [
                'q' => get_string('hfaq_rplcredittransfe_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_1_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_2_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_3_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_4_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_5_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_6_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_6_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_7_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_7_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_8_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_8_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_9_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_9_a', 'local_rtocompliance'),
                'page' => 'rpl.php',
            ],
            [
                'q' => get_string('hfaq_rplcredittransfe_10_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_rplcredittransfe_10_a', 'local_rtocompliance'),
                'page' => 'qualbuilder_results.php',
            ],
        ]],
        ['cat' => get_string('hfaq_trainersworkforc_cat', 'local_rtocompliance'), 'icon' => 'trainer', 'items' => [
            [
                'q' => get_string('hfaq_trainersworkforc_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainersworkforc_1_a', 'local_rtocompliance'),
                'page' => 'trainers.php',
            ],
            [
                'q' => get_string('hfaq_trainersworkforc_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainersworkforc_2_a', 'local_rtocompliance'),
                'page' => 'workforce_management.php',
            ],
            [
                'q' => get_string('hfaq_trainersworkforc_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainersworkforc_3_a', 'local_rtocompliance'),
                'page' => 'workforce_management.php',
            ],
            [
                'q' => get_string('hfaq_trainersworkforc_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainersworkforc_4_a', 'local_rtocompliance'),
                'page' => 'supervision.php',
            ],
            [
                'q' => get_string('hfaq_trainersworkforc_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainersworkforc_5_a', 'local_rtocompliance'),
                'page' => 'trainers.php',
            ],
        ]],
        ['cat' => get_string('hfaq_trainingstrategi_cat', 'local_rtocompliance'), 'icon' => 'strategy', 'items' => [
            [
                'q' => get_string('hfaq_trainingstrategi_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainingstrategi_1_a', 'local_rtocompliance'),
                'page' => 'tas.php',
            ],
            [
                'q' => get_string('hfaq_trainingstrategi_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainingstrategi_2_a', 'local_rtocompliance'),
                'page' => 'tas.php',
            ],
            [
                'q' => get_string('hfaq_trainingstrategi_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainingstrategi_3_a', 'local_rtocompliance'),
                'page' => 'tas_consultation.php',
            ],
            [
                'q' => get_string('hfaq_trainingstrategi_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainingstrategi_4_a', 'local_rtocompliance'),
                'page' => 'tas.php',
            ],
            [
                'q' => get_string('hfaq_trainingstrategi_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_trainingstrategi_5_a', 'local_rtocompliance'),
                'page' => 'tas.php',
            ],
        ]],
        ['cat' => get_string('hfaq_validationmodera_cat', 'local_rtocompliance'), 'icon' => 'check', 'items' => [
            [
                'q' => get_string('hfaq_validationmodera_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_validationmodera_1_a', 'local_rtocompliance'),
                'page' => 'validation.php',
            ],
            [
                'q' => get_string('hfaq_validationmodera_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_validationmodera_2_a', 'local_rtocompliance'),
                'page' => 'validation.php',
            ],
            [
                'q' => get_string('hfaq_validationmodera_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_validationmodera_3_a', 'local_rtocompliance'),
                'page' => 'validation.php',
            ],
            [
                'q' => get_string('hfaq_validationmodera_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_validationmodera_4_a', 'local_rtocompliance'),
                'page' => 'validation.php',
            ],
            [
                'q' => get_string('hfaq_validationmodera_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_validationmodera_5_a', 'local_rtocompliance'),
                'page' => 'validation.php',
            ],
        ]],
        ['cat' => get_string('hfaq_complaintsappeal_cat', 'local_rtocompliance'), 'icon' => 'feedback', 'items' => [
            [
                'q' => get_string('hfaq_complaintsappeal_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_complaintsappeal_1_a', 'local_rtocompliance'),
                'page' => 'complaints.php',
            ],
            [
                'q' => get_string('hfaq_complaintsappeal_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_complaintsappeal_2_a', 'local_rtocompliance'),
                'page' => 'complaints.php',
            ],
            [
                'q' => get_string('hfaq_complaintsappeal_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_complaintsappeal_3_a', 'local_rtocompliance'),
                'page' => 'complaints.php',
            ],
            [
                'q' => get_string('hfaq_complaintsappeal_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_complaintsappeal_4_a', 'local_rtocompliance'),
                'page' => 'surveys.php',
            ],
            [
                'q' => get_string('hfaq_complaintsappeal_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_complaintsappeal_5_a', 'local_rtocompliance'),
                'page' => 'qi_report.php',
            ],
        ]],
        ['cat' => get_string('hfaq_governancerisk_cat', 'local_rtocompliance'), 'icon' => 'governance', 'items' => [
            [
                'q' => get_string('hfaq_governancerisk_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_governancerisk_1_a', 'local_rtocompliance'),
                'page' => 'governance.php',
            ],
            [
                'q' => get_string('hfaq_governancerisk_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_governancerisk_2_a', 'local_rtocompliance'),
                'page' => 'risk.php',
            ],
            [
                'q' => get_string('hfaq_governancerisk_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_governancerisk_3_a', 'local_rtocompliance'),
                'page' => 'thirdparty.php',
            ],
            [
                'q' => get_string('hfaq_governancerisk_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_governancerisk_4_a', 'local_rtocompliance'),
                'page' => 'insurance.php',
            ],
            [
                'q' => get_string('hfaq_governancerisk_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_governancerisk_5_a', 'local_rtocompliance'),
                'page' => 'compliance_health.php',
            ],
        ]],
        ['cat' => get_string('hfaq_statefunding_cat', 'local_rtocompliance'), 'icon' => 'dollar', 'items' => [
            [
                'q' => get_string('hfaq_statefunding_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statefunding_1_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
            [
                'q' => get_string('hfaq_statefunding_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statefunding_2_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
            [
                'q' => get_string('hfaq_statefunding_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statefunding_3_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
            [
                'q' => get_string('hfaq_statefunding_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statefunding_4_a', 'local_rtocompliance'),
                'page' => 'natexport.php',
            ],
            [
                'q' => get_string('hfaq_statefunding_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_statefunding_5_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
        ]],
        ['cat' => get_string('hfaq_aiassistantsuppo_cat', 'local_rtocompliance'), 'icon' => 'sparkle', 'items' => [
            [
                'q' => get_string('hfaq_aiassistantsuppo_1_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_aiassistantsuppo_1_a', 'local_rtocompliance'),
                'page' => '',
            ],
            [
                'q' => get_string('hfaq_aiassistantsuppo_2_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_aiassistantsuppo_2_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
            [
                'q' => get_string('hfaq_aiassistantsuppo_3_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_aiassistantsuppo_3_a', 'local_rtocompliance'),
                'page' => 'plugin_settings.php',
            ],
            [
                'q' => get_string('hfaq_aiassistantsuppo_4_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_aiassistantsuppo_4_a', 'local_rtocompliance'),
                'page' => 'index.php',
            ],
            [
                'q' => get_string('hfaq_aiassistantsuppo_5_q', 'local_rtocompliance'),
                'a' => get_string('hfaq_aiassistantsuppo_5_a', 'local_rtocompliance'),
                'page' => 'support.php',
            ],
        ]],
    ];
}
