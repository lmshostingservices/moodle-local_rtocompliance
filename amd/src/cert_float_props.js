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
 * Certificate template editor: optional floating, draggable field-properties panel.
 *
 * @module     local_rtocompliance/cert_float_props
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const KEY = 'rtoc_floatprops';
const POSKEY = 'rtoc_floatprops_pos';

/**
 * Save a value in local storage, ignoring storage errors.
 *
 * @param {string} k Key.
 * @param {string} v Value.
 */
const store = (k, v) => {
    try {
        window.localStorage.setItem(k, v);
    } catch (e) {
        // Storage can be disabled; the panel then just forgets its state.
    }
};

/**
 * Read a value from local storage.
 *
 * @param {string} k Key.
 * @returns {string|null}
 */
const load = (k) => {
    try {
        return window.localStorage.getItem(k);
    } catch (e) {
        return null;
    }
};

/**
 * Place the panel, clamped into the viewport.
 *
 * @param {HTMLElement} props Panel.
 * @param {number} left Left in px.
 * @param {number} top Top in px.
 */
const place = (props, left, top) => {
    props.style.left = Math.min(Math.max(0, left), Math.max(0, window.innerWidth - 80)) + 'px';
    props.style.top = Math.min(Math.max(0, top), Math.max(0, window.innerHeight - 60)) + 'px';
    props.style.right = 'auto';
    props.style.bottom = 'auto';
};

/**
 * Initialise.
 */
export const init = () => {
    const grid = document.querySelector('.rtoc-tmpl-grid');
    const bar = document.getElementById('rtoc-props-bar');
    const btn = document.getElementById('rtoc-tmpl-floatprops');
    const props = document.querySelector('.rtoc-props-section');
    if (!bar || !btn || !props) {
        return;
    }
    // Properties dock in a bar above the pages, so the right-column slide-over must never collapse the preview.
    if (grid) {
        grid.setAttribute('data-manual-wide', '1');
        grid.classList.remove('rtoc-inspector-collapsed');
    }
    const setFloating = (on) => {
        bar.classList.toggle('rtoc-props-floating', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.classList.toggle('btn-primary', on);
        btn.classList.toggle('btn-outline-secondary', !on);
        if (on) {
            try {
                const p = JSON.parse(load(POSKEY) || 'null');
                if (p && typeof p.left === 'number' && typeof p.top === 'number') {
                    place(props, p.left, p.top);
                }
            } catch (e) {
                // A damaged saved position is ignored.
            }
        } else {
            props.style.left = props.style.top = props.style.right = props.style.bottom = '';
        }
        store(KEY, on ? '1' : '0');
    };
    btn.addEventListener('click', () => setFloating(!bar.classList.contains('rtoc-props-floating')));
    const header = props.querySelector('.rtoc-section-h');
    if (header) {
        header.addEventListener('mousedown', (e) => {
            if (!bar.classList.contains('rtoc-props-floating')) {
                return;
            }
            e.preventDefault();
            const rect = props.getBoundingClientRect();
            const offX = e.clientX - rect.left;
            const offY = e.clientY - rect.top;
            const move = (ev) => place(props, ev.clientX - offX, ev.clientY - offY);
            const up = () => {
                document.removeEventListener('mousemove', move);
                document.removeEventListener('mouseup', up);
                store(
                    POSKEY,
                    JSON.stringify({left: parseFloat(props.style.left) || 0, top: parseFloat(props.style.top) || 0})
                );
            };
            document.addEventListener('mousemove', move);
            document.addEventListener('mouseup', up);
        });
    }
    if (load(KEY) === '1') {
        setFloating(true);
    }
};
