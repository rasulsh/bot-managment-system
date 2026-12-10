#!/usr/bin/env bash
# Prepare a development / test machine for scripts/test-all.sh. Run it first in every new session, before any test.
#
#   bash scripts/setup-dev.sh
#
# Idempotent: every step checks first and does nothing when its tool is already in place, so running it again is cheap.
# Installs:
#   - shellcheck and redis-server (apt-get, as root or through sudo)
#   - a Python 3.11 virtualenv with analyzer/requirements.txt (production runs Python 3.11). It lives OUTSIDE the
#     repository, in $GV_VENV (default ~/.cache/bot-guard/venv-py311), so the suites that copy the tree do not copy it;
#     scripts/test-all.sh finds it there. The requirements are reinstalled only when analyzer/requirements.txt changed.
#   - Playwright Chromium and Firefox, with the Playwright that is already installed (a different Playwright version
#     would not find its browsers), or Playwright 1.49.1 in ~/.cache/bot-guard/node when none is installed.
# Exit code: 0 when everything is in place, 1 when a step failed (each failure is listed at the end).
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CACHE="${GV_DEV_CACHE:-$HOME/.cache/bot-guard}"
VENV="${GV_VENV:-$CACHE/venv-py311}"
NODE_DIR="$CACHE/node"
FAILED=()

have() { command -v "$1" >/dev/null 2>&1; }
step() { echo; echo "== $*"; }
fail() { echo "FAIL: $*"; FAILED+=("$*"); }

SUDO=""
if [ "$(id -u)" != 0 ]; then have sudo && SUDO="sudo"; fi
APT_UPDATED=0
apt_install() {   # apt_install PACKAGE...
	have apt-get || { echo "apt-get is not available: install $* by hand"; return 1; }
	if [ "$(id -u)" != 0 ] && [ -z "$SUDO" ]; then echo "not root and no sudo: install $* by hand"; return 1; fi
	if [ "$APT_UPDATED" = 0 ]; then $SUDO apt-get update -qq >/dev/null 2>&1; APT_UPDATED=1; fi
	DEBIAN_FRONTEND=noninteractive $SUDO apt-get install -y -qq "$@" >/dev/null
}

# ---- shellcheck
step "shellcheck"
if have shellcheck; then
	echo "already installed: $(shellcheck --version | sed -n 's/^version: //p')"
elif apt_install shellcheck && have shellcheck; then
	echo "installed: $(shellcheck --version | sed -n 's/^version: //p')"
else
	fail "shellcheck could not be installed"
fi

# ---- redis-server (the self-tests and end-to-end suites start their own instances)
step "redis-server"
if have redis-server && have redis-cli; then
	echo "already installed: $(redis-server --version | sed -n 's/.*v=\([0-9.]*\).*/\1/p')"
elif apt_install redis-server && have redis-server; then
	echo "installed: $(redis-server --version | sed -n 's/.*v=\([0-9.]*\).*/\1/p')"
else
	fail "redis-server could not be installed"
fi

# ---- Python 3.11 virtualenv with the analyzer's packages
step "Python 3.11 virtualenv ($VENV)"
PY311=""
if have python3.11; then
	PY311="python3.11"
elif apt_install python3.11 python3.11-venv && have python3.11; then
	PY311="python3.11"
fi
if [ -z "$PY311" ]; then
	fail "Python 3.11 is not installed and could not be installed"
else
	if [ ! -x "$VENV/bin/python" ] || ! "$VENV/bin/python" -c 'import sys; sys.exit(0 if sys.version_info[:2] == (3, 11) else 1)' >/dev/null 2>&1; then
		rm -rf "$VENV"
		mkdir -p "$(dirname "$VENV")"
		if ! "$PY311" -m venv "$VENV" >/dev/null 2>&1; then
			apt_install python3.11-venv >/dev/null 2>&1
			"$PY311" -m venv "$VENV" || true
		fi
	fi
	if [ ! -x "$VENV/bin/python" ]; then
		fail "could not create the Python 3.11 virtualenv in $VENV"
	else
		want="$(sha256sum "$ROOT/analyzer/requirements.txt" | cut -d' ' -f1)"
		have_sum="$(cat "$VENV/.requirements.sha256" 2>/dev/null || true)"
		if [ "$want" = "$have_sum" ] && "$VENV/bin/python" -c 'import redis, numpy, sklearn, maxminddb' >/dev/null 2>&1; then
			echo "already up to date: $("$VENV/bin/python" -V), analyzer/requirements.txt installed"
		elif "$VENV/bin/python" -m pip install -q --disable-pip-version-check -r "$ROOT/analyzer/requirements.txt" \
			&& "$VENV/bin/python" -c 'import redis, numpy, sklearn, maxminddb' >/dev/null 2>&1; then
			echo "$want" > "$VENV/.requirements.sha256"
			echo "installed analyzer/requirements.txt into $("$VENV/bin/python" -V) at $VENV"
		else
			fail "pip install -r analyzer/requirements.txt failed in $VENV"
		fi
	fi
fi

# ---- Playwright with Chromium and Firefox
step "Playwright (Chromium, Firefox)"
PW_DIR=""
if have node; then
	PW_DIR="$(node -e "console.log(require('path').dirname(require.resolve('playwright/package.json')))" 2>/dev/null || true)"
	if [ -z "$PW_DIR" ] && [ -f "$NODE_DIR/node_modules/playwright/package.json" ]; then PW_DIR="$NODE_DIR/node_modules/playwright"; fi
	if [ -z "$PW_DIR" ] && have npm; then
		echo "Playwright is not installed: installing playwright@1.49.1 into $NODE_DIR"
		mkdir -p "$NODE_DIR"
		if npm install --no-save --no-audit --no-fund --silent --prefix "$NODE_DIR" playwright@1.49.1 >/dev/null 2>&1; then
			PW_DIR="$NODE_DIR/node_modules/playwright"
		fi
	fi
fi
if [ -z "$PW_DIR" ]; then
	fail "Playwright is not available (needs node and npm)"
else
	echo "Playwright $(node -e "console.log(require('$PW_DIR/package.json').version)") in $PW_DIR"
	for br in chromium firefox; do
		if NODE_PATH="$(dirname "$PW_DIR")${NODE_PATH:+:$NODE_PATH}" node -e "require('playwright')['$br'].launch().then(b => b.close()).then(() => process.exit(0), () => process.exit(1))" >/dev/null 2>&1; then
			echo "$br: already installed and starts"
			continue
		fi
		echo "$br: installing"
		deps=""
		if [ "$(id -u)" = 0 ]; then deps="--with-deps"; fi
		# shellcheck disable=SC2086  # $deps is empty or one flag
		node "$PW_DIR/cli.js" install $deps "$br" 2>&1 | tail -n 3
		if NODE_PATH="$(dirname "$PW_DIR")${NODE_PATH:+:$NODE_PATH}" node -e "require('playwright')['$br'].launch().then(b => b.close()).then(() => process.exit(0), () => process.exit(1))" >/dev/null 2>&1; then
			echo "$br: installed and starts"
		else
			fail "Playwright $br could not be installed or does not start"
		fi
	done
fi

echo
if [ "${#FAILED[@]}" -gt 0 ]; then
	echo "setup-dev: ${#FAILED[@]} step(s) failed:"
	for f in "${FAILED[@]}"; do echo "  - $f"; done
	exit 1
fi
echo "setup-dev: everything is in place. Next: bash scripts/test-all.sh"
exit 0
