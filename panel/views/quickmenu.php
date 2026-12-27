<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The "Block / allow" menu as a page of its own: what its button opens without JavaScript (panel/quickmenu.php). $menu: the menu, $back: where it came from.
?>
<div class="g-stack">
<div class="g-title"><h1><?= gp_e(gp_t('dash_qa_actions')) ?></h1></div>
<section class="g-card g-sec g-qm-page"><div class="g-body"><?= $menu ?></div></section>
<p><a class="g-lnk" href="<?= gp_e($back !== '' ? $back : 'index.php?r=overrides') ?>"><?= gp_e(gp_t('back')) ?></a></p>
</div>
