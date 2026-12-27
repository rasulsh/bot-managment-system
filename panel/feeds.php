<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

require_once __DIR__ . '/iplists.php';

// IP range feeds: a provider's list of IPv4 ranges, fetched from an HTTPS URL, kept in step with ONE destination.
//
//   destination "allow"  the feed owns one IP list (feed-<id>, type allow); an update replaces that list's entries
//   destination "cdn"    the ranges join the trusted CDN / proxy ranges: written to the overlay key cdn_ranges_feed, which the guard
//                        merges with the manually typed cdn_ranges (a feed never touches those)
//   destination "bot"    a crawler operator's published range list (OpenAI, Perplexity, Anthropic): written to
//                        lists/botrange-<hash of the URL>.txt (gv_bot_range_file), which the guard reads to verify the known bots whose
//                        bot_ranges entry names that URL. It allows nothing by itself: a matching User-Agent is still required. A host
//                        that cannot reach the operator pastes or uploads the list instead (gp_feed_manual; an "allow" feed too since
//                        2026.12.37). (2026.12.10)
//
//   lists/feeds.json        the feeds (settings + the state of the last run), written only here (temp file + rename, under a lock)
//   lists/feed-<id>.txt     a cdn feed's applied entries (an allow feed's entries are its list's source file)
//   lists/.feedhold-<id>.txt  a fetch that was HELD (it would remove more than half of the entries) until an admin confirms it
//
// Semantics (README Part 2, "IP feeds"): IPv4 only (IPv6 is dropped and counted); a failure keeps the last good entries; a fetch that
// removes more than 50 % is held; the compile caps of the IP lists apply (an allow entry wider than /16 is "held by the cap" until an
// admin accepts it for this feed); 0.0.0.0/0 is always dropped. Nothing here touches a manual list.

define('GP_FEED_MAX', 20);
define('GP_FEED_MAX_BYTES', 5242880);       // the largest body that is read
define('GP_FEED_OVERHEAD', 65536);         // read on top of that at most: the headers and what chunks add
define('GP_FEED_MAX_REDIRECTS', 3);
define('GP_FEED_CONNECT_TIMEOUT', 8);
define('GP_FEED_TOTAL_TIMEOUT', 25);
define('GP_FEED_SHRINK', 0.5);              // a fetch that removes MORE than this share of the current entries is held
define('GP_FEED_CDN_MAX', 100);             // the cidrs4 limit of cdn_ranges_feed (guard/guard.php)
define('GP_FEED_FAIL_ALERT', 2);            // consecutive failures before the dashboard says so
define('GP_FEED_FORMATS', 'auto,text,google,json');
define('GP_FEED_BOT_MAX', 2000);            // the most ranges one crawler range list may hold
define('GP_FEED_BOT_MIN_PREFIX', 16);       // a crawler range wider than /16 is held by the cap (no operator publishes one)
define('GP_FEED_DESTS', 'allow,cdn,bot');
define('GP_FEED_SCHEDULES', 'manual,daily,weekly,monthly');
define('GP_FEED_RETRY', 72000);             // 20 hours: a daily feed, and any feed whose last fetch failed (a little under a day: cron drifts)

// ---------------------------------------------------------------- paths and the presets

function gp_feeds_path() { return gp_ipl_dir() . '/feeds.json'; }
function gp_feed_src_path($id) { return gp_ipl_dir() . '/feed-' . $id . '.txt'; }
function gp_feed_hold_path($id) { return gp_ipl_dir() . '/.feedhold-' . $id . '.txt'; }
function gp_feed_list_id($id) { return 'feed-' . $id; }

// The URL of every preset, in this one list (2026.12.14): when an operator moves its list, this is the only line to change. Each was
// checked against the operator's own documentation on 2026-12-19: Google moved its crawler ranges from /static/search/apis/ipranges/
// (now a 404) to /static/crawling/ipranges/, and UptimeRobot publishes its list on cdn.uptimerobot.com (its locations page). Only
// https. The six crawler range lists are the URLs of the guard's bot_ranges defaults (guard/guard.php, guard/config.php): the range
// file the guard reads is named after the URL, so a change here is a change there too (the panel self-test compares them).
// A preset only fills the form of a NEW list: a list added before keeps the URL it was saved with.
define('GP_FEED_PRESET_URLS', array(
	'google'             => 'https://developers.google.com/static/crawling/ipranges/common-crawlers.json',
	'uptimerobot'        => 'https://cdn.uptimerobot.com/api/IPv4.txt',
	'arvancloud'         => 'https://www.arvancloud.ir/en/ips.txt',
	'cloudflare'         => 'https://www.cloudflare.com/ips-v4',
	'torob'              => 'https://crawler.torob.com/ips-v4.json',
	'ai-claude'          => 'https://claude.com/crawling/bots.json',
	'ai-gptbot'          => 'https://openai.com/gptbot.json',
	'ai-oai-searchbot'   => 'https://openai.com/searchbot.json',
	'ai-chatgpt-user'    => 'https://openai.com/chatgpt-user.json',
	'ai-perplexitybot'   => 'https://www.perplexity.ai/perplexitybot.json',
	'ai-perplexity-user' => 'https://www.perplexity.ai/perplexity-user.json',
));

// The five example feeds with the destination that is right for each. CDN ranges belong in cdn_ranges, never in an allow list.
// Torob (a price comparison site; its JSON is {"ipv4": ["<CIDR>", ...]}) answers only from inside Iran: a server elsewhere pastes or
// uploads the list (gp_feed_manual). (2026.12.37)
function gp_feed_presets() {
	$u = GP_FEED_PRESET_URLS;
	return array(
		'google' => array('name' => 'Google common crawlers', 'url' => $u['google'], 'format' => 'google', 'dest' => 'allow'),
		'uptimerobot' => array('name' => 'UptimeRobot', 'url' => $u['uptimerobot'], 'format' => 'text', 'dest' => 'allow'),
		'arvancloud' => array('name' => 'ArvanCloud', 'url' => $u['arvancloud'], 'format' => 'text', 'dest' => 'cdn'),
		'cloudflare' => array('name' => 'Cloudflare', 'url' => $u['cloudflare'], 'format' => 'text', 'dest' => 'cdn'),
		'torob' => array('name' => 'Torob', 'url' => $u['torob'], 'format' => 'json', 'dest' => 'allow', 'schedule' => 'weekly'),
	) + gp_feed_bot_presets();
}

// The crawler range lists the operators publish (destination "bot"; the URLs are the defaults of the guard's bot_ranges).
function gp_feed_bot_presets() {
	$u = GP_FEED_PRESET_URLS;
	return array(
		'ai-claude' => array('name' => 'Anthropic (ClaudeBot, Claude-SearchBot, Claude-User)', 'url' => $u['ai-claude'], 'format' => 'google', 'dest' => 'bot'),
		'ai-gptbot' => array('name' => 'OpenAI GPTBot', 'url' => $u['ai-gptbot'], 'format' => 'google', 'dest' => 'bot'),
		'ai-oai-searchbot' => array('name' => 'OpenAI OAI-SearchBot', 'url' => $u['ai-oai-searchbot'], 'format' => 'google', 'dest' => 'bot'),
		'ai-chatgpt-user' => array('name' => 'OpenAI ChatGPT-User', 'url' => $u['ai-chatgpt-user'], 'format' => 'google', 'dest' => 'bot'),
		'ai-perplexitybot' => array('name' => 'Perplexity PerplexityBot', 'url' => $u['ai-perplexitybot'], 'format' => 'google', 'dest' => 'bot'),
		'ai-perplexity-user' => array('name' => 'Perplexity Perplexity-User', 'url' => $u['ai-perplexity-user'], 'format' => 'google', 'dest' => 'bot'),
	);
}

// A crawler range file: read (canonical lines, the header skipped) and write (header with the IPv6 count, then one range per line).
function gp_feed_bot_read($url) {
	return array_values(array_filter(gp_feed_read_lines(gv_bot_range_file($url)), function ($l) { return $l[0] !== '#'; }));
}
function gp_feed_bot_write($url, array $lines, $v6) {
	$path = gv_bot_range_file($url);
	if (!gp_ipl_ensure_dir()) { return false; }
	$tmp = $path . '.tmp' . getmypid();
	if (@file_put_contents($tmp, '#gv-botrange v1 v6=' . (int)$v6 . "\n" . ($lines ? implode("\n", $lines) . "\n" : ''), LOCK_EX) === false || !@rename($tmp, $path)) { @unlink($tmp); return false; }
	@chmod($path, 0640);           // like the other list files the guard reads
	return true;
}
function gp_feed_bot_ok($text) { return preg_match('/^(\d+\.\d+\.\d+\.\d+)\/(\d+)$/', $text, $m) ? (int)$m[2] >= GP_FEED_BOT_MIN_PREFIX : true; }

// Whether a feed's URL host looks like a CDN the site may sit behind (a warning on an ALLOW destination; never a refusal).
function gp_feed_cdn_host($url) {
	$h = strtolower((string)parse_url((string)$url, PHP_URL_HOST));
	foreach (array('cloudflare.com', 'arvancloud.ir', 'arvancloud.com', 'fastly.com', 'akamai', 'cloudfront', 'stackpath', 'bunny.net', 'imperva', 'incapsula', 'sucuri') as $n) {
		if ($h !== '' && strpos($h, $n) !== false) { return true; }
	}
	return false;
}

// ---------------------------------------------------------------- records (feeds.json)

function gp_feed_blank() {
	return array('id' => '', 'name' => '', 'url' => '', 'format' => 'auto', 'dest' => 'allow', 'mode' => 'monitor', 'enabled' => true, 'schedule' => 'daily',
		'note' => '', 'force' => false, 'created_by' => '', 'created_at' => 0, 'st' => gp_feed_blank_state());
}

function gp_feed_blank_state() {
	return array('last_run' => 0, 'last_ok' => 0, 'fail_streak' => 0, 'error' => '', 'http' => 0, 'bytes' => 0, 'ms' => 0, 'format' => '', 'found' => 0, 'v6' => 0,
		'invalid' => 0, 'dropped_all' => 0, 'added' => 0, 'removed' => 0, 'unchanged' => 0, 'applied' => 0, 'held' => '', 'held_n' => 0, 'held_removed' => 0, 'cap_held' => 0, 'cap_samples' => array(), 'redirects' => 0,
		// Destinations bot (2026.12.10) and allow (2026.12.37): where the entries in force came from (download | manual), and the counts of a
		// pasted / uploaded list waiting for Apply (held 'manual'). held_cap: how many of them the compile cap would keep out (allow only).
		'src' => '', 'held_added' => 0, 'held_unchanged' => 0, 'held_v6' => 0, 'held_invalid' => 0, 'held_cap' => 0);
}

// The URL of a feed: https only, a host, no credentials, a sane length. Returns '' when fine, else an error code.
function gp_feed_url_check($url) {
	if (!is_string($url) || $url === '' || strlen($url) > 500 || preg_match('/[\s\x00-\x1F\x7F]/', $url)) { return 'url'; }
	$p = parse_url($url);
	if (!is_array($p) || !isset($p['scheme'], $p['host'])) { return 'url'; }
	if (strtolower($p['scheme']) !== 'https') { return 'scheme'; }
	if (isset($p['user']) || isset($p['pass'])) { return 'url'; }
	if (isset($p['port']) && ((int)$p['port'] < 1 || (int)$p['port'] > 65535)) { return 'url'; }
	return '';
}

// Validate one record. Returns array(true, clean) or array(false, field => code).
function gp_feed_validate($f) {
	$err = array();
	$id = isset($f['id']) && is_string($f['id']) ? $f['id'] : '';
	if (!preg_match('/^[a-z0-9][a-z0-9-]{0,18}$/', $id)) { return array(false, array('name' => 'bad_id')); }
	$name = isset($f['name']) && is_string($f['name']) ? trim($f['name']) : '';
	if ($name === '' || gp_ipl_len($name) > 60 || !preg_match('//u', $name) || preg_match('/[\x00-\x1F\x7F]/', $name)) { $err['name'] = 'bad_name'; }
	$url = isset($f['url']) && is_string($f['url']) ? trim($f['url']) : '';
	if (($c = gp_feed_url_check($url)) !== '') { $err['url'] = $c; }
	$format = isset($f['format']) && is_string($f['format']) ? $f['format'] : 'auto';
	if (!in_array($format, explode(',', GP_FEED_FORMATS), true)) { $err['format'] = 'bad_format'; }
	$dest = isset($f['dest']) && is_string($f['dest']) ? $f['dest'] : '';
	if (!in_array($dest, explode(',', GP_FEED_DESTS), true)) { $err['dest'] = 'bad_dest'; }
	$mode = isset($f['mode']) && is_string($f['mode']) ? $f['mode'] : 'monitor';
	if (!in_array($mode, array('enforce', 'monitor'), true)) { $err['mode'] = 'bad_mode'; }
	$sched = isset($f['schedule']) && is_string($f['schedule']) ? $f['schedule'] : 'manual';
	if (!in_array($sched, explode(',', GP_FEED_SCHEDULES), true)) { $err['schedule'] = 'bad_schedule'; }
	$note = isset($f['note']) && is_string($f['note']) ? trim($f['note']) : '';
	if (gp_ipl_len($note) > 200 || !preg_match('//u', $note) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $note)) { $err['note'] = 'bad_note'; }
	if ($err) { return array(false, $err); }
	$st = gp_feed_blank_state();
	if (isset($f['st']) && is_array($f['st'])) {
		foreach ($st as $k => $def) {
			if (!array_key_exists($k, $f['st'])) { continue; }
			$v = $f['st'][$k];
			if (is_int($def)) { $st[$k] = max(0, (int)$v); }
			elseif (is_string($def)) { $st[$k] = substr((string)(is_scalar($v) ? $v : ''), 0, 300); }
			elseif (is_array($def)) { $st[$k] = is_array($v) ? array_slice(array_values($v), 0, GP_IPL_SAMPLES) : array(); }
		}
	}
	return array(true, array('id' => $id, 'name' => $name, 'url' => $url, 'format' => $format, 'dest' => $dest, 'mode' => $mode, 'enabled' => !empty($f['enabled']),
		'schedule' => $sched, 'note' => $note, 'force' => !empty($f['force']),
		'created_by' => isset($f['created_by']) && is_string($f['created_by']) ? substr($f['created_by'], 0, 64) : '',
		'created_at' => isset($f['created_at']) ? (int)$f['created_at'] : 0, 'st' => $st));
}

// The feeds file as the panel sees it. state: missing | ok | invalid.
function gp_feeds_state() {
	$out = array('state' => 'missing', 'feeds' => array());
	$path = gp_feeds_path();
	if (!is_file($path)) { return $out; }
	$raw = @file_get_contents($path);
	if ($raw === false || trim($raw) === '') { $out['state'] = 'ok'; return $out; }
	$d = json_decode($raw, true);
	if (!is_array($d) || !isset($d['feeds']) || !is_array($d['feeds'])) { $out['state'] = 'invalid'; return $out; }
	$out['state'] = 'ok';
	foreach ($d['feeds'] as $f) {
		$v = gp_feed_validate($f);
		if ($v[0]) { $out['feeds'][] = $v[1]; } else { $out['state'] = 'invalid'; }
	}
	return $out;
}

function gp_feed_find(array $feeds, $id) {
	foreach ($feeds as $f) { if ($f['id'] === $id) { return $f; } }
	return null;
}

// Read-modify-write of feeds.json under one lock. $fn(feeds) returns the new feeds or a string error key.
function gp_feeds_update($fn) {
	if (!gp_ipl_ensure_dir()) { return array(false, 'write_failed'); }
	$lock = @fopen(gp_ipl_dir() . '/.feeds.lock', 'c');
	if ($lock) { @flock($lock, LOCK_EX); }
	try {
		$st = gp_feeds_state();
		if ($st['state'] === 'invalid') { return array(false, 'feed_file_invalid'); }
		$new = $fn($st['feeds']);
		if (is_string($new)) { return array(false, $new); }
		$json = json_encode(array('v' => 1, 'feeds' => array_values($new)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
		if ($json === false) { return array(false, 'write_failed'); }
		$path = gp_feeds_path();
		$tmp = $path . '.tmp' . getmypid();
		if (@file_put_contents($tmp, $json, LOCK_EX) === false) { return array(false, 'write_failed'); }
		@chmod($tmp, 0640);
		if (!@rename($tmp, $path)) { @unlink($tmp); return array(false, 'write_failed'); }
		return array(true, '');
	} finally {
		if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
	}
}

// The feed that owns a list id (an allow feed's list), or null. Lists a feed owns are not edited from the lists table.
function gp_feed_owner($list_id) {
	foreach (gp_feeds_state()['feeds'] as $f) {
		if ($f['dest'] === 'allow' && gp_feed_list_id($f['id']) === $list_id) { return $f; }
	}
	return null;
}

function gp_feed_audit($actor, $ip, $id, $old, $new) { gp_ipl_audit($actor, $ip, 'feed:' . $id, $old, $new); }

// ---------------------------------------------------------------- fetching (HTTPS, SSRF-guarded)

// Whether an address is one a feed may be fetched from: a public unicast address. Private, loopback, link-local, carrier-grade NAT,
// documentation, benchmarking, multicast and reserved space are refused, for IPv4 and IPv6 (and IPv4-mapped IPv6).
function gp_feed_ip_public($ip) {
	$bin = @inet_pton((string)$ip);
	if ($bin === false) { return false; }
	if (strlen($bin) === 16) {
		if (strncmp($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) === 0) { return gp_feed_ip_public(inet_ntop(substr($bin, 12))); }
		$b0 = ord($bin[0]); $b1 = ord($bin[1]);
		if ($bin === str_repeat("\0", 16) || $bin === str_repeat("\0", 15) . "\x01") { return false; }      // :: and ::1
		if (($b0 & 0xFE) === 0xFC || $b0 === 0xFF || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80)) { return false; }   // fc00::/7, ff00::/8, fe80::/10
		if ($b0 === 0x20 && $b1 === 0x01 && ord($bin[2]) === 0x0D && ord($bin[3]) === 0xB8) { return false; }       // 2001:db8::/32
		if ($b0 === 0x20 && $b1 === 0x02) { return false; }                                                         // 6to4
		return ($b0 & 0xE0) === 0x20;                                                                               // 2000::/3 global unicast only
	}
	$a = ord($bin[0]); $b = ord($bin[1]); $c = ord($bin[2]);
	if ($a === 0 || $a === 10 || $a === 127 || $a >= 224) { return false; }
	if ($a === 100 && ($b & 0xC0) === 64) { return false; }                      // 100.64.0.0/10
	if ($a === 169 && $b === 254) { return false; }
	if ($a === 172 && ($b & 0xF0) === 16) { return false; }
	if ($a === 192 && $b === 168) { return false; }
	if ($a === 192 && $b === 0 && ($c === 0 || $c === 2)) { return false; }     // 192.0.0.0/24, 192.0.2.0/24
	if ($a === 198 && ($b === 18 || $b === 19)) { return false; }               // 198.18.0.0/15
	if (($a === 198 && $b === 51 && $c === 100) || ($a === 203 && $b === 0 && $c === 113)) { return false; }
	return true;
}

// The addresses of a host. A hook ($GLOBALS['gp_feed_resolver']) lets the tests run without a network.
function gp_feed_resolve($host) {
	if (isset($GLOBALS['gp_feed_resolver']) && is_callable($GLOBALS['gp_feed_resolver'])) { return (array)call_user_func($GLOBALS['gp_feed_resolver'], $host); }
	if (filter_var($host, FILTER_VALIDATE_IP) !== false) { return array($host); }
	$out = array();
	$a = @gethostbynamel($host);
	if (is_array($a)) { $out = $a; }
	if (function_exists('dns_get_record')) {
		$aaaa = @dns_get_record($host, DNS_AAAA);
		if (is_array($aaaa)) { foreach ($aaaa as $r) { if (isset($r['ipv6'])) { $out[] = $r['ipv6']; } } }
	}
	return array_values(array_unique($out));
}

// The body of an HTTP/1.1 answer, read piece by piece. $s: array(mode ('chunked' | 'length' | 'close'), left (bytes still to come of the chunk or
// of the whole body), buf (raw bytes not used yet), body, step (chunked: 'size' | 'data' | 'crlf' | 'trailer')). Returns '' (more is needed), 'done', 'broken'
// (not what the standard allows: RFC 9112, section 7.1) or 'too_big' (the decoded body is over $max bytes).
function gp_feed_body_add(array &$s, $raw, $max) {
	if ($s['mode'] !== 'chunked') {
		$s['body'] .= $s['mode'] === 'length' ? substr($raw, 0, max(0, $s['left'] - strlen($s['body']))) : $raw;
		if (strlen($s['body']) > $max) { return 'too_big'; }
		return $s['mode'] === 'length' && strlen($s['body']) >= $s['left'] ? 'done' : '';
	}
	$s['buf'] .= $raw;
	$at = 0;                                          // how much of buf is used up
	$end = '';
	while ($end === '') {
		if ($s['step'] === 'data') {
			$part = substr($s['buf'], $at, $s['left']);
			$at += strlen($part); $s['left'] -= strlen($part); $s['body'] .= $part;
			if ($s['left'] > 0) { break; }
			$s['step'] = 'crlf';
		}
		if ($s['step'] === 'crlf') {
			if (strlen($s['buf']) - $at < 2) { break; }
			if (substr($s['buf'], $at, 2) !== "\r\n") { $end = 'broken'; break; }
			$at += 2; $s['step'] = 'size';
		}
		$eol = strpos($s['buf'], "\r\n", $at);
		if ($eol === false) { if (strlen($s['buf']) - $at > 8192) { $end = 'broken'; } break; }
		$line = substr($s['buf'], $at, $eol - $at);
		$at = $eol + 2;
		if ($s['step'] === 'trailer') {                   // header lines after the last chunk; they are read and not used
			if ($line === '') { $end = 'done'; } elseif (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+:/', $line)) { $end = 'broken'; }
			continue;
		}
		if (!preg_match('/^([0-9A-Fa-f]+)[ \t]*(;.*)?$/D', $line, $m)) { $end = 'broken'; break; }      // ";name=value": a chunk extension, ignored
		$hex = ltrim($m[1], '0');
		if ($hex === '') { $s['step'] = 'trailer'; continue; }
		if (strlen($hex) > 7 || strlen($s['body']) + hexdec($hex) > $max) { $end = 'too_big'; break; }
		$s['left'] = (int)hexdec($hex); $s['step'] = 'data';
	}
	$s['buf'] = (string)substr($s['buf'], $at);
	return $end;
}

// How the body of an answer is delimited, from its header lines: the state gp_feed_body_add starts with, or null when the headers contradict
// themselves or name a coding that was not asked for.
function gp_feed_body_start($head) {
	$s = array('mode' => 'close', 'left' => 0, 'buf' => '', 'body' => '', 'step' => 'size');
	$of = function ($name) use ($head) { return preg_match_all('/^' . $name . ':[ \t]*(.*?)[ \t]*\r?$/mi', $head, $m) ? strtolower(implode(',', $m[1])) : null; };
	if (!in_array((string)$of('Content-Encoding'), array('', 'identity'), true)) { return null; }
	$te = $of('Transfer-Encoding');
	if ($te !== null) { $s['mode'] = 'chunked'; return $te === 'chunked' ? $s : null; }
	$len = $of('Content-Length');
	if ($len === null) { return $s; }
	$len = array_values(array_unique(array_map('trim', explode(',', $len))));
	if (count($len) !== 1 || !preg_match('/^\d{1,18}$/D', $len[0])) { return null; }
	$s['mode'] = 'length'; $s['left'] = (int)$len[0];
	return $s;
}

// One HTTPS GET to a pinned address (the address that passed the check is the one connected to: no second DNS lookup to rebind), over
// HTTP/1.1 (2026.12.38: a server may refuse HTTP/1.0 with 426, crawler.torob.com does), one request per connection, no compression. Returns
// array(status, location, body, error). The body is given only when all of it is there: a chunked body without its end, one shorter than its
// Content-Length and one that breaks the rules are the error 'broken', never a shorter list. Only a server that sends neither can end early
// without it being noticed; HTTP has no sign for that. The decoded body may have $max bytes; everything that is read, $max plus GP_FEED_OVERHEAD.
function gp_feed_transport($ip, $port, $host, $path, $max, $deadline) {
	if (isset($GLOBALS['gp_feed_transport']) && is_callable($GLOBALS['gp_feed_transport'])) { return call_user_func($GLOBALS['gp_feed_transport'], $ip, $port, $host, $path, $max, $deadline); }
	$ctx = stream_context_create(array('ssl' => array('peer_name' => $host, 'SNI_enabled' => true, 'SNI_server_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false)));
	$target = (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip) . ':' . (int)$port;
	$errno = 0; $errstr = '';
	$why = '';                                               // a refused certificate is only in the warnings, and not in the last one
	set_error_handler(function ($no, $text) use (&$why) { $why .= $text . "\n"; return true; });
	try { $fp = stream_socket_client('ssl://' . $target, $errno, $errstr, GP_FEED_CONNECT_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx); }
	finally { restore_error_handler(); }
	if (!$fp) {
		return array(0, '', '', preg_match('/certificate|SSL operation|peer name|Peer cert/i', $errstr . ' ' . $why) ? 'tls' : 'connect');
	}
	$ver = defined('GP_VERSION_STRING') ? GP_VERSION_STRING : (function_exists('gp_upd_version') ? gp_upd_version() : '');
	$req = "GET " . $path . " HTTP/1.1\r\nHost: " . $host . ($port != 443 ? ':' . (int)$port : '') . "\r\nUser-Agent: BotGuard-IP-feed/" . ($ver !== '' ? $ver : '1') . " (+admin panel; IPv4 range fetch)\r\nAccept: */*\r\nAccept-Encoding: identity\r\nConnection: close\r\n\r\n";
	if (@fwrite($fp, $req) === false) { fclose($fp); return array(0, '', '', 'connect'); }
	$head = ''; $status = 0; $loc = ''; $body = null; $read = 0;
	$end = '';
	while ($end === '') {
		$left = $deadline - microtime(true);
		if ($left <= 0) { $end = 'timeout'; break; }
		stream_set_timeout($fp, (int)min(GP_FEED_CONNECT_TIMEOUT, $left), (int)(fmod(min(GP_FEED_CONNECT_TIMEOUT, $left), 1) * 1000000));
		$chunk = @fread($fp, 65536);
		if ($chunk === false || $chunk === '') {
			if (!empty(stream_get_meta_data($fp)['timed_out'])) { $end = 'timeout'; }
			elseif ($chunk === false || feof($fp)) { $end = $body === null ? 'connect' : ($body['mode'] === 'close' ? 'done' : 'broken'); }
			else { usleep(5000); }
			continue;
		}
		$read += strlen($chunk);
		if ($read > $max + GP_FEED_OVERHEAD) { $end = 'too_big'; break; }
		if ($body === null) {
			$head .= $chunk;
			while (($cut = strpos($head, "\r\n\r\n")) !== false) {
				if (!preg_match('#^HTTP/1\.\d (\d{3})(?: |\r|$)#', $head, $m)) { $end = 'connect'; break; }
				$chunk = substr($head, $cut + 4); $head = substr($head, 0, $cut);
				if ($m[1][0] !== '1' || $m[1] === '101') { $status = (int)$m[1]; break; }
				$head = $chunk;                               // 100 Continue, 103 Early Hints: the answer itself is still to come
			}
			if ($status === 0) { if ($end === '' && strlen($head) > 16384) { $end = 'too_big'; } continue; }
			$loc = preg_match('/^Location:\s*(\S+)/mi', $head, $lm) ? $lm[1] : '';
			if ($status !== 200) { $end = 'done'; break; }        // a redirect or an error: its body says nothing
			$body = gp_feed_body_start($head);
			if ($body === null) { $end = 'broken'; break; }
			if ($body['mode'] === 'length' && $body['left'] > $max) { $end = 'too_big'; break; }
		}
		$end = gp_feed_body_add($body, $chunk, $max);
	}
	fclose($fp);
	return $end === 'done' ? array($status, $loc, $body === null ? '' : $body['body'], '') : array($status, $loc, '', $end);
}

// Resolve a Location against the URL it came from (absolute, scheme-relative, absolute path or relative). '' if it cannot be.
function gp_feed_redirect_url($base, $loc) {
	if (preg_match('#^https?://#i', $loc)) { return $loc; }
	$p = parse_url($base);
	if (!is_array($p) || !isset($p['host'])) { return ''; }
	$origin = 'https://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
	if (strncmp($loc, '//', 2) === 0) { return 'https:' . $loc; }
	if (isset($loc[0]) && $loc[0] === '/') { return $origin . $loc; }
	$dir = isset($p['path']) ? preg_replace('#/[^/]*$#', '/', $p['path']) : '/';
	return $origin . $dir . $loc;
}

// Fetch a feed. HTTPS only, at most GP_FEED_MAX_REDIRECTS redirects (each one HTTPS and checked again), a body cap, timeouts, and
// every resolved address of every hop must be public. Returns array(ok, error code, detail, http, bytes, ms, body, redirects).
function gp_feed_fetch($url) {
	$t0 = microtime(true);
	$res = array('ok' => false, 'error' => '', 'detail' => '', 'http' => 0, 'bytes' => 0, 'ms' => 0, 'body' => '', 'redirects' => 0);
	$deadline = $t0 + GP_FEED_TOTAL_TIMEOUT;
	$cur = $url;
	for ($hop = 0; $hop <= GP_FEED_MAX_REDIRECTS; $hop++) {
		if (($c = gp_feed_url_check($cur)) !== '') { $res['error'] = $c; $res['detail'] = $hop > 0 ? 'redirect target' : ''; break; }
		$p = parse_url($cur);
		$host = strtolower($p['host']);
		$port = isset($p['port']) ? (int)$p['port'] : 443;
		$path = (isset($p['path']) && $p['path'] !== '' ? $p['path'] : '/') . (isset($p['query']) ? '?' . $p['query'] : '');
		$ips = gp_feed_resolve(trim($host, '[]'));
		if (!$ips) { $res['error'] = 'dns'; $res['detail'] = $host; break; }
		$bad = '';
		foreach ($ips as $ip) { if (!gp_feed_ip_public($ip)) { $bad = $ip; break; } }
		if ($bad !== '') { $res['error'] = 'ssrf'; $res['detail'] = $host . ' -> ' . $bad; break; }
		list($st, $loc, $body, $err) = gp_feed_transport($ips[0], $port, trim($host, '[]'), $path, GP_FEED_MAX_BYTES, $deadline);
		$res['http'] = (int)$st;
		if ($err !== '') { $res['error'] = $err; break; }
		if ($st >= 300 && $st < 400 && $loc !== '') {
			if ($hop >= GP_FEED_MAX_REDIRECTS) { $res['error'] = 'redirects'; break; }
			$next = gp_feed_redirect_url($cur, $loc);
			if ($next === '') { $res['error'] = 'url'; $res['detail'] = 'redirect target'; break; }
			$cur = $next;
			$res['redirects']++;
			continue;
		}
		if ($st !== 200) { $res['error'] = 'http'; $res['detail'] = (string)$st; break; }
		if (strlen($body) > GP_FEED_MAX_BYTES) { $res['error'] = 'too_big'; break; }
		$res['body'] = $body;
		$res['bytes'] = strlen($body);
		$res['ok'] = true;
		break;
	}
	$res['ms'] = (int)round((microtime(true) - $t0) * 1000);
	return $res;
}

// ---------------------------------------------------------------- parsing (IPv4 only)

// Whether a JSON key says that its value is an address or a list of them ("ip", "ips", "ipv4", "ipv4_prefixes", "ipAddresses" ...).
function gp_feed_json_addr_key($key) {
	return preg_match('/^(ip(v?[46])?)?(ips?|address(es)?|prefix(es)?|cidrs?|ranges?)$|^ipv?[46]s?$/', preg_replace('/[^a-z0-9]/', '', strtolower((string)$key))) === 1;
}

// The address ranges and addresses in a decoded JSON document (depth and count bounded). A CIDR counts wherever it stands. A BARE address
// (2026.12.37) looks just like a version number ("1.2.3.4"), so it counts only where the document says that it is one:
//   - its key, or the key of the array it is in, names addresses (gp_feed_json_addr_key);
//   - it is in an array that holds nothing but addresses and ranges, and that array has no key (the document itself), or, under any
//     other key, has at least one range or IPv6 address in it, which no version number looks like.
function gp_feed_json_tokens($v, array &$out, $key = '', $depth = 0) {
	if ($depth > 12 || count($out) > 400000) { return; }
	if (is_string($v)) {
		if (strlen($v) > 64) { return; }
		if (preg_match('/^[0-9a-fA-F:.]+\/\d{1,3}$/', $v) || (gp_feed_json_addr_key($key) && filter_var($v, FILTER_VALIDATE_IP) !== false)) { $out[] = $v; }
		return;
	}
	if (!is_array($v)) { return; }
	$list = $v === array_values($v);
	if ($list && !gp_feed_json_addr_key($key)) {
		$only = (bool)$v;
		$sure = $key === '';
		foreach ($v as $x) {
			if (!is_string($x) || gp_ipl_parse_entry($x) === null) { $only = false; break; }
			if (strpbrk($x, '/:') !== false) { $sure = true; }
		}
		if ($only && $sure) { $key = 'ips'; }
	}
	foreach ($v as $k => $x) { gp_feed_json_tokens($x, $out, $list ? $key : (string)$k, $depth + 1); }
}

// A body -> array(ok, format used, entries (canonical IPv4 text, sorted, unique), v6 dropped, invalid, dropped_all (0.0.0.0/0), error).
// $format: auto | text | google | json. Auto: a document starting with { or [ is JSON (every string that is an IPv4 CIDR, and a bare
// address where the document says it is one: gp_feed_json_tokens), anything else is plain text, one address or CIDR per line, # comments and blank lines ignored.
function gp_feed_parse($body, $format = 'auto') {
	$r = array('ok' => false, 'format' => '', 'entries' => array(), 'v6' => 0, 'invalid' => 0, 'dropped_all' => 0, 'error' => '');
	$body = (string)$body;
	if (strncmp($body, "\xEF\xBB\xBF", 3) === 0) { $body = substr($body, 3); }
	$lead = ltrim($body);
	$tokens = null;
	$used = $format;
	if ($format === 'auto') { $used = ($lead !== '' && ($lead[0] === '{' || $lead[0] === '[')) ? 'json' : 'text'; }
	if ($used === 'google' || $used === 'json') {
		$doc = json_decode($body, true);
		if (!is_array($doc)) { $r['error'] = 'parse'; $r['format'] = $used; return $r; }
		$tokens = array();
		if ($used === 'google' && isset($doc['prefixes']) && is_array($doc['prefixes'])) {
			foreach ($doc['prefixes'] as $pf) {
				if (!is_array($pf)) { continue; }
				if (isset($pf['ipv4Prefix']) && is_string($pf['ipv4Prefix'])) { $tokens[] = $pf['ipv4Prefix']; }
				if (isset($pf['ipv6Prefix']) && is_string($pf['ipv6Prefix'])) { $tokens[] = $pf['ipv6Prefix']; }
			}
		} else {
			gp_feed_json_tokens($doc, $tokens);
		}
	}
	$seen = array();
	$consider = function ($en) use (&$r, &$seen) {
		if ($en['v'] === 6) { $r['v6']++; return; }
		if ($en['p'] === 0) { $r['dropped_all']++; return; }
		$t = gp_ipl_entry_text($en);
		if (!isset($seen[$t])) { $seen[$t] = $en['s']; }
	};
	if ($tokens === null) {
		list($entries, $bad) = gp_ipl_parse_text($body);
		foreach ($entries as $en) { $consider($en); }
		$r['invalid'] = count($bad);
	} else {
		foreach ($tokens as $t) {
			$en = gp_ipl_parse_entry(trim($t));
			if ($en === null) { $r['invalid']++; } else { $consider($en); }
		}
	}
	asort($seen, SORT_STRING);
	$r['entries'] = array_keys($seen);
	$r['format'] = $used;
	$r['ok'] = true;
	return $r;
}

// ---------------------------------------------------------------- the sync

// A source file's lines (canonical entries), or array().
function gp_feed_read_lines($path) {
	$raw = @file_get_contents($path);
	if (!is_string($raw) || $raw === '') { return array(); }
	return array_values(array_filter(array_map('trim', explode("\n", $raw)), 'strlen'));
}

function gp_feed_write_text($path, array $lines) {
	if (!gp_ipl_ensure_dir()) { return false; }
	$tmp = $path . '.tmp' . getmypid();
	if (@file_put_contents($tmp, $lines ? implode("\n", $lines) . "\n" : '', LOCK_EX) === false || !@rename($tmp, $path)) { @unlink($tmp); return false; }
	@chmod($path, 0640);
	return true;
}

// The cdn feeds' ranges as one list (the value of cdn_ranges_feed), $replace: feed id => lines to use instead of its file.
function gp_feed_cdn_union(array $feeds, array $replace = array()) {
	$u = array();
	foreach ($feeds as $f) {
		if ($f['dest'] !== 'cdn' || !$f['enabled']) { continue; }
		$lines = isset($replace[$f['id']]) ? $replace[$f['id']] : gp_feed_read_lines(gp_feed_src_path($f['id']));
		foreach ($lines as $l) { $u[$l] = true; }
	}
	$out = array_keys($u);
	sort($out, SORT_STRING);
	return $out;
}

// Entries a cdn destination cannot hold: cidrs4 allows /8 to /32 (a wider range would let clients choose their own address).
function gp_feed_cdn_ok($text) { return preg_match('/^(\d+\.\d+\.\d+\.\d+)\/(\d+)$/', $text, $m) ? (int)$m[2] >= 8 : true; }

// Write the merged cdn ranges to the overlay (cdn_ranges_feed). Returns array(ok, error).
function gp_feed_cdn_save(array $union, $actor, $ip) {
	$r = gp_config_save(array('cdn_ranges_feed' => $union), $actor, $ip);
	if (!$r['ok']) { return array(false, 'write_failed'); }
	return array(true, '');
}

// Make an allow feed's list match its record (enabled, mode, force) and compile; creates the list when it does not exist.
function gp_feed_sync_list(array $f, $actor, $ip, $compile = true) {
	$lid = gp_feed_list_id($f['id']);
	if (!is_file(gp_ipl_source_path($lid)) && !gp_feed_write_text(gp_ipl_source_path($lid), array())) { return array(false, 'write_failed'); }     // the compile reads it: an empty source until the first update
	$r = gp_iplists_update(function ($lists, $next) use ($f, $lid, $actor) {
		$found = false;
		foreach ($lists as $i => $l) {
			if ($l['id'] !== $lid) { continue; }
			$found = true;
			$lists[$i]['enabled'] = $f['enabled'];
			$lists[$i]['mode'] = $f['mode'];
			$lists[$i]['force'] = $f['force'];
			$lists[$i]['name'] = 'Auto-updated: ' . $f['name'];
			$lists[$i]['updated_at'] = time();
		}
		if (!$found) {
			if (count($lists) >= GP_IPL_MAX_LISTS) { return 'ipl_too_many'; }
			$lists[] = array('id' => $lid, 'idx' => $next, 'name' => 'Auto-updated: ' . $f['name'], 'type' => 'allow', 'enabled' => $f['enabled'], 'mode' => $f['mode'],
				'force' => $f['force'], 'note' => 'Managed by the feed "' . $f['id'] . '": its entries are replaced on every update (IP lists, Feeds).',
				'created_by' => (string)$actor, 'created_at' => time(), 'updated_at' => time());
			$next++;
		}
		return array($lists, $next);
	});
	if (!$r[0]) { return $r; }
	if ($compile) { $c = gp_iplists_compile_auto($actor); return array($c[0], $c[0] ? '' : $c[1]); }
	return array(true, '');
}

// Fetch one feed and apply it (or hold / fail). $o: accept_hold (apply the held fetch without fetching again), now.
// Returns array(ok, status applied|nochange|held|failed, error, detail, added, removed, unchanged, ...). Never throws.
function gp_feed_sync($id, $actor, $ip, array $o = array()) {
	$now = isset($o['now']) ? (int)$o['now'] : time();
	$res = array('ok' => false, 'status' => 'failed', 'error' => '', 'detail' => '', 'added' => 0, 'removed' => 0, 'unchanged' => 0, 'found' => 0);
	$fs = gp_feeds_state();
	if ($fs['state'] === 'invalid') { $res['error'] = 'feed_file_invalid'; return $res; }
	$f = gp_feed_find($fs['feeds'], (string)$id);
	if ($f === null) { $res['error'] = 'not_found'; return $res; }
	if (!gp_ipl_ensure_dir()) { $res['error'] = 'write_failed'; return $res; }
	$lock = @fopen(gp_ipl_dir() . '/.feedsync-' . $f['id'] . '.lock', 'c');
	if ($lock && !@flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); $res['error'] = 'busy'; return $res; }
	try {
		$st = $f['st'];
		$st['last_run'] = $now;
		$fail = function ($code, $detail = '') use (&$st, &$res, $f, $actor, $ip) {
			$st['error'] = $code . ($detail !== '' ? ': ' . $detail : '');
			$st['fail_streak']++;
			$res['error'] = $code;
			$res['detail'] = $detail;
			gp_feeds_update(function ($feeds) use ($f, $st) { foreach ($feeds as $i => $x) { if ($x['id'] === $f['id']) { $feeds[$i]['st'] = $st; } } return $feeds; });
			gp_feed_audit($actor, $ip, $f['id'], null, array('failed' => $st['error'], 'streak' => $st['fail_streak']));
			return $res;
		};
		if (!empty($o['accept_hold'])) {
			if (!is_file(gp_feed_hold_path($f['id']))) { return $fail('no_hold'); }
			$entries = gp_feed_read_lines(gp_feed_hold_path($f['id']));
			$p = array('v6' => $st['v6'], 'invalid' => $st['invalid'], 'dropped_all' => $st['dropped_all'], 'format' => $st['format']);
			if ($st['held'] === 'manual') { $p['v6'] = $st['held_v6']; $p['invalid'] = $st['held_invalid']; $st['v6'] = $st['held_v6']; $st['invalid'] = $st['held_invalid']; }
		} else {
			$fe = gp_feed_fetch($f['url']);
			$st['http'] = $fe['http']; $st['bytes'] = $fe['bytes']; $st['ms'] = $fe['ms']; $st['redirects'] = $fe['redirects'];
			if (!$fe['ok']) { return $fail($fe['error'], $fe['detail']); }
			$pr = gp_feed_parse($fe['body'], $f['format']);
			if (!$pr['ok']) { return $fail($pr['error']); }
			$p = $pr;
			$entries = $pr['entries'];
			$st['format'] = $pr['format']; $st['v6'] = $pr['v6']; $st['invalid'] = $pr['invalid']; $st['dropped_all'] = $pr['dropped_all'];
			if (!$entries) { return $fail('zero'); }
		}
		$st['found'] = count($entries);
		$res['found'] = count($entries);
		// A cdn destination holds /8 to /32 only; anything wider is "held by the cap" and never applied (no force flag can widen it).
		$cap_samples = array();
		$cap_n = 0;
		$apply = array();
		if ($f['dest'] === 'cdn' || $f['dest'] === 'bot') {
			$okf = $f['dest'] === 'cdn' ? 'gp_feed_cdn_ok' : 'gp_feed_bot_ok';
			foreach ($entries as $e) { if ($okf($e)) { $apply[] = $e; } else { $cap_n++; if (count($cap_samples) < GP_IPL_SAMPLES) { $cap_samples[] = $e; } } }
			if ($f['dest'] === 'bot' && !$apply) { return $fail('zero'); }
		} else {
			$prot = gp_ipl_protected(array());
			foreach ($entries as $e) {
				$en = gp_ipl_parse_entry($e);
				if ($en !== null && gp_ipl_refusal($en, 'allow', $prot, $f['force']) !== '') { $cap_n++; if (count($cap_samples) < GP_IPL_SAMPLES) { $cap_samples[] = $e; } }
			}
			$apply = $entries;                // all are written; the compile drops the capped ones (and says so) unless the feed is forced
		}
		$cur_path = $f['dest'] === 'cdn' ? gp_feed_src_path($f['id']) : ($f['dest'] === 'bot' ? gv_bot_range_file($f['url']) : gp_ipl_source_path(gp_feed_list_id($f['id'])));
		$current = $f['dest'] === 'bot' ? gp_feed_bot_read($f['url']) : gp_feed_read_lines($cur_path);
		$new_set = array_flip($apply);
		$cur_set = array_flip($current);
		$added = count(array_diff_key($new_set, $cur_set));
		$removed = count(array_diff_key($cur_set, $new_set));
		$unchanged = count(array_intersect_key($new_set, $cur_set));
		$res['added'] = $added; $res['removed'] = $removed; $res['unchanged'] = $unchanged;
		$st['added'] = $added; $st['removed'] = $removed; $st['unchanged'] = $unchanged;
		$st['cap_held'] = $cap_n; $st['cap_samples'] = $cap_samples;
		// A fetch that would drop more than half of what is there waits for an admin (a provider outage returning a stub, a moved URL).
		if (empty($o['accept_hold']) && $current && $removed > count($current) * GP_FEED_SHRINK) {
			gp_feed_write_text(gp_feed_hold_path($f['id']), $apply);
			$st['held'] = 'shrink'; $st['held_n'] = count($apply); $st['held_removed'] = $removed;
			$st['error'] = '';
			gp_feeds_update(function ($feeds) use ($f, $st) { foreach ($feeds as $i => $x) { if ($x['id'] === $f['id']) { $feeds[$i]['st'] = $st; } } return $feeds; });
			gp_feed_audit($actor, $ip, $f['id'], null, array('held' => 'shrink', 'removed' => $removed, 'current' => count($current)));
			$res['ok'] = true; $res['status'] = 'held';
			return $res;
		}
		// Apply.
		if ($f['dest'] === 'bot') {
			// Rewritten on EVERY good download, unchanged or not: the file's age is what the guard and the Health page call stale.
			if (count($apply) > GP_FEED_BOT_MAX) { return $fail('bot_too_many', (string)count($apply)); }
			if (!gp_feed_bot_write($f['url'], $apply, $p['v6'])) { return $fail('write_failed'); }
		} elseif ($f['dest'] === 'cdn') {
			$union = gp_feed_cdn_union($fs['feeds'], array($f['id'] => $apply));
			if (count($union) > GP_FEED_CDN_MAX) { return $fail('cdn_too_many', (string)count($union)); }
			if (!gp_feed_write_text($cur_path, $apply)) { return $fail('write_failed'); }
			$sv = gp_feed_cdn_save($union, $actor, $ip);
			if (!$sv[0]) { gp_feed_write_text($cur_path, $current); return $fail($sv[1]); }
		} else {
			if (!gp_feed_write_text($cur_path, $apply)) { return $fail('write_failed'); }
			$sv = gp_feed_sync_list($f, $actor, $ip, true);
			if (!$sv[0]) { return $fail($sv[1]); }
		}
		@unlink(gp_feed_hold_path($f['id']));
		$st['src'] = (!empty($o['accept_hold']) && $st['held'] === 'manual') ? 'manual' : 'download';
		$st['held'] = ''; $st['held_n'] = 0; $st['held_removed'] = 0; $st['held_added'] = 0; $st['held_unchanged'] = 0; $st['held_v6'] = 0; $st['held_invalid'] = 0; $st['held_cap'] = 0;
		$st['error'] = ''; $st['fail_streak'] = 0; $st['last_ok'] = $now; $st['applied'] = count($apply);
		gp_feeds_update(function ($feeds) use ($f, $st) { foreach ($feeds as $i => $x) { if ($x['id'] === $f['id']) { $feeds[$i]['st'] = $st; } } return $feeds; });
		gp_feed_audit($actor, $ip, $f['id'], null, array('applied' => count($apply), 'added' => $added, 'removed' => $removed, 'unchanged' => $unchanged, 'cap_held' => $cap_n,
			'v6_dropped' => $p['v6'], 'accepted_hold' => !empty($o['accept_hold'])));
		$res['ok'] = true;
		$res['status'] = ($added === 0 && $removed === 0) ? 'nochange' : 'applied';
		return $res;
	} finally {
		if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
	}
}

// ---------------------------------------------------------------- managing feeds (the panel actions)

// Create or update a feed from a form post. Returns array(ok, lang key, detail, errors field => code, draft).
function gp_feed_save(array $p, $actor, $ip) {
	// A refused field gets its own message next to it; the banner only says that nothing was saved (it said "invalid lines", ui-audit F-16).
	$res = array('ok' => false, 'msg' => 'feed_not_saved', 'detail' => '', 'errors' => array(), 'draft' => null);
	$fs = gp_feeds_state();
	if ($fs['state'] === 'invalid') { $res['msg'] = 'feed_file_invalid'; return $res; }
	$id = isset($p['id']) && is_string($p['id']) ? $p['id'] : '';
	$old = $id !== '' ? gp_feed_find($fs['feeds'], $id) : null;
	if ($id !== '' && $old === null) { $res['msg'] = 'feed_not_found'; return $res; }
	if (!$old && count($fs['feeds']) >= GP_FEED_MAX) { $res['msg'] = 'feed_too_many'; return $res; }
	$rec = gp_feed_blank();
	foreach (array('name', 'url', 'format', 'schedule', 'note', 'mode') as $k) { if (isset($p[$k]) && is_string($p[$k])) { $rec[$k] = $p[$k]; } }
	$rec['enabled'] = !empty($p['enabled']);
	$rec['force'] = !empty($p['force']);
	$rec['dest'] = $old ? $old['dest'] : (isset($p['dest']) && is_string($p['dest']) ? $p['dest'] : '');     // the destination is fixed once a feed exists
	if ($old) { $rec['id'] = $old['id']; $rec['st'] = $old['st']; $rec['created_by'] = $old['created_by']; $rec['created_at'] = $old['created_at']; }
	else {
		$base = substr(gp_ipl_slug(isset($rec['name']) ? $rec['name'] : ''), 0, 19);
		$nid = $base;
		for ($i = 2; gp_feed_find($fs['feeds'], $nid) !== null; $i++) { $nid = substr($base, 0, 16) . '-' . $i; }
		$rec['id'] = $nid; $rec['created_by'] = (string)$actor; $rec['created_at'] = time();
	}
	$res['draft'] = $rec;
	if ($rec['dest'] === 'cdn' || $rec['dest'] === 'bot') { $rec['force'] = false; }
	$v = gp_feed_validate($rec);
	if (!$v[0]) { $res['errors'] = $v[1]; return $res; }
	$new = $v[1];
	if (!$old && $new['dest'] === 'allow') {
		foreach (gp_iplists_state()['lists'] as $l) { if ($l['id'] === gp_feed_list_id($new['id'])) { $res['msg'] = 'feed_id_taken'; return $res; } }
	}
	// Two crawler range lists with one URL would write one file: refused.
	if ($new['dest'] === 'bot') {
		foreach ($fs['feeds'] as $x) { if ($x['dest'] === 'bot' && $x['id'] !== $new['id'] && $x['url'] === $new['url']) { $res['errors'] = array('url' => 'bot_url_taken'); return $res; } }
	}
	$r = gp_feeds_update(function ($feeds) use ($new, $old) {
		if ($old) { foreach ($feeds as $i => $x) { if ($x['id'] === $new['id']) { $feeds[$i] = $new; } } }
		else { $feeds[] = $new; }
		return $feeds;
	});
	if (!$r[0]) { $res['msg'] = $r[1]; return $res; }
	gp_feed_audit($actor, $ip, $new['id'], $old ? array('url' => $old['url'], 'enabled' => $old['enabled'], 'schedule' => $old['schedule'], 'force' => $old['force']) : null,
		array('url' => $new['url'], 'dest' => $new['dest'], 'enabled' => $new['enabled'], 'schedule' => $new['schedule'], 'mode' => $new['mode'], 'force' => $new['force'], 'format' => $new['format']));
	// Keep the destination in step with the record (the list's enabled / mode / force, or the merged cdn ranges).
	if ($new['dest'] === 'allow') { $c = gp_feed_sync_list($new, $actor, $ip, true); }
	elseif ($new['dest'] === 'bot') {
		// A disabled list, or the file of a URL the list no longer has, verifies nobody: removed (the guard then fails closed).
		if ($old && $old['url'] !== $new['url']) { @unlink(gv_bot_range_file($old['url'])); }
		if (!$new['enabled']) { @unlink(gv_bot_range_file($new['url'])); }
		$c = array(true, '');
	} else { $all = gp_feeds_state()['feeds']; $c = gp_feed_cdn_save(gp_feed_cdn_union($all), $actor, $ip); }
	$res['ok'] = true;
	$res['msg'] = $old ? 'feed_saved' : 'feed_created';
	$res['detail'] = $c[0] ? '' : gp_t_safe('feed_dest_failed');
	return $res;
}

// Delete a feed with the entries it owns (its list, or its share of the cdn ranges). Manual lists and manual cdn_ranges stay.
function gp_feed_delete($id, $actor, $ip) {
	$fs = gp_feeds_state();
	$f = gp_feed_find($fs['feeds'], (string)$id);
	if ($f === null) { return array(false, 'feed_not_found', ''); }
	$r = gp_feeds_update(function ($feeds) use ($f) { return array_values(array_filter($feeds, function ($x) use ($f) { return $x['id'] !== $f['id']; })); });
	if (!$r[0]) { return array(false, $r[1], ''); }
	@unlink(gp_feed_hold_path($f['id']));
	if ($f['dest'] === 'allow') {
		$lid = gp_feed_list_id($f['id']);
		gp_iplists_update(function ($lists, $next) use ($lid) { return array(array_values(array_filter($lists, function ($x) use ($lid) { return $x['id'] !== $lid; })), $next); });
		@unlink(gp_ipl_source_path($lid));
		gp_iplists_compile_auto($actor);
	} elseif ($f['dest'] === 'bot') {
		@unlink(gv_bot_range_file($f['url']));
	} else {
		@unlink(gp_feed_src_path($f['id']));
		gp_feed_cdn_save(gp_feed_cdn_union(gp_feeds_state()['feeds']), $actor, $ip);
	}
	gp_feed_audit($actor, $ip, $f['id'], array('url' => $f['url'], 'dest' => $f['dest']), null);
	return array(true, 'feed_deleted', '');
}

// Accept the entries held by the compile cap for THIS feed (the list's force flag, as for a manual list), audit-logged.
function gp_feed_accept_cap($id, $actor, $ip) {
	$fs = gp_feeds_state();
	$f = gp_feed_find($fs['feeds'], (string)$id);
	if ($f === null || $f['dest'] !== 'allow') { return array(false, 'feed_not_found', ''); }
	$f['force'] = true;
	$r = gp_feeds_update(function ($feeds) use ($f) { foreach ($feeds as $i => $x) { if ($x['id'] === $f['id']) { $feeds[$i]['force'] = true; $feeds[$i]['st']['cap_held'] = 0; $feeds[$i]['st']['cap_samples'] = array(); } } return $feeds; });
	if (!$r[0]) { return array(false, $r[1], ''); }
	gp_feed_sync_list($f, $actor, $ip, true);
	gp_feed_audit($actor, $ip, $f['id'], array('force' => false), array('force' => true, 'accepted_wide_entries' => true));
	return array(true, 'feed_cap_accepted', '');
}

// Drop a held fetch; the current entries stay as they are.
function gp_feed_discard_hold($id, $actor, $ip) {
	$fs = gp_feeds_state();
	$f = gp_feed_find($fs['feeds'], (string)$id);
	if ($f === null) { return array(false, 'feed_not_found', ''); }
	@unlink(gp_feed_hold_path($f['id']));
	gp_feeds_update(function ($feeds) use ($f) { foreach ($feeds as $i => $x) { if ($x['id'] === $f['id']) { $feeds[$i]['st']['held'] = ''; $feeds[$i]['st']['held_n'] = 0; $feeds[$i]['st']['held_removed'] = 0;
		$feeds[$i]['st']['held_added'] = 0; $feeds[$i]['st']['held_unchanged'] = 0; $feeds[$i]['st']['held_v6'] = 0; $feeds[$i]['st']['held_invalid'] = 0; $feeds[$i]['st']['held_cap'] = 0; } } return $feeds; });
	gp_feed_audit($actor, $ip, $f['id'], array('held' => $f['st']['held']), array('held' => ''));
	return array(true, 'feed_hold_discarded', '');
}

// ---------------------------------------------------------------- schedule, health, summary

// How long after its last run a feed is due again (0: never on its own), a little under its period: cron drifts. A feed whose last fetch
// failed is tried again the next day, whatever its period (2026.12.37; a weekly feed used to wait a week).
function gp_feed_every(array $f) {
	$every = array('daily' => GP_FEED_RETRY, 'weekly' => 6 * 86400 + GP_FEED_RETRY, 'monthly' => 29 * 86400 + GP_FEED_RETRY);
	if (!isset($every[$f['schedule']])) { return 0; }
	return $f['st']['fail_streak'] > 0 ? GP_FEED_RETRY : $every[$f['schedule']];
}

// The feeds whose schedule is due. A held feed waits for its admin; manual feeds never run on their own.
function gp_feeds_due($now = null) {
	$now = $now === null ? time() : (int)$now;
	$out = array();
	foreach (gp_feeds_state()['feeds'] as $f) {
		if (!$f['enabled'] || $f['schedule'] === 'manual' || $f['st']['held'] !== '') { continue; }
		$every = gp_feed_every($f);
		if ($f['st']['last_run'] === 0 || $now - $f['st']['last_run'] >= $every) { $out[] = $f['id']; }
	}
	return $out;
}

// Run what is due (the cron job). Returns array(ran, failed, lines).
function gp_feeds_run_due($actor, $ip = '', $now = null) {
	$out = array('ran' => 0, 'failed' => 0, 'lines' => array());
	foreach (gp_feeds_due($now) as $id) {
		$r = gp_feed_sync($id, $actor, $ip, $now === null ? array() : array('now' => $now));
		$out['ran']++;
		if (!$r['ok']) { $out['failed']++; }
		$out['lines'][] = $id . ': ' . $r['status'] . ($r['ok'] ? ' (+' . $r['added'] . ' -' . $r['removed'] . ' =' . $r['unchanged'] . ')' : ' ' . $r['error'] . ($r['detail'] !== '' ? ' ' . $r['detail'] : ''));
	}
	return $out;
}

// For the dashboard: enabled feeds that failed GP_FEED_FAIL_ALERT times in a row, and held fetches. Pure on the state.
function gp_feeds_health(?array $feeds = null) {
	$feeds = $feeds === null ? gp_feeds_state()['feeds'] : $feeds;
	$out = array('failing' => array(), 'held' => array(), 'scheduled' => 0);
	foreach ($feeds as $f) {
		if ($f['enabled'] && $f['schedule'] !== 'manual') { $out['scheduled']++; }
		if ($f['enabled'] && $f['st']['fail_streak'] >= GP_FEED_FAIL_ALERT) { $out['failing'][] = array('id' => $f['id'], 'name' => $f['name'], 'n' => $f['st']['fail_streak'], 'error' => $f['st']['error']); }
		if ($f['st']['held'] !== '') { $out['held'][] = array('id' => $f['id'], 'name' => $f['name']); }
	}
	return $out;
}

// ---------------------------------------------------------------- a list by hand (2026.12.10)

// A pasted or uploaded list for a crawler range feed (bot) or, since 2026.12.37, an allow feed, for a host that cannot reach the operator
// (production: perplexity.ai "could not connect"; crawler.torob.com answers only from inside Iran).
// The text is what the operator's URL serves (its JSON, e.g. prefixes[].ipv4Prefix) or plain text, one address or CIDR per line. It is
// checked exactly like a download (gp_feed_parse: IPv4 only, IPv6 counted and dropped, 0.0.0.0/0 dropped; wider than /16 held by the cap,
// for an allow feed by the compile, as after a download; no IPv4 entry, or more than GP_FEED_BOT_MAX for a crawler list, is refused) and NOT applied: it is held (lists/.feedhold-<id>.txt, held 'manual') with its
// added / removed / unchanged counts until an admin presses Apply (feed_accept_hold) or Discard. $file: an entry of $_FILES or null (an
// uploaded file wins over the pasted text). Returns array(ok, lang key, detail).
function gp_feed_manual($id, $text, $file, $actor, $ip) {
	$fs = gp_feeds_state();
	$f = gp_feed_find($fs['feeds'], (string)$id);
	if ($f === null || !in_array($f['dest'], array('bot', 'allow'), true)) { return array(false, 'feed_not_found', ''); }
	$bot = $f['dest'] === 'bot';
	$body = is_string($text) ? $text : '';
	$up = is_array($file) && isset($file['error']) ? (int)$file['error'] : UPLOAD_ERR_NO_FILE;
	if ($up === UPLOAD_ERR_INI_SIZE || $up === UPLOAD_ERR_FORM_SIZE) { return array(false, 'feed_manual_failed', gp_t('feed_err_too_big')); }
	if ($up === UPLOAD_ERR_OK) {
		$tmp = (string)($file['tmp_name'] ?? '');
		if (!is_uploaded_file($tmp) && !(defined('GP_TEST_UPLOADS') && is_file($tmp))) { return array(false, 'feed_manual_failed', gp_t('feed_err_upload')); }
		if ((int)@filesize($tmp) > GP_FEED_MAX_BYTES) { return array(false, 'feed_manual_failed', gp_t('feed_err_too_big')); }
		$body = (string)@file_get_contents($tmp, false, null, 0, GP_FEED_MAX_BYTES + 1);
	} elseif ($up !== UPLOAD_ERR_NO_FILE) { return array(false, 'feed_manual_failed', gp_t('feed_err_upload')); }
	if (strlen($body) > GP_FEED_MAX_BYTES) { return array(false, 'feed_manual_failed', gp_t('feed_err_too_big')); }
	if (trim($body) === '') { return array(false, 'feed_manual_failed', gp_t('feed_err_manual_empty')); }
	// The same reading as a download of this list: its own format for a JSON document, plain text otherwise.
	$lead = ltrim(strncmp($body, "\xEF\xBB\xBF", 3) === 0 ? substr($body, 3) : $body);
	$fmt = ($lead !== '' && ($lead[0] === '{' || $lead[0] === '[')) ? ($f['format'] === 'google' ? 'google' : 'json') : 'text';
	$pr = gp_feed_parse($body, $fmt);
	if (!$pr['ok']) { return array(false, 'feed_manual_failed', gp_feed_error_text('parse')); }
	if (!$pr['entries']) { return array(false, 'feed_manual_failed', gp_feed_error_text('zero')); }
	$apply = array(); $cap_n = 0; $cap_samples = array();
	$over = function ($e) use ($f) { $en = gp_ipl_parse_entry($e); return $en !== null && gp_ipl_refusal($en, 'allow', array(), $f['force']) !== ''; };
	if (!$bot) { $apply = $pr['entries']; $cap_n = count(array_filter($apply, $over)); }      // all are kept; the compile drops the wide ones (and says so) unless the feed is forced
	else { foreach ($pr['entries'] as $e) { if (gp_feed_bot_ok($e)) { $apply[] = $e; } else { $cap_n++; if (count($cap_samples) < GP_IPL_SAMPLES) { $cap_samples[] = $e; } } } }
	if (!$apply) { return array(false, 'feed_manual_failed', gp_feed_error_text('zero')); }
	if ($bot && count($apply) > GP_FEED_BOT_MAX) { return array(false, 'feed_manual_failed', gp_feed_error_text('bot_too_many: ' . count($apply))); }
	$cur = array_flip($bot ? gp_feed_bot_read($f['url']) : gp_feed_read_lines(gp_ipl_source_path(gp_feed_list_id($f['id']))));
	$new = array_flip($apply);
	$added = count(array_diff_key($new, $cur)); $removed = count(array_diff_key($cur, $new)); $unchanged = count(array_intersect_key($new, $cur));
	if (!gp_feed_write_text(gp_feed_hold_path($f['id']), $apply)) { return array(false, 'feed_manual_failed', gp_feed_error_text('write_failed')); }
	$r = gp_feeds_update(function ($feeds) use ($f, $bot, $apply, $added, $removed, $unchanged, $pr, $cap_n, $cap_samples) {
		foreach ($feeds as $i => $x) {
			if ($x['id'] !== $f['id']) { continue; }
			$feeds[$i]['st']['held'] = 'manual'; $feeds[$i]['st']['held_n'] = count($apply); $feeds[$i]['st']['held_added'] = $added;
			$feeds[$i]['st']['held_removed'] = $removed; $feeds[$i]['st']['held_unchanged'] = $unchanged;
			$feeds[$i]['st']['held_v6'] = $pr['v6']; $feeds[$i]['st']['held_invalid'] = $pr['invalid'];
			// cap_held of an allow feed describes the entries in force, so the pasted ones are counted apart until Apply.
			if ($bot) { $feeds[$i]['st']['cap_held'] = $cap_n; $feeds[$i]['st']['cap_samples'] = $cap_samples; } else { $feeds[$i]['st']['held_cap'] = $cap_n; }
		}
		return $feeds;
	});
	if (!$r[0]) { @unlink(gp_feed_hold_path($f['id'])); return array(false, 'feed_manual_failed', gp_feed_error_text($r[1])); }
	gp_feed_audit($actor, $ip, $f['id'], null, array('held' => 'manual', 'ranges' => count($apply), 'added' => $added, 'removed' => $removed, 'unchanged' => $unchanged,
		'cap_held' => $cap_n, 'v6_dropped' => $pr['v6'], 'upload' => $up === UPLOAD_ERR_OK));
	return array(true, 'feed_manual_held', sprintf(gp_t('feed_diff_line'), gp_num($added), gp_num($removed), gp_num($unchanged)));
}

// Whether a held list would remove more than half of the entries in force (the shrink limit of a download): said before Apply.
function gp_feed_held_shrinks(array $st) { return $st['held_removed'] > ($st['held_removed'] + $st['held_unchanged']) * GP_FEED_SHRINK; }

// The age at which a crawler range list counts as old (a warning only): 30 days, and a week more for a list that is only due once a month,
// which would otherwise warn each time before its next update.
function gp_feed_old_after(array $f) { return GV_BOT_RANGES_WARN_AGE + ($f['schedule'] === 'monthly' ? 7 * 86400 : 0); }

// The age (seconds) of a crawler range list in force, or -1 when there is none. Its file is rewritten by every good update, downloaded
// or pasted, so this is the time since the last good update.
function gp_feed_bot_age(array $f, $now = null) {
	$l = gv_bot_range_load($f['url']);
	return $l[0] === 'ok' ? max(0, ($now === null ? time() : (int)$now) - (int)$l[3]) : -1;
}

// For the Health page: the crawler range lists the known bots need (known_bots with a bot_ranges entry), one entry per URL that is not
// fine: array(url, bots, state, age). state: nofeed (no enabled auto-updated list with destination "bot" for that URL), missing (never
// downloaded nor pasted) or invalid (unreadable): those bots get NO pass (fail closed); old (the last good update, downloaded or pasted,
// is older than 30 days, gp_feed_old_after): a warning only, the list keeps working. Pure on its inputs (and the range files).
function gp_bot_ranges_health(array $cfg, ?array $feeds = null, $now = null) {
	$feeds = $feeds === null ? gp_feeds_state()['feeds'] : $feeds;
	$now = $now === null ? time() : (int)$now;
	$by = array();
	foreach ((array)($cfg['known_bots'] ?? array()) as $b) {
		$b = strtolower((string)$b);
		$u = gv_bot_range_url($cfg, $b);
		if ($u !== '') { $by[$u][] = $b; }
	}
	$out = array();
	foreach ($by as $u => $bots) {
		$has = null;
		foreach ($feeds as $f) { if ($f['dest'] === 'bot' && $f['enabled'] && $f['url'] === $u) { $has = $f; } }
		$l = $has ? gv_bot_range_load($u) : array('nofeed', array(), 0, 0);
		$age = $l[0] === 'ok' ? max(0, $now - (int)$l[3]) : -1;
		$state = $l[0] === 'ok' ? ($age > gp_feed_old_after($has) ? 'old' : 'ok') : $l[0];
		if ($state !== 'ok') { $out[] = array('url' => $u, 'bots' => array_values(array_unique($bots)), 'state' => $state, 'age' => $age); }
	}
	return $out;
}

// The error text of a feed's last failure: "code: detail" with the code translated.
function gp_feed_error_text($error) {
	$error = (string)$error;
	if ($error === '') { return ''; }
	if ($error === 'http: 426') { return gp_t('feed_err_http_426'); }
	$parts = explode(': ', $error, 2);
	$key = 'feed_err_' . $parts[0];
	$t = gp_t($key);
	return ($t === $key ? $parts[0] : $t) . (isset($parts[1]) ? ' (' . $parts[1] . ')' : '');
}
