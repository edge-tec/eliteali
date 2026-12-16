<?php
/**
 * EdgeCash Ultra-Enterprise 8-Module Automated Test Suite
 * Executes real SQLite-backed PDO integration, security, fraud, attribution,
 * creative upload, targeting/dayparting, double-entry financial ledger,
 * automated invoicing, and crypto payout verification tests.
 */

require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/migrations/v20261120_01_enterprise_2fa_audit.php';
require_once __DIR__ . '/../core/migrations/v20261120_02_enterprise_ctit_subid_fraud.php';
require_once __DIR__ . '/../core/migrations/v20261120_03_enterprise_promo_codes.php';
require_once __DIR__ . '/../core/migrations/v20261120_04_enterprise_creatives.php';
require_once __DIR__ . '/../core/migrations/v20261120_05_enterprise_targeting_dayparting.php';
require_once __DIR__ . '/../core/migrations/v20261120_06_enterprise_advertiser_wallet.php';
require_once __DIR__ . '/../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';

require_once __DIR__ . '/../core/services/CryptoVault.php';
require_once __DIR__ . '/../core/services/TwoFactorService.php';
require_once __DIR__ . '/../core/services/AuditService.php';
require_once __DIR__ . '/../core/services/CtitFraudService.php';
require_once __DIR__ . '/../core/services/PromoCodeService.php';
require_once __DIR__ . '/../core/services/CreativeService.php';
require_once __DIR__ . '/../core/services/TargetingService.php';
require_once __DIR__ . '/../core/services/AdvertiserWalletService.php';
require_once __DIR__ . '/../core/services/InvoiceService.php';
require_once __DIR__ . '/../core/services/CryptoPayoutService.php';

$passed = 0;
$failed = 0;

function assertTest(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo " [PASS] {$label}\n";
    } else {
        $failed++;
        echo " [FAIL] {$label}\n";
    }
}

echo "=== EdgeCash Ultra-Enterprise 8-Module Test Suite ===\n\n";

// ── Build In-Memory SQLite DB mirroring EdgeCash core tables + all 7 new migrations ──
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec("CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username VARCHAR(100), email VARCHAR(191), password VARCHAR(255),
    role VARCHAR(20), status VARCHAR(20) DEFAULT 'active',
    balance DECIMAL(15,4) DEFAULT 0, total_earned DECIMAL(15,4) DEFAULT 0,
    two_fa_secret VARCHAR(64) DEFAULT NULL, two_fa_secret_enc TEXT DEFAULT NULL,
    two_fa_enabled INTEGER DEFAULT 0, two_fa_confirmed_at DATETIME DEFAULT NULL,
    last_login_ip VARCHAR(45) DEFAULT NULL
)");
$pdo->exec("CREATE TABLE offers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    advertiser_id INTEGER NOT NULL, name VARCHAR(255), payout DECIMAL(10,4) DEFAULT 10,
    revenue DECIMAL(10,4) DEFAULT 20, payout_type VARCHAR(20) DEFAULT 'CPA',
    revshare_percentage DECIMAL(5,2) DEFAULT 0, status VARCHAR(20) DEFAULT 'active',
    visibility VARCHAR(20) DEFAULT 'public',
    auto_paused_reason VARCHAR(64) DEFAULT NULL, auto_paused_at DATETIME DEFAULT NULL
)");
$pdo->exec("CREATE TABLE campaigns (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    offer_id INTEGER NOT NULL, affiliate_id INTEGER NOT NULL, status VARCHAR(20) DEFAULT 'active'
)");
$pdo->exec("CREATE TABLE conversions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    click_id VARCHAR(64), offer_id INTEGER, affiliate_id INTEGER, advertiser_id INTEGER,
    payout DECIMAL(10,4) DEFAULT 0, advertiser_payout DECIMAL(10,4) DEFAULT 0,
    status VARCHAR(20) DEFAULT 'approved', transaction_id VARCHAR(191) DEFAULT NULL,
    promo_code VARCHAR(64) DEFAULT NULL, attribution_source VARCHAR(32) DEFAULT 'click',
    balance_credited INTEGER DEFAULT 0, ctit_seconds INTEGER DEFAULT NULL,
    ctit_status VARCHAR(32) DEFAULT NULL, billing_tx_id VARCHAR(64) DEFAULT NULL,
    billed_at DATETIME DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("CREATE TABLE payment_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    affiliate_id INTEGER, amount DECIMAL(15,4), status VARCHAR(20) DEFAULT 'pending',
    processed_at DATETIME DEFAULT NULL, notes TEXT DEFAULT NULL
)");

// Run all 7 enterprise migrations on SQLite
run_migration_v20261120_01($pdo);
run_migration_v20261120_02($pdo);
run_migration_v20261120_03($pdo);
run_migration_v20261120_04($pdo);
run_migration_v20261120_05($pdo);
run_migration_v20261120_06($pdo);
run_migration_v20261120_07($pdo);

// Seed users for all 4 roles
$pdo->exec("INSERT INTO users (username, email, role, status, balance, last_login_ip) VALUES
    ('superadmin', 'admin@edgecash.test', 'admin', 'active', 0, '10.0.0.1'),
    ('aff_mizan', 'aff@edgecash.test', 'affiliate', 'active', 500.00, '10.0.0.2'),
    ('adv_acme', 'adv@edgecash.test', 'advertiser', 'active', 0, '10.0.0.3'),
    ('mgr_sarah', 'mgr@edgecash.test', 'manager', 'active', 0, '10.0.0.4'),
    ('aff_other', 'aff2@edgecash.test', 'affiliate', 'active', 100.00, '10.0.0.5')
");
$pdo->exec("INSERT INTO offers (advertiser_id, name, payout, revenue, status, visibility) VALUES
    (3, 'Public Crypto Offer', 15.00, 25.00, 'active', 'public'),
    (3, 'Private VIP Offer', 30.00, 50.00, 'active', 'private'),
    (3, 'Manually Paused Offer', 10.00, 15.00, 'paused', 'public')
");
$pdo->exec("INSERT INTO campaigns (offer_id, affiliate_id, status) VALUES (2, 2, 'active')");

// ══════════════════════════════════════════════════════════════════════════════
// MODULE 01: MULTI-ROLE 2FA & CRYPTOVAULT
// ══════════════════════════════════════════════════════════════════════════════
echo "--- Module 01: Multi-Role 2FA & CryptoVault ---\n";
$enc = CryptoVault::encrypt('JBSWY3DPEHPK3PXP');
assertTest(CryptoVault::isEncrypted($enc) && $enc !== 'JBSWY3DPEHPK3PXP', 'CryptoVault: AES-256-GCM encrypts secret (not plaintext)');
assertTest(CryptoVault::decrypt($enc) === 'JBSWY3DPEHPK3PXP', 'CryptoVault: decrypts back to original secret');
assertTest(CryptoVault::decrypt($enc . 'tampered') === null, 'CryptoVault: rejects tampered ciphertext');

$tfa = new TwoFactorService($pdo);
// Enroll all 4 roles
foreach ([1 => 'admin', 2 => 'affiliate', 3 => 'advertiser', 4 => 'manager'] as $uid => $role) {
    $sec = TwoFactorService::generateSecret(32);
    $otp = TwoFactorService::computeCode($sec);
    $enRes = $tfa->enableForUser($uid, $role, $sec, $otp);
    assertTest($enRes['ok'] && count($enRes['recovery_codes']) === 10, "2FA: {$role} enrolled with 10 recovery codes");
    // Ensure plaintext column is NULL and encrypted column is populated
    $row = $pdo->query("SELECT two_fa_secret, two_fa_secret_enc FROM users WHERE id={$uid}")->fetch();
    assertTest($row['two_fa_secret'] === null && CryptoVault::isEncrypted($row['two_fa_secret_enc']), "2FA: {$role} secret stored encrypted, plaintext cleared");
}

// OTP replay protection (deterministic fixed time-step so wall-clock 30s boundaries never flake)
$adminRow = $pdo->query("SELECT * FROM users WHERE id=1")->fetch();
$adminSec = $tfa->getDecryptedSecret($adminRow);
$fixedTs  = 1795100010; // deterministic timestamp inside a single 30s TOTP window
$fixedStep = (int)floor($fixedTs / 30);
$replayOtp = TwoFactorService::computeCode($adminSec, $fixedStep);
$firstUse = $tfa->verifyTotpWithReplayGuard(1, $adminSec, $replayOtp, 1, $fixedTs);
$secondUse = $tfa->verifyTotpWithReplayGuard(1, $adminSec, $replayOtp, 1, $fixedTs);
assertTest($firstUse['ok'] && !$secondUse['ok'] && str_contains((string)$secondUse['error'], 'replay'), '2FA: OTP replay within same time-step blocked');

// Recovery code single-use & reuse prevention
$affCodes = $tfa->regenerateRecoveryCodes(2, 'affiliate');
assertTest($tfa->verifyAndConsumeRecoveryCode(2, $affCodes[0]) === true, '2FA: Valid recovery code accepted');
assertTest($tfa->verifyAndConsumeRecoveryCode(2, $affCodes[0]) === false, '2FA: Reused recovery code rejected');
assertTest($tfa->countRemainingRecoveryCodes(2) === 9, '2FA: Remaining recovery code count decremented to 9');

// Trusted device
$devTok = $tfa->createTrustedDevice(2, '1.2.3.4', 'Mozilla/5.0 Chrome/120.0');
assertTest($tfa->isTrustedDevice(2, $devTok) === true, '2FA: Trusted device token verified');
assertTest($tfa->isTrustedDevice(2, str_repeat('a', 64)) === false, '2FA: Invalid device token rejected');
assertTest($tfa->revokeAllTrustedDevices(2) === 1 && !$tfa->isTrustedDevice(2, $devTok), '2FA: Trusted device revoked');

// Mandatory Admin 2FA disable block
assertTest($tfa->isRoleMandatory('admin', fn($k, $d) => $d) === true, '2FA: Admin role is mandatory by default');
$disAdmin = $tfa->disableForUser(1, 'admin', '000000', false);
assertTest(!$disAdmin['ok'], '2FA: Admin cannot disable mandatory 2FA');

// ══════════════════════════════════════════════════════════════════════════════
// MODULE 02: CENTRALIZED AUDIT TRAIL
// ══════════════════════════════════════════════════════════════════════════════
echo "\n--- Module 02: Centralized Audit Trail ---\n";
$audit = new AuditService($pdo);
$aid = $audit->log(1, 'admin', 'offer.payout_updated', 'offer', '1', ['payout' => 10, 'api_key' => 'SECRET_XYZ'], ['payout' => 15, 'password' => 'hunter2'], 'Increased CPA');
assertTest($aid > 0, 'Audit: Record appended');
$aRow = $pdo->query("SELECT * FROM audit_logs WHERE id={$aid}")->fetch();
assertTest(str_contains($aRow['previous_state'], '[REDACTED]') && !str_contains($aRow['previous_state'], 'SECRET_XYZ'), 'Audit: Sensitive secrets redacted automatically');
assertTest(str_contains($aRow['new_state'], '[REDACTED]') && !str_contains($aRow['new_state'], 'hunter2'), 'Audit: Passwords redacted automatically');
$chainOk = $audit->verifyChain();
assertTest($chainOk['valid'] === true && $chainOk['checked'] >= 1, 'Audit: SHA-256 hash chain verified intact');

// Tamper detection test (mutate in test DB and confirm verifyChain catches it)
$pdo->exec("UPDATE audit_logs SET reason='TAMPERED' WHERE id={$aid}");
$chainTampered = $audit->verifyChain();
// Note: reason isn't in hash, mutate new_state which IS in hash
$pdo->exec("UPDATE audit_logs SET new_state='{\"payout\":9999}' WHERE id={$aid}");
$chainTampered2 = $audit->verifyChain();
assertTest($chainTampered2['valid'] === false && $chainTampered2['broken_id'] === $aid, 'Audit: Hash chain detects tampered state record');
// Restore so chain stays valid
$pdo->exec("DELETE FROM audit_logs");

// ══════════════════════════════════════════════════════════════════════════════
// MODULE 03: CTIT FRAUD PROTECTION & SUB-ID BLACKLIST
// ══════════════════════════════════════════════════════════════════════════════
echo "\n--- Module 03: CTIT Fraud Protection & Sub-ID Blacklist ---\n";
$ctit = new CtitFraudService($pdo);
$ctit->saveCtitRule(['scope_type' => 'global', 'min_ctit_seconds' => 5, 'max_attribution_seconds' => 86400, 'action_short' => 'review', 'action_expired' => 'reject', 'score_penalty' => 40, 'repeat_threshold' => 3], 1, 'admin');

assertTest(CtitFraudService::calculateCtit('2026-11-20 10:00:00', '2026-11-20 10:00:02') === 2, 'CTIT: Accurate seconds calculation');
$shortEval = $ctit->evaluateCtit(2, ['offer_id' => 1, 'affiliate_id' => 2]);
assertTest($shortEval['ctit_status'] === 'too_short' && $shortEval['action'] === 'review' && $shortEval['score_delta'] === 40, 'CTIT: Short CTIT flagged for review with score penalty');
$normEval = $ctit->evaluateCtit(120, ['offer_id' => 1, 'affiliate_id' => 2]);
assertTest($normEval['ctit_status'] === 'normal' && $normEval['action'] === 'pass', 'CTIT: Normal CTIT passes cleanly');
$expEval = $ctit->evaluateCtit(100000, ['offer_id' => 1, 'affiliate_id' => 2]);
assertTest($expEval['ctit_status'] === 'expired' && $expEval['action'] === 'reject', 'CTIT: Expired attribution window rejected per policy');

// Repeated identical CTIT anomaly
for ($i = 0; $i < 3; $i++) {
    $pdo->exec("INSERT INTO conversions (click_id, offer_id, affiliate_id, advertiser_id, payout, ctit_seconds, created_at) VALUES ('rep_{$i}', 1, 2, 3, 10, 42, '" . date('Y-m-d H:i:s') . "')");
}
$repEval = $ctit->evaluateCtit(42, ['offer_id' => 1, 'affiliate_id' => 2]);
assertTest($repEval['ctit_status'] === 'anomalous_pattern' && $repEval['action'] === 'review', 'CTIT: Repeated identical CTIT pattern flagged');

// Sub-ID Blacklist (global, affiliate-specific, wildcard, expiration)
$ctit->addBlacklistEntry(['scope_type' => 'global', 'param_name' => 'sub1', 'match_type' => 'wildcard', 'pattern' => 'bot_*', 'action' => 'block_click', 'reason' => 'Bot farm'], 1);
$ctit->addBlacklistEntry(['scope_type' => 'affiliate', 'scope_id' => 2, 'param_name' => 'sub2', 'match_type' => 'exact', 'pattern' => 'bad_place', 'action' => 'block_click'], 1);
$ctit->addBlacklistEntry(['scope_type' => 'global', 'param_name' => 'sub3', 'match_type' => 'exact', 'pattern' => 'expired_sub', 'action' => 'block_click', 'expires_at' => '2020-01-01 00:00:00'], 1);

assertTest($ctit->checkSubIdBlacklist(['sub1' => 'bot_999'], ['affiliate_id' => 5])['matched'] === true, 'Sub-ID: Global wildcard rule matches');
assertTest($ctit->checkSubIdBlacklist(['sub2' => 'bad_place'], ['affiliate_id' => 2])['matched'] === true, 'Sub-ID: Affiliate-specific rule matches target affiliate');
assertTest($ctit->checkSubIdBlacklist(['sub2' => 'bad_place'], ['affiliate_id' => 5])['matched'] === false, 'Sub-ID: Affiliate-specific rule ignores other affiliates');
assertTest($ctit->checkSubIdBlacklist(['sub3' => 'expired_sub'], ['affiliate_id' => 2])['matched'] === false, 'Sub-ID: Expired blacklist rule ignored');

$csvImport = $ctit->importBlacklistCsv("scope_type,scope_id,param_name,match_type,pattern,action,reason,expires_at\nglobal,,sub4,prefix,spam_,block_click,Spam prefix,\n", 1);
assertTest($csvImport['imported'] === 1 && $ctit->checkSubIdBlacklist(['sub4' => 'spam_abc'])['matched'] === true, 'Sub-ID: Bulk CSV import works');

// ══════════════════════════════════════════════════════════════════════════════
// MODULE 04: COUPON & PROMO CODE ATTRIBUTION
// ══════════════════════════════════════════════════════════════════════════════
echo "\n--- Module 04: Coupon & Promo Code Attribution ---\n";
$promoSvc = new PromoCodeService($pdo);
$promoSvc->create(['code' => 'MIZAN20', 'affiliate_id' => 2, 'offer_id' => 1, 'commission_type' => 'fixed', 'commission_value' => 12.50, 'usage_limit' => 2, 'conflict_policy' => 'click_id_first'], 1);
$promoSvc->create(['code' => 'EXPIRED10', 'affiliate_id' => 2, 'offer_id' => 1, 'expires_at' => '2020-01-01 00:00:00'], 1);

$pRes1 = $promoSvc->recordPromoConversion('MIZAN20', 25.00, 'ORDER_1001');
assertTest($pRes1['ok'] && $pRes1['payout'] === 12.5 && $pRes1['source'] === 'promo_code', 'Promo: Cookieless promo conversion attributed ($12.50)');
$pDup = $promoSvc->recordPromoConversion('MIZAN20', 25.00, 'ORDER_1001');
assertTest(!$pDup['ok'] && !empty($pDup['duplicate']), 'Promo: Duplicate transaction_id blocked');
$pExp = $promoSvc->recordPromoConversion('EXPIRED10', 25.00, 'ORDER_1002');
assertTest(!$pExp['ok'] && $pExp['error'] === 'PROMO_CODE_EXPIRED', 'Promo: Expired promo code rejected');
$pInv = $promoSvc->recordPromoConversion('NO_SUCH_CODE', 25.00, 'ORDER_1003');
assertTest(!$pInv['ok'] && $pInv['error'] === 'PROMO_CODE_NOT_FOUND', 'Promo: Invalid promo code rejected');

// Attribution conflict resolution (click_id_first preserves existing click affiliate #5 over promo affiliate #2)
$pConf = $promoSvc->recordPromoConversion('MIZAN20', 25.00, 'ORDER_1004', ['click_id' => 'clk_aff5', 'affiliate_id' => 5, 'offer_id' => 1], 'click_id_first');
assertTest($pConf['ok'] && $pConf['affiliate_id'] === 5 && $pConf['decision']['conflict_resolution'] === 'click_id_preserved', 'Promo: Conflict resolved by preserving valid click_id attribution');

// Usage limit enforcement (MIZAN20 limit=2, now used twice -> 3rd must fail)
$pLim = $promoSvc->recordPromoConversion('MIZAN20', 25.00, 'ORDER_1005');
assertTest(!$pLim['ok'] && $pLim['error'] === 'PROMO_USAGE_LIMIT_REACHED', 'Promo: Usage limit enforced');

// ══════════════════════════════════════════════════════════════════════════════
// MODULE 05: ENTERPRISE CREATIVES & BANNERS LIBRARY
// ══════════════════════════════════════════════════════════════════════════════
echo "\n--- Module 05: Creatives & Banners Library ---\n";
$tmpCreativeDir = sys_get_temp_dir() . '/edgecash_test_creatives_' . bin2hex(random_bytes(4));
$crSvc = new CreativeService($pdo, $tmpCreativeDir);

$pngBytes = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 32);
$upOk = $crSvc->createCreative(['offer_id' => 2, 'title' => 'VIP Banner 300x250', 'creative_type' => 'banner', 'format_size' => '300x250'], ['name' => 'promo.png', 'bytes' => $pngBytes], 1);
assertTest($upOk['ok'] && !empty($upOk['id']), 'Creative: Valid PNG banner accepted');

$upSpoof = $crSvc->createCreative(['offer_id' => 1, 'title' => 'Spoofed', 'creative_type' => 'banner'], ['name' => 'fake.png', 'bytes' => '<html>not a png</html>'], 1);
assertTest(!$upSpoof['ok'], 'Creative: MIME-spoofed file rejected');

$upPhp = $crSvc->createCreative(['offer_id' => 1, 'title' => 'Shell', 'creative_type' => 'banner'], ['name' => 'shell.php.jpg', 'bytes' => "\x89PNG\r\n\x1a\n<?php system('id'); ?>"], 1);
assertTest(!$upPhp['ok'], 'Creative: Double-extension / embedded PHP payload rejected');

$sanitized = CreativeService::sanitizeHtml('<p>Hello</p><script>alert(1)</script><a href="javascript:evil()" onclick="steal()">Click</a>');
assertTest(!str_contains($sanitized, '<script>') && !str_contains($sanitized, 'onclick') && !str_contains($sanitized, 'javascript:'), 'Creative: Stored XSS sanitized in email swipes');

// Authorization check on private offer #2 (aff #2 has campaign, aff #5 does not)
assertTest($crSvc->canAffiliateAccess((int)$upOk['id'], 2) === true, 'Creative: Authorized affiliate can access private offer creative');
assertTest($crSvc->canAffiliateAccess((int)$upOk['id'], 5) === false, 'Creative: Unauthorized affiliate blocked from private offer creative');

// HTML5 iframe sandbox isolation
$embedHtml5 = CreativeService::buildEmbedCode(['title' => 'Game Ad', 'creative_type' => 'html5_zip', 'file_path' => '/uploads/creatives/ad.zip', 'width' => 300, 'height' => 250], 'https://t.test/go/1', 'https://t.test');
assertTest(str_contains($embedHtml5, 'sandbox=') && str_contains($embedHtml5, 'referrerpolicy="no-referrer"'), 'Creative: HTML5 embed uses sandboxed iframe isolation');

// Cleanup temp dir
@array_map('unlink', glob($tmpCreativeDir . '/*') ?: []);
@rmdir($tmpCreativeDir);

// ══════════════════════════════════════════════════════════════════════════════
// MODULE 06: ADVANCED OFFER TARGETING & DAYPARTING
// ══════════════════════════════════════════════════════════════════════════════
echo "\n--- Module 06: Advanced Offer Targeting & Dayparting ---\n";
$advOffer = [
    'geo_targets'       => 'US,CA',
    'device_targets'    => 'mobile',
    'os_targets'        => 'iOS,Android',
    'browser_targets'   => 'Chrome,Safari',
    'language_targets'  => 'en,fr',
    'language_exclude'  => 'ru',
    'isp_targets'       => 'Verizon,AT&T',
    'schedule_start_at' => '2026-01-01 00:00:00',
    'schedule_end_at'   => '2026-12-31 23:59:59',
    'schedule_timezone' => 'America/New_York',
    'dayparting_json'   => json_encode([['days' => [1,2,3,4,5], 'start' => '09:00', 'end' => '18:00']]),
    'schedule_override' => 'auto',
];
// Monday 2026-07-06 14:00 EDT (UTC-4 during DST = 18:00 UTC)
$monInWindow = new DateTimeImmutable('2026-07-06 18:00:00', new DateTimeZone('UTC'));
$monOutWindow = new DateTimeImmutable('2026-07-06 23:30:00', new DateTimeZone('UTC')); // 19:30 EDT
$satOutWindow = new DateTimeImmutable('2026-07-11 18:00:00', new DateTimeZone('UTC')); // Saturday

$goodVisitor = ['country' => 'US', 'device' => 'mobile', 'os' => 'iOS', 'browser' => 'Safari', 'accept_language' => 'en-US,en;q=0.9', 'isp' => 'Verizon Wireless'];
assertTest(TargetingService::evaluate($advOffer, $goodVisitor, $monInWindow)['eligible'] === true, 'Targeting: Matching GEO/Device/OS/Browser/Lang/ISP/Dayparting passes');
assertTest(TargetingService::evaluate($advOffer, array_merge($goodVisitor, ['os' => 'Windows']), $monInWindow)['reason'] === 'os_mismatch', 'Targeting: OS mismatch rejected');
assertTest(TargetingService::evaluate($advOffer, array_merge($goodVisitor, ['browser' => 'Firefox']), $monInWindow)['reason'] === 'browser_mismatch', 'Targeting: Browser mismatch rejected');
assertTest(TargetingService::evaluate($advOffer, array_merge($goodVisitor, ['accept_language' => 'ru-RU,en;q=0.5']), $monInWindow)['reason'] === 'language_excluded', 'Targeting: Excluded primary language rejected');
assertTest(TargetingService::evaluate($advOffer, array_merge($goodVisitor, ['isp' => 'Comcast']), $monInWindow)['reason'] === 'isp_mismatch', 'Targeting: ISP mismatch rejected');
assertTest(TargetingService::evaluate($advOffer, $goodVisitor, $monOutWindow)['reason'] === 'outside_dayparting_window', 'Targeting: Outside daily time window (DST-aware EDT) rejected');
assertTest(TargetingService::evaluate($advOffer, $goodVisitor, $satOutWindow)['reason'] === 'outside_dayparting_window', 'Targeting: Weekend outside Mon-Fri schedule rejected');

// ══════════════════════════════════════════════════════════════════════════════
// MODULE 07: ADVERTISER PREPAID WALLET & AUTOMATIC OFFER PAUSING
// ══════════════════════════════════════════════════════════════════════════════
echo "\n--- Module 07: Advertiser Prepaid Wallet & Auto-Pausing ---\n";
$walletSvc = new AdvertiserWalletService($pdo);
$depId = $walletSvc->requestDeposit(3, 50.00, 'wire', 'WIRE-001');
$appRes = $walletSvc->approveDeposit($depId, 1, 'admin', 'Verified wire');
assertTest($appRes['ok'] && $appRes['balance'] === 50.0, 'Wallet: Deposit approved & credited ($50.00)');

// Charge conversion #901 ($25)
$ch1 = $walletSvc->chargeConversion(3, 901, 25.00);
assertTest($ch1['ok'] && $ch1['balance'] === 25.0, 'Wallet: Conversion #901 debited ($25.00 remaining)');
// Duplicate conversion #901 charge must be idempotent
$ch1Dup = $walletSvc->chargeConversion(3, 901, 25.00);
assertTest($ch1Dup['ok'] && !empty($ch1Dup['duplicate']) && $ch1Dup['balance'] === 25.0, 'Wallet: Duplicate conversion charge prevented (idempotent)');
// Negative balance protection (attempt $40 when balance is $25)
$chNeg = $walletSvc->chargeConversion(3, 902, 40.00, false);
assertTest(!$chNeg['ok'] && $chNeg['error'] === 'INSUFFICIENT_ADVERTISER_BALANCE', 'Wallet: Negative balance prevented');
// Charge remaining $25 -> balance hits $0 -> auto-pauses active offers (offers #1 and #2, NOT already paused #3)
$pdo->exec("UPDATE offers SET status='active', auto_paused_reason=NULL WHERE id IN (1,2)");
$chZero = $walletSvc->chargeConversion(3, 903, 25.00);
assertTest($chZero['ok'] && $chZero['balance'] === 0.0 && $chZero['paused_offers'] === 2, 'Wallet: Zero balance auto-pauses 2 active advertiser offers');
// Verify offer #3 remains manually paused (auto_paused_reason IS NULL)
$o3 = $pdo->query("SELECT status, auto_paused_reason FROM offers WHERE id=3")->fetch();
assertTest($o3['status'] === 'paused' && $o3['auto_paused_reason'] === null, 'Wallet: Manually paused offer untouched');

// New verified deposit -> auto-resumes ONLY offers #1 & #2, NOT manually paused #3
$dep2 = $walletSvc->requestDeposit(3, 100.00, 'usdt_trc20', 'TX-2');
$app2 = $walletSvc->approveDeposit($dep2, 1, 'admin');
assertTest($app2['ok'] && $app2['offers_resumed'] === 2, 'Wallet: Deposit auto-resumes only wallet_depleted offers');
$o3After = $pdo->query("SELECT status FROM offers WHERE id=3")->fetchColumn();
assertTest($o3After === 'paused', 'Wallet: Manually paused offer stays paused after deposit');

// Refund conversion #901 ($25) & verify double-entry reconciliation
$refRes = $walletSvc->refundConversion(3, 901, 25.00, 1, 'admin');
assertTest($refRes['ok'] && $refRes['balance_after'] === 125.0, 'Wallet: Conversion refund credited ($125.00)');
$rec = $walletSvc->reconcileWallet(3);
assertTest($rec['reconciled'] === true && $rec['ledger_balance'] === 125.0, 'Wallet: Double-entry ledger reconciles to exact penny ($125.00)');

// ══════════════════════════════════════════════════════════════════════════════
// MODULE 08: AUTOMATED INVOICING & DIRECT USDT CRYPTO PAYOUT
// ══════════════════════════════════════════════════════════════════════════════
echo "\n--- Module 08: Automated Invoicing & Direct USDT Payout ---\n";
$invSvc = new InvoiceService($pdo);
assertTest(InvoiceService::calculateDueDate('2026-11-01', 'net7') === '2026-11-08', 'Invoice: Net-7 due date correct');
assertTest(InvoiceService::calculateDueDate('2026-11-01', 'net15') === '2026-11-16', 'Invoice: Net-15 due date correct');
assertTest(InvoiceService::calculateDueDate('2026-11-01', 'net30') === '2026-12-01', 'Invoice: Net-30 due date correct');

$invStart = date('Y-m-01');
$invEnd   = date('Y-m-t');
$inv1 = $invSvc->generateForAdvertiser(3, $invStart, $invEnd, 'net15', 10.0, 0.0, 30, 1, 'admin');
assertTest($inv1['ok'] && $inv1['subtotal'] > 0 && $inv1['tax_amount'] > 0, 'Invoice: Generated with line items and 10% tax');
$invDup = $invSvc->generateForAdvertiser(3, $invStart, $invEnd, 'net15', 10.0);
assertTest(!$invDup['ok'] && !empty($invDup['duplicate']), 'Invoice: Duplicate billing period prevented');
assertTest($invSvc->processOverdueInvoices(date('Y-m-d', strtotime('+60 days'))) === 1, 'Invoice: Overdue detection transitions issued -> overdue');

// Crypto Payout with Mock Provider (tests approval, duplicate guard, timeout/ambiguous, webhook HMAC, replay, failure refund)
class MockCryptoProvider implements CryptoPayoutProviderInterface {
    public string $mode = 'success';
    public function getKey(): string { return 'mock_usdt'; }
    public function getSupportedNetworks(): array { return ['TRC20', 'ERC20', 'BEP20']; }
    public function initiatePayout(array $tx, array $credentials): array {
        if ($this->mode === 'timeout') return ['ok' => false, 'ambiguous' => true, 'error' => 'Gateway timeout 504'];
        if ($this->mode === 'reject')  return ['ok' => false, 'ambiguous' => false, 'error' => 'Insufficient hot wallet'];
        return ['ok' => true, 'ambiguous' => false, 'provider_tx_id' => 'prov_' . $tx['id'], 'tx_hash' => null, 'raw' => '{"status":"submitted"}'];
    }
    public function fetchStatus(string $providerTxId, array $credentials): array {
        return ['ok' => true, 'status' => 'confirmed', 'tx_hash' => '0xabc123confirmed'];
    }
    public function verifyWebhookSignature(string $rawBody, array $headers, string $webhookSecret): bool {
        return hash_equals(hash_hmac('sha256', $rawBody, $webhookSecret), (string)($headers['X-Sig'] ?? ''));
    }
}

$cryptoSvc = new CryptoPayoutService($pdo);
$mockProv = new MockCryptoProvider();
$cryptoSvc->registerProvider($mockProv);
$cryptoSvc->saveProviderConfig('mock_usdt', 'Mock USDT', 'key_123', 'sec_456', 'wh_secret_789', true, true, 1);

// Verify credentials stored encrypted
$pRow = $pdo->query("SELECT api_key_enc, webhook_secret_enc FROM crypto_payout_providers WHERE provider_key='mock_usdt'")->fetch();
assertTest(CryptoVault::isEncrypted($pRow['api_key_enc']) && !str_contains($pRow['api_key_enc'], 'key_123'), 'Crypto: Provider credentials encrypted at rest');

// Valid reserve & duplicate payout guard
$validTrc = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
$resPay = $cryptoSvc->createReservedPayout(2, 100.00, 'TRC20', $validTrc, 'mock_usdt', null, 'idem_payout_1');
assertTest($resPay['ok'] && $resPay['status'] === 'reserved', 'Crypto: Valid TRC20 payout reserved');
$dupPay = $cryptoSvc->createReservedPayout(2, 100.00, 'TRC20', $validTrc, 'mock_usdt', null, 'idem_payout_1');
assertTest(!$dupPay['ok'] && !empty($dupPay['duplicate']), 'Crypto: Duplicate payout request blocked');

// Execute payout -> status becomes 'submitted' (NOT confirmed yet)
$execPay = $cryptoSvc->approveAndExecute((int)$resPay['tx_id'], 1);
assertTest($execPay['ok'] && $execPay['status'] === 'submitted', 'Crypto: Initial provider response sets status=submitted (not prematurely confirmed)');

// Authenticated webhook settlement with blockchain confirmations + replay protection
$whPayload = json_encode(['event_id' => 'evt_1', 'uuid' => 'prov_' . $resPay['tx_id'], 'status' => 'confirmed', 'txid' => 'tron_tx_hash_999', 'confirmations' => 20]);
$whSig = hash_hmac('sha256', $whPayload, 'wh_secret_789');
$whBad = $cryptoSvc->handleWebhook('mock_usdt', $whPayload, ['X-Sig' => 'invalid_sig']);
assertTest(!$whBad['ok'] && $whBad['code'] === 403, 'Crypto: Invalid webhook signature rejected (403)');
$whOk = $cryptoSvc->handleWebhook('mock_usdt', $whPayload, ['X-Sig' => $whSig]);
assertTest($whOk['ok'] && $whOk['status'] === 'confirmed', 'Crypto: Valid webhook with confirmations finalizes settlement');
$whReplay = $cryptoSvc->handleWebhook('mock_usdt', $whPayload, ['X-Sig' => $whSig]);
assertTest(!$whReplay['ok'] && !empty($whReplay['replay']) && $whReplay['code'] === 409, 'Crypto: Webhook replay blocked (409)');

// Provider timeout -> ambiguous (blocks blind retry)
$mockProv->mode = 'timeout';
$resPay2 = $cryptoSvc->createReservedPayout(2, 50.00, 'ERC20', '0x742d35Cc6634C0532925a3b844Bc454e4438f44e', 'mock_usdt', null, 'idem_payout_2');
$execTimeout = $cryptoSvc->approveAndExecute((int)$resPay2['tx_id'], 1);
assertTest(!$execTimeout['ok'] && $execTimeout['status'] === 'ambiguous', 'Crypto: Provider timeout marks transaction ambiguous');
$blindRetry = $cryptoSvc->approveAndExecute((int)$resPay2['tx_id'], 1);
assertTest(!$blindRetry['ok'] && str_contains($blindRetry['error'], 'AMBIGUOUS'), 'Crypto: Blind retry on ambiguous transaction blocked');

// Definite rejection -> failed + automatic balance refund
$mockProv->mode = 'reject';
$balBefore = (float)$pdo->query("SELECT balance FROM users WHERE id=2")->fetchColumn();
$resPay3 = $cryptoSvc->createReservedPayout(2, 60.00, 'BEP20', '0x742d35Cc6634C0532925a3b844Bc454e4438f44e', 'mock_usdt', null, 'idem_payout_3');
$execReject = $cryptoSvc->approveAndExecute((int)$resPay3['tx_id'], 1);
$balAfter = (float)$pdo->query("SELECT balance FROM users WHERE id=2")->fetchColumn();
assertTest(!$execReject['ok'] && $execReject['status'] === 'failed' && abs($balAfter - $balBefore) < 0.001, 'Crypto: Failed payout automatically refunds reserved affiliate balance');

echo "\n=========================================\n";
echo "Total Tests: " . ($passed + $failed) . " | Passed: {$passed} | Failed: {$failed}\n";
echo "=========================================\n";
exit($failed > 0 ? 1 : 0);
