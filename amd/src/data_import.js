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
 * AVETMISS data import pages: over-enrolment removal progress and search, NAT verification filter,
 * and the archive auto-enrol confirmation.
 *
 * @module     local_rtocompliance/data_import
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {ask, ready} from 'local_rtocompliance/actions';
import {h, fill} from 'local_rtocompliance/dom';

/**
 * Apply the queued over-enrolment removals in chunks and show progress.
 *
 * @param {Object} cfg Settings.
 * @param {string} cfg.batchid Batch id.
 * @param {number} cfg.total Expected total from the URL.
 * @param {string} cfg.ajaxurl Endpoint.
 * @param {string} cfg.backurl Back to import URL.
 */
export const foeProgress = (cfg) => {
    let done = 0;
    let errors = 0;
    let completions = 0;
    let dbtotal = 0;
    let known = false;
    const back = () => h('a', {href: cfg.backurl}, 'Back to Import');

    const nextChunk = async() => {
        const bar = document.getElementById('foe-bar');
        const status = document.getElementById('foe-status');
        const count = document.getElementById('foe-count');
        const fd = new FormData();
        fd.append('action', 'foe_apply_chunk');
        fd.append('batchid', cfg.batchid);
        fd.append('sesskey', M.cfg.sesskey);
        let d = null;
        try {
            const response = await fetch(cfg.ajaxurl, {method: 'POST', body: fd});
            d = await response.json();
        } catch (e) {
            fill(
                status,
                h('span', {className: 'text-danger'}, h('strong', null, 'Error:'), ' ' + e.message),
                ' — reload the page to retry.'
            );
            return;
        }
        if (d.batch_empty) {
            bar.classList.remove('progress-bar-animated', 'progress-bar-striped');
            bar.classList.add('bg-warning');
            bar.style.width = '100%';
            bar.textContent = '0%';
            fill(
                status,
                h(
                    'span',
                    {className: 'text-danger'},
                    h('strong', null, '\u26A0 No pending rows found.'),
                    ' The unenrolments were not queued — please go back and click \u201CFix Over-Enrolments\u201D again. (',
                    back(),
                    ')'
                )
            );
            count.textContent = '0';
            return;
        }
        if (!known) {
            dbtotal = d.total;
            known = true;
            count.textContent = dbtotal;
        }
        done += d.processed;
        errors += d.errors;
        completions += d.completions;
        const total = dbtotal > 0 ? dbtotal : cfg.total;
        const pct = total > 0 ? Math.min(100, Math.round(((total - d.remaining) / total) * 100)) : 100;
        bar.style.width = Math.max(pct, 1) + '%';
        bar.textContent = pct + '%';
        bar.setAttribute('aria-valuenow', pct);
        status.textContent =
            total - d.remaining + ' of ' + total + ' removed' + (errors ? ' (' + errors + ' error(s))' : '') + '…';
        if (!d.finished) {
            setTimeout(() => {
                nextChunk().catch(Notification.exception);
            }, 250);
            return;
        }
        bar.classList.remove('progress-bar-animated', 'progress-bar-striped');
        let message = done + ' over-enrolment(s) removed';
        if (completions > 0) {
            message += ', ' + completions + ' phantom completion record(s) cleared';
        }
        if (errors > 0) {
            message += ' (' + errors + ' error(s) — check Moodle debugging log)';
        }
        fill(
            status,
            h('strong', {className: 'text-success'}, '\u2713 Done!'),
            ' ' + message + '. ',
            h('a', {href: cfg.backurl}, 'Back to Import \u2192')
        );
        count.textContent = done;
    };
    ready(() => {
        nextChunk().catch(Notification.exception);
    });
};

/**
 * Search box over the flagged over-enrolment rows.
 */
export const foeFilter = () => {
    ready(() => {
        const box = document.getElementById('foe-search');
        if (!box) {
            return;
        }
        const run = () => {
            const q = (box.value || '').toLowerCase().trim();
            const rows = document.querySelectorAll('tr[data-foe-search]');
            let shown = 0;
            rows.forEach((tr) => {
                const match = !q || tr.getAttribute('data-foe-search').indexOf(q) !== -1;
                tr.style.display = match ? '' : 'none';
                if (match) {
                    shown++;
                }
            });
            const label = document.getElementById('foe-match-count');
            if (label) {
                label.textContent = q ? shown + ' of ' + rows.length + ' row' + (rows.length !== 1 ? 's' : '') + ' match' : '';
            }
            document.querySelectorAll('.foe-cat-table').forEach((table) => {
                const visible = Array.from(table.querySelectorAll('tr[data-foe-search]')).some(
                    (r) => r.style.display !== 'none'
                );
                const wrap = table.closest('.table-responsive');
                const heading = wrap ? wrap.previousElementSibling : null;
                if (wrap) {
                    wrap.style.display = visible ? '' : 'none';
                }
                if (heading && heading.classList.contains('foe-cat-heading')) {
                    heading.style.display = visible ? '' : 'none';
                }
            });
        };
        box.addEventListener('input', run);
        const clear = document.getElementById('foe-search-clear');
        if (clear) {
            clear.addEventListener('click', () => {
                box.value = '';
                run();
            });
        }
        box.focus();
    });
};

/**
 * NAT verification results filter buttons (issues, all, complete).
 */
export const verifyFilter = () => {
    const apply = (filter) => {
        document.querySelectorAll('.verify-row').forEach((row) => {
            const status = row.getAttribute('data-status');
            let show = status !== 'ok';
            if (filter === 'all') {
                show = true;
            } else if (filter === 'ok') {
                show = status === 'ok';
            }
            row.style.display = show ? '' : 'none';
        });
        document.querySelectorAll('.verify-filter-btn').forEach((button) => {
            button.classList.toggle('btn-primary', button.getAttribute('data-filter') === filter);
            button.classList.toggle('btn-outline-secondary', button.getAttribute('data-filter') !== filter);
        });
    };
    ready(() => {
        document.querySelectorAll('.verify-filter-btn').forEach((button) => {
            button.addEventListener('click', () => apply(button.getAttribute('data-filter')));
        });
        apply('issues');
    });
};

/**
 * Confirm before enrolling students from matched archive intakes.
 *
 * @param {string} skipurl URL that skips to the results.
 * @param {number} n Number of matched intakes.
 */
export const autoenrolGuard = (skipurl, n) => {
    ready(() => {
        const form = document.getElementById('rtoc-autoenrol-form');
        if (!form) {
            return;
        }
        form.addEventListener('submit', async(e) => {
            if (form.dataset.rtocConfirmed) {
                return;
            }
            e.preventDefault();
            if (form.querySelectorAll('input[name="qualcodes[]"]').length === 0) {
                if (await ask('No AUTO matches \u2014 no students will be enrolled.\nContinue to skip to results.')) {
                    window.location.href = skipurl;
                }
                return;
            }
            if (await ask('Enrol students from ' + n + ' matched archive intake' + (n !== 1 ? 's' : '') + '?')) {
                form.dataset.rtocConfirmed = '1';
                form.submit();
            }
        });
    });
};
