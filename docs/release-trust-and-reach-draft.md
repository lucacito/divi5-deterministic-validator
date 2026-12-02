# Release draft: trust and reach (free, next minor)

Written for the owner. Nothing here is published. Wording is proposed for the readme and the changelog; every claim is limited to what `docs/trust-and-reach.md` and the live gate show.

## Every place that changes
- Tool count 22 to 23: `wp-plugin/readme.txt` ("(22 tools)", the FAQ sentence "22 tools made for Divi 5 pages", the changelog line), `tests/WpOrgComplianceTest.php` line asserting `(22 tools)` in the readme, `docs/token-usage.md` if the tool-list size is quoted, the divi5lab.com copy ("22 tools"), the ChatGPT connector wording ("offered every tool"; `page_texts` is not in the legacy Action spec on purpose: the 30-operation importer budget is used up).
- Version bump in `wp-plugin/jhmg-ai-editor-for-divi-5.php` (header and `AI_EDITOR_DIVI5_VERSION`) and `readme.txt` (Stable tag and Changelog), then `bash scripts/build-plugin-zip.sh`, Plugin Check on the dev copy and the extracted zip.
- New data file `wp-plugin/data/font-weights.json` and a new table `{prefix}ai_editor_divi5_suggestions`; uninstall removes the table and the options `ai_editor_divi5_suggestion_mode` and `ai_editor_divi5_site_language`.

## Proposed readme additions
- **Locks.** "Name a section or block `LOCK: pricing` in Divi's Layers panel and no change made through this plugin can alter or remove it. Rename the layer to unlock it."
- **Accessibility advice.** "Every save, validation and preview now carries plain advice about skipped heading levels, empty headings, buttons and form labels, images without alt text and unreadable colours. It is advice only, never blocks a save, and is not a statement of compliance with any standard or law."
- **`page_texts`.** "Read a page's words as a short table and write new words back without touching the layout: translate a page into a new draft, proofread, or change the tone. Only the words change, which is checked before saving; links, pictures and styling stay exactly as they are."
- **Suggestion mode** (Settings, off by default). "Your assistant's changes wait on the Dashboard for you to preview, approve or reject."
- **Your site's look** (Settings). "Take a look from your own pages' colours, fonts, button corners and spacing, so new pages match the pages you already have. Colours are changed only where they would not be readable, and every change is listed."

## Honest limits to keep in the public wording
- Not confirmed with a real assistant (no model was run); the live gate drives the real handlers with scripted calls.
- Locks do not stop edits made in the Divi builder; Suggestion mode does not cover the builder, new drafts, restore or other plugins' tools.
- `page_texts` copies content only (not page settings) and does not link the copy to a translation plugin.
- The site look is proven readable against the plugin's own sections, not against every possible page; it samples up to 30 published pages.

## Not done, and why
- An automatic accessibility fixer (changing a heading level can change how a page looks).
- A `page_texts` ability and Suggestion mode for the Pro add-on's tools (separate decisions).
- A real claude.ai or ChatGPT run of `page_texts` and Suggestion mode.
