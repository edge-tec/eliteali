<?php
/**
 * EdgeCash Phase 6 — Enterprise Pro Ultra Automated Test Suite
 *
 * Uses isolated SQLite `:memory:` database & temp upload directory (zero production impact).
 * Run on server: php tests/test_enterprise_pro_ultra.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
require_once $root . '/core/migrations/v20261204_01_enterprise_pro_ultra.php';
require_once $root . '/core/services/DeliveryQueueService.php';
require_once $root . '/core/services/KycComplianceService.php';
require_once $root . '/core/services/AdminRbacService.php';
require_once $root . '/core/services/DomainHealthService.php';
require_once $root . '/core/services/ReconciliationService.php';
require_once $root . '/core/services/SmartlinkOptimizerService.php';
require_once $root . '/core/services/ExecutiveDigestService.php';

// Minimal setting() shim for testing KYC global gate & holdback policies
$GLOBALS['_test_settings'] = [
    'site_name'                => 'EdgeCash Enterprise',
    'kyc_required_for_payout'  => '0',
    'default_payout_hold_days' => '0',
];
if (!function_exists('setting')) {
    function setting(string $key, string $default = ''): string {
        return (string)($GLOBALS['_test_settings'][$key] ?? $default);
    }
}

$passed = 0;
$failed = 0;
function assert_eq($actual, $expected, string $label): void {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label} — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
    }
}
function assert_true(bool $cond, string $label): void {
    assert_eq($cond, true, $label);
}

// ── Setup isolated SQLite :memory: DB ──
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Core schema stubs matching production tables
$pdo->exec("
    CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT,
        email TEXT,
        role TEXT DEFAULT 'affiliate',
        status TEXT DEFAULT 'active',
        balance REAL DEFAULT 0
    );
    CREATE TABLE clicks (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        click_id TEXT,
        offer_id INTEGER,
        affiliate_id INTEGER,
        is_unique INTEGER DEFAULT 1,
        created_at TEXT
    );
    CREATE TABLE conversions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        click_id TEXT,
        transaction_id TEXT,
        offer_id INTEGER,
        affiliate_id INTEGER,
        payout REAL DEFAULT 0,
        advertiser_payout REAL DEFAULT 0,
        status TEXT DEFAULT 'pending',
        created_at TEXT
    );
    CREATE TABLE transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER,
        type TEXT,
        amount REAL,
        balance_before REAL,
        balance_after REAL,
        reference_id INTEGER,
        description TEXT,
        created_at TEXT
    );
    CREATE TABLE smartlinks (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT,
        status TEXT DEFAULT 'active'
    );
    CREATE TABLE smartlink_offers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        smartlink_id INTEGER,
        offer_id INTEGER,
        weight INTEGER DEFAULT 50
    );
    CREATE TABLE domains (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        domain TEXT,
        type TEXT DEFAULT 'tracking',
        status TEXT DEFAULT 'active'
    );
    CREATE TABLE fraud_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        action_taken TEXT,
        risk_score INTEGER,
        created_at TEXT
    );
    CREATE TABLE payment_requests (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        affiliate_id INTEGER,
        amount REAL,
        status TEXT DEFAULT 'pending',
        created_at TEXT
    );
");

echo "=== Phase 6: Migration & Schema Integrity ===\n";
$migOk1 = true;
try { run_migration_v20261204_01($pdo); } catch (Throwable $e) { $migOk1 = false; }
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
$expectedTables = ['outbound_delivery_queue', 'affiliate_kyc_submissions', 'admin_staff_roles', 'domain_health_checks', 'conversion_reconciliation_batches', 'smartlink_epc_history'];
$allTablesExist = count(array_intersect($expectedTables, $tables)) === count($expectedTables);
assert_true($migOk1 && $allTablesExist, 'Migration v20261204_01 creates all 6 tables cleanly on SQLite');
$migOk2 = true;
try { run_migration_v20261204_01($pdo); } catch (Throwable $e) { $migOk2 = false; }
assert_true($migOk2, 'Migration v20261204_01 is idempotent on re-run');

// Verify Upgrade runner manifest contract
$manifest = require $root . '/core/migrations/v20261204_01_enterprise_pro_ultra.php';
assert_true(is_array($manifest) && !empty($manifest['description']) && is_array($manifest['up'] ?? null), 'Migration returns valid Upgrade runner manifest');

// ── MODULE 1: Cookieless Direct-Linking JS SDK ──
echo "\n=== Module 1: First-Party Cookieless Direct-Linking JS SDK ===\n";
$sdkPath = $root . '/assets/js/edgecash-sdk.js';
assert_true(file_exists($sdkPath), 'assets/js/edgecash-sdk.js exists');
$sdkSrc = file_get_contents($sdkPath) ?: '';
assert_true(str_contains($sdkSrc, 'EdgeCashSDK') && str_contains($sdkSrc, 'EdgeCash'), 'SDK exposes EdgeCashSDK & EdgeCash global APIs');
assert_true(str_contains($sdkSrc, '/track/direct.php'), 'SDK targets /track/direct.php direct-linking endpoint');
assert_true(str_contains($sdkSrc, 'webdriver') && str_contains($sdkSrc, 'js_exec_ms'), 'SDK collects client-side bot/headless telemetry');
assert_true(str_contains($sdkSrc, 'data-edgecash-cta') && str_contains($sdkSrc, 'ec_click_id'), 'SDK decorates CTA links and persists first-party ec_click_id');

// ── MODULE 2: Async Outbound Delivery Retry Queue ──
echo "\n=== Module 2: Async Postback & Webhook Retry Queue ===\n";
$queue = new DeliveryQueueService($pdo);
$jobId = $queue->enqueue('postback', 101, 'https://partner.example.test/pb?cid=abc', 'GET', ['X-Test' => '1'], null, 3, 'Initial timeout', 504, 0);
assert_true($jobId !== null && $jobId > 0, 'Enqueue creates pending delivery job');

// Attempt 1 fails (503) → rescheduled with backoff
$r1 = $queue->processDue(10, fn() => ['code' => 503, 'error' => 'Service Unavailable', 'body' => 'err']);
assert_eq($r1['processed'], 1, 'ProcessDue picks up due job');
assert_eq($r1['rescheduled'], 1, 'Transient 503 reschedules job with backoff');

// Force retryNow succeeding with 200 → delivered
$r2 = $queue->retryNow($jobId, fn() => ['code' => 200, 'error' => null, 'body' => 'OK']);
assert_eq($r2['status'], 'delivered', 'Successful 200 marks job delivered');

// Permanent failure reaches dead_letter after max_attempts=2
$badJob = $queue->enqueue('webhook', 202, 'https://dead.example.test/hook', 'POST', [], '{"ev":"conv"}', 2, null, null, 0);
$queue->retryNow($badJob, fn() => ['code' => 500, 'error' => 'Internal Error', 'body' => '']);
$d2 = $queue->retryNow($badJob, fn() => ['code' => 500, 'error' => 'Internal Error', 'body' => '']);
assert_eq($d2['status'], 'dead_letter', 'Exhausted max_attempts transitions job to dead_letter');

$stats = $queue->getStats();
assert_eq($stats['dead_letter'], 1, 'Stats tracks dead_letter count accurately');
assert_eq($stats['delivered_24h'], 1, 'Stats tracks delivered_24h accurately');

$requeued = $queue->requeueDeadLetters();
assert_eq($requeued, 1, 'requeueDeadLetters resets dead_letter jobs back to pending');

// ── MODULE 3: Affiliate KYC, Tax Forms & Payout Holdback ──
echo "\n=== Module 3: Affiliate KYC & Payout Holdback Rules ===\n";
$tmpKycDir = sys_get_temp_dir() . '/ec_test_kyc_' . bin2hex(random_bytes(4));
$kyc = new KycComplianceService($pdo, $tmpKycDir);

// Security validation: block PHP extension & spoofed magic bytes
$badExt = KycComplianceService::validateDocumentBytes('passport.php.png', "\x89PNG\r\n\x1a\n12345");
assert_eq($badExt['ok'], false, 'Blocks double-extension .php.png upload');
$badMagic = KycComplianceService::validateDocumentBytes('id.png', '<?php echo 1; ?>');
assert_eq($badMagic['ok'], false, 'Blocks PHP payload disguised as .png');
$goodPng = KycComplianceService::validateDocumentBytes('passport.png', "\x89PNG\r\n\x1a\nVALIDPNGDATA");
assert_eq($goodPng['ok'], true, 'Accepts valid PNG magic bytes');

// Seed admin & affiliate users
$pdo->exec("INSERT INTO users (id, username, email, role, status, balance) VALUES (1, 'superadmin', 'admin@test.local', 'admin', 'active', 0)");
$pdo->exec("INSERT INTO users (id, username, email, role, status, balance, payout_hold_days) VALUES (2, 'aff1', 'aff1@test.local', 'affiliate', 'active', 500.0, 14)");

// Add 1 matured conversion (20 days ago, $300) and 1 recent held conversion (3 days ago, $200)
$d20 = date('Y-m-d H:i:s', time() - 20 * 86400);
$d3  = date('Y-m-d H:i:s', time() - 3 * 86400);
$pdo->prepare("INSERT INTO conversions (click_id, transaction_id, offer_id, affiliate_id, payout, advertiser_payout, status, created_at) VALUES (?,?,?,?,?,?,?,?)")
    ->execute(['clk_old', 'tx_old', 10, 2, 300.0, 450.0, 'approved', $d20]);
$pdo->prepare("INSERT INTO conversions (click_id, transaction_id, offer_id, affiliate_id, payout, advertiser_payout, status, created_at) VALUES (?,?,?,?,?,?,?,?)")
    ->execute(['clk_new', 'tx_new', 10, 2, 200.0, 300.0, 'approved', $d3]);

// Enforce global KYC gate (required by default)
$GLOBALS['_test_settings']['kyc_required_for_payout'] = '1';
$wBlocked = $kyc->canWithdraw(2, 100.0);
assert_eq($wBlocked['ok'], false, 'Unverified affiliate blocked when KYC gate is enabled');

// Missing ID document upload is rejected
$noDocRes = $kyc->submitKyc(2, [
    'account_type'  => 'individual',
    'legal_name'    => 'Jane Publisher',
    'country'       => 'US',
    'tax_form_type' => 'W-9',
    'id_type'       => 'national_id',
    'address'       => '100 Main St',
], null);
assert_eq($noDocRes['ok'], false, 'KYC submission without ID Card/Passport/Driving License upload is rejected');

// Missing back side for National ID Card / Driving License is rejected
$nidNoBack = $kyc->submitKyc(2, [
    'account_type'  => 'individual',
    'legal_name'    => 'Jane Publisher',
    'country'       => 'US',
    'tax_form_type' => 'W-9',
    'id_type'       => 'national_id',
    'address'       => '100 Main St',
], ['name' => 'nid_front.png', 'bytes' => "\x89PNG\r\n\x1a\nFRONT"]);
assert_eq($nidNoBack['ok'], false, 'National ID submission without back side image is rejected');

// Missing selfie photo is rejected
$noSelfie = $kyc->submitKyc(2, [
    'account_type'  => 'individual',
    'legal_name'    => 'Jane Publisher',
    'country'       => 'US',
    'tax_form_type' => 'W-9',
    'id_type'       => 'national_id',
    'address'       => '100 Main St',
], ['name' => 'nid_front.png', 'bytes' => "\x89PNG\r\n\x1a\nFRONT"], ['name' => 'nid_back.jpg', 'bytes' => "\xFF\xD8\xFFBACK"], null);
assert_eq($noSelfie['ok'], false, 'KYC submission without selfie photo is rejected');

// PDF uploaded as selfie is rejected
$pdfSelfie = $kyc->submitKyc(2, [
    'account_type'  => 'individual',
    'legal_name'    => 'Jane Publisher',
    'country'       => 'US',
    'tax_form_type' => 'W-9',
    'id_type'       => 'national_id',
    'address'       => '100 Main St',
], ['name' => 'nid_front.png', 'bytes' => "\x89PNG\r\n\x1a\nFRONT"], ['name' => 'nid_back.jpg', 'bytes' => "\xFF\xD8\xFFBACK"], ['name' => 'selfie.pdf', 'bytes' => "%PDF-1.4FAKE"]);
assert_eq($pdfSelfie['ok'], false, 'PDF uploaded as selfie photo is rejected');

// Submit National ID Card with front, back, AND selfie images, then approve KYC
$subRes = $kyc->submitKyc(2, [
    'account_type'  => 'individual',
    'legal_name'    => 'Jane Publisher',
    'country'       => 'US',
    'tax_form_type' => 'W-9',
    'tax_id'        => '123-45-6789',
    'id_type'       => 'national_id',
    'address'       => '100 Main St',
], ['name' => 'nid_front.png', 'bytes' => "\x89PNG\r\n\x1a\nVALIDPNGFRONT"], ['name' => 'nid_back.jpg', 'bytes' => "\xFF\xD8\xFFVALIDJPGBACK"], ['name' => 'selfie.jpg', 'bytes' => "\xFF\xD8\xFFVALIDSELFIE"]);
assert_eq($subRes['ok'], true, 'Affiliate National ID KYC submission with front, back & selfie succeeds');
$savedRow = $pdo->query("SELECT document_path, document_back_path, selfie_path FROM affiliate_kyc_submissions WHERE id=" . (int)$subRes['id'])->fetch();
assert_true($kyc->resolveDocumentPath((string)$savedRow['document_path']) !== null, 'Front KYC document path resolves securely');
assert_true($kyc->resolveDocumentPath((string)$savedRow['document_back_path']) !== null, 'Back KYC document path resolves securely');
assert_true($kyc->resolveDocumentPath((string)$savedRow['selfie_path']) !== null, 'Selfie KYC photo path resolves securely');

$revRes = $kyc->reviewKyc((int)$subRes['id'], 'approved', 1, 'Verified ID & W-9');
assert_eq($revRes['ok'], true, 'Admin KYC approval succeeds');

// Check payout holdback math: $500 balance - $200 held (within 14d) = $300 matured
$sum = $kyc->getWithdrawableSummary(2);
assert_eq($sum['kyc_status'], 'approved', 'User kyc_status updated to approved');
assert_eq((float)$sum['held_balance'], 200.0, 'Holdback correctly identifies $200 recent unmatured earnings');
assert_eq((float)$sum['withdrawable_balance'], 300.0, 'Matured withdrawable balance equals $300');

$wOver = $kyc->canWithdraw(2, 350.0);
assert_eq($wOver['ok'], false, 'Withdrawal exceeding matured balance is blocked');
$wOk = $kyc->canWithdraw(2, 250.0);
assert_eq($wOk['ok'], true, 'Withdrawal within matured balance is allowed after KYC approval');

// Cleanup temp KYC directory
if (is_dir($tmpKycDir)) {
    foreach (glob($tmpKycDir . '/*') ?: [] as $f) @unlink($f);
    @rmdir($tmpKycDir);
}

// ── MODULE 4: Admin Staff RBAC & Domain DNS/SSL Health Monitor ──
echo "\n=== Module 4: Granular Admin Staff RBAC & Domain DNS/SSL Monitor ===\n";
$rbac = new AdminRbacService($pdo);
$roles = $rbac->listRoles();
assert_true(count($roles) >= 5, 'Migration seeded all 5 enterprise admin staff roles');

$roleIdByKey = [];
foreach ($roles as $r) $roleIdByKey[$r['role_key']] = (int)$r['id'];

$superAdmin = ['id' => 1, 'role' => 'admin', 'admin_role_id' => null];
assert_true($rbac->canAccessPage($superAdmin, 'staff-roles'), 'Super Admin (NULL role_id) retains unrestricted access');

$finOfficer = ['id' => 10, 'role' => 'admin', 'admin_role_id' => $roleIdByKey['finance_officer']];
assert_true($rbac->canAccessPage($finOfficer, 'payments'), 'Finance Officer can access /admin/payments');
assert_true($rbac->canAccessPage($finOfficer, 'kyc'), 'Finance Officer can access /admin/kyc');
assert_true($rbac->canAccessPage($finOfficer, 'reconciliation'), 'Finance Officer can access /admin/reconciliation');
assert_eq($rbac->canAccessPage($finOfficer, 'fraud'), false, 'Finance Officer denied /admin/fraud');
assert_eq($rbac->canAccessPage($finOfficer, 'staff-roles'), false, 'Finance Officer denied /admin/staff-roles');
assert_eq($rbac->canAccessPage($finOfficer, 'impersonate'), false, 'Finance Officer denied user impersonation');

$customRes = $rbac->createRole('Compliance Auditor', 'Read-only audit & KYC', ['kyc', 'audit_logs']);
assert_eq($customRes['ok'], true, 'Custom RBAC role creation succeeds');
$auditor = ['id' => 11, 'role' => 'admin', 'admin_role_id' => (int)$customRes['id']];
assert_true($rbac->canAccessPage($auditor, 'audit-logs'), 'Custom role accesses granted audit-logs page');
assert_eq($rbac->canAccessPage($auditor, 'offers'), false, 'Custom role blocked from ungranted offers page');

// Domain DNS/SSL Health Monitor (deterministic mock probe)
$domSvc = new DomainHealthService($pdo);
$hGood = $domSvc->checkDomain('trk.good-domain.com', 1, fn() => [
    'dns_resolved' => true, 'dns_records' => 'A:1.2.3.4', 'ssl_valid' => true,
    'ssl_issuer' => "Let's Encrypt", 'ssl_expires_at' => date('Y-m-d H:i:s', time() + 60 * 86400),
    'ssl_days_left' => 60, 'http_status' => 200, 'latency_ms' => 42,
]);
assert_eq($hGood['health_status'], 'healthy', 'Domain with valid DNS + 60d SSL marked healthy');

$hWarn = $domSvc->checkDomain('trk.expiring-domain.com', 2, fn() => [
    'dns_resolved' => true, 'dns_records' => 'CNAME:edgecash.net', 'ssl_valid' => true,
    'ssl_issuer' => "Let's Encrypt", 'ssl_expires_at' => date('Y-m-d H:i:s', time() + 7 * 86400),
    'ssl_days_left' => 7, 'http_status' => 200, 'latency_ms' => 55,
]);
assert_eq($hWarn['health_status'], 'warning', 'Domain with SSL expiring in 7 days marked warning');

$hCrit = $domSvc->checkDomain('trk.broken-dns.com', 3, fn() => [
    'dns_resolved' => false, 'dns_records' => '', 'ssl_valid' => false,
    'ssl_days_left' => null, 'http_status' => null, 'last_error' => 'NXDOMAIN',
]);
assert_eq($hCrit['health_status'], 'critical', 'Domain with failed DNS resolution marked critical');

// ── MODULE 5: CSV Reconciliation, Smartlink Auto-EPC Optimizer & Executive Digest ──
echo "\n=== Module 5: CSV Reconciliation, Smartlink AI & Executive Digest ===\n";
$pdo->exec("INSERT INTO users (id, username, email, role, status, balance) VALUES (3, 'aff_recon', 'recon@test.local', 'affiliate', 'active', 100.0)");
$now = date('Y-m-d H:i:s');
$pdo->prepare("INSERT INTO conversions (id, click_id, transaction_id, offer_id, affiliate_id, payout, advertiser_payout, status, created_at) VALUES (?,?,?,?,?,?,?,?,?)")
    ->execute([101, 'clk_r1', 'tx_r1', 10, 3, 25.0, 40.0, 'pending', $now]);
$pdo->prepare("INSERT INTO conversions (id, click_id, transaction_id, offer_id, affiliate_id, payout, advertiser_payout, status, created_at) VALUES (?,?,?,?,?,?,?,?,?)")
    ->execute([102, 'clk_r2', 'tx_r2', 10, 3, 30.0, 50.0, 'approved', $now]);
$pdo->prepare("INSERT INTO conversions (id, click_id, transaction_id, offer_id, affiliate_id, payout, advertiser_payout, status, created_at) VALUES (?,?,?,?,?,?,?,?,?)")
    ->execute([103, 'clk_r3', 'tx_r3', 10, 3, 20.0, 35.0, 'approved', $now]);

$csv = "click_id,action,payout,advertiser_payout,reason\n"
     . "clk_r1,approve,25.00,40.00,Advertiser confirmed\n"
     . "clk_r2,reject,,,Chargeback\n"
     . "clk_r3,adjust,35.00,55.00,Tier bonus\n"
     . "clk_unknown,approve,10.00,15.00,Missing\n";

$recon = new ReconciliationService($pdo);
$dry = $recon->processCsv($csv, 'adv_march.csv', 1, true);
assert_eq($dry['ok'], true, 'CSV dry-run completes cleanly');
assert_eq($dry['approved_count'], 1, 'Dry-run previews 1 approval');
assert_eq($dry['rejected_count'], 1, 'Dry-run previews 1 rejection');
assert_eq($dry['adjusted_count'], 1, 'Dry-run previews 1 payout adjustment');
assert_eq($dry['skipped_count'], 1, 'Dry-run skips 1 unknown click_id');
$balAfterDry = (float)$pdo->query("SELECT balance FROM users WHERE id=3")->fetchColumn();
assert_eq($balAfterDry, 100.0, 'Dry-run modifies zero database rows');

$live = $recon->processCsv($csv, 'adv_march.csv', 1, false);
assert_eq($live['ok'], true, 'CSV atomic apply commits cleanly');
// Balance math: 100 + 25 (approve) - 30 (reject) + 15 (adjust 20->35) = 110.0
$balAfterLive = (float)$pdo->query("SELECT balance FROM users WHERE id=3")->fetchColumn();
assert_eq($balAfterLive, 110.0, 'Atomic reconciliation computes exact affiliate balance ($100 + $25 - $30 + $15 = $110)');
assert_eq(count($recon->listBatches(5)), 1, 'Reconciliation batch history logged');

// Smartlink Auto-EPC Weight Optimizer
$pdo->exec("INSERT INTO smartlinks (id, name, status) VALUES (1, 'Global Sweepstakes', 'active')");
$pdo->exec("INSERT INTO smartlink_offers (smartlink_id, offer_id, weight) VALUES (1, 501, 50), (1, 502, 50)");
// Offer 501: 40 clicks, $200 rev (EPC = $5.00); Offer 502: 40 clicks, $20 rev (EPC = $0.50)
$cIns = $pdo->prepare("INSERT INTO clicks (click_id, offer_id, affiliate_id, is_unique, created_at) VALUES (?,?,2,1,?)");
for ($i = 0; $i < 40; $i++) {
    $cIns->execute(["sl_a_{$i}", 501, $now]);
    $cIns->execute(["sl_b_{$i}", 502, $now]);
}
$pdo->prepare("INSERT INTO conversions (click_id, transaction_id, offer_id, affiliate_id, payout, advertiser_payout, status, created_at) VALUES ('sl_a_1','tx_sl1',501,2,100,200,'approved',?)")->execute([$now]);
$pdo->prepare("INSERT INTO conversions (click_id, transaction_id, offer_id, affiliate_id, payout, advertiser_payout, status, created_at) VALUES ('sl_b_1','tx_sl2',502,2,10,20,'approved',?)")->execute([$now]);

$opt = new SmartlinkOptimizerService($pdo);
$optRes = $opt->optimizeAll(7, 20);
assert_eq($optRes['ok'], true, 'Smartlink EPC optimizer runs cleanly');
assert_true($optRes['updated'] >= 2, 'Smartlink optimizer adjusts weights for both offers');
$w501 = (int)$pdo->query("SELECT weight FROM smartlink_offers WHERE offer_id=501")->fetchColumn();
$w502 = (int)$pdo->query("SELECT weight FROM smartlink_offers WHERE offer_id=502")->fetchColumn();
assert_true($w501 > $w502 && $w502 >= 5, "Higher-EPC offer receives higher weight ({$w501} > {$w502}) while keeping exploration floor >= 5");
$epcLogs = (int)$pdo->query("SELECT COUNT(*) FROM smartlink_epc_history")->fetchColumn();
assert_true($epcLogs >= 2, 'Smartlink EPC weight snapshots recorded in smartlink_epc_history');

// Daily Executive Digest
$today = date('Y-m-d');
$pdo->prepare("INSERT INTO fraud_events (action_taken, risk_score, created_at) VALUES ('block', 95, ?), ('allow', 10, ?)")->execute([$now, $now]);
$pdo->prepare("INSERT INTO payment_requests (affiliate_id, amount, status, created_at) VALUES (2, 125.50, 'pending', ?)")->execute([$now]);

$digest = new ExecutiveDigestService($pdo);
$metrics = $digest->buildDailyMetrics($today);
assert_eq($metrics['clicks'], 80, 'Executive Digest counts daily clicks accurately');
assert_eq($metrics['fraud_blocked'], 1, 'Executive Digest counts blocked fraud events accurately');
assert_eq((float)$metrics['pending_pay'], 125.5, 'Executive Digest reports pending payouts accurately');
assert_eq($metrics['ssl_alerts'], 2, 'Executive Digest flags warning+critical domain/SSL alerts');
$summaryTxt = $digest->formatSummaryText($metrics);
assert_true(str_contains($summaryTxt, 'Daily Executive Digest') && str_contains($summaryTxt, 'Net Profit'), 'Executive Digest formats readable Telegram/Admin summary');

echo "\n==================================================\n";
echo "Phase 6 Enterprise Pro Ultra Tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
