<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

require_once __DIR__ . '/captypes.php';
require_once __DIR__ . '/allowance.php';

// Autopilot (2026.12.36): the system decides, acts, checks itself and undoes its own mistakes. One setting (off | preview | on), one page
// (views/autopilot.php), run by the Request log index job (scripts/logindex.php) after it has counted the groups. The guard is not
// involved: everything Autopilot does is a temporary override in Redis or an access rule with an expiry, both of which the guard has read
// for a long time. docs/17-AUTOPILOT.md explains it for the owner.
//
// The four decisions (gp_ap_decide):
//   1 stubborn   an address that keeps opening pages, is shown the check again and again and never passes it, with no visitor who holds a
//                valid token: a CAPTCHA for 24 h, and a block only on a network known to be a data centre where nobody passed all week
//   2 group      a suspicious group (gp_group_sus) that gets pages: a CAPTCHA rule for that exact User-Agent on that network or in that
//                country, for 7 days
//   3 reader     a device that passed the check and reads far more different product pages than the shop's own people: a CAPTCHA for that
//                device. A solve always makes a new device id with a CAPTCHA-level token; a device with one is left alone for GP_AP_REST.
//     dropper    the same reading spread over cookies used one after another by one browser on one address: a CAPTCHA for the address
//   4 next       a device, address or group that solved a CAPTCHA and still reads far more than people do (gp_ct_carried, the list of the
//                CAPTCHA types page): the next type it has not solved (gp_ct_next), 2026.12.40. Never two of them within 7 days, never a block;
//                with no type left it says so and does nothing. Needs two types in use.
//
// Files in the panel's data directory: autopilot.json (the setting, what is in force, what ended, what is not to be repeated) and
// autopilot-preview.json. Every change of autopilot.json happens under autopilot.lock (gp_ap_tx); counting never holds that lock.
// Labels for the bot classifier: analyzer/.autopilot-labels.json (gp_ap_labels_apply), read by analyzer/labels.py.

define('GP_AP_DAILY', 50);              // new actions a day; then Autopilot stops for the day and raises one alert (renewals do not count)
define('GP_AP_BLOCK_TTL', 86400);       // decision 1 and the dropper
define('GP_AP_RULE_TTL', 604800);       // decision 2
define('GP_AP_DEVICE_TTL', 604800);     // decision 3
define('GP_AP_REST', 604800);           // a device that solved a CAPTCHA is left alone this long (the life of its token by default)
define('GP_AP_NO_REPEAT', 2592000);     // an undone action is not done again for 30 days
define('GP_AP_CHECK_TTL', 120);         // seconds between two self-checks
// Decision 1. A person who cannot pass the check gives up after a few pages; 200 unanswered checks in three different hours is a program.
define('GP_AP_STUBBORN_CHECKS', 200);
define('GP_AP_STUBBORN_HOURS', 3);
define('GP_AP_STUBBORN_QUIET', 7200);   // nothing for this long: it stopped by itself, no action
define('GP_AP_GOES_ON', 20);            // an action is renewed while it still meets this many requests (6 h for an override, 24 h for a rule)
// Decision 3. The limit is a multiple of what the shop's own people read in a day; there is no fixed number of pages.
define('GP_AP_PEOPLE_MIN', 30);         // people needed before anything is said about "more than people do"
define('GP_AP_PEOPLE_SURE', 300);       // confirmed customers from which their 99th percentile is more than the three busiest of them
define('GP_AP_PEOPLE_MAX', 3000);       // the newest ones are enough
define('GP_AP_PEOPLE_TTL', 21600);      // the limit is worked out again after 6 h
define('GP_AP_FAR_MORE', 3);            // "far more": this many times what they read
// Decision 4. A CAPTCHA rule for a browser on a network meets everybody who has that browser there: only when the devices that carried on
// are at least this share of all the devices that hold a token there. Otherwise each of them is asked alone.
define('GP_AP_NEXT_SHARE', 0.5);
define('GP_AP_DROP_COOKIES', 3);        // a dropper: at least this many cookies ...
define('GP_AP_DROP_OVERLAP', 0.1);      // ... at most this share of them used at the same time as another (people overlap, one program does not) ...
define('GP_AP_DROP_NEW', 0.8);          // ... and this share of the product pages opened were new (people meet on the popular ones)
// The self-check. Programs hardly ever solve the CAPTCHA (analyzer/ownerlabels.py calls a rule under 5 % unsolved); most people do.
define('GP_AP_REAL_SHARE', 0.2);
define('GP_AP_HELD_AGE', 86400);        // an action that stood this long without a sign of a person held: it gives labels
define('GP_AP_HELD_HITS', 10);          // ... for visitors who went on after this many answers; one who left says nothing
define('GP_AP_LABELS_MAX', 5000);
define('GP_AP_LABELS_KEEP', 5184000);   // 60 days
define('GP_AP_PREVIEW_DAYS', 7);        // today and the six days before

function gp_ap_modes() { return array('off', 'preview', 'on'); }

// ------------------------------------------------------------------ the state

function gp_ap_blank() {
	return array('v' => 1, 'mode' => 'preview', 'at' => 0, 'groups_at' => 0, 'checked' => 0, 'seconds' => 0.0, 'error' => '', 'redis' => true, 'active' => array(),
		'ended' => array(), 'no_repeat' => array(), 'day' => array('d' => '', 'n' => 0, 'left' => 0), 'left' => array(), 'people' => null, 'notype' => array());
}

// The stored state; a missing file (the first run after the update) is Preview with nothing done.
function gp_ap_state() {
	$s = gp_derived_read('autopilot');
	$s = (is_array($s) ? $s : array()) + gp_ap_blank();
	if (!in_array($s['mode'], gp_ap_modes(), true)) { $s['mode'] = 'preview'; }
	foreach (array('active', 'ended', 'no_repeat', 'left', 'day', 'notype') as $k) { if (!is_array($s[$k])) { $s[$k] = gp_ap_blank()[$k]; } }
	return $s;
}

// Read, change, write under the lock. $fn gets the state by reference; its return value is passed on. Returns null when it could not be written.
function gp_ap_tx(callable $fn) {
	$old = umask(0077);
	$lock = @fopen(gv_panel_data_path('autopilot.lock'), 'c');
	umask($old);
	if (!$lock || !flock($lock, LOCK_EX)) { if ($lock) { fclose($lock); } return null; }
	try {
		$st = gp_ap_state();
		$r = $fn($st);
		$ok = gp_derived_write('autopilot', $st);
	} finally {
		flock($lock, LOCK_UN);
		fclose($lock);
	}
	return $ok ? ($r === null ? true : $r) : null;
}

function gp_ap_audit($event, $actor, $ip, $key, $old, $new) {
	gp_audit_append(array('event' => $event, 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => (string)$key, 'old' => $old, 'new' => $new));
}

// ------------------------------------------------------------------ who is never touched

// The names of the crawlers the guard knows how to verify (known_bots by reverse DNS or network, bot_ranges by the operator's own list:
// Google, Bing, Meta, ClaudeBot, GPTBot, OAI-SearchBot, PerplexityBot, ...) and of the link-preview fetchers.
function gp_ap_crawler_names() {
	static $names = null;
	if ($names === null) {
		$c = gp_cfg();
		$names = array_map('strtolower', array_merge(array_values((array)($c['known_bots'] ?? array())), array_map('strval', array_keys((array)($c['bot_ranges'] ?? array()))),
			array_values((array)($c['preview_bots'] ?? array()))));
		$names = array_values(array_unique(array_filter($names, 'strlen')));
	}
	return $names;
}
function gp_ap_claims_crawler($ua) {
	foreach (gp_ap_crawler_names() as $n) { if (stripos((string)$ua, $n) !== false) { return true; } }
	return false;
}

// mobile | home | datacentre | '' (not known).
function gp_ap_net_kind($asn, $ip) {
	if (gp_override_shared_ip($ip) !== null || isset(gp_mobile_asns()[(int)$asn])) { return 'mobile'; }
	$k = gp_asn_kinds();
	return isset($k[(int)$asn]) ? (string)$k[(int)$asn][0] : '';
}

// Why an address must be left alone whatever it does ('' = it may be acted on): an enforced allow list, or the server itself.
function gp_ap_ip_safe($ip) {
	if (gp_iplists_allow_cover($ip) !== '') { return 'allow'; }
	return in_array((string)$ip, array_map('strval', (array)gv_server_addresses()), true) ? 'server' : '';
}

// What the owner has said about an address or a device: '' | allow (an allow override in force) | human (a label).
function gp_ap_owner_safe($who) {
	$p = gp_override_peek('allow', $who);
	if (is_array($p) && $p[0] !== '') { return 'allow'; }
	return gp_gt_get($who) === 0 ? 'human' : '';
}

function gp_ap_id($ts) { return (int)$ts * 1000 * GP_LX_ID_MUL; }

// What a scope's requests say about who must not be touched ('' = nothing): a verified crawler or a claim the guard has not refuted, the
// owner's allow override, staff. $where: SQL over requests r.
function gp_ap_rows_safe($db, $where, array $args) {
	$r = $db->one("SELECT SUM(r.botv = 'ok' OR r.act = 'allow_bot') AS good, SUM(r.ovr = 'allow' OR r.act = 'allow_override') AS allowed, SUM(r.rs LIKE '%STAFF%') AS staff
		FROM requests r WHERE $where", $args);
	if ((int)$r['good'] > 0) { return 'crawler'; }
	if ((int)$r['staff'] > 0) { return 'staff'; }                    // logged as allow_override as well
	if ((int)$r['allowed'] > 0) { return 'allow'; }
	foreach ($db->all("SELECT DISTINCT u.ua AS ua FROM requests r JOIN ua u ON u.ua_id = r.ua_id WHERE $where AND COALESCE(r.botv, '') != 'bad' LIMIT 500", $args) as $u) {
		if (gp_ap_claims_crawler($u['ua'])) { return 'crawler'; }
	}
	return '';
}

// ------------------------------------------------------------------ what people read (the limit of decision 3)

// The different product pages one visitor's rows opened and got. A GET for the full address of a product is one, whatever its headers said
// (2026.12.42, as in the reading allowance): a script that opens some pages and fetches others reads both. $rows: requests with p, m, q, act, tok, botv, sh, aj.
// $both false: as until 2026.12.41, only the larger of the two numbers.
function gp_ap_products(array $rows, array $sec, $both = true) {
	$v = array();
	foreach ($rows as $r) { if ($both && (int)$r['aj'] === 1 && (string)$r['m'] === 'GET' && gp_al_row($r)[0] === 'product') { $r['aj'] = 0; } gp_visit_add($v, $r, $sec); }
	$n = array();
	foreach (gp_visits($v) as $x) { if ($x[0] === 'product' && ($x[2] & GP_V_IN)) { $n[$x[1]] = true; } }
	return $n;
}

function gp_ap_rows_sql($db) {
	return 'SELECT r.id AS id, r.dev AS dev, r.ip_id AS ip_id, r.ua_id AS ua_id, r.asn AS asn, r.cc AS cc, r.tl AS tl, ' . (gp_lx_has_cty($db) ? 'r.tt' : 'NULL') . ' AS tt, p.p AS p, ' . gp_visit_columns($db)
		. ' FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id';
}

// The most different product pages each of these devices opened on one day, and in one week (days and weeks as UTC counts them): array(device =>
// number, device => number, device => the day's number as it was counted until 2026.12.41), one per device seen.
function gp_ap_day_reads($db, array $devs, $from, $to) {
	$sec = array(gp_product_section(), gp_category_section());
	$day = array(); $week = array(); $was = array();
	foreach (array_chunk($devs, 400) as $chunk) {
		$cur = null; $rows = array(); $wk = array();
		$close = function () use (&$cur, &$rows, &$wk, &$day, &$week, &$was, $sec) {
			if ($cur === null) { return; }
			$n = gp_ap_products($rows, $sec);
			$day[$cur[0]] = max($day[$cur[0]] ?? 0, count($n));
			$was[$cur[0]] = max($was[$cur[0]] ?? 0, in_array(1, array_map('intval', array_column($rows, 'aj')), true) ? count(gp_ap_products($rows, $sec, false)) : count($n));
			$wk = ($wk[0] ?? null) === array($cur[0], intdiv($cur[1], 7)) ? array($wk[0], $wk[1] + $n) : array(array($cur[0], intdiv($cur[1], 7)), $n);
			$week[$cur[0]] = max($week[$cur[0]] ?? 0, count($wk[1]));
			$rows = array();
		};
		foreach ($db->each(gp_ap_rows_sql($db) . ' WHERE r.dev IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND r.id >= ? AND r.id < ? ORDER BY r.dev, r.id',
			array_merge($chunk, array(gp_ap_id($from), gp_ap_id($to)))) as $r) {
			$key = array((string)$r['dev'], intdiv((int)$r['ts'], 86400000));
			if ($cur !== $key) { $close(); $cur = $key; }
			$rows[] = $r;
		}
		$close();
	}
	return array($day, $week, $was);
}

// The people of a shop with too few confirmed payments: devices with a valid token that were served the checkout, whose score stayed low,
// that did not flood the basket, and the devices the owner labelled human. Weaker than a payment (a bot can open the checkout), so the
// limit is taken from their 95th percentile, not from the top.
function gp_ap_likely_people($db, $from, $to) {
	$ids = array(); $front = array();
	foreach ($db->each("SELECT path_id, p FROM paths WHERE p LIKE '/checkout%' OR p LIKE '/index.php%' OR p = '/'") as $p) {
		if (gp_shop_page($p['p'], '') === 'checkout') { $ids[] = (int)$p['path_id']; } elseif (strncmp((string)$p['p'], '/checkout', 9) !== 0) { $front[] = (int)$p['path_id']; }
	}
	$out = array();
	$flood = gp_flooders($db, $to - 86400);
	foreach (array(array(array_slice($ids, 0, 500), ''), array($front, " AND (r.q LIKE '%route=checkout/%' OR r.q LIKE '%route=newcheckout/%' OR r.q LIKE '%route=quickcheckout/%') AND r.q NOT LIKE '%route=checkout/cart%'")) as $x) {
		if (!$x[0]) { continue; }
		foreach ($db->each('SELECT r.dev AS dev, r.ip_id AS ip, r.ua_id AS ua, MAX(r.sc) AS sc FROM requests r WHERE r.path_id IN (' . implode(',', $x[0]) . ') AND r.id >= ? AND r.id < ?'
			. " AND r.tok = 'v' AND r.dev IS NOT NULL AND " . gp_served_sql() . $x[1] . ' GROUP BY r.dev', array(gp_ap_id($from), gp_ap_id($to))) as $r) {
			if ((int)$r['sc'] < GP_WRONG_MAX_SCORE && !isset($flood[(int)$r['ip'] . ':' . (int)$r['ua']])) { $out[(string)$r['dev']] = true; }
		}
	}
	foreach (gp_gt_read(true) as $id => $label) {
		if ($label === 0 && filter_var((string)$id, FILTER_VALIDATE_IP) === false) { $out[(string)$id] = true; } elseif ($label === 1) { unset($out[(string)$id]); }
	}
	return $out;
}

// How much people read. Of a group of people: $share of them read at most top a day and week_top a week. The limits: GP_AP_FAR_MORE times that,
// and for a week never less than top on every one of its seven days, or a customer who comes back every day meets the limit without ever
// reading more than others do (2026.12.38).
function gp_ap_top(array $n, $share) { $n = array_values(array_filter($n)); sort($n); return $n ? (int)$n[max(0, (int)ceil($share * count($n)) - 1)] : 0; }
function gp_ap_limits(array $day, array $week, $share) {
	$top = gp_ap_top($day, $share); $wtop = gp_ap_top($week, $share);
	return array('n' => count(array_filter($day)), 'top' => $top, 'limit' => GP_AP_FAR_MORE * $top, 'week_top' => $wtop, 'week_limit' => max(GP_AP_FAR_MORE * $wtop, 7 * $top));
}

// The higher of what the confirmed customers (gp_ap_limits, 99th percentile) and the likely people (95th) allow, until there are
// GP_AP_PEOPLE_SURE confirmed ones: of 30 people the 99th percentile is simply the busiest one. A side with too few people does not count.
// Returns the day's and the week's numbers, each from the side with the higher limit, with source 'paid' | 'likely' | 'both' | ''.
function gp_ap_limits_pick(array $paid, array $likely) {
	$sides = array();
	foreach (array('paid' => $paid, 'likely' => $paid['n'] >= GP_AP_PEOPLE_SURE ? array('n' => 0) : $likely) as $name => $x) { if ($x['n'] >= GP_AP_PEOPLE_MIN && $x['top'] >= 1) { $sides[$name] = $x; } }
	if (!$sides) { return array('source' => '', 'n' => max($paid['n'], $likely['n'] ?? 0), 'top' => 0, 'limit' => 0, 'week_top' => 0, 'week_limit' => 0); }
	$out = reset($sides);
	foreach ($sides as $x) {
		if ($x['limit'] > $out['limit']) { $out['limit'] = $x['limit']; $out['top'] = $x['top']; }
		if ($x['week_limit'] > $out['week_limit']) { $out['week_limit'] = $x['week_limit']; $out['week_top'] = $x['week_top']; }
	}
	return array('source' => count($sides) > 1 ? 'both' : (string)key($sides), 'n' => reset($sides)['n'], 'n_likely' => $sides['likely']['n'] ?? 0) + $out;
}

// Where the numbers come from, for the page: 'paid' and 'likely' => array(n (people), top (what $share of them read at most on their busiest day),
// more (how many of them read more than that), max (the busiest one), was (top as it was counted until 2026.12.41; null = not counted then)). Pure.
function gp_ap_side(array $day, $share, ?array $was = null) {
	$n = array_filter($day); $top = gp_ap_top($day, $share);
	return array('n' => count($n), 'top' => $top, 'more' => count(array_filter($n, function ($x) use ($top) { return $x > $top; })), 'max' => $n ? (int)max($n) : 0, 'was' => $was === null ? null : gp_ap_top($was, $share));
}

// The owner's cap on the limit (allowance.free_products, 2026.12.43; 0 = none): the smaller of the two for a day, and seven such days for a week.
// 'measured' and 'week_measured' keep what the people gave, so a changed setting counts at once. Not measured stays not measured. Pure.
function gp_ap_capped(array $p, $cap) {
	$p['measured'] = (int)($p['measured'] ?? $p['limit']); $p['week_measured'] = (int)($p['week_measured'] ?? ($p['week_limit'] ?? 0));
	$c = function ($x, $m) { return $m > 0 && $x > 0 ? min($x, $m) : $x; };
	$p['limit'] = $c($p['measured'], (int)$cap); $p['week_limit'] = $c($p['week_measured'], 7 * (int)$cap);
	return $p;
}

// array(at, v, source, n (people counted; of 'both': confirmed customers) , n_likely, top (what the busiest of them read in a day), limit (0 = not
// known: decision 3 does nothing), week_top and week_limit (the same for a week: a slow reader stays under the day's limit), measured and
// week_measured (the limits without the owner's cap), sides (gp_ap_side)).
function gp_ap_people($db, array $set, $now, ?array $old = null) {
	$cap = (int)gp_cfg()['allowance']['free_products'];
	if (is_array($old) && ($old['v'] ?? 1) === 4 && $now - (int)($old['at'] ?? 0) < ($old['limit'] > 0 ? GP_AP_PEOPLE_TTL : 3600)) { return gp_ap_capped($old, $cap); }
	$sides = array();
	$of = function (array $devs, $share, $name) use ($db, $now, &$sides) {
		list($day, $week, $was) = gp_ap_day_reads($db, array_slice(array_map('strval', array_keys($devs)), -GP_AP_PEOPLE_MAX), $now - 30 * 86400, $now);
		$sides[$name] = gp_ap_side($day, $share, $was);
		return gp_ap_limits($day, $week, $share);
	};
	$paid = $of($set['devs'], 0.99, 'paid');
	// The confirmed ones are people as well: they count among the likely ones.
	$likely = $paid['n'] >= GP_AP_PEOPLE_SURE ? array('n' => 0) : $of(gp_ap_likely_people($db, $now - 7 * 86400, $now) + $set['devs'], 0.95, 'likely');
	return gp_ap_capped(array('at' => $now, 'v' => 4, 'sides' => $sides) + gp_ap_limits_pick($paid, $likely), $cap);
}

// ------------------------------------------------------------------ the decisions

// What a decision needs to know, worked out once per run. $st: the state (the setting's own memory).
function gp_ap_context($db, array $st, $now) {
	$m = gp_marks($now, 10.0);
	$set = gp_marks_set($m['marks'], $db);
	$rested = array();
	foreach ($st['ended'] as $a) { if ($a['end'] === 'solved' && $now - (int)$a['ended'] < GP_AP_REST) { $rested[$a['key']] = true; } }
	return array('now' => $now, 'rested' => $rested, 'types_on' => count(gp_ct_choices()) > 1, 'ended' => $st['ended'], 'next' => array(), 'marks' => $m['marks'], 'set' => $set, 'people' => gp_ap_people($db, $set, $now, $st['people'] ?? null),
		'no_repeat' => $st['no_repeat'], 'active' => $st['active'], 'rules' => gp_rules_state()['rules'], 'checks_on' => !empty(gp_cfg()['enforce']['challenge']));
}

function gp_ap_group_key(array $g) { return 'grp:' . md5($g['ua'] . '|' . (($g['by'] ?? 'net') === 'cc' ? 'cc:' . $g['cc'] : (int)$g['asn'])); }

// The full kind of an override Autopilot made: its CAPTCHA type is part of it (decision 4).
function gp_ap_kind(array $a) { return (string)($a['okind'] ?? $a['act']); }

// Whether an undone action keeps decision 4 away. That real people solved the CAPTCHA of another decision does not: solving one is what
// decision 4 is about, and it looks at what each of them read.
function gp_ap_barred(array $s, $key, $now) {
	if (($s['no_repeat'][$key] ?? 0) <= $now) { return false; }
	foreach ($s['ended'] as $a) { if ($a['key'] === $key) { return !($a['end'] === 'undone' && $a['reason'] === 'solved'); } }
	return true;
}

// The action of decision 4 in force that asks this client for a type already ('' = none): its device, its address, or its browser there.
function gp_ap_next_covers(array $active, $dev, $ip, $ua, $asn, $cc) {
	foreach ($active as $key => $a) {
		if ((int)$a['d'] !== 4) { continue; }
		if (is_array($a['g'] ?? null)) { if ($a['g']['ua'] === (string)$ua && ($a['g']['by'] === 'cc' ? $a['g']['cc'] === (string)$cc : (int)$a['g']['asn'] === (int)$asn)) { return $key; } }
		elseif ($a['who'] === (string)$dev || $a['who'] === (string)$ip) { return $key; }
	}
	return '';
}

// Everything the four decisions would do for the requests of [$from, $to): array('do' => items, 'left' => what was left alone and why).
// $live: judged now, so an address that has already stopped is not acted on. An item: key, d (1 | 2 | 3 | 4), kind (stubborn | group | reader |
// dropper), act (deny | captcha | rule), of decision 4 also ctype and celse (the type, and what takes its place) and okind (the override), who (address or device), g (a group), asn, cc, n (requests or visits), why (numbers for the
// sentence), devs (a dropper's cookies).
function gp_ap_decide($db, array $cx, array $groups, $from, $to, $live = true) {
	$out = array('do' => array(), 'left' => array());
	$leave = function ($who, $why, $kind) use (&$out) { if (count($out['left']) < 100) { $out['left'][] = array('who' => $who, 'why' => $why, 'kind' => $kind); } };
	$next = array();
	if ($cx['types_on'] && $cx['people']['limit'] > 0) { $next = gp_ap_decide_next($db, $cx, $groups, $from, $to, $leave); }
	gp_ap_decide_groups($db, $cx, $groups, $to, $out, $leave);
	gp_ap_decide_stubborn($db, $cx, $from, $to, $live, $out, $leave);
	if ($cx['people']['limit'] > 0) { gp_ap_decide_readers($db, $cx, $from, $to, $live, $out, $leave); }
	$out['do'] = array_merge($out['do'], $next);
	return $out;
}

// Decision 4. Returns its items, and puts what it handled into $cx['next'] (keys of clients): the other decisions leave those alone.
function gp_ap_decide_next($db, array &$cx, array $groups, $from, $to, callable $leave) {
	$do = array();
	// While the reading allowance is on, a solve buys pages: what it bought is not "carried on".
	$more = gp_al_mode() === 'on' ? array_sum(gv_al_packs(gp_cfg())) : 0;
	$queue = gp_ct_carried($db, array('limit' => $cx['people']['limit'] + $more, 'week_limit' => $cx['people']['week_limit'] + 7 * $more) + $cx['people'], $cx['set'], $groups, $cx['rules'], $to, $from);
	while (($it = array_shift($queue)) !== null) {
		$key = $it['key']; $grp = $it['kind'] === 'group';
		$who = $grp ? $it['g'] : $it['who'];
		$members = (array)($it['members'] ?? array());
		if ($grp) {
			// Who else has this browser there: a customer, or many who read like people. Then each of the devices is asked alone.
			$cc = $it['g']['by'] === 'cc'; $wide = false;
			foreach ($cx['marks'] as $m) {
				if ($m['who'] !== 'browser' || $m['ua'] !== $it['g']['ua'] || $m['ts'] >= $to) { continue; }
				$at = gp_ap_where($db, (string)$m['ip']);
				if ($cc ? $at[1] === $it['g']['cc'] : $at[0] === (int)$it['g']['asn']) { $wide = 'paid'; break; }
			}
			// A group whose devices do not each read too much: only when the group reads more different pages than other visitors do in as many
			// page views (the scraper rule). Together many people read a lot as well.
			if ($wide === false && $it['sign'] !== 'walk') {
				$n = $it['sign'] !== 'alone' ? 0 : (int)$db->val("SELECT COUNT(DISTINCT dev) FROM requests WHERE ua_id = (SELECT ua_id FROM ua WHERE ua = ?) AND asn = ? AND id >= ? AND id < ? AND tok = 'v' AND dev IS NOT NULL",
					array($it['g']['ua'], (int)$it['g']['asn'], gp_ap_id($to - GP_CT_DAYS * 86400), gp_ap_id($to)));
				if ($n === 0 || $it['why']['devs'] < GP_AP_NEXT_SHARE * $n) { $wide = 'spread'; }
			}
			if ($wide === false && $members && $it['second'] > 0 && $to - $it['second'] < GP_AP_REST) { $wide = 'second'; }
			if ($wide !== false) {
				if ($members) { $queue = array_merge($members, $queue); } else { $leave($who, $wide, 'group'); }
				continue;
			}
		}
		$cx['next'][$key] = true;
		foreach ($members as $m) { $cx['next'][$m['key']] = true; }
		$a = $cx['active'][$key] ?? null;
		if ($a !== null && ((int)$a['d'] === 4 || $a['act'] === 'deny')) { continue; }
		$ua = $grp ? $it['g']['ua'] : (isset($it['ua_id']) ? (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$it['ua_id'])) : '');
		if (gp_ap_next_covers($cx['active'], $it['who'], $it['ip'] ?? '', $ua, $it['asn'], $it['cc']) !== '') { continue; }
		$type = gp_ct_next($it['types']);
		$why = '';
		if (gp_ap_barred($cx, $key, $cx['now'])) { $why = 'undone'; }
		if ($why === '' && !$grp) {
			// The address it was seen on: a payment from there with that browser (a reader), or any payment of the last week (an address).
			foreach ($cx['marks'] as $m) {
				if ($m['who'] === 'browser' && $m['ts'] < $to && ($it['kind'] === 'reader' ? $m['ip'] === $it['ip'] && $m['ua'] === $ua : $m['ip'] === $it['who'] && $m['ts'] >= $to - 7 * 86400)) { $why = 'paid'; break; }
			}
		}
		if ($why === '' && $type === '') { $why = 'notype'; }
		if ($why === '' && $it['second'] > 0 && $to - $it['second'] < GP_AP_REST) { $why = 'second'; }
		if ($why === '') { foreach ($cx['ended'] as $e) { if ($e['key'] === $key && (int)$e['d'] === 4 && $e['end'] === 'solved' && $cx['now'] - (int)$e['ended'] < GP_AP_REST) { $why = 'second'; break; } } }
		if ($why === '' && $it['asked'] !== '' && !in_array($it['asked'], $it['types'], true)) { $why = 'asked'; }
		if ($why === '' && $grp && gp_ct_rule_priority_safe(array_filter($cx['rules'], function ($r) use ($a) { return $a === null || $r['id'] !== ($a['rule'] ?? ''); }), $it['g'], $cx['now']) === 0) { $why = 'shadowed'; }
		if ($why !== '') { $leave($who, $why, $it['kind']); continue; }
		$ext = gv_ct_is_ext($type); $else = $ext ? gp_ct_else($it['types']) : '';
		$do[] = array('key' => $key, 'd' => 4, 'kind' => $it['kind'], 'act' => $grp ? 'rule' : 'captcha', 'who' => $it['who'], 'g' => $it['g'], 'asn' => (int)$it['asn'], 'cc' => (string)$it['cc'], 'n' => (int)$it['n'],
			'ctype' => $type, 'celse' => $else, 'why' => $it['why'] + array('top' => (int)$cx['people'][empty($it['why']['week']) ? 'top' : 'week_top'], 'source' => $cx['people']['source'], 'solved' => $it['types']))
			+ ($grp ? array() : array('okind' => 'captcha:' . $type . ($ext ? ':' . $else : ''))) + array_intersect_key($it, array('ip' => 1, 'ip_id' => 1, 'ua_id' => 1));
	}
	return $do;
}

// The owner's rules as they count here: one in monitor mode stops nobody, so it neither covers a group nor keeps the new rule behind it.
function gp_ap_rules_acting(array $rules) {
	foreach ($rules as $i => $r) { if (($r['mode'] ?? '') !== 'enforce' && in_array($r['action'] ?? '', array('captcha', 'block'), true)) { $rules[$i]['action'] = 'log'; } }
	return $rules;
}

// The network and country of an address: as its requests were logged, else from the panel's own files. The log comes first because the
// groups are made from it, and because a shop without those files would otherwise find no confirmed customer in any group.
function gp_ap_where($db, $ip) {
	static $memo = array();
	if (!isset($memo[$ip])) {
		if (count($memo) > 20000) { $memo = array(); }
		$r = $db->one('SELECT r.asn AS asn, r.cc AS cc FROM requests r WHERE r.ip_id = (SELECT ip_id FROM ips WHERE ip = ?) AND r.asn > 0 LIMIT 1', array($ip));
		$memo[$ip] = array((int)($r['asn'] ?? 0) ?: (int)gv_geo_asn($ip, true), (string)($r['cc'] ?? '') ?: (string)gv_geo_country($ip, true));
	}
	return $memo[$ip];
}

function gp_ap_decide_groups($db, array $cx, array $groups, $to, array &$out, callable $leave) {
	$rules = gp_ap_rules_acting($cx['rules']);
	foreach ($groups as $g) {
		if (empty($g['sus']) || !empty($g['covered']) || gp_group_stopped($g) || (string)$g['ua'] === '') { continue; }
		$cc = ($g['by'] ?? 'net') === 'cc';
		if ($cc ? (string)$g['cc'] === '' : (int)$g['asn'] <= 0) { continue; }
		if (gp_group_rule_of($g, $rules, $cx['now']) !== null) { continue; }
		$key = gp_ap_group_key($g);
		$who = array('ua' => $g['ua'], 'by' => $g['by'] ?? 'net', 'asn' => (int)$g['asn'], 'cc' => (string)$g['cc'], 'nets' => (int)($g['nets'] ?? 0));
		if (isset($cx['active'][$key]) || isset($cx['next'][$key])) { continue; }
		if (($cx['no_repeat'][$key] ?? 0) > $cx['now']) { $leave($who, 'undone', 'group'); continue; }
		if (gp_ap_claims_crawler($g['ua'])) { $leave($who, 'crawler', 'group'); continue; }
		// A confirmed customer of the last 30 days with this browser from there: a CAPTCHA would meet people like them.
		$paid = false;
		foreach ($cx['marks'] as $m) {
			if ($m['who'] !== 'browser' || $m['ua'] !== $g['ua'] || $m['ts'] >= $to) { continue; }
			$at = gp_ap_where($db, (string)$m['ip']);
			if ($cc ? $at[1] === $g['cc'] : $at[0] === (int)$g['asn']) { $paid = true; break; }
		}
		if ($paid) { $leave($who, 'paid', 'group'); continue; }
		if (gp_case_rule_place($g, $rules, $cx['checks_on'], $cx['now'])['first'] !== null) { $leave($who, 'shadowed', 'group'); continue; }
		$out['do'][] = array('key' => $key, 'd' => 2, 'kind' => 'group', 'act' => 'rule', 'who' => '', 'g' => $who, 'asn' => (int)$g['asn'], 'cc' => (string)$g['cc'], 'n' => (int)$g['n'],
			'why' => array('ips' => (int)$g['ips'], 'shop' => (int)$g['shop'], 'pages' => (int)$g['pages'], 'in' => (int)$g['in'], 'sign' => (string)$g['sign'], 'like' => $g['like'],
				'passed' => (int)$g['passed'], 'known' => (int)$g['passed'] + (int)$g['failed']), 'mix' => (array)($g['mix'] ?? array()));
	}
}

function gp_ap_decide_stubborn($db, array $cx, $from, $to, $live, array &$out, callable $leave) {
	$a = gp_ap_id($from); $b = gp_ap_id($to);
	$hour = 3600 * 1000 * GP_LX_ID_MUL;
	foreach ($db->all("SELECT ip_id, COUNT(*) AS chk, COUNT(DISTINCT id / $hour) AS hrs, MAX(ts) AS last FROM requests WHERE act = 'challenge' AND id >= ? AND id < ? AND COALESCE(sh, 0) = 0
			GROUP BY ip_id HAVING COUNT(*) >= ? AND COUNT(DISTINCT id / $hour) >= ? ORDER BY COUNT(*) DESC LIMIT 1000", array($a, $b, GP_AP_STUBBORN_CHECKS, GP_AP_STUBBORN_HOURS)) as $c) {
		if ($live && intdiv((int)$c['last'], 1000) < $to - GP_AP_STUBBORN_QUIET) { continue; }
		$id = (int)$c['ip_id'];
		$r = $db->one("SELECT COUNT(*) AS n, SUM(tok = 'v' OR act = 'token_issued') AS ok, MAX(asn) AS asn, MAX(cc) AS cc, COUNT(DISTINCT ua_id) AS uas FROM requests WHERE ip_id = ? AND id >= ? AND id < ?", array($id, $a, $b));
		if ((int)$r['ok'] > 0) { continue; }                   // somebody passes the check there: not this decision's case
		$ip = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array($id));
		$key = 'ip:' . $ip;
		if ($ip === '' || isset($cx['active'][$key]) || isset($cx['next'][$key])) { continue; }
		foreach ($cx['active'] as $x) { if ((int)$x['d'] === 4 && ($x['ip'] ?? '') === $ip) { continue 2; } }          // a device there does not pass the type it was given: no more than that
		if (($cx['no_repeat'][$key] ?? 0) > $cx['now']) { $leave($ip, 'undone', 'stubborn'); continue; }
		$why = gp_ap_ip_safe($ip) ?: gp_ap_owner_safe($ip);
		if ($why === '') { $why = gp_ap_rows_safe($db, 'r.ip_id = ? AND r.id >= ? AND r.id < ?', array($id, $a, $b)); }
		if ($why === '') {
			foreach ($cx['marks'] as $m) { if ($m['who'] === 'browser' && $m['ip'] === $ip && $m['ts'] < $to && $m['ts'] >= $to - 7 * 86400) { $why = 'paid'; break; } }
		}
		if ($why !== '') { $leave($ip, $why, 'stubborn'); continue; }
		$asn = (int)$r['asn'] ?: (int)gv_geo_asn($ip, true);
		$net = gp_ap_net_kind($asn, $ip);
		// A block cannot find out that it is wrong: a new visitor has no token, and a blocked one cannot get one. So it is only for a network known
		// to be a data centre, where nobody has passed the check all week (a VPN, a company). Everybody else can solve a CAPTCHA.
		$seen = !in_array($net, array('mobile', 'home'), true) && $db->one("SELECT 1 AS x FROM requests WHERE ip_id = ? AND id >= ? AND id < ? AND tok = 'v' LIMIT 1", array($id, gp_ap_id($to - 7 * 86400), $b)) !== null;
		// Nor where a CAPTCHA was solved in the last 30 days: carrying on after that gets the next type, never a block (decision 4).
		$seen = $seen || (gp_lx_has_cty($db) && $db->one("SELECT 1 AS x FROM requests WHERE ip_id = ? AND id >= ? AND id < ? AND cap = 'ok' LIMIT 1", array($id, gp_ap_id($to - GP_CT_KNOWN * 86400), $b)) !== null);
		$out['do'][] = array('key' => $key, 'd' => 1, 'kind' => 'stubborn', 'act' => $net === 'datacentre' && !$seen ? 'deny' : 'captcha', 'who' => $ip, 'asn' => $asn,
			'cc' => (string)($r['cc'] ?? '') ?: (string)gv_geo_country($ip, true), 'n' => (int)$r['n'], 'why' => array('checks' => (int)$c['chk'], 'uas' => (int)$r['uas'], 'net' => $seen ? 'seen' : $net));
	}
}

function gp_ap_decide_readers($db, array $cx, $from, $to, $live, array &$out, callable $leave) {
	$a = gp_ap_id($from); $b = gp_ap_id($to);
	$limit = (int)$cx['people']['limit']; $week = (int)$cx['people']['week_limit'];
	$sec = array(gp_product_section(), gp_category_section());
	$base = 'FROM requests r WHERE r.id >= ? AND r.id < ? AND r.tok = \'v\' AND r.dev IS NOT NULL AND ' . gp_served_sql();
	$readers = array();
	foreach ($db->all("SELECT r.dev AS dev, COUNT(*) AS c $base GROUP BY r.dev HAVING COUNT(*) > ? ORDER BY COUNT(*) DESC LIMIT 5000", array($a, $b, min($limit, intdiv($week, 7)))) as $c) {
		$dev = (string)$c['dev'];
		$rows = $db->all(gp_ap_rows_sql($db) . ' WHERE r.dev = ? AND r.id >= ? AND r.id < ? ORDER BY r.id LIMIT 100000', array($dev, $a, $b));
		$n = count(gp_ap_products($rows, $sec));
		$span = '';
		if ($n <= $limit) {
			// A slow one stays under the day's limit every day; over the week it does not.
			if ($n * 7 < $week) { continue; }
			$rows = $db->all(gp_ap_rows_sql($db) . ' WHERE r.dev = ? AND r.id >= ? AND r.id < ? ORDER BY r.id LIMIT 200000', array($dev, gp_ap_id($to - 7 * 86400), $b));
			$n = count(gp_ap_products($rows, $sec));
			if ($n <= $week) { continue; }
			$span = 'week_';
		}
		$readers[$dev] = true;
		$key = 'dev:' . $dev;
		if (isset($cx['active'][$key]) || isset($cx['next'][$key])) { continue; }
		if (isset($cx['set']['devs'][$dev])) { $leave($dev, 'paid', 'reader'); continue; }
		if (($cx['no_repeat'][$key] ?? 0) > $cx['now']) { $leave($dev, 'undone', 'reader'); continue; }
		$last = end($rows);
		$ip = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$last['ip_id']));
		// Decision 4 asks it for a type of its own now: a CAPTCHA of any type on top would take that one's place.
		if (gp_ap_next_covers($cx['active'], $dev, $ip, (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$last['ua_id'])), (int)$last['asn'], (string)($last['cc'] ?? '')) !== '') { continue; }
		// Asked for one type of CAPTCHA by name (2026.12.39): what it solved before then says nothing about it.
		$asked = gp_ct_asked($cx['rules'], $dev, $ip, function () use ($db, $last) { return $db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$last['ua_id'])); }, (int)$last['asn'], (string)($last['cc'] ?? ''), $cx['now']);
		if ($asked === '' && isset($cx['rested'][$key])) { continue; }                 // it solved it; what is left of it here is its old device id
		// It solved a CAPTCHA: left alone. The token says so on each of its requests; in strong mode only while the pass lasts, so any one of the week counts.
		if ($db->one("SELECT 1 AS x FROM requests r WHERE dev = ? AND id >= ? AND " . gp_ct_solved_sql($asked) . " LIMIT 1", array($dev, gp_ap_id($to - GP_AP_REST))) !== null) { $leave($dev, 'solved', 'reader'); continue; }
		$why = gp_ap_ip_safe($ip) ?: (gp_ap_owner_safe($dev) ?: gp_ap_owner_safe($ip)) ?: gp_ap_rows_safe($db, 'r.dev = ? AND r.id >= ? AND r.id < ?', array($dev, $a, $b));
		if ($why !== '') { $leave($dev, $why, 'reader'); continue; }
		$out['do'][] = array('key' => $key, 'd' => 3, 'kind' => 'reader', 'act' => 'captcha', 'who' => $dev, 'ip' => $ip, 'ip_id' => (int)$last['ip_id'], 'ua_id' => (int)$last['ua_id'],
			'asn' => (int)$last['asn'] ?: (int)gv_geo_asn($ip, true), 'cc' => (string)gv_geo_country($ip, true), 'n' => count($rows),
			'why' => array('pages' => $n, 'limit' => (int)$cx['people'][$span . 'limit'], 'top' => (int)$cx['people'][$span . 'top'], 'source' => $cx['people']['source'], 'week' => $span !== ''));
	}
	// A cookie thrown away is a new device with nothing read yet. One program using one cookie after another on one address is still one
	// reader: its cookies do not overlap in time and hardly any product page comes twice. People who share an address do both.
	foreach ($db->all("SELECT r.ip_id AS ip_id, r.ua_id AS ua_id, COUNT(DISTINCT r.dev) AS devs $base GROUP BY r.ip_id, r.ua_id HAVING COUNT(*) > ? AND COUNT(DISTINCT r.dev) >= ?
			ORDER BY COUNT(*) DESC LIMIT 1000", array($a, $b, $limit, GP_AP_DROP_COOKIES)) as $c) {
		$rows = array(); $span = array(); $by = array(); $asked = null;
		foreach ($db->each(gp_ap_rows_sql($db) . " WHERE r.ip_id = ? AND +r.ua_id = ? AND r.id >= ? AND r.id < ? AND r.tok = 'v' AND r.dev IS NOT NULL ORDER BY r.id LIMIT 100000",
			array((int)$c['ip_id'], (int)$c['ua_id'], $a, $b)) as $r) {
			$dev = (string)$r['dev'];
			if (isset($readers[$dev])) { continue; }                                    // decided above
			if ((string)$r['tl'] === 'c') {                                              // it solved a CAPTCHA, of the type it is asked for if one is named
				$asked = $asked ?? gp_ct_asked($cx['rules'], '', (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$c['ip_id'])),
					(string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$c['ua_id'])), (int)$r['asn'], (string)($r['cc'] ?? ''), $cx['now']);
				if ($asked === '' || gp_ct_solved_tt($asked, $r['tt'])) { continue; }
			}
			$rows[] = $r; $by[$dev][] = $r;
			$span[$dev] = array($span[$dev][0] ?? (int)$r['ts'], (int)$r['ts']);
		}
		if (count($span) < GP_AP_DROP_COOKIES) { continue; }
		$n = count(gp_ap_products($rows, $sec));
		if ($n <= $limit) { continue; }
		$opened = 0;
		foreach ($by as $rs) { $opened += count(gp_ap_products($rs, $sec)); }
		if ($n < GP_AP_DROP_NEW * $opened || gp_ap_overlap($span)) { continue; }
		$ip = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$c['ip_id']));
		$key = 'ip:' . $ip;
		if (isset($cx['active'][$key]) || isset($cx['next'][$key])) { continue; }
		if ($live && intdiv((int)end($rows)['ts'], 1000) < $to - GP_AP_STUBBORN_QUIET) { continue; }
		$asn = (int)$rows[0]['asn'] ?: (int)gv_geo_asn($ip, true);
		$why = ($cx['no_repeat'][$key] ?? 0) > $cx['now'] ? 'undone' : (gp_ap_ip_safe($ip) ?: gp_ap_owner_safe($ip));
		if ($why === '') { $why = gp_ap_rows_safe($db, 'r.ip_id = ? AND r.id >= ? AND r.id < ?', array((int)$c['ip_id'], $a, $b)); }
		if ($why === '') { foreach (array_keys($span) as $dev) { if (isset($cx['set']['devs'][$dev])) { $why = 'paid'; break; } } }
		// Many people may be behind a mobile address: it gets no CAPTCHA for what one browser there does. Each cookie is still judged alone.
		if ($why === '' && gp_ap_net_kind($asn, $ip) === 'mobile') { $why = 'mobile'; }
		if ($why !== '') { $leave($ip, $why, 'dropper'); continue; }
		$out['do'][] = array('key' => $key, 'd' => 3, 'kind' => 'dropper', 'act' => 'captcha', 'who' => $ip, 'asn' => $asn, 'cc' => (string)gv_geo_country($ip, true), 'n' => count($rows),
			'why' => array('pages' => $n, 'limit' => $limit, 'top' => (int)$cx['people']['top'], 'source' => $cx['people']['source'], 'cookies' => count($span)),
			'devs' => array_slice(array_map('strval', array_keys($span)), 0, 200));
	}
}

// Whether the visits of several cookies of one browser on one address are those of several people: more than GP_AP_DROP_OVERLAP of them were used
// while another was. $span: array(first, last) per cookie, in the order they were first used. Also asked by the reading allowance. Pure.
function gp_ap_overlap(array $span) {
	$over = 0; $until = null;
	foreach ($span as $s) { if ($until !== null && $s[0] < $until) { $over++; } $until = max((int)$until, $s[1]); }
	return $over > GP_AP_DROP_OVERLAP * count($span);
}

// ------------------------------------------------------------------ doing and removing

// Set a temporary override only where the owner has none on that address or device, of any kind (SET ... NX: a decision the owner makes in
// the same second wins). 'ok' | 'owner' | 'redis'.
function gp_ap_override_put($act, $who, $ttl) {
	$conn = gp_redis();
	if (!$conn) { return 'redis'; }
	$kv = gp_override_key($act, $who);
	foreach (array('allow', 'deny', 'challenge') as $k) {                       // 'challenge' also holds the CAPTCHAs, of any type
		$v = gv_r_get($conn, gp_override_key($k, $who)[0]);
		if ($v === false) { return 'redis'; }
		if ($v !== null) { return 'owner'; }
	}
	gp_temp_stops_forget();
	$r = gv_redis_cmd($conn, array('SET', $kv[0], $kv[1], 'EX', (string)(int)$ttl, 'NX'));
	return $r === 'OK' ? 'ok' : ($r === null ? 'owner' : 'redis');
}

// Whether an override of Autopilot is still there as it was made: 'ours' | 'gone' | 'owner' (another kind, or a longer time than Autopilot gave) | 'redis'.
function gp_ap_override_state(array $a, $now) {
	$p = gp_override_peek(gp_ap_kind($a), $a['who']);
	if ($p === null || !gv_redis_alive(gp_redis())) { return 'redis'; }
	if ($p[0] === '') { return 'gone'; }
	return $p[0] === gp_ap_kind($a) && $p[1] <= $a['until'] - $now + 300 ? 'ours' : 'owner';
}

// The run id of the Redis server: a key that is gone from the same server was removed by somebody; from a restarted one it was lost.
function gp_ap_redis_run() {
	$conn = gp_redis();
	$i = $conn ? gv_redis_cmd($conn, array('INFO', 'server')) : null;
	return is_string($i) && preg_match('/^run_id:([0-9a-f]+)/m', $i, $m) ? $m[1] : '';
}

// What makes a rule still Autopilot's. Its place in the order is not part of it: moving any rule numbers them all again.
function gp_ap_rule_sig(array $r) { unset($r['priority'], $r['updated_at']); ksort($r); return md5((string)json_encode($r)); }
function gp_ap_rule_find($id) { foreach (gp_rules_state()['rules'] as $r) { if ($r['id'] === $id) { return $r; } } return null; }

// Make the rule of decision 2, or, with a type, the one of decision 4. Returns the stored rule or null.
function gp_ap_rule_make(array $g, array $mix, $now, $type = '', $else = '') {
	$st = gp_rules_state();
	$cc = $g['by'] === 'cc';
	$where = $cc ? (string)$g['cc'] : 'AS' . (int)$g['asn'];
	do { $id = 'ap-' . bin2hex(random_bytes(3)); } while (gp_ap_rule_find($id) !== null);
	$rule = array('id' => $id, 'name' => substr('Autopilot: ' . gp_ua_short($g['ua']) . ', ' . $where, 0, 80), 'enabled' => true, 'skip_verified_bots' => true, 'mode' => 'enforce',
		'action' => 'captcha', 'priority' => 100, 'ua' => array('op' => 'include', 'type' => 'exact', 'values' => array((string)$g['ua'])), 'path' => null,
		'country' => $cc ? array('op' => 'include', 'type' => 'code', 'values' => array((string)$g['cc'])) : null,
		'asn' => $cc ? null : array('op' => 'include', 'type' => 'number', 'values' => array((string)(int)$g['asn'])), 'expires_at' => $now + GP_AP_RULE_TTL, 'pow_bits' => 0,
		'note' => 'Made by Autopilot. It expires by itself. Edit it and it is yours: Autopilot leaves it alone from then on.', 'created_by' => 'autopilot', 'created_at' => $now, 'updated_at' => $now)
		+ ($type !== '' ? array('captcha_type' => $type) : array()) + ($else !== '' ? array('captcha_else' => $else) : array());
	$v = gv_rule_validate($rule, true);
	if (!$v[0]) { return null; }
	$rule = $v[1];
	$checks = !empty(gp_cfg()['enforce']['challenge']);
	$r = gp_rules_update(function ($rules) use (&$rule, $g, $mix, $checks, $now, $type) {
		if ($type !== '') {
			$rule['priority'] = gp_ct_rule_priority_safe($rules, $g, $now);
			if ($rule['priority'] === 0) { return 'rule_not_found'; }                  // the owner's rules changed while it was counting
			$rules[] = $rule;
			return $rules;
		}
		$rule['priority'] = gp_case_rule_place($g + array('mix' => $mix), gp_ap_rules_acting($rules), $checks, $now)['priority'];
		$rules[] = $rule;
		return $rules;
	}, 'rule_create', 'autopilot', '');
	return $r[0] ? gp_ap_rule_find($id) : null;
}

// Change (or, $fn null, delete) a rule of Autopilot, only while it is exactly as Autopilot left it. Returns the new rule, true (deleted) or null.
function gp_ap_rule_change($id, $sig, ?callable $fn) {
	$done = false;
	$r = gp_rules_update(function ($rules) use ($id, $sig, $fn, &$done) {
		foreach ($rules as $i => $x) {
			if ($x['id'] !== $id || gp_ap_rule_sig($x) !== $sig) { continue; }
			$done = true;
			if ($fn === null) { unset($rules[$i]); } else { $rules[$i] = $fn($x); }
			return array_values($rules);
		}
		return 'rule_not_found';
	}, $fn === null ? 'rule_delete' : 'rule_update', 'autopilot', '');
	return $r[0] && $done ? ($fn === null ? true : gp_ap_rule_find($id)) : null;
}

// Take one action back. true: it is gone (or was no longer Autopilot's); false: Redis does not answer or the rules file cannot be written.
function gp_ap_take_back(array $a, $actor, $ip, $now) {
	if ($a['act'] === 'rule') {
		$r = gp_ap_rule_find($a['rule']);
		if ($r === null || gp_ap_rule_sig($r) !== $a['sig']) { return true; }          // deleted, or the owner's now
		return gp_ap_rule_change($a['rule'], $a['sig'], null) === true;
	}
	$s = gp_ap_override_state($a, $now);
	if ($s === 'redis') { return $now >= $a['until']; }                            // its key has expired by itself by then
	if ($s !== 'ours') { return true; }
	return gp_override_restore($a['who'], gp_ap_kind($a), '', 0, $actor, $ip);
}

// Do one item. Returns the action to remember, or a word saying why not ('owner', 'redis', 'failed').
function gp_ap_do(array $it, $now, $run) {
	$a = array('key' => $it['key'], 'd' => $it['d'], 'kind' => $it['kind'], 'act' => $it['act'], 'who' => $it['who'], 'g' => $it['g'] ?? null, 'asn' => $it['asn'], 'cc' => $it['cc'],
		'made' => $now, 'until' => 0, 'why' => $it['why'], 'n' => $it['n'], 'run' => $run, 'hits' => 0, 'shown' => 0, 'solved' => 0, 'renewed' => 0, 'last' => $now);
	foreach (array('ip', 'ip_id', 'ua_id', 'devs', 'ctype', 'celse', 'okind') as $k) { if (isset($it[$k])) { $a[$k] = $it[$k]; } }
	if ($it['act'] === 'rule') {
		$r = gp_ap_rule_make($it['g'], $it['mix'] ?? array(), $now, $it['ctype'] ?? '', $it['celse'] ?? '');
		if ($r === null) { return 'failed'; }
		$a['rule'] = $r['id']; $a['sig'] = gp_ap_rule_sig($r); $a['until'] = (int)$r['expires_at'];
		return $a;
	}
	$ttl = $it['kind'] === 'reader' ? GP_AP_DEVICE_TTL : GP_AP_BLOCK_TTL;
	$r = gp_ap_override_put(gp_ap_kind($it), $it['who'], $ttl);
	if ($r !== 'ok') { return $r; }
	$a['until'] = $now + $ttl;
	gp_ap_audit('override_' . $it['act'], 'autopilot', '', $it['who'], null, array('ttl' => $ttl, 'why' => $it['kind']) + (isset($it['ctype']) ? array('captcha' => $it['ctype']) : array()) + (($it['celse'] ?? '') !== '' ? array('captcha_else' => $it['celse']) : array()));
	return $a;
}

// ------------------------------------------------------------------ the self-check

// What an action has done since it was made (a rule: in the last 24 h): array(hits (requests it acted on), recent (of those, in the last 6 h
// or, for a rule, 24 h), shown (visitors it acted on), solved (of those, visitors who solved the CAPTCHA), token (requests it blocked that
// held a valid token), paid (a confirmed customer among those it acted on), bots and people (identities as analyzer/logs.py session_key names them)).
function gp_ap_effect($db, array $a, array $cx, $now) {
	$out = array('hits' => 0, 'recent' => 0, 'shown' => 0, 'solved' => 0, 'token' => 0, 'paid' => false, 'bots' => array(), 'people' => array());
	$from = gp_ap_id($a['act'] === 'rule' ? max($a['made'], $now - 86400) : $a['made']);
	$rule = $a['act'] === 'rule';
	if ($rule) {
		$ua_id = $db->val('SELECT ua_id FROM ua WHERE ua = ?', array((string)$a['g']['ua']));
		if ($ua_id === null) { return $out; }
		$where = 'r.ua_id = ? AND r.id >= ?'; $args = array((int)$ua_id, $from);
		$code = 'RULE:' . $a['rule'];
	} elseif ($a['kind'] === 'reader') {
		// The device, and whoever has the same browser on the same address since: a solve makes a new device id there.
		$where = '((r.dev = ? AND r.id >= ?) OR (r.ip_id = ? AND r.ua_id = ? AND r.id >= ?))';
		$args = array($a['who'], $from, (int)$a['ip_id'], (int)$a['ua_id'], $from);
		$code = 'OVR_CAPTCHA';
	} else {
		$ip_id = $db->val('SELECT ip_id FROM ips WHERE ip = ?', array($a['who']));
		if ($ip_id === null) { return $out; }
		$where = 'r.ip_id = ? AND r.id >= ?'; $args = array((int)$ip_id, $from);
		$code = $a['act'] === 'deny' ? 'OVR_DENY' : 'OVR_CAPTCHA';
	}
	$soon = gp_ap_id($now - ($rule ? 86400 : 21600));
	$v = array(); $last = 0; $first = array();
	// While several types are in use a visitor keeps its device id when it solves one, so the solve itself says it (2026.12.39).
	$types = gp_lx_has_cty($db) ? "group_concat(DISTINCT r.tt) AS tts, SUM(r.cap = 'ok') AS oks" : 'NULL AS tts, 0 AS oks';
	$asked = array(); $multi = gp_ct_state()['multi'];
	$counts = function (array $r) use (&$asked, $cx, $db, $now, $multi) {
		if (!$multi) { return true; }
		$k = $r['ip'] . ':' . $r['ua'] . ':' . $r['dev'];
		$asked[$k] = $asked[$k] ?? gp_ct_asked($cx['rules'], (string)$r['dev'], (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$r['ip'])),
			(string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$r['ua'])), (int)$r['asn'], (string)$r['cc'], $now);
		return $asked[$k] === '' || gp_ct_solved_tt($asked[$k], $r['tts']);
	};
	$self = array();
	foreach ($db->each("SELECT r.ip_id AS ip, r.ua_id AS ua, COALESCE(r.dev, '') AS dev, SUM(instr(r.rs, ?) > 0 AND COALESCE(r.sh, 0) = 0) AS hit, SUM(instr(r.rs, ?) > 0 AND COALESCE(r.sh, 0) = 0 AND r.id >= ?) AS rec,
			SUM(instr(r.rs, ?) > 0 AND r.tok = 'v') AS tok, SUM(r.tl = 'c') AS tl, MIN(CASE WHEN r.tl = 'c' THEN r.id END) AS c0, MAX(r.id) AS last, MAX(r.asn) AS asn, MAX(r.cc) AS cc,
			$types FROM requests r WHERE $where GROUP BY r.ip_id, r.ua_id, r.dev", array_merge(array("\x1f" . $code . "\x1f", "\x1f" . $code . "\x1f", $soon, "\x1f" . $code . "\x1f"), $args)) as $r) {
		$k = $r['ip'] . ':' . $r['ua'];
		$out['hits'] += (int)$r['hit']; $out['recent'] += (int)$r['rec']; $out['token'] += (int)$r['tok'];
		$v[$k]['hit'] = ($v[$k]['hit'] ?? 0) + (int)$r['hit'];
		if ((int)$r['hit'] > 0) { $v[$k]['by'][(string)$r['dev']] = (int)$r['hit']; if ((string)$r['dev'] !== '' && isset($cx['set']['devs'][(string)$r['dev']])) { $out['paid'] = true; } }
		if ((int)$r['tl'] > 0 && $counts($r)) { $v[$k]['ok'][(string)$r['dev']] = true; $first[(string)$r['dev']] = (int)$r['c0']; if ((int)$r['oks'] > 0) { $self[(string)$r['dev']] = true; } }
		if ((string)$r['dev'] === $a['who']) { $last = (int)$r['last']; }
	}
	if (!$v) { return $out; }
	if ($a['kind'] === 'reader') {
		// Others may have the same browser behind the same address. This device solved it when a device that did not exist before goes on
		// with a CAPTCHA-level token and this one is not seen any more.
		foreach ($v as $k => $x) {
			$v[$k]['ok'] = array_filter($x['ok'] ?? array(), function ($_, $dev) use ($first, $last, $db, $a, $self) {
				return ((string)$dev === (string)$a['who'] && isset($self[$dev])) || (string)$dev !== '' && $first[$dev] > $last && $db->one('SELECT 1 AS x FROM requests WHERE dev = ? AND id < ? LIMIT 1', array((string)$dev, gp_ap_id($a['made']))) === null;
			}, ARRAY_FILTER_USE_BOTH);
		}
	}
	$names = array('ips' => array(), 'ua' => array());
	$hit = array_filter($v, function ($x) { return $x['hit'] > 0; });
	foreach ($hit as $k => $x) {
		$ok = count($x['ok'] ?? array());
		// Several people with the same browser behind one address: each solve is one visitor.
		$out['shown'] += max(1, $ok); $out['solved'] += $ok;
		foreach (array_keys($x['ok'] ?? array()) as $dev) {
			if ((string)$dev === '') { continue; }
			$out['people'][] = (string)$dev;
			if (isset($cx['set']['devs'][(string)$dev])) { $out['paid'] = true; }       // solved it, then paid
		}
	}
	foreach (array('ips' => 'SELECT ip_id AS i, ip AS v FROM ips WHERE ip_id', 'ua' => 'SELECT ua_id AS i, ua AS v FROM ua WHERE ua_id') as $t => $sql) {
		$ids = array();
		foreach (array_keys($hit) as $k) { $ids[(int)explode(':', $k)[$t === 'ips' ? 0 : 1]] = true; }
		foreach (array_chunk(array_keys($ids), 400) as $chunk) { foreach ($db->all($sql . ' IN (' . implode(',', $chunk) . ')') as $r) { $names[$t][(int)$r['i']] = (string)$r['v']; } }
	}
	foreach ($hit as $k => $x) {
		list($i, $u) = array_map('intval', explode(':', $k));
		$ip = $names['ips'][$i] ?? ''; $ua = $names['ua'][$u] ?? '';
		// A payment from that address with that browser after the action was made.
		foreach ($a['kind'] === 'reader' ? array() : ($cx['set']['who'][$ip . "\0" . $ua] ?? array()) as $t) { if ($t >= $a['made']) { $out['paid'] = true; } }
		if (!empty($x['ok'])) { continue; }
		foreach ($x['by'] as $dev => $n) {
			if (($n >= GP_AP_HELD_HITS || $rule) && count($out['bots']) < 300) { $out['bots'][] = (string)$dev !== '' ? (string)$dev : $ip . '|' . substr(md5($ua), 0, 12); }
		}
	}
	return $out;
}

// Whether a real share of the visitors solved the CAPTCHA. One solve is not a share for a rule or an address (a program manages one now and then).
function gp_ap_real_people(array $a, array $e) {
	return $a['kind'] !== 'reader' && $a['act'] !== 'deny' && $e['solved'] >= ($a['act'] === 'rule' ? 3 : 2) && $e['solved'] >= GP_AP_REAL_SHARE * $e['shown'];
}

// The bot labels an action has earned: it stood a day, and its visitors went on without ever solving the CAPTCHA.
function gp_ap_held(array $a, array $e, $now) {
	if ($now - $a['made'] < GP_AP_HELD_AGE || $e['paid']) { return array(); }
	if ($a['act'] === 'rule') { return $e['shown'] >= 20 && $e['solved'] < 0.05 * $e['shown'] ? $e['bots'] : array(); }
	if ($e['solved'] > 0 || $e['hits'] < GP_AP_HELD_HITS) { return array(); }
	return $a['kind'] === 'dropper' ? array_values(array_unique(array_merge($e['bots'], (array)($a['devs'] ?? array())))) : $e['bots'];
}

// Move an action to the ended list. $end: undone (by Autopilot itself) | undone_owner | removed (somebody removed or changed it) | solved | over.
function gp_ap_end(array &$st, $key, $end, $reason, $now) {
	$a = $st['active'][$key];
	unset($st['active'][$key]);
	if ($end === 'undone' || $end === 'undone_owner' || $end === 'removed') { $st['no_repeat'][$key] = $now + GP_AP_NO_REPEAT; }
	unset($a['devs']);
	array_unshift($st['ended'], $a + array('end' => $end, 'reason' => $reason, 'ended' => $now));
	$st['ended'] = array_slice(array_values(array_filter($st['ended'], function ($x) use ($now) { return $now - (int)$x['ended'] < GP_AP_NO_REPEAT; })), 0, 300);
}

// Look at every action in force: gone, over, a mistake, to be softened or renewed. Works in every mode: what is in force stays supervised
// after Autopilot is switched off; only renewing needs On. Returns the labels to write: list of array(action key, made, bots, people, undone).
function gp_ap_check($db, array &$st, array $cx, array $effects, $now) {
	$labels = array();
	$run = null;
	foreach ($effects as $key => $e) {
		if (!isset($st['active'][$key]) || $st['active'][$key]['made'] !== $cx['active'][$key]['made']) { continue; }
		$a = &$st['active'][$key];
		foreach (array('hits', 'shown', 'solved') as $k) { $a[$k] = $a['act'] === 'rule' ? max((int)$a[$k], $e[$k]) : $e[$k]; }
		$put = function ($undone) use (&$labels, $a, $e, $now, $key) {
			$bots = $undone ? array() : gp_ap_held($a, $e, $now);
			$people = $undone ? array_merge($e['people'], $a['kind'] === 'reader' ? array($a['who']) : array()) : array();
			if ($bots || $undone) { $labels[] = array($key, $a['made'], $bots, $people, $undone); }
		};
		// 1. A mistake, or an undo that Redis did not answer yet.
		$why = (string)($a['undo'] ?? '');
		if ($why === '') { $why = $e['paid'] ? 'paid' : ((int)$a['d'] !== 4 && gp_ap_real_people($a, $e) ? 'solved' : ''); }
		if ($why !== '') {
			if (!gp_ap_take_back($a, 'autopilot', '', $now)) { $a['undo'] = $why; unset($a); continue; }
			if ($why !== 'off') { $put(true); }
			$end = $why === 'owner' ? 'undone_owner' : ($why === 'off' ? 'off' : 'undone');
			unset($a);
			gp_ap_end($st, $key, $end, $why, $now);
			if ($end === 'undone') { gp_ap_audit('autopilot_undo', 'autopilot', '', $key, null, array('why' => $why)); }
			continue;
		}
		// 2. A heavy reader that solved its CAPTCHA has a new token and is left alone (gp_ap_decide_readers).
		// The same for decision 4 when a real share of an address or a group solved its type: no mistake, but it is over for 7 days.
		if (($a['kind'] === 'reader' && $e['solved'] > 0) || ((int)$a['d'] === 4 && gp_ap_real_people($a, $e))) {
			if (gp_ap_take_back($a, 'autopilot', '', $now)) { unset($a); gp_ap_end($st, $key, 'solved', '', $now); }
			unset($a);
			continue;
		}
		// 3. Over, removed or changed by somebody, or lost with a restart of Redis.
		if ($now >= $a['until']) {
			$gone = gp_ap_take_back($a, 'autopilot', '', $now);                    // an expired rule does nothing: it is taken off the list
			if ($gone) { $put(false); }
			unset($a);
			if ($gone) { gp_ap_end($st, $key, 'over', '', $now); }
			continue;
		}
		if ($a['act'] === 'rule') {
			$r = gp_ap_rule_find($a['rule']);
			if ($r === null || gp_ap_rule_sig($r) !== $a['sig']) { unset($a); gp_ap_end($st, $key, 'removed', $r === null ? '' : 'changed', $now); continue; }
		} else {
			$s = gp_ap_override_state($a, $now);
			if ($s === 'redis') { unset($a); continue; }
			$run = $run ?? gp_ap_redis_run();
			if ($s === 'gone' && $run !== '' && $run !== $a['run']) {
				$s = $a['until'] - $now < 60 ? 'gone' : gp_ap_override_put(gp_ap_kind($a), $a['who'], $a['until'] - $now);
				if ($s === 'redis') { unset($a); continue; }
				if ($s === 'ok') { $a['run'] = $run; $s = 'ours'; }
			}
			if ($s !== 'ours') { unset($a); gp_ap_end($st, $key, 'removed', $s === 'owner' ? 'changed' : '', $now); continue; }
			// 4. A visitor with a valid token met the block: somebody else uses that address too, so from now on it is a CAPTCHA.
			if ($a['act'] === 'deny' && $e['token'] > 0) {
				if (gp_override_restore($a['who'], 'deny', '', 0, 'autopilot', '') && gp_ap_override_put('captcha', $a['who'], max(60, $a['until'] - $now)) === 'ok') {
					$a['act'] = 'captcha'; $a['soft'] = $now;
				}
				unset($a);
				continue;
			}
		}
		$put(false);
		// 5. It goes on: renewed. Not a block on a network that is no longer known as a data centre (geo/asn-kinds.txt was corrected): it ends, and
		// the next decision there is a CAPTCHA.
		$left = $a['until'] - $now;
		if (($a['act'] !== 'deny' || gp_ap_net_kind($a['asn'], $a['who']) === 'datacentre') && $st['mode'] === 'on' && $a['kind'] !== 'reader' && $e['recent'] >= GP_AP_GOES_ON && $left < ($a['act'] === 'rule' ? 86400 : 7200)) {
			if ($a['act'] === 'rule') {
				$r = gp_ap_rule_change($a['rule'], $a['sig'], function ($x) use ($now) { $x['expires_at'] = $now + GP_AP_RULE_TTL; $x['updated_at'] = $now; return $x; });
				if (is_array($r)) { $a['sig'] = gp_ap_rule_sig($r); $a['until'] = (int)$r['expires_at']; $a['renewed']++; }
			} elseif (gp_override_retime(gp_ap_kind($a), $a['who'], GP_AP_BLOCK_TTL)) { $a['until'] = $now + GP_AP_BLOCK_TTL; $a['renewed']++; }
		}
		unset($a);
	}
	return $labels;
}

// ------------------------------------------------------------------ labels for the bot classifier

// Next to the owner's own labels, which win over it.
function gp_ap_labels_path() { return dirname(gp_gt_path()) . '/.autopilot-labels.json'; }
function gp_ap_labels_read() {
	$j = json_decode((string)@file_get_contents(gp_ap_labels_path()), true);
	return is_array($j) && is_array($j['labels'] ?? null) ? $j['labels'] : array();
}

// identity => array(1 bot | 0 human, the action it came from, unix time). An undone action takes its bot labels back; a person stays one.
function gp_ap_labels_apply(array $changes, $now) {
	if (!$changes) { return true; }
	$l = gp_ap_labels_read();
	$before = $l;
	foreach ($changes as $c) {
		list($key, $made, $bots, $people, $undone) = $c;
		$from = $key . '@' . $made;
		if ($undone) { $l = array_filter($l, function ($x) use ($from) { return $x[1] !== $from || $x[0] !== 1; }); }
		foreach ($bots as $id) { if (!isset($l[$id]) || $l[$id][0] === 1) { $l[$id] = array(1, $from, $now); } }
		foreach ($people as $id) { $l[$id] = array(0, $from, $now); }
	}
	$l = array_filter($l, function ($x) use ($now) { return $now - (int)$x[2] < GP_AP_LABELS_KEEP; });
	uasort($l, function ($a, $b) { return $b[2] - $a[2]; });
	$l = array_slice($l, 0, GP_AP_LABELS_MAX, true);
	if ($l === $before) { return true; }
	$tmp = gp_ap_labels_path() . '.tmp' . getmypid();
	$ok = @file_put_contents($tmp, json_encode(array('v' => 1, 'at' => $now, 'labels' => (object)$l), JSON_INVALID_UTF8_SUBSTITUTE)) !== false;
	if ($ok) { @chmod($tmp, 0640); $ok = @rename($tmp, gp_ap_labels_path()); }
	if (!$ok) { @unlink($tmp); }
	return $ok;
}

// ------------------------------------------------------------------ preview

function gp_ap_preview() { $p = gp_derived_read('autopilot-preview'); return is_array($p) ? $p : array('days' => array(), 'items' => array(), 'at' => 0); }

// Whom an item would have met in [$from, $to): requests, visitors (address and browser), how many of them passed a check, used the basket
// or the checkout, solved a CAPTCHA, and paid (the shop's own marks).
function gp_ap_stats($db, array $it, array $cx, $from, $to) {
	if ($it['act'] === 'rule') {
		$cc = $it['g']['by'] === 'cc';
		$where = 'r.ua_id = (SELECT ua_id FROM ua WHERE ua = ?) AND ' . ($cc ? 'r.cc = ?' : 'r.asn = ?');
		$args = array((string)$it['g']['ua'], $cc ? (string)$it['g']['cc'] : (int)$it['g']['asn']);
	} elseif ($it['kind'] === 'reader') { $where = 'r.dev = ?'; $args = array($it['who']); }
	else { $where = 'r.ip_id = (SELECT ip_id FROM ips WHERE ip = ?)'; $args = array($it['who']); }
	list($basket, $checkout) = gp_shop_sql();
	$out = array('n' => 0, 'visitors' => 0, 'passed' => 0, 'basket' => 0, 'paid' => 0);
	foreach ($db->all("SELECT MAX(i.ip) AS ip, MAX(u.ua) AS ua, COUNT(*) AS n, SUM(r.tok = 'v' OR r.act = 'token_issued') AS ok, SUM((" . gp_served_sql() . ") AND ($basket OR $checkout)) AS bag,
			group_concat(DISTINCT r.dev) AS devs FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id LEFT JOIN ips i ON i.ip_id = r.ip_id LEFT JOIN ua u ON u.ua_id = r.ua_id
			WHERE $where AND r.id >= ? AND r.id < ? GROUP BY r.ip_id, r.ua_id", array_merge($args, array(gp_ap_id($from), gp_ap_id($to)))) as $v) {
		$out['n'] += (int)$v['n']; $out['visitors']++;
		if ((int)$v['ok'] > 0) { $out['passed']++; }
		if ((int)$v['bag'] > 0) { $out['basket']++; }
		$paid = false;
		foreach ((string)$v['devs'] === '' ? array() : explode(',', (string)$v['devs']) as $d) { $paid = $paid || isset($cx['set']['devs'][$d]); }
		foreach ($cx['set']['who'][$v['ip'] . "\0" . $v['ua']] ?? array() as $t) { $paid = $paid || ($t >= $from && $t < $to); }
		if ($paid) { $out['paid']++; }
	}
	return $out;
}

// Look at one more part of the last 7 days: the last 24 hours first (with the groups the job has just counted), then one whole day per run,
// newest first. Days that are not in the search index yet are asked for once (the job then indexes them). Returns what it looked at ('' = nothing left).
function gp_ap_preview_step(array $lx, array $st, array $groups, $now) {
	$db = $lx['db'];
	$p = gp_ap_preview();
	$key = '3|' . gp_groups_key($lx) . '|' . implode(',', array_keys(gp_ct_choices())) . '|' . implode(',', gp_ct_order());      // other types in use: look again
	if (($p['key'] ?? '') !== $key) { $p = array('key' => $key, 'days' => array(), 'items' => array(), 'at' => 0); }
	$today = date('Ymd', $now);
	$want = array();
	for ($i = 1; $i < GP_AP_PREVIEW_DAYS; $i++) { $want[] = date('Ymd', strtotime('-' . $i . ' day', $now)); }
	$first = end($want);
	if ((string)$lx['scope_from'] > $first && ($p['asked'] ?? '') === '') {
		if (gp_lx_request_set('backfill', 'autopilot', GP_AP_PREVIEW_DAYS)) { $p['asked'] = $today; }
	}
	$do = null;
	if ((int)($p['days']['now']['groups_at'] ?? 0) !== (int)$groups['at']) { $do = 'now'; }
	else {
		foreach ($want as $d) { if (!isset($p['days'][$d]) && $d >= (string)$lx['scope_from']) { $do = $d; break; } }
	}
	$gone = array_diff(array_map('strval', array_keys($p['days'])), array_merge($want, array('now')));
	if ($do === null && !$gone) { return ''; }
	foreach ($gone as $d) { unset($p['days'][$d]); }
	$cx = gp_ap_context($db, array('active' => array(), 'people' => $p['people'] ?? null) + $st, $now);
	if ($do !== null) {
		if ($do === 'now') { $from = $now - 86400; $to = $now + 60; $list = (array)$groups['groups']; }
		else {
			$from = strtotime($do); $to = strtotime('+1 day', $from);
			$g = gp_groups_compute($lx, $to, array('end' => $to, 'main' => (string)($groups['main'] ?? '')));
			$list = (array)($g['groups'] ?? array());
		}
		$r = gp_ap_decide($db, $cx, $list, $from, $to, false);
		$kept = array_slice($r['do'], 0, GP_AP_DAILY);
		$p['days'][$do] = array('at' => $now, 'from' => $from, 'to' => $to, 'items' => $kept, 'over' => count($r['do']) - count($kept), 'left' => array_slice($r['left'], 0, 50));
		if ($do === 'now') { $p['days']['now']['groups_at'] = (int)$groups['at']; }
	}
	// One line per address, device or group over all days, with the visitors of the whole time it would have been in force.
	$items = array();
	foreach ($p['days'] as $d => $day) {
		foreach ($day['items'] as $it) {
			$k = $it['key'] . ($it['d'] === 4 ? ' 4' : '');                  // a CAPTCHA first, the next type later: two lines
			if (!isset($items[$k])) { $items[$k] = $it + array('from' => $day['from'], 'to' => $day['to'], 'days' => 0); }
			$items[$k]['from'] = min($items[$k]['from'], $day['from']); $items[$k]['to'] = max($items[$k]['to'], $day['to']); $items[$k]['days']++;
			if ($d !== 'now' && $it['n'] > $items[$k]['n']) { foreach (array('why', 'n', 'act', 'ctype', 'celse', 'okind') as $f) { if (isset($it[$f])) { $items[$k][$f] = $it[$f]; } } }
		}
	}
	foreach ($items as $k => $it) { unset($it['devs'], $it['mix']); $items[$k] = $it + array('stats' => gp_ap_stats($db, $it, $cx, $it['from'], $it['to'])); }
	uasort($items, function ($a, $b) { return array($a['d'], $b['stats']['n']) <=> array($b['d'], $a['stats']['n']); });
	$p['items'] = array_values($items);
	$p['people'] = $cx['people'];
	$p['at'] = $now;
	gp_derived_write('autopilot-preview', $p);
	return $do ?? 'days';
}

// ------------------------------------------------------------------ the run

// One run of the background job. Returns array(mode, did (words for the job's log), error, seconds).
function gp_ap_run(array $lx, $now = null) {
	$t0 = microtime(true);
	$now = $now === null ? time() : (int)$now;
	$out = array('mode' => '', 'did' => array(), 'error' => '', 'seconds' => 0.0);
	$st = gp_ap_state();
	$out['mode'] = $st['mode'];
	if (($lx['mode'] ?? '') !== 'index' || ($st['mode'] === 'off' && !$st['active'])) { return $out; }
	try {
		$db = $lx['db'];
		// 1. Supervise what is in force.
		if ($st['active'] && $now - (int)$st['checked'] >= GP_AP_CHECK_TTL) {
			$cx = gp_ap_context($db, $st, $now);
			$effects = array();
			foreach ($st['active'] as $key => $a) { $effects[$key] = gp_ap_effect($db, $a, $cx, $now); }
			$labels = array();
			gp_ap_tx(function (&$s) use ($db, $cx, $effects, $now, &$labels) { $labels = gp_ap_check($db, $s, $cx, $effects, $now); $s['checked'] = $now; });
			if (!gp_ap_labels_apply($labels, $now)) { $out['error'] = 'cannot write ' . gp_ap_labels_path(); }
			$out['did'][] = count($effects) . ' checked';
		}
		// 2. Decide, on each new group count.
		$groups = gp_groups($lx);
		if ($st['mode'] !== 'off' && is_array($groups['groups'] ?? null)) {
			if ($st['mode'] === 'preview') {
				$part = gp_ap_preview_step($lx, $st, $groups, $now);
				if ($part !== '') { $out['did'][] = 'preview: ' . ($part === 'now' ? 'last 24 h' : $part); }
			} elseif ((int)$groups['at'] !== (int)$st['groups_at']) {
				$cx = gp_ap_context($db, gp_ap_state(), $now);
				$r = gp_ap_decide($db, $cx, $groups['groups'], $now - 86400, $now + 60, true);
				$n = gp_ap_tx(function (&$s) use ($r, $cx, $groups, $now) { return $s['mode'] === 'on' ? gp_ap_apply($s, $r, $cx, (int)$groups['at'], $now) : 0; });
				if ($n === null) { $out['error'] = 'cannot write ' . gv_panel_data_path('autopilot.json'); }
				$out['did'][] = (int)$n . ' new';
			}
		}
	} catch (\Throwable $e) {
		$out['error'] = substr(get_class($e) . ': ' . $e->getMessage(), 0, 300);
	}
	$out['seconds'] = round(microtime(true) - $t0, 2);
	if ($out['did'] || $out['error'] !== $st['error']) {
		gp_ap_tx(function (&$s) use ($out, $now) { $s['at'] = $now; $s['seconds'] = $out['seconds']; $s['error'] = $out['error']; });
	}
	return $out;
}

// Do the decisions, the daily limit in mind. Returns how many were done.
function gp_ap_apply(array &$s, array $r, array $cx, $groups_at, $now) {
	$today = date('Ymd', $now);
	if (($s['day']['d'] ?? '') !== $today) { $s['day'] = array('d' => $today, 'n' => 0, 'left' => 0); }
	$s['groups_at'] = $groups_at;
	$s['people'] = $cx['people'];
	$s['left'] = $r['left'];
	$s['no_repeat'] = array_filter($s['no_repeat'], function ($t) use ($now) { return $t > $now; });
	$run = gp_ap_redis_run();
	$s['redis'] = $run !== '' || gp_redis_up();
	$n = 0; $left = 0;
	foreach ($r['do'] as $it) {
		$old = $s['active'][$it['key']] ?? null;
		if ($it['d'] === 4 ? ($old !== null && ((int)$old['d'] === 4 || $old['act'] === 'deny')) || gp_ap_barred($s, $it['key'], $now) : $old !== null || isset($s['no_repeat'][$it['key']])) { continue; }          // changed while it was counting
		if ($s['day']['n'] >= GP_AP_DAILY) { $left++; continue; }
		if ($it['act'] !== 'rule' && !$s['redis']) { continue; }                    // the next run tries again
		if ($old !== null) {                                                        // its own CAPTCHA of any type is replaced by one of a named type
			if (isset($old['undo']) || !gp_ap_take_back($old, 'autopilot', '', $now)) { continue; }
			gp_ap_end($s, $it['key'], 'next', '', $now);
		}
		$a = gp_ap_do($it, $now, $run);
		if (is_string($a)) { if ($a !== 'redis') { $s['left'][] = array('who' => $it['act'] === 'rule' ? $it['g'] : $it['who'], 'why' => $a, 'kind' => $it['kind']); } continue; }
		$s['active'][$it['key']] = $a;
		$s['day']['n']++; $n++;
	}
	$s['day']['left'] = $left;
	// Who solved every type in use: since when, for the one alert about them.
	foreach ($r['do'] as $it) { unset($s['notype'][$it['g'] ?? null ? $it['key'] : $it['who']]); }          // another type was put in use
	foreach ($s['left'] as $l) {
		if ($l['why'] !== 'notype') { continue; }
		$k = is_array($l['who']) ? gp_ap_group_key($l['who']) : (string)$l['who'];
		$s['notype'][$k] = array((int)($s['notype'][$k][0] ?? $now), $now);
	}
	$s['notype'] = array_slice(array_filter($s['notype'], function ($x) use ($now) { return $now - (int)$x[1] < GP_AP_REST; }), -200, null, true);
	return $n;
}

// ------------------------------------------------------------------ what the owner can do

function gp_ap_set_mode($mode, $actor, $ip) {
	if (!in_array($mode, gp_ap_modes(), true)) { return false; }
	return gp_ap_tx(function (&$s) use ($mode, $actor, $ip) {
		if ($s['mode'] !== $mode) { gp_ap_audit('autopilot_mode', $actor, $ip, 'autopilot', $s['mode'], $mode); }
		$s['mode'] = $mode;
		$s['groups_at'] = 0;                          // the next run decides without waiting for a new group count
	}) !== null;
}

// Undo of one action by the owner: gone at once, not repeated for 30 days; what it met is a person for the classifier. 'ok' | 'later' (Redis
// does not answer: the job tries again) | 'gone' | 'failed'.
function gp_ap_undo($key, $actor, $ip, $now = null) {
	$now = $now === null ? time() : (int)$now;
	$dev = '';
	$r = gp_ap_tx(function (&$s) use ($key, $actor, $ip, $now, &$dev) {
		if (!isset($s['active'][$key])) { return 'gone'; }
		$a = $s['active'][$key];
		gp_ap_audit('autopilot_undo', $actor, $ip, $key, null, array('why' => 'owner'));
		if (!gp_ap_take_back($a, $actor, $ip, $now)) { $s['active'][$key]['undo'] = 'owner'; return 'later'; }
		gp_ap_end($s, $key, 'undone_owner', 'owner', $now);
		$dev = array($a['made'], $a['kind'] === 'reader' ? array($a['who']) : array());
		return 'ok';
	});
	if ($r === 'ok') { gp_ap_labels_apply(array(array($key, $dev[0], array(), $dev[1], true)), $now); }
	return $r === null ? 'failed' : $r;
}

// Off, and everything Autopilot made is removed: what it remembers, and any rule of its own it no longer remembers (untouched since it was
// made). Returns array(ok, removed, waiting (for Redis)).
function gp_ap_off_all($actor, $ip, $now = null) {
	$now = $now === null ? time() : (int)$now;
	$r = gp_ap_tx(function (&$s) use ($actor, $ip, $now) {
		$n = 0; $wait = 0;
		foreach (array_keys($s['active']) as $key) {
			if (!gp_ap_take_back($s['active'][$key], $actor, $ip, $now)) { $s['active'][$key]['undo'] = 'off'; $wait++; continue; }
			gp_ap_end($s, $key, 'off', '', $now);
			$n++;
		}
		// Still waiting, or taken over by the owner: not these.
		$known = array_merge(array_column($s['active'], 'rule'), array_column(array_filter($s['ended'], function ($x) { return $x['end'] === 'removed'; }), 'rule'));
		foreach (gp_rules_state()['rules'] as $x) {
			if (strncmp($x['id'], 'ap-', 3) === 0 && ($x['created_by'] ?? '') === 'autopilot' && (int)$x['updated_at'] === (int)$x['created_at'] && !in_array($x['id'], $known, true)
				&& gp_ap_rule_change($x['id'], gp_ap_rule_sig($x), null) === true) { $n++; }
		}
		gp_ap_audit('autopilot_off_all', $actor, $ip, 'autopilot', $s['mode'], array('removed' => $n, 'waiting' => $wait));
		$s['mode'] = 'off';
		return array(true, $n, $wait);
	});
	return $r === null ? array(false, 0, 0) : $r;
}

// ------------------------------------------------------------------ alerts

// The alerts of Autopilot itself (never one per action): the daily limit, and what it undid. The same shape as gp_cases.
function gp_ap_cases(array $s, $now) {
	$out = array();
	$data = array('crit' => false, 'buttons' => array(array('link', gp_t('ap_al_open'), 'index.php?r=autopilot')));
	if ($s['mode'] === 'on' && ($s['day']['d'] ?? '') === date('Ymd', $now) && (int)$s['day']['left'] > 0) {
		$out[] = array('id' => 'ap_limit_' . $s['day']['d'], 'kind' => 'alert', 'icon' => 'triangle-alert', 'tone' => 'warn', 'title' => gp_t('ap_al_limit_t'),
			'text' => sprintf(gp_t('ap_al_limit_x'), gp_num(GP_AP_DAILY), gp_num((int)$s['day']['left'])), 'when' => gp_t('case_now'), 'href' => 'index.php?r=autopilot', 'data' => $data);
	}
	$undone = array_values(array_filter($s['ended'], function ($a) use ($now) { return $a['end'] === 'undone' && $now - (int)$a['ended'] < 7 * 86400; }));
	if ($undone) {
		$paid = count(array_filter($undone, function ($a) { return $a['reason'] === 'paid'; }));
		$out[] = array('id' => 'ap_undone_' . (int)$undone[0]['ended'], 'kind' => 'alert', 'icon' => 'user-check', 'tone' => 'warn', 'title' => gp_t('ap_al_undone_t'),
			'text' => sprintf(gp_t(count($undone) === 1 ? 'ap_al_undone_one' : 'ap_al_undone_many'), gp_num(count($undone))) . ' ' . sprintf(gp_t($paid ? 'ap_al_undone_paid' : 'ap_al_undone_solved'), gp_num($paid)),
			'when' => sprintf(gp_t('case_ago'), gp_age($undone[0]['ended'])), 'href' => 'index.php?r=autopilot#ap-ended', 'data' => $data);
	}
	if ($s['mode'] === 'on' && $s['notype'] && count(gp_ct_choices()) > 1) {
		$out[] = array('id' => 'ap_notype_' . max(array_column($s['notype'], 0)), 'kind' => 'alert', 'icon' => 'puzzle', 'tone' => 'warn', 'title' => gp_t('ap_al_notype_t'),
			'text' => sprintf(gp_t('ap_al_notype_x'), gp_plural(count($s['notype']), 'client')), 'when' => sprintf(gp_t('case_ago'), gp_age(max(array_column($s['notype'], 0)))), 'href' => 'index.php?r=autopilot#ap-notype',
			'data' => array('crit' => false, 'buttons' => array(array('link', gp_t('ap_al_open'), 'index.php?r=autopilot#ap-notype'), array('link', gp_t('nav_captcha'), 'index.php?r=captcha'))));
	}
	return $out;
}

// Whether Autopilot is on and its job runs: only then does it answer for the alerts below.
function gp_ap_working(array $s, $now) { return $s['mode'] === 'on' && $now - (int)$s['at'] < 3600 && $s['error'] === ''; }

// Whether a case asks about something Autopilot handles: every suspicious group it could decide on (done, left alone for a reason, undone,
// or over the daily limit, which has its own alert), its own rules, the owner's test rule for a group it has a rule for, and CAPTCHAs nobody
// solves when nearly all of them are its own. A group it cannot reach (another rule acts first) stays an alert.
function gp_ap_handles(array $case, array $s) {
	$d = (array)$case['data'];
	switch ($case['kind']) {
		case 'group':
			foreach ($s['left'] as $l) {
				if (in_array($l['why'], array('shadowed', 'failed'), true) && is_array($l['who']) && gp_ap_group_key($l['who']) === gp_ap_group_key($d)) { return false; }
			}
			return (string)$d['ua'] !== '' && (($d['by'] ?? 'net') === 'cc' || (int)$d['asn'] > 0);
		case 'wrong': return strncmp((string)$d['by'], 'rule:ap-', 8) === 0;
		case 'captcha':
			// Without those Autopilot showed it to, too few are left to say anything (gp_cases asks from 20 on).
			$n = 0;
			foreach ($s['active'] as $a) { if ($a['act'] !== 'deny') { $n += (int)$a['shown']; } }
			return $n > 0 && (int)($d['served'] ?? 0) - $n < 20;
		case 'ready':
			$it = (array)($d['item'] ?? array());
			if ($d['of'] !== 'rules' || ($it['ua']['type'] ?? '') !== 'exact' || count((array)$it['ua']['values']) !== 1) { return false; }
			foreach ($s['active'] as $a) { if ($a['act'] === 'rule' && $a['g']['ua'] === $it['ua']['values'][0]) { return true; } }
			return false;
	}
	return false;
}

// ------------------------------------------------------------------ words

// Who an action is about, in words (escaped by the caller): array(name, second line).
function gp_ap_who(array $a) {
	if (is_array($a['g'] ?? null)) { return array(gp_ua_short($a['g']['ua']), gp_group_where($a['g'])); }
	$net = $a['asn'] > 0 ? gp_net_name($a['asn']) : gp_t('grp_net_unknown');
	return array($a['who'], $a['kind'] === 'reader' ? sprintf(gp_t('ap_dev_on'), $net) : $net);
}
// Why, in one sentence.
function gp_ap_why(array $a) {
	$w = $a['why'];
	if ((int)$a['d'] === 4) {
		$x = array(implode(', ', array_map('gp_ct_label', (array)$w['solved'])), gp_num($w['pages']), gp_t(empty($w['week']) ? 'ap_in_one_day' : 'ap_in_week'), gp_num($w['limit']), gp_num($w['devs']));
		return vsprintf(gp_t('ap_why_next_' . $a['kind']), $x) . (($a['celse'] ?? '') !== '' ? ' ' . gp_ct_else_text($a['celse']) : '');
	}
	switch ($a['kind']) {
		case 'stubborn': return sprintf(gp_t($w['uas'] === 1 ? 'ap_why_stubborn_1' : 'ap_why_stubborn'), gp_num($w['checks']), gp_num($w['uas']))
			. ($a['act'] === 'captcha' ? ' ' . gp_t('ap_why_net_' . (array('mobile' => 'mobile', 'home' => 'home', '' => 'unknown')[$w['net']] ?? 'seen')) : '');
		case 'group': return sprintf(gp_t('ap_why_group'), gp_num($w['ips']), gp_num($w['shop']), gp_num($w['pages']), gp_num($w['in'])) . (isset($w['sign']) ? ' ' . gp_group_sign_words($w) : '');
		case 'dropper': return sprintf(gp_t('ap_why_dropper'), gp_num($w['pages']), gp_num($w['cookies']), gp_num($w['top']));
	}
	return sprintf(gp_t('ap_why_reader'), gp_num($w['pages']), gp_t(empty($w['week']) ? 'ap_in_day' : 'ap_in_week'), gp_t($w['source'] === 'paid' ? 'ap_busy_paid' : 'ap_busy_likely'), gp_num($w['top']), gp_num($w['limit']));
}
// What was done: array(word, badge class).
function gp_ap_what(array $a) {
	if ($a['act'] === 'deny') { return array(gp_t('ap_act_deny'), 'g-bad'); }
	return array(gp_t($a['act'] === 'rule' ? 'ap_act_rule' : 'ap_act_captcha') . (isset($a['ctype']) ? ': ' . gp_ct_label($a['ctype']) : ''), 'g-blu');
}
// Its requests in Traffic, from the day it began.
function gp_ap_url(array $a, $from) {
	$q = array('r' => 'logs');
	if (is_array($a['g'] ?? null)) { $q['ua'] = $a['g']['ua']; if ($a['g']['by'] === 'cc') { $q['cc'] = $a['g']['cc']; } else { $q['asn'] = (string)$a['g']['asn']; } }
	elseif ($a['kind'] === 'reader') { $q['dev'] = $a['who']; }
	else { $q['ip'] = $a['who']; }
	return 'index.php?' . http_build_query($q + array('from' => date('Y-m-d', (int)$from), 'x' => '0'));
}

// ------------------------------------------------------------------ the CSV files (2026.12.38)

function gp_ap_csv_lists() { return array('preview', 'active', 'ended'); }

// Every row and every column of one list: array(header, row, row ...). Names of columns are fixed words, for scripts; a time is
// "YYYY-MM-DD HH:MM:SS" in the panel's time zone. What the page shortens (100 rows, the browser's name, the network) is whole here.
function gp_ap_csv_rows($list, array $ap, array $pv) {
	$t = function ($ts) { return (int)$ts > 0 ? date('Y-m-d H:i:s', (int)$ts) : ''; };
	$base = array('decision', 'kind', 'action', 'who', 'user_agent', 'asn', 'network', 'networks', 'country', 'reason');
	$say = array('checks', 'uas', 'net', 'ips', 'shop', 'pages', 'in', 'sign', 'passed', 'known', 'compared_views', 'compared_pages', 'others_pages', 'limit', 'top', 'source', 'week', 'cookies', 'devs', 'solved_types', 'next_type', 'instead');
	$head = array('preview' => array('from', 'to', 'days', 'requests_when_decided', 'requests', 'visitors', 'passed_a_check', 'used_the_basket', 'paid'),
		'active' => array('made', 'ends', 'renewed', 'softened', 'undo_waiting', 'requests_when_decided', 'requests_met', 'visitors_met', 'solved', 'rule', 'key'),
		'ended' => array('made', 'planned_end', 'ended', 'how', 'why_ended', 'how_in_words', 'renewed', 'softened', 'requests_when_decided', 'requests_met', 'visitors_met', 'solved', 'rule', 'key'))[$list];
	$rows = array(array_merge($base, $head, array_map(function ($k) { return 'reason_' . $k; }, $say)));
	foreach ($list === 'preview' ? $pv['items'] : ($list === 'active' ? array_values($ap['active']) : $ap['ended']) as $a) {
		$g = is_array($a['g'] ?? null) ? $a['g'] : array();
		$asn = (int)($g ? $g['asn'] : $a['asn']);
		$w = (array)$a['why'];
		if (is_array($w['like'] ?? null)) { $w['compared_views'] = $w['like']['m']; $w['compared_pages'] = $w['like']['different']; $w['others_pages'] = $w['like']['usual']; }
		if ((int)$a['d'] === 4) { $w['solved_types'] = implode(' ', (array)$w['solved']); $w['next_type'] = $a['ctype']; $w['instead'] = $a['celse'] ?? ''; }
		$row = array($a['d'], $a['kind'], gp_ap_what($a)[0], (string)$a['who'], (string)($g['ua'] ?? ''), $asn > 0 ? $asn : '', $asn > 0 ? gp_net_name($asn) : '', $g['nets'] ?? '', (string)$a['cc'], gp_ap_why($a));
		if ($list === 'preview') {
			$row = array_merge($row, array($t($a['from']), $t($a['to']), $a['days'], $a['n'], $a['stats']['n'], $a['stats']['visitors'], $a['stats']['passed'], $a['stats']['basket'], $a['stats']['paid']));
		} else {
			$met = array($a['n'], $a['hits'], $a['shown'], $a['solved'], (string)($a['rule'] ?? ''), $a['key']);
			$row = $list === 'active' ? array_merge($row, array($t($a['made']), $t($a['until']), $a['renewed'], $t($a['soft'] ?? 0), (string)($a['undo'] ?? '')), $met)
				: array_merge($row, array($t($a['made']), $t($a['until']), $t($a['ended']), $a['end'], $a['reason'], gp_t(gp_ap_end_key($a)), $a['renewed'], $t($a['soft'] ?? 0)), $met);
		}
		foreach ($say as $k) { $row[] = is_bool($w[$k] ?? '') ? (int)$w[$k] : ($w[$k] ?? ''); }
		$rows[] = $row;
	}
	return $rows;
}

// The words for how an action ended.
function gp_ap_end_key(array $a) { return 'ap_end_' . $a['end'] . ($a['end'] === 'undone' ? '_' . $a['reason'] : ($a['end'] === 'removed' && $a['reason'] !== '' ? '_changed' : '')); }
