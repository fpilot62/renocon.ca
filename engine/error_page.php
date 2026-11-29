<?php
/**
 * Styled error page. Uses the normal menu when a session and database
 * are already available, and a self-contained page otherwise.
 * This function sets the HTTP status and stops the request.
 */
function render_error_page(string $title, string $message, int $httpCode = 403): void
{
    if (!headers_sent()) {
        http_response_code($httpCode);
        header('Content-Type: text/html; charset=UTF-8');
    }
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $menu = '';
    $pdo = $GLOBALS['pdo'] ?? null;
    $sessionReady = session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id']);
    if ($sessionReady && $pdo instanceof PDO) {
        try {
            if (!function_exists('generateMenu')) {
                $gen = __DIR__ . '/menu_generator.php';
                if (is_file($gen)) {
                    require_once $gen;
                }
            }
            if (function_exists('generateMenu')) {
                $menu = (string)generateMenu($pdo);
            }
        } catch (Throwable $e) {
            $menu = '';
        }
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . $safeTitle . '</title>';
    echo '<style>';
    echo 'body{margin:0;background:#f1f5f9;color:#0f172a;font-family:system-ui,-apple-system,Segoe UI,sans-serif}';
    echo '.err-wrap{max-width:640px;margin:48px auto;padding:0 16px}';
    echo '.err-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:28px 24px}';
    echo '.err-card h1{margin:0 0 12px;font-size:22px}';
    echo '.err-card p{margin:0 0 20px;font-size:16px}';
    echo '.err-actions{display:flex;gap:10px;flex-wrap:wrap}';
    echo '.err-actions a,.err-actions button{border:0;border-radius:8px;padding:10px 16px;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none}';
    echo '.err-back{background:#e2e8f0;color:#0f172a}';
    echo '.err-home{background:#0f172a;color:#fff}';
    echo '</style></head><body>';
    echo $menu;
    echo '<main class="err-wrap"><div class="err-card">';
    echo '<h1>' . $safeTitle . '</h1>';
    echo '<p><strong>' . $safeMessage . '</strong></p>';
    echo '<div class="err-actions">';
    echo '<button type="button" class="err-back" onclick="history.back()">Back</button>';
    echo '<a class="err-home" href="/manager_dashboard.php">Home</a>';
    echo '</div></div></main></body></html>';
    exit;
}
