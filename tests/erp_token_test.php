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

$sso = file_get_contents(__DIR__ . '/../erp_sso.php');
check('time off requests are on the ERP allow-list', strpos($sso, '"/timeoff_requests.php"') !== false);
check('submit time off is on the ERP allow-list', strpos($sso, '"/submit_timeoff.php"') !== false);
$endpoint = file_get_contents(__DIR__ . '/../api/erp_token.php');
check('the endpoint does not log the token', strpos($endpoint, 'error_log') === false);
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
