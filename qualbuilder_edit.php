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
 * RTO Compliance plugin — qualbuilder_edit.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\audit_logger;

$id = optional_param('id', 0, PARAM_INT);

admin_externalpage_setup('local_rtocompliance_qualbuilder');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$context = context_system::instance();

$PAGE->set_url(new moodle_url('/local/rtocompliance/qualbuilder_edit.php', ['id' => $id]));

$PAGE->navbar->add(get_string('pluginname', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/index.php'));
$PAGE->navbar->add(get_string('qualbuilder', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/qualbuilder.php'));

$product = null;
$units   = [];

if ($id) {
    $product    = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $id], '*', MUST_EXIST);
    $qualunits  = $DB->get_records(
        'local_rtocompliance_qualunits',
        ['qualbuilderid' => $id, 'selected' => 1],
        'unittype ASC, sequenceorder ASC'
    );

    // Build variants map: qualunitid → [courseid, ...] from qualunit_courses.
    // IMPORTANT: filter to is_archive = 0 only.  Archive-semester courses
    // (is_archive = 1) must NOT appear as variant chips — they are a separate
    // feature (the archive-linking wizard) and exposing them here would:
    // (a) clutter the UI with every prior semester's course, and
    // (b) corrupt is_archive back to 0 when the admin next saves the QB.
    $variantsmap = [];
    $dbman = $DB->get_manager();
    if ($dbman->table_exists('local_rtocompliance_qualunit_courses') && !empty($qualunits)) {
        $unitids = array_keys($qualunits);
        [$insql, $inparams] = $DB->get_in_or_equal($unitids, SQL_PARAMS_NAMED, 'quid');
        $inparams['is_archive_val'] = 0;
        $qucrows = $DB->get_records_select(
            'local_rtocompliance_qualunit_courses',
            "qualunitid $insql AND is_archive = :is_archive_val",
            $inparams,
            '',
            'qualunitid, courseid'
        );
        foreach ($qucrows as $qr) {
            $variantsmap[(int)$qr->qualunitid][] = (int)$qr->courseid;
        }
    }

    $units = array_values(
        array_map(
            'array_values',
            array_map(
                function ($u) use ($variantsmap) {
                            return [
                                'id'            => (int)$u->id,
                                'unitcode'      => $u->unitcode,
                                'unitname'      => $u->unitname,
                                'unittype'      => $u->unittype,
                                'electivegroup' => (string)($u->electivegroup ?? ''),
                                'nominalhours'  => (int)($u->nominalhours ?? 0),
                                'courseid'      => (int)($u->courseid ?? 0),
                                'creditpoints'  => (int)($u->creditpoints ?? 0),
                                'variants'      => $variantsmap[(int)$u->id] ?? [], // Extra course IDs (index 8).
                            ];
                },
                $qualunits
            )
        )
    );
    $PAGE->set_title(get_string('edit_product', 'local_rtocompliance'));
    $PAGE->set_heading(get_string('edit_product', 'local_rtocompliance') . ': ' . $product->qualificationcode);
    $PAGE->navbar->add(get_string('edit_product', 'local_rtocompliance'));
} else {
    $PAGE->set_title(get_string('add_product', 'local_rtocompliance'));
    $PAGE->set_heading(get_string('add_product', 'local_rtocompliance'));
    $PAGE->navbar->add(get_string('add_product', 'local_rtocompliance'));
}

// Build full category tree with parent and idnumber for the smart two-level picker.
// No LIMIT — use get_recordset_sql (streamed) to avoid silently dropping categories
// on large sites. Results stored in an id-keyed array to match get_records() behaviour
// so the pre-selection logic below ($catrows[(int)$product->categoryid]) still works.
$catrs  = $DB->get_recordset_sql(
    "SELECT id, name, parent, idnumber FROM {course_categories} ORDER BY sortorder ASC"
);
$catrows = [];
foreach ($catrs as $cr) {
    $catrows[(int)$cr->id] = $cr;
}
$catrs->close();

// JS-friendly tree array (passed via the qb-init-data JSON payload).
$cattree = [];
foreach ($catrows as $cat) {
    $cattree[] = [
        'id'       => (int)$cat->id,
        'name'     => $cat->name,
        'parent'   => (int)$cat->parent,
        'idnumber' => (string)($cat->idnumber ?? ''),
    ];
}

// Step-1 picker: root categories only (parent = 0) — qualification roots live here.
// Include all root categories so nothing is hidden; idnumber shown in brackets where set.
// For an existing record, pre-select the saved root, or the parent of a saved semester.
$savedcat = ($product && isset($catrows[(int)$product->categoryid])) ? $catrows[(int)$product->categoryid] : null;
$rootcategories = [];
$categoryoptions = [];
foreach ($catrows as $cat) {
    $issaved = $product && (int)$product->categoryid === (int)$cat->id;
    // Legacy flat list kept for the hidden storage field (JS reads #qb-category-select on save).
    $categoryoptions[] = [
        'id' => (int)$cat->id,
        'name' => format_string($cat->name, true, ['escape' => false]),
        'selected' => $issaved,
    ];
    if ((int)$cat->parent === 0) {
        $idn = trim((string)($cat->idnumber ?? ''));
        $isparentofsaved = $savedcat && (int)$savedcat->parent === (int)$cat->id;
        $rootcategories[] = [
            'id' => (int)$cat->id,
            'name' => format_string($cat->name, true, ['escape' => false]) . ($idn !== '' ? ' [' . $idn . ']' : ''),
            'selected' => $issaved || $isparentofsaved,
        ];
    }
}

// Prepare the JSON data payload for JavaScript.
$productdata = null;
if ($product) {
    $productdata = [
        'producttype'       => $product->producttype,
        'qualificationcode' => $product->qualificationcode,
        'qualificationname' => $product->qualificationname,
        'streamname'        => $product->streamname ?? '',
        'aqflevel'          => (int)($product->aqflevel ?? 0),
        'categoryid'        => (int)($product->categoryid ?? 0),
        'nominalhours'      => (int)($product->nominalhours ?? 0),
        'status'            => $product->status ?? 'draft',
        'totalunits'        => (int)($product->totalunits ?? 0),
        'coreunitcount'     => (int)($product->coreunitcount ?? 0),
        'electivecount'     => (int)($product->electivecount ?? 0),
        // Decode JSON strings so they arrive as native JS objects, not double-encoded strings.
        // Passing a raw JSON string through json_encode() wraps it in quotes and escapes all
        // inner quotes - making the outer payload valid but leaving a time-bomb: any JS that
        // does JSON.parse(INIT.product.electiverules) will explode if the DB string is malformed.
        // Decoding here means json_encode() will serialise the PHP array directly as an object.
        'electiverules'     => !empty($product->electiverules)
                                    ? (json_decode($product->electiverules, true) ?: null)
                                    : null,
        'validationpassed'  => (int)($product->validationpassed ?? 0),
        'validationerrors'  => !empty($product->validationerrors)
                                    ? (json_decode($product->validationerrors, true) ?: [])
                                    : [],
        'validationdate'    => (int)($product->validationdate ?? 0),
    ];
}

// Try to parse existing group rules from the electiverules JSON.
$existinggrouprules = [];
if ($product && !empty($product->electiverules)) {
    $rulesparsed = json_decode($product->electiverules, true);
    if (!empty($rulesparsed['requiredGroups'])) {
        $existinggrouprules = $rulesparsed['requiredGroups'];
    }
}

// JSON_HEX_TAG escapes < and > to \u003C/\u003E so "</script>" can never appear
// literally inside the payload when it is embedded in a <script type="application/json">
// DOM element.  JSON.parse() in the browser decodes the unicode escapes transparently.
$jspayload = json_encode(
    [
        'qualbuilderid'    => $id,
        'product'          => $productdata,
        'existingUnits'    => $units,
        'existingGroupRules' => $existinggrouprules,
        'wwwroot'          => $CFG->wwwroot,
        'sesskey'          => sesskey(),
        // NOMINAL HOURS PHASE 2 (v5.9.421): batch endpoint used to populate authoritative
        // nominal hours for every unit at once (TGA does not publish them), so the
        // qualification total rolls up from the plugin's own reference table.
        'nominalHoursEndpoint' => 'local_rtocompliance_nominal_hours',
        // Full category tree for the two-level picker (qual root → semester child).
        // Available immediately on page load — no TGA call required.
        'categoryTree'     => $cattree,
    ],
    JSON_HEX_TAG | JSON_UNESCAPED_UNICODE
);

$PAGE->add_body_class('path-local-rtocompliance');

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    $id ? get_string('edit_product', 'local_rtocompliance') : get_string('add_product', 'local_rtocompliance'),
    get_string('qualificationbuilder', 'local_rtocompliance'),
    '/local/rtocompliance/qualbuilder.php',
    'qualbuilder'
);
echo local_rtocompliance_page_banner(
    $id ? get_string('edit_product', 'local_rtocompliance') : get_string('add_product', 'local_rtocompliance')
);

$aqflevels = [];
for ($i = 1; $i <= 10; $i++) {
    $aqflevels[] = ['level' => $i, 'label' => get_string('qbe_aqflevel', 'local_rtocompliance', $i)];
}
echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_edit', [
    'rootcategories' => $rootcategories,
    'categories' => $categoryoptions,
    'aqflevels' => $aqflevels,
    'hasid' => !empty($id),
    'addunitmanualurl' => (new moodle_url(
        '/local/rtocompliance/qualbuilder_unit.php',
        ['qualbuilderid' => (int)$id]
    ))->out(false),
    'cancelurl' => (new moodle_url('/local/rtocompliance/qualbuilder.php'))->out(false),
    'validateurl' => (new moodle_url(
        '/local/rtocompliance/qualbuilder_validate.php',
        ['id' => (int)$id, 'sesskey' => sesskey()]
    ))->out(false),
]);

// The initial data travels in a <script type="application/json"> element rather than as
// js_call_amd() arguments: a large inline payload inside the RequireJS call once broke
// first.js and hid the site navigation. JSON_HEX_TAG keeps "</script>" out of the payload.
echo html_writer::tag('script', $jspayload, ['type' => 'application/json', 'id' => 'qb-init-data']);

$PAGE->requires->js_call_amd('local_rtocompliance/qualbuilder_edit', 'init', []);

echo $OUTPUT->footer();
