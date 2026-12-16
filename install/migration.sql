-- eliteali.com Feature Migration
-- Run this after the initial schema.sql

SET FOREIGN_KEY_CHECKS=0;

-- 1. Add manager role + new user columns
ALTER TABLE `users`
  MODIFY COLUMN `role` ENUM('admin','affiliate','advertiser','manager') NOT NULL DEFAULT 'affiliate',
  ADD COLUMN IF NOT EXISTS `manager_id` INT(11) DEFAULT NULL AFTER `referred_by`,
  ADD COLUMN IF NOT EXISTS `theme` ENUM('dark','light') NOT NULL DEFAULT 'dark' AFTER `manager_id`,
  ADD COLUMN IF NOT EXISTS `manager_commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 10.00 AFTER `theme`,
  ADD COLUMN IF NOT EXISTS `referral_commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 5.00 AFTER `manager_commission_rate`,
  ADD COLUMN IF NOT EXISTS `manager_balance` DECIMAL(15,4) NOT NULL DEFAULT 0.0000 AFTER `referral_commission_rate`,
  ADD COLUMN IF NOT EXISTS `manager_permissions` TEXT DEFAULT NULL AFTER `manager_balance`;

-- 1b. Extended affiliate registration fields
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `phone` VARCHAR(30) DEFAULT NULL AFTER `telegram`,
  ADD COLUMN IF NOT EXISTS `street_address` VARCHAR(255) DEFAULT NULL AFTER `phone`,
  ADD COLUMN IF NOT EXISTS `discord` VARCHAR(100) DEFAULT NULL AFTER `street_address`,
  ADD COLUMN IF NOT EXISTS `target_geos` VARCHAR(500) DEFAULT NULL AFTER `discord`,
  ADD COLUMN IF NOT EXISTS `traffic_sources` VARCHAR(500) DEFAULT NULL AFTER `target_geos`,
  ADD COLUMN IF NOT EXISTS `traffic_volume` VARCHAR(50) DEFAULT NULL AFTER `traffic_sources`,
  ADD COLUMN IF NOT EXISTS `portfolio_url` VARCHAR(255) DEFAULT NULL AFTER `traffic_volume`,
  ADD COLUMN IF NOT EXISTS `marketing_experience` TEXT DEFAULT NULL AFTER `portfolio_url`,
  ADD COLUMN IF NOT EXISTS `heard_about` VARCHAR(255) DEFAULT NULL AFTER `marketing_experience`;

-- 2. Add fraud_score to conversions
ALTER TABLE `conversions`
  ADD COLUMN IF NOT EXISTS `fraud_score` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `is_fraud`;

-- 3. Add pdf_path to payment_requests
ALTER TABLE `payment_requests`
  ADD COLUMN IF NOT EXISTS `pdf_path` VARCHAR(255) DEFAULT NULL AFTER `notes`;

-- 4. Login logs
CREATE TABLE IF NOT EXISTS `login_logs` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5. News/announcements
CREATE TABLE IF NOT EXISTS `news` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(255) NOT NULL,
  `content` TEXT NOT NULL,
  `excerpt` VARCHAR(512) DEFAULT NULL,
  `created_by` INT NOT NULL,
  `target_role` ENUM('all','affiliate','advertiser','manager') NOT NULL DEFAULT 'all',
  `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
  `status` ENUM('published','draft') NOT NULL DEFAULT 'published',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `created_at` (`created_at`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 6. Email change requests
CREATE TABLE IF NOT EXISTS `email_change_requests` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `old_email` VARCHAR(191) NOT NULL,
  `new_email` VARCHAR(191) NOT NULL,
  `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `reviewed_by` INT DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7. Manager commissions (Net Profit mode)
CREATE TABLE IF NOT EXISTS `manager_commissions` (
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
  KEY `manager_id` (`manager_id`),
  KEY `affiliate_id` (`affiliate_id`),
  KEY `conversion_id` (`conversion_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 8. Manager payment requests
CREATE TABLE IF NOT EXISTS `manager_payment_requests` (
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
  PRIMARY KEY (`id`),
  KEY `manager_id` (`manager_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 9. Referral commissions
CREATE TABLE IF NOT EXISTS `referral_commissions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `referrer_id` INT NOT NULL,
  `referred_id` INT NOT NULL,
  `conversion_id` INT DEFAULT NULL,
  `amount` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
  `commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 5.00,
  `type` ENUM('affiliate','manager') NOT NULL DEFAULT 'affiliate',
  `status` ENUM('pending','paid') NOT NULL DEFAULT 'pending',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `referrer_id` (`referrer_id`),
  KEY `referred_id` (`referred_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 10. Short URLs (shroo.link integration)
CREATE TABLE IF NOT EXISTS `short_urls` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `affiliate_id` INT NOT NULL,
  `original_url` VARCHAR(1024) NOT NULL,
  `short_url` VARCHAR(512) DEFAULT NULL,
  `short_code` VARCHAR(50) DEFAULT NULL,
  `provider` VARCHAR(50) DEFAULT 'shroo.link',
  `clicks` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `affiliate_id` (`affiliate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 11. Uploads directory marker
CREATE TABLE IF NOT EXISTS `uploads` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `file_type` VARCHAR(50) NOT NULL,
  `file_path` VARCHAR(255) NOT NULL,
  `uploaded_by` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS=1;

-- v20260429_02: Fraud Score Only Mode + Auto-Block Conversions
ALTER TABLE `conversions`
  ADD COLUMN IF NOT EXISTS `fraud_score` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `fraud_reasons` VARCHAR(512) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `marked_fraud` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `marked_fraud_at` DATETIME DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `marked_fraud_by` INT DEFAULT NULL;

INSERT INTO settings (setting_key, setting_value) SELECT 'score_only_mode', '0' WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='score_only_mode');
INSERT INTO settings (setting_key, setting_value) SELECT 'auto_block_fraud_conv', '0' WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='auto_block_fraud_conv');
INSERT INTO settings (setting_key, setting_value) SELECT 'fraud_conv_threshold', '70' WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='fraud_conv_threshold');

-- v20260429_03: Add device_name and device_model columns to clicks table
ALTER TABLE `clicks`
  ADD COLUMN IF NOT EXISTS `device_name` VARCHAR(100) DEFAULT NULL AFTER `device`,
  ADD COLUMN IF NOT EXISTS `device_model` VARCHAR(100) DEFAULT NULL AFTER `device_name`;
