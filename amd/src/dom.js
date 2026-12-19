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
 * Tiny DOM builder so page modules create markup as nodes, never as HTML strings.
 *
 * @module     local_rtocompliance/dom
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Create an element.
 *
 * props keys: style (CSS text), className, text, and any other attribute name (null/false skips it,
 * true sets an empty attribute). Children may be nodes, strings (added as text), numbers,
 * arrays of those, or null/false (skipped).
 *
 * @param {string} tag Tag name.
 * @param {Object|null} props Properties.
 * @param {...*} children Children.
 * @returns {HTMLElement}
 */
export const h = (tag, props, ...children) => {
    const node = document.createElement(tag);
    Object.entries(props || {}).forEach(([key, value]) => {
        if (value === null || value === undefined || value === false) {
            return;
        }
        if (key === 'style') {
            node.style.cssText = value;
        } else if (key === 'className') {
            node.className = value;
        } else if (key === 'text') {
            node.textContent = value;
        } else {
            node.setAttribute(key, value === true ? '' : String(value));
        }
    });
    append(node, children);
    return node;
};

/**
 * Append children (see h()) to a node.
 *
 * @param {Node} node Parent.
 * @param {Array} children Children.
 * @returns {Node}
 */
export const append = (node, children) => {
    children.flat(Infinity).forEach((child) => {
        if (child === null || child === undefined || child === false) {
            return;
        }
        node.appendChild(child instanceof Node ? child : document.createTextNode(String(child)));
    });
    return node;
};

/**
 * Replace all children of a node.
 *
 * @param {Node|null} node Parent.
 * @param {...*} children Children (see h()).
 */
export const fill = (node, ...children) => {
    if (!node) {
        return;
    }
    node.replaceChildren();
    append(node, children);
};
