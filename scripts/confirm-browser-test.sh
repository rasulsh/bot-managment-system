#!/usr/bin/env bash
# gv_confirm_customer() with a real browser and a bank page on ANOTHER site: what a gateway that sends the customer back by a cross-site
# POST does to the mark, and why docs/16-ORDER-CONFIRMATION.md recommends the session flag (scripts/confirm-browser-test.js).
#
#   bash scripts/confirm-browser-test.sh [chromium|firefox]
#
# http://shop.test is a small stand-in shop (PHP sessions, a payment callback, a success page) with the guard in front of it, JS challenge
# on, so the browser earns its token cookie the normal way. http://bank.test is the gateway, on a site of its own. Both names are resolved
# inside the browser only. The payment is verified on the server (a file only the bank writes), never from what the request says.
# Runs on a copy of the tree with a private Redis. Needs php (8.0+), redis-server, node and Playwright. Touches nothing outside a temp dir.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
BROWSER="${1:-chromium}"
PORT="${CONFIRMB_PORT:-${GV_TEST_PORT:-8163}}"
BPORT="${CONFIRMB_BANK_PORT:-$((${GV_TEST_PORT:-8163} + 1))}"
RPORT="${CONFIRMB_REDIS_PORT:-$((${GV_TEST_PORT:-6403} + 10))}"

for need in "$PHP_BIN" redis-server redis-cli node tar curl; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
node -e "require('playwright')" 2>/dev/null || { echo "ERROR: playwright is not installed (run scripts/setup-dev.sh)" >&2; exit 2; }
WORK="$(mktemp -d)"
PIDS=()
cleanup() { for p in "${PIDS[@]:-}"; do [ -n "$p" ] && { kill "$p" 2>/dev/null; wait "$p" 2>/dev/null; }; done; rm -rf "$WORK"; }
trap cleanup EXIT
# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
copy_tree "$ROOT" "$WORK/tree" || { echo "ERROR: could not copy the tree" >&2; exit 2; }
mkdir -p "$WORK/logs" "$WORK/bank" "$WORK/shop" "$WORK/sessions"

cat > "$WORK/config.php" <<CFG
<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }
\$c = require '$WORK/tree/scripts/config.dev.php';
\$c['secret'] = 'confirm-browser-secret-0123456789abcdef';
\$c['redis']['port'] = $RPORT;
\$c['log_dir'] = '$WORK/logs';
\$c['holdout_pct'] = 0;
\$c['enforce'] = array('block' => false, 'challenge' => true, 'ratelimit' => false);
\$c['challenge']['pow_bits'] = 8;
\$c['limits'] = array_merge(\$c['limits'], array('device' => 100000, 'ip_ua' => 100000, 'ip' => 100000, 'device_hour' => 100000, 'device_day' => 100000, 'mint' => 100000));
return \$c;
CFG
echo '{"rules":[]}' > "$WORK/rules.json"

# The shop, shaped like OpenCart 2.0.3.1: a controller with \$this->session->data. The lines between the markers are those of the guide
# (confirm-browser-test.js checks that docs/16-ORDER-CONFIRMATION.md holds them word for word).
cat > "$WORK/shop/index.php" <<'PHP'
<?php
class Shop {
	public $session;
	private $work;
	public function __construct($work) {
		$this->work = $work;
		// How the shop sets its session cookie: as OpenCart 2.0 does (no SameSite), or a hardened php.ini (Lax).
		$same = trim((string)@file_get_contents("$work/samesite"));
		session_start($same === '' ? array() : array('cookie_samesite' => $same));
		$this->session = new stdClass();
		$this->session->data = &$_SESSION;
	}
	private function page($title, $body = '') { echo '<!doctype html><title>', $title, '</title><h1>', $title, '</h1>', $body, "\n"; }
	private function redirect($route) { header('Location: /index.php?route=' . $route, true, 302); }
	private function verified($ref) {                                   // the server-side verification, true only the first time
		return $ref !== '' && @rename("$this->work/bank/$ref.paid", "$this->work/bank/$ref.used");
	}
	public function checkout() {
		$this->session->data['order_id'] = 7;
		$this->page('Checkout', '<p id="sid">' . session_id() . '</p>');
	}
	public function callback() {
		$ref = preg_replace('/[^a-z0-9]/i', '', (string)($_POST['authority'] ?? ($_GET['authority'] ?? '')));
		file_put_contents("$this->work/callback.json", json_encode(array('m' => $_SERVER['REQUEST_METHOD'], 'gv' => isset($_COOKIE['_gv']), 'sid' => session_id())));
		if (!$this->verified($ref)) { $this->redirect('checkout/failure'); return; }
		if (trim((string)file_get_contents("$this->work/way")) === 'direct') {
			// guide: direct
			if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }
		} else {
			// guide: callback
			$this->session->data['gv_paid'] = true;
		}
		$this->redirect('checkout/success');
	}
	public function success() {
		// guide: success
		if (!empty($this->session->data['gv_paid'])) {
			unset($this->session->data['gv_paid']);
			if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }
		}
		// guide: end
		unset($this->session->data['order_id']);
		$this->page('Your order has been placed!');
	}
	public function failure() { $this->page('Payment failed'); }
	public function home() { $this->page('Shop'); }
}
$shop = new Shop(getenv('SHOP_WORK'));
$routes = array('checkout/checkout' => 'checkout', 'payment/mygw/callback' => 'callback', 'checkout/success' => 'success', 'checkout/failure' => 'failure');
$shop->{$routes[(string)($_GET['route'] ?? '')] ?? 'home'}();
PHP

if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then echo "ERROR: something already answers on port $RPORT (set CONFIRMB_REDIS_PORT)" >&2; exit 2; fi
redis-server --port "$RPORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
PIDS+=($!)
SHOP_WORK="$WORK" GV_RULES="$WORK/rules.json" GV_CONFIG="$WORK/config.php" "$PHP_BIN" -d opcache.enable=0 -d display_errors=1 -d error_reporting=-1 -d log_errors=1 \
	-d "session.save_path=$WORK/sessions" -d "auto_prepend_file=$WORK/tree/prepend.php" -S "127.0.0.1:$PORT" -t "$WORK/shop" >"$WORK/php.log" 2>&1 &
PIDS+=($!)
up=0
for _ in $(seq 1 50); do if curl -s -o /dev/null "http://127.0.0.1:$PORT/up" 2>/dev/null && redis-cli -p "$RPORT" ping >/dev/null 2>&1; then up=1; break; fi; sleep 0.1; done
[ "$up" = 1 ] || { echo "ERROR: the test server or Redis did not start (ports $PORT, $RPORT)" >&2; exit 2; }

rc=0
node "$ROOT/scripts/confirm-browser-test.js" "$BROWSER" "$PORT" "$BPORT" "$WORK" "$ROOT/docs/16-ORDER-CONFIRMATION.md" || rc=1
if grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK/php.log" >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems:"; grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK/php.log" | sort | uniq -c | head -10
	rc=1
fi
exit $rc
