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
 * RTO Compliance plugin — faq.php.
 *
 * A beautiful, plain-English FAQ: 100 questions across 20 categories, rendered as a
 * pure-CSS accordion (no JavaScript, so it is CSP-safe). The same content
 * (local_rtocompliance_faq_data()) also trains the AI assistant.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/faq_content.php');

admin_externalpage_setup('local_rtocompliance_faq');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

$PAGE->set_url(new moodle_url('/local/rtocompliance/faq.php'));
$PAGE->set_title(get_string('faq_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('faq_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');

$siteurl = rtrim((string) $CFG->wwwroot, '/');
$faq = local_rtocompliance_faq_data();
$totalq = 0;
foreach ($faq as $c) {
    $totalq += count($c['items']);
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('faq_title', 'local_rtocompliance'));

echo local_rtocompliance_page_banner(
    get_string('hfaq_banner_title', 'local_rtocompliance'),
    get_string('hfaq_banner_sub', 'local_rtocompliance', (object) ['total' => $totalq, 'topics' => count($faq)])
);

$categories = [];
foreach ($faq as $i => $c) {
    $items = [];
    foreach ($c['items'] as $item) {
        $page = trim((string) ($item['page'] ?? ''));
        $items[] = [
            'question' => $item['q'],
            'answer' => $item['a'],
            'url' => $page !== '' ? $siteurl . '/local/rtocompliance/' . $page : '',
        ];
    }
    $categories[] = [
        'num' => $i + 1,
        'anchor' => 'rtoc-faq-cat-' . $i,
        'title' => $c['cat'],
        'count' => count($c['items']),
        'items' => $items,
    ];
}
echo $OUTPUT->render_from_template('local_rtocompliance/help_faq', [
    'categories' => $categories,
    'stucktext' => get_string('hfaq_stuck_text', 'local_rtocompliance', s($siteurl . '/local/rtocompliance/support.php')),
]);

echo $OUTPUT->footer();
