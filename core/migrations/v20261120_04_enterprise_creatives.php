<?php
// Migration: Enterprise Module 05 — Creatives & Banners Library
require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261120_04')) {
function run_migration_v20261120_04(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS creatives (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            offer_id INTEGER NOT NULL,
            title VARCHAR(255) NOT NULL,
            creative_type VARCHAR(32) NOT NULL DEFAULT 'banner',
            format_size VARCHAR(32) DEFAULT NULL,
            width INTEGER DEFAULT NULL,
            height INTEGER DEFAULT NULL,
            file_path VARCHAR(512) DEFAULT NULL,
            file_mime VARCHAR(100) DEFAULT NULL,
            file_size INTEGER NOT NULL DEFAULT 0,
            sha256_hash VARCHAR(64) DEFAULT NULL,
            content_body TEXT DEFAULT NULL,
            email_subject VARCHAR(255) DEFAULT NULL,
            geo_targets VARCHAR(512) DEFAULT NULL,
            device_targets VARCHAR(128) DEFAULT NULL,
            tags VARCHAR(255) DEFAULT NULL,
            category VARCHAR(100) DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            download_count INTEGER NOT NULL DEFAULT 0,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            created_by INTEGER DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        return;
    }

    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `creatives` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `offer_id` INT NOT NULL,
            `title` VARCHAR(255) NOT NULL,
            `creative_type` ENUM('banner','html5_zip','email_swipe','text_ad','landing_asset') NOT NULL DEFAULT 'banner',
            `format_size` VARCHAR(32) DEFAULT NULL,
            `width` SMALLINT UNSIGNED DEFAULT NULL,
            `height` SMALLINT UNSIGNED DEFAULT NULL,
            `file_path` VARCHAR(512) DEFAULT NULL,
            `file_mime` VARCHAR(100) DEFAULT NULL,
            `file_size` INT UNSIGNED NOT NULL DEFAULT 0,
            `sha256_hash` VARCHAR(64) DEFAULT NULL,
            `content_body` MEDIUMTEXT DEFAULT NULL,
            `email_subject` VARCHAR(255) DEFAULT NULL,
            `geo_targets` VARCHAR(512) DEFAULT NULL,
            `device_targets` VARCHAR(128) DEFAULT NULL,
            `tags` VARCHAR(255) DEFAULT NULL,
            `category` VARCHAR(100) DEFAULT NULL,
            `expires_at` DATETIME DEFAULT NULL,
            `download_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `status` ENUM('active','archived','deleted') NOT NULL DEFAULT 'active',
            `created_by` INT DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_offer_status` (`offer_id`, `status`),
            KEY `idx_type` (`creative_type`),
            KEY `idx_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {}
}
}

return [
    'description' => 'Enterprise Module 05 — Creatives & Banners Library (banners, HTML5 ZIPs, email swipes, text ads).',
    'up'          => [function(PDO $db): void { run_migration_v20261120_04($db); }],
    'down'        => [],
];
