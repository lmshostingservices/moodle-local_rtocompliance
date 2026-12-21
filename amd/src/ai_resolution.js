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
 * "Generate with AI" buttons on the complaint and appeal forms.
 *
 * @module     local_rtocompliance/ai_resolution
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {getString} from 'core/str';
import {ready, tell} from 'local_rtocompliance/actions';

/**
 * Remove Markdown markup from AI text.
 *
 * @param {string} text Text.
 * @returns {string}
 */
const stripMarkdown = (text) =>
    text
        .replace(/^#{1,6}\s+/gm, '')
        .replace(/\*\*\*([^*]+)\*\*\*/g, '$1')
        .replace(/\*\*([^*]+)\*\*/g, '$1')
        .replace(/\*([^*\n]+)\*/g, '$1')
        .replace(/__([^_]+)__/g, '$1')
        .replace(/_([^_\n]+)_/g, '$1')
        .replace(/^>\s+/gm, '')
        .replace(/\n{3,}/g, '\n\n')
        .trim();

/**
 * Wire one AI button.
 *
 * @param {Object} cfg Settings.
 * @param {string} cfg.button Button id.
 * @param {string} cfg.status Status span id.
 * @param {string} cfg.target Textarea id to fill.
 * @param {string} cfg.contexttype Web service context type.
 * @param {Object} cfg.fields Web service argument name => CSS selector of the form field.
 */
export const init = (cfg) => {
    ready(() => {
        const button = document.getElementById(cfg.button);
        if (!button) {
            return;
        }
        button.addEventListener('click', async() => {
            const status = document.getElementById(cfg.status);
            const target = document.getElementById(cfg.target);
            const args = {contexttype: cfg.contexttype};
            Object.keys(cfg.fields).forEach((name) => {
                const field = document.querySelector(cfg.fields[name]);
                args[name] = field ? field.value : '';
            });
            if (status) {
                status.style.display = 'inline';
            }
            button.disabled = true;
            let message = '';
            try {
                const data = await Ajax.call([{methodname: 'local_rtocompliance_generate_resolution', args: args}])[0];
                if (data.success) {
                    if (target) {
                        target.value = stripMarkdown(data.text);
                    }
                } else {
                    message = data.error || (await getString('js_ai_resolution_failed', 'local_rtocompliance'));
                }
            } catch (e) {
                message = await getString('js_ai_resolution_requestfailed', 'local_rtocompliance');
            }
            button.disabled = false;
            if (status) {
                status.style.display = 'none';
            }
            if (message) {
                tell(message).catch(Notification.exception);
            }
        });
    });
};
