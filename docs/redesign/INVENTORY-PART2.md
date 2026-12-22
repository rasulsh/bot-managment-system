# Phase 3 part 2: where everything went

Old-to-new list for the pages converted in 2026.12.24 (IDs from [`AUDIT.md`](AUDIT.md), appendix A). Routes, POST fields, config keys
and roles are the same. A script signed in to the old panel and the new one on the same data and compared, page by page, every form
field, every action value and every column heading of `view=details`, Learning, Settings, Config file, Users, My account, Decisions,
Rules and IP lists: nothing is missing. Added: the two settings `panel.product_section` and `panel.category_section`, and the settings
search. The only headings that changed form are the three lockout counters on Users (now a list of name and value).

## Shell, sign-in and shared behaviour

| ID | Item | Now |
|---|---|---|
| NAV-05 | Config file | a button on Settings |
| NAV-07 | Users, My account | *Users* in the side menu; *My account* in the user menu |
| NAV-09 | Never-check list shortcut | IP lists -> *Never-check list* (the Settings section is still there) |
| NAV-14 | Theme | top bar; on sign-in and error pages a button at the top right |
| NAV-22 | Confirmation | one panel dialog that names the item and the effect; without JavaScript the sentence sits before the real button |
| NAV-23, 24, 25, 26, 27 | Double-send lock, unsaved changes, error summary, "?" tips, "About this page" | unchanged, new look |
| NAV-30 | Filter drawer on phones | filters are folded on the page (*Filters* / *More filters*); no separate drawer |
| NAV-35 | Tabs | tab strips; on Settings a section list, and a section picker on small screens |
| NAV-44 | Sign-in form | a centred card; the product summary beside it is gone |
| NAV-45, 46, 47, 50 | Sign-in messages, redirects, IP allowlist, expired form | unchanged |
| NAV-48, 49 | 403 and 404 | new look, with links the role may open |
| NAV-51 | Update recovery page (`recover.php`) | unchanged: it must work when the panel does not, so it uses none of the panel's files |

## Overview, full view (`view=details`) and demo

DSH-06 to DSH-56 are on `view=details` in the order they had: protection switch (pause, resume), summary and alerts with their
buttons, cron card, four cards, the hourly chart with last week, change markers and numbers, biggest bots, networks, status strip,
six number tiles, hidden-by-exclusions line, ready to switch on, funnel, top lists and busiest client, jobs, system status, log
storage, models, GeoIP and feeds, permissions, control group, signal coverage, score, status and reason charts, rules by hits.
DSH-57 to 59 (demo) are one page: mode, summary, cards, chart, the 10 counts, the 5 CAPTCHA counts, rules, lists and jobs.

## Learning

| ID | Item | Now |
|---|---|---|
| LRN-01, 02 | Unusual-behaviour and bot model, live and candidate | *Models*, one card per model, live and candidate side by side (stacked on narrower screens) |
| LRN-03, 04, 05 | Gates, evaluation, seven-day what-if | inside the model's card; the gate table stacks on a phone |
| LRN-06 | Label progress | *Models* and *Your labels* |
| LRN-07, 08, 09 | Train, promote | buttons on the model's card; promote asks in the dialog; off while a gate fails |
| LRN-10 | Stale model warnings | on the model's card |
| LRN-11 to 14 | What-if form, result, changes, effect on labelled visitors | *What-if test* |
| LRN-15, 16 | Apply, run on all days | buttons under the form and result; *Apply* asks in the dialog |
| LRN-17, 18 | Labels table, remove | *Your labels*, newest first; *Remove label* per row, asks in the dialog |

## Settings and config file

| ID | Item | Now |
|---|---|---|
| SET-01 | Section menu | the same 15 sections under four headings, at the side; a picker on small screens; search box and *Changed only* above |
| SET-02 to 16 | All inputs | the same section and field ids (`#set-<section>`, `#f-<key>`), one row each: name and help, control, key, range, source, default when it differs |
| SET-17 | Field parts | same, plus what differs from the default and what the change does before it is saved |
| SET-18, 19, 20 | Save, changed elsewhere, refused values | unchanged; the save bar counts the changes |
| SET-21 | Set in the panel, with Reset | same, at the bottom; Reset asks in the dialog |
| SET-22, 23, 24, 25, 26 | Staff secret, default secret, log projection, CAPTCHA preview, GD notice | in their sections |
| SET-27, 28 | File-only settings, link to the config file | bottom of the page; the header button |
| CFG-01 to 06 | Editor, validate and save, errors, discard, allowed keys, backups | *Config file*: the editor with Save and Discard, errors above it, allowed keys folded, backups beside it |

## Users and account

| ID | Item | Now |
|---|---|---|
| USR-01, 02, 03 | Table, sort, filter | same columns; stacked rows with a *Sort by* line on a phone |
| USR-04 to 08 | Create, role, enable and disable, reset password, delete | the create form; per row the role control and the row menu; delete asks in the dialog |
| USR-09, 10, 11 | Lockouts, clear, read-only file | *Sign-in locks* card; the notice at the top |
| USR-12, 13 | Account facts, change password | *My account* |
