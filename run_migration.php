<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/core/functions.php';
if (PHP_SAPI !== 'cli') {
    startSecureSession();
    sendSecurityHeaders();
    $user = requireRole('admin');
    if (file_exists(__DIR__ . '/core/services/AdminRbacService.php')) {
        require_once __DIR__ . '/core/services/AdminRbacService.php';
        if (!(new AdminRbacService())->hasPermission($user, 'system')) {
            http_response_code(403);
            exit('403 Forbidden — System administrator permission required.');
        }
    }
}
$pdo = db();
$sql = "CREATE TABLE IF NOT EXISTS `short_urls` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
$pdo->exec($sql);
echo "Table short_urls created successfully.\n";
