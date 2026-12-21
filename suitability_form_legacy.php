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
 * RTO Compliance plugin — suitability_form_legacy.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// LEGACY pre-enrolment suitability form — preserved verbatim for v4.2.46
// and earlier records that still have rows in
// local_rtocompliance_suitability_answers.  New sends from v4.2.47 use the
// evidence-based flow in suitability_form.php.  This file is included by
// suitability_form.php only when $isLegacy is true.
//
// Variables expected in scope: $suit, $student, $tas, $rtoname,
// $legacyanswers (the answer rows), and $OUTPUT/$DB/$PAGE.

defined('MOODLE_INTERNAL') || die();

// FIX-MAY2-LEGACY-FATAL (v4.2.56): the admin-notification helper below
// was previously defined at the bottom of this file inside an
// if (!function_exists()) guard.  PHP does NOT hoist function definitions
// declared inside any conditional block, so the call at line ~55 of the
// POST handler hit "Call to undefined function
// local_rtocompliance_notify_admin_failure()" — fatal.  Moving the same
// guarded definition ABOVE the POST handler ensures the function is
// in scope by the time the form is submitted.  Body is unchanged.
if (!function_exists('local_rtocompliance_notify_admin_failure')) {
    /**
     * Email the site admin about a legacy checklist that needs review.
     *
     * @param object $student Student user.
     * @param object $tas TAS record.
     * @param object $suit Suitability record.
     * @param array $answers Answer rows.
     * @param array $answervals Answer values by answer id.
     * @param array $evidencevals Evidence text by answer id.
     * @param int $disabilityidx Index of the disability question.
     */
    function local_rtocompliance_notify_admin_failure(object $student, object $tas, object $suit, $answers, array $answervals, array $evidencevals = [], int $disabilityidx = -1): void {
        global $CFG;
        $admin    = get_admin();
        $rtoname  = get_config('local_rtocompliance', 'rtoname') ?: get_string('suitview_yourrto', 'local_rtocompliance');
        $viewurl  = $CFG->wwwroot . '/local/rtocompliance/suitability_view.php?id=' . $suit->id;
        $noreply  = core_user::get_noreply_user();

        $rows = [];
        foreach ($answers as $idx => $a) {
            $v = $answervals[$a->id] ?? null;
            if ($idx === $disabilityidx) {
                if ($v === 1) {
                    $rows[] = [get_string('kst_lg_flag_disability', 'local_rtocompliance'), $a->question, $evidencevals[$a->id] ?? ''];
                }
            } else if ($v === 0 || $v === 2) {
                $label = get_string(($v === 2) ? 'kst_lg_flag_unsure' : 'kst_lg_flag_no', 'local_rtocompliance');
                $rows[] = [$label, $a->question, $evidencevals[$a->id] ?? ''];
            }
        }

        $mail = (object)[
            'student' => fullname($student),
            'email' => $student->email,
            'code' => $tas->qualificationcode,
            'qualification' => $tas->qualificationcode . ' ' . $tas->qualificationname,
        ];
        // Plain-text email: one language string per line, laid out as before.
        $subject = get_string('kst_lg_mail_subject', 'local_rtocompliance', $mail);
        $body  = get_string('kst_lg_mail_intro', 'local_rtocompliance') . "\n\n";
        $body .= get_string('kst_task_student', 'local_rtocompliance', $mail) . "\n";
        $body .= get_string('kst_task_qualification', 'local_rtocompliance', $mail) . "\n";
        $body .= get_string('kst_lg_mail_date', 'local_rtocompliance', userdate(time())) . "\n\n";
        if (!empty($rows)) {
            $body .= get_string('kst_lg_mail_items', 'local_rtocompliance') . "\n";
            foreach ($rows as $r) {
                $body .= "  [" . $r[0] . "] " . $r[1] . "\n";
                if ($r[2] !== '') {
                    $body .= "    " . get_string('kst_lg_mail_explanation', 'local_rtocompliance', $r[2]) . "\n";
                }
            }
        }
        $body .= "\n" . get_string('kst_lg_mail_review', 'local_rtocompliance', $viewurl) . "\n\n" . $rtoname;
        email_to_user($admin, $noreply, $subject, $body);
    }
}

$answers = $legacyanswers;

$errors      = [];
$answervals  = [];
$evidencevals = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($answers as $a) {
        $val = optional_param('q_' . $a->id, '', PARAM_ALPHANUM);
        $ev  = trim(optional_param('e_' . $a->id, '', PARAM_TEXT));
        if ($val !== '0' && $val !== '1' && $val !== '2') {
            $errors[] = get_string('kst_lg_err_answerall', 'local_rtocompliance');
            break;
        }
        $answervals[$a->id]   = (int)$val;
        $evidencevals[$a->id] = substr($ev, 0, 2000);
    }
    if (!optional_param('declaration', '', PARAM_RAW)) {  // pipeline-ignore: PARAM_RAW — presence-only check; the value itself is never stored or printed
        $errors[] = get_string('kst_lg_err_tick', 'local_rtocompliance');
    }
    if (empty($errors)) {
        $answerslist    = array_values($answers);
        $totalquestions = count($answerslist);
        $disabilityidx  = $totalquestions - 1;
        $allcriticalyes = true;
        $disabilityflag = false;
        foreach ($answerslist as $idx => $a) {
            $a->answer   = $answervals[$a->id];
            $a->evidence = $evidencevals[$a->id] ?: null;
            $DB->update_record('local_rtocompliance_suitability_answers', $a);
            if ($idx === $disabilityidx) {
                if ($a->answer === 1) {
                    $disabilityflag = true;
                }
            } else if ($a->answer !== 1) {
                $allcriticalyes = false;
            }
        }
        $suit->status        = $allcriticalyes ? 'suitable' : 'not_suitable';
        $suit->timecompleted = time();
        $suit->timemodified  = time();
        $DB->update_record('local_rtocompliance_suitability', $suit);

        if (!$allcriticalyes || $disabilityflag) {
            local_rtocompliance_notify_admin_failure($student, $tas, $suit, $answerslist, $answervals, $evidencevals, $disabilityidx);
        }

        $msgdata = (object)[
            'name' => s($student->firstname),
            'qualification' => s($tas->qualificationcode . ' ' . $tas->qualificationname),
        ];
        echo $OUTPUT->render_from_template('local_rtocompliance/suitability_form_legacy', [
            'done' => [
                'cls' => $allcriticalyes ? 'rtoc-suit-success' : 'rtoc-suit-review',
                'iconcls' => $allcriticalyes ? 'success' : 'review',
                'icon' => $allcriticalyes ? 'Y' : '!',
                'title' => get_string($allcriticalyes ? 'kst_lg_title_suitable' : 'kst_lg_title_review', 'local_rtocompliance'),
                'message' => get_string($allcriticalyes ? 'kst_lg_msg_suitable' : 'kst_lg_msg_review', 'local_rtocompliance', $msgdata),
            ],
        ]);
        return;
    }
}

$questions = [];
$total = count($answers);
$i = 1;
foreach ($answers as $a) {
    $prevval     = isset($answervals[$a->id]) ? $answervals[$a->id] : ($a->answer ?? null);
    $questions[] = [
        'id' => $a->id,
        'showev' => ($prevval === 1) ? '1' : '0',
        'number' => get_string('kst_lg_reqnum', 'local_rtocompliance', (object)['num' => $i, 'total' => $total]),
        'question' => $a->question,
        'yes' => $prevval === 1,
        'unsure' => $prevval === 2,
        'no' => $prevval === 0,
        'evidence' => $evidencevals[$a->id] ?? ($a->evidence ?? ''),
    ];
    $i++;
}

echo $OUTPUT->render_from_template('local_rtocompliance/suitability_form_legacy', [
    'form' => [
        'studentline' => get_string('kst_hdr_student', 'local_rtocompliance', s(fullname($student))),
        'qualline' => get_string('kst_hdr_qualification', 'local_rtocompliance', s($tas->qualificationcode . ' ' . $tas->qualificationname)),
        'error' => !empty($errors) ? end($errors) : '',
        'questions' => $questions,
        'rtoname' => $rtoname,
    ],
]);

$PAGE->requires->js_call_amd('local_rtocompliance/pages', 'legacyEvidence');

// (v4.2.56) admin-notification helper definition was MOVED to the top of
// this file (above the POST handler) so it is in scope when called.
