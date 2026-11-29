<?php
/** Path: /engine/update_shift_time.php */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once '../db.php';
require_once __DIR__ . '/attendance_integrity_lib.php';
require_once __DIR__ . '/attendance_audit_lib.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $granted = false;
    if (function_exists('sip_menu_page_granted') || is_file(__DIR__ . '/MENU_MIN_ROLE.php')) {
        if (!function_exists('sip_menu_page_granted')) {
            require_once __DIR__ . '/MENU_MIN_ROLE.php';
        }
        $saveLevel = (int)($_SESSION['user_level'] ?? $_SESSION['user_role'] ?? 99);
        $granted = sip_menu_page_granted($pdo, $saveLevel, 'edit_shift.php')
            || sip_menu_page_granted($pdo, $saveLevel, 'staff_audit.php');
    }
    if (empty($_SESSION['user_id']) || !$granted) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access Denied.']);
        exit;
    }
    $id = $_POST['id'];
    $in = $_POST['clock_in'];
    $out = $_POST['clock_out'];
    if (!att_shifts_sites_allowed($pdo, (int)($_SESSION['user_level'] ?? 99), (int)($_SESSION['org_id'] ?? 0), (int)($_SESSION['user_id'] ?? 0), [(int)$id])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access Denied.']);
        exit;
    }

    try {
        $aaId = (int)$id;
        $aaBefore = aa_snapshot($pdo, $aaId);
        $stmt = $pdo->prepare("UPDATE attendance SET clock_in = ?, clock_out = ? WHERE id = ?");
        $stmt->execute([$in, $out, $id]);
        aa_log($pdo, 'update', $aaId, $aaBefore, null, 'Update shift time');
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}