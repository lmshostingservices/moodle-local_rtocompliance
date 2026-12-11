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
 * Version information for RTO Compliance local plugin.
 *
 * Complete ASQA 2025 Standards compliant Student Management System (SMS) for Australian RTOs.
 * Features: AVETMISS 2.3 export, trainer credential management, digital certificates with USI
 * verification, Quality Indicator surveys, complaints/appeals register, third-party arrangements,
 * governance tracking, fee protection, insurance register, validation scheduling, Training and
 * Assessment Strategy (TAS) document generator with AI content suggestions, world-class sidebar
 * navigation with live platform credit balance display, and full ASQA QA1-QA4 coverage.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component    = 'local_rtocompliance';
$plugin->version      = 2026121100;
$plugin->release      = '6.8.2';
$plugin->requires     = 2024042200; // Moodle 4.4.
$plugin->supported    = [404, 503];
$plugin->maturity     = MATURITY_STABLE;
$plugin->dependencies = [];
