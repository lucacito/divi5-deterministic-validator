'use strict';
/*
 * Live gate for the Pro tool create_post (a draft blog Post from a Divi Library layout; the client's HTML goes into the BODY layer).
 *
 *   node scripts/verify-pro-create-post.cjs                  run the gate
 *   node scripts/verify-pro-create-post.cjs --clean-orphans  delete every leftover `aied createpost ` post, layout and user
 *
 * What it does: starts ONE helper WP-CLI container that mounts THIS checkout's Pro add-on, free plugin and scripts over the dev site's
 * WordPress volume (the compose containers mount the main checkout, whose Pro add-on has no create_post), runs the PHP stage
 * (scripts/verify-pro-create-post.php: layouts, dry run, create, REST and MCP parity, the rendered front end, a hostile body, permissions,
 * token reuse, undo, the container layout, the Theme Builder template, Suggestion mode, kses), then opens the three posts it left in a
 * real browser at 1280 and 400 px (admin session of user 1) and checks overflow, one h1, no console error and no PHP text, then
 * cleans up and removes the helper container. Dev site only (localhost). ONE gate at a time. No Make target (the owner's Makefile is
 * not edited by this work). Needs the free plugin and the Pro add-on active on the dev site; no licence is needed.
 */
const fs = require('fs');
const path = require('path');
const { execFileSync, spawnSync } = require('child_process');
const SW = require('./verify-pro-switch-design.cjs');

const HELPER = 'aied_createpost_wpcli';
const WIDTHS = [1280, 400];
const isRunToken = (s) => typeof s === 'string' && /^\d+-[0-9a-f]{6}$/.test(s);

/** The .env of the checkout that runs the compose stack (a worktree has none of its own). */
function mainEnv(root) {
  for (const p of [path.join(root, '.env'), path.resolve(root, '..', '..', '..', '.env')]) {
    if (fs.existsSync(p)) {
      const env = {};
      for (const line of fs.readFileSync(p, 'utf8').split('\n')) {
        const m = /^([A-Z0-9_]+)=(.*)$/.exec(line.trim());
        if (m) env[m[1]] = m[2].replace(/^["']|["']$/g, '');
      }
      return env;
    }
  }
  return {};
}

/** One browser verdict for one rendered post: [[code, detail]] problems. */
function pageProblems(r) {
  const out = [];
  if (!r.status || r.status >= 400) out.push(['http', 'status ' + r.status]);
  if (!r.hasContent) out.push(['empty', 'no .et-l--post content on the page']);
  if (r.overflow > 1) out.push(['overflow', `the page is ${r.overflow}px wider than the window`]);
  if (r.h1 !== 1) out.push(['h1', `${r.h1} h1 elements (expected 1)`]);
  if (r.php) out.push(['php', r.php]);
  for (const e of r.consoleErrors || []) out.push(['console', e]);
  return out;
}

module.exports = { pageProblems, isRunToken };

if (require.main === module) main().catch((e) => { console.log('ERROR script: ' + (e && e.stack ? e.stack : e)); process.exit(1); });

async function main() {
  const ROOT = path.resolve(__dirname, '..');
  const PW = process.env.PLAYWRIGHT_PATH || [path.resolve(ROOT, '..', 'layoutlab'), path.resolve(ROOT, '..', '..', '..', '..', 'layoutlab')].map((d) => path.join(d, 'node_modules', 'playwright')).find((d) => fs.existsSync(d)) || 'playwright';
  const SITE = (process.env.AIED_SITE || 'http://localhost:8181').replace(/\/$/, '');
  const { devSiteOnly, loginSession, endSession, watchConsole } = require('./lib/throwaway-pages.cjs');
  const { PHP_ERROR } = require('./lib/recipe-checks.cjs');
  devSiteOnly(SITE);

  const args = process.argv.slice(2);
  const cleanOrphans = args.includes('--clean-orphans');
  if (args.some((a) => a !== '--clean-orphans')) { console.error('usage: node scripts/verify-pro-create-post.cjs [--clean-orphans]'); process.exit(2); }

  let others = [];
  try { others = SW.parsePgrep(execFileSync('pgrep', ['-fl', 'node .*scripts/verify-'], { encoding: 'utf8' }), process.pid); } catch (e) { others = []; }
  if (others.length) { console.error('Another gate is running (one at a time):\n' + others.join('\n')); process.exit(2); }

  const RUN = process.pid + '-' + require('crypto').randomBytes(3).toString('hex');
  const OUT_DIR = path.join(ROOT, 'dist', 'create-post');
  const env = mainEnv(ROOT);

  // ---- the helper container: this checkout's code over the dev site's volume -------------------------------------------------
  const docker = (...a) => execFileSync('docker', a, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] }).trim();
  function startHelper() {
    try { docker('rm', '-f', HELPER); } catch (e) { /* none */ }
    const network = docker('inspect', 'divi5val_wpcli', '--format', '{{range $k,$v := .NetworkSettings.Networks}}{{$k}}{{end}}').split(/\s+/)[0];
    const volume = docker('inspect', 'divi5val_wpcli', '--format', '{{range .Mounts}}{{if eq .Destination "/var/www/html"}}{{.Name}}{{end}}{{end}}');
    if (!network || !volume) throw new Error('the dev site containers are not running (make up)');
    const plug = '/var/www/html/wp-content/plugins/';
    docker('run', '-d', '--name', HELPER, '--user', '33:33', '--network', network,
      '-e', 'WORDPRESS_DB_HOST=' + (env.WORDPRESS_DB_HOST || 'db:3306'), '-e', 'WORDPRESS_DB_NAME=' + (env.WORDPRESS_DB_NAME || 'wordpress'),
      '-e', 'WORDPRESS_DB_USER=' + (env.WORDPRESS_DB_USER || 'wpuser'), '-e', 'WORDPRESS_DB_PASSWORD=' + (env.WORDPRESS_DB_PASSWORD || ''),
      '-v', volume + ':/var/www/html',
      '-v', path.join(ROOT, 'wp-plugin') + ':' + plug + 'jhmg-ai-editor-for-divi-5:ro',
      '-v', path.join(ROOT, 'pro-addon') + ':' + plug + 'jhmg-ai-editor-for-divi-5-pro:ro',
      '-v', path.join(ROOT, 'scripts') + ':/scripts:ro',
      '-v', path.join(ROOT, 'pro-addon', 'tests', 'fixtures') + ':/fixtures/create-post:ro',
      '--entrypoint', 'tail', 'wordpress:cli-php8.3', '-f', '/dev/null');
  }
  const stopHelper = () => { try { docker('rm', '-f', HELPER); } catch (e) { /* already gone */ } };
  const wp = (...a) => execFileSync('docker', ['exec', '-i', HELPER, 'php', '-d', 'memory_limit=1G', '/usr/local/bin/wp', '--path=/var/www/html', ...a], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }).trim();

  /** One PHP stage. Prints PASS/FAIL per check and returns { passes, failures, info }. */
  function phpStage(stage, token) {
    const r = spawnSync('docker', ['exec', '-i', HELPER, 'php', '-d', 'memory_limit=1G', '/usr/local/bin/wp', '--path=/var/www/html', 'eval-file', '/scripts/verify-pro-create-post.php', stage, token, '--user=1'], { encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 });
    const parsed = SW.parsePhpOutput(r.stdout);
    console.log(`-- stage ${stage}`);
    for (const c of parsed.checks) console.log(`${c.ok ? 'PASS' : 'FAIL'} ${c.label}` + (!c.ok && c.detail ? ` (${c.detail})` : ''));
    for (const [k, v] of Object.entries(parsed.info)) if (k !== 'ids') console.log(`NOTE ${k}: ${typeof v === 'string' ? v : JSON.stringify(v)}`);
    for (const o of parsed.other.slice(0, 12)) console.log('NOTE php: ' + o.slice(0, 300));
    if (r.error) console.log('FAIL could not run docker: ' + r.error.message);
    const passes = parsed.checks.filter((c) => c.ok).length;
    const failedChecks = parsed.checks.length - passes;
    const extra = SW.stageProblems(stage, parsed, r.error || r.status === null ? 1 : r.status).slice(failedChecks);
    for (const p of extra) console.log('FAIL ' + p);
    return { passes, failures: failedChecks + extra.length, info: parsed.info };
  }

  if (cleanOrphans) {
    startHelper();
    let code = 1;
    try { const r = phpStage('cleanup', 'all'); code = r.failures === 0 ? 0 : 1; } finally { stopHelper(); }
    process.exit(code);
  }

  let passes = 0;
  let failures = 0;
  let browser = null;
  let session = null;
  let cleaned = false;
  const cleanup = () => {
    if (cleaned) return;
    cleaned = true;
    try { const r = phpStage('cleanup', RUN); passes += r.passes; failures += r.failures; } catch (e) { failures++; console.log('WARNING PHP cleanup failed: ' + (e && e.message ? e.message : e)); }
  };
  for (const sig of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
    process.on(sig, () => { console.log('\n' + sig + ': cleaning up'); try { cleanup(); } finally { stopHelper(); } process.exit(sig === 'SIGINT' ? 130 : 143); });
  }

  try {
    console.log(`create_post gate, run ${RUN}`);
    startHelper();
    const ran = phpStage('run', RUN);
    passes += ran.passes;
    failures += ran.failures;

    // ---- the real browser: the three posts the PHP stage left ----
    const ids = ran.info && ran.info.ids;
    if (!ids || !ids.main || !ids.hostile || !ids.container) {
      failures++;
      console.log('FAIL the PHP stage did not leave the three posts to render');
    } else {
      const { chromium } = require(PW);
      browser = await chromium.launch({ handleSIGINT: false, handleSIGTERM: false, handleSIGHUP: false });
      session = loginSession(wp);
      fs.mkdirSync(OUT_DIR, { recursive: true });
      let measured = 0;
      for (const [label, id] of Object.entries(ids)) {
        for (const width of WIDTHS) {
          const ctx = await browser.newContext({ viewport: { width, height: 900 } });
          try {
            await ctx.addCookies(session.cookies.map(([n, value]) => ({ name: n, value, url: SITE })));
            const p = await ctx.newPage();
            const consoleErrors = watchConsole(p, SITE);
            const resp = await p.goto(`${SITE}/?p=${id}&preview=true`, { waitUntil: 'load' });
            await p.addStyleTag({ content: '#wpadminbar{display:none!important}html{margin-top:0!important}*,*::before,*::after{animation:none!important;transition:none!important}' });
            await p.waitForTimeout(800);
            await p.evaluate(async () => { for (let y = 0; y < document.documentElement.scrollHeight; y += 400) { window.scrollTo(0, y); await new Promise((r) => setTimeout(r, 60)); } window.scrollTo(0, 0); });
            await p.waitForTimeout(600);
            const html = await p.content();
            const php = PHP_ERROR.map((re) => re.exec(html)).find(Boolean);
            const m = await p.evaluate(() => ({
              hasContent: !!document.querySelector('.et-l--post'),
              overflow: document.documentElement.scrollWidth - window.innerWidth,
              h1: document.querySelectorAll('h1').length,
            }));
            try { await p.screenshot({ path: path.join(OUT_DIR, `${width}-${label}.png`), fullPage: true }); } catch (e) { console.log(`WARNING screenshot failed for ${label}/${width}`); }
            const problems = pageProblems({ status: resp ? resp.status() : 0, ...m, php: php ? php[0].replace(/\s+/g, ' ').slice(0, 160) : null, consoleErrors: [...new Set(consoleErrors)].slice(0, 3) });
            measured++;
            if (!problems.length) { passes++; console.log(`PASS the ${label} post renders at ${width}px: content, no overflow, one h1, no PHP text, no console error`); }
            else { failures++; for (const [c, d] of problems) console.log(`FAIL render/${label}/${width} ${c}: ${d}`); }
          } finally {
            await ctx.close();
          }
        }
      }
      if (measured !== 6) { failures++; console.log(`FAIL only ${measured} of 6 renders were measured`); }
    }
  } catch (e) {
    console.log('ERROR script: ' + (e && e.stack ? e.stack : e));
    failures++;
  } finally {
    try { if (session) endSession(wp, session.token); } catch (e) { /* expires in an hour */ }
    if (browser) await browser.close();
    cleanup();
    stopHelper();
  }
  console.log(`\n${passes} PASS, ${failures} FAIL`);
  process.exit(failures === 0 ? 0 : 1);
}
