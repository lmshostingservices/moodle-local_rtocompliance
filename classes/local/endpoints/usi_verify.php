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
        if (empty($student->usi)) {
            return '<span class="rtoc-usi-missing">Missing</span>';
        }

        $vstat = (int)($student->usiverified ?? 0);
        $vdate = '';
        if (!empty($student->usiverifieddate)) {
            $vdate = userdate($student->usiverifieddate, get_string('strftimedatefullshort', 'langconfig'));
        }

        $html = '<code class="rtoc-usi-code">' . s($student->usi) . '</code>';

        if ($vstat === 1) {
            $html .= '<span class="rtoc-usi-badge rtoc-usi-verified">'
                . '<svg class="rtoc-usi-icon-svg" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M8 1L2 3.5V8c0 3.3 2.5 5.8 6 6.9 3.5-1.1 6-3.6 6-6.9V3.5L8 1z" stroke="currentColor" stroke-width="1.5" fill="none"/><path d="M5.5 8l1.8 1.8 3.2-3.6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'
                . ' Verified via <strong>usi.gov.au</strong>'
                . ($vdate ? '<span class="rtoc-usi-date"> &mdash; ' . $vdate . '</span>' : '')
                . '</span>';
        } else if ($vstat === 2) {
            $html .= '<span class="rtoc-usi-badge rtoc-usi-failed">'
                . '<svg class="rtoc-usi-icon-svg" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="8" cy="8" r="6" stroke="currentColor" stroke-width="1.5"/><path d="M5.5 5.5l5 5M10.5 5.5l-5 5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'
                . ' Verification failed'
                . '</span>'
                . ' <button type="button" class="rtoc-usi-verify-btn" data-profileid="' . $student->id . '">Retry &#x21BB;</button>';
        } else if ($vstat === 3) {
            $html .= '<span class="rtoc-usi-badge rtoc-usi-pending">'
                . '<svg class="rtoc-usi-icon-svg" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="8" cy="8" r="6" stroke="currentColor" stroke-width="1.5"/><path d="M8 5v3.5l2 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'
                . ' Verification pending'
                . '</span>';
        } else if ($vstat === 4) {
            $html .= '<span class="rtoc-usi-badge rtoc-usi-review">'
                . '<svg class="rtoc-usi-icon-svg" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M8 2l1.3 2.6 2.9.4-2.1 2.1.5 2.9L8 8.6 5.4 10l.5-2.9L3.8 5l2.9-.4L8 2z" stroke="currentColor" stroke-width="1.2"/></svg>'
                . ' Needs manual review'
                . '</span>'
                . ' <button type="button" class="rtoc-usi-verify-btn" data-profileid="' . $student->id . '">Verify</button>';
        } else {
            $html .= '<span class="rtoc-usi-badge rtoc-usi-unverified">'
                . '<svg class="rtoc-usi-icon-svg" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M8 1L2 3.5V8c0 3.3 2.5 5.8 6 6.9 3.5-1.1 6-3.6 6-6.9V3.5L8 1z" stroke="currentColor" stroke-width="1.5" fill="none"/><path d="M8 6v3M8 10.5v.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'
                . ' Not yet verified'
                . '</span>'
                . ' <button type="button" class="rtoc-usi-verify-btn" data-profileid="' . $student->id . '">Verify via usi.gov.au &#x2192;</button>';
        }

        return $html;
    }
}
