/* JHMG AI Editor for Divi 5: the Connect screen.
 *
 * Progressive enhancement only: the server prints every panel, and this script hides the ones that were not chosen,
 * switches them on a click or an arrow key, keeps the choice in the address, and asks the site's own admin-ajax every
 * few seconds whether the assistant has reached the site yet. It never builds HTML: every word is written with
 * textContent, and every word comes from aiedConnect.i18n (translated by the server). The logic that can be tested
 * without a page lives in connect-core.js.
 */
(function () {
    'use strict';

    var core = window.AiedConnectCore;
    var cfg = window.aiedConnect;
    var root = document.getElementById('aied-connect');
    if (!core || !cfg || !cfg.i18n || !root) {
        return;
    }
    root.classList.add('is-enhanced');

    var OTHERS = core.OTHERS;

    function list(selector) {
        return Array.prototype.slice.call(root.querySelectorAll(selector));
    }

    // ── Panels ─────────────────────────────────────────────────────────

    var groups = list('.aied-connect-group');
    var choices = list('.aied-choice');
    var subchoices = list('.aied-subchoice');
    var otherPanels = list('.aied-connect-group[data-group="other"] .aied-connect-panel');

    var start = root.getAttribute('data-assistant') || '';
    var group = core.groupOf(start);
    // The second-level pick of the fourth choice (Cursor unless the address named another client).
    var sub = core.assistantFor('other', group === 'other' ? start : '');

    function mark(items, isOn) {
        items.forEach(function (el) {
            var on = isOn(el);
            el.classList.toggle('is-on', on);
            el.setAttribute('aria-checked', on ? 'true' : 'false');
            el.setAttribute('tabindex', on ? '0' : '-1');
        });
    }

    function showPanels() {
        groups.forEach(function (g) { g.hidden = g.getAttribute('data-group') !== group; });
        otherPanels.forEach(function (p) { p.hidden = p.getAttribute('data-assistant') !== sub; });
        mark(choices, function (el) { return el.getAttribute('data-group') === group; });
        mark(subchoices, function (el) { return el.getAttribute('data-assistant') === sub; });
    }

    // Keep the choice in the address so a reload or a copied link keeps it. Failing here changes nothing else.
    function keepInAddress() {
        try {
            var url = new URL(window.location.href);
            url.searchParams.set('assistant', core.assistantFor(group, sub));
            window.history.replaceState(null, '', url.toString());
        } catch (e) { /* the address stays as it is */ }
    }

    // A radio group: a click selects, the arrow keys move and select, and only the selected one is in the tab order.
    function bindRadios(items, select) {
        items.forEach(function (el) {
            el.addEventListener('click', function () { select(el); });
            el.addEventListener('keydown', function (event) {
                var to = core.arrowIndex(event.key, items.indexOf(el), items.length);
                if (to < 0) {
                    return;
                }
                event.preventDefault();
                select(items[to]);
                items[to].focus();
            });
        });
    }

    bindRadios(choices, function (el) {
        group = core.groupOf(el.getAttribute('data-group') || '');
        showPanels();
        keepInAddress();
    });
    bindRadios(subchoices, function (el) {
        var wanted = el.getAttribute('data-assistant') || '';
        sub = OTHERS.indexOf(wanted) !== -1 ? wanted : OTHERS[0];
        showPanels();
        keepInAddress();
    });
    showPanels();

    // ── The status line ────────────────────────────────────────────────

    var status = document.getElementById('aied-connect-status');
    var titleEl = document.getElementById('aied-connect-status-title');
    var lineEl = document.getElementById('aied-connect-status-line');
    var afterEl = document.getElementById('aied-connect-after');
    if (!status || !titleEl || !lineEl || typeof fetch !== 'function') {
        return;
    }

    var baseline = core.parseBaseline(status.getAttribute('data-baseline'));
    var machine = {
        state: status.getAttribute('data-state') === 'connected' ? 'connected' : 'waiting',
        rowId: baseline.row_id,
        stopped: false,
        reason: '',
        failures: 0
    };
    var shown = machine.state;

    function setText(el, text) {
        if (el.textContent !== text) {
            el.textContent = text; // text only: nothing from the server is ever parsed as HTML
        }
    }

    function markConnected() {
        if (afterEl) {
            afterEl.hidden = false;
        }
        var dot = document.querySelector('.aied-nav__dot');
        if (dot) {
            dot.classList.remove('aied-nav__dot--wait');
            dot.classList.add('aied-nav__dot--ok');
            var hint = dot.nextElementSibling;
            if (hint && hint.classList.contains('screen-reader-text')) {
                setText(hint, String(cfg.i18n.dotConnected || ''));
            }
        }
    }

    // kind: waiting | signed_in | connected | timeout | expired
    function show(kind, data) {
        var view = core.statusView(kind, data, cfg.i18n);
        var stopped = kind === 'timeout' || kind === 'expired';
        status.setAttribute('data-state', stopped ? 'stopped' : kind);
        setText(titleEl, view.title);
        setText(lineEl, view.line);
        shown = stopped ? 'stopped' : kind;
        if (kind === 'connected') {
            markConnected();
        }
    }

    // The helper line is true only while this script is asking, so the script (not the server) adds it.
    if (machine.state === 'waiting') {
        setText(lineEl, core.statusView('waiting', null, cfg.i18n).line);
    }

    // ── Asking the server ──────────────────────────────────────────────

    var REQUEST_TIMEOUT_MS = 15000;
    var timer = null;
    var inflight = false;
    // Time spent with this tab in view: a tab left in the background does not use up the ten minutes.
    var activeMs = 0;
    var visibleSince = document.hidden ? null : Date.now();

    function elapsed() {
        return activeMs + (visibleSince === null ? 0 : Date.now() - visibleSince);
    }

    function ask() {
        var body = new FormData();
        body.append('action', 'ai_editor_divi5_connect_status');
        body.append('nonce', String(cfg.nonce || ''));
        body.append('since', String(baseline.row_id));
        body.append('since_ts', String(baseline.row_ts));
        body.append('families', JSON.stringify(baseline.families));

        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        var cutoff = setTimeout(function () { if (controller) { controller.abort(); } }, REQUEST_TIMEOUT_MS);
        var options = { method: 'POST', body: body, credentials: 'same-origin', cache: 'no-store' };
        if (controller) {
            options.signal = controller.signal;
        }

        return fetch(String(cfg.ajaxUrl || ''), options)
            .then(function (res) { return res.json(); })
            .catch(function () { return null; })
            .then(function (answer) {
                clearTimeout(cutoff);
                return answer;
            });
    }

    // At most one timer and one request at a time, whoever asks for the next round.
    function schedule(delay) {
        if (timer !== null || inflight || machine.stopped) {
            return;
        }
        timer = setTimeout(run, delay);
    }

    function cancel() {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function apply(answer) {
        machine = core.nextState(machine, answer);
        if (machine.stopped && machine.reason === 'expired') {
            if (machine.state !== 'connected') {
                show('expired');
            }
            return;
        }
        var data = answer && answer.data ? answer.data : {};
        if (machine.state === 'connected' && machine.reason === 'connected') {
            show('connected', data);
        } else if (machine.state !== shown && machine.state !== 'connected') {
            show(machine.state, data);
        }
        schedule(core.POLL_MS);
    }

    function run() {
        timer = null;
        if (inflight || machine.stopped) {
            return;
        }
        if (!core.shouldPoll(elapsed(), !document.hidden, machine.stopped)) {
            // Hidden: the visibility handler resumes. Visible and past the limit: stop and say so.
            if (!document.hidden) {
                machine.stopped = true;
                machine.reason = 'timeout';
                if (machine.state !== 'connected') {
                    show('timeout');
                }
            }
            return;
        }
        inflight = true;
        ask().then(function (answer) {
            inflight = false;
            apply(answer);
        });
    }

    document.addEventListener('visibilitychange', function () {
        var now = Date.now();
        if (document.hidden) {
            if (visibleSince !== null) {
                activeMs += now - visibleSince;
                visibleSince = null;
            }
            cancel();
        } else {
            if (visibleSince === null) {
                visibleSince = now;
            }
            schedule(0);
        }
    });

    schedule(core.POLL_MS);
})();
