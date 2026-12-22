#!/usr/bin/env bash
# Build the panel's stylesheets, icon font and Latin font from the Metis admin template (2026.12.17).
#
#   bash scripts/build-panel-assets.sh            # everything below
#   bash scripts/build-panel-assets.sh --ui       # only the redesigned pages' assets: panel.css, Outfit, icons.php (Node and Python only)
#   bash scripts/build-panel-assets.sh --app      # only the panel layer: app.src.css -> app.css (after an edit to app.src.css)
#   bash scripts/build-panel-assets.sh --check    # build into a temp directory and fail when a committed file differs
#
# Run it once, on a machine with git, Node (npm) and Python 3 with fontTools and brotli (pip install fonttools brotli), and commit
# what it writes. The panel itself never needs Node, npm, a CDN or any network access: it serves the committed files.
#
# What it does:
#  1. Clones Metis (Colorlib, MIT) at the pinned 3.6.0 commit into a temp directory (or uses METIS_DIR, a checkout of that commit),
#     checks the commit and the version in package.json, and installs its locked dependencies (npm ci; Bootstrap 5.3.8, Bootstrap
#     Icons 1.13.1, Inter, Sass). Nothing of the template's demo pages, data, images or scripts is used: only its SCSS design layer.
#  2. Compiles Bootstrap 5.3 (the components the panel uses) with the Metis variables, layout, components and themes into
#     panel/assets/metis/metis.css, minified, with the Bootstrap Icons rules for the icons the panel uses (a subset: every bi-* name
#     found in panel/*.php and panel/views/*.php) and no license banners with URLs (the licenses are files next to it).
#  3. Subsets the Bootstrap Icons font to exactly those glyphs (panel/assets/metis/bootstrap-icons.woff2) and copies Inter's Latin
#     variable font (panel/assets/metis/inter-latin.woff2). The @font-face rules are in panel/views/layout.php (versioned URLs).
#  4. Minifies the panel layer, panel/assets/app.src.css (plain CSS on the Bootstrap / Metis custom properties), into app.css.
#
# Add an icon: write class="bi bi-<name>" in a view and run this script again; a name that is not in Bootstrap Icons stops it.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
METIS_REPO="https://github.com/puikinsh/Bootstrap-Admin-Template.git"
METIS_TAG="v3.6.0"
METIS_COMMIT="4c5966d27c6af679f3b9062d64e58a9b06470b05"
METIS_VERSION="3.6.0"
MODE=all
case "${1:-}" in
	--app) MODE=app ;;
	--check) MODE=check ;;
	--ui) MODE=ui ;;
	"") ;;
	*) echo "Usage: $0 [--app|--check|--ui]" >&2; exit 2 ;;
esac

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
OUT="$ROOT/panel/assets"
if [ "$MODE" = check ]; then OUT="$WORK/out"; mkdir -p "$OUT/metis"; fi

need() { command -v "$1" >/dev/null 2>&1 || { echo "ERROR: '$1' is required." >&2; exit 2; }; }
need git; need node; need npm; need python3

# ------------------------------------------------------------------ 0. the redesigned pages (2026.12.22): Tailwind, TailAdmin theme,
# Outfit, Lucide. The versions are pinned by scripts/panel-assets/package-lock.json.
UI_ICONS="$ROOT/panel/icons.php"
if [ "$MODE" = check ]; then UI_ICONS="$WORK/icons.php"; fi
if [ "$MODE" != app ]; then
	mkdir -p "$WORK/ui"
	cp "$ROOT/scripts/panel-assets/package.json" "$ROOT/scripts/panel-assets/package-lock.json" "$WORK/ui/"
	(cd "$WORK/ui" && npm ci --ignore-scripts --no-audit --no-fund >/dev/null)
	python3 -I "$ROOT/scripts/panel-assets/build-ui.py" "$ROOT" "$WORK/ui" "$OUT" "$UI_ICONS"
fi
if [ "$MODE" = ui ]; then ls -l "$OUT/panel.css" "$OUT"/outfit-*; exit 0; fi

python3 -c 'import fontTools.subset, brotli' 2>/dev/null || { echo "ERROR: Python needs fontTools and brotli (pip install fonttools brotli)." >&2; exit 2; }

# ------------------------------------------------------------------ 1. the template at its pinned commit
METIS="${METIS_DIR:-}"
if [ -z "$METIS" ]; then
	METIS="$WORK/metis"
	git clone --quiet --depth 1 --branch "$METIS_TAG" "$METIS_REPO" "$METIS"
fi
got="$(git -C "$METIS" rev-parse HEAD)"
[ "$got" = "$METIS_COMMIT" ] || { echo "ERROR: Metis checkout is at $got, expected $METIS_COMMIT ($METIS_TAG)." >&2; exit 1; }
ver="$(node -p "require('$METIS/package.json').version")"
[ "$ver" = "$METIS_VERSION" ] || { echo "ERROR: Metis package.json says $ver, expected $METIS_VERSION." >&2; exit 1; }
if [ ! -x "$METIS/node_modules/.bin/sass" ]; then (cd "$METIS" && npm ci --ignore-scripts --no-audit --no-fund >/dev/null); fi
SASS="$METIS/node_modules/.bin/sass"
SCSS="$METIS/src-modern/styles/scss"
NM="$METIS/node_modules"

# Remove every /*! ... */ banner (they carry URLs; the panel serves no external URL, not even in a comment) and put one short notice
# first. The full license texts ship next to the files.
strip_banners() {
	python3 -I - "$1" "$2" <<'PY'
import re, sys
path, notice = sys.argv[1], sys.argv[2]
css = open(path, encoding='utf-8').read()
css = re.sub(r'/\*!.*?\*/', '', css, flags=re.S).lstrip('\ufeff').strip()
open(path, 'w', encoding='utf-8').write('/*! ' + notice + ' */\n' + css + '\n')
PY
}

if [ "$MODE" != app ]; then
	# ------------------------------------------------------------------ 2. icons used by the panel
	ICONS="$WORK/icons.txt"
	{ grep -ohE '\bbi-[a-z0-9]+(-[a-z0-9]+)*\b' "$ROOT"/panel/*.php "$ROOT"/panel/views/*.php || true; } | sort -u > "$ICONS"
	[ -s "$ICONS" ] || { echo "ERROR: no bi-* icon found in the panel views." >&2; exit 1; }
	python3 -I - "$NM/bootstrap-icons/font/bootstrap-icons.json" "$ICONS" "$WORK/icons.scss" "$WORK/codepoints.txt" <<'PY'
import json, sys
cp = json.load(open(sys.argv[1]))
names = [l.strip()[3:] for l in open(sys.argv[2]) if l.strip()]
missing = [n for n in names if n not in cp]
if missing:
    sys.exit('ERROR: not in Bootstrap Icons 1.13.1: ' + ', '.join('bi-' + n for n in missing))
out = ['// Bootstrap Icons: only the %d icons the panel uses (generated by scripts/build-panel-assets.sh).' % len(names),
       '.bi::before, [class^="bi-"]::before, [class*=" bi-"]::before { display: inline-block; font-family: bootstrap-icons !important;',
       '  font-style: normal; font-weight: normal !important; font-variant: normal; text-transform: none; line-height: 1; vertical-align: -.125em;',
       '  -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; }']
for n in names:
    out.append('.bi-%s::before { content: "\\%x"; }' % (n, cp[n]))
open(sys.argv[3], 'w').write('\n'.join(out) + '\n')
open(sys.argv[4], 'w').write(','.join('U+%04X' % cp[n] for n in names) + '\n')
PY

	# ------------------------------------------------------------------ 3. the vendor stylesheet
	# The Metis entry point (src-modern/styles/scss/main.scss) minus the demo pages, the template's own icon subset and its runtime
	# x-cloak helper; Bootstrap's components are the ones the panel uses (no carousel, accordion, popover, offcanvas, placeholders).
	cat > "$WORK/metis-entry.scss" <<SCSS
@import "bootstrap/scss/functions";
@import "$SCSS/abstracts/variables";
// The panel's changes to the Metis tokens, nothing else:
// - the font stacks start with Vazirmatn, whose @font-face covers only Arabic script (unicode-range), so Persian text in paths,
//   product names and User-Agents gets it and every Latin character still gets Inter;
// - WCAG AA: Metis' Green 600 success fill gives white text 3.3:1, so the fill is Green 700 (5.0:1, the panel's Allow button); the
//   "subtle" backgrounds and borders of alerts and badges are the Tailwind 50 / 200 steps (light) and 950 / 800 steps (dark), so the
//   700-step text Metis pins (--bs-*-text-emphasis) reads at 4.5:1 or more on them (on Bootstrap's 80 % tints it was 4.3-4.4:1).
//   scripts/panel-selftest.php checks every one of these pairs in the built file;
// - no smooth scrolling of the whole page (Bootstrap's reboot turns it on): the panel scrolls a message, a refused field or a
//   #fragment into view and moves focus to it at once, as before the migration.
\$enable-smooth-scroll: false;
\$font-family-sans-serif: "Vazirmatn", "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
\$font-family-monospace: "Vazirmatn", "SF Mono", Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
\$success: #15803d;
\$primary-bg-subtle: #eff6ff;  \$primary-border-subtle: #bfdbfe;
\$success-bg-subtle: #f0fdf4;  \$success-border-subtle: #bbf7d0;
\$info-bg-subtle: #ecfeff;     \$info-border-subtle: #a5f3fc;
\$warning-bg-subtle: #fffbeb;  \$warning-border-subtle: #fde68a;
\$danger-bg-subtle: #fef2f2;   \$danger-border-subtle: #fecaca;
\$primary-bg-subtle-dark: #172554;  \$primary-border-subtle-dark: #1e40af;
\$success-bg-subtle-dark: #052e16;  \$success-border-subtle-dark: #166534;
\$info-bg-subtle-dark: #083344;     \$info-border-subtle-dark: #155e75;
\$warning-bg-subtle-dark: #451a03;  \$warning-border-subtle-dark: #92400e;
\$danger-bg-subtle-dark: #450a0a;   \$danger-border-subtle-dark: #991b1b;
@import "$SCSS/abstracts/mixins";
@import "bootstrap/scss/variables";
@import "bootstrap/scss/variables-dark";
@import "bootstrap/scss/maps";
@import "bootstrap/scss/mixins";
@import "bootstrap/scss/utilities";
@import "$WORK/icons";
@import "bootstrap/scss/root";
@import "bootstrap/scss/reboot";
@import "bootstrap/scss/type";
@import "bootstrap/scss/images";
@import "bootstrap/scss/containers";
@import "bootstrap/scss/grid";
@import "bootstrap/scss/tables";
@import "bootstrap/scss/forms";
@import "bootstrap/scss/buttons";
@import "bootstrap/scss/transitions";
@import "bootstrap/scss/dropdown";
@import "bootstrap/scss/button-group";
@import "bootstrap/scss/nav";
@import "bootstrap/scss/navbar";
@import "bootstrap/scss/card";
@import "bootstrap/scss/breadcrumb";
@import "bootstrap/scss/pagination";
@import "bootstrap/scss/badge";
@import "bootstrap/scss/alert";
@import "bootstrap/scss/progress";
@import "bootstrap/scss/list-group";
@import "bootstrap/scss/close";
@import "bootstrap/scss/modal";
@import "bootstrap/scss/spinners";
@import "bootstrap/scss/helpers";
@import "bootstrap/scss/utilities/api";
@import "$SCSS/layout/header";
@import "$SCSS/layout/sidebar";
@import "$SCSS/layout/main";
@import "$SCSS/layout/footer";
@import "$SCSS/components/sidebar";
@import "$SCSS/components/a11y";
@import "$SCSS/components/cards";
@import "$SCSS/components/buttons";
@import "$SCSS/components/forms";
@import "$SCSS/components/tables";
@import "$SCSS/components/navigation";
@import "$SCSS/components/hamburger";
@import "$SCSS/components/header-buttons";
@import "$SCSS/components/toggle-switches";
@import "$SCSS/pages/login";
@import "$SCSS/pages/errors";
@import "$SCSS/themes/dark";
@import "$SCSS/themes/light";
.tabular-nums { font-variant-numeric: tabular-nums; font-feature-settings: "tnum" 1; }
SCSS
	# The template writes "~bootstrap/..." (a bundler alias); plain Sass resolves the same files through the load path.
	sed -i 's|"~bootstrap/|"bootstrap/|' "$WORK/metis-entry.scss"
	mkdir -p "$WORK/scss"
	cp -r "$SCSS/." "$WORK/scss/"
	sed -i 's|"~bootstrap/scss/mixins"|"bootstrap/scss/mixins"|' "$WORK/scss/abstracts/_mixins.scss"
	sed -i "s|$SCSS/|$WORK/scss/|g" "$WORK/metis-entry.scss"
	"$SASS" --no-source-map --style=compressed --quiet --load-path="$NM" "$WORK/metis-entry.scss" "$OUT/metis/metis.css"
	strip_banners "$OUT/metis/metis.css" "Metis $METIS_VERSION (Colorlib) on Bootstrap $(node -p "require('$NM/bootstrap/package.json').version") and Bootstrap Icons $(node -p "require('$NM/bootstrap-icons/package.json').version") (subset). MIT: see LICENSE, bootstrap-LICENSE.txt and bootstrap-icons-LICENSE.txt in this folder."
	if grep -q 'url(' "$OUT/metis/metis.css" && grep -o 'url([^)]*' "$OUT/metis/metis.css" | grep -qv '^url("data:'; then
		echo "ERROR: metis.css has a url() that is not a data: URI." >&2; exit 1
	fi

	# ------------------------------------------------------------------ 4. fonts
	python3 -I -m fontTools.subset "$NM/bootstrap-icons/font/fonts/bootstrap-icons.woff2" --unicodes="$(cat "$WORK/codepoints.txt")" \
		--flavor=woff2 --no-hinting --desubroutinize --layout-features='' --output-file="$OUT/metis/bootstrap-icons.woff2"
	cp "$NM/@fontsource-variable/inter/files/inter-latin-wght-normal.woff2" "$OUT/metis/inter-latin.woff2"

	# ------------------------------------------------------------------ 5. licenses, next to the files
	cp "$METIS/LICENSE.md" "$OUT/metis/LICENSE"
	cp "$NM/bootstrap/LICENSE" "$OUT/metis/bootstrap-LICENSE.txt"
	cp "$NM/bootstrap-icons/LICENSE" "$OUT/metis/bootstrap-icons-LICENSE.txt"
	cp "$NM/@fontsource-variable/inter/LICENSE" "$OUT/metis/inter-OFL.txt"
fi

# ------------------------------------------------------------------ 6. the panel layer
"$SASS" --no-source-map --style=compressed --quiet "$ROOT/panel/assets/app.src.css" "$OUT/app.css"
strip_banners "$OUT/app.css" "Bot Guard panel layer on Metis / Bootstrap. Source: app.src.css (scripts/build-panel-assets.sh)."

if [ "$MODE" = check ]; then
	rc=0
	cmp -s "$UI_ICONS" "$ROOT/panel/icons.php" || { echo "DIFFERS: panel/icons.php"; rc=1; }
	for f in panel.css outfit-latin.woff2 outfit-latin-ext.woff2 outfit-OFL.txt lucide-LICENSE.txt app.css metis/metis.css metis/bootstrap-icons.woff2 metis/inter-latin.woff2 metis/LICENSE metis/bootstrap-LICENSE.txt metis/bootstrap-icons-LICENSE.txt metis/inter-OFL.txt; do
		cmp -s "$OUT/$f" "$ROOT/panel/assets/$f" || { echo "DIFFERS: panel/assets/$f"; rc=1; }
	done
	[ "$rc" = 0 ] && echo "OK: the committed panel assets match a fresh build."
	exit "$rc"
fi
ls -l "$OUT/app.css" "$OUT"/metis/
