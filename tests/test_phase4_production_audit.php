<?php
/**
 * EdgeCash Phase 4 — Independent Production Readiness, Security & Benchmark Audit Suite.
 * Covers Phase 4B–4K edge cases, all Phase 4A discrepancy fixes, and measured local micro-benchmarks.
 * NEVER sends real crypto transactions or mutates production databases (uses isolated SQLite :memory:).
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
require_once $root . '/core/services/CryptoVault.php';
require_once $root . '/core/services/AuditService.php';
require_once $root . '/core/services/TwoFactorService.php';
require_once $root . '/core/services/CtitFraudService.php';
require_once $root . '/core/services/PromoCodeService.php';
require_once $root . '/core/services/CreativeService.php';
require_once $root . '/core/services/TargetingService.php';
require_once $root . '/core/services/AdvertiserWalletService.php';
require_once $root . '/core/services/InvoiceService.php';
require_once $root . '/core/services/CryptoPayoutService.php';

$passed = 0;
$failed = 0;
function p4_assert(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo " [PASS] {$label}\n";
    } else {
        $failed++;
        echo " [FAIL] {$label}\n";
    }
}

// Isolated in-memory DB
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec("
CREATE TABLE settings (setting_key TEXT PRIMARY KEY, setting_value TEXT);
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT, email TEXT, role TEXT, status TEXT DEFAULT 'active',
    balance REAL DEFAULT 0, total_earned REAL DEFAULT 0,
    two_fa_enabled INTEGER DEFAULT 0, two_fa_secret TEXT DEFAULT NULL,
    two_fa_secret_enc TEXT DEFAULT NULL, two_fa_confirmed_at TEXT DEFAULT NULL,
    two_fa_enforced INTEGER DEFAULT 0, last_reauth_at TEXT DEFAULT NULL,
    last_login_ip TEXT DEFAULT NULL, payment_terms TEXT DEFAULT 'net30'
);
CREATE TABLE offers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT, advertiser_id INTEGER, payout REAL DEFAULT 10, revenue REAL DEFAULT 20,
    payout_type TEXT DEFAULT 'CPA', revshare_percentage REAL DEFAULT 0,
    visibility TEXT DEFAULT 'public', status TEXT DEFAULT 'active',
    auto_paused_reason TEXT DEFAULT NULL, auto_paused_at TEXT DEFAULT NULL
);
CREATE TABLE campaigns (id INTEGER PRIMARY KEY AUTOINCREMENT, offer_id INTEGER, affiliate_id INTEGER, status TEXT DEFAULT 'active');
CREATE TABLE conversions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    click_id TEXT, offer_id INTEGER, affiliate_id INTEGER, advertiser_id INTEGER,
    payout REAL, advertiser_payout REAL, status TEXT DEFAULT 'approved',
    transaction_id TEXT DEFAULT NULL, balance_credited INTEGER DEFAULT 0,
    ctit_seconds INTEGER DEFAULT NULL, ctit_status TEXT DEFAULT NULL, review_status TEXT DEFAULT NULL,
    promo_code TEXT DEFAULT NULL, attribution_source TEXT DEFAULT 'click',
    billing_tx_id TEXT DEFAULT NULL, billed_at TEXT DEFAULT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE payment_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, affiliate_id INTEGER, amount REAL, status TEXT DEFAULT 'pending', processed_at TEXT, notes TEXT);
CREATE TABLE user_2fa_recovery_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, code_hash TEXT, used_at TEXT DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE user_trusted_devices (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, token_hash TEXT UNIQUE, device_label TEXT, ip TEXT, user_agent TEXT, expires_at TEXT, last_used_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE user_2fa_used_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, time_step INTEGER, code_hash TEXT, expires_at TEXT, UNIQUE(user_id, time_step));
CREATE TABLE user_2fa_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, ip TEXT, success INTEGER DEFAULT 0, attempted_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, actor_id INTEGER, actor_role TEXT, action_type TEXT,
    target_entity TEXT, target_entity_id TEXT, previous_state TEXT, new_state TEXT,
    ip_address TEXT, user_agent TEXT, request_id TEXT, reason TEXT,
    prev_hash TEXT DEFAULT '', entry_hash TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE ctit_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT, scope_type TEXT, scope_id INTEGER,
    min_ctit_seconds INTEGER DEFAULT 3, max_attribution_seconds INTEGER DEFAULT 2592000,
    action_short TEXT DEFAULT 'flag', action_expired TEXT DEFAULT 'flag',
    score_penalty INTEGER DEFAULT 35, repeat_threshold INTEGER DEFAULT 3,
    status TEXT DEFAULT 'active', created_by INTEGER
);
CREATE TABLE subid_blacklist (
    id INTEGER PRIMARY KEY AUTOINCREMENT, scope_type TEXT, scope_id INTEGER,
    param_name TEXT, match_type TEXT, pattern TEXT, action TEXT,
    reason TEXT, created_by INTEGER, expires_at TEXT, status TEXT DEFAULT 'active',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE promo_codes (
    id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, affiliate_id INTEGER, offer_id INTEGER,
    advertiser_id INTEGER, commission_type TEXT DEFAULT 'offer_default', commission_value REAL DEFAULT 0,
    start_date TEXT, expires_at TEXT, usage_limit INTEGER, conversion_limit INTEGER,
    usage_count INTEGER DEFAULT 0, conversion_count INTEGER DEFAULT 0,
    attribution_window_days INTEGER DEFAULT 30, conflict_policy TEXT DEFAULT 'click_id_first',
    metadata_json TEXT, status TEXT DEFAULT 'active', created_by INTEGER
);
CREATE TABLE promo_attribution_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, promo_code_id INTEGER, code TEXT, conversion_id INTEGER,
    click_id TEXT, affiliate_id INTEGER, offer_id INTEGER, attribution_source TEXT,
    conflict_detected INTEGER DEFAULT 0, conflict_resolution TEXT, decision_notes TEXT
);
CREATE TABLE creatives (
    id INTEGER PRIMARY KEY AUTOINCREMENT, offer_id INTEGER, title TEXT, creative_type TEXT,
    format_size TEXT, width INTEGER, height INTEGER, file_path TEXT, file_mime TEXT,
    file_size INTEGER, sha256_hash TEXT, content_body TEXT, email_subject TEXT,
    geo_targets TEXT, device_targets TEXT, tags TEXT, category TEXT, expires_at TEXT,
    status TEXT DEFAULT 'active', created_by INTEGER
);
CREATE TABLE advertiser_wallets (
    id INTEGER PRIMARY KEY AUTOINCREMENT, advertiser_id INTEGER UNIQUE, available_balance REAL DEFAULT 0,
    reserved_balance REAL DEFAULT 0, total_deposited REAL DEFAULT 0, total_spent REAL DEFAULT 0,
    currency TEXT DEFAULT 'USD', low_balance_threshold REAL DEFAULT 50,
    low_balance_notified_at TEXT DEFAULT NULL, auto_pause_enabled INTEGER DEFAULT 1, updated_at TEXT
);
CREATE TABLE advertiser_deposits (
    id INTEGER PRIMARY KEY AUTOINCREMENT, advertiser_id INTEGER, amount REAL, payment_method TEXT,
    reference_code TEXT, status TEXT DEFAULT 'pending', approved_by INTEGER, approved_at TEXT, notes TEXT
);
CREATE TABLE ledger_entries (
    id INTEGER PRIMARY KEY AUTOINCREMENT, transaction_id TEXT UNIQUE, debit_account TEXT, credit_account TEXT,
    amount REAL, currency TEXT DEFAULT 'USD', reference_type TEXT, reference_id TEXT,
    transaction_type TEXT, status TEXT DEFAULT 'posted', idempotency_key TEXT UNIQUE, notes TEXT
);
CREATE TABLE advertiser_invoices (
    id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_number TEXT UNIQUE, advertiser_id INTEGER,
    payment_terms TEXT DEFAULT 'net30', period_start TEXT, period_end TEXT,
    subtotal REAL DEFAULT 0, refunds_total REAL DEFAULT 0, adjustments_total REAL DEFAULT 0,
    tax_rate REAL DEFAULT 0, tax_amount REAL DEFAULT 0, total_due REAL DEFAULT 0,
    amount_paid REAL DEFAULT 0, currency TEXT DEFAULT 'USD', due_date TEXT,
    status TEXT DEFAULT 'issued', line_items_json TEXT, notes TEXT, last_reminder_at TEXT,
    UNIQUE(advertiser_id, period_start, period_end)
);
CREATE TABLE crypto_payout_providers (
    id INTEGER PRIMARY KEY AUTOINCREMENT, provider_key TEXT UNIQUE, display_name TEXT,
    api_key_enc TEXT, api_secret_enc TEXT, webhook_secret_enc TEXT,
    is_enabled INTEGER DEFAULT 0, sandbox_mode INTEGER DEFAULT 1, updated_at TEXT
);
CREATE TABLE crypto_payout_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT, payment_request_id INTEGER, affiliate_id INTEGER,
    provider_key TEXT, idempotency_key TEXT UNIQUE, amount_usd REAL, network TEXT,
    wallet_address TEXT, provider_tx_id TEXT, tx_hash TEXT, confirmations INTEGER DEFAULT 0,
    required_confirmations INTEGER DEFAULT 12, status TEXT DEFAULT 'reserved',
    failure_reason TEXT, raw_response TEXT, updated_at TEXT
);
CREATE TABLE crypto_webhook_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT, provider_key TEXT, event_id TEXT UNIQUE,
    signature_valid INTEGER DEFAULT 0, payload_hash TEXT
);
");

$pdo->exec("INSERT INTO users (username,email,role,status,balance) VALUES
 ('admin1','admin@ec.test','admin','active',0),
 ('aff1','aff1@ec.test','affiliate','active',500),
 ('adv1','adv1@ec.test','advertiser','active',0),
 ('mgr1','mgr1@ec.test','manager','active',0)");
$pdo->exec("INSERT INTO offers (name,advertiser_id,payout,revenue,visibility,status) VALUES
 ('Public Offer',3,10,25,'public','active'),
 ('Private Offer',3,15,35,'private','active')");

echo "=== PHASE 4B: CRYPTO VAULT & KEY STRENGTH ===\n";
$strongKey = str_repeat('K', 40);
$weakKey   = 'short123';
p4_assert(CryptoVault::validateKeyStrength($strongKey) === true, 'CryptoVault: 40-byte key passes >= 32 byte strength check');
p4_assert(CryptoVault::validateKeyStrength($weakKey) === false, 'CryptoVault: 8-byte weak key fails strength check');
$status = CryptoVault::getKeyStatus($strongKey);
p4_assert($status['configured'] && $status['strong'] && !$status['using_fallback'] && !isset($status['key']), 'CryptoVault: getKeyStatus exposes metadata only (never key material)');
$ct = CryptoVault::encrypt('top-secret-seed', $strongKey);
p4_assert(CryptoVault::decrypt($ct, $strongKey) === 'top-secret-seed', 'CryptoVault: AES-256-GCM round-trip succeeds');
p4_assert(CryptoVault::decrypt($ct, str_repeat('X', 40)) === null, 'CryptoVault: wrong key cleanly returns null');
p4_assert(CryptoVault::decrypt('ecv1:not-valid-base64!!!', $strongKey) === null, 'CryptoVault: malformed ciphertext cleanly returns null');
p4_assert(CryptoVault::decrypt('plaintext_without_prefix', $strongKey) === null, 'CryptoVault: unprefixed plaintext rejected by decrypt');

echo "\n=== PHASE 4D: 2FA MANDATORY ENFORCEMENT & RE-AUTH ===\n";
foreach (['admin/index.php', 'affiliate/index.php', 'advertiser/index.php', 'manager/index.php'] as $router) {
    $src = file_get_contents($root . '/' . $router);
    p4_assert(str_contains($src, "require_2fa_enrollment"), "Router {$router} enforces mandatory 2FA enrollment guard");
}
p4_assert(TwoFactorService::hasRecentAuth(time() - 60) === true, '2FA: hasRecentAuth true within 15-min window');
p4_assert(TwoFactorService::hasRecentAuth(time() - 1200) === false, '2FA: hasRecentAuth false after 15-min window');
$tfa = new TwoFactorService($pdo);
for ($i = 0; $i < 5; $i++) $tfa->recordAttempt(1, '198.51.100.5', false);
p4_assert($tfa->isRateLimited(1, '198.51.100.5') === true, '2FA: Rate limit blocks after 5 failed attempts');
$devTok = $tfa->createTrustedDevice(1, '198.51.100.5', 'Mozilla/5.0');
p4_assert($tfa->isTrustedDevice(1, $devTok) === true, '2FA: Trusted device valid before expiry');
$pdo->exec("UPDATE user_trusted_devices SET expires_at='2020-01-01 00:00:00' WHERE user_id=1");
p4_assert($tfa->isTrustedDevice(1, $devTok) === false, '2FA: Expired trusted device rejected');

echo "\n=== PHASE 4E: CTIT EDGE CASES, SUB-ID SCOPES & PROMO CONFLICTS ===\n";
$miss = CtitFraudService::calculateCtitSafe(null);
p4_assert(!$miss['valid'] && $miss['anomaly'] === 'missing_click_timestamp', 'CTIT: Missing click timestamp flagged safely (no false 0s reject)');
$bad = CtitFraudService::calculateCtitSafe('not-a-timestamp');
p4_assert(!$bad['valid'] && $bad['anomaly'] === 'invalid_click_timestamp', 'CTIT: Invalid click timestamp flagged safely');
$fut = CtitFraudService::calculateCtitSafe('2026-11-21 12:05:00', '2026-11-21 12:00:00');
p4_assert(!$fut['valid'] && $fut['anomaly'] === 'future_click_timestamp', 'CTIT: Future click timestamp flagged safely');
$okCtit = CtitFraudService::calculateCtitSafe('2026-11-21 12:00:00', '2026-11-21 12:00:45');
p4_assert($okCtit['valid'] && $okCtit['ctit_seconds'] === 45, 'CTIT: Valid 45s CTIT calculated accurately');

$ctitSvc = new CtitFraudService($pdo);
$ctitSvc->addBlacklistEntry(['scope_type' => 'advertiser', 'scope_id' => 3, 'param_name' => 'sub2', 'match_type' => 'prefix', 'pattern' => 'bot_', 'action' => 'reject_conversion']);
$ctitSvc->addBlacklistEntry(['scope_type' => 'offer', 'scope_id' => 1, 'param_name' => 'any', 'match_type' => 'wildcard', 'pattern' => '*farm*', 'action' => 'flag_conversion']);
$hAdv = $ctitSvc->checkSubIdBlacklist(['sub2' => 'bot_991'], ['advertiser_id' => 3]);
p4_assert($hAdv['matched'] && $hAdv['action'] === 'reject_conversion', 'Sub-ID: Advertiser-scoped prefix rule triggers reject_conversion');
$hOff = $ctitSvc->checkSubIdBlacklist(['sub4' => 'click_farm_7'], ['offer_id' => 1]);
p4_assert($hOff['matched'] && $hOff['action'] === 'flag_conversion', 'Sub-ID: Offer-scoped wildcard rule triggers flag_conversion');

$pbSrc = file_get_contents($root . '/postback/index.php');
p4_assert(str_contains($pbSrc, 'checkSubIdBlacklist') && str_contains($pbSrc, 'resolveConflict'), 'Postback: Integrates conversion-time Sub-ID blacklist and click+promo conflict resolution');

$promoSvc = new PromoCodeService($pdo);
$promoSvc->create(['code' => 'CONFLICT99', 'affiliate_id' => 2, 'offer_id' => 1, 'conflict_policy' => 'reject_conflict']);
$rej = $promoSvc->recordPromoConversion('CONFLICT99', 25.0, 'TX_CONF_1', ['click_id' => 'clk_other', 'affiliate_id' => 99, 'offer_id' => 1]);
p4_assert(!$rej['ok'] && !empty($rej['conflict']), 'Promo: reject_conflict policy blocks conflicting click/promo attribution');

echo "\n=== PHASE 4F: WALLET RESERVATION, MANUAL DEBIT & RECONCILIATION ===\n";
$walletSvc = new AdvertiserWalletService($pdo);
$walletSvc->creditWallet(3, 100.00, 'deposit', 'wire', 'W1', 'p4_dep_1', 1, 'admin', 'Initial');
$rsv = $walletSvc->reserveBalance(3, 30.00);
p4_assert($rsv['ok'] && $rsv['available_balance'] === 70.0 && $rsv['reserved_balance'] === 30.0, 'Wallet: Reserve $30 moves available $100 -> $70, reserved -> $30');
$rec1 = $walletSvc->reconcileWallet(3);
p4_assert($rec1['reconciled'] && $rec1['wallet_balance'] === 100.0, 'Wallet: Reconciliation stays balanced ($100) while funds are reserved');
$rel = $walletSvc->releaseReservation(3, 30.00);
p4_assert($rel['ok'] && $rel['available_balance'] === 100.0 && $rel['reserved_balance'] === 0.0, 'Wallet: Release reservation restores available $100');
$deb = $walletSvc->debitAdjustment(3, 25.00, 'p4_deb_1', 1, 'admin', 'Chargeback fee');
p4_assert($deb['ok'] && $deb['balance'] === 75.0, 'Wallet: Manual debit adjustment deducts $25 with double-entry ledger');
$overDeb = $walletSvc->debitAdjustment(3, 999.00, 'p4_deb_over', 1, 'admin', 'Overdraft attempt');
p4_assert(!$overDeb['ok'] && $overDeb['error'] === 'INSUFFICIENT_ADVERTISER_BALANCE', 'Wallet: Manual debit rejects negative-balance overdraft');
$rec2 = $walletSvc->reconcileWallet(3);
p4_assert($rec2['reconciled'] && $rec2['ledger_balance'] === 75.0, 'Wallet: Post-debit double-entry ledger reconciles to $75.00');

echo "\n=== PHASE 4G & 4I: INVOICING EXPORTS & CRON FLOCK CONCURRENCY LOCKS ===\n";
$invSvc = new InvoiceService($pdo);
$pdo->exec("INSERT INTO conversions (click_id,offer_id,affiliate_id,advertiser_id,payout,advertiser_payout,status,created_at) VALUES ('c_inv_1',1,2,3,10,25,'approved','2026-10-15 10:00:00')");
$inv = $invSvc->generateForAdvertiser(3, '2026-10-01', '2026-10-31', 'custom', 5.0, 0.0, 10, 1, 'admin');
p4_assert($inv['ok'] && $inv['due_date'] === '2026-11-10', 'Invoice: Custom 10-day payment terms computes exact due date');
$csv = $invSvc->exportCsv(3);
p4_assert(str_contains($csv, $inv['invoice_number']), 'Invoice: CSV export includes generated invoice');
$html = $invSvc->renderPrintableHtml($pdo->query("SELECT * FROM advertiser_invoices WHERE id=" . $inv['invoice_id'])->fetch(), ['username' => 'adv1', 'email' => 'adv1@ec.test']);
p4_assert(str_contains($html, $inv['invoice_number']) && str_contains($html, 'window.print()'), 'Invoice: Printable HTML/PDF view renders cleanly');

foreach (['cron/generate_advertiser_invoices.php', 'cron/reconcile_crypto_payouts.php'] as $cronFile) {
    $cSrc = file_get_contents($root . '/' . $cronFile);
    p4_assert(str_contains($cSrc, 'flock(') && str_contains($cSrc, 'LOCK_EX | LOCK_NB'), "Cron {$cronFile} enforces non-blocking flock() concurrency lock");
}

echo "\n=== PHASE 4H: CRYPTO PAYOUT EDGE CASES ===\n";
$cpSvc = new CryptoPayoutService($pdo);
$badNet = $cpSvc->createReservedPayout(2, 100.0, 'SOLANA', 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE');
p4_assert(!$badNet['ok'], 'Crypto: Unsupported network (SOLANA) rejected');
$lowBal = $cpSvc->createReservedPayout(2, 9999.0, 'TRC20', 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE');
p4_assert(!$lowBal['ok'] && str_contains($lowBal['error'], 'Insufficient'), 'Crypto: Insufficient affiliate balance rejected');
$belowMin = $cpSvc->createReservedPayout(2, 10.0, 'TRC20', 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE', 'cryptomus', null, null, 50.0);
p4_assert(!$belowMin['ok'], 'Crypto: Below minimum payout threshold rejected');
$unapproved = $cpSvc->approveAndExecute(99999, 1);
p4_assert(!$unapproved['ok'], 'Crypto: Non-existent payout execution rejected');

echo "\n=== PHASE 4J: API V3 RBAC & OFFERS TARGETING FORM ===\n";
$apiSrc = file_get_contents($root . '/api/index.php');
p4_assert(str_contains($apiSrc, "o.visibility='public' OR c.id IS NOT NULL"), 'API v3: GET /api/v1/creatives enforces affiliate public/approved-campaign RBAC');
$offersSrc = file_get_contents($root . '/admin/pages/offers.php');
p4_assert(
    str_contains($offersSrc, 'name="os_targets"') &&
    str_contains($offersSrc, 'name="browser_targets"') &&
    str_contains($offersSrc, 'name="language_targets"') &&
    str_contains($offersSrc, 'name="isp_targets"') &&
    str_contains($offersSrc, 'name="dayparting_json"'),
    'Admin Offers UI: All 5 enterprise targeting/dayparting form inputs present in HTML'
);

echo "\n=== PHASE 4K: MEASURED LOCAL EXECUTION BENCHMARKS ===\n";
$offerSample = [
    'geo_targets' => 'US,CA,GB', 'device_targets' => 'mobile,desktop', 'os_targets' => 'iOS,Android',
    'browser_targets' => 'Chrome,Safari', 'language_targets' => 'en,es', 'language_exclude' => 'ru',
    'isp_targets' => 'Verizon,Comcast', 'schedule_timezone' => 'America/New_York',
    'dayparting_json' => json_encode([['days' => [1,2,3,4,5], 'start' => '09:00', 'end' => '18:00']]),
];
$visitorSample = [
    'country' => 'US', 'device' => 'mobile', 'os' => 'iOS', 'browser' => 'Safari',
    'accept_language' => 'en-US,en;q=0.9', 'isp' => 'Verizon Wireless',
];
$fixedDt = new DateTimeImmutable('2026-07-08 14:30:00', new DateTimeZone('UTC'));

$t0 = hrtime(true);
for ($i = 0; $i < 1000; $i++) TargetingService::evaluate($offerSample, $visitorSample, $fixedDt);
$targetingMs = (hrtime(true) - $t0) / 1e6;

$t0 = hrtime(true);
for ($i = 0; $i < 200; $i++) $ctitSvc->evaluateCtit(12, ['offer_id' => 1, 'affiliate_id' => 2, 'advertiser_id' => 3]);
$ctitMs = (hrtime(true) - $t0) / 1e6;

$auditSvc = new AuditService($pdo);
$t0 = hrtime(true);
for ($i = 0; $i < 100; $i++) $auditSvc->log(1, 'admin', 'bench.op', 'offer', (string)$i, null, ['i' => $i], 'bench');
$auditMs = (hrtime(true) - $t0) / 1e6;

$chain = $auditSvc->verifyChain(500);
p4_assert($chain['valid'] && $chain['checked'] >= 100, 'Audit: Hash chain remains valid across 100+ rapid appends');

echo sprintf(" [BENCH] TargetingService::evaluate (1,000 runs): %.2f ms (%.3f ms/eval)\n", $targetingMs, $targetingMs / 1000);
echo sprintf(" [BENCH] CtitFraudService::evaluateCtit (200 runs): %.2f ms (%.3f ms/eval)\n", $ctitMs, $ctitMs / 200);
echo sprintf(" [BENCH] AuditService::log hash-chain (100 runs): %.2f ms (%.3f ms/write)\n", $auditMs, $auditMs / 100);

echo "\n=========================================\n";
echo "Phase 4 Audit Tests: " . ($passed + $failed) . " | Passed: {$passed} | Failed: {$failed}\n";
echo "=========================================\n";
exit($failed > 0 ? 1 : 0);
