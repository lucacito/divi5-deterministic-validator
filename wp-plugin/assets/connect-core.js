/* JHMG AI Editor for Divi 5: the Connect screen, the pure part.
 *
 * Functions with no DOM and no requests: which step-1 choice an assistant belongs to, how the polling state moves
 * with each answer, when to poll, the status words and the arrow-key rule of a radio group. connect.js uses them in
 * the browser; scripts/test-connect-ui.cjs tests them with node. Nothing here builds HTML: every result is plain text
 * that connect.js writes with textContent.
 */
(function (root, factory) {
    'use strict';
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.AiedConnectCore = factory();
    }
}(this, function () {
    'use strict';

    /** Ask the server this often (milliseconds). */
    var POLL_MS = 4000;
    /** Stop asking after this much time with the tab in view (ten minutes). */
    var LIMIT_MS = 600000;

    /** The assistants that have a step-1 choice of their own (the same list as ConnectScreen::group). */
    var OWN_GROUPS = ['claude', 'chatgpt', 'claude-code'];
    /** The assistants behind the fourth choice, in panel order; the first is the default. */
    var OTHERS = ['cursor', 'vscode', 'gemini', 'other'];
    /** The states the server answers with. */
    var STATES = ['waiting', 'signed_in', 'connected'];

    /** printf-style: %s in order, or %1$s / %2$s by position. */
    function format(text) {
        var args = Array.prototype.slice.call(arguments, 1);
        var next = 0;
        return String(text).replace(/%(?:(\d+)\$)?s/g, function (all, pos) {
            var i = pos ? parseInt(pos, 10) - 1 : next++;
            return i < args.length ? String(args[i]) : all;
        });
    }

    /** The step-1 choice an assistant belongs to: claude, chatgpt, claude-code, or other. */
    function groupOf(assistant) {
        return OWN_GROUPS.indexOf(assistant) !== -1 ? assistant : 'other';
    }

    /** The `assistant` value for the address once a choice is made; the fourth choice uses its second-level pick. */
    function assistantFor(group, sub) {
        if (group !== 'other') {
            return group;
        }
        return OTHERS.indexOf(sub) !== -1 ? sub : OTHERS[0];
    }

    /**
     * One step of the polling state. `prev` and the result are {state, rowId, stopped, reason, failures}; `answer` is the
     * ajax JSON, or null when the request failed. A connected answer is final. signed_in replaces waiting but never
     * connected, and a waiting answer never demotes connected (a page that opened already connected keeps watching
     * for a newer request). Two failed answers in a row stop it (reason 'expired'). A stopped state never changes.
     */
    function nextState(prev, answer) {
        var p = prev || {};
        var cur = {
            state: p.state || 'waiting',
            rowId: typeof p.rowId === 'number' ? p.rowId : 0,
            stopped: p.stopped === true,
            reason: p.reason || '',
            failures: typeof p.failures === 'number' ? p.failures : 0
        };
        if (cur.stopped) {
            return cur;
        }
        var d = answer && answer.success === true && answer.data && typeof answer.data === 'object' ? answer.data : null;
        if (!d || STATES.indexOf(d.state) === -1) {
            cur.failures += 1;
            if (cur.failures >= 2) {
                cur.stopped = true;
                cur.reason = 'expired';
            }
            return cur;
        }
        cur.failures = 0;
        if (typeof d.row_id === 'number') {
            cur.rowId = d.row_id;
        }
        if (d.state === 'connected') {
            cur.state = 'connected';
            cur.stopped = true;
            cur.reason = 'connected';
        } else if (cur.state !== 'connected') {
            cur.state = d.state;
        }
        return cur;
    }

    /** Whether to ask the server now: not once stopped, not while the tab is hidden, not past the time limit. */
    function shouldPoll(elapsedMs, visible, stopped) {
        if (stopped || !visible) {
            return false;
        }
        return !(elapsedMs > LIMIT_MS);
    }

    /**
     * The words for a state: {title, line}. `kind` is waiting, signed_in, connected, or timeout / expired (stopped
     * without a result). `data` is the answer's data (app, client, endpoint). Plain text only.
     */
    function statusView(kind, data, i18n) {
        var d = data && typeof data === 'object' ? data : {};
        var t = i18n || {};
        var who = function (name) { return typeof name === 'string' && name !== '' ? name : String(t.unknownAssistant || ''); };
        switch (kind) {
            case 'signed_in':
                return { title: format(t.signedIn || '', who(d.app)), line: '' };
            case 'connected':
                return {
                    title: String(t.connected || ''),
                    line: typeof d.endpoint === 'string' && d.endpoint !== '' ? format(t.connectedSub || '', who(d.client), d.endpoint) : ''
                };
            case 'timeout':
                return { title: String(t.stopped || ''), line: '' };
            case 'expired':
                return { title: String(t.expired || t.stopped || ''), line: '' };
            default:
                return { title: String(t.waiting || ''), line: String(t.waitingSub || '') };
        }
    }

    /** The baseline the server printed on the status element, read defensively: {row_id, row_ts, families}. */
    function parseBaseline(text) {
        var out = { row_id: 0, row_ts: 0, families: [] };
        var data = null;
        try {
            data = JSON.parse(String(text));
        } catch (e) {
            return out;
        }
        if (!data || typeof data !== 'object' || Array.isArray(data)) {
            return out;
        }
        if (typeof data.row_id === 'number' && isFinite(data.row_id)) {
            out.row_id = data.row_id;
        }
        if (typeof data.row_ts === 'number' && isFinite(data.row_ts)) {
            out.row_ts = data.row_ts;
        }
        if (Array.isArray(data.families)) {
            out.families = data.families.filter(function (f) { return typeof f === 'string'; });
        }
        return out;
    }

    /** The radio group's arrow-key rule: the index to move to for a key, or -1 when the key is not one of ours. */
    function arrowIndex(key, index, count) {
        if (count < 1) {
            return -1;
        }
        switch (key) {
            case 'ArrowRight':
            case 'ArrowDown':
                return (index + 1) % count;
            case 'ArrowLeft':
            case 'ArrowUp':
                return (index - 1 + count) % count;
            case 'Home':
                return 0;
            case 'End':
                return count - 1;
            default:
                return -1;
        }
    }

    return {
        POLL_MS: POLL_MS,
        LIMIT_MS: LIMIT_MS,
        OTHERS: OTHERS,
        format: format,
        groupOf: groupOf,
        assistantFor: assistantFor,
        nextState: nextState,
        shouldPoll: shouldPoll,
        statusView: statusView,
        parseBaseline: parseBaseline,
        arrowIndex: arrowIndex
    };
}));
