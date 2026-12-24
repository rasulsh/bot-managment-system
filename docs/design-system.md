# Panel design system

How the panel looks and behaves since the redesign (2026.12.22): the direction is [`redesign/DIRECTION.md`](redesign/DIRECTION.md), the plan
[`redesign/IMPLEMENTATION.md`](redesign/IMPLEMENTATION.md). Every page is built this way.

## Stylesheet and assets

One stylesheet, `panel/assets/panel.css`: Tailwind CSS v4 (utilities only as used) with the colour and shadow scale of the free, MIT
TailAdmin template (`tailadmin-LICENSE.txt`), then the panel's own classes from `panel/assets/panel.src.css` (prefix `g-`). Built in
development and committed; the server never needs Node:

```bash
bash scripts/build-panel-assets.sh           # panel.css, the Outfit fonts, panel/icons.php and their licences
bash scripts/build-panel-assets.sh --check   # build into a temp folder and compare with what is committed
```

No JavaScript library, no outside request. Every page has `<body class="g-new">` and loads only `panel.css`.

## Tokens

Variables `--ui-*`, one set for light and one for dark (`data-mode` on `<html>`, set before first paint; the choice is kept in `localStorage` `gp_theme`). Views never write a hex colour.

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

The result of a request is one of four words everywhere (`gp_result()`): **Allowed**, **Challenged**, **Blocked**, **Verified bot**. Codes and scores
appear in the request panel, never in a row.

## Words

Short everyday words from `panel/lang.php`. At most one line of help on a screen. No explanation above a page.

## Small screens

- From 1024 px the menu is beside the content and folds to icons (`localStorage` `gp_sidebar`); below, it slides in from the menu button.
- Up to 700 px: a bottom bar (Overview, Alerts, Traffic, Rules), number cards two by two, alerts before the chart, tables as two-line rows.
- No horizontal page scroll at any width.

## Behaviour that does not change

Every core action works without JavaScript: rows and cases are links, decisions are POST forms with the CSRF token. Every value from a
request is printed with `gp_e()`, also in anything a script renders (the panel's scripts insert only server-rendered markup or use
`textContent`). The skip link, one `h1` per page, labelled landmarks and controls, visible focus and 24 px minimum targets apply.
A page that does not exist answers 404 (`notfound`), one the role may not open 403 (`forbidden`); both use `views/error_page.php`.

## Buttons from the helpers

`gp_button($label, $kind, $opt)` gives `.gp-btn` with `primary` (the page's one forward step), `secondary` (filter, test, cancel,
export), `danger` (destructive or protection-lowering) or `quiet`; `$opt['size'] = 'sm'`. Temporary overrides keep the colours of
their badges everywhere (`gp_override_btn_class()`): Block red, Allow green, JS challenge and CAPTCHA neutral; the word is always
printed. A row button names its object for a screen reader ("Delete: Hosting ranges"). Below 1024 px every button, field, tab and menu
entry is at least 40 px high.

## Fields and forms

```php
<?php $id = gp_fid(); ?>
<?= gp_field($id, gp_t('acct_new_pass'), '<input class="gp-input g-inp" type="password" id="' . gp_e($id) . '" name="new">', array(
	'tip' => 'some_key', 'help' => gp_t('...'), 'error' => $errors['new'] ?? '',
)) ?>
```

- Every control has an accessible name: a `<label for>`, or `aria-label` in a compact row. The "?" button is outside the label.
- A refused save keeps the input (never a password), shows one summary at the top (`role="alert"`, focused) with links to the fields,
  and marks each field (`.gp-field-invalid`). After a successful POST, redirect.
- One script in `views/layout.php` handles every POST form: it locks while sending; `data-gp-form` warns before unsaved changes are
  lost.
- A role that may not POST sees no *New* buttons and a line saying the page is read only.

## Confirmations

A form (or its button) with a destructive or site-wide effect carries `data-confirm="<the item and what happens to it>"`. With the
script this is one panel dialog (`#g-confirm`): the title is the button's label, the text is the message, Esc and Cancel send nothing and
the focus goes back. Without the script `gp_sure()` wraps the button in a `<details>` that shows the same sentence before the real
button. A second, harmless button of such a form carries `data-no-confirm`. No `confirm()` boxes.

## Tables, filters, tabs

- A record table is `.g-t.g-stackt` with `data-l` on each cell: up to 700 px it is a stack of blocks, and a sortable table keeps a
  "Sort by" line (`tr[data-sort-label]`). Wide measurement tables sit in `.gp-table-wrap` and scroll inside their own box; a
  scrolling box without a control takes focus (`tabindex="0" role="region"` with a name).
- Numbers are right-aligned (`.gp-num`); times name their zone in the header (`gp_th_time()`); long values go through `gp_trunc()`;
  paths and queries through `gp_url_show()`. A value a person typed (a name, a note) carries `dir="auto"` or sits in `<bdi>`.
- More than three row actions: one button and a "…" menu (`gp_row_menu()`), destructive entry last, in red.
- Sorting (`?sort=key` / `?sort=-key`) only where the page has every row: `gp_sort_get()`, `gp_sort_rows()`, `gp_sort_th()`.
- Filters are one component, `gp_fbar_html()` / `gp_filter_form_html()`: the quick fields, the rest under "More filters", Apply and
  Clear (both secondary), a removable chip per filter in use.
- Tabs come from `gp_tabs_begin()`; with side groups (Settings) they are a vertical list of sections on a wide screen and a `<select>`
  on a phone. Each keeps its `#<group>-<id>` hash.

## Checks

`scripts/panel-layout-test.sh` runs the layout, UX, export, sweep and shell browser tests (overflow, tap targets, contrast, keyboard,
roles, no-JavaScript paths); `php scripts/panel-selftest.php` checks the tokens and the markup.
