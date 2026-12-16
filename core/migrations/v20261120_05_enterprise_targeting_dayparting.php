<?php
// Migration: Enterprise Module 06 — Advanced Offer Targeting & Dayparting
require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261120_05')) {
function run_migration_v20261120_05(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
    if ($isSqlite) return;

    $offerCols = [
        'os_targets'        => "TEXT DEFAULT NULL",
        'browser_targets'   => "TEXT DEFAULT NULL",
        'language_targets'  => "TEXT DEFAULT NULL",
        'language_exclude'  => "TEXT DEFAULT NULL",
        'isp_targets'       => "TEXT DEFAULT NULL",
        'schedule_start_at' => "DATETIME DEFAULT NULL",
        'schedule_end_at'   => "DATETIME DEFAULT NULL",
        'schedule_timezone' => "VARCHAR(64) NOT NULL DEFAULT 'UTC'",
        'dayparting_json'   => "TEXT DEFAULT NULL",
        'schedule_override' => "ENUM('auto','force_on','force_off') NOT NULL DEFAULT 'auto'",
    ];

    foreach ($offerCols as $col => $def) {
        try { $db->query("SELECT `$col` FROM offers LIMIT 0"); }
        catch (Exception $e) {
            try { $db->exec("ALTER TABLE offers ADD COLUMN `$col` $def"); } catch (Exception $e2) {}
        }
    }
}
}

return [
    'description' => 'Enterprise Module 06 — Advanced Offer Targeting (OS, Browser, Language, ISP/Carrier/ASN) & Timezone-Aware Dayparting.',
    'up'          => [function(PDO $db): void { run_migration_v20261120_05($db); }],
    'down'        => [],
];
