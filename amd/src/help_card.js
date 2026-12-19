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
 * Moves the page help card directly below the page's main banner.
 *
 * @module     local_rtocompliance/help_card
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';

const BANNERS = '.compliance-header,.trainers-header,.qualbuilder-header,.students-header,.certificates-header,'
    + '.support-header,.dashboard-header,.rtoc-page-banner';

/**
 * Place the help card once.
 */
const place = () => {
    const card = document.querySelector('.rtoc-help-card[data-rtoc-help="1"]');
    if (!card || card.getAttribute('data-placed')) {
        return;
    }
    const main = card.closest('.rtoc-main-content') || document.body;
    const banner = main.querySelector(BANNERS);
    if (banner && banner.parentNode) {
        banner.parentNode.insertBefore(card, banner.nextSibling);
        card.setAttribute('data-placed', '1');
    }
};

/**
 * Initialise.
 */
export const init = () => {
    ready(place);
};
