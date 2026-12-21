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
 * RTO Compliance plugin — alerts.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\ai\compliance_predictor;
use local_rtocompliance\audit_logger;

admin_externalpage_setup('local_rtocompliance_dashboard');
require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:viewreports', $context);

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$filter = optional_param('filter', 'all', PARAM_ALPHA);

$PAGE->set_url(new moodle_url('/local/rtocompliance/alerts.php', ['filter' => $filter]));
$PAGE->set_title(get_string('galr_title', 'local_rtocompliance'));
$PAGE->navbar->add(get_string('galr_title', 'local_rtocompliance'));

$predictor = new compliance_predictor();

if ($action === 'scan' && confirm_sesskey()) {
    $alerts = $predictor->run_predictive_analysis();
    audit_logger::log('scan', audit_logger::ENTITY_ALERT, 0, null, 'Compliance scan executed', null, ['alerts_count' => count($alerts)]);
    redirect(
        new moodle_url('/local/rtocompliance/alerts.php'),
        get_string('galr_scandone', 'local_rtocompliance', count($alerts)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'acknowledge' && $id > 0 && confirm_sesskey()) {
    global $DB;
    // BUG-3 FIX: Table is local_rtocompliance_ai_alerts (not local_rtocompliance_alerts).
    $alert = $DB->get_record('local_rtocompliance_ai_alerts', ['id' => $id]);
    if (!$alert) {
        audit_logger::log('error', audit_logger::ENTITY_ALERT, $id, null, 'Acknowledge failed: Alert not found', null, ['attempted_action' => 'acknowledge', 'user_id' => $USER->id, 'timestamp' => time()]);
        throw new moodle_exception('alertnotfound', 'local_rtocompliance', new moodle_url('/local/rtocompliance/alerts.php', ['filter' => $filter]), null, 'Alert ID: ' . $id);
    }
    $oldstatus = $alert->status;
    $predictor->acknowledge_alert($id, $USER->id);
    audit_logger::log_update(
        audit_logger::ENTITY_ALERT,
        $id,
        'Alert acknowledged: ' . $alert->alerttype . ' - Severity: ' . $alert->severity,
        ['status' => $oldstatus, 'severity' => $alert->severity, 'type' => $alert->alerttype, 'title' => $alert->title ?? ''],
        ['status' => 'acknowledged', 'acknowledged_by' => $USER->id, 'acknowledged_at' => time()]
    );
    redirect(
        new moodle_url('/local/rtocompliance/alerts.php', ['filter' => $filter]),
        get_string('galr_acknowledged', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'resolve' && $id > 0 && confirm_sesskey()) {
    global $DB;
    $notes = optional_param('notes', '', PARAM_TEXT);
    $alert = $DB->get_record('local_rtocompliance_ai_alerts', ['id' => $id]);
    if (!$alert) {
        audit_logger::log('error', audit_logger::ENTITY_ALERT, $id, null, 'Resolve failed: Alert not found', null, ['attempted_action' => 'resolve', 'user_id' => $USER->id, 'timestamp' => time()]);
        throw new moodle_exception('alertnotfound', 'local_rtocompliance', new moodle_url('/local/rtocompliance/alerts.php', ['filter' => $filter]), null, 'Alert ID: ' . $id);
    }
    $oldstatus = $alert->status;
    $predictor->resolve_alert($id, $USER->id, $notes);
    audit_logger::log_update(
        audit_logger::ENTITY_ALERT,
        $id,
        'Alert resolved: ' . $alert->alerttype . ' - Severity: ' . $alert->severity,
        ['status' => $oldstatus, 'severity' => $alert->severity, 'type' => $alert->alerttype, 'title' => $alert->title ?? ''],
        ['status' => 'resolved', 'resolved_by' => $USER->id, 'resolved_at' => time(), 'resolution_notes' => $notes]
    );
    redirect(
        new moodle_url('/local/rtocompliance/alerts.php', ['filter' => $filter]),
        get_string('galr_resolved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'dismiss' && $id > 0 && confirm_sesskey()) {
    global $DB;
    $alert = $DB->get_record('local_rtocompliance_ai_alerts', ['id' => $id]);
    if (!$alert) {
        audit_logger::log('error', audit_logger::ENTITY_ALERT, $id, null, 'Dismiss failed: Alert not found', null, ['attempted_action' => 'dismiss', 'user_id' => $USER->id, 'timestamp' => time()]);
        throw new moodle_exception('alertnotfound', 'local_rtocompliance', new moodle_url('/local/rtocompliance/alerts.php', ['filter' => $filter]), null, 'Alert ID: ' . $id);
    }
    $oldstatus = $alert->status;
    $predictor->dismiss_alert($id);
    audit_logger::log_update(
        audit_logger::ENTITY_ALERT,
        $id,
        'Alert dismissed: ' . $alert->alerttype . ' - Severity: ' . $alert->severity,
        ['status' => $oldstatus, 'severity' => $alert->severity, 'type' => $alert->alerttype, 'title' => $alert->title ?? ''],
        ['status' => 'dismissed', 'dismissed_by' => $USER->id, 'dismissed_at' => time()]
    );
    redirect(
        new moodle_url('/local/rtocompliance/alerts.php', ['filter' => $filter]),
        get_string('galr_dismissed', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_INFO
    );
}

$PAGE->add_body_class("path-local-rtocompliance");

$summary = $predictor->get_compliance_summary();

$statuscardcolor = 'green';
if ($summary['overall_status'] === 'critical') {
    $statuscardcolor = 'rose';
} else if ($summary['overall_status'] === 'warning') {
    $statuscardcolor = 'amber';
} else if ($summary['overall_status'] === 'attention') {
    $statuscardcolor = 'blue';
}

$statuskey = 'alerts_status_' . $summary['overall_status'];
$statcardshtml = local_rtocompliance_render_stat_cards([
    ['label' => get_string('alerts_card_status', 'local_rtocompliance'),
        'value' => get_string_manager()->string_exists($statuskey, 'local_rtocompliance')
            ? get_string($statuskey, 'local_rtocompliance') : ucfirst($summary['overall_status']),
        'color' => $statuscardcolor, 'icon' => 'activity'],
    ['label' => get_string('alerts_card_risk', 'local_rtocompliance'), 'value' => $summary['risk_score'] . '%',
        'color' => 'amber', 'icon' => 'target'],
    ['label' => get_string('alerts_card_critical', 'local_rtocompliance'), 'value' => $summary['by_severity']['critical'],
        'color' => $summary['by_severity']['critical'] > 0 ? 'rose' : 'green', 'icon' => 'alert'],
    ['label' => get_string('alerts_card_high', 'local_rtocompliance'), 'value' => $summary['by_severity']['high'],
        'color' => $summary['by_severity']['high'] > 0 ? 'amber' : 'green', 'icon' => 'alert'],
    ['label' => get_string('alerts_card_medium', 'local_rtocompliance'), 'value' => $summary['by_severity']['medium'],
        'color' => 'blue', 'icon' => 'shield'],
    ['label' => get_string('alerts_card_low', 'local_rtocompliance'), 'value' => $summary['by_severity']['low'],
        'color' => 'green', 'icon' => 'check'],
]);

$filterlabels = [
    'all' => get_string('galr_f_all', 'local_rtocompliance'),
    'critical' => get_string('alerts_card_critical', 'local_rtocompliance'),
    'high' => get_string('alerts_card_high', 'local_rtocompliance'),
    'medium' => get_string('alerts_card_medium', 'local_rtocompliance'),
    'low' => get_string('alerts_card_low', 'local_rtocompliance'),
];
$filterbuttons = [];
foreach ($filterlabels as $key => $label) {
    $url = new moodle_url('/local/rtocompliance/alerts.php', ['filter' => $key]);
    $filterbuttons[] = ['url' => $url->out(false) . '#filters', 'label' => $label, 'active' => $filter === $key];
}

$severityfilter = $filter === 'all' ? null : $filter;
$alerts = $predictor->get_active_alerts($severityfilter);

$alertitems = [];
foreach ($alerts as $alert) {
    $severity = in_array($alert->severity, ['critical', 'high', 'medium', 'low'], true) ? $alert->severity : 'info';
    $item = [
        'severityclass' => 'galr-sev-' . $severity,
        'severity' => ucfirst($alert->severity),
        'alerttype' => $alert->alerttype,
        'daystext' => '',
        'risktext' => '',
        'title' => format_string($alert->title),
        'description' => format_text($alert->description, FORMAT_PLAIN),
        'recommendation' => !empty($alert->recommendation) ? format_text($alert->recommendation, FORMAT_PLAIN) : '',
        'acknowledgeurl' => '',
        'resolveurl' => (new moodle_url('/local/rtocompliance/alerts.php', [
            'action' => 'resolve', 'id' => $alert->id, 'filter' => $filter, 'sesskey' => sesskey(),
        ]))->out(false),
        'dismissurl' => (new moodle_url('/local/rtocompliance/alerts.php', [
            'action' => 'dismiss', 'id' => $alert->id, 'filter' => $filter, 'sesskey' => sesskey(),
        ]))->out(false),
    ];
    if (!empty($alert->daysuntildue)) {
        $item['daystext'] = $alert->daysuntildue <= 0
            ? get_string('galr_overdue', 'local_rtocompliance')
            : get_string('galr_daysleft', 'local_rtocompliance', $alert->daysuntildue);
    }
    if (!empty($alert->riskscore)) {
        $item['risktext'] = get_string('galr_risk', 'local_rtocompliance', round($alert->riskscore));
    }
    if ($alert->status === 'active') {
        $item['acknowledgeurl'] = (new moodle_url('/local/rtocompliance/alerts.php', [
            'action' => 'acknowledge', 'id' => $alert->id, 'filter' => $filter, 'sesskey' => sesskey(),
        ]))->out(false);
    }
    $alertitems[] = $item;
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('galr_title', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/alerts', [
    'scanurl' => (new moodle_url('/local/rtocompliance/alerts.php', ['action' => 'scan', 'sesskey' => sesskey()]))->out(false),
    'statcardshtml' => $statcardshtml,
    'filters' => $filterbuttons,
    'hasalerts' => !empty($alertitems),
    'alerts' => $alertitems,
]);
echo $OUTPUT->footer();
