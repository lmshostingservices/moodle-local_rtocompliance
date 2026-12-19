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
 * TAS editor: assessment methods checklist stored as JSON in the hidden assessmentmethods field.
 *
 * @module     local_rtocompliance/tas_methods
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';

const OTHER = 'OTHER: ';

/**
 * Hidden field that stores the selection.
 *
 * @returns {HTMLInputElement|null}
 */
const hiddenField = () => document.querySelector('input[name="assessmentmethods"]');

/**
 * Write the ticked methods (and any extra text) to the hidden field.
 */
const update = () => {
    const selected = [];
    document.querySelectorAll('.rtoc-am-check:checked').forEach((c) => selected.push(c.value));
    const extra = document.getElementById('rtoc-am-additional');
    if (extra && extra.value.trim()) {
        selected.push(OTHER + extra.value.trim());
    }
    const hidden = hiddenField();
    if (hidden) {
        hidden.value = JSON.stringify({v: 2, selected: selected});
    }
    const saved = document.getElementById('rtoc-am-saved');
    if (saved) {
        saved.style.display = 'block';
        setTimeout(() => {
            saved.style.display = 'none';
        }, 1500);
    }
};

/**
 * Tick the boxes saved in the hidden field.
 */
const restore = () => {
    const hidden = hiddenField();
    if (!hidden || !hidden.value) {
        return;
    }
    let parsed = null;
    try {
        parsed = JSON.parse(hidden.value);
    } catch (e) {
        parsed = null;
    }
    const extra = document.getElementById('rtoc-am-additional');
    if (parsed && parsed.v === 2 && Array.isArray(parsed.selected)) {
        const others = [];
        parsed.selected.forEach((value) => {
            if (value.indexOf(OTHER) === 0) {
                others.push(value.replace(OTHER, ''));
                return;
            }
            document.querySelectorAll('.rtoc-am-check').forEach((c) => {
                if (c.value === value) {
                    c.checked = true;
                }
            });
        });
        if (others.length && extra) {
            extra.value = others.join(', ');
        }
    } else if (extra && !extra.value) {
        extra.value = hidden.value;
    }
};

/**
 * Initialise.
 */
export const init = () => {
    ready(() => {
        const box = document.getElementById('rtoc-assessment-checklist');
        if (!box) {
            return;
        }
        restore();
        box.addEventListener('change', (e) => {
            if (e.target.classList.contains('rtoc-am-check')) {
                update();
            }
        });
        box.addEventListener('input', (e) => {
            if (e.target.id === 'rtoc-am-additional') {
                update();
            }
        });
        box.querySelectorAll('[data-rtoc-am-all]').forEach((button) => {
            button.addEventListener('click', () => {
                const state = button.dataset.rtocAmAll === '1';
                box.querySelectorAll('.rtoc-am-check').forEach((c) => {
                    c.checked = state;
                });
                update();
            });
        });
    });
};
