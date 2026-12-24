# Using JHMG AI Editor for Divi 5 alongside Divi MCP

Status: Elegant Themes released Divi MCP on 2026-12-23 (free for every Divi user); it ships inside Divi 5.21.0. On 2026-12-24 the
plugin was run beside the real Divi MCP on the development site (Divi 5.21.0, WordPress 7.1.2): see "Measured beside Divi MCP
5.21.0" at the end of this file for what works and the two gaps found. The public strings still say "not yet tested" until the
owner decides the release wording.

A builder builds and edits pages. This plugin is the layer around it: design guidance before the build, a fixed-rule check
after it, and undo for every change, whichever tool made it. The two are independent. Neither wraps, blocks or changes the
other's tools.

Requirements: the abilities need WordPress 6.9 or later (the Abilities API). On older WordPress the plugin works exactly as
before over its own MCP endpoint and REST API; only the abilities and the "undo for other tools" capture described below
depend on it (capture works on any version, abilities do not).

## What you get

| Need | Ability (free) |
|---|---|
| Pick a look before building | `jhmg-ai-editor/get-design-languages` (10 languages: colors, fonts, shape, spacing, what to avoid, contrast-checked pairings) |
| Pick sections to build with | `jhmg-ai-editor/get-section-recipes` (filter by `role`, `layout`, `mood`, `density`, `stage`; pass `name` for the markup) |
| Learn the valid attribute shapes | `jhmg-ai-editor/get-style-guide`, `get-landing-guide`, `get-site-guide`, `get-image-guide` |
| Check a layout against fixed rules | `jhmg-ai-editor/validate-layout` (exact violation codes) |
| Review the design of any page | `jhmg-ai-editor/check-design` (advice only) and `get-variety-advice` |
| Undo | `jhmg-ai-editor/list-page-history`, `get-page-history-entry`, `restore-page-version` |
| Read and write pages (still validated) | `list-divi-pages`, `get-page-layout`, `update-page-layout`, `edit-page-content`, `page-texts` (read a page's words, write new words back, or write them into a new draft copy), `create-page` |

Pro adds, in the `jhmg-ai-editor-pro` category (needs the free plugin 4.17.0; an older one shows an admin notice asking you to update): `audit-site`, `design-review-site`, `find-replace-site`, `list-batches`,
`start-batch`, `end-batch`, `undo-batch`, and for the header mega menu `get-mega-menu` (read-only) and `set-mega-menu` (apply, update or
remove, with `dry_run`; the same change as the Mega menu tab and the `manage_mega_menu` tool, one undoable batch; it needs the
Theme Builder permission). `list-batches` and `undo-batch` cover pages and Divi Projects; a header or footer edit is a recorded Pro
batch and is undone with its recorded batch id.

All abilities are private to signed-in users: they need the same permission as the plugin's tools (edit pages, plus edit
permission on the page for anything that names one). Over REST they are at `/wp-json/wp-abilities/v1/abilities`; read-only ones
run with GET (input in the `input` query parameter), the others with POST. The official WordPress MCP adapter lists them too
(the plugin sets `meta.mcp.public`).

## Example instructions for your agent

Paste this (it is also in Settings, under "Instructions for your AI"):

```
When you work on a Divi 5 page, use the JHMG AI Editor abilities alongside the Divi tools:
1. Before building, call jhmg-ai-editor/get-design-languages and jhmg-ai-editor/get-section-recipes, pick one design language and the section recipes that fit, and read jhmg-ai-editor/get-style-guide.
2. Build or edit the page with any tool you like.
3. After building, call jhmg-ai-editor/validate-layout and jhmg-ai-editor/check-design on the page, and fix what they report.
4. If a change was wrong, undo it with jhmg-ai-editor/list-page-history and jhmg-ai-editor/restore-page-version.
```

With Pro, add: "Before a long job call jhmg-ai-editor-pro/start-batch, and when you are done call end-batch. When you have built the
site, call design-review-site and fix its list from the top." A person can then undo the whole job with `undo-batch`.

## What `check-design` does and does not do

It never blocks, changes or saves anything. Every answer carries `not_checked_items`, the list of what it never judges, so a
report without problems is not read as a full pass: colors from global colors, variables or names; text on images, gradients or
video; semi-transparent colors; text with no background color above it; positioned or overlapping modules; text with no color
of its own; hover and other states; tablet and phone values; colors set by the theme or presets; and accessibility other than
color contrast. Items it met in the layout are counted (`seen`).

* **Contrast.** Reports only text that definitely cannot be read: both colors are plain values written in the layout, the
  background is a solid color of the module or its nearest ancestor with nothing painted over it, and the ratio is below 3:1 (or
  below 4.5:1 for text whose size is written in px and is under 18px). Colors that come from the site's settings (global colors,
  variables), text with no color of its own, images, gradients, video, positioned or overlapping modules, semi-transparent colors
  and hover states are counted as "not checked" and never reported.
* **Divi's stock look.** Divi's grey placeholder image (certain: the bytes are Divi's own), and a button or tab set with no
  styling and no preset (possible: a theme option can restyle them). The stock look was measured on Divi 5.15.1 (see
  `fixtures/shapes/divi-defaults-5.15.1.json`).
* **Ids this site does not have** (presets, colors, variables, custom fields) and **repetitive sections**.

## Undo for changes made by other tools

Before a Divi page is changed by something other than this plugin, the previous version is kept (the same last 10 per page, 512
KB each). Each version records where the change came from:

| Source | Kept by default | How it is recognised |
|---|---|---|
| A WordPress ability | yes | the running ability's name |
| An application password | yes | the name you gave the password (never the password) |
| Other REST requests | yes | a REST route that is not Divi's |
| Divi's visual builder | no (WordPress revisions cover it) | Divi's REST route `/divi/v1/` or its old save action |
| Anything else (other plugins, WP-CLI, classic editor) | yes | nothing else matched: labelled "unknown" |

Change this under Settings, "Undo for changes made by other tools". The Dashboard's "Recent AI edits" shows the source. Restoring
a version first saves the version it replaces, so a restore can itself be undone.

## Pro: batches, audits and strict validation

* **Batches for any source.** There is no new table. A batch is worked out from the page history. An explicit one (between
  `start-batch` and `end-batch`) takes every change by that user between the two, decided by the history table's own row
  numbers, which only grow and so keep changes made in the same second apart. Otherwise changes by the same user from the same
  source with no gap longer than 10 minutes are one batch (rows are ordered by row number; only the 10-minute gap uses the
  clock). `undo-batch` restores each page to how it was before the batch and skips, with a reason, a page that was changed
  after the batch: a newer snapshot of it exists (compared by version number, never by time), or, for saves that keep no
  snapshot, its modified time is later than the batch's last change. It never overwrites a newer change and never deletes or
  trashes a page. The one remaining clock limit: a save that keeps no snapshot and happens within about 10 seconds after the
  batch's last change is not seen as a later change.
* **`audit-site` and `design-review-site`** read 25 items per call (pass `next_cursor` to continue). The review returns one list,
  high priority first (unreadable text, links to missing pages, layouts the checker refuses), then medium (Divi's stock look, ids
  the site does not have), then low (repetition, uneven spacing, a color written as a plain value that is a global color).
* **Strict validation for AI writes** (Pro tab, off by default). After a Divi page is saved by an ability, an application password
  or the REST API, the checker runs and a failing page is listed in the Pro tab and in an admin notice. It only flags: nothing
  is blocked, changed or rolled back, and no page content is stored. A later valid save clears the flag.

## Divi MCP: what we know (2026-12-23)

Sources: the Elegant Themes release post (`elegantthemes.com/blog/theme-releases/mcp`), the product page (`elegantthemes.com/mcp/`)
and the help article "How to connect your AI tool to Divi 5 with Divi MCP". Nothing in THIS section was measured on a site; the
open questions below were answered on 2026-12-24, see "Measured beside Divi MCP 5.21.0".

Stated by Elegant Themes:

- Built into Divi 5 (Divi, Divi MCP, Enable). Needs WordPress 6.9 or later, HTTPS (local and development sites are exempt) and an
  administrator.
- Signs in with a WordPress application password. No OAuth sign-in is described.
- Clients named: Claude Code, Claude Desktop (through `mcp-remote`), Codex, Grok Build, Antigravity, and "Other".
- About 179 tools and 35 skills, most as a "Prepare X" / "Apply X" pair; every tool can be allowed or blocked; "Require Approval
  For Actions"; an approval expires after ten minutes.
- Tools include page revisions (list, restore), a module lock, Theme Builder, presets, variables, components, notes, menus, posts,
  site settings, loops, interactions, and custom code tools (page custom CSS, module updates).
- Capturing a web page, generating a layout or an image and stock images need a Divi AI subscription.

Read in Divi 5.20.1's own source (`includes/builder-5/server/VisualBuilder/REST/AiAgent/AiAgentAbilitiesController.php`): Divi's
in-builder AI Agent lists and runs any WordPress ability that is exposed in REST, through `/wp-abilities/v1`, always behind an
approval token (a read-only run needs `meta.annotations.readonly === true`). This plugin's abilities set `show_in_rest`, so that
Agent can reach them. Whether Divi MCP itself lists or runs other plugins' abilities is NOT known.

Not known: the minimum Divi version, the endpoint address, whether Divi MCP's tools are WordPress abilities and under which
namespace (`DiviMcpDetector::NAMESPACES` is still a guess), whether it checks contrast or keeps anything like a validator.

What this means for the plugin:

- Undo for other tools: Divi MCP signs in with an application password, and "A tool signed in with an application password" is one
  of the sources that keep a previous version by default. That it works for Divi MCP's saves is expected, not proven.
- What Divi MCP does not describe and this plugin has: a deterministic layout checker in front of every save, no custom CSS,
  JavaScript or PHP through a layout, OAuth sign-in for Claude on the web and ChatGPT, design languages and style kits, and
  converting an HTML page into native Divi 5 settings without an AI subscription (`html_to_divi`).
- To do when a Divi build with the MCP is in `divi/`: `make divi-currency ZIP=...`, read its ability names into
  `DiviMcpDetector`, run `make verify-companion` against it, and only then drop "not yet tested".


## Measured beside Divi MCP 5.21.0 (2026-12-24, development site)

How: Divi 5.21.0 installed with `make divi-currency ... INSTALL=1` (report `docs/divi-currency-5.21.0.md`, no new module, the
same 28 unverified modules), Divi MCP switched on (`et_divi_mcp_enabled`), a throwaway application password, a temporary
mu-plugin that allowed http for the test only, and real JSON-RPC requests to `/wp-json/divi/mcp`. Everything was removed
afterwards (page, history rows, password, mu-plugin, Divi's options). This was a hand-run probe, not a repeatable gate yet.

Facts read from the source and confirmed on the site:

- Endpoint `POST /wp-json/divi/mcp` (server id `divi-mcp-server`), built on WordPress's `mcp-adapter` 0.7.0, which Divi bundles.
  A 2025-06-18 session needs the `MCP-Protocol-Version` header. Off by default; needs WordPress 6.9, PHP 7.4, `manage_options`.
- Its tools ARE WordPress abilities, namespace and category `divi` (179 registered, e.g. `divi/update-modules`,
  `divi/apply-text-content-change`). `DiviMcpDetector::NAMESPACES` already contains `divi`: the detector reported 179. The
  abilities are registered only while Divi MCP is enabled.
- Divi's server lists ONLY Divi's own tools (185 entries in `tools/list`, none of ours). This plugin's abilities are not offered
  through Divi MCP; an assistant needs both connections. Divi's `tools/list` answer is 663,570 bytes; ours is 43,566 bytes.
- Divi MCP reads a page this plugin built (`divi-get-text-content` returned the recipe's three texts).
- Undo for Divi MCP's changes WORKS: a headline changed through `divi-scan-text-content` -> `divi-prepare-text-content-change` ->
  `divi-apply-text-content-change` was kept in this plugin's history as tool `ability`, label
  `divi/apply-text-content-change (via <application password name>)`; `HistoryService::restore` brought the old headline back
  and Divi MCP read the restored text. Divi's own check of the save hooks did not refuse the save because of our listener.
- `make verify-companion` passes on Divi 5.21.0 (its stale "17 abilities" count was corrected to 18).

Two gaps (Divi MCP can READ these pages but refuses to EDIT them):

1. The page wrapper. Divi MCP's write tools answer `divi_mcp_invalid_document`, "Divi modules must be inside the page
   placeholder", for content that is not inside one `divi/placeholder` block. The style guide calls the wrapper optional, single
   recipes are served without it and the Lab compiler does not write it. `html_to_divi` always writes it (39 of 39 goldens).
2. Old settings. Divi MCP runs Divi's own migrations over a copy and refuses (`divi_mcp_layout_requires_migration`) when they
   would change anything. 38 of the 75 recipes are refused under editorial: 35 buttons and 4 contact-form buttons carry
   `capitalization: "none"` (Divi removes it), 17 texts get a body `weight: "400"`, one blurb recipe (4 icons: `alignment` ->
   `alignSelf`, animation defaults), one contact form (module border moved to checkbox/radio fields) and one testimonial portrait
   (`url` -> `src`). All 39 `html_to_divi` goldens pass unchanged. Divi's visitors see the same page either way (the migration
   runs at render); only Divi MCP's edit tools are affected, until the page is saved once in the Visual Builder.

Also needed by Divi MCP's write tools and already set by `create_page`, Lab and the Pro tools: `_et_pb_use_builder` and
`_et_pb_use_divi_5` = `on`.

Not tested: Divi MCP's layout tools (`divi/add-modules`, `divi/apply-layout`), its approvals in a browser, published pages,
Theme Builder, the Pro add-on's batches over Divi MCP saves, https, a real assistant using both servers.

New in 5.21.0 and worth a look: "a public API for third-party developers to ship default AI Agent rules with their plugins"
(for Divi's in-builder Agent).
