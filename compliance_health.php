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
 * RTO Compliance plugin — compliance_health.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * COMPLIANCE HEALTH — the flagship "command centre".
 *
 * A strictly READ-ONLY, at-a-glance answer to one question: "are we audit-ready
 * right now?". Every metric is computed defensively (missing table / query error
 * never breaks the page — the count simply falls back to 0), grouped by the
 * Standards for RTOs 2025 Quality Areas, and each row carries a plain-English
 * meaning plus a one-click "fix" link to the page that resolves it.
 *
 * This page performs NO writes to any table.
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

admin_externalpage_setup('local_rtocompliance_compliancehealth');
require_login();
require_capability('local/rtocompliance:manage', context_system::instance());

$healthtitle = get_string('compliancehealth', 'local_rtocompliance');

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/rtocompliance/compliance_health.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title($healthtitle);
$PAGE->set_heading($healthtitle);
$PAGE->add_body_class('path-local-rtocompliance');

// ---------------------------------------------------------------------------
// Defensive metric helpers — READ ONLY. Any failure yields 0, never an error.
// ---------------------------------------------------------------------------

$dbman = $DB->get_manager();

/**
 * Run a counting closure inside a table-existence guard and try/catch so a
 * missing table or malformed query can never break the command centre.
 *
 * @param array $tables    Table names (without prefix) that MUST all exist.
 * @param callable $fn     Closure returning an integer count.
 * @return int
 */
$chccount = function (array $tables, callable $fn) use ($dbman): int {
    try {
        foreach ($tables as $t) {
            if (!$dbman->table_exists($t)) {
                return 0;
            }
        }
        return (int) $fn();
    } catch (\Throwable $e) {
        return 0;
    }
};

$now = time();
$d90 = 90 * DAYSECS;
$d365 = 365 * DAYSECS;
$currentyear = (int) date('Y');

// == QA1 — Training & Assessment =====================================

// Validations overdue (nextduedate in the past) and due-soon (within 90 days).
$valoverdue = $chccount(
    ['local_rtocompliance_validations'],
    function () use ($DB, $now) {
        return $DB->count_records_select(
            'local_rtocompliance_validations',
            'nextduedate IS NOT NULL AND nextduedate > 0 AND nextduedate < ?',
            [$now]
        );
    }
);
$valduesoon = $chccount(
    ['local_rtocompliance_validations'],
    function () use ($DB, $now, $d90) {
        return $DB->count_records_select(
            'local_rtocompliance_validations',
            'nextduedate IS NOT NULL AND nextduedate >= ? AND nextduedate < ?',
            [$now, $now + $d90]
        );
    }
);

// Active training products on scope with NO completed validation ever (advisory).
$qualsnovalidation = $chccount(
    ['local_rtocompliance_qualbuilder', 'local_rtocompliance_validations'],
    function () use ($DB) {
        $sql = "SELECT COUNT(q.id)
                  FROM {local_rtocompliance_qualbuilder} q
                 WHERE q.status = 'active'
                   AND NOT EXISTS (
                       SELECT 1 FROM {local_rtocompliance_validations} v
                        WHERE v.productcode = q.qualificationcode
                          AND v.status = 'completed')";
        return $DB->count_records_sql($sql);
    }
);

// == QA2 — Student Support ===========================================

// Incomplete AVETMISS student profiles.
$studentsincomplete = $chccount(
    ['local_rtocompliance_students'],
    function () use ($DB) {
        return $DB->count_records('local_rtocompliance_students', ['profilecomplete' => 0]);
    }
);

// Open complaints (not resolved/closed/withdrawn) and those past their target resolution date.
$complaintsopen = $chccount(
    ['local_rtocompliance_complaints'],
    function () use ($DB) {
        [$insql, $params] = $DB->get_in_or_equal(['resolved', 'closed', 'withdrawn'], SQL_PARAMS_QM, 'param', false);
        return $DB->count_records_select('local_rtocompliance_complaints', "status $insql", $params);
    }
);
$complaintsoverdue = $chccount(
    ['local_rtocompliance_complaints'],
    function () use ($DB, $now) {
        [$insql, $params] = $DB->get_in_or_equal(['resolved', 'closed', 'withdrawn'], SQL_PARAMS_QM, 'param', false);
        $params[] = $now;
        return $DB->count_records_select(
            'local_rtocompliance_complaints',
            "status $insql AND targetresolutiondate IS NOT NULL AND targetresolutiondate > 0 AND targetresolutiondate < ?",
            $params
        );
    }
);

// Open appeals (not decided/closed).
$appealsopen = $chccount(
    ['local_rtocompliance_appeals'],
    function () use ($DB) {
        [$insql, $params] = $DB->get_in_or_equal(['decided', 'closed'], SQL_PARAMS_QM, 'param', false);
        return $DB->count_records_select('local_rtocompliance_appeals', "status $insql", $params);
    }
);

// == QA3 — Workforce =================================================

// Working-towards trainers past their 2-year TAE deadline (Std 3.2).
$trainerswtoverdue = $chccount(
    ['local_rtocompliance_trainers'],
    function () use ($DB, $now) {
        return $DB->count_records_select(
            'local_rtocompliance_trainers',
            'taecredential = ? AND wtdeadline IS NOT NULL AND wtdeadline > 0 AND wtdeadline < ?',
            ['Working Towards', $now]
        );
    }
);

// Trainers with stale (or missing) industry currency — older than ~12 months.
$trainersstalecurrency = $chccount(
    ['local_rtocompliance_trainers'],
    function () use ($DB, $now, $d365) {
        return $DB->count_records_select(
            'local_rtocompliance_trainers',
            "status <> 'inactive' AND (industrycurrencydate IS NULL OR industrycurrencydate = 0 OR industrycurrencydate < ?)",
            [$now - $d365]
        );
    }
);

// == QA4 — Governance & Quality ======================================

// Quality Indicator survey response rate for the current year.
$surveytotal = $chccount(
    ['local_rtocompliance_surveys'],
    function () use ($DB, $currentyear) {
        return $DB->count_records('local_rtocompliance_surveys', ['year' => $currentyear]);
    }
);
$surveycompleted = $chccount(
    ['local_rtocompliance_surveys'],
    function () use ($DB, $currentyear) {
        return $DB->count_records('local_rtocompliance_surveys', ['year' => $currentyear, 'status' => 'completed']);
    }
);
$surveyrate = $surveytotal > 0 ? (int) round($surveycompleted / $surveytotal * 100) : 0;

// Open risks, and open risks that are high-severity (likelihood x impact >= 15).
$risksopen = $chccount(
    ['local_rtocompliance_risks'],
    function () use ($DB) {
        return $DB->count_records('local_rtocompliance_risks', ['status' => 'open']);
    }
);
$riskshigh = $chccount(
    ['local_rtocompliance_risks'],
    function () use ($DB) {
        return $DB->count_records_select(
            'local_rtocompliance_risks',
            "status = 'open' AND (likelihood * impact) >= 15"
        );
    }
);

// == Certification & Data ============================================

// Students with recorded results (an enrolment) but an UNVERIFIED USI — blocked from cert issuance.
$usiblocked = $chccount(
    ['local_rtocompliance_students', 'local_rtocompliance_enrolments'],
    function () use ($DB) {
        $sql = "SELECT COUNT(DISTINCT s.id)
                  FROM {local_rtocompliance_students} s
                  JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
                 WHERE s.usi IS NOT NULL AND s.usi <> '' AND s.usiverified = 0";
        return $DB->count_records_sql($sql);
    }
);

// Certificates issued (informational, always green).
$certsissued = $chccount(
    ['local_rtocompliance_certs'],
    function () use ($DB) {
        return $DB->count_records('local_rtocompliance_certs', ['status' => 'issued']);
    }
);

// Students with recorded results but no issued certificate (informational).
$studentsnocert = $chccount(
    ['local_rtocompliance_students', 'local_rtocompliance_enrolments', 'local_rtocompliance_certs'],
    function () use ($DB) {
        $sql = "SELECT COUNT(DISTINCT s.id)
                  FROM {local_rtocompliance_students} s
                  JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
                 WHERE NOT EXISTS (
                       SELECT 1 FROM {local_rtocompliance_certs} c
                        WHERE c.userid = s.userid AND c.status = 'issued')";
        return $DB->count_records_sql($sql);
    }
);

// PRE-ENROLMENT READINESS (v5.9.423): students with recorded results (training under
// way) for whom no completed suitability review exists — i.e. the Standard 2 pre-enrolment
// suitability assessment was not evidenced before training began.
$preenrolgap = $chccount(
    ['local_rtocompliance_students', 'local_rtocompliance_enrolments', 'local_rtocompliance_suitability'],
    function () use ($DB) {
        $sql = "SELECT COUNT(DISTINCT s.id)
                  FROM {local_rtocompliance_students} s
                  JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
                 WHERE NOT EXISTS (
                       SELECT 1 FROM {local_rtocompliance_suitability} su
                        WHERE su.userid = s.userid
                          AND su.timecompleted IS NOT NULL AND su.timecompleted > 0)";
        return $DB->count_records_sql($sql);
    }
);

// ---------------------------------------------------------------------------
// Assemble metric rows. status: good | warn | alert | info. key: counts toward score.
// ---------------------------------------------------------------------------

$url = function ($file) {
    return (new moodle_url('/local/rtocompliance/' . $file))->out(false);
};

$areas = [];
$str = function (string $key, $a = null): string {
    return get_string('hchc_' . $key, 'local_rtocompliance', $a);
};

// QA1
$areas[] = [
    'title' => $str('qa1_title'),
    'ref' => $str('qa1_ref'),
    'color' => 'blue',
    'rows' => [
        [
            'label' => $str('valoverdue_label'),
            'value' => $valoverdue,
            'status' => $valoverdue > 0 ? 'alert' : ($valduesoon > 0 ? 'warn' : 'good'),
            'meaning' => $valoverdue > 0
                ? $str('valoverdue_alert')
                : ($valduesoon > 0
                    ? $str('valoverdue_warn', $valduesoon)
                    : $str('valoverdue_good')),
            'fix' => $url('validation.php'),
            'fixlabel' => $str('valoverdue_fix'),
            'key' => true,
        ],
        [
            'label' => $str('novalidation_label'),
            'value' => $qualsnovalidation,
            'status' => $qualsnovalidation > 0 ? 'warn' : 'good',
            'meaning' => $qualsnovalidation > 0
                ? $str('novalidation_warn', $qualsnovalidation)
                : $str('novalidation_good'),
            'fix' => $url('validation.php'),
            'fixlabel' => $str('novalidation_fix'),
            'key' => false,
        ],
    ],
];

// QA2
$areas[] = [
    'title' => $str('qa2_title'),
    'ref' => $str('qa2_ref'),
    'color' => 'teal',
    'rows' => [
        [
            'label' => $str('incomplete_label'),
            'value' => $studentsincomplete,
            'status' => $studentsincomplete > 0 ? 'warn' : 'good',
            'meaning' => $studentsincomplete > 0
                ? $str('incomplete_warn', $studentsincomplete)
                : $str('incomplete_good'),
            'fix' => $url('students.php'),
            'fixlabel' => $str('incomplete_fix'),
            'key' => true,
        ],
        [
            'label' => $str('preenrol_label'),
            'value' => $preenrolgap,
            'status' => $preenrolgap > 0 ? 'warn' : 'good',
            'meaning' => $preenrolgap > 0
                ? $str('preenrol_warn', $preenrolgap)
                : $str('preenrol_good'),
            'fix' => $url('suitability_bulk.php'),
            'fixlabel' => $str('preenrol_fix'),
            'key' => true,
        ],
        [
            'label' => $str('complaints_label'),
            'value' => $complaintsopen,
            'status' => $complaintsoverdue > 0 ? 'alert' : ($complaintsopen > 0 ? 'warn' : 'good'),
            'meaning' => $complaintsoverdue > 0
                ? $str('complaints_alert', $complaintsoverdue)
                : ($complaintsopen > 0
                    ? $str('complaints_warn', $complaintsopen)
                    : $str('complaints_good')),
            'fix' => $url('complaints.php'),
            'fixlabel' => $str('complaints_fix'),
            'key' => true,
        ],
        [
            'label' => $str('appeals_label'),
            'value' => $appealsopen,
            'status' => $appealsopen > 0 ? 'warn' : 'good',
            'meaning' => $appealsopen > 0
                ? $str('appeals_warn', $appealsopen)
                : $str('appeals_good'),
            'fix' => $url('complaints.php'),
            'fixlabel' => $str('appeals_fix'),
            'key' => true,
        ],
    ],
];

// QA3
$areas[] = [
    'title' => $str('qa3_title'),
    'ref' => $str('qa3_ref'),
    'color' => 'purple',
    'rows' => [
        [
            'label' => $str('wtoverdue_label'),
            'value' => $trainerswtoverdue,
            'status' => $trainerswtoverdue > 0 ? 'alert' : 'good',
            'meaning' => $trainerswtoverdue > 0
                ? $str('wtoverdue_alert', $trainerswtoverdue)
                : $str('wtoverdue_good'),
            'fix' => $url('supervision.php'),
            'fixlabel' => $str('wtoverdue_fix'),
            'key' => true,
        ],
        [
            'label' => $str('currency_label'),
            'value' => $trainersstalecurrency,
            'status' => $trainersstalecurrency > 0 ? 'warn' : 'good',
            'meaning' => $trainersstalecurrency > 0
                ? $str('currency_warn', $trainersstalecurrency)
                : $str('currency_good'),
            'fix' => $url('trainers.php'),
            'fixlabel' => $str('currency_fix'),
            'key' => true,
        ],
    ],
];

// QA4
$surveycounts = (object) ['completed' => $surveycompleted, 'total' => $surveytotal];
$areas[] = [
    'title' => $str('qa4_title'),
    'ref' => $str('qa4_ref'),
    'color' => 'amber',
    'rows' => [
        [
            'label' => $str('survey_label', $currentyear),
            'value' => $str('percent', $surveyrate),
            'status' => $surveytotal > 0 ? ($surveyrate >= 30 ? 'good' : 'warn') : 'warn',
            'meaning' => $surveytotal > 0
                ? ($surveyrate < 30 ? $str('survey_low', $surveycounts) : $str('survey_good', $surveycounts))
                : $str('survey_none'),
            'fix' => $url('qi_report.php'),
            'fixlabel' => $str('survey_fix'),
            'key' => true,
        ],
        [
            'label' => $str('risks_label'),
            'value' => $risksopen,
            'status' => $riskshigh > 0 ? 'alert' : ($risksopen > 0 ? 'warn' : 'good'),
            'meaning' => $riskshigh > 0
                ? $str('risks_alert', (object) ['high' => $riskshigh, 'open' => $risksopen])
                : ($risksopen > 0
                    ? $str('risks_warn', $risksopen)
                    : $str('risks_good')),
            'fix' => $url('risk.php'),
            'fixlabel' => $str('risks_fix'),
            'key' => true,
        ],
    ],
];

// Certification & Data
$areas[] = [
    'title' => $str('cert_title'),
    'ref' => $str('cert_ref'),
    'color' => 'rose',
    'rows' => [
        [
            'label' => $str('usiblocked_label'),
            'value' => $usiblocked,
            'status' => $usiblocked > 0 ? 'alert' : 'good',
            'meaning' => $usiblocked > 0
                ? $str('usiblocked_alert', $usiblocked)
                : $str('usiblocked_good'),
            'fix' => $url('students.php'),
            'fixlabel' => $str('usiblocked_fix'),
            'key' => true,
        ],
        [
            'label' => $str('nocert_label'),
            'value' => $studentsnocert,
            'status' => 'info',
            'meaning' => $studentsnocert > 0
                ? $str('nocert_info', $studentsnocert)
                : $str('nocert_good'),
            'fix' => $url('certificates.php'),
            'fixlabel' => $str('opencerts'),
            'key' => false,
        ],
        [
            'label' => $str('issued_label'),
            'value' => $certsissued,
            'status' => 'info',
            'meaning' => $str('issued_info'),
            'fix' => $url('certificates.php'),
            'fixlabel' => $str('opencerts'),
            'key' => false,
        ],
    ],
];

// ---------------------------------------------------------------------------
// Audit-readiness score — of the KEY checks, how many are currently clear (green).
// ---------------------------------------------------------------------------

$keytotal = 0;
$keyclear = 0;
foreach ($areas as $area) {
    foreach ($area['rows'] as $row) {
        if (!empty($row['key'])) {
            $keytotal++;
            if ($row['status'] === 'good') {
                $keyclear++;
            }
        }
    }
}
$score = $keytotal > 0 ? (int) round($keyclear / $keytotal * 100) : 100;

if ($score >= 90) {
    $verdictclass = 'good';
} else if ($score >= 60) {
    $verdictclass = 'warn';
} else {
    $verdictclass = 'alert';
}

// Ring geometry.
$ringradius = 84;
$ringcirc = 2 * M_PI * $ringradius;
$ringoffset = $ringcirc * (1 - ($score / 100));

// Roll-up chips across all key checks.
$sumgood = 0;
$sumwarn = 0;
$sumalert = 0;
foreach ($areas as $area) {
    foreach ($area['rows'] as $row) {
        if (empty($row['key'])) {
            continue;
        }
        if ($row['status'] === 'good') {
            $sumgood++;
        } else if ($row['status'] === 'warn') {
            $sumwarn++;
        } else if ($row['status'] === 'alert') {
            $sumalert++;
        }
    }
}

// Cards: status pill label and plain-English tooltip for each row.
$cards = [];
foreach ($areas as $area) {
    $rows = [];
    foreach ($area['rows'] as $row) {
        $st = in_array($row['status'], ['good', 'warn', 'alert', 'info']) ? $row['status'] : 'info';
        $rows[] = [
            'status' => $row['status'],
            'value' => (string) $row['value'],
            'label' => $row['label'],
            'pill' => $str('pill_' . $st),
            'pilltip' => $str('tip_' . $st),
            'meaning' => $row['meaning'],
            'fix' => $row['fix'],
            'fixlabel' => $row['fixlabel'],
        ];
    }
    $cards[] = ['color' => $area['color'], 'title' => $area['title'], 'ref' => $area['ref'], 'rows' => $rows];
}

echo $OUTPUT->header();
echo local_rtocompliance_render_nav_header($healthtitle);
echo local_rtocompliance_page_banner($healthtitle);
echo $OUTPUT->render_from_template('local_rtocompliance/help_compliancehealth', [
    'ringradius' => $ringradius,
    'ringcolor' => $verdictclass === 'good' ? '#34d399' : ($verdictclass === 'warn' ? '#fbbf24' : '#fb7185'),
    'ringcirc' => round($ringcirc, 1),
    'ringoffset' => round($ringoffset, 1),
    'score' => $score,
    'verdictclass' => $verdictclass,
    'verdict' => $str('verdict_' . $verdictclass),
    'verdictblurb' => $str('verdict_' . $verdictclass . '_blurb'),
    'clearcount' => $str('clearcount', (object) ['clear' => $keyclear, 'total' => $keytotal]),
    'chipgood' => $str('chip_good', $sumgood),
    'chipwarn' => $str('chip_warn', $sumwarn),
    'chipalert' => $str('chip_alert', $sumalert),
    'cards' => $cards,
    'foot' => $str('foot', userdate($now, get_string('strftimedatetime', 'langconfig'))),
]);
echo $OUTPUT->footer();
