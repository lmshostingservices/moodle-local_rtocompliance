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
 * Student support record form: student list search and the AI Auto Fill button.
 *
 * @module     local_rtocompliance/student_support_input
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';
import {post} from 'local_rtocompliance/ai_request';
import {loadStrings, fmt} from 'local_rtocompliance/lang';
import Notification from 'core/notification';

// AI result fields, in the order they are written into the notes (headings: js_student_support_input_label_<key>).
const LABELS = ['lln', 'adjustments', 'referrals', 'interventions', 'diversity', 'wellbeing'];
const STRINGS = [
    'label_lln',
    'label_adjustments',
    'label_referrals',
    'label_interventions',
    'label_diversity',
    'label_wellbeing',
    'button',
    'nokey',
    'generating',
    'calling',
    'callingcredits',
    'connectionerror',
    'failed',
    'done',
    'donecredits',
    'donecreditsunlimited',
    'donecreditsremaining',
];
// Language strings, loaded once in init().
let S = {};

/**
 * Remove Markdown markup from AI text.
 *
 * @param {string} text Text.
 * @returns {string}
 */
const stripMarkdown = (text) =>
    String(text)
        .replace(/#{1,6}\s*/g, '')
        .replace(/\*{1,3}([^*]+)\*{1,3}/g, '$1')
        .replace(/_{1,3}([^_]+)_{1,3}/g, '$1')
        .replace(/`{1,3}[^`]*`{1,3}/g, '')
        .replace(/^[-*+]\s+/gm, '')
        .replace(/^\d+\.\s+/gm, '')
        .replace(/\n{3,}/g, '\n\n')
        .trim();

/**
 * Hide student options that do not match the search box.
 */
const wireStudentSearch = () => {
    const search = document.getElementById('student-search');
    const select = document.getElementById('studentid');
    if (!search || !select) {
        return;
    }
    search.addEventListener('input', () => {
        const query = search.value.toLowerCase().trim();
        Array.prototype.forEach.call(select.options, (option) => {
            option.hidden = !!option.value && query !== '' && option.textContent.toLowerCase().indexOf(query) === -1;
        });
    });
};

/**
 * Show a status message for a while.
 *
 * @param {HTMLElement} status Status element.
 * @param {string} text Message.
 * @param {string} colour CSS colour.
 * @param {number} ms How long to show it; 0 keeps it.
 */
const say = (status, text, colour, ms) => {
    status.textContent = text;
    status.style.color = colour;
    if (ms) {
        setTimeout(() => {
            status.textContent = '';
        }, ms);
    }
};

/**
 * Wire the AI Auto Fill button.
 */
const wireAutoFill = () => {
    const cfg = document.getElementById('rtocSupportInputConfig');
    const button = document.getElementById('autoFillBtn');
    if (!cfg || !button) {
        return;
    }
    // The request goes to this site (byok_ai.php): on Bring your own AI it runs on the site's own AI and uses
    // no LMS Labs credits; on credits the site sends it on to LMS Labs with the key, which is never in the page.
    const student = cfg.getAttribute('data-student-name') || '';
    const aiready = cfg.getAttribute('data-ai-ready') === '1';
    const byok = cfg.getAttribute('data-byok-url') || '';

    button.addEventListener('click', async() => {
        const status = document.getElementById('autofillStatus');
        if (!aiready) {
            say(status, S.nokey, '#b91c1c', 5000);
            return;
        }
        button.disabled = true;
        button.textContent = S.generating;
        say(status, byok ? S.calling : S.callingcredits, '#6b7280', 0);
        let data = null;
        try {
            const response = await post('/api/rto/ai-support-autofill', {
                studentName: student,
                llnLevel: document.getElementById('llnLevel').value,
                riskLevel: document.getElementById('risk').value,
            });
            data = await response.json();
        } catch (e) {
            data = null;
        }
        button.disabled = false;
        button.textContent = S.button;
        if (!data) {
            say(status, S.connectionerror, '#b91c1c', 6000);
            return;
        }
        if (!data.success) {
            say(status, data.error || S.failed, '#b91c1c', 8000);
            return;
        }
        const fields = data.fields || {};
        const parts = [];
        LABELS.forEach((key) => {
            if (fields[key]) {
                parts.push(S['label_' + key] + ':\n' + stripMarkdown(fields[key]));
            }
        });
        if (parts.length) {
            document.getElementById('detail').value = parts.join('\n\n');
        }
        let done = S.donecredits;
        if (byok) {
            done = S.done;
        } else if (data.creditsRemaining === -1) {
            done = S.donecreditsunlimited;
        } else if (data.creditsRemaining !== undefined) {
            done = fmt(S.donecreditsremaining, data.creditsRemaining);
        }
        say(status, done, '#166534', 8000);
    });
};

/**
 * Initialise.
 */
export const init = () => {
    ready(() => {
        wireStudentSearch();
        loadStrings('js_student_support_input_', STRINGS)
            .then((strings) => {
                S = strings;
                wireAutoFill();
                return S;
            })
            .catch(Notification.exception);
    });
};
