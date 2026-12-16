<?php
/**
 * Cron Worker: eliteali.com Enterprise Pro Ultra Automation
 *  1. Smartlink Epsilon-Greedy Auto-EPC Weight Optimization
 *  2. Custom Tracking Domain DNS & SSL Expiry Health Checks
 *  3. Daily Executive Digest (fires once per day at 08:xx UTC, or with --digest)
 *
 * Recommended schedule (aaPanel):
 *   Hourly:  0 * * * * php /www/wwwroot/eliteali.com/cron/run_enterprise_ultra.php
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$lockFile = sys_get_temp_dir() . '/edgecash_cron_enterprise_ultra.lock';
$lockFp = @fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../core/functions.php';
    require_once __DIR__ . '/../core/services/SmartlinkOptimizerService.php';
    require_once __DIR__ . '/../core/services/DomainHealthService.php';
    require_once __DIR__ . '/../core/services/ExecutiveDigestService.php';

    $db = db();
    $forceDigest = in_array('--digest', $argv ?? [], true);

    // 1. Smartlink Auto-EPC Weighting
    $slRes = (new SmartlinkOptimizerService($db))->optimizeAll(7, 25);

    // 2. Domain DNS & SSL Expiry Health Scan
    $domChecked = (new DomainHealthService($db))->checkAllDomains();
    $domWarnings = count(array_filter($domChecked, fn($d) => in_array($d['health_status'] ?? '', ['warning', 'critical'], true)));

    // 3. Daily Executive Digest (once per day around 08:00 UTC)
    $digestSent = false;
    $todayKey   = date('Y-m-d');
    $lastDigest = (string)setting('last_executive_digest_date', '');
    if ($forceDigest || ((int)date('G') >= 8 && $lastDigest !== $todayKey)) {
        (new ExecutiveDigestService($db))->dispatchDailyDigest();
        $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('last_executive_digest_date', ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")
           ->execute([$todayKey]);
        $digestSent = true;
    }

    echo "[" . date('c') . "] Enterprise Ultra cron complete: " . json_encode([
        'smartlink_weights_updated' => $slRes['updated'] ?? 0,
        'domains_checked'           => count($domChecked),
        'domain_warnings'           => $domWarnings,
        'daily_digest_sent'         => $digestSent,
    ]) . "\n";
} catch (Throwable $e) {
    error_log('[cron:run_enterprise_ultra] FATAL: ' . $e->getMessage());
    fwrite(STDERR, "[" . date('c') . "] FATAL: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
