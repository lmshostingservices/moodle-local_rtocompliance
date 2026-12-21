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
 * RTO Compliance plugin — mycerts.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Version 4.7.104 STUDENT-CERT-PORTAL — Enhanced student-facing certificate document area.
//
// Replaces the basic v4.x card list with a proper certificate portfolio page:
// - Clean grouped layout by certificate type (Testamur, SoA, RoR, Completion)
// - Stat summary: total certs, cert types present
// - Year filter tabs
// - Per-cert: download PDF, verify link, cert number, qualification, issued date
// - For SoA: expandable units of competency list
// - Students see only their own certs; admins can view any user (userid param)

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

require_login();

$userid = optional_param('userid', $USER->id, PARAM_INT);

if ($userid != $USER->id) {
    require_capability('local/rtocompliance:viewall', context_system::instance());
}

$context = context_user::instance($userid);
require_capability('local/rtocompliance:viewown', $context);

$user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);

// Year filter
$filteryear = optional_param('year', 0, PARAM_INT);

$PAGE->set_url('/local/rtocompliance/mycerts.php', ['userid' => $userid, 'year' => $filteryear]);
$PAGE->set_context($context);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('mycertificates', 'local_rtocompliance') . ' — ' . fullname($user));
$PAGE->set_heading(fullname($user) . ' — ' . get_string('mycertificates', 'local_rtocompliance'));

$PAGE->add_body_class('path-local-rtocompliance');

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('mycertificates', 'local_rtocompliance'), null, null, 'certificates');

// ── Fetch all issued certs ─────────────────────────────────────────────────
// PORTABLE-DATE-FIX (v5.9.385): issuedate is a Unix timestamp. The previous
// EXTRACT(YEAR FROM to_timestamp(...)) / ::int SQL is PostgreSQL-only and fatally
// errored the whole page on MySQL/MariaDB (the most common Moodle DB) on every
// load. Fetch the user's issued certs once and derive the year in PHP.
$allcerts = $DB->get_records_sql(
    "SELECT * FROM {local_rtocompliance_certs}
     WHERE userid = :userid AND status = :status
     ORDER BY issuedate DESC",
    ['userid' => $userid, 'status' => 'issued']
);

$certtypes = local_rtocompliance_get_certificate_types();

// Distinct issue years for the filter tabs (computed in PHP).
$yearset = [];
foreach ($allcerts as $c) {
    if (!empty($c->issuedate)) {
        $yearset[(int) date('Y', (int) $c->issuedate)] = true;
    }
}
$allyears = array_keys($yearset);
rsort($allyears);

// Apply the year filter in PHP.
if ($filteryear > 0) {
    $certs = array_filter(
        $allcerts,
        function ($c) use ($filteryear) {
            return !empty($c->issuedate) && (int) date('Y', (int) $c->issuedate) === (int) $filteryear;
        }
    );
} else {
    $certs = $allcerts;
}

$data = [
    'viewingother' => ($userid != $USER->id),
    'viewing' => get_string('ccrt_my_viewing', 'local_rtocompliance', fullname($user)),
    'hascerts' => !empty($certs),
];

if (!empty($certs)) {
    // ── Stat cards ─────────────────────────────────────────────────────────
    $typecounts = [];
    foreach ($certs as $cert) {
        $typecounts[$cert->certtype] = ($typecounts[$cert->certtype] ?? 0) + 1;
    }
    $tiles = [['value' => count($certs), 'label' => get_string('mycerts_total', 'local_rtocompliance')]];
    foreach ($typecounts as $type => $count) {
        $tiles[] = ['value' => $count, 'label' => $certtypes[$type] ?? $type];
    }
    $data['tiles'] = local_rtocompliance_render_summary_tiles($tiles);

    // ── Year filter tabs ───────────────────────────────────────────────────
    $data['hasyears'] = count($allyears) > 1;
    $data['allyearsurl'] = (new moodle_url('/local/rtocompliance/mycerts.php', ['userid' => $userid]))->out(false);
    $data['allyearsactive'] = ($filteryear === 0);
    $data['years'] = [];
    foreach ($allyears as $yr) {
        $data['years'][] = [
            'year' => (string)$yr,
            'url' => (new moodle_url('/local/rtocompliance/mycerts.php', ['userid' => $userid, 'year' => $yr]))->out(false),
            'active' => ($filteryear === (int)$yr),
        ];
    }

    // ── Group by cert type ─────────────────────────────────────────────────
    $typeorder = ['testamur', 'record', 'statement', 'completion'];
    $grouped   = [];
    foreach ($certs as $cert) {
        $grouped[$cert->certtype][] = $cert;
    }
    $orderedgroups = [];
    foreach ($typeorder as $t) {
        if (!empty($grouped[$t])) {
            $orderedgroups[$t] = $grouped[$t];
        }
    }
    // Append any unexpected types.
    foreach ($grouped as $t => $items) {
        if (!isset($orderedgroups[$t])) {
            $orderedgroups[$t] = $items;
        }
    }

    $badges = [
        'testamur'   => 'badge-primary',
        'record'     => 'badge-info',
        'statement'  => 'badge-success',
        'completion' => 'badge-secondary',
    ];
    $data['groups'] = [];
    foreach ($orderedgroups as $grouptype => $groupcerts) {
        $grouplabel = $certtypes[$grouptype] ?? $grouptype;
        $cards = [];
        foreach ($groupcerts as $cert) {
            // Parse units for SoA.
            $units = [];
            if ($cert->certtype === 'statement' && !empty($cert->units)) {
                $decoded = json_decode($cert->units, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $unit) {
                        $units[] = [
                            'code' => (string)($unit['code'] ?? ''),
                            'name' => (string)($unit['name'] ?? ''),
                        ];
                    }
                }
            }
            $title = ($cert->qualificationcode || $cert->qualificationname)
                ? trim(($cert->qualificationcode ? $cert->qualificationcode . ' ' : '') . $cert->qualificationname)
                : $grouplabel;
            $cards[] = [
                'id' => (int)$cert->id,
                'badge' => $badges[$cert->certtype] ?? 'badge-secondary',
                'typelabel' => $grouplabel,
                'title' => $title,
                'certnumber' => $cert->certnumber,
                'issued' => userdate($cert->issuedate, '%d %B %Y'),
                'expires' => !empty($cert->expirydate) ? userdate($cert->expirydate, '%d %B %Y') : '',
                'hasunits' => !empty($units),
                'units' => $units,
                'unitcount' => get_string(
                    count($units) > 1 ? 'ccrt_my_unitsofcomp_n' : 'ccrt_my_unitsofcomp_1',
                    'local_rtocompliance',
                    count($units)
                ),
                'downloadurl' => (new moodle_url('/local/rtocompliance/download_cert.php', ['id' => $cert->id]))->out(false),
                'verifyurl' => (new moodle_url('/local/rtocompliance/verify.php', ['token' => $cert->verifytoken]))->out(false),
            ];
        }
        $data['groups'][] = ['label' => $grouplabel, 'cards' => $cards];
    }
}

echo $OUTPUT->render_from_template('local_rtocompliance/mycerts', $data);
echo $OUTPUT->footer();
