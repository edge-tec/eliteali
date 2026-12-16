<?php
// ─────────────────────────────────────────────────────────────────────────────
// Global Postback Endpoint  —  /postback/?click_id={click_id}&payout={payout}
// ─────────────────────────────────────────────────────────────────────────────
// Minimal, reliable advertiser → tracker contract:
//   • Accepts ONLY click_id and payout
//   • Validates click_id against the clicks table
//   • Prevents duplicates (one conversion per click)
//   • Inserts the conversion immediately (no fraud/cap suppression on inbound)
//   • Fires the admin-configured global postback to the affiliate tracker
//   • Every step is written to postback_logs for audit
// ─────────────────────────────────────────────────────────────────────────────

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/tracker.php';
require_once __DIR__ . '/../core/migrations/v20261119_01_enterprise_phase1.php';

// Lazy-run Enterprise Phase 1 schema migration
try { run_migration_v20261119_01(); } catch (Exception $e) {}

// Always respond as plain text — postback endpoints are machine-to-machine.
header('Content-Type: text/plain; charset=utf-8');

/**
 * Append a row to postback_logs. postback_id is always NULL for rows written
 * by this endpoint — that distinguishes inbound advertiser postbacks and
 * outbound global-postback fires from per-affiliate postback rows.
 */
function pb_log(?int $convId, string $url, int $code, string $body, string $status): void {
    try {
        db()->prepare(
            "INSERT INTO postback_logs (postback_id, conversion_id, url, response_code, response_body, status)
             VALUES (NULL, ?, ?, ?, ?, ?)"
        )->execute([$convId, $url, $code, substr($body, 0, 500), $status]);
    } catch (Throwable $e) {
        error_log('[postback] log insert failed: ' . $e->getMessage());
    }
}

// ─── Self-loop guard ─────────────────────────────────────────────────────────
// If the request was fired by our own outbound global postback, reject it
// immediately to avoid an infinite conversion loop.
if (($_SERVER['HTTP_X_POSTBACK_SOURCE'] ?? '') === 'EdgeCash') {
    http_response_code(400);
    echo 'ERR:SELF_LOOP_DETECTED';
    exit;
}

// ─── Read inputs ─────────────────────────────────────────────────────────────
// Supports click_id, promo_code (cookieless attribution), payout, security token, and multi-goal/event identifiers
$clickId   = trim((string)($_REQUEST['click_id'] ?? ''));
$promoCode = trim((string)($_REQUEST['promo_code'] ?? $_REQUEST['coupon'] ?? ''));
$txIdInput = trim((string)($_REQUEST['transaction_id'] ?? $_REQUEST['txid'] ?? ''));
$payout    = (float)($_REQUEST['payout'] ?? $_REQUEST['revenue'] ?? $_REQUEST['amount'] ?? $_REQUEST['sale_amount'] ?? $_REQUEST['sum'] ?? 0);
$token     = trim((string)($_REQUEST['token'] ?? $_REQUEST['postback_token'] ?? $_REQUEST['sec'] ?? ''));
$goalInput = trim((string)($_REQUEST['goal'] ?? $_REQUEST['goal_id'] ?? $_REQUEST['event'] ?? ''));
$reqUri    = (string)($_SERVER['REQUEST_URI']  ?? '');
$srcIp     = (string)($_SERVER['REMOTE_ADDR']  ?? 'unknown');
$method    = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

// ─── Cookieless Promo Code Attribution (/postback/?promo_code=MIZAN20) ───────
if ($clickId === '' && $promoCode !== '') {
    require_once __DIR__ . '/../core/migrations/v20261120_03_enterprise_promo_codes.php';
    require_once __DIR__ . '/../core/services/PromoCodeService.php';
    try { run_migration_v20261120_03(); } catch (Exception $e) {}

    $promoSvc = new PromoCodeService();
    $vCheck = $promoSvc->validateCode($promoCode);
    if (!$vCheck['valid']) {
        pb_log(null, $reqUri, 400, "PROMO_INVALID ({$promoCode}): {$vCheck['error']} from {$srcIp}", 'failed');
        http_response_code(400);
        echo 'ERR:' . $vCheck['error'];
        exit;
    }
    // Enforce offer postback security (token/whitelist_ip) on promo postbacks as well
    $promoOffer = $vCheck['promo']['_offer'] ?? null;
    if ($promoOffer) {
        $secMode = (string)($promoOffer['postback_security'] ?? 'none');
        if ($secMode === 'token') {
            $expectedToken = (string)($promoOffer['postback_token'] ?? '');
            if ($expectedToken === '' || $token === '' || !hash_equals($expectedToken, $token)) {
                pb_log(null, $reqUri, 403, "INVALID_POSTBACK_TOKEN (promo {$promoCode}) from {$srcIp}", 'failed');
                http_response_code(403);
                echo 'ERR:INVALID_POSTBACK_TOKEN';
                exit;
            }
        } elseif ($secMode === 'whitelist_ip') {
            $allowedIps = array_filter(array_map('trim', preg_split('/[\s,]+/', (string)($promoOffer['postback_whitelist_ips'] ?? ''))));
            if (!empty($allowedIps) && !in_array($srcIp, $allowedIps, true)) {
                pb_log(null, $reqUri, 403, "IP_NOT_WHITELISTED (promo {$promoCode}) from {$srcIp}", 'failed');
                http_response_code(403);
                echo 'ERR:IP_NOT_WHITELISTED';
                exit;
            }
        }
    }

    $res = $promoSvc->recordPromoConversion($promoCode, $payout, $txIdInput, null);
    if (!empty($res['duplicate'])) {
        pb_log($res['conversion_id'], $reqUri, 200, "DUPLICATE_PROMO ({$promoCode}) conv={$res['conversion_id']}", 'success');
        echo 'OK:DUPLICATE:' . $res['conversion_id'];
        exit;
    }
    if (empty($res['ok'])) {
        pb_log(null, $reqUri, 400, "PROMO_FAILED ({$promoCode}): " . ($res['error'] ?? ''), 'failed');
        http_response_code(400);
        echo 'ERR:' . ($res['error'] ?? 'PROMO_FAILED');
        exit;
    }

    // Charge advertiser prepaid wallet if wallet billing is active
    if (!empty($res['advertiser_id']) && !empty($res['revenue']) && setting('advertiser_wallet_billing', '0') === '1') {
        try {
            require_once __DIR__ . '/../core/migrations/v20261120_06_enterprise_advertiser_wallet.php';
            require_once __DIR__ . '/../core/services/AdvertiserWalletService.php';
            run_migration_v20261120_06();
            (new AdvertiserWalletService())->chargeConversion((int)$res['advertiser_id'], (int)$res['conversion_id'], (float)$res['revenue']);
        } catch (Throwable $e) {}
    }

    pb_log((int)$res['conversion_id'], $reqUri, 200, "PROMO_OK code={$res['promo_code']} conv={$res['conversion_id']} payout={$res['payout']}", 'success');
    http_response_code(200);
    echo 'OK:' . $res['conversion_id'];
    exit;
}

if ($clickId === '') {
    pb_log(null, $reqUri, 400, "MISSING_CLICK_ID from {$srcIp} ({$method})", 'failed');
    http_response_code(400);
    echo 'ERR:MISSING_CLICK_ID';
    exit;
}

// ─── Validate click_id ───────────────────────────────────────────────────────
// First try our internal click_id, then fall back to the affiliate's own
// click ID (clicks.aff_click_id) — some advertisers echo back that value.
$s = db()->prepare("SELECT * FROM clicks WHERE click_id=? LIMIT 1");
$s->execute([$clickId]);
$click = $s->fetch();

if (!$click) {
    try {
        $s = db()->prepare("SELECT * FROM clicks WHERE aff_click_id=? ORDER BY id DESC LIMIT 1");
        $s->execute([$clickId]);
        $click = $s->fetch();
    } catch (PDOException $e) {
        // aff_click_id column missing on legacy installs — ignore and fall through
    }
}

if (!$click) {
    pb_log(null, $reqUri, 404, "CLICK_NOT_FOUND ({$clickId}) from {$srcIp}", 'failed');
    http_response_code(404);
    echo 'ERR:CLICK_NOT_FOUND';
    exit;
}

$internalClickId = (string)$click['click_id'];

// ─── Resolve offer & advertiser details ──────────────────────────────────────
$offerRow = null;
$advertiserId = null;
if (!empty($click['offer_id'])) {
    try {
        $advS = db()->prepare("SELECT * FROM offers WHERE id=? LIMIT 1");
        $advS->execute([$click['offer_id']]);
        $offerRow = $advS->fetch() ?: null;
        if ($offerRow) {
            $advertiserId = $offerRow['advertiser_id'] ?? null;
        }
    } catch (Exception $e) {}
}

// ─── Postback Security & Token Verification ──────────────────────────────────
if ($offerRow) {
    $secMode = (string)($offerRow['postback_security'] ?? 'none');
    if ($secMode === 'token') {
        $expectedToken = (string)($offerRow['postback_token'] ?? '');
        if ($expectedToken === '' || $token === '' || !hash_equals($expectedToken, $token)) {
            pb_log(null, $reqUri, 403, "INVALID_POSTBACK_TOKEN from {$srcIp} for offer {$click['offer_id']}", 'failed');
            http_response_code(403);
            echo 'ERR:INVALID_POSTBACK_TOKEN';
            exit;
        }
    } elseif ($secMode === 'whitelist_ip') {
        $allowedIpsRaw = (string)($offerRow['postback_whitelist_ips'] ?? '');
        $allowedIps = array_filter(array_map('trim', preg_split('/[\s,]+/', $allowedIpsRaw)));
        if (!empty($allowedIps) && !in_array($srcIp, $allowedIps, true)) {
            pb_log(null, $reqUri, 403, "IP_NOT_WHITELISTED ({$srcIp}) for offer {$click['offer_id']}", 'failed');
            http_response_code(403);
            echo 'ERR:IP_NOT_WHITELISTED';
            exit;
        }
    }
}

// ─── Multi-Goal Resolution ───────────────────────────────────────────────────
$goalId = null;
$goalName = null;
$goalRow = null;
if ($goalInput !== '' && !empty($click['offer_id'])) {
    try {
        $gStmt = db()->prepare("SELECT * FROM offer_goals WHERE offer_id=? AND (goal_id=? OR goal_name=?) AND status='active' LIMIT 1");
        $gStmt->execute([$click['offer_id'], $goalInput, $goalInput]);
        $goalRow = $gStmt->fetch();
    } catch (Exception $e) {}

    if ($goalRow) {
        $goalId   = (string)$goalRow['goal_id'];
        $goalName = (string)$goalRow['goal_name'];
    } else {
        $goalId   = substr($goalInput, 0, 50);
        $goalName = substr($goalInput, 0, 100);
    }
}

// ─── Duplicate guard ─────────────────────────────────────────────────────────
// One conversion per click per goal. Multi-event tracking allows separate goals
// (e.g. Lead, Registration, FTD) on the same click_id, while blocking duplicate fires of the same goal.
if ($goalId !== null && $goalId !== '') {
    $dup = db()->prepare("SELECT id FROM conversions WHERE click_id=? AND (goal_id=? OR (goal_id IS NULL AND ?='default')) LIMIT 1");
    $dup->execute([$internalClickId, $goalId, $goalId]);
} else {
    $dup = db()->prepare("SELECT id FROM conversions WHERE click_id=? AND (goal_id IS NULL OR goal_id='' OR goal_id='default') LIMIT 1");
    $dup->execute([$internalClickId]);
}
$existingId = (int)($dup->fetchColumn() ?: 0);

if ($existingId) {
    pb_log($existingId, $reqUri, 200,
        "DUPLICATE click_id={$internalClickId} goal=" . ($goalId ?: 'default') . " from {$srcIp} (conv {$existingId})",
        'success');
    echo 'OK:DUPLICATE:' . $existingId;
    exit;
}

// ─── Resolve affiliate payout from offer/campaign configuration ──────────────
// The $payout supplied in the postback URL is the advertiser-side REVENUE
// (what the advertiser pays us). The affiliate-side payout must be read from
// the offer/campaign settings, exactly as the tracker does it.
// Priority: Multi-Goal payout → RevShare offers (revenue × pct / 100) → affiliate override →
//           offer payout rules → campaign rules → campaign custom payout /
//           offer default → fallback to postback value.
$advertiserRevenue = $payout;   // the value from postback URL = advertiser revenue
$affiliatePayout   = null;

// -1. Multi-Goal specific payout/revenue override
if ($goalRow) {
    if (strcasecmp((string)($goalRow['payout_type'] ?? ''), 'RevShare') === 0) {
        $isRevShareOffer = true;
        $revsharePct     = validateRevSharePercentage($goalRow['payout'] ?? 0);
        $affiliatePayout = calculateRevSharePayout($advertiserRevenue, $revsharePct);
    } elseif ((float)($goalRow['payout'] ?? 0) > 0) {
        $affiliatePayout = (float)$goalRow['payout'];
    }
    if ((float)($goalRow['revenue'] ?? 0) > 0 && $advertiserRevenue <= 0) {
        $advertiserRevenue = (float)$goalRow['revenue'];
    }
}

// 0. RevShare offers: ignore all fixed-dollar payout sources and compute
//    affiliate payout as (revenue × revshare_percentage) / 100.
$isRevShareOffer = ($affiliatePayout !== null && isset($isRevShareOffer) && $isRevShareOffer) ? true : false;
$revsharePct     = $revsharePct ?? 0.0;
if ($affiliatePayout === null && !empty($click['offer_id'])) {
    try {
        $rsRow = $offerRow;
        if (!$rsRow) {
            $rsS = db()->prepare("SELECT payout_type, revshare_percentage, revenue FROM offers WHERE id=? LIMIT 1");
            $rsS->execute([$click['offer_id']]);
            $rsRow = $rsS->fetch();
        }
        if ($rsRow && strcasecmp((string)($rsRow['payout_type'] ?? ''), 'RevShare') === 0) {
            $isRevShareOffer = true;
            $revsharePct     = validateRevSharePercentage($rsRow['revshare_percentage'] ?? 0);
            if ($advertiserRevenue <= 0 && (float)($rsRow['revenue'] ?? 0) > 0) {
                $advertiserRevenue = (float)$rsRow['revenue'];
            }
            $affiliatePayout = calculateRevSharePayout($advertiserRevenue, $revsharePct);
        }
    } catch (PDOException $e) {
        // revshare_percentage column may not exist on legacy installs — fall through
        // to fixed-dollar resolution below. Lazy-add the column so subsequent
        // postbacks pick up RevShare correctly.
        try {
            db()->exec("ALTER TABLE `offers` ADD COLUMN `revshare_percentage` DECIMAL(5,2) NOT NULL DEFAULT 0.00");
        } catch (Exception $e2) {}
    }
}

// 1. Per-affiliate per-offer override (skipped for RevShare offers)
if ($affiliatePayout === null && !empty($click['affiliate_id']) && !empty($click['offer_id'])) {
    try {
        $ovrS = db()->prepare("SELECT custom_payout FROM affiliate_payout_overrides WHERE affiliate_id=? AND offer_id=? LIMIT 1");
        $ovrS->execute([$click['affiliate_id'], $click['offer_id']]);
        $ovrVal = $ovrS->fetchColumn();
        if ($ovrVal !== false) $affiliatePayout = (float)$ovrVal;
    } catch (Exception $e) {}
}

// 2. Offer-level payout rules (country/device/os)
if ($affiliatePayout === null && !empty($click['offer_id'])) {
    try {
        $orS = db()->prepare(
            "SELECT payout FROM offer_payout_rules
              WHERE offer_id=? AND status='active'
                AND (rule_type='country' AND rule_value=?
                  OR rule_type='device'  AND rule_value=?
                  OR rule_type='os'      AND rule_value=?)
              ORDER BY rule_type='country' DESC LIMIT 1"
        );
        $orS->execute([
            $click['offer_id'],
            $click['country'] ?? '',
            $click['device']  ?? '',
            $click['os']      ?? '',
        ]);
        $orVal = $orS->fetchColumn();
        if ($orVal !== false) $affiliatePayout = (float)$orVal;
    } catch (Exception $e) {}
}

// 3. Campaign-level payout rules
if ($affiliatePayout === null && !empty($click['campaign_id'])) {
    try {
        $crS = db()->prepare(
            "SELECT payout FROM payout_rules
              WHERE campaign_id=? AND status='active'
                AND ((rule_type='country' AND rule_value=?) OR (rule_type='device' AND rule_value=?))
              ORDER BY rule_type='country' DESC LIMIT 1"
        );
        $crS->execute([$click['campaign_id'], $click['country'] ?? '', $click['device'] ?? '']);
        $crVal = $crS->fetchColumn();
        if ($crVal !== false) $affiliatePayout = (float)$crVal;
    } catch (Exception $e) {}
}

// 4. Campaign custom payout or offer default payout
if ($affiliatePayout === null && !empty($click['campaign_id'])) {
    try {
        $cpS = db()->prepare("SELECT c.custom_payout, o.payout AS offer_payout FROM campaigns c LEFT JOIN offers o ON c.offer_id=o.id WHERE c.id=? LIMIT 1");
        $cpS->execute([$click['campaign_id']]);
        $cpRow = $cpS->fetch();
        if ($cpRow) {
            $val = $cpRow['custom_payout'] ?? $cpRow['offer_payout'] ?? null;
            if ($val !== null && (float)$val > 0) $affiliatePayout = (float)$val;
        }
    } catch (Exception $e) {}
}
if ($affiliatePayout === null && !empty($click['offer_id'])) {
    try {
        $ofS = db()->prepare("SELECT payout FROM offers WHERE id=? LIMIT 1");
        $ofS->execute([$click['offer_id']]);
        $ofVal = $ofS->fetchColumn();
        if ($ofVal !== false && (float)$ofVal > 0) $affiliatePayout = (float)$ofVal;
    } catch (Exception $e) {}
}

// 5. Fallback: use the postback-supplied value (old behaviour).
// For RevShare offers we trust the computed payout even when it is 0 —
// a 0% configuration is a valid choice and must not silently fall back
// to the full advertiser revenue.
if (!$isRevShareOffer && ($affiliatePayout === null || $affiliatePayout <= 0)) {
    $affiliatePayout = $advertiserRevenue;
}
if ($affiliatePayout === null) {
    $affiliatePayout = 0.0;
}

// Apply affiliate payout modifier if set
if (!empty($click['affiliate_id'])) {
    // Phase 5: Dynamic Volume-Based Payout Tier override (if affiliate hit volume threshold)
    if (!$isRevShareOffer && !empty($click['offer_id'])) {
        try {
            require_once __DIR__ . '/../core/services/PayoutTierService.php';
            $tierRes = (new PayoutTierService())->resolveTieredPayout((int)$click['offer_id'], (int)$click['affiliate_id']);
            if (!empty($tierRes['matched']) && $tierRes['payout'] > 0) {
                $affiliatePayout = (float)$tierRes['payout'];
            }
        } catch (Throwable $e) {}
    }
    // Phase 5: Multi-Currency FX conversion to USD if offer runs in a non-USD currency
    if ($offerRow && !empty($offerRow['currency']) && strtoupper((string)$offerRow['currency']) !== 'USD') {
        try {
            require_once __DIR__ . '/../core/services/CurrencyService.php';
            $currSvc = new CurrencyService();
            $affiliatePayout   = $currSvc->convertToUsd((float)$affiliatePayout, (string)$offerRow['currency']);
            $advertiserRevenue = $currSvc->convertToUsd((float)$advertiserRevenue, (string)$offerRow['currency']);
        } catch (Throwable $e) {}
    }
    try {
        $modS = db()->prepare("SELECT payout_modifier FROM users WHERE id=? LIMIT 1");
        $modS->execute([$click['affiliate_id']]);
        $modifier = (float)($modS->fetchColumn() ?: 0);
        if ($modifier != 0) {
            $affiliatePayout = $affiliatePayout * (1 + $modifier / 100);
        }
    } catch (Exception $e) {}
}

// ─── Carry forward the fraud signals captured at click time ─────────────────
// The IPQS / fraud detector wrote a 0-100 fraud_score (and a comma-separated
// fraud_reason string) onto the click row when traffic first arrived. We copy
// both onto the conversion so admins can see the score in the conversions list
// and run the same Score Only Mode / Auto-Block decision the regular flow uses.
$clickFraudScore   = (int)($click['fraud_score']  ?? 0);
$clickFraudReasons = (string)($click['fraud_reason'] ?? '');
$trafficSource     = (!empty($click['traffic_source']) && strtolower($click['traffic_source']) !== 'direct')
    ? $click['traffic_source']
    : Tracker::detectTrafficSource($click['referer'] ?? null, $click, $click['smartlink_id'] ?? null, $click['user_agent'] ?? null);

// If clicks table had 'Direct' or empty, but we detected a better source, update the click row
if ($trafficSource !== 'Direct' && (($click['traffic_source'] ?? '') === 'Direct' || empty($click['traffic_source']))) {
    try {
        db()->prepare("UPDATE clicks SET traffic_source=? WHERE click_id=?")->execute([$trafficSource, $internalClickId]);
    } catch (Exception $e) {}
}

// ─── Evaluate Auto-Hide rules (all 4 layers: rules table, global, offer, affiliate) ─
$isAutoHidden = false;
try {
    $ahRules = db()->query("SELECT rule_type, target_id, hide_percent FROM auto_hide_rules WHERE status='active'")->fetchAll();
    foreach ($ahRules as $r) {
        $match = ($r['rule_type'] === 'global')
              || ($r['rule_type'] === 'offer'     && (int)$r['target_id'] === (int)($click['offer_id'] ?? 0))
              || ($r['rule_type'] === 'affiliate' && (int)$r['target_id'] === (int)($click['affiliate_id'] ?? 0));
        if ($match && mt_rand(1, 100) <= (int)$r['hide_percent']) {
            $isAutoHidden = true;
            break;
        }
    }
} catch (Throwable $e) {}

if (!$isAutoHidden && setting('auto_hide_conversions', '0') === '1') {
    $isAutoHidden = true;
}

if (!$isAutoHidden && !empty($offerRow['auto_hide'])) {
    $ahPct = (int)($offerRow['auto_hide_percent'] ?? 100);
    if ($ahPct <= 0) $ahPct = 100;
    if (mt_rand(1, 100) <= $ahPct) {
        $isAutoHidden = true;
    }
}

if (!$isAutoHidden && !empty($click['affiliate_id'])) {
    try {
        $ahUserStmt = db()->prepare("SELECT auto_hide_conversions FROM users WHERE id=? LIMIT 1");
        $ahUserStmt->execute([(int)$click['affiliate_id']]);
        if ((int)$ahUserStmt->fetchColumn() === 1) {
            $isAutoHidden = true;
        }
    } catch (Throwable $e) {}
}

$initialStatus    = $isAutoHidden ? 'auto_hidden' : 'approved';
$autoBlocked      = $isAutoHidden;
$conversionStatus = $initialStatus;

// ─── Record conversion immediately ──────────────────────────────────────────
// Inserted as 'approved' (or 'auto_hidden' when matched by an active Auto-Hide
// rule) so the conversion lands in the books straight away. Fraud scoring still
// runs (just non-blocking when Score Only Mode is on).
try {
    $ins = db()->prepare(
        "INSERT INTO conversions
            (click_id, campaign_id, offer_id, affiliate_id, advertiser_id,
             payout, advertiser_payout, status,
             ip, country, device, traffic_source, goal_id, goal_name, sub1, sub2, sub3, sub4, sub5,
             fraud_score, fraud_reasons)
         VALUES (?,?,?,?,?, ?,?, ?, ?,?,?,?, ?,?,?,?,?,?,?, ?,?)"
    );
    $ins->execute([
        $internalClickId,
        $click['campaign_id']  ?? null,
        $click['offer_id']     ?? null,
        $click['affiliate_id'] ?? null,
        $advertiserId,
        $affiliatePayout,
        $advertiserRevenue,
        $initialStatus,
        $click['ip']      ?? null,
        $click['country'] ?? null,
        $click['device']  ?? null,
        $trafficSource,
        $goalId,
        $goalName,
        $click['sub1']    ?? null,
        $click['sub2']    ?? null,
        $click['sub3']    ?? null,
        $click['sub4']    ?? null,
        $click['sub5']    ?? null,
        $clickFraudScore,
        $clickFraudReasons !== '' ? $clickFraudReasons : null,
    ]);
    $convId = (int)db()->lastInsertId();
} catch (Throwable $e) {
    // Fall back to the leaner INSERT if fraud_score/fraud_reasons or goal columns are
    // missing (legacy installs that haven't run migration yet).
    error_log('[postback] INSERT with goal/fraud cols failed (' . $e->getMessage() . ') — retrying without');
    try {
        $ins = db()->prepare(
            "INSERT INTO conversions
                (click_id, campaign_id, offer_id, affiliate_id, advertiser_id,
                 payout, advertiser_payout, status,
                 ip, country, device, traffic_source, sub1, sub2, sub3, sub4, sub5)
             VALUES (?,?,?,?,?, ?,?, ?, ?,?,?,?, ?,?,?,?,?)"
        );
        $ins->execute([
            $internalClickId, $click['campaign_id'] ?? null, $click['offer_id'] ?? null,
            $click['affiliate_id'] ?? null, $advertiserId, $affiliatePayout, $advertiserRevenue,
            $initialStatus,
            $click['ip'] ?? null, $click['country'] ?? null, $click['device'] ?? null,
            $trafficSource,
            $click['sub1'] ?? null, $click['sub2'] ?? null, $click['sub3'] ?? null,
            $click['sub4'] ?? null, $click['sub5'] ?? null,
        ]);
        $convId = (int)db()->lastInsertId();
        // Best-effort lazy column add + score/goal backfill so future inserts succeed
        try {
            db()->exec("ALTER TABLE conversions ADD COLUMN fraud_score TINYINT UNSIGNED NOT NULL DEFAULT 0");
        } catch (Exception $e3) {}
        try {
            db()->exec("ALTER TABLE conversions ADD COLUMN fraud_reasons VARCHAR(512) DEFAULT NULL");
        } catch (Exception $e3) {}
        try {
            db()->exec("ALTER TABLE conversions ADD COLUMN goal_id VARCHAR(50) DEFAULT NULL");
        } catch (Exception $e3) {}
        try {
            db()->exec("ALTER TABLE conversions ADD COLUMN goal_name VARCHAR(100) DEFAULT NULL");
        } catch (Exception $e3) {}
        try {
            db()->prepare("UPDATE conversions SET fraud_score=?, fraud_reasons=?, goal_id=?, goal_name=? WHERE id=?")
                ->execute([$clickFraudScore, $clickFraudReasons !== '' ? $clickFraudReasons : null, $goalId, $goalName, $convId]);
        } catch (Exception $e3) {}
    } catch (Throwable $e2) {
        error_log('[postback] INSERT failed for click ' . $internalClickId . ': ' . $e2->getMessage());
        pb_log(null, $reqUri, 500, 'INSERT_FAILED: ' . $e2->getMessage(), 'failed');
        http_response_code(500);
        echo 'ERR:PROCESSING_FAILED';
        exit;
    }
}

// Mark the click as converted only when NOT auto-hidden (best-effort — column may be absent on legacy installs)
if (!$isAutoHidden) {
    try { db()->prepare("UPDATE clicks SET converted=1 WHERE click_id=?")->execute([$internalClickId]); } catch (Exception $e) {}
}

// Ensure clicks previously blocked by the Advanced Fraud Engine NEVER generate payable conversions
try {
    $feBlk = db()->prepare("SELECT risk_score, action_taken FROM fraud_events WHERE click_id=? ORDER BY id DESC LIMIT 1");
    $feBlk->execute([$internalClickId]);
    $feRow = $feBlk->fetch();
    if (!$isAutoHidden && $feRow && ($feRow['action_taken'] ?? '') === 'block' && setting('score_only_mode', '0') !== '1') {
        db()->prepare("UPDATE conversions SET status='rejected', fraud_score=GREATEST(fraud_score, ?), notes=CONCAT(COALESCE(notes,''), ' [Blocked click cannot generate payable conversion]') WHERE id=?")
            ->execute([(int)$feRow['risk_score'], $convId]);
        $autoBlocked = true;
        $conversionStatus = 'rejected';
    }
} catch (Throwable $e) {}

// ─── Fraud decision: CTIT + Sub-ID Blacklist + Promo Conflict + Score Only Mode ─
try {
    require_once __DIR__ . '/../core/migrations/v20261120_02_enterprise_ctit_subid_fraud.php';
    require_once __DIR__ . '/../core/services/CtitFraudService.php';
    run_migration_v20261120_02();
    $ctitSvc = new CtitFraudService();
    $ctitSafe = CtitFraudService::calculateCtitSafe($click['created_at'] ?? null);

    if ($ctitSafe['valid']) {
        $ctitSec = (int)$ctitSafe['ctit_seconds'];
        $ctitEval = $ctitSvc->evaluateCtit($ctitSec, [
            'offer_id'      => $click['offer_id'] ?? null,
            'affiliate_id'  => $click['affiliate_id'] ?? null,
            'advertiser_id' => $advertiserId,
        ]);
        $clickFraudScore = min(100, $clickFraudScore + (int)$ctitEval['score_delta']);
        if (!empty($ctitEval['reasons'])) {
            $clickFraudReasons = trim($clickFraudReasons . ', ' . implode(', ', $ctitEval['reasons']), ', ');
        }
        $reviewSt = $ctitEval['action'] === 'review' ? 'manual_review' : null;
        db()->prepare("UPDATE conversions SET ctit_seconds=?, ctit_status=?, review_status=?, fraud_score=?, fraud_reasons=? WHERE id=?")
            ->execute([$ctitSec, $ctitEval['ctit_status'], $reviewSt, $clickFraudScore, $clickFraudReasons ?: null, $convId]);

        if (!$isAutoHidden && $ctitEval['action'] === 'reject' && setting('score_only_mode', '0') !== '1') {
            db()->prepare("UPDATE conversions SET status='rejected', notes=CONCAT(COALESCE(notes,''), ' [CTIT rejected: ', ?, ']') WHERE id=?")
                ->execute([$ctitEval['ctit_status'], $convId]);
            $autoBlocked = true;
            $conversionStatus = 'rejected';
        }
    } else {
        // Missing/invalid/future timestamp: record as unknown without false-positive short-CTIT rejection
        $clickFraudReasons = trim($clickFraudReasons . ', ' . ($ctitSafe['anomaly'] ?? 'ctit_unknown'), ', ');
        db()->prepare("UPDATE conversions SET ctit_seconds=NULL, ctit_status='unknown', fraud_reasons=? WHERE id=?")
            ->execute([$clickFraudReasons ?: null, $convId]);
    }

    // Conversion-time Sub-ID Blacklist check (handles flag_conversion / reject_conversion)
    $subHit = $ctitSvc->checkSubIdBlacklist([
        'sub1' => $click['sub1'] ?? '',
        'sub2' => $click['sub2'] ?? '',
        'sub3' => $click['sub3'] ?? '',
        'sub4' => $click['sub4'] ?? '',
        'sub5' => $click['sub5'] ?? '',
        'campaign_id' => (string)($click['campaign_id'] ?? ''),
    ], [
        'affiliate_id'  => $click['affiliate_id'] ?? null,
        'advertiser_id' => $advertiserId,
        'offer_id'      => $click['offer_id'] ?? null,
    ]);
    if ($subHit['matched']) {
        $clickFraudScore = min(100, $clickFraudScore + 40);
        $clickFraudReasons = trim($clickFraudReasons . ', subid_blacklist:' . $subHit['param'] . '=' . $subHit['value'], ', ');
        db()->prepare("UPDATE conversions SET fraud_score=?, fraud_reasons=?, review_status='manual_review' WHERE id=?")
            ->execute([$clickFraudScore, $clickFraudReasons, $convId]);
        if (!$isAutoHidden && $subHit['action'] === 'reject_conversion' && setting('score_only_mode', '0') !== '1') {
            db()->prepare("UPDATE conversions SET status='rejected', notes=CONCAT(COALESCE(notes,''), ' [Sub-ID blacklisted]') WHERE id=?")
                ->execute([$convId]);
            $autoBlocked = true;
            $conversionStatus = 'rejected';
        }
    }
} catch (Throwable $e) {}

// Click + Promo Code conflict resolution log (when both click_id and promo_code arrive)
if ($promoCode !== '') {
    try {
        require_once __DIR__ . '/../core/migrations/v20261120_03_enterprise_promo_codes.php';
        require_once __DIR__ . '/../core/services/PromoCodeService.php';
        run_migration_v20261120_03();
        $pSvc = new PromoCodeService();
        $vPromo = $pSvc->validateCode($promoCode);
        if ($vPromo['valid']) {
            $decision = $pSvc->resolveConflict($click, $vPromo['promo']);
            $pSvc->logAttribution(
                (int)$vPromo['promo']['id'], $vPromo['promo']['code'], $convId, $internalClickId,
                $decision['affiliate_id'], $decision['offer_id'],
                $decision['winner'] === 'click_id' ? 'click' : 'promo_code',
                (bool)$decision['conflict_detected'], $decision['conflict_resolution'], $decision['notes']
            );
            db()->prepare("UPDATE conversions SET promo_code=?, attribution_source=? WHERE id=?")
                ->execute([$vPromo['promo']['code'], $decision['winner'] === 'click_id' ? 'click' : 'promo_code', $convId]);
            if (!$isAutoHidden && $decision['winner'] === 'rejected' && setting('score_only_mode', '0') !== '1') {
                db()->prepare("UPDATE conversions SET status='rejected', notes=CONCAT(COALESCE(notes,''), ' [Promo/Click conflict rejected]') WHERE id=?")
                    ->execute([$convId]);
                $autoBlocked = true;
                $conversionStatus = 'rejected';
            }
        }
    } catch (Throwable $e) {}
}

// Score Only Mode wins — record the score, never block. Otherwise, when
// auto-block is configured AND the click's fraud score crossed the threshold,
// flip this conversion to 'rejected' so it won't credit the affiliate or fire
// the global postback. Result is logged so the admin can audit decisions.
$scoreOnly       = setting('score_only_mode', '0') === '1';
$autoBlockFraud  = setting('auto_block_fraud_conv', '0') === '1';
$fraudThreshold  = (int)setting('fraud_conv_threshold', '70');
$autoBlocked     = $autoBlocked ?? false;
$conversionStatus = $conversionStatus ?? 'approved';

if (!$isAutoHidden && !$scoreOnly && $autoBlockFraud && $fraudThreshold > 0 && $clickFraudScore >= $fraudThreshold) {
    try {
        db()->prepare("UPDATE conversions
                          SET status='rejected',
                              notes = CONCAT(COALESCE(notes,''), ' [Auto-blocked: fraud score ', ?, ']')
                        WHERE id=?")
            ->execute([$clickFraudScore, $convId]);
        $autoBlocked      = true;
        $conversionStatus = 'rejected';
        pb_log($convId, $reqUri, 200,
            "AUTO_BLOCKED click_id={$internalClickId} score={$clickFraudScore} >= threshold={$fraudThreshold}",
            'success');
    } catch (Exception $e) {
        error_log('[postback] auto-block UPDATE failed: ' . $e->getMessage());
    }
}

// ─── Automated Affiliate & Manager Alerts (after final approval/block decision) ─
try {
    $affIdForAlert = (int)($click['affiliate_id'] ?? 0);
    if ($affIdForAlert > 0) {
        $offNameResolved = (string)($offerRow['name'] ?? ('Offer #' . ($click['offer_id'] ?? 0)));

        // Instant affiliate Telegram alert on approved conversion (never on rejected/auto-blocked)
        if (!$autoBlocked && $conversionStatus === 'approved' && function_exists('sendManagerTelegramAlert')) {
            $payFmt = function_exists('formatMoney') ? formatMoney((float)$affiliatePayout) : ('$' . number_format((float)$affiliatePayout, 2));
            sendManagerTelegramAlert($affIdForAlert, 'New Approved Conversion!', "Offer: {$offNameResolved}\nPayout: {$payFmt}" . (!empty($click['sub1']) ? "\nSub1: {$click['sub1']}" : ''));
        }

        $amStmt = db()->prepare("SELECT username, manager_id FROM users WHERE id=? LIMIT 1");
        $amStmt->execute([$affIdForAlert]);
        $amRow = $amStmt->fetch();
        $alertMgrId = (int)($amRow['manager_id'] ?? 0);
        if ($alertMgrId > 0) {
            $affNameAlert = (string)($amRow['username'] ?? ('#' . $affIdForAlert));

            // 1. High-fraud conversion alert
            if ($clickFraudScore >= 70) {
                $frTitle = 'High-Fraud Alert (Conv #' . $convId . ')';
                $frMsg   = "Affiliate @{$affNameAlert} triggered a high-fraud conversion on {$offNameResolved} (Score: {$clickFraudScore}/100" . ($clickFraudReasons ? ", Reasons: {$clickFraudReasons}" : '') . ").";
                notify($alertMgrId, $frTitle, $frMsg, 'danger');
                if (function_exists('sendManagerTelegramAlert')) {
                    sendManagerTelegramAlert($alertMgrId, $frTitle, $frMsg);
                }
            }

            // 2. Offer daily cap 80% / 100% alert (deduplicated once per threshold per day)
            $dailyCap = (int)($offerRow['daily_cap'] ?? 0);
            $offerIdAlert = (int)($click['offer_id'] ?? 0);
            if ($dailyCap > 0 && $offerIdAlert > 0 && !$autoBlocked && $conversionStatus !== 'rejected') {
                $capStmt = db()->prepare("SELECT COUNT(*) FROM conversions WHERE offer_id=? AND status!='rejected' AND DATE(created_at)=CURDATE()");
                $capStmt->execute([$offerIdAlert]);
                $todayCapCount = (int)$capStmt->fetchColumn();
                $capPct = ($todayCapCount / $dailyCap) * 100;
                $capThreshold = $capPct >= 100 ? 100 : ($capPct >= 80 ? 80 : 0);
                if ($capThreshold > 0) {
                    $capTitle = "Offer Cap {$capThreshold}% Reached: {$offNameResolved}";
                    $dupStmt = db()->prepare("SELECT 1 FROM notifications WHERE user_id=? AND title=? AND DATE(created_at)=CURDATE() LIMIT 1");
                    $dupStmt->execute([$alertMgrId, $capTitle]);
                    if (!$dupStmt->fetch()) {
                        $capMsg = "Offer {$offNameResolved} (#{$offerIdAlert}) has reached {$todayCapCount}/{$dailyCap} daily conversions ({$capThreshold}%). Alert your active affiliates to adjust traffic.";
                        notify($alertMgrId, $capTitle, $capMsg, $capThreshold >= 100 ? 'danger' : 'warning');
                        if (function_exists('sendManagerTelegramAlert')) {
                            sendManagerTelegramAlert($alertMgrId, $capTitle, $capMsg);
                        }
                    }
                }
            }
        }
    }
} catch (Throwable $e) {}

// Credit affiliate balance + downstream commissions — only when not auto-blocked.
$affiliateId = (int)($click['affiliate_id'] ?? 0);
if (!$autoBlocked && $affiliateId > 0 && $affiliatePayout > 0) {
    try {
        db()->prepare("UPDATE users SET balance = balance + ?, total_earned = total_earned + ? WHERE id=?")
            ->execute([$affiliatePayout, $affiliatePayout, $affiliateId]);
        db()->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$convId]);
    } catch (Exception $e) {
        error_log('[postback] balance credit failed: ' . $e->getMessage());
    }
    if (function_exists('processManagerCommission')) {
        try { processManagerCommission($convId, $affiliateId, $affiliatePayout, $advertiserRevenue); } catch (Exception $e) {}
    }
    if (function_exists('processReferralCommission')) {
        try { processReferralCommission($convId, $affiliateId, $affiliatePayout); } catch (Exception $e) {}
    }
    if (!empty($advertiserId) && $advertiserRevenue > 0 && setting('advertiser_wallet_billing', '0') === '1') {
        try {
            require_once __DIR__ . '/../core/migrations/v20261120_06_enterprise_advertiser_wallet.php';
            require_once __DIR__ . '/../core/services/AdvertiserWalletService.php';
            run_migration_v20261120_06();
            (new AdvertiserWalletService())->chargeConversion((int)$advertiserId, $convId, (float)$advertiserRevenue);
        } catch (Throwable $e) {}
    }
}

// Log inbound receipt — confirms the conversion was recorded
$logBody = "Received click_id={$internalClickId} payout={$payout} score={$clickFraudScore} from {$srcIp} ({$method})";
if ($isAutoHidden) $logBody .= " [auto-hidden]";
elseif ($autoBlocked) $logBody .= " [auto-blocked]";
pb_log($convId, $reqUri, 200, $logBody, 'success');

// ─── Fire Global Postback to affiliate tracker ──────────────────────────────
// Uses the same click_id and payout we just recorded. The URL template lives
// in admin settings (global_postback_url) and supports macro expansion so the
// admin can shape the request for whatever tracker is on the receiving end.
// Skipped when the conversion was auto-blocked for fraud — no point telling
// the affiliate tracker about a rejected conversion.
$gpEnabled = setting('global_postback_enabled', '1') === '1';
$gpUrl     = trim((string)setting('global_postback_url', ''));

if (!$autoBlocked && $gpEnabled && $gpUrl !== '') {
    $replacements = [
        '{click_id}'       => rawurlencode($internalClickId),
        '{aff_click_id}'   => rawurlencode((string)($click['aff_click_id'] ?? $internalClickId)),
        '{affiliate_id}'   => rawurlencode((string)($click['affiliate_id'] ?? '')),
        '{aff_id}'         => rawurlencode((string)($click['affiliate_id'] ?? '')),
        '{offer_id}'       => rawurlencode((string)($click['offer_id']     ?? '')),
        '{campaign_id}'    => rawurlencode((string)($click['campaign_id']  ?? '')),
        '{conversion_id}'  => rawurlencode((string)$convId),
        '{payout}'         => rawurlencode((string)$affiliatePayout),
        '{revenue}'        => rawurlencode((string)$advertiserRevenue),
        '{status}'         => $conversionStatus,
        '{transaction_id}' => rawurlencode($txIdInput),
        '{sub1}'           => rawurlencode((string)($click['sub1']    ?? '')),
        '{sub2}'           => rawurlencode((string)($click['sub2']    ?? '')),
        '{sub3}'           => rawurlencode((string)($click['sub3']    ?? '')),
        '{sub4}'           => rawurlencode((string)($click['sub4']    ?? '')),
        '{sub5}'           => rawurlencode((string)($click['sub5']    ?? '')),
        '{country}'        => rawurlencode((string)($click['country'] ?? '')),
        '{device}'         => rawurlencode((string)($click['device']  ?? '')),
        '{traffic_source}' => rawurlencode((string)$trafficSource),
        '{source}'         => rawurlencode((string)$trafficSource),
        '{referer}'        => rawurlencode((string)($click['referer'] ?? '')),
        '{goal}'           => rawurlencode((string)($goalId ?? 'default')),
        '{goal_id}'        => rawurlencode((string)($goalId ?? 'default')),
        '{goal_name}'      => rawurlencode((string)($goalName ?? 'default')),
        '{event}'          => rawurlencode((string)($goalId ?? 'default')),
    ];
    $firedUrl = strtr($gpUrl, $replacements);

    // Block self-referencing global postbacks — pointing it at our own
    // /postback would create a fanout loop.
    $parsed     = parse_url($firedUrl);
    $globalHost = strtolower($parsed['host'] ?? '');
    $globalPath = rtrim($parsed['path'] ?? '', '/');
    $ownHost    = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $isSelfLoop = $globalHost && $ownHost
                  && $globalHost === $ownHost
                  && in_array($globalPath, ['/postback', '/postback/index.php'], true);

    if ($isSelfLoop) {
        pb_log($convId, $firedUrl, 0,
            "BLOCKED: global postback URL points to this server's own /postback endpoint. Update it in Admin → Settings.",
            'failed');
    } else {
        // Auto-fire with retry: up to 5 attempts before giving up.
        // A short backoff sits between retries so a momentarily unreachable
        // tracker still receives the conversion. The final outcome is logged
        // once to postback_logs — clearly noting if all retries failed.
        $maxAttempts  = 5;
        $isSuccess    = false;
        $lastCode     = 0;
        $lastBody     = '';
        $attemptsUsed = 0;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $attemptsUsed = $attempt;
            $ch = curl_init($firedUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT      => 'EdgeCash-Tracker/1.0',
                CURLOPT_HTTPHEADER     => ['X-Postback-Source: EdgeCash'],
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = $resp === false ? curl_error($ch) : '';
            curl_close($ch);

            $lastCode = $code;
            $lastBody = (string)($err ?: $resp);
            $isSuccess = $code >= 200 && $code < 300;

            if ($isSuccess) break;

            // Brief backoff before next retry; skip after final attempt.
            if ($attempt < $maxAttempts) usleep(500000); // 0.5s
        }

        $logBody = $isSuccess
            ? ($attemptsUsed === 1
                ? $lastBody
                : "Succeeded on attempt {$attemptsUsed}/{$maxAttempts}. " . $lastBody)
            : "ALL {$maxAttempts} RETRY ATTEMPTS FAILED — global postback delivery exhausted. Last HTTP {$lastCode}: " . $lastBody;

        pb_log($convId, $firedUrl, $lastCode, $logBody, $isSuccess ? 'success' : 'failed');

        if ($isSuccess) {
            try {
                db()->prepare("UPDATE conversions SET postback_fired=1, postback_fired_at=NOW() WHERE id=?")
                    ->execute([$convId]);
            } catch (Exception $e) {}
        } else {
            error_log("[postback] All {$maxAttempts} retry attempts failed for global postback conv_id={$convId} url={$firedUrl}");
            try {
                require_once __DIR__ . '/../core/services/DeliveryQueueService.php';
                (new DeliveryQueueService(db()))->enqueue('global_postback', (int)$convId, $firedUrl, 'GET', [], null, 5, $lastBody, $lastCode, 60);
            } catch (Throwable $qe) {}
        }
    }
}

// ─── Auto-fire per-affiliate postbacks from the `postbacks` table ───────────
// Skipped on auto-blocked conversions for the same reason the global postback
// is skipped above — there's no point notifying downstream about a rejection.
if (!$autoBlocked) {
    try {
        Tracker::refirePostbacks($convId);
    } catch (Throwable $e) {
        error_log('[postback] auto firePostbacks failed: ' . $e->getMessage());
        pb_log($convId, $reqUri, 500, 'AUTO_FIRE_POSTBACKS_FAILED: ' . $e->getMessage(), 'failed');
    }
}

// In-app notification (best-effort, never blocks the response)
if (!$autoBlocked && $affiliateId > 0 && function_exists('notify')) {
    try {
        notify($affiliateId, 'New Conversion',
            'You have a new approved conversion of ' . formatMoney($affiliatePayout),
            'success');
    } catch (Exception $e) {}
}

// Dispatch Enterprise Webhooks (HMAC-SHA256 signed)
try {
    require_once __DIR__ . '/../core/webhooks.php';
    $whEvent = $autoBlocked ? 'fraud.alert' : 'conversion.created';
    WebhookDispatcher::dispatch($whEvent, [
        'conversion_id'  => $convId,
        'click_id'       => $internalClickId,
        'offer_id'       => (int)($click['offer_id'] ?? 0),
        'campaign_id'    => (int)($click['campaign_id'] ?? 0),
        'affiliate_id'   => $affiliateId,
        'payout'         => (float)$affiliatePayout,
        'revenue'        => (float)$advertiserRevenue,
        'status'         => $conversionStatus,
        'goal_id'        => $goalId,
        'goal_name'      => $goalName,
        'traffic_source' => $trafficSource,
        'country'        => $click['country'] ?? '',
        'fraud_score'    => (int)$clickFraudScore,
    ]);
} catch (Throwable $e) {}

// Phase 5: Fire Ad Platform S2S Pixels (Meta CAPI / TikTok / Google / Snapchat) & Real-Time Alerts
if (!$autoBlocked) {
    try {
        require_once __DIR__ . '/../core/services/AdPixelService.php';
        (new AdPixelService())->dispatchForConversion([
            'conversion_id' => $convId,
            'click_id'      => $internalClickId,
            'offer_id'      => (int)($click['offer_id'] ?? 0),
            'affiliate_id'  => $affiliateId,
            'payout'        => (float)$affiliatePayout,
            'currency'      => 'USD',
            'ip'            => $click['ip'] ?? '',
            'user_agent'    => $click['user_agent'] ?? '',
        ]);
    } catch (Throwable $e) {}

    if ($affiliatePayout >= 100.0) {
        try {
            require_once __DIR__ . '/../core/services/AlertAutomationService.php';
            (new AlertAutomationService())->sendAlert('big_conversion', 'High-Value Conversion', "Conv #{$convId} | Offer #" . ($click['offer_id'] ?? 0) . " | Aff #{$affiliateId} | Payout: \${$affiliatePayout}");
        } catch (Throwable $e) {}
    }
}

http_response_code(200);
echo $autoBlocked ? 'OK:AUTO_BLOCKED:' . $convId : 'OK:' . $convId;
exit;
