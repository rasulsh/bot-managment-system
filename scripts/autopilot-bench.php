<?php
// Benchmark of Autopilot's part of the background job (panel/autopilot.php). Not part of scripts/test-all.sh. It reads the synthetic index
// scripts/logindex-bench.php leaves behind and starts its own redis-server:
//   php scripts/logindex-bench.php --rows=2000000 --days=7 --ingest=0 --runs=5 --keep --dir=/some/dir
//   php scripts/autopilot-bench.php /some/dir
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
$dir = rtrim((string)($argv[1] ?? ''), '/');
if ($dir === '' || !is_file($dir . '/data/logindex.sqlite')) { fwrite(STDERR, "usage: php scripts/autopilot-bench.php DIR (a --keep directory of scripts/logindex-bench.php)\n"); exit(2); }
file_put_contents($dir . '/cfg.php', "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = " . var_export($dir . '/logs', true)
	. "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($dir . '/data', true) . "; \$c['redis'] = array('host' => '127.0.0.1', 'port' => 63894, 'timeout' => 0.5, 'breaker_ttl' => 1); return \$c;\n");
@mkdir($dir . '/analyzer');
foreach (array('GV_CONFIG' => 'cfg.php', 'GV_OVERLAY' => 'ov.json', 'GV_PANEL_DATA' => 'data', 'GV_LOGINDEX_DB' => 'data/logindex.sqlite', 'GV_RULES' => 'data/rules.json', 'GV_IPLISTS' => 'data/iplists.json', 'GV_AUDIT' => 'data/audit.jsonl',
	'GV_ANALYZER_DIR' => 'analyzer') as $k => $v) { putenv($k . '=' . $dir . '/' . $v); }
foreach (array('config_io', 'auth', 'acl', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage', 'monitor', 'flags', 'logindex', 'logsearch', 'dash', 'health', 'geo', 'rules', 'overrides', 'labels', 'iplists', 'feeds', 'shell',
	'insights', 'cases', 'autopilot') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
function gp_t($k) { return $k; }
@shell_exec('redis-server --port 63894 --bind 127.0.0.1 --save "" --appendonly no --daemonize yes --pidfile ' . escapeshellarg($dir . '/redis.pid') . ' --dir ' . escapeshellarg($dir) . ' >/dev/null 2>&1');
register_shutdown_function(function () use ($dir) { $p = (int)@file_get_contents($dir . '/redis.pid'); if ($p > 1) { posix_kill($p, 15); } });
for ($i = 0; $i < 50 && !gp_redis(true); $i++) { usleep(100000); }
foreach (array('autopilot', 'autopilot-preview', 'groups') as $f) { @unlink($dir . '/data/' . $f . '.json'); }
$lx = gp_lx_state(true);
if ($lx['mode'] !== 'index') { fwrite(STDERR, 'the index is not usable: ' . $lx['mode'] . "\n"); exit(1); }
$now = intdiv((int)$lx['db']->val('SELECT MAX(id) FROM requests'), GP_LX_ID_MUL * 1000);
echo number_format((int)$lx['db']->val('SELECT count(*) FROM requests')) . ' requests, ' . number_format((int)$lx['db']->val('SELECT count(*) FROM requests WHERE id >= ?', array(gp_ap_id($now - 86400)))) . " in the last 24 h\n";
$time = function ($name, callable $fn) { $t = microtime(true); $r = $fn(); printf("%-46s %7.2f s  %s\n", $name, microtime(true) - $t, is_array($r) ? implode(', ', array_filter(array_merge((array)($r['did'] ?? array()), array($r['error'] ?? '')))) : (string)$r); };
$time('group count (as before this version)', function () use ($lx, $now) { return gp_derive($lx, $now)['error']; });
for ($i = 0; $i < 8; $i++) { $time('Preview, run ' . ($i + 1), function () use ($lx, $now) { return gp_ap_run($lx, $now); }); }
gp_ap_set_mode('on', 'bench', '');
$time('On, deciding (every 10 minutes)', function () use ($lx, $now) { return gp_ap_run($lx, $now); });
$time('On, checking and deciding', function () use ($lx, $now) { return gp_ap_run($lx, $now + 300); });
// The most there can be after days at the daily limit: 300 addresses, the busiest ones.
gp_ap_tx(function (&$s) use ($lx, $now) {
	foreach ($lx['db']->all('SELECT i.ip AS ip FROM requests r JOIN ips i ON i.ip_id = r.ip_id WHERE r.id >= ? GROUP BY r.ip_id ORDER BY COUNT(*) DESC LIMIT 300', array(gp_ap_id($now - 86400))) as $r) {
		$s['active']['ip:' . $r['ip']] = array('key' => 'ip:' . $r['ip'], 'd' => 1, 'kind' => 'stubborn', 'act' => 'captcha', 'who' => $r['ip'], 'g' => null, 'asn' => 0, 'cc' => '', 'made' => $now - 86000, 'until' => $now + 80000, 'why' => array('checks' => 1, 'uas' => 1, 'net' => ''),
			'n' => 1, 'run' => 'x', 'hits' => 0, 'shown' => 0, 'solved' => 0, 'renewed' => 0, 'last' => $now);
	}
});
$time('On, checking 300 actions (every 2 minutes)', function () use ($lx, $now) { return gp_ap_run($lx, $now + 600); });
// The reading allowance (panel/allowance.php, 2026.12.42): with the free part of a real shop, so that everything is looked at.
$time('allowance: what people read (every 6 hours)', function () use ($lx, $now) { $p = gp_al_people($lx['db'], gp_marks_set(array(), $lx['db']), $now, null, null); $p['at'] = $now; $p['product']['limit'] = 51; $p['listing']['limit'] = 21; $p['same']['limit'] = 20;
	gp_al_tx(function (&$s) use ($p) { $s = gp_al_blank(); $s['people'] = $p; }); return ''; });
for ($i = 0; $i < 7; $i++) { $time('allowance, Preview, run ' . ($i + 1), function () use ($lx, $now) { return gp_al_run($lx, $now); }); }
gp_al_set_mode('on', 'bench', '');
$time('allowance, On (every 10 minutes)', function () use ($lx, $now) { return gp_al_run($lx, $now); });
$time('allowance, On, only publishing (every minute)', function () use ($lx, $now) { return gp_al_run($lx, $now + 60); });
printf("peak memory %d MB\n", memory_get_peak_usage(true) / 1048576);
