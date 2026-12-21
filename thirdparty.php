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
 * RTO Compliance plugin — thirdparty.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_thirdparty');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$PAGE->set_title(get_string('thirdparty', 'local_rtocompliance'));
$PAGE->set_heading(get_string('thirdparty', 'local_rtocompliance'));


$PAGE->add_body_class("path-local-rtocompliance");

$str = function (string $key, $a = null): string {
    return get_string($key, 'local_rtocompliance', $a);
};

// FIX-THIRDPARTY-STATEMENT (v5.9.415): the previous text ("notify ASQA at least 30
// days BEFORE entering") was factually wrong — there is no 30-day advance-notice rule
// for third-party arrangements. Under the 2025 Standards the RTO must have a WRITTEN
// AGREEMENT with the third party and maintain quality oversight/responsibility for
// the training and assessment delivered on its behalf; ASQA is notified of changes
// through the material-change process, not 30 days in advance of each arrangement.
$section = ['notices' => [[
    'noticeclass' => 'warning',
    'noticetitle' => $str('gtp_req_title'),
    'noticetext' => $str('gtp_req_text'),
]]];

$arrangements = [];
if ($DB->get_manager()->table_exists('local_rtocompliance_thirdparty')) {
    $arrangements = $DB->get_records('local_rtocompliance_thirdparty', null, 'agreementstartdate DESC', '*', 0, 50);
}

if ($arrangements) {
    $statusclasses = ['inactive' => 'badge-warning', 'expired' => 'badge-danger', 'terminated' => 'badge-danger'];
    $rows = [];
    foreach ($arrangements as $arr) {
        $statuskey = in_array($arr->status, ['inactive', 'expired', 'terminated'], true) ? $arr->status : 'active';
        $clausesok = ($arr->mandatoryclausesnrtlogo && $arr->mandatoryclausesaqf && $arr->mandatoryclausestransparency);
        $rows[] = ['cells' => [
            ['strong' => true, 'html' => format_string($arr->organisationname)],
            ['text' => ucfirst($arr->arrangementtype)],
            ['text' => userdate($arr->agreementstartdate, '%d %b %Y')],
            ['text' => $arr->agreementenddate ? userdate($arr->agreementenddate, '%d %b %Y') : $str('gtp_ongoing')],
            [
                'badge' => true,
                'badgeclass' => $arr->asqanotified ? 'badge-success' : 'badge-danger',
                'text' => $str($arr->asqanotified ? 'gtp_yes' : 'gtp_no'),
            ],
            [
                'badge' => true,
                'badgeclass' => $clausesok ? 'badge-success' : 'badge-warning',
                'badgetitle' => $str($clausesok ? 'gtp_complete_t' : 'gtp_incomplete_t'),
                'text' => $str($clausesok ? 'gtp_complete' : 'gtp_incomplete'),
            ],
            [
                'badge' => true,
                'badgeclass' => $statusclasses[$arr->status] ?? 'badge-success',
                'badgetitle' => $str('gtp_status_' . $statuskey . '_t'),
                'text' => ucfirst($arr->status),
            ],
            ['links' => [[
                'url' => (new moodle_url('/local/rtocompliance/thirdparty_edit.php', ['id' => $arr->id]))->out(false),
                'label' => get_string('edit'),
                'class' => 'btn btn-sm btn-secondary',
                'linktitle' => $str('gtp_edit_t'),
            ]]],
        ]];
    }
    $headers = [];
    foreach (['org', 'type', 'start', 'end', 'notified', 'clauses', 'status', 'actions'] as $col) {
        $headers[] = ['label' => $str('gtp_th_' . $col), 'title' => $str('gtp_th_' . $col . '_t')];
    }
    $section['table'] = ['tableclass' => 'data-table', 'headers' => $headers, 'rows' => $rows];
} else {
    $section['empty'] = [
        'iconhtml' => $OUTPUT->pix_icon('i/withsubcat', '', 'moodle', ['class' => 'empty-state-icon']),
        'emptytitle' => $str('gtp_empty'),
        'emptytext' => $str('gtp_empty_text'),
        'emptybutton' => [
            'url' => (new moodle_url('/local/rtocompliance/thirdparty_edit.php'))->out(false),
            'label' => $str('gtp_addfirst'),
            'tooltip' => $str('gtp_addfirst_t'),
        ],
    ];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('thirdparty', 'local_rtocompliance'), null, null, 'thirdparty');
echo $OUTPUT->render_from_template('local_rtocompliance/trainers_register_page', [
    'pageheading' => $str('gtp_heading'),
    'addbutton' => [
        'url' => (new moodle_url('/local/rtocompliance/thirdparty_edit.php'))->out(false),
        'label' => $str('gtp_add'),
        'tooltip' => $str('gtp_add_t'),
    ],
    'sections' => [$section],
]);
echo $OUTPUT->footer();
