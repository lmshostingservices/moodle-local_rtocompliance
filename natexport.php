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
 * RTO Compliance plugin — natexport.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\nat_generator;

admin_externalpage_setup('local_rtocompliance_natexport');
require_login();
require_capability('local/rtocompliance:exportnat', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHA);
$year = optional_param('year', date('Y'), PARAM_INT);
$PAGE->set_title(get_string('natexport', 'local_rtocompliance'));
$PAGE->set_heading(get_string('nat_export_title', 'local_rtocompliance'));


$navheader = local_rtocompliance_render_nav_header(get_string('natexport', 'local_rtocompliance'), null, null, 'natexport');

if ($action === 'validate' && confirm_sesskey()) {
    $generator = new nat_generator($year);
    $result = $generator->validate();

    $SESSION->nat_validation = $result;
    redirect(new moodle_url('/local/rtocompliance/natexport.php', ['year' => $year]));
}

if ($action === 'generate' && confirm_sesskey()) {
    $generator = new nat_generator($year);
    $result = $generator->validate();

    if (!empty($result['errors'])) {
        // Bug 30: Validation errors may contain student names/USIs from the DB.
        // Sanitise before passing to redirect() which renders them in the notification.
        $safeerrors = array_map('htmlspecialchars', $result['errors']);
        redirect(
            new moodle_url('/local/rtocompliance/natexport.php', ['year' => $year]),
            get_string('dnx_cannot_generate', 'local_rtocompliance', implode(', ', $safeerrors)),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $files = $generator->generate_all();

    $zipfilename = 'AVETMISS_' . $year . '_' . date('Ymd_His') . '.zip';
    $tempdir = make_temp_directory('natexport');
    $zippath = $tempdir . '/' . $zipfilename;

    $zip = new ZipArchive();
    if ($zip->open($zippath, ZipArchive::CREATE) === true) {
        foreach ($files as $filename => $content) {
            $zip->addFromString($filename, $content);
        }
        $zip->close();

        $totalrecords = 0;
        foreach ($result['record_counts'] as $count) {
            $totalrecords += $count;
        }

        $export = new stdClass();
        $export->exporttype = 'nat';
        $export->exportedby = $USER->id;
        $export->periodstart = strtotime("$year-01-01");
        $export->periodend = strtotime("$year-12-31 23:59:59");
        $export->recordcount = $totalrecords;
        $export->validationerrors = count($result['errors']);
        $export->validationwarnings = count($result['warnings']);
        $export->filepath = $zipfilename;
        $export->status = 'generated';
        $export->timecreated = time();
        $export->id = $DB->insert_record('local_rtocompliance_exports', $export);

        $log = new stdClass();
        $log->action = 'generate';
        $log->component = 'natexport';
        $log->itemid = $export->id;
        $log->userid = $USER->id;
        $log->targetuserid = null;
        $log->details = json_encode(
            [
                'year' => $year,
                'files' => array_keys($files),
                'record_counts' => $result['record_counts'],
            ]
        );
        $log->ipaddress = getremoteaddr();
        $log->timecreated = time();
        $DB->insert_record('local_rtocompliance_log', $log);

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zipfilename . '"');
        header('Content-Length: ' . filesize($zippath));
        readfile($zippath);
        unlink($zippath);
        exit;
    } else {
        redirect(
            new moodle_url('/local/rtocompliance/natexport.php', ['year' => $year]),
            get_string('dnx_zip_failed', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

// TASK-77 (v5.9.357): Count VET enrolments with no qualification code — warn before export.
$blankprogramcodecount = (int)$DB->count_records_sql(
    "SELECT COUNT(*)
       FROM {local_rtocompliance_enrolments}
      WHERE (programcode IS NULL OR programcode = '')
        AND courseid IS NOT NULL
        AND courseid > 0
        AND (vetflag IS NULL OR vetflag != 'N')"
);

$PAGE->add_body_class("path-local-rtocompliance");

// TASK-24 (v5.9.323): State portal reference ID panel.
// These config values are NOT NAT file fields — they are identifiers admins must type into
// state portals (QLD RAPT, NSW Smart & Skilled, VIC SVTS, etc.) when uploading their AVETMISS
// files. Showing them here saves navigating away to RTO Settings mid-export.
// TASK-30 (v5.9.325): Each configured row now also shows a "Go to portal →" link.
$portalurls = [
    'qld_dtet_rtoid'    => 'https://rapt.training.qld.gov.au/',
    'nsw_commitment_id' => 'https://smartandskilled.nsw.gov.au/',
    'vic_contract_id'   => 'https://www.svts.vic.gov.au/',
    'sa_contract_ref'   => 'https://starr.sa.gov.au/',
    'wa_contract_number' => 'https://rapt.dtwd.wa.gov.au/',
    'tas_contract_ref'  => 'https://www.skills.tas.gov.au/',
    'nt_contract_ref'   => 'https://training.nt.gov.au/',
    'act_avetars_ref'   => 'https://www.avetars.act.gov.au/',
];
$portalids = [];
foreach (array_keys($portalurls) as $key) {
    $val = get_config('local_rtocompliance', $key);
    if (!empty($val)) {
        $portalids[] = [
            'label' => get_string($key, 'local_rtocompliance'),
            'value' => $val,
            'url' => $portalurls[$key],
        ];
    }
}
$statefundingurl = new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_statefunding']);

$currentyear = date('Y');
$years = [];
for ($y = $currentyear; $y >= $currentyear - 5; $y--) {
    $years[] = ['value' => $y, 'selected' => (int)$y === (int)$year];
}

$validationctx = null;
if (!empty($SESSION->nat_validation)) {
    $validation = $SESSION->nat_validation;
    unset($SESSION->nat_validation);
    $counts = [];
    foreach ($validation['record_counts'] ?? [] as $file => $count) {
        $counts[] = get_string('dnx_record_count', 'local_rtocompliance', (object)['file' => $file, 'count' => $count]);
    }
    $validationctx = [
        'errors' => array_values($validation['errors'] ?? []),
        'haserrors' => !empty($validation['errors']),
        'warnings' => array_values($validation['warnings'] ?? []),
        'haswarnings' => !empty($validation['warnings']),
        'passed' => empty($validation['errors']) && empty($validation['warnings']),
        'counts' => $counts,
        'hascounts' => !empty($counts),
    ];
}

$natfiles = [];
foreach (['00010', '00020', '00030', '00060', '00080', '00085', '00090', '00100', '00120', '00130'] as $code) {
    $natfiles[] = [
        'code' => 'NAT' . $code,
        'name' => get_string('dnx_nat' . $code . '_name', 'local_rtocompliance'),
        'desc' => get_string('dnx_nat' . $code . '_desc', 'local_rtocompliance'),
    ];
}

$exportrows = [];
foreach ($DB->get_records('local_rtocompliance_exports', [], 'timecreated DESC', '*', 0, 10) as $export) {
    $exportrows[] = [
        'date' => userdate($export->timecreated, '%d %b %Y %H:%M'),
        'period' => date('Y', $export->periodstart),
        'records' => $export->recordcount,
        'errors' => $export->validationerrors > 0
            ? get_string('dnx_errors_count', 'local_rtocompliance', $export->validationerrors) : '',
        'warnings' => $export->validationwarnings > 0
            ? get_string('dnx_warnings_count', 'local_rtocompliance', $export->validationwarnings) : '',
        'passed' => !($export->validationerrors > 0) && !($export->validationwarnings > 0),
        'downloadurl' => (new moodle_url('/local/rtocompliance/download_nat.php', ['id' => $export->id, 'sesskey' => sesskey()]))->out(false),
    ];
}

echo $OUTPUT->header();
echo $navheader;
echo $OUTPUT->render_from_template('local_rtocompliance/natexport_page', [
    'hasportalids' => !empty($portalids),
    'portalids' => $portalids,
    'statefundingurl' => $statefundingurl->out(false),
    'unconfigured' => get_string(
        'portal_reference_ids_unconfigured',
        'local_rtocompliance',
        html_writer::link($statefundingurl, get_string('statefunding_settings', 'local_rtocompliance'))
    ),
    'formurl' => $PAGE->url->out_omit_querystring(),
    'years' => $years,
    'validation' => $validationctx,
    'natfiles' => $natfiles,
    'blankprogramcode' => $blankprogramcodecount > 0
        ? get_string('nat_warn_blank_programcode_heading', 'local_rtocompliance', $blankprogramcodecount) : '',
    'skippedurl' => (new moodle_url('/local/rtocompliance/skipped_programcodes.php'))->out(false),
    'validateurl' => (new moodle_url('/local/rtocompliance/natexport.php', ['action' => 'validate', 'year' => $year, 'sesskey' => sesskey()]))->out(false),
    'generateurl' => (new moodle_url('/local/rtocompliance/natexport.php', ['action' => 'generate', 'year' => $year, 'sesskey' => sesskey()]))->out(false),
    'hasexports' => !empty($exportrows),
    'exports' => $exportrows,
]);
echo $OUTPUT->footer();
