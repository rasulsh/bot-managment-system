<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The Details panel of one row of the index search (2026.12.18). It is built from the index row (no log file is read), and the full original
// line loads on demand: the link reads it by the row's day file and byte offset (?r=logs&ix=<id>&raw=1, gp_lx_raw) and the panel then shows
// every field the guard wrote, with the line itself. The script loads it in place; without JavaScript the link opens it on a page of its own.
//
// In: $row (the index row or the original line, with _out), $f, $role, $ix (the row's id), $raw (true: $row is the original line),
// $list_url (the list the row was on, or '').
// Everything below was written by the clients this system is fighting: every value goes through gp_e().
$ix_url = 'index.php?r=logs&ix=' . (string)$ix . '&raw=1' . (($list_url ?? '') !== '' ? '&back=' . rawurlencode($list_url) : '');
?>
<?php if (empty($raw)): ?>
<section class="gp-log-sec gp-log-sec-wide" data-lx="ix-note">
	<p class="gp-help"><?= gp_e(gp_t('lx_ix_note')) ?>
		<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="<?= gp_e($ix_url) ?>" data-lx-raw="<?= gp_e($ix_url . '&frag=1') ?>"><?= gp_e(gp_t('lx_raw_load')) ?></a></p>
</section>
<?php endif; ?>
<?php require __DIR__ . '/logs_detail.php'; ?>
<?php if (!empty($raw)):
	$raw_line = array_filter($row, function ($k) { return !is_string($k) || $k === '' || $k[0] !== '_'; }, ARRAY_FILTER_USE_KEY); ?>
<section class="gp-log-sec gp-log-sec-wide" data-lx="raw">
	<h3 class="gp-log-sec-title"><?= gp_e(gp_t('lx_raw_title')) ?></h3>
	<p class="gp-help gp-latin"><bdi class="gp-mono">guard-<?= gp_e((string)($row['_day'] ?? '')) ?>.jsonl</bdi> · <?= gp_e(sprintf(gp_t('lx_raw_at'), gp_num((int)($row['_s'] ?? 0)))) ?></p>
	<pre class="gp-mono gp-ltr gp-pre" data-lx="raw-line"><?= gp_e((string)json_encode($raw_line, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)) ?></pre>
	<?php if (isset($row['_out']) && is_array($row['_out'])): ?>
	<pre class="gp-mono gp-ltr gp-pre" data-lx="raw-out"><?= gp_e((string)json_encode($row['_out'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)) ?></pre>
	<?php endif; ?>
</section>
<?php endif; ?>
