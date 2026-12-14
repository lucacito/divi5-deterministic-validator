# Connect screen (admin redesign, step 1 of 3)

Date: 2026-12-14. Status: design, awaiting the owner's approval. Nothing is built.

## Intent and why

New users of the free plugin (300+ active installs, mostly Divi site owners, not developers) have to
connect an AI assistant before the plugin does anything. Today that step sits in the middle of a long
Settings page, and the Claude tab leads with the hardest route: install Node.js, edit
`claude_desktop_config.json`, restart the app. The easy route (paste one address into Claude, press
Allow) exists since 4.10.0 but is a card further down the page, switched off by default, and nothing on
the page tells the user whether the connection worked.

The owner confirmed the sign-in route works with a real Claude account on a live site (the person who
recorded the demo video used it), and that the Claude side of it "seems a bit complicated".

This step gives connection its own guided screen. Steps 2 (regroup Settings) and 3 (Dashboard) are
separate designs, written after this one ships and real feedback exists. There is no data about where
users give up (the plugin makes no remote calls), which is why the work is cut into steps.

## Goals

1. A new user who uses Claude on a live https site can connect without installing anything and without
   seeing a config file or the API key.
2. The screen says, without a reload, when the assistant has signed in and when its first request has
   arrived.
3. Every connection route that exists today still exists, each under the assistant it belongs to.
4. The public instructions (readme, divi5lab.com guides, WordPress.org screenshot) describe the same
   screen and the same steps.

## Non-goals

- Regrouping the other Settings cards (step 2) and changing the Dashboard beyond one link (step 3).
- A rewrite in React or `@wordpress/components`; a build step of any kind.
- Any change to the MCP server, the OAuth server, the tools, REST routes or the OpenAPI spec.
- The Pro add-on (its tabs keep working through the existing `jhmg_aied_admin_tabs` filter).
- The validator (`src/`, `wp-plugin/validator/`): untouched.

## Anti-goals (a failure even if it works)

- Sign-in switched on without the owner clicking. It stays off by default and off stays a complete
  no-op, exactly as today.
- Any request leaving the site from PHP (`wp_remote_*`, cURL). The status check is the admin's browser
  asking the site's own admin-ajax.
- A claim the code cannot back: "Connected" is shown only on evidence (see Status).
- Losing a route an existing user relies on, or changing a snippet's bytes for no reason
  (`ConnectClientsTest` pins them).
- Showing the API key in places that do not need it.

## Constraints

- `tests/WpOrgComplianceTest.php` is never weakened. New external link hosts need a justified entry in
  `ALLOWED_HOSTS` (see Links).
- Plain PHP and vanilla JS, the existing `admin.css` tokens and classes, every string translatable
  (JS strings come through `wp_localize_script`, not literals).
- Works without JavaScript (everything readable, stacked; the status line is the server-rendered state).
- Keyboard reachable, visible focus, `aria-live` for the status, respects reduced motion, usable at
  400 px.
- The working tree on `main` has the owner's uncommitted marketplace work, including
  `wp-plugin/readme.txt`. Build on a branch in a separate worktree; do not touch, stage or revert those
  files. The readme edits of this design will need a careful merge with them: flag it at merge time.
- Release (version bump to 4.21.0, zip rebuild, Plugin Check, SVN) is the owner's call and not part of
  the build. The build stops at "ready to release, gates green".

## Approaches considered

- **A. Connection first, then Settings, then Dashboard, in the current stack (chosen by the owner).**
  Each step ships alone and gives feedback before the next.
- **B. Redesign every screen at once.** Coherent on day one, but one large guess with no signal.
- **C. Rebuild in React with `@wordpress/components`.** Native look, but a new toolchain and a rewrite of
  working screens (Lab included) for a problem that is about order and grouping, not widgets.

## The screen

Approved mockup: `.superpowers/brainstorm/74497-1797258007/content/connect-screen.html` (git-ignored,
so it exists only in the main checkout, not in a worktree: read it from there). The owner said "looks great" to that layout, wording and order.

### Navigation

- A new core tab `connect`, labelled "Connect", first in the tab bar: Connect, Dashboard, Features, Lab,
  Settings, then add-on tabs.
- The tab label carries a small status dot: amber when no assistant request has ever been recorded,
  green once one has. The dot has a text alternative.
- Default tab when none is given: `connect` while no request has ever been recorded, `dashboard`
  afterwards (builder's call how to compute it cheaply; it is `UsageTracker::getSummary()['total'] > 0`
  today on the Dashboard).
- The Dashboard's "Connect now" button and any other in-plugin link that sent people to Settings in
  order to connect now point at the Connect tab.

### Step 1: which assistant

Four choices, one selected (radio semantics):

| Choice | Sub-line | Route |
|---|---|---|
| Claude | claude.ai or the desktop app. Tag: "Easiest: nothing to install" | sign-in |
| ChatGPT | Paid plan with Developer mode | sign-in |
| Claude Code | One command in a terminal | API key |
| Cursor, VS Code, Gemini, other | Paste one setup snippet | API key, with a second-level choice of the four clients |

- The choice is kept in the address (`assistant=claude|chatgpt|claude-code|cursor|vscode|gemini|other`,
  validated against that list, default `claude`) so it survives the sign-in toggle's redirect and a
  reload; JavaScript switches panels without a reload and updates the address.
- When the site address is not https (the check `OAuthAdmin` already makes on the issuer), the tag on
  Claude is not shown, Claude's panel leads with the computer route (below), and ChatGPT's panel says it
  cannot reach this site. Nothing is hidden.

### Step 2: the steps for the chosen assistant

**Claude (sign-in route).**
1. "Allow Claude to sign in to this site", one sentence on what that means (Claude acts as you, with
   your permissions; you can turn it off), and the button "Turn on sign-in". When sign-in is already on,
   the step shows "Sign-in is on" as done, with no button. The button posts to the existing toggle
   handler and returns to this screen with the same assistant selected.
2. The address to copy (`OAuthRuntime::config()->resource`, the same value the Settings card shows),
   with Copy. Shown only once sign-in is on; before that the step is visibly waiting on step 1.
3. Where to paste it, with Claude's own current labels: Customize → Connectors → "+ Add" → "Add custom
   connector", paste the address, Continue, Add. A link button "Open Claude's connector settings" opens
   `https://claude.ai/customize/connectors` in a new tab (documented by Anthropic as the landing page
   for this). One short line for Team and Enterprise: an owner adds it under Organization settings →
   Connectors. One short line that Claude's menu names change from time to time.
4. "Press Connect. This site opens: press Allow."
5. Collapsed below: "My site is on my own computer, or has no https address": today's Claude Desktop
   route unchanged (Node.js note, config file paths, the `mcp-remote` snippet, the merge warning, the
   `npx` troubleshooting note).

Facts behind the wording (Anthropic's docs, checked 2026-12-14): custom connectors are added at
Customize → Connectors on Free (one connector), Pro, Max, Team and Enterprise; they are set on the
account and used by the web and desktop apps; the server must be public https on port 443; on Team only
owners can add one. Not confirmed: a link that pre-fills the connector's address. Do not build on a
pre-fill link unless the builder finds it on Anthropic's live docs page
(`claude.com/docs/connectors/building/directory-vs-custom`); if it is documented there, use it for the
button and keep the manual steps as written; if not, the plain link stands.

**ChatGPT (sign-in route).** The existing connector steps, with the same in-place "Turn on sign-in"
step first, then the address, then ChatGPT's steps as worded today, including "not yet confirmed"
wording where the plugin already says so, and the collapsed "Older route" (custom GPT Action) unchanged.

**Claude Code.** One command with the real address and key filled in (today's text shows
`<MCP-URL>` and `<KEY>` placeholders), a Copy button, and one line that the command contains the key.

**Cursor, VS Code, Gemini, other.** A second-level choice of the four; each shows its existing steps and
its existing snippet from `AdminPage::connectClients()` byte for byte, with the existing merge warning
and guide link.

The local-site note that sits under the tabs today moves into the places it applies (Claude's collapsed
route, ChatGPT's panel). The "MCP is an open standard, you do not need a Claude account" line stays, as
one line under step 1.

### Step 3: check that it works

"Ask your assistant: List my Divi pages." Then a status line with three states:

| State | Evidence | Text |
|---|---|---|
| Waiting | nothing new since the page was opened | "Waiting for your assistant's first request…" and "This page checks every few seconds. You can leave it open." |
| Signed in | a new sign-in grant exists since the page was opened (sign-in routes only) | "<App> has signed in. Now ask it to list your Divi pages." |
| Connected | a usage row newer than the newest one when the page was opened | "Connected" and "<client> ran <action> a few seconds ago.", a suggested first prompt, and a button to the Dashboard |

- If requests were already recorded before the page was opened, the line starts as "Connected: last
  request <time> ago (<action>, <client>)" (today's `lastRequestText`) and still watches for a newer
  one, so a second assistant can be set up.
- Evidence, checked in the code: a wrong key or a user without permission is refused in
  `McpHandler.php` (lines 68-84) before any `UsageTracker::log()` call, so it writes no row.
  Authenticated calls write rows with the results `read`, `valid`, `invalid` and `error`; only rows
  whose result is not `error` count as "Connected". `UsageTracker::lastRequest()` has no result filter,
  so the status needs its own query. A sign-in alone is never called "Connected".
- "Signed in" means a sign-in family (`OAuthStore::liveGrants()` returns `family`, `client_id`,
  `user_id`, `created_at`) that did not exist when the page was opened. A refresh or rotation inside a
  family that already existed never counts; disconnect followed by a new Allow does (designer's call).
- Mechanism: a new admin-ajax action (nonce, `manage_options`, the same guard style as
  `ai_editor_divi5_diagnose`) that returns the newest usage row id with its client and action, and the
  newest grant's app name and time when sign-in is on. The browser sends the baseline it got at page
  load; the comparison is by row id, not by clock. Poll every 4 to 5 seconds, only while the tab is
  visible, and stop after about 10 minutes with "Still nothing. Press Test connection." The pure
  shaping of the answer is its own small class with unit tests.
- "Nothing happening? Test connection": the existing Test connection button and result area, moved to
  this screen with its script unchanged in behaviour.

### What Settings keeps

- The API key row (show, copy, regenerate) with a line pointing to Connect for setup.
- The sign-in card (`OAuthAdmin::card()`): the switch, the connected-apps list, Disconnect, "Turn off
  and disconnect every app". Its step list can shrink to a pointer to Connect.
- Every other card unchanged. The six-tab connect card leaves Settings.
- New behaviour (today `OAuthAdmin::back()` always goes to `tab=settings`): the sign-in handlers return to the tab they were called from (`connect` or `settings`; anything else
  falls back to `settings`).

### Links

New link hosts in plugin files: `claude.ai` (the connector settings link). It is a link the user chooses
to open, never fetched. Add it to `ALLOWED_HOSTS` with that justification. If the builder adds a link to
ChatGPT, the same rule applies; today's ChatGPT steps have no link and need none.

## Instructions elsewhere

- `wp-plugin/readme.txt`: Installation step 3 names the Connect screen; Requirements say Node.js is
  only for a local or http-only site with Claude Desktop; the "How it works" FAQ line about "one key"
  matches the new flow; the changelog and upgrade notice entries are drafted but the version bump is
  the owner's. While there: the WordPress.org page warns that the FAQ section is over 5,000 words and
  was cut. Report the current count and propose which entries to trim; do not trim without the owner
  (there is an untracked `tests/ReadmeSectionLengthTest.php` in the owner's uncommitted work that
  already addresses this: do not duplicate it).
- `wporg-assets/screenshot-2.png` (the Connect card) is regenerated from the new screen by
  `scripts/build-wporg-art.cjs`, which is updated for the new tab. The screenshot caption in the readme
  follows.
- divi5lab.com, repo `/Users/Lucas/Documents/JHMG-Local/layoutlab` (currently on the branch
  `perf/neon-idle-compute` with untracked files: use a fresh branch from its `main` in a worktree):
  `content/guides/connect-claude-to-divi-5.md` is rewritten to lead with the sign-in route (the Connect
  screen, the address, Claude's Customize → Connectors steps, Allow, the first prompt), with the
  Claude Desktop config-file route as the section for local sites; `connect-chatgpt-to-divi-5.md` and
  `connect-cursor-to-divi-5.md` get the screen's new name and location. Search the repo for other copy
  that says "go to Settings" to connect. These edits go live only after the free release that contains
  the screen is on WordPress.org: prepare a pull request, do not merge or deploy.

## Proof

- Unit tests (PHPUnit, the existing shims): tab list and default tab, the assistant parameter's
  validation, each panel's content per state (sign-in off and on, https and not), snippets unchanged
  byte for byte, the status answer's shaping, the return-tab rule, no key in the sign-in panels,
  the no-JavaScript markup. Existing tests that pin the old card (`ConnectCardRenderTest`,
  `AdminMarkupTest`, `AdminLastRequestTest`, `OAuthAdminTest`) are updated to the new structure, not
  deleted without a replacement.
- Live gate in a real browser on the Docker dev site, extending or replacing
  `scripts/verify-settings-ui.cjs`: each assistant choice shows its panel; "Turn on sign-in" from the
  Connect screen returns to the same choice with the address shown (and is turned off again at the
  end); a real MCP tool call with the API key flips the status to Connected without a reload; a call
  with a wrong key does not; Test connection still works healthy and with a wrong key; keyboard-only
  selection; 400 px width without overflow; JavaScript disabled. The dev site is http, so the gate
  also covers the not-https wording. One gate at a time; everything restored.
- `make test` green (run as `php -d memory_limit=-1 vendor/bin/phpunit` if the plain run hits the
  128 MB limit), `make test-pro` green, Plugin Check clean on the dev copy.
- Not provable here and to be said plainly in the hand-over: a real Claude account adding the connector
  from the new screen on a public https site. That is the owner's check before release.

## Left to the builder

File and class layout (a new `ConnectScreen` class is suggested so `AdminPage.php` does not grow), CSS
details within the existing tokens, the polling interval and stop time within the ranges above, exact
microcopy where this document does not quote it (plain words, no jargon: "address", not "endpoint";
"sign-in", not "OAuth"), and how the gate script is organised.

## Calls made by the designer, not the owner

- Connect is the first tab and the default one until a request is recorded.
- A three-state status (Waiting, Signed in, Connected) rather than two.
- The choice lives in the address, not in browser storage.
- Test connection moves to Connect; Settings keeps the key and the sign-in card.
- The pre-fill link is used only if Anthropic documents it.
- The FAQ length warning is reported, not fixed, in this step.
