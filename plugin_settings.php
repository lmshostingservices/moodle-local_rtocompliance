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
 * RTO Compliance plugin — plugin_settings.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// PLUGIN-SETTINGS-WRAPPER (v5.2.87): Custom settings page that shows the RTO Compliance
// sidebar nav. Renders Moodle admin settings using the existing admin_settingpage objects
// so saves still go through admin_write_settings() — no duplicate config logic needed.
//
// All settings sections are accessible via the ?section= parameter. The page uses
// admin_externalpage_setup() for auth (moodle/site:config required), then renders the
// relevant admin_settingpage via output_html() on each setting.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

// Allowed section identifiers — prevents open-redirect / section injection.
$allowedsections = [
    'local_rtocompliance_settings',
    'local_rtocompliance_api',
    'local_rtocompliance_certs',
    'local_rtocompliance_reportconfig',
    'local_rtocompliance_usi',
    'local_rtocompliance_autosurvey',
    'local_rtocompliance_asqa2025',
    'local_rtocompliance_statefunding',
    'local_rtocompliance_maintenance',
];

$section = optional_param('section', 'local_rtocompliance_settings', PARAM_ALPHANUMEXT);
if (!in_array($section, $allowedsections)) {
    $section = 'local_rtocompliance_settings';
}

// Auth: site admins only (same restriction as admin_settingpage entries in settings.php).
admin_externalpage_setup('local_rtocompliance_plugin_settings');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('moodle/site:config', context_system::instance());
require_login();

$thisurl = new moodle_url('/local/rtocompliance/plugin_settings.php', ['section' => $section]);
$PAGE->set_url($thisurl);
$PAGE->add_body_class('path-local-rtocompliance');

// Handle form submission.
if ($data = data_submitted()) {
    require_sesskey();
    $count = admin_write_settings($data);
    $msg  = ($count > 0) ? get_string('changessaved') : get_string('lib_ps_nochanges', 'local_rtocompliance');
    $type = ($count > 0)
        ? \core\output\notification::NOTIFY_SUCCESS
        : \core\output\notification::NOTIFY_INFO;
    redirect($thisurl, $msg, null, $type);
}

// Load the admin tree with the full settings so ->settings is populated on each page.
$adminroot    = admin_get_root(false, true);
$settingspage = $adminroot->locate($section, true);

// Tab definitions (section key => display label string key).
$tabs = [
    'local_rtocompliance_settings'    => 'rtodetails',
    'local_rtocompliance_api'         => 'lib_ps_tab_api',
    'local_rtocompliance_certs'       => 'certificates',
    'local_rtocompliance_usi'         => 'lib_ps_tab_usi',
    'local_rtocompliance_autosurvey'  => 'lib_ps_tab_autosurvey',
    'local_rtocompliance_asqa2025'    => 'lib_ps_tab_asqa2025',
    'local_rtocompliance_statefunding' => 'lib_nav_state_funding',
    'local_rtocompliance_maintenance' => 'maintenancesettings',
];

$templatedata = [
    'tabs' => [],
    'notice' => '',
    'hasform' => false,
    'formaction' => $thisurl->out(false),
    'sesskey' => sesskey(),
    'section' => $section,
    'settingshtml' => '',
];
foreach ($tabs as $tabsection => $tablabelkey) {
    $templatedata['tabs'][] = [
        'url' => (new moodle_url('/local/rtocompliance/plugin_settings.php', ['section' => $tabsection]))->out(false),
        'label' => get_string($tablabelkey, 'local_rtocompliance'),
        'active' => ($tabsection === $section),
    ];
}

if (!$settingspage instanceof admin_settingpage) {
    $templatedata['notice'] = $OUTPUT->notification(
        get_string('lib_ps_section_notfound', 'local_rtocompliance', s($section)),
        'error'
    );
} else if (empty($settingspage->settings)) {
    $templatedata['notice'] = $OUTPUT->notification(
        get_string('lib_ps_section_empty', 'local_rtocompliance'),
        'info'
    );
} else {
    $templatedata['hasform'] = true;
    foreach ($settingspage->settings as $setting) {
        // Headings ignore $data; all others use the stored value for pre-filling.
        $value = ($setting instanceof admin_setting_heading) ? '' : $setting->get_setting();
        $templatedata['settingshtml'] .= $setting->output_html($value, '');
    }
}

// ── Output ────────────────────────────────────────────────────────────────────
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('pluginsettings', 'local_rtocompliance'),
    null,
    null,
    'settings'
);
echo local_rtocompliance_page_banner(get_string('pluginsettings', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/lib_plugin_settings', $templatedata);
echo $OUTPUT->footer();
