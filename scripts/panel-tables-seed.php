<?php
// Extra data for scripts/panel-tables-test.sh, so that tables which are empty in the sample install have rows:
//   php scripts/panel-tables-seed.php INSTALL_DIR 0|1      (the 2nd argument: response logging off or on)
// The "CAPTCHAs solved at scale" record is written when the install's Redis answers (panel-tables-test.sh points it at its own).
// It writes only into the throw-away install it is given.
if (PHP_SAPI !== 'cli' || $argc < 3 || !is_file($argv[1] . '/panel/index.php')) { exit(2); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$root = realpath($argv[1]);
foreach (array('config_io', 'auth', 'acl', 'demo', 'data', 'jobs', 'update', 'replay', 'filters', 'ui', 'reasons', 'overrides', 'labels', 'live', 'dash', 'health', 'geo', 'rules', 'iplists', 'feeds', 'captchatry') as $f) {
	require_once "$root/panel/$f.php";
}

$save = gp_config_save(array('capture_outcomes' => $argv[2] === '1'), 'admin', '127.0.0.1');
if (empty($save['ok'])) { fwrite(STDERR, "config save failed\n"); exit(1); }

// A rule whose name is far longer than its column (the priority has to stay visible beside it).
$rules = gp_rules_state()['rules'];
$have = array_column($rules, 'id');
if (!in_array('longname-1', $have, true)) {
	$r = gp_rule_blank();
	$r['id'] = 'longname-1';
	$r['name'] = 'Very long rule name about scripted clients on the checkout and search pages now';
	$r['action'] = 'challenge';
	$r['priority'] = 987;
	$r['ua']['values'] = array('never-seen-agent-long');
	$rules[] = $r;
	$w = gp_rules_write($rules);
	if (!$w[0]) { fwrite(STDERR, "rules write failed\n"); exit(1); }
}

// Two operator labels (the "Your labels" table).
gp_gt_set('203.0.113.5', 1, 'admin', '127.0.0.1');
gp_gt_set('203.0.113.6', 0, 'admin', '127.0.0.1');

// Recorded CAPTCHA tries with misses per shape (the table on "Try it").
gp_try_write(array(array('t' => time() - 60, 'ok' => true, 'ms' => 8200, 'type' => 'shapes', 'id' => 'a1'),
	array('t' => time() - 90, 'ok' => false, 'ms' => 12100, 'type' => 'shapes', 'id' => 'a2')));
gp_try_put(gp_try_shapes_file(), array('asked' => array('ring' => 12, 'heart' => 9, 'crescent' => 7), 'missed' => array('ring' => 3, 'crescent' => 1), 'order' => 1));

// One feed (the feeds table; it is never fetched here).
if (!gp_feeds_state()['feeds']) {
	$f = gp_feeds_update(function (array $feeds) {
		$r = gp_feed_blank();
		$r['id'] = 'edge-ranges';
		$r['name'] = 'Edge ranges';
		$r['url'] = 'https://example.com/ranges.txt';
		$feeds[] = $r;
		return $feeds;
	});
	if (!$f[0] || !gp_feeds_state()['feeds']) { fwrite(STDERR, "feed write failed\n"); exit(1); }
}

// One recorded update (the history table).
$stamp = gp_upd_dir() . '/20261101-101500';
if (!is_dir($stamp)) { mkdir($stamp, 0775, true); }
file_put_contents($stamp . '/manifest.json', json_encode(array('from' => '2026.10.01', 'to' => '2026.11.01', 'status' => 'ok', 'created' => time() - 86400 * 20,
	'applied_at' => time() - 86400 * 20, 'actor' => 'admin', 'files' => array_fill(0, 12, 'panel/index.php'))));
// Recent runs of one job (its drawer on Health and tasks).
if (!is_file(gp_log_dir() . '/jobs.log')) {
	file_put_contents(gp_log_dir() . '/jobs.log', json_encode(array('mode' => 'verify', 'end' => time() - 90, 'status' => 'ok', 'exit' => 0, 'duration' => 3, 'error' => '')) . "\n"
		. json_encode(array('mode' => 'verify', 'end' => time() - 30, 'status' => 'failed', 'exit' => 1, 'duration' => 4, 'error' => 'sample error')) . "\n");
}

// The classifier's label counts, as the nightly run records them (the labels table on Models, Your labels and Details), with the five-digit
// numbers and the purchase routes of a busy shop: the widest the table gets.
$snap = json_decode((string)file_get_contents(gp_snapshot_path()), true);
$per = array('honeypot' => 48211, 'refuted_claim' => 30177, 'ground_truth' => 20164, 'owner_rule' => 61422);
$people = array('human' => 88412, 'purchased' => 21904, 'ground_truth' => 10233);
$routes = array('checkout/success' => 21904, 'newcheckout/success' => 18230, 'payment/*/callback' => 10417);
$snap['clf_labels'] = array('positives' => 61422, 'humans' => 99120, 'needed' => 50, 'sources' => $per, 'sources_ids' => $per, 'positive_identities' => 58331,
	'human_identities' => 91407, 'human_sources' => $people, 'human_sources_ids' => $people, 'purchase_routes_ids' => $routes, 'purchase_routes_sessions' => $routes);
file_put_contents(gp_snapshot_path(), json_encode($snap));

// A likely customer who is stopped at the checkout by the enforced rule: the case with its "stopped requests" rows.
$log = gp_log_dir() . '/guard-' . date('Ymd') . '.jsonl';
if (strpos((string)file_get_contents($log), '"rid":"tbl000000000') === false) {
	$lines = '';
	for ($i = 0; $i < 8; $i++) {
		$stopped = $i >= 4;
		$lines .= json_encode(array('v' => 5, 'rid' => sprintf('tbl%09d', $i), 'ts' => time() + $i / 10, 'ip' => '203.0.113.200', 'ua' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36',
			'uah' => str_repeat('d', 12), 'm' => 'GET', 'p' => $i % 2 ? '/checkout' : '/cart', 'q' => '', 'aj' => 0, 'nav' => 1, 'gate' => 1, 'tok' => 'v', 'dev' => 'devshop', 'sc' => 0, 'esc' => 0,
			'rs' => $stopped ? array('RULE:enf1abc') : array(), 'act' => $stopped ? '403' : 'allow', 'sh' => 0, 'cc' => 'IR', 'asn' => 12880, 'ms' => 1.0), JSON_UNESCAPED_SLASHES) . "\n";
	}
	file_put_contents($log, $lines, FILE_APPEND);
}

// CAPTCHAs solved at scale (strong mode): the record the guard leaves in Redis.
$cfg = gp_cfg();
$conn = gv_redis_connect($cfg['redis'], (string)$cfg['log_dir'], false);
if ($conn && getenv('TABLES_REDIS') === '1') {
	$save = gp_config_save(array('captcha.mode' => 'strong'), 'admin', '127.0.0.1');
	if (empty($save['ok'])) { fwrite(STDERR, "captcha mode save failed\n"); exit(1); }
	gv_redis_cmd($conn, array('SET', gv_key('capscale:sample'), json_encode(array('ua' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0', 'net' => 'AS12880', 'n' => 61, 'limit' => 30, 't' => time())), 'EX', '3600'));
}
echo "seeded\n";
