<?php
/**
 * Website login lands admins on the clock-in view and everyone else on the clock.
 * Run: php tests/login_landing_test.php
 */
require_once __DIR__ . '/../engine/login_auth_lib.php';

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

foreach ([1, 10, 20] as $role) {
    $url = sip_website_login_url(['user_role' => $role]);
    check("role $role opens the clock-in view", $url === 'staff_audit.php');
}
foreach ([25, 30, 35, 40, 1000] as $role) {
    $url = sip_website_login_url(['user_role' => $role]);
    check("role $role opens the clock-in screen", $url === 'kiosk.php');
}
check('a missing role is not treated as admin', sip_website_login_url([]) === 'kiosk.php');
check('an explicit staff audit next is kept', sip_safe_login_next('staff_audit.php') === 'staff_audit.php');
check('a query on a real page is kept', sip_safe_login_next('kiosk.php?policy=reason') === 'kiosk.php?policy=reason');
check('an off-site next is refused', sip_safe_login_next('https://evil.example/kiosk.php') === null);
check('a login next is refused', sip_safe_login_next('login.php') === null);
check('a path escape is refused', sip_safe_login_next('../db.php') === null);

$login = file_get_contents(__DIR__ . '/../login.php');
$kiosk = file_get_contents(__DIR__ . '/../login_kiosk.php');
check('website login uses the role rule', strpos($login, 'sip_website_login_url($user)') !== false);
check('kiosk terminal login still uses the org landing', strpos($kiosk, 'sip_post_login_url($pdo, $user)') !== false);

foreach (['login.php', 'engine/login_auth_lib.php', 'login_kiosk.php'] as $rel) {
    exec('php -l ' . escapeshellarg(dirname(__DIR__) . '/' . $rel) . ' 2>&1', $out, $code);
    check("$rel parses", $code === 0);
    $out = [];
}

if ($fail > 0) {
    echo $fail . " failed\n";
    exit(1);
}
echo "all passed\n";
