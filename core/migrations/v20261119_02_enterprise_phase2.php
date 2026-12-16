<?php
// Migration: Enterprise Phase 2
// Adds Smart Traffic Routing, Auto-Optimization (EPC/CR), and Failover Cap Routing

require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261119_02')) {
function run_migration_v20261119_02(): void {
    static $alreadyRun = false;
    if ($alreadyRun) return;
    $alreadyRun = true;

    $db = db();

    // 1. Offers table: failover_offer_id, failover_url, click_daily_cap
    $offerCols = [
        'failover_offer_id' => "INT DEFAULT NULL",
        'failover_url'      => "VARCHAR(1024) DEFAULT NULL",
        'click_daily_cap'   => "INT DEFAULT NULL",
    ];
    foreach ($offerCols as $col => $def) {
        try {
            $db->query("SELECT `$col` FROM offers LIMIT 0");
        } catch (Exception $e) {
            try { $db->exec("ALTER TABLE offers ADD COLUMN `$col` $def"); } catch (Exception $e2) {}
        }
    }

    // 2. Smartlinks table: widen rotation to VARCHAR(32) for epc_auto, cr_auto, etc. and add fallback_url
    try {
        $db->exec("ALTER TABLE smartlinks MODIFY COLUMN rotation VARCHAR(32) NOT NULL DEFAULT 'weighted'");
    } catch (Exception $e) {}
    try {
        $db->query("SELECT fallback_url FROM smartlinks LIMIT 0");
    } catch (Exception $e) {
        try { $db->exec("ALTER TABLE smartlinks ADD COLUMN fallback_url VARCHAR(1024) DEFAULT NULL"); } catch (Exception $e2) {}
    }

    // 3. Smartlink_offers table: priority, epc_cache, cr_cache
    $sloCols = [
        'priority'  => "INT NOT NULL DEFAULT 100",
        'epc_cache' => "DECIMAL(10,4) NOT NULL DEFAULT 0.0000",
        'cr_cache'  => "DECIMAL(6,2) NOT NULL DEFAULT 0.00",
    ];
    foreach ($sloCols as $col => $def) {
        try {
            $db->query("SELECT `$col` FROM smartlink_offers LIMIT 0");
        } catch (Exception $e) {
            try { $db->exec("ALTER TABLE smartlink_offers ADD COLUMN `$col` $def"); } catch (Exception $e2) {}
        }
    }
}
}

return [
    'description' => 'Enterprise Phase 2 — Smart Traffic Routing, Auto-Optimization (EPC/CR), and Failover Cap Overflow Routing.',
    'up'          => [function(PDO $db): void { run_migration_v20261119_02(); }],
    'down'        => [],
];
