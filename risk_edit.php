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
 * RTO Compliance plugin — risk_edit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

$id       = optional_param('id', 0, PARAM_INT);
$category = optional_param('category', 'operational', PARAM_TEXT);
$allowedcategories = ['operational', 'financial', 'conflict_of_interest', 'under18', 'reputational', 'safety', 'compliance', 'strategic'];
$category = in_array($category, $allowedcategories, true) ? $category : 'operational';

admin_externalpage_setup('local_rtocompliance_risk');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_url('/local/rtocompliance/risk_edit.php', ['id' => $id]);
$PAGE->set_title(get_string($id ? 'grke_edit' : 'grk_add', 'local_rtocompliance'));
$PAGE->set_heading(get_string($id ? 'grke_edit' : 'grk_add', 'local_rtocompliance'));

$dbman = $DB->get_manager();

$record = null;
if ($id && $dbman->table_exists('local_rtocompliance_risks')) {
    $record = $DB->get_record('local_rtocompliance_risks', ['id' => $id]);
    if (!$record) {
        redirect(new moodle_url('/local/rtocompliance/risk.php'), get_string('grke_notfound', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
}

$action = optional_param('action', '', PARAM_ALPHA);

if ($action === 'save' && confirm_sesskey()) {
    $data = new stdClass();
    $data->risktitle        = required_param('risktitle', PARAM_TEXT);
    $data->riskcategory     = required_param('riskcategory', PARAM_TEXT);
    $data->riskcategory     = in_array($data->riskcategory, ['operational', 'financial', 'conflict_of_interest', 'under18', 'reputational', 'safety', 'compliance', 'strategic'], true) ? $data->riskcategory : 'operational';
    $data->riskdescription  = optional_param('riskdescription', '', PARAM_TEXT);
    $data->likelihood       = required_param('likelihood', PARAM_INT);
    $data->impact           = required_param('impact', PARAM_INT);
    $data->riskowner        = optional_param('riskowner', '', PARAM_TEXT);
    $data->mitigationplan   = optional_param('mitigationplan', '', PARAM_TEXT);
    $revdateraw             = optional_param('reviewdate', '', PARAM_TEXT);
    $data->reviewdate       = $revdateraw ? strtotime($revdateraw) : null;
    $data->status           = required_param('status', PARAM_ALPHA);
    $data->notes            = optional_param('notes', '', PARAM_TEXT);
    $data->timemodified     = time();

    $data->likelihood = max(1, min(5, (int)$data->likelihood));
    $data->impact     = max(1, min(5, (int)$data->impact));

    if ($dbman->table_exists('local_rtocompliance_risks')) {
        if ($id && $record) {
            $data->id = $id;
            $DB->update_record('local_rtocompliance_risks', $data);
            local_rtocompliance_log_action('update', 'governance', $id, ['risk' => $data->risktitle]);
            redirect(new moodle_url('/local/rtocompliance/risk.php'), get_string('grke_updated', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
        } else {
            $data->timecreated = time();
            $DB->insert_record('local_rtocompliance_risks', $data);
            local_rtocompliance_log_action('create', 'governance', 0, ['risk' => $data->risktitle, 'category' => $data->riskcategory]);
            redirect(new moodle_url('/local/rtocompliance/risk.php'), get_string('grke_added', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
}

if ($action === 'delete' && $id && confirm_sesskey()) {
    if ($dbman->table_exists('local_rtocompliance_risks')) {
        $DB->delete_records('local_rtocompliance_risks', ['id' => $id]);
        local_rtocompliance_log_action('delete', 'governance', $id, []);
        redirect(new moodle_url('/local/rtocompliance/risk.php'), get_string('grke_deleted', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

$PAGE->add_body_class("path-local-rtocompliance");
$PAGE->requires->js_call_amd('local_rtocompliance/ai_suggest', 'init');
echo $OUTPUT->header();

// Use local_aiconfig (Central Config plugin) if installed — same priority chain as external.php.
$rtocaicfglib = $CFG->dirroot . '/local/aiconfig/lib.php';
if (file_exists($rtocaicfglib)) {
    require_once($rtocaicfglib);
}
$rtocapikey = function_exists('local_aiconfig_get_apikey')
    ? (local_aiconfig_get_apikey('local_rtocompliance') ?: get_config('local_rtocompliance', 'apikey') ?: '')
    : (get_config('local_rtocompliance', 'apikey') ?: '');
$rtocapibase = rtrim(get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com', '/');
echo html_writer::tag(
    'div',
    '',
    \local_rtocompliance\byok::page_attributes() + [
        'id'            => 'rtoc-ai-config',
        'data-api-base' => $rtocapibase,
        'style'         => 'display:none',
        'aria-hidden'   => 'true',
    ]
);

echo local_rtocompliance_render_nav_header(get_string('grk_nav', 'local_rtocompliance'));

$formdata = $record ?: new stdClass();
if (!$id) {
    $formdata->riskcategory = $category;
    $formdata->likelihood   = 3;
    $formdata->impact       = 3;
    $formdata->status       = 'open';
}

/**
 * Build select options for the risk_edit template.
 *
 * @param array $options value => label
 * @param mixed $selected Selected value
 * @return array List of [value, label, selected]
 */
function local_rtocompliance_risk_edit_options(array $options, $selected): array {
    $out = [];
    foreach ($options as $value => $label) {
        $out[] = ['value' => $value, 'label' => $label, 'selected' => (string)$value === (string)$selected];
    }
    return $out;
}

$categoryoptions = [];
foreach (['operational', 'financial', 'compliance', 'safety', 'reputational', 'under18', 'conflict_of_interest'] as $cat) {
    $categoryoptions[$cat] = get_string('grke_cat_' . $cat, 'local_rtocompliance');
}
$likelihoodoptions = [];
$impactoptions = [];
for ($i = 1; $i <= 5; $i++) {
    $likelihoodoptions[$i] = get_string('grke_option', 'local_rtocompliance', (object)[
        'value' => $i,
        'label' => get_string('grk_like_' . $i, 'local_rtocompliance'),
    ]);
    $impactoptions[$i] = get_string('grke_option', 'local_rtocompliance', (object)[
        'value' => $i,
        'label' => get_string('grk_imp_' . $i, 'local_rtocompliance'),
    ]);
}
$statusoptions = [];
foreach (['open', 'mitigated', 'closed'] as $st) {
    $statusoptions[$st] = get_string('grke_status_' . $st, 'local_rtocompliance');
}

echo $OUTPUT->render_from_template('local_rtocompliance/risk_edit', [
    'heading' => get_string($id ? 'grke_heading_edit' : 'grke_heading_add', 'local_rtocompliance'),
    'backurl' => (new moodle_url('/local/rtocompliance/risk.php'))->out(false),
    'actionurl' => $PAGE->url->out_omit_querystring(),
    'sesskey' => sesskey(),
    'id' => $id,
    'risktitle' => $formdata->risktitle ?? '',
    'categories' => local_rtocompliance_risk_edit_options($categoryoptions, $formdata->riskcategory ?? 'operational'),
    'riskdescription' => $formdata->riskdescription ?? '',
    'likelihoods' => local_rtocompliance_risk_edit_options($likelihoodoptions, $formdata->likelihood ?? 3),
    'impacts' => local_rtocompliance_risk_edit_options($impactoptions, $formdata->impact ?? 3),
    'riskowner' => $formdata->riskowner ?? '',
    'mitigationplan' => $formdata->mitigationplan ?? '',
    'reviewdate' => !empty($formdata->reviewdate) ? date('Y-m-d', $formdata->reviewdate) : '',
    'statuses' => local_rtocompliance_risk_edit_options($statusoptions, $formdata->status ?? 'open'),
    'notes' => $formdata->notes ?? '',
    'submitlabel' => get_string($id ? 'grke_update' : 'grke_save', 'local_rtocompliance'),
    'deleteurl' => $id ? (new moodle_url(
        '/local/rtocompliance/risk_edit.php',
        ['id' => $id, 'action' => 'delete', 'sesskey' => sesskey()]
    ))->out(false) : '',
]);
echo $OUTPUT->footer();
