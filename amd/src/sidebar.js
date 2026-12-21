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
 * The plugin's left-hand navigation sidebar and the collapsible fieldset fallback.
 *
 * @module     local_rtocompliance/sidebar
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
/* Promise chains below come from the pre-AMD script and end in UI updates, not values. */
/* eslint-disable promise/always-return, promise/catch-or-return */
define(['local_rtocompliance/icons', 'core/str'], function(Icons, Str) {
    var started = false;

    return {
        /**
         * Page script for the RTO Compliance plugin (sidebar.js).
         *
         */
        init: function() {
            if (started) {
                return;
            }
            started = true;

            (function() {
                var STORAGE_KEY = 'rtoc_sb_collapsed';
                var SB_W = 258;
                var SB_CW = 62;

                var sidebar = document.getElementById('rtoc-sidebar');
                var toggleBtn = document.getElementById('rtoc-sb-toggle-btn');
                var mobileBtn = document.getElementById('rtoc-mobile-btn');
                var overlay = document.getElementById('rtoc-sidebar-overlay');

                if (!sidebar) {
                    return;
                }

                /**
                 * Is mobile.
                 */
                function isMobile() {
                    return window.innerWidth <= 880;
                }

                // -- MOBILE: slide-in overlay ------------------------------------------
                /**
                 * Setup mobile.
                 */
                function setupMobile() {
                    if (mobileBtn) {
                        mobileBtn.addEventListener('click', function() {
                            sidebar.classList.toggle('rtoc-sb-mobile-open');
                            if (overlay) {
                                overlay.classList.toggle('rtoc-overlay-visible');
                            }
                        });
                    }
                    if (overlay) {
                        overlay.addEventListener('click', function() {
                            sidebar.classList.remove('rtoc-sb-mobile-open');
                            overlay.classList.remove('rtoc-overlay-visible');
                        });
                    }
                    sidebar.querySelectorAll('.rtoc-sb-item').forEach(function(a) {
                        a.addEventListener('click', function() {
                            sidebar.classList.remove('rtoc-sb-mobile-open');
                            if (overlay) {
                                overlay.classList.remove('rtoc-overlay-visible');
                            }
                        });
                    });
                }

                // -- Toggle collapse (desktop only) ------------------------------------
                /**
                 * Apply collapsed.
                 * @param {boolean} collapsed Whether the sidebar is collapsed.
                 */
                function applyCollapsed(collapsed) {
                    if (isMobile()) {
                        return;
                    }
                    if (collapsed) {
                        sidebar.classList.add('rtoc-sb-is-collapsed');
                        sidebar.style.setProperty('width', SB_CW + 'px', 'important');
                        sidebar.style.setProperty('min-width', SB_CW + 'px', 'important');
                        sidebar.style.setProperty('flex-basis', SB_CW + 'px', 'important');
                        if (toggleBtn) {
                            Icons.fill(toggleBtn, 'chevronright');
                        }
                    } else {
                        sidebar.classList.remove('rtoc-sb-is-collapsed');
                        sidebar.style.setProperty('width', SB_W + 'px', 'important');
                        sidebar.style.setProperty('min-width', SB_W + 'px', 'important');
                        sidebar.style.setProperty('flex-basis', SB_W + 'px', 'important');
                        if (toggleBtn) {
                            Icons.fill(toggleBtn, 'chevronleft');
                        }
                    }
                }

                if (toggleBtn) {
                    toggleBtn.addEventListener('click', function() {
                        var willCollapse = !sidebar.classList.contains('rtoc-sb-is-collapsed');
                        applyCollapsed(willCollapse);
                        localStorage.setItem(STORAGE_KEY, willCollapse ? '1' : '0');
                    });
                }

                // -- Credit balance (async, non-blocking) ------------------------------
                /**
                 * Fetch credits.
                 */
                function fetchCredits() {
                    // Prefer rtoc-ai-config (edit pages), fall back to rtoc-sb-api-config (all pages).
                    var cfg = document.getElementById('rtoc-ai-config') || document.getElementById('rtoc-sb-api-config');
                    var valEl = document.getElementById('rtoc-sb-credits-val');
                    if (!cfg || !valEl) {
                        return;
                    }
                    // The balance comes through this site (byok_ai.php), which adds the API key on the server.
                    var aiUrl = cfg.getAttribute('data-ai-url') || '';
                    if (!aiUrl || cfg.getAttribute('data-ai-ready') !== '1') {
                        return;
                    }
                    // POST /api/credits — returns { credits, creditsRaw, isUnlimited }
                    // The two balance texts ("Unlimited", "{$a} credits") come from the language pack.
                    var labels = Str.get_strings([
                        {key: 'js_sidebar_unlimited', component: 'local_rtocompliance'},
                        {key: 'js_sidebar_credits', component: 'local_rtocompliance'}
                    ]);
                    new Promise(function(resolve, reject) {
                        require(['local_rtocompliance/ai_request'], function(AiRequest) {
                            AiRequest.post('/api/credits', {}).then(resolve, reject);
                        });
                    })
                        .then(function(r) {
                            return Promise.all([r.ok ? r.json() : null, labels]);
                        })
                        .then(function(values) {
                            var d = values[0];
                            var text = values[1];
                            if (!d) {
                                return;
                            }
                            if (d.isUnlimited || d.creditsRaw === -1) {
                                valEl.textContent = text[0];
                                valEl.style.color = '#34d399';
                            } else {
                                var bal = d.credits !== undefined ? Number(d.credits) : 0;
                                valEl.textContent = text[1].replace('{$a}', function() {
                                    return bal.toLocaleString();
                                });
                                var balcolour = '#93c5fd';
                                if (bal < 10) {
                                    balcolour = '#f87171';
                                } else if (bal < 50) {
                                    balcolour = '#fbbf24';
                                }
                                valEl.style.color = balcolour;
                            }
                        })
                        .catch(function() { /* Silent — credits widget is non-critical UI */ });
                }

                // -- Collapsed icon tooltips (JS-based, avoids overflow:hidden clipping) --
                // The sidebar has overflow:hidden so CSS ::after tooltips get clipped when
                // collapsed. This JS approach appends the tooltip div to document.body,
                // escaping the overflow context entirely.
                var _tip = null;
                /**
                 * Show tip.
                 * @param {Object} item The item.
                 */
                function showTip(item) {
                    if (!sidebar.classList.contains('rtoc-sb-is-collapsed')) {
                        return;
                    }
                    var label = item.getAttribute('data-label');
                    if (!label) {
                        return;
                    }
                    hideTip();
                    _tip = document.createElement('div');
                    _tip.className = 'rtoc-sb-js-tooltip';
                    _tip.textContent = label;
                    _tip.style.cssText = [
                        'position:fixed',
                        'background:#1e2d4a',
                        'color:#e8f4fd',
                        'font-size:12px',
                        'font-weight:500',
                        'padding:5px 12px',
                        'border-radius:6px',
                        'white-space:nowrap',
                        'pointer-events:none',
                        'z-index:200000',
                        'box-shadow:0 4px 16px rgba(0,0,0,0.45)',
                        'border:1px solid rgba(56,189,248,0.18)',
                        'opacity:0',
                        'transition:opacity 0.12s',
                    ].join(';');
                    document.body.appendChild(_tip);
                    var r = item.getBoundingClientRect();
                    _tip.style.top = Math.round(r.top + (r.height - _tip.offsetHeight) / 2) + 'px';
                    _tip.style.left = Math.round(r.right + 6) + 'px';
                    // Force reflow then fade in
                    _tip.getBoundingClientRect();
                    _tip.style.opacity = '1';
                }
                /**
                 * Hide tip.
                 */
                function hideTip() {
                    if (_tip) {
                        if (_tip.parentNode) {
                            _tip.parentNode.removeChild(_tip);
                        }
                        _tip = null;
                    }
                }
                /**
                 * Wire tips.
                 */
                function wireTips() {
                    sidebar.querySelectorAll('.rtoc-sb-item').forEach(function(item) {
                        item.addEventListener('mouseenter', function() {
                            showTip(item);
                        });
                        item.addEventListener('mouseleave', hideTip);
                        item.addEventListener('click', hideTip);
                    });
                }

                // -- Init --------------------------------------------------------------
                /**
                 * Do init.
                 */
                function doInit() {
                    // Always wire up mobile handlers — user may resize desktop→mobile at any time.
                    setupMobile();
                    // Wire up JS tooltips for collapsed icon mode.
                    wireTips();
                    // Apply desktop collapse state only if we started on desktop.
                    if (!isMobile()) {
                        applyCollapsed(localStorage.getItem(STORAGE_KEY) === '1');
                    }
                    // Fetch credits after a short delay to not compete with page load.
                    setTimeout(fetchCredits, 600);
                    // SECTION-PINNING (v6.2.43): on load, scroll the nav's own scroll container so the
                    // ACTIVE item's SECTION HEADER (e.g. "4. Students & Support") sits near the top —
                    // not merely so the active link is "nearest" visible. Walks back from the active item
                    // to its group label (labels are flat siblings of the items) and pins that. Degrades
                    // to the active item if no label/container is found. Scoped to the nav's internal
                    // scroll so the page itself never jumps.
                    // v6.2.88 FIX: the scroll container is whichever ancestor actually overflows — the
                    // inner .rtoc-sb-nav OR the whole #rtoc-sidebar (which also has overflow-y:auto). The old
                    // code only scrolled .rtoc-sb-nav and, when the nav itself did not overflow (the sidebar
                    // scrolled as a whole), fell back to scrollIntoView({block:'nearest'}) — which just made
                    // the link barely visible instead of pinning its section to the top. Now we find the real
                    // scroller and always align the section header to the top, and re-run after layout settles.
                    /**
                     * Rtoc scroll active section to top.
                     */
                    function rtocScrollActiveSectionToTop() {
                        var activeItem = sidebar.querySelector('.rtoc-sb-active');
                        if (!activeItem) {
                            return;
                        }
                        // Walk back through flat siblings to this item's group label (its section header).
                        var label = activeItem;
                        while (label && !(label.classList && label.classList.contains('rtoc-sb-group-label'))) {
                            label = label.previousElementSibling;
                        }
                        var target = label || activeItem;
                        // Nearest ancestor that actually scrolls (prefer the inner nav, else the sidebar).
                        var scroller = null,
                            node = activeItem.parentElement;
                        while (node) {
                            var oy = window.getComputedStyle(node).overflowY;
                            if ((oy === 'auto' || oy === 'scroll') && node.scrollHeight > node.clientHeight + 1) {
                                scroller = node; break;
                            }
                            if (node === sidebar) {
                                break;
                            }
                            node = node.parentElement;
                        }
                        if (!scroller) {
                            // Sidebar content fits — nothing to scroll within it.
                            return;
                        }
                        var delta = target.getBoundingClientRect().top - scroller.getBoundingClientRect().top;
                        scroller.scrollTop = Math.max(0, scroller.scrollTop + delta - 8);
                    }
                    rtocScrollActiveSectionToTop();
                    // Re-run once layout has settled (web-font swap, the credits widget resolving its width,
                    // Moodle drawers finishing their transition can all shift heights after DOMContentLoaded).
                    setTimeout(rtocScrollActiveSectionToTop, 250);
                    if (window.requestAnimationFrame) {
                        window.requestAnimationFrame(function() {
                            window.requestAnimationFrame(rtocScrollActiveSectionToTop);
                        });
                    }
                    window.addEventListener('load', rtocScrollActiveSectionToTop, {once: true});
                    // Prevent the browser restoring a saved scroll position on nav, which
                    // would fire before our scroll and trip the guard below.
                    if ('scrollRestoration' in history) {
                        history.scrollRestoration = 'manual';
                    }
                    // Auto-scroll: push the page so Moodle's fixed primary header stays visible
                    // but ALL secondary chrome (secondary-nav, breadcrumbs, page-header) scrolls away,
                    // leaving plugin content flush against the bottom edge of the fixed header.
                    setTimeout(function() {
                        if (window.scrollY > 80) {
                            return;
                        } // User already scrolled — respect their position
                        // Measure the actual height of Moodle's fixed primary navbar at runtime.
                        var navEl = document.querySelector('.navbar.fixed-top')
                                 || document.querySelector('#page.fixed-top')
                                 || document.querySelector('.fixed-top');
                        var navH = navEl ? Math.round(navEl.getBoundingClientRect().height) : 56;
                        // Find the plugin content region.
                        var main = document.querySelector('#region-main')
                                || document.querySelector('.main-inner')
                                || document.querySelector('[role="main"]');
                        if (main) {
                            var mainTop = Math.round(main.getBoundingClientRect().top + window.scrollY);
                            // Only scroll if there is actually secondary chrome to hide.
                            if (mainTop > navH + 4) {
                                window.scrollTo({top: mainTop - navH, behavior: 'smooth'});
                            }
                        }
                    }, 300);
                }

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', doInit);
                } else {
                    doInit();
                }

                window.addEventListener('resize', function() {
                    if (!isMobile()) {
                        applyCollapsed(localStorage.getItem(STORAGE_KEY) === '1');
                        sidebar.classList.remove('rtoc-sb-mobile-open');
                        if (overlay) {
                            overlay.classList.remove('rtoc-overlay-visible');
                        }
                    }
                });
            })();

            /* ── Collapsible fieldset fallback (v4.0.60) ─────────────────────────────
               Moodle's core/collapsible_section AMD module may not fire if RequireJS
               is delayed or Bootstrap collapse init is skipped. This plain-JS handler
               directly toggles fieldset.collapsible sections so TAS Generator accordion
               sections always open/close regardless of AMD module state.
               ──────────────────────────────────────────────────────────────────────── */
            (function() {
                /**
                 * Init collapsible fallback.
                 */
                function initCollapsibleFallback() {
                    var fieldsets = document.querySelectorAll('.mform fieldset.collapsible');
                    if (!fieldsets.length) {
                        return;
                    }

                    fieldsets.forEach(function(fs) {
                        var header = fs.querySelector(':scope > div:first-child');
                        if (!header || header.dataset.rtocInited) {
                            return;
                        }
                        header.dataset.rtocInited = '1';

                        header.addEventListener('click', function(e) {
                            /* Let direct child buttons / links in collapsible-actions handle
                               themselves (Expand all / Collapse all). */
                            if (e.target.closest('.collapsible-actions')) {
                                return;
                            }

                            var isCollapsed = fs.classList.contains('collapsed');
                            var container = fs.querySelector('.fcontainer');
                            if (!container) {
                                return;
                            }

                            /* If Moodle / Bootstrap already toggled the state by the time
                               our listener fires, do nothing (they handled it). We detect
                               this by checking whether the state changed since mousedown. */
                            var stateBeforeClick = header.dataset.rtocState;
                            var stateNow = isCollapsed ? 'collapsed' : 'open';
                            if (stateBeforeClick && stateBeforeClick !== stateNow) {
                                /* State already changed by another handler — sync and exit. */
                                header.dataset.rtocState = stateNow;
                                return;
                            }

                            /* Manually toggle. */
                            if (isCollapsed) {
                                fs.classList.remove('collapsed');
                                container.style.display = '';
                                container.classList.add('show');
                                container.classList.remove('collapse');
                                var fheader = header.querySelector('a.fheader');
                                if (fheader) {
                                    fheader.setAttribute('aria-expanded', 'true'); fheader.classList.remove('collapsed');
                                }
                            } else {
                                fs.classList.add('collapsed');
                                container.style.display = 'none';
                                container.classList.remove('show');
                                var fheader2 = header.querySelector('a.fheader');
                                if (fheader2) {
                                    fheader2.setAttribute('aria-expanded', 'false'); fheader2.classList.add('collapsed');
                                }
                            }
                            header.dataset.rtocState = isCollapsed ? 'open' : 'collapsed';
                        });

                        /* Record initial state so we can detect external toggles. */
                        header.dataset.rtocState = fs.classList.contains('collapsed') ? 'collapsed' : 'open';
                    });
                }

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', initCollapsibleFallback);
                } else {
                    initCollapsibleFallback();
                    /* Also run after a short delay in case Moodle's AMD fires late. */
                    setTimeout(initCollapsibleFallback, 800);
                }
            })();
        }
    };
});
