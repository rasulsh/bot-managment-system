<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Overlay file editor: guard/config.local.json as text, with JSON syntax
// highlighting, a live syntax check in the browser and the authoritative check
// on the server (gp_overlay_file_check()). The browser part is a progressive
// enhancement: without JavaScript it is a plain textarea and the server still
// refuses anything invalid.
$check = is_array($check ?? null) ? $check : null;
$rules = gp_overlay_whitelist();
?>

<?php if ($from_backup !== ''): ?>
<div class="g-note g-warn" role="status"><?= gp_icon('triangle-alert') ?><span><?= gp_e(sprintf(gp_t('cf_from_backup'), $from_backup)) ?></span></div>
<?php endif; ?>

<?php if ($check !== null && !$check['ok'] && $check['errors']): ?>
<div class="g-note g-bad" role="alert">
	<?= gp_icon('triangle-alert') ?>
	<div><strong><?= gp_e(gp_t('cf_errors')) ?></strong>
	<ul class="gp-errlist">
		<?php foreach ($check['errors'] as $e): ?>
		<li>
			<a href="#" data-goto-line="<?= (int)$e['line'] ?>" class="gp-mono"><?= gp_e(gp_t('cf_line')) ?> <?= gp_e(gp_latin($e['line'])) ?>, <?= gp_e(gp_t('cf_col')) ?> <?= gp_e(gp_latin($e['column'])) ?></a>
			<?php if ($e['key'] !== ''): ?><code class="gp-prop-key"><?= gp_e($e['key']) ?></code><?php endif; ?>
			<span><?= gp_e($e['message']) ?></span>
		</li>
		<?php endforeach; ?>
	</ul>
	</div>
</div>
<?php endif; ?>

<div class="g-cf">
<form method="post" action="index.php?r=config_file" class="g-card g-sec gp-form g-cf-main" data-gp-form data-confirm="<?= gp_e(gp_t('cf_confirm')) ?>">
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="action" value="save_file">
	<input type="hidden" name="base_hash" value="<?= gp_e($base_hash) ?>">
	<input type="hidden" name="bots_sure" value="<?= gp_e($bots_sure ?? '') ?>">
	<div class="g-ch">
		<a class="g-btn g-s" href="index.php?r=settings"><?= gp_icon('arrow-left') ?><?= gp_e(gp_t('nav_settings')) ?></a>
		<h1><?= gp_e(gp_t('cf_title')) ?></h1>
		<div class="g-r">
			<a class="g-btn g-s" href="index.php?r=config_file"><?= gp_e(gp_t('cf_reload')) ?></a>
			<button class="g-btn g-s g-p" type="submit"><?= gp_e(gp_t('cf_save')) ?></button>
		</div>
	</div>
	<div class="g-cf-body">
		<p class="gp-help"><?= gp_e(gp_t('cf_intro')) ?></p>
		<p class="gp-page-meta"><code class="gp-mono gp-wrap-any" data-cf-path><?= gp_e($path) ?></code></p>
		<div class="gp-editor" data-editor>
			<pre class="gp-editor-hl" aria-hidden="true"><code data-editor-hl></code></pre>
			<textarea class="gp-editor-input" name="content" rows="22" spellcheck="false" autocomplete="off"
				autocapitalize="off" wrap="off" aria-label="config.local.json" data-editor-input><?= gp_e($text) ?></textarea>
		</div>
		<p class="gp-help" data-editor-status aria-live="polite"></p>
		<?= gp_msg('config-file') ?>
	</div>
</form>

<div class="g-cf-side">
<section class="g-card g-sec" aria-labelledby="cf-bk-h">
	<div class="g-ch"><h2 id="cf-bk-h"><?= gp_e(gp_t('cf_backups')) ?></h2></div>
	<div class="g-cf-body">
	<p class="gp-help"><?= gp_e(gp_t('cf_backups_sub')) ?></p>
	<?php if (!$backups): ?>
	<p class="gp-help"><?= gp_e(gp_t('cf_no_backups')) ?></p>
	<?php else: ?>
	<ul class="g-cf-backups">
		<?php foreach ($backups as $b): ?>
		<li>
			<span><?= gp_e(gp_datetime($b['time'])) ?><small class="gp-mono"><?= gp_e($b['name']) ?> · <?= gp_e(gp_num($b['size'])) ?> B</small></span>
			<a class="g-btn g-s" href="index.php?r=config_file&amp;backup=<?= gp_u($b['name']) ?>"><?= gp_e(gp_t('cf_open')) ?></a>
		</li>
		<?php endforeach; ?>
	</ul>
	<?php endif; ?>
	</div>
</section>

<details class="g-fold g-card g-sec">
	<summary><?= gp_e(gp_t('cf_keys_help')) ?></summary>
	<div class="g-tw"><table class="g-t" data-cfg="keys">
		<thead><tr><th><?= gp_e(gp_t('aud_key')) ?></th><th><?= gp_e(gp_t('set_range')) ?></th></tr></thead>
		<tbody>
		<?php foreach ($rules as $key => $spec):
			$desc = $spec[0];
			if ($spec[0] === 'int' || $spec[0] === 'float') { $desc .= ' ' . $spec[1] . '–' . $spec[2]; }
			elseif ($spec[0] === 'enum') { $desc .= ': ' . implode(' | ', $spec[1]); }
			elseif ($spec[0] === 'text' || $spec[0] === 'section') { $desc .= ', max ' . $spec[1]; }
			elseif (in_array($spec[0], gp_overlay_list_types(), true)) { $desc .= ', max ' . $spec[1] . (isset($spec[2]) ? ' names, ' . $spec[2] . ' values each' : ''); } ?>
		<tr><td class="gp-mono"><?= gp_e($key) ?></td><td class="gp-mono"><?= gp_e($desc) ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
</details>
</div>
</div>

<script>
// JSON editor: a transparent textarea over a highlighted <pre>. No library, no
// network, works under the panel's CSP. The textarea stays the form field.
(function () {
	'use strict';
	var box = document.querySelector('[data-editor]');
	if (!box) { return; }
	var input = box.querySelector('[data-editor-input]');
	var out = box.querySelector('[data-editor-hl]');
	var status = document.querySelector('[data-editor-status]');
	var okText = <?= gp_json(gp_t('cf_live_ok')) ?>;
	var badText = <?= gp_json(gp_t('cf_live_bad')) ?>;
	var lineText = <?= gp_json(gp_t('cf_line')) ?>;
	box.classList.add('gp-editor-on');
	var esc = function (s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); };
	var token = /("(?:[^"\\\n]|\\.)*")(\s*:)?|(-?\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b)|\b(true|false|null)\b|([{}\[\],:])/g;
	var paint = function () {
		var text = input.value;
		var html = '', last = 0, m;
		token.lastIndex = 0;
		while ((m = token.exec(text)) !== null) {
			html += esc(text.slice(last, m.index));
			if (m[1] !== undefined) {
				html += '<span class="' + (m[2] ? 'gp-j-key' : 'gp-j-str') + '">' + esc(m[1]) + '</span>' + (m[2] ? esc(m[2]) : '');
			} else if (m[3] !== undefined) {
				html += '<span class="gp-j-num">' + esc(m[3]) + '</span>';
			} else if (m[4] !== undefined) {
				html += '<span class="gp-j-lit">' + esc(m[4]) + '</span>';
			} else {
				html += '<span class="gp-j-pun">' + esc(m[5]) + '</span>';
			}
			last = token.lastIndex;
		}
		out.innerHTML = html + esc(text.slice(last)) + '\n';
		try {
			var v = JSON.parse(text);
			if (v === null || typeof v !== 'object' || Array.isArray(v)) { throw new Error('not an object'); }
			status.textContent = okText;
			status.className = 'gp-help gp-editor-ok';
		} catch (e) {
			var msg = String(e.message || e);
			var pos = /position (\d+)/.exec(msg);
			if (pos) {
				var before = text.slice(0, +pos[1]);
				msg += ' (' + lineText + ' ' + (before.split('\n').length) + ')';
			}
			status.textContent = badText + ': ' + msg;
			status.className = 'gp-help gp-error';
		}
	};
	var sync = function () { out.parentNode.scrollTop = input.scrollTop; out.parentNode.scrollLeft = input.scrollLeft; };
	input.addEventListener('input', function () { paint(); sync(); });
	input.addEventListener('scroll', sync);
	input.addEventListener('keydown', function (e) {
		if (e.key !== 'Tab' || e.shiftKey || e.ctrlKey || e.metaKey || e.altKey) { return; }
		e.preventDefault();
		var s = input.selectionStart, t = input.selectionEnd;
		input.value = input.value.slice(0, s) + '    ' + input.value.slice(t);
		input.selectionStart = input.selectionEnd = s + 4;
		paint();
	});
	document.querySelectorAll('[data-goto-line]').forEach(function (a) {
		a.addEventListener('click', function (e) {
			e.preventDefault();
			var n = parseInt(a.getAttribute('data-goto-line'), 10) || 1;
			var lines = input.value.split('\n');
			var start = 0;
			for (var i = 0; i < n - 1 && i < lines.length; i++) { start += lines[i].length + 1; }
			input.focus();
			input.selectionStart = start;
			input.selectionEnd = start + (lines[n - 1] || '').length;
			var lh = parseFloat(getComputedStyle(input).lineHeight) || 18;
			input.scrollTop = Math.max(0, (n - 3) * lh);
			sync();
		});
	});
	paint();

	// Save asks "are you sure?" (the form's data-confirm) only for a text the server would accept (2026.12.25): it is checked first. A
	// refused text is sent on without asking, so the page lists why; an unchanged one is sent without asking. When the check cannot be
	// made, the question is asked as before.
	var form = input.form;
	if (!form || !window.fetch || !window.FormData || !form.requestSubmit) { return; }
	var ask = form.getAttribute('data-confirm');
	var send = function (ask, button) {
		if (ask) { form.gpChecked = true; form.requestSubmit(button || undefined); return; }
		form.gpSure = true;
		form.requestSubmit(button || undefined);
		form.gpSure = false;
	};
	form.addEventListener('submit', function (e) {
		if (form.gpSure) { return; }
		if (form.gpChecked) { form.gpChecked = false; return; }
		e.preventDefault();
		e.stopPropagation();
		if (form.gpChecking) { return; }
		form.gpChecking = true;
		var button = e.submitter || null;
		var body = new FormData(form);
		body.set('action', 'check_file');
		fetch(form.getAttribute('action'), { method: 'POST', body: new URLSearchParams(body), credentials: 'same-origin' })
			.then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
			.then(function (j) { 
				form.gpChecking = false;
				// A known bot nothing verifies: named in the same question, and the yes to it is sent along.
				form.setAttribute('data-confirm', (j.warn ? j.warn + ' ' : '') + ask);
				form.elements.bots_sure.value = j.bots || '';
				send(j.ok === true && j.changed === true, button);
			})
			.catch(function () { form.gpChecking = false; send(true, button); });
	});
})();
</script>
