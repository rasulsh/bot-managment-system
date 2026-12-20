<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// A page or an action this role may not use: HTTP 403, as the Metis error page.
$gp_err = array(403, gp_t('forbidden_title'), gp_t('forbidden_text'), 'bi-shield-lock');
require __DIR__ . '/error_page.php';
