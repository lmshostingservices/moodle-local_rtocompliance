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
 * Delegated page behaviours that replace inline event handler attributes.
 *
 * Markup describes the behaviour with data attributes and this module, loaded once on every
 * plugin page, carries it out:
 * - data-rtoc-confirm="Question?" on a link or button asks before following it; on a form it
 *   asks before submitting.
 * - data-rtoc-autosubmit on a select or input submits its form when it changes.
 * - data-rtoc-toggle-next on a button shows or hides the element right after it.
 * - data-rtoc-toggle="elementid" shows or hides that element; data-rtoc-label-show and data-rtoc-label-hide
 *   swap the trigger's text to match.
 * - data-rtoc-toggle-class="classname" with data-rtoc-toggle-scope (closest selector) and
 *   data-rtoc-toggle-find (selector inside it) toggles a class on the found element.
 * - data-rtoc-remove="elementid" removes that element.
 * - data-rtoc-print prints the page.
 * - data-rtoc-busy="Text" on a link or button shows that text and dims it when clicked.
 * - data-rtoc-goto="url" on a select goes to url + the chosen value.
 * - data-rtoc-goto="url" with data-rtoc-select="selectid" on a button goes to url + that select's value,
 *   or shows data-rtoc-none when nothing is chosen.
 * - data-rtoc-countconfirm=".selector" on a submit button counts the ticked matching checkboxes and asks
 *   data-rtoc-message (with {n}, {credits} and {cost} filled in from data-rtoc-per credits each), or shows
 *   data-rtoc-none when none are ticked.
 * - data-rtoc-spin="Label" on a submit button shows a spinner and the label, disables the button and submits
 *   its form once (after any confirmation).
 * - data-rtoc-setchecks=".selector" with data-rtoc-value="1" or "0" ticks or clears the matching boxes.
 * - data-rtoc-checkall=".selector" on a checkbox ticks or clears every enabled matching checkbox.
 * - data-rtoc-append-from="containerid" with data-rtoc-append-to="textareaid" adds the chosen options (or ticked
 *   boxes) inside the container to the textarea as "- value" lines; data-rtoc-clear="fieldid" empties a field.
 * - data-rtoc-filelabel="labelid" on a file input shows the chosen file name there (data-rtoc-nofile when none);
 *   data-rtoc-reveal="elementid" shows that element once a file is chosen.
 * - data-rtoc-shows="elementid" on a checkbox shows that element while it is ticked.
 * - data-rtoc-on="input:handlerName" runs a handler a page module registered with register().
 *   Several pairs can be given separated by spaces. data-rtoc-args holds a JSON array of
 *   extra arguments; the handler receives (element, event, ...args).
 *
 * @module     local_rtocompliance/actions
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getString} from 'core/str';

const handlers = {};
let started = false;

/**
 * Escape text for use as modal HTML, keeping line breaks.
 *
 * @param {string} text Plain text.
 * @returns {string}
 */
const toHtml = (text) =>
    String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/\n/g, '<br>');

/**
 * Ask the user to confirm, in a Moodle modal.
 *
 * @param {string} message Plain-text question; line breaks are kept.
 * @returns {Promise<boolean>} Resolves true when confirmed, false when cancelled.
 */
export const ask = async(message) => {
    const [title, label] = await Promise.all([getString('confirm', 'core'), getString('continue', 'core')]);
    try {
        await Notification.saveCancelPromise(title, toHtml(message), label);
        return true;
    } catch (e) {
        return false;
    }
};

/**
 * Tell the user something, in a Moodle modal.
 *
 * @param {string} message Plain-text message.
 * @returns {Promise}
 */
export const tell = async(message) => {
    const title = await getString('notice', 'core');
    return Notification.alert(title, toHtml(message));
};

/**
 * Register a named handler that markup can call through data-rtoc-on.
 *
 * @param {string} name Handler name.
 * @param {Function} fn Called with (element, event, ...args).
 */
export const register = (name, fn) => {
    handlers[name] = fn;
};

/**
 * Run a callback once the DOM is ready (straight away if it already is).
 *
 * @param {Function} fn Callback.
 */
export const ready = (fn) => {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', fn);
    } else {
        fn();
    }
};

/**
 * Show or hide an element, using its inline display style.
 *
 * @param {HTMLElement|null} el Element.
 */
const toggleDisplay = (el) => {
    if (!el) {
        return;
    }
    if (el.classList.contains('d-none')) {
        el.classList.remove('d-none');
        return;
    }
    const hidden = el.style.display === 'none' || window.getComputedStyle(el).display === 'none';
    el.style.display = hidden ? 'block' : 'none';
};

/**
 * Parse data-rtoc-args of an element.
 *
 * @param {HTMLElement} el Element.
 * @returns {Array}
 */
const argsOf = (el) => {
    if (!el.dataset.rtocArgs) {
        return [];
    }
    try {
        const args = JSON.parse(el.dataset.rtocArgs);
        return Array.isArray(args) ? args : [args];
    } catch (e) {
        return [];
    }
};

/**
 * Run the registered handlers of an element for one event type.
 *
 * @param {Event} e Event.
 */
const dispatch = (e) => {
    const target = e.target instanceof Element ? e.target : null;
    if (!target) {
        return;
    }
    const el = target.closest('[data-rtoc-on]');
    if (!el) {
        return;
    }
    el.dataset.rtocOn.split(/\s+/).forEach((pair) => {
        const parts = pair.split(':');
        if (parts.length !== 2 || parts[0] !== e.type) {
            return;
        }
        const fn = handlers[parts[1]];
        if (typeof fn === 'function') {
            fn(el, e, ...argsOf(el));
        }
    });
};

/**
 * Count ticked boxes, then confirm the cost and click the button again.
 *
 * @param {HTMLElement} button Button with data-rtoc-countconfirm.
 */
const countConfirm = (button) => {
    const n = document.querySelectorAll(button.dataset.rtocCountconfirm + ':not(:disabled):checked').length;
    if (!n) {
        tell(button.dataset.rtocNone || '').catch(Notification.exception);
        return;
    }
    const credits = n * (parseInt(button.dataset.rtocPer || '0', 10) || 0);
    const message = (button.dataset.rtocMessage || '')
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
 * Show a spinner on a submit button and submit its form once.
 *
 * @param {HTMLButtonElement} button Button with data-rtoc-spin.
 */
const spin = (button) => {
    if (button.dataset.busy) {
        return;
    }
    button.dataset.busy = '1';
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    [
        ['width', '16'],
        ['height', '16'],
        ['viewBox', '0 0 24 24'],
        ['fill', 'none'],
        ['stroke', 'currentColor'],
        ['stroke-width', '2'],
        ['class', 'rtoc-spin-icon'],
    ].forEach(([k, v]) => svg.setAttribute(k, v));
    const path = document.createElementNS(ns, 'path');
    path.setAttribute('d', 'M21 12a9 9 0 1 1-6.219-8.56');
    svg.appendChild(path);
    const wrap = document.createElement('span');
    wrap.className = 'rtoc-spin-wrap';
    wrap.appendChild(svg);
    button.replaceChildren(wrap, document.createTextNode(button.dataset.rtocSpin));
    if (button.form) {
        button.form.submit();
    }
    button.disabled = true;
};

/**
 * Click behaviours that may stop the click to ask first.
 *
 * @param {MouseEvent} e Event.
 * @param {Element} target Clicked element.
 * @returns {boolean} True when the click was stopped.
 */
const intercept = (e, target) => {
    const confirmer = target.closest('a[data-rtoc-confirm], button[data-rtoc-confirm], input[data-rtoc-confirm]');
    if (confirmer) {
        if (confirmer.dataset.rtocConfirmed) {
            delete confirmer.dataset.rtocConfirmed;
        } else {
            e.preventDefault();
            e.stopImmediatePropagation();
            ask(confirmer.dataset.rtocConfirm)
                .then((yes) => {
                    if (yes) {
                        if (confirmer.tagName === 'A' && confirmer.href) {
                            window.location.href = confirmer.href;
                        } else {
                            confirmer.dataset.rtocConfirmed = '1';
                            confirmer.click();
                        }
                    }
                    return yes;
                })
                .catch(Notification.exception);
            return true;
        }
    }
    const counter = target.closest('[data-rtoc-countconfirm]');
    if (counter) {
        if (counter.dataset.rtocConfirmed) {
            delete counter.dataset.rtocConfirmed;
        } else {
            e.preventDefault();
            e.stopImmediatePropagation();
            countConfirm(counter);
            return true;
        }
    }
    return false;
};

/**
 * Show, hide and remove behaviours.
 *
 * @param {MouseEvent} e Event.
 * @param {Element} target Clicked element.
 */
const toggles = (e, target) => {
    const next = target.closest('[data-rtoc-toggle-next]');
    if (next) {
        toggleDisplay(next.nextElementSibling);
    }
    const toggle = target.closest('[data-rtoc-toggle]');
    if (toggle) {
        e.preventDefault();
        const shown = document.getElementById(toggle.dataset.rtocToggle);
        toggleDisplay(shown);
        if (shown && toggle.dataset.rtocLabelHide) {
            const hidden = shown.style.display === 'none' || shown.classList.contains('d-none');
            toggle.textContent = hidden ? toggle.dataset.rtocLabelShow : toggle.dataset.rtocLabelHide;
        }
    }
    const cls = target.closest('[data-rtoc-toggle-class]');
    if (cls) {
        const scope = cls.dataset.rtocToggleScope ? cls.closest(cls.dataset.rtocToggleScope) : cls.parentElement;
        const find = cls.dataset.rtocToggleFind;
        const found = scope && find ? scope.querySelector(find) : cls.nextElementSibling;
        if (found) {
            found.classList.toggle(cls.dataset.rtocToggleClass);
        }
    }
    const remove = target.closest('[data-rtoc-remove]');
    if (remove) {
        const gone = document.getElementById(remove.dataset.rtocRemove);
        if (gone) {
            gone.remove();
        }
    }
};

/**
 * Append the chosen options or ticked boxes inside a container to a textarea as bullet lines, then clear the choice.
 *
 * @param {Element} button Button with data-rtoc-append-from and data-rtoc-append-to.
 */
const appendChosen = (button) => {
    const from = document.getElementById(button.dataset.rtocAppendFrom);
    const to = document.getElementById(button.dataset.rtocAppendTo);
    if (!from || !to) {
        return;
    }
    const picked =
        from.tagName === 'SELECT'
            ? Array.from(from.options).filter((o) => o.selected)
            : Array.from(from.querySelectorAll('input[type=checkbox]:checked'));
    if (!picked.length) {
        return;
    }
    const addition = picked.map((el) => '- ' + el.value).join('\n');
    const existing = to.value.trim();
    to.value = existing ? existing + '\n' + addition : addition;
    picked.forEach((el) => {
        if (el.tagName === 'OPTION') {
            el.selected = false;
        } else {
            el.checked = false;
        }
    });
};

/**
 * Change behaviours for file inputs and checkboxes that show other elements.
 *
 * @param {Element} target Changed element.
 */
const reveals = (target) => {
    if (target.matches('input[type=file][data-rtoc-filelabel]')) {
        const label = document.getElementById(target.dataset.rtocFilelabel);
        if (label) {
            label.textContent = target.files[0] ? target.files[0].name : target.dataset.rtocNofile || '';
        }
    }
    if (target.matches('input[type=file][data-rtoc-reveal]')) {
        const shown = document.getElementById(target.dataset.rtocReveal);
        if (shown) {
            shown.style.display = 'inline-block';
        }
    }
    if (target.matches('input[type=checkbox][data-rtoc-shows]')) {
        const shown = document.getElementById(target.dataset.rtocShows);
        if (shown) {
            shown.style.display = target.checked ? 'block' : 'none';
        }
    }
};

/**
 * Handle clicks for the generic behaviours.
 *
 * @param {MouseEvent} e Event.
 */
const onClick = (e) => {
    const target = e.target instanceof Element ? e.target : null;
    if (!target || intercept(e, target)) {
        return;
    }
    toggles(e, target);
    const spinner = target.closest('[data-rtoc-spin]');
    if (spinner) {
        e.preventDefault();
        spin(spinner);
    }
    const setter = target.closest('[data-rtoc-setchecks]');
    if (setter) {
        e.preventDefault();
        document.querySelectorAll(setter.dataset.rtocSetchecks).forEach((cb) => {
            if (!cb.disabled) {
                cb.checked = setter.dataset.rtocValue === '1';
            }
        });
    }
    const busy = target.closest('[data-rtoc-busy]');
    if (busy) {
        busy.textContent = busy.dataset.rtocBusy;
        busy.style.opacity = '0.6';
    }
    const go = target.closest('button[data-rtoc-goto][data-rtoc-select], a[data-rtoc-goto][data-rtoc-select]');
    if (go) {
        e.preventDefault();
        const select = document.getElementById(go.dataset.rtocSelect);
        if (select && select.value) {
            window.location.href = go.dataset.rtocGoto + encodeURIComponent(select.value);
        } else if (go.dataset.rtocNone) {
            tell(go.dataset.rtocNone).catch(Notification.exception);
        }
    }
    const appender = target.closest('[data-rtoc-append-from]');
    if (appender) {
        appendChosen(appender);
    }
    const clearer = target.closest('[data-rtoc-clear]');
    if (clearer) {
        const field = document.getElementById(clearer.dataset.rtocClear);
        if (field) {
            field.value = '';
        }
    }
    if (target.closest('[data-rtoc-print]')) {
        e.preventDefault();
        window.print();
    }
    dispatch(e);
};

/**
 * Handle form submits for confirmations.
 *
 * @param {SubmitEvent} e Event.
 */
const onSubmit = (e) => {
    const form = e.target;
    if (form instanceof HTMLFormElement && form.dataset.rtocConfirm !== undefined) {
        // A form can ask only when a field is filled in (data-rtoc-confirm-if="fieldname").
        const field = form.dataset.rtocConfirmIf ? form.elements.namedItem(form.dataset.rtocConfirmIf) : null;
        const needed = !form.dataset.rtocConfirmIf || (field && field.value);
        if (form.dataset.rtocConfirmed) {
            delete form.dataset.rtocConfirmed;
        } else if (needed) {
            e.preventDefault();
            e.stopImmediatePropagation();
            const submitter = e.submitter || null;
            ask(form.dataset.rtocConfirm)
                .then((yes) => {
                    if (yes) {
                        form.dataset.rtocConfirmed = '1';
                        form.requestSubmit(submitter);
                    }
                    return yes;
                })
                .catch(Notification.exception);
            return;
        }
    }
    dispatch(e);
};

/**
 * Handle change events for autosubmit and goto selects.
 *
 * @param {Event} e Event.
 */
const onChange = (e) => {
    const target = e.target instanceof Element ? e.target : null;
    if (!target) {
        return;
    }
    if (target.matches('[data-rtoc-autosubmit]') && target.form) {
        target.form.submit();
    }
    if (target.matches('input[data-rtoc-checkall]')) {
        document.querySelectorAll(target.dataset.rtocCheckall).forEach((cb) => {
            if (!cb.disabled) {
                cb.checked = target.checked;
            }
        });
    }
    reveals(target);
    if (target.matches('select[data-rtoc-goto]') && target.value) {
        window.location.href = target.dataset.rtocGoto + encodeURIComponent(target.value);
    }
    dispatch(e);
};

/**
 * Start listening. Safe to call more than once.
 */
export const init = () => {
    if (started) {
        return;
    }
    started = true;
    document.addEventListener('click', onClick);
    document.addEventListener('submit', onSubmit);
    document.addEventListener('change', onChange);
    ['input', 'keyup', 'keydown'].forEach((type) => document.addEventListener(type, dispatch));
};
