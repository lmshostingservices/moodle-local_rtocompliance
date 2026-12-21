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
import {loadStrings, fmt, fmtNodes} from 'local_rtocompliance/lang';

const COST_PER_CERT = 5;
const ROW = 'border-bottom:1px solid #e5e7eb;';
const TD = 'padding:8px 4px;';
const STRINGS = [
    'selectcourse',
    'courses',
    'matchingcourses',
    'notconfigured',
    'notconfigured_help',
    'settingspath',
    'unlimited',
    'nocharge',
    'currentbalance',
    'ncredits',
    'thisoperation',
    'minuscredits',
    'balanceafter',
    'insufficient',
    'insufficient_help',
    'howcredits',
    'selectstudent',
    'selectstudent_usi',
    'forceregen',
    'forceregen_help',
    'issuemissing',
    'issuemissing_help',
    'mode',
    'studentsselected',
    'alreadyhave',
    'togenerate',
    'costper',
    'aud',
    'totalcost',
];
// Language strings, loaded once by strings().
let S = {};
let stringsPromise = null;

/**
 * Load this module's language strings once.
 *
 * @returns {Promise<Object>}
 */
const strings = () => {
    if (!stringsPromise) {
        stringsPromise = loadStrings('js_generate_course_certs_', STRINGS).then((loaded) => {
            S = loaded;
            return S;
        });
    }
    return stringsPromise;
};

/**
 * Wire the course search box and the Go button of the course picker.
 */
export const picker = () => {
    ready(() => {
        strings()
            .then(() => {
                wirePicker();
                return S;
            })
            .catch(Notification.exception);
    });
};

/**
 * Wire the course picker once the strings are loaded.
 */
const wirePicker = () => {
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
                count.textContent = fmt(q === '' ? S.courses : S.matchingcourses, visible);
            }
        });
    }
    if (go) {
        go.addEventListener('click', (e) => {
            if (!select.value || select.value === '0') {
                e.preventDefault();
                tell(S.selectcourse).catch(Notification.exception);
            }
        });
    }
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
                    h('strong', null, S.notconfigured),
                    ' ',
                    fmtNodes(S.notconfigured_help, h('em', null, S.settingspath))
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
                    h('strong', null, S.unlimited),
                    ' ',
                    S.nocharge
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
                    ['color:#4b5563;padding:3px 0;', S.currentbalance],
                    ['text-align:right;font-weight:600;color:#1f2937;', fmt(S.ncredits, balance.toLocaleString())]
                ),
                row(
                    '',
                    ['color:#4b5563;padding:3px 0;', S.thisoperation],
                    ['text-align:right;color:#dc2626;', fmt(S.minuscredits, cost.toLocaleString())]
                ),
                row(
                    'border-top:1px solid ' + border + ';',
                    ['padding:4px 0;font-weight:700;color:' + colour + ';', S.balanceafter],
                    ['text-align:right;font-weight:800;color:' + colour + ';', fmt(S.ncredits, after.toLocaleString())]
                )
            )
        ),
    ];
    if (!ok) {
        nodes.push(
            h(
                'div',
                {style: box + 'background:#fef2f2;border:1px solid #fca5a5;color:#7f1d1d;'},
                h('strong', null, S.insufficient),
                ' ',
                fmtNodes(S.insufficient_help, {
                    need: h('strong', null, cost.toLocaleString()),
                    have: h('strong', null, balance.toLocaleString()),
                }),
                ' ',
                h(
                    'a',
                    {href: creditsurl, target: '_blank', rel: 'noopener', style: 'color:#b91c1c;text-decoration:underline;'},
                    S.howcredits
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
        tell(S.selectstudent + '\n\n' + S.selectstudent_usi).catch(Notification.exception);
        return;
    }
    const colour = regen ? '#dc2626' : '#2563eb';
    const mode = regen
        ? [h('strong', {style: 'color:' + colour + ';'}, S.forceregen), ' ', S.forceregen_help]
        : [h('strong', {style: 'color:' + colour + ';'}, S.issuemissing), ' ', S.issuemissing_help];
    const [balancenodes, enough] = balanceBox(balance, cost, creditsurl);
    fill(
        document.getElementById('rtocCertCostBody'),
        h(
            'div',
            {style: 'background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px 16px;margin-bottom:16px;'},
            h(
                'div',
                {style: 'font-size:0.82rem;text-transform:uppercase;letter-spacing:0.06em;color:#64748b;margin-bottom:4px;'},
                S.mode
            ),
            h('div', null, mode)
        ),
        h(
            'table',
            {style: 'width:100%;border-collapse:collapse;margin-bottom:16px;'},
            row(ROW, [TD + 'color:#6b7280;', S.studentsselected], [TD + 'text-align:right;font-weight:600;', selected]),
            !regen && selected !== billable
                ? row(
                      ROW,
                      [TD + 'color:#6b7280;', S.alreadyhave],
                      [TD + 'text-align:right;color:#6b7280;', selected - billable]
                  )
                : null,
            row(ROW, [TD + 'color:#374151;', S.togenerate], [TD + 'text-align:right;font-weight:700;', billable]),
            row(
                ROW,
                [TD + 'color:#374151;', S.costper],
                [
                    TD + 'text-align:right;',
                    fmt(S.ncredits, COST_PER_CERT),
                    ' ',
                    h('span', {style: 'color:#6b7280;'}, fmt(S.aud, '0.50')),
                ]
            ),
            row(
                'background:#fef9ec;',
                ['padding:10px 4px;font-weight:700;font-size:1.05rem;', S.totalcost],
                [
                    'padding:10px 4px;text-align:right;font-weight:800;font-size:1.1rem;color:#b45309;',
                    fmt(S.ncredits, cost.toLocaleString()),
                    ' ',
                    h(
                        'span',
                        {style: 'font-weight:600;font-size:0.85rem;color:#92400e;'},
                        fmt(S.aud, (cost * 0.1).toFixed(2))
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
        strings()
            .then(() => {
                wireConfirm(balance, creditsurl);
                return S;
            })
            .catch(Notification.exception);
    });
};

/**
 * Wire the Generate button and the modal once the strings are loaded.
 *
 * @param {number} balance Credit balance (-2 not configured, -1 unlimited).
 * @param {string} creditsurl Credits documentation URL.
 */
const wireConfirm = (balance, creditsurl) => {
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
};
