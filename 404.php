<?php
/**
 * Styled 404 for the payroll docroot. ErrorDocument and the missing-file
 * rewrite both land here. The status stays 404.
 */
http_response_code(404);
require_once __DIR__ . '/engine/error_page.php';

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}
if (!empty($_SESSION['user_id']) && !isset($GLOBALS['pdo']) && is_file(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

render_error_page('Page not found', 'File not found.', 404);
