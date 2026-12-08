# Pro: edit an existing Divi Component (design)

Date: 2026-12-08. Status: approved to build by the owner ("build it in pro yes"); the details below are the builder's calls.

## Why

A user's homepage is six components. The assistant can edit the page around them but cannot restyle them, because Divi draws a component from its own Divi Library item and the plugin only edits pages and Projects. The fix is to let Pro edit that item.

## Goals / non-goals

- Goal: read an existing global component, change its design or words, see where it appears before saving, undo.
- Non-goals: create, convert, detach or delete a component; change which settings are unsynced; local (non-global) library items; Divi 4 shortcode components.
- Anti-goal: a save that silently empties a Slot on some page, breaks per-page settings, or changes many pages without the person seeing the list first.

## Approaches

1. **Edit the library item's content (chosen).** One save, Divi shows it everywhere. Needs rules that protect the hidden ids Divi matches pages by.
2. Rewrite the copy stored in each page. Does not work: Divi draws the component's own blocks, not the page's copy.
3. Detach the component on the page and restyle the copy. Loses the shared link, which is the reason people use components.

## How Divi 5.20.1 matches a page to its component (read from the theme's code)

- The component's blocks are drawn; the page's stored copy is only used for per-page values and Slot contents.
- `slotId` matches a page's Slot content to the component's Slot.
- `syncNodeId` matches a page's per-page ("unsynced", `localAttrsMap`) values to a component block. The root block has none.
- `localChildren: true` on the root means each page draws its own inner blocks, so inner edits to the component do not show.

## The tool

`manage_component` (MCP and REST only; the ChatGPT operation budget is used up).

- `action: get` + `component_id`: content, kind, Slots, per-page settings, and where it appears (pages and Projects, Theme Builder layouts, other components, other).
- `action: update` (`content`) or `action: edit` (`find`, `replace`, `expect_count`): `dry_run: true` returns the diff, the verdict, the places affected and a `preview_token`; the real run requires that token (single use, 30 minutes, refused if the component changed since).

Rules a save must pass:

- Same root block (type and count); root `blockName`, `localAttrsMap` unchanged.
- `localChildren` stays on exactly the same blocks, at any depth.
- No Slot removed or its id changed; no duplicate Slot or sync ids.
- A block with per-page settings keeps its `syncNodeId` and `localAttrsMap`.
- A sync id the assistant dropped is put back; a new block gets one (deterministic, so the preview equals the save).
- No reference cycle between components.
- The normal gate (validator, no custom code, locked layers). Row, column and module components are checked inside a temporary section/row/column; the validator is not changed.

Permissions: `edit_others_pages`, `edit_post` on the item, and Divi's own `divi_library`, `save_library` and `edit_global_library`.
Suggestion mode on: refused (the owner's approval screen only holds pages).
Undo: one batch, item kind `component_content`, through the free history. Divi's caches are cleared after a save and an undo.

## Proof

Unit tests for the rules, the tool and the undo kind; a live gate `make verify-pro-components` on Divi 5.20.1 that restyles real components and measures the pages in a browser.

## Outcome (2026-12-08)

Built as designed on branch `feat/pro-components`; live gate on Divi 5.20.1 (see below). An independent review found one serious gap, fixed before release: `localChildren` was guarded on the root only, so dropping a nested flag would have changed what every page shows. Also fixed from the review: an untouched block stored without a sync id is no longer given one (a locked layer would have refused every save), an empty sync id is filled in place, a reach over 500 places says `truncated`, and a person without Divi's Library permissions gets the same answer for every id.

Accepted, not changed: pages the person may not read still count in the reach; two simultaneous saves with one token can both pass (they write the same content); undo does not re-check locks, as for every Pro undo.

Not proven live: per-page ("unsynced") settings and `localChildren` blocks (no real builder export of either; the tool refuses to change them).
