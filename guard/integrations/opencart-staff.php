<?php
// Bot Guard: staff bypass for OpenCart (2026.12.05). Docs: docs/04-CMS-INTEGRATION.md, "Staff bypass".
// Lives under guard/ (denied to the web by guard/.htaccess, and a folder every installed updater accepts).
//
// Included by the OpenCart ADMIN (admin/controller/common/header.php) for a signed-in user, it sets the cookie
//
//     _gvs = <user id>|<expiry>|<HMAC-SHA256 of "gvs1|<user id>|<expiry>">     Path=/; Secure; HttpOnly; SameSite=Lax
//
// With it the guard lets that browser through the storefront untouched (no score, browser check, CAPTCHA or rate limit; logged
// with the reason STAFF). The key is the one the panel keeps in guard/staff.key.php ("Rotate secret" in Settings changes it and
// ends every staff cookie); the lifetime is staff.ttl from guard/config.local.json (default 43200 s = 12 hours).
//
// Standalone on purpose: no OpenCart class and no Bot Guard code is loaded, and it parses on the old PHP versions an OpenCart
// 2.0.3.1 admin may run on (5.4 and later). It fails silently: when the key or the settings cannot be read, or headers were already
// sent, nothing is set and the admin page renders as always. Keep the format in step with gv_staff_* in guard/guard.php.

if (!function_exists('gv_staff_mark')) {

	// The key from guard/staff.key.php, or '' (no key: the bypass is off).
	function gv_staff_read_key() {
		$path = getenv('GV_STAFF_KEY');
		if (!is_string($path) || $path === '') { $path = dirname(dirname(__FILE__)) . '/staff.key.php'; }
		if (!@is_file($path)) { return ''; }
		$raw = @file_get_contents($path, false, null, 0, 257);
		if (!is_string($raw) || !preg_match('/^<\?php exit; \?>\s*([0-9a-f]{64})\s*$/', $raw, $m)) { return ''; }
		return $m[1];
	}

	// staff.ttl from the panel's settings file, or the default of 43200 seconds (12 hours). Range 300 to 604800, as in the panel.
	function gv_staff_read_ttl() {
		$ttl = 43200;
		$path = getenv('GV_OVERLAY');
		if (!is_string($path) || $path === '') { $path = dirname(dirname(__FILE__)) . '/config.local.json'; }
		if (@is_file($path)) {
			$raw = @file_get_contents($path, false, null, 0, 262144);
			$data = is_string($raw) ? @json_decode($raw, true) : null;
			if (is_array($data) && isset($data['staff.ttl']) && is_int($data['staff.ttl']) && $data['staff.ttl'] >= 300 && $data['staff.ttl'] <= 604800) {
				$ttl = $data['staff.ttl'];
			}
		}
		return $ttl;
	}

	// The Set-Cookie header line for one user, or '' when it cannot be made. Pure.
	function gv_staff_cookie_header($userId, $key, $ttl, $now) {
		$uid = (int)$userId;
		$ttl = (int)$ttl;
		if ($uid < 1 || !is_string($key) || !preg_match('/^[0-9a-f]{64}$/', $key) || $ttl < 1) { return ''; }
		$exp = (int)$now + $ttl;
		$sig = hash_hmac('sha256', 'gvs1|' . $uid . '|' . $exp, $key);
		return 'Set-Cookie: _gvs=' . $uid . '|' . $exp . '|' . $sig . '; Expires=' . gmdate('D, d M Y H:i:s', $exp) . ' GMT; Max-Age=' . $ttl
			. '; Path=/; Secure; HttpOnly; SameSite=Lax';
	}

	// Mark this browser as staff. Call it for a signed-in admin user only. Returns true when the cookie was sent; never throws.
	// When output has already started (headers_sent()), it returns false at once: no header() / setcookie() call, so no
	// "Cannot modify header information" warning, and no cookie.
	function gv_staff_mark($userId) {
		if (headers_sent()) { return false; }
		try {
			$line = gv_staff_cookie_header($userId, gv_staff_read_key(), gv_staff_read_ttl(), time());
			if ($line === '') { return false; }
			header($line, false);              // a raw header: setcookie() has no SameSite before PHP 7.3
			return true;
		} catch (\Throwable $e) {
			return false;
		} catch (\Exception $e) {
			return false;
		}
	}
}
