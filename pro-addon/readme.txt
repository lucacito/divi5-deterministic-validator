=== JHMG AI Editor for Divi 5 Pro ===
Contributors:      lucaslopvet
Requires at least: 6.0
Tested up to:      7.1
Requires PHP:      8.1
Stable tag:        0.18.0
License:           GPLv2 or later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html

Pro add-on for JHMG AI Editor for Divi 5: Divi 5 sites that look designed, with undo for each change Pro makes. Build a whole site page by page and launch it in one undoable step, restyle pages to another design, edit the live header and footer, find and replace across your pages, set the front page and menu, publish, manage colours, presets and WooCommerce products, and undo each change in one step.

== Description ==

Pro is for the moment after the first page: a whole site in one consistent design, built as drafts you launch in one previewed step, restyled in one call, and undone in one step if you change your mind. It works with the AI assistant you already use (over MCP or REST), and every change it writes is checked first.

This is a separate plugin. It needs the free plugin "JHMG AI Editor for Divi 5" (version 4.9.0 or newer) and a licence from divi5lab.com. Without both, the Pro tools stay off.

Every change a Pro tool makes is recorded as a batch with an undo point. `undo_batch` restores everything it safely can and tells you what it could not (because the page or setting was changed afterwards, or the page history no longer holds the earlier version). It only says "fully undone" when every item was restored.

= Tools =

* `set_front_page` - set a published page as the site's front page.
* `set_primary_menu` - build the primary menu from pages and links, and assign it to the theme's menu location. Undo restores titles, links, nesting, CSS classes, link target, title attribute, XFN and description, but not custom meta that other plugins add to menu items.
* `publish_page` - publish or schedule a draft; preview first with `dry_run`.
* `set_custom_css` - add CSS inside one clearly marked block of WordPress Additional CSS. Your own CSS is never touched.
* `propose_php_snippet` - store PHP for you to review. Nothing is ever run, saved as a file or loaded by the plugin.
* `list_theme_layouts` - list the live Divi Theme Builder templates and their header, footer and body layouts (read-only); with a header, footer or body id it also returns that layout's content.
* `update_theme_layout` - replace the content of a live Divi header, footer or body with a new, checked Divi 5 layout. It shows on every page that uses the template, so preview with `dry_run` first; undo restores the previous content.
* `edit_theme_layout` - find and replace literal text inside a live Divi header, footer or body, with the same checks, `dry_run` preview and undo as `update_theme_layout`.
* `manage_theme_template` - enable or disable one live Divi Theme Builder template, or change where it applies. It affects the whole site, so every real run needs the token from a preview (`dry_run`). It cannot create or delete templates.
* `find_replace_site` - replace literal text across your Divi 5 pages (and, with Theme Builder permission, the header and footer) as one undoable batch. You must preview first (`dry_run`) and repeat with the token; pages whose result would fail the layout checks are skipped; at most 50 items per run.
* `audit_site` - a read-only check of your Divi 5 pages and header/footer: layout check violations (including custom code the plugin would not save), unknown preset or color ids, and internal links to missing or unpublished pages. 25 items per call. It never makes a remote request and never changes anything.
* `build_site` - build a whole Divi 5 site as one undoable build: `add_page` creates one checked draft page per call (a page that fails the checks, or reuses a slug, is refused and the rest are kept), then the build is launched in one previewed step. Nothing goes live while pages are added, and `undo_batch` takes the whole build away again.
* `manage_global_variables` - create, edit or archive your site's Divi global variables of type numbers and strings (never deletes one). It affects every page that uses a variable, so every real run needs the token from a preview (`dry_run`); undo puts it all back.
* `manage_global_presets` - create or update your site's Divi module presets (never deletes one; updating a module's default preset needs `allow_default_presets`). A preset restyles every module that cites it, so every real run needs the token from a preview (`dry_run`); `undo_batch` puts the changes back as long as nothing changed them afterwards.
* `manage_global_colors` - create, recolor, rename or deactivate your site's Divi global colors (never deletes one; the five theme colors only with `allow_theme_colors`). It affects every page that uses a color, so every real run needs the token from a preview (`dry_run`); undo puts it all back.
* `set_custom_fields` - set custom field values on one page, Divi Project or other post you can edit (only keys your site already uses; never protected or secret keys, code, or ACF lists and images; all or nothing; `dry_run` previews; `undo_batch` puts the values back as long as nothing changed them afterwards).
* `create_product` - create up to 25 new simple WooCommerce products per call as drafts (never published): name, descriptions, SKU, regular and sale price, stock, backorders, existing categories and tags, a main image and gallery from your Media Library, weight, dimensions, tax status, virtual and sold individually. Needs WooCommerce. Everything is checked first and nothing is created unless every product passes (unknown categories, tags or images are refused, never created); each saved product is read back and compared, and a difference removes what the call created. `dry_run` previews; one `undo_batch` moves the created drafts to the trash unless you edited, published or trashed one since. It never changes an existing product.
* `update_products` - change existing WooCommerce products (simple, external and variable): regular and sale price with a sale schedule, stock, name, descriptions, SKU, existing categories and tags, images, weight, dimensions, tax status, and the price and stock of a variable product's variation rows. Needs WooCommerce. It changes live products, so every real run needs the token from a preview (`dry_run`), which shows each change as before and after; a product that changed since the preview is skipped, never overwritten. Everything is checked first and each saved product is read back and compared; a failure puts every product the call touched back. It never publishes, unpublishes, creates or deletes a product. One `undo_batch` puts the previous values back unless you changed those fields since.
* `bulk_adjust_prices` - raise or lower the regular prices of every product a filter matches (categories, tags, types, stock status, on sale or not, name search, product ids, and which statuses; published products only unless you say otherwise) by a percent or a fixed amount. Needs WooCommerce. Sale prices are never touched. Prices are calculated exactly (no floating point), rounded to your shop's decimals, and optionally made to end in what you choose (for example `0.95`). A product that cannot be adjusted (no regular price, a price at or below its sale price, a price of zero or less) is skipped with a reason and the rest proceed; a variable product is adjusted as a whole or not at all. It changes live prices, so every real run needs the token from a preview (`dry_run`), which lists every product with its price before and after; a product that changed since the preview is skipped, never overwritten. A call adjusts at most 100 products. A failed save puts every product the call touched back. One `undo_batch` puts the previous prices back unless you changed them since.
* `switch_design` - restyle up to 25 Divi 5 pages or Divi Projects built with the free plugin to another of its design languages and/or style kits: colours, fonts, headline type, section spacing and every kit-styled button, card, rule, chip, accordion, form and image. Deterministic: no AI, no custom CSS, the same answer every time. Text, images, links and layout are never changed. Palette colours and fonts are switched by role in every block. Kit styling (frame, corners, padding, shadow, hover) is switched on blocks that exactly match a kit style, and with `mode: conform` (opt-in) also on near matches; every other block keeps its own frame, corners, padding, shadow and hover and is listed, as are colours and fonts it does not recognise. A page whose design cannot be told safely is skipped with a request for `from_language` or `from_kit`. Every real run needs the token from a preview (`dry_run`), which reports what would switch and what is left; a page changed since the preview is skipped, every result passes the layout checks before it is saved, and one `undo_batch` puts every page back. Needs free plugin 4.15.0 or newer (it says so plainly otherwise).
* `manage_mega_menu` - turn the global header's menu into a mega menu built from Divi's own modules (no custom code): `status` lists the 14 layouts and the menu items, `apply` puts a layout on every item or on one (`item_id`), `update` rebuilds the panels from the menu as it is now, and `remove` puts the plain menu back. If you changed a panel in the Divi builder, say `edited: keep` or `edited: rebuild`. Every change goes through the layout checker, keeps an undo point and is one batch for `undo_batch`; `dry_run` previews. Needs the Theme Builder permission and edits the global header only. Writing a panel's own headline, text, button and picture stays in the Mega menu tab.
* `manage_component` - restyle or rewrite an existing Divi Component (global module) once, for every page that shows it. A preview (`dry_run`) lists the pages and layouts that use it and every save needs its token. Slots and per-page settings are protected, the change is checked like any page write, and it is undoable. It does not create, convert, detach or delete a component, and it needs Divi 5.15 or newer.
* `create_post` - create ONE draft blog Post from a saved Divi Library layout and the client's article. You rename one layer of the Library layout to start with `BODY` (once); the tool puts the article into that layer, as a text module or as headings, text, buttons, dividers and images, and leaves everything else in the layout byte for byte as it was. A preview (`dry_run`) shows what will be placed and every save needs its token; it is checked like any page write, read back after saving, and always a draft, never published. Every word of the article is kept (the report says so), text that looks like a Divi token or shortcode stays plain text, and images that are not in your Media Library become placeholders and are listed (`require_images` refuses instead). One `undo_batch` moves the draft to the trash unless you edited it since. It only creates a post: it never updates an existing one. A layout in the old Divi 4 format, a global Component or a layout without a `BODY` layer is refused. If your Theme Builder post template already shows the title, a Post Title module in the layout shows it twice; the report says when the layout has one. It knows nothing about a firm's compliance rules and does not check the article against them. Needs the free plugin 4.20.0 or newer for this tool (it says so plainly otherwise).
* `lab_restyle` - rebuild pages that Lab (a tab of the free plugin) built, in another design language or style kit, from their stored briefs. A preview (`dry_run`) comes first and every real run needs its token; a page you edited since is skipped, never overwritten; published pages are skipped unless you set `include_published`. Every result passes the layout checks, and one `undo_batch` puts every page back. Needs free plugin 4.19.0 or newer (it says so plainly otherwise). New: not yet confirmed with every assistant.
* `list_batches` - list recent Pro changes.
* `undo_batch` - undo one batch.

Every tool is also available over REST (`POST /wp-json/ai-editor-divi5/v1/pro/<tool>`) and, except `create_post`, `manage_component`, `manage_global_colors`, `manage_global_variables`, `manage_global_presets`, `set_custom_fields`, `create_product`, `update_products`, `bulk_adjust_prices`, `switch_design`, `manage_mega_menu` and `lab_restyle` (MCP and REST only), in the free plugin's ChatGPT OpenAPI spec, with the same permission checks. The Pro tools stay off, over every transport, until the licence is unlocked. ChatGPT's newer custom connector (set up in the free plugin's Settings) uses MCP, so it is offered every Pro tool, not only the ones in the spec; we have set it up to OpenAI's published requirements but have not yet confirmed it with a real ChatGPT account.

Each tool checks the permission it really needs (for example `manage_options` to set the front page), not only that the request is authenticated.

== External services ==

This plugin contacts one external service, **divi5lab.com**, which is operated by the plugin's author. It is used only to check your licence and to look for plugin updates.

* **When:** when you activate or deactivate a licence, about once a day while a licence key is saved, and when WordPress checks for plugin updates. Never on page views of your site's visitors.
* **What is sent:** your licence key, your site URL, the product id (`ai-editor-divi5-pro`), the plugin version and your WordPress version. Nothing else, and no content from your pages.
* **Why:** to confirm the licence is valid for this site and to deliver updates.
* Terms and privacy policy: https://divi5lab.com

If the service cannot be reached, the Pro tools you already unlocked keep working. Only a licence that divi5lab.com explicitly reports as revoked or invalid locks them again; an expired or lapsed licence stops updates and support, not features.

== Uninstall ==

Deleting the plugin removes its own data (licence state, batch history, saved code proposals). It does not undo your site's front page, menu, CSS, page statuses, header or footer content or Theme Builder templates: undo those first if you want them back.

== Changelog ==

= 0.18.0 =
* New: `create_post` creates one draft blog Post from a saved Divi Library layout (the layer named `BODY` receives the article) and the client's text. Preview first, every save needs the preview's token, everything outside the body stays as in the layout, every word is kept and checked, never published, undoable. Creates only; it does not update an existing post. Needs the free plugin 4.20.0 or newer for this tool. Not yet confirmed with a real client's own layout.

= 0.17.0 =
* New: `manage_component` edits an existing Divi Component (global module). Preview first, with the list of places it appears; every save needs the preview's token; Slots and per-page settings are protected; undoable. Needs the free plugin 4.12.0 or newer for this tool.

= 0.16.0 =
* New: Suggestion mode (the free plugin's optional switch that holds changes for the site owner to approve; needs the free plugin 4.20.0) now covers `find_replace_site` and `switch_design`. With it on, each page's change is checked and then waits on the free plugin's Dashboard to be approved; an approved change is an ordinary undoable save, and nothing is written for a page that is only held.
* Changed: while Suggestion mode is on, a header, footer or body edit and `lab_restyle` are refused instead of saved, because a held suggestion cannot carry them. Previews still work. Turn the mode off for that change.
* With an older free plugin there is nothing to hold, so these tools behave exactly as before. Not yet confirmed with a real assistant.

= 0.15.0 =
* New: `lab_restyle` rebuilds pages that Lab (the free plugin's Lab tab) built in another design language or style kit, from their stored briefs. It is previewed first, undoable, and skips pages you edited since; published pages only with `include_published`. MCP and REST only.
* New: `build_site` accepts a Lab brief, so a whole multi-page site shares one look, and its pages show up in the Lab screen.
* Needs the free plugin 4.19.0 for these two. On an older free plugin only they are unavailable and say so; every other Pro tool keeps working (the add-on still runs with free 4.9.0 or newer).

= 0.14.1 =
* New: `list_theme_layouts`, `update_theme_layout` and `edit_theme_layout` now also work on the body layout of a live Theme Builder template (before, the body was listed as read-only). Same checks, `dry_run` preview and undo as the header and footer. `find_replace_site` and `audit_site` still only walk pages, the header and the footer, never a body.

= 0.14.0 =
* New: Pro abilities for the WordPress Abilities API (WordPress 6.9 and later), in the `jhmg-ai-editor-pro` category, so any assistant, including one working with Divi's upcoming MCP, can ask for them: `audit-site`, `design-review-site`, `find-replace-site`, `list-batches`, `start-batch`, `end-batch`, `undo-batch`, `get-mega-menu` and `set-mega-menu`. The plugin is designed to work alongside Divi's upcoming MCP and has not been tested against it yet, because it is not released.
* New: `design-review-site` returns one prioritised fix list for 25 pages at a time: unreadable text and links to missing pages first, then Divi's stock look and ids your site does not have, then repeated sections, uneven spacing and colors that should use a global color. `audit-site` also reports design problems by page, with recipes to try.
* New: undo for a whole batch of changes made by any tool. Changes are grouped from the page history by who made them and when, or between `start-batch` and `end-batch`, and `undo-batch` puts every page back. A page changed after the batch is skipped with the reason; a newer change is never overwritten and no page is ever deleted. Nothing new is stored: batches are worked out from the free plugin's history.
* New: "Strict validation for AI writes" (Pro tab, off by default). A Divi page saved by an ability, an application password or the REST API is checked right after it is saved, and a page that fails is listed in the Pro tab and in an admin notice. It only flags: nothing is blocked, changed or rolled back, and no page content is stored.
* New: a "What's new" panel at the top of the Pro tab (once per version, dismissible), and a short note on what Pro adds to a Divi MCP setup.
* New: the Mega menu tab: turn the header's menu into a mega menu with 14 ready-made layouts in 6 families (columns, feature, icons, latest posts, showcase, grouped list with counts), built from your own menu in Divi's own modules with no custom code. Pick a layout for every item or for one item (also as the `manage_mega_menu` tool and the `get-mega-menu` and `set-mega-menu` abilities for your assistant, MCP and REST only), add your own headline, text, button and picture where a layout has a card, keep your hand edits when you update (it asks first), choose which menu it follows, and change icons per link. The phone and tablet keep the native menu. Every change goes through the layout checker, keeps an undo point and is one batch you can undo under Recent Pro changes. It needs the Theme Builder permission and edits the global header only.
* Fix: uninstalling now removes the companion features' options (batch sessions, the strict validation switch and its list) and the "What's new" dismissals.
* Needs the free plugin 4.17.0 for these features only. On an older free plugin the Pro tab shows a notice asking you to update it, the new features stay off, and every other Pro tool keeps working (the add-on still runs with free 4.9.0 or newer).
* The 22 existing Pro tools, their REST routes and the ChatGPT spec are unchanged.

= 0.13.0 =
* New: `switch_design` restyles up to 25 pages or Divi Projects built with the free plugin to another of its 10 design languages and/or 40 style kits in one call: palette, fonts, headline type, section spacing and every kit-styled button, card, rule, chip, accordion, form and image. No AI and no custom CSS: the same answer every time.
* Preview first (`dry_run`): it lists what would switch and what is left as it is, and gives a one-time token. A page changed since the preview is skipped, every result passes the layout checks before it is saved, and one `undo_batch` puts every page back.
* `mode: conform` (opt-in) also restyles hand-written blocks that drifted from a kit style. The default only switches blocks that match a style exactly.
* A page whose current design cannot be told safely is skipped with a request for `from_language` or `from_kit`.
* Over MCP and REST only: this is the 22nd Pro tool, and the older ChatGPT Action importer's 30 operations are used up.
* Needs the free plugin 4.15.0 for this tool only. On an older free plugin `switch_design` says so plainly and every other Pro tool keeps working (the add-on still runs with free 4.9.0 or newer).

= 0.12.1 =
* Fix: Divi 5.15.1 no longer lets any save leave out an existing global variable (its own "delete" is archive), which made `undo_batch` unable to finish undoing a variable that `manage_global_variables` had created. Undoing a created variable now archives it (it keeps its label, value and place, and undoing that undo makes it active again). It still never deletes a variable, and it still leaves a variable alone that changed after the batch.
* Fix: when Divi refuses a variable save, the tool now says so in Divi's own words instead of reporting only that nothing was stored.
* Checked on Divi 5.15.1: global colors, module presets and Theme Builder header/footer tools are unaffected.

= 0.12.0 =
* New: `bulk_adjust_prices` raises or lowers the regular prices of every product a filter matches by a percent or a fixed amount: exact decimal arithmetic, your shop's rounding, an optional "end in" such as `0.95`, a preview with every price before and after, a single-use token for the real run, products that cannot be adjusted skipped with a reason, products changed since the preview skipped, a rollback if anything fails to save, and one undo. At most 100 products per call. It never changes sale prices, statuses or anything else.
* Over MCP and REST only: this is the 21st Pro tool, and the older ChatGPT Action importer's 30 operations are used up.
* Needs the free plugin 4.9.0 or newer (the free plugin's read-only product tools, `list_products` and `get_product`, ship in that version; `update_products` and `bulk_adjust_prices` tell the assistant to read current values with them).

= 0.11.0 =
* New: `update_products` changes existing WooCommerce products: prices and sale schedules, stock, texts, SKU, categories, tags, images, weight, dimensions and tax status of simple, external and variable products, and the price and stock of a variable product's variation rows. Up to 25 products per call. Every real run needs the single-use token of a preview (`dry_run`) that shows each change as before and after; a product that changed since the preview is skipped. Checked before anything is saved, read back after, and put back if anything fails. It never changes a product's status, type or slug and never creates or deletes one. One `undo_batch` restores the previous values unless you changed those fields since.
* Over MCP and REST only: this is the 20th Pro tool, and the older ChatGPT Action importer's 30 operations are used up.

= 0.10.0 =
* New: `create_product` creates new simple WooCommerce products as drafts: name, descriptions, SKU, prices, stock, existing categories and tags and Media Library images, weight, dimensions and tax status. Up to 25 products per call, checked before anything is saved: if one is refused none is created and every reason is listed. A product is never published, an existing product is never changed, and every saved product is read back and compared (a difference removes what the call created). Add `dry_run` to preview. One `undo_batch` moves the created drafts to the trash, unless you edited, published or trashed one since.
* Over MCP and REST only: this is the 19th Pro tool, and the older ChatGPT Action importer's 30 operations are used up.

= 0.9.0 =
* New: `set_custom_fields` sets the custom field values of ONE page, Divi Project or other post you can edit, so an assistant can fill in what a layout shows through Divi's custom field binding (for example an Advanced Custom Fields name, price or link). Every field is checked first and nothing is written unless all of them pass: a key must already exist on your site (an Advanced Custom Fields field, or a key a post already uses), keys WordPress keeps private and names that look like passwords or tokens are refused, and so are values that contain code. Add `dry_run` to see each field's before and after without saving anything. A real run is one batch, and `undo_batch` puts every value back as long as nothing changed it afterwards.
* Over MCP and REST only: this is the 18th Pro tool, and the older ChatGPT Action importer's 30 operations are used up.
* Needs the free plugin 4.8.0 or newer (the free plugin reads custom fields and edits Divi Projects from that version).

= 0.8.0 =
* New: `manage_global_variables` creates, edits and archives your site's Divi global variables of type numbers (for example `12px` or `clamp(1rem, 2vw + 1rem, 3rem)`) and strings (short plain text), so an assistant can set spacing, radius and size tokens before it builds pages. It never deletes a variable. Every real run needs the single-use preview token of a dry run of the same arguments; variables that changed since the preview are skipped and reported, never overwritten. Values are checked strictly (a number with an optional unit or calc, clamp, min, max of those; plain text without braces, semicolons, quotes, comment markers, unbalanced brackets or code). It needs Divi's Variables Manager permission as well as the theme options permission. One `undo_batch` puts it all back; undoing a created variable archives it (Divi never deletes a variable), unless it changed since.
* Variables are written in the same stored form as Divi's own Variables Manager (with their id, type and update time), so a layout that cites one renders it.
* Images, links, fonts and gradients variables are carried through untouched (they are not written yet). A site whose stored variables Divi's own save would damage (for example a stored colors group) is refused with the reason instead of being changed.
* Over MCP and REST only: this is the 16th Pro tool, and the older ChatGPT Action importer's 30 operations are used up by the first 14 (16 free + 14 Pro).
* New: `manage_global_presets` creates and updates your site's Divi module presets (for example a heading style) so an assistant can set the look of a whole kind of module before it builds pages. Creating never changes an existing preset; changing a preset or a module's default preset restyles every module that uses it, so each run needs the single-use preview token of a dry run, custom CSS and code in a preset are refused, and `undo_batch` puts the changes back as long as nothing changed them afterwards (a default preset Divi adds for a module that had none goes too). It never deletes a preset. Updating a module's default preset also needs `allow_default_presets`.
* Presets stored in a form this tool does not manage (old-style entries, and option-group presets) are carried through untouched and refused as a target.
* Over MCP and REST only: this is the 17th Pro tool and the third that is MCP and REST only (after `manage_global_colors` and `manage_global_variables`), and the older ChatGPT Action importer's 30 operations are used up by the first 14 (16 free + 14 Pro).
* `audit_site` now also reports global variable ids (`gvid-...`) that a page cites but your site does not have (code `UNKNOWN_VARIABLE_ID`); Divi silently drops such a value.
* `audit_site` now also reports Divi dynamic content bound to a custom field (for example an ACF field) that your site does not have (code `UNKNOWN_CUSTOM_FIELD`); Divi shows an empty module for it. Needs the free plugin 4.7.0 or newer for this check.
* Fix (also in 0.7.0's code path): an `undo_batch` takes the site-wide lock before it first reads the global colors.

= 0.7.0 =
* New: `manage_global_colors` creates, recolors, renames and deactivates your site's Divi global colors, so an assistant can set the palette before it builds pages. It never deletes a color. Every real run needs the single-use preview token of a dry run of the same arguments; colors that changed since the preview are skipped and reported, never overwritten. The five theme colors (primary, secondary, heading, body, link) change only when you pass `allow_theme_colors`, and only their color. Color values are checked strictly (hex or rgb/rgba/hsl/hsla numbers only). One `undo_batch` puts it all back; undoing a created color removes it, unless it changed since.
* Over MCP and REST only: this is the 15th Pro tool, and the older ChatGPT Action importer's 30 operations are used up by the first 14 (16 free + 14 Pro).

= 0.6.0 =
* New: licence tiers (Personal, Freelancer, Agency) with per-tier site limits shown on the Pro tab.
* Expiry notice: a dismissible admin notice shows when your licence has ended (expired, canceled, or past due), but all 14 Pro tools keep working.
* Licence server: site-limit errors are caught and shown on the Pro tab so you can upgrade or free up a slot.
* No prices in the plugin; all tier and site information comes from the licence server.

= 0.5.0 =
* New: `build_site` builds a whole Divi 5 site as one undoable build. `add_page` creates one checked draft page per call: a page that fails the layout checks, or whose slug another page already uses, is refused with the exact reason and the pages already added are kept. `status` lists the build. `launch` publishes the pages, sets the front page and rebuilds the primary menu in one step, after a preview (`dry_run`) and with its single-use token; pages that changed or lost their slug since the preview are skipped and the rest goes live. Nothing is visible on the live site before the launch.
* One `undo_batch` takes the whole build away again (the menu and the front page come back, the pages go to the trash, unless your menu or front page still uses them); a page you edited in the Divi builder afterwards is skipped and reported, never trashed behind your back, even with the force option. An unfinished build can be abandoned the same way, and the undo closes it even when nothing could be restored.
* `build_site` uses the last of the 30 operations the older ChatGPT Action importer accepts (16 free + 14 Pro).

= 0.4.1 =
* Safer previews: the token a preview returns now only works for the person who made it, only once, and only within 30 minutes. A preview of a Theme Builder template change has the same rules (it used to have no time limit).
* `audit_site` continues by page id, so pages added or deleted between two calls can no longer make it skip or repeat a page; it looks up each distinct link once per call, and it no longer says whether a draft or private post you cannot read is a draft or private.
* REST: a request body that was not sent as JSON is refused with 400 instead of running the tool with its defaults.
* ChatGPT spec: operation summaries are cut at a word and never inside brackets, and the 401 and 500 answers are documented.
* A header or footer preview that changes nothing now also reports whether the stored layout passes the checks, and a Theme Builder template write that Divi accepts without changing anything is reported as no change.

= 0.4.0 =
* New: `find_replace_site` (literal find and replace across your Divi 5 pages as one previewed, undoable batch) and `audit_site` (a read-only check for layout problems, unknown preset or color ids and links to missing or unpublished pages).
* New: every Pro tool is also available over REST (`POST /wp-json/ai-editor-divi5/v1/pro/<tool>`) and in the free plugin's ChatGPT OpenAPI spec, with the same permission checks as the MCP tools.

= 0.3.0 =
* New: edit the live Divi header and footer (`list_theme_layouts`, `update_theme_layout`, `edit_theme_layout`): checked like every page write, previewed with `dry_run`, undoable.
* New: `manage_theme_template` enables, disables or re-targets one existing Theme Builder template (preview token required, undoable). It cannot create or delete templates.

= 0.2.0 =
* Licence checks: a server error page can no longer lock your Pro tools; refreshes back off during an outage.
* New: batches and one-step undo (`list_batches`, `undo_batch`).
* New: `set_front_page`, `set_primary_menu`, `publish_page`, `set_custom_css`, `propose_php_snippet`.

= 0.1.0 =
* Skeleton: licensing, compatibility guard and the Pro admin tab.
