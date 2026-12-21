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
 * RTO Compliance plugin — asqa_standards_map.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * ASQA COMPLIANCE MAPPING (v5.9.388)
 *
 * A self-assurance map: each Standard for RTOs 2025 outcome (Quality Areas 1-4)
 * and the certification/records Compliance Requirements, mapped to the RTO
 * Compliance feature that supports it, with an HONEST coverage status
 * (Covered / Partial / Gap). This page is itself Standard 4.3/4.4 self-assurance
 * evidence — it is deliberately not an "all green" marketing sheet; Partial and
 * Gap items name the remaining work so the RTO can see and close them.
 *
 * Obligation wording is summarised in plain English; confirm exact clause
 * numbering against the legislative instrument (F2025L00354 Outcome Standards
 * and F2025L00355 Compliance Requirements) before quoting in a formal submission.
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_asqamap');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/rtocompliance/asqa_standards_map.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('asqamap', 'local_rtocompliance'));
$PAGE->set_heading(get_string('asqamap', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

// ── The map ──────────────────────────────────────────────────────────────────
// status: 'covered' | 'partial' | 'gap'
$areas = [
    [
        'code' => 'QA1', 'title' => get_string('hmap_qa1_title', 'local_rtocompliance'), 'color' => 'blue',
        'rows' => [
            ['1.1', get_string('hmap_qa1_1_oblig', 'local_rtocompliance'),
                get_string('hmap_qa1_1_feature', 'local_rtocompliance'), 'tas.php', 'covered', ''],
            ['1.2', get_string('hmap_qa1_2_oblig', 'local_rtocompliance'),
                get_string('hmap_qa1_2_feature', 'local_rtocompliance'), 'tas.php', 'covered', ''],
            ['1.3', get_string('hmap_qa1_3_oblig', 'local_rtocompliance'),
                get_string('hmap_qa1_3_feature', 'local_rtocompliance'), 'tas.php', 'partial', get_string('hmap_qa1_3_note', 'local_rtocompliance')],
            ['1.4', get_string('hmap_qa1_4_oblig', 'local_rtocompliance'),
                get_string('hmap_qa1_4_feature', 'local_rtocompliance'), 'qualbuilder_results.php', 'partial', get_string('hmap_qa1_4_note', 'local_rtocompliance')],
            ['1.5', get_string('hmap_qa1_5_oblig', 'local_rtocompliance'),
                get_string('hmap_qa1_5_feature', 'local_rtocompliance'), 'validation.php', 'covered', get_string('hmap_qa1_5_note', 'local_rtocompliance')],
            ['1.6', get_string('hmap_qa1_6_oblig', 'local_rtocompliance'),
                get_string('hmap_qa1_6_feature', 'local_rtocompliance'), 'qualbuilder_results.php', 'partial', get_string('hmap_qa1_6_note', 'local_rtocompliance')],
            ['1.7', get_string('hmap_qa1_7_oblig', 'local_rtocompliance'),
                get_string('hmap_qa1_7_feature', 'local_rtocompliance'), 'rpl.php', 'covered', get_string('hmap_qa1_7_note', 'local_rtocompliance')],
            ['1.8', get_string('hmap_qa1_8_oblig', 'local_rtocompliance'),
                get_string('hmap_qa1_8_feature', 'local_rtocompliance'), 'qualbuilder_results.php', 'covered', get_string('hmap_qa1_8_note', 'local_rtocompliance')],
        ],
    ],
    [
        'code' => 'QA2', 'title' => get_string('hmap_qa2_title', 'local_rtocompliance'), 'color' => 'teal',
        'rows' => [
            ['2.1', get_string('hmap_qa2_1_oblig', 'local_rtocompliance'),
                get_string('hmap_qa2_1_feature', 'local_rtocompliance'), 'marketing_info.php', 'covered', get_string('hmap_qa2_1_note', 'local_rtocompliance')],
            ['2.2', get_string('hmap_qa2_2_oblig', 'local_rtocompliance'),
                get_string('hmap_qa2_2_feature', 'local_rtocompliance'), 'suitability_form.php', 'covered', get_string('hmap_qa2_2_note', 'local_rtocompliance')],
            ['2.3', get_string('hmap_qa2_3_oblig', 'local_rtocompliance'),
                get_string('hmap_qa2_3_feature', 'local_rtocompliance'), 'student_support_input.php', 'covered', get_string('hmap_qa2_3_note', 'local_rtocompliance')],
            ['2.4', get_string('hmap_qa2_4_oblig', 'local_rtocompliance'),
                get_string('hmap_qa2_4_feature', 'local_rtocompliance'), 'student_support_input.php', 'covered', get_string('hmap_qa2_4_note', 'local_rtocompliance')],
            ['2.5', get_string('hmap_qa2_5_oblig', 'local_rtocompliance'),
                get_string('hmap_qa2_5_feature', 'local_rtocompliance'), 'student_support.php', 'partial', get_string('hmap_qa2_5_note', 'local_rtocompliance')],
            ['2.6', get_string('hmap_qa2_6_oblig', 'local_rtocompliance'),
                get_string('hmap_qa2_6_feature', 'local_rtocompliance'), 'student_support_input.php', 'covered', ''],
            ['2.7', get_string('hmap_qa2_7_oblig', 'local_rtocompliance'),
                get_string('hmap_qa2_7_feature', 'local_rtocompliance'), 'complaints.php', 'partial', get_string('hmap_qa2_7_note', 'local_rtocompliance')],
            ['2.8', get_string('hmap_qa2_8_oblig', 'local_rtocompliance'),
                get_string('hmap_qa2_7_feature', 'local_rtocompliance'), 'complaints.php', 'partial', get_string('hmap_qa2_8_note', 'local_rtocompliance')],
        ],
    ],
    [
        'code' => 'QA3', 'title' => get_string('hmap_qa3_title', 'local_rtocompliance'), 'color' => 'purple',
        'rows' => [
            ['3.1', get_string('hmap_qa3_1_oblig', 'local_rtocompliance'),
                get_string('hmap_qa3_1_feature', 'local_rtocompliance'), 'trainers.php', 'covered', ''],
            ['3.2', get_string('hmap_qa3_2_oblig', 'local_rtocompliance'),
                get_string('hmap_qa3_2_feature', 'local_rtocompliance'), 'supervision.php', 'covered', get_string('hmap_qa3_2_note', 'local_rtocompliance')],
            ['3.3', get_string('hmap_qa3_3_oblig', 'local_rtocompliance'),
                get_string('hmap_qa3_3_feature', 'local_rtocompliance'), 'supervision.php', 'covered', ''],
        ],
    ],
    [
        'code' => 'QA4', 'title' => get_string('hmap_qa4_title', 'local_rtocompliance'), 'color' => 'slate',
        'rows' => [
            ['4.1', get_string('hmap_qa4_1_oblig', 'local_rtocompliance'),
                get_string('hmap_qa4_1_feature', 'local_rtocompliance'), 'governance.php', 'covered', ''],
            ['4.2', get_string('hmap_qa4_2_oblig', 'local_rtocompliance'),
                get_string('hmap_qa4_2_feature', 'local_rtocompliance'), 'risk.php', 'covered', ''],
            ['4.3', get_string('hmap_qa4_3_oblig', 'local_rtocompliance'),
                get_string('hmap_qa4_3_feature', 'local_rtocompliance'), 'auditlog.php', 'covered', ''],
            ['4.4', get_string('hmap_qa4_4_oblig', 'local_rtocompliance'),
                get_string('hmap_qa4_4_feature', 'local_rtocompliance'), 'qi_report.php', 'covered', get_string('hmap_qa4_4_note', 'local_rtocompliance')],
        ],
    ],
    [
        'code' => 'CR', 'title' => get_string('hmap_cr_title', 'local_rtocompliance'), 'color' => 'green',
        'rows' => [
            [get_string('hmap_ref_cert', 'local_rtocompliance'), get_string('hmap_cr_1_oblig', 'local_rtocompliance'),
                get_string('hmap_cr_1_feature', 'local_rtocompliance'), 'qual_cert_hub.php', 'covered', get_string('hmap_cr_1_note', 'local_rtocompliance')],
            [get_string('hmap_ref_rec', 'local_rtocompliance'), get_string('hmap_cr_2_oblig', 'local_rtocompliance'),
                get_string('hmap_cr_2_feature', 'local_rtocompliance'), 'certificates.php', 'covered', ''],
            ['NAT', get_string('hmap_cr_3_oblig', 'local_rtocompliance'),
                get_string('hmap_cr_3_feature', 'local_rtocompliance'), 'natexport.php', 'covered', ''],
            ['USI', get_string('hmap_cr_4_oblig', 'local_rtocompliance'),
                get_string('hmap_cr_4_feature', 'local_rtocompliance'), 'usi_settings.php', 'partial', get_string('hmap_cr_4_note', 'local_rtocompliance')],
            [get_string('hmap_ref_enrol', 'local_rtocompliance'), get_string('hmap_cr_5_oblig', 'local_rtocompliance'),
                get_string('hmap_cr_5_feature', 'local_rtocompliance'), 'data_import.php', 'covered', get_string('hmap_cr_5_note', 'local_rtocompliance')],
        ],
    ],
];

// Tally.
$counts = ['covered' => 0, 'partial' => 0, 'gap' => 0];
foreach ($areas as $a) {
    foreach ($a['rows'] as $r) {
        $counts[$r[4]]++;
    }
}
$total = array_sum($counts);

$sections = [];
foreach ($areas as $area) {
    $rows = [];
    foreach ($area['rows'] as $r) {
        [$ref, $oblig, $feat, $page, $status, $note] = $r;
        $rows[] = [
            'ref' => $ref,
            'oblig' => $oblig,
            'feature' => $feat,
            'url' => (new moodle_url('/local/rtocompliance/' . $page))->out(false),
            'note' => $note,
            'status' => in_array($status, ['covered', 'partial', 'gap']) ? $status : 'gap',
            'statuslabel' => get_string(
                'hmap_status_' . (in_array($status, ['covered', 'partial']) ? $status : 'gap'),
                'local_rtocompliance'
            ),
        ];
    }
    $sections[] = [
        'code' => $area['code'],
        'title' => $area['title'],
        'color' => in_array($area['color'], ['blue', 'teal', 'purple', 'slate', 'green']) ? $area['color'] : 'slate',
        'rows' => $rows,
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('asqamap', 'local_rtocompliance'));
echo local_rtocompliance_page_banner(get_string('asqamap', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/help_asqamap', [
    'total' => $total,
    'covered' => $counts['covered'],
    'partial' => $counts['partial'],
    'gap' => $counts['gap'],
    'sections' => $sections,
]);
echo $OUTPUT->footer();
