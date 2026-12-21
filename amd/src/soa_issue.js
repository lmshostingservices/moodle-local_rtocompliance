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
 * Statement of Attainment issuer: student typeahead, eligible units table, qualification groups and generation.
 *
 * @module     local_rtocompliance/soa_issue
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {ready, tell} from 'local_rtocompliance/actions';
import {h, fill} from 'local_rtocompliance/dom';
import {loadStrings, fmt, fmtNodes} from 'local_rtocompliance/lang';

let allUnits = [];
let allGroups = [];
let sortCol = 'code';
let sortDir = 1;
// Selected user id, kept here because the native select is hidden behind the typeahead.
let selectedUserId = '';
// Language strings (js_soa_issue_*), loaded once in init().
let S = {};

const OUTCOME_SHORT = {
    "20": {label: 'outcome_competent', bg: '#d1fae5', fg: '#065f46'},
    "51": {label: 'outcome_rpl', bg: '#dbeafe', fg: '#1e40af'},
    "52": {label: 'outcome_credit', bg: '#ede9fe', fg: '#5b21b6'},
    "81": {label: 'outcome_superseded', bg: '#f3f4f6', fg: '#374151'},
    "82": {label: 'outcome_superseded', bg: '#f3f4f6', fg: '#374151'},
    "53": {label: 'outcome_rpldenied', bg: '#fee2e2', fg: '#991b1b'},
};
const STRINGS = [
    'active',
    'allcompliant',
    'allquals',
    'autofilled',
    'autofilled_one',
    'blocked',
    'certnumber',
    'cleartitle',
    'completedunits',
    'compliant',
    'couldnot',
    'counter',
    'counter_filter',
    'counter_filters',
    'credits',
    'creditstitle',
    'detected',
    'download',
    'downloadtitle',
    'eg',
    'eg_qualname',
    'eg_skillsetname',
    'errgate',
    'errgate_one',
    'existingsoas',
    'from',
    'generate',
    'generate_many',
    'generate_one',
    'groupblocked',
    'groupcompliant',
    'heading',
    'issued',
    'loading',
    'loadingstudent',
    'loadingunits',
    'multidetected',
    'multidetected_help',
    'nblocked',
    'nogroups',
    'nomapping',
    'nomapping_help',
    'nomatch',
    'nostudents',
    'nounits',
    'nwarnings',
    'nwarnings_one',
    'onexisting',
    'outcome_competent',
    'outcome_credit',
    'outcome_rpl',
    'outcome_rpldenied',
    'outcome_superseded',
    'outcometitle',
    'pickerplaceholder',
    'qualcode',
    'qualcodetitle',
    'qualname',
    'selectall',
    'selectalltitle',
    'selectcomp',
    'selectcomptitle',
    'selectstudent',
    'selectunit',
    'skillsetcode',
    'skillsetname',
    'status',
    'studentnotfound',
    'students',
    'students_one',
    'studentsmatching',
    'studentsmatching_one',
    'suspended',
    'tptitle',
    'unitslisted',
    'unitslisted_one',
    'unitsselected',
    'unitsselected_one',
    'unmapped',
    'unmappednote',
    'unmappednote_one',
    'unmappedtitle',
    'usi',
    'usiexempt',
    'usinotrecorded',
    'usinotverified',
    'usiverified',
    'viewall',
    'viewalltitle',
    'warngate',
    'warngate_one',
    'warning',
];
const FILTER_IDS = [
    '#rtoc-unit-search',
    '#rtoc-unit-filter-group',
    '#rtoc-unit-filter-compliance',
    '#rtoc-unit-filter-outcome',
    '#rtoc-unit-date-from',
    '#rtoc-unit-date-to',
];

/**
 * First matching element.
 *
 * @param {string} sel Selector.
 * @returns {HTMLElement|null}
 */
const qs = (sel) => document.querySelector(sel);

/**
 * All matching elements.
 *
 * @param {string} sel Selector.
 * @returns {HTMLElement[]}
 */
const qsa = (sel) => Array.from(document.querySelectorAll(sel));

/**
 * Find a checkbox by its unit key without building a selector from DB text.
 *
 * @param {string} cls Checkbox selector.
 * @param {string} key Unit key.
 * @returns {HTMLInputElement|null}
 */
const cbByKey = (cls, key) => qsa(cls).find((el) => String(el.dataset.unitkey) === String(key)) || null;

/**
 * Format a timestamp as dd/mm/yyyy.
 *
 * @param {number} ts Unix time.
 * @returns {string}
 */
const fmtDate = (ts) => {
    if (!ts) {
        return '';
    }
    const d = new Date(ts * 1000);
    return ('0' + d.getDate()).slice(-2) + '/' + ('0' + (d.getMonth() + 1)).slice(-2) + '/' + d.getFullYear();
};

/**
 * Training Package prefix of a unit code (HLTAID011 gives HLT).
 *
 * @param {string} unitcode Unit code.
 * @returns {string}
 */
const tpPrefix = (unitcode) => {
    const m = (unitcode || '').match(/^([A-Z]{2,5})(?=\d)/);
    return m ? m[1] : '';
};

/**
 * Coloured chip for an AVETMISS outcome code.
 *
 * @param {string} oc Outcome code.
 * @returns {HTMLElement}
 */
const outcomeChip = (oc) => {
    const info = OUTCOME_SHORT[String(oc)];
    if (!info) {
        return h('span', {style: 'font-size:11px;color:#9ca3af;'}, oc || '—');
    }
    return h(
        'span',
        {
            style:
                'font-size:11px;font-weight:600;padding:2px 7px;border-radius:999px;background:' +
                info.bg +
                ';color:' +
                info.fg +
                ';',
            title: fmt(S.outcometitle, oc),
        },
        S[info.label]
    );
};

/**
 * Compliance badge of a unit.
 *
 * @param {Object} unit Unit.
 * @returns {HTMLElement}
 */
const complianceBadge = (unit) => {
    const errs = (unit.compliance && unit.compliance.errors) || [];
    const warns = (unit.compliance && unit.compliance.warnings) || [];
    if (errs.length > 0) {
        return h(
            'span',
            {className: 'rtoc-comp-badge rtoc-comp-err', title: errs.concat(warns).join(' | ')},
            fmt(S.blocked, errs.length)
        );
    }
    if (warns.length > 0) {
        return h(
            'span',
            {className: 'rtoc-comp-badge rtoc-comp-warn', title: warns.join(' | ')},
            fmt(S.warning, warns.length)
        );
    }
    return h('span', {className: 'rtoc-comp-badge rtoc-comp-ok'}, S.compliant);
};

/**
 * Training Package badge.
 *
 * @param {string} unitcode Unit code.
 * @returns {HTMLElement|null}
 */
const tpBadge = (unitcode) => {
    const tp = tpPrefix(unitcode);
    return tp
        ? h(
              'span',
              {
                  style:
                      'font-size:10px;font-family:monospace;background:#f1f5f9;color:#475569;padding:1px 5px;' +
                      'border-radius:3px;margin-right:4px;vertical-align:middle;',
                  title: fmt(S.tptitle, tp),
              },
              tp
          )
        : null;
};

/**
 * Briefly highlight a field that was filled in for the user.
 *
 * @param {HTMLElement} el Field.
 */
const flashField = (el) => {
    el.style.background = '#f0fdf4';
    setTimeout(() => {
        el.style.background = '';
    }, 1200);
};

/**
 * Call the SOA web service.
 *
 * @param {Object} params Parameters; "action" picks the operation.
 * @returns {Promise<Object>} Decoded result ({ok: false, error} on failure).
 */
const post = async(params) => {
    const args = Object.assign({}, params);
    delete args.action;
    try {
        const res = await Ajax.call([
            {methodname: 'local_rtocompliance_soa_action', args: {action: params.action || '', args: JSON.stringify(args)}},
        ])[0];
        return JSON.parse(res.result);
    } catch (e) {
        return {ok: false, error: String(e && e.message ? e.message : e)};
    }
};

/**
 * Show the qualification code and name fields that fit the document type.
 *
 * @param {string} value Document type.
 */
const applyDocType = (value) => {
    const refFields = qs('#rtoc-soa-ref-fields');
    const set = (sel, prop, text) => {
        const el = qs(sel);
        if (el) {
            el[prop] = text;
        }
    };
    if (value === 'standalone') {
        if (refFields) {
            refFields.style.display = 'none';
        }
        return;
    }
    if (refFields) {
        refFields.style.display = '';
    }
    const skillset = value === 'skillset';
    set('#rtoc-soa-refcode-label', 'textContent', skillset ? S.skillsetcode : S.qualcode);
    set('#rtoc-soa-refname-label', 'textContent', skillset ? S.skillsetname : S.qualname);
    set('#rtoc-soa-qualcode', 'placeholder', fmt(S.eg, skillset ? 'HLTSS00049' : 'CHC33021'));
    set('#rtoc-soa-qualname', 'placeholder', skillset ? S.eg_skillsetname : S.eg_qualname);
};

/**
 * Fill Step 3 (document type, qualification code and name) from a group's resolved qualification.
 * Only empty fields are filled so a manual entry is kept.
 *
 * @param {string} groupkey Group key.
 */
const autoPopulateQualFromGroup = (groupkey) => {
    const grp = allGroups.find((g) => String(g.groupkey) === String(groupkey));
    if (!grp) {
        return;
    }
    const qc = qs('#rtoc-soa-qualcode');
    const qn = qs('#rtoc-soa-qualname');
    const dt = qs('#rtoc-soa-doctype');
    if (dt && grp.qualcode) {
        const want = grp.qualtype === 'skillset' ? 'skillset' : 'qualification';
        if (dt.value !== want) {
            dt.value = want;
            applyDocType(want);
        }
    }
    if (qc && !qc.value && grp.qualcode) {
        qc.value = grp.qualcode;
        flashField(qc);
    }
    if (qn && !qn.value && grp.qualname) {
        qn.value = grp.qualname;
        flashField(qn);
    }
    const oc = qs('#rtoc-soa-options-card');
    if (oc) {
        oc.style.display = 'block';
    }
};

/**
 * Map of ticked unit keys.
 *
 * @returns {Object}
 */
const checkedKeys = () => {
    const map = {};
    qsa('.rtoc-unit-cb:checked').forEach((cb) => {
        map[cb.dataset.unitkey] = true;
    });
    return map;
};

/**
 * The units currently ticked.
 *
 * @returns {Object[]}
 */
const selectedUnits = () => {
    const checked = checkedKeys();
    return allUnits.filter((u) => checked[u.unitkey]);
};

/**
 * Update the selection summary, the compliance gate and the Generate button.
 */
const updateSelectionSummary = () => {
    const selected = selectedUnits();
    const errCount = selected.filter((u) => u.compliance.errors && u.compliance.errors.length).length;
    const warnCount = selected.filter((u) => u.compliance.warnings && u.compliance.warnings.length).length;
    const bypass = qs('#rtoc-soa-bypass').checked;
    const plural = (n, one, many) => (n !== 1 ? many : one);
    if (!selected.length) {
        fill(qs('#rtoc-soa-selection-summary'), h('span', {style: 'color:#6b7280;'}, S.nounits));
    } else {
        fill(
            qs('#rtoc-soa-selection-summary'),
            h(
                'strong',
                {style: 'color:#1e3a5f;'},
                fmt(plural(selected.length, S.unitsselected_one, S.unitsselected), selected.length)
            ),
            errCount ? [' \u00a0', h('span', {style: 'color:#dc2626;'}, fmt(S.nblocked, errCount))] : null,
            warnCount
                ? [
                      ' \u00a0',
                      h('span', {style: 'color:#d97706;'}, fmt(plural(warnCount, S.nwarnings_one, S.nwarnings), warnCount)),
                  ]
                : null,
            !errCount && !warnCount ? [' \u00a0', h('span', {style: 'color:#059669;'}, S.allcompliant)] : null
        );
    }
    const box = 'border-radius:5px;padding:8px 10px;font-size:0.82rem;';
    const comp = qs('#rtoc-soa-compliance-summary');
    if (errCount && !bypass) {
        fill(
            comp,
            h(
                'div',
                {style: box + 'background:#fef2f2;border:1px solid #fca5a5;color:#991b1b;'},
                fmt(plural(errCount, S.errgate_one, S.errgate), errCount)
            )
        );
    } else if (warnCount) {
        fill(
            comp,
            h(
                'div',
                {style: box + 'background:#fffbeb;border:1px solid #fcd34d;color:#92400e;'},
                fmt(plural(warnCount, S.warngate_one, S.warngate), warnCount)
            )
        );
    } else {
        fill(comp);
    }
    const button = qs('#rtoc-soa-generate-btn');
    button.disabled = !selected.length || (errCount > 0 && !bypass);
    button.textContent = selected.length
        ? fmt(plural(selected.length, S.generate_one, S.generate_many), selected.length)
        : S.generate;
};

/**
 * Whether a unit passes the compliance and outcome filters.
 *
 * @param {Object} u Unit.
 * @param {string} comp Compliance filter.
 * @param {string} outcome Outcome filter.
 * @returns {boolean}
 */
const passesStatus = (u, comp, outcome) => {
    const warns = u.compliance.warnings && u.compliance.warnings.length;
    const errs = u.compliance.errors && u.compliance.errors.length;
    if ((comp === 'ok' && (!u.compliant || warns)) || (comp === 'warn' && !warns) || (comp === 'err' && !errs)) {
        return false;
    }
    const oc = String(u.outcomeidentifier || '');
    if (outcome === '8x') {
        return oc === '81' || oc === '82';
    }
    return !outcome || oc === outcome;
};

/**
 * Units that pass the table filters.
 *
 * @returns {Object[]}
 */
const filteredUnits = () => {
    const q = (qs('#rtoc-unit-search').value || '').toLowerCase().trim();
    const grp = qs('#rtoc-unit-filter-group').value;
    const comp = qs('#rtoc-unit-filter-compliance').value;
    const outcome = qs('#rtoc-unit-filter-outcome').value;
    const hideIssued = qs('#rtoc-unit-hide-issued').checked;
    const from = qs('#rtoc-unit-date-from').value;
    const to = qs('#rtoc-unit-date-to').value;
    const tsFrom = from ? new Date(from).getTime() / 1000 : 0;
    const tsTo = to ? new Date(to + 'T23:59:59').getTime() / 1000 : 0;
    return allUnits.filter((u) => {
        if (
            q &&
            u.unitcode.toLowerCase().indexOf(q) === -1 &&
            u.unittitle.toLowerCase().indexOf(q) === -1 &&
            tpPrefix(u.unitcode).toLowerCase().indexOf(q) === -1
        ) {
            return false;
        }
        if (grp && String(u.qualgroupkey || 'cat:' + u.categoryid) !== String(grp)) {
            return false;
        }
        if (!passesStatus(u, comp, outcome) || (hideIssued && u.already_on_soa)) {
            return false;
        }
        if (u.completiondate && ((tsFrom && u.completiondate < tsFrom) || (tsTo && u.completiondate > tsTo))) {
            return false;
        }
        return true;
    });
};

/**
 * Sort value of a unit for the current sort column.
 *
 * @param {Object} u Unit.
 * @returns {string|number}
 */
const sortValue = (u) => {
    switch (sortCol) {
        case 'title':
            return u.unittitle;
        case 'group':
            return u.qualgrouplabel || u.categoryname;
        case 'date':
            return u.completiondate || 0;
        case 'outcome':
            return String(u.outcomeidentifier || '');
        default:
            return u.unitcode;
    }
};

/**
 * A full-width message row in the units table.
 *
 * @param {string} text Text.
 * @param {string} colour Colour.
 * @returns {HTMLElement}
 */
const messageRow = (text, colour) =>
    h('tr', null, h('td', {colspan: 7, style: 'padding:20px;text-align:center;color:' + colour + ';'}, text));

/**
 * One row of the units table.
 *
 * @param {Object} u Unit.
 * @param {boolean} checked Ticked.
 * @returns {HTMLElement}
 */
const unitRow = (u, checked) => {
    const warns = u.compliance.warnings && u.compliance.warnings.length;
    const errs = u.compliance.errors && u.compliance.errors.length;
    const qual = u.qualcode
        ? [
              h(
                  'div',
                  {style: 'color:#1e3a5f;font-size:0.82rem;'},
                  h('span', {style: 'font-family:monospace;font-weight:700;'}, u.qualcode),
                  ' ' + (u.qualname || '')
              ),
              h('div', {style: 'color:#9ca3af;font-size:0.72rem;margin-top:1px;'}, u.semesterlabel || ''),
          ]
        : [
              h('div', {style: 'color:#b45309;font-size:0.8rem;'}, S.unmapped),
              h('div', {style: 'color:#9ca3af;font-size:0.72rem;margin-top:1px;'}, u.semesterlabel || u.categoryname || ''),
          ];
    const cb = h('input', {type: 'checkbox', className: 'rtoc-unit-cb', 'data-unitkey': u.unitkey});
    cb.checked = checked;
    cb.addEventListener('change', updateSelectionSummary);
    return h(
        'tr',
        {
            'data-unitkey': u.unitkey,
            'data-courseid': u.courseid,
            'data-compliant': u.compliant ? '1' : '0',
            'data-haswarn': warns ? '1' : '0',
            'data-haserr': errs ? '1' : '0',
            'data-groupkey': u.qualgroupkey || '',
        },
        h('td', null, cb),
        h(
            'td',
            null,
            tpBadge(u.unitcode),
            h('strong', {style: 'color:#1e3a5f;font-family:monospace;font-size:0.83rem;'}, u.unitcode),
            u.already_on_soa
                ? [
                      ' ',
                      h(
                          'span',
                          {
                              style:
                                  'font-size:10px;background:#e0e7ff;color:#4338ca;padding:1px 6px;' + 'border-radius:999px;',
                          },
                          S.onexisting
                      ),
                  ]
                : null
        ),
        h('td', null, u.unittitle),
        h('td', null, qual),
        h('td', {style: 'white-space:nowrap;color:#6b7280;font-size:0.82rem;'}, fmtDate(u.completiondate)),
        h('td', null, outcomeChip(u.outcomeidentifier)),
        h('td', null, complianceBadge(u))
    );
};

/**
 * Redraw the units table.
 */
const renderTable = () => {
    const filtered = filteredUnits();
    filtered.sort((a, b) => {
        const av = sortValue(a);
        const bv = sortValue(b);
        if (av < bv) {
            return -sortDir;
        }
        return av > bv ? sortDir : 0;
    });
    let active = FILTER_IDS.filter((sel) => (qs(sel).value || '').trim()).length;
    if (qs('#rtoc-unit-hide-issued').checked) {
        active++;
    }
    qs('#rtoc-unit-heading').textContent = fmt(S.heading, allUnits.length);
    let counter = S.counter;
    if (active) {
        counter = active > 1 ? S.counter_filters : S.counter_filter;
    }
    qs('#rtoc-table-counter').textContent = fmt(counter, {shown: filtered.length, total: allUnits.length, active: active});
    const tbody = qs('#rtoc-unit-tbody');
    if (!filtered.length) {
        fill(tbody, messageRow(S.nomatch, '#9ca3af'));
        return;
    }
    const checked = checkedKeys();
    fill(
        tbody,
        filtered.map((u) => unitRow(u, !!checked[u.unitkey]))
    );
};

/**
 * Fill the qualification filter of the units table.
 */
const populateGroupFilter = () => {
    const sel = qs('#rtoc-unit-filter-group');
    const seen = {};
    const options = [h('option', {value: ''}, S.allquals)];
    allUnits.forEach((u) => {
        const key = u.qualgroupkey || 'cat:' + u.categoryid;
        if (!seen[key]) {
            seen[key] = true;
            options.push(h('option', {value: key}, u.qualgrouplabel || u.categoryname));
        }
    });
    fill(sel, options);
};

/**
 * One qualification group card.
 *
 * @param {Object} g Group.
 * @returns {HTMLElement}
 */
const groupCard = (g) => {
    const compliant = g.units.filter((u) => u.compliant).length;
    const total = g.units.length;
    const pct = total ? Math.round((compliant / total) * 100) : 0;
    let colour = '#dc2626';
    if (pct === 100) {
        colour = '#059669';
    } else if (pct >= 60) {
        colour = '#d97706';
    }
    const code = g.qualcode || '';
    const codeBadge = code
        ? h(
              'span',
              {
                  style:
                      'font-size:11px;font-family:monospace;background:#eff6ff;color:#1d4ed8;padding:1px 7px;' +
                      'border-radius:3px;margin-right:6px;',
                  title: S.qualcodetitle,
              },
              code
          )
        : h(
              'span',
              {
                  style: 'font-size:11px;background:#fef3c7;color:#92400e;padding:1px 7px;border-radius:3px;margin-right:6px;',
                  title: S.unmappedtitle,
              },
              S.unmapped
          );
    const ns = 'http://www.w3.org/2000/svg';
    const chevron = document.createElementNS(ns, 'svg');
    [
        ['class', 'rtoc-chevron'],
        ['width', '16'],
        ['height', '16'],
        ['fill', 'none'],
        ['viewBox', '0 0 24 24'],
        ['stroke', 'currentColor'],
        ['style', 'color:#9ca3af;transition:transform .2s;'],
    ].forEach(([k, v]) => chevron.setAttribute(k, v));
    const path = document.createElementNS(ns, 'path');
    [
        ['stroke-linecap', 'round'],
        ['stroke-linejoin', 'round'],
        ['stroke-width', '2'],
        ['d', 'M9 5l7 7-7 7'],
    ].forEach(([k, v]) => path.setAttribute(k, v));
    chevron.appendChild(path);
    const body = h(
        'div',
        {className: 'rtoc-group-card-body'},
        g.units.map((u) =>
            h(
                'div',
                {style: 'display:flex;align-items:center;gap:8px;padding:4px 0;border-bottom:1px solid #f3f4f6;'},
                h('input', {
                    type: 'checkbox',
                    className: 'rtoc-unit-cb-grp',
                    'data-unitkey': u.unitkey,
                    style: 'cursor:pointer;',
                }),
                tpBadge(u.unitcode),
                h('span', {style: 'font-family:monospace;font-weight:700;color:#1e3a5f;font-size:0.82rem;'}, u.unitcode),
                outcomeChip(u.outcomeidentifier),
                h('span', {style: 'font-size:0.82rem;color:#374151;flex:1;'}, u.unittitle),
                complianceBadge(u)
            )
        )
    );
    const head = h(
        'div',
        {className: 'rtoc-group-card-head'},
        h(
            'div',
            {style: 'flex:1;min-width:0;'},
            h(
                'div',
                {style: 'font-weight:600;font-size:0.9rem;color:#1e3a5f;'},
                codeBadge,
                code ? g.qualname || '' : g.categoryname || '',
                h(
                    'span',
                    {
                        style:
                            'font-size:11px;background:#d1fae5;color:#065f46;padding:1px' +
                            ' 8px;border-radius:999px;margin-left:6px;',
                    },
                    fmt(S.groupcompliant, {compliant: compliant, total: total})
                ),
                total - compliant > 0
                    ? h(
                          'span',
                          {
                              style:
                                  'font-size:11px;background:#fee2e2;color:#991b1b;padding:1px 8px;' +
                                  'border-radius:999px;margin-left:4px;',
                          },
                          fmt(S.groupblocked, total - compliant)
                      )
                    : null
            ),
            g.semesters && g.semesters.length
                ? h('div', {style: 'color:#9ca3af;font-size:0.72rem;margin-top:2px;'}, fmt(S.from, g.semesters.join(', ')))
                : null,
            h(
                'div',
                {style: 'margin-top:5px;background:#e5e7eb;border-radius:999px;height:4px;width:100%;overflow:hidden;'},
                h('div', {
                    style: 'height:4px;border-radius:999px;background:' + colour + ';width:' + pct + '%;transition:width .4s;',
                })
            )
        ),
        h(
            'div',
            {style: 'display:flex;align-items:center;gap:8px;flex-shrink:0;margin-left:12px;'},
            h(
                'button',
                {
                    type: 'button',
                    className: 'btn btn-sm btn-secondary rtoc-grp-select-btn',
                    'data-groupkey': g.groupkey || '',
                    title: S.selectalltitle,
                },
                S.selectall
            ),
            h(
                'button',
                {
                    type: 'button',
                    className: 'btn btn-sm btn-primary rtoc-grp-select-ok-btn',
                    'data-groupkey': g.groupkey || '',
                    title: S.selectcomptitle,
                },
                S.selectcomp
            ),
            chevron
        )
    );
    head.addEventListener('click', (e) => {
        if (e.target.closest('button')) {
            return;
        }
        body.classList.toggle('open');
        chevron.style.transform = body.classList.contains('open') ? 'rotate(90deg)' : '';
    });
    return h('div', {className: 'rtoc-group-card'}, head, body);
};

/**
 * Redraw the suggested qualification groups.
 */
const renderGroups = () => {
    const container = qs('#rtoc-groups-list');
    if (!allGroups.length) {
        fill(container, h('div', {style: 'color:#9ca3af;font-size:0.85rem;'}, S.nogroups));
        return;
    }
    fill(container, allGroups.map(groupCard));
};

/**
 * Tick the units of a group (all or only compliant ones) and fill Step 3.
 *
 * @param {string} groupkey Group key.
 * @param {boolean} compliantOnly Only compliant units.
 */
const selectGroup = (groupkey, compliantOnly) => {
    allUnits.forEach((u) => {
        if (String(u.qualgroupkey || 'cat:' + u.categoryid) !== String(groupkey) || (compliantOnly && !u.compliant)) {
            return;
        }
        [cbByKey('.rtoc-unit-cb', u.unitkey), cbByKey('.rtoc-unit-cb-grp', u.unitkey)].forEach((cb) => {
            if (cb) {
                cb.checked = true;
            }
        });
    });
    autoPopulateQualFromGroup(groupkey);
    updateSelectionSummary();
};

/**
 * A coloured banner block.
 *
 * @param {string} bg Background.
 * @param {string} border Border colour.
 * @param {string} colour Text colour.
 * @param {Array} title Title content.
 * @param {Array} text Body content.
 * @returns {HTMLElement}
 */
const banner = (bg, border, colour, title, text) =>
    h(
        'div',
        {style: 'background:' + bg + ';border:1px solid ' + border + ';border-radius:8px;padding:12px 14px;'},
        h('div', {style: 'font-weight:700;color:' + colour + ';font-size:0.92rem;'}, title),
        h('div', {style: 'color:' + colour + ';font-size:0.83rem;margin-top:3px;'}, text)
    );

/**
 * After the units load, recognise the qualification: one fills Step 3 and pre-selects its compliant units,
 * several ask the user to pick a group, none explains the SoA can still be issued by hand.
 */
const autoDetectQualification = () => {
    const box = qs('#rtoc-soa-autodetect');
    if (!box) {
        return;
    }
    if (!allUnits.length) {
        box.style.display = 'none';
        return;
    }
    const resolved = allGroups.filter((g) => g.source && g.source !== 'none');
    const unmapped = allUnits.filter((u) => !u.qualcode).length;
    const note = unmapped
        ? [' ', h('span', {style: 'color:#b45309;'}, fmt(unmapped !== 1 ? S.unmappednote : S.unmappednote_one, unmapped))]
        : null;
    box.style.display = 'block';
    if (resolved.length === 1) {
        const g = resolved[0];
        autoPopulateQualFromGroup(g.groupkey);
        let picked = 0;
        g.units.forEach((u) => {
            if (!u.compliant || u.already_on_soa) {
                return;
            }
            [cbByKey('.rtoc-unit-cb', u.unitkey), cbByKey('.rtoc-unit-cb-grp', u.unitkey)].forEach((cb) => {
                if (cb) {
                    cb.checked = true;
                }
            });
            picked++;
        });
        updateSelectionSummary();
        fill(
            box,
            banner(
                '#ecfdf5',
                '#6ee7b7',
                '#065f46',
                [S.detected, ' ', h('span', {style: 'font-family:monospace;'}, g.qualcode), ' ' + (g.qualname || '')],
                [fmtNodes(picked !== 1 ? S.autofilled : S.autofilled_one, h('strong', null, String(picked))), note]
            )
        );
    } else if (resolved.length > 1) {
        fill(
            box,
            banner('#eff6ff', '#bfdbfe', '#1d4ed8', [fmt(S.multidetected, resolved.length)], [S.multidetected_help, note])
        );
    } else {
        fill(box, banner('#fffbeb', '#fcd34d', '#92400e', [S.nomapping], [S.nomapping_help]));
    }
};

/**
 * Load the student's summary card.
 *
 * @param {string} userid User id.
 */
const loadStudentCard = async(userid) => {
    const card = qs('#rtoc-student-card');
    card.style.display = 'block';
    fill(card, h('div', {style: 'color:#6b7280;font-size:0.82rem;'}, S.loadingstudent));
    const r = await post({action: 'getstudent', userid: userid});
    if (!r.ok || r.data.error) {
        fill(card, h('div', {style: 'color:#dc2626;font-size:0.82rem;'}, S.studentnotfound));
        return;
    }
    const d = r.data;
    let usi = ['#059669', S.usiverified];
    if (d.usiexempt && !d.usiverified) {
        usi = ['#1d4ed8', S.usiexempt];
    } else if (!d.usi) {
        usi = ['#dc2626', S.usinotrecorded];
    } else if (!d.usiverified) {
        usi = ['#d97706', S.usinotverified];
    }
    fill(
        card,
        h('div', {style: 'font-weight:700;font-size:0.95rem;color:#1e3a5f;margin-bottom:6px;'}, d.fullname),
        h('div', {style: 'color:#6b7280;font-size:0.8rem;margin-bottom:2px;'}, d.email),
        h(
            'div',
            {style: 'display:grid;grid-template-columns:1fr 1fr;gap:4px 12px;margin-top:8px;font-size:0.82rem;'},
            h(
                'div',
                null,
                S.status + ' ',
                d.active
                    ? h('span', {style: 'color:#059669;'}, S.active)
                    : h('span', {style: 'color:#dc2626;'}, S.suspended)
            ),
            h('div', null, S.usi + ' ', h('span', {style: 'color:' + usi[0] + ';font-weight:600;'}, usi[1])),
            h('div', {style: 'color:#374151;'}, S.completedunits + ' ', h('strong', null, String(d.completedunits))),
            h('div', {style: 'color:#374151;'}, S.existingsoas + ' ', h('strong', null, String(d.existingsoas)))
        )
    );
};

/**
 * Load the student's eligible units.
 *
 * @param {string} userid User id.
 */
const loadUnits = async(userid) => {
    qs('#rtoc-soa-units-placeholder').style.display = 'none';
    qs('#rtoc-unit-heading').textContent = S.loadingunits;
    qs('#rtoc-soa-units-panel').style.display = 'block';
    fill(qs('#rtoc-unit-tbody'), messageRow(S.loading, '#9ca3af'));
    const r = await post({action: 'getunits', userid: userid});
    if (!r.ok) {
        fill(qs('#rtoc-unit-tbody'), messageRow(r.error, '#dc2626'));
        return;
    }
    allUnits = r.units || [];
    allGroups = r.groups || [];
    qs('#rtoc-soa-options-card').style.display = 'block';
    qs('#rtoc-soa-generate-card').style.display = 'block';
    populateGroupFilter();
    renderTable();
    renderGroups();
    updateSelectionSummary();
    autoDetectQualification();
};

/**
 * Load everything for a newly picked student.
 *
 * @param {string} userid User id.
 */
const onStudentChange = (userid) => {
    if (!userid) {
        return;
    }
    loadStudentCard(userid).catch(Notification.exception);
    loadUnits(userid).catch(Notification.exception);
};

/**
 * Text with the search term highlighted.
 *
 * @param {string} text Text.
 * @param {string} q Lower-case search term.
 * @returns {Array} Nodes.
 */
const highlight = (text, q) => {
    const s = String(text || '');
    if (!q) {
        return [s];
    }
    const out = [];
    const lower = s.toLowerCase();
    let pos = 0;
    let at = lower.indexOf(q);
    while (at !== -1) {
        out.push(s.slice(pos, at));
        out.push(
            h(
                'mark',
                {style: 'background:#fef9c3;padding:0;border-radius:2px;font-style:normal;'},
                s.slice(at, at + q.length)
            )
        );
        pos = at + q.length;
        at = lower.indexOf(q, pos);
    }
    out.push(s.slice(pos));
    return out;
};

/**
 * Read the student options from the hidden native select.
 *
 * @param {HTMLSelectElement} select Native select.
 * @returns {Object[]}
 */
const readStudents = (select) =>
    Array.from(select.options)
        .filter((o) => o.value !== '')
        .map((o) => {
            const label = o.text;
            const emailMatch = label.match(/\(([^)]+)\)$/);
            const name = emailMatch ? label.slice(0, label.lastIndexOf('(')).trim() : label;
            const comma = name.indexOf(',');
            return {
                val: o.value,
                label: label,
                surname: comma > -1 ? name.slice(0, comma).trim() : name,
                firstname: comma > -1 ? name.slice(comma + 1).trim() : '',
                username: o.getAttribute('data-username') || '',
                email: o.getAttribute('data-email') || '',
                quals: (o.getAttribute('data-quals') || '').toUpperCase(),
                catpath: o.getAttribute('data-catpath') || '',
                courses: o.getAttribute('data-courses') || '',
            };
        });

/**
 * Hide sub-category and course filter options outside the chosen parent / sub-category.
 *
 * @param {Object} f Filter selects (parent, sub, course).
 * @param {boolean} reset Clear a choice that became hidden.
 */
const cascadeApply = (f, reset) => {
    if (f.sub) {
        const pv = f.parent ? String(f.parent.value || '') : '';
        Array.prototype.forEach.call(f.sub.options, (o) => {
            o.hidden = !!o.value && pv !== '' && String(o.getAttribute('data-parent') || '') !== pv;
        });
        if (reset && f.sub.options[f.sub.selectedIndex] && f.sub.options[f.sub.selectedIndex].hidden) {
            f.sub.value = '';
        }
    }
    if (f.course) {
        const sv = f.sub ? String(f.sub.value || '') : '';
        Array.prototype.forEach.call(f.course.options, (o) => {
            o.hidden = !!o.value && sv !== '' && ((o.getAttribute('data-catpath') || '') + '/').indexOf('/' + sv + '/') === -1;
        });
        if (reset && f.course.options[f.course.selectedIndex] && f.course.options[f.course.selectedIndex].hidden) {
            f.course.value = '';
        }
    }
};

/**
 * Whether a student passes the qualification, category and course filters.
 *
 * @param {Object} o Student option.
 * @param {Object} f Filter selects.
 * @returns {boolean}
 */
const matchesFilters = (o, f) => {
    if (f.qual && f.qual.value && (' ' + o.quals + ' ').indexOf(' ' + f.qual.value.toUpperCase() + ' ') === -1) {
        return false;
    }
    let cat = '';
    if (f.sub && f.sub.value) {
        cat = String(f.sub.value);
    } else if (f.parent && f.parent.value) {
        cat = String(f.parent.value);
    }
    if (cat && (' ' + o.catpath.replace(/\//g, ' / ') + ' ').indexOf(' ' + cat + ' ') === -1) {
        return false;
    }
    return !(f.course && f.course.value && (' ' + o.courses + ' ').indexOf(' ' + String(f.course.value) + ' ') === -1);
};

/**
 * Fill Step 3 from the chosen parent category (they are named after the qualification they deliver).
 *
 * @param {HTMLSelectElement|null} parent Parent category filter.
 */
const autofillFromParent = (parent) => {
    const opt = parent ? parent.options[parent.selectedIndex] : null;
    if (!opt || !opt.value) {
        return;
    }
    const dt = qs('#rtoc-soa-doctype');
    if (dt && dt.value !== 'qualification') {
        dt.value = 'qualification';
        applyDocType('qualification');
    }
    [
        ['#rtoc-soa-qualcode', 'data-qualcode'],
        ['#rtoc-soa-qualname', 'data-qualname'],
    ].forEach(([sel, attr]) => {
        const el = qs(sel);
        const value = opt.getAttribute(attr) || '';
        if (el && value) {
            el.value = value;
            flashField(el);
        }
    });
};

/**
 * Hide the panels that belong to a picked student.
 */
const resetPanels = () => {
    const card = qs('#rtoc-student-card');
    if (card) {
        card.style.display = 'none';
        fill(card);
    }
    const placeholder = qs('#rtoc-soa-units-placeholder');
    if (placeholder) {
        placeholder.style.display = '';
    }
    ['#rtoc-soa-units-panel', '#rtoc-soa-options-card', '#rtoc-soa-generate-card'].forEach((sel) => {
        const el = qs(sel);
        if (el) {
            el.style.display = 'none';
        }
    });
};

/**
 * Build the student typeahead over the hidden native select.
 */
const buildPicker = () => {
    const wrap = qs('#rtoc-picker-wrap');
    const select = qs('#rtoc-soa-userid');
    if (!wrap || !select) {
        return;
    }
    const input = h('input', {
        type: 'text',
        placeholder: S.pickerplaceholder,
        autocomplete: 'off',
        style:
            'width:100%;padding:7px 32px 7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.9rem;' +
            'box-sizing:border-box;background:#fff;',
    });
    const clear = h(
        'button',
        {
            type: 'button',
            title: S.cleartitle,
            style:
                'position:absolute;right:8px;' +
                'top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:#9ca3af;font-size:1.2rem;' +
                'line-height:1;display:none;padding:2px 4px;',
        },
        '\u00d7'
    );
    const dropdown = h('div', {
        style:
            'position:absolute;z-index:9999;background:#fff;border:1px solid #d1d5db;border-radius:6px;' +
            'box-shadow:0 6px 20px rgba(0,0,0,0.12);max-height:300px;overflow-y:auto;width:100%;display:none;left:0;' +
            'top:calc(100% + 3px);',
    });
    wrap.appendChild(h('div', {style: 'position:relative;'}, input, clear));
    wrap.appendChild(dropdown);
    const students = readStudents(select);
    const f = {
        qual: qs('#rtoc-soa-filter-qual'),
        parent: qs('#rtoc-soa-filter-parent'),
        sub: qs('#rtoc-soa-filter-sub'),
        course: qs('#rtoc-soa-filter-course'),
    };
    let visible = [];
    let active = -1;

    const setActive = (idx) => {
        active = idx;
        Array.from(dropdown.querySelectorAll('[data-idx]')).forEach((el, i) => {
            el.style.background = i === idx ? '#eff6ff' : '';
        });
    };
    const choose = (o) => {
        input.value =
            o.surname +
            ', ' +
            o.firstname +
            (o.username ? '  \u2014  ' + o.username : '') +
            (o.email ? '  \u2014  ' + o.email : '');
        input.readOnly = true;
        input.style.background = '#f0f9ff';
        input.style.borderColor = '#93c5fd';
        clear.style.display = 'block';
        dropdown.style.display = 'none';
        selectedUserId = o.val;
        select.value = o.val;
        onStudentChange(o.val);
    };
    const render = (q) => {
        const n = visible.length;
        let header = S.nostudents;
        if (n > 0) {
            const count = n + (n === 80 ? '+' : '');
            if (q) {
                header = fmt(n !== 1 ? S.studentsmatching : S.studentsmatching_one, {n: count, q: q});
            } else {
                header = fmt(n !== 1 ? S.students : S.students_one, count);
            }
        }
        fill(
            dropdown,
            h(
                'div',
                {
                    style:
                        'padding:5px 12px;font-size:0.73rem;color:#6b7280;background:#f9fafb;border-bottom:1px solid' +
                        ' #f0f0f0;border-radius:6px 6px 0 0;letter-spacing:0.02em;',
                },
                header
            ),
            visible.map((o, idx) => {
                const item = h(
                    'div',
                    {style: 'padding:9px 12px;cursor:pointer;border-bottom:1px solid #f3f4f6;', 'data-idx': idx},
                    h(
                        'div',
                        {style: 'font-size:0.88rem;line-height:1.3;'},
                        h('strong', {style: 'color:#111827;'}, highlight(o.surname, q)),
                        o.firstname ? h('span', {style: 'color:#4b5563;'}, ', ', highlight(o.firstname, q)) : null
                    ),
                    h(
                        'div',
                        {style: 'font-size:0.76rem;color:#9ca3af;margin-top:2px;'},
                        o.username ? highlight(o.username, q) : null,
                        o.username && o.email ? ' · ' : '',
                        highlight(o.email, q)
                    ),
                    o.quals
                        ? h(
                              'div',
                              {style: 'margin-top:3px;'},
                              o.quals
                                  .split(' ')
                                  .filter(Boolean)
                                  .slice(0, 4)
                                  .map((c) =>
                                      h(
                                          'span',
                                          {
                                              style:
                                                  'display:inline-block;background:#eef2ff;color:#3730a3;border:1px' +
                                                  ' solid #e0e7ff;border-radius:4px;' +
                                                  'padding:0 5px;font-size:0.68rem;margin:1px 2px 1px 0;',
                                          },
                                          c
                                      )
                                  )
                          )
                        : null
                );
                item.addEventListener('mouseenter', () => setActive(idx));
                item.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    choose(o);
                });
                return item;
            })
        );
    };
    const show = (text) => {
        const q = text.toLowerCase().trim();
        visible = students.filter((o) => matchesFilters(o, f) && (!q || o.label.toLowerCase().indexOf(q) > -1)).slice(0, 80);
        active = -1;
        render(q);
        dropdown.style.display = 'block';
    };
    const onFilterChange = () => {
        if (!input.readOnly) {
            show(input.value);
        }
    };
    if (f.qual) {
        f.qual.addEventListener('change', onFilterChange);
    }
    if (f.parent) {
        f.parent.addEventListener('change', () => {
            cascadeApply(f, true);
            autofillFromParent(f.parent);
            onFilterChange();
        });
    }
    if (f.sub) {
        f.sub.addEventListener('change', () => {
            cascadeApply(f, true);
            onFilterChange();
        });
    }
    if (f.course) {
        f.course.addEventListener('change', onFilterChange);
    }
    cascadeApply(f, false);
    input.addEventListener('focus', onFilterChange);
    input.addEventListener('input', () => show(input.value));
    input.addEventListener('blur', () => {
        setTimeout(() => {
            dropdown.style.display = 'none';
        }, 200);
    });
    input.addEventListener('keydown', (e) => {
        if (dropdown.style.display === 'none' && !input.readOnly) {
            show(input.value);
            return;
        }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            setActive(e.key === 'ArrowDown' ? Math.min(active + 1, visible.length - 1) : Math.max(active - 1, 0));
            const el = dropdown.querySelector('[data-idx="' + active + '"]');
            if (el) {
                el.scrollIntoView({block: 'nearest'});
            }
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (active >= 0 && visible[active]) {
                choose(visible[active]);
            }
        } else if (e.key === 'Escape') {
            dropdown.style.display = 'none';
        }
    });
    clear.addEventListener('mousedown', (e) => {
        e.preventDefault();
        input.value = '';
        input.readOnly = false;
        input.style.background = '#fff';
        input.style.borderColor = '#d1d5db';
        clear.style.display = 'none';
        dropdown.style.display = 'none';
        selectedUserId = '';
        select.value = '';
        resetPanels();
        input.focus();
    });
};

/**
 * Show the result of a generate request.
 *
 * @param {Object} r Result.
 * @param {string} userid User id.
 */
const showResult = (r, userid) => {
    const result = qs('#rtoc-soa-result');
    result.style.display = 'block';
    if (r.ok) {
        fill(
            result,
            h(
                'div',
                {style: 'background:#d1fae5;border:1px solid #6ee7b7;border-radius:6px;padding:14px;color:#065f46;'},
                h('strong', null, S.issued),
                h('br'),
                S.certnumber + ' ',
                h('strong', null, r.certnumber),
                h('br'),
                fmt(r.unitcount !== 1 ? S.unitslisted : S.unitslisted_one, r.unitcount),
                h('br'),
                h('br'),
                h(
                    'a',
                    {
                        href: r.downloadurl,
                        className: 'btn btn-sm btn-primary',
                        target: '_blank',
                        title: S.downloadtitle,
                    },
                    S.download
                ),
                ' \u00a0',
                h(
                    'a',
                    {
                        href: r.viewurl,
                        className: 'btn btn-sm btn-secondary',
                        title: S.viewalltitle,
                    },
                    S.viewall
                )
            )
        );
        qsa('.rtoc-unit-cb').forEach((cb) => {
            cb.checked = false;
        });
        updateSelectionSummary();
        loadUnits(userid).catch(Notification.exception);
        return;
    }
    fill(
        result,
        h(
            'div',
            {style: 'background:#fee2e2;border:1px solid #fca5a5;border-radius:6px;padding:14px;color:#991b1b;'},
            h('strong', null, S.couldnot),
            h('br'),
            r.error || '',
            r.detail && r.detail.length
                ? h(
                      'ul',
                      {style: 'margin:6px 0 0;padding-left:16px;'},
                      r.detail.map((d) => h('li', null, d))
                  )
                : null,
            r.buyUrl
                ? [
                      h('br'),
                      h('br'),
                      h(
                          'a',
                          {
                              href: r.buyUrl,
                              target: '_blank',
                              className: 'btn btn-sm btn-primary',
                              title: S.creditstitle,
                          },
                          S.credits
                      ),
                  ]
                : null
        )
    );
    updateSelectionSummary();
};

/**
 * Send the generate request for the ticked units.
 */
const generate = async() => {
    const userid = selectedUserId || qs('#rtoc-soa-userid').value;
    if (!userid) {
        await tell(S.selectstudent);
        return;
    }
    const selected = selectedUnits();
    if (!selected.length) {
        await tell(S.selectunit);
        return;
    }
    const doctype = qs('#rtoc-soa-doctype').value;
    const standalone = doctype === 'standalone';
    const overlay = qs('#rtoc-soa-loading');
    const button = qs('#rtoc-soa-generate-btn');
    overlay.classList.add('active');
    button.disabled = true;
    const r = await post({
        action: 'generatesoa',
        userid: userid,
        unitkeys: JSON.stringify(selected.map((u) => u.unitkey)),
        courseids: JSON.stringify(selected.map((u) => u.courseid)),
        audience: 'default',
        doctype: doctype,
        qualcode: standalone ? '' : qs('#rtoc-soa-qualcode').value.trim(),
        qualname: standalone ? '' : qs('#rtoc-soa-qualname').value.trim(),
        notes: qs('#rtoc-soa-notes').value.trim(),
        bypass: qs('#rtoc-soa-bypass').checked ? 1 : 0,
    });
    overlay.classList.remove('active');
    button.disabled = false;
    showResult(r, userid);
};

/**
 * Wire the table, filters, selection buttons and Step 3 controls.
 */
const wireControls = () => {
    document.addEventListener('change', (e) => {
        const t = e.target;
        if (t && t.classList && t.classList.contains('rtoc-unit-cb-grp')) {
            const row = cbByKey('.rtoc-unit-cb', t.dataset.unitkey);
            if (row) {
                row.checked = t.checked;
            }
            updateSelectionSummary();
        }
    });
    document.addEventListener('click', (e) => {
        const t = e.target instanceof Element ? e.target.closest('.rtoc-grp-select-btn, .rtoc-grp-select-ok-btn') : null;
        if (t) {
            e.preventDefault();
            selectGroup(t.dataset.groupkey || '', t.classList.contains('rtoc-grp-select-ok-btn'));
        }
    });
    qs('#rtoc-unit-table').addEventListener('click', (e) => {
        const th = e.target.closest('th[data-sort]');
        if (!th) {
            return;
        }
        if (sortCol === th.dataset.sort) {
            sortDir = -sortDir;
        } else {
            sortCol = th.dataset.sort;
            sortDir = 1;
        }
        renderTable();
    });
    FILTER_IDS.concat(['#rtoc-unit-hide-issued']).forEach((sel) => {
        const el = qs(sel);
        if (el) {
            el.addEventListener('input', renderTable);
            el.addEventListener('change', renderTable);
        }
    });
    const clearFilters = qs('#rtoc-unit-clear-filters');
    if (clearFilters) {
        clearFilters.addEventListener('click', () => {
            FILTER_IDS.forEach((sel) => {
                const el = qs(sel);
                if (el) {
                    el.value = '';
                }
            });
            qs('#rtoc-unit-hide-issued').checked = false;
            renderTable();
        });
    }
    const doctype = qs('#rtoc-soa-doctype');
    if (doctype) {
        doctype.addEventListener('change', () => applyDocType(doctype.value));
    }
    qs('#rtoc-select-all').addEventListener('change', (e) => {
        qsa('.rtoc-unit-cb').forEach((cb) => {
            cb.checked = e.target.checked;
        });
        updateSelectionSummary();
    });
    qs('#rtoc-select-compliant').addEventListener('click', () => {
        qsa('.rtoc-unit-cb').forEach((cb) => {
            const tr = cb.closest('tr');
            cb.checked = !!tr && tr.dataset.haserr === '0';
        });
        updateSelectionSummary();
    });
    qs('#rtoc-deselect-all').addEventListener('click', () => {
        qsa('.rtoc-unit-cb').forEach((cb) => {
            cb.checked = false;
        });
        updateSelectionSummary();
    });
    qs('#rtoc-soa-bypass').addEventListener('change', updateSelectionSummary);
    qs('#rtoc-soa-generate-btn').addEventListener('click', () => {
        generate().catch(Notification.exception);
    });
};

/**
 * Initialise.
 */
export const init = () => {
    ready(() => {
        if (!qs('#rtoc-soa-userid') || !qs('#rtoc-unit-table')) {
            return;
        }
        loadStrings('js_soa_issue_', STRINGS)
            .then((strings) => {
                S = strings;
                buildPicker();
                wireControls();
                return S;
            })
            .catch(Notification.exception);
    });
};
