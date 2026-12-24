<?php
// Attack benchmark: writes CAPTCHA pictures with their true answers, drawn by the guard's own code. Development only; see README.md.
//
//   php gen.php shapes OUT_DIR N [SECRET]          N shape puzzles: <i>.scene.jpg, <i>.strip.jpg and truth.jsonl
//   php gen.php text OUT_DIR N LEVEL [k=v ...]     N text CAPTCHAs of a level (length=6 charset=alnum overlap=yes ...)
//   php gen.php strongtext OUT_DIR N LEVEL [k=v ...]   the text CAPTCHA of strong mode (level: length and alphabet only)
//   php gen.php outlines FILE                      the shape outlines the source code knows, as JSON (the attacker's library)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require dirname(__DIR__, 2) . '/guard/guard.php';
require_once dirname(__DIR__, 2) . '/guard/shapes.php';
require_once dirname(__DIR__, 2) . '/guard/strong.php';

$mode = $argv[1] ?? '';
if ($mode === 'outlines') {
	$out = array();
	foreach (gv_shapes_kinds() as $k) { $out[$k] = gv_shapes_outline($k); }
	file_put_contents($argv[2], json_encode($out));
	exit(0);
}
$dir = $argv[2] ?? '';
$n = (int)($argv[3] ?? 0);
if (!in_array($mode, array('shapes', 'text', 'strongtext'), true) || $dir === '' || $n < 1) { fwrite(STDERR, "usage: see the head of gen.php\n"); exit(2); }
@mkdir($dir, 0777, true);
$truth = fopen($dir . '/truth.jsonl', 'w');

if ($mode === 'shapes') {
	$secret = $argv[4] ?? bin2hex(random_bytes(16));
	for ($i = 0; $i < $n; $i++) {
		$id = bin2hex(random_bytes(8));
		$layout = gv_shapes_layout($secret, $id, 4);
		list($scene) = gv_shapes_scene_image($secret, $id, $layout);
		list($strip) = gv_shapes_strip_image($secret, $id, $layout, true);
		file_put_contents("$dir/$i.scene.jpg", $scene);
		file_put_contents("$dir/$i.strip.jpg", $strip);
		$shapes = array();
		foreach ($layout['scene'] as $j => $s) {
			list($x, $y) = gv_shapes_center($layout, $j);
			$shapes[] = array('k' => $s['k'], 'x' => round($x, 1), 'y' => round($y, 1), 'r' => round($s['r'], 1), 'hit' => round(gv_shapes_hit_radius($s), 1));
		}
		fwrite($truth, json_encode(array('i' => $i, 'shapes' => $shapes, 'targets' => $layout['targets'])) . "\n");
	}
} else {
	$cap = array('level' => (int)($argv[4] ?? 2));
	foreach (array_slice($argv, 5) as $kv) {
		list($k, $v) = explode('=', $kv, 2);
		$cap[$k] = ctype_digit($v) ? (int)$v : $v;
	}
	$p = gv_captcha_params(array('captcha' => $cap));
	for ($i = 0; $i < $n; $i++) {
		$answer = gv_captcha_answer($p['length'], $p['charset']);
		file_put_contents("$dir/$i.png", $mode === 'strongtext' ? gv_strong_text_image($answer) : gv_captcha_image($answer, $p));
		fwrite($truth, json_encode(array('i' => $i, 'answer' => $answer, 'charset' => $p['charset'])) . "\n");
	}
}
fclose($truth);
fwrite(STDERR, "$n written to $dir\n");
