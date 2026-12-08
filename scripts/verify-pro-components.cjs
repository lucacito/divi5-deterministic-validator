'use strict';
/*
 * make verify-pro-components: the live gate of the Pro component tool on the dev site's real Divi.
 *
 * Two published pages use four real components (the builder's own exports). The pages are measured in a real browser as a
 * visitor sees them, the components are restyled and rewritten through the real tool (verify-pro-components.php), the
 * pages are measured again, every change is undone and measured once more. Then the builder opens an edited page, to show
 * it loads the new component. Dev site only; everything is removed.
 */
const path = require('path');
const fs = require('fs');
const crypto = require('crypto');
const { spawnSync } = require('child_process');
const { devSiteOnly, makeWp, loginSession, endSession } = require('./lib/throwaway-pages.cjs');

const ROOT = path.resolve(__dirname, '..');
const PW = process.env.PLAYWRIGHT_PATH || path.resolve(ROOT, '..', 'layoutlab', 'node_modules', 'playwright');
const SITE = (process.env.AIED_SITE || 'http://localhost:8181').replace(/\/$/, '');
const OUT = path.join(ROOT, 'dist', 'pro-components');
const RUN = crypto.randomBytes(5).toString('hex');
devSiteOnly(SITE);

let passes = 0;
let failures = 0;
const check = (ok, label, detail) => {
  if (ok) passes++; else failures++;
  console.log(`${ok ? 'PASS' : 'FAIL'} ${label}` + (!ok && detail !== undefined ? ` (${JSON.stringify(detail).slice(0, 300)})` : ''));
};

function stage(name) {
  const r = spawnSync('docker', ['compose', 'exec', '-T', 'wpcli', 'php', '-d', 'memory_limit=1G', '/usr/local/bin/wp', 'eval-file', '/scripts/verify-pro-components.php', name, RUN, '--user=1'], { cwd: ROOT, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  const info = {};
  let seen = 0;
  console.log(`-- stage ${name}`);
  for (const line of String(r.stdout).split('\n')) {
    const m = /^(PASS|FAIL) (.*)$/.exec(line);
    if (m) { seen++; if (m[1] === 'PASS') passes++; else failures++; console.log(line); continue; }
    const i = /^INFO (\S+) (.*)$/.exec(line);
    if (i) { info[i[1]] = i[2].trim(); continue; }
    if (line.trim()) console.log('NOTE php: ' + line.slice(0, 300));
  }
  if (r.status !== 0 || (seen === 0 && name !== 'cleanup')) { failures++; console.log(`FAIL stage ${name} exited ${r.status}: ${String(r.stderr).slice(-800)}`); }
  return info;
}

/** What a visitor sees on one page. */
async function measure(browser, url, label) {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  try {
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e.message).slice(0, 200)));
    const response = await page.goto(url, { waitUntil: 'load' });
    await page.waitForTimeout(800);
    const got = await page.evaluate(() => {
      const root = document.querySelector('.et-l--post');
      if (!root) return null;
      const headings = [...root.querySelectorAll('h1,h2,h3,h4')].map((h) => ({ text: h.textContent.trim(), color: getComputedStyle(h).color }));
      return {
        text: root.textContent.replace(/\s+/g, ' '),
        headings,
        sections: [...root.querySelectorAll('.et_pb_section')].map((s) => getComputedStyle(s).backgroundColor),
        buttons: [...root.querySelectorAll('.et_pb_button')].map((b) => b.textContent.trim() || b.value || ''),
        forms: root.querySelectorAll('.et_pb_contact_form').length,
      };
    });
    fs.mkdirSync(OUT, { recursive: true });
    await page.screenshot({ path: path.join(OUT, `${label}.png`), fullPage: true });
    const html = await page.content();
    check(response && response.status() === 200 && got && !/Fatal error|Warning: |critical error/.test(html) && errors.length === 0, `${label}: the page renders without errors`, { status: response && response.status(), errors });
    return got || { text: '', headings: [], sections: [], buttons: [], forms: 0 };
  } finally {
    await ctx.close();
  }
}

/** Opens the page in the Visual Builder and reads what the builder draws. */
async function builder(browser, wp, url) {
  const session = loginSession(wp);
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  try {
    await ctx.addCookies(session.cookies.map(([name, value]) => ({ name, value, url: SITE })));
    const page = await ctx.newPage();
    await page.goto(url + (url.includes('?') ? '&' : '?') + 'et_fb=1&PageSpeed=off', { waitUntil: 'load', timeout: 90000 });
    const end = Date.now() + 90000;
    let text = '';
    while (Date.now() < end) {
      text = '';
      for (const frame of page.frames()) {
        try { text += await frame.evaluate(() => document.body ? document.body.innerText : ''); } catch (e) { /* a frame navigating */ }
      }
      if (text.includes('Slot Button')) break;
      await page.waitForTimeout(2000);
    }
    await page.screenshot({ path: path.join(OUT, 'builder.png') });
    const saves = [];
    page.on('response', (r) => { if (r.request().method() === 'POST' && /sync-to-server|\/save|et_fb|et_builder/.test(r.url() + (r.request().postData() || '').slice(0, 200))) saves.push(`${r.status()} ${r.url().slice(SITE.length, SITE.length + 90)}`); });
    for (const frame of page.frames()) {
      const button = frame.getByRole('button', { name: 'Save', exact: true });
      try { if (await button.count()) { await button.first().click({ timeout: 5000 }); break; } } catch (e) { /* try the next frame */ }
    }
    await page.waitForTimeout(15000);
    return { text, saves };
  } finally {
    await ctx.close();
    endSession(wp, session.token);
  }
}

(async () => {
  const { chromium } = require(PW);
  const wp = makeWp(ROOT);
  let browser = null;
  try {
    console.log(`component gate, run ${RUN}`);
    const info = stage('setup');
    if (failures) return;
    browser = await chromium.launch();
    const a = info['url-page-a'];
    const b = info['url-page-b'];

    const a0 = await measure(browser, a, '1-a-before');
    const b0 = await measure(browser, b, '2-b-before');
    check(a0.text.includes('Component probe') && a0.buttons.includes('Slot Button') && a0.forms === 1, 'before: page A shows the component and its own Slot content', a0);
    check(b0.text.includes('Row component probe') && b0.text.includes('Module component probe') && b0.text.includes('Module body'), 'before: page B shows the row, module and nested components', b0.text);

    const edited = stage('edit');
    check(edited['rest-status'] === '200', 'the REST route answers', edited['rest-status']);

    const a1 = await measure(browser, a, '3-a-after');
    const b1 = await measure(browser, b, '4-b-after');
    const heading = a1.headings.find((h) => h.text === 'Restyled by the assistant');
    check(!!heading && !a1.text.includes('Component probe'), 'after: page A shows the new words', a1.text);
    check(!!heading && heading.color === 'rgb(255, 136, 0)', 'after: the heading has the new colour', heading);
    check(a1.sections.includes('rgb(18, 52, 86)') && !a0.sections.includes('rgb(18, 52, 86)'), 'after: the section has the new background', { before: a0.sections, after: a1.sections });
    check(a1.buttons.includes('Slot Button') && a1.forms === 1, 'after: page A keeps its own Slot content', a1);
    check(b1.buttons.includes('Added to the row') && !b0.buttons.includes('Added to the row'), 'after: the module added to the row component shows', b1.buttons);
    check(b1.text.includes('Module restyled once') && !b1.text.includes('Module component probe'), 'after: the module component changed everywhere, also inside the other component', b1.text);
    // page B also has its OWN "Module body" text outside any component: it must stay, the component's must go
    const count = (t, s) => t.split(s).length - 1;
    check(b1.text.includes('Outer body rewritten') && count(b0.text, 'Module body') === 2 && count(b1.text, 'Module body') === 1, 'after: the outer component changed and the page\'s own text stayed', { before: b0.text, after: b1.text });

    const seen = await builder(browser, wp, a);
    check(seen.text.includes('Restyled by the assistant') && seen.text.includes('Slot Button'), 'the Visual Builder opens the page with the edited component and the Slot content', seen.text.slice(0, 200));
    check(seen.saves.some((s) => s.startsWith('200 ')), 'the builder saved the page', seen.saves);
    console.log('NOTE builder requests: ' + seen.saves.join(' | '));
    const after = stage('afterbuilder');
    console.log(`NOTE after the builder save the page's stored copy was rewritten: ${after['page-rewritten']}, holds the new words: ${after['page-has-new-words']}`);

    stage('undo');
    const a2 = await measure(browser, a, '5-a-undone');
    const b2 = await measure(browser, b, '6-b-undone');
    // the contact form's captcha asks a new sum on every load
    const noSum = (t) => t.replace(/\d+ \+ \d+ =/, 'N + N =');
    check(noSum(a2.text) === noSum(a0.text) && JSON.stringify(a2.sections) === JSON.stringify(a0.sections) && JSON.stringify(a2.headings) === JSON.stringify(a0.headings), 'after undo: page A looks as before', { a0, a2 });
    check(b2.text === b0.text && JSON.stringify(b2.buttons) === JSON.stringify(b0.buttons), 'after undo: page B looks as before', { b0: b0.text, b2: b2.text });
  } catch (e) {
    failures++;
    console.log('FAIL ' + (e && e.stack ? e.stack : e));
  } finally {
    if (browser) await browser.close();
    stage('cleanup');
    console.log(`\n${passes} PASS, ${failures} FAIL`);
    process.exit(failures ? 1 : 0);
  }
})();
