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
 * Reconciliation report: "Override" links that unlock the manual qualification mapping of a row.
 *
 * @module     local_rtocompliance/reconcile
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Show the category picker of one row and enable its inputs.
 *
 * @param {string} rowid Row id prefix.
 */
const override = (rowid) => {
    const name = document.getElementById(rowid + '-nm');
    const link = document.getElementById(rowid + '-ovl');
    const select = document.getElementById(rowid + '-sel');
    const code = document.getElementById(rowid + '-qci');
    if (name) {
        name.style.display = 'none';
    }
    if (link) {
        link.style.display = 'none';
    }
    if (select) {
        select.style.display = 'block';
        select.disabled = false;
    }
    if (code) {
        code.disabled = false;
    }
};

/**
 * Initialise.
 */
export const init = () => {
    document.addEventListener('click', (e) => {
        const link = e.target instanceof Element ? e.target.closest('[data-rtoc-qm-override]') : null;
        if (link) {
            e.preventDefault();
            override(link.dataset.rtocQmOverride);
        }
    });
};
