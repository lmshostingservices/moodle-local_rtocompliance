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
 * Small behaviours for single admin pages (suitability, declarations, certificate templates, USI settings).
 *
 * @module     local_rtocompliance/pages
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ready} from 'local_rtocompliance/actions';
import {h, fill} from 'local_rtocompliance/dom';

/**
 * Suitability bulk send: show how many students the chosen TAS would email.
 * The counts per TAS are read from the data-gaps JSON attribute of #gap-count.
 *
 * @param {string} message Message with {n} for the count.
 */
export const suitabilityGaps = (message) => {
    ready(() => {
        const sel = document.getElementById('tasid');
        const cnt = document.getElementById('gap-count');
        if (!sel || !cnt) {
            return;
        }
        let gaps = {};
        try {
            gaps = JSON.parse(cnt.dataset.gaps || '{}');
        } catch (e) {
            gaps = {};
        }
        const update = () => {
            cnt.textContent = message.replace('{n}', String(gaps[sel.value] || 0));
        };
        sel.addEventListener('change', update);
        update();
    });
};

/**
 * Legacy suitability form: show the evidence box of a question once it is answered "Yes".
 */
export const legacyEvidence = () => {
    ready(() => {
        document.addEventListener('change', (e) => {
            const radio = e.target instanceof Element ? e.target.closest('.rtoc-suit-question input[type=radio]') : null;
            if (radio) {
                radio.closest('.rtoc-suit-question').setAttribute('data-show-evidence', radio.value === '1' ? '1' : '0');
            }
        });
    });
};

/**
 * Student declaration send: count ticked students and enable the send button.
 */
export const declarationCount = () => {
    ready(() => {
        const sendBtn = document.getElementById('decl-send-btn');
        const countSpan = document.getElementById('decl-count');
        const selectAll = document.getElementById('selectall-decl');
        const update = () => {
            const checked = document.querySelectorAll('.decl-student-cb:checked').length;
            if (countSpan) {
                countSpan.textContent = String(checked);
            }
            if (sendBtn) {
                sendBtn.disabled = checked === 0;
            }
        };
        document.addEventListener('change', (e) => {
            const t = e.target instanceof Element ? e.target : null;
            if (!t) {
                return;
            }
            if (t.matches('.decl-student-cb')) {
                if (selectAll && !t.checked) {
                    selectAll.indeterminate = true;
                }
                update();
            } else if (selectAll && t === selectAll) {
                document.querySelectorAll('.decl-student-cb:not([disabled])').forEach((cb) => {
                    cb.checked = selectAll.checked;
                });
                update();
            }
        });
        update();
    });
};

/**
 * Certificate templates: preview tabs that render a sample PDF in an iframe.
 *
 * @param {string} previewBase URL of cert_test.php.
 * @param {string} renderingText Text shown while rendering, with {type} for the certificate type.
 * @param {string} openText Label of the "open full size" link.
 * @param {string} sampleName Sample student name printed on the preview.
 */
export const certPreview = (previewBase, renderingText, openText, sampleName) => {
    ready(() => {
        const tabs = Array.from(document.querySelectorAll('[data-certtype]'));
        const iframe = document.getElementById('rtocPreviewIframe');
        const placeholder = document.getElementById('rtocPreviewPlaceholder');
        const actions = document.getElementById('rtocPreviewActions');
        if (!tabs.length || !iframe || !placeholder || !actions) {
            return;
        }
        let currentType = null;
        const load = (tab) => {
            const certtype = tab.dataset.certtype;
            if (currentType === certtype) {
                return;
            }
            currentType = certtype;
            const url =
                previewBase +
                '?generate=1&certtype=' +
                encodeURIComponent(certtype) +
                '&sesskey=' +
                encodeURIComponent(tab.dataset.sesskey) +
                '&orientation=' +
                encodeURIComponent(tab.dataset.orient) +
                '&studentname=' +
                encodeURIComponent(sampleName);
            placeholder.style.display = 'flex';
            const p = placeholder.querySelector('p');
            if (p) {
                p.textContent = renderingText.replace('{type}', certtype);
            }
            iframe.style.display = 'none';
            actions.style.display = 'none';
            iframe.onload = () => {
                placeholder.style.display = 'none';
                iframe.style.display = 'block';
                actions.style.display = 'block';
                fill(actions, h('a', {href: url, target: '_blank', className: 'btn btn-sm btn-outline-primary'}, openText));
            };
            // Hide the browser PDF viewer panels and fit to width so the certificate shows cleanly.
            iframe.src = url + '#toolbar=0&navpanes=0&scrollbar=0&statusbar=0&pagemode=none&view=FitH';
        };
        tabs.forEach((tab) => {
            tab.addEventListener('click', () => {
                tabs.forEach((t) => t.classList.remove('active'));
                tab.classList.add('active');
                load(tab);
            });
        });
        load(tabs[0]);
    });
};

/**
 * Certificate template create form: show the default orientation of the chosen type in the first option.
 *
 * @param {string} landscape Text for the landscape default.
 * @param {string} portrait Text for the portrait default.
 */
export const certOrientation = (landscape, portrait) => {
    ready(() => {
        const defaults = {testamur: 'L', statement: 'P', record: 'P', completion: 'L'};
        const typeSelect = document.getElementById('rtocCreateCerttype');
        const orientSelect = document.getElementById('rtocCreateOrientation');
        if (!typeSelect || !orientSelect) {
            return;
        }
        const update = () => {
            const option = Array.from(orientSelect.options).find((o) => o.value === '');
            if (option) {
                option.textContent = (defaults[typeSelect.value] || 'L') === 'L' ? landscape : portrait;
            }
        };
        typeSelect.addEventListener('change', update);
        update();
    });
};

/**
 * Read the options of a select with their category paths.
 *
 * @param {HTMLSelectElement} sel Select.
 * @returns {Object[]}
 */
const snapshot = (sel) =>
    Array.from(sel.options).map((o) => ({
        value: o.value,
        text: o.text,
        path: '/' + String(o.getAttribute('data-catpath') || '').replace(/^\/+|\/+$/g, '') + '/',
        compatible: String(o.getAttribute('data-compatible') || '1'),
    }));

/**
 * Whether a category path contains a category id ("0" or empty means any).
 *
 * @param {string} path Path.
 * @param {string} id Category id.
 * @returns {boolean}
 */
const contains = (path, id) => id === '0' || id === '' || path.indexOf('/' + id + '/') !== -1;

/**
 * Refill a select with the given items.
 *
 * @param {HTMLSelectElement} sel Select.
 * @param {Object[]} items Items, the first being the "all" option.
 * @param {boolean} keep Keep the current choice.
 * @param {string} emptyText First option text when nothing fits.
 * @param {string} allText First option text otherwise.
 * @returns {number} Options shown besides the first.
 */
const refill = (sel, items, keep, emptyText, allText) => {
    const want = keep ? String(sel.value || '0') : '0';
    const first = h('option', {value: '0'});
    // Keep a selected incompatible option on first render so a bookmarked URL is explained instead of broadened.
    const shown = items
        .slice(1)
        .filter((it) => it.compatible !== '0' || it.value === want)
        .map((it) => h('option', {value: it.value}, it.text));
    fill(sel, first, shown);
    first.textContent = shown.length ? allText : emptyText;
    sel.disabled = shown.length === 0;
    sel.value = want;
    if (!sel.value) {
        sel.value = '0';
    }
    return shown.length;
};

/**
 * USI settings filters: limit sub-categories and courses to the chosen category.
 *
 * @param {Object} text Texts: nosubs, allsubs, nocourses, allcourses, hint ({courses} and {where}),
 *     course, courses, insubs ({n}), insub, incategory.
 */
export const usiCascade = (text) => {
    ready(() => {
        const cat = document.getElementById('usicat');
        const sub = document.getElementById('usisubcat');
        const course = document.getElementById('usicourse');
        const hint = document.getElementById('rtoc-usi-coursehint');
        if (!cat || !sub || !course) {
            return;
        }
        const allSubs = snapshot(sub);
        const allCourses = snapshot(course);
        const apply = (keep) => {
            const cid = String(cat.value || '0');
            const nsubs = refill(
                sub,
                [allSubs[0]].concat(allSubs.slice(1).filter((o) => contains(o.path, cid))),
                keep,
                text.nosubs,
                text.allsubs
            );
            const sid = String(sub.value || '0');
            const scope = sid !== '0' && sid !== '' ? sid : cid;
            const ncourses = refill(
                course,
                [allCourses[0]].concat(allCourses.slice(1).filter((o) => contains(o.path, scope))),
                keep,
                text.nocourses,
                text.allcourses
            );
            if (!hint) {
                return;
            }
            if (cid === '0' || cid === '') {
                hint.textContent = '';
                return;
            }
            let where = text.incategory;
            if (nsubs) {
                where = nsubs === 1 ? text.insub : text.insubs.replace('{n}', String(nsubs));
            }
            hint.textContent = ncourses + ' ' + (ncourses === 1 ? text.course : text.courses) + ' ' + where;
        };
        cat.addEventListener('change', () => {
            sub.value = '0';
            apply(false);
        });
        sub.addEventListener('change', () => apply(false));
        apply(true);
    });
};
