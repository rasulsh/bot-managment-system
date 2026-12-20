<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// An address that is not a page of the panel (ui-audit NAV-11): HTTP 404 for every signed-in role, as the Metis error page.
$gp_err = array(404, gp_t('notfound_title'), gp_t('notfound_text'), 'bi-exclamation-circle');
require __DIR__ . '/error_page.php';
