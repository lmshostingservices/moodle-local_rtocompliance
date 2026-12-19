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
$PAGE->set_title('Standard 2.1 — Pre-Enrolment Information Cards');
$PAGE->set_heading('Standard 2.1 — Pre-Enrolment Information Cards');

$PAGE->add_body_class("path-local-rtocompliance");

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header('Standard 2.1 — Pre-Enrolment Information', null, null, 'marketing_info');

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
        ['name' => 'Safe & Inclusive Learning Policy', 'link' => get_config('local_rtocompliance', 'policy_safe_learning_url') ?: ''],
        ['name' => 'Equity & Diversity Policy', 'link' => get_config('local_rtocompliance', 'policy_equity_url') ?: ''],
        ['name' => 'Cultural Safety Policy', 'link' => get_config('local_rtocompliance', 'policy_cultural_url') ?: ''],
        ['name' => 'Anti-Discrimination Policy', 'link' => get_config('local_rtocompliance', 'policy_antidiscrimination_url') ?: ''],
        ['name' => 'Student Code of Conduct', 'link' => get_config('local_rtocompliance', 'policy_codeofconduct_url') ?: ''],
    ];
}

echo html_writer::start_div('compliance-container');

echo html_writer::start_div('compliance-header');
echo html_writer::tag('h2', 'Standard 2.1 — Information about the organisation and training products');
echo html_writer::end_div();


// Standard 2.1 cards and their self-check, rendered from a template.
$settingsurl = (new moodle_url('/local/rtocompliance/marketing_info.php'))->out(false);
$evidence = '&#128270; ';
// Support services come from the Student Support page, which saves its checklists on the server.
$supportstate = json_decode((string) get_config('local_rtocompliance', 'support_state'), true);
$supportlist = array_keys((array) ($supportstate['supportServices'] ?? []));
$feelines = array_values(array_filter([
    $feedata['total'] !== '' ? 'Total: ' . $feedata['total'] : '',
    (string) $feedata['payment'],
    (string) $feedata['refund'],
]));
$changelines = array_map(fn($c) => $c['date'] . ': ' . $c['message'], $changesdata);
$policyitems = array_map(fn($p) => [
    'name' => $p['name'],
    'link' => $p['link'],
    'settingsurl' => $settingsurl,
], $policydocs);
$websitebutton = $rtowebsitenotset
    ? ['url' => $settingsurl, 'label' => 'Configure RTO Website URL', 'classes' => 'btn-warning']
    : ['url' => $rtowebsiteurl, 'label' => html_entity_decode($evidence) . 'Show Evidence (Public Website)',
        'classes' => 'btn-outline-primary', 'external' => true];
$cards = [
    [
        'title' => 'Training Product Information',
        'warning' => $rtowebsitenotset ? 'RTO website URL not configured — auditors cannot view the public course catalogue.' : '',
        'buttons' => [$websitebutton],
    ],
    [
        'title' => 'Support Services (Training + Wellbeing)',
        'bullets' => $supportlist,
        'empty' => $supportlist ? '' : 'No support services recorded — visit Student Support',
        'buttons' => [['url' => $studentsupporturl, 'label' => html_entity_decode($evidence) . 'Show Evidence',
            'classes' => 'btn-outline-primary']],
    ],
    [
        'title' => 'Fees, Costs & Refunds',
        'paragraphs' => $feelines,
        'empty' => $feelines ? '' : 'No fee record on file',
        'buttons' => [['url' => $feeurl, 'label' => html_entity_decode($evidence) . 'Show Evidence', 'classes' => 'btn-outline-primary']],
    ],
    [
        'title' => 'Student Obligations',
        'bullets' => [
            'Student Handbook — rights & obligations',
            'Student behaviour expectations & code of conduct',
            'How to lodge complaints & appeals',
            'Responsibility to participate in training & assessment',
            'Requirement to provide accurate information & evidence',
            'Obligation to complete assessments honestly (no plagiarism)',
            'Support services & adjustments available',
            'Acknowledgement that this information was provided prior to/at enrolment',
        ],
        'buttons' => [
            $studenthandbooknotset
                ? ['url' => $declarationsendurl, 'label' => html_entity_decode($evidence) . 'Show Evidence',
                    'classes' => 'btn-outline-primary']
                : ['url' => $studenthandbookurl, 'label' => html_entity_decode($evidence) . 'Show Evidence (Student Handbook)',
                    'classes' => 'btn-outline-primary', 'external' => true],
            ['url' => $declarationsendurl, 'label' => 'Send Declaration to Students', 'classes' => 'btn-primary'],
        ],
        'note' => $studenthandbooknotset ? 'Student Handbook URL not configured — set it in Plugin Settings › Student Handbook URL'
            . ' to link directly to your handbook.' : '',
    ],
    [
        'title' => 'Diversity and Inclusion Policies (Standard 2.5)',
        'warning' => $rtowebsitenotset
            ? 'RTO website URL not configured — set it in RTO Settings so the policy menu item is accessible.' : '',
        'paragraphs' => $rtowebsitenotset ? [] : ['Policies are published on the RTO\'s website. Prospective and current students'
            . ' can access them via the Policies menu item there.'],
        'policies' => $rtowebsitenotset ? [] : $policyitems,
        'empty' => (!$rtowebsitenotset && !$policyitems)
            ? 'No policy documents configured — add policy URLs in RTO Settings.' : '',
        'buttons' => array_merge(
            $rtowebsitenotset ? [] : [['url' => $rtowebsiteurl, 'label' => 'Open RTO Website',
                'classes' => 'btn-outline-secondary', 'external' => true]],
            [['url' => $declarationsendurl, 'label' => html_entity_decode($evidence) . 'Show Evidence (Declaration by Students)',
                'classes' => 'btn-outline-primary']]
        ),
    ],
    [
        'title' => 'Changes to Training',
        'paragraphs' => $changelines,
        'empty' => $changelines ? '' : 'No transitions recorded',
        'buttons' => [['url' => $transitionsurl, 'label' => html_entity_decode($evidence) . 'Show Evidence',
            'classes' => 'btn-outline-primary']],
    ],
];
foreach ($cards as $i => $card) {
    $cards[$i]['hasbullets'] = !empty($card['bullets']);
    $cards[$i]['haspolicies'] = !empty($card['policies']);
}
$issues = [];
if (empty($policydocs)) {
    $issues[] = 'Diversity & Inclusion: no policy documents configured — add URLs in Plugin Settings';
}
if ($rtowebsitenotset) {
    $issues[] = 'RTO website URL not configured — auditors cannot view the public course catalogue (Plugin Settings › Website)';
}
if ($studenthandbooknotset) {
    $issues[] = 'Student Handbook URL not configured — Show Evidence links to Declaration page as fallback'
        . ' (Plugin Settings › Student Handbook URL)';
}
echo $OUTPUT->render_from_template('local_rtocompliance/marketing_cards', [
    'hasissues' => !empty($issues),
    'issuecount' => count($issues),
    'issues' => $issues,
    'cards' => $cards,
]);

// Related.
echo html_writer::start_div('', ['style' => 'margin-top:2rem;padding:1.5rem;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;']);
echo html_writer::tag('h4', 'Related pages', ['style' => 'margin:0 0 0.75rem;color:#0369a1;']);
echo '<div style="display:flex;flex-wrap:wrap;gap:0.75rem;">';
echo '<a href="' . (new moodle_url('/local/rtocompliance/marketing_info.php'))->out() . '" class="btn btn-outline-primary btn-sm">Marketing Information</a>';
echo '<a href="' . $studentsupporturl . '" class="btn btn-outline-primary btn-sm">Student Support</a>';
echo '<a href="' . $feeurl . '" class="btn btn-outline-primary btn-sm">Fee Protection</a>';
echo '<a href="' . $transitionsurl . '" class="btn btn-outline-primary btn-sm">Training Product Transitions</a>';
echo '</div>';
echo html_writer::end_div();

echo html_writer::end_div(); // compliance-container

echo $OUTPUT->footer();
