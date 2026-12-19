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
 * "Draft with AI" buttons on the vocational competency and TAS consultation forms.
 *
 * @module     local_rtocompliance/ai_draft
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {ask, ready} from 'local_rtocompliance/actions';

/**
 * Value of a field by id.
 *
 * @param {string} id Element id.
 * @returns {string}
 */
const val = (id) => {
    const el = document.getElementById(id);
    return el ? el.value || '' : '';
};

/**
 * Value of a field by name, or the chosen option's text for a select.
 *
 * @param {string} name Field name.
 * @param {boolean} text Return the option text of a select.
 * @returns {string}
 */
const byName = (name, text) => {
    const el = Array.from(document.getElementsByName(name))[0];
    if (!el) {
        return '';
    }
    if (text) {
        const opt = el.tagName === 'SELECT' ? el.options[el.selectedIndex] : null;
        return opt ? opt.text : '';
    }
    return el.value || '';
};

/**
 * A date selector's value as d/m/y.
 *
 * @param {string} name Field name.
 * @returns {string}
 */
const dateText = (name) => {
    const parts = ['day', 'month', 'year'].map((p) => byName(name + '[' + p + ']', false));
    return parts.every((p) => p !== '') ? parts.join('/') : '';
};

/**
 * Labels of the ticked boxes in a grid.
 *
 * @param {string} gridId Grid element id.
 * @returns {string}
 */
const gridChecked = (gridId) => {
    const grid = document.getElementById(gridId);
    if (!grid) {
        return '';
    }
    return Array.from(grid.querySelectorAll('input[type=checkbox]:checked'))
        .map((cb) => (cb.parentElement ? cb.parentElement.textContent.trim() : ''))
        .filter(Boolean)
        .join('; ');
};

/**
 * Ask the AI for a draft and put it in the target field.
 *
 * @param {HTMLButtonElement} btn Button.
 * @param {HTMLElement|null} status Status element.
 * @param {HTMLTextAreaElement} target Target field.
 * @param {string} contexttype Context type.
 * @param {Object} seed Seed values.
 * @param {Object} text Texts: replace, generating, inserted, failed, network.
 */
const draft = async(btn, status, target, contexttype, seed, text) => {
    if (target.value && target.value.length > 30 && !(await ask(text.replace))) {
        return;
    }
    const say = (msg, error) => {
        if (status) {
            status.textContent = msg;
            status.classList.toggle('is-error', !!error);
        }
    };
    btn.disabled = true;
    say(text.generating, false);
    try {
        const j = await Ajax.call([
            {
                methodname: 'local_rtocompliance_ai_draft_text',
                args: {
                    contexttype: contexttype,
                    seed: Object.keys(seed).map((k) => ({name: k, value: String(seed[k])})),
                },
            },
        ])[0];
        if (j && j.success && j.text) {
            target.value = j.text;
            target.dispatchEvent(new Event('input', {bubbles: true}));
            say(text.inserted, false);
        } else {
            say(text.failed + ((j && j.error) || ''), true);
        }
    } catch (e) {
        say(text.network + (e && e.message ? e.message : ''), true);
    } finally {
        btn.disabled = false;
    }
};

/**
 * Vocational competency form: draft the description.
 *
 * @param {Object} text Texts (see draft()).
 */
export const voccomp = (text) => {
    ready(() => {
        const btn = document.getElementById('rtoc-ai-voccomp-desc');
        const target = document.getElementById('id_description');
        if (!btn || !target) {
            return;
        }
        const status = document.getElementById('rtoc-ai-voccomp-desc-status');
        btn.addEventListener('click', () => {
            draft(
                btn,
                status,
                target,
                'voccomp_description',
                {
                    activitytype: byName('activitytype', true),
                    title: val('id_title'),
                    qualification: val('id_qualification'),
                    organisation: val('id_organisation'),
                    startdate: dateText('startdate'),
                    enddate: dateText('enddate'),
                    totalhours: val('id_totalhours'),
                },
                text
            ).catch(Notification.exception);
        });
    });
};

/**
 * TAS consultation form: draft the feedback and its impact on training and assessment.
 *
 * @param {Object} text Texts (see draft()).
 */
export const consultation = (text) => {
    ready(() => {
        // Context type of each button and the grid of ticked categories it sends.
        const grids = new Map([
            ['consult_feedback', 'rtoc-feedback-grid'],
            ['consult_impact_training', 'rtoc-training-grid'],
            ['consult_impact_assessment', 'rtoc-assessment-grid'],
        ]);
        document
            .querySelectorAll('#rtoc-ai-consult-feedback, #rtoc-ai-consult-training, #rtoc-ai-consult-assessment')
            .forEach((btn) => {
                btn.addEventListener('click', () => {
                    const target = document.getElementById(btn.getAttribute('data-target'));
                    const ctx = btn.getAttribute('data-context');
                    if (!target) {
                        return;
                    }
                    const seed = {
                        participantname: byName('participantname', false),
                        participantorg: byName('participantorg', false),
                        participantrole: byName('participantrole', false),
                        consultationmethod: byName('consultationmethod', true),
                    };
                    if (ctx !== 'consult_feedback') {
                        seed.feedback = val('id_feedback');
                    }
                    if (grids.has(ctx)) {
                        seed.categories = gridChecked(grids.get(ctx));
                    }
                    draft(btn, document.getElementById(btn.id + '-status'), target, ctx, seed, text).catch(
                        Notification.exception
                    );
                });
            });
    });
};
