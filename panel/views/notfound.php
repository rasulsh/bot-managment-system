<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// An address that is not a page of the panel (ui-audit NAV-11): HTTP 404 for every signed-in role, as the error page.
$gp_err = array(404, gp_t('notfound_title'), gp_t('notfound_text'), 'circle-alert');
require __DIR__ . '/error_page.php';
