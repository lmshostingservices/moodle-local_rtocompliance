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
 * Student Support (Standards 2.3-2.6): organisation-level checklists and cover dashboard.
 *
 * @module     local_rtocompliance/student_support
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';
import {loadStrings, fmt} from 'local_rtocompliance/lang';
import Notification from 'core/notification';

// Item identifiers are stored in the saved state, so they stay as they are; each has a
// language string (js_student_support_<label>) for what is shown.
const LISTS = {
    supportServices: {
        container: 'rtoSupportServices',
        items: [
            {id: 'One-on-one trainer support', label: 'item_ss1'},
            {id: 'Scheduled tutorials and workshops', label: 'item_ss2'},
            {id: 'Additional coaching', label: 'item_ss3'},
            {id: 'Mentoring', label: 'item_ss4'},
            {id: 'LMS guidance', label: 'item_ss5'},
            {id: 'Software support', label: 'item_ss6'},
            {id: 'LLN assessment prior to enrolment', label: 'item_ss7'},
            {id: 'Individual LLN support', label: 'item_ss8'},
            {id: 'Referral to LLN specialists', label: 'item_ss9'},
        ],
    },
    adjustments: {
        container: 'rtoAdjustmentsList',
        items: [
            {id: 'Extended time', label: 'item_adj1'},
            {id: 'Alternative assessment', label: 'item_adj2'},
            {id: 'Assistive technology', label: 'item_adj3'},
            {id: 'Modified materials', label: 'item_adj4'},
            {id: 'Flexible learning', label: 'item_adj5'},
        ],
    },
    wellbeing: {
        container: 'rtoWellbeingSupport',
        items: [
            {id: 'Wellbeing plans', label: 'item_wb1'},
            {id: 'Flexible study arrangements', label: 'item_wb2'},
            {id: 'Counselling referrals', label: 'item_wb3'},
            {id: 'Student handbook support info', label: 'item_wb4'},
            {id: 'LMS support resources', label: 'item_wb5'},
            {id: 'Induction support info', label: 'item_wb6'},
            {id: 'External support services', label: 'item_wb7'},
        ],
    },
};

let state = {};
let saveurl = '';
const STRINGS = [
    'item_ss1',
    'item_ss2',
    'item_ss3',
    'item_ss4',
    'item_ss5',
    'item_ss6',
    'item_ss7',
    'item_ss8',
    'item_ss9',
    'item_adj1',
    'item_adj2',
    'item_adj3',
    'item_adj4',
    'item_adj5',
    'item_wb1',
    'item_wb2',
    'item_wb3',
    'item_wb4',
    'item_wb5',
    'item_wb6',
    'item_wb7',
    'verdict_strong',
    'verdict_insufficient',
    'verdict_partial',
    'overall',
    'percent',
    'services',
    'adjustments',
    'wellbeing',
    'ofcount',
];
// Language strings, loaded once in init().
let S = {};

/**
 * Save the state to the server (fire and forget).
 */
const save = () => {
    const fd = new FormData();
    fd.append('action', 'save_support_state');
    fd.append('sesskey', M.cfg.sesskey);
    fd.append('state', JSON.stringify(state));
    fetch(saveurl, {method: 'POST', body: fd, credentials: 'same-origin'}).catch(() => null);
};

/**
 * Create an element with optional text and inline style.
 *
 * @param {string} tag Tag name.
 * @param {string} text Text content.
 * @param {string} style Inline style.
 * @returns {HTMLElement}
 */
const el = (tag, text, style) => {
    const node = document.createElement(tag);
    if (text) {
        node.textContent = text;
    }
    if (style) {
        node.style.cssText = style;
    }
    return node;
};

/**
 * A dashboard line: label then bold value.
 *
 * @param {string} label Label.
 * @param {string} value Value.
 * @returns {HTMLElement}
 */
const line = (label, value) => {
    const div = el('div', label);
    div.appendChild(el('strong', value));
    return div;
};

/**
 * Redraw the cover dashboard.
 */
const renderDashboard = () => {
    const dash = document.getElementById('rtoSupportDashboard');
    if (!dash) {
        return;
    }
    const count = (key) => Object.keys(state[key] || {}).length;
    const ss = count('supportServices');
    const adj = count('adjustments');
    const wb = count('wellbeing');
    const total = LISTS.supportServices.items.length + LISTS.adjustments.items.length + LISTS.wellbeing.items.length;
    const pct = total === 0 ? 0 : Math.round(((ss + adj + wb) / total) * 100);
    let verdict = [S.verdict_strong, '#166534'];
    if (pct < 40) {
        verdict = [S.verdict_insufficient, '#b91c1c'];
    } else if (pct < 70) {
        verdict = [S.verdict_partial, '#a16207'];
    }
    const overall = line(S.overall + ' ', fmt(S.percent, pct));
    overall.style.marginTop = '0.5rem';
    overall.appendChild(document.createTextNode('\u00a0 '));
    overall.appendChild(el('span', verdict[0], 'color:' + verdict[1] + ';font-weight:600;'));
    dash.replaceChildren(
        line(S.services + ' ', fmt(S.ofcount, {n: ss, total: LISTS.supportServices.items.length})),
        line(S.adjustments + ' ', fmt(S.ofcount, {n: adj, total: LISTS.adjustments.items.length})),
        line(S.wellbeing + ' ', fmt(S.ofcount, {n: wb, total: LISTS.wellbeing.items.length})),
        overall
    );
};

/**
 * Draw one checklist and save changes to it.
 *
 * @param {string} key State key.
 */
const renderChecklist = (key) => {
    const list = LISTS[key];
    const box = document.getElementById(list.container);
    if (!box) {
        return;
    }
    const selected = state[key] || {};
    box.replaceChildren(
        ...list.items.map((item, idx) => {
            const id = list.container + '_' + idx;
            const label = el(
                'label',
                '',
                'display:flex;align-items:flex-start;gap:0.5rem;padding:0.35rem 0;cursor:pointer;line-height:1.5;'
            );
            label.htmlFor = id;
            const cb = el('input', '', 'margin-top:0.25rem;flex-shrink:0;');
            cb.type = 'checkbox';
            cb.id = id;
            cb.dataset.item = item.id;
            cb.checked = !!selected[item.id];
            label.appendChild(cb);
            label.appendChild(el('span', S[item.label]));
            return label;
        })
    );
    box.addEventListener('change', (e) => {
        if (e.target.tagName !== 'INPUT') {
            return;
        }
        state[key] = state[key] || {};
        if (e.target.checked) {
            state[key][e.target.dataset.item] = true;
        } else {
            delete state[key][e.target.dataset.item];
        }
        save();
        renderDashboard();
    });
};

/**
 * Initialise.
 *
 * @param {string} url URL that saves the state.
 */
export const init = (url) => {
    saveurl = url;
    ready(() => {
        const dash = document.getElementById('rtoSupportDashboard');
        try {
            const parsed = JSON.parse(dash ? dash.dataset.state || '{}' : '{}');
            state = parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            state = {};
        }
        loadStrings('js_student_support_', STRINGS)
            .then((strings) => {
                S = strings;
                Object.keys(LISTS).forEach(renderChecklist);
                renderDashboard();
                return S;
            })
            .catch(Notification.exception);
    });
};
