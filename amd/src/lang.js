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
 * Load a page module's language strings once (core/str) and fill their placeholders synchronously.
 *
 * @module     local_rtocompliance/lang
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';

/**
 * Fetch strings of this plugin in one request.
 *
 * The returned object is keyed by the short names, e.g. loadStrings('js_soa_issue_', ['nomatch'])
 * resolves to {nomatch: <text of js_soa_issue_nomatch>}.
 *
 * @param {string} prefix Prefix shared by the keys (may be '').
 * @param {string[]} names Key names without the prefix.
 * @returns {Promise<Object>} Resolves to an object of short name => text.
 */
export const loadStrings = (prefix, names) =>
    getStrings(names.map((name) => ({key: prefix + name, component: 'local_rtocompliance'}))).then((values) => {
        const strings = {};
        names.forEach((name, i) => {
            strings[name] = values[i];
        });
        return strings;
    });

/**
 * Fill the {$a} or {$a->name} placeholders of a string already loaded with loadStrings().
 *
 * @param {string} template The loaded string.
 * @param {*} a A value for {$a}, or an object of values for {$a->name}.
 * @returns {string}
 */
export const fmt = (template, a) => {
    if (a === null || a === undefined) {
        return String(template);
    }
    if (typeof a !== 'object') {
        return String(template).replace(/\{\$a\}/g, () => String(a));
    }
    return String(template).replace(/\{\$a->(\w+)\}/g, (match, name) => (a[name] !== undefined ? String(a[name]) : match));
};

/**
 * Like fmt(), but the values may be DOM nodes: returns the pieces (text and nodes) to append in order,
 * so a value can be shown bold or as a link inside a translated sentence.
 *
 * @param {string} template The loaded string.
 * @param {*} a A value for {$a}, or an object of values for {$a->name}.
 * @returns {Array} Strings and nodes.
 */
export const fmtNodes = (template, a) => {
    const parts = [];
    const re = /\{\$a(?:->(\w+))?\}/g;
    const text = String(template);
    let last = 0;
    let m;
    while ((m = re.exec(text)) !== null) {
        let value = a;
        if (m[1] !== undefined) {
            value = a && typeof a === 'object' && !(a instanceof Node) ? a[m[1]] : undefined;
        }
        if (value === undefined) {
            continue;
        }
        parts.push(text.slice(last, m.index), value instanceof Node ? value : String(value));
        last = re.lastIndex;
    }
    parts.push(text.slice(last));
    return parts.filter((p) => p !== '');
};
