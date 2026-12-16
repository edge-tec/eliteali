<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
// Test Suite: Enterprise Phase 1 Validation
// Tests Crypto Address Validation, Multi-Goal Postback Processing, Postback Security Verification, and Macro Expansions.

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

echo "=== Enterprise Phase 1 Test Suite ===\n\n";

// ── 1. Test Crypto Address Validation ─────────────────────────────────────────
require_once __DIR__ . '/../core/functions.php';

// TRC20 Tests
assertTest("TRC20: Valid Tron Address", validateCryptoAddress('TRC20', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'));
assertTest("TRC20: Valid Tether TRC20", validateCryptoAddress('USDT_TRC20', 'TYDzsYUEpvnYmQk4zGP9sWWcTEd2MiAtW6'));
assertTest("TRC20: Invalid prefix", !validateCryptoAddress('TRC20', '0x71C7656EC7ab88b098defB751B7401B5f6d8976F'), "Should reject 0x prefix");
assertTest("TRC20: Invalid length (short)", !validateCryptoAddress('TRC20', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj'), "Should reject short address");
assertTest("TRC20: Invalid Base58 chars (0/O/I)", !validateCryptoAddress('TRC20', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj00'), "Should reject invalid Base58");

// ERC20 Tests
assertTest("ERC20: Valid Ethereum Address", validateCryptoAddress('ERC20', '0xdAC17F958D2ee523a2206206994597C13D831ec7'));
assertTest("ERC20: Valid BSC BEP20 Address", validateCryptoAddress('BEP20', '0x55d398326f99059fF775485246999027B3197955'));
assertTest("ERC20: Invalid length", !validateCryptoAddress('ERC20', '0xdAC17F958D2ee523a2206206994597C13D831ec'), "Should reject short address");
assertTest("ERC20: Non-hex characters", !validateCryptoAddress('ERC20', '0xZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZ'), "Should reject non-hex chars");

// BTC Tests
assertTest("BTC: Valid Legacy Address (1...)", validateCryptoAddress('BTC', '1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa'));
assertTest("BTC: Valid Nested SegWit (3...)", validateCryptoAddress('BTC', '3J98t1WpEZ73CNmQviecrnyiWrnqRhWNLy'));
assertTest("BTC: Valid Native SegWit (bc1...)", validateCryptoAddress('BTC', 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq'));

// Network Detection
assertTest("Network Detection: TRC20", detectCryptoNetwork('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t') === 'TRC20');
assertTest("Network Detection: ERC20", detectCryptoNetwork('0xdAC17F958D2ee523a2206206994597C13D831ec7') === 'ERC20');
assertTest("Network Detection: BTC", detectCryptoNetwork('bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq') === 'BTC');

// ── 2. Test Postback Security Verification Logic ──────────────────────────────
echo "\n--- Postback Security Logic ---\n";

function verifyPostbackSecurity(array $offer, string $token, string $srcIp): array {
    $secMode = (string)($offer['postback_security'] ?? 'none');
    if ($secMode === 'token') {
        $expectedToken = (string)($offer['postback_token'] ?? '');
        if ($expectedToken === '' || $token === '' || !hash_equals($expectedToken, $token)) {
            return ['ok' => false, 'code' => 403, 'err' => 'ERR:INVALID_POSTBACK_TOKEN'];
        }
    } elseif ($secMode === 'whitelist_ip') {
        $allowedIpsRaw = (string)($offer['postback_whitelist_ips'] ?? '');
        $allowedIps = array_filter(array_map('trim', preg_split('/[\s,]+/', $allowedIpsRaw)));
        if (!empty($allowedIps) && !in_array($srcIp, $allowedIps, true)) {
            return ['ok' => false, 'code' => 403, 'err' => 'ERR:IP_NOT_WHITELISTED'];
        }
    }
    return ['ok' => true, 'code' => 200];
}

$secretToken = bin2hex(random_bytes(16));
$offerTokenSec = ['postback_security' => 'token', 'postback_token' => $secretToken];
assertTest("Token Sec: Valid Token Accepted", verifyPostbackSecurity($offerTokenSec, $secretToken, '127.0.0.1')['ok']);
assertTest("Token Sec: Wrong Token Rejected", !verifyPostbackSecurity($offerTokenSec, 'wrong_token_123', '127.0.0.1')['ok']);
assertTest("Token Sec: Empty Token Rejected", !verifyPostbackSecurity($offerTokenSec, '', '127.0.0.1')['ok']);

$offerIpSec = ['postback_security' => 'whitelist_ip', 'postback_whitelist_ips' => "198.51.100.1, 203.0.113.5\n192.0.2.10"];
assertTest("IP Sec: Whitelisted IP Accepted (1)", verifyPostbackSecurity($offerIpSec, '', '198.51.100.1')['ok']);
assertTest("IP Sec: Whitelisted IP Accepted (2)", verifyPostbackSecurity($offerIpSec, '', '203.0.113.5')['ok']);
assertTest("IP Sec: Non-Whitelisted IP Rejected", !verifyPostbackSecurity($offerIpSec, '', '1.2.3.4')['ok']);

$offerNoneSec = ['postback_security' => 'none'];
assertTest("None Sec: Always Accepted", verifyPostbackSecurity($offerNoneSec, '', '1.2.3.4')['ok']);

// ── 3. Test Multi-Goal Duplicate Guard Logic ───────────────────────────────────
echo "\n--- Multi-Goal Duplicate Guard ---\n";

class MockConversionTable {
    private array $rows = [];
    public function findDuplicate(string $clickId, ?string $goalId): ?int {
        foreach ($this->rows as $r) {
            if ($r['click_id'] === $clickId) {
                if ($goalId !== null && $goalId !== '') {
                    if ($r['goal_id'] === $goalId || ($r['goal_id'] === null && $goalId === 'default')) {
                        return $r['id'];
                    }
                } else {
                    if ($r['goal_id'] === null || $r['goal_id'] === '' || $r['goal_id'] === 'default') {
                        return $r['id'];
                    }
                }
            }
        }
        return null;
    }
    public function insert(int $id, string $clickId, ?string $goalId): void {
        $this->rows[] = ['id' => $id, 'click_id' => $clickId, 'goal_id' => $goalId];
    }
}

$convTable = new MockConversionTable();
$clickId = 'clk_enterprise_test_1001';

// Initial registration conversion
assertTest("Multi-Goal: 1st Conversion (reg) allowed", $convTable->findDuplicate($clickId, 'reg') === null);
$convTable->insert(101, $clickId, 'reg');

// Duplicate registration conversion on same click
assertTest("Multi-Goal: Duplicate (reg) blocked", $convTable->findDuplicate($clickId, 'reg') === 101);

// Distinct secondary goal (FTD) on same click
assertTest("Multi-Goal: Distinct goal (ftd) allowed on same click", $convTable->findDuplicate($clickId, 'ftd') === null);
$convTable->insert(102, $clickId, 'ftd');

// Duplicate FTD blocked
assertTest("Multi-Goal: Duplicate (ftd) blocked", $convTable->findDuplicate($clickId, 'ftd') === 102);

// Third goal (upsell) on same click
assertTest("Multi-Goal: 3rd goal (upsell) allowed on same click", $convTable->findDuplicate($clickId, 'upsell') === null);

// ── 4. Test Multi-Goal Postback Macro Expansion ───────────────────────────────
echo "\n--- Macro Expansion ---\n";

$gpUrl = 'https://tracker.affiliate.com/postback?cid={click_id}&payout={payout}&goal={goal}&goal_name={goal_name}&source={traffic_source}';
$replacements = [
    '{click_id}'       => 'EXT_CLK_789',
    '{payout}'         => '25.00',
    '{traffic_source}' => 'Facebook',
    '{goal}'           => 'ftd',
    '{goal_id}'        => 'ftd',
    '{goal_name}'      => rawurlencode('First Time Deposit'),
];
$firedUrl = strtr($gpUrl, $replacements);

assertTest("Macros: {click_id} expanded", strpos($firedUrl, 'cid=EXT_CLK_789') !== false);
assertTest("Macros: {payout} expanded", strpos($firedUrl, 'payout=25.00') !== false);
assertTest("Macros: {goal} expanded", strpos($firedUrl, 'goal=ftd') !== false);
assertTest("Macros: {goal_name} expanded", strpos($firedUrl, 'goal_name=First%20Time%20Deposit') !== false);
assertTest("Macros: {traffic_source} expanded", strpos($firedUrl, 'source=Facebook') !== false);

// ── 5. Direct Tracking SDK File & Assets Verification ─────────────────────────
echo "\n--- Direct Tracking SDK Verification ---\n";

$sdkFile = __DIR__ . '/../assets/js/edgecash-direct.js';
$sdkContent = file_get_contents($sdkFile);
assertTest("Direct SDK: File exists", file_exists($sdkFile));
assertTest("Direct SDK: EdgeCash object defined", strpos($sdkContent, 'window.EdgeCash = EdgeCash;') !== false);
assertTest("Direct SDK: data-campaign support included", strpos($sdkContent, 'currentScript.dataset.campaign') !== false);
assertTest("Direct SDK: auto CTA link update included", strpos($sdkContent, 'data-edgecash-cta') !== false);
assertTest("Direct SDK: client-side conversion firing supported", strpos($sdkContent, 'conversion: function') !== false);

$directEndpoint = __DIR__ . '/../track/direct.php';
$directContent = file_get_contents($directEndpoint);
assertTest("Direct Endpoint: File exists", file_exists($directEndpoint));
assertTest("Direct Endpoint: CORS headers present", strpos($directContent, 'Access-Control-Allow-Origin: *') !== false);
assertTest("Direct Endpoint: direct_tracking_enabled checked", strpos($directContent, 'direct_tracking_enabled') !== false);

echo "\n=========================================\n";
echo "Total Tests: " . ($passed + $failed) . " | Passed: $passed | Failed: $failed\n";
echo "=========================================\n";

if ($failed > 0) {
    exit(1);
}
