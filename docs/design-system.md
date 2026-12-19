# Panel design system

This page describes how the admin panel looks and behaves, so every page is built the same way. It extends the tokens
already in `panel/assets/app.src.css`; it does not replace them. Round 8 P1 (2026.11.50) introduced it; the
findings it answers are in [`ui-audit.md`](ui-audit.md) and the plan in [`ui-roadmap.md`](ui-roadmap.md).

Build the CSS after any change to `app.src.css` or to a class used in the PHP:

```bash
npx tailwindcss@3 -c panel/assets/tailwind.config.js -i panel/assets/app.src.css -o panel/assets/app.css --minify
```

The served `app.css` is committed; the panel never needs Node at run time.

## 1. Tokens

All colours are CSS variables holding `R G B`, so Tailwind's `bg-surface/95` works and a component is written once for
the light and the dark theme (`prefers-color-scheme`). Never write a hex colour in a view.

| Group | Variables (`--gp-…`) | Use |
|---|---|---|
| Surfaces | `page`, `surface`, `sunken`, `line`, `field` | Page background, cards, insets and code, hairlines, form-field borders (3:1 against the surface). |
| Text | `ink`, `muted`, `subtle` | Body text, secondary text, grey meta text. All at 4.5:1 or better on `surface` and `sunken`. |
| Action | `accent`, `accent-tint`, `brand`, `brand-hover`, `on-brand`, `danger`, `danger-hover`, `on-danger`, `allow`, `allow-hover`, `on-allow`, `info`, `on-info` | Links and focus (`accent`), the selected menu item (`accent-tint`), primary buttons (`brand`), destructive buttons and Block (`danger`), the Allow buttons of temporary decisions (`allow`, green; since 2026.12.13). |
| Status | `ok-*`, `warn-*`, `bad-*`, `info-*` with `-bg`, `-fg`, `-line` | Badges, alerts, notes. Always the three together. |
| Charts | `chart-ok`, `chart-info`, `chart-warn`, `chart-bad`, `chart-accent`, `chart-neutral`, `chart-people`, `chart-bot-pass`, `chart-bot-stop`, `chart-compare` | Series colours only. |
| Gridlines | `grid` | Cell borders of the column tables (Live traffic, Request log; 2026.11.57): light, visible on `surface` in both themes; decorative (the columns are also told apart by the header and the layout). |
| Radius | `radius-control` 8px, `radius-card` 12px | Buttons and fields; cards, dialogs and the save bar. |
| Spacing | `space-1` 4px … `space-7` 32px (4, 8, 12, 16, 20, 24, 32) | Gaps and padding in hand-written rules. In markup use the Tailwind scale (`gap-2` = 8px …). |
| Shadow | Tailwind `shadow-sm` (cards, save bar), `shadow-lg` (dialogs, the phone "More" sheet, tooltips) | Nothing else casts a shadow. |

### Type scale

| Role | Class | Size / weight |
|---|---|---|
| Page title (one `h1` per page) | `.gp-page-title` | 18px bold |
| Card and panel titles (`h2`) | `.gp-card-title`, `.gp-tabpanel-title` | 14px bold |
| Body, tables, buttons | default, `.gp-table`, `.gp-btn` | 14px |
| Labels | `.gp-label` | 12px bold |
| Help, meta, badges | `.gp-help`, `.gp-page-meta`, `.gp-badge` | 11–12px, `subtle` |
| Code, keys, file names | `.gp-mono`, `.gp-tech`, `code` | monospace, `subtle` |

The font stack is the system font (`system-ui`, … , Vazirmatn, Tahoma): no web font is loaded.

## 2. Page structure

Every page is: the shell (top bar, side menu or bottom bar), then `main#main`, then the view. A view starts with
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
- A page that does not exist answers HTTP 404 with the `notfound` view inside the layout (NAV-11). A page the role may
  not open stays 403.
- A hash that names an element inside a hidden tab opens that tab and scrolls the element into view (NAV-2).

## 3. Buttons

One scheme on every page, from `gp_button($label, $kind, $opt)`:

| Kind | Class | When |
|---|---|---|
| `primary` | `.gp-btn-primary` | The page's main forward action. **At most one per view** (one per dialog). |
| `secondary` | `.gp-btn-ghost` | Everything else: Filter, Test, Cancel, Export. |
| `danger` | `.gp-btn-danger` | Only destructive or protection-lowering actions (Delete, Pause all protection, Empty the list). |
| `quiet` | `.gp-btn-quiet` | Low-emphasis actions inside rows and fields (Reset, Show). |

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

Buttons are 44px high (36px for `sm`), so they meet the tap-target rule below.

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
| Badge | `.gp-badge` + `-on` / `-off` / `-warn` / `-bad` / `-info` | A short state next to a name. Always with a word, never colour alone. |
| Alert | `gp_alert($kind, $text)`: `ok`, `warn`, `error`, `info` | The result of an action, at the top of the page or card. `error` is `role=alert`, the others `role=status`. |
| Note | `.gp-note`, `.gp-note-strong` | A standing explanation (why a control is off, what a page cannot do). |
| Toast | the flash message after a redirect (`.gp-flash`) | Saved / removed confirmations. It stays until the page changes; it never carries the only copy of an error. |

## 6. Empty, loading and error states

- **Empty:** `gp_empty_state($title, $text, $action_html)`: what is missing, why it matters, the next step (one
  button). Never an empty table with headers only.
- **Loading:** a server-rendered page has no spinner. A panel loaded on demand (P2 / P4) shows a one-line "Loading …"
  with `aria-busy="true"` on its container, and a retry link if the request fails.
- **Error:** what went wrong in plain words, what still works, and what to do. Technical detail (a path, an error code)
  in the grey meta style after it.

## 7. Tables, dialogs, filters, tabs

- **Tables** sit in `.gp-table-wrap` (scrolls sideways inside its own box on a phone; the page never does). A wide table that is a list
  of records becomes cards below its container breakpoint (Request log at 58rem, Live traffic at 60rem: container
  queries, so the side menu's width is taken into account, RA-1 / RA-2). No column narrower than 30px.
- **The table helper** (2026.11.54, `panel/ui.php` and `app.src.css`):
  - **Numbers** (counts, scores, sizes) are right-aligned with tabular digits: `class="gp-num"` on the `th` and the `td` (TB-6).
  - **Times** name their zone in the column header: `gp_th_time('<label key>', $utc)` prints "Last sign-in (UTC)" or the server zone's
    abbreviation (`gp_tz_label()`); one zone per column, never mixed (TB-11).
  - **Long values** (a user agent, a path, an audit value) go through `gp_trunc($text, $max)`: cut with "…", the full value in `title`
    (hover) and `aria-label`, and a tap or Enter shows the whole value in place (TB-8, TB-9). `gp_cut()` only cuts (no markup).
  - **Long tables** (`.gp-table-long`) keep their header row in view (sticky `thead`).
  - **Row actions** are buttons or links with a visible word, in a `td.gp-td-act`; each one's `aria-label` names the row ("Disable:
    alice"). The cell wraps between buttons, never inside one (TB-10).
  - **On a phone** a list of records is `table.gp-table-cards`: below 640px each row is a card, every cell shows its column name from
    `data-label`, and the row's actions come right after its first cell. A table that is not a list of records keeps
    `.gp-table-wrap` and scrolls in its box (TB-7).
  - **Sorting** (`?sort=<key>` / `?sort=-<key>`, D7) only where the page has every row in memory (Rules, IP lists, Users, Your labels):
    `gp_sort_get(<keys>)`, `gp_sort_rows()` (stable; text without case in natural order, numbers as numbers, empty values last),
    `gp_sort_th()` for the header (a link, `aria-sort` on the current column, the direction in words for a screen reader; numbers and
    dates start with the largest) and `gp_sort_hidden()` so the filter form keeps the order. Option `keep` lists the page's filter
    keys when other keys in the address must not be carried along.
  - **Log tables** (Live traffic and the Request log, 2026.11.57) share one look: header cells centred, every cell padded with a
    `--gp-grid` border (none after the last), fixed tracks for time, action, IP, the numbers and Details, flexible tracks for
    Request, Route / query and the reasons; numbers at the end; a long value wraps or is cut inside its own cell.
  - **Paths and queries** are shown with `gp_url_show()` (percent-encoded UTF-8 decoded; controls, bidi / invisible marks and
    broken bytes stay `%XX`), escaped as any text; the raw value stays in Details, the hover title, copy and export.
    `gp_route_query_html()` draws the *Route / query* cell.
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

- Breakpoints: phone below 640px, tablet 640–1023px (bottom bar, no side menu), desktop from 1024px (side menu). Check
  every page at **320, 375, 768, 1024, 1280 and 1440px**, in light and dark.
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
- **Scroll padding:** `html` has `scroll-padding-top` for the sticky top bar and, below 1024px,
  `scroll-padding-bottom` for the bottom bar and the save bar, so a focused field is never hidden behind them (RA-6).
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
