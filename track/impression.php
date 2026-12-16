<?php
/**
 * View-Through Impression Tracking Pixel Endpoint.
 * Usage: <img src="https://yourdomain.com/track/impression.php?offer_id=1&aff_id=2&creative_id=5" width="1" height="1" alt="" />
 * Records impression in `impressions` table and returns a 1x1 transparent GIF with zero-cache headers.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/migrations/v20261121_01_phase5_ad_pixels_impressions_ab_tiers.php';

try { run_migration_v20261121_01(); } catch (Exception $e) {}

$offerId    = (int)($_GET['offer_id'] ?? $_GET['o'] ?? 0);
$campaignId = (int)($_GET['campaign_id'] ?? $_GET['c'] ?? 0) ?: null;
$affId      = (int)($_GET['aff_id'] ?? $_GET['affiliate_id'] ?? $_GET['a'] ?? 0) ?: null;
$creativeId = (int)($_GET['creative_id'] ?? $_GET['cr'] ?? 0) ?: null;

if ($offerId > 0) {
    try {
        $ip = function_exists('getClientIP') ? getClientIP() : ($_SERVER['REMOTE_ADDR'] ?? '');
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512);
        $parsed = function_exists('parseUserAgent') ? parseUserAgent($ua) : ['device' => 'desktop'];
        $geo = function_exists('getGeoData') ? getGeoData($ip) : [];
        $country = (string)($geo['country'] ?? '');
        $impId = 'imp_' . bin2hex(random_bytes(8));

        db()->prepare(
            "INSERT INTO impressions (impression_id, offer_id, campaign_id, affiliate_id, creative_id, ip, country, device, user_agent)
             VALUES (?,?,?,?,?,?,?,?,?)"
        )->execute([$impId, $offerId, $campaignId, $affId, $creativeId, $ip, substr($country, 0, 8), $parsed['device'] ?? 'desktop', $ua]);
    } catch (Throwable $e) {}
}

header('Content-Type: image/gif');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
// 1x1 transparent GIF (43 bytes)
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
exit;
