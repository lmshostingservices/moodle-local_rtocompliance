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
 * RTO Compliance plugin — marketing_cards.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_marketing_info');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_url('/local/rtocompliance/marketing_cards.php');
$PAGE->set_title(get_string('hmc_pagetitle', 'local_rtocompliance'));
$PAGE->set_heading(get_string('hmc_pagetitle', 'local_rtocompliance'));

$PAGE->add_body_class("path-local-rtocompliance");

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('hmc_navtitle', 'local_rtocompliance'), null, null, 'marketing_info');

// =====================================================================
// Pull RTO data server-side from existing tables. Falls back gracefully
// when tables / rows are missing — page still renders the card structure
// so auditors can see the framework even when data is being populated.
// =====================================================================
global $DB;

$courserow = null;
try {
    if ($DB->get_manager()->table_exists('local_rtocompliance_courses')) {
        $courserow = $DB->get_record_sql(
            'SELECT * FROM {local_rtocompliance_courses} ORDER BY id DESC',
            null,
            IGNORE_MULTIPLE
        );
    }
} catch (Throwable $e) {
    $courserow = null;
}

$feerow = null;
try {
    if ($DB->get_manager()->table_exists('local_rtocompliance_feeprotection')) {
        $feerow = $DB->get_record_sql(
            'SELECT * FROM {local_rtocompliance_feeprotection} ORDER BY id DESC',
            null,
            IGNORE_MULTIPLE
        );
    }
} catch (Throwable $e) {
    $feerow = null;
}

$transitions = [];
try {
    if ($DB->get_manager()->table_exists('local_rtocompliance_transitions')) {
        $transitions = $DB->get_records_sql(
            'SELECT * FROM {local_rtocompliance_transitions} ORDER BY id DESC',
            null,
            0,
            5
        );
    }
} catch (Throwable $e) {
    $transitions = [];
}

// Data for the Standard 2.1 cards and self-check.
$feedata = [
    'total'   => $feerow->totalfees ?? ($feerow->total ?? ''),
    'payment' => $feerow->paymentterms ?? ($feerow->payment ?? ''),
    'refund'  => $feerow->refundpolicy ?? ($feerow->refund ?? ''),
];
$changesdata = [];
foreach ($transitions as $t) {
    $changesdata[] = [
        'date'    => isset($t->effectivedate) ? userdate($t->effectivedate, '%d %b %Y') : (isset($t->timecreated) ? userdate($t->timecreated, '%d %b %Y') : ''),
        'message' => $t->summary ?? ($t->description ?? ($t->title ?? '')),
    ];
}

$studentsupporturl    = (new moodle_url('/local/rtocompliance/student_support.php'))->out(false);
$tasurl               = (new moodle_url('/local/rtocompliance/tas.php'))->out(false);
$feeurl               = (new moodle_url('/local/rtocompliance/feeprotection.php'))->out(false);
$transitionsurl       = (new moodle_url('/local/rtocompliance/transitions.php'))->out(false);
$practiceurl          = (new moodle_url('/local/rtocompliance/practice_guides.php'))->out(false);
$studentsurl          = (new moodle_url('/local/rtocompliance/students.php'))->out(false);
$declarationsendurl   = (new moodle_url('/local/rtocompliance/student_declaration_send.php'))->out(false);

// PROBLEM 3 FIX: "Show Evidence" for Training Product Information must link to RTO's PUBLIC website,
// NOT the TAS (which requires Moodle login and is irrelevant to pre-enrolment auditing).
// Fallback: a clearly-labelled notice page rather than silently linking to TAS.
$rtowebsiteurl     = trim(get_config('local_rtocompliance', 'website') ?: '');
// Guard: if the admin saved the URL without any scheme (e.g. "nct.edu.au" instead of
// "https://nct.edu.au"), browsers treat it as a relative path on the Moodle server
// which returns a 404. Prefix with https:// automatically.
// Uses #://#  (not #^https?://#) to avoid prepending https:// to ftp://, mailto:, etc.
if (!empty($rtowebsiteurl) && !preg_match('#://#', $rtowebsiteurl)) {
    $rtowebsiteurl = 'https://' . $rtowebsiteurl;
}
$rtowebsitenotset  = empty($rtowebsiteurl);

// Student Handbook URL — used as "Show Evidence" link on the Student Obligations card.
// Configured separately from the main website URL so the link goes directly to the
// handbook page (e.g. https://yourrto.edu.au/student-handbook) rather than the home page.
// Falls back to the Student Declaration send page when not configured.
$studenthandbookurl = trim(get_config('local_rtocompliance', 'student_handbook_url') ?: '');
if (!empty($studenthandbookurl) && !preg_match('#://#', $studenthandbookurl)) {
    $studenthandbookurl = 'https://' . $studenthandbookurl;
}
$studenthandbooknotset = empty($studenthandbookurl);
// When not configured, point to a settings reminder page rather than TAS
$rtowebsiteurl     = $rtowebsiteurl ?: (new moodle_url('/local/rtocompliance/marketing_info.php'))->out(false);

// PROBLEM 5 FIX: policy URLs come from admin-configurable settings; when blank, the
// card renders a "not configured" notice with a link to set them up rather than a dead link.
// Pull policy records from DB table (created via upgrade.php if table exists)
$policydocs = [];
try {
    if ($DB->get_manager()->table_exists('local_rtocompliance_policies')) {
        $policyrows = $DB->get_records_sql(
            "SELECT name, fileurl, externalurl, visibility FROM {local_rtocompliance_policies}
              WHERE visibility IN ('public','student') ORDER BY sortorder, id",
            []
        );
        foreach ($policyrows as $pr) {
            $link = !empty($pr->externalurl) ? $pr->externalurl : (!empty($pr->fileurl) ? $pr->fileurl : '');
            $policydocs[] = ['name' => $pr->name, 'link' => $link];
        }
    }
} catch (Throwable $e) {
    $policydocs = [];
}

// Fallback to admin config settings when policy table has no rows
if (empty($policydocs)) {
    $policydocs = [
        ['name' => get_string('hmc_pol_safe', 'local_rtocompliance'), 'link' => get_config('local_rtocompliance', 'policy_safe_learning_url') ?: ''],
        ['name' => get_string('hmc_pol_equity', 'local_rtocompliance'), 'link' => get_config('local_rtocompliance', 'policy_equity_url') ?: ''],
        ['name' => get_string('hmc_pol_cultural', 'local_rtocompliance'), 'link' => get_config('local_rtocompliance', 'policy_cultural_url') ?: ''],
        ['name' => get_string('hmc_pol_antidisc', 'local_rtocompliance'), 'link' => get_config('local_rtocompliance', 'policy_antidiscrimination_url') ?: ''],
        ['name' => get_string('hmc_pol_conduct', 'local_rtocompliance'), 'link' => get_config('local_rtocompliance', 'policy_codeofconduct_url') ?: ''],
    ];
}

// Standard 2.1 cards and their self-check, rendered from a template.
$settingsurl = (new moodle_url('/local/rtocompliance/marketing_info.php'))->out(false);
$evidence = '&#128270; ';
// Support services come from the Student Support page, which saves its checklists on the server.
$supportstate = json_decode((string) get_config('local_rtocompliance', 'support_state'), true);
$supportlist = array_keys((array) ($supportstate['supportServices'] ?? []));
$feelines = array_values(array_filter([
    $feedata['total'] !== '' ? get_string('hmc_feetotal', 'local_rtocompliance', $feedata['total']) : '',
    (string) $feedata['payment'],
    (string) $feedata['refund'],
]));
$changelines = array_map(fn($c) => get_string('hmc_changeline', 'local_rtocompliance', (object) $c), $changesdata);
$policyitems = array_map(fn($p) => [
    'name' => $p['name'],
    'link' => $p['link'],
    'settingsurl' => $settingsurl,
], $policydocs);
$websitebutton = $rtowebsitenotset
    ? ['url' => $settingsurl, 'label' => get_string('hmc_configwebsite', 'local_rtocompliance'), 'classes' => 'btn-warning']
    : ['url' => $rtowebsiteurl, 'label' => get_string('hmc_evidence_website', 'local_rtocompliance', html_entity_decode($evidence)),
        'classes' => 'btn-outline-primary', 'external' => true];
$cards = [
    [
        'title' => get_string('hmc_card_training', 'local_rtocompliance'),
        'warning' => $rtowebsitenotset ? get_string('hmc_warn_website', 'local_rtocompliance') : '',
        'buttons' => [$websitebutton],
    ],
    [
        'title' => get_string('hmc_card_support', 'local_rtocompliance'),
        'bullets' => $supportlist,
        'empty' => $supportlist ? '' : get_string('hmc_empty_support', 'local_rtocompliance'),
        'buttons' => [['url' => $studentsupporturl, 'label' => get_string('hmc_evidence', 'local_rtocompliance', html_entity_decode($evidence)),
            'classes' => 'btn-outline-primary']],
    ],
    [
        'title' => get_string('hmc_card_fees', 'local_rtocompliance'),
        'paragraphs' => $feelines,
        'empty' => $feelines ? '' : get_string('hmc_empty_fees', 'local_rtocompliance'),
        'buttons' => [['url' => $feeurl, 'label' => get_string('hmc_evidence', 'local_rtocompliance', html_entity_decode($evidence)), 'classes' => 'btn-outline-primary']],
    ],
    [
        'title' => get_string('hmc_card_obligations', 'local_rtocompliance'),
        'bullets' => [
            get_string('hmc_ob_1', 'local_rtocompliance'),
            get_string('hmc_ob_2', 'local_rtocompliance'),
            get_string('hmc_ob_3', 'local_rtocompliance'),
            get_string('hmc_ob_4', 'local_rtocompliance'),
            get_string('hmc_ob_5', 'local_rtocompliance'),
            get_string('hmc_ob_6', 'local_rtocompliance'),
            get_string('hmc_ob_7', 'local_rtocompliance'),
            get_string('hmc_ob_8', 'local_rtocompliance'),
        ],
        'buttons' => [
            $studenthandbooknotset
                ? ['url' => $declarationsendurl, 'label' => get_string('hmc_evidence', 'local_rtocompliance', html_entity_decode($evidence)),
                    'classes' => 'btn-outline-primary']
                : ['url' => $studenthandbookurl, 'label' => get_string('hmc_evidence_handbook', 'local_rtocompliance', html_entity_decode($evidence)),
                    'classes' => 'btn-outline-primary', 'external' => true],
            ['url' => $declarationsendurl, 'label' => get_string('hmc_senddeclaration', 'local_rtocompliance'), 'classes' => 'btn-primary'],
        ],
        'note' => $studenthandbooknotset ? get_string('hmc_note_handbook', 'local_rtocompliance') : '',
    ],
    [
        'title' => get_string('hmc_card_diversity', 'local_rtocompliance'),
        'warning' => $rtowebsitenotset
            ? get_string('hmc_warn_policies', 'local_rtocompliance') : '',
        'paragraphs' => $rtowebsitenotset ? [] : [get_string('hmc_policies_text', 'local_rtocompliance')],
        'policies' => $rtowebsitenotset ? [] : $policyitems,
        'empty' => (!$rtowebsitenotset && !$policyitems)
            ? get_string('hmc_empty_policies', 'local_rtocompliance') : '',
        'buttons' => array_merge(
            $rtowebsitenotset ? [] : [['url' => $rtowebsiteurl, 'label' => get_string('hmc_openwebsite', 'local_rtocompliance'),
                'classes' => 'btn-outline-secondary', 'external' => true]],
            [['url' => $declarationsendurl, 'label' => get_string('hmc_evidence_declaration', 'local_rtocompliance', html_entity_decode($evidence)),
                'classes' => 'btn-outline-primary']]
        ),
    ],
    [
        'title' => get_string('hmc_card_changes', 'local_rtocompliance'),
        'paragraphs' => $changelines,
        'empty' => $changelines ? '' : get_string('hmc_empty_changes', 'local_rtocompliance'),
        'buttons' => [['url' => $transitionsurl, 'label' => get_string('hmc_evidence', 'local_rtocompliance', html_entity_decode($evidence)),
            'classes' => 'btn-outline-primary']],
    ],
];
foreach ($cards as $i => $card) {
    $cards[$i]['hasbullets'] = !empty($card['bullets']);
    $cards[$i]['haspolicies'] = !empty($card['policies']);
}
$issues = [];
if (empty($policydocs)) {
    $issues[] = get_string('hmc_issue_policies', 'local_rtocompliance');
}
if ($rtowebsitenotset) {
    $issues[] = get_string('hmc_issue_website', 'local_rtocompliance');
}
if ($studenthandbooknotset) {
    $issues[] = get_string('hmc_issue_handbook', 'local_rtocompliance');
}
echo $OUTPUT->render_from_template('local_rtocompliance/help_marketingcards', [
    'cardshtml' => $OUTPUT->render_from_template('local_rtocompliance/marketing_cards', [
        'hasissues' => !empty($issues),
        'issuecount' => count($issues),
        'issues' => $issues,
        'cards' => $cards,
    ]),
    'marketingurl' => $settingsurl,
    'supporturl' => $studentsupporturl,
    'feeurl' => $feeurl,
    'transitionsurl' => $transitionsurl,
]);

echo $OUTPUT->footer();
