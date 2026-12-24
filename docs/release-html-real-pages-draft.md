# Release draft: HTML pages built by an assistant become native Divi 5 (branch `feat/html-real-pages`)

Status: built and tested on the branch, NOT released. No version bump, no zip rebuild, no SVN upload, nothing pushed.
Nothing below is applied to `wp-plugin/readme.txt` except the "Divi MCP" wording (see the last section).

## Why now

Elegant Themes released Divi MCP on 2026-12-23, free for every Divi user (about 179 tools). Building and editing pages through an
assistant is now something Divi does itself. What people in the Divi groups asked the same day:

- "I built a site with Claude on my computer. Can I turn it into a Divi site?"
- "Does it use native Divi 5 settings, presets and variables, with no extra CSS?"
- "It has to be free."

Divi MCP's own page capture and layout generation need a Divi AI subscription, and its tool list includes tools that write custom CSS.
This plugin's `html_to_divi` is free, uses no AI and no network, never writes custom CSS, and proves that no word or link was
lost. Its weak point was the look: on a typical assistant-built page it carried no colours at all. That is what this work fixes.

## What changed for a user

Before, on a landing page written by Claude (colours as `--variables` on `:root`, rules like `.hero h1`, one phone media
query): all words and links kept, 0 colours, 0 backgrounds, headline sizes lost.

After, same page: section backgrounds, text and heading colours, headline sizes and weights, button fill, label and corner
radius, card padding and radius, row widths and alignment arrive as native Divi 5 settings. No Code module, no custom CSS.
Every colour is still written only together with the background it is printed on, and anything not carried is counted in the
report.

## Proposed changelog lines (owner edits and decides the version)

* New: `html_to_divi` now carries the look of pages written by an AI assistant. Colours and sizes kept as CSS custom
  properties on `:root`, rules such as `.hero h1` or `.card > p`, and media queries (read for a 1280 px desktop screen) become
  native Divi 5 colours, backgrounds, sizes, spacing and corner radius. Still no custom CSS and no AI: a value is carried
  only when it equals what a browser shows.
* Fixed: a CSS rule whose selector list contains a selector browsers refuse is no longer applied (browsers drop the whole rule).
* Fixed: a table inside a `<center>` no longer takes its alignment.
* Fixed: two more cases of unclosed or crossed tags (a heading closed by a later heading's end tag; a paragraph closed through an
  open `<span>`) are now reported and turn styles off for that page instead of styling the wrong elements.
* Changed: the wording "Divi's upcoming MCP" is now "Divi MCP" (it is released). The plugin has still not been tested against it.

## What must NOT be claimed

- Not "pixel perfect" and not "the whole design": gradients, shadows, borders, line height, letter spacing, hover colours,
  images and phone or tablet values are not carried. A hero with a gradient background keeps neither the gradient nor its
  text colour (the report lists both).
- Not "works with Divi MCP": untested. "Designed to work alongside Divi MCP" stays.
- Not "tested on the real Divi" for this work until `make verify-html-to-divi` has been run (Docker was not running).
- "Equals what a browser shows" means Chromium 149 at 1280 px with a light colour scheme, for the CSS inside the HTML that
  was supplied. External stylesheets are not read.

## Before a release (owner-gated)

1. Start Docker and run `make verify-html-to-divi` (add `14-styled-ai-page` to the styled fixtures the live script renders).
2. Run Plugin Check on the dev copy and on the extracted zip.
3. Decide the version, bump the header, the constant and the readme, rebuild the zip, then SVN (password asked each time).
4. Put a Divi build that contains Divi MCP into `divi/` and run `make divi-currency ZIP=...`; read Divi's ability names into
   `DiviMcpDetector`; run `make verify-companion` against it. Only then may any sentence drop "not yet tested".

## Promotion angle (divi5lab.com, replies in the groups; not in the free plugin's UI)

"Built a site with Claude as plain HTML? Paste it in. You get a draft Divi 5 page made of real Divi modules and settings, no
Code module, no custom CSS, no AI credits, with a report that proves no word or link was dropped." Then name the limits above.
Pair with Divi MCP instead of against it: Divi MCP edits; this plugin checks every layout by fixed rules, keeps an undo point
for changes other tools make, and brings outside HTML in.
