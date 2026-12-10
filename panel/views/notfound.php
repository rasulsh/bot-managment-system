<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// An address that is not a page of the panel (ui-audit NAV-11): HTTP 404, inside the layout, for every signed-in role.
?>
<?= gp_page_header(gp_t('notfound_title'), array('sub' => gp_t('notfound_text'))) ?>
<?= gp_empty_state(gp_t('notfound_title'), '', gp_button(gp_t('nav_dashboard'), 'primary', array('href' => 'index.php?r=dashboard'))) ?>
