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
| Does a Theme Builder post template interfere? | The dev site has the template "All Posts" (`singular:post_type:post:all`, enabled): body class `et-tb-has-template et-tb-has-header et-tb-has-body et-tb-has-footer`; its post-content module (1) draws the post's layout. The words still appear once and there is a single title, so on THIS site the template and the layout do not double anything. |
| Divi's builder address for the post | `et_fb_get_builder_url` gives `/?p=<id>&et_fb=1&PageSpeed=off`, the normal builder address for a post. |

## Not tested (and why)

- A Theme Builder post template whose body carries its OWN title or byline module: the dev site's "All Posts" template does not, so a visible double title is untested. If Dan's site does that, the title module in the library layout would repeat it. This is the "title and date dynamic or not, template or not" question that needs his real layout; the tool reports `layout_static_text` and leaves the layout alone.
- The Visual Builder opening the post (an interactive page; only the address was checked).
- A user without `unfiltered_html` saving a post (kses): Task 9 checks it.

VERDICT: GO
