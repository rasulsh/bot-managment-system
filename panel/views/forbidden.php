<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<?= gp_page_header(gp_t('forbidden_title'), array('sub' => gp_t('forbidden_text'))) ?>
<p><?= gp_button(gp_t('nav_dashboard'), 'secondary', array('href' => 'index.php?r=dashboard')) ?></p>
