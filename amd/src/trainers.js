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
 * Trainer register action menus and role badge tooltips.
 *
 * @module     local_rtocompliance/trainers
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/str', 'core/notification'], function(Str, Notification) {
    var started = false;

    return {
        /**
         * Page script for the RTO Compliance plugin (trainers.js).
         *
         */
        init: function() {
            if (started) {
                return;
            }
            started = true;

            (function() {
                var _openMenu = null; // Currently visible menu div
                var _openBtn = null; // Button that opened it
                // Menu item labels from the language pack, fetched once and filled in when the menu opens.
                var _labels = null;

                /**
                 * Menu item labels: Edit trainer, Delete.
                 * @return {Promise} resolved with the two labels
                 */
                function menuLabels() {
                    if (!_labels) {
                        _labels = Str.get_strings([
                            {key: 'edit_trainer', component: 'local_rtocompliance'},
                            {key: 'delete', component: 'core'},
                        ]);
                    }
                    return _labels;
                }

                /**
                 * Close menu.
                 */
                function closeMenu() {
                    if (_openMenu) {
                        if (_openMenu.parentNode) {
                            _openMenu.parentNode.removeChild(_openMenu);
                        }
                        _openMenu = null;
                        _openBtn = null;
                    }
                }

                /**
                 * Position menu.
                 * @param {HTMLElement} btn The button.
                 * @param {HTMLElement} menu The menu element.
                 */
                function positionMenu(btn, menu) {
                    var r = btn.getBoundingClientRect();
                    var sx = window.pageXOffset || 0;
                    var sy = window.pageYOffset || 0;
                    var mw = menu.offsetWidth || 170;
                    var mh = menu.offsetHeight || 64;
                    var top = r.bottom + sy + 2;
                    var left = r.left + sx;
                    // Flip upward if the menu would fall off the viewport bottom.
                    if (r.bottom + mh > window.innerHeight && r.top >= mh) {
                        top = r.top + sy - mh - 2;
                    }
                    // Align right edge of menu to right edge of button if it overflows right.
                    if (r.left + mw > window.innerWidth) {
                        left = r.right + sx - mw;
                    }
                    if (left < 4) {
                        left = 4;
                    }
                    menu.style.top = top + "px";
                    menu.style.left = left + "px";
                }

                /**
                 * Open menu.
                 * @param {HTMLElement} btn The button.
                 */
                function openMenu(btn) {
                    closeMenu();
                    var editUrl = btn.getAttribute("data-edit-url");
                    var delForm = btn.getAttribute("data-del-form");

                    var menu = document.createElement("div");
                    menu.className = "rtoc-body-menu";
                    menu.style.cssText = "position:absolute;z-index:99999;min-width:11rem;"
                        + "background:#fff;border:1px solid rgba(0,0,0,0.15);border-radius:4px;"
                        + "padding:4px 0;box-shadow:0 2px 8px rgba(0,0,0,0.12);overflow:visible;";

                    // "Edit Trainer" item
                    var editLink = document.createElement("a");
                    editLink.href = editUrl;
                    editLink.style.cssText = "display:block;padding:6px 16px;white-space:nowrap;"
                        + "color:#212529;text-decoration:none;font-size:0.9rem;";
                    editLink.onmouseover = function() {
                        this.style.background = "#f8f9fa";
                    };
                    editLink.onmouseout = function() {
                        this.style.background = "";
                    };
                    menu.appendChild(editLink);

                    // "Delete" item
                    var delBtn = null;
                    if (delForm) {
                        delBtn = document.createElement("button");
                        delBtn.type = "button";
                        delBtn.style.cssText = "display:block;width:100%;padding:6px 16px;white-space:nowrap;"
                            + "color:#dc3545;background:none;border:none;text-align:left;cursor:pointer;font-size:0.9rem;";
                        delBtn.onmouseover = function() {
                            this.style.background = "#f8f9fa";
                        };
                        delBtn.onmouseout = function() {
                            this.style.background = "";
                        };
                        delBtn.setAttribute("data-del-form", delForm);
                        menu.appendChild(delBtn);
                    }

                    menuLabels().then(function(labels) {
                        editLink.textContent = labels[0];
                        if (delBtn) {
                            delBtn.textContent = labels[1];
                        }
                        positionMenu(btn, menu);
                        return labels;
                    }).catch(Notification.exception);

                    document.body.appendChild(menu);
                    _openMenu = menu;
                    _openBtn = btn;
                    positionMenu(btn, menu); // Position after append so offsetWidth is real
                }

                // Toggle on button click
                document.addEventListener("click", function(e) {
                    var btn = e.target && e.target.closest && e.target.closest(".rtoc-action-btn");
                    if (btn) {
                        e.stopPropagation();
                        if (_openBtn === btn) {
                            closeMenu(); return;
                        }
                        openMenu(btn);
                        return;
                    }
                    // Delete item inside body menu
                    var delBtn = e.target && e.target.closest && e.target.closest("[data-del-form]");
                    if (delBtn && _openMenu && _openMenu.contains(delBtn)) {
                        var form = document.getElementById(delBtn.getAttribute("data-del-form"));
                        closeMenu();
                        if (form) {
                            Str.get_strings([
                                {key: 'trainer_delete_title', component: 'local_rtocompliance'},
                                {key: 'trainer_delete_confirm', component: 'local_rtocompliance'},
                                {key: 'delete', component: 'core'},
                            ]).then(function(strs) {
                                return Notification.saveCancelPromise(strs[0], strs[1], strs[2]);
                            }).then(function() {
                                form.submit();
                                return null;
                            }).catch(function() {
                                // Cancelled.
                            });
                        }
                        return;
                    }
                    // Click outside — close
                    if (_openMenu && !_openMenu.contains(e.target)) {
                        closeMenu();
                    }
                }, true);

                // Close on scroll or resize to prevent stale positioning
                window.addEventListener("scroll", closeMenu, true);
                window.addEventListener("resize", closeMenu, true);
            })();

            // ── Role badge tooltips (ASQA practice guide) ────────────────────────────────
            // Renders a rich floating tooltip when hovering over any .rtoc-role-badge.
            // Content comes from data-rtoc-tip (newlines rendered as paragraph breaks).
            (function() {
                "use strict";

                var tip = null;

                /**
                 * Ensure tip.
                 */
                function ensureTip() {
                    if (tip) {
                        return tip;
                    }
                    tip = document.createElement("div");
                    tip.className = "rtoc-role-tip";
                    tip.setAttribute("role", "tooltip");
                    tip.setAttribute("aria-live", "polite");
                    document.body.appendChild(tip);
                    return tip;
                }

                /**
                 * Show tip.
                 * @param {HTMLElement} badge The badge element.
                 */
                function showTip(badge) {
                    var t = ensureTip();
                    var raw = badge.getAttribute("data-rtoc-tip") || "";

                    // Split on double-newline for paragraphs, single newline for line breaks
                    var paragraphs = raw.split(/\n\n+/);
                    while (t.firstChild) {
                        t.removeChild(t.firstChild);
                    }
                    paragraphs.forEach(function(p) {
                        var para = document.createElement("p");
                        p.split(/\n/).forEach(function(line, i) {
                            if (i > 0) {
                                para.appendChild(document.createElement("br"));
                            }
                            para.appendChild(document.createTextNode(line));
                        });
                        t.appendChild(para);
                    });

                    t.style.display = "block";
                    positionTip(badge, t);
                    requestAnimationFrame(function() {
                        t.classList.add("rtoc-role-tip--in");
                    });
                }

                /**
                 * Position tip.
                 * @param {HTMLElement} badge The badge element.
                 * @param {string} t The text.
                 */
                function positionTip(badge, t) {
                    t.style.left = "-9999px";
                    t.style.top = "-9999px";
                    t.style.display = "block";

                    var r = badge.getBoundingClientRect();
                    var sx = window.pageXOffset || 0;
                    var sy = window.pageYOffset || 0;
                    var tw = t.offsetWidth || 280;
                    var th = t.offsetHeight || 60;

                    var left = r.left + sx + (r.width / 2) - (tw / 2);
                    var top = r.top + sy - th - 10;

                    // Flip below if no room above
                    var arrowClass = "rtoc-role-tip--above";
                    if (r.top < th + 14) {
                        top = r.bottom + sy + 10;
                        arrowClass = "rtoc-role-tip--below";
                    }

                    // Keep within viewport horizontally
                    var vpw = window.innerWidth;
                    if (left + tw > vpw - 8) {
                        left = vpw - tw - 8 + sx;
                    }
                    if (left < 8 + sx) {
                        left = 8 + sx;
                    }

                    t.className = "rtoc-role-tip " + arrowClass + " rtoc-role-tip--in";
                    t.style.left = left + "px";
                    t.style.top = top + "px";
                }

                /**
                 * Hide tip.
                 */
                function hideTip() {
                    if (!tip) {
                        return;
                    }
                    tip.classList.remove("rtoc-role-tip--in");
                    tip.style.display = "none";
                }

                document.addEventListener("mouseover", function(e) {
                    var badge = e.target && e.target.closest && e.target.closest(".rtoc-role-badge");
                    if (badge) {
                        showTip(badge); return;
                    }
                    if (tip && !tip.contains(e.target)) {
                        hideTip();
                    }
                });

                document.addEventListener("mouseout", function(e) {
                    var badge = e.target && e.target.closest && e.target.closest(".rtoc-role-badge");
                    if (badge) {
                        var to = e.relatedTarget;
                        if (!to || (!badge.contains(to) && to !== tip && !tip.contains(to))) {
                            hideTip();
                        }
                    }
                });

                document.addEventListener("focusin", function(e) {
                    if (e.target && e.target.classList && e.target.classList.contains("rtoc-role-badge")) {
                        showTip(e.target);
                    }
                });

                document.addEventListener("focusout", function(e) {
                    if (e.target && e.target.classList && e.target.classList.contains("rtoc-role-badge")) {
                        hideTip();
                    }
                });

                window.addEventListener("scroll", hideTip, true);
                window.addEventListener("resize", hideTip, true);
            }());
        }
    };
});
