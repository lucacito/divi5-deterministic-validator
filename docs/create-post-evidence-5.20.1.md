# Pro `create_post`: does Divi 5 treat a Post like a page? (evidence)

Spike `scripts/spike-divi-post.php`, run 2026-12-21 on the dev site: Divi **5.20.1**, WordPress 7.1.2, theme Divi, free plugin 4.21.0, Pro 0.17.0 active (the Pro plugin is not used by the spike). The plan named this file `...-5.15.1.md`; the dev site now runs 5.20.1, so the file carries the real version.

Two fixtures (`pro-addon/tests/fixtures/create-post-layout.txt`, a BODY-labelled `divi/text`, and `create-post-layout-container.txt`, a BODY-labelled `divi/group`) were saved as a throwaway DRAFT `post` with meta `_et_pb_use_builder` = `on` and `_et_pb_use_divi_5` = `on` (through `wp_insert_post`, content `wp_slash`ed), and as a throwaway draft page for comparison. Both pass `LayoutGate::check()` and hold no lock. Everything the spike made was deleted (0 leftovers).

## What was found

| Question | Result (both fixtures alike) |
|---|---|
| Is the content stored unchanged on a `post`? | Yes, byte for byte (as admin). Both builder flags read back `on`; type `post`, status `draft`. |
| Does Divi list posts as builder types? | Yes: `et_builder_get_enabled_builder_post_types()` = page, post, project, product. |
| Does `the_content` render the layout for a post, as for a page? | Yes. No PHP error, no notice, no block comment leaks. 4 modules / 3 sections for the text fixture (5 / 3 for the container), the same counts as the page. |
| Are the client words, the author box and the four disclaimers each shown once? | Yes: 1, 1, 1, 1. |
| Does the dynamic `divi/post-title` module follow the Post's title? | Yes. On a Post it also prints the byline (author, date, categories, comment count: "admin \| Dec 21, 2026 \| Uncategorized \| 0 comments"), which a Page does not. So the rendered words of a Post and a Page differ only by that byline. |
| A real front-end request of the draft with an admin login cookie (`/?p=ID&preview=true`)? | HTTP 200, the whole themed page; every marker word once; one `h1`; one post-title module. |
| Does a Theme Builder post template interfere? | The dev site has the template "All Posts" (`singular:post_type:post:all`, enabled): body class `et-tb-has-template et-tb-has-header et-tb-has-body et-tb-has-footer`; its post-content module (1) draws the post's layout. The words still appear once and the page has one `h1`. CORRECTION (live gate, 2026-12-21, from a screenshot): the title is nevertheless drawn TWICE, once by the template's own title block at the top and once by the layout's `divi/post-title` module (with its byline), so on THIS site the template and the layout do double the title. The `h1` count did not show it. |
| Divi's builder address for the post | `et_fb_get_builder_url` gives `/?p=<id>&et_fb=1&PageSpeed=off`, the normal builder address for a post. |

## Not tested (and why)

- Which of the two titles Dan wants: the tool leaves the layout alone and says, in the report's `notes` and `layout_title_modules`, when the layout holds a Post Title module ("if your Theme Builder post template also shows the title, the title will appear twice"). It cannot tell whether his template draws a title as well.
- The Visual Builder opening the post (an interactive page; only the address was checked).
- A user without `unfiltered_html` saving a post (kses): Task 9 checks it.

## Live gate (Task 9)

`node scripts/verify-pro-create-post.cjs` (no Make target: the owner's Makefile is not edited by this work). It starts a helper WP-CLI container that mounts this branch's Pro add-on and free plugin over the dev site's WordPress volume (the compose containers mount the main checkout, whose Pro add-on has no `create_post`), runs `scripts/verify-pro-create-post.php`, opens the three posts it leaves in a real browser at 1280 and 400 px, cleans up and removes the container. Dev site (Divi 5.20.1, WordPress 7.1.2), two consecutive runs: **61 PASS, 0 FAIL both times**, the second proving the cleanup (no post, Library layout, user or batch row left).

What it proves on the real site: the Library listing and marker kinds; a dry run creating nothing; one draft **post** with both builder flags and the stored bytes equal to the layout's own bytes before and after the BODY value (checked independently of the splice code); REST and MCP saving byte-identical content; Divi rendering each client word, the author box and the disclaimers exactly once through the "All Posts" Theme Builder template, one `h1`, no PHP text; a hostile body shown as literal words; a subscriber refused (tool and REST 403); a missing id and a draft layout refused in the same words; a spent token refused; a layout edited between dry run and create refused; undo, undo of the undo, and an edited draft left alone; the container (BODY group) layout; `require_images`; Suggestion mode on; an editor without `unfiltered_html` (kses) got byte-identical content.

Findings the gate made (both fixed, each with a failing test first):
1. A shortcode in the article RAN: `[et_pb_section]` drew an empty section, because WordPress runs shortcodes over a post's text. `BodyConverter::inert()` now writes `[` as `&#91;` as it already does for `{` and `$` (`BodyConverterTest::testShortcodeLookingTextStaysLiteral`, and the hostile-body test of the tool). The free plugin's `html_to_divi` probably has the same behaviour; the free plugin was not touched.
2. The title is drawn twice on a site whose Theme Builder post template has its own title block (above): reported in `report.notes` and `report.layout_title_modules`.

Not covered: the Visual Builder opening the post; a template without its own title; Dan's real layout; a Media Library image (the gate has no uploaded picture, so only the placeholder path ran live); an editor role where Divi's Library permission is switched off (covered by a unit test only).

VERDICT: GO
