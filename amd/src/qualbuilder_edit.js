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
 * Qualification Builder edit page  -  AMD module.
 *
 * Called via $PAGE->requires->js_call_amd() with no inline arguments.
 * All initialisation data is read from a <script type="application/json"
 * id="qb-init-data"> DOM element written by qualbuilder_edit.php.
 *
 * Using a DOM element avoids embedding large JSON payloads directly inside
 * a RequireJS require() call, which caused "Uncaught SyntaxError: Invalid or
 * unexpected token" inside first.js and the "No define call for core/first"
 * cascade that hid Moodle's site-admin navigation on this page.
 *
 * @module     local_rtocompliance/qualbuilder_edit
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
/* The long render functions keep their original structure. */
/* eslint-disable complexity, max-len, no-nested-ternary, max-depth */
define('local_rtocompliance/qualbuilder_edit', ['jquery', 'core/ajax', 'core/notification', 'core/str'],
function($, ajax, notification, Str) {
    'use strict';

    /**
     * Initialise the qualification builder.
     *
     * Reads the INIT payload from the <script type="application/json" id="qb-init-data">
     * element embedded by qualbuilder_edit.php rather than accepting it as an argument.
     * This prevents RequireJS SyntaxErrors from large or complex inline JSON payloads.
     */
    function init() {
        var dataEl = document.getElementById('qb-init-data');
        var INIT = {};
        if (dataEl) {
            try {
                INIT = JSON.parse(dataEl.textContent || dataEl.innerText || '{}');
            } catch (e) {
                // If the payload is malformed (e.g. corrupted DB data), fail gracefully.
                // Without this catch, the SyntaxError would propagate up through RequireJS,
                // trigger "No define call for core/first", and kill Moodle site-admin navigation.
                window.console.error('local_rtocompliance/qualbuilder_edit: QB INIT JSON parse failed - ' +
                    'check qb-init-data DOM element for encoding issues.', e);
                INIT = {};
            }
        }

    // ===== STRINGS AND DOM HELPERS =====
    // Every visible string comes from the language pack (core/str), loaded once before setup().
    // Every piece of markup is built as DOM nodes with text nodes, so nothing is parsed as HTML.
        var STRKEYS = [
            'qbe_add',
            'qbe_addimported',
            'qbe_addvariant',
            'qbe_allrequired',
            'qbe_alsomatch',
            'qbe_aqflevel',
            'qbe_assigngroup',
            'qbe_badgecore',
            'qbe_badgeelective',
            'qbe_badgegroup',
            'qbe_badgeimported',
            'qbe_bannerunits',
            'qbe_bestmatch',
            'qbe_cancel',
            'qbe_changescommitted',
            'qbe_clicktoaccept',
            'qbe_core',
            'qbe_corelabel',
            'qbe_corenotadded',
            'qbe_corepoints',
            'qbe_corerequired',
            'qbe_coreunits',
            'qbe_creditpointsrequired',
            'qbe_dismiss',
            'qbe_editunit',
            'qbe_electivelabel',
            'qbe_electivepoints',
            'qbe_electiveunits',
            'qbe_erralreadyin',
            'qbe_errcorelow',
            'qbe_errcorepoints',
            'qbe_errelectivelow',
            'qbe_errelectivepoints',
            'qbe_errentercode',
            'qbe_errgroupmax',
            'qbe_errgroupmin',
            'qbe_error',
            'qbe_errprereq',
            'qbe_errqualcode',
            'qbe_errqualname',
            'qbe_errsave',
            'qbe_errsavefailed',
            'qbe_errtgafetch',
            'qbe_errtganotfound',
            'qbe_errtgaunknown',
            'qbe_errtotalpoints',
            'qbe_errunitcode',
            'qbe_errunitname',
            'qbe_errunknown',
            'qbe_generalelectives',
            'qbe_grouplabel',
            'qbe_groupnotice',
            'qbe_groupnoticeend',
            'qbe_groupshort',
            'qbe_groupsprefix',
            'qbe_hours',
            'qbe_hoursshort',
            'qbe_hourstotal',
            'qbe_importedunits',
            'qbe_importedunitsnote',
            'qbe_linkcourse',
            'qbe_linked',
            'qbe_linkedofrequired',
            'qbe_loading',
            'qbe_loadingcourses',
            'qbe_loadingsemester',
            'qbe_loadingtga',
            'qbe_loadtgatosee',
            'qbe_needmoreingroup',
            'qbe_nlinked',
            'qbe_nmissinghours',
            'qbe_nocoreyet',
            'qbe_noelectivesmany',
            'qbe_noelectivesone',
            'qbe_nogroup',
            'qbe_noimportedyet',
            'qbe_nominalhours',
            'qbe_notcompliant',
            'qbe_note',
            'qbe_notlinked',
            'qbe_nunits',
            'qbe_ok',
            'qbe_onemissinghours',
            'qbe_optional',
            'qbe_othercourses',
            'qbe_othercoursesnote',
            'qbe_othersemestercourses',
            'qbe_parserules',
            'qbe_pastefirst',
            'qbe_pastefound',
            'qbe_pastenocounts',
            'qbe_pasteplaceholder',
            'qbe_pointsofrequired',
            'qbe_pointsselected',
            'qbe_pointsshort',
            'qbe_pointssystem',
            'qbe_primarycourse',
            'qbe_qprcompliant',
            'qbe_refreshingcourses',
            'qbe_removeunit',
            'qbe_removevariant',
            'qbe_req1only',
            'qbe_reqmin',
            'qbe_reqminmax',
            'qbe_reqnonly',
            'qbe_rulesmetmany',
            'qbe_rulesmetone',
            'qbe_rulesnotfound',
            'qbe_rulesnotfounddesc',
            'qbe_rulesnotfoundsteps',
            'qbe_saved',
            'qbe_savedmsg',
            'qbe_savequal',
            'qbe_saving',
            'qbe_selectcourse',
            'qbe_selectedcount',
            'qbe_selectedofrequired',
            'qbe_selectedwithreq',
            'qbe_selectsemester',
            'qbe_suggestedunits',
            'qbe_thisqualification',
            'qbe_toastalllinked',
            'qbe_toastautolinked',
            'qbe_toastcategorychanged',
            'qbe_toastcategoryset',
            'qbe_toastnounits',
            'qbe_toastpartlinked',
            'qbe_toastpicksemester',
            'qbe_toastsemesterset',
            'qbe_totalpoints',
            'qbe_totalunits',
            'qbe_totalunitscard',
            'qbe_unitcode',
            'qbe_unitcodeplaceholder',
            'qbe_unitname',
            'qbe_variantsexample',
            'qbe_variantsexampledesc',
            'qbe_variantshow',
            'qbe_variantstitle',
            'qbe_variantswhy',
            'qbe_variantswhydesc'
        ];
        var STR = {};
        var PILLCLASS = {pass: 'text-success', warn: 'text-warning', fail: 'text-danger'};

    /**
     * Get a loaded language string and fill in its {$a} placeholders.
     * @param {string} key String identifier in local_rtocompliance.
     * @param {*} a A value for {$a}, or an object for {$a->name} placeholders.
     * @return {string}
     */
        function txt(key, a) {
            var s = STR.hasOwnProperty(key) ? STR[key] : '[[' + key + ']]';
            if (a !== undefined && a !== null) {
                if (typeof a === 'object') {
                    Object.keys(a).forEach(function(k) {
                        s = s.split('{$a->' + k + '}').join(String(a[k]));
                    });
                } else {
                    s = s.split('{$a}').join(String(a));
                }
            }
            return s;
        }

    /**
     * Append children (nodes, strings, numbers or nested arrays) to a node.
     * @param {Node} node
     * @param {*} children
     * @return {Node}
     */
        function append(node, children) {
            if (children === null || children === undefined || children === false || children === '') {
                return node;
            }
            if (Array.isArray(children)) {
                children.forEach(function(child) {
                    append(node, child);
                });
            } else if (typeof children === 'string' || typeof children === 'number') {
                node.appendChild(document.createTextNode(String(children)));
            } else {
                node.appendChild(children);
            }
            return node;
        }

    /**
     * Create an element.
     * @param {string} tag
     * @param {Object|null} attrs Attributes; true sets a boolean attribute, false or null leaves it out.
     * @param {*} children
     * @return {HTMLElement}
     */
        function el(tag, attrs, children) {
            var node = document.createElement(tag);
            Object.keys(attrs || {}).forEach(function(k) {
                var v = attrs[k];
                if (v === null || v === undefined || v === false) {
                    return;
                }
                node.setAttribute(k, v === true ? '' : String(v));
            });
            return append(node, children);
        }

    /**
     * Replace the contents of an element.
     * @param {string|jQuery|HTMLElement} target Selector, jQuery set or element.
     * @param {*} children
     */
        function fill(target, children) {
            $(target).each(function() {
                while (this.firstChild) {
                    this.removeChild(this.firstChild);
                }
                append(this, children);
            });
        }

    // ===== STATE =====
        var QB = {
        id:            INIT.qualbuilderid,
        producttype:   (INIT.product && INIT.product.producttype) || 'qualification',
        code:          (INIT.product && INIT.product.qualificationcode) || '',
        name:          (INIT.product && INIT.product.qualificationname) || '',
        streamname:    (INIT.product && INIT.product.streamname) || '',
        aqflevel:      (INIT.product && INIT.product.aqflevel) || 0,
        categoryid:    (INIT.product && INIT.product.categoryid) || 0,
        semesterid:    0, // Leaf semester category used for course-dropdown filtering only (not saved to DB)
        categoryTree:  INIT.categoryTree || [], // {id,name,parent,idnumber}[] -- full cat tree from PHP
        nominalhours:  (INIT.product && INIT.product.nominalhours) || 0,
        status:        (INIT.product && INIT.product.status) || 'draft',
        totalRequired: (INIT.product && INIT.product.totalunits) || 0,
        coreRequired:  (INIT.product && INIT.product.coreunitcount) || 0,
        electiveReq:   (INIT.product && INIT.product.electivecount) || 0,
        groupRules:    INIT.existingGroupRules || {},
        rulesText:     [],
        tgaUnits:      [],
        pointsRequired:        (INIT.product && INIT.product.electiverules && INIT.product.electiverules.pointsRequired) || 0,
        pointsSystem:          !!(INIT.product && INIT.product.electiverules && INIT.product.electiverules.pointsSystem),
        corePointsRequired:    (INIT.product && INIT.product.electiverules && INIT.product.electiverules.corePointsRequired) || 0,
        electivePointsRequired: (INIT.product && INIT.product.electiverules && INIT.product.electiverules.electivePointsRequired) || 0,
        currentUnits:  (INIT.existingUnits || []).map(function(u) {
            return {
                id: u[0] || 0,
                unitcode: u[1] || '',
                unitname: u[2] || '',
                unittype: u[3] || 'elective',
                electivegroup: u[4] || '',
                nominalhours: u[5] || 0,
                courseid: u[6] || 0,
                creditpoints: u[7] || 0,
                variants: u[8] || [], // [8] extra course IDs that also deliver this unit
            };
        }),
        qualbuilderid: INIT.qualbuilderid || 0,
        categories: [],
        courses: [],
        unitCodeMap: {}, // Unitcode.toUpperCase() → [{id, category, shortname}] — PHP-built, O(1) lookup
        suggestedCategoryId: 0,
        tgaLoaded: false,
        wwwroot: INIT.wwwroot,
        // NOMINAL HOURS PHASE 2 (v5.9.421): batch endpoint for authoritative per-unit hours.
        endpointNominal: INIT.nominalHoursEndpoint || '',
        nominalFilled: false, // Guard so the auto-fill only runs once per unit-set change
        };

    // ===== SEMESTER PICKER HELPER =====
    // Picks the best default semester from a list of category children.
    // Strategy: skip "Archive" folders, then sort by name DESCENDING so "S2" > "S1",
    // "Term 2" > "Term 1", "26 PQR S2" > "26 PQR S1", etc.
    // Falls back to all children (including archives) if everything is archived.
    // Never uses category ID as a tiebreaker — Moodle assigns IDs in creation order,
    // which has no relationship to delivery order (S1 can be created after S2).
    /**
     * Pick default semester.
     * @param {Array} semKids
     */
        function pickDefaultSemester(semKids) {
            if (!semKids || !semKids.length) {
                return null;
            }
            var active = semKids.filter(function(c) {
                return c.name.toLowerCase().indexOf('archive') === -1;
            });
            var pool = active.length ? active : semKids;
            var sorted = pool.slice().sort(function(a, b) {
                return a.name < b.name ? 1 : a.name > b.name ? -1 : 0;
            });
            return sorted[0];
        }

    // ===== SETUP =====
    /**
     * Setup.
     */
        function setup() {
        // Regions start hidden by a stylesheet class so nothing flashes before the strings load;
        // hand them to jQuery's inline display so .show() and .hide() work as before.
            $('.qb-start-hidden').hide().removeClass('qb-start-hidden');
        // Restore form state from product data
            if (INIT.product) {
                $('#qb-type-select').val(QB.producttype);
                $('#qb-code-input').val(QB.code);
                $('#qb-name-input').val(QB.name);
                if (QB.streamname) {
                    $('#qb-stream-input').val(QB.streamname);
                }
                if (QB.aqflevel) {
                    $('#qb-aqf-select').val(QB.aqflevel);
                }
                if (QB.nominalhours) {
                    $('#qb-nominalhours-input').val(QB.nominalhours);
                }
                $('#qb-status-select').val(QB.status);

            // Two-level picker: initialise root + semester selects for an existing record.
            // PHP pre-selects the correct option in #qb-qualcat-root (root or parent-of-saved).
            // We read it back here, populate the semester dropdown, and if the saved
            // categoryid was itself a child (semester), select it in the semester dropdown.
                if (QB.categoryid && QB.categoryTree.length) {
                    var savedCat = QB.categoryTree.find(function(c) {
                        return c.id === QB.categoryid;
                    });
                    if (savedCat && savedCat.parent === 0) {
                    // Saved value IS a root category
                        $('#qb-qualcat-root').val(QB.categoryid);
                        populateSemesterDropdown(QB.categoryid);
                    // Auto-select the most recent (highest-ID) semester child so that
                    // QB.semesterid is non-zero before loadFromTGA fires mapAllCourses.
                    // Without this, semid=0 causes cross-semester pool pollution.
                        var setupSemKids = QB.categoryTree.filter(function(c) {
                            return c.parent === QB.categoryid;
                        });
                        var setupDefault = pickDefaultSemester(setupSemKids);
                        if (setupDefault) {
                            QB.semesterid = setupDefault.id;
                            $('#qb-semester-select').val(setupDefault.id);
                        }
                    } else if (savedCat && savedCat.parent > 0) {
                    // SavedCat.parent > 0 can mean two things:
                    // (a) savedCat is a leaf semester  → root = savedCat.parent
                    // (b) savedCat is a nested qual root (has children but parent != 0)
                    //     e.g. "Diploma a qualification" nested under "Miscellaneous"
                    // Distinguish using the same hasChildren test used in acceptCategoryAndMapAll.
                        var savedHasChildren = QB.categoryTree.some(function(c) {
                            return c.parent === savedCat.id;
                        });
                        if (savedHasChildren) {
                        // (b) Nested qual root — QB.categoryid already correct from INIT; keep it.
                            $('#qb-qualcat-root').val(QB.categoryid);
                            populateSemesterDropdown(QB.categoryid);
                            var setupNestKids = QB.categoryTree.filter(function(c) {
                                return c.parent === QB.categoryid;
                            });
                            var nestDefault = pickDefaultSemester(setupNestKids);
                            if (nestDefault) {
                                QB.semesterid = nestDefault.id;
                                $('#qb-semester-select').val(nestDefault.id);
                            }
                        } else {
                        // (a) Leaf semester — root = its parent
                            var rootId = savedCat.parent;
                            QB.categoryid = rootId;
                            QB.semesterid = savedCat.id;
                            $('#qb-qualcat-root').val(rootId);
                            $('#qb-category-select').val(rootId);
                            populateSemesterDropdown(rootId);
                            $('#qb-semester-select').val(savedCat.id);
                        }
                    } else {
                    // Category not found in tree -- just ensure root picker reflects the value
                        $('#qb-qualcat-root').val(QB.categoryid);
                        populateSemesterDropdown(QB.categoryid);
                    }
                }
            }

            bindEvents();

        // Silently pre-load courses for the current category so that Map All works
        // immediately when editing an existing record without reloading TGA first.
        // QB.courses starts as [] and is only filled inside loadFromTGA(); without this
        // prefetch, clicking Map All on a re-opened record does nothing because
        // findCourseForUnit() returns undefined for every unit against an empty list.
            if (QB.categoryid > 0 && !QB.courses.length) {
                refreshCourses(QB.categoryid, null);
            }

            if (QB.currentUnits.length > 0 || QB.totalRequired > 0) {
                showComplianceCard();
                renderComplianceDashboard();
                renderUnitBuilder();
            // NOMINAL HOURS PHASE 2 (v5.9.421): resolve authoritative hours for any unit
            // still showing 0 and roll the qualification total up on load.
                fillNominalHoursFromRegistry(false, function() {
                    renderUnitBuilder();
                });
            }
        }

    /**
     * Bind events.
     */
        function bindEvents() {
            $('#qb-load-tga-btn, #qb-reload-tga-btn').on('click', loadFromTGA);
            $('#qb-code-input').on('keydown', function(e) {
                if (e.which === 13) {
                    e.preventDefault(); loadFromTGA();
                }
            });
        // -- Two-level category picker --------------------------------------------
        // Step 1: qualification root changed
            $('#qb-qualcat-root').on('change', function() {
                var rootId = parseInt($(this).val()) || 0;
                QB.categoryid = rootId;
                QB.semesterid = 0;
            // Keep hidden legacy select in sync (saveQualification reads it)
                $('#qb-category-select').val(rootId);
                $('#qb-category-suggestion').hide();
                populateSemesterDropdown(rootId);
            // If this root has no children, treat it as also the semester (flat structure)
                var hasChildren = QB.categoryTree.some(function(c) {
                    return c.parent === rootId;
                });
                if (!hasChildren && rootId > 0) {
                    QB.semesterid = rootId;
                    if (QB.currentUnits.length > 0) {
                        var mapped = mapAllCourses();
                        renderUnitBuilder();
                        renderComplianceDashboard();
                        showToast(txt('qbe_toastcategoryset', {mapped: mapped, total: QB.currentUnits.length}));
                    }
                }
            });

        // Step 2: semester / intake changed
        // Always refreshCourses first so QB.unitCodeMap is populated for the new semid scope.
            $('#qb-semester-select').on('change', function() {
                QB.semesterid = parseInt($(this).val()) || 0;
                if (QB.currentUnits.length > 0 && QB.categoryid > 0) {
                    showLoading(txt('qbe_loadingsemester'));
                    refreshCourses(QB.categoryid, function() {
                        hideLoading();
                        var mapped = mapAllCourses();
                        renderUnitBuilder();
                        renderComplianceDashboard();
                        showToast(txt('qbe_toastsemesterset', {mapped: mapped, total: QB.currentUnits.length}));
                    });
                }
            });

        // Hidden legacy select: kept for suggestion pills and any path that sets it directly
            $('#qb-category-select').on('change', function() {
                QB.categoryid = parseInt($(this).val()) || 0;
                $('#qb-category-suggestion').hide();
                if (QB.currentUnits.length > 0 && QB.categoryid > 0) {
                    showLoading(txt('qbe_loadingcourses'));
                    refreshCourses(QB.categoryid, function() {
                        hideLoading();
                        var mapped = mapAllCourses();
                        renderUnitBuilder();
                        renderComplianceDashboard();
                        showToast(txt('qbe_toastcategorychanged', {mapped: mapped, total: QB.currentUnits.length}));
                    });
                }
            });
            $('#qb-save-btn').on('click', saveQualification);
            $('#qb-map-all-btn').on('click', function() {
                if (!QB.currentUnits.length) {
                    showToast(txt('qbe_toastnounits')); return;
                }
            // Guard: if no semester is selected yet, auto-select the most recent (highest-ID)
            // semester child — same logic used in loadFromTGA().  Without this guard, mapAllCourses
            // runs with semid=0, which pools ALL semesters and links units to whichever semester's
            // courses happen to score highest — typically the wrong one.
                if (QB.categoryid > 0 && !QB.semesterid) {
                    var mapBtnSemKids = QB.categoryTree.filter(function(c) {
                        return c.parent === QB.categoryid;
                    });
                    var mapBtnDefault = pickDefaultSemester(mapBtnSemKids);
                    if (mapBtnDefault) {
                        QB.semesterid = mapBtnDefault.id;
                        $('#qb-semester-select').val(mapBtnDefault.id);
                    }
                }
            // Always refresh courses before mapping so QB.unitCodeMap is current.
                if (QB.categoryid > 0) {
                    showLoading(txt('qbe_refreshingcourses'));
                    refreshCourses(QB.categoryid, function() {
                        hideLoading();
                        var mapped = mapAllCourses();
                        renderUnitBuilder();
                        renderComplianceDashboard();
                        showToast(txt('qbe_toastautolinked', {mapped: mapped, total: QB.currentUnits.length}));
                    });
                    return;
                }
                var mapped = mapAllCourses();
                renderUnitBuilder();
                renderComplianceDashboard();
                showToast(txt('qbe_toastautolinked', {mapped: mapped, total: QB.currentUnits.length}));
            });
            $(document).on('change', '.qb-unit-cb', onUnitToggle);
            $(document).on('change', '.qb-course-sel', onCourseChange);
            $(document).on('change', '.qb-group-sel', onGroupChange);
        // Compact badge click: reveal the hidden dropdown for that unit.
            $(document).on('click', '.qb-linked-badge', function() {
                var $badge = $(this);
                var $parent = $badge.closest('.qb-unit-course');
                $badge.hide();
                $parent.find('.qb-course-sel').prop('hidden', false).show().focus();
            });

        // QPR PASTE BOX: parse pasted text and apply to QB state.
            $(document).on('click', '#qb-qpr-parse-btn', function() {
                var text = $('#qb-qpr-paste-text').val() || '';
                var $res = $('#qb-qpr-parse-result');
                if (!text.trim()) {
                    fill($res, el('span', {'class': 'qb-msg-warn'}, txt('qbe_pastefirst')));
                    return;
                }
                var parsed = parseQprText(text);
                if (!parsed.total && !parsed.core && !parsed.elective) {
                    fill($res, el('span', {'class': 'qb-msg-fail'}, '\u2717 ' + txt('qbe_pastenocounts')));
                    return;
                }
            // Apply to QB state
                if (parsed.total) {
                    QB.totalRequired = parsed.total;
                }
                if (parsed.core) {
                    QB.coreRequired = parsed.core;
                }
                if (parsed.elective) {
                    QB.electiveReq = parsed.elective;
                }
                fill($res, el('span', {'class': 'qb-msg-pass'}, '\u2713 ' + txt('qbe_pastefound',
                    {total: parsed.total, core: parsed.core, elective: parsed.elective})));
            // Refresh the dashboard and rules card with new values (paste box disappears).
                renderComplianceDashboard();
                renderPackagingRules();
            });

        // QB-VARIANTS: show the hidden select when the + button is clicked.
            $(document).on('click', '.qb-variant-add-btn', function(e) {
                e.stopPropagation();
                var $btn = $(this);
                var $wrap = $btn.closest('.qb-variant-add-wrap');
                $btn.hide();
                $wrap.find('.qb-variant-add').prop('hidden', false).show().focus();
            });

        // QB-VARIANTS: hide the select and restore the + button if user clicks away without picking.
            $(document).on('focusout', '.qb-variant-add', function() {
                var $sel = $(this);
                setTimeout(function() {
                    if (!$sel.is(':focus')) {
                        var $wrap = $sel.closest('.qb-variant-add-wrap');
                        if ($wrap.length) {
                            $sel.prop('hidden', true).val('0');
                            $wrap.find('.qb-variant-add-btn').show();
                        }
                    }
                }, 180);
            });

        // QB-VARIANTS: dismiss the info banner for the rest of the session.
            $(document).on('click', '.qb-variants-info-dismiss', function() {
                $(this).closest('.qb-variants-info').slideUp(150);
                try {
                    sessionStorage.setItem('qb_variants_info_dismissed', '1');
                } catch (e) {
                // Storage may be unavailable (private mode); the notice just shows again.
                }
            });

        // QB-VARIANTS: remove a variant chip when the × is clicked.
            $(document).on('click', '.qb-variant-remove', function(e) {
                e.stopPropagation();
                var code = String($(this).data('unitcode'));
                var courseid = parseInt($(this).data('courseid')) || 0;
                var unit = QB.currentUnits.find(function(u) {
                    return u.unitcode === code;
                });
                if (unit && courseid) {
                    unit.variants = (unit.variants || []).filter(function(id) {
                        return id !== courseid;
                    });
                    renderUnitBuilder();
                }
            });

        // QB-VARIANTS: add a variant when a course is chosen from the + dropdown.
            $(document).on('change', '.qb-variant-add', function() {
                var $sel = $(this);
                var code = String($sel.data('unitcode'));
                var courseid = parseInt($sel.val()) || 0;
                if (!courseid) {
                    return;
                }
                var unit = QB.currentUnits.find(function(u) {
                    return u.unitcode === code;
                });
                if (unit) {
                    if (!unit.variants) {
                        unit.variants = [];
                    }
                    if (unit.variants.indexOf(courseid) === -1) {
                        unit.variants.push(courseid);
                    }
                    renderUnitBuilder();
                }
            });

        // FIX-QB-BADGE-RESTORE (v5.9.273): if the user opened the dropdown via badge
        // click but then clicked away without changing anything, show the badge again.
        // Previously the badge stayed hidden until the next renderUnitBuilder() call,
        // making the row look permanently "in edit mode".
            $(document).on('focusout', '.qb-course-sel', function() {
                var $sel = $(this);
                var $parent = $sel.closest('.qb-unit-course');
            // Only restore in compact (linked) mode — unlinked rows never show a badge.
                if (!$parent.hasClass('linked')) {
                    return;
                }
                var $badge = $parent.find('.qb-linked-badge');
            // Badge was the visible state before; put it back if it's hidden.
                if ($badge.is(':hidden')) {
                    $sel.prop('hidden', true);
                    $badge.show();
                }
            });

        // FIX-QB-BADGE-RESTORE: delegated handler for category suggestion pills.
        // Previously suggestCategory() called .on('click') inline after each .html()
        // update, so every TGA reload stacked another handler on the same elements.
        // A single delegated bind here fires exactly once per click regardless of
        // how many times the suggestion HTML has been replaced.
            $(document).on('click', '.qb-suggestion-pill', function() {
                var catId = parseInt($(this).data('catid'));
                if (catId) {
                    acceptCategoryAndMapAll(catId);
                }
            });
            $(document).on('click', '#qb-add-imported-btn', showAddImportedForm);
            $(document).on('click', '#qb-imported-save-btn', saveImportedUnit);
            $(document).on('click', '#qb-imported-cancel-btn', cancelImportedUnit);
            $(document).on('click', '.qb-del-unit-btn', deleteUnit);

        // -- Unit search: debounce 180 ms so rapid typing doesn't flicker --
            $('#qb-unit-search').on('input', function() {
                clearTimeout(_unitFilterTimer);
                _unitFilterTimer = setTimeout(applyUnitFilter, 180);
            });

        // Clear search on Escape
            $('#qb-unit-search').on('keydown', function(e) {
                if (e.which === 27) {
                    $(this).val('');
                    applyUnitFilter();
                }
            });

        // Type filter buttons -- toggle active, then reapply
            $(document).on('click', '.qb-type-btn', function() {
                $('#qb-unit-type-btns .qb-type-btn').removeClass('active');
                $(this).addClass('active');
                applyUnitFilter();
            });
        }

    // ===== COURSE REFRESH =====
    // Fetches the Moodle course list + pre-built unit-code map for a given qualification
    // categoryid without triggering a full TGA reload.
    /**
     * Refresh courses.
     * @param {number} categoryid
     * @param {Function} callback
     */
        function refreshCourses(categoryid, callback) {
        // Pass current unit codes so the PHP supplement scan stays scoped to this
        // qual's units only (same filter tga_get_builder_data uses).  Prefer the
        // TGA unit list (authoritative, full qual) over the saved builder list
        // (may be incomplete mid-edit).  Fall back to empty string → unfiltered.
            var unitcodeList = '';
            if (QB.tgaUnits && QB.tgaUnits.length) {
                unitcodeList = QB.tgaUnits.map(function(u) {
                    return u.unitcode.toUpperCase();
                }).join(',');
            } else if (QB.currentUnits && QB.currentUnits.length) {
                unitcodeList = QB.currentUnits.map(function(u) {
                    return u.unitcode.toUpperCase();
                }).join(',');
            }
            ajax.call([{
            methodname: 'local_rtocompliance_get_courses_for_category',
            args: {categoryid: categoryid || 0, unitcodes: unitcodeList}
            }])[0].done(function(data) {
                QB.courses = data.courses || [];
                QB.unitCodeMap = buildUnitCodeMap(data.unitcodemap || []);
                if (typeof callback === 'function') {
                    callback();
                }
            }).fail(function() {
                if (typeof callback === 'function') {
                    callback();
                }
            });
        }

    // ===== UNIT CODE MAP =====
    // Converts the flat [{unitcode, courseid, category, shortname}] array returned by
    // PHP into a keyed map: unitcode.toUpperCase() → [{id, category, shortname}].
    // Multiple entries per code are normal — same unit may exist in S1 and S2.
    /**
     * Build unit code map.
     * @param {Array} entries
     */
        function buildUnitCodeMap(entries) {
            var map = {};
            (entries || []).forEach(function(e) {
                var uc = (e.unitcode || '').toUpperCase();
                if (!uc || uc.length < 6) {
                    return;
                }
                if (!map[uc]) {
                    map[uc] = [];
                }
                map[uc].push({id: e.courseid, category: e.category, shortname: e.shortname || ''});
            });
            return map;
        }

    // ===== TGA LOADING =====
    /**
     * Load from tga.
     */
        function loadFromTGA() {
            var code = $('#qb-code-input').val().trim().toUpperCase();
            if (!code) {
                showError(txt('qbe_errentercode')); return;
            }
            QB.code = code;
            $('#qb-code-input').val(code);
            showLoading(txt('qbe_loadingtga', code));

            ajax.call([{
            methodname: 'local_rtocompliance_tga_get_builder_data',
            args: {code: code, categoryid: QB.categoryid || 0}
            }])[0].done(function(data) {
                hideLoading();
                if (!data.success) {
                    showTgaError(data.error || txt('qbe_errtganotfound', code));
                    return;
                }

                var qual = JSON.parse(data.qualification || '{}');
                QB.rulesText = JSON.parse(data.packagingrules || '[]');
                QB.totalRequired = data.totalunits || 0;
                QB.coreRequired = data.corerequired || 0;
                QB.electiveReq = data.electiverequired || 0;
                QB.groupRules = JSON.parse(data.grouprules || '{}');
                QB.pointsRequired = data.pointsrequired || 0;
                QB.pointsSystem = !!(data.pointssystem);
                QB.corePointsRequired = data.corepointsrequired || 0;
                QB.electivePointsRequired = data.electivepointsrequired || 0;
            // TgaUnits: normalise array-of-objects from web service
                QB.tgaUnits = (data.units || []).map(function(u) {
                    return {
                    unitcode:      u.unitcode || u[0] || '',
                    unitname:      u.unitname || u[1] || '',
                    iscore:        !!(u.iscore || u[2]),
                    electivegroup: u.electivegroup || u[3] || '',
                    grouplabel:    u.grouplabel || u[4] || '',
                    nominalhours:  u.nominalhours || u[5] || 0,
                    creditpoints:  u.creditpoints || 0,
                    };
                });
                QB.categories = data.moodlecategories || [];
                QB.courses = data.moodlecourses || [];
                QB.unitCodeMap = buildUnitCodeMap(data.unitcodemap || []);
                QB.tgaLoaded = true;

            // Auto-fill product form fields
                if (qual.title) {
                    QB.name = qual.title; $('#qb-name-input').val(qual.title);
                }
                if (qual.aqfLevel) {
                    QB.aqflevel = qual.aqfLevel; $('#qb-aqf-select').val(qual.aqfLevel);
                }
                if (qual.type) {
                    var t = qual.type.toLowerCase();
                    if (t.indexOf('qualification') !== -1) {
                        $('#qb-type-select').val('qualification');
                    } else if (t.indexOf('skill set') !== -1) {
                        $('#qb-type-select').val('skillset');
                    } else if (t.indexOf('unit') !== -1) {
                        $('#qb-type-select').val('singleunit');
                    }
                }

            // Show TGA banner
                var bannerParts = [el('strong', null, qual.code || code), '  -  ' + (qual.title || '')];
                if (qual.aqfLevel) {
                    bannerParts.push(' \u00A0|\u00A0 ' + txt('qbe_aqflevel', qual.aqfLevel));
                }
                if (QB.totalRequired) {
                    bannerParts.push(' \u00A0|\u00A0 ' + txt('qbe_bannerunits',
                        {total: QB.totalRequired, core: QB.coreRequired, elective: QB.electiveReq}));
                }
                if (QB.pointsSystem) {
                    bannerParts.push(' \u00A0|\u00A0 ', el('span', {'class': 'qb-points-tag'},
                        txt('qbe_pointssystem', QB.pointsRequired)));
                }
                fill('#qb-tga-banner-text', bannerParts);
                $('#qb-tga-banner').show();
                $('#qb-tga-error').hide();

            // Show packaging rules
                renderPackagingRules();

            // Step 1: Populate units (fresh build or merge existing)
                if (QB.currentUnits.length === 0) {
                    autoAddCoreUnits();
                } else {
                // Merge TGA data: update names/hours for existing units if they were blank
                    QB.tgaUnits.forEach(function(tu) {
                        var existing = QB.currentUnits.find(function(u) {
                            return u.unitcode === tu.unitcode;
                        });
                        if (existing) {
                            if (!existing.nominalhours && tu.nominalhours) {
                                existing.nominalhours = tu.nominalhours;
                            }
                            if (!existing.unitname && tu.unitname) {
                                existing.unitname = tu.unitname;
                            }
                        }
                    });
                // STALE-UNIT-PURGE: remove non-imported units that do not appear in the new
                // TGA unit list. This handles the case where the admin changes the qual code
                // on an existing record — the old units from the previous qual must not stay
                // in QB.currentUnits because mapAllCourses() will re-link them to courses and
                // getCompliance() will count them, making the compliance counter show the wrong
                // numbers (e.g. "10/10 linked" while every displayed TGA unit shows Not linked).
                    QB.currentUnits = QB.currentUnits.filter(function(u) {
                        if (u.unittype === 'imported') {
                            return true;
                        } // Always keep imported units
                        return QB.tgaUnits.some(function(tu) {
                            return tu.unitcode === u.unitcode;
                        });
                    });
                // If the purge removed all non-imported units (qual code completely changed),
                // auto-add the new qual's core units so the admin doesn't see an empty builder.
                    if (!QB.currentUnits.some(function(u) {
                        return u.unittype !== 'imported';
                    })) {
                        autoAddCoreUnits();
                    }
                }

            // Step 2: Bulk fill nominal hours from TGA data and auto-sum total, then top up
            // any units TGA left at 0 from the plugin's authoritative reference table
            // (NOMINAL HOURS PHASE 2, v5.9.421 — TGA does not publish nominal hours).
                bulkFillNominalHours();
                fillNominalHoursFromRegistry(true, function() {
                    renderComplianceDashboard();
                });

            // Step 3: If category already set (editing existing), auto-link all courses now.
            // Always ensure a semester is selected first — mapAllCourses with semid=0 searches
            // across ALL semesters simultaneously, producing cross-semester pollution where
            // e.g. S1 courses get linked to a S2 record silently.
                if (QB.categoryid > 0 && QB.currentUnits.length > 0) {
                    if (!QB.semesterid) {
                        var tgaSemKids = QB.categoryTree.filter(function(c) {
                            return c.parent === QB.categoryid;
                        });
                        var tgaDefault = pickDefaultSemester(tgaSemKids);
                        if (tgaDefault) {
                            QB.semesterid = tgaDefault.id;
                            $('#qb-semester-select').val(tgaDefault.id);
                        }
                    }
                    var preLinked = mapAllCourses();
                    if (preLinked > 0) {
                        showToast(txt('qbe_toastautolinked', {mapped: preLinked, total: QB.currentUnits.length}));
                    }
                }

            // Step 4: Suggest / auto-accept category (only if not already set)
                if (!QB.categoryid) {
                    suggestCategory(qual.title || '', qual.code || QB.code || '');
                }

                showComplianceCard();
                renderComplianceDashboard();
                renderUnitBuilder();

            }).fail(function(err) {
                hideLoading();
                showTgaError(txt('qbe_errtgafetch', err.message || txt('qbe_errtgaunknown')));
            });
        }

    /**
     * Auto add core units.
     */
        function autoAddCoreUnits() {
        // SEMID-PRELINK-FIX (v5.9.255): do NOT call findCourseForUnit() here.
        // autoAddCoreUnits() is called at step 1 of loadFromTGA(), BEFORE QB.semesterid
        // is set (that happens at step 3, lines ~396-402). Calling findCourseForUnit()
        // with semid=0 drops into rootPool — all courses across ALL semesters — and links
        // units to a cross-semester mix before the admin's semester selection is known.
        // mapAllCourses() fires immediately after semesterid is set; let IT do all linking.
            QB.tgaUnits.forEach(function(tu) {
                if (!tu.iscore) {
                    return;
                }
                var code = tu.unitcode;
                if (QB.currentUnits.find(function(u) {
                    return u.unitcode === code;
                })) {
                    return;
                }
                QB.currentUnits.push({
                id: 0,
                unitcode: code,
                unitname: tu.unitname,
                unittype: 'core',
                electivegroup: '',
                nominalhours: tu.nominalhours || 0,
                courseid: 0, // Always start unlinked; mapAllCourses() links correctly
                creditpoints: tu.creditpoints || 0,
                });
            });
        }

    // ===== MOODLE COURSE/CATEGORY SUGGESTIONS =====
    // qualCode: the TGA qualification code (e.g. "ABC12345")  --  used for exact match
    /**
     * Suggest category.
     * @param {string} qualTitle
     * @param {string} qualCode
     */
        function suggestCategory(qualTitle, qualCode) {
            if (!QB.categories.length) {
                return;
            }

            if (qualCode) {
                var codeUC = qualCode.trim().toUpperCase();

            // Tier 0a: idnumber exact match (highest confidence -- set by admin or auto-build).
            // The RTO stores ABC12345/ABC12345/ABC12345 as category.idnumber on their qual roots.
            // This is an unambiguous match -- auto-accept immediately.
                var idnumMatch = QB.categories.find(function(cat) {
                    return cat.idnumber && cat.idnumber.trim().toUpperCase() === codeUC;
                });
                if (idnumMatch) {
                    acceptCategoryAndMapAll(idnumMatch.id);
                    return;
                }

            // Tier 0b: category name contains the qual code (e.g. "BSB50420 Diploma of...")
            // Auto-accept immediately, no user click needed.
                var exactMatch = QB.categories.find(function(cat) {
                    return cat.name.toUpperCase().indexOf(codeUC) !== -1;
                });
                if (exactMatch) {
                    acceptCategoryAndMapAll(exactMatch.id);
                    return;
                }
            }

        // Tier 1: fuzzy keyword match against qual title  --  show suggestion pills
            if (!qualTitle) {
                return;
            }
            var stopwords = ['certificate', 'diploma', 'advanced', 'graduate', 'course', 'with', 'and', 'the', 'for', 'in', 'of', 'to', 'a', 'iii', 'iv', 'vi', 'vii', 'viii'];
            var words = qualTitle.toLowerCase().split(/[\s,/-]+/).filter(function(w) {
                return w.length > 3 && stopwords.indexOf(w) === -1;
            });
            if (!words.length) {
                return;
            }

            var scored = QB.categories.map(function(cat) {
                var n = cat.name.toLowerCase();
                var score = 0;
                words.forEach(function(w) {
                    if (n.indexOf(w) !== -1) {
                        score += w.length;
                        if (new RegExp('\\b' + w + '\\b').test(n)) {
                            score += 2;
                        }
                    }
                });
                return {cat: cat, score: score};
            }).filter(function(s) {
                return s.score > 0;
            });

            scored.sort(function(a, b) {
                return b.score - a.score;
            });
            var top = scored.slice(0, 3);
            if (!top.length) {
                return;
            }

            QB.suggestedCategoryId = top[0].cat.id;
        // The delegated handler in bindEvents() handles all .qb-suggestion-pill clicks.
            var pills = top.map(function(s, i) {
                return el('span', {'class': i === 0 ? 'qb-suggestion-pill primary' : 'qb-suggestion-pill',
                    'data-catid': s.cat.id}, [
                    i === 0 ? '\u2713 ' + txt('qbe_bestmatch') + ' ' : '\uD83D\uDCCC ' + txt('qbe_alsomatch') + ' ',
                    el('strong', null, s.cat.name),
                    el('small', {'class': 'qb-suggestion-hint'}, ' - ' + txt('qbe_clicktoaccept'))
                ]);
            });
            fill('#qb-category-suggestion', pills);
            $('#qb-category-suggestion').show();
        }

    /**
     * Accept category and map all.
     * @param {number} catId
     */
        function acceptCategoryAndMapAll(catId) {
            var treeEntry = QB.categoryTree.find(function(c) {
                return c.id === catId;
            });

        // Use child-presence to distinguish a qualification root from a semester leaf.
        // Checking parent===0 alone is unreliable: qual roots that are nested under a
        // site-level grouping (e.g. "Miscellaneous") have parent>0 even though they ARE
        // qual roots, causing them to be misidentified as semesters.  A category with
        // children is definitionally a root; a category with no children is a leaf semester.
            var hasChildren = QB.categoryTree.some(function(c) {
                return c.parent === catId;
            });

            if (hasChildren) {
            // CatId is a qualification root (has semester children).
            // Set root, then auto-select the most recent (highest-ID) semester child.
                QB.categoryid = catId;
                $('#qb-qualcat-root').val(catId);
                $('#qb-category-select').val(catId);
                populateSemesterDropdown(catId);
                var accSemKids = QB.categoryTree.filter(function(c) {
                    return c.parent === catId;
                });
                var accDefault = pickDefaultSemester(accSemKids);
                if (accDefault) {
                    QB.semesterid = accDefault.id;
                    $('#qb-semester-select').val(accDefault.id);
                } else {
                    QB.semesterid = 0;
                }
            } else if (treeEntry && treeEntry.parent > 0) {
            // CatId is a leaf semester -- set root = parent, semester = this
                QB.categoryid = treeEntry.parent;
                QB.semesterid = catId;
                $('#qb-qualcat-root').val(treeEntry.parent);
                $('#qb-category-select').val(treeEntry.parent);
                populateSemesterDropdown(treeEntry.parent);
                $('#qb-semester-select').val(catId);
            } else {
            // Flat root (parent=0, no children) -- treat as both root and semester
                QB.categoryid = catId;
                QB.semesterid = catId;
                $('#qb-qualcat-root').val(catId);
                $('#qb-category-select').val(catId);
                populateSemesterDropdown(catId);
            }

            $('#qb-category-suggestion').hide();
        // Always refresh courses so QB.unitCodeMap reflects the newly selected category.
            showLoading(txt('qbe_loadingcourses'));
            refreshCourses(QB.categoryid, function() {
                hideLoading();
                var mapped = mapAllCourses();
                renderUnitBuilder();
                renderComplianceDashboard();
                var total = QB.currentUnits.length;
                if (mapped === total && total > 0) {
                    showToast('\u2713 ' + txt('qbe_toastalllinked', total));
                } else if (mapped > 0) {
                    showToast(txt('qbe_toastpartlinked', {mapped: mapped, total: total, left: total - mapped}));
                } else {
                    showToast(txt('qbe_toastpicksemester'));
                }
            });
        }

    // Populate (or clear) the semester dropdown based on the selected root category.
    // Reads QB.categoryTree so no server round-trip is needed.
    /**
     * Populate semester dropdown.
     * @param {number} rootId
     */
        function populateSemesterDropdown(rootId) {
            var $sem = $('#qb-semester-select');
            fill($sem, el('option', {value: '0'}, '\u2014 ' + txt('qbe_selectsemester') + ' \u2014'));
            if (!rootId) {
                $sem.prop('disabled', true);
                return;
            }
            var children = QB.categoryTree.filter(function(c) {
                return c.parent === rootId;
            });
            if (!children.length) {
                $sem.prop('disabled', true);
                return;
            }
            children.forEach(function(c) {
                $sem[0].appendChild(el('option', {value: c.id}, c.name));
            });
            $sem.prop('disabled', false);
        }

    /**
     * Map all courses.
     */
        function mapAllCourses() {
            var mapped = 0;
            QB.currentUnits.forEach(function(unit) {
                var course = findCourseForUnit(unit.unitcode);
                if (course && course.id !== unit.courseid) {
                    unit.courseid = course.id;
                // Update the DOM dropdown too
                    var $sel = $('.qb-course-sel[data-unitcode="' + unit.unitcode + '"]');
                    if ($sel.length) {
                        $sel.val(course.id);
                        $sel.closest('.qb-unit-course').addClass('linked').removeClass('unlinked');
                    }
                } else if (!course && QB.semesterid && unit.courseid > 0) {
                // STALE-LINK-CLEAR (v5.9.256): when a semester IS selected and this unit
                // has no course in that semester, clear the stale link from the previous
                // semester. Without this, switching semesters leaves old courseids in place
                // and mapAllCourses() never reduces the linked count below its initial value.
                    unit.courseid = 0;
                    unit.variants = [];
                    var $clr = $('.qb-course-sel[data-unitcode="' + unit.unitcode + '"]');
                    if ($clr.length) {
                        $clr.val(0);
                        $clr.closest('.qb-unit-course').removeClass('linked').addClass('unlinked');
                    }
                }
                if (unit.courseid > 0) {
                    mapped++;
                }

            // QB-VARIANTS: auto-populate all other courses in the semester that share
            // this unit code. They are stored in unit.variants so the reconciler watches
            // all of them, not just the primary linked course.
                if (QB.semesterid) {
                    var uc = unit.unitcode.toUpperCase();
                    var semid = QB.semesterid;
                    var mapEntries = QB.unitCodeMap[uc] || [];
                    unit.variants = mapEntries
                    .filter(function(e) {
                        return e.category === semid && e.id !== unit.courseid;
                    })
                    .map(function(e) {
                        return e.id;
                    });
                }
            });

            return mapped;
        }

    /**
     * Find course for unit.
     * @param {string} unitcode
     */
        function findCourseForUnit(unitcode) {
            var semid = QB.semesterid || 0;
            var uc = unitcode.toUpperCase();

        // ── PRIMARY: SQL-derived unit-code map (PHP regex on idnumber+shortname+fullname) ──
        // Direct O(1) dictionary lookup — no string guessing, no fuzzy false-positives.
        // PHP extracts unit codes from every course in the category subtree before sending
        // data to the browser, so this map is authoritative and complete.
            var mapEntries = QB.unitCodeMap[uc];
            if (mapEntries && mapEntries.length) {
                var chosen = null;
                if (semid) {
                // Exact semester match only — no fallbacks of any kind.
                // If the course isn't in the selected semester folder, show "-- Not linked --"
                // and let the admin link it manually.  All previous cross-package and
                // cross-semester fallbacks caused incorrect auto-links and have been removed
                // (v5.9.271).  A unit that genuinely lives in the selected semester will be
                // found here; anything else is left unlinked.
                    for (var mi = 0; mi < mapEntries.length; mi++) {
                        if (mapEntries[mi].category === semid) {
                            chosen = mapEntries[mi]; break;
                        }
                    }
                    if (!chosen) {
                        return null;
                    }
                } else {
                // No semester selected — nothing to match against.
                    return null;
                }
            // Resolve to the full course object from QB.courses (needed for id, shortname, etc.)
                var resolved = QB.courses.find(function(c) {
                    return c.id === chosen.id;
                });
                if (resolved) {
                    return resolved;
                }
            }

        // No map entry for this unit at all — no course has this unit code in name/idnumber.
            return null;
        }

    // Bulk-fill nominal hours for all current units from TGA data, then auto-sum total hours
    /**
     * Bulk fill nominal hours.
     */
        function bulkFillNominalHours() {
            QB.currentUnits.forEach(function(unit) {
                if (!unit.nominalhours) {
                    var tu = QB.tgaUnits.find(function(t) {
                        return t.unitcode === unit.unitcode;
                    });
                    if (tu && tu.nominalhours) {
                        unit.nominalhours = tu.nominalhours;
                    }
                }
            });
            recomputeNominalTotal();
        }

    // NOMINAL HOURS PHASE 2 (v5.9.421): recompute and paint the qualification total
    // from the per-unit hours currently held in QB.currentUnits.
    /**
     * Recompute nominal total.
     */
        function recomputeNominalTotal() {
            var total = QB.currentUnits.reduce(function(s, u) {
                return s + (parseInt(u.nominalhours, 10) || 0);
            }, 0);
            if (total > 0) {
                QB.nominalhours = total;
                $('#qb-nominalhours-input').val(total);
            }
            return total;
        }

    // NOMINAL HOURS PHASE 2 (v5.9.421): training.gov.au does not publish nominal hours,
    // so for any unit whose hours are still 0 we resolve them from the plugin's own
    // authoritative reference table via one batched request, roll the total up, and
    // repaint. Runs at most once per unit-set unless forced (e.g. after adding units).
    /**
     * Fill nominal hours from registry.
     * @param {boolean} force
     * @param {Function} done
     */
        function fillNominalHoursFromRegistry(force, done) {
            if (!QB.endpointNominal) {
                if (done) {
                    done();
                } return;
            }
            if (QB.nominalFilled && !force) {
                if (done) {
                    done();
                } return;
            }
            var missing = QB.currentUnits.filter(function(u) {
                return !(parseInt(u.nominalhours, 10) > 0) && u.unitcode;
            }).map(function(u) {
                return u.unitcode;
            });
        // Nothing to resolve — still mark done and make sure the total reflects reality.
            if (!missing.length) {
                QB.nominalFilled = true;
                recomputeNominalTotal();
                if (done) {
                    done();
                }
                return;
            }
            var codes = missing.filter(function(c, i, a) {
                return a.indexOf(c) === i;
            }).join(',');
            QB.nominalFilled = true; // Set immediately so a concurrent render can't double-fire
            var finish = function() {
                QB.nominalFilled = true;
                recomputeNominalTotal();
                if (typeof renderComplianceDashboard === 'function') {
                    renderComplianceDashboard();
                }
                if (done) {
                    done();
                }
            };
            ajax.call([{
            methodname: QB.endpointNominal,
            args: {action: '', args: JSON.stringify({codes: codes})}
            }])[0].then(function(r) {
                var resp = JSON.parse(r.result);
                if (resp && resp.success && resp.hours) {
                    QB.currentUnits.forEach(function(u) {
                        if (!(parseInt(u.nominalhours, 10) > 0) && resp.hours[u.unitcode]) {
                            u.nominalhours = parseInt(resp.hours[u.unitcode].nominalHours, 10) || 0;
                        }
                    });
                }
                finish();
                return resp;
            }).catch(finish);
        }

    /**
     * Render packaging rules.
     */
    // ===== PACKAGING RULES =====
    /**
     * Render packaging rules.
     */
        function renderPackagingRules() {
            if (!QB.totalRequired && !QB.rulesText.length && !QB.pointsRequired) {
                $('#qb-rules-card').hide(); return;
            }
            var parts = [];
            if (QB.totalRequired) {
                parts.push(el('strong', null, txt('qbe_totalunits', QB.totalRequired)));
            }
            if (QB.coreRequired) {
                parts.push([txt('qbe_corelabel') + ' ', el('strong', null, String(QB.coreRequired))]);
            }
            if (QB.electiveReq) {
                parts.push([txt('qbe_electivelabel') + ' ', el('strong', null, String(QB.electiveReq))]);
            }
            if (QB.pointsSystem && QB.pointsRequired) {
                parts.push(el('span', {'class': 'qb-points-tag'}, '\u2605 ' + txt('qbe_creditpointsrequired', QB.pointsRequired)));
            }
            var summary = joinParts(parts, ' \u00A0|\u00A0 ');
        // Show group rules inline
            var grpKeys = Object.keys(QB.groupRules).sort();
            if (grpKeys.length) {
                var groupText = grpKeys.map(function(g) {
                    var r = QB.groupRules[g];
                    return txt('qbe_grouplabel', g) + ': ' + requirementLabel(r.min || 0, r.max || 999);
                }).join(' \u00A0|\u00A0 ');
                summary.push(el('br'));
                summary.push(el('small', {'class': 'text-muted'}, txt('qbe_groupsprefix') + ' ' + groupText));
            }
            var content = [];
            if (summary.length) {
                content.push(el('div', {'class': 'qb-rules-summary'}, summary));
            }
            if (QB.rulesText.length) {
                content.push(el('ul', null, QB.rulesText.filter(function(line) {
                    return line.trim();
                }).map(function(line) {
                    return el('li', null, line);
                })));
            }
            fill('#qb-rules-content', content);
            $('#qb-rules-card').show();
        }

    // ===== COMPLIANCE DASHBOARD =====
    /**
     * Show compliance card.
     */
        function showComplianceCard() {
            $('#qb-compliance-card').show();
        }

    /**
     * Get compliance.
     */
        function getCompliance() {
            var coreUnits = QB.currentUnits.filter(function(u) {
                return u.unittype === 'core';
            });
            var elecUnits = QB.currentUnits.filter(function(u) {
                return u.unittype !== 'core';
            });
            var total = QB.currentUnits.length;
            var linked = QB.currentUnits.filter(function(u) {
                return u.courseid > 0;
            }).length;
            var hours = QB.currentUnits.reduce(function(s, u) {
                return s + (u.nominalhours || 0);
            }, 0);
            var groups = {};
            elecUnits.forEach(function(u) {
                if (u.electivegroup) {
                    groups[u.electivegroup] = (groups[u.electivegroup] || 0) + 1;
                }
            });

        // Credit points: resolve from TGA unit data first (authoritative), fall back to stored value.
        // Break down into core vs elective so the dashboard can show both totals.
            var totalPoints = 0,
                corePoints = 0,
                electivePoints = 0;
            if (QB.pointsSystem) {
                QB.currentUnits.forEach(function(u) {
                    var tu = QB.tgaUnits.find(function(t) {
                        return t.unitcode === u.unitcode;
                    });
                    var pts = (tu && tu.creditpoints) ? tu.creditpoints : (u.creditpoints || 0);
                    totalPoints += pts;
                    if (u.unittype === 'core') {
                        corePoints += pts;
                    } else {
                        electivePoints += pts;
                    }
                });
            }

        // Per-type Moodle link counts (used by compound dashboard cards).
            var coreLinked = coreUnits.filter(function(u) {
                return u.courseid > 0;
            }).length;
            var elecLinked = elecUnits.filter(function(u) {
                return u.courseid > 0;
            }).length;

            return {
            coreUnits: coreUnits, elecUnits: elecUnits,
            total: total, linked: linked, hours: hours, groups: groups,
            coreLinked: coreLinked, elecLinked: elecLinked,
            totalPoints: totalPoints, corePoints: corePoints, electivePoints: electivePoints,
            };
        }

    /**
     * Parse packaging-rule text pasted by the admin and return { total, core, elective }.
     * Handles both bullet-point and prose formats from training.gov.au.
     * @param {string} text
     */
        function parseQprText(text) {
            var result = {total: 0, core: 0, elective: 0};
        // "A total of 18 units of competency" / "18 units of competency"
            var tm = text.match(/(?:total\s+of\s+)?(\d+)\s+units?\s+of\s+competency/i)
               || text.match(/total\s+of\s+(\d+)\s+units?/i)
               || text.match(/comprising\s+a\s+total\s+of\s+(\d+)/i);
            if (tm) {
                result.total = parseInt(tm[1], 10);
            }
        // "15 core units" / "10 core units listed below"
            var cm = text.match(/(\d+)\s+core\s+units?/i);
            if (cm) {
                result.core = parseInt(cm[1], 10);
            }
        // "3 general elective units" / "2 elective units"
            var em = text.match(/(\d+)\s+(?:general\s+)?elective\s+units?/i);
            if (em) {
                result.elective = parseInt(em[1], 10);
            }
        // Derive missing values from the two we have
            if (result.total && result.core && !result.elective) {
                result.elective = result.total - result.core;
            }
            if (result.total && result.elective && !result.core) {
                result.core = result.total - result.elective;
            }
            if (!result.total && result.core && result.elective) {
                result.total = result.core + result.elective;
            }
            return result;
        }

    /**
     * Render compliance dashboard.
     */
        function renderComplianceDashboard() {
            var c = getCompliance();
            var nodes = [];

        // QPR PASTE BOX — shown when TGA couldn't return structured packaging rule counts.
        // This can happen when a qualification's packagingInformation is null in TGA's REST API.
        // The admin pastes the text from training.gov.au and we parse it client-side.
        // Show on: (a) after a TGA load that returned no counts, (b) page load with a saved
        // record that has totalunits=0 but already has units in the builder.
            var needsPasteBox = QB.totalRequired === 0 && !QB.pointsSystem &&
            (QB.tgaLoaded || (QB.currentUnits.length > 0 && QB.coreRequired === 0));
            if (needsPasteBox) {
                var tgaLink = QB.code
                    ? 'https://training.gov.au/Training/Details/' + encodeURIComponent(QB.code)
                    : 'https://training.gov.au';
                nodes.push(el('div', {'class': 'qb-qpr-paste', id: 'qb-qpr-paste-box'}, [
                    el('span', {'class': 'qb-qpr-paste-icon'}, '\u26A0\uFE0F'),
                    el('div', {'class': 'qb-qpr-paste-body'}, [
                        el('strong', null, txt('qbe_rulesnotfound')),
                        ' \u2014 ' + txt('qbe_rulesnotfounddesc', QB.code || txt('qbe_thisqualification')) + ' ',
                        el('a', {href: tgaLink, target: '_blank', rel: 'noopener'}, 'training.gov.au'),
                        ' ' + txt('qbe_rulesnotfoundsteps'),
                        el('textarea', {id: 'qb-qpr-paste-text', 'class': 'qb-qpr-paste-textarea form-control',
                            placeholder: txt('qbe_pasteplaceholder'), rows: '4'}),
                        el('button', {type: 'button', id: 'qb-qpr-parse-btn',
                            'class': 'btn btn-sm btn-warning qb-qpr-parse-btn'}, txt('qbe_parserules')),
                        el('span', {id: 'qb-qpr-parse-result', 'class': 'qb-qpr-parse-result'})
                    ])
                ]));
            }

        // Core card: primary metric is Moodle linking — the whole page is about linking
        // units to Moodle courses, not counting ticked checkboxes.
        // Value: "X / Y linked" where X = linked to Moodle, Y = required by packaging rules.
            if (QB.coreRequired > 0) {
                var cSt = tri(c.coreLinked >= QB.coreRequired, c.coreLinked > 0);
                nodes.push(statusCard(cSt, triIcon(cSt), txt('qbe_coreunits'),
                    txt('qbe_linkedofrequired', {linked: c.coreLinked, required: QB.coreRequired})));
            }

        // Group cards  -  all groups present in either groupRules or currentUnits
            var allGroups = {};
            Object.keys(QB.groupRules).forEach(function(g) {
                allGroups[g] = true;
            });
            c.elecUnits.forEach(function(u) {
                if (u.electivegroup) {
                    allGroups[u.electivegroup] = true;
                }
            });
            Object.keys(allGroups).sort().forEach(function(grp) {
                var rule = QB.groupRules[grp] || {};
                var cnt = c.groups[grp] || 0;
                var min = rule.min || 0;
                var max = rule.max || 999;
                var pass = min === 0 ? true : (cnt >= min && cnt <= max);
                var warn = min > 0 && cnt > 0 && cnt < min;
                var st = pass ? 'pass' : (warn ? 'warn' : 'fail');
                var value = min > 0
                    ? txt('qbe_selectedwithreq', {count: cnt, req: requirementLabel(min, max)})
                    : txt('qbe_selectedcount', cnt);
                nodes.push(statusCard(st, triIcon(st), txt('qbe_grouplabel', grp), value));
            });

        // Elective card: same philosophy as Core — show linked/required as primary metric.
            if (QB.electiveReq > 0 && Object.keys(QB.groupRules).length === 0) {
                var eSt = tri(c.elecLinked >= QB.electiveReq, c.elecLinked > 0);
                nodes.push(statusCard(eSt, triIcon(eSt), txt('qbe_electiveunits'),
                    txt('qbe_linkedofrequired', {linked: c.elecLinked, required: QB.electiveReq})));
            }

        // Credit points cards (engineering/metalwork points-based qualifications)
            if (QB.pointsSystem && QB.pointsRequired > 0) {
            // Core points  -  show pass/fail if threshold is known, otherwise informational
                if (c.coreUnits.length > 0) {
                    if (QB.corePointsRequired > 0) {
                        var cpSt = tri(c.corePoints >= QB.corePointsRequired, c.corePoints > 0);
                        nodes.push(statusCard(cpSt, cpSt === 'pass' ? '\u2605' : triIcon(cpSt), txt('qbe_corepoints'),
                            txt('qbe_pointsofrequired', {points: c.corePoints, required: QB.corePointsRequired})));
                    } else {
                        nodes.push(statusCard('info', '\u2605', txt('qbe_corepoints'), txt('qbe_pointsselected', c.corePoints)));
                    }
                }
            // Elective points  -  show pass/fail if threshold is known, otherwise informational
                if (c.elecUnits.length > 0) {
                    if (QB.electivePointsRequired > 0) {
                        var epSt = tri(c.electivePoints >= QB.electivePointsRequired, c.electivePoints > 0);
                        nodes.push(statusCard(epSt, epSt === 'pass' ? '\u2606' : triIcon(epSt), txt('qbe_electivepoints'),
                            txt('qbe_pointsofrequired', {points: c.electivePoints, required: QB.electivePointsRequired})));
                    } else {
                        nodes.push(statusCard('info', '\u2606', txt('qbe_electivepoints'),
                            txt('qbe_pointsselected', c.electivePoints)));
                    }
                }
            // Total points vs required
                var tpSt = tri(c.totalPoints >= QB.pointsRequired, c.totalPoints > 0);
                nodes.push(statusCard(tpSt, tpSt === 'pass' ? '\u2605' : triIcon(tpSt), txt('qbe_totalpoints'),
                    txt('qbe_pointsofrequired', {points: c.totalPoints, required: QB.pointsRequired})));
            }

        // Total Units card: shows LINKED/required — "how many units are fully set up in Moodle?"
        // Uses c.linked (Moodle-linked count), matching the Core and Elective cards, so
        // auto-added core units do not read as done before they are linked.
            if (QB.totalRequired > 0) {
                var totSt = tri(c.linked >= QB.totalRequired, c.linked > 0);
                nodes.push(statusCard(totSt, triIcon(totSt), txt('qbe_totalunitscard'),
                    txt('qbe_linkedofrequired', {linked: c.linked, required: QB.totalRequired})));
            }

        // Nominal hours info (NOMINAL HOURS PHASE 2, v5.9.421). Show the rolled-up
        // qualification total; flag any units still without an authoritative value so
        // the admin knows the total is incomplete (and can import the NCVER dataset or
        // enter the value on the unit). The total feeds NAT reporting and the TAS.
            var nhMissing = QB.currentUnits.filter(function(u) {
                return u.unitcode && !(parseInt(u.nominalhours, 10) > 0);
            }).length;
            if (c.hours > 0 || QB.currentUnits.length > 0) {
                var nhVal = txt('qbe_hourstotal', c.hours);
                if (nhMissing > 0) {
                    nhVal += ' \u2014 ' + (nhMissing === 1 ? txt('qbe_onemissinghours') : txt('qbe_nmissinghours', nhMissing));
                }
                nodes.push(statusCard(nhMissing > 0 ? 'warn' : 'info', '\uD83D\uDD50', txt('qbe_nominalhours'), nhVal));
            }
        // If any unit still lacks hours and we haven't resolved this unit-set yet,
        // kick off one batched authoritative lookup, then repaint.
            if (nhMissing > 0 && !QB.nominalFilled && QB.endpointNominal) {
                setTimeout(function() {
                    fillNominalHoursFromRegistry(false, renderComplianceDashboard);
                }, 0);
            }

        // -- Auto-suggest missing units --
            if (QB.tgaLoaded && QB.tgaUnits.length > 0) {
                var suggestions = [];
            // Check each group for shortfalls
                Object.keys(QB.groupRules).sort().forEach(function(grp) {
                    var rule = QB.groupRules[grp]; var min = rule.min || 0;
                    var cnt = c.groups[grp] || 0;
                    var shortfall = min - cnt;
                    if (shortfall > 0) {
                    // Find TGA units in this group that are not selected
                        var available = QB.tgaUnits.filter(function(u) {
                            return u.electivegroup === grp && !QB.currentUnits.find(function(cu) {
                                return cu.unitcode === u.unitcode;
                            });
                        });
                    // Suggest exactly the shortfall (no extra row).
                        available.slice(0, shortfall).forEach(function(u) {
                            suggestions.push({grp: grp, unit: u,
                                reason: txt('qbe_needmoreingroup', {count: shortfall, group: grp})});
                        });
                    }
                });
            // Check core shortfall
                if (QB.coreRequired > 0 && c.coreUnits.length < QB.coreRequired) {
                    var missingCore = QB.tgaUnits.filter(function(u) {
                        return u.iscore && !QB.currentUnits.find(function(cu) {
                            return cu.unitcode === u.unitcode;
                        });
                    });
                    missingCore.slice(0, 3).forEach(function(u) {
                        suggestions.push({grp: txt('qbe_core'), unit: u, reason: txt('qbe_corenotadded')});
                    });
                }
                if (suggestions.length > 0) {
                    nodes.push(el('div', {'class': 'qb-autofix'}, [
                        el('div', {'class': 'qb-autofix-title'}, '\uD83D\uDCA1 ' + txt('qbe_suggestedunits'))
                    ].concat(suggestions.slice(0, 8).map(function(s) {
                        return el('div', {'class': 'qb-autofix-item'}, [
                            el('span', {'class': 'qb-badge qb-badge-group qb-autofix-group'}, s.grp),
                            el('span', {'class': 'qb-unit-code'}, s.unit.unitcode),
                            el('span', {'class': 'qb-unit-name'}, s.unit.unitname),
                            el('span', {'class': 'text-muted qb-autofix-reason'}, s.reason)
                        ]);
                    }))));
                }
            }

        // === Overall QPR banner ===
        // Show whenever packaging rules are known  -  either from DB (totalRequired) or a points system.
            if (QB.totalRequired > 0 || QB.pointsSystem) {
                var qprFail = false;
                if (QB.coreRequired > 0 && c.coreUnits.length < QB.coreRequired) {
                    qprFail = true;
                }
                if (QB.totalRequired > 0 && !QB.pointsSystem && c.total < QB.totalRequired) {
                    qprFail = true;
                }
                if (QB.electiveReq > 0 && Object.keys(QB.groupRules).length === 0 && c.elecUnits.length < QB.electiveReq) {
                    qprFail = true;
                }
            // Collect engine errors so they can be shown to the user (not just qprFail flag)
                var engineErrors = [];
            // Group-based engine
                if (Object.keys(QB.groupRules).length > 0) {
                    var vqResult = validateQualification(QB.currentUnits, {groups: QB.groupRules});
                    if (!vqResult.valid) {
                        qprFail = true;
                        engineErrors = engineErrors.concat(vqResult.errors || []);
                    }
                }
            // Safety-net: when TGA is loaded and the unit pool contains elective units,
            // but the user has selected zero electives, the qualification cannot be compliant.
                if (QB.tgaLoaded && !QB.pointsSystem && Object.keys(QB.groupRules).length === 0) {
                    var tgaElecPoolCount = QB.tgaUnits.filter(function(u) {
                        return !u.iscore;
                    }).length;
                    if (tgaElecPoolCount > 0 && c.elecUnits.length === 0) {
                        qprFail = true;
                        engineErrors.push(tgaElecPoolCount === 1
                            ? txt('qbe_noelectivesone')
                            : txt('qbe_noelectivesmany', tgaElecPoolCount));
                    }
                }
            // Points-based engine
                if (QB.pointsSystem && QB.pointsRequired > 0) {
                    var eqResult = evaluateQualification(QB.currentUnits, {
                    totalRequired:    QB.pointsRequired,
                    coreRequired:     QB.corePointsRequired || 0,
                    electiveRequired: QB.electivePointsRequired || 0,
                    });
                    if (!eqResult.valid) {
                        qprFail = true;
                        engineErrors = engineErrors.concat(eqResult.errors || []);
                    }
                }
                var linkOk = c.total > 0 && c.linked === c.total;
                var banner = [];
                if (!qprFail && linkOk) {
                    banner.push(el('div', {'class': 'qb-qpr-banner pass'}, '\u2713 ' + txt('qbe_qprcompliant')));
                } else if (!qprFail) {
                // Packaging rules met but some units still unlinked — show AMBER, not green.
                    var unlinkedN = c.total - c.linked;
                    banner.push(el('div', {'class': 'qb-qpr-banner warn'}, '\u26A0 ' +
                        (unlinkedN === 1 ? txt('qbe_rulesmetone') : txt('qbe_rulesmetmany', unlinkedN))));
                } else {
                    banner.push(el('div', {'class': 'qb-qpr-banner fail'}, '\u2717 ' + txt('qbe_notcompliant')));
                    if (engineErrors.length > 0) {
                        banner.push(el('div', {'class': 'qb-engine-errors'}, engineErrors.map(function(e) {
                            return el('div', {'class': 'qb-engine-error-item'}, '\u2717 ' + e);
                        })));
                    }
                }
                nodes = banner.concat(nodes);
            }

            fill('#qb-compliance-cards', nodes.length ? nodes : el('span', {'class': 'text-muted'}, txt('qbe_loadtgatosee')));
        }

    /**
     * Status card.
     * @param {Array} cls
     * @param {*} icon
     * @param {string} label
     * @param {*} value
     * @param {*} sub
     */
        function statusCard(cls, icon, label, value, sub) {
            return el('div', {'class': 'qb-status-card ' + cls}, [
                el('div', {'class': 'qb-status-icon'}, icon),
                el('div', null, [
                    el('div', {'class': 'qb-status-label'}, label),
                    el('div', {'class': 'qb-status-value'}, value),
                    sub ? el('div', {'class': 'qb-status-sub'}, sub) : null
                ])
            ]);
        }

    /**
     * Pass, warn or fail from two tests.
     * @param {boolean} ok Requirement met.
     * @param {boolean} some Some progress made.
     * @return {string}
     */
        function tri(ok, some) {
            return ok ? 'pass' : (some ? 'warn' : 'fail');
        }

    /**
     * Icon for a pass, warn or fail state.
     * @param {string} state
     * @return {string}
     */
        function triIcon(state) {
            return state === 'pass' ? '\u2713' : (state === 'warn' ? '\u26A0' : '\u2717');
        }

    /**
     * Requirement label for a group rule: "1 unit only", "Min 2, max 4" or "optional".
     * @param {number} min
     * @param {number} max
     * @return {string}
     */
        function requirementLabel(min, max) {
            if (min > 0 && min === max && max < 999) {
                return min === 1 ? txt('qbe_req1only') : txt('qbe_reqnonly', min);
            }
            if (min > 0) {
                return max < 999 ? txt('qbe_reqminmax', {min: min, max: max}) : txt('qbe_reqmin', min);
            }
            return txt('qbe_optional');
        }

    /**
     * Join node lists with a text separator.
     * @param {Array} parts
     * @param {string} separator
     * @return {Array}
     */
        function joinParts(parts, separator) {
            var out = [];
            parts.forEach(function(p, i) {
                if (i > 0) {
                    out.push(separator);
                }
                out.push(p);
            });
            return out;
        }

    // Section-header pill showing Moodle link count ("X / Y linked") for core sections.
    // Separate from statusPill() which shows selected/checkbox count for group/elective pools.
    /**
     * Linked pill.
     * @param {*} linked
     * @param {*} required
     */
        function linkedPill(linked, required) {
            if (required === 0) {
                return linked > 0 ? txt('qbe_nlinked', linked) : '';
            }
            var st = tri(linked >= required, linked > 0);
            return el('span', {'class': PILLCLASS[st]}, triIcon(st) + ' ' +
                txt('qbe_linkedofrequired', {linked: linked, required: required}));
        }

    // ===== UNIT BUILDER =====
    /**
     * FIX-QB-MOODLE-ORDER (v5.9.272): Sort QB.tgaUnits in place so that the unit list
     * rendered by the Qualbuilder matches the top-to-bottom order of courses on the
     * Moodle "Manage course categories" page.
     *
     * Each linked unit's Moodle course carries a `sortorder` value (added to the PHP
     * web-service response in this version).  Units are sorted ascending by that value.
     * Units not yet linked to any course (sortorder unknown) go to the END of their
     * section so they don't displace matched units.
     *
     * Only fires when TGA is loaded and courses are available; safe to call multiple
     * times (idempotent — same input always produces same output).
     */
        function sortTgaUnitsByMoodleOrder() {
            if (!QB.tgaLoaded || !QB.courses.length) {
                return;
            }
        // Build a sortorder map: unitcode → course.sortorder (from the linked course).
            var orderMap = {};
            QB.currentUnits.forEach(function(cu) {
                if (cu.courseid > 0) {
                    var course = QB.courses.find(function(c) {
                        return c.id === cu.courseid;
                    });
                    if (course && (course.sortorder !== null && course.sortorder !== undefined)) {
                        orderMap[cu.unitcode] = course.sortorder;
                    }
                }
            });
            QB.tgaUnits.sort(function(a, b) {
                var sa = ((orderMap[a.unitcode] !== null && orderMap[a.unitcode] !== undefined)) ? orderMap[a.unitcode] : 999999999;
                var sb = ((orderMap[b.unitcode] !== null && orderMap[b.unitcode] !== undefined)) ? orderMap[b.unitcode] : 999999999;
                return sa - sb;
            });
        }

    /**
     * Render unit builder.
     */
        function renderUnitBuilder() {
            var nodes = [];
        // Sort TGA units to match Moodle course order before rendering.
            sortTgaUnitsByMoodleOrder();
        // Reset manual-group mode; re-set below if applicable (no TGA unit-level group data).
            QB.manualGroupMode = false;
            QB.groupRuleKeys = [];

        // Group TGA units
            var tgaCore = QB.tgaUnits.filter(function(u) {
                return u.iscore;
            });
            var tgaElec = QB.tgaUnits.filter(function(u) {
                return !u.iscore;
            });
            var tgaGroups = {};
            tgaElec.forEach(function(u) {
                var g = u.electivegroup || '';
                if (!tgaGroups[g]) {
                    tgaGroups[g] = [];
                }
                tgaGroups[g].push(u);
            });

        // If no TGA loaded but we have existing units, show them
            var showRawExisting = !QB.tgaLoaded && QB.currentUnits.length > 0;

        // QB-VARIANTS info banner — shown when a semester is selected and at least one
        // unit has a primary course linked.  Dismissed once per session via sessionStorage.
            var hasLinked = QB.currentUnits.some(function(u) {
                return u.courseid > 0;
            });
            if (QB.semesterid && hasLinked) {
                var dismissed = false;
                try {
                    dismissed = sessionStorage.getItem('qb_variants_info_dismissed') === '1';
                } catch (e) {
                // Storage may be unavailable (private mode); treat as not dismissed.
                }
                if (!dismissed) {
                    nodes.push(el('div', {'class': 'qb-variants-info'}, [
                        el('span', {'class': 'qb-variants-info-icon'}, '\u2139\uFE0F'),
                        el('div', {'class': 'qb-variants-info-body'}, [
                            el('strong', null, txt('qbe_variantstitle')),
                            el('button', {type: 'button', 'class': 'qb-variants-info-dismiss', title: txt('qbe_dismiss'),
                                'aria-label': txt('qbe_dismiss')}, '\u00D7'),
                            el('br'), txt('qbe_variantshow'),
                            el('br'), el('strong', null, txt('qbe_variantswhy')), ' ', txt('qbe_variantswhydesc'),
                            el('br'), el('strong', null, txt('qbe_variantsexample')), ' ', txt('qbe_variantsexampledesc')
                        ])
                    ]));
                }
            }

            if (showRawExisting) {
                nodes = nodes.concat(renderExistingUnitsSection());
            } else {
            // === CORE UNITS ===
                var coreRows = [];
                if (tgaCore.length > 0) {
                    tgaCore.forEach(function(tu) {
                        var existing = QB.currentUnits.find(function(u) {
                            return u.unitcode === tu.unitcode;
                        });
                        coreRows.push(unitRow(tu.unitcode, tu.unitname, 'core', '', tu.nominalhours, existing ? existing.courseid : 0, true, true, false, tu.creditpoints || 0));
                    });
                } else {
                    var existingCore = QB.currentUnits.filter(function(u) {
                        return u.unittype === 'core';
                    });
                    if (existingCore.length > 0) {
                        existingCore.forEach(function(u) {
                            coreRows.push(unitRow(u.unitcode, u.unitname, 'core', '', u.nominalhours, u.courseid, true, true, false, u.creditpoints || 0));
                        });
                    } else {
                        coreRows.push(el('div', {'class': 'qb-empty-section'}, txt('qbe_nocoreyet')));
                    }
                }
                var coreTitle = [txt('qbe_coreunits')];
                if (QB.coreRequired > 0) {
                    coreTitle.push(' ', el('small', {'class': 'text-muted'}, txt('qbe_allrequired', QB.coreRequired)));
                }
                var coreLinkedForPill = QB.currentUnits.filter(function(u) {
                    return u.unittype === 'core' && u.courseid > 0;
                }).length;
                nodes.push(section('CORE', coreTitle, tgaCore.length > 0 ? linkedPill(coreLinkedForPill, QB.coreRequired) : '', 'core', coreRows));

            // === ELECTIVE GROUPS (A through Y and beyond) ===
                Object.keys(tgaGroups).filter(function(g) {
                    return g !== '';
                }).sort().forEach(function(grp) {
                    var rule = QB.groupRules[grp] || {};
                    var units = tgaGroups[grp];
                    var selectedCount = QB.currentUnits.filter(function(u) {
                        return u.unittype !== 'core' && u.electivegroup === grp;
                    }).length;
                    var min = rule.min || 0;
                    var max = rule.max || 999;
                    var rows = units.map(function(tu) {
                        var existing = QB.currentUnits.find(function(u) {
                            return u.unitcode === tu.unitcode;
                        });
                        return unitRow(tu.unitcode, tu.unitname, 'elective', grp, tu.nominalhours, existing ? existing.courseid : 0, !!existing, false, false, tu.creditpoints || 0);
                    });
                    nodes.push(section('GROUP', groupTitle(grp, min, max), statusPill(selectedCount, min, min === 0), grp, rows));
                });

            // === GENERAL ELECTIVES (no group code) ===
                if (tgaGroups[''] && tgaGroups[''].length > 0) {
                // Check if the packaging rules define groups but the TGA API returned no group
                // assignments on individual units (common for Cert II and some older qualifications).
                    var hasGroupRules = QB.groupRules && Object.keys(QB.groupRules).length > 0;
                    var hasTaggedGroups = Object.keys(tgaGroups).filter(function(g) {
                        return g !== '';
                    }).length > 0;
                // FIX-QB-MANUAL-GROUP: expose flags so unitRow can render group assignment dropdowns.
                    QB.manualGroupMode = hasGroupRules && !hasTaggedGroups;
                    QB.groupRuleKeys = hasGroupRules ? Object.keys(QB.groupRules).sort() : [];
                    var genRows = [];
                    if (hasGroupRules && !hasTaggedGroups) {
                        genRows.push(el('div', {'class': 'alert alert-info qb-group-notice'}, [
                            el('strong', null, txt('qbe_note')), ' ',
                            txt('qbe_groupnotice', Object.keys(QB.groupRules).sort().join(', ')), ' ',
                            el('a', {href: 'https://training.gov.au', target: '_blank', rel: 'noopener'}, 'training.gov.au'),
                            ' ' + txt('qbe_groupnoticeend')
                        ]));
                    }
                    tgaGroups[''].forEach(function(tu) {
                        var existing = QB.currentUnits.find(function(u) {
                            return u.unitcode === tu.unitcode;
                        });
                        genRows.push(unitRow(tu.unitcode, tu.unitname, 'elective', '', tu.nominalhours, existing ? existing.courseid : 0, !!existing, false, false, tu.creditpoints || 0));
                    });
                    var genSel = QB.currentUnits.filter(function(u) {
                        return u.unittype !== 'core' && u.unittype !== 'imported' && !u.electivegroup;
                    }).length;
                // FIX-QB-SECTION-PILL: show '' (not '0 selected') when nothing is checked yet.
                    nodes.push(section('ELECTIVE', txt('qbe_generalelectives'), genSel > 0 ? txt('qbe_selectedcount', genSel) : '', 'elective', genRows));
                }
            }

        // === IMPORTED UNITS ===
            var importedUnits = QB.currentUnits.filter(function(u) {
                return u.unittype === 'imported';
            });
            var importedRows = importedUnits.map(function(u) {
                return unitRow(u.unitcode, u.unitname, 'imported', '', u.nominalhours, u.courseid, true, false, true, u.creditpoints || 0);
            });
            var addForm = el('div', {'class': 'qb-add-imported-form', id: 'qb-add-imported-form'}, [
                el('div', {'class': 'qb-form-row'}, [
                    el('div', {'class': 'qb-form-group'}, [
                        el('label', {'for': 'qb-imp-code'}, txt('qbe_unitcode')),
                        el('input', {type: 'text', id: 'qb-imp-code', 'class': 'form-control form-control-sm qb-input-code',
                            placeholder: txt('qbe_unitcodeplaceholder')})
                    ]),
                    el('div', {'class': 'qb-form-group qb-grow'}, [
                        el('label', {'for': 'qb-imp-name'}, txt('qbe_unitname')),
                        el('input', {type: 'text', id: 'qb-imp-name', 'class': 'form-control form-control-sm',
                            placeholder: txt('qbe_unitname')})
                    ]),
                    el('div', {'class': 'qb-form-group'}, [
                        el('label', {'for': 'qb-imp-hours'}, txt('qbe_hours')),
                        el('input', {type: 'number', id: 'qb-imp-hours', 'class': 'form-control form-control-sm qb-input-hours',
                            placeholder: '0', min: '0'})
                    ]),
                    el('div', {'class': 'qb-form-group qb-form-actions'}, [
                        el('button', {type: 'button', 'class': 'btn btn-success btn-sm', id: 'qb-imported-save-btn'}, txt('qbe_add')),
                        el('button', {type: 'button', 'class': 'btn btn-outline-secondary btn-sm', id: 'qb-imported-cancel-btn'},
                            txt('qbe_cancel'))
                    ])
                ])
            ]);
            var emptyNote = el('div', {'class': 'qb-empty-section', id: 'qb-imported-empty'}, txt('qbe_noimportedyet'));
            if (importedUnits.length) {
                emptyNote.hidden = true;
            }
            nodes.push(section('IMPORTED',
                [txt('qbe_importedunits'), ' ', el('small', {'class': 'text-muted'}, txt('qbe_importedunitsnote'))],
                importedUnits.length > 0 ? txt('qbe_nunits', importedUnits.length) : '', 'imported',
                importedRows.concat([emptyNote, addForm, el('div', {'class': 'qb-add-imported-wrap'},
                    el('button', {type: 'button', 'class': 'btn btn-outline-secondary btn-sm', id: 'qb-add-imported-btn'},
                        '+ ' + txt('qbe_addimported')))])));

        // === OTHER MOODLE COURSES ===
        // After all TGA sections, list every course in the selected semester whose unit code
        // is not in TGA for this qualification, so the RTO can tick it as an imported unit.
        // Courses already linked to a TGA unit are shown above and skipped here.
            if (QB.semesterid && QB.courses.length) {
                var tgaCodeSet = {};
                QB.tgaUnits.forEach(function(tu) {
                    tgaCodeSet[tu.unitcode.toUpperCase()] = true;
                });

                var moodleExtraRows = [];

                QB.courses.filter(function(c) {
                    return c.category === QB.semesterid;
                }).forEach(function(c) {
                // Collect all unit codes this course maps to.
                    var courseCodes = [];
                    Object.keys(QB.unitCodeMap).forEach(function(uc) {
                        if (QB.unitCodeMap[uc].some(function(e) {
                            return e.id === c.id;
                        })) {
                            courseCodes.push(uc);
                        }
                    });

                // If ANY code is in the TGA list the course is already shown above — skip.
                    if (courseCodes.some(function(uc) {
                        return tgaCodeSet[uc];
                    })) {
                        return;
                    }

                // No TGA code at all — "Other Moodle Courses".
                    var bestCode = courseCodes[0] || '';
                    var isSelected = !!QB.currentUnits.find(function(u) {
                        return u.courseid === c.id ||
                        (bestCode && u.unitcode.toUpperCase() === bestCode);
                    });
                    moodleExtraRows.push(unitRow(bestCode, c.fullname, 'imported', '', 0,
                    isSelected ? c.id : 0, isSelected, false, true, 0));
                });

                if (moodleExtraRows.length) {
                    nodes.push(section('',
                        [txt('qbe_othercourses'), ' ', el('small', {'class': 'text-muted'}, txt('qbe_othercoursesnote'))],
                        '', 'moodle-extra', moodleExtraRows));
                }
            }

            fill('#qb-unit-builder', nodes);
            applyUnitFilter();
            $('#qb-unit-search-bar').show();
        }

    /**
     * Title for an elective group section: "Group A" plus its requirement.
     * @param {string} grp
     * @param {number} min
     * @param {number} max
     * @return {Array}
     */
        function groupTitle(grp, min, max) {
            return [txt('qbe_grouplabel', grp), ' ', el('small', {'class': 'text-muted'}, requirementLabel(min, max))];
        }

    // ---------------------------------------------------------------
    // Live unit search + type filter
    // Runs after every renderUnitBuilder() call so the filter state
    // is preserved across TGA reloads, checkbox toggles, etc.
    // ---------------------------------------------------------------
        var _unitFilterTimer = null;

    /**
     * Apply unit filter.
     */
        function applyUnitFilter() {
            var term = ($('#qb-unit-search').val() || '').trim().toLowerCase();
            var type = $('#qb-unit-type-btns .qb-type-btn.active').data('type') || 'all';


        // Walk every section and hide/show rows, then hide empty sections.
            $('#qb-unit-builder .qb-section').each(function() {
                var $section = $(this);
                var sectionId = $section.attr('id') || '';
            // Imported section always visible regardless of type filter
                var isImported = sectionId === 'qb-section-imported';

                var sectionVisible = 0;

                $section.find('.qb-unit-row').each(function() {
                    var $row = $(this);
                    var code = ($row.data('unitcode') || '').toLowerCase();
                    var utype = ($row.data('unittype') || '').toLowerCase();
                    var $info = $row.find('.qb-unit-info');
                    var name = ($info.text() || '').toLowerCase();

                // Type filter
                    var typeOk = isImported || type === 'all'
                    || (type === 'core' && utype === 'core')
                    || (type === 'elective' && utype !== 'core');

                // Text match -- code starts-with wins, otherwise anywhere in code or name
                    var textOk = term === ''
                    || code.indexOf(term) === 0
                    || code.indexOf(term) !== -1
                    || name.indexOf(term) !== -1;

                    if (typeOk && textOk) {
                        $row.show();
                        sectionVisible++;
                    } else {
                        $row.hide();
                    }
                });

            // Hide/show the whole section block
                if (isImported) {
                    $section.show(); // Never hide imported
                } else {
                    $section.toggle(sectionVisible > 0);
                }
            });

        }

    /**
     * Render existing units section.
     */
        function renderExistingUnitsSection() {
        // Fallback: show existing units grouped by type when no TGA data loaded.
        // Groups A, B, C, etc. are rendered as separate sections to match the TGA-loaded view.
            var nodes = [];
            var coreU = QB.currentUnits.filter(function(u) {
                return u.unittype === 'core';
            });
            var elecU = QB.currentUnits.filter(function(u) {
                return u.unittype === 'elective';
            });

            if (coreU.length) {
                var rows = coreU.map(function(u) {
                    return unitRow(u.unitcode, u.unitname, 'core', '', u.nominalhours, u.courseid, true, true, false, u.creditpoints || 0);
                });
            // Use linkedPill for consistency with the TGA-loaded path: core section
            // always shows linked count, not just the raw unit count.
                var fallbackCoreLinked = coreU.filter(function(u) {
                    return u.courseid > 0;
                }).length;
                var fallbackCorePill = QB.coreRequired > 0
                    ? linkedPill(fallbackCoreLinked, QB.coreRequired)
                    : txt('qbe_nunits', coreU.length);
                nodes.push(section('CORE', txt('qbe_coreunits'), fallbackCorePill, 'core', rows));
            }
            if (elecU.length) {
                var grps = {};
                elecU.forEach(function(u) {
                    var g = u.electivegroup || '';
                    if (!grps[g]) {
                        grps[g] = [];
                    }
                    grps[g].push(u);
                });
            // Render named groups (A, B, C, ...) as separate sections.
                Object.keys(grps).filter(function(g) {
                    return g !== '';
                }).sort().forEach(function(g) {
                    var rule = QB.groupRules[g] || {};
                    var min = rule.min || 0;
                    var max = rule.max || 999;
                    var grows = grps[g].map(function(u) {
                        return unitRow(u.unitcode, u.unitname, 'elective', g, u.nominalhours, u.courseid, true, false, false, u.creditpoints || 0);
                    });
                    nodes.push(section('GROUP', groupTitle(g, min, max), statusPill(grps[g].length, min, min === 0), g, grows));
                });
            // Render ungrouped electives.
                if (grps[''] && grps[''].length) {
                    var erows = grps[''].map(function(u) {
                        return unitRow(u.unitcode, u.unitname, 'elective', '', u.nominalhours, u.courseid, true, false, false, u.creditpoints || 0);
                    });
                    nodes.push(section('ELECTIVE', txt('qbe_electiveunits'), txt('qbe_nunits', grps[''].length), 'elective', erows));
                }
            }
            return nodes;
        }

    /**
     * Build a unit builder section.
     * @param {string} badgeType CORE, GROUP, ELECTIVE, IMPORTED or '' for no badge.
     * @param {*} title Heading content (string, node or array).
     * @param {*} status Header status content (string or node), '' for none.
     * @param {string} sectionId Suffix of the section's id.
     * @param {Array} rows Row nodes.
     * @return {HTMLElement}
     */
        function section(badgeType, title, status, sectionId, rows) {
            var badgeCls = {'CORE': 'qb-badge-core', 'GROUP': 'qb-badge-group', 'ELECTIVE': 'qb-badge-elective', 'IMPORTED': 'qb-badge-imported'};
            var badgeText = {'CORE': txt('qbe_badgecore'), 'GROUP': txt('qbe_badgegroup'), 'ELECTIVE': txt('qbe_badgeelective'),
                'IMPORTED': txt('qbe_badgeimported')};
        // Empty badgeType = no badge label rendered (used for the Other Moodle Courses section).
            return el('div', {'class': 'qb-section', id: 'qb-section-' + sectionId}, [
                el('div', {'class': 'qb-section-header'}, [
                    badgeType ? el('span', {'class': 'qb-badge ' + (badgeCls[badgeType] || 'qb-badge-elective')},
                        badgeText[badgeType] || badgeType) : null,
                    el('h5', null, title),
                    status ? el('span', {'class': 'qb-section-status'}, status) : null
                ]),
                el('div', {'class': 'qb-unit-rows'}, rows)
            ]);
        }

    /**
     * Status pill.
     * @param {*} current
     * @param {*} required
     * @param {*} optional
     */
        function statusPill(current, required, optional) {
            if (optional || required === 0) {
                return current > 0 ? txt('qbe_selectedcount', current) : '';
            }
            var st = tri(current >= required, current > 0);
            return el('span', {'class': PILLCLASS[st]}, triIcon(st) + ' ' +
                txt('qbe_selectedofrequired', {count: current, required: required}));
        }

    /**
     * FIX-QB-SECTION-PILL (v5.9.270): centralised section-header status pill updater.
     * Previously each caller (onUnitToggle, deleteUnit, onCourseChange) had its own
     * inline copy with subtle differences, so some paths left stale counts.
     * Now all pill updates go through this single function.
     *
     * @param {string} type  unittype of the changed unit ('core','elective','imported')
     * @param {string} group electivegroup of the changed unit ('' for ungrouped electives)
     */
        function updateSectionPill(type, group) {
            if (type === 'core') {
                var coreLinkedCount = QB.currentUnits.filter(function(u) {
                    return u.unittype === 'core' && u.courseid > 0;
                }).length;
                fill('#qb-section-core .qb-section-status', linkedPill(coreLinkedCount, QB.coreRequired));
            } else if (group) {
                var grpCount = QB.currentUnits.filter(function(u) {
                    return u.electivegroup === group && u.unittype !== 'core';
                }).length;
                var grpRule = QB.groupRules[group] || {};
                var grpMin = grpRule.min || 0;
                var grpPill = statusPill(grpCount, grpMin, grpMin === 0);
                fill($('#qb-section-' + group + ' .qb-section-status'),
                    grpPill || (grpCount > 0 ? txt('qbe_selectedcount', grpCount) : ''));
            } else if (type === 'imported') {
                var impCount = QB.currentUnits.filter(function(u) {
                    return u.unittype === 'imported';
                }).length;
                fill('#qb-section-imported .qb-section-status', impCount > 0 ? txt('qbe_nunits', impCount) : '');
            } else {
            // General electives (type=elective, no group)
                var genCount = QB.currentUnits.filter(function(u) {
                    return u.unittype !== 'core' && u.unittype !== 'imported' && !u.electivegroup;
                }).length;
                fill('#qb-section-elective .qb-section-status', genCount > 0 ? txt('qbe_selectedcount', genCount) : '');
            }
        }

    /**
     * Unit row.
     * @param {string} code
     * @param {string} name
     * @param {string} type
     * @param {*} group
     * @param {Array} hours
     * @param {number} courseid
     * @param {boolean} checked
     * @param {boolean} isCore
     * @param {boolean} isImported
     * @param {Array} creditpts
     */
        function unitRow(code, name, type, group, hours, courseid, checked, isCore, isImported, creditpts) {
            var opts = buildCourseOptions(courseid, code); // FIX-QB-DROPDOWN-ROOTPOOL (v5.9.278)
            var checkNode = isCore
                ? el('span', {'class': 'qb-unit-lock', title: txt('qbe_corerequired')}, '\uD83D\uDD12')
                : el('input', {type: 'checkbox', 'class': 'qb-unit-cb', 'data-unitcode': code, 'data-unittype': type,
                    'data-unitgroup': group, checked: !!checked, 'aria-label': code});
        // Row action buttons are revealed on row hover by styles.css (.qb-row-action).
            var delBtn = (isImported || !isCore)
                ? el('button', {type: 'button', 'class': 'qb-del-unit-btn qb-row-action btn btn-sm btn-outline-danger',
                    'data-unitcode': code, title: txt('qbe_removeunit'), 'aria-label': txt('qbe_removeunit')}, '\u2717')
                : null;
        // MANUAL-UNIT-ENTRY (v6.3.30): a unit already saved against this product gets an edit
        // link to qualbuilder_unit.php, the full Add/Edit Unit form.
            var savedUnit = QB.currentUnits.find(function(u) {
                return u.unitcode === code && u.id > 0;
            });
            var editBtn = (savedUnit && QB.qualbuilderid)
                ? el('a', {href: QB.wwwroot + '/local/rtocompliance/qualbuilder_unit.php?id=' + encodeURIComponent(savedUnit.id) +
                    '&qualbuilderid=' + encodeURIComponent(QB.qualbuilderid),
                    'class': 'qb-edit-unit-btn qb-row-action btn btn-sm btn-outline-secondary',
                    title: txt('qbe_editunit'), 'aria-label': txt('qbe_editunit')}, '\u270E')
                : null;
        // QB-VARIANTS: look up variant course IDs for this unit from QB.currentUnits.
            var unitState = QB.currentUnits.find(function(u) {
                return u.unitcode === code;
            });
            var unitVariants = unitState ? (unitState.variants || []) : [];

        // Course cell: primary badge + variant chips + add dropdown.
        // Unlinked units keep the plain dropdown until a primary is chosen.
            var courseCell;
            if (courseid > 0) {
                var lc = QB.courses.find(function(x) {
                    return x.id === courseid;
                });
                var cshort = lc ? (lc.shortname || lc.fullname || '').substring(0, 26) : txt('qbe_linked');
                var primarySelect = el('select', {'class': 'form-control form-control-sm qb-course-sel', 'data-unitcode': code,
                    'aria-label': txt('qbe_linkcourse', code)}, opts);
                primarySelect.hidden = true;
                var cellParts = [
                    el('span', {'class': 'qb-linked-badge', 'data-unitcode': code, title: txt('qbe_primarycourse')}, '\u2713 ' + cshort),
                    primarySelect
                ];

            // Variant chips.
                unitVariants.forEach(function(vid) {
                    var vc = QB.courses.find(function(x) {
                        return x.id === vid;
                    });
                    if (!vc) {
                        return;
                    }
                    var vshort = (vc.shortname || vc.fullname || '').substring(0, 22);
                    cellParts.push(el('span', {'class': 'qb-variant-chip', 'data-unitcode': code, 'data-courseid': vid, title: vshort}, [
                        vshort,
                        el('span', {'class': 'qb-variant-remove', 'data-unitcode': code, 'data-courseid': vid,
                            title: txt('qbe_removevariant'), role: 'button', 'aria-label': txt('qbe_removevariant')}, '\u00D7')
                    ]));
                });

            // Add-variant: a small + circle button that reveals the select on click.
                if (QB.semesterid) {
                    var usedMap = {};
                    usedMap[courseid] = true;
                    unitVariants.forEach(function(vid) {
                        usedMap[vid] = true;
                    });
                    var availableCourses = QB.courses.filter(function(c) {
                        return c.category === QB.semesterid && !usedMap[c.id];
                    });
                    if (availableCourses.length > 0) {
                        var addOpts = [el('option', {value: '0'}, '\u2014 ' + txt('qbe_selectcourse') + ' \u2014')];
                        availableCourses.forEach(function(c) {
                            addOpts.push(el('option', {value: c.id}, (c.shortname || c.fullname || '').substring(0, 40)));
                        });
                        var addSelect = el('select', {'class': 'qb-variant-add form-control form-control-sm', 'data-unitcode': code,
                            'aria-label': txt('qbe_addvariant')}, addOpts);
                        addSelect.hidden = true;
                        cellParts.push(el('span', {'class': 'qb-variant-add-wrap'}, [
                            el('button', {type: 'button', 'class': 'qb-variant-add-btn', 'data-unitcode': code,
                                title: txt('qbe_addvariant')}, '+'),
                            addSelect
                        ]));
                    }
                }

                courseCell = el('div', {'class': 'qb-unit-course linked'}, cellParts);
            } else {
                courseCell = el('div', {'class': 'qb-unit-course unlinked'}, [
                    el('span', {'class': 'qb-unlinked-icon', title: txt('qbe_notlinked')}, '\u26A0'),
                    el('select', {'class': 'form-control form-control-sm qb-course-sel', 'data-unitcode': code,
                        'aria-label': txt('qbe_linkcourse', code)}, opts)
                ]);
            }
        // FIX-QB-MANUAL-GROUP: When packaging rules define groups but TGA has no unit-level
        // group codes, show a dropdown so the admin can assign units to groups manually.
            var groupNode = null;
            if (type === 'elective' && QB.manualGroupMode) {
                var groupOpts = [el('option', {value: ''}, '-- ' + txt('qbe_nogroup') + ' --')];
                (QB.groupRuleKeys || []).forEach(function(g) {
                    groupOpts.push(el('option', {value: g, selected: group === g}, txt('qbe_grouplabel', g)));
                });
                groupNode = el('select', {'class': 'qb-group-sel form-control form-control-sm', 'data-unitcode': code,
                    title: txt('qbe_assigngroup'), 'aria-label': txt('qbe_assigngroup')}, groupOpts);
            } else if (group) {
                groupNode = el('span', {'class': 'qb-badge qb-badge-group qb-unit-group'}, txt('qbe_groupshort', group));
            }
            return el('div', {'class': 'qb-unit-row' + (checked ? ' selected' : ''), 'data-unitcode': code, 'data-unittype': type,
                'data-unitgroup': group, 'data-unitname': name}, [
                el('div', {'class': 'qb-unit-check'}, checkNode),
                el('div', {'class': 'qb-unit-info'}, [
                    el('span', {'class': 'qb-unit-code'}, code),
                    el('span', {'class': 'qb-unit-name'}, name),
                    hours > 0 ? el('span', {'class': 'qb-unit-hours'}, txt('qbe_hoursshort', hours)) : null,
                    (QB.pointsSystem && creditpts > 0) ? el('span', {'class': 'qb-unit-points'}, '\u2605' + txt('qbe_pointsshort', creditpts)) : null,
                    groupNode
                ]),
                courseCell,
                el('div', {'class': 'qb-unit-actions'}, [editBtn, delBtn])
            ]);
        }

    // FIX-QB-DROPDOWN-ROOTPOOL (v5.9.278): buildCourseOptions previously cascaded
    // semester → rootPool → ALL when the semester pool was empty, producing a
    // QB-ALL-SEM-COURSES (v5.9.285): Show EVERY course in the selected semester so
    // the RTO can freely choose which Moodle course links to which TGA unit.
    // Previously only unit-code-matched courses appeared; now ALL semester courses
    // are listed with matched courses (auto-link candidates) floated to the top,
    // followed by a divider, then the remaining courses in the semester.
    // When no semester is selected the dropdown is empty (only "-- Not linked --").
    /**
     * Build course options.
     * @param {number} selectedId
     * @param {string} unitcode
     */
        function buildCourseOptions(selectedId, unitcode) {
            var semid = QB.semesterid || 0;
            var matchedIds = {};

            if (semid) {
                var uc = unitcode ? String(unitcode).toUpperCase() : '';
                var mapEntries = (uc && QB.unitCodeMap && QB.unitCodeMap[uc]) ? QB.unitCodeMap[uc] : [];
                mapEntries.forEach(function(m) {
                    if (m.category === semid) {
                        matchedIds[m.id] = true;
                    }
                });
            }

        // Build pool: all semester courses, matched first then unmatched.
            var allSem = semid ? QB.courses.filter(function(c) {
                return c.category === semid;
            }) : [];
            var matched = allSem.filter(function(c) {
                return matchedIds[c.id];
            });
            var unmatched = allSem.filter(function(c) {
                return !matchedIds[c.id];
            });
            var pool = matched.concat(unmatched);
            var matchedCnt = matched.length;

        // Always include currently-selected course even if cross-semester (admin override).
            if (selectedId && !pool.find(function(c) {
                return c.id === selectedId;
            })) {
                var extra = QB.courses.find(function(c) {
                    return c.id === selectedId;
                });
                if (extra) {
                    pool = pool.concat([extra]);
                }
            }

            var options = [el('option', {value: '0'}, '-- ' + txt('qbe_notlinked') + ' --')];
            pool.forEach(function(c, idx) {
            // Visual separator between unit-code-matched and remaining semester courses.
                if (matchedCnt > 0 && idx === matchedCnt) {
                    options.push(el('option', {disabled: true}, '\u2500\u2500 ' + txt('qbe_othersemestercourses') + ' \u2500\u2500'));
                }
                options.push(el('option', {value: c.id, selected: c.id === selectedId},
                    c.shortname + ' \u2014 ' + (c.fullname || '').substring(0, 55)));
            });
            return options;
        }

    // ===== UNIT INTERACTIONS =====
    /**
     * On unit toggle.
     */
        function onUnitToggle() {
            var $cb = $(this);
            var code = $cb.data('unitcode');
            var type = $cb.data('unittype');
            var group = $cb.data('unitgroup');
            var $row = $cb.closest('.qb-unit-row');
            var checked = $cb.is(':checked');
            $row.toggleClass('selected', checked);

            if (checked) {
                if (!QB.currentUnits.find(function(u) {
                    return u.unitcode === code;
                })) {
                    var tu = QB.tgaUnits.find(function(u) {
                        return u.unitcode === code;
                    });
                    var courseid = parseInt($row.find('.qb-course-sel').val()) || 0;
                    QB.currentUnits.push({
                    id: 0,
                    unitcode: code,
                    unitname: tu ? tu.unitname : ($row.data('unitname') || code),
                    unittype: type,
                    electivegroup: group,
                    nominalhours: tu ? (tu.nominalhours || 0) : 0,
                    courseid: courseid,
                    creditpoints: tu ? (tu.creditpoints || 0) : 0,
                    });
                    QB.nominalFilled = false; // New unit may need authoritative hours resolved
                }
                renderComplianceDashboard();
            // CHECK: fast path — update the section pill without a full re-render.
            // The course cell stays as the visible dropdown (correct for a just-selected unit).
                updateSectionPill(type, group);
            } else {
                QB.currentUnits = QB.currentUnits.filter(function(u) {
                    return u.unitcode !== code;
                });
                renderComplianceDashboard();
            // FIX-QB-DESELECT-RENDER (v5.9.273): UNCHECK needs a full re-render.
            // Without it the compact "✓ BSB226" badge stays visible on a deselected row,
            // making the unit look linked when it is no longer in QB.currentUnits.
            // renderUnitBuilder() also resets the section pills via section() so
            // a separate updateSectionPill() call is not needed here.
                renderUnitBuilder();
            }
        }

    /**
     * On course change.
     */
        function onCourseChange() {
            var $sel = $(this);
            var code = $sel.data('unitcode');
            var courseid = parseInt($sel.val()) || 0;
            var unit = QB.currentUnits.find(function(u) {
                return u.unitcode === code;
            });
            if (unit) {
                unit.courseid = courseid;
            // If the new primary was previously a variant, remove it from variants.
                if (courseid && unit.variants) {
                    unit.variants = unit.variants.filter(function(id) {
                        return id !== courseid;
                    });
                }
            // Re-render so the compact badge / dropdown switches correctly for this unit.
                renderUnitBuilder();
                renderComplianceDashboard();
            } else if (courseid > 0) {
            // FIX-QB-AUTOCHECK-ON-LINK (v5.9.269): selecting a course from the dropdown for
            // an UNCHECKED elective unit should implicitly select that unit.  Previously the
            // courseid was only stored in the DOM; if the user saved without checking the
            // checkbox the unit was missing from the save payload and disappeared on reload.
            // Now: choosing a real course (courseid > 0) auto-checks the checkbox, pushes
            // the unit into QB.currentUnits with the chosen courseid, and updates the
            // section status pill — identical to what onUnitToggle does on a manual check.
                var $row = $sel.closest('.qb-unit-row');
                var $cb = $row.find('.qb-unit-cb');
                if ($cb.length && !$cb.is(':checked')) {
                    var type = $cb.data('unittype') || 'elective';
                    var group = $cb.data('unitgroup') || '';
                    var tu = QB.tgaUnits.find(function(u) {
                        return u.unitcode === code;
                    });
                    $cb.prop('checked', true);
                    $row.addClass('selected');
                    QB.currentUnits.push({
                    id:            0,
                    unitcode:      code,
                    unitname:      tu ? tu.unitname : ($row.data('unitname') || code),
                    unittype:      type,
                    electivegroup: group,
                    nominalhours:  tu ? (tu.nominalhours || 0) : 0,
                    courseid:      courseid,
                    creditpoints:  tu ? (tu.creditpoints || 0) : 0,
                    });
                    QB.nominalFilled = false; // New unit may need authoritative hours resolved
                // FIX-QB-AUTOCHECK-RENDER (v5.9.274): full re-render so the row
                // immediately switches from open-dropdown to compact-badge mode.
                // renderUnitBuilder() also recalculates section pills, so
                // the separate updateSectionPill() call is not needed here.
                // Order: renderUnitBuilder first (DOM), then renderComplianceDashboard
                // (cards) — consistent with the existing-unit branch above.
                    renderUnitBuilder();
                    renderComplianceDashboard();
                }
            }
        // If courseid resets to 0 for an already-ticked unit, the if(unit) branch above
        // handles it (courseid cleared in QB.currentUnits; unit stays selected).
        }

    // FIX-QB-MANUAL-GROUP: handle manual group assignment when TGA has no unit-level group codes.
    /**
     * On group change.
     */
        function onGroupChange() {
            var $sel = $(this);
            var code = $sel.data('unitcode');
            var newGroup = $sel.val() || '';
            var $row = $sel.closest('.qb-unit-row');
        // Update the row's data-unitgroup so it is included in the save payload.
            $row.attr('data-unitgroup', newGroup);
        // FIX-QB-GROUP-CB-SYNC (v5.9.273/274): sync the CHECKBOX's data-unitgroup.
        // onUnitToggle and the onCourseChange auto-check path both read
        // $cb.data('unitgroup') from the checkbox element via jQuery's .data() accessor.
        // jQuery caches .data() values internally after the first read — subsequent
        // .attr() changes update the DOM attribute but NOT the cache, so .data() keeps
        // returning the old value.  We must call BOTH .attr() (DOM) AND .data() (cache).
            $row.find('.qb-unit-cb').attr('data-unitgroup', newGroup).data('unitgroup', newGroup);
        // Keep QB.currentUnits in sync when the unit is already selected.
            var unit = QB.currentUnits.find(function(u) {
                return u.unitcode === code;
            });
            if (unit) {
                unit.electivegroup = newGroup;
            }
        // Re-render the compliance dashboard so group-based requirements update.
            renderComplianceDashboard();
        }

    /**
     * Delete unit.
     */
        function deleteUnit() {
            var code = $(this).data('unitcode');
            QB.currentUnits = QB.currentUnits.filter(function(u) {
                return u.unitcode !== code;
            });
            var tgaUnit = QB.tgaUnits.find(function(u) {
                return u.unitcode === code;
            });
            if (!tgaUnit) {
            // Imported unit: remove the row from the DOM immediately so it disappears
            // before renderUnitBuilder() fires (avoids a brief flicker of the old row).
                $('[data-unitcode="' + code + '"].qb-unit-row').remove();
            }
        // FIX-QB-DESELECT-RENDER (v5.9.273): full re-render after delete.
        // Without it, a TGA unit that was linked shows the compact "✓ BSB226" badge
        // even after deletion, because only the checkbox was unchecked in the DOM.
        // renderUnitBuilder() rebuilds all rows from QB.currentUnits + QB.tgaUnits,
        // so the deleted TGA unit reappears as unlinked/unchecked (correct), and the
        // deleted imported unit is gone (row was already removed above).
        // Section pills are recomputed inside renderUnitBuilder(); no separate
        // updateSectionPill() call is needed.
            renderComplianceDashboard();
            renderUnitBuilder();
        }

    // ===== ADD IMPORTED UNIT =====
    /**
     * Show add imported form.
     */
        function showAddImportedForm() {
            $('#qb-add-imported-form').slideDown(150);
            $('#qb-add-imported-btn').hide();
            $('#qb-imp-code').focus();
        }
    /**
     * Cancel imported unit.
     */
        function cancelImportedUnit() {
            $('#qb-add-imported-form').slideUp(150);
            $('#qb-add-imported-btn').show();
            $('#qb-imp-code,#qb-imp-name,#qb-imp-hours').val('');
        }
    /**
     * Save imported unit.
     */
        function saveImportedUnit() {
            var code = $('#qb-imp-code').val().trim().toUpperCase();
            var name = $('#qb-imp-name').val().trim();
            var hours = parseInt($('#qb-imp-hours').val()) || 0;
            if (!code) {
                showError(txt('qbe_errunitcode')); return;
            }
            if (!name) {
                showError(txt('qbe_errunitname')); return;
            }
            if (QB.currentUnits.find(function(u) {
                return u.unitcode === code;
            })) {
                showError(txt('qbe_erralreadyin', code)); return;
            }
            QB.currentUnits.push({id: 0, unitcode: code, unitname: name, unittype: 'imported', electivegroup: '', nominalhours: hours, courseid: 0, creditpoints: 0});
            cancelImportedUnit();
            renderUnitBuilder();
            renderComplianceDashboard();
        }

    // ===== SAVE =====
    /**
     * Save qualification.
     */
        function saveQualification() {
            var code = $('#qb-code-input').val().trim().toUpperCase();
            var name = $('#qb-name-input').val().trim();
            var streamname = $('#qb-stream-input').val().trim();
            var type = $('#qb-type-select').val();
        // Save the SEMESTER (QB.semesterid) as the categoryid so that on next page load
        // setup() detects it as a leaf and restores the exact semester correctly.
        // Saving the qual root instead caused setup() to auto-select the highest-ID
        // semester child (often S1 when S2 has fewer courses), silently loading the
        // wrong semester on every subsequent edit.
            var catid = (QB.semesterid > 0 ? QB.semesterid : QB.categoryid)
                     || parseInt($('#qb-category-select').val()) || 0;
            var status = $('#qb-status-select').val();
            var aqf = parseInt($('#qb-aqf-select').val()) || 0;
            var hours = parseInt($('#qb-nominalhours-input').val()) || 0;

            if (!code) {
                showError(txt('qbe_errqualcode')); return;
            }
            if (!name) {
                showError(txt('qbe_errqualname')); return;
            }

        // Compute electiverules JSON from groupRules + points
            var rulesObj = {};
            if (Object.keys(QB.groupRules).length > 0) {
                rulesObj.requiredGroups = QB.groupRules;
            }
            if (QB.pointsSystem) {
                rulesObj.pointsSystem = true;
                rulesObj.pointsRequired = QB.pointsRequired;
                if (QB.corePointsRequired > 0) {
                    rulesObj.corePointsRequired = QB.corePointsRequired;
                }
                if (QB.electivePointsRequired > 0) {
                    rulesObj.electivePointsRequired = QB.electivePointsRequired;
                }
            }
            var electiverules = Object.keys(rulesObj).length > 0 ? JSON.stringify(rulesObj) : '';

        // Compute nominal hours from unit sum if not manually set
            if (!hours && QB.currentUnits.length > 0) {
                hours = QB.currentUnits.reduce(function(s, u) {
                    return s + (u.nominalhours || 0);
                }, 0);
            }

            var unitsToSave = QB.currentUnits.map(function(u) {
                return {
                unitcode:      u.unitcode,
                unitname:      u.unitname,
                unittype:      u.unittype,
                electivegroup: u.electivegroup || '',
                nominalhours:  u.nominalhours || 0,
                courseid:      u.courseid || 0,
                creditpoints:  u.creditpoints || 0,
                variants:      u.variants || [],
                };
            });

            $('#qb-save-btn').prop('disabled', true).text(txt('qbe_saving'));
            $('#qb-save-status').text('');

            ajax.call([{
            methodname: 'local_rtocompliance_qualbuilder_auto_build',
            args: {
                qualbuilderid:     QB.id,
                producttype:       type,
                qualificationcode: code,
                qualificationname: name,
                streamname:        streamname,
                aqflevel:          aqf,
                categoryid:        catid,
                nominalhours:      hours,
                status:            status,
                totalunits:        QB.pointsSystem ? (QB.totalRequired || 0) : (QB.totalRequired || unitsToSave.length || 1),
                coreunitcount:     QB.coreRequired || 0,
                electivecount:     QB.electiveReq || 0,
                electiverules:     electiverules,
                units:             JSON.stringify(unitsToSave),
            }
            }])[0].done(function(resp) {
            // BUG-MAY1-AUDIT #9 (v4.2.44): on success, briefly flash the button
            // green with "Saved OK" so the user sees positive confirmation, then
            // revert to the neutral primary state.  Previously the button was
            // permanently green and looked "already saved" before clicking.
                var $btn = $('#qb-save-btn');
                $btn.prop('disabled', false).text(txt('qbe_savequal'));
                if (resp.success) {
                    $btn.removeClass('btn-primary').addClass('btn-success').text(txt('qbe_saved') + ' \u2713');
                    setTimeout(function() {
                        $btn.removeClass('btn-success').addClass('btn-primary').text(txt('qbe_savequal'));
                    }, 2000);
                }
                if (resp.success) {
                    if (QB.id === 0 && resp.qualbuilderid) {
                        window.location.href = QB.wwwroot + '/local/rtocompliance/qualbuilder_edit.php?id=' + resp.qualbuilderid;
                    } else {
                        QB.id = resp.qualbuilderid;
                    // FIX-RTO-TESTER-FEEDBACK-MAY1 #9: tester said the green
                    // "Saved successfully" tag appeared too quietly and the
                    // button still looked "uncommitted".  Flash a brighter
                    // toast-style banner that draws the eye, fades out after
                    // 2.5s, and reset the button to its default state.
                        $('#qb-save-btn').prop('disabled', false).text(txt('qbe_savequal'));
                        var $st = $('#qb-save-status');
                        fill($st, el('span', {'class': 'badge badge-success p-2 qb-saved-badge'},
                            '\u2713 ' + txt('qbe_savedmsg', resp.message || txt('qbe_changescommitted'))));
                        $st
                       .css({opacity: 1, transition: 'opacity 0.6s'});
                        setTimeout(function() {
                            $st.css('opacity', 0);
                        }, 2500);
                        setTimeout(function() {
                            $st.empty().css('opacity', 1);
                        }, 3200);
                    }
                } else {
                    showError(resp.message || txt('qbe_errsavefailed'));
                    $('#qb-save-btn').prop('disabled', false).text(txt('qbe_savequal'));
                }
            }).fail(function(err) {
                $('#qb-save-btn').prop('disabled', false).text(txt('qbe_savequal'));
                showError(txt('qbe_errsave', err.message || txt('qbe_errunknown')));
            });
        }

    // ===== QUALIFICATION VALIDATION ENGINES =====

    /**
     * Group-based qualification validation engine (ChatGPT doc 1).
     * Validates that the selected units satisfy group min/max constraints.
     *
     * @param {Array}  units  Array of {code, type, group} unit objects.
     * @param {Object} rules  { groups: { A: {min, max}, B: {min, max} }, coreRequired: N, electiveRequired: N }
     * @returns {Object} { coreCount, electiveCount, groupCounts, valid, errors }
     */
        function validateQualification(units, rules) {
            var result = {
            coreCount: 0,
            electiveCount: 0,
            groupCounts: {},
            errors: [],
            valid: true,
            };

            units.forEach(function(unit) {
                if (unit.type === 'CORE' || unit.unittype === 'core') {
                    result.coreCount++;
                } else {
                    result.electiveCount++;
                    var g = unit.group || unit.electivegroup || 'OTHER';
                    result.groupCounts[g] = (result.groupCounts[g] || 0) + 1;
                }
            });

            if (rules.coreRequired && result.coreCount < rules.coreRequired) {
                result.errors.push(txt('qbe_errcorelow', {count: result.coreCount, required: rules.coreRequired}));
                result.valid = false;
            }

            if (rules.electiveRequired && result.electiveCount < rules.electiveRequired) {
                result.errors.push(txt('qbe_errelectivelow', {count: result.electiveCount, required: rules.electiveRequired}));
                result.valid = false;
            }

            if (rules.groups) {
                Object.keys(rules.groups).sort().forEach(function(grp) {
                    var r = rules.groups[grp];
                    var cnt = result.groupCounts[grp] || 0;
                    var min = r.min || 0;
                    var max = r.max || 999;
                    if (min > 0 && cnt < min) {
                        result.errors.push(txt('qbe_errgroupmin', {group: grp, min: min, count: cnt}));
                        result.valid = false;
                    }
                    if (max < 999 && cnt > max) {
                        result.errors.push(txt('qbe_errgroupmax', {group: grp, max: max, count: cnt}));
                        result.valid = false;
                    }
                });
            }

            return result;
        }

    /**
     * Points-based qualification engine (ChatGPT doc 2).
     * Used for MEM, UEE, and other qualifications that specify credit-point thresholds
     * rather than unit-count thresholds (e.g. MEM20105 requires 64 total pts, 18 core pts, 46 elective pts).
     *
     * @param {Array}  selectedUnits  Array of {code, points, category, prerequisites} objects.
     * @param {Object} rules          { totalRequired, coreRequired, electiveRequired }
     * @returns {Object} { totalPoints, corePoints, electivePoints, valid, errors }
     */
        function evaluateQualification(selectedUnits, rules) {
            var result = {
            totalPoints:    0,
            corePoints:     0,
            electivePoints: 0,
            valid:          true,
            errors:         [],
            };

            selectedUnits.forEach(function(u) {
                var pts = Number(u.creditpoints || 0);
                result.totalPoints += pts;
                if ((u.unittype || '').toUpperCase() === 'CORE') {
                    result.corePoints += pts;
                } else {
                    result.electivePoints += pts;
                }
            });

            if (rules.totalRequired && result.totalPoints < rules.totalRequired) {
                result.errors.push(txt('qbe_errtotalpoints', {count: result.totalPoints, required: rules.totalRequired}));
                result.valid = false;
            }
            if (rules.coreRequired && result.corePoints < rules.coreRequired) {
                result.errors.push(txt('qbe_errcorepoints', {count: result.corePoints, required: rules.coreRequired}));
                result.valid = false;
            }
            if (rules.electiveRequired && result.electivePoints < rules.electiveRequired) {
                result.errors.push(txt('qbe_errelectivepoints', {count: result.electivePoints, required: rules.electiveRequired}));
                result.valid = false;
            }

        // Prerequisite check: warn if a required prerequisite code is missing from the selection
            selectedUnits.forEach(function(u) {
                if (u.prerequisites && Array.isArray(u.prerequisites)) {
                    u.prerequisites.forEach(function(preCode) {
                        var found = selectedUnits.find(function(x) {
                            return (x.code || x.unitcode || '').toUpperCase() === preCode.toUpperCase();
                        });
                        if (!found) {
                            result.errors.push(txt('qbe_errprereq', {unit: u.unitcode || u.code || '?', prereq: preCode}));
                            result.valid = false;
                        }
                    });
                }
            });

            return result;
        }

    // ===== UTILITIES =====
    /**
     * Show toast.
     * @param {string} msg
     */
        function showToast(msg) {
            var $t = $('#qb-toast');
            $t.text(msg).addClass('show');
            setTimeout(function() {
                $t.removeClass('show');
            }, 3500);
        }

    /**
     * Show loading.
     * @param {string} msg
     */
        function showLoading(msg) {
            $('#qb-loading-msg').text(msg || txt('qbe_loading'));
            $('#qb-loading-overlay').addClass('active');
            $('#qb-tga-spinner').show();
            $('#qb-load-tga-btn,#qb-reload-tga-btn').prop('disabled', true);
        }
    /**
     * Hide loading.
     */
        function hideLoading() {
            $('#qb-loading-overlay').removeClass('active');
            $('#qb-tga-spinner').hide();
            $('#qb-load-tga-btn,#qb-reload-tga-btn').prop('disabled', false);
        }
    /**
     * Show error.
     * @param {string} msg
     */
        function showError(msg) {
            notification.alert(txt('qbe_error'), msg, txt('qbe_ok'));
        }
    /**
     * Show tga error.
     * @param {string} msg
     */
        function showTgaError(msg) {
            $('#qb-tga-banner').hide();
            $('#qb-tga-error').text(msg).show();
        }

        Str.get_strings(STRKEYS.map(function(k) {
            return {key: k, component: 'local_rtocompliance'};
        })).then(function(values) {
            STRKEYS.forEach(function(k, i) {
                STR[k] = values[i];
            });
            setup();
            return null;
        }).catch(notification.exception);
    }

    return {init: init};
});
