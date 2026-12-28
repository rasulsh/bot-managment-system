<?php
if (!defined('GV_BOOT') && !defined('GP_BOOT')) { http_response_code(404); exit; }

// Reading an HTTP/1.1 answer from a socket, piece by piece: the header lines, then a body with a length, in chunks, or up to the end of the
// connection. No socket is opened here. Used by the panel's IP feeds (panel/feeds.php) and by the calls to the outside CAPTCHA services on a
// PHP without curl (guard/captypes.php gv_ct_post).

// The header lines. $head: what came so far, '' at first; $raw is added to it. Returns array(status, rest, error): status 0 = more is needed,
// else $head holds the header lines only and rest is the start of the body. error: '' | 'broken' (not HTTP/1.x) | 'too_big'.
function gv_http_head(&$head, $raw) {
	$head .= $raw;
	while (($cut = strpos($head, "\r\n\r\n")) !== false) {
		if (!preg_match('#^HTTP/1\.\d (\d{3})(?: |\r|$)#', $head, $m)) { return array(0, '', 'broken'); }
		$rest = (string)substr($head, $cut + 4); $head = substr($head, 0, $cut);
		if ($m[1][0] !== '1' || $m[1] === '101') { return array((int)$m[1], $rest, ''); }
		$head = $rest;                                    // 100 Continue, 103 Early Hints: the answer itself is still to come
	}
	return array(0, '', strlen($head) > 16384 ? 'too_big' : '');
}

// The body of an HTTP/1.1 answer, read piece by piece. $s: array(mode ('chunked' | 'length' | 'close'), left (bytes still to come of the chunk or
// of the whole body), buf (raw bytes not used yet), body, step (chunked: 'size' | 'data' | 'crlf' | 'trailer')). Returns '' (more is needed), 'done', 'broken'
// (not what the standard allows: RFC 9112, section 7.1) or 'too_big' (the decoded body is over $max bytes).
function gv_http_body_add(array &$s, $raw, $max) {
	if ($s['mode'] !== 'chunked') {
		$s['body'] .= $s['mode'] === 'length' ? substr($raw, 0, max(0, $s['left'] - strlen($s['body']))) : $raw;
		if (strlen($s['body']) > $max) { return 'too_big'; }
		return $s['mode'] === 'length' && strlen($s['body']) >= $s['left'] ? 'done' : '';
	}
	$s['buf'] .= $raw;
	$at = 0;                                          // how much of buf is used up
	$end = '';
	while ($end === '') {
		if ($s['step'] === 'data') {
			$part = substr($s['buf'], $at, $s['left']);
			$at += strlen($part); $s['left'] -= strlen($part); $s['body'] .= $part;
			if ($s['left'] > 0) { break; }
			$s['step'] = 'crlf';
		}
		if ($s['step'] === 'crlf') {
			if (strlen($s['buf']) - $at < 2) { break; }
			if (substr($s['buf'], $at, 2) !== "\r\n") { $end = 'broken'; break; }
			$at += 2; $s['step'] = 'size';
		}
		$eol = strpos($s['buf'], "\r\n", $at);
		if ($eol === false) { if (strlen($s['buf']) - $at > 8192) { $end = 'broken'; } break; }
		$line = substr($s['buf'], $at, $eol - $at);
		$at = $eol + 2;
		if ($s['step'] === 'trailer') {                   // header lines after the last chunk; they are read and not used
			if ($line === '') { $end = 'done'; } elseif (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+:/', $line)) { $end = 'broken'; }
			continue;
		}
		if (!preg_match('/^([0-9A-Fa-f]+)[ \t]*(;.*)?$/D', $line, $m)) { $end = 'broken'; break; }      // ";name=value": a chunk extension, ignored
		$hex = ltrim($m[1], '0');
		if ($hex === '') { $s['step'] = 'trailer'; continue; }
		if (strlen($hex) > 7 || strlen($s['body']) + hexdec($hex) > $max) { $end = 'too_big'; break; }
		$s['left'] = (int)hexdec($hex); $s['step'] = 'data';
	}
	$s['buf'] = (string)substr($s['buf'], $at);
	return $end;
}

// How the body of an answer is delimited, from its header lines: the state gv_http_body_add starts with, or null when the headers contradict
// themselves or name a coding that was not asked for.
function gv_http_body_start($head) {
	$s = array('mode' => 'close', 'left' => 0, 'buf' => '', 'body' => '', 'step' => 'size');
	$of = function ($name) use ($head) { return preg_match_all('/^' . $name . ':[ \t]*(.*?)[ \t]*\r?$/mi', $head, $m) ? strtolower(implode(',', $m[1])) : null; };
	if (!in_array((string)$of('Content-Encoding'), array('', 'identity'), true)) { return null; }
	$te = $of('Transfer-Encoding');
	if ($te !== null) { $s['mode'] = 'chunked'; return $te === 'chunked' ? $s : null; }
	$len = $of('Content-Length');
	if ($len === null) { return $s; }
	$len = array_values(array_unique(array_map('trim', explode(',', $len))));
	if (count($len) !== 1 || !preg_match('/^\d{1,18}$/D', $len[0])) { return null; }
	$s['mode'] = 'length'; $s['left'] = (int)$len[0];
	return $s;
}
