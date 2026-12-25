<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Job queue producer, and model status reading.
//
// Analyzer actions are dispatched as typed JSON envelopes on a Redis list,
// drained by a Python worker that calls the corresponding function in-process.
// Nothing here builds a command string, and nothing here executes one:
// shell_exec and friends are frequently disabled on shared hosting anyway, and
// passing operator input into a command line inside a security tool is exactly
// the class of bug this project exists to stop.
//
// The allowed type list is closed. The worker checks it again independently,
// so a queue entry written by anything other than this file is still refused.

require_once __DIR__ . '/../guard/guard.php';
require_once __DIR__ . '/data.php';

define('GP_JOB_TTL', 86400);

function gp_job_types() {
	return array('verify', 'nightly', 'train', 'train_clf', 'replay_full',
		'promote_ml', 'promote_clf', 'snapshot', 'geo_compile', 'iplist_compile', 'pip_sync');
}

// Validate a job's parameters. Returns array(ok, params_or_error).
// Every value is typed and bounded; replay overrides are restricted to the same
// whitelist the config overlay uses, so the queue can never carry a key the
// guard would not accept anyway.
function gp_job_params($type, array $params) {
	$out = array();
	if (isset($params['days'])) {
		$days = (int)$params['days'];
		if ($days < 1 || $days > 90) { return array(false, 'bad_days'); }
		$out['days'] = $days;
	}
	if ($type === 'promote_clf' && isset($params['replay_at'])) {
		$at = (string)$params['replay_at'];
		if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2} UTC$/', $at)) { return array(false, 'bad_replay_at'); }
		$out['replay_at'] = $at;
	}
	if ($type === 'replay_full') {
		$set = isset($params['set']) && is_array($params['set']) ? $params['set'] : array();
		$clean = array();
		foreach ($set as $key => $value) {
			$check = gv_overlay_validate($key, $value);
			if (!$check[0]) { return array(false, 'bad_override'); }
			$clean[$key] = $check[1];
		}
		if (count($clean) > 20) { return array(false, 'too_many'); }
		$out['set'] = $clean;
	}
	return array(true, $out);
}

// Enqueue one job. Returns array(ok, id, error).
function gp_job_enqueue($type, array $params, $actor) {
	$type = (string)$type;
	if (!in_array($type, gp_job_types(), true)) {
		return array('ok' => false, 'id' => null, 'error' => 'unknown job type');
	}
	$checked = gp_job_params($type, $params);
	if (!$checked[0]) {
		return array('ok' => false, 'id' => null, 'error' => $checked[1]);
	}
	$conn = gp_redis();
	if (!$conn) {
		return array('ok' => false, 'id' => null, 'error' => gp_t_safe('job_needs_redis'));
	}

	$id = bin2hex(random_bytes(8));
	$envelope = array(
		'id'           => $id,
		'type'         => $type,
		'params'       => $checked[1],
		'requested_by' => (string)$actor,
		'requested_at' => round(microtime(true), 3),
	);
	$json = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	if ($json === false) {
		return array('ok' => false, 'id' => null, 'error' => 'encode_failed');
	}

	$status = json_encode(array_merge($envelope, array('status' => 'queued')),
		JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	gv_r_setex($conn, gp_key('job:' . $id), GP_JOB_TTL, $status);
	gp_job_list_forget();
	$pushed = gv_redis_cmd($conn, array('LPUSH', gp_key('jobs'), $json));
	if ($pushed === false) {
		return array('ok' => false, 'id' => null, 'error' => 'queue_failed');
	}
	// Refresh the whole list's TTL on every enqueue. This is intentional (#14):
	// the list expires 24h after the LAST enqueue, which bounds growth if the
	// worker is permanently down. The worker normally drains it every minute, so
	// in practice the TTL is never reached; removing it risks unbounded growth.
	gv_redis_cmd($conn, array('EXPIRE', gp_key('jobs'), (string)GP_JOB_TTL));

	gp_audit_append(array('event' => 'job', 'actor' => (string)$actor,
		'ip' => gp_client_ip(), 'key' => $type, 'old' => null,
		'new' => array('id' => $id, 'params' => $checked[1])));

	return array('ok' => true, 'id' => $id, 'error' => null);
}

// gp_t() lives in the front controller; jobs.php is also loaded by the
// self-test, where it is not defined.
function gp_t_safe($key) {
	return function_exists('gp_t') ? gp_t($key) : $key;
}

// Recent jobs, newest first, bounded. The job keys are found with SCAN and each page is read with ONE MGET (it was one GET per key), and
// the list is read ONCE per request: the Jobs page, the dashboard alerts, the IP lists and the Update page each asked for it again.
// Anything that changes a job in this request calls gp_job_list_forget().
function gp_job_list($limit = 50) {
	return array_slice(gp_job_list_all(), 0, max(0, (int)$limit));
}

function gp_job_list_forget() {
	gp_job_list_all(true);
}

function gp_job_list_all($reset = false) {
	static $memo = null;
	if ($reset || defined('GP_SELFTEST')) { $memo = null; if ($reset) { return array(); } }     // the self-test changes Redis between calls
	if ($memo !== null) { return $memo; }
	$out = array();
	$conn = gp_redis();
	if (!$conn) { return $memo = $out; }
	$cursor = '0';
	$guard = 0;
	do {
		// The glob job:* requires the trailing colon, so it matches the per-job
		// status keys (job:<id>) but NOT the list key (jobs, no colon).
		$reply = gp_scan($conn, $cursor, gp_key('job:*'));
		if ($reply === null) { break; }
		list($cursor, $keys) = $reply;
		$keys = array_values(array_unique($keys));
		if ($keys) {
			$vals = gv_redis_cmd($conn, array_merge(array('MGET'), $keys));
			foreach ((array)$vals as $raw) {
				if (!is_string($raw)) { continue; }
				$row = json_decode($raw, true);
				if (is_array($row)) { $out[] = $row; }
				if (count($out) >= 200) { break 2; }
			}
		}
		$guard++;
	} while ($cursor !== '0' && $guard < 32);

	usort($out, function ($a, $b) {
		return ($b['requested_at'] ?? 0) <=> ($a['requested_at'] ?? 0);
	});
	return $memo = $out;
}

// --------------------------------------------------------------------------
// Model status
// --------------------------------------------------------------------------

// Read what the analyzer knows about each model from the snapshot, which is
// where the Python side records it. The panel does not open joblib bundles
// itself - that would mean reading a pickle in the web tier.
// Where the supervised classifier stands on its labels (written by every nightly run, copied into the snapshot): array(positives, humans,
// needed, sources => honeypot / refuted_claim / ground_truth) or null before the first nightly run that records it. Whole numbers only.
function gp_clf_labels(?array $snapshot = null) {
	$snapshot = $snapshot === null ? gp_snapshot() : $snapshot;
	$l = isset($snapshot['clf_labels']) && is_array($snapshot['clf_labels']) ? $snapshot['clf_labels'] : null;
	if ($l === null || !isset($l['positives'], $l['needed'])) { return null; }
	$src = isset($l['sources']) && is_array($l['sources']) ? $l['sources'] : array();
	$n = function ($a, $k) { return is_array($a) ? max(0, (int)($a[$k] ?? 0)) : 0; };
	$sid = $l['sources_ids'] ?? null; $hs = $l['human_sources'] ?? null; $hid = $l['human_sources_ids'] ?? null;
	// 2026.12.12: the 'purchased' identities and sessions per purchase route, in the order of the setting the nightly run used (a route
	// nobody reached is 0). Absent in a snapshot written before: no split is shown. A JSON key that reads as a number comes back as an int.
	$routes = array();
	$rid = $l['purchase_routes_ids'] ?? null; $rss = $l['purchase_routes_sessions'] ?? null;
	if (is_array($rid)) {
		foreach ($rid as $route => $ids) {
			if (count($routes) >= 50) { break; }
			if (!is_scalar($ids)) { continue; }
			$route = (string)$route;
			if ($route === '' || strlen($route) > 200 || !preg_match('//u', $route)) { continue; }
			$routes[] = array('route' => $route, 'ids' => max(0, (int)$ids), 'sessions' => is_array($rss) ? max(0, (int)($rss[$route] ?? 0)) : 0);
		}
	}
	// 2026.12.31: the classifier trains only on sessions of at least clf_min_requests requests, so the bar counts those.
	$sc = isset($snapshot['clf_scope']) && is_array($snapshot['clf_scope']) ? $snapshot['clf_scope'] : array();
	return array('in_scope' => isset($sc['bot_sessions_in']) ? max(0, (int)$sc['bot_sessions_in']) : null,
		'positives' => max(0, (int)$l['positives']), 'humans' => max(0, (int)($l['humans'] ?? 0)), 'needed' => max(1, (int)$l['needed']),
		'sources' => array('honeypot' => max(0, (int)($src['honeypot'] ?? 0)), 'refuted_claim' => max(0, (int)($src['refuted_claim'] ?? 0)),
			// 'owner_rule' (2026.12.31): matched your own block rules or block lists; 0 in a snapshot written before.
			'owner_rule' => max(0, (int)($src['owner_rule'] ?? 0)), 'ground_truth' => max(0, (int)($src['ground_truth'] ?? 0))),
		// 2026.11.44: identities next to sessions (written by run_nightly from this release; absent before, shown as unknown).
		'has_ids' => isset($l['human_identities']),
		'positive_ids' => max(0, (int)($l['positive_identities'] ?? 0)), 'human_ids' => max(0, (int)($l['human_identities'] ?? 0)),
		'sources_ids' => array('honeypot' => $n($sid, 'honeypot'), 'refuted_claim' => $n($sid, 'refuted_claim'), 'owner_rule' => $n($sid, 'owner_rule'), 'ground_truth' => $n($sid, 'ground_truth')),
		// 'purchased' (2026.12.09): completed a purchase; 0 in a snapshot written before.
		'human_sources' => array('human' => $n($hs, 'human'), 'purchased' => $n($hs, 'purchased'), 'ground_truth' => $n($hs, 'ground_truth')),
		'human_sources_ids' => array('human' => $n($hid, 'human'), 'purchased' => $n($hid, 'purchased'), 'ground_truth' => $n($hid, 'ground_truth')),
		'purchase_routes' => $routes,
		// 2026.12.33: the shop's marks of a verified payment in the training window (null in a snapshot written before: none were used).
		'confirm' => is_array($l['confirm'] ?? null) ? array('connected' => !empty($l['confirm']['connected']),
			'browser' => $n($l['confirm'], 'browser'), 'server' => $n($l['confirm'], 'server'), 'staff' => $n($l['confirm'], 'staff')) : null);
}

// How much of the traffic the bot classifier looks at (2026.12.31): sessions of at least min_requests requests. null before the first
// nightly run that counts it.
function gp_clf_scope(?array $snapshot = null) {
	$snapshot = $snapshot === null ? gp_snapshot() : $snapshot;
	$s = isset($snapshot['clf_scope']) && is_array($snapshot['clf_scope']) ? $snapshot['clf_scope'] : null;
	if ($s === null || empty($s['requests'])) { return null; }
	$out = array();
	foreach (array('min_requests', 'sessions', 'sessions_in', 'requests', 'requests_in', 'identities', 'identities_in') as $k) { $out[$k] = max(0, (int)($s[$k] ?? 0)); }
	return $out;
}

// A small JSON file the analyzer writes next to snapshot.json for one page (analyzer/shadow.py); null when absent or not readable.
function gp_analyzer_json($name) {
	$path = gp_analyzer_dir() . '/' . $name;
	if (!is_file($path) || (int)@filesize($path) > 4194304) { return null; }
	$data = json_decode((string)@file_get_contents($path), true);
	return is_array($data) ? $data : null;
}

// The classifier's shadow test (2026.12.31): the identities the candidate would flag. Nothing here affects a visitor. null when no
// nightly run has stored a list. 'confirmed' / 'rejected' / 'open' count the identities ever listed that nothing had labelled when
// they were first listed, by your label for them now.
function gp_clf_shadow() {
	$d = gp_analyzer_json('.clf-shadow.json');
	if ($d === null || empty($d['trained_at'])) { return null; }
	$out = array('at' => (int)($d['at'] ?? 0), 'trained_at' => (int)$d['trained_at'], 'min_requests' => (int)($d['min_requests'] ?? 0),
		'rows' => array(), 'confirmed' => 0, 'rejected' => 0, 'open' => 0);
	foreach (array('scored', 'flagged', 'flagged_new', 'flagged_new_unstopped') as $k) { $out[$k] = max(0, (int)($d[$k] ?? 0)); }
	foreach ((isset($d['rows']) && is_array($d['rows'])) ? array_slice($d['rows'], 0, 200) : array() as $r) {
		if (!is_array($r) || !is_string($r['id'] ?? null) || gp_gt_identity($r['id']) === '') { continue; }
		$out['rows'][] = $r;
	}
	foreach ((isset($d['seen']) && is_array($d['seen'])) ? $d['seen'] : array() as $id => $seen) {
		if (!is_array($seen) || (string)($seen['source'] ?? '') !== '') { continue; }
		$label = gp_gt_get((string)$id);
		$out[$label === 1 ? 'confirmed' : ($label === 0 ? 'rejected' : 'open')]++;
	}
	return $out;
}

// The main numbers of the last trainings, oldest first (at most 20).
function gp_clf_history() {
	$d = gp_analyzer_json('.clf-history.json');
	$out = array();
	foreach (($d !== null && isset($d['trainings']) && is_array($d['trainings'])) ? array_slice($d['trainings'], -20) : array() as $t) {
		if (is_array($t) && !empty($t['at'])) { $out[] = $t; }
	}
	return $out;
}

// The result of one gate line of the snapshot: 'ok', 'fail' or 'no_data' ("not enough data", 2026.12.19). ok decides: only an ok gate
// passes, and a line without a state (a snapshot written before 2026.12.19) is ok or fail.
function gp_clf_gate_state($g) {
	if (!is_array($g)) { return 'fail'; }
	if (!empty($g['ok'])) { return 'ok'; }
	return (($g['state'] ?? '') === 'no_data') ? 'no_data' : 'fail';
}

// The gates a classifier entry of the snapshot does not pass, by their panel names ("Recall on the test identities", and "... (not
// enough data)" for a gate that could not be measured), for the disabled promotion button. A bundle without gate lines (missing, stale,
// not loadable) gives its error or "not eligible".
function gp_clf_failing_gates($m) {
	$out = array();
	foreach ((is_array($m) && isset($m['gates']) && is_array($m['gates'])) ? $m['gates'] : array() as $g) {
		$state = gp_clf_gate_state($g);
		if ($state === 'ok') { continue; }
		$name = (string)($g['name'] ?? '');
		$label = gp_cio_t('mdl_gate_' . $name);
		$label = $label === 'mdl_gate_' . $name ? $name : $label;
		$out[] = $state === 'no_data' ? sprintf(gp_cio_t('mdl_gate_nodata_fmt'), $label) : $label;
	}
	if (!$out && is_array($m) && empty($m['eligible'])) {
		$out[] = (string)($m['error'] ?? '') !== '' ? (string)$m['error'] : gp_cio_t('mdl_not_eligible');
	}
	return $out;
}

// Whether the classifier may be promoted / signals.clf switched on, read from the snapshot (the analyzer inspects the bundles; the
// panel never unpickles one). array(ok, reason, replay_at, replay) for the CANDIDATE; gp_clf_live_eligible() for the live model.
function gp_clf_promotion(array $models) {
	$cand = $models['clf']['candidate'] ?? null;
	if (!is_array($cand) || empty($cand['exists'])) { return array('ok' => false, 'reason' => gp_t('mdl_no_candidate'), 'replay_at' => '', 'replay' => null); }
	$replay = isset($cand['metrics']['replay7']) && is_array($cand['metrics']['replay7']) ? $cand['metrics']['replay7'] : null;
	if (empty($cand['eligible'])) {
		$why = isset($cand['not_eligible']) && is_array($cand['not_eligible']) ? implode('; ', array_map('gp_analyzer_words', $cand['not_eligible'])) : '';
		return array('ok' => false, 'reason' => gp_t('mdl_not_eligible') . ($why !== '' ? ': ' . $why : ''), 'replay_at' => '', 'replay' => $replay);
	}
	if ($replay === null || !empty($replay['error']) || empty($replay['at'])) {
		return array('ok' => false, 'reason' => gp_t('mdl_no_replay'), 'replay_at' => '', 'replay' => $replay);
	}
	return array('ok' => true, 'reason' => '', 'replay_at' => (string)$replay['at'], 'replay' => $replay);
}

// array(eligible, reasons) for the LIVE classifier. Without a snapshot that says so, it is not eligible.
function gp_clf_live_eligible(?array $models = null) {
	$models = $models === null ? gp_model_status() : $models;
	$live = $models['clf']['live'] ?? null;
	if (!is_array($live) || empty($live['exists'])) { return array(false, array(gp_cio_t('mdl_no_live'))); }
	if (empty($live['eligible'])) {
		$why = isset($live['not_eligible']) && is_array($live['not_eligible']) ? array_map('strval', $live['not_eligible']) : array();
		return array(false, $why ? $why : array(gp_cio_t('mdl_not_eligible')));
	}
	return array(true, array());
}

function gp_model_status() {
	$snapshot = gp_snapshot();
	$models = isset($snapshot['models']) && is_array($snapshot['models'])
		? $snapshot['models'] : array();
	$out = array();
	foreach (array('ml', 'clf') as $kind) {
		$out[$kind] = isset($models[$kind]) && is_array($models[$kind])
			? $models[$kind]
			: array('live' => null, 'candidate' => null);
	}
	return $out;
}
