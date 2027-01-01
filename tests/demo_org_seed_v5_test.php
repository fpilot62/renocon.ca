<?php
/**
 * Throwaway seed of eCommi Demo. Does not touch production.
 *   php tests/demo_org_seed_test.php
 */
$dsn = getenv('DEMO_DSN') ?: 'mysql:host=127.0.0.1;dbname=payroll_demo_throwaway;charset=utf8mb4';
$user = getenv('DEMO_DB_USER') ?: 'payrolltest';
$pass = getenv('DEMO_DB_PASS') ?: 'payrolltest';
try {
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    echo "skip  no local MySQL (" . $e->getMessage() . ")\n";
    exit(0);
}

$fail = 0;
function check(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? 'ok  ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
}

$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (['roe_events','roe_records','roe_employer_settings','payroll_cheque_lines','payroll_cheques','payroll_payments','payroll_masters','payroll_period_stat','payroll_finalized','attendance','employee_company_service','Gem_Settings','users','sites','organizations','payroll_settings'] as $t) {
    $pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

$pdo->exec("CREATE TABLE organizations (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_name VARCHAR(120) NOT NULL,
  max_users INT NOT NULL DEFAULT 10,
  max_sites INT NOT NULL DEFAULT 5,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  vacation_payout_mode VARCHAR(32) NOT NULL DEFAULT 'accrue',
  withhold_income_tax TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE sites (
  SId INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_id INT NOT NULL,
  nick_name VARCHAR(120) NOT NULL,
  corp_legal_name VARCHAR(160) NULL,
  payroll_account VARCHAR(32) NULL,
  street_address VARCHAR(160) NULL,
  city VARCHAR(80) NULL,
  province VARCHAR(32) NULL,
  state VARCHAR(32) NULL,
  zipcode VARCHAR(16) NULL,
  status VARCHAR(20) NULL,
  Timezone VARCHAR(64) NULL,
  timezone_id VARCHAR(64) NULL,
  country VARCHAR(8) NULL,
  module VARCHAR(32) NULL,
  wsib_percent DECIMAL(8,4) NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE users (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_id INT NOT NULL,
  Name VARCHAR(120) NOT NULL,
  given_name VARCHAR(80) NULL,
  surname VARCHAR(80) NULL,
  user VARCHAR(80) NULL,
  email VARCHAR(120) NULL,
  password VARCHAR(255) NULL,
  pin VARCHAR(32) NULL,
  user_role INT NOT NULL DEFAULT 40,
  active TINYINT NOT NULL DEFAULT 1,
  hourly_rate DECIMAL(10,2) NULL,
  official_rate DECIMAL(10,2) NULL,
  primary_site_id INT NULL,
  primary_restaurant_id INT NULL,
  assigned_site_ids VARCHAR(80) NULL,
  StartDate DATE NULL,
  EndDate DATE NULL,
  sin VARCHAR(16) NULL,
  street_address VARCHAR(160) NULL,
  city VARCHAR(80) NULL,
  province VARCHAR(8) NULL,
  postal_code VARCHAR(16) NULL,
  bank_transit VARCHAR(16) NULL,
  bank_institution VARCHAR(8) NULL,
  bank_account VARCHAR(32) NULL,
  dental_benefit_code INT NULL,
  employee_type VARCHAR(32) NOT NULL DEFAULT 'hourly',
  ei_exempt TINYINT NOT NULL DEFAULT 0,
  cpp_exempt TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE Gem_Settings (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_id INT NOT NULL,
  setting_key VARCHAR(80) NOT NULL,
  setting_value VARCHAR(80) NOT NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE employee_company_service (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  site_id INT NOT NULL,
  start_date DATE NULL,
  vac_percent DECIMAL(6,2) NULL,
  source VARCHAR(32) NULL,
  note VARCHAR(120) NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE attendance (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  site_id INT NOT NULL,
  org_id INT NOT NULL,
  clock_in DATETIME NULL,
  clock_out DATETIME NULL,
  status VARCHAR(32) NULL,
  work_date DATE NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE payroll_finalized (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  attendance_id INT NULL,
  user_id INT NOT NULL,
  org_id INT NOT NULL,
  site_id INT NOT NULL,
  work_date DATE NOT NULL,
  pay_period_end DATE NULL,
  category VARCHAR(40) NULL,
  display_label VARCHAR(80) NULL,
  pay_type VARCHAR(40) NULL,
  reg_hours DECIMAL(8,2) NULL,
  hourly_rate DECIMAL(10,2) NULL,
  reg_pay DECIMAL(12,2) NULL,
  total_gross DECIMAL(12,2) NOT NULL DEFAULT 0,
  cpp DECIMAL(12,2) NOT NULL DEFAULT 0,
  cpp2 DECIMAL(12,2) NOT NULL DEFAULT 0,
  ei DECIMAL(12,2) NOT NULL DEFAULT 0,
  income_tax DECIMAL(12,2) NOT NULL DEFAULT 0,
  cpp_er DECIMAL(12,2) NOT NULL DEFAULT 0,
  cpp2_er DECIMAL(12,2) NOT NULL DEFAULT 0,
  ei_er DECIMAL(12,2) NOT NULL DEFAULT 0,
  wcb DECIMAL(12,2) NOT NULL DEFAULT 0,
  vac DECIMAL(12,2) NOT NULL DEFAULT 0,
  pensionable_earnings DECIMAL(12,2) NULL,
  insurable_earnings DECIMAL(12,2) NULL,
  deduction_edition VARCHAR(80) NULL,
  status VARCHAR(32) NULL,
  payment_status VARCHAR(32) NULL,
  paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  stat_approval_status VARCHAR(20) NULL,
  finalized_by INT NULL,
  comments VARCHAR(255) NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE payroll_period_stat (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_id INT NOT NULL,
  site_id INT NOT NULL,
  user_id INT NOT NULL,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  pensionable DECIMAL(12,2) NOT NULL DEFAULT 0,
  cpp_exempt DECIMAL(12,2) NOT NULL DEFAULT 0,
  cpp DECIMAL(12,2) NOT NULL DEFAULT 0,
  cpp2 DECIMAL(12,2) NOT NULL DEFAULT 0,
  cpp_er DECIMAL(12,2) NOT NULL DEFAULT 0,
  ei DECIMAL(12,2) NOT NULL DEFAULT 0,
  income_tax DECIMAL(12,2) NOT NULL DEFAULT 0,
  vac DECIMAL(12,2) NOT NULL DEFAULT 0,
  gross DECIMAL(12,2) NOT NULL DEFAULT 0,
  net DECIMAL(12,2) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_period (user_id, site_id, period_start, period_end)
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE payroll_masters (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_id INT NOT NULL,
  site_id INT NOT NULL,
  user_id INT NOT NULL,
  pay_period_start DATE NULL,
  pay_period_end DATE NULL,
  gross_total DECIMAL(12,2) NULL,
  er_contributions DECIMAL(12,2) NULL,
  cra_deductions DECIMAL(12,2) NULL,
  net_payable DECIMAL(12,2) NULL,
  status VARCHAR(32) NULL,
  cra_status VARCHAR(32) NULL,
  created_at DATETIME NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE payroll_payments (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  payroll_id INT NOT NULL,
  recipient VARCHAR(40) NULL,
  amount DECIMAL(12,2) NULL,
  date_paid DATE NULL,
  payment_type VARCHAR(40) NULL,
  method VARCHAR(80) NULL,
  ref_no VARCHAR(80) NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE payroll_cheques (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_id INT NOT NULL,
  user_id INT NOT NULL,
  site_id INT NOT NULL DEFAULT 0,
  cheque_number INT NOT NULL,
  cheque_date DATE NOT NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  period_start DATE NULL,
  period_end DATE NULL,
  employee_name VARCHAR(160) NOT NULL DEFAULT '',
  status VARCHAR(16) NOT NULL DEFAULT 'issued',
  created_by INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  UNIQUE KEY org_cheque (org_id, cheque_number)
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE payroll_cheque_lines (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  cheque_id INT NOT NULL,
  finalized_id INT NOT NULL,
  line_remaining DECIMAL(12,2) NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE payroll_settings (
  id INT NOT NULL PRIMARY KEY,
  cpp_rate DECIMAL(10,4) NOT NULL,
  ei_rate DECIMAL(10,4) NOT NULL,
  fed_tax_rate DECIMAL(10,4) NOT NULL,
  wcb_rate DECIMAL(10,4) NOT NULL,
  ei_employer_factor DECIMAL(10,4) NOT NULL
) ENGINE=InnoDB");
$pdo->exec("INSERT INTO payroll_settings VALUES (1, 0.0595, 0.0163, 0.15, 0.02, 1.4)");
$pdo->exec("CREATE TABLE roe_employer_settings (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_id INT NOT NULL,
  bn15 VARCHAR(20) NOT NULL,
  pay_period_type VARCHAR(4) NULL,
  anchor_end DATE NULL,
  contact_first VARCHAR(40) NULL,
  contact_last VARCHAR(40) NULL,
  contact_area VARCHAR(8) NULL,
  contact_phone VARCHAR(16) NULL,
  contact_ext VARCHAR(8) NULL,
  updated_by INT NULL,
  updated_at DATETIME NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE roe_records (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  org_id INT NOT NULL,
  user_id INT NOT NULL,
  bn15 VARCHAR(20) NULL,
  payroll_ref VARCHAR(40) NULL,
  pay_period_type VARCHAR(4) NULL,
  anchor_end DATE NULL,
  first_day_worked DATE NULL,
  last_day_paid DATE NULL,
  final_pp_end DATE NULL,
  occupation VARCHAR(40) NULL,
  reason_code VARCHAR(8) NULL,
  recall_code VARCHAR(4) NULL,
  recall_date DATE NULL,
  insurable_hours DECIMAL(10,2) NULL,
  hours_exact DECIMAL(10,4) NULL,
  periods_json MEDIUMTEXT NULL,
  vacation_json MEDIUMTEXT NULL,
  stat_holidays_json MEDIUMTEXT NULL,
  other_monies_json MEDIUMTEXT NULL,
  block17_in_lines TEXT NULL,
  comments TEXT NULL,
  contact_first VARCHAR(40) NULL,
  contact_last VARCHAR(40) NULL,
  contact_area VARCHAR(8) NULL,
  contact_phone VARCHAR(16) NULL,
  contact_ext VARCHAR(8) NULL,
  language VARCHAR(4) NULL,
  emp_first VARCHAR(40) NULL,
  emp_middle VARCHAR(8) NULL,
  emp_last VARCHAR(40) NULL,
  emp_addr1 VARCHAR(80) NULL,
  emp_addr2 VARCHAR(80) NULL,
  emp_addr3 VARCHAR(80) NULL,
  emp_postal VARCHAR(16) NULL,
  status VARCHAR(20) NULL,
  serial_number VARCHAR(40) NULL,
  amended_serial VARCHAR(40) NULL,
  amends_roe_id INT NULL,
  warnings_json TEXT NULL,
  generated_at DATETIME NULL,
  created_by INT NULL,
  created_at DATETIME NULL,
  updated_by INT NULL,
  updated_at DATETIME NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE roe_events (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  roe_id INT NOT NULL,
  org_id INT NOT NULL,
  actor_id INT NULL,
  action VARCHAR(40) NULL,
  detail VARCHAR(1000) NULL,
  created_at DATETIME NULL
) ENGINE=InnoDB");

$pdo->exec("INSERT INTO organizations (id, org_name) VALUES (2, 'Existing Co')");
$pdo->exec("INSERT INTO sites (SId, org_id, nick_name, province) VALUES (6, 2, 'Existing Site', 'BC')");
$pdo->exec("INSERT INTO users (id, org_id, Name, user, user_role, active) VALUES (50, 2, 'Existing Person', 'existing_person', 40, 1)");
$pdo->exec("INSERT INTO payroll_finalized (user_id, org_id, site_id, work_date, total_gross) VALUES (50, 2, 6, '2026-01-02', 100)");
$pdo->exec("INSERT INTO attendance (user_id, site_id, org_id, clock_in, status) VALUES (50, 6, 2, '2026-01-02 09:00:00', 'approved')");
$pdo->exec("INSERT INTO organizations (id, org_name) VALUES (100011, 'eCommi Demo')");
$siteNames = [180 => '1. Downtown', 181 => '2. Midtown', 182 => '3. Eastside', 183 => '4. Westside', 184 => '5. Harbour', 185 => '6. Lakeside'];
foreach ($siteNames as $sid => $name) {
    $account = $sid === 180 ? null : '800000001RP0001';
    $pdo->prepare("INSERT INTO sites (SId, org_id, nick_name, province, state, payroll_account, corp_legal_name, street_address, city, zipcode) VALUES (?, 100011, ?, 'BC', 'BC', ?, 'eCommi Demo Ltd.', '100 Demo Street', 'Vancouver', 'V6B 0A1')")
        ->execute([$sid, $name, $account]);
}
$pdo->exec("INSERT INTO users (id, org_id, Name, user, user_role, active) VALUES (10822, 100011, 'ERP Demo', 'erp_demo', 25, 1)");
$pdo->exec("INSERT INTO roe_employer_settings (org_id, bn15, pay_period_type, contact_first, contact_last, contact_area, contact_phone) VALUES (100011, '800000001RP0001', 'S', NULL, '', NULL, '')");

$bk = sys_get_temp_dir() . '/demo-org-test-' . getmypid();
mkdir($bk, 0700, true);
$env = 'DEMO_DSN=' . escapeshellarg($dsn)
    . ' DEMO_DB_USER=' . escapeshellarg($user)
    . ' DEMO_DB_PASS=' . escapeshellarg($pass)
    . ' PAYROLL_APP=' . escapeshellarg(dirname(__DIR__))
    . ' PAYROLL_BK=' . escapeshellarg($bk)
    . ' DEMO_SKIP_DUMP=1 DEMO_ALLOW_NONROOT=1';
$seed = dirname(__DIR__) . '/ops/seed_demo_org_v5.php';

function run_seed(string $env, string $seed, string $args): array
{
    exec($env . ' php ' . escapeshellarg($seed) . ' ' . $args . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
}

[$code, $out] = run_seed($env, $seed, 'check');
check('check accepts the existing demo org', $code === 0 && strpos($out, 'CHECK OK') !== false);
check('check prints each demo site', strpos($out, 'SITE 180 1. Downtown BC') !== false && strpos($out, 'SITE 185 6. Lakeside BC') !== false);
check('check says it will set the empty payroll account', strpos($out, 'SET site 180 payroll_account') !== false);
check('check says it will set the empty ROE contact fields', strpos($out, 'SET ROE contact fields') !== false);
check('check confirms the demo SINs', strpos($out, 'SIN validators PASS') !== false);
check('check prints only the foreign line id', strpos($out, 'FOREIGN_LINE_ID 1') !== false);
check('a BC site does not ask for a province change', strpos($out, 'SITE_PROVINCE_NEEDS_BC') === false);
check('check does not add a second demo org', (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE org_name='eCommi Demo'")->fetchColumn() === 1);

[$code, $out] = run_seed($env, $seed, 'go not-a-hash 20260101-000000');
check('go rejects a plaintext password', $code !== 0 && strpos($out, 'bcrypt') !== false);

$hash = password_hash('demo-test-only', PASSWORD_DEFAULT);
$ts = '20260101-120000';
mkdir($bk . '/pre-demo-org-v5-' . $ts, 0700, true);
[$code, $out] = run_seed($env, $seed, 'go ' . escapeshellarg($hash) . ' ' . $ts);
check('go seeds the demo org', $code === 0 && strpos($out, 'SEED OK') !== false);
if ($code !== 0) {
    echo $out . "\n";
}

$orgId = (int)$pdo->query("SELECT id FROM organizations WHERE id=100011 AND org_name='eCommi Demo'")->fetchColumn();
check('existing org 2 still has one user', (int)$pdo->query('SELECT COUNT(*) FROM users WHERE org_id=2')->fetchColumn() === 1);
check('existing finalized row is unchanged', (float)$pdo->query('SELECT total_gross FROM payroll_finalized WHERE org_id=2')->fetchColumn() === 100.0);
check('demo org gained the five employees and the admin', $orgId === 100011 && (int)$pdo->query('SELECT COUNT(*) FROM users WHERE org_id=100011')->fetchColumn() === 7);
check('user 10822 is unchanged', (int)$pdo->query('SELECT user_role FROM users WHERE id=10822 AND org_id=100011')->fetchColumn() === 25);
check('site 180 is still Downtown', (string)$pdo->query("SELECT nick_name FROM sites WHERE SId=180")->fetchColumn() === '1. Downtown');
$demo = $pdo->query("SELECT org_id, user_role, password FROM users WHERE user='demo_ecommi'")->fetch(PDO::FETCH_ASSOC);
check('demo login is role 20 on the demo org only', $demo && (int)$demo['org_id'] === $orgId && (int)$demo['user_role'] === 20 && password_verify('demo-test-only', (string)$demo['password']));
$tax = (float)$pdo->query('SELECT COALESCE(SUM(income_tax),0) FROM payroll_finalized WHERE org_id=' . (int)$orgId)->fetchColumn();
$cpp = (float)$pdo->query('SELECT COALESCE(SUM(cpp),0) FROM payroll_finalized WHERE org_id=' . (int)$orgId)->fetchColumn();
check('seeded lines store CPP and income tax', $cpp > 0 && $tax > 0);
check('November stat lines are approved', (int)$pdo->query("SELECT COUNT(*) FROM payroll_finalized WHERE org_id=" . (int)$orgId . " AND category='Statutory Holiday' AND stat_approval_status='approved'")->fetchColumn() === 5);
check('Noah has an ROE', (int)$pdo->query("SELECT COUNT(*) FROM roe_records r JOIN users u ON u.id=r.user_id WHERE u.Name='Noah Williams' AND r.reason_code='A00'")->fetchColumn() === 1);
check('inserted ids were recorded', is_file($bk . '/pre-demo-org-v5-' . $ts . '/inserted.json'));
check('the chosen site stayed in BC', (string)$pdo->query('SELECT province FROM sites WHERE SId=180')->fetchColumn() === 'BC');
check('site 180 received the fake payroll account', (string)$pdo->query('SELECT payroll_account FROM sites WHERE SId=180')->fetchColumn() === '800000001RP0001');
check('site 181 payroll account was not changed', (string)$pdo->query('SELECT payroll_account FROM sites WHERE SId=181')->fetchColumn() === '800000001RP0001');
check('ROE contact fields were filled', (string)$pdo->query("SELECT contact_first FROM roe_employer_settings WHERE org_id=100011")->fetchColumn() === 'Demo' && (string)$pdo->query("SELECT contact_phone FROM roe_employer_settings WHERE org_id=100011")->fetchColumn() === '5550100');
$sin = (string)$pdo->query("SELECT sin FROM users WHERE Name='Ava Thompson'")->fetchColumn();
check('Ava uses the CRA sample SIN', $sin === '046454286');

[$code, $out] = run_seed($env, $seed, 'smoke ' . $ts);
check('smoke passes', $code === 0 && strpos($out, 'SMOKE OK') !== false);
if ($code !== 0) {
    echo $out . "\n";
}

[$code, $out] = run_seed($env, $seed, 'check');
check('check stops when a demo employee already exists', $code !== 0 && strpos($out, 'already exists') !== false);

[$code, $out] = run_seed($env, $seed, 'rollback ' . $ts);
check('rollback removes only the rows this seed inserted', $code === 0 && (int)$pdo->query('SELECT COUNT(*) FROM users WHERE org_id=100011')->fetchColumn() === 1);
check('rollback leaves org 100011, its sites, and user 10822', (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE id=100011 AND org_name='eCommi Demo'")->fetchColumn() === 1 && (int)$pdo->query('SELECT COUNT(*) FROM sites WHERE org_id=100011')->fetchColumn() === 6 && (int)$pdo->query('SELECT user_role FROM users WHERE id=10822')->fetchColumn() === 25);
check('rollback restores the empty payroll account', $pdo->query('SELECT payroll_account FROM sites WHERE SId=180')->fetchColumn() === null);
check('rollback restores the empty ROE contact fields', $pdo->query("SELECT contact_first FROM roe_employer_settings WHERE org_id=100011")->fetchColumn() === null && (string)$pdo->query("SELECT contact_last FROM roe_employer_settings WHERE org_id=100011")->fetchColumn() === '');
check('rollback leaves the existing org alone', (int)$pdo->query('SELECT COUNT(*) FROM users WHERE org_id=2')->fetchColumn() === 1 && (int)$pdo->query('SELECT COUNT(*) FROM payroll_finalized WHERE org_id=2')->fetchColumn() === 1);
check('rollback leaves the dump path unused in this throwaway run', !is_file($bk . '/pre-demo-org-v5-' . $ts . '/db.sql'));
$pdo->exec("UPDATE sites SET province='AB', state='AB' WHERE SId=180");
[$code, $out] = run_seed($env, $seed, 'dry');
check('a non-BC site prints SITE_PROVINCE_NEEDS_BC and does not stop', $code === 0 && strpos($out, 'SITE_PROVINCE_NEEDS_BC 180') !== false);
check('dry does not change the site province', (string)$pdo->query('SELECT province FROM sites WHERE SId=180')->fetchColumn() === 'AB');
$pdo->exec("UPDATE sites SET payroll_account='123456789RP0001' WHERE SId=180");
[$code, $out] = run_seed($env, $seed, 'dry');
check('check stops when site 180 already has a different payroll account', $code !== 0 && strpos($out, 'different value') !== false);
check('a failed check still prints the foreign line id', strpos($out, 'FOREIGN_LINE_ID 1') !== false && strpos($out, 'NEXT admin_user_id=') !== false);

if ($fail > 0) {
    echo $fail . " failed\n";
    exit(1);
}
echo "all passed\n";
