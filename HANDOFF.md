# Useful Media Library: handoff

Version 0.1.0, built 30 Dec 2026 on fandango. Not on live. Repo: github.com/magicmiles/useful-media-library (branch `main` only).

Mockups Miles approved: https://claude.ai/artifact/AuGkJ1atGd99cXQQZ8zDyA

## What it does
- **Thumbnail grid** (the view Miles uses): a badge on each thumbnail (2 places, Old leftovers, No use found), the file name and who sees it underneath, "Has a duplicate". Filters for usage and who sees it. Search also finds files by the title of a page they are on.
- **Attachment panel**: where the file is in use, Replace, the pages that link to those pages, old leftovers, identical copies. Delete warns when a file is in use.
- **List view**: columns Where it's used, Seen by, Status, and the same filters. A file's own edit screen has the panel.
- **Replace everywhere**: pick or upload the new file, see every change, replace, undo. The new file is its own library item; the old one is never touched.
- **Settings > Media**: badges on or off, nightly check on or off, the list of old fields, other addresses of the site.

## How it works
- `inc/class-uml-refs.php` finds and swaps files in text, blocks, shortcodes, serialized data and JSON. Finding and swapping share the same patterns.
- `inc/class-uml-index.php` keeps the index (tables `uml_usage`, `uml_links`, `uml_files`, `uml_log`). A full check builds a new generation, then swaps. Saves update their own rows. MilesPress ads are read again when the library opens, at most once a minute.
- `inc/class-uml-report.php` answers questions, `class-uml-replace.php` replaces and undoes, `class-uml-rest.php` holds the addresses, `class-uml-admin.php` the screens. `assets/uml.js` patches WordPress's own grid (`wp.media.view`).
- Live or leftover: a page with a saved Elementor layout is judged by `tt_el_should_render()` in the theme. If it draws the layout, the page text is the leftover, and the other way round. Content types of plugins that are off are leftovers.
- Who sees it comes from MilesPress (`mpx_protection()`), read only.

## Limits
- Files MilesPress protects are shown but cannot be replaced here (the new file would not be protected).
- Emails already sent are left alone.
- Theme files, categories and profiles are found, but have to be changed by hand.
- "No use found" cannot see links from other websites or old emails.

## Commands
`wp uml check`, `wp uml file <id>`, `wp uml list <live|old|none|dup>`, `wp uml verify` (double-checks "No use found" the slow way), `wp uml replace <old> <new> [--yes] --user=<admin>`, `wp uml undo <log> --user=<admin>`.

## Tested on fandango, 30 Dec 2026
- Full check: 2,215 posts in 4.5 seconds.
- NotationSystem-v3 matches the hand search: 2 places, 15 linking pages, 1 identical copy.
- `wp uml verify`: no missed use among the "No use found" files.
- Replace and undo on a test draft (text, gallery, featured image, video cover, serialized field): right, and undo was byte for byte.
- Dry run of replacing every file in use: 1,687 places, no problems.
- Screens and the whole Replace flow run against WordPress 7.1.4's own scripts in a test copy, not yet in Miles's Safari.
