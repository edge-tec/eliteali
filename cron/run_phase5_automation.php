<?php
/**
 * Cron Worker: Phase 5 Smart Auto-Optimization Rules, 80% Cap Alerts & Offer Feed Sync.
 * Recommended schedule: every 15 minutes — php /path/to/edgecash/cron/run_phase5_automation.php
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('CLI only'); }

$lockFile = sys_get_temp_dir() . '/edgecash_cron_phase5_automation.lock';
$lockFp = @fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo "[" . date('c') . "] SKIPPED: Another run_phase5_automation.php process holds the lock.\n";
    exit(0);
}

try {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../core/functions.php';
    require_once __DIR__ . '/../core/migrations/v20261121_01_phase5_ad_pixels_impressions_ab_tiers.php';
    require_once __DIR__ . '/../core/migrations/v20261121_02_phase5_currency_feeds_alerts_automation.php';
    require_once __DIR__ . '/../core/services/AlertAutomationService.php';
    require_once __DIR__ . '/../core/services/OfferFeedService.php';

    run_migration_v20261121_01();
    run_migration_v20261121_02();

    $db = db();
    $autoSvc = new AlertAutomationService($db);
    $actions = $autoSvc->evaluateRules();

    // Check 80% daily cap alerts on active offers
    $capAlerts = 0;
    try {
        $offers = $db->query("SELECT id, name, daily_cap FROM offers WHERE status='active' AND daily_cap IS NOT NULL AND daily_cap > 0")->fetchAll();
        foreach ($offers as $o) {
            $cnt = $db->prepare("SELECT COUNT(*) FROM conversions WHERE offer_id=? AND status='approved' AND DATE(created_at)=CURDATE()");
            $cnt->execute([$o['id']]);
            $today = (int)$cnt->fetchColumn();
            $pct = ($today / max(1, (int)$o['daily_cap'])) * 100;
            if ($pct >= 80.0 && $pct < 100.0) {
                $autoSvc->sendAlert('cap_80', 'Offer Cap >= 80%', "Offer #{$o['id']} ({$o['name']}) reached {$today}/{$o['daily_cap']} daily conversions (" . round($pct, 1) . "%).");
                $capAlerts++;
            }
        }
    } catch (Throwable $e) {}

    echo "[" . date('c') . "] Phase 5 automation complete: rules_triggered=" . count($actions) . ", cap_alerts={$capAlerts}\n";
} catch (Throwable $e) {
    error_log('[cron:phase5_automation] FATAL: ' . $e->getMessage());
    fwrite(STDERR, "[" . date('c') . "] FATAL: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
