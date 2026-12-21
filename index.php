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
 * RTO Compliance plugin — index.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
// Version 4.2.39 hotfix: lib.php must be explicitly included so that
// local_rtocompliance_render_nav_header() is available on this page.
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_dashboard');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_title(get_string('dashboard', 'local_rtocompliance'));
$PAGE->set_heading(get_string('pluginname', 'local_rtocompliance'));


function local_rtocompliance_icon($name, $class = '') {
    $icons = [
        'users' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'user' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
        'graduation-cap' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/></svg>',
        'award' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>',
        'shield-check' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/><path d="m9 12 2 2 4-4"/></svg>',
        'file-text' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/></svg>',
        'download' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>',
        'badge' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76Z"/></svg>',
        'user-check' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>',
        'clipboard-check' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/></svg>',
        'book-open' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>',
        'briefcase' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>',
        'users-round' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 21a8 8 0 0 0-16 0"/><circle cx="10" cy="8" r="5"/><path d="M22 20c0-3.37-2-6.5-4-8a5 5 0 0 0-.45-8.3"/></svg>',
        'bar-chart-2' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
        'check-circle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
        'clipboard-list' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4"/><path d="M12 16h4"/><path d="M8 11h.01"/><path d="M8 16h.01"/></svg>',
        'message-circle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 21 1.9-5.7a8.5 8.5 0 1 1 3.8 3.8z"/></svg>',
        'flag' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>',
        'refresh-cw' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M3 21v-5h5"/></svg>',
        'building' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/></svg>',
        'network' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="16" y="16" width="6" height="6" rx="1"/><rect x="2" y="16" width="6" height="6" rx="1"/><rect x="9" y="2" width="6" height="6" rx="1"/><path d="M5 16v-3a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v3"/><path d="M12 12V8"/></svg>',
        'repeat' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m17 2 4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/></svg>',
        'wallet' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12V7H5a2 2 0 0 1 0-4h14v4"/><path d="M3 5v14a2 2 0 0 0 2 2h16v-5"/><path d="M18 12a2 2 0 0 0 0 4h4v-4Z"/></svg>',
        'shield' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/></svg>',
        'settings' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>',
        'calendar' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>',
        'file-clock' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 22h2a2 2 0 0 0 2-2V7l-5-5H6a2 2 0 0 0-2 2v3"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><circle cx="8" cy="16" r="6"/><path d="M9.5 17.5 8 16.25V14"/></svg>',
        'alert-triangle' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
        'trending-up' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/></svg>',
        'arrow-right' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>',
        'rocket' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z"/><path d="m12 15-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z"/><path d="M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0"/><path d="M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5"/></svg>',
        'target' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg>',
        'user-plus' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>',
    ];

    $svg = $icons[$name] ?? $icons['file-text'];
    // Inject width/height attributes directly on the SVG element.
    // This ensures correct sizing even when the styles.css [class*="path-local-rtocompliance"]
    // scope selector fails to match (e.g. admin_externalpage_setup() changes the body class).
    // SVG attributes establish intrinsic size; Bootstrap's max-width:100% won't expand them.
    $svg = preg_replace('/<svg /', '<svg width="20" height="20" ', $svg);
    $classes = 'rtoc-icon' . ($class ? ' ' . $class : '');
    return '<span class="' . $classes . '">' . $svg . '</span>';
}

$PAGE->add_body_class("path-local-rtocompliance");
$rtoname = get_config('local_rtocompliance', 'rtoname');
$rtocode = get_config('local_rtocompliance', 'rtocode');

$missingrtonotice = '';
if (empty($rtoname) || empty($rtocode)) {
    $missingrtonotice = $OUTPUT->notification(
        get_string('error_missing_rto', 'local_rtocompliance') . ' ' .
        html_writer::link(
            new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_settings']),
            get_string('hidx_configurenow', 'local_rtocompliance'),
            ['class' => 'btn btn-primary btn-sm ml-2']
        ),
        'warning'
    );
}

// USI-NOT-CONFIGURED CTA (v4.2.31): show a prominent setup CTA pointing to the
// Upload Machine Credential page when USI is not yet set up. Only shown to site
// admins who can actually act on it.
// USI-STATUS-UNIFY (v5.9.413): use the shared authoritative check so the dashboard
// agrees with the Machine Credential Setup page. The old check required BOTH legacy
// keys (usi_certificate_path AND usi_organization_id), so a per-tenant SaaS RTO —
// whose credential lives on the platform, not in those legacy configs — was wrongly
// told "USI is not set up" on the dashboard even when the setup page said "ready".
$usiuploadurl = '';
if (is_siteadmin()) {
    if (!local_rtocompliance_usi_is_configured()) {
        $usiuploadurl = (new moodle_url('/local/rtocompliance/usi_settings.php'))->out(false);
    }
}

$rtoline = '';
if ($rtoname) {
    $rtoline = $rtocode
        ? get_string('hidx_rtonamecode', 'local_rtocompliance', (object) ['name' => $rtoname, 'code' => $rtocode])
        : $rtoname;
}

$metrics = \local_rtocompliance\cache_helper::get_dashboard_metrics();

// DECLUTTER (v5.9.417): removed the static "Get Started Guide" 7-card row — it
// mirrored the live Setup Progress tracker below exactly (same 7 steps, order and
// destinations), so the dashboard showed the same checklist twice. The live tracker
// (which reflects real completion state) is now the single source of truth, and How
// It Works is one click away in the sidebar.

// ─── Live Setup Progress Tracker ─────────────────────────────────────────────
// Each check queries the actual DB / config so the card reflects real state.
$dbman = $DB->get_manager();

// SETUP-PROGRESS-FULL-JOURNEY (v5.9.383): the tracker now covers the complete
// path from a blank install to the first certificate issued — configure, build,
// MAP units to courses, staff, students, record results, and issue — each check
// queries real DB/config state.
$setuprtoname   = !empty(get_config('local_rtocompliance', 'rtoname'));
$setuprtocode   = !empty(get_config('local_rtocompliance', 'rtocode'));
$setupquals     = $dbman->table_exists('local_rtocompliance_qualbuilder')
                   && $DB->count_records('local_rtocompliance_qualbuilder') > 0;

// Units linked to their Moodle delivery course — the mapping that lets
// completions flow into results (primary link OR any course-map row).
$setupmapping = false;
if ($dbman->table_exists('local_rtocompliance_qualunits')) {
    $setupmapping = $DB->record_exists_select(
        'local_rtocompliance_qualunits',
        'courseid IS NOT NULL AND courseid > 0 AND selected = 1'
    );
}
if (!$setupmapping && $dbman->table_exists('local_rtocompliance_course_map')) {
    $setupmapping = $DB->count_records('local_rtocompliance_course_map') > 0;
}

$setuptrainers  = $dbman->table_exists('local_rtocompliance_trainers')
                   && $DB->count_records('local_rtocompliance_trainers') > 0;
$setupstudents  = $dbman->table_exists('local_rtocompliance_students')
                   && $DB->count_records('local_rtocompliance_students') > 0;
// At least one unit result recorded in the register.
$setupresults   = $dbman->table_exists('local_rtocompliance_enrolments')
                   && $DB->count_records('local_rtocompliance_enrolments') > 0;
// At least one certificate issued — the end of the journey.
$setupcert      = $dbman->table_exists('local_rtocompliance_certs')
                   && $DB->record_exists_select('local_rtocompliance_certs', "status = 'issued'");

$setupchecks = [
    [
        'done'  => $setuprtoname && $setuprtocode,
        'label' => get_string('hidx_configure_rto_details', 'local_rtocompliance'),
        'hint'  => get_string('hidx_enter_your_rto_name_code_and', 'local_rtocompliance'),
        'url'   => new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_settings']),
        'icon'  => 'settings',
    ],
    [
        'done'  => $setupquals,
        'label' => get_string('hidx_build_a_qualification', 'local_rtocompliance'),
        'hint'  => get_string('hidx_add_a_qualification_or_skill', 'local_rtocompliance'),
        'url'   => new moodle_url('/local/rtocompliance/qualbuilder.php'),
        'icon'  => 'book-open',
    ],
    [
        'done'  => $setupmapping,
        'label' => get_string('hidx_link_units_to_moodle_courses', 'local_rtocompliance'),
        'hint'  => get_string('hidx_connect_each_unit_to_the', 'local_rtocompliance'),
        'url'   => new moodle_url('/local/rtocompliance/course_map.php'),
        'icon'  => 'network',
    ],
    [
        'done'  => $setuptrainers,
        'label' => get_string('hidx_register_a_trainer', 'local_rtocompliance'),
        'hint'  => get_string('hidx_add_trainer_credentials_and', 'local_rtocompliance'),
        'url'   => new moodle_url('/local/rtocompliance/trainers.php'),
        'icon'  => 'user-check',
    ],
    [
        'done'  => $setupstudents,
        'label' => get_string('hidx_add_students', 'local_rtocompliance'),
        'hint'  => get_string('hidx_create_student_records_with', 'local_rtocompliance'),
        'url'   => new moodle_url('/local/rtocompliance/students.php'),
        'icon'  => 'user-plus',
    ],
    [
        'done'  => $setupresults,
        'label' => get_string('hidx_record_unit_results', 'local_rtocompliance'),
        'hint'  => get_string('hidx_sync_moodle_completions_or', 'local_rtocompliance'),
        'url'   => new moodle_url('/local/rtocompliance/qualbuilder_results.php'),
        'icon'  => 'bar-chart-2',
    ],
    [
        'done'  => $setupcert,
        'label' => get_string('hidx_issue_a_certificate', 'local_rtocompliance'),
        'hint'  => get_string('hidx_issue_a_testamur_or_statement', 'local_rtocompliance'),
        'url'   => new moodle_url('/local/rtocompliance/qual_cert_hub.php'),
        'icon'  => 'award',
    ],
];

$setuptotal    = count($setupchecks);
$setupcomplete = count(array_filter($setupchecks, fn($c) => $c['done']));
$setuppct      = (int) round(($setupcomplete / $setuptotal) * 100);
$setupalldone = $setupcomplete === $setuptotal;

// Only render the card when at least one step is still incomplete, OR always
// show it so new clients see their progress. Hide via JS once fully done.
$setupitems = [];
foreach ($setupchecks as $check) {
    $setupitems[] = [
        'done' => $check['done'],
        'label' => $check['label'],
        'hint' => $check['hint'],
        'url' => (new moodle_url($check['url']))->out(false),
    ];
}

$statitems = [
    ['icon' => 'users', 'value' => $metrics['total_students'], 'label' => get_string('total_students', 'local_rtocompliance'), 'color' => 'blue'],
    ['icon' => 'graduation-cap', 'value' => $metrics['completed_enrolments'], 'label' => get_string('total_completions', 'local_rtocompliance'), 'color' => 'green'],
    ['icon' => 'award', 'value' => $metrics['issued_certs'], 'label' => get_string('certs_issued', 'local_rtocompliance'), 'color' => 'amber'],
    ['icon' => 'user-check', 'value' => $metrics['active_trainers'], 'label' => get_string('trainers_count', 'local_rtocompliance'), 'color' => 'purple'],
];

foreach ($statitems as $i => $stat) {
    $statitems[$i]['icon'] = local_rtocompliance_icon($stat['icon']);
}
$statcardshtml = local_rtocompliance_render_stat_cards($statitems);

$compliancesummary = \local_rtocompliance\cache_helper::get_compliance_summary();

$missingusi       = $metrics['missing_usi'];
$pendingcerts     = $metrics['pending_certs'];
$dbman            = $DB->get_manager();
$now              = time();

// --- QA3 Workforce ---
$expiringtrainers = $DB->count_records_select(
    'local_rtocompliance_trainers',
    'nextreviewdate IS NOT NULL AND nextreviewdate < ? AND nextreviewdate > ? AND status != ?',
    [strtotime('+30 days'), $now, 'expired']
);
$expiredtrainers = $DB->count_records('local_rtocompliance_trainers', ['status' => 'expired']);
$expiredtae = $DB->count_records_select(
    'local_rtocompliance_trainers',
    'taeexpirydate > 0 AND taeexpirydate < ? AND status != ?',
    [$now, 'expired']
);
$expiredwwcc = $DB->count_records_select(
    'local_rtocompliance_trainers',
    "wwccstatus = 'expired' AND status = 'active'"
);
$pendingsupervision = 0;
if ($dbman->table_exists('local_rtocompliance_supervision')) {
    $pendingsupervision = $DB->count_records_select(
        'local_rtocompliance_supervision',
        'actionsduedate > 0 AND actionsduedate < ?',
        [$now]
    );
}

// --- QA2 Learner Support ---
$failedusi = $DB->count_records_select(
    'local_rtocompliance_students',
    'usiverified = ?',
    [2]
);
$manualreviewusi = $DB->count_records_select(
    'local_rtocompliance_students',
    'usiverified = ?',
    [3]
);

// --- QA1 Training & Assessment ---
$overduevalidations = 0;
$overduetas = 0;
$pendingtransitions = 0;
$overdueimprovements = 0;
if ($dbman->table_exists('local_rtocompliance_validations')) {
    $overduevalidations = $DB->count_records_select(
        'local_rtocompliance_validations',
        "scheduleddate < ? AND status = 'scheduled'",
        [$now]
    );
}
if ($dbman->table_exists('local_rtocompliance_tas')) {
    $overduetas = $DB->count_records_select(
        'local_rtocompliance_tas',
        "nextreviewdate > 0 AND nextreviewdate < ? AND status != 'archived'",
        [$now]
    );
}
if ($dbman->table_exists('local_rtocompliance_transitions')) {
    $pendingtransitions = $DB->count_records_select(
        'local_rtocompliance_transitions',
        "status IN ('identified', 'planning', 'inprogress')"
    );
}
if ($dbman->table_exists('local_rtocompliance_improvements')) {
    $overdueimprovements = $DB->count_records_select(
        'local_rtocompliance_improvements',
        "targetdate > 0 AND targetdate < ? AND status NOT IN ('completed', 'verified', 'closed')",
        [$now]
    );
}

// --- QA4 Governance & Compliance ---
$opencomplaints         = 0;
$pendingappeals         = 0;
$expiringinsurance      = 0;
$expiredinsurance       = 0;
$overduedeadlines       = 0;
$highrisks              = 0;
$pendingmaterialchanges = 0;
$overduematerialchanges = 0;
$adcdue                 = 0;
$expiringthirdparty     = 0;
$expiredgovpersons      = 0;
$activeaialerts         = 0;
$overduecricosevents    = 0;

if ($dbman->table_exists('local_rtocompliance_complaints')) {
    $opencomplaints = $DB->count_records_select(
        'local_rtocompliance_complaints',
        "status IN ('received', 'investigating')"
    );
}
if ($dbman->table_exists('local_rtocompliance_appeals')) {
    $pendingappeals = $DB->count_records_select(
        'local_rtocompliance_appeals',
        "status IN ('lodged', 'reviewing')"
    );
}
if ($dbman->table_exists('local_rtocompliance_insurance')) {
    $expiredinsurance  = $DB->count_records_select('local_rtocompliance_insurance', 'expirydate > 0 AND expirydate < ?', [$now]);
    $expiringinsurance = $DB->count_records_select('local_rtocompliance_insurance', 'expirydate >= ? AND expirydate < ?', [$now, strtotime('+60 days')]);
}
if ($dbman->table_exists('local_rtocompliance_deadlines')) {
    $overduedeadlines = $DB->count_records_select(
        'local_rtocompliance_deadlines',
        "duedate < ? AND status = 'pending'",
        [$now]
    );
}
if ($dbman->table_exists('local_rtocompliance_risks')) {
    $highrisks = $DB->count_records_sql(
        "SELECT COUNT(*) FROM {local_rtocompliance_risks} WHERE likelihood * impact >= 16 AND status = 'open'"
    );
}
if ($dbman->table_exists('local_rtocompliance_materialchanges')) {
    $pendingmaterialchanges = $DB->count_records_select(
        'local_rtocompliance_materialchanges',
        "status = 'pending'"
    );
    $overduematerialchanges = $DB->count_records_select(
        'local_rtocompliance_materialchanges',
        "status = 'overdue'"
    );
}
if ($dbman->table_exists('local_rtocompliance_adc')) {
    $adcdue = $DB->count_records_select(
        'local_rtocompliance_adc',
        "status IN ('due', 'inprogress')"
    );
}
if ($dbman->table_exists('local_rtocompliance_thirdparty')) {
    $expiringthirdparty = $DB->count_records_select(
        'local_rtocompliance_thirdparty',
        "agreementenddate > ? AND agreementenddate < ? AND status = 'active'",
        [$now, strtotime('+90 days')]
    );
}
if ($dbman->table_exists('local_rtocompliance_govpersons')) {
    $expiredgovpersons = $DB->count_records_select(
        'local_rtocompliance_govpersons',
        "policecheckstatus = 'expired' AND status = 'active'"
    );
}
if ($dbman->table_exists('local_rtocompliance_ai_alerts')) {
    $activeaialerts = $DB->count_records_select(
        'local_rtocompliance_ai_alerts',
        "status = 'active' AND severity IN ('critical', 'high')"
    );
}
if ($dbman->table_exists('local_rtocompliance_cricos_events')) {
    $overduecricosevents = $DB->count_records_select(
        'local_rtocompliance_cricos_events',
        "status IN ('overdue', 'pending')"
    );
}

// --- Build grouped action items ---
$actiongroups = [];

// Critical — requires immediate attention
$criticalitems = [];
if ($opencomplaints > 0) {
    $criticalitems[] = [
        'severity' => 'critical',
        'value' => $opencomplaints,
        'label' => get_string('complaints_card2', 'local_rtocompliance'),
        'icon' => 'message-circle',
        'url' => '/local/rtocompliance/complaints.php',
    ];
}
if ($pendingappeals > 0) {
    $criticalitems[] = [
        'severity' => 'critical',
        'value' => $pendingappeals,
        'label' => get_string('hidx_pending_appeals', 'local_rtocompliance'),
        'icon' => 'flag',
        'url' => '/local/rtocompliance/complaints.php?tab=appeals',
    ];
}
if ($expiredinsurance > 0) {
    $criticalitems[] = [
        'severity' => 'critical',
        'value' => $expiredinsurance,
        'label' => get_string('hidx_insurance_expired', 'local_rtocompliance'),
        'icon' => 'shield-off',
        'url' => '/local/rtocompliance/insurance.php',
    ];
}
if ($expiredtrainers > 0) {
    $criticalitems[] = [
        'severity' => 'critical',
        'value' => $expiredtrainers,
        'label' => get_string('hidx_trainer_credentials_expired', 'local_rtocompliance'),
        'icon' => 'user-x',
        'url' => '/local/rtocompliance/trainers.php',
    ];
}
if ($overduematerialchanges > 0) {
    $criticalitems[] = [
        'severity' => 'critical',
        'value' => $overduematerialchanges,
        'label' => get_string('hidx_overdue_asqa_notifications', 'local_rtocompliance'),
        'icon' => 'alert-triangle',
        'url' => '/local/rtocompliance/governance.php',
    ];
}
if ($activeaialerts > 0) {
    $criticalitems[] = [
        'severity' => 'critical',
        'value' => $activeaialerts,
        'label' => get_string('hidx_high_priority_ai_alerts', 'local_rtocompliance'),
        'icon' => 'zap',
        'url' => '/local/rtocompliance/alerts.php',
    ];
}
if ($overduecricosevents > 0) {
    $criticalitems[] = [
        'severity' => 'critical',
        'value' => $overduecricosevents,
        'label' => get_string('hidx_prisms_events_pending', 'local_rtocompliance'),
        'icon' => 'globe',
        'url' => '/local/rtocompliance/governance.php',
    ];
}
if (!empty($criticalitems)) {
    $actiongroups[] = ['heading' => get_string('hidx_critical_immediate_action', 'local_rtocompliance'), 'headingClass' => 'action-group-critical', 'items' => $criticalitems];
}

// QA1 Training & Assessment
$qa1items = [];
if ($overduevalidations > 0) {
    $qa1items[] = [
        'severity' => 'warning',
        'value' => $overduevalidations,
        'label' => get_string('hidx_overdue_validations', 'local_rtocompliance'),
        'icon' => 'clipboard-check',
        'url' => '/local/rtocompliance/validation.php',
    ];
}
if ($overduetas > 0) {
    $qa1items[] = [
        'severity' => 'warning',
        'value' => $overduetas,
        'label' => get_string('hidx_tas_reviews_overdue', 'local_rtocompliance'),
        'icon' => 'file-text',
        'url' => '/local/rtocompliance/tas.php',
    ];
}
if ($pendingtransitions > 0) {
    $qa1items[] = [
        'severity' => 'warning',
        'value' => $pendingtransitions,
        'label' => get_string('transitions', 'local_rtocompliance'),
        'icon' => 'refresh-cw',
        'url' => '/local/rtocompliance/transitions.php',
    ];
}
if ($overdueimprovements > 0) {
    $qa1items[] = [
        'severity' => 'warning',
        'value' => $overdueimprovements,
        'label' => get_string('hidx_overdue_improvement_actions', 'local_rtocompliance'),
        'icon' => 'trending-up',
        'url' => '/local/rtocompliance/complaints.php?tab=improvement',
    ];
}
if (!empty($qa1items)) {
    $actiongroups[] = ['heading' => get_string('hsupf_qa1trainingasses_category', 'local_rtocompliance'), 'headingClass' => 'action-group-qa', 'items' => $qa1items];
}

// QA2 Learner Support
$qa2items = [];
if ($missingusi > 0) {
    $qa2items[] = [
        'severity' => 'warning',
        'value' => $missingusi,
        'label' => get_string('missing_usi_title', 'local_rtocompliance'),
        'icon' => 'user',
        'url' => '/local/rtocompliance/students.php',
    ];
}
if ($failedusi > 0) {
    $qa2items[] = [
        'severity' => 'warning',
        'value' => $failedusi,
        'label' => get_string('usi_verification_failed', 'local_rtocompliance'),
        'icon' => 'user-x',
        'url' => '/local/rtocompliance/students.php',
    ];
}
if ($manualreviewusi > 0) {
    $qa2items[] = [
        'severity' => 'info',
        'value' => $manualreviewusi,
        'label' => get_string('hidx_usi_manual_review_needed', 'local_rtocompliance'),
        'icon' => 'user-check',
        'url' => '/local/rtocompliance/students.php',
    ];
}
if ($pendingcerts > 0) {
    $qa2items[] = [
        'severity' => 'info',
        'value' => $pendingcerts,
        'label' => get_string('pending_certificates', 'local_rtocompliance'),
        'icon' => 'award',
        'url' => '/local/rtocompliance/certificates.php',
    ];
}
if (!empty($qa2items)) {
    $actiongroups[] = ['heading' => get_string('hidx_qa2_learner_support', 'local_rtocompliance'), 'headingClass' => 'action-group-qa', 'items' => $qa2items];
}

// QA3 Workforce
$qa3items = [];
if ($expiringtrainers > 0) {
    $qa3items[] = [
        'severity' => 'warning',
        'value' => $expiringtrainers,
        'label' => get_string('expiring_trainers', 'local_rtocompliance'),
        'icon' => 'user-check',
        'url' => '/local/rtocompliance/trainers.php',
    ];
}
if ($expiredtae > 0) {
    $qa3items[] = [
        'severity' => 'warning',
        'value' => $expiredtae,
        'label' => get_string('hidx_tae_credentials_expired', 'local_rtocompliance'),
        'icon' => 'graduation-cap',
        'url' => '/local/rtocompliance/trainers.php',
    ];
}
if ($expiredwwcc > 0) {
    $qa3items[] = [
        'severity' => 'warning',
        'value' => $expiredwwcc,
        'label' => get_string('hidx_wwcc_blue_card_expired', 'local_rtocompliance'),
        'icon' => 'shield',
        'url' => '/local/rtocompliance/trainers.php',
    ];
}
if ($pendingsupervision > 0) {
    $qa3items[] = [
        'severity' => 'info',
        'value' => $pendingsupervision,
        'label' => get_string('hidx_supervision_actions_overdue', 'local_rtocompliance'),
        'icon' => 'eye',
        'url' => '/local/rtocompliance/supervision.php',
    ];
}
if (!empty($qa3items)) {
    $actiongroups[] = ['heading' => get_string('hidx_qa3_workforce', 'local_rtocompliance'), 'headingClass' => 'action-group-qa', 'items' => $qa3items];
}

// QA4 Governance & Compliance
$qa4items = [];
if ($adcdue > 0) {
    $qa4items[] = [
        'severity' => 'warning',
        'value' => $adcdue,
        'label' => get_string('hidx_annual_declaration_due', 'local_rtocompliance'),
        'icon' => 'file-check',
        'url' => '/local/rtocompliance/governance.php',
    ];
}
if ($overduedeadlines > 0) {
    $qa4items[] = [
        'severity' => 'warning',
        'value' => $overduedeadlines,
        'label' => get_string('hidx_overdue_compliance_deadlines', 'local_rtocompliance'),
        'icon' => 'clock',
        'url' => '/local/rtocompliance/deadlines.php',
    ];
}
if ($highrisks > 0) {
    $qa4items[] = [
        'severity' => 'warning',
        'value' => $highrisks,
        'label' => get_string('hidx_high_risk_items_open', 'local_rtocompliance'),
        'icon' => 'alert-octagon',
        'url' => '/local/rtocompliance/risk.php',
    ];
}
if ($expiringinsurance > 0) {
    $qa4items[] = [
        'severity' => 'warning',
        'value' => $expiringinsurance,
        'label' => get_string('hidx_insurance_expiring_60_days', 'local_rtocompliance'),
        'icon' => 'shield',
        'url' => '/local/rtocompliance/insurance.php',
    ];
}
if ($expiringthirdparty > 0) {
    $qa4items[] = [
        'severity' => 'warning',
        'value' => $expiringthirdparty,
        'label' => get_string('hidx_third_party_agreements', 'local_rtocompliance'),
        'icon' => 'link',
        'url' => '/local/rtocompliance/thirdparty.php',
    ];
}
if ($expiredgovpersons > 0) {
    $qa4items[] = [
        'severity' => 'warning',
        'value' => $expiredgovpersons,
        'label' => get_string('hidx_police_check_expired', 'local_rtocompliance'),
        'icon' => 'badge-alert',
        'url' => '/local/rtocompliance/governance.php',
    ];
}
if ($pendingmaterialchanges > 0) {
    $qa4items[] = [
        'severity' => 'info',
        'value' => $pendingmaterialchanges,
        'label' => get_string('hidx_material_changes_pending', 'local_rtocompliance'),
        'icon' => 'bell',
        'url' => '/local/rtocompliance/governance.php',
    ];
}
if (!empty($qa4items)) {
    $actiongroups[] = ['heading' => get_string('hidx_qa4_governance_compliance', 'local_rtocompliance'), 'headingClass' => 'action-group-qa', 'items' => $qa4items];
}

$hasalerts = !empty($actiongroups);

$totalactioncount = array_sum(array_map(fn($g) => count($g['items']), $actiongroups));
$groups = [];
foreach ($actiongroups as $group) {
    $items = [];
    foreach ($group['items'] as $alert) {
        $items[] = [
            'url' => (new moodle_url($alert['url']))->out(false),
            'severity' => $alert['severity'],
            'icon' => local_rtocompliance_icon($alert['icon']),
            'value' => $alert['value'],
            'label' => $alert['label'],
        ];
    }
    $groups[] = ['heading' => $group['heading'], 'headingclass' => $group['headingClass'], 'items' => $items];
}

// DECLUTTER (v5.9.417): removed the "Quick Access" cards — the three destinations
// (Qualification Builder, Student Records, Certificates) are all in the left sidebar,
// and their stat lines just repeated the Overview tiles above (students, certs
// issued). The live Student-Results product grid below is the useful, non-duplicated
// content and is kept.

$qualproducts = $DB->get_records_sql(
    "SELECT qb.id, qb.qualificationcode, qb.qualificationname, qb.producttype,
    (SELECT COUNT(DISTINCT s.id) FROM {local_rtocompliance_students} s 
     JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id 
     WHERE e.programcode = qb.qualificationcode) as studentcount
    FROM {local_rtocompliance_qualbuilder} qb
    WHERE qb.status = 'active'
    ORDER BY qb.qualificationcode",
    [],
    0,
    6
);

$products = [];
$typeicons = ['qualification' => 'graduation-cap', 'skillset' => 'briefcase', 'singleunit' => 'book-open'];
foreach ($qualproducts as $qp) {
    $products[] = [
        'url' => (new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['id' => $qp->id]))->out(false),
        'icon' => local_rtocompliance_icon($typeicons[$qp->producttype] ?? 'briefcase'),
        'code' => $qp->qualificationcode,
        'name' => $qp->qualificationname,
        'count' => $qp->studentcount,
    ];
}
$totalproducts = $products ? $DB->count_records('local_rtocompliance_qualbuilder', ['status' => 'active']) : 0;

// DECLUTTER (v5.9.417): removed the two full-width cross-link banners (ASQA Practice
// Guides and Compliance Map) from the dashboard — both destinations are already in
// the left sidebar, so the banners were pure navigation duplication.

if ($dbman->table_exists('local_rtocompliance_deadlines')) {
    $deadlines = $DB->get_records_sql(
        "SELECT id, title, duedate FROM {local_rtocompliance_deadlines} 
         WHERE status = 'pending' AND duedate > ? 
         ORDER BY duedate ASC",
        [time()],
        0,
        4
    );
} else {
    $deadlines = [];
}

$deadlineitems = [];
foreach ($deadlines as $deadline) {
    $daysuntil = ceil(($deadline->duedate - time()) / 86400);
    $deadlineitems[] = [
        'urgency' => $daysuntil <= 7 ? 'urgent' : ($daysuntil <= 30 ? 'soon' : 'normal'),
        'day' => userdate($deadline->duedate, '%d', 99, false),
        'month' => userdate($deadline->duedate, '%b'),
        'title' => format_string($deadline->title),
        'remaining' => get_string('hidx_daysremaining', 'local_rtocompliance', $daysuntil),
    ];
}

echo $OUTPUT->header();
// Open the flex layout wrapper + sidebar for the dashboard.
// render_nav_header() detects the dashboard URL and returns the layout-wrap + sidebar
// + rtoc-main-content opening tags without any breadcrumb header.
echo local_rtocompliance_render_nav_header('');
echo $OUTPUT->render_from_template('local_rtocompliance/help_dashboard', [
    'missingrtonotice' => $missingrtonotice,
    'usiuploadurl' => $usiuploadurl,
    'rtoline' => $rtoline,
    'setupdone' => $setupalldone,
    'setupicon' => local_rtocompliance_icon($setupalldone ? 'check-circle' : 'rocket', 'setup-progress-icon'),
    'setupprogress' => get_string(
        'hidx_setupcount',
        'local_rtocompliance',
        (object) ['done' => $setupcomplete, 'total' => $setuptotal]
    ),
    'setuppct' => $setuppct,
    'setupitems' => $setupitems,
    'statcards' => $statcardshtml,
    'hasalerts' => $hasalerts,
    'alertcount' => $totalactioncount == 1 ? get_string('hidx_itemcount_one', 'local_rtocompliance', $totalactioncount)
        : get_string('hidx_itemcount', 'local_rtocompliance', $totalactioncount),
    'groups' => $groups,
    'arrowicon' => local_rtocompliance_icon('arrow-right'),
    'hasproducts' => !empty($products),
    'products' => $products,
    'viewallurl' => $totalproducts > 6 ? (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false) : '',
    'viewalllabel' => get_string('hidx_viewallproducts', 'local_rtocompliance', $totalproducts),
    'emptytext' => get_string(
        'hidx_noproducts',
        'local_rtocompliance',
        (new moodle_url('/local/rtocompliance/qualbuilder_edit.php'))->out()
    ),
    'hasdeadlines' => !empty($deadlineitems),
    'deadlines' => $deadlineitems,
    'deadlinesurl' => (new moodle_url('/local/rtocompliance/deadlines.php'))->out(false),
]);

echo $OUTPUT->footer();
