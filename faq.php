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
    'Frequently Asked Questions',
    'Plain-English answers to the ' . $totalq . ' most common questions, grouped into ' . count($faq) . ' topics. New here? Start at the top — or jump to a topic below.'
);


echo '<div class="rtoc-faq-wrap" id="rtoc-faq-top">';

// Jump-to-topic chips.
echo '<div class="rtoc-faq-jump">';
foreach ($faq as $i => $c) {
    echo '<a href="#rtoc-faq-cat-' . $i . '"><span class="n">' . ($i + 1) . '</span>' . s($c['cat']) . '</a>';
}
echo '</div>';

$chev = '<svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';

foreach ($faq as $i => $c) {
    echo '<section class="rtoc-faq-cat" id="rtoc-faq-cat-' . $i . '">';
    echo '<div class="rtoc-faq-cat-head">';
    echo '<span class="rtoc-faq-cat-num">' . ($i + 1) . '</span>';
    echo '<h2 class="rtoc-faq-cat-title">' . s($c['cat']) . ' <span class="rtoc-faq-cat-count">' . count($c['items']) . ' questions</span></h2>';
    echo '</div>';

    foreach ($c['items'] as $item) {
        echo '<details class="rtoc-faq-item">';
        echo '<summary class="rtoc-faq-q"><span class="qmark">Q</span><span>' . s($item['q']) . '</span>' . $chev . '</summary>';
        echo '<div class="rtoc-faq-a">';
        echo '<p>' . s($item['a']) . '</p>';
        $page = trim((string) ($item['page'] ?? ''));
        if ($page !== '') {
            $url = $siteurl . '/local/rtocompliance/' . $page;
            echo '<a class="rtoc-faq-golink" href="' . s($url) . '">Go to this page '
                . '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"></line><polyline points="12 5 19 12 12 19"></polyline></svg></a>';
        }
        echo '</div>';
        echo '</details>';
    }
    echo '<a class="rtoc-faq-top" href="#rtoc-faq-top">&uarr; Back to top</a>';
    echo '</section>';
}

// Still-stuck helper.
echo '<div class="rtoc-faq-help">';
echo '<h3>Still stuck?</h3>';
echo '<p>Ask the <strong>AI Assistant</strong> at the bottom-right of any page (1 credit per question) — it knows this software and the ASQA 2025 Standards and will link you straight to the right page. For detailed how-to guides, open the <a href="' . s($siteurl . '/local/rtocompliance/support.php') . '">Support page</a>.</p>';
echo '</div>';

echo '</div>'; // Wrap

echo $OUTPUT->footer();
