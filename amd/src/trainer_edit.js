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
 * Trainer editor: show the currency and vocational competency summaries and link their manage buttons.
 *
 * @module     local_rtocompliance/trainer_edit
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';

/**
 * Move a rendered summary into its form slot and point the manage button at its page.
 *
 * @param {string} sourceid Id of the hidden element holding the summary.
 * @param {string} targetid Id of the empty summary element in the form.
 * @param {string} buttonid Id of the manage button.
 * @param {string} url Manage page URL.
 */
const fill = (sourceid, targetid, buttonid, url) => {
    const source = document.getElementById(sourceid);
    const target = document.getElementById(targetid);
    if (source && target) {
        while (source.firstChild) {
            target.appendChild(source.firstChild);
        }
        source.remove();
    }
    const button = document.getElementById(buttonid);
    if (!button) {
        return;
    }
    button.href = url;
    const small = button.querySelector('small');
    if (small) {
        small.remove();
    }
    const help = button.nextElementSibling;
    if (help && help.tagName === 'P') {
        help.style.display = 'none';
    }
};

/**
 * Initialise.
 *
 * @param {string} currencyurl Industry currency page URL.
 * @param {string} voccompurl Vocational competency page URL.
 */
export const init = (currencyurl, voccompurl) => {
    ready(() => {
        fill('rtoc-currency-summary-src', 'currency-activities-summary', 'manage-currency-btn', currencyurl);
        fill('rtoc-voccomp-summary-src', 'voccomp-activities-summary', 'manage-voccomp-btn', voccompurl);
    });
};
