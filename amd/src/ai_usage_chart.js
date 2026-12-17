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
 * Daily activity chart on the AI credit usage report.
 *
 * @module     local_rtocompliance/ai_usage_chart
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/chartjs', 'core/str', 'core/notification'], function(Chart, Str, Notification) {
    return {
        /**
         * Draw the chart from the canvas's data-daily attribute.
         * @param {string} canvasid Id of the canvas.
         */
        init: function(canvasid) {
            var ctx = document.getElementById(canvasid);
            if (!ctx) {
                return;
            }
            var data = JSON.parse(ctx.getAttribute('data-daily') || '{}');
            Str.get_strings([
                {key: 'aiusage_calls', component: 'local_rtocompliance'},
                {key: 'aiusage_creditsused', component: 'local_rtocompliance'},
                {key: 'aiusage_credits', component: 'local_rtocompliance'}
            ]).then(function(labels) {
                new Chart(ctx, {
                    type: 'bar',
                    data: {
                        labels: data.labels || [],
                        datasets: [
                            {
                                label: labels[0],
                                data: data.calls || [],
                                backgroundColor: 'rgba(79, 110, 247, 0.7)',
                                borderColor: '#4f6ef7',
                                borderWidth: 1,
                                borderRadius: 3,
                                yAxisID: 'y'
                            },
                            {
                                label: labels[1],
                                data: data.credits || [],
                                type: 'line',
                                borderColor: '#2563eb',
                                backgroundColor: 'rgba(37, 99, 235, 0.08)',
                                borderWidth: 2,
                                pointRadius: 2,
                                fill: true,
                                tension: 0.3,
                                yAxisID: 'y2'
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        interaction: {mode: 'index', intersect: false},
                        plugins: {
                            legend: {position: 'top', labels: {boxWidth: 12, font: {size: 11}}}
                        },
                        scales: {
                            y: {beginAtZero: true, ticks: {stepSize: 1}, title: {display: true, text: labels[0]}},
                            y2: {beginAtZero: true, position: 'right', grid: {drawOnChartArea: false},
                                title: {display: true, text: labels[2]}}
                        }
                    }
                });
                return null;
            }).catch(Notification.exception);
        }
    };
});
