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
 * The RTO Compliance AI assistant chat widget.
 *
 * @module     local_rtocompliance/assistant
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/templates', 'core/str', 'core/ajax', 'core/notification'], function(Templates, Str, Ajax, Notification) {
    var started = false;

    /**
     * Append inline Markdown (bold, code, links) to a parent node as DOM nodes. Nothing is parsed as HTML.
     * @param {Node} parent The node to append to.
     * @param {string} text The text.
     */
    function appendInline(parent, text) {
        var re = /\*\*([^*]+)\*\*|`([^`]+)`|\[([^\]]+)\]\((https?:[^)\s]+)\)/g;
        var last = 0;
        var m;
        while ((m = re.exec(text)) !== null) {
            if (m.index > last) {
                parent.appendChild(document.createTextNode(text.slice(last, m.index)));
            }
            var node;
            if (m[1] !== undefined) {
                node = document.createElement('strong');
                node.textContent = m[1];
            } else if (m[2] !== undefined) {
                node = document.createElement('code');
                node.textContent = m[2];
            } else {
                node = document.createElement('a');
                node.href = m[4];
                node.target = '_blank';
                node.rel = 'noopener';
                node.textContent = m[3];
            }
            parent.appendChild(node);
            last = re.lastIndex;
        }
        if (last < text.length) {
            parent.appendChild(document.createTextNode(text.slice(last)));
        }
    }

    /**
     * Build a reply's Markdown (paragraphs, lists, headings, code blocks) as a DOM fragment.
     * @param {string} md The Markdown text.
     * @return {DocumentFragment}
     */
    function markdownNodes(md) {
        var frag = document.createDocumentFragment();
        var parts = String(md).replace(/\r\n/g, '\n').split(/```/);
        parts.forEach(function(part, pi) {
            if (pi % 2 === 1) {
                var pre = document.createElement('pre');
                pre.className = 'rtoc-asst-pre';
                var code = document.createElement('code');
                code.textContent = part.replace(/^\n/, '');
                pre.appendChild(code);
                frag.appendChild(pre);
                return;
            }
            var list = null;
            var listtype = '';
            part.split('\n').forEach(function(ln) {
                var ul = /^\s*[-*]\s+/.test(ln);
                var ol = !ul && /^\s*\d+[.)]\s+/.test(ln);
                if (ul || ol) {
                    var type = ul ? 'ul' : 'ol';
                    if (!list || listtype !== type) {
                        list = document.createElement(type);
                        list.className = 'rtoc-asst-' + type;
                        listtype = type;
                        frag.appendChild(list);
                    }
                    var li = document.createElement('li');
                    appendInline(li, ln.replace(ul ? /^\s*[-*]\s+/ : /^\s*\d+[.)]\s+/, ''));
                    list.appendChild(li);
                    return;
                }
                list = null;
                if (ln.trim() === '') {
                    return;
                }
                var block;
                if (/^\s*#{1,4}\s+/.test(ln)) {
                    block = document.createElement('div');
                    block.className = 'rtoc-asst-h';
                    appendInline(block, ln.replace(/^\s*#{1,4}\s+/, ''));
                } else {
                    block = document.createElement('p');
                    appendInline(block, ln);
                }
                frag.appendChild(block);
            });
        });
        return frag;
    }

    return {
        /**
         * RTO Compliance floating AI assistant. Reads its config from #rtoc-asst-root's data-* attributes
         * (page, credit cost, remaining credits) that the before_footer hook injects, renders the button and chat
         * panel from templates, and asks local_rtocompliance_assistant_ask. One credit per question.
         */
        init: function() {
            if (started) {
                return;
            }
            started = true;

            var root = document.getElementById('rtoc-asst-root');
            if (!root || root.dataset.mounted === '1') {
                return;
            }
            root.dataset.mounted = '1';

            var PAGE = root.getAttribute('data-page') || '';
            var COST = root.getAttribute('data-cost') || '1';
            var CREDITS = root.getAttribute('data-credits') || '';
            var SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
            var STR = {};
            var keys = ['asst_mictap', 'asst_miclistening', 'asst_micblocked', 'asst_noanswer', 'asst_networkerror',
                'asst_q1', 'asst_q2', 'asst_q3', 'asst_q4'];

            Str.get_strings(keys.map(function(k) {
                return {key: k, component: 'local_rtocompliance'};
            })).then(function(list) {
                keys.forEach(function(k, i) {
                    STR[k] = list[i];
                });
                return Templates.renderForPromise('local_rtocompliance/assistant', {
                    hascredits: CREDITS !== '',
                    credits: CREDITS,
                    cost: COST,
                    speech: !!SpeechRec
                });
            }).then(function(out) {
                Templates.appendNodeContents(root, out.html, out.js);
                mount();
                return null;
            }).catch(Notification.exception);

            /**
             * Wire the rendered assistant.
             */
            function mount() {
                var history = [];
                var busy = false;
                var panel = root.querySelector('.rtoc-asst-panel');
                var body = root.querySelector('.rtoc-asst-body');
                var ta = root.querySelector('.rtoc-asst-input');
                var send = root.querySelector('.rtoc-asst-send');
                var mic = root.querySelector('.rtoc-asst-mic');
                var fab = root.querySelector('.rtoc-asst-fab');

                /**
                 * Add a message row.
                 * @param {string} role 'user' or 'bot'.
                 * @param {Object} opts error, typing, text (plain text) or markdown (a reply).
                 * @return {Promise} Resolves with the row.
                 */
                function addMsg(role, opts) {
                    opts = opts || {};
                    return Templates.renderForPromise('local_rtocompliance/assistant_message', {
                        user: role === 'user',
                        error: !!opts.error,
                        typing: !!opts.typing
                    }).then(function(out) {
                        var holder = document.createElement('div');
                        Templates.appendNodeContents(holder, out.html, out.js);
                        var row = holder.firstElementChild;
                        var bub = row.querySelector('.rtoc-asst-bub');
                        if (opts.markdown !== undefined) {
                            bub.appendChild(markdownNodes(opts.markdown));
                        } else if (opts.text !== undefined) {
                            var p = document.createElement('p');
                            p.textContent = opts.text;
                            bub.appendChild(p);
                        }
                        body.appendChild(row);
                        body.scrollTop = body.scrollHeight;
                        return row;
                    });
                }

                /**
                 * Show the greeting and suggested questions.
                 */
                function greet() {
                    Templates.renderForPromise('local_rtocompliance/assistant_greeting', {
                        questions: [STR.asst_q1, STR.asst_q2, STR.asst_q3, STR.asst_q4].map(function(q) {
                            return {text: q};
                        })
                    }).then(function(out) {
                        Templates.appendNodeContents(body, out.html, out.js);
                        Array.prototype.forEach.call(body.querySelectorAll('.rtoc-asst-chip'), function(c) {
                            c.addEventListener('click', function() {
                                ta.value = c.getAttribute('data-question');
                                submit();
                            });
                        });
                        return null;
                    }).catch(Notification.exception);
                }

                // Send only the ids of the record on screen, never the raw query string.
                var PAGE_PARAM_KEYS = ['qualid', 'courseid', 'userid', 'studentid', 'certid'];

                /**
                 * Ids of the record on screen.
                 * @return {Array}
                 */
                function pageParams() {
                    var out = [];
                    try {
                        var qs = new URLSearchParams(window.location.search || '');
                        PAGE_PARAM_KEYS.forEach(function(key) {
                            var val = parseInt(qs.get(key), 10);
                            if (!isNaN(val) && val > 0) {
                                out.push({name: key, value: val});
                            }
                        });
                    } catch (e) {
                        return [];
                    }
                    return out;
                }

                /**
                 * Show the new credit balance in the panel header.
                 * @param {number} credits Credits remaining.
                 */
                function showCredits(credits) {
                    var chip = panel.querySelector('.rtoc-asst-credits');
                    if (!chip) {
                        return;
                    }
                    Str.get_string('asst_credits', 'local_rtocompliance', credits).then(function(t) {
                        chip.textContent = t;
                        return null;
                    }).catch(Notification.exception);
                }

                /**
                 * Set busy.
                 * @param {boolean} v Busy or not.
                 */
                function setBusy(v) {
                    busy = v;
                    send.disabled = v;
                    send.classList.toggle('is-busy', v);
                }

                /**
                 * Grow the input with its text.
                 */
                function autoGrow() {
                    ta.style.height = 'auto';
                    ta.style.height = Math.min(120, ta.scrollHeight) + 'px';
                }

                /**
                 * Send the question.
                 */
                function submit() {
                    if (busy) {
                        return;
                    }
                    var q = ta.value.trim();
                    if (!q) {
                        return;
                    }
                    ta.value = '';
                    autoGrow();
                    var chips = body.querySelector('.rtoc-asst-chips');
                    if (chips) {
                        chips.remove();
                    }
                    history.push({role: 'user', content: q});
                    setBusy(true);
                    var typing = null;
                    addMsg('user', {text: q}).then(function() {
                        return addMsg('bot', {typing: true});
                    }).then(function(row) {
                        typing = row;
                        return Ajax.call([{methodname: 'local_rtocompliance_assistant_ask',
                            args: {messages: history, page: PAGE, pageparams: pageParams()}}])[0];
                    }).then(function(data) {
                        if (typing) {
                            typing.remove();
                        }
                        setBusy(false);
                        if (data && data.ok && data.reply) {
                            history.push({role: 'assistant', content: data.reply});
                            if (data.credits !== null && data.credits !== undefined) {
                                showCredits(data.credits);
                            }
                            return addMsg('bot', {markdown: data.reply});
                        }
                        return addMsg('bot', {text: (data && data.error) || STR.asst_noanswer, error: true});
                    }).catch(function() {
                        if (typing) {
                            typing.remove();
                        }
                        setBusy(false);
                        addMsg('bot', {text: STR.asst_networkerror, error: true});
                    });
                }

                ta.addEventListener('input', autoGrow);
                ta.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter' && !e.shiftKey) {
                        e.preventDefault();
                        submit();
                    }
                });
                send.addEventListener('click', submit);

                // Voice input (Web Speech API), only where the browser supports it.
                var recognition = null;
                var listening = false;
                /**
                 * Stop listening.
                 */
                function stopListening() {
                    if (recognition) {
                        try {
                            recognition.stop();
                        } catch (e) {
                            // The recogniser was already stopped.
                        }
                    }
                }
                if (mic && SpeechRec) {
                    var setListening = function(v) {
                        listening = v;
                        mic.classList.toggle('is-listening', v);
                        mic.setAttribute('aria-pressed', v ? 'true' : 'false');
                        mic.setAttribute('title', v ? STR.asst_miclistening : STR.asst_mictap);
                    };
                    mic.addEventListener('click', function() {
                        if (listening) {
                            stopListening();
                            return;
                        }
                        try {
                            recognition = new SpeechRec();
                        } catch (e) {
                            return;
                        }
                        recognition.lang = document.documentElement.lang || navigator.language || 'en-AU';
                        recognition.interimResults = true;
                        recognition.continuous = false;
                        recognition.maxAlternatives = 1;
                        var baseText = ta.value.replace(/\s+$/, '');
                        if (baseText) {
                            baseText += ' ';
                        }
                        recognition.onstart = function() {
                            setListening(true);
                        };
                        recognition.onerror = function(ev) {
                            setListening(false);
                            if (ev && (ev.error === 'not-allowed' || ev.error === 'service-not-allowed')) {
                                mic.setAttribute('title', STR.asst_micblocked);
                            }
                        };
                        recognition.onend = function() {
                            setListening(false);
                            ta.focus();
                        };
                        recognition.onresult = function(ev) {
                            var interim = '';
                            var finalt = '';
                            for (var i = ev.resultIndex; i < ev.results.length; i++) {
                                var tr = ev.results[i][0].transcript;
                                if (ev.results[i].isFinal) {
                                    finalt += tr;
                                } else {
                                    interim += tr;
                                }
                            }
                            ta.value = baseText + finalt + interim;
                            autoGrow();
                            if (finalt) {
                                baseText = ta.value.replace(/\s+$/, '') + ' ';
                            }
                        };
                        try {
                            recognition.start();
                        } catch (e) {
                            setListening(false);
                        }
                    });
                }

                var opened = false;
                /**
                 * Open or close the panel.
                 * @param {boolean} open Whether to open it.
                 */
                function toggle(open) {
                    if (!open) {
                        stopListening();
                    }
                    root.classList.toggle('is-open', open);
                    if (open && !opened) {
                        opened = true;
                        greet();
                    }
                    if (open) {
                        setTimeout(function() {
                            ta.focus();
                        }, 120);
                    }
                }
                fab.addEventListener('click', function() {
                    toggle(!root.classList.contains('is-open'));
                });
                panel.querySelector('.rtoc-asst-x').addEventListener('click', function() {
                    toggle(false);
                });
                document.addEventListener('keydown', function(e) {
                    if (e.key === 'Escape' && root.classList.contains('is-open')) {
                        toggle(false);
                    }
                });
            }
        }
    };
});
