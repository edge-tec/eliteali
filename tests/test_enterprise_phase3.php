<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
// Test Suite: Enterprise Phase 3 Validation
// Tests HMAC-SHA256 Webhook Signing/Verification, Fraud Risk Tiers, API v3 Endpoints, and Advertiser Portal Controls.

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

echo "=== Enterprise Phase 3 Test Suite ===\n\n";

require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/webhooks.php';
require_once __DIR__ . '/../core/fraud.php';
require_once __DIR__ . '/../core/migrations/v20261119_03_enterprise_phase3.php';

// ── 1. Migration & Class Existence ────────────────────────────────────────────
assertTest("Migration v20261119_03 defined", function_exists('run_migration_v20261119_03'));
assertTest("WebhookDispatcher class exists", class_exists('WebhookDispatcher'));

// ── 2. Webhook HMAC-SHA256 Signing & Verification ─────────────────────────────
echo "\n--- HMAC-SHA256 Webhook Security ---\n";
$secret  = bin2hex(random_bytes(16));
$payload = json_encode(['event' => 'conversion.created', 'data' => ['conversion_id' => 42, 'payout' => 25.00]]);
$sig     = WebhookDispatcher::sign($payload, $secret);

assertTest("HMAC Signature starts with sha256=", str_starts_with($sig, 'sha256='));
assertTest("HMAC Signature verifies valid payload", WebhookDispatcher::verifySignature($payload, $sig, $secret));
assertTest("HMAC rejects tampered payload", !WebhookDispatcher::verifySignature($payload . ' ', $sig, $secret));
assertTest("HMAC rejects wrong secret", !WebhookDispatcher::verifySignature($payload, $sig, 'wrong_secret'));
assertTest("HMAC rejects empty signature", !WebhookDispatcher::verifySignature($payload, '', $secret));

// ── 3. Fraud Risk Tier Classification ─────────────────────────────────────────
echo "\n--- Fraud Risk Tiers ---\n";
assertTest("Score 95 => critical", FraudDetector::getRiskLevel(95) === 'critical');
assertTest("Score 85 => critical", FraudDetector::getRiskLevel(85) === 'critical');
assertTest("Score 70 => high", FraudDetector::getRiskLevel(70) === 'high');
assertTest("Score 50 => medium", FraudDetector::getRiskLevel(50) === 'medium');
assertTest("Score 10 => low", FraudDetector::getRiskLevel(10) === 'low');

// ── 4. API v3 & Portal Integration Checks ─────────────────────────────────────
echo "\n--- API v3 & Portal Integration ---\n";
$apiSrc = file_get_contents(__DIR__ . '/../api/index.php');
assertTest("API v3: offers/{id}/goals route present", strpos($apiSrc, 'offers/(\d+)/goals') !== false);
assertTest("API v3: reports/epc route present", strpos($apiSrc, 'reports/epc') !== false);
assertTest("API v3: conversions/batch route present", strpos($apiSrc, 'conversions/batch') !== false);
assertTest("API v3: webhooks route present", strpos($apiSrc, "endpoint === 'webhooks'") !== false);
assertTest("API v3: fraud/alerts route present", strpos($apiSrc, "endpoint === 'fraud/alerts'") !== false);

$advConvSrc = file_get_contents(__DIR__ . '/../advertiser/pages/conversions.php');
assertTest("Advertiser Portal: Approve/Reject actions present", strpos($advConvSrc, "in_array(\$action, ['approve', 'reject']") !== false);
assertTest("Admin Webhooks UI: File exists", file_exists(__DIR__ . '/../admin/pages/webhooks.php'));

echo "\n=========================================\n";
echo "Total Tests: " . ($passed + $failed) . " | Passed: $passed | Failed: $failed\n";
echo "=========================================\n";

if ($failed > 0) {
    exit(1);
}
