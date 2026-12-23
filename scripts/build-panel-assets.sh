#!/usr/bin/env bash
# Build the panel's stylesheet, Latin font and icons: panel.css, Outfit and panel/icons.php.
#
#   bash scripts/build-panel-assets.sh            # build and write them (--ui is the same)
#   bash scripts/build-panel-assets.sh --check    # build into a temp directory and fail when a committed file differs
#
# Run it on a machine with Node (npm) and Python 3, after an edit to panel/assets/panel.src.css, to a view's class names or to the
# icon list (NAMES in scripts/panel-assets/build-ui.py), and commit what it writes. The panel itself never needs Node, npm, a CDN or
# any network access: it serves the committed files. The versions are pinned by scripts/panel-assets/package-lock.json.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MODE=build
case "${1:-}" in
	--check) MODE=check ;;
	--ui | "") ;;
	*) echo "Usage: $0 [--check]" >&2; exit 2 ;;
esac

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
OUT="$ROOT/panel/assets"
ICONS="$ROOT/panel/icons.php"
if [ "$MODE" = check ]; then OUT="$WORK/out"; ICONS="$WORK/icons.php"; mkdir -p "$OUT"; fi

need() { command -v "$1" >/dev/null 2>&1 || { echo "ERROR: '$1' is required." >&2; exit 2; }; }
need node; need npm; need python3

mkdir -p "$WORK/ui"
cp "$ROOT/scripts/panel-assets/package.json" "$ROOT/scripts/panel-assets/package-lock.json" "$WORK/ui/"
(cd "$WORK/ui" && npm ci --ignore-scripts --no-audit --no-fund >/dev/null)
python3 -I "$ROOT/scripts/panel-assets/build-ui.py" "$ROOT" "$WORK/ui" "$OUT" "$ICONS"

if [ "$MODE" = check ]; then
	rc=0
	cmp -s "$ICONS" "$ROOT/panel/icons.php" || { echo "DIFFERS: panel/icons.php"; rc=1; }
	for f in panel.css outfit-latin.woff2 outfit-latin-ext.woff2 outfit-OFL.txt lucide-LICENSE.txt; do
		cmp -s "$OUT/$f" "$ROOT/panel/assets/$f" || { echo "DIFFERS: panel/assets/$f"; rc=1; }
	done
	[ "$rc" = 0 ] && echo "OK: the committed panel assets match a fresh build."
	exit "$rc"
fi
ls -l "$OUT/panel.css" "$OUT"/outfit-*
