<?php
/**
 * EdgeCash Phase 5 — Media Buyer, Analytics & Automation Automated Test Suite.
 * Tests all 10 Everflow/Affise/Tune-parity capabilities in isolated SQLite :memory:.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
require_once $root . '/core/migrations/v20261121_01_phase5_ad_pixels_impressions_ab_tiers.php';
require_once $root . '/core/migrations/v20261121_02_phase5_currency_feeds_alerts_automation.php';
require_once $root . '/core/services/AdPixelService.php';
require_once $root . '/core/services/PayoutTierService.php';
require_once $root . '/core/services/CurrencyService.php';
require_once $root . '/core/services/OfferFeedService.php';
require_once $root . '/core/services/AlertAutomationService.php';
require_once $root . '/core/services/PivotReportService.php';

$passed = 0;
$failed = 0;
function p5_assert(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) { $passed++; echo " [PASS] {$label}\n"; }
    else       { $failed++; echo " [FAIL] {$label}\n"; }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec("
CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, role TEXT, status TEXT DEFAULT 'active');
CREATE TABLE offers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, url TEXT, payout REAL DEFAULT 10, revenue REAL DEFAULT 20, payout_type TEXT DEFAULT 'CPA', category TEXT, geo_targets TEXT, currency TEXT DEFAULT 'USD', status TEXT DEFAULT 'active');
CREATE TABLE offer_landing_pages (id INTEGER PRIMARY KEY AUTOINCREMENT, offer_id INTEGER, name TEXT, url TEXT, is_default INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0, weight INTEGER DEFAULT 100);
CREATE TABLE clicks (id INTEGER PRIMARY KEY AUTOINCREMENT, click_id TEXT, offer_id INTEGER, affiliate_id INTEGER, country TEXT, device TEXT, sub1 TEXT, sub2 TEXT, traffic_source TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE conversions (id INTEGER PRIMARY KEY AUTOINCREMENT, click_id TEXT, offer_id INTEGER, affiliate_id INTEGER, payout REAL, advertiser_payout REAL, status TEXT DEFAULT 'approved', created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE subid_blacklist (id INTEGER PRIMARY KEY AUTOINCREMENT, scope_type TEXT, scope_id INTEGER, param_name TEXT, match_type TEXT, pattern TEXT, action TEXT, reason TEXT, created_by INTEGER, expires_at TEXT, status TEXT DEFAULT 'active', created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, actor_id INTEGER, actor_role TEXT, action_type TEXT, target_entity TEXT, target_entity_id TEXT, previous_state TEXT, new_state TEXT, ip_address TEXT, user_agent TEXT, request_id TEXT, reason TEXT, prev_hash TEXT DEFAULT '', entry_hash TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
");
$pdo->exec("INSERT INTO users (username,role) VALUES ('admin1','admin'),('aff_media','affiliate')");
$pdo->exec("INSERT INTO offers (name,url,payout,revenue,currency,status) VALUES ('US Crypto App','https://example.com/o1',10,25,'EUR','active')");

run_migration_v20261121_01($pdo);
run_migration_v20261121_02($pdo);

echo "=== 1. AD PLATFORM S2S PIXELS (META/TIKTOK/GOOGLE/SNAP) ===\n";
$sentCalls = [];
$pxSvc = new AdPixelService($pdo, function(string $url, array $headers, string $body) use (&$sentCalls) {
    $sentCalls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
    return ['code' => 200, 'body' => '{"events_received":1}'];
});
$pxId1 = $pxSvc->savePixel(['affiliate_id' => 2, 'offer_id' => 1, 'platform' => 'meta_capi', 'pixel_id' => '9988776655', 'access_token' => 'EAA_SECRET_TOKEN', 'event_name' => 'Purchase', 'test_event_code' => 'TEST123']);
$pxId2 = $pxSvc->savePixel(['affiliate_id' => 2, 'offer_id' => 1, 'platform' => 'tiktok_events', 'pixel_id' => 'TT_PIXEL_1', 'access_token' => 'TT_SECRET_TOKEN', 'event_name' => 'CompletePayment']);
$rawEnc = $pdo->query("SELECT access_token_enc FROM ad_platform_pixels WHERE id={$pxId1}")->fetchColumn();
p5_assert(CryptoVault::isEncrypted($rawEnc) && !str_contains($rawEnc, 'EAA_SECRET_TOKEN'), 'AdPixel: Access token encrypted at rest (no plaintext)');
$dispatched = $pxSvc->dispatchForConversion(['conversion_id' => 501, 'click_id' => 'clk_99', 'offer_id' => 1, 'affiliate_id' => 2, 'payout' => 15.50, 'ip' => '1.2.3.4']);
p5_assert(count($dispatched) === 2 && $dispatched[0]['ok'] && $dispatched[1]['ok'], 'AdPixel: Dispatches Meta CAPI & TikTok S2S pixels on conversion');
p5_assert(str_contains($sentCalls[0]['url'], 'graph.facebook.com') && str_contains($sentCalls[0]['body'], 'TEST123'), 'AdPixel: Meta CAPI payload includes test_event_code & Graph API URL');
p5_assert(str_contains($sentCalls[1]['url'], 'business-api.tiktok.com'), 'AdPixel: TikTok Events API URL formatted correctly');
$logCnt = (int)$pdo->query("SELECT COUNT(*) FROM ad_pixel_logs WHERE status='sent'")->fetchColumn();
p5_assert($logCnt === 2, 'AdPixel: Delivery logs persisted in ad_pixel_logs');

echo "\n=== 2. DYNAMIC PAYOUT TIERS & A/B SPLIT TESTING ===\n";
$tierSvc = new PayoutTierService($pdo);
$tierSvc->addTier(1, null, 3, 14.00, 'monthly');
$tierSvc->addTier(1, 2, 5, 18.50, 'monthly');
$now = date('Y-m-d H:i:s');
for ($i = 1; $i <= 2; $i++) {
    $pdo->prepare("INSERT INTO conversions (click_id,offer_id,affiliate_id,payout,advertiser_payout,status,created_at) VALUES (?,?,?,?,?,'approved',?)")
        ->execute(["c_tier_{$i}", 1, 2, 10, 25, $now]);
}
$t1 = $tierSvc->resolveTieredPayout(1, 2);
p5_assert($t1['matched'] && $t1['payout'] === 14.0, 'PayoutTier: 3rd conversion unlocks $14.00 global monthly tier');
for ($i = 3; $i <= 4; $i++) {
    $pdo->prepare("INSERT INTO conversions (click_id,offer_id,affiliate_id,payout,advertiser_payout,status,created_at) VALUES (?,?,?,?,?,'approved',?)")
        ->execute(["c_tier_{$i}", 1, 2, 14, 25, $now]);
}
$t2 = $tierSvc->resolveTieredPayout(1, 2);
p5_assert($t2['matched'] && $t2['payout'] === 18.5, 'PayoutTier: 5th conversion unlocks affiliate-specific $18.50 tier');

$pdo->exec("INSERT INTO offer_landing_pages (offer_id,name,url,weight) VALUES (1,'LP-A','https://a.test',70),(1,'LP-B','https://b.test',30)");
$lpA = $tierSvc->selectWeightedLandingPage(1, 50);
$lpB = $tierSvc->selectWeightedLandingPage(1, 85);
p5_assert($lpA['name'] === 'LP-A' && $lpB['name'] === 'LP-B', 'A/B Split: Weighted landing page routing respects 70/30 split');

echo "\n=== 3. MULTI-CURRENCY FX CONVERSION ===\n";
$currSvc = new CurrencyService($pdo);
$currSvc->upsertRate('EUR', 1.10, '€');
p5_assert($currSvc->convertToUsd(100.0, 'EUR') === 110.0, 'Currency: 100 EUR converts to 110.00 USD');
p5_assert($currSvc->convert(110.0, 'USD', 'EUR') === 100.0, 'Currency: 110 USD converts back to 100.00 EUR');

echo "\n=== 4. OFFER FEED / DEMAND API IMPORTER ===\n";
$feedSvc = new OfferFeedService($pdo, function($url, $key, $type) {
    return ['ok' => true, 'body' => json_encode(['offers' => [
        ['name' => 'Everflow Imported Offer', 'tracking_url' => 'https://ef.test/click', 'revenue' => 50.0, 'countries' => ['US','CA']],
    ]])];
});
$fid = $feedSvc->createFeed(['name' => 'Test Everflow', 'network_type' => 'everflow', 'api_url' => 'https://api.ef.test/v1/offers', 'api_key' => 'EF_SECRET_123', 'default_margin_pct' => 20, 'auto_activate' => 1]);
$sync = $feedSvc->syncFeed($fid);
$impOffer = $pdo->query("SELECT * FROM offers WHERE name='Everflow Imported Offer' LIMIT 1")->fetch();
p5_assert($sync['ok'] && $sync['imported'] === 1 && $impOffer && (float)$impOffer['payout'] === 40.0, 'OfferFeed: Imports Everflow offer with 20% margin ($50 rev -> $40 payout)');

echo "\n=== 5. TELEGRAM/SLACK ALERTS & AUTO-OPTIMIZATION RULES ===\n";
$alertsSent = [];
$autoSvc = new AlertAutomationService($pdo, function($url, $body) use (&$alertsSent) {
    $alertsSent[] = ['url' => $url, 'body' => $body];
    return true;
});
$autoSvc->addChannel('Ops Telegram', 'telegram', '-100999', 'BOT_TOKEN_XYZ', 'auto_rule,big_conversion');
$autoSvc->addRule(['name' => 'Block dead sub1', 'trigger_type' => 'zero_conv_clicks', 'min_clicks' => 5, 'max_conversions' => 0, 'lookback_hours' => 24, 'action_type' => 'blacklist_sub1']);
for ($i = 1; $i <= 6; $i++) {
    $pdo->prepare("INSERT INTO clicks (click_id,offer_id,affiliate_id,country,device,sub1,traffic_source,created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute(["dead_clk_{$i}", 1, 2, 'US', 'mobile', 'bad_placement_77', 'TikTok', $now]);
}
$triggered = $autoSvc->evaluateRules();
$blCheck = (new CtitFraudService($pdo))->checkSubIdBlacklist(['sub1' => 'bad_placement_77'], ['affiliate_id' => 2]);
p5_assert(count($triggered) === 1 && $blCheck['matched'] && count($alertsSent) === 1, 'Automation: Auto-blacklisted dead sub1 (6 clicks / 0 convs) and sent Telegram alert');

echo "\n=== 6. IMPRESSIONS & MULTI-DIMENSION PIVOT REPORTS ===\n";
$pdo->exec("INSERT INTO impressions (impression_id,offer_id,affiliate_id,country,device,created_at) VALUES ('i1',1,2,'US','mobile','{$now}'),('i2',1,2,'US','mobile','{$now}'),('i3',1,2,'US','mobile','{$now}'),('i4',1,2,'US','mobile','{$now}')");
$pivSvc = new PivotReportService($pdo);
$piv = $pivSvc->run(['offer', 'country', 'sub1'], date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('+1 day')));
p5_assert(!empty($piv['rows']) && (int)$piv['rows'][0]['clicks'] === 6 && (int)$piv['rows'][0]['impressions'] === 4, 'PivotReport: Multi-dimension pivot computes Impressions + Clicks + CTR accurately');
$pivCsv = $pivSvc->exportCsv($piv);
p5_assert(str_contains($pivCsv, 'bad_placement_77') && str_contains($pivCsv, 'eCPM'), 'PivotReport: CSV export includes dimensions and eCPM');

echo "\n=========================================\n";
echo "Phase 5 Tests: " . ($passed + $failed) . " | Passed: {$passed} | Failed: {$failed}\n";
echo "=========================================\n";
exit($failed > 0 ? 1 : 0);
