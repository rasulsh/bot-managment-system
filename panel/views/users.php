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

<?= gp_page_header(gp_t('usr_title'), array('sub' => gp_t('usr_sub'),
	'actions_html' => gp_button(gp_t('usr_new'), 'secondary', array('href' => '#users-create', 'icon' => 'bi-person-plus', 'attrs' => array('data-users' => 'new'))))) ?>
<?php if (!empty($state['readonly'])): ?><div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('usr_err_readonly')) ?></div><?php endif; ?>

<?php // UX-12: the filter only where it helps: above about ten users, or while a filter is set. ?>
<?php if ($all_count > GP_USERS_FILTER_FROM || $filter): ?>
<?= gp_filter_form_html('users', array(
	'role' => array('usr_role', 'is', $roles, 'flt_usr_role', 'select'),
	'enabled' => array('usr_enabled', 'is', array('yes', 'no'), 'flt_usr_enabled', 'select'),
	'q' => array('usr_username', 'has', array(), 'flt_usr_q')), $filter, gp_sort_hidden($sort)) ?>
<?php endif; ?>

<section class="gp-card card" id="users-list">
	<div class="card-header"><h2 class="gp-card-title card-title"><span><i class="bi bi-people me-2 text-muted" aria-hidden="true"></i><?= gp_e(gp_t('usr_list')) ?></span> <span class="gp-card-sub badge rounded-pill bg-secondary-subtle text-secondary-emphasis"><?= gp_num(count($users)) ?> / <?= gp_num($all_count) ?></span></h2></div>
	<div class="card-body">
	<?= gp_msg('users-list') ?>
	<?php if (!$users): ?><p class="gp-help"><?= gp_e(gp_t($filter ? 'flt_no_match' : 'no_results')) ?></p><?php else: ?>
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle" data-users="table">
		<thead class="table-light"><tr data-sort-label="<?= gp_e(gp_t('rules_sort') . ':') ?>"><?= gp_sort_th(gp_e(gp_t('usr_username')), 'name', 'users', $sort, array('anchor' => '#users-list')) ?><?= gp_sort_th(gp_e(gp_t('usr_role')), 'role', 'users', $sort, array('anchor' => '#users-list')) ?><?= gp_sort_th(gp_e(gp_t('usr_enabled')), 'enabled', 'users', $sort, array('anchor' => '#users-list')) ?>
			<?= gp_sort_th(gp_th_time('usr_created'), 'created', 'users', $sort, array('anchor' => '#users-list', 'first_desc' => true)) ?><?= gp_sort_th(gp_th_time('usr_last_login'), 'last', 'users', $sort, array('anchor' => '#users-list', 'first_desc' => true)) ?><th scope="col"><?= gp_e(gp_t('usr_actions')) ?><?= gp_tip('usr_actions') ?></th></tr></thead>
		<tbody>
		<?php foreach ($users as $u): $self = ($u['username'] === $me); ?>
		<tr>
			<td class="gp-mono" data-label="<?= gp_e(gp_t('usr_username')) ?>"><?= gp_e($u['username']) ?><?= $self ? ' <span class="gp-badge gp-badge-info badge">' . gp_e(gp_t('usr_you')) . '</span>' : '' ?></td>
			<td data-label="<?= gp_e(gp_t('usr_role')) ?>"><?= gp_e(gp_users_role_label($u['role'])) ?></td>
			<td data-label="<?= gp_e(gp_t('usr_enabled')) ?>"><span class="gp-badge <?= $u['enabled'] ? 'gp-badge-on' : 'gp-badge-off' ?> badge"><?= gp_e(gp_t($u['enabled'] ? 'yes' : 'no')) ?></span></td>
			<td class="gp-mono" data-label="<?= gp_e(gp_t('usr_created')) ?>"><?= gp_e($fmt($u['created_at'])) ?><br><span class="gp-help"><?= gp_e($u['created_by']) ?></span></td>
			<td class="gp-mono" data-label="<?= gp_e(gp_t('usr_last_login')) ?>"><?= gp_e($fmt($u['last_login_at'])) ?><?= $u['last_login_ip'] !== '' ? '<br><span class="gp-help gp-ltr">' . gp_e($u['last_login_ip']) . '</span>' : '' ?></td>
			<td class="gp-td-act" data-label="<?= gp_e(gp_t('usr_actions')) ?>">
				<?php // UX-12: the actions of a row behind one "Manage" disclosure. The role and Enable / Disable are two forms (ui-audit F-17). ?>
				<details class="gp-row-manage" data-users="manage">
				<summary class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" aria-label="<?= gp_e(gp_t('usr_manage') . ': ' . $u['username']) ?>"><?= gp_e(gp_t('usr_manage')) ?></summary>
				<div class="gp-row-manage-body">
				<form method="post" action="index.php?r=users" style="display:flex;gap:.4rem;flex-wrap:wrap;align-items:center">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="username" value="<?= gp_e($u['username']) ?>">
					<select class="gp-input form-select" name="role" aria-label="<?= gp_e(sprintf(gp_t('usr_role_of'), $u['username'])) ?>"<?= $self ? ' disabled' : '' ?>>
						<?php foreach ($roles as $r): ?><option value="<?= gp_e($r) ?>"<?= $r === $u['role'] ? ' selected' : '' ?>><?= gp_e(gp_users_role_label($r)) ?></option><?php endforeach; ?>
					</select>
					<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="do" value="role" aria-label="<?= gp_e(gp_t('usr_set_role') . ': ' . $u['username']) ?>"<?= $self ? ' disabled title="' . gp_e(gp_t('usr_err_self')) . '"' : '' ?>><?= gp_e(gp_t('usr_set_role')) ?></button>
				</form>
				<form method="post" action="index.php?r=users" style="display:flex;gap:.4rem;flex-wrap:wrap;align-items:center;margin-top:.4rem">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="username" value="<?= gp_e($u['username']) ?>">
					<?php if ($u['enabled']): ?>
					<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="do" value="disable" aria-label="<?= gp_e(gp_t('usr_disable') . ': ' . $u['username']) ?>"<?= $self ? ' disabled title="' . gp_e(gp_t('usr_err_self')) . '"' : '' ?>><?= gp_e(gp_t('usr_disable')) ?></button>
					<?php else: ?>
					<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="do" value="enable" aria-label="<?= gp_e(gp_t('usr_enable') . ': ' . $u['username']) ?>"><?= gp_e(gp_t('usr_enable')) ?></button>
					<?php endif; ?>
				</form>
				<form method="post" action="index.php?r=users" style="display:flex;gap:.4rem;flex-wrap:wrap;align-items:center;margin-top:.4rem">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="username" value="<?= gp_e($u['username']) ?>">
					<input class="gp-input form-control" type="password" name="password" autocomplete="new-password" minlength="<?= (int)GP_USERS_MIN_PASSWORD ?>" placeholder="<?= gp_e(gp_t('usr_new_password')) ?>" aria-label="<?= gp_e(gp_t('usr_new_password') . ': ' . $u['username']) ?>" dir="ltr">
					<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="do" value="reset" aria-label="<?= gp_e(gp_t('usr_reset') . ': ' . $u['username']) ?>"><?= gp_e(gp_t('usr_reset')) ?></button>
				</form>
				<form method="post" action="index.php?r=users" data-confirm="<?= gp_e(sprintf(gp_t('usr_delete_confirm'), $u['username'])) ?>" style="margin-top:.4rem">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="username" value="<?= gp_e($u['username']) ?>">
					<button class="gp-btn gp-btn-danger gp-btn-sm btn btn-danger btn-sm" type="submit" name="do" value="delete" aria-label="<?= gp_e(gp_t('usr_delete') . ': ' . $u['username']) ?>"<?= $self ? ' disabled title="' . gp_e(gp_t('usr_err_self')) . '"' : '' ?>><?= gp_e(gp_t('usr_delete')) ?></button>
				</form>
				</div>
				</details>
				<?= gp_msg('usr-' . gp_row_key($u['username'])) ?>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
	</div>
	<div class="card-footer"><p class="gp-help mb-0"><?= gp_e(gp_t('usr_rules_help')) ?></p></div>
</section>

<section class="gp-card card" id="users-create">
	<div class="card-header"><h2 class="gp-card-title card-title"><span><i class="bi bi-person-plus me-2 text-muted" aria-hidden="true"></i><?= gp_e(gp_t('usr_create')) ?></span></h2></div>
	<div class="card-body">
	<form method="post" action="index.php?r=users" class="gp-form gp-form-grid" data-gp-form>
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" name="username" pattern="[A-Za-z0-9._-]{3,32}" required autocomplete="off" spellcheck="false" dir="ltr" value="<?= gp_e(isset($create['username']) ? (string)$create['username'] : '') ?>">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_username'), $gp_ctl, array('tip' => 'usr_username')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-select" name="role">
				<?php foreach (array('operator', 'demo', 'admin') as $r): ?><option value="<?= gp_e($r) ?>"<?= isset($create['role']) && $create['role'] === $r ? ' selected' : '' ?>><?= gp_e(gp_users_role_label($r)) ?></option><?php endforeach; ?>
			</select>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_role'), $gp_ctl, array('tip' => 'usr_role')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="password" name="password" autocomplete="new-password" minlength="<?= (int)GP_USERS_MIN_PASSWORD ?>" required dir="ltr">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_password'), $gp_ctl, array('tip' => 'usr_password')) ?>
		<button class="gp-btn gp-btn-primary btn btn-primary" type="submit" name="do" value="create"><?= gp_e(gp_t('usr_create_btn')) ?></button>
	</form>
	<?= gp_msg('users-create') ?>
	</div>
</section>

<section class="gp-card card" id="users-unlock">
	<div class="card-header"><h2 class="gp-card-title card-title"><span><i class="bi bi-unlock me-2 text-muted" aria-hidden="true"></i><?= gp_e(gp_t('usr_unlock_title')) ?></span></h2></div>
	<div class="card-body">
	<?php $lk = isset($locks) && is_array($locks) ? $locks : null; if ($lk): $lg = $lk['global']; ?>
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle"><caption class="gp-help"><?= gp_e(gp_t('usr_locks_title')) ?><?= gp_tip('usr_locks') ?></caption><tbody>
		<tr><th scope="row"><?= gp_e(gp_t('usr_locks_global')) ?></th>
			<td class="gp-mono"><?= gp_e(gp_num((int)$lg['n']) . ' / ' . gp_num((int)$lg['limit'])) ?>
				<span class="gp-badge <?= $lg['locked'] ? 'gp-badge-bad' : 'gp-badge-on' ?> badge" data-lock-global="<?= $lg['locked'] ? '1' : '0' ?>"><?= gp_e($lg['locked'] ? sprintf(gp_t('usr_locks_global_on'), (string)(int)ceil((int)$lg['ttl'] / 60)) : gp_t('usr_locks_global_off')) ?></span></td></tr>
		<tr><th scope="row"><?= gp_e(gp_t('usr_locks_users')) ?></th><td class="gp-mono"><?= $lk['scanned'] ? gp_e(gp_num((int)$lk['users'])) : gp_e(gp_t('usr_locks_noredis')) ?></td></tr>
		<tr><th scope="row"><?= gp_e(gp_t('usr_locks_ips')) ?></th><td class="gp-mono"><?= $lk['scanned'] ? gp_e(gp_num((int)$lk['ips'])) : gp_e(gp_t('usr_locks_noredis')) ?></td></tr>
	</tbody></table></div>
	<?php endif; ?>
	<p class="gp-help"><?= gp_e(gp_t('usr_unlock_help')) ?></p>
	<form method="post" action="index.php?r=users" class="gp-form gp-form-grid">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" name="unlock_user" autocomplete="off" spellcheck="false" dir="ltr">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_unlock_user'), $gp_ctl, array('tip' => 'usr_unlock_user')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" name="unlock_ip" autocomplete="off" spellcheck="false" dir="ltr">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('usr_unlock_ip'), $gp_ctl, array('tip' => 'usr_unlock_ip')) ?>
		<label class="gp-check"><input class="form-check-input" type="checkbox" name="unlock_all" value="1"> <?= gp_e(gp_t('usr_unlock_all')) ?></label>
		<button class="gp-btn gp-btn-ghost btn btn-outline-secondary" type="submit" name="do" value="unlock"><?= gp_e(gp_t('usr_unlock_btn')) ?></button>
	</form>
	<?= gp_msg('users-unlock') ?>
	</div>
</section>
