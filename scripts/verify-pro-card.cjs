#!/usr/bin/env node
/*
 * Dev-only live gate of the add-on card on the free plugin's Dashboard: drives the REAL screen of the Docker dev site
 * in a headless browser.
 *
 *   node scripts/verify-pro-card.cjs            (needs `make up`; Playwright from ../layoutlab)
 *
 * What it proves, on the real database and the real admin-post handlers:
 *   1. with the Pro add-on active there is no card; with it hidden (a cookie the temporary mu-plugin reads) the
 *      default text shows with its link, "Maybe later" and "Don't ask again";
 *   2. each text wins in the documented order as the usage log gains the signals that select it
 *      (created, edited, styles, menu (the site's real menu), text, components (forced through the six-hour cache:
 *      this site has no Divi Component), fields, shop);
 *   3. "Maybe later" hides the card for 30 days for that user only (a second administrator still sees it), stores
 *      the text that was put off, and when the 30 days have passed a DIFFERENT text shows;
 *   4. "Don't ask again" hides it for good; a tampered `variant` value is dropped; the old one-line flag of earlier
 *      versions still means "don't ask again";
 *   5. no sideways scrolling at 1280 and 400 px, no console error, no PHP message from this plugin.
 *
 * What it changes and puts back: the usage log (exported, emptied, restored byte for byte), the first administrator's
 * two card meta values, two cache values (transients), one throwaway administrator (deleted), one temporary mu-plugin
 * (removed), two admin session tokens (destroyed). Dev site only (localhost). ONE gate at a time.
 *
 * Env: PLAYWRIGHT_PATH, AIED_SITE (default http://localhost:8181), AIED_SHOTS (screenshot dir).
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
const SHOTS = process.env.AIED_SHOTS || fs.mkdtempSync(path.join(os.tmpdir(), 'aied-card-'));
if (!/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/.test(SITE)) {
  console.error('Dev site only (localhost). Refusing ' + SITE);
  process.exit(2);
}
const { chromium } = require(PW);

const DASH = SITE + '/wp-admin/admin.php?page=ai-editor-divi5&tab=dashboard';
const TABLE_SUFFIX = 'ai_editor_divi5_usage';
const MU_FILE = '/var/www/html/wp-content/mu-plugins/aied-card-gate.php';
const MU_LOG = '/var/www/html/wp-content/aied-card-gate.log';
const PLUGIN_DIR = '/wp-content/plugins/jhmg-ai-editor-for-divi-5/';
const TOKEN = crypto.randomBytes(6).toString('hex');

const TITLE = {
  default: 'Restyle a whole site in one step',
  created: 'Building a whole site?',
  edited: 'Several pages, one look',
  styles: 'Your colours and fonts',
  menu: 'Want a mega menu?',
  text: 'Same change on many pages?',
  components: 'Editing a Divi Component?',
  fields: 'Filling in custom fields?',
  shop: 'Changing prices or products?',
};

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
const usageFingerprint = () => wpEval('global $wpdb; $t=$wpdb->prefix."' + TABLE_SUFFIX + '"; $r=$wpdb->get_results("SELECT * FROM $t ORDER BY id",ARRAY_A); $ai=$wpdb->get_var($wpdb->prepare("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s",$t)); echo md5(json_encode($r))." ".count($r)." ".$ai;');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const fails = [];
let passes = 0;
function check(ok, label, detail) {
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (!ok && detail !== undefined ? '  ' + JSON.stringify(detail).slice(0, 400) : ''));
  if (ok) passes++; else fails.push(label);
}
const section = (name) => console.log('\n── ' + name);

/** Log rows as the plugin's own tracker does. */
function addRows(endpoint, result, pageIds) {
  const ids = pageIds && pageIds.length ? pageIds : [null];
  wpEval(ids.map((id) => 'AiEditorDivi5\\WP\\UsageTracker::log(' + JSON.stringify(endpoint) + ',' + (id === null ? 'null' : id) + ',' + JSON.stringify(result) + ');').join(''));
}
const setCache = (key, value) => wpEval(value === null ? 'delete_transient(' + JSON.stringify(key) + ');' : 'set_transient(' + JSON.stringify(key) + ',' + JSON.stringify(value) + ',3600);');
const meta = (uid) => JSON.parse(wpEval('echo json_encode([get_user_meta(' + uid + ',"aied_pro_card",true), get_user_meta(' + uid + ',"aied_pro_card_dismissed",true)]);'));

(async () => {
  const state = { dump: null, before: null, mu: false, sessions: [], browser: null, metaBefore: null, tmpUser: 0 };
  try {
    section('Setup');
    state.before = usageFingerprint();
    state.dump = wp(['db', 'export', '--tables=' + wpEval('global $wpdb; echo $wpdb->prefix;') + TABLE_SUFFIX, '-']);
    check(/CREATE TABLE/.test(state.dump), 'setup: the usage log is exported (rows: ' + state.before.split(' ')[1] + ')');
    state.metaBefore = wpEval('echo json_encode([get_user_meta(1,"aied_pro_card",true), get_user_meta(1,"aied_pro_card_dismissed",true)]);');
    wpEval('delete_user_meta(1,"aied_pro_card"); delete_user_meta(1,"aied_pro_card_dismissed");');

    // Temporary mu-plugin: hides the Pro add-on from the active list for requests that carry the cookie, and logs PHP messages.
    rootWrite(MU_FILE, "<?php\n// Temporary: written by scripts/verify-pro-card.cjs (run " + TOKEN + ") and removed when it ends.\n"
      + "add_filter( 'option_active_plugins', static function ( $p ) { return isset( $_COOKIE['aied_card_nopro'] ) && is_array( $p ) ? array_values( array_diff( $p, [ 'jhmg-ai-editor-for-divi-5-pro/jhmg-ai-editor-for-divi-5-pro.php' ] ) ) : $p; } );\n"
      + "set_error_handler( static function ( $no, $str, $file, $line ) { @file_put_contents( '" + MU_LOG + "', json_encode( [ $no, $str, $file, $line ], JSON_UNESCAPED_SLASHES ) . \"\\n\", FILE_APPEND ); return false; } );\n");
    state.mu = true;

    wpEval('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}' + TABLE_SUFFIX + '");');
    setCache('aied_note_menu', '0');
    setCache('aied_note_components', '0');

    function session(uid) {
      const s = JSON.parse(wpEval('$u=' + uid + ';$e=time()+3600;$t=WP_Session_Tokens::get_instance($u)->create($e);echo json_encode(["token"=>$t,"cookies"=>[[AUTH_COOKIE,wp_generate_auth_cookie($u,$e,"auth",$t)],[LOGGED_IN_COOKIE,wp_generate_auth_cookie($u,$e,"logged_in",$t)]]]);'));
      state.sessions.push([uid, s.token]);
      return s;
    }
    const s1 = session(1);
    state.tmpUser = parseInt(wpEval('$id=wp_insert_user(["user_login"=>"aied_card_' + TOKEN + '","user_pass"=>wp_generate_password(24),"user_email"=>"aied-card-' + TOKEN + '@example.invalid","role"=>"administrator"]); echo is_wp_error($id)?0:$id;'), 10);
    check(state.tmpUser > 0, 'setup: a throwaway administrator exists');
    const s2 = session(state.tmpUser);

    const browser = await chromium.launch();
    state.browser = browser;
    const errors = [];
    async function ctxFor(sess, nopro, width) {
      const ctx = await browser.newContext({ viewport: { width: width || 1280, height: 1000 } });
      const cookies = sess.cookies.map(([name, value]) => ({ name, value, url: SITE }));
      if (nopro) cookies.push({ name: 'aied_card_nopro', value: '1', url: SITE });
      await ctx.addCookies(cookies);
      return ctx;
    }
    async function open(ctx) {
      const page = await ctx.newPage();
      page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
      page.on('pageerror', (e) => errors.push(String(e)));
      const res = await page.goto(DASH, { waitUntil: 'load' });
      return { page, status: res.status() };
    }
    const cardTitle = async (page) => (await page.locator('.aied-procard h3').count()) ? (await page.locator('.aied-procard h3').first().innerText()).trim() : null;

    const withPro = await ctxFor(s1, false);
    const ctx1 = await ctxFor(s1, true);

    section('1. Pro active hides the card; hidden Pro shows the default text');
    let { page, status } = await open(withPro);
    check(status === 200 && (await cardTitle(page)) === null, '1: with the Pro add-on active the Dashboard has no add-on card');
    await page.close();
    ({ page } = await open(ctx1));
    check((await cardTitle(page)) === TITLE.default, '1: with no signals the default text shows', await cardTitle(page));
    const link = await page.locator('.aied-procard a.button').first().getAttribute('href');
    check(/^https:\/\/divi5lab\.com\//.test(link || ''), '1: the button links to divi5lab.com', link);
    check(await page.locator('.aied-procard button:has-text("Maybe later")').count() === 1 && await page.locator('.aied-procard button:has-text("Don\'t ask again")').count() === 1, '1: "Maybe later" and "Don\'t ask again" are there');
    await page.locator('.aied-procard').screenshot({ path: path.join(SHOTS, 'default-1280.png') });
    const overflow1280 = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check(overflow1280 <= 0, '5: no sideways scrolling at 1280 px', overflow1280);
    await page.close();
    const small = await ctxFor(s1, true, 400);
    ({ page } = await open(small));
    // The card itself must fit; the page may scroll sideways for other reasons (WordPress's own admin at 400 px), so
    // the page is also measured with the card taken out, and the card may not add to it.
    const fit = await page.evaluate(() => {
      const card = document.querySelector('.aied-procard');
      const r = card.getBoundingClientRect();
      const widest = Math.max(...Array.from(card.querySelectorAll('*')).map((e) => e.getBoundingClientRect().right));
      const withCard = document.documentElement.scrollWidth - window.innerWidth;
      card.style.display = 'none';
      const withoutCard = document.documentElement.scrollWidth - window.innerWidth;
      card.style.display = '';
      return { right: Math.round(r.right), widest: Math.round(widest), vw: window.innerWidth, withCard, withoutCard };
    });
    check(fit.widest <= fit.vw, '5: the card and everything in it fit inside 400 px', fit);
    check(fit.withCard <= Math.max(0, fit.withoutCard), '5: the card adds no sideways scrolling at 400 px (page without it: ' + fit.withoutCard + ' px)', fit);
    check(await page.locator('.aied-procard button:has-text("Maybe later")').isVisible(), '5: "Maybe later" is visible at 400 px');
    await page.locator('.aied-procard').screenshot({ path: path.join(SHOTS, 'default-400.png') });
    await page.close();
    await small.close();

    section('2. The text follows the signals, in the documented order');
    async function expectTitle(variant, why) {
      const c = await ctxFor(s1, true);
      const o = await open(c);
      const got = await cardTitle(o.page);
      check(got === TITLE[variant], '2: ' + why + ' -> "' + TITLE[variant] + '"', got);
      await o.page.close();
      await c.close();
    }
    addRows('create_page', 'valid', [201, 202, 203]);
    await expectTitle('created', 'three pages created');
    addRows('update_layout', 'valid', [301, 302, 303]);
    await expectTitle('edited', 'three pages edited');
    addRows('list_global_styles', 'read');
    await expectTitle('styles', 'global styles read');
    setCache('aied_note_menu', null);
    await expectTitle('menu', 'the site\'s own menu has sub-items (detected, not forced)');
    addRows('edit_content', 'valid', [401, 402, 403]);
    await expectTitle('text', 'text edited on three pages');
    setCache('aied_note_components', '1');
    await expectTitle('components', 'a Component exists (forced through the cache: this site has none)');
    addRows('custom_fields', 'read');
    await expectTitle('fields', 'custom fields read');
    addRows('list_products', 'read');
    await expectTitle('shop', 'WooCommerce is active and a product was listed');

    section('3. Maybe later');
    let c = await ctxFor(s1, true);
    let o = await open(c);
    await o.page.locator('.aied-procard button:has-text("Maybe later")').click();
    await o.page.waitForLoadState('load');
    check((await cardTitle(o.page)) === null, '3: after "Maybe later" the card is gone');
    const m1 = meta(1)[0];
    const days = (m1.until - Math.floor(Date.now() / 1000)) / 86400;
    check(m1.status === 'later' && m1.last === 'shop' && days > 29.9 && days < 30.1, '3: stored "later" until 30 days, remembering the text put off', m1);
    await o.page.close();
    await c.close();
    const c2 = await ctxFor(s2, true);
    const o2 = await open(c2);
    check((await cardTitle(o2.page)) === TITLE.shop, '3: a second administrator still sees the card');
    await o2.page.close();
    await c2.close();
    wpEval('update_user_meta(1,"aied_pro_card",["status"=>"later","until"=>time()-5,"last"=>"shop"]);');
    c = await ctxFor(s1, true);
    o = await open(c);
    check((await cardTitle(o.page)) === TITLE.fields, '3: after 30 days a DIFFERENT text shows (not the one put off)', await cardTitle(o.page));

    section('4. Don\'t ask again, tampering and the old flag');
    // A tampered variant: submit the real form with a bad value through the same session.
    const nonce = await o.page.locator('form:has(input[value="ai_editor_divi5_pro_card_later"]) input[name="_wpnonce"]').first().inputValue();
    const post = await c.request.post(SITE + '/wp-admin/admin-post.php', { form: { action: 'ai_editor_divi5_pro_card_later', _wpnonce: nonce, variant: 'evil"><b>x</b>' }, maxRedirects: 0 });
    check(post.status() === 302, '4: the handler redirects', post.status());
    const m2 = meta(1)[0];
    check(m2.status === 'later' && m2.last === '', '4: a tampered variant is stored as nothing', m2);
    wpEval('delete_user_meta(1,"aied_pro_card");');
    await o.page.reload({ waitUntil: 'load' });
    await o.page.locator('.aied-procard button:has-text("Don\'t ask again")').click();
    await o.page.waitForLoadState('load');
    check((await cardTitle(o.page)) === null, '4: after "Don\'t ask again" the card is gone');
    const m3 = meta(1)[0];
    check(m3.status === 'done', '4: stored "done"', m3);
    wpEval('update_user_meta(1,"aied_pro_card",["status"=>"done","until"=>0,"last"=>""]);');
    await o.page.reload({ waitUntil: 'load' });
    check((await cardTitle(o.page)) === null, '4: still gone on the next visit');
    await o.page.close();
    await c.close();
    wpEval('delete_user_meta(1,"aied_pro_card"); update_user_meta(1,"aied_pro_card_dismissed",1);');
    c = await ctxFor(s1, true);
    o = await open(c);
    check((await cardTitle(o.page)) === null, '4: the old dismissed flag of earlier versions still hides the card');
    await o.page.close();
    await c.close();

    section('5. Console and PHP messages');
    check(errors.length === 0, '5: no console error', errors.slice(0, 3));
    const log = rootRead(MU_LOG).split('\n').filter((l) => l.trim());
    const ours = log.filter((l) => l.includes(PLUGIN_DIR));
    check(ours.length === 0, '5: no PHP warning, notice or deprecation from this plugin', ours.slice(0, 3));
    console.log('Screenshots: ' + SHOTS);
  } catch (e) {
    check(false, 'script error: ' + (e && e.stack ? e.stack.split('\n').slice(0, 3).join(' | ') : e));
  } finally {
    section('Restore');
    try { if (state.browser) await state.browser.close(); } catch (e) { /* closing */ }
    if (state.mu) { rootRemove(MU_FILE); rootRemove(MU_LOG); }
    for (const [uid, token] of state.sessions) {
      try { wpEval('WP_Session_Tokens::get_instance(' + uid + ')->destroy(' + JSON.stringify(token) + ');'); } catch (e) { console.log('WARNING could not destroy a gate session'); }
    }
    if (state.tmpUser > 0) {
      try { wpEval('require_once ABSPATH."wp-admin/includes/user.php"; $u=get_user_by("id",' + state.tmpUser + '); if($u && 0===strpos($u->user_login,"aied_card_")) wp_delete_user(' + state.tmpUser + ');'); } catch (e) { console.log('WARNING could not delete the throwaway administrator'); }
      check(wpEval('echo get_user_by("id",' + state.tmpUser + ') ? "still" : "gone";') === 'gone', 'restore: the throwaway administrator is deleted');
    }
    if (state.metaBefore !== null) {
      const [a, b] = JSON.parse(state.metaBefore);
      wpEval('delete_user_meta(1,"aied_pro_card"); delete_user_meta(1,"aied_pro_card_dismissed");' + (a !== '' ? 'update_user_meta(1,"aied_pro_card",json_decode(' + JSON.stringify(JSON.stringify(a)) + ',true));' : '') + (b !== '' ? 'update_user_meta(1,"aied_pro_card_dismissed",' + JSON.stringify(b) + ');' : ''));
      check(wpEval('echo json_encode([get_user_meta(1,"aied_pro_card",true), get_user_meta(1,"aied_pro_card_dismissed",true)]);') === state.metaBefore, 'restore: the first administrator\'s card meta is as found');
    }
    setCache('aied_note_menu', null);
    setCache('aied_note_components', null);
    if (state.dump) {
      try { wp(['db', 'query'], state.dump); } catch (e) { console.log('WARNING usage log restore failed: ' + e.message); }
      check(usageFingerprint() === state.before, 'restore: the usage log is back exactly (rows, count, AUTO_INCREMENT)');
    }
    check(rootRead(MU_FILE) === '' && rootRead(MU_LOG) === '', 'restore: the temporary mu-plugin and its log are gone');
  }
  console.log('\n' + passes + ' PASS, ' + fails.length + ' FAIL');
  process.exit(fails.length ? 1 : 0);
})();
