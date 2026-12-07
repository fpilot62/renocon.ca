<?php
/**
 * Path: /api/erp_token.php
 * POST { "token": "<erp sso token>" }
 * Exchanges a 60-second single-use ERP token (aud payroll_api) for a payroll JWT.
 * The JSON shape matches api/login.php. This file does not accept a PIN or password.
 */
declare(strict_types=1);

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../engine/erp_sso_lib.php';
require_once __DIR__ . '/jwt_helper.php';
require_once __DIR__ . '/payroll_login_response.php';
require_once __DIR__ . '/../app_activity_lib.php';
require_once __DIR__ . '/../db.php';

function erp_token_fail(int $code, string $error): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $error]);
    exit;
}

function erp_token_rate_ok(string $ip): bool {
    $max = 30;
    $window = 60;
    $dir = sys_get_temp_dir() . '/payroll_erp_token_rl';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return false;
    }
    $file = $dir . '/' . hash('sha256', $ip);
    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        return false;
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return false;
    }
    $raw = stream_get_contents($fh);
    $now = time();
    $times = [];
    foreach (explode(',', (string)$raw) as $part) {
        $t = (int)$part;
        if ($t > $now - $window) {
            $times[] = $t;
        }
    }
    if (count($times) >= $max) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return false;
    }
    $times[] = $now;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, implode(',', $times));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return true;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    erp_token_fail(405, 'POST required');
}

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
if ($ip === '' || !erp_token_rate_ok($ip)) {
    erp_token_fail(429, 'Too many attempts');
}

$rawBody = file_get_contents('php://input');
$body = is_string($rawBody) ? json_decode($rawBody, true) : null;
if (!is_array($body) || !isset($body['token']) || !is_string($body['token'])) {
    erp_token_fail(400, 'Token required');
}
$token = $body['token'];
if ($token === '' || strlen($token) > 4096 || substr_count($token, '.') !== 1) {
    erp_token_fail(400, 'Token required');
}

$key = sso_secret();
if ($key === '') {
    erp_token_fail(500, 'Sign-in is not configured');
}

$payload = sso_verify($token, $key, 'payroll_api');
if ($payload === null || !sso_api_lifetime_ok($payload)) {
    erp_token_fail(401, 'Token is not valid');
}

$jti = (string)$payload['jti'];
if ($jti === '' || strlen($jti) > 128 || !preg_match('/^[A-Za-z0-9_-]+$/', $jti)) {
    erp_token_fail(401, 'Token is not valid');
}
$next = (string)($payload['next'] ?? '');
if (!sso_next_open($next)) {
    erp_token_fail(403, 'That page is not open from ERP.');
}
if (!sso_consume($jti)) {
    erp_token_fail(401, 'Token was already used');
}

$payrollUserId = (int)$payload['payroll_user_id'];
$payrollOrgId = (int)$payload['payroll_org_id'];
if ($payrollUserId <= 0 || $payrollOrgId <= 0) {
    erp_token_fail(403, 'No payroll access');
}

try {
    $stmt = $pdo->prepare('SELECT id, Name, org_id, user_role, assigned_site_ids, primary_site_id, active FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$payrollUserId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    erp_token_fail(500, 'Database error');
}

if (!$user || (int)$user['active'] !== 1) {
    erp_token_fail(403, 'No payroll access');
}
if ((int)$user['org_id'] !== $payrollOrgId) {
    erp_token_fail(403, 'No payroll access');
}

$who = trim((string)$payload['username']);
if ($who === $token || strlen($who) > 150 || strpos($who, "\n") !== false) {
    $who = '';
}

try {
    $response = payroll_mobile_login_response($pdo, $user, 'password', 'login_erp', $who);
} catch (PDOException $e) {
    erp_token_fail(500, 'Database error');
}

$next = sso_role_next($next, (int)$user['user_role']);
if (!sso_safe_path($next)) {
    erp_token_fail(403, 'That page is not open from ERP.');
}
$response['next'] = $next;

echo json_encode($response);
