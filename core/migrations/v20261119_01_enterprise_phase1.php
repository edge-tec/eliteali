<?php
// Migration: Enterprise Phase 1
// Adds Multi-Goal Tracking, Postback Security & Token Verification, and Direct Tracking Support

require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261119_01')) {
function run_migration_v20261119_01(): void {
    static $alreadyRun = false;
    if ($alreadyRun) return;
    $alreadyRun = true;

    $db = db();

    // 1. offer_goals table
    try {
        $db->exec("
        CREATE TABLE IF NOT EXISTS `offer_goals` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `offer_id` INT NOT NULL,
            `goal_id` VARCHAR(50) NOT NULL,
            `goal_name` VARCHAR(100) NOT NULL,
            `payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
            `revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
            `payout_type` ENUM('CPA','RevShare','Fixed') NOT NULL DEFAULT 'CPA',
            `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `offer_id` (`offer_id`),
            UNIQUE KEY `offer_goal_uniq` (`offer_id`, `goal_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
    } catch (Exception $e) {}

    // 2. offers columns: postback_token, postback_security, postback_whitelist_ips
    $offerCols = [
        'postback_token'          => "VARCHAR(64) DEFAULT NULL",
        'postback_security'       => "ENUM('none','token','whitelist_ip') NOT NULL DEFAULT 'none'",
        'postback_whitelist_ips'  => "TEXT DEFAULT NULL",
        'direct_tracking_enabled' => "TINYINT(1) NOT NULL DEFAULT 1",
    ];
    foreach ($offerCols as $col => $def) {
        try {
            $db->query("SELECT `$col` FROM offers LIMIT 0");
        } catch (Exception $e) {
            try { $db->exec("ALTER TABLE offers ADD COLUMN `$col` $def"); } catch (Exception $e2) {}
        }
    }

    // 3. conversions columns: goal_id, goal_name
    $convCols = [
        'goal_id'   => "VARCHAR(50) DEFAULT NULL",
        'goal_name' => "VARCHAR(100) DEFAULT NULL",
    ];
    foreach ($convCols as $col => $def) {
        try {
            $db->query("SELECT `$col` FROM conversions LIMIT 0");
        } catch (Exception $e) {
            try { $db->exec("ALTER TABLE conversions ADD COLUMN `$col` $def"); } catch (Exception $e2) {}
        }
    }
    try {
        $db->exec("ALTER TABLE conversions ADD INDEX idx_conv_click_goal (click_id, goal_id)");
    } catch (Exception $e) {}

    // 4. Backfill default postback_token for offers that don't have one
    try {
        $offersWithoutToken = $db->query("SELECT id FROM offers WHERE postback_token IS NULL OR postback_token = ''")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($offersWithoutToken)) {
            $upd = $db->prepare("UPDATE offers SET postback_token=? WHERE id=?");
            foreach ($offersWithoutToken as $oId) {
                $upd->execute([bin2hex(random_bytes(16)), $oId]);
            }
        }
    } catch (Exception $e) {}
}
}

return [
    'description' => 'Enterprise Phase 1 — Multi-Goal Tracking (offer_goals), Postback Security & Token Verification, and Direct Tracking Support.',
    'up'          => [function(PDO $db): void { run_migration_v20261119_01(); }],
    'down'        => [],
];
