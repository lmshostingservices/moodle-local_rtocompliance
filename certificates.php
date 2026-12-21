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
 * RTO Compliance plugin — certificates.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Version 4.2.36 CERTIFICATES-REDESIGN — Substantial UX overhaul.
//
// Replaces the previous filter-tabs + 50-card grid with a proper management UI:
// - Filter bar: search, cert type, qualification, issue year, date range,
// USI status, email status. Apply / Clear buttons. Result counter.
// - View toggle: Cards (compact) or Table (sortable columns).
// - Server-side pagination (25/page) via Moodle's paging_bar.
// - Per-row actions: Download (legacy link), Email (AJAX one-click),
// Reissue (confirm + AJAX), View (verify page).
// - Reissued ORIGINAL rows show "Replaced by CERT-..." badge and have
// their action buttons disabled (audit trail preserved untouched).
// - Reissue (REPLACEMENT) rows show "Replaces CERT-..." note.
//
// Top section (clause banner + stat cards + USI alert) is unchanged from v4.2.35.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_certificates');
require_login();
require_capability('local/rtocompliance:issuecerts', context_system::instance());
$PAGE->set_title(get_string('certificates', 'local_rtocompliance'));
$PAGE->set_heading(get_string('certificates', 'local_rtocompliance'));


// ── Filter / pagination / sort params (all GET-driven, bookmarkable) ────────
$search       = trim(optional_param('search', '', PARAM_TEXT));
$certtype     = optional_param('certtype', '', PARAM_ALPHA);
$qualcode     = trim(optional_param('qualcode', '', PARAM_TEXT));
$year         = optional_param('year', 0, PARAM_INT);
$datefrom     = optional_param('datefrom', '', PARAM_TEXT); // YYYY-MM-DD
$dateto       = optional_param('dateto', '', PARAM_TEXT);
$usistatus    = optional_param('usistatus', '', PARAM_ALPHA); // verified|unverified|''
$emailstatus  = optional_param('emailstatus', '', PARAM_ALPHA); // sent|notsent|''
$view         = optional_param('view', 'table', PARAM_ALPHA); // cards|table
$page         = optional_param('page', 0, PARAM_INT);
$perpage      = 25;
$sort         = optional_param('sort', 'issuedate', PARAM_ALPHA);
$dir          = optional_param('dir', 'DESC', PARAM_ALPHA);

$validsorts = ['issuedate', 'certnumber', 'lastname', 'certtype', 'qualificationcode', 'emailsent'];
if (!in_array($sort, $validsorts, true)) {
    $sort = 'issuedate';
}
$dir = (strtoupper($dir) === 'ASC') ? 'ASC' : 'DESC';

$PAGE->add_body_class('path-local-rtocompliance');

$data = [
    'issueurl' => (new moodle_url('/local/rtocompliance/issue_certificate.php'))->out(false),
    'soaurl' => (new moodle_url('/local/rtocompliance/soa_issue.php'))->out(false),
];

// ── Generate by Course modal ──────────────────────────────────────────────────
// FIX-MODAL-URL (v5.0.5): pre-compute URL via moodle_url so the modal works
// on Moodle installations in subdirectories (hardcoded '/local/...' paths break).
$generatecoursebaseurl = (new moodle_url('/local/rtocompliance/generate_course_certs.php'))->out(false);
$allcourses = $DB->get_records_sql(
    "SELECT c.id, c.fullname, c.shortname
     FROM {course} c
     WHERE c.id > 1
     ORDER BY c.fullname ASC",
    [],
    0,
    500
);
$data['courses'] = [];
foreach ($allcourses as $c) {
    $data['courses'][] = [
        'id' => $c->id,
        'label' => get_string(
            'ccrt_reg_courseoption',
            'local_rtocompliance',
            (object) ['fullname' => $c->fullname, 'shortname' => $c->shortname]
        ),
    ];
}
$data['coursegotourl'] = $generatecoursebaseurl . '?courseid=';

// ── Generate by Qualification modal ──────────────────────────────────────────
// GEN-BY-QUAL (v5.2.0): Lists active qualifications from the Qualification Builder
// so RTO staff can bulk-issue Testamur + Record of Results for the whole qualification.
$generatequalbaseurl = (new moodle_url('/local/rtocompliance/generate_qual_certs.php'))->out(false);
$activequals = $DB->get_records_sql(
    "SELECT id, qualificationcode, qualificationname
     FROM {local_rtocompliance_qualbuilder}
     WHERE producttype = 'qualification'
       AND status = 'active'
     ORDER BY qualificationname ASC"
);
$data['quals'] = [];
foreach ($activequals as $aq) {
    $data['quals'][] = [
        'id' => $aq->id,
        'label' => get_string(
            'ccrt_reg_qualoption',
            'local_rtocompliance',
            (object) ['code' => s($aq->qualificationcode), 'name' => format_string($aq->qualificationname)]
        ),
    ];
}
$data['noquals'] = empty($activequals);
$data['qualgotourl'] = $generatequalbaseurl . '?qualid=';

// ── Clause banner ────────────────────────────────────────────────────────────
$templateurl    = (new moodle_url('/local/rtocompliance/cert_templates.php'))->out(false);
// FIX-ASQA-URL (v4.9.139): ASQA migrated their website — the old Drupal /sites/default/files/
// PDF path returned 404. Replaced with the current canonical fact-sheet page URL.
$asqafactsheet  = 'https://www.asqa.gov.au/resources/fact-sheets/fact-sheet-aqf-certification-documentation';
$nrtlogourl     = 'https://www.asqa.gov.au/resources/fact-sheets/nrt-logo';
// FIX-TRANSITIONS-URL (v4.9.140): training.gov.au removed the old /National/NoticeBoard path.
// Replaced with the current canonical Training Product Transitions Register URL.
$transitionsurl = 'https://www.training.gov.au/Organisation/Registers/TrainingProductTransitions';

// DECLUTTER (v5.9.417): removed the "Certificate Compliance — Clauses 9–14" explainer
// banner (five clause cards restating the legislation) that sat above the register on
// every visit. It was educational, not actionable — the same clause content lives on
// the ASQA Compliance Mapping page and in the Support centre. The register, its
// actions and the actual compliance gates (USI, templates, 30-day rule) are unchanged.

// ── Stats cards (unchanged from v4.2.35) ────────────────────────────────────
$dbman = $DB->get_manager();
$studentstableexists = $dbman->table_exists('local_rtocompliance_students');

$totalcerts    = $DB->count_records('local_rtocompliance_certs', ['status' => 'issued']);
$emailedcerts  = $DB->count_records('local_rtocompliance_certs', ['status' => 'issued', 'emailsent' => 1]);
$usimissing    = 0;
if ($studentstableexists) {
    $usimissing = (int)$DB->count_records_sql(
        "SELECT COUNT(*) FROM {local_rtocompliance_certs} c
         LEFT JOIN {local_rtocompliance_students} s ON s.userid = c.userid
         WHERE c.status = 'issued' AND c.certtype IN ('testamur','statement')
           AND (s.usi IS NULL OR s.usiverified = 0)
           AND COALESCE(s.usiexempt, 0) = 0"
    );
}

$summarystats = [
    [
        'label' => get_string('stat_certificatesissued', 'local_rtocompliance'),
        'value' => $totalcerts,
        'color' => 'blue',
        'icon' => local_rtocompliance_stat_icon('award'),
        'tip' => get_string('stat_tipthetotalnumberofcertificatesyouhav', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_emailedtostudents', 'local_rtocompliance'),
        'value' => $emailedcerts,
        'color' => 'green',
        'icon' => local_rtocompliance_stat_icon('mail'),
        'tip' => get_string('stat_tiphowmanyofthosecertificateshavebeen', 'local_rtocompliance'),
    ],
    [
        'label' => get_string('stat_usinotverifiedclause12', 'local_rtocompliance'),
        'value' => $usimissing,
        'color' => $usimissing > 0 ? 'rose' : 'green',
        'icon' => local_rtocompliance_stat_icon('alert'),
        'tip' => get_string('stat_tipcertificatesissuedtostudentswhoseu', 'local_rtocompliance'),
    ],
];
$data['statcards'] = local_rtocompliance_render_stat_cards($summarystats);
$data['usimissing'] = ($usimissing > 0);
$data['usialert'] = get_string('ccrt_reg_usialert_desc', 'local_rtocompliance', $usimissing);
$data['studentsurl'] = (new moodle_url('/local/rtocompliance/students.php'))->out(false);

$certtypes = local_rtocompliance_get_certificate_types();

// ── FILTER BAR ──────────────────────────────────────────────────────────────
// Build dropdown options dynamically from existing data.
$qualcodeoptions = $DB->get_fieldset_sql(
    "SELECT DISTINCT qualificationcode FROM {local_rtocompliance_certs}
     WHERE qualificationcode IS NOT NULL AND qualificationcode <> ''
     ORDER BY qualificationcode"
);
$yearoptions = $DB->get_fieldset_sql(
    "SELECT DISTINCT FLOOR(issuedate / " . YEARSECS . ") + 1970 AS yr FROM {local_rtocompliance_certs}
     WHERE issuedate > 0 ORDER BY yr DESC"
);


$data['formurl'] = (new moodle_url('/local/rtocompliance/certificates.php'))->out(false);
$data['search'] = $search;
$data['certtypes'] = [];
foreach ($certtypes as $key => $label) {
    $data['certtypes'][] = ['value' => $key, 'label' => $label, 'selected' => ($certtype === $key)];
}
$data['qualcodes'] = [];
foreach ($qualcodeoptions as $qc) {
    $data['qualcodes'][] = ['value' => $qc, 'label' => $qc, 'selected' => ($qualcode === $qc)];
}
$data['years'] = [];
foreach ($yearoptions as $yr) {
    $yri = (int)$yr;
    $data['years'][] = ['value' => $yri, 'label' => $yri, 'selected' => ($year === $yri)];
}
$data['datefrom'] = $datefrom;
$data['dateto'] = $dateto;
$data['usioptions'] = [];
foreach (['verified', 'unverified', 'exempt'] as $opt) {
    $data['usioptions'][] = [
        'value' => $opt,
        'label' => get_string('ccrt_reg_usiopt_' . $opt, 'local_rtocompliance'),
        'selected' => ($usistatus === $opt),
    ];
}
$data['emailoptions'] = [];
foreach (['sent', 'notsent'] as $opt) {
    $data['emailoptions'][] = [
        'value' => $opt,
        'label' => get_string('ccrt_reg_emailopt_' . $opt, 'local_rtocompliance'),
        'selected' => ($emailstatus === $opt),
    ];
}
// Preserve view + sort across filter submission.
$data['view'] = $view;
$data['sort'] = $sort;
$data['dir'] = $dir;

// ── Build query (filter WHERE + count + paged fetch) ────────────────────────
$where  = ["c.status = 'issued'"];
$params = [];

if ($search !== '') {
    $like = '%' . $DB->sql_like_escape($search) . '%';
    $where[] = '(' . $DB->sql_like('u.firstname', ':s1', false) . ' OR ' .
               $DB->sql_like('u.lastname', ':s2', false) . ' OR ' .
               $DB->sql_like('u.email', ':s3', false) . ' OR ' .
               $DB->sql_like('c.certnumber', ':s4', false) . ' OR ' .
               $DB->sql_like('u.username', ':s5', false) . ')';
    $params['s1'] = $like;
    $params['s2'] = $like;
    $params['s3'] = $like;
    $params['s4'] = $like;
    $params['s5'] = $like;
}
if ($certtype !== '' && isset($certtypes[$certtype])) {
    $where[] = 'c.certtype = :ctype';
    $params['ctype'] = $certtype;
}
if ($qualcode !== '') {
    $where[] = 'c.qualificationcode = :qcode';
    $params['qcode'] = $qualcode;
}
if ($year > 0) {
    $startyear = strtotime($year . '-01-01 00:00:00');
    $endyear   = strtotime(($year + 1) . '-01-01 00:00:00');
    $where[] = 'c.issuedate >= :yrstart AND c.issuedate < :yrend';
    $params['yrstart'] = $startyear;
    $params['yrend']   = $endyear;
}
if ($datefrom !== '' && ($df = strtotime($datefrom)) !== false) {
    $where[] = 'c.issuedate >= :dfrom';
    $params['dfrom'] = $df;
}
if ($dateto !== '' && ($dt = strtotime($dateto . ' 23:59:59')) !== false) {
    $where[] = 'c.issuedate <= :dto';
    $params['dto'] = $dt;
}
if ($usistatus !== '' && $studentstableexists) {
    if ($usistatus === 'verified') {
        $where[] = 's.usiverified = 1';
    } else if ($usistatus === 'unverified') {
        // USI-EXEMPTION (v6.3.19): an exempt student is not an unverified-USI problem.
        $where[] = '(s.usiverified IS NULL OR s.usiverified = 0) AND COALESCE(s.usiexempt, 0) = 0';
    } else if ($usistatus === 'exempt') {
        $where[] = 'COALESCE(s.usiexempt, 0) = 1';
    }
}
if ($emailstatus !== '') {
    $where[] = 'c.emailsent = :estatus';
    $params['estatus'] = ($emailstatus === 'sent') ? 1 : 0;
}

$wheresql = implode(' AND ', $where);

if ($studentstableexists) {
    $basefrom = "FROM {local_rtocompliance_certs} c
                 JOIN {user} u ON u.id = c.userid
                 LEFT JOIN {local_rtocompliance_students} s ON s.userid = c.userid";
    $selectcols = "c.*, u.firstname, u.lastname, u.email, u.username,
                   u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
                   s.usi, s.usiverified, s.usiverifieddate, s.usiexempt";
} else {
    $basefrom = "FROM {local_rtocompliance_certs} c
                 JOIN {user} u ON u.id = c.userid";
    $selectcols = "c.*, u.firstname, u.lastname, u.email, u.username,
                   u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename";
}

$totalmatching = (int)$DB->count_records_sql("SELECT COUNT(*) $basefrom WHERE $wheresql", $params);

// Sort column mapping (some need table aliases).
$sortcol = $sort;
if ($sortcol === 'lastname') {
    $sortcol = 'u.lastname';
} else {
    $sortcol = 'c.' . $sortcol;
}

$sql = "SELECT $selectcols $basefrom WHERE $wheresql ORDER BY $sortcol $dir, c.id DESC";
$certs = $DB->get_records_sql($sql, $params, $page * $perpage, $perpage);

// Look up replacement chain info for displayed certs.
$displayedsourceids = [];
$displayedcertids   = [];
foreach ($certs as $c) {
    $displayedcertids[] = (int)$c->id;
    if (!empty($c->replacement_of)) {
        $displayedsourceids[] = (int)$c->replacement_of;
    }
}

// For each displayed cert: if it has been reissued, what is the new cert number?
$replacedbymap = [];
if (!empty($displayedcertids)) {
    [$insql, $inparams] = $DB->get_in_or_equal($displayedcertids, SQL_PARAMS_NAMED, 'rep');
    $reprows = $DB->get_records_sql(
        "SELECT id, certnumber, replacement_of FROM {local_rtocompliance_certs}
         WHERE replacement_of $insql ORDER BY id ASC",
        $inparams
    );
    foreach ($reprows as $r) {
        // Latest replacement wins (overwrite as we iterate ASC by id).
        $replacedbymap[(int)$r->replacement_of] = $r->certnumber;
    }
}

// For each displayed cert that IS a reissue: what's the original cert number?
$replacesmap = [];
if (!empty($displayedsourceids)) {
    [$insql, $inparams] = $DB->get_in_or_equal($displayedsourceids, SQL_PARAMS_NAMED, 'src');
    $srcrows = $DB->get_records_sql(
        "SELECT id, certnumber FROM {local_rtocompliance_certs} WHERE id $insql",
        $inparams
    );
    foreach ($srcrows as $r) {
        $replacesmap[(int)$r->id] = $r->certnumber;
    }
}

// ── View toggle + result counter ─────────────────────────────────────────────
$baseparams = compact('search', 'certtype', 'qualcode', 'year', 'datefrom', 'dateto', 'usistatus', 'emailstatus', 'sort', 'dir');
$data['cardsurl'] = (new moodle_url('/local/rtocompliance/certificates.php', $baseparams + ['view' => 'cards']))->out(false);
$data['tableurl'] = (new moodle_url('/local/rtocompliance/certificates.php', $baseparams + ['view' => 'table']))->out(false);
$data['cardsactive'] = ($view === 'cards');
$data['tableactive'] = ($view === 'table');

$data['showing'] = '';
if ($totalmatching > 0) {
    $from = ($page * $perpage) + 1;
    $to   = min($from + $perpage - 1, $totalmatching);
    $data['showing'] = get_string(
        'certificates_showing',
        'local_rtocompliance',
        (object)['from' => $from, 'to' => $to, 'total' => $totalmatching]
    );
}

/**
 * Build the template context for one certificate's action buttons.
 *
 * @param stdClass $cert Certificate row joined with user fields.
 * @param bool $usimissingvalue Whether the student's USI is required but not verified.
 * @param bool $isreplacedoriginal Whether this certificate has been reissued.
 * @return array Context for the local_rtocompliance/certificates_actions template.
 */
function local_rtocompliance_certificates_action_context($cert, bool $usimissingvalue, bool $isreplacedoriginal): array {
    // BUG-MAY2-USI-WARN-NOT-BLOCK (v4.2.55): the USI reminder is a NON-BLOCKING
    // advisory. The data-rtoc-usiwarn toast surfaces the Clause 12 reminder per
    // click so the admin sees which student is unverified, and the original
    // action still proceeds. The matching server-side checks in download_cert.php
    // and email_cert.php are soft notifications too.
    $ctx = [
        'id' => (int)$cert->id,
        'certnumber' => $cert->certnumber,
        'fullname' => fullname($cert),
        'sesskey' => sesskey(),
        'replaced' => $isreplacedoriginal,
        'usimissing' => $usimissingvalue,
        'usiwarn' => $usimissingvalue ? get_string('ccrt_reg_usiwarn', 'local_rtocompliance') : '',
        'downloadurl' => (new moodle_url('/local/rtocompliance/download_cert.php', ['id' => $cert->id]))->out(false),
        'verifyurl' => (new moodle_url('/local/rtocompliance/verify.php', ['token' => $cert->verifytoken]))->out(false),
        'emailsent' => !empty($cert->emailsent),
        'sentdate' => '',
        'showpack' => false,
        'packurl' => '',
    ];
    if (!empty($cert->emailsent)) {
        // FIX-EMAIL-BADGE (v5.2.52): Show a green pill badge with the sent date.
        // Guard against emailsentdate = 0 (epoch) which happened when certs were
        // issued before lib.php was fixed to save emailsentdate at issuance time.
        $ctx['sentdate'] = (!empty($cert->emailsentdate) && $cert->emailsentdate > 86400)
            ? userdate($cert->emailsentdate, '%d %b %Y')
            : date('d M Y'); // Fallback to today for legacy rows with missing date.
    }
    // PACK-DOWNLOAD (v5.9.246): For testamur and record certs, add a combined
    // "Download Pack" button that fetches both PDFs and streams them as a ZIP.
    if (!$isreplacedoriginal && in_array($cert->certtype, ['testamur', 'record'], true) && !empty($cert->qualificationcode)) {
        $ctx['showpack'] = true;
        $ctx['packurl'] = (new moodle_url(
            '/local/rtocompliance/download_cert_pack.php',
            ['userid' => $cert->userid, 'qualcode' => $cert->qualificationcode]
        ))->out(false);
    }
    return $ctx;
}

$data['hascerts'] = !empty($certs);
$data['istable'] = ($view === 'table');
$data['studentstableexists'] = $studentstableexists;

// Sortable column headers.
$data['heads'] = [];
$headdefs = [
    ['certnumber', 'ccrt_reg_col_certno', 'ccrt_reg_colt_certno'],
    ['lastname', 'ccrt_reg_col_student', 'ccrt_reg_colt_student'],
    ['certtype', 'ccrt_reg_col_type', 'ccrt_reg_colt_type'],
    ['qualificationcode', 'ccrt_reg_col_qual', 'ccrt_reg_colt_qual'],
    ['issuedate', 'ccrt_reg_col_issued', 'ccrt_reg_colt_issued'],
];
if ($studentstableexists) {
    $headdefs[] = ['', 'ccrt_reg_col_usi', 'ccrt_reg_colt_usi'];
}
$headdefs[] = ['emailsent', 'ccrt_reg_col_email', 'ccrt_reg_colt_email'];
$headdefs[] = ['', 'ccrt_reg_col_actions', 'ccrt_reg_colt_actions'];
foreach ($headdefs as [$column, $labelkey, $titlekey]) {
    $head = [
        'label' => get_string($labelkey, 'local_rtocompliance'),
        'title' => get_string($titlekey, 'local_rtocompliance'),
        'sortable' => ($column !== ''),
        'url' => '',
        'arrow' => '',
    ];
    if ($column !== '') {
        $newdir = ($sort === $column && $dir === 'ASC') ? 'DESC' : 'ASC';
        $head['url'] = (new moodle_url(
            '/local/rtocompliance/certificates.php',
            $baseparams + ['view' => $view, 'sort' => $column, 'dir' => $newdir]
        ))->out(false);
        if ($sort === $column) {
            $head['arrow'] = ($dir === 'ASC' ? '▲' : '▼');
        }
    }
    $data['heads'][] = $head;
}

$data['rows'] = [];
foreach ($certs as $cert) {
    $requiresusi = in_array($cert->certtype, ['testamur', 'statement']);
    $usiverified = local_rtocompliance_usi_is_verified($cert->usiverified ?? null);
    // USI-EXEMPTION (v6.3.19): an exempt student is not missing a USI.
    $usimissingvalue  = $studentstableexists && $requiresusi && !$usiverified
        && empty($cert->usiexempt);
    $isreplacedoriginal = !empty($cert->reissued_at);
    $isreissue          = !empty($cert->replacement_of);

    $cardclass = 'certificate-card';
    if ($usimissingvalue) {
        $cardclass .= ' compliance-warning';
    }
    if ($isreplacedoriginal) {
        $cardclass .= ' rtoc-cert-replaced';
    }

    $qualtxt = $cert->qualificationcode;
    if (!empty($cert->qualificationname)) {
        $qualtxt = get_string(
            'ccrt_reg_qualtxt',
            'local_rtocompliance',
            (object) ['code' => $cert->qualificationcode, 'name' => $cert->qualificationname]
        );
    }

    $data['rows'][] = [
        'id' => (int)$cert->id,
        'certnumber' => $cert->certnumber,
        'faded' => $isreplacedoriginal,
        'cardclass' => $cardclass,
        'replacedby' => ($isreplacedoriginal && isset($replacedbymap[(int)$cert->id]))
            ? get_string('certificates_replaced_by', 'local_rtocompliance', $replacedbymap[(int)$cert->id]) : '',
        'replaces' => ($isreissue && isset($replacesmap[(int)$cert->replacement_of]))
            ? get_string('certificates_replaces', 'local_rtocompliance', $replacesmap[(int)$cert->replacement_of]) : '',
        'fullname' => fullname($cert),
        'username' => $cert->username ?? '',
        'email' => $cert->email,
        'typelabel' => $certtypes[$cert->certtype] ?? $cert->certtype,
        'qualtxt' => $qualtxt,
        'qualcode' => $cert->qualificationcode,
        'qualname' => $cert->qualificationname ?? '',
        'issued' => userdate($cert->issuedate, '%d %b %Y'),
        'showusi' => $studentstableexists && $requiresusi,
        'usina' => !$requiresusi,
        'usiverified' => $usiverified,
        'usiexempt' => !$usiverified && !empty($cert->usiexempt),
        'usinotverified' => !$usiverified && empty($cert->usiexempt),
        'usiverifieddate' => ($usiverified && !empty($cert->usiverifieddate))
            ? userdate($cert->usiverifieddate, '%d %b %Y') : '',
        'emailsent' => !empty($cert->emailsent),
        'actions' => local_rtocompliance_certificates_action_context($cert, $usimissingvalue, $isreplacedoriginal),
    ];
}

// ── Pagination ──────────────────────────────────────────────────────────────
$data['pagingbar'] = '';
if ($totalmatching > $perpage) {
    $pageurl = new moodle_url('/local/rtocompliance/certificates.php', $baseparams + ['view' => $view]);
    $data['pagingbar'] = $OUTPUT->paging_bar($totalmatching, $page, $perpage, $pageurl);
}

// ── Transitions footer card ──────────────────────────────────────────────────
$data['transitionsurl'] = (new moodle_url('/local/rtocompliance/transitions.php'))->out(false);
$data['tgatransitionsurl'] = $transitionsurl;
$data['asqafactsheet'] = $asqafactsheet;
$data['bulkselected'] = get_string(
    'ccrt_reg_bulkselected',
    'local_rtocompliance',
    html_writer::tag('strong', '0', ['id' => 'rtoc-bulk-count'])
);

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header(get_string('certificates', 'local_rtocompliance'), null, null, 'certificates');
echo $OUTPUT->render_from_template('local_rtocompliance/certificates', $data);

// One-click email, reissue, delete and the bulk action bar (amd/src/certificates.js).
$bulkendpoint    = (new moodle_url('/local/rtocompliance/bulk_action_cert.php'))->out(false);
$PAGE->requires->js_call_amd('local_rtocompliance/certificates', 'init', [$bulkendpoint]);

echo $OUTPUT->footer();
