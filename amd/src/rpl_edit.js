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
 * RPL edit page: credit transfer section toggle and the evidence-to-criteria matrix editor.
 *
 * @module     local_rtocompliance/rpl_edit
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Initialise.
 */
export const init = () => {
    var typeSelect = document.getElementById('rpltype');
    var creditSection = document.getElementById('credit-transfer-section');
    /** Show the credit transfer section only for a credit transfer. */
    function toggleCreditSection() {
        if (!typeSelect || !creditSection) {
            return;
        }
        creditSection.style.display = typeSelect.value === 'credit_transfer' ? '' : 'none';
    }
    if (typeSelect) {
        typeSelect.addEventListener('change', toggleCreditSection);
        toggleCreditSection();
    }

    // RPL-P1 (v5.9.424): evidence-to-criteria matrix editor. Renders seeded rows,
    // supports add/remove, and serialises to the hidden evidencematrix field.
    var mTable = document.getElementById('rpl-matrix-table');
    var mBody = document.getElementById('rpl-matrix-body');
    var mAdd = document.getElementById('rpl-matrix-add');
    var mHidden = document.getElementById('evidencematrix');
    if (!mTable || !mBody || !mHidden) {
        return;
    }
    /**
     * Parse.
     *
     * @param {*} text text
     */
    var parse = function(text) {
        try {
            return JSON.parse(text || '[]') || [];
        } catch (e) {
            return [];
        }
    };
    var judgeOpts = parse(mTable.dataset.judgeOptions);
    /** Write the matrix rows into the hidden field as JSON. */
    function serialise() {
        var rows = [];
        mBody.querySelectorAll('tr').forEach(function(tr) {
            var c = tr.querySelector('.m-crit').value.trim();
            var e = tr.querySelector('.m-evid').value.trim();
            var j = tr.querySelector('.m-judge').value;
            if (c === '' && e === '' && j === '') {
                return;
            }
            rows.push({criterion: c, evidence: e, judgement: j});
        });
        mHidden.value = rows.length ? JSON.stringify(rows) : '';
    }
    /**
     * Add one matrix row.
     *
     * @param {Object} data Row values.
     */
    function addRow(data) {
        data = data || {};
        var tr = document.createElement('tr');
        var td1 = document.createElement('td');
        var i1 = document.createElement('input');
        i1.type = 'text';
        i1.className = 'form-control form-control-sm m-crit';
        i1.placeholder = mTable.dataset.phCriterion;
        i1.value = data.criterion || '';
        td1.appendChild(i1);
        var td2 = document.createElement('td');
        var i2 = document.createElement('input');
        i2.type = 'text';
        i2.className = 'form-control form-control-sm m-evid';
        i2.placeholder = mTable.dataset.phEvidence;
        i2.value = data.evidence || '';
        td2.appendChild(i2);
        var td3 = document.createElement('td');
        var sel = document.createElement('select');
        sel.className = 'form-control form-control-sm m-judge';
        judgeOpts.forEach(function(o) {
            var op = document.createElement('option');
            op.value = o[0];
            op.textContent = o[1];
            if ((data.judgement || '') === o[0]) {
                op.selected = true;
            }
            sel.appendChild(op);
        });
        td3.appendChild(sel);
        var td4 = document.createElement('td');
        var rm = document.createElement('button');
        rm.type = 'button';
        rm.className = 'btn btn-sm btn-link text-danger';
        rm.textContent = mTable.dataset.remove;
        rm.addEventListener('click', function() {
            tr.remove();
            serialise();
        });
        td4.appendChild(rm);
        tr.appendChild(td1);
        tr.appendChild(td2);
        tr.appendChild(td3);
        tr.appendChild(td4);
        [i1, i2, sel].forEach(function(el) {
            el.addEventListener('input', serialise);
            el.addEventListener('change', serialise);
        });
        mBody.appendChild(tr);
    }
    var seed = parse(mTable.dataset.seed);
    if (seed.length) {
        seed.forEach(function(r) {
            addRow(r);
        });
    } else {
        addRow({});
    }
    if (mAdd) {
        mAdd.addEventListener('click', function() {
            addRow({});
        });
    }
    var mForm = mHidden.closest('form');
    if (mForm) {
        mForm.addEventListener('submit', serialise);
    }
    serialise();
};
