<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Users (admin only): list with include / exclude filters, create, role, enable / disable, reset password, delete.
// Variables: users (filtered rows, no password hashes), all_count, filter, state, me (the signed-in user name).
$fmt = function ($t) { return $t > 0 ? date('Y-m-d H:i', (int)$t) : ''; };
$roles = gp_users_roles();
// D7 (2026.11.54): ?sort= on the list (name, role, enabled, created, last sign-in).
$sort = gp_sort_get(array('name', 'role', 'enabled', 'created', 'last'));
$users = gp_sort_rows($users, array(
	'name' => function ($u) { return (string)$u['username']; }, 'role' => function ($u) { return gp_users_role_label($u['role']); },
	'enabled' => function ($u) { return $u['enabled'] ? 1 : 0; }, 'created' => function ($u) { return (int)$u['created_at']; },
	'last' => function ($u) { return (int)$u['last_login_at'] > 0 ? (int)$u['last_login_at'] : null; }), $sort);
$admins = 0;
foreach ($users as $u) { if ($u['role'] === 'admin' && $u['enabled']) { $admins++; } }
?>

<div class="g-stack">
<div class="g-title"><h1><?= gp_e(gp_t('usr_title')) ?></h1><span class="g-mut"><?= gp_e(gp_t('usr_sub')) ?> <?= gp_tip('usr_role') ?></span>
	<a class="g-btn g-s g-p g-title-act" href="#users-create" data-users="new"><?= gp_icon('plus') ?><?= gp_e(gp_t('usr_new')) ?></a></div>
<?php if (!empty($state['readonly'])): ?><div class="g-note g-warn" role="alert"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('usr_err_readonly')) ?></span></div><?php endif; ?>

<?php // UX-12: the filter only where it helps: above about ten users, or while a filter is set. ?>
<?php if ($all_count > GP_USERS_FILTER_FROM || $filter): ?>
<section class="g-card g-sec"><?= gp_filter_form_html('users', array(
	'role' => array('usr_role', 'is', $roles, 'flt_usr_role', 'select'),
	'enabled' => array('usr_enabled', 'is', array('yes', 'no'), 'flt_usr_enabled', 'select'),
	'q' => array('usr_username', 'has', array(), 'flt_usr_q')), $filter, gp_sort_hidden($sort)) ?></section>
<?php endif; ?>

<section class="g-card g-sec" id="users-list" aria-labelledby="users-list-h">
	<div class="g-ch"><h2 id="users-list-h"><?= gp_e(gp_t('usr_list')) ?></h2><span class="g-count"><?= gp_num(count($users)) ?> / <?= gp_num($all_count) ?></span></div>
	<?= gp_msg('users-list') ?>
	<?php if (!$users): ?><div class="g-emp"><?= gp_icon('users') ?><p><?= gp_e(gp_t($filter ? 'flt_no_match' : 'no_results')) ?></p></div><?php else: ?>
	<div class="g-tw"><table class="g-t g-stackt" data-users="table">
		<thead><tr data-sort-label="<?= gp_e(gp_t('rules_sort') . ':') ?>"><?= gp_sort_th(gp_e(gp_t('usr_username')), 'name', 'users', $sort, array('anchor' => '#users-list')) ?><?= gp_sort_th(gp_e(gp_t('usr_role')), 'role', 'users', $sort, array('anchor' => '#users-list')) ?><?= gp_sort_th(gp_e(gp_t('usr_enabled')), 'enabled', 'users', $sort, array('anchor' => '#users-list')) ?>
			<?= gp_sort_th(gp_th_time('usr_created'), 'created', 'users', $sort, array('anchor' => '#users-list', 'first_desc' => true)) ?><?= gp_sort_th(gp_th_time('usr_last_login'), 'last', 'users', $sort, array('anchor' => '#users-list', 'first_desc' => true)) ?><th scope="col" class="g-act"><?= gp_e(gp_t('usr_actions')) ?><?= gp_tip('usr_actions') ?></th></tr></thead>
		<tbody>
		<?php foreach ($users as $u): $self = ($u['username'] === $me); $n = $u['username']; ?>
		<tr>
			<td class="g-main-cell"><b class="gp-mono"><?= gp_e($n) ?></b><?= $self ? ' <span class="g-bd g-blu">' . gp_e(gp_t('usr_you')) . '</span>' : '' ?></td>
			<td data-l="<?= gp_e(gp_t('usr_role')) ?>"><?= gp_e(gp_users_role_label($u['role'])) ?></td>
			<td data-l="<?= gp_e(gp_t('usr_enabled')) ?>"><span class="g-bd <?= $u['enabled'] ? 'g-ok' : 'g-bad' ?>"><?= gp_e(gp_t($u['enabled'] ? 'yes' : 'no')) ?></span></td>
			<td data-l="<?= gp_e(gp_t('usr_created')) ?>"><?= gp_e($fmt($u['created_at'])) ?><span class="g-sub"><?= gp_e($u['created_by']) ?></span></td>
			<td data-l="<?= gp_e(gp_t('usr_last_login')) ?>"><?= gp_e($fmt($u['last_login_at'])) ?><?= $u['last_login_ip'] !== '' ? '<span class="g-sub gp-ltr">' . gp_e($u['last_login_ip']) . '</span>' : '' ?></td>
			<td class="g-act">
				<?php // UX-12: the actions of a row behind one "Manage" disclosure. The role and Enable / Disable are two forms (ui-audit F-17). ?>
				<details class="gp-row-manage" data-users="manage">
				<summary class="g-btn g-s" aria-label="<?= gp_e(gp_t('usr_manage') . ': ' . $n) ?>"><?= gp_e(gp_t('usr_manage')) ?></summary>
				<div class="gp-row-manage-body">
				<form method="post" action="index.php?r=users">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="username" value="<?= gp_e($n) ?>">
					<select class="g-inp" name="role" aria-label="<?= gp_e(sprintf(gp_t('usr_role_of'), $n)) ?>"<?= $self ? ' disabled' : '' ?>>
						<?php foreach ($roles as $r): ?><option value="<?= gp_e($r) ?>"<?= $r === $u['role'] ? ' selected' : '' ?>><?= gp_e(gp_users_role_label($r)) ?></option><?php endforeach; ?>
					</select>
					<button class="g-btn g-s" type="submit" name="do" value="role" aria-label="<?= gp_e(gp_t('usr_set_role') . ': ' . $n) ?>"<?= $self ? ' disabled title="' . gp_e(gp_t('usr_err_self')) . '"' : '' ?>><?= gp_e(gp_t('usr_set_role')) ?></button>
				</form>
				<form method="post" action="index.php?r=users">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="username" value="<?= gp_e($n) ?>">
					<input class="g-inp" type="password" name="password" autocomplete="new-password" minlength="<?= (int)GP_USERS_MIN_PASSWORD ?>" placeholder="<?= gp_e(gp_t('usr_new_password')) ?>" aria-label="<?= gp_e(gp_t('usr_new_password') . ': ' . $n) ?>" dir="ltr">
					<button class="g-btn g-s" type="submit" name="do" value="reset" aria-label="<?= gp_e(gp_t('usr_reset') . ': ' . $n) ?>"><?= gp_e(gp_t('usr_reset')) ?></button>
				</form>
				<div class="g-manage-end">
				<form method="post" action="index.php?r=users">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="username" value="<?= gp_e($n) ?>">
					<?php if ($u['enabled']): ?>
					<button class="g-btn g-s" type="submit" name="do" value="disable" aria-label="<?= gp_e(gp_t('usr_disable') . ': ' . $n) ?>"<?= $self ? ' disabled title="' . gp_e(gp_t('usr_err_self')) . '"' : '' ?>><?= gp_e(gp_t('usr_disable')) ?></button>
					<?php else: ?>
					<button class="g-btn g-s" type="submit" name="do" value="enable" aria-label="<?= gp_e(gp_t('usr_enable') . ': ' . $n) ?>"><?= gp_e(gp_t('usr_enable')) ?></button>
					<?php endif; ?>
				</form>
				<form method="post" action="index.php?r=users" data-confirm="<?= gp_e(sprintf(gp_t('usr_delete_confirm'), $n)) ?>">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="username" value="<?= gp_e($n) ?>">
					<?php if ($self): ?>
					<button class="g-btn g-s g-danger" type="submit" name="do" value="delete" aria-label="<?= gp_e(gp_t('usr_delete') . ': ' . $n) ?>" disabled title="<?= gp_e(gp_t('usr_err_self')) ?>"><?= gp_e(gp_t('usr_delete')) ?></button>
					<?php else: ?>
					<?= gp_sure('<button class="g-btn g-s g-danger" type="submit" name="do" value="delete" aria-label="' . gp_e(gp_t('usr_delete') . ': ' . $n) . '">' . gp_e(gp_t('usr_delete')) . '</button>', sprintf(gp_t('usr_delete_confirm'), $n), gp_t('usr_delete'), 'g-btn g-s g-danger') ?>
					<?php endif; ?>
				</form>
				</div>
				</div>
				</details>
				<?= gp_msg('usr-' . gp_row_key($n)) ?>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
	<p class="g-sec-note"><?= gp_e(gp_t('usr_rules_help')) ?></p>
</section>

<div class="g-grid g-two">
<section class="g-card g-sec" id="users-create" aria-labelledby="users-create-h">
	<div class="g-ch"><h2 id="users-create-h"><?= gp_e(gp_t('usr_create')) ?></h2></div>
	<div class="g-body">
	<form method="post" action="index.php?r=users" class="gp-form" data-gp-form>
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="g-inp" type="text" name="username" pattern="[A-Za-z0-9._\-]{3,32}" required autocomplete="off" spellcheck="false" dir="ltr" value="<?= gp_e(isset($create['username']) ? (string)$create['username'] : '') ?>">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_username'), $gp_ctl, array('tip' => 'usr_username')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<select id="<?= gp_e($gp_fid) ?>" class="g-inp" name="role">
				<?php foreach (array('operator', 'demo', 'admin') as $r): ?><option value="<?= gp_e($r) ?>"<?= isset($create['role']) && $create['role'] === $r ? ' selected' : '' ?>><?= gp_e(gp_users_role_label($r)) ?></option><?php endforeach; ?>
			</select>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_role'), $gp_ctl, array('tip' => 'usr_role')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="g-inp" type="password" name="password" autocomplete="new-password" minlength="<?= (int)GP_USERS_MIN_PASSWORD ?>" required dir="ltr">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_password'), $gp_ctl, array('tip' => 'usr_password')) ?>
		<button class="g-btn g-p g-formgo" type="submit" name="do" value="create"><?= gp_e(gp_t('usr_create_btn')) ?></button>
	</form>
	<?= gp_msg('users-create') ?>
	</div>
</section>

<section class="g-card g-sec" id="users-unlock" aria-labelledby="users-unlock-h">
	<div class="g-ch"><h2 id="users-unlock-h"><?= gp_e(gp_t('usr_unlock_title')) ?></h2></div>
	<div class="g-body">
	<?php $lk = isset($locks) && is_array($locks) ? $locks : null; if ($lk): $lg = $lk['global']; ?>
	<p class="g-mut"><?= gp_e(gp_t('usr_locks_title')) ?><?= gp_tip('usr_locks') ?></p>
	<dl class="g-kv g-kv-w">
		<dt><?= gp_e(gp_t('usr_locks_global')) ?></dt>
		<dd><?= gp_e(gp_num((int)$lg['n']) . ' / ' . gp_num((int)$lg['limit'])) ?>
			<span class="g-bd <?= $lg['locked'] ? 'g-bad' : 'g-ok' ?>" data-lock-global="<?= $lg['locked'] ? '1' : '0' ?>"><?= gp_e($lg['locked'] ? sprintf(gp_t('usr_locks_global_on'), (string)(int)ceil((int)$lg['ttl'] / 60)) : gp_t('usr_locks_global_off')) ?></span></dd>
		<dt><?= gp_e(gp_t('usr_locks_users')) ?></dt><dd><?= $lk['scanned'] ? gp_e(gp_num((int)$lk['users'])) : gp_e(gp_t('usr_locks_noredis')) ?></dd>
		<dt><?= gp_e(gp_t('usr_locks_ips')) ?></dt><dd><?= $lk['scanned'] ? gp_e(gp_num((int)$lk['ips'])) : gp_e(gp_t('usr_locks_noredis')) ?></dd>
	</dl>
	<?php endif; ?>
	<p class="gp-help"><?= gp_e(gp_t('usr_unlock_help')) ?></p>
	<form method="post" action="index.php?r=users" class="gp-form">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="g-inp" type="text" name="unlock_user" autocomplete="off" spellcheck="false" dir="ltr">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_unlock_user'), $gp_ctl, array('tip' => 'usr_unlock_user')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="g-inp" type="text" name="unlock_ip" autocomplete="off" spellcheck="false" dir="ltr">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_unlock_ip'), $gp_ctl, array('tip' => 'usr_unlock_ip')) ?>
		<label class="gp-check"><input type="checkbox" name="unlock_all" value="1"> <?= gp_e(gp_t('usr_unlock_all')) ?></label>
		<button class="g-btn g-formgo" type="submit" name="do" value="unlock"><?= gp_e(gp_t('usr_unlock_btn')) ?></button>
	</form>
	<?= gp_msg('users-unlock') ?>
	</div>
</section>
</div>
</div>
