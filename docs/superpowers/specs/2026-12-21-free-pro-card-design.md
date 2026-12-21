# Pro add-on card: usage-aware wording (free plugin)

Date: 2026-12-21. Size: a small change (one card, one pure class, tests). Status: awaiting owner approval.

## Intent

Sell more of the Pro add-on from inside the free plugin without breaking the WordPress.org
agreement of 2026-10-01 (Guideline 5 rejection of the freemium build): the plugin shows ONE
dismissible Pro card on the Dashboard and nothing else. Today that card is stale ("live stock
photos, coming later") and says nothing about what Pro does now (26 tools). The owner wants to
promote as much as the rules allow.

## Goals

- One Dashboard card, shown from the first visit (no minimum of saved changes), whose title and
  body match what the person has actually done, chosen from 9 variants.
- Every claim true today and pinned by tests; neutral wording, no pressure.
- "Maybe later" (30 days) and "Don't ask again" (for good), per user, covering the whole card.
- No card when the Pro add-on is active.

## Non-goals and anti-goals

- No second placement: no other screen, tab badge, admin notice, greyed feature, locked button or
  "Pro features" list inside the plugin (all stay out; the idea of a plain information screen is a
  question for the reviewers, not part of this change).
- No "upgrade", "unlock", "premium", price or licence wording; never implies a free feature is limited.
- No remote call, no new tracking table, no tracking of clicks.
- No "built in minutes" claim (not timed); "undo" wording says recent changes, because Pro keeps
  the last 20 steps.

## Constraints

- `WpOrgComplianceTest`: the word "Pro" may appear only inside `AdminPage::proCard()` (its
  docblock and function), and each such line must say "Pro add-on". The pure selection class
  therefore uses no "Pro" word; the texts live in `proCard()`. The test is extended to cover the
  new texts and is not loosened.
- Plugin Check clean; strings translatable with the existing text domain; output escaped.

## Approaches

1. Keep the single static card and only reword it. Simple, but ignores what each person does.
2. One card, nine texts picked by pure rules over the existing usage log and a few read-only site
   checks (chosen by the owner: "promote as much as we can").
3. A "Pro features" information screen. Rejected for this change: highest Guideline risk; ask the
   reviewers first.

## Design (approach 2)

Pure class `AddOnNote` (no WordPress calls, like `ReviewPrompt`): `choose(array $signals, $state,
int $now): ?string` returns a variant id or null (hidden). `later()`, `done()`, `normalise()` as in
`ReviewPrompt`. State is one user meta `aied_pro_card` = `{status, until, last}`; an old
`aied_pro_card_dismissed = 1` counts as done. `last` stops "Maybe later" from repeating the same
variant next time. Uninstall deletes the new meta.

Signals, gathered once per Dashboard view by `AdminPage` (each cheap, none remote):

| Signal | Source |
|---|---|
| Pro add-on active | the Pro plugin's own version constant is defined |
| WooCommerce shop | `WooProductGateway::available()` and a `list_products` or `get_product` row in the usage log |
| Custom fields read | a `custom_fields` row in the usage log |
| Components exist | `ComponentReader` finds at least one (cached in a transient) |
| Text edited on 3+ pages | distinct `page_id` over `edit_content` / `edit_page` rows |
| Menu with sub-items | read-only look at the site's nav menus (cached in a transient) |
| Global styles read | a `list_global_styles` row |
| 3+ pages edited | distinct `page_id` over `update_layout` / `update_page` / `edit_content` / `edit_page` rows |
| 3+ pages created | `create_page` rows with a valid result |

Priority when several match: shop, custom fields, components, text on many pages, mega menu,
global styles, pages edited, pages created, default.

Wording (title / body; button "See what the Pro add-on does", links "Maybe later", "Don't ask again"):

1. shop: Changing prices or products? / The Pro add-on can create products as drafts, edit existing ones, and change regular prices across a category or a filter. You see before and after first, and each change can be undone.
2. fields: Filling in custom fields? / The Pro add-on can write custom field values for you, for field keys your site already uses, with a preview and undo.
3. components: Editing a Divi Component? / The Pro add-on can change an existing Component and shows you where it appears first. Undo is included.
4. text: Same change on many pages? / The Pro add-on can find and replace text across your site in one previewed, undoable step.
5. menu: Want a mega menu? / The Pro add-on can turn your header menu into a mega menu with 14 layouts, and you can edit the result in Divi.
6. global styles: Your colours and fonts / The Pro add-on can create and change global colours, variables and presets for you, with undo. The free plugin only reads them.
7. pages edited: Several pages, one look / You've edited several pages. The Pro add-on can move all of them to a new design in one step, with a preview first and undo afterwards.
8. pages created: Building a whole site? / You've created several pages. The Pro add-on can build a multi-page site as drafts, then publish them and set up the menu and front page when you're ready. Every step can be undone.
9. default: Restyle a whole site in one step / The Pro add-on switches a page, or up to 25 pages at once, to another design. You see a preview first, and every change can be undone. It can also build a multi-page site as drafts and add a mega menu to your header.

## Proofs

- Unit tests for `AddOnNote`: every signal combination picks the documented variant, the priority
  order, "Maybe later" hides for 30 days and then does not repeat the last variant, "Don't ask
  again" hides for good, the old meta counts as done, Pro active hides, an unknown state shape counts
  as never asked.
- A test that each variant's strings contain no "upgrade", "unlock", "premium", price or "minutes",
  and that every line holding the word says "Pro add-on".
- Claims pinned to the product: 14 mega menu layouts, up to 25 pages, from Pro's own constants
  where they exist (Pro suite reads them), otherwise a documented number checked by a test.
- Live: Dashboard rendered on the dev site for each variant (forced by test data), dismiss and snooze
  through the real handlers, Plugin Check on the dev copy.

## Left to the builder

Names of the Pro-active constant check and the transient keys; CSS reuse of the review card's layout;
whether "Maybe later" and "Don't ask again" share the review card's handlers (preferred: same pattern,
own actions and nonces).

## Risks

- Nine claims must stay true as Pro changes: the tests are the guard.
- Thresholds (3 pages) are guesses; one constant each.
- Showing the card on a fresh install may annoy some new users; it is dismissible forever in one click.
- Not release-gated: needs a free version bump and the readme's one Pro sentence stays as it is.
