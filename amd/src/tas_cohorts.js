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
 * TAS editor: AQF level cohort picker that fills Section 2 text.
 *
 * @module     local_rtocompliance/tas_cohorts
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';
import {loadStrings, fmt} from 'local_rtocompliance/lang';
import Notification from 'core/notification';

const STRINGS = [
    'acsflevel',
    'acsfshort',
    'cohortacsf',
    'selectlevel',
    'tickone',
    'applied',
    'entry_cert1',
    'entry_cert2',
    'entry_cert3',
    'entry_cert4',
    'entry_diploma',
    'entry_advdiploma',
    'school_cert1',
    'school_cert2',
    'school_cert3',
    'school_cert4',
    'school_diploma',
    'school_advdiploma',
    'c_leavers10',
    'c_leavers12',
    'c_existing',
    'c_experienced',
    'c_supervisors',
    'c_changers',
    'c_jobseekers',
    'c_cald',
    'c_apprentices',
    'c_paraprof',
    'c_managers',
    'c_disability',
    'c_international',
    'cohorttext_intro',
    'cohorttext_line',
    'cohorttext_mature',
    'entryheading',
    'schooleq',
    'entrylln',
    'llnheading',
    'llnbody',
];

/**
 * Initialise the page script once the DOM is ready.
 */
export const init = () => {
    ready(() => {
        loadStrings('js_tas_cohorts_', STRINGS)
            .then((S) => {
                setup(S);
                return S;
            })
            .catch(Notification.exception);
    });
};

/**
 * Wire up the cohort helper.
 *
 * @param {Object} S Loaded strings.
 */
const setup = (S) => {
    (function() {
        var aqfTable = {
            'Cert I': {
                acsf: fmt(S.acsflevel, '1'),
                acsfShort: fmt(S.acsfshort, '1'),
                entry: S.entry_cert1,
                school: S.school_cert1,
            },
            'Cert II': {
                acsf: fmt(S.acsflevel, '2'),
                acsfShort: fmt(S.acsfshort, '2'),
                entry: S.entry_cert2,
                school: S.school_cert2,
            },
            'Cert III': {
                acsf: fmt(S.acsflevel, '2-3'),
                acsfShort: fmt(S.acsfshort, '2-3'),
                entry: S.entry_cert3,
                school: S.school_cert3,
            },
            'Cert IV': {
                acsf: fmt(S.acsflevel, '3'),
                acsfShort: fmt(S.acsfshort, '3'),
                entry: S.entry_cert4,
                school: S.school_cert4,
            },
            Diploma: {
                acsf: fmt(S.acsflevel, '3-4'),
                acsfShort: fmt(S.acsfshort, '3-4'),
                entry: S.entry_diploma,
                school: S.school_diploma,
            },
            'Advanced Diploma': {
                acsf: fmt(S.acsflevel, '4'),
                acsfShort: fmt(S.acsfshort, '4'),
                entry: S.entry_advdiploma,
                school: S.school_advdiploma,
            },
        };
        var allCohorts = [
            {name: S.c_leavers10, levels: ['Cert I', 'Cert II'], acsf: '1-2'},
            {name: S.c_leavers12, levels: ['Cert II', 'Cert III'], acsf: '2-3'},
            {name: S.c_existing, levels: ['Cert II', 'Cert III', 'Cert IV'], acsf: '2-3'},
            {name: S.c_experienced, levels: ['Cert III', 'Cert IV', 'Diploma'], acsf: '3'},
            {name: S.c_supervisors, levels: ['Cert IV', 'Diploma'], acsf: '3-4'},
            {name: S.c_changers, levels: ['Cert II', 'Cert III', 'Cert IV'], acsf: '2-3'},
            {name: S.c_jobseekers, levels: ['Cert I', 'Cert II'], acsf: '1-2'},
            {name: S.c_cald, levels: ['Cert I', 'Cert II', 'Cert III'], acsf: '1-3'},
            {name: S.c_apprentices, levels: ['Cert II', 'Cert III', 'Cert IV'], acsf: '2-3'},
            {name: S.c_paraprof, levels: ['Cert IV', 'Diploma'], acsf: '3-4'},
            {name: S.c_managers, levels: ['Diploma', 'Advanced Diploma'], acsf: '4-5'},
            {name: S.c_disability, levels: ['Cert I', 'Cert II', 'Cert III'], acsf: '1-3'},
            {name: S.c_international, levels: ['Cert III', 'Cert IV', 'Diploma'], acsf: '3'},
        ];

        var selEl = document.getElementById('rtoc-aqf-level');
        var gridEl = document.getElementById('rtoc-cohort-grid');
        var checkboxEl = document.getElementById('rtoc-cohort-checkboxes');
        var schoolEl = document.getElementById('rtoc-school-info');
        var schoolEqEl = document.getElementById('rtoc-school-eq');
        var statusEl = document.getElementById('rtoc-cohort-status');

        selEl.addEventListener('change', function() {
            var level = selEl.value;
            if (!level) {
                gridEl.style.display = 'none';
                schoolEl.style.display = 'none';
                return;
            }
            var info = aqfTable[level];
            schoolEqEl.textContent = info.school;
            schoolEl.style.display = 'block';
            checkboxEl.replaceChildren();
            allCohorts.forEach(function(c, i) {
                var applicable = c.levels.indexOf(level) !== -1;
                var div = document.createElement('div');
                div.style.cssText =
                    'display:flex;align-items:center;gap:6px;padding:5px 8px;border-radius:4px;background:' +
                    (applicable ? '#e8f5e9' : '#f5f5f5') +
                    ';border:1px solid ' +
                    (applicable ? '#a5d6a7' : '#e0e0e0') +
                    ';';
                var cb = document.createElement('input');
                cb.type = 'checkbox';
                cb.id = 'rtoc-cohort-' + i;
                cb.value = c.name;
                if (applicable) {
                    cb.checked = true;
                }
                var lbl = document.createElement('label');
                lbl.htmlFor = 'rtoc-cohort-' + i;
                lbl.style.cssText =
                    'font-size:12px;margin:0;cursor:pointer;color:' + (applicable ? '#1b5e20' : '#757575') + ';';
                lbl.textContent = applicable ? fmt(S.cohortacsf, {name: c.name, acsf: c.acsf}) : c.name;
                div.appendChild(cb);
                div.appendChild(lbl);
                checkboxEl.appendChild(div);
            });
            gridEl.style.display = 'block';
        });

        document.getElementById('rtoc-apply-section2').addEventListener('click', function() {
            var level = selEl.value;
            if (!level) {
                statusEl.textContent = S.selectlevel;
                return;
            }
            var info = aqfTable[level];
            var selected = [];
            allCohorts.forEach(function(c, i) {
                var cb = document.getElementById('rtoc-cohort-' + i);
                if (cb && cb.checked) {
                    selected.push(c);
                }
            });
            if (!selected.length) {
                statusEl.textContent = S.tickone;
                return;
            }

            var cohortText = fmt(S.cohorttext_intro, level) + '\n\n';
            selected.forEach(function(c) {
                cohortText += fmt(S.cohorttext_line, {name: c.name, acsf: c.acsf}) + '\n';
            });
            cohortText += '\n' + S.cohorttext_mature;

            var entryText =
                fmt(S.entryheading, level) + '\n' + info.entry + '\n\n' + fmt(S.schooleq, info.school) + '\n\n' + S.entrylln;

            var llnText = fmt(S.llnheading, info.acsfShort) + '\n\n' + fmt(S.llnbody, info.acsf);

            var cohortTA = document.querySelector("textarea[name='targetcohort']");
            var entryTA = document.querySelector("textarea[name='entryrequirements']");
            var llnTA = document.querySelector("textarea[name='llnrequirements']");
            if (cohortTA) {
                cohortTA.value = cohortText;
            }
            if (entryTA) {
                entryTA.value = entryText;
            }
            if (llnTA) {
                llnTA.value = llnText;
            }
            statusEl.textContent = fmt(S.applied, selected.length);
            statusEl.style.color = '#2e7d32';
        });

        document.getElementById('rtoc-clear-cohorts').addEventListener('click', function() {
            var cbs = checkboxEl.querySelectorAll('input[type=checkbox]');
            cbs.forEach(function(cb) {
                cb.checked = false;
            });
            statusEl.textContent = '';
        });
    })();
};
