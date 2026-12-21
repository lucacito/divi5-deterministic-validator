# Pro `create_post` Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Pro tool `create_post` that clones a Divi Library layout, puts a client's content at the layout's `BODY` spot, and saves one draft blog Post, checked, undoable and previewed first.

**Architecture:** Pure units in `pro-addon/src/Posts/` (marker finder, body converter, splice) feed one tool (`Tools/CreatePost`) that mirrors `switch_design`'s dry-run-and-token flow and `build_site`'s draft creation. A new item kind `PostCreatedKind` (a post-type-`post` twin of `PageCreatedKind`) makes the creation one undoable batch. The free plugin and the validator are not touched: `EditTarget` stays pages and Projects.

**Tech Stack:** PHP 8, PHPUnit (`make test-pro`), the free plugin's `HtmlToDivi`/`HtmlSource`/`HtmlProse`/`LayoutGate`/`LockedBlocks`, the validator's `BlockParser`, the dev site's Docker WordPress (Divi 5.15.1) for the live gate.

**Spec:** `docs/superpowers/specs/2026-12-19-pro-create-post-design.md` (approved 2026-12-19). Read it first; this plan only decides what it leaves to the builder.

## Global Constraints

- Pro add-on only (`pro-addon/`). No change to `wp-plugin/`, `src/`, `wp-plugin/validator/` or `EditTarget::ALLOWED_TYPES`.
- MCP and REST only: `create_post` joins `ProOpenApi::MCP_REST_ONLY` (the ChatGPT importer's 30 operations are used up).
- Drafts only; never publish, trash or edit anything except a draft this tool created and only while unchanged.
- Every layout passes `LayoutGate::check()`; `CodePolicy` and locks apply.
- The client's words are kept verbatim; the tool never rewrites, corrects or drops them. No Divi attribute path is invented: bodies are written only by `HtmlToDivi`/`HtmlProse`/`DiviMarkup`.
- Strict arguments: unknown keys refused by name, wrong types `\InvalidArgumentException` (400 / -32602), never cast; `dry_run` and `require_images` strict booleans.
- Title rules are `PageTitle` (1-200 characters, one line, no `<` `>`, no direction-control characters).
- No release, version bump, readme edit or zip rebuild. `ReadmeTest::UNRELEASED_TOOLS` gains `create_post`.
- The owner's `Makefile` has uncommitted marketplace changes: do NOT edit it. The live gate has no Make target (run it with the `docker compose exec` command in Task 9).
- Work on branch `feat/pro-create-post` from `main`, in a worktree (superpowers:using-git-worktrees), because the owner's main checkout has uncommitted marketplace files.
- Public wording (tool description, report) never says "compliant"; it says the wording is kept as written and the fixed parts are untouched.
- Commit trailer: `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.

## Review Focus

Input classes the spec implies and the tasks must pin (each has its test in the task named):

1. Client text that looks like plugin machinery (`{{aied:image:x}}`, `{{aied:kit:...}}`, `$variable(x)$`, `<script>`, `&amp;`) stays literal or is dropped and reported, never resolved (Task 4 and 6).
2. A marker that is wrong: none, two, a label like `Bodyguard`, a marker inside a LOCK-named block, a marker on a block that is neither a text module nor a container (Task 2 and 6).
3. A library item that is not usable: Divi 4 shortcode content, a global Component, a draft, not found and not allowed answering alike (Task 5).
4. A body that is empty, whitespace only, over the size cap, or one that makes the result over the layout gate's size limit (Task 3 and 6).
5. Dry run then create where the layout, title, body or slug changed, a reused token, and a token from another user (Task 6).

---

### Task 1: Spike: does Divi 5 treat a Post like a page? (live, go/no-go)

**Files:**
- Create: `scripts/spike-divi-post.php`
- Create: `docs/create-post-evidence-5.15.1.md`
- Create (read by the spike, reused by Tasks 2-9): `pro-addon/tests/fixtures/create-post-layout.txt` (a Divi 5 layout string)

**Interfaces:**
- Produces: the layout fixture file used as the "library layout" in every later test: a `divi/placeholder` wrapper holding (1) a section with a `divi/post-title` module (dynamic), (2) a section with a `divi/text` module whose layer name is `BODY client text` holding the words `Body placeholder`, (3) a section with a `divi/text` author box `Author box fixed text` and a `divi/text` of four disclaimer paragraphs `Disclaimer one.` ... `Disclaimer four.`. Every block passes `LayoutGate::check()` (assert it in the spike). A second fixture `create-post-layout-container.txt` is the same with the BODY label on a `divi/group` that holds one empty-ish `divi/text`.
- Produces: the evidence doc with a clear verdict line `VERDICT: GO` or `VERDICT: NO-GO`.

- [ ] **Step 1: Write the layout fixtures** from the shapes in `fixtures/valid/` (copy real block shapes; do not invent attributes) and a test `pro-addon/tests/CreatePostFixtureTest.php::testFixturesPassTheLayoutGate` asserting `LayoutGate::check()` is valid for both and that `LockedBlocks::labels()` is empty.
- [ ] **Step 2: Run it:** `./vendor/bin/phpunit -c pro-addon/phpunit.xml --filter CreatePostFixtureTest` Expected: PASS.
- [ ] **Step 3: Write `scripts/spike-divi-post.php`** (header comment as in `scripts/spike-component-edit.php`: dev site only via `dev-guard.php`, run `wp eval-file /scripts/spike-divi-post.php --user=1`). It inserts a `post` draft with `post_content` = the fixture (`wp_slash`) and meta `_et_pb_use_divi_5` and `_et_pb_use_builder` = `on`; reads it back; renders the front end through `wp_remote_get` of the draft preview link with the admin cookie as `spike-post-save-render-check.php` does; checks the three marker words appear exactly once and the dynamic post title module shows the Post's title; repeats with a Theme Builder post template active if the dev site has one (otherwise records "not tested"); checks Divi's own builder URL for the post is built by `et_fb_get_builder_url` and the post is a type Divi lists in `et_builder_post_types`; deletes everything it made.
- [ ] **Step 4: Run it on the dev site** and write the output into `docs/create-post-evidence-5.15.1.md` with the Divi version, what rendered, what did not and the verdict line.
- [ ] **Step 5: STOP. Report the verdict to the owner and wait.** NO-GO ends the plan. GO continues with Task 2. Do not start Task 2 before the owner answers.
- [ ] **Step 6: Commit** `git add scripts/spike-divi-post.php docs/create-post-evidence-5.15.1.md pro-addon/tests/fixtures/create-post-layout*.txt pro-addon/tests/CreatePostFixtureTest.php` message `Pro create_post: spike and layout fixtures`.

---

### Task 2: `BodyMarker`: find the body spot (pure)

**Files:**
- Create: `pro-addon/src/Posts/BodyMarker.php`
- Test: `pro-addon/tests/BodyMarkerTest.php`
- Modify: `pro-addon/src/autoload.php` (add the `require_once`, follow the existing order)

**Interfaces:**
- Consumes: `Divi5Validator\BlockParser`, `Divi5Validator\Block` (`attr()`, `walk()`), `AiEditorDivi5\WP\LockedBlocks::isLockLabel()`.
- Produces:
  - `BodyMarker::find( string $content ): array{ok:bool, marker:?array{kind:'text'|'container', block:string, label:string, path:string, open_start:int, open_end:int, inner_start:int, inner_end:int, close_end:int, locked:bool}, error:?string, candidates:list<array{block:string,label:string,path:string}>}` where the offsets are byte offsets into `$content` of the marked block's opening comment (`open_start`..`open_end`), its inner content (`inner_start`..`inner_end`, equal for a self-closing block) and its closing comment end (`close_end`, equal to `open_end` for a self-closing block).
  - `BodyMarker::LABEL` = `'/^\s*body(?![a-z0-9])/iu'` (a layer name that starts with the word BODY; `Bodyguard` and `Bodycopy` do not match).
  - Error codes (the `error` string, exact): `NO_MARKER`, `MANY_MARKERS`, `MARKER_WRONG_BLOCK`, `MARKER_LOCKED`, `UNREADABLE_LAYOUT`.

- [ ] **Step 1: Write the failing tests** in `BodyMarkerTest` (build layouts from the Task 1 fixtures by string replace of the label): `testFindsATextModuleMarker` (kind `text`, `block` `divi/text`, `path` matches the validator's block path form, offsets slice out exactly the open comment, the inner content and the close comment), `testFindsAContainerMarker` (a `divi/group`, `kind` `container`), `testNoMarkerListsTheCandidates` (error `NO_MARKER`, `candidates` lists every `divi/text`, `divi/group` and `divi/column` with its label and path), `testTwoMarkersAreRefused` (`MANY_MARKERS`), `testBodyguardIsNotAMarker`, `testLowerCaseBodyAndBodyDashTextCount`, `testAMarkerOnAHeadingIsRefused` (`MARKER_WRONG_BLOCK`), `testAMarkerInsideALockedBlockIsRefused` (`MARKER_LOCKED`; the label of any ancestor passing `LockedBlocks::isLockLabel`), `testAMarkerThatIsItselfLockedIsRefused`, `testNonDiviContentIsUnreadable` (`UNREADABLE_LAYOUT`), `testAnUnclosedBlockIsUnreadable`.
- [ ] **Step 2: Run:** `./vendor/bin/phpunit -c pro-addon/phpunit.xml --filter BodyMarkerTest` Expected: FAIL (class not found).
- [ ] **Step 3: Implement `BodyMarker::find`** in `pro-addon/src/Posts/BodyMarker.php`. Parse with `BlockParser` for the tree and labels (`module.meta.adminLabel.desktop.value`); for byte offsets scan the content once for open, self-closing and close block comments using `BlockAttrs::BLOCK` for the open form and a `<!-- /wp:divi/...-->` regex for the close, keeping a stack so the marked block's offsets are the matching comments. The marked block is the single block whose label matches `LABEL`; its ancestors are checked for lock labels from the stack.
- [ ] **Step 4: Run the filter again.** Expected: PASS. Then `make test-pro` Expected: green.
- [ ] **Step 5: Commit** `Pro create_post: BodyMarker finds the BODY spot`.

---

### Task 3: `BodyConverter`: client HTML to the two body forms (pure)

**Files:**
- Create: `pro-addon/src/Posts/BodyConverter.php`
- Test: `pro-addon/tests/BodyConverterTest.php`
- Modify: `pro-addon/src/autoload.php`

**Interfaces:**
- Consumes: `AiEditorDivi5\WP\HtmlToDivi::convert( string $html, array $options, ?array $manifest, ?callable $isSiteImage, ?callable $resolve ): array` (`ok`, `error`, `layout`, `report`), `HtmlSource::parse()`, `HtmlProse::inner()` / `plain()`.
- Produces:
  - `BodyConverter::MAX_BYTES = 200000`.
  - `BodyConverter::forText( string $html ): array{ok:bool, error:?string, html:string, words_kept:bool, notes:list<string>}`: the body as allow-listed prose for a text module.
  - `BodyConverter::forContainer( string $html, ?callable $isSiteImage ): array{ok:bool, error:?string, modules:string, words_kept:bool, images:list<array{src:string,placed:bool,reason:?string}>, notes:list<string>}`: the converter's modules only (every module inside the converted columns, in order, with sections, rows and columns discarded), converted with `styles` `none`.
  - `words_kept` is true only when the plain text of the supplied HTML (scripts and styles removed the way `HtmlSource` removes them) and the plain text of the output are equal after collapsing whitespace.

- [ ] **Step 1: Write the failing tests** `BodyConverterTest`: `testHeadingsParagraphsAndListsKeepEveryWordForText`, `testHeadingsParagraphsAndListsKeepEveryWordForContainer` (modules contain a `divi/heading` per heading, no `divi/section`, `divi/row` or `divi/column` comment), `testScriptAndHandlersAreDroppedAndReported` (`<script>`, `onclick=`, `javascript:` hrefs: not in the output, named in `notes`, and `words_kept` still true because the dropped text is not client words), `testMachineryLookingTextStaysLiteral` (input paragraph `{{aied:image:card-blue-1}} $variable({"type":"x"})$ &amp;`: the output contains no resolved image URL; the text appears escaped, never as a token a later step could resolve; assert the literal characters survive in the saved text for the container form and, for the text form, as entity-escaped text), `testAnImageOutsideTheLibraryIsAPlaceholderAndListed` (`isSiteImage` returns false: `images[0].placed` false, `reason` `not_in_media_library`), `testAnImageInTheLibraryIsKept`, `testEmptyAndWhitespaceBodiesAreRefused`, `testABodyOverTheCapIsRefused` (`MAX_BYTES + 1` bytes), `testWordsKeptIsFalseWhenSomethingWasLost` (feed a converter result stub that drops a word through the injectable internal; if the unit has no seam, test `BodyConverter::sameWords( string $a, string $b ): bool` directly).
- [ ] **Step 2: Run** `--filter BodyConverterTest` Expected: FAIL.
- [ ] **Step 3: Implement** the class. `forContainer` calls `HtmlToDivi::convert( $html, [ 'styles' => 'none' ], $manifest, $isSiteImage )` and reads the modules from the layout string by scanning for the open and self-closing comments of the modules that sit inside `divi/column` blocks (use `BlockParser`); `forText` parses with `HtmlSource::parse` and writes `HtmlProse::inner` of the body. `sameWords` is public static so it is tested alone.
- [ ] **Step 4: Run** the filter, then `make test-pro`. Expected: PASS.
- [ ] **Step 5: Commit** `Pro create_post: BodyConverter`.

---

### Task 4: `BodySplice`: put the body at the spot (pure)

**Files:**
- Create: `pro-addon/src/Posts/BodySplice.php`
- Test: `pro-addon/tests/BodySpliceTest.php`
- Modify: `pro-addon/src/autoload.php`

**Interfaces:**
- Consumes: `BodyMarker::find()` result's `marker`; `BodyConverter::forText()['html']` / `forContainer()['modules']`; `Canon::hash()`.
- Produces: `BodySplice::apply( string $layout, array $marker, string $body ): array{content:string, outside_unchanged:bool, outside_hash:string}`.
  - For a `text` marker: replaces the text module's content value (`content.innerContent.desktop.value`, read the real path from the fixture; JSON-encode with the flags `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE` plus the same `<`, `>`, `&`, `--` `\u` escaping `StudioCompiler` uses for block attributes: reuse that helper from the free plugin if it is public, else the same four replacements) and nothing else in the block.
  - For a `container` marker: replaces the inner content between `inner_start` and `inner_end` with `$body` (a self-closing container is rewritten as open and close comments around `$body`).
  - `outside_unchanged` is true only when the layout with the marked block's inner region cut out equals the result with the same region cut out (byte for byte); `outside_hash` is `Canon::hash()` of that outside string.

- [ ] **Step 1: Write the failing tests** `BodySpliceTest`: `testTextSpliceChangesOnlyTheBodyModule` (compare the result with the layout outside the marker by `outside_unchanged`; the author box and disclaimer strings are in the result exactly once), `testContainerSpliceReplacesTheChildren`, `testASelfClosingContainerBecomesOpenAndClose`, `testTheResultPassesTheLayoutGate` (`LayoutGate::check()` valid for both fixtures with a realistic body), `testHostileBodyTextDoesNotBreakTheBlockJson` (quotes, backslashes, `-->`, `<!--`, U+2028, emoji in the body: the result parses with `BlockParser` and the text round-trips), `testSplicingTwiceGivesTheSameBytes` (deterministic), `testTheMarkerLabelIsKept` (the layer name `BODY client text` is still on the block).
- [ ] **Step 2: Run** `--filter BodySpliceTest` Expected: FAIL.
- [ ] **Step 3: Implement `BodySplice::apply`** working on the string by the marker's offsets, never by re-serialising the whole tree (that is what keeps the outside bytes identical).
- [ ] **Step 4: Run** the filter, then `make test-pro`. Expected: PASS.
- [ ] **Step 5: Commit** `Pro create_post: BodySplice keeps everything outside the body byte for byte`.

---

### Task 5: `LayoutSource` and `PostTarget`: read the library item, own the Post rules

**Files:**
- Create: `pro-addon/src/Posts/LayoutSource.php`, `pro-addon/src/Posts/PostTarget.php`
- Test: `pro-addon/tests/LayoutSourceTest.php`, `pro-addon/tests/PostTargetTest.php`
- Modify: `pro-addon/src/autoload.php`; the shared test shims (`pro-addon/tests/WpSiteShims.php` or the nearest existing shim file) only if `get_post`, `current_user_can` or taxonomy stubs are missing.

**Interfaces:**
- Produces:
  - `LayoutSource::read( int $id ): array{ok:bool, error:?string, post:?object, content:string, hash:string}` with `error` one of `NOT_FOUND` (missing, not an `et_pb_layout`, not published, or not readable by the user: the answers are identical), `NOT_DIVI_5` (content not starting with a Divi 5 block comment, for example `[et_pb_` shortcodes) and `GLOBAL_COMPONENT` (the item is a global Component: `AiEditorDivi5\WP\ComponentReader::isComponent( $id )` is true, guarded by `class_exists`). Capability: Divi's `divi_library` capability (`current_user_can( 'divi_library' )`), plus `edit_posts`.
  - `LayoutSource::listing( int $limit ): list<array{id:int,title:string,divi5:bool,marker:'text'|'container'|'none'|'many',component:bool}>` (published `et_pb_layout` items, newest first, at most `$limit`; it reads content only to classify the marker, never returns content).
  - `PostTarget::TYPE` = `'post'`; `PostTarget::canCreate(): bool` = `current_user_can( 'edit_posts' )`; `PostTarget::slugTaken( string $slug ): ?int` (a post of type `post` with that name in any non-trashed status).

- [ ] **Step 1: Write the failing tests** `LayoutSourceTest`: `testReadsAPublishedDivi5Layout`, `testAMissingItemAndAForbiddenItemAnswerAlike` (both `NOT_FOUND`, same message), `testAPageIsNotALibraryItem`, `testADraftLibraryItemIsRefused`, `testDivi4ShortcodesAreRefused` (`NOT_DIVI_5`), `testAGlobalComponentIsRefused` (`GLOBAL_COMPONENT`, using the Component shims already in `DiviComponentShims.php`), `testListingNeverReturnsContent`, `testListingClassifiesTheMarker`; `PostTargetTest`: `testSlugTakenIgnoresPagesAndTrash`, `testCanCreateNeedsEditPosts`.
- [ ] **Step 2: Run** `--filter 'LayoutSourceTest|PostTargetTest'` Expected: FAIL.
- [ ] **Step 3: Implement both classes.**
- [ ] **Step 4: Run** the filter, then `make test-pro`. Expected: PASS.
- [ ] **Step 5: Commit** `Pro create_post: LayoutSource and PostTarget`.

---

### Task 6: `PostCreatedKind`: creation as an undoable batch item

**Files:**
- Create: `pro-addon/src/Kinds/PostCreatedKind.php`
- Test: `pro-addon/tests/PostCreatedKindTest.php`
- Modify: `pro-addon/src/Batch/Batches.php` (add `new PostCreatedKind()` to `kinds()`), `pro-addon/src/autoload.php`, `pro-addon/tests/BatchUndoTest.php` or the nearest test that counts registered kinds.

**Interfaces:**
- Consumes: `Item::make( string $kind, string $ref, string $label, mixed $before, mixed $afterValue, ?array $undoPoint = null )`, `Canon::hash()`, `PageCreatedKind::trashEnabled()`; model the class on `pro-addon/src/Kinds/PageCreatedKind.php` and its inverse on `PageTrashedKind` (the inverse is a new `PostTrashedKind` only if `PageTrashedKind` cannot be reused: prefer making the inverse item of kind `post_trashed` implemented in the same file by a second small class `PostTrashedKind`, registered beside it).
- Produces: `PostCreatedKind::NAME = 'post_created'`, `PostCreatedKind::itemFor( object $post, array $meta ): array`; undo trashes the draft only while title, content and slug equal the snapshot AND status is `draft` AND type is `post`, otherwise reports changed-since and touches nothing; `allowed()` needs `edit_post` and `delete_post` on the id; with `EMPTY_TRASH_DAYS` 0 the same "no undo point" rule as `PageCreatedKind`.

- [ ] **Step 1: Write the failing tests** mirroring `PageCreatedKind`'s existing tests: `testUndoTrashesAnUntouchedDraft`, `testUndoSkipsAPostEditedSince`, `testUndoSkipsAPublishedPost`, `testUndoNeverTouchesAPage` (a post id that is a page: `current()` is null), `testTheInverseUntrashesAsADraft`, `testWithTrashDisabledThereIsNoUndoPoint`, `testAUserWithoutDeleteCapabilityIsNotAllowed`, and in the registry test `testPostCreatedIsRegistered`.
- [ ] **Step 2: Run** `--filter PostCreatedKindTest` Expected: FAIL.
- [ ] **Step 3: Implement** the kind(s) and register them in `Batches::kinds()`.
- [ ] **Step 4: Run** the filter, then `make test-pro`. Expected: PASS.
- [ ] **Step 5: Commit** `Pro create_post: PostCreatedKind makes a created Post undoable`.

---

### Task 7: `CreatePost` tool: layouts, dry run, create

**Files:**
- Create: `pro-addon/src/Tools/CreatePost.php`
- Test: `pro-addon/tests/CreatePostTest.php`
- Modify: `pro-addon/src/Tools.php` (add after `ManageComponent`), `pro-addon/src/autoload.php`, `pro-addon/src/Rest/ProOpenApi.php` (`MCP_REST_ONLY` gains `'create_post'`), `pro-addon/tests/ReadmeTest.php` (`UNRELEASED_TOOLS = ['create_post']`), the goldens in `pro-addon/tests/golden/` (re-freeze deliberately; add `create-post-tool.json` for the definition as `lab-restyle-tool.json` does), and every other place that lists or counts the Pro tools: find them with `grep -rn "ManageComponent\|manage_component\|'lab_restyle'" pro-addon tests` and update each the way `manage_component` was updated.

**Interfaces:**
- Consumes: Tasks 2-6; `PreviewToken::make( string $argsHash, array $items, int $now, int $userId ): string`, `PreviewToken::open( string $token, string $argsHash, int $now, int $userId ): ?array`, `PreviewToken::spend( string $token ): void`; `Canon::hash()`; `BatchLog` (`open`, `append`, `close`, as `BuildSite` uses them); `LayoutGate::check( string $content ): ValidationResult`; `StyleReferences::attach( array $payload, string $content ): array`; `PageTitle::parse( array $args, string $key )`.
- Produces: `final class CreatePost implements ProTool` with `name()` `'create_post'`, `capability()` `'edit_posts'`, constructor `__construct( BatchLog $log, ?\Closure $clock = null, ?\Closure $isSiteImage = null )`.
  - Arguments (all strict): `action` (`layouts` | `create`, default `create`), for `layouts` an optional integer `limit` 1-50 (default 20); for `create`: `layout_id` int ≥ 1, `title` string, `body` string, `slug` optional string, `dry_run` optional boolean, `token` optional string, `require_images` optional boolean (default false). Unknown keys refused by name.
  - `dry_run` true returns `{ dry_run:true, post:{title,slug}, report, token }`; a real run needs the token from a dry run of the same arguments (`argsHash` = `Canon::hash` of tool name, layout id, layout content hash, title, body hash, slug, `require_images`) and re-checks the layout hash, slug and gate; the token is spent exactly once.
  - `report` = `{ placed:{headings,paragraphs,list_items,images}, unplaced:list<{what,reason}>, words_kept:true, outside_unchanged:true, layout_static_text:{count:int, examples:list<string>}, gate:{valid:true}, advisories }`. `layout_static_text` lists up to 5 `divi/text` and `divi/heading` strings of the layout outside the marker that are not dynamic content (no `$variable(`), so a leftover "Title here" is visible.
  - A real run inserts one `post` draft with `_et_pb_use_divi_5` and `_et_pb_use_builder` `on` (`wp_slash`, as `DraftPage::insert` does; read the post back), records `PostCreatedKind::itemFor` in ONE batch (label `Created post "<title>" (#id)`), and returns `{ created:true, post:{id,title,slug,status:'draft',link,edit_link}, report, batch }`. A failure after the insert deletes the post and closes the batch (as `BuildSite::create` does).
  - Refusals (message text fixed, tested): `words_kept` false, `outside_unchanged` false, a gate violation (list the violations as `html_to_divi` and `build_site` do), `require_images` true with any unplaced image, a taken slug, no capability, any `BodyMarker` / `LayoutSource` / `BodyConverter` error (its code in the message).

- [ ] **Step 1: Write the failing tests** `CreatePostTest` (shims as `BuildSiteTest` uses; a `FakeTool`-style clock closure): `testLayoutsActionListsItemsWithoutContent`, `testDryRunReturnsReportAndTokenAndCreatesNothing`, `testCreateNeedsTheToken`, `testATokenWorksOnceOnly`, `testATokenFromAnotherUserIsRefused`, `testAChangedLayoutSinceTheDryRunIsRefused`, `testAChangedBodyTitleOrSlugNeedsANewDryRun`, `testCreatesOneDraftPostWithTheBuilderFlags` (type `post`, status `draft`, both meta flags `on`, content equals the splice output), `testTheFixedPartsAreByteIdentical` (author box and disclaimer text present, `outside_unchanged` true), `testHostileBodyStaysLiteral` (Review Focus 1, end to end), `testTwoMarkersAreRefusedBeforeAnythingIsCreated` and `testNoMarkerAnswersWithCandidates` (Review Focus 2), `testALockedAncestorIsRefused`, `testDivi4AndComponentLayoutsAreRefused` (3), `testEmptyAndOversizedBodiesAreRefused` (4), `testRequireImagesRefusesAPlaceholder`, `testALeftoverStaticTitleIsListed`, `testTakenSlugIsRefused`, `testUnknownKeysAndWrongTypesAreRefusedByName` (including `dry_run: "yes"`), `testAFailedInsertLeavesNothing`, `testAFailedBatchAppendDeletesThePost`, `testUndoBatchTrashesTheDraft` (through `Batches::undo()` with the real kinds), `testAUserWithoutEditPostsIsRefused`, and the goldens `ProGoldenTest` for `tools/list` and the OpenAPI operations (unchanged operation count).
- [ ] **Step 2: Run** `--filter CreatePostTest` Expected: FAIL.
- [ ] **Step 3: Implement `CreatePost`** following `SwitchDesign` (argument parsing, `argsHash`, token) and `BuildSite::create` (insert, read back, batch append, cleanup). Keep the report builders in the tool file only if it stays under about 400 lines; otherwise move them to `pro-addon/src/Posts/PostReport.php` (pure).
- [ ] **Step 4: Update the registry, `ProOpenApi`, `ReadmeTest` and goldens**, re-freezing only the deliberate changes: the `tools/list` golden gains `create_post`; the OpenAPI operations golden is unchanged.
- [ ] **Step 5: Run** `make test-pro` Expected: green; then `php -d memory_limit=-1 vendor/bin/phpunit` (free suite) Expected: green apart from the owner's untracked `MarketplaceProEditionTest` if present.
- [ ] **Step 6: Commit** `Pro create_post: the tool`.

---

### Task 8: Suggestion mode and REST

**Files:**
- Modify (only if the reading below says so): `pro-addon/src/SuggestionGate.php`, `pro-addon/tests/SuggestionGateTest.php`
- Test: `pro-addon/tests/CreatePostTest.php`, the REST route test that already exercises `/pro/<tool>` (find it with `grep -rln "pro/" pro-addon/tests`)

**Interfaces:**
- Consumes: the existing Suggestion mode rules (a tool that writes only drafts it created, like `build_site`, is exempt; the tools that change existing content are held).
- Produces: `create_post` behaves as `build_site` does while the mode is on, and answers over REST as `POST /wp-json/ai-editor-divi5/v1/pro/create_post` like every other Pro tool.

- [ ] **Step 1: Read `SuggestionGate.php` and its test** to see how `build_site` is treated. If `build_site` is exempt, `create_post` is exempt by the same rule: write `testCreatePostIsExemptFromSuggestionMode` (mode on, a created draft is saved, not held). If the gate lists tools by name, add `create_post` to the exempt list in the same place.
- [ ] **Step 2: Write the REST test** `testCreatePostIsReachableOverRest` in the existing REST test style: unauthorised user 403, licensed editor 200 for `action: layouts`.
- [ ] **Step 3: Run** `--filter 'SuggestionGate|CreatePost|Rest'` Expected: FAIL for the new tests, then implement the smallest change, then PASS.
- [ ] **Step 4: Run** `make test-pro` Expected: green.
- [ ] **Step 5: Commit** `Pro create_post: Suggestion mode and REST`.

---

### Task 9: Live gate (dev site, self-cleaning)

**Files:**
- Create: `scripts/verify-pro-create-post.php`
- Create: `docs/create-post-evidence-5.15.1.md` (append a "Live gate" section)

**Interfaces:**
- Consumes: the real `Tools::all()` registry through `ToolRunner` and the real REST route, as `scripts/verify-pro-build-site.php` and `scripts/verify-pro-lab-restyle.php` do (copy their header, `dev-guard.php`, PASS/FAIL counters and cleanup helpers, including `aied_may_delete`-style "delete only the run's own objects").
- Produces: a summary line `N PASS, S SKIP, F FAIL`; every object is named `aied createpost <runToken> ...` and removed, and the baseline (count of `post` rows, library items, batch rows) is proven restored.

- [ ] **Step 1: Write the script.** It creates a throwaway library item (`et_pb_layout`, published, content = each fixture, with `layout_type`/`scope` terms as `spike-component-edit.php` does) and a throwaway editor user without `divi_library`, then proves, each as a numbered check:
  1. `layouts` lists the item and classifies its marker; 2. dry run creates nothing (post count unchanged) and returns a token; 3. create with the token makes one draft `post` whose stored content equals the expected splice (compare after WordPress's attribute escaping, as `verify-pro-switch-design.php` does); 4. the same through the REST route and the MCP handler give the same content; 5. the front-end render of the draft (preview link, admin cookie) shows every client word once, the author box and disclaimers unchanged, and the post's own title in the dynamic title module, at 1280 px and 400 px via the browser helper `scripts/lib/` already used by `verify-pro-lab-restyle` (no horizontal overflow); 6. a hostile body (script, `{{aied:...}}`, `$variable(`, `&amp;`, `</div>`) renders as literal text and nothing executes; 7. a user without `edit_posts` or `divi_library` is refused and learns nothing about the layout; 8. a reused token and a layout edited between dry run and create are refused; 9. `undo_batch` trashes the draft, and a draft edited since is left alone and reported; 10. the container fixture end to end; 11. the same run with a Theme Builder post template if the spike found one usable, else a SKIP with the reason; 12. with Suggestion mode on, creation still makes the draft.
- [ ] **Step 2: Run it** on the dev site: `docker compose exec -T wpcli php -d memory_limit=1G /usr/local/bin/wp eval-file /scripts/verify-pro-create-post.php --user=1` (free and Pro plugins active; ONE gate at a time). Expected: `0 FAIL`; fix defects the gate finds with a failing unit test first.
- [ ] **Step 3: Run it a second time** to prove the cleanup (baseline restored, no orphan, `--clean-orphans` not needed). Expected: same PASS count, 0 FAIL.
- [ ] **Step 4: Append the result** (counts, Divi and WordPress versions, SKIPs and why) to `docs/create-post-evidence-5.15.1.md`.
- [ ] **Step 5: Commit** `Pro create_post: live gate`.

---

### Task 10: Documentation and wrap-up

**Files:**
- Modify: `CLAUDE.md` (one paragraph "Pro create_post (unreleased, branch `feat/pro-create-post`)" after the "Pro Lab" paragraph: what it does, units, the marker rule, limits, gate numbers, owner decisions left), `pro-addon/README.md` (a short "Not yet released" section for the tool, as the other unreleased Pro tools have), the spec (add an **Outcome** section: what was built, gate numbers, deviations).
- Do NOT edit: `pro-addon/readme.txt`, versions, `Makefile`, the free plugin.

**Interfaces:** none.

- [ ] **Step 1: Run the full proof set** and paste the counts into the Outcome section: `make test-pro`, `php -d memory_limit=-1 vendor/bin/phpunit`, the live gate (Task 9), and `grep -rn "EditTarget::ALLOWED_TYPES" wp-plugin/src/EditTarget.php` showing it still reads `[ 'page', 'project' ]`.
- [ ] **Step 2: Write the three documentation edits.** State the limits plainly: v1 creates only; needs the library layout renamed once; a layout in Divi 4 format, a Component, or no `BODY` layer is refused; images outside the Media Library become placeholders and are listed; no client has used it yet unless the owner says otherwise.
- [ ] **Step 3: Commit** `Pro create_post: documentation`.
- [ ] **Step 4: Report to the owner**: what is built, the gate numbers, the limits, and the decisions left (release and version, the Pro readme and divi5lab.com wording, whether to extend to updating existing Posts, and Dan's real layout export). Do not merge or push.
