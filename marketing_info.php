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
 * RTO Compliance plugin — marketing_info.php.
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
$PAGE->set_url('/local/rtocompliance/marketing_info.php');
$PAGE->set_title(get_string('lib_nav_marketing_information', 'local_rtocompliance'));
$PAGE->set_heading(get_string('lib_nav_marketing_information', 'local_rtocompliance'));

$PAGE->add_body_class("path-local-rtocompliance");

$context = context_system::instance();
$canmanage = has_capability('local/rtocompliance:manage', $context);

// STANDARD 2.1 PRE-ENROLMENT DISCLOSURE REGISTER (v5.9.428).
// The mandatory information an RTO must disclose to prospective students BEFORE
// enrolment / before payment. Each item records whether it is disclosed and where
// it is provided, plus a retained pre-payment fee/obligation acknowledgement — the
// evidence ASQA looks for under Standard 2.1. Persisted server-side in plugin config
// (no Moodle core writes, no schema change), matching the student-support pattern.
$disclosureitems = [];
$disclosurekeys = ['products', 'fees', 'refunds', 'feeprotect', 'entry', 'usi', 'support', 'thirdparty', 'obligations',
    'complaints', 'recognition', 'outcome', 'privacy'];
foreach ($disclosurekeys as $itemkey) {
    $disclosureitems[$itemkey] = get_string('hmi_item_' . $itemkey, 'local_rtocompliance');
}

// Load saved state.
$saved = [];
$rawsaved = get_config('local_rtocompliance', 'marketing_disclosures');
if ($rawsaved) {
    $decoded = json_decode($rawsaved, true);
    if (is_array($decoded)) {
        $saved = $decoded;
    }
}
$ackprepay = (int) get_config('local_rtocompliance', 'marketing_prepay_ack');
$reviewdate = (string) get_config('local_rtocompliance', 'marketing_review_date');

// Handle save.
if ($canmanage && optional_param('action', '', PARAM_ALPHA) === 'save' && confirm_sesskey()) {
    $new = [];
    foreach ($disclosureitems as $key => $label) {
        $new[$key] = [
            'disclosed' => optional_param('disclosed_' . $key, 0, PARAM_INT) ? 1 : 0,
            'where'     => clean_param(optional_param('where_' . $key, '', PARAM_TEXT), PARAM_TEXT),
        ];
    }
    set_config('marketing_disclosures', json_encode($new), 'local_rtocompliance');
    set_config('marketing_prepay_ack', optional_param('ackprepay', 0, PARAM_INT) ? 1 : 0, 'local_rtocompliance');
    $rd = optional_param('reviewdate', '', PARAM_TEXT);
    set_config('marketing_review_date', $rd !== '' ? clean_param($rd, PARAM_TEXT) : '', 'local_rtocompliance');
    if (function_exists('local_rtocompliance_log_action')) {
        local_rtocompliance_log_action('update', 'marketing_disclosures', 0, ['items' => count($new)]);
    }
    redirect(
        new moodle_url('/local/rtocompliance/marketing_info.php'),
        get_string('hmi_saved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Compute coverage.
$total = count($disclosureitems);
$done = 0;
foreach ($disclosureitems as $key => $label) {
    if (!empty($saved[$key]['disclosed'])) {
        $done++;
    }
}
$pct = $total > 0 ? (int) round(($done / $total) * 100) : 0;

$items = [];
foreach ($disclosureitems as $key => $label) {
    $items[] = [
        'key' => $key,
        'label' => $label,
        'done' => !empty($saved[$key]['disclosed']),
        'where' => isset($saved[$key]['where']) ? (string) $saved[$key]['where'] : '',
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('lib_nav_marketing_information', 'local_rtocompliance'),
    null,
    null,
    'marketing_info'
);
echo $OUTPUT->render_from_template('local_rtocompliance/help_marketinginfo', [
    'canmanage' => $canmanage,
    'actionurl' => (new moodle_url('/local/rtocompliance/marketing_info.php'))->out(false),
    'sesskey' => sesskey(),
    'pct' => $pct,
    'covclass' => $pct >= 100 ? 'good' : ($pct >= 60 ? 'warn' : 'bad'),
    'coverage' => get_string('hmi_coverage', 'local_rtocompliance', (object) ['done' => $done, 'total' => $total]),
    'ackprepay' => !empty($ackprepay),
    'items' => $items,
    'reviewdate' => $reviewdate,
]);

echo $OUTPUT->footer();
