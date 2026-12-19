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

/**
 * Initialise the page script once the DOM is ready.
 */
export const init = () => {
    ready(() => {
        (function() {
            var aqfTable = {
                'Cert I': {
                    acsf: 'Level 1',
                    acsfShort: 'ACSF Level 1',
                    entry: 'No formal prerequisites. Open entry for all learners.',
                    school: 'Year 9 or below equivalent',
                },
                'Cert II': {
                    acsf: 'Level 2',
                    acsfShort: 'ACSF Level 2',
                    entry: 'Basic literacy and numeracy skills recommended. No formal qualifications required.',
                    school: 'Year 10 equivalent',
                },
                'Cert III': {
                    acsf: 'Level 2-3',
                    acsfShort: 'ACSF Level 2-3',
                    entry: 'Certificate II or equivalent vocational experience recommended.',
                    school: 'Year 11-12 equivalent',
                },
                'Cert IV': {
                    acsf: 'Level 3',
                    acsfShort: 'ACSF Level 3',
                    entry: 'Certificate III or relevant industry experience required.',
                    school: 'Year 12 / ATAR equivalent',
                },
                Diploma: {
                    acsf: 'Level 3-4',
                    acsfShort: 'ACSF Level 3-4',
                    entry: 'Certificate IV or demonstrated equivalent industry experience required.',
                    school: 'Year 12 / ATAR equivalent',
                },
                'Advanced Diploma': {
                    acsf: 'Level 4',
                    acsfShort: 'ACSF Level 4',
                    entry: 'Diploma or substantial demonstrated industry experience required.',
                    school: 'Post-Year 12 / undergraduate equivalent',
                },
            };
            var allCohorts = [
                {name: 'School Leavers (Year 10)', levels: ['Cert I', 'Cert II'], acsf: '1-2'},
                {name: 'School Leavers (Year 12)', levels: ['Cert II', 'Cert III'], acsf: '2-3'},
                {name: 'Existing Workers', levels: ['Cert II', 'Cert III', 'Cert IV'], acsf: '2-3'},
                {name: 'Experienced Workers', levels: ['Cert III', 'Cert IV', 'Diploma'], acsf: '3'},
                {name: 'Supervisors / Team Leaders', levels: ['Cert IV', 'Diploma'], acsf: '3-4'},
                {name: 'Career Changers', levels: ['Cert II', 'Cert III', 'Cert IV'], acsf: '2-3'},
                {name: 'Job Seekers / Unemployed', levels: ['Cert I', 'Cert II'], acsf: '1-2'},
                {name: 'CALD / ESL Learners', levels: ['Cert I', 'Cert II', 'Cert III'], acsf: '1-3'},
                {name: 'Apprentices / Trainees', levels: ['Cert II', 'Cert III', 'Cert IV'], acsf: '2-3'},
                {name: 'Para-Professional Staff', levels: ['Cert IV', 'Diploma'], acsf: '3-4'},
                {name: 'Managers / Senior Leaders', levels: ['Diploma', 'Advanced Diploma'], acsf: '4-5'},
                {name: 'Learners with Disability Support Needs', levels: ['Cert I', 'Cert II', 'Cert III'], acsf: '1-3'},
                {name: 'International Students', levels: ['Cert III', 'Cert IV', 'Diploma'], acsf: '3'},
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
                    lbl.textContent = c.name + (applicable ? ' (ACSF ' + c.acsf + ')' : '');
                    div.appendChild(cb);
                    div.appendChild(lbl);
                    checkboxEl.appendChild(div);
                });
                gridEl.style.display = 'block';
            });

            document.getElementById('rtoc-apply-section2').addEventListener('click', function() {
                var level = selEl.value;
                if (!level) {
                    statusEl.textContent = 'Please select an AQF level first.';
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
                    statusEl.textContent = 'Tick at least one cohort.';
                    return;
                }

                var cohortText = 'Target learner cohorts for this ' + level + ' qualification include:\n\n';
                selected.forEach(function(c) {
                    cohortText += '- ' + c.name + ' (ACSF ' + c.acsf + ')\n';
                });
                cohortText +=
                    '\nMature-age learners (4+ years industry experience) are also eligible subject to LLN assessment.';

                var entryText =
                    'Entry Requirements (' +
                    level +
                    '):\n' +
                    info.entry +
                    '\n\nSchool Equivalence: ' +
                    info.school +
                    '\n\n' +
                    'All prospective learners must complete a pre-enrolment LLN assessment prior to enrolment. ' +
                    'Learners who do not meet the minimum literacy and numeracy requirements will be referred to' +
                        ' Foundation Skills programs.';

                var llnText =
                    'Minimum Language, Literacy and Numeracy (LLN) Requirements: ' +
                    info.acsfShort +
                    '\n\n' +
                    'All learners undertake a pre-training LLN assessment (ACSF-aligned) prior to commencement. ' +
                    'Learners assessed below ' +
                    info.acsf +
                    ' are referred to an appropriate Foundation Skills program before enrolment. ' +
                    'Reasonable adjustments are available for learners with diagnosed learning difficulties.';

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
                statusEl.textContent =
                    'Applied \u2713 ' + selected.length + ' cohort(s) — review and customise the text below.';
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
    });
};
