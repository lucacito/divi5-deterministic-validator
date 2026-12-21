# Pro add-on card, usage-aware wording: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the stale Dashboard Pro card with one card whose text is chosen from nine variants by what the person has done, with "Maybe later" and "Don't ask again".

**Architecture:** A pure class `AddOnNote` chooses the variant from a signals array and the user's stored state (same pattern as `ReviewPrompt`). `AddOnSignals` turns usage-log counts and three read-only site checks into that array. `AdminPage::proCard()` keeps ALL visible wording (the compliance test allows the word "Pro" only inside that function) and two admin-post handlers store the state.

**Tech Stack:** PHP 8, WordPress admin-post handlers, PHPUnit with the light WP shims in `tests/bootstrap.php`.

**Spec:** `docs/superpowers/specs/2026-12-21-free-pro-card-design.md`

## Global Constraints

- The word "Pro" appears only inside `AdminPage::proCard()` (docblock + function) and every line holding it says "Pro add-on" (`WpOrgComplianceTest::testNoUpgradePremiumProOrLicenceKeyWordingOutsideTheOneCard`). New classes must not contain "Pro add-on", "divi5lab.com", "Pro version" (`ProCardTest::testNoOtherScreenOrToolMentionsThePro`).
- Never in `AdminPage.php`: unlock, locked, trial, limited, upgrade now, only in pro, included with pro, free version, front page, menu setup, site tools, site-level (`ProCardTest`), nor "upgrade", "premium", "licence key" in card lines. Also none of: a price, "minutes".
- Do NOT loosen `WpOrgComplianceTest` or `ProCardTest`; only edit assertions that pin the OLD copy.
- No remote call, no new table, no click tracking. All strings use text domain `jhmg-ai-editor-for-divi-5` and `esc_html_e`/`esc_html__`.
- The card shows on the Dashboard only, `proCard()` called exactly once, per user, nonce-protected handlers via `$this->guard('<action>')`.
- Constants: `AddOnNote::SNOOZE_DAYS = 30`, `AddOnNote::PAGE_THRESHOLD = 3`. Variant ids and priority: `shop, fields, components, text, menu, styles, edited, created, default`.
- Work on branch `feat/pro-card-usage` from main. The working tree holds the owner's uncommitted marketplace files: `git add` only the files named in each task. No version bump, zip rebuild or readme edit (release is owner-gated).

## Review Focus

- A person with a cleared usage log or a missing table: the card must still render the default, not crash (signals all zero).
- `wp_get_nav_menus()` returning a `WP_Error` or an empty list, or `ComponentReader::discover()` returning null (Divi absent): signal false, no warning.
- A tampered `variant` POST value on "Maybe later": it must be ignored, never stored.
- Old users with `aied_pro_card_dismissed = 1` must stay dismissed after the update.
- Two users on one site: dismissal and snooze are per user.

---

### Task 1: `AddOnNote`, the pure chooser

**Files:**
- Create: `wp-plugin/src/AddOnNote.php`
- Modify: `wp-plugin/src/autoload.php` (add `require_once __DIR__ . '/AddOnNote.php';` next to `ReviewPrompt.php`, line 68)
- Test: `tests/AddOnNoteTest.php`

**Interfaces:**
- Produces (all `public static`, class `AiEditorDivi5\WP\AddOnNote`, `final`, header comment mirroring `ReviewPrompt`, no WordPress calls, no word "Pro" in code or comments):
  - consts `META = 'aied_pro_card'`, `LEGACY_META = 'aied_pro_card_dismissed'`, `SNOOZE_DAYS = 30`, `PAGE_THRESHOLD = 3`, `STATUS_LATER = 'later'`, `STATUS_DONE = 'done'`, `VARIANTS = ['shop','fields','components','text','menu','styles','edited','created','default']` (priority order)
  - `choose( array $signals, $state, int $now ): ?string`. `$signals` keys: `active` bool (add-on already installed, hides everything), `shop` bool, `fields` bool, `components` bool, `text_pages` int, `menu` bool, `styles` bool, `edited_pages` int, `created_pages` int; missing keys count as false/0.
  - `later( int $now, string $variant ): array{status:string,until:int,last:string}`, `done(): array{status:string,until:int,last:string}`
  - `normalise( $raw ): array{status:string,until:int,last:string}` (unknown shape = `['status'=>'','until'=>0,'last'=>'']`; `last` kept only if in `VARIANTS`)
  - `stateFromMeta( $meta, $legacy ): array` (same shape; `$legacy` truthy and no valid `$meta` gives `done()`)
  - `isVariant( $value ): bool`

- [ ] **Step 1: Write the failing tests** in `tests/AddOnNoteTest.php` (namespace `Divi5Validator\Tests`, `require_once` the class like `ReviewPromptTest`; `NOW = 1_800_000_000`). Test names and assertions:
  - `testNoSignalsGivesTheDefault`: `choose([], '', NOW) === 'default'`.
  - `testActiveHidesEverything`: `choose(['active'=>true,'shop'=>true], '', NOW) === null`.
  - `testPriorityOrder`: with all signals true and counts 3 the result is `shop`; removing each winner in turn yields `fields, components, text, menu, styles, edited, created, default` in that order (loop over `VARIANTS`, flipping off the previous winner's signal).
  - `testPageThresholds`: `text_pages` 2 does not pick `text`, 3 does; `edited_pages` 2 vs 3 for `edited`; `created_pages` 2 vs 3 for `created`.
  - `testMaybeLaterHidesThirtyDays`: `later(NOW,'default')` hides at `NOW` and `NOW+29*86400`, shows again at `NOW+30*86400+1`.
  - `testAfterLaterTheSameVariantIsNotRepeatedWhenAnotherMatches`: state `later(NOW,'shop')`, signals shop+fields true, time `NOW+31*86400` gives `fields`; with only shop true plus nothing else it gives `default`; with only default available and `last='default'` it gives `default`.
  - `testDoneHidesForever`: `done()` hides at `NOW + 10*365*86400`.
  - `testUnknownStateCountsAsNeverAsked`: `''`, `'x'`, `['status'=>'weird']`, `['status'=>'later','until'=>'soon']` all show the default; a `last` not in `VARIANTS` is dropped by `normalise`.
  - `testLegacyDismissalCountsAsDone`: `stateFromMeta('', 1)` has status `done`; `stateFromMeta(later(...), 1)` keeps the newer `later` state; `stateFromMeta('', '')` is the empty state.
  - `testIsVariantRejectsEverythingElse`: true for each id, false for `''`, `'x'`, `null`, `5`, `['shop']`.
  - `testNoWordProInTheClass`: `file_get_contents` of the class has no match for `/\bPro\b/i`.

- [ ] **Step 2: Run to verify it fails**

Run: `php -d memory_limit=-1 vendor/bin/phpunit tests/AddOnNoteTest.php`
Expected: FAIL (class not found).

- [ ] **Step 3: Implement `AddOnNote`** per the Interfaces block. `choose`: return null if `active`; if state is `done`, or `later` with `until > now`, return null; build the matched list in `VARIANTS` order (`shop`..`created` by their signal, always ending with `default`); drop `last` from it when `later` expired and the list has another entry; return the first.

- [ ] **Step 4: Run to verify it passes**

Run: `php -d memory_limit=-1 vendor/bin/phpunit tests/AddOnNoteTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git checkout -b feat/pro-card-usage
git add wp-plugin/src/AddOnNote.php wp-plugin/src/autoload.php tests/AddOnNoteTest.php docs/superpowers/specs/2026-12-21-free-pro-card-design.md docs/superpowers/plans/2026-12-21-free-pro-card.md
git commit -m "Pro card: AddOnNote chooses the variant (pure)

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Signals from the usage log and the site

**Files:**
- Modify: `wp-plugin/src/UsageTracker.php` (two new static methods, after `getSummary()`)
- Create: `wp-plugin/src/AddOnSignals.php`
- Modify: `wp-plugin/src/autoload.php` (require `AddOnSignals.php`)
- Test: `tests/AddOnSignalsTest.php`

**Interfaces:**
- Consumes: `AddOnNote::PAGE_THRESHOLD` is not needed here (the chooser applies thresholds); `WooProductGateway::available(): bool`; `ComponentReader::discover(): ?array{components: list<...>, truncated: bool}`; `wp_get_nav_menus()`, `wp_get_nav_menu_items( $menu )` (objects with `menu_item_parent`).
- Produces:
  - `UsageTracker::endpointCounts(): array<string,int>`: rows per endpoint where `result IN ('valid','read')` (one grouped query, same phpcs-disable style as `getSummary()`; `[]` on any failure).
  - `UsageTracker::distinctPages( array $endpoints ): int`: `COUNT(DISTINCT page_id)` over those endpoints, `result = 'valid'`, `page_id IS NOT NULL`, endpoints bound with `$wpdb->prepare` placeholders; 0 on failure or empty list.
  - `AddOnSignals::fromCounts( array $counts, int $textPages, int $editedPages, bool $wooActive, bool $components, bool $menu, bool $active ): array` returning exactly the `$signals` shape of `AddOnNote::choose`: `shop = $wooActive && (counts['list_products'] > 0 || counts['get_product'] > 0)`, `fields = counts['custom_fields'] > 0`, `styles = counts['list_global_styles'] > 0`, `created_pages = counts['create_page'] ?? 0`, the rest passed through.
  - `AddOnSignals::gather(): array` (WordPress side): `active = defined( 'AIED_PRO_VERSION' )`; text pages = `distinctPages(['edit_content','edit_page'])`; edited pages = `distinctPages(['update_layout','update_page','edit_content','edit_page'])`; `components` and `menu` each cached in a transient (`aied_note_components`, `aied_note_menu`, value `'1'`/`'0'`, 6 hours) via private `hasComponents(): bool` (`ComponentReader::discover()` non-null with at least one component) and `hasSubMenu(): bool` (any menu with an item whose `menu_item_parent` is not `0`; `wp_get_nav_menus()` or items not an array = false); skip the transients and return false when `active` (nothing is shown anyway).

- [ ] **Step 1: Write the failing tests** in `tests/AddOnSignalsTest.php`: `testFromCountsShop` (woo off with `list_products` rows = false; woo on with only `get_product` rows = true; woo on no rows = false), `testFromCountsFieldsStylesCreated` (each from its endpoint, missing endpoints false/0), `testFromCountsPassesThroughTheRest` (`textPages`, `editedPages`, `components`, `menu`, `active` land under the documented keys), `testEmptyCountsGiveTheDefaultVariant` (`AddOnNote::choose(AddOnSignals::fromCounts([],0,0,false,false,false,false), '', NOW) === 'default'`), `testGatherSurvivesAMissingDatabase` (with the shim `$wpdb` absent or returning null, `gather()` returns the all-false/0 shape without a warning; copy the setup style of `UsageTrackerHasAnyTest`), `testHasSubMenuIgnoresWpError` (shim `wp_get_nav_menus` returning a `WP_Error`-like non-array gives false; add shims to `tests/bootstrap.php` only if missing, guarded by `function_exists`), `testSourceHasNoWordPro` (no `/\bPro\b/i` match in either new file's added code).

- [ ] **Step 2: Run to verify it fails**

Run: `php -d memory_limit=-1 vendor/bin/phpunit tests/AddOnSignalsTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement** `UsageTracker::endpointCounts`, `UsageTracker::distinctPages`, `AddOnSignals` per the Interfaces block. `hasComponents` and `hasSubMenu` read only; no remote call.

- [ ] **Step 4: Run to verify it passes**

Run: `php -d memory_limit=-1 vendor/bin/phpunit tests/AddOnSignalsTest.php tests/UsageTrackerHasAnyTest.php tests/UsageTrackerSummaryTest.php tests/WpOrgComplianceTest.php`
Expected: PASS (the compliance test also proves the new files carry no commercial wording).

- [ ] **Step 5: Commit**

```bash
git add wp-plugin/src/UsageTracker.php wp-plugin/src/AddOnSignals.php wp-plugin/src/autoload.php tests/AddOnSignalsTest.php tests/bootstrap.php
git commit -m "Pro card: signals from the usage log and the site

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```

---

### Task 3: The card, its two handlers and the tests that pin the copy

**Files:**
- Modify: `wp-plugin/src/AdminPage.php` (register two actions near line 29; replace `handleDismissProCard` body, add `handleProCardLater`; rewrite `proCard()`; update its docblock)
- Modify: `wp-plugin/uninstall.php` (delete the new meta)
- Modify: `tests/ProCardTest.php` (replace `testCopyDoesNotImplyTheFreePluginIsLimited` copy pins; add tests below)
- Test: `tests/ProCardTest.php`

**Interfaces:**
- Consumes: `AddOnNote::choose/later/done/stateFromMeta/isVariant/META/LEGACY_META`, `AddOnSignals::gather()`.
- Produces: admin-post actions `ai_editor_divi5_dismiss_pro_card` (now "Don't ask again": stores `AddOnNote::done()` in `AddOnNote::META`) and `ai_editor_divi5_pro_card_later` (reads POST `variant`, keeps it only if `AddOnNote::isVariant`, else `''`; stores `AddOnNote::later( time(), $variant )`), both `guard()`-checked and redirecting to `dashboard`. `proCard()` takes no arguments.

- [ ] **Step 1: Write the failing tests** in `tests/ProCardTest.php` (keep the existing structure tests; they must still pass):
  - `testLaterIsPerUserNonceProtected`: source contains `admin_post_ai_editor_divi5_pro_card_later`, `guard('ai_editor_divi5_pro_card_later')`, `wp_nonce_field( 'ai_editor_divi5_pro_card_later' )`.
  - `testDismissStoresDoneInTheNewMeta`: source contains `AddOnNote::META` and `AddOnNote::done()`; uninstall source contains `delete_metadata( 'user', 0, AiEditorDivi5\WP\AddOnNote::META, '', true )` and still the legacy `aied_pro_card_dismissed` line.
  - `testTamperedVariantIsDropped`: source of `handleProCardLater` calls `AddOnNote::isVariant(`.
  - `testEveryVariantHasItsPinnedWording`: for each of the nine variants, the exact title and body from the spec's wording list (section "Design", items 1 to 9) appear in `AdminPage.php`, each wrapped in `esc_html_e( '...', 'jhmg-ai-editor-for-divi-5' )`; the button label `See what the Pro add-on does`, `Maybe later` and `Don't ask again` appear.
  - `testNoVariantTextUsesBannedWording`: extract the card region (docblock before `private function proCard()` to the next `private function`) and assert none of: `upgrade`, `unlock`, `premium`, `minutes`, `$`, `free version`, `limited`, `trial`, `locked` (case-insensitive) occur in it; and every line with `\bPro\b` contains `Pro add-on`.
  - `testCardIsHiddenWhenTheChooserSaysNull`: source shows `proCard()` returns before output when `AddOnNote::choose(` is null (assert the `null === $variant` guard string exists).
  - Update `testNoOtherScreenOrToolMentionsThePro` only if the new classes trip it (they must not).

- [ ] **Step 2: Run to verify it fails**

Run: `php -d memory_limit=-1 vendor/bin/phpunit tests/ProCardTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement.** In `proCard()`: read `$state = AddOnNote::stateFromMeta( get_user_meta( $uid, AddOnNote::META, true ), get_user_meta( $uid, AddOnNote::LEGACY_META, true ) )`, `$variant = AddOnNote::choose( AddOnSignals::gather(), $state, time() )`, return when null. Keep one array `$texts` INSIDE `proCard()` mapping each variant id to `[ title, body ]` using the exact strings of the spec (each in `__( ..., 'jhmg-ai-editor-for-divi-5' )`). Markup follows the existing card: `aied-card aied-procard`, a primary-less `button` link to `self::PRO_URL`, then a "Maybe later" form (hidden `action`, hidden `variant`, nonce, `button`) and a "Don't ask again" form (`button-link`), reusing the review card's layout classes. `handleDismissProCard` stores `AddOnNote::done()`; add `handleProCardLater`. Add the uninstall line.

- [ ] **Step 4: Run to verify it passes**

Run: `php -d memory_limit=-1 vendor/bin/phpunit tests/ProCardTest.php tests/WpOrgComplianceTest.php tests/AddOnNoteTest.php tests/AddOnSignalsTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add wp-plugin/src/AdminPage.php wp-plugin/uninstall.php tests/ProCardTest.php
git commit -m "Pro card: nine usage-aware texts, Maybe later and Don't ask again

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Pin the claims, prove it live, document

**Files:**
- Create: `pro-addon/tests/FreeCardClaimsTest.php` (Pro suite; reads the free `AdminPage.php` text and Pro constants)
- Modify: `CLAUDE.md` (one short paragraph under "WordPress.org compliance rule" or the Pro positioning notes: the card now has nine usage-aware variants, still the only Pro mention, spec and plan paths, NOT released)

**Interfaces:** Consumes the Pro suite's autoload (check `pro-addon/tests/bootstrap.php` loads `MegaMenu\Layouts` and `Tools\SwitchDesign`; if not, `require_once` them in the test).

- [ ] **Step 1: Write the failing test** `testTheCardsNumbersMatchTheProduct`: the card region of `wp-plugin/src/AdminPage.php` says "14 layouts" and "up to 25 pages"; assert `count( Layouts::ids() ) === 14` and `SwitchDesign::MAX_PAGES === 25`, with failure messages telling the author to reword the card when Pro changes.
- [ ] **Step 2: Run:** `php -d memory_limit=-1 ./vendor/bin/phpunit -c pro-addon/phpunit.xml --filter FreeCardClaimsTest` Expected: PASS once the card exists (FAIL first if the numbers or autoload are wrong; fix the test setup, never the numbers).
- [ ] **Step 3: Full suites.** Run `php -d memory_limit=-1 vendor/bin/phpunit` (expect OK, 1 skipped by design) and `php -d memory_limit=-1 ./vendor/bin/phpunit -c pro-addon/phpunit.xml` (about 5 minutes; expect OK). Report any failure with its output.
- [ ] **Step 4: Live check on the dev site** (Docker, `make up`; dev site only). Copy `wp-plugin/` into the dev site's plugin folder the way earlier gates do; with WP-CLI as an administrator render the Dashboard for each variant by setting the signals (insert throwaway usage rows with `UsageTracker::log` for `list_products`, `custom_fields`, `list_global_styles`, three `create_page` and three distinct-page `update_layout` valid rows; clear them afterwards with `UsageTracker::clear()` only if the log was empty before, otherwise delete just the rows added) and confirm: each variant's title appears, "Maybe later" hides the card and a second administrator still sees it, "Don't ask again" hides it for good, a tampered `variant` stores `''`, the card is absent when `AIED_PRO_VERSION` is defined, and no PHP notice appears. Look at one rendered screenshot (default variant) at 1280 and 400 px with Playwright and confirm the layout is not broken. Restore the dev site to its previous state.
- [ ] **Step 5: Plugin Check** on the dev copy (Docker env, as in earlier releases): no errors.
- [ ] **Step 6: Commit**

```bash
git add pro-addon/tests/FreeCardClaimsTest.php CLAUDE.md
git commit -m "Pro card: pin the numbers it quotes, document

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```

Report at the end: test counts, the live results per variant, any step that was skipped and why. Release (free version bump, zip, SVN) stays with the owner.

---

## Self-review

- **Spec coverage:** nine variants and wording (Task 3), priority (Task 1), thresholds (Tasks 1, 2), Maybe later / Don't ask again / no repeat (Tasks 1, 3), Pro active hides (Tasks 1, 2), legacy meta (Tasks 1, 3), uninstall (Task 3), signals (Task 2), compliance and banned wording (Task 3), claims pinned (Task 4), live and Plugin Check (Task 4), no second placement and no remote call (Global Constraints). Spec "left to builder" items are settled: transient keys named, handlers new, CSS reused.
- **Names:** `AddOnNote::{choose,later,done,normalise,stateFromMeta,isVariant}` and `AddOnSignals::{fromCounts,gather}` used identically across tasks.
- **Proportion:** four tasks, about the size of the spec's table plus tests.
