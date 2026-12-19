<?php
// ─────────────────────────────────────────────────────────────────────────────
// Direct / No-Redirect Tracking API Endpoint  —  /track/direct.php
// ─────────────────────────────────────────────────────────────────────────────
// Enables compliant tracking for Google Ads, Facebook Ads, and TikTok Ads
// without triggering 302 redirect penalties.
// ─────────────────────────────────────────────────────────────────────────────

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/tracker.php';
require_once __DIR__ . '/../core/fraud.php';

// Support inputs from query string or JSON POST body
$input = $_REQUEST;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawJson = file_get_contents('php://input');
    if ($rawJson) {
        $json = json_decode($rawJson, true);
        if (is_array($json)) {
            $input = array_merge($input, $json);
        }
    }
}

// 1. Smartlink routing check
$slug = $input['smartlink'] ?? $input['s'] ?? null;
if ($slug) {
    $params = [
        'sub1' => $input['sub1'] ?? $input['s1'] ?? null,
        'sub2' => $input['sub2'] ?? $input['s2'] ?? null,
        'sub3' => $input['sub3'] ?? $input['s3'] ?? null,
        'sub4' => $input['sub4'] ?? $input['s4'] ?? null,
        'sub5' => $input['sub5'] ?? $input['s5'] ?? null,
        'aff_click_id' => $input['click_id'] ?? $input['aff_click_id'] ?? $input['cid'] ?? null,
        'traffic_source' => $input['traffic_source'] ?? $input['utm_source'] ?? $input['source'] ?? null,
        'utm_source' => $input['utm_source'] ?? null,
        'utm_medium' => $input['utm_medium'] ?? null,
        'fbclid' => $input['fbclid'] ?? null,
        'gclid' => $input['gclid'] ?? null,
        'ttclid' => $input['ttclid'] ?? null,
        'twclid' => $input['twclid'] ?? null,
    ];

    $destUrl = normalizeRedirectUrl(Tracker::routeSmartlink($slug, $params));
    if ($destUrl !== '') {
        echo json_encode([
            'status' => 'success',
            'type' => 'smartlink',
            'offer_url' => $destUrl,
        ]);
        exit;
    }

    $fallback = normalizeRedirectUrl(setting('smartlink_fallback', ''));
    echo json_encode([
        'status' => 'fallback',
        'offer_url' => $fallback ?: null,
        'message' => 'No matching smartlink offer'
    ]);
    exit;
}

// 2. Direct Campaign Tracking
$campaignId = (int)($input['campaign_id'] ?? $input['camp'] ?? $input['c'] ?? $input['slug'] ?? 0);
if (!$campaignId) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Missing campaign_id or slug']);
    exit;
}

require_once __DIR__ . '/../core/migrations/v20261119_02_enterprise_phase2.php';
try { run_migration_v20261119_02(); } catch (Exception $e) {}

$s = db()->prepare("SELECT o.*, c.*, o.tracking_url, o.status as offer_status, o.direct_tracking_enabled 
                    FROM campaigns c 
                    JOIN offers o ON c.offer_id=o.id 
                    WHERE c.id=? AND c.status='active' AND o.status='active'");
$s->execute([$campaignId]);
$campaign = $s->fetch();

if (!$campaign) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Campaign or offer not available']);
    exit;
}

if (isset($campaign['direct_tracking_enabled']) && !(int)$campaign['direct_tracking_enabled']) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Direct tracking is disabled for this offer']);
    exit;
}

$ip = getClientIP();
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

// Check IP ban
$banCheck = db()->prepare("SELECT id FROM ip_bans WHERE ip=? AND (expires_at IS NULL OR expires_at > NOW())");
$banCheck->execute([$ip]);
if ($banCheck->fetch()) {
    http_response_code(403);
    echo json_encode(['status' => 'blocked', 'reason' => 'ip_banned']);
    exit;
}

// Params
$params = [
    'campaign_id'    => $campaignId,
    'offer_id'       => $campaign['offer_id'],
    'affiliate_id'   => $campaign['affiliate_id'],
    'sub1'           => $input['sub1'] ?? $input['source'] ?? $input['s1'] ?? $input['aff_sub'] ?? null,
    'sub2'           => $input['sub2'] ?? $input['sub_id_1'] ?? $input['s2'] ?? null,
    'sub3'           => $input['sub3'] ?? $input['sub_id_2'] ?? $input['s3'] ?? null,
    'sub4'           => $input['sub4'] ?? $input['sub_id_3'] ?? $input['s4'] ?? null,
    'sub5'           => $input['sub5'] ?? $input['sub_id_4'] ?? $input['s5'] ?? null,
    'aff_click_id'   => $input['click_id'] ?? $input['aff_click_id'] ?? $input['cid'] ?? null,
    'traffic_source' => $input['traffic_source'] ?? $input['utm_source'] ?? $input['source'] ?? null,
    'utm_source'     => $input['utm_source'] ?? null,
    'utm_medium'     => $input['utm_medium'] ?? null,
    'ref'            => $input['ref'] ?? $input['referrer'] ?? null,
    'fbclid'         => $input['fbclid'] ?? null,
    'gclid'          => $input['gclid'] ?? null,
    'ttclid'         => $input['ttclid'] ?? null,
    'twclid'         => $input['twclid'] ?? null,
];

// Geo, Device, and Cap checks with Smart Failover
$geo = getGeoData($ip);
$uaData = parseUserAgent($ua);

$geoBlocked = false;
if (!empty($campaign['geo_targets'])) {
    $allowed = array_map('trim', explode(',', strtoupper($campaign['geo_targets'])));
    if (!empty($allowed) && !in_array(strtoupper($geo['country'] ?? ''), $allowed, true) && !in_array('ALL', $allowed, true)) {
        $geoBlocked = true;
    }
}

$devBlocked = false;
if (!empty($campaign['device_targets'])) {
    $allowedDevices = array_map('trim', explode(',', strtolower($campaign['device_targets'])));
    if (!empty($allowedDevices) && !in_array(strtolower($uaData['device'] ?? ''), $allowedDevices, true)) {
        $devBlocked = true;
    }
}

$capBlocked = Tracker::isOfferCapReached((int)$campaign['offer_id'], $campaignId);

$advTargetBlocked = false;
try {
    require_once __DIR__ . '/../core/services/TargetingService.php';
    $tEval = TargetingService::evaluate($campaign, [
        'country'         => $geo['country'] ?? '',
        'device'          => $uaData['device'] ?? '',
        'os'              => $uaData['os'] ?? '',
        'browser'         => $uaData['browser'] ?? '',
        'isp'             => $geo['isp'] ?? '',
        'accept_language' => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '',
    ]);
    if (!$tEval['eligible']) $advTargetBlocked = true;
} catch (Throwable $e) {}

try {
    require_once __DIR__ . '/../core/migrations/v20261120_02_enterprise_ctit_subid_fraud.php';
    require_once __DIR__ . '/../core/services/CtitFraudService.php';
    run_migration_v20261120_02();
    $blHit = (new CtitFraudService())->checkSubIdBlacklist($params, [
        'affiliate_id'  => $campaign['affiliate_id'] ?? null,
        'advertiser_id' => $campaign['advertiser_id'] ?? null,
        'offer_id'      => $campaign['offer_id'] ?? null,
    ]);
    if ($blHit['matched'] && $blHit['action'] === 'block_click') {
        http_response_code(403);
        echo json_encode(['status' => 'blocked', 'reason' => 'subid_blacklist']);
        exit;
    }
} catch (Throwable $e) {}

if ($geoBlocked || $devBlocked || $capBlocked || $advTargetBlocked) {
    $failover = Tracker::resolveFailover($campaign, $geo, $uaData);
    if ($failover && $failover['type'] === 'offer') {
        $backupOffer = $failover['offer'];
        $campaign['offer_id']     = $backupOffer['id'];
        $campaign['tracking_url'] = $backupOffer['tracking_url'];
        $params['offer_id']       = $backupOffer['id'];
        try {
            $fc = db()->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=? AND status='active' LIMIT 1");
            $fc->execute([$backupOffer['id'], $campaign['affiliate_id']]);
            $fCampId = $fc->fetchColumn();
            if (!$fCampId) {
                db()->prepare("INSERT INTO campaigns (offer_id, affiliate_id, status) VALUES (?,?,'active')")
                   ->execute([$backupOffer['id'], $campaign['affiliate_id']]);
                $fCampId = db()->lastInsertId();
            }
            $campaignId            = (int)$fCampId;
            $params['campaign_id'] = $campaignId;
        } catch (Exception $e) {}
    } elseif ($failover && $failover['type'] === 'url') {
        $failoverUrl = normalizeRedirectUrl($failover['url'] ?? '');
        echo json_encode([
            'status'       => 'failover_url',
            'offer_url'    => $failoverUrl ?: null,
            'fallback_url' => $failoverUrl ?: null,
            'country'      => $geo['country'] ?? '',
            'device'       => $uaData['device'] ?? '',
        ], JSON_UNESCAPED_SLASHES);
        exit;
    } else {
        echo json_encode([
            'status'  => $geoBlocked ? 'geo_blocked' : ($devBlocked ? 'device_blocked' : 'cap_blocked'),
            'country' => $geo['country'] ?? '',
            'device'  => $uaData['device'] ?? '',
        ]);
        exit;
    }
}

// Enterprise Advanced Fraud Engine check (supports optional client-side JS telemetry)
require_once __DIR__ . '/../core/fraud_engine/FraudEngine.php';
$jsSignals = [];
if (!empty($input['webdriver'])) $jsSignals['webdriver'] = 1;
if (!empty($input['screen']))    $jsSignals['screen']    = (string)$input['screen'];
if (!empty($input['tz']))        $jsSignals['tz']        = (string)$input['tz'];
if (isset($input['js_exec_ms'])) $jsSignals['js_exec_ms']= (float)$input['js_exec_ms'];
if (isset($input['plugins']))    $jsSignals['plugins']   = (int)$input['plugins'];

$fraudEngine = new FraudEngine();
$preFraudResult = $fraudEngine->evaluateClick([
    'ip'           => $ip,
    'user_agent'   => $ua,
    'headers'      => $_SERVER,
    'geo'          => $geo,
    'ua_data'      => $uaData,
    'affiliate_id' => $campaign['affiliate_id'] ?? null,
    'offer_id'     => $campaign['offer_id'] ?? null,
    'campaign_id'  => $campaignId,
    'js_signals'   => $jsSignals,
]);

if (!empty($preFraudResult['should_block']) && !($preFraudResult['whitelisted'] ?? false)) {
    FraudDetector::logBlocked([
        'ip'           => $ip,
        'country'      => $geo['country'] ?? null,
        'reason'       => $preFraudResult['reasons'][0] ?? 'critical_fraud',
        'details'      => substr(implode(',', array_slice($preFraudResult['reasons'] ?? [], 0, 6)), 0, 250),
        'user_agent'   => $ua,
        'campaign_id'  => $campaignId,
        'affiliate_id' => $campaign['affiliate_id'] ?? null,
        'aff_click_id' => $params['aff_click_id'] ?? null,
    ]);
    echo json_encode([
        'status'     => 'blocked',
        'reason'     => 'fraud_blocked',
        'risk_score' => $preFraudResult['risk_score'] ?? 0,
    ]);
    exit;
}

$params['_pre_fraud'] = $preFraudResult;

// Process click
$result = Tracker::processClick($params);
if (!empty($preFraudResult['event_id']) && !empty($result['click_id'])) {
    $fraudEngine->attachClickId((int)$preFraudResult['event_id'], (string)$result['click_id']);
}
if (!empty($result['blocked'])) {
    echo json_encode([
        'status' => 'blocked',
        'reason' => $result['reason'] ?? 'cap_reached'
    ]);
    exit;
}

// Build destination URL
$url = $campaign['tracking_url'];
$lpId = (int)($input['lp'] ?? 0);
if ($lpId) {
    try {
        $lpStmt = db()->prepare("SELECT url FROM offer_landing_pages WHERE id=? AND offer_id=?");
        $lpStmt->execute([$lpId, $campaign['offer_id']]);
        $lpRow = $lpStmt->fetch();
        if ($lpRow && !empty($lpRow['url'])) $url = $lpRow['url'];
    } catch (Exception $e) {}
}

$trafficSourceVal = $result['traffic_source'] ?? 'Direct';
$replacements = [
    '{click_id}'       => $result['click_id'],
    '{aff_id}'         => $campaign['affiliate_id'],
    '{affiliate_id}'   => $campaign['affiliate_id'],
    '{offer_id}'       => $campaign['offer_id'],
    '{campaign_id}'    => $campaignId,
    '{traffic_source}' => urlencode($trafficSourceVal),
    '{source}'         => urlencode($trafficSourceVal),
    '{referer}'        => urlencode($_SERVER['HTTP_REFERER'] ?? ''),
    '{sub1}'           => $params['sub1'] ?? '',
    '{sub2}'           => $params['sub2'] ?? '',
    '{sub3}'           => $params['sub3'] ?? '',
    '{sub4}'           => $params['sub4'] ?? '',
    '{sub5}'           => $params['sub5'] ?? '',
    '{country}'        => $geo['country'] ?? '',
    '{geo}'            => $geo['country'] ?? '',
    '{device}'         => $uaData['device'] ?? '',
    '{ip}'             => $ip,
];

// Expand query macros
$url = normalizeRedirectUrl(strtr($url, $replacements));

// Set attribution cookie
setcookie('_ac2_' . $campaignId, $result['click_id'], time() + (86400 * 30), '/');

// Return structured JSON
echo json_encode([
    'status'         => 'success',
    'click_id'       => $result['click_id'],
    'offer_url'      => $url,
    'traffic_source' => $trafficSourceVal,
    'country'        => $geo['country'] ?? '',
    'device'         => $uaData['device'] ?? '',
    'is_fraud'       => $result['is_fraud'] ?? false,
], JSON_UNESCAPED_SLASHES);
