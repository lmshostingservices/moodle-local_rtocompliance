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
 * Parent category, sub-category and course filters that only offer options under the
 * current upstream choice, clear downstream picks when an upstream one changes, then submit.
 *
 * @module     local_rtocompliance/cascade_filter
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';

/**
 * Options of a select as an array.
 *
 * @param {HTMLSelectElement|null} sel Select.
 * @returns {HTMLOptionElement[]}
 */
const opts = (sel) => Array.prototype.slice.call(sel ? sel.options : []);

/**
 * Hide the options that do not belong to the current upstream choice.
 *
 * @param {HTMLSelectElement|null} parent Parent category select.
 * @param {HTMLSelectElement} sub Sub-category select.
 * @param {HTMLSelectElement} course Course select.
 */
const applyVisibility = (parent, sub, course) => {
    const pv = parent ? parent.value : '0';
    opts(sub).forEach((o) => {
        const par = o.getAttribute('data-parent') || '0';
        const show = (o.value === '0') || (pv === '0') || (par === pv);
        o.hidden = !show;
        o.disabled = !show;
    });
    if (sub.selectedOptions.length && sub.selectedOptions[0].hidden) {
        sub.value = '0';
    }
    const sv = sub.value;
    const subParent = {};
    opts(sub).forEach((o) => {
        subParent[o.value] = o.getAttribute('data-parent') || '0';
    });
    opts(course).forEach((o) => {
        const cs = o.getAttribute('data-sub') || '0';
        let show = true;
        if (o.value !== '0' && sv !== '0') {
            show = (cs === sv);
        } else if (o.value !== '0' && pv !== '0') {
            show = (subParent[cs] === pv);
        }
        o.hidden = !show;
        o.disabled = !show;
    });
    if (course.selectedOptions.length && course.selectedOptions[0].hidden) {
        course.value = '0';
    }
};

/**
 * Wire one set of cascading selects.
 *
 * @param {string} parentid Id of the parent category select.
 * @param {string} subid Id of the sub-category select.
 * @param {string} courseid Id of the course select.
 */
export const init = (parentid, subid, courseid) => {
    ready(() => {
        const parent = document.getElementById(parentid);
        const sub = document.getElementById(subid);
        const course = document.getElementById(courseid);
        if (!sub || !course) {
            return;
        }
        applyVisibility(parent, sub, course);
        const changed = (level, el) => {
            if (level === 'parent') {
                sub.value = '0';
                course.value = '0';
            } else if (level === 'sub') {
                course.value = '0';
            }
            applyVisibility(parent, sub, course);
            if (el.form) {
                el.form.submit();
            }
        };
        if (parent) {
            parent.addEventListener('change', () => changed('parent', parent));
        }
        sub.addEventListener('change', () => changed('sub', sub));
        course.addEventListener('change', () => changed('course', course));
    });
};
