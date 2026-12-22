# Bot Guard panel: approved direction for Phase 2 and 3

Read this together with `docs/redesign/BRIEF.md` and `docs/redesign/AUDIT.md`. **Where they disagree, this file wins.** Save it as `docs/redesign/DIRECTION.md` on `redesign/panel-v2`.

## 1. The owner's decision

- **Workflow:** direction B (decision queue) with A's traffic and rules workspace, as recommended in `AUDIT.md` section 9, including its three conditions.
- **Look:** none of the three prototypes. The owner rejected all of them as outdated: hard borders, square corners, flat grey, text-heavy, no icons. Do not reuse their styling.
- **Reference:** the attached `bot-guard-modern.html`. It sets the look, the shell and the page composition. It uses the visual language of TailAdmin (https://demo.tailadmin.com/).

Open the reference in a browser first. Look at every page in light and dark, at 1440, 1366 and 390 px. Its data and actions are simulated; take the look and the behaviour from it, not the code.

## 2. What changes in the brief

- **Section 4 (sameness test) no longer applies.** It banned the left menu, cards and number tiles, and that is what pushed the prototypes to an outdated look. They are allowed again where the reference uses them.
- Still banned: the big filter form above results, explanation text above every page, a *Details* button in every row, list + editor + tester stacked on one page, raw codes in rows, empty score cards.
- The block-map check is replaced by the **look check** in section 6.
- Sections 2, 3, 5 and 7 to 10 stay in force. Targets in section 7 stay.

## 3. Look

| Part | Rule |
|---|---|
| Font | Outfit (variable, self-hosted woff2, OFL licence file next to it), tabular numbers. Vazirmatn for Arabic script. Monospace only for config and code |
| Colour | One accent: `#465fff`. Secondary text `#5b6473`, not lighter (contrast). Neutral greys. Green, amber, red and purple only for state, as soft-tint badges, always with a word |
| Surfaces | Page `#f9fafb`, white cards, 1 px `#e5e7eb` border, 16 px radius. Controls 10 px radius, 40 to 42 px high. Shadows only on controls, menus and drawers |
| Icons | One outline set (Lucide, ISC licence), inline SVG, 20 px. Tinted icon tiles for cases and number cards |
| Rows | 41 px in Traffic, 59 px in Rules, hover state, the whole row opens the drawer |
| Dark theme | Own values, as in the reference; not an inversion |
| Motion | Short transitions on hover, drawer and toast; off with `prefers-reduced-motion` |
| Text | Short everyday words. One line of help at most; the rest behind a tooltip or in the drawer |

The exact values are the CSS variables at the top of the reference file.

## 4. Shell and pages

Menu, ten entries, no scrolling at 1366×768, folds to icons. On a phone: bottom bar with Overview, Cases, Traffic, Rules; the rest behind the menu button. Search in the top bar finds an address, device, page, browser, rule or setting.

| Entry | Holds |
|---|---|
| Overview | Four numbers, traffic chart, open cases, fastest growing groups, share that reached the shop |
| Cases | Queue, one case with evidence and a prepared decision, *Decided* tab with effect and undo |
| Traffic | Requests (live and past in one list), Groups, visitor view, saved filters, export |
| Rules | List, editor in a drawer, tester, starter rules |
| IP lists | Lists, entries, automatic feeds, never-check list |
| Decisions | Temporary decisions |
| Learning | Models, what-if test, your labels |
| Health and jobs | Jobs, crontab, index, GeoIP, updates, change history, settings export |
| Settings | All sections with search, config file |
| Users | Users, own account |

Check this against the 424 inventory items and correct it where an item has no home. Settings, forms, dialogs, empty, loading and error states, sign-in and the demo view follow the same look. Where the reference shows nothing, design it in the same style and show it in the PR.

## 5. Technical decisions

- Remove Metis and Bootstrap completely by the end of Phase 3.
- **Tailwind CSS v4** with the theme of the free, MIT-licensed `TailAdmin/tailadmin-free-tailwind-dashboard-template`. Use only that repository, never code from the Pro demo. Keep its licence file.
- Tailwind runs only in the development environment. Commit the compiled CSS; production needs no Node. Update `scripts/build-panel-assets.sh`.
- No Alpine.js, ApexCharts, flatpickr or other library. The standard Alpine build needs `unsafe-eval`, which the CSP forbids. Keep the panel's own inline SVG charts and small vanilla scripts.
- No outside request, and no Google Fonts import (the template has one; remove it).
- CSS and font together must be smaller than today's `metis.css` + `app.css` + Inter + icon font.
- The reference needs JavaScript; the panel must still do every core action without it: rows and cases are links, decisions are normal POST forms with CSRF.

## 6. Look check

For every converted page, put a screenshot next to the matching page of the reference, or next to its closest page when there is none. A fresh read-only critic answers for each pair:

1. Do they look like one product: spacing, radius, type, colour, badges, icons?
2. Would a designer call it modern in 2026, or is there leftover Bootstrap or prototype styling?
3. Is anything crowded, misaligned, cut off or wordier than needed?

Fix until all pages pass. Phase 2 does not end on "all tests pass" if the look check fails.

## 7. Answers to `AUDIT.md` section 10

1. B with A's workspace, in the look above.
2. The six local fixes go out first, as their own release on `master`.
3. More than 40,000 log lines a day. `CHANGELOG.md` records about 237,000 requests on one production day, so F-01 affects production.
4. Not known. Show the share of valid cookies and suggest CAPTCHA or Block when it is high.
5. Yes: a temporary decision may store a short reason, and postponed or dismissed cases may be remembered in one small panel-owned file. This and the read-only group counts are the only new data.
6. Search by address, time or page. No guard change.
7. Use the general rule (first part of the path); make it one setting in the panel.
8. Operators may open rules and lists read-only.

## 8. First checkpoint in Phase 2

Build the shell, **Overview** and **Traffic** first, with real panel data. Then **stop and show the owner screenshots** at 1440 and 390 px, light and dark, next to the reference. Continue with Cases, Visitor and Rules only after the owner approves the look.

Rules moves from Phase 3 to Phase 2, because it is part of the chosen workspace.
