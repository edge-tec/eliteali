<?php
/**
 * Migration v20260429_02 — Fraud Score Only Mode + Auto-Block Conversions
 *
 * Adds:
 *   - score_only_mode      — when ON, no clicks/conversions are blocked; scores shown for review
 *   - auto_block_fraud_conv — when ON, conversions with score >= threshold auto-rejected
 *   - fraud_conv_threshold  — score threshold (0–100) for auto-blocking conversions
 *   - fraud_score column on conversions table
 *   - fraud_reasons column on conversions table
 *   - manual_fraud_review column (allows admin to flag as fraud without rejecting)
 */
return [
    'description' => 'Fraud Score Only Mode, Auto-Block Conversions, manual fraud review columns.',

    'up' => [
        // New settings defaults
        "INSERT INTO settings (setting_key, setting_value)
            SELECT 'score_only_mode', '0'
            WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='score_only_mode')",

        "INSERT INTO settings (setting_key, setting_value)
            SELECT 'auto_block_fraud_conv', '0'
            WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='auto_block_fraud_conv')",

        "INSERT INTO settings (setting_key, setting_value)
            SELECT 'fraud_conv_threshold', '70'
            WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='fraud_conv_threshold')",

        // Add fraud_score to conversions (if not exists)
        "ALTER TABLE conversions ADD COLUMN IF NOT EXISTS `fraud_score` TINYINT UNSIGNED NOT NULL DEFAULT 0",

        // Add fraud_reasons to conversions
        "ALTER TABLE conversions ADD COLUMN IF NOT EXISTS `fraud_reasons` VARCHAR(512) DEFAULT NULL",

        // Add manual_fraud flag (admin can mark as fraud independently of status)
        "ALTER TABLE conversions ADD COLUMN IF NOT EXISTS `marked_fraud` TINYINT(1) NOT NULL DEFAULT 0",
        "ALTER TABLE conversions ADD COLUMN IF NOT EXISTS `marked_fraud_at` DATETIME DEFAULT NULL",
        "ALTER TABLE conversions ADD COLUMN IF NOT EXISTS `marked_fraud_by` INT DEFAULT NULL",
    ],

    'down' => [
        "UPDATE settings SET setting_value='0' WHERE setting_key='score_only_mode'",
        "UPDATE settings SET setting_value='0' WHERE setting_key='auto_block_fraud_conv'",
        // Columns intentionally not dropped.
    ],
];
