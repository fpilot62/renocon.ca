<?php
/**
 * ERP payroll-token exchange. No live database and no secrets.
 * Run: php tests/erp_token_test.php
 */
require_once __DIR__ . '/../engine/erp_sso_lib.php';
require_once __DIR__ . '/../api/jwt_helper.php';
require_once __DIR__ . '/../api/payroll_login_response.php';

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

function erp_test_token(string $key, array $fields): string
{
    $body = implode("\n", $fields);
    $sig = hash_hmac('sha256', $body, $key, true);
    $b64 = static function (string $raw): string {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    };
    return $b64($body) . '.' . $b64($sig);
}

$key = 'test-signing-key';
$now = time();
$fields = [
    'payroll_api',
    (string)($now + 60),
    'nonce12345678',
    'ada@example.com',
    '0',
    '4',
    '10540',
    '9',
    '/staff_audit.php',
];
$token = erp_test_token($key, $fields);
$payload = sso_verify($token, $key, 'payroll_api');
check('a payroll_api token verifies', is_array($payload) && $payload['payroll_user_id'] === '10540' && $payload['aud'] === 'payroll_api');
check('the browser audience is refused', sso_verify($token, $key, 'payroll') === null);
check('a browser token still verifies for the browser hop', sso_verify(erp_test_token($key, array_replace($fields, [0 => 'payroll'])), $key) !== null);
check('a bad signature is refused', sso_verify($token . 'x', $key, 'payroll_api') === null);
$expired = $fields;
$expired[1] = (string)($now - 5);
check('an expired token is refused', sso_verify(erp_test_token($key, $expired), $key, 'payroll_api') === null);
check('a 60 second token is inside the window', sso_api_lifetime_ok(['exp' => $now + 60], $now));
check('a long-lived token is refused', sso_api_lifetime_ok(['exp' => $now + 3600], $now) === false);

$dbPath = tempnam(sys_get_temp_dir(), 'erpnonce');
$lite = new SQLite3($dbPath);
$lite->exec('CREATE TABLE sso_nonce (jti TEXT PRIMARY KEY, exp INTEGER, used INTEGER)');
$lite->exec("INSERT INTO sso_nonce (jti, exp, used) VALUES ('nonce12345678', " . ($now + 60) . ", 0)");
$lite->close();
check('the first use is accepted', sso_consume('nonce12345678', $dbPath));
check('the second use is refused', sso_consume('nonce12345678', $dbPath) === false);
unlink($dbPath);

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, Name TEXT, org_id INTEGER, user_role INTEGER, assigned_site_ids TEXT, hourly_rate REAL, transit_rate REAL, official_rate REAL, primary_site_id INTEGER, active INTEGER)');
$pdo->exec('CREATE TABLE sites (Sid INTEGER, nick_name TEXT, Timezone TEXT, target_lat REAL, target_lng REAL, geo_radius_meters INTEGER, org_id INTEGER)');
$pdo->exec("INSERT INTO users (id, Name, org_id, user_role, assigned_site_ids, hourly_rate, transit_rate, official_rate, primary_site_id, active) VALUES (10540, 'Ada Admin', 4, 20, '6', 17.95, 0, 17.95, 6, 1)");
$pdo->exec("INSERT INTO sites (Sid, nick_name, Timezone, target_lat, target_lng, geo_radius_meters, org_id) VALUES (6, 'Penticton', 'America/Vancouver', 1, 2, 100, 4)");
$built = payroll_mobile_login_response($pdo, [
    'id' => 10540,
    'Name' => 'Ada Admin',
    'org_id' => 4,
    'user_role' => 20,
    'assigned_site_ids' => '6',
], 'password', 'login_erp', 'ada@example.com');
$json = json_encode($built);
$decoded = json_decode($json, true);
check('the response has the login keys', isset($decoded['success'], $decoded['token'], $decoded['user'], $decoded['auth'], $decoded['sites']) && $decoded['success'] === true && $decoded['auth'] === 'password');
check('the user object matches login.php', $decoded['user']['id'] === 10540 && $decoded['user']['role'] === 20 && $decoded['user']['org_id'] === 4 && $decoded['user']['auth'] === 'password' && $decoded['user']['primary_site_id'] === 6);
check('sites are included', isset($decoded['sites'][0]['nick_name']) && $decoded['sites'][0]['nick_name'] === 'Penticton');
$claims = jwt_decode($decoded['token']);
check('the payroll jwt says password, not pin', is_array($claims) && $claims['auth'] === 'password' && (int)$claims['user_id'] === 10540);

check('time off requests stay allowed', in_array('/timeoff_requests.php', sso_allowed_paths(), true) && sso_next_open('/timeoff_requests.php', []));
check('submit time off stays allowed', in_array('/submit_timeoff.php', sso_allowed_paths(), true) && sso_next_open('/submit_timeoff.php', []));
check('a listed page stays open', sso_next_open('/staff_audit.php', []));
check('a query on a listed page stays open', sso_next_open('/staff_audit.php?week=1', []));
check('a protocol-relative path is rejected', sso_safe_path('//payroll.renocon.ca/staff_audit.php') === false);
check('a backslash is rejected', sso_safe_path("/a\\b") === false);
check('a newline is rejected', sso_safe_path("/a\nb") === false);
check('a scheme is rejected', sso_safe_path('http://payroll.renocon.ca/staff_audit.php') === false);
check('a javascript scheme is rejected', sso_safe_path('javascript:alert(1)') === false);
check('a dot-dot path is rejected', sso_safe_path('/staff_audit.php/../../etc/passwd') === false);
check('undo_finalization is rejected', sso_safe_path('/undo_finalization.php') === false);
check('an undo_finalization prefix is rejected', sso_safe_path('/undo_finalization_now.php') === false);
check('a nested undo_finalization file is rejected', sso_safe_path('/reports/Undo_Finalization.php') === false);
check('undo_finalization is not an open next', sso_next_open('/undo_finalization.php', []) === false);

$safeRoot = sys_get_temp_dir() . '/sso_safe_' . getmypid();
mkdir($safeRoot);
file_put_contents($safeRoot . '/cli_tool.php', "<?php\nosg_cli_only();\n");
file_put_contents($safeRoot . '/page.php', "<?php\necho 'ok';\n");
check('an osg_cli_only file is rejected', sso_safe_path('/cli_tool.php', $safeRoot) === false);
check('a normal file is allowed by the safe-path check', sso_safe_path('/page.php', $safeRoot));
unlink($safeRoot . '/cli_tool.php');
unlink($safeRoot . '/page.php');
rmdir($safeRoot);

$menu = json_encode([
    'groups' => [[
        'links' => [
            ['path' => '/from_menu.php'],
            ['path' => '//evil.example/x'],
            ['path' => '/undo_finalization.php'],
            ['path' => '/nested/../secret.php'],
            ['path' => '/from_menu.php?tab=1'],
        ],
    ]],
]);
$manifest = sso_manifest_paths($menu);
check('the manifest keeps a safe path', isset($manifest['/from_menu.php']));
check('the manifest drops a protocol-relative path', !isset($manifest['//evil.example/x']));
check('the manifest drops undo_finalization', !isset($manifest['/undo_finalization.php']));
check('the manifest drops a dot-dot path', !isset($manifest['/nested/../secret.php']));
check('a menu path is open', sso_next_open('/from_menu.php', $manifest));
check('a menu path with a query is open', sso_next_open('/from_menu.php?tab=1', $manifest));
check('an unlisted path stays closed', sso_next_open('/not_listed.php', $manifest) === false);
check('an empty manifest document adds nothing', sso_manifest_paths('') === []);
check('staff land on the scheduler', sso_role_next('/staff_audit.php', 30) === '/sip/active/modules/scheduling/scheduler_view.php');
check('an admin keeps the signed page', sso_role_next('/staff_audit.php', 20) === '/staff_audit.php');
check('the scheduler path is open', sso_next_open(sso_role_next('/staff_audit.php', 40), []));

$sso = file_get_contents(__DIR__ . '/../erp_sso.php');
check('the browser hop uses the shared next gate', strpos($sso, 'sso_next_open($next)') !== false);
$endpoint = file_get_contents(__DIR__ . '/../api/erp_token.php');
$gateAt = strpos($endpoint, 'sso_next_open');
$consumeAt = strpos($endpoint, 'sso_consume');
check('the endpoint does not log the token', strpos($endpoint, 'error_log') === false);
check('the token exchange gates next before consuming it', $gateAt !== false && $consumeAt !== false && $gateAt < $consumeAt);
check('a passed next is returned', strpos($endpoint, "\$response['next']") !== false);
check('login.php was not switched to the helper', strpos(file_get_contents(__DIR__ . '/../api/login.php'), 'payroll_mobile_login_response') === false);

foreach (['api/erp_token.php', 'api/payroll_login_response.php', 'engine/erp_sso_lib.php', 'erp_sso.php', 'api/login.php'] as $rel) {
    exec('php -l ' . escapeshellarg(dirname(__DIR__) . '/' . $rel) . ' 2>&1', $out, $code);
    check("$rel parses", $code === 0);
    $out = [];
}

if ($fail > 0) {
    echo $fail . " failed\n";
    exit(1);
}
echo "all passed\n";
