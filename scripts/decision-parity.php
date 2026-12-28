<?php
// Emit the guard's decision matrix as JSON so the Python mirror can be checked
// against it case by case.
//
//   php scripts/decision-parity.php --emit
//   php scripts/decision-parity.php --emit-share    (gv_served and the challenge share)
//   php scripts/decision-parity.php --emit-score    (gv_score_captcha: captcha.score, on top of gv_served)
//   php scripts/decision-parity.php --emit-strong   (gv_captcha_needed and its served action: captcha.mode = strong)
//
// The decision logic exists in two languages: gv_effective_score/gv_decide in
// PHP, and analyzer/decision.py in Python. That duplication is a maintenance
// hazard, and this harness is the whole reason it is acceptable - the Python
// self-test runs this command and asserts an exact match on every case, so the
// two can never drift silently.
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }

define('GV_BOOT', 1);
require __DIR__ . '/../guard/guard.php';

$gv_emit = false;
$gv_emit_share = false;
$gv_emit_score = false;
$gv_emit_strong = false;
if (isset($argv) && is_array($argv)) {
	foreach ($argv as $gv_a) {
		if ($gv_a === '--emit') { $gv_emit = true; }
		if ($gv_a === '--emit-share') { $gv_emit = true; $gv_emit_share = true; }
		if ($gv_a === '--emit-score') { $gv_emit = true; $gv_emit_score = true; }
		if ($gv_a === '--emit-strong') { $gv_emit = true; $gv_emit_strong = true; }
		if ($gv_a === '--help' || $gv_a === '-h') {
			fwrite(STDERR, "Usage: php scripts/decision-parity.php --emit\n");
			exit(0);
		}
	}
}
if (!$gv_emit) {
	fwrite(STDERR, "Usage: php scripts/decision-parity.php --emit\n");
	exit(2);
}

if ($gv_emit_strong) {
	// Strong CAPTCHA mode: every input of gv_captcha_needed, and what it does to every served action.
	$out = array('needed' => array(), 'served' => array());
	foreach (array(false, true) as $st) { foreach (array(false, true) as $gate) { foreach (array('GET', 'HEAD', 'POST') as $m) {
		foreach (array(false, true) as $nav) { foreach (array('', 'c') as $tl) { foreach (array(false, true) as $why) { foreach (array(false, true) as $cok) {
			$out['needed'][] = array('strong' => $st, 'gate' => $gate, 'method' => $m, 'nav' => $nav, 'tl' => $tl, 'why' => $why, 'cap_ok' => $cok,
				'r' => (bool)gv_captcha_needed($st, $gate, $m, $nav, $tl, $why, $cok));
		} } } }
	} } }
	foreach (array('allow', 'challenge', '403', '429', 'captcha') as $sv) { foreach (array(false, true) as $need) {
		$out['served'][] = array('served' => $sv, 'needed' => $need, 'r' => gv_captcha_needed_served($sv, $need));
	} }
	// Several types (2026.12.39): every set of up to three stamps against every type, with and without fallbacks accepted.
	require_once __DIR__ . '/../guard/captypes.php';
	$sts = array(); foreach (array('s', 'u', 'g') as $c) { foreach (array('', 'fs', 'bt') as $fb) { $sts[] = array('c' => $c, 'fb' => $fb, 't' => 1, 'id' => 'x'); } }
	$sets = array(array()); foreach ($sts as $i => $a) { $sets[] = array($a); foreach ($sts as $j => $b) { if ($j > $i) { $sets[] = array($a, $b); } } }
	foreach ($sets as $s) { foreach (array('', 'shapes', 'turnstile', 'text') as $t) { foreach (array('puzzle', 'shapes', 'text', 'later') as $l) {
		$out['types'][] = array('tt' => gv_ct_log_codes($s), 'code' => $t === '' ? '' : gv_ct_codes()[$t], 'later' => $l, 'r' => gv_ct_satisfied($s, $t, $l));
	} } }
	echo json_encode($out) . "\n";
	exit(0);
}

if ($gv_emit_score) {
	// gv_score_captcha over every input it reads, on its own, and on top of gv_served (enforce switches, holdout, an operator deny,
	// the rate limit) the way the guard and both replays call it: the score around the threshold, every served action, navigation or
	// not, the token level, the image, the holdout, a crawler pass, threshold off / on and both modes.
	$out = array('score' => array(), 'chain' => array());
	foreach (array(0, 39, 40, 41, 90) as $esc) { foreach (array('allow', 'challenge', '403', '429', 'captcha') as $sv) {
		foreach (array(true, false) as $nav) { foreach (array('', 'c') as $tl) { foreach (array(true, false) as $cok) {
			foreach (array(0, 1) as $hold) { foreach (array(false, true) as $crw) { foreach (array(0, 40, 100) as $thr) { foreach (array('log', 'enforce', 'x') as $mode) {
				$out['score'][] = array('esc' => $esc, 'served' => $sv, 'nav' => $nav, 'tl' => $tl, 'cap_ok' => $cok, 'hold' => $hold, 'crawler' => $crw,
					'threshold' => $thr, 'mode' => $mode, 'r' => gv_score_captcha($esc, $sv, $nav, $tl, $cok, $hold, $crw, $thr, $mode));
			} } }
		} } } }
	} }
	foreach (array(false, true) as $eb) { foreach (array(false, true) as $ec) { foreach (array(false, true) as $er) {
		$enf = array('block' => $eb, 'challenge' => $ec, 'ratelimit' => $er);
		foreach (array(array(35, false), array(45, false), array(75, false), array(45, true)) as $eo) {
			foreach (array('v', 'm') as $tk) { foreach (array(0, 1) as $hold) { foreach (array(true, false) as $page) { foreach (array('', 'deny') as $ovr) {
				$sv = gv_served($eo[0], $eo[1], true, $tk, 60, $ovr, $enf, $hold, $page, true);
				$out['chain'][] = array('esc' => $eo[0], 'over' => $eo[1], 'tok' => $tk, 'hard' => 60, 'ovr' => $ovr, 'enforce' => $enf, 'hold' => $hold,
					'page' => $page, 'served' => $sv, 'r' => gv_score_captcha($eo[0], $sv, $page, '', true, $hold, false, 40, 'enforce'));
			} } } }
		}
	} } }
	echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
	exit(0);
}

if ($gv_emit_share) {
	// gv_served over every combination that matters (enforce switches, holdout, page, share), and the challenge share:
	// buckets of fixed and random identities under two keys, and membership at the edges (0, 1, 50, 99, 100).
	$out = array('served' => array(), 'share' => array());
	foreach (array(false, true) as $eb) { foreach (array(false, true) as $ec) { foreach (array(false, true) as $er) {
		$enf = array('block' => $eb, 'challenge' => $ec, 'ratelimit' => $er);
		foreach (array(array(0, false), array(90, false), array(0, true), array(90, true)) as $eo) {
			foreach (array('v', 'm', 'o', 'b') as $tk) { foreach (array(0, 1) as $hold) { foreach (array(true, false) as $page) {
				foreach (array(true, false) as $sin) { foreach (array('', 'deny') as $ovr) {
					$out['served'][] = array('esc' => $eo[0], 'over' => $eo[1], 'gate' => true, 'tok' => $tk, 'hard' => 60, 'ovr' => $ovr,
						'enforce' => $enf, 'hold' => $hold, 'page' => $page, 'share_in' => $sin,
						'served' => gv_served($eo[0], $eo[1], true, $tk, 60, $ovr, $enf, $hold, $page, $sin));
				} }
			} } }
		}
	} } }
	mt_srand(7);
	foreach (array('dev-only-secret', 'another secret with spaces and ünïcode') as $sec) {
		$key = gv_share_key($sec);
		$ids = array(gv_share_ident('', '203.0.113.7', 'abcdef012345'), gv_share_ident('0123456789abcdef01234567', '1.2.3.4', 'x'),
			gv_share_ident('', '2001:db8::1', ''), gv_share_ident('', '', ''));
		for ($i = 0; $i < 300; $i++) { $ids[] = gv_share_ident($i % 2 ? bin2hex(random_bytes(12)) : '', long2ip(mt_rand(16777216, 4278190080)), substr(md5((string)mt_rand()), 0, 12)); }
		foreach ($ids as $id) {
			$row = array('key' => $key, 'ident' => $id, 'bucket' => gv_share_bucket($key, $id), 'in' => array());
			foreach (array(0, 1, 10, 50, 99, 100) as $pc) { $row['in'][(string)$pc] = gv_share_in($key, $id, $pc); }
			$out['share'][] = $row;
		}
	}
	echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
	exit(0);
}

// Build a config carrying only the keys the two mirrored functions read.
function gvp_cfg($reputation, $ml, $clf, $ml_weight = 0.4, $clf_weight = 0.5) {
	return array(
		'signals'    => array('reputation' => $reputation, 'ml' => $ml, 'clf' => $clf),
		'ml_weight'  => $ml_weight,
		'clf_weight' => $clf_weight,
	);
}

$gv_cases = array();

// Add one case: the inputs, plus the two values PHP computes from them.
function gvp_add(&$cases, $sc, $rep, $ml, $clf, array $cfg, $over, $nav, $tok, $ovr, $hard) {
	$esc = gv_effective_score($sc, $rep, $ml, $clf, $cfg);
	$cases[] = array(
		'sc'   => (int)$sc,
		'rep'  => (int)$rep,
		'ml'   => (int)$ml,
		'clf'  => (int)$clf,
		'cfg'  => $cfg,
		'over' => (bool)$over,
		'nav'  => (bool)$nav,
		'tok'  => (string)$tok,
		'ovr'  => (string)$ovr,
		'hard_block_score' => (int)$hard,
		'esc'      => (int)$esc,
		'decision' => gv_decide($esc, $over, $nav, $tok, $hard, $ovr),
	);
}

// 1. Every combination of the three signal toggles, against a request that
//    carries all three verdicts. 8 cases.
foreach (array(false, true) as $s_rep) {
	foreach (array(false, true) as $s_ml) {
		foreach (array(false, true) as $s_clf) {
			gvp_add($gv_cases, 20, 30, 60, 40, gvp_cfg($s_rep, $s_ml, $s_clf),
				false, true, 'v', '', 60);
		}
	}
}

// 2. Verdict-absent sentinels: rep 0, ml -1, clf -1 must contribute nothing
//    even with every toggle on. Level 0 is a real verdict worth zero. 6 cases.
$gv_all = gvp_cfg(true, true, true);
gvp_add($gv_cases, 25, 0, -1, -1, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 25, 0, 0, -1, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 25, 0, -1, 0, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 25, 0, 0, 0, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 25, -20, -1, -1, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 0, -50, -1, -1, $gv_all, false, true, 'v', '', 60);

// 3. Both sides of hard_block_score, including the exact boundary. 6 cases.
foreach (array(58, 59, 60, 61, 0, 200) as $gv_sc) {
	gvp_add($gv_cases, $gv_sc, 0, -1, -1, $gv_all, false, true, 'v', '', 60);
}

// 4. Every decision branch, and rule precedence between them. 8 cases.
gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, false, true, 'v', '', 60);    // allow
gvp_add($gv_cases, 90, 0, -1, -1, $gv_all, false, true, 'v', '', 60);   // 403
gvp_add($gv_cases, 90, 0, -1, -1, $gv_all, false, false, 'v', '', 60);  // nav gate on 403
gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, true, true, 'v', '', 60);     // 429
gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, false, true, 'm', '', 60);    // challenge
gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, false, true, 'b', '', 60);    // bad token
gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, false, false, 'm', '', 60);   // never challenged
gvp_add($gv_cases, 90, 0, -1, -1, $gv_all, true, true, 'm', '', 60);    // 403 beats 429

// 5. Both override values, against every branch they can pre-empt. 8 cases.
foreach (array('allow', 'deny') as $gv_ovr) {
	gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, false, true, 'v', $gv_ovr, 60);
	gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, true, true, 'v', $gv_ovr, 60);
	gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, false, true, 'm', $gv_ovr, 60);
	gvp_add($gv_cases, 90, 0, -1, -1, $gv_all, false, false, 'v', $gv_ovr, 60);
}

// 6. The holdout-relevant boundary: the two actions a holdout suppresses
//    (403 and challenge) and the one it never does (429), at the threshold.
//    Membership itself is not part of these two functions - the decision is
//    computed first and the holdout is applied at the gate. 6 cases.
gvp_add($gv_cases, 60, 0, -1, -1, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 59, 0, -1, -1, $gv_all, false, true, 'm', '', 60);
gvp_add($gv_cases, 0, 0, -1, -1, $gv_all, true, true, 'm', '', 60);
gvp_add($gv_cases, 30, 30, -1, -1, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 30, 0, 75, -1, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 30, 0, -1, 60, $gv_all, false, true, 'v', '', 60);

// 7. Rounding and non-default weights, where a mirror is most likely to drift.
//    PHP rounds half away from zero; Python's round() is banker's rounding, so
//    these cases are the ones that catch a naive port. 8 cases.
gvp_add($gv_cases, 0, 0, 5, -1, gvp_cfg(false, true, false, 0.1), false, true, 'v', '', 60);
gvp_add($gv_cases, 0, 0, 15, -1, gvp_cfg(false, true, false, 0.1), false, true, 'v', '', 60);
gvp_add($gv_cases, 0, 0, 25, -1, gvp_cfg(false, true, false, 0.1), false, true, 'v', '', 60);
gvp_add($gv_cases, 0, 0, -1, 5, gvp_cfg(false, false, true, 0.4, 0.1), false, true, 'v', '', 60);
gvp_add($gv_cases, 0, 0, -1, 15, gvp_cfg(false, false, true, 0.4, 0.1), false, true, 'v', '', 60);
gvp_add($gv_cases, 0, 0, 3, -1, gvp_cfg(false, true, false, 0.5), false, true, 'v', '', 60);
gvp_add($gv_cases, 0, 0, -1, 7, gvp_cfg(false, false, true, 0.4, 0.5), false, true, 'v', '', 60);
gvp_add($gv_cases, 0, 0, 100, 100, gvp_cfg(false, true, true, 0.37, 0.63), false, true, 'v', '', 60);

// 8. Negative reputation rescuing a scored request, and a non-default
//    hard_block_score. 4 cases.
gvp_add($gv_cases, 70, -20, -1, -1, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 70, -50, -1, -1, $gv_all, false, true, 'v', '', 60);
gvp_add($gv_cases, 45, 0, -1, -1, $gv_all, false, true, 'v', '', 40);
gvp_add($gv_cases, 35, 0, -1, -1, $gv_all, false, true, 'v', '', 40);

$gv_flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
$gv_out = json_encode($gv_cases, $gv_flags);
if ($gv_out === false) {
	fwrite(STDERR, "ERROR: could not encode the parity matrix as JSON\n");
	exit(2);
}
echo $gv_out . "\n";
