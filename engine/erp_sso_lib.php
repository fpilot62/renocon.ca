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
