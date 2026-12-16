-- eliteali.com Database Schema
SET FOREIGN_KEY_CHECKS=0;
SET sql_mode = '';

CREATE TABLE IF NOT EXISTS `settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text,
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(100) NOT NULL,
  `email` varchar(191) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','affiliate','advertiser','manager') NOT NULL DEFAULT 'affiliate',
  `status` enum('active','pending','suspended','banned') NOT NULL DEFAULT 'pending',
  `first_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `company` varchar(191) DEFAULT NULL,
  `country` varchar(10) DEFAULT NULL,
  `skype` varchar(100) DEFAULT NULL,
  `telegram` varchar(100) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `street_address` varchar(255) DEFAULT NULL,
  `discord` varchar(100) DEFAULT NULL,
  `target_geos` varchar(500) DEFAULT NULL,
  `traffic_sources` varchar(500) DEFAULT NULL,
  `traffic_volume` varchar(50) DEFAULT NULL,
  `portfolio_url` varchar(255) DEFAULT NULL,
  `marketing_experience` text DEFAULT NULL,
  `heard_about` varchar(255) DEFAULT NULL,
  `balance` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `total_earned` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `commission_type` enum('cpa','revshare','both') DEFAULT 'cpa',
  `payment_method` varchar(50) DEFAULT NULL,
  `payment_details` text DEFAULT NULL,
  `api_key` varchar(64) DEFAULT NULL,
  `referral_code` varchar(20) DEFAULT NULL,
  `referred_by` int(11) DEFAULT NULL,
  `manager_id` int(11) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `ip_registered` varchar(45) DEFAULT NULL,
  `two_fa_secret` varchar(64) DEFAULT NULL,
  `two_fa_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `email_verified` tinyint(1) NOT NULL DEFAULT '0',
  `email_verification_token` varchar(64) DEFAULT NULL,
  `auto_hide_conversions` tinyint(1) NOT NULL DEFAULT '0',
  `payout_modifier` decimal(5,2) NOT NULL DEFAULT '0.00',
  `conversion_daily_cap` int(11) DEFAULT NULL,
  `conversion_monthly_cap` int(11) DEFAULT NULL,
  `manager_commission_rate` decimal(5,2) NOT NULL DEFAULT '10.00',
  `referral_commission_rate` decimal(5,2) NOT NULL DEFAULT '5.00',
  `manager_balance` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `manager_permissions` text DEFAULT NULL,
  `theme` enum('dark','light') NOT NULL DEFAULT 'dark',
  `theme_override` varchar(50) DEFAULT NULL,
  `last_login` datetime DEFAULT NULL,
  `last_login_ip` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `api_key` (`api_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `offers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `advertiser_id` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `preview_url` varchar(512) DEFAULT NULL,
  `tracking_url` varchar(512) NOT NULL,
  `payout` decimal(10,4) NOT NULL DEFAULT '0.0000',
  `revenue` decimal(10,4) NOT NULL DEFAULT '0.0000',
  `payout_type` enum('CPA','CPL','CPI','CPS','CPC','DOI','SOI','RevShare','PPS','PPL','Trial','Other') NOT NULL DEFAULT 'CPA',
  `offer_type` varchar(50) DEFAULT NULL,
  `revshare_percent` decimal(5,2) DEFAULT NULL,
  `revshare_percentage` decimal(5,2) NOT NULL DEFAULT '0.00',
  `category` varchar(100) DEFAULT NULL,
  `geo_targets` text DEFAULT NULL,
  `device_targets` text DEFAULT NULL,
  `os_targets` text DEFAULT NULL,
  `status` enum('active','paused','pending','expired') NOT NULL DEFAULT 'pending',
  `visibility` enum('public','private') NOT NULL DEFAULT 'public',
  `daily_cap` int(11) DEFAULT NULL,
  `monthly_cap` int(11) DEFAULT NULL,
  `global_cap` int(11) DEFAULT NULL,
  `daily_click_cap` int(11) DEFAULT NULL,
  `thumbnail` varchar(255) DEFAULT NULL,
  `thumbnail_url` varchar(512) DEFAULT NULL,
  `postback_url` varchar(1024) DEFAULT NULL,
  `tracking_type` enum('server','pixel','hybrid') DEFAULT 'server',
  `cookie_duration` int(11) DEFAULT '30',
  `require_approval` tinyint(1) NOT NULL DEFAULT '0',
  `auto_approve` tinyint(1) NOT NULL DEFAULT '0',
  `auto_hide` tinyint(1) NOT NULL DEFAULT '0',
  `auto_hide_percent` tinyint(3) UNSIGNED NOT NULL DEFAULT '0',
  `prelander_id` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `advertiser_id` (`advertiser_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `campaigns` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `offer_id` int(11) NOT NULL,
  `affiliate_id` int(11) NOT NULL,
  `status` enum('active','paused','pending','rejected') NOT NULL DEFAULT 'pending',
  `custom_payout` decimal(10,4) DEFAULT NULL,
  `daily_cap` int(11) DEFAULT NULL,
  `monthly_cap` int(11) DEFAULT NULL,
  `global_cap` int(11) DEFAULT NULL,
  `tracking_link` varchar(512) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `approved_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `offer_affiliate` (`offer_id`,`affiliate_id`),
  KEY `affiliate_id` (`affiliate_id`),
  KEY `offer_id` (`offer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `clicks` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `click_id` varchar(36) NOT NULL,
  `aff_click_id` varchar(128) DEFAULT NULL,
  `campaign_id` int(11) DEFAULT NULL,
  `offer_id` int(11) DEFAULT NULL,
  `affiliate_id` int(11) DEFAULT NULL,
  `smartlink_id` int(11) DEFAULT NULL,
  `ip` varchar(45) NOT NULL,
  `user_agent` varchar(512) DEFAULT NULL,
  `referer` varchar(512) DEFAULT NULL,
  `country` varchar(5) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `region` varchar(100) DEFAULT NULL,
  `isp` varchar(191) DEFAULT NULL,
  `device` enum('desktop','mobile','tablet','other') DEFAULT 'other',
  `os` varchar(50) DEFAULT NULL,
  `browser` varchar(100) DEFAULT NULL,
  `sub1` varchar(255) DEFAULT NULL,
  `sub2` varchar(255) DEFAULT NULL,
  `sub3` varchar(255) DEFAULT NULL,
  `sub4` varchar(255) DEFAULT NULL,
  `sub5` varchar(255) DEFAULT NULL,
  `is_unique` tinyint(1) NOT NULL DEFAULT '1',
  `is_fraud` tinyint(1) NOT NULL DEFAULT '0',
  `fraud_score` tinyint(3) UNSIGNED NOT NULL DEFAULT '0',
  `fraud_reasons` varchar(512) DEFAULT NULL,
  `marked_fraud` tinyint(1) NOT NULL DEFAULT '0',
  `marked_fraud_at` datetime DEFAULT NULL,
  `marked_fraud_by` int(11) DEFAULT NULL,
  `fraud_reason` varchar(255) DEFAULT NULL,
  `converted` tinyint(1) NOT NULL DEFAULT '0',
  `domain` varchar(191) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `click_id` (`click_id`),
  KEY `affiliate_id` (`affiliate_id`),
  KEY `offer_id` (`offer_id`),
  KEY `campaign_id` (`campaign_id`),
  KEY `created_at` (`created_at`),
  KEY `ip` (`ip`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `conversions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `click_id` varchar(36) DEFAULT NULL,
  `campaign_id` int(11) DEFAULT NULL,
  `offer_id` int(11) DEFAULT NULL,
  `affiliate_id` int(11) DEFAULT NULL,
  `advertiser_id` int(11) DEFAULT NULL,
  `payout` decimal(10,4) NOT NULL DEFAULT '0.0000',
  `advertiser_payout` decimal(10,4) DEFAULT NULL,
  `status` enum('pending','approved','rejected','auto_hidden','chargeback') NOT NULL DEFAULT 'pending',
  `transaction_id` varchar(191) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `country` varchar(5) DEFAULT NULL,
  `device` varchar(30) DEFAULT NULL,
  `sub1` varchar(255) DEFAULT NULL,
  `sub2` varchar(255) DEFAULT NULL,
  `sub3` varchar(255) DEFAULT NULL,
  `sub4` varchar(255) DEFAULT NULL,
  `sub5` varchar(255) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `is_fraud` tinyint(1) NOT NULL DEFAULT '0',
  `fraud_score` tinyint(3) UNSIGNED NOT NULL DEFAULT '0',
  `fraud_reasons` varchar(512) DEFAULT NULL,
  `marked_fraud` tinyint(1) NOT NULL DEFAULT '0',
  `marked_fraud_at` datetime DEFAULT NULL,
  `marked_fraud_by` int(11) DEFAULT NULL,
  `balance_credited` tinyint(1) NOT NULL DEFAULT '0',
  `postback_fired` tinyint(1) NOT NULL DEFAULT '0',
  `postback_fired_at` datetime DEFAULT NULL,
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `affiliate_id` (`affiliate_id`),
  KEY `campaign_id` (`campaign_id`),
  KEY `click_id` (`click_id`),
  KEY `created_at` (`created_at`),
  KEY `status` (`status`),
  KEY `transaction_id` (`transaction_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `smartlinks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `affiliate_id` int(11) DEFAULT NULL,
  `name` varchar(191) NOT NULL,
  `slug` varchar(100) NOT NULL,
  `type` enum('global','custom') NOT NULL DEFAULT 'custom',
  `rotation` enum('weighted','round_robin','random','geo','device') NOT NULL DEFAULT 'weighted',
  `status` enum('active','paused') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `affiliate_id` (`affiliate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `smartlink_offers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `smartlink_id` int(11) NOT NULL,
  `offer_id` int(11) NOT NULL,
  `weight` int(11) NOT NULL DEFAULT '100',
  `geo_filter` text DEFAULT NULL,
  `device_filter` text DEFAULT NULL,
  `status` enum('active','paused') NOT NULL DEFAULT 'active',
  PRIMARY KEY (`id`),
  KEY `smartlink_id` (`smartlink_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `postbacks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `affiliate_id` int(11) DEFAULT NULL,
  `name` varchar(191) DEFAULT NULL,
  `url` text NOT NULL,
  `event` enum('conversion','click','both') NOT NULL DEFAULT 'conversion',
  `method` enum('GET','POST') NOT NULL DEFAULT 'GET',
  `status` enum('active','paused') NOT NULL DEFAULT 'active',
  `is_global` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `affiliate_id` (`affiliate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `postback_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `postback_id` int(11) DEFAULT NULL,
  `conversion_id` int(11) DEFAULT NULL,
  `url` text DEFAULT NULL,
  `response_code` int(11) DEFAULT NULL,
  `response_body` text DEFAULT NULL,
  `status` enum('success','failed','pending') DEFAULT 'pending',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `conversion_id` (`conversion_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ip_bans` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) NOT NULL,
  `ip_range` varchar(100) DEFAULT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `banned_by` int(11) DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ip` (`ip`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `fraud_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `click_id` varchar(36) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `affiliate_id` int(11) DEFAULT NULL,
  `type` enum('vpn','bot','duplicate','blacklisted_ip','suspicious_ua','rate_limit','proxy','datacenter') NOT NULL,
  `details` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `affiliate_id` (`affiliate_id`),
  KEY `click_id` (`click_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `domains` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `domain` varchar(191) NOT NULL,
  `type` enum('tracking','landing','both') NOT NULL DEFAULT 'tracking',
  `affiliate_id` int(11) DEFAULT NULL,
  `ssl` tinyint(1) NOT NULL DEFAULT '0',
  `status` enum('active','pending','inactive') NOT NULL DEFAULT 'pending',
  `default_redirect` varchar(512) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `domain` (`domain`),
  KEY `affiliate_id` (`affiliate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `chat_messages` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `sender_id` int(11) NOT NULL,
  `receiver_id` int(11) DEFAULT NULL,
  `room` varchar(100) DEFAULT 'general',
  `message` text NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `sender_id` (`sender_id`),
  KEY `receiver_id` (`receiver_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `type` enum('info','success','warning','danger') NOT NULL DEFAULT 'info',
  `link` varchar(512) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `payout_rules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `campaign_id` int(11) NOT NULL,
  `rule_type` enum('country','device','os') NOT NULL,
  `rule_value` varchar(100) NOT NULL,
  `payout` decimal(10,4) NOT NULL,
  `status` enum('active','paused') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `campaign_id` (`campaign_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `payment_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `affiliate_id` int(11) NOT NULL,
  `amount` decimal(15,4) NOT NULL,
  `method` varchar(50) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `status` enum('pending','processing','paid','rejected') NOT NULL DEFAULT 'pending',
  `notes` text DEFAULT NULL,
  `processed_by` int(11) DEFAULT NULL,
  `processed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `affiliate_id` (`affiliate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sessions` (
  `session_id` varchar(128) NOT NULL,
  `user_id` int(11) NOT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `user_agent` varchar(512) DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS=1;
