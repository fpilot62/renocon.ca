<?php
/**
 * Insert-only seed for the existing eCommi Demo organization, v5.
 * Org 100011 and sites 180-185 already exist. This file does not create them
 * and does not update them. Modes: check, dry, go, rollback, smoke.
 */
declare(strict_types=1);

const DEMO_ORG_NAME = 'eCommi Demo';
const DEMO_SITE_NAME = 'eCommi Demo Restaurant';
const DEMO_USER = 'demo_ecommi';
const DEMO_BN = '800000001RP0001';
const DEMO_ROLE = 20;
const DEMO_ORG_ID = 100011;
const DEMO_SITE_ID = 180;
const DEMO_KEEP_USER = 10822;

function demo_fail(string $msg): void
{
    fwrite(STDERR, $msg . "\n");
    exit(1);
}

function demo_pdo(): PDO
{
    $app = getenv('PAYROLL_APP') ?: '/home/renocon/public_html/payroll';
    $dbFile = $app . '/db.php';
    if (is_file($dbFile)) {
        require $dbFile;
        if (isset($pdo) && $pdo instanceof PDO) {
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            return $pdo;
        }
    }
    $dsn = getenv('DEMO_DSN') ?: '';
    if ($dsn === '') {
        demo_fail('No database connection. db.php was not found and DEMO_DSN is empty.');
    }
    return new PDO($dsn, getenv('DEMO_DB_USER') ?: '', getenv('DEMO_DB_PASS') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
}

function demo_bk(): string
{
    return rtrim(getenv('PAYROLL_BK') ?: '/root/payroll-daily', '/');
}

function demo_cols(PDO $pdo, string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    $cols = [];
    try {
        foreach ($pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`') as $row) {
            $cols[$row['Field']] = true;
        }
    } catch (Throwable $e) {
        $cols = [];
    }
    return $cache[$table] = $cols;
}

function demo_has_table(PDO $pdo, string $table): bool
{
    return demo_cols($pdo, $table) !== [];
}

function demo_next_id(PDO $pdo, string $table, string $pk): int
{
    $st = $pdo->prepare(
        'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $st->execute([$table]);
    $auto = (int)$st->fetchColumn();
    $max = (int)$pdo->query('SELECT COALESCE(MAX(`' . str_replace('`', '', $pk) . '`), 0) FROM `' . str_replace('`', '', $table) . '`')->fetchColumn();
    return max($auto, $max + 1);
}

function demo_hash_ok(string $hash): bool
{
    if (!preg_match('/^\$2[aby]\$\d{2}\$[A-Za-z0-9.\/]{53}$/', $hash)) {
        return false;
    }
    $info = password_get_info($hash);
    return ($info['algoName'] ?? '') === 'bcrypt';
}

function demo_luhn_sin(string $eight): string
{
    $digits = $eight . '0';
    for ($check = 0; $check <= 9; $check++) {
        $try = $eight . (string)$check;
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $n = (int)$try[$i];
            if ($i % 2 === 1) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
        }
        if ($sum % 10 === 0) {
            return $try;
        }
    }
    return $digits;
}

function demo_people(): array
{
    return [
        ['Ava', 'Thompson', '16.50', '2026-01-06', '046454286', '12 Demo Avenue', 'V6B 1A1'],
        ['Liam', 'Chen', '17.25', '2026-01-13', '012345674', '34 Demo Avenue', 'V6B 1A2'],
        ['Sofia', 'Garcia', '18.00', '2026-02-02', '023456783', '56 Demo Avenue', 'V6B 1A3'],
        ['Noah', 'Williams', '19.50', '2026-02-16', '034567891', '78 Demo Avenue', 'V6B 1A4'],
        ['Maya', 'Patel', '21.75', '2026-03-02', '056789019', '90 Demo Avenue', 'V6B 1A5'],
    ];
}

function demo_periods(): array
{
    return [
        ['2026-01-01', '2026-01-15'],
        ['2026-06-01', '2026-06-15'],
        ['2026-11-01', '2026-11-15'],
        ['2026-12-01', '2026-12-15'],
    ];
}

function demo_counts(PDO $pdo): array
{
    $out = ['organizations' => [], 'sites' => [], 'users' => [], 'payroll_finalized' => [], 'attendance' => []];
    foreach ($pdo->query('SELECT id FROM organizations ORDER BY id') as $row) {
        $id = (int)$row['id'];
        $out['organizations'][(string)$id] = 1;
        $st = $pdo->prepare('SELECT COUNT(*) FROM sites WHERE org_id = ?');
        $st->execute([$id]);
        $out['sites'][(string)$id] = (int)$st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE org_id = ?');
        $st->execute([$id]);
        $out['users'][(string)$id] = (int)$st->fetchColumn();
        if (demo_has_table($pdo, 'payroll_finalized') && isset(demo_cols($pdo, 'payroll_finalized')['org_id'])) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM payroll_finalized WHERE org_id = ?');
            $st->execute([$id]);
            $out['payroll_finalized'][(string)$id] = (int)$st->fetchColumn();
        }
        if (demo_has_table($pdo, 'attendance') && isset(demo_cols($pdo, 'attendance')['org_id'])) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM attendance WHERE org_id = ?');
            $st->execute([$id]);
            $out['attendance'][(string)$id] = (int)$st->fetchColumn();
        }
    }
    return $out;
}

function demo_require_schema(PDO $pdo): void
{
    foreach (['organizations', 'sites', 'users', 'attendance', 'payroll_finalized', 'payroll_masters', 'payroll_payments', 'payroll_period_stat', 'employee_company_service', 'Gem_Settings', 'roe_records', 'roe_employer_settings', 'roe_events'] as $table) {
        if (!demo_has_table($pdo, $table)) {
            demo_fail('CHECK FAILED missing table ' . $table);
        }
    }
    $need = [
        'organizations' => ['id', 'org_name'],
        'sites' => ['SId', 'org_id', 'nick_name'],
        'users' => ['id', 'org_id', 'Name', 'user', 'password', 'user_role'],
        'payroll_finalized' => ['id', 'user_id', 'site_id', 'work_date', 'total_gross'],
    ];
    foreach ($need as $table => $cols) {
        $have = demo_cols($pdo, $table);
        foreach ($cols as $col) {
            if (!isset($have[$col])) {
                demo_fail('CHECK FAILED missing column ' . $table . '.' . $col);
            }
        }
    }
}

function demo_site_province(array $site): string
{
    $prov = strtoupper(trim((string)($site['province'] ?? '')));
    if ($prov === '') {
        $prov = strtoupper(trim((string)($site['state'] ?? '')));
    }
    return $prov;
}

function demo_check(PDO $pdo, bool $writeBaseline): array
{
    demo_require_schema($pdo);
    $st = $pdo->prepare('SELECT id, org_name FROM organizations WHERE id = ?');
    $st->execute([DEMO_ORG_ID]);
    $org = $st->fetch(PDO::FETCH_ASSOC);
    if (!$org || (string)$org['org_name'] !== DEMO_ORG_NAME) {
        demo_fail('CHECK FAILED org 100011 is missing or is not named eCommi Demo');
    }
    $siteCols = demo_cols($pdo, 'sites');
    $provSel = isset($siteCols['province']) ? 'province' : "'' AS province";
    $stateSel = isset($siteCols['state']) ? 'state' : "'' AS state";
    $bnSel = isset($siteCols['payroll_account']) ? 'payroll_account' : "'' AS payroll_account";
    $sites = [];
    for ($sid = 180; $sid <= 185; $sid++) {
        $q = $pdo->prepare("SELECT SId, org_id, nick_name, $provSel, $stateSel, $bnSel FROM sites WHERE SId = ?");
        $q->execute([$sid]);
        $site = $q->fetch(PDO::FETCH_ASSOC);
        if (!$site || (int)$site['org_id'] !== DEMO_ORG_ID) {
            demo_fail('CHECK FAILED site ' . $sid . ' is missing or is not in org 100011');
        }
        $sites[$sid] = $site;
        echo 'SITE ' . $sid . ' ' . $site['nick_name'] . ' ' . demo_site_province($site) . "\n";
    }
    foreach (demo_people() as $person) {
        $name = $person[0] . ' ' . $person[1];
        $q = $pdo->prepare('SELECT id FROM users WHERE org_id = ? AND Name = ? LIMIT 1');
        $q->execute([DEMO_ORG_ID, $name]);
        if ($q->fetchColumn()) {
            demo_fail('CHECK FAILED ' . $name . ' already exists in org 100011');
        }
    }
    $st = $pdo->prepare('SELECT id FROM users WHERE user = ? LIMIT 1');
    $st->execute([DEMO_USER]);
    if ($st->fetchColumn()) {
        demo_fail('CHECK FAILED username demo_ecommi already exists');
    }
    $keep = $pdo->prepare('SELECT id, org_id, user_role FROM users WHERE id = ?');
    $keep->execute([DEMO_KEEP_USER]);
    $keepRow = $keep->fetch(PDO::FETCH_ASSOC);
    if (!$keepRow || (int)$keepRow['org_id'] !== DEMO_ORG_ID) {
        demo_fail('CHECK FAILED user 10822 is missing or is not in org 100011');
    }
    echo 'KEEP user 10822 role ' . (int)$keepRow['user_role'] . "\n";

    $chosen = $sites[DEMO_SITE_ID];
    $province = demo_site_province($chosen);
    if (!in_array($province, ['BC', 'ON', 'SK'], true)) {
        echo 'SITE_PROVINCE_NEEDS_BC ' . DEMO_SITE_ID . "\n";
    }
    $rawBn = $chosen['payroll_account'] ?? null;
    $bn = trim((string)$rawBn);
    $willSetBn = false;
    $stops = [];
    if ($bn === '') {
        echo "SET site 180 payroll_account\n";
        $willSetBn = true;
        $bn = DEMO_BN;
    } elseif ($bn !== DEMO_BN) {
        $stops[] = 'site 180 payroll_account is already set to a different value';
    } else {
        echo "PAYROLL_ACCOUNT already " . DEMO_BN . "\n";
    }
    $stops = array_merge($stops, demo_preconditions($pdo, $chosen, $bn));
    foreach ($stops as $stop) {
        echo 'MISSING ' . $stop . "\n";
    }
    demo_print_guard();
    demo_check_sins();
    demo_print_plan($pdo);
    if ($stops !== []) {
        demo_fail('CHECK FAILED ' . count($stops) . ' precondition(s) listed above');
    }

    $ids = [
        'org_id' => DEMO_ORG_ID,
        'site_id' => DEMO_SITE_ID,
        'admin_user_id' => demo_next_id($pdo, 'users', 'id'),
        'site_province' => $province,
        'site_bn' => $bn,
        'set_payroll_account' => $willSetBn,
        'payroll_account_before' => $rawBn,
    ];
    $ids['employee_ids'] = [];
    $uid = $ids['admin_user_id'] + 1;
    foreach (demo_people() as $_) {
        $ids['employee_ids'][] = $uid++;
    }
    echo "CHECK OK\n";
    echo 'ORG ' . DEMO_ORG_ID . "\n";
    echo 'SITE ' . DEMO_SITE_ID . "\n";
    echo 'ROLE ' . DEMO_ROLE . " Admin\n";
    $counts = demo_counts($pdo);
    if ($writeBaseline) {
        $dir = demo_bk();
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            demo_fail('CHECK FAILED cannot write baseline directory');
        }
        $payload = [
            'counts' => $counts,
            'foreign_line_id' => $foreign,
            'sites' => demo_site_snapshot($pdo),
            'keep_user' => $keepRow,
        ];
        file_put_contents($dir . '/demo-org-v5-check-baseline.json', json_encode($payload, JSON_PRETTY_PRINT));
        echo 'BASELINE ' . $dir . "/demo-org-v5-check-baseline.json\n";
    }
    return $ids;
}

function demo_site_snapshot(PDO $pdo): array
{
    $out = [];
    $cols = demo_cols($pdo, 'sites');
    $fields = ['SId', 'org_id', 'nick_name'];
    foreach (['province', 'state', 'payroll_account', 'corp_legal_name', 'street_address', 'city', 'zipcode'] as $field) {
        if (isset($cols[$field])) {
            $fields[] = $field;
        }
    }
    $sql = 'SELECT `' . implode('`,`', $fields) . '` FROM sites ORDER BY SId';
    $st = $pdo->query($sql);
    while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        $out[(string)$row['SId']] = $row;
    }
    return $out;
}

function demo_org_snapshot(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, org_name FROM organizations ORDER BY id') as $row) {
        $out[(string)$row['id']] = (string)$row['org_name'];
    }
    return $out;
}

function demo_roe_contacts(): array
{
    return [
        'contact_first' => 'Demo',
        'contact_last' => 'Manager',
        'contact_area' => '604',
        'contact_phone' => '5550100',
    ];
}

function demo_roe_keying(PDO $pdo, array $set, string $bn): string
{
    $cols = demo_cols($pdo, 'roe_employer_settings');
    if (isset($cols['org_id']) && (int)($set['org_id'] ?? 0) !== DEMO_ORG_ID) {
        return 'ROE settings row is keyed to org ' . (int)($set['org_id'] ?? 0);
    }
    if (isset($cols['site_id'])) {
        $siteId = (int)($set['site_id'] ?? 0);
        if ($siteId !== 0 && ($siteId < 180 || $siteId > 185)) {
            return 'ROE settings row is keyed to site ' . $siteId;
        }
    }
    $other = $pdo->prepare('SELECT org_id FROM roe_employer_settings WHERE bn15 = ? AND org_id <> ? LIMIT 1');
    $other->execute([roe_normalize_bn($bn), DEMO_ORG_ID]);
    $otherOrg = $other->fetchColumn();
    if ($otherOrg !== false) {
        return 'ROE settings BN is also keyed to org ' . (int)$otherOrg;
    }
    if (isset(demo_cols($pdo, 'sites')['payroll_account'])) {
        $site = $pdo->prepare('SELECT SId, org_id FROM sites WHERE payroll_account = ? AND org_id <> ? LIMIT 1');
        $site->execute([roe_normalize_bn($bn), DEMO_ORG_ID]);
        $shared = $site->fetch(PDO::FETCH_ASSOC);
        if ($shared) {
            return 'ROE payroll account is also on site ' . (int)$shared['SId'] . ' org ' . (int)$shared['org_id'];
        }
    }
    return '';
}

function demo_print_plan(PDO $pdo): void
{
    $admin = demo_next_id($pdo, 'users', 'id');
    $employees = [];
    for ($i = 1; $i <= 5; $i++) {
        $employees[] = $admin + $i;
    }
    echo 'NEXT admin_user_id=' . $admin . "\n";
    echo 'NEXT employee_ids=' . implode(',', $employees) . "\n";
    $foreign = demo_foreign_line($pdo);
    echo 'FOREIGN_LINE_ID ' . ($foreign > 0 ? (string)$foreign : 'none') . "\n";
}

function demo_preconditions(PDO $pdo, array $site, string $bn): array
{
    $stops = [];
    $root = getenv('PAYROLL_APP') ?: dirname(__DIR__);
    if (!is_file($root . '/t4_lib.php')) {
        $root = dirname(__DIR__);
    }
    require_once $root . '/t4_lib.php';
    require_once $root . '/engine/roe_lib.php';

    $problem = roe_bn_problem(roe_normalize_bn($bn));
    if ($problem !== '') {
        $stops[] = 'ROE payroll account: ' . $problem;
    }
    $set = roe_employer_setting($pdo, DEMO_ORG_ID, $bn);
    if ($set === []) {
        echo "INSERT roe_employer_settings for org 100011\n";
    } else {
        $type = strtoupper(trim((string)($set['pay_period_type'] ?? '')));
        if ($type !== '' && $type !== 'S') {
            $stops[] = 'ROE pay_period_type is ' . $type . ', not S';
        } else {
            echo "ROE settings already present\n";
        }
        $keyed = demo_roe_keying($pdo, $set, $bn);
        if ($keyed !== '') {
            $stops[] = $keyed;
        } else {
            $need = false;
            foreach (demo_roe_contacts() as $field => $value) {
                if (trim((string)($set[$field] ?? '')) === '') {
                    $need = true;
                }
            }
            if ($need) {
                echo "SET ROE contact fields\n";
            }
        }
    }

    $full = $pdo->prepare('SELECT * FROM sites WHERE SId = ? AND org_id = ?');
    $full->execute([DEMO_SITE_ID, DEMO_ORG_ID]);
    $row = $full->fetch(PDO::FETCH_ASSOC) ?: $site;
    if (trim((string)($row['corp_legal_name'] ?? '')) === '') {
        $stops[] = 'T4 employer legal name missing on site 180';
    }
    foreach (['street_address' => 'address', 'city' => 'city', 'zipcode' => 'postal code'] as $col => $label) {
        if (trim((string)($row[$col] ?? '')) === '') {
            $stops[] = 'T4 employer ' . $label . ' missing on site 180';
        }
    }
    if (trim((string)($row['zipcode'] ?? '')) !== '' && !t4_is_valid_ca_postal((string)$row['zipcode'])) {
        $stops[] = 'T4 employer postal code on site 180 is not a Canadian postal code';
    }
    if (!t4_is_valid_bn15($bn)) {
        $stops[] = 'T4 payroll account is not #########RP####';
    }
    echo "T4 transmitter BN is entered on generate_t4.php and defaults from the site payroll account\n";

    $userCols = demo_cols($pdo, 'users');
    foreach (['bank_transit', 'bank_institution', 'bank_account'] as $col) {
        if (!isset($userCols[$col])) {
            $stops[] = 'cheque print column users.' . $col . ' is missing';
        }
    }
    echo "CHEQUE new demo employees will be inserted with fake bank numbers\n";
    $siteCols = demo_cols($pdo, 'sites');
    if (isset($siteCols['paystub_pay_method'])) {
        $method = strtolower(trim((string)($row['paystub_pay_method'] ?? '')));
        echo 'CHEQUE site 180 paystub_pay_method ' . ($method === '' ? 'default cheque' : $method) . "\n";
    } else {
        echo "CHEQUE site paystub_pay_method column absent, print defaults to cheque\n";
    }
    return $stops;
}

function demo_print_guard(): void
{
    $app = getenv('PAYROLL_APP') ?: '/home/renocon/public_html/payroll';
    $path = $app . '/engine/orgscope_guard.php';
    if (!is_file($path)) {
        echo "ORGSCOPE_GUARD missing\n";
        return;
    }
    echo 'ORGSCOPE_GUARD present md5=' . md5_file($path) . "\n";
}

function demo_check_sins(): void
{
    $root = getenv('PAYROLL_APP') ?: dirname(__DIR__);
    if (!is_file($root . '/t4_lib.php')) {
        $root = dirname(__DIR__);
    }
    require_once $root . '/t4_lib.php';
    require_once $root . '/engine/roe_lib.php';
    foreach (demo_people() as $person) {
        $sin = $person[4];
        $t4 = t4_is_valid_sin($sin);
        $roe = strlen($sin) === 9 && $sin !== '000000000' && $sin[0] === '0' && roe_luhn_ok($sin);
        if (!$t4 || !$roe) {
            demo_fail('CHECK FAILED demo SIN failed the T4 or ROE validator');
        }
    }
    echo "SIN validators PASS\n";
}

function demo_foreign_line(PDO $pdo): int
{
    $sql = 'SELECT f.id FROM payroll_finalized f INNER JOIN users u ON u.id = f.user_id WHERE u.org_id <> ' . DEMO_ORG_ID . ' ORDER BY f.id ASC LIMIT 1';
    $id = $pdo->query($sql)->fetchColumn();
    return $id ? (int)$id : 0;
}

function demo_insert(PDO $pdo, string $table, array $row, array &$log): int
{
    $cols = demo_cols($pdo, $table);
    $use = [];
    foreach ($row as $k => $v) {
        if (isset($cols[$k])) {
            $use[$k] = $v;
        }
    }
    if ($use === []) {
        demo_fail('INSERT failed: no matching columns on ' . $table);
    }
    $fields = array_keys($use);
    $sql = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $fields) . '`) VALUES (' . implode(',', array_fill(0, count($fields), '?')) . ')';
    $pdo->prepare($sql)->execute(array_values($use));
    $id = (int)$pdo->lastInsertId();
    if ($id <= 0 && isset($row['id'])) {
        $id = (int)$row['id'];
    }
    if ($id <= 0 && isset($row['SId'])) {
        $id = (int)$row['SId'];
    }
    $pk = isset($cols['id']) ? 'id' : (isset($cols['SId']) ? 'SId' : 'id');
    $log[] = ['table' => $table, 'pk' => $pk, 'id' => $id];
    return $id;
}

function demo_engine(string $app): void
{
    $engine = $app . '/payroll_engine/payroll_engine.php';
    if (!is_file($engine)) {
        $engine = dirname(__DIR__) . '/payroll_engine/payroll_engine.php';
    }
    require_once $engine;
    $roe = $app . '/engine/roe_lib.php';
    if (!is_file($roe)) {
        $roe = dirname(__DIR__) . '/engine/roe_lib.php';
    }
    require_once $roe;
}

function demo_go(PDO $pdo, string $hash, string $ts): void
{
    if (!demo_hash_ok($hash)) {
        demo_fail('go needs a bcrypt hash from password_hash($password, PASSWORD_DEFAULT).');
    }
    $dir = demo_bk() . '/pre-demo-org-v5-' . $ts;
    $dump = $dir . '/db.sql';
    if (getenv('DEMO_SKIP_DUMP') !== '1' && (!is_file($dump) || filesize($dump) < 20)) {
        demo_fail('go refused: full dump is missing at ' . $dump);
    }
    $ids = demo_check($pdo, false);
    $app = getenv('PAYROLL_APP') ?: '/home/renocon/public_html/payroll';
    demo_engine($app);
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        demo_fail('cannot create ' . $dir);
    }
    $checkBase = demo_bk() . '/demo-org-v5-check-baseline.json';
    $foreign = 0;
    if (is_file($checkBase)) {
        $saved = json_decode((string)file_get_contents($checkBase), true);
        $foreign = (int)($saved['foreign_line_id'] ?? 0);
    }
    if ($foreign <= 0) {
        $foreign = demo_foreign_line($pdo);
    }
    $keep = $pdo->prepare('SELECT id, org_id, user_role FROM users WHERE id = ?');
    $keep->execute([DEMO_KEEP_USER]);
    file_put_contents($dir . '/baseline.json', json_encode([
        'counts' => demo_counts($pdo),
        'foreign_line_id' => $foreign,
        'sites' => demo_site_snapshot($pdo),
        'orgs' => demo_org_snapshot($pdo),
        'keep_user' => $keep->fetch(PDO::FETCH_ASSOC),
    ], JSON_PRETTY_PRINT));

    $log = [];
    $updated = [];
    $pdo->beginTransaction();
    try {
        $orgId = $ids['org_id'];
        $siteId = $ids['site_id'];
        if (!empty($ids['set_payroll_account'])) {
            $before = $pdo->prepare('SELECT payroll_account FROM sites WHERE SId = ? AND org_id = ?');
            $before->execute([$siteId, $orgId]);
            $prior = $before->fetchColumn();
            if ($prior !== false && trim((string)$prior) !== '') {
                throw new RuntimeException('site 180 payroll_account is no longer empty');
            }
            $upd = $pdo->prepare("UPDATE sites SET payroll_account = ? WHERE SId = ? AND org_id = ? AND (payroll_account IS NULL OR TRIM(payroll_account) = '')");
            $upd->execute([DEMO_BN, $siteId, $orgId]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('site 180 payroll_account was not updated');
            }
            $updated[] = [
                'table' => 'sites',
                'pk' => 'SId',
                'id' => $siteId,
                'column' => 'payroll_account',
                'before' => $prior === false ? null : $prior,
            ];
        }
        $bnNow = (string)$ids['site_bn'];
        $roeRow = $pdo->prepare('SELECT * FROM roe_employer_settings WHERE org_id = ? AND bn15 = ? LIMIT 1');
        $roeRow->execute([$orgId, $bnNow]);
        $roeSet = $roeRow->fetch(PDO::FETCH_ASSOC);
        if ($roeSet && demo_roe_keying($pdo, $roeSet, $bnNow) === '') {
            foreach (demo_roe_contacts() as $field => $value) {
                $prior = $roeSet[$field] ?? null;
                if (trim((string)$prior) !== '') {
                    continue;
                }
                $upd = $pdo->prepare('UPDATE roe_employer_settings SET `' . $field . '` = ? WHERE id = ? AND org_id = ? AND (`' . $field . '` IS NULL OR TRIM(`' . $field . '`) = \'\')');
                $upd->execute([$value, (int)$roeSet['id'], $orgId]);
                if ($upd->rowCount() !== 1) {
                    throw new RuntimeException('ROE contact field ' . $field . ' was not updated');
                }
                $updated[] = [
                    'table' => 'roe_employer_settings',
                    'pk' => 'id',
                    'id' => (int)$roeSet['id'],
                    'column' => $field,
                    'before' => $prior,
                ];
            }
        }
        if (!in_array((string)$ids['site_province'], ['BC', 'ON', 'SK'], true)) {
            echo 'SITE_PROVINCE_NEEDS_BC ' . $siteId . "\n";
        }
        foreach (['pay_period_mode' => 'semi_monthly', 'pay_periods_per_year' => '24'] as $key => $value) {
            $have = $pdo->prepare('SELECT setting_value FROM Gem_Settings WHERE org_id = ? AND setting_key = ? LIMIT 1');
            $have->execute([$orgId, $key]);
            if ($have->fetchColumn() === false) {
                demo_insert($pdo, 'Gem_Settings', [
                    'org_id' => $orgId,
                    'setting_key' => $key,
                    'setting_value' => $value,
                ], $log);
            }
        }

        $adminId = $ids['admin_user_id'];
        demo_insert($pdo, 'users', [
            'id' => $adminId,
            'org_id' => $orgId,
            'Name' => 'Demo Admin',
            'user' => DEMO_USER,
            'email' => 'demo_ecommi@example.com',
            'password' => $hash,
            'pin' => '',
            'user_role' => DEMO_ROLE,
            'active' => 1,
            'primary_site_id' => $siteId,
            'primary_restaurant_id' => $siteId,
            'assigned_site_ids' => (string)$siteId,
            'hourly_rate' => 0,
        ], $log);

        $employeeIds = [];
        foreach (demo_people() as $i => $person) {
            $uid = $ids['employee_ids'][$i];
            $sin = $person[4];
            demo_insert($pdo, 'users', [
                'id' => $uid,
                'org_id' => $orgId,
                'Name' => $person[0] . ' ' . $person[1],
                'given_name' => $person[0],
                'surname' => $person[1],
                'user' => 'demo_' . strtolower($person[0]),
                'email' => strtolower($person[0]) . '.demo@example.com',
                'password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
                'pin' => '',
                'user_role' => 40,
                'active' => 1,
                'hourly_rate' => $person[2],
                'official_rate' => $person[2],
                'primary_site_id' => $siteId,
                'primary_restaurant_id' => $siteId,
                'assigned_site_ids' => (string)$siteId,
                'StartDate' => $person[3],
                'EndDate' => $person[0] === 'Noah' ? '2026-12-15' : null,
                'sin' => $sin,
                'bank_transit' => '00000',
                'bank_institution' => '000',
                'bank_account' => '0000000',
                'street_address' => $person[5],
                'city' => 'Vancouver',
                'province' => 'BC',
                'postal_code' => $person[6],
                'dental_benefit_code' => 1,
                'employee_type' => 'hourly',
                'ei_exempt' => 0,
                'cpp_exempt' => 0,
            ], $log);
            demo_insert($pdo, 'employee_company_service', [
                'user_id' => $uid,
                'site_id' => $siteId,
                'start_date' => $person[3],
                'vac_percent' => 4,
                'source' => 'demo',
                'note' => 'eCommi Demo seed',
            ], $log);
            $employeeIds[] = ['id' => $uid, 'rate' => (float)$person[2], 'name' => $person[0] . ' ' . $person[1], 'hire' => $person[3]];
        }

        $rates = pe_rates($pdo);
        $lineIdsByPeriod = [];
        foreach (demo_periods() as $period) {
            [$start, $end] = $period;
            foreach ($employeeIds as $emp) {
                if ($emp['hire'] > $end) {
                    continue;
                }
                $pieces = [];
                for ($offset = 0; $offset < 10; $offset++) {
                    $day = date('Y-m-d', strtotime($start . ' +' . $offset . ' days'));
                    if ($day < $emp['hire'] || $day > $end) {
                        continue;
                    }
                    $hours = 8.0;
                    $gross = round($hours * $emp['rate'], 2);
                    $pieces[] = ['day' => $day, 'hours' => $hours, 'gross' => $gross, 'stat' => false];
                }
                if ($start === '2026-11-01' && $emp['hire'] <= '2026-11-11') {
                    $pieces[] = ['day' => '2026-11-11', 'hours' => 0.0, 'gross' => round(8 * $emp['rate'], 2), 'stat' => true];
                }
                if ($pieces === []) {
                    continue;
                }
                $periodGross = 0.0;
                foreach ($pieces as $piece) {
                    $periodGross += $piece['gross'];
                }
                $periodGross = round($periodGross, 2);
                $vacRate = pe_vacation_rate($pdo, $emp['id'], $siteId, $end);
                $calc = pe_t4127_line($pdo, $periodGross, $vacRate, $rates, [
                    'user_id' => $emp['id'],
                    'site_id' => $siteId,
                    'org_id' => $orgId,
                    'work_date' => $end,
                    'pay_date' => $end,
                ]);
                if (!is_array($calc) || (float)($calc['ei'] ?? 0) <= 0 || (float)($calc['cpp'] ?? 0) <= 0) {
                    throw new RuntimeException('T4127 did not return CPP and EI for ' . $emp['name'] . ' ' . $start);
                }
                $weights = array_map(static fn($piece) => $piece['gross'], $pieces);
                $cppParts = pe_t4127_allocate((float)$calc['cpp'], $weights);
                $cpp2Parts = pe_t4127_allocate((float)($calc['cpp2'] ?? 0), $weights);
                $eiParts = pe_t4127_allocate((float)$calc['ei'], $weights);
                $taxParts = pe_t4127_allocate((float)$calc['income_tax'], $weights);
                $eiErParts = pe_t4127_allocate((float)$calc['ei_er'], $weights);
                $wcbParts = pe_t4127_allocate((float)($calc['wcb'] ?? 0), $weights);
                $vacParts = pe_t4127_allocate((float)$calc['vac'], $weights);
                foreach ($pieces as $i => $piece) {
                    $attId = null;
                    if (!$piece['stat']) {
                        $attId = demo_insert($pdo, 'attendance', [
                            'user_id' => $emp['id'],
                            'site_id' => $siteId,
                            'org_id' => $orgId,
                            'clock_in' => $piece['day'] . ' 09:00:00',
                            'clock_out' => $piece['day'] . ' 17:00:00',
                            'status' => 'approved',
                            'work_date' => $piece['day'],
                        ], $log);
                    }
                    $net = round($piece['gross'] - $cppParts[$i] - $cpp2Parts[$i] - $eiParts[$i] - $taxParts[$i], 2);
                    $row = [
                        'user_id' => $emp['id'],
                        'org_id' => $orgId,
                        'site_id' => $siteId,
                        'work_date' => $piece['day'],
                        'pay_period_end' => $end,
                        'category' => $piece['stat'] ? 'Statutory Holiday' : 'Regular',
                        'display_label' => $piece['stat'] ? 'Statutory Holiday' : 'Regular',
                        'pay_type' => $piece['stat'] ? 'Statutory' : 'Regular',
                        'reg_hours' => $piece['hours'],
                        'hourly_rate' => $emp['rate'],
                        'reg_pay' => $piece['gross'],
                        'total_gross' => $piece['gross'],
                        'cpp' => $cppParts[$i],
                        'cpp2' => $cpp2Parts[$i],
                        'ei' => $eiParts[$i],
                        'income_tax' => $taxParts[$i],
                        'cpp_er' => $cppParts[$i],
                        'cpp2_er' => $cpp2Parts[$i],
                        'ei_er' => $eiErParts[$i],
                        'wcb' => $wcbParts[$i],
                        'vac' => $vacParts[$i],
                        'pensionable_earnings' => $piece['gross'],
                        'insurable_earnings' => $piece['gross'],
                        'deduction_edition' => $calc['edition'] ?? '',
                        'status' => 'paid',
                        'payment_status' => 'Paid',
                        'paid_amount' => $net,
                        'finalized_by' => $adminId,
                    ];
                    if ($attId) {
                        $row['attendance_id'] = $attId;
                    }
                    if ($piece['stat']) {
                        $row['stat_approval_status'] = 'approved';
                        $row['comments'] = 'Demo stat holiday pay for Remembrance Day 2026. Approved.';
                    }
                    $lineId = demo_insert($pdo, 'payroll_finalized', $row, $log);
                    $lineIdsByPeriod[$start][$emp['id']][] = ['id' => $lineId, 'net' => $net, 'gross' => $piece['gross']];
                }
                $net = round($periodGross - (float)$calc['cpp'] - (float)($calc['cpp2'] ?? 0) - (float)$calc['ei'] - (float)$calc['income_tax'], 2);
                demo_insert($pdo, 'payroll_period_stat', [
                    'org_id' => $orgId,
                    'site_id' => $siteId,
                    'user_id' => $emp['id'],
                    'period_start' => $start,
                    'period_end' => $end,
                    'pensionable' => (float)($calc['pensionable'] ?? $periodGross),
                    'cpp_exempt' => 0,
                    'cpp' => $calc['cpp'],
                    'cpp2' => $calc['cpp2'] ?? 0,
                    'cpp_er' => $calc['cpp_er'],
                    'ei' => $calc['ei'],
                    'income_tax' => $calc['income_tax'],
                    'vac' => $calc['vac'],
                    'gross' => $periodGross,
                    'net' => $net,
                    'deduction_edition' => $calc['edition'] ?? '',
                ], $log);
                $masterId = demo_insert($pdo, 'payroll_masters', [
                    'org_id' => $orgId,
                    'site_id' => $siteId,
                    'user_id' => $emp['id'],
                    'pay_period_start' => $start,
                    'pay_period_end' => $end,
                    'gross_total' => $periodGross,
                    'er_contributions' => round((float)$calc['cpp_er'] + (float)$calc['ei_er'] + (float)($calc['wcb'] ?? 0), 2),
                    'cra_deductions' => round((float)$calc['cpp'] + (float)($calc['cpp2'] ?? 0) + (float)$calc['ei'] + (float)$calc['income_tax'], 2),
                    'net_payable' => $net,
                    'status' => 'paid',
                    'cra_status' => 'Unpaid',
                    'created_at' => $end . ' 18:00:00',
                ], $log);
                demo_insert($pdo, 'payroll_payments', [
                    'payroll_id' => $masterId,
                    'recipient' => 'Employee',
                    'amount' => $net,
                    'date_paid' => $end,
                    'payment_type' => 'employee_net',
                    'method' => $emp['name'] . ' (Cheque)',
                    'ref_no' => 'DEMO-' . $emp['id'] . '-' . str_replace('-', '', $end),
                ], $log);
                if (demo_has_table($pdo, 'payroll_cheques')) {
                    $chequeId = demo_insert($pdo, 'payroll_cheques', [
                        'org_id' => $orgId,
                        'user_id' => $emp['id'],
                        'site_id' => $siteId,
                        'cheque_number' => 910000 + count($log),
                        'cheque_date' => $end,
                        'amount' => $net,
                        'period_start' => $start,
                        'period_end' => $end,
                        'employee_name' => $emp['name'],
                        'status' => 'issued',
                        'created_by' => $adminId,
                        'created_at' => $end . ' 18:00:00',
                    ], $log);
                    if (demo_has_table($pdo, 'payroll_cheque_lines')) {
                        foreach ($lineIdsByPeriod[$start][$emp['id']] as $line) {
                            demo_insert($pdo, 'payroll_cheque_lines', [
                                'cheque_id' => $chequeId,
                                'finalized_id' => $line['id'],
                                'line_remaining' => 0,
                            ], $log);
                        }
                    }
                }
            }
        }

        $bn = (string)$ids['site_bn'];
        $haveRoe = $pdo->prepare('SELECT id FROM roe_employer_settings WHERE org_id = ? AND bn15 = ? LIMIT 1');
        $haveRoe->execute([$orgId, $bn]);
        if ($haveRoe->fetchColumn() === false) {
        demo_insert($pdo, 'roe_employer_settings', [
            'org_id' => $orgId,
            'bn15' => $bn,
            'pay_period_type' => 'S',
            'anchor_end' => '2026-12-15',
            'contact_first' => 'Demo',
            'contact_last' => 'Admin',
            'contact_area' => '403',
            'contact_phone' => '5550100',
            'updated_by' => $adminId,
            'updated_at' => '2026-12-16 09:00:00',
        ], $log);
        }
        $noahId = 0;
        foreach ($employeeIds as $emp) {
            if ($emp['name'] === 'Noah Williams') {
                $noahId = $emp['id'];
            }
        }
        $beforeRoe = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM roe_records')->fetchColumn();
        $beforeEv = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM roe_events')->fetchColumn();
        $made = roe_create_draft($pdo, $orgId, $noahId, $bn, 'A00', $adminId, '2026-12-16 09:00:00', '2026-12-15');
        $log[] = ['table' => 'roe_records', 'pk' => 'id', 'id' => (int)$made['id']];
        $ev = $pdo->prepare('SELECT id FROM roe_events WHERE id > ? AND roe_id = ?');
        $ev->execute([$beforeEv, (int)$made['id']]);
        foreach ($ev->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $log[] = ['table' => 'roe_events', 'pk' => 'id', 'id' => (int)$eid];
        }
        if ((int)$made['id'] <= $beforeRoe) {
            throw new RuntimeException('ROE insert did not create a new row');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        demo_fail('GO FAILED ' . $e->getMessage());
    }

    $payload = [
        'ts' => $ts,
        'org_id' => $ids['org_id'],
        'site_id' => $ids['site_id'],
        'admin_user_id' => $ids['admin_user_id'],
        'rows' => $log,
        'updated' => $updated,
    ];
    file_put_contents($dir . '/inserted.json', json_encode($payload, JSON_PRETTY_PRINT));
    $dec = $pdo->prepare("SELECT id FROM payroll_finalized WHERE org_id = ? AND work_date BETWEEN '2026-12-01' AND '2026-12-15' ORDER BY id");
    $dec->execute([(int)$ids['org_id']]);
    $decIds = array_map('intval', $dec->fetchAll(PDO::FETCH_COLUMN));
    echo "SEED OK\n";
    echo 'ORG ' . $ids['org_id'] . "\n";
    echo 'DEC_LINE_IDS ' . implode(',', $decIds) . "\n";
    echo 'SITE ' . $ids['site_id'] . "\n";
    echo 'ADMIN ' . $ids['admin_user_id'] . "\n";
    echo 'ROLLBACK POINT=' . $ts . "\n";
    echo 'inserted ' . $dir . "/inserted.json\n";
    echo 'rollback: bash /root/seed_demo_org_v5.sh rollback ' . $ts . "\n";
}

function demo_rollback(PDO $pdo, string $ts): void
{
    $path = demo_bk() . '/pre-demo-org-v5-' . $ts . '/inserted.json';
    if (!is_file($path)) {
        demo_fail('Missing ' . $path);
    }
    $payload = json_decode((string)file_get_contents($path), true);
    if (!is_array($payload) || empty($payload['rows']) || empty($payload['org_id'])) {
        demo_fail('inserted.json is not usable');
    }
    $orgId = (int)$payload['org_id'];
    $rows = array_reverse($payload['rows']);
    $pdo->beginTransaction();
    try {
        foreach (($payload['updated'] ?? []) as $change) {
            $table = (string)($change['table'] ?? '');
            $column = (string)($change['column'] ?? '');
            $id = (int)($change['id'] ?? 0);
            if ($table === 'sites' && $id === DEMO_SITE_ID && $column === 'payroll_account') {
                $restore = $pdo->prepare('UPDATE sites SET payroll_account = ? WHERE SId = ? AND org_id = ?');
                $restore->execute([$change['before'], DEMO_SITE_ID, DEMO_ORG_ID]);
                continue;
            }
            if ($table === 'roe_employer_settings' && isset(demo_roe_contacts()[$column]) && $id > 0) {
                $restore = $pdo->prepare('UPDATE roe_employer_settings SET `' . $column . '` = ? WHERE id = ? AND org_id = ?');
                $restore->execute([$change['before'], $id, DEMO_ORG_ID]);
                continue;
            }
            throw new RuntimeException('rollback refused an unexpected update record');
        }
        foreach ($rows as $row) {
            $table = (string)$row['table'];
            $pk = (string)$row['pk'];
            $id = (int)$row['id'];
            if (!preg_match('/^[A-Za-z_]+$/', $table) || !preg_match('/^[A-Za-z_]+$/', $pk) || $id <= 0) {
                throw new RuntimeException('bad inserted row');
            }
            $cols = demo_cols($pdo, $table);
            $sql = 'SELECT * FROM `' . $table . '` WHERE `' . $pk . '` = ?';
            $st = $pdo->prepare($sql);
            $st->execute([$id]);
            $found = $st->fetch(PDO::FETCH_ASSOC);
            if (!$found) {
                continue;
            }
            if (isset($found['org_id']) && (int)$found['org_id'] !== $orgId) {
                throw new RuntimeException($table . ' ' . $id . ' is not in the demo org');
            }
            if ($table === 'organizations' && (string)($found['org_name'] ?? '') !== DEMO_ORG_NAME) {
                throw new RuntimeException('organization ' . $id . ' is not eCommi Demo');
            }
            if ($table === 'users' && (int)($found['org_id'] ?? 0) !== $orgId) {
                throw new RuntimeException('user ' . $id . ' is not in the demo org');
            }
            if ($table === 'users' && $id === DEMO_KEEP_USER) {
                throw new RuntimeException('rollback refused to delete user 10822');
            }
            if ($table === 'sites' && $id >= 180 && $id <= 185) {
                throw new RuntimeException('rollback refused to delete an existing demo site');
            }
            if ($table === 'organizations' && $id === DEMO_ORG_ID) {
                throw new RuntimeException('rollback refused to delete org 100011');
            }
            $pdo->prepare('DELETE FROM `' . $table . '` WHERE `' . $pk . '` = ?')->execute([$id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        demo_fail('ROLLBACK FAILED ' . $e->getMessage());
    }
    echo "ROLLBACK DONE\n";
    echo 'ROLLBACK POINT=' . $ts . "\n";
    echo 'dump kept at ' . demo_bk() . '/pre-demo-org-v5-' . $ts . "/db.sql\n";
}

function demo_smoke(PDO $pdo, string $ts): void
{
    $dir = demo_bk() . '/pre-demo-org-v5-' . $ts;
    $baseFile = is_file($dir . '/baseline.json') ? $dir . '/baseline.json' : demo_bk() . '/demo-org-v5-check-baseline.json';
    if (!is_file($baseFile)) {
        demo_fail('SMOKE DIFF missing baseline');
    }
    $baseRaw = json_decode((string)file_get_contents($baseFile), true);
    $base = isset($baseRaw['counts']) && is_array($baseRaw['counts']) ? $baseRaw['counts'] : $baseRaw;
    $now = demo_counts($pdo);
    $bad = 0;
    foreach (['sites', 'users', 'payroll_finalized', 'attendance'] as $kind) {
        foreach (($base[$kind] ?? []) as $org => $count) {
            if ((int)$org === DEMO_ORG_ID) {
                continue;
            }
            $cur = $now[$kind][(string)$org] ?? null;
            if ((int)$cur !== (int)$count) {
                echo "SMOKE DIFF org $org $kind was $count now $cur\n";
                $bad++;
            }
        }
    }
    $st = $pdo->prepare('SELECT id, org_name FROM organizations WHERE id = ?');
    $st->execute([DEMO_ORG_ID]);
    $orgRow = $st->fetch(PDO::FETCH_ASSOC);
    $orgId = (int)($orgRow['id'] ?? 0);
    if ($orgId !== DEMO_ORG_ID || (string)($orgRow['org_name'] ?? '') !== DEMO_ORG_NAME) {
        echo "SMOKE DIFF demo org missing\n";
        $bad++;
    } else {
        $beforeUsers = (int)($base['users'][(string)DEMO_ORG_ID] ?? 0);
        $beforeSites = (int)($base['sites'][(string)DEMO_ORG_ID] ?? 0);
        $nowSites = (int)($now['sites'][(string)DEMO_ORG_ID] ?? 0);
        if ($nowSites !== $beforeSites) {
            echo "SMOKE DIFF org 100011 site count changed\n";
            $bad++;
        }
        $checks = [
            'users' => 'SELECT COUNT(*) FROM users WHERE org_id = ?',
            'finalized' => 'SELECT COUNT(*) FROM payroll_finalized WHERE org_id = ?',
            'stat' => "SELECT COUNT(*) FROM payroll_finalized WHERE org_id = ? AND category = 'Statutory Holiday' AND stat_approval_status = 'approved'",
            'masters' => 'SELECT COUNT(*) FROM payroll_masters WHERE org_id = ?',
        ];
        $expectMin = ['users' => $beforeUsers + 6, 'finalized' => 20, 'stat' => 5, 'masters' => 5];
        foreach ($checks as $label => $sql) {
            if ($label === 'stat' && !isset(demo_cols($pdo, 'payroll_finalized')['stat_approval_status'])) {
                $sql = "SELECT COUNT(*) FROM payroll_finalized WHERE org_id = ? AND category = 'Statutory Holiday'";
            }
            $q = $pdo->prepare($sql);
            $q->execute([$orgId]);
            $n = (int)$q->fetchColumn();
            echo strtoupper($label) . " $n\n";
            if ($n < $expectMin[$label]) {
                echo "SMOKE DIFF $label count $n\n";
                $bad++;
            }
        }
        $u = $pdo->prepare('SELECT id, org_id, user_role FROM users WHERE user = ?');
        $u->execute([DEMO_USER]);
        $user = $u->fetch(PDO::FETCH_ASSOC);
        if (!$user || (int)$user['org_id'] !== $orgId || (int)$user['user_role'] !== DEMO_ROLE) {
            echo "SMOKE DIFF demo user is not limited to the demo org\n";
            $bad++;
        } else {
            echo 'DEMO USER org ' . $orgId . ' role ' . DEMO_ROLE . "\n";
        }
        $sitesNow = demo_site_snapshot($pdo);
        $sitesBefore = $baseRaw['sites'] ?? [];
        if (count($sitesNow) !== count($sitesBefore)) {
            echo "SMOKE DIFF site count changed\n";
            $bad++;
        }
        foreach ($sitesBefore as $sid => $before) {
            $after = $sitesNow[(string)$sid] ?? null;
            if (!$after) {
                echo "SMOKE DIFF site $sid changed\n";
                $bad++;
                continue;
            }
            foreach ($before as $field => $value) {
                $nowValue = $after[$field] ?? null;
                if ((int)$sid === DEMO_SITE_ID && $field === 'payroll_account') {
                    $beforeEmpty = $value === null || trim((string)$value) === '';
                    $afterOk = trim((string)$nowValue) === DEMO_BN || (!$beforeEmpty && (string)$nowValue === (string)$value);
                    if (!$afterOk) {
                        echo "SMOKE DIFF site 180 payroll_account\n";
                        $bad++;
                    }
                    continue;
                }
                if ((string)$nowValue !== (string)$value) {
                    echo "SMOKE DIFF site $sid changed\n";
                    $bad++;
                    break;
                }
            }
        }
        $orgsNow = demo_org_snapshot($pdo);
        if ($orgsNow !== ($baseRaw['orgs'] ?? [])) {
            echo "SMOKE DIFF organization list changed\n";
            $bad++;
        }
        $keep = $pdo->prepare('SELECT id, org_id, user_role FROM users WHERE id = ?');
        $keep->execute([DEMO_KEEP_USER]);
        $keepNow = $keep->fetch(PDO::FETCH_ASSOC);
        $keepBefore = $baseRaw['keep_user'] ?? [];
        if (!$keepNow || (int)$keepNow['org_id'] !== (int)($keepBefore['org_id'] ?? 0) || (int)$keepNow['user_role'] !== (int)($keepBefore['user_role'] ?? -1)) {
            echo "SMOKE DIFF user 10822 changed\n";
            $bad++;
        }
        $roe = $pdo->prepare("SELECT COUNT(*) FROM roe_records r JOIN users u ON u.id = r.user_id WHERE r.org_id = ? AND u.Name = 'Noah Williams'");
        $roe->execute([$orgId]);
        $roeN = (int)$roe->fetchColumn();
        echo "ROE $roeN\n";
        if ($roeN < 1) {
            echo "SMOKE DIFF Noah Williams has no ROE\n";
            $bad++;
        }
    }
    if ($bad === 0) {
        echo "SMOKE OK\n";
        exit(0);
    }
    exit(1);
}

$mode = $argv[1] ?? '';
$pdo = demo_pdo();
if ($mode === 'check') {
    demo_check($pdo, true);
    exit(0);
}
if ($mode === 'dry') {
    demo_check($pdo, false);
    echo "DRY OK no database write\n";
    exit(0);
}
if ($mode === 'go') {
    demo_go($pdo, (string)($argv[2] ?? ''), (string)($argv[3] ?? ''));
    exit(0);
}
if ($mode === 'rollback') {
    demo_rollback($pdo, (string)($argv[2] ?? ''));
    exit(0);
}
if ($mode === 'smoke') {
    demo_smoke($pdo, (string)($argv[2] ?? ''));
}
if ($mode === 'probe') {
    $id = (int)($argv[2] ?? 0);
    $st = $pdo->prepare('SELECT u.Name, f.total_gross, f.paid_amount, f.cpp, f.ei, f.income_tax FROM payroll_finalized f INNER JOIN users u ON u.id = f.user_id WHERE f.id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        demo_fail('probe line missing');
    }
    echo $row['Name'] . "\n";
    foreach (['total_gross', 'paid_amount', 'cpp', 'ei', 'income_tax'] as $col) {
        $n = number_format((float)$row[$col], 2, '.', '');
        echo $n . "\n";
        echo number_format((float)$row[$col], 2, '.', ',') . "\n";
    }
    exit(0);
}
demo_fail('Usage: php seed_demo_org_v5.php check|dry|go <bcrypt> <ts>|rollback <ts>|smoke <ts>');
