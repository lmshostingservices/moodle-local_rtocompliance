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
 * Hook callback for before_footer_html_generation.
 *
 * This is the Moodle 5.0+ compatible hook callback that replaces the
 * legacy local_rtocompliance_before_footer() callback in lib.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance\hook;

defined('MOODLE_INTERNAL') || die();

/**
 * Hook callbacks for local_rtocompliance before_footer_html_generation.
 */
class before_footer_html_generation {
    /**
     * Callback for core\hook\output\before_footer_html_generation hook.
     *
     * Injects on RTOC pages only:
     *  1. Table sorting JavaScript.
     *
     * v3.8.67+: Sidebar is rendered server-side by render_nav_header() as a flex child.
     * No sidebar HTML injection is done here — only table-sort JS.
     *
     * IMPORTANT: Do NOT add any site-wide JS here. Pre-defining core/first or
     * overriding requirejs.onError in the footer breaks Moodle's primary/secondary
     * navigation by replacing the real core/first module with a noop before Moodle's
     * async AMD loader has finished fetching it. See upgrade.php v3.7.78 and v3.8.19.
     *
     * @param \core\hook\output\before_footer_html_generation $hook The hook object.
     */
    public static function callback(\core\hook\output\before_footer_html_generation $hook): void {
        global $PAGE, $CFG, $DB, $USER;

        // PAGE-URL-GUARD (v6.3.32): this was written as empty($PAGE->url), which is
        // ALWAYS TRUE. moodle_page declares __get() but no __isset(), and empty() asks
        // __isset() first - so on every supported Moodle version PHP answered "not set"
        // for a perfectly good url object and this callback returned immediately, every
        // time. Verified on Moodle 4.4.12 and 5.2.2. $PAGE->has_set_url() is Moodle's own
        // API for the question. (db/upgrade.php records the same guard being removed from
        // render_sidebar() at v4.0.3 for the same reason; it crept back in here.)
        if (!$PAGE->has_set_url()) {
            return;
        }

        $path = $PAGE->url->get_path();

        // ── MISSING AVETMISS DATA PROMPT (v5.9.440) — site-wide student nudge ──────────
        // A logged-in student whose AVETMISS profile is incomplete gets a modal prompting
        // them to complete it (and telling them where to download their certificates). It
        // never shows on the profile page itself, and appears once per browser session
        // (the external js/avetmiss_prompt.js reveals it and remembers "Remind me later").
        // The primary button is a plain link, so a student can always reach their profile.
        //
        // PROMPT-OBEYS-ENFORCEMENT (v6.6.3): the prompt used to run its OWN eligibility
        // check - any non-admin with a students row and a blank field - so it ignored the
        // "Student data enforcement" switch, the staff bypass capability, "log in as",
        // the nationally-recognised-training condition and the configured mandatory field
        // list (it always demanded the USI, which the lock deliberately does not). It was
        // dead code until the v6.3.32 PAGE-URL-GUARD fix made this callback run, which is
        // when sites with enforcement switched off started seeing it. It now asks the
        // lock's own predicate, so the prompt and the lock can never disagree about who
        // is held or for what. The config.php emergency switch silences it too.
        $missing = [];
        if (
            isloggedin() && !isguestuser() && !is_siteadmin()
                && empty($CFG->local_rtocompliance_disable_profile_gate)
                && get_config('local_rtocompliance', 'enforceprofile')
                && strpos($path, '/local/rtocompliance/my_profile.php') === false
        ) {
            require_once($CFG->dirroot . '/local/rtocompliance/lib.php');
            $gate = local_rtocompliance_profile_gate_applies((int)$USER->id);
            if ($gate !== false && !empty($gate['missing'])) {
                $missing = array_values($gate['missing']);
            }
        }
        if (!empty($missing)) {
            $profileurl = (new \moodle_url('/local/rtocompliance/my_profile.php'))->out(false);
            $items = '';
            foreach (array_slice($missing, 0, 8) as $mlbl) {
                $items .= '<li>' . s($mlbl) . '</li>';
            }
            if (count($missing) > 8) {
                $items .= '<li>&hellip;and ' . (count($missing) - 8) . ' more</li>';
            }
            $hook->add_html(
                '<div id="rtoc-avetmiss-modal" class="rtoc-avm-backdrop" role="dialog" aria-modal="true" aria-labelledby="rtoc-avm-title">
  <div class="rtoc-avm-card">
    <div class="rtoc-avm-head"><div class="rtoc-avm-icon">!</div><h2 id="rtoc-avm-title">Complete your student details</h2></div>
    <p class="rtoc-avm-lead">Before you continue, please complete your required student information. Your training provider needs this to report your training correctly and to issue your certificates.</p>
    <p class="rtoc-avm-sub">Still needed (' . count($missing) . '):</p>
    <ul class="rtoc-avm-list">' . $items . '</ul>
    <div class="rtoc-avm-tip">&#128196; <strong>Your certificates:</strong> once your details are complete, you can download your certificates any time from your profile menu &mdash; click your initials in the top-right corner and open your certificates.</div>
    <div class="rtoc-avm-actions">
      <a class="rtoc-avm-btn-primary" href="' . s($profileurl) . '">Complete my details now</a>
      <button type="button" class="rtoc-avm-btn-secondary" id="rtoc-avm-later">Remind me later</button>
    </div>
  </div>
</div>'
            );
            $PAGE->requires->js_call_amd('local_rtocompliance/avetmiss_prompt', 'init');
        }

        // ── ENROLLED USERS PAGE: inject "Fix Placeholder Student Names" banner ──
        // FIX-ENROL-BANNER (v4.9.188): The standard Moodle Enrolled Users /
        // Participants page shows placeholder accounts ("Student 0000005776")
        // when NAT auto-enrol ran without a NAT00080 file.  We inject a floating
        // orange banner so admins can fix names without navigating away.
        //
        // URL patterns vary by Moodle version and URL rewriting config:
        // enrol/index.php?id=N   — Moodle 3.x / 4.x enrolment management
        // user/index.php?id=N    — Participants page (older Moodle / some themes)
        // Pagetype is the most reliable signal regardless of URL rewriting.
        $isenrolpage = (
            strpos($path, '/enrol/index.php') !== false ||
            strpos($path, '/user/index.php') !== false ||
            ($PAGE->pagetype ?? '') === 'enrol-index' ||
            ($PAGE->pagetype ?? '') === 'user-index'
        );
        if ($isenrolpage) {
            $courseid = (int)($PAGE->url->get_param('id') ?? 0);
            if ($courseid > 0) {
                // Count placeholder accounts enrolled in this course.
                // Uses indexed columns — fast even on large sites.
                $placeholdercount = (int)$DB->count_records_sql(
                    "SELECT COUNT(u.id)
                       FROM {user} u
                       JOIN {user_enrolments} ue ON ue.userid = u.id
                       JOIN {enrol} e ON e.id = ue.enrolid
                      WHERE e.courseid = :courseid
                        AND u.firstname = 'Student'
                        AND " . $DB->sql_isnotempty('u', 'idnumber', false, false),
                    ['courseid' => $courseid]
                );

                if ($placeholdercount > 0) {
                    $PAGE->requires->js_call_amd('local_rtocompliance/actions', 'init');
                    $repairurl = new \moodle_url('/local/rtocompliance/data_import.php');
                    $sesskey   = sesskey();
                    $noun      = $placeholdercount === 1 ? 'account' : 'accounts';
                    $hook->add_html(
                        '
<div id="rtoc-repairnames-banner">
  <button type="button" class="rtoc-dismiss" data-rtoc-remove="rtoc-repairnames-banner" title="Dismiss">&times;</button>
  <p><strong>' . $placeholdercount . ' placeholder student ' . s($noun) . ' found</strong><br>
  Names show as &ldquo;Student 0000005776&rdquo; because the NAT00080 file was not included in the original import.</p>
  <form method="post" action="' . s($repairurl->out(false)) . '">
    <input type="hidden" name="sesskey" value="' . s($sesskey) . '">
    <input type="hidden" name="action"  value="repairnames">
    <button type="submit">Fix Student Names Now</button>
  </form>
</div>'
                    );
                }
            }
        }

        // ── RTOC PAGES: table-sort and tables JS ─────────────────────────────
        if (strpos($path, '/local/rtocompliance/') === false) {
            return;
        }

        // Version 3.8.67+: Sidebar is rendered server-side by render_nav_header() as a flex child.
        // No sidebar injection needed here. Only table-sort JS is appended.
        require_once($CFG->dirroot . '/local/rtocompliance/lib.php');

        // Version 4.4.26 CSP-TABLESORTER: Moodle 4.3+ blocks inline <script> blocks that
        // lack a server-issued nonce (CSP directive: script-src 'self'). The old
        // $sorting_script heredoc injected an inline <script> block via add_html(),
        // which fires on every RTOC page — including trainers.php — and was being
        // silently blocked by the browser, making the page appear blank.
        // Fix: the JS is now served from js/tablesorter.js (same-origin, always
        // allowed by 'self'). We output a plain <script src="..."> tag instead.
        $PAGE->requires->js_call_amd('local_rtocompliance/table_sorter', 'init');

        // Delegated data-rtoc-* behaviours (confirm, autosubmit, toggles, page handlers)
        // that replace inline event handler attributes on every plugin page.
        $PAGE->requires->js_call_amd('local_rtocompliance/actions', 'init');

        // Version 4.4.40 TABLES-FOOTER: tables.js must load on every plugin page, including
        // trainer_dashboard.php which uses $OUTPUT->header() directly and never calls
        // render_nav_header(). init() in tables.js is fully idempotent — the
        // closestScrollContainer + addToolbar duplicate-guard make a second run a no-op
        // on pages that already received tables.js via render_nav_header().
        $PAGE->requires->js_call_amd('local_rtocompliance/tables', 'init');

        // ── SAVED OPERATIONAL TABLE VIEWS ────────────────────────────────────
        // The registry is deliberately the source of truth. Do not expose
        // saved-view controls on an arbitrary plugin page: fields() contains
        // only query names which the corresponding page can safely replay.
        // The configuration is data attributes rather than an inline script,
        // keeping this compatible with Moodle installations using a strict CSP.
        $savedviewspage = pathinfo(basename($path), PATHINFO_FILENAME);
        $savedviewsclass = '\\local_rtocompliance\\local\\saved_view_pages';
        $savedviewsaccess = false;
        if (class_exists($savedviewsclass) && method_exists($savedviewsclass, 'can_access')) {
            $savedviewsaccess = $savedviewsclass::can_access($savedviewspage);
        }
        if ($savedviewsaccess && $savedviewsclass::supported($savedviewspage)) {
            $registeredfields = $savedviewsclass::fields($savedviewspage);
            $allowedfields = [];
            if (is_array($registeredfields)) {
                foreach ($registeredfields as $fieldkey => $fieldvalue) {
                    // Registry implementations may use either ['status', ...]
                    // or ['status' => 'Status']; only the name is sent.
                    $field = is_int($fieldkey) ? $fieldvalue : $fieldkey;
                    if (is_string($field) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $field)) {
                        $allowedfields[] = $field;
                    }
                }
            }
            $allowedfields = array_values(array_unique($allowedfields));
            $fieldsjson = json_encode(
                $allowedfields,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
            if ($fieldsjson === false) {
                $fieldsjson = '[]';
            }
            $savedviewsendpoint = 'local_rtocompliance_saved_view';
            $savedviewscss = (new \moodle_url('/local/rtocompliance/styles/savedviews.css'))->out();
            $hook->add_html(
                '<link rel="stylesheet" href="' . s($savedviewscss) . '">' .
                '<div id="rtoc-savedviews-config" hidden data-rtoc-savedviews-config="1"' .
                ' data-page="' . s($savedviewspage) . '"' .
                ' data-allowed-fields="' . s($fieldsjson) . '"' .
                ' data-endpoint="' . s($savedviewsendpoint) . '"' .
                ' data-sesskey="' . s(sesskey()) . '"></div>'
            );
            $PAGE->requires->js_call_amd('local_rtocompliance/saved_views', 'init');
        }
    }
}
