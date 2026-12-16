<?php
/**
 * Crypto Payout Provider Webhook Receiver (Cryptomus / NOWPayments).
 * Validates HMAC/provider signature, enforces replay protection, and updates
 * blockchain settlement status.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
require_once __DIR__ . '/../core/services/CryptoPayoutService.php';

try { run_migration_v20261120_07(); } catch (Exception $e) {}

header('Content-Type: application/json; charset=utf-8');

$provider = strtolower(trim((string)($_GET['provider'] ?? 'cryptomus')));
$rawBody  = (string)file_get_contents('php://input');
$headers = [];
if (function_exists('getallheaders')) {
    $headers = getallheaders() ?: [];
} else {
    foreach ($_SERVER as $k => $v) {
        if (str_starts_with($k, 'HTTP_')) {
            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))));
            $headers[$name] = (string)$v;
        }
    }
}

$svc = new CryptoPayoutService();
$res = $svc->handleWebhook($provider, $rawBody, $headers);

http_response_code((int)($res['code'] ?? ($res['ok'] ? 200 : 400)));
echo json_encode($res);
exit;
