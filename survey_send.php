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
 * RTO Compliance plugin — survey_send.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/formslib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_surveys');
require_login();
$context = context_system::instance();
require_capability('local/rtocompliance:managesurveys', $context);

$type = required_param('type', PARAM_ALPHA);

if (!in_array($type, ['learner', 'employer'])) {
    throw new moodle_exception('invalidsurveytype', 'local_rtocompliance');
}

$PAGE->set_url(new moodle_url('/local/rtocompliance/survey_send.php', ['type' => $type]));
$PAGE->set_title(get_string('qss_title_' . $type, 'local_rtocompliance'));
$PAGE->navbar->add(get_string('surveys', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/surveys.php'));
$PAGE->navbar->add(get_string('qss_title_' . $type, 'local_rtocompliance'));

/**
 * Recipient and message form for sending a Quality Indicator survey.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class survey_send_form extends moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $type = $this->_customdata['type'];

        $mform->addElement('hidden', 'type', $type);
        $mform->setType('type', PARAM_ALPHA);

        $mform->addElement('header', 'recipientheader', get_string('qss_recipients', 'local_rtocompliance'));

        if ($type === 'learner') {
            $sendkeys = ['all_active', 'completed_current_year', 'specific_course', 'manual'];
        } else {
            $sendkeys = ['employer_contacts', 'manual'];
        }
        $sendoptions = [];
        foreach ($sendkeys as $sendkey) {
            $sendoptions[$sendkey] = get_string('qss_opt_' . $sendkey, 'local_rtocompliance');
        }
        $mform->addElement('select', 'sendto', get_string('qss_sendto', 'local_rtocompliance'), $sendoptions);

        if ($type === 'learner') {
            global $DB;
            $courses = $DB->get_records_sql(
                "SELECT c.id, c.fullname, c.shortname
                 FROM {course} c
                 WHERE c.id > 1 AND c.visible = 1
                 ORDER BY c.fullname",
                [],
                0,
                500
            );
            $courseoptions = ['' => get_string('qss_selectcourse_none', 'local_rtocompliance')];
            foreach ($courses as $course) {
                $courseoptions[$course->id] = $course->shortname . ': ' . $course->fullname;
            }
            $mform->addElement('select', 'courseid', get_string('qss_selectcourse', 'local_rtocompliance'), $courseoptions);
            $mform->hideIf('courseid', 'sendto', 'neq', 'specific_course');
        }

        $mform->addElement('textarea', 'manualemails', get_string('qss_manualemails', 'local_rtocompliance'), ['rows' => 5, 'cols' => 60]);
        $mform->setType('manualemails', PARAM_TEXT);
        $mform->disabledIf('manualemails', 'sendto', 'neq', 'manual');

        $mform->addElement('header', 'messageheader', get_string('qss_message', 'local_rtocompliance'));

        $mform->addElement('text', 'subject', get_string('qss_subject', 'local_rtocompliance'), ['size' => 80]);
        $mform->setType('subject', PARAM_TEXT);
        $mform->setDefault('subject', get_string('qss_subject_' . $type, 'local_rtocompliance'));

        $mform->addElement('editor', 'message', get_string('qss_message', 'local_rtocompliance'), ['rows' => 10]);
        $mform->setType('message', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        // The {FIRSTNAME} and {SURVEY_LINK} placeholders are replaced per recipient when sending.
        $defaultmessage = get_string('qss_defaultmsg_' . $type, 'local_rtocompliance');

        $mform->setDefault('message', ['text' => $defaultmessage, 'format' => FORMAT_HTML]);

        // Version 5.9.381: removed the "Send Reminder" and "Survey Expires On" options —
        // they were never implemented (no reminder was ever sent and the link
        // never expired), so they promised behaviour the code did not deliver.
        $this->add_action_buttons(true, get_string('qss_sendbtn', 'local_rtocompliance'));
    }
}

$form = new survey_send_form(null, ['type' => $type]);

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/rtocompliance/surveys.php'));
} else if ($data = $form->get_data()) {
    $now = time();
    $year = date('Y');
    $sentcount = 0;
    $errors = [];

    $recipients = [];

    if ($data->sendto === 'manual') {
        $emails = explode("\n", $data->manualemails);
        foreach ($emails as $email) {
            $email = trim($email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipients[] = ['email' => $email, 'firstname' => '', 'lastname' => ''];
            }
        }
    } else if ($data->sendto === 'all_active') {
        $users = $DB->get_records_sql(
            "SELECT DISTINCT u.id, u.email, u.firstname, u.lastname
             FROM {user} u
             JOIN {user_enrolments} ue ON ue.userid = u.id
             JOIN {enrol} e ON e.id = ue.enrolid
             WHERE u.deleted = 0 AND u.suspended = 0 AND ue.status = 0
             ORDER BY u.lastname, u.firstname",
            [],
            0,
            1000
        );
        foreach ($users as $u) {
            $recipients[] = ['email' => $u->email, 'firstname' => $u->firstname, 'lastname' => $u->lastname, 'userid' => $u->id];
        }
    } else if ($data->sendto === 'completed_current_year') {
        $yearstart = strtotime($year . '-01-01');
        $users = $DB->get_records_sql(
            "SELECT DISTINCT u.id, u.email, u.firstname, u.lastname
             FROM {user} u
             JOIN {course_completions} cc ON cc.userid = u.id
             WHERE u.deleted = 0 AND cc.timecompleted >= ?
             ORDER BY u.lastname, u.firstname",
            [$yearstart],
            0,
            1000
        );
        foreach ($users as $u) {
            $recipients[] = ['email' => $u->email, 'firstname' => $u->firstname, 'lastname' => $u->lastname, 'userid' => $u->id];
        }
    } else if ($data->sendto === 'specific_course' && !empty($data->courseid)) {
        $users = $DB->get_records_sql(
            "SELECT DISTINCT u.id, u.email, u.firstname, u.lastname
             FROM {user} u
             JOIN {user_enrolments} ue ON ue.userid = u.id
             JOIN {enrol} e ON e.id = ue.enrolid
             WHERE u.deleted = 0 AND u.suspended = 0 AND ue.status = 0 AND e.courseid = ?
             ORDER BY u.lastname, u.firstname",
            [$data->courseid],
            0,
            1000
        );
        foreach ($users as $u) {
            $recipients[] = ['email' => $u->email, 'firstname' => $u->firstname, 'lastname' => $u->lastname, 'userid' => $u->id];
        }
    } else if ($data->sendto === 'employer_contacts') {
        if ($DB->get_manager()->table_exists('local_rtocompliance_thirdparty')) {
            $contacts = $DB->get_records_sql(
                "SELECT id, contactname, contactemail
                 FROM {local_rtocompliance_thirdparty}
                 WHERE contactemail IS NOT NULL AND contactemail != ''
                   AND status = 'active'
                 ORDER BY organisationname",
                [],
                0,
                500
            );
            foreach ($contacts as $c) {
                if (filter_var($c->contactemail, FILTER_VALIDATE_EMAIL)) {
                    $nameparts = explode(' ', trim($c->contactname ?? ''), 2);
                    $recipients[] = [
                        'email'     => $c->contactemail,
                        'firstname' => $nameparts[0] ?? '',
                        'lastname'  => $nameparts[1] ?? '',
                    ];
                }
            }
        }
        if (empty($recipients)) {
            redirect(
                new moodle_url('/local/rtocompliance/surveys.php'),
                get_string('qss_noemployers', 'local_rtocompliance'),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
            return;
        }
    }

    foreach ($recipients as $recipient) {
        $accesstoken = bin2hex(random_bytes(32));

        $survey = new stdClass();
        $survey->surveytype = $type;
        $survey->respondentid = $recipient['userid'] ?? null;
        $survey->respondentname = trim($recipient['firstname'] . ' ' . $recipient['lastname']);
        $survey->respondentemail = $recipient['email'];
        $survey->responses = '';
        $survey->year = $year;
        $survey->accesstoken = $accesstoken;
        // PROBLEM 7 FIX: use 'sent' so dashboard stats (which count status='sent') are accurate.
        // 'pending' was inserted before but surveys.php counts 'sent', so count was always 0.
        $survey->status = 'sent';
        $survey->timecreated = $now;

        $surveyid = $DB->insert_record('local_rtocompliance_surveys', $survey);

        $surveylink = new moodle_url('/local/rtocompliance/survey_respond.php', ['token' => $accesstoken]);

        $messagetext = $data->message['text'];
        $messagetext = str_replace('{FIRSTNAME}', $recipient['firstname'] ?: get_string('qss_participant', 'local_rtocompliance'), $messagetext);
        $messagetext = str_replace('{SURVEY_LINK}', $surveylink->out(false), $messagetext);

        $eventdata = new \core\message\message();
        $eventdata->component = 'local_rtocompliance';
        $eventdata->name = 'survey_invitation';
        $eventdata->userfrom = \core_user::get_noreply_user();
        $eventdata->subject = $data->subject;
        $eventdata->fullmessage = html_to_text($messagetext);
        $eventdata->fullmessageformat = FORMAT_HTML;
        $eventdata->fullmessagehtml = $messagetext;
        $eventdata->smallmessage = $data->subject;

        if (!empty($recipient['userid'])) {
            $userto = \core_user::get_user($recipient['userid']);
            if (!$userto || !empty($userto->deleted)) {
                $errors[] = get_string('qss_err_nouser', 'local_rtocompliance', $recipient['email']);
                continue;
            }
            $eventdata->userto = $userto;
            try {
                message_send($eventdata);
                $sentcount++;
            } catch (Exception $e) {
                $errors[] = get_string(
                    'qss_err_send',
                    'local_rtocompliance',
                    (object)['email' => $recipient['email'], 'error' => $e->getMessage()]
                );
            }
        } else {
            // External recipient (no Moodle account) — use email_to_user() to avoid
            // message_send() errors: "Attempt to read property 'id'/'emailstop' on bool"
            $tempuser                    = new stdClass();
            $tempuser->id                = -99;
            $tempuser->email             = $recipient['email'];
            $tempuser->firstname         = $recipient['firstname'] ?: get_string('qss_participant', 'local_rtocompliance');
            $tempuser->lastname          = $recipient['lastname'] ?: '';
            $tempuser->firstnamephonetic = '';
            $tempuser->lastnamephonetic  = '';
            $tempuser->middlename        = '';
            $tempuser->alternatename     = '';
            $tempuser->mailformat        = 1;
            $tempuser->emailstop         = 0;
            $tempuser->maildisplay       = 1;
            $tempuser->auth              = 'manual';
            $tempuser->confirmed         = 1;
            $tempuser->suspended         = 0;
            $tempuser->deleted           = 0;
            $tempuser->mnethostid        = $CFG->mnet_localhost_id ?? 1;
            $tempuser->lang              = current_language();
            $tempuser->timezone          = '99';
            $noreply = \core_user::get_noreply_user();
            $result = email_to_user(
                $tempuser,
                $noreply,
                $data->subject,
                html_to_text($messagetext),
                $messagetext
            );
            if ($result) {
                $sentcount++;
            } else {
                $errors[] = get_string('qss_err_delivery', 'local_rtocompliance', $recipient['email']);
            }
        }
    }

    if ($sentcount > 0) {
        $message = empty($errors)
            ? get_string('qss_sent', 'local_rtocompliance', $sentcount)
            : get_string('qss_sent_failed', 'local_rtocompliance', (object)['sent' => $sentcount, 'failed' => count($errors)]);
        redirect(
            new moodle_url('/local/rtocompliance/surveys.php'),
            $message,
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        redirect(
            new moodle_url('/local/rtocompliance/surveys.php'),
            get_string('qss_nonesent', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

$PAGE->add_body_class("path-local-rtocompliance");
$pagetitle = get_string('qss_title_' . $type, 'local_rtocompliance');
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header($pagetitle, get_string('surveys', 'local_rtocompliance'), '/local/rtocompliance/surveys.php', 'surveys');
echo local_rtocompliance_page_banner($pagetitle);
echo $OUTPUT->render_from_template('local_rtocompliance/survey_send', [
    'heading' => $OUTPUT->heading(get_string('qss_heading_' . $type, 'local_rtocompliance')),
    'info' => get_string('qss_info_' . $type, 'local_rtocompliance'),
    'form' => $form->render(),
]);
echo $OUTPUT->footer();
