<?php
/**
 * Phase 6 Migration: eliteali.com Enterprise Pro Ultra Suite
 *
 * Non-destructive, idempotent schema for MySQL and SQLite (tests):
 *  1. `outbound_delivery_queue`         — Async Postback & Webhook Retry Queue (exponential backoff)
 *  2. `affiliate_kyc_submissions`       — KYC Identity/Business Verification & Tax Forms (W-9/W-8BEN/VAT)
 *  3. `admin_staff_roles`               — Granular Admin RBAC Staff Roles & Permission Matrix
 *  4. `domain_health_checks`            — Custom Tracking Domain DNS/CNAME & SSL Certificate Monitor
 *  5. `conversion_reconciliation_batches` — Advertiser Bulk CSV Conversion Reconciliation Audit
 *  6. `smartlink_epc_history`           — Smartlink Auto-EPC Weight Optimization Snapshots
 *  7. Additive columns on `users` (`admin_role_id`, `kyc_status`, `payout_hold_days`)
 */
if (!function_exists('run_migration_v20261204_01')) {
function run_migration_v20261204_01(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS outbound_delivery_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            delivery_type VARCHAR(32) NOT NULL DEFAULT 'postback',
            reference_id INTEGER DEFAULT NULL,
            target_url TEXT NOT NULL,
            http_method VARCHAR(8) NOT NULL DEFAULT 'GET',
            headers_json TEXT DEFAULT NULL,
            payload_body TEXT DEFAULT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'pending',
            attempts INTEGER NOT NULL DEFAULT 0,
            max_attempts INTEGER NOT NULL DEFAULT 5,
            next_retry_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_http_code INTEGER DEFAULT NULL,
            last_response TEXT DEFAULT NULL,
            last_error VARCHAR(512) DEFAULT NULL,
            completed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_odq_due ON outbound_delivery_queue(status, next_retry_at)");

        $db->exec("CREATE TABLE IF NOT EXISTS affiliate_kyc_submissions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            account_type VARCHAR(24) NOT NULL DEFAULT 'individual',
            legal_name VARCHAR(191) NOT NULL,
            country VARCHAR(8) NOT NULL DEFAULT 'US',
            tax_form_type VARCHAR(24) NOT NULL DEFAULT 'W-8BEN',
            tax_id_last4 VARCHAR(16) DEFAULT NULL,
            tax_id_enc TEXT DEFAULT NULL,
            id_type VARCHAR(32) NOT NULL DEFAULT 'passport',
            document_path VARCHAR(255) DEFAULT NULL,
            document_back_path VARCHAR(255) DEFAULT NULL,
            selfie_path VARCHAR(255) DEFAULT NULL,
            address TEXT DEFAULT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'pending',
            reviewer_id INTEGER DEFAULT NULL,
            review_notes VARCHAR(512) DEFAULT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_kyc_user ON affiliate_kyc_submissions(user_id, status)");

        $db->exec("CREATE TABLE IF NOT EXISTS admin_staff_roles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            role_key VARCHAR(48) NOT NULL UNIQUE,
            name VARCHAR(100) NOT NULL,
            description VARCHAR(255) DEFAULT NULL,
            permissions_json TEXT NOT NULL,
            is_system INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        $db->exec("CREATE TABLE IF NOT EXISTS domain_health_checks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            domain_id INTEGER DEFAULT NULL,
            domain VARCHAR(191) NOT NULL UNIQUE,
            dns_resolved INTEGER NOT NULL DEFAULT 0,
            dns_records VARCHAR(512) DEFAULT NULL,
            ssl_valid INTEGER NOT NULL DEFAULT 0,
            ssl_issuer VARCHAR(191) DEFAULT NULL,
            ssl_expires_at DATETIME DEFAULT NULL,
            ssl_days_left INTEGER DEFAULT NULL,
            http_status INTEGER DEFAULT NULL,
            latency_ms INTEGER DEFAULT NULL,
            health_status VARCHAR(24) NOT NULL DEFAULT 'unknown',
            last_error VARCHAR(512) DEFAULT NULL,
            checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        $db->exec("CREATE TABLE IF NOT EXISTS conversion_reconciliation_batches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            filename VARCHAR(191) NOT NULL,
            uploaded_by INTEGER NOT NULL,
            total_rows INTEGER NOT NULL DEFAULT 0,
            approved_count INTEGER NOT NULL DEFAULT 0,
            rejected_count INTEGER NOT NULL DEFAULT 0,
            adjusted_count INTEGER NOT NULL DEFAULT 0,
            skipped_count INTEGER NOT NULL DEFAULT 0,
            payout_delta REAL NOT NULL DEFAULT 0,
            summary_json TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        $db->exec("CREATE TABLE IF NOT EXISTS smartlink_epc_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            smartlink_id INTEGER NOT NULL,
            offer_id INTEGER NOT NULL,
            clicks_window INTEGER NOT NULL DEFAULT 0,
            revenue_window REAL NOT NULL DEFAULT 0,
            epc REAL NOT NULL DEFAULT 0,
            old_weight INTEGER NOT NULL DEFAULT 1,
            new_weight INTEGER NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        foreach ([
            'admin_role_id'    => 'INTEGER DEFAULT NULL',
            'kyc_status'       => "VARCHAR(24) NOT NULL DEFAULT 'unverified'",
            'payout_hold_days' => 'INTEGER DEFAULT NULL',
        ] as $col => $def) {
            try { $db->query("SELECT {$col} FROM users LIMIT 0"); }
            catch (Throwable $e) { try { $db->exec("ALTER TABLE users ADD COLUMN {$col} {$def}"); } catch (Throwable $e2) {} }
        }
        try { $db->query("SELECT document_back_path FROM affiliate_kyc_submissions LIMIT 0"); }
        catch (Throwable $e) { try { $db->exec("ALTER TABLE affiliate_kyc_submissions ADD COLUMN document_back_path VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e2) {} }
        try { $db->query("SELECT selfie_path FROM affiliate_kyc_submissions LIMIT 0"); }
        catch (Throwable $e) { try { $db->exec("ALTER TABLE affiliate_kyc_submissions ADD COLUMN selfie_path VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e2) {} }
    } else {
        $ddl = [
            "CREATE TABLE IF NOT EXISTS `outbound_delivery_queue` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `delivery_type` ENUM('postback','global_postback','webhook','ad_pixel') NOT NULL DEFAULT 'postback',
                `reference_id` BIGINT DEFAULT NULL,
                `target_url` VARCHAR(2048) NOT NULL,
                `http_method` ENUM('GET','POST') NOT NULL DEFAULT 'GET',
                `headers_json` TEXT DEFAULT NULL,
                `payload_body` MEDIUMTEXT DEFAULT NULL,
                `status` ENUM('pending','processing','delivered','dead_letter') NOT NULL DEFAULT 'pending',
                `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
                `next_retry_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_http_code` SMALLINT DEFAULT NULL,
                `last_response` VARCHAR(512) DEFAULT NULL,
                `last_error` VARCHAR(512) DEFAULT NULL,
                `completed_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_odq_due` (`status`, `next_retry_at`),
                KEY `idx_odq_ref` (`delivery_type`, `reference_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS `affiliate_kyc_submissions` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT NOT NULL,
                `account_type` ENUM('individual','company') NOT NULL DEFAULT 'individual',
                `legal_name` VARCHAR(191) NOT NULL,
                `country` VARCHAR(8) NOT NULL DEFAULT 'US',
                `tax_form_type` ENUM('W-9','W-8BEN','W-8BEN-E','VAT','OTHER') NOT NULL DEFAULT 'W-8BEN',
                `tax_id_last4` VARCHAR(16) DEFAULT NULL,
                `tax_id_enc` TEXT DEFAULT NULL,
                `id_type` ENUM('passport','national_id','drivers_license','business_reg') NOT NULL DEFAULT 'passport',
                `document_path` VARCHAR(255) DEFAULT NULL,
                `document_back_path` VARCHAR(255) DEFAULT NULL,
                `selfie_path` VARCHAR(255) DEFAULT NULL,
                `address` TEXT DEFAULT NULL,
                `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
                `reviewer_id` INT DEFAULT NULL,
                `review_notes` VARCHAR(512) DEFAULT NULL,
                `reviewed_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_kyc_user` (`user_id`, `status`),
                KEY `idx_kyc_status` (`status`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS `admin_staff_roles` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `role_key` VARCHAR(48) NOT NULL,
                `name` VARCHAR(100) NOT NULL,
                `description` VARCHAR(255) DEFAULT NULL,
                `permissions_json` TEXT NOT NULL,
                `is_system` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_role_key` (`role_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS `domain_health_checks` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `domain_id` INT DEFAULT NULL,
                `domain` VARCHAR(191) NOT NULL,
                `dns_resolved` TINYINT(1) NOT NULL DEFAULT 0,
                `dns_records` VARCHAR(512) DEFAULT NULL,
                `ssl_valid` TINYINT(1) NOT NULL DEFAULT 0,
                `ssl_issuer` VARCHAR(191) DEFAULT NULL,
                `ssl_expires_at` DATETIME DEFAULT NULL,
                `ssl_days_left` INT DEFAULT NULL,
                `http_status` SMALLINT DEFAULT NULL,
                `latency_ms` INT DEFAULT NULL,
                `health_status` ENUM('healthy','warning','critical','unknown') NOT NULL DEFAULT 'unknown',
                `last_error` VARCHAR(512) DEFAULT NULL,
                `checked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_domain` (`domain`),
                KEY `idx_dhc_status` (`health_status`, `ssl_days_left`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS `conversion_reconciliation_batches` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `filename` VARCHAR(191) NOT NULL,
                `uploaded_by` INT NOT NULL,
                `total_rows` INT NOT NULL DEFAULT 0,
                `approved_count` INT NOT NULL DEFAULT 0,
                `rejected_count` INT NOT NULL DEFAULT 0,
                `adjusted_count` INT NOT NULL DEFAULT 0,
                `skipped_count` INT NOT NULL DEFAULT 0,
                `payout_delta` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
                `summary_json` MEDIUMTEXT DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_crb_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS `smartlink_epc_history` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `smartlink_id` INT NOT NULL,
                `offer_id` INT NOT NULL,
                `clicks_window` INT NOT NULL DEFAULT 0,
                `revenue_window` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
                `epc` DECIMAL(12,6) NOT NULL DEFAULT 0.000000,
                `old_weight` INT NOT NULL DEFAULT 1,
                `new_weight` INT NOT NULL DEFAULT 1,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_seh_sl` (`smartlink_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($ddl as $sql) {
            try { $db->exec($sql); } catch (Throwable $e) {}
        }

        foreach ([
            'admin_role_id'    => "INT UNSIGNED DEFAULT NULL",
            'kyc_status'       => "ENUM('unverified','pending','approved','rejected') NOT NULL DEFAULT 'unverified'",
            'payout_hold_days' => "SMALLINT UNSIGNED DEFAULT NULL",
        ] as $col => $def) {
            try { $db->query("SELECT `{$col}` FROM `users` LIMIT 0"); }
            catch (Throwable $e) { try { $db->exec("ALTER TABLE `users` ADD COLUMN `{$col}` {$def}"); } catch (Throwable $e2) {} }
        }
        try { $db->query("SELECT `document_back_path` FROM `affiliate_kyc_submissions` LIMIT 0"); }
        catch (Throwable $e) { try { $db->exec("ALTER TABLE `affiliate_kyc_submissions` ADD COLUMN `document_back_path` VARCHAR(255) DEFAULT NULL AFTER `document_path`"); } catch (Throwable $e2) {} }
        try { $db->query("SELECT `selfie_path` FROM `affiliate_kyc_submissions` LIMIT 0"); }
        catch (Throwable $e) { try { $db->exec("ALTER TABLE `affiliate_kyc_submissions` ADD COLUMN `selfie_path` VARCHAR(255) DEFAULT NULL AFTER `document_back_path`"); } catch (Throwable $e2) {} }
    }

    // Seed baseline Enterprise Admin RBAC roles idempotently
    $defaultRoles = [
        [
            'role_key'    => 'super_admin',
            'name'        => 'Super Admin',
            'description' => 'Unrestricted full platform access across all modules and staff management.',
            'perms'       => ['*'],
        ],
        [
            'role_key'    => 'finance_officer',
            'name'        => 'Finance Officer',
            'description' => 'Payments, Crypto Payouts, Invoices, Advertiser Wallets, KYC review, and Reconciliation.',
            'perms'       => ['dashboard', 'reports', 'payouts', 'billing', 'kyc', 'reconciliation', 'audit_logs'],
        ],
        [
            'role_key'    => 'fraud_analyst',
            'name'        => 'Fraud Analyst',
            'description' => 'Fraud Command Center, IP Intelligence, Blocked Traffic, CTIT/SubID Blacklist, IP Bans, Clicks & Conversions.',
            'perms'       => ['dashboard', 'reports', 'fraud', 'traffic', 'integrations', 'audit_logs'],
        ],
        [
            'role_key'    => 'offer_manager',
            'name'        => 'Offer & Partner Manager',
            'description' => 'Offers, Campaigns, Smartlinks, Prelanders, Creatives, Affiliates, Advertisers, and Feeds.',
            'perms'       => ['dashboard', 'reports', 'users', 'offers', 'traffic', 'communications'],
        ],
        [
            'role_key'    => 'support_agent',
            'name'        => 'Support & Onboarding Agent',
            'description' => 'Support Chat, News, Notifications, Affiliates view, Email Change Requests, and KYC review.',
            'perms'       => ['dashboard', 'users', 'kyc', 'communications'],
        ],
    ];
    foreach ($defaultRoles as $r) {
        try {
            $chk = $db->prepare("SELECT id FROM admin_staff_roles WHERE role_key=? LIMIT 1");
            $chk->execute([$r['role_key']]);
            if (!$chk->fetch()) {
                $db->prepare(
                    "INSERT INTO admin_staff_roles (role_key, name, description, permissions_json, is_system) VALUES (?,?,?,?,1)"
                )->execute([$r['role_key'], $r['name'], $r['description'], json_encode($r['perms'])]);
            }
        } catch (Throwable $e) {}
    }
}
}

return [
    'description' => 'Phase 6 Enterprise Pro Ultra — 1st-Party JS SDK, Async Postback/Webhook Retry Queue, Affiliate KYC & Payout Holds, Admin Staff RBAC Roles, Domain DNS/SSL Health Monitor, CSV Conversion Reconciliation, and Smartlink Auto-EPC Optimizer.',
    'up'   => [
        fn(?PDO $pdo = null) => run_migration_v20261204_01($pdo),
    ],
    'down' => [
        // Non-destructive rollback: disable strict KYC gate without dropping any enterprise tables
        "INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('kyc_required_for_payout', '0') ON DUPLICATE KEY UPDATE `setting_value` = '0'",
    ],
];
