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
 * RTO Compliance plugin — student_declaration_respond.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Public-facing form where a student completes their declaration (student_declaration_respond.php).
// Accessed via a unique token link emailed by student_declaration_send.php.
// Intentionally does NOT call require_login() — the token itself authenticates the request,
// matching the pattern used by survey_respond.php and suitability checklist respond pages.

// Public token-gated page — no capability check by design.
// pipeline-ignore: require_capability — the emailed one-time token IS
// the authorisation: it is looked up against local_rtocompliance_declarations below and the
// request is rejected when it does not resolve. A capability check would lock out the student
// this page exists for, who has no Moodle session here.
require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$token = required_param('token', PARAM_ALPHANUMEXT);

// Load the declaration record by token.
$dbman = $DB->get_manager();
if (!$dbman->table_exists('local_rtocompliance_declarations')) {
    throw new moodle_exception('invalidtoken', 'local_rtocompliance');
}

$declaration = $DB->get_record('local_rtocompliance_declarations', ['token' => $token]);
if (!$declaration) {
    throw new moodle_exception('invalidtoken', 'local_rtocompliance');
}

$PAGE->set_url(new moodle_url('/local/rtocompliance/student_declaration_respond.php', ['token' => $token]));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('sdecl_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('sdecl_title', 'local_rtocompliance'));
$PAGE->set_pagelayout('base');
$PAGE->add_body_class('path-local-rtocompliance');

// The fixed checklist items.
$declarationitems = [];
for ($di = 1; $di <= 7; $di++) {
    $declarationitems[] = get_string('sdecl_item_' . $di, 'local_rtocompliance');
}
$declarationfootnote = get_string('sdecl_footnote', 'local_rtocompliance');

$student = null;
if (!empty($declaration->userid)) {
    $student = $DB->get_record(
        'user',
        ['id' => $declaration->userid],
        'id,firstname,lastname,email,firstnamephonetic,lastnamephonetic,middlename,alternatename'
    );
}

$already = $declaration->status === 'completed' && $declaration->agreed;

// ── Handle form POST ───────────────────────────────────────────────────────────
$errors = [];
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$already) {
    $fullname  = trim(optional_param('fullname', '', PARAM_TEXT));
    $signature = trim(optional_param('signature', '', PARAM_TEXT));
    $agreed    = optional_param('agreed', 0, PARAM_INT);
    // All items must be checked
    $allitems = optional_param_array('items', [], PARAM_INT);

    if (empty($fullname)) {
        $errors[] = get_string('sdecl_err_name', 'local_rtocompliance');
    }
    if (empty($signature)) {
        $errors[] = get_string('sdecl_err_signature', 'local_rtocompliance');
    }
    if (!$agreed) {
        $errors[] = get_string('sdecl_err_agree', 'local_rtocompliance');
    }
    if (count($allitems) < count($declarationitems)) {
        $errors[] = get_string('sdecl_err_items', 'local_rtocompliance');
    }

    if (empty($errors)) {
        $declaration->status       = 'completed';
        $declaration->fullname     = $fullname;
        $declaration->signature    = $signature;
        $declaration->agreed       = 1;
        $declaration->timecompleted = time();
        $DB->update_record('local_rtocompliance_declarations', $declaration);
        $success = true;
    }
}

echo $OUTPUT->header();

$ctx = [
    'done' => ($success || $already),
    'donetitle' => get_string($already ? 'sdecl_already' : 'sdecl_thanks', 'local_rtocompliance'),
    'studentname' => $student ? fullname($student) : '',
    'errors' => $errors,
    'haserrors' => !empty($errors),
    'items' => array_map(function ($i, $item) {
        return ['index' => $i, 'text' => $item];
    }, array_keys($declarationitems), $declarationitems),
    'footnote' => $declarationfootnote,
    'fullname' => optional_param('fullname', '', PARAM_TEXT),
    'signature' => optional_param('signature', '', PARAM_TEXT),
    'timestamp' => userdate(time(), '%d %B %Y %H:%M'),
];
echo $OUTPUT->render_from_template('local_rtocompliance/student_declaration_respond', $ctx);
if ($ctx['done']) {
    echo $OUTPUT->footer();
    exit;
}

$PAGE->requires->js_call_amd('local_rtocompliance/widgets', 'requireAll', ['.decl-item-cb', 'submit-btn']);
echo $OUTPUT->footer();
