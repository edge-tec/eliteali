<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/tracker.php';
require_once __DIR__ . '/../core/fraud.php';

// Smartlink routing: /s/{slug}
$slug = $_GET['smartlink'] ?? null;
if ($slug) {
    $params = [
        'sub1' => $_GET['sub1'] ?? $_GET['s1'] ?? null,
        'sub2' => $_GET['sub2'] ?? $_GET['s2'] ?? null,
        'sub3' => $_GET['sub3'] ?? $_GET['s3'] ?? null,
        'sub4' => $_GET['sub4'] ?? $_GET['s4'] ?? null,
        'sub5' => $_GET['sub5'] ?? $_GET['s5'] ?? null,
        'aff_click_id' => $_GET['click_id'] ?? $_GET['aff_click_id'] ?? $_GET['cid'] ?? null,
    ];

    $url = normalizeRedirectUrl(Tracker::routeSmartlink($slug, $params));
    if ($url !== '') {
        header('Location: ' . $url, true, 302);
        exit;
    }

    // Fallback
    $fallback = normalizeRedirectUrl(setting('smartlink_fallback', ''));
    if ($fallback !== '') { header('Location: ' . $fallback, true, 302); exit; }
    http_response_code(404);
    die('No offers available.');
}

// Direct campaign link: /go/{campaign_id}
$campaignId = (int)($_GET['slug'] ?? 0);
if (!$campaignId) {
    http_response_code(404);
    die('Invalid tracking link.');
}

// Lazy-run Enterprise Phase 2 migration
require_once __DIR__ . '/../core/migrations/v20261119_02_enterprise_phase2.php';
try { run_migration_v20261119_02(); } catch (Exception $e) {}

// Get campaign (including advanced targeting & dayparting columns via o.*)
$s = db()->prepare("SELECT o.*, c.*, o.tracking_url, o.status as offer_status FROM campaigns c JOIN offers o ON c.offer_id=o.id WHERE c.id=? AND c.status='active' AND o.status='active'");
$s->execute([$campaignId]);
$campaign = $s->fetch();

if (!$campaign) {
    http_response_code(404);
    die('Offer not available.');
}

// Check if IP is banned
$ip = getClientIP();
$banCheck = db()->prepare("SELECT id FROM ip_bans WHERE ip=? AND (expires_at IS NULL OR expires_at > NOW())");
$banCheck->execute([$ip]);
if ($banCheck->fetch()) {
    // Silent redirect to fallback or just stop
    http_response_code(403);
    die('');
}

// Params
$params = [
    'campaign_id' => $campaignId,
    'offer_id' => $campaign['offer_id'],
    'affiliate_id' => $campaign['affiliate_id'],
    // sub1 = source / first traffic identifier; sub2-5 = sub_id_1 through sub_id_4
    'sub1' => $_GET['sub1'] ?? $_GET['source'] ?? $_GET['s1'] ?? $_GET['aff_sub'] ?? null,
    'sub2' => $_GET['sub2'] ?? $_GET['sub_id_1'] ?? $_GET['s2'] ?? null,
    'sub3' => $_GET['sub3'] ?? $_GET['sub_id_2'] ?? $_GET['s3'] ?? null,
    'sub4' => $_GET['sub4'] ?? $_GET['sub_id_3'] ?? $_GET['s4'] ?? null,
    'sub5' => $_GET['sub5'] ?? $_GET['sub_id_4'] ?? $_GET['s5'] ?? null,
    // Affiliate-side tracker click_id passed in. Stored on the click row so we can
    // echo it back to the affiliate's postback when a conversion fires.
    'aff_click_id' => $_GET['click_id'] ?? $_GET['aff_click_id'] ?? $_GET['cid'] ?? null,
    'traffic_source' => $_GET['traffic_source'] ?? $_GET['utm_source'] ?? $_GET['source'] ?? null,
    'utm_source' => $_GET['utm_source'] ?? null,
    'utm_medium' => $_GET['utm_medium'] ?? null,
    'ref' => $_GET['ref'] ?? $_GET['referrer'] ?? null,
    'fbclid' => $_GET['fbclid'] ?? null,
    'gclid' => $_GET['gclid'] ?? null,
    'ttclid' => $_GET['ttclid'] ?? null,
    'twclid' => $_GET['twclid'] ?? null,
];

// Geo targeting, Device targeting, and Cap checks with Smart Failover
$geo = getGeoData($ip);
$ua  = $_SERVER['HTTP_USER_AGENT'] ?? '';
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

// Advanced Targeting (OS, Browser, Language, ISP, Schedule/Dayparting)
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
    if (!$tEval['eligible']) {
        $advTargetBlocked = true;
    }
} catch (Throwable $e) {}

// Sub-ID Blacklist check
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
        FraudDetector::logBlocked([
            'ip' => $ip, 'country' => $geo['country'] ?? null, 'reason' => 'subid_blacklist',
            'details' => $blHit['reason'], 'user_agent' => $ua, 'campaign_id' => $campaignId,
            'affiliate_id' => $campaign['affiliate_id'] ?? null, 'aff_click_id' => $params['aff_click_id'] ?? null,
        ]);
        http_response_code(403);
        die('Traffic source blocked.');
    }
} catch (Throwable $e) {}

if ($geoBlocked || $devBlocked || $capBlocked || $advTargetBlocked) {
    $failover = Tracker::resolveFailover($campaign, $geo, $uaData);
    if ($failover && $failover['type'] === 'offer') {
        $backupOffer = $failover['offer'];
        $campaign['offer_id']     = $backupOffer['id'];
        $campaign['tracking_url'] = $backupOffer['tracking_url'];
        $params['offer_id']       = $backupOffer['id'];
        // Find or create affiliate's campaign for the failover offer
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
        if ($failoverUrl !== '') {
            header('Location: ' . $failoverUrl, true, 302);
            exit;
        }
        http_response_code(403);
        die('Offer not available.');
    } else {
        if ($geoBlocked) {
            http_response_code(403);
            die('Not available in your region.');
        }
        if ($devBlocked) {
            http_response_code(403);
            die('Not available on your device.');
        }
        http_response_code(403);
        die('Offer cap reached.');
    }
}

// ── Enterprise Advanced Fraud Engine Evaluation (BEFORE click & redirect) ──
require_once __DIR__ . '/../core/fraud_engine/FraudEngine.php';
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
]);

// Also respect legacy block_proxy_vpn admin toggle alongside FraudPolicyEngine's should_block
$_blockProxyVpn = false;
try {
    $bpvStmt = db()->prepare("SELECT setting_value FROM settings WHERE setting_key='block_proxy_vpn'");
    $bpvStmt->execute();
    $_blockProxyVpn = ((string)($bpvStmt->fetchColumn() ?: '0')) === '1';
} catch (Exception $_e) { $_blockProxyVpn = false; }

$legacyProxyBlock = (
    setting('fraud_enabled', '1') === '1' &&
    $_blockProxyVpn &&
    !empty($preFraudResult['reasons']) &&
    FraudDetector::isProxyOrBotReason($preFraudResult['reasons']) &&
    !($preFraudResult['whitelisted'] ?? false) &&
    !($preFraudResult['disabled'] ?? false)
);

if (
    !($preFraudResult['whitelisted'] ?? false) &&
    !($preFraudResult['disabled'] ?? false) &&
    (!empty($preFraudResult['should_block']) || $legacyProxyBlock)
) {
    // Always record blocked click for investigation & reporting (never silently discard)
    $blockReasons = $preFraudResult['reasons'] ?? [];
    $detailStr = trim(implode(',', array_slice($blockReasons, 0, 6)));
    if (!empty($preFraudResult['decision_reason'])) {
        $detailStr = ($detailStr !== '' ? $detailStr . ' | ' : '') . $preFraudResult['decision_reason'];
    }
    FraudDetector::logBlocked([
        'ip'           => $ip,
        'country'      => $geo['country'] ?? ($preFraudResult['ip_intel']['country'] ?? null),
        'reason'       => $blockReasons[0] ?? 'critical_fraud',
        'details'      => substr($detailStr, 0, 250),
        'user_agent'   => $ua,
        'campaign_id'  => $campaignId,
        'affiliate_id' => $campaign['affiliate_id'] ?? null,
        'aff_click_id' => $params['aff_click_id'] ?? null,
    ]);
    $blockRedirect = normalizeRedirectUrl(setting('block_redirect_url', ''));
    if ($blockRedirect !== '') { header('Location: ' . $blockRedirect, true, 302); exit; }
    http_response_code(403);
    die('Access denied.');
}

// Process click (fraud result is passed in so tracker doesn't re-run detection)
$params['_pre_fraud'] = $preFraudResult;
$result = Tracker::processClick($params);
if (!empty($preFraudResult['event_id']) && !empty($result['click_id'])) {
    $fraudEngine->attachClickId((int)$preFraudResult['event_id'], (string)$result['click_id']);
}

// If fraud, still redirect but don't count properly
// Build destination URL — affiliate may select a specific landing page via ?lp=X
$url = $campaign['tracking_url'];
$lpId = (int)($_GET['lp'] ?? 0);
if ($lpId) {
    try {
        $lpStmt = db()->prepare("SELECT url FROM offer_landing_pages WHERE id=? AND offer_id=?");
        $lpStmt->execute([$lpId, $campaign['offer_id']]);
        $lpRow = $lpStmt->fetch();
        if ($lpRow && !empty($lpRow['url'])) $url = $lpRow['url'];
    } catch (Exception $e) {}
} else {
    // Phase 5: Weighted A/B Split-Testing Landing Page selection (falls back to default LP if single/legacy)
    try {
        require_once __DIR__ . '/../core/services/PayoutTierService.php';
        $weightedLp = (new PayoutTierService())->selectWeightedLandingPage((int)$campaign['offer_id']);
        if ($weightedLp && !empty($weightedLp['url'])) {
            $url = $weightedLp['url'];
            if (!empty($weightedLp['id']) && !empty($result['click_id'])) {
                try { db()->prepare("UPDATE clicks SET landing_page_id=? WHERE click_id=?")->execute([(int)$weightedLp['id'], $result['click_id']]); } catch (Exception $e2) {}
            }
        }
    } catch (Throwable $e) {
        try {
            $lpStmt = db()->prepare("SELECT url FROM offer_landing_pages WHERE offer_id=? AND is_default=1 LIMIT 1");
            $lpStmt->execute([$campaign['offer_id']]);
            $lpRow = $lpStmt->fetch();
            if ($lpRow && !empty($lpRow['url'])) $url = $lpRow['url'];
        } catch (Exception $e2) {}
    }
}
$geo = $geo ?? getGeoData($ip);
$uaData = $uaData ?? parseUserAgent($ua);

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

// Pass-through any unrecognised query params as macros, but block reserved names
// so a malicious visitor can't override system-generated {click_id}, {aff_id}, etc.
$reservedMacros = ['slug','sub1','sub2','sub3','sub4','sub5','lp','smartlink',
    'source','traffic_source','referer','sub_id_1','sub_id_2','sub_id_3','sub_id_4','sub_id_5',
    'click_id','aff_id','affiliate_id','offer_id','campaign_id','country','geo','device','ip'];
foreach ($_GET as $k => $v) {
    if (!in_array($k, $reservedMacros)) {
        $url = str_replace("{{$k}}", urlencode($v), $url);
    }
}

$url = strtr($url, $replacements);
$url = normalizeRedirectUrl($url);
if ($url === '') {
    http_response_code(404);
    die('Offer destination URL is not configured.');
}

// Pass through any extra params from query string
$extraParams = array_diff_key($_GET, array_flip(['slug', 'smartlink', 'sub1', 'sub2', 'sub3', 'sub4', 'sub5']));
if (!empty($extraParams) && strpos($url, '?') !== false) {
    // Only add if not already in URL
}

// Set cookie for attribution
setcookie('_ac2_' . $campaignId, $result['click_id'], time() + (86400 * 30), '/');

header('Location: ' . $url, true, 302);
exit;
