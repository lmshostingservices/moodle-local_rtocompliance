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
 * RTO Compliance plugin — tas_consultation.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/formslib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_tas');
// ACCESS (v6.3.8): admin_externalpage_setup() above already enforces the capability this
// page is registered with in settings.php. Stating it explicitly keeps the requirement
// visible in this file instead of only in the settings registration — same check, no cost.
require_capability('local/rtocompliance:manage', context_system::instance());
require_login();
$context = context_system::instance();

$tasid = required_param('tasid', PARAM_INT);
$editid = optional_param('editid', 0, PARAM_INT);
$addnew = optional_param('addnew', 0, PARAM_INT);
$deleteid = optional_param('deleteid', 0, PARAM_INT);
$generatetemplate = optional_param('generatetemplate', 0, PARAM_INT);

$tas = $DB->get_record('local_rtocompliance_tas', ['id' => $tasid], '*', MUST_EXIST);

// FIX-MAY5-ADDNEW-URL (v4.4.45): include addnew and editid in PAGE URL so
// qualified_me() returns the correct action URL for the Moodle form — prevents
// the URL query string from losing addnew=1 on installs with aggressive URL
// rewriting or reverse-proxy configurations.
$PAGE->set_url(
    new moodle_url(
        '/local/rtocompliance/tas_consultation.php',
        [
            'tasid'  => $tasid,
            'addnew' => $addnew,
            'editid' => $editid,
        ]
    )
);
$PAGE->set_title(get_string('tasc_pagetitle', 'local_rtocompliance', $tas->qualificationcode));
$PAGE->navbar->add(get_string('tas', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/tas.php'));
$PAGE->navbar->add(get_string('tase_edittas', 'local_rtocompliance'), new moodle_url('/local/rtocompliance/tas_edit.php', ['id' => $tasid]));
$PAGE->navbar->add(get_string('tasc_navbar', 'local_rtocompliance'));

$tablename = 'local_rtocompliance_tas_consult';

if ($deleteid && confirm_sesskey()) {
    $fs = get_file_storage();
    $fs->delete_area_files($context->id, 'local_rtocompliance', 'consultation_evidence', $deleteid);
    $DB->delete_records($tablename, ['id' => $deleteid, 'tasid' => $tasid]);
    $remaining = $DB->get_records($tablename, ['tasid' => $tasid], 'consultationdate DESC');
    $narrative = local_rtocompliance_generate_consultation_narrative($tas, $remaining);
    $DB->set_field('local_rtocompliance_tas', 'industryconsultation', $narrative, ['id' => $tasid]);
    redirect(
        new moodle_url('/local/rtocompliance/tas_consultation.php', ['tasid' => $tasid]),
        get_string('tasc_deleted', 'local_rtocompliance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($generatetemplate) {
    $safecode = preg_replace('/[^A-Za-z0-9_\-]/', '_', $tas->qualificationcode);
    $filename = 'Industry_Consultation_Log_' . $safecode . '.docx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $qualtitle = $tas->qualificationname ?: $tas->qualificationcode;
    $qualcode = $tas->qualificationcode;

    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $rels = $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
        . '</Relationships>';

    $wordrels = $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $contenttypes = $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
        . '</Types>';

    $styles = $xml . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:pPr><w:spacing w:after="120"/></w:pPr><w:rPr><w:b/><w:sz w:val="28"/></w:rPr></w:style>'
        . '<w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:pPr><w:spacing w:after="80"/></w:pPr><w:rPr><w:b/><w:sz w:val="24"/></w:rPr></w:style>'
        . '<w:style w:type="table" w:styleId="TableGrid"><w:name w:val="Table Grid"/><w:tblPr><w:tblBorders>'
        . '<w:top w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
        . '<w:left w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
        . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
        . '<w:right w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
        . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
        . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
        . '</w:tblBorders></w:tblPr></w:style>'
        . '</w:styles>';

    $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    $body = '';
    $body .= '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>'
        . htmlspecialchars(get_string('tasc_doc_title', 'local_rtocompliance')) . '</w:t></w:r></w:p>';
    $body .= '<w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr><w:r><w:t>' . htmlspecialchars($qualcode . ' - ' . $qualtitle) . '</w:t></w:r></w:p>';
    $body .= '<w:p><w:r><w:t> </w:t></w:r></w:p>';

    $headers = [];
    foreach (['date', 'org', 'rep', 'role', 'contact', 'method', 'feedback', 'impacttraining', 'impactassessment'] as $hkey) {
        $headers[] = get_string('tasc_doc_h_' . $hkey, 'local_rtocompliance');
    }

    $methods = [];
    foreach (['meetings', 'email', 'informal', 'trainer', 'review'] as $mkey) {
        $methods[] = get_string('tasc_doc_m_' . $mkey, 'local_rtocompliance');
    }

    $body .= '<w:tbl><w:tblPr><w:tblStyle w:val="TableGrid"/><w:tblW w:w="0" w:type="auto"/></w:tblPr>';
    $body .= '<w:tr>';
    foreach ($headers as $h) {
        $body .= '<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="D9E2F3"/></w:tcPr>'
            . '<w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="18"/></w:rPr>'
            . '<w:t>' . htmlspecialchars($h) . '</w:t></w:r></w:p></w:tc>';
    }
    $body .= '</w:tr>';

    $methodcellxml = '<w:tc>';
    $methodcellxml .= '<w:p><w:r><w:rPr><w:b/><w:sz w:val="16"/></w:rPr><w:t>'
        . htmlspecialchars(get_string('tasc_doc_select', 'local_rtocompliance')) . '</w:t></w:r></w:p>';
    foreach ($methods as $m) {
        $methodcellxml .= '<w:p><w:pPr><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/></w:rPr>'
            . '<w:t xml:space="preserve">- ' . htmlspecialchars($m) . '</w:t></w:r></w:p>';
    }
    $methodcellxml .= '</w:tc>';

    for ($i = 0; $i < 5; $i++) {
        $body .= '<w:tr>';
        foreach ($headers as $idx => $h) {
            if ($idx === 5) {
                $body .= $methodcellxml;
            } else {
                $body .= '<w:tc><w:p><w:r><w:rPr><w:sz w:val="18"/></w:rPr><w:t> </w:t></w:r></w:p></w:tc>';
            }
        }
        $body .= '</w:tr>';
    }
    $body .= '</w:tbl>';

    $body .= '<w:p><w:r><w:t> </w:t></w:r></w:p>';
    $body .= '<w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr><w:r><w:t>'
        . htmlspecialchars(get_string('tasc_doc_summary', 'local_rtocompliance')) . '</w:t></w:r></w:p>';
    // TAS-NO-FABRICATION (v6.2.39): do NOT pre-write an industry "finding" before any
    // consultation has happened — that put fabricated consensus into a compliance document.
    // Prompt the RTO to record only the feedback actually received.
    $body .= '<w:p><w:r><w:rPr><w:sz w:val="20"/></w:rPr><w:t xml:space="preserve">'
        . htmlspecialchars(get_string('tasc_doc_summary_text', 'local_rtocompliance', $qualcode . ' ' . $qualtitle))
        . '</w:t></w:r></w:p>';
    $body .= '<w:p><w:r><w:rPr><w:sz w:val="20"/></w:rPr><w:t xml:space="preserve">'
        . htmlspecialchars(get_string('tasc_doc_summary_ph', 'local_rtocompliance'))
        . '</w:t></w:r></w:p>';

    $body .= '<w:p><w:r><w:t> </w:t></w:r></w:p>';
    $body .= '<w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr><w:r><w:t>'
        . htmlspecialchars(get_string('tasc_doc_ongoing', 'local_rtocompliance')) . '</w:t></w:r></w:p>';
    $body .= '<w:p><w:r><w:rPr><w:sz w:val="20"/></w:rPr><w:t xml:space="preserve">'
        . htmlspecialchars(get_string('tasc_doc_ongoing_text', 'local_rtocompliance'))
        . '</w:t></w:r></w:p>';

    $body .= '<w:p><w:r><w:t> </w:t></w:r></w:p>';
    $nextheaders = [
        get_string('tasc_doc_h_date', 'local_rtocompliance'),
        get_string('tasc_doc_h_withwhom', 'local_rtocompliance'),
        get_string('tasc_doc_h_purpose', 'local_rtocompliance'),
        get_string('tasc_doc_h_outcome', 'local_rtocompliance'),
    ];
    $body .= '<w:tbl><w:tblPr><w:tblStyle w:val="TableGrid"/><w:tblW w:w="0" w:type="auto"/></w:tblPr>';
    $body .= '<w:tr>';
    foreach ($nextheaders as $h) {
        $body .= '<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="D9E2F3"/></w:tcPr>'
            . '<w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="20"/></w:rPr>'
            . '<w:t>' . htmlspecialchars($h) . '</w:t></w:r></w:p></w:tc>';
    }
    $body .= '</w:tr>';
    for ($i = 0; $i < 4; $i++) {
        $body .= '<w:tr>';
        foreach ($nextheaders as $h) {
            $body .= '<w:tc><w:p><w:r><w:t> </w:t></w:r></w:p></w:tc>';
        }
        $body .= '</w:tr>';
    }
    $body .= '</w:tbl>';

    $document = $xml . '<w:document ' . $ns . '><w:body>' . $body . '</w:body></w:document>';

    $tmpfile = make_request_directory() . '/consultation.docx';
    $zip = new ZipArchive();
    $zip->open($tmpfile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', $contenttypes);
    $zip->addFromString('_rels/.rels', $rels);
    $zip->addFromString('word/_rels/document.xml.rels', $wordrels);
    $zip->addFromString('word/document.xml', $document);
    $zip->addFromString('word/styles.xml', $styles);
    $zip->close();

    @ob_end_clean();
    readfile($tmpfile);
    unlink($tmpfile);
    exit;
}

$consultationmethods = [
    '' => get_string('tasc_selectmethod', 'local_rtocompliance'),
    'meeting' => get_string('tasc_meetingworkplacsupervism', 'local_rtocompliance'),
    'email' => get_string('tasc_emailconsultaindustryrep', 'local_rtocompliance'),
    'informal' => get_string('tasc_informaldiscussiindustry', 'local_rtocompliance'),
    'trainer' => get_string('tasc_trainerdiscussiindustrys', 'local_rtocompliance'),
    'review' => get_string('tasc_reviewworkplacdocumentpr', 'local_rtocompliance'),
    'advisory' => get_string('tasc_industryadvisorycommitte', 'local_rtocompliance'),
    'site_visit' => get_string('tasc_sitevisitworkplacobserva', 'local_rtocompliance'),
    'survey' => get_string('tasc_industrysurveyquestion', 'local_rtocompliance'),
    'other' => get_string('tasc_other', 'local_rtocompliance'),
];

class consultation_form extends moodleform {
    protected function definition() {
        $mform = $this->_form;
        $entry = $this->_customdata['entry'] ?? null;
        $tasid = $this->_customdata['tasid'];
        $methods = $this->_customdata['methods'];

        $mform->addElement('hidden', 'editid');
        $mform->setType('editid', PARAM_INT);

        $mform->addElement('hidden', 'tasid', $tasid);
        $mform->setType('tasid', PARAM_INT);

        // FIX-MAY5-ADDNEW-HIDDEN (v4.4.45): embed addnew in the POST body so
        // the value reaches optional_param('addnew') even when reverse proxies
        // strip query strings from POST requests, ensuring $form guard evaluates
        // correctly and get_data() is not silently discarded.
        $mform->addElement('hidden', 'addnew', $this->_customdata['addnew'] ?? 0);
        $mform->setType('addnew', PARAM_INT);

        $mform->addElement('text', 'participantname', get_string('tasc_industryrepresenname', 'local_rtocompliance'), ['size' => 50]);
        $mform->setType('participantname', PARAM_TEXT);
        $mform->addRule('participantname', get_string('required'), 'required', null, 'client');

        $mform->addElement('text', 'participantorg', get_string('tasc_th_org', 'local_rtocompliance'), ['size' => 50]);
        $mform->setType('participantorg', PARAM_TEXT);

        $mform->addElement('text', 'participantrole', get_string('tasc_roleposition', 'local_rtocompliance'), ['size' => 50]);
        $mform->setType('participantrole', PARAM_TEXT);

        $mform->addElement('text', 'contactdetails', get_string('tasc_contactdetails', 'local_rtocompliance'), ['size' => 50, 'placeholder' => get_string('tasc_emailphone', 'local_rtocompliance')]);
        $mform->setType('contactdetails', PARAM_TEXT);

        $mform->addElement('select', 'consultationmethod', get_string('tasc_consultamethod', 'local_rtocompliance'), $methods);
        $mform->addRule('consultationmethod', get_string('required'), 'required', null, 'client');

        $mform->addElement('date_selector', 'consultationdate', get_string('tasc_consultadate', 'local_rtocompliance'));

        $feedbackoptions = [
            'critical_thinking'   => get_string('tasc_criticalthinkingproblems', 'local_rtocompliance'),
            'digital_tools'       => get_string('tasc_digitaltoolstechnoloskil', 'local_rtocompliance'),
            'communication'       => get_string('tasc_communicinterperskills', 'local_rtocompliance'),
            'time_management'     => get_string('tasc_timemanagemeprioriti', 'local_rtocompliance'),
            'workplace_realism'   => get_string('tasc_workplacrealismpracticaa', 'local_rtocompliance'),
            'compliance'          => get_string('tasc_regulatocomplianworkplac', 'local_rtocompliance'),
            'customer_service'    => get_string('tasc_customerserviceclientint', 'local_rtocompliance'),
            'teamwork'            => get_string('tasc_teamworkcollabor', 'local_rtocompliance'),
            'professionalism'     => get_string('tasc_professiethicalconduct', 'local_rtocompliance'),
            'leadership'          => get_string('tasc_leadershdecisionmaking', 'local_rtocompliance'),
        ];
        // BUG-TAS-OVERLAP-2 (v4.2.21): The original helper used a fixed-height
        // <select multiple size="5"> listbox.  On the EDIT view the surrounding
        // Moodle form-control wrapper applies a narrower width than on ADD, and the
        // listbox+button row escaped the column boundary, visually overlapping the
        // action buttons below.  Replaced with a flex-wrap checkbox grid that has
        // NO fixed height and can never overflow its parent — same UX (tick boxes,
        // click "Add Selected" to copy into the textarea), more robust layout.
        $feedbackselect = local_rtocompliance_render_quickadd_helper(
            'rtoc-feedback-grid',
            'id_feedback',
            get_string('tasc_quickaddfeedbackcategori', 'local_rtocompliance'),
            $feedbackoptions
        );
        // BUG-TAS-OVERLAP-3 (v4.2.23): use 'html' raw insertion instead of 'static'
        // so Moodle does NOT wrap the helper in a .fitem/.felement form-row that
        // visually clipped/constrained its height on the EDIT view, causing the
        // checkbox rows to overlap the next field's label.
        $mform->addElement('html', $feedbackselect);

        // FIX-RTO-TESTER-FEEDBACK-MAY1 #6: add AI Generate button beneath each
        // of the three free-text consultation boxes (feedback, impacttraining,
        // impactassessment) — wired to ajax.php new contexttypes.
        $mform->addElement('textarea', 'feedback', get_string('tasc_th_feedback', 'local_rtocompliance'), ['rows' => 3, 'cols' => 60, 'placeholder' => get_string('tasc_whatkeyfeedbackwas', 'local_rtocompliance')]);
        $mform->setType('feedback', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'static',
            'feedbackaihelp',
            '',
            html_writer::div(
                html_writer::tag(
                    'button',
                    '<i class="fa fa-magic" aria-hidden="true"></i> ' . get_string('tasc_ai_feedback', 'local_rtocompliance'),
                    [
                        'type' => 'button',
                        'id' => 'rtoc-ai-consult-feedback',
                        'class' => 'btn btn-primary',
                        'title' => get_string('tasc_ai_feedback_t', 'local_rtocompliance'),
                        'data-target' => 'id_feedback',
                        'data-context' => 'consult_feedback',
                    ]
                ) .
                html_writer::span('', 'rtoc-ai-status', ['id' => 'rtoc-ai-consult-feedback-status']) .
                html_writer::tag('small', get_string('tasc_ai_feedback_hint', 'local_rtocompliance'), ['class' => 'rtoc-ai-hint d-block mt-1 text-muted']),
                'rtoc-ai-box'
            )
        );

        $trainingoptions = [
            'scenario_based'   => get_string('tasc_scenariobasedlearningcas', 'local_rtocompliance'),
            'practical_tasks'  => get_string('tasc_increasepracticataskswor', 'local_rtocompliance'),
            'digital_integration' => get_string('tasc_digitaltoolintegratdeliv', 'local_rtocompliance'),
            'problem_solving'  => get_string('tasc_problemsolvingactiviticr', 'local_rtocompliance'),
            'time_simulation'  => get_string('tasc_timepressureprioritisimu', 'local_rtocompliance'),
            'guest_speakers'   => get_string('tasc_industryguestspeakerssit', 'local_rtocompliance'),
            'contextualised'   => get_string('tasc_contextudeliveryindustry', 'local_rtocompliance'),
            'workplace_proj'   => get_string('tasc_workplacprojectsjobactiv', 'local_rtocompliance'),
            'coaching'         => get_string('tasc_coachingmentorinindustry', 'local_rtocompliance'),
            'flipped'          => get_string('tasc_flippedclassrooselfdirec', 'local_rtocompliance'),
        ];
        // BUG-TAS-OVERLAP-2 (v4.2.21): see feedback helper above for rationale.
        $trainingselect = local_rtocompliance_render_quickadd_helper(
            'rtoc-training-grid',
            'id_impacttraining',
            get_string('tasc_quickaddtrainingdelivery', 'local_rtocompliance'),
            $trainingoptions
        );
        // BUG-TAS-OVERLAP-3 (v4.2.23): see feedback helper above for rationale.
        $mform->addElement('html', $trainingselect);

        $mform->addElement('textarea', 'impacttraining', get_string('tasc_impacttrainingdelivery', 'local_rtocompliance'), ['rows' => 3, 'cols' => 60, 'placeholder' => get_string('tasc_howhasfeedbackbeen2', 'local_rtocompliance')]);
        $mform->setType('impacttraining', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'static',
            'impacttrainingaihelp',
            '',
            html_writer::div(
                html_writer::tag(
                    'button',
                    '<i class="fa fa-magic" aria-hidden="true"></i> ' . get_string('tasc_ai_training', 'local_rtocompliance'),
                    [
                        'type' => 'button',
                        'id' => 'rtoc-ai-consult-training',
                        'class' => 'btn btn-primary',
                        'title' => get_string('tasc_ai_training_t', 'local_rtocompliance'),
                        'data-target' => 'id_impacttraining',
                        'data-context' => 'consult_impact_training',
                    ]
                ) .
                html_writer::span('', 'rtoc-ai-status', ['id' => 'rtoc-ai-consult-training-status']) .
                html_writer::tag('small', get_string('tasc_ai_training_hint', 'local_rtocompliance'), ['class' => 'rtoc-ai-hint d-block mt-1 text-muted']),
                'rtoc-ai-box'
            )
        );

        $assessmentoptions = [
            'authentic'      => get_string('tasc_moreauthentiworkplacbase', 'local_rtocompliance'),
            'portfolio'      => get_string('tasc_portfolievidenceworkplac', 'local_rtocompliance'),
            'observation'    => get_string('tasc_observatdemonstrworkplac', 'local_rtocompliance'),
            'third_party'    => get_string('tasc_thirdpartysuperviseviden', 'local_rtocompliance'),
            'rpl'            => get_string('tasc_recognitpriorlearningpat', 'local_rtocompliance'),
            'timed'          => get_string('tasc_timedrealistiworkplacass', 'local_rtocompliance'),
            'digital_tools2' => get_string('tasc_digitaltoolproficieasses', 'local_rtocompliance'),
            'feedback'       => get_string('tasc_structurassessorfeedback', 'local_rtocompliance'),
        ];
        // BUG-TAS-OVERLAP-2 (v4.2.21): see feedback helper above for rationale.
        $assessmentselect = local_rtocompliance_render_quickadd_helper(
            'rtoc-assessment-grid',
            'id_impactassessment',
            get_string('tasc_quickaddassessmedesign', 'local_rtocompliance'),
            $assessmentoptions
        );
        // BUG-TAS-OVERLAP-3 (v4.2.23): see feedback helper above for rationale.
        $mform->addElement('html', $assessmentselect);

        $mform->addElement('textarea', 'impactassessment', get_string('tasc_impactassessmedesign', 'local_rtocompliance'), ['rows' => 3, 'cols' => 60, 'placeholder' => get_string('tasc_howhasfeedbackbeen', 'local_rtocompliance')]);
        $mform->setType('impactassessment', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()
        $mform->addElement(
            'static',
            'impactassessmentaihelp',
            '',
            html_writer::div(
                html_writer::tag(
                    'button',
                    '<i class="fa fa-magic" aria-hidden="true"></i> ' . get_string('tasc_ai_assessment', 'local_rtocompliance'),
                    [
                        'type' => 'button',
                        'id' => 'rtoc-ai-consult-assessment',
                        'class' => 'btn btn-primary',
                        'title' => get_string('tasc_ai_assessment_t', 'local_rtocompliance'),
                        'data-target' => 'id_impactassessment',
                        'data-context' => 'consult_impact_assessment',
                    ]
                ) .
                html_writer::span('', 'rtoc-ai-status', ['id' => 'rtoc-ai-consult-assessment-status']) .
                html_writer::tag('small', get_string('tasc_ai_assessment_hint', 'local_rtocompliance'), ['class' => 'rtoc-ai-hint d-block mt-1 text-muted']),
                'rtoc-ai-box'
            )
        );

        $mform->addElement('date_selector', 'nextmeetingdate', get_string('tasc_nextmeetingdate', 'local_rtocompliance'), ['optional' => true]);

        $mform->addElement(
            'filepicker',
            'evidencefile',
            get_string('tasc_uploadevidencedocument', 'local_rtocompliance'),
            null,
            [
                'maxbytes' => 10485760,
                'accepted_types' => ['*'],
            ]
        );
        // FIX-MAY4-FILETYPE-HINT (v4.4.44): addElement('static',...) wraps the
        // hint in Moodle's fitem/felement divs which renders as a bordered box in
        // the Boost theme, making each file-type name appear boxed.  Replaced with
        // addElement('html',...) which injects the text as raw HTML with no wrapper.
        $mform->addElement(
            'html',
            html_writer::tag('p', get_string('tasc_filetypes', 'local_rtocompliance'), ['class' => 'text-muted tasc-filetypes'])
        );

        $mform->addElement('textarea', 'topicsdiscussed', get_string('tasc_additionnotes', 'local_rtocompliance'), ['rows' => 2, 'cols' => 60]);
        $mform->setType('topicsdiscussed', PARAM_RAW);  // pipeline-ignore: PARAM_RAW — Moodle editor/textarea field; PARAM_RAW is the correct type for rich-text content, which is escaped on output by format_text()

        $this->add_action_buttons(true, $entry ? get_string('tasc_updateconsultarecord', 'local_rtocompliance') : get_string('tasc_addconsultarecord', 'local_rtocompliance'));
    }
}

$form = null;
$entry = null;

if ($editid || $addnew) {
    if ($editid) {
        $entry = $DB->get_record($tablename, ['id' => $editid, 'tasid' => $tasid], '*', MUST_EXIST);
    }

    $form = new consultation_form(
        null,
        [
            'entry'   => $entry,
            'tasid'   => $tasid,
            'methods' => $consultationmethods,
            'addnew'  => $addnew,
        ]
    );

    if ($entry) {
        $formdata = clone $entry;
        $formdata->editid = $entry->id;
        if (!empty($entry->consultationtype)) {
            $formdata->consultationmethod = $entry->consultationtype;
        }
        // FIX-RTO-TESTER-FEEDBACK-MAY1 #7: file_get_submitted_draft_itemid()
        // reads the request — on a GET (Edit click) it returns 0, which causes
        // file_prepare_draft_area to silently skip copying the existing file
        // into a draft area, so the previously-uploaded evidence appears empty
        // in the filepicker (and is wiped on save because the draft area is
        // empty).  Switch to file_get_unused_draft_itemid() so we always get a
        // fresh draft area itemid and the existing file is copied in.
        $draftitemid = file_get_unused_draft_itemid();
        file_prepare_draft_area(
            $draftitemid,
            $context->id,
            'local_rtocompliance',
            'consultation_evidence',
            $entry->id,
            ['maxbytes' => 10485760, 'maxfiles' => 1]
        );
        $formdata->evidencefile = $draftitemid;
        $form->set_data($formdata);
    }

    if ($form->is_cancelled()) {
        redirect(new moodle_url('/local/rtocompliance/tas_consultation.php', ['tasid' => $tasid]));
    }
}

if ($form && ($data = $form->get_data())) {
    $record = new stdClass();
    $record->tasid = $tasid;
    $record->participantname = $data->participantname;
    $record->participantorg = $data->participantorg ?? '';
    $record->participantrole = $data->participantrole ?? '';
    $record->contactdetails = $data->contactdetails ?? '';
    $record->consultationtype = $data->consultationmethod ?? '';
    $record->consultationdate = $data->consultationdate;
    $record->feedback = $data->feedback ?? '';
    $record->impacttraining = $data->impacttraining ?? '';
    $record->impactassessment = $data->impactassessment ?? '';
    $record->topicsdiscussed = $data->topicsdiscussed ?? '';
    $record->actionsagreed = '';
    $record->nextmeetingdate = $data->nextmeetingdate ?? 0;

    if (!empty($data->editid)) {
        $record->id = $data->editid;
        $DB->update_record($tablename, $record);
        $recordid = $data->editid;
        $message = get_string('tasc_consultarecordupdated', 'local_rtocompliance');
    } else {
        $record->timecreated = time();
        $record->createdby = $USER->id;
        // Version 4.2.57 #6: initialise evidencedocument to empty string (never NULL)
        // so subsequent $DB->set_field() updates behave consistently across
        // all Moodle DB drivers.
        $record->evidencedocument = '';
        $recordid = $DB->insert_record($tablename, $record);
        $message = get_string('tasc_consultarecordadded', 'local_rtocompliance');
    }

    // Version 4.2.57 #6 (FIX-RTO-EVIDENCE-NOTSHOW): a customer reported that uploaded
    // evidence files were not showing in the consultation list table after
    // hitting Save.  Two defensive changes vs. the previous flow:
    // (a) Capture the expected filename from the DRAFT area BEFORE
    // file_save_draft_area_files() runs and set evidencedocument
    // eagerly from that value.  Previously the code re-queried the
    // saved area AFTER save and only set the field if that second
    // query returned a file — any caching / timing edge that made
    // the post-save get_area_files() return empty would silently
    // leave evidencedocument NULL and the row would render "None".
    // (b) Initialise $record->evidencedocument='' on insert so the
    // column is never NULL on a fresh row (some Moodle DB drivers
    // treat NULL char columns differently from empty strings in
    // subsequent set_field() calls).
    $evidenceitemid = file_get_submitted_draft_itemid('evidencefile');
    if ($evidenceitemid) {
        $fs = get_file_storage();
        $usercontext = context_user::instance($USER->id);
        $draftfiles = $fs->get_area_files($usercontext->id, 'user', 'draft', $evidenceitemid, 'id', false);
        if (!empty($draftfiles)) {
            // Version 4.4.15 #6: iterate to find the first real (non-placeholder) file.
            // reset() may return the '.' placeholder Moodle inserts to mark non-empty
            // draft areas; that left evidencedocument as '.' and the set_field() guard
            // below would skip the DB update, so evidence never appeared after save.
            $expectedfilename = '.';
            foreach ($draftfiles as $df) {
                if ($df->get_filename() !== '.') {
                    $expectedfilename = $df->get_filename();
                    break;
                }
            }
            file_save_draft_area_files(
                $evidenceitemid,
                $context->id,
                'local_rtocompliance',
                'consultation_evidence',
                $recordid,
                ['maxbytes' => 10485760, 'maxfiles' => 1]
            );
            // Set the DB field eagerly using the draft filename — does not depend
            // on a second get_area_files() round-trip succeeding.
            if (!empty($expectedfilename) && $expectedfilename !== '.') {
                $DB->set_field($tablename, 'evidencedocument', $expectedfilename, ['id' => $recordid]);
            }
        }
    }

    $consultations = $DB->get_records($tablename, ['tasid' => $tasid], 'consultationdate DESC');
    $narrative = local_rtocompliance_generate_consultation_narrative($tas, $consultations);
    $DB->set_field('local_rtocompliance_tas', 'industryconsultation', $narrative, ['id' => $tasid]);

    redirect(
        new moodle_url('/local/rtocompliance/tas_consultation.php', ['tasid' => $tasid]),
        $message,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$consultations = $DB->get_records($tablename, ['tasid' => $tasid], 'consultationdate DESC');

$now = time();
$twelvemonthsago = $now - (365 * 24 * 60 * 60);
$compliancestatus = 'NO_EVIDENCE';
$statusmsg = get_string('tasc_status_none', 'local_rtocompliance');
$latestdate = 0;

if ($consultations) {
    foreach ($consultations as $c) {
        if ($c->consultationdate > $latestdate) {
            $latestdate = $c->consultationdate;
        }
    }
    $latestlabel = userdate($latestdate, '%d %B %Y');
    if ($latestdate >= $twelvemonthsago) {
        $compliancestatus = 'OK';
        $statusmsg = get_string('tasc_status_ok', 'local_rtocompliance', $latestlabel);
    } else if ($latestdate >= $twelvemonthsago - (90 * 24 * 60 * 60)) {
        $compliancestatus = 'DUE';
        $statusmsg = get_string('tasc_status_due', 'local_rtocompliance', $latestlabel);
    } else {
        $compliancestatus = 'OVERDUE';
        $statusmsg = get_string('tasc_status_overdue', 'local_rtocompliance', $latestlabel);
    }
}

// The "Add Selected" and "Clear field" buttons use data-rtoc-append-from / data-rtoc-clear (amd/src/actions.js).

$PAGE->add_body_class("path-local-rtocompliance");
echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(
    get_string('tase_consult_title', 'local_rtocompliance'),
    get_string('tase_edittas', 'local_rtocompliance'),
    '/local/rtocompliance/tas_edit.php?id=' . $tasid,
    'tas'
);
echo local_rtocompliance_page_banner(get_string('tase_consult_title', 'local_rtocompliance'));

$badgeclasses = [
    'OK' => 'tasc-badge-ok',
    'DUE' => 'tasc-badge-due',
    'OVERDUE' => 'tasc-badge-overdue',
    'NO_EVIDENCE' => 'tasc-badge-none',
];
$statuslabels = [
    'OK' => get_string('tase_consult_ok', 'local_rtocompliance'),
    'DUE' => get_string('tase_consult_due', 'local_rtocompliance'),
    'OVERDUE' => get_string('tase_consult_overdue', 'local_rtocompliance'),
    'NO_EVIDENCE' => get_string('tasc_status_noevidence', 'local_rtocompliance'),
];

$rows = [];
foreach ($consultations as $c) {
    $deleteurl = new moodle_url(
        '/local/rtocompliance/tas_consultation.php',
        [
            'tasid' => $tasid, 'deleteid' => $c->id, 'sesskey' => sesskey(),
        ]
    );
    $editurl = new moodle_url(
        '/local/rtocompliance/tas_consultation.php',
        [
            'tasid' => $tasid, 'editid' => $c->id,
        ]
    );
    $evidenceurl = '';
    if (!empty($c->evidencedocument)) {
        $evidenceurl = moodle_url::make_pluginfile_url(
            $context->id,
            'local_rtocompliance',
            'consultation_evidence',
            $c->id,
            '/',
            $c->evidencedocument
        )->out(false);
    }
    $rows[] = [
        'stale' => ($now - $c->consultationdate) > 365 * 24 * 60 * 60,
        'date' => userdate($c->consultationdate, '%d %b %Y'),
        'org' => $c->participantorg,
        'name' => $c->participantname,
        'role' => $c->participantrole,
        'method' => $consultationmethods[$c->consultationtype] ?? $c->consultationtype,
        'feedbackshort' => mb_strlen($c->feedback) > 80 ? mb_substr($c->feedback, 0, 80) . '...' : $c->feedback,
        'evidenceurl' => $evidenceurl,
        'evidencename' => $c->evidencedocument,
        'editurl' => $editurl->out(false),
        'deleteurl' => $deleteurl->out(false),
    ];
}

$formheading = '';
$formhtml = '';
$addurl = '';
if ($form) {
    $formheading = get_string($editid ? 'tasc_form_edit' : 'tasc_form_add', 'local_rtocompliance');
    $formhtml = $form->render();
} else {
    $addurl = (new moodle_url('/local/rtocompliance/tas_consultation.php', ['tasid' => $tasid, 'addnew' => 1]))->out(false);
}

echo $OUTPUT->render_from_template('local_rtocompliance/tas_consultation', [
    'qualheading' => $tas->qualificationcode . ' '
        . ($tas->qualificationname ?: get_string('tasc_unnamed', 'local_rtocompliance')),
    'statuslabel' => $statuslabels[$compliancestatus],
    'statusclass' => $badgeclasses[$compliancestatus],
    'statusmsg' => $statusmsg,
    'templateurl' => (new moodle_url(
        '/local/rtocompliance/tas_consultation.php',
        ['tasid' => $tasid, 'generatetemplate' => 1]
    ))->out(false),
    'prefilled' => get_string('tasc_prefilled', 'local_rtocompliance', $tas->qualificationcode),
    'hasrows' => !empty($rows),
    'registerheading' => get_string('tasc_register', 'local_rtocompliance', count($rows)),
    'rows' => $rows,
    'narrative' => $rows ? local_rtocompliance_generate_consultation_narrative($tas, $consultations) : '',
    'hasform' => (bool) $form,
    'formheading' => $formheading,
    'formhtml' => $formhtml,
    'addurl' => $addurl,
]);

// FIX-RTO-TESTER-FEEDBACK-MAY1 #6 (v4.2.42): wire the three "AI Generate"
// buttons on the industry consultation form.  Each button reads its
// data-context + data-target attributes, gathers the relevant seed fields
// (participant info, ticked categories, the other free-text answers above
// it) and calls the local_rtocompliance_ai_draft_text web service (amd/src/ai_draft.js).
$PAGE->requires->js_call_amd('local_rtocompliance/ai_draft', 'consultation', [[
    'replace' => get_string('ai_replace_confirm', 'local_rtocompliance'),
    'generating' => get_string('ai_generating', 'local_rtocompliance'),
    'inserted' => get_string('ai_draft_inserted', 'local_rtocompliance'),
    'failed' => get_string('ai_draft_failed', 'local_rtocompliance'),
    'network' => get_string('ai_draft_network', 'local_rtocompliance'),
]]);

echo $OUTPUT->footer();
