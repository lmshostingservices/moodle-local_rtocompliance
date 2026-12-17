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
 * RTO Compliance plugin — qualbuilder_semester.php.
 *
 * Semester Intake Builder. Scans the Moodle category tree for per-semester intake categories
 * (each category that holds unit-code courses), and creates a SEPARATE Draft qualification
 * product for each — qualification code as chosen (auto-suggested from the unit set), streamname
 * = the semester label, its units and that semester's courses linked. Writes only plugin tables.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_qualbuilder');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHANUMEXT);

$PAGE->set_url('/local/rtocompliance/qualbuilder_semester.php');
$PAGE->set_title(get_string('qbsem_title', 'local_rtocompliance'));
$PAGE->set_heading(get_string('qbsem_title', 'local_rtocompliance'));
$PAGE->add_body_class('path-local-rtocompliance');
$PAGE->navbar->add(
    get_string('qualbuilder', 'local_rtocompliance'),
    new moodle_url('/local/rtocompliance/qualbuilder.php')
);
$PAGE->navbar->add(get_string('qbsem_title', 'local_rtocompliance'));

// ── CREATE (POST) ─────────────────────────────────────────────────────────────
if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST' && confirm_sesskey()) {
    \core_php_time_limit::raise(600);
    raise_memory_limit(MEMORY_HUGE);
    $picks = optional_param_array('pick', [], PARAM_INT);
    $codes = optional_param_array('qual', [], PARAM_ALPHANUMEXT);
    $intakes = [];
    foreach ($picks as $catid) {
        $catid = (int)$catid;
        $intakes[] = ['categoryid' => $catid, 'qualcode' => isset($codes[$catid]) ? $codes[$catid] : ''];
    }
    $res = local_rtocompliance_create_semester_intakes($intakes);
    $c = count($res['created']);
    $s = count($res['skipped']);
    $e = count($res['errors']);
    $msg = get_string('qbsem_created', 'local_rtocompliance', $c)
        . ($s ? ' ' . get_string('qbsem_skipped', 'local_rtocompliance', $s) : '')
        . ($e ? ' ' . get_string('qbsem_errors', 'local_rtocompliance', $e) : '')
        . ' ' . get_string('qbsem_next', 'local_rtocompliance');
    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder.php'),
        $msg,
        null,
        $e ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── SCAN (GET) ────────────────────────────────────────────────────────────────
\core_php_time_limit::raise(300);
raise_memory_limit(MEMORY_HUGE);
$intakes = local_rtocompliance_scan_semester_intakes();

$groupsdata = [];
if (!empty($intakes)) {
    // Group the detected sub-categories by their parent QUALIFICATION (Moodle Category),
    // so the layout reads the way Moodle is organised: a qualification on the left, its
    // versions (sub-categories) nested under it, and each version's units of competency
    // (the Moodle courses) alongside.
    $groups = [];
    foreach ($intakes as $intk) {
        $code = strtoupper(trim((string) ($intk['suggestqual'] ?? '')));
        $name = trim((string) ($intk['suggestqualname'] ?? ''));
        if ($code !== '') {
            // Has a qualification code (from the tree or matched from units) — group by the code.
            $gkey = 'CODE:' . $code;
            if (!isset($groups[$gkey])) {
                $groups[$gkey] = ['code' => $code, 'name' => $name, 'label' => '',
                    'parentid' => 0, 'nocode' => false, 'versions' => []];
            }
            if ($name !== '' && $groups[$gkey]['name'] === '') {
                $groups[$gkey]['name'] = $name;
            }
        } else {
            // No qualification code anywhere — group by the real Moodle PARENT category and label the
            // group with that parent's actual title (e.g. "Summer School"), not a generic "Unassigned".
            $parentid   = (int) ($intk['parentid'] ?? 0);
            $parentname = trim((string) ($intk['parentname'] ?? ''));
            $gkey  = 'PARENT:' . ($parentid > 0 ? $parentid : ('c' . $intk['categoryid']));
            $label = $parentname !== '' ? $parentname : (string) ($intk['semester'] ?? get_string('category'));
            if (!isset($groups[$gkey])) {
                $groups[$gkey] = ['code' => '', 'name' => '', 'label' => $label,
                    'parentid' => $parentid, 'nocode' => true, 'versions' => []];
            }
        }
        $groups[$gkey]['versions'][] = $intk;
    }
    // Coded qualifications first (alphabetically by code), then code-less parent categories (by name).
    uasort(
        $groups,
        function ($a, $b) {
            $an = !empty($a['nocode']);
            $bn = !empty($b['nocode']);
            if ($an !== $bn) {
                return $an ? 1 : -1;
            }
            $ak = $an ? $a['label'] : $a['code'];
            $bk = $bn ? $b['label'] : $b['code'];
            return strcasecmp((string) $ak, (string) $bk);
        }
    );

    foreach ($groups as $g) {
        // The category to link the header to: the most common parent category among the versions.
        $pcounts = [];
        foreach ($g['versions'] as $v) {
            $pid = (int) ($v['parentid'] ?? 0);
            if ($pid > 0) {
                $pcounts[$pid] = ($pcounts[$pid] ?? 0) + 1;
            }
        }
        $headercatid = 0;
        if (!empty($pcounts)) {
            arsort($pcounts);
            $headercatid = (int) key($pcounts);
        }
        $versions = [];
        foreach ($g['versions'] as $intk) {
            $catid = (int) $intk['categoryid'];
            $units = [];
            foreach (array_slice($intk['units'], 0, 14) as $u) {
                $cid = (!empty($u['courseids']) && is_array($u['courseids'])) ? (int) reset($u['courseids']) : 0;
                $units[] = [
                    'code' => (string) $u['unitcode'],
                    'url' => $cid > 0 ? (new moodle_url('/course/view.php', ['id' => $cid]))->out(false) : '',
                ];
            }
            $suggest = (string) ($intk['suggestqual'] ?? '');
            $versions[] = [
                'categoryid' => $catid,
                'semester' => (string) $intk['semester'],
                'categoryurl' => (new moodle_url('/course/management.php', ['categoryid' => $catid]))->out(false),
                'categorypath' => (string) ($intk['categorypath'] ?? ''),
                'suggest' => $suggest,
                'matchedfromunits' => ($intk['suggestsource'] ?? '') === 'units' && $suggest !== '',
                'confidence' => (int) ($intk['inferconfidence'] ?? 0),
                'unitcount' => (int) $intk['unitcount'],
                'coursecount' => (int) $intk['coursecount'],
                'units' => $units,
                'more' => count($intk['units']) > 14,
            ];
        }
        $groupsdata[] = [
            'nocode' => !empty($g['nocode']),
            'label' => $g['label'],
            'code' => $g['code'],
            'name' => $g['name'],
            'headerurl' => $headercatid > 0
                ? (new moodle_url('/course/management.php', ['categoryid' => $headercatid]))->out(false) : '',
            'versioncount' => count($g['versions']),
            'versions' => $versions,
        ];
    }
}

$PAGE->requires->js_call_amd('local_rtocompliance/group_toggle', 'init', ['.rtoc-si-grp', '.rtoc-si-cb']);
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('qbsem_title', 'local_rtocompliance'), null, null, 'qualbuilder');
echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_semester', [
    'banner' => local_rtocompliance_page_banner(
        get_string('qbsem_title', 'local_rtocompliance'),
        get_string('qbsem_subtitle', 'local_rtocompliance')
    ),
    'hasintakes' => !empty($intakes),
    'actionurl' => (new moodle_url('/local/rtocompliance/qualbuilder_semester.php'))->out(false),
    'sesskey' => sesskey(),
    'cancelurl' => (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false),
    'groupcount' => count($groupsdata),
    'versioncount' => count($intakes),
    'groups' => $groupsdata,
]);
echo $OUTPUT->footer();
