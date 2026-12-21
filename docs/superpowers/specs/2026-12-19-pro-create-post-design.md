# Pro `create_post`: client content into a draft blog post, from a saved Divi layout

Status: design, awaiting owner approval. Nothing is built. Pro add-on only; the free plugin and the validator are untouched.

## Intent

A Pro client (Dan McNamara, a financial-advice firm) receives written content from his clients and turns it into blog posts. He builds each post in the Divi builder from one saved layout in his Divi Library (title area, body, author box, disclaimers, footer pieces), then copies and pastes the client's text into it and proofs it. The copy and paste is the pain. The plugin today refuses Posts (`EditTarget::ALLOWED_TYPES = ['page','project']`), so no tool helps.

`create_post` lets an assistant take the client's content and a saved library layout and produce a **draft Post**: the layout's fixed parts kept exactly, the client's words placed where the body goes. The person proofs and publishes.

## Goals

- One call: library layout + title + body content in, one **draft** `post` out, opening in the Divi 5 builder.
- Everything outside the body spot is byte for byte the layout's (author box, disclaimers, any fixed part).
- The client's wording is kept verbatim. The tool never rewrites, corrects or drops words. Proofing suggestions are the assistant's job and stay in chat.
- Honest report: what was placed, what could not be (for example an image with no slot), and proof that no text was lost.
- Every save passes the deterministic layout gate. Undoable as one recorded batch.
- A dry run (preview) before anything is created.

## Non-goals (v1)

- Updating or editing an existing Post. (Next step once creation is proven.)
- Publishing, scheduling, or changing a Post's status.
- Creating categories, tags or authors; featured image; SEO fields; Post excerpt.
- Regular block-editor (Gutenberg) Posts, and Posts that rely only on a Theme Builder post template.
- Any change to `EditTarget`, the free plugin's Page/Project allow-list, or the validator.
- Typo fixing or style editing by the tool.

Anti-goal: a tool that silently changes a financial firm's wording or edits the disclaimer text.

## Constraints

- Pro add-on only (`pro-addon/`), MCP and REST only (`ProOpenApi::MCP_REST_ONLY`: the 30 ChatGPT operations are used up).
- Does not widen free `EditTarget`; widening it earlier changed Pro's `publish_page` by accident. A new Pro `PostTarget` is post type `post` only.
- Layout writes go through `LayoutGate::check()`; locks (`LockedBlocks`) and `CodePolicy` apply (a layout holding a Code module is refused, as everywhere).
- The body converter is the existing deterministic HTML converter (`HtmlToDivi`, `HtmlProse`, `DiviMarkup`); no new Divi markup is invented. Any attribute path must already be grounded.
- Capabilities: the licensed Pro tool registry's check, plus `edit_posts` and `edit_post` on the result; reading a library layout needs Divi's library capability (`divi_library`); a missing capability is reported without revealing the layout.
- Drafts only. Never trashes or edits anything except a draft it created and only while unchanged (changed-since rule, as `PageCreatedKind`).
- Suggestion mode (Pro): `create_post` makes a draft only, like `build_site` it is exempt (decide in the plan by reading `SuggestionGate`).

## Approaches considered

1. **Fill the layout's existing text slots** (a Posts version of `page_texts` + `copy_title`). Smallest change, but client content never has the same number of paragraphs and lists as the layout's placeholders; rejected.
2. **Splice the body into a clone of the library layout** (chosen). The assistant sends the client content as plain headings, paragraphs and lists; the existing deterministic converter turns it into Divi blocks; the tool places them at one marked spot of a clone of the saved layout; the rest is untouched.
3. **Plain block-editor Post.** Simplest, but it does not match how this client works; rejected.

Chosen by the owner on 2026-12-19: approach 2, as a Pro tool.

## Design

### Tool

`create_post` (the 25th Pro tool, after `manage_component`; check the current count in `ToolRegistry` when planning). Arguments, strict types, unknown keys refused by name, wrong type 400 / -32602, never cast:

| key | type | note |
|---|---|---|
| `layout_id` | integer | the Divi Library item (`et_pb_layout`) to clone. Required. |
| `title` | string | the Post title (`PageTitle` rules: 1-200 characters, one line, no `<` `>`). Required. |
| `body` | string | the client's content as simple HTML: headings, paragraphs, lists, links, bold and italic, images by Media Library URL. Required, size-capped. |
| `slug` | string | optional; otherwise WordPress decides. A taken slug is refused with the reason. |
| `dry_run` | boolean | strict boolean. Preview: the report and a single-use preview token, nothing created. |
| `preview_token` | string | required to create (as `switch_design`/`lab_restyle`: bound to the user, layout hash and content hash, 30 minutes, single use). |

Discovery: `layout_id` comes from a read action (`action: "layouts"`) listing library items the user may read: id, title, whether it is Divi 5 format, whether it has a body marker and which kind of marker. Small answer, no content.

### The body spot (marker)

The body goes where the layout says, by Divi layer name (the same convention as locks): a block whose admin label starts with `BODY` (case-insensitive). The owner renames one layer once in the library layout. Two marker kinds, decided by the marked block:

- **A `divi/text` module**: its content becomes the body as allow-listed prose (headings, paragraphs, lists, links) written by `HtmlProse`. (Most likely Dan's case. To be confirmed with him.)
- **A container (`divi/group` or `divi/column`)**: the converter's modules (headings, text, images, buttons) become its children; the converter's own sections and rows are discarded.

No marker, two markers, or a marker on any other block: refused with the exact reason and the candidates listed; nothing is created. A layout in the old Divi 4 shortcode format is refused ("this library item is in the old Divi format; re-save it in Divi 5").

### Pipeline

1. Resolve the layout (library item readable by the user, published, Divi 5 content). Hash it.
2. Convert the body (`HtmlToDivi::convert`, styles off: the layout owns the look). Take `text_check` and `links` from its report.
3. Splice at the marker. Compare: every byte outside the marked block equals the layout's (hash of the layout with the marked block's content removed, before and after).
4. `LayoutGate::check()` on the result, then the existing advisories (`StyleReferences::attach`) for the report.
5. Dry run returns the report; create inserts a **draft `post`** with `_et_pb_use_divi_5` and `_et_pb_use_builder` `on` (the `DraftPage` flags; `wp_slash`), re-reads it, and records one batch item (new kind `PostCreatedKind`, a post-type-`post` twin of `PageCreatedKind`: undo trashes the draft only while it still looks as created and is still a draft; the inverse is a trash/untrash pair, as `page_trashed`).

### Report

`placed` (counts of headings, paragraphs, list items, images), `unplaced` (anything the body held that could not be written, each with a reason; images not in the Media Library become the built-in placeholders and are listed), `text_check` (the converter's proof that every word of the supplied body is in the output), `outside_marker_unchanged: true`, the layout gate verdict, advisories, and the post `{id, title, slug, status:"draft", link, edit_link}`. A failure of `text_check` or the outside-marker proof refuses the save.

### Units (all in `pro-addon/src/`, names are proposals)

`Posts/PostTarget` (post type `post` only, capability), `Posts/LayoutSource` (reads and validates the library item), `Posts/BodyMarker` (finds the marker, pure), `Posts/BodySplice` (pure: layout + converted body to new content, with the outside-marker proof), `Tools/CreatePost`, `Kinds/PostCreatedKind`, guide text in the tool definition. `ProOpenApi::MCP_REST_ONLY` gains `create_post`; `ProGoldenTest` goldens are re-frozen deliberately; `ReadmeTest` and the Pro readme/changelog are updated at release, not before.

## Proof plan

- Pure tests: marker finding (none, two, wrong block, label case), splice (outside bytes equal, nested marker, empty body), strict arguments, token binding, `PostCreatedKind` changed-since rules, hostile body (script, handlers, `{{aied:...}}` and `$variable(` strings in client text stay literal), 200 seeded random bodies keep `text_check` true.
- A fixture layout modelled on the example post (title, date, intro, subheads, two bullet lists, two images, author box, four disclaimer paragraphs), built through the validator's own markup, passes the gate.
- **Live gate (Divi 5.15.1, dev site, self-cleaning)**: first a spike that a `post` with the builder flags and a Divi 5 layout opens in the builder and renders on the front end with and without a Theme Builder post template; then the tool end to end through the real MCP handler and REST route: a created draft equals the expected content, renders in a real browser at 1280 and 400 px with every client word present and the fixed parts unchanged, a hostile body renders literally, a user without `edit_posts` is refused, undo trashes the draft and a draft edited since is left alone.

## Risks and open items

- **Divi 5 on Posts is unproven** here. The spike comes first; if Divi does not treat a Post the same way, the design changes before any tool code.
- The client's saved layout may be Divi 4 format or may hold the body in a different shape than assumed (one text module vs separate modules). The marker covers a text module and a container; anything else needs his layout.
- The client has not yet confirmed where the body sits in his layout or whether images come from him or the client.
- The tool does not know a firm's compliance rules; it only guarantees wording is kept and fixed parts are untouched. Public wording must say exactly that, never "compliant".

## Calls made after the builder check (the author's, marked so they can be changed)

- **Marker renaming:** the person renames one layer in their library layout to start with `BODY`, once. If none is found the tool lists the candidates (text modules and containers with their layer names and paths) so the assistant can tell them which to rename. The tool never edits the library item.
- **Both marker kinds in v1.** The text-module path is built first; the container path follows in the same plan, because the live gate and the converter path differ and each gets its own tests.
- **Title and date:** the tool fills only the body spot. A dynamic title or date module in the layout follows the Post itself (a `divi/post-title` module follows the Post's title: proven for renames on Divi 5.14). Static placeholder text elsewhere in the layout is left alone and listed in the report as `layout_static_text` (a short count and the first few strings), so a leftover "Title here" is seen, never silently published.
- **Images:** an image that is not in the Media Library becomes the built-in placeholder, is listed in `unplaced` with a clear warning, and the draft stays a draft. The person decides; there is no silent publish. An optional strict boolean `require_images` (default false) refuses instead.
- **Spike go/no-go:** the owner decides, after seeing the spike's result. No-go means the feature stops and the client is told Posts built in the Divi builder cannot be created here yet; a Page is not a fallback, because it is a different content type.

## Needs the client's answer (not blocking the spike)

- His library layout: Divi 5 or Divi 4 format, where the body sits, whether the title and date are dynamic modules, whether his site uses a Theme Builder post template. A redacted export of the layout (Divi's own export) would settle all of these at once and replace the invented fixture with a real one.
- Where his images come from (his or the client's).

## Left to the builder

Exact tool description text, the layouts action's answer shape, size caps, token details (follow `switch_design`), whether `create_post` joins Suggestion mode (read `SuggestionGate`), the fixture content, and the live gate's script layout (follow `verify-pro-build-site`).

## Outcome

Built on branch `feat/pro-create-post` (Tasks 1-10 of `docs/superpowers/plans/2026-12-19-pro-create-post.md`), not merged, not released. The spike (Task 1) returned GO on Divi 5.20.1; evidence in `docs/create-post-evidence-5.20.1.md`.

**What was built.** `create_post`, the 26th Pro tool (MCP and REST only): `layouts` and `create` actions, dry run plus single-use token, both marker kinds (text module and container), the splice by byte offsets with `words_kept` and `outside_unchanged` proofs, `LayoutGate`, read-back after saving, one undoable batch (`post_created` / `post_trashed` kinds), Suggestion mode left alone (draft-only tools are outside it). Units under `pro-addon/src/Posts/`, `Tools/CreatePost.php`, `Kinds/Post*Kind.php`.

**Gate numbers.** Live gate `node scripts/verify-pro-create-post.cjs`: 61 PASS, 0 FAIL, twice in a row, cleanup proven. Pro suite 3,363 tests OK; free suite 7,322 tests with only the owner's untracked `MarketplaceProEditionTest` failing (known, unrelated). `wp-plugin/src/EditTarget.php` still reads `ALLOWED_TYPES = [ 'page', 'project' ]`.

**Deviations and calls** (the author's, marked so they can be changed):
- The tool's token argument is `token`, as in `switch_design` (not `preview_token`).
- The token's item map carries the layout's hash, so a layout edited between dry run and create gets its own message; the arguments hash does not include it.
- A per-tool free-plugin guard (`PostSupport`) instead of widening `Compat::REQUIRED_CLASSES`: an older free plugin disables only this tool.
- A post whose stored content differs from the planned content is deleted and refused.
- `BodyConverter` writes `[` as `&#91;` too. The live gate found that `[et_pb_section]` in a client body ran as a Divi shortcode.
- The live gate has no Make target (the owner's Makefile is not edited) and runs through a helper container that mounts the branch's code.
- The title can be drawn twice: on the dev site the Theme Builder "All Posts" template shows the title and the layout's own Post Title module shows it again. The tool cannot know the owner's template, so it reports `layout_title_modules` and a note.

**Final review.** A fresh reviewer found no Critical issue and three Important ones in `BodyConverter`, all fixed with a failing test first (block-level `<div>` lines run together with `words_kept` true; an image token in the client's alt text resolved to a plugin URL; `[shortcode]` in a button link). Deferred minors: a repeated title with no slug given is refused as "slug already used" (the assistant must pass a slug; the spec said WordPress decides); a BODY text module with its own tablet/phone text keeps the old placeholder on those devices; the read-back checks type and content but not status or the two builder flags; a Library layout holding an unverified module (Contact Form 7, WooCommerce, an add-on) is refused because the gate runs without the layout as baseline (owner decision); a Component with an unreadable state counts as not a component; the `layouts` listing shows a Component with a marker and does not say it cannot be used; one live check is worth making with a layout that has a semantic-tag group (Divi may re-serialise such a page, which would make the read-back refuse).

**Not covered / limits.** v1 creates only. The person renames one Library layer to `BODY` once. Divi 4 format, a Component or no `BODY` layer is refused. Images outside the Media Library are placeholders (the gate had no uploaded picture, so only the placeholder path ran live). The Visual Builder opening the post is untested. No client has used it; only Divi 5.20.1 on the dev site was tested. The free `html_to_divi` probably has the same shortcode-in-text exposure (free plugin untouched).

**Owner decisions left.** Release and Pro version bump; the Pro readme and divi5lab.com wording (never "compliant"); whether to extend to updating existing Posts; the client's real layout export.
