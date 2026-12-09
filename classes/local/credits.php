<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_rtocompliance\local;

/**
 * Where the plugin sends staff who want to know about LMS Labs credits.
 *
 * The plugin never links to a page that sells credits or plugin access. It points to
 * the documentation, which explains what the optional credit service covers.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class credits {
    /** @var string Documentation section explaining LMS Labs credits. */
    const INFO_URL = 'https://lms-labs.com/docs/rto-compliance#credits';
}
