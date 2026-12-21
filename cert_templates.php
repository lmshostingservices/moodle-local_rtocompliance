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
 * RTO Compliance plugin — cert_templates.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// CERT-TEMPLATE-BUILDER (v4.2.40) — list page.
//
// Per-cert-type table view of every template (draft, approved, archived).
// Each row exposes the appropriate status-transition buttons.  Activating
// a template immediately swaps it in for new certificate issuance — see
// classes/cert_template.php::activate() and lib.php render dispatch.
//
// v5.9.327 CERT-PAGE-OVERHAUL:
// - Orientation picker on create form (Portrait / Landscape, smart JS default).
// - Quick-setup banner: when any cert type has no active template, a prominent
// one-click "Seed starter templates" button creates and activates the ASQA
// default templates for those types only — does not touch existing ones.
// - Live preview panel: tabbed PDF previews rendered via cert_test.php using
// current RTO Settings and sample data, loaded on demand per tab click.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_rtocompliance\cert_template;

admin_externalpage_setup('local_rtocompliance_cert_templates');
require_login();
require_capability('local/rtocompliance:managecerttemplates', context_system::instance());

$action       = optional_param('action', '', PARAM_ALPHA);
$certtypenew = optional_param('certtype', '', PARAM_ALPHA);
$namenew     = trim(optional_param('name', '', PARAM_TEXT));
// Version 4.3.0 CERT-TEMPLATE-AUDIENCES — optional audience pin at create time.
$audiencenew      = optional_param('audience', 'default', PARAM_ALPHANUMEXT);
$audiencelabelnew = trim(optional_param('audiencelabel', '', PARAM_TEXT));
// Version 5.9.327 — orientation at create time.
$orientationnew   = optional_param('orientation', '', PARAM_ALPHA);
if ($orientationnew !== 'P' && $orientationnew !== 'L') {
    $orientationnew = '';
}

// ── "Seed" action — one-click starter template seeding ─────────────────────
// Creates and activates the ASQA default template(s) for any cert type that
// currently has NO active approved template.  Existing templates are untouched.
if ($action === 'seed' && data_submitted() && confirm_sesskey()) {
    $seeded = 0;
    foreach (['testamur', 'statement', 'record', 'completion'] as $ct) {
        // Skip if an active approved template already exists for this type.
        if (cert_template::get_active_template($ct)) {
            continue;
        }
        $defaultorientation = cert_template::default_orientation($ct);
        $now = time();
        foreach (['L', 'P'] as $orientation) {
            $design = cert_template::build_starter_design($ct, $orientation);
            $isactive = ($orientation === $defaultorientation) ? 1 : 0;
            $rec = (object) [
                'name'         => get_string('cte_defaultname_' . $ct . '_' . strtolower($orientation), 'local_rtocompliance'),
                'certtype'     => $ct,
                'audience'     => 'default',
                'audiencelabel' => null,
                'status'       => 'approved',
                'isactive'     => $isactive,
                'designjson'   => json_encode($design, JSON_UNESCAPED_SLASHES),
                'createdby'    => 0,
                'approvedby'   => 0,
                'timeapproved' => $now,
                'timecreated'  => $now,
                'timemodified' => $now,
            ];
            $DB->insert_record('local_rtocompliance_certtmpl', $rec);
            if ($isactive) {
                $seeded++;
            }
        }
    }
    $msg = $seeded > 0
        ? get_string('cert_template_seed_ok', 'local_rtocompliance', $seeded)
        : get_string('cert_template_seed_none', 'local_rtocompliance');
    redirect(
        new moodle_url('/local/rtocompliance/cert_templates.php'),
        $msg,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── "Create" form submit (POST + sesskey) ──────────────────────────────────
if ($action === 'create' && data_submitted() && confirm_sesskey()) {
    if (!in_array($certtypenew, cert_template::CERT_TYPES, true) || $namenew === '') {
        redirect(
            new moodle_url('/local/rtocompliance/cert_templates.php'),
            get_string('cert_template_action_err_notallowed', 'local_rtocompliance'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $newid = cert_template::create(
        $certtypenew,
        $namenew,
        $audiencenew,
        $audiencelabelnew !== '' ? $audiencelabelnew : null,
        $orientationnew !== '' ? $orientationnew : null
    );
    redirect(
        new moodle_url('/local/rtocompliance/cert_template_edit.php', ['id' => $newid]),
        get_string('cert_template_action_ok_saved', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// ── Active-template status (for seed banner + preview tabs) ───────────────
$activebytype = [];
foreach (cert_template::CERT_TYPES as $ct) {
    $activebytype[$ct] = cert_template::get_active_template($ct);
}
$anymissingactive = in_array(null, $activebytype, true);

$PAGE->set_title(get_string('cert_templates', 'local_rtocompliance'));
$PAGE->set_heading(get_string('cert_templates', 'local_rtocompliance'));
$PAGE->set_url(new moodle_url('/local/rtocompliance/cert_templates.php'));

$PAGE->add_body_class('path-local-rtocompliance'); // Version 5.9.445: scoped CSS needs this on admin_externalpage pages.

$data = [
    'intro' => get_string('cert_templates_desc', 'local_rtocompliance'),
    'sesskey' => sesskey(),
    'formurl' => (new moodle_url('/local/rtocompliance/cert_templates.php'))->out(false),
];

// ── BRANDING STATUS NOTICE ─────────────────────────────────────────────────
// Uses the shared helper so this check stays consistent with cert_template_edit.php.
// Shows a single compact warning when any core branding asset is missing so the
// admin knows to upload them before activating a template.
$brandingstatus = local_rtocompliance_get_branding_status();
$brandingmissing = array_values(array_filter(
    [
        !$brandingstatus['logo'] ? get_string('cte_list_brand_logo', 'local_rtocompliance') : null,
        !$brandingstatus['signature'] ? get_string('cte_list_brand_signature', 'local_rtocompliance') : null,
        !$brandingstatus['seal'] ? get_string('cte_list_brand_seal', 'local_rtocompliance') : null,
        !$brandingstatus['nrt_override'] ? get_string('cte_list_brand_nrt', 'local_rtocompliance') : null,
        !$brandingstatus['signatory'] ? get_string('cte_list_brand_signatory', 'local_rtocompliance') : null,
    ]
));
$data['brandingmissing'] = !empty($brandingmissing);
$data['brandingitems'] = array_map(fn($item) => ['label' => $item], $brandingmissing);
$data['settingsurl'] = (new moodle_url('/admin/settings.php', ['section' => 'local_rtocompliance_settings']))->out(false);
unset($brandingstatus, $brandingmissing);

// ── QUICK-SETUP BANNER ─────────────────────────────────────────────────────
// Show when any cert type has no active approved template. Certificates of
// those types will fall back to the legacy TCPDF layout (still ASQA-compliant)
// but won't use custom branding or the drag-and-drop template builder.
$data['anymissingactive'] = $anymissingactive;
if ($anymissingactive) {
    $missingtypes = [];
    foreach (cert_template::CERT_TYPES as $ct) {
        if (!$activebytype[$ct]) {
            $missingtypes[] = html_writer::tag(
                'strong',
                get_string('cert_template_certtype_' . $ct, 'local_rtocompliance')
            );
        }
    }
    $data['seeddesc'] = get_string(
        'cte_list_seeddesc',
        'local_rtocompliance',
        (object) [
            'desc' => get_string('cert_template_seed_desc', 'local_rtocompliance'),
            'types' => implode(', ', $missingtypes),
        ]
    );
    $data['seedconfirm'] = get_string('cert_template_seed_confirm', 'local_rtocompliance');
}

// ── LIVE PREVIEW PANEL ─────────────────────────────────────────────────────
// Tabbed panel showing a sample PDF for each cert type rendered with current
// RTO Settings. PDFs are loaded on-demand when the admin clicks a tab — not
// auto-loaded on page render (avoids 4× PDF renders on every page load).
$certtypeicons = [
    'testamur'   => '📜',
    'statement'  => '📄',
    'record'     => '📋',
    'completion' => '🎓',
];
// Version 5.9.365 PREVIEW-ORIENTATION-FIX: '' (auto) so the preview renders the ACTIVE
// template in ITS OWN orientation instead of forcing a rotate+rescale of every field.
// CERT-ORIENTATION-FILTER (v6.2.6): when the RTO has restricted itself to a SINGLE
// orientation in Certificate Settings, force the preview into that orientation so the
// first thing shown on this page matches what they issue. Both allowed = '' (auto).
$allowedorients = local_rtocompliance_cert_allowed_orientations();
$previeworient  = (count($allowedorients) === 1) ? $allowedorients[0] : '';
$data['tabs'] = [];
$first = true;
foreach (cert_template::CERT_TYPES as $ct) {
    $data['tabs'][] = [
        'certtype' => $ct,
        'first' => $first,
        'orient' => $previeworient,
        'icon' => $certtypeicons[$ct] ?? '',
        'label' => get_string('cert_template_certtype_' . $ct, 'local_rtocompliance'),
        'active' => !empty($activebytype[$ct]),
    ];
    $first = false;
}

// Preview JS — on tab click: set iframe src to cert_test.php with sesskey.
$PAGE->requires->js_call_amd('local_rtocompliance/pages', 'certPreview', [
    (new moodle_url('/local/rtocompliance/cert_test.php'))->out(false),
    get_string('cert_preview_rendering', 'local_rtocompliance'),
    get_string('cert_preview_openfull', 'local_rtocompliance'),
    get_string('js_pages_samplestudent', 'local_rtocompliance'),
]);

// ── CREATE FORM ────────────────────────────────────────────────────────────
$data['certtypes'] = array_map(
    fn($ct) => ['value' => $ct, 'label' => get_string('cert_template_certtype_' . $ct, 'local_rtocompliance')],
    cert_template::CERT_TYPES
);
$data['audiences'] = array_map(
    fn($aud) => [
        'value' => $aud,
        'label' => get_string('cert_template_audience_' . $aud, 'local_rtocompliance'),
        'selected' => ($aud === 'default'),
    ],
    cert_template::AUDIENCES
);

// JS: auto-update orientation select to the ASQA default when cert type changes.
$PAGE->requires->js_call_amd('local_rtocompliance/pages', 'certOrientation', [
    get_string('cert_template_create_orientation_default_l', 'local_rtocompliance'),
    get_string('cert_template_create_orientation_default_p', 'local_rtocompliance'),
]);

// ── TEST CERT QUICK LINK ────────────────────────────────────────────────────
$data['testurl'] = (new moodle_url('/local/rtocompliance/cert_test.php'))->out(false);

// ── TEMPLATE TABLE ─────────────────────────────────────────────────────────
$showarchived = optional_param('showarchived', 0, PARAM_INT);
$templates = cert_template::list_all();

$archivedcount = count(array_filter($templates, fn($t) => $t->status === 'archived'));
if (!$showarchived) {
    $templates = array_values(array_filter($templates, fn($t) => $t->status !== 'archived'));
}

// CERT-ORIENTATION-FILTER (v6.2.6): hide templates whose page orientation the RTO has
// switched off in Certificate Settings, decluttering the list for single-orientation RTOs.
// A template's orientation lives in designjson.page.orientation ('P'|'L'); default 'L' if
// unreadable. Both orientations allowed = no filtering. We count what was hidden so we can
// tell the admin (rather than silently dropping templates they may be looking for).
$orienthiddencount = 0;
if (count($allowedorients) < 2) {
    $before = count($templates);
    $templates = array_values(
        array_filter(
            $templates,
            function ($t) use ($allowedorients) {
                $d = json_decode($t->designjson ?? '', true);
                $o = (is_array($d) && !empty($d['page']['orientation'])) ? $d['page']['orientation'] : 'L';
                return in_array($o, $allowedorients, true);
            }
        )
    );
    $orienthiddencount = $before - count($templates);
}
$data['orientnote'] = '';
if ($orienthiddencount > 0) {
    $only = ($allowedorients[0] === 'P')
        ? get_string('cert_template_page_orientation_p', 'local_rtocompliance')
        : get_string('cert_template_page_orientation_l', 'local_rtocompliance');
    $data['orientnote'] = get_string(
        'cert_orientation_filter_note',
        'local_rtocompliance',
        (object) ['count' => $orienthiddencount, 'orientation' => $only]
    );
}

$pageurl = new moodle_url('/local/rtocompliance/cert_templates.php');
$data['hasarchived'] = ($archivedcount > 0);
if ($archivedcount > 0) {
    $data['toggleurl'] = (new moodle_url($pageurl, ['showarchived' => $showarchived ? 0 : 1]))->out(false);
    $data['toggletext'] = get_string(
        $showarchived ? 'cte_list_hidearchived' : 'cte_list_showarchived',
        'local_rtocompliance',
        $archivedcount
    );
}

$data['hastemplates'] = !empty($templates);
$data['rows'] = [];
$sk2 = sesskey();
foreach ($templates as $t) {
    $audcode = !empty($t->audience) ? $t->audience : 'default';
    $audtext = !empty($t->audiencelabel) ? $t->audiencelabel
        : get_string('cert_template_audience_' . $audcode, 'local_rtocompliance');

    $badges = [];
    $badges[] = [
        'cls' => match ($t->status) {
            'approved' => 'badge bg-success text-white',
            'archived' => 'badge bg-secondary text-white',
            default    => 'badge bg-warning text-dark',
        },
        'text' => get_string('cert_template_status_' . $t->status, 'local_rtocompliance'),
    ];
    if ($t->isactive) {
        $badges[] = [
            'cls' => 'badge bg-primary text-white ml-1',
            'text' => get_string('cert_template_active_badge', 'local_rtocompliance'),
        ];
    }
    if (!empty($t->lastvalidation)) {
        $val  = json_decode($t->lastvalidation, true);
        $errs = is_array($val) ? count($val['errors'] ?? []) : 0;
        $wrns = is_array($val) ? count($val['warnings'] ?? []) : 0;
        if ($errs > 0) {
            $badges[] = [
                'cls' => 'badge bg-danger text-white ml-1',
                'text' => get_string('cte_list_asqaerrors', 'local_rtocompliance', $errs),
            ];
        } else if ($wrns > 0) {
            $badges[] = [
                'cls' => 'badge bg-warning text-dark ml-1',
                'text' => get_string('cte_list_warnings', 'local_rtocompliance', $wrns),
            ];
        } else {
            $badges[] = [
                'cls' => 'badge bg-success text-white ml-1',
                'text' => get_string('cte_list_asqaok', 'local_rtocompliance'),
            ];
        }
    }

    // Actions.
    $mkaction = function (
        string $act,
        string $label,
        string $btnclass,
        ?string $confirm = null,
        ?string $title = null
    ) use (
        $t,
        $sk2
    ) {
        $url = new moodle_url(
            '/local/rtocompliance/cert_template_action.php',
            [
                'action' => $act, 'id' => $t->id, 'sesskey' => $sk2,
            ]
        );
        return [
            'url' => $url->out(false),
            'label' => $label,
            'cls' => 'btn btn-sm ' . $btnclass . ' mr-1 mb-1',
            'title' => $title ?? '',
            'confirm' => $confirm ?? '',
        ];
    };

    $actions = [];
    $actions[] = [
        'url' => (new moodle_url('/local/rtocompliance/cert_template_edit.php', ['id' => $t->id]))->out(false),
        'label' => get_string('cert_template_edit_btn', 'local_rtocompliance'),
        'cls' => 'btn btn-sm btn-outline-primary mr-1 mb-1',
        'title' => get_string('cte_list_t_edit', 'local_rtocompliance'),
        'confirm' => '',
    ];
    $actions[] = [
        'url' => (new moodle_url('/local/rtocompliance/cert_template_preview.php', ['id' => $t->id]))->out(false),
        'label' => get_string('cert_template_preview_btn', 'local_rtocompliance'),
        'cls' => 'btn btn-sm btn-outline-secondary mr-1 mb-1',
        'title' => get_string('cte_list_t_preview', 'local_rtocompliance'),
        'confirm' => '',
        'newtab' => true,
    ];

    if ($t->status === 'draft') {
        $actions[] = $mkaction(
            'submit',
            get_string('cert_template_submit_btn', 'local_rtocompliance'),
            'btn-success',
            null,
            get_string('cte_list_t_submit', 'local_rtocompliance')
        );
    }
    if ($t->status === 'approved' && !$t->isactive) {
        $actions[] = $mkaction(
            'activate',
            get_string('cert_template_activate_btn', 'local_rtocompliance'),
            'btn-primary',
            get_string('cert_template_confirm_activate', 'local_rtocompliance'),
            get_string('cte_list_t_activate', 'local_rtocompliance')
        );
    }
    // DEACTIVATE (v5.9.408): "Make non-active" button on the currently active
    // template so an admin can turn it off without archiving it.
    if (!empty($t->isactive)) {
        $actions[] = $mkaction(
            'deactivate',
            get_string('cert_template_deactivate_btn', 'local_rtocompliance'),
            'btn-outline-warning',
            get_string('cert_template_confirm_deactivate', 'local_rtocompliance'),
            get_string('cte_list_t_deactivate', 'local_rtocompliance')
        );
    }
    if (in_array($t->status, ['draft', 'approved'], true)) {
        $actions[] = $mkaction(
            'archive',
            get_string('cert_template_archive_btn', 'local_rtocompliance'),
            'btn-outline-secondary',
            get_string('cert_template_confirm_archive', 'local_rtocompliance'),
            get_string('cte_list_t_archive', 'local_rtocompliance')
        );
    }
    $actions[] = $mkaction(
        'duplicate',
        get_string('cert_template_duplicate_btn', 'local_rtocompliance'),
        'btn-outline-secondary',
        null,
        get_string('cte_list_t_duplicate', 'local_rtocompliance')
    );
    $actions[] = $mkaction(
        'reset',
        get_string('cert_template_reset_btn', 'local_rtocompliance'),
        'btn-outline-warning',
        get_string('cert_template_confirm_reset', 'local_rtocompliance'),
        get_string('cte_list_t_reset', 'local_rtocompliance')
    );

    // FORCE-DELETE (v5.9.408): a Delete button on EVERY template row (any
    // status, including the active one) so an admin can clear a template out
    // and regenerate a fresh ASQA starter. Deleting the active template is
    // safe — issuance falls back to the built-in starter until a new template
    // is activated. Extra-strong confirm because it is permanent.
    $actions[] = $mkaction(
        'forcedelete',
        get_string('cert_template_delete_btn', 'local_rtocompliance'),
        'btn-outline-danger',
        get_string($t->isactive ? 'cte_list_confirm_delactive' : 'cte_list_confirm_delete', 'local_rtocompliance'),
        get_string('cte_list_t_delete', 'local_rtocompliance')
    );

    $data['rows'][] = [
        'certtype' => get_string('cert_template_certtype_' . $t->certtype, 'local_rtocompliance'),
        'audience' => format_string($audtext),
        'audcls' => ($audcode === 'default') ? 'badge bg-secondary text-white' : 'badge bg-info text-white',
        'name' => format_string($t->name),
        'badges' => $badges,
        'modified' => userdate($t->timemodified, get_string('strftimedatetimeshort', 'core_langconfig')),
        'actions' => $actions,
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('cert_templates', 'local_rtocompliance'), null, null, 'certificates');
echo local_rtocompliance_page_banner(get_string('cert_templates', 'local_rtocompliance'));
echo $OUTPUT->render_from_template('local_rtocompliance/cert_templates', $data);
echo $OUTPUT->footer();
