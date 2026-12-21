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
 * Small reusable page behaviours, each started with js_call_amd(..., '<name>', [...]).
 *
 * @module     local_rtocompliance/widgets
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';
import {fmt} from 'local_rtocompliance/lang';

/**
 * Keep a button disabled until every matching checkbox is ticked.
 *
 * @param {string} checkboxselector Checkbox selector.
 * @param {string} buttonid Button id.
 */
export const requireAll = (checkboxselector, buttonid) => {
    ready(() => {
        const button = document.getElementById(buttonid);
        const boxes = document.querySelectorAll(checkboxselector);
        const refresh = () => {
            if (button) {
                button.disabled = document.querySelectorAll(checkboxselector + ':checked').length < boxes.length;
            }
        };
        boxes.forEach((cb) => cb.addEventListener('change', refresh));
        refresh();
    });
};

/**
 * Open and close FAQ items when their question is clicked.
 *
 * @param {string} questionselector Question selector.
 * @param {string} itemselector Item selector (gets the "open" class).
 */
export const faq = (questionselector, itemselector) => {
    ready(() => {
        document.querySelectorAll(questionselector).forEach((question) => {
            question.addEventListener('click', () => {
                const item = question.closest(itemselector);
                if (item) {
                    item.classList.toggle('open');
                }
            });
        });
    });
};

/**
 * Disable a submit button and change its label when its form is submitted.
 *
 * @param {string} buttonid Button id.
 * @param {string} text Label while submitting.
 */
export const busySubmit = (buttonid, text) => {
    ready(() => {
        const button = document.getElementById(buttonid);
        const form = button ? button.closest('form') : null;
        if (!form) {
            return;
        }
        form.addEventListener('submit', (e) => {
            if (e.defaultPrevented) {
                return;
            }
            button.disabled = true;
            button.textContent = text;
            button.style.opacity = '0.8';
        });
    });
};

/**
 * Filter table rows by a search box, matching a data attribute (or the row text).
 *
 * @param {string} inputid Search input id.
 * @param {string} tableid Table id.
 * @param {string} countid Id of the element that shows "x of y shown" (may be empty).
 * @param {string} rowselector Row selector inside the table.
 * @param {string} attribute Attribute holding the search text; empty uses the row text.
 * @param {string} countText Translated count text with {$a->shown} and {$a->total} placeholders.
 */
export const rowFilter = (inputid, tableid, countid, rowselector, attribute, countText) => {
    ready(() => {
        const input = document.getElementById(inputid);
        const table = document.getElementById(tableid);
        const count = countid ? document.getElementById(countid) : null;
        if (!input || !table) {
            return;
        }
        const rows = Array.prototype.slice.call(table.querySelectorAll(rowselector));
        const filterRows = () => {
            const query = input.value.toLowerCase().trim();
            let shown = 0;
            rows.forEach((row) => {
                const text = attribute ? row.getAttribute(attribute) || '' : row.textContent;
                const matches = !query || text.toLowerCase().indexOf(query) !== -1;
                row.style.display = matches ? '' : 'none';
                if (matches) {
                    shown++;
                }
            });
            if (count) {
                count.textContent = fmt(countText, {shown: shown, total: rows.length});
            }
        };
        input.addEventListener('input', filterRows);
        filterRows();
    });
};

/**
 * Show an element only while a checkbox is ticked.
 *
 * @param {string} checkboxid Checkbox id.
 * @param {string} targetid Id of the element to show.
 */
export const showWhenChecked = (checkboxid, targetid) => {
    ready(() => {
        const cb = document.getElementById(checkboxid);
        const target = document.getElementById(targetid);
        if (!cb || !target) {
            return;
        }
        cb.addEventListener('change', () => {
            target.style.display = cb.checked ? '' : 'none';
        });
    });
};
