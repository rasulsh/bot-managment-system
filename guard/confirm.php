<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }

// gv_confirm_customer(): the one function the shop's own PHP calls, after the payment gateway has verified a payment ON THE SERVER
// (docs/16-ORDER-CONFIRMATION.md). A bot can request any page, the success page included; it cannot make the shop's verification succeed.
//
//     if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }
//
// It takes nothing (no order, name, phone or amount) and writes ONE line to the guard's daily log about the request that is running.
// It changes no decision: no bypass, no score, no token, no cookie, no header, no Redis. It never prints and never throws, and it does
// nothing when the guard is not in front of the request (guard.off, the command line, PHP below 8, a guard error). There is no request,
// header, cookie or URL that reaches it: only PHP code of the application can call it.
//
// The line: {"o":1,"paid":1,"ts":…,"of":<request id>,"who":…}, and for who = browser also "ip", "dev", "ua" and "uah".
//   "o":1   not a decision line, so every reader of any version of the panel and the analyzer passes over it;
//   "of"    the request's id. Not "rid": the outcome line (o:1, the HTTP status) is the one found by that name.
//   "who"   browser  the visitor's own browser: it holds the guard's token cookie, or it asks the way a browser loads a page;
//           server   anything else, above all a gateway calling back from its own servers. No address is written: never a customer;
//           staff    a signed-in shop operator (the _gvs cookie): a test order, never a customer.

// What gv_run() knows about the running request, kept by gv_emit(). The application only runs after a gv_run() path that returns, and
// every one of those writes its decision first, so what is here when the application calls is that request's. Null: no guard.
function gv_confirm_context($set = null) {
	static $ctx = null;
	if ($set !== null) { $ctx = $set; }
	return $ctx;
}

// Whose request this is (see above). Pure. $bots: the configured crawler names; gv_run() does not look for them on an exempt request,
// and a payment callback usually is one.
function gv_confirm_who(array $f, array $st, array $bots = array()) {
	if (in_array('STAFF', (array)$st['rs'], true)) { return 'staff'; }
	if ((string)$st['bot'] !== '') { return 'server'; }                  // a known crawler or a link preview is nobody's customer
	if ((string)$st['dev'] !== '') { return 'browser'; }                 // only a browser that loaded a page holds a token
	if ((string)gv_match_bot((string)$f['ua'], $bots) !== '') { return 'server'; }
	// No token (a gateway that returns the customer by a cross-site POST: SameSite=Lax cookies are not sent): a page load by a browser
	// names itself Mozilla, asks for HTML and says which languages it reads. A gateway's server-to-server call does not.
	return (strncmp((string)$f['ua'], 'Mozilla/', 8) === 0 && stripos((string)$f['accept'], 'text/html') !== false && (string)$f['al'] !== '')
		? 'browser' : 'server';
}

// The log line for one confirmed payment. Pure apart from the clock.
function gv_confirm_row(array $f, array $st, array $bots = array()) {
	$who = gv_confirm_who($f, $st, $bots);
	$row = array('o' => 1, 'paid' => 1, 'ts' => round(microtime(true), 3), 'of' => (string)($f['rid'] ?? ''), 'who' => $who);
	if ($who === 'browser') {
		$ua = (string)$f['ua'];
		$row['ip']  = (string)$f['ip'];
		$row['dev'] = (string)$st['dev'];
		$row['ua']  = gv_cut($ua, 512);
		$row['uah'] = substr(md5($ua), 0, 12);
	}
	return $row;
}

// Mark the running request as a verified payment. Call it once, after the gateway's server-side verification succeeded.
function gv_confirm_customer() {
	static $done = false;
	try {
		$ctx = gv_confirm_context();
		if ($done || $ctx === null || defined('GV_DRY_RUN')) { return; }
		$done = true;                                                  // one line per request, however often it is called
		// An application's error handler may print even a suppressed (@) warning: nothing of this call reaches it.
		set_error_handler(static function () { return true; });
		try {
			$f = $ctx['f'];
			$cfg = gv_cfg_load();
			// log_skip_ips (the operator's own network) is honoured. The other log filters are about volume and do not apply: a payment
			// callback is usually an exempt request, and log_sample.exempt must not drop one confirmation in two.
			if (gv_ip_log_skipped($f['ip'], (array)$cfg['log_skip_ips'])) { return; }
			$dir = (string)$ctx['log'];
			if ($dir === '' || (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) || !gv_log_allowed($dir, true)) { return; }
			$line = json_encode(gv_confirm_row($f, $ctx['st'], (array)$cfg['known_bots']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
			if ($line !== false) { gv_log_append(rtrim($dir, '/\\') . '/guard-' . date('Ymd') . '.jsonl', $line . "\n", $dir); }
		} finally {
			restore_error_handler();
		}
	} catch (\Throwable $e) {
		// never reaches the shop: a payment must not fail because of a log line
	}
}
