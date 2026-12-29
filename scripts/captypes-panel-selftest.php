<?php
// Self-test of the panel side of the CAPTCHA types (panel/captypes.php, 2026.12.39), on seven days of sample logs with its own Redis:
// the keys file (write-only, tested before use), the settings, the numbers per type and per rule, "Solved it and carried on like a bot",
// the prepared rule and override, and that solving the OLD type no longer says "a person" once another type is asked for: for the panel,
// for Autopilot and (the same rows, through analyzer/ownerlabels.py) for the bot classifier.
//   php scripts/captypes-panel-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-captypes-' . getmypid();
foreach (array($dir, $dir . '/logs', $dir . '/data', $dir . '/analyzer', $dir . '/geo', $dir . '/lists') as $d) { @mkdir($d); }
$REDIS_PORT = (int)(getenv('GV_TEST_PORT') ?: 63920) + 10;      // scripts/test-all.sh gives every suite its own ports
$SPORT = $REDIS_PORT + 1;
file_put_contents($dir . '/cfg.php', "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = "
	. var_export($dir . '/logs', true) . "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($dir . '/data', true)
	. "; \$c['analyzer']['main_country'] = 'IR'; \$c['redis'] = array('host' => '127.0.0.1', 'port' => " . $REDIS_PORT . ", 'timeout' => 0.5, 'breaker_ttl' => 1); return \$c;\n");
foreach (array('GV_CONFIG' => 'cfg.php', 'GV_OVERLAY' => 'ov.json', 'GV_PANEL_DATA' => 'data', 'GV_LOGINDEX_DB' => 'data/logindex.sqlite', 'GV_RULES' => 'data/rules.json', 'GV_IPLISTS' => 'data/iplists.json',
	'GV_AUDIT' => 'data/audit.jsonl', 'GV_ANALYZER_DIR' => 'analyzer', 'GV_GEO_DIR' => 'geo', 'GV_LISTS_DIR' => 'lists', 'GV_CAPTCHA_KEYS' => 'keys.php', 'GV_STANDIN_DIR' => '') as $k => $v) { putenv($k . '=' . $dir . '/' . $v); }
putenv('GV_LOGINDEX_DRIVER'); putenv('GV_GROUND_TRUTH');
putenv('GV_CAPTCHA_VERIFY_BASE=http://127.0.0.1:' . $SPORT);
foreach (array('config_io', 'auth', 'acl', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage', 'monitor', 'flags', 'logindex', 'logsearch', 'dash', 'health', 'geo', 'rules', 'overrides', 'labels', 'iplists', 'feeds', 'shell',
	'insights', 'cases', 'autopilot', 'captchatry', 'export', 'captypes', 'appcheck', 'captchastuck') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
$LANG = require $ROOT . '/panel/lang.php';
function gp_t($k) { global $LANG; return isset($LANG[$k]) ? $LANG[$k] : $k; }

$PASS = 0; $FAIL = 0;
function t_ok($name, $cond, $detail = '') { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name" . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n"; } }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f) || is_link($f)) { @unlink($f); } elseif (is_dir($f) && basename($f) !== '.' && basename($f) !== '..') { cleanup($f); @rmdir($f); } } }
$PROCS = array();
register_shutdown_function(function () use ($dir, &$PROCS) { foreach ($PROCS as $p) { proc_terminate($p); proc_close($p); } cleanup($dir); @rmdir($dir); });
if (GpLxDb::available() === '') { echo "FAIL  this PHP has neither pdo_sqlite nor sqlite3 (run scripts/setup-dev.sh)\n"; exit(1); }
$bin = trim((string)@shell_exec('command -v redis-server 2>/dev/null'));
if ($bin === '') { echo "FAIL  redis-server not found (run scripts/setup-dev.sh)\n"; exit(1); }
$run = function (array $cmd, array $env = array()) use (&$PROCS, $dir) {
	$PROCS[] = proc_open($cmd, array(array('file', '/dev/null', 'r'), array('file', $dir . '/out.log', 'a'), array('file', $dir . '/out.log', 'a')), $x, $dir, $env + getenv());
};
$run(array($bin, '--port', (string)$REDIS_PORT, '--bind', '127.0.0.1', '--save', '', '--appendonly', 'no', '--dir', $dir));
$run(array(PHP_BINARY, '-S', '127.0.0.1:' . $SPORT, $ROOT . '/scripts/captcha-standin.php'));
for ($i = 0; $i < 60 && !(gp_redis() && @fsockopen('127.0.0.1', $SPORT)); $i++) { gp_redis(true); usleep(100000); }
t_ok('a throwaway redis-server and the stand-in services answer', (bool)gp_redis() && (bool)@fsockopen('127.0.0.1', $SPORT));

// ------------------------------------------------------------------ keys and settings
$SECRET = 'secret-turnstile-0123456789'; $UA = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/143.0.0.0';
t_ok('as shipped: one type in use, nothing to choose, no outside service', gp_ct_choices() === array() && gp_ct_state()['default'] === 'classic' && gv_ct_keys_read() === array());
$r = gp_ct_save(array('on' => array('turnstile'), 'default' => 'classic'), 'owner', '');
t_ok('a service without keys cannot be switched on', $r[0] === false && !gp_ct_state()['multi'], json_encode($r));
$bad = array(gp_ct_keys_save('turnstile', array('site' => 'a b', 'secret' => $SECRET, 'hosts' => 'shop.test'), 'owner', '')[0], gp_ct_keys_save('turnstile', array('site' => 'site-1', 'secret' => '', 'hosts' => 'shop.test'), 'owner', '')[0],
	gp_ct_keys_save('turnstile', array('site' => 'site-1', 'secret' => $SECRET, 'hosts' => 'not a host!'), 'owner', '')[0], gp_ct_keys_save('classic', array('site' => 'site-1', 'secret' => $SECRET, 'hosts' => 'shop.test'), 'owner', '')[0]);
t_ok('keys: a bad site key, a missing secret, a bad host name and a built-in type are refused, and nothing is written', $bad === array(false, false, false, false) && gv_ct_keys_read() === array(), json_encode($bad));
$r = gp_ct_keys_save('turnstile', array('site' => 'site-turnstile-1', 'secret' => $SECRET, 'hosts' => 'https://shop.test/page'), 'owner', '');
$k = gv_ct_keys_read()['turnstile'];
t_ok('keys: saved, not tested, in a file only its owner can read', $r[0] && $k['ok'] === 0 && $k['hosts'] === array('shop.test') && (fileperms($dir . '/keys.php') & 0777) === 0600, json_encode($r) . decoct(fileperms($dir . '/keys.php')));
t_ok('keys saved but not tested: still cannot be switched on', gp_ct_save(array('on' => array('turnstile'), 'default' => 'classic'), 'owner', '')[0] === false && gp_ct_save(array('on' => array('classic'), 'default' => 'turnstile'), 'owner', '')[0] === false);
t_ok('...not even by writing the setting itself: the guard does not use it', gp_config_save(array('captcha.on_turnstile' => true), 'owner', '')['ok'] && !isset(gp_ct_state()['on']['turnstile']) && gp_config_save(array('captcha.on_turnstile' => false), 'owner', '')['ok']);
$try = function ($how, $type = 'turnstile') use ($UA) {
	$nonce = gv_ct_nonce_make(gp_try_secret(gp_cfg()), $type, $UA, '', 0);
	return gp_ct_try_check($type, $nonce, $how . '~' . explode('.', $nonce)[3] . '~' . bin2hex(random_bytes(8)), $UA, 'owner', '');
};
$res = array(); foreach (array('no', 'host', 'other', 'garbage', 'quota', 'keys', '500') as $how) { $x = $try($how); $res[$how] = $x[0]; }
t_ok('the test: a refused answer, another host name, another page, garbage, over quota, wrong keys and an error of the service leave the keys untested', !array_filter($res) && gv_ct_keys_read()['turnstile']['ok'] === 0, json_encode($res));
$r = $try('ok');
t_ok('the test: a right answer marks the keys as tested, and only now can the service be switched on', $r[0] && gv_ct_keys_read()['turnstile']['ok'] > 0 && gp_ct_save(array('on' => array('classic', 'shapes', 'turnstile'), 'default' => 'classic'), 'owner', '')[0] && array_keys(gp_ct_choices()) === array('classic', 'shapes', 'turnstile'), json_encode($r));
// ---- a refused test says what the service replied (2026.12.41)
$ARC = array('site' => 'arc-site-key-77aa', 'secret' => 'secret-arc-99zz88yy', 'hosts' => 'shop.test');
gp_ct_keys_save('arcaptcha', $ARC, 'owner', '');
$files = function () use ($dir) { $o = array(); foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) { if (!preg_match('/calls\.log|used-|out\.log/', (string)$f)) { $o[(string)$f] = md5((string)@file_get_contents((string)$f)); } } ksort($o); return $o; };
$f0 = $files();
$r = $try('nocode', 'arcaptcha');
t_ok('the test: "success": false without a code: the reply is shown, and what to check in plain words', !$r[0] && $r[2] === array('HTTP 200', 'success: false') && preg_match('/mode.*puzzle only.*strictness.*domain.*shop\.test/', $r[3]) === 1, json_encode($r));
$codes = array('missing-input-sitekey', 'missing-input-secret', 'missing-input-response', 'bad-request', 'invalid-input-sitekey', 'invalid-input-secret', 'invalid-input-response', 'timeout-or-duplicate');
$miss = array(); foreach ($codes as $c) { file_put_contents($dir . '/mode', 'code:' . $c); $r = $try('ok', 'arcaptcha'); if ($r[0] || strpos($r[1], $c) === false || $r[2] !== array('HTTP 200', 'success: false', 'error-codes.0: "' . $c . '"') || $r[3] !== '') { $miss[] = $r; } }
@unlink($dir . '/mode');
t_ok('the test: each error code ARCaptcha documents is named, shown in the reply, and needs no guess', $miss === array(), json_encode($miss));
$r = $try('echo', 'arcaptcha'); $all = implode("\n", $r[2]);
t_ok('the reply: without the answer, the site key and the secret key, not even a piece of them or encoded; long values shortened', !$r[0] && !gp_ct_holds($all, array($ARC['site'], $ARC['secret'])) && strpos($all, 'echo~') === false && in_array('note: "(left out)"', $r[2], true) && in_array('why: "(left out)"', $r[2], true)
	&& in_array('site_key: (left out)', $r[2], true) && in_array('data.for: "(left out)"', $r[2], true) && in_array('data.score: 0.2', $r[2], true) && in_array('message: "<b>refused</b>"', $r[2], true) && max(array_map('strlen', $r[2])) < 140, $all);
$L = function ($body, $err = '', $st = 200) { return gp_ct_reply_lines(array($st, $body, 5, $err), array('0123456789')); };
t_ok('the reply: no answer, no JSON, too many fields, odd characters', $L('', 'timeout', 0) === array('No reply (timeout)') && $L('<html>', '', 502) === array('HTTP 502', 'The reply is not JSON (6 bytes)') && count($L(json_encode(range(1, 90)))) === 14
	&& $L("{\"a\":\"x\\n\\u202ey\"}") === array('HTTP 200', 'a: "x y"') && $L(json_encode(array('a' => 'k ' . rawurlencode('0123456789'), 'b' => str_repeat('ب', 1500))))[1] === 'a: "(left out)"', json_encode($L("{\"a\":\"x\\n\\u202ey\"}")));
t_ok('...and nothing of it is written anywhere', $files() === $f0, json_encode(array_diff_assoc($files(), $f0)));
gp_ct_keys_remove('arcaptcha', 'owner', '');
$audit = (string)file_get_contents($dir . '/data/audit.jsonl');
$export = gp_export_secret_values();
t_ok('the secret key is nowhere: not in the audit log, the settings file or the logs; the export and the job log know it as a value to remove', strpos($audit, 'captcha_keys') !== false && strpos($audit, $SECRET) === false && strpos((string)file_get_contents($dir . '/ov.json'), $SECRET) === false
	&& in_array($SECRET, array_map('strval', array_is_list($export) ? $export : array_keys($export)), true) && strpos((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ROOT . '/scripts/secret-values.php')), $SECRET) !== false);
$role = 'admin'; $gp_user = 'owner';
$page = function (array $counted = array()) use ($ROOT) {
	$role = 'admin'; $st = gp_ct_state(); $trouble = gp_ct_trouble($st); $rules = gp_rules_state()['rules']; $unusable = gp_ct_unusable($rules, $st); $counted = $counted ?: null; $open = '';
	ob_start(); require $ROOT . '/panel/views/captcha.php'; return ob_get_clean();
};
$_SESSION = array('csrf' => 'x');
$html = $page();
t_ok('the page never holds the secret, only that one is stored', strpos($html, $SECRET) === false && strpos($html, 'site-turnstile-1') !== false && strpos($html, gp_t('ct_h_secret_set')) !== false);
$r = gp_ct_keys_save('turnstile', array('site' => 'site-turnstile-1', 'secret' => '', 'hosts' => 'shop.test'), 'owner', '');
t_ok('an empty secret field keeps the stored one, and the same keys stay tested', $r[0] && gv_ct_keys_read()['turnstile']['secret'] === $SECRET && gv_ct_keys_read()['turnstile']['ok'] > 0);

// ------------------------------------------------------------------ the shop: 40 customers, a scraper that learned the shapes, others
$NOW = intdiv(time(), 3600) * 3600; $BEGIN = strtotime('-6 day', strtotime(date('Y-m-d', $NOW)));
$CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
$ODD = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/99.0.4844.51 Safari/537.36';
$GRP = 'Mozilla/5.0 (Windows NT 6.1) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/88.0.4324.96 Safari/537.36';
$LOG = array(); $SEQ = 0;
$row = function ($ts, array $w, $p, array $f = array()) use (&$LOG, &$SEQ) {
	$LOG[(string)date('Ymd', (int)$ts)][] = $f + array('v' => 5, 'rid' => sprintf('%012x', 0xd00000000 + ++$SEQ), 'ts' => $ts, 'ip' => $w['ip'], 'ua' => $w['ua'], 'uah' => substr(md5($w['ua']), 0, 12), 'm' => 'GET', 'p' => $p, 'q' => '', 'aj' => 0, 'nav' => 1,
		'gate' => 0, 'tok' => 'v', 'dev' => $w['dev'], 'sf' => '', 'al' => 0, 'hc' => 9, 'sc' => 5, 'esc' => 5, 'rs' => array(), 'bot' => '', 'ref' => '', 'botv' => '', 'hold' => 0, 'ovr' => '', 'act' => 'allow', 'sh' => 0, 'ms' => 1.0, 'cc' => $w['cc'] ?? 'IR', 'asn' => $w['asn'], 'tl' => 'p');
};
$who = function ($ip, $ua, $asn, $cc = 'IR') { return array('ip' => $ip, 'ua' => $ua, 'asn' => $asn, 'cc' => $cc, 'dev' => substr(md5($ip . $ua), 0, 16)); };
$cap = function ($ts, array $w, $type, $rule, $cap, array $f = array()) use ($row) { $row($ts, $w, '/product/item-1', $f + array('act' => $cap === 'ok' ? 'token_issued' : 'challenge', 'cap' => $cap, 'cty' => $type, 'rs' => $rule === '' ? array() : array($rule))); };
$read = function (array $w, $from, $n, $gap, $base, $tt) use ($row) { for ($i = 0; $i < $n; $i++) { $row($from + $i * $gap, $w, '/product/item-' . ($base + $i), array('tl' => 'c', 'tt' => $tt)); } };
for ($i = 0; $i < 60; $i++) {                               // each paid once and read 10 to 24 pages on a day
	$w = $who('5.62.1.' . ($i + 1), $CHROME, 58224); $t = $BEGIN + ($i % 5) * 86400 + 30000 + $i * 60;
	for ($j = 0; $j < 10 + $i % 15; $j++) { $row($t + $j * 40, $w, '/product/item-' . ($i * 7 + $j * 3)); }
	$LOG[date('Ymd', $t)][] = array('v' => 5, 'ts' => $t + 900, 'o' => 1, 'of' => 'o' . $i, 'who' => 'browser', 'ip' => $w['ip'], 'ua' => $w['ua'], 'uah' => substr(md5($w['ua']), 0, 12), 'dev' => $w['dev'], 'paid' => 1);
}
$D = $NOW - 20 * 3600; $D = strtotime(date('Y-m-d', $D)) + 600;                                  // early on one day
$bot = $who('185.10.10.10', $ODD, 24940, 'DE'); $cap($D, $bot, 'shapes', 'RULE:r-list', 'show'); $cap($D + 6, $bot, 'shapes', '', 'ok', array('ct' => 6)); $read($bot, $D + 10, 400, 15, 10000, 's');
$once = $who('31.7.1.1', $CHROME, 58224); $cap($D, $once, 'shapes', 'RULE:r-list', 'show'); $cap($D + 30, $once, 'shapes', '', 'wrong'); $cap($D + 50, $once, 'shapes', '', 'ok', array('ct' => 14)); $read($once, $D + 60, 12, 60, 50, 's');
$grp = array(); for ($i = 0; $i < 4; $i++) { $g = $grp[] = $who('91.200.' . $i . '.7', $GRP, 201400, 'NL'); $cap($D, $g, 'shapes', 'OVR_CAPTCHA', 'show'); $cap($D + 5, $g, 'shapes', '', 'ok', array('ct' => 5)); $read($g, $D + 9, 220, 25, 20000 + $i * 1000, 's'); }
$fb = $who('31.7.1.2', $CHROME, 58224); $cap($D, $fb, 'turnstile', 'RULE:r-buy', 'show'); $cap($D + 9, $fb, 'turnstile', '', 'fb', array('cfb' => 'bs')); $cap($D + 10, $fb, 'turnstile', 'RULE:r-buy', 'show', array('cfb' => 'bs')); $cap($D + 40, $fb, 'turnstile', '', 'ok', array('cfb' => 'bs', 'ct' => 20));
foreach ($LOG as $day => $rows) { usort($rows, function ($a, $b) { return $a['ts'] <=> $b['ts']; }); file_put_contents($dir . '/logs/guard-' . $day . '.jsonl', implode("\n", array_map('json_encode', $rows)) . "\n"); }
$rule = function ($id, $name, array $o) { return gv_rule_validate($o + array('id' => $id, 'name' => $name, 'enabled' => true, 'mode' => 'enforce', 'action' => 'captcha', 'priority' => 50), true)[1]; };
gp_rules_update(function () use ($rule) { return array($rule('r-list', 'Lists', array('path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/product')), 'captcha_type' => 'shapes')),
	$rule('r-buy', 'Checkout', array('path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/checkout')), 'captcha_type' => 'turnstile', 'captcha_else' => 'later'))); }, 'rule_create', 'owner', '');
t_ok('two rules with two types are saved', array_column(gp_rules_state()['rules'], 'captcha_type') === array('shapes', 'turnstile'));
gp_lx_request_set('backfill', 'test', 10);
for ($i = 0; $i < 20 && (gp_lx_status()['backfill']['state'] ?? '') !== 'done'; $i++) { gp_lx_run(array('budget' => 0)); }
gp_lx_run(array('budget' => 0));
$lx = gp_lx_state(true); gp_derive($lx, $NOW);
@unlink($dir . '/data/captcha-types.json');
gp_ct_run($lx, $NOW);
$c = gp_ct_counted();
$ty = $c['stats']['types'] ?? array(); $ru = $c['stats']['rules'] ?? array();
t_ok('numbers per type: shown, solved, failed, the built-in puzzle instead, median time', ($ty['shapes']['shown'] ?? 0) === 6 && $ty['shapes']['solved'] === 6 && $ty['shapes']['failed'] === 1 && $ty['shapes']['fb'] === 0 && (float)$ty['shapes']['sec'] === 5.0
	&& $ty['turnstile']['shown'] === 1 && $ty['turnstile']['solved'] === 0 && $ty['turnstile']['fb'] === 1 && $ty['turnstile']['fb_ok'] === 1, json_encode($ty));
t_ok('the same for each rule: a solve belongs to the rule that showed it, a temporary override has its own line', $ru['r-list']['shapes']['shown'] === 2 && $ru['r-list']['shapes']['solved'] === 2 && $ru['r-list']['shapes']['failed'] === 1 && $ru['override']['shapes']['solved'] === 4 && $ru['r-buy']['turnstile']['fb_ok'] === 1, json_encode($ru));
$it = array(); foreach ($c['items'] ?? array() as $x) { $it[$x['kind']][] = $x; }
t_ok('"Solved it and carried on like a bot": the scraper and the group of four, and no customer', count($c['items'] ?? array()) === 2 && ($it['reader'][0]['who'] ?? '') === $bot['dev'] && $it['reader'][0]['types'] === array('shapes') && $it['reader'][0]['why']['pages'] >= 300
	&& ($it['group'][0]['g']['ua'] ?? '') === $GRP && $it['group'][0]['why']['devs'] === 4, json_encode($c));
$html = $page($c);
t_ok('the page: both with the type they solved, a link to their requests and the button; nothing is done by itself', substr_count($html, 'data-ct-item=') === 2 && substr_count($html, 'data-ct-give') === 2 && strpos($html, 'r=logs&amp;dev=' . $bot['dev']) !== false && count(gp_rules_state()['rules']) === 2
	&& gp_override_peek('captcha', $bot['dev'])[0] === '', substr(strip_tags($html), 0, 0));
$u1 = gp_ct_give_url($it['reader'][0], gp_ct_state()); $u2 = gp_ct_give_url($it['group'][0], gp_ct_state());
t_ok('the button prepares a type it has not solved: an override for a device, a rule for a group', strpos($u1, 'r=overrides') !== false && strpos($u1, $bot['dev']) !== false && strpos($u1, 'turnstile') !== false && strpos($u2, 'r=rules&new=1&ctg=') !== false && strpos($u2, 'ctype=turnstile') !== false, $u1 . ' ' . $u2);
$draft = gp_ct_rule_draft($it['group'][0]['key'], 'turnstile', gp_rules_state()['rules']);
$val = $draft ? gv_rule_validate(array('id' => 'r-draft') + $draft, true) : array(false);
t_ok('the prepared rule is valid, names this browser on this network only, and comes before the rules that would answer first', $val[0] && $val[1]['captcha_type'] === 'turnstile' && $val[1]['asn'] !== null && $val[1]['priority'] < 50
	&& gv_rule_matches($val[1], array('ua' => $GRP, 'path' => '/product/1', 'asn' => 201400, 'cc' => 'NL')) && !gv_rule_matches($val[1], array('ua' => $CHROME, 'path' => '/product/1', 'asn' => 201400, 'cc' => 'NL')) && !gv_rule_matches($val[1], array('ua' => $GRP, 'path' => '/product/1', 'asn' => 58224, 'cc' => 'IR')), json_encode($val));

// ------------------------------------------------------------------ what takes the place of an outside service that does not load
t_ok('the types a client solved: from the index; a puzzle solved in place of a service counts as that puzzle', gp_ct_solved_types($bot['dev'], $NOW) === array('shapes') && gp_ct_solved_types($bot['ip'], $NOW) === array('shapes') && gp_ct_solved_types($fb['dev'], $NOW) === array('shapes') && gp_ct_solved_types('0011223344556677', $NOW) === array());
t_ok('...the type given instead: one it has not solved, for an unknown client not the one this site usually shows; both solved: later', gp_ct_else(array('shapes')) === 'text' && gp_ct_else(array('text')) === 'shapes' && gp_ct_else(array()) === 'text' && gp_ct_else(array('turnstile')) === 'text' && gp_ct_else(array('text', 'shapes')) === 'later');
t_ok('the prepared rule says it too', ($val[1]['captcha_else'] ?? '') === 'text' && !isset(gp_ct_rule_draft($it['group'][0]['key'], 'classic', gp_rules_state()['rules'])['captcha_else']));
t_ok('a form that asks for an outside service for one client gets it as well; a built-in type has none', gp_override_kind_post('captcha', 'turnstile', $bot['dev']) === 'captcha:turnstile:text' && gp_override_kind_post('captcha', 'classic', $bot['dev']) === 'captcha:classic' && gp_override_kind_post('captcha', '', $bot['dev']) === 'captcha' && gp_override_kind_post('captcha', 'nope', '') === '');
$back = array(); foreach (array('captcha:turnstile' => 'c:u', 'captcha:turnstile:text' => 'c:u:t', 'captcha:turnstile:shapes' => 'c:u:s', 'captcha:turnstile:later' => 'c:u:l', 'captcha:shapes' => 'c:s', 'captcha' => 'c') as $k => $v) { $back[] = gp_override_kind_ok($k) && gp_override_key($k, 'x')[1] === $v && gp_override_kind_of($v) === $k; }
t_ok('stored as one short value and read back the same', !in_array(false, $back, true) && !gp_override_kind_ok('captcha:turnstile:puzzle') && !gp_override_kind_ok('captcha:shapes:text') && !gp_override_kind_ok('captcha:turnstile:text:x') && !gp_override_kind_ok('captcha:turnstile:'), json_encode($back));
require_once __DIR__ . '/../panel/quickmenu.php';
$q = gp_quick_do(array('do' => 'custom', 'identity' => $bot['dev'], 'kind' => 'captcha', 'ctype' => 'turnstile', 'n' => '2', 'unit' => 'day'), 'owner', '');
t_ok('the menu says what happens when the service does not load, writes it, and Undo takes it back', strpos($q['msgs'][0][1], 'If it does not load, Strong text takes its place.') !== false && gv_r_get(gp_redis(), gv_key('chal:' . $bot['dev'])) === 'c:u:t'
	&& gp_override_retime('captcha:turnstile:text', $bot['dev'], 3600) && gp_override_restore($bot['dev'], 'captcha:turnstile:text', '', 0, 'owner', '') && gp_override_peek('captcha', $bot['dev'])[0] === '', json_encode($q));
t_ok('...and so does the note under the form', strpos(gp_ct_else_note($bot['dev']), 'Strong text takes its place') !== false);
$re = array(); foreach (array('puzzle' => null, 'shapes' => 'shapes', 'text' => 'text', 'later' => 'later', 'classic' => null) as $k => $want) { $re[] = (gp_rule_from_post(array('name' => 'x', 'action' => 'captcha', 'mode' => 'enforce', 'captcha_type' => 'turnstile', 'captcha_else' => $k))['captcha_else'] ?? null) === $want; }
t_ok('the rule form takes the two puzzles by name and "later"', !in_array(false, $re, true), json_encode($re));

// ------------------------------------------------------------------ the old type is no longer a sign of a person
$RL = function () { return gp_rules_state()['rules']; };
$ask = function (array $w) use ($RL, $NOW) { return gp_ct_asked($RL(), $w['dev'], $w['ip'], $w['ua'], $w['asn'], $w['cc'], $NOW); };
$ids = array_map('intval', array_column($lx['db']->all('SELECT ip_id FROM ips'), 'ip_id'));
$key = function (array $w) use ($lx) { return $lx['db']->val('SELECT ip_id FROM ips WHERE ip = ?', array($w['ip'])) . ':' . $lx['db']->val('SELECT ua_id FROM ua WHERE ua = ?', array($w['ua'])); };
$solv = gp_captcha_solvers($lx['db'], $ids, 0);
t_ok('before: nobody is asked for a type of its own (the two rules are about pages), and a solve is a sign of a person', $ask($bot) === '' && $ask($grp[0]) === '' && isset($solv[$key($bot)], $solv[$key($grp[0])], $solv[$key($once)]));
gp_rules_update(function ($r) use ($val) { $r[] = $val[1]; return $r; }, 'rule_create', 'owner', '');
t_ok('the override of one type is written as c:u', gp_override_set('captcha:turnstile', $bot['dev'], 86400) && gv_r_get(gp_redis(), gv_key('chal:' . $bot['dev'])) === 'c:u');
$solv = gp_captcha_solvers($lx['db'], $ids, 0);
t_ok('after: the device and the group are asked for Turnstile, and their old solves no longer say "a person"; the customer\'s still does', $ask($bot) === 'turnstile' && $ask($grp[2]) === 'turnstile' && $ask($once) === '' && !isset($solv[$key($bot)]) && !isset($solv[$key($grp[0])]) && isset($solv[$key($once)]), json_encode(array($ask($bot), array_keys($solv))));
t_ok('...a solve of the new type does, and the puzzle in its place that our own server gave; the one a browser asked for does not', gp_ct_solved_tt('turnstile', 's,u') && gp_ct_solved_tt('turnstile', 'ufs') && !gp_ct_solved_tt('turnstile', 's,ubs') && !gp_ct_solved_tt('turnstile', ''));
gp_derive($lx, $NOW + 1801); gp_ct_run($lx, $NOW + 1801); $c2 = gp_ct_counted(); $asked = array_column($c2['items'] ?? array(), 'asked');
t_ok('the list shows what each is asked for now', $asked === array('turnstile', 'turnstile') && substr_count($page($c2), 'data-ct-given') === 2, json_encode($asked));
// Autopilot, with the group's members one by one: heavy readers that hold a pass of the old type.
$items = function () use ($lx, $NOW, $dir) { @unlink($dir . '/data/autopilot.json'); foreach ((array)glob($dir . '/data/*autopilot*') as $f) { @unlink($f); } for ($i = 0; $i < 9; $i++) { gp_ap_run($lx, $NOW + $i * 60); } return array_column(gp_ap_preview()['items'], 'who'); };
$with = $items(); $wl = array_merge(...array_column(array_values(gp_ap_preview()['days']), 'left'));
gp_rules_update(function ($r) { return array_values(array_filter($r, function ($x) { return $x['id'] !== 'r-draft'; })); }, 'rule_delete', 'owner', '');
$items(); $wi = gp_ap_preview()['items'];
t_ok('Autopilot: a group that a rule of the owner already asks for another type is left to that rule, and gets no CAPTCHA of any type that would take its place', !array_filter($with), json_encode(array($with, $wl)));
t_ok('...and the list says so', in_array('asked', array_column($wl, 'why'), true), json_encode($wl));
t_ok('...without that rule Autopilot would give it the type the button gives, with what takes its place (2026.12.40)', count($wi) === 1 && $wi[0]['d'] === 4 && $wi[0]['g']['ua'] === $GRP && $wi[0]['ctype'] === 'turnstile' && $wi[0]['celse'] === 'text', json_encode($wi));
gp_ap_set_mode('on', 'owner', ''); for ($i = 0; $i < 3; $i++) { gp_ap_run($lx, $NOW + 600 + 60 * $i); }
t_ok('Autopilot on: the owner\'s own override of one type stays as it is, and the customer that solved once is never in its list', gv_r_get(gp_redis(), gv_key('chal:' . $bot['dev'])) === 'c:u' && !isset(gp_ap_state()['active']['dev:' . $bot['dev']]) && !in_array($once['dev'], $with, true), json_encode(gp_ap_state()['active']));
gp_ap_set_mode('off', 'owner', '');

// ------------------------------------------------------------------ switched off again; rules that name it
t_ok('a type is switched off while a rule names it', gp_ct_save(array('on' => array('classic', 'shapes'), 'default' => 'classic'), 'owner', '')[0] && array_column(gp_ct_unusable($RL(), gp_ct_state()), 'id') === array('r-buy'), json_encode(array(gp_ct_state()['on'], gp_ct_unusable($RL(), gp_ct_state()))));
t_ok('...the panel says so, on the page and as an alert, and the override falls back to any type', strpos($page(), 'data-ct-unusable="1"') !== false && $ask($bot) === '');
t_ok('keys changed: they have to pass the test again', gp_ct_keys_save('turnstile', array('site' => 'site-turnstile-2', 'secret' => '', 'hosts' => 'shop.test'), 'owner', '')[0] && gv_ct_keys_read()['turnstile']['ok'] === 0 && !gp_ct_save(array('on' => array('turnstile'), 'default' => 'classic'), 'owner', '')[0]);
t_ok('keys removed: gone from the file', gp_ct_keys_remove('turnstile', 'owner', '')[0] && strpos((string)file_get_contents($dir . '/keys.php'), $SECRET) === false);

// ------------------------------------------------------------------ reachability
$rs = array(); foreach (gp_ct_ext() as $t) { $rs[$t] = gp_ct_reach_server($t)['ok']; }
t_ok('reachability from the server: every service answers its verification address', $rs === array('arcaptcha' => true, 'turnstile' => true, 'recaptcha' => true), json_encode($rs));
file_put_contents($dir . '/mode', 'garbage');
t_ok('...a page that is not its answer does not count as reached', gp_ct_reach_server('turnstile')['ok'] === false);
unlink($dir . '/mode');
t_ok('reachability from a browser: only known names and sane numbers are kept', gp_ct_reach_add('browser', array('turnstile0' => array(true, 120), 'evil' => array(true, 1), 'recaptcha0' => array(false, 9e9)), '5.62.1.1') && gp_ct_reach_list()[0]['r'] === array('turnstile0' => array(true, 120), 'recaptcha0' => array(false, 60000)), json_encode(gp_ct_reach_list()));
$fr = gp_ct_reach_frame('turnstile0');
t_ok('the frame of one script allows that service only', $fr !== null && strpos($fr[0], 'challenges.cloudflare.com') !== false && strpos($fr[0], 'google') === false && strpos($fr[0], 'arcaptcha') === false && gp_ct_reach_frame('nope') === null, $fr[0]);
echo "\nPASS $PASS  FAIL $FAIL\n";
exit($FAIL ? 1 : 0);
