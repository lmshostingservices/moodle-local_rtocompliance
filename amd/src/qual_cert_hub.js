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
 * Qualification Certificate Hub: row filter, issue-selected and process-queue confirmations.
 *
 * @module     local_rtocompliance/qual_cert_hub
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getString} from 'core/str';
import {ask, ready, register, tell, init as initActions} from 'local_rtocompliance/actions';

/**
 * Filter the rows of the active tab as the user types.
 */
const wireRowFilter = () => {
    const filter = document.getElementById('rtoc-hub-rowfilter');
    const count = document.getElementById('rtoc-hub-rowfilter-count');
    const container = document.querySelector('.certificates-container');
    if (!filter || !container) {
        return;
    }
    filter.addEventListener('input', () => {
        const q = filter.value.toLowerCase().trim();
        let shown = 0;
        let total = 0;
        container.querySelectorAll('tbody tr').forEach((tr) => {
            total++;
            const match = !q || tr.textContent.toLowerCase().indexOf(q) > -1;
            tr.style.display = match ? '' : 'none';
            if (match) {
                shown++;
            }
        });
        if (count) {
            if (!q) {
                count.textContent = '';
            } else {
                getString('js_qual_cert_hub_shown', 'local_rtocompliance', {shown: shown, total: total})
                    .then((text) => {
                        count.textContent = text;
                        return text;
                    })
                    .catch(Notification.exception);
            }
        }
    });
};

/**
 * Confirm issuing certificates for the ticked students.
 *
 * @param {HTMLElement} button Submit button.
 * @param {Event} e Click event.
 */
const issueSelected = (button, e) => {
    if (button.dataset.rtocConfirmed) {
        delete button.dataset.rtocConfirmed;
        return;
    }
    e.preventDefault();
    const n = document.querySelectorAll('.hub-student-cb:not(:disabled):checked').length;
    if (!n) {
        tell(button.dataset.rtocNone).catch(Notification.exception);
        return;
    }
    const credits = n * 10;
    const message = button.dataset.rtocMessage
        .replace('{n}', String(n))
        .replace('{credits}', String(credits))
        .replace('{cost}', (credits * 0.1).toFixed(2));
    ask(message)
        .then((yes) => {
            if (yes) {
                button.dataset.rtocConfirmed = '1';
                button.click();
            }
            return yes;
        })
        .catch(Notification.exception);
};

/**
 * Confirm processing the queue, with or without emails.
 *
 * @param {HTMLElement} link Link.
 * @param {Event} e Click event.
 */
const processQueue = (link, e) => {
    e.preventDefault();
    const email = document.getElementById('qproc-email');
    const url = link.dataset.rtocUrl + '&sendemail=' + (email && !email.checked ? '0' : '1');
    ask(link.dataset.rtocMessage)
        .then((yes) => {
            if (yes) {
                window.location.href = url;
            }
            return yes;
        })
        .catch(Notification.exception);
};

/**
 * Initialise.
 */
export const init = () => {
    initActions();
    register('hubIssueSelected', issueSelected);
    register('hubProcessQueue', processQueue);
    ready(wireRowFilter);
};
