<?php
/**
 * Migration: Enterprise SEO System
 * Date: 2026-08-03
 * Description: Installs database tables for enterprise SEO management.
 */

$seoMigrationUp = function(PDO $pdo): array {
    $results = [];

    $queries = [
        // 1. SEO Settings
        "CREATE TABLE IF NOT EXISTS `seo_settings` (
          `setting_key` VARCHAR(100) NOT NULL,
          `setting_value` LONGTEXT DEFAULT NULL,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`setting_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 2. SEO Pages
        "CREATE TABLE IF NOT EXISTS `seo_pages` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `page_type` VARCHAR(50) NOT NULL DEFAULT 'custom',
          `target_id` INT DEFAULT NULL,
          `url_path` VARCHAR(512) NOT NULL,
          `seo_title` VARCHAR(255) DEFAULT NULL,
          `meta_description` TEXT DEFAULT NULL,
          `focus_keyword` VARCHAR(100) DEFAULT NULL,
          `secondary_keywords` TEXT DEFAULT NULL,
          `lsi_keywords` TEXT DEFAULT NULL,
          `slug` VARCHAR(255) DEFAULT NULL,
          `canonical_url` VARCHAR(512) DEFAULT NULL,
          `robots` VARCHAR(100) DEFAULT 'index, follow',
          `meta_author` VARCHAR(100) DEFAULT NULL,
          `og_title` VARCHAR(255) DEFAULT NULL,
          `og_description` TEXT DEFAULT NULL,
          `og_image` VARCHAR(512) DEFAULT NULL,
          `twitter_title` VARCHAR(255) DEFAULT NULL,
          `twitter_description` TEXT DEFAULT NULL,
          `twitter_image` VARCHAR(512) DEFAULT NULL,
          `schema_type` VARCHAR(100) DEFAULT 'WebPage',
          `schema_custom_json` LONGTEXT DEFAULT NULL,
          `breadcrumb_title` VARCHAR(100) DEFAULT NULL,
          `custom_head_code` TEXT DEFAULT NULL,
          `custom_footer_code` TEXT DEFAULT NULL,
          `custom_css` TEXT DEFAULT NULL,
          `custom_js` TEXT DEFAULT NULL,
          `ai_summary` TEXT DEFAULT NULL,
          `ai_tags` TEXT DEFAULT NULL,
          `ai_categories` TEXT DEFAULT NULL,
          `reading_time_min` INT DEFAULT 1,
          `priority` DECIMAL(2,1) NOT NULL DEFAULT 0.8,
          `changefreq` VARCHAR(20) NOT NULL DEFAULT 'weekly',
          `overall_seo_score` INT NOT NULL DEFAULT 0,
          `publish_date` DATETIME DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `url_path_unique` (`url_path`(191)),
          KEY `page_type` (`page_type`),
          KEY `target_id` (`target_id`),
          KEY `slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 3. SEO Redirects
        "CREATE TABLE IF NOT EXISTS `seo_redirects` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `old_url` VARCHAR(512) NOT NULL,
          `new_url` VARCHAR(512) NOT NULL,
          `redirect_code` INT NOT NULL DEFAULT 301,
          `total_hits` INT NOT NULL DEFAULT 0,
          `last_accessed` DATETIME DEFAULT NULL,
          `is_auto` TINYINT(1) NOT NULL DEFAULT 0,
          `notes` VARCHAR(255) DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `old_url_unique` (`old_url`(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 4. SEO Sitemaps
        "CREATE TABLE IF NOT EXISTS `seo_sitemaps` (
          `sitemap_type` VARCHAR(50) NOT NULL,
          `filename` VARCHAR(100) NOT NULL,
          `items_count` INT NOT NULL DEFAULT 0,
          `content_xml` LONGTEXT DEFAULT NULL,
          `last_generated` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`sitemap_type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 5. SEO Robots
        "CREATE TABLE IF NOT EXISTS `seo_robots` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `bot_type` VARCHAR(50) NOT NULL DEFAULT 'all',
          `rule_type` ENUM('allow','disallow') NOT NULL DEFAULT 'disallow',
          `path` VARCHAR(255) NOT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 6. SEO 404 Logs
        "CREATE TABLE IF NOT EXISTS `seo_404_logs` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `url_path` VARCHAR(512) NOT NULL,
          `referer` VARCHAR(512) DEFAULT NULL,
          `user_agent` TEXT DEFAULT NULL,
          `ip_address` VARCHAR(45) DEFAULT NULL,
          `hits` INT NOT NULL DEFAULT 1,
          `resolved_redirect_id` INT DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `url_path_unique` (`url_path`(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 7. SEO Index Queue
        "CREATE TABLE IF NOT EXISTS `seo_index_queue` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `url` VARCHAR(512) NOT NULL,
          `engine` VARCHAR(50) NOT NULL DEFAULT 'indexnow',
          `action_type` VARCHAR(20) NOT NULL DEFAULT 'URL_UPDATED',
          `status` ENUM('pending','submitted','failed') NOT NULL DEFAULT 'pending',
          `response_code` INT DEFAULT NULL,
          `response_body` TEXT DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `processed_at` DATETIME DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 8. SEO Image Meta
        "CREATE TABLE IF NOT EXISTS `seo_image_meta` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `image_url` VARCHAR(512) NOT NULL,
          `alt_text` VARCHAR(255) DEFAULT NULL,
          `title_text` VARCHAR(255) DEFAULT NULL,
          `caption` TEXT DEFAULT NULL,
          `webp_url` VARCHAR(512) DEFAULT NULL,
          `width` INT DEFAULT NULL,
          `height` INT DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `image_url_unique` (`image_url`(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 9. SEO Internal Links
        "CREATE TABLE IF NOT EXISTS `seo_internal_links` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `source_url` VARCHAR(512) NOT NULL,
          `target_url` VARCHAR(512) NOT NULL,
          `anchor_text` VARCHAR(255) DEFAULT NULL,
          `is_broken` TINYINT(1) NOT NULL DEFAULT 0,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `source_url` (`source_url`(191)),
          KEY `target_url` (`target_url`(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

        // 10. SEO Audit Logs & Reports
        "CREATE TABLE IF NOT EXISTS `seo_audit_logs` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `user_id` INT DEFAULT NULL,
          `action` VARCHAR(100) NOT NULL,
          `target_type` VARCHAR(50) DEFAULT NULL,
          `target_id` INT DEFAULT NULL,
          `details_json` LONGTEXT DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
    ];

    foreach ($queries as $sql) {
        try {
            $pdo->exec($sql);
            $results[] = [
                'query' => substr($sql, 0, 50) . '...',
                'status' => 'OK'
            ];
        } catch (PDOException $e) {
            $results[] = [
                'query' => substr($sql, 0, 50) . '...',
                'status' => 'ERROR: ' . $e->getMessage()
            ];
        }
    }

    // Default SEO settings seeding
    $defaultSettings = [
        'site_title' => 'eliteali.com – High Paying CPA Affiliate Network',
        'site_description' => 'Join eliteali.com CPA Network for maximum payouts, real-time analytics, fast weekly payments, and top-converting exclusive affiliate offers.',
        'default_keywords' => 'cpa network, affiliate marketing, affiliate offers, high payout, cpa offers, eliteali.com',
        'brand_name' => 'eliteali.com',
        'website_url' => (defined('SITE_URL') ? SITE_URL : 'https://eliteali.com'),
        'author' => 'eliteali.com Team',
        'publisher' => 'eliteali.com Media',
        'organization_name' => 'eliteali.com Inc.',
        'twitter_username' => '@eliteali',
        'facebook_page' => 'https://facebook.com/eliteali',
        'instagram' => 'https://instagram.com/eliteali',
        'linkedin' => 'https://linkedin.com/company/eliteali',
        'telegram' => 'https://t.me/eliteali',
        'default_language' => 'en',
        'default_country' => 'US',
        'time_zone' => 'UTC',
        'default_robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
        'default_canonical' => (defined('SITE_URL') ? SITE_URL : 'https://eliteali.com'),
        'indexnow_api_key' => bin2hex(random_bytes(16)),
        'enable_speed_optimization' => '1',
        'enable_html_minify' => '1',
        'enable_lazy_loading' => '1',
        'enable_webp_conversion' => '1'
    ];

    $stmt = $pdo->prepare("INSERT IGNORE INTO `seo_settings` (`setting_key`, `setting_value`) VALUES (?, ?)");
    foreach ($defaultSettings as $k => $v) {
        $stmt->execute([$k, $v]);
    }

    return $results;
};

return [
    'description' => 'Enterprise SEO System — installs seo_settings, seo_pages, seo_redirects, seo_404_logs, and seo_index_queue tables.',
    'up'          => [$seoMigrationUp],
    'down'        => [],
];
