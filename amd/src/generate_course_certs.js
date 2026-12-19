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
 * Generate certificates by course: course picker filter and the credit cost confirmation.
 *
 * @module     local_rtocompliance/generate_course_certs
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {ready, tell} from 'local_rtocompliance/actions';
import {h, fill} from 'local_rtocompliance/dom';

const COST_PER_CERT = 5;
const ROW = 'border-bottom:1px solid #e5e7eb;';
const TD = 'padding:8px 4px;';

/**
 * Wire the course search box and the Go button of the course picker.
 */
export const picker = () => {
    ready(() => {
        const search = document.getElementById('gc-course-search');
        const select = document.getElementById('gc-course-picker');
        const go = document.getElementById('gc-course-go');
        if (!select) {
            return;
        }
        if (search) {
            search.addEventListener('input', () => {
                const q = search.value.toLowerCase().trim();
                let visible = 0;
                select.querySelectorAll('optgroup').forEach((group) => {
                    const label = (group.getAttribute('label') || '').toLowerCase();
                    let any = false;
                    group.querySelectorAll('option').forEach((opt) => {
                        const show = q === '' || opt.textContent.toLowerCase().indexOf(q) !== -1 || label.indexOf(q) !== -1;
                        opt.style.display = show ? '' : 'none';
                        if (show) {
                            any = true;
                            visible++;
                        }
                    });
                    group.style.display = any ? '' : 'none';
                });
                const count = document.getElementById('gc-course-count');
                if (count) {
                    count.textContent = q === '' ? visible + ' courses' : visible + ' matching courses';
                }
            });
        }
        if (go) {
            go.addEventListener('click', (e) => {
                if (!select.value || select.value === '0') {
                    e.preventDefault();
                    tell('Please select a course first.').catch(Notification.exception);
                }
            });
        }
    });
};

/**
 * Show or hide a Bootstrap modal on Bootstrap 5, Bootstrap 4 or neither.
 *
 * @param {HTMLElement} el Modal element.
 * @param {boolean} show Show or hide.
 */
const toggleModal = (el, show) => {
    if (window.bootstrap && window.bootstrap.Modal) {
        const modal = window.bootstrap.Modal.getOrCreateInstance(el);
        if (show) {
            modal.show();
        } else {
            modal.hide();
        }
        return;
    }
    if (window.jQuery && typeof window.jQuery(el).modal === 'function') {
        window.jQuery(el).modal(show ? 'show' : 'hide');
        return;
    }
    el.classList.toggle('show', show);
    el.style.display = show ? 'block' : 'none';
    if (show) {
        el.removeAttribute('aria-hidden');
    } else {
        el.setAttribute('aria-hidden', 'true');
    }
    document.body.classList.toggle('modal-open', show);
};

/**
 * A two-cell table row.
 *
 * @param {string} rowstyle Row style.
 * @param {Array} left Left cell [style, ...content].
 * @param {Array} right Right cell [style, ...content].
 * @returns {HTMLElement}
 */
const row = (rowstyle, left, right) =>
    h('tr', {style: rowstyle}, h('td', {style: left[0]}, left.slice(1)), h('td', {style: right[0]}, right.slice(1)));

/**
 * Credit balance box.
 *
 * @param {number} balance Balance (-2 not configured, -1 unlimited).
 * @param {number} cost This operation's cost.
 * @param {string} creditsurl Credits documentation URL.
 * @returns {Array} Nodes, and whether the balance is enough.
 */
const balanceBox = (balance, cost, creditsurl) => {
    const box = 'border-radius:6px;padding:10px 14px;font-size:0.88rem;';
    if (balance === -2) {
        return [
            [
                h(
                    'div',
                    {style: box + 'background:#fffbeb;border:1px solid #fcd34d;color:#92400e;'},
                    h('strong', null, '\u26A0 Platform not configured.'),
                    ' Credits cannot be checked. Generation will proceed but may fail if credits are insufficient. Visit ',
                    h('em', null, 'Site Administration \u2192 RTO Compliance \u2192 Settings'),
                    ' to connect your account.'
                ),
            ],
            true,
        ];
    }
    if (balance === -1) {
        return [
            [
                h(
                    'div',
                    {style: box + 'background:#f0fdf4;border:1px solid #86efac;color:#166534;'},
                    h('strong', null, '\u2713 Unlimited credits.'),
                    ' No charge will be deducted.'
                ),
            ],
            true,
        ];
    }
    const after = balance - cost;
    const ok = after >= 0;
    const colour = ok ? '#166534' : '#991b1b';
    const border = ok ? '#86efac' : '#fca5a5';
    const nodes = [
        h(
            'div',
            {
                style:
                    'background:' +
                    (ok ? '#f0fdf4' : '#fef2f2') +
                    ';border:1px solid ' +
                    border +
                    ';border-radius:6px;padding:10px 14px;margin-bottom:' +
                    (ok ? '0' : '10px') +
                    ';',
            },
            h(
                'table',
                {style: 'width:100%;border-collapse:collapse;font-size:0.88rem;'},
                row(
                    '',
                    ['color:#4b5563;padding:3px 0;', 'Current balance'],
                    ['text-align:right;font-weight:600;color:#1f2937;', balance.toLocaleString() + ' credits']
                ),
                row(
                    '',
                    ['color:#4b5563;padding:3px 0;', 'This operation'],
                    ['text-align:right;color:#dc2626;', '\u2212' + cost.toLocaleString() + ' credits']
                ),
                row(
                    'border-top:1px solid ' + border + ';',
                    ['padding:4px 0;font-weight:700;color:' + colour + ';', 'Balance after'],
                    ['text-align:right;font-weight:800;color:' + colour + ';', after.toLocaleString() + ' credits']
                )
            )
        ),
    ];
    if (!ok) {
        nodes.push(
            h(
                'div',
                {style: box + 'background:#fef2f2;border:1px solid #fca5a5;color:#7f1d1d;'},
                h('strong', null, '\u26A0 Insufficient credits.'),
                ' You need ',
                h('strong', null, cost.toLocaleString()),
                ' credits but only have ',
                h('strong', null, balance.toLocaleString()),
                '. ',
                h(
                    'a',
                    {href: creditsurl, target: '_blank', rel: 'noopener', style: 'color:#b91c1c;text-decoration:underline;'},
                    'How credits work \u2192'
                )
            )
        );
    }
    return [nodes, ok];
};

/**
 * Build and show the cost confirmation for the ticked students.
 *
 * @param {number} balance Credit balance.
 * @param {string} creditsurl Credits documentation URL.
 */
const showCost = (balance, creditsurl) => {
    const forceregen = document.querySelector('input[name=forceregen]:checked');
    const regen = !!forceregen && forceregen.value === '1';
    const selected = document.querySelectorAll('.cert-checkbox:not(:disabled):checked').length;
    const billable = regen ? selected : document.querySelectorAll('.cert-checkbox.needs-cert:not(:disabled):checked').length;
    const cost = billable * COST_PER_CERT;
    if (selected === 0) {
        tell(
            'Please select at least one student before generating.\n\nStudents without a verified USI cannot be ticked \u2014' +
                ' a nationally recognised certificate cannot be issued without one.'
        ).catch(Notification.exception);
        return;
    }
    const colour = regen ? '#dc2626' : '#2563eb';
    const mode = regen
        ? [
              h('strong', {style: 'color:' + colour + ';'}, 'Force Regenerate'),
              ' — void existing certificates and re-issue new ones',
          ]
        : [h('strong', {style: 'color:' + colour + ';'}, 'Issue Missing'), ' — skip students who already have a certificate'];
    const [balancenodes, enough] = balanceBox(balance, cost, creditsurl);
    fill(
        document.getElementById('rtocCertCostBody'),
        h(
            'div',
            {style: 'background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px 16px;margin-bottom:16px;'},
            h(
                'div',
                {style: 'font-size:0.82rem;text-transform:uppercase;letter-spacing:0.06em;color:#64748b;margin-bottom:4px;'},
                'Mode'
            ),
            h('div', null, mode)
        ),
        h(
            'table',
            {style: 'width:100%;border-collapse:collapse;margin-bottom:16px;'},
            row(ROW, [TD + 'color:#6b7280;', 'Students selected'], [TD + 'text-align:right;font-weight:600;', selected]),
            !regen && selected !== billable
                ? row(
                      ROW,
                      [TD + 'color:#6b7280;', 'Already have a certificate (will be skipped)'],
                      [TD + 'text-align:right;color:#6b7280;', selected - billable]
                  )
                : null,
            row(ROW, [TD + 'color:#374151;', 'Certificates to generate'], [TD + 'text-align:right;font-weight:700;', billable]),
            row(
                ROW,
                [TD + 'color:#374151;', 'Credit cost per certificate'],
                [TD + 'text-align:right;', '5 credits ', h('span', {style: 'color:#6b7280;'}, '(\u2248 A$0.50)')]
            ),
            row(
                'background:#fef9ec;',
                ['padding:10px 4px;font-weight:700;font-size:1.05rem;', 'Total credit cost'],
                [
                    'padding:10px 4px;text-align:right;font-weight:800;font-size:1.1rem;color:#b45309;',
                    cost.toLocaleString() + ' credits ',
                    h(
                        'span',
                        {style: 'font-weight:600;font-size:0.85rem;color:#92400e;'},
                        '(\u2248 A$' + (cost * 0.1).toFixed(2) + ')'
                    ),
                ]
            )
        ),
        balancenodes
    );
    document.getElementById('rtocCertCostConfirmBtn').disabled = !enough;
    toggleModal(document.getElementById('rtocCertCostModal'), true);
};

/**
 * Wire the Generate button and the confirmation modal.
 *
 * @param {number} balance Credit balance (-2 not configured, -1 unlimited).
 * @param {string} creditsurl Credits documentation URL.
 */
export const confirm = (balance, creditsurl) => {
    ready(() => {
        const generate = document.getElementById('rtoc-gencert-btn');
        const ok = document.getElementById('rtocCertCostConfirmBtn');
        const modal = document.getElementById('rtocCertCostModal');
        if (!generate || !ok || !modal) {
            return;
        }
        generate.addEventListener('click', () => showCost(balance, creditsurl));
        ok.addEventListener('click', () => {
            toggleModal(modal, false);
            generate.closest('form').submit();
        });
    });
};
