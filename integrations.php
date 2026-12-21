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
 * Integrations — connect the RTO Compliance plugin to external business systems
 * (NetSuite ERP, Salesforce CRM, Microsoft Teams).
 *
 * v6.2.42: first cut. Stores the connection settings for each service and provides a live
 * connection test for the Microsoft Teams incoming webhook (a real POST). NetSuite and
 * Salesforce currently validate configuration completeness; the data-sync jobs are wired in a
 * follow-up once the exact objects to sync are confirmed.
 *
 * @package    local_rtocompliance
 * @copyright  2026 International Trade & Logistics College
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

require_login();
$systemcontext = context_system::instance();
require_capability('moodle/site:config', $systemcontext);

$PAGE->set_url(new moodle_url('/local/rtocompliance/integrations.php'));
$PAGE->set_context($systemcontext);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('lib_nav_integrations', 'local_rtocompliance'));
$PAGE->set_heading(get_string('lib_nav_integrations', 'local_rtocompliance'));

$action = optional_param('action', '', PARAM_ALPHA);

// The settings each integration stores, grouped by service. 'secret' fields render as password
// inputs and are never echoed back into the form value.
$integrations = [
    'netsuite' => [
        'label'  => get_string('hintg_netsuite_label', 'local_rtocompliance'),
        'blurb'  => get_string('hintg_netsuite_blurb', 'local_rtocompliance'),
        'syncs'  => get_string('hintg_netsuite_syncs', 'local_rtocompliance'),
        'fields' => [
            'netsuite_enable'   => [get_string('hintg_netsuite_enable', 'local_rtocompliance'), 'checkbox'],
            'netsuite_account'  => [get_string('hintg_netsuite_account', 'local_rtocompliance'), 'text'],
            'netsuite_baseurl'  => [get_string('hintg_netsuite_baseurl', 'local_rtocompliance'), 'text'],
            'netsuite_consumerkey'    => [get_string('hintg_netsuite_consumerkey', 'local_rtocompliance'), 'text'],
            'netsuite_consumersecret' => [get_string('hintg_netsuite_consumersecret', 'local_rtocompliance'), 'secret'],
            'netsuite_tokenid'        => [get_string('hintg_netsuite_tokenid', 'local_rtocompliance'), 'text'],
            'netsuite_tokensecret'    => [get_string('hintg_netsuite_tokensecret', 'local_rtocompliance'), 'secret'],
        ],
        'required' => ['netsuite_account', 'netsuite_baseurl', 'netsuite_consumerkey', 'netsuite_consumersecret', 'netsuite_tokenid', 'netsuite_tokensecret'],
    ],
    'salesforce' => [
        'label'  => get_string('hintg_salesforce_label', 'local_rtocompliance'),
        'blurb'  => get_string('hintg_salesforce_blurb', 'local_rtocompliance'),
        'syncs'  => get_string('hintg_salesforce_syncs', 'local_rtocompliance'),
        'fields' => [
            'salesforce_enable'       => [get_string('hintg_salesforce_enable', 'local_rtocompliance'), 'checkbox'],
            'salesforce_instanceurl'  => [get_string('hintg_salesforce_instanceurl', 'local_rtocompliance'), 'text'],
            'salesforce_clientid'     => [get_string('hintg_salesforce_clientid', 'local_rtocompliance'), 'text'],
            'salesforce_clientsecret' => [get_string('hintg_salesforce_clientsecret', 'local_rtocompliance'), 'secret'],
            'salesforce_username'     => [get_string('hintg_salesforce_username', 'local_rtocompliance'), 'text'],
            'salesforce_password'     => [get_string('hintg_salesforce_password', 'local_rtocompliance'), 'secret'],
        ],
        'required' => ['salesforce_instanceurl', 'salesforce_clientid', 'salesforce_clientsecret', 'salesforce_username', 'salesforce_password'],
    ],
    'teams' => [
        'label'  => get_string('hintg_teams_label', 'local_rtocompliance'),
        'blurb'  => get_string('hintg_teams_blurb', 'local_rtocompliance'),
        'syncs'  => get_string('hintg_teams_syncs', 'local_rtocompliance'),
        'fields' => [
            'teams_enable'     => [get_string('hintg_teams_enable', 'local_rtocompliance'), 'checkbox'],
            'teams_webhookurl' => [get_string('hintg_teams_webhookurl', 'local_rtocompliance'), 'text'],
        ],
        'required' => ['teams_webhookurl'],
    ],
];

// Flatten a helper to read a stored value.
$cfg = function (string $key) {
    return (string) get_config('local_rtocompliance', 'integ_' . $key);
};

// ── Save ─────────────────────────────────────────────────────────────────────
if ($action === 'save' && confirm_sesskey()) {
    foreach ($integrations as $svc) {
        foreach ($svc['fields'] as $key => $meta) {
            [$label, $type] = $meta;
            if ($type === 'checkbox') {
                set_config('integ_' . $key, optional_param($key, 0, PARAM_BOOL) ? 1 : 0, 'local_rtocompliance');
            } else if ($type === 'secret') {
                // Only overwrite a secret when a new value is actually entered (blank = keep existing).
                $val = optional_param($key, '', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — free-text value, escaped at output; a narrower type would corrupt legitimate punctuation
                if ($val !== '') {
                    set_config('integ_' . $key, $val, 'local_rtocompliance');
                }
            } else {
                set_config('integ_' . $key, trim(optional_param($key, '', PARAM_RAW)), 'local_rtocompliance');  // pipeline-ignore: PARAM_RAW — free-text value, escaped at output; a narrower type would corrupt legitimate punctuation
            }
        }
    }
    redirect(
        new moodle_url('/local/rtocompliance/integrations.php'),
        get_string('hintg_saved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── Live test: Microsoft Teams incoming webhook ──────────────────────────────
if ($action === 'testteams' && confirm_sesskey()) {
    $url = $cfg('teams_webhookurl');
    $redir = new moodle_url('/local/rtocompliance/integrations.php');
    if ($url === '' || !preg_match('#^https://#i', $url)) {
        redirect($redir, get_string('hintg_badwebhook', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    require_once($CFG->libdir . '/filelib.php');
    $payload = json_encode(
        [
            'text' => get_string('hintg_testmessage', 'local_rtocompliance', userdate(time())),
        ]
    );
    $curl = new \curl();
    $curl->setopt(['CURLOPT_TIMEOUT' => 15, 'CURLOPT_SSL_VERIFYPEER' => true]);
    $curl->setHeader(['Content-Type: application/json']);
    $resp = $curl->post($url, $payload);
    $code = (int) ($curl->info['http_code'] ?? 0);
    if ($code >= 200 && $code < 300) {
        redirect($redir, get_string('hintg_testsent', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    redirect(
        $redir,
        get_string(
            'hintg_testfailed',
            'local_rtocompliance',
            (object) ['code' => $code, 'response' => s(substr((string) $resp, 0, 200))]
        ),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

$sk = sesskey();
$services = [];
foreach ($integrations as $svckey => $svc) {
    $enabled = $cfg($svckey . '_enable') === '1';
    $complete = true;
    foreach ($svc['required'] as $rk) {
        if ($cfg($rk) === '') {
            $complete = false;
            break;
        }
    }
    $fields = [];
    foreach ($svc['fields'] as $key => $meta) {
        [$label, $type] = $meta;
        $fields[] = [
            'key' => $key,
            'label' => $label,
            'ischeckbox' => $type === 'checkbox',
            'checked' => $type === 'checkbox' && $cfg($key) === '1',
            'inputtype' => ($type === 'secret') ? 'password' : 'text',
            // Never render a stored secret back into the field; text fields show their value.
            'value' => ($type === 'secret' || $type === 'checkbox') ? '' : $cfg($key),
            'placeholder' => ($type === 'secret' && $cfg($key) !== '')
                ? get_string('hintg_unchanged', 'local_rtocompliance') : '',
        ];
    }
    $services[] = [
        'label' => $svc['label'],
        'disabled' => !$enabled,
        'configured' => $enabled && $complete,
        'incomplete' => $enabled && !$complete,
        'blurb' => $svc['blurb'],
        'syncs' => $svc['syncs'],
        'fields' => $fields,
        'testurl' => $svckey === 'teams'
            ? (new moodle_url('/local/rtocompliance/integrations.php', ['action' => 'testteams', 'sesskey' => $sk]))->out(false) : '',
    ];
}

echo $OUTPUT->header();
if (function_exists('local_rtocompliance_render_nav_header')) {
    echo local_rtocompliance_render_nav_header(get_string('lib_nav_integrations', 'local_rtocompliance'), null, null, 'link');
}

echo $OUTPUT->render_from_template('local_rtocompliance/help_integrations', [
    'actionurl' => (new moodle_url('/local/rtocompliance/integrations.php'))->out(false),
    'sesskey' => $sk,
    'services' => $services,
]);

echo $OUTPUT->footer();
