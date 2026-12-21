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
 * Weekly compliance-alert digest.
 *
 * Computes the key audit-readiness risk signals (the same ones shown on the
 * Compliance Health command centre) and, when any need attention, emails a
 * plain-English digest to the site administrators (plus any extra address set
 * in the 'alertemail' config) with a link to the Compliance Health page.
 *
 * Fully read-only and defensively guarded — a missing table or a mail failure
 * can never break the cron run. When everything is clear it sends nothing (to
 * avoid alert fatigue) and just notes it in the task trace.
 *
 * @package    local_rtocompliance
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Weekly compliance-alert digest email to administrators.
 *
 * @package    local_rtocompliance
 */
class compliance_alert_task extends \core\task\scheduled_task {
    /**
     * Task name shown in the scheduled tasks admin page.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_compliance_alert', 'local_rtocompliance');
    }

    /**
     * Run the compliance checks and email the digest when something needs attention.
     */
    public function execute() {
        global $DB, $CFG, $OUTPUT;

        // Master on/off (default on). Set config 'compliancealerts' to 0 to disable.
        $enabled = get_config('local_rtocompliance', 'compliancealerts');
        if ($enabled === '0' || $enabled === 0) {
            mtrace('  [compliance_alert] disabled by config — skipping.');
            return;
        }

        $dbman = $DB->get_manager();
        $now   = time();

        // Small guarded counter.
        $count = function (string $table, string $select, array $params) use ($DB, $dbman): int {
            try {
                if (!$dbman->table_exists($table)) {
                    return 0;
                }
                return (int) $DB->count_records_select($table, $select, $params);
            } catch (\Throwable $e) {
                return 0;
            }
        };

        $alerts = [];

        // QA1 — validations overdue.
        $n = $count(
            'local_rtocompliance_validations',
            'nextduedate IS NOT NULL AND nextduedate > 0 AND nextduedate < :now',
            ['now' => $now]
        );
        if ($n > 0) {
            $alerts[] = [$n, get_string('tca_alert_validations', 'local_rtocompliance'),
                '/local/rtocompliance/validation.php'];
        }

        // QA3 — working-towards trainers past their 2-year TAE deadline.
        $n = $count(
            'local_rtocompliance_trainers',
            "taecredential = :wt AND wtdeadline IS NOT NULL AND wtdeadline > 0 AND wtdeadline < :now",
            ['wt' => 'Working Towards', 'now' => $now]
        );
        if ($n > 0) {
            $alerts[] = [$n, get_string('tca_alert_wtdeadline', 'local_rtocompliance'),
                '/local/rtocompliance/supervision.php'];
        }

        // QA3 — stale industry currency (older than 365 days).
        $n = $count(
            'local_rtocompliance_trainers',
            "(industrycurrencydate IS NULL OR industrycurrencydate < :cut) AND (status IS NULL OR status <> :inactive)",
            ['cut' => $now - (365 * 86400), 'inactive' => 'inactive']
        );
        if ($n > 0) {
            $alerts[] = [$n, get_string('tca_alert_currency', 'local_rtocompliance'),
                '/local/rtocompliance/trainers.php'];
        }

        // Certification — students with recorded results but an unverified USI (cert-blocking).
        try {
            if (
                $dbman->table_exists('local_rtocompliance_students')
                && $dbman->table_exists('local_rtocompliance_enrolments')
            ) {
                $blocked = (int) $DB->count_records_sql(
                    "SELECT COUNT(DISTINCT s.id)
                       FROM {local_rtocompliance_students} s
                       JOIN {local_rtocompliance_enrolments} e ON e.studentid = s.id
                      WHERE s.usi IS NOT NULL AND s.usi <> '' AND s.usiverified = 0"
                );
                if ($blocked > 0) {
                    $alerts[] = [$blocked, get_string('tca_alert_usi', 'local_rtocompliance'),
                        '/local/rtocompliance/students.php'];
                }
            }
        } catch (\Throwable $e) {
            debugging('compliance_alert usi-blocked query failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        // Certification — certs past the 30-day issuance SLA.
        $n = $count(
            'local_rtocompliance_certs',
            'timecompleted IS NOT NULL AND timecompleted > 0 AND timecompleted < :cut AND (timeissued IS NULL OR timeissued = 0)',
            ['cut' => $now - (30 * 86400)]
        );
        if ($n > 0) {
            $alerts[] = [$n, get_string('tca_alert_certs', 'local_rtocompliance'),
                '/local/rtocompliance/certificates.php'];
        }

        // QA2 — incomplete AVETMISS student profiles.
        $n = $count('local_rtocompliance_students', 'profilecomplete = 0', []);
        if ($n > 0) {
            $alerts[] = [$n, get_string('tca_alert_avetmiss', 'local_rtocompliance'),
                '/local/rtocompliance/students.php'];
        }

        if (empty($alerts)) {
            mtrace('  [compliance_alert] all key compliance checks clear — no digest sent.');
            return;
        }

        mtrace('  [compliance_alert] ' . count($alerts) . ' area(s) need attention — sending digest.');

        // ── Build recipients ─────────────────────────────────────────────────
        $recipients = [];
        try {
            foreach (get_admins() as $admin) {
                $recipients[$admin->id] = $admin;
            }
        } catch (\Throwable $e) {
            debugging('compliance_alert get_admins failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        // Optional extra address configured by the RTO.
        $extra = trim((string) get_config('local_rtocompliance', 'alertemail'));
        if ($extra !== '' && validate_email($extra)) {
            $fake = \core_user::get_noreply_user();
            $u = clone $fake;
            $u->id = -1;
            $u->email = $extra;
            $u->firstname = 'RTO';
            $u->lastname = 'Compliance';
            $u->maildisplay = 1;
            $recipients['extra'] = $u;
        }
        if (empty($recipients)) {
            mtrace('  [compliance_alert] no recipients resolved — skipping send.');
            return;
        }

        // ── Build message ────────────────────────────────────────────────────
        $healthurl = $CFG->wwwroot . '/local/rtocompliance/compliance_health.php';
        $rtoname   = trim((string) get_config('local_rtocompliance', 'rtoname'));
        $subject   = get_string(
            $rtoname !== '' ? 'tca_subject_rto' : 'tca_subject',
            'local_rtocompliance',
            (object) ['count' => count($alerts), 'rtoname' => $rtoname]
        );

        $textlines = [get_string('tca_text_intro', 'local_rtocompliance'), ''];
        $rows = [];
        foreach ($alerts as [$num, $desc, $path]) {
            $textlines[] = '  • ' . $num . ' ' . $desc;
            $rows[] = ['num' => (int) $num, 'desc' => $desc, 'url' => $CFG->wwwroot . $path];
        }
        $textlines[] = '';
        $textlines[] = get_string('tca_text_health', 'local_rtocompliance', $healthurl);
        $textbody = implode("\n", $textlines);

        $htmlbody = $OUTPUT->render_from_template('local_rtocompliance/compliance_alert_email', [
            'intro' => get_string(
                $rtoname !== '' ? 'tca_html_intro_rto' : 'tca_html_intro',
                'local_rtocompliance',
                (object) ['count' => count($alerts), 'rtoname' => s($rtoname)]
            ),
            'rows' => $rows,
            'healthurl' => $healthurl,
        ]);

        $from = \core_user::get_noreply_user();
        $sent = 0;
        foreach ($recipients as $to) {
            try {
                if (email_to_user($to, $from, $subject, $textbody, $htmlbody)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                debugging('compliance_alert email_to_user failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        mtrace('  [compliance_alert] digest sent to ' . $sent . ' recipient(s).');
    }
}
