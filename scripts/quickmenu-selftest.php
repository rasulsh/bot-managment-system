<?php
// Self-test of the "Block / allow" menu (panel/quickmenu.php, 2026.12.36) with a real search index and a throwaway redis-server: what the
// menu says about an IP address or a device, what is in force, the warnings before a permanent block, every action and its Undo.
//   php scripts/quickmenu-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
@ini_set('memory_limit', '1024M');
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-quickmenu-' . getmypid();
foreach (array($dir, $dir . '/logs', $dir . '/data', $dir . '/analyzer', $dir . '/geo', $dir . '/lists') as $d) { @mkdir($d); }
$REDIS_PORT = (int)(getenv('GV_TEST_PORT') ?: 63884) + 10;      // scripts/test-all.sh gives every suite its own ports
file_put_contents($dir . '/cfg.php', "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = "
	. var_export($dir . '/logs', true) . "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($dir . '/data', true)
	. "; \$c['analyzer']['main_country'] = 'IR'; \$c['redis'] = array('host' => '127.0.0.1', 'port' => " . $REDIS_PORT . ", 'timeout' => 0.5, 'breaker_ttl' => 1); return \$c;\n");
foreach (array('GV_CONFIG' => 'cfg.php', 'GV_OVERLAY' => 'ov.json', 'GV_PANEL_DATA' => 'data', 'GV_LOGINDEX_DB' => 'data/logindex.sqlite', 'GV_RULES' => 'data/rules.json', 'GV_IPLISTS' => 'data/iplists.json',
	'GV_AUDIT' => 'data/audit.jsonl', 'GV_ANALYZER_DIR' => 'analyzer', 'GV_GEO_DIR' => 'geo', 'GV_LISTS_DIR' => 'lists') as $k => $v) { putenv($k . '=' . $dir . '/' . $v); }
putenv('GV_LOGINDEX_DRIVER'); putenv('GV_GROUND_TRUTH');
foreach (array('config_io', 'auth', 'acl', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage', 'monitor', 'flags', 'logindex', 'logsearch', 'dash', 'health', 'geo', 'rules', 'overrides', 'labels', 'iplists', 'feeds', 'shell',
	'insights', 'cases', 'autopilot', 'quickmenu') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
$LANG = require $ROOT . '/panel/lang.php';
function gp_t($k) { global $LANG; return isset($LANG[$k]) ? $LANG[$k] : $k; }

$PASS = 0; $FAIL = 0;
function t_ok($name, $cond, $detail = '') { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name" . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n"; } }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f) || is_link($f)) { @unlink($f); } elseif (is_dir($f) && basename($f) !== '.' && basename($f) !== '..') { cleanup($f); @rmdir($f); } } }
function redis_stop() {
	global $dir;
	$pid = (int)@file_get_contents($dir . '/redis.pid');
	if ($pid > 1) { posix_kill($pid, 15); for ($i = 0; $i < 50 && posix_kill($pid, 0); $i++) { usleep(50000); } }
	@unlink($dir . '/redis.pid');
	gp_redis(true);
}
function redis_start() {
	global $dir, $bin, $REDIS_PORT;
	@shell_exec(escapeshellarg($bin) . ' --port ' . $REDIS_PORT . ' --bind 127.0.0.1 --save "" --appendonly no --daemonize yes --pidfile '
		. escapeshellarg($dir . '/redis.pid') . ' --dir ' . escapeshellarg($dir) . ' >/dev/null 2>&1');
	for ($i = 0; $i < 60 && !gp_redis(true); $i++) { usleep(100000); }
}
register_shutdown_function(function () use ($dir) { if (getenv('GV_QM_KEEP') !== '1') { redis_stop(); cleanup($dir); @rmdir($dir); } });
if (GpLxDb::available() === '') { echo "FAIL  this PHP has neither pdo_sqlite nor sqlite3 (run scripts/setup-dev.sh)\n"; exit(1); }
if (!function_exists('posix_kill')) { echo "FAIL  this PHP has no posix extension\n"; exit(1); }
$bin = (string)getenv('GV_REDIS_BIN');
if ($bin === '') { $bin = trim((string)@shell_exec('command -v redis-server 2>/dev/null')); }
if ($bin === '') { echo "FAIL  redis-server not found (run scripts/setup-dev.sh)\n"; exit(1); }
redis_start();
t_ok('a throwaway redis-server answers', (bool)gp_redis());

// ---- the traffic
$NOW = time();
$rows = array();
$n = 0;
$add = function ($ago, $ip, $act, array $more = array()) use (&$rows, &$n, $NOW) {
	$n++;
	$rows[] = $more + array('v' => 5, 'rid' => 'r' . $n, 'ts' => $NOW - $ago - $n / 1000, 'ip' => $ip, 'ua' => 'UA/1', 'm' => 'GET', 'p' => '/p', 'q' => '', 'tok' => 'n', 'dev' => '', 'act' => $act, 'rs' => array(), 'sc' => 0, 'esc' => 0, 'cc' => 'DE', 'asn' => 24940, 'sh' => 0);
};
for ($i = 0; $i < 6; $i++) { $add(600 + $i, '203.0.113.10', 'challenge'); }
$add(700, '203.0.113.10', '403'); $add(701, '203.0.113.10', '403'); $add(702, '203.0.113.10', '429'); $add(703, '203.0.113.10', 'allow');
$add(704, '203.0.113.10', '403', array('sh' => 1));                                                     // monitor mode: it got the page
$add(100000, '203.0.113.10', '403');                                                                    // yesterday: not in the 24 h
$add(800, '203.0.113.20', 'allow', array('tok' => 'v', 'dev' => 'devA')); $add(801, '203.0.113.20', 'allow', array('tok' => 'v', 'dev' => 'devB', 'ua' => 'UA/2'));
$add(900, '5.120.0.9', 'challenge', array('cc' => 'IR', 'asn' => 197207));                              // a mobile network, by its AS number
$rows[] = array('v' => 5, 'ts' => $NOW - 790, 'o' => 1, 'of' => 'x', 'who' => 'browser', 'ip' => '203.0.113.99', 'ua' => 'UA/1', 'dev' => 'devA', 'paid' => 1);      // devA paid from another place
usort($rows, function ($a, $b) { return $a['ts'] <=> $b['ts']; });
$by = array();
foreach ($rows as $r) { $by[date('Ymd', (int)$r['ts'])][] = json_encode($r); }
foreach ($by as $d => $l) { file_put_contents($dir . '/logs/guard-' . $d . '.jsonl', implode("\n", $l) . "\n"); }
gp_lx_run(array('budget' => 0));
for ($i = 0; $i < 10 && (gp_lx_status()['backfill']['state'] ?? '') !== 'done'; $i++) { gp_lx_run(array('budget' => 0)); }
t_ok('the search index is ready', gp_lx_state(true)['mode'] === 'index', gp_lx_state()['why']);

$BACK = 'index.php?r=dashboard&view=details';
$ME = '198.18.77.77';
$do = function (array $p) use ($ME, $BACK) { return gp_quick_do($p + array('back' => $BACK), 'owner', $ME); };
$undo = function (array $r) use ($ME) { return gp_quick_do($r['msgs'][0][2]['f'], 'owner', $ME); };
$menu = function ($id, array $o = array()) use ($BACK) { return gp_quick_actions_html($id, $BACK, 'admin', $o + array('user' => 'owner')); };
$said = function (array $r) { return implode(' | ', array_map(function ($m) { return $m[0] . ': ' . $m[1]; }, $r['msgs'])); };
$audit = function () use ($dir) { return array_map(function ($l) { $e = json_decode($l, true); return $e['event'] . ' ' . ($e['key'] ?? ''); }, file($dir . '/data/audit.jsonl', FILE_IGNORE_NEW_LINES)); };
$held = function ($ip) { gp_quick_fresh(); return gv_iplist_check($ip)['block']; };
$lists = function () { return gp_iplists_state()['lists']; };

// ---- what the menu says
$f = gp_quick_facts('203.0.113.10');
t_ok('facts: the 24 h result counts what happened (a monitor-mode row got its page; yesterday is not counted), with network and country',
	$f['known'] && array($f['n'], $f['allowed'], $f['challenged'], $f['blocked'], $f['limited']) === array(11, 2, 6, 2, 1) && $f['asn'] === 24940 && $f['cc'] === 'DE' && $f['passed'] === 0 && $f['paid'] === 0 && $f['shared'] === null, json_encode($f));
$f = gp_quick_facts('203.0.113.20');
t_ok('facts: visitors who passed the check are counted per browser, and a customer by the device that paid, wherever it paid', $f['passed'] === 2 && $f['paid'] === 1, json_encode($f));
$f = gp_quick_facts('devA');
t_ok('facts: a device has its own network, result and payment', !$f['is_ip'] && $f['n'] === 1 && $f['asn'] === 24940 && $f['passed'] === 1 && $f['paid'] === 1, json_encode($f));
$h = $menu('203.0.113.10');
t_ok('menu: the IP address is the title, under it the network, the country and the 24 h result', preg_match('~<h2 id="g-qm-t"[^>]*><span[^>]*>203\.0\.113\.10</span>~', $h) === 1
	&& strpos($h, 'Hetzner (AS24940)') !== false && strpos($h, 'Germany') !== false && strpos($h, 'Data centre') !== false && strpos($h, 'Last 24 h: 11 requests:') !== false && strpos($h, '6 challenged') !== false && strpos($h, '2 blocked') !== false);
$text = function ($h) { return trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $h)))); };
preg_match_all('~<h3[^>]*>([^<]+)</h3>~', $h, $g); preg_match_all('~class="g-qm-o[^"]*"[^>]*><b>([^<]+)</b><span>([^<]+)</span>~', $h, $o);
t_ok('menu: the groups are Block, Check and Allow, one choice per row, each with an explanation', $g[1] === array('Block', 'Check', 'Allow')
	&& $o[1] === array('15 minutes', '24 hours', '7 days', 'Permanently', 'JS challenge, 1 h', 'CAPTCHA, 1 h', '1 hour', 'Custom duration') && !array_filter($o[2], function ($x) { return strlen($x) < 10; }), json_encode($o[1]));
$h = $menu('devA');
t_ok('menu: a device has no "Permanently" and says that it is a device', strpos($h, 'data-qm-step="perm"') === false && strpos($h, '>Device</small>') !== false);
t_ok('menu: nothing for an operator, a demo user or an empty name, and no button either; markup in a name is escaped', gp_quick_actions_html('203.0.113.10', $BACK, 'operator') === '' && gp_quick_actions_html('', $BACK, 'admin') === ''
	&& gp_quick_button_html('203.0.113.10', $BACK, 'operator') === '' && gp_quick_button_html('203.0.113.10', $BACK, 'demo') === '' && strpos($menu('a"><script>'), '<script>') === false && strpos(gp_quick_button_html('a"><script>', $BACK, 'admin'), '<script>') === false);
t_ok('button: a link to the same menu as a page, so it works without the script', strpos(gp_quick_button_html('203.0.113.10', $BACK, 'admin'), 'href="index.php?r=overrides&amp;act=203.0.113.10&amp;back=') !== false);

// ---- temporary choices and Undo
foreach (array('deny:900' => 'deny', 'deny:86400' => 'deny', 'deny:604800' => 'deny', 'challenge:3600' => 'challenge', 'captcha:3600' => 'captcha', 'allow:3600' => 'allow') as $k => $kind) {
	$r = $do(array('identity' => '203.0.113.10', 'quick' => $k));
	$p = gp_override_peek($kind, '203.0.113.10');
	$was = $p[0] === $kind && abs($p[1] - (int)explode(':', $k)[1]) <= 2;
	$u = $undo($r);
	t_ok("$k: set for that long, and its Undo leaves nothing", $was && $r['msgs'][0][0] === 'ok' && $u['msgs'][0][0] === 'ok' && gp_override_peek($kind, '203.0.113.10')[0] === '', $said($r) . ' ' . json_encode($p));
}
$do(array('identity' => '203.0.113.10', 'quick' => 'deny:900'));
$r = $do(array('identity' => '203.0.113.10', 'quick' => 'deny:604800'));
$undo($r);
t_ok('Undo of a longer block puts the shorter one back', abs(gp_override_peek('deny', '203.0.113.10')[1] - 900) <= 3);
$h = $menu('203.0.113.10');
t_ok('a block in force: the menu says so, offers to remove it, and folds the other choices', strpos($h, 'data-qm-is="deny"') !== false && strpos($h, 'value="drop">Remove block') !== false && strpos($h, 'data-qm-more>') !== false && strpos($h, '14 minutes left') + strpos($h, '15 minutes left') > 0);
$r = $do(array('identity' => '203.0.113.10', 'do' => 'drop', 'kind' => 'deny'));
$gone = gp_override_peek('deny', '203.0.113.10')[0] === '';
$undo($r);
t_ok('Remove takes the block off, and Undo brings it back with the time it had', $gone && abs(gp_override_peek('deny', '203.0.113.10')[1] - 900) <= 4, $said($r));
$do(array('identity' => '203.0.113.10', 'do' => 'drop', 'kind' => 'deny'));
t_ok('Remove of one that has ended says so', $do(array('identity' => '203.0.113.10', 'do' => 'drop', 'kind' => 'deny'))['msgs'][0][0] === 'warn');
$r = $do(array('identity' => 'devA', 'do' => 'custom', 'kind' => 'captcha', 'n' => '2', 'unit' => 'day'));
t_ok('Custom: a kind and a time of one\'s own, also for a device', gp_override_peek('captcha', 'devA')[0] === 'captcha' && abs(gp_override_peek('captcha', 'devA')[1] - 172800) <= 2, $said($r));
$undo($r);
foreach (array(array('31', 'day'), array('0', 'hour'), array('-1', 'hour'), array('1.5', 'hour'), array('5', 'year'), array('', 'hour')) as $x) {
	$r = $do(array('identity' => 'devA', 'do' => 'custom', 'kind' => 'deny', 'n' => $x[0], 'unit' => $x[1]));
	t_ok('Custom: "' . implode(' ', $x) . '" is refused and the form stays open', $r['msgs'][0][0] === 'error' && $r['open'] === 'custom' && gp_override_peek('deny', 'devA')[0] === '');
}
t_ok('an unknown choice, an unknown kind and a bad name change nothing', $do(array('identity' => 'devA', 'quick' => 'deny:9999'))['msgs'][0][0] === 'error' && $do(array('identity' => 'devA', 'do' => 'custom', 'kind' => 'x', 'n' => '1', 'unit' => 'hour'))['msgs'][0][0] === 'error'
	&& $do(array('identity' => "a b", 'quick' => 'deny:900'))['msgs'][0][0] === 'error' && gp_override_peek('deny', 'devA')[0] === '');

// ---- permanently
$h = $menu('203.0.113.10');
t_ok('permanently: with no blocklist the menu offers to create one', !$lists() && strpos($h, 'data-qm-pick') === false && strpos($h, '<input type="hidden" name="list" value="+">') !== false && strpos($h, 'You have no blocklist yet') !== false && strpos($h, '>Block permanently</button>') !== false);
$r = $do(array('identity' => '203.0.113.10', 'do' => 'perm', 'list' => '+', 'name' => ''));
t_ok('permanently: a list needs a name; nothing is made without one', $r['msgs'][0][0] === 'error' && $r['open'] === 'perm' && !$lists());
$r = $do(array('identity' => '203.0.113.10', 'do' => 'perm', 'list' => '+', 'name' => 'By hand'));
$l = $lists()[0] ?? array();
t_ok('permanently: the new blocklist is active and the guard\'s own lookup finds the IP address at once', $r['msgs'][0][0] === 'ok' && ($l['name'] ?? '') === 'By hand' && $l['type'] === 'block' && $l['mode'] === 'enforce' && $l['enabled'] && $held('203.0.113.10') !== null && !$held('203.0.113.10')['monitor'], $said($r));
$h = $menu('203.0.113.10');
t_ok('permanently: the menu then says it is blocked, on which list, offers to take it off, and does not offer to block it permanently again', strpos($h, 'Blocked permanently') !== false && strpos($h, 'on the blocklist “By hand”') !== false && strpos($h, 'value="unlist"') !== false && strpos($h, 'data-qm-step="perm"') === false);
$u = $undo($r);
t_ok('permanently: Undo removes the entry and the list made for it', $u['msgs'][0][0] === 'ok' && !$lists() && $held('203.0.113.10') === null, $said($u));
$r = $do(array('identity' => '203.0.113.10', 'do' => 'perm', 'list' => '+', 'name' => 'By hand'));
$do(array('identity' => '203.0.113.11', 'do' => 'perm', 'list' => 'by-hand'));
$undo($r);
t_ok('permanently: Undo keeps the list when something else was added to it meanwhile', count($lists()) === 1 && gp_quick_line('by-hand', '203.0.113.11') !== null && gp_quick_line('by-hand', '203.0.113.10') === null);
gp_iplists_save(array('name' => 'Second', 'type' => 'block', 'mode' => 'monitor', 'enabled' => '1', 'text' => "198.51.100.0/24\n"), null, 'owner', $ME);
gp_iplists_save(array('name' => 'Friends', 'type' => 'allow', 'mode' => 'enforce', 'enabled' => '1', 'text' => "192.0.2.0/28\n"), null, 'owner', $ME);
gp_quick_fresh();
$h = $menu('203.0.113.12');
preg_match_all('~<option value="([^"]+)"( selected)?>([^<]+)</option>~', substr($h, (int)strpos($h, 'data-qm-pick'), 700), $op);
t_ok('permanently: the picker has the blocklists only, says which one does not block, and starts at the list used last', $op[1] === array('by-hand', 'second', '+') && $op[2][0] === ' selected' && strpos($op[3][1], 'does not block') !== false, json_encode($op));
$r = $do(array('identity' => '203.0.113.12', 'do' => 'perm', 'list' => 'second'));
t_ok('permanently: on a list in monitor mode the answer says that nothing is blocked', $r['msgs'][0][0] === 'warn' && strpos($r['msgs'][0][1], 'not blocked') !== false, $said($r));
t_ok('permanently: the last choice is remembered, per user', gp_quick_last_list('owner', gp_quick_lists()) === 'second' && gp_quick_last_list('someone', gp_quick_lists()) === 'by-hand');
$undo($r);
$r = $do(array('identity' => '203.0.113.11', 'do' => 'perm', 'list' => 'by-hand'));
t_ok('permanently: one that is on the list already is said, with no Undo that would remove it', $r['msgs'][0][0] === 'warn' && $r['msgs'][0][2] === null);
$r = $do(array('identity' => 'devA', 'do' => 'perm', 'list' => 'by-hand', 'sure' => '1'));
t_ok('permanently: a device is refused by the server too', $r['msgs'][0][0] === 'error' && strpos($r['msgs'][0][1], 'Only an IP address') === 0);
$r = $do(array('identity' => $ME, 'do' => 'perm', 'list' => 'by-hand', 'sure' => '1'));
t_ok('permanently: the safety caps hold: your own IP address is refused, on an existing and on a new list', $r['msgs'][0][0] === 'error' && strpos($r['msgs'][0][1], 'safety caps') !== false && gp_quick_line('by-hand', $ME) === null
	&& $do(array('identity' => '127.0.0.1', 'do' => 'perm', 'list' => '+', 'name' => 'Zed', 'sure' => '1'))['msgs'][0][0] === 'error' && count($lists()) === 3, $said($r));
t_ok('permanently: an allowlist, an unknown list and no list are refused', $do(array('identity' => '203.0.113.12', 'do' => 'perm', 'list' => 'friends'))['msgs'][0][0] === 'error' && $do(array('identity' => '203.0.113.12', 'do' => 'perm', 'list' => 'nope'))['msgs'][0][0] === 'error' && $do(array('identity' => '203.0.113.12', 'do' => 'perm'))['msgs'][0][0] === 'error');

// ---- the warnings
foreach (array('203.0.113.20' => array('paid', 'passed'), '5.120.0.9' => array('shared'), '100.64.1.1' => array('shared'), '203.0.113.12' => array()) as $ip => $want) {
	$got = array_keys(gp_quick_warnings(gp_quick_facts($ip)));
	t_ok("warning: $ip has " . ($want ? implode(' and ', $want) : 'none'), $got === $want, json_encode($got));
	$r = $do(array('identity' => $ip, 'do' => 'perm', 'list' => 'by-hand'));
	$on = gp_quick_line('by-hand', $ip) !== null;
	t_ok("warning: $ip " . ($want ? 'is not blocked before the warning was confirmed, and the menu shows it' : 'is blocked with one press'), $want ? (!$on && $r['open'] === 'perm' && strpos($menu($ip, $r), 'data-qm-warn="' . $want[0] . '"') !== false && strpos($menu($ip, $r), 'Block permanently anyway') !== false) : $on, $said($r));
	if ($want) { $r = $do(array('identity' => $ip, 'do' => 'perm', 'list' => 'by-hand', 'sure' => '1')); t_ok("warning: $ip is blocked once confirmed", gp_quick_line('by-hand', $ip) !== null, $said($r)); }
	$undo($r);
}
$no = array('known' => false) + gp_quick_facts('203.0.113.12');
t_ok('warning: without the search index the menu says that it cannot know who uses the IP address', array_keys(gp_quick_warnings($no)) === array('unknown') && strpos($menu('203.0.113.12', array('facts' => $no)), 'data-qm-warn="unknown"') !== false);

// ---- lists in force
$r = $do(array('identity' => '192.0.2.5', 'quick' => 'deny:900'));
t_ok('an active allowlist that holds the IP address: the menu names the list and the range, and a block says that it has no effect', strpos($menu('192.0.2.5'), 'on the allowlist “Friends” (range 192.0.2.0/28)') !== false && strpos($menu('192.0.2.5'), 'value="unlist"') === false && strpos($said($r), 'warn: This has no effect') !== false, $said($r));
$undo($r);
gp_iplists_save(array('id' => 'by-hand', 'name' => 'By hand', 'mode' => 'enforce', 'enabled' => '1', 'text' => "203.0.113.30  # expires=2099-01-01 ticket 7\n", 'edit_mode' => 'add'), null, 'owner', $ME);
$r = $do(array('identity' => '203.0.113.30', 'quick' => 'allow:3600'));
t_ok('an allow for one that is on an active blocklist says that the list wins', strpos($said($r), 'Take it off the list instead') !== false, $said($r));
$undo($r);
$r = $do(array('identity' => '203.0.113.30', 'do' => 'unlist', 'list' => 'by-hand'));
$off = gp_quick_line('by-hand', '203.0.113.30') === null && $held('203.0.113.30') === null;
$undo($r);
t_ok('Take off the list works at once, and Undo puts the entry back with its comment and expiry', $off && gp_quick_line('by-hand', '203.0.113.30') === array('expires=2099-01-01 ticket 7') && $held('203.0.113.30') !== null, json_encode(gp_quick_line('by-hand', '203.0.113.30')));
t_ok('one on two levels (a list and an override) shows both, each with its own removal', (function () use ($do, $menu) { $do(array('identity' => '203.0.113.30', 'quick' => 'captcha:3600')); $h = $menu('203.0.113.30'); return substr_count($h, 'class="g-qm-is"') === 2 && strpos($h, 'Remove CAPTCHA') !== false; })());
$do(array('identity' => '2001:DB8::1', 'do' => 'perm', 'list' => 'by-hand', 'sure' => '1'));
t_ok('an IPv6 address is found again in its canonical form', strpos($menu('2001:db8:0::1'), 'Blocked permanently') !== false);
t_ok('the audit log has every change: overrides, their removal and Undo, the list entries', count(array_intersect(array('override_deny 203.0.113.10', 'override_undo 203.0.113.10', 'override_clear 203.0.113.10', 'override_captcha devA'), $audit())) === 4
	&& count(array_filter($audit(), function ($e) { return strpos($e, 'by-hand') !== false; })) >= 6, implode(', ', array_unique($audit())));

// ---- the message, and the store down
$r = $do(array('identity' => '203.0.113.40', 'quick' => 'deny:900'));
$h = $menu('203.0.113.40', $r);
t_ok('after an action the menu has the message with Undo (a form that comes back to the menu) and folds the rest', strpos($h, 'data-qm-msg') !== false && strpos($h, 'Blocked for 15 minutes.') !== false && preg_match('~data-undo>.*name="menu" value="1".*name="do" value="undo"~s', $h) === 1 && strpos($h, 'data-qm-now') === false && strpos($h, 'data-qm-more') !== false);
$v = gp_undo_valid($r['msgs'][0][2]);
t_ok('the Undo is one the panel accepts', $v !== null && strpos($h, 'name="back" value="' . gp_e($BACK) . '"') !== false);
$r = gp_quick_do(array('identity' => '203.0.113.41', 'quick' => 'deny:900', 'back' => 'https://evil.example/'), 'owner', $ME);
t_ok('a way back to another site is not carried into the Undo', $r['msgs'][0][0] === 'ok' && !isset($r['msgs'][0][2]['f']['back']));
redis_stop();
$h = $menu('203.0.113.12'); $r = $do(array('identity' => '203.0.113.12', 'quick' => 'deny:900'));
$r2 = $do(array('identity' => '203.0.113.50', 'do' => 'perm', 'list' => 'by-hand', 'sure' => '1'));
t_ok('Redis down: the temporary choices are off and say why, a permanent block still works', substr_count($h, ' disabled') === 7 && strpos($h, 'cannot be reached') !== false && $r['msgs'][0][0] === 'error' && $r2['msgs'][0][0] === 'ok', $said($r2) . ' ' . substr_count($h, ' disabled'));

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL ? 1 : 0);
