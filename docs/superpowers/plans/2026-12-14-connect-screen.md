# Connect Screen Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the free plugin a guided "Connect" tab that leads with the sign-in route for Claude, shows live whether the assistant has signed in and made its first request, and bring the readme and divi5lab.com guides in line with it.

**Architecture:** A new render class `ConnectScreen` (fed by a plain context array, so it is unit-testable) and a pure `ConnectStatus` class behind one new admin-ajax action. `AdminPage` gains the tab, the default-tab rule and the status dot, and loses the six-tab connect card from Settings. A small `connect-core.js` (pure, node-tested) plus `connect.js` (DOM) switch panels and poll the status. No change to the MCP server, OAuth server, tools, REST or OpenAPI.

**Tech Stack:** PHP 8.1 (plugin sources), PHPUnit with the shims in `tests/bootstrap.php`, vanilla JS, Playwright (`scripts/*.cjs`) on the Docker dev site.

**Spec:** `docs/superpowers/specs/2026-12-14-connect-screen-design.md` (read it first; the approved mockup it names exists only in the MAIN checkout at `.superpowers/brainstorm/74497-1797258007/content/connect-screen.html`).

## Global Constraints

- Work on a branch `feat/connect-screen` in a separate git worktree created from `main` (commit 6a4e2e5 or later). The main checkout holds the owner's uncommitted Elegant Themes Marketplace work: never stage, edit or revert `marketplace/`, `scripts/*marketplace*`, `tests/MarketplaceProEditionTest.php`, the Makefile and `.gitignore` marketplace lines, `scripts/theme-packs/*`, `video explainer/`, `docs/launch/black-friday-2026.md`. Marketplace work and plugin work never share a commit.
- No `wp_remote_*`, cURL or any outgoing request from PHP. `tests/WpOrgComplianceTest.php` is never weakened; the only allowed change is one new `ALLOWED_HOSTS` entry: `'claude.ai' => 'the Connect screen links to Claude\'s own connector settings page (a link the user chooses to open, never fetched)'`.
- Sign-in (`ai_editor_divi5_oauth_enabled`) stays off by default and is only ever switched by the owner's click.
- Every user-facing string is translatable (text domain `jhmg-ai-editor-for-divi-5`); JS strings arrive through `wp_localize_script`. Plain words: "address" not "endpoint", "sign-in" not "OAuth".
- The validator (`src/`, `wp-plugin/validator/`) and `pro-addon/` are not touched.
- Existing snippet bytes from `AdminPage::connectClients()` do not change (`tests/ConnectClientsTest.php`).
- No version bump, zip rebuild, SVN, push or merge: the build stops at "ready to release, gates green". Commit messages end with `Co-Authored-By: Claude Fable 5.2 <noreply@anthropic.com>`.
- Run the free suite as `php -d memory_limit=-1 vendor/bin/phpunit`. Live gates: Docker dev site only, ONE gate at a time, everything restored.

## Review Focus

1. **The activity log is cleared while the Connect page is open** (`UsageTracker::clear()` is `TRUNCATE`, so ids restart below the baseline): the next successful request must still read as Connected. Pinned in Task 1 (`testARowAfterAClearedLogStillCounts`).
2. **The page stays open past the nonce's life or the admin logs out:** polling must stop with "Reload this page" instead of spinning forever. Pinned in Task 4 (`nextState` on a failed answer) and Task 5 (gate).
3. **A garbage `assistant` or `return_tab` value in the address or form:** falls back to `claude` / `settings`, never echoed. Pinned in Tasks 2 and 3.
4. **A site that is http, local or in a subfolder:** sign-in panels say plainly it cannot work (or is unverified for subfolders) and lead with the computer route; nothing is hidden. Pinned in Task 2 and Task 5 (the dev site is http).
5. **JavaScript off:** every panel is readable, stacked, and the status line shows the server-rendered state. Pinned in Task 2 (markup has no `hidden` panels) and Task 5.

---

### Task 1: Status evidence (`ConnectStatus`, usage query, ajax action)

**Files:**
- Create: `wp-plugin/src/ConnectStatus.php`
- Modify: `wp-plugin/src/UsageTracker.php` (add next to `lastRequest()`), `wp-plugin/src/AdminPage.php` (`register()`, new handler), `wp-plugin/src/autoload.php` if classes are listed there
- Test: `tests/ConnectStatusTest.php`, `tests/AdminLastRequestTest.php` (extend)

**Interfaces — Produces:**
- `UsageTracker::latestSuccess(): ?array{id:int, endpoint:string, client:string, age:int}`: newest row whose `result <> 'error'`; pure helper `UsageTracker::latestSuccessFromRow(?array $row): ?array`.
- `ConnectStatus::sanitizeFamilies(mixed $raw): array` → list of at most 50 strings matching `/^[0-9a-f]{32}$/`, anything else dropped.
- `ConnectStatus::state(int $sinceRowId, ?array $latest, array $knownFamilies, array $grants): array{state:string, row_id:int, client:string, endpoint:string, app:string}` where `$grants` is the output of `OAuthAdmin::rows()` (`family`, `app`, `user`, `since`). Rules: `connected` when `$latest` is not null and `$latest['id'] !== $sinceRowId`; else `signed_in` when some grant's `family` is not in `$knownFamilies` (`app` = that grant's app, newest first); else `waiting`. `row_id` is `$latest['id']` or 0.
- `ConnectStatus::baseline(?array $latest, array $grants): array{row_id:int, families:list<string>}`.
- Ajax action `ai_editor_divi5_connect_status` (POST `nonce`, `since`, `families` as a JSON list): `manage_options`, nonce `ai_editor_divi5_connect_status` checked with `check_ajax_referer(..., 'nonce', false)`, 403 JSON errors worded like `handleDiagnose()`. Grants are read only when `OAuthSettings::enabled()`. Success data = `ConnectStatus::state(...)`.

- [ ] **Step 1: Write the failing tests** in `tests/ConnectStatusTest.php`:

```php
public function testWaitingWhenNothingIsNew(): void {
    $s = ConnectStatus::state(7, ['id' => 7, 'endpoint' => 'list_pages', 'client' => 'Claude Desktop', 'age' => 900], ['a'], [['family' => 'a', 'app' => 'Claude', 'user' => 'U', 'since' => 1]]);
    $this->assertSame('waiting', $s['state']);
}
public function testANewerSuccessfulRowMeansConnected(): void {
    $s = ConnectStatus::state(7, ['id' => 8, 'endpoint' => 'list_pages', 'client' => 'Claude Desktop', 'age' => 2], [], []);
    $this->assertSame(['state' => 'connected', 'row_id' => 8, 'client' => 'Claude Desktop', 'endpoint' => 'list_pages', 'app' => ''], $s);
}
public function testARowAfterAClearedLogStillCounts(): void {
    $this->assertSame('connected', ConnectStatus::state(40, ['id' => 1, 'endpoint' => 'list_pages', 'client' => 'Claude Desktop', 'age' => 1], [], [])['state']);
}
public function testANewFamilyMeansSignedInNotConnected(): void {
    $s = ConnectStatus::state(0, null, ['a'], [['family' => 'b', 'app' => 'Claude', 'user' => 'U', 'since' => 5], ['family' => 'a', 'app' => 'Old', 'user' => 'U', 'since' => 1]]);
    $this->assertSame('signed_in', $s['state']); $this->assertSame('Claude', $s['app']);
}
public function testAKnownFamilyRotatingIsStillWaiting(): void {
    $this->assertSame('waiting', ConnectStatus::state(0, null, ['a'], [['family' => 'a', 'app' => 'Claude', 'user' => 'U', 'since' => 99]])['state']);
}
public function testFamiliesAreValidated(): void {
    $ok = str_repeat('a', 32);
    $this->assertSame([$ok], ConnectStatus::sanitizeFamilies([$ok, 'nope', 5, str_repeat('g', 32), ['x']]));
    $this->assertSame([], ConnectStatus::sanitizeFamilies('x'));
    $this->assertCount(50, ConnectStatus::sanitizeFamilies(array_fill(0, 80, $ok)));
}
```

Plus in `AdminLastRequestTest`: `latestSuccessFromRow(null)` is null; a row `['id'=>'9','endpoint'=>'list_pages','client'=>'','age'=>'3']` gives ints and strings; and a source assertion that the query contains `result <> 'error'` and that the handler source contains `current_user_can( 'manage_options' )` and the nonce name.

- [ ] **Step 2: Run** `php -d memory_limit=-1 vendor/bin/phpunit --filter 'ConnectStatusTest|AdminLastRequestTest'` — expected: FAIL (class not found).
- [ ] **Step 3: Implement** the three units above. The usage query follows `lastRequest()`'s style and phpcs comments.
- [ ] **Step 4: Run** the same filter — expected: PASS.
- [ ] **Step 5: Commit** `Connect screen: status evidence (latest successful request, new sign-in)`.

### Task 2: The screen (`ConnectScreen`)

**Files:**
- Create: `wp-plugin/src/ConnectScreen.php`
- Modify: `wp-plugin/src/AdminPage.php` (`connectClients()` gains one entry; `mcpSteps()`/`connectPanelBody()` content moves into `ConnectScreen`; `connectCard()` is deleted in Task 3)
- Test: `tests/ConnectScreenTest.php`, `tests/ConnectClientsTest.php` (extend)

**Interfaces — Consumes:** `AdminPage::connectClients()`, `AdminPage::lastRequestText()`, `ConnectStatus::baseline()`.

**Interfaces — Produces:**
- `AdminPage::connectClients()` adds key `'claude-code'`: `transport` `mcp`, `format` `command`, `guide` the Claude guide URL, `specUrl` null, `snippet` exactly `claude mcp add --transport http ai-editor-divi5 {mcpUrl} --header "Authorization: Bearer {key}"`. The six existing entries are byte-identical.
- `ConnectScreen::ASSISTANTS = ['claude','chatgpt','claude-code','cursor','vscode','gemini','other']`.
- `ConnectScreen::assistant(mixed $raw): string` (not a listed string → `claude`).
- `ConnectScreen::group(string $assistant): string` → `claude`, `chatgpt`, `claude-code`, or `other` (cursor, vscode, gemini, other).
- `ConnectScreen::context(): array` gathers WordPress state; `ConnectScreen::render(array $ctx): void` prints. Context keys: `assistant` (string), `clients` (from `connectClients`), `oauth_on` (bool), `https` (bool, issuer starts with `https://`), `subfolder` (bool, `OAuthConfig::homePath !== ''`), `resource` (string), `key` (string), `last` (`?array` from `UsageTracker::latestSuccess()`), `baseline` (`ConnectStatus::baseline`), `self_url` (string, the Connect tab URL without `assistant`).
- Markup contract (later tasks and the gate rely on these): wrapper `#aied-connect` with `data-assistant`; step-1 choices `button.aied-choice[data-group]` in a `role="radiogroup"`; second-level choices `button.aied-subchoice[data-assistant]`; panels `.aied-connect-panel[data-assistant]` (one per entry of `ASSISTANTS`, never server-`hidden`); sign-in toggle form `form.aied-signin-on` posting the existing action `ai_editor_divi5_oauth_toggle` with `turn_on=1`, `return_tab=connect`, `assistant=<current>`; the address `code#aied-connect-address`; the Claude link `a#aied-open-claude[href="https://claude.ai/customize/connectors"]` (`target="_blank" rel="noopener noreferrer"`, screen-reader "(opens in a new tab)"); status `#aied-connect-status[role="status"][aria-live="polite"][data-state]`; the Test connection block with today's ids (`#aied-test-connection`, `#aied-test-connection-btn`, `#aied-test-result`) and a hidden key carrier `#aied-api-key[data-key]` inside it (`admin.js` reads it); the after-connect block `#aied-connect-after` (suggested prompt + link to the Dashboard tab).
- Copy fixed by the spec: heading "Connect your AI assistant"; step titles "Which assistant do you use?", per-assistant step-2 title, "Check that it works"; choice labels and sub-lines from the spec's table; tag "Easiest: nothing to install" (only when `https`); Claude steps 1-4 as in the spec, with Claude's labels `Customize → Connectors → "+ Add" → "Add custom connector"`, `Continue`, `Add`, the Team/Enterprise line and the "menu names change" line; the collapsed `<details>` "My site is on my own computer, or has no https address" holding today's Claude Desktop content unchanged; status texts from the spec's table.
- Pre-fill link: check `https://claude.com/docs/connectors/building/directory-vs-custom` once. Only if that official page documents a link that pre-fills a custom connector's address, use it for `#aied-open-claude` (then update the href assertion and note the source in the class docblock); otherwise keep the plain link. Record the outcome in the task report.

- [ ] **Step 1: Write the failing tests** in `tests/ConnectScreenTest.php` (a helper `render(array $over = []): string` builds a context for `https://acme.example`, key `sk-test-abc123`, sign-in off, no last request):

```php
public function testAssistantFallsBackToClaude(): void {
    foreach (['', 'nope', null, ['claude'], '<script>'] as $bad) { $this->assertSame('claude', ConnectScreen::assistant($bad)); }
    $this->assertSame('gemini', ConnectScreen::assistant('gemini'));
    $this->assertSame('other', ConnectScreen::group('vscode'));
}
public function testEveryAssistantHasAPanelAndNoneIsHidden(): void {
    $html = $this->render();
    foreach (ConnectScreen::ASSISTANTS as $a) { $this->assertStringContainsString('class="aied-connect-panel" data-assistant="' . $a . '"', $html); }
    $this->assertStringNotContainsString('aied-connect-panel" hidden', $html);
}
public function testSignInOffShowsTheButtonAndNoAddressOrKeyInTheClaudePanel(): void {
    $claude = $this->panel($this->render(), 'claude');           // helper: the panel's markup up to its <details>
    $this->assertStringContainsString('name="return_tab" value="connect"', $claude);
    $this->assertStringNotContainsString('aied-connect-address', $claude);
    $this->assertStringNotContainsString('sk-test-abc123', $claude);
}
public function testSignInOnShowsTheAddressAndTheClaudeLink(): void {
    $claude = $this->panel($this->render(['oauth_on' => true, 'resource' => 'https://acme.example/wp-json/ai-editor-divi5/v1/mcp']), 'claude');
    $this->assertStringContainsString('id="aied-connect-address"', $claude);
    $this->assertStringContainsString('href="https://claude.ai/customize/connectors"', $claude);
    $this->assertStringNotContainsString('aied-signin-on', $claude);
    $this->assertStringNotContainsString('sk-test-abc123', $claude);
}
public function testANonHttpsSiteLeadsWithTheComputerRouteAndSaysWhy(): void {
    $html = $this->render(['https' => false]);
    $this->assertStringNotContainsString('Easiest: nothing to install', $html);
    $this->assertMatchesRegularExpression('/<details[^>]*open/', $this->fullPanel($html, 'claude'));
    $this->assertStringContainsString('public https', $this->fullPanel($html, 'chatgpt'));
}
public function testSnippetsAreTheOnesConnectClientsGives(): void {
    $clients = AdminPage::connectClients('https://acme.example', 'sk-test-abc123'); $html = $this->render();
    foreach (['cursor', 'vscode', 'gemini', 'other', 'claude-code', 'claude'] as $id) { $this->assertStringContainsString(esc_html($clients[$id]['snippet']), $html); }
}
public function testStatusStartsFromTheServerState(): void {
    $this->assertStringContainsString('data-state="waiting"', $this->render());
    $this->assertStringContainsString('data-state="connected"', $this->render(['last' => ['id' => 4, 'endpoint' => 'list_pages', 'client' => 'Claude Desktop', 'age' => 120]]));
}
```

Also carry over, against the new markup, every guidance assertion `tests/ConnectCardRenderTest.php` makes today (the "open standard / no Claude account" line, the merge warning, the ChatGPT public-https caveat and "Older route", guide links, the `npx` troubleshooting note) and a subfolder warning when `subfolder` is true. In `ConnectClientsTest`: the `claude-code` snippet equals the exact string above and the six old entries are unchanged.

- [ ] **Step 2: Run** `--filter 'ConnectScreenTest|ConnectClientsTest'` — expected: FAIL.
- [ ] **Step 3: Implement** `ConnectScreen` and the `connectClients()` entry. Reuse the existing strings from `connectPanelBody()`, `mcpSteps()` and `OAuthAdmin::connectedView()` wherever the wording is unchanged so translations survive.
- [ ] **Step 4: Run** the filter — expected: PASS.
- [ ] **Step 5: Commit** `Connect screen: the guided screen and its panels`.

### Task 3: Wire it in (tab, default, dot, Settings, sign-in return)

**Files:**
- Modify: `wp-plugin/src/AdminPage.php`, `wp-plugin/src/OAuthAdmin.php`, `tests/WpOrgComplianceTest.php` (the one `ALLOWED_HOSTS` entry)
- Test: `tests/AdminTabsTest.php` (new), `tests/OAuthAdminTest.php`, `tests/AdminMarkupTest.php`; delete `tests/ConnectCardRenderTest.php` only after its assertions live in `ConnectScreenTest`

**Interfaces — Produces:**
- `AdminPage::CORE_TABS = ['connect','dashboard','features','studio','settings']`; `tabs()` returns `connect => 'Connect'` first.
- `AdminPage::defaultTab(bool $everConnected): string` → `dashboard` when true, else `connect`; `currentTab(array $allowed, string $default = 'dashboard')` uses it for a missing or unknown tab. `render()` passes `UsageTracker::getSummary()['total'] > 0`.
- The Connect nav item carries `<span class="aied-nav__dot aied-nav__dot--ok|--wait">` with a `screen-reader-text` of "connected" / "not connected yet".
- `render()` routes `connect` to `ConnectScreen::render( ConnectScreen::context() )`.
- Settings: the connect card becomes the API key card only (key row, the unusable-key warning, one line "To set up an assistant, open Connect" linking to the tab). `connectCard()`, the Test connection block and the last-request line leave Settings. `OAuthAdmin::card()` keeps the switch, the address, the connected-apps table and both buttons; its four-step list is replaced by one line pointing to Connect.
- The Dashboard's "Connect now" button and `lastRequestText()`'s "Paste the setup below" wording point at the Connect tab.
- `OAuthAdmin::returnTab(mixed $raw): string` → `connect` only for the exact string `connect`, else `settings`. `back()` redirects there and, for `connect`, adds `assistant` = `ConnectScreen::assistant($_POST['assistant'] ?? '')`. Both existing forms on Settings keep working without the new fields.
- Notices `oauth_on` / `oauth_off` read naturally on either tab ("Sign-in is on." without "below").
- `enqueueAssets()`: the `aiedAdminConfig` localisation stays; on the Connect tab also enqueue `assets/connect-core.js` and `assets/connect.js` (Task 4) and localise `aiedConnect` = `{ ajaxUrl, nonce (ai_editor_divi5_connect_status), baseline: {row_id, families}, oauthOn, i18n: {...the status strings} }`.

- [ ] **Step 1: Write the failing tests:**

```php
// AdminTabsTest
$this->assertSame(['connect','dashboard','features','studio','settings'], array_keys(AdminPage::tabs([])));
$this->assertSame('connect', AdminPage::defaultTab(false));
$this->assertSame('dashboard', AdminPage::defaultTab(true));
$this->assertSame('connect', AdminPage::currentTab(['connect','dashboard'], 'connect'));   // no ?tab
$_GET['tab'] = 'nope'; $this->assertSame('dashboard', AdminPage::currentTab(['connect','dashboard'], 'dashboard'));
// an add-on cannot take the slug
$this->assertSame('Connect', AdminPage::tabs(['connect' => 'Hijack'])['connect']);
// OAuthAdminTest
$this->assertSame('connect', OAuthAdmin::returnTab('connect'));
foreach (['settings', '', 'dashboard', null, ['connect']] as $v) { $this->assertSame('settings', OAuthAdmin::returnTab($v)); }
```

Plus source/markup assertions: Settings markup no longer contains `aied-llm-tab`; the Dashboard's connect button href contains `tab=connect`; `OAuthAdminTest`'s existing guard assertions still pass.

- [ ] **Step 2: Run** `--filter 'AdminTabsTest|OAuthAdminTest|AdminMarkupTest|WpOrgComplianceTest'` — expected: FAIL.
- [ ] **Step 3: Implement.** Move, do not duplicate: after this task no connect steps or snippets are rendered from `AdminPage`.
- [ ] **Step 4: Run** the whole free suite `php -d memory_limit=-1 vendor/bin/phpunit` — expected: OK (1 skipped by design). Fix any test that pinned the old Settings card by moving its assertion to the new place.
- [ ] **Step 5: Commit** `Connect screen: its own tab, default until connected, Settings keeps the key and sign-in card`.

### Task 4: Browser behaviour (`connect-core.js`, `connect.js`, CSS)

**Files:**
- Create: `wp-plugin/assets/connect-core.js`, `wp-plugin/assets/connect.js`, `scripts/test-connect-ui.cjs`
- Modify: `wp-plugin/assets/admin.css`, `wp-plugin/assets/admin.js` (only: the hard-coded `'Copied!'`, `'Show'`, `'Hide'` come from `aiedAdminConfig.i18n` with the same English defaults)

**Interfaces — Consumes:** the markup contract of Task 2, `aiedConnect` of Task 3, the ajax answer of Task 1.

**Interfaces — Produces** (`connect-core.js` attaches `AiedConnectCore` to `window` and to `module.exports`, like `studio-core.js`):
- `groupOf(assistant)` → same mapping as `ConnectScreen::group`.
- `nextState(prev, answer)` where `prev`/result is `{state, rowId, stopped, reason}` and `answer` is the ajax JSON or `null` for a failed request: a `connected` answer wins and is final for the page (`stopped: true`, `reason: 'connected'`); `signed_in` replaces `waiting` but never replaces `connected`; `null` or `success:false` twice in a row → `stopped: true`, `reason: 'expired'`.
- `shouldPoll(elapsedMs, visible, stopped)` → false when stopped, when not visible, or when `elapsedMs > 600000`; the caller shows the "Still nothing. Press Test connection." text at the time limit.
- `POLL_MS = 4000`.

`connect.js`: on load hides all panels but the current assistant's (progressive enhancement), switches panels on choice clicks (arrow keys move within the radiogroup), keeps `assistant` in the address with `history.replaceState`, polls with `fetch` (`credentials: 'same-origin'`), pauses on `visibilitychange`, writes status text with `textContent` only, sets `data-state`, reveals `#aied-connect-after` and turns the nav dot green on `connected`. The spinner respects `prefers-reduced-motion`. CSS uses the existing `--aied-*` tokens; the choice grid is 4 columns, 2 below 760 px, 1 below 420 px; nothing overflows at 400 px.

- [ ] **Step 1: Write the failing node tests** in `scripts/test-connect-ui.cjs` (plain `assert`, run by `node`): the three functions above with these cases: waiting→signed_in→connected; connected then a `waiting` answer stays connected; one failed answer keeps polling, two stop with `expired`; `shouldPoll(600001, true, false) === false`; `shouldPoll(1000, false, false) === false`; `groupOf('gemini') === 'other'`, `groupOf('claude-code') === 'claude-code'`.
- [ ] **Step 2: Run** `node scripts/test-connect-ui.cjs` — expected: FAIL (module missing).
- [ ] **Step 3: Implement** the two scripts and the CSS.
- [ ] **Step 4: Run** `node scripts/test-connect-ui.cjs` — expected: all pass; then the free suite again (asset lists, compliance scan).
- [ ] **Step 5: Commit** `Connect screen: panel switching and the live status line`.

### Task 5: Live gate and the existing gates

**Files:**
- Create: `scripts/verify-connect-ui.cjs`
- Modify: `scripts/verify-settings-ui.cjs`, `scripts/build-wporg-art.cjs`, `Makefile` (one target `verify-connect-ui` running `node scripts/test-connect-ui.cjs` then the gate; stage ONLY that hunk: the Makefile also holds uncommitted marketplace lines in the main checkout, which do not exist in the worktree)

The gate follows `scripts/verify-settings-ui.cjs` (login, `check()`, summary "N PASS, F FAIL", restores what it changes, refuses a non-local site via the same guard). Checks, on the Docker dev site (http, so the not-https wording applies):

1. With an empty usage log baseline restored afterwards: opening the plugin menu with no `tab` lands on Connect when no request was ever recorded, and on the Dashboard when one was (use a throwaway state the gate saves and restores; never leave the owner's log cleared: snapshot the table rows and put them back).
2. Each of the four choices shows exactly its panel; the second-level choices switch among Cursor, VS Code, Gemini, other; the address carries `assistant=` and a reload keeps the choice.
3. Keyboard only: Tab to the radiogroup, arrow to ChatGPT, panel changes, focus visible.
4. "Turn on sign-in" in the Claude panel returns to Connect with Claude selected and `#aied-connect-address` shown; Settings shows the same switch as on; turned off again at the end (the gate leaves sign-in as it found it).
5. Status: stays `waiting` after a `tools/call` with a wrong key (HTTP 401); flips to `connected` without a reload within 15 s after a real `tools/call` `list_divi_pages` with the site's API key; the nav dot turns green; `#aied-connect-after` is visible.
6. Test connection on Connect: healthy and wrong-key cases (the checks `verify-settings-ui.cjs` makes today, moved here); `verify-settings-ui.cjs` keeps the Settings checks that remain true (key row, sign-in card on/off) and loses the moved ones.
7. Not https: no "Easiest" tag, the Claude panel's computer route is open, ChatGPT's panel says it needs a public https address.
8. Width 400 px: `document.documentElement.scrollWidth <= innerWidth`; widths 1280 and 782 too.
9. JavaScript disabled (a second browser context): all seven panels are in the page and visible, the status text is the server's.
10. A stopped session: with the nonce replaced by a wrong value in the page, polling stops and the status says to reload.
11. No console error and no PHP notice on the Connect and Settings tabs.

- [ ] **Step 1:** Write the gate and the Makefile target; update the two existing scripts (`build-wporg-art.cjs`: `screenshot-2.png` is taken from `tab=connect`, selector `#aied-connect`).
- [ ] **Step 2: Run** `make verify-connect-ui` — expected: `N PASS, 0 FAIL`. A failure that shows a product defect is fixed with a failing unit test first.
- [ ] **Step 3: Run** `node scripts/verify-settings-ui.cjs` and `make verify-test-connection` — expected: all PASS. One gate at a time.
- [ ] **Step 4: Run** Plugin Check on the dev copy (Docker) — expected: no errors.
- [ ] **Step 5: Commit** `Connect screen: live gate; Settings and screenshot gates follow the new tab`.

### Task 6: Readme, screenshot, release notes draft, project notes

**Files:**
- Modify: `wp-plugin/readme.txt` (Installation step 3, Requirements, the "How it works" step 1, the screenshot-2 caption; NO Stable tag, version or changelog entry), `wporg-assets/screenshot-2.png` (regenerated by `node scripts/build-wporg-art.cjs`), `CLAUDE.md` (one paragraph "Connect screen (unreleased, branch feat/connect-screen)" in the style of its neighbours, and the `make verify-connect-ui` row in Entry points)
- Create: `docs/release-connect-screen-draft.md` (proposed changelog lines and upgrade notice for 4.21.0, the list of every file the release must bump, and the owner's pre-release check: a real Claude account adds the connector from the new screen on a public https site)

Wording to use: Installation step 3 "Open the **Connect** tab, choose your AI assistant and follow the three steps."; Requirements "For Claude (claude.ai or the desktop app): a site reachable over public HTTPS, nothing to install. For Claude Desktop with a local or http-only site: Node.js (free, from nodejs.org)". The readme must still pass `ReadmeSectionLengthTest`, `ReadmeTest` and `WpOrgComplianceTest` (no "unlock"/"locked").

- [ ] **Step 1:** Make the edits; regenerate the screenshot (the script masks the key and address; look at the PNG before committing).
- [ ] **Step 2: Run** `php -d memory_limit=-1 vendor/bin/phpunit` and `make test-pro` — expected: both OK.
- [ ] **Step 3: Commit** `Connect screen: readme how-to, directory screenshot, release notes draft`.

### Task 7: divi5lab.com guides (separate repository, pull request only)

**Files** (repo `/Users/Lucas/Documents/JHMG-Local/layoutlab`; its checkout is on `perf/neon-idle-compute` with untracked files: do not touch it; make a worktree on a new branch `docs/connect-screen-guides` from `main`):
- Modify: `content/guides/connect-claude-to-divi-5.md`, `content/guides/connect-chatgpt-to-divi-5.md`, `content/guides/connect-cursor-to-divi-5.md`, and any other copy found by `grep -rn "Settings" app content | grep -i "connect\|assistant\|snippet"` that tells people to connect from Settings.

The Claude guide is restructured: what you need (a live https site; a Claude account, where the Free plan allows one custom connector); Step 1 open **AI Editor → Connect** and choose Claude; Step 2 press "Turn on sign-in" and copy the address; Step 3 in Claude: Customize → Connectors → "+ Add" → "Add custom connector", paste, Continue, Add (Team and Enterprise: an owner adds it under Organization settings → Connectors); Step 4 press Connect, then Allow on your site; Step 5 ask "List my Divi pages" and watch the Connect screen turn to Connected; then first prompts, the existing validation and "what the free plugin includes" sections, a section "Local site or no https: Claude Desktop with Node.js" holding the old steps 2-3, and troubleshooting led by "Test connection". Keep the front matter's `title` and slug; update its modified date field if the file has one. Keep claims as strong as the plugin: do not say it reviews code a person adds in Divi; if code modules come up, say the plugin never saves custom CSS, JavaScript or PHP through a layout.

- [ ] **Step 1:** Make the edits; run that repo's own lint/build check for content if one exists (`npm run lint` or the documented equivalent; do not deploy).
- [ ] **Step 2:** Commit on the branch and open a pull request titled "Guides: connect from the new Connect screen (publish after free 4.21.0 is live)"; the body says it must not be merged before the plugin release. Do not merge. Report the PR URL.

---

## Hand-over (after Task 7)

Run superpowers:finishing-a-development-branch. The report to the owner states: suites and gate counts with their output, the pre-fill link outcome, what was not proven (a real Claude account using the new screen on a public https site), that nothing is merged, pushed, version-bumped, zipped or uploaded, and the readme merge note if `main` moved.
