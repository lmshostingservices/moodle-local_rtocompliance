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
 * RTO Compliance plugin — tas_export.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_rtocompliance_tas');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$context = context_system::instance();

$id = required_param('id', PARAM_INT);
$format = optional_param('format', 'html', PARAM_ALPHA);

$tas = $DB->get_record('local_rtocompliance_tas', ['id' => $id], '*', MUST_EXIST);

$PAGE->set_url(new moodle_url('/local/rtocompliance/tas_export.php', ['id' => $id, 'format' => $format]));
$PAGE->set_pagelayout('print');

/**
 * Format the plain-text content of one TAS export section as HTML.
 *
 * @param string $content plain-text section content
 * @return string HTML
 */
function local_rtocompliance_format_section_content($content) {
    if (empty($content)) {
        return html_writer::tag('em', get_string('tasx_nocontent', 'local_rtocompliance'), ['class' => 'text-muted']);
    }
    return nl2br(htmlspecialchars($content));
}

/**
 * Build a "Label:" heading followed by multi-line field content.
 *
 * @param string $key language string key of the label
 * @param string $value field content
 * @return string
 */
function local_rtocompliance_tas_export_block($key, $value) {
    return get_string($key, 'local_rtocompliance') . "\n" . $value;
}

/**
 * Build the plain-text content of one TAS export section.
 *
 * @param stdClass $tas TAS record
 * @param int $sectionnum section number 1-16
 * @return string plain text
 */
function local_rtocompliance_get_section_content($tas, $sectionnum) {
    $c = 'local_rtocompliance';
    switch ($sectionnum) {
        case 1:
            $content = [];
            $content[] = get_string('tasx_l_qualcode', $c, $tas->qualificationcode);
            $content[] = get_string('tasx_l_qualname', $c, $tas->qualificationname);
            if (!empty($tas->traininggovlink)) {
                $content[] = get_string('tasx_l_tga', $c, $tas->traininggovlink);
            }
            if (!empty($tas->scopedetails)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_scope', $tas->scopedetails);
            }
            return implode("\n\n", $content);
        case 2:
            $content = [];
            if (!empty($tas->targetcohort)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_cohort', $tas->targetcohort);
            }
            if (!empty($tas->entryrequirements)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_entry', $tas->entryrequirements);
            }
            if (!empty($tas->llnrequirements)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_lln', $tas->llnrequirements);
            }
            if (!empty($tas->prerequisites)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_prereq', $tas->prerequisites);
            }
            return implode("\n\n", $content);
        case 3:
            $content = [];
            if (!empty($tas->industryconsultation)) {
                $content[] = $tas->industryconsultation;
            }
            if (!empty($tas->jobroles)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_jobroles', $tas->jobroles);
            }
            return implode("\n\n", $content);
        case 4:
            $content = [];
            if (!empty($tas->deliverymode)) {
                $modedata = $tas->deliverymode;
                if (is_string($modedata) && substr($modedata, 0, 1) === '[') {
                    $modes = json_decode($modedata, true);
                    if (is_array($modes)) {
                        $content[] = get_string('tasx_l_modes', $c, implode(', ', $modes));
                    }
                } else {
                    $modes = [
                        'classroom' => get_string('tase_classroobased', $c),
                        'workplace' => get_string('tase_workplacbased', $c),
                        'online' => get_string('tase_onlinedistance', $c),
                        'blended' => get_string('tase_blendeddelivery', $c),
                        'mixed' => get_string('tase_mixedmode', $c),
                    ];
                    $content[] = get_string('tasx_l_primarymode', $c, $modes[$modedata] ?? $modedata);
                }
            }
            if (!empty($tas->deliverystartdate)) {
                $content[] = get_string('tasx_l_startdate', $c, userdate($tas->deliverystartdate, '%d %B %Y'));
            }
            if (!empty($tas->durationweeks)) {
                $content[] = get_string('tasx_l_duration', $c, $tas->durationweeks);
            }
            if (!empty($tas->nominalhours)) {
                $content[] = get_string('tasx_l_nominal', $c, $tas->nominalhours);
            }
            if (!empty($tas->volumeoflearning)) {
                $content[] = get_string('tasx_l_vol', $c, $tas->volumeoflearning);
            }
            if (!empty($tas->hoursperweek)) {
                $content[] = get_string('tasx_l_hpw', $c, $tas->hoursperweek);
            }
            if (!empty($tas->deliveryschedule)) {
                $content[] = "\n" . local_rtocompliance_tas_export_block('tasx_h_schedule', $tas->deliveryschedule);
            }
            if (!empty($tas->learningbreakdown)) {
                $content[] = "\n" . local_rtocompliance_tas_export_block('tasx_h_breakdown', $tas->learningbreakdown);
            }
            if (!empty($tas->volumejustification)) {
                $content[] = "\n" . local_rtocompliance_tas_export_block('tasx_h_justification', $tas->volumejustification);
            }
            return implode("\n", $content);
        case 5:
            $content = [];
            if (!empty($tas->assessmentmethods)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_methods', $tas->assessmentmethods);
            }
            if (!empty($tas->assessmentmapping)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_mapping', $tas->assessmentmapping);
            }
            if (!empty($tas->validationschedule)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_validation', $tas->validationschedule);
            }
            return implode("\n\n", $content);
        case 6:
            $content = [];
            if (!empty($tas->trainerrequirements)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_trainerreq', $tas->trainerrequirements);
            }
            if (!empty($tas->supervisionarrangements)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_supervision', $tas->supervisionarrangements);
            }
            return implode("\n\n", $content);
        case 7:
            $content = [];
            if (!empty($tas->learningresources)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_resources', $tas->learningresources);
            }
            if (!empty($tas->facilities)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_facilities', $tas->facilities);
            }
            if (!empty($tas->technology)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_technology', $tas->technology);
            }
            return implode("\n\n", $content);
        case 8:
            return $tas->thirdparty ?? '';
        case 9:
            $content = [];
            if (!empty($tas->learnersupport)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_support', $tas->learnersupport);
            }
            if (!empty($tas->accessibility)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_access', $tas->accessibility);
            }
            return implode("\n\n", $content);
        case 10:
            $content = [];
            if (!empty($tas->marketinginfo)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_preenrol', $tas->marketinginfo);
            }
            if (!empty($tas->feesinformation)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_fees', $tas->feesinformation);
            }
            return implode("\n\n", $content);
        case 11:
            $content = [];
            if (!empty($tas->hasworkplacement)) {
                $content[] = get_string('tasx_l_placement_yes', $c);
                if (!empty($tas->placementhours)) {
                    $content[] = get_string('tasx_l_placementhours', $c, $tas->placementhours);
                }
                if (!empty($tas->placementdetails)) {
                    $content[] = local_rtocompliance_tas_export_block('tasx_h_placement', $tas->placementdetails);
                }
            } else {
                $content[] = get_string('tasx_l_placement_no', $c);
            }
            return implode("\n", $content);
        case 12:
            return $tas->transitionplan ?? '';
        case 13:
            return $tas->riskmanagement ?? '';
        case 14:
            return $tas->complaintsprocess ?? '';
        case 15:
            return $tas->continuousimprovement ?? '';
        case 16:
            $content = [];
            $content[] = get_string('tasx_l_docstatus', $c, ucfirst($tas->status ?? 'draft'));
            $content[] = get_string('tasx_l_version', $c, $tas->version ?? '1.0');
            if (!empty($tas->approvedby)) {
                $content[] = get_string('tasx_l_approvedby', $c, $tas->approvedby);
            }
            if (!empty($tas->approvaldate)) {
                $content[] = get_string('tasx_l_approvaldate', $c, userdate($tas->approvaldate, '%d %B %Y'));
            }
            if (!empty($tas->nextreviewdate)) {
                $content[] = get_string('tasx_l_nextreview', $c, userdate($tas->nextreviewdate, '%d %B %Y'));
            }
            if (!empty($tas->revisionnotes)) {
                $content[] = local_rtocompliance_tas_export_block('tasx_h_revision', $tas->revisionnotes);
            }
            return implode("\n", $content);
        default:
            return '';
    }
}

$createdby = '';
if (!empty($tas->createdby)) {
    $creator = $DB->get_record('user', ['id' => $tas->createdby], 'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename');
    if ($creator) {
        $createdby = fullname($creator);
    }
}

$sections = [];
for ($num = 1; $num <= 16; $num++) {
    $sections[] = [
        'num' => $num,
        'sectiontitle' => get_string('tasx_sec' . $num, 'local_rtocompliance'),
        'contenthtml' => local_rtocompliance_format_section_content(local_rtocompliance_get_section_content($tas, $num)),
    ];
}

$status = $tas->status ?? '';
$completeness = (int) ($tas->completeness ?? 0);

$PAGE->set_title(get_string('tasx_pagetitle', 'local_rtocompliance', $tas->qualificationcode));
$PAGE->add_body_class('rtoc-tas-export');
$PAGE->requires->css(new moodle_url('/local/rtocompliance/styles/tas_export.css'));
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_rtocompliance/tas_export', [
    'backurl' => (new moodle_url('/local/rtocompliance/tas.php'))->out(false),
    'subtitle' => $tas->qualificationcode . ' ' . $tas->qualificationname,
    'qualcode' => $tas->qualificationcode,
    'qualname' => $tas->qualificationname,
    'versionlabel' => get_string('tasl_version', 'local_rtocompliance', $tas->version),
    'statusbadge' => ($status === 'approved' || $status === 'published') ? 'success' : ($status === 'review' ? 'info' : 'warning'),
    'statuslabel' => ucfirst($status),
    'completelabel' => get_string('tasl_percent', 'local_rtocompliance', $tas->completeness ?? 0),
    'completeness' => $completeness,
    'createdby' => $createdby ?: get_string('tasx_unknown', 'local_rtocompliance'),
    'created' => userdate($tas->timecreated, '%d %B %Y'),
    'modified' => userdate($tas->timemodified, '%d %B %Y'),
    'sections' => $sections,
    'generated' => get_string(
        'tasx_generated',
        'local_rtocompliance',
        userdate(time(), get_string('tasx_generated_format', 'local_rtocompliance'))
    ),
]);
echo $OUTPUT->footer();
