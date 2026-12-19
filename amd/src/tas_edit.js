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
 * TAS editor: open and highlight the section named in the URL hash (#tas-section-N).
 *
 * @module     local_rtocompliance/tas_edit
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';

/**
 * Expand, scroll to and briefly outline the section from the hash.
 */
const showHashSection = () => {
    const match = window.location.hash.substring(1).match(/^tas-section-(\d+)$/);
    if (!match) {
        return;
    }
    const header = document.getElementById('id_section' + match[1]);
    if (!header) {
        return;
    }
    const fieldset = header.closest('fieldset');
    if (fieldset && fieldset.classList.contains('collapsed')) {
        const toggler = fieldset.querySelector('.ftoggler a');
        if (toggler) {
            toggler.click();
        }
    }
    setTimeout(() => {
        header.scrollIntoView({behavior: 'smooth', block: 'start'});
        if (fieldset) {
            fieldset.style.outline = '2px solid #3b82f6';
            fieldset.style.borderRadius = '8px';
            setTimeout(() => {
                fieldset.style.outline = '';
                fieldset.style.borderRadius = '';
            }, 3000);
        }
    }, 100);
};

/**
 * Initialise.
 */
export const init = () => {
    ready(showHashSection);
};
