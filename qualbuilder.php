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
 * RTO Compliance plugin — qualbuilder.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\audit_logger;

admin_externalpage_setup('local_rtocompliance_qualbuilder');
require_login();

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_INT);
$filter = optional_param('filter', 'all', PARAM_ALPHA);
$PAGE->set_title(get_string('qualbuilder', 'local_rtocompliance'));
$PAGE->set_heading(get_string('qualbuilder', 'local_rtocompliance'));

$PAGE->navbar->add(get_string('pluginname', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/index.php'));
$PAGE->navbar->add(get_string('qualbuilder', 'local_rtocompliance'));


$navheader = local_rtocompliance_render_nav_header(get_string('qualificationbuilder', 'local_rtocompliance'), null, null, 'qualbuilder');

if ($action === 'delete' && $id) {
    $product = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $id], '*', MUST_EXIST);

    if ($confirm) {
        // Bug Q fix: require_sesskey() before any destructive DB operation.
        // Without this, an attacker could wipe an entire qualification product
        // and all its units by tricking an admin into visiting a crafted URL
        // with action=delete&id=X&confirm=1.
        require_sesskey();
        $DB->delete_records('local_rtocompliance_qualunits', ['qualbuilderid' => $id]);
        $DB->delete_records('local_rtocompliance_qualbuilder', ['id' => $id]);

        audit_logger::log_delete(
            'qualbuilder',
            $id,
            'Training product deleted: ' . $product->qualificationcode . ' ' . $product->qualificationname,
            ['product_type' => $product->producttype, 'code' => $product->qualificationcode]
        );

        redirect(
            new moodle_url('/local/rtocompliance/qualbuilder.php'),
            get_string('product_deleted', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        $PAGE->add_body_class("path-local-rtocompliance");
        echo $OUTPUT->header();
        echo $navheader;
        echo $OUTPUT->confirm(
            get_string('confirm_delete_product', 'local_rtocompliance', $product->qualificationcode . ' ' . $product->qualificationname),
            new moodle_url('/local/rtocompliance/qualbuilder.php', ['action' => 'delete', 'id' => $id, 'confirm' => 1]),
            new moodle_url('/local/rtocompliance/qualbuilder.php')
        );
        echo $OUTPUT->footer();
        return;
    }
}

// BUILD COURSE MAP (v6.0.7): populate the confirmed Course → Unit → Qualification map straight
// from each product's own unit→course links (plus this site's category-tree / regex detection).
// Fully generic and RTO-agnostic: it reads ONLY this Moodle's Qualification Builder products and
// its own category tree — nothing about any particular RTO is hardcoded — so it works on any RTO /
// Moodle setup. It only ADDS missing mappings (never deletes), turning "Course Map: None/partial"
// into full coverage for every unit that already has a linked delivery course.
if ($action === 'buildmap') {
    require_sesskey();
    require_capability('local/rtocompliance:manage', context_system::instance());
    \core_php_time_limit::raise(600);
    raise_memory_limit(MEMORY_HUGE);
    $res   = local_rtocompliance_seed_course_map('');
    $ins   = (int) ($res['inserted'] ?? 0);
    $skip  = (int) ($res['skipped'] ?? 0);
    $quals = isset($res['quals_scanned']) && is_array($res['quals_scanned']) ? count($res['quals_scanned']) : 0;
    $msg = get_string(
        $skip ? 'dqb_l_buildmap_done_skip' : 'dqb_l_buildmap_done',
        'local_rtocompliance',
        (object) ['inserted' => $ins, 'skipped' => $skip, 'quals' => $quals]
    );
    redirect(
        new moodle_url('/local/rtocompliance/qualbuilder.php'),
        $msg,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo $navheader;

$filters = [
    'all' => get_string('all'),
    'qualification' => get_string('product_type_qualification', 'local_rtocompliance'),
    'skillset' => get_string('product_type_skillset', 'local_rtocompliance'),
    'singleunit' => get_string('product_type_singleunit', 'local_rtocompliance'),
];
$filterlinks = [];
foreach ($filters as $key => $label) {
    $url = new moodle_url('/local/rtocompliance/qualbuilder.php', ['filter' => $key]);
    $filterlinks[] = ['url' => $url->out(false) . '#filters', 'label' => $label, 'active' => $filter === $key];
}

$sql = "SELECT qb.*,
        (SELECT COUNT(*) FROM {local_rtocompliance_qualunits} qu WHERE qu.qualbuilderid = qb.id AND qu.selected = 1) as unitcount,
        (SELECT COUNT(*) FROM {local_rtocompliance_qualunits} qu WHERE qu.qualbuilderid = qb.id AND qu.selected = 1 AND qu.courseid IS NOT NULL) as linkedcount,
        (SELECT COUNT(DISTINCT qu2.unitcode)
           FROM {local_rtocompliance_qualunits} qu2
          WHERE qu2.qualbuilderid = qb.id AND qu2.selected = 1
            AND EXISTS (SELECT 1 FROM {local_rtocompliance_course_map} cm
                         WHERE cm.qualcode = qb.qualificationcode
                           AND cm.unitcode  = qu2.unitcode
                           AND cm.confirmed = 1)) as mapconfirmed
        FROM {local_rtocompliance_qualbuilder} qb";

$params = [];
if ($filter !== 'all') {
    $sql .= " WHERE qb.producttype = :producttype";
    $params['producttype'] = $filter;
}
$sql .= " ORDER BY qb.status ASC, qb.qualificationcode ASC";

$products = $DB->get_records_sql($sql, $params);

// Version 5.9.369 QB-COLUMN-CLARITY: the old "Map Coverage" column counted confirmed
// course_map unitcodes by qualcode WITHOUT restricting to the qualification's own
// selected units, so it double-counted, disagreed with the "Map" column (which does
// restrict to selected units), and could even read "15/12". It has been removed — the
// single accurate "Course Map" column below (mapconfirmed, from the main query) is kept.
$maptableexists = $DB->get_manager()->table_exists('local_rtocompliance_course_map');

$producttypes = [
    'qualification' => [
        'label' => get_string('product_type_qualification', 'local_rtocompliance'),
        'badge' => 'badge-primary',
        'tip' => get_string('dqb_l_type_qualification_tip', 'local_rtocompliance'),
    ],
    'skillset' => [
        'label' => get_string('product_type_skillset', 'local_rtocompliance'),
        'badge' => 'badge-info',
        'tip' => get_string('dqb_l_type_skillset_tip', 'local_rtocompliance'),
    ],
    'singleunit' => [
        'label' => get_string('product_type_singleunit', 'local_rtocompliance'),
        'badge' => 'badge-secondary',
        'tip' => get_string('dqb_l_type_singleunit_tip', 'local_rtocompliance'),
    ],
];

$statusbadges = [
    'draft' => 'badge-warning',
    'active' => 'badge-success',
    'superseded' => 'badge-danger',
];
$statuslabels = [
    'draft' => get_string('dqb_l_status_draft', 'local_rtocompliance'),
    'active' => get_string('dqb_l_status_active', 'local_rtocompliance'),
    'superseded' => get_string('dqb_l_status_superseded', 'local_rtocompliance'),
];
// Plain-English tooltip for each product status badge.
$statustips = [
    'draft' => get_string('dqb_l_status_draft_tip', 'local_rtocompliance'),
    'active' => get_string('dqb_l_status_active_tip', 'local_rtocompliance'),
    'superseded' => get_string('dqb_l_status_superseded_tip', 'local_rtocompliance'),
];

$rows = [];
foreach ($products as $product) {
    $typeinfo = $producttypes[$product->producttype] ?? [
        'label' => $product->producttype,
        'badge' => 'badge-secondary',
        'tip' => get_string('dqb_l_type_tip', 'local_rtocompliance'),
    ];

    // QB-LIST-TOTAL-FIX (v5.9.294): use TGA-sourced totalunits (stored on the QB record
    // when the admin loads from TGA or pastes packaging rules) as the denominator for
    // both the UNITS column and the LINKED X/Y counter.  This matches what the Edit page
    // compliance panel shows — e.g. "6/12 linked" instead of "6/10 linked" when 2 elective
    // units are required but not yet selected/saved.  Fall back to the DB selected-unit count
    // only for old records that predate TGA loading (totalunits = 0).
    $displaytotal = (!empty($product->totalunits) && (int)$product->totalunits > 0)
        ? (int)$product->totalunits
        : (int)$product->unitcount;

    // Version 5.9.369: cap the numerator so the fraction can never read e.g. "15/12"
    // when a product has more selected/linked units than its TGA total.
    $linkedcountdisp = min((int)$product->linkedcount, (int)$displaytotal);

    // TASK-50 (v5.9.349): Map coverage badge — shows how many selected units
    // have at least one confirmed entry in local_rtocompliance_course_map.
    $maptotal     = (int)$displaytotal;
    $mapconfirmed = min((int)($product->mapconfirmed ?? 0), $maptotal); // Version 5.9.369: cap ≤ total
    $mapa = (object) ['confirmed' => $mapconfirmed, 'total' => $maptotal];
    if ($maptotal === 0) {
        $maptip = get_string('dqb_l_map_nounits', 'local_rtocompliance');
    } else if ($mapconfirmed >= $maptotal) {
        $maptip = get_string('dqb_l_map_all_tip', 'local_rtocompliance', $maptotal);
    } else if ($mapconfirmed > 0) {
        $maptip = get_string('dqb_l_map_partial_tip', 'local_rtocompliance', $mapa);
    } else {
        $maptip = get_string('dqb_l_map_none_tip', 'local_rtocompliance');
    }

    // FIX-QB-SIMPLIFY (v5.9.270): removed the separate "Link Courses" button.
    // Course linking happens inside the Edit (Smart Builder) page via inline dropdowns
    // and auto-link — pointing users to a second page (qualbuilder_courses.php) was
    // confusing because it used a cruder auto-detect and duplicated what Edit already does.
    // QUAL-CERT-HUB (v5.9.339): direct link to cert hub detail for this qual.
    $rows[] = [
        'typelabel'   => $typeinfo['label'],
        'typebadge'   => $typeinfo['badge'],
        'typetip'     => $typeinfo['tip'],
        'code'        => $product->qualificationcode,
        'name'        => $product->qualificationname,
        'stream'      => (string) ($product->streamname ?? ''),
        'total'       => $displaytotal,
        'linkedtext'  => $linkedcountdisp . '/' . $displaytotal,
        'linkedclass' => $linkedcountdisp < $displaytotal ? 'text-warning' : 'text-success',
        'linkedtip'   => get_string('dqb_l_linked_tip', 'local_rtocompliance', $displaytotal),
        'mapnone'     => $maptotal === 0,
        'mapall'      => $maptotal > 0 && $mapconfirmed >= $maptotal,
        'mappartial'  => $maptotal > 0 && $mapconfirmed > 0 && $mapconfirmed < $maptotal,
        'mapzero'     => $maptotal > 0 && $mapconfirmed === 0,
        'maplabel'    => $mapconfirmed . '/' . $maptotal,
        'maptip'      => $maptip,
        'mapurl'      => (new moodle_url('/local/rtocompliance/course_map.php', ['filter' => $product->qualificationcode]))->out(false),
        'statuslabel' => $statuslabels[$product->status] ?? ucfirst((string) $product->status),
        'statusbadge' => $statusbadges[$product->status] ?? 'badge-secondary',
        'statustip'   => $statustips[$product->status] ?? get_string('dqb_l_status_tip', 'local_rtocompliance'),
        'validated'   => !empty($product->validationpassed),
        'editurl'     => (new moodle_url('/local/rtocompliance/qualbuilder_edit.php', ['id' => $product->id]))->out(false),
        'resultsurl'  => (new moodle_url('/local/rtocompliance/qualbuilder_results.php', ['id' => $product->id]))->out(false),
        'certsurl'    => (new moodle_url(
            '/local/rtocompliance/qual_cert_hub.php',
            ['qualid' => $product->id, 'tab' => 'ready']
        ))->out(false),
        'deleteurl'   => (new moodle_url('/local/rtocompliance/qualbuilder.php', ['action' => 'delete', 'id' => $product->id]))->out(false),
    ];
}

// AUTO-CREATE (v5.9.437), RECOVER (v5.9.442), SEMESTER INTAKES (v5.9.444) and BUILD COURSE MAP
// (v6.0.7) toolbar links. Version 5.9.369 QB-COLUMN-CLARITY: the legend and header tooltips
// make the three "readiness" columns (Units / Linked Courses / Course Map) unambiguous.
echo $OUTPUT->render_from_template('local_rtocompliance/qualbuilder_list', [
    'addurl'        => (new moodle_url('/local/rtocompliance/qualbuilder_edit.php'))->out(false),
    'autocreateurl' => (new moodle_url('/local/rtocompliance/qualbuilder_autocreate.php'))->out(false),
    'recoverurl'    => (new moodle_url('/local/rtocompliance/qualbuilder_recover.php'))->out(false),
    'semesterurl'   => (new moodle_url('/local/rtocompliance/qualbuilder_semester.php'))->out(false),
    'buildmapurl'   => (new moodle_url('/local/rtocompliance/qualbuilder.php', ['action' => 'buildmap', 'sesskey' => sesskey()]))->out(false),
    'filters'       => $filterlinks,
    'empty'         => empty($products),
    'products'      => $rows,
]);

echo $OUTPUT->footer();
