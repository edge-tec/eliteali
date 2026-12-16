<?php
/**
 * One-click database migration runner.
 * Visit this URL once to apply all new tables/columns, then delete or protect it.
 * Only accessible when logged in as admin (or when a secret token is provided).
 */
if (!file_exists(__DIR__ . '/config.php')) { die('Not installed.'); }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/core/functions.php';
startSecureSession();
sendSecurityHeaders();

// Strict security: require active admin with 'system' RBAC permission
$user = currentUser();
$isAdmin = $user && $user['role'] === 'admin';
if ($isAdmin && file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
    require_once __DIR__ . '/core/services/AdminRbacService.php';
    $isAdmin = (new AdminRbacService())->hasPermission($user, 'system');
}
if (!$isAdmin) {
    http_response_code(403);
    die('<h2 style="font-family:monospace;color:red">403 – System Admin login required. <a href="/login">Login</a> as Super Admin first, then revisit this page.</h2>');
}

$pdo = db();
$results = [];

$statements = [
    // Offers: new columns
    "ALTER TABLE `offers` MODIFY COLUMN `payout_type` ENUM('CPA','CPL','CPI','CPS','CPC','DOI','SOI','RevShare','PPS','PPL','Trial','Other') NOT NULL DEFAULT 'CPA'",
    "ALTER TABLE `offers` ADD COLUMN IF NOT EXISTS `offer_type` VARCHAR(50) DEFAULT NULL",
    "ALTER TABLE `offers` ADD COLUMN IF NOT EXISTS `revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000",
    "ALTER TABLE `offers` ADD COLUMN IF NOT EXISTS `thumbnail_url` VARCHAR(512) DEFAULT NULL",
    // RevShare percentage (0–100). Payout for RevShare offers = revenue × pct / 100.
    "ALTER TABLE `offers` ADD COLUMN IF NOT EXISTS `revshare_percentage` DECIMAL(5,2) NOT NULL DEFAULT 0.00",

    // Offer landing pages
    "CREATE TABLE IF NOT EXISTS `offer_landing_pages` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `offer_id` INT NOT NULL,
      `name` VARCHAR(255) NOT NULL DEFAULT 'Default',
      `url` VARCHAR(1024) NOT NULL,
      `is_default` TINYINT(1) NOT NULL DEFAULT 0,
      `sort_order` SMALLINT NOT NULL DEFAULT 0,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `offer_id` (`offer_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    // Offer payout rules (country/device based — offer level, not campaign)
    "CREATE TABLE IF NOT EXISTS `offer_payout_rules` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `offer_id` INT NOT NULL,
      `rule_type` ENUM('country','device','os') NOT NULL DEFAULT 'country',
      `rule_value` VARCHAR(100) NOT NULL,
      `payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
      `revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
      `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `offer_id` (`offer_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    // Users columns
    "ALTER TABLE `users` MODIFY COLUMN `role` ENUM('admin','affiliate','advertiser','manager') NOT NULL DEFAULT 'affiliate'",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `manager_id` INT(11) DEFAULT NULL AFTER `referred_by`",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `theme` ENUM('dark','light') NOT NULL DEFAULT 'dark'",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `manager_commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 10.00",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `referral_commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 5.00",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `manager_balance` DECIMAL(15,4) NOT NULL DEFAULT 0.0000",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `manager_permissions` TEXT DEFAULT NULL",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `auto_hide_conversions` TINYINT(1) NOT NULL DEFAULT 0",

    // Conversions & Clicks columns
    "ALTER TABLE `conversions` ADD COLUMN IF NOT EXISTS `fraud_score` TINYINT UNSIGNED NOT NULL DEFAULT 0",
    "ALTER TABLE `conversions` ADD COLUMN IF NOT EXISTS `traffic_source` VARCHAR(100) DEFAULT NULL AFTER `device`",
    "ALTER TABLE `clicks` ADD COLUMN IF NOT EXISTS `traffic_source` VARCHAR(100) DEFAULT NULL AFTER `referer`",

    // Offers columns
    "ALTER TABLE `offers` ADD COLUMN IF NOT EXISTS `auto_hide` TINYINT(1) NOT NULL DEFAULT 0",
    "ALTER TABLE `offers` ADD COLUMN IF NOT EXISTS `auto_hide_percent` TINYINT UNSIGNED NOT NULL DEFAULT 0",

    // Payment requests
    "ALTER TABLE `payment_requests` ADD COLUMN IF NOT EXISTS `pdf_path` VARCHAR(255) DEFAULT NULL",

    // New tables
    "CREATE TABLE IF NOT EXISTS `login_logs` (
      `id` BIGINT NOT NULL AUTO_INCREMENT,
      `user_id` INT NOT NULL,
      `ip` VARCHAR(45) DEFAULT NULL,
      `user_agent` VARCHAR(512) DEFAULT NULL,
      `country` VARCHAR(5) DEFAULT NULL,
      `status` ENUM('success','failed') NOT NULL DEFAULT 'success',
      `impersonated_by` INT DEFAULT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `user_id` (`user_id`),
      KEY `created_at` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `news` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `title` VARCHAR(255) NOT NULL,
      `content` TEXT NOT NULL,
      `excerpt` VARCHAR(512) DEFAULT NULL,
      `created_by` INT NOT NULL,
      `target_role` ENUM('all','affiliate','advertiser','manager') NOT NULL DEFAULT 'all',
      `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
      `status` ENUM('published','draft') NOT NULL DEFAULT 'published',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `email_change_requests` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `user_id` INT NOT NULL,
      `old_email` VARCHAR(191) NOT NULL,
      `new_email` VARCHAR(191) NOT NULL,
      `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
      `reviewed_by` INT DEFAULT NULL,
      `reviewed_at` DATETIME DEFAULT NULL,
      `notes` TEXT DEFAULT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `manager_commissions` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `manager_id` INT NOT NULL,
      `affiliate_id` INT NOT NULL,
      `conversion_id` INT NOT NULL,
      `advertiser_revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
      `affiliate_payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
      `net_profit` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
      `commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 10.00,
      `commission_amount` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
      `status` ENUM('pending','paid') NOT NULL DEFAULT 'pending',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `manager_id` (`manager_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `manager_payment_requests` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `manager_id` INT NOT NULL,
      `amount` DECIMAL(15,4) NOT NULL,
      `method` VARCHAR(50) DEFAULT NULL,
      `details` TEXT DEFAULT NULL,
      `status` ENUM('pending','processing','paid','rejected') NOT NULL DEFAULT 'pending',
      `notes` TEXT DEFAULT NULL,
      `pdf_path` VARCHAR(255) DEFAULT NULL,
      `processed_by` INT DEFAULT NULL,
      `processed_at` DATETIME DEFAULT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `referral_commissions` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `referrer_id` INT NOT NULL,
      `referred_id` INT NOT NULL,
      `conversion_id` INT DEFAULT NULL,
      `amount` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
      `commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 5.00,
      `type` ENUM('affiliate','manager') NOT NULL DEFAULT 'affiliate',
      `status` ENUM('pending','paid') NOT NULL DEFAULT 'pending',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `short_urls` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `affiliate_id` INT NOT NULL,
      `original_url` VARCHAR(1024) NOT NULL,
      `short_url` VARCHAR(512) DEFAULT NULL,
      `short_code` VARCHAR(50) DEFAULT NULL,
      `provider` VARCHAR(50) DEFAULT 'shroo.link',
      `clicks` INT NOT NULL DEFAULT 0,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `uploads` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `file_type` VARCHAR(50) NOT NULL,
      `file_path` VARCHAR(255) NOT NULL,
      `uploaded_by` INT DEFAULT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `registration_questions` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `question` VARCHAR(512) NOT NULL,
      `field_type` ENUM('text','textarea','select','checkbox') NOT NULL DEFAULT 'text',
      `options` TEXT DEFAULT NULL,
      `required` TINYINT(1) NOT NULL DEFAULT 0,
      `sort_order` SMALLINT NOT NULL DEFAULT 0,
      `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS `user_registration_answers` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `user_id` INT NOT NULL,
      `question_id` INT NOT NULL,
      `answer` TEXT NOT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `user_id` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    // 2FA & email verification columns for users
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `email_verified` TINYINT(1) NOT NULL DEFAULT 0",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `email_verification_token` VARCHAR(64) DEFAULT NULL",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `two_fa_secret` VARCHAR(32) DEFAULT NULL",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `two_fa_enabled` TINYINT(1) NOT NULL DEFAULT 0",

    // Affiliate conversion caps and payout modifier
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `conversion_daily_cap` INT DEFAULT NULL",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `conversion_monthly_cap` INT DEFAULT NULL",
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `payout_modifier` DECIMAL(5,2) NOT NULL DEFAULT 0.00",

    // Affiliate payout overrides table (per-affiliate per-offer)
    "CREATE TABLE IF NOT EXISTS `affiliate_payout_overrides` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `affiliate_id` INT NOT NULL,
      `offer_id` INT NOT NULL,
      `custom_payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `aff_offer` (`affiliate_id`, `offer_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    // Theme override per user (admin-set dashboard design theme)
    "ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `theme_override` VARCHAR(50) DEFAULT NULL",

    // Prelander templates
    "CREATE TABLE IF NOT EXISTS `prelander_templates` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `name` VARCHAR(255) NOT NULL,
      `description` VARCHAR(512) DEFAULT NULL,
      `html_content` LONGTEXT NOT NULL,
      `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    // Prelander assignment on offers
    "ALTER TABLE `offers` ADD COLUMN IF NOT EXISTS `prelander_id` INT DEFAULT NULL",

    // Affiliate-tracker click_id storage on the click row (for postback echo-back)
    "ALTER TABLE `clicks` ADD COLUMN IF NOT EXISTS `aff_click_id` VARCHAR(128) DEFAULT NULL",

    // Balance transactions ledger (every credit/debit logged for the affiliate dashboard)
    "CREATE TABLE IF NOT EXISTS `balance_transactions` (
      `id` BIGINT NOT NULL AUTO_INCREMENT,
      `user_id` INT NOT NULL,
      `amount` DECIMAL(15,4) NOT NULL,
      `type` ENUM('credit','debit') NOT NULL,
      `reason` VARCHAR(80) NOT NULL,
      `reference_type` VARCHAR(40) DEFAULT NULL,
      `reference_id` INT DEFAULT NULL,
      `balance_before` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
      `balance_after` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
      `notes` VARCHAR(500) DEFAULT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `user_id` (`user_id`),
      KEY `reference` (`reference_type`, `reference_id`),
      KEY `created_at` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    // Idempotency markers for balance side-effects
    "ALTER TABLE `conversions` ADD COLUMN IF NOT EXISTS `balance_credited` TINYINT(1) NOT NULL DEFAULT 0",
    "ALTER TABLE `payment_requests` ADD COLUMN IF NOT EXISTS `balance_deducted` TINYINT(1) NOT NULL DEFAULT 0",

    // Widen postback URL columns — varchar(512) silently truncates long URLs with many macros
    "ALTER TABLE `postbacks` MODIFY COLUMN IF EXISTS `url` TEXT NOT NULL",
    "ALTER TABLE `postback_logs` MODIFY COLUMN IF EXISTS `url` TEXT DEFAULT NULL",

    // Add transaction_id index for faster duplicate-check lookups
    "ALTER TABLE `conversions` ADD INDEX IF NOT EXISTS `transaction_id` (`transaction_id`)",

    // Ensure balance_credited exists (idempotency flag for conversion approval)
    "ALTER TABLE `conversions` ADD COLUMN IF NOT EXISTS `balance_credited` TINYINT(1) NOT NULL DEFAULT 0",

    // Auto-block fraud conversions when enabled (Score Only Mode bypasses this)
    "CREATE TABLE IF NOT EXISTS `auto_hide_rules` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `name` VARCHAR(255) NOT NULL,
      `rule_type` ENUM('global','offer','affiliate') NOT NULL DEFAULT 'global',
      `target_id` INT DEFAULT NULL,
      `target_name` VARCHAR(255) DEFAULT NULL,
      `hide_percent` TINYINT UNSIGNED NOT NULL DEFAULT 10,
      `reason` VARCHAR(500) DEFAULT NULL,
      `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `status` (`status`),
      KEY `rule_type` (`rule_type`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];

$passed = 0;
$failed = 0;

foreach ($statements as $sql) {
    $label = substr(trim(preg_replace('/\s+/', ' ', $sql)), 0, 80) . '...';
    try {
        $pdo->exec($sql);
        $results[] = ['ok' => true, 'sql' => $label];
        $passed++;
    } catch (PDOException $e) {
        // "Duplicate column" errors are acceptable (column already exists in MySQL <8)
        if (str_contains($e->getMessage(), 'Duplicate column') || str_contains($e->getMessage(), '1060')) {
            $results[] = ['ok' => true, 'sql' => $label . ' (already exists)'];
            $passed++;
        } else {
            $results[] = ['ok' => false, 'sql' => $label, 'err' => $e->getMessage()];
            $failed++;
        }
    }
}

// Backfill revshare_percentage from legacy revshare_percent column when present.
// Only runs once — the WHERE clause skips rows that already have a value.
try {
    $offerCols = $pdo->query("SHOW COLUMNS FROM `offers`")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('revshare_percent', $offerCols, true) && in_array('revshare_percentage', $offerCols, true)) {
        $pdo->exec("UPDATE `offers`
                       SET `revshare_percentage` = LEAST(GREATEST(COALESCE(`revshare_percent`, 0), 0), 100)
                     WHERE (`revshare_percentage` IS NULL OR `revshare_percentage` = 0)
                       AND `revshare_percent` IS NOT NULL");
    }
} catch (Exception $e) {}

// Insert default settings if not present
$defaultSettings = [
    ['auto_hide_percent', '0'],
    ['terms_required', '0'],
    ['terms_and_conditions', ''],
    ['registration_email', '1'],
    ['pending_account_message', "Your account is currently inactive. Please contact support for activation.\nTelegram: @eliteali"],
    ['turnstile_enabled', '0'],
    ['turnstile_site_key', ''],
    ['turnstile_secret_key', ''],
    ['email_verification_required', '0'],
    ['two_fa_optional', '1'],
    ['global_theme', 'default'],
    ['allow_user_theme', '1'],
    ['role_theme_admin', ''],
    ['role_theme_affiliate', ''],
    ['role_theme_manager', ''],
    ['role_theme_advertiser', ''],
];
foreach ($defaultSettings as [$k, $v]) {
    try {
        $c = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key=?"); $c->execute([$k]);
        if (!(int)$c->fetchColumn()) {
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?)")->execute([$k, $v]);
        }
    } catch (Exception $e) {}
}

// Enterprise SEO Migration
$seoMigFile = __DIR__ . '/core/migrations/v20260803_01_enterprise_seo_system.php';
if (file_exists($seoMigFile)) {
    $seoMigFunc = require $seoMigFile;
    if (is_callable($seoMigFunc)) {
        $seoRes = $seoMigFunc($pdo);
        foreach ($seoRes as $sr) {
            $results[] = ['sql' => $sr['query'], 'ok' => ($sr['status'] === 'OK'), 'err' => $sr['status']];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Migration Runner</title>
<style>
  body { font-family: monospace; background: #0d1117; color: #f1f5f9; padding: 32px; }
  h2 { color: #a78bfa; }
  .ok  { color: #10b981; }
  .err { color: #ef4444; }
  .summary { font-size: 16px; font-weight: bold; margin: 24px 0 12px; }
  ul { list-style: none; padding: 0; }
  li { padding: 4px 0; font-size: 12px; border-bottom: 1px solid #1e2a3a; }
  .del { background: #1e2a3a; padding: 12px 16px; border-radius: 8px; margin-top: 24px; color: #f59e0b; }
</style>
</head>
<body>
<h2>Migration Runner</h2>
<div class="summary">
  <?= $failed === 0 ? '<span class="ok">✓ All statements passed</span>' : "<span class=\"err\">⚠ $failed failed, $passed passed</span>" ?>
</div>
<ul>
<?php foreach ($results as $r): ?>
<li class="<?= $r['ok'] ? 'ok' : 'err' ?>">
  <?= $r['ok'] ? '✓' : '✗' ?> <?= htmlspecialchars($r['sql']) ?>
  <?php if (!$r['ok']): ?> — <?= htmlspecialchars($r['err']) ?><?php endif; ?>
</li>
<?php endforeach; ?>
</ul>
<div class="del">
  ⚠ Delete or rename <strong>migrate.php</strong> from your server after running this.
</div>
</body>
</html>
