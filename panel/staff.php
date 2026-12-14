<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Staff bypass (2026.12.05): the key behind the _gvs cookie that guard/integrations/opencart-staff.php sets for a signed-in shop
// operator (guard/guard.php gv_staff_*). The key lives in guard/staff.key.php, never in the overlay: no settings page, overlay backup,
// audit line or export shows it. The panel creates it when it is missing (the first panel request after an install or an update)
// and replaces it on "Rotate secret", which ends every staff cookie at once. staff.ttl is an ordinary setting (Settings -> Staff bypass).

// Write $key as the key file, atomically. True on success.
function gp_staff_key_write($key) {
	if (!is_string($key) || !preg_match('/^[0-9a-f]{64}$/', $key)) { return false; }
	$path = gv_staff_key_path();
	$tmp = $path . '.tmp' . bin2hex(random_bytes(4));
	if (@file_put_contents($tmp, gv_staff_key_text($key), LOCK_EX) === false) { @unlink($tmp); return false; }
	@chmod($tmp, 0600);
	if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
	if (function_exists('opcache_invalidate')) { @opcache_invalidate($path, true); }
	return true;
}

// Create the key when there is none (or the file is not a key). Returns 'ok' (already there), 'created' or 'failed'. Never throws.
function gp_staff_ensure() {
	try {
		if (gv_staff_key_read() !== '') { return 'ok'; }
		$path = gv_staff_key_path();
		if (is_file($path) && !is_readable($path)) { return 'failed'; }   // there, but not ours to read: never overwritten blindly
		if (!gp_staff_key_write(bin2hex(random_bytes(32)))) { return 'failed'; }
		gp_audit_append(array('event' => 'staff_key_created', 'actor' => 'system', 'key' => 'staff.secret'));
		return 'created';
	} catch (\Throwable $e) {
		return 'failed';
	}
}

// "Rotate secret": a new key; every staff cookie signed with the old one stops working. The value is never audited.
function gp_staff_rotate($actor, $ip) {
	try {
		if (!gp_staff_key_write(bin2hex(random_bytes(32)))) { return false; }
	} catch (\Throwable $e) {
		return false;
	}
	gp_audit_append(array('event' => 'staff_key_rotated', 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => 'staff.secret'));
	return true;
}

// What Settings shows: whether the bypass is configured, a short fingerprint of the key (a hash, not a part of it), the lifetime.
function gp_staff_status(array $cfg) {
	$key = gv_staff_key_read();
	$path = gv_staff_key_path();
	return array(
		'configured' => $key !== '',
		'fingerprint' => $key !== '' ? substr(hash('sha256', 'gvs-fp|' . $key), 0, 8) : '',
		'ttl' => (int)($cfg['staff']['ttl'] ?? 43200),
		'file' => $path,
		'present' => is_file($path),
		'readable' => is_file($path) && is_readable($path),
	);
}
