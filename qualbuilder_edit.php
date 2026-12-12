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
                                'variants'      => $variantsmap[(int)$u->id] ?? [], // [8] extra course IDs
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

// JS-friendly tree array (passed via qb-init-data JSON payload)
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
$rootcatssel = '<option value="0">' . get_string('select_category', 'local_rtocompliance') . '</option>';
foreach ($catrows as $cat) {
    if ((int)$cat->parent === 0) {
        $idn = trim((string)($cat->idnumber ?? ''));
        $label = htmlspecialchars($cat->name, ENT_QUOTES) . ($idn !== '' ? ' [' . htmlspecialchars($idn, ENT_QUOTES) . ']' : '');
        // For an existing record: pre-select if this root IS the saved categoryid,
        // or is the parent of the saved categoryid (child/semester was saved).
        $isroot = $product && (int)$product->categoryid === (int)$cat->id;
        $savedcat = ($product && isset($catrows[(int)$product->categoryid])) ? $catrows[(int)$product->categoryid] : null;
        $isparentofsaved = $savedcat && (int)$savedcat->parent === (int)$cat->id;
        $sel = ($isroot || $isparentofsaved) ? ' selected' : '';
        $rootcatssel .= '<option value="' . (int)$cat->id . '"' . $sel . '>' . $label . '</option>';
    }
}

// Legacy flat select kept for the hidden storage field (JS reads #qb-category-select on save).
$categoriessel = '<option value="0">' . get_string('select_category', 'local_rtocompliance') . '</option>';
foreach ($catrows as $cat) {
    $sel = ($product && (int)$product->categoryid === (int)$cat->id) ? ' selected' : '';
    $categoriessel .= '<option value="' . (int)$cat->id . '"' . $sel . '>' . htmlspecialchars($cat->name, ENT_QUOTES) . '</option>';
}

// Prepare the JSON data payload for JavaScript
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

// Try to parse existing group rules from electiverules JSON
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
echo local_rtocompliance_page_banner($id ? get_string('edit_product', 'local_rtocompliance') : get_string('add_product', 'local_rtocompliance'));
?>


<div id="qb-toast" class="qb-toast"></div>

<div id="qb-loading-overlay">
    <div class="text-center">
        <div class="spinner-border text-primary" role="status"></div>
        <div class="mt-2 text-primary fw-bold" id="qb-loading-msg">Loading from training.gov.au...</div>
    </div>
</div>

<div id="qb-smart-builder">

    <!-- Setup Panel -->
    <div class="qb-card" id="qb-setup-card">
        <div class="qb-card-title">
            <svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/></svg>
            Product Setup
        </div>

        <div class="qb-form-row">
            <div class="qb-form-group">
                <label for="qb-type-select">Product Type</label>
                <select id="qb-type-select" class="form-control form-control-sm" style="min-width:170px">
                    <option value="qualification">Qualification</option>
                    <option value="skillset">Skill Set</option>
                    <option value="singleunit">Single Unit</option>
                </select>
            </div>
            <div class="qb-form-group">
                <label for="qb-code-input">Code <span class="text-muted" style="font-weight:400">(e.g. BSB30120)</span></label>
                <div style="display:flex;gap:6px;align-items:center">
                    <input type="text" id="qb-code-input" class="form-control form-control-sm" placeholder="BSB30120" style="width:130px;text-transform:uppercase">
                    <button type="button" class="btn btn-primary btn-sm" id="qb-load-tga-btn" style="white-space:nowrap">
                        Load from TGA
                    </button>
                    <span id="qb-tga-spinner" class="spinner-border spinner-border-sm text-primary" style="display:none"></span>
                </div>
            </div>
            <div class="qb-form-group">
                <label for="qb-status-select">Status</label>
                <select id="qb-status-select" class="form-control form-control-sm" style="min-width:130px">
                    <option value="draft">Draft</option>
                    <option value="active">Active</option>
                    <option value="superseded">Superseded</option>
                </select>
            </div>
        </div>

        <div class="qb-form-row">
            <div class="qb-form-group" style="flex:1;min-width:260px">
                <label for="qb-name-input">Qualification Name</label>
                <input type="text" id="qb-name-input" class="form-control form-control-sm" placeholder="Auto-filled from TGA" maxlength="255">
            </div>
            <div class="qb-form-group" style="flex:1;min-width:200px">
                <label for="qb-stream-input">Stream / Variant Name <span class="text-muted" style="font-weight:400">(optional)</span></label>
                <input type="text" id="qb-stream-input" class="form-control form-control-sm" placeholder="e.g. Import Pathway, Night School" maxlength="150">
            </div>
            <div class="qb-form-group">
                <label for="qb-aqf-select">AQF Level</label>
                <select id="qb-aqf-select" class="form-control form-control-sm" style="min-width:140px">
                    <option value="0">— Auto —</option>
                    <?php for ($i = 1; $i <= 10; $i++) : ?>
                    <option value="<?= $i ?>">AQF Level <?= $i ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="qb-form-group">
                <label for="qb-nominalhours-input">Nominal Hours</label>
                <input type="number" id="qb-nominalhours-input" class="form-control form-control-sm" placeholder="0" min="0" style="width:100px">
            </div>
        </div>

        <div class="qb-form-row">
            <div class="qb-form-group" style="flex:1;min-width:260px">
                <!-- ── TWO-LEVEL CATEGORY PICKER ──────────────────────────────────────
                     Step 1: Qualification root category (parent=0; stores the qual code
                             in its idnumber field; used for AVETMISS qualmap).
                     Step 2: Semester / Intake child (courses live here; used for
                             filtering the per-unit course dropdowns only — not stored
                             in qualmap).
                     The hidden #qb-category-select keeps the ROOT categoryid that gets
                     written to the DB on save (and read by the reconciler).
                ─────────────────────────────────────────────────────────────────── -->
                <label for="qb-qualcat-root">
                    Moodle Category <small class="text-muted">(qualification root)</small>
                </label>
                <select id="qb-qualcat-root" class="form-control form-control-sm">
                    <?= $rootcatssel ?>
                </select>

                <label for="qb-semester-select" style="margin-top:6px">
                    Semester / Intake <small class="text-muted">(courses to link)</small>
                </label>
                <select id="qb-semester-select" class="form-control form-control-sm" disabled>
                    <option value="0">— pick qualification category first —</option>
                </select>
                <div id="qb-twolevel-note" class="text-muted" style="font-size:0.76rem;margin-top:3px">
                    The qualification root is used for AVETMISS reporting. The semester filters which courses appear below.
                </div>

                <!-- Hidden: keeps root categoryid in sync for the save payload.
                     JS always calls $('#qb-category-select').val(rootId) when root changes. -->
                <select id="qb-category-select" class="form-control form-control-sm" style="display:none" aria-hidden="true">
                    <?= $categoriessel ?>
                </select>
                <div id="qb-category-suggestion" class="qb-suggestion-pills" style="display:none"></div>
                <div id="qb-map-all-feedback" class="qb-map-all-feedback"></div>
            </div>
        </div>

        <!-- TGA loaded banner -->
        <div id="qb-tga-banner" class="qb-tga-banner" style="display:none">
            <span style="font-size:1.2rem">&#10003;</span>
            <div id="qb-tga-banner-text" style="flex:1"></div>
            <button type="button" class="btn btn-outline-success btn-sm" id="qb-map-all-btn" style="white-space:nowrap" title="Auto-match all units to Moodle courses using the selected category">&#128279; Map All Courses</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="qb-reload-tga-btn" style="white-space:nowrap">&#8635; Reload TGA</button>
        </div>
        <div id="qb-tga-error" class="alert alert-warning" style="display:none"></div>
    </div>

    <!-- Packaging Rules -->
    <div class="qb-card" id="qb-rules-card" style="display:none">
        <div class="qb-card-title">
            <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
            Packaging Rules
        </div>
        <div id="qb-rules-content" class="qb-rules-box"></div>
    </div>

    <!-- Compliance Dashboard -->
    <div class="qb-card" id="qb-compliance-card" style="display:none">
        <div class="qb-card-title">
            <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            Live Compliance Status
        </div>
        <div id="qb-compliance-cards" class="qb-compliance-cards"></div>
    </div>

    <!-- Unit Search Bar — shown once units are rendered; hidden until then -->
    <div class="qb-card" id="qb-unit-search-bar" style="display:none">
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="flex-shrink:0;color:#6b7280"><circle cx="11" cy="11" r="8"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35"/></svg>
            <input type="text" id="qb-unit-search" class="form-control form-control-sm"
                   placeholder="Search units by code or title…" style="max-width:300px"
                   autocomplete="off" spellcheck="false">
            <div style="display:flex;gap:4px" id="qb-unit-type-btns">
                <button type="button" class="btn btn-sm btn-outline-secondary qb-type-btn active" data-type="all">All</button>
                <button type="button" class="btn btn-sm btn-outline-secondary qb-type-btn" data-type="core">Core only</button>
                <button type="button" class="btn btn-sm btn-outline-secondary qb-type-btn" data-type="elective">Electives only</button>
            </div>
            <span id="qb-unit-count" style="margin-left:auto"></span>
<?php if ($id) : ?>
            <!-- MANUAL-UNIT-ENTRY (v6.3.30): qualbuilder_unit.php has existed for the whole life of
                 the Qualification Builder but nothing has ever linked to it, so the only way to
                 reach the Add/Edit Unit form was to type its URL — and typing it without
                 qualbuilderid threw a missing-parameter error, which read as a broken page. It is
                 now reachable from the product it belongs to, and every unit row carries an edit
                 pencil to the same form (see qualbuilder_edit.js). Use it for a unit the TGA feed
                 does not carry — an imported unit, or one being added by hand. -->
            <a href="<?= $CFG->wwwroot ?>/local/rtocompliance/qualbuilder_unit.php?qualbuilderid=<?= (int)$id ?>"
               class="btn btn-sm btn-outline-primary"
               title="Add a unit to this qualification by hand — for an imported unit, or one the TGA feed does not carry. Saves straight to this product.">
                &#43; Add unit manually
            </a>
<?php endif; ?>
        </div>
    </div>

    <!-- Unit Builder -->
    <div id="qb-unit-builder"></div>

    <!-- Actions -->
    <div class="qb-card" id="qb-actions-card">
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <!-- BUG-MAY1-AUDIT #9 (v4.2.44): button was permanently btn-success
                 (green), which the tester read as "saved" even before saving.
                 Default colour is now btn-primary (blue); JS flips it to
                 btn-success with "Saved ✓" label for 2 s after a successful
                 save, then reverts to blue so the visual state always matches
                 the actual save status. -->
            <button type="button" class="btn btn-primary" id="qb-save-btn">
                Save Qualification
            </button>
            <a href="<?= $CFG->wwwroot ?>/local/rtocompliance/qualbuilder.php" class="btn btn-outline-secondary">
                Cancel
            </a>
            <?php if ($id) : ?>
            <a href="<?= $CFG->wwwroot ?>/local/rtocompliance/qualbuilder_validate.php?id=<?= $id ?>&sesskey=<?= sesskey() ?>" class="btn btn-outline-primary ms-auto">
                Full Validation Report
            </a>
            <?php endif; ?>
            <span id="qb-save-status" class="text-muted" style="font-size:0.85rem"></span>
        </div>
    </div>

</div><!-- end #qb-smart-builder -->

<?php
// ROOT-CAUSE FIX for "Uncaught SyntaxError: Invalid or unexpected token" in first.js and
// "Uncaught Error: No define call for core/first" which caused Moodle site-admin primary and
// secondary navigation menus to disappear on the Qualification Builder edit page.
//
// HOW THE BUG WORKED:
// Passing a large or complex PHP array via js_call_amd() causes Moodle to json_encode() it
// inline inside a RequireJS require() call.  If the resulting JSON is malformed (e.g. from
// invalid UTF-8 in DB text, stray backslashes, or encoding round-trip bugs from the now-
// removed json_encode→json_decode→re-encode cycle), the embedded literal is a JavaScript
// syntax error.  RequireJS encounters the error while loading core/first, throws
// "No define call for core/first", and the entire AMD chain — including all navigation JS —
// is aborted.
//
// FIX:
// Embed the payload as a <script type="application/json"> DOM element instead.  The browser
// never executes application/json content as JavaScript, so no RequireJS error can occur.
// The AMD module reads and JSON.parse()s the element at runtime.  js_call_amd() is called
// with an empty args array so it only boots the module with no inline data.
echo '<script type="application/json" id="qb-init-data">' . $jspayload . '</script>';

$PAGE->requires->js_call_amd('local_rtocompliance/qualbuilder_edit', 'init', []);
?>

<?php echo $OUTPUT->footer(); ?>
