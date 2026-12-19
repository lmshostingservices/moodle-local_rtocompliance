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

const LISTS = {
    supportServices: {
        container: 'rtoSupportServices',
        items: [
            'One-on-one trainer support',
            'Scheduled tutorials and workshops',
            'Additional coaching',
            'Mentoring',
            'LMS guidance',
            'Software support',
            'LLN assessment prior to enrolment',
            'Individual LLN support',
            'Referral to LLN specialists',
        ],
    },
    adjustments: {
        container: 'rtoAdjustmentsList',
        items: ['Extended time', 'Alternative assessment', 'Assistive technology', 'Modified materials', 'Flexible learning'],
    },
    wellbeing: {
        container: 'rtoWellbeingSupport',
        items: [
            'Wellbeing plans',
            'Flexible study arrangements',
            'Counselling referrals',
            'Student handbook support info',
            'LMS support resources',
            'Induction support info',
            'External support services',
        ],
    },
};

let state = {};
let saveurl = '';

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
    let verdict = ['\u2713 Strong organisation-level cover', '#166534'];
    if (pct < 40) {
        verdict = ['\u26A0 Insufficient — select more services', '#b91c1c'];
    } else if (pct < 70) {
        verdict = ['\u26A0 Partial cover — review gaps', '#a16207'];
    }
    const overall = line('Overall organisation-level cover: ', pct + '%');
    overall.style.marginTop = '0.5rem';
    overall.appendChild(document.createTextNode('\u00a0 '));
    overall.appendChild(el('span', verdict[0], 'color:' + verdict[1] + ';font-weight:600;'));
    dash.replaceChildren(
        line('Support services selected (Std 2.3): ', ss + ' / ' + LISTS.supportServices.items.length),
        line('Reasonable adjustments listed (Std 2.4): ', adj + ' / ' + LISTS.adjustments.items.length),
        line('Wellbeing supports listed (Std 2.6): ', wb + ' / ' + LISTS.wellbeing.items.length),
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
            cb.dataset.item = item;
            cb.checked = !!selected[item];
            label.appendChild(cb);
            label.appendChild(el('span', item));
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
        Object.keys(LISTS).forEach(renderChecklist);
        renderDashboard();
    });
};
