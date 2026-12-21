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

namespace local_rtocompliance\local\endpoints;

use local_rtocompliance\usi\usi_verification_service;

/**
 * Verify a student's USI with the USI Registry (used by the Students register).
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class usi_verify {
    /**
     * Run a verification.
     *
     * @param int $profileid Student profile id.
     * @param bool $confirmnamemismatch Whether staff confirmed a name mismatch.
     * @return array Result with success, html, message and, for a name mismatch, the names.
     */
    public static function run(int $profileid, bool $confirmnamemismatch): array {
        global $DB;

        $student = $DB->get_record('local_rtocompliance_students', ['id' => $profileid]);
        if (!$student) {
            return ['success' => false, 'html' => '', 'message' => get_string('usiverify_noprofile', 'local_rtocompliance')];
        }
        if (empty($student->usi)) {
            return ['success' => false, 'html' => '', 'message' => get_string('usiverify_nousi', 'local_rtocompliance')];
        }

        try {
            $service = new usi_verification_service();
            $result = $service->verify_student_usi($student->id, $confirmnamemismatch);
        } catch (\Throwable $ex) {
            $result = ['success' => false, 'message' => $ex->getMessage()];
        }

        // A mismatch response is returned before any registry request or status write.
        // The browser asks staff to confirm the exact names, then retries once.
        if (!empty($result['confirmation_required'])) {
            return [
                'success' => false,
                'confirmation_required' => true,
                'html' => '',
                'message' => get_string('usi_auto_name_mismatch', 'local_rtocompliance'),
                'servicemessage' => (string)($result['message'] ?? ''),
                'rto_firstname' => (string)($result['rto_firstname'] ?? ''),
                'rto_lastname' => (string)($result['rto_lastname'] ?? ''),
                'moodle_firstname' => (string)($result['moodle_firstname'] ?? ''),
                'moodle_lastname' => (string)($result['moodle_lastname'] ?? ''),
            ];
        }

        $student = $DB->get_record('local_rtocompliance_students', ['id' => $profileid]);
        $success = !empty($result['success']);
        $default = $success ? get_string('usiverify_ok', 'local_rtocompliance')
            : get_string('usiverify_notcompleted', 'local_rtocompliance');
        return [
            'success' => $success,
            'html' => self::build_usi_cell($student),
            'message' => (string)($result['message'] ?? $default),
        ];
    }

    /**
     * Build the USI cell HTML shown on the Students register.
     *
     * @param object $student Student profile record.
     * @return string
     */
    public static function build_usi_cell(object $student): string {
        global $OUTPUT;
        return $OUTPUT->render_from_template(
            'local_rtocompliance/students_usicell',
            self::usi_cell_context($student, (int) ($student->id ?? 0))
        );
    }

    /**
     * Template context for the USI cell (template local_rtocompliance/students_usicell).
     *
     * @param object $student Record with usi, usiverified, usiverifieddate, usiexempt and dateofbirth.
     * @param int $profileid Student profile id for the verify button (0 hides the button).
     * @return array
     */
    public static function usi_cell_context(object $student, int $profileid): array {
        $ctx = ['profileid' => $profileid, 'hasprofile' => $profileid > 0];
        if (empty($student->usi)) {
            if (!empty($student->usiexempt)) {
                // USI-EXEMPTION (v6.3.19): a blank USI is not a gap to chase.
                $ctx['exempt'] = true;
            } else {
                $ctx['missing'] = true;
            }
            return $ctx;
        }
        $ctx['usi'] = (string) $student->usi;
        $vstat = (int) ($student->usiverified ?? 0);
        if ($vstat === 1) {
            $ctx['verified'] = true;
            $ctx['vdate'] = !empty($student->usiverifieddate)
                ? userdate($student->usiverifieddate, get_string('strftimedatefullshort', 'langconfig')) : '';
        } else if ($vstat === 2) {
            $ctx['failed'] = true;
        } else if ($vstat === 3) {
            $ctx['pending'] = true;
        } else if ($vstat === 4) {
            $ctx['review'] = true;
        } else if (!property_exists($student, 'dateofbirth') || (!empty($student->dateofbirth) && (int) $student->dateofbirth !== 0)) {
            $ctx['unverified'] = true;
        } else {
            // DOB-MISSING-USI-FIX (v5.2.88): verification cannot run without a date of birth.
            $ctx['nodob'] = true;
        }
        return $ctx;
    }
}
