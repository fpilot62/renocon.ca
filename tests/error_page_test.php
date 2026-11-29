<?php
/**
 * Styled error pages keep the same words and status codes.
 * Run: php tests/error_page_test.php
 */
$fail = 0;
function check(string $label, bool $cond): void
{
    global $fail;
    if ($cond) {
        echo "ok  $label\n";
        return;
    }
    echo "FAIL $label\n";
    $fail++;
}

$root = dirname(__DIR__);
foreach (['engine/error_page.php', '404.php', 'attendance_audit.php', 'edit_shift.php', 'staff_audit.php', 'engine/attendance_integrity_lib.php'] as $rel) {
    exec('php -l ' . escapeshellarg($root . '/' . $rel) . ' 2>&1', $out, $code);
    check("$rel parses", $code === 0);
    $out = [];
}

$edit = file_get_contents($root . '/edit_shift.php');
$audit = file_get_contents($root . '/staff_audit.php');
$lib = file_get_contents($root . '/engine/attendance_integrity_lib.php');
$missing = file_get_contents($root . '/404.php');
check('edit shift denials use the error page', strpos($edit, "render_error_page('Access Denied', 'Access Denied.', 403)") !== false && strpos($edit, "die('Access Denied.')") === false);
check('edit shift keeps the not-found wording', strpos($edit, "render_error_page('Shift Not Found', 'Shift Not Found', 200)") !== false);
check('staff audit denials use the error page', strpos($audit, "render_error_page('Access Denied', 'Access Denied.', 403)") !== false && strpos($audit, "die('Access Denied.')") === false);
check('staff audit keeps the migration wording', strpos($audit, 'Run migrations/20261110_attendance_soft_delete.sql before deleting attendance.') !== false && strpos($audit, 'render_error_page(') !== false);
check('menu grant keeps 401 and 403', strpos($lib, "render_error_page('Access Denied', 'Access Denied.', 401)") !== false && strpos($lib, "render_error_page('Access Denied', 'Access Denied.', 403)") !== false && strpos($lib, "exit('Access Denied.')") === false);
check('json denials stay json', strpos($lib, "json_encode(['success' => false, 'status' => 'error', 'error' => 'Access Denied.'])") !== false);
check('404 uses the helper', strpos($missing, "render_error_page('Page not found', 'File not found.', 404)") !== false);
check('404.php itself sends status 404', strpos($missing, 'http_response_code(404)') !== false);

$selfie = file_get_contents($root . '/audit_selfie.php');
exec('php -l ' . escapeshellarg($root . '/audit_selfie.php') . ' 2>&1', $out, $code);
check('audit_selfie.php parses', $code === 0);
check('selfie denial is an image, not text', strpos($selfie, "echo 'Access Denied.'") === false && strpos($selfie, 'sa_selfie_blank') !== false);
check('selfie uses the staff-audit menu grant and store scope', strpos($selfie, "sip_menu_page_granted(\$pdo, \$level, 'staff_audit.php')") !== false && strpos($selfie, 'att_shift_site_allowed') !== false);
check('admins and superadmins are not store-limited', strpos($selfie, 'if ($level > 20)') !== false);
check('a missing user_level can come from user_role', strpos($selfie, "\$_SESSION['user_role']") !== false);
$closeAt = strpos($audit, 'session_write_close');
$docAt = strpos($audit, '<!DOCTYPE html>');
check('staff audit saves the session before html', $closeAt !== false && $docAt !== false && $closeAt < $docAt);
check('staff audit copies user_role into user_level', strpos($audit, "\$_SESSION['user_level'] = (int)\$_SESSION['user_role']") !== false);

$runner = $root . '/tests/error_page_run.php';
file_put_contents($runner, <<<'PHP'
<?php
require $argv[1];
session_start();
$_SESSION['user_id'] = 5;
$pdo = new PDO('sqlite::memory:');
render_error_page('Access Denied', 'Access Denied.', 403);
PHP);
exec('php ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/engine/error_page.php') . ' 2>&1', $html, $runCode);
$body = implode("\n", $html);
unlink($runner);
check('styled page shows the message in bold', $runCode === 0 && strpos($body, '<strong>Access Denied.</strong>') !== false);
check('styled page has Back and Home', strpos($body, '>Back</button>') !== false && strpos($body, 'href="/manager_dashboard.php">Home</a>') !== false);
check('a broken menu still shows the card', strpos($body, 'err-card') !== false && strpos($body, 'Fatal') === false);

if ($fail > 0) {
    echo $fail . " failed\n";
    exit(1);
}
echo "all passed\n";
