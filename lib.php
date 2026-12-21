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
 * RTO Compliance plugin — lib.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();
// FIX-LIB-DOUBLE-LOAD (v5.9.55): Guard against lib.php being loaded twice on symlinked
// Moodle installs (confirmed root cause of a 4-week HTTP 500 on soa_issue.php and
// support.php at a customer Moodle installation).
//
// THE PROBLEM:
// settings.php line 5 uses: require_once($CFG->dirroot . '/local/rtocompliance/lib.php')
// soa_issue.php line 47 uses: require_once(__DIR__ . '/lib.php')
// support.php (and other admin pages) follow the same __DIR__ pattern.
//
// On a Moodle install with symlinked directories (e.g. the Moodle webroot is a symlink),
// $CFG->dirroot and __DIR__ resolve to DIFFERENT PATH STRINGS even though they point to
// the same physical file. PHP's require_once uses the literal path string as its cache key,
// NOT the real/resolved path, so it cannot detect the duplicate → lib.php executes a second
// time → PHP fatal "Cannot redeclare function local_rtocompliance_extend_navigation_frontpage"
// (first function in the file) → blank HTTP 500 with empty body.
//
// THE TIMING:
// 1. soa_issue.php line 47: require_once(__DIR__ . '/lib.php')  → first load, all functions defined
// 2. admin_externalpage_setup() processes the admin tree, which triggers settings.php
// 3. settings.php line 5: require_once($CFG->dirroot . '/local/rtocompliance/lib.php')
// → PHP sees a DIFFERENT path string → tries to execute lib.php again → fatal
//
// THE FIX:
// Define a constant on first load. Any subsequent require_once that PHP does not detect
// as a duplicate (because the path string differs) will still reach this guard, see the
// constant is already defined, and return immediately — preventing any function redeclaration.
if (defined('LOCAL_RTOCOMPLIANCE_LIB_LOADED')) {
    return;
}
define('LOCAL_RTOCOMPLIANCE_LIB_LOADED', true);

function local_rtocompliance_extend_navigation_frontpage(navigation_node $frontpage) {
    if (has_capability('local/rtocompliance:manage', context_system::instance())) {
        $frontpage->add(
            get_string('pluginname', 'local_rtocompliance'),
            new moodle_url('/local/rtocompliance/index.php'),
            navigation_node::TYPE_CUSTOM,
            null,
            null,
            new pix_icon('i/settings', '')
        );
    }
}

function local_rtocompliance_extend_settings_navigation($settingsnav, $context) {
    global $PAGE;

    if ($PAGE->context->contextlevel != CONTEXT_SYSTEM) {
        return;
    }

    if (!has_capability('local/rtocompliance:manage', context_system::instance())) {
        return;
    }

    // Ensure the body always carries the path-local-rtocompliance class on RTOC admin pages.
    // admin_externalpage_setup() sets pagetype to 'admin-setting-local_rtocompliance_*', so
    // Moodle generates a body class like 'page-type-admin-setting-...' instead of the
    // URL-derived 'path-local-rtocompliance-*'. All styles.css rules are scoped to
    // [class*="path-local-rtocompliance"], so without this explicit add_body_class() call
    // the entire stylesheet is silently ignored on admin pages (selectors never match).
    // See the PAGE-URL-GUARD note in classes/hook/before_footer_html_generation.php:
    // empty($PAGE->url) is always true because moodle_page has no __isset().
    //
    // v6.3.32: DELIBERATELY LEFT INERT - do not "fix" this without reading the note.
    //
    // The guard above used to be empty($PAGE->url), which is always true (see the
    // PAGE-URL-GUARD note in classes/hook/before_footer_html_generation.php), so this
    // line has never run and the body class has never been added here. Correcting the
    // guard made it run, and measurement showed the class then appeared on
    // students.php, certificates.php, trainers.php, usi_settings.php, alerts.php,
    // qualbuilder.php and index.php, where it is absent today.
    //
    // That is NOT a safe change to make in passing. Effectively the whole of
    // styles.css is scoped to [class*="path-local-rtocompliance"] - about 1600 of its
    // rules - so adding the class applies ~1600 currently-dormant rules to every admin
    // page at once: the nav header, cards, tables and buttons. styles.css says so
    // itself at the top of section 0, and ships unscoped "safety net" rules precisely
    // because the scoped ones do not match on admin_externalpage_setup() pages.
    //
    // Restoring the class is probably right, and it is what the comment below always
    // intended - but it is a whole-of-UI visual change that has to be looked at on a
    // real site, page by page, and it has nothing to do with username search. It is
    // raised as its own item rather than smuggled into this release. Until then this
    // matches v6.3.31 behaviour exactly: the class comes only from the 33 pages that
    // call add_body_class() themselves, at the top of the file, before the header.
    //
    // If it is enabled later, the STATE_BEFORE_HEADER check must stay: Moodle builds
    // the settings navigation during rendering on some layouts, and add_body_class()
    // throws a coding exception once output has started.
    if (false) {
        $PAGE->add_body_class('path-local-rtocompliance');
    }

    if ($settingnode = $settingsnav->find('root', navigation_node::TYPE_SITE_ADMIN)) {
        $node = $settingnode->add(
            get_string('pluginname', 'local_rtocompliance'),
            new moodle_url('/local/rtocompliance/index.php'),
            navigation_node::TYPE_CONTAINER,
            null,
            'rtocompliance',
            new pix_icon('i/settings', '')
        );

        $menuitems = [
            ['getting_started', 'index.php'],
            ['qualificationbuilder', 'qualbuilder.php'],
            ['student_results', 'qualbuilder_results.php'],
            ['student_records', 'students.php'],
            ['certificates', 'certificates.php'],
            ['cert_templates', 'cert_templates.php'],
            ['cert_test_link', 'cert_test.php'],
            ['trainers', 'trainers.php'],
            ['supervision_log', 'supervision.php'],
            ['natexport', 'natexport.php'],
            ['surveys', 'surveys.php'],
            ['complaints_appeals', 'complaints.php'],
            ['validation', 'validation.php'],
            ['tas', 'tas.php'],
            ['thirdparty', 'thirdparty.php'],
            ['governance', 'governance.php'],
            ['rpl_credit', 'rpl.php'],
            ['risk_management', 'risk.php'],
            ['feeprotection', 'feeprotection.php'],
            ['insurance', 'insurance.php'],
            ['transitions', 'transitions.php'],
            ['testdata', 'test_data.php'],
            ['support_internal', 'support.php'],
            ['support', 'https://lms-labs.com/docs/rto-compliance'],
            ['dataimport', 'data_import.php'],
        ];

        foreach ($menuitems as $item) {
            $stringkey = $item[0];
            $urlpath = $item[1];

            if (strpos($urlpath, 'http') === 0) {
                $url = new moodle_url($urlpath);
            } else {
                $url = new moodle_url('/local/rtocompliance/' . $urlpath);
            }
            $node->add(
                get_string($stringkey, 'local_rtocompliance'),
                $url,
                navigation_node::TYPE_SETTING
            );
        }
    }
}

function local_rtocompliance_pluginfile($course, $birecordorcm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel !== CONTEXT_SYSTEM) {
        return false;
    }
    require_login();

    // CERT-TEMPLATE-BUILDER (v4.2.40) — background + per-field images use
    // the managecerttemplates capability instead of the broader manage cap.
    // CERT-TEMPLATE-BUILDER-PRO (v4.2.43) — added 'rto_branding' filearea
    // for the system-wide RTO logo + CEO signature uploaded via the new
    // RTO Branding panel.  Same managecerttemplates capability gates it.
    // FIX-EDITOR-BRANDING-SERVE (v5.9.409): the certificate editor paints the RTO
    // branding assets in the canvas as <img src="pluginfile…"> URLs. Those assets
    // are uploaded via RTO Settings / Certificate Settings, which store them in
    // admin_setting_configstoredfile fileareas ('logo', 'nrt_logo_file', etc.) —
    // NONE of which this handler served, so every branding <img> 404'd and showed
    // an empty box (while the PDF, which reads the file off disk, rendered fine).
    // Serving them here (system context, managecerttemplates cap) makes the editor
    // canvas match the issued certificate.
    $brandingsettingareas = [
        'logo', 'nrt_logo_file', 'aqf_logo_file', 'organisation_seal_file',
        'compliance_logo_1', 'compliance_logo_2', 'ceo_signature_file',
        'secondary_logo', 'cert_background_file',
    ];
    $tmplareas = array_merge(['cert_template_bg', 'cert_template_image', 'rto_branding'], $brandingsettingareas);
    if (in_array($filearea, $tmplareas, true)) {
        require_capability('local/rtocompliance:managecerttemplates', $context);
    } else {
        // RPL-CT-EVIDENCE-UPLOAD (v5.9.410): 'rpl_evidence' (RPL evidence portfolio)
        // and 'ct_sourcecert' (credit-transfer source certificate/transcript from the
        // issuing RTO) are uploaded on the RPL & Credit Transfer register. Both hold
        // student assessment evidence, so they are gated by the general manage cap
        // (the register page itself is an admin_externalpage).
        $allowedareas = ['consultation_evidence', 'trainer_evidence', 'trainer_voccomp_evidence',
            'supervision_evidence', 'certificate9b', 'rpl_evidence', 'ct_sourcecert'];
        if (!in_array($filearea, $allowedareas, true)) {
            return false;
        }
        require_capability('local/rtocompliance:manage', $context);
    }

    $itemid = array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'local_rtocompliance', $filearea, $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }

    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * RPL-CT-EVIDENCE-UPLOAD (v5.9.410) — save one or more uploaded evidence files
 * (from a plain multipart <input type="file" multiple name="...[]">) into a
 * system-context filearea keyed by the RPL/CT record id. Used for both RPL
 * evidence ('rpl_evidence') and the credit-transfer source certificate
 * ('ct_sourcecert'). Mirrors the plugin's existing $_FILES-based upload style
 * (cert_template::save_branding_file) rather than the heavier form filemanager.
 *
 * @param int    $rplid     RPL/CT record id (used as the file itemid)
 * @param string $filearea  'rpl_evidence' | 'ct_sourcecert'
 * @param string $inputname the $_FILES key (the input's name without [])
 * @return int number of files stored
 */
function local_rtocompliance_save_rpl_evidence_files(int $rplid, string $filearea, string $inputname): int {
    if ($rplid <= 0 || empty($_FILES[$inputname]) || !is_array($_FILES[$inputname]['name'])) {
        return 0;
    }
    $allowedareas = ['rpl_evidence', 'ct_sourcecert'];
    if (!in_array($filearea, $allowedareas, true)) {
        return 0;
    }
    // Accept the document types RTOs actually receive as evidence.
    $allowedext = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx',
        'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'rtf', 'odt', 'heic'];
    $maxbytes = 20 * 1024 * 1024; // 20 MB per file.
    $fs = get_file_storage();
    $contextid = \context_system::instance()->id;
    $saved = 0;
    $names = $_FILES[$inputname]['name'];
    foreach ($names as $i => $origname) {
        if (empty($origname) || !empty($_FILES[$inputname]['error'][$i])) {
            continue;
        }
        $tmp = $_FILES[$inputname]['tmp_name'][$i] ?? '';
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            continue;
        }
        if ((int) ($_FILES[$inputname]['size'][$i] ?? 0) > $maxbytes) {
            continue;
        }
        $clean = clean_param($origname, PARAM_FILE);
        if ($clean === '') {
            continue;
        }
        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedext, true)) {
            continue;
        }
        // Avoid overwriting an existing same-named file — suffix a counter.
        $storename = $clean;
        $n = 1;
        while ($fs->file_exists($contextid, 'local_rtocompliance', $filearea, $rplid, '/', $storename)) {
            $base = pathinfo($clean, PATHINFO_FILENAME);
            $storename = $base . '_' . $n . ($ext !== '' ? '.' . $ext : '');
            $n++;
        }
        $filerecord = (object) [
            'contextid' => $contextid,
            'component' => 'local_rtocompliance',
            'filearea'  => $filearea,
            'itemid'    => $rplid,
            'filepath'  => '/',
            'filename'  => $storename,
        ];
        try {
            $fs->create_file_from_pathname($filerecord, $tmp);
            $saved++;
        } catch (\Throwable $e) {
            debugging('RPL evidence upload failed for ' . $clean . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
    return $saved;
}

/**
 * RPL-CT-EVIDENCE-UPLOAD (v5.9.410) — return the stored evidence files for an
 * RPL/CT record, each as ['filename','url','size'] ready to list on the form.
 *
 * @param int    $rplid
 * @param string $filearea 'rpl_evidence' | 'ct_sourcecert'
 * @return array<int, array{filename:string,url:string,size:int}>
 */
function local_rtocompliance_get_rpl_evidence_files(int $rplid, string $filearea): array {
    if ($rplid <= 0) {
        return [];
    }
    $fs = get_file_storage();
    $contextid = \context_system::instance()->id;
    $files = $fs->get_area_files(
        $contextid,
        'local_rtocompliance',
        $filearea,
        $rplid,
        'filename',
        false
    );
    $out = [];
    foreach ($files as $f) {
        if ($f->is_directory()) {
            continue;
        }
        $url = \moodle_url::make_pluginfile_url(
            $f->get_contextid(),
            $f->get_component(),
            $f->get_filearea(),
            $f->get_itemid(),
            $f->get_filepath(),
            $f->get_filename()
        );
        $out[] = [
            'filename' => $f->get_filename(),
            'url'      => $url->out(false),
            'size'     => (int) $f->get_filesize(),
        ];
    }
    return $out;
}

/**
 * RPL-CT-EVIDENCE-UPLOAD (v5.9.410) — delete one stored evidence file by name.
 *
 * @param int    $rplid
 * @param string $filearea 'rpl_evidence' | 'ct_sourcecert'
 * @param string $filename
 * @return bool
 */
function local_rtocompliance_delete_rpl_evidence_file(int $rplid, string $filearea, string $filename): bool {
    if ($rplid <= 0 || $filename === '') {
        return false;
    }
    $allowedareas = ['rpl_evidence', 'ct_sourcecert'];
    if (!in_array($filearea, $allowedareas, true)) {
        return false;
    }
    $fs = get_file_storage();
    $contextid = \context_system::instance()->id;
    $file = $fs->get_file(
        $contextid,
        'local_rtocompliance',
        $filearea,
        $rplid,
        '/',
        clean_param($filename, PARAM_FILE)
    );
    if ($file && !$file->is_directory()) {
        $file->delete();
        return true;
    }
    return false;
}

function local_rtocompliance_extend_navigation_course($navigation, $course, $context) {
    if (has_capability('local/rtocompliance:manage', $context)) {
        $navigation->add(
            get_string('rtocompliance_settings', 'local_rtocompliance'),
            new moodle_url('/local/rtocompliance/course_settings.php', ['id' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'rtocompliance_course_settings',
            new pix_icon('i/settings', '')
        );
    }
}

/**
 * Inject the sidebar HTML exactly once per request, regardless of which code path fires.
 *
 * Both the legacy local_rtocompliance_before_footer() callback and the Moodle 4.3+ Hook
 * callback in classes/hook/before_footer_html_generation.php call this helper.
 * The static $injected guard ensures the sidebar is never duplicated when both paths run
 * on the same request (e.g. Moodle 5.0+ where legacy callbacks and hooks both fire).
 *
 * @return string  Sidebar HTML on first call; empty string on subsequent calls.
 */
function local_rtocompliance_inject_sidebar_once(): string {
    static $injected = false;
    if ($injected) {
        return '';
    }
    $injected = true;
    return local_rtocompliance_render_sidebar();
}

// NOTE (v5.9.341 HOOK-MIGRATION): the legacy local_rtocompliance_before_footer()
// callback was removed. It duplicated the tablesorter.js + tables.js injection that
// classes/hook/before_footer_html_generation.php already performs via the
// \core\hook\output\before_footer_html_generation hook (registered in db/hooks.php).
// The hook fires on every supported branch (Moodle 4.4+), so the legacy callback only
// ever double-injected the same <script> tags and raised the "should be migrated to
// hook" debug notice on 4.4/4.5. All footer injection now lives in the hook class.

/**
 * Render the RTO Compliance navigation header bar.
 * Provides consistent navigation across all plugin pages.
 *
 * @param string $currentpage The current page title
 * @param string|null $parentpage Optional parent page for breadcrumb
 * @param string|null $parenturl Optional parent page URL
 * @param mixed $helpanchor
 * @return string HTML for the navigation header
 */
function local_rtocompliance_render_nav_header($currentpage, $parentpage = null, $parenturl = null, $helpanchor = '') {
    global $PAGE, $OUTPUT;

    // NOTE: Do NOT call $PAGE->requires->css() here - it crashes after header output
    // CSS is automatically loaded by Moodle from styles.css in the plugin folder

    // Build the sidebar HTML directly (server-side flex layout approach v3.8.67).
    // The sidebar is rendered as a flex sibling of the content — no JS positioning needed.
    // inject_sidebar_once() is no longer called here; sidebar renders unconditionally.
    $sidebarhtml = local_rtocompliance_render_sidebar();

    $dashboardurl = new moodle_url('/local/rtocompliance/index.php');
    $isdashboard = ($PAGE->url->compare($dashboardurl, URL_MATCH_BASE));

    // Open the two-column flex layout wrapper.
    // rtoc-layout-wrap and rtoc-main-content are intentionally left UNCLOSED here.
    // The browser auto-closes them when #region-main ends — this produces valid layout.
    $wrap = html_writer::start_div('rtoc-layout-wrap') . $sidebarhtml . html_writer::start_div('rtoc-main-content');

    // Dashboard: no breadcrumb header — just open the layout and return.
    if ($isdashboard) {
        return $wrap;
    }

    $supporturl = new moodle_url('/local/rtocompliance/support.php');
    $data = [
        'dashboardurl' => $dashboardurl->out(false),
        'hasparent' => ($parentpage && $parenturl),
        'parenturl' => (string)$parenturl,
        'parentpage' => (string)$parentpage,
        'currentpage' => (string)$currentpage,
        // FAQ link — on every page so users are always one click from the 100-question FAQ.
        'faqurl' => (new moodle_url('/local/rtocompliance/faq.php'))->out(false),
        'helpurl' => $supporturl->out(false) . ($helpanchor ? '#' . $helpanchor : ''),
    ];
    $html = $wrap . $OUTPUT->render_from_template('local_rtocompliance/lib_nav_header', $data);

    // PAGE HELP CARD (v5.9.425): a consistent What / Why / How explainer directly under
    // the breadcrumb on every page that has content registered, so a first-time user
    // always lands on the same, easy-to-read orientation card (what the page is, why it
    // matters for compliance, and how to use it).
    $html .= local_rtocompliance_render_help_card(basename($PAGE->url->get_path()));

    return $html;
}

/**
 * PAGE BANNER (v5.9.433) — the standard royal-blue page banner shown at the top of every
 * main page, so every left-menu page opens with the same banner → help-card → content
 * structure. Reuses the existing .compliance-header gradient styling (identical to the
 * pages that already had a banner). The help card auto-positions itself directly below it.
 *
 * @param string $title       page title (plain text)
 * @param string $subtitle    optional one-line subtitle
 * @param string $actionshtml optional pre-built right-aligned action HTML (e.g. an Add button)
 * @return string HTML
 */
function local_rtocompliance_page_banner($title, $subtitle = '', $actionshtml = '') {
    global $OUTPUT;
    return $OUTPUT->render_from_template('local_rtocompliance/lib_page_banner', [
        'title' => (string)$title,
        'hassubtitle' => $subtitle !== '',
        'subtitle' => (string)$subtitle,
        'hasactions' => $actionshtml !== '',
        'actionshtml' => (string)$actionshtml,
    ]);
}

/**
 * PAGE HELP CARD (v5.9.425) — render the consistent What / Why / How orientation card for
 * a page, keyed by its script filename. Returns '' when no content is registered for the
 * page (so pages opt in simply by having a registry entry). Uses pure-CSS radio tabs so it
 * needs no JavaScript and cannot fail after header output.
 *
 * @param string $script e.g. 'qualbuilder.php'
 * @return string HTML (empty if no content)
 */
function local_rtocompliance_render_help_card($script) {
    global $PAGE, $OUTPUT;
    $spec = local_rtocompliance_page_help_content_spec();
    // TAB-AWARE (v5.9.430): the settings page hosts many sections under one script; resolve
    // a section-specific entry (script:section) so each settings tab gets its own card.
    $lookup = $script;
    if ($script === 'plugin_settings.php') {
        $sec = optional_param('section', '', PARAM_ALPHANUMEXT);
        if ($sec !== '' && isset($spec[$script . ':' . $sec])) {
            $lookup = $script . ':' . $sec;
        }
    }
    // Only the entry for this page is resolved from the language file.
    $c = local_rtocompliance_page_help_content_entry($lookup);
    if (empty($c)) {
        return '';
    }
    // RICH CONTENT OVERLAY (v5.9.430): layer page-specific, button-level "how" steps and
    // the top-3 "Key Features" over the base entry without editing the base registry.
    $overlay = local_rtocompliance_page_help_overlay_entry($lookup);
    if (!empty($overlay)) {
        $c = array_merge($c, $overlay);
    }
    // Unique, CSS-safe key per page for the radio group + input ids.
    $key = preg_replace('/[^a-z0-9]+/', '', strtolower(str_replace(['.php', ':'], '', $lookup)));

    // Each panel accepts a short string or an array of bullet points.
    $panel = function ($body) {
        if (is_array($body)) {
            return ['islist' => true, 'items' => array_values(array_map('strval', $body)), 'text' => ''];
        }
        return ['islist' => false, 'items' => [], 'text' => (string)$body];
    };

    // KEY FEATURES (v5.9.430): optional 4th tab highlighting the top time-saving /
    // compliance features of the page as a list. Renders only when the entry supplies a
    // 'features' array (each item: a string, or ['title'=>,'desc'=>]).
    $features = [];
    if (!empty($c['features']) && is_array($c['features'])) {
        foreach ($c['features'] as $feat) {
            if (is_array($feat)) {
                $ft = trim((string)($feat['title'] ?? ''));
                $features[] = ['hastitle' => $ft !== '', 'title' => $ft, 'desc' => trim((string)($feat['desc'] ?? ''))];
            } else {
                $features[] = ['hastitle' => false, 'title' => '', 'desc' => (string)$feat];
            }
        }
    }

    // PAGE HELP CARD (v5.9.429): the standard pill links to the relevant ASQA 2025
    // practice guide when one maps to this page (opens in a new tab). Falls back to a
    // plain pill otherwise.
    $standard = !empty($c['standard']) ? (string)$c['standard'] : '';
    $guideurl = $standard !== '' ? local_rtocompliance_practice_guide_url($lookup) : null;

    // Distinct, relevant icon per page (v5.9.430).
    $iconname = !empty($c['icon']) ? $c['icon'] : local_rtocompliance_help_icon_name($lookup);

    $data = [
        'name' => 'rtochelp-' . $key,
        'iconsvg' => local_rtocompliance_help_icon($iconname),
        'title' => !empty($c['title']) ? (string)$c['title'] : '',
        'hasstandard' => $standard !== '',
        'standard' => $standard,
        'hasguideurl' => !empty($guideurl),
        'guideurl' => (string)$guideurl,
        'what' => $panel($c['what'] ?? ''),
        'why' => $panel($c['why'] ?? ''),
        'how' => $panel($c['how'] ?? ''),
        'hasfeatures' => !empty($features),
        'features' => $features,
    ];
    $h = $OUTPUT->render_from_template('local_rtocompliance/lib_help_card', $data);

    // REORDER (v5.9.430): drop the help card directly BELOW the page's main banner (so the
    // banner stays at the top of the page). Pure DOM move on load; if a page has no banner
    // the card keeps its position under the breadcrumb. Runs once.
    $PAGE->requires->js_call_amd('local_rtocompliance/help_card', 'init');

    return $h;
}

/**
 * PAGE HELP CARD (v5.9.430) — return the inline SVG for a named icon (Lucide-style),
 * wrapped with the .rtoc-help-ic class. Falls back to an info glyph for unknown names.
 *
 * @param string $name
 * @return string
 */
function local_rtocompliance_help_icon($name) {
    $paths = [
        'info'          => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
        'shield'        => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
        'shieldalert'   => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M12 8v4"/><path d="M12 16h.01"/>',
        'users'         => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'user'          => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'book'          => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
        'graduation'    => '<path d="M22 10 12 5 2 10l10 5 10-5Z"/><path d="M6 12v5c0 1.66 2.69 3 6 3s6-1.34 6-3v-5"/>',
        'award'         => '<circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/>',
        'file'          => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8"/><path d="M16 17H8"/>',
        'clipboardcheck' => '<rect width="8" height="4" x="8" y="2" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
        'clipboardlist' => '<rect width="8" height="4" x="8" y="2" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4"/><path d="M12 16h4"/><path d="M8 11h.01"/><path d="M8 16h.01"/>',
        'chart'         => '<line x1="18" x2="18" y1="20" y2="10"/><line x1="12" x2="12" y1="20" y2="4"/><line x1="6" x2="6" y1="20" y2="14"/>',
        'database'      => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/>',
        'upload'        => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/>',
        'download'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>',
        'link'          => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'refresh'       => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
        'badgecheck'    => '<path d="M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76Z"/><path d="m9 12 2 2 4-4"/>',
        'message'       => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'megaphone'     => '<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
        'dollar'        => '<line x1="12" x2="12" y1="2" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
        'umbrella'      => '<path d="M22 12a10.06 10.06 0 0 0-20 0Z"/><path d="M12 12v8a2 2 0 0 0 4 0"/><path d="M12 2v1"/>',
        'briefcase'     => '<rect width="20" height="14" x="2" y="7" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
        'branch'        => '<line x1="6" x2="6" y1="3" y2="15"/><circle cx="18" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M18 9a9 9 0 0 1-9 9"/>',
        'pin'           => '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
        'calendar'      => '<rect width="18" height="18" x="3" y="4" rx="2" ry="2"/><line x1="16" x2="16" y1="2" y2="6"/><line x1="8" x2="8" y1="2" y2="6"/><line x1="3" x2="21" y1="10" y2="10"/>',
        'clock'         => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'bell'          => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'gear'          => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/>',
        'key'           => '<circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/>',
        'sparkles'      => '<path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3z"/>',
        'scroll'        => '<path d="M8 21h12a2 2 0 0 0 2-2v-2H10v2a2 2 0 1 1-4 0V5a2 2 0 1 0-4 0v3h4"/><path d="M19 17V5a2 2 0 0 0-2-2H4"/>',
        'lifebuoy'      => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="4"/><line x1="4.93" x2="9.17" y1="4.93" y2="9.17"/><line x1="14.83" x2="19.07" y1="14.83" y2="19.07"/><line x1="14.83" x2="19.07" y1="9.17" y2="4.93"/><line x1="4.93" x2="9.17" y1="19.07" y2="14.83"/>',
        'send'          => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
        'checkcircle'   => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
        'map'           => '<polygon points="3 6 9 3 15 6 21 3 21 18 15 21 9 18 3 21"/><line x1="9" x2="9" y1="3" y2="18"/><line x1="15" x2="15" y1="6" y2="21"/>',
    ];
    $inner = $paths[$name] ?? $paths['info'];
    // Chip wrapper (styled as the gradient square) with a centred white icon inside.
    return '<span class="rtoc-help-ic"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" '
        . 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $inner . '</svg></span>';
}

/**
 * PAGE HELP CARD (v5.9.430) — map a page (or settings section) to its icon name.
 *
 * @param string $lookup script or 'script:section'
 * @return string icon name
 */
function local_rtocompliance_help_icon_name($lookup) {
    $map = [
        'compliance_health.php' => 'shield',
        'students.php' => 'users', 'student_profile.php' => 'user', 'student_enrolments.php' => 'file',
        'student_support.php' => 'lifebuoy', 'student_support_input.php' => 'lifebuoy',
        'my_profile.php' => 'user', 'mydocs.php' => 'file',
        'qualbuilder.php' => 'graduation', 'qualbuilder_edit.php' => 'graduation', 'qualbuilder_unit.php' => 'graduation',
        'qualbuilder_courses.php' => 'link', 'qualbuilder_validate.php' => 'checkcircle', 'qualbuilder_results.php' => 'chart',
        'course_map.php' => 'map', 'data_import.php' => 'upload', 'nat_validate.php' => 'checkcircle',
        'natexport.php' => 'download', 'reconcile.php' => 'refresh', 'nominalhours_import.php' => 'clock',
        'certificates.php' => 'award', 'cert_templates.php' => 'award', 'cert_template_edit.php' => 'award',
        'cert_test.php' => 'award', 'qual_cert_hub.php' => 'award', 'soa_issue.php' => 'award',
        'issue_certificate.php' => 'award', 'generate_course_certs.php' => 'award', 'generate_qual_certs.php' => 'award',
        'mycerts.php' => 'award', 'email_cert.php' => 'send',
        'trainers.php' => 'users', 'trainer_edit.php' => 'user', 'trainer_dashboard.php' => 'user',
        'trainer_currency.php' => 'clock', 'trainer_voccomp.php' => 'badgecheck',
        'workforce_management.php' => 'users', 'supervision.php' => 'users', 'supervision_edit.php' => 'users',
        'validation.php' => 'clipboardcheck', 'validation_edit.php' => 'clipboardcheck', 'validator_edit.php' => 'user',
        'rpl.php' => 'badgecheck', 'rpl_edit.php' => 'badgecheck',
        'marketing_info.php' => 'megaphone', 'marketing_cards.php' => 'megaphone',
        'complaints.php' => 'message', 'complaint_edit.php' => 'message', 'appeal_edit.php' => 'message',
        'surveys.php' => 'clipboardlist', 'survey_send.php' => 'send', 'survey_responses.php' => 'chart',
        'qi_report.php' => 'chart', 'ai_analysis.php' => 'sparkles', 'ai_usage_report.php' => 'sparkles',
        'governance.php' => 'briefcase', 'governance_edit.php' => 'briefcase',
        'governance_minutes_edit.php' => 'file', 'governance_roles_edit.php' => 'users',
        'risk.php' => 'shieldalert', 'risk_edit.php' => 'shieldalert',
        'feeprotection.php' => 'dollar', 'feeprotection_edit.php' => 'dollar',
        'insurance.php' => 'umbrella', 'insurance_edit.php' => 'umbrella',
        'thirdparty.php' => 'briefcase', 'thirdparty_edit.php' => 'briefcase',
        'transitions.php' => 'branch', 'transition_edit.php' => 'branch',
        'asqa_standards_map.php' => 'checkcircle', 'compliance_map.php' => 'map',
        'tas.php' => 'clipboardlist', 'tas_edit.php' => 'clipboardlist', 'tas_consultation.php' => 'users',
        'usi_settings.php' => 'key', 'deadlines.php' => 'calendar',
        'locations.php' => 'pin', 'location_edit.php' => 'pin',
        'course_settings.php' => 'gear', 'plugin_settings.php' => 'gear',
        'alerts.php' => 'bell', 'auditlog.php' => 'scroll', 'audit.php' => 'scroll',
        'practice_guides.php' => 'book', 'student_declaration_send.php' => 'send',
        'suitability_bulk.php' => 'clipboardcheck', 'suitability_send.php' => 'send', 'suitability_view.php' => 'clipboardcheck',
        // Settings sections
        'plugin_settings.php:local_rtocompliance_settings' => 'briefcase',
        'plugin_settings.php:local_rtocompliance_api' => 'link',
        'plugin_settings.php:local_rtocompliance_certs' => 'award',
        'plugin_settings.php:local_rtocompliance_usi' => 'key',
        'plugin_settings.php:local_rtocompliance_autosurvey' => 'clipboardlist',
        'plugin_settings.php:local_rtocompliance_asqa2025' => 'checkcircle',
        'plugin_settings.php:local_rtocompliance_statefunding' => 'dollar',
        'plugin_settings.php:local_rtocompliance_maintenance' => 'gear',
    ];
    return $map[$lookup] ?? 'info';
}

/**
 * PAGE HELP CARD (v5.9.430) — rich per-page overlay: button-level "how" steps and the
 * top-3 "Key Features" (time-saving / compliance) for each page. Merged over the base
 * entry at render time. Keyed by script (or 'script:section'). Populated per page as the
 * expert-authored content is written; pages without an overlay keep their base how/why
 * and simply do not show the Key Features tab.
 *
 * @return array
 */
function local_rtocompliance_page_help_overlay() {
    static $o = null;
    if ($o !== null) {
        return $o;
    }
    $o = [];
    foreach (array_keys(local_rtocompliance_page_help_overlay_spec()) as $lookup) {
        $o[$lookup] = local_rtocompliance_page_help_overlay_entry($lookup);
    }
    return $o;
}

/**
 * PAGE HELP CARD (6.9.0) — string map for the rich overlay. Each entry is
 * [string-key prefix, number of "how" steps, number of key features]; the text itself lives in
 * the language file as lib_ho_<prefix>_how_<n>, lib_ho_<prefix>_feat_<n>_t and _feat_<n>_d.
 *
 * @return array
 */
function local_rtocompliance_page_help_overlay_spec(): array {
    return [
        'qualbuilder.php' => ['qualbuilder', 6, 3],
        'qualbuilder_results.php' => ['qualbuilder_results', 5, 3],
        'course_map.php' => ['course_map', 5, 3],
        'tas.php' => ['tas', 6, 3],
        'nominalhours_import.php' => ['nominalhours_import', 5, 3],
        'transitions.php' => ['transitions', 3, 3],
        'students.php' => ['students', 6, 3],
        'student_profile.php' => ['student_profile', 5, 3],
        'student_support.php' => ['student_support', 5, 3],
        'marketing_info.php' => ['marketing_info', 5, 3],
        'complaints.php' => ['complaints', 5, 3],
        'suitability_view.php' => ['suitability_view', 6, 3],
        'certificates.php' => ['certificates', 6, 3],
        'cert_templates.php' => ['cert_templates', 6, 3],
        'qual_cert_hub.php' => ['qual_cert_hub', 6, 3],
        'soa_issue.php' => ['soa_issue', 6, 4],
        'rpl.php' => ['rpl', 6, 3],
        'mycerts.php' => ['mycerts', 4, 3],
        'compliance_health.php' => ['compliance_health', 5, 3],
        'trainers.php' => ['trainers', 5, 3],
        'workforce_management.php' => ['workforce_management', 6, 3],
        'validation.php' => ['validation', 5, 3],
        'surveys.php' => ['surveys', 5, 3],
        'nat_validate.php' => ['nat_validate', 5, 3],
        'data_import.php' => ['data_import', 6, 3],
        'natexport.php' => ['natexport', 6, 3],
        'reconcile.php' => ['reconcile', 5, 3],
        'qi_report.php' => ['qi_report', 5, 3],
        'deadlines.php' => ['deadlines', 5, 3],
        'alerts.php' => ['alerts', 4, 3],
        'auditlog.php' => ['auditlog', 3, 3],
        'cert_test.php' => ['cert_test', 5, 3],
        'cert_template_edit.php' => ['cert_template_edit', 6, 4],
        'issue_certificate.php' => ['issue_certificate', 6, 3],
        'email_cert.php' => ['email_cert', 4, 3],
        'generate_course_certs.php' => ['generate_course_certs', 6, 3],
        'generate_qual_certs.php' => ['generate_qual_certs', 5, 4],
        'qualbuilder_edit.php' => ['qualbuilder_edit', 6, 3],
        'qualbuilder_unit.php' => ['qualbuilder_unit', 5, 3],
        'qualbuilder_courses.php' => ['qualbuilder_courses', 6, 3],
        'qualbuilder_validate.php' => ['qualbuilder_validate', 5, 3],
        'tas_edit.php' => ['tas_edit', 5, 3],
        'tas_consultation.php' => ['tas_consultation', 5, 3],
        'trainer_dashboard.php' => ['trainer_dashboard', 4, 3],
        'supervision.php' => ['supervision', 5, 3],
        'trainer_edit.php' => ['trainer_edit', 6, 3],
        'trainer_currency.php' => ['trainer_currency', 6, 3],
        'trainer_voccomp.php' => ['trainer_voccomp', 5, 3],
        'supervision_edit.php' => ['supervision_edit', 6, 3],
        'validation_edit.php' => ['validation_edit', 5, 3],
        'validator_edit.php' => ['validator_edit', 4, 3],
        'student_enrolments.php' => ['student_enrolments', 6, 3],
        'student_support_input.php' => ['student_support_input', 5, 3],
        'my_profile.php' => ['my_profile', 4, 3],
        'mydocs.php' => ['mydocs', 5, 3],
        'marketing_cards.php' => ['marketing_cards', 5, 3],
        'suitability_bulk.php' => ['suitability_bulk', 4, 3],
        'suitability_send.php' => ['suitability_send', 6, 3],
        'student_declaration_send.php' => ['student_declaration_send', 3, 3],
        'governance.php' => ['governance', 5, 3],
        'risk.php' => ['risk', 6, 3],
        'feeprotection.php' => ['feeprotection', 4, 3],
        'insurance.php' => ['insurance', 5, 3],
        'thirdparty.php' => ['thirdparty', 4, 3],
        'governance_edit.php' => ['governance_edit', 6, 3],
        'risk_edit.php' => ['risk_edit', 5, 3],
        'feeprotection_edit.php' => ['feeprotection_edit', 5, 3],
        'insurance_edit.php' => ['insurance_edit', 6, 3],
        'thirdparty_edit.php' => ['thirdparty_edit', 5, 3],
        'transition_edit.php' => ['transition_edit', 5, 3],
        'location_edit.php' => ['location_edit', 7, 3],
        'rpl_edit.php' => ['rpl_edit', 6, 3],
        'complaint_edit.php' => ['complaint_edit', 5, 3],
        'appeal_edit.php' => ['appeal_edit', 6, 3],
        'improvement_edit.php' => ['improvement_edit', 5, 3],
        'survey_send.php' => ['survey_send', 4, 3],
        'survey_responses.php' => ['survey_responses', 4, 3],
        'ai_analysis.php' => ['ai_analysis', 5, 3],
        'ai_usage_report.php' => ['ai_usage_report', 4, 3],
        'asqa_standards_map.php' => ['asqa_standards_map', 4, 3],
        'locations.php' => ['locations', 5, 3],
        'course_settings.php' => ['course_settings', 5, 3],
        'compliance_map.php' => ['compliance_map', 3, 3],
        'practice_guides.php' => ['practice_guides', 4, 3],
        'governance_minutes_edit.php' => ['governance_minutes_edit', 5, 3],
        'governance_roles_edit.php' => ['governance_roles_edit', 5, 3],
        'usi_settings.php' => ['usi_settings', 5, 0],
        'plugin_settings.php' => ['plugin_settings', 5, 0],
        'audit.php' => ['audit', 4, 0],
    ];
}

/**
 * PAGE HELP CARD (6.9.0) — resolve the overlay entry for one page from the language file.
 *
 * @param string $lookup script or 'script:section'
 * @return array|null ['how' => string[], 'features' => array[]] or null when not registered
 */
function local_rtocompliance_page_help_overlay_entry(string $lookup): ?array {
    $spec = local_rtocompliance_page_help_overlay_spec();
    if (!isset($spec[$lookup])) {
        return null;
    }
    [$p, $hows, $feats] = $spec[$lookup];
    $entry = [];
    if ($hows > 0) {
        $entry['how'] = [];
        for ($i = 1; $i <= $hows; $i++) {
            $entry['how'][] = get_string('lib_ho_' . $p . '_how_' . $i, 'local_rtocompliance');
        }
    }
    if ($feats > 0) {
        $entry['features'] = [];
        for ($i = 1; $i <= $feats; $i++) {
            $entry['features'][] = [
                'title' => get_string('lib_ho_' . $p . '_feat_' . $i . '_t', 'local_rtocompliance'),
                'desc' => get_string('lib_ho_' . $p . '_feat_' . $i . '_d', 'local_rtocompliance'),
            ];
        }
    }
    return $entry;
}

/**
 * PAGE HELP CARD (v5.9.429) — map a page to the most relevant ASQA 2025 practice guide,
 * so the standard pill on the help card links straight to the official guidance. Returns
 * the full URL, or null when no single guide clearly fits the page (the pill then stays a
 * plain label). URLs are the official asqa.gov.au 2025-Standards practice-guide pages,
 * the same set referenced by the plugin's Practice Guides page.
 *
 * @param string $script e.g. 'rpl.php'
 * @return string|null
 */
/**
 * CERT-ORIENTATION-FILTER (v6.2.6): return the page orientation codes the RTO has
 * chosen to work with, from the cert_allowed_orientations multicheckbox setting.
 * Always returns a non-empty subset of ['L','P'] — if the setting is unset, empty, or
 * corrupt, it falls back to BOTH so nothing is ever hidden by accident.
 *
 * @return string[] e.g. ['L','P'], ['P'] or ['L']
 */
function local_rtocompliance_cert_allowed_orientations(): array {
    $raw = get_config('local_rtocompliance', 'cert_allowed_orientations');
    if ($raw === false || $raw === null || $raw === '') {
        return ['L', 'P'];
    }
    // Configmulticheckbox stores a comma-separated list of the ticked keys.
    $picked = array_values(array_intersect(['L', 'P'], array_map('trim', explode(',', $raw))));
    return empty($picked) ? ['L', 'P'] : $picked;
}

/**
 * CERT-HEADER-THEME-COLOUR (v6.2.8): resolve the Moodle site's THEME PRIMARY (brand)
 * colour as a #rrggbb hex string, so certificate table headers (Record of Results,
 * Statement of Attainment) can match the site. Boost-derived themes expose this as the
 * theme 'brandcolor' setting; we check the active theme, then walk its parent chain, then
 * fall back to the Boost default. Always returns a valid #hex.
 *
 * @return string e.g. '#0f6cbf'
 */
function local_rtocompliance_site_primary_colour(): string {
    global $CFG, $PAGE;
    $candidates = [];
    try {
        if (!empty($PAGE->theme->name)) {
            $candidates[] = $PAGE->theme->name;
        }
    } catch (\Throwable $e) {
        // $PAGE->theme may not be initialised in some contexts (e.g. CLI/cron) — ignore.
    }
    if (!empty($CFG->theme)) {
        $candidates[] = $CFG->theme;
    }
    if (empty($candidates)) {
        $candidates[] = 'boost';
    }

    // Expand each candidate with its parent themes so a child theme inherits the parent brand.
    $themes = [];
    foreach ($candidates as $t) {
        $themes[] = $t;
        try {
            $tc = \theme_config::load($t);
            if (!empty($tc->parents) && is_array($tc->parents)) {
                foreach ($tc->parents as $p) {
                    $themes[] = $p;
                }
            }
        } catch (\Throwable $e) {
            // Unknown/broken theme name — skip parent expansion.
        }
    }
    $themes[] = 'boost';
    $themes = array_values(array_unique($themes));

    $keys = ['brandcolor', 'brandcolour', 'primarycolor', 'primarycolour', 'primary'];
    foreach ($themes as $t) {
        foreach ($keys as $k) {
            $v = get_config('theme_' . $t, $k);
            if (is_string($v) && $v !== '' && $v[0] === '#' && preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
                return $v;
            }
        }
    }
    return '#0f6cbf'; // Moodle Boost default primary.
}

/**
 * CERT-HEADER-THEME-COLOUR (v6.2.8): the colour to fill certificate table header bars with.
 * By default (and when the 'certheader_use_theme' setting is on or unset) this is the live
 * site theme primary colour, so headers track the site. If the admin has switched that
 * setting OFF, the explicit 'certheadercolour' custom value is used instead.
 *
 * @return string #rrggbb
 */
function local_rtocompliance_cert_header_colour(): string {
    $usetheme = get_config('local_rtocompliance', 'certheader_use_theme');
    // Unset (false) or '1' => use the site theme colour; only an explicit '0' means custom.
    if ((string) $usetheme !== '0') {
        $c = local_rtocompliance_site_primary_colour();
    } else {
        $c = (string) get_config('local_rtocompliance', 'certheadercolour');
        if (!($c !== '' && $c[0] === '#' && preg_match('/^#[0-9a-fA-F]{6}$/', $c))) {
            $c = local_rtocompliance_site_primary_colour();
        }
    }
    // HEADER-LEGIBILITY (v6.2.91): the units-table header bar prints WHITE heading text, so its
    // fill MUST be dark enough for that to read. Some themes (incl. academi) report a near-white
    // brand/primary colour, which made the header render as an invisible white bar on the issued
    // certificate. If the resolved colour is white / very light, fall back to the Moodle Boost
    // primary blue so the header is always visible. An admin can still set an explicit dark colour
    // in Certificate Settings.
    if (local_rtocompliance_colour_is_light($c)) {
        $c = '#0f6cbf';
    }
    return $c;
}

/**
 * CERT-TABLE-HEADINGS (v6.3.20): the column heading wording used on the certificate tables —
 * the student details table and the units / Record of Results tables. Every heading has an
 * ASQA-conventional default; an RTO that uses different terminology (e.g. "COMPETENCY CODE"
 * instead of "UNIT CODE", or "OUTCOME" instead of "RESULT") overrides any of them in
 * Certificate Settings. An individual certificate template may override again per table
 * field, in the certificate template editor.
 *
 * Slot keys: code, title, date, result, enroldate, completiondate, student, usi, qual.
 *
 * @return array<string,string> slot => heading text (admin override, or the default)
 */
function local_rtocompliance_cert_table_headings(): array {
    $defaults = local_rtocompliance_cert_table_heading_defaults();
    $out = [];
    foreach ($defaults as $slot => $default) {
        $custom = trim((string) get_config('local_rtocompliance', 'certtablehead_' . $slot));
        $out[$slot] = ($custom !== '') ? $custom : $default;
    }
    return $out;
}

/**
 * CERT-TABLE-HEADINGS (v6.3.20): the built-in ASQA-conventional heading for each table column
 * slot. Used as the fallback when neither the template field nor the admin setting supplies
 * wording, and as the placeholder text shown in the settings + editor inputs.
 *
 * @return array<string,string> slot => default heading text
 */
function local_rtocompliance_cert_table_heading_defaults(): array {
    return [
        'code'           => get_string('lib_certhead_code', 'local_rtocompliance'),
        'title'          => get_string('lib_certhead_title', 'local_rtocompliance'),
        'date'           => get_string('lib_certhead_date', 'local_rtocompliance'),
        'result'         => get_string('lib_certhead_result', 'local_rtocompliance'),
        'enroldate'      => get_string('lib_certhead_enroldate', 'local_rtocompliance'),
        'completiondate' => get_string('lib_certhead_completiondate', 'local_rtocompliance'),
        'student'        => get_string('lib_certhead_student', 'local_rtocompliance'),
        'usi'            => get_string('lib_certhead_usi', 'local_rtocompliance'),
        'qual'           => get_string('lib_certhead_qual', 'local_rtocompliance'),
    ];
}

/**
 * HEADER-LEGIBILITY (v6.2.91): is this #rrggbb colour too light to carry white text? Used to keep
 * the certificate table header bar (which prints white headings) legible.
 *
 * @param  string $hex  #rrggbb
 * @return bool  true when the colour is light enough that white text would be illegible on it
 */
function local_rtocompliance_colour_is_light(string $hex): bool {
    if (!preg_match('/^#([0-9a-fA-F]{2})([0-9a-fA-F]{2})([0-9a-fA-F]{2})$/', $hex, $m)) {
        return false;
    }
    $r = hexdec($m[1]);
    $g = hexdec($m[2]);
    $b = hexdec($m[3]);
    // Relative luminance (sRGB approximation, 0..1). Above ~0.72 is too light for white text.
    $lum = (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255;
    return $lum > 0.72;
}

/**
 * USI-VERIFIED-SEMANTICS (v6.2.8): the single source of truth for "is this student's USI
 * actually verified?". A USI counts as verified ONLY when its status is STATUS_VERIFIED (1) —
 * i.e. confirmed against the national USI Registry (usi.gov.au). Every other value is NOT
 * verified: 0 = never attempted, 2 = failed, 3 = pending/stuck (transient error, awaiting
 * retry), 4 = manual review. Historically the code tested this field with truthy/`!empty`
 * checks, which wrongly treated pending (3) as verified and overstated verification in
 * compliance reports, CSV exports and certificate-issuance gates. Route every "is verified"
 * decision through this helper so the semantics can never drift again.
 *
 * @param mixed $usiverified the raw usiverified column value (int|string|null)
 * @return bool true only when the USI is confirmed-verified
 */
function local_rtocompliance_usi_is_verified($usiverified): bool {
    return (int) $usiverified === \local_rtocompliance\usi\usi_verification_service::STATUS_VERIFIED;
}

/**
 * USI-PREFLIGHT (v6.3.13) — the certificate types that cannot be issued without a
 * VERIFIED USI.  Single source of truth, mirrored by the runtime gate inside
 * local_rtocompliance_programmatic_issue_cert().  'completion' is deliberately absent:
 * a Completion Certificate for a non-accredited course is not AQF certification.
 *
 * @return string[]
 */
function local_rtocompliance_usi_gated_certtypes(): array {
    return ['testamur', 'record', 'statement'];
}

/**
 * USI-PREFLIGHT (v6.3.13) — does this set of certificate types require a verified USI?
 *
 * @param string[] $certtypes
 * @return bool
 */
function local_rtocompliance_usi_certtypes_are_gated(array $certtypes): bool {
    return !empty(array_intersect($certtypes, local_rtocompliance_usi_gated_certtypes()));
}

/**
 * USI-PREFLIGHT (v6.3.13) — batched USI issuance status for a list of Moodle user ids.
 *
 * Answers, for every student in one query, the question the generation pages previously
 * never asked: "would the USI gate refuse this student?"  Before this existed the admin
 * could tick a student with no USI, confirm a credit charge, and get a silent no-op —
 * the refusal happened server-side with nothing on screen to explain it.
 *
 * @param  int[] $userids Moodle user ids
 * @return array userid => ['usi'=>string,'status'=>string,'canissue'=>bool,'label'=>string,'reason'=>string]
 */
function local_rtocompliance_usi_issue_status_map(array $userids): array {
    global $DB;

    $out     = [];
    $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
    if (empty($userids)) {
        return $out;
    }

    // Default for anyone with no local_rtocompliance_students row at all.
    foreach ($userids as $uid) {
        $out[$uid] = [
            'usi'      => '',
            'status'   => 'norecord',
            'canissue' => false,
            'label'    => get_string('lib_usi_norecord', 'local_rtocompliance'),
            'reason'   => get_string('lib_usi_norecord_reason', 'local_rtocompliance'),
        ];
    }

    [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'usipf');
    // DUPLICATE-ROW SAFETY: install.xml declares userid as a foreign-unique key, so this
    // should be unreachable. It is defence in depth for a site whose index was lost in a
    // hand-run migration: without it, the answer would be whichever row the DB happened to
    // return last, while the runtime gate's get_record() takes the first and emits a
    // debugging warning — two different answers to the same question, which is precisely
    // the class of drift this release exists to remove.
    $rows = $DB->get_records_select(
        'local_rtocompliance_students',
        "userid $insql",
        $params,
        'userid ASC, id ASC',
        'id, userid, usi, usiverified, usiexempt, usiexemptreason'
    );

    $seen = [];
    foreach ($rows as $r) {
        $uid = (int) $r->userid;
        if (isset($seen[$uid])) {
            // Second row for the same user: hold them rather than guess which USI is real.
            $out[$uid] = [
                'usi'      => '',
                'status'   => 'ambiguous',
                'canissue' => false,
                'label'    => get_string('lib_usi_ambiguous', 'local_rtocompliance'),
                'reason'   => get_string('lib_usi_ambiguous_reason', 'local_rtocompliance'),
            ];
            continue;
        }
        $seen[$uid] = true;
        $usi = trim((string) ($r->usi ?? ''));
        // USI-EXEMPTION (v6.3.19): the USI Registrar exempts a student who completes all
        // of their study outside Australia from holding a USI. An exemption recorded on the
        // student's profile clears the gate; a USI on file still wins if one exists and is
        // verified, so an exemption recorded in error never suppresses a real USI.
        $isexempt = !empty($r->usiexempt);
        if ($isexempt && ($usi === '' || !local_rtocompliance_usi_is_verified($r->usiverified))) {
            $out[$uid] = [
                'usi'      => $usi,
                'status'   => 'exempt',
                'canissue' => true,
                'label'    => get_string('lib_usi_exempt', 'local_rtocompliance'),
                'reason'   => trim((string) ($r->usiexemptreason ?? '')) !== ''
                    ? trim((string) $r->usiexemptreason)
                    : get_string('lib_usi_exempt_reason', 'local_rtocompliance'),
            ];
            continue;
        }
        if ($usi === '') {
            $out[$uid] = [
                'usi'      => '',
                'status'   => 'missing',
                'canissue' => false,
                'label'    => get_string('lib_usi_missing', 'local_rtocompliance'),
                'reason'   => get_string('lib_usi_missing_reason', 'local_rtocompliance'),
            ];
        } else if (!local_rtocompliance_usi_is_verified($r->usiverified)) {
            $out[$uid] = [
                'usi'      => $usi,
                'status'   => 'unverified',
                'canissue' => false,
                'label'    => get_string('lib_usi_unverified', 'local_rtocompliance'),
                'reason'   => get_string('lib_usi_unverified_reason', 'local_rtocompliance'),
            ];
        } else {
            $out[$uid] = [
                'usi'      => $usi,
                'status'   => 'verified',
                'canissue' => true,
                'label'    => get_string('lib_usi_verified', 'local_rtocompliance'),
                'reason'   => '',
            ];
        }
    }

    return $out;
}

/**
 * USI-PREFLIGHT (v6.3.13) — render a USI status badge for a generation worklist row.
 *
 * @param  array $st one entry from local_rtocompliance_usi_issue_status_map()
 * @return string HTML
 */
function local_rtocompliance_usi_status_badge(array $st): string {
    $map = [
        'verified'   => 'lib_usi_verified',
        'exempt'     => 'lib_usi_exempt',
        'unverified' => 'lib_usi_unverified',
        'missing'    => 'lib_usi_missing',
        'norecord'   => 'lib_usi_norecord',
        'ambiguous'  => 'lib_usi_ambiguous',
    ];
    $key = isset($st['status'], $map[$st['status']]) ? $st['status'] : 'norecord';

    $html = html_writer::tag(
        'span',
        get_string($map[$key], 'local_rtocompliance'),
        ['class' => 'rtoc-usi-badge rtoc-usi-badge-' . $key]
    );
    if ($key === 'verified' && !empty($st['usi'])) {
        $html .= html_writer::tag('div', s($st['usi']), ['class' => 'rtoc-usi-badge-usi']);
    }
    return $html;
}

/**
 * USI-PREFLIGHT (v6.3.13) — a direct "add / verify the USI" link for one student, so the
 * admin can fix a blocked row without hunting through Student Records.
 *
 * @param  int    $userid Moodle user id
 * @param  string $label  link text (default: the lib_usi_fixlink string)
 * @return string HTML
 */
function local_rtocompliance_usi_fix_link(int $userid, string $label = ''): string {
    if ($label === '') {
        $label = get_string('lib_usi_fixlink', 'local_rtocompliance');
    }
    $url = new moodle_url('/local/rtocompliance/student_profile.php', ['userid' => $userid]);
    return html_writer::link(
        $url,
        $label . ' &rarr;',
        [
            'class'  => 'rtoc-usi-fixlink',
            'title'  => get_string('lib_usi_fixlink_title', 'local_rtocompliance'),
            'target' => '_blank',
            'rel'    => 'noopener',
        ]
    );
}

/**
 * USI-PREFLIGHT (v6.3.13) — a standard "these students cannot be issued" callout.
 *
 * @param  int         $blocked number of students held back
 * @param  int         $total   number of students in the worklist
 * @param  string|null $extra   optional extra sentence
 * @return string HTML ('' when nothing is blocked)
 */
function local_rtocompliance_usi_blocked_callout(int $blocked, int $total, ?string $extra = null): string {
    if ($blocked <= 0) {
        return '';
    }
    global $OUTPUT;
    $a = (object) ['blocked' => $blocked, 'total' => $total];
    return $OUTPUT->render_from_template('local_rtocompliance/lib_usi_blocked_callout', [
        'title' => get_string($total === 1 ? 'lib_usi_blocked_title_one' : 'lib_usi_blocked_title', 'local_rtocompliance', $a),
        'hasextra' => !empty($extra),
        'extra' => (string) $extra,
        'usiurl' => (new moodle_url('/local/rtocompliance/usi_settings.php'))->out(false),
    ]);
}

/**
 * GEN-SUMMARY-STASH (v6.3.13) — carry a bulk-generation summary across the post-generate
 * redirect.
 *
 * The generation pages call \core\session\manager::write_close() before the bulk loop (a
 * long POST otherwise holds the session lock and the redirected page reload 500s waiting
 * for it).  redirect() with a message then queues that message into $SESSION->notifications
 * for the NEXT request — but the session can no longer be written, so the message was
 * silently discarded and the admin saw a bare page reload with no result at all.  Stash it
 * in the application cache instead, keyed per user, and pop it on the following GET.
 *
 * @param string $key      cache key (caller supplies a per-user, per-page key)
 * @param string $summary  the summary text
 * @param string $notiftype a \core\output\notification::NOTIFY_* constant
 * @return void
 */
function local_rtocompliance_stash_gen_summary(string $key, string $summary, string $notiftype): void {
    try {
        $cache = cache::make_from_params(cache_store::MODE_APPLICATION, 'local_rtocompliance', 'gensummary');
        $cache->set($key, ['summary' => $summary, 'type' => $notiftype, 'time' => time()]);
    } catch (\Throwable $e) {
        debugging('stash_gen_summary failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }
}

/**
 * GEN-SUMMARY-STASH (v6.3.13) — read and clear a stashed generation summary.
 *
 * @param  string $key cache key used by local_rtocompliance_stash_gen_summary()
 * @return array|null ['summary'=>string,'type'=>string] or null
 */
function local_rtocompliance_pop_gen_summary(string $key): ?array {
    try {
        $cache = cache::make_from_params(cache_store::MODE_APPLICATION, 'local_rtocompliance', 'gensummary');
        $val   = $cache->get($key);
        if ($val === false || !is_array($val) || empty($val['summary'])) {
            return null;
        }
        $cache->delete($key);
        // Never resurrect a stale summary (e.g. the admin navigated away and came back tomorrow).
        if (!empty($val['time']) && (time() - (int) $val['time']) > 600) {
            return null;
        }
        return ['summary' => (string) $val['summary'], 'type' => (string) ($val['type'] ?? 'info')];
    } catch (\Throwable $e) {
        return null;
    }
}

function local_rtocompliance_practice_guide_url($script) {
    // Page script => practice-guide key (resolved to an official ASQA PDF below)
    $map = [
        // Quality Area 1 — Training & Assessment
        'qualbuilder.php'          => 'integrity-nationally-recognised-training-products',
        'qualbuilder_edit.php'     => 'integrity-nationally-recognised-training-products',
        'qualbuilder_unit.php'     => 'integrity-nationally-recognised-training-products',
        'qualbuilder_courses.php'  => 'practice-guide-training',
        'qualbuilder_validate.php' => 'integrity-nationally-recognised-training-products',
        'qualbuilder_results.php'  => 'practice-guide-assessment',
        'course_map.php'           => 'practice-guide-training',
        'tas.php'                  => 'practice-guide-training',
        'tas_edit.php'             => 'practice-guide-training',
        'tas_consultation.php'     => 'practice-guide-training',
        'nominalhours_import.php'  => 'practice-guide-training',
        'validation.php'           => 'practice-guide-assessment',
        'validation_edit.php'      => 'practice-guide-assessment',
        'validator_edit.php'       => 'practice-guide-assessment',
        'rpl.php'                  => 'practice-guide-recognition-prior-learning-and-credit-transfer',
        'rpl_edit.php'             => 'practice-guide-recognition-prior-learning-and-credit-transfer',
        'locations.php'            => 'practice-guide-facilities-resources-and-equipment',
        'location_edit.php'        => 'practice-guide-facilities-resources-and-equipment',
        'transitions.php'          => 'integrity-nationally-recognised-training-products',
        'transition_edit.php'      => 'integrity-nationally-recognised-training-products',
        // Certificates — integrity of issuance
        'certificates.php'         => 'integrity-nationally-recognised-training-products',
        'cert_templates.php'       => 'integrity-nationally-recognised-training-products',
        'cert_template_edit.php'   => 'integrity-nationally-recognised-training-products',
        'cert_test.php'            => 'integrity-nationally-recognised-training-products',
        'qual_cert_hub.php'        => 'integrity-nationally-recognised-training-products',
        'soa_issue.php'            => 'integrity-nationally-recognised-training-products',
        'issue_certificate.php'    => 'integrity-nationally-recognised-training-products',
        'generate_course_certs.php' => 'integrity-nationally-recognised-training-products',
        'generate_qual_certs.php'  => 'integrity-nationally-recognised-training-products',
        'usi_settings.php'         => 'integrity-nationally-recognised-training-products',
        // Quality Area 2 — VET Student Support
        'marketing_info.php'       => 'practice-guide-information-and-transparency',
        'marketing_cards.php'      => 'practice-guide-information-and-transparency',
        'feeprotection.php'        => 'practice-guide-information-and-transparency',
        'feeprotection_edit.php'   => 'practice-guide-information-and-transparency',
        'student_declaration_send.php' => 'practice-guide-information-and-transparency',
        'student_support.php'      => 'practice-guide-training-support',
        'student_support_input.php' => 'practice-guide-training-support',
        'suitability_bulk.php'     => 'practice-guide-training-support',
        'suitability_send.php'     => 'practice-guide-training-support',
        'suitability_view.php'     => 'practice-guide-training-support',
        'complaints.php'           => 'practice-guide-feedback-complaints-and-appeals',
        'complaint_edit.php'       => 'practice-guide-feedback-complaints-and-appeals',
        'appeal_edit.php'          => 'practice-guide-feedback-complaints-and-appeals',
        // Quality Area 3 — VET Workforce
        'trainers.php'             => 'practice-guide-trainer-and-assessor-competencies',
        'trainer_edit.php'         => 'practice-guide-trainer-and-assessor-competencies',
        'trainer_dashboard.php'    => 'practice-guide-trainer-and-assessor-competencies',
        'trainer_currency.php'     => 'practice-guide-trainer-and-assessor-competencies',
        'trainer_voccomp.php'      => 'practice-guide-trainer-and-assessor-competencies',
        'workforce_management.php' => 'practice-guide-vet-workforce-management',
        'supervision.php'          => 'practice-guide-vet-workforce-management',
        'supervision_edit.php'     => 'practice-guide-vet-workforce-management',
        // Quality Area 4 — Governance & Quality
        'governance.php'           => 'practice-guide-leadership-and-accountability',
        'governance_edit.php'      => 'practice-guide-fit-and-proper-person-requirements',
        'governance_minutes_edit.php' => 'practice-guide-leadership-and-accountability',
        'governance_roles_edit.php'   => 'practice-guide-leadership-and-accountability',
        'risk.php'                 => 'practice-guide-risk-management',
        'risk_edit.php'            => 'practice-guide-risk-management',
        'insurance.php'            => 'practice-guide-leadership-and-accountability',
        'insurance_edit.php'       => 'practice-guide-leadership-and-accountability',
        'thirdparty.php'           => 'practice-guide-accountability',
        'thirdparty_edit.php'      => 'practice-guide-accountability',
        'compliance_health.php'    => 'practice-guide-continuous-improvement',
        'improvement_edit.php'     => 'practice-guide-continuous-improvement',
        'alerts.php'               => 'practice-guide-continuous-improvement',
        'surveys.php'              => 'practice-guide-continuous-improvement',
        'survey_send.php'          => 'practice-guide-continuous-improvement',
        'survey_responses.php'     => 'practice-guide-continuous-improvement',
        'qi_report.php'            => 'practice-guide-continuous-improvement',
        'ai_analysis.php'          => 'practice-guide-continuous-improvement',
        'auditlog.php'             => 'practice-guide-accountability',
        'audit.php'                => 'practice-guide-accountability',
        // State Funding (a Plugin Settings tab) — AVETMISS funding fields, links to NCVER.
        'plugin_settings.php:local_rtocompliance_statefunding' => 'avetmiss-funding-fields',
    ];
    if (!isset($map[$script])) {
        return null;
    }
    $guidekey = $map[$script];

    // OFFICIAL-PDF-LINKS (v5.9.451): ASQA restructured their website, which broke the
    // old "/rtos/2025-standards-rtos/practice-guides/<slug>" links. Each guide key now
    // resolves to the OFFICIAL final ASQA PDF so the pill opens the actual practice
    // guide document (researched Aug 2026). Stable "/media/<id>" permalinks are used
    // where ASQA publishes them (these survive re-uploads); otherwise the current
    // dated PDF path is used. Three guides had no confirmed standalone final PDF at
    // research time and fall back to the current, stable ASQA practice-guides pages so
    // the link is never broken. Verify/refresh these if ASQA republishes.
    // LMS-LABS-MIRROR (v6.2.3): the pills now link to a stable, self-owned mirror of the official
    // ASQA guides on lms-labs.com (https://lms-labs.com/guides/<slug>.pdf), so a link never breaks
    // when ASQA restructures its site. The platform re-fetches each guide from ASQA monthly; until a
    // guide has been fetched, that URL returns a short 503 notice pointing back to the ASQA page, so
    // the link is never a hard dead-end. Each key below maps to the platform slug.
    $mirror = 'https://lms-labs.com/guides/';
    $guideurls = [
        'integrity-nationally-recognised-training-products' => $mirror . 'standards-rto-2025.pdf',
        'practice-guide-assessment'                         => $mirror . 'assessment.pdf',
        'practice-guide-recognition-prior-learning-and-credit-transfer' => $mirror . 'rpl-credit-transfer.pdf',
        'practice-guide-information-and-transparency'       => $mirror . 'information-transparency.pdf',
        'practice-guide-training-support'                   => $mirror . 'training-support.pdf',
        'practice-guide-feedback-complaints-and-appeals'    => $mirror . 'feedback-complaints-appeals.pdf',
        'practice-guide-trainer-and-assessor-competencies'  => $mirror . 'trainer-assessor-competency.pdf',
        'practice-guide-vet-workforce-management'           => $mirror . 'vet-workforce.pdf',
        'practice-guide-risk-management'                    => $mirror . 'risk-management.pdf',
        'practice-guide-fit-and-proper-person-requirements' => $mirror . 'fit-proper-person.pdf',
        'practice-guide-continuous-improvement'             => $mirror . 'continuous-improvement.pdf',
        'practice-guide-training'                           => $mirror . 'training-assessment-strategies.pdf',
        'practice-guide-facilities-resources-and-equipment' => $mirror . 'facilities-resources-equipment.pdf',
        'practice-guide-leadership-and-accountability'      => $mirror . 'leadership-accountability.pdf',
        'practice-guide-accountability'                     => $mirror . 'leadership-accountability.pdf',
        // State Funding is AVETMISS/NCVER territory, not an ASQA practice guide — point it at the
        // NCVER RTO Hub (the home of AVETMISS reporting resources and the VET Provider Collection
        // Specification that defines the funding-source fields).
        'avetmiss-funding-fields'
            => 'https://www.ncver.edu.au/rto-hub',
    ];
    if (isset($guideurls[$guidekey])) {
        return $guideurls[$guidekey];
    }
    // Safe fallback: the current, stable ASQA practice-guides hub (never a dead link).
    return 'https://www.asqa.gov.au/for-providers/standards-for-RTOs/practice-guides';
}

/**
 * PAGE HELP CARD (v5.9.425) — content registry for the What / Why / How orientation cards.
 * Keyed by script filename. Each entry: title, standard (badge, optional), what, why, how.
 * 'what'/'why' are short strings; 'how' is an array of 2–4 quick steps. A page opts into a
 * card simply by having an entry here — no per-page code change is needed.
 *
 * @return array
 */
function local_rtocompliance_page_help_content() {
    static $content = null;
    if ($content !== null) {
        return $content;
    }
    $content = [];
    foreach (array_keys(local_rtocompliance_page_help_content_spec()) as $lookup) {
        $content[$lookup] = local_rtocompliance_page_help_content_entry($lookup);
    }
    return $content;
}

/**
 * PAGE HELP CARD (6.9.0) — string map for the base help card registry. Each entry is
 * [string-key prefix, number of "how" steps]; the text lives in the language file as
 * lib_hc_<prefix>_title, _standard, _what, _why and _how_<n>.
 *
 * @return array
 */
function local_rtocompliance_page_help_content_spec(): array {
    return [
        'compliance_health.php' => ['compliance_health', 3],
        'students.php' => ['students', 3],
        'student_support.php' => ['student_support', 3],
        'qualbuilder.php' => ['qualbuilder', 4],
        'qualbuilder_results.php' => ['qualbuilder_results', 3],
        'course_map.php' => ['course_map', 3],
        'data_import.php' => ['data_import', 3],
        'nat_validate.php' => ['nat_validate', 3],
        'natexport.php' => ['natexport', 3],
        'certificates.php' => ['certificates', 3],
        'cert_templates.php' => ['cert_templates', 3],
        'cert_test.php' => ['cert_test', 3],
        'qual_cert_hub.php' => ['qual_cert_hub', 3],
        'soa_issue.php' => ['soa_issue', 3],
        'mycerts.php' => ['mycerts', 3],
        'trainers.php' => ['trainers', 3],
        'trainer_dashboard.php' => ['trainer_dashboard', 3],
        'workforce_management.php' => ['workforce_management', 3],
        'supervision.php' => ['supervision', 3],
        'validation.php' => ['validation', 3],
        'rpl.php' => ['rpl', 3],
        'marketing_info.php' => ['marketing_info', 3],
        'complaints.php' => ['complaints', 3],
        'surveys.php' => ['surveys', 3],
        'qi_report.php' => ['qi_report', 3],
        'governance.php' => ['governance', 3],
        'risk.php' => ['risk', 3],
        'feeprotection.php' => ['feeprotection', 3],
        'insurance.php' => ['insurance', 3],
        'thirdparty.php' => ['thirdparty', 3],
        'transitions.php' => ['transitions', 3],
        'asqa_standards_map.php' => ['asqa_standards_map', 3],
        'tas.php' => ['tas', 3],
        'usi_settings.php' => ['usi_settings', 3],
        'deadlines.php' => ['deadlines', 3],
        'locations.php' => ['locations', 3],
        'reconcile.php' => ['reconcile', 3],
        'nominalhours_import.php' => ['nominalhours_import', 3],
        'course_settings.php' => ['course_settings', 3],
        'qualbuilder_edit.php' => ['qualbuilder_edit', 3],
        'qualbuilder_unit.php' => ['qualbuilder_unit', 3],
        'qualbuilder_courses.php' => ['qualbuilder_courses', 3],
        'qualbuilder_validate.php' => ['qualbuilder_validate', 3],
        'student_profile.php' => ['student_profile', 3],
        'student_enrolments.php' => ['student_enrolments', 3],
        'student_support_input.php' => ['student_support_input', 3],
        'my_profile.php' => ['my_profile', 3],
        'mydocs.php' => ['mydocs', 3],
        'marketing_cards.php' => ['marketing_cards', 3],
        'suitability_bulk.php' => ['suitability_bulk', 3],
        'suitability_send.php' => ['suitability_send', 3],
        'suitability_view.php' => ['suitability_view', 3],
        'student_declaration_send.php' => ['student_declaration_send', 3],
        'trainer_edit.php' => ['trainer_edit', 3],
        'trainer_currency.php' => ['trainer_currency', 3],
        'trainer_voccomp.php' => ['trainer_voccomp', 3],
        'supervision_edit.php' => ['supervision_edit', 3],
        'validation_edit.php' => ['validation_edit', 3],
        'validator_edit.php' => ['validator_edit', 3],
        'rpl_edit.php' => ['rpl_edit', 3],
        'complaint_edit.php' => ['complaint_edit', 3],
        'appeal_edit.php' => ['appeal_edit', 3],
        'improvement_edit.php' => ['improvement_edit', 3],
        'governance_edit.php' => ['governance_edit', 3],
        'governance_minutes_edit.php' => ['governance_minutes_edit', 3],
        'governance_roles_edit.php' => ['governance_roles_edit', 3],
        'risk_edit.php' => ['risk_edit', 3],
        'feeprotection_edit.php' => ['feeprotection_edit', 3],
        'insurance_edit.php' => ['insurance_edit', 3],
        'thirdparty_edit.php' => ['thirdparty_edit', 3],
        'transition_edit.php' => ['transition_edit', 3],
        'location_edit.php' => ['location_edit', 3],
        'issue_certificate.php' => ['issue_certificate', 3],
        'cert_template_edit.php' => ['cert_template_edit', 3],
        'email_cert.php' => ['email_cert', 3],
        'generate_course_certs.php' => ['generate_course_certs', 3],
        'generate_qual_certs.php' => ['generate_qual_certs', 3],
        'survey_send.php' => ['survey_send', 3],
        'survey_responses.php' => ['survey_responses', 3],
        'tas_edit.php' => ['tas_edit', 3],
        'tas_consultation.php' => ['tas_consultation', 3],
        'alerts.php' => ['alerts', 3],
        'ai_analysis.php' => ['ai_analysis', 3],
        'ai_usage_report.php' => ['ai_usage_report', 2],
        'auditlog.php' => ['auditlog', 2],
        'audit.php' => ['audit', 2],
        'practice_guides.php' => ['practice_guides', 2],
        'plugin_settings.php' => ['plugin_settings', 3],
        'plugin_settings.php:local_rtocompliance_settings' => ['plugin_settings_settings', 3],
        'plugin_settings.php:local_rtocompliance_api' => ['plugin_settings_api', 3],
        'plugin_settings.php:local_rtocompliance_certs' => ['plugin_settings_certs', 3],
        'plugin_settings.php:local_rtocompliance_usi' => ['plugin_settings_usi', 3],
        'plugin_settings.php:local_rtocompliance_autosurvey' => ['plugin_settings_autosurvey', 3],
        'plugin_settings.php:local_rtocompliance_asqa2025' => ['plugin_settings_asqa2025', 3],
        'plugin_settings.php:local_rtocompliance_statefunding' => ['plugin_settings_statefunding', 3],
        'plugin_settings.php:local_rtocompliance_maintenance' => ['plugin_settings_maintenance', 3],
        'compliance_map.php' => ['compliance_map', 3],
    ];
}

/**
 * PAGE HELP CARD (6.9.0) — resolve the base help card entry for one page from the language file.
 *
 * @param string $lookup script or 'script:section'
 * @return array|null ['title', 'standard', 'what', 'why', 'how'] or null when not registered
 */
function local_rtocompliance_page_help_content_entry(string $lookup): ?array {
    $spec = local_rtocompliance_page_help_content_spec();
    if (!isset($spec[$lookup])) {
        return null;
    }
    [$p, $hows] = $spec[$lookup];
    $entry = [];
    foreach (['title', 'standard', 'what', 'why'] as $field) {
        $entry[$field] = get_string('lib_hc_' . $p . '_' . $field, 'local_rtocompliance');
    }
    $entry['how'] = [];
    for ($i = 1; $i <= $hows; $i++) {
        $entry['how'][] = get_string('lib_hc_' . $p . '_how_' . $i, 'local_rtocompliance');
    }
    return $entry;
}

function local_rtocompliance_myprofile_navigation(core_user\output\myprofile\tree $tree, $user, $iscurrentuser, $course) {
    global $DB;

    if (!has_capability('local/rtocompliance:viewown', context_user::instance($user->id))) {
        return;
    }

    $category = new core_user\output\myprofile\category(
        'rtocompliance',
        get_string('rtocomplianceinfo', 'local_rtocompliance'),
        'contact'
    );
    $tree->add_category($category);

    $certs = \local_rtocompliance\cache_helper::get_user_certificate_count($user->id);
    $tree->add_node(
        new core_user\output\myprofile\node(
            'rtocompliance',
            'mydocuments',
            get_string('mydocuments', 'local_rtocompliance'),
            null,
            new moodle_url('/local/rtocompliance/mydocs.php', ['userid' => $user->id])
        )
    );
    $tree->add_node(
        new core_user\output\myprofile\node(
            'rtocompliance',
            'certificates',
            get_string('mycertificates', 'local_rtocompliance') . ': ' . $certs,
            null,
            new moodle_url('/local/rtocompliance/mycerts.php', ['userid' => $user->id])
        )
    );

    if ($iscurrentuser && local_rtocompliance_user_requires_avetmiss($user->id)) {
        $student = $DB->get_record('local_rtocompliance_students', ['userid' => $user->id]);
        $profilestatus = '';
        if (!$student || !$student->profilecomplete) {
            $profilestatus = ' (' . get_string('incomplete', 'local_rtocompliance') . ')';
        }

        $tree->add_node(
            new core_user\output\myprofile\node(
                'rtocompliance',
                'avetmissprofile',
                get_string('myavetmissprofile', 'local_rtocompliance') . $profilestatus,
                null,
                new moodle_url('/local/rtocompliance/my_profile.php')
            )
        );
    }
}

function local_rtocompliance_generate_certificate_token() {
    return bin2hex(random_bytes(16));
}

/**
 * Publish a newly issued certificate to the AI Grader central verification registry.
 *
 * Best-effort, fire-and-forget. Any curl error or non-200 response is logged at
 * DEBUG_DEVELOPER level but does NOT abort the calling issuance workflow —
 * the Moodle DB record is always the authoritative source of truth.
 *
 * Publishing here enables QR codes on printed certificates to resolve via
 * lms-labs.com/verify/<token> independently of the RTO's Moodle server.
 *
 * @param stdClass $cert  The newly inserted cert row (id, verifytoken, certnumber, etc.)
 * @param stdClass $user  The Moodle student user record.
 */
function local_rtocompliance_publish_cert_to_registry(stdClass $cert, stdClass $user): void {
    $siteid = get_config('local_aiconfig', 'siteid') ?: get_config('local_rtocompliance', 'siteid');
    $apikey = get_config('local_aiconfig', 'apikey') ?: get_config('local_rtocompliance', 'apikey');
    $apiurl = rtrim(get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com', '/');

    if (empty($siteid) || empty($apikey) || empty($cert->verifytoken)) {
        return; // Plugin not configured for platform API — silently skip.
    }

    $certstatusmap = ['issued' => 'active', 'superseded' => 'superseded', 'revoked' => 'revoked'];
    $payload = json_encode(
        [
            'siteId'             => (string) $siteid,
            'apiKey'             => (string) $apikey,
            'token'              => (string) $cert->verifytoken,
            'certNumber'         => (string) ($cert->certnumber ?? ''),
            'certType'           => (string) ($cert->certtype ?? 'completion'),
            'qualificationCode'  => $cert->qualificationcode ?? null,
            'qualificationName'  => $cert->qualificationname ?? null,
            'studentFirstName'   => (string) ($user->firstname ?? ''),
            'studentLastInitial' => substr((string) ($user->lastname ?? ''), 0, 1),
            'rtoName'            => (string) (get_config('local_rtocompliance', 'rtoname')
                                        ?: get_config('moodle', 'fullname')
                                        ?: get_string('lib_default_rtoname', 'local_rtocompliance')),
            'issueDate'          => (int) ($cert->issuedate ?? time()),
            'expiryDate'         => !empty($cert->expirydate) ? (int) $cert->expirydate : null,
            'status'             => $certstatusmap[$cert->status ?? 'issued'] ?? 'active',
        ]
    );

    try {
        $curl = new \curl();
        $curl->setopt(
            [
                'CURLOPT_TIMEOUT'     => 8,
                'CURLOPT_SSL_VERIFYPEER' => true,
                'CURLOPT_SSL_VERIFYHOST' => 2,
            ]
        );
        $curl->setHeader(['Content-Type: application/json', 'Accept: application/json']);
        $raw      = $curl->post($apiurl . '/api/cert-registry/publish', $payload);
        $httpcode = (int) ($curl->info['http_code'] ?? 0);
        if ($httpcode !== 200) {
            debugging(
                'local_rtocompliance_publish_cert_to_registry: HTTP ' . $httpcode
                    . ' for cert ' . ($cert->certnumber ?? '?')
                    . ' — ' . substr((string) ($raw ?? ''), 0, 200),
                DEBUG_DEVELOPER
            );
        }
    } catch (\Throwable $e) {
        debugging('local_rtocompliance_publish_cert_to_registry: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }
}

/**
 * Update the status of an existing certificate in the AI Grader central registry.
 *
 * Call this when a cert is voided (force-regen supersede) so that scanning
 * the old QR code shows "Superseded" instead of "Valid".
 * Best-effort — failures are logged but never propagate to the caller.
 *
 * @param string $verifytoken  The verifytoken of the cert whose status is changing.
 * @param string $status       New status: 'superseded' | 'revoked'
 */
function local_rtocompliance_update_registry_status(string $verifytoken, string $status): void {
    if (empty($verifytoken)) {
        return;
    }
    $siteid = get_config('local_aiconfig', 'siteid') ?: get_config('local_rtocompliance', 'siteid');
    $apikey = get_config('local_aiconfig', 'apikey') ?: get_config('local_rtocompliance', 'apikey');
    $apiurl = rtrim(get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com', '/');

    if (empty($siteid) || empty($apikey)) {
        return;
    }

    // Publish with just the token + status; the endpoint does an upsert so
    // the existing record gets its status column updated without touching other fields.
    // We send a minimal but schema-valid payload (certNumber/certType/etc. are
    // ignored on update — only status + updatedAt change, see routes.ts).
    $payload = json_encode(
        [
            'siteId'             => (string) $siteid,
            'apiKey'             => (string) $apikey,
            'token'              => $verifytoken,
            'certNumber'         => 'VOID', // Ignored on update
            'certType'           => 'completion', // Ignored on update
            'studentFirstName'   => '', // Ignored on update
            'studentLastInitial' => '', // Ignored on update
            'rtoName'            => '', // Ignored on update
            'issueDate'          => time(), // Ignored on update
            'status'             => $status,
        ]
    );

    try {
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 5, 'CURLOPT_SSL_VERIFYPEER' => true, 'CURLOPT_SSL_VERIFYHOST' => 2]);
        $curl->setHeader(['Content-Type: application/json', 'Accept: application/json']);
        $raw      = $curl->post($apiurl . '/api/cert-registry/publish', $payload);
        $httpcode = (int) ($curl->info['http_code'] ?? 0);
        if ($httpcode !== 200) {
            debugging(
                'local_rtocompliance_update_registry_status: HTTP ' . $httpcode
                    . ' token=' . substr($verifytoken, 0, 8) . '… — ' . substr((string)($raw ?? ''), 0, 200),
                DEBUG_DEVELOPER
            );
        }
    } catch (\Throwable $e) {
        debugging('local_rtocompliance_update_registry_status: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }
}

function local_rtocompliance_get_state_regulators() {
    return [
        // National regulator — covers QLD, NSW, SA, ACT, NT, TAS (and international) for RTO registration.
        'asqa'          => get_string('lib_regulator_asqa', 'local_rtocompliance'),
        // State-based RTO registration regulators.
        'vrqa_vic'      => get_string('lib_regulator_vrqa_vic', 'local_rtocompliance'),
        'tac_wa'        => get_string('lib_regulator_tac_wa', 'local_rtocompliance'),
        // State/territory training authorities — relevant for state-funded training and AVETMISS reporting.
        'desbt_qld'     => get_string('lib_regulator_desbt_qld', 'local_rtocompliance'),
        'skills_nsw'    => get_string('lib_regulator_skills_nsw', 'local_rtocompliance'),
        'sa_skills'     => get_string('lib_regulator_sa_skills', 'local_rtocompliance'),
        'dtwd_wa'       => get_string('lib_regulator_dtwd_wa', 'local_rtocompliance'),
        'tasc_tas'      => get_string('lib_regulator_tasc_tas', 'local_rtocompliance'),
        'skills_tas'    => get_string('lib_regulator_skills_tas', 'local_rtocompliance'),
        'skills_act'    => get_string('lib_regulator_skills_act', 'local_rtocompliance'),
        'nt_ditt'       => get_string('lib_regulator_nt_ditt', 'local_rtocompliance'),
    ];
}

function local_rtocompliance_get_certificate_types() {
    return [
        'testamur'   => get_string('cert_testamur', 'local_rtocompliance'),
        'statement'  => get_string('cert_statement', 'local_rtocompliance'),
        'record'     => get_string('cert_record', 'local_rtocompliance'),
        // CERT-OF-COMPLETION (v4.2.41) — non-accredited / general training.
        'completion' => get_string('cert_completion', 'local_rtocompliance'),
    ];
}

function local_rtocompliance_is_course_nationally_recognised($courseid) {
    $settings = \local_rtocompliance\cache_helper::get_course_settings($courseid);
    return $settings && !empty($settings->nationallyrecognised);
}

/**
 * Return the upload/configuration status of every branding asset used across
 * certificate pages (cert_templates.php, cert_template_edit.php, etc.).
 *
 * Centralising this check means all certificate pages share identical logic —
 * any new asset can be added here once and all pages stay in sync.
 *
 * Keys and what they represent:
 *  - logo        : RTO logo image uploaded via the Branding panel
 *  - signature   : CEO / authorised-signatory signature image uploaded
 *  - seal        : Organisation seal image uploaded
 *  - nrt_override: NRT logo image uploaded (required for AQF certificates,
 *                  i.e. testamur and statement cert types)
 *  - signatory   : Authorised signatory name configured in RTO Settings
 *
 * @return array<string,bool>  Associative array; true = asset is present/configured.
 */
function local_rtocompliance_get_branding_status(): array {
    return [
        'logo'         => !empty(\local_rtocompliance\cert_template::get_branding_logo_url()),
        'signature'    => !empty(\local_rtocompliance\cert_template::get_branding_signature_url()),
        'seal'         => !empty(\local_rtocompliance\cert_template::get_branding_org_seal_url()),
        'nrt_override' => !empty(\local_rtocompliance\cert_template::get_branding_nrt_logo_url()),
        'signatory'    => (trim((string) get_config('local_rtocompliance', 'signatoryname')) !== ''),
    ];
}

// ── v4.7.104 BULK-COURSE-CERTS — Smart cert type resolution ──────────────────

/**
 * Extracts an Australian unit code from the start of a course name or shortname.
 *
 * Unit code pattern: 2–8 uppercase letters + 3–6 digits + optional 1–2 trailing letters.
 * Examples: BSBFIN301, CHCECE001, HLTAAP001, SITHCCC006, BSBWHS211, MSAPMOPS200A.
 *
 * @param  string $name  Course fullname or shortname.
 * @return string        Detected unit code (uppercased), or empty string if none found.
 */
function local_rtocompliance_extract_unit_code_from_name(string $name): string {
    if (preg_match('/^([A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2})\b/i', trim($name), $m)) {
        return strtoupper($m[1]);
    }
    return '';
}

/**
 * CATEGORY-TREE-DETECTION (v5.9.329)
 *
 * Walk the full Moodle category ancestor chain for a course and return the first
 * AVETMISS qualification code found at the START of any ancestor category's name.
 *
 * RTOs organise Moodle courses like this:
 *   "ABC12345 — a Diploma qualification"   ← top-level category (qual code in NAME)
 *       └── "2023 S1"                          ← semester sub-category
 *             └── "ABC12345 CL1 2023 S1"       ← course (unit code in name)
 *       └── "2024 S2"
 *             └── "ABC12345 CL1 2024 S2"
 *
 * Walks upward through parent categories until a name beginning with an AVETMISS
 * qualification code is found (e.g. "ABC12345", "BSB50320", "CHC52021").
 * Stops at the first match so semester/cohort sub-categories are skipped.
 *
 * This is the authoritative source of truth for course → qualification mapping.
 * It replaces all previous fallbacks (category.idnumber, nationallyrecognised flag).
 *
 * @param int $courseid  Moodle course ID.
 * @return string  Qualification code (e.g. 'ABC12345') or '' if not found.
 */
function local_rtocompliance_detect_qualcode_from_category_ancestors(int $courseid): string {
    global $DB;

    $course = $DB->get_record('course', ['id' => $courseid], 'category');
    if (!$course) {
        return '';
    }

    $catid   = (int)$course->category;
    $visited = [];

    // AVETMISS qualification code: 2-8 uppercase letters + 3-6 digits + 0-2 optional letters,
    // at the very start of the category name, followed by whitespace / dash / em-dash / colon
    // or end of string. Examples: "ABC12345 — Diploma", "BSB50320 Business Services".
    $rx = '/^([A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2})(?:\s|$|-|—|:)/u';

    while ($catid > 0 && !isset($visited[$catid])) {
        $visited[$catid] = true;
        $cat = $DB->get_record('course_categories', ['id' => $catid], 'id, name, parent');
        if (!$cat) {
            break;
        }
        if (preg_match($rx, strtoupper(trim((string)$cat->name)), $m)) {
            return $m[1];
        }
        $catid = (int)$cat->parent;
    }

    return '';
}

// ─────────────────────────────────────────────────────────────────────────────
// CATEGORY-TREE-DETECTION utilities (v5.9.332)
// These three functions form the foundation for Task #44: QB automatically
// discovers every semester copy of a unit from the Moodle category tree,
// with no manual linking required.
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Find the Moodle category whose name starts with the given AVETMISS qualification code.
 *
 * The RTO's top-level category is named like "ABC12345 — a Diploma qualification".
 * Returns the shallowest matching category ID (depth ASC) or 0 if not found.
 *
 * @param string $qualificationcode  e.g. 'ABC12345'
 * @return int  Moodle category ID, or 0.
 */
function local_rtocompliance_get_qual_root_category_id(string $qualificationcode): int {
    global $DB;
    if (empty($qualificationcode)) {
        return 0;
    }
    $code = strtoupper(trim($qualificationcode));
    $rx   = '/^(' . preg_quote($code, '/') . ')(?:\s|$|-|—|:)/u';
    // Performance (v5.9.333): pre-filter with a leading LIKE so large sites (10k+ categories)
    // avoid a full table scan. sql_like() is case-insensitive on MySQL/PostgreSQL/MSSQL.
    // The regex below provides the exact boundary validation; LIKE is just a fast sieve.
    $cats = $DB->get_records_sql(
        "SELECT id, name FROM {course_categories}
          WHERE " . $DB->sql_like('name', ':prefix', false) . "
          ORDER BY depth ASC, id ASC",
        ['prefix' => $code . '%']
    );
    if (empty($cats)) {
        // Safety fallback: if LIKE yields nothing (unusual encoding, leading whitespace),
        // do a full scan so no qualification category is silently missed.
        $cats = $DB->get_records('course_categories', null, 'depth ASC, id ASC', 'id, name');
    }
    foreach ($cats as $cat) {
        if (preg_match($rx, strtoupper(trim((string)$cat->name)))) {
            return (int)$cat->id;
        }
    }
    return 0;
}

/**
 * Return every category ID in the subtree rooted at $rootcatid (BFS, inclusive).
 *
 * Used to enumerate all categories under a qualification's Moodle category so
 * that semester-cohort sub-categories (2023 S1, 2024 S2 …) and their courses
 * are all visible to the completion checker.
 *
 * @param int $rootcatid  Top-level qualification category ID.
 * @return int[]
 */
function local_rtocompliance_get_category_subtree_ids(int $rootcatid): array {
    global $DB;
    if ($rootcatid <= 0) {
        return [];
    }
    $catids  = [$rootcatid];
    $queue   = [$rootcatid];
    $visited = [$rootcatid => true];
    while (!empty($queue)) {
        [$insql, $inparams] = $DB->get_in_or_equal($queue, SQL_PARAMS_NAMED, 'qpc');
        $children = $DB->get_fieldset_sql(
            "SELECT id FROM {course_categories} WHERE parent $insql",
            $inparams
        );
        $queue = [];
        foreach ($children as $cid) {
            $cid = (int)$cid;
            if (!isset($visited[$cid])) {
                $visited[$cid] = true;
                $catids[]  = $cid;
                $queue[]   = $cid;
            }
        }
    }
    return $catids;
}

/**
 * Return all Moodle course IDs under the given category subtree whose fullname or
 * shortname starts with the given AVETMISS unit code.
 *
 * Example: rootcatid for "ABC12345 — a Diploma qualification", unitcode "ABC12345"
 * returns the IDs of "ABC12345 CL1 2023 S1", "ABC12345 CL1 2024 S2", etc.
 * across ALL semester sub-categories, without any manual QB linking.
 *
 * Pass $preloadedsubtreecatids (from get_category_subtree_ids) when calling for
 * multiple units under the same qualification to avoid repeating the BFS.
 *
 * @param int    $rootcatid               Root qualification category ID.
 * @param string $unitcode                AVETMISS unit code (e.g. 'ABC12345').
 * @param int[]  $preloadedsubtreecatids  Pre-expanded subtree — omit to compute inline.
 * @return int[]  Moodle course IDs.
 */
function local_rtocompliance_get_category_tree_courseids_for_unit(
    int $rootcatid,
    string $unitcode,
    array $preloadedsubtreecatids = []
): array {
    global $DB;
    if ($rootcatid <= 0 || empty($unitcode)) {
        return [];
    }
    $catids = !empty($preloadedsubtreecatids)
        ? $preloadedsubtreecatids
        : local_rtocompliance_get_category_subtree_ids($rootcatid);
    if (empty($catids)) {
        return [];
    }
    [$insql, $inparams] = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'ctcat');
    $courses = $DB->get_records_sql(
        "SELECT id, fullname, shortname FROM {course} WHERE category $insql",
        $inparams
    );
    $code     = strtoupper(trim($unitcode));
    // REGEX-BOUNDARY-FIX (v5.9.333): use an explicit non-alphanumeric-or-end-of-string
    // boundary instead of \b. \b is correct when a space follows the code (e.g. "ABC12345 CL1")
    // but silently fails on names like "ABC12345" (no delimiter). The explicit class
    // [^A-Z0-9] also covers dashes, underscores, dots etc.; both strings are already
    // uppercased by this point so lowercase is not a concern.
    $rx       = '/^' . preg_quote($code, '/') . '(?:[^A-Z0-9]|$)/u';
    $matching = [];
    foreach ($courses as $c) {
        if (
            preg_match($rx, strtoupper(trim((string)$c->fullname))) ||
            preg_match($rx, strtoupper(trim((string)$c->shortname)))
        ) {
            $matching[] = (int)$c->id;
        }
    }
    return $matching;
}

/**
 * Fast runtime lookup: return all delivery course IDs for a qual+unit pair from
 * the local_rtocompliance_course_map table.
 *
 * COURSE-MAP-TABLE (v5.9.335): this single indexed DB query replaces the three-step
 * (QB primary + variant + category-tree regex) course discovery that previously ran
 * on every completion event, every cert generation, and every autocert check.
 * The table is seeded once via local_rtocompliance_seed_course_map(); after seeding,
 * every completion path is a sub-millisecond index hit — no regex, no BFS.
 *
 * Returns empty when the table has no rows for this pair (not yet seeded for this
 * qualification). Callers should fall back to the legacy 3-step approach in that case.
 *
 * @param string $qualcode  AVETMISS qualification code (e.g. 'ABC12345').
 * @param string $unitcode  AVETMISS unit code (e.g. 'ABC12345').
 * @return int[]  Moodle course IDs.
 */
function local_rtocompliance_get_courseids_for_unit_from_map(string $qualcode, string $unitcode): array {
    global $DB;
    if (empty($qualcode) || empty($unitcode)) {
        return [];
    }
    // Table-exists guard: safe on pre-upgrade or partial-upgrade installs.
    if (!$DB->get_manager()->table_exists('local_rtocompliance_course_map')) {
        return [];
    }
    $rows = $DB->get_fieldset_select(
        'local_rtocompliance_course_map',
        'courseid',
        'qualcode = :qc AND unitcode = :uc',
        ['qc' => strtoupper(trim($qualcode)), 'uc' => strtoupper(trim($unitcode))]
    );
    return array_map('intval', $rows ?: []);
}

/**
 * Seed the local_rtocompliance_course_map table from three sources:
 *
 *   1. QB primary courses   (qualunits.courseid)          → source='qb',   confirmed=1
 *   2. QB variant courses   (qualunit_courses.courseid)   → source='qb',   confirmed=1
 *   3. Category-tree regex  (course name starts w/ code)  → source='auto', confirmed=0
 *
 * This is the ONLY place in the codebase where the category-tree regex fires at
 * runtime — all other paths read the table.  Idempotent: courses already in the table
 * are counted as skipped and left untouched.  Manual (source='manual') rows are never
 * modified.
 *
 * @param string $qualcode  Limit to this qual code; empty = seed all active quals.
 * @return array  ['inserted' => int, 'skipped' => int, 'quals_scanned' => string[]]
 */
function local_rtocompliance_seed_course_map(string $qualcode = ''): array {
    global $DB, $USER;

    // REQUEST-LEVEL DEDUP CACHE (v5.9.355): Guard against redundant reseed calls within
    // the same HTTP request. The catch-up scan (qual_cert_hub.php action=scan_missed),
    // the Partially Complete tab, and generate_qual_certs.php all call
    // check_full_qual_completion() / get_completed_units_for_qual() in a per-student loop,
    // each of which calls seed_course_map(). Without this guard a 200-student cohort
    // triggers 200 identical BFS walks for the same qualcode.
    // First call per qualcode per request: full BFS walk as normal.
    // Subsequent calls for the same qualcode: immediate no-op.
    // An empty $qualcode means "seed all quals" — tracked under the key '__all__'.
    static $seededthisrequest = [];
    $cachekey = empty($qualcode) ? '__all__' : strtoupper(trim($qualcode));
    if (isset($seededthisrequest[$cachekey])) {
        return ['inserted' => 0, 'skipped' => 0, 'quals_scanned' => []];
    }
    $seededthisrequest[$cachekey] = true;

    if (!$DB->get_manager()->table_exists('local_rtocompliance_course_map')) {
        return ['inserted' => 0, 'skipped' => 0, 'quals_scanned' => []];
    }

    $inserted     = 0;
    $skipped      = 0;
    $qualsscanned = [];
    $now          = time();
    $userid       = isset($USER->id) ? (int)$USER->id : 0;

    // ── Helper: try to insert one mapping row; skip silently on duplicate. ────
    $tryinsert = function (
        int $cid,
        int $catid,
        string $qc,
        string $uc,
        string $source,
        int $confirmed
    ) use (
        $DB,
        $now,
        $userid,
        &$inserted,
        &$skipped
) {
        if ($cid <= 0 || empty($qc) || empty($uc)) {
            return;
        }
        if ($DB->record_exists('local_rtocompliance_course_map', ['courseid' => $cid])) {
            $skipped++;
            return;
        }
        $row              = new \stdClass();
        $row->courseid    = $cid;
        $row->categoryid  = $catid;
        $row->qualcode    = strtoupper(trim($qc));
        $row->unitcode    = strtoupper(trim($uc));
        $row->source      = $source;
        $row->confirmed   = $confirmed;
        $row->timecreated  = $now;
        $row->timemodified = $now;
        $row->usermodified = $userid;
        try {
            $DB->insert_record('local_rtocompliance_course_map', $row);
            $inserted++;
        } catch (\dml_exception $e) {
            // Duplicate courseid from concurrent seeding — treat as skipped.
            $skipped++;
        }
    };

    // ── Load all active QB records (optionally filtered by qual code). ────────
    $qbwhere  = "status != 'superseded'";
    $qbparams = [];
    if (!empty($qualcode)) {
        // UPPER() for case-insensitive match: QB records may be stored in mixed case
        // while callers always pass an uppercased qualcode.
        $qbwhere        .= ' AND UPPER(qualificationcode) = :qc';
        $qbparams['qc'] = strtoupper(trim($qualcode));
    }
    $qbs = $DB->get_records_select(
        'local_rtocompliance_qualbuilder',
        $qbwhere,
        $qbparams,
        '',
        'id, qualificationcode'
    );

    $variantstableexists = $DB->get_manager()->table_exists('local_rtocompliance_qualunit_courses');

    foreach ($qbs as $qb) {
        $qc = strtoupper(trim((string)$qb->qualificationcode));
        if (empty($qc)) {
            continue;
        }
        $qualsscanned[] = $qc;

        // Source 1: QB primary courses. ────────────────────────────────────
        // Only seed active+selected units (mirrors runtime consumer filters).
        $primaries = $DB->get_records_sql(
            "SELECT qu.courseid, qu.unitcode, COALESCE(c.category, 0) AS catid
               FROM {local_rtocompliance_qualunits} qu
               LEFT JOIN {course} c ON c.id = qu.courseid
              WHERE qu.qualbuilderid = :qbid
                AND qu.courseid  IS NOT NULL
                AND qu.unitcode  IS NOT NULL AND qu.unitcode != ''
                AND qu.status    = 'active'
                AND qu.selected  = 1",
            ['qbid' => $qb->id]
        );
        foreach ($primaries as $p) {
            $tryinsert((int)$p->courseid, (int)$p->catid, $qc, $p->unitcode, 'qb', 1);
        }

        // Source 2: QB variant courses. ────────────────────────────────────
        // Only seed active+selected units (mirrors runtime consumer filters).
        // v5.9.374: is_archive is now INFORMATIONAL — archived / semester-copy
        // intake courses are legitimate deliveries of the unit, so they are
        // seeded into the map too (the RTO delivers units through many copied
        // courses across categories and years). The archive flag no longer
        // suppresses the mapping.
        if ($variantstableexists) {
            $variants = $DB->get_records_sql(
                "SELECT quc.courseid, qu.unitcode, COALESCE(c.category, 0) AS catid
                   FROM {local_rtocompliance_qualunit_courses} quc
                   JOIN {local_rtocompliance_qualunits} qu ON qu.id = quc.qualunitid
                   LEFT JOIN {course} c ON c.id = quc.courseid
                  WHERE qu.qualbuilderid = :qbid
                    AND quc.courseid     IS NOT NULL
                    AND qu.unitcode      IS NOT NULL AND qu.unitcode != ''
                    AND qu.status        = 'active'
                    AND qu.selected      = 1",
                ['qbid' => $qb->id]
            );
            foreach ($variants as $v) {
                $tryinsert((int)$v->courseid, (int)$v->catid, $qc, $v->unitcode, 'qb', 1);
            }
        }

        // Source 3: Category-tree detection (regex fires only here). ────────
        $rootcatid = local_rtocompliance_get_qual_root_category_id($qc);
        if ($rootcatid <= 0) {
            continue;
        }
        $subtreeids = local_rtocompliance_get_category_subtree_ids($rootcatid);
        if (empty($subtreeids)) {
            continue;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($subtreeids, SQL_PARAMS_NAMED, 'scm');
        $courses = $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.shortname, c.category
               FROM {course} c WHERE c.category $insql",
            $inparams
        );
        if (empty($courses)) {
            continue;
        }

        // All ACTIVE+SELECTED unit codes for this QB — used to match against course names.
        // Filters match Sources 1 and 2 so auto-detected courses are only seeded for
        // units that are currently active and selected (not deselected/inactive units).
        $allunitcodes = $DB->get_fieldset_sql(
            "SELECT DISTINCT unitcode FROM {local_rtocompliance_qualunits}
              WHERE qualbuilderid = :qbid AND unitcode IS NOT NULL AND unitcode != ''
                AND status = 'active' AND selected = 1",
            ['qbid' => $qb->id]
        );
        $allunitcodes = array_map('strtoupper', $allunitcodes ?: []);
        if (empty($allunitcodes)) {
            continue;
        }

        foreach ($courses as $course) {
            $fn = strtoupper(trim((string)$course->fullname));
            $sn = strtoupper(trim((string)$course->shortname));
            foreach ($allunitcodes as $uc) {
                $rx = '/^' . preg_quote($uc, '/') . '(?:[^A-Z0-9]|$)/u';
                if (preg_match($rx, $fn) || preg_match($rx, $sn)) {
                    $tryinsert((int)$course->id, (int)$course->category, $qc, $uc, 'auto', 0);
                    break; // One unit code per course
                }
            }
        }
    }

    // ── Source 4 (v5.9.374): category-agnostic global discovery. ──────────────
    // The RTO delivers units through many copied courses scattered across
    // categories that do NOT reliably hold the compliant unit set, so Sources
    // 1-3 (QB-linked or within a qualification's own category subtree) miss the
    // strays. Source 4 matches ANY Moodle course whose name starts with a known
    // unit code to that unit's qualification, regardless of category.
    // Safeguards: (a) full reseed only — never on a single-qual on-the-fly call,
    // so per-enrolment resolution stays cheap; (b) only maps a unit that belongs
    // to exactly ONE active qualification (ambiguous units are left for manual
    // mapping and counted); (c) scans only courses not already mapped and relies
    // on $tryinsert's UNIQUE-courseid guard, so it never overrides Sources 1-3.
    $globalinserted  = 0;
    $globalambiguous = 0;
    if (empty($qualcode)) {
        $unitqualrows = $DB->get_records_sql(
            "SELECT " . $DB->sql_concat('UPPER(qu.unitcode)', "'|'", 'qb.id') . " AS ukey,
                    UPPER(qu.unitcode) AS unitcode, UPPER(qb.qualificationcode) AS qualcode
               FROM {local_rtocompliance_qualunits} qu
               JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
              WHERE qu.unitcode IS NOT NULL AND qu.unitcode != ''
                AND qu.status = 'active' AND qu.selected = 1
                AND qb.status != 'superseded'"
        );
        $unittoquals = [];
        foreach ($unitqualrows as $r) {
            if ($r->unitcode === null || $r->unitcode === '' || $r->qualcode === null || $r->qualcode === '') {
                continue;
            }
            $unittoquals[$r->unitcode][$r->qualcode] = true;
        }
        $unambiguous = [];
        foreach ($unittoquals as $uc => $quals) {
            if (count($quals) === 1) {
                $unambiguous[$uc] = array_key_first($quals);
            } else {
                $globalambiguous++;
            }
        }
        if (!empty($unambiguous)) {
            $uclist  = array_keys($unambiguous);
            $courses = $DB->get_records_sql(
                "SELECT c.id, c.fullname, c.shortname, c.category
                   FROM {course} c
                  WHERE c.id > 1
                    AND c.id NOT IN (SELECT courseid FROM {local_rtocompliance_course_map})"
            );
            foreach ($courses as $course) {
                $fn = strtoupper(trim((string)$course->fullname));
                $sn = strtoupper(trim((string)$course->shortname));
                foreach ($uclist as $uc) {
                    $rx = '/^' . preg_quote($uc, '/') . '(?:[^A-Z0-9]|$)/u';
                    if (preg_match($rx, $fn) || preg_match($rx, $sn)) {
                        $before = $inserted;
                        // With source='auto' and confirmed=0 the row appears as an unreviewed
                        // auto-mapping the RTO can confirm on the Course Map page.
                        $tryinsert((int)$course->id, (int)$course->category, $unambiguous[$uc], $uc, 'auto', 0);
                        if ($inserted > $before) {
                            $globalinserted++;
                        }
                        break; // One unit code per course
                    }
                }
            }
        }
    }

    return [
        'inserted'       => $inserted,
        'skipped'        => $skipped,
        'quals_scanned'  => array_values(array_unique($qualsscanned)),
        'global_inserted' => $globalinserted,
        'global_ambiguous' => $globalambiguous,
    ];
}

/**
 * Determine which certificate type(s) to issue for a student who completed a course.
 *
 * Smart logic:
 *   - Not nationally recognised (DB flag) AND no unit code in course name   → completion
 *   - Course name/shortname starts with an Australian unit code              → statement (auto-detected)
 *   - Nationally recognised + qualbuilder skillset/singleunit               → statement
 *   - Nationally recognised + qualification + all unit-courses complete     → testamur + record
 *   - Nationally recognised + qualification + some unit-courses complete    → statement
 *   - Nationally recognised + no qualbuilder link                           → statement
 *
 * @param int $courseid  Moodle course ID.
 * @param int $userid    Student user ID (0 = generic/type-only, skips per-student completion check).
 * @return array  Keys: certtypes (array), qualificationcode, qualificationname, units (array), reason.
 */
function local_rtocompliance_resolve_cert_types_for_course(int $courseid, int $userid): array {
    global $DB;

    $empty = ['certtypes' => ['completion'], 'qualificationcode' => '', 'qualificationname' => '', 'units' => [], 'reason' => 'non_accredited'];

    $coursesettings  = $DB->get_record('local_rtocompliance_courses', ['courseid' => $courseid]);
    $course          = $DB->get_record('course', ['id' => $courseid], 'fullname, shortname');
    $coursefullname  = $course ? $course->fullname : '';
    $courseshortname = $course ? $course->shortname : '';

    // Step 1: not nationally recognised in DB → try unit-code auto-detection before giving up
    if (!$coursesettings || empty($coursesettings->nationallyrecognised)) {
        // Auto-detect: if course fullname OR shortname begins with an Australian unit code,
        // the course is nationally accredited → issue a Statement of Attainment.
        $detectedcode = local_rtocompliance_extract_unit_code_from_name($coursefullname)
                     ?: local_rtocompliance_extract_unit_code_from_name($courseshortname);
        if ($detectedcode) {
            return [
                'certtypes'        => ['statement'],
                'qualificationcode' => $detectedcode,
                'qualificationname' => $coursefullname,
                'units'            => [],
                'reason'           => 'unit_code_detected',
            ];
        }
        return array_merge($empty, ['qualificationname' => $coursefullname]);
    }

    // Step 2: find qualbuilder product that has a unit linked to this course.
    // Primary lookup: qualunits.courseid (the main delivery course for each unit).
    $qualbuilder = $DB->get_record_sql(
        "SELECT qb.*
         FROM {local_rtocompliance_qualbuilder} qb
         JOIN {local_rtocompliance_qualunits} qu ON qu.qualbuilderid = qb.id
         WHERE qu.courseid = :courseid
           AND qb.status = 'active'
         ORDER BY qb.id ASC
         LIMIT 1",
        ['courseid' => $courseid]
    );

    // VARIANT-GAP-FIX (v5.9.294): if the course is not a primary delivery course for any
    // unit, also check qualunit_courses (variant/archive courses). Without this, the
    // "Generate by Course" page showed the wrong cert type (SoA with no qual code) when
    // an admin selected a variant course — the qualbuilder lookup returned null and the
    // code fell through to the legacy-settings path.
    if (!$qualbuilder) {
        $dbmanrctc = $DB->get_manager();
        if ($dbmanrctc->table_exists('local_rtocompliance_qualunit_courses')) {
            $qualbuilder = $DB->get_record_sql(
                "SELECT qb.*
                   FROM {local_rtocompliance_qualbuilder} qb
                   JOIN {local_rtocompliance_qualunits} qu ON qu.qualbuilderid = qb.id
                   JOIN {local_rtocompliance_qualunit_courses} quc ON quc.qualunitid = qu.id
                  WHERE quc.courseid = :courseid
                    AND qb.status = 'active'
                  ORDER BY qb.id ASC
                  LIMIT 1",
                ['courseid' => $courseid]
            );
        }
    }

    // No qualbuilder link — use course settings qual code, issue SoA
    if (!$qualbuilder) {
        $qualcode = trim($coursesettings->qualificationcode ?? '');
        $qualname = trim($coursesettings->qualificationname ?? '');
        if (!$qualcode) {
            return ['certtypes' => ['statement'], 'qualificationcode' => '', 'qualificationname' => $coursefullname, 'units' => [], 'reason' => 'nationally_recognised_no_qualbuilder'];
        }
        return ['certtypes' => ['statement'], 'qualificationcode' => $qualcode, 'qualificationname' => $qualname, 'units' => [], 'reason' => 'nationally_recognised_course_settings_only'];
    }

    $producttype = $qualbuilder->producttype ?? 'qualification';

    // Skill set or single unit → always SoA
    if ($producttype === 'skillset' || $producttype === 'singleunit') {
        $units = local_rtocompliance_get_qualbuilder_unit_list($qualbuilder->id);
        return ['certtypes' => ['statement'], 'qualificationcode' => $qualbuilder->qualificationcode, 'qualificationname' => $qualbuilder->qualificationname, 'units' => $units, 'reason' => 'skillset_or_singleunit'];
    }

    // Full qualification — check completion of all linked unit-courses
    if ($userid > 0) {
        $fullcomplete = local_rtocompliance_check_full_qual_completion($qualbuilder->id, $userid);
    } else {
        // Generic call (no specific user): default to showing full-qual path for display
        $fullcomplete = true;
    }

    $allunits = local_rtocompliance_get_qualbuilder_unit_list($qualbuilder->id);

    if ($fullcomplete) {
        // Version 5.9.367 ROR-OUTCOME-FIX: a full-qual issue produces a Record of Results, which
        // must carry each unit's REAL AVETMISS outcome (RPL 51 / Credit Transfer 60 / etc.),
        // not the hardcoded '20' Competent returned by get_qualbuilder_unit_list(). This
        // mirrors generate_qual_certs.php, which already uses the outcomes-aware lookup.
        // Falls back to the plain list only for the generic no-user display call (userid=0)
        // or when the student has no local_rtocompliance_students row yet.
        $fullunits = $allunits;
        if ($userid > 0) {
            $studentrec = $DB->get_record('local_rtocompliance_students', ['userid' => $userid], 'id');
            if ($studentrec) {
                $fullunits = local_rtocompliance_get_qualbuilder_unit_list_with_outcomes(
                    (int) $qualbuilder->id,
                    (int) $studentrec->id
                );
            }
        }
        return ['certtypes' => ['testamur', 'record'], 'qualificationcode' => $qualbuilder->qualificationcode, 'qualificationname' => $qualbuilder->qualificationname, 'units' => $fullunits, 'reason' => 'full_qualification'];
    } else {
        // Partial — only include units whose linked course the student completed
        $completedunits = local_rtocompliance_get_completed_units_for_qual($qualbuilder->id, $userid);
        return ['certtypes' => ['statement'], 'qualificationcode' => $qualbuilder->qualificationcode, 'qualificationname' => $qualbuilder->qualificationname, 'units' => $completedunits, 'reason' => 'partial_qualification'];
    }
}

/**
 * Returns all SELECTED active units for a qualbuilder product as array of
 * ['code'=>, 'name'=>, 'outcome'=>'20'].
 * NOTE: outcome is hardcoded to '20' (Competent). Use
 * local_rtocompliance_get_qualbuilder_unit_list_with_outcomes() when you need
 * the student's actual AVETMISS outcome per unit (e.g. Record of Results cert).
 * @param int $qualbuilderid
 */
function local_rtocompliance_get_qualbuilder_unit_list(int $qualbuilderid): array {
    global $DB;
    // BUG-B-FIX (v5.9.221): added selected=1 so only required units are returned.
    // Previously missing, causing deselected/optional units to appear on certs.
    $rows = $DB->get_records(
        'local_rtocompliance_qualunits',
        ['qualbuilderid' => $qualbuilderid, 'status' => 'active', 'selected' => 1],
        'sequenceorder ASC',
        'unitcode, unitname'
    );
    $units = [];
    foreach ($rows as $row) {
        $units[] = ['code' => $row->unitcode, 'name' => $row->unitname, 'outcome' => '20'];
    }
    return $units;
}

/**
 * Returns all SELECTED active units for a qualbuilder product with the student's
 * actual AVETMISS outcome code from their enrolment records.
 * Used for Record of Results cert issuance so the Results column reflects the
 * real outcome (Competent, RPL Granted, Credit Transfer, etc.) not a hardcoded '20'.
 * Falls back to '20' (Competent) when no enrolment record exists for a unit.
 *
 * BUG-C-FIX (v5.9.221): replaces the hardcoded '20' fallback for all units.
 *
 * @param int $qualbuilderid
 * @param int $studentid   local_rtocompliance_students.id (NOT the Moodle userid)
 * @return array  [['code'=>, 'name'=>, 'outcome'=>], ...]
 */
function local_rtocompliance_get_qualbuilder_unit_list_with_outcomes(int $qualbuilderid, int $studentid): array {
    global $DB;
    $rows = $DB->get_records(
        'local_rtocompliance_qualunits',
        ['qualbuilderid' => $qualbuilderid, 'status' => 'active', 'selected' => 1],
        'sequenceorder ASC',
        'unitcode, unitname'
    );
    if (!$rows) {
        return [];
    }

    // Build a unitcode -> best outcome map from the student's enrolment records.
    //
    // OUTCOME-ORDERING-FIX (v5.9.330): Previously ordered by id DESC (most recent row
    // wins). This caused a critical bug: a student re-enrolled in a later semester with
    // outcome '70' (Continuing) would have that outcome appear on their Record of Results
    // cert, masking an earlier '20' (Competent) from a prior semester. A cert bearing
    // '70 Continuing enrolment' on a unit is incorrect and would fail ASQA audit.
    //
    // Fix: order by outcome priority first — competent outcomes ('20','51','60','81')
    // sort before all others (CASE returns 0), so the first-seen entry in the loop is
    // always the best outcome. Ties within the same priority break on id DESC so the
    // most recent competent record wins when a student has multiple competent records
    // for the same unit (e.g. RPL then re-assessment).
    //
    // SEMESTER-COPY-OUTCOME-REVIEW (v5.9.358): Confirmed that the SEMESTER-COPY-OUTCOME-FIX
    // class of bug (v5.9.345 in get_completed_units_for_qual) does NOT apply here. That fix
    // added a programcode-free fallback query because get_completed_units_for_qual constrains
    // its enrolment lookup by programcode — so semester-copy rows created without a programcode
    // were invisible to it. This function queries by studentid alone (no programcode constraint),
    // so ANY enrolment row for this student and unit is found regardless of whether programcode
    // is blank or set. A student whose RPL/CT was recorded without a programcode will still have
    // their correct outcome (51 or 60) appear here. No secondary fallback query is needed.
    // The only remaining '20'-fallback scenario is a genuine data gap: the student completed
    // a unit via Moodle course completion (SOURCE 1) but no enrolment row was ever written for
    // that unit — the debugging() call below flags those cases for admin follow-up.
    $unitcodes = array_column(array_values($rows), 'unitcode');
    [$insql, $inparams] = $DB->get_in_or_equal($unitcodes, SQL_PARAMS_NAMED, 'uc');
    $enrolmentrows = $DB->get_records_sql(
        "SELECT id, unitcode, outcomeidentifier, supersededfrom
           FROM {local_rtocompliance_enrolments}
          WHERE studentid = :studentid
            AND unitcode $insql
          ORDER BY CASE WHEN outcomeidentifier IN ('20','51','60','81') THEN 0 ELSE 1 END ASC,
                   id DESC",
        array_merge(['studentid' => $studentid], $inparams)
    );
    $outcomemap = [];
    $sourcemap  = [];
    foreach ($enrolmentrows as $row) {
        // First-seen = best outcome (competent before continuing/fail), then most recent.
        if (!isset($outcomemap[$row->unitcode]) && !empty($row->outcomeidentifier)) {
            $outcomemap[$row->unitcode] = $row->outcomeidentifier;
            if (!empty($row->supersededfrom)) {
                $sourcemap[$row->unitcode] = (int) $row->supersededfrom;
            }
        }
    }

    // CREDITED-UNIT-SOURCE (v6.3.16): a transcript must name the unit the student was
    // ASSESSED IN. Where an enrolment row carries a supersededfrom link to another
    // enrolment row, the credited unit was not delivered to this student and the source
    // unit is printed in its place. Substituting the code here is sufficient for the whole
    // document: the certificate renderer resolves enrolment and completion dates by unit
    // code, so the source unit's real dates follow with it.
    $substitute = [];
    if (!empty($sourcemap)) {
        [$srcsql, $srcparams] = $DB->get_in_or_equal(array_values($sourcemap), SQL_PARAMS_NAMED, 'src');
        $srcrows = $DB->get_records_sql(
            "SELECT id, unitcode, unitname, outcomeidentifier
               FROM {local_rtocompliance_enrolments}
              WHERE id $srcsql",
            $srcparams
        );
        foreach ($sourcemap as $creditedunit => $srcid) {
            if (isset($srcrows[$srcid]) && !empty($srcrows[$srcid]->unitcode)) {
                $substitute[$creditedunit] = $srcrows[$srcid];
            }
        }
    }

    $units = [];
    foreach ($rows as $row) {
        // OUTCOME-FALLBACK-WARNING (v5.9.331): Fallback to '20' only fires for SOURCE 1
        // completers (Moodle course completion with no enrolment record). For SOURCE 2
        // completers every unit always has a mapped outcome. Logged so admins can detect
        // data-integrity gaps (missing enrolment row for a confirmed completer).
        // NOTE: unlike get_completed_units_for_qual, NO secondary fallback query is
        // attempted here — the initial query is already programcode-free, so any enrolment
        // row for this student/unit (including RPL/CT rows with no programcode set) has
        // already been considered. If no row was found, the data gap is genuine.
        if (!isset($outcomemap[$row->unitcode])) {
            debugging(
                'rtocompliance get_qualbuilder_unit_list_with_outcomes: no enrolment outcome'
                . ' found for studentid=' . $studentid . ' unitcode=' . $row->unitcode
                . ' — falling back to \'20\' (Competent) on the Record of Results cert.'
                . ' Query was already programcode-free; this is a genuine missing enrolment row.',
                DEBUG_DEVELOPER
            );
        }
        // CREDITED-UNIT-SOURCE (v6.3.16): print the unit the student was assessed in.
        if (isset($substitute[$row->unitcode])) {
            $src = $substitute[$row->unitcode];
            $units[] = [
                'code'         => $src->unitcode,
                'name'         => $src->unitname ?: $row->unitname,
                'outcome'      => $src->outcomeidentifier ?: ($outcomemap[$row->unitcode] ?? '20'),
                'creditedas'   => $row->unitcode,
                'creditedname' => $row->unitname,
            ];
            continue;
        }
        $units[] = [
            'code'    => $row->unitcode,
            'name'    => $row->unitname,
            'outcome' => $outcomemap[$row->unitcode] ?? '20',
        ];
    }
    return $units;
}

/**
 * Check whether a student has completed ALL courses linked to units in a qualification.
 * Returns true only when every unit that has a linked courseid shows as complete.
 * Units without a linked course are ignored (not a blocker).
 * @param int $qualbuilderid
 * @param int $userid
 */
function local_rtocompliance_check_full_qual_completion(int $qualbuilderid, int $userid): bool {
    global $DB;

    // QB-VARIANT-UNION-FIX (v5.9.293): For each unit, student must have completed
    // the primary course OR any variant course (qualunit_courses).  Previously this
    // function only checked qualunits.courseid — a student who completed via a variant
    // course always returned false here, causing them to receive a SoA instead of a
    // Testamur + Record of Results.
    //
    // RESULTS-COMPLETION-ENROLMENTS-FIX (v5.9.296): also check local_rtocompliance_enrolments
    // for a positive AVETMISS outcome (20/51/60/81) per unit as a fallback when Moodle course
    // completion is not recorded.  Previously if an RTO imported outcomes via AVETMISS import
    // or manual entry but Moodle course completion was not enabled on the course, this function
    // always returned false — the generate_course_certs.php path issued a SoA instead of
    // Testamur even when every unit had a final positive outcome in the enrolments table.
    $qbrec = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $qualbuilderid], 'qualificationcode');
    $programcode = $qbrec ? (string)$qbrec->qualificationcode : null;

    // COURSE-MAP-TABLE (v5.9.335): runtime course discovery now reads from the
    // local_rtocompliance_course_map table (a single indexed DB lookup per unit)
    // rather than walking the Moodle category tree with a regex on every call.
    // The table is seeded once via the "Moodle Course Map" admin page.
    //
    // Fallback: if the table doesn't exist (pre-upgrade) OR has no rows for this
    // qualification (not yet seeded), the old 3-step approach (QB primary + variant
    // + category-tree BFS) is used so nothing breaks during the transition.
    $dbman          = $DB->get_manager();
    $coursemapexists = $dbman->table_exists('local_rtocompliance_course_map');
    $variantsexist   = $dbman->table_exists('local_rtocompliance_qualunit_courses');

    // SYNC-BEFORE-CHECK (v5.9.344): Run a targeted reseed for this qualification
    // before checking the map so any semester-copy courses added since the last
    // nightly sync are captured. Passing $programcode scopes the BFS walk to one
    // qual's category tree — typically < 100ms. Existing confirmed/manual entries
    // are never overwritten (INSERT-or-skip semantics, same as generate_qual_certs.php).
    if ($coursemapexists && !empty($programcode)) {
        local_rtocompliance_seed_course_map($programcode);
    }

    // BFS pre-load: needed when the map table is absent (pre-upgrade) OR when the
    // map exists but has no rows for this qualification yet (not seeded or qual not
    // found in the category tree).
    //
    // TASK-44-BFS-GATE-FIX (v5.9.344): previously this block only ran when
    // !$coursemapexists. A qualification that had the map table present but no rows
    // for its qualcode would fall through to primary+variant only, silently skipping
    // all semester-copy courses that were never manually linked in QB. Now the gate
    // checks whether the map actually has rows for this qual, so the BFS fallback
    // fires whenever the map cannot supply a complete course set.
    $cfqcrootcatid  = 0;
    $cfqcsubtreeids = [];
    $cfqcnormcode   = !empty($programcode) ? strtoupper(trim($programcode)) : '';
    $cfqcmaphasrows = $coursemapexists && $cfqcnormcode !== ''
        && $DB->record_exists('local_rtocompliance_course_map', ['qualcode' => $cfqcnormcode]);
    if (!$cfqcmaphasrows && !empty($programcode)) {
        $cfqcrootcatid  = local_rtocompliance_get_qual_root_category_id($programcode);
        $cfqcsubtreeids = $cfqcrootcatid > 0
            ? local_rtocompliance_get_category_subtree_ids($cfqcrootcatid)
            : [];
    }

    // All selected active units — no courseid IS NOT NULL filter (v5.9.331).
    $rows = $DB->get_records_sql(
        "SELECT qu.id, qu.courseid, qu.unitcode
         FROM {local_rtocompliance_qualunits} qu
         WHERE qu.qualbuilderid = :qbid
           AND qu.status = 'active'
           AND qu.selected = 1",
        ['qbid' => $qualbuilderid]
    );

    if (empty($rows)) {
        return false; // No units configured in this qualification
    }

    foreach ($rows as $row) {
        $done = false;

        // ── Course set for this unit ──────────────────────────────────────────
        $courseids = [];
        $maphit    = false;

        if ($coursemapexists && $programcode && !empty($row->unitcode)) {
            // New path: single indexed lookup — no regex, no BFS.
            $courseids = local_rtocompliance_get_courseids_for_unit_from_map(
                $programcode,
                (string)$row->unitcode
            );
            $maphit = !empty($courseids);
        }

        if (!$maphit) {
            // Legacy fallback: QB primary + variant + category-tree BFS.
            if (!empty($row->courseid)) {
                $courseids = [(int)$row->courseid];
            }
            if ($variantsexist) {
                $variantcids = $DB->get_fieldset_sql(
                    "SELECT courseid FROM {local_rtocompliance_qualunit_courses}
                      WHERE qualunitid = :quid AND courseid IS NOT NULL",
                    ['quid' => $row->id]
                );
                if ($variantcids) {
                    $courseids = array_values(
                        array_unique(
                            array_merge($courseids, array_map('intval', $variantcids))
                        )
                    );
                }
            }
            if ($cfqcsubtreeids && !empty($row->unitcode)) {
                $catcids = local_rtocompliance_get_category_tree_courseids_for_unit(
                    $cfqcrootcatid,
                    (string)$row->unitcode,
                    $cfqcsubtreeids
                );
                if ($catcids) {
                    $courseids = array_values(array_unique(array_merge($courseids, $catcids)));
                }
            }
        }

        // Course-completion pass — student must have completed at least ONE delivery course.
        if (!empty($courseids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cfqc');
            $inparams['cfqcuid'] = $userid;
            $done = $DB->record_exists_sql(
                "SELECT 1 FROM {course_completions}
                  WHERE course $insql AND userid = :cfqcuid
                    AND timecompleted IS NOT NULL AND timecompleted > 0",
                $inparams
            );
        }

        // Enrolment-outcome fallback — covers:
        // (a) Moodle course completion not configured on this course
        // (b) Outcomes imported via AVETMISS / entered manually
        // (c) Category-tree-only units with no primary QB course link
        if (!$done && $programcode && !empty($row->unitcode)) {
            $done = $DB->record_exists_sql(
                "SELECT 1
                   FROM {local_rtocompliance_enrolments} e
                   JOIN {local_rtocompliance_students} s ON s.id = e.studentid
                  WHERE s.userid           = :cfqc_euid
                    AND e.unitcode         = :cfqc_eunitcode
                    AND e.programcode      = :cfqc_eprogcode
                    AND e.outcomeidentifier IN ('20', '51', '60', '81')",
                [
                    'cfqc_euid'      => $userid,
                    'cfqc_eunitcode' => $row->unitcode,
                    'cfqc_eprogcode' => $programcode,
                ]
            );
        }

        if (!$done) {
            return false;
        }
    }
    return true;
}

/**
 * Get only the units whose linked course the student has completed.
 * Used to build a partial-qualification SoA unit list.
 * @param int $qualbuilderid
 * @param int $userid
 */
function local_rtocompliance_get_completed_units_for_qual(int $qualbuilderid, int $userid): array {
    global $DB;

    // QB-VARIANT-UNION-FIX (v5.9.293): A unit is considered completed if the student
    // finished the primary course OR any variant course (qualunit_courses).  Previously
    // only qualunits.courseid was checked, so units completed via a variant course were
    // omitted from partial SoA cert unit lists.
    //
    // RESULTS-COMPLETION-ENROLMENTS-FIX (v5.9.296): three additional fixes:
    // (1) Added selected=1 filter — unselected units were appearing on partial SoA PDFs.
    // (2) Enrolments table fallback — same gap as check_full_qual_completion: if Moodle
    // course completion is not recorded but a positive AVETMISS outcome exists in the
    // enrolments table, the unit now correctly appears on the SoA.
    // (3) Actual outcome returned instead of hardcoded '20' — units completed via RPL (51),
    // Credit Transfer (60), or Non-Assessed Satisfactory (81) were all being labelled
    // "Competent" on the issued SoA document, which is incorrect for ASQA purposes.
    $qbrec = $DB->get_record('local_rtocompliance_qualbuilder', ['id' => $qualbuilderid], 'qualificationcode');
    $programcode = $qbrec ? (string)$qbrec->qualificationcode : null;

    // COURSE-MAP-TABLE (v5.9.335): same table-lookup strategy as check_full_qual_completion().
    // TASK-44-BFS-GATE-FIX (v5.9.344): same two fixes applied here as in
    // check_full_qual_completion() — (1) targeted reseed before map lookup so
    // semester-copy courses added since the last nightly sync are captured; (2) BFS
    // gate changed from !$coursemapexists to !$gcuqmaphasrows so the category-tree
    // fallback fires whenever the map has no rows for this qual, not only when the
    // table itself is absent.
    $dbman           = $DB->get_manager();
    $coursemapexists  = $dbman->table_exists('local_rtocompliance_course_map');
    $variantsexist    = $dbman->table_exists('local_rtocompliance_qualunit_courses');

    if ($coursemapexists && !empty($programcode)) {
        local_rtocompliance_seed_course_map($programcode);
    }

    $gcuqrootcatid  = 0;
    $gcuqsubtreeids = [];
    $gcuqnormcode   = !empty($programcode) ? strtoupper(trim($programcode)) : '';
    $gcuqmaphasrows = $coursemapexists && $gcuqnormcode !== ''
        && $DB->record_exists('local_rtocompliance_course_map', ['qualcode' => $gcuqnormcode]);
    if (!$gcuqmaphasrows && !empty($programcode)) {
        $gcuqrootcatid  = local_rtocompliance_get_qual_root_category_id($programcode);
        $gcuqsubtreeids = $gcuqrootcatid > 0
            ? local_rtocompliance_get_category_subtree_ids($gcuqrootcatid)
            : [];
    }

    $rows = $DB->get_records_sql(
        "SELECT qu.id, qu.unitcode, qu.unitname, qu.courseid
         FROM {local_rtocompliance_qualunits} qu
         WHERE qu.qualbuilderid = :qbid
           AND qu.status = 'active'
           AND qu.selected = 1
         ORDER BY qu.sequenceorder ASC",
        ['qbid' => $qualbuilderid]
    );

    $units = [];
    foreach ($rows as $row) {
        $moodledone = false;

        // Build full course set: table lookup (fast), or legacy fallback.
        $courseids = [];
        $maphit    = false;

        if ($coursemapexists && $programcode && !empty($row->unitcode)) {
            $courseids = local_rtocompliance_get_courseids_for_unit_from_map(
                $programcode,
                (string)$row->unitcode
            );
            $maphit = !empty($courseids);
        }

        if (!$maphit) {
            // Legacy: QB primary + variant + category-tree BFS.
            if (!empty($row->courseid)) {
                $courseids = [(int)$row->courseid];
            }
            if ($variantsexist) {
                $variantcids = $DB->get_fieldset_sql(
                    "SELECT courseid FROM {local_rtocompliance_qualunit_courses}
                      WHERE qualunitid = :quid AND courseid IS NOT NULL",
                    ['quid' => $row->id]
                );
                if ($variantcids) {
                    $courseids = array_values(
                        array_unique(
                            array_merge($courseids, array_map('intval', $variantcids))
                        )
                    );
                }
            }
            if ($gcuqsubtreeids && !empty($row->unitcode)) {
                $catcids = local_rtocompliance_get_category_tree_courseids_for_unit(
                    $gcuqrootcatid,
                    (string)$row->unitcode,
                    $gcuqsubtreeids
                );
                if ($catcids) {
                    $courseids = array_values(array_unique(array_merge($courseids, $catcids)));
                }
            }
        }
        // Unit is complete if student finished ANY delivery course for it.
        if (!empty($courseids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'gcuq');
            $inparams['gcuquid'] = $userid;
            $moodledone = $DB->record_exists_sql(
                "SELECT 1 FROM {course_completions}
                  WHERE course $insql AND userid = :gcuquid
                    AND timecompleted IS NOT NULL AND timecompleted > 0",
                $inparams
            );
        }

        // Resolve the actual AVETMISS outcome from the enrolments table so the SoA
        // shows the correct code (RPL, CT, Competent, etc.) rather than always '20'.
        //
        // OUTCOME-ORDERING-FIX (v5.9.331): Aligned with get_qualbuilder_unit_list_with_outcomes
        // — competent outcomes ('20','51','60','81') sort first; ties break by timemodified DESC.
        // Previously used timemodified DESC only, so a later Continuing (70) enrolment could
        // mask an earlier Competent (20) — producing an incorrect outcome on the partial SoA.
        $actualoutcome = null;
        if ($programcode && !empty($row->unitcode)) {
            $enrolrec = $DB->get_record_sql(
                "SELECT outcomeidentifier
                   FROM {local_rtocompliance_enrolments} e
                   JOIN {local_rtocompliance_students} s ON s.id = e.studentid
                  WHERE s.userid           = :gcuq_euid
                    AND e.unitcode         = :gcuq_eunitcode
                    AND e.programcode      = :gcuq_eprogcode
                    AND e.outcomeidentifier IN ('20', '51', '60', '81')
                  ORDER BY CASE WHEN e.outcomeidentifier IN ('20','51','60','81') THEN 0 ELSE 1 END ASC,
                           e.timemodified DESC",
                [
                    'gcuq_euid'      => $userid,
                    'gcuq_eunitcode' => $row->unitcode,
                    'gcuq_eprogcode' => $programcode,
                ]
            );
            if ($enrolrec) {
                $actualoutcome = $enrolrec->outcomeidentifier;
            }
        }

        // SEMESTER-COPY-OUTCOME-FIX (v5.9.345): When the category-tree or course-map
        // detected Moodle completion ($moodledone = true) but the programcode-constrained
        // enrolment lookup found nothing ($actualoutcome = null), it means the student's
        // enrolment row was created without a programcode (common for semester-copy courses
        // where the RTO enters RPL/CT outcomes directly in the enrolments table but does
        // not set programcode on those rows). Falling back to '20' in that case is wrong —
        // the student's SoA would show 'Competent' when the real outcome is RPL (51) or
        // Credit Transfer (60), which is factually incorrect and could be flagged by ASQA.
        //
        // Fix: perform a secondary search WITHOUT the programcode constraint. We still
        // apply the same competent-outcome priority ordering and take the most recent
        // qualifying row. A debugging() call fires when the fallback activates so admins
        // can identify affected enrolment records.
        if ($moodledone && $actualoutcome === null && !empty($row->unitcode)) {
            $fallbackrec = $DB->get_record_sql(
                "SELECT e.outcomeidentifier
                   FROM {local_rtocompliance_enrolments} e
                   JOIN {local_rtocompliance_students} s ON s.id = e.studentid
                  WHERE s.userid           = :gcuq_fb_uid
                    AND e.unitcode         = :gcuq_fb_unitcode
                    AND e.outcomeidentifier IN ('20', '51', '60', '81')
                  ORDER BY CASE WHEN e.outcomeidentifier IN ('20','51','60','81') THEN 0 ELSE 1 END ASC,
                           e.timemodified DESC",
                [
                    'gcuq_fb_uid'      => $userid,
                    'gcuq_fb_unitcode' => $row->unitcode,
                ]
            );
            if ($fallbackrec) {
                $actualoutcome = $fallbackrec->outcomeidentifier;
                debugging(
                    'rtocompliance get_completed_units_for_qual: programcode-free enrolment fallback'
                    . ' fired for userid=' . $userid
                    . ' unitcode=' . $row->unitcode
                    . ' qualbuilderid=' . $qualbuilderid
                    . ' — resolved outcome ' . $actualoutcome
                    . '. Enrolment row has no programcode set; consider updating it to'
                    . ' programcode=' . ($programcode ?? '?') . ' for data integrity.',
                    DEBUG_DEVELOPER
                );
            }
        }

        if ($moodledone || $actualoutcome !== null) {
            // Use the actual AVETMISS outcome when known; fall back to '20' only when
            // we know Moodle says the course is done but no enrolment record exists at all.
            $units[] = [
                'code'    => $row->unitcode,
                'name'    => $row->unitname,
                'outcome' => $actualoutcome ?? '20',
            ];
        }
    }
    return $units;
}

/**
 * Returns the EARLIEST Unix timestamp when a student first completed a course,
 * using {course_completion_crit_compl} as the authoritative source.
 *
 * Moodle writes one row per criterion per student when the criterion is FIRST
 * satisfied and never updates it on grade re-saves or re-enrollments, making it
 * immune to the {course_completions}.timecompleted drift caused by grade
 * recalculation.  Falls back to {course_completions}.timecompleted when no
 * crit_compl rows exist (e.g. completion tracking set to "manual", or site has
 * not enabled completion criteria for the course).
 *
 * @param int $userid
 * @param int $courseid
 * @return int  Unix timestamp of earliest completion, or 0 when none found.
 */
function local_rtocompliance_get_initial_timecompleted(int $userid, int $courseid): int {
    global $DB;
    $ts = (int) $DB->get_field_sql(
        "SELECT MIN(timecompleted)
           FROM {course_completion_crit_compl}
          WHERE userid = :uid
            AND course = :cid
            AND timecompleted IS NOT NULL
            AND timecompleted > 0",
        ['uid' => $userid, 'cid' => $courseid]
    );
    if ($ts > 0) {
        return $ts;
    }
    // Fallback: course_completions row (may drift on grade re-saves but is
    // the only source available when completion criteria are not configured).
    $cc = (int) $DB->get_field(
        'course_completions',
        'timecompleted',
        ['userid' => $userid, 'course' => $courseid]
    );
    return $cc > 0 ? $cc : 0;
}

/**
 * v5.9.361 CERT-NUMBER-BY-TYPE: next unique certificate number for a cert type.
 *
 * Format (hyphens only): {BASEPREFIX}-{TYPECODE}-{YYYY}-{NNNN}
 *   BASEPREFIX = per-RTO 'certprefix' setting (the RTO enter 'ABC'; others their own)
 *   TYPECODE   = testamur=CER, statement=SOA, record=ROR, completion=COC
 *   YYYY       = issue year, always dynamic (date('Y')) — never hard-coded
 *   NNNN       = continuous per-type sequence (min 4 digits) beginning at the per-type
 *                'certstartnum_<type>' setting (default 1) — e.g. SoA can start at 1000.
 * e.g. ABC-SOA-2026-1000, ABC-ROR-2026-0001, ABC-CER-2026-0001, ABC-COC-2026-0001.
 *
 * @param string $certtype One of testamur|statement|record|completion.
 * @return string Unique certificate number.
 */
function local_rtocompliance_generate_cert_number(string $certtype): string {
    global $DB;

    $base = get_config('local_rtocompliance', 'certprefix') ?: 'RTO';

    $typecodes = [
        'testamur'   => 'CER',
        'statement'  => 'SOA',
        'record'     => 'ROR',
        'completion' => 'COC',
    ];
    $typecode = $typecodes[$certtype] ?? strtoupper(substr($certtype, 0, 3));

    $prefix = $base . '-' . $typecode;   // Hyphens only, e.g. ABC-SOA
    $year   = date('Y');

    // Per-type starting number (RTO setting) — lets e.g. SoA begin at 1000. Default 1.
    $start = (int) get_config('local_rtocompliance', 'certstartnum_' . $certtype);
    if ($start < 1) {
        $start = 1;
    }

    // Continuous per-type count across all years so the start number stays meaningful.
    $prefixescaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix);
    $count = (int) $DB->count_records_sql(
        "SELECT COUNT(*) FROM {local_rtocompliance_certs} WHERE certnumber LIKE ?",
        [$prefixescaped . '-%']
    );
    $sequence = $start + $count;
    $certnumber = sprintf('%s-%s-%04d', $prefix, $year, $sequence);

    // Collision guard: step past any existing row (race window + gaps from voided certs).
    $guard = 0;
    while ($DB->record_exists('local_rtocompliance_certs', ['certnumber' => $certnumber]) && $guard++ < 5000) {
        $sequence++;
        $certnumber = sprintf('%s-%s-%04d', $prefix, $year, $sequence);
    }

    return $certnumber;
}

/**
 * COMPLIANCE-MAP (v5.9.383): the feature directory, grouped by Standards-for-RTOs
 * 2025 Quality Area. Single source of truth shared by the Compliance Map page.
 *
 * @return array List of ['title', 'color', 'modules' => [['url','icon','title','desc','standards'?], ...]].
 */
function local_rtocompliance_compliance_modules(): array {
    // Titles and descriptions are returned as HTML (the caller prints them as markup).
    $txt = function (string $key): string {
        return s(get_string($key, 'local_rtocompliance'));
    };
    $cat = function (string $key) use ($txt): string {
        return $txt('lib_cm_cat_' . $key) . '<br>' . html_writer::span($txt('lib_cm_cat_' . $key . '_ref'), 'clause-ref');
    };
    return [
        [
            'title' => $cat('qa1'),
            'color' => 'amber',
            'modules' => [
                ['url' => '/local/rtocompliance/tas.php', 'icon' => 'clipboard-list', 'title' => $txt('lib_cm_training'), 'desc' => $txt('lib_cm_training_desc'), 'standards' => '1.1, 1.2'],
                ['url' => '/local/rtocompliance/tas.php', 'icon' => 'check-circle', 'title' => $txt('lib_cm_assessmentplan'), 'desc' => $txt('lib_cm_assessmentplan_desc'), 'standards' => '1.3, 1.4'],
                ['url' => '/local/rtocompliance/validation.php', 'icon' => 'badge-check', 'title' => $txt('lib_cm_validation'), 'desc' => $txt('lib_cm_validation_desc'), 'standards' => '1.5'],
                ['url' => '/local/rtocompliance/rpl.php', 'icon' => 'repeat', 'title' => $txt('lib_cm_recognitionofpriorlearni'), 'desc' => $txt('lib_cm_recognitionofpriorlearni_desc'), 'standards' => '1.6, 1.7'],
                ['url' => '/local/rtocompliance/transitions.php', 'icon' => 'refresh-cw', 'title' => $txt('lib_cm_trainingproducttransitio'), 'desc' => $txt('lib_cm_trainingproducttransitio_desc'), 'standards' => 'Clause 14'],
                ['url' => '/local/rtocompliance/tas.php#tas-section-7', 'icon' => 'building-2', 'title' => $txt('lib_cm_facilitiesresourcesandeq'), 'desc' => $txt('lib_cm_facilitiesresourcesandeq_desc'), 'standards' => '1.8'],
            ],
        ],
        [
            'title' => $cat('qa2'),
            'color' => 'blue',
            'modules' => [
                ['url' => '/local/rtocompliance/marketing_info.php', 'icon' => 'info', 'title' => $txt('lib_cm_marketinginformation'), 'desc' => $txt('lib_cm_marketinginformation_desc'), 'standards' => '2.1'],
                ['url' => '/local/rtocompliance/students.php', 'icon' => 'clipboard-check', 'title' => $txt('lib_cm_preenrolmentsuitability'), 'desc' => $txt('lib_cm_preenrolmentsuitability_desc'), 'standards' => '2.2'],
                ['url' => '/local/rtocompliance/student_support.php', 'icon' => 'users', 'title' => $txt('lib_cm_studentsupport'), 'desc' => $txt('lib_cm_studentsupport_desc'), 'standards' => '2.3, 2.4, 2.5, 2.6'],
                ['url' => '/local/rtocompliance/complaints.php', 'icon' => 'message-circle', 'title' => $txt('lib_cm_feedbackcomplaintsandapp'), 'desc' => $txt('lib_cm_feedbackcomplaintsandapp_desc'), 'standards' => '2.7, 2.8'],
            ],
        ],
        [
            'title' => $cat('qa3'),
            'color' => 'green',
            'modules' => [
                ['url' => '/local/rtocompliance/workforce_management.php', 'icon' => 'user-check', 'title' => $txt('lib_cm_vetworkforcemanagement'), 'desc' => $txt('lib_cm_vetworkforcemanagement_desc'), 'standards' => '3.1'],
                ['url' => '/local/rtocompliance/trainers.php', 'icon' => 'graduation-cap', 'title' => $txt('lib_cm_trainerandassessorcompet'), 'desc' => $txt('lib_cm_trainerandassessorcompet_desc'), 'standards' => '3.2, 3.3'],
            ],
        ],
        [
            'title' => $cat('qa4'),
            'color' => 'purple',
            'modules' => [
                ['url' => '/local/rtocompliance/governance.php', 'icon' => 'building', 'title' => $txt('lib_cm_leadershipandaccountabil'), 'desc' => $txt('lib_cm_leadershipandaccountabil_desc'), 'standards' => '4.1, 4.2'],
                ['url' => '/local/rtocompliance/risk.php', 'icon' => 'alert-triangle', 'title' => $txt('lib_cm_riskmanagement'), 'desc' => $txt('lib_cm_riskmanagement_desc'), 'standards' => '4.3'],
                ['url' => '/local/rtocompliance/complaints.php?tab=improvement', 'icon' => 'refresh-cw', 'title' => $txt('lib_cm_continuousimprovement'), 'desc' => $txt('lib_cm_continuousimprovement_desc'), 'standards' => '4.4'],
            ],
        ],
        [
            'title' => $cat('pg'),
            'color' => 'rose',
            'modules' => [
                ['url' => '/local/rtocompliance/thirdparty.php', 'icon' => 'link', 'title' => $txt('lib_cm_thirdpartyarrangements'), 'desc' => $txt('lib_cm_thirdpartyarrangements_desc'), 'standards' => '2.1, 4.2'],
                ['url' => '/local/rtocompliance/feeprotection.php', 'icon' => 'wallet', 'title' => $txt('lib_cm_feeprotection'), 'desc' => $txt('lib_cm_feeprotection_desc'), 'standards' => '2.3, 2.4'],
                ['url' => '/local/rtocompliance/insurance.php', 'icon' => 'shield', 'title' => $txt('lib_cm_insuranceregister'), 'desc' => $txt('lib_cm_insuranceregister_desc'), 'standards' => '2.3'],
                ['url' => '/local/rtocompliance/certificates.php', 'icon' => 'award', 'title' => $txt('lib_cm_certificatesandintegrity'), 'desc' => $txt('lib_cm_certificatesandintegrity_desc'), 'standards' => '2.3, 2.4'],
                ['url' => '/local/rtocompliance/governance.php?tab=adc', 'icon' => 'clipboard-check', 'title' => $txt('lib_cm_fitandproperpersonrequir'), 'desc' => $txt('lib_cm_fitandproperpersonrequir_desc'), 'standards' => '4.1, 4.2'],
            ],
        ],
        [
            'title' => $cat('data'),
            'color' => 'teal',
            'modules' => [
                ['url' => '/local/rtocompliance/natexport.php', 'icon' => 'download', 'title' => $txt('lib_cm_natavetmissexport'), 'desc' => $txt('lib_cm_natavetmissexport_desc'), 'standards' => get_string('lib_cm_std_dataprovision', 'local_rtocompliance')],
                ['url' => '/local/rtocompliance/surveys.php', 'icon' => 'bar-chart-2', 'title' => $txt('lib_cm_qualityindicatorsurveys'), 'desc' => $txt('lib_cm_qualityindicatorsurveys_desc'), 'standards' => get_string('lib_cm_std_qidata', 'local_rtocompliance')],
            ],
        ],
        [
            'title' => s(get_string('lib_cm_cat_admin', 'local_rtocompliance')),
            'color' => 'slate',
            'modules' => [
                ['url' => '/local/rtocompliance/qualbuilder.php', 'icon' => 'briefcase', 'title' => $txt('lib_cm_qualificationbuilder'), 'desc' => $txt('lib_cm_qualificationbuilder_desc')],
                ['url' => '/local/rtocompliance/audit.php', 'icon' => 'file-clock', 'title' => $txt('lib_cm_auditlog'), 'desc' => $txt('lib_cm_auditlog_desc')],
                ['url' => '/local/rtocompliance/deadlines.php', 'icon' => 'calendar', 'title' => $txt('lib_cm_deadlines'), 'desc' => $txt('lib_cm_deadlines_desc')],
                ['url' => '/admin/settings.php?section=local_rtocompliance_settings', 'icon' => 'settings', 'title' => $txt('lib_cm_settings'), 'desc' => $txt('lib_cm_settings_desc')],
                ['url' => '/local/rtocompliance/support.php', 'icon' => 'book-open', 'title' => $txt('lib_cm_supportdocs'), 'desc' => $txt('lib_cm_supportdocs_desc')],
            ],
        ],
    ];
}

/**
 * RPL-OUTCOME-BRIDGE (v5.9.381): write an approved RPL / Credit Transfer decision
 * into the results register so it flows to Student Results, certificates and the
 * AVETMISS NAT export. RPL granted = outcome 51, Credit Transfer = outcome 60.
 * manualoutcome=1 so the auto-grading observer never overwrites it. A Credit
 * Transfer is not delivered/assessed by this RTO, so scheduled hours are zeroed
 * and delivery mode set to "not applicable" (90). Writes ONLY to the plugin
 * register — never Moodle {user_enrolments} or {course_completions}.
 *
 * @param int $studentid
 * @param string $unitcode
 * @param string $unitname
 * @param string $qualcode
 * @param string $qualname
 * @param string $rpltype
 * @param int $decisiondate
 * @return bool true if a register row was written/updated.
 */
function local_rtocompliance_apply_rpl_outcome(
    int $studentid,
    string $unitcode,
    string $unitname,
    string $qualcode,
    string $qualname,
    string $rpltype,
    int $decisiondate = 0
): bool {
    global $DB;
    $unitcode = strtoupper(trim($unitcode));
    if ($studentid <= 0 || $unitcode === '') {
        return false;
    }
    $isct    = ($rpltype === 'credit_transfer');
    $outcome = $isct ? '60' : '51';
    $now     = time();
    // OUTCOME-DATE (v6.3.30): AVETMISS activity dates come from the assessor's DECISION date
    // when the caller supplies one, not from the moment the form was saved. Back-entering a
    // credit transfer decided in a prior collection period used to stamp it with "now", which
    // moved the activity into the wrong collection year: the earlier NAT file was short a
    // record and the current one carried an activity that did not happen in it. A future
    // decision date is ignored (falls back to now) so a mistyped year cannot post forward.
    $activityts = ($decisiondate > 0 && $decisiondate <= $now) ? $decisiondate : $now;

    // RPL-RESTORE (v6.3.27): select the delivery columns too — they are stashed below.
    // v6.3.30: TRIM() as well as UPPER(), matching holds_granted_credit(). Without it a stored
    // code carrying stray whitespace failed to match here and a second courseid = 0 row was
    // inserted, while the duplicate guard in process_enrolment_task would have found it.
    $existing = $DB->get_records_select(
        'local_rtocompliance_enrolments',
        'studentid = :sid AND UPPER(TRIM(unitcode)) = :uc',
        ['sid' => $studentid, 'uc' => $unitcode],
        'id ASC',
        'id, deliverymode, scheduledhours, prerpldeliverymode, prerplscheduledhours, assessmentdate',
        0,
        1
    );
    if ($existing) {
        $row = reset($existing);
        $upd = (object)[
            'id'                => $row->id,
            'outcomeidentifier' => $outcome,
            'manualoutcome'     => 1,
            'status'            => 'completed',
            'timemodified'      => $now,
        ];
        if ($qualcode !== '') {
            $upd->programcode = $qualcode;
        }
        if ($qualname !== '') {
            $upd->programname = $qualname;
        }
        if ($unitname !== '') {
            $upd->unitname = $unitname;
        }
        // RPL-UPDATE-DELIVERY-FIX (v5.9.416): both RPL (51) and Credit Transfer (60)
        // involve NO delivery, so the unit must report delivery mode 90 (not
        // applicable). Previously only CT set mode 90 on the update path, so an RPL
        // granted over an existing delivery enrolment kept delivery mode 10
        // (classroom) and its original delivered hours — NCVER then saw an RPL unit
        // reported as classroom-delivered. Set mode 90 for both; zero the scheduled
        // hours for CT (national recognition attracts none).
        // RPL-RESTORE (v6.3.27): remember what this enrolment looked like BEFORE the
        // RPL/CT outcome overwrote it, so retracting the decision can put it back.
        // Previously apply() set deliverymode 90 (and zeroed hours for CT) and retract()
        // restored only the outcome — leaving a reversed classroom enrolment reported to
        // NCVER as "continuing" with delivery mode "not applicable", and a reversed credit
        // transfer with its scheduled hours permanently zeroed.
        // Only stash on the FIRST application: if a decision is approved, reversed and
        // approved again, the values kept must still be the genuine pre-RPL ones.
        if ($row->prerpldeliverymode === null) {
            $upd->prerpldeliverymode = (string) $row->deliverymode;
        }
        if ($isct && $row->prerplscheduledhours === null) {
            $upd->prerplscheduledhours = ($row->scheduledhours === null) ? null : (int) $row->scheduledhours;
        }
        $upd->deliverymode = '90';
        if ($isct) {
            $upd->scheduledhours = 0;
        }
        // OUTCOME-DATE (v6.3.30): stamp the assessment date from the decision date ONLY when the
        // row does not already carry one. The delivery dates on an existing enrolment are real
        // reported data and nothing stashes them for restoration on retract (unlike delivery mode
        // and scheduled hours, v6.3.27), so overwriting them here would be a one-way loss.
        if (empty($row->assessmentdate)) {
            $upd->assessmentdate = $activityts;
        }
        $DB->update_record('local_rtocompliance_enrolments', $upd);
        return true;
    }

    $row = new stdClass();
    $row->studentid         = $studentid;
    $row->courseid          = 0; // RPL/CT is not tied to a Moodle course.
    $row->programcode       = ($qualcode !== '') ? $qualcode : null;
    $row->programname       = ($qualname !== '') ? $qualname : null;
    $row->unitcode          = $unitcode;
    $row->unitname          = ($unitname !== '') ? $unitname : null;
    $row->outcomeidentifier = $outcome;
    $row->manualoutcome     = 1;
    // P3-2 (v5.9.387): both RPL and Credit Transfer involve no delivery, so delivery
    // mode is 90 (not applicable) — RPL was previously reported as 10 (classroom).
    $row->deliverymode      = '90';
    $row->fundingsourcenat  = '30';
    $row->vetflag           = 'Y';
    $row->vetinschoolsflag  = 'N';
    $row->commencingprogramid = '3';
    $row->feecharged        = 'Y';
    $row->scheduledhours    = $isct ? 0 : null;
    $row->status            = 'completed';
    $row->assessmentdate    = $activityts;
    // A-P1-2 (v5.9.387): populate activitystartdate so RPL/CT rows are not silently
    // excluded from NAT00120/NAT00060 (whose filter is activitystartdate <= periodend,
    // which drops NULLs) and so the exported start-date field is not blank.
    $row->activitystartdate = $activityts;
    $row->activityenddate   = $activityts;
    $row->timecreated       = $now;
    $row->timemodified      = $now;
    try {
        $DB->insert_record('local_rtocompliance_enrolments', $row);
    } catch (\dml_exception $e) {
        return false;
    }
    return true;
}

/**
 * MANUAL-CERT-OUTCOME (v6.3.30) — resolve the AVETMISS national outcome identifier this
 * student actually holds for a unit code, from the results register.
 *
 * The manual "Issue certificate" form takes units as free text and used to stamp every one of
 * them '20' (competency achieved/pass). For a unit granted by credit transfer (60) or RPL (51)
 * that prints a factually wrong AQF document: the RTO certifies as assessed a unit it never
 * delivered or assessed. Callers should use this to label a manually entered unit with the
 * outcome on file, falling back to '20' only when the register knows nothing about it.
 *
 * Only COMPETENT outcomes are returned by default. A student may well hold a 70 (continuing)
 * row for a unit they were also resulted outside the plugin, and stamping "Continuing enrolment"
 * onto an issued Statement of Attainment would be worse than the '20' this replaced — the caller
 * falls back to '20' on null, which is the historical behaviour. Pass $competentonly = false only
 * where a non-competent outcome is genuinely wanted.
 *
 * @param  int    $userid        Moodle user id
 * @param  string $unitcode      national unit code
 * @param  bool   $competentonly restrict to 20/51/60/81 (default)
 * @return string|null           AVETMISS outcome identifier, or null when nothing qualifies
 */
function local_rtocompliance_resolve_unit_outcome_for_user(
    int $userid,
    string $unitcode,
    bool $competentonly = true
): ?string {
    global $DB;
    $unitcode = strtoupper(trim($unitcode));
    if ($userid <= 0 || $unitcode === '') {
        return null;
    }
    $dbman = $DB->get_manager();
    if (
        !$dbman->table_exists('local_rtocompliance_enrolments')
            || !$dbman->table_exists('local_rtocompliance_students')
    ) {
        return null;
    }
    try {
        // get_records_sql(..., 0, 1) rather than get_record_sql(): a student can legitimately hold
        // more than one row for a unit (a legacy credit row alongside a delivery row), and
        // get_record_sql() emits "found more than one record" debugging in exactly that case.
        // The ORDER BY already decides which one wins.
        $recs = $DB->get_records_sql(
            "SELECT e.id, e.outcomeidentifier
               FROM {local_rtocompliance_enrolments} e
               JOIN {local_rtocompliance_students} s ON s.id = e.studentid
              WHERE s.userid = :uid
                AND UPPER(TRIM(e.unitcode)) = :uc
                AND e.outcomeidentifier IS NOT NULL AND e.outcomeidentifier <> ''"
                . ($competentonly ? " AND e.outcomeidentifier IN ('20','51','60','81')" : '') . "
           ORDER BY CASE WHEN e.outcomeidentifier IN ('20','51','60','81') THEN 0 ELSE 1 END ASC,
                    e.timemodified DESC, e.id DESC",
            ['uid' => $userid, 'uc' => $unitcode],
            0,
            1
        );
    } catch (\dml_exception $e) {
        return null;
    }
    $rec = $recs ? reset($recs) : null;
    return $rec ? (string) $rec->outcomeidentifier : null;
}

/**
 * NOMINAL-HOURS (v5.9.418) — resolve the authoritative nominal hours for a unit code
 * from the local reference table. Prefers the RTO's configured reporting state
 * (setting defaultreportingstate), then falls back to the NCVER nationally-agreed
 * value (state = 'NAT'). Returns ['nominalhours','state','sourceref'] or null.
 *
 * @param string $unitcode
 * @return array|null
 */
function local_rtocompliance_lookup_nominalhours(string $unitcode): ?array {
    global $DB;
    $unitcode = strtoupper(trim($unitcode));
    if ($unitcode === '' || !$DB->get_manager()->table_exists('local_rtocompliance_nominalhours')) {
        return null;
    }
    $state = strtoupper(trim((string) (get_config('local_rtocompliance', 'defaultreportingstate') ?: 'NAT')));
    // Try the reporting state first, then the national baseline.
    foreach (array_unique([$state, 'NAT']) as $st) {
        $row = $DB->get_record(
            'local_rtocompliance_nominalhours',
            ['unitcode' => $unitcode, 'state' => $st],
            'nominalhours, state, sourceref'
        );
        if ($row) {
            return ['nominalhours' => (int) $row->nominalhours, 'state' => $row->state, 'sourceref' => $row->sourceref];
        }
    }
    return null;
}

/**
 * NOMINAL-HOURS (v5.9.418) — upsert a nominal-hours reference row (unique on
 * unitcode+state). Used by the NCVER/state import. Returns 'created'|'updated'|'skip'.
 *
 * @param string $unitcode
 * @param int    $hours
 * @param string $state
 * @param string $sourceref
 * @param string $trainingpackage
 * @return string
 */
function local_rtocompliance_upsert_nominalhours(
    string $unitcode,
    int $hours,
    string $state = 'NAT',
    string $sourceref = '',
    string $trainingpackage = ''
): string {
    global $DB;
    $unitcode = strtoupper(trim($unitcode));
    $state = strtoupper(trim($state)) ?: 'NAT';
    if ($unitcode === '' || $hours < 0) {
        return 'skip';
    }
    $now = time();
    $existing = $DB->get_record('local_rtocompliance_nominalhours', ['unitcode' => $unitcode, 'state' => $state]);
    if ($existing) {
        $existing->nominalhours    = $hours;
        $existing->sourceref       = $sourceref !== '' ? $sourceref : $existing->sourceref;
        $existing->trainingpackage = $trainingpackage !== '' ? $trainingpackage : $existing->trainingpackage;
        $existing->timemodified    = $now;
        $DB->update_record('local_rtocompliance_nominalhours', $existing);
        return 'updated';
    }
    $DB->insert_record(
        'local_rtocompliance_nominalhours',
        (object) [
            'unitcode'        => $unitcode,
            'state'           => $state,
            'nominalhours'    => $hours,
            'trainingpackage' => $trainingpackage ?: null,
            'sourceref'       => $sourceref ?: null,
            'timecreated'     => $now,
            'timemodified'    => $now,
        ]
    );
    return 'created';
}

/**
 * NOMINAL HOURS PHASE 4 (v5.9.421) — authoritative total nominal hours for a whole
 * qualification, resolved by code. Used to pre-fill the TAS "Total Nominal Hours"
 * (which feeds the AQF volume-of-learning justification, Standard 1.1/1.2) so the
 * document is populated from the plugin's own data rather than left blank or hand-keyed.
 *
 * Resolution order (first non-zero wins):
 *   1) the Qualification Builder product's stored nominalhours (Phase 2 rolls this up on save);
 *   2) the live sum of the qualification's unit nominalhours (local_rtocompliance_qualunits);
 *   3) the sum resolved per unit from the authoritative reference table
 *      (local_rtocompliance_nominalhours) for the RTO's reporting jurisdiction.
 *
 * @param string $qualcode qualification code (e.g. BSB50420)
 * @return int total nominal hours (0 if none can be resolved)
 */
function local_rtocompliance_qual_nominal_total(string $qualcode): int {
    global $DB;
    $qualcode = strtoupper(trim($qualcode));
    if ($qualcode === '' || !$DB->get_manager()->table_exists('local_rtocompliance_qualbuilder')) {
        return 0;
    }
    // 1) Stored product total (most recent product row for this code).
    $products = $DB->get_records(
        'local_rtocompliance_qualbuilder',
        ['qualificationcode' => $qualcode],
        'id DESC',
        'id, nominalhours',
        0,
        1
    );
    $product = $products ? reset($products) : null;
    if ($product && (int) $product->nominalhours > 0) {
        return (int) $product->nominalhours;
    }

    // Gather the qualification's units (for paths 2 and 3).
    $units = [];
    if ($product && $DB->get_manager()->table_exists('local_rtocompliance_qualunits')) {
        $units = $DB->get_records(
            'local_rtocompliance_qualunits',
            ['qualbuilderid' => $product->id],
            '',
            'id, unitcode, nominalhours'
        );
    }

    // 2) Live sum of the stored per-unit hours.
    if ($units) {
        $sum = 0;
        foreach ($units as $u) {
            $sum += (int) $u->nominalhours;
        }
        if ($sum > 0) {
            return $sum;
        }
    }

    // 3) Resolve each unit from the authoritative reference table.
    if ($units) {
        $sum = 0;
        foreach ($units as $u) {
            $r = local_rtocompliance_lookup_nominalhours((string) $u->unitcode);
            if ($r !== null) {
                $sum += (int) $r['nominalhours'];
            }
        }
        return $sum;
    }

    return 0;
}

/**
 * PRE-ENROLMENT READINESS (v5.9.423) — consolidate the four ASQA pre-enrolment gates for
 * one student into an audit-ready signal. This does NOT create or block any Moodle
 * enrolment (the plugin only reads Moodle); it surfaces whether the pre-enrolment
 * obligations were met so gaps are visible before results/certificates flow.
 *
 * The four gates (all evidenced from the plugin's own suitability + student records):
 *   1) suitability   — a completed suitability review exists with a genuine decision
 *                       (Standard 2 PI 2 — the RTO assessed the learner's suitability);
 *   2) declaration   — the student signed the pre-enrolment declaration / informed-consent
 *                       attestation (procedural fairness / informed decision);
 *   3) usi           — the student's USI is verified with the Registry (Clause 12);
 *   4) information    — pre-enrolment information was provided to the learner, evidenced by
 *                       the suitability form having been issued and completed (the informed-
 *                       decision touchpoint) — the RTO's handbook/course-guide provision.
 *
 * @param int $userid Moodle user id of the student
 * @return array {
 *     gates: [key => ['label'=>, 'ok'=>bool, 'detail'=>string, 'warn'=>bool]],
 *     ready: bool (all gates ok),
 *     metcount: int, total: int
 * }
 */
function local_rtocompliance_preenrolment_readiness(int $userid): array {
    global $DB;

    $gates = [
        'suitability'  => ['label' => get_string('lib_pre_suit', 'local_rtocompliance'), 'ok' => false,
            'detail' => get_string('lib_pre_suit_none', 'local_rtocompliance'), 'warn' => false],
        'declaration'  => ['label' => get_string('lib_pre_decl', 'local_rtocompliance'), 'ok' => false,
            'detail' => get_string('lib_pre_decl_none', 'local_rtocompliance'), 'warn' => false],
        'usi'          => ['label' => get_string('lib_pre_usi', 'local_rtocompliance'), 'ok' => false,
            'detail' => get_string('lib_pre_usi_none', 'local_rtocompliance'), 'warn' => false],
        'information'  => ['label' => get_string('lib_pre_info', 'local_rtocompliance'), 'ok' => false,
            'detail' => get_string('lib_pre_info_none', 'local_rtocompliance'), 'warn' => false],
    ];

    // --- Suitability + declaration + information (from the latest suitability review) ---
    if ($DB->get_manager()->table_exists('local_rtocompliance_suitability')) {
        $srecs = $DB->get_records('local_rtocompliance_suitability', ['userid' => $userid], 'timemodified DESC', '*', 0, 1);
        $s = $srecs ? reset($srecs) : null;
        if ($s) {
            // Resolve the effective outcome (override wins over engine status).
            $outcome = trim((string) ($s->override_outcome ?: $s->trainer_decision ?: $s->status));
            $done = $outcome !== '' && $outcome !== 'pending' && !empty($s->timecompleted);
            if ($done) {
                if ($outcome === 'not_suitable') {
                    // Reviewed, but the outcome was "not suitable" — a genuine flag, not a pass.
                    $gates['suitability']['ok'] = false;
                    $gates['suitability']['warn'] = true;
                    $gates['suitability']['detail'] = get_string('lib_pre_suit_notsuitable', 'local_rtocompliance');
                } else {
                    $gates['suitability']['ok'] = true;
                    $lbl = get_string(
                        ($outcome === 'suitable_with_support') ? 'lib_pre_suit_withsupport' : 'lib_pre_suit_suitable',
                        'local_rtocompliance'
                    );
                    $gates['suitability']['detail'] = !empty($s->timecompleted)
                        ? get_string(
                            'lib_pre_suit_dated',
                            'local_rtocompliance',
                            (object) ['outcome' => $lbl, 'date' => userdate($s->timecompleted, '%d %b %Y')]
                        )
                        : $lbl;
                }
            } else if (!empty($s->timesent)) {
                $gates['suitability']['warn'] = true;
                $gates['suitability']['detail'] = get_string('lib_pre_suit_sent', 'local_rtocompliance');
            }

            // Declaration: student typed-name signature on the attestation.
            if (!empty($s->declaration_signed_at)) {
                $gates['declaration']['ok'] = true;
                $gates['declaration']['detail'] = !empty($s->declaration_name)
                    ? get_string(
                        'lib_pre_decl_signedby',
                        'local_rtocompliance',
                        (object) ['date' => userdate($s->declaration_signed_at, '%d %b %Y'), 'name' => s($s->declaration_name)]
                    )
                    : get_string('lib_pre_decl_signed', 'local_rtocompliance', userdate($s->declaration_signed_at, '%d %b %Y'));
            }

            // Information provided: the suitability form was issued to the student and it
            // carries the informed-decision content — completion evidences receipt.
            if (!empty($s->timecompleted)) {
                $gates['information']['ok'] = true;
                $gates['information']['detail'] = get_string('lib_pre_info_completed', 'local_rtocompliance', userdate($s->timecompleted, '%d %b %Y'));
            } else if (!empty($s->timesent)) {
                $gates['information']['warn'] = true;
                $gates['information']['detail'] = get_string('lib_pre_info_issued', 'local_rtocompliance', userdate($s->timesent, '%d %b %Y'));
            }
        }
    }

    // --- USI verified (student record) ---
    if ($DB->get_manager()->table_exists('local_rtocompliance_students')) {
        $stu = $DB->get_record(
            'local_rtocompliance_students',
            ['userid' => $userid],
            'id, usi, usiverified, usiexempt'
        );
        if ($stu) {
            if (local_rtocompliance_usi_is_verified($stu->usiverified)) {
                $gates['usi']['ok'] = true;
                $gates['usi']['detail'] = get_string('lib_pre_usi_verified', 'local_rtocompliance');
            } else if (!empty($stu->usiexempt)) {
                // USI-EXEMPTION (v6.3.19): an exempt student meets this gate.
                $gates['usi']['ok'] = true;
                $gates['usi']['label'] = get_string('lib_pre_usi_orexempt', 'local_rtocompliance');
                $gates['usi']['detail'] = get_string('lib_pre_usi_exempt', 'local_rtocompliance');
            } else if (!empty($stu->usi)) {
                $gates['usi']['warn'] = true;
                $gates['usi']['detail'] = get_string('lib_pre_usi_unverified', 'local_rtocompliance');
            }
        }
    }

    $met = 0;
    foreach ($gates as $g) {
        if ($g['ok']) {
            $met++;
        }
    }

    return [
        'gates'    => $gates,
        'ready'    => $met === count($gates),
        'metcount' => $met,
        'total'    => count($gates),
    ];
}

/**
 * RPL-CT-RETRACT (v5.9.416) — reverse a previously-posted RPL/CT competency when the
 * decision is changed away from approved/partially-approved. Without this, an approved
 * RPL/CT that was later set to Not Approved / Pending left the competent outcome
 * (51/60) sitting in the results register — the unit stayed competent, counted toward
 * completion and could be pulled onto a testamur and into AVETMISS (over-reporting).
 *
 * Retraction rule: find the plugin's own manual RPL/CT row for (student, unit). If it
 * was CREATED by the RPL/CT grant (courseid = 0), delete it — it only existed because
 * the credit was granted. If the grant had merely UPDATED an existing delivery
 * enrolment (courseid > 0), revert its outcome to '70' (continuing activity) and clear
 * the manual flag, preserving the underlying delivery record.
 *
 * @param int    $studentid
 * @param string $unitcode
 * @return bool true if a row was retracted
 */
function local_rtocompliance_retract_rpl_outcome(int $studentid, string $unitcode): bool {
    global $DB;
    $unitcode = strtoupper(trim($unitcode));
    if ($studentid <= 0 || $unitcode === '') {
        return false;
    }
    $rows = $DB->get_records_select(
        'local_rtocompliance_enrolments',
        // v6.3.30: TRIM() as well as UPPER(), so retraction matches exactly the rows
            // apply_rpl_outcome() can create or convert. Without it, a code stored with stray
            // whitespace could be granted but not withdrawn.
            'studentid = :sid AND UPPER(TRIM(unitcode)) = :uc AND manualoutcome = 1 '
            . "AND outcomeidentifier IN ('51','60')",
        ['sid' => $studentid, 'uc' => $unitcode],
        'id ASC'
    );
    if (!$rows) {
        return false;
    }
    $now = time();
    foreach ($rows as $row) {
        if ((int) $row->courseid === 0) {
            // Created by the RPL/CT itself — there is no delivery to restore.
            $DB->delete_records('local_rtocompliance_enrolments', ['id' => $row->id]);
        } else {
            // RPL-RESTORE (v6.3.27): put the delivery values back. apply() overwrote
            // deliverymode with 90 (and zeroed hours for CT); restoring only the outcome
            // left this enrolment reported as "continuing" with no delivery mode.
            $upd = (object) [
                'id'                => $row->id,
                'outcomeidentifier' => '70',
                'manualoutcome'     => 0,
                'timemodified'      => $now,
            ];
            if ($row->prerpldeliverymode !== null && $row->prerpldeliverymode !== '') {
                $upd->deliverymode = (string) $row->prerpldeliverymode;
            }
            if ($row->prerplscheduledhours !== null) {
                $upd->scheduledhours = (int) $row->prerplscheduledhours;
            }
            // Clear the stash so a later approval records fresh pre-RPL values.
            $upd->prerpldeliverymode   = null;
            $upd->prerplscheduledhours = null;
            $DB->update_record('local_rtocompliance_enrolments', $upd);
        }
    }
    return true;
}

/**
 * USI-STATUS-UNIFY (v5.9.413) — single authoritative test of whether USI
 * verification is set up, recognising BOTH supported methods so every page
 * agrees. Previously the dashboard (index.php) judged setup from the LEGACY
 * local-file keys (usi_certificate_path + usi_organization_id) while the
 * dedicated Machine Credential page (usi_settings.php) judged it from the
 * per-tenant platform status — so a SaaS RTO whose credential is stored on the
 * platform saw "USI verification is not yet set up" on the dashboard even though
 * the setup page correctly said "configured and ready". This helper is the one
 * source of truth.
 *
 * USI is considered configured if EITHER:
 *   (a) PER-TENANT PLATFORM method (recommended, lms-labs.com SaaS): the API
 *       connection is set (apiurl + siteid + apikey) AND a per-tenant machine
 *       credential has been uploaded/confirmed — signalled by the usi_cert_uploaded
 *       flag (set on a successful upload or a certReady status ping) or by the
 *       platform having pushed the credential path back (usi_certificate_path); OR
 *   (b) LEGACY LOCAL-FILE method (self-hosted single-tenant): a machine credential
 *       file path on this server plus the organisation code.
 *
 * @return bool
 */
function local_rtocompliance_usi_is_configured(): bool {
    $apiurl = trim((string) get_config('local_rtocompliance', 'apiurl'));
    $siteid = trim((string) get_config('local_rtocompliance', 'siteid'));
    $apikey = trim((string) get_config('local_rtocompliance', 'apikey'));
    $apiconfigured = ($apiurl !== '' && $siteid !== '' && $apikey !== '');

    $certpath     = trim((string) get_config('local_rtocompliance', 'usi_certificate_path'));
    $certuploaded = (bool) get_config('local_rtocompliance', 'usi_cert_uploaded');

    // (a) PLATFORM method (v5.9.452, credential-broker-only): the machine credential is
    // held on lms-labs.com, which verifies USIs on this site's behalf. USI is ready when
    // the platform connection is configured (apiurl + siteid + apikey) AND the platform
    // has signalled a credential is present (usi_cert_uploaded — set by the webhook push
    // or a first successful verification). The keystore is no longer stored in Moodle, so
    // this no longer looks for a local cert file.
    if ($apiconfigured && $certuploaded) {
        return true;
    }
    // (b) Legacy local-file method — only relevant to old self-hosted single-tenant
    // installs that still have a server-local keystore path set (never used on SaaS).
    $orgid = trim((string) get_config('local_rtocompliance', 'usi_organization_id'));
    if ($certpath !== '' && $orgid !== '') {
        return true;
    }
    return false;
}

/**
 * F3 (v5.9.389): the RTO details that are AQF-mandatory on a certificate. Returns
 * a list of human labels for any that are not yet configured, so issuance can be
 * refused rather than producing a certificate with a blank provider code/signatory.
 *
 * @return string[] missing mandatory setting labels (empty = all present)
 */
function local_rtocompliance_missing_cert_settings(): array {
    $missing = [];
    if (trim((string) get_config('local_rtocompliance', 'rtoname')) === '') {
        $missing[] = get_string('lib_missing_rtoname', 'local_rtocompliance');
    }
    if (trim((string) get_config('local_rtocompliance', 'rtocode')) === '') {
        $missing[] = get_string('lib_missing_rtocode', 'local_rtocompliance');
    }
    if (trim((string) get_config('local_rtocompliance', 'signatoryname')) === '') {
        $missing[] = get_string('lib_missing_signatory', 'local_rtocompliance');
    }
    return $missing;
}

/**
 * F1 (v5.9.389): JSON snapshot of the RTO identity settings at issue time, stored on
 * the cert so a later settings change cannot rewrite an already-issued certificate.
 */
function local_rtocompliance_cert_issue_snapshot(): string {
    $snap = [];
    foreach (['rtoname', 'rtocode', 'signatoryname', 'signatorytitle', 'aqfstatement'] as $k) {
        $snap[$k] = (string) (get_config('local_rtocompliance', $k) ?: '');
    }
    return json_encode($snap);
}

/**
 * MOODLE-COMPLETION-LINK (v5.9.406): the set of Moodle courses this user has
 * COMPLETED (course_completions.timecompleted set). READ-ONLY — used to show the
 * effective competency on the results screens: a unit that is not yet finalised in
 * the plugin register but whose delivery course is complete in Moodle displays as
 * Competent. Persisting it to the register (for NAT export / certificates) is done
 * by the completion reconciler ("Sync results from Moodle completions").
 *
 * @param int $userid
 * @return array [courseid => timecompleted]
 */
function local_rtocompliance_moodle_completed_courses(int $userid): array {
    global $DB;
    if ($userid <= 0 || !$DB->get_manager()->table_exists('course_completions')) {
        return [];
    }
    $out = [];
    try {
        $rs = $DB->get_records_select(
            'course_completions',
            'userid = :uid AND timecompleted IS NOT NULL AND timecompleted > 0',
            ['uid' => $userid],
            '',
            'course, timecompleted'
        );
        foreach ($rs as $r) {
            $out[(int) $r->course] = (int) $r->timecompleted;
        }
    } catch (\Throwable $e) {
        return [];
    }
    return $out;
}

/**
 * MOODLE-COMPLETION-LINK (v5.9.406): the EFFECTIVE AVETMISS outcome for a unit,
 * factoring in Moodle course completion. If the register outcome is not a finalised
 * result (blank / 00 / 10 / 70 continuing / 85 not started) AND the unit's delivery
 * course is complete in Moodle, the effective outcome is 20 (Competency achieved).
 * Real finalised outcomes (competent, fail, withdrawn, RPL, CT, etc.) are respected.
 *
 * @param string $registeroutcome  the outcomeidentifier stored in the register
 * @param int    $courseid         the unit's Moodle delivery course id (0 if none)
 * @param array  $completedcourses [courseid => timecompleted] from local_rtocompliance_moodle_completed_courses()
 * @return array ['code' => string, 'frommoodle' => bool]
 */
function local_rtocompliance_effective_outcome(string $registeroutcome, int $courseid, array $completedcourses): array {
    $oc = trim($registeroutcome);
    $notfinal = ($oc === '' || in_array($oc, ['00', '10', '70', '85'], true));
    if ($notfinal && $courseid > 0 && isset($completedcourses[$courseid])) {
        return ['code' => '20', 'frommoodle' => true];
    }
    return ['code' => $oc, 'frommoodle' => false];
}

/**
 * DEMOG-PROPAGATION (v5.9.391): after a NAT import, refresh the AVETMISS demographic
 * fields on EXISTING student profiles from the freshly-staged NAT00080 data. This
 * writes ONLY to the plugin's own local_rtocompliance_students table — it never
 * creates or deletes Moodle users, enrolments or completions — so it is safe to run
 * automatically on every import. Brand-new students who have no profile yet are left
 * to the deliberate "Backfill Student Records" step (which can create accounts).
 *
 * A staged value only overwrites the profile when it is a REAL value (not blank and
 * not an AVETMISS "not stated" placeholder like @ / @@), so a sparse re-import never
 * wipes good data. USI is deliberately not touched here (its verification state must
 * be preserved).
 *
 * @return int number of existing profiles updated
 */
function local_rtocompliance_sync_student_demographics_from_staging(): int {
    global $DB;
    $dbman = $DB->get_manager();
    if (
        !$dbman->table_exists('local_rtocompliance_avetmiss_student')
        || !$dbman->table_exists('local_rtocompliance_students')
    ) {
        return 0;
    }

    $rs = $DB->get_recordset_sql(
        "SELECT s.clientid, s.dob, s.sex, s.suburb, s.state,
                s.postcode, s.buildingname, s.unitno, s.streetname,
                s.indigenousstatus, s.labourforcestatus, s.highestschoollevel,
                s.languageathome, s.countryofbirth, s.disabilityflag,
                s.prioreducationflag, s.atschoolflag,
                s.usi, s.residentialcountry
           FROM {local_rtocompliance_avetmiss_student} s
           INNER JOIN (SELECT clientid, MAX(importid) AS mx
                         FROM {local_rtocompliance_avetmiss_student}
                        GROUP BY clientid) m
                   ON m.clientid = s.clientid AND m.mx = s.importid"
    );

    $realval = function ($v) {
        $v = trim((string) $v);
        return ($v !== '' && !preg_match('/^@+$/', $v)) ? $v : null;
    };

    $updated = 0;
    foreach ($rs as $st) {
        $cid = trim((string) $st->clientid);
        if ($cid === '') {
            continue;
        }
        $existing = $DB->get_record('local_rtocompliance_students', ['clientid' => $cid], 'id', IGNORE_MULTIPLE);
        if (!$existing) {
            continue; // No profile yet — account creation is the manual Backfill step.
        }
        $upd = ['id' => $existing->id, 'timemodified' => time()];

        $dobstr = trim((string) ($st->dob ?? ''));
        if (strlen($dobstr) === 8 && ctype_digit($dobstr)) {
            $dd = (int) substr($dobstr, 0, 2);
            $mm = (int) substr($dobstr, 2, 2);
            $yy = (int) substr($dobstr, 4, 4);
            if ($dd >= 1 && $dd <= 31 && $mm >= 1 && $mm <= 12 && $yy >= 1900) {
                $ts = mktime(0, 0, 0, $mm, $dd, $yy);
                if ($ts) {
                    $upd['dateofbirth'] = $ts;
                }
            }
        }
        $sex = strtoupper(trim((string) ($st->sex ?? '')));
        if (in_array($sex, ['M', 'F', 'X'], true)) {
            $upd['sex'] = $sex;
        }
        if ($realval($st->suburb) !== null) {
            $upd['suburb']    = $realval($st->suburb);
        }
        if ($realval($st->state) !== null) {
            $upd['statecode'] = $realval($st->state);
        }
        if ($realval($st->postcode ?? '') !== null) {
            $upd['postcode']     = $realval($st->postcode);
        }
        if ($realval($st->buildingname ?? '') !== null) {
            $upd['buildingname'] = $realval($st->buildingname);
        }
        if ($realval($st->unitno ?? '') !== null) {
            $upd['unitno']       = $realval($st->unitno);
        }
        if ($realval($st->streetname ?? '') !== null) {
            $upd['streetname']   = $realval($st->streetname);
        }
        foreach (
            [
            'indigenousstatus', 'labourforcestatus', 'highestschoollevel', 'languageathome',
            'countryofbirth', 'disabilityflag', 'prioreducationflag', 'atschoolflag',
            ] as $col
        ) {
            $rv = $realval($st->$col ?? '');
            if ($rv !== null) {
                $upd[$col] = $rv;
            }
        }

        // v6.4.8 SYNC-USI-AND-RESIDENTIALCOUNTRY: both columns exist in staging and
        // in the student table, and neither was in this function's SELECT list, so an
        // imported USI was parsed, stored in staging, and then never reached the
        // student record. On the reference site that cost 32 students a USI they had
        // already supplied, and left residentialcountry blank for every student,
        // which is why the offshore-exemption filter had nothing to read.
        //
        // USI IS FILL-BLANK-ONLY AND IS NEVER OVERWRITTEN. A USI already on the record
        // may have been verified against the Registry, and a stale or mis-keyed import
        // row must not be able to replace a verified identifier. The condition below
        // therefore requires the existing value to be absent, and the incoming value to
        // satisfy the NCVER format rule (exactly ten characters from A-H, J-N, P-Z and
        // 2-9 - never 0, 1, I or O). The AVETMISS exemption codes INTOFF and INDIV are
        // deliberately NOT accepted here: they are not identifiers, they belong in the
        // exemption fields, and writing one into the usi column would fail every
        // downstream format check.
        $incomingusi = strtoupper(trim((string) ($st->usi ?? '')));
        if ($incomingusi !== '' && preg_match('/^[2-9A-HJ-NP-Z]{10}$/', $incomingusi)) {
            $current = $DB->get_field('local_rtocompliance_students', 'usi', ['id' => $existing->id]);
            if (trim((string) $current) === '') {
                $upd['usi'] = $incomingusi;
            }
        }

        // residentialcountry is a plain SACC code and carries no verification state, so
        // it follows the same real-value rule as the other demographics above.
        $rc = $realval($st->residentialcountry ?? '');
        if ($rc !== null) {
            $upd['residentialcountry'] = $rc;
        }

        if (count($upd) > 2) { // More than id + timemodified
            $DB->update_record('local_rtocompliance_students', (object) $upd);
            $updated++;
        }
    }
    $rs->close();
    return $updated;
}

/**
 * Snap a date-only timestamp so its calendar date cannot be changed by a timezone.
 *
 * v6.4.8 DOB-TIMEZONE-DRIFT. Date of birth is a DATE, but it is stored as a unix
 * timestamp and rendered for the NAT files by nat_generator::formatdate(), which
 * hardcodes Australia/Sydney. Moodle's date_selector, however, encodes whatever the
 * user picked as MIDNIGHT IN THE USER'S OWN TIMEZONE. Those two are not the same
 * instant, so for any user east or west of Sydney the exported calendar date lands a
 * day away from the date they actually typed. Midnight in Perth is 02:00 the NEXT day
 * in Sydney, so a student born on the 11th is lodged to NCVER as born on the 12th.
 *
 * Observed on the reference site: four students whose date of birth differed from the
 * previously lodged value by exactly one day in one direction or the other, including
 * one born on 29 February who was being exported as 1 March.
 *
 * The fix stores the date at MIDDAY in the export timezone instead of midnight. Midday
 * survives a shift of up to eleven hours in either direction without crossing into
 * another calendar day, so the date renders identically whoever reads it and wherever
 * they are. The calendar day is re-derived in the timezone the value was entered in, so
 * the day the user picked is the day that is kept.
 *
 * Historical values are deliberately left alone - this is applied at save time only.
 *
 * PRE-1970 DATES (v6.6.4): a date before 1 January 1970 is a NEGATIVE timestamp and
 * is a real date. Only an empty, non-numeric or exactly-zero value means "no date".
 * v6.4.8 introduced this function with a "less than or equal to zero" test, which
 * turned every pre-1970 date of birth into 0 on save - the same defect v6.3.10 had
 * already fixed in local_rtocompliance_avetmiss_value_missing(). Because the profile
 * completeness flag is worked out before this runs, the record was saved as complete
 * with no date of birth, and the profile lock then asked the student again at every
 * login. For users east of UTC (all of Australia) 1 January 1970 itself is negative
 * too, so the cut-off they saw was "1969 or earlier".
 *
 * @param mixed $timestamp Unix timestamp as stored by a date_selector, or empty.
 * @return int Normalised timestamp, or 0 when there was no usable date.
 */
function local_rtocompliance_normalise_dateonly($timestamp): int {
    if ($timestamp === null || $timestamp === '' || !is_numeric($timestamp)) {
        return 0;
    }
    $ts = (int) $timestamp;
    if ($ts === 0) {
        return 0;
    }
    try {
        // The calendar day the user meant is the day this instant falls on in THEIR
        // timezone, which is the timezone date_selector used to encode it.
        $entered = new \DateTime('@' . $ts);
        $entered->setTimezone(\core_date::get_user_timezone_object());
        $y = (int) $entered->format('Y');
        $m = (int) $entered->format('n');
        $d = (int) $entered->format('j');

        // Re-encode that same calendar day at midday in the timezone the NAT export
        // renders in, so export and display agree.
        $export = new \DateTime('now', new \DateTimeZone('Australia/Sydney'));
        $export->setDate($y, $m, $d);
        $export->setTime(12, 0, 0);
        return (int) $export->getTimestamp();
    } catch (\Throwable $e) {
        debugging('normalise_dateonly: ' . $e->getMessage(), DEBUG_DEVELOPER);
        return $ts;
    }
}

/**
 * Best-effort Microsoft Teams notification via an Incoming Webhook.
 *
 * Fires ONLY when the RTO has enabled Teams under Integrations and saved a valid
 * https webhook URL. Fully wrapped so a webhook failure can never throw or block
 * certificate issuance — it logs at DEBUG_DEVELOPER and returns false silently.
 * Message format matches the connected-test payload in integrations.php
 * (json_encode(['text' => ...]) posted with the Moodle \curl client).
 *
 * @param string $text Plain-text message body (Teams renders basic markdown).
 * @return bool True if a 2xx response was received, false otherwise.
 */
function local_rtocompliance_teams_notify(string $text): bool {
    global $CFG;
    try {
        if ((string) get_config('local_rtocompliance', 'integ_teams_enable') !== '1') {
            return false;
        }
        $url = trim((string) get_config('local_rtocompliance', 'integ_teams_webhookurl'));
        if ($url === '' || !preg_match('#^https://#i', $url)) {
            return false;
        }
        require_once($CFG->libdir . '/filelib.php');
        $payload = json_encode(['text' => $text]);
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 15, 'CURLOPT_SSL_VERIFYPEER' => true]);
        $curl->setHeader(['Content-Type: application/json']);
        $curl->post($url, $payload);
        $code = (int) ($curl->info['http_code'] ?? 0);
        return ($code >= 200 && $code < 300);
    } catch (\Throwable $e) {
        debugging('teams_notify: ' . $e->getMessage(), DEBUG_DEVELOPER);
        return false;
    }
}

function local_rtocompliance_programmatic_issue_cert(
    int $userid,
    string $certtype,
    string $qualcode,
    string $qualname,
    array $units,
    int $issuedate,
    string $audience = 'default',
    int $sendemail = 1,
    int $timecompleted = 0,
    bool $bypassusi = false
): array {
    global $DB, $USER;

    // ── Generate cert number (type-aware: ABC-<TYPE>-YYYY-NNNNN) ──────────────
    $certnumber = local_rtocompliance_generate_cert_number($certtype);

    // ── Units JSON ───────────────────────────────────────────────────────────
    // BUG-A-FIX (v5.9.221): also store units JSON for 'record' (Record of Results)
    // certs. Previously only 'statement' certs stored units, so ALL programmatically
    // issued RoR certs had cert.units = NULL in the DB — the v5.9.220 3-column
    // template fix rendered blank columns because there was nothing to read.
    // 'testamur' intentionally excluded: the Testamur design does not list units.
    $unitsjson = null;
    if (in_array($certtype, ['statement', 'record'], true) && !empty($units)) {
        $unitsjson = json_encode($units);
    }

    // Version 5.9.367 EMPTY-SOA-GUARD: never issue a Statement of Attainment / Record of Results
    // that has NO units AND no qualification code to fall back on. The renderer's NULL-units
    // path re-fetches from enrolments by qualification code, so with both empty it would
    // silently emit a unit-less compliance document. Refuse before consuming credits and
    // return a structured skip so Generate-by-Course tallies it instead of issuing a blank.
    if (in_array($certtype, ['statement', 'record'], true) && empty($units) && trim($qualcode) === '') {
        return [
            'ok'         => false,
            'certid'     => null,
            'certnumber' => null,
            'error'      => 'NO_UNITS',
            'skipped'    => true,
            'reason'     => get_string('lib_refuse_empty', 'local_rtocompliance', $certtype),
        ];
    }

    // USI-GATE (v5.9.381; hardened v5.9.387 per audit C-P1-1/C-P2-5): the Student
    // Identifiers Act requires a USI that is VERIFIED with the USI Registry before
    // AQF certification (testamur, record of results, or statement of attainment) is
    // issued. Refuse (structured skip, before consuming credits) when no USI is
    // recorded OR when the recorded USI has not been verified. Pass $bypassusi=true
    // for documented USI exemptions (e.g. wholly-offshore delivery). This now covers
    // 'statement' as well, so a programmatically issued SoA can no longer bypass the
    // gate, and it hard-blocks the UNVERIFIED state (previously presence-only).
    if (!$bypassusi && in_array($certtype, ['testamur', 'record', 'statement'], true)) {
        $stusi = $DB->get_record(
            'local_rtocompliance_students',
            ['userid' => $userid],
            'usi, usiverified, usiexempt'
        );
        $studusi = trim((string)($stusi->usi ?? ''));
        // USI-EXEMPTION (v6.3.19): a student recorded as exempt clears the gate. The USI
        // Registrar exempts a student who completed all study outside Australia, and until
        // this release the gate had no exemption pathway at all — it blocked issuance that
        // is lawful. The exemption is recorded, attributed and dated on the student profile.
        $usiexempt = !empty($stusi) && !empty($stusi->usiexempt);
        if ($usiexempt) {
            // Fall through — no USI required for this student.
        } else if ($studusi === '') {
            return [
                'ok'         => false,
                'certid'     => null,
                'certnumber' => null,
                'error'      => 'NO_USI',
                'skipped'    => true,
                'reason'     => get_string('lib_refuse_nousi', 'local_rtocompliance', $certtype),
            ];
        } else if (!local_rtocompliance_usi_is_verified($stusi->usiverified)) {
            return [
                'ok'         => false,
                'certid'     => null,
                'certnumber' => null,
                'error'      => 'USI_UNVERIFIED',
                'skipped'    => true,
                'reason'     => get_string('lib_refuse_usiunverified', 'local_rtocompliance', $certtype),
            ];
        }
    }

    // F3 (v5.9.389): refuse to issue AQF certification when the mandatory RTO details
    // (legal name, national provider code, authorised signatory) are not configured —
    // otherwise the certificate renders with those AQF-required fields blank.
    if (in_array($certtype, ['testamur', 'record', 'statement'], true)) {
        $missingset = local_rtocompliance_missing_cert_settings();
        if (!empty($missingset)) {
            return [
                'ok'         => false,
                'certid'     => null,
                'certnumber' => null,
                'error'      => 'MISSING_RTO_SETTINGS',
                'skipped'    => true,
                'reason'     => get_string(
                    'lib_refuse_settings',
                    'local_rtocompliance',
                    (object) ['type' => $certtype, 'missing' => implode(', ', $missingset)]
                ),
            ];
        }
    }

    // ── Resolve template ─────────────────────────────────────────────────────
    $certtmplid = null;
    if (!in_array($audience, \local_rtocompliance\cert_template::AUDIENCES, true)) {
        $audience = 'default';
    }
    try {
        $picked = \local_rtocompliance\cert_template::pick_for_audience($certtype, $audience);
        if (!$picked && $audience !== 'default') {
            $picked = \local_rtocompliance\cert_template::pick_for_audience($certtype, 'default');
        }
        if ($picked && !empty($picked->id)) {
            $certtmplid = (int) $picked->id;
        }
    } catch (\Throwable $e) {
        // Non-fatal — cert will use legacy renderer fallback
    }

    // ── Deduct credits (5 per cert) ──────────────────────────────────────────
    $platformclient = new \local_rtocompliance\usi\usi_platform_client();
    $creditresult   = $platformclient->consume_credits(
        5,
        'certificate',
        'local_rtocompliance',
        ['certtype' => $certtype, 'studentid' => $userid, 'certnumber' => $certnumber]
    );
    if (!$creditresult['ok']) {
        return ['ok' => false, 'certid' => null, 'certnumber' => $certnumber, 'error' => $creditresult['error'] ?? 'CREDIT_ERROR'];
    }

    // ── Insert cert record ───────────────────────────────────────────────────
    // C2-USI-SNAPSHOT-FIX (v5.9.305): snapshot the student's current USI at the
    // moment of issuance.  Previously certs had no usi column — every re-render
    // pulled the live usi from local_rtocompliance_students.  If the student later
    // corrected their USI (e.g. a typo was fixed), every historical cert silently
    // showed the new USI, breaking the forensic audit trail required under ASQA
    // regulatory practice guide (the cert must reflect what was verified at issue time).
    $issuedusi = (string)($DB->get_field('local_rtocompliance_students', 'usi', ['userid' => $userid]) ?? '');

    $cert = new stdClass();
    $cert->userid            = $userid;
    $cert->certnumber        = $certnumber;
    $cert->certtype          = $certtype;
    $cert->qualificationcode = $qualcode;
    $cert->qualificationname = $qualname;
    $cert->usi               = $issuedusi;
    $cert->issuesnapshot     = local_rtocompliance_cert_issue_snapshot(); // F1: as-issued RTO identity.
    $cert->units             = $unitsjson;
    $cert->issuedate         = $issuedate;
    $cert->expirydate        = null;
    $cert->verifytoken       = local_rtocompliance_generate_certificate_token();
    $cert->status            = 'issued';
    $cert->issuedby          = $USER->id ?? 0;
    $cert->notes             = get_string('lib_cert_notes_bulk', 'local_rtocompliance');
    $cert->emailsent         = 0;
    $cert->certtmplid        = $certtmplid;
    // INITIAL-COMPLETION-DATE-FIX (v5.9.232): store the EARLIEST completion
    // timestamp so cert.completiondate always shows the date the student first
    // completed the course/qualification, not the date of the latest grade
    // re-save. Callers pass the MIN from {course_completion_crit_compl} (immune
    // to grade re-saves). Stored as NULL when unknown to preserve legacy behaviour.
    $cert->timecompleted     = $timecompleted > 0 ? $timecompleted : null;
    $cert->timecreated       = time();
    $cert->timemodified      = time();
    // CERT-INSERT-CATCH-FIX (v5.9.301): an uncaught dml_write_exception from
    // insert_record() bubbled up through generate_qual_certs.php's bulk loop,
    // abandoning all remaining students with no error in the summary.
    // Wrap and return a structured error so the caller can tally the failure
    // and continue processing the next student.
    try {
        $cert->id = $DB->insert_record('local_rtocompliance_certs', $cert);
    } catch (\Throwable $e) {
        debugging('programmatic_issue_cert: DB insert failed — ' . $e->getMessage(), DEBUG_DEVELOPER);
        return ['ok' => false, 'certid' => null, 'certnumber' => $certnumber, 'error' => 'DB_INSERT_FAILED'];
    }

    // Publish to AI Grader central verification registry (best-effort).
    $certpublishuser = core_user::get_user($userid);
    if ($certpublishuser) {
        local_rtocompliance_publish_cert_to_registry($cert, $certpublishuser);
    }

    // ── Microsoft Teams notification (best-effort, no-op unless enabled) ────────
    $teamscerttypes = local_rtocompliance_get_certificate_types();
    $teamstypelabel = $teamscerttypes[$certtype] ?? strtoupper($certtype);
    $teamsstudent   = $certpublishuser ? fullname($certpublishuser)
        : get_string('lib_teams_user', 'local_rtocompliance', $userid);
    local_rtocompliance_teams_notify(get_string('lib_teams_certissued', 'local_rtocompliance', (object) [
        'number' => $certnumber,
        'type' => $teamstypelabel,
        'student' => $teamsstudent,
        'qualcode' => $qualcode,
        'qualname' => $qualname,
    ]));

    // ── Audit log ────────────────────────────────────────────────────────────
    $log              = new stdClass();
    $log->action      = 'bulk_issue';
    $log->component   = 'certs';
    $log->itemid      = $cert->id;
    $log->userid      = $USER->id ?? 0;
    $log->targetuserid = $userid;
    $log->details     = json_encode(['certnumber' => $certnumber, 'certtype' => $certtype, 'qualification' => $qualcode]);
    $log->ipaddress   = getremoteaddr();
    $log->timecreated = time();
    $DB->insert_record('local_rtocompliance_log', $log);

    // ── Moodle notification ──────────────────────────────────────────────────
    if ($sendemail) {
        try {
            $recipient = core_user::get_user($userid);
            if ($recipient) {
                $certtypes    = local_rtocompliance_get_certificate_types();
                $certtypename = $certtypes[$certtype] ?? $certtype;
                $qualstr      = $qualcode ? ($qualcode . ($qualname ? ' - ' . $qualname : '')) : '';
                $downloadurl  = new moodle_url('/local/rtocompliance/mycerts.php');
                $messagehtml  = get_string(
                    'certificate_notification_message',
                    'local_rtocompliance',
                    [
                        'firstname'   => $recipient->firstname,
                        'certtype'    => $certtypename,
                        'certnumber'  => $certnumber,
                        'qualification' => $qualstr,
                        'downloadlink'  => $downloadurl->out(false),
                        'rtoname'       => get_config('local_rtocompliance', 'rtoname') ?: get_string('lib_default_rtoname', 'local_rtocompliance'),
                    ]
                );
                $eventdata                    = new \core\message\message();
                $eventdata->component         = 'local_rtocompliance';
                $eventdata->name              = 'certificate_issued';
                $eventdata->userfrom          = \core_user::get_noreply_user();
                $eventdata->userto            = $recipient;
                $eventdata->subject           = get_string('certificate_notification_subject', 'local_rtocompliance', $certtypename);
                $eventdata->fullmessage       = strip_tags($messagehtml);
                $eventdata->fullmessageformat = FORMAT_HTML;
                $eventdata->fullmessagehtml   = $messagehtml;
                $eventdata->smallmessage      = $eventdata->subject;
                $eventdata->notification      = 1;
                message_send($eventdata);
                $DB->set_field('local_rtocompliance_certs', 'emailsent', 1, ['id' => $cert->id]);
                $DB->set_field('local_rtocompliance_certs', 'emailsentdate', time(), ['id' => $cert->id]);
            }
        } catch (\Throwable $e) {
            // Non-fatal — cert is issued, notification silently failed
        }
    }

    return ['ok' => true, 'certid' => $cert->id, 'certnumber' => $certnumber, 'error' => ''];
}

function local_rtocompliance_get_course_settings($courseid) {
    return \local_rtocompliance\cache_helper::get_course_settings($courseid);
}

/**
 * Role shortnames and archetypes that make a person staff rather than a learner.
 *
 * The same list Student Records uses to keep staff out of the learner register
 * (students.php, which still carries its own copy of it in SQL).
 *
 * @return array ['shortnames' => string[], 'archetypes' => string[]]
 */
function local_rtocompliance_staff_role_definition(): array {
    return [
        'shortnames' => ['editingteacher', 'teacher', 'manager', 'coursecreator',
                         'trainer', 'assessor', 'trainerassessor'],
        'archetypes' => ['editingteacher', 'teacher', 'manager'],
    ];
}

/**
 * Is this user staff - and NOT also a learner - in this course?
 *
 * STAFF-NOT-LEARNER (v6.6.4): true when the user holds a staff role in the course context
 * or any parent context (category, system) AND holds no student-archetype role in the
 * course context itself.
 *
 * The second condition matters as much as the first. RTO staff often complete units
 * in-house - a manager or category-level trainer enrolled as a student in a TAE or
 * Diploma course is a genuine learner whose enrolment MUST be reported. A staff role
 * alone must never suppress a real student enrolment; only a staff role with no student
 * role in that course does (the case of a trainer enrolled to teach it).
 *
 * This must be asked when the AVETMISS enrolment task RUNS, never inside the enrolment
 * event. Moodle core fires user_enrolment_created BEFORE it assigns the role chosen at
 * enrolment (enrol_plugin::enrol_user(), "this must be done after the enrolment event"),
 * so at event time a trainer does not have their trainer role yet.
 *
 * @param int $userid
 * @param int $courseid
 * @return bool
 */
function local_rtocompliance_user_is_staff_in_course(int $userid, int $courseid): bool {
    global $DB;

    if ($userid <= 0 || $courseid <= 0) {
        return false;
    }
    $context = \context_course::instance($courseid, IGNORE_MISSING);
    if (!$context) {
        return false;
    }

    // A student role in this course means they are a learner here, whatever else they are.
    $islearnerhere = $DB->record_exists_sql(
        "SELECT 1
           FROM {role_assignments} ra
           JOIN {role} r ON r.id = ra.roleid
          WHERE ra.userid = :lrnuserid
            AND ra.contextid = :lrnctx
            AND r.archetype = :lrnarch",
        ['lrnuserid' => $userid, 'lrnctx' => $context->id, 'lrnarch' => 'student']
    );
    if ($islearnerhere) {
        return false;
    }

    $contextids = $context->get_parent_context_ids(true);
    $def = local_rtocompliance_staff_role_definition();
    [$ctxsql, $ctxparams] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED, 'stfctx');
    [$snsql, $snparams]   = $DB->get_in_or_equal($def['shortnames'], SQL_PARAMS_NAMED, 'stfsn');
    [$atsql, $atparams]   = $DB->get_in_or_equal($def['archetypes'], SQL_PARAMS_NAMED, 'stfat');

    return $DB->record_exists_sql(
        "SELECT 1
           FROM {role_assignments} ra
           JOIN {role} r ON r.id = ra.roleid
          WHERE ra.userid = :stfuserid
            AND ra.contextid $ctxsql
            AND (r.shortname $snsql OR r.archetype $atsql)",
        array_merge(['stfuserid' => $userid], $ctxparams, $snparams, $atparams)
    );
}

function local_rtocompliance_user_requires_avetmiss($userid) {
    global $DB;

    static $cache = [];
    $userid = (int)$userid;
    if ($userid <= 0) {
        return false;
    }
    // The gate can ask this question several times per page request, so the answer
    // is cached — but never under PHPUnit, where a test enrols/unenrols a user and
    // then re-asks within the same process and must see the new answer.
    $usecache = !(defined('PHPUNIT_TEST') && PHPUNIT_TEST);
    if ($usecache && array_key_exists($userid, $cache)) {
        return $cache[$userid];
    }

    // Note: Do NOT add LIMIT clause - record_exists_sql() adds its own LIMIT automatically
    $sql = "SELECT 1
              FROM {user_enrolments} ue
              JOIN {enrol} e ON e.id = ue.enrolid
              JOIN {local_rtocompliance_courses} lrc ON lrc.courseid = e.courseid
             WHERE ue.userid = :userid
               AND ue.status = 0
               AND lrc.nationallyrecognised = 1";

    $requires = $DB->record_exists_sql($sql, ['userid' => $userid]);

    // QUALBUILDER-PATH (v6.3.0): the nationallyrecognised flag on
    // local_rtocompliance_courses is the LEGACY signal. Since the Qual Builder /
    // course-map / category-ancestor resolution was introduced, a student can hold
    // real AVETMISS training-activity records (local_rtocompliance_enrolments) for a
    // qualification, skill set or standalone unit without that flag ever having been
    // ticked on the Moodle course. Those students are just as reportable, so they
    // must also be treated as requiring AVETMISS data.
    //
    // This must only match students who are CURRENTLY training. Three conditions,
    // all required, because none of them is trustworthy on its own:
    // - the AVETMISS row says in-training ('active' / 'hold'), AND
    // - the outcome is not a final one — results_importer::build_record() stamps
    // every imported row 'active' regardless of outcome, so status alone would
    // sweep in every student ever loaded from a NAT/results file, AND
    // - the student still holds an ACTIVE Moodle enrolment in that same course,
    // so people who finished or were unenrolled years ago are never chased for
    // data they can no longer do anything about.
    // AVETMISS final outcomes: 20 competent, 30 not competent, 40 withdrawn,
    // 51 RPL granted, 52 RPL not granted, 60 credit transfer, 61 superseded CT,
    // 81/82 non-assessable outcomes, 85 not started, 90 result withheld.
    if (!$requires) {
        $finaloutcomes = "'20','30','40','51','52','60','61','81','82','85','90'";
        $requires = $DB->record_exists_sql(
            "SELECT 1
               FROM {local_rtocompliance_enrolments} en
               JOIN {local_rtocompliance_students} st ON st.id = en.studentid
               JOIN {user_enrolments} ue ON ue.userid = st.userid
               JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = en.courseid
              WHERE st.userid = :userid
                AND ue.status = 0
                AND en.status IN ('active', 'hold')
                AND (en.outcomeidentifier IS NULL
                     OR en.outcomeidentifier NOT IN ($finaloutcomes))",
            ['userid' => $userid]
        );
    }

    if ($usecache) {
        $cache[$userid] = $requires;
    }
    return $requires;
}

// ═════════════════════════════════════════════════════════════════════════════
// AVETMISS PROFILE GATE (v6.3.0)
//
// ASQA Standard 1.8 / Clause 12 and the AVETMISS 2.3 NAT files require accurate
// student data. Collecting it "when someone remembers to ask" does not survive an
// audit, so this group of functions lets the plugin REQUIRE a student in
// nationally recognised training to complete their AVETMISS profile before they
// can use the site: on login they land on My AVETMISS Profile and every other
// page bounces them back there until the mandatory fields are filled in.
//
// The pieces:
// local_rtocompliance_avetmiss_field_labels()      human labels for each field
// local_rtocompliance_avetmiss_mandatory_fields()  which fields are mandatory
// local_rtocompliance_avetmiss_value_missing()     one field's "is it blank?" rule
// local_rtocompliance_get_missing_avetmiss_fields() the gap list for a user
// local_rtocompliance_profile_gate_applies()       should this user be locked?
// local_rtocompliance_profile_gate_check()         the redirect itself
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Human-readable label for every field the profile gate can require.
 *
 * @return array field name => translated label
 */
function local_rtocompliance_avetmiss_field_labels(): array {
    return [
        'usi'                => get_string('usi', 'local_rtocompliance'),
        'dateofbirth'        => get_string('dateofbirth', 'local_rtocompliance'),
        'sex'                => get_string('sex', 'local_rtocompliance'),
        'suburb'             => get_string('suburb', 'local_rtocompliance'),
        'postcode'           => get_string('postcode', 'local_rtocompliance'),
        // Labels reuse the exact strings the profile form prints, so the "you are
        // missing X" list always names the field the student is looking at.
        'statecode'          => get_string('residentialstate', 'local_rtocompliance'),
        'indigenousstatus'   => get_string('atsi', 'local_rtocompliance'),
        'countryofbirth'     => get_string('countryofbirth', 'local_rtocompliance'),
        'languageathome'     => get_string('languageathome', 'local_rtocompliance'),
        'labourforcestatus'  => get_string('labourforcestatus', 'local_rtocompliance'),
        'highestschoollevel' => get_string('schoollevel', 'local_rtocompliance'),
    ];
}

/**
 * The full AVETMISS field set that defines a COMPLETE student profile.
 *
 * This list is deliberately fixed. profilecomplete is a compliance flag read by
 * certificate issuance, NAT readiness counts and the Compliance Health dashboard,
 * so it must not move when an administrator changes what the login gate asks for.
 *
 * @return string[] field names
 */
function local_rtocompliance_avetmiss_all_fields(): array {
    return [
        'usi', 'dateofbirth', 'sex', 'postcode', 'statecode', 'suburb',
        'indigenousstatus', 'countryofbirth', 'languageathome',
        'labourforcestatus', 'highestschoollevel',
    ];
}

/**
 * The AVETMISS fields a student must supply before the login gate lets them through.
 *
 * Defaults to every field EXCEPT the USI. A student cannot conjure a USI on demand —
 * it is issued by usi.gov.au and many enrol before they hold one (or the RTO applies
 * on their behalf) — so making it a condition of accessing the site would lock those
 * students out with no way to comply. Everything else on the list is information the
 * student simply knows and can type in. An administrator who does require a USI up
 * front can tick it in
 * Site administration → RTO Compliance → RTO details → Student data enforcement.
 *
 * Note this is the GATE list, not the completeness definition — a profile is still
 * only "complete" (and a certificate still only issuable) once the USI is present.
 *
 * @return string[] field names
 */
function local_rtocompliance_avetmiss_mandatory_fields(): array {
    $all = local_rtocompliance_avetmiss_all_fields();
    $default = array_values(array_diff($all, ['usi']));

    $raw = get_config('local_rtocompliance', 'mandatoryprofilefields');
    if ($raw === false || $raw === null || trim((string)$raw) === '') {
        return $default;
    }

    // The admin_setting_configmulticheckbox setting stores a comma separated list of ticked keys.
    $chosen = array_filter(array_map('trim', explode(',', (string)$raw)));
    $fields = array_values(array_intersect($all, $chosen));

    // Never end up with an empty mandatory list by accident — that would make the
    // gate a no-op and silently stop collecting data.
    return $fields ?: $default;
}

/**
 * Is a single AVETMISS value effectively blank?
 *
 * AVETMISS uses "@" sentinels for not-stated values ('@' for one-character fields,
 * '@@' for two, '@@@@' for four), which are NOT the same as a real answer — a
 * profile full of sentinels fails NAT validation just as hard as an empty one.
 *
 * @param string $field Field name.
 * @param mixed $value Stored value.
 * @return bool True when the field still needs to be answered.
 */
function local_rtocompliance_avetmiss_value_missing(string $field, $value): bool {
    if ($field === 'dateofbirth') {
        // Version 6.3.10 PRE-1970 DOB FIX: the DOB is a unix timestamp, and anyone born
        // before 1 Jan 1970 has a NEGATIVE one (the form offers years back to
        // 1920). The old "(int)$value <= 0" rule therefore treated every
        // pre-1970 date of birth as unanswered — the student would enter their
        // DOB and the profile gate/form would still insist it was missing.
        // Only null, '', a non-numeric value, or exactly 0 mean "not answered".
        if ($value === null || !is_numeric($value)) {
            return true;
        }
        return (int)$value === 0;
    }

    if ($value === null) {
        return true;
    }

    $v = trim((string)$value);
    if ($v === '') {
        return true;
    }

    // '@', '@@', '@@@@' … any all-sentinel value means "not stated".
    if (trim($v, '@') === '') {
        return true;
    }

    return false;
}

/**
 * Which mandatory AVETMISS fields is this student still missing?
 *
 * @param int $userid Moodle user id.
 * @param stdClass|null $student Optional pre-loaded students row (saves a query).
 * @return array field name => human label, empty when the profile is complete.
 */
function local_rtocompliance_get_missing_avetmiss_fields($userid, $student = null): array {
    global $DB;

    if ($student === null) {
        $student = $DB->get_record('local_rtocompliance_students', ['userid' => (int)$userid]);
    }

    $labels  = local_rtocompliance_avetmiss_field_labels();
    $missing = [];

    foreach (local_rtocompliance_avetmiss_mandatory_fields() as $field) {
        $value = ($student && isset($student->$field)) ? $student->$field : null;
        if (local_rtocompliance_avetmiss_value_missing($field, $value)) {
            $missing[$field] = $labels[$field] ?? $field;
        }
    }

    return $missing;
}

/**
 * Recompute the profilecomplete flag.
 *
 * Single source of truth for staff edits (student_profile.php) and student
 * self-service (my_profile.php), so the flag means the same thing whoever saved
 * the record. Uses the FIXED field set — never the configurable gate list — so
 * changing what the login gate asks for can never silently relax certificate
 * issuance, NAT readiness or the Compliance Health figures.
 *
 * @param stdClass|array $data Student record or submitted form data.
 * @return int 1 when complete, 0 when not.
 */
function local_rtocompliance_calculate_profilecomplete($data): int {
    $obj = is_array($data) ? (object)$data : $data;

    foreach (local_rtocompliance_avetmiss_all_fields() as $field) {
        $value = isset($obj->$field) ? $obj->$field : null;
        if (local_rtocompliance_avetmiss_value_missing($field, $value)) {
            return 0;
        }
    }

    return 1;
}

/**
 * Should the profile gate hold this user? (Ignores which page they are on.)
 *
 * @param int|null $userid Defaults to the current user.
 * @return array|false ['missing' => [field => label]] when the user must be held,
 *                     false when they are free to browse.
 */
function local_rtocompliance_profile_gate_applies($userid = null) {
    global $USER;

    $userid = (int)($userid ?? $USER->id);
    if ($userid <= 0) {
        return false;
    }

    // Off by default-safe: the setting has to be explicitly enabled.
    if (!get_config('local_rtocompliance', 'enforceprofile')) {
        return false;
    }

    // Never hold guests, admins, or a staff member who is logged in AS a student
    // (breaking out of a "login as" session is impossible if we redirect them).
    if (!isloggedin() || isguestuser($userid)) {
        return false;
    }
    if (is_siteadmin($userid)) {
        return false;
    }
    if (class_exists('\core\session\manager') && \core\session\manager::is_loggedinas()) {
        return false;
    }

    // Staff bypass — trainers, assessors, managers and anyone granted the
    // bypass capability keep working normally even if they are also a learner.
    if (has_capability('local/rtocompliance:bypassprofilegate', context_system::instance(), $userid)) {
        return false;
    }

    // NEVER hold a user who cannot actually use the destination page: my_profile.php
    // requires local/rtocompliance:editownprofile, so if a site has overridden that
    // capability away, redirecting there would throw a permissions exception on every
    // page and leave the user with nothing but the logout link.
    if (
        !has_capability(
            'local/rtocompliance:editownprofile',
            context_user::instance($userid, IGNORE_MISSING) ?: context_system::instance(),
            $userid
        )
    ) {
        return false;
    }

    // Only students actually in nationally recognised / reportable training.
    if (!local_rtocompliance_user_requires_avetmiss($userid)) {
        return false;
    }

    $missing = local_rtocompliance_get_missing_avetmiss_fields($userid);
    if (empty($missing)) {
        return false;
    }

    return ['missing' => $missing];
}

/**
 * Paths the gate must never redirect away from, or the user gets stuck in a loop
 * (or locked out of logging out / accepting policies / resetting a password).
 *
 * Matched against the tail of the running script path, so this works on sites
 * installed in a subdirectory too.
 *
 * @return string[]
 */
function local_rtocompliance_profile_gate_allowlist(): array {
    return [
        // The gate's own destination.
        'local/rtocompliance/my_profile.php',
        // Where my_profile.php sends a user it decides does not need AVETMISS data —
        // allowlisted so the two pages can never ping-pong if their conditions
        // ever diverge.
        'user/profile.php',
        // Authentication and account recovery.
        'login/index.php', 'login/logout.php', 'login/change_password.php',
        'login/forgot_password.php', 'login/confirm.php', 'login/signup.php',
        'login/token.php', 'login/set_password.php',
        // Site policies / GDPR consent must still be completable.
        'user/policy.php', 'admin/tool/policy/index.php', 'admin/tool/policy/view.php',
        // Moodle's own required-profile-field form.
        'user/edit.php', 'user/editadvanced.php',
        // Administration (managers are bypassed by capability, but never trap an admin).
        'admin/',
        // File serving, AJAX endpoints, JS/CSS and web services — these are not
        // "pages" and redirecting them breaks the page the student is already on.
        'pluginfile.php', 'draftfile.php', 'tokenpluginfile.php', 'webservice/',
        'lib/ajax/', 'lib/javascript.php', 'lib/requirejs.php', 'lib/scriptslib.php',
        'theme/styles.php', 'theme/javascript.php', 'theme/image.php', 'theme/font.php',
    ];
}

/**
 * The gate itself: bounce a student with an incomplete AVETMISS profile back to
 * My AVETMISS Profile, on every page, until the mandatory fields are filled in.
 *
 * Called from local_rtocompliance_extend_navigation() (which runs while the global
 * navigation is built — after require_login() and before any output) and, as a
 * backstop for page layouts that never build the navigation, from the
 * before_standard_head_html_generation hook.
 *
 * @return void
 */
function local_rtocompliance_profile_gate_check(): void {
    global $USER, $SESSION, $CFG;

    static $alreadychecked = false;
    if ($alreadychecked) {
        return;
    }
    $alreadychecked = true;

    // Emergency off switch for an administrator locked out by a misconfiguration:
    // $CFG->local_rtocompliance_disable_profile_gate = true;  in config.php
    if (!empty($CFG->local_rtocompliance_disable_profile_gate)) {
        return;
    }

    // Not a browser page view — never redirect these.
    if (
        (defined('CLI_SCRIPT') && CLI_SCRIPT)
        || (defined('AJAX_SCRIPT') && AJAX_SCRIPT)
        || (defined('WS_SERVER') && WS_SERVER)
        || (defined('NO_MOODLE_COOKIES') && NO_MOODLE_COOKIES)
    ) {
        return;
    }

    // Mid-install/upgrade the students table may not even exist yet.
    if (during_initial_install()) {
        return;
    }

    if (!isloggedin() || isguestuser()) {
        return;
    }

    // Is the current script one the student must still be able to reach?
    //
    // The allowlist entries are Moodle-root-relative ('login/logout.php', 'admin/'),
    // so the site's own subdirectory has to be stripped off the running script path
    // before comparing — otherwise a Moodle installed at /admin/ or /login/ would
    // match every entry and switch the gate off site-wide, and a plain substring
    // test would allowlist any path that merely contained 'admin/' somewhere.
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    if ($script === '') {
        $script = (string)($_SERVER['PHP_SELF'] ?? '');
    }
    $script = ltrim(str_replace('\\', '/', $script), '/');

    $wwwpath = trim((string)parse_url($CFG->wwwroot, PHP_URL_PATH), '/');
    if ($wwwpath !== '' && strpos($script, $wwwpath . '/') === 0) {
        $script = substr($script, strlen($wwwpath) + 1);
    }

    foreach (local_rtocompliance_profile_gate_allowlist() as $allowed) {
        if ($allowed !== '' && strpos($script, $allowed) === 0) {
            return;
        }
    }

    $gate = local_rtocompliance_profile_gate_applies((int)$USER->id);
    if ($gate === false) {
        return;
    }

    // Remember where they were headed so we can send them back once the profile
    // is complete — the student finishes the form and lands where they wanted.
    if (empty($SESSION->local_rtocompliance_gate_return)) {
        $me = qualified_me();
        if (!empty($me)) {
            $SESSION->local_rtocompliance_gate_return = $me;
        }
    }

    redirect(new moodle_url('/local/rtocompliance/my_profile.php', ['prompt' => 1]));
}

function local_rtocompliance_get_user_nationally_recognised_courses($userid) {
    global $DB;

    $sql = "SELECT c.id, c.fullname, c.shortname, lrc.qualificationcode, lrc.qualificationname
              FROM {user_enrolments} ue
              JOIN {enrol} e ON e.id = ue.enrolid
              JOIN {course} c ON c.id = e.courseid
              JOIN {local_rtocompliance_courses} lrc ON lrc.courseid = c.id
             WHERE ue.userid = :userid
               AND ue.status = 0
               AND lrc.nationallyrecognised = 1
          ORDER BY c.fullname";

    return $DB->get_records_sql($sql, ['userid' => $userid]);
}


// ═════════════════════════════════════════════════════════════════════════════
// STRANDED VERSION SELF-REPAIR (v6.3.9)
//
// A Moodle plugin version must be YYYYMMDDXX — 10 digits. Builds of this plugin
// before v6.3.0 used 13-digit savepoints, which are ~1000x larger numerically.
// Any site that ran those steps has a stored version HIGHER than the one
// version.php declares, and Moodle then refuses to ever upgrade the plugin again:
//
// "A higher version of this plugin is already installed"
//
// The plugin cannot repair this during an upgrade, because Moodle compares the
// two versions BEFORE it runs a single line of plugin code. But a higher stored
// version does NOT put the site into upgrade mode — moodle_needs_upgrading()
// only reacts when the stored version is LOWER — so the site runs normally and
// this plugin's own code executes on every page. That is the window used here.
//
// Deliberately NOT automatic. Lowering a version number puts the site into
// "upgrade pending", and doing that silently to a production site mid-morning is
// not a decision a plugin should make for an administrator. Instead the condition
// is detected, a red banner is shown to site administrators only, and the repair
// happens when they click the button — sesskey-protected, capability-checked, and
// logged. It replaces having to SSH in and run SQL on every affected site.
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Is this site's stored plugin version stranded above what version.php declares?
 *
 * @return array|false ['stored' => string, 'declared' => int, 'target' => int]
 *                     or false when everything is healthy.
 */
function local_rtocompliance_version_is_stranded() {
    global $CFG;

    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = false;

    $stored = get_config('local_rtocompliance', 'version');
    if ($stored === false || $stored === null || $stored === '') {
        return $cached;   // Not installed yet — nothing to repair.
    }

    // Read what version.php on disk actually declares, without disturbing globals.
    $plugin = new stdClass();
    $versionfile = $CFG->dirroot . '/local/rtocompliance/version.php';
    if (!is_readable($versionfile)) {
        return $cached;
    }
    include($versionfile);
    if (empty($plugin->version)) {
        return $cached;
    }

    $declared = (int) $plugin->version;

    // Stranded when the stored value exceeds what the files declare. Comparing as
    // strings first guards against any float rounding on a 32-bit PHP build, where
    // a 13-digit integer overflows and comparisons stop being exact.
    $isstranded = (strlen((string) $stored) > strlen((string) $declared))
        || ((string) $stored !== (string) $declared && (float) $stored > (float) $declared);

    if (!$isstranded) {
        return $cached;
    }

    // Target one below the declared version, so the normal Moodle upgrade still
    // runs afterwards and applies anything the site missed — rather than simply
    // asserting "we are up to date" and skipping the schema reconciliation step.
    $cached = [
        'stored'   => (string) $stored,
        'declared' => $declared,
        'target'   => $declared - 1,
    ];
    return $cached;
}

/**
 * Repair a stranded version. Caller MUST have already checked sesskey and capability.
 *
 * @return array ['ok' => bool, 'from' => string, 'to' => int, 'message' => string]
 */
function local_rtocompliance_repair_stranded_version() {
    $state = local_rtocompliance_version_is_stranded();
    if ($state === false) {
        return ['ok' => false, 'from' => '', 'to' => 0,
                'message' => get_string('versionrepair_notneeded', 'local_rtocompliance')];
    }

    set_config('version', $state['target'], 'local_rtocompliance');

    // The plugin manager caches version information hard; without this the admin
    // would click the button, see no change, and reasonably conclude it failed.
    purge_all_caches();

    try {
        \local_rtocompliance\audit_logger::log_update(
            'system',
            0,
            'Repaired stranded plugin version: ' . $state['stored'] . ' -> ' . $state['target'],
            ['version' => $state['stored']],
            ['version' => $state['target']]
        );
    } catch (\Throwable $e) {
        // Never let audit logging stop the repair itself.
        debugging('Version repair audit log failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }

    return ['ok' => true, 'from' => $state['stored'], 'to' => $state['target'],
            'message' => get_string(
                'versionrepair_done',
                'local_rtocompliance',
                (object) ['from' => $state['stored'], 'to' => $state['target']]
            )];
}

/**
 * The red banner shown to site administrators while the version is stranded.
 *
 * @return string HTML, or '' when there is nothing to say.
 */
function local_rtocompliance_version_banner() {

    if (!is_siteadmin()) {
        return '';   // Only an administrator can act on this, so only they see it.
    }
    $state = local_rtocompliance_version_is_stranded();
    if ($state === false) {
        return '';
    }

    global $OUTPUT;
    $url = new moodle_url('/local/rtocompliance/version_repair.php', ['sesskey' => sesskey()]);
    return $OUTPUT->render_from_template('local_rtocompliance/lib_version_banner', [
        'stored' => (string) $state['stored'],
        'declared' => (string) $state['declared'],
        'target' => (string) $state['target'],
        'repairurl' => $url->out(false),
    ]);
}

function local_rtocompliance_get_avetmiss_fields() {
    return \local_rtocompliance\avetmiss_fields::get_all();
}

/**
 * BUG-TAS-OVERLAP-2 (v4.2.21): renderer for the "quick-add" helper above each
 * consultation textarea.  Replaces the previous fixed-height multi-select listbox
 * with a flex-wrap checkbox grid that can never overflow its parent column,
 * eliminating the visual overlap that appeared on the EDIT view of an existing
 * consultation record.
 *
 * @param string $gridid     DOM id assigned to the checkbox grid container.
 * @param string $textareaid DOM id of the destination textarea (e.g. "id_feedback").
 * @param string $heading    Heading shown above the grid.
 * @param array  $options    Map of value => human label (the label is what gets
 *                           appended to the textarea, one bullet per ticked item).
 * @return string Safe HTML.
 */
function local_rtocompliance_render_quickadd_helper($gridid, $textareaid, $heading, array $options) {
    // BUG-TAS-OVERLAP-3 (v4.2.23): The previous flex-wrap implementation rendered
    // the checkboxes inside an mform "static" element wrapper.  On the EDIT view
    // that wrapper applies an effective height constraint via Moodle's
    // .fitem .felement layout — so checkbox rows past the first ~5 items
    // visually overflowed past the blue border and overlapped the next form
    // field's label.  Now wrapped in a native <details> element (collapsed by
    // default with item count in the summary) so the helper stays compact, is
    // explicitly self-sizing on expand, and can never overflow its container.
    // Also rendered via $mform->addElement('html', ...) at the call site
    // instead of addElement('static', ...) so no Moodle form-row wrapper is
    // applied around the helper at all.
    global $OUTPUT;
    $items = [];
    foreach ($options as $label) {
        $items[] = ['label' => (string) $label];
    }
    return $OUTPUT->render_from_template('local_rtocompliance/lib_quickadd_helper', [
        'detailsid' => $gridid . '-details',
        'gridid' => (string) $gridid,
        'textareaid' => (string) $textareaid,
        'heading' => (string) $heading,
        'count' => count($options),
        'options' => $items,
    ]);
}

function local_rtocompliance_generate_consultation_narrative($tas, $consultations) {
    if (empty($consultations)) {
        return '';
    }

    $qualcodevalue = $tas->qualificationcode;
    $qualnamevalue = $tas->qualificationname ?: $qualcodevalue;

    $methodlabels = [
        'meeting' => get_string('lib_tasn_method_meeting', 'local_rtocompliance'),
        'email' => get_string('lib_tasn_method_email', 'local_rtocompliance'),
        'informal' => get_string('lib_tasn_method_informal', 'local_rtocompliance'),
        'trainer' => get_string('lib_tasn_method_trainer', 'local_rtocompliance'),
        'review' => get_string('lib_tasn_method_review', 'local_rtocompliance'),
        'advisory' => get_string('lib_tasn_method_advisory', 'local_rtocompliance'),
        'site_visit' => get_string('lib_tasn_method_sitevisit', 'local_rtocompliance'),
        'survey' => get_string('lib_tasn_method_survey', 'local_rtocompliance'),
        'other' => get_string('lib_tasn_method_other', 'local_rtocompliance'),
    ];

    $lines = [];
    $lines[] = get_string('lib_tasn_heading', 'local_rtocompliance');
    $lines[] = "";
    $lines[] = get_string(
        'lib_tasn_intro',
        'local_rtocompliance',
        (object) ['code' => $qualcodevalue, 'name' => $qualnamevalue]
    );
    $lines[] = "";

    $feedbackthemes = [];
    $trainingimpacts = [];
    $assessmentimpacts = [];
    $nextmeetings = [];

    foreach ($consultations as $c) {
        $date = userdate($c->consultationdate, '%B %Y');
        $method = $methodlabels[$c->consultationtype] ?? ($c->consultationtype ?: $methodlabels['other']);
        $org = !empty($c->participantorg) ? $c->participantorg : get_string('lib_tasn_org_default', 'local_rtocompliance');
        $who = !empty($c->participantrole)
            ? get_string(
                'lib_tasn_who_role',
                'local_rtocompliance',
                (object) ['name' => $c->participantname, 'role' => $c->participantrole]
            )
            : $c->participantname;

        $line = get_string(
            'lib_tasn_line',
            'local_rtocompliance',
            (object) ['date' => $date, 'who' => $who, 'org' => $org, 'method' => $method]
        );
        if (!empty($c->feedback)) {
            $line .= " " . trim($c->feedback);
            $feedbackthemes[] = trim($c->feedback);
        }
        $lines[] = $line;

        if (!empty($c->impacttraining)) {
            $trainingimpacts[] = trim($c->impacttraining);
        }
        if (!empty($c->impactassessment)) {
            $assessmentimpacts[] = trim($c->impactassessment);
        }
        if (!empty($c->nextmeetingdate) && $c->nextmeetingdate > 0) {
            $nextmeetings[] = get_string('lib_tasn_next', 'local_rtocompliance', (object) [
                'date' => userdate($c->nextmeetingdate, '%d %B %Y'), 'name' => $c->participantname, 'org' => $org]);
        }
    }

    if ($trainingimpacts) {
        $lines[] = "";
        $lines[] = get_string('lib_tasn_impacttraining', 'local_rtocompliance');
        foreach ($trainingimpacts as $impact) {
            $lines[] = "- " . $impact;
        }
    }

    if ($assessmentimpacts) {
        $lines[] = "";
        $lines[] = get_string('lib_tasn_impactassessment', 'local_rtocompliance');
        foreach ($assessmentimpacts as $impact) {
            $lines[] = "- " . $impact;
        }
    }

    if ($feedbackthemes) {
        $lines[] = "";
        $lines[] = get_string('lib_tasn_themes', 'local_rtocompliance');
        $uniquethemes = array_unique($feedbackthemes);
        foreach ($uniquethemes as $theme) {
            $lines[] = "- " . $theme;
        }
    }

    // TAS-NO-FABRICATION (v6.2.39): only assert that feedback was incorporated when the RTO
    // has actually recorded a training or assessment impact above — otherwise this put an
    // unsupported claim into a compliance document. With nothing recorded, prompt the RTO to
    // complete it rather than fabricating a conclusion.
    $lines[] = "";
    if ($trainingimpacts || $assessmentimpacts) {
        $lines[] = get_string('lib_tasn_informed', 'local_rtocompliance');
    } else {
        $lines[] = get_string('lib_tasn_torecord', 'local_rtocompliance');
    }

    $lines[] = "";
    $lines[] = get_string('lib_tasn_ongoing', 'local_rtocompliance');
    $lines[] = get_string('lib_tasn_ongoing_desc', 'local_rtocompliance');

    if ($nextmeetings) {
        $lines[] = "";
        $lines[] = get_string('lib_tasn_upcoming', 'local_rtocompliance');
        foreach ($nextmeetings as $meeting) {
            $lines[] = "- " . $meeting;
        }
    }

    return implode("\n", $lines);
}

/**
 * Log a compliance action to the local_rtocompliance_log table.
 *
 * @param string $action     Action performed (create/update/delete/view)
 * @param string $component  Component name (rpl/certificate/trainer/etc.)
 * @param int    $itemid     ID of the affected record (0 for new records)
 * @param array  $data       Additional details to store as JSON
 */
/**
 * AUDIT-REWRITE (v4.2.47): pre-enrolment suitability decision engine.
 *
 * Reads the structured evidence captured on a $suit record (the
 * local_rtocompliance_suitability row) and the admin-supplied context
 * (req_prereq, req_lln_level, lln_actual_level) and returns the system
 * outcome, the list of reasons that drove that outcome, and the list of
 * support / recommendation messages that should be shown to the student
 * and recorded in the audit PDF.  Pure function — no DB writes.
 *
 * Outcome values (mirror the status enum on local_rtocompliance_suitability):
 *   - 'suitable'              — appears to meet all requirements
 *   - 'suitable_with_support' — meets entry req, but LLN/digital flag added
 *   - 'not_suitable'          — entry-requirement (prereq qualification) gap
 *
 * @param  stdClass $suit  the suitability row with evidence fields populated
 * @return array{outcome:string,reasons:string[],support:string[]}
 */
function local_rtocompliance_calculate_suitability(stdClass $suit): array {
    $reasons = [];
    $support = [];
    $outcome = 'suitable';

    $quallevels = [
        'school'     => 0, 'none' => 0,
        'cert1'      => 1, 'cert2' => 2,
        'cert3'      => 3, 'cert4' => 4,
        'diploma'    => 5, 'advdiploma' => 6,
        'bachelor'   => 7,
    ];
    $quallabels = [];
    foreach (array_keys($quallevels) as $qk) {
        $quallabels[$qk] = get_string('lib_suit_qual_' . $qk, 'local_rtocompliance');
    }

    // 1. Entry-requirement (prerequisite qualification) check.
    $reqprereq   = $suit->req_prereq ?? 'none';
    $studentqual = $suit->qualification ?? 'none';
    if ($reqprereq !== 'none' && isset($quallevels[$reqprereq])) {
        $reql = $quallevels[$reqprereq];
        $stul = $quallevels[$studentqual] ?? 0;
        if ($stul < $reql) {
            $outcome   = 'not_suitable';
            $reasons[] = get_string('lib_suit_r_prereq', 'local_rtocompliance', (object) [
                'required' => $quallabels[$reqprereq] ?? $reqprereq,
                'actual' => $quallabels[$studentqual] ?? $quallabels['none'],
            ]);
            $support[] = get_string('lib_suit_s_prereq', 'local_rtocompliance');
        }
    }

    // 2. LLN check.
    $reqlln = (float)($suit->req_lln_level ?? 3);
    $actuallln = (isset($suit->lln_actual_level) && $suit->lln_actual_level !== '' && $suit->lln_actual_level !== null)
        ? (float)$suit->lln_actual_level
        : null;
    if ($actuallln === null) {
        if ($outcome !== 'not_suitable') {
            $outcome = 'suitable_with_support';
        }
        $reasons[] = get_string('lib_suit_r_llnnone', 'local_rtocompliance', (string) $reqlln);
        $support[] = get_string('lib_suit_s_llnnone', 'local_rtocompliance');
    } else if ($actuallln < $reqlln) {
        if ($outcome !== 'not_suitable') {
            $outcome = 'suitable_with_support';
        }
        $reasons[] = get_string(
            'lib_suit_r_llnlow',
            'local_rtocompliance',
            (object) ['actual' => (string) $actuallln, 'required' => (string) $reqlln]
        );
        $support[] = get_string('lib_suit_s_llnlow', 'local_rtocompliance');
    }

    // 3. Digital literacy check (5 skills total, threshold = 3).
    $digital = !empty($suit->digital_skills) ? json_decode($suit->digital_skills, true) : [];
    if (!is_array($digital)) {
        $digital = [];
    }
    $digitalcount = count($digital);
    if ($digitalcount < 3) {
        if ($outcome === 'suitable') {
            $outcome = 'suitable_with_support';
        }
        $reasons[] = get_string('lib_suit_r_digital', 'local_rtocompliance', $digitalcount);
        $support[] = get_string('lib_suit_s_digital', 'local_rtocompliance');
    }

    // 4. Disability / reasonable-adjustment disclosure (informational —
    // never makes a student unsuitable, but always adds a support note).
    if (!empty(trim($suit->disability_disclosure ?? ''))) {
        $support[] = get_string('lib_suit_s_disability', 'local_rtocompliance');
    }

    return [
        'outcome' => $outcome,
        'reasons' => $reasons,
        'support' => $support,
    ];
}

/**
 * AUDIT-REWRITE (v4.2.47): builds the plain-language advice block shown
 * to the student on the confirmation screen and saved on the suitability
 * record (local_rtocompliance_suitability.advice) for inclusion in the
 * audit PDF.  Wording is tailored per outcome and reuses the reasons +
 * support arrays returned by local_rtocompliance_calculate_suitability().
 *
 * @param  string   $outcome  one of suitable / suitable_with_support /
 *                            not_suitable / override_*
 * @param  string[] $reasons  reasons array from the decision engine
 * @param  string[] $support  support array from the decision engine
 * @param  stdClass $tas      TAS row (qualificationcode + qualificationname)
 * @param  string   $rtoname  display name of the RTO
 * @return string             plain-text advice (newlines preserved for PDF)
 */
function local_rtocompliance_format_suitability_advice(string $outcome, array $reasons, array $support, stdClass $tas, string $rtoname): string {
    $course = $tas->qualificationcode . ' ' . $tas->qualificationname;
    $str = function (string $key) use ($course, $rtoname): string {
        return get_string('lib_suitadv_' . $key, 'local_rtocompliance', (object) ['course' => $course, 'rto' => $rtoname]);
    };
    $bullet = function (string $text): string {
        return "  • " . $text . "\n";
    };

    switch ($outcome) {
        case 'suitable':
        case 'override_suitable':
            $msg  = $str('suitable') . "\n\n";
            $msg .= $str('nextsteps') . "\n";
            $msg .= $bullet($str('suitable_n1'));
            $msg .= $bullet($str('suitable_n2'));
            $msg .= $bullet($str('suitable_n3'));
            break;

        case 'suitable_with_support':
        case 'override_suitable_with_support':
            $msg  = $str('support') . "\n\n";
            if (!empty($reasons)) {
                $msg .= $str('whyflagged') . "\n";
                foreach ($reasons as $r) {
                    $msg .= $bullet($r);
                }
                $msg .= "\n";
            }
            if (!empty($support)) {
                $msg .= $str('arranged') . "\n";
                foreach ($support as $s) {
                    $msg .= $bullet($s);
                }
                $msg .= "\n";
            }
            $msg .= $str('nextsteps') . "\n";
            $msg .= $bullet($str('support_n1'));
            $msg .= $bullet($str('support_n2'));
            break;

        case 'not_suitable':
        case 'override_not_suitable':
            $msg  = $str('notsuitable') . "\n\n";
            if (!empty($reasons)) {
                $msg .= $str('why') . "\n";
                foreach ($reasons as $r) {
                    $msg .= $bullet($r);
                }
                $msg .= "\n";
            }
            $msg .= $str('whatyoucando') . "\n";
            foreach ($support as $s) {
                $msg .= $bullet($s);
            }
            $msg .= $bullet($str('notsuitable_n1'));
            $msg .= $bullet($str('notsuitable_n2'));
            break;

        default:
            $msg = $str('pending');
    }

    return $msg;
}

function local_rtocompliance_log_action(string $action, string $component, int $itemid = 0, array $data = []): void {
    global $DB, $USER;
    try {
        $record = new stdClass();
        $record->action      = substr($action, 0, 50);
        $record->component   = substr($component, 0, 50);
        $record->itemid      = $itemid;
        $record->userid      = $USER->id ?? 0;
        $record->targetuserid = $data['targetuserid'] ?? null;
        $record->details     = !empty($data) ? json_encode($data) : null;
        // Bug N fix: use Moodle's getremoteaddr() instead of $_SERVER['REMOTE_ADDR']
        // directly — prevents IP spoofing via X-Forwarded-For / X-Real-IP headers on
        // unconfigured reverse proxies, consistent with audit_logger.php.
        $record->ipaddress   = getremoteaddr('0.0.0.0') ?: null;
        $record->timecreated = time();
        $DB->insert_record('local_rtocompliance_log', $record);
    } catch (Exception $e) {
        // Fail silently — logging must never break the primary workflow.
        debugging('local_rtocompliance_log_action error: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }
}

/**
 * Fix 9: Validate USI format — 10 alphanumeric uppercase characters.
 * Format: [A-Z0-9]{10} as specified by the USI Regulator.
 * Use this before sending a USI to the registry API to avoid unnecessary
 * API calls and to surface format errors to the user immediately.
 *
 * @param string $usi The USI value to validate.
 * @return bool True if format is valid, false otherwise.
 */
function local_rtocompliance_validate_usi_format($usi) {
    if (empty($usi) || !is_string($usi)) {
        return false;
    }
    return (bool) preg_match('/^[A-Z0-9]{10}$/', strtoupper(trim($usi)));
}

/**
 * Parse TAS entryrequirements text into an array of Yes/No question strings.
 * Each non-empty line (stripped of leading bullets/numbers) becomes one question.
 * Shared by suitability_send.php and suitability_bulk.php.
 * @param string $text
 */
function local_rtocompliance_parse_suitability_questions(string $text): array {
    $lines = preg_split('/\r?\n/', $text);
    $questions = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) {
            continue;
        }
        $line = preg_replace('/^[\-\*\+•·◦▪▸►]\s+/', '', $line);
        $line = preg_replace('/^\d+[\.\)\:]\s*/', '', $line);
        $line = trim($line);
        if (mb_strlen($line) < 5) {
            continue;
        }
        $questions[] = $line;
    }
    return $questions;
}

/**
 * Email the suitability checklist link to the student.
 * Shared by suitability_send.php and suitability_bulk.php.
 * @param object $user
 * @param object $tas
 * @param string $token
 */
function local_rtocompliance_send_suitability_email(object $user, object $tas, string $token): void {
    global $CFG;
    // FIX-RTO-TESTER-FEEDBACK-MAY1 #8 (v4.2.42): explicit recipient validation.
    // Tester reported "User 1 (Guest user) email (root@localhost) is invalid"
    // — that happens when an empty/zero $userid falls through to core_user::get_user
    // which returns the guest record (id=1).  Surface a clear error here instead
    // of silently sending to root@localhost.
    if (empty($user->id) || (int)$user->id <= 1) {
        throw new \moodle_exception(
            'error',
            'local_rtocompliance',
            '',
            get_string('lib_suitmail_nouser', 'local_rtocompliance', (int)($user->id ?? 0))
        );
    }
    if (!empty($user->deleted)) {
        throw new \moodle_exception(
            'error',
            'local_rtocompliance',
            '',
            get_string('lib_suitmail_deleted', 'local_rtocompliance', fullname($user))
        );
    }
    if (empty($user->email) || strpos($user->email, '@') === false) {
        throw new \moodle_exception(
            'error',
            'local_rtocompliance',
            '',
            get_string('lib_suitmail_noemail', 'local_rtocompliance', fullname($user))
        );
    }
    $formurl = $CFG->wwwroot . '/local/rtocompliance/suitability_form.php?token=' . $token;
    global $OUTPUT;
    $rtoname = get_config('local_rtocompliance', 'rtoname') ?: get_string('lib_suitmail_rtoname', 'local_rtocompliance');
    $a = (object) [
        'firstname' => $user->firstname,
        'course' => $tas->qualificationcode . ' ' . $tas->qualificationname,
        'qualname' => $tas->qualificationname,
        'url' => $formurl,
        'rto' => $rtoname,
    ];
    $subject = get_string('lib_suitmail_subject', 'local_rtocompliance', $a);
    $body  = get_string('lib_suitmail_dear', 'local_rtocompliance', $a) . "\n\n";
    $body .= get_string('lib_suitmail_intro', 'local_rtocompliance', $a) . "\n\n";
    $body .= get_string('lib_suitmail_clicklink', 'local_rtocompliance') . ' ';
    $body .= get_string('lib_suitmail_duration', 'local_rtocompliance') . "\n\n";
    $body .= get_string('lib_suitmail_linktext', 'local_rtocompliance', $a) . "\n\n";
    $body .= get_string('lib_suitmail_questions', 'local_rtocompliance') . "\n\n";
    $body .= get_string('lib_suitmail_regards', 'local_rtocompliance') . "\n" . $rtoname;

    $bodyhtml = $OUTPUT->render_from_template('local_rtocompliance/lib_suitability_email', [
        'firstname' => $user->firstname,
        'course' => $a->course,
        'formurl' => $formurl,
        'rtoname' => $rtoname,
    ]);

    $noreply = core_user::get_noreply_user();
    email_to_user($user, $noreply, $subject, $body, $bodyhtml);
}

/**
 * Auto-send a suitability checklist when a student is enrolled (called by observer).
 * Skips silently if the student already has any suitability record for this TAS,
 * or if the TAS has no entry requirements, or if the user has no valid email.
 * @param int $userid
 * @param int $tasid
 */
function local_rtocompliance_auto_send_suitability(int $userid, int $tasid): void {
    global $DB;
    $dbman = $DB->get_manager();
    if (!$dbman->table_exists('local_rtocompliance_suitability')) {
        return;
    }
    if ($DB->record_exists('local_rtocompliance_suitability', ['userid' => $userid, 'tasid' => $tasid])) {
        return;
    }
    $user = core_user::get_user($userid);
    if (!$user || !validate_email($user->email)) {
        return;
    }
    $tas = $DB->get_record('local_rtocompliance_tas', ['id' => $tasid]);
    if (!$tas || empty($tas->entryrequirements)) {
        return;
    }
    $questions = local_rtocompliance_parse_suitability_questions($tas->entryrequirements);
    if (empty($questions)) {
        return;
    }
    $token = bin2hex(random_bytes(32));
    $suitabilityid = $DB->insert_record(
        'local_rtocompliance_suitability',
        (object)[
            'tasid'        => $tasid,
            'userid'       => $userid,
            'token'        => $token,
            'status'       => 'pending',
            'timesent'     => time(),
            'timecreated'  => time(),
            'timemodified' => time(),
        ]
    );
    foreach ($questions as $i => $q) {
        $DB->insert_record(
            'local_rtocompliance_suitability_answers',
            (object)[
                'suitabilityid' => $suitabilityid,
                'question'      => $q,
                'answer'        => null,
                'displayorder'  => $i,
            ]
        );
    }
    local_rtocompliance_send_suitability_email($user, $tas, $token);
    local_rtocompliance_log_action(
        'suitability_auto_sent',
        'suitability',
        $suitabilityid,
        ['userid' => $userid, 'tasid' => $tasid]
    );
}

/**
 * Render the collapsible left-hand sidebar navigation.
 * Called from before_footer_html_generation hook — injected as position:fixed HTML.
 *
 * @return string Full sidebar HTML + init script.
 */
function local_rtocompliance_render_sidebar(): string {
    global $PAGE, $OUTPUT;

    $currentpath = $PAGE->has_set_url() ? $PAGE->url->get_path() : '';
    // Version 5.9.341: also capture the ?section= param so the four plugin_settings.php
    // items (which share one path and differ only by section) highlight correctly
    // instead of all matching — or none matching — via a path-only substring test.
    $currentsection = $PAGE->has_set_url() ? (string)($PAGE->url->get_param('section') ?? '') : '';

    // ── Inline SVG helper ──────────────────────────────────────────────────
    $icons = [
        'home'       => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>',
        'users'      => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'award'      => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>',
        'graduation' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/></svg>',
        'upload'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>',
        'download'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>',
        'user-check' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>',
        'eye'        => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>',
        'bar-chart'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg>',
        'message'    => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>',
        'alert'      => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
        'check-sq'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="m9 12 2 2 4-4"/></svg>',
        'book'       => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>',
        'shield'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/></svg>',
        'building'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="16" height="20" x="4" y="2" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01M16 6h.01M12 6h.01M12 10h.01M8 10h.01M16 10h.01M12 14h.01M8 14h.01M16 14h.01"/></svg>',
        'building-2' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18"/><path d="M6 12H4a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2"/><path d="M18 9h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-2"/><path d="M10 6h4"/><path d="M10 10h4"/><path d="M10 14h4"/><path d="M10 18h4"/></svg>',
        'link'       => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>',
        'scale'      => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m16 16 3-8 3 8c-.87.65-1.92 1-3 1s-2.13-.35-3-1Z"/><path d="m2 16 3-8 3 8c-.87.65-1.92 1-3 1s-2.13-.35-3-1Z"/><path d="M7 21h10"/><path d="M12 3v18"/><path d="M3 7h2c2 0 5-1 7-2 2 1 5 2 7 2h2"/></svg>',
        'trending'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/></svg>',
        'dollar'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
        'umbrella'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 12a11.05 11.05 0 0 0-22 0zm-5 7a3 3 0 0 1-6 0v-7"/></svg>',
        'refresh'    => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/></svg>',
        'settings'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>',
        'help'       => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>',
        'flask'      => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 3h6l1 10H8z"/><path d="M8 13c0 4 8 4 8 0"/><path d="M6 3h12"/></svg>',
        'rpl'        => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a10 10 0 1 0 10 10"/><polyline points="22 2 22 8 16 8"/><path d="M22 2 12 12"/></svg>',
        'chevron-l'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>',
        'chevron-r'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>',
        'menu'       => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="6" x2="20" y2="6"/><line x1="4" y1="18" x2="20" y2="18"/></svg>',
        'layout'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/></svg>',
        'play-sq'    => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="2.18" ry="2.18"/><polygon points="10 8 16 12 10 16 10 8"/></svg>',
        // Version 5.9.341: registered so Marketing Information, Issue Multi-Unit SOA and
        // NAT Reconciliation no longer fall back to the "?" help glyph.
        'info'       => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>',
        'file-check' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="m9 15 2 2 4-4"/></svg>',
        'search'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>',
    ];

    // ── Nav structure: [ label, [ [path, label, icon], ... ] ] ──────────────
    // v5.9.341 GETTING-STARTED-ORDER: reordered from the ASQA Quality-Area grouping
    // to a first-step -> last-step onboarding journey that mirrors the dashboard's
    // "Get Started" guide (index.php): Set up the RTO -> Workforce -> Training products
    // -> Students -> Certificates -> Data/Reporting -> Quality & Governance -> Help.
    // Also: added USI Verification + Qualification Certificate Hub (previously
    // off-menu), and removed the dead "Testing Engine" link (testing.php does not exist).
    $groups = [
        [
            'label' => '',
            'items' => [
                ['/local/rtocompliance/how_it_works.php', 'lib_nav_how_it_works', 'book'],
                ['/local/rtocompliance/faq.php', 'lib_nav_faq', 'help'],
                ['/local/rtocompliance/index.php', 'lib_nav_dashboard', 'home'],
                ['/local/rtocompliance/compliance_health.php', 'lib_nav_compliance_health', 'shield'],
                ['/local/rtocompliance/compliance_map.php', 'lib_nav_compliance_map', 'layout'],
                ['/local/rtocompliance/asqa_standards_map.php', 'lib_nav_asqa_compliance_mapping', 'check-sq'],
            ],
        ],
        [
            // STEP 1 — Configure the RTO before anything else.
            'label' => 'lib_nav_grp_set_up_your_rto',
            'items' => [
                ['/local/rtocompliance/plugin_settings.php?section=local_rtocompliance_settings', 'lib_nav_rto_settings', 'settings'],
                ['/local/rtocompliance/plugin_settings.php?section=local_rtocompliance_certs', 'lib_nav_certificate_settings', 'award'],
                ['/local/rtocompliance/plugin_settings.php?section=local_rtocompliance_api', 'lib_nav_platform_api_settings', 'link'],
                ['/local/rtocompliance/integrations.php', 'lib_nav_integrations', 'link'],
                ['/local/rtocompliance/plugin_settings.php?section=local_rtocompliance_statefunding', 'lib_nav_state_funding', 'dollar'],
                ['/local/rtocompliance/usi_settings.php', 'lib_nav_usi_verification', 'user-check'],
                ['/local/rtocompliance/locations.php', 'lib_nav_delivery_locations', 'building-2'],
            ],
        ],
        [
            // STEP 2 — VET workforce (QA3).
            'label' => 'lib_nav_grp_your_workforce',
            'items' => [
                ['/local/rtocompliance/workforce_management.php', 'lib_nav_workforce_management', 'users'],
                ['/local/rtocompliance/trainers.php', 'lib_nav_trainers_and_assessors', 'user-check'],
                ['/local/rtocompliance/supervision.php', 'lib_nav_supervision_log', 'eye'],
            ],
        ],
        [
            // STEP 3 — Training products (QA1).
            'label' => 'lib_nav_grp_training_products',
            'items' => [
                ['/local/rtocompliance/qualbuilder.php', 'lib_nav_qualification_builder', 'graduation'],
                ['/local/rtocompliance/course_map.php', 'lib_nav_moodle_course_map', 'network'],
                ['/local/rtocompliance/tas.php', 'lib_nav_training_strategies_tas', 'book'],
                ['/local/rtocompliance/validation.php', 'lib_nav_validation_register', 'check-sq'],
                ['/local/rtocompliance/rpl.php', 'lib_nav_rpl_and_credit_transfer', 'rpl'],
                ['/local/rtocompliance/transitions.php', 'lib_nav_training_transitions', 'refresh'],
            ],
        ],
        [
            // STEP 4 — Students & support (QA2).
            'label' => 'lib_nav_grp_students_and_support',
            'items' => [
                ['/local/rtocompliance/marketing_info.php', 'lib_nav_marketing_information', 'info'],
                ['/local/rtocompliance/students.php', 'lib_nav_student_records', 'users'],
                ['/local/rtocompliance/student_support.php', 'lib_nav_student_support', 'shield'],
                ['/local/rtocompliance/qualbuilder_results.php', 'lib_nav_student_results', 'bar-chart'],
            ],
        ],
        [
            // STEP 5 — Certificates & statements of attainment.
            'label' => 'lib_nav_grp_certificates',
            'items' => [
                ['/local/rtocompliance/qual_cert_hub.php', 'lib_nav_qual_certificate_hub', 'award'],
                ['/local/rtocompliance/certificates.php', 'lib_nav_issued_certificates', 'file-check'],
                ['/local/rtocompliance/generate_course_certs.php', 'lib_nav_generate_by_course', 'graduation'],
                ['/local/rtocompliance/soa_issue.php', 'lib_nav_issue_multi_unit_soa', 'file-check'],
                ['/local/rtocompliance/cert_templates.php', 'lib_nav_certificate_templates', 'layout'],
                ['/local/rtocompliance/cert_test.php', 'lib_nav_test_certificate', 'play-sq'],
            ],
        ],
        [
            // STEP 6 — Data provision & AVETMISS/NAT reporting.
            'label' => 'lib_nav_grp_data_and_reporting',
            'items' => [
                ['/local/rtocompliance/data_import.php', 'lib_nav_data_import', 'upload'],
                // PROGRAM-RECOGNITION (v6.3.36): sits between import and validation
                // because that is the order of the work - bring the data in, establish
                // which programs are nationally recognised, then validate and export.
                // A code nobody has classified is still reported - nothing is held
                // back - but it drives the USI count and the certificate type, and
                // raises a warning in AVETMISS Validation, so this has to be findable
                // rather than buried in Site administration.
                ['/local/rtocompliance/program_recognition.php', 'lib_nav_program_recognition', 'award'],
                // CODELIST-AUDIT (v6.3.33): was registered in settings.php only and
                // never added here, so the one report that lists records which cannot
                // be lodged was reachable only through Site administration.
                ['/local/rtocompliance/codelist_audit.php', 'lib_nav_avetmiss_code_list_integrity', 'file-check'],
                ['/local/rtocompliance/nat_validate.php', 'lib_nav_avetmiss_validation', 'check-sq'],
                ['/local/rtocompliance/natexport.php', 'lib_nav_avetmiss_export', 'download'],
                ['/local/rtocompliance/reconcile.php', 'lib_nav_nat_reconciliation', 'search'],
                ['/local/rtocompliance/ai_usage_report.php', 'lib_nav_ai_credit_usage', 'trending'],
            ],
        ],
        [
            // STEP 7 — Ongoing quality assurance & governance (QA4 + compliance).
            'label' => 'lib_nav_grp_quality_and_governance',
            'items' => [
                ['/local/rtocompliance/surveys.php', 'lib_nav_surveys_and_quality_indicators', 'message'],
                ['/local/rtocompliance/complaints.php', 'lib_nav_complaints_and_appeals', 'alert'],
                ['/local/rtocompliance/governance.php', 'lib_nav_leadership_and_governance', 'building'],
                ['/local/rtocompliance/risk.php', 'lib_nav_risk_management', 'shield'],
                ['/local/rtocompliance/thirdparty.php', 'lib_nav_third_party_arrangements', 'link'],
                ['/local/rtocompliance/feeprotection.php', 'lib_nav_fee_protection', 'dollar'],
                ['/local/rtocompliance/insurance.php', 'lib_nav_insurance_register', 'umbrella'],
            ],
        ],
        [
            // Help & reference — always last.
            'label' => 'lib_nav_grp_help',
            'items' => [
                ['/local/rtocompliance/support.php', 'lib_nav_support_centre', 'help'],
                ['/local/rtocompliance/practice_guides.php', 'lib_nav_practice_guides', 'scale'],
            ],
        ],
    ];

    // ── Build the template context ─────────────────────────────────────────
    // Brand subtitle: show the ACTUAL installed version on every page, so "did the upgrade run?"
    // is answerable at a glance. The number is the version Moodle has recorded in its database.
    $rtocsub = get_string('lib_sb_brand_sub', 'local_rtocompliance');
    $rtocdbver = '';
    try {
        $rtocdbver = (string) get_config('local_rtocompliance', 'version');
        $rtocrel = '';
        $rtocinfo = \core_plugin_manager::instance()->get_plugin_info('local_rtocompliance');
        if ($rtocinfo && isset($rtocinfo->release)) {
            $rtocrel = trim((string) $rtocinfo->release);
        }
        if ($rtocrel !== '') {
            $rtocsub = get_string('lib_sb_brand_sub_version', 'local_rtocompliance', $rtocrel);
        } else if ($rtocdbver !== '') {
            $rtocsub = get_string('lib_sb_brand_sub_version', 'local_rtocompliance', $rtocdbver);
        }
    } catch (\Throwable $e) {
        $rtocsub = get_string('lib_sb_brand_sub', 'local_rtocompliance');
    }

    $data = [
        'menuicon' => $icons['menu'],
        'collapseicon' => $icons['chevron-l'],
        'dashurl' => (new moodle_url('/local/rtocompliance/index.php'))->out(false),
        'brandsub' => $rtocsub,
        'hasdbversion' => $rtocdbver !== '',
        'dbversion' => $rtocdbver,
        'groups' => [],
        // Credits widget — links to the documentation on how credits work, hidden when collapsed.
        'creditsurl' => local_rtocompliance_credits_info_url(),
        // Hidden config div for the sidebar credit balance. The balance is fetched through byok_ai.php, which
        // adds the LMS Labs API key on the server, so the key is never printed into the page.
        'apiconfigattrs' => \local_rtocompliance\byok::page_attributes_html(),
    ];
    $first = true;
    foreach ($groups as $group) {
        $g = [
            'notfirst' => !$first,
            'haslabel' => !empty($group['label']),
            'label' => !empty($group['label']) ? get_string($group['label'], 'local_rtocompliance') : '',
            'items' => [],
        ];
        $first = false;
        foreach ($group['items'] as [$path, $labelkey, $iconname]) {
            // Version 5.9.341: match on the resolved path, and when the menu item carries a
            // ?section= query (settings pages) require that section to match too.
            $itemparts = explode('?', $path, 2);
            $itempath  = $itemparts[0];
            $active    = false;
            if ($itempath !== '' && $itempath === $currentpath) {
                if (isset($itemparts[1])) {
                    parse_str($itemparts[1], $itemquery);
                    $active = (!empty($itemquery['section']) && $itemquery['section'] === $currentsection);
                } else {
                    $active = true;
                }
            }
            $g['items'][] = [
                'url' => (new moodle_url($path))->out(false),
                'active' => $active,
                'label' => get_string($labelkey, 'local_rtocompliance'),
                'icon' => $icons[$iconname] ?? $icons['help'],
            ];
        }
        $data['groups'][] = $g;
    }
    $html = $OUTPUT->render_from_template('local_rtocompliance/lib_sidebar', $data);

    // The sidebar styles live in styles.css.
    // -- Sidebar JS v9 -------------------------------------------------------
    // Loaded as an AMD module to comply with Moodle 4.3+ CSP 'self' directive.
    $PAGE->requires->js_call_amd('local_rtocompliance/sidebar', 'init');
    // Table scroll wrapper and full-screen expand.
    $PAGE->requires->js_call_amd('local_rtocompliance/tables', 'init');

    // Version 6.2.68: Emit the floating AI assistant here, inside the plugin's own
    // main-region output, so it renders on themes that drop hook-injected HTML
    // (e.g. "academi"). Returns '' unless enabled + staff + creds ready.
    $html .= local_rtocompliance_assistant_widget_html();

    return $html;
}


/**
 * Documentation page explaining LMS Labs credits.
 *
 * The plugin never links to a page that sells credits or plugin access: it points to
 * the documentation, which explains what the optional credit service covers.
 *
 * @return string
 */
function local_rtocompliance_credits_info_url(): string {
    return \local_rtocompliance\local\credits::INFO_URL;
}

/**
 * Render a row of headline statistic cards from the stat_cards template.
 *
 * @param array $cards Each card: label, value, color, icon (a name for local_rtocompliance_stat_icon()
 *                     or trusted SVG markup) and an optional tip.
 * @param string $wrapperclass Class of the row.
 * @return string HTML.
 */
function local_rtocompliance_render_stat_cards(array $cards, string $wrapperclass = 'stats-cards'): string {
    global $OUTPUT;
    $data = ['wrapperclass' => $wrapperclass, 'cards' => []];
    foreach ($cards as $card) {
        $icon = (string)($card['icon'] ?? '');
        if ($icon !== '' && strpos($icon, '<') === false) {
            $icon = local_rtocompliance_stat_icon($icon);
        }
        $data['cards'][] = [
            'label' => (string)($card['label'] ?? ''),
            'value' => (string)($card['value'] ?? ''),
            'color' => (string)($card['color'] ?? 'blue'),
            'icon' => $icon,
            'tip' => (string)($card['tip'] ?? ''),
        ];
    }
    return $OUTPUT->render_from_template('local_rtocompliance/stat_cards', $data);
}

/**
 * Render a row of plain summary figures from the summary_tiles template.
 *
 * @param array $tiles Each tile: value, label, optional valueclass and tip.
 * @param string $style 'rtoc' for the rtoc-stat-card look, 'inner' for the stat-card/stat-value look.
 * @param string $wrapperclass Class of the row.
 * @return string HTML.
 */
function local_rtocompliance_render_summary_tiles(array $tiles, string $style = 'rtoc', string $wrapperclass = ''): string {
    global $OUTPUT;
    $classes = $style === 'inner'
        ? ['tileclass' => 'stat-card', 'numberclass' => 'stat-value', 'labelclass' => 'stat-label']
        : ['tileclass' => 'rtoc-stat-card', 'numberclass' => 'rtoc-stat-number', 'labelclass' => 'rtoc-stat-label'];
    $data = $classes + ['wrapperclass' => $wrapperclass ?: ($style === 'inner' ? 'rtoc-inner-stat-grid' : 'rtoc-stat-cards mb-4'),
        'tiles' => []];
    foreach ($tiles as $tile) {
        $data['tiles'][] = [
            'value' => (string)($tile['value'] ?? ''),
            'label' => (string)($tile['label'] ?? ''),
            'valueclass' => (string)($tile['valueclass'] ?? ''),
            'tip' => (string)($tile['tip'] ?? ''),
        ];
    }
    return $OUTPUT->render_from_template('local_rtocompliance/summary_tiles', $data);
}

/**
 * Return a minimal SVG icon string for use in stat-icon-wrap divs.
 * @param string $name
 */
function local_rtocompliance_stat_icon(string $name): string {
    static $icons = [];
    if (empty($icons)) {
        $s = function (string $paths): string {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"'
                . ' stroke="currentColor" stroke-width="2" stroke-linecap="round"'
                . ' stroke-linejoin="round">' . $paths . '</svg>';
        };
        $icons = [
            'bar'      => $s('<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>'),
            'check'    => $s('<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>'),
            'clock'    => $s('<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>'),
            'alert'    => $s('<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>'),
            'shield'   => $s('<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>'),
            'users'    => $s('<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>'),
            'user'     => $s('<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>'),
            'calendar' => $s('<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>'),
            'award'    => $s('<circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/>'),
            'mail'     => $s('<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/>'),
            'file'     => $s('<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>'),
            'x'        => $s('<circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>'),
            'dollar'   => $s('<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'),
            'book'     => $s('<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>'),
            'list'     => $s('<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>'),
            'activity' => $s('<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>'),
            'target'   => $s('<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/>'),
            'percent'  => $s('<line x1="19" y1="5" x2="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/>'),
            'star'     => $s('<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>'),
            'trending' => $s('<polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/>'),
        ];
    }
    return $icons[$name] ?? $icons['bar'];
}

/**
 * ROLE-SPLIT (v4.2.30, 30 Apr 2026): resolve the calling user's RTO Compliance
 * role tier as a single string, used by trainer_dashboard.php, settings.php,
 * and the Primary Navigation hook below.  Result tiers (highest → lowest):
 *   'siteadmin' — moodle/site:config
 *   'manager'   — local/rtocompliance:manage  (full dashboard, governance, financials)
 *   'trainer'   — local/rtocompliance:viewtrainer  (own classes / students / surveys)
 *   'student'   — none of the above (own profile only)
 */
function local_rtocompliance_user_role(): string {
    global $DB, $USER;

    if (!isloggedin() || isguestuser()) {
        return 'student';
    }
    $sysctx = context_system::instance();
    if (is_siteadmin()) {
        return 'siteadmin';
    }
    if (
        has_capability('local/rtocompliance:manage', $sysctx)
        || has_capability('local/rtocompliance:viewall', $sysctx)
    ) {
        return 'manager';
    }
    if (has_capability('local/rtocompliance:viewtrainer', $sysctx)) {
        return 'trainer';
    }
    // Fallback: users with Moodle's built-in editingteacher or teacher role
    // in any course context are treated as trainers without requiring a manual
    // capability assignment in Site Administration → Permissions.  This means
    // teachers see their trainer-scoped view straight away after installation,
    // before the administrator has had a chance to assign custom capabilities.
    $teacherroleids = $DB->get_fieldset_select(
        'role',
        'id',
        "archetype IN ('editingteacher', 'teacher')"
    );
    if ($teacherroleids) {
        [$insql, $params] = $DB->get_in_or_equal($teacherroleids);
        $params[] = (int)$USER->id;
        // FIX-BLOCK-TEACHER-BLANK (v4.4.47): Changed ctx.contextlevel >= 50 to >= 10.
        // The previous query only detected teacher role assignments at course level
        // or below (50=course, 70=module, 80=block). Teachers assigned at category
        // level (40) or system level (10) were silently missed → role fell through
        // to 'student' → block rendered completely blank for those users.
        // Changing to >= 10 catches all valid Moodle context levels.
        $hasrole = $DB->record_exists_sql(
            "SELECT 1
               FROM {role_assignments} ra
               JOIN {context} ctx ON ctx.id = ra.contextid
              WHERE ra.roleid $insql
                AND ra.userid = ?
                AND ctx.contextlevel >= 10",
            $params
        );
        if ($hasrole) {
            return 'trainer';
        }
    }
    return 'student';
}

/**
 * NAV-PRIMARY (v4.2.30, 30 Apr 2026): the dashboard previously lived ONLY in
 * the Site Administration tree (settings.php), which Moodle's standard themes
 * (Boost, Classic, etc.) only surface to users holding moodle/site:config.
 * A role-mapped manager / trainer therefore HAD the local/rtocompliance:manage
 * cap but had no way to discover or navigate to the dashboard from any nav
 * menu.  This callback registers an "RTO Compliance" entry in Moodle's global
 * navigation tree (rendered as a top-level item in the Boost primary nav and
 * as a Site-pages branch in Classic) that routes every authenticated user to
 * the correct role-scoped landing page:
 *   siteadmin / manager → /local/rtocompliance/index.php   (full dashboard)
 *   trainer             → /local/rtocompliance/trainer_dashboard.php
 *   student             → no nav entry shown
 *
 * Site Administration → RTO Compliance is preserved (settings.php) for the
 * actual configuration screens, but it is no longer the only entry point.
 * @param global_navigation $nav
 */
function local_rtocompliance_extend_navigation(global_navigation $nav) {
    global $PAGE, $SESSION;

    // AVETMISS PROFILE GATE (v6.3.0, replaces the one-shot LOGIN-PROFILE-PROMPT
    // of v5.9.314) ─────────────────────────────────────────────────────────────
    // The old behaviour set a session flag at login and consumed it on the very
    // next page: one nudge, then the student could click away and carry on
    // training with no date of birth, no USI and no address — which is exactly
    // the data ASQA expects the RTO to hold. The gate below is persistent: it
    // re-checks on every page build, so an incomplete student keeps landing back
    // on My AVETMISS Profile until the mandatory fields are filled in.
    //
    // This runs while the global navigation is initialised — after require_login()
    // on the destination page and before any output — so redirect() is safe here.
    // Guests, admins, "login as" sessions, staff with the bypass capability, and
    // the allowlisted pages (login, logout, policies, admin, file serving) are all
    // excluded inside local_rtocompliance_profile_gate_check().
    local_rtocompliance_profile_gate_check();

    // Legacy flag from the pre-6.3.0 observer — clear it so an old session that
    // still carries it doesn't leave stale state behind. The gate above has
    // already made the redirect decision on its own.
    if (isset($SESSION->local_rtocompliance_needs_profile)) {
        unset($SESSION->local_rtocompliance_needs_profile);
    }

    if (!isloggedin() || isguestuser()) {
        return;
    }
    $role = local_rtocompliance_user_role();
    if ($role === 'student') {
        // Version 5.9.393: give students a persistent "My Certificates" navigation link so
        // they can reach their certificate download portal from anywhere after logging
        // in (previously students got no plugin nav entry at all — the only link was
        // buried on their Moodle profile page). mycerts.php enforces its own access
        // control (a student only ever sees their own certificates).
        if (has_capability('local/rtocompliance:viewown', context_system::instance())) {
            $nav->add(
                get_string('mycertificates', 'local_rtocompliance'),
                new moodle_url('/local/rtocompliance/mycerts.php'),
                navigation_node::TYPE_CUSTOM,
                null,
                'local_rtocompliance_mycerts',
                new pix_icon('i/badge', '')
            );
        }
        return;
    }
    if ($role === 'trainer') {
        $url   = new moodle_url('/local/rtocompliance/trainer_dashboard.php');
        $label = get_string('trainerdashboard', 'local_rtocompliance');
    } else {
        $url   = new moodle_url('/local/rtocompliance/index.php');
        $label = get_string('rtocompliance_navtitle', 'local_rtocompliance');
    }
    $node = $nav->add(
        $label,
        $url,
        navigation_node::TYPE_CUSTOM,
        null,
        'local_rtocompliance_primary',
        new pix_icon('i/competencies', '')
    );
    if ($node) {
        $node->showinflatnavigation = true; // Boost primary nav (top bar)
    }
}

/**
 * v4.2.36/v4.2.37 — Generate the certificate PDF, email it to the student, mark
 * the cert emailed, log the action. Shared by:
 *   - email_cert.php (single-cert legacy + AJAX paths)
 *   - bulk_action_cert.php (bulk email loop)
 *
 * Caller is responsible for capability checks and USI gating before invocation.
 *
 * @param object $cert Row from local_rtocompliance_certs (must have ->id, ->certnumber,
 *                     ->certtype, ->qualificationcode, ->qualificationname, ->units,
 *                     ->issuedate, ->replacement_of, ->emailsent, ->verifytoken).
 * @param object $user Row from {user} (must have ->id, ->email, ->firstname, ->lastname).
 * @return array {ok: bool, email: string, error?: string}
 */
function local_rtocompliance_send_certificate_email(object $cert, object $user): array {
    global $CFG, $DB, $USER;

    // Version 5.9.321 ORPHAN-FIX: emailcerts setting was defined in RTO Settings → Certificate
    // Settings but never checked here. When disabled, return early without sending or
    // recording. Callers should treat success=false + reason='disabled' as non-fatal.
    if (!get_config('local_rtocompliance', 'emailcerts')) {
        // EMAIL-RESULT-SHAPE (v5.9.406): every caller (email_cert.php, bulk_action_cert.php)
        // reads $res['ok'], $res['email'] and $res['error']. The disabled path previously
        // returned ['success'=>false,'reason'=>...] with none of those keys, producing an
        // "undefined array key 'ok'" warning and a blank failure reason. Return the
        // canonical shape so the disabled state surfaces as a clean, explained skip.
        return [
            'ok'      => false,
            'email'   => $user->email ?? '',
            'error'   => get_string('lib_certemail_disabled', 'local_rtocompliance'),
            'reason'  => 'disabled',
        ];
    }

    $rtoname = get_config('local_rtocompliance', 'rtoname') ?: get_string('lib_default_rtoname', 'local_rtocompliance');
    $certtypes = local_rtocompliance_get_certificate_types();
    $certtypename = $certtypes[$cert->certtype] ?? $cert->certtype;

    // Version 4.2.58 — Single source of truth for PDF rendering: route through the
    // canonical render_certificate_pdf_string() (which itself dispatches
    // to template renderer first, then ASQA-compliant legacy fallback).
    // This eliminates the second hard-coded TCPDF generator that used to
    // live inline in this function and was missing five ASQA mandates
    // (see audit notes in v4.2.58 changelog).
    $pdfbytes = local_rtocompliance_render_certificate_pdf_string($cert, $user);
    $filename = 'certificate_' . $cert->certnumber . '.pdf';
    // make_request_directory() is removed by Moodle when the request ends.
    $temppath = make_request_directory() . '/' . $filename;
    file_put_contents($temppath, $pdfbytes);

    // FIX-TEMPFILE-CLEANUP (v5.9.277): register a shutdown function to clean up
    // the temp PDF even if email_to_user() throws an uncaught exception before
    // the explicit @unlink() below is reached.  The shutdown callback is a no-op
    // if the file has already been deleted by the normal path.
    register_shutdown_function(
        function () use ($temppath) {
            if (file_exists($temppath)) {
                @unlink($temppath);
            }
        }
    );

    // Subject/body — reissues use different strings.
    $isreissue = !empty($cert->replacement_of);
    $originalcert = $isreissue ? $DB->get_record('local_rtocompliance_certs', ['id' => $cert->replacement_of]) : null;

    if ($isreissue && $originalcert) {
        $subject = get_string(
            'email_reissue_subject',
            'local_rtocompliance',
            [
                'certtype'       => $certtypename,
                'originalnumber' => $originalcert->certnumber,
            ]
        );
        $messagehtml = get_string(
            'email_reissue_body',
            'local_rtocompliance',
            [
                'fullname'       => fullname($user),
                'certtype'       => $certtypename,
                'certnumber'     => $cert->certnumber,
                'originalnumber' => $originalcert->certnumber,
                'originaldate'   => userdate($originalcert->issuedate, '%d %B %Y'),
                'rtoname'        => $rtoname,
            ]
        );
    } else {
        $subject = get_string('email_certificate_subject', 'local_rtocompliance', $certtypename);
        $messagehtml = get_string(
            'email_certificate_body',
            'local_rtocompliance',
            [
                'fullname'   => fullname($user),
                'certtype'   => $certtypename,
                'certnumber' => $cert->certnumber,
                'rtoname'    => $rtoname,
            ]
        );
    }

    $messagetext = html_to_text($messagehtml);
    $supportuser = core_user::get_support_user();

    $sent = email_to_user($user, $supportuser, $subject, $messagetext, $messagehtml, $temppath, $filename);
    @unlink($temppath);

    if (!$sent) {
        return ['ok' => false, 'email' => $user->email, 'error' => get_string('lib_certemail_failed', 'local_rtocompliance')];
    }

    $now = time();
    $DB->set_field('local_rtocompliance_certs', 'emailsent', 1, ['id' => $cert->id]);
    $DB->set_field('local_rtocompliance_certs', 'emailsentdate', $now, ['id' => $cert->id]);
    $DB->set_field('local_rtocompliance_certs', 'timemodified', $now, ['id' => $cert->id]);

    $DB->insert_record(
        'local_rtocompliance_log',
        [
            'action'       => 'email_certificate',
            'component'    => 'certificates',
            'itemid'       => $cert->id,
            'userid'       => $USER->id,
            'targetuserid' => $user->id,
            'details'      => json_encode(
                [
                    'certnumber' => $cert->certnumber,
                    'email'      => $user->email,
                    'isreissue'  => $isreissue,
                ]
            ),
            'ipaddress'    => getremoteaddr(),
            'timecreated'  => $now,
        ]
    );

    return ['ok' => true, 'email' => $user->email];
}

/**
 * v4.2.37 — Render the certificate PDF to an in-memory string (no file I/O,
 * no email, no DB writes). Used by bulk_action_cert.php "download_zip" action
 * to build a ZipArchive of multiple PDFs to stream to the admin.
 *
 * @param object $cert Row from local_rtocompliance_certs.
 * @param object $user Row from {user}.
 * @param string $orientationoverride
 * @return string Raw PDF bytes.
 */
function local_rtocompliance_render_certificate_pdf_string(object $cert, object $user, string $orientationoverride = ''): string {
    global $CFG;
    require_once($CFG->libdir . '/pdflib.php');

    // CERT-TEMPLATE-BUILDER (v4.2.40+) — if an active approved template
    // exists for this cert type, render it via the template renderer.
    // After v4.2.58 the upgrade routine seeds default approved templates
    // for all four cert types on a fresh install, so the legacy fallback
    // below is only ever hit when an admin explicitly deactivates every
    // template.  Even so, the fallback is now also ASQA-compliant.
    try {
        // Version 4.3.0 CERT-TEMPLATE-AUDIENCES — pick_for_cert() honours
        // (1) the cert's saved certtmplid (set at issue time on every
        // v4.3.0+ cert, stable across reissues), then
        // (2) (certtype + cert->audience) when an audience hint was
        // attached to the row, then
        // (3) (certtype + 'default'), then
        // (4) any active template for the certtype (back-compat).
        $activetmpl = \local_rtocompliance\cert_template::pick_for_cert($cert);
        if (!$activetmpl) {
            // Version 5.9.361 NO-MULTIPAGE: with no admin template active, render the
            // single-page ASQA starter design through the (single-page) template
            // renderer instead of dropping to the legacy multi-page TCPDF fallback
            // below (which uses SetAutoPageBreak(true) + flowing MultiCell content
            // and paginates to 2-3 pages). Guarantees exactly one page + a correctly
            // organised layout for every certificate, template or not.
            $startertype = in_array($cert->certtype, ['testamur', 'statement', 'record', 'completion'], true)
                ? $cert->certtype : 'statement';
            $starterdesign = \local_rtocompliance\cert_template::build_starter_design($startertype);
            $activetmpl = (object) [
                'id'         => 0,
                'name'       => ucfirst($startertype),
                'certtype'   => $startertype,
                'audience'   => 'default',
                'designjson' => json_encode($starterdesign),
            ];
        }
        if ($activetmpl) {
            $payload = \local_rtocompliance\cert_template_renderer::resolve_payload($cert, $user);
            // Version 4.3.0 — apply per-template payload overrides written into
            // designjson.overrides{} by cert_template_edit.php so an
            // audience-specific template can stamp e.g. its own
            // apprenticeship statement without re-typing every field.
            try {
                $design = \local_rtocompliance\cert_template::decode_design($activetmpl);
                if (!empty($design['overrides']) && is_array($design['overrides'])) {
                    foreach ($design['overrides'] as $ovkey => $ovval) {
                        if ($ovval === '' || $ovval === null) {
                            continue;
                        }
                        $payload[(string) $ovkey] = $ovval;
                    }
                }
            } catch (\Throwable $eov) {
                debugging(
                    'cert_template overrides apply failed (non-fatal): ' . $eov->getMessage(),
                    DEBUG_DEVELOPER
                );
            }
            return \local_rtocompliance\cert_template_renderer::render($activetmpl, $payload, $orientationoverride);
        }
    } catch (\Throwable $e) {
        // Template render failure must NEVER break certificate issuance —
        // fall through to the legacy renderer.
        //
        // H3-TEMPLATE-FALLBACK-LOG (v5.9.305): the previous code only called
        // debugging() at DEBUG_DEVELOPER, which is invisible on production sites.
        // Admins were unknowingly issuing certs from the legacy TCPDF layout
        // (which may lack current branding, NRT logo positioning, or custom fields)
        // with no indication that the template system had failed.
        //
        // Fix: always log to local_rtocompliance_log (visible in the admin audit view)
        // AND write a lightweight config flag so the dashboard can surface a warning
        // banner even if no one is watching the logs.
        debugging(
            'cert_template render failed, falling back to legacy layout: ' . $e->getMessage(),
            DEBUG_DEVELOPER
        );
        try {
            global $DB, $USER;
            if ($DB->get_manager()->table_exists('local_rtocompliance_log')) {
                $fallbacklog = new stdClass();
                $fallbacklog->action       = 'cert_template_fallback';
                $fallbacklog->component    = 'certs';
                $fallbacklog->itemid       = $cert->id ?? 0;
                $fallbacklog->userid       = $USER->id ?? 0;
                $fallbacklog->targetuserid = $cert->userid ?? null;
                $fallbacklog->details      = json_encode(
                    [
                        'certnumber' => $cert->certnumber ?? '',
                        'certtype'   => $cert->certtype ?? '',
                        'error'      => substr($e->getMessage(), 0, 500),
                    ]
                );
                $fallbacklog->ipaddress   = getremoteaddr('');
                $fallbacklog->timecreated = time();
                $DB->insert_record('local_rtocompliance_log', $fallbacklog);
            }
            // Lightweight config flag — dashboard reads this and shows an amber warning.
            $prev = (int) get_config('local_rtocompliance', 'cert_template_fallback_count');
            set_config('cert_template_fallback_count', $prev + 1, 'local_rtocompliance');
            set_config(
                'cert_template_fallback_last',
                json_encode(
                    [
                        'certnumber' => $cert->certnumber ?? '',
                        'certtype'   => $cert->certtype ?? '',
                        'time'       => time(),
                        'error'      => substr($e->getMessage(), 0, 255),
                    ]
                ),
                'local_rtocompliance'
            );
        } catch (\Throwable $logex) {
            // Log write must never throw — this is inside a fallback handler.
            debugging('cert_template fallback logger error: ' . $logex->getMessage(), DEBUG_DEVELOPER);
        }
    }

    return local_rtocompliance_render_certificate_legacy_pdf($cert, $user, $orientationoverride);
}

/**
 * v4.2.58 — Single ASQA-COMPLIANT legacy/fallback PDF generator.
 *
 * Before v4.2.58 there were two near-identical hard-coded TCPDF
 * generators (one inline in send_certificate_email(), one inline in
 * render_certificate_pdf_string()).  The ASQA cert audit hit on
 * An ASQA cert audit found the fallback was missing
 * five ASQA mandates.  v4.2.58 collapses both copies into this single
 * helper and fixes all five gaps:
 *
 *   1. NRT logo top-right (official ASQA PNG artwork, v4.4.1+) — required on
 *      testamur and Statement of Attainment only (not Record of Results
 *      or Completion, per the NRT Logo Conditions of Use Policy).
 *      AQF logo is painted below the NRT logo on the same two types.
 *      Organisation seal (RTO corporate identifier) is painted at the
 *      bottom-centre on testamur and SoA per ASQA Practice Guide items
 *      1(e) and 2(e) (v4.4.2 ASQA-AUDIT-LEGACY-LOGOS).
 *   2. AQF statement uses the ASQA-mandated wording "is recognised
 *      within the Australian Qualifications Framework" (was "is
 *      issued under" — wrong).
 *   3. Attainment wording "has fulfilled the requirements for"
 *      (was "has successfully completed all requirements for the" —
 *      wrong wording per ASQA fact sheet).
 *   4. Authorised signatory block (name + title from settings) above
 *      a printed signature line, bottom-left of the cert.
 *   5. Authenticity measure: verify URL + cert number bottom-right
 *      so a third party can verify the cert is real.
 *
 * Default page orientation per cert type matches the ASQA fact sheet
 * sample diagrams (testamur LANDSCAPE, statement/record PORTRAIT,
 * completion LANDSCAPE).
 *
 * @param object $cert
 * @param object $user
 * @param string $orientationoverride
 * @return string Raw PDF bytes
 */
function local_rtocompliance_render_certificate_legacy_pdf(object $cert, object $user, string $orientationoverride = ''): string {
    global $CFG;
    require_once($CFG->libdir . '/pdflib.php');

    $rtoname        = get_config('local_rtocompliance', 'rtoname') ?: get_string('lib_default_rtoname', 'local_rtocompliance');
    $rtocode        = get_config('local_rtocompliance', 'rtocode') ?: '';
    $signatoryname  = get_config('local_rtocompliance', 'signatoryname') ?: '';
    $signatorytitle = get_config('local_rtocompliance', 'signatorytitle') ?: '';
    $aqfstmt        = get_config('local_rtocompliance', 'aqfstatement');
    if (!$aqfstmt) {
        $code = $cert->qualificationcode ?: '';
        $aqfstmt = $code
            ? get_string('lib_pdf_aqf_code', 'local_rtocompliance', $code)
            : get_string('lib_certfooter_default', 'local_rtocompliance');
    }
    $verifyurl = get_config('local_rtocompliance', 'verifyurl') ?: '';

    // ASQA-COMPLIANCE-PASS-2 (v4.2.59) — optional descriptor settings.
    $industrydescriptor   = get_config('local_rtocompliance', 'industrydescriptor') ?: '';
    $occupationalstream   = get_config('local_rtocompliance', 'occupationalstream') ?: '';
    $apprenticeshipstmt   = get_config('local_rtocompliance', 'apprenticeshipstatement') ?: '';
    $languagestmt         = get_config('local_rtocompliance', 'languagestatement') ?: '';
    $skillsetstmt         = get_config('local_rtocompliance', 'skillsetstatement') ?: '';
    // ASQA-COMPLIANCE-PASS-3 (v4.2.60) — completion-of-course statement (SoA).
    $completionstmt       = get_config('local_rtocompliance', 'completionofcoursestatement') ?: '';

    // ASQA-COMPLIANCE-PASS-2 (v4.2.59) — uploaded RTO logo + signature image.
    // FIX-RTO-LOGO-SETTINGS-GAP (v5.9.318): use resolve_compliance_asset_path so the
    // RTO Settings page logo (filearea 'logo') is used as a fallback when no logo has
    // been uploaded via the cert template branding panel (FA_BRANDING filearea).
    $rtologopath = \local_rtocompliance\cert_template::resolve_compliance_asset_path(
        \local_rtocompliance\cert_template::BRANDING_ITEMID_LOGO,
        'logo',
        ''
    );
    // FIX-LEGACY-SIG-SETTINGS-GAP (v5.9.327): the legacy fallback renderer was
    // calling get_branding_path() (FA_BRANDING filearea only) for the CEO signature,
    // so RTOs who uploaded the signature via RTO Settings → Certificate Elements
    // (filearea 'ceo_signature_file') always got a blank signature on the legacy path.
    // The modern renderer already uses resolve_compliance_asset_path() correctly since
    // v5.9.320. Now both paths are consistent.
    $sigpath     = \local_rtocompliance\cert_template::resolve_compliance_asset_path(
        \local_rtocompliance\cert_template::BRANDING_ITEMID_SIGNATURE,
        'ceo_signature_file',
        ''
    );

    $certtypes = local_rtocompliance_get_certificate_types();
    $certtypename = $certtypes[$cert->certtype] ?? $cert->certtype;

    // Default orientation per cert type (ASQA fact sheet diagrams).
    // NRT-ORIENT-OVERRIDE (v4.4.7): caller may pass 'P' or 'L' to force orientation
    // (used by cert_test.php so admins can preview both sides of a design).
    if ($orientationoverride === 'P' || $orientationoverride === 'L') {
        $orientation = $orientationoverride;
    } else {
        $orientation = ($cert->certtype === 'statement' || $cert->certtype === 'record') ? 'P' : 'L';
    }

    $pdf = new pdf($orientation, 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator(get_string('pluginname', 'local_rtocompliance'));
    $pdf->SetAuthor($rtoname);
    $pdf->SetTitle($certtypename . ' - ' . fullname($user));
    $pdf->SetSubject(get_string('lib_pdf_subject', 'local_rtocompliance'));
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(20, 18, 20);
    // Version 5.9.361 NO-MULTIPAGE: auto page-break OFF so this legacy fallback can never
    // paginate to 2-3 pages (the "3-page nightmare"). It is now only reached if the
    // single-page template renderer above throws; a clipped single page is the
    // correct degraded behaviour there.
    $pdf->SetAutoPageBreak(false, 0);
    $pdf->AddPage();

    $pagew = ($orientation === 'L') ? 297 : 210;
    $pageh = ($orientation === 'L') ? 210 : 297;
    $contentw = $pagew - 40;

    // ── ASQA-COMPLIANCE-PASS-2 (v4.2.59) — SoA prominent banner at TOP ─────
    // Fact sheet (page 4) requires the "A Statement of Attainment is
    // issued..." statement to be PROMINENT — placing it at the bottom as a
    // footer is not enough. Render it as a bordered banner before any
    // other content on the SoA.
    $topoffset = 18;
    if ($cert->certtype === 'statement') {
        $pdf->SetFillColor(255, 247, 230);   // Light amber wash
        $pdf->SetDrawColor(217, 119, 6);     // Amber border
        $pdf->Rect(20, $topoffset, $contentw, 14, 'DF');
        $pdf->SetXY(22, $topoffset + 2);
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->SetTextColor(120, 53, 15);
        $pdf->MultiCell(
            $contentw - 4,
            4,
            get_string('lib_pdf_soanotice', 'local_rtocompliance'),
            0,
            'C'
        );
        $topoffset += 18;
    }

    // ── Header row: RTO logo top-left (if uploaded) ────────────────────────
    if ($rtologopath && file_exists($rtologopath)) {
        try {
            $pdf->Image($rtologopath, 20, $topoffset, 40, 0, '', '', '', false, 300, '', false, false, 0, 'LT');
        } catch (\Throwable $e) {
            // Bad image — non-fatal.
        }
    }

    // ── Header row: NRT logo top-right (testamur + statement only) ─────────
    // ASQA fact sheet: NRT logo appears on testamur and SoA. Record of
    // Results and Certificate of Completion do NOT carry the NRT mark
    // (NRT Logo Conditions of Use Policy — enforced here and in the
    // modern template validator). v4.4.1 replaced the placeholder SVG
    // with the official ASQA-supplied PNG artwork; v4.4.2 wires this
    // legacy fallback renderer to the same resolve_compliance_asset_path()
    // helper used by the modern template renderer so admin-uploaded
    // artwork takes precedence over the bundled pix/ fallback.
    if (in_array($cert->certtype, ['testamur', 'statement'], true)) {
        $nrtpath = \local_rtocompliance\cert_template::resolve_compliance_asset_path(
            \local_rtocompliance\cert_template::BRANDING_ITEMID_NRT_LOGO,
            'nrt_logo_file',
            'nrt_logo.png'
        );
        if ($nrtpath && file_exists($nrtpath)) {
            try {
                $pdf->Image($nrtpath, $pagew - 60, $topoffset, 40, 0, '', '', '', false, 300, '', false, false, 0, 'LT');
            } catch (\Throwable $e) {
                // Bad image — non-fatal.
            }
        }
    }

    // ── Header row: AQF logo below NRT (testamur + statement only) ──────────
    // ASQA fact sheet: AQF logo required on testamur and SoA. Previously
    // missing from this legacy fallback renderer entirely (v4.4.2 fix).
    if (in_array($cert->certtype, ['testamur', 'statement'], true)) {
        $aqfpath = \local_rtocompliance\cert_template::resolve_compliance_asset_path(
            \local_rtocompliance\cert_template::BRANDING_ITEMID_AQF_LOGO,
            'aqf_logo_file',
            'aqf_logo.jpg'
        );
        if ($aqfpath && file_exists($aqfpath)) {
            try {
                $pdf->Image($aqfpath, $pagew - 60, $topoffset + 20, 40, 0, '', '', '', false, 300, '', false, false, 0, 'LT');
            } catch (\Throwable $e) {
                // Bad image — non-fatal.
            }
        }
    }

    // ── RTO name + code centred ────────────────────────────────────────────
    $pdf->SetFont('helvetica', 'B', 22);
    $pdf->SetTextColor(0, 51, 102);
    $pdf->SetXY(20, $topoffset);
    $pdf->Cell($contentw, 12, $rtoname, 0, 1, 'C');

    if ($rtocode) {
        $pdf->SetFont('helvetica', '', 11);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->Cell($contentw, 6, get_string('lib_pdf_rtocode', 'local_rtocompliance', $rtocode), 0, 1, 'C');
    }

    $pdf->Ln(6);
    $pdf->SetDrawColor(0, 102, 153);
    $pdf->Line(20, $pdf->GetY(), $pagew - 20, $pdf->GetY());
    $pdf->Ln(8);

    // ── Cert type heading ──────────────────────────────────────────────────
    $pdf->SetFont('helvetica', 'B', 18);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Cell($contentw, 10, strtoupper($certtypename), 0, 1, 'C');
    $pdf->Ln(2);

    // ── Record of Results: ASQA-style "Name of student / qualification" labels ─
    if ($cert->certtype === 'record') {
        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Cell(45, 6, get_string('lib_pdf_namestudent', 'local_rtocompliance'), 0, 0, 'L');
        $pdf->SetFont('helvetica', '', 11);
        $pdf->Cell($contentw - 45, 6, fullname($user), 0, 1, 'L');
        if ($cert->qualificationcode || $cert->qualificationname) {
            $pdf->SetFont('helvetica', 'B', 11);
            $pdf->Cell(45, 6, get_string('lib_pdf_namequal', 'local_rtocompliance'), 0, 0, 'L');
            $pdf->SetFont('helvetica', '', 11);
            $qualline = trim(($cert->qualificationcode ?? '') . ' ' . ($cert->qualificationname ?? ''));
            $pdf->Cell($contentw - 45, 6, $qualline, 0, 1, 'L');
        }
    } else {
        // ── Intro line (testamur / statement / completion) ─────────────────
        $pdf->SetFont('helvetica', 'I', 12);
        $pdf->SetTextColor(60, 60, 60);
        if ($cert->certtype === 'statement') {
            // ASQA-COMPLIANCE-PASS-2 (v4.2.59): correct SoA wording.
            $pdf->Cell($contentw, 7, get_string('lib_pdf_statementthat', 'local_rtocompliance'), 0, 1, 'C');
        } else if ($cert->certtype === 'completion') {
            $pdf->Cell($contentw, 7, get_string('lib_pdf_awardedto', 'local_rtocompliance'), 0, 1, 'C');
        } else {
            $pdf->Cell($contentw, 7, get_string('lib_pdf_certifythat', 'local_rtocompliance'), 0, 1, 'C');
        }

        // ── Student fullname ───────────────────────────────────────────────
        $pdf->Ln(2);
        $pdf->SetFont('times', 'B', 24);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Cell($contentw, 12, fullname($user), 0, 1, 'C');
        $pdf->Ln(2);

        // ── Attainment wording (ASQA-CORRECT) ──────────────────────────────
        $pdf->SetFont('helvetica', 'I', 12);
        $pdf->SetTextColor(60, 60, 60);
        if ($cert->certtype === 'testamur') {
            $pdf->Cell($contentw, 7, get_string('lib_pdf_fulfilled', 'local_rtocompliance'), 0, 1, 'C');
        } else if ($cert->certtype === 'statement') {
            // ASQA-COMPLIANCE-PASS-2 (v4.2.59): correct SoA wording.
            $pdf->Cell($contentw, 7, get_string('lib_pdf_attained', 'local_rtocompliance'), 0, 1, 'C');
        } else if ($cert->certtype === 'completion') {
            $pdf->Cell($contentw, 7, get_string('lib_pdf_recognition', 'local_rtocompliance'), 0, 1, 'C');
        }

        // ── Qualification code + name ──────────────────────────────────────
        $pdf->Ln(3);
        if ($cert->qualificationcode && $cert->qualificationname) {
            $pdf->SetFont('helvetica', 'B', 14);
            $pdf->SetTextColor(0, 51, 102);
            $pdf->Cell($contentw, 8, $cert->qualificationcode . ' ' . $cert->qualificationname, 0, 1, 'C');
        } else if ($cert->certtype === 'completion') {
            $coursetitle = !empty($cert->coursetitle) ? $cert->coursetitle
                         : (!empty($cert->qualificationname) ? $cert->qualificationname : get_string('lib_pdf_courseactivity', 'local_rtocompliance'));
            $pdf->SetFont('helvetica', 'B', 14);
            $pdf->SetTextColor(0, 51, 102);
            $pdf->Cell($contentw, 8, $coursetitle, 0, 1, 'C');
        }
    }

    // ── Units list (statement / record) ────────────────────────────────────
    if (!empty($cert->units) && ($cert->certtype === 'statement' || $cert->certtype === 'record')) {
        $units = json_decode($cert->units, true) ?: [];
        if (!empty($units)) {
            $pdf->Ln(6);
            $pdf->SetFont('helvetica', 'B', 11);
            $pdf->SetTextColor(0, 0, 0);
            $label = ($cert->certtype === 'record')
                ? get_string('lib_pdf_unitsenrolled', 'local_rtocompliance')
                : get_string('lib_pdf_unitscompetency', 'local_rtocompliance');
            $pdf->Cell($contentw, 6, $label, 0, 1, 'L');
            $pdf->SetFont('helvetica', '', 10);
            foreach ($units as $unit) {
                $unitcode = $unit['code'] ?? '';
                $unitname = $unit['name'] ?? '';
                // SOA-DUPCODE-UNIT-FIX (v5.9.264): strip code prefix from name if already present.
                if ($unitcode !== '' && $unitname !== '' && strpos($unitname, $unitcode) === 0) {
                    $unitname = ltrim(substr($unitname, strlen($unitcode)), " \t-\xe2\x80\x94\xe2\x80\x93");
                }
                $pdf->Cell($contentw, 6, $unitcode . '  ' . $unitname, 0, 1, 'L');
            }
        }
    }

    // ── ASQA-COMPLIANCE-PASS-2 (v4.2.59) — optional descriptors ────────────
    // Industry descriptor / occupational stream (testamur).
    if ($cert->certtype === 'testamur' && ($industrydescriptor || $occupationalstream)) {
        $pdf->Ln(4);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->SetTextColor(80, 80, 80);
        if ($industrydescriptor) {
            $pdf->Cell($contentw, 5, $industrydescriptor, 0, 1, 'C');
        }
        if ($occupationalstream) {
            $pdf->Cell($contentw, 5, '(' . $occupationalstream . ')', 0, 1, 'C');
        }
    }
    // Skill set statement (SoA).
    if ($cert->certtype === 'statement' && $skillsetstmt) {
        $pdf->Ln(3);
        $pdf->SetFont('helvetica', 'I', 10);
        $pdf->SetTextColor(80, 80, 80);
        $pdf->MultiCell($contentw, 5, $skillsetstmt, 0, 'C');
    }
    // ASQA-COMPLIANCE-PASS-3 (v4.2.60) — completion-of-course statement (SoA).
    // Per ASQA Sample Forms fact sheet (page 4) — optional descriptor when
    // the statement of attainment relates to units that completed a course.
    if ($cert->certtype === 'statement' && $completionstmt) {
        $pdf->Ln(2);
        $pdf->SetFont('helvetica', 'I', 10);
        $pdf->SetTextColor(80, 80, 80);
        $pdf->MultiCell($contentw, 5, $completionstmt, 0, 'C');
    }
    // Apprenticeship + language (testamur + statement).
    if (in_array($cert->certtype, ['testamur', 'statement'], true)) {
        if ($apprenticeshipstmt) {
            $pdf->Ln(2);
            $pdf->SetFont('helvetica', 'I', 9);
            $pdf->SetTextColor(100, 100, 100);
            $pdf->MultiCell($contentw, 4, $apprenticeshipstmt, 0, 'C');
        }
        if ($languagestmt) {
            $pdf->Ln(1);
            $pdf->SetFont('helvetica', 'I', 9);
            $pdf->SetTextColor(100, 100, 100);
            $pdf->MultiCell($contentw, 4, $languagestmt, 0, 'C');
        }
    }

    // ── AQF statement (testamur + statement) — ASQA mandate ────────────────
    if ($cert->certtype === 'testamur' || $cert->certtype === 'statement') {
        $pdf->Ln(8);
        $pdf->SetFont('helvetica', 'I', 10);
        $pdf->SetTextColor(80, 80, 80);
        $pdf->MultiCell($contentw, 5, $aqfstmt, 0, 'C');
    }

    // ── Signatory block (bottom-left) — ASQA mandate ───────────────────────
    $bottomy = $pageh - 30;

    // ── Organisation seal / corporate identifier — ASQA mandate (v4.4.2) ────
    // Required on testamur and SoA per ASQA Practice Guide (Issue of VET
    // qualifications and VET statements of attainment, items 1(e) and 2(e)).
    // Previously missing from this legacy fallback renderer. No bundled
    // fallback — RTO must upload their own via Site admin → Plugins →
    // Local plugins → AI RTO Compliance → Settings → Compliance logos.
    if (in_array($cert->certtype, ['testamur', 'statement'], true)) {
        $sealpath = \local_rtocompliance\cert_template::resolve_compliance_asset_path(
            \local_rtocompliance\cert_template::BRANDING_ITEMID_ORG_SEAL,
            'organisation_seal_file',
            ''
        );
        if ($sealpath && file_exists($sealpath)) {
            try {
                $sealx = ($pagew / 2) - 15;
                $pdf->Image($sealpath, $sealx, $bottomy - 16, 30, 0, '', '', '', false, 300, '', false, false, 0, 'LT');
            } catch (\Throwable $e) {
                // Bad image — non-fatal.
            }
        }
    }

    // ASQA-COMPLIANCE-PASS-2 (v4.2.59) — paint uploaded signature image
    // above the signatory line if available.
    if ($sigpath && file_exists($sigpath)) {
        try {
            $pdf->Image($sigpath, 20, $bottomy - 16, 50, 14, '', '', '', false, 300, '', false, false, 0, 'LB');
        } catch (\Throwable $e) {
            // Bad image — non-fatal.
        }
    }

    $pdf->SetDrawColor(80, 80, 80);
    $pdf->Line(20, $bottomy, 90, $bottomy);
    $pdf->SetXY(20, $bottomy + 1);
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Cell(70, 5, $signatoryname ?: get_string('lib_pdf_signatory', 'local_rtocompliance'), 0, 1, 'L');
    $pdf->SetX(20);
    $pdf->SetFont('helvetica', '', 9);
    $pdf->SetTextColor(100, 100, 100);
    $pdf->Cell(70, 5, $signatorytitle ?: get_string('lib_pdf_authorisedby', 'local_rtocompliance', $rtoname), 0, 1, 'L');

    // ── Authenticity measure + cert metadata (bottom-right) — ASQA mandate ─
    $rightx = $pagew - 90;
    $pdf->SetXY($rightx, $bottomy + 1);
    $pdf->SetFont('helvetica', '', 9);
    $pdf->SetTextColor(60, 60, 60);
    $pdf->Cell(70, 5, get_string('lib_pdf_certnumber', 'local_rtocompliance', $cert->certnumber), 0, 1, 'R');
    $pdf->SetX($rightx);
    $pdf->Cell(70, 5, get_string('lib_pdf_issuedate', 'local_rtocompliance', userdate($cert->issuedate, '%d %B %Y')), 0, 1, 'R');
    if ($verifyurl) {
        $pdf->SetX($rightx);
        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor(120, 120, 120);
        $pdf->Cell(70, 5, get_string('lib_pdf_verifyat', 'local_rtocompliance', $verifyurl), 0, 1, 'R');
    }

    return $pdf->Output('cert.pdf', 'S');
}

/**
 * AUTO-CREATE (v5.9.437): pull an AVETMISS code + human name out of a category name.
 *
 * RTO category names carry the code at either end, e.g. "ABC12345 — a Diploma
 * qualification" or the reverse "a Diploma qualification — ABC12345", and unit categories
 * like "ABC12345 — Load and unload goods". Returns the first code token found plus the
 * remaining text as the name (separators trimmed). Empty code = no AVETMISS token present.
 *
 * @param  string $text Category name.
 * @return array ['code' => CODE|'', 'name' => remainder|'']
 */
function local_rtocompliance_extract_code_from_text(string $text): array {
    $text = trim($text);
    if ($text === '') {
        return ['code' => '', 'name' => ''];
    }
    if (!preg_match('/\b([A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2})\b/i', $text, $m, PREG_OFFSET_CAPTURE)) {
        return ['code' => '', 'name' => ''];
    }
    $code   = strtoupper($m[1][0]);
    $offset = (int)$m[1][1];
    $name   = substr($text, 0, $offset) . substr($text, $offset + strlen($m[1][0]));
    // EMPTY-BRACKET-FIX (v5.9.448): when the code sat INSIDE brackets — e.g.
    // "a Diploma qualification (ABC12345)" — removing the code leaves an empty
    // "()" (or "[]"/"{}") that then printed as "a Diploma qualification ()".
    // Strip any now-empty bracket pair, then collapse the doubled whitespace it
    // leaves behind, before the end-separator trim.
    $name = preg_replace('/[\(\[\{]\s*[\)\]\}]/u', ' ', (string)$name);
    $name = preg_replace('/\s{2,}/u', ' ', (string)$name);
    // Trim leftover separators / whitespace from both ends (– — - : | • and spaces).
    $name = preg_replace('/^[\s\x{2013}\x{2014}\-:|•]+|[\s\x{2013}\x{2014}\-:|•]+$/u', '', (string)$name);
    return ['code' => $code, 'name' => trim((string)$name)];
}

/**
 * AUTO-CREATE (v5.9.437): READ-ONLY scan of the Moodle category tree for qualifications
 * that could be built in the Qualification Builder.
 *
 * Structure assumed (the standard RTO layout this plugin already relies on):
 *   Parent category   → qualification (name carries the qual CODE + TITLE, either order)
 *     └ Leaf category → unit          (name carries the unit CODE + NAME)
 *          └ course(s) → the Moodle delivery course(s) for that unit
 *
 * A "unit category" is the BOTTOM-MOST coded category (a coded category with no coded
 * descendant); its nearest coded ancestor is its qualification. This handles both a
 * 2-level tree (qual → unit) and a 3-level tree (qual → stream → unit). Delivery courses
 * are gathered from each unit category's subtree.
 *
 * Writes NOTHING. Returns one entry per candidate qualification with its units, detected
 * courses and whether a Qual Builder product already exists for that code.
 *
 * @return array List of ['qualcode','qualname','categoryid','catname','exists',
 *               'unitcount','linkedcount','units'=>[['unitcode','unitname','courseids'[],'coursenames'[]]]]
 */
function local_rtocompliance_scan_categories_for_quals(): array {
    global $DB;

    $cats = $DB->get_records(
        'course_categories',
        null,
        'depth ASC, sortorder ASC',
        'id, name, parent, depth'
    );
    if (empty($cats)) {
        return [];
    }

    $parentofvalue   = [];
    $childrenof = [];
    $codeinfo   = [];   // catid => ['code','name']
    $catname    = [];
    foreach ($cats as $cat) {
        $cid = (int)$cat->id;
        $parentofvalue[$cid] = (int)$cat->parent;
        $childrenof[(int)$cat->parent][] = $cid;
        $codeinfo[$cid] = local_rtocompliance_extract_code_from_text((string)$cat->name);
        $catname[$cid]  = (string)$cat->name;
    }

    // Does this category have any descendant category that itself carries a code?
    $hascodeddescendant = function (int $catid) use (&$hascodeddescendant, $childrenof, $codeinfo): bool {
        foreach ($childrenof[$catid] ?? [] as $ch) {
            if (!empty($codeinfo[$ch]['code']) || $hascodeddescendant($ch)) {
                return true;
            }
        }
        return false;
    };

    // Nearest ancestor category carrying a code = the qualification of a unit category.
    $nearestcodedancestor = function (int $catid) use ($parentofvalue, $codeinfo): int {
        $p = $parentofvalue[$catid] ?? 0;
        $hops = 0;
        while ($p > 0 && $hops < 20) {
            if (!empty($codeinfo[$p]['code'])) {
                return $p;
            }
            $p = $parentofvalue[$p] ?? 0;
            $hops++;
        }
        return 0;
    };

    $quals = []; // qualcatid => ['qualcode','qualname','categoryid','catname','units'=>[ucode=>['unitname','courses'=>[cid=>name]]]]
    foreach ($cats as $cat) {
        $cid = (int)$cat->id;
        if (empty($codeinfo[$cid]['code'])) {
            continue;                     // Not a coded category
        }
        if ($hascodeddescendant($cid)) {
            continue;                     // A container (qualification / grouping), not a unit
        }
        // $cid is the bottom-most coded category = a UNIT.
        $qualcatid = $nearestcodedancestor($cid);
        if ($qualcatid <= 0) {
            continue;                     // No parent qualification category — cannot place it
        }
        if (!isset($quals[$qualcatid])) {
            $qn = $codeinfo[$qualcatid]['name'] !== '' ? $codeinfo[$qualcatid]['name'] : $codeinfo[$qualcatid]['code'];
            $quals[$qualcatid] = [
                'qualcode'   => $codeinfo[$qualcatid]['code'],
                'qualname'   => $qn,
                'categoryid' => $qualcatid,
                'catname'    => $catname[$qualcatid],
                'units'      => [],
            ];
        }
        $ucode = $codeinfo[$cid]['code'];
        $uname = $codeinfo[$cid]['name'] !== '' ? $codeinfo[$cid]['name'] : $ucode;
        if (!isset($quals[$qualcatid]['units'][$ucode])) {
            $quals[$qualcatid]['units'][$ucode] = ['unitname' => $uname, 'courses' => []];
        }
        // Gather delivery courses in this unit category's subtree (cohort/semester copies included).
        $subids = local_rtocompliance_get_category_subtree_ids($cid);
        if (!empty($subids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($subids, SQL_PARAMS_NAMED, 'ac');
            $courses = $DB->get_records_sql(
                "SELECT id, fullname, shortname FROM {course} WHERE id > 1 AND category $insql ORDER BY id DESC",
                $inparams
            );
            foreach ($courses as $co) {
                $quals[$qualcatid]['units'][$ucode]['courses'][(int)$co->id] =
                    ($co->fullname !== '' ? $co->fullname : $co->shortname);
            }
        }
    }

    $out = [];
    foreach ($quals as $q) {
        if (empty($q['units'])) {
            continue;
        }
        $exists = $DB->record_exists_select(
            'local_rtocompliance_qualbuilder',
            'UPPER(qualificationcode) = ?',
            [strtoupper($q['qualcode'])]
        );
        $unitlist = [];
        $linked   = 0;
        foreach ($q['units'] as $ucode => $u) {
            $courseids = array_keys($u['courses']);
            if (!empty($courseids)) {
                $linked++;
            }
            $unitlist[] = [
                'unitcode'    => $ucode,
                'unitname'    => $u['unitname'],
                'courseids'   => array_values(array_map('intval', $courseids)),
                'coursenames' => array_values($u['courses']),
            ];
        }
        usort(
            $unitlist,
            function ($a, $b) {
                return strcmp($a['unitcode'], $b['unitcode']);
            }
        );
        $out[] = [
            'qualcode'    => $q['qualcode'],
            'qualname'    => $q['qualname'],
            'categoryid'  => (int)$q['categoryid'],
            'catname'     => $q['catname'],
            'exists'      => (bool)$exists,
            'unitcount'   => count($unitlist),
            'linkedcount' => $linked,
            'units'       => $unitlist,
        ];
    }
    usort(
        $out,
        function ($a, $b) {
            return strcmp($a['qualcode'], $b['qualcode']);
        }
    );
    return $out;
}

/**
 * AUTO-CREATE (v5.9.438): READ-ONLY scan of the existing Moodle Course Map for
 * qualifications that could be built in the Qualification Builder.
 *
 * The Course Map already holds one row per Moodle course → (qualcode, unitcode), so this
 * groups those rows by qualification code, collects each qual's units and their delivery
 * courses, and (best-effort) reads the qualification's human name from its Moodle root
 * category. Unit names default to the unit code (the map stores no names) and can be
 * enriched from training.gov.au at create time. This is the source to use when your Course
 * Map is already seeded/confirmed — it reuses that data rather than re-walking categories.
 *
 * Writes NOTHING. Returns the same structure as local_rtocompliance_scan_categories_for_quals().
 *
 * @return array
 */
function local_rtocompliance_scan_coursemap_for_quals(): array {
    global $DB;

    if (!$DB->get_manager()->table_exists('local_rtocompliance_course_map')) {
        return [];
    }
    $rows = $DB->get_records_sql(
        "SELECT cm.id, cm.courseid, cm.qualcode, cm.unitcode, c.fullname, c.shortname
           FROM {local_rtocompliance_course_map} cm
           LEFT JOIN {course} c ON c.id = cm.courseid
          WHERE cm.qualcode IS NOT NULL AND cm.qualcode <> ''
            AND cm.unitcode IS NOT NULL AND cm.unitcode <> ''
          ORDER BY cm.qualcode ASC, cm.unitcode ASC, cm.courseid ASC"
    );
    if (empty($rows)) {
        return [];
    }

    $quals = []; // qualcode => ['units' => [unitcode => ['courses' => [cid => name]]]]
    foreach ($rows as $r) {
        $qc = strtoupper(trim((string)$r->qualcode));
        $uc = strtoupper(trim((string)$r->unitcode));
        if ($qc === '' || $uc === '') {
            continue;
        }
        if (!isset($quals[$qc])) {
            $quals[$qc] = ['units' => []];
        }
        if (!isset($quals[$qc]['units'][$uc])) {
            $quals[$qc]['units'][$uc] = ['courses' => []];
        }
        if (!empty($r->courseid)) {
            $quals[$qc]['units'][$uc]['courses'][(int)$r->courseid] =
                ($r->fullname !== null && $r->fullname !== '') ? $r->fullname : (string)($r->shortname ?? '');
        }
    }

    // Resolve human names from the category tree (the SAME source the category-tree scanner
    // uses): every category whose name carries a code contributes CODE -> name, covering both
    // qualification categories ("ABC12345 — Diploma of …") and unit leaf categories
    // ("ABC12345 — Load and unload goods"). Unit/qual titles are national, so one map is safe.
    // Prefer the longest name found for a code. This is why the Course Map source still gets
    // real names even though the map table itself stores only codes.
    $namemap = [];
    foreach ($DB->get_records('course_categories', null, '', 'id, name') as $cat) {
        $ext = local_rtocompliance_extract_code_from_text((string)$cat->name);
        if ($ext['code'] !== '' && $ext['name'] !== '') {
            $code = $ext['code'];
            if (!isset($namemap[$code]) || strlen($ext['name']) > strlen($namemap[$code])) {
                $namemap[$code] = $ext['name'];
            }
        }
    }

    $out = [];
    foreach ($quals as $qc => $q) {
        // Qualification name resolved from the category-name map (falls back to the code).
        $qname   = $namemap[$qc] ?? $qc;
        $catname = '';
        $rootcat = local_rtocompliance_get_qual_root_category_id($qc);
        if ($rootcat > 0) {
            $catname = (string)($DB->get_field('course_categories', 'name', ['id' => $rootcat]) ?: '');
        }
        $exists = $DB->record_exists_select(
            'local_rtocompliance_qualbuilder',
            'UPPER(qualificationcode) = ?',
            [strtoupper($qc)]
        );

        $unitlist = [];
        $linked   = 0;
        foreach ($q['units'] as $uc => $u) {
            $courseids = array_keys($u['courses']);
            if (!empty($courseids)) {
                $linked++;
            }
            $unitlist[] = [
                'unitcode'    => $uc,
                'unitname'    => $namemap[$uc] ?? $uc, // Resolved from the unit's category name.
                'courseids'   => array_values(array_map('intval', $courseids)),
                'coursenames' => array_values($u['courses']),
            ];
        }
        usort(
            $unitlist,
            function ($a, $b) {
                return strcmp($a['unitcode'], $b['unitcode']);
            }
        );
        $out[] = [
            'qualcode'    => $qc,
            'qualname'    => $qname,
            'categoryid'  => (int)$rootcat,
            'catname'     => $catname,
            'exists'      => (bool)$exists,
            'unitcount'   => count($unitlist),
            'linkedcount' => $linked,
            'units'       => $unitlist,
        ];
    }
    usort(
        $out,
        function ($a, $b) {
            return strcmp($a['qualcode'], $b['qualcode']);
        }
    );
    return $out;
}

/**
 * AUTO-CREATE (v5.9.437): create Qualification Builder products from a scan (category tree
 * or Course Map), for the selected qual codes only.
 *
 * Writes ONLY to the plugin's own tables: local_rtocompliance_qualbuilder,
 * local_rtocompliance_qualunits and (for cohort/semester copies) local_rtocompliance_qualunit_courses.
 * It never creates or changes Moodle categories, courses, accounts or enrolments, and never
 * writes course_categories.idnumber. Products are created as DRAFT (validationpassed = 0).
 *
 * Names come from the category tree; when $usetga is true a best-effort training.gov.au
 * lookup enriches the qualification name, packaging counts, AQF level and per-unit names /
 * core-elective type. TGA failures never block creation (fall back to category names).
 *
 * Duplicate codes are skipped (never creates a second product for an existing qual code).
 *
 * @param string[] $codes  Qualification codes to create (case-insensitive).
 * @param bool     $usetga Attempt TGA enrichment.
 * @param string $source
 * @return array ['created'=>[...], 'skipped'=>[...], 'errors'=>[...]]
 */
function local_rtocompliance_autocreate_quals_from_scan(array $codes, bool $usetga = false, string $source = 'categories'): array {
    global $DB, $USER;

    $wanted = [];
    foreach ($codes as $c) {
        $c = strtoupper(trim((string)$c));
        if ($c !== '') {
            $wanted[$c] = true;
        }
    }
    $result = ['created' => [], 'skipped' => [], 'errors' => []];
    if (empty($wanted)) {
        return $result;
    }

    $scan = ($source === 'coursemap')
        ? local_rtocompliance_scan_coursemap_for_quals()
        : local_rtocompliance_scan_categories_for_quals();
    $now  = time();
    $userid = isset($USER->id) ? (int)$USER->id : 0;
    $variantstableexists = $DB->get_manager()->table_exists('local_rtocompliance_qualunit_courses');

    foreach ($scan as $cand) {
        $qc = strtoupper($cand['qualcode']);
        if (!isset($wanted[$qc])) {
            continue;
        }
        if (
            !empty($cand['exists']) || $DB->record_exists_select(
                'local_rtocompliance_qualbuilder',
                'UPPER(qualificationcode) = ?',
                [$qc]
            )
        ) {
            $result['skipped'][] = ['qualcode' => $qc, 'reason' => get_string('lib_autocreate_exists', 'local_rtocompliance')];
            continue;
        }

        // ── Optional best-effort TGA enrichment (never blocks). ──────────────────
        $tganame = '';
        $tgaunits = [];
        $tgatotal = 0;
        $tgacore = 0;
        $tgaelective = 0;
        $tgaaqf = null;
        if ($usetga) {
            try {
                $t = \local_rtocompliance\external::tga_get_builder_data($qc, (int)$cand['categoryid']);
                if (!empty($t['success'])) {
                    $tgatotal    = (int)($t['totalunits'] ?? 0);
                    $tgacore     = (int)($t['corerequired'] ?? 0);
                    $tgaelective = (int)($t['electiverequired'] ?? 0);
                    $qblob = json_decode($t['qualification'] ?? '{}', true);
                    if (is_array($qblob)) {
                        $tganame = trim((string)($qblob['title'] ?? ($qblob['name'] ?? '')));
                        $aqfraw  = $qblob['aqfLevel'] ?? ($qblob['level'] ?? null);
                        if (is_numeric($aqfraw)) {
                            $tgaaqf = (int)$aqfraw;
                        }
                    }
                    foreach ($t['units'] ?? [] as $tu) {
                        $tcode = strtoupper(trim((string)($tu['unitcode'] ?? '')));
                        if ($tcode !== '') {
                            $tgaunits[$tcode] = [
                                'name'          => trim((string)($tu['unitname'] ?? '')),
                                'iscore'        => !empty($tu['iscore']),
                                'nominalhours'  => (int)($tu['nominalhours'] ?? 0),
                                'electivegroup' => (string)($tu['electivegroup'] ?? ''),
                            ];
                        }
                    }
                }
            } catch (\Throwable $ex) {
                $result['errors'][] = ['qualcode' => $qc, 'reason' => get_string('lib_autocreate_tgaskipped', 'local_rtocompliance', $ex->getMessage())];
            }
        }

        // ── Insert product + units (plugin tables only). Manual cleanup on failure. ──
        $qbid = 0;
        try {
            $unitcount = count($cand['units']);
            $prod = new \stdClass();
            $prod->producttype       = 'qualification';
            $prod->qualificationcode = $qc;
            $prod->qualificationname = $tganame !== '' ? $tganame
                                        : ($cand['qualname'] !== '' ? $cand['qualname'] : $qc);
            $prod->streamname        = null;
            $prod->aqflevel          = $tgaaqf;
            $prod->categoryid        = (int)$cand['categoryid'] ?: null;
            $prod->totalunits        = $tgatotal > 0 ? $tgatotal : $unitcount;
            $prod->coreunitcount     = $tgacore;
            $prod->electivecount     = $tgaelective;
            $prod->packagingrules    = null;
            $prod->electiverules     = null;
            $prod->nominalhours      = null;
            $prod->status            = 'draft';
            $prod->validationpassed  = 0;
            $prod->timecreated       = $now;
            $prod->timemodified      = $now;
            $prod->createdby         = $userid;
            $qbid = (int)$DB->insert_record('local_rtocompliance_qualbuilder', $prod);

            $seq = 0;
            foreach ($cand['units'] as $u) {
                $ucode = strtoupper($u['unitcode']);
                $enr   = $tgaunits[$ucode] ?? null;
                $uname = ($enr && $enr['name'] !== '') ? $enr['name']
                        : ($u['unitname'] !== '' ? $u['unitname'] : $ucode);
                $courseids = array_values(array_unique(array_map('intval', $u['courseids'])));
                $primary   = !empty($courseids) ? $courseids[0] : null;

                $urec = new \stdClass();
                $urec->qualbuilderid = $qbid;
                $urec->unitcode      = $ucode;
                $urec->unitname      = $uname;
                $urec->unittype      = ($enr && $enr['iscore']) ? 'core' : 'elective';
                $urec->electivegroup = ($enr && $enr['electivegroup'] !== '') ? $enr['electivegroup'] : null;
                $urec->courseid      = $primary;
                $urec->nominalhours  = ($enr && $enr['nominalhours'] > 0) ? $enr['nominalhours'] : null;
                $urec->creditpoints  = 0;
                $urec->sequenceorder = $seq++;
                $urec->selected      = 1;
                $urec->status        = 'active';
                $urec->timecreated   = $now;
                $urec->timemodified  = $now;
                $uid = (int)$DB->insert_record('local_rtocompliance_qualunits', $urec);

                if ($variantstableexists && count($courseids) > 1) {
                    foreach (array_slice($courseids, 1) as $vc) {
                        if ((int)$vc <= 0) {
                            continue;
                        }
                        try {
                            $DB->insert_record(
                                'local_rtocompliance_qualunit_courses',
                                (object)[
                                    'qualunitid'     => $uid,
                                    'courseid'       => (int)$vc,
                                    'semester_label' => null,
                                    'is_archive'     => 1,
                                    'timecreated'    => $now,
                                ]
                            );
                        } catch (\dml_exception $ignore) {
                            true; // Unique (qualunitid,courseid) already present — ignore.
                        }
                    }
                }
            }

            $result['created'][] = [
                'qualcode'  => $qc,
                'qualname'  => $prod->qualificationname,
                'qbid'      => $qbid,
                'unitcount' => $unitcount,
                'tga'       => ($tganame !== '' || !empty($tgaunits)),
            ];
        } catch (\Throwable $ex) {
            // Best-effort cleanup so no half-built product is left behind.
            if ($qbid > 0) {
                try {
                    $uids = $DB->get_fieldset_select(
                        'local_rtocompliance_qualunits',
                        'id',
                        'qualbuilderid = ?',
                        [$qbid]
                    );
                    if ($variantstableexists && !empty($uids)) {
                        [$insql, $inparams] = $DB->get_in_or_equal($uids);
                        $DB->delete_records_select(
                            'local_rtocompliance_qualunit_courses',
                            "qualunitid $insql",
                            $inparams
                        );
                    }
                    $DB->delete_records('local_rtocompliance_qualunits', ['qualbuilderid' => $qbid]);
                    $DB->delete_records('local_rtocompliance_qualbuilder', ['id' => $qbid]);
                } catch (\Throwable $ignore) {
                    true;
                }
            }
            $result['errors'][] = ['qualcode' => $qc, 'reason' => $ex->getMessage()];
        }
    }

    return $result;
}

/**
 * RECOVER (v5.9.442): normalise a name for comparison (lowercase, alphanumerics + single
 * spaces). Used to match an archived course's unit title to a current Qual Builder unit.
 *
 * @param  string $s
 * @return string
 */
function local_rtocompliance_norm_name(string $s): string {
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
    return trim((string)preg_replace('/\s+/', ' ', $s));
}

/**
 * RECOVER (v5.9.442): READ-ONLY scan of the completions the sync could not map, proposing
 * how each unrecognised unit code maps to a CURRENT unit that actually exists in a Qual
 * Builder product. Two safe tiers:
 *   - 'version' — the code minus its trailing version letter(s) IS a current unit
 *                 (e.g. ABC12345 → ABC12345). High confidence.
 *   - 'name'    — on a SINGLE-unit course only, a current unit's full name appears in the
 *                 course name (e.g. "Comply with biosecurity border clearance" → ABC12345).
 *                 Name matching is skipped on multi-unit courses (ambiguous which code owns
 *                 which title), so it never guesses across a combined course title.
 * Anything with no current-unit match is returned as 'unresolved' (these belong to a
 * superseded qualification that isn't built — never force-mapped).
 *
 * Writes NOTHING.
 *
 * @return array ['proposals' => [OLDCODE => [...]], 'unresolved' => [OLDCODE => [...]]]
 */
function local_rtocompliance_recover_scan(): array {
    global $DB;

    // Current known units: CODE => [unitname, qualcode, qualname]; plus normalised name → code.
    $index   = [];
    $namemap = [];
    $rows = $DB->get_records_sql(
        "SELECT DISTINCT UPPER(qu.unitcode) AS uc, qu.unitname,
                UPPER(qb.qualificationcode) AS qc, qb.qualificationname AS qn
           FROM {local_rtocompliance_qualunits} qu
           JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
          WHERE qu.selected = 1 AND qb.status <> 'superseded'
            AND qu.unitcode IS NOT NULL AND qu.unitcode <> ''"
    );
    foreach ($rows as $r) {
        $uc = $r->uc;
        if (!isset($index[$uc])) {
            $index[$uc] = ['unitname' => (string)$r->unitname, 'qualcode' => $r->qc, 'qualname' => (string)$r->qn];
        }
        $nn = local_rtocompliance_norm_name((string)$r->unitname);
        if (strlen($nn) >= 14 && !isset($namemap[$nn])) {
            $namemap[$nn] = $uc; // unit-name → current code (long names only, to avoid false hits).
        }
    }

    $unmapped = \local_rtocompliance\completion_reconciler::unmapped_completions();
    $pat = '/\b([A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2})\b/';

    $proposals  = [];
    $unresolved = [];
    foreach ($unmapped as $u) {
        $text = strtoupper((string)$u->fullname . ' ' . (string)$u->shortname);
        if (!preg_match_all($pat, $text, $m)) {
            continue;
        }
        $codes    = array_values(array_unique($m[1]));
        $singleunit = (count($codes) === 1);
        $normtext = local_rtocompliance_norm_name((string)$u->fullname);
        $compl    = (int)$u->completions;

        foreach ($codes as $code) {
            if (isset($index[$code])) {
                continue; // Already a current unit — not this tool's problem.
            }
            $target = '';
            $conf   = '';
            $base   = preg_replace('/[A-Z]+$/', '', $code);
            if ($base !== $code && isset($index[$base])) {
                $target = $base;
                $conf   = 'version';
            } else if ($singleunit) {
                foreach ($namemap as $nn => $ucode) {
                    if (strpos($normtext, $nn) !== false) {
                        $target = $ucode;
                        $conf   = 'name';
                        break;
                    }
                }
            }
            if ($target !== '') {
                if (!isset($proposals[$code])) {
                    $proposals[$code] = [
                        'current'     => $target,
                        'conf'        => $conf,
                        'unitname'    => $index[$target]['unitname'],
                        'qualcode'    => $index[$target]['qualcode'],
                        'completions' => 0,
                        'examples'    => [],
                    ];
                }
                $proposals[$code]['completions'] += $compl;
                if (count($proposals[$code]['examples']) < 2) {
                    $proposals[$code]['examples'][] = (string)$u->fullname;
                }
            } else {
                if (!isset($unresolved[$code])) {
                    $unresolved[$code] = ['completions' => 0, 'examples' => []];
                }
                $unresolved[$code]['completions'] += $compl;
                if (count($unresolved[$code]['examples']) < 2) {
                    $unresolved[$code]['examples'][] = (string)$u->fullname;
                }
            }
        }
    }

    uasort(
        $proposals,
        function ($a, $b) {
            return $b['completions'] <=> $a['completions'];
        }
    );
    uasort(
        $unresolved,
        function ($a, $b) {
            return $b['completions'] <=> $a['completions'];
        }
    );
    return ['proposals' => $proposals, 'unresolved' => $unresolved];
}

/**
 * RECOVER (v5.9.442): merge confirmed OLD => CURRENT lines into the plugin's
 * 'supersededunitmap' setting (the same map the completion reconciler already reads to
 * translate a superseded unit code to its current equivalent). Existing lines are kept;
 * a code already mapped is left untouched. Writes ONLY plugin config — no table writes,
 * no Moodle-core writes. After this runs, a fresh Sync credits the affected completions.
 *
 * @param  array $mappings  [oldcode => currentcode]
 * @return array ['added' => string[]]
 */
function local_rtocompliance_recover_apply(array $mappings): array {
    $existing = (string)get_config('local_rtocompliance', 'supersededunitmap');

    // Collect old codes already present so we never duplicate a mapping.
    $have = [];
    foreach (preg_split('/\r\n|\r|\n/', $existing) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $parts = preg_split('/\s*(?:=>|->|=)\s*/', $line, 2);
        if (count($parts) === 2) {
            foreach (preg_split('/[\s,|]+/', strtoupper(trim($parts[0]))) as $o) {
                if ($o !== '') {
                    $have[$o] = true;
                }
            }
        }
    }

    $added = [];
    $out   = rtrim($existing);
    foreach ($mappings as $old => $cur) {
        $old = strtoupper(trim((string)$old));
        $cur = strtoupper(trim((string)$cur));
        if ($old === '' || $cur === '' || $old === $cur || isset($have[$old])) {
            continue;
        }
        $out .= ($out === '' ? '' : "\n") . $old . ' => ' . $cur;
        $added[]     = $old . ' => ' . $cur;
        $have[$old]  = true;
    }
    if (!empty($added)) {
        set_config('supersededunitmap', $out, 'local_rtocompliance');
    }
    return ['added' => $added];
}

/**
 * SEMESTER INTAKES (v5.9.444): READ-ONLY scan of the Moodle category tree for per-semester
 * intake candidates. Every category that directly contains unit-code-named courses is one
 * candidate intake (e.g. "Archive - 23 XYZ S1"): the category name is the semester label, the
 * unit codes parsed from its course names are its units, and those courses are the deliveries.
 * The qualification CODE is not in these category names, so it is AUTO-SUGGESTED by matching the
 * intake's unit set against existing Qual Builder products (best overlap; falls back to a
 * version-letter-stripped match); the admin confirms/sets it per row.
 *
 * Writes NOTHING.
 *
 * @return array List of ['categoryid','semester','suggestqual','unitcount','coursecount','units'=>[['unitcode','unitname','courseids'[]]]]
 */
function local_rtocompliance_scan_semester_intakes(): array {
    global $DB;
    $pat = '/\b([A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2})\b/';

    // Existing units → their qualification(s) + a good unit name, and each qualification's title.
    $unitqual = [];
    $unitnamebycode = [];
    $qualnamebycode = [];
    $rows = $DB->get_records_sql(
        "SELECT DISTINCT UPPER(qu.unitcode) AS uc, qu.unitname, UPPER(qb.qualificationcode) AS qc, qb.qualificationname AS qn
           FROM {local_rtocompliance_qualunits} qu
           JOIN {local_rtocompliance_qualbuilder} qb ON qb.id = qu.qualbuilderid
          WHERE qu.selected = 1 AND qb.status <> 'superseded'
            AND qu.unitcode IS NOT NULL AND qu.unitcode <> ''"
    );
    foreach ($rows as $r) {
        $unitqual[$r->uc][$r->qc] = true;
        if (empty($unitnamebycode[$r->uc]) && trim((string)$r->unitname) !== '') {
            $unitnamebycode[$r->uc] = trim((string)$r->unitname);
        }
        if (empty($qualnamebycode[$r->qc]) && trim((string)$r->qn) !== '') {
            $qualnamebycode[$r->qc] = trim((string)$r->qn);
        }
    }

    // Category names + ID numbers + parent map + a code→name map for qualification/unit titles.
    $catnames = [];
    $catidnum = [];
    $parentof = [];
    $namemap  = [];
    foreach ($DB->get_records('course_categories', null, '', 'id, name, idnumber, parent') as $cat) {
        $catnames[(int)$cat->id] = (string)$cat->name;
        $catidnum[(int)$cat->id] = trim((string)$cat->idnumber);
        $parentof[(int)$cat->id] = (int)$cat->parent;
        $ext = local_rtocompliance_extract_code_from_text((string)$cat->name);
        if ($ext['code'] !== '' && $ext['name'] !== '') {
            if (!isset($namemap[$ext['code']]) || strlen($ext['name']) > strlen($namemap[$ext['code']])) {
                $namemap[$ext['code']] = $ext['name'];
            }
        }
    }
    // A qualification code may live in a category's Moodle ID NUMBER (the canonical field) as
    // well as in its name. Read the ID number when it is, on its own, a qualification code
    // (e.g. ABC12345). This is fully generic — it works for any RTO, including sites that record
    // the national code only in the ID number and not in the category title. No code is hardcoded.
    $codefromidnumber = function (int $catid) use ($catidnum, $namemap) {
        $idn = isset($catidnum[$catid]) ? strtoupper($catidnum[$catid]) : '';
        if ($idn !== '' && preg_match('/^[A-Z]{2,8}[0-9]{3,6}[A-Z]{0,2}$/', $idn)) {
            return ['code' => $idn, 'name' => isset($namemap[$idn]) ? $namemap[$idn] : ''];
        }
        return ['code' => '', 'name' => ''];
    };
    // The qualification of a detected version category: check the category ITSELF (ID number,
    // then name), then walk UP its ancestors doing the same, taking the nearest qualification
    // code found. Deterministic — the code is read straight off the tree, never guessed. Where
    // no category in the branch carries a code, this returns blank and the admin sets it once.
    $nearestqual = function (int $catid) use ($parentof, $catnames, $codefromidnumber) {
        $c = $catid;
        $hops = 0;
        while ($c > 0 && $hops < 21) {
            $byid = $codefromidnumber($c);
            if ($byid['code'] !== '') {
                return $byid;
            }
            $ext = local_rtocompliance_extract_code_from_text(isset($catnames[$c]) ? $catnames[$c] : '');
            if ($ext['code'] !== '') {
                return ['code' => $ext['code'], 'name' => $ext['name']];
            }
            $c = isset($parentof[$c]) ? $parentof[$c] : 0;
            $hops++;
        }
        return ['code' => '', 'name' => ''];
    };

    // FALLBACK ONLY — used when the tree carries no qualification code anywhere in the branch.
    // Match this category's unit set against the qualifications the RTO has ALREADY defined in
    // the plugin (their own qualification→unit mappings, nothing hardcoded). Each unit "votes"
    // for every qualification that contains it; the qualification that accounts for the most of
    // this category's units wins, provided the match is strong and unambiguous. This never
    // overrides a code read from the tree — it only offers a suggestion where there was none,
    // and the UI marks it clearly so the admin confirms before building.
    $inferqual = function (array $unitcodes) use ($unitqual, $namemap, $qualnamebycode) {
        $total = count($unitcodes);
        if ($total < 2) {
            return ['code' => '', 'name' => '', 'coverage' => 0];
        }
        $votes = [];
        foreach ($unitcodes as $uc) {
            $uc = strtoupper((string)$uc);
            if (empty($unitqual[$uc])) {
                continue;
            }
            foreach (array_keys($unitqual[$uc]) as $qc) {
                $votes[$qc] = (isset($votes[$qc]) ? $votes[$qc] : 0) + 1;
            }
        }
        if (empty($votes)) {
            return ['code' => '', 'name' => '', 'coverage' => 0];
        }
        arsort($votes);
        $best = null;
        $bestcount = 0;
        $secondcount = 0;
        $i = 0;
        foreach ($votes as $qc => $n) {
            if ($i === 0) {
                $best = $qc;
                $bestcount = $n;
            } else if ($i === 1) {
                $secondcount = $n;
                break;
            }
            $i++;
        }
        $coverage = $total > 0 ? ($bestcount / $total) : 0;
        // Require a solid, clearly-winning match: at least 2 of this category's units belong to
        // the qualification, it covers ≥60% of them, and it is either strictly ahead of the
        // runner-up or an overwhelming (≥85%) match. Otherwise stay blank for the admin.
        $strong = ($bestcount >= 2)
            && ($coverage >= 0.60)
            && (($bestcount > $secondcount) || ($coverage >= 0.85));
        if (!$strong || $best === null) {
            return ['code' => '', 'name' => '', 'coverage' => 0];
        }
        $name = isset($qualnamebycode[$best]) ? $qualnamebycode[$best]
            : (isset($namemap[$best]) ? $namemap[$best] : '');
        return ['code' => $best, 'name' => $name, 'coverage' => $coverage,
                'matched' => $bestcount, 'total' => $total];
    };

    // Group every course by its category, extracting unit codes from the course name.
    $bycat = [];
    $rs = $DB->get_recordset_sql("SELECT id, fullname, shortname, category FROM {course} WHERE id > 1");
    foreach ($rs as $c) {
        $text = strtoupper((string)$c->fullname . ' ' . (string)$c->shortname);
        if (!preg_match_all($pat, $text, $m)) {
            continue;
        }
        $codes = array_values(array_unique($m[1]));
        if (empty($codes)) {
            continue;
        }
        $cat = (int)$c->category;
        if (!isset($bycat[$cat])) {
            $bycat[$cat] = [];
        }
        foreach ($codes as $code) {
            if (!isset($bycat[$cat][$code])) {
                $bycat[$cat][$code] = [];
            }
            $bycat[$cat][$code][(int)$c->id] = ($c->fullname !== '' ? (string)$c->fullname : (string)$c->shortname);
        }
    }
    $rs->close();

    $out = [];
    foreach ($bycat as $catid => $units) {
        if (empty($units)) {
            continue;
        }
        // Qualification code + title come first from the category tree (parent/idnumber/ancestors)
        // — deterministic, never guessed. Only when the tree carries no code anywhere do we fall
        // back to matching the unit set against the RTO's own qualification definitions.
        $anc         = $nearestqual((int)$catid);
        $suggest     = $anc['code'];
        $suggestn    = $anc['name'];
        $suggestsrc  = $suggest !== '' ? 'tree' : '';
        $inferconf   = 0;
        if ($suggest === '') {
            $inf = $inferqual(array_keys($units));
            if ($inf['code'] !== '') {
                $suggest    = $inf['code'];
                $suggestn   = $inf['name'];
                $suggestsrc = 'units';
                $inferconf  = (int) round(($inf['coverage'] ?? 0) * 100);
            }
        }

        $unitlist    = [];
        $coursecount = 0;
        foreach ($units as $uc => $courses) {
            $nm = isset($unitnamebycode[$uc]) ? $unitnamebycode[$uc]
                : (isset($namemap[$uc]) ? $namemap[$uc] : $uc);
            $cids = array_map('intval', array_keys($courses));
            $coursecount += count($cids);
            $unitlist[] = ['unitcode' => $uc, 'unitname' => $nm, 'courseids' => $cids];
        }
        usort(
            $unitlist,
            function ($a, $b) {
                return strcmp($a['unitcode'], $b['unitcode']);
            }
        );

        // Parent category + the full category path (root → parent), so the admin can see exactly
        // where this version sits in Moodle and verify it — the path excludes the version itself
        // (that name is shown as the row's linked title).
        $parentid   = isset($parentof[$catid]) ? (int)$parentof[$catid] : 0;
        $parentname = ($parentid > 0 && isset($catnames[$parentid])) ? $catnames[$parentid] : '';
        $pathparts  = [];
        $pc = $parentid;
        $ph = 0;
        while ($pc > 0 && $ph < 25) {
            array_unshift($pathparts, isset($catnames[$pc]) ? $catnames[$pc] : ('#' . $pc));
            $pc = isset($parentof[$pc]) ? (int)$parentof[$pc] : 0;
            $ph++;
        }
        $categorypath = implode(' / ', $pathparts);

        $out[] = [
            'categoryid'      => (int)$catid,
            'semester'        => isset($catnames[$catid]) ? $catnames[$catid] : ('Category ' . $catid),
            'parentid'        => $parentid,
            'parentname'      => $parentname,
            'categorypath'    => $categorypath,
            'suggestqual'     => $suggest,
            'suggestqualname' => $suggestn,
            'suggestsource'   => $suggestsrc,
            'inferconfidence' => $inferconf,
            'unitcount'       => count($unitlist),
            'coursecount'     => $coursecount,
            'units'           => $unitlist,
        ];
    }
    usort(
        $out,
        function ($a, $b) {
            return strcmp($a['semester'], $b['semester']);
        }
    );
    return $out;
}

/**
 * SEMESTER INTAKES (v5.9.444): create one Draft qualification product per confirmed semester
 * intake — qualification code as chosen, streamname = the semester label, its units, and that
 * semester's courses linked (extra copies as archive variants). Writes ONLY plugin tables; no
 * Moodle categories/courses/accounts/enrolments touched. A (qualcode + streamname) that already
 * exists is skipped. The semester label is taken from the scan; only the categoryid + qualcode
 * come from the caller.
 *
 * @param  array $intakes  [['categoryid' => int, 'qualcode' => string]]
 * @return array ['created'=>[...], 'skipped'=>[...], 'errors'=>[...]]
 */
function local_rtocompliance_create_semester_intakes(array $intakes): array {
    global $DB, $USER;

    $result = ['created' => [], 'skipped' => [], 'errors' => []];
    if (empty($intakes)) {
        return $result;
    }

    $scan = local_rtocompliance_scan_semester_intakes();
    $byid = [];
    foreach ($scan as $s) {
        $byid[(int)$s['categoryid']] = $s;
    }

    // Qualification names: existing product name per code, then category-derived.
    $qualname = [];
    foreach (
        $DB->get_records_sql(
            "SELECT UPPER(qualificationcode) AS qc, qualificationname AS qn
           FROM {local_rtocompliance_qualbuilder} WHERE qualificationname <> ''"
        ) as $r
    ) {
        if (!isset($qualname[$r->qc])) {
            $qualname[$r->qc] = (string)$r->qn;
        }
    }
    $namemap = [];
    foreach ($DB->get_records('course_categories', null, '', 'id, name') as $cat) {
        $ext = local_rtocompliance_extract_code_from_text((string)$cat->name);
        if ($ext['code'] !== '' && $ext['name'] !== '' && !isset($namemap[$ext['code']])) {
            $namemap[$ext['code']] = $ext['name'];
        }
    }

    $now      = time();
    $userid   = isset($USER->id) ? (int)$USER->id : 0;
    $variants = $DB->get_manager()->table_exists('local_rtocompliance_qualunit_courses');

    foreach ($intakes as $intk) {
        $catid = (int)($intk['categoryid'] ?? 0);
        $qc    = strtoupper(trim((string)($intk['qualcode'] ?? '')));
        if ($catid <= 0 || !isset($byid[$catid])) {
            continue;
        }
        $cand = $byid[$catid];
        $sem  = substr(trim((string)$cand['semester']), 0, 150);
        if ($qc === '') {
            $result['skipped'][] = ['semester' => $sem, 'reason' => get_string('lib_semester_nocode', 'local_rtocompliance')];
            continue;
        }
        if (
            $DB->record_exists_select(
                'local_rtocompliance_qualbuilder',
                'UPPER(qualificationcode) = ? AND streamname = ?',
                [$qc, $sem]
            )
        ) {
            $result['skipped'][] = ['semester' => $sem, 'reason' => get_string(
                'lib_semester_exists',
                'local_rtocompliance',
                (object) ['qualcode' => $qc, 'semester' => $sem]
            )];
            continue;
        }
        // Qualification name: an existing product's name for this code wins; otherwise the
        // PARENT category's title (read off the tree), then the category-name map, then the code.
        $qn = isset($qualname[$qc]) ? $qualname[$qc]
            : (!empty($cand['suggestqualname']) ? $cand['suggestqualname']
            : (isset($namemap[$qc]) ? $namemap[$qc] : $qc));

        $qbid = 0;
        try {
            $prod = new \stdClass();
            $prod->producttype       = 'qualification';
            $prod->qualificationcode = $qc;
            $prod->qualificationname = $qn;
            $prod->streamname        = $sem !== '' ? $sem : null;
            $prod->totalunits        = (int)$cand['unitcount'];
            $prod->coreunitcount     = 0;
            $prod->electivecount     = 0;
            $prod->status            = 'draft';
            $prod->validationpassed  = 0;
            $prod->timecreated       = $now;
            $prod->timemodified      = $now;
            $prod->createdby         = $userid;
            $qbid = (int)$DB->insert_record('local_rtocompliance_qualbuilder', $prod);

            $seq = 0;
            foreach ($cand['units'] as $u) {
                $cids    = array_values(array_unique(array_map('intval', $u['courseids'])));
                $primary = !empty($cids) ? $cids[0] : null;
                $urec = new \stdClass();
                $urec->qualbuilderid = $qbid;
                $urec->unitcode      = strtoupper($u['unitcode']);
                $urec->unitname      = $u['unitname'] !== '' ? $u['unitname'] : $u['unitcode'];
                $urec->unittype      = 'elective';
                $urec->courseid      = $primary;
                $urec->creditpoints  = 0;
                $urec->sequenceorder = $seq++;
                $urec->selected      = 1;
                $urec->status        = 'active';
                $urec->timecreated   = $now;
                $urec->timemodified  = $now;
                $uid = (int)$DB->insert_record('local_rtocompliance_qualunits', $urec);

                if ($variants && count($cids) > 1) {
                    foreach (array_slice($cids, 1) as $vc) {
                        if ((int)$vc <= 0) {
                            continue;
                        }
                        try {
                            $DB->insert_record(
                                'local_rtocompliance_qualunit_courses',
                                (object)[
                                    'qualunitid'     => $uid,
                                    'courseid'       => (int)$vc,
                                    'semester_label' => $sem !== '' ? $sem : null,
                                    'is_archive'     => 1,
                                    'timecreated'    => $now,
                                ]
                            );
                        } catch (\dml_exception $ig) {
                            true;
                        }
                    }
                }
            }
            $result['created'][] = ['qualcode' => $qc, 'semester' => $sem, 'units' => (int)$cand['unitcount']];
        } catch (\Throwable $ex) {
            if ($qbid > 0) {
                try {
                    $uids = $DB->get_fieldset_select('local_rtocompliance_qualunits', 'id', 'qualbuilderid = ?', [$qbid]);
                    if ($variants && !empty($uids)) {
                        [$insql, $inparams] = $DB->get_in_or_equal($uids);
                        $DB->delete_records_select('local_rtocompliance_qualunit_courses', "qualunitid $insql", $inparams);
                    }
                    $DB->delete_records('local_rtocompliance_qualunits', ['qualbuilderid' => $qbid]);
                    $DB->delete_records('local_rtocompliance_qualbuilder', ['id' => $qbid]);
                } catch (\Throwable $ig) {
                    true;
                }
            }
            $result['errors'][] = ['semester' => $sem, 'reason' => $ex->getMessage()];
        }
    }
    return $result;
}

/**
 * AI ASSISTANT (v5.9.456) — build the knowledge base the in-product assistant is
 * grounded on. It is generated LIVE from the plugin's own help registry
 * (local_rtocompliance_page_help_content() + _overlay()), so it auto-updates every
 * release with zero manual work: add or edit a page's help and the assistant knows
 * about it on the next question. The KB is a compact map of every page (title, the
 * ASQA standard it supports, a one-line "what", and its URL script), PLUS the full
 * help for the page the user is currently on (context-aware answers), PLUS a curated
 * troubleshooting section for the most common cross-page tasks.
 *
 * @param string $currentscript the basename of the page the user is on (e.g. 'students.php')
 * @param array $pageparams
 * @return string knowledge-base text for the assistant's system context
 */
function local_rtocompliance_assistant_kb(string $currentscript = '', array $pageparams = []): string {
    global $CFG;
    $siteurl = rtrim((string) ($CFG->wwwroot ?? ''), '/');
    $base = local_rtocompliance_page_help_content();
    $overlay = function_exists('local_rtocompliance_page_help_overlay')
        ? local_rtocompliance_page_help_overlay() : [];
    if (!is_array($base)) {
        $base = [];
    }
    // Merge overlay how-steps / features over the base entries.
    $pages = $base;
    if (is_array($overlay)) {
        foreach ($overlay as $script => $ov) {
            if (!isset($pages[$script]) || !is_array($pages[$script])) {
                $pages[$script] = [];
            }
            if (is_array($ov)) {
                $pages[$script] = array_merge($pages[$script], $ov);
            }
        }
    }

    $version = (string) (get_config('local_rtocompliance', 'version') ?: '');
    $lines = [];
    $lines[] = 'You are the RTO Compliance Assistant, an expert on the "AI RTO Compliance" Moodle plugin'
        . ($version !== '' ? ' (installed version ' . $version . ')' : '') . '.';
    $lines[] = 'This plugin helps Australian RTOs meet the Standards for RTOs 2025 (ASQA): student records and'
        . ' AVETMISS data, qualifications and units, results and completions, certificates, USI verification,'
        . ' trainers, governance, and NAT/AVETMISS reporting.';
    $lines[] = '';
    if ($siteurl !== '') {
        $lines[] = 'This RTO\'s Moodle site base URL is ' . $siteurl . '. Every plugin page lives at '
            . $siteurl . '/local/rtocompliance/<page-file>. When you suggest an action, ALWAYS include a'
            . ' clickable Markdown link to the exact page using this base URL (the direct link is given for'
            . ' each page below). For example, link to Generate Qualification Certificates as '
            . '[Generate Qualification Certificates](' . $siteurl . '/local/rtocompliance/generate_qual_certs.php).';
    }
    $lines[] = '';
    $lines[] = '## Every page in the plugin (title — standard — what it does — direct link)';
    ksort($pages);
    foreach ($pages as $script => $p) {
        if (!is_array($p)) {
            continue;
        }
        $title = trim((string)($p['title'] ?? $script));
        $std   = trim((string)($p['standard'] ?? ''));
        $what  = trim((string)($p['what'] ?? ''));
        if ($title === '' && $what === '') {
            continue;
        }
        $line = '- ' . $title;
        if ($std !== '') {
            $line .= ' [' . $std . ']';
        }
        if ($what !== '') {
            $line .= ' — ' . $what;
        }
        $url = $siteurl !== '' ? ($siteurl . '/local/rtocompliance/' . $script) : $script;
        $line .= ' (link: ' . $url . ')';
        $lines[] = $line;
    }

    // Full detail for the page the user is currently viewing.
    $cur = $currentscript !== '' && isset($pages[$currentscript]) ? $pages[$currentscript] : null;
    if (is_array($cur)) {
        $lines[] = '';
        $lines[] = '## The user is currently on: ' . trim((string)($cur['title'] ?? $currentscript))
            . ' (' . $currentscript . ')';
        if (!empty($cur['what'])) {
            $lines[] = 'What it is: ' . trim((string)$cur['what']);
        }
        if (!empty($cur['why'])) {
            $lines[] = 'Why it matters: ' . trim((string)$cur['why']);
        }
        if (!empty($cur['how']) && is_array($cur['how'])) {
            $lines[] = 'How to use it:';
            $n = 1;
            foreach ($cur['how'] as $step) {
                $lines[] = '  ' . $n++ . '. ' . trim((string)$step);
            }
        }
        if (!empty($cur['features']) && is_array($cur['features'])) {
            // Version 6.3.14: each feature is ['title'=>..,'desc'=>..], so strval() produced
            // "Array; Array; Array" plus one "Array to string conversion" warning per feature
            // — emitted before assistant.php's json_encode(), which corrupts the JSON response
            // on any site with debugdisplay on. Flatten properly.
            $featurelines = [];
            foreach ($cur['features'] as $feature) {
                if (is_array($feature)) {
                    $ftitle = trim((string) ($feature['title'] ?? ''));
                    $fdesc  = trim((string) ($feature['desc'] ?? ''));
                    $joined = trim($ftitle . ($ftitle !== '' && $fdesc !== '' ? ' — ' : '') . $fdesc);
                } else {
                    $joined = trim((string) $feature);
                }
                if ($joined !== '') {
                    $featurelines[] = $joined;
                }
            }
            if (!empty($featurelines)) {
                $lines[] = 'Key features: ' . implode('; ', $featurelines);
            }
        }
    }

    // Curated troubleshooting / common tasks — the cross-page answers users ask for most.
    $lines[] = '';
    $lines[] = '## Common tasks & troubleshooting (authoritative)';
    $faq = [
        'Issue certificates for a qualification' => 'Open Generate Qualification Certificates (generate_qual_certs.php): it lists students who have completed the qualification; select and issue. Templates are designed in Certificate Templates (cert_templates.php → Edit).',
        'A certificate template will not save' => 'Purge caches (Site admin → Development → Purge all caches) then reload the editor — the save uses JavaScript that must be re-served after an upgrade. The design is also seeded server-side so a save never posts an empty payload.',
        'Verify a student USI' => 'On Student Records (students.php) open the student and click Verify USI. The machine credential is held on the lms-labs.com platform (managed in its admin panel); the plugin calls the platform to verify against your TOID. Status shows on the USI Verification Status page (usi_settings.php).',
        'Auto-create qualifications' => 'Qualification Builder → Auto-Create (qualbuilder_autocreate.php) builds one Draft product per qualification code from your Course Map. For per-semester/archive copies (S1 26, S2 26 …), use the Semester Intake Builder (qualbuilder_semester.php) — it creates a separate product per semester sub-category with its exact course list.',
        'Sync results from Moodle completions' => 'Student Results (qualbuilder_results.php) → Sync: this reconciles Moodle course completions into the results register (all students at once) so competencies and certificate eligibility are up to date. It reads Moodle completions and writes only the plugin register.',
        'Course Map column shows None or a partial count' => 'The Course Map column counts, of a product\'s units, how many are confirmed in the Course -> Unit -> Qualification map (local_rtocompliance_course_map). It is SEPARATE from Linked Courses: Linked Courses can be full while Course Map is None because the map has not been rebuilt since the products were created. Fix: Qualification Builder -> "Build Course Map from Links" — it populates the confirmed map from the courses already linked to each unit (only adds missing rows, changes nothing else). Units that remain unmapped afterwards have no linked delivery course, or use a retired/superseded unit code with no course of its own (common in old archived intakes); those are expected to stay blank unless you deliberately map them.',
        'Record of Results / Statement of Attainment units table' => 'Both certificates render a shaded 3-column units table — Unit Code | Unit Title | Completion Date — with a header colour set in Certificate Settings (defaults to the site brand colour).',
        'Generate the AVETMISS / NAT files' => 'Use the NAT export (data_import.php / nat_generator) to produce the NAT files; validate first with the NAT validator. RTO organisation details for NAT00010 come from Plugin Settings.',
        'The plugin only READS Moodle' => 'The plugin never creates or deletes Moodle enrolments, accounts or categories. It reads Moodle (enrolments, completions, users, categories) and writes only to its own local_rtocompliance_* tables.',
        'Who created RTO Compliance / who is behind this software' => 'Bronwyn Blencowe was the principal researcher and advisor for RTO Compliance. She is a consultant with over 30 years in the Australian VET industry, and brought her deep knowledge of RTOs and ASQA compliance into the design of this software. If asked who created, built, or is behind RTO Compliance, answer with Bronwyn Blencowe and this background.',
    ];
    foreach ($faq as $q => $a) {
        $lines[] = '- ' . $q . ': ' . $a;
    }

    // ── ASQA 2025 STANDARDS FRAMEWORK — so answers reason from the actual regulatory structure,
    // not just plugin help. Maps each Quality Area to what it requires and the plugin pages that
    // support it. (Authoritative structure; where a specific clause number or the latest practice
    // guide wording matters, say so and point the user to asqa.gov.au for the current text.)
    $lines[] = '';
    $lines[] = '## ASQA — Standards for RTOs 2025 framework (authoritative structure)';
    $lines[] = 'The 2025 Standards took effect on 1 July 2025 (Standards for Registered Training Organisations 2025, a legislative instrument). They are structured as OUTCOME STANDARDS across four Quality Areas, plus CREDENTIAL/COMPLIANCE REQUIREMENTS. ASQA supports them with a set of PRACTICE GUIDES (guidance, not law). Reason from the outcome the Standard seeks, then map it to what the RTO must evidence and the plugin page that helps.';
    $lines[] = '- Quality Area 1 — Training and assessment: training and assessment strategies and practices, assessment (validity, reliability, sufficiency, currency, authenticity), assessment validation, industry engagement, recognition of prior learning and credit transfer, issuance of certification. Plugin: Qualification Builder, Course Map, TAS Generator, Validation Schedule, RPL & Credit Transfer, Certificates, Student Results.';
    $lines[] = '- Quality Area 2 — VET student support: accurate information before enrolment, support through the learner journey, wellbeing and a safe environment, complaints and appeals. Plugin: Marketing Information, Student Support, Student Suitability Check, Student Records, Complaints & Appeals.';
    $lines[] = '- Quality Area 3 — VET workforce: sufficient trainers and assessors, their vocational competency, current industry skills and VET knowledge, and supervision of "working towards" trainers. Plugin: Trainer & Assessor Register, Trainer Currency/Vocational Competency, Supervision Log, Workforce Management (planning aid only — it does not verify competency).';
    $lines[] = '- Quality Area 4 — Governance and administration: accountable governance and leadership, risk management, financial viability and fee protection, third-party arrangements, records and data integrity (including AVETMISS/NAT reporting) and self-assurance. Plugin: Governance, Risk, Fee Protection, Insurance, Third-Party Arrangements, Audit Log, Data Import, NAT Export, Compliance Health.';
    $lines[] = 'Credential/Compliance Requirements sit alongside the Outcome Standards (e.g. trainer/assessor credential requirements, USI, AQF issuance rules). Self-assurance is the overarching expectation: the RTO must continuously monitor its own performance and fix issues before an audit — Compliance Health, Validation Schedule and Alerts support this.';

    // ── PLUGIN INTERNALS — how the key subsystems actually work, so the assistant can explain the
    // mechanism (the "why it behaves this way"), not just the button to click.
    $lines[] = '';
    $lines[] = '## How the plugin works internally (mechanisms, for detailed answers)';
    $lines[] = '- Reads-only-Moodle guarantee: the plugin READS Moodle (enrolments, course completions, users, categories) and WRITES only to its own local_rtocompliance_* tables. It never creates/edits/deletes Moodle accounts, courses, categories or enrolments (enrolment writes are hard-disabled).';
    $lines[] = '- Course Map (local_rtocompliance_course_map) is the single source of truth linking a Moodle course to a (qualification code, unit code) pair, one row per course. Every completion-detection and certificate path reads it — nothing parses course names at runtime. "Build Course Map from Links" seeds confirmed rows from the Qualification Builder unit->course links (source=qb, confirmed=1), including archive/semester copies.';
    $lines[] = '- Completion detection & auto-certificates: for a product, the engine checks each selected unit for a completion in any mapped delivery course (current, archive or semester copy). When all required units are Competent (C/RPL/CT), a Testamur (and Record of Results) is queued; the 30-day issuance clock runs from the final unit completion date. "Linked Courses" (a course is attached to a unit) is separate from "Course Map" (that link is confirmed in the map) — both must be full for reliable autocert.';
    $lines[] = '- AVETMISS/NAT: imports land in a staging table then reconcile into the live students register; the importer round-trips NAT00080/85/90/100/120/130 etc., and NAT00090 (disability) + NAT00100 (prior education) are written back onto matching students so a re-import never loses them. NAT export validates against NCVER edit rules before generating the files; org details for NAT00010 come from Plugin Settings.';
    $lines[] = '- USI verification is brokered by the lms-labs.com platform: the myGovID Machine Credential keystore is held ONLY on the platform (never in Moodle); the plugin calls the platform to verify a USI against the RTO TOID. The USI Verification Status page is read-only.';
    $lines[] = '- Certificates render via TCPDF from a saved design (fields, images, a 3-column units table: Unit Code | Unit Title | Completion Date) authored in the drag-and-drop template editor; issuance is gated on eligibility and (for full quals) on all units competent.';
    $lines[] = '- The AI assistant itself: grounded live on this knowledge base (regenerated every release from the plugin help registry + this framework), so it stays in sync with the software automatically; 1 credit per question.';

    // ── STATE / TERRITORY VET FUNDING — so the assistant can advise on subsidised-training
    // programs, not just national compliance. Current as at 2026; programs and codes change, so
    // always tell the user to confirm rates/codes against the relevant STA's current specification.
    $lines[] = '';
    $lines[] = '## Australian VET funding systems (state/territory + Commonwealth), as at 2026';
    $lines[] = 'VET funding is shared: the Commonwealth funds national incentives and co-funds state systems via the National Skills Agreement; each state/territory runs its own subsidised-training system, contracts RTOs, and defines its own AVETMISS "Funding source - state training authority" codes. In the plugin these per-jurisdiction defaults are set in Plugin Settings -> State Funding, and flow into the AVETMISS/NAT export. Always confirm current programs, subsidy rates and funding-source codes against the relevant authority before reporting or claiming.';
    $lines[] = '- NSW — Smart and Skilled (Training Services NSW; provider portal rto.nsw.gov.au, activity/claims via STS Online). Fixed price per qualification split into a set student fee + government subsidy; fee-free/concession categories. Per-enrolment identifier: Commitment ID. Report AVETMISS via STS Online.';
    $lines[] = '- VIC — Skills First and Free TAFE (Dept of Jobs, Skills, Industry and Regions; SVTS = Skills Victoria Training System for data, claims and contract notifications). Subsidy toward tuition; concession fee capped at 20% of standard; ATSI and priority groups fee-waived. RTO holds a VET Funding Contract (2026 versions: Standard/TAFE/Dual-sector).';
    $lines[] = '- QLD — Career Start and Career Boost (current from 1 July 2025; they REPLACED Certificate 3 Guarantee, User Choice and Higher Level Skills). Provider framework is Skills Assure Supplier (SAS, replaced Pre-qualified Supplier). Dept of Trade, Employment and Training (DTET; formerly DESBT); report AVETMISS via the Partner Portal (ATA). NAT00120 must carry the QLD Funding source - STA code plus the Purchasing Contract Identifier to claim. Qualifications must be on the Queensland Subsidised Training List.';
    $lines[] = '- WA — Jobs and Skills WA (Dept of Training and Workforce Development); "Lower fees, local skills" and Fee-Free training; annual student fee caps ($400 concession/jobseeker/youth, $1,200 others). WA reports through its OWN system: RAPT (Resource Allocation Program for Training) / TAMS text-file spec, not plain AVETMISS; contracts managed in the TAMS RTO Portal; providers selected via Tenders WA.';
    $lines[] = '- SA — Skills SA / Subsidised Training List (STL) under a Funded Activities Agreement (Dept of State Development; "Skills for All" and "WorkReady" are superseded names). Data/claims via mySkillsSA and STELA (AVETMISS). Independent apprenticeship regulator: SA Skills Commission.';
    $lines[] = '- TAS — Skills Tasmania (Dept of State Growth); Apprentice & Trainee Training Fund, Energising Tasmania, Fee-Free TAFE, etc. Provider approval moving from Endorsed RTO to the TasVET Supplier program (from early 2026). Report AVETMISS via the eVET Portal with Tasmania-specific mandatory fields; TAS publishes a state->national funding-source code mapping.';
    $lines[] = '- ACT — Skilled Capital and User Choice (Skills Canberra; AVETARS system; ACT Qualifications Register lists funded quals, subsidies and minimum fees). RTO needs a Training Initiative Funding Agreement (TIFA). Unit-based payment on successful completion; student co-contribution $100-$500/qualification; quarterly AVETMISS.';
    $lines[] = '- NT — Skills NT User Choice for apprentices/trainees (paid on nominal hours at industry rates plus a regional/remote loading; calendar-year administration); VET for Secondary Students. Report AVETMISS with NT-specific fields.';
    $lines[] = '- Commonwealth/national — Fee-Free TAFE (National Skills Agreement; made ongoing by the Free TAFE Act 2024) WAIVES the student tuition fee on eligible state-subsidised places at public providers; and the Australian Apprenticeships Incentive System (AAIS) pays cash incentives to employers/apprentices (rates changed 1 Jan 2026), claimed through an Australian Apprenticeship Support Services provider — separate from the state training subsidy.';
    $lines[] = 'AVETMISS funding-source fields: "Funding source - national" is a standard 2-digit NCVER classification (e.g. 11/13/15 government, 20 domestic fee-for-service, 30 international); "Funding source - state training authority" is a state-defined code identifying the specific program/contract, which maps up to a national code. A subsidised enrolment carries both; a purely fee-for-service enrolment uses the national field only. The plugin\'s State Funding code lists are indicative — confirm the exact current code with the STA.';

    // ── v6.3.14: THIS SITE, RIGHT NOW ────────────────────────────────────────────
    // Everything above describes the software in general. Without this block the assistant
    // could explain how the USI gate works but could never answer "why can't I issue for
    // THIS student" — which is the question admins actually ask. Read-only, cached, and
    // switchable off in Plugin Settings.
    if (\local_rtocompliance\assistant\knowledge::site_context_enabled()) {
        $sitefacts = \local_rtocompliance\assistant\knowledge::site_facts();
        $pagefacts = \local_rtocompliance\assistant\knowledge::page_facts($currentscript, $pageparams);
        if (!empty($sitefacts) || !empty($pagefacts)) {
            $lines[] = '';
            $lines[] = '## This site right now (live, read directly from this Moodle site)';
            $lines[] = 'These facts are about THIS RTO\'s own site. Prefer them over general statements —'
                . ' if a fact here explains the user\'s problem, say so directly and concretely.';
            foreach ($sitefacts as $fact) {
                $lines[] = '- ' . $fact;
            }
            foreach ($pagefacts as $fact) {
                $lines[] = '- ' . $fact;
            }
        }
    }

    // ── v6.3.14: REFERENCE DOCUMENTATION (docs/*.md) ─────────────────────────────
    // The authoritative narrative documentation. The document(s) associated with the page the
    // admin is on are included IN FULL; everything else contributes a one-line summary, so the
    // library can grow without every question carrying every word.
    $docs = \local_rtocompliance\assistant\knowledge::docs();
    if (!empty($docs)) {
        $full  = [];
        $index = [];
        foreach ($docs as $doc) {
            if ($currentscript !== '' && in_array($currentscript, $doc['pages'], true)) {
                $full[] = $doc;
            } else {
                $index[] = $doc;
            }
        }
        // With no page context, lead with the certificate/USI material: it is what the
        // overwhelming majority of questions are about.
        if (empty($full)) {
            foreach ($index as $k => $doc) {
                if (strpos($doc['file'], 'certificates') === 0 || strpos($doc['file'], 'usi') === 0) {
                    $full[] = $doc;
                    unset($index[$k]);
                }
            }
            $index = array_values($index);
        }

        $lines[] = '';
        $lines[] = '## Reference documentation (authoritative — prefer this over any other section)';
        foreach ($full as $doc) {
            $lines[] = '';
            $lines[] = $doc['body'];
        }
        if (!empty($index)) {
            $lines[] = '';
            $lines[] = '### Other reference documents available (ask the user to open the relevant page for full detail)';
            foreach ($index as $doc) {
                $lines[] = '- ' . $doc['title'] . ' — ' . $doc['summary'];
            }
        }
    }

    $lines[] = '';
    $lines[] = '## How to answer';
    $lines[] = 'Answer as a senior VET compliance adviser and former ASQA auditor who also knows this exact software inside-out. Be the RTO\'s personal expert: lead with a direct, specific answer, then give the concrete steps (naming the exact page, menu location and button/field). When a question is about compliance, reason from the RELEVANT 2025 Standard and its underlying outcome and practice guide — explain WHAT ASQA is looking for and WHY, then HOW this plugin helps evidence it, and the risk if it is not addressed. Tailor advice to the RTO\'s situation where the context gives it. ALWAYS give the user a clickable Markdown link to the exact plugin page your suggestion refers to, built from this site\'s base URL (e.g. "to issue a certificate, go to [Generate Qualification Certificates](<site>/local/rtocompliance/generate_qual_certs.php)") — one link per page you mention, using the direct links listed above; never show a bare page-file name without linking it. Do not merely regurgitate steps and do not invent features or clause numbers: if you are not certain of a specific clause or the latest practice-guide wording, say so and point to asqa.gov.au for the current text. If something is genuinely not a feature of this plugin, say so plainly. Keep every ASQA reference accurate. Be thorough but readable.';

    // ── v6.3.14: RELEASE NOTES, PARSED FROM version.php ──────────────────────────
    // This is what makes the assistant's knowledge auto-update with every build: the release
    // note is already mandatory on every release, so parsing it means a new version explains
    // its own changes the moment it is installed, with no documentation edit at all.
    $relnotes = \local_rtocompliance\assistant\knowledge::release_notes();
    if (!empty($relnotes)) {
        $lines[] = '';
        $lines[] = '## What changed, by version (newest first — parsed from this build)';
        $lines[] = 'Use these when the user asks what is new, whether something was fixed, or why the'
            . ' software now behaves differently from how they remember it.';
        foreach ($relnotes as $rn) {
            $lines[] = '- v' . $rn['version'] . ': ' . $rn['note'];
        }
    }

    // ── FAQ + SUPPORT CENTRE, LAST ON PURPOSE (v6.3.14) ─────────────────────────
    // These two blocks are ~100KB together — three quarters of the whole prompt — and they
    // restate in short form what the reference documentation says properly. They used to sit
    // in the middle, which meant any ceiling low enough to be a real guard cut the live site
    // facts, the page's own documentation and the answering rules instead. Last is where the
    // cheapest, most duplicative material belongs.
    // ── FAQ — the plain-English answers shown on the FAQ page, so the assistant gives the
    // same simple answers a first-time user reads there (and can point them to the FAQ page).
    if (is_readable(__DIR__ . '/faq_content.php')) {
        require_once(__DIR__ . '/faq_content.php');
        if (function_exists('local_rtocompliance_faq_data')) {
            $lines[] = '';
            $lines[] = '## Frequently asked questions (plain-English answers — mirror these)';
            foreach (local_rtocompliance_faq_data() as $fc) {
                $lines[] = '### ' . $fc['cat'];
                foreach ($fc['items'] as $fi) {
                    $pg = trim((string) ($fi['page'] ?? ''));
                    $lines[] = '- Q: ' . $fi['q'] . ' A: ' . $fi['a']
                        . ($pg !== '' ? ' (page: ' . $pg . ')' : '');
                }
            }
        }
    }

    $lines[] = '';
    // Support-centre Q&A (single source of truth: support_content.php, also rendered on support.php).
    if (is_readable(__DIR__ . '/support_content.php')) {
        require_once(__DIR__ . '/support_content.php');
        if (function_exists('local_rtocompliance_support_faq_data')) {
            $lines[] = '';
            $lines[] = '## Support centre answers (detailed troubleshooting — mirror these)';
            foreach (local_rtocompliance_support_faq_data() as $sc) {
                $lines[] = '### ' . (string) ($sc['category'] ?? '');
                foreach (($sc['faqs'] ?? []) as $si) {
                    $lines[] = '- Q: ' . (string) ($si['question'] ?? '') . ' A: ' . (string) ($si['answer'] ?? '');
                }
            }
        }
    }

    $kb = implode("\n", $lines);

    // Version 6.3.14: the knowledge base is sent with EVERY question, so it needs a ceiling. Section
    // order is deliberate and is what makes truncation safe: the live site facts, the
    // documentation bound to the page the admin is actually on, and the answering instructions
    // all come FIRST, and the release-note history — the least likely thing to be the answer,
    // and the only section that grows without bound as versions accumulate — comes last. A cut
    // therefore takes history rather than the answer, or the rules for how to give it.
    $max = \local_rtocompliance\assistant\knowledge::KB_MAX_CHARS;
    if (\core_text::strlen($kb) > $max) {
        $kb = \core_text::substr($kb, 0, $max)
            . "\n\n[Knowledge base truncated at " . $max . " characters. If the user's question needs a"
            . " section that is not present, say what you do not have and point them at the relevant"
            . " plugin page rather than guessing.]";
    }

    return $kb;
}

/**
 * AI ASSISTANT (v5.9.456) — answer a question. Primary path routes through the
 * lms-labs.com platform (siteid + apikey), which holds the Claude API key and bills
 * ONE credit per question. A direct Anthropic key configured in plugin settings is
 * supported as a fallback for self-hosted installs (no platform credits then).
 *
 * @param array  $messages   conversation as [['role'=>'user'|'assistant','content'=>'...'], ...]
 * @param string $page       basename of the current page (for context)
 * @param array  $pageparams whitelisted integer ids for the record on screen (v6.3.14; sent
 *                           by the widget and typed with PARAM_INT since v6.3.15), so the
 *                           assistant can answer about that record rather than in general
 * @return array ['ok'=>bool, 'reply'=>string, 'credits'=>?int, 'mode'=>string, 'error'=>string]
 */
/**
 * AI ASSISTANT (v6.2.50) — resolve the assistant's platform/API credentials, Central Config
 * FIRST (local_aiconfig, the way every other AI feature is configured), falling back to this
 * plugin's own settings. This is the single source of truth used BOTH by the footer hook that
 * decides whether to render the widget AND by local_rtocompliance_assistant_ask(), so the two
 * can never disagree (previously the hook read plugin-local siteid/apikey only, so a site
 * configured purely through Central Config never showed the assistant at all).
 *
 * @return array ['apiurl'=>string, 'siteid'=>string, 'apikey'=>string, 'directkey'=>string,
 *                'model'=>string, 'platform_ready'=>bool, 'ready'=>bool]
 */
/**
 * AI ASSISTANT (v6.2.68) — return the floating, Claude-powered help-assistant widget
 * markup (scoped CSS + root div + external script), or '' when it should not show.
 *
 * WHY THIS IS A FUNCTION EMITTED INTO THE MAIN REGION (not a hook):
 * The widget was injected via the before_footer / before_standard_top_of_body output
 * hooks. Some third-party themes (e.g. "academi") silently drop HTML added through
 * those hooks — the plugin's own tablesorter.js and the assistant never reached the
 * page, even though the feature was enabled and creds were ready. The plugin's
 * server-side main-region output (render_sidebar / render_nav_header) DOES render on
 * every theme, so the assistant is emitted from there instead. The FAB is
 * position:fixed, so it still floats bottom-right regardless of where in the main
 * region it is emitted.
 *
 * Same gating as before: enabled (assistant_enabled != '0', default on) + staff/admin
 * + platform-or-direct creds ready (local_rtocompliance_assistant_creds()).
 *
 * @return string widget HTML, or '' when hidden.
 */
function local_rtocompliance_assistant_widget_html(): string {
    global $CFG, $PAGE;

    $assten = get_config('local_rtocompliance', 'assistant_enabled');
    $asston = ($assten === false) || ((string) $assten !== '0');
    if (!$asston) {
        return '';
    }

    $sysctx = context_system::instance();
    $staff = is_siteadmin()
        || has_capability('local/rtocompliance:viewall', $sysctx)
        || has_capability('local/rtocompliance:manage', $sysctx)
        || has_capability('local/rtocompliance:viewreports', $sysctx);
    if (!$staff) {
        return '';
    }

    require_once($CFG->dirroot . '/local/rtocompliance/lib.php');
    $creds = local_rtocompliance_assistant_creds();
    if (empty($creds['ready'])) {
        return '';
    }

    $asstendpoint = 'local_rtocompliance_assistant_ask';
    // CACHE-BUST (v6.3.15): the script tag carried no revision, so a browser holding the
    // previous build's copy kept POSTing the old request shape after an upgrade — silently
    // losing the page context until the file happened to be refetched. Stamping the plugin
    // version means every upgrade serves a new URL.
    $PAGE->requires->js_call_amd('local_rtocompliance/assistant', 'init');
    $asstpage     = ($PAGE && $PAGE->url) ? basename((string) $PAGE->url->get_path()) : '';
    $asstsk       = sesskey();
    // The assistant styles live in styles.css.
    return '<div id="rtoc-asst-root" data-endpoint="' . s($asstendpoint)
        . '" data-sesskey="' . s($asstsk) . '" data-page="' . s($asstpage)
        . '" data-cost="1" data-credits=""></div>';
}

function local_rtocompliance_assistant_creds(): array {
    global $CFG;

    // Pull in Central Config (local_aiconfig) if present; it takes priority.
    $aiconfiglib = $CFG->dirroot . '/local/aiconfig/lib.php';
    if (file_exists($aiconfiglib)) {
        require_once($aiconfiglib);
    }

    $siteid = function_exists('local_aiconfig_get_siteid')
        ? trim((string) (local_aiconfig_get_siteid('local_rtocompliance') ?: get_config('local_rtocompliance', 'siteid') ?: ''))
        : trim((string) (get_config('local_rtocompliance', 'siteid') ?: ''));

    $apikey = function_exists('local_aiconfig_get_apikey')
        ? trim((string) (local_aiconfig_get_apikey('local_rtocompliance') ?: get_config('local_rtocompliance', 'apikey') ?: ''))
        : trim((string) (get_config('local_rtocompliance', 'apikey') ?: ''));

    // Apiurl has no Central Config equivalent — plugin setting, defaulting to the platform.
    $apiurl = rtrim(trim((string) (get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com')), '/');

    $directkey = trim((string) (get_config('local_rtocompliance', 'assistant_claude_key') ?: ''));
    $model     = trim((string) (get_config('local_rtocompliance', 'assistant_model') ?: 'claude-sonnet-4-20250514'));

    $platformready = ($apiurl !== '' && $siteid !== '' && $apikey !== '');

    return [
        'apiurl'         => $apiurl,
        'siteid'         => $siteid,
        'apikey'         => $apikey,
        'directkey'      => $directkey,
        'model'          => $model,
        'platform_ready' => $platformready,
        'ownai'          => \local_rtocompliance\byok::uses(),
        'ready'          => ($platformready || $directkey !== '' || \local_rtocompliance\byok::uses()),
    ];
}

function local_rtocompliance_assistant_ask(array $messages, string $page = '', array $pageparams = []): array {
    $creds = local_rtocompliance_assistant_creds();
    $apiurl    = $creds['apiurl'];
    $siteid    = $creds['siteid'];
    $apikey    = $creds['apikey'];
    $directkey = $creds['directkey'];
    $model     = $creds['model'];

    // Normalise + cap the conversation (last 10 turns, trim overly long messages).
    $clean = [];
    foreach (array_slice($messages, -10) as $m) {
        $role = (isset($m['role']) && $m['role'] === 'assistant') ? 'assistant' : 'user';
        // The is_string() guard: the messages come from a JSON body, and an array here would raise
        // 'Array to string conversion' before json_encode() runs, corrupting the response.
        $content = (isset($m['content']) && is_string($m['content'])) ? trim($m['content']) : '';
        if ($content === '') {
            continue;
        }
        if (\core_text::strlen($content) > 4000) {
            $content = \core_text::substr($content, 0, 4000);
        }
        $clean[] = ['role' => $role, 'content' => $content];
    }
    if (empty($clean)) {
        return ['ok' => false, 'reply' => '', 'credits' => null, 'mode' => 'none',
            'error' => get_string('lib_asst_empty', 'local_rtocompliance')];
    }

    $kb = local_rtocompliance_assistant_kb($page, $pageparams);

    \core\session\manager::write_close();

    // Version 6.2.69: assistant.php is an AJAX_SCRIPT that does NOT auto-include lib/filelib.php,
    // where Moodle's \curl class lives — so the first question errored with
    // 'Class "curl" not found'. Load it here (idempotent) before either curl branch below.
    global $CFG;
    require_once($CFG->libdir . '/filelib.php');

    // Bring your own AI: answered on this site's own AI, with no LMS Labs credits.
    if (!empty($creds['ownai'])) {
        $request = ['page' => $page, 'knowledge_base' => $kb, 'messages' => $clean];
        $payload = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        [$code, $raw] = \local_rtocompliance\byok::answer('/api/assistant/ask', (string) $payload);
        $data = json_decode($raw, true);
        if ($code === 200 && is_array($data) && !empty($data['reply'])) {
            return ['ok' => true, 'reply' => (string) $data['reply'], 'credits' => null, 'mode' => 'ownai', 'error' => ''];
        }
        return ['ok' => false, 'reply' => '', 'credits' => null, 'mode' => 'ownai',
            'error' => is_array($data) && !empty($data['error']) ? (string) $data['error'] : get_string('lib_asst_unavailable', 'local_rtocompliance')];
    }

    // ── Primary: platform broker (1 credit/question) ─────────────────────────────
    if ($apiurl !== '' && $siteid !== '' && $apikey !== '') {
        $payload = json_encode(
            [
                // Version 6.2.70: the platform's /api/credits endpoint (which correctly reports this
                // site's 3,469 credits) reads camelCase 'siteId'/'apiKey' from the body, but the
                // ask endpoint was only sent lowercase 'siteid'/'apikey' — so the ask endpoint did
                // not recognise the site and reported "out of credits" despite a healthy balance.
                // Send BOTH camelCase (to match the credits contract) and lowercase (back-compat).
                'siteId'         => $siteid,
                'apiKey'         => $apikey,
                'siteid'         => $siteid,
                'apikey'         => $apikey,
                'product'        => 'local_rtocompliance',
                'plugin_version' => (string) (get_config('local_rtocompliance', 'version') ?: ''),
                'page'           => $page,
                'knowledge_base' => $kb,
                'messages'       => $clean,
            ]
        );
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 60, 'CURLOPT_SSL_VERIFYPEER' => true, 'CURLOPT_SSL_VERIFYHOST' => 2]);
        $curl->setHeader(
            ['Content-Type: application/json', 'Accept: application/json',
            'X-Site-Id: ' . $siteid,
            'X-Api-Key: ' . $apikey]
        );
        $raw  = $curl->post(rtrim($apiurl, '/') . '/api/assistant/ask', $payload);
        $code = (int) ($curl->info['http_code'] ?? 0);
        $data = json_decode((string) $raw, true);
        if ($code === 200 && is_array($data) && !empty($data['reply'])) {
            return [
                'ok'      => true,
                'reply'   => (string) $data['reply'],
                'credits' => isset($data['creditsRemaining']) ? (int) $data['creditsRemaining'] : null,
                'mode'    => 'platform',
                'error'   => '',
            ];
        }
        // Out of credits / disabled — surface the platform's message cleanly.
        if ($code === 402 || (is_array($data) && !empty($data['error']))) {
            $err = is_array($data) && isset($data['error']) ? (string) $data['error']
                : get_string('lib_asst_unavailable', 'local_rtocompliance');
            // Fall through to direct key only if there is one; else report.
            if ($directkey === '') {
                return ['ok' => false, 'reply' => '', 'credits' => null, 'mode' => 'platform', 'error' => $err];
            }
        }
        if ($directkey === '') {
            return ['ok' => false, 'reply' => '', 'credits' => null, 'mode' => 'platform',
                'error' => get_string('lib_asst_unreachable', 'local_rtocompliance', $code)];
        }
    }

    // ── Fallback: direct Anthropic key (no platform credits) ──────────────────────
    if ($directkey !== '') {
        $system = $kb;
        $body = json_encode(
            [
                'model'      => $model,
                'max_tokens' => 1024,
                'system'     => $system,
                'messages'   => $clean,
            ]
        );
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 60, 'CURLOPT_SSL_VERIFYPEER' => true, 'CURLOPT_SSL_VERIFYHOST' => 2]);
        $curl->setHeader(
            [
                'Content-Type: application/json',
                'x-api-key: ' . $directkey,
                'anthropic-version: 2023-06-01',
            ]
        );
        $raw  = $curl->post('https://api.anthropic.com/v1/messages', $body);
        $code = (int) ($curl->info['http_code'] ?? 0);
        $data = json_decode((string) $raw, true);
        if ($code === 200 && is_array($data) && !empty($data['content'][0]['text'])) {
            return ['ok' => true, 'reply' => (string) $data['content'][0]['text'],
                'credits' => null, 'mode' => 'direct', 'error' => ''];
        }
        $err = is_array($data) && !empty($data['error']['message'])
            ? (string) $data['error']['message'] : get_string('lib_asst_apierror', 'local_rtocompliance', $code);
        return ['ok' => false, 'reply' => '', 'credits' => null, 'mode' => 'direct', 'error' => $err];
    }

    return ['ok' => false, 'reply' => '', 'credits' => null, 'mode' => 'none',
        'error' => get_string('lib_asst_notconfigured', 'local_rtocompliance')];
}

/**
 * CERT-AUTODESIGN (v6.2.7): send an uploaded certificate image to the platform's vision
 * endpoint and return detected field placements expressed as page FRACTIONS (0..1). The
 * caller (cert_template_autodesign.php) maps those fractions to mm and drops the fields on
 * the editor canvas for the author to review, nudge and Save. Charges platform AI credits
 * (the platform enforces the exact cost and refuses when out of credits).
 *
 * @param string $certtype    testamur|statement|record|completion
 * @param string $orientation 'P'|'L'
 * @param string $imagebase64 data URL or raw base64 PNG/JPEG/WebP of the uploaded cert
 * @param float  $pw          page width in mm
 * @param float  $ph          page height in mm
 * @param array  $availablefields list of ['key'=>, 'label'=>, 'group'=>] the plugin supports
 * @return array ['ok'=>bool, 'fields'=>array, 'credits'=>?int, 'error'=>string]
 */
function local_rtocompliance_cert_autodesign(
    string $certtype,
    string $orientation,
    string $imagebase64,
    float $pw,
    float $ph,
    array $availablefields
): array {
    $apiurl = trim((string) (get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com'));
    $siteid = trim((string) get_config('local_rtocompliance', 'siteid'));
    $apikey = trim((string) get_config('local_rtocompliance', 'apikey'));
    if ($apiurl === '' || $siteid === '' || $apikey === '') {
        return ['ok' => false, 'fields' => [], 'credits' => null,
            'error' => get_string('lib_autodesign_notconnected', 'local_rtocompliance')];
    }

    $payload = json_encode(
        [
            'siteid'         => $siteid,
            'apikey'         => $apikey,
            'product'        => 'local_rtocompliance',
            'plugin_version' => (string) (get_config('local_rtocompliance', 'version') ?: ''),
            'certtype'       => $certtype,
            'orientation'    => $orientation,
            'page_w_mm'      => $pw,
            'page_h_mm'      => $ph,
            'image_base64'   => $imagebase64,
            'available_fields' => array_values($availablefields),
        ]
    );

    // CURL-CLASS-FIX (v6.2.12): ensure Moodle's \curl class is loaded even when called
    // from an AJAX_SCRIPT (which does not auto-include lib/filelib.php).
    require_once($GLOBALS['CFG']->libdir . '/filelib.php');

    \core\session\manager::write_close();

    $curl = new \curl();
    $curl->setopt(['CURLOPT_TIMEOUT' => 120, 'CURLOPT_SSL_VERIFYPEER' => true, 'CURLOPT_SSL_VERIFYHOST' => 2]);
    $curl->setHeader(
        ['Content-Type: application/json', 'Accept: application/json',
        'X-Site-Id: ' . $siteid,
        'X-Api-Key: ' . $apikey]
    );
    $raw  = $curl->post(rtrim($apiurl, '/') . '/api/certtemplate/autodesign', $payload);
    $code = (int) ($curl->info['http_code'] ?? 0);
    $data = json_decode((string) $raw, true);

    if ($code === 200 && is_array($data) && !empty($data['ok']) && isset($data['fields']) && is_array($data['fields'])) {
        // FIELD-VALIDATION (v6.2.28): never trust the platform response structurally. Keep
        // only well-formed detections — a key we actually offered (available_fields), with
        // numeric in-range fractions. Sanitise align to L/C/R; preserve an optional numeric
        // confidence and element_type for the editor's gating/cross-checks.
        $validkeys = [];
        foreach ($availablefields as $af) {
            if (isset($af['key'])) {
                $validkeys[(string) $af['key']] = true;
            }
        }
        $clean = [];
        foreach ($data['fields'] as $f) {
            if (!is_array($f) || !isset($f['key']) || empty($validkeys[(string) $f['key']])) {
                continue;
            }
            if (!isset($f['x_frac'], $f['y_frac']) || !is_numeric($f['x_frac']) || !is_numeric($f['y_frac'])) {
                continue;
            }
            $rec = [
                'key'    => (string) $f['key'],
                'x_frac' => min(1.0, max(0.0, (float) $f['x_frac'])),
                'y_frac' => min(1.0, max(0.0, (float) $f['y_frac'])),
            ];
            if (isset($f['w_frac']) && is_numeric($f['w_frac'])) {
                $rec['w_frac'] = min(1.0, max(0.0, (float) $f['w_frac']));
            }
            if (isset($f['h_frac']) && is_numeric($f['h_frac'])) {
                $rec['h_frac'] = min(1.0, max(0.0, (float) $f['h_frac']));
            }
            if (isset($f['align']) && in_array($f['align'], ['L', 'C', 'R'], true)) {
                $rec['align'] = $f['align'];
            }
            if (isset($f['confidence']) && is_numeric($f['confidence'])) {
                $rec['confidence'] = (float) $f['confidence'];
            }
            if (isset($f['element_type']) && is_string($f['element_type'])) {
                $rec['element_type'] = $f['element_type'];
            }
            $clean[] = $rec;
        }
        $result = [
            'ok'      => true,
            'fields'  => $clean,
            'credits' => isset($data['creditsRemaining']) ? (int) $data['creditsRemaining'] : null,
            'error'   => '',
        ];
        // Pass through the platform's detected SOURCE orientation, if it reports one, so the
        // editor can warn when the image orientation disagrees with the template.
        if (isset($data['detected_orientation']) && in_array($data['detected_orientation'], ['P', 'L'], true)) {
            $result['detected_orientation'] = $data['detected_orientation'];
        }
        return $result;
    }
    $err = (is_array($data) && !empty($data['error']))
        ? (string) $data['error']
        : get_string('lib_autodesign_failed', 'local_rtocompliance', $code);
    return [
        'ok'      => false,
        'fields'  => [],
        'credits' => (is_array($data) && isset($data['creditsRemaining'])) ? (int) $data['creditsRemaining'] : null,
        'error'   => $err,
    ];
}
