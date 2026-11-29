<?php
/**
 * Menu Manager grants shift edit and Staff Audit. Store scope still applies.
 * Run: php tests/supervisor_shift_menu_test.php
 */
require_once __DIR__ . '/../engine/MENU_MIN_ROLE.php';
require_once __DIR__ . '/../engine/attendance_integrity_lib.php';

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

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE menu_manager (MenuID INTEGER PRIMARY KEY, LinkURL TEXT, UserRole INT, IsActive INT)');
$pdo->exec("INSERT INTO menu_manager (LinkURL, UserRole, IsActive) VALUES ('/edit_shift.php', 30, 1)");
$pdo->exec("INSERT INTO menu_manager (LinkURL, UserRole, IsActive) VALUES ('staff_audit.php', 30, 1)");
$pdo->exec("INSERT INTO menu_manager (LinkURL, UserRole, IsActive) VALUES ('manual_attendance.php', 25, 1)");
$pdo->exec('CREATE TABLE sites (SId INT, org_id INT, nick_name TEXT, status TEXT)');
$pdo->exec("INSERT INTO sites (SId, org_id, nick_name, status) VALUES (23, 2, 'Harvey', 'Active')");
$pdo->exec("INSERT INTO sites (SId, org_id, nick_name, status) VALUES (6, 2, 'Penticton', 'Active')");
$pdo->exec("INSERT INTO sites (SId, org_id, nick_name, status) VALUES (99, 4, 'Other', 'Active')");
$pdo->exec("INSERT INTO sites (SId, org_id, nick_name, status) VALUES (19, 2, 'Vernon', 'Inactive')");
$pdo->exec('CREATE TABLE users (id INT, assigned_site_ids TEXT)');
$pdo->exec("INSERT INTO users (id, assigned_site_ids) VALUES (7, '23')");
$pdo->exec("INSERT INTO users (id, assigned_site_ids) VALUES (8, '')");
$pdo->exec('CREATE TABLE attendance (id INT, site_id INT)');
$pdo->exec('INSERT INTO attendance (id, site_id) VALUES (1, 23)');
$pdo->exec('INSERT INTO attendance (id, site_id) VALUES (2, 6)');

check('an admin is allowed without a menu row', sip_menu_page_granted($pdo, 20, 'edit_shift.php'));
check('a supervisor sees a page granted at Min. Role 30', sip_menu_page_granted($pdo, 30, 'edit_shift.php'));
check('a site manager sees a supervisor grant', sip_menu_page_granted($pdo, 25, 'staff_audit.php'));
check('staff do not see a supervisor grant', sip_menu_page_granted($pdo, 40, 'edit_shift.php') === false);
check('add-shift stays at site manager when that is the grant', sip_menu_page_granted($pdo, 30, 'manual_attendance.php') === false && sip_menu_page_granted($pdo, 25, 'manual_attendance.php'));

$_SESSION['assigned_site_ids'] = '23';
check('assigned Harvey is allowed', att_shift_site_allowed($pdo, 30, 2, 7, 23));
check('another store in the same org is refused', att_shift_site_allowed($pdo, 30, 2, 7, 6) === false);
check('a store in another org is refused', att_shift_site_allowed($pdo, 30, 2, 7, 99) === false);
check('an admin is not limited to assigned stores', att_shift_site_allowed($pdo, 20, 2, 7, 6));

$_SESSION['assigned_site_ids'] = '';
check('an empty assignment allows an active store in the org', att_shift_site_allowed($pdo, 30, 2, 8, 6));
check('an empty assignment refuses an inactive store', att_shift_site_allowed($pdo, 30, 2, 8, 19) === false);
check('saving a Harvey shift is allowed and Penticton is not', att_shifts_sites_allowed($pdo, 30, 2, 7, [1]) && att_shifts_sites_allowed($pdo, 30, 2, 7, [2]) === false);

$edit = file_get_contents(__DIR__ . '/../edit_shift.php');
$audit = file_get_contents(__DIR__ . '/../staff_audit.php');
check('edit shift uses the menu grant', strpos($edit, "att_require_menu_page(\$pdo, 'edit_shift.php'") !== false && strpos($edit, 'Admin privileges required') === false);
check('staff audit uses the menu grant', strpos($audit, "att_require_menu_page(\$pdo, 'staff_audit.php'") !== false && strpos($audit, 'payroll_require_admin') === false);

if ($fail > 0) {
    echo $fail . " failed\n";
    exit(1);
}
echo "all passed\n";
