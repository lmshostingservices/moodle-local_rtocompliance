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
 * Students page: bulk suitability send, bulk activate, row action menus and inline USI verification.
 *
 * @module     local_rtocompliance/students
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import Templates from 'core/templates';
import {ask, ready, tell} from 'local_rtocompliance/actions';
import {h} from 'local_rtocompliance/dom';

let text = {};
let openMenu = null;
let openBtn = null;

/**
 * Ticked student checkboxes.
 *
 * @returns {HTMLInputElement[]}
 */
const checkedBoxes = () => Array.from(document.querySelectorAll('.student-cb:checked'));

/**
 * Enable the bulk buttons when they can be used.
 */
const refreshButtons = () => {
    const n = checkedBoxes().length;
    const sendBtn = document.getElementById('bulk-send-btn');
    const tasSelect = document.getElementById('bulk-tasid');
    if (sendBtn) {
        sendBtn.disabled = !(n > 0 && tasSelect && tasSelect.value);
    }
    const unsuspendBtn = document.getElementById('bulk-unsuspend-btn');
    if (unsuspendBtn) {
        unsuspendBtn.disabled = n === 0;
    }
};

/**
 * Post the chosen TAS and ticked students to the bulk suitability form.
 */
const bulkSend = async() => {
    const tasSelect = document.getElementById('bulk-tasid');
    const form = document.getElementById('bulk-send-form');
    const fields = document.getElementById('bulk-form-fields');
    if (!tasSelect || !tasSelect.value) {
        await tell(text.selecttas);
        return;
    }
    const checked = checkedBoxes();
    if (!checked.length) {
        await tell(text.noneselected);
        return;
    }
    fields.replaceChildren(
        h('input', {type: 'hidden', name: 'tasid', value: tasSelect.value}),
        ...checked.map((cb) => h('input', {type: 'hidden', name: 'userids[]', value: cb.dataset.userid}))
    );
    form.submit();
};

/**
 * Activate the ticked suspended accounts.
 */
const bulkUnsuspend = async() => {
    const form = document.getElementById('student-action-form');
    const n = checkedBoxes().length;
    if (!n) {
        await tell(text.selectone);
        return;
    }
    if (await ask(text.activate.replace('{n}', String(n)))) {
        form.submit();
    }
};

/**
 * Close the open action menu.
 */
const closeMenu = () => {
    if (openMenu) {
        openMenu.remove();
    }
    openMenu = null;
    openBtn = null;
};

/**
 * Open the action menu of a row. The menu is added to the body so no overflow container
 * or transformed ancestor can clip it.
 *
 * @param {HTMLElement} btn Menu button.
 */
const openMenuFor = (btn) => {
    closeMenu();
    const items = [
        ['edit', 'Edit Profile'],
        ['enrol', 'Enrolments'],
        ['certs', 'Certificates'],
        ['results', 'Results / Enrolments'],
    ]
        .map(([key, fallback]) => [
            btn.getAttribute('data-' + key + '-url'),
            btn.getAttribute('data-' + key + '-label') || fallback,
        ])
        .filter(([url]) => url)
        .map(([url, label]) => h('a', {className: 'dropdown-item', href: url}, label));
    const menu = h(
        'div',
        {className: 'dropdown-menu show rtoc-body-menu', style: 'position:absolute;z-index:100001;min-width:10rem;'},
        items
    );
    document.body.appendChild(menu);
    openMenu = menu;
    openBtn = btn;
    const r = btn.getBoundingClientRect();
    const mw = menu.offsetWidth || 180;
    const mh = menu.offsetHeight || 64;
    let top = r.bottom + window.pageYOffset + 2;
    let left = r.left + window.pageXOffset;
    if (r.bottom + mh > window.innerHeight && r.top >= mh) {
        top = r.top + window.pageYOffset - mh - 2;
    }
    if (r.left + mw > window.innerWidth) {
        left = r.right + window.pageXOffset - mw;
    }
    menu.style.top = top + 'px';
    menu.style.left = Math.max(left, 4) + 'px';
};

/**
 * Show a dismissible error under the USI cell for ten seconds.
 *
 * @param {HTMLElement} cell Table cell.
 * @param {string} msg Message.
 */
const showVerifyError = (cell, msg) => {
    const existing = cell.querySelector('.rtoc-usi-error-msg');
    if (existing) {
        existing.remove();
    }
    const dismiss = h(
        'button',
        {
            type: 'button',
            style:
                'float:right;background:none;border:none;cursor:pointer;color:#b91c1c;' +
                'font-size:14px;line-height:1;padding:0 0 0 6px;',
        },
        '\u00d7'
    );
    const el = h(
        'div',
        {
            className: 'rtoc-usi-error-msg',
            style:
                'margin-top:4px;padding:5px 8px;background:#fef2f2;' +
                'border:1px solid #fca5a5;border-radius:4px;color:#b91c1c;font-size:12px;line-height:1.4;',
        },
        dismiss,
        msg
    );
    dismiss.addEventListener('click', () => el.remove());
    cell.appendChild(el);
    setTimeout(() => el.remove(), 10000);
};

/**
 * Put the cell's original content back.
 *
 * @param {HTMLElement} cell Table cell.
 * @param {Node[]} original Original child nodes.
 */
const restore = (cell, original) => {
    cell.replaceChildren(...original.map((n) => n.cloneNode(true)));
};

/**
 * Verify a learner's USI and show the result in the cell.
 *
 * @param {HTMLElement} cell Table cell.
 * @param {string} profileid Profile id.
 * @param {Node[]} original Original child nodes.
 * @param {boolean} confirmNameMismatch Send even though the names differ.
 */
const verify = async(cell, profileid, original, confirmNameMismatch) => {
    restore(cell, original);
    const button = cell.querySelector('.rtoc-usi-verify-btn');
    if (button) {
        button.disabled = true;
    }
    cell.appendChild(h('span', {className: 'rtoc-usi-badge rtoc-usi-pending', style: 'margin-top:3px;'}, text.verifying));
    let data = null;
    try {
        data = await Ajax.call([
            {
                methodname: 'local_rtocompliance_usi_verify',
                args: {profileid: parseInt(profileid, 10), confirmnamemismatch: !!confirmNameMismatch},
            },
        ])[0];
    } catch (e) {
        restore(cell, original);
        showVerifyError(cell, text.unreachable);
        return;
    }
    if (data && data.confirmation_required) {
        restore(cell, original);
        const rtoName = (data.rto_firstname + ' ' + data.rto_lastname).trim() || '(blank)';
        const moodleName = (data.moodle_firstname + ' ' + data.moodle_lastname).trim() || '(blank)';
        const prompt =
            (data.servicemessage || data.message) +
            '\n\n' +
            text.rtoname +
            ' ' +
            rtoName +
            '\n' +
            text.moodlename +
            ' ' +
            moodleName;
        if (await ask(prompt)) {
            await verify(cell, profileid, original, true);
        }
        return;
    }
    if (!data || typeof data.html === 'undefined') {
        restore(cell, original);
        showVerifyError(cell, text.failed);
        return;
    }
    // The badge markup comes from the plugin's own server-side renderer.
    await Templates.replaceNodeContents(cell, data.html, '');
    if (!data.success && data.message) {
        showVerifyError(cell, data.message);
    }
};

/**
 * Capture-phase click handler for the row menus and USI buttons.
 *
 * @param {MouseEvent} e Event.
 */
const onClick = (e) => {
    const target = e.target instanceof Element ? e.target : null;
    if (!target) {
        return;
    }
    const menuBtn = target.closest('.rtoc-act-btn');
    if (menuBtn) {
        e.stopPropagation();
        if (openBtn === menuBtn) {
            closeMenu();
        } else {
            openMenuFor(menuBtn);
        }
        return;
    }
    if (openMenu && !openMenu.contains(target)) {
        closeMenu();
    }
    const usiBtn = target.closest('.rtoc-usi-verify-btn');
    if (usiBtn) {
        // The button sits inside the student action form: never let it submit.
        e.preventDefault();
        e.stopPropagation();
        const cell = usiBtn.closest('td');
        const profileid = usiBtn.getAttribute('data-profileid');
        if (cell && profileid) {
            verify(
                cell,
                profileid,
                Array.from(cell.childNodes).map((n) => n.cloneNode(true)),
                false
            ).catch(Notification.exception);
        }
    }
};

/**
 * Initialise.
 *
 * @param {Object} strings Texts: selecttas, noneselected, selectone, activate ({n}), verifying, unreachable,
 *     failed, rtoname, moodlename.
 */
export const init = (strings) => {
    text = strings;
    ready(() => {
        const selectAll = document.getElementById('selectall-cb');
        document.addEventListener('change', (e) => {
            const t = e.target instanceof Element ? e.target : null;
            if (!t) {
                return;
            }
            if (selectAll && t === selectAll) {
                document.querySelectorAll('.student-cb:not([disabled])').forEach((cb) => {
                    cb.checked = selectAll.checked;
                });
            } else if (t.matches('.student-cb') && selectAll && !t.checked) {
                selectAll.checked = false;
            }
            if (t === selectAll || t.matches('.student-cb, #bulk-tasid')) {
                refreshButtons();
            }
        });
        const sendBtn = document.getElementById('bulk-send-btn');
        if (sendBtn) {
            sendBtn.addEventListener('click', () => bulkSend().catch(Notification.exception));
        }
        const unsuspendBtn = document.getElementById('bulk-unsuspend-btn');
        if (unsuspendBtn && document.getElementById('student-action-form')) {
            unsuspendBtn.addEventListener('click', () => bulkUnsuspend().catch(Notification.exception));
        }
        document.addEventListener('click', onClick, true);
        window.addEventListener('scroll', closeMenu, true);
        window.addEventListener('resize', closeMenu, true);
    });
};
