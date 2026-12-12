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
 * RTO Compliance plugin — student_usi_verify.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * USI Verification: non-JavaScript fallback.
 *
 * The "Verify via usi.gov.au" button on students.php uses the
 * local_rtocompliance_usi_verify web service. This page runs the same
 * verification and redirects back to students.php with a notification.
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

// Logged-in staff endpoint (invoked from the Students roster). Enforce authentication
// and the manage capability in addition to the sesskey CSRF guard below.
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

$profileid = required_param('profileid', PARAM_INT);
$confirmnamemismatch = optional_param('confirm_name_mismatch', 0, PARAM_BOOL);

// CSRF protection — always enforce sesskey
require_sesskey();

// Require RTO compliance manage capability
require_capability('local/rtocompliance:manage', context_system::instance());

$result = \local_rtocompliance\local\endpoints\usi_verify::run($profileid, $confirmnamemismatch);

redirect(
    new moodle_url('/local/rtocompliance/students.php'),
    $result['message'],
    null,
    !empty($result['confirmation_required'])
        ? \core\output\notification::NOTIFY_WARNING
        : (!empty($result['success']) ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_ERROR)
);
