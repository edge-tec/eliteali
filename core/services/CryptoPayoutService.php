<?php
require_once __DIR__ . '/CryptoVault.php';
require_once __DIR__ . '/AuditService.php';

/**
 * Provider abstraction interface for direct USDT crypto payouts.
 */
interface CryptoPayoutProviderInterface {
    public function getKey(): string;
    public function getSupportedNetworks(): array;
    public function initiatePayout(array $tx, array $credentials): array;
    public function fetchStatus(string $providerTxId, array $credentials): array;
    public function verifyWebhookSignature(string $rawBody, array $headers, string $webhookSecret): bool;
}

/**
 * Cryptomus USDT Payout Provider (supports TRC20, ERC20, BEP20).
 * Uses Cryptomus Payout API v1 (HMAC/MD5 sign = md5(base64_encode(json) . api_key)).
 */
class CryptomusProvider implements CryptoPayoutProviderInterface {
    public function getKey(): string { return 'cryptomus'; }
    public function getSupportedNetworks(): array { return ['TRC20', 'ERC20', 'BEP20']; }

    public function initiatePayout(array $tx, array $credentials): array {
        $merchantId = trim((string)($credentials['api_key'] ?? ''));
        $payoutKey  = trim((string)($credentials['api_secret'] ?? ''));
        if ($merchantId === '' || $payoutKey === '') {
            return ['ok' => false, 'ambiguous' => false, 'error' => 'Cryptomus credentials not configured'];
        }
        $payload = json_encode([
            'amount'     => number_format((float)$tx['amount_usd'], 2, '.', ''),
            'currency'   => 'USDT',
            'order_id'   => (string)$tx['idempotency_key'],
            'address'    => (string)$tx['wallet_address'],
            'is_subtract'=> '0',
            'network'    => match ($tx['network']) {
                'TRC20' => 'TRON',
                'ERC20' => 'ETH',
                'BEP20' => 'BSC',
                default => 'TRON',
            },
        ]);
        $sign = md5(base64_encode((string)$payload) . $payoutKey);

        $ch = curl_init('https://api.cryptomus.com/v1/payout');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'merchant: ' . $merchantId,
                'sign: ' . $sign,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        // Network timeout / 5xx = AMBIGUOUS (must NOT auto-retry without checking status!)
        if ($resp === false || $code >= 500 || $code === 0) {
            return ['ok' => false, 'ambiguous' => true, 'error' => 'Provider timeout/5xx: ' . ($err ?: 'HTTP ' . $code)];
        }
        $data = json_decode((string)$resp, true);
        if ($code >= 200 && $code < 300 && !empty($data['result']['uuid'])) {
            return [
                'ok'             => true,
                'ambiguous'      => false,
                'provider_tx_id' => (string)$data['result']['uuid'],
                'tx_hash'        => $data['result']['txid'] ?? null,
                'raw'            => (string)$resp,
            ];
        }
        return ['ok' => false, 'ambiguous' => false, 'error' => $data['message'] ?? ('HTTP ' . $code), 'raw' => (string)$resp];
    }

    public function fetchStatus(string $providerTxId, array $credentials): array {
        $merchantId = trim((string)($credentials['api_key'] ?? ''));
        $payoutKey  = trim((string)($credentials['api_secret'] ?? ''));
        $payload = json_encode(['uuid' => $providerTxId]);
        $sign = md5(base64_encode((string)$payload) . $payoutKey);
        $ch = curl_init('https://api.cryptomus.com/v1/payout/info');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'merchant: ' . $merchantId, 'sign: ' . $sign],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'status' => 'ambiguous'];
        }
        $data = json_decode((string)$resp, true);
        $st = strtolower((string)($data['result']['status'] ?? ''));
        $mapped = match ($st) {
            'paid'     => 'confirmed',
            'process', 'check' => 'confirming',
            'fail', 'cancel', 'system_fail' => 'failed',
            default    => 'submitted',
        };
        return ['ok' => true, 'status' => $mapped, 'tx_hash' => $data['result']['txid'] ?? null, 'raw' => (string)$resp];
    }

    public function verifyWebhookSignature(string $rawBody, array $headers, string $webhookSecret): bool {
        $data = json_decode($rawBody, true);
        if (!is_array($data) || empty($data['sign'])) return false;
        $receivedSign = (string)$data['sign'];
        unset($data['sign']);
        $expected = md5(base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE)) . $webhookSecret);
        return hash_equals($expected, $receivedSign);
    }
}

/**
 * NOWPayments Mass Payout Provider (supports TRC20, ERC20, BEP20).
 * Uses HMAC-SHA512 IPN webhook signature (`x-nowpayments-sig`).
 */
class NowPaymentsProvider implements CryptoPayoutProviderInterface {
    public function getKey(): string { return 'nowpayments'; }
    public function getSupportedNetworks(): array { return ['TRC20', 'ERC20', 'BEP20']; }

    public function initiatePayout(array $tx, array $credentials): array {
        $apiKey = trim((string)($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return ['ok' => false, 'ambiguous' => false, 'error' => 'NOWPayments API key not configured'];
        }
        $currency = match ($tx['network']) {
            'TRC20' => 'usdttrc20',
            'ERC20' => 'usdterc20',
            'BEP20' => 'usdtbsc',
            default => 'usdttrc20',
        };
        $payload = json_encode([
            'withdrawals' => [[
                'address'  => (string)$tx['wallet_address'],
                'currency' => $currency,
                'amount'   => round((float)$tx['amount_usd'], 2),
                'unique_external_id' => (string)$tx['idempotency_key'],
            ]],
        ]);
        $ch = curl_init('https://api.nowpayments.io/v1/payout');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'x-api-key: ' . $apiKey],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $code >= 500 || $code === 0) {
            return ['ok' => false, 'ambiguous' => true, 'error' => 'Provider timeout/5xx: ' . ($err ?: 'HTTP ' . $code)];
        }
        $data = json_decode((string)$resp, true);
        if ($code >= 200 && $code < 300 && !empty($data['id'])) {
            return ['ok' => true, 'ambiguous' => false, 'provider_tx_id' => (string)$data['id'], 'tx_hash' => null, 'raw' => (string)$resp];
        }
        return ['ok' => false, 'ambiguous' => false, 'error' => $data['message'] ?? ('HTTP ' . $code), 'raw' => (string)$resp];
    }

    public function fetchStatus(string $providerTxId, array $credentials): array {
        $apiKey = trim((string)($credentials['api_key'] ?? ''));
        $ch = curl_init('https://api.nowpayments.io/v1/payout/' . rawurlencode($providerTxId));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['x-api-key: ' . $apiKey],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $code < 200 || $code >= 300) return ['ok' => false, 'status' => 'ambiguous'];
        $data = json_decode((string)$resp, true);
        $st = strtoupper((string)($data['status'] ?? ''));
        $mapped = match ($st) {
            'FINISHED' => 'confirmed',
            'SENDING', 'PROCESSING' => 'confirming',
            'FAILED', 'REJECTED' => 'failed',
            default => 'submitted',
        };
        return ['ok' => true, 'status' => $mapped, 'tx_hash' => $data['hash'] ?? null, 'raw' => (string)$resp];
    }

    public function verifyWebhookSignature(string $rawBody, array $headers, string $webhookSecret): bool {
        $sig = '';
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'x-nowpayments-sig') { $sig = (string)$v; break; }
        }
        if ($sig === '') return false;
        $data = json_decode($rawBody, true);
        if (!is_array($data)) return false;
        ksort($data);
        $expected = hash_hmac('sha512', json_encode($data, JSON_UNESCAPED_SLASHES), $webhookSecret);
        return hash_equals($expected, $sig);
    }
}

/**
 * Enterprise Affiliate USDT Crypto Payout Orchestrator.
 * Preserves existing CSV export & manual approval while adding direct provider execution,
 * encrypted credentials, webhook replay protection, ambiguous-tx guard, and blockchain confirmation.
 */
class CryptoPayoutService {

    public const SUPPORTED_NETWORKS = ['TRC20', 'ERC20', 'BEP20'];

    private PDO $db;
    private array $providers = [];

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
        $this->registerProvider(new CryptomusProvider());
        $this->registerProvider(new NowPaymentsProvider());
    }

    public function registerProvider(CryptoPayoutProviderInterface $provider): void {
        $this->providers[$provider->getKey()] = $provider;
    }

    public function getProvider(string $key): ?CryptoPayoutProviderInterface {
        return $this->providers[$key] ?? null;
    }

    /**
     * Save encrypted provider credentials (never stored in plaintext).
     */
    public function saveProviderConfig(string $providerKey, string $displayName, string $apiKey, string $apiSecret, string $webhookSecret, bool $enabled, bool $sandbox, int $adminId = 0): void {
        $encKey = $apiKey !== '' ? CryptoVault::encrypt($apiKey) : null;
        $encSec = $apiSecret !== '' ? CryptoVault::encrypt($apiSecret) : null;
        $encWh  = $webhookSecret !== '' ? CryptoVault::encrypt($webhookSecret) : null;

        $exists = $this->db->prepare("SELECT id FROM crypto_payout_providers WHERE provider_key=? LIMIT 1");
        $exists->execute([$providerKey]);
        if ($exists->fetch()) {
            $this->db->prepare("UPDATE crypto_payout_providers SET display_name=?, api_key_enc=COALESCE(?, api_key_enc), api_secret_enc=COALESCE(?, api_secret_enc), webhook_secret_enc=COALESCE(?, webhook_secret_enc), is_enabled=?, sandbox_mode=?, updated_at=? WHERE provider_key=?")
                     ->execute([$displayName, $encKey, $encSec, $encWh, $enabled ? 1 : 0, $sandbox ? 1 : 0, date('Y-m-d H:i:s'), $providerKey]);
        } else {
            $this->db->prepare("INSERT INTO crypto_payout_providers (provider_key, display_name, api_key_enc, api_secret_enc, webhook_secret_enc, is_enabled, sandbox_mode) VALUES (?,?,?,?,?,?,?)")
                     ->execute([$providerKey, $displayName, $encKey, $encSec, $encWh, $enabled ? 1 : 0, $sandbox ? 1 : 0]);
        }
        try {
            (new AuditService($this->db))->log($adminId ?: null, 'admin', 'crypto_provider.configured', 'crypto_payout', $providerKey, null, ['enabled' => $enabled, 'sandbox' => $sandbox], 'Crypto payout provider updated');
        } catch (Throwable $e) {}
    }

    public function getProviderCredentials(string $providerKey): array {
        $s = $this->db->prepare("SELECT * FROM crypto_payout_providers WHERE provider_key=? LIMIT 1");
        $s->execute([$providerKey]);
        $row = $s->fetch();
        if (!$row) return [];
        return [
            'api_key'        => CryptoVault::decrypt($row['api_key_enc'] ?? null) ?? '',
            'api_secret'     => CryptoVault::decrypt($row['api_secret_enc'] ?? null) ?? '',
            'webhook_secret' => CryptoVault::decrypt($row['webhook_secret_enc'] ?? null) ?? '',
            'is_enabled'     => (bool)$row['is_enabled'],
            'sandbox_mode'   => (bool)$row['sandbox_mode'],
        ];
    }

    /**
     * Validate network and wallet address pair strictly.
     */
    public static function validateNetworkAddress(string $network, string $address): bool {
        $net = strtoupper(trim($network));
        $addr = trim($address);
        if (!in_array($net, self::SUPPORTED_NETWORKS, true)) return false;
        if ($net === 'TRC20') {
            return (bool)preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $addr);
        }
        // ERC20 & BEP20 use EVM 0x + 40 hex chars
        return (bool)preg_match('/^0x[a-fA-F0-9]{40}$/', $addr);
    }

    /**
     * Step 1-7: Validate balance, min payout, network/address, and reserve funds atomically.
     */
    public function createReservedPayout(
        int $affiliateId,
        float $amountUsd,
        string $network,
        string $walletAddress,
        string $providerKey = 'cryptomus',
        ?int $paymentRequestId = null,
        ?string $idempotencyKey = null,
        float $minPayout = 50.0
    ): array {
        $amountUsd = round($amountUsd, 4);
        $network   = strtoupper(trim($network));
        $walletAddress = trim($walletAddress);

        if ($amountUsd < $minPayout) {
            return ['ok' => false, 'error' => "Amount below minimum payout threshold (\${$minPayout})"];
        }
        if (!self::validateNetworkAddress($network, $walletAddress)) {
            return ['ok' => false, 'error' => "Invalid {$network} wallet address"];
        }
        $provider = $this->getProvider($providerKey);
        if (!$provider || !in_array($network, $provider->getSupportedNetworks(), true)) {
            return ['ok' => false, 'error' => "Provider {$providerKey} does not support network {$network}"];
        }

        $idemKey = $idempotencyKey ?: ('payout_' . $affiliateId . '_' . ($paymentRequestId ?: bin2hex(random_bytes(8))));

        // Duplicate payout guard
        $dup = $this->db->prepare("SELECT id, status FROM crypto_payout_transactions WHERE idempotency_key=? LIMIT 1");
        $dup->execute([$idemKey]);
        $existing = $dup->fetch();
        if ($existing) {
            return ['ok' => false, 'duplicate' => true, 'tx_id' => (int)$existing['id'], 'status' => $existing['status'], 'error' => 'DUPLICATE_PAYOUT_REQUEST'];
        }

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $uStmt = $this->db->prepare("SELECT id, balance, status FROM users WHERE id=? LIMIT 1");
            $uStmt->execute([$affiliateId]);
            $u = $uStmt->fetch();
            if (!$u || $u['status'] !== 'active') {
                if ($ownTx) $this->db->rollBack();
                return ['ok' => false, 'error' => 'Affiliate account is not active'];
            }
            if ((float)$u['balance'] < $amountUsd) {
                if ($ownTx) $this->db->rollBack();
                return ['ok' => false, 'error' => 'Insufficient affiliate balance'];
            }

            // Reserve balance immediately so concurrent requests cannot double-spend
            $this->db->prepare("UPDATE users SET balance = balance - ? WHERE id=?")->execute([$amountUsd, $affiliateId]);

            $ins = $this->db->prepare(
                "INSERT INTO crypto_payout_transactions
                 (payment_request_id, affiliate_id, provider_key, idempotency_key, amount_usd, network, wallet_address, status)
                 VALUES (?,?,?,?,?,?,?,'reserved')"
            );
            $ins->execute([$paymentRequestId, $affiliateId, $providerKey, $idemKey, $amountUsd, $network, $walletAddress]);
            $txId = (int)$this->db->lastInsertId();

            if ($ownTx) $this->db->commit();
            return ['ok' => true, 'tx_id' => $txId, 'idempotency_key' => $idemKey, 'status' => 'reserved'];
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Step 8-10: Admin approves & initiates payout with provider.
     * NEVER treats initial provider acceptance as final blockchain settlement (sets status='submitted').
     * On timeout/5xx, sets status='ambiguous' — never auto-retries without reconciliation.
     */
    public function approveAndExecute(int $txId, int $adminId, string $actorRole = 'admin'): array {
        $s = $this->db->prepare("SELECT * FROM crypto_payout_transactions WHERE id=? LIMIT 1");
        $s->execute([$txId]);
        $tx = $s->fetch();
        if (!$tx) return ['ok' => false, 'error' => 'Payout transaction not found'];

        // Prevent duplicate execution or blind retry of ambiguous transactions
        if ($tx['status'] === 'ambiguous') {
            return ['ok' => false, 'error' => 'Transaction is in AMBIGUOUS state. Reconcile status with provider before retrying.'];
        }
        if ($tx['status'] !== 'reserved' && $tx['status'] !== 'pending_approval') {
            return ['ok' => false, 'error' => 'Transaction cannot be executed from status: ' . $tx['status']];
        }

        $provider = $this->getProvider((string)$tx['provider_key']);
        if (!$provider) return ['ok' => false, 'error' => 'Unknown provider'];

        $creds = $this->getProviderCredentials((string)$tx['provider_key']);
        $res = $provider->initiatePayout($tx, $creds);

        if (!empty($res['ok'])) {
            $this->db->prepare("UPDATE crypto_payout_transactions SET status='submitted', provider_tx_id=?, tx_hash=?, raw_response=?, updated_at=? WHERE id=?")
                     ->execute([$res['provider_tx_id'] ?? null, $res['tx_hash'] ?? null, $res['raw'] ?? null, date('Y-m-d H:i:s'), $txId]);
            (new AuditService($this->db))->log($adminId, $actorRole, 'crypto_payout.submitted', 'crypto_payout', (string)$txId, ['status' => $tx['status']], ['status' => 'submitted', 'provider_tx_id' => $res['provider_tx_id'] ?? null], 'Payout submitted to provider');
            return ['ok' => true, 'status' => 'submitted', 'provider_tx_id' => $res['provider_tx_id'] ?? null];
        }

        if (!empty($res['ambiguous'])) {
            // Do NOT refund and do NOT auto-retry — mark ambiguous for reconciliation!
            $this->db->prepare("UPDATE crypto_payout_transactions SET status='ambiguous', failure_reason=?, updated_at=? WHERE id=?")
                     ->execute([$res['error'] ?? 'Ambiguous provider timeout', date('Y-m-d H:i:s'), $txId]);
            return ['ok' => false, 'status' => 'ambiguous', 'error' => $res['error'] ?? 'Provider timeout — marked ambiguous'];
        }

        // Definite rejection before dispatch: mark failed & refund reserved affiliate balance
        $this->failAndRefund($txId, (string)($res['error'] ?? 'Provider rejected payout'));
        return ['ok' => false, 'status' => 'failed', 'error' => $res['error'] ?? 'Provider rejected payout'];
    }

    /**
     * Step 11-14: Process authenticated provider webhook callback with replay protection
     * and blockchain confirmation settlement.
     */
    public function handleWebhook(string $providerKey, string $rawBody, array $headers): array {
        $provider = $this->getProvider($providerKey);
        if (!$provider) return ['ok' => false, 'code' => 404, 'error' => 'Unknown provider'];

        $creds = $this->getProviderCredentials($providerKey);
        $webhookSecret = (string)($creds['webhook_secret'] ?? '');
        if ($webhookSecret === '' || !$provider->verifyWebhookSignature($rawBody, $headers, $webhookSecret)) {
            return ['ok' => false, 'code' => 403, 'error' => 'Invalid webhook signature'];
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data)) return ['ok' => false, 'code' => 400, 'error' => 'Invalid JSON'];

        $payloadHash = hash('sha256', $rawBody);
        $eventId = (string)($data['event_id'] ?? $data['uuid'] ?? $data['id'] ?? $payloadHash) . ':' . (string)($data['status'] ?? '');

        // Replay guard
        $dup = $this->db->prepare("SELECT id FROM crypto_webhook_events WHERE event_id=? LIMIT 1");
        $dup->execute([$eventId]);
        if ($dup->fetch()) {
            return ['ok' => false, 'code' => 409, 'replay' => true, 'error' => 'Webhook event already processed (replay blocked)'];
        }

        $this->db->prepare("INSERT INTO crypto_webhook_events (provider_key, event_id, signature_valid, payload_hash) VALUES (?,?,1,?)")
                 ->execute([$providerKey, $eventId, $payloadHash]);

        $providerTxId = (string)($data['uuid'] ?? $data['id'] ?? '');
        $orderId      = (string)($data['order_id'] ?? $data['unique_external_id'] ?? '');
        $txHash       = (string)($data['txid'] ?? $data['hash'] ?? '');
        $confirmations = (int)($data['confirmations'] ?? 0);
        $rawStatus    = strtolower((string)($data['status'] ?? ''));

        $txStmt = $this->db->prepare("SELECT * FROM crypto_payout_transactions WHERE provider_tx_id=? OR idempotency_key=? LIMIT 1");
        $txStmt->execute([$providerTxId, $orderId]);
        $tx = $txStmt->fetch();
        if (!$tx) return ['ok' => false, 'code' => 404, 'error' => 'Payout transaction not found'];

        if (in_array($rawStatus, ['paid', 'finished', 'confirmed'], true)) {
            $reqConf = max(1, (int)($tx['required_confirmations'] ?? 12));
            $finalConfirmations = $confirmations > 0 ? $confirmations : $reqConf;
            $newStatus = ($txHash !== '' && $finalConfirmations >= $reqConf) ? 'confirmed' : 'confirming';

            $this->db->prepare("UPDATE crypto_payout_transactions SET status=?, tx_hash=COALESCE(NULLIF(?,''), tx_hash), confirmations=?, updated_at=? WHERE id=?")
                     ->execute([$newStatus, $txHash, $finalConfirmations, date('Y-m-d H:i:s'), $tx['id']]);

            if ($newStatus === 'confirmed' && !empty($tx['payment_request_id'])) {
                try {
                    $this->db->prepare("UPDATE payment_requests SET status='paid', processed_at=?, notes=? WHERE id=?")
                             ->execute([date('Y-m-d H:i:s'), 'USDT ' . $tx['network'] . ' TxHash: ' . $txHash, $tx['payment_request_id']]);
                } catch (Exception $e) {}
            }
            return ['ok' => true, 'code' => 200, 'status' => $newStatus, 'tx_hash' => $txHash];
        }

        if (in_array($rawStatus, ['fail', 'failed', 'rejected', 'cancel', 'system_fail'], true)) {
            $this->failAndRefund((int)$tx['id'], 'Provider reported failure: ' . $rawStatus);
            return ['ok' => true, 'code' => 200, 'status' => 'failed'];
        }

        return ['ok' => true, 'code' => 200, 'status' => 'confirming'];
    }

    /**
     * Mark a payout failed and refund the reserved amount back to the affiliate's balance atomically (idempotent).
     */
    public function failAndRefund(int $txId, string $reason): bool {
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $s = $this->db->prepare("SELECT * FROM crypto_payout_transactions WHERE id=? LIMIT 1");
            $s->execute([$txId]);
            $tx = $s->fetch();
            if (!$tx || $tx['status'] === 'failed' || $tx['status'] === 'confirmed') {
                if ($ownTx) $this->db->rollBack();
                return false;
            }
            $this->db->prepare("UPDATE crypto_payout_transactions SET status='failed', failure_reason=?, updated_at=? WHERE id=?")
                     ->execute([substr($reason, 0, 500), date('Y-m-d H:i:s'), $txId]);

            // Refund reserved balance to affiliate
            $this->db->prepare("UPDATE users SET balance = balance + ? WHERE id=?")
                     ->execute([(float)$tx['amount_usd'], (int)$tx['affiliate_id']]);

            if ($ownTx) $this->db->commit();
            return true;
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return false;
        }
    }
}
