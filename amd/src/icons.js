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
 * Build the plugin's small SVG icons as DOM nodes, without building HTML strings.
 *
 * @module     local_rtocompliance/icons
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    var NS = 'http://www.w3.org/2000/svg';
    var STROKE = {'fill': 'none', 'stroke': 'currentColor', 'stroke-width': '2.5', 'stroke-linecap': 'round',
        'stroke-linejoin': 'round'};

    var ICONS = {
        expand: {box: '0 0 16 16', size: 13, attrs: {fill: 'currentColor'}, shapes: [
            ['path', {d: 'M1.5 1h4v1.5h-2.5v2.5h-1.5v-4z'}],
            ['path', {d: 'M10.5 1h4v4h-1.5v-2.5h-2.5v-1.5z'}],
            ['path', {d: 'M1.5 10.5h1.5v2.5h2.5v1.5h-4v-4z'}],
            ['path', {d: 'M14.5 10.5v4h-4v-1.5h2.5v-2.5z'}]
        ]},
        close: {box: '0 0 16 16', size: 14, attrs: {fill: 'currentColor'}, shapes: [
            ['path', {d: 'M2.146 2.854a.5.5 0 1 1 .708-.708L8 7.293l5.146-5.147a.5.5 0 0 1 .708.708L8.707 8l5.147 ' +
                '5.146a.5.5 0 0 1-.708.708L8 8.707l-5.146 5.147a.5.5 0 0 1-.708-.708L7.293 8z'}]
        ]},
        chevronleft: {box: '0 0 24 24', attrs: STROKE, shapes: [['polyline', {points: '15 18 9 12 15 6'}]]},
        chevronright: {box: '0 0 24 24', attrs: STROKE, shapes: [['polyline', {points: '9 18 15 12 9 6'}]]}
    };

    return {
        /**
         * Create an icon.
         * @param {string} name One of expand, close, chevronleft, chevronright.
         * @return {SVGElement}
         */
        create: function(name) {
            var spec = ICONS[name];
            var svg = document.createElementNS(NS, 'svg');
            svg.setAttribute('viewBox', spec.box);
            svg.setAttribute('aria-hidden', 'true');
            if (spec.size) {
                svg.setAttribute('width', spec.size);
                svg.setAttribute('height', spec.size);
            }
            Object.keys(spec.attrs).forEach(function(k) {
                svg.setAttribute(k, spec.attrs[k]);
            });
            spec.shapes.forEach(function(shape) {
                var node = document.createElementNS(NS, shape[0]);
                Object.keys(shape[1]).forEach(function(k) {
                    node.setAttribute(k, shape[1][k]);
                });
                svg.appendChild(node);
            });
            return svg;
        },

        /**
         * Replace an element's contents with an icon and an optional text label.
         * @param {HTMLElement} el The element.
         * @param {string} name Icon name.
         * @param {string} label Optional label shown after the icon.
         */
        fill: function(el, name, label) {
            while (el.firstChild) {
                el.removeChild(el.firstChild);
            }
            el.appendChild(this.create(name));
            if (label) {
                var span = document.createElement('span');
                span.textContent = label;
                el.appendChild(span);
            }
        }
    };
});
