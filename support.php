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
 * RTO Compliance plugin — support.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// SUPPORT-DIAG-REMOVED (v5.9.415): the v5.9.50 step-by-step breadcrumb block that
// wrote a /tmp file, spammed error_log, registered a shutdown handler and wrote the
// Moodle config table four times on EVERY Help-page load has been removed — the past
// HTTP 500 it was chasing is long resolved and the diagnostics were pure overhead.
require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_supportinternal');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_title(get_string('support_docs', 'local_rtocompliance'));
$PAGE->set_heading(get_string('pluginname', 'local_rtocompliance'));


// FIX-SUPPORT-ICON-REDECLARE (v5.9.50): guard against "Cannot redeclare function support_icon"
// if this file is somehow loaded twice under different path contexts (same root cause as
// FIX-SOA-ISSUE-500 — PSR-4 autoloader + explicit require path conflict).
if (!function_exists('local_rtocompliance_support_icon')) {
    function local_rtocompliance_support_icon($name, $class = '') {
        $icons = [
        'layout-dashboard' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>',
        'user-check' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>',
        'users' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'eye' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>',
        'award' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>',
        'database' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/></svg>',
        'bar-chart' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
        'message-circle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 21 1.9-5.7a8.5 8.5 0 1 1 3.8 3.8z"/></svg>',
        'handshake' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m11 17 2 2a1 1 0 1 0 3-3"/><path d="m14 14 2.5 2.5a1 1 0 1 0 3-3l-3.88-3.88a3 3 0 0 0-4.24 0l-.88.88a1 1 0 1 1-3-3l2.81-2.81a5.79 5.79 0 0 1 7.06-.87l.47.28a2 2 0 0 0 1.42.25L21 4"/><path d="m21 3 1 11h-2"/><path d="M3 3 2 14l6.5 6.5a1 1 0 1 0 3-3"/><path d="M3 4h8"/></svg>',
        'building' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/></svg>',
        'wallet' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12V7H5a2 2 0 0 1 0-4h14v4"/><path d="M3 5v14a2 2 0 0 0 2 2h16v-5"/><path d="M18 12a2 2 0 0 0 0 4h4v-4Z"/></svg>',
        'shield' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/></svg>',
        'clipboard-list' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4"/><path d="M12 16h4"/><path d="M8 11h.01"/><path d="M8 16h.01"/></svg>',
        'check-circle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
        'arrow-right' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>',
        'arrow-left' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>',
        'search' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>',
        'book-open' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>',
        'chevron-down' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>',
        'chevron-right' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg>',
        'help-circle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>',
        'lightbulb' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 14c.2-1 .7-1.7 1.5-2.5 1-.9 1.5-2.2 1.5-3.5A6 6 0 0 0 6 8c0 1 .2 2.2 1.5 3.5.7.7 1.3 1.5 1.5 2.5"/><path d="M9 18h6"/><path d="M10 22h4"/></svg>',
        'rocket' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z"/><path d="m12 15-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z"/><path d="M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0"/><path d="M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5"/></svg>',
        'graduation-cap' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>',
        'play-circle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polygon points="10 8 16 12 10 16 10 8"/></svg>',
        'settings' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>',
        'user-plus' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>',
        'file-text' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/></svg>',
        'target' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg>',
        'star' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
        ];

        $svg = $icons[$name] ?? $icons['help-circle'];
        $svg = preg_replace('/<svg /', '<svg width="20" height="20" ', $svg);
        $classes = 'support-icon' . ($class ? ' ' . $class : '');
        return '<span class="' . $classes . '">' . $svg . '</span>';
    }
} // End if (!function_exists('support_icon'))

$PAGE->add_body_class("path-local-rtocompliance");

$faqurl = (new moodle_url('/local/rtocompliance/faq.php'))->out(false);
$rtoname = get_config('local_rtocompliance', 'rtoname') ?: get_string('hsup_yourrto', 'local_rtocompliance');

$getstartedsteps = [
    [
        'number' => '1',
        'icon' => 'settings',
        'title' => get_string('hsupgs_1_title', 'local_rtocompliance'),
        'description' => get_string('hsupgs_1_description', 'local_rtocompliance'),
        'link' => new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_settings']),
        'link_text' => get_string('hsupgs_1_linktext', 'local_rtocompliance'),
        'color' => 'sky',
    ],
    [
        'number' => '2',
        'icon' => 'book-open',
        'title' => get_string('hsupgs_2_title', 'local_rtocompliance'),
        'description' => get_string('hsupgs_2_description', 'local_rtocompliance'),
        'link' => new moodle_url('/local/rtocompliance/qualbuilder.php'),
        'link_text' => get_string('hsupm_qualbuilder_linktext', 'local_rtocompliance'),
        'color' => 'purple',
    ],
    [
        'number' => '3',
        'icon' => 'user-plus',
        'title' => get_string('hsupgs_3_title', 'local_rtocompliance'),
        'description' => get_string('hsupgs_3_description', 'local_rtocompliance'),
        'link' => new moodle_url('/local/rtocompliance/students.php'),
        'link_text' => get_string('hsupm_students_linktext', 'local_rtocompliance'),
        'color' => 'blue',
    ],
    [
        'number' => '4',
        'icon' => 'user-check',
        'title' => get_string('hsupgs_4_title', 'local_rtocompliance'),
        'description' => get_string('hsupgs_4_description', 'local_rtocompliance'),
        'link' => new moodle_url('/local/rtocompliance/trainers.php'),
        'link_text' => get_string('hsupm_trainers_linktext', 'local_rtocompliance'),
        'color' => 'amber',
    ],
    [
        'number' => '5',
        'icon' => 'target',
        'title' => get_string('hsupgs_5_title', 'local_rtocompliance'),
        'description' => get_string('hsupgs_5_description', 'local_rtocompliance'),
        'link' => new moodle_url('/local/rtocompliance/qualbuilder_results.php'),
        'link_text' => get_string('hsupm_qualresults_linktext', 'local_rtocompliance'),
        'color' => 'emerald',
    ],
    [
        'number' => '6',
        'icon' => 'award',
        'title' => get_string('hsupgs_6_title', 'local_rtocompliance'),
        'description' => get_string('hsupgs_6_description', 'local_rtocompliance'),
        'link' => new moodle_url('/local/rtocompliance/certificates.php'),
        'link_text' => get_string('hsupm_certificates_linktext', 'local_rtocompliance'),
        'color' => 'green',
    ],
];

$whatsnew = [
    get_string('hsupwn_1', 'local_rtocompliance'),
    get_string('hsupwn_2', 'local_rtocompliance'),
    get_string('hsupwn_3', 'local_rtocompliance'),
    get_string('hsupwn_4', 'local_rtocompliance'),
    get_string('hsupwn_5', 'local_rtocompliance'),
    get_string('hsupwn_6', 'local_rtocompliance'),
    get_string('hsupwn_7', 'local_rtocompliance'),
    get_string('hsupwn_8', 'local_rtocompliance'),
    get_string('hsupwn_9', 'local_rtocompliance'),
    get_string('hsupwn_10', 'local_rtocompliance'),
    get_string('hsupwn_11', 'local_rtocompliance'),
    get_string('hsupwn_12', 'local_rtocompliance'),
    get_string('hsupwn_13', 'local_rtocompliance'),
    get_string('hsupwn_14', 'local_rtocompliance'),
    get_string('hsupwn_15', 'local_rtocompliance'),
    get_string('hsupwn_16', 'local_rtocompliance'),
    get_string('hsupwn_17', 'local_rtocompliance'),
    get_string('hsupwn_18', 'local_rtocompliance'),
    get_string('hsupwn_19', 'local_rtocompliance'),
    get_string('hsupwn_20', 'local_rtocompliance'),
    get_string('hsupwn_21', 'local_rtocompliance'),
];
$supportmodules = [

    // ── COMPLIANCE HEALTH ──────────────────────────────────────────────────
    [
        'anchor'      => 'compliancehealth',
        'icon'        => 'shield',
        'color'       => 'rose',
        'title'       => get_string('compliancehealth', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_compliancehealth_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_compliancehealth_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_compliancehealth_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_compliancehealth_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/compliance_health.php'),
        'link_text'   => get_string('hsupm_compliancehealth_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_compliancehealth_howto_1', 'local_rtocompliance'),
            get_string('hsupm_compliancehealth_howto_2', 'local_rtocompliance'),
            get_string('hsupm_compliancehealth_howto_3', 'local_rtocompliance'),
            get_string('hsupm_compliancehealth_howto_4', 'local_rtocompliance'),
            get_string('hsupm_compliancehealth_howto_5', 'local_rtocompliance'),
        ],
    ],

    // ── ASQA COMPLIANCE MAPPING ────────────────────────────────────────────
    [
        'anchor'      => 'asqamap',
        'icon'        => 'check-circle',
        'color'       => 'teal',
        'title'       => get_string('asqamap', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_asqamap_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_asqamap_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_asqamap_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_asqamap_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/asqa_standards_map.php'),
        'link_text'   => get_string('hsupm_asqamap_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_asqamap_howto_1', 'local_rtocompliance'),
            get_string('hsupm_asqamap_howto_2', 'local_rtocompliance'),
            get_string('hsupm_asqamap_howto_3', 'local_rtocompliance'),
            get_string('hsupm_asqamap_howto_4', 'local_rtocompliance'),
        ],
    ],

    // ── DASHBOARD ──────────────────────────────────────────────────────────
    [
        'anchor'      => 'dashboard',
        'icon'        => 'layout-dashboard',
        'color'       => 'sky',
        'title'       => get_string('dashboard', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_dashboard_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_dashboard_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_dashboard_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_dashboard_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/index.php'),
        'link_text'   => get_string('hsupm_dashboard_linktext', 'local_rtocompliance'),
    ],

    // ── QA1 – TRAINING & ASSESSMENT ────────────────────────────────────────
    [
        'anchor'      => 'tas',
        'icon'        => 'clipboard-list',
        'color'       => 'amber',
        'title'       => get_string('hsupm_tas_title', 'local_rtocompliance'),
        'subtitle'    => get_string('tas', 'local_rtocompliance'),
        'description' => get_string('hsupm_tas_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_tas_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_tas_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/tas.php'),
        'link_text'   => get_string('hsupm_tas_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_tas_howto_1', 'local_rtocompliance'),
            get_string('hsupm_tas_howto_2', 'local_rtocompliance'),
            get_string('hsupm_tas_howto_3', 'local_rtocompliance'),
            get_string('hsupm_tas_howto_4', 'local_rtocompliance'),
            get_string('hsupm_tas_howto_5', 'local_rtocompliance'),
            get_string('hsupm_tas_howto_6', 'local_rtocompliance'),
            get_string('hsupm_tas_howto_7', 'local_rtocompliance'),
            get_string('hsupm_tas_howto_8', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'validation',
        'icon'        => 'check-circle',
        'color'       => 'blue',
        'title'       => get_string('validation', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_validation_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_validation_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_validation_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_validation_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/validation.php'),
        'link_text'   => get_string('trainer_validation_open', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_validation_howto_1', 'local_rtocompliance'),
            get_string('hsupm_validation_howto_2', 'local_rtocompliance'),
            get_string('hsupm_validation_howto_3', 'local_rtocompliance'),
            get_string('hsupm_validation_howto_4', 'local_rtocompliance'),
            get_string('hsupm_validation_howto_5', 'local_rtocompliance'),
            get_string('hsupm_validation_howto_6', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'rpl',
        'icon'        => 'rpl',
        'color'       => 'teal',
        'title'       => get_string('rpl_credit', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_rpl_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_rpl_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_rpl_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_rpl_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/rpl.php'),
        'link_text'   => get_string('hsupm_rpl_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_rpl_howto_1', 'local_rtocompliance'),
            get_string('hsupm_rpl_howto_2', 'local_rtocompliance'),
            get_string('hsupm_rpl_howto_3', 'local_rtocompliance'),
            get_string('hsupm_rpl_howto_4', 'local_rtocompliance'),
            get_string('hsupm_rpl_howto_5', 'local_rtocompliance'),
            get_string('hsupm_rpl_howto_6', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'locations',
        'icon'        => 'building-2',
        'color'       => 'sky',
        'title'       => get_string('delivery_locations', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_locations_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_locations_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_locations_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_locations_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/locations.php'),
        'link_text'   => get_string('hsupm_locations_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_locations_howto_1', 'local_rtocompliance'),
            get_string('hsupm_locations_howto_2', 'local_rtocompliance'),
            get_string('hsupm_locations_howto_3', 'local_rtocompliance'),
            get_string('hsupm_locations_howto_4', 'local_rtocompliance'),
            get_string('hsupm_locations_howto_5', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'transitions',
        'icon'        => 'refresh',
        'color'       => 'amber',
        'title'       => get_string('transitions', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_transitions_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_transitions_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_validation_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_transitions_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/transitions.php'),
        'link_text'   => get_string('hsupm_transitions_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_transitions_howto_1', 'local_rtocompliance'),
            get_string('hsupm_transitions_howto_2', 'local_rtocompliance'),
            get_string('hsupm_transitions_howto_3', 'local_rtocompliance'),
            get_string('hsupm_transitions_howto_4', 'local_rtocompliance'),
            get_string('hsupm_transitions_howto_5', 'local_rtocompliance'),
            get_string('hsupm_transitions_howto_6', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'qualbuilder',
        'icon'        => 'book-open',
        'color'       => 'purple',
        'title'       => get_string('qualificationbuilder', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_qualbuilder_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_qualbuilder_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_qualbuilder_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_qualbuilder_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/qualbuilder.php'),
        'link_text'   => get_string('hsupm_qualbuilder_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_qualbuilder_howto_1', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_2', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_3', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_4', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_5', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_6', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_7', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_8', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_9', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_10', 'local_rtocompliance'),
            get_string('hsupm_qualbuilder_howto_11', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'qualresults',
        'icon'        => 'bar-chart',
        'color'       => 'emerald',
        'title'       => get_string('student_results', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_qualresults_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_qualresults_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_qualresults_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_qualresults_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/qualbuilder_results.php'),
        'link_text'   => get_string('hsupm_qualresults_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_qualresults_howto_1', 'local_rtocompliance'),
            get_string('hsupm_qualresults_howto_2', 'local_rtocompliance'),
            get_string('hsupm_qualresults_howto_3', 'local_rtocompliance'),
            get_string('hsupm_qualresults_howto_4', 'local_rtocompliance'),
            get_string('hsupm_qualresults_howto_5', 'local_rtocompliance'),
            get_string('hsupm_qualresults_howto_6', 'local_rtocompliance'),
        ],
    ],

    // ── QA2 – STUDENT SUPPORT ──────────────────────────────────────────────
    [
        'anchor'      => 'marketing',
        'icon'        => 'info',
        'color'       => 'blue',
        'title'       => get_string('lib_hc_marketing_info_title', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_marketing_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_marketing_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_marketing_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_marketing_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/marketing_info.php'),
        'link_text'   => get_string('hsupm_marketing_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_marketing_howto_1', 'local_rtocompliance'),
            get_string('hsupm_marketing_howto_2', 'local_rtocompliance'),
            get_string('hsupm_marketing_howto_3', 'local_rtocompliance'),
            get_string('hsupm_marketing_howto_4', 'local_rtocompliance'),
            get_string('hsupm_marketing_howto_5', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'students',
        'icon'        => 'users',
        'color'       => 'blue',
        'title'       => get_string('student_records', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_students_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_students_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_students_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_students_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/students.php'),
        'link_text'   => get_string('hsupm_students_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_students_howto_1', 'local_rtocompliance'),
            get_string('hsupm_students_howto_2', 'local_rtocompliance'),
            get_string('hsupm_students_howto_3', 'local_rtocompliance'),
            get_string('hsupm_students_howto_4', 'local_rtocompliance'),
            get_string('hsupm_students_howto_5', 'local_rtocompliance'),
            get_string('hsupm_students_howto_6', 'local_rtocompliance'),
            get_string('hsupm_students_howto_7', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'studentsupport',
        'icon'        => 'users',
        'color'       => 'teal',
        'title'       => get_string('hsupm_studentsupport_title', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_studentsupport_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_studentsupport_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_studentsupport_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_studentsupport_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/student_support.php'),
        'link_text'   => get_string('hsupm_studentsupport_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_studentsupport_howto_1', 'local_rtocompliance'),
            get_string('hsupm_studentsupport_howto_2', 'local_rtocompliance'),
            get_string('hsupm_studentsupport_howto_3', 'local_rtocompliance'),
            get_string('hsupm_studentsupport_howto_4', 'local_rtocompliance'),
            get_string('hsupm_studentsupport_howto_5', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'suitability',
        'icon'        => 'check-sq',
        'color'       => 'purple',
        'title'       => get_string('hsupm_suitability_title', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_suitability_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_suitability_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_suitability_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_suitability_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/suitability_send.php', ['userid' => 0]),
        'link_text'   => get_string('hsupm_suitability_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_suitability_howto_1', 'local_rtocompliance'),
            get_string('hsupm_suitability_howto_2', 'local_rtocompliance'),
            get_string('hsupm_suitability_howto_3', 'local_rtocompliance'),
            get_string('hsupm_suitability_howto_4', 'local_rtocompliance'),
            get_string('hsupm_suitability_howto_5', 'local_rtocompliance'),
            get_string('hsupm_suitability_howto_6', 'local_rtocompliance'),
            get_string('hsupm_suitability_howto_7', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'certificates',
        'icon'        => 'award',
        'color'       => 'green',
        'title'       => get_string('certificates', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_certificates_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_certificates_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_qualresults_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_certificates_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/certificates.php'),
        'link_text'   => get_string('hsupm_certificates_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_certificates_howto_1', 'local_rtocompliance'),
            get_string('hsupm_certificates_howto_2', 'local_rtocompliance'),
            get_string('hsupm_certificates_howto_3', 'local_rtocompliance'),
            get_string('hsupm_certificates_howto_4', 'local_rtocompliance'),
            get_string('hsupm_certificates_howto_5', 'local_rtocompliance'),
            get_string('hsupm_certificates_howto_6', 'local_rtocompliance'),
            get_string('hsupm_certificates_howto_7', 'local_rtocompliance'),
            get_string('hsupm_certificates_howto_8', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'certtemplates',
        'icon'        => 'layout',
        'color'       => 'purple',
        'title'       => get_string('cert_templates', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_certtemplates_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_certtemplates_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_qualresults_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_certtemplates_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/cert_templates.php'),
        'link_text'   => get_string('hsupm_certtemplates_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_certtemplates_howto_1', 'local_rtocompliance'),
            get_string('hsupm_certtemplates_howto_2', 'local_rtocompliance'),
            get_string('hsupm_certtemplates_howto_3', 'local_rtocompliance'),
            get_string('hsupm_certtemplates_howto_4', 'local_rtocompliance'),
            get_string('hsupm_certtemplates_howto_5', 'local_rtocompliance'),
            get_string('hsupm_certtemplates_howto_6', 'local_rtocompliance'),
            get_string('hsupm_certtemplates_howto_7', 'local_rtocompliance'),
            get_string('hsupm_certtemplates_howto_8', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'certtest',
        'icon'        => 'play-sq',
        'color'       => 'emerald',
        'title'       => get_string('lib_hc_cert_test_title', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_certtest_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_certtest_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_qualresults_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_certtest_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/cert_test.php'),
        'link_text'   => get_string('hsupm_certtest_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_certtest_howto_1', 'local_rtocompliance'),
            get_string('hsupm_certtest_howto_2', 'local_rtocompliance'),
            get_string('hsupm_certtest_howto_3', 'local_rtocompliance'),
            get_string('hsupm_certtest_howto_4', 'local_rtocompliance'),
            get_string('hsupm_certtest_howto_5', 'local_rtocompliance'),
            get_string('hsupm_certtest_howto_6', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'natvalidate',
        'icon'        => 'check-circle',
        'color'       => 'emerald',
        'title'       => get_string('natvalidate', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_natvalidate_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_natvalidate_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_natvalidate_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_natvalidate_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/nat_validate.php'),
        'link_text'   => get_string('hsupm_natvalidate_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_natvalidate_howto_1', 'local_rtocompliance'),
            get_string('hsupm_natvalidate_howto_2', 'local_rtocompliance'),
            get_string('hsupm_natvalidate_howto_3', 'local_rtocompliance'),
            get_string('hsupm_natvalidate_howto_4', 'local_rtocompliance'),
            get_string('hsupm_natvalidate_howto_5', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'natexport',
        'icon'        => 'database',
        'color'       => 'blue',
        'title'       => get_string('hsupm_natexport_title', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_natexport_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_natexport_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_students_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_natexport_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/natexport.php'),
        'link_text'   => get_string('hsupm_natexport_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_natexport_howto_1', 'local_rtocompliance'),
            get_string('hsupm_natexport_howto_2', 'local_rtocompliance'),
            get_string('hsupm_natexport_howto_3', 'local_rtocompliance'),
            get_string('hsupm_natexport_howto_4', 'local_rtocompliance'),
            get_string('hsupm_natexport_howto_5', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'statefunding',
        'icon'        => 'wallet',
        'color'       => 'emerald',
        'title'       => get_string('statefunding_settings', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_statefunding_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_statefunding_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_statefunding_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_statefunding_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/plugin_settings.php', ['section' => 'local_rtocompliance_statefunding']),
        'link_text'   => get_string('hsupm_statefunding_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_statefunding_howto_1', 'local_rtocompliance'),
            get_string('hsupm_statefunding_howto_2', 'local_rtocompliance'),
            get_string('hsupm_statefunding_howto_3', 'local_rtocompliance'),
            get_string('hsupm_statefunding_howto_4', 'local_rtocompliance'),
            get_string('hsupm_statefunding_howto_5', 'local_rtocompliance'),
            get_string('hsupm_statefunding_howto_6', 'local_rtocompliance'),
            get_string('hsupm_statefunding_howto_7', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'dataimport',
        'icon'        => 'upload',
        'color'       => 'sky',
        'title'       => get_string('lib_hc_data_import_title', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_dataimport_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_dataimport_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_students_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_dataimport_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/data_import.php'),
        'link_text'   => get_string('hsupm_dataimport_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_dataimport_howto_1', 'local_rtocompliance'),
            get_string('hsupm_dataimport_howto_2', 'local_rtocompliance'),
            get_string('hsupm_dataimport_howto_3', 'local_rtocompliance'),
            get_string('hsupm_dataimport_howto_4', 'local_rtocompliance'),
            get_string('hsupm_dataimport_howto_5', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'surveys',
        'icon'        => 'message',
        'color'       => 'rose',
        'title'       => get_string('surveys', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_surveys_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_surveys_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_surveys_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_surveys_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/surveys.php'),
        'link_text'   => get_string('hsupm_surveys_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_surveys_howto_1', 'local_rtocompliance'),
            get_string('hsupm_surveys_howto_2', 'local_rtocompliance'),
            get_string('hsupm_surveys_howto_3', 'local_rtocompliance'),
            get_string('hsupm_surveys_howto_4', 'local_rtocompliance'),
            get_string('hsupm_surveys_howto_5', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'complaints',
        'icon'        => 'message-circle',
        'color'       => 'rose',
        'title'       => get_string('complaints_appeals', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_complaints_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_complaints_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_complaints_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_complaints_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/complaints.php'),
        'link_text'   => get_string('hsupm_complaints_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_complaints_howto_1', 'local_rtocompliance'),
            get_string('hsupm_complaints_howto_2', 'local_rtocompliance'),
            get_string('hsupm_complaints_howto_3', 'local_rtocompliance'),
            get_string('hsupm_complaints_howto_4', 'local_rtocompliance'),
            get_string('hsupm_complaints_howto_5', 'local_rtocompliance'),
            get_string('hsupm_complaints_howto_6', 'local_rtocompliance'),
        ],
    ],

    // ── QA3 – VET WORKFORCE ────────────────────────────────────────────────
    [
        'anchor'      => 'workforce',
        'icon'        => 'users',
        'color'       => 'sky',
        'title'       => get_string('hsupm_workforce_title', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_workforce_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_workforce_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_workforce_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_workforce_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/workforce_management.php'),
        'link_text'   => get_string('hsupm_workforce_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_workforce_howto_1', 'local_rtocompliance'),
            get_string('hsupm_workforce_howto_2', 'local_rtocompliance'),
            get_string('hsupm_workforce_howto_3', 'local_rtocompliance'),
            get_string('hsupm_workforce_howto_4', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'trainers',
        'icon'        => 'user-check',
        'color'       => 'amber',
        'title'       => get_string('trainers', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_trainers_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_trainers_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_workforce_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_trainers_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/trainers.php'),
        'link_text'   => get_string('hsupm_trainers_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_trainers_howto_1', 'local_rtocompliance'),
            get_string('hsupm_trainers_howto_2', 'local_rtocompliance'),
            get_string('hsupm_trainers_howto_3', 'local_rtocompliance'),
            get_string('hsupm_trainers_howto_4', 'local_rtocompliance'),
            get_string('hsupm_trainers_howto_5', 'local_rtocompliance'),
            get_string('hsupm_trainers_howto_6', 'local_rtocompliance'),
            get_string('hsupm_trainers_howto_7', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'supervision',
        'icon'        => 'eye',
        'color'       => 'purple',
        'title'       => get_string('supervision_log', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_supervision_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_supervision_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_workforce_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_supervision_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/supervision.php'),
        'link_text'   => get_string('hsupm_supervision_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_supervision_howto_1', 'local_rtocompliance'),
            get_string('hsupm_supervision_howto_2', 'local_rtocompliance'),
            get_string('hsupm_supervision_howto_3', 'local_rtocompliance'),
            get_string('hsupm_supervision_howto_4', 'local_rtocompliance'),
            get_string('hsupm_supervision_howto_5', 'local_rtocompliance'),
            get_string('hsupm_supervision_howto_6', 'local_rtocompliance'),
        ],
    ],

    // ── QA4 – GOVERNANCE ───────────────────────────────────────────────────
    [
        'anchor'      => 'governance',
        'icon'        => 'building',
        'color'       => 'purple',
        'title'       => get_string('category_governance', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_governance_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_governance_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_governance_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_governance_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/governance.php'),
        'link_text'   => get_string('hsupm_governance_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_governance_howto_1', 'local_rtocompliance'),
            get_string('hsupm_governance_howto_2', 'local_rtocompliance'),
            get_string('hsupm_governance_howto_3', 'local_rtocompliance'),
            get_string('hsupm_governance_howto_4', 'local_rtocompliance'),
            get_string('hsupm_governance_howto_5', 'local_rtocompliance'),
        ],
    ],
    [
        'anchor'      => 'risk',
        'icon'        => 'shield',
        'color'       => 'rose',
        'title'       => get_string('risk_management', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_risk_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_risk_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_dashboard_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_risk_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/risk.php'),
        'link_text'   => get_string('hsupm_risk_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_risk_howto_1', 'local_rtocompliance'),
            get_string('hsupm_risk_howto_2', 'local_rtocompliance'),
            get_string('hsupm_risk_howto_3', 'local_rtocompliance'),
            get_string('hsupm_risk_howto_4', 'local_rtocompliance'),
            get_string('hsupm_risk_howto_5', 'local_rtocompliance'),
            get_string('hsupm_risk_howto_6', 'local_rtocompliance'),
        ],
    ],

    // ── COMPLIANCE STANDARDS ───────────────────────────────────────────────
    [
        'anchor'      => 'thirdparty',
        'icon'        => 'handshake',
        'color'       => 'teal',
        'title'       => get_string('thirdparty', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_thirdparty_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_thirdparty_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_thirdparty_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_thirdparty_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/thirdparty.php'),
        'link_text'   => get_string('hsupm_thirdparty_linktext', 'local_rtocompliance'),
    ],
    [
        'anchor'      => 'feeprotection',
        'icon'        => 'wallet',
        'color'       => 'green',
        'title'       => get_string('feeprotection', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_feeprotection_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_feeprotection_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_feeprotection_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_feeprotection_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/feeprotection.php'),
        'link_text'   => get_string('hsupm_feeprotection_linktext', 'local_rtocompliance'),
    ],
    [
        'anchor'      => 'insurance',
        'icon'        => 'umbrella',
        'color'       => 'teal',
        'title'       => get_string('insurance', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_insurance_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_insurance_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_insurance_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_insurance_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/insurance.php'),
        'link_text'   => get_string('hsupm_insurance_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_insurance_howto_1', 'local_rtocompliance'),
            get_string('hsupm_insurance_howto_2', 'local_rtocompliance'),
            get_string('hsupm_insurance_howto_3', 'local_rtocompliance'),
            get_string('hsupm_insurance_howto_4', 'local_rtocompliance'),
            get_string('hsupm_insurance_howto_5', 'local_rtocompliance'),
        ],
    ],

    // ── PRACTICE GUIDES ────────────────────────────────────────────────────
    [
        'anchor'      => 'practiceguides',
        'icon'        => 'scale',
        'color'       => 'sky',
        'title'       => get_string('hsupm_practiceguides_title', 'local_rtocompliance'),
        'subtitle'    => get_string('hsupm_practiceguides_subtitle', 'local_rtocompliance'),
        'description' => get_string('hsupm_practiceguides_description', 'local_rtocompliance'),
        'clause_ref'  => get_string('hsupm_practiceguides_clauseref', 'local_rtocompliance'),
        'clause_text' => get_string('hsupm_practiceguides_clausetext', 'local_rtocompliance'),
        'url'         => new moodle_url('/local/rtocompliance/practice_guides.php'),
        'link_text'   => get_string('hsupm_practiceguides_linktext', 'local_rtocompliance'),
        'how_to'      => [
            get_string('hsupm_practiceguides_howto_1', 'local_rtocompliance'),
            get_string('hsupm_practiceguides_howto_2', 'local_rtocompliance'),
            get_string('hsupm_practiceguides_howto_3', 'local_rtocompliance'),
            get_string('hsupm_practiceguides_howto_4', 'local_rtocompliance'),
            get_string('hsupm_practiceguides_howto_5', 'local_rtocompliance'),
            get_string('hsupm_practiceguides_howto_6', 'local_rtocompliance'),
        ],
    ],
];

// Build the template context. Text fields come from the language pack and may hold simple HTML.
$arrow = local_rtocompliance_support_icon('arrow-right');
$steps = [];
foreach ($getstartedsteps as $step) {
    $steps[] = [
        'number' => $step['number'],
        'color' => $step['color'],
        'icon' => local_rtocompliance_support_icon($step['icon']),
        'title' => $step['title'],
        'description' => $step['description'],
        'url' => (new moodle_url($step['link']))->out(false),
        'linktext' => $step['link_text'],
    ];
}
$modules = [];
foreach ($supportmodules as $module) {
    $modules[] = [
        'anchor' => $module['anchor'] ?? '',
        'color' => $module['color'],
        'icon' => local_rtocompliance_support_icon($module['icon']),
        'title' => $module['title'],
        'subtitle' => $module['subtitle'],
        'description' => $module['description'],
        'clause' => get_string(
            'hsup_clauseformat',
            'local_rtocompliance',
            (object) ['ref' => $module['clause_ref'], 'text' => $module['clause_text']]
        ),
        'hashowto' => !empty($module['how_to']),
        'howto' => $module['how_to'] ?? [],
        'url' => (new moodle_url($module['url']))->out(false),
        'linktext' => $module['link_text'],
    ];
}

require_once(__DIR__ . '/support_content.php');
$faqcategories = [];
$faqindex = 0;
foreach (local_rtocompliance_support_faq_data() as $cat) {
    $faqs = [];
    foreach ($cat['faqs'] as $faq) {
        $faqs[] = ['index' => $faqindex++, 'question' => $faq['question'], 'answer' => $faq['answer']];
    }
    $faqcategories[] = [
        'icon' => local_rtocompliance_support_icon($cat['icon'], 'faq-cat-icon'),
        'title' => $cat['category'],
        'faqs' => $faqs,
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('support_internal', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/help_support', [
    'faqurl' => $faqurl,
    'headericon' => local_rtocompliance_support_icon('book-open', 'header-icon'),
    'subtitle' => get_string('hsup_subtitle', 'local_rtocompliance', s($rtoname)),
    'rocketicon' => local_rtocompliance_support_icon('rocket', 'get-started-icon'),
    'steps' => $steps,
    'tipicon' => local_rtocompliance_support_icon('lightbulb', 'tip-icon'),
    'tip' => get_string('hsup_tip', 'local_rtocompliance', (new moodle_url('/local/rtocompliance/how_it_works.php'))->out()),
    'staricon' => local_rtocompliance_support_icon('star', 'whats-new-icon'),
    'whatsnew' => $whatsnew,
    'modules' => $modules,
    'lightbulb' => local_rtocompliance_support_icon('lightbulb'),
    'arrow' => $arrow,
    'chevron' => local_rtocompliance_support_icon('chevron-down', 'faq-chevron'),
    'faqcategories' => $faqcategories,
]);

$PAGE->requires->js_call_amd('local_rtocompliance/widgets', 'faq', ['.faq-question', '.faq-item']);

echo $OUTPUT->footer();
