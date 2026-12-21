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
 * RTO Compliance plugin — rpl_edit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

$id  = optional_param('id', 0, PARAM_INT);
$tab = optional_param('tab', 'rpl', PARAM_ALPHA);

admin_externalpage_setup('local_rtocompliance_rpl');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_url('/local/rtocompliance/rpl_edit.php', ['id' => $id, 'tab' => $tab]);
$PAGE->set_title(get_string($id ? 'rpl_e_ed_title_edit' : 'rpl_e_ed_title_add', 'local_rtocompliance'));
$PAGE->set_heading(get_string($id ? 'rpl_e_ed_heading_edit' : 'rpl_e_ed_heading_add', 'local_rtocompliance'));

$dbman = $DB->get_manager();

$record = null;
if ($id && $dbman->table_exists('local_rtocompliance_rpl')) {
    $record = $DB->get_record('local_rtocompliance_rpl', ['id' => $id]);
    if (!$record) {
        redirect(new moodle_url('/local/rtocompliance/rpl.php'), get_string('rpl_e_ed_notfound', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_ERROR);
    }
    $tab = $record->rpltype === 'credit_transfer' ? 'credit' : 'rpl';
}

$action = optional_param('action', '', PARAM_ALPHA);

if ($action === 'save' && confirm_sesskey()) {
    // Bug I note: studentname is stored as free text with no foreign key to
    // local_rtocompliance_students or the Moodle user table. This means RPL
    // records cannot be reconciled with AVETMISS enrolments, USI records, or
    // certificates (a name typo silently orphans the record). A future schema
    // upgrade should add a nullable `userid` column and resolve the student via
    // a Moodle user selector rather than a plain text field.
    $data = new stdClass();
    $data->studentid          = optional_param('studentid', 0, PARAM_INT) ?: null;
    $data->studentname        = optional_param('studentname', '', PARAM_TEXT);
    // Auto-fill the display name from the linked student when left blank.
    if (($data->studentname === '' || $data->studentname === null) && $data->studentid) {
        $srec = $DB->get_record_sql(
            "SELECT u.firstname, u.lastname FROM {local_rtocompliance_students} s
               JOIN {user} u ON u.id = s.userid WHERE s.id = :sid",
            ['sid' => $data->studentid]
        );
        if ($srec) {
            $data->studentname = trim($srec->firstname . ' ' . $srec->lastname);
        }
    }
    $data->unitcode           = optional_param('unitcode', '', PARAM_TEXT);
    $data->unitname           = optional_param('unitname', '', PARAM_TEXT);
    // RPL-P1 (v5.9.424): superseded→current unit mapping. Capture the prior/superseded
    // unit the student actually holds and its TGA equivalence to the current unit being
    // granted, so credit for a current unit based on a superseded one is documented
    // (and a "not equivalent" mapping is visibly flagged as needing gap assessment).
    $data->supersededunitcode = strtoupper(trim(optional_param('supersededunitcode', '', PARAM_TEXT)));
    $data->unitequivalence    = optional_param('unitequivalence', '', PARAM_ALPHAEXT);
    // RPL-P1 (v5.9.424): evidence-to-criteria matrix arrives as a JSON string from the
    // repeating table. Normalise it (decode → keep only well-formed rows → re-encode) so
    // only clean data is stored; an empty/garbage payload becomes null.
    $matrixraw = optional_param('evidencematrix', '', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — JSON document, json_decode()'d immediately and rejected if it does not decode
    $data->evidencematrix = null;
    if (trim($matrixraw) !== '') {
        $decoded = json_decode($matrixraw, true);
        if (is_array($decoded)) {
            $clean = [];
            foreach ($decoded as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $criterion = trim((string)($row['criterion'] ?? ''));
                $evidence  = trim((string)($row['evidence'] ?? ''));
                $judgement = trim((string)($row['judgement'] ?? ''));
                if ($criterion === '' && $evidence === '' && $judgement === '') {
                    continue;
                }
                $clean[] = [
                    'criterion' => clean_param($criterion, PARAM_TEXT),
                    'evidence'  => clean_param($evidence, PARAM_TEXT),
                    'judgement' => clean_param($judgement, PARAM_TEXT),
                ];
            }
            if (!empty($clean)) {
                $data->evidencematrix = json_encode($clean);
            }
        }
    }
    $data->qualcode           = optional_param('qualcode', '', PARAM_TEXT);
    $data->qualname           = optional_param('qualname', '', PARAM_TEXT);
    $data->rpltype            = required_param('rpltype', PARAM_ALPHANUMEXT);
    $data->evidencedescription = optional_param('evidencedescription', '', PARAM_TEXT);
    $data->evidencefiles      = optional_param('evidencefiles', '', PARAM_TEXT);
    $data->assessorname       = optional_param('assessorname', '', PARAM_TEXT);
    // RPL-P2 (v5.9.421): capture the real assessor (trainer selector → user id) so the
    // decision can be tied to a person whose competence/currency the RTO can evidence
    // (Standard 1.5), not just a free-typed name.
    $data->assessoruserid     = optional_param('assessoruserid', 0, PARAM_INT) ?: null;
    // Keep the display name in sync so the register and exports still show a name even
    // when the assessor was chosen from the trainer dropdown and no name was typed.
    if (!empty($data->assessoruserid) && trim((string) $data->assessorname) === '') {
        $au = $DB->get_record('user', ['id' => $data->assessoruserid], 'firstname, lastname');
        if ($au) {
            $data->assessorname = trim($au->firstname . ' ' . $au->lastname);
        }
    }
    $data->decision           = required_param('decision', PARAM_ALPHAEXT);
    $decdateraw               = optional_param('decisiondate', '', PARAM_TEXT);
    $data->decisiondate       = $decdateraw ? strtotime($decdateraw) : null;
    $data->decisionreason     = optional_param('decisionreason', '', PARAM_TEXT);
    $data->sourcequalcode     = optional_param('sourcequalcode', '', PARAM_TEXT);
    $data->sourcertoid        = optional_param('sourcertoid', '', PARAM_TEXT);
    $data->usitranscriptverified = optional_param('usitranscriptverified', 0, PARAM_INT);
    // RPL-P2 (v5.9.421): procedural-fairness — record that the outcome was communicated
    // to the student, and when/how (Standard 1.6 requires the student be informed of the
    // decision). The date defaults to the decision date when the flag is set but no date
    // is entered, so the common case needs one click.
    $data->outcomecommunicated = optional_param('outcomecommunicated', 0, PARAM_INT);
    $occdateraw               = optional_param('outcomecommunicateddate', '', PARAM_TEXT);
    $data->outcomecommunicateddate = $occdateraw ? strtotime($occdateraw) : null;
    if ($data->outcomecommunicated && empty($data->outcomecommunicateddate)) {
        $data->outcomecommunicateddate = $data->decisiondate ?: time();
    }
    $data->outcomecommunicatedmethod = optional_param('outcomecommunicatedmethod', '', PARAM_TEXT);
    $data->timemodified       = time();

    // RPL-REQUIRED-FIELDS (v5.9.416): the form marks Student, Decision and Decision
    // Reason as required (*), but only rpltype/decision were enforced server-side, so
    // a record could be saved with no student link (silently orphaning it from Student
    // Results) and no documented rationale (ASQA requires written justification for
    // every RPL/CT decision). Enforce them here before writing.
    $rplnostudent = empty($data->studentid);
    $rplnoreason = trim((string)$data->decisionreason) === '';
    if ($rplnostudent || $rplnoreason) {
        $rplerrkey = $rplnostudent ? ($rplnoreason ? 'rpl_e_ed_err_both' : 'rpl_e_ed_err_student') : 'rpl_e_ed_err_reason';
        redirect(
            new moodle_url('/local/rtocompliance/rpl_edit.php', ['id' => $id, 'tab' => $tab]),
            get_string($rplerrkey, 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    if ($dbman->table_exists('local_rtocompliance_rpl')) {
        // Version 5.9.381: an APPROVED (or partially approved) decision linked to a real
        // student + unit posts the RPL/CT outcome into the results register.
        // CT-GATE-CREATE-PATH-FIX (v6.3.30): the closure used to capture $id by value, which is
        // 0 on the create path. The uploaded-source-certificate branch of the credit-transfer
        // gate below was guarded on that $id being truthy, so on a NEW record the ct_sourcecert
        // files uploaded moments earlier were never counted: an assessor who attached the
        // issuing RTO's testamur (rather than ticking "USI transcript verified") got a record
        // saved as Approved with no outcome 60 posted, and a warning telling them to do exactly
        // what they had just done. The record id is now passed in by the caller — $newid on the
        // create path — so the gate sees the files in both cases.
        $postoutcome = function (int $recordid) use ($data) {
            if (
                in_array($data->decision, ['approved', 'partially_approved'], true)
                    && !empty($data->studentid) && trim((string)$data->unitcode) !== ''
            ) {
                // RPL-P1 (v5.9.424): a NOT-EQUIVALENT superseded-unit mapping cannot justify
                // credit on its own — the gap must be assessed. Advise (non-blocking) so the
                // assessor confirms the current unit was actually met, not merely mapped.
                if ((string)($data->unitequivalence ?? '') === 'not_equivalent') {
                    \core\notification::add(
                        get_string('rpl_e_ed_notequiv', 'local_rtocompliance', s($data->unitcode)),
                        \core\output\notification::NOTIFY_WARNING
                    );
                }
                // CT-SOURCE-GATE (v5.9.419, hardening Standard 1.7 / A-P2-2): credit
                // transfer is national recognition — the RTO must sight and authenticate
                // the ORIGINAL AQF certification from the issuing RTO. Before the CT
                // outcome (60) is posted to the results register we now require BOTH an
                // authenticated source — a verified USI transcript OR an uploaded source
                // certificate/transcript on this record — AND the source qualification
                // code. Previously only the self-attested "USI transcript verified"
                // checkbox was required, with no source document or code enforced.
                if ((string)$data->rpltype === 'credit_transfer') {
                    $hassource = !empty($data->usitranscriptverified);
                    if (
                        !$hassource && $recordid > 0
                            && function_exists('local_rtocompliance_get_rpl_evidence_files')
                    ) {
                        $hassource = count(
                            local_rtocompliance_get_rpl_evidence_files($recordid, 'ct_sourcecert')
                        ) > 0;
                    }
                    $hasqualcode = trim((string)($data->sourcequalcode ?? '')) !== '';
                    if (!$hassource || !$hasqualcode) {
                        \core\notification::add(
                            get_string('rpl_e_ed_ctgate', 'local_rtocompliance'),
                            \core\output\notification::NOTIFY_WARNING
                        );
                        return;
                    }
                }
                // OUTCOME-DATE (v6.3.30): the register row is dated from the assessor's decision
                // date when one is recorded, not from the moment the form was saved. Back-entering
                // a credit transfer decided in a previous collection period used to stamp it with
                // "now", moving the activity into the wrong AVETMISS collection year.
                $decisiondate = (int)($data->decisiondate ?? 0);

                $posted = local_rtocompliance_apply_rpl_outcome(
                    (int)$data->studentid,
                    (string)$data->unitcode,
                    (string)$data->unitname,
                    (string)$data->qualcode,
                    (string)$data->qualname,
                    (string)$data->rpltype,
                    $decisiondate
                );

                // POSTED-CONFIRMATION (v6.3.30): say plainly that the competency reached the
                // results register, and name the outcome. Silence used to be the only signal —
                // an approved decision that posted nothing looked identical to one that worked.
                if ($posted) {
                    $isct = ((string)$data->rpltype === 'credit_transfer');
                    \core\notification::add(
                        get_string(
                            $isct ? 'rpl_e_ed_posted_ct' : 'rpl_e_ed_posted_rpl',
                            'local_rtocompliance',
                            s(strtoupper(trim((string)$data->unitcode)))
                        ),
                        \core\output\notification::NOTIFY_SUCCESS
                    );
                } else {
                    \core\notification::add(
                        get_string('rpl_e_ed_postfail', 'local_rtocompliance', s((string)$data->unitcode)),
                        \core\output\notification::NOTIFY_ERROR
                    );
                }
            } else if (
                in_array($data->decision, ['approved', 'partially_approved'], true)
                    && !empty($data->studentid) && trim((string)$data->unitcode) === ''
            ) {
                // BLANK-UNIT-SILENT-NOOP (v6.3.30): an approved record with no unit code used to
                // save with a green "Approved" badge and post nothing at all, with no message.
                \core\notification::add(
                    get_string('rpl_e_ed_nounit', 'local_rtocompliance'),
                    \core\output\notification::NOTIFY_WARNING
                );
            }
        };
        if ($id && $record) {
            // RPL-CT-RETRACT (v5.9.416): if this record was previously approved (so its
            // competency was posted to the results register) and is now being changed to
            // a non-approved decision, retract that posted outcome so a reversed decision
            // can't leave a competent unit over-reporting into completion/certs/NAT.
            $wasapproved = in_array($record->decision, ['approved', 'partially_approved'], true);
            $nowapproved = in_array($data->decision, ['approved', 'partially_approved'], true);
            // ORPHANED-CREDIT-ON-EDIT (v6.3.30): retracting only on approved -> not-approved left
            // credit stranded whenever an APPROVED record was re-pointed at a different unit or a
            // different student (a typo correction, or the wrong student picked). The old outcome
            // stayed in the register with no record behind it while a second one was posted for
            // the new unit — the same audit gap the v6.3.26 delete fix closed, left open here.
            // Retract the PREVIOUS (student, unit) whenever the record stops being approved OR
            // stops pointing at that pair.
            $identitymoved = $wasapproved && $nowapproved
                && ((int)$record->studentid !== (int)$data->studentid
                    || strtoupper(trim((string)$record->unitcode))
                       !== strtoupper(trim((string)$data->unitcode)));
            if (
                $wasapproved && (!$nowapproved || $identitymoved)
                    && !empty($record->studentid) && trim((string)$record->unitcode) !== ''
            ) {
                local_rtocompliance_retract_rpl_outcome((int)$record->studentid, (string)$record->unitcode);
                if ($identitymoved) {
                    \core\notification::add(
                        get_string(
                            'rpl_e_ed_withdrawn',
                            'local_rtocompliance',
                            s(strtoupper(trim((string)$record->unitcode)))
                        ),
                        \core\output\notification::NOTIFY_INFO
                    );
                }
            }
            $data->id = $id;
            $DB->update_record('local_rtocompliance_rpl', $data);
            local_rtocompliance_log_action('update', 'rpl', $id, ['student' => $data->studentname, 'decision' => $data->decision]);
            // RPL-CT-EVIDENCE-UPLOAD (v5.9.410): store any newly-uploaded evidence /
            // source-certificate files against this record id.
            $upev = local_rtocompliance_save_rpl_evidence_files($id, 'rpl_evidence', 'rpl_evidence');
            $upct = local_rtocompliance_save_rpl_evidence_files($id, 'ct_sourcecert', 'ct_sourcecert');
            $postoutcome((int)$id);
            $upmsg = ($upev + $upct) > 0
                ? get_string('rpl_e_ed_updated_files', 'local_rtocompliance', $upev + $upct)
                : get_string('rpl_e_ed_updated', 'local_rtocompliance');
            redirect(new moodle_url('/local/rtocompliance/rpl.php', ['tab' => $tab]), $upmsg, null, \core\output\notification::NOTIFY_SUCCESS);
        } else {
            $data->timecreated = time();
            $newid = $DB->insert_record('local_rtocompliance_rpl', $data);
            local_rtocompliance_log_action('create', 'rpl', $newid, ['student' => $data->studentname, 'type' => $data->rpltype]);
            // RPL-CT-EVIDENCE-UPLOAD (v5.9.410): store uploads against the new record id.
            $upev = local_rtocompliance_save_rpl_evidence_files((int) $newid, 'rpl_evidence', 'rpl_evidence');
            $upct = local_rtocompliance_save_rpl_evidence_files((int) $newid, 'ct_sourcecert', 'ct_sourcecert');
            $postoutcome((int) $newid);
            $upmsg = ($upev + $upct) > 0
                ? get_string('rpl_e_ed_saved_files', 'local_rtocompliance', $upev + $upct)
                : get_string('rpl_e_ed_saved', 'local_rtocompliance');
            redirect(new moodle_url('/local/rtocompliance/rpl.php', ['tab' => $tab]), $upmsg, null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
}

if ($action === 'delete' && $id && confirm_sesskey()) {
    if ($dbman->table_exists('local_rtocompliance_rpl')) {
        // RPL-DELETE-RETRACT (v6.3.26): deleting an APPROVED record must also retract the
        // competency it granted. Reversing a decision on the edit path has retracted the
        // posted outcome since v5.9.416, but deletion did not — so removing an approved RPL
        // or Credit Transfer record left outcome 51 / 60 sitting in the results register
        // with nothing behind it. The student stayed competent in completions, certificates
        // and the AVETMISS NAT export, while the assessor decision, evidence and rationale
        // that justified it were gone. An audit would find granted competency with no
        // supporting record. Retract first, then delete.
        if (
            $record
                && in_array($record->decision, ['approved', 'partially_approved'], true)
                && !empty($record->studentid)
                && trim((string)$record->unitcode) !== ''
        ) {
            local_rtocompliance_retract_rpl_outcome((int)$record->studentid, (string)$record->unitcode);
        }
        // RPL-CT-EVIDENCE-UPLOAD (v5.9.410): clean up the record's uploaded files too.
        try {
            $fs = get_file_storage();
            $ctxid = context_system::instance()->id;
            $fs->delete_area_files($ctxid, 'local_rtocompliance', 'rpl_evidence', $id);
            $fs->delete_area_files($ctxid, 'local_rtocompliance', 'ct_sourcecert', $id);
        } catch (\Throwable $e) {
            debugging('RPL file cleanup on delete failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        $DB->delete_records('local_rtocompliance_rpl', ['id' => $id]);
        local_rtocompliance_log_action('delete', 'rpl', $id, []);
        redirect(new moodle_url('/local/rtocompliance/rpl.php'), get_string('rpl_e_ed_deleted', 'local_rtocompliance'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

// RPL-CT-EVIDENCE-UPLOAD (v5.9.410): delete a single uploaded evidence file.
if ($action === 'delfile' && $id && confirm_sesskey()) {
    $delarea = optional_param('filearea', '', PARAM_ALPHANUMEXT);
    $delname = optional_param('filename', '', PARAM_FILE);
    if (in_array($delarea, ['rpl_evidence', 'ct_sourcecert'], true) && $delname !== '') {
        local_rtocompliance_delete_rpl_evidence_file($id, $delarea, $delname);
        local_rtocompliance_log_action('update', 'rpl', $id, ['deleted_file' => $delname]);
    }
    redirect(
        new moodle_url('/local/rtocompliance/rpl_edit.php', ['id' => $id, 'tab' => $tab]),
        get_string('rpl_e_ed_fileremoved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}


$PAGE->add_body_class("path-local-rtocompliance");
$PAGE->requires->js_call_amd('local_rtocompliance/ai_suggest', 'init');

$str = function (string $key, $a = null): string {
    return get_string('rpl_e_ed_' . $key, 'local_rtocompliance', $a);
};

/**
 * Turn a value => label list into template select options.
 *
 * @param array $options Option labels keyed by value.
 * @param mixed $selected Selected value (compared as strings, like html_writer::select()).
 * @return array Options: value, label, selected.
 */
function local_rtocompliance_rpl_edit_options(array $options, $selected): array {
    $out = [];
    foreach ($options as $value => $label) {
        $out[] = ['value' => $value, 'label' => $label, 'selected' => (string)$value === (string)$selected];
    }
    return $out;
}

// Use local_aiconfig (Central Config plugin) if installed — same priority chain as external.php.
$rtocaicfglib = $CFG->dirroot . '/local/aiconfig/lib.php';
if (file_exists($rtocaicfglib)) {
    require_once($rtocaicfglib);
}
$rtocapikey = function_exists('local_aiconfig_get_apikey')
    ? (local_aiconfig_get_apikey('local_rtocompliance') ?: get_config('local_rtocompliance', 'apikey') ?: '')
    : (get_config('local_rtocompliance', 'apikey') ?: '');
$rtocapibase = rtrim(get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com', '/');
$aiconfig = html_writer::tag(
    'div',
    '',
    \local_rtocompliance\byok::page_attributes() + [
        'id'            => 'rtoc-ai-config',
        'data-api-base' => $rtocapibase,
        'class'         => 'rpl-e-hidden',
        'aria-hidden'   => 'true',
    ]
);

$formdata = $record ?: new stdClass();

// RPL-CT-EVIDENCE-UPLOAD (v5.9.410): context for an evidence upload block — the
// instructions, any files already uploaded (with download + remove links), and a
// multi-file input. Files can only be attached once the record exists (they are
// stored against the saved record id), so on a brand-new record we show a hint to
// save first.
$evidenceupload = function (string $filearea, string $inputname, string $prefix) use ($id, $str) {
    $files = [];
    if ($id) {
        foreach (local_rtocompliance_get_rpl_evidence_files($id, $filearea) as $ef) {
            $delurl = new moodle_url(
                '/local/rtocompliance/rpl_edit.php',
                [
                    'id' => $id, 'action' => 'delfile', 'filearea' => $filearea,
                    'filename' => $ef['filename'], 'sesskey' => sesskey(),
                ]
            );
            $files[] = [
                'url' => (string)$ef['url'],
                'label' => $ef['size'] > 0
                    ? $str('file_kb', (object)['name' => $ef['filename'], 'kb' => ceil($ef['size'] / 1024)])
                    : $ef['filename'],
                'delurl' => $delurl->out(false),
            ];
        }
    }
    return [
        'heading' => $str($prefix . '_head'),
        'instructions' => $str($prefix . '_instr'),
        'emptyhint' => $str($prefix . '_hint'),
        'hasid' => (bool)$id,
        'hasfiles' => !empty($files),
        'files' => $files,
        'inputname' => $inputname,
    ];
};

$currenttype = $record->rpltype ?? ($tab === 'credit' ? 'credit_transfer' : 'rpl');
$typeoptions = ['rpl' => $str('type_rpl'), 'credit_transfer' => $str('type_ct')];

// Version 5.9.381: link the record to a real student so an APPROVED decision writes the
// RPL (51) / Credit Transfer (60) outcome into the results register automatically.
// RPL-STUDENT-SEARCH (v6.3.23): this selector used to SELECT the whole student table
// ordered by surname and capped at 2,000 rows. On a register larger than that, every
// student after the alphabetical cutoff was silently unselectable — reported as
// "only surnames A-G appear". The cap is gone and the search now runs in the database
// via local_rtocompliance_search_students(), so the page ships only the student who is
// already selected: the browser never receives the whole register or the whole USI list.
$studentopts = ['' => get_string('rpl_student_none', 'local_rtocompliance')];
$selectedsid = (int) ($formdata->studentid ?? 0);
if ($selectedsid > 0) {
    // Load the current selection explicitly so an existing record still shows its student.
    $selrec = $DB->get_record_sql(
        "SELECT s.id, u.firstname, u.lastname, s.usi
           FROM {local_rtocompliance_students} s
           JOIN {user} u ON u.id = s.userid
          WHERE s.id = :sid AND u.deleted = 0",
        ['sid' => $selectedsid]
    );
    if ($selrec) {
        $selname = trim($selrec->firstname . ' ' . $selrec->lastname);
        $studentopts[$selrec->id] = $selrec->usi
            ? $str('student_usi', (object)['name' => $selname, 'usi' => $selrec->usi])
            : $selname;
    }
}
// The option value stays local_rtocompliance_students.id — the save path and the
// results-posting path both key on the local student record, not the Moodle user id.
$PAGE->requires->js_call_amd(
    'core/form-autocomplete',
    'enhance',
    [
        '#studentid',
        false,
        'local_rtocompliance/rpl_student_selector',
        get_string('rpl_student_search', 'local_rtocompliance'),
        false,
        true,
        get_string('rpl_student_none', 'local_rtocompliance'),
    ]
);

$equivoptions = [
    ''               => $str('eq_none'),
    'equivalent'     => $str('eq_equivalent'),
    'not_equivalent' => $str('eq_not_equivalent'),
    'not_applicable' => $str('eq_not_applicable'),
];

// RPL-P2 (v5.9.421): assessor selector drawn from the registered trainer workforce, so
// an RPL/CT decision is tied to a person whose TAE competence/currency the RTO holds
// evidence for (Standard 1.5). Falls back to the free-text name for an assessor not yet
// registered as a trainer. A current-TAE advisory is shown for the selected trainer.
$assessoroptions = ['' => $str('assessor_none')];
$trainertae = [];   // userid => [hasTae, current]
try {
    if ($DB->get_manager()->table_exists('local_rtocompliance_trainers')) {
        $trainers = $DB->get_records_sql(
            "SELECT t.userid, u.firstname, u.lastname, t.taecredential, t.taeexpirydate
               FROM {local_rtocompliance_trainers} t
               JOIN {user} u ON u.id = t.userid
              WHERE u.deleted = 0
           ORDER BY u.lastname, u.firstname"
        );
        foreach ($trainers as $t) {
            $nm = trim($t->firstname . ' ' . $t->lastname);
            $assessoroptions[$t->userid] = $t->taecredential
                ? $str('trainer_cred', (object)['name' => $nm, 'cred' => $t->taecredential])
                : $nm;
            $hastae  = trim((string) $t->taecredential) !== '';
            $current = $hastae && (empty($t->taeexpirydate) || $t->taeexpirydate >= time());
            $trainertae[(int) $t->userid] = ['name' => $nm, 'hastae' => $hastae, 'current' => $current];
        }
    }
} catch (\Throwable $e) {
    debugging('RPL assessor list failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
}
$selassessor = (int) ($formdata->assessoruserid ?? 0);
$taenote = null;
if ($selassessor && isset($trainertae[$selassessor])) {
    $ti = $trainertae[$selassessor];
    if (!$ti['hastae']) {
        $taenote = ['ok' => false, 'text' => $str('tae_none')];
    } else if (!$ti['current']) {
        $taenote = ['ok' => false, 'text' => $str('tae_expired')];
    } else {
        $taenote = ['ok' => true, 'text' => $str('tae_ok')];
    }
}

// RPL-P1 (v5.9.424): evidence-to-criteria matrix. Maps each evidence item to the unit
// assessment requirement it satisfies and the assessor's judgement — the core of a valid,
// sufficient, current & authentic RPL determination (Standard 1.2 principles of assessment
// / rules of evidence). Stored as JSON in the hidden field; rendered as a repeating table.
$matrixrows = [];
if (!empty($formdata->evidencematrix)) {
    $dec = json_decode($formdata->evidencematrix, true);
    if (is_array($dec)) {
        $matrixrows = $dec;
    }
}
$judgeoptions = [];
$judgekeys = ['' => 'none', 'satisfactory' => 'satisfactory', 'not_satisfactory' => 'not_satisfactory',
    'further_evidence' => 'further_evidence'];
foreach ($judgekeys as $value => $key) {
    $judgeoptions[] = [(string)$value, $str('j_' . $key)];
}

$decisionoptions = [];
foreach (['pending', 'approved', 'partially_approved', 'not_approved'] as $d) {
    $decisionoptions[$d] = $str('d_' . $d);
}
$occmethods = [
    ''          => $str('meth_none'),
    'email'     => $str('meth_email'),
    'letter'    => $str('meth_letter'),
    'interview' => $str('meth_interview'),
    'portal'    => $str('meth_portal'),
    'phone'     => get_string('phone'),
];

$backurl = (new moodle_url('/local/rtocompliance/rpl.php', ['tab' => $tab]))->out(false);
$context = [
    'heading' => $str($id ? 'title_edit' : 'title_add'),
    'backurl' => $backurl,
    'action' => $PAGE->url->out_omit_querystring(),
    'sesskey' => sesskey(),
    'id' => $id,
    'tab' => $tab,
    'typeoptions' => local_rtocompliance_rpl_edit_options($typeoptions, $currenttype),
    'studentoptions' => local_rtocompliance_rpl_edit_options($studentopts, $formdata->studentid ?? ''),
    'studentname' => $formdata->studentname ?? '',
    'unitcode' => $formdata->unitcode ?? '',
    'unitname' => $formdata->unitname ?? '',
    'qualcode' => $formdata->qualcode ?? '',
    'qualname' => $formdata->qualname ?? '',
    'supersededunitcode' => $formdata->supersededunitcode ?? '',
    'equivoptions' => local_rtocompliance_rpl_edit_options($equivoptions, $formdata->unitequivalence ?? ''),
    'sourcequalcode' => $formdata->sourcequalcode ?? '',
    'sourcertoid' => $formdata->sourcertoid ?? '',
    'usiverified' => !empty($formdata->usitranscriptverified),
    // RPL-CT-EVIDENCE-UPLOAD (v5.9.410): upload the issuing RTO's certificate / transcript.
    'ctupload' => $evidenceupload('ct_sourcecert', 'ct_sourcecert', 'ct'),
    'assessoroptions' => local_rtocompliance_rpl_edit_options($assessoroptions, (int) ($formdata->assessoruserid ?? 0)),
    'taenote' => $taenote,
    'assessorname' => $formdata->assessorname ?? '',
    'evidencedescription' => $formdata->evidencedescription ?? '',
    'evidencematrix' => $formdata->evidencematrix ?? '',
    // Seed data for the matrix editor (JSON in a data attribute).
    'matrixseed' => json_encode(array_values(array_filter($matrixrows, 'is_array'))),
    'judgeoptions' => json_encode($judgeoptions),
    // RPL-CT-EVIDENCE-UPLOAD (v5.9.410): real RPL evidence file upload.
    'rplupload' => $evidenceupload('rpl_evidence', 'rpl_evidence', 'ev'),
    'evidencefiles' => $formdata->evidencefiles ?? '',
    'decisionoptions' => local_rtocompliance_rpl_edit_options($decisionoptions, $formdata->decision ?? 'pending'),
    'decisiondate' => !empty($formdata->decisiondate) ? date('Y-m-d', $formdata->decisiondate) : '',
    'decisionreason' => $formdata->decisionreason ?? '',
    'outcomecommunicated' => !empty($formdata->outcomecommunicated),
    'occdate' => !empty($formdata->outcomecommunicateddate) ? date('Y-m-d', $formdata->outcomecommunicateddate) : '',
    'methodoptions' => local_rtocompliance_rpl_edit_options($occmethods, $formdata->outcomecommunicatedmethod ?? ''),
    'submitlabel' => $str($id ? 'update' : 'save'),
    'deleteurl' => $id
        ? (new moodle_url('/local/rtocompliance/rpl_edit.php', ['id' => $id, 'action' => 'delete', 'sesskey' => sesskey()]))->out(false)
        : '',
];

echo $OUTPUT->header();
echo $aiconfig;
echo local_rtocompliance_render_nav_header(get_string('rpl_credit', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/rpl_edit', $context);
echo $OUTPUT->footer();
