# Panel design system

How the panel looks and behaves since the redesign (2026.12.22): the direction is [`redesign/DIRECTION.md`](redesign/DIRECTION.md), the plan
[`redesign/IMPLEMENTATION.md`](redesign/IMPLEMENTATION.md). The shell, Overview, Traffic, Cases, Visitor and Rules are built this way. Pages not converted yet keep
the previous rules, in the appendix at the end, and are converted one by one.

## Stylesheet and assets

One stylesheet, `panel/assets/panel.css`: Tailwind CSS v4 (utilities only as used) with the colour and shadow scale of the free, MIT
TailAdmin template (`tailadmin-LICENSE.txt`), then the panel's own classes from `panel/assets/panel.src.css` (prefix `g-`). Built in
development and committed; the server never needs Node:

```bash
bash scripts/build-panel-assets.sh --ui      # panel.css, the Outfit fonts, panel/icons.php and their licences
bash scripts/build-panel-assets.sh --check   # build everything into a temp folder and compare with what is committed
```

No JavaScript library, no outside request. A converted page has `<body class="g-new">` and loads only `panel.css`.

## Tokens

Variables `--ui-*`, one set for light and one for dark (`data-bs-theme` on `<html>`, set before first paint). Views never write a hex colour.

| | Light | Use |
|---|---|---|
| `bg`, `card`, `soft`, `press`, `hover` | page #f9fafb, cards white | surfaces |
| `line`, `line2`, `ghost` | #e5e7eb | borders, row lines, the dashed comparison line |
| `t1`, `t2`, `t3` | #1d2939 … #5b6473 | text; `t3` is the lightest text allowed |
| `brand`, `brand-s`, `brand-t` | #465fff | the one accent: actions, links, the selected entry |
| `ok`, `warn`, `bad`, `pur` with `-s` | green, amber, red, purple | **state only**, as a soft tint badge, always with a word |

**Type:** Outfit (variable, self-hosted, OFL), Vazirmatn for Arabic script, tabular numbers; monospace only for config and code. Page title
17–22 px semibold, body 14 px, help and meta 12.5–13.5 px, big numbers 25 px.

**Shape:** cards 16 px radius and 1 px border, no shadow; controls 10 px radius, 40 px high (34 px small); shadows only on controls, menus
and drawers. Transitions under 0.2 s, none with `prefers-reduced-motion`.

**Icons:** Lucide (ISC), inline SVG, 20 px, from `gp_icon($name)`; add a name in `scripts/panel-assets/build-ui.py` and rebuild. A control
that shows only an icon has an `aria-label`.

## Density

| | |
|---|---|
| Traffic rows | 41 px (16 rows at 1440×900, 12 at 1366×768); phone: two lines per request |
| Rules rows | 59 px |
| Card padding | 22 px, 16 px on a phone |

## Components

| Component | Classes | Rules |
|---|---|---|
| Card | `.g-card`, `.g-ch` head, `.g-pad` | one job per card |
| Segmented control | `.g-seg` with `a` or `button`, `aria-current` / `aria-pressed` | two to four short words |
| Button | `.g-btn`, `.g-p` primary, `.g-s` small, `.g-danger` | one primary per screen |
| Badge | `.g-bd` + `.g-ok` `.g-warn` `.g-bad` `.g-pur` `.g-blu` | a word, never colour alone |
| Table | `.g-t` in `.g-tw`; `tr[data-row]` opens | the row has one real link (`a.g-rb`); below 1400 px `.g-hm` (network) hides, below 1180 px `.g-hn` (browser), `.g-dt` on a phone; long values `.g-el` with `title` |
| Drawer | `.g-dw` (440 px, full width on a phone) | focus moves in and back, Esc closes, Tab stays inside; without JavaScript the same content is a page |
| Note | `.g-note` (`.g-warn` `.g-bad` `.g-ok`) | one line; says what to do |
| Empty state | `.g-emp` with an icon and one sentence | never an empty table |

The result of a request is one of four words everywhere (`gp_result()`): **Let in**, **Checked**, **Stopped**, **Good bot**. Codes and scores
appear in the request panel, never in a row.

## Words

Short everyday words from `panel/lang.php`. At most one line of help on a screen. No explanation above a page.

## Small screens

- From 1024 px the menu is beside the content and folds to icons (`localStorage` `gp_sidebar`); below, it slides in from the menu button.
- Up to 700 px: a bottom bar (Overview, Cases, Traffic, Rules), number cards two by two, cases before the chart, tables as two-line rows.
- No horizontal page scroll at any width.

## Behaviour that does not change

Every core action works without JavaScript: rows and cases are links, decisions are POST forms with the CSRF token. Every value from a
request is printed with `gp_e()`, also in anything a script renders (the panel's scripts insert only server-rendered markup or use
`textContent`). The skip link, one `h1` per page, labelled landmarks and controls, visible focus and 24 px minimum targets apply.

---

# Appendix: pages not converted yet

Deleted when the last page is converted. Since the redesign these pages sit inside the new shell; where this appendix describes the Metis
header, sidebar, breadcrumb or the Request log, the new shell and Traffic above replace it.

Since 2026.12.17 the panel is drawn with the **Metis** admin template (Bootstrap 5.3, MIT, Colorlib; version 3.6.0) — its
design only: the SCSS, the layout and the components, no demo page, data or image (section 0). Two stylesheets are served,
both committed and both versioned by `gp_asset_url()`:

| File | What it is | Built from |
|---|---|---|
| `panel/assets/metis/metis.css` | Bootstrap 5.3.8 and the Metis layout and components, compiled and minified | the Metis SCSS (tag `v3.6.0`) with the panel's few variable changes |
| `panel/assets/app.css` | the panel's own tokens and components (`gp-*`), minified | `panel/assets/app.src.css` (plain CSS) |

Build them again after a change (Node and Sass are needed only where you build; the panel never needs Node at run time):

```bash
bash scripts/build-panel-assets.sh          # everything: metis.css, the icon subset, Inter, the licences and app.css
bash scripts/build-panel-assets.sh --app    # only app.css, after a change to app.src.css
bash scripts/build-panel-assets.sh --check  # build into a temp folder and compare with what is committed
```

The script clones Metis at `v3.6.0` (or uses `METIS_DIR`), checks the commit and `package.json` version, and scans the
views for the Bootstrap Icons they use: a new `bi-*` icon in a view needs a rebuild, or it shows as an empty box.

## 0. Metis and Bootstrap: how a view is marked up

The views are written in the Metis markup (since the 2026.12.17 redo): the Metis shell, card headers and bodies, tables in a
card, filter cards, form grids, the Metis stat cards, alerts, badges, pagination and the Metis sign-in and error pages. A panel
class (`gp-*`) stays only where a script, a test or `app.css` hooks on it, and then the Bootstrap / Metis class of the
component is added next to it:

| Panel class | Bootstrap / Metis class | Notes |
|---|---|---|
| `gp-btn` + `gp-btn-primary` / `-ghost` / `-danger` / `-danger-ghost` / `-allow` | `btn` + `btn-primary` / `btn-outline-secondary` / `btn-danger` / `btn-outline-danger` / `btn-success` | `gp-btn-quiet` and `gp-btn-info` are drawn by `app.css` on `btn`; `gp-btn-sm` + `btn-sm`, `gp-btn-block` + `w-100` |
| `gp-input`, `gp-textarea` | `form-control` (`form-select` on a `<select>`) | |
| `gp-label`, `gp-help`, `gp-error` | `form-label`, `form-text`, `invalid-feedback d-block` | from `gp_field()` |
| `gp-card`, `gp-card-title` | `card card-body`, `card-title` | one card with its body padding |
| `gp-table`, `gp-table-wrap` | `table table-hover align-middle`, `table-responsive` | the Metis table: in a card, uppercase muted header row, hover, numbers at the end (`gp-num`); a wide table scrolls sideways inside its card on a phone (no stacked cards) |
| `gp-badge` | `badge` | the colour stays the panel's (`gp-badge-on` …) |
| `gp-flash gp-flash-<kind>` | `alert alert-success` / `-warning` / `-danger` / `-info` | from `gp_alert()`, `gp_msg()`, `gp_alert_class()` |
| `gp-note`, `gp-note-strong` | `alert alert-secondary`, `alert alert-warning` | |
| `gp-tablist`, `gp-tab` | `nav nav-tabs` (`nav-pills` for side tabs), `nav-link` | the selected tab also gets `active` |
| `gp-crumbs` | `breadcrumb`, `breadcrumb-item` | from `gp_breadcrumbs()` |

The layout (`views/layout.php`) is the Metis shell (`src-modern/index.html`):

- a fixed header `header.gp-topbar.admin-header`: the brand, the menu button `[data-gp-sidebar-toggle]`, the breadcrumb
  `ol.breadcrumb[data-header-crumb]` (the menu group, then the page; a sub-page's trail from `gp_page_header()` goes here,
  with links to its parents and the current page `aria-current="page"`), the Light / Dark / Auto menu and the user menu
  (name, role, My account, Sign out: a POST form with the CSRF token). Both menus are `<details class="dropdown"
  data-gp-dropdown>`, so they open without the script;
- the sidebar `aside.gp-sidenav.admin-sidebar#gp-sidebar > .sidebar-content > nav.sidebar-nav`: the seven groups in their
  order, each with its section label (`.gp-nav-heading`) and a Bootstrap Icon per item, the current one `.active` with
  `aria-current="page"`. From 992px it is beside the content and the menu button folds it to its icons (Metis
  `.sidebar-collapsed`, remembered in `localStorage` `gp_sidebar`); below 992px it is off-canvas, opened by the same
  button (a modal while open; Escape, the backdrop or a followed link closes it);
- `main.gp-main.admin-main#main > .container-fluid.gp-content`, then the footer. There is no bottom bar and no "More" sheet
  any more (removed in the redo).

On a phone (below 576px) the header has no room for the breadcrumb: `gp_page_header()` then draws the same trail above the
title (`nav.gp-crumbs.gp-crumbs-phone`, hidden from 576px), so exactly one trail shows at every width.

Menu icons are Bootstrap Icons (`<i class="bi bi-…">`), shipped as a subset with only the icons the views use.

**Page header:** title, one-line subtitle and the page's actions on the right (`header.gp-phead[data-page-header]`). A long
explanation is not at the top of the page: a subtitle over 120 characters keeps its first sentence and the rest opens
first in the collapsed **About this page** block (`details.gp-about[data-about]`, same text), together with the `about` /
`about_html` text a view passes, so the content starts above the fold.

**Filter card** (`gp_fbar_html()`): a Metis card, the header with the funnel icon, "Filters" and the number of active
filters, the body a compact grid of fields (`.gp-filters`), Apply and Clear under it, the active filters as chips in the card
footer. On a phone the body is a sheet opened by the Filters button.

**Error pages:** "Page not found" (404) and "not allowed" (403) are the Metis error page (`views/error_page.php`: the code,
the title, one sentence, a primary Dashboard button and links to a few pages the role may open), without the sidebar. The
sign-in page is the Metis split sign-in page (`.auth-layout`).

**Theme:** Light / Dark / Auto in the top bar (`views/theme_switch.php`). The choice is stored as before, in
`localStorage` `gp_theme` (`light` or `dark`; no entry is Auto). A script in the `<head>` sets `data-bs-theme` on `<html>`
before the first paint (Bootstrap's dark mode, which Metis styles), and in Auto it follows `prefers-color-scheme`, also when
the system setting changes. The panel's tokens use the same attribute.

**No Bootstrap JavaScript** is shipped: the few behaviours (sidebar, tabs, disclosures, tooltips) are the panel's own small
scripts in the layout, under the unchanged Content-Security-Policy. No Alpine.js.

**Vendor folder:** `panel/assets/metis/` holds `metis.css`, `inter-latin.woff2`, `bootstrap-icons.woff2` and their licences
(`LICENSE` of Metis, `bootstrap-LICENSE.txt`, `bootstrap-icons-LICENSE.txt`, `inter-OFL.txt`). The web server serves only its
`.css` and `.woff2` files (`panel/.htaccess`, `panel/assets/.htaccess`).

## 1. Tokens

All colours are CSS variables holding `R G B` (used as `rgb(var(--gp-line))` or `rgb(var(--gp-line) / .5)`), so a
component is written once for the light and the dark theme. The values are the Metis palette (zinc greys, blue primary),
moved where needed to reach WCAG AA, and Bootstrap's own variables (`--bs-*`) follow the same theme: both are keyed on
`data-bs-theme` on `<html>` (section 0). Never write a hex colour in a view.

| Group | Variables (`--gp-…`) | Use |
|---|---|---|
| Surfaces | `page`, `surface`, `sunken`, `line`, `field` | Page background, cards, insets and code, hairlines, form-field borders (3:1 against the surface). |
| Text | `ink`, `muted`, `subtle` | Body text, secondary text, grey meta text. All at 4.5:1 or better on `surface` and `sunken`. |
| Action | `accent`, `accent-tint`, `brand`, `brand-hover`, `on-brand`, `danger`, `danger-hover`, `on-danger`, `allow`, `allow-hover`, `on-allow`, `info`, `on-info` | Links and focus (`accent`), the selected menu item (`accent-tint`), primary buttons (`brand`), destructive buttons and Block (`danger`), the Allow buttons of temporary decisions (`allow`, green; since 2026.12.13). |
| Status | `ok-*`, `warn-*`, `bad-*`, `info-*` with `-bg`, `-fg`, `-line` | Badges, alerts, notes. Always the three together. |
| Charts | `chart-ok`, `chart-info`, `chart-warn`, `chart-bad`, `chart-accent`, `chart-neutral`, `chart-people`, `chart-bot-pass`, `chart-bot-stop`, `chart-compare` | Series colours only. |
| Gridlines | `grid` | Cell borders of the column tables (Live traffic, Request log; 2026.11.57): light, visible on `surface` in both themes; decorative (the columns are also told apart by the header and the layout). |
| Radius | `radius-control` 6px, `radius-card` 8px (the Metis radii) | Buttons and fields; cards, dialogs and the save bar. |
| Spacing | `space-1` 4px … `space-7` 32px (4, 8, 12, 16, 20, 24, 32) | Gaps and padding in hand-written rules. In markup a component class comes first; Bootstrap's spacing utilities (`gap-2` = 8px …) are there when a view needs one. |
| Shadow | the Metis card shadow (cards, save bar), `--box-shadow-lg` (dialogs, the header menus, the off-canvas sidebar, tooltips) | Nothing else casts a shadow. |

### Type scale

| Role | Class | Size / weight |
|---|---|---|
| Page title (one `h1` per page) | `.gp-page-title` | 18px bold |
| Card and panel titles (`h2`) | `.gp-card-title`, `.gp-tabpanel-title` | 14px bold |
| Body, tables, buttons | default, `.gp-table`, `.gp-btn` | 14px |
| Labels | `.gp-label` | 12px bold |
| Help, meta, badges | `.gp-help`, `.gp-page-meta`, `.gp-badge` | 11–12px, `subtle` |
| Code, keys, file names | `.gp-mono`, `.gp-tech`, `code` | monospace, `subtle` |

The font is **Inter** (as the template; Latin), with **Vazirmatn** for Arabic script: both are self-hosted woff2 files
declared in `views/layout.php`, Vazirmatn with a `unicode-range` that covers only Arabic script, and both stacks start
with it (`"Vazirmatn", "Inter", …`; monospace `"Vazirmatn", ui-monospace, …`), so a Persian path, product name or
User-Agent is drawn in Vazirmatn and every Latin character still in Inter. Nothing is fetched from another host.

## 2. Page structure

Every page is: the shell (header, sidebar), then `main#main`, then the view. A view starts with
**one** page header.

```php
<?= gp_page_header(gp_t('set_title'), array(
	'crumbs'       => array(array(gp_t('nav_settings'), 'index.php?r=settings'), array(gp_t('nav_config_file'), '')), // optional
	'sub'          => gp_t('set_no_ui'),              // one plain sentence: what this page is for
	'meta_html'    => '<code class="gp-tech">guard/config.php</code>', // optional, grey: files, paths, docs links
	'actions_html' => gp_button(gp_t('...'), 'secondary', array('href' => '...')), // optional, on the right
)) ?>
```

- `gp_page_header()` ends with the marker `<!--gp-after-header-->`. The layout puts the role banner (Demo, Monitoring
  operator) there, after the title and its sentence, not above the `h1` (ui-audit UX-14). A view without the helper
  still gets the banner after its first `h1` block.
- `gp_breadcrumbs()` is for sub-pages only (two items or more). The last item is the current page (`aria-current`, not a
  link).
- The technical part (a file, a config key) goes in the grey meta line or in a `.gp-tech` span next to the plain name,
  never in the title.

### Shell

- The first focusable element is the **Skip to content** link (`.gp-skip`, off screen until focused), which moves focus
  to `<main id="main" tabindex="-1">` (RA-7).
- The menu has seven fixed groups (decision D6): Overview, Traffic, Protection, Learning, Settings, System, People. Each
  item has its own icon. The current page is `aria-current="page"`; on Settings the highlight follows the tab (the
  Never-check list lights up on `#set-paths`, NAV-1).
- A page that does not exist answers HTTP 404 with the `notfound` view, the Metis error page (NAV-11). A page the role may
  not open stays 403 (`forbidden`, the same error page).
- A hash that names an element inside a hidden tab opens that tab and scrolls the element into view (NAV-2).

## 3. Buttons

One scheme on every page, from `gp_button($label, $kind, $opt)`:

| Kind | Class | When |
|---|---|---|
| `primary` | `.gp-btn-primary` (`btn-primary`) | The page's main forward action. **At most one per view** (one per dialog). |
| `secondary` | `.gp-btn-ghost` (`btn-outline-secondary`) | Everything else: Filter, Test, Cancel, Export. |
| `danger` | `.gp-btn-danger` (`btn-danger`) | Only destructive or protection-lowering actions (Delete, Pause all protection, Empty the list). |
| `quiet` | `.gp-btn-quiet` (`btn`) | Low-emphasis actions inside rows and fields (Reset, Show). |

`$opt`: `href` (renders a link that looks like a button), `type` (`submit` by default, or `button`), `name`, `value`,
`form`, `size` (`sm`), `attrs` (extra attributes, escaped). Labels are verbs ("Save changes", "Remove", not "OK").
A destructive action is confirmed in a dialog that names what goes away.

Since 2026.11.55 (P5) every page follows it (ui-audit UX-3, UX-4):
- the primary is the page's forward step: Save, Create user, Search (Look up a visitor, only
  before a visitor is chosen); "Compile now" only while changes are pending; "New rule" only while the editor is closed;
- Filter, Apply, Test and the testers are secondary; so are "New block list" / "New allow list";
- danger is Delete (Rules, IP lists, feeds, GeoIP files, users), Remove (Temporary decisions) and Pause all protection;
- **temporary decisions (since 2026.12.13)** take the colours of the dashboard legend instead, wherever they are offered (the
  Temporary decisions form, the decision form and the quick buttons on Look up a visitor, the quick buttons of the Request log
  and Live traffic): **Block** red (`.gp-btn-danger`, "stopped"), **Allow** green (`.gp-btn-allow`, "allowed"), **Browser
  check** and **CAPTCHA** neutral (`.gp-btn-ghost`), *Custom...* neutral; one helper, `gp_override_btn_class($kind)`. The
  word is always printed. Green and red each reach 4.5:1 for their white text and 3:1 for the fill against a card, in both
  themes (panel-selftest checks the tokens, the Chromium layout test the rendered buttons). These buttons, and the controls of
  a decision's row, keep their label on one line (`white-space: nowrap`): on a narrow screen a whole control moves to the
  next line;
- the one exception: Bot-detection models keeps a Train button per model card (two separate tasks on one page);
- a row button names its object for a screen reader ("Delete: Hosting ranges", "Switch off: Scripted clients").

**Row actions that do not fit** go behind one closed `<details>`: *Manage* on Users (`.gp-row-manage`, the summary named
"Manage: <user>"), *User-Agent actions* on Look up a visitor (`.gp-ua-menu`). Notes that would push a form down go in a
`.gp-disclosure` under it. Nothing focusable goes inside a `<summary>` (axe `nested-interactive`): a help text there is a
line inside the panel instead of a "?" button.

Buttons and fields are the Metis 37px (36px for `sm`) on a desktop; below 1024px every button, field, tab and menu entry is
at least 40px high, so they meet the tap-target rule below.

## 4. Fields

```php
<?php $id = gp_fid(); ?>
<?= gp_field($id, gp_t('acct_new_pass'), '<input class="gp-input" type="password" id="' . gp_e($id) . '" name="new">', array(
	'tip'   => 'some_key',               // the "?" help button (lang key tip_some_key), NEXT to the label
	'help'  => gp_t('...'),              // one grey line under the control
	'error' => $errors['new'] ?? '',     // under the field, role=alert, red
)) ?>
```

Rules:

- Every control in `main` has an accessible name: a real `<label for>` (preferred), or `aria-label` when there is no
  visible label (a compact row). The layout test checks every page (RA-5).
- The help button is **outside** the `<label>`: a `<label>` names its first labelable descendant, so a button inside it
  took the label for itself.
- `gp_fid()` gives a unique id (`fld-1`, `fld-2` …) for fields drawn in a loop.
- Errors go under the field (`.gp-error`, `role=alert`) and the field gets `.gp-field-invalid`. A refused save shows
  ONE summary at the top (`.gp-flash-error`, `role=alert`, `tabindex="-1"`, `data-error-summary`): one sentence and a
  `.gp-err-list` of links to the fields (`#f-<key>`). The layout script moves the focus to it. There is no second
  banner for the same error, and on a tabbed page the tab shows the error count.
- A refused save keeps the input (render the page, or redirect with the typed value in the query for a short field
  such as an identity); never send a password back.

### Form behaviour (2026.11.51)

One inline script in `views/layout.php` handles every `main form[method=post]`; nothing per page.

| Mark | Effect |
|---|---|
| (any POST form) | Locked while it is sent: the pressed button gets `disabled` and `.gp-btn-busy` ("…"), the form `aria-busy="true"`, and a second submit is cancelled. The lock waits until the other submit handlers ran, so a form a `data-confirm` dialog stopped stays usable; *Back* from the cache unlocks it. |
| `data-no-lock` | Opt out of the lock (none today). |
| `data-gp-form` | An editor: leaving the page with a changed named field (not hidden, password or file) asks first. Submitting never asks. Use it on Settings, the rule, list and feed editors, the Config file editor and *Create user*. |
| `data-error-summary` | The summary above; it takes the focus on load unless the address has a `#hash`. |

After a POST, redirect (post-redirect-get) unless the save was refused and the page must show the input again; a
reload never sends a form twice.

### Read-only roles

A role without POST on a page (`gp_acl_allows($role, $route, 'POST')`) sees no *New …* buttons, *View* instead of
*Edit*, and in the editor one line instead of the Save row:
`<p class="gp-readonly-note" data-readonly-note>` "Read only: your role can see this but not change it." with a
*Close* link.
- A field whose value comes from somewhere else says so: on Settings, a grey "From the config file" badge, or "Set in
  the panel" with a **Reset** button (`gp_button(…, 'quiet', array('size' => 'sm', 'form' => 'set-reset-form', …))`)
  next to it.
- A control that cannot be used right now is `disabled` with `aria-describedby` pointing at the note that says why
  (for example the enforce switches while the secret is still `CHANGE_ME`).

## 5. Status: badges, alerts, toasts

| Pattern | Markup | When |
|---|---|---|
| Badge | `.gp-badge` + `-on` / `-off` / `-warn` / `-bad` / `-info`, with Bootstrap's `badge` | A short state next to a name. Always with a word, never colour alone. |
| Alert | `gp_alert($kind, $text)`: `ok`, `warn`, `error`, `info` | The result of an action, at the top of the page or card. `error` is `role=alert`, the others `role=status`. |
| Note | `.gp-note` (`alert alert-secondary`), `.gp-note-strong` (`alert alert-warning`) | A standing explanation (why a control is off, what a page cannot do). |
| Toast | the flash message after a redirect (`.gp-flash`) | Saved / removed confirmations. It stays until the page changes; it never carries the only copy of an error. |

## 6. Empty, loading and error states

- **Empty:** `gp_empty_state($title, $text, $action_html)`: what is missing, why it matters, the next step (one
  button). Never an empty table with headers only.
- **Loading:** a server-rendered page has no spinner. A panel loaded on demand (P2 / P4) shows a one-line "Loading …"
  with `aria-busy="true"` on its container, and a retry link if the request fails.
- **Error:** what went wrong in plain words, what still works, and what to do. Technical detail (a path, an error code)
  in the grey meta style after it.

## 7. Tables, dialogs, filters, tabs

- **Tables** sit in `.gp-table-wrap` / `.table-responsive` (scrolls sideways inside its own box on a phone; the page never does). Since
  the Metis redo (2026.12.17) no table becomes cards or stacked lines on a narrow screen: the Request log keeps its columns at 58rem and
  Live traffic at 60rem and their cards scroll sideways below that (RA-1 / RA-2: no column falls to 0 px). No column narrower than 30px.
- **The table helper** (2026.11.54, `panel/ui.php` and `app.src.css`):
  - **Numbers** (counts, scores, sizes) are right-aligned with tabular digits: `class="gp-num"` on the `th` and the `td` (TB-6).
  - **Times** name their zone in the column header: `gp_th_time('<label key>', $utc)` prints "Last sign-in (UTC)" or the server zone's
    abbreviation (`gp_tz_label()`); one zone per column, never mixed (TB-11).
  - **Long values** (a user agent, a path, an audit value) go through `gp_trunc($text, $max)`: cut with "…", the full value in `title`
    (hover) and `aria-label`, and a tap or Enter shows the whole value in place (TB-8, TB-9). `gp_cut()` only cuts (no markup).
  - **Long tables** (`.gp-table-long`) keep their header row in view (sticky `thead`).
  - **Row actions** are buttons or links with a visible word, in a `td.gp-td-act`; each one's `aria-label` names the row ("Disable:
    alice"). The cell wraps between buttons, never inside one (TB-10).
  - **More than three row actions** (2026.12.20): keep one primary action as a button and put the rest in a "…" row menu,
    `gp_row_menu($row_name, $items)` in `panel/ui.php`, inside a `div.gp-rowacts` (one line). `$items` are `gp_row_menu_link($label,
    $href, $aria)`, `gp_row_menu_post($label, $action, $fields, array($name, $value), array('confirm' => …, 'danger' => true, 'aria' =>
    …))` (a POST form with the CSRF token and the fields, the entry is its submit button; `confirm` becomes `data-confirm`) and
    `'divider'`. Put a destructive entry last, after a divider, with `danger`: it is red (`--bs-danger-text-emphasis`, hover
    `--bs-danger-bg-subtle`). It is a `<details class="dropdown" data-gp-dropdown data-row-menu>`: no Bootstrap JavaScript, no change
    to the CSP; the layout script closes it (Esc, outside click, another menu opening), places the list `position: fixed` from the
    button so a scrolling table does not clip it, and adds ArrowUp / ArrowDown / Home / End. The button is named "More actions:
    <row>". Used by IP lists → Lists.
  - **On a phone** every table keeps its header row and columns and scrolls sideways in its card (TB-7, 2026.12.17; the
    `gp-table-cards` stacked cards of 2026.11.54 are gone). A button in a cell never breaks inside its label.
  - **Sorting** (`?sort=<key>` / `?sort=-<key>`, D7) only where the page has every row in memory (Rules, IP lists, Users, Your labels):
    `gp_sort_get(<keys>)`, `gp_sort_rows()` (stable; text without case in natural order, numbers as numbers, empty values last),
    `gp_sort_th()` for the header (a link, `aria-sort` on the current column, the direction in words for a screen reader; numbers and
    dates start with the largest) and `gp_sort_hidden()` so the filter form keeps the order. Option `keep` lists the page's filter
    keys when other keys in the address must not be carried along.
  - **Log tables** (Live traffic and the Request log, 2026.11.57) share the column tracks: fixed tracks for time, action, IP, the
    numbers and Details, flexible tracks for Request, Route / query and the reasons; numbers at the end; a long value wraps or is cut
    inside its own cell. Live keeps its cell grid (centred header cells, a `--gp-grid` border on every cell but the last); the Request
    log is a Metis table since 2026.12.17 (uppercase start-aligned header, horizontal rules only).
  - **Paths and queries** are shown with `gp_url_show()` (percent-encoded UTF-8 decoded; controls, bidi / invisible marks and
    broken bytes stay `%XX`), escaped as any text; the raw value stays in Details, the hover title, copy and export.
    `gp_route_query_html()` draws the *Route / query* cell.
  - **Right-to-left user data** (2026.12.17): a value from a request or typed by a person may be Persian or Arabic. A technical
    value (`.gp-ltr`, `.gp-mono`, a path) stays left-to-right and is its own bidi island (`unicode-bidi: isolate`); a name a
    person typed (a rule, list, feed or saved filter name, a note) carries `dir="auto"` or sits in `<bdi>`, and so do the inputs
    for them. Neither can reorder the text or the table around it; Arabic script is drawn in Vazirmatn.
  - **One pager pattern**: First / Older / Newer / Last buttons in a `nav` above and below the list, each `nav` with its own name ("Pages
    of this day (top)", "(bottom)", RA-15). Empty: `gp_empty_state()` or "No rows match the filters"; loading and error: a `gp-help`
    line with `role="status"` / `role="alert"` (the Request log's Details panel).
- **Dialogs** use `<dialog>` with a title (`h2`), the consequence in plain words, and two buttons: the action (primary,
  or danger when it destroys) and Cancel (secondary). Escape closes; focus returns to the button that opened it.
- **Filters** use one component, the filter bar (`gp_fbar_html()` in `panel/filters.php`, 2026.11.53; the generic
  `gp_filter_form_html()` builds it from a field list):
  - quick fields first (a `.gp-filters` grid), the rest in a "More filters" `<details>` that opens when one of its
    fields is in use and shows how many are;
  - *Apply* and *Clear* together, both secondary (2026.11.55, UX-4: a filter is never the page's primary action); the page's own buttons (Export, Share link, New …) on the same
    line from 640px, outside the drawer on a phone;
  - a removable chip for every key in the URL, ranges included ("Effective score ≥ 30"), and *Clear all*;
  - below 640px the layout script turns the fields into a full-screen drawer (`role="dialog"`) behind *Filters (N)*,
    with Apply and Clear pinned to its foot; without JavaScript the fields stay in the page;
  - controls by field: `gp_filter_select()` for a fixed list (with "Any"), `gp_multi_input()` for a comma list with a
    pick list (a search box from 21 options), a text box for free text, name + value for a query parameter. Only the
    operators the server implements (*is* / *is not*, *contains* / *does not contain*).
  - an empty list under a filter says "No rows match the filters" (`flt_no_match`), not "nothing recorded".
- **Tabs** come from `gp_tabs_begin($group, $tabs, $errors, $side)`. With `$side` (group heading ⇒ tab ids) they are a
  vertical, grouped sub-menu from 1024px and a `<select>` section picker below it (Settings, NAV-3). Each tab keeps its
  `#<group>-<id>` hash.

## 8. Responsive rules

- Breakpoints: phone below 640px, tablet 640–991px (the sidebar off-canvas, behind the header's menu button), desktop from
  992px (Bootstrap's `lg`: the sidebar beside the content, foldable to icons). Check every page at **320, 375, 768, 1024, 1280 and 1440px**, in
  light and dark.
- Prefer container queries (`container-type: inline-size`) for anything that sits next to the side menu.
- No horizontal page scroll at any width; long values (`.gp-mono`, URLs) break with `overflow-wrap: anywhere` (`.gp-wrap-any`
  for a path in the page header, RA-4).
- A filter grid with two fields uses `.gp-filters gp-filters-2` (two wide columns), not two of four narrow ones.
- `scripts/panel-sweep-test.js` sweeps every page at 768, 1024 and 1280px for overflow, columns under 30px and
  controls outside their box, and checks that every control in `main` is named.

## 9. Accessibility rules

- **Focus ring:** the browser's focus outline is never removed. Custom controls use `outline: 2px solid
  rgb(var(--gp-accent))` with an offset; the accent is 3:1 or better against `surface` and `page` in both themes.
- **Tap targets:** at least 24×24px everywhere (WCAG 2.5.8), 44px for buttons and fields. A small icon button (the "?"
  help button) gets an invisible hit area (`::after` with a negative inset).
- **Scroll padding:** `html` has `scroll-padding-top` for the fixed header and `scroll-padding-bottom` for the sticky save
  bar, so a focused field is never hidden behind them (RA-6).
- One `h1` per page, from `gp_page_header()` (the login page has its own); card and tab panel titles are `h2` (RA-14).
  Landmarks: `header`, `nav` (labelled), `main`; sub-pages add the breadcrumb `nav` (NAV-5).
- Every table header cell has a name (the actions column is "Actions", visually hidden where it would only repeat the
  buttons, RA-16).
- A region that scrolls sideways and holds no control takes focus itself (`tabindex="0" role="region"` with a name), so
  a keyboard user can scroll it (axe `scrollable-region-focusable`). Chart hours without links are named keyboard stops.
- Escape on a help button closes the help and leaves the focus on the button (RA-17).
- The three request testers are named "Test a request" and link to each other (`gp_tester_links()`, UX-13).
- Colour is never the only signal: badges and states always have a word.
- Text in the panel is in `panel/lang.php` (plain words, the glossary in `ui-audit.md`). A view never hard-codes
  English.
