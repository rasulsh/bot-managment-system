<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// One case of the Overview list ($c from gp_cases). The text may carry a browser or network name from the requests: gp_e().
?>
<a class="g-cs" href="index.php?r=dashboard&amp;view=cases&amp;case=<?= gp_u($c['id']) ?>" data-case="<?= gp_e($c['id']) ?>"><span class="g-ic g-<?= gp_e($c['tone']) ?>"><?= gp_icon($c['icon']) ?></span>
	<span><b><?= gp_e($c['title']) ?></b><small title="<?= gp_e($c['text']) ?>"><?= gp_e($c['text']) ?></small></span><?= gp_icon('chevron-right') ?></a>
