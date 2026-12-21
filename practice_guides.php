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
 * RTO Compliance plugin — practice_guides.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_practiceguides');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();

$guideid = optional_param('guide', '', PARAM_ALPHANUMEXT);

$PAGE->set_url('/local/rtocompliance/practice_guides.php', ['guide' => $guideid]);
$PAGE->set_title(get_string('hpg_pagetitle', 'local_rtocompliance'));
$PAGE->set_heading(get_string('pluginname', 'local_rtocompliance'));


function local_rtocompliance_pg_icon($name, $class = '') {
    $icons = [
        'book-open' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>',
        'clipboard-list' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4"/><path d="M12 16h4"/><path d="M8 11h.01"/><path d="M8 16h.01"/></svg>',
        'check-circle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
        'users' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'user-check' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>',
        'building' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/></svg>',
        'shield-check' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/><path d="m9 12 2 2 4-4"/></svg>',
        'alert-triangle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
        'refresh-cw' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M3 21v-5h5"/></svg>',
        'file-text' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/></svg>',
        'award' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>',
        'heart' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>',
        'message-circle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 21 1.9-5.7a8.5 8.5 0 1 1 3.8 3.8z"/></svg>',
        'info' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        'graduation-cap' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/></svg>',
        'target' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg>',
        'briefcase' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>',
        'external-link' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>',
        'arrow-left' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>',
        'arrow-right' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>',
        'download' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>',
    ];

    $svg = $icons[$name] ?? $icons['file-text'];
    $svg = preg_replace('/<svg /', '<svg width="20" height="20" ', $svg);
    $classes = 'rtoc-icon' . ($class ? ' ' . $class : '');
    return '<span class="' . $classes . '">' . $svg . '</span>';
}

$practiceguides = [
    'training' => [
        'title' => get_string('hpg_training_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_training_standards', 'local_rtocompliance'),
        'quality_area' => 1,
        'color' => 'amber',
        'icon' => 'clipboard-list',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-training',
        'pdf' => 'https://www.asqa.gov.au/media/2476',
        'description' => get_string('hpg_training_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_training_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_training_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/tas.php'],
            ['q' => get_string('hpg_training_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_training_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/tas.php'],
            ['q' => get_string('hpg_training_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_training_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/tas.php'],
            ['q' => get_string('hpg_training_4_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_training_4_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
            ['q' => get_string('hpg_training_5_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_training_5_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/surveys.php'],
            ['q' => get_string('hpg_training_6_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_training_6_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/thirdparty.php'],
        ],
    ],
    'assessment' => [
        'title' => get_string('category_assessment', 'local_rtocompliance'),
        'standards' => get_string('hpg_assessment_standards', 'local_rtocompliance'),
        'quality_area' => 1,
        'color' => 'amber',
        'icon' => 'check-circle',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-assessment',
        'pdf' => 'https://www.asqa.gov.au/media/2473',
        'description' => get_string('hpg_assessment_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_assessment_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_assessment_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/validation.php'],
            ['q' => get_string('hpg_assessment_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_assessment_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/validation.php'],
            ['q' => get_string('hpg_assessment_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_assessment_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/validation.php'],
            ['q' => get_string('hpg_assessment_4_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_assessment_4_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/validation.php'],
            ['q' => get_string('hpg_assessment_5_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_assessment_5_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/validation.php'],
            ['q' => get_string('hpg_assessment_6_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_assessment_6_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
        ],
    ],
    'rpl-credit' => [
        'title' => get_string('hpg_rplcredit_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_rplcredit_standards', 'local_rtocompliance'),
        'quality_area' => 1,
        'color' => 'amber',
        'icon' => 'award',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-recognition-prior-learning-and-credit-transfer',
        'pdf' => 'https://www.asqa.gov.au/media/2509',
        'description' => get_string('hpg_rplcredit_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_rplcredit_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_rplcredit_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/rpl.php'],
            ['q' => get_string('hpg_rplcredit_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_rplcredit_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/validation.php'],
            ['q' => get_string('hpg_rplcredit_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_rplcredit_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/certificates.php'],
        ],
    ],
    'facilities' => [
        'title' => get_string('hpg_facilities_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_facilities_standards', 'local_rtocompliance'),
        'quality_area' => 1,
        'color' => 'amber',
        'icon' => 'briefcase',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-facilities-resources-and-equipment',
        'pdf' => 'https://www.asqa.gov.au/media/2512',
        'description' => get_string('hpg_facilities_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_facilities_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_facilities_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/tas.php'],
            ['q' => get_string('hpg_facilities_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_facilities_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/tas.php'],
        ],
    ],
    'information' => [
        'title' => get_string('hpg_information_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_information_standards', 'local_rtocompliance'),
        'quality_area' => 2,
        'color' => 'blue',
        'icon' => 'info',
        'url' => 'https://www.asqa.gov.au/node/6401',
        'pdf' => 'https://www.asqa.gov.au/media/2515',
        'description' => get_string('hpg_information_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_information_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_information_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/marketing_info.php'],
            ['q' => get_string('hpg_information_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_information_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/marketing_info.php'],
            ['q' => get_string('hpg_information_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_information_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/marketing_info.php'],
        ],
    ],
    'training-support' => [
        'title' => get_string('hpg_trainingsupport_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_trainingsupport_standards', 'local_rtocompliance'),
        'quality_area' => 2,
        'color' => 'blue',
        'icon' => 'graduation-cap',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-training-support',
        'pdf' => 'https://www.asqa.gov.au/media/2518',
        'description' => get_string('hpg_trainingsupport_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_trainingsupport_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainingsupport_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/student_support.php'],
            ['q' => get_string('hpg_trainingsupport_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainingsupport_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/student_support.php'],
            ['q' => get_string('hpg_trainingsupport_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainingsupport_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/surveys.php'],
        ],
    ],
    'diversity' => [
        'title' => get_string('hpg_diversity_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_diversity_standards', 'local_rtocompliance'),
        'quality_area' => 2,
        'color' => 'blue',
        'icon' => 'users',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-diversity-and-inclusion',
        'pdf' => 'https://www.asqa.gov.au/media/2521',
        'description' => get_string('hpg_diversity_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_diversity_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_diversity_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/student_support.php'],
            ['q' => get_string('hpg_diversity_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_diversity_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/complaints.php'],
        ],
    ],
    'wellbeing' => [
        'title' => get_string('hpg_wellbeing_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_wellbeing_standards', 'local_rtocompliance'),
        'quality_area' => 2,
        'color' => 'blue',
        'icon' => 'heart',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-wellbeing',
        'pdf' => 'https://www.asqa.gov.au/media/2524',
        'description' => get_string('hpg_wellbeing_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_wellbeing_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_wellbeing_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/student_support.php'],
            ['q' => get_string('hpg_wellbeing_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_wellbeing_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/student_support.php'],
        ],
    ],
    'feedback-complaints' => [
        'title' => get_string('hpg_feedbackcomplaints_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_feedbackcomplaints_standards', 'local_rtocompliance'),
        'quality_area' => 2,
        'color' => 'blue',
        'icon' => 'message-circle',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-feedback-complaints-and-appeals',
        'pdf' => 'https://www.asqa.gov.au/media/2527',
        'description' => get_string('hpg_feedbackcomplaints_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_feedbackcomplaints_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_feedbackcomplaints_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/surveys.php'],
            ['q' => get_string('hpg_feedbackcomplaints_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_feedbackcomplaints_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/complaints.php'],
            ['q' => get_string('hpg_feedbackcomplaints_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_feedbackcomplaints_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/complaints.php?tab=improvement'],
        ],
    ],
    'workforce-management' => [
        'title' => get_string('hsupm_workforce_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_workforcemanagement_standards', 'local_rtocompliance'),
        'quality_area' => 3,
        'color' => 'green',
        'icon' => 'users',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-vet-workforce-management',
        'pdf' => 'https://www.asqa.gov.au/media/2530',
        'description' => get_string('hpg_workforcemanagement_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_workforcemanagement_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_workforcemanagement_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/workforce_management.php'],
            ['q' => get_string('hpg_workforcemanagement_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_workforcemanagement_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/workforce_management.php'],
        ],
    ],
    'trainer-competencies' => [
        'title' => get_string('hpg_trainercompetencies_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_trainercompetencies_standards', 'local_rtocompliance'),
        'quality_area' => 3,
        'color' => 'green',
        'icon' => 'user-check',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-trainer-and-assessor-competencies',
        'pdf' => 'https://www.asqa.gov.au/media/2506',
        'description' => get_string('hpg_trainercompetencies_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_trainercompetencies_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainercompetencies_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
            ['q' => get_string('hpg_trainercompetencies_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainercompetencies_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
            ['q' => get_string('hpg_trainercompetencies_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainercompetencies_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/supervision.php'],
            ['q' => get_string('hpg_trainercompetencies_4_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainercompetencies_4_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
            ['q' => get_string('hpg_trainercompetencies_5_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainercompetencies_5_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/tas.php'],
            ['q' => get_string('hpg_trainercompetencies_6_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainercompetencies_6_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
            ['q' => get_string('hpg_trainercompetencies_7_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_trainercompetencies_7_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/supervision.php'],
        ],
    ],
    'leadership' => [
        'title' => get_string('hpg_leadership_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_leadership_standards', 'local_rtocompliance'),
        'quality_area' => 4,
        'color' => 'purple',
        'icon' => 'building',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-leadership-and-accountability',
        'pdf' => 'https://www.asqa.gov.au/media/2474',
        'description' => get_string('hpg_leadership_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_leadership_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php?tab=adc'],
            ['q' => get_string('hpg_leadership_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php'],
            ['q' => get_string('hpg_leadership_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php'],
            ['q' => get_string('hpg_leadership_4_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_4_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/complaints.php?tab=improvement'],
            ['q' => get_string('hpg_leadership_5_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_5_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
            ['q' => get_string('hpg_leadership_6_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_6_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php'],
            ['q' => get_string('hpg_leadership_7_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_7_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php'],
            ['q' => get_string('hpg_leadership_8_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_8_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/complaints.php'],
            ['q' => get_string('hpg_leadership_9_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_leadership_9_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/thirdparty.php'],
        ],
    ],
    'risk-management' => [
        'title' => get_string('risk_management', 'local_rtocompliance'),
        'standards' => get_string('hpg_riskmanagement_standards', 'local_rtocompliance'),
        'quality_area' => 4,
        'color' => 'purple',
        'icon' => 'alert-triangle',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-risk-management',
        'pdf' => 'https://www.asqa.gov.au/media/2533',
        'description' => get_string('hpg_riskmanagement_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_riskmanagement_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_riskmanagement_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php?tab=changes'],
            ['q' => get_string('hpg_riskmanagement_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_riskmanagement_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php?tab=changes'],
        ],
    ],
    'continuous-improvement' => [
        'title' => get_string('nav_continuous_improvement', 'local_rtocompliance'),
        'standards' => get_string('hpg_continuousimprovement_standards', 'local_rtocompliance'),
        'quality_area' => 4,
        'color' => 'purple',
        'icon' => 'refresh-cw',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-continuous-improvement',
        'pdf' => 'https://www.asqa.gov.au/media/2536',
        'description' => get_string('hpg_continuousimprovement_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_continuousimprovement_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_continuousimprovement_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/complaints.php?tab=improvement'],
            ['q' => get_string('hpg_continuousimprovement_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_continuousimprovement_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/index.php'],
        ],
    ],
    'information-transparency' => [
        'title' => get_string('hpg_informationtransparency_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_informationtransparency_standards', 'local_rtocompliance'),
        'quality_area' => 5,
        'color' => 'rose',
        'icon' => 'file-text',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-information-and-transparency',
        'pdf' => 'https://www.asqa.gov.au/media/2539',
        'description' => get_string('hpg_informationtransparency_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_informationtransparency_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_informationtransparency_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php'],
            ['q' => get_string('hpg_informationtransparency_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_informationtransparency_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/feeprotection.php'],
        ],
    ],
    'integrity' => [
        'title' => get_string('hpg_integrity_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_integrity_standards', 'local_rtocompliance'),
        'quality_area' => 6,
        'color' => 'rose',
        'icon' => 'shield-check',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/integrity-nationally-recognised-training-products',
        'pdf' => 'https://www.asqa.gov.au/media/2542',
        'description' => get_string('hpg_integrity_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_integrity_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_integrity_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/certificates.php'],
            ['q' => get_string('hpg_integrity_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_integrity_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/certificates.php'],
            ['q' => get_string('hpg_integrity_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_integrity_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/certificates.php'],
        ],
    ],
    'accountability' => [
        'title' => get_string('hpg_accountability_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_accountability_standards', 'local_rtocompliance'),
        'quality_area' => 7,
        'color' => 'rose',
        'icon' => 'target',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-accountability',
        'pdf' => 'https://www.asqa.gov.au/media/2545',
        'description' => get_string('hpg_accountability_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_accountability_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_accountability_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/feeprotection.php'],
            ['q' => get_string('hpg_accountability_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_accountability_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/insurance.php'],
        ],
    ],
    'fit-proper' => [
        'title' => get_string('hpg_fitproper_title', 'local_rtocompliance'),
        'standards' => get_string('hpg_fitproper_standards', 'local_rtocompliance'),
        'quality_area' => 8,
        'color' => 'rose',
        'icon' => 'user-check',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-fit-and-proper-person-requirements',
        'pdf' => 'https://www.asqa.gov.au/media/2548',
        'description' => get_string('hpg_fitproper_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_fitproper_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_fitproper_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php?tab=adc'],
            ['q' => get_string('hpg_fitproper_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_fitproper_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/governance.php?tab=adc'],
        ],
    ],
    'credential-policy' => [
        'title' => get_string('hpgqa_9_title', 'local_rtocompliance'),
        'standards' => get_string('hpgqa_9_title', 'local_rtocompliance'),
        'quality_area' => 0,
        'color' => 'teal',
        'icon' => 'award',
        'url' => 'https://www.asqa.gov.au/rtos/2025-standards-rtos/practice-guides/practice-guide-credential-policy',
        'pdf' => 'https://www.asqa.gov.au/media/2551',
        'description' => get_string('hpg_credentialpolicy_description', 'local_rtocompliance'),
        'questions' => [
            ['q' => get_string('hpg_credentialpolicy_1_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_credentialpolicy_1_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
            ['q' => get_string('hpg_credentialpolicy_2_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_credentialpolicy_2_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/supervision.php'],
            ['q' => get_string('hpg_credentialpolicy_3_q', 'local_rtocompliance'), 'mapping' => get_string('hpg_credentialpolicy_3_mapping', 'local_rtocompliance'), 'link' => '/local/rtocompliance/trainers.php'],
        ],
    ],
];

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();

if ($guideid && isset($practiceguides[$guideid])) {
    $guide = $practiceguides[$guideid];

    echo local_rtocompliance_render_nav_header(
        $guide['title'],
        get_string('practice_guides', 'local_rtocompliance'),
        '/local/rtocompliance/practice_guides.php'
    );

    $questions = [];
    foreach ($guide['questions'] as $index => $q) {
        $questions[] = [
            'number' => $index + 1,
            'question' => $q['q'],
            'mapping' => $q['mapping'],
            'url' => (new moodle_url($q['link']))->out(false),
        ];
    }
    echo $OUTPUT->render_from_template('local_rtocompliance/help_practiceguide', [
        'icon' => local_rtocompliance_pg_icon($guide['icon'], 'header-icon'),
        'heading' => get_string('hpg_guideheading', 'local_rtocompliance', $guide['title']),
        'asqaurl' => $guide['url'],
        'pdfurl' => $guide['pdf'],
        'externalicon' => local_rtocompliance_pg_icon('external-link'),
        'downloadicon' => local_rtocompliance_pg_icon('download'),
        'arrowicon' => local_rtocompliance_pg_icon('arrow-right'),
        'intro' => get_string(
            'hpg_guideintro',
            'local_rtocompliance',
            (object) ['standards' => $guide['standards'], 'description' => $guide['description']]
        ),
        'questions' => $questions,
    ]);
} else {
    echo local_rtocompliance_render_nav_header(get_string('practice_guides', 'local_rtocompliance'));

    $qualityareas = [
        1 => ['title' => get_string('hpgqa_1_title', 'local_rtocompliance'), 'color' => 'amber', 'standards' => get_string('hpgqa_1_standards', 'local_rtocompliance')],
        2 => ['title' => get_string('hpgqa_2_title', 'local_rtocompliance'), 'color' => 'blue', 'standards' => get_string('hpgqa_2_standards', 'local_rtocompliance')],
        3 => ['title' => get_string('hpgqa_3_title', 'local_rtocompliance'), 'color' => 'green', 'standards' => get_string('hpgqa_3_standards', 'local_rtocompliance')],
        4 => ['title' => get_string('hpgqa_4_title', 'local_rtocompliance'), 'color' => 'purple', 'standards' => get_string('hpgqa_4_standards', 'local_rtocompliance')],
        5 => ['title' => get_string('hsupf_compliancestanda_category', 'local_rtocompliance'), 'color' => 'rose', 'standards' => get_string('hpgqa_5_standards', 'local_rtocompliance')],
        6 => ['title' => get_string('hsupf_compliancestanda_category', 'local_rtocompliance'), 'color' => 'rose', 'standards' => ''],
        7 => ['title' => get_string('hsupf_compliancestanda_category', 'local_rtocompliance'), 'color' => 'rose', 'standards' => ''],
        8 => ['title' => get_string('hsupf_compliancestanda_category', 'local_rtocompliance'), 'color' => 'rose', 'standards' => ''],
        0 => ['title' => get_string('hpgqa_9_title', 'local_rtocompliance'), 'color' => 'teal', 'standards' => get_string('hpgqa_9_standards', 'local_rtocompliance')],
    ];

    $groupedguides = [];
    foreach ($practiceguides as $id => $guide) {
        $qa = $guide['quality_area'];
        if ($qa >= 5 && $qa <= 8) {
            $qa = 5;
        }
        if (!isset($groupedguides[$qa])) {
            $groupedguides[$qa] = [];
        }
        $groupedguides[$qa][$id] = $guide;
    }

    ksort($groupedguides);
    if (isset($groupedguides[0])) {
        $credential = $groupedguides[0];
        unset($groupedguides[0]);
        $groupedguides[0] = $credential;
    }

    $categories = [];
    foreach ($groupedguides as $qa => $guides) {
        if (empty($guides)) {
            continue;
        }

        $areainfo = $qualityareas[$qa] ?? ['title' => get_string('category_other', 'local_rtocompliance'), 'color' => 'slate',
            'standards' => ''];
        $cards = [];
        foreach ($guides as $id => $guide) {
            $cards[] = [
                'url' => (new moodle_url('/local/rtocompliance/practice_guides.php', ['guide' => $id]))->out(false),
                'icon' => local_rtocompliance_pg_icon($guide['icon']),
                'title' => $guide['title'],
                'standards' => get_string('hpg_cardstandards', 'local_rtocompliance', $guide['standards']),
                'description' => $guide['description'],
                'questions' => get_string('hpg_cardquestions', 'local_rtocompliance', count($guide['questions'])),
            ];
        }
        $categories[] = [
            'color' => $areainfo['color'],
            'title' => $areainfo['title'],
            'standards' => $areainfo['standards'],
            'cards' => $cards,
        ];
    }

    echo $OUTPUT->render_from_template('local_rtocompliance/help_practiceguides', [
        'icon' => local_rtocompliance_pg_icon('book-open', 'header-icon'),
        'arrowicon' => local_rtocompliance_pg_icon('arrow-right'),
        'categories' => $categories,
    ]);
}

echo $OUTPUT->footer();
