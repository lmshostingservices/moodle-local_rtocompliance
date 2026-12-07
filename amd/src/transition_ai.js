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
 * "AI: Generate Transition Plan" button on transition_edit.php.
 *
 * @module     local_rtocompliance/transition_ai
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

/**
 * Value of a form field by name.
 *
 * @param {string} name
 * @returns {string}
 */
const fieldValue = (name) => {
    const el = document.querySelector('[name=' + JSON.stringify(name) + ']');
    return el ? (el.value || '') : '';
};

/**
 * Visible text of the selected option of a select field.
 *
 * @param {string} name
 * @returns {string}
 */
const selectedText = (name) => {
    const el = document.querySelector('[name=' + JSON.stringify(name) + ']');
    if (!el || el.tagName !== 'SELECT') {
        return '';
    }
    const option = el.options[el.selectedIndex];
    return option ? option.text : '';
};

/**
 * Show a status message under the button.
 *
 * @param {HTMLElement|null} statusEl
 * @param {string} text
 * @param {boolean} iserror
 */
const showStatus = (statusEl, text, iserror) => {
    if (!statusEl) {
        return;
    }
    statusEl.textContent = text;
    statusEl.classList.toggle('is-error', iserror);
};

/**
 * Wire up the button.
 */
export const init = () => {
    const btn = document.getElementById('rtoc-ai-transitionplan');
    if (!btn) {
        return;
    }
    btn.addEventListener('click', () => {
        const statusEl = document.getElementById('rtoc-ai-transitionplan-status');
        const target = document.getElementById(btn.getAttribute('data-target'));
        if (!target) {
            return;
        }
        // eslint-disable-next-line no-alert
        if (target.value && target.value.length > 30 && !window.confirm(btn.getAttribute('data-confirm'))) {
            return;
        }
        btn.disabled = true;
        showStatus(statusEl, btn.getAttribute('data-generating'), false);

        const day = fieldValue('teachoutdeadline[day]');
        const month = fieldValue('teachoutdeadline[month]');
        const year = fieldValue('teachoutdeadline[year]');
        const seed = {
            oldproductcode: fieldValue('oldproductcode'),
            oldproductname: fieldValue('oldproductname'),
            transitiontype: selectedText('transitiontype'),
            newproductcode: fieldValue('newproductcode'),
            newproductname: fieldValue('newproductname'),
            teachoutdeadline: (day && month && year) ? (day + '/' + month + '/' + year) : '',
            studentsaffected: fieldValue('studentsaffected'),
        };

        Ajax.call([{
            methodname: 'local_rtocompliance_ai_draft_text',
            args: {
                contexttype: 'transitionplan',
                seed: Object.keys(seed).map((name) => ({name: name, value: seed[name]})),
            },
        }])[0].then((result) => {
            btn.disabled = false;
            if (result.success && result.text) {
                target.value = result.text;
                target.dispatchEvent(new Event('input', {bubbles: true}));
                showStatus(statusEl, btn.getAttribute('data-inserted'), false);
            } else {
                showStatus(statusEl, result.error || btn.getAttribute('data-failed'), true);
            }
            return result;
        }).catch((error) => {
            btn.disabled = false;
            showStatus(statusEl, error.message || btn.getAttribute('data-failed'), true);
        });
    });
};
