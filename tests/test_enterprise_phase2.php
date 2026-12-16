<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
// Test Suite: Enterprise Phase 2 Validation
// Tests Smart Traffic Routing, Auto-Optimization (EPC / CR), Geo/Device Priority, and Failover Cap Routing.

$passed = 0;
$failed = 0;

function assertTest(string $name, bool $condition, string $detail = ''): void {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo " [PASS] $name\n";
    } else {
        $failed++;
        echo " [FAIL] $name: $detail\n";
    }
}

echo "=== Enterprise Phase 2 Test Suite ===\n\n";

require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/tracker.php';
require_once __DIR__ . '/../core/migrations/v20261119_02_enterprise_phase2.php';

// ── 1. Migration & Method Existence ───────────────────────────────────────────
assertTest("Migration function defined", function_exists('run_migration_v20261119_02'));
assertTest("Tracker::isOfferCapReached exists", method_exists('Tracker', 'isOfferCapReached'));
assertTest("Tracker::resolveFailover exists", method_exists('Tracker', 'resolveFailover'));
assertTest("Tracker::selectSmartlinkOffer exists", method_exists('Tracker', 'selectSmartlinkOffer'));

// ── 2. Smartlink Auto-Optimization (EPC & CR) ─────────────────────────────────
echo "\n--- Smartlink Auto-Optimization Engine ---\n";

$offers = [
    ['offer_id' => 101, 'weight' => 50, 'geo_targets' => 'US,CA', 'device_targets' => 'mobile'],
    ['offer_id' => 102, 'weight' => 50, 'geo_targets' => 'GB,DE', 'device_targets' => 'desktop'],
    ['offer_id' => 103, 'weight' => 50, 'geo_targets' => 'ALL',   'device_targets' => 'mobile,desktop'],
];

$statsEpc = [
    101 => ['clicks' => 200, 'convs' => 10, 'epc' => 0.15, 'cr' => 5.0],
    102 => ['clicks' => 200, 'convs' => 40, 'epc' => 0.85, 'cr' => 20.0], // Winner for both EPC & CR
    103 => ['clicks' => 200, 'convs' => 5,  'epc' => 0.05, 'cr' => 2.5],
];

// Test EPC Auto: over 100 runs, Offer 102 should win the majority (~75%)
$epcWins = 0;
for ($i = 0; $i < 100; $i++) {
    $sel = Tracker::selectSmartlinkOffer($offers, 'epc_auto', ['country' => 'US'], ['device' => 'mobile'], $statsEpc);
    if ((int)$sel['offer_id'] === 102) $epcWins++;
}
assertTest("epc_auto: Highest EPC offer (102) wins majority ($epcWins/100)", $epcWins >= 55, "Got $epcWins/100");

// Test CR Auto: over 100 runs, Offer 102 should win the majority
$crWins = 0;
for ($i = 0; $i < 100; $i++) {
    $sel = Tracker::selectSmartlinkOffer($offers, 'cr_auto', ['country' => 'US'], ['device' => 'mobile'], $statsEpc);
    if ((int)$sel['offer_id'] === 102) $crWins++;
}
assertTest("cr_auto: Highest CR offer (102) wins majority ($crWins/100)", $crWins >= 55, "Got $crWins/100");

// Test Exploration when new offer has < 50 clicks
$statsExplore = [
    101 => ['clicks' => 200, 'convs' => 20, 'epc' => 0.50, 'cr' => 10.0],
    102 => ['clicks' => 5,   'convs' => 0,  'epc' => 0.00, 'cr' => 0.0], // Low clicks -> gets exploration
];
$exploreCount = 0;
for ($i = 0; $i < 200; $i++) {
    $sel = Tracker::selectSmartlinkOffer([$offers[0], $offers[1]], 'epc_auto', [], [], $statsExplore);
    if ((int)$sel['offer_id'] === 102) $exploreCount++;
}
assertTest("epc_auto: Exploration gives low-click offer traffic ($exploreCount/200)", $exploreCount > 0, "Expected > 0 exploration clicks");

// ── 3. Geo & Device Priority Rotation ─────────────────────────────────────────
echo "\n--- Geo & Device Priority ---\n";

$geoSel = Tracker::selectSmartlinkOffer($offers, 'geo', ['country' => 'DE'], ['device' => 'desktop']);
assertTest("geo rotation: Selects DE-targeted offer (102)", (int)$geoSel['offer_id'] === 102, "Selected " . $geoSel['offer_id']);

$devSel = Tracker::selectSmartlinkOffer([$offers[0], $offers[1]], 'device', ['country' => 'US'], ['device' => 'mobile']);
assertTest("device rotation: Selects mobile-targeted offer (101)", (int)$devSel['offer_id'] === 101, "Selected " . $devSel['offer_id']);

// ── 4. Round Robin & Random ───────────────────────────────────────────────────
$rrSel = Tracker::selectSmartlinkOffer($offers, 'round_robin');
assertTest("round_robin: Returns valid offer", !empty($rrSel['offer_id']));

$randSel = Tracker::selectSmartlinkOffer($offers, 'random');
assertTest("random: Returns valid offer", !empty($randSel['offer_id']));

// ── 5. Failover & Cap Integration in Endpoints ────────────────────────────────
echo "\n--- Failover Integration Check ---\n";
$trackIndex = file_get_contents(__DIR__ . '/../track/index.php');
$trackDirect = file_get_contents(__DIR__ . '/../track/direct.php');
assertTest("track/index.php checks isOfferCapReached", strpos($trackIndex, 'isOfferCapReached') !== false);
assertTest("track/index.php calls resolveFailover", strpos($trackIndex, 'resolveFailover') !== false);
assertTest("track/direct.php checks isOfferCapReached", strpos($trackDirect, 'isOfferCapReached') !== false);
assertTest("track/direct.php calls resolveFailover", strpos($trackDirect, 'resolveFailover') !== false);

echo "\n=========================================\n";
echo "Total Tests: " . ($passed + $failed) . " | Passed: $passed | Failed: $failed\n";
echo "=========================================\n";

if ($failed > 0) {
    exit(1);
}
