# Release draft: the Connect screen (free, 4.21.0 proposed)

Written for the owner. Nothing here is published, bumped or uploaded. The version number is the owner's call; "4.21.0 proposed" because the last release is 4.20.0. Branch `feat/connect-screen` (not merged, not pushed).

## What it is
A new first tab, **Connect**, where a person picks an assistant (Claude, ChatGPT, Claude Code, Cursor / VS Code / Gemini / other), follows three steps, and sees without a reload when the assistant has signed in and when its first request arrived. Claude on a public https site needs no Node.js, no config file and no key: "Turn on sign-in", paste one address into Claude, press Allow. The other routes keep their old snippets byte for byte. Settings keeps the API key row and the sign-in card; Test connection moved to Connect.

## Proposed changelog (readme, under `= 4.21.0 =`)
* New: the Connect tab. Choose your assistant (Claude, ChatGPT, Claude Code, Cursor, VS Code or Gemini) and follow three steps. For Claude on a public https site there is nothing to install and no key to copy: turn on sign-in, paste one address into Claude and press Allow.
* New: the Connect tab tells you when your assistant has signed in and when its first request has arrived, without reloading the page. It opens first until your assistant has made its first request.
* Improved: Test connection is now on the Connect tab. The Settings tab keeps your API key and the sign-in switch.
* Improved: the Claude Code choice shows the command with your own address and key already filled in.

## Proposed upgrade notice (`= 4.21.0 =`)
Adds a Connect tab that walks you through connecting Claude, ChatGPT, Claude Code, Cursor, VS Code or Gemini, and shows when your assistant is connected. Test connection moved there. Nothing changes unless you use it; sign-in stays off until you turn it on.

## Every file a release must bump or regenerate
Follow how 4.20.0 was prepared (`docs/release-trust-and-reach-draft.md`):
- `wp-plugin/jhmg-ai-editor-for-divi-5.php`: the `Version:` header and `AI_EDITOR_DIVI5_VERSION`.
- `wp-plugin/readme.txt`: `Stable tag`, a new `= 4.21.0 =` changelog block, a new `= 4.21.0 =` upgrade notice. The Connect-screen readme wording (Installation step 3, Requirements, "How it works" step 1, the Connect pointers in the FAQ and the screenshot-2 caption) is already committed on the branch. Check `tests/ReadmeSectionLengthTest.php` after adding the changelog (FAQ was 4,533 of 4,800 words, Changelog 2,208 of 4,000 on this branch).
- `tests/WpOrgNamingTest.php` (the version string) and `tests/WhatsNewTest.php` (the `4.20` assertions).
- `wp-plugin/data/whats-new.php`: 4.20 did announce itself there (one title, three to five one-line bullets, one link; raising `version` shows it once more for everyone). Optional for this release; if used, say "new, not yet confirmed with a real assistant account".
- `wporg-assets/screenshot-2.png`: regenerate with `scripts/build-wporg-art.cjs` (its `screenshot-2.png` entry already uses `tab=connect`, selector `#aied-connect`). It needs a logged-in admin cookie file (`AIED_COOKIES_FILE`); it was NOT run for this draft. Look at the PNG before it is committed (the script masks the key and the address; the Claude Desktop snippet on the http dev site would otherwise show them). It is uploaded to the SVN `assets` folder, not to `trunk`.
- Rebuild `jhmg-ai-editor-for-divi-5.zip` (`bash scripts/build-plugin-zip.sh`) and run Plugin Check on the dev copy and the extracted zip.
- SVN: sync trunk from the zip, commit, `svn copy trunk tags/4.21.0` (the owner gives the SVN password; it is never stored).
- `CLAUDE.md`: its "Connect screen" paragraph says "unreleased"; change it and the Current state list at release.
- The Pro add-on needs no change (`Compat::MIN_FREE` stays 4.9.0).
- divi5lab.com guides (`connect-claude-to-divi-5`, `connect-chatgpt-to-divi-5`, `connect-cursor-to-divi-5` in the layoutlab repo) describe the screen: prepare them as a pull request and merge only after 4.21.0 is live on WordPress.org.

## Before release, the owner must check
1. A real Claude account adds the connector from the screen, on a public https site: turn on sign-in on the Connect tab, press "Open Claude's connector settings" and see the "Add custom connector" window open with the address filled in (the link is the one Anthropic documents; see the limits below), press Connect, then Allow on the site, then ask "List my Divi pages" and watch the page turn to "Signed in" and then "Connected". Nobody has done this with the screen yet.
2. On a real http site (a local or staging site without https): the "Easiest" tag is gone, Claude's panel leads with the computer route and says the address does not start with https, and the ChatGPT panel says it needs a public https address. The live gate covers this on the http dev site, not on a real customer host.
3. Look at the regenerated `screenshot-2.png`.

## Known deviations to accept
- The "Open Claude's connector settings" link, and the address box, appear only once sign-in is on (before that there is no working address to give). The design said only the address waits.
- The legacy ChatGPT Action step now says the key is on the Settings tab, because the Connect screen keeps the key out of the sign-in panels.
- A wrong API key is refused with HTTP 403 ("Invalid API key"), not 401, as the MCP endpoint always did; the gate asserts 403 for a wrong key and 401 for no key, and that neither writes a usage row, so neither can turn the screen to Connected.
- "Connected" needs a recorded request whose result is not an error. The admin Restore button on the Dashboard also records a row (`restore_version`), so a person's own Restore while the Connect tab is open reads as Connected.
- Not proven in a real browser: the "signed in" state (needs a real sign-in grant), the https case, the 10-minute "Still nothing" timeout, a hidden tab pausing and resuming the check, screen readers.
- Test connection stays visible under a green Connected box, so a shown result never vanishes.

## Marketplace note (not this branch's work)
The owner's uncommitted `tests/MarketplaceProEditionTest.php` fails on this branch (it was the only failing test in the free suite). `marketplace/review-fixes.php` patches the line `$raw = isset( $_GET['tab'] ) ? wp_unslash( $_GET['tab'] ) : 'dashboard'; // phpcs:ignore ...` in `AdminPage.php`; that line is now `... : $default; // phpcs:ignore ...` (the default tab can be Connect). The fix is marketplace-only: change that search string and its replacement in `marketplace/review-fixes.php`. It was left alone on purpose: marketplace work and plugin work never share a commit.
