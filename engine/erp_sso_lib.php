<?php
/**
 * Shared ERP sign-in token check. Layout matches erp/sso_token.py.
 * The browser hop (erp_sso.php) requires aud "payroll".
 * The mobile exchange (api/erp_token.php) requires aud "payroll_api".
 */
declare(strict_types=1);

function sso_b64(string $text): string {
    $pad = strlen($text) % 4;
    if ($pad) {
        $text .= str_repeat("=", 4 - $pad);
    }
    $raw = base64_decode(strtr($text, "-_", "+/"), true);
    return $raw === false ? "" : $raw;
}

function sso_secret(): string {
    $env = getenv("ERP_SSO_SECRET");
    if (is_string($env) && trim($env) !== "") {
        return trim($env);
    }
    $path = "/home/renocon/apps/erp/data/sso.key";
    if (!is_readable($path)) {
        return "";
    }
    return trim((string) file_get_contents($path));
}

function sso_verify(string $token, string $key, string $audience = "payroll"): ?array {
    if ($key === "" || $audience === "" || strpos($token, ".") === false) {
        return null;
    }
    [$bodyB64, $sigB64] = explode(".", $token, 2);
    $body = sso_b64($bodyB64);
    $sig = sso_b64($sigB64);
    if ($body === "" || $sig === "") {
        return null;
    }
    $expected = hash_hmac("sha256", $body, $key, true);
    if (strlen($sig) !== strlen($expected) || !hash_equals($expected, $sig)) {
        return null;
    }
    $values = explode("\n", $body);
    $fields = ["aud", "exp", "jti", "username", "books_org_id", "payroll_org_id", "payroll_user_id", "erp_person_id", "next"];
    if (count($values) !== count($fields)) {
        return null;
    }
    $payload = array_combine($fields, $values);
    if ($payload["aud"] !== $audience || (int) $payload["exp"] < time()) {
        return null;
    }
    return $payload;
}

function sso_api_lifetime_ok(array $payload, int $now = 0, int $maxAhead = 90): bool {
    if ($now <= 0) {
        $now = time();
    }
    $exp = (int) ($payload["exp"] ?? 0);
    return $exp >= $now && $exp <= ($now + $maxAhead);
}

function sso_allowed_paths(): array {
    return [
        "/sip/active/modules/scheduling/scheduler_view.php",
        "/daily_report_view.php",
        "/food_cost_view.php",
        "/paid_out_report.php",
        "/inventory/index.php",
        "/inventory/manage_items.php",
        "/inventory/add_invoice.php",
        "/inventory/usage.php",
        "/inventory/physical_count.php",
        "/inventory/inventory_report.php",
        "/payroll_master_ledger.php",
        "/staff_audit.php",
        "/manual_pay_entry.php",
        "/vacation_service_admin.php",
        "/generate_stat_shifts.php",
        "/payroll_cra_payments.php",
        "/generate_t4.php",
        "/bulk_importer.php",
        "/export_quickbooks.php",
        "/employee_hub.php",
        "/timeoff_requests.php",
        "/submit_timeoff.php",
    ];
}

function sso_safe_path(string $path, string $root = "/home/renocon/public_html/payroll"): bool {
    if ($path === "" || $path[0] !== "/") {
        return false;
    }
    if (strncmp($path, "//", 2) === 0 || strpbrk($path, "\\\r\n") !== false) {
        return false;
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) === 1 || strpos($path, "..") !== false) {
        return false;
    }
    $plain = explode("?", explode("#", $path, 2)[0], 2)[0];
    $base = strtolower(basename($plain));
    if (preg_match('/^undo_finalization.*\.php$/', $base) === 1) {
        return false;
    }
    $full = $root . $plain;
    if (is_file($full)) {
        $head = (string) file_get_contents($full, false, null, 0, 4000);
        if (strpos($head, "osg_cli_only(") !== false) {
            return false;
        }
    }
    return true;
}

function sso_manifest_paths(?string $raw = null): array {
    if ($raw === null) {
        $ctx = stream_context_create(["http" => ["timeout" => 3, "ignore_errors" => true]]);
        $fetched = @file_get_contents("https://payroll.ecommi.com/erp_menu.php", false, $ctx);
        $raw = is_string($fetched) ? $fetched : "";
    }
    $blob = json_decode($raw, true);
    $paths = [];
    if (!is_array($blob)) {
        return $paths;
    }
    foreach ($blob["groups"] ?? [] as $group) {
        foreach ($group["links"] ?? [] as $link) {
            $path = (string) ($link["path"] ?? "");
            if (sso_safe_path($path)) {
                $paths[$path] = true;
            }
        }
    }
    return $paths;
}

function sso_next_open(string $next, ?array $manifest = null): bool {
    if (!sso_safe_path($next)) {
        return false;
    }
    $allowed = sso_allowed_paths();
    if ($manifest === null) {
        $manifest = sso_manifest_paths();
    }
    $plainNext = explode("?", explode("#", $next, 2)[0], 2)[0];
    return in_array($next, $allowed, true)
        || isset($manifest[$next])
        || in_array($plainNext, $allowed, true)
        || isset($manifest[$plainNext]);
}

function sso_role_next(string $next, int $role): string {
    if ($role >= 30) {
        return "/sip/active/modules/scheduling/scheduler_view.php";
    }
    return $next;
}

function sso_consume(string $jti, string $path = "/home/renocon/apps/erp/data/erp.db"): bool {
    if ($jti === "" || !is_file($path)) {
        return false;
    }
    $db = new SQLite3($path);
    $db->busyTimeout(5000);
    $db->exec("BEGIN IMMEDIATE");
    $stmt = $db->prepare("SELECT exp, used FROM sso_nonce WHERE jti = :jti");
    $stmt->bindValue(":jti", $jti, SQLITE3_TEXT);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row || (int) $row["used"] === 1 || (int) $row["exp"] < time()) {
        $db->exec("ROLLBACK");
        $db->close();
        return false;
    }
    $update = $db->prepare("UPDATE sso_nonce SET used = 1 WHERE jti = :jti AND used = 0");
    $update->bindValue(":jti", $jti, SQLITE3_TEXT);
    $update->execute();
    $changed = $db->changes();
    if ($changed !== 1) {
        $db->exec("ROLLBACK");
        $db->close();
        return false;
    }
    $db->exec("COMMIT");
    $db->close();
    return true;
}
