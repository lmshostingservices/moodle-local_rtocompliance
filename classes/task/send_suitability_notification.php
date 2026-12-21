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
 * ASYNC-EMAIL (v4.4.52): Adhoc task that delivers the admin notification email
 * for a completed Student Eligibility Checklist submission.
 *
 * Queued by suitability_form.php immediately after the student submits so the
 * page can return to the student without waiting for SMTP. Cron picks up the
 * task within its next run (typically ≤ 1 minute) and calls email_to_user()
 * for each site admin in the background.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance\task;

defined('MOODLE_INTERNAL') || die();

class send_suitability_notification extends \core\task\adhoc_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('kst_task_name', 'local_rtocompliance');
    }

    public function execute() {
        global $DB;

        $data = $this->get_custom_data();
        if (empty($data->suitabilityid)) {
            mtrace('[send_suitability_notification] Missing suitabilityid — skipping.');
            return;
        }

        $suit = $DB->get_record('local_rtocompliance_suitability', ['id' => (int)$data->suitabilityid]);
        if (!$suit) {
            mtrace('[send_suitability_notification] Suitability record ' . (int)$data->suitabilityid . ' not found — skipping.');
            return;
        }

        $student = \core_user::get_user($suit->userid);
        if (!$student || !empty($student->deleted)) {
            mtrace('[send_suitability_notification] Student user not found or deleted — skipping.');
            return;
        }

        $tas = $DB->get_record('local_rtocompliance_tas', ['id' => $suit->tasid]);
        if (!$tas) {
            mtrace('[send_suitability_notification] TAS record ' . $suit->tasid . ' not found — skipping.');
            return;
        }

        $rtonamen = get_config('local_rtocompliance', 'rtoname') ?: get_string('suitview_yourrto', 'local_rtocompliance');
        $viewurl   = (new \moodle_url('/local/rtocompliance/suitability_view.php', ['id' => $suit->id]))->out(false);

        $adminsnfy = get_admins();
        $sent = 0;
        foreach ($adminsnfy as $adm) {
            $mail = (object)[
                'rto' => $rtonamen,
                'student' => fullname($student),
                'email' => $student->email,
                'qualification' => $tas->qualificationcode . ' ' . $tas->qualificationname,
                'submitted' => userdate($suit->timecompleted ?: time()),
                'url' => $viewurl,
            ];
            $subj = get_string('kst_task_subject', 'local_rtocompliance', $mail);
            // Plain-text email: one language string per line, laid out as before.
            $body = get_string('kst_task_intro', 'local_rtocompliance', $mail) . "\n\n"
                . get_string('kst_task_student', 'local_rtocompliance', $mail) . "\n"
                . get_string('kst_task_qualification', 'local_rtocompliance', $mail) . "\n"
                . get_string('kst_task_submitted', 'local_rtocompliance', $mail) . "\n\n"
                . get_string('kst_task_review', 'local_rtocompliance', $mail) . "\n" . $viewurl;
            $result = email_to_user($adm, $student, $subj, $body);
            if ($result) {
                $sent++;
                mtrace('[send_suitability_notification] Notified admin ' . $adm->email);
            } else {
                mtrace('[send_suitability_notification] email_to_user() returned false for ' . $adm->email);
            }
        }
        mtrace('[send_suitability_notification] Done — ' . $sent . '/' . count($adminsnfy) . ' admin(s) notified.');
    }
}
