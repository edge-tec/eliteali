<?php
/**
 * Cron Worker: Automated Advertiser Invoicing & Overdue Reminders.
 * Recommended schedule: 0 2 * * * php /path/to/edgecash/cron/generate_advertiser_invoices.php
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('CLI only'); }

// Concurrency lock (prevents overlapping cron executions)
$lockFile = sys_get_temp_dir() . '/edgecash_cron_advertiser_invoices.lock';
$lockFp = @fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo "[" . date('c') . "] SKIPPED: Another generate_advertiser_invoices.php process holds the lock.\n";
    exit(0);
}

try {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../core/functions.php';
    require_once __DIR__ . '/../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
    require_once __DIR__ . '/../core/services/InvoiceService.php';

    run_migration_v20261120_07();
    $db = db();
    $svc = new InvoiceService($db);

    $periodStart = date('Y-m-01', strtotime('first day of last month'));
    $periodEnd   = date('Y-m-t', strtotime('last day of last month'));

    $advertisers = $db->query("SELECT id, username, payment_terms FROM users WHERE role='advertiser' AND status='active'")->fetchAll();
    $generated = 0;
    $skipped = 0;
    $errors = 0;

    foreach ($advertisers as $adv) {
        try {
            $terms = in_array($adv['payment_terms'] ?? '', ['net7','net15','net30'], true) ? $adv['payment_terms'] : 'net30';
            $res = $svc->generateForAdvertiser((int)$adv['id'], $periodStart, $periodEnd, $terms, 0.0, 0.0, 30, 0, 'cron');
            if ($res['ok']) $generated++; else $skipped++;
        } catch (Throwable $e) {
            $errors++;
            error_log('[cron:advertiser_invoices] advertiser_id=' . $adv['id'] . ' error: ' . $e->getMessage());
        }
    }

    $overdueCount = $svc->processOverdueInvoices();
    echo "[" . date('c') . "] Advertiser invoicing complete: generated={$generated}, skipped={$skipped}, errors={$errors}, overdue_notified={$overdueCount}\n";
} catch (Throwable $e) {
    error_log('[cron:advertiser_invoices] FATAL: ' . $e->getMessage());
    fwrite(STDERR, "[" . date('c') . "] FATAL: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
