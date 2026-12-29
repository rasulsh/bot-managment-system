<?php
// "Tried the CAPTCHA and could not solve it" (2026.12.46, panel/captchastuck.php) on seven days of sample logs: who is in the list and why, a bot, a
// customer and a shared IP address, what asked for the CAPTCHA, the buttons, and the search index over an update and a rollback. Run through
// scripts/captcha-help-test.sh list.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opt = getopt('', array('root:', 'redis-port:', 'http-port:', 'work:', 'prev:', 'part:', 'shots:'));
$ROOT = rtrim((string)($opt['root'] ?? dirname(__DIR__)), '/');
$WORK = rtrim((string)($opt['work'] ?? sys_get_temp_dir() . '/gv-capstuck'), '/');
$PREV = rtrim((string)($opt['prev'] ?? ''), '/');
if ($PREV !== '' && !is_file($PREV . '/guard/guard.php')) { $PREV = ''; }
define('GV_BOOT', 1); define('GP_BOOT', 1); define('GV_NO_AUTORUN', 1);
foreach (array('logs', 'data', 'geo', 'lists', 'analyzer') as $d) { @mkdir($WORK . '/' . $d, 0777, true); }
$config = function (array $o = array()) use ($WORK, $ROOT, $opt) {
	file_put_contents($WORK . '/cfg.php', "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . '; return array_replace_recursive($c, ' . var_export($o + array('log_dir' => $WORK . '/logs', 'log_retention_days' => 30,
		'panel_data_dir' => $WORK . '/data', 'exempt_paths' => array(), 'redis' => array('host' => '127.0.0.1', 'port' => (int)($opt['redis-port'] ?? 6451), 'timeout' => 0.5)), true) . ");\n");
};
$config();
foreach (array('GV_CONFIG' => 'cfg.php', 'GV_OVERLAY' => 'ov.json', 'GV_PANEL_DATA' => 'data', 'GV_LOGINDEX_DB' => 'data/logindex.sqlite', 'GV_RULES' => 'data/rules.json', 'GV_IPLISTS' => 'data/iplists.json', 'GV_AUDIT' => 'data/audit.jsonl',
	'GV_ANALYZER_DIR' => 'analyzer', 'GV_GEO_DIR' => 'geo', 'GV_LISTS_DIR' => 'lists') as $k => $v) { putenv($k . '=' . $WORK . '/' . $v); }
require $ROOT . '/guard/guard.php';
require_once $ROOT . '/guard/allowance.php';
foreach (array('config_io', 'auth', 'acl', 'data', 'filters', 'ui', 'shell', 'monitor', 'logpage', 'logindex', 'logsearch', 'insights', 'ready', 'rules', 'overrides', 'labels', 'iplists', 'feeds', 'geo', 'dash', 'cases', 'confirm', 'autopilot', 'captypes', 'allowance', 'appcheck', 'captchastuck') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
$LANG = require $ROOT . '/panel/lang.php';
function gp_t($k) { global $LANG; return isset($LANG[$k]) ? $LANG[$k] : $k; }
$FAILS = 0; $COUNT = 0;
function ok($name, $cond, $detail = '') { global $FAILS, $COUNT; $COUNT++; if (!$cond) { $FAILS++; } echo ($cond ? 'PASS  ' : 'FAIL  ') . $name . ($cond || $detail === '' ? '' : "  [$detail]") . "\n"; }
function head($t) { echo "\n-- $t\n"; }

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
const DESK = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const BOT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/88.0.4324.96 Safari/537.36';
$now = time(); $day = array(); $seq = 0;
$row = function ($t, $ip, $ua, $act, array $x = array()) use (&$day, &$seq) {
	$day[date('Ymd', (int)$t)][] = array($t, json_encode(array('ts' => $t + 0.0) + $x + array('rid' => sprintf('%012x', ++$seq), 'ip' => $ip, 'cc' => 'IR', 'asn' => 58224, 'dev' => '', 'ua' => $ua, 'uah' => substr(md5($ua), 0, 12), 'm' => 'GET',
		'p' => '/', 'q' => '', 'ref' => '', 'nav' => 1, 'aj' => 0, 'sc' => 0, 'esc' => 0, 'rs' => array(), 'tok' => 'm', 'act' => $act, 'sh' => 0)));
};
$ok = function ($t, $ip, $ua, $dev, $p, array $x = array()) use ($row) { $row($t, $ip, $ua, 'allow', $x + array('dev' => $dev, 'tok' => 'v', 'p' => $p)); };
$ask = function ($t, $ip, $ua, $dev, array $rs, array $x = array()) use ($row) { $row($t, $ip, $ua, 'challenge', $x + array('dev' => $dev, 'tok' => $dev === '' ? 'm' : 'v', 'rs' => $rs, 'cap' => 'show', 'cty' => 'shapes', 'p' => '/product/asked')); };
// An answer as the guard logs it: a POST without a device.
$answer = function ($n, $t, $ip, $ua, array $x = array()) use ($row) { for ($i = 0; $i < $n; $i++) { $row($t + $i * 20, $ip, $ua, 'nonce_bad', $x + array('m' => 'POST', 'cap' => 'wrong', 'cty' => 'shapes', 'tok' => 'm')); } };
$solve = function ($t, $ip, $ua, $dev, array $x = array()) use ($row) { $row($t, $ip, $ua, 'token_issued', $x + array('m' => 'POST', 'dev' => $dev, 'cap' => 'ok', 'cty' => 'shapes')); };
$D = function ($n) { return substr(md5('dev' . $n), 0, 24); };
$H = $now - 3 * 3600;

// 1. The iPhone from the Torob ad: the shop as people use it, ten tabs, then the reading allowance asks. 14 failed answers; the contact page is behind it too.
$row($H, '5.112.0.1', IPHONE, 'challenge', array('asn' => 197207)); $row($H + 2, '5.112.0.1', IPHONE, 'token_issued', array('m' => 'POST', 'dev' => $D(1), 'asn' => 197207));
for ($i = 0; $i < 11; $i++) { $ok($H + 5 + $i, '5.112.0.1', IPHONE, $D(1), '/product/p' . $i, array('asn' => 197207)); }
$ok($H + 20, '5.112.0.1', IPHONE, $D(1), '/product/p1', array('asn' => 197207));                   // the same product again
$ask($H + 60, '5.112.0.1', IPHONE, $D(1), array('READ_ASK'), array('asn' => 197207)); $answer(12, $H + 70, '5.112.0.1', IPHONE, array('asn' => 197207));
$answer(1, $H + 400, '5.112.0.1', IPHONE, array('asn' => 197207, 'cap' => 'fail')); $answer(1, $H + 900, '5.112.0.1', IPHONE, array('asn' => 197207, 'cap' => 'exp'));
$row($H + 950, '5.112.0.1', IPHONE, '429', array('asn' => 197207, 'dev' => $D(1), 'tok' => 'v', 'rs' => array('READ_ASK', 'CAPT_BUDGET'), 'p' => '/contact'));
// 2. A basket, and a rule from the first page on; on and off for nine hours, the basket from another address of the same phone.
$row($now - 40000, '5.112.0.9', DESK, 'allow', array('dev' => $D(2), 'tok' => 'v', 'm' => 'POST', 'aj' => 1, 'q' => 'route=checkout/cart/add', 'p' => '/index.php'));
$ask($now - 34000, '5.112.0.2', DESK, $D(2), array('RULE:r1')); $answer(2, $now - 33990, '5.112.0.2', DESK); $answer(2, $now - 2000, '5.112.0.2', DESK, array('cty' => 'turnstile', 'cfb' => 'fs'));
// 3. A bot with a text reader: no session, a high score, many wrong answers, no device.
for ($i = 0; $i < 40; $i++) { $ask($H + $i * 10, '10.3.0.1', BOT, '', array('CAPT_SCORE', 'GEO'), array('asn' => 24940, 'sc' => 45, 'esc' => 55)); $answer(1, $H + $i * 10 + 3, '10.3.0.1', BOT, array('asn' => 24940, 'cap' => 'auto', 'sc' => 45)); }
// 4. A scraper with a pass of the browser check that read 300 products first.
for ($i = 0; $i < 300; $i++) { $ok($H + $i, '10.4.0.1', BOT, $D(4), '/product/x' . $i); } $ask($H + 400, '10.4.0.1', BOT, $D(4), array('RULE:gone')); $answer(5, $H + 410, '10.4.0.1', BOT);
// 5. One address, one browser, two people: both answer wrong, nobody solves.
foreach (array(51, 52) as $k => $n) { $ok($H + $k, '5.112.5.1', IPHONE, $D($n), '/category/a'); $ask($H + 50 + $k, '5.112.5.1', IPHONE, $D($n), array('READ_ASK')); $answer(2, $H + 60 + $k, '5.112.5.1', IPHONE); }
// 6. The same, and one of them solves it afterwards: not in the list. The other browser behind the address is a visitor of its own.
$ask($H, '5.112.6.1', IPHONE, $D(61), array('READ_ASK')); $answer(6, $H + 10, '5.112.6.1', IPHONE); $solve($H + 500, '5.112.6.1', IPHONE, $D(62)); $ask($H, '5.112.6.1', DESK, $D(63), array('CHAL_IGNORED')); $answer(3, $H + 10, '5.112.6.1', DESK);
// 7. Solved, then three more; solved after five; two only; three, eight days ago; one eight days ago and two now.
$ask($H, '10.7.0.1', DESK, '', array()); $answer(5, $H + 10, '10.7.0.1', DESK); $solve($H + 200, '10.7.0.1', DESK, $D(71)); $ask($H + 300, '10.7.0.1', DESK, '', array('DEV_HOUR')); $answer(3, $H + 310, '10.7.0.1', DESK);
$ask($H, '10.7.0.2', DESK, '', array()); $answer(5, $H + 10, '10.7.0.2', DESK); $solve($H + 200, '10.7.0.2', DESK, $D(72));
$ask($H, '10.7.0.3', DESK, '', array()); $answer(2, $H + 10, '10.7.0.3', DESK);
$answer(3, $now - 8 * 86400, '10.7.0.4', DESK); $answer(1, $now - 8 * 86400, '10.7.0.5', DESK); $answer(2, $H, '10.7.0.5', DESK);
// 8. Autopilot's temporary CAPTCHA on a device, one the owner set on an address, an Autopilot rule on a group, an escalation, no cause.
$ask($H, '10.8.0.1', DESK, $D(81), array('OVR_CAPTCHA')); $answer(3, $H + 10, '10.8.0.1', DESK); $ask($H, '10.8.0.2', DESK, '', array('OVR_CAPTCHA')); $answer(3, $H + 10, '10.8.0.2', DESK);
$ask($H, '10.8.0.3', DESK, '', array('RULE:ap-grp1'), array('asn' => 197207)); $answer(3, $H + 10, '10.8.0.3', DESK, array('asn' => 197207)); $row($H, '10.8.0.4', DESK, 'challenge', array('cap' => 'esc', 'cty' => 'classic', 'rs' => array('CAPT_ESC'))); $answer(3, $H + 10, '10.8.0.4', DESK, array('cty' => 'classic'));
$ask($H, '10.8.0.5', DESK, '', array('CAPT_LATER'), array('asn' => 197207)); $answer(3, $H + 10, '10.8.0.5', DESK, array('asn' => 197207, 'cap' => 'inv'));
// 9. A basket flood; a scanner with a basket; the right answer that got no token (minting limit) counts as failed; a crawler's name with a session.
for ($i = 0; $i < 200; $i++) { $row($H + $i / 10, '10.9.0.1', BOT, 'allow', array('dev' => $D(91), 'tok' => 'v', 'm' => 'POST', 'aj' => 1, 'q' => 'route=checkout/cart/add', 'p' => '/index.php')); } $ask($H + 100, '10.9.0.1', BOT, $D(91), array('RULE:r1')); $answer(3, $H + 110, '10.9.0.1', BOT);
$row($H, '10.9.0.2', DESK, 'allow', array('dev' => $D(92), 'tok' => 'v', 'm' => 'POST', 'aj' => 1, 'q' => 'route=checkout/cart/add', 'p' => '/index.php')); $row($H + 1, '10.9.0.2', DESK, '404_hp', array('p' => '/wp-login.php')); $ask($H + 2, '10.9.0.2', DESK, $D(92), array('RULE:r1')); $answer(3, $H + 10, '10.9.0.2', DESK);
$ask($H, '10.9.0.3', DESK, '', array('RULE:r1')); $answer(2, $H + 10, '10.9.0.3', DESK); $row($H + 90, '10.9.0.3', DESK, 'mint_limited', array('m' => 'POST', 'cap' => 'ok', 'cty' => 'shapes'));
// 10. A page view that was only checked (never served) and one without JavaScript are no normal session.
$row($H, '10.10.0.1', DESK, 'challenge'); $ask($H + 5, '10.10.0.1', DESK, '', array('RULE:r1')); $answer(3, $H + 10, '10.10.0.1', DESK);
$row($H, '10.10.0.2', DESK, 'allow'); $ask($H + 5, '10.10.0.2', DESK, '', array('RULE:r1')); $answer(3, $H + 10, '10.10.0.2', DESK);
$row($H, '10.10.0.3', DESK, 'allow'); $row($H + 1, '10.10.0.3', DESK, 'allow', array('aj' => 1, 'q' => 'route=common/cart/info', 'p' => '/index.php')); $ask($H + 5, '10.10.0.3', DESK, '', array('RULE:r1')); $answer(3, $H + 10, '10.10.0.3', DESK);

$write = function () use (&$day, $WORK) { foreach ($day as $d => $l) { usort($l, function ($a, $b) { return $a[0] <=> $b[0]; }); file_put_contents("$WORK/logs/guard-$d.jsonl", implode("\n", array_column($l, 1)) . "\n"); } };
$write();
$cron = function ($root, $cmd = 'cron') { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/logindex.php') . ' ' . $cmd . ' --throttle=100 --max-rows-per-second=0 2>&1', $o, $rc); return array($rc, implode("\n", $o)); };
$file = $WORK . '/data/captcha-stuck.json';
$rows = function () use ($WORK) { $db = gp_lx_open_reader($WORK . '/data/logindex.sqlite'); $n = (int)$db->val('SELECT count(*) FROM requests'); $db->close(); return $n; };

$rows2 = function () use ($WORK) { $db = gp_lx_open_reader($WORK . '/data2/logindex.sqlite'); $n = (int)$db->val('SELECT count(*) FROM requests'); $db->close(); return $n; };

head('Update and rollback');
if ($PREV !== '') {
	list($rc, $o) = $cron($PREV, 'backfill'); ok('the previous release builds the index of every day and knows no list', $rc === 0 && $rows() === $seq && !is_file($file), $o);
	list($rc, $o) = $cron($ROOT); ok('update: the job counts the list from the index as it is, without a warning', $rc === 0 && is_file($file) && strpos($o, 'WARN') === false && $rows() === $seq && preg_match('/CAPTCHA not solved: \d+ could/', $o) === 1, $o);
	$row($now, '10.99.0.1', DESK, 'allow'); $write(); list($rc, $o) = $cron($PREV); ok('rollback: the previous release goes on with the same index and leaves the file alone', $rc === 0 && $rows() === $seq && is_file($file) && strpos($o, 'WARN') === false, $o);
	$row($now + 1, '10.99.0.1', DESK, 'allow'); $write(); unlink($file);
}
list($rc, $o) = $cron($ROOT, $PREV !== '' ? 'cron' : 'backfill'); ok('the job of this release', $rc === 0 && $rows() === $seq && strpos($o, 'WARN') === false && is_file($file), $o);
$m = filemtime($file); touch($file, $m - 5); clearstatcache(); $cron($ROOT); clearstatcache(); ok('counted at most every half hour', filemtime($file) === $m - 5);

head('Who is in the list');
$c = gp_cs_counted(); $by = array(); foreach ($c['items'] as $it) { $by[$it['ip'] . ($it['ua'] === IPHONE ? ' iPhone' : '')] = $it; }
$want = array('5.112.0.1 iPhone', '5.112.0.2', '10.3.0.1', '10.4.0.1', '5.112.5.1 iPhone', '5.112.6.1', '10.7.0.1', '10.8.0.1', '10.8.0.2', '10.8.0.3', '10.8.0.4', '10.8.0.5', '10.9.0.1', '10.9.0.2', '10.9.0.3', '10.10.0.1', '10.10.0.2', '10.10.0.3');
$got = array_keys($by); sort($got); $w = $want; sort($w);
ok('at least 3 failed answers and no solve after them; not: solved later, two only, eight days ago', $got === $w && $c['n'] === count($want), json_encode(array_merge(array_diff($got, $w), array('-'), array_diff($w, $got))));
$i = $by['5.112.0.1 iPhone'];
ok('the customer from the ad: 14 tries on one device, first and last, 11 product pages, no basket, asked by the reading allowance, a possible customer because of the session before it', $i['n'] === 14 && $i['dev'] === $D(1) && $i['from'] === $H + 70 && $i['to'] === $H + 900 && $i['products'] === 11 && $i['basket'] === 0
	&& $i['by'] === 'allowance' && $i['possible'] === 'session' && $i['type'] === 'shapes' && $i['asn'] === 197207, json_encode($i));
$i = $by['5.112.0.2'];
ok('the customer with a basket, on and off for nine hours, the basket from another address of the same device', $i['n'] === 4 && $i['possible'] === 'basket' && $i['basket'] === 2 && $i['adds'] === 1 && $i['by'] === 'rule' && $i['rule'] === 'r1' && $i['to'] - $i['from'] > 30000 && $i['type'] === 'shapes', json_encode($i));
$i = $by['10.3.0.1']; ok('the bot with a text reader: in the list, never a possible customer; its score is named', $i['n'] === 40 && $i['possible'] === '' && $i['by'] === 'score' && $i['score'] === 55 && $i['dev'] === '' && $i['devs'] === 0, json_encode($i));
$i = $by['10.4.0.1']; ok('300 product pages before the CAPTCHA are no normal session', $i['possible'] === '' && $i['products'] === 300, json_encode($i));
$i = $by['5.112.5.1 iPhone']; ok('a shared address: two devices, one entry, no single device claimed', $i['devs'] === 2 && $i['dev'] === '' && $i['n'] === 4, json_encode($i));
ok('...a solve by one of them takes both out; the other browser behind the address stays', !isset($by['5.112.6.1 iPhone']) && $by['5.112.6.1']['by'] === 'ignored' && $by['5.112.6.1']['n'] === 3);
$i = $by['10.7.0.1']; ok('only what came after the last solve counts', $i['n'] === 3 && $i['from'] === $H + 310 && $i['by'] === 'device', json_encode($i));
ok('a right answer that got no token is a failed one', $by['10.9.0.3']['n'] === 3);
ok('no possible customers: a basket flood, a scanner with a basket, a page that was only checked, a page without JavaScript', array($by['10.9.0.1']['possible'], $by['10.9.0.2']['possible'], $by['10.10.0.1']['possible'], $by['10.10.0.2']['possible']) === array('', '', '', '') && $by['10.10.0.3']['possible'] === 'session');
ok('what asked: a rule, an override, an escalation, the settings', array($by['10.4.0.1']['rule'], $by['10.8.0.2']['by'], $by['10.8.0.4']['by'], $by['10.8.0.4']['type'], $by['10.8.0.5']['by']) === array('gone', 'override', 'esc', 'classic', 'settings'));
$p = array_map(function ($x) { return $x['possible'] !== ''; }, $c['items']); $q = $p; rsort($q);
ok('possible customers come first and are counted', $p === $q && $c['possible'] === count(array_filter($p)) && $c['possible'] === 4, json_encode($p));
$lx = gp_lx_state(true); $x = gp_cs_count($lx['db'], $now, array('/wp-login.php')); $y = array(); foreach ($x['items'] as $it) { $y[$it['ip']] = $it['possible']; }
ok('an exempted path is no scanner\'s', $y['10.9.0.2'] === 'basket');
ok('the codes, one by one', gp_cs_cause("\x1fRULE:a\x1fREAD_ASK\x1f") === array('allowance', '') && gp_cs_cause("\x1fSH_CAPT_SCORE\x1f") === array('settings', '') && gp_cs_cause('') === array('settings', '') && gp_cs_cause(null) === array('settings', '') && gp_cs_kind('token_issued', 'fb') === '' && gp_cs_kind('mint_limited', 'ok') === 'fail' && gp_cs_kind('allow', '') === '');

head('The buttons');
$base = array('g' => null, 'asn' => 1, 'cc' => 'IR', 'why' => array(), 'n' => 9, 'run' => 1, 'hits' => 0, 'shown' => 0, 'solved' => 0, 'renewed' => 0, 'last' => $now, 'd' => 3, 'made' => $H - 100, 'until' => $now + 86400);
$grp = array('id' => 'ap-grp1', 'name' => 'Autopilot: a group', 'enabled' => true, 'mode' => 'enforce', 'action' => 'captcha', 'priority' => 5, 'skip_verified_bots' => true, 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('Chrome/126')), 'path' => null, 'country' => null, 'asn' => null, 'expires_at' => $now + 86400,
	'pow_bits' => 0, 'note' => '', 'created_by' => 'autopilot', 'created_at' => 0, 'updated_at' => 0);
file_put_contents($WORK . '/data/rules.json', json_encode(array('rules' => array($grp))));
$conn = gp_redis(); gp_override_set('captcha', $D(81), 86400);
gp_derived_write('autopilot', array('mode' => 'on', 'at' => $now, 'active' => array('dev:' . $D(81) => $base + array('key' => 'dev:' . $D(81), 'kind' => 'reader', 'act' => 'captcha', 'who' => $D(81)),
	'grp:1' => $base + array('key' => 'grp:1', 'kind' => 'group', 'act' => 'rule', 'who' => '', 'rule' => 'ap-grp1', 'sig' => gp_ap_rule_sig(gp_rules_state()['rules'][0] ?? array())))) + gp_ap_blank());
$live = function () { $o = array(); foreach (gp_cs_live(gp_cs_counted()['items']) as $it) { $o[$it['ip'] . ($it['ua'] === IPHONE ? ' iPhone' : '')] = $it; } return $o; };
$l = $live();
ok('the reading allowance is not on: the device is let in for 7 days instead', $l['5.112.0.1 iPhone']['do'] === array('allow', $D(1)), json_encode($l['5.112.0.1 iPhone']));
gp_config_save(array('allowance.mode' => 'on'), 'owner', ''); $l = $live();
ok('the reading allowance is on: Undo for that device', gp_al_mode() === 'on' && $l['5.112.0.1 iPhone']['do'] === array('al', $D(1)), gp_al_mode() . json_encode($l['5.112.0.1 iPhone']['do']));
ok('Autopilot\'s own CAPTCHA on a device: Undo, and Autopilot is named; the owner\'s override and a rule: allow', $l['10.8.0.1']['do'] === array('ap', 'dev:' . $D(81)) && $l['10.8.0.1']['auto'] !== null && $l['10.8.0.2']['do'] === array('allow', '10.8.0.2') && $l['10.8.0.2']['auto'] === null && $l['5.112.0.2']['do'] === array('allow', $D(2)), json_encode(array($l['10.8.0.1']['do'], $l['10.8.0.2']['do'], $l['5.112.0.2']['do'])));
ok('an Autopilot rule on a group, no device, a mobile address: Undo of the group\'s action, said as such', $l['10.8.0.3']['do'] === array('group', 'grp:1'), json_encode($l['10.8.0.3']));
ok('no button for several devices, or for a shared address without a device; the reason is said', $l['5.112.5.1 iPhone']['do'] === null && $l['5.112.5.1 iPhone']['no'] === 'devices' && $l['10.8.0.5']['do'] === null && $l['10.8.0.5']['no'] === 'shared', json_encode(array($l['5.112.5.1 iPhone'], $l['10.8.0.5'])));
$id = function ($k) use ($by) { return $by[$k]['id']; };
ok('four possible customers for the Overview', gp_cs_open(gp_cs_counted()) === 4 && gp_cs_open(null) === 0);
$r = gp_cs_do($id('10.10.0.3'), 'allow', 'owner', '192.0.2.1'); $l = $live(); $v = gp_override_peek('allow', '10.10.0.3');
ok('"Allow for 7 days" on an address: in force, in the audit log, with an Undo; the row and the Overview know it', $r[0] && $v[0] === 'allow' && $v[1] > 604700 && $l['10.10.0.3']['done'] === 'allowed' && $l['10.10.0.3']['do'] === null && gp_cs_open(gp_cs_counted()) === 3 && gp_undo_valid($r[2]) !== null && $r[2]['f']['prev_kind'] === '' && strpos((string)file_get_contents($WORK . '/data/audit.jsonl'), '"override_allow"') !== false, json_encode(array($r, $v)));
ok('...the Undo of the message takes it back', gp_override_restore('10.10.0.3', 'allow', '', 0, 'owner', '') && $live()['10.10.0.3']['done'] === '');
$r = gp_cs_do($id('5.112.0.1 iPhone'), 'al', 'owner', ''); $l = $live();
ok('Undo of the reading allowance: this device is left alone, the row says so', $r[0] && isset(gp_al_state()['free'][$D(1)]) && $l['5.112.0.1 iPhone']['done'] === 'undone' && $l['5.112.0.1 iPhone']['do'] === null, json_encode($r));
$r = gp_cs_do($id('10.8.0.1'), 'ap', 'owner', ''); $l = $live();
ok('Undo of Autopilot\'s action: its CAPTCHA is gone', $r[0] && gp_override_peek('captcha', $D(81))[0] === '' && $l['10.8.0.1']['done'] === 'undone' && $l['10.8.0.1']['auto'] !== null, json_encode($r) . json_encode($l['10.8.0.1']));
$r = gp_cs_do($id('10.8.0.3'), 'group', 'owner', ''); ok('Undo of the action on a group: the rule is off', $r[0] && !array_filter(gp_rules_state()['rules'], function ($x) { return $x['id'] === 'ap-grp1' && $x['enabled'] && ((int)$x['expires_at'] === 0 || (int)$x['expires_at'] > time()); }), json_encode($r) . json_encode(gp_rules_state()['rules']));
$a = (string)file_get_contents($WORK . '/data/audit.jsonl'); $bad = array();
foreach (array(array('0000000000000000', 'allow'), array($id('5.112.5.1 iPhone'), 'allow'), array($id('10.8.0.1'), 'ap'), array($id('5.112.0.2'), 'al'), array($id('5.112.0.2'), 'ap'), array('', '')) as $x) { if (gp_cs_do($x[0], $x[1], 'owner', '')[0]) { $bad[] = $x; } }
ok('an entry that is gone, has no button or changed since the page was opened: nothing is done', !$bad && $a === (string)file_get_contents($WORK . '/data/audit.jsonl'), json_encode($bad));
$dec = array(); foreach (array('guard', 'panel', 'scripts', 'analyzer') as $d) { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT . '/' . $d, FilesystemIterator::SKIP_DOTS)) as $f) { if (preg_match('/\.(php|py)$/', (string)$f) && preg_match('/captcha-stuck\b|gp_cs_/', (string)file_get_contents((string)$f))) { $dec[] = substr((string)$f, strlen($ROOT) + 1); } } } sort($dec);
ok('it only informs: nothing but the job, the page and the Overview knows the list', $dec === array('panel/captchastuck.php', 'panel/index.php', 'panel/views/captcha.php', 'scripts/captcha-stuck-test.php', 'scripts/logindex.php'), json_encode($dec));

head('Many product pages: the busiest day, who asked, price watchers');
// A log, an index and a panel directory of their own, so that the cases above stay as they are.
$day = array(); foreach (array('logs2', 'data2') as $d) { @mkdir($WORK . '/' . $d, 0777, true); }
$noon = function ($back) use ($now) { return strtotime('-' . $back . ' day 12:00', $now); };
$reads = function ($t, $n, $ip, $ua, $dev, $from = 0) use ($ok) { for ($i = 0; $i < $n; $i++) { $ok($t + $i * 10, $ip, $ua, $dev, '/product/n' . ($from + $i), array('asn' => 197207)); } };
$C = $now - 7200;                                                             // the CAPTCHA, after all of the reading
$case = function ($k, $rs, $n = 3, $ua = IPHONE) use ($ask, $answer, $C, $D) { $ask($C, "5.113.0.$k", $ua, $D("m$k"), $rs, array('asn' => 197207)); $answer($n, $C + 10, "5.113.0.$k", $ua, array('asn' => 197207)); };
$many = array(
	1 => array('63 products, 14 failed, asked by Autopilot\'s reader decision', 'session'), 2 => array('53 products, 7 failed', 'session'), 3 => array('82 products with 74 basket adds, 3 failed', 'basket'), 4 => array('63 products, asked by the allowance', 'session'),
	5 => array('25 products a day on 6 days, a rule', 'session'), 6 => array('300 products on one day, the allowance', ''), 7 => array('a price watcher, 28 products on 3 days, the allowance', ''),
	8 => array('63 products on one day, a rule: as before', ''), 9 => array('63 products, the owner\'s own override', ''), 10 => array('63 products, Autopilot\'s other decision', ''), 11 => array('210 products, the allowance', 'session'), 12 => array('211 products, the allowance', ''),
	13 => array('60 products, a rule', 'session'), 14 => array('61 products, a rule', ''), 15 => array('63 products, the reader decision ended while it tried', 'session'), 16 => array('63 products, a reader decision that ended before', ''), 17 => array('300 products on one day, the reader decision', ''),
	18 => array('a price watcher with a basket', ''), 19 => array('a price watcher known by address and browser', ''), 20 => array('a watcher not seen for 31 days is forgotten', 'session'), 21 => array('two devices, the allowance, and a rule asks last', 'session'), 22 => array('a watcher without a device on the CAPTCHA page', ''));
foreach (array(1 => 63, 2 => 53, 3 => 82, 4 => 63, 6 => 300, 8 => 63, 9 => 63, 10 => 63, 11 => 210, 12 => 211, 13 => 60, 14 => 61, 15 => 63, 16 => 63, 17 => 300, 21 => 63) as $k => $n) { $reads($noon(1), $n, "5.113.0.$k", IPHONE, $D("m$k")); }
for ($b = 1; $b <= 6; $b++) { $reads($noon($b), 25, '5.113.0.5', IPHONE, $D('m5'), $b * 25); }
foreach (array(7, 18, 19, 20, 22) as $k) { for ($b = 1; $b <= 3; $b++) { $reads($noon($b), 28, "5.113.0.$k", IPHONE, $D("m$k")); } }
foreach (array(3 => 74, 18 => 1) as $k => $n) { for ($i = 0; $i < $n; $i++) { $row($noon(1) + 1000 + $i * 60, "5.113.0.$k", IPHONE, 'allow', array('asn' => 197207, 'dev' => $D("m$k"), 'tok' => 'v', 'm' => 'POST', 'aj' => 1, 'q' => 'route=checkout/cart/add', 'p' => '/index.php')); } }
foreach (array(1 => 14, 9 => 3, 10 => 3, 15 => 3, 16 => 3, 17 => 3) as $k => $n) { $case($k, array('OVR_CAPTCHA'), $n); }
foreach (array(2 => 7, 5 => 3, 8 => 3, 13 => 3, 14 => 3) as $k => $n) { $case($k, array('RULE:r1'), $n); }
foreach (array(3, 4, 6, 7, 11, 12, 18, 19, 20) as $k) { $case($k, array('READ_ASK')); }
$ask($C - 5, '5.113.0.21', IPHONE, $D('m21'), array('READ_ASK'), array('asn' => 197207)); $ask($C, '5.113.0.21', IPHONE, $D('m21b'), array('RULE:r1'), array('asn' => 197207)); $answer(3, $C + 10, '5.113.0.21', IPHONE, array('asn' => 197207));
$ask($C, '5.113.0.22', IPHONE, '', array('RULE:r1'), array('asn' => 197207)); $answer(3, $C + 10, '5.113.0.22', IPHONE, array('asn' => 197207));
// 40 products at 02:00 and 40 others at 04:00 in Tehran: one day there, two days in UTC.
$t = (new DateTimeImmutable('@' . ($now - 2 * 86400)))->setTimezone(new DateTimeZone('Asia/Tehran'))->setTime(2, 0)->getTimestamp();
$reads($t, 40, '5.113.1.1', IPHONE, $D('tz')); $reads($t + 7200, 40, '5.113.1.1', IPHONE, $D('tz'), 40); $ask($C, '5.113.1.1', IPHONE, $D('tz'), array('RULE:r1')); $answer(3, $C + 10, '5.113.1.1', IPHONE);
foreach ($day as $d => $l) { usort($l, function ($a, $b) { return $a[0] <=> $b[0]; }); file_put_contents("$WORK/logs2/guard-$d.jsonl", implode("\n", array_column($l, 1)) . "\n"); }
$config(array('log_dir' => $WORK . '/logs2', 'panel_data_dir' => $WORK . '/data2')); putenv('GV_PANEL_DATA=' . $WORK . '/data2'); putenv('GV_LOGINDEX_DB=' . $WORK . '/data2/logindex.sqlite');
$act = function ($k, array $x = array()) use ($base, $D) { return array('key' => 'dev:' . $D("m$k"), 'kind' => 'reader', 'act' => 'captcha', 'who' => $D("m$k")) + $x + $base; };
$states = function () use ($act, $D, $C, $now, $WORK) {
	gp_derived_write('autopilot', array('mode' => 'on', 'at' => $now, 'people' => array('limit' => 60), 'active' => array('a' => $act(1), 'b' => $act(10, array('d' => 4)), 'c' => $act(17)),
		'ended' => array($act(15, array('made' => $C - 100, 'ended' => $C + 20, 'end' => 'undone_owner')), $act(16, array('made' => $C - 9000, 'ended' => $C - 5000, 'end' => 'solved')))) + gp_ap_blank());
	$w = array('same' => 28, 'days' => array(), 'dev' => '', 'ip' => '', 'ua' => '', 'asn' => 0, 'last' => $now - 86400);
	gp_derived_write('allowance', array('limits' => array('product' => 60, 'listing' => 60), 'watch' => array($D('m7') => $w, $D('m18') => $w, $D('m22') => $w, gv_al_browser('5.113.0.19', IPHONE) => $w, $D('m20') => array('last' => $now - 31 * 86400) + $w)) + gp_al_blank());
};
list($rc, $o) = $cron($ROOT, 'backfill'); $n = array_sum(array_map('count', $day)); ok('the index of these days', $rc === 0 && $rows2() === $n, $o);
$states(); @unlink($WORK . '/data2/captcha-stuck.json');
$db = gp_lx_open_reader($WORK . '/data2/logindex.sqlite'); $words = gp_cs_run(array('mode' => 'index', 'db' => $db), $now); $x = gp_cs_counted(); $got = array(); foreach ($x['items'] ?? array() as $it) { $got[$it['ip']] = $it; }
foreach ($many as $k => $m) { $it = $got["5.113.0.$k"] ?? array(); ok($m[0] . ': ' . ($m[1] === '' ? 'no possible customer' : 'possible customer, ' . $m[1]), ($it['possible'] ?? null) === $m[1], json_encode($it)); }
$it = $got['5.113.0.1'] ?? array(); ok('...the iPhone as it is listed: 63 product pages, 14 tries, an override', ($it['products'] ?? 0) === 63 && $it['n'] === 14 && $it['by'] === 'override', json_encode($it));
ok('...the 6 days: all 150 are still shown as its product pages', ($got['5.113.0.5']['products'] ?? 0) === 150);
$yes = count(array_filter($many, function ($m) { return $m[1] !== ''; })); ok('the Overview counts them, the iPhone among them; not the one whose CAPTCHA the owner has already undone', $x['possible'] === $yes + ($got['5.113.1.1']['possible'] !== '' ? 1 : 0) && gp_cs_open($x) === $x['possible'] - 1, $words . ' open ' . gp_cs_open($x));
$tz = date_default_timezone_get(); $by = array(); foreach (array('Asia/Tehran', 'UTC') as $z) { date_default_timezone_set($z); foreach (gp_cs_count($db, $now, array(), 60)['items'] as $it) { if ($it['ip'] === '5.113.1.1') { $by[$z] = $it['possible']; } } } date_default_timezone_set($tz);
ok('a day is a day of the site\'s time zone: 80 products in one night in Tehran, 40 and 40 in UTC', $by === array('Asia/Tehran' => '', 'UTC' => 'session'), json_encode($by));
ok('the numbers come from the settings: 60 + 60 + 50 + 40, a measured or capped free part, fewer packages, too few people', gp_cs_limits(60, array(60, 50, 40)) === array(60, 210) && gp_cs_limits(100, array(60, 50, 40)) === array(100, 250) && gp_cs_limits(30, array(60, 50, 40)) === array(60, 180)
	&& gp_cs_limits(60, array(20)) === array(60, 80) && gp_cs_limits(0, array(60, 50, 40)) === array(60, 210) && gp_cs_limits(30, array()) === array(60, 60) && gv_al_packs(gp_cfg()) === array(60, 50, 40));
$db->close();

echo "\n$COUNT checks, $FAILS failed\n";
exit($FAILS ? 1 : 0);
