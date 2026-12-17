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
 * A "select all" checkbox in a table header that ticks or clears the row checkboxes of its own table.
 *
 * @module     local_rtocompliance/group_toggle
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    return {
        /**
         * Wire every group checkbox.
         * @param {string} groupselector Selector of the header checkboxes.
         * @param {string} itemselector Selector of the row checkboxes.
         */
        init: function(groupselector, itemselector) {
            document.querySelectorAll(groupselector).forEach(function(group) {
                group.addEventListener('change', function() {
                    var table = group.closest('table');
                    if (!table) {
                        return;
                    }
                    table.querySelectorAll(itemselector).forEach(function(item) {
                        item.checked = group.checked;
                    });
                });
            });
        }
    };
});
