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
 * Support-centre Q&A data (single source of truth). support.php renders it, and the AI
 * assistant knowledge base (local_rtocompliance_assistant_kb) ingests it, so both stay in
 * sync automatically. Extracted from support.php in v6.2.76.
 *
 * @package   local_rtocompliance
 * @copyright 2026 LMS Labs
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Support-centre Q&A categories (text from the language pack).
 *
 * @return array list of ['category'=>string,'icon'=>string,'faqs'=>[['question'=>..,'answer'=>..],...]]
 */
function local_rtocompliance_support_faq_data(): array {
    return [

    // ── GETTING STARTED ────────────────────────────────────────────────────
    [
        'category' => get_string('nav_getting_started', 'local_rtocompliance'),
        'icon'     => 'layout-dashboard',
        'faqs'     => [
            [
                'question' => get_string('hsupf_gettingstarted_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_gettingstarted_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_gettingstarted_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_gettingstarted_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_gettingstarted_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_gettingstarted_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_gettingstarted_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_gettingstarted_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_gettingstarted_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_gettingstarted_5_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_gettingstarted_6_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_gettingstarted_6_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── QA1 – TRAINING & ASSESSMENT ────────────────────────────────────────
    [
        'category' => get_string('hsupf_qa1trainingasses_category', 'local_rtocompliance'),
        'icon'     => 'clipboard-list',
        'faqs'     => [
            [
                'question' => get_string('hsupf_qa1trainingasses_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_5_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_6_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_6_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_7_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_7_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_8_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_8_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_9_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_9_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_10_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_10_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_11_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_11_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_12_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_12_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_13_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_13_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa1trainingasses_14_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa1trainingasses_14_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── QA2 – STUDENT SUPPORT ──────────────────────────────────────────────
    [
        'category' => get_string('hsupf_qa2studentsuppor_category', 'local_rtocompliance'),
        'icon'     => 'users',
        'faqs'     => [
            [
                'question' => get_string('hsupf_qa2studentsuppor_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_5_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_6_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_6_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_7_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_7_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_8_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_8_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_9_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_9_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_10_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_10_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_11_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_11_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_12_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_12_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_13_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_13_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_14_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_14_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_15_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_15_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_16_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_16_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_17_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_17_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa2studentsuppor_18_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa2studentsuppor_18_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── QA3 – VET WORKFORCE ────────────────────────────────────────────────
    [
        'category' => get_string('hsupf_qa3vetworkforce_category', 'local_rtocompliance'),
        'icon'     => 'user-check',
        'faqs'     => [
            [
                'question' => get_string('hsupf_qa3vetworkforce_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa3vetworkforce_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa3vetworkforce_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa3vetworkforce_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa3vetworkforce_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa3vetworkforce_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa3vetworkforce_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa3vetworkforce_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa3vetworkforce_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa3vetworkforce_5_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa3vetworkforce_6_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa3vetworkforce_6_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa3vetworkforce_7_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa3vetworkforce_7_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── QA4 – GOVERNANCE ───────────────────────────────────────────────────
    [
        'category' => get_string('hsupf_qa4governancequa_category', 'local_rtocompliance'),
        'icon'     => 'building',
        'faqs'     => [
            [
                'question' => get_string('hsupf_qa4governancequa_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa4governancequa_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa4governancequa_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa4governancequa_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa4governancequa_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa4governancequa_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa4governancequa_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa4governancequa_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_qa4governancequa_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_qa4governancequa_5_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── COMPLIANCE STANDARDS ───────────────────────────────────────────────
    [
        'category' => get_string('hsupf_compliancestanda_category', 'local_rtocompliance'),
        'icon'     => 'shield',
        'faqs'     => [
            [
                'question' => get_string('hsupf_compliancestanda_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_compliancestanda_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_compliancestanda_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_compliancestanda_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_compliancestanda_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_compliancestanda_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_compliancestanda_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_compliancestanda_4_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── AVETMISS & REPORTING ───────────────────────────────────────────────
    [
        'category' => get_string('hsupf_avetmissreportin_category', 'local_rtocompliance'),
        'icon'     => 'database',
        'faqs'     => [
            [
                'question' => get_string('hsupf_avetmissreportin_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_avetmissreportin_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_avetmissreportin_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_avetmissreportin_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_avetmissreportin_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_avetmissreportin_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_avetmissreportin_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_avetmissreportin_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_avetmissreportin_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_avetmissreportin_5_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── CERTIFICATES & TEMPLATES ───────────────────────────────────────────
    [
        'category' => get_string('hsupf_certificatestemp_category', 'local_rtocompliance'),
        'icon'     => 'award',
        'faqs'     => [
            [
                'question' => get_string('hsupf_certificatestemp_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_certificatestemp_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_certificatestemp_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_certificatestemp_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_certificatestemp_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_certificatestemp_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_certificatestemp_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_certificatestemp_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_certificatestemp_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_certificatestemp_5_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_certificatestemp_6_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_certificatestemp_6_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_certificatestemp_7_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_certificatestemp_7_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_certificatestemp_8_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_certificatestemp_8_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── SECURITY & DATA ────────────────────────────────────────────────────
    [
        'category' => get_string('hsupf_securitydataprot_category', 'local_rtocompliance'),
        'icon'     => 'lock',
        'faqs'     => [
            [
                'question' => get_string('hsupf_securitydataprot_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_securitydataprot_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_securitydataprot_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_securitydataprot_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_securitydataprot_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_securitydataprot_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_securitydataprot_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_securitydataprot_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_securitydataprot_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_securitydataprot_5_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── STATE FUNDING ──────────────────────────────────────────────────────
    [
        'category' => get_string('lib_hc_plugin_settings_statefunding_title', 'local_rtocompliance'),
        'icon'     => 'target',
        'faqs'     => [
            [
                'question' => get_string('hsupf_statefunding_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_statefunding_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_statefunding_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_statefunding_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_statefunding_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_5_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_statefunding_6_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_6_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_statefunding_7_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_7_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_statefunding_8_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_8_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_statefunding_9_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_statefunding_9_answer', 'local_rtocompliance'),
            ],
        ],
    ],

    // ── TROUBLESHOOTING ────────────────────────────────────────────────────
    [
        'category' => get_string('usi_pertenant_help_troubleshoot_title', 'local_rtocompliance'),
        'icon'     => 'tool',
        'faqs'     => [
            [
                'question' => get_string('hsupf_troubleshooting_1_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_troubleshooting_1_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_troubleshooting_2_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_troubleshooting_2_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_troubleshooting_3_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_troubleshooting_3_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_troubleshooting_4_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_troubleshooting_4_answer', 'local_rtocompliance'),
            ],
            [
                'question' => get_string('hsupf_troubleshooting_5_question', 'local_rtocompliance'),
                'answer'   => get_string('hsupf_troubleshooting_5_answer', 'local_rtocompliance'),
            ],
        ],
    ],
    ];
}
