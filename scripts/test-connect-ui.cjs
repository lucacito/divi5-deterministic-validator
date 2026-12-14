#!/usr/bin/env node
/*
 * Pure tests of wp-plugin/assets/connect-core.js (the Connect screen's logic without the DOM). No dependencies.
 *
 *   node scripts/test-connect-ui.cjs
 */
'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const core = require(path.join(__dirname, '..', 'wp-plugin', 'assets', 'connect-core.js'));

let failed = 0;
function test(name, fn) {
    try {
        fn();
        console.log('ok   ' + name);
    } catch (e) {
        failed++;
        console.log('FAIL ' + name + '\n     ' + String(e && e.message).split('\n').join('\n     '));
    }
}

const ok = (state, extra) => ({ success: true, data: Object.assign({ state: state, row_id: 5, row_ts: 100, client: '', endpoint: '', app: '' }, extra || {}) });
const fresh = () => ({ state: 'waiting', rowId: 5, stopped: false, reason: '' });

test('constants', () => {
    assert.equal(core.POLL_MS, 4000);
    assert.equal(core.LIMIT_MS, 600000);
});

test('groupOf follows ConnectScreen::group', () => {
    assert.equal(core.groupOf('claude'), 'claude');
    assert.equal(core.groupOf('chatgpt'), 'chatgpt');
    assert.equal(core.groupOf('claude-code'), 'claude-code');
    for (const a of ['cursor', 'vscode', 'gemini', 'other', '', 'nonsense', undefined, null]) {
        assert.equal(core.groupOf(a), 'other', String(a));
    }
});

test('waiting, then signed_in, then connected', () => {
    let s = core.nextState(fresh(), ok('waiting'));
    assert.equal(s.state, 'waiting');
    assert.equal(s.stopped, false);
    s = core.nextState(s, ok('signed_in', { app: 'Claude' }));
    assert.equal(s.state, 'signed_in');
    assert.equal(s.stopped, false);
    s = core.nextState(s, ok('connected', { row_id: 9, client: 'Claude', endpoint: 'list_divi_pages' }));
    assert.equal(s.state, 'connected');
    assert.equal(s.stopped, true);
    assert.equal(s.reason, 'connected');
    assert.equal(s.rowId, 9);
});

test('connected is final: a later waiting or signed_in answer changes nothing', () => {
    let s = core.nextState(fresh(), ok('connected', { row_id: 9 }));
    for (const later of [ok('waiting'), ok('signed_in'), null, { success: false }]) {
        const t = core.nextState(s, later);
        assert.equal(t.state, 'connected');
        assert.equal(t.stopped, true);
        assert.equal(t.reason, 'connected');
        assert.equal(t.rowId, 9);
    }
});

test('a page that opened already connected keeps watching and a waiting answer does not demote it', () => {
    const start = { state: 'connected', rowId: 4, stopped: false, reason: '' };
    let s = core.nextState(start, ok('waiting', { row_id: 4 }));
    assert.equal(s.state, 'connected');
    assert.equal(s.stopped, false);
    s = core.nextState(s, ok('signed_in', { app: 'Cursor' }));
    assert.equal(s.state, 'connected', 'signed_in never replaces connected');
    assert.equal(s.stopped, false);
    s = core.nextState(s, ok('connected', { row_id: 8 }));
    assert.equal(s.stopped, true);
    assert.equal(s.rowId, 8);
});

test('signed_in goes back to waiting when the grant is gone', () => {
    let s = core.nextState(fresh(), ok('signed_in'));
    s = core.nextState(s, ok('waiting'));
    assert.equal(s.state, 'waiting');
});

test('one failed answer keeps polling, two in a row stop with expired', () => {
    let s = core.nextState(fresh(), null);
    assert.equal(s.stopped, false);
    s = core.nextState(s, { success: false, data: { message: 'x' } });
    assert.equal(s.stopped, true);
    assert.equal(s.reason, 'expired');
});

test('a good answer between two failures resets the count', () => {
    let s = core.nextState(fresh(), null);
    s = core.nextState(s, ok('waiting'));
    s = core.nextState(s, null);
    assert.equal(s.stopped, false);
    s = core.nextState(s, undefined);
    assert.equal(s.stopped, true);
    assert.equal(s.reason, 'expired');
});

test('malformed answers count as failures', () => {
    for (const bad of [{}, { success: true }, { success: true, data: {} }, { success: true, data: { state: 'bogus' } }, 'text', 7]) {
        let s = core.nextState(fresh(), bad);
        assert.equal(s.state, 'waiting', JSON.stringify(bad));
        s = core.nextState(s, bad);
        assert.equal(s.stopped, true, JSON.stringify(bad));
        assert.equal(s.reason, 'expired');
    }
});

test('a stopped state never changes again', () => {
    const s = core.nextState(core.nextState(fresh(), null), null);
    assert.equal(s.stopped, true);
    const t = core.nextState(s, ok('connected', { row_id: 12 }));
    assert.equal(t.state, 'waiting');
    assert.equal(t.reason, 'expired');
});

test('nextState does not change its input', () => {
    const prev = Object.freeze(fresh());
    core.nextState(prev, ok('signed_in'));
    core.nextState(prev, null);
});

test('shouldPoll', () => {
    assert.equal(core.shouldPoll(1000, true, false), true);
    assert.equal(core.shouldPoll(600000, true, false), true);
    assert.equal(core.shouldPoll(600001, true, false), false);
    assert.equal(core.shouldPoll(1000, false, false), false);
    assert.equal(core.shouldPoll(1000, true, true), false);
});

test('format fills %s and %1$s', () => {
    assert.equal(core.format('%s has signed in.', 'Claude'), 'Claude has signed in.');
    assert.equal(core.format('%1$s ran %2$s now', 'Claude', 'list'), 'Claude ran list now');
    assert.equal(core.format('%2$s then %1$s', 'a', 'b'), 'b then a');
    assert.equal(core.format('100%', 'x'), '100%');
});

const i18n = {
    waiting: 'Waiting…', waitingSub: 'Checks often.', signedIn: '%s has signed in.', connected: 'Connected',
    connectedSub: '%1$s ran %2$s a few seconds ago.', unknownAssistant: 'Your assistant', stopped: 'Still nothing.', expired: 'Could not check.'
};

test('statusView words each state', () => {
    assert.deepEqual(core.statusView('waiting', {}, i18n), { title: 'Waiting…', line: 'Checks often.' });
    assert.deepEqual(core.statusView('signed_in', { app: 'Claude' }, i18n), { title: 'Claude has signed in.', line: '' });
    assert.deepEqual(core.statusView('signed_in', { app: '' }, i18n), { title: 'Your assistant has signed in.', line: '' });
    assert.deepEqual(core.statusView('connected', { client: 'Cursor', endpoint: 'list_divi_pages' }, i18n), { title: 'Connected', line: 'Cursor ran list_divi_pages a few seconds ago.' });
    assert.deepEqual(core.statusView('connected', { client: '', endpoint: 'x' }, i18n).line, 'Your assistant ran x a few seconds ago.');
    assert.deepEqual(core.statusView('connected', { client: 'Cursor', endpoint: '' }, i18n), { title: 'Connected', line: '' });
    assert.deepEqual(core.statusView('timeout', {}, i18n), { title: 'Still nothing.', line: '' });
    assert.deepEqual(core.statusView('expired', {}, i18n), { title: 'Could not check.', line: '' });
});

test('statusView never returns markup it was not given and does not throw on odd input', () => {
    const v = core.statusView('signed_in', { app: '<b>x</b>' }, i18n);
    assert.equal(v.title, '<b>x</b> has signed in.');
    assert.doesNotThrow(() => core.statusView('connected', null, i18n));
    assert.doesNotThrow(() => core.statusView('nonsense', undefined, i18n));
});

test('parseBaseline survives junk', () => {
    assert.deepEqual(core.parseBaseline('{"row_id":9,"row_ts":1700000000,"families":["a","b"]}'), { row_id: 9, row_ts: 1700000000, families: ['a', 'b'] });
    const empty = { row_id: 0, row_ts: 0, families: [] };
    for (const bad of ['', 'not json', 'null', '[]', '{"row_id":"x","families":"y"}', null, undefined]) {
        const b = core.parseBaseline(bad);
        assert.equal(typeof b.row_id, 'number', String(bad));
        assert.ok(Array.isArray(b.families), String(bad));
    }
    assert.deepEqual(core.parseBaseline('nope'), empty);
    assert.deepEqual(core.parseBaseline('{"families":["a",3,null,"b"]}').families, ['a', 'b']);
});

test('arrowIndex moves within a radiogroup and wraps', () => {
    assert.equal(core.arrowIndex('ArrowRight', 0, 4), 1);
    assert.equal(core.arrowIndex('ArrowDown', 3, 4), 0);
    assert.equal(core.arrowIndex('ArrowLeft', 0, 4), 3);
    assert.equal(core.arrowIndex('ArrowUp', 2, 4), 1);
    assert.equal(core.arrowIndex('Home', 2, 4), 0);
    assert.equal(core.arrowIndex('End', 1, 4), 3);
    assert.equal(core.arrowIndex('Tab', 1, 4), -1);
    assert.equal(core.arrowIndex('ArrowRight', 0, 0), -1);
});

test('assistantFor: the address value of a choice', () => {
    assert.equal(core.assistantFor('claude', 'cursor'), 'claude');
    assert.equal(core.assistantFor('claude-code', 'gemini'), 'claude-code');
    assert.equal(core.assistantFor('other', 'gemini'), 'gemini');
    assert.equal(core.assistantFor('other', 'bogus'), 'cursor');
    assert.equal(core.assistantFor('other', ''), 'cursor');
});

if (failed) {
    console.log('\n' + failed + ' failed');
    process.exit(1);
}
console.log('\nall passed');
