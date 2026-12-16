<?php
/**
 * Cron Worker: eliteali.com Async Postback & Webhook Retry Queue Processor.
 *
 * Recommended schedule (aaPanel):
 *   Every 2 minutes:  php /www/wwwroot/eliteali.com/cron/process_delivery_queue.php
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$lockFile = sys_get_temp_dir() . '/edgecash_cron_delivery_queue.lock';
$lockFp = @fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../core/functions.php';
    require_once __DIR__ . '/../core/services/DeliveryQueueService.php';

    $svc = new DeliveryQueueService(db());
    $res = $svc->processDue(100);
    $purged = $svc->purgeDelivered(14);
    if ($res['processed'] > 0 || $purged > 0) {
        echo "[" . date('c') . "] Delivery queue processed: " . json_encode($res) . ", purged_delivered={$purged}\n";
    }
} catch (Throwable $e) {
    error_log('[cron:process_delivery_queue] FATAL: ' . $e->getMessage());
    fwrite(STDERR, "[" . date('c') . "] FATAL: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
