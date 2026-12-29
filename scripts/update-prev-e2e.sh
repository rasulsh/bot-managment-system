#!/usr/bin/env bash
# N-1 -> N: the release ZIP of THIS tree must be installable by the in-panel updater of the PREVIOUS release, with no manual editing of the ZIP.
#
#   bash scripts/update-prev-e2e.sh
#   bash scripts/update-prev-e2e.sh --print-prev   # only print "<version> <commit>" of the previous release (scripts/test-all.sh)
#   bash scripts/update-prev-e2e.sh --print-prev 2026.12.45   # the release before that version: for a test of what one release changed
#
# Why: the updater that is already running on a server is the one that judges the next ZIP. 2026.11.39 added a data/ folder that only
# its own updater knew; the 2026.11.38 updater on production refused the ZIP ("a file outside the expected project folders:
# data/.gitkeep"). Every other updater test installs a ZIP with the CURRENT updater, so it could not see that.
#
# What it does: takes the previous release out of git (the newest commit whose VERSION is lower than this tree's; PREV_REF overrides), installs it in a
# scratch directory with a panel login, builds the ZIP of the current tree the way GitHub does (one wrapper folder, every tracked file,
# no modes; ZIP_REF=<git ref> builds it from a commit instead of the working tree), uploads it through the PREVIOUS release's Update page
# with curl, applies it with the password, and checks the result: the new version runs, the signed-in administrator is still signed in,
# the panel's data folder was created by the new code (0700, deny .htaccess). Needs: git (full history), php, python3, curl, tar. The PHP server
# runs with upload_max_filesize = post_max_size = 32M; a ZIP over 2 MB prints a WARNING line and is no failure.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${UPDATE_PREV_E2E_PORT:-${GV_TEST_PORT:-8156}}"
command -v git >/dev/null 2>&1 || { echo "ERROR: 'git' is required." >&2; exit 2; }
cd "$ROOT" || exit 2
NEW_VERSION="$(tr -d '[:space:]' < VERSION)"
if [ "${1:-}" = --print-prev ] && [ -n "${2:-}" ]; then NEW_VERSION="$2"; fi
if [ -n "${ZIP_REF:-}" ]; then NEW_VERSION="$(git show "$ZIP_REF:VERSION" | tr -d '[:space:]')"; fi

# The previous release: the newest commit (before the ZIP's) whose VERSION is LOWER than the ZIP's (sort -V), not merely different. A
# branch that lowers its VERSION (a pull request merged before another one, 2026.12.08) still has its first, higher VERSION in its history.
# That version was never released, and "updating" from it is a downgrade, which the updater does not apply.
version_lt() { [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | sed -n 1p)" = "$1" ]; }
PREV_REF="${PREV_REF:-}"
if [ -z "$PREV_REF" ]; then
	for c in $(git log --format=%H -- VERSION); do
		v="$(git show "$c:VERSION" 2>/dev/null | tr -d '[:space:]')"
		if [ -n "$v" ] && version_lt "$v" "$NEW_VERSION"; then PREV_REF="$c"; break; fi
	done
fi
if [ "${1:-}" = --print-prev ]; then
	[ -n "$PREV_REF" ] || exit 1
	echo "$(git show "$PREV_REF:VERSION" | tr -d '[:space:]') $PREV_REF"
	exit 0
fi
for need in "$PHP_BIN" python3 curl tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
if [ -z "$PREV_REF" ]; then
	echo "ERROR: no earlier release (a VERSION lower than $NEW_VERSION) found in the git history (a shallow clone? use fetch-depth: 0), or set PREV_REF." >&2
	exit 2
fi
PREV_VERSION="$(git show "$PREV_REF:VERSION" | tr -d '[:space:]')"
echo "previous release $PREV_VERSION ($PREV_REF) -> this tree $NEW_VERSION"

WORK="$(mktemp -d)"
PID=""
cleanup() { [ -n "$PID" ] && kill "$PID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT
INST="$WORK/inst"
mkdir "$INST"
git archive "$PREV_REF" | tar -xf - -C "$INST"
# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
test_redis_port "$INST" || exit 2
PASSWORD="update-prev-e2e-pass-12345"
(cd "$INST" && printf 'admin\n%s\n%s\n' "$PASSWORD" "$PASSWORD" | "$PHP_BIN" panel/setpass.php >/dev/null 2>&1)
echo '{"mode":"monitor"}' > "$INST/guard/config.local.json"

# The ZIP GitHub would serve for this tree (scripts/release-zip.py: one wrapper folder, every tracked file, nothing filtered, no modes).
ZIP_BYTES="$(python3 "$ROOT/scripts/release-zip.py" "$ROOT" "$WORK/release.zip" "${ZIP_REF:-}")" || { echo "ERROR: the release ZIP could not be built." >&2; exit 2; }
echo "release ZIP: $ZIP_BYTES bytes"
# Over 2 MB is a soft warning, never a failure (CLAUDE.md, docs/ui-roadmap.md): the updater takes up to 30 MB (GP_UPD_MAX_ZIP) and
# production allows 30 MB uploads; only a host still on PHP's default upload_max_filesize (2M) must raise it first. test-all.sh shows
# it as its own WARNING row ("release ZIP size").
if [ "$ZIP_BYTES" -gt 2097152 ]; then
	echo "WARNING  the release ZIP is $ZIP_BYTES bytes, over 2 MB: a host on PHP's default upload_max_filesize (2M) must raise upload_max_filesize and post_max_size before it can update"
fi

# The upload limits of a host that can take any release ZIP the updater accepts (production: "Largest upload: 30.0 MB"), for this PHP
# process only. PHP's defaults (upload_max_filesize 2M) would make this test about the test machine's php.ini, not about the updater.
"$PHP_BIN" -d upload_max_filesize=32M -d post_max_size=32M -S "127.0.0.1:$PORT" -t "$INST" >"$WORK/php.log" 2>&1 &
PID=$!
URL="http://127.0.0.1:$PORT/panel/index.php"
for _ in $(seq 1 50); do curl -s -o /dev/null "$URL" 2>/dev/null && break; sleep 0.1; done
JAR="$WORK/jar"
failed=0
check() { if [ "$2" = "1" ]; then echo "PASS  $1"; else echo "FAIL  $1"; failed=$((failed + 1)); fi; }
csrf() { grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
has() { grep -q -- "$1" <<<"$2" && echo 1 || echo 0; }

# Sign in through the PREVIOUS release's login (with or without the form token, whichever that release has).
ltok="$(curl -s -c "$JAR" -b "$JAR" "$URL?r=login" | csrf)"
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "csrf=$ltok" --data-urlencode "username=admin" --data-urlencode "password=$PASSWORD" "$URL?r=login"
page="$(curl -s -c "$JAR" -b "$JAR" "$URL?r=update")"
check "the previous release ($PREV_VERSION) runs, the administrator is signed in and its Update page shows its version" "$([ "$(has "$PREV_VERSION" "$page")" = 1 ] && [ "$(has 'name="do" value="upload"' "$page")" = 1 ] && echo 1 || echo 0)"
tok="$(csrf <<<"$page")"

# Upload the ZIP as it is.
loc="$(curl -s -o /dev/null -D - -c "$JAR" -b "$JAR" -F "csrf=$tok" -F do=upload -F "zip=@$WORK/release.zip" "$URL?r=update" | tr -d '\r' | awk 'tolower($1)=="location:" {print $2}')"
plan="$(sed -n 's/.*plan=\([a-f0-9]*\).*/\1/p' <<<"$loc")"
if [ ${#plan} -ne 16 ]; then
	err="$(curl -s -c "$JAR" -b "$JAR" -L "$URL?r=update" | grep -o 'gp-flash[^<]*<[^<]*\|The ZIP[^<]*\|outside the expected[^<]*' | head -3)"
	check "the ZIP of this tree is accepted by the $PREV_VERSION updater (not staged: ${err:-no reason shown}; $loc)" 0
else
	check "the ZIP of this tree is accepted by the $PREV_VERSION updater and staged" 1
	review="$(curl -s -c "$JAR" -b "$JAR" "$URL?r=update&plan=$plan")"
	check "the review shows the new version $NEW_VERSION" "$(has "$NEW_VERSION" "$review")"
	tok="$(csrf <<<"$review")"
	resp="$(curl -s -c "$JAR" -b "$JAR" -L --data-urlencode "csrf=$tok" -d "plan=$plan" -d do=apply --data-urlencode "password=$PASSWORD" "$URL?r=update")"
	check "the $PREV_VERSION updater applies it and the new code passes the health check in a fresh request" "$(has 'passed the health check' "$resp")"
	check "the installed VERSION is $NEW_VERSION and the local settings were not touched" "$([ "$(tr -d '[:space:]' < "$INST/VERSION")" = "$NEW_VERSION" ] && [ "$(cat "$INST/guard/config.local.json")" = '{"mode":"monitor"}' ] && echo 1 || echo 0)"
	check "the ZIP carries no data/ folder (the updater of the previous release does not know it)" "$(python3 -c 'import sys,zipfile; sys.exit(1 if any(n.split("/",2)[1:2]==["data"] for n in zipfile.ZipFile(sys.argv[1]).namelist()) else 0)' "$WORK/release.zip" && echo 1 || echo 0)"
	page="$(curl -s -c "$JAR" -b "$JAR" "$URL?r=dashboard")"
	check "the first request to the NEW code: the administrator is still signed in (the dashboard, not the login page)" "$(has 'data-ov="numbers"' "$page")"
	mode() { stat -c '%a' "$1" 2>/dev/null; }
	check "the panel's data folder was created at run time: data/ and data/panel/ are 0700 and each has a deny .htaccess" "$([ "$(mode "$INST/data")" = 700 ] && [ "$(mode "$INST/data/panel")" = 700 ] && grep -q 'Require all denied' "$INST/data/.htaccess" 2>/dev/null && grep -q 'Require all denied' "$INST/data/panel/.htaccess" 2>/dev/null && echo 1 || echo 0)"
	if [ -f "$INST/panel/users.json" ] || [ -f "$INST/data/panel/users.json" ]; then
		check "the user store is where this release reads it, 0600 (migrated from panel/ when the previous release kept it there)" "$([ -f "$INST/data/panel/users.json" ] && [ "$(mode "$INST/data/panel/users.json")" = 600 ] && echo 1 || echo 0)"
	fi
	JAR2="$WORK/jar2"
	ltok="$(curl -s -c "$JAR2" -b "$JAR2" "$URL?r=login" | csrf)"
	code="$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR2" -b "$JAR2" --data-urlencode "csrf=$ltok" --data-urlencode "username=admin" --data-urlencode "password=$PASSWORD" "$URL?r=login")"
	check "a new sign-in works on the new release (303)" "$([ "$code" = 303 ] && echo 1 || echo 0)"
fi
if grep -E 'Warning|Notice|Deprecated|Fatal' "$WORK/php.log" | grep -v 'Cannot redeclare' >/dev/null 2>&1; then
	echo "FAIL  PHP reported warnings:"; grep -E 'Warning|Notice|Deprecated|Fatal' "$WORK/php.log" | sort | uniq -c | head -5; failed=$((failed + 1))
fi
if [ "$failed" -gt 0 ]; then echo "FAILED: $failed check(s)"; exit 1; fi
echo "OK: the ZIP of this tree installs with the updater of $PREV_VERSION."
