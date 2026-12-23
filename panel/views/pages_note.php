<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Said where scrapers are shown, when product pages are not recognised (panel/insights.php): no scraper in the list then means nothing.
// In: $seen (gp_groups' 'seen', or null). The first parts of the addresses come from the requests: they go through gp_e().
if (gp_pages_recognised($seen ?? null) !== false) { return; }
?>
<div class="g-note g-warn g-pages-note" role="status" data-pages="unknown">
	<?= gp_icon('triangle-alert') ?>
	<div><b><?= gp_e(gp_t('pages_unknown_t')) ?></b>
		<p><?= gp_e(sprintf(gp_t('pages_unknown_x'), '/' . gp_product_section() . '/')) ?><?php if (!empty($seen['top'])): ?> <?= gp_e(sprintf(gp_t('pages_unknown_top'), implode(', ', $seen['top']))) ?><?php endif; ?></p>
		<p><?= gp_e(gp_t('pages_unknown_set')) ?> <code class="g-ltr">panel.product_section</code><?php if (gp_acl_allows((string)($role ?? ''), 'settings', 'POST')): ?> <a class="g-lnk" href="index.php?r=settings&amp;find=panel.product_section"><?= gp_e(gp_t('pages_unknown_go')) ?></a><?php endif; ?></p></div>
</div>
