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
 * Workforce check calculator: trainer load, assessment load, unit-to-trainer gaps and a draft summary.
 *
 * @module     local_rtocompliance/workforce_management
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';
import {h, fill} from 'local_rtocompliance/dom';
import {loadStrings, fmt} from 'local_rtocompliance/lang';
import Notification from 'core/notification';

const RATIOS = {'face-to-face': 20, online: 12, workplace: 15, mixed: 25};
// Language string names (js_workforce_management_*) of the delivery mode labels.
const MODE_LABELS = {'face-to-face': 'mode_f2f', online: 'mode_online', workplace: 'mode_workplace', mixed: 'mode_mixed'};
const STRINGS = [
    'mode_f2f',
    'mode_online',
    'mode_workplace',
    'mode_mixed',
    'overbenchmark',
    'sufficient',
    'nearcapacity',
    'ratio',
    'activetrainers',
    'enrolledstudents',
    'trainersneeded',
    'benchmarkcapacity',
    'nstudents',
    'utilisation',
    'percent',
    'esthours',
    'hrspertrainer',
    'loadstatus',
    'loadok',
    'overloaded',
    'breakdown',
    'component',
    'hoursweek',
    'deliveryhours',
    'markinghours',
    'totalmarking',
    'supporthours',
    'totalload',
    'hrseach',
    'weeklycapacity',
    'hrs',
    'alert_overloaded',
    'alert_needmore',
    'alert_approaching',
    'alert_sufficient',
    'assignment',
    'unitcode',
    'assignedtrainer',
    'status',
    'notassigned',
    'gap',
    'assigned',
    'alert_gaps',
    'alert_nogaps',
    'sum_title',
    'sum_generated',
    'sum_intro',
    'sum_current',
    'sum_mode',
    'sum_trainers',
    'sum_students',
    'sum_ratio',
    'sum_utilisation',
    'sum_loadanalysis',
    'sum_load',
    'sum_status_ok',
    'sum_status_action',
    'sum_ok',
    'sum_action',
    'sum_mapping',
    'sum_units',
    'sum_assigned',
    'sum_gaps',
    'sum_gapunits',
    'sum_gapaction',
    'sum_nominated',
    'sum_footer',
];
// Language strings, loaded once in init().
let S = {};
const CELL = 'padding:7px;border:1px solid #e5e7eb;';
const CELL_R = CELL + 'text-align:right;';

/**
 * Value of an input as a number.
 *
 * @param {string} id Element id.
 * @param {boolean} float Parse as float.
 * @returns {number}
 */
const num = (id, float) => {
    const el = document.getElementById(id);
    const value = el ? el.value : '';
    return float ? parseFloat(value) : parseInt(value, 10);
};

/**
 * Parse "UNIT | Trainer" lines.
 *
 * @param {string} raw Text.
 * @returns {Array<{unit: string, trainer: string, gap: boolean}>}
 */
const parseUnits = (raw) =>
    raw
        .split('\n')
        .map((l) => l.trim())
        .filter((l) => l.length > 0)
        .map((line) => {
            const parts = line.split('|');
            const unit = parts[0] ? parts[0].trim() : '';
            const trainer = parts[1] ? parts[1].trim() : '';
            const gap = !trainer || trainer.toLowerCase().indexOf('no trainer') !== -1 || trainer === '-';
            return {unit: unit, trainer: gap ? '' : trainer, gap: gap};
        })
        .filter((r) => r.unit !== '');

/**
 * A two-column summary row.
 *
 * @param {string} label Label.
 * @param {*} value Value.
 * @param {string} colour Optional value colour.
 * @returns {HTMLElement}
 */
const summaryRow = (label, value, colour) =>
    h(
        'tr',
        null,
        h('td', {style: 'padding:4px 0;color:#374151;'}, label),
        h('td', {style: 'font-weight:600;text-align:right;' + (colour ? 'color:' + colour + ';' : '')}, value)
    );

/**
 * Read the inputs and work out the figures.
 *
 * @returns {Object|null} Figures, or null when trainers or students are missing.
 */
const compute = () => {
    const trainers = num('wfm-trainers') || 0;
    const students = num('wfm-students') || 0;
    const mode = document.getElementById('wfm-mode').value;
    const quals = num('wfm-quals') || 1;
    const assessPerQual = num('wfm-assess') || 5;
    const markingTime = num('wfm-assess-type', true) || 2;
    const deliveryWeeks = num('wfm-weeks') || 10;
    const capacity = num('wfm-capacity') || 30;
    const unitRaw = document.getElementById('wfm-unit-map').value;
    if (!trainers || !students) {
        return null;
    }
    const benchmark = RATIOS[mode] || 20;
    const modeLabel = MODE_LABELS[mode] ? S[MODE_LABELS[mode]] : mode;
    const ratio = students / trainers;
    const benchmarkCapacity = trainers * benchmark;
    const utilisation = Math.round((students / benchmarkCapacity) * 100);
    const trainersNeeded = Math.ceil(students / benchmark);
    const deliveryHours = quals * 10;
    const totalMarkingHours = students * assessPerQual * markingTime;
    const markingHours = Number((totalMarkingHours / deliveryWeeks).toFixed(2));
    const supportHours = mode === 'online' ? students * 3 : students;
    const totalLoad = deliveryHours + markingHours + supportHours;
    const hoursPerTrainer = totalLoad / trainers;
    const loadOk = hoursPerTrainer <= capacity;

    return {
        trainers,
        students,
        mode,
        quals,
        assessPerQual,
        markingTime,
        deliveryWeeks,
        capacity,
        benchmark,
        modeLabel,
        ratio,
        benchmarkCapacity,
        utilisation,
        trainersNeeded,
        deliveryHours,
        totalMarkingHours,
        markingHours,
        supportHours,
        totalLoad,
        hoursPerTrainer,
        loadOk,
        units: parseUnits(unitRaw),
    };
};

/**
 * Draw the result card and the trainer load table.
 *
 * @param {Object} d Figures from compute().
 */
const renderLoad = (d) => {
    const {
        trainers,
        students,
        mode,
        quals,
        assessPerQual,
        markingTime,
        deliveryWeeks,
        capacity,
        benchmark,
        ratio,
        benchmarkCapacity,
        utilisation,
        trainersNeeded,
        deliveryHours,
        totalMarkingHours,
        markingHours,
        supportHours,
        totalLoad,
        hoursPerTrainer,
        loadOk,
    } = d;
    let look = ['#fee2e2', '#fca5a5', '#991b1b', S.overbenchmark, '\u2715'];
    if (students <= benchmarkCapacity * 0.8) {
        look = ['#d1fae5', '#6ee7b7', '#065f46', S.sufficient, '\u2713'];
    } else if (students <= benchmarkCapacity) {
        look = ['#fef9c3', '#fde047', '#854d0e', S.nearcapacity, '\u26A0'];
    }
    const result = document.getElementById('wfm-result');
    result.style.background = look[0];
    result.style.borderColor = look[1];
    fill(
        result,
        h('div', {style: 'font-size:1.8rem;font-weight:700;color:' + look[2] + ';'}, look[4] + ' ' + look[3]),
        h(
            'div',
            {style: 'font-size:1.3rem;font-weight:600;color:' + look[2] + ';margin:6px 0;'},
            fmt(S.ratio, {ratio: ratio.toFixed(1), benchmark: benchmark})
        ),
        h(
            'table',
            {style: 'width:100%;font-size:0.88rem;border-collapse:collapse;margin-top:10px;'},
            summaryRow(S.activetrainers, trainers),
            summaryRow(S.enrolledstudents, students),
            summaryRow(S.trainersneeded, trainersNeeded, trainers >= trainersNeeded ? '#065f46' : '#991b1b'),
            summaryRow(S.benchmarkcapacity, fmt(S.nstudents, benchmarkCapacity)),
            summaryRow(S.utilisation, fmt(S.percent, utilisation)),
            summaryRow(S.esthours, fmt(S.hrspertrainer, {total: totalLoad.toFixed(0), each: hoursPerTrainer.toFixed(1)})),
            summaryRow(S.loadstatus, loadOk ? S.loadok : S.overloaded, loadOk ? '#065f46' : '#991b1b')
        )
    );

    const th = 'padding:7px;background:#f3f4f6;border:1px solid #e5e7eb;';
    fill(
        document.getElementById('wfm-trainer-output'),
        h(
            'div',
            {className: 'wfm-section'},
            h('h5', null, S.breakdown),
            h(
                'table',
                {style: 'width:100%;font-size:0.88rem;border-collapse:collapse;'},
                h(
                    'tr',
                    null,
                    h('th', {style: th + 'text-align:left;'}, S.component),
                    h('th', {style: th + 'text-align:right;'}, S.hoursweek)
                ),
                h(
                    'tr',
                    null,
                    h('td', {style: CELL}, fmt(S.deliveryhours, quals)),
                    h('td', {style: CELL_R}, deliveryHours.toFixed(0))
                ),
                h(
                    'tr',
                    null,
                    h(
                        'td',
                        {style: CELL},
                        fmt(S.markinghours, {
                            students: students,
                            assess: assessPerQual,
                            time: markingTime,
                            weeks: deliveryWeeks,
                        }),
                        h('br'),
                        h('small', {style: 'color:#6b7280;'}, fmt(S.totalmarking, totalMarkingHours.toFixed(0)))
                    ),
                    h('td', {style: CELL_R}, markingHours.toFixed(1))
                ),
                h(
                    'tr',
                    null,
                    h('td', {style: CELL}, fmt(S.supporthours, mode)),
                    h('td', {style: CELL_R}, supportHours.toFixed(0))
                ),
                h(
                    'tr',
                    {style: 'font-weight:700;'},
                    h('td', {style: CELL + 'background:#f9fafb;'}, fmt(S.totalload, trainers)),
                    h(
                        'td',
                        {style: CELL_R + 'background:#f9fafb;'},
                        fmt(S.hrseach, {total: totalLoad.toFixed(0), each: hoursPerTrainer.toFixed(1)})
                    )
                ),
                h('tr', null, h('td', {style: CELL}, S.weeklycapacity), h('td', {style: CELL_R}, fmt(S.hrs, capacity)))
            )
        )
    );
};

/**
 * Draw the alerts and the unit mapping table.
 *
 * @param {Object} d Figures from compute().
 */
const renderAlerts = (d) => {
    const {
        trainers,
        students,
        capacity,
        benchmark,
        modeLabel,
        benchmarkCapacity,
        utilisation,
        trainersNeeded,
        hoursPerTrainer,
        loadOk,
        units,
    } = d;
    const alerts = [];
    if (!loadOk) {
        alerts.push(['danger', fmt(S.alert_overloaded, {each: hoursPerTrainer.toFixed(1), capacity: capacity})]);
    }
    if (trainers < trainersNeeded) {
        alerts.push([
            'danger',
            fmt(S.alert_needmore, {
                needed: trainersNeeded,
                students: students,
                mode: modeLabel,
                benchmark: benchmark,
                trainers: trainers,
            }),
        ]);
    }
    if (students <= benchmarkCapacity && utilisation > 80) {
        alerts.push(['warn', fmt(S.alert_approaching, utilisation)]);
    }
    if (alerts.length === 0) {
        alerts.push(['ok', S.alert_sufficient]);
    }

    const gapUnits = units.filter((u) => u.gap);
    const mapping = document.getElementById('wfm-mapping-output');
    if (units.length > 0) {
        fill(
            mapping,
            h('h5', {style: 'margin:1rem 0 0.5rem;font-weight:700;'}, S.assignment),
            h(
                'table',
                {className: 'wfm-mapping-table'},
                h(
                    'thead',
                    null,
                    h('tr', null, h('th', null, S.unitcode), h('th', null, S.assignedtrainer), h('th', null, S.status))
                ),
                h(
                    'tbody',
                    null,
                    units.map((u) =>
                        h(
                            'tr',
                            {className: u.gap ? 'gap-row' : 'ok-row'},
                            h('td', null, u.unit),
                            h('td', null, u.trainer || h('em', null, S.notassigned)),
                            h('td', null, u.gap ? S.gap : S.assigned)
                        )
                    )
                )
            )
        );
        if (gapUnits.length > 0) {
            alerts.push(['danger', fmt(S.alert_gaps, gapUnits.length)]);
        } else {
            alerts.push(['ok', fmt(S.alert_nogaps, units.length)]);
        }
    } else {
        fill(mapping);
    }
    fill(
        document.getElementById('wfm-alerts'),
        h(
            'div',
            {style: 'margin-top:0.75rem;'},
            alerts.map((a) => h('div', {className: 'wfm-alert ' + a[0]}, a[1]))
        )
    );
};

/**
 * Write the draft workforce planning summary.
 *
 * @param {Object} d Figures from compute().
 */
const renderSummary = (d) => {
    const {
        trainers,
        students,
        deliveryWeeks,
        capacity,
        benchmark,
        modeLabel,
        ratio,
        utilisation,
        trainersNeeded,
        deliveryHours,
        totalMarkingHours,
        markingHours,
        supportHours,
        hoursPerTrainer,
        loadOk,
        units,
    } = d;
    const gapUnits = units.filter((u) => u.gap);
    const today = new Date().toLocaleDateString('en-AU', {day: '2-digit', month: 'long', year: 'numeric'});
    const lines = [
        S.sum_title,
        fmt(S.sum_generated, today),
        '',
        S.sum_intro,
        '',
        S.sum_current,
        fmt(S.sum_mode, modeLabel),
        fmt(S.sum_trainers, trainers),
        fmt(S.sum_students, students),
        fmt(S.sum_ratio, {ratio: ratio.toFixed(1), benchmark: benchmark}),
        fmt(S.sum_utilisation, utilisation),
        '',
        S.sum_loadanalysis,
        fmt(S.sum_load, {
            needed: trainersNeeded,
            trainers: trainers,
            each: hoursPerTrainer.toFixed(1),
            delivery: deliveryHours,
            marking: markingHours.toFixed(1),
            totalmarking: totalMarkingHours.toFixed(0),
            weeks: deliveryWeeks,
            support: supportHours.toFixed(0),
            capacity: capacity,
        }),
        '',
        loadOk ? S.sum_status_ok : S.sum_status_action,
        loadOk ? S.sum_ok : S.sum_action,
        '',
    ];
    if (units.length > 0) {
        lines.push(
            S.sum_mapping,
            fmt(S.sum_units, units.length),
            fmt(S.sum_assigned, units.length - gapUnits.length),
            fmt(S.sum_gaps, gapUnits.length)
        );
        if (gapUnits.length > 0) {
            lines.push(fmt(S.sum_gapunits, gapUnits.map((u) => u.unit).join(', ')), S.sum_gapaction);
        } else {
            lines.push(S.sum_nominated);
        }
    }
    lines.push('', S.sum_footer);
    document.getElementById('wfm-compliance-text').textContent = lines.join('\n');
    document.getElementById('wfm-compliance-section').style.display = 'block';
};

/**
 * Recalculate everything from the inputs.
 */
const run = () => {
    const d = compute();
    if (!d) {
        return;
    }
    renderLoad(d);
    renderAlerts(d);
    renderSummary(d);
};

/**
 * Initialise.
 */
export const init = () => {
    ready(() => {
        if (!document.getElementById('wfm-result')) {
            return;
        }
        loadStrings('js_workforce_management_', STRINGS)
            .then((strings) => {
                S = strings;
                wire();
                return S;
            })
            .catch(Notification.exception);
    });
};

/**
 * Attach the input listeners and run the first calculation.
 */
const wire = () => {
    [
        'wfm-trainers',
        'wfm-students',
        'wfm-mode',
        'wfm-fte',
        'wfm-quals',
        'wfm-assess',
        'wfm-assess-type',
        'wfm-weeks',
        'wfm-capacity',
        'wfm-unit-map',
    ].forEach((id) => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', run);
            el.addEventListener('change', run);
        }
    });
    run();
};
