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
 * Certificates register: one-click email, reissue and delete, USI reminders and the bulk action bar.
 *
 * @module     local_rtocompliance/certificates
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {add as addToast} from 'core/toast';
import {ask, ready, tell} from 'local_rtocompliance/actions';
import {loadStrings, fmt} from 'local_rtocompliance/lang';

let bulkurl = '';
const STRINGS = [
    'working',
    'sending',
    'emailed',
    'unknownerror',
    'requestfailed',
    'emailfailed',
    'emailrequestfailed',
    'reissueconfirm',
    'reissueinfo',
    'reissuecharge',
    'reissuing',
    'reissued',
    'opencredits',
    'reissuefailed',
    'reissuerequestfailed',
    'deleteconfirm',
    'deleteinfo',
    'deleting',
    'deleted',
    'deletefailed',
    'deleterequestfailed',
    'bulkconfirm',
    'bulkskip',
    'bulkfree',
    'bulkrequestfailed',
    'bulkfailed',
    'bulkcomplete',
    'bulksent',
    'bulkskipped',
    'bulkfailedcount',
];
// Language strings (js_certificates_*), loaded once in init().
let S = {};

/**
 * Call a plugin web service; "wrapped" services take and return JSON strings.
 *
 * @param {string} methodname Web service name.
 * @param {Object} args Arguments.
 * @param {boolean} wrap Whether the service wraps its arguments and result as JSON.
 * @returns {Promise<Object>} Response body.
 */
const wsCall = async(methodname, args, wrap) => {
    const callargs = wrap ? {action: '', args: JSON.stringify(args)} : args;
    const result = await Ajax.call([{methodname: methodname, args: callargs}])[0];
    return wrap ? JSON.parse(result.result) : result;
};

/**
 * Show or clear a busy label on a button.
 *
 * @param {HTMLButtonElement} button Button.
 * @param {boolean} busy Busy.
 * @param {string} label Busy label.
 */
const setBusy = (button, busy, label) => {
    button.disabled = busy;
    if (busy) {
        button.dataset.origLabel = button.textContent;
        button.textContent = label || S.working;
    } else if (button.dataset.origLabel) {
        button.textContent = button.dataset.origLabel;
    }
};

/**
 * Mark a button done and reload the page shortly after.
 *
 * @param {HTMLButtonElement} button Button.
 * @param {string} text New label.
 * @param {string} from Class to remove.
 * @param {string} to Class to add.
 * @param {number} delay Delay before reloading.
 */
const doneAndReload = (button, text, from, to, delay) => {
    button.textContent = text;
    button.classList.remove(from);
    button.classList.add(to);
    setTimeout(() => window.location.reload(), delay);
};

/**
 * Report an error message.
 *
 * @param {string} message Message.
 */
const fail = (message) => {
    tell(message).catch(Notification.exception);
};

/**
 * Email one certificate.
 *
 * @param {HTMLButtonElement} button Button.
 */
const emailOne = async(button) => {
    setBusy(button, true, S.sending);
    try {
        const body = await wsCall('local_rtocompliance_email_certificate', {id: parseInt(button.dataset.certId, 10)}, false);
        if (body && body.ok) {
            doneAndReload(button, S.emailed, 'btn-secondary', 'btn-success', 800);
            return;
        }
        setBusy(button, false);
        fail(fmt(S.emailfailed, (body && body.error) || S.unknownerror));
    } catch (e) {
        setBusy(button, false);
        fail(fmt(S.emailrequestfailed, e.message || e.error || S.requestfailed));
    }
};

/**
 * Reissue one certificate after confirming the charge.
 *
 * @param {HTMLButtonElement} button Button.
 */
const reissueOne = async(button) => {
    const message =
        fmt(S.reissueconfirm, {certnumber: button.dataset.certNumber, fullname: button.dataset.fullname}) +
        '\n\n' +
        S.reissueinfo +
        '\n\n' +
        S.reissuecharge;
    if (!(await ask(message))) {
        return;
    }
    setBusy(button, true, S.reissuing);
    try {
        const body = await wsCall('local_rtocompliance_reissue_certificate', {id: button.dataset.certId}, true);
        if (body && body.ok) {
            doneAndReload(button, fmt(S.reissued, body.new_certnumber), 'btn-warning', 'btn-success', 1000);
            return;
        }
        setBusy(button, false);
        const error = (body && body.error) || S.unknownerror;
        if (body && body.buyUrl) {
            if (await ask(error + '\n\n' + S.opencredits)) {
                window.open(body.buyUrl, '_blank');
            }
        } else {
            fail(fmt(S.reissuefailed, error));
        }
    } catch (e) {
        setBusy(button, false);
        fail(fmt(S.reissuerequestfailed, e.message || e.error || S.requestfailed));
    }
};

/**
 * Revoke one certificate after confirming.
 *
 * @param {HTMLButtonElement} button Button.
 */
const deleteOne = async(button) => {
    const message =
        fmt(S.deleteconfirm, {certnumber: button.dataset.certNumber, fullname: button.dataset.fullname}) +
        '\n\n' +
        S.deleteinfo;
    if (!(await ask(message))) {
        return;
    }
    setBusy(button, true, S.deleting);
    try {
        const body = await wsCall('local_rtocompliance_revoke_certificate', {id: button.dataset.certId}, true);
        if (body && body.ok) {
            doneAndReload(button, S.deleted, 'btn-outline-danger', 'btn-secondary', 800);
            return;
        }
        setBusy(button, false);
        fail(fmt(S.deletefailed, (body && body.error) || S.unknownerror));
    } catch (e) {
        setBusy(button, false);
        fail(fmt(S.deleterequestfailed, e.message || e.error || S.requestfailed));
    }
};

/**
 * Post a hidden form so the browser handles a file download.
 *
 * @param {string} action Bulk action.
 * @param {string[]} ids Certificate ids.
 */
const submitDownload = (action, ids) => {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = bulkurl;
    form.style.display = 'none';
    [
        ['action', action],
        ['sesskey', M.cfg.sesskey],
        ['ids', ids.join(',')],
    ].forEach(([name, value]) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
};

/**
 * Email the selected certificates.
 *
 * @param {string[]} ids Certificate ids.
 * @param {HTMLButtonElement[]} buttons Bar buttons to disable while working.
 * @param {HTMLButtonElement} button Email button.
 */
const bulkEmail = async(ids, buttons, button) => {
    if (!(await ask(fmt(S.bulkconfirm, ids.length) + '\n\n' + S.bulkskip + '\n\n' + S.bulkfree))) {
        return;
    }
    buttons.forEach((b) => {
        b.disabled = true;
    });
    const label = button.textContent;
    button.textContent = S.sending;
    const fd = new FormData();
    fd.append('action', 'email');
    fd.append('sesskey', M.cfg.sesskey);
    fd.append('ids', ids.join(','));
    let body = null;
    let error = '';
    try {
        const response = await fetch(bulkurl, {
            method: 'POST',
            body: fd,
            headers: {'X-Requested-With': 'XMLHttpRequest'},
            credentials: 'same-origin',
        });
        body = await response.json();
    } catch (e) {
        error = fmt(S.bulkrequestfailed, e.message);
    }
    buttons.forEach((b) => {
        b.disabled = false;
    });
    button.textContent = label;
    if (!error && (!body || !body.ok)) {
        error = fmt(S.bulkfailed, (body && body.error) || S.unknownerror);
    }
    if (error) {
        fail(error);
        return;
    }
    const c = body.counts;
    await tell(
        [S.bulkcomplete, fmt(S.bulksent, c.sent), fmt(S.bulkskipped, c.skipped), fmt(S.bulkfailedcount, c.failed)].join('\n  ')
    );
    window.location.reload();
};

/**
 * Wire the bulk action bar of the table view.
 */
const wireBulkBar = () => {
    const bar = document.getElementById('rtoc-bulk-bar');
    const checks = document.querySelectorAll('.rtoc-cert-checkbox');
    if (!bar || checks.length === 0) {
        return;
    }
    const count = document.getElementById('rtoc-bulk-count');
    const selectAll = document.getElementById('rtoc-select-all');
    const email = document.getElementById('rtoc-bulk-email');
    const zip = document.getElementById('rtoc-bulk-zip');
    const csv = document.getElementById('rtoc-bulk-csv');
    const clear = document.getElementById('rtoc-bulk-clear');
    const buttons = [email, zip, csv, clear];
    const selected = () => Array.prototype.filter.call(checks, (cb) => cb.checked).map((cb) => cb.value);
    const refresh = () => {
        const n = selected().length;
        count.textContent = n;
        bar.style.visibility = n > 0 ? 'visible' : 'hidden';
        if (selectAll) {
            selectAll.checked = n > 0 && n === checks.length;
            selectAll.indeterminate = n > 0 && n < checks.length;
        }
    };
    checks.forEach((cb) => cb.addEventListener('change', refresh));
    if (selectAll) {
        selectAll.addEventListener('change', () => {
            checks.forEach((cb) => {
                cb.checked = selectAll.checked;
            });
            refresh();
        });
    }
    clear.addEventListener('click', () => {
        checks.forEach((cb) => {
            cb.checked = false;
        });
        refresh();
    });
    email.addEventListener('click', () => {
        const ids = selected();
        if (ids.length) {
            bulkEmail(ids, buttons, email).catch(Notification.exception);
        }
    });
    zip.addEventListener('click', () => {
        const ids = selected();
        if (ids.length) {
            submitDownload('download_zip', ids);
        }
    });
    csv.addEventListener('click', () => {
        const ids = selected();
        if (ids.length) {
            submitDownload('export_csv', ids);
        }
    });
    refresh();
};

/**
 * Initialise.
 *
 * @param {string} url Bulk action endpoint.
 */
export const init = (url) => {
    bulkurl = url;
    // Non-blocking USI reminder: shown as a notice while the action carries on.
    document.addEventListener(
        'click',
        (e) => {
            const el = e.target instanceof Element ? e.target.closest('[data-rtoc-usiwarn]') : null;
            if (el) {
                addToast(el.dataset.rtocUsiwarn, {type: 'warning', delay: 12000}).catch(Notification.exception);
            }
        },
        true
    );
    ready(() => {
        loadStrings('js_certificates_', STRINGS)
            .then((strings) => {
                S = strings;
                wire();
                return S;
            })
            .catch(Notification.exception);
    });
};

/**
 * Wire the per-certificate buttons and the bulk bar.
 */
const wire = () => {
    const actions = [
        ['.rtoc-cert-email-btn', emailOne],
        ['.rtoc-cert-reissue-btn', reissueOne],
        ['.rtoc-cert-delete-btn', deleteOne],
    ];
    actions.forEach(([selector, handler]) => {
        document.querySelectorAll(selector).forEach((button) => {
            button.addEventListener('click', () => {
                handler(button).catch(Notification.exception);
            });
        });
    });
    wireBulkBar();
};
