<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The automatic feeds of the IP lists page (included from iplists.php, same variables): provider IP ranges fetched from an HTTPS URL.
// Feed names, URLs, notes and error text come from the operator or from a remote server: all of it goes through gp_e().
$fe_state = is_array($feeds_state ?? null) ? $feeds_state : array('state' => 'missing', 'feeds' => array());
$fe_age = function ($t) { return $t > 0 ? gp_e(gp_age((int)$t)) . ' ' . gp_e(gp_t('ago')) : gp_e(gp_t('never')); };
$fe_can = gp_acl_allows($role ?? 'admin', 'iplists', 'POST');
?>
<section class="g-card g-sec" id="ipl-feeds" data-part="feeds" aria-labelledby="ipl-feeds-h">
	<div class="g-ch">
		<h2 id="ipl-feeds-h"><?= gp_e(gp_t('ipl_part_feeds')) ?></h2><?= gp_tip('feed_about') ?>
		<?php if ($fe_can): ?>
		<div class="g-r">
			<details class="gp-rowmenu g-addmenu" data-gp-dropdown data-feed-add><summary class="g-btn g-s" aria-label="<?= gp_e(gp_t('feed_add_btn')) ?>"><?= gp_icon('plus') ?><?= gp_e(gp_t('feed_add_btn')) ?></summary>
				<ul class="gp-rowmenu-list">
					<?php foreach (gp_feed_presets() as $pk => $pr): ?>
					<li><a class="gp-menu-item" href="index.php?r=iplists&amp;new_feed=1&amp;preset=<?= gp_u($pk) ?>#ipl-feeds"><?= gp_e($pr['name']) ?> <span class="g-mut">(<?= gp_e(gp_t('feed_dest_' . $pr['dest'] . '_short')) ?>)</span></a></li>
					<?php endforeach; ?>
					<li><hr></li>
					<li><a class="gp-menu-item" href="index.php?r=iplists&amp;new_feed=1#ipl-feeds"><?= gp_e(gp_t('feed_add_custom')) ?></a></li>
				</ul>
			</details>
		</div>
		<?php endif; ?>
	</div>
	<?= gp_msg('feeds-list') ?>
	<?php if ($fe_state['state'] === 'invalid'): ?><div class="g-body"><div class="g-note g-warn" role="alert"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('feed_file_invalid')) ?></span></div></div><?php endif; ?>
	<?php if (!$fe_state['feeds']): ?>
	<p class="g-emp"><?= gp_e(gp_t('feed_none')) ?></p>
	<?php else: ?>
	<div class="g-tw"><table class="g-t g-stackt" data-ipl="feeds-table">
		<thead><tr><th><?= gp_e(gp_t('feed_f_name')) ?></th><th><?= gp_e(gp_t('feed_f_dest')) ?></th><th class="g-hm"><?= gp_e(gp_t('feed_f_schedule')) ?></th><th><?= gp_e(gp_t('feed_c_result')) ?></th><th><span class="sr-only"><?= gp_e(gp_t('tbl_actions')) ?></span></th></tr></thead>
		<tbody>
		<?php foreach ($fe_state['feeds'] as $f): $s = $f['st']; $rk = gp_row_key($f['id']);
			$post = function ($do, $label, $extra = '', $confirm = '', $cls = 'g-s') use ($f) {
				$b = '<button class="g-btn ' . $cls . '" type="submit" name="do" value="' . gp_e($do) . '"' . ($confirm !== '' ? ' aria-label="' . gp_e($label . ': ' . $f['name']) . '"' : '') . '>' . gp_e($label) . '</button>';
				return '<form method="post" action="index.php?r=iplists"' . ($confirm !== '' ? ' data-confirm="' . gp_e($confirm) . '"' : '') . '>'
					. '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '"><input type="hidden" name="id" value="' . gp_e($f['id']) . '">' . $extra
					. ($confirm !== '' ? gp_sure($b, $confirm, $label, 'g-btn ' . $cls) : $b) . '</form>';
			}; ?>
		<tr data-feed="<?= gp_e($f['id']) ?>"<?= $fe_can ? ' data-row' : '' ?> class="<?= $f['enabled'] ? '' : 'g-r-off' ?>">
			<td class="g-main-cell"><?php if ($fe_can): ?><a class="g-rb" href="index.php?r=iplists&amp;edit_feed=<?= gp_u($f['id']) ?>#ipl-feeds"><bdi><?= gp_e($f['name']) ?></bdi></a><?php else: ?><b><bdi><?= gp_e($f['name']) ?></bdi></b><?php endif; ?><span class="g-sub gp-ltr"><?= gp_e($f['url']) ?></span>
				<?php if ($f['note'] !== ''): ?><span class="g-sub"><bdi><?= gp_e($f['note']) ?></bdi></span><?php endif; ?></td>
			<td class="g-wrap"><span class="g-bd <?= $f['dest'] === 'allow' ? 'g-ok' : 'g-blu' ?>"><?= gp_e(gp_t('feed_dest_' . $f['dest'] . '_short')) ?></span>
				<?php if (!$f['enabled']): ?><span class="g-bd"><?= gp_e(gp_t('off')) ?></span><?php endif; ?>
				<?php if ($f['dest'] === 'allow'): ?><span class="g-sub"><a class="g-lnk" href="index.php?r=iplists&amp;list=<?= gp_u(gp_feed_list_id($f['id'])) ?>#ipl-entries"><code class="gp-mono"><?= gp_e(gp_feed_list_id($f['id'])) ?></code></a> · <?= gp_e(gp_t('rules_mode_' . $f['mode'])) ?></span><?php endif; ?>
				<?php if ($f['dest'] === 'allow' && gp_feed_cdn_host($f['url'])): ?><span class="g-bd g-bad" role="alert"><?= gp_e(gp_t('feed_row_cdn_allow')) ?></span><?php endif; ?></td>
			<td class="g-hm"><?= gp_e(gp_t('feed_sched_' . $f['schedule'])) ?></td>
			<td class="g-wrap g-wide">
				<?php if ($s['error'] !== ''): ?><span role="alert"><span class="g-bd g-bad"><?= gp_e(gp_t('feed_failed')) ?> &times;<?= gp_e((string)$s['fail_streak']) ?></span><span class="g-sub"><?= gp_e(gp_feed_error_text($s['error'])) ?></span></span><span class="g-sub"><?= gp_e(gp_t('feed_kept_good')) ?></span>
				<?php elseif ($s['last_run'] > 0): ?><span class="g-bd g-ok"><?= gp_e(gp_t('feed_ok')) ?></span><?php endif; ?>
				<span class="g-sub"><?= gp_e(gp_t('feed_c_last')) ?>: <?= $fe_age($s['last_run']) ?><?= $s['last_ok'] > 0 && $s['last_ok'] !== $s['last_run'] ? ' · ' . gp_e(gp_t('feed_last_good')) . ': ' . $fe_age($s['last_ok']) : '' ?></span>
				<?php if ($s['last_run'] > 0): ?>
				<details class="g-more"><summary><?= gp_e(gp_t('feed_entries')) ?>: <?= gp_e(gp_num($s['applied'])) ?></summary><div class="g-sub"><?= gp_e(gp_t('feed_diff')) ?>: +<?= gp_e(gp_num($s['added'])) ?> / &minus;<?= gp_e(gp_num($s['removed'])) ?> / =<?= gp_e(gp_num($s['unchanged'])) ?>
					· <?= gp_e(gp_t('feed_entries')) ?>: <?= gp_e(gp_num($s['applied'])) ?> · IPv6 <?= gp_e(gp_t('feed_dropped')) ?>: <?= gp_e(gp_num($s['v6'])) ?> · <?= gp_e(gp_t('feed_invalid')) ?>: <?= gp_e(gp_num($s['invalid'])) ?>
					· HTTP <?= gp_e((string)$s['http']) ?> · <?= gp_e(gp_bytes($s['bytes'])) ?> · <?= gp_e(gp_num($s['ms'])) ?> ms · <?= gp_e($s['format']) ?></div></details>
				<?php endif; ?>
				<?php if ($s['held'] === 'manual'): ?>
				<div class="g-note g-warn g-hold" role="alert" data-feed-held="manual"><?= gp_e(sprintf(gp_t($f['dest'] === 'allow' ? 'feed_held_manual_allow' : 'feed_held_manual'), gp_num($s['held_n']), gp_num($s['held_added']), gp_num($s['held_removed']), gp_num($s['held_unchanged']), gp_num($s['held_v6']), gp_num($s['held_invalid']))) ?>
					<?php if ($s['held_cap'] > 0): ?><span class="g-sub" data-feed-held-cap="1"><?= gp_e(sprintf(gp_t('feed_held_cap'), gp_num($s['held_cap']))) ?></span><?php endif; ?>
					<?php if (gp_feed_held_shrinks($s)): ?><strong class="g-sub gp-text-bad" data-feed-held-shrink="1"><?= gp_e(gp_t('feed_held_shrinks')) ?></strong><?php endif; ?>
					<?= $post('feed_accept_hold', gp_t('feed_manual_apply'), '', sprintf(gp_t($f['dest'] === 'allow' ? 'feed_manual_apply_confirm_allow' : 'feed_manual_apply_confirm'), $f['name']) . (gp_feed_held_shrinks($s) ? ' ' . gp_t('feed_held_shrinks') : '')) ?>
					<?= $post('feed_discard_hold', gp_t('feed_discard_hold')) ?></div>
				<?php elseif ($s['held'] !== ''): ?>
				<div class="g-note g-warn g-hold" role="alert"><?= gp_e(sprintf(gp_t('feed_held_shrink'), gp_num($s['held_removed']), gp_num($s['held_n']))) ?>
					<?= $post('feed_accept_hold', gp_t('feed_accept_hold'), '', sprintf(gp_t('feed_accept_hold_confirm'), $f['name'])) ?>
					<?= $post('feed_discard_hold', gp_t('feed_discard_hold')) ?></div>
				<?php endif; ?>
				<?php if ($s['cap_held'] > 0): ?>
				<div class="g-note g-hold" role="status"><strong><?= gp_e(gp_num($s['cap_held'])) ?></strong> <?= gp_e(gp_t('feed_cap_held_' . $f['dest'])) ?>
					<span class="gp-mono gp-ltr"><?= gp_e(implode(', ', array_slice($s['cap_samples'], 0, 5))) ?></span>
					<?php if ($f['dest'] === 'allow'): ?><?= $post('feed_accept_cap', gp_t('feed_accept_cap'), '', sprintf(gp_t('feed_accept_cap_confirm'), $f['name'])) ?><?php endif; ?></div>
				<?php endif; ?>
				<?php if ($f['dest'] === 'bot'): $b_age = gp_feed_bot_age($f); ?>
				<div class="g-sub" data-feed-src="<?= gp_e($b_age >= 0 ? ($s['src'] !== '' ? $s['src'] : 'download') : 'none') ?>">
					<?php if ($b_age < 0): ?><span class="gp-text-bad" role="alert"><?= gp_e(gp_t('feed_bot_none')) ?></span>
					<?php else: ?><?= gp_e(gp_t('feed_src')) ?>: <strong><?= gp_e(gp_t('feed_src_' . ($s['src'] === 'manual' ? 'manual' : 'download'))) ?></strong>
						· <?= gp_e(gp_t('feed_last_good_update')) ?>: <?= $fe_age(time() - $b_age) ?>
						<?php if ($b_age > gp_feed_old_after($f)): ?><span class="g-sub gp-text-warn" role="status" data-feed-old="1"><?= gp_e(gp_t('feed_bot_old')) ?></span><?php endif; ?>
					<?php endif; ?></div>
				<?php elseif ($f['dest'] === 'allow' && $s['last_ok'] > 0): ?>
				<div class="g-sub" data-feed-src="<?= $s['src'] === 'manual' ? 'manual' : 'download' ?>"><?= gp_e(gp_t('feed_src')) ?>: <strong><?= gp_e(gp_t('feed_src_' . ($s['src'] === 'manual' ? 'manual' : 'download'))) ?></strong></div>
				<?php endif; ?>
				<?php if ($f['dest'] !== 'cdn'): ?>
				<details class="g-more gp-feed-manual">
					<summary><?= gp_e(gp_t('feed_manual_title')) ?></summary>
					<form method="post" action="index.php?r=iplists" enctype="multipart/form-data" class="gp-form">
						<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="id" value="<?= gp_e($f['id']) ?>">
						<p class="gp-help"><?= gp_e(sprintf(gp_t('feed_manual_help'), $f['url'])) ?></p>
						<?php $gp_fid = gp_fid(); ?><label class="gp-label" for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('feed_manual_text')) ?></label>
						<textarea id="<?= gp_e($gp_fid) ?>" class="gp-input gp-mono gp-ltr g-inp" name="text" rows="5" spellcheck="false"></textarea>
						<?php $gp_fid = gp_fid(); ?><label class="gp-label" for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('feed_manual_file')) ?></label>
						<input id="<?= gp_e($gp_fid) ?>" class="gp-input g-inp" type="file" name="file" accept=".json,.txt">
						<button class="g-btn g-s" type="submit" name="do" value="feed_manual"><?= gp_e(gp_t('feed_manual_submit')) ?></button>
					</form>
				</details>
				<?php endif; ?>
				<?= gp_msg('fd-' . $rk) ?>
			</td>
			<td class="g-act">
				<?php if ($fe_can): ?>
				<?= $post('feed_update', gp_t('feed_update')) ?>
				<?= gp_row_menu($f['name'], array(
					gp_row_menu_link(gp_t('rules_edit'), 'index.php?r=iplists&edit_feed=' . gp_u($f['id']) . '#ipl-feeds', gp_t('rules_edit') . ': ' . $f['name']),
					'divider',
					gp_row_menu_post(gp_t('rules_delete'), 'index.php?r=iplists', array('id' => $f['id']), array('do', 'feed_delete'), array('confirm' => sprintf(gp_t('feed_delete_confirm'), $f['name']), 'danger' => true, 'aria' => gp_t('rules_delete') . ': ' . $f['name'])),
				)) ?>
				<?php endif; ?>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
	<details class="g-fold"><summary><?= gp_e(gp_t('feed_how')) ?></summary>
		<p><?= gp_e(gp_t('feed_help')) ?></p>
		<p class="g-note g-warn" role="note"><?= gp_icon('triangle-alert') ?><span><strong><?= gp_e(gp_t('feed_cdn_warn_title')) ?></strong> <?= gp_e(gp_t('feed_cdn_warn')) ?></span></p>
	</details>
</section>
