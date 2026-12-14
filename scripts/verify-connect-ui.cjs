#!/usr/bin/env node
/*
 * Dev-only live gate of the Connect tab: drives the REAL screen of the Docker dev site in a headless browser.
 *
 *   node scripts/verify-connect-ui.cjs            (needs `make up`; Playwright from ../layoutlab)
 *
 * It runs the pure tests (scripts/test-connect-ui.cjs) first, then eleven groups of checks:
 *    1. the default tab: Connect while no request was ever recorded, the Dashboard once one was;
 *    2. the four choices, the second-level choices, `assistant=` in the address, a reload keeps the choice;
 *    3. keyboard only: Tab into the radiogroup, an arrow key to ChatGPT, the panel follows, the focus is visible;
 *    4. "Turn on sign-in" in the Claude panel comes back to Connect with Claude chosen and the address shown;
 *       Settings shows the same switch as on; turned off again through the Settings card;
 *    5. the status: a wrong key (HTTP 401) leaves it waiting, a real tools/call list_divi_pages with the site's key
 *       turns it Connected without a reload within 15 s, the nav dot turns green and the "what next" box shows;
 *    6. Test connection on the Connect tab: healthy, wrong key (only in the page), and with the sign-in on;
 *    7. an http site: no "Easiest" tag, the Claude panel's computer route is open, ChatGPT says it needs https;
 *    8. no sideways scrolling at 1280, 782 and 400 px for every choice;
 *    9. JavaScript off: all seven panels are in the page and visible, the status words are the server's;
 *   10. a stopped session (a wrong nonce in the page): polling stops and the status says to reload;
 *   11. no console error and no PHP message (a temporary mu-plugin logs every warning, notice and deprecation,
 *       because WP_DEBUG is off on this site) on the Connect and Settings tabs.
 *
 * What it changes and puts back: the usage log is exported (held in memory) and emptied for the run, then restored
 * byte for byte (same rows, same AUTO_INCREMENT); the sign-in is switched on and off (left as found: it refuses to
 * start when it is on); a temporary mu-plugin and its log are written and removed; one admin session token is made
 * and destroyed. The admin cookie is held in memory only. Dev site only (localhost). ONE gate at a time.
 *
 * Env: PLAYWRIGHT_PATH, AIED_SITE (default http://localhost:8181), AIED_SHOTS (screenshot dir, default a new temp dir).
 */
'use strict';

const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');

const ROOT = path.resolve(__dirname, '..');
const PW = process.env.PLAYWRIGHT_PATH || path.resolve(ROOT, '..', 'layoutlab', 'node_modules', 'playwright');
const SITE = (process.env.AIED_SITE || 'http://localhost:8181').replace(/\/$/, '');
const SHOTS = process.env.AIED_SHOTS || fs.mkdtempSync(path.join(os.tmpdir(), 'aied-connect-'));

if (!/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/.test(SITE)) {
  console.error('Dev site only (localhost). Refusing ' + SITE);
  process.exit(2);
}

// The pure tests first: a broken core is not worth a browser run.
try {
  execFileSync(process.execPath, [path.join(__dirname, 'test-connect-ui.cjs')], { stdio: 'inherit' });
} catch (e) {
  console.error('scripts/test-connect-ui.cjs failed: the live gate does not run.');
  process.exit(1);
}

const { chromium } = require(PW);

const ADMIN = SITE + '/wp-admin/admin.php?page=ai-editor-divi5';
const CONNECT = ADMIN + '&tab=connect';
const SETTINGS = ADMIN + '&tab=settings';
const MCP = SITE + '/wp-json/ai-editor-divi5/v1/mcp';
const TABLE_SUFFIX = 'ai_editor_divi5_usage';
const MU_FILE = '/var/www/html/wp-content/mu-plugins/aied-connect-gate-errors.php';
const MU_LOG = '/var/www/html/wp-content/aied-connect-gate-errors.log';
const PLUGIN_DIR = '/wp-content/plugins/jhmg-ai-editor-for-divi-5/';
const TOKEN = crypto.randomBytes(6).toString('hex');
const WAITING = 'Waiting for your assistant’s first request…';
const EXPIRED = 'This page could not check any more. Reload it, or press Test connection.';

function wp(args, input) {
  return execFileSync('docker', ['compose', 'exec', '-T', 'wpcli', 'php', '-d', 'memory_limit=1G', '/usr/local/bin/wp', ...args],
    { cwd: ROOT, encoding: 'utf8', input, stdio: ['pipe', 'pipe', 'pipe'], maxBuffer: 256 * 1024 * 1024 }).trim();
}
const wpEval = (code) => wp(['eval', code]);
function rootWrite(file, code) {
  execFileSync('docker', ['compose', 'exec', '-T', '-u', '0', 'wpcli', 'sh', '-c', 'cat > "$0" && chmod 644 "$0"', file], { cwd: ROOT, input: code });
}
function rootRemove(file) {
  try { execFileSync('docker', ['compose', 'exec', '-T', '-u', '0', 'wpcli', 'rm', '-f', file], { cwd: ROOT }); } catch (e) { console.log('WARNING could not remove ' + file); }
}
function rootRead(file) {
  try { return execFileSync('docker', ['compose', 'exec', '-T', '-u', '0', 'wpcli', 'cat', file], { cwd: ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }); } catch (e) { return ''; }
}

const oauthOn = () => wpEval("echo AiEditorDivi5\\WP\\OAuthSettings::enabled() ? 'on' : 'off';") === 'on';
/** Rows (in id order), count and AUTO_INCREMENT of the usage table: equal fingerprints = the same table. */
const usageFingerprint = () => wpEval('global $wpdb; $t=$wpdb->prefix."' + TABLE_SUFFIX + '"; $r=$wpdb->get_results("SELECT * FROM $t ORDER BY id",ARRAY_A); $ai=$wpdb->get_var($wpdb->prepare("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s",$t)); echo md5(json_encode($r))." ".count($r)." ".$ai;');
const usageCount = () => parseInt(wpEval('global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}' + TABLE_SUFFIX + '");'), 10);
/** What else must be the same afterwards: the API key and its user, the sign-in option, the number of posts and users. */
const siteFingerprint = () => wpEval('global $wpdb; echo md5((string)get_option("ai_editor_divi5_api_key")."|".get_option("ai_editor_divi5_api_user_id")."|".wp_json_encode(get_option("ai_editor_divi5_oauth_enabled"))."|".$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}")."|".$wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}")."|".$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"));');

const fails = [];
let passes = 0;
function check(ok, label, detail) {
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (!ok && detail !== undefined ? '  ' + JSON.stringify(detail).slice(0, 400) : ''));
  if (ok) passes++; else fails.push(label);
}
const section = (name) => console.log('\n── ' + name);
/**
 * The logged PHP messages, one JSON array [type, message, file, line] per line. A line that does not parse is kept as
 * "ours" (fail closed). `ours` = the file is inside this plugin's folder.
 */
function phpMessages(text) {
  return String(text).split('\n').filter((l) => l.trim() !== '').map((l) => {
    let e = null;
    try { e = JSON.parse(l); } catch (x) { /* below */ }
    if (!Array.isArray(e) || typeof e[2] !== 'string') return { raw: l.slice(0, 200), message: l, ours: true };
    return { type: e[0], message: String(e[1]), file: e[2], line: e[3], ours: e[2].includes(PLUGIN_DIR) };
  });
}
const ourPhpMessages = (text) => phpMessages(text).filter((m) => m.ours);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** One JSON-RPC tools/call list_divi_pages to the MCP address; returns the HTTP status and the parsed body. */
async function mcpCall(key) {
  const res = await fetch(MCP, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: 'Bearer ' + key, 'User-Agent': 'aied-connect-gate' },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'list_divi_pages', arguments: {} } }),
  });
  let body = null;
  try { body = JSON.parse(await res.text()); } catch (e) { /* reported by the caller */ }
  return { status: res.status, body };
}

(async () => {
  const state = { usageDump: null, usageBefore: null, siteBefore: null, oauthWasOn: null, mu: false, session: null, browser: null };
  try {
    section('Setup');
    state.oauthWasOn = oauthOn();
    if (state.oauthWasOn) throw new Error('The sign-in is on; switch it off first (the gate turns it on and off itself)');
    state.siteBefore = siteFingerprint();
    state.usageBefore = usageFingerprint();
    // The exact table (structure, rows and AUTO_INCREMENT), held in memory and put back at the end.
    state.usageDump = wp(['db', 'export', '--tables=' + wpEval('global $wpdb; echo $wpdb->prefix;') + TABLE_SUFFIX, '-']);
    check(/CREATE TABLE/.test(state.usageDump) && /AUTO_INCREMENT=\d+/.test(state.usageDump), 'setup: the usage log is exported (rows: ' + state.usageBefore.split(' ')[1] + ')');
    const apiKey = wpEval('echo get_option("ai_editor_divi5_api_key");');
    check(/^[A-Za-z0-9]{32,}$/.test(apiKey), 'setup: the site has an API key (not printed)');

    // Temporary PHP message logger (WP_DEBUG is off on this site).
    rootWrite(MU_FILE, "<?php\n// Temporary: written by scripts/verify-connect-ui.cjs (run " + TOKEN + ") and removed when it ends.\n"
      // One logging function for the handler, the shutdown hook and the self-test, so the self-test sees the same encoding.
      + "$aied_gate_log = static function ( $no, $str, $file, $line ) { @file_put_contents( '" + MU_LOG + "', json_encode( [ $no, $str, $file, $line ], JSON_UNESCAPED_SLASHES ) . \"\\n\", FILE_APPEND ); };\n"
      + "set_error_handler( static function ( $no, $str, $file, $line ) use ( $aied_gate_log ) { $aied_gate_log( $no, $str, $file, $line ); return false; } );\n"
      + "register_shutdown_function( static function () use ( $aied_gate_log ) { $e = error_get_last(); if ( $e && in_array( $e['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ], true ) ) { $aied_gate_log( $e['type'], $e['message'], $e['file'], $e['line'] ); } } );\n"
      + "if ( isset( $_GET['aied_gate_selftest'] ) && '" + TOKEN + "' === $_GET['aied_gate_selftest'] ) {\n"
      + "  trigger_error( 'aied gate self-test " + TOKEN + "', E_USER_NOTICE );\n"
      + "  // Positive control: an entry whose file is inside this plugin, written by the same function as a real notice.\n"
      + "  $aied_gate_log( E_USER_NOTICE, 'aied gate self-test plugin-path " + TOKEN + "', WP_PLUGIN_DIR . '/jhmg-ai-editor-for-divi-5/src/AdminPage.php', 1 );\n"
      + "}\n");
    state.mu = true;
    await fetch(SITE + '/?aied_gate_selftest=' + TOKEN);
    const selfLog = rootRead(MU_LOG);
    check(selfLog.includes('aied gate self-test ' + TOKEN), 'setup: the temporary PHP message logger is active in web requests (self-test notice logged)');
    // The filter used by check 11 must select a notice from this plugin and nothing else.
    const selfOurs = ourPhpMessages(selfLog);
    check(selfOurs.length === 1 && selfOurs[0].message === 'aied gate self-test plugin-path ' + TOKEN,
      'setup: the PHP message filter selects a logged notice from this plugin\'s folder and not one from the mu-plugin', selfOurs);

    // Empty log for the run (put back at the end).
    wpEval('AiEditorDivi5\\WP\\UsageTracker::clear();');
    check(usageCount() === 0, 'setup: the usage log is empty for the run');

    // wp-admin needs the auth cookie as well as the logged-in cookie (both carry one session token). Memory only.
    const sess = JSON.parse(wpEval('$u=1;$e=time()+3600;$t=WP_Session_Tokens::get_instance($u)->create($e);echo json_encode(["token"=>$t,"cookies"=>[[AUTH_COOKIE,wp_generate_auth_cookie($u,$e,"auth",$t)],[LOGGED_IN_COOKIE,wp_generate_auth_cookie($u,$e,"logged_in",$t)]]]);'));
    state.session = sess.token;

    const browser = await chromium.launch();
    state.browser = browser;
    const errors = [];
    const htmlProblems = [];
    async function newContext(opts) {
      const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 }, ...(opts || {}) });
      await ctx.addCookies(sess.cookies.map(([name, value]) => ({ name, value, url: SITE })));
      return ctx;
    }
    async function newPage(ctx) {
      const pg = await ctx.newPage();
      pg.on('pageerror', (e) => errors.push(String(e)));
      // Probes and the stopped-session check provoke 401/403 answers on purpose; the browser logs those as "Failed to load resource".
      pg.on('console', (m) => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) errors.push(m.text()); });
      pg.on('response', async (r) => {
        const u = r.url();
        if (u.startsWith(ADMIN) && r.request().resourceType() === 'document') {
          try {
            const html = await r.text();
            const m = html.match(/<b>(Warning|Notice|Deprecated|Fatal error|Parse error)<\/b>:[^<]{0,200}/);
            if (m) htmlProblems.push(u + ' ' + m[0]);
          } catch (e) { /* redirects have no body */ }
        }
      });
      return pg;
    }
    const ctx = await newContext();
    let page = await newPage(ctx);

    const visibleGroups = (pg) => pg.$$eval('.aied-connect-group', (els) => els.filter((e) => e.offsetParent !== null || e.getClientRects().length).map((e) => e.getAttribute('data-group')));
    const visiblePanels = (pg) => pg.$$eval('.aied-connect-panel', (els) => els.filter((e) => e.getClientRects().length > 0).map((e) => e.getAttribute('data-assistant')));
    const param = (pg) => new URL(pg.url()).searchParams.get('assistant');
    const activeTab = (pg) => pg.$eval('.aied-nav__item.is-active', (a) => new URL(a.href).searchParams.get('tab')).catch(() => null);

    // ── 1a
    section('1. The default tab (no request recorded)');
    await page.goto(ADMIN);
    check(await activeTab(page) === 'connect' && await page.locator('#aied-connect').count() === 1, '1: with no request recorded, the plugin menu opens on Connect', { tab: await activeTab(page) });
    check(await page.locator('.aied-nav__dot--wait').count() === 1 && await page.locator('.aied-nav__dot--ok').count() === 0, '1: the nav dot is amber (waiting)');
    check(await page.$eval('#aied-connect-status', (e) => e.getAttribute('data-state')) === 'waiting', '1: the status starts as waiting');
    check(/checks every few seconds/.test(await page.locator('#aied-connect-status-line').innerText()), '1: with JavaScript on, the "checks every few seconds" line is added');
    // The "MCP is an open standard" box sits apart from the choices (its own margin, not the card's p rule).
    const gap = await page.evaluate(() => document.querySelector('.aied-connect-reassure').getBoundingClientRect().top - document.querySelector('.aied-connect-choices').getBoundingClientRect().bottom);
    check(gap >= 10, '1: the "MCP is an open standard" box keeps its gap below the choices (' + gap + ' px)', gap);
    await page.screenshot({ path: path.join(SHOTS, '1-connect-default-1280.png'), fullPage: true });

    // ── 2
    section('2. Choices and panels');
    await page.goto(CONNECT);
    check(JSON.stringify(await visibleGroups(page)) === '["claude"]' && JSON.stringify(await visiblePanels(page)) === '["claude"]', '2: with no assistant named, only the Claude panel shows', { g: await visibleGroups(page), p: await visiblePanels(page) });
    for (const [group, expectPanel] of [['chatgpt', 'chatgpt'], ['claude-code', 'claude-code'], ['other', 'cursor'], ['claude', 'claude']]) {
      await page.locator(`.aied-choice[data-group="${group}"]`).click();
      const g = await visibleGroups(page);
      const p = await visiblePanels(page);
      const checked = await page.$$eval('.aied-choice[aria-checked="true"]', (els) => els.map((e) => e.getAttribute('data-group')));
      check(JSON.stringify(g) === JSON.stringify([group]) && JSON.stringify(p) === JSON.stringify([expectPanel]) && JSON.stringify(checked) === JSON.stringify([group]) && param(page) === expectPanel,
        `2: choice "${group}" shows exactly its panel (${expectPanel}), is the one checked, and the address says assistant=${expectPanel}`, { g, p, checked, assistant: param(page) });
    }
    await page.locator('.aied-choice[data-group="other"]').click();
    for (const sub of ['vscode', 'gemini', 'other', 'cursor']) {
      await page.locator(`.aied-subchoice[data-assistant="${sub}"]`).click();
      const p = await visiblePanels(page);
      const checked = await page.$$eval('.aied-subchoice[aria-checked="true"]', (els) => els.map((e) => e.getAttribute('data-assistant')));
      check(JSON.stringify(p) === JSON.stringify([sub]) && JSON.stringify(checked) === JSON.stringify([sub]) && param(page) === sub, `2: second-level choice "${sub}" shows exactly its panel and the address says assistant=${sub}`, { p, checked, assistant: param(page) });
    }
    await page.locator('.aied-subchoice[data-assistant="gemini"]').click();
    await page.reload();
    check(JSON.stringify(await visiblePanels(page)) === '["gemini"]' && await page.$eval('.aied-choice[data-group="other"]', (e) => e.getAttribute('aria-checked')) === 'true'
      && await page.$eval('.aied-subchoice[data-assistant="gemini"]', (e) => e.getAttribute('aria-checked')) === 'true', '2: a reload keeps the second-level choice (Gemini)', { p: await visiblePanels(page) });
    await page.locator('.aied-choice[data-group="chatgpt"]').click();
    await page.reload();
    check(JSON.stringify(await visiblePanels(page)) === '["chatgpt"]' && param(page) === 'chatgpt', '2: a reload keeps the first-level choice (ChatGPT)', { p: await visiblePanels(page) });
    await page.goto(CONNECT + '&assistant=nonsense');
    check(JSON.stringify(await visiblePanels(page)) === '["claude"]', '2: an unknown assistant in the address falls back to Claude');

    // ── 3
    section('3. Keyboard only');
    await page.goto(CONNECT);
    await page.evaluate(() => { if (document.activeElement) document.activeElement.blur(); });
    let reached = null;
    for (let i = 0; i < 400; i++) {
      await page.keyboard.press('Tab');
      reached = await page.evaluate(() => {
        const a = document.activeElement;
        return a && a.classList && a.classList.contains('aied-choice') ? a.getAttribute('data-group') : null;
      });
      if (reached) break;
    }
    check(reached === 'claude', '3: Tab reaches the radiogroup on its checked choice (Claude)', { reached });
    await page.keyboard.press('ArrowRight');
    const kb = await page.evaluate(() => {
      const a = document.activeElement;
      const cs = a ? getComputedStyle(a) : null;
      return {
        group: a && a.getAttribute('data-group'),
        checked: a && a.getAttribute('aria-checked'),
        focusVisible: !!(a && a.matches(':focus-visible')),
        outline: cs ? cs.outlineStyle + ' ' + cs.outlineWidth : '',
      };
    });
    check(kb.group === 'chatgpt' && kb.checked === 'true', '3: ArrowRight moves the focus to ChatGPT and checks it', kb);
    check(JSON.stringify(await visiblePanels(page)) === '["chatgpt"]' && param(page) === 'chatgpt', '3: the panel follows the arrow key (ChatGPT) and the address too', { p: await visiblePanels(page) });
    check(kb.focusVisible && !/^none/.test(kb.outline) && !/ 0px$/.test(kb.outline), '3: the focus is visible (:focus-visible with an outline)', kb);
    await page.locator('.aied-connect-choices').screenshot({ path: path.join(SHOTS, '3-keyboard-focus.png') });
    await page.keyboard.press('Tab');
    const left = await page.evaluate(() => !!(document.activeElement && document.activeElement.classList.contains('aied-choice')));
    check(!left, '3: one more Tab leaves the radiogroup (only the checked choice is in the tab order)');

    // ── 7
    section('7. An http site');
    await page.goto(CONNECT);
    check(await page.locator('.aied-choice__tag').count() === 0, '7: no "Easiest" tag on an http site');
    check(await page.locator('.aied-connect-group[data-group="claude"] details.aied-connect-computer').count() === 1
      && await page.$eval('.aied-connect-group[data-group="claude"] details.aied-connect-computer', (d) => d.open) === true
      && await page.locator('.aied-connect-group[data-group="claude"] details.aied-connect-computer .aied-snippet').isVisible(), '7: the Claude panel\'s computer route is open with its snippet visible');
    check(/does not start with https/.test(await page.locator('.aied-connect-panel[data-assistant="claude"]').innerText()), '7: the Claude panel says the address does not start with https');
    await page.locator('.aied-choice[data-group="chatgpt"]').click();
    check(/needs a public https address/i.test(await page.locator('.aied-connect-panel[data-assistant="chatgpt"]').innerText()), '7: the ChatGPT panel says it needs a public https address');
    check(await page.locator('#aied-connect-address').count() === 0 && /appears here once sign-in is on/.test(await page.locator('.aied-connect-panel[data-assistant="claude"]').textContent()), '7: while sign-in is off no address is shown, the panel says when it appears');

    // ── 8
    section('8. Widths');
    for (const width of [1280, 782, 400]) {
      await page.setViewportSize({ width, height: 900 });
      for (const a of ['claude', 'chatgpt', 'claude-code', 'cursor', 'vscode', 'gemini', 'other']) {
        await page.goto(CONNECT + '&assistant=' + a);
        const m = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, iw: window.innerWidth }));
        check(m.sw <= m.iw && m.iw === width, `8: ${width} px, ${a}: no sideways scrolling (scrollWidth ${m.sw} <= ${m.iw})`, m);
        if (a === 'claude' || a === 'cursor') await page.screenshot({ path: path.join(SHOTS, `8-${width}-${a}.png`), fullPage: true });
      }
    }
    await page.setViewportSize({ width: 1280, height: 1000 });

    // ── 9
    section('9. JavaScript off');
    const noJs = await newContext({ javaScriptEnabled: false });
    const pj = await newPage(noJs);
    await pj.goto(CONNECT + '&assistant=chatgpt');
    const panels = await visiblePanels(pj);
    check(JSON.stringify([...panels].sort()) === JSON.stringify(['chatgpt', 'claude', 'claude-code', 'cursor', 'gemini', 'other', 'vscode']), '9: all seven panels are in the page and visible', panels);
    check(JSON.stringify((await visibleGroups(pj)).sort()) === JSON.stringify(['chatgpt', 'claude', 'claude-code', 'other']), '9: all four groups are visible');
    check((await pj.locator('#aied-connect-status-title').innerText()).trim() === WAITING && (await pj.locator('#aied-connect-status-line').textContent()).trim() === ''
      && await pj.$eval('#aied-connect-status', (e) => e.getAttribute('data-state')) === 'waiting', '9: the status words are the server\'s (waiting, no "checks every few seconds" line)');
    check(!(await pj.locator('#aied-test-connection').isVisible()), '9: Test connection (which needs JavaScript) stays hidden');
    const sw9 = await pj.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);
    check(sw9, '9: no sideways scrolling without JavaScript');
    await pj.screenshot({ path: path.join(SHOTS, '9-no-js.png'), fullPage: true });
    await pj.close();

    // ── 10
    section('10. A stopped session');
    const p10 = await newPage(ctx);
    const polls = [];
    p10.on('request', (r) => { if (r.url().includes('admin-ajax.php') && String(r.postData() || '').includes('ai_editor_divi5_connect_status')) polls.push(Date.now()); });
    const answers403 = [];
    p10.on('response', (r) => { if (r.url().includes('admin-ajax.php') && r.status() === 403) answers403.push(r.status()); });
    await p10.goto(CONNECT);
    await p10.evaluate(() => { window.aiedConnect.nonce = 'not-the-nonce'; });
    let stopped = true;
    try { await p10.waitForFunction(() => document.getElementById('aied-connect-status').getAttribute('data-state') === 'stopped', null, { timeout: 25000 }); } catch (e) { stopped = false; }
    check(stopped, '10: with a wrong nonce the status stops');
    check((await p10.locator('#aied-connect-status-title').innerText()).trim() === EXPIRED, '10: the status says to reload ("' + EXPIRED + '")', await p10.locator('#aied-connect-status-title').innerText());
    check(answers403.length >= 2, '10: the server refused the wrong nonce (403) at least twice', answers403.length);
    const before10 = polls.length;
    await sleep(10000);
    check(before10 >= 2 && polls.length === before10, '10: no more requests in the 10 s after it stopped (' + before10 + ' sent before)', { before10, after: polls.length });
    await p10.locator('#aied-connect-check').screenshot({ path: path.join(SHOTS, '10-stopped.png') });
    await p10.close();

    // ── 4
    section('4. Sign-in from the Claude panel');
    await page.close();
    page = await newPage(ctx);
    await page.goto(CONNECT + '&assistant=claude');
    await Promise.all([
      // The page is already on tab=connect, so wait for the form's navigation itself (POST, redirect, GET).
      page.waitForNavigation({ timeout: 30000, waitUntil: 'load' }),
      page.locator('.aied-connect-panel[data-assistant="claude"] form.aied-signin-on button[type="submit"]').click(),
    ]);
    check(oauthOn(), '4: "Turn on sign-in" switched the sign-in on');
    const u4 = new URL(page.url());
    check(u4.searchParams.get('tab') === 'connect' && u4.searchParams.get('assistant') === 'claude', '4: it comes back to Connect with assistant=claude', page.url().replace(SITE, ''));
    check(JSON.stringify(await visiblePanels(page)) === '["claude"]' && await page.$eval('.aied-choice[data-group="claude"]', (e) => e.getAttribute('aria-checked')) === 'true', '4: Claude is the chosen panel');
    check(await page.locator('#aied-connect-address').isVisible() && (await page.locator('#aied-connect-address').innerText()).trim() === MCP, '4: #aied-connect-address shows the MCP address', await page.locator('#aied-connect-address').count());
    check(/Sign-in is on/.test(await page.locator('.aied-connect-panel[data-assistant="claude"]').innerText()), '4: the step says "Sign-in is on."');
    // A page that went through a form-submit redirect cannot be screenshotted here; a fresh one can.
    await page.close();
    page = await newPage(ctx);
    await page.goto(CONNECT + '&assistant=chatgpt');
    check(/Sign-in is on/.test(await page.locator('.aied-connect-panel[data-assistant="chatgpt"]').innerText()) && (await page.locator('.aied-connect-panel[data-assistant="chatgpt"] code.aied-connect-address').innerText()).trim() === MCP, '4: the ChatGPT panel shows the same switch on and the address');
    await page.goto(CONNECT + '&assistant=claude');
    await page.screenshot({ path: path.join(SHOTS, '4-claude-signin-on.png'), fullPage: true });
    await page.goto(SETTINGS);
    check(await page.locator('#aied-oauth-url').isVisible() && (await page.locator('#aied-oauth-url').innerText()).trim() === MCP
      && await page.locator('#aied-oauth-card button:has-text("Turn off and disconnect")').count() === 1, '4: Settings shows the same switch as on (address and the turn-off button)');

    // ── 6 (with the sign-in on)
    section('6. Test connection on Connect, with the sign-in on');
    await page.goto(CONNECT);
    await page.locator('#aied-test-connection-btn').click();
    await page.waitForSelector('.aied-test-finding', { timeout: 30000 });
    await page.waitForFunction(() => /Testing/.test(document.getElementById('aied-test-connection-btn').textContent) === false, null, { timeout: 30000 });
    let text = await page.locator('#aied-test-result').innerText();
    check(/Claude on the web can find the sign-in details/.test(text), '6: sign-in on: the sign-in details are found', text.replace(/\s+/g, ' ').slice(0, 200));
    await page.locator('#aied-test-connection').screenshot({ path: path.join(SHOTS, '6-test-with-signin.png') });

    // Turn off through the Settings card (confirm dialog).
    await page.goto(SETTINGS);
    page.once('dialog', (d) => d.accept());
    await page.locator('#aied-oauth-card button:has-text("Turn off and disconnect")').click();
    await page.waitForSelector('#aied-oauth-card button:has-text("Turn on sign-in for Claude and ChatGPT")', { timeout: 30000 });
    check(!oauthOn(), '4: turned off again through the Settings card');
    await page.close();
    page = await newPage(ctx);
    await page.goto(CONNECT + '&assistant=claude');
    check(await page.locator('#aied-connect-address').count() === 0 && await page.locator('.aied-connect-panel[data-assistant="claude"] form.aied-signin-on').count() === 1, '4: Connect shows the "Turn on sign-in" step again');

    // ── 5 (the log is still empty: Test connection's probes are ping and tools/list, which are not logged)
    section('5. The live status');
    wpEval('AiEditorDivi5\\WP\\UsageTracker::clear();');
    await page.close();
    page = await newPage(ctx);
    const polls5 = [];
    page.on('response', async (r) => {
      if (r.url().includes('admin-ajax.php') && String(r.request().postData() || '').includes('ai_editor_divi5_connect_status')) {
        try { polls5.push(await r.json()); } catch (e) { polls5.push(null); }
      }
    });
    await page.goto(CONNECT);
    await page.evaluate((t) => { window.__aiedNoReload = t; }, TOKEN);
    check(await page.$eval('#aied-connect-status', (e) => e.getAttribute('data-state')) === 'waiting', '5: the status starts as waiting');
    const rowsBefore = usageCount();
    // A wrong API key is refused with the published 403 "Invalid API key." (McpHandler::authenticate; 401 is kept
    // for a missing Authorization header and for a bad OAuth token). Both refusals are sent.
    const wrong = await mcpCall('not-the-key-' + TOKEN);
    check(wrong.status === 403 && wrong.body && /Invalid API key/.test(String(wrong.body.message || '')), '5: a tools/call with a wrong key is refused (HTTP 403 "Invalid API key.")', { status: wrong.status, body: wrong.body });
    const noKey = await fetch(MCP, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'list_divi_pages', arguments: {} } }) });
    check(noKey.status === 401, '5: a tools/call without a key gets HTTP 401', noKey.status);
    check(usageCount() === rowsBefore, '5: the refused calls wrote no usage row');
    await sleep(9500);
    check(polls5.length >= 2 && polls5.every((a) => a && a.success === true && a.data && a.data.state === 'waiting'), '5: the page asked at least twice and the server said waiting each time', polls5.slice(0, 3));
    check(await page.$eval('#aied-connect-status', (e) => e.getAttribute('data-state')) === 'waiting', '5: after the wrong key the status stays waiting');
    const real = await mcpCall(apiKey);
    const t0 = Date.now();
    check(real.status === 200 && real.body && real.body.result && !real.body.result.isError, '5: a real tools/call list_divi_pages with the site\'s key succeeds', { status: real.status, err: real.body && (real.body.error || (real.body.result && real.body.result.isError)) });
    let flipped = true;
    try { await page.waitForFunction(() => document.getElementById('aied-connect-status').getAttribute('data-state') === 'connected', null, { timeout: 15000 }); } catch (e) { flipped = false; }
    const took = Date.now() - t0;
    check(flipped, '5: the status turns connected within 15 s (' + took + ' ms)');
    check(await page.evaluate((t) => window.__aiedNoReload === t, TOKEN), '5: without a reload');
    check((await page.locator('#aied-connect-status-title').innerText()).trim() === 'Connected' && /list_pages/.test(await page.locator('#aied-connect-status-line').innerText()), '5: it says Connected and names the action', await page.locator('#aied-connect-status-line').innerText());
    check(await page.locator('.aied-nav__dot--ok').count() === 1 && await page.locator('.aied-nav__dot--wait').count() === 0, '5: the nav dot turns green');
    check(await page.locator('#aied-connect-after').isVisible(), '5: #aied-connect-after is visible');
    await page.waitForTimeout(800);
    await page.screenshot({ path: path.join(SHOTS, '5-connected-1280.png'), fullPage: true });
    const pollsAtConnect = polls5.length;
    await sleep(9000);
    check(polls5.length === pollsAtConnect, '5: once connected the page stops asking', { at: pollsAtConnect, now: polls5.length });

    // ── 1b
    section('1. The default tab (a request recorded)');
    await page.goto(ADMIN);
    check(await activeTab(page) === 'dashboard' && await page.locator('#aied-connect').count() === 0, '1: once a request was recorded, the plugin menu opens on the Dashboard', { tab: await activeTab(page) });
    check(await page.locator('.aied-nav__dot--ok').count() === 1, '1: the nav dot is green on the Dashboard too');
    await page.goto(CONNECT);
    check(await page.$eval('#aied-connect-status', (e) => e.getAttribute('data-state')) === 'connected' && await page.locator('#aied-connect-after').isVisible(), '1: Connect opened afterwards starts as Connected');
    const noJs2 = await newPage(noJs);
    await noJs2.goto(CONNECT);
    check((await noJs2.locator('#aied-connect-status-title').innerText()).trim() === 'Connected' && /list_pages/.test(await noJs2.locator('#aied-connect-status-line').innerText()), '9: without JavaScript a connected site shows the server\'s Connected line', await noJs2.locator('#aied-connect-status-line').innerText());
    await noJs2.close();
    await noJs.close();

    // ── 6
    section('6. Test connection on Connect');
    await page.goto(CONNECT);
    const btn = page.locator('#aied-test-connection-btn');
    check(await btn.isVisible(), '6: the Test connection button is visible on Connect (JavaScript on)');
    await btn.click();
    await page.waitForSelector('.aied-test-finding', { timeout: 30000 });
    text = await page.locator('#aied-test-result').innerText();
    check(/Connected: the address, the key and the permissions all work/.test(text), '6: healthy site: "Connected: the address, the key and the permissions all work"', text.replace(/\s+/g, ' ').slice(0, 200));
    check(await page.locator('.aied-test-finding--ok').count() >= 1, '6: healthy site: shown as a success state');
    check(/Test again/.test(await btn.innerText()), '6: the button now offers "Test again"');
    await page.locator('#aied-test-connection').screenshot({ path: path.join(SHOTS, '6-healthy.png') });
    // Wrong key: only in the page, nothing changes on the site.
    await page.evaluate(() => { document.getElementById('aied-api-key').dataset.key = 'not-the-key'; });
    await btn.click();
    await page.waitForFunction(() => document.querySelector('.aied-test-finding--error'), null, { timeout: 30000 });
    text = await page.locator('#aied-test-result').innerText();
    check(/did not accept the API key/.test(text), '6: wrong key: "did not accept the API key"', text.replace(/\s+/g, ' ').slice(0, 200));
    check(/RewriteRule/.test(text), '6: wrong key: the .htaccess lines are shown');
    check(await page.locator('.aied-test-finding--ok').count() === 0, '6: wrong key: no success line next to the error');
    check(await page.evaluate(() => document.querySelectorAll('#aied-test-result script, #aied-test-result img').length) === 0, '6: results contain no injected elements');
    await page.locator('#aied-test-connection').screenshot({ path: path.join(SHOTS, '6-wrong-key.png') });

    // ── 11
    section('11. Console and PHP messages');
    await page.goto(SETTINGS);
    check(await page.locator('#aied-test-connection-btn').count() === 0 && await page.locator('#aied-oauth-card').count() === 1 && await page.locator('#aied-toggle-key').count() === 1, '11: Settings loads (key row and sign-in card, no Test connection)');
    await page.goto(CONNECT);
    await page.waitForTimeout(1500);
    check(errors.length === 0, '11: no JavaScript error in the console on any page of the run', errors.slice(0, 5));
    check(htmlProblems.length === 0, '11: no PHP message printed in the Connect or Settings pages', htmlProblems.slice(0, 5));
    const all = phpMessages(rootRead(MU_LOG)).filter((m) => !String(m.message).includes('aied gate self-test'));
    const ours = all.filter((m) => m.ours);
    const log = all;
    check(ours.length === 0, '11: no PHP warning, notice or deprecation from this plugin in any request of the run', ours.slice(0, 5));
    if (log.length > ours.length) console.log(`(other code logged ${log.length - ours.length} PHP message(s); not this plugin's)`);
    console.log('Screenshots: ' + SHOTS);
  } catch (e) {
    check(false, 'script error: ' + (e && e.stack ? e.stack.split('\n').slice(0, 3).join(' | ') : e));
  } finally {
    section('Restore');
    try { if (state.browser) await state.browser.close(); } catch (e) { /* closing */ }
    try { if (oauthOn() && state.oauthWasOn === false) wpEval('AiEditorDivi5\\WP\\OAuthSettings::disable();'); } catch (e) { console.log('WARNING could not check the sign-in'); }
    if (state.mu) { rootRemove(MU_FILE); rootRemove(MU_LOG); }
    if (state.session) {
      try { wpEval('WP_Session_Tokens::get_instance(1)->destroy(' + JSON.stringify(state.session) + ');'); } catch (e) { console.log('WARNING could not destroy the gate session'); }
    }
    if (state.usageDump) {
      try { wp(['db', 'query'], state.usageDump); } catch (e) { console.log('WARNING usage log restore failed: ' + e.message); }
      check(usageFingerprint() === state.usageBefore, 'restore: the usage log is back exactly (rows, count, AUTO_INCREMENT)');
    }
    if (state.oauthWasOn === false) check(!oauthOn(), 'restore: the sign-in is off, as it was found');
    if (state.siteBefore) check(siteFingerprint() === state.siteBefore, 'restore: API key, its user, the sign-in option, posts and users are unchanged');
    check(rootRead(MU_FILE) === '' && rootRead(MU_LOG) === '', 'restore: the temporary mu-plugin and its log are gone');
  }
  console.log('\n' + passes + ' PASS, ' + fails.length + ' FAIL');
  process.exit(fails.length ? 1 : 0);
})();
