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

const RATIOS = {'face-to-face': 20, online: 12, workplace: 15, mixed: 25};
const MODE_LABELS = {'face-to-face': 'Face-to-Face', online: 'Online', workplace: 'Workplace-Based', mixed: 'Mixed/Blended'};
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
    const modeLabel = MODE_LABELS[mode] || mode;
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
    let look = ['#fee2e2', '#fca5a5', '#991b1b', 'Over Benchmark', '\u2715'];
    if (students <= benchmarkCapacity * 0.8) {
        look = ['#d1fae5', '#6ee7b7', '#065f46', 'Sufficient Capacity', '\u2713'];
    } else if (students <= benchmarkCapacity) {
        look = ['#fef9c3', '#fde047', '#854d0e', 'Near Capacity', '\u26A0'];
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
            'Ratio: 1 : ' + ratio.toFixed(1) + ' (benchmark 1 : ' + benchmark + ')'
        ),
        h(
            'table',
            {style: 'width:100%;font-size:0.88rem;border-collapse:collapse;margin-top:10px;'},
            summaryRow('Active trainers/assessors', trainers),
            summaryRow('Enrolled students', students),
            summaryRow('Trainers needed (benchmark)', trainersNeeded, trainers >= trainersNeeded ? '#065f46' : '#991b1b'),
            summaryRow('Benchmark capacity', benchmarkCapacity + ' students'),
            summaryRow('Utilisation', utilisation + '%'),
            summaryRow(
                'Est. total trainer hours/week',
                totalLoad.toFixed(0) + ' hrs (' + hoursPerTrainer.toFixed(1) + ' per trainer)'
            ),
            summaryRow('Trainer load status', loadOk ? '\u2713 OK' : '\u2715 Overloaded', loadOk ? '#065f46' : '#991b1b')
        )
    );

    const th = 'padding:7px;background:#f3f4f6;border:1px solid #e5e7eb;';
    fill(
        document.getElementById('wfm-trainer-output'),
        h(
            'div',
            {className: 'wfm-section'},
            h('h5', null, 'Trainer Load Breakdown'),
            h(
                'table',
                {style: 'width:100%;font-size:0.88rem;border-collapse:collapse;'},
                h(
                    'tr',
                    null,
                    h('th', {style: th + 'text-align:left;'}, 'Component'),
                    h('th', {style: th + 'text-align:right;'}, 'Hours/Week')
                ),
                h(
                    'tr',
                    null,
                    h('td', {style: CELL}, 'Delivery hours (' + quals + ' qual × 10 hrs)'),
                    h('td', {style: CELL_R}, deliveryHours.toFixed(0))
                ),
                h(
                    'tr',
                    null,
                    h(
                        'td',
                        {style: CELL},
                        'Marking hours weekly avg (' +
                            students +
                            ' students × ' +
                            assessPerQual +
                            ' assessments × ' +
                            markingTime +
                            ' hrs ÷ ' +
                            deliveryWeeks +
                            ' weeks)',
                        h('br'),
                        h(
                            'small',
                            {style: 'color:#6b7280;'},
                            'Total course marking: ' + totalMarkingHours.toFixed(0) + ' hrs'
                        )
                    ),
                    h('td', {style: CELL_R}, markingHours.toFixed(1))
                ),
                h(
                    'tr',
                    null,
                    h('td', {style: CELL}, 'Support hours (' + mode + ' mode)'),
                    h('td', {style: CELL_R}, supportHours.toFixed(0))
                ),
                h(
                    'tr',
                    {style: 'font-weight:700;'},
                    h('td', {style: CELL + 'background:#f9fafb;'}, 'Total load / ' + trainers + ' trainers'),
                    h(
                        'td',
                        {style: CELL_R + 'background:#f9fafb;'},
                        totalLoad.toFixed(0) + ' hrs (' + hoursPerTrainer.toFixed(1) + ' each)'
                    )
                ),
                h(
                    'tr',
                    null,
                    h('td', {style: CELL}, 'Trainer weekly capacity'),
                    h('td', {style: CELL_R}, capacity + ' hrs')
                )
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
        alerts.push([
            'danger',
            'Trainers are overloaded — each trainer carries ' +
                hoursPerTrainer.toFixed(1) +
                ' hrs against a ' +
                capacity +
                '-hr capacity. Recruit additional staff or redistribute workload.',
        ]);
    }
    if (trainers < trainersNeeded) {
        alerts.push([
            'danger',
            'You need ' +
                trainersNeeded +
                ' trainer(s) for your current student load (' +
                students +
                ' students on ' +
                modeLabel +
                ' at 1:' +
                benchmark +
                ' benchmark) but only have ' +
                trainers +
                '. Action: recruit or reduce intake.',
        ]);
    }
    if (students <= benchmarkCapacity && utilisation > 80) {
        alerts.push([
            'warn',
            'Approaching benchmark capacity (' +
                utilisation +
                '% utilised). Consider buffer capacity before taking on new enrolments.',
        ]);
    }
    if (alerts.length === 0) {
        alerts.push(['ok', 'Workforce allocation is sufficient for the current student load.']);
    }

    const gapUnits = units.filter((u) => u.gap);
    const mapping = document.getElementById('wfm-mapping-output');
    if (units.length > 0) {
        fill(
            mapping,
            h('h5', {style: 'margin:1rem 0 0.5rem;font-weight:700;'}, 'Unit-to-Trainer Assignment'),
            h(
                'table',
                {className: 'wfm-mapping-table'},
                h(
                    'thead',
                    null,
                    h('tr', null, h('th', null, 'Unit Code'), h('th', null, 'Assigned Trainer'), h('th', null, 'Status'))
                ),
                h(
                    'tbody',
                    null,
                    units.map((u) =>
                        h(
                            'tr',
                            {className: u.gap ? 'gap-row' : 'ok-row'},
                            h('td', null, u.unit),
                            h('td', null, u.trainer || h('em', null, 'Not assigned')),
                            h('td', null, u.gap ? '\u2715 GAP — no qualified trainer assigned' : '\u2713 Assigned')
                        )
                    )
                )
            )
        );
        if (gapUnits.length > 0) {
            alerts.push([
                'danger',
                gapUnits.length +
                    ' unit(s) have no qualified trainer assigned — action required: recruit or' +
                    ' assign a trainer with verified vocational competency for each gap unit.',
            ]);
        } else {
            alerts.push(['ok', 'All ' + units.length + ' units have a qualified trainer assigned.']);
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
        'WORKFORCE PLANNING SUMMARY (DRAFT — for RTO review)',
        'Generated: ' + today,
        '',
        "This summary supports the RTO's workforce planning under Standard 3.1 of the Standards for Registered Training" +
            ' Organisations (RTOs) 2025. It is a planning worksheet based on the figures entered below and does not by itself' +
            ' demonstrate compliance — the RTO must confirm the data and hold the underlying evidence.',
        '',
        'CURRENT WORKFORCE STATUS',
        'Delivery mode: ' + modeLabel,
        'Active trainers/assessors: ' + trainers,
        'Enrolled students: ' + students,
        'Current ratio: 1 : ' +
            ratio.toFixed(1) +
            ' (indicative planning benchmark 1 : ' +
            benchmark +
            ' — not an ASQA-mandated ratio)',
        'Benchmark utilisation: ' + utilisation + '%',
        '',
        'TRAINER LOAD ANALYSIS',
        'Based on current data, ' +
            trainersNeeded +
            ' trainer(s) are required to support delivery. The current workforce of ' +
            trainers +
            ' trainer(s) carries an estimated load of ' +
            hoursPerTrainer.toFixed(1) +
            ' hours per trainer per week (delivery: ' +
            deliveryHours +
            ' hrs, marking weekly avg: ' +
            markingHours.toFixed(1) +
            ' hrs [total course marking: ' +
            totalMarkingHours.toFixed(0) +
            ' hrs spread over ' +
            deliveryWeeks +
            ' weeks], student support: ' +
            supportHours.toFixed(0) +
            ' hrs) against a weekly capacity of ' +
            capacity +
            ' hours per trainer.',
        '',
        'WORKFORCE STATUS: ' + (loadOk ? 'SUFFICIENT' : 'ACTION REQUIRED'),
        loadOk
            ? 'The RTO has sufficient trainer capacity to maintain quality training and assessment outcomes for the' +
              ' current cohort.'
            : 'ACTION: Trainer workload exceeds capacity. Immediate recruitment or workload redistribution is required' +
              ' to maintain' +
              ' quality outcomes.',
        '',
    ];
    if (units.length > 0) {
        lines.push(
            'UNIT-TO-TRAINER MAPPING',
            'Total units in scope: ' + units.length,
            'Units with assigned trainer: ' + (units.length - gapUnits.length),
            'Coverage gaps: ' + gapUnits.length
        );
        if (gapUnits.length > 0) {
            lines.push(
                'Gap units: ' + gapUnits.map((u) => u.unit).join(', '),
                'ACTION: Assign a trainer to each gap unit and verify their vocational competency in the Trainer &' +
                    ' Assessor Register.'
            );
        } else {
            lines.push(
                'A trainer has been nominated against every unit above. These assignments are self-reported on this page and' +
                    " are NOT verified here — confirm each trainer's vocational competency and currency against the Trainer &" +
                    ' Assessor Register before relying on this summary.'
            );
        }
    }
    lines.push(
        '',
        'DRAFT worksheet generated by the RTO Compliance plugin from the figures entered above. It is a planning aid' +
            ' only. On its own it is not audit evidence — the RTO must review the figures, verify trainer credentials in the' +
            ' Trainer & Assessor Register, and retain the supporting records.'
    );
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
    });
};
