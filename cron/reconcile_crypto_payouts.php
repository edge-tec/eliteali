<?php
/**
 * Cron Worker: Reconcile Submitted, Confirming, and Ambiguous Crypto Payouts.
 * Recommended schedule: every 5 minutes (crontab: every 5 min) php /path/to/edgecash/cron/reconcile_crypto_payouts.php
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('CLI only'); }

// Concurrency lock (prevents overlapping reconciliation workers)
$lockFile = sys_get_temp_dir() . '/edgecash_cron_reconcile_crypto_payouts.lock';
$lockFp = @fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo "[" . date('c') . "] SKIPPED: Another reconcile_crypto_payouts.php process holds the lock.\n";
    exit(0);
}

try {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../core/functions.php';
    require_once __DIR__ . '/../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
    require_once __DIR__ . '/../core/services/CryptoPayoutService.php';

    run_migration_v20261120_07();
    $db = db();
    $svc = new CryptoPayoutService($db);

    $rows = $db->query("SELECT * FROM crypto_payout_transactions WHERE status IN ('submitted','confirming','ambiguous') AND provider_tx_id IS NOT NULL ORDER BY id ASC LIMIT 50")->fetchAll();
    $updated = 0;
    $errors = 0;

    foreach ($rows as $tx) {
        try {
            $provider = $svc->getProvider((string)$tx['provider_key']);
            if (!$provider) continue;
            $creds = $svc->getProviderCredentials((string)$tx['provider_key']);
            $st = $provider->fetchStatus((string)$tx['provider_tx_id'], $creds);
            if (empty($st['ok'])) continue;

            if ($st['status'] === 'confirmed' && !empty($st['tx_hash'])) {
                $db->prepare("UPDATE crypto_payout_transactions SET status='confirmed', tx_hash=?, updated_at=? WHERE id=?")
                   ->execute([$st['tx_hash'], date('Y-m-d H:i:s'), $tx['id']]);
                if (!empty($tx['payment_request_id'])) {
                    try {
                        $db->prepare("UPDATE payment_requests SET status='paid', processed_at=?, notes=? WHERE id=?")
                           ->execute([date('Y-m-d H:i:s'), 'USDT ' . $tx['network'] . ' TxHash: ' . $st['tx_hash'], $tx['payment_request_id']]);
                    } catch (Throwable $e) {}
                }
                $updated++;
            } elseif ($st['status'] === 'failed') {
                $svc->failAndRefund((int)$tx['id'], 'Confirmed failed during reconciliation');
                $updated++;
            }
        } catch (Throwable $e) {
            $errors++;
            error_log('[cron:reconcile_crypto_payouts] tx_id=' . $tx['id'] . ' error: ' . $e->getMessage());
        }
    }

    echo "[" . date('c') . "] Crypto payout reconciliation complete: checked=" . count($rows) . ", updated={$updated}, errors={$errors}\n";
} catch (Throwable $e) {
    error_log('[cron:reconcile_crypto_payouts] FATAL: ' . $e->getMessage());
    fwrite(STDERR, "[" . date('c') . "] FATAL: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
