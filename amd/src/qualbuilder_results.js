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
 * Student results register: issue certificates for one student or every pending student on the page.
 *
 * @module     local_rtocompliance/qualbuilder_results
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {ready} from 'local_rtocompliance/actions';
import {h, fill, append} from 'local_rtocompliance/dom';

const LABEL = '\u{1F3C5} Issue Certificate';

/**
 * Capitalise the first letter.
 *
 * @param {string} s Text.
 * @returns {string}
 */
const ucfirst = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : '');

/**
 * A warning span.
 *
 * @param {string} text Text.
 * @param {string} colour Colour.
 * @returns {HTMLElement}
 */
const warning = (text, colour) => h('span', {style: 'color:' + colour + ';font-size:12px;'}, '\u26A0 ' + text);

/**
 * Issue the certificates of one student and show the result in the row.
 *
 * @param {HTMLButtonElement} button The student's button.
 * @param {boolean} detailed Add certificate type titles to the badges.
 */
const issue = async(button, detailed) => {
    const row = document.getElementById('rto-cert-row-' + button.dataset.userid);
    button.disabled = true;
    button.textContent = '\u23F3 Issuing\u2026';
    let data = null;
    try {
        data = await Ajax.call([
            {
                methodname: 'local_rtocompliance_issue_cert_from_results',
                args: {
                    userid: parseInt(button.dataset.userid, 10),
                    qualbuilderid: parseInt(button.dataset.qualbuilderid, 10),
                },
            },
        ])[0];
    } catch (e) {
        button.disabled = false;
        button.textContent = LABEL;
        return;
    }
    if (!data.success) {
        button.disabled = false;
        button.textContent = LABEL;
        if (row) {
            append(row, [' ', warning(data.error || 'Unknown error', '#ef4444')]);
        }
        return;
    }
    const badge = (c, cls, verb) => [
        h(
            'span',
            {className: 'badge ' + cls, title: detailed ? ucfirst(c.certtype) + ' ' + verb + ' ' + c.issuedate : null},
            c.certnumber
        ),
        ' ',
    ];
    // PARTIAL-REFUSAL-VISIBILITY (v6.3.13): the server returns success when at least ONE certificate was issued and
    // lists every refusal in data.errors; show them and leave the button usable so the admin can retry.
    const errors = data.errors || [];
    const nodes = [
        (data.issued || []).map((c) => badge(c, 'badge-success', 'issued')),
        (data.skipped || []).map((c) => badge(c, 'badge-info', 'already existed')),
        errors.map((e) => [warning(e, '#b45309'), ' ']),
    ].flat(Infinity);
    if (row) {
        fill(row, nodes.length ? nodes : h('span', {className: 'badge badge-secondary'}, 'Issued'));
    }
    if (errors.length) {
        button.disabled = false;
        button.textContent = LABEL;
    }
};

/**
 * Issue certificates for every pending student on the page, one after another.
 */
const issueAll = async() => {
    const buttons = Array.from(document.querySelectorAll('.rto-issue-cert-btn:not([disabled])'));
    const bulk = document.getElementById('rto-issue-all-btn');
    const status = document.getElementById('rto-bulk-status');
    const say = (text) => {
        if (status) {
            status.textContent = text;
        }
    };
    if (!buttons.length) {
        say('No pending certificates on this page.');
        return;
    }
    if (bulk) {
        bulk.disabled = true;
    }
    for (let i = 0; i < buttons.length; i++) {
        say('Issuing ' + (i + 1) + ' of ' + buttons.length + '\u2026');
        await issue(buttons[i], false);
    }
    say('Done \u2014 ' + buttons.length + ' student(s) processed.');
    if (bulk) {
        bulk.disabled = false;
    }
};

/**
 * Initialise.
 */
export const init = () => {
    ready(() => {
        document.querySelectorAll('.rto-issue-cert-btn').forEach((button) => {
            button.addEventListener('click', () => {
                issue(button, true).catch(Notification.exception);
            });
        });
        const bulk = document.getElementById('rto-issue-all-btn');
        if (bulk) {
            bulk.addEventListener('click', () => {
                issueAll().catch(Notification.exception);
            });
        }
    });
};
