<?php
/**
 * Mobile login JSON shared with api/erp_token.php.
 * api/login.php is left unchanged so its bytes stay the same.
 * This builds the same keys, in the same order, with auth supplied by the caller.
 */
declare(strict_types=1);

function payroll_mobile_login_response(PDO $pdo, array $user, string $auth, string $activityEvent, string $activityWho): array {
    $extra = $pdo->prepare("SELECT hourly_rate, transit_rate, official_rate, primary_site_id, assigned_site_ids FROM users WHERE id = ? LIMIT 1");
    $extra->execute([(int)$user['id']]);
    $row = $extra->fetch(PDO::FETCH_ASSOC) ?: [];
    $user = array_merge($user, $row);

    $uid = (int)$user['id'];
    $org_id = (int)$user['org_id'];
    $user_lvl = (int)$user['user_role'];
    $assigned = $user['assigned_site_ids'] ?? '';

    if ($user_lvl <= 10) {
        $site_stmt = $pdo->query("SELECT Sid, nick_name, Timezone, target_lat, target_lng, geo_radius_meters FROM sites ORDER BY nick_name ASC");
    } else {
        $clean_ids = preg_replace('/[^0-9,]/', '', $assigned);
        if (!empty($clean_ids)) {
            $sql = "SELECT Sid, nick_name, Timezone, target_lat, target_lng, geo_radius_meters FROM sites WHERE org_id = ? AND Sid IN ($clean_ids) ORDER BY nick_name ASC";
        } else {
            $sql = "SELECT Sid, nick_name, Timezone, target_lat, target_lng, geo_radius_meters FROM sites WHERE org_id = ? ORDER BY nick_name ASC";
        }
        $site_stmt = $pdo->prepare($sql);
        $site_stmt->execute([$org_id]);
    }
    $sites = $site_stmt->fetchAll(PDO::FETCH_ASSOC);

    if (function_exists('app_activity_log')) {
        app_activity_log($pdo, 'crewpulse', $activityEvent, $uid, $user['Name'] ?? '', $activityWho, 'app');
    }

    $token = jwt_encode([
        'user_id' => $uid,
        'org_id' => $org_id,
        'name' => $user['Name'],
        'role' => $user_lvl,
        'auth' => $auth,
    ]);

    return [
        'success' => true,
        'token' => $token,
        'user' => [
            'id' => $uid,
            'name' => $user['Name'],
            'role' => $user_lvl,
            'org_id' => $org_id,
            'hourly_rate' => (float)$user['hourly_rate'],
            'transit_rate' => (float)$user['transit_rate'],
            'official_rate' => (float)$user['official_rate'],
            'primary_site_id' => (int)$user['primary_site_id'],
            'auth' => $auth,
        ],
        'auth' => $auth,
        'sites' => $sites,
    ];
}
