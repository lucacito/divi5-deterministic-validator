#!/usr/bin/env node
/**
 * Dev-only: the differential check of html_to_divi's style resolver against a real Chromium.
 *
 * For every case (an HTML page whose elements of interest carry role="k1", "k2" ...), it asks the PHP resolver what it claims
 * (scripts/html-styles-differential.php) and compares each CLAIMED value with getComputedStyle() in Chromium at 1280 px, light
 * scheme, motion allowed, no network. "unresolved", "no-value", "unknown" and a null box value are no claim.
 * With --strict a null padding, max width or radius must be the browser's 0px / none / 0px (use it only for cases whose marked
 * elements have no UA padding: div, span, p, section, h1-h6, a ...): it catches a rule the resolver wrongly said does not match.
 *
 *   node scripts/html-styles-differential.cjs corpus                 the recorded corpus (tests/Support/html-styles-browser-cases.php)
 *   node scripts/html-styles-differential.cjs <cases.json> [--strict] [--record <out.php>]
 *
 * --record writes the cases in the corpus format (name => [html, expectations]) when every claim is equal.
 * Exit 0 = every claimed value equal; 1 = a difference; 2 = usage.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

function loadPlaywright() {
  const tries = [process.env.PLAYWRIGHT_PATH, 'playwright', path.resolve(__dirname, '../../layoutlab/node_modules/playwright')].filter(Boolean);
  for (const t of tries) { try { return require(t); } catch (e) { /* next */ } }
  console.error('playwright not found: set PLAYWRIGHT_PATH'); process.exit(2);
}

const MEASURE = () => {
  const hex = (c) => {
    const m = /^rgba?\(\s*(\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\s*\)$/.exec(c);
    if (!m) return { raw: c };
    const a = m[4] === undefined ? 1 : parseFloat(m[4]);
    return { hex: '#' + [m[1], m[2], m[3]].map((v) => (+v).toString(16).padStart(2, '0')).join(''), alpha: a };
  };
  const out = {};
  for (const el of document.querySelectorAll('[role]')) {
    const role = el.getAttribute('role');
    if (out[role]) continue;
    const cs = getComputedStyle(el);
    out[role] = {
      color: hex(cs.color), background: hex(cs.backgroundColor), backgroundImage: cs.backgroundImage,
      family: cs.fontFamily, size: parseFloat(cs.fontSize), weight: parseInt(cs.fontWeight, 10), align: cs.textAlign,
      padding: { top: cs.paddingTop, right: cs.paddingRight, bottom: cs.paddingBottom, left: cs.paddingLeft },
      max_width: cs.maxWidth,
      radius: [cs.borderTopLeftRadius, cs.borderTopRightRadius, cs.borderBottomRightRadius, cs.borderBottomLeftRadius],
    };
  }
  return out;
};

const families = (s) => s.split(',').map((f) => f.trim().replace(/^["']|["']$/g, ''));
const px = (s) => (/^-?[\d.]+px$/.test(s) ? Math.floor(parseFloat(s) + 0.5) : null);

/** @returns list of difference strings for one element */
function compare(claim, got, strict) {
  const d = [];
  const no = (v) => v === 'unresolved' || v === 'no-value';
  let n = 0;
  if (!no(claim.color)) { n++; if (!(got.color.hex === claim.color && got.color.alpha === 1)) d.push(`color claimed ${claim.color} browser ${JSON.stringify(got.color)}`); }
  if (!no(claim.family)) { n++; const g = families(got.family); if (JSON.stringify(g.map((x) => x.toLowerCase())) !== JSON.stringify(claim.family.map((x) => x.toLowerCase()))) d.push(`family claimed ${JSON.stringify(claim.family)} browser ${got.family}`); }
  if (!no(claim.size)) { n++; if (Math.abs(got.size - claim.size) > 0.01) d.push(`size claimed ${claim.size} browser ${got.size}`); }
  if (!no(claim.weight)) { n++; if (got.weight !== claim.weight) d.push(`weight claimed ${claim.weight} browser ${got.weight}`); }
  if (!no(claim.align)) { n++; const a = got.align.replace(/^-webkit-/, ''); if (a !== claim.align) d.push(`align claimed ${claim.align} browser ${got.align}`); }
  if (claim.background !== 'unknown') {
    n++;
    if (claim.background === 'none') { if (!(got.background.alpha === 0)) d.push(`background claimed none browser ${JSON.stringify(got.background)}`); }
    else if (!(got.background.hex === claim.background && got.background.alpha === 1)) d.push(`background claimed ${claim.background} browser ${JSON.stringify(got.background)}`);
  }
  for (const side of ['top', 'right', 'bottom', 'left']) {
    const c = claim.padding[side];
    if (c === 'unresolved') continue;
    if (c === null) { if (strict) { n++; if (px(got.padding[side]) !== 0) d.push(`padding-${side} claimed nothing, browser ${got.padding[side]}`); } continue; }
    n++; if (px(got.padding[side]) !== c) d.push(`padding-${side} claimed ${c} browser ${got.padding[side]}`);
  }
  if (claim.max_width !== 'unresolved') {
    if (claim.max_width === null) { if (strict) { n++; if (got.max_width !== 'none') d.push(`max-width claimed nothing, browser ${got.max_width}`); } }
    else { n++; if (px(got.max_width) !== claim.max_width) d.push(`max-width claimed ${claim.max_width} browser ${got.max_width}`); }
  }
  if (claim.radius !== 'unresolved') {
    if (claim.radius === null) { if (strict) { n++; if (!got.radius.every((r) => px(r) === 0)) d.push(`radius claimed nothing, browser ${got.radius.join(' ')}`); } }
    else { n++; if (!got.radius.every((r, i) => px(r) === claim.radius[i])) d.push(`radius claimed ${JSON.stringify(claim.radius)} browser ${got.radius.join(' ')}`); }
  }
  return { d, n };
}

function phpExport(v, indent) {
  if (v === null) return 'NULL';
  if (typeof v === 'string') return "'" + v.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
  if (typeof v === 'number') return Number.isInteger(v) && !String(v).includes('.') ? String(v) : String(v);
  if (typeof v === 'boolean') return v ? 'true' : 'false';
  if (Array.isArray(v)) return 'array ( ' + v.map((x, i) => `${i} => ${phpExport(x)}, `).join('') + ')';
  return 'array ( ' + Object.entries(v).map(([k, x]) => `'${k}' => ${phpExport(x)}, `).join('') + ')';
}
/** A float the resolver gives (size) must stay a float in PHP. */
function expectPhp(claims) {
  const fix = (c) => {
    const o = {};
    for (const [k, v] of Object.entries(c)) o[k] = v;
    return o;
  };
  return 'array ( ' + Object.entries(claims).map(([role, c]) => {
    const parts = Object.entries(fix(c)).map(([k, v]) => {
      if (k === 'size' && typeof v === 'number') return `'size' => ${Number.isInteger(v) ? v.toFixed(1) : String(v)}, `;
      return `'${k}' => ${phpExport(v)}, `;
    });
    return `'${role}' => array ( ${parts.join('')}), `;
  }).join('') + ')';
}

(async () => {
  const args = process.argv.slice(2);
  if (args.length === 0) { console.error('usage: html-styles-differential.cjs corpus|<cases.json> [--strict] [--record out.php]'); process.exit(2); }
  const strict = args.includes('--strict');
  const rec = args.includes('--record') ? args[args.indexOf('--record') + 1] : null;
  const only = args.includes('--only') ? args[args.indexOf('--only') + 1] : null;
  const raw = execFileSync('php', ['-d', 'memory_limit=-1', path.join(__dirname, 'html-styles-differential.php'), args[0]], { maxBuffer: 1 << 30 });
  const cases = JSON.parse(raw.toString('utf8'));
  const { chromium } = loadPlaywright();
  const browser = await chromium.launch();
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 }, colorScheme: 'light', reducedMotion: 'no-preference', offline: true, javaScriptEnabled: true });
  const page = await context.newPage();
  await page.route('**/*', (r) => (r.request().url() === 'about:blank' ? r.continue() : r.abort()));
  let values = 0, bad = 0, n = 0, skipped = 0;
  const lines = [];
  for (const [name, c] of Object.entries(cases)) {
    if (only && !name.includes(only)) continue;
    n++;
    if (c.error) { skipped++; continue; }
    // A fresh document for every case: document.write() into a reused one keeps Chromium's per-document style sheet cache, and a
    // sheet first parsed in standards mode is then reused as it is in a quirks-mode page (measured: .Lead stops matching).
    await page.goto('about:blank');
    await page.setContent(c.html, { waitUntil: 'domcontentloaded' });
    const got = await page.evaluate(MEASURE);
    for (const [role, claim] of Object.entries(c.claims)) {
      if (!got[role]) { // the browser has no such element: any claim is a difference
        const r = compare(claim, { color: {}, background: {}, family: '', size: NaN, weight: NaN, align: '', padding: {}, max_width: '', radius: ['', '', '', ''] }, false);
        if (r.n > 0 && JSON.stringify(claim) !== JSON.stringify({ color: 'unresolved', family: 'unresolved', size: 'unresolved', weight: 'unresolved', align: 'unresolved', background: 'unknown', padding: { top: 'unresolved', right: 'unresolved', bottom: 'unresolved', left: 'unresolved' }, max_width: 'unresolved', radius: 'unresolved' })) {
          const real = r.d.filter((x) => !/claimed nothing/.test(x));
          if (real.length) { bad += real.length; console.log(`DIFF ${name} ${role}: element missing in the browser: ${real.join('; ')}`); }
        }
        continue;
      }
      const r = compare(claim, got[role], strict);
      values += r.n;
      if (r.d.length) { bad += r.d.length; console.log(`DIFF ${name} ${role}: ${r.d.join('; ')}\n     ${c.html.slice(0, 600)}`); }
    }
    lines.push(`    ${phpExport(name)} => [ ${phpExport(c.html)}, ${expectPhp(c.claims)} ],`);
  }
  await browser.close();
  console.log(`${n} cases (${skipped} not parsed), ${values} claimed values, ${values - bad} equal, ${bad} different`);
  if (rec && bad === 0) { fs.writeFileSync(rec, lines.join('\n') + '\n'); console.log(`recorded ${lines.length} cases to ${rec}`); }
  process.exit(bad === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(2); });
