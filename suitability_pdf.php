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
 * RTO Compliance plugin — suitability_pdf.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// PDF report for a completed pre-enrolment suitability review.
// AUDIT-REWRITE (v4.2.47): provides downloadable evidence for ASQA audit
// of Standard 2 PI 2(a) & 2(b) — structured review + system-generated
// decision + documented advice.  Trainer override, if applied, is also
// shown on the report.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/pdflib.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);

require_login();
$context = context_system::instance();
require_capability('moodle/site:config', $context);

$suit    = $DB->get_record('local_rtocompliance_suitability', ['id' => $id], '*', MUST_EXIST);
$student = core_user::get_user($suit->userid, '*', MUST_EXIST);
$tas     = $DB->get_record('local_rtocompliance_tas', ['id' => $suit->tasid], '*', MUST_EXIST);
$rtoname = get_config('local_rtocompliance', 'rtoname') ?: get_string('suitview_yourrto', 'local_rtocompliance');
$rtocode = get_config('local_rtocompliance', 'rtocode') ?: '';

/**
 * Report text from the language file.
 *
 * @param string $key Key without the kst_pdf_ prefix.
 * @param mixed $a Value for the placeholder.
 * @return string
 */
function local_rtocompliance_suitability_pdf_str(string $key, $a = null): string {
    return get_string('kst_pdf_' . $key, 'local_rtocompliance', $a);
}
$t = 'local_rtocompliance_suitability_pdf_str';

$quallabels = [
    'school' => $t('q_school'),
    'none' => $t('q_none'),
];
foreach (['cert1', 'cert2', 'cert3', 'cert4', 'diploma', 'advdiploma', 'bachelor'] as $qualkey) {
    $quallabels[$qualkey] = get_string('kst_sd_q_' . $qualkey, 'local_rtocompliance');
}
$schoollabels = [];
foreach (['year9', 'year10', 'year11', 'year12', 'other'] as $schoolkey) {
    $schoollabels[$schoolkey] = $t('sch_' . $schoolkey);
}
$digitallabels = [];
foreach (['email', 'upload', 'forms', 'video', 'browse'] as $digitalkey) {
    $digitallabels[$digitalkey] = $t('dg_' . $digitalkey);
}
$outcomelabels = [];
foreach (
    ['pending', 'submitted', 'suitable', 'suitable_with_support', 'not_suitable', 'override_suitable',
        'override_suitable_with_support', 'override_not_suitable'] as $outcomekey
) {
    $outcomelabels[$outcomekey] = $t('out_' . $outcomekey);
}

$pdf = new pdf('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator($t('creator'));
$pdf->SetAuthor($rtoname);
$pdf->SetTitle($t('doctitle', fullname($student)));
$pdf->SetMargins(15, 18, 15);
$pdf->SetAutoPageBreak(true, 18);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->AddPage();

// Header
$pdf->SetFont('helvetica', 'B', 14);
$pdf->Cell(0, 7, $t('heading'), 0, 1, 'L');
$pdf->SetFont('helvetica', '', 9);
$pdf->SetTextColor(90, 90, 90);
$pdf->Cell(0, 5, $rtocode ? $t('rtowithcode', (object)['name' => $rtoname, 'code' => $rtocode]) : $rtoname, 0, 1, 'L');
$pdf->Cell(0, 5, $t('standard'), 0, 1, 'L');
$pdf->SetTextColor(0, 0, 0);
$pdf->Ln(3);
$pdf->SetDrawColor(180, 180, 180);
$pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
$pdf->Ln(4);

// Helper to render a labelled row.
$row = function (string $label, string $value) use ($pdf) {
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->SetTextColor(60, 60, 60);
    $pdf->Cell(60, 6, $label, 0, 0, 'L');
    $pdf->SetFont('helvetica', '', 10);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->MultiCell(120, 6, $value, 0, 'L');
};

// Student & course summary
$pdf->SetFont('helvetica', 'B', 11);
$pdf->Cell(0, 6, $t('studentcourse'), 0, 1, 'L');
$pdf->Ln(1);
$row($t('studentname'), fullname($student));
$row($t('studentid'), 'STU-' . str_pad((string)$student->id, 6, '0', STR_PAD_LEFT));
$row($t('studentemail'), $student->email);
$row($t('qualification'), $tas->qualificationcode . ' ' . $tas->qualificationname);
$row($t('datesubmitted'), $suit->timecompleted ? userdate($suit->timecompleted) : $t('notsubmitted'));
$row($t('generated'), userdate(time()));
$pdf->Ln(4);

// Detect which form version was used.
// FIX-MAY2026-PDF-DETECT (v4.4.48): broaden new-form detection to catch records
// where digital_literacy is empty but other new-form columns (lln_evidence,
// prior_skills, declaration_name) are set, or where the trainer has already
// moved the status beyond 'submitted' (suitable, not_suitable, etc.).
$newformstatuses = ['submitted', 'suitable', 'suitable_with_support', 'not_suitable',
                    'override_suitable', 'override_suitable_with_support', 'override_not_suitable'];
$isnewformpdf = !empty($suit->digital_literacy)
             || !empty($suit->lln_evidence)
             || !empty($suit->prior_skills)
             || !empty($suit->declaration_name)
             || in_array($suit->status, $newformstatuses, true);

if ($isnewformpdf) {
    // ── v4.4.42 Student Eligibility Checklist sections ──
    $dllabelspdf = [];
    foreach (['basic', 'limited', 'adequate', 'strong'] as $key) {
        $dllabelspdf[$key] = get_string('suitview_dl_' . $key, 'local_rtocompliance');
    }
    $pslabelspdf = [];
    foreach (['none', 'limited', 'relevant', 'extensive'] as $key) {
        $pslabelspdf[$key] = get_string('suitview_ps_' . $key, 'local_rtocompliance');
    }
    $snlabelspdf = [];
    foreach (['lln', 'digital', 'mentoring', 'moretime', 'flexible', 'english', 'disability', 'cultural', 'carer', 'other'] as $key) {
        $snlabelspdf[$key] = get_string('suitview_sn_' . $key, 'local_rtocompliance');
    }

    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, $t('s1'), 0, 1, 'L');
    $pdf->Ln(1);
    if (!empty($suit->req_lln_level)) {
        $row($t('acsfrequired'), $t('level', $suit->req_lln_level));
    }
    $row($t('llnself'), !empty(trim($suit->lln_evidence ?? '')) ? $suit->lln_evidence : $t('notprovided'));
    $pdf->Ln(4);

    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, $t('s2'), 0, 1, 'L');
    $pdf->Ln(1);
    $row($t('digitallevel'), $dllabelspdf[$suit->digital_literacy ?? ''] ?? '-');
    if (!empty(trim($suit->digital_literacy_evidence ?? ''))) {
        $row($t('digitalevidence'), $suit->digital_literacy_evidence);
    }
    $pdf->Ln(4);

    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, $t('s3'), 0, 1, 'L');
    $pdf->Ln(1);
    $row($t('priorlevel'), $pslabelspdf[$suit->prior_skills ?? ''] ?? '-');
    if (!empty(trim($suit->prior_skills_evidence ?? ''))) {
        $row($t('priorevidence'), $suit->prior_skills_evidence);
    }
    $pdf->Ln(4);

    if (!empty(trim($suit->course_req_note ?? ''))) {
        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->Cell(0, 6, $t('s4'), 0, 1, 'L');
        $pdf->Ln(1);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->MultiCell(0, 5, $suit->course_req_note, 0, 'L');
        $pdf->Ln(4);
    }

    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, $t('s5'), 0, 1, 'L');
    $pdf->Ln(1);
    $snselected = !empty($suit->support_needs) ? json_decode($suit->support_needs, true) : [];
    if (!empty($snselected)) {
        $snnames = [];
        foreach ($snselected as $snkey) {
            $snlabel = $snlabelspdf[$snkey] ?? $snkey;
            if ($snkey === 'disability' && !empty(trim($suit->disability_disclosure ?? ''))) {
                $snlabel .= ': ' . trim($suit->disability_disclosure);
            }
            $snnames[] = $snlabel;
        }
        $row($t('supportdisclosed'), implode('; ', $snnames));
    } else {
        $row($t('supportneeds'), $t('nonedisclosed'));
    }
    $pdf->Ln(4);

    // FIX-MAY4-SUIT-PDF-DECL (v4.4.43): Student Declaration block was missing
    // from the new-form PDF — trainer viewed it in suitability_view.php but it
    // was never printed, so the audit PDF lacked the signed declaration evidence.
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, $t('declaration'), 0, 1, 'L');
    $pdf->Ln(1);
    $pdf->SetFont('helvetica', '', 9);
    $pdf->SetTextColor(60, 60, 60);
    $pdf->MultiCell(0, 5, $t('declintro'), 0, 'L');
    $pdf->Ln(1);
    $declarations = [];
    for ($n = 1; $n <= 5; $n++) {
        $declarations[] = $t('decl_' . $n);
    }
    foreach ($declarations as $dec) {
        $pdf->MultiCell(0, 5, '   ' . $dec, 0, 'L');
    }
    $pdf->Ln(2);
    $pdf->SetTextColor(0, 0, 0);
    if (!empty($suit->declaration_name)) {
        $row($t('signedby'), $suit->declaration_name);
        if (!empty($suit->declaration_signed_at)) {
            $row($t('signedat'), userdate((int)$suit->declaration_signed_at));
        }
    } else {
        $row($t('signature'), $t('notonfile'));
    }
    $pdf->Ln(4);
} else {
    // ── Old form sections (v4.2.50 - v4.4.41) ──
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, $t('old_s1'), 0, 1, 'L');
    $pdf->Ln(1);
    $row($t('highestqual'), $quallabels[$suit->qualification ?? ''] ?? '-');
    if (!empty(trim($suit->qualification_evidence ?? ''))) {
        $row($t('qualevidence'), $suit->qualification_evidence);
    }
    $row($t('highestschool'), $schoollabels[$suit->school_level ?? ''] ?? '-');
    if (!empty(trim($suit->school_evidence ?? ''))) {
        $row($t('schoolevidence'), $suit->school_evidence);
    }
    if ((int)($suit->experience ?? 0) === 1) {
        $row($t('industry'), $t('industry_yes', (object)['years' => $suit->experience_years ?? '', 'type' => $suit->industry_type ?? '']));
    } else {
        $row($t('industry'), $t('industry_no'));
    }
    $skills = !empty($suit->digital_skills) ? json_decode($suit->digital_skills, true) : [];
    $skillnames = [];
    foreach ($digitallabels as $k => $l) {
        if (in_array($k, (array)$skills, true)) {
            $skillnames[] = $l;
        }
    }
    $row($t('digitalskills'), empty($skillnames) ? $t('noneticked')
        : $t('skillsof5', (object)['list' => implode(', ', $skillnames), 'count' => count($skillnames)]));
    if (!empty(trim($suit->disability_disclosure ?? ''))) {
        $row($t('ra'), $suit->disability_disclosure);
    } else {
        $row($t('ra'), $t('nothingdisclosed'));
    }
    $pdf->Ln(4);

    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, $t('old_s2'), 0, 1, 'L');
    $pdf->Ln(1);
    $row($t('requiredforcourse'), get_string('kst_sd_acsf', 'local_rtocompliance', $suit->req_lln_level ?? '3'));
    $row($t('assessedlevel'), !empty($suit->lln_actual_level)
        ? get_string('kst_sd_acsf', 'local_rtocompliance', $suit->lln_actual_level) : get_string('kst_sd_notassessed', 'local_rtocompliance'));
    $row($t('requiredprereq'), $quallabels[$suit->req_prereq ?? 'none'] ?? $t('none'));
    $pdf->Ln(4);
}

// Section 3 (new) / Section 3 (old) — Outcome/Decision
$pdf->SetFont('helvetica', 'B', 11);
$pdf->Cell(0, 6, ($isnewformpdf ? $t('trainerdecision') : $t('old_s3')), 0, 1, 'L');
$pdf->Ln(1);
$pdf->SetFont('helvetica', 'B', 12);
$colour = [200, 200, 200];
if (in_array($suit->status, ['suitable', 'override_suitable'])) {
    $colour = [212, 237, 218];
} else if (in_array($suit->status, ['suitable_with_support', 'override_suitable_with_support'])) {
    $colour = [255, 243, 205];
} else if (in_array($suit->status, ['not_suitable', 'override_not_suitable'])) {
    $colour = [248, 215, 218];
}
$pdf->SetFillColor($colour[0], $colour[1], $colour[2]);
$pdf->Cell(0, 9, '  ' . ($outcomelabels[$suit->status] ?? strtoupper($suit->status)), 0, 1, 'L', true);
$pdf->Ln(2);

if ($isnewformpdf) {
    // New form: show trainer decision details.
    if (!empty($suit->trainer_decision)) {
        $declabelspdf = [];
        foreach (['suitable', 'suitable_with_support', 'not_suitable'] as $key) {
            $declabelspdf[$key] = get_string('suitview_dec_' . $key, 'local_rtocompliance');
        }
        $row($t('decision'), $declabelspdf[$suit->trainer_decision] ?? $suit->trainer_decision);
        if (!empty($suit->trainerid)) {
            $traineruserpdf = core_user::get_user($suit->trainerid);
            $row($t('decidedby'), $traineruserpdf ? fullname($traineruserpdf) : get_string('suitview_unknowntrainer', 'local_rtocompliance'));
        }
        if (!empty($suit->trainer_declared_at)) {
            $row($t('decisiondate'), userdate((int)$suit->trainer_declared_at));
        }
        if (!empty($suit->trainer_justification)) {
            $pdf->Ln(1);
            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->Cell(0, 5, $t('justification'), 0, 1, 'L');
            $pdf->SetFont('helvetica', '', 10);
            $pdf->MultiCell(0, 5, $suit->trainer_justification, 0, 'L');
        }
        if (!empty($suit->trainer_advice)) {
            $pdf->Ln(1);
            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->Cell(0, 5, $t('adviceprovided'), 0, 1, 'L');
            $pdf->SetFont('helvetica', '', 10);
            $pdf->MultiCell(0, 5, $suit->trainer_advice, 0, 'L');
        }
    } else {
        $pdf->SetFont('helvetica', 'I', 10);
        $pdf->Cell(0, 6, $t('awaiting'), 0, 1, 'L');
    }
} else {
    // Old form: system decision reasons + support + advice + override.
    $reasons = !empty($suit->reasons) ? json_decode($suit->reasons, true) : [];
    $support = !empty($suit->support_required) ? json_decode($suit->support_required, true) : [];

    if (!empty($reasons)) {
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell(0, 5, $t('reasons'), 0, 1, 'L');
        $pdf->SetFont('helvetica', '', 10);
        foreach ($reasons as $r) {
            $pdf->MultiCell(0, 5, '   - ' . $r, 0, 'L');
        }
        $pdf->Ln(2);
    }
    if (!empty($support)) {
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell(0, 5, $t('supportrec'), 0, 1, 'L');
        $pdf->SetFont('helvetica', '', 10);
        foreach ($support as $sp) {
            $pdf->MultiCell(0, 5, '   - ' . $sp, 0, 'L');
        }
        $pdf->Ln(2);
    }

    if (!empty($suit->advice)) {
        $pdf->Ln(2);
        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->Cell(0, 6, $t('old_s4'), 0, 1, 'L');
        $pdf->Ln(1);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->MultiCell(0, 5, $suit->advice, 0, 'L');
        $pdf->Ln(3);
    }

    if (in_array($suit->status, ['override_suitable', 'override_suitable_with_support', 'override_not_suitable'])) {
        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->Cell(0, 6, $t('override'), 0, 1, 'L');
        $pdf->Ln(1);
        $overriddenby = $suit->overriddenby ? core_user::get_user($suit->overriddenby) : null;
        $row($t('overrideoutcome'), $suit->override_outcome ?? '-');
        $row($t('overriddenby'), $overriddenby ? fullname($overriddenby) : $t('unknown'));
        $row($t('date'), $suit->overriddentime ? userdate($suit->overriddentime) : '-');
        $row($t('reason'), $suit->overridenotes ?? '-');
        $pdf->Ln(2);
    }
}
$pdf->Ln(3);

// Footer
$pdf->Ln(6);
$pdf->SetDrawColor(180, 180, 180);
$pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
$pdf->Ln(2);
$pdf->SetFont('helvetica', 'I', 8);
$pdf->SetTextColor(120, 120, 120);
$pdf->Cell(0, 4, $t('footer'), 0, 1, 'L');
$pdf->Cell(0, 4, $t($rtocode ? 'generatedby_code' : 'generatedby', (object)[
    'name' => $rtoname,
    'code' => $rtocode,
    'date' => userdate(time()),
]), 0, 1, 'L');

local_rtocompliance_log_action('suitability_pdf_downloaded', 'suitability', $suit->id);

$filename = 'suitability_' . preg_replace('/[^A-Za-z0-9_]/', '_', fullname($student)) . '_' . date('Ymd', $suit->timecompleted ?: time()) . '.pdf';
$pdf->Output($filename, 'I');
exit;
