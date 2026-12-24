<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }

// The shape puzzle of strong mode (captcha.mode = strong, captcha.type = shapes): one picture with 8 to 10 shapes and a strip with
// 4 or 5 of them; the visitor taps those shapes in the picture, in the order of the strip. GD only, no font, no extension.
//
// Everything about one puzzle (which shapes, where, turned how, the textures, the noise) comes from a byte stream keyed by the
// site secret and the nonce id (gv_shapes_rng). So the answer is never stored and never sent: the server draws the layout again
// from the same two values to check the taps. The page carries the two pictures and nothing else about them: no coordinate, no
// name, no alt text, no order hint; every strip is the same size.
//
// What this stops and what it does not (docs/06-KNOWN-LIMITS.md, the measured numbers are there): ready-made OCR cannot answer
// it, and matching the known outlines against the picture mostly fails on the clutter, the overlap and the distortion. A model
// trained on pictures drawn by this very code can solve it. It raises the price of a pass; it does not make one impossible.

define('GV_SHAPES_W', 336);
define('GV_SHAPES_H', 312);
define('GV_SHAPES_STRIP_H', 84);
define('GV_SHAPES_SS', 2);                       // drawn at twice the size and scaled down: smooth edges

// --------------------------------------------------------------------------
// The keyed random stream
// --------------------------------------------------------------------------

// HMAC-SHA-256 in counter mode. next(a, b): an integer in [a, b]; unit(): a float in [0, 1).
final class GvShapesRng {
	private $secret;
	private $label;
	private $block = 0;
	private $pool = array();
	private $pos = 0;
	public function __construct($secret, $label) {
		$this->secret = (string)$secret;
		$this->label = (string)$label;
	}
	private function word() {
		if ($this->pos >= count($this->pool)) {
			$h = hash_hmac('sha256', $this->label . '|' . $this->block++, $this->secret, true);
			$this->pool = array_values(unpack('n16', $h));
			$this->pos = 0;
		}
		return $this->pool[$this->pos++];
	}
	public function unit() { return ($this->word() * 65536 + $this->word()) / 4294967296.0; }
	public function next($a, $b) { return $a + (int)floor($this->unit() * ($b - $a + 1)); }
	public function between($a, $b) { return $a + $this->unit() * ($b - $a); }
	public function shuffle(array $list) {
		for ($i = count($list) - 1; $i > 0; $i--) {
			$j = $this->next(0, $i);
			$t = $list[$i]; $list[$i] = $list[$j]; $list[$j] = $t;
		}
		return $list;
	}
}

function gv_shapes_rng($secret, $id, $tag) { return new GvShapesRng($secret, 'shapes|' . $tag . '|' . $id); }

// --------------------------------------------------------------------------
// The outlines. Each kind is a list of rings (the first is the outer edge, the others are holes) in a box of about
// -1..1, y downwards. No two kinds are turns of each other.
// --------------------------------------------------------------------------

function gv_shapes_kinds() {
	return array('circle', 'ring', 'half', 'quarter', 'pacman', 'crescent', 'ellipse', 'triangle', 'rtriangle', 'square', 'rect',
		'rhombus', 'trapezoid', 'parallelogram', 'kite', 'pentagon', 'star4', 'star5', 'star6', 'burst', 'plus', 'tee',
		'ell', 'uee', 'arrow', 'chevron', 'heart', 'drop', 'bolt', 'house', 'bowtie', 'frame', 'triring');
}

// Pairs a person can tell apart at a glance but a program confuses: a target often has its partner in the picture.
function gv_shapes_lookalikes() {
	return array(array('circle', 'ring'), array('square', 'frame'), array('triangle', 'triring'), array('pentagon', 'house'),
		array('star5', 'star6'), array('star6', 'burst'), array('pacman', 'circle'), array('half', 'crescent'),
		array('heart', 'drop'), array('arrow', 'chevron'), array('tee', 'plus'), array('ell', 'uee'), array('rect', 'parallelogram'),
		array('rhombus', 'kite'), array('trapezoid', 'triangle'), array('quarter', 'rtriangle'), array('star4', 'plus'), array('bowtie', 'bolt'));
}

function gv_shapes_arc($cx, $cy, $r, $a0, $a1, $n) {
	$p = array();
	for ($i = 0; $i <= $n; $i++) {
		$a = $a0 + ($a1 - $a0) * $i / $n;
		$p[] = array($cx + $r * cos($a), $cy + $r * sin($a));
	}
	return $p;
}

function gv_shapes_regular($n, $r, $start = -M_PI_2) {
	$p = array();
	for ($i = 0; $i < $n; $i++) { $a = $start + 2 * M_PI * $i / $n; $p[] = array($r * cos($a), $r * sin($a)); }
	return $p;
}

function gv_shapes_star($n, $outer, $inner) {
	$p = array();
	for ($i = 0; $i < 2 * $n; $i++) {
		$a = -M_PI_2 + M_PI * $i / $n;
		$r = ($i % 2) ? $inner : $outer;
		$p[] = array($r * cos($a), $r * sin($a));
	}
	return $p;
}

function gv_shapes_outline($kind) {
	$pi = M_PI;
	switch ($kind) {
		case 'circle':   return array(gv_shapes_regular(40, 0.92));
		case 'ring':     return array(gv_shapes_regular(40, 0.98), gv_shapes_regular(28, 0.52));
		case 'half':     return array(gv_shapes_arc(0, 0.45, 1.02, $pi, 2 * $pi, 28));
		case 'quarter':  return array(array_merge(array(array(-0.7, 0.7)), gv_shapes_arc(-0.7, 0.7, 1.5, -$pi / 2, 0, 20)));
		case 'pacman':   return array(array_merge(array(array(0, 0)), gv_shapes_arc(0, 0, 0.98, 0.75, 2 * $pi - 0.75, 32)));
		case 'crescent': return array(array_merge(gv_shapes_arc(0, 0, 0.98, 0.9, 2 * $pi - 0.9, 30), gv_shapes_arc(0.62, 0, 0.77, 1.5 * $pi - 0.0, 0.5 * $pi, 20)));
		case 'ellipse':
			$p = array();
			foreach (gv_shapes_regular(36, 1.0, 0) as $q) { $p[] = array($q[0] * 1.08, $q[1] * 0.56); }
			return array($p);
		case 'triangle':  return array(gv_shapes_regular(3, 1.12));
		case 'rtriangle': return array(array(array(-0.82, -0.9), array(0.9, 0.82), array(-0.82, 0.82)));
		case 'square':    return array(array(array(-0.76, -0.76), array(0.76, -0.76), array(0.76, 0.76), array(-0.76, 0.76)));
		case 'rect':      return array(array(array(-1.05, -0.5), array(1.05, -0.5), array(1.05, 0.5), array(-1.05, 0.5)));
		case 'rhombus':   return array(array(array(0, -1.12), array(0.58, 0), array(0, 1.12), array(-0.58, 0)));
		case 'trapezoid': return array(array(array(-0.46, -0.64), array(0.46, -0.64), array(1.05, 0.64), array(-1.05, 0.64)));
		case 'parallelogram': return array(array(array(-0.45, -0.6), array(1.12, -0.6), array(0.45, 0.6), array(-1.12, 0.6)));
		case 'kite':      return array(array(array(0, -1.1), array(0.7, -0.42), array(0, 1.1), array(-0.7, -0.42)));
		case 'pentagon':  return array(gv_shapes_regular(5, 0.98));
		case 'star4':     return array(gv_shapes_star(4, 1.2, 0.36));
		case 'star5':     return array(gv_shapes_star(5, 1.15, 0.48));
		case 'star6':     return array(gv_shapes_star(6, 1.1, 0.58));
		case 'burst':     return array(gv_shapes_star(10, 1.05, 0.74));
		case 'plus':
			$a = 0.34;
			return array(array(array(-$a, -1), array($a, -1), array($a, -$a), array(1, -$a), array(1, $a), array($a, $a), array($a, 1), array(-$a, 1), array(-$a, $a), array(-1, $a), array(-1, -$a), array(-$a, -$a)));
		case 'tee':       return array(array(array(-1, -0.85), array(1, -0.85), array(1, -0.25), array(0.32, -0.25), array(0.32, 0.95), array(-0.32, 0.95), array(-0.32, -0.25), array(-1, -0.25)));
		case 'ell':       return array(array(array(-0.75, -1), array(-0.1, -1), array(-0.1, 0.35), array(0.85, 0.35), array(0.85, 1), array(-0.75, 1)));
		case 'uee':       return array(array(array(-0.95, -0.85), array(-0.4, -0.85), array(-0.4, 0.3), array(0.4, 0.3), array(0.4, -0.85), array(0.95, -0.85), array(0.95, 0.88), array(-0.95, 0.88)));
		case 'arrow':     return array(array(array(-1.1, -0.27), array(0.1, -0.27), array(0.1, -0.72), array(1.12, 0), array(0.1, 0.72), array(0.1, 0.27), array(-1.1, 0.27)));
		case 'chevron':   return array(array(array(-0.75, -0.95), array(0.05, -0.95), array(0.9, 0), array(0.05, 0.95), array(-0.75, 0.95), array(0.1, 0)));
		case 'heart':
			$p = array();
			for ($i = 0; $i < 40; $i++) {
				$t = 2 * $pi * $i / 40;
				$x = 16 * pow(sin($t), 3);
				$y = -(13 * cos($t) - 5 * cos(2 * $t) - 2 * cos(3 * $t) - cos(4 * $t));
				$p[] = array($x / 16.0, ($y - 2.5) / 15.5);
			}
			return array($p);
		case 'drop':      return array(array_merge(array(array(0, -1.18)), gv_shapes_arc(0, 0.34, 0.72, -0.34, $pi + 0.34, 30)));
		case 'bolt':      return array(array(array(-0.05, -1.15), array(0.68, -1.15), array(0.18, -0.25), array(0.72, -0.25), array(-0.42, 1.18), array(-0.05, 0.2), array(-0.62, 0.2)));
		case 'house':     return array(array(array(0, -1.05), array(1.0, -0.15), array(0.68, -0.15), array(0.68, 0.9), array(-0.68, 0.9), array(-0.68, -0.15), array(-1.0, -0.15)));
		case 'bowtie':    return array(array(array(-1, -0.72), array(0, -0.2), array(1, -0.72), array(1, 0.72), array(0, 0.2), array(-1, 0.72)));
		case 'frame':     return array(array(array(-0.82, -0.82), array(0.82, -0.82), array(0.82, 0.82), array(-0.82, 0.82)),
			array(array(-0.38, -0.38), array(0.38, -0.38), array(0.38, 0.38), array(-0.38, 0.38)));
		case 'triring':   return array(gv_shapes_regular(3, 1.2), gv_shapes_regular(3, 0.52));
	}
	return array(gv_shapes_regular(40, 0.92));
}

// Cut every edge into pieces no longer than $step (unit space), so the distortion bends straight edges too.
function gv_shapes_subdivide(array $ring, $step) {
	$out = array();
	$n = count($ring);
	for ($i = 0; $i < $n; $i++) {
		$a = $ring[$i];
		$b = $ring[($i + 1) % $n];
		$k = max(1, (int)ceil(hypot($b[0] - $a[0], $b[1] - $a[1]) / $step));
		for ($j = 0; $j < $k; $j++) { $out[] = array($a[0] + ($b[0] - $a[0]) * $j / $k, $a[1] + ($b[1] - $a[1]) * $j / $k); }
	}
	return $out;
}

// The rings of one placed shape, in picture pixels. $s: array(k, x, y, r, rot, sx, sh, w1, p1, w2, p2). $field: the distortion of
// the whole picture array(ax, fx, px, ay, fy, py), or null.
function gv_shapes_points(array $s, $field) {
	$cos = cos($s['rot']);
	$sin = sin($s['rot']);
	$out = array();
	foreach (gv_shapes_outline($s['k']) as $ring) {
		$pts = array();
		foreach (gv_shapes_subdivide($ring, 0.16) as $p) {
			$a = atan2($p[1], $p[0]);
			$w = 1 + $s['w1'] * sin(3 * $a + $s['p1']) + $s['w2'] * sin(5 * $a + $s['p2']);
			$x = $p[0] * $w * $s['sx'] + $p[1] * $w * $s['sh'];
			$y = $p[1] * $w / $s['sx'];
			$X = $s['x'] + $s['r'] * ($x * $cos - $y * $sin);
			$Y = $s['y'] + $s['r'] * ($x * $sin + $y * $cos);
			if ($field !== null) {
				$X2 = $X + $field[0] * sin($Y * $field[1] + $field[2]);
				$Y = $Y + $field[3] * sin($X * $field[4] + $field[5]);
				$X = $X2;
			}
			$pts[] = array($X, $Y);
		}
		$out[] = $pts;
	}
	return $out;
}

// --------------------------------------------------------------------------
// The layout: which shapes, where, and which of them are asked for, in which order. Pure given (secret, id, targets).
// --------------------------------------------------------------------------

function gv_shapes_layout($secret, $id, $targets = 4) {
	$rng = gv_shapes_rng($secret, $id, 'layout');
	$targets = max(4, min(5, (int)$targets));
	$count = $rng->next(8, 10);
	$kinds = $rng->shuffle(gv_shapes_kinds());
	$asked = array_slice($kinds, 0, $targets);
	$scene = $asked;
	// Look-alikes of the asked shapes first, so that the targets cannot be told apart by a rough description.
	foreach ($rng->shuffle(gv_shapes_lookalikes()) as $pair) {
		if (count($scene) >= $count - 2) { break; }
		foreach (array(0, 1) as $i) {
			if (in_array($pair[$i], $asked, true) && !in_array($pair[1 - $i], $scene, true)) { $scene[] = $pair[1 - $i]; break; }
		}
	}
	foreach ($kinds as $k) {
		if (count($scene) >= $count) { break; }
		if (!in_array($k, $scene, true)) { $scene[] = $k; }
	}
	$scene = $rng->shuffle($scene);

	// Positions: random, with a smallest distance between centres that allows partial overlap but never hides a shape.
	$W = GV_SHAPES_W;
	$H = GV_SHAPES_H;
	$pos = array();
	$min = ($count >= 10) ? 66.0 : (($count === 9) ? 70.0 : 74.0);
	for ($try = 0; count($pos) < $count; $try++) {
		if ($try > 400) { $pos = array(); $try = 0; $min -= 3.0; }
		$x = $rng->between(42, $W - 42);
		$y = $rng->between(42, $H - 42);
		foreach ($pos as $p) { if (hypot($p[0] - $x, $p[1] - $y) < $min) { continue 2; } }
		$pos[] = array($x, $y);
	}
	$out = array();
	foreach ($scene as $i => $k) {
		$out[] = array('k' => $k, 'x' => $pos[$i][0], 'y' => $pos[$i][1], 'r' => $rng->between(31, 40), 'rot' => $rng->between(0, 2 * M_PI),
			'sx' => $rng->between(0.9, 1.1), 'sh' => $rng->between(-0.1, 0.1),
			'w1' => $rng->between(0.02, 0.048), 'p1' => $rng->between(0, 2 * M_PI), 'w2' => $rng->between(0.01, 0.03), 'p2' => $rng->between(0, 2 * M_PI));
	}
	$field = array($rng->between(3.0, 5.0), 2 * M_PI / $rng->between(65, 120), $rng->between(0, 2 * M_PI),
		$rng->between(3.0, 5.0), 2 * M_PI / $rng->between(65, 120), $rng->between(0, 2 * M_PI));
	$want = array();
	foreach ($asked as $k) {
		foreach ($out as $i => $s) { if ($s['k'] === $k) { $want[] = $i; break; } }
	}
	return array('scene' => $out, 'targets' => $want, 'field' => $field);
}

// Where the centre of scene shape $i is drawn (the distortion included).
function gv_shapes_center(array $layout, $i) {
	$s = $layout['scene'][$i];
	$f = $layout['field'];
	return array($s['x'] + $f[0] * sin($s['y'] * $f[1] + $f[2]), $s['y'] + $f[3] * sin($s['x'] * $f[4] + $f[5]));
}

// How far from a shape's centre a tap still counts.
function gv_shapes_hit_radius(array $s) { return max(26.0, 0.82 * $s['r']); }

// "x,y;x,y;x,y;x,y" (picture pixels, whole numbers) into a list of points, or false. Pure.
function gv_shapes_parse_taps($raw) {
	$raw = (string)$raw;
	if (strlen($raw) > 80 || !preg_match('/^\d{1,3},\d{1,3}(;\d{1,3},\d{1,3}){3,4}$/', $raw)) { return false; }
	$out = array();
	foreach (explode(';', $raw) as $p) {
		list($x, $y) = explode(',', $p);
		$out[] = array((int)$x, (int)$y);
	}
	return $out;
}

// Whether the taps name the asked shapes, in order. Each tap must be near its shape and nearer to it than to any other. Pure.
function gv_shapes_check(array $layout, $taps) {
	if (!is_array($taps) || count($taps) !== count($layout['targets'])) { return false; }
	$centers = array();
	foreach (array_keys($layout['scene']) as $i) { $centers[$i] = gv_shapes_center($layout, $i); }
	$ok = true;
	foreach ($layout['targets'] as $n => $want) {
		$t = $taps[$n];
		$d = hypot($t[0] - $centers[$want][0], $t[1] - $centers[$want][1]);
		if ($d > gv_shapes_hit_radius($layout['scene'][$want])) { $ok = false; continue; }
		foreach ($centers as $i => $c) {
			if ($i !== $want && hypot($t[0] - $c[0], $t[1] - $c[1]) < $d) { $ok = false; }
		}
	}
	return $ok;
}

// --------------------------------------------------------------------------
// Drawing
// --------------------------------------------------------------------------

function gv_shapes_available() {
	$env = getenv('GV_CAPTCHA_NO_GD');                 // test knob, as for the text CAPTCHA
	if (is_string($env) && $env !== '' && $env !== '0') { return false; }
	return function_exists('imagecreatetruecolor') && function_exists('imagefilledpolygon') && function_exists('imagepng')
		&& function_exists('imagesettile') && function_exists('imagecopyresampled');
}

// A colour of any hue with a lightness in [$lo, $hi] (0-255). Colours are drawn the same way for shapes and background;
// $sat below 1 mutes the patchwork behind everything a little, for the eye.
function gv_shapes_colour($im, GvShapesRng $rng, $lo, $hi, $sat = 1.0) {
	$r = $rng->next(30, 225);
	$g = $rng->next(30, 225);
	$b = $rng->next(30, 225);
	$l = 0.299 * $r + 0.587 * $g + 0.114 * $b;
	$r = $l + ($r - $l) * $sat;
	$g = $l + ($g - $l) * $sat;
	$b = $l + ($b - $l) * $sat;
	$want = $rng->between($lo, $hi);
	$d = $want - $l;
	return imagecolorallocate($im, (int)max(0, min(255, $r + $d)), (int)max(0, min(255, $g + $d)), (int)max(0, min(255, $b + $d)));
}

// A small repeating texture: speckle, stripes, a grid of dots or cross-hatching.
function gv_shapes_tile(GvShapesRng $rng, $lo, $hi) {
	$n = 8 * GV_SHAPES_SS;
	$t = imagecreatetruecolor($n, $n);
	$base = gv_shapes_colour($t, $rng, $lo, $hi);
	imagefilledrectangle($t, 0, 0, $n, $n, $base);
	$ink = gv_shapes_colour($t, $rng, max(0, $lo - 55), max(20, $hi - 55));
	$style = $rng->next(0, 4);
	$w = GV_SHAPES_SS;
	if ($style === 0) {
		for ($i = 0; $i < 14; $i++) { $x = $rng->next(0, $n - $w); $y = $rng->next(0, $n - $w); imagefilledrectangle($t, $x, $y, $x + $w - 1, $y + $w - 1, $ink); }
	} elseif ($style === 1 || $style === 2) {
		$dir = ($style === 1) ? 1 : -1;
		for ($i = 0; $i < $n; $i++) {
			$x = ($dir === 1) ? $i : $n - 1 - $i;
			imagefilledrectangle($t, $x, $i, $x + $w, $i, $ink);
			imagefilledrectangle($t, $x - $n, $i, $x - $n + $w, $i, $ink);
		}
	} elseif ($style === 3) {
		imagefilledellipse($t, (int)($n / 2), (int)($n / 2), (int)($n / 2.4), (int)($n / 2.4), $ink);
	} else {
		imagefilledrectangle($t, 0, 0, $n - 1, $w - 1, $ink);
		imagefilledrectangle($t, 0, 0, $w - 1, $n - 1, $ink);
	}
	return $t;
}

function gv_shapes_flat(array $ring, $scale, $ox = 0.0, $oy = 0.0) {
	$flat = array();
	foreach ($ring as $p) { $flat[] = (int)round(($p[0] + $ox) * $scale); $flat[] = (int)round(($p[1] + $oy) * $scale); }
	return $flat;
}

// GD changed this signature in PHP 8.0 -> 8.1.
function gv_shapes_polygon($im, array $flat, $colour, $fill) {
	if (PHP_VERSION_ID < 80100) {
		if ($fill) { imagefilledpolygon($im, $flat, (int)(count($flat) / 2), $colour); } else { imagepolygon($im, $flat, (int)(count($flat) / 2), $colour); }
		return;
	}
	if ($fill) { imagefilledpolygon($im, $flat, $colour); } else { imagepolygon($im, $flat, $colour); }
}

// The rings as one polygon: the holes are joined to the outer ring by a zero-width cut, so a single fill leaves them open.
function gv_shapes_keyhole(array $rings) {
	$pts = $rings[0];
	for ($i = 1; $i < count($rings); $i++) {
		$start = $pts[0];
		$hole = array_reverse($rings[$i]);
		$pts = array_merge($pts, array($start), $hole, array($hole[0], $start));
	}
	return $pts;
}

// The colour of an outline: very dark or very light. Clutter uses the same two ranges, so neither a colour nor a lightness
// threshold separates the outlines of the shapes from the rest.
function gv_shapes_edge_colour($im, GvShapesRng $rng, $dark) {
	return $dark ? gv_shapes_colour($im, $rng, 15, 80) : gv_shapes_colour($im, $rng, 200, 250);
}

// One stroke along a ring from point $from over $len points (all of it when null), as overlapping discs and lines so that thick
// corners stay closed. $skip: index => true for points left out: the small gaps in an outline, which a person closes without
// noticing and a program that follows outlines does not.
function gv_shapes_stroke($im, array $ring, $scale, $colour, $width, array $skip = array(), $from = 0, $len = null) {
	$n = count($ring);
	if ($len === null) { $len = $n; }
	imagesetthickness($im, $width);
	for ($k = 0; $k < $len; $k++) {
		$i = ($from + $k) % $n;
		if (isset($skip[$i])) { continue; }
		$a = $ring[$i];
		$b = $ring[($i + 1) % $n];
		$x = (int)round($a[0] * $scale);
		$y = (int)round($a[1] * $scale);
		imageline($im, $x, $y, (int)round($b[0] * $scale), (int)round($b[1] * $scale), $colour);
		imagefilledellipse($im, $x, $y, $width, $width, $colour);
	}
	imagesetthickness($im, 1);
}

// $count gaps of about 6 to 9 % of the ring each, away from one another.
function gv_shapes_gaps(array $ring, GvShapesRng $rng, $count) {
	$n = count($ring);
	$skip = array();
	$start = $rng->next(0, $n - 1);
	for ($g = 0; $g < $count; $g++) {
		$len = max(1, (int)round($n * $rng->between(0.045, 0.075)));
		$at = $start + (int)round($g * $n / $count) + $rng->next(0, (int)($n / 8));
		for ($k = 0; $k < $len; $k++) { $skip[($at + $k) % $n] = true; }
	}
	return $skip;
}

// Stray parts of the outlines of real kinds (at most 45 % of one), drawn like the outlines of the shapes: a program that
// matches known outlines finds them everywhere, a person sees that they are not closed.
function gv_shapes_fragments($im, GvShapesRng $rng, $w, $h, $count) {
	$S = GV_SHAPES_SS;
	$kinds = gv_shapes_kinds();
	for ($i = 0; $i < $count; $i++) {
		$s = array('k' => $kinds[$rng->next(0, count($kinds) - 1)], 'x' => $rng->between(10, $w - 10), 'y' => $rng->between(10, $h - 10),
			'r' => $rng->between(26, 40), 'rot' => $rng->between(0, 2 * M_PI), 'sx' => $rng->between(0.9, 1.1), 'sh' => $rng->between(-0.1, 0.1),
			'w1' => $rng->between(0.015, 0.05), 'p1' => $rng->between(0, 6.28), 'w2' => $rng->between(0.01, 0.035), 'p2' => $rng->between(0, 6.28));
		$rings = gv_shapes_points($s, null);
		$ring = $rings[0];
		$n = count($ring);
		gv_shapes_stroke($im, $ring, $S, gv_shapes_edge_colour($im, $rng, $rng->next(0, 1) === 0), $rng->next(2, 4) * $S - 1,
			array(), $rng->next(0, $n - 1), (int)round($n * $rng->between(0.22, 0.45)));
	}
}

// Clutter: pieces of arcs, open corners and short strokes drawn like the outlines of the shapes, so that "find the closed
// outline" is the only way to see a shape, and edge matching meets edges everywhere.
function gv_shapes_clutter($im, GvShapesRng $rng, $w, $h, $count) {
	$S = GV_SHAPES_SS;
	for ($i = 0; $i < $count; $i++) {
		$c = gv_shapes_edge_colour($im, $rng, $rng->next(0, 1) === 0);
		$x = $rng->between(0, $w);
		$y = $rng->between(0, $h);
		$width = $rng->next(1, 2) * $S;
		$kind = $rng->next(0, 2);
		$r = $rng->between(10, 34);
		if ($kind === 0) {
			$a0 = $rng->between(0, 2 * M_PI);
			$line = gv_shapes_arc($x, $y, $r, $a0, $a0 + $rng->between(1.0, 3.4), 10);
		} elseif ($kind === 1) {
			$a0 = $rng->between(0, 2 * M_PI);
			$a1 = $a0 + $rng->between(0.9, 2.4);
			$line = array(array($x + $r * cos($a0), $y + $r * sin($a0)), array($x, $y), array($x + $r * cos($a1), $y + $r * sin($a1)));
		} else {
			$a0 = $rng->between(0, 2 * M_PI);
			$line = array(array($x, $y), array($x + 1.4 * $r * cos($a0), $y + 1.4 * $r * sin($a0)));
		}
		imagesetthickness($im, $width);
		for ($j = 1; $j < count($line); $j++) {
			imageline($im, (int)($line[$j - 1][0] * $S), (int)($line[$j - 1][1] * $S), (int)($line[$j][0] * $S), (int)($line[$j][1] * $S), $c);
		}
		imagesetthickness($im, 1);
	}
}

// Encode a finished picture: JPEG (small for textured pictures), PNG with a palette when this GD has no JPEG.
function gv_shapes_encode($im) {
	ob_start();
	if (function_exists('imagejpeg')) {
		imageinterlace($im, false);
		imagejpeg($im, null, 78);
		$type = 'image/jpeg';
	} else {
		imagetruecolortopalette($im, false, 128);
		imagepng($im, null, 7);
		$type = 'image/png';
	}
	return array((string)ob_get_clean(), $type);
}

// The picture to tap on. Returns array(bytes, mime type), or array('', '') when it cannot be drawn. Never throws.
function gv_shapes_scene_image($secret, $id, array $layout) {
	if (!gv_shapes_available()) { return array('', ''); }
	try {
		$S = GV_SHAPES_SS;
		$W = GV_SHAPES_W;
		$H = GV_SHAPES_H;
		$rng = gv_shapes_rng($secret, $id, 'scene');
		$im = imagecreatetruecolor($W * $S, $H * $S);
		// The background: an uneven patchwork (no single background colour to cut out), then patches in the same colours and textures
		// as the shapes.
		$cell = 56;
		$grid = array();
		for ($gy = 0; ($gy - 3) * $cell < $H; $gy++) {
			for ($gx = 0; ($gx - 3) * $cell < $W; $gx++) {
				$grid[$gy][$gx] = array(($gx - 1) * $cell + $rng->between(-16, 16), ($gy - 1) * $cell + $rng->between(-16, 16));
			}
		}
		for ($gy = 0; isset($grid[$gy + 1]); $gy++) {
			for ($gx = 0; isset($grid[$gy][$gx + 1]); $gx++) {
				$q = array($grid[$gy][$gx], $grid[$gy][$gx + 1], $grid[$gy + 1][$gx + 1], $grid[$gy + 1][$gx]);
				gv_shapes_polygon($im, gv_shapes_flat($q, $S), gv_shapes_colour($im, $rng, 115, 185, 0.55), true);
			}
		}
		for ($i = 0; $i < 26; $i++) {
			$n = $rng->next(3, 6);
			$x = $rng->between(0, $W);
			$y = $rng->between(0, $H);
			$r = $rng->between(18, 62);
			$pts = array();
			for ($j = 0; $j < $n; $j++) {
				$a = 2 * M_PI * ($j + $rng->between(-0.35, 0.35)) / $n;
				$pts[] = array($x + $r * cos($a) * $rng->between(0.5, 1.2), $y + $r * sin($a) * $rng->between(0.5, 1.2));
			}
			if ($i % 3 === 0) {
				$tile = gv_shapes_tile($rng, 60, 230);
				imagesettile($im, $tile);
				gv_shapes_polygon($im, gv_shapes_flat($pts, $S), IMG_COLOR_TILED, true);
				imagedestroy($tile);
			} else {
				gv_shapes_polygon($im, gv_shapes_flat($pts, $S), gv_shapes_colour($im, $rng, 40, 240), true);
			}
		}
		gv_shapes_clutter($im, $rng, $W, $H, 20);
		gv_shapes_fragments($im, $rng, $W, $H, 13);
		// The shapes, in a random front-to-back order. Fill and outline are chosen per shape and independent of its kind; the
		// outline is always far from the fill in lightness, sometimes dark, sometimes light.
		foreach ($rng->shuffle(array_keys($layout['scene'])) as $i) {
			$rings = gv_shapes_points($layout['scene'][$i], $layout['field']);
			$mid = $rng->next(0, 1);
			$lo = $mid ? 165 : 70;
			$tile = gv_shapes_tile($rng, $lo, $lo + 50);
			imagesettile($im, $tile);
			gv_shapes_polygon($im, gv_shapes_flat(gv_shapes_keyhole($rings), $S), IMG_COLOR_TILED, true);
			imagedestroy($tile);
			$edge = gv_shapes_edge_colour($im, $rng, (bool)$mid);
			$width = $rng->next(3, 4) * $S - 1;
			foreach ($rings as $r => $ring) { gv_shapes_stroke($im, $ring, $S, $edge, $width, gv_shapes_gaps($ring, $rng, $r === 0 ? $rng->next(2, 3) : 1)); }
		}
		gv_shapes_fragments($im, $rng, $W, $H, 4);
		gv_shapes_clutter($im, $rng, $W, $H, 6);
		// Grain over everything: one pixel dots.
		for ($i = 0; $i < 1400; $i++) {
			$x = $rng->next(0, $W * $S - 2);
			$y = $rng->next(0, $H * $S - 2);
			imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, ($i % 2) ? 0x282828 : 0xE6E6E6);
		}
		$out = imagecreatetruecolor($W, $H);
		imagecopyresampled($out, $im, 0, 0, 0, 0, $W, $H, $W * $S, $H * $S);
		imagedestroy($im);
		$r = gv_shapes_encode($out);
		imagedestroy($out);
		return $r;
	} catch (\Throwable $e) {
		if (ob_get_level() > 0) { @ob_end_clean(); }
		gv_errlog('shapes_exception', get_class($e) . ': ' . $e->getMessage());
		return array('', '');
	}
}

// The strip with the asked shapes: the same shapes in another style (ink outlines with a flat tint on paper) and turned another
// way. $rtl: the first one is at the right. Returns array(bytes, mime type) like the scene.
function gv_shapes_strip_image($secret, $id, array $layout, $rtl) {
	if (!gv_shapes_available()) { return array('', ''); }
	try {
		$S = GV_SHAPES_SS;
		$W = GV_SHAPES_W;
		$H = GV_SHAPES_STRIP_H;
		$rng = gv_shapes_rng($secret, $id, 'strip');
		$n = count($layout['targets']);
		$cell = $W / $n;
		$im = imagecreatetruecolor($W * $S, $H * $S);
		imagefilledrectangle($im, 0, 0, $W * $S, $H * $S, gv_shapes_colour($im, $rng, 232, 244));
		for ($i = 0; $i < 9; $i++) {
			imagefilledellipse($im, $rng->next(0, $W * $S), $rng->next(0, $H * $S), $rng->next(40, 130), $rng->next(24, 90), gv_shapes_colour($im, $rng, 212, 232));
		}
		foreach ($layout['targets'] as $k => $idx) {
			$src = $layout['scene'][$idx];
			$slot = $rtl ? $n - 1 - $k : $k;
			$s = array('k' => $src['k'], 'x' => $cell * ($slot + 0.5) + $rng->between(-3, 3), 'y' => $H / 2 + $rng->between(-3, 3),
				'r' => min(27.0, $cell * 0.34), 'rot' => $src['rot'] + $rng->between(0.7, 5.5),
				'sx' => $rng->between(0.93, 1.07), 'sh' => $rng->between(-0.07, 0.07),
				'w1' => $rng->between(0.01, 0.035), 'p1' => $rng->between(0, 2 * M_PI), 'w2' => $rng->between(0.0, 0.025), 'p2' => $rng->between(0, 2 * M_PI));
			$rings = gv_shapes_points($s, array(1.6, 2 * M_PI / 40, $rng->between(0, 6.28), 1.6, 2 * M_PI / 40, $rng->between(0, 6.28)));
			$tile = gv_shapes_tile($rng, 140, 185);
			imagesettile($im, $tile);
			gv_shapes_polygon($im, gv_shapes_flat(gv_shapes_keyhole($rings), $S), IMG_COLOR_TILED, true);
			imagedestroy($tile);
			$ink = gv_shapes_colour($im, $rng, 20, 60);
			foreach ($rings as $ring) { gv_shapes_stroke($im, $ring, $S, $ink, 3 * $S); }
		}
		for ($i = 0; $i < 10; $i++) {
			$c = gv_shapes_colour($im, $rng, 90, 190);
			$x = $rng->next(0, $W * $S);
			$y = $rng->next(0, $H * $S);
			imagesetthickness($im, $S);
			imageline($im, $x, $y, $x + $rng->next(-50, 50), $y + $rng->next(-50, 50), $c);
		}
		for ($i = 0; $i < 350; $i++) {
			$x = $rng->next(0, $W * $S - 2);
			$y = $rng->next(0, $H * $S - 2);
			imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, 0x505050);
		}
		$out = imagecreatetruecolor($W, $H);
		imagecopyresampled($out, $im, 0, 0, 0, 0, $W, $H, $W * $S, $H * $S);
		imagedestroy($im);
		$r = gv_shapes_encode($out);
		imagedestroy($out);
		return $r;
	} catch (\Throwable $e) {
		if (ob_get_level() > 0) { @ob_end_clean(); }
		gv_errlog('shapes_exception', get_class($e) . ': ' . $e->getMessage());
		return array('', '');
	}
}
