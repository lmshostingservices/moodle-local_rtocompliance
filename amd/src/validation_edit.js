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
 * Validation editor: TAE advisory toggle and the "AI Suggest" button for methodologies.
 *
 * @module     local_rtocompliance/validation_edit
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';
import {post} from 'local_rtocompliance/ai_request';
import {loadStrings, fmt} from 'local_rtocompliance/lang';
import Notification from 'core/notification';

const METHOD_KEYS = [
    'tool_review',
    'evidence_review',
    'judgement_review',
    'mapping_check',
    'industry_feedback',
    'moderator_review',
    'compliance_check',
    'rpl_review',
    'observation_review',
    'benchmarking',
];

const STRINGS = ['button', 'cost', 'tickone', 'generating', 'done', 'donecredits', 'error', 'unknownerror', 'networkerror'];
// Language strings, loaded once in init().
let S = {};

/**
 * Show the TAE advisory only for TAE product codes.
 */
const wireTaeAdvisory = () => {
    const advisory = document.getElementById('rtoc-tae-validation-advisory');
    const code = document.getElementById('id_productcode');
    if (!advisory || !code) {
        return;
    }
    const sync = () => {
        const value = (code.value || '').trim().toUpperCase();
        advisory.style.display = value.indexOf('TAE') === 0 ? '' : 'none';
    };
    code.addEventListener('input', sync);
    code.addEventListener('change', sync);
    sync();
};

/**
 * Keys of the ticked methodology checkboxes.
 *
 * @returns {string[]}
 */
const checkedMethods = () => {
    const checked = [];
    // The form renders each checkbox as id_method_<code>; older builds used id_methodologiesgroup_method_<code>.
    METHOD_KEYS.forEach((key) => {
        const cb =
            document.getElementById('id_method_' + key) || document.getElementById('id_methodologiesgroup_method_' + key);
        if (cb && cb.checked) {
            checked.push(key);
        }
    });
    if (checked.length === 0) {
        document
            .querySelectorAll('input[type="checkbox"][name^="methodologiesgroup"], input[type="checkbox"][name*="method_"]')
            .forEach((cb) => {
                if (cb.checked && cb.value && cb.value !== '0' && cb.value !== '1') {
                    checked.push(cb.value);
                }
            });
    }
    return checked;
};

/**
 * Set the status text and colour.
 *
 * @param {HTMLElement} status Status element.
 * @param {string} text Text.
 * @param {string} colour CSS colour.
 */
const say = (status, text, colour) => {
    status.textContent = text;
    status.style.color = colour;
};

/**
 * Add the AI Suggest button below the methodologies textarea.
 */
const addAiButton = () => {
    const cfg = document.getElementById('rtoc-val-ai-config');
    const textarea = document.getElementById('id_methodologies');
    if (!cfg || !textarea) {
        return;
    }
    // The request goes to this site (byok_ai.php): on Bring your own AI it runs on the site's own AI and uses
    // no LMS Labs credits; on credits the site sends it on to LMS Labs with the key, which is never in the page.
    const byok = cfg.getAttribute('data-byok-url') || '';

    const wrap = document.createElement('div');
    wrap.id = 'rtoc-method-ai-wrap';
    wrap.style.cssText = 'display:flex;align-items:center;gap:0.6rem;margin-top:0.4rem;flex-wrap:wrap;';
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = S.button;
    button.className = 'btn btn-sm btn-outline-secondary';
    button.style.cssText = 'font-size:0.8rem;';
    const cost = document.createElement('span');
    cost.style.cssText = 'font-size:0.78rem;color:#9ca3af;';
    cost.textContent = byok ? cfg.getAttribute('data-byok-label') || '' : S.cost;
    const status = document.createElement('span');
    status.id = 'rtoc-method-ai-status';
    status.style.cssText = 'font-size:0.82rem;color:#6b7280;';
    wrap.appendChild(button);
    wrap.appendChild(cost);
    wrap.appendChild(status);
    textarea.parentNode.insertBefore(wrap, textarea.nextSibling);

    button.addEventListener('click', async() => {
        const methods = checkedMethods();
        if (methods.length === 0) {
            say(status, S.tickone, '#dc2626');
            return;
        }
        const name = document.getElementById('id_productname');
        const code = document.getElementById('id_productcode');
        button.disabled = true;
        say(status, S.generating, '#6b7280');
        try {
            const response = await post('/api/rto/ai-methodology-suggest', {
                methods: methods,
                productname: name ? name.value : '',
                productcode: code ? code.value : '',
            });
            const data = await response.json();
            if (data.success && data.text) {
                textarea.value = data.text;
                say(status, byok ? S.done : fmt(S.donecredits, data.creditsRemaining), '#16a34a');
            } else {
                say(status, fmt(S.error, data.error || S.unknownerror), '#dc2626');
            }
        } catch (err) {
            say(status, fmt(S.networkerror, err.message), '#dc2626');
        }
        button.disabled = false;
    });
};

/**
 * Initialise.
 */
export const init = () => {
    ready(() => {
        wireTaeAdvisory();
        loadStrings('js_validation_edit_', STRINGS)
            .then((strings) => {
                S = strings;
                addAiButton();
                return S;
            })
            .catch(Notification.exception);
    });
};
