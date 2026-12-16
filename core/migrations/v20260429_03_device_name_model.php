<?php
/**
 * Migration: Add device_name and device_model columns to clicks table.
 * Enables Feature 2 — device brand/model tracking in Click and Conversion reports.
 */
return [
    'version'     => 'v20260429_03',
    'description' => 'Add device_name and device_model columns to clicks table',
    'up' => function (PDO $db): void {
        // Add device_name if missing
        try {
            $db->query("SELECT device_name FROM clicks LIMIT 0");
        } catch (PDOException $e) {
            $db->exec("ALTER TABLE clicks ADD COLUMN device_name VARCHAR(100) DEFAULT NULL AFTER device");
        }
        // Add device_model if missing
        try {
            $db->query("SELECT device_model FROM clicks LIMIT 0");
        } catch (PDOException $e) {
            $db->exec("ALTER TABLE clicks ADD COLUMN device_model VARCHAR(100) DEFAULT NULL AFTER device_name");
        }
    },
];
