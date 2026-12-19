<?php

class Tracker {

    public static function processClick(array $params): array {
        $ip = getClientIP();
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $domain = $_SERVER['HTTP_HOST'] ?? '';

        // Fraud checks — reuse pre-computed result from track/index.php or track/direct.php
        // when available; otherwise run FraudEngine directly (e.g. Smartlink traffic).
        require_once __DIR__ . '/fraud.php';
        $fraudEngine = null;
        if (!empty($params['_pre_fraud']) && is_array($params['_pre_fraud'])) {
            $fraudResult = $params['_pre_fraud'];
            unset($params['_pre_fraud']);
        } else {
            require_once __DIR__ . '/fraud_engine/FraudEngine.php';
            $fraudEngine = new FraudEngine();
            $fraudResult = $fraudEngine->evaluateClick([
                'ip'           => $ip,
                'user_agent'   => $ua,
                'headers'      => $_SERVER,
                'affiliate_id' => $params['affiliate_id'] ?? null,
                'offer_id'     => $params['offer_id'] ?? null,
                'campaign_id'  => $params['campaign_id'] ?? null,
            ]);
            if (!empty($fraudResult['should_block']) && !($fraudResult['whitelisted'] ?? false)) {
                FraudDetector::logBlocked([
                    'ip'           => $ip,
                    'country'      => $fraudResult['ip_intel']['country'] ?? null,
                    'reason'       => $fraudResult['reasons'][0] ?? 'critical_fraud',
                    'details'      => substr((string)($fraudResult['decision_reason'] ?? ''), 0, 250),
                    'user_agent'   => $ua,
                    'campaign_id'  => $params['campaign_id'] ?? null,
                    'affiliate_id' => $params['affiliate_id'] ?? null,
                    'aff_click_id' => $params['aff_click_id'] ?? null,
                ]);
                return ['blocked' => true, 'reason' => 'fraud_blocked', 'risk_score' => $fraudResult['risk_score'] ?? 0];
            }
        }

        if (FraudDetector::checkRateLimit($ip)) {
            $fraudResult['is_fraud']    = true;
            $fraudResult['is_detected'] = true;
            $fraudResult['reasons'][]   = 'rate_limit';
            $fraudResult['reason_string'] = implode(', ', $fraudResult['reasons']);
        }

        // Parse UA
        $uaData = parseUserAgent($ua);

        // Geo lookup
        $geo = getGeoData($ip);

        // Generate click ID
        $clickId = generateId(32);

        // Check caps
        if (!empty($params['campaign_id'])) {
            $capCheck = self::checkCaps($params['campaign_id']);
            if ($capCheck === 'blocked') {
                return ['blocked' => true, 'reason' => 'cap_reached'];
            }
        }

        // Check if unique
        $isUnique = self::isUniqueClick($ip, $params['affiliate_id'] ?? null, $params['offer_id'] ?? null);

        // Save click
        // Lazy-create device_name / device_model / traffic_source columns if they don't exist yet
        try { db()->query("SELECT device_name FROM clicks LIMIT 0"); }
        catch (Exception $e) {
            try { db()->exec("ALTER TABLE clicks ADD COLUMN device_name VARCHAR(100) DEFAULT NULL, ADD COLUMN device_model VARCHAR(100) DEFAULT NULL"); } catch (Exception $e2) {}
        }
        try { db()->query("SELECT traffic_source FROM clicks LIMIT 0"); }
        catch (Exception $e) {
            try { db()->exec("ALTER TABLE clicks ADD COLUMN traffic_source VARCHAR(100) DEFAULT NULL AFTER referer, ADD INDEX idx_traffic_source (traffic_source)"); } catch (Exception $e2) {}
        }

        $trafficSource = self::detectTrafficSource($referer, $params, $params['smartlink_id'] ?? null, $ua);

        $s = db()->prepare("INSERT INTO clicks
            (click_id, campaign_id, offer_id, affiliate_id, smartlink_id, ip, user_agent, referer, traffic_source, country, city, region, isp, device, device_name, device_model, os, browser, sub1, sub2, sub3, sub4, sub5, is_unique, is_fraud, fraud_reason, domain)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");

        $s->execute([
            $clickId,
            $params['campaign_id'] ?? null,
            $params['offer_id'] ?? null,
            $params['affiliate_id'] ?? null,
            $params['smartlink_id'] ?? null,
            $ip,
            substr($ua, 0, 512),
            substr($referer, 0, 512),
            $trafficSource,
            $geo['country'],
            $geo['city'],
            $geo['region'],
            $geo['isp'],
            $uaData['device'],
            $uaData['device_name'] ?? '',
            $uaData['device_model'] ?? '',
            $uaData['os'],
            $uaData['browser'],
            $params['sub1'] ?? null,
            $params['sub2'] ?? null,
            $params['sub3'] ?? null,
            $params['sub4'] ?? null,
            $params['sub5'] ?? null,
            $isUnique ? 1 : 0,
            $fraudResult['is_fraud'] ? 1 : 0,
            $fraudResult['reason_string'],
            $domain,
        ]);

        // Persist the affiliate-tracker's click_id so we can echo it back on postbacks
        $affClickId = isset($params['aff_click_id']) ? trim((string)$params['aff_click_id']) : '';
        if ($affClickId !== '') {
            $affClickId = substr($affClickId, 0, 128);
            try {
                db()->prepare("UPDATE clicks SET aff_click_id=? WHERE click_id=?")->execute([$affClickId, $clickId]);
            } catch (PDOException $e) {
                try { db()->exec("ALTER TABLE clicks ADD COLUMN aff_click_id VARCHAR(128) DEFAULT NULL"); } catch (Exception $e2) {}
                try { db()->prepare("UPDATE clicks SET aff_click_id=? WHERE click_id=?")->execute([$affClickId, $clickId]); } catch (Exception $e2) {}
            }
        }

        // Persist fraud_score, fraud_tier, and fingerprint_hash on the click row
        if (!empty($fraudResult['fraud_score']) || !empty($fraudResult['risk_tier'])) {
            try {
                db()->prepare("UPDATE clicks SET fraud_score=?, fraud_tier=?, fingerprint_hash=? WHERE click_id=?")
                    ->execute([
                        (int)($fraudResult['fraud_score'] ?? 0),
                        $fraudResult['risk_tier'] ?? null,
                        $fraudResult['fingerprint_hash'] ?? null,
                        $clickId,
                    ]);
            } catch (PDOException $e) {
                try { db()->exec("ALTER TABLE clicks ADD COLUMN fraud_score TINYINT UNSIGNED NOT NULL DEFAULT 0"); } catch (Exception $e2) {}
                try { db()->prepare("UPDATE clicks SET fraud_score=? WHERE click_id=?")->execute([(int)($fraudResult['fraud_score'] ?? 0), $clickId]); } catch (Exception $e2) {}
            }
        }
        if ($fraudEngine !== null && !empty($fraudResult['event_id'])) {
            $fraudEngine->attachClickId((int)$fraudResult['event_id'], $clickId);
        }

        // Log fraud details
        if ($fraudResult['is_fraud']) {
            foreach ($fraudResult['reasons'] as $reason) {
                FraudDetector::logFraud($clickId, $ip, $params['affiliate_id'] ?? null, $reason);
            }
        }

        return [
            'click_id' => $clickId,
            'traffic_source' => $trafficSource,
            'is_fraud' => $fraudResult['is_fraud'],
            'reasons'  => $fraudResult['reasons'] ?? [],
            'geo' => $geo,
            'device' => $uaData['device'],
        ];
    }

    public static function processConversion(string $clickId, float $payout = 0, string $txId = '', array $extra = [], bool $skipAdvertiserPostback = false): ?array {
        // Find click
        $s = db()->prepare("SELECT * FROM clicks WHERE click_id=?");
        $s->execute([$clickId]);
        $click = $s->fetch();
        if (!$click) return null;

        // Get campaign + offer details.
        // Some columns (revenue, auto_hide, auto_hide_percent) are added by migrate.php and may
        // not exist on fresh installs. We lazy-add them here so the query never hard-crashes.
        // Compatible with MySQL 5.6/5.7 (which does NOT support ADD COLUMN IF NOT EXISTS).
        $campaign = null;
        if ($click['campaign_id']) {
            // Ensure migrate.php columns exist before querying them (MySQL 5.7 safe)
            static $offerColsEnsured = false;
            if (!$offerColsEnsured) {
                try {
                    $existingCols = db()->query("SHOW COLUMNS FROM `offers`")->fetchAll(PDO::FETCH_COLUMN);
                    $toAdd = [];
                    if (!in_array('revenue', $existingCols))           $toAdd[] = "ADD COLUMN `revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000";
                    if (!in_array('auto_hide', $existingCols))         $toAdd[] = "ADD COLUMN `auto_hide` TINYINT(1) NOT NULL DEFAULT 0";
                    if (!in_array('auto_hide_percent', $existingCols)) $toAdd[] = "ADD COLUMN `auto_hide_percent` TINYINT UNSIGNED NOT NULL DEFAULT 0";
                    if (!in_array('revshare_percentage', $existingCols)) $toAdd[] = "ADD COLUMN `revshare_percentage` DECIMAL(5,2) NOT NULL DEFAULT 0.00";
                    if ($toAdd) {
                        db()->exec("ALTER TABLE `offers` " . implode(', ', $toAdd));
                    }
                } catch (Exception $e) {
                    error_log('[processConversion] offers column migration error: ' . $e->getMessage());
                }
                $offerColsEnsured = true;
            }

            // Build SELECT dynamically based on which optional columns exist
            static $offerSelectCols = null;
            if ($offerSelectCols === null) {
                try {
                    $existingCols2 = db()->query("SHOW COLUMNS FROM `offers`")->fetchAll(PDO::FETCH_COLUMN);
                    $optional = [];
                    if (in_array('revenue', $existingCols2))           $optional[] = "o.revenue AS offer_revenue";
                    if (in_array('auto_hide', $existingCols2))         $optional[] = "o.auto_hide AS offer_auto_hide";
                    if (in_array('auto_hide_percent', $existingCols2)) $optional[] = "o.auto_hide_percent AS offer_auto_hide_percent";
                    if (in_array('revshare_percentage', $existingCols2)) $optional[] = "o.revshare_percentage AS offer_revshare_percentage";
                    $offerSelectCols = $optional ? (', ' . implode(', ', $optional)) : '';
                } catch (Exception $e) {
                    $offerSelectCols = '';
                }
            }

            try {
                $s = db()->prepare("SELECT c.*,
                    o.payout            AS offer_payout,
                    o.payout_type,
                    o.advertiser_id,
                    o.auto_approve,
                    o.postback_url      AS offer_postback_url
                    {$offerSelectCols}
                    FROM campaigns c JOIN offers o ON c.offer_id=o.id WHERE c.id=?");
                $s->execute([$click['campaign_id']]);
                $campaign = $s->fetch();
            } catch (PDOException $e) {
                // Absolute fallback: minimal safe query without any optional columns
                error_log('[processConversion] campaign query failed: ' . $e->getMessage());
                try {
                    $s = db()->prepare("SELECT c.*, o.payout AS offer_payout, o.payout_type, o.advertiser_id, o.auto_approve, o.postback_url AS offer_postback_url FROM campaigns c JOIN offers o ON c.offer_id=o.id WHERE c.id=?");
                    $s->execute([$click['campaign_id']]);
                    $campaign = $s->fetch();
                } catch (PDOException $e2) {
                    error_log('[processConversion] campaign fallback query also failed: ' . $e2->getMessage());
                    $campaign = null;
                }
            }
        }

        // Determine payout. Priority (high → low):
        //   0. Multi-Goal specific payout / revenue (offer_goals)
        //   1. RevShare offers: payout = (advertiser revenue × revshare_percentage) / 100
        //   2. Per-affiliate per-offer override  (affiliate_payout_overrides)
        //   3. Offer-level country/device/os rule (offer_payout_rules)
        //   4. Campaign-level country/device rule (payout_rules)
        //   5. Campaign custom payout / offer default payout
        //   6. External $payout supplied by S2S postback
        // Modifier (users.payout_modifier %) is always applied last.
        $finalPayout = null;
        $payoutType  = (string)($campaign['payout_type'] ?? '');
        $isRevShare  = strcasecmp($payoutType, 'RevShare') === 0;

        // 0. Multi-Goal resolution if goal parameter was provided
        $goalInput = trim((string)($extra['goal'] ?? $extra['goal_id'] ?? $extra['event'] ?? ''));
        $goalId    = null;
        $goalName  = null;
        $goalRow   = null;
        if ($goalInput !== '' && !empty($click['offer_id'])) {
            try {
                $gStmt = db()->prepare("SELECT * FROM offer_goals WHERE offer_id=? AND (goal_id=? OR goal_name=?) AND status='active' LIMIT 1");
                $gStmt->execute([$click['offer_id'], $goalInput, $goalInput]);
                $goalRow = $gStmt->fetch();
            } catch (Exception $e) {}

            if ($goalRow) {
                $goalId   = (string)$goalRow['goal_id'];
                $goalName = (string)$goalRow['goal_name'];
                if (strcasecmp((string)($goalRow['payout_type'] ?? ''), 'RevShare') === 0) {
                    $isRevShare = true;
                    $rsPercent  = validateRevSharePercentage($goalRow['payout'] ?? 0);
                    $rsRevenue  = !empty($extra['revenue']) ? (float)$extra['revenue'] : (float)($campaign['offer_revenue'] ?? $payout);
                    if ($rsRevenue <= 0) $rsRevenue = (float)$payout;
                    $finalPayout = calculateRevSharePayout($rsRevenue, $rsPercent);
                } elseif ((float)($goalRow['payout'] ?? 0) > 0) {
                    $finalPayout = (float)$goalRow['payout'];
                }
                if ((float)($goalRow['revenue'] ?? 0) > 0 && empty($extra['revenue'])) {
                    $extra['revenue'] = (float)$goalRow['revenue'];
                }
            } else {
                $goalId   = substr($goalInput, 0, 50);
                $goalName = substr($goalInput, 0, 100);
            }
        }

        // 1. RevShare offers: ignore fixed-dollar payout entirely.
        //    Resolve the revenue first (postback-supplied wins, then offer revenue),
        //    then compute payout = revenue × revshare_percentage / 100.
        if ($finalPayout === null && $isRevShare) {
            $rsPercent = validateRevSharePercentage($campaign['offer_revshare_percentage'] ?? 0);
            $rsRevenue = !empty($extra['revenue'])
                ? (float)$extra['revenue']
                : (float)($campaign['offer_revenue'] ?? $payout);
            // If the postback omits revenue and the offer has none configured, fall back
            // to the postback-supplied payout value as the revenue input.
            if ($rsRevenue <= 0) $rsRevenue = (float)$payout;
            $finalPayout = calculateRevSharePayout($rsRevenue, $rsPercent);
        }

        // 2. Affiliate-specific override on this offer (non-RevShare)
        if ($finalPayout === null && !empty($click['affiliate_id']) && !empty($click['offer_id'])) {
            $ovr = self::getAffiliatePayoutOverride((int)$click['affiliate_id'], (int)$click['offer_id']);
            if ($ovr !== null) $finalPayout = $ovr;
        }

        // 3. Offer-level country/device/os rule
        if ($finalPayout === null && !empty($click['offer_id'])) {
            $offerRule = self::getOfferPayoutRule((int)$click['offer_id'], $click['country'] ?? '', $click['device'] ?? '', $click['os'] ?? '');
            if ($offerRule) $finalPayout = (float)$offerRule['payout'];
        }

        // 4. Campaign-level country/device rule
        if ($finalPayout === null && !empty($click['campaign_id'])) {
            $rule = self::getPayoutRule((int)$click['campaign_id'], $click['country'] ?? '', $click['device'] ?? '');
            if ($rule) $finalPayout = (float)$rule['payout'];
        }

        // 5. Campaign custom payout / offer default
        if ($finalPayout === null && $campaign) {
            $finalPayout = (float)($campaign['custom_payout'] ?? $campaign['offer_payout'] ?? 0);
        }
        if ($finalPayout === null && !empty($click['offer_id'])) {
            $offS = db()->prepare("SELECT payout FROM offers WHERE id=?");
            $offS->execute([$click['offer_id']]);
            $offRow = $offS->fetchColumn();
            if ($offRow !== false) $finalPayout = (float)$offRow;
        }

        // 6. Fallback to external postback-supplied amount.
        // RevShare offers must respect a computed 0 payout (a valid 0% configuration)
        // and must NOT silently fall back to the postback-supplied dollar amount.
        if ($finalPayout === null) {
            $finalPayout = (float)$payout;
        } elseif (!$isRevShare && $finalPayout <= 0) {
            $finalPayout = (float)$payout;
        }

        // Always apply affiliate payout modifier as a percentage on top.
        // payout_modifier is a migrate.php column — guard against it not existing.
        if (!empty($click['affiliate_id'])) {
            try {
                $modS = db()->prepare("SELECT payout_modifier FROM users WHERE id=? LIMIT 1");
                $modS->execute([$click['affiliate_id']]);
                $modifier = (float)($modS->fetchColumn() ?: 0);
                if ($modifier != 0) {
                    $finalPayout = $finalPayout * (1 + $modifier / 100);
                }
            } catch (PDOException $e) {
                // Column doesn't exist yet — lazy-add it and move on without modifier
                try {
                    $userCols = db()->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
                    if (!in_array('payout_modifier', $userCols)) {
                        db()->exec("ALTER TABLE `users` ADD COLUMN `payout_modifier` DECIMAL(5,2) NOT NULL DEFAULT 0.00");
                    }
                } catch (Exception $e2) {
                    error_log('[processConversion] payout_modifier column add failed: ' . $e2->getMessage());
                }
            }
        }

        // Determine conversion status (auto_hide wins over auto_approve)
        $status = 'pending';
        $shouldHide = false;

        // 1. Check auto_hide_rules table (rule-based system)
        try {
            $affId   = (int)($click['affiliate_id'] ?? 0);
            $offerId = (int)($campaign['offer_id'] ?? 0);
            $rulesStmt = db()->prepare(
                "SELECT * FROM auto_hide_rules WHERE status='active'
                 AND (rule_type='global'
                      OR (rule_type='offer' AND target_id=?)
                      OR (rule_type='affiliate' AND target_id=?))
                 ORDER BY rule_type ASC"
            );
            $rulesStmt->execute([$offerId, $affId]);
            $activeRules = $rulesStmt->fetchAll();
            foreach ($activeRules as $rule) {
                if (rand(1, 100) <= (int)$rule['hide_percent']) {
                    $shouldHide = true;
                    break;
                }
            }
        } catch (Exception $e) {
            // Table may not exist yet — fall through to legacy checks
        }

        // 2. Legacy: global auto-hide setting
        if (!$shouldHide && setting('auto_hide_conversions', '0') === '1') {
            $shouldHide = true;
        }

        // 3. Legacy: offer-level auto-hide
        if (!$shouldHide) {
            $offerAutoHide    = (bool)($campaign['offer_auto_hide'] ?? $campaign['auto_hide'] ?? 0);
            $offerHidePercent = (int)($campaign['offer_auto_hide_percent'] ?? $campaign['auto_hide_percent'] ?? 0);
            if ($offerAutoHide || ($offerHidePercent > 0 && rand(1, 100) <= $offerHidePercent)) {
                $shouldHide = true;
            }
        }

        // 4. Legacy: affiliate-level auto-hide flag
        if (!$shouldHide && ($click['affiliate_id'] ?? 0)) {
            $affS = db()->prepare("SELECT auto_hide_conversions FROM users WHERE id=? LIMIT 1");
            $affS->execute([$click['affiliate_id']]);
            if ((bool)($affS->fetchColumn() ?? 0)) $shouldHide = true;
        }

        $autoApprove = !$shouldHide && ($campaign['auto_approve'] ?? 0);

        if ($shouldHide) $status = 'auto_hidden';
        elseif ($autoApprove) $status = 'approved';

        // Explicit status from postback / S2S source overrides default flow
        // (except auto_hidden, which still wins for fraud/cap purposes)
        if (!empty($extra['status']) && in_array($extra['status'], ['approved','pending','rejected'])) {
            if ($status !== 'auto_hidden') $status = $extra['status'];
        }

        // Check campaign/offer caps before saving
        if ($click['campaign_id']) {
            $capCheck = self::checkConversionCaps($click['campaign_id']);
            if ($capCheck === 'blocked') {
                return ['blocked' => true];
            }
        }

        // Check affiliate-level conversion caps
        if ($click['affiliate_id']) {
            $capCheck = self::checkAffiliateCaps((int)$click['affiliate_id']);
            if ($capCheck === 'blocked') {
                return ['blocked' => true];
            }
        }

        // Lazy-create traffic_source on conversions
        try { db()->query("SELECT traffic_source FROM conversions LIMIT 0"); }
        catch (Exception $e) {
            try { db()->exec("ALTER TABLE conversions ADD COLUMN traffic_source VARCHAR(100) DEFAULT NULL AFTER device, ADD INDEX idx_traffic_source (traffic_source)"); } catch (Exception $e2) {}
        }

        $convTrafficSource = (!empty($click['traffic_source']) && strtolower($click['traffic_source']) !== 'direct')
            ? $click['traffic_source']
            : self::detectTrafficSource($click['referer'] ?? null, $click, $click['smartlink_id'] ?? null, $click['user_agent'] ?? null);

        if ($convTrafficSource !== 'Direct' && ($click['traffic_source'] === 'Direct' || empty($click['traffic_source']))) {
            try { db()->prepare("UPDATE clicks SET traffic_source=? WHERE click_id=?")->execute([$convTrafficSource, $clickId]); } catch (Exception $e) {}
        }

        try {
            $s = db()->prepare("INSERT INTO conversions
                (click_id, campaign_id, offer_id, affiliate_id, advertiser_id, payout, status, transaction_id, ip, country, device, traffic_source, goal_id, goal_name, sub1, sub2, sub3, sub4, sub5, is_fraud)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");

            $s->execute([
                $clickId,
                $click['campaign_id'],
                $click['offer_id'],
                $click['affiliate_id'],
                $campaign['advertiser_id'] ?? null,
                $finalPayout,
                $status,
                $txId ?: null,
                $click['ip'],
                $click['country'],
                $click['device'],
                $convTrafficSource,
                $goalId,
                $goalName,
                $click['sub1'],
                $click['sub2'],
                $click['sub3'],
                $click['sub4'],
                $click['sub5'],
                $click['is_fraud'],
            ]);
        } catch (PDOException $e) {
            // Retry without goal cols if legacy schema
            try {
                $s = db()->prepare("INSERT INTO conversions
                    (click_id, campaign_id, offer_id, affiliate_id, advertiser_id, payout, status, transaction_id, ip, country, device, traffic_source, sub1, sub2, sub3, sub4, sub5, is_fraud)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $s->execute([
                    $clickId, $click['campaign_id'], $click['offer_id'], $click['affiliate_id'],
                    $campaign['advertiser_id'] ?? null, $finalPayout, $status, $txId ?: null,
                    $click['ip'], $click['country'], $click['device'], $convTrafficSource,
                    $click['sub1'], $click['sub2'], $click['sub3'], $click['sub4'], $click['sub5'],
                    $click['is_fraud'],
                ]);
            } catch (PDOException $e2) {
                // Log the error and return null so the caller gets ERR:PROCESSING_FAILED
                error_log('[processConversion] INSERT failed for click ' . $clickId . ': ' . $e2->getMessage());
                return null;
            }
        }

        $convId = db()->lastInsertId();

        // Mark click as converted
        try {
            db()->prepare("UPDATE clicks SET converted=1 WHERE click_id=?")->execute([$clickId]);
        } catch (Exception $e) {
            // Non-fatal — column may not exist in older installs
            try {
                $clkCols = db()->query("SHOW COLUMNS FROM `clicks`")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('converted', $clkCols)) {
                    db()->exec("ALTER TABLE clicks ADD COLUMN converted TINYINT(1) NOT NULL DEFAULT 0");
                }
            } catch (Exception $e2) {}
            try { db()->prepare("UPDATE clicks SET converted=1 WHERE click_id=?")->execute([$clickId]); } catch (Exception $e2) {}
        }

        // Carry forward the IPQS / click fraud_score + fraud_reasons onto the conversion row
        $clickFraudScore = 0;
        $clickFraudReasons = '';
        try {
            $clickRow = db()->prepare("SELECT fraud_score, fraud_reason FROM clicks WHERE click_id=?");
            $clickRow->execute([$clickId]);
            $clickData = $clickRow->fetch();
            if ($clickData) {
                $clickFraudScore   = (int)($clickData['fraud_score'] ?? 0);
                $clickFraudReasons = (string)($clickData['fraud_reason'] ?? '');
                db()->prepare("UPDATE conversions SET fraud_score=?, fraud_reasons=? WHERE id=?")
                     ->execute([$clickFraudScore, $clickFraudReasons ?: null, $convId]);
            }
        } catch (Exception $e) {}

        // Auto-block fraud conversions when enabled (Score Only Mode bypasses this)
        require_once __DIR__ . '/fraud.php';
        $fraudEval = FraudDetector::evaluateConversion($convId, $clickFraudScore, $clickFraudReasons);
        if ($fraudEval['blocked']) {
            // Conversion was auto-rejected due to fraud score — skip balance/postback
            return ['id' => $convId, 'status' => 'rejected', 'payout' => $finalPayout, 'fraud_blocked' => true, 'fraud_score' => $clickFraudScore];
        }

        // Always calculate and persist advertiser revenue on the conversion row,
        // regardless of status — firePostbacks reads advertiser_payout for the {revenue} macro.
        // RevShare offers must NOT fall back to offer_payout (which is unused for RevShare);
        // for non-RevShare offers the offer_payout fallback preserves legacy behaviour.
        if ($isRevShare) {
            $advertiserRevenue = !empty($extra['revenue'])
                ? (float)$extra['revenue']
                : (float)($campaign['offer_revenue'] ?? $payout);
            if ($advertiserRevenue <= 0) $advertiserRevenue = (float)$payout;
        } else {
            $advertiserRevenue = !empty($extra['revenue'])
                ? (float)$extra['revenue']
                : (float)($campaign['offer_revenue'] ?? $campaign['revenue'] ?? $campaign['offer_payout'] ?? $finalPayout);
        }
        try { db()->prepare("UPDATE conversions SET advertiser_payout=? WHERE id=?")->execute([$advertiserRevenue, $convId]); } catch (Exception $e) {}

        // If approved, update affiliate balance + trigger commissions
        if ($status === 'approved' && $click['affiliate_id']) {
            try {
                db()->prepare("UPDATE users SET balance=balance+?, total_earned=total_earned+? WHERE id=?")->execute([$finalPayout, $finalPayout, $click['affiliate_id']]);
            } catch (PDOException $e) {
                error_log('[processConversion] Balance update failed for affiliate ' . $click['affiliate_id'] . ': ' . $e->getMessage());
            }
            // Mark balance as credited so admin rejection can correctly reverse it
            try { db()->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$convId]); } catch (Exception $e) {}

            processManagerCommission((int)$convId, (int)$click['affiliate_id'], $finalPayout, $advertiserRevenue);
            processReferralCommission((int)$convId, (int)$click['affiliate_id'], $finalPayout);
        }

        // Fire postbacks
        if ($status !== 'auto_hidden') {
            self::firePostbacks($convId, (int)$click['affiliate_id'], $clickId, $finalPayout, $click);
        }

        // Fire advertiser S2S postback URL (configured on the offer).
        // Skipped when processConversion was triggered BY the advertiser's own postback
        // (skipAdvertiserPostback=true) to avoid a notification loop.
        if (!$skipAdvertiserPostback && $status !== 'auto_hidden') {
            $advertiserPostbackUrl = trim((string)($campaign['offer_postback_url'] ?? ''));
            if ($advertiserPostbackUrl === '' && !empty($click['offer_id'])) {
                // Fallback: fetch directly in case campaign query did not include it
                try {
                    $pbStmt = db()->prepare("SELECT postback_url FROM offers WHERE id=? LIMIT 1");
                    $pbStmt->execute([$click['offer_id']]);
                    $advertiserPostbackUrl = trim((string)($pbStmt->fetchColumn() ?: ''));
                } catch (Exception $e) {}
            }
            if ($advertiserPostbackUrl !== '') {
                self::fireAdvertiserPostback($convId, $advertiserPostbackUrl, $clickId, $finalPayout, $status, $txId, $click, $extra);
            }
        }

        // Send notification
        if ($click['affiliate_id']) {
            notify($click['affiliate_id'], 'New Conversion', "You have a new {$status} conversion of " . formatMoney($finalPayout), 'success');
        }

        // Dispatch Enterprise Webhooks (HMAC-SHA256 signed)
        try {
            require_once __DIR__ . '/webhooks.php';
            WebhookDispatcher::dispatch('conversion.created', [
                'conversion_id'  => (int)$convId,
                'click_id'       => $clickId,
                'offer_id'       => (int)($click['offer_id'] ?? 0),
                'campaign_id'    => (int)($click['campaign_id'] ?? 0),
                'affiliate_id'   => (int)($click['affiliate_id'] ?? 0),
                'payout'         => (float)$finalPayout,
                'revenue'        => (float)$advertiserRevenue,
                'status'         => $status,
                'goal_id'        => $goalId,
                'goal_name'      => $goalName,
                'traffic_source' => $convTrafficSource,
                'country'        => $click['country'] ?? '',
                'fraud_score'    => (int)$clickFraudScore,
            ]);
        } catch (Throwable $e) {}

        return ['id' => $convId, 'status' => $status, 'payout' => $finalPayout];
    }

    private static function isUniqueClick(string $ip, ?int $affiliateId, ?int $offerId): bool {
        $s = db()->prepare("SELECT id FROM clicks WHERE ip=? AND affiliate_id=? AND offer_id=? AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1");
        $s->execute([$ip, $affiliateId, $offerId]);
        return !$s->fetch();
    }

    private static function checkCaps(int $campaignId): string {
        $s = db()->prepare("SELECT c.daily_cap, c.monthly_cap, c.global_cap FROM campaigns c WHERE c.id=?");
        $s->execute([$campaignId]);
        $caps = $s->fetch();
        if (!$caps) return 'ok';

        if ($caps['daily_cap']) {
            $s = db()->prepare("SELECT COUNT(*) FROM clicks WHERE campaign_id=? AND DATE(created_at)=CURDATE()");
            $s->execute([$campaignId]);
            if ((int)$s->fetchColumn() >= $caps['daily_cap']) return 'blocked';
        }
        return 'ok';
    }

    private static function checkConversionCaps(int $campaignId): string {
        $s = db()->prepare("SELECT c.daily_cap, c.monthly_cap, c.global_cap, o.daily_cap as o_daily, o.monthly_cap as o_monthly, o.global_cap as o_global FROM campaigns c JOIN offers o ON c.offer_id=o.id WHERE c.id=?");
        $s->execute([$campaignId]);
        $caps = $s->fetch();
        if (!$caps) return 'ok';

        $dailyCap = $caps['daily_cap'] ?? $caps['o_daily'];
        $monthlyCap = $caps['monthly_cap'] ?? $caps['o_monthly'];
        $globalCap = $caps['global_cap'] ?? $caps['o_global'];

        if ($dailyCap) {
            $s = db()->prepare("SELECT COUNT(*) FROM conversions WHERE campaign_id=? AND DATE(created_at)=CURDATE() AND status NOT IN ('rejected','auto_hidden')");
            $s->execute([$campaignId]);
            if ((int)$s->fetchColumn() >= $dailyCap) return 'blocked';
        }
        if ($monthlyCap) {
            $s = db()->prepare("SELECT COUNT(*) FROM conversions WHERE campaign_id=? AND YEAR(created_at)=YEAR(NOW()) AND MONTH(created_at)=MONTH(NOW()) AND status NOT IN ('rejected','auto_hidden')");
            $s->execute([$campaignId]);
            if ((int)$s->fetchColumn() >= $monthlyCap) return 'blocked';
        }
        if ($globalCap) {
            $s = db()->prepare("SELECT COUNT(*) FROM conversions WHERE campaign_id=? AND status NOT IN ('rejected','auto_hidden')");
            $s->execute([$campaignId]);
            if ((int)$s->fetchColumn() >= $globalCap) return 'blocked';
        }
        return 'ok';
    }

    private static function getPayoutRule(int $campaignId, string $country, string $device): ?array {
        $s = db()->prepare("SELECT * FROM payout_rules WHERE campaign_id=? AND ((rule_type='country' AND rule_value=?) OR (rule_type='device' AND rule_value=?)) AND status='active' ORDER BY rule_type='country' DESC LIMIT 1");
        $s->execute([$campaignId, $country, $device]);
        return $s->fetch() ?: null;
    }

    private static function getOfferPayoutRule(int $offerId, string $country, string $device, string $os): ?array {
        try {
            // Case-insensitive match: clicks store device/os lowercase, but admin entries may have any case.
            // UPPER() comparison handles both directions safely regardless of column collation.
            $s = db()->prepare("SELECT * FROM offer_payout_rules
                                WHERE offer_id=? AND status='active'
                                  AND (
                                    (rule_type='country' AND UPPER(rule_value)=UPPER(?))
                                    OR (rule_type='device' AND UPPER(rule_value)=UPPER(?))
                                    OR (rule_type='os' AND UPPER(rule_value)=UPPER(?))
                                  )
                                ORDER BY FIELD(rule_type,'country','device','os') LIMIT 1");
            $s->execute([$offerId, $country, $device, $os]);
            return $s->fetch() ?: null;
        } catch (Exception $e) {
            return null;
        }
    }

    private static function getAffiliatePayoutOverride(int $affiliateId, int $offerId): ?float {
        try {
            $s = db()->prepare("SELECT custom_payout FROM affiliate_payout_overrides WHERE affiliate_id=? AND offer_id=? LIMIT 1");
            $s->execute([$affiliateId, $offerId]);
            $val = $s->fetchColumn();
            return $val === false ? null : (float)$val;
        } catch (Exception $e) {
            return null;
        }
    }

    private static function checkAffiliateCaps(int $affiliateId): string {
        try {
            $s = db()->prepare("SELECT conversion_daily_cap, conversion_monthly_cap FROM users WHERE id=?");
            $s->execute([$affiliateId]);
            $caps = $s->fetch();
            if (!$caps) return 'ok';

            if ($caps['conversion_daily_cap']) {
                $s = db()->prepare("SELECT COUNT(*) FROM conversions WHERE affiliate_id=? AND DATE(created_at)=CURDATE() AND status NOT IN ('rejected','auto_hidden')");
                $s->execute([$affiliateId]);
                if ((int)$s->fetchColumn() >= $caps['conversion_daily_cap']) return 'blocked';
            }
            if ($caps['conversion_monthly_cap']) {
                $s = db()->prepare("SELECT COUNT(*) FROM conversions WHERE affiliate_id=? AND YEAR(created_at)=YEAR(NOW()) AND MONTH(created_at)=MONTH(NOW()) AND status NOT IN ('rejected','auto_hidden')");
                $s->execute([$affiliateId]);
                if ((int)$s->fetchColumn() >= $caps['conversion_monthly_cap']) return 'blocked';
            }
        } catch (Exception $e) {}
        return 'ok';
    }

    /**
     * Check if an offer or campaign has reached its click or conversion cap.
     */
    public static function isOfferCapReached(int $offerId, ?int $campaignId = null): bool {
        try {
            $s = db()->prepare("SELECT daily_cap, monthly_cap, global_cap, click_daily_cap FROM offers WHERE id=? LIMIT 1");
            $s->execute([$offerId]);
            $offerCaps = $s->fetch();
            if (!$offerCaps) return false;

            $campCaps = [];
            if ($campaignId) {
                $cs = db()->prepare("SELECT daily_cap, monthly_cap, global_cap FROM campaigns WHERE id=? LIMIT 1");
                $cs->execute([$campaignId]);
                $campCaps = $cs->fetch() ?: [];
            }

            $dailyCap      = !empty($campCaps['daily_cap'])   ? (int)$campCaps['daily_cap']   : (int)($offerCaps['daily_cap'] ?? 0);
            $monthlyCap    = !empty($campCaps['monthly_cap']) ? (int)$campCaps['monthly_cap'] : (int)($offerCaps['monthly_cap'] ?? 0);
            $globalCap     = !empty($campCaps['global_cap'])  ? (int)$campCaps['global_cap']  : (int)($offerCaps['global_cap'] ?? 0);
            $clickDailyCap = (int)($offerCaps['click_daily_cap'] ?? 0);

            if ($clickDailyCap > 0) {
                $q = db()->prepare("SELECT COUNT(*) FROM clicks WHERE offer_id=? AND DATE(created_at)=CURDATE()");
                $q->execute([$offerId]);
                if ((int)$q->fetchColumn() >= $clickDailyCap) return true;
            }
            if ($dailyCap > 0) {
                $q = $campaignId
                    ? db()->prepare("SELECT COUNT(*) FROM conversions WHERE campaign_id=? AND DATE(created_at)=CURDATE() AND status NOT IN ('rejected','auto_hidden')")
                    : db()->prepare("SELECT COUNT(*) FROM conversions WHERE offer_id=? AND DATE(created_at)=CURDATE() AND status NOT IN ('rejected','auto_hidden')");
                $q->execute([$campaignId ?: $offerId]);
                if ((int)$q->fetchColumn() >= $dailyCap) return true;
            }
            if ($monthlyCap > 0) {
                $q = $campaignId
                    ? db()->prepare("SELECT COUNT(*) FROM conversions WHERE campaign_id=? AND YEAR(created_at)=YEAR(NOW()) AND MONTH(created_at)=MONTH(NOW()) AND status NOT IN ('rejected','auto_hidden')")
                    : db()->prepare("SELECT COUNT(*) FROM conversions WHERE offer_id=? AND YEAR(created_at)=YEAR(NOW()) AND MONTH(created_at)=MONTH(NOW()) AND status NOT IN ('rejected','auto_hidden')");
                $q->execute([$campaignId ?: $offerId]);
                if ((int)$q->fetchColumn() >= $monthlyCap) return true;
            }
            if ($globalCap > 0) {
                $q = $campaignId
                    ? db()->prepare("SELECT COUNT(*) FROM conversions WHERE campaign_id=? AND status NOT IN ('rejected','auto_hidden')")
                    : db()->prepare("SELECT COUNT(*) FROM conversions WHERE offer_id=? AND status NOT IN ('rejected','auto_hidden')");
                $q->execute([$campaignId ?: $offerId]);
                if ((int)$q->fetchColumn() >= $globalCap) return true;
            }
        } catch (Exception $e) {}
        return false;
    }

    /**
     * Resolve failover offer or fallback URL when primary offer hits cap or mismatches geo/device.
     * Supports up to 3 recursive failover hops to prevent infinite loops.
     */
    public static function resolveFailover(array $campaign, array $geo, array $uaData, int $depth = 0): ?array {
        if ($depth >= 3) return null;

        $failoverOfferId = (int)($campaign['failover_offer_id'] ?? 0);
        $failoverUrl     = trim((string)($campaign['failover_url'] ?? ''));

        if ($failoverOfferId > 0) {
            try {
                $s = db()->prepare("SELECT * FROM offers WHERE id=? AND status='active' LIMIT 1");
                $s->execute([$failoverOfferId]);
                $backupOffer = $s->fetch();
                if ($backupOffer) {
                    // Verify geo/device & caps on backup offer
                    $geoOk = true;
                    if (!empty($backupOffer['geo_targets'])) {
                        $allowed = array_map('trim', explode(',', strtoupper($backupOffer['geo_targets'])));
                        if (!in_array(strtoupper($geo['country'] ?? ''), $allowed, true) && !in_array('ALL', $allowed, true)) {
                            $geoOk = false;
                        }
                    }
                    $devOk = true;
                    if (!empty($backupOffer['device_targets'])) {
                        $allowedDev = array_map('trim', explode(',', strtolower($backupOffer['device_targets'])));
                        if (!in_array(strtolower($uaData['device'] ?? ''), $allowedDev, true)) {
                            $devOk = false;
                        }
                    }
                    $capOk = !self::isOfferCapReached((int)$backupOffer['id'], null);

                    if ($geoOk && $devOk && $capOk) {
                        return ['type' => 'offer', 'offer' => $backupOffer];
                    }
                    // Try next hop if backup offer also failed
                    $nextHop = self::resolveFailover($backupOffer, $geo, $uaData, $depth + 1);
                    if ($nextHop) return $nextHop;
                }
            } catch (Exception $e) {}
        }

        if ($failoverUrl !== '') {
            return ['type' => 'url', 'url' => $failoverUrl];
        }

        $globalFallback = trim((string)setting('geo_fallback', ''));
        if ($globalFallback !== '') {
            return ['type' => 'url', 'url' => $globalFallback];
        }

        return null;
    }

    /**
     * Fetch 7-day EPC & CR performance metrics for a set of offer IDs.
     */
    private static function getSmartlinkOfferStats(array $offerIds, string $country = ''): array {
        $stats = [];
        if (empty($offerIds)) return $stats;
        try {
            $placeholders = implode(',', array_fill(0, count($offerIds), '?'));
            $sql = "SELECT o.id AS offer_id,
                        (SELECT COUNT(*) FROM clicks cl WHERE cl.offer_id=o.id AND cl.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) AS total_clicks,
                        (SELECT COUNT(*) FROM conversions cv WHERE cv.offer_id=o.id AND cv.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND cv.status NOT IN ('rejected','auto_hidden')) AS total_convs,
                        (SELECT COALESCE(SUM(COALESCE(NULLIF(cv.advertiser_payout,0), cv.payout)), 0) FROM conversions cv WHERE cv.offer_id=o.id AND cv.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND cv.status NOT IN ('rejected','auto_hidden')) AS total_rev
                    FROM offers o WHERE o.id IN ($placeholders)";
            $stmt = db()->prepare($sql);
            $stmt->execute(array_values($offerIds));
            foreach ($stmt->fetchAll() as $row) {
                $clicks = max(0, (int)$row['total_clicks']);
                $convs  = max(0, (int)$row['total_convs']);
                $rev    = (float)$row['total_rev'];
                $stats[(int)$row['offer_id']] = [
                    'clicks' => $clicks,
                    'convs'  => $convs,
                    'epc'    => $clicks > 0 ? ($rev / $clicks) : 0.0,
                    'cr'     => $clicks > 0 ? (($convs / $clicks) * 100.0) : 0.0,
                ];
            }
        } catch (Exception $e) {}
        return $stats;
    }

    /**
     * Select an offer from a smartlink candidate pool using the configured rotation algorithm.
     * Supports: epc_auto, cr_auto, weighted, round_robin, random, geo, device.
     */
    public static function selectSmartlinkOffer(array $offers, string $rotation, array $geo = [], array $uaData = [], array $stats = []): ?array {
        if (empty($offers)) return null;
        $offers = array_values($offers);
        if (count($offers) === 1) return $offers[0];

        $rot = strtolower(trim($rotation));

        if ($rot === 'epc_auto' || $rot === 'cr_auto') {
            $metricKey = ($rot === 'epc_auto') ? 'epc' : 'cr';
            // Exploration vs Exploitation (10% exploration for offers with < 50 clicks)
            $explorePool = [];
            $scored = [];
            foreach ($offers as $o) {
                $oid = (int)($o['offer_id'] ?? $o['id'] ?? 0);
                $st  = $stats[$oid] ?? ['clicks' => 0, 'epc' => 0.0, 'cr' => 0.0];
                if ($st['clicks'] < 50) {
                    $explorePool[] = $o;
                }
                $scored[] = ['offer' => $o, 'score' => (float)$st[$metricKey]];
            }

            // 10% chance to explore an under-tested offer so new offers can gather EPC/CR data
            if (!empty($explorePool) && mt_rand(1, 100) <= 10) {
                return $explorePool[array_rand($explorePool)];
            }

            // Sort descending by score (EPC or CR)
            usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);

            // If top offer has positive score, select weighted toward top performers (75% #1, 25% others)
            if ($scored[0]['score'] > 0) {
                if (count($scored) > 1 && mt_rand(1, 100) <= 25) {
                    return $scored[mt_rand(1, count($scored) - 1)]['offer'];
                }
                return $scored[0]['offer'];
            }
            // Fallback to weighted random if no conversions recorded yet
            return self::weightedRandom($offers);
        }

        if ($rot === 'random') {
            return $offers[array_rand($offers)];
        }

        if ($rot === 'round_robin') {
            static $rrCounter = 0;
            $idx = ((int)round(microtime(true) * 1000) + ($rrCounter++)) % count($offers);
            return $offers[$idx];
        }

        if ($rot === 'geo') {
            $country = strtoupper((string)($geo['country'] ?? ''));
            $exactGeo = [];
            foreach ($offers as $o) {
                if (!empty($o['geo_targets']) && stripos($o['geo_targets'], $country) !== false) {
                    $exactGeo[] = $o;
                }
            }
            return self::weightedRandom(!empty($exactGeo) ? $exactGeo : $offers);
        }

        if ($rot === 'device') {
            $dev = strtolower((string)($uaData['device'] ?? ''));
            $exactDev = [];
            foreach ($offers as $o) {
                if (!empty($o['device_targets']) && stripos($o['device_targets'], $dev) !== false) {
                    $exactDev[] = $o;
                }
            }
            return self::weightedRandom(!empty($exactDev) ? $exactDev : $offers);
        }

        // Default: weighted random
        return self::weightedRandom($offers);
    }

    public static function routeSmartlink(string $slug, array $params = []): ?string {
        $s = db()->prepare("SELECT sl.*, sl.affiliate_id FROM smartlinks sl WHERE sl.slug=? AND sl.status='active'");
        $s->execute([$slug]);
        $smartlink = $s->fetch();
        if (!$smartlink) return null;

        // Get offers for this smartlink
        // For custom affiliate smartlinks, require an active campaign for that affiliate.
        // For global smartlinks (affiliate_id IS NULL), allow all active offers assigned to the smartlink.
        if (!empty($smartlink['affiliate_id'])) {
            $s = db()->prepare("SELECT slo.*, o.tracking_url, o.geo_targets, o.device_targets, o.status as offer_status FROM smartlink_offers slo JOIN offers o ON slo.offer_id=o.id JOIN campaigns c ON c.offer_id=o.id AND c.affiliate_id=? WHERE slo.smartlink_id=? AND slo.status='active' AND o.status='active' AND c.status='active'");
            $s->execute([$smartlink['affiliate_id'], $smartlink['id']]);
        } else {
            $s = db()->prepare("SELECT slo.*, o.tracking_url, o.geo_targets, o.device_targets, o.status as offer_status FROM smartlink_offers slo JOIN offers o ON slo.offer_id=o.id WHERE slo.smartlink_id=? AND slo.status='active' AND o.status='active'");
            $s->execute([$smartlink['id']]);
        }
        $offers = $s->fetchAll();
        if (empty($offers)) {
            $fb = normalizeRedirectUrl($smartlink['fallback_url'] ?? '');
            return $fb !== '' ? $fb : null;
        }

        $ip = getClientIP();
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $uaData = parseUserAgent($ua);

        // Filter by geo/device & cap availability
        $geo = getGeoData($ip);
        $filtered = [];
        foreach ($offers as $offer) {
            if (!empty($offer['geo_filter'])) {
                $geos = json_decode($offer['geo_filter'], true) ?: [];
                if ($geos && !in_array($geo['country'], $geos)) continue;
            }
            if (!empty($offer['geo_targets'])) {
                $allowedGeos = array_map('trim', explode(',', strtoupper($offer['geo_targets'])));
                if (!empty($allowedGeos) && !in_array(strtoupper($geo['country']), $allowedGeos, true) && !in_array('ALL', $allowedGeos, true)) {
                    continue;
                }
            }
            if (!empty($offer['device_filter'])) {
                $devices = json_decode($offer['device_filter'], true) ?: [];
                if ($devices && !in_array($uaData['device'], $devices)) continue;
            }
            if (!empty($offer['device_targets'])) {
                $allowedDevs = array_map('trim', explode(',', strtolower($offer['device_targets'])));
                if (!empty($allowedDevs) && !in_array(strtolower($uaData['device']), $allowedDevs, true)) {
                    continue;
                }
            }
            // Skip offers that have hit their cap
            if (self::isOfferCapReached((int)$offer['offer_id'])) {
                continue;
            }
            $filtered[] = $offer;
        }

        if (empty($filtered)) {
            $fb = normalizeRedirectUrl($smartlink['fallback_url'] ?? '');
            if ($fb !== '') return $fb;
            $filtered = $offers;
        }

        $rotation = (string)($smartlink['rotation'] ?? 'weighted');
        $stats = [];
        if (in_array($rotation, ['epc_auto', 'cr_auto'], true)) {
            $stats = self::getSmartlinkOfferStats(array_column($filtered, 'offer_id'), $geo['country'] ?? '');
        }

        $selected = self::selectSmartlinkOffer($filtered, $rotation, $geo, $uaData, $stats);
        if (!$selected) return null;

        // Build tracking params
        $trackParams = array_merge($params, [
            'affiliate_id' => $smartlink['affiliate_id'],
            'offer_id' => $selected['offer_id'],
            'smartlink_id' => $smartlink['id'],
        ]);

        // Get or create campaign
        $s = db()->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=? AND status='active'");
        $s->execute([$selected['offer_id'], $smartlink['affiliate_id']]);
        $campaign = $s->fetch();
        if ($campaign) $trackParams['campaign_id'] = $campaign['id'];

        $clickResult = self::processClick($trackParams);

        // Build redirect URL
        $url = (string)($selected['tracking_url'] ?? '');
        $replacements = [
            '{click_id}'       => $clickResult['click_id'] ?? '',
            '{aff_id}'         => $smartlink['affiliate_id'] ?? '',
            '{affiliate_id}'   => $smartlink['affiliate_id'] ?? '',
            '{offer_id}'       => $selected['offer_id'] ?? '',
            '{traffic_source}' => urlencode($clickResult['traffic_source'] ?? 'Direct'),
            '{source}'         => urlencode($clickResult['traffic_source'] ?? 'Direct'),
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
        $url = normalizeRedirectUrl(strtr($url, $replacements));

        return $url !== '' ? $url : null;
    }

    private static function weightedRandom(array $offers): ?array {
        $total = array_sum(array_column($offers, 'weight'));
        if ($total <= 0) return $offers[0] ?? null;

        $rand = rand(1, $total);
        $current = 0;
        foreach ($offers as $offer) {
            $current += $offer['weight'];
            if ($rand <= $current) return $offer;
        }
        return $offers[0];
    }

    /**
     * Determine this server's own host names to detect self-referencing postback loops.
     * Returns an array of lowercase hostnames that belong to this server.
     */
    private static function getSelfHosts(): array {
        static $selfHosts = null;
        if ($selfHosts !== null) return $selfHosts;

        $selfHosts = [];

        // From HTTP_HOST
        if (!empty($_SERVER['HTTP_HOST'])) {
            $h = strtolower(explode(':', $_SERVER['HTTP_HOST'])[0]);
            if ($h) $selfHosts[] = $h;
        }

        // From SERVER_NAME
        if (!empty($_SERVER['SERVER_NAME'])) {
            $h = strtolower($_SERVER['SERVER_NAME']);
            if ($h && !in_array($h, $selfHosts)) $selfHosts[] = $h;
        }

        // From SITE_URL constant
        if (defined('SITE_URL') && SITE_URL !== '') {
            $parsed = parse_url(SITE_URL);
            $h = strtolower($parsed['host'] ?? '');
            if ($h && !in_array($h, $selfHosts)) $selfHosts[] = $h;
        }

        // From DB setting
        try {
            $siteUrl = setting('site_url', '');
            if ($siteUrl) {
                $parsed = parse_url($siteUrl);
                $h = strtolower($parsed['host'] ?? '');
                if ($h && !in_array($h, $selfHosts)) $selfHosts[] = $h;
            }
        } catch (Exception $e) {}

        return $selfHosts;
    }

    /**
     * Check if a URL points back at our own server's postback endpoint.
     * This prevents infinite postback loops when an affiliate misconfigures
     * their postback URL to point to our own /postback/ endpoint.
     */
    private static function isSelfReferencing(string $url): bool {
        $parsed = parse_url($url);
        $urlHost = strtolower($parsed['host'] ?? '');
        $urlPath = $parsed['path'] ?? '';

        if (!$urlHost) return false;

        // Check if the host matches any of our own hosts
        if (!in_array($urlHost, self::getSelfHosts())) return false;

        // Check if the path points to our postback endpoint
        $normalizedPath = rtrim($urlPath, '/');
        $selfPostbackPaths = ['/postback', '/postback/index.php'];
        foreach ($selfPostbackPaths as $selfPath) {
            if ($normalizedPath === $selfPath || strncmp($normalizedPath, $selfPath . '?', strlen($selfPath) + 1) === 0) {
                return true;
            }
        }

        return false;
    }

    private static function firePostbacks(int $convId, int $affiliateId, string $clickId, float $payout, array $click): void {
        // Get affiliate-specific and global postbacks
        $s = db()->prepare("SELECT * FROM postbacks WHERE (affiliate_id=? OR is_global=1) AND event IN ('conversion','both') AND status='active'");
        $s->execute([$affiliateId]);
        $postbacks = $s->fetchAll();

        // Look up conversion details for status / txn / revenue / goals
        $convStmt = db()->prepare("SELECT status, transaction_id, advertiser_payout, goal_id, goal_name, traffic_source FROM conversions WHERE id=?");
        $convStmt->execute([$convId]);
        $convRow = $convStmt->fetch() ?: [];

        // Affiliate-tracker click_id (the value the affiliate's network sent us when traffic arrived).
        // Fire it back on the postback so the affiliate's own dashboard can match the conversion.
        $affClickId = '';
        try { $affClickId = (string)($click['aff_click_id'] ?? ''); } catch (Exception $e) {}
        $outboundClickId = $affClickId !== '' ? $affClickId : $clickId;

        foreach ($postbacks as $pb) {
            $url = $pb['url'];
            $replacements = [
                '{click_id}'          => rawurlencode($outboundClickId),
                '{aff_click_id}'      => rawurlencode($outboundClickId),
                '{internal_click_id}' => rawurlencode($clickId),
                '{aff_id}'            => rawurlencode((string)$affiliateId),
                '{affiliate_id}'      => rawurlencode((string)$affiliateId),
                '{offer_id}'          => rawurlencode((string)($click['offer_id'] ?? '')),
                '{campaign_id}'       => rawurlencode((string)($click['campaign_id'] ?? '')),
                '{conversion_id}'     => rawurlencode((string)$convId),
                '{payout}'            => rawurlencode((string)$payout),
                '{revenue}'           => rawurlencode((string)($convRow['advertiser_payout'] ?? '')),
                '{status}'            => rawurlencode((string)($convRow['status'] ?? '')),
                '{transaction_id}'    => rawurlencode((string)($convRow['transaction_id'] ?? '')),
                '{sub1}'              => rawurlencode((string)($click['sub1'] ?? '')),
                '{sub2}'              => rawurlencode((string)($click['sub2'] ?? '')),
                '{sub3}'              => rawurlencode((string)($click['sub3'] ?? '')),
                '{sub4}'              => rawurlencode((string)($click['sub4'] ?? '')),
                '{sub5}'              => rawurlencode((string)($click['sub5'] ?? '')),
                '{country}'           => rawurlencode((string)($click['country'] ?? '')),
                '{device}'            => rawurlencode((string)($click['device'] ?? '')),
                '{traffic_source}'    => rawurlencode((string)($convRow['traffic_source'] ?? $click['traffic_source'] ?? '')),
                '{source}'            => rawurlencode((string)($convRow['traffic_source'] ?? $click['traffic_source'] ?? '')),
                '{referer}'           => rawurlencode((string)($click['referer'] ?? '')),
                '{goal}'              => rawurlencode((string)($convRow['goal_id'] ?? 'default')),
                '{goal_id}'           => rawurlencode((string)($convRow['goal_id'] ?? 'default')),
                '{goal_name}'         => rawurlencode((string)($convRow['goal_name'] ?? 'default')),
                '{event}'             => rawurlencode((string)($convRow['goal_id'] ?? 'default')),
            ];
            $url = strtr($url, $replacements);

            // ── Self-referencing loop guard ─────────────────────────────────
            // If the affiliate has (accidentally) configured their postback to point
            // back at our own /postback endpoint, firing it would cause an infinite
            // conversion loop. Detect this and log a clear error instead.
            if (self::isSelfReferencing($url)) {
                try {
                    $log = db()->prepare("INSERT INTO postback_logs (postback_id, conversion_id, url, response_code, response_body, status) VALUES (?,?,?,?,?,?)");
                    $log->execute([
                        $pb['id'],
                        $convId,
                        $url,
                        0,
                        'BLOCKED: Self-referencing postback loop detected. This postback URL points back to this server\'s own /postback endpoint. Please update the postback URL to your affiliate tracker\'s endpoint.',
                        'failed',
                    ]);
                } catch (Exception $e) {}
                error_log('[firePostbacks] Blocked self-referencing postback for conv ' . $convId . ', postback_id=' . $pb['id'] . ', url=' . $url);
                continue; // Skip this postback — do not fire it
            }

            $method = strtoupper(trim($pb['method'] ?? 'GET'));

            // Auto-fire with retry: up to 5 attempts before giving up.
            // A 0.5s delay is added between retries to avoid hammering a
            // momentarily slow tracker. A single postback_logs row is written
            // per postback summarising the outcome (success or "all retries
            // exhausted") — this keeps the logs/report easy to read.
            $maxAttempts  = 5;
            $isSuccess    = false;
            $lastCode     = 0;
            $lastResponse = '';
            $attemptsUsed = 0;

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $attemptsUsed = $attempt;
                $code     = 0;
                $response = '';
                try {
                    $ch = curl_init();
                    if ($method === 'POST') {
                        // For POST, split URL into base + query and send query string as POST body
                        $urlParts = parse_url($url);
                        $baseUrl  = ($urlParts['scheme'] ?? 'https') . '://' . ($urlParts['host'] ?? '')
                                  . (isset($urlParts['port']) ? ':' . $urlParts['port'] : '')
                                  . ($urlParts['path'] ?? '');
                        $postBody = $urlParts['query'] ?? '';
                        curl_setopt($ch, CURLOPT_URL, $baseUrl);
                        curl_setopt($ch, CURLOPT_POST, true);
                        curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
                    } else {
                        curl_setopt($ch, CURLOPT_URL, $url);
                    }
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
                    $response = curl_exec($ch);
                    if ($response === false) {
                        $response = 'CURL_ERROR: ' . curl_error($ch);
                    }
                    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                } catch (Exception $e) {
                    $response = 'EXCEPTION: ' . $e->getMessage();
                }

                $lastCode     = $code;
                $lastResponse = (string)$response;
                $isSuccess    = $code >= 200 && $code < 300;

                if ($isSuccess) break;

                // Brief backoff between retries; skip after the final attempt.
                if ($attempt < $maxAttempts) usleep(500000); // 0.5s
            }

            // Single summary log row per postback fire.
            $logBody = $isSuccess
                ? ($attemptsUsed === 1
                    ? $lastResponse
                    : "Succeeded on attempt {$attemptsUsed}/{$maxAttempts}. " . $lastResponse)
                : "ALL {$maxAttempts} RETRY ATTEMPTS FAILED — postback delivery exhausted. Last HTTP {$lastCode}: " . $lastResponse;

            try {
                $log = db()->prepare("INSERT INTO postback_logs (postback_id, conversion_id, url, response_code, response_body, status) VALUES (?,?,?,?,?,?)");
                $log->execute([$pb['id'], $convId, $url, $lastCode, substr($logBody, 0, 500), $isSuccess ? 'success' : 'failed']);
            } catch (Exception $e) {}

            if ($isSuccess) {
                try { db()->prepare("UPDATE conversions SET postback_fired=1, postback_fired_at=NOW() WHERE id=?")->execute([$convId]); } catch (Exception $e) {}
            } else {
                error_log("[firePostbacks] All {$maxAttempts} retry attempts failed for postback_id={$pb['id']} conv_id={$convId} url={$url}");
                try {
                    require_once __DIR__ . '/services/DeliveryQueueService.php';
                    (new DeliveryQueueService(db()))->enqueue('postback', $convId, $url, 'GET', [], null, 5, substr($lastResponse, 0, 500), $lastCode, 60);
                } catch (Throwable $qe) {}
            }
        }
    }

    /**
     * Re-fire all configured postbacks for a single conversion. Used by the
     * admin/affiliate "Refire" button when a postback failed or wasn't delivered.
     * Returns ['ok' => bool, 'fired' => int, 'success' => int, 'failed' => int, 'message' => string].
     */
    public static function refirePostbacks(int $convId): array {
        $convStmt = db()->prepare("SELECT * FROM conversions WHERE id=?");
        $convStmt->execute([$convId]);
        $conv = $convStmt->fetch();
        if (!$conv) return ['ok' => false, 'message' => 'Conversion not found', 'fired' => 0, 'success' => 0, 'failed' => 0];

        if ($conv['status'] === 'auto_hidden') {
            return ['ok' => false, 'message' => 'Auto-hidden conversions never fire postbacks', 'fired' => 0, 'success' => 0, 'failed' => 0];
        }

        $clickStmt = db()->prepare("SELECT * FROM clicks WHERE click_id=?");
        $clickStmt->execute([$conv['click_id']]);
        $click = $clickStmt->fetch();
        if (!$click) return ['ok' => false, 'message' => 'Original click not found', 'fired' => 0, 'success' => 0, 'failed' => 0];

        $affId   = (int)($click['affiliate_id'] ?? 0);
        $clickId = (string)$conv['click_id'];
        $payout  = (float)$conv['payout'];

        // Count log rows before / after to report success/failed counts.
        $before = (int)db()->query("SELECT COUNT(*) FROM postback_logs WHERE conversion_id=" . (int)$convId)->fetchColumn();
        self::firePostbacks($convId, $affId, $clickId, $payout, $click);
        $after = (int)db()->query("SELECT COUNT(*) FROM postback_logs WHERE conversion_id=" . (int)$convId)->fetchColumn();
        $fired = max(0, $after - $before);

        $successStmt = db()->prepare("SELECT COUNT(*) FROM postback_logs WHERE conversion_id=? AND status='success'");
        $successStmt->execute([$convId]);
        $successTotal = (int)$successStmt->fetchColumn();

        $latestStmt = db()->prepare("SELECT status FROM postback_logs WHERE conversion_id=? ORDER BY id DESC LIMIT ?");
        $latestStmt->bindValue(1, $convId, PDO::PARAM_INT);
        $latestStmt->bindValue(2, max(1, $fired), PDO::PARAM_INT);
        $latestStmt->execute();
        $latest = $latestStmt->fetchAll(PDO::FETCH_COLUMN);
        $successCount = count(array_filter($latest, fn($s) => $s === 'success'));
        $failedCount  = max(0, count($latest) - $successCount);

        return [
            'ok' => $fired > 0,
            'fired' => $fired,
            'success' => $successCount,
            'failed' => $failedCount,
            'total_success' => $successTotal,
            'message' => $fired === 0
                ? 'No postbacks configured for this affiliate'
                : ($failedCount === 0 ? 'Refire successful' : 'Some postbacks still failing'),
        ];
    }

    /**
     * Fire the advertiser's S2S postback URL that is stored on the offer.
     * Supports the same macro set used by affiliate postbacks plus
     * {revenue} and {advertiser_payout} for the advertiser-side amount.
     */
    private static function fireAdvertiserPostback(
        int    $convId,
        string $urlTemplate,
        string $clickId,
        float  $payout,
        string $status,
        string $txId,
        array  $click,
        array  $extra = []
    ): void {
        $revenue = !empty($extra['revenue']) ? (float)$extra['revenue'] : $payout;
        $trafficSource = (!empty($click['traffic_source']) && strtolower($click['traffic_source']) !== 'direct')
            ? $click['traffic_source']
            : self::detectTrafficSource($click['referer'] ?? null, $click, $click['smartlink_id'] ?? null, $click['user_agent'] ?? null);

        $goalVal = $extra['goal'] ?? $extra['goal_id'] ?? $extra['event'] ?? 'default';
        $goalNameVal = $extra['goal_name'] ?? $goalVal;

        $replacements = [
            '{click_id}'         => rawurlencode($clickId),
            '{aff_click_id}'     => rawurlencode((string)($click['aff_click_id'] ?? $clickId)),
            '{internal_click_id}'=> rawurlencode($clickId),
            '{conversion_id}'    => $convId,
            '{offer_id}'         => $click['offer_id'] ?? '',
            '{campaign_id}'      => $click['campaign_id'] ?? '',
            '{affiliate_id}'     => $click['affiliate_id'] ?? '',
            '{payout}'           => $payout,
            '{revenue}'          => $revenue,
            '{advertiser_payout}'=> $revenue,
            '{transaction_id}'   => rawurlencode($txId),
            '{status}'           => rawurlencode($status),
            '{traffic_source}'   => rawurlencode($trafficSource),
            '{source}'           => rawurlencode($trafficSource),
            '{referer}'          => rawurlencode((string)($click['referer'] ?? '')),
            '{goal}'             => rawurlencode((string)$goalVal),
            '{goal_id}'          => rawurlencode((string)$goalVal),
            '{goal_name}'        => rawurlencode((string)$goalNameVal),
            '{event}'            => rawurlencode((string)$goalVal),
            '{sub1}'             => rawurlencode((string)($click['sub1'] ?? '')),
            '{sub2}'             => rawurlencode((string)($click['sub2'] ?? '')),
            '{sub3}'             => rawurlencode((string)($click['sub3'] ?? '')),
            '{sub4}'             => rawurlencode((string)($click['sub4'] ?? '')),
            '{sub5}'             => rawurlencode((string)($click['sub5'] ?? '')),
            '{country}'          => rawurlencode((string)($click['country'] ?? '')),
            '{device}'           => rawurlencode((string)($click['device'] ?? '')),
            '{ip}'               => rawurlencode((string)($click['ip'] ?? '')),
        ];

        $url = strtr($urlTemplate, $replacements);

        $code     = 0;
        $response = '';
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT      => 'EdgeCash-Tracker/1.0',
            ]);
            $response = curl_exec($ch);
            $code     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($response === false) {
                $response = 'CURL_ERROR: ' . curl_error($ch);
            }
            curl_close($ch);
        } catch (Exception $e) {
            $response = 'EXCEPTION: ' . $e->getMessage();
        }

        $isSuccess = $code >= 200 && $code < 300;

        // Log to postback_logs with postback_id = NULL (distinguishes advertiser from affiliate logs)
        try {
            db()->prepare(
                "INSERT INTO postback_logs (postback_id, conversion_id, url, response_code, response_body, status) VALUES (NULL,?,?,?,?,?)"
            )->execute([
                $convId,
                $url,
                $code,
                substr((string)$response, 0, 500),
                $isSuccess ? 'success' : 'failed',
            ]);
        } catch (Exception $e) {}

        if ($isSuccess) {
            try {
                db()->prepare("UPDATE conversions SET postback_fired=1, postback_fired_at=NOW() WHERE id=?")
                     ->execute([$convId]);
            } catch (Exception $e) {}
        }
    }

    /**
     * Detect Traffic Source from Referer, parameters, User-Agent, or smartlink ID
     */
    public static function detectTrafficSource(?string $referer = null, array $params = [], $smartlinkId = null, ?string $userAgent = null): string {
        // Resolve User-Agent if not explicitly passed
        $ua = $userAgent ?: ($_SERVER['HTTP_USER_AGENT'] ?? '');

        // If $referer actually contains a user-agent string (some legacy calls passed $ua as first arg)
        if ($referer && (str_contains($referer, 'Mozilla/') || str_contains($referer, 'AppleWebKit/') || str_contains($referer, 'Dalvik/'))) {
            if (empty($ua)) $ua = $referer;
            $referer = null;
        }

        // 1. Explicit parameter check (URL params, click IDs, UTM tags)
        $src = trim((string)($params['traffic_source'] ?? $params['utm_source'] ?? $params['source'] ?? $params['src'] ?? $params['channel'] ?? $params['ref'] ?? $params['referrer'] ?? $_GET['traffic_source'] ?? $_GET['utm_source'] ?? $_GET['source'] ?? $_GET['src'] ?? $_GET['channel'] ?? $_GET['ref'] ?? $_GET['referrer'] ?? ''));

        // Check ad click IDs
        $hasFbclid  = !empty($params['fbclid']) || !empty($_GET['fbclid']);
        $hasIgshid  = !empty($params['igshid']) || !empty($_GET['igshid']);
        $hasGclid   = !empty($params['gclid'])  || !empty($_GET['gclid']) || !empty($params['gad_source']) || !empty($_GET['gad_source']) || !empty($params['gbraid']) || !empty($_GET['gbraid']) || !empty($params['wbraid']) || !empty($_GET['wbraid']);
        $hasTtclid  = !empty($params['ttclid']) || !empty($_GET['ttclid']);
        $hasTwclid  = !empty($params['twclid']) || !empty($_GET['twclid']);
        $hasMsclkid = !empty($params['msclkid'])|| !empty($_GET['msclkid']);
        $hasYclid   = !empty($params['yclid'])  || !empty($_GET['yclid']);
        $hasTgParam = !empty($params['tg_source']) || !empty($_GET['tg_source']) || !empty($params['tg_channel']) || !empty($_GET['tg_channel']);

        if ($hasFbclid) return 'Facebook';
        if ($hasIgshid) return 'Instagram';
        if ($hasGclid)  return 'Google';
        if ($hasTtclid) return 'TikTok';
        if ($hasTwclid) return 'Twitter / X';
        if ($hasMsclkid) return 'Bing';
        if ($hasYclid)  return 'Yandex';
        if ($hasTgParam) return 'Telegram';

        // Check if utm_medium indicates email
        $utmMedium = strtolower(trim((string)($params['utm_medium'] ?? $_GET['utm_medium'] ?? $params['medium'] ?? $_GET['medium'] ?? '')));
        $isEmailMedium = in_array($utmMedium, ['email', 'mail', 'newsletter', 'e-mail']);
        $hasEmailTracking = !empty($_GET['mc_cid']) || !empty($_GET['mc_eid']) || !empty($params['mc_cid']);

        if ($isEmailMedium || $hasEmailTracking) {
            if ($src !== '' && !in_array(strtolower($src), ['unknown', 'direct', 'email', 'mail', 'none'])) {
                $norm = self::normalizeTrafficSource($src);
                if ($norm !== 'Email' && str_starts_with(strtolower($norm), 'email')) {
                    return $norm;
                }
                return "Email (" . ucfirst($src) . ")";
            }
            return 'Email';
        }

        if ($src !== '' && strtolower($src) !== 'unknown' && strtolower($src) !== 'direct') {
            return self::normalizeTrafficSource($src);
        }

        // 2. Check Referer (HTTP, HTTPS, android-app://, mailto:)
        if (!empty($referer)) {
            $referer = trim($referer);

            // Check mailto:
            if (str_starts_with(strtolower($referer), 'mailto:')) {
                return 'Email';
            }

            // Check android-app:// schemes (very common on Android mobile devices)
            if (str_starts_with($referer, 'android-app://')) {
                $pkg = strtolower(parse_url($referer, PHP_URL_HOST) ?: substr($referer, 14));
                $pkg = explode('/', $pkg)[0];

                // Telegram
                if (str_contains($pkg, 'telegram') || $pkg === 'org.thunderdog.challegram') return 'Telegram';
                // Facebook / Messenger / Instagram
                if (str_contains($pkg, 'facebook.orca') || str_contains($pkg, 'facebook.mlite')) return 'Messenger';
                if (str_contains($pkg, 'facebook')) return 'Facebook';
                if (str_contains($pkg, 'instagram')) return 'Instagram';
                // WhatsApp
                if (str_contains($pkg, 'whatsapp')) return 'WhatsApp';
                // Email apps
                if (str_contains($pkg, 'android.gm') || str_contains($pkg, 'google.android.gm')) return 'Email (Gmail)';
                if (str_contains($pkg, 'microsoft.office.outlook') || str_contains($pkg, 'outlook')) return 'Email (Outlook)';
                if (str_contains($pkg, 'yahoo.mobile.client.android.mail')) return 'Email (Yahoo)';
                if (str_contains($pkg, 'thunderbird')) return 'Email (Thunderbird)';
                if (str_contains($pkg, 'protonmail')) return 'Email (ProtonMail)';
                if (str_contains($pkg, 'email') || str_contains($pkg, 'mail')) return 'Email';
                // Chatting / social
                if (str_contains($pkg, 'discord')) return 'Discord';
                if (str_contains($pkg, 'twitter')) return 'Twitter / X';
                if (str_contains($pkg, 'musically') || str_contains($pkg, 'trill') || str_contains($pkg, 'tiktok')) return 'TikTok';
                if (str_contains($pkg, 'skype')) return 'Skype';
                if (str_contains($pkg, 'viber')) return 'Viber';
                if (str_contains($pkg, 'snapchat')) return 'Snapchat';
                if (str_contains($pkg, 'tencent.mm') || str_contains($pkg, 'wechat')) return 'WeChat';
                if (str_contains($pkg, 'line')) return 'Line';
                if (str_contains($pkg, 'thoughtcrime.securesms')) return 'Signal';
                if (str_contains($pkg, 'slack')) return 'Slack';
                if (str_contains($pkg, 'teams')) return 'Teams';
                if (str_contains($pkg, 'reddit')) return 'Reddit';
                if (str_contains($pkg, 'linkedin')) return 'LinkedIn';
                if (str_contains($pkg, 'pinterest')) return 'Pinterest';
                if (str_contains($pkg, 'youtube')) return 'YouTube';
                if (str_contains($pkg, 'googlequicksearchbox') || str_contains($pkg, 'google')) return 'Google';
            }

            // Standard URL host extraction
            $host = '';
            if (str_starts_with($referer, 'http://') || str_starts_with($referer, 'https://')) {
                $host = strtolower((string)parse_url($referer, PHP_URL_HOST));
            } else {
                $host = strtolower((string)parse_url('http://' . $referer, PHP_URL_HOST));
            }

            if ($host !== '') {
                // Email / Webmail checking
                if (preg_match('/mail\.google\.com/i', $host)) return 'Email (Gmail)';
                if (preg_match('/(outlook\.live|outlook\.office|mail\.live|hotmail\.com)/i', $host)) return 'Email (Outlook)';
                if (preg_match('/mail\.yahoo/i', $host)) return 'Email (Yahoo)';
                if (preg_match('/(proton\.me|protonmail)/i', $host)) return 'Email (ProtonMail)';
                if (preg_match('/(mail\.zoho|zoho\.com\/mail)/i', $host)) return 'Email (Zoho)';
                if (preg_match('/(mail\.aol|aol\.com)/i', $host)) return 'Email (AOL)';
                if (preg_match('/(mail\.yandex|mail\.ru)/i', $host)) return 'Email (' . (str_contains($host, 'yandex') ? 'Yandex' : 'Mail.ru') . ')';
                if (preg_match('/(webmail|mail\.|email\.|roundcube|horde|zimbra)/i', $host)) {
                    $cleanHost = preg_replace('/^www\./i', '', $host);
                    return "Email ({$cleanHost})";
                }

                // Social & Chatting platforms
                if (preg_match('/(facebook|fb\.me|fb\.com)/i', $host)) return 'Facebook';
                if (preg_match('/(messenger|l\.messenger)/i', $host)) return 'Messenger';
                if (preg_match('/(instagram)/i', $host)) return 'Instagram';
                if (preg_match('/(t\.me|telegram)/i', $host)) return 'Telegram';
                if (preg_match('/(whatsapp|l\.wl\.co)/i', $host)) return 'WhatsApp';
                if (preg_match('/(discord|discordapp)/i', $host)) return 'Discord';
                if (preg_match('/(skype|web\.skype)/i', $host)) return 'Skype';
                if (preg_match('/(viber)/i', $host)) return 'Viber';
                if (preg_match('/(weixin|wechat)/i', $host)) return 'WeChat';
                if (preg_match('/(line\.me)/i', $host)) return 'Line';
                if (preg_match('/(signal\.org)/i', $host)) return 'Signal';
                if (preg_match('/(slack\.com)/i', $host)) return 'Slack';
                if (preg_match('/(teams\.microsoft\.com)/i', $host)) return 'Teams';
                if (preg_match('/(snapchat)/i', $host)) return 'Snapchat';

                if (preg_match('/(google|googlesyndication|googleadservices|doubleclick)/i', $host)) return 'Google';
                if (preg_match('/(tiktok|byteoversea)/i', $host)) return 'TikTok';
                if (preg_match('/(twitter|x\.com|t\.co)/i', $host)) return 'Twitter / X';
                if (preg_match('/(youtube|youtu\.be)/i', $host)) return 'YouTube';
                if (preg_match('/(pinterest|pin\.it)/i', $host)) return 'Pinterest';
                if (preg_match('/(linkedin|lnkd\.in)/i', $host)) return 'LinkedIn';
                if (preg_match('/(reddit|redd\.it)/i', $host)) return 'Reddit';
                if (preg_match('/(bing)/i', $host)) return 'Bing';
                if (preg_match('/(yahoo)/i', $host)) return 'Yahoo';
                if (preg_match('/(yandex)/i', $host)) return 'Yandex';
                if (preg_match('/(duckduckgo)/i', $host)) return 'DuckDuckGo';

                $cleanHost = preg_replace('/^www\./i', '', $host);
                if ($cleanHost !== '') {
                    return ucfirst($cleanHost);
                }
            }
        }

        // 3. Check User-Agent (In-App Browsers for Mobile / Chat apps)
        if (!empty($ua)) {
            // Facebook / Instagram / Messenger In-App Browser
            if (preg_match('/(FB_IAB|FBAN|FBAV|FB4A|FBIOS)/i', $ua)) {
                if (preg_match('/(Messenger|Orca)/i', $ua)) return 'Messenger';
                return 'Facebook';
            }
            if (preg_match('/Instagram/i', $ua)) return 'Instagram';
            // Telegram In-App Browser
            if (preg_match('/Telegram/i', $ua)) return 'Telegram';
            // WhatsApp In-App Browser
            if (preg_match('/WhatsApp/i', $ua)) return 'WhatsApp';
            // TikTok In-App Browser
            if (preg_match('/(TikTok|musical_ly|BytedanceWebview)/i', $ua)) return 'TikTok';
            // Twitter / X In-App Browser
            if (preg_match('/Twitter/i', $ua)) return 'Twitter / X';
            // Discord In-App
            if (preg_match('/Discord/i', $ua)) return 'Discord';
            // Skype / Viber
            if (preg_match('/Skype/i', $ua)) return 'Skype';
            if (preg_match('/Viber/i', $ua)) return 'Viber';
            // WeChat / Line / Snapchat / LinkedIn
            if (preg_match('/MicroMessenger/i', $ua)) return 'WeChat';
            if (preg_match('/Line\//i', $ua)) return 'Line';
            if (preg_match('/Snapchat/i', $ua)) return 'Snapchat';
            if (preg_match('/LinkedInApp/i', $ua)) return 'LinkedIn';
            if (preg_match('/Pinterest/i', $ua)) return 'Pinterest';
            if (preg_match('/Thunderbird/i', $ua)) return 'Email (Thunderbird)';
        }

        // 4. Sub1 / Sub2 / Sub3 check
        $sub1 = trim((string)($params['sub1'] ?? ''));
        $sub2 = trim((string)($params['sub2'] ?? ''));
        $sub3 = trim((string)($params['sub3'] ?? ''));
        foreach ([$sub1, $sub2, $sub3] as $s) {
            if ($s !== '') {
                $sLower = strtolower($s);
                if (in_array($sLower, ['fb', 'facebook'])) return 'Facebook';
                if (in_array($sLower, ['ig', 'instagram'])) return 'Instagram';
                if (in_array($sLower, ['tg', 'telegram'])) return 'Telegram';
                if (in_array($sLower, ['wa', 'whatsapp'])) return 'WhatsApp';
                if (in_array($sLower, ['messenger'])) return 'Messenger';
                if (in_array($sLower, ['discord'])) return 'Discord';
                if (in_array($sLower, ['skype'])) return 'Skype';
                if (in_array($sLower, ['viber'])) return 'Viber';
                if (in_array($sLower, ['email', 'mail', 'newsletter', 'em'])) return 'Email';
                if (in_array($sLower, ['gmail'])) return 'Email (Gmail)';
                if (in_array($sLower, ['outlook', 'hotmail'])) return 'Email (Outlook)';
                if (in_array($sLower, ['yahoo', 'yahoomail'])) return 'Email (Yahoo)';
                if (in_array($sLower, ['tt', 'tiktok'])) return 'TikTok';
                if (in_array($sLower, ['gg', 'google', 'adwords', 'gads'])) return 'Google';
                if (in_array($sLower, ['twitter', 'x'])) return 'Twitter / X';
                if (in_array($sLower, ['yt', 'youtube'])) return 'YouTube';
                if (in_array($sLower, ['snapchat', 'sc'])) return 'Snapchat';
                if (in_array($sLower, ['linkedin'])) return 'LinkedIn';
                if (in_array($sLower, ['pinterest'])) return 'Pinterest';
                if (in_array($sLower, ['reddit'])) return 'Reddit';
                if (in_array($sLower, ['bing'])) return 'Bing';
                if (in_array($sLower, ['smartlink', 'sl'])) return 'SmartLink';
                if (in_array($sLower, ['api'])) return 'API';
                if (in_array($sLower, ['direct'])) return 'Direct';

                // Prefixes e.g. fb_campaign, tg_channel, email_list
                if (str_starts_with($sLower, 'fb_') || str_starts_with($sLower, 'facebook_')) return 'Facebook';
                if (str_starts_with($sLower, 'tg_') || str_starts_with($sLower, 'telegram_')) return 'Telegram';
                if (str_starts_with($sLower, 'wa_') || str_starts_with($sLower, 'whatsapp_')) return 'WhatsApp';
                if (str_starts_with($sLower, 'email_') || str_starts_with($sLower, 'mail_')) return 'Email';
                if (str_starts_with($sLower, 'tt_') || str_starts_with($sLower, 'tiktok_')) return 'TikTok';
                if (str_starts_with($sLower, 'gg_') || str_starts_with($sLower, 'gads_')) return 'Google';
            }
        }

        // 5. SmartLink check
        if (!empty($smartlinkId) || !empty($params['smartlink_id'])) {
            return 'SmartLink';
        }

        // 6. API check
        if (!empty($params['is_api']) || (isset($_SERVER['REQUEST_URI']) && str_contains($_SERVER['REQUEST_URI'], '/api/'))) {
            return 'API';
        }

        // Default to Direct for direct traffic
        return 'Direct';
    }

    public static function normalizeTrafficSource(string $src): string {
        $s = strtolower(trim($src));
        if (in_array($s, ['facebook', 'fb'])) return 'Facebook';
        if (in_array($s, ['instagram', 'ig'])) return 'Instagram';
        if (in_array($s, ['telegram', 'tg'])) return 'Telegram';
        if (in_array($s, ['whatsapp', 'wa'])) return 'WhatsApp';
        if (in_array($s, ['messenger'])) return 'Messenger';
        if (in_array($s, ['discord'])) return 'Discord';
        if (in_array($s, ['skype'])) return 'Skype';
        if (in_array($s, ['viber'])) return 'Viber';
        if (in_array($s, ['wechat', 'weixin'])) return 'WeChat';
        if (in_array($s, ['line'])) return 'Line';
        if (in_array($s, ['signal'])) return 'Signal';
        if (in_array($s, ['email', 'mail', 'newsletter'])) return 'Email';
        if (in_array($s, ['gmail'])) return 'Email (Gmail)';
        if (in_array($s, ['outlook', 'hotmail'])) return 'Email (Outlook)';
        if (in_array($s, ['yahoo', 'yahoomail'])) return 'Email (Yahoo)';
        if (in_array($s, ['google', 'gg', 'adwords', 'gads'])) return 'Google';
        if (in_array($s, ['tiktok', 'tt'])) return 'TikTok';
        if (in_array($s, ['twitter', 'x', 'x.com'])) return 'Twitter / X';
        if (in_array($s, ['youtube', 'yt'])) return 'YouTube';
        if (in_array($s, ['pinterest', 'pin'])) return 'Pinterest';
        if (in_array($s, ['linkedin'])) return 'LinkedIn';
        if (in_array($s, ['reddit'])) return 'Reddit';
        if (in_array($s, ['snapchat', 'sc'])) return 'Snapchat';
        if (in_array($s, ['bing'])) return 'Bing';
        if (in_array($s, ['yandex'])) return 'Yandex';
        if (in_array($s, ['smartlink', 'sl'])) return 'SmartLink';
        if (in_array($s, ['api'])) return 'API';
        if (in_array($s, ['direct'])) return 'Direct';
        return ucfirst(trim($src));
    }

    /**
     * Intelligently and safely backfill traffic sources on clicks and conversions.
     * Controlled, idempotent, and executed once; never overwrites existing verified sources.
     */
    public static function backfillTrafficSources(): void {
        static $ranInRequest = false;
        if ($ranInRequest) return;
        $ranInRequest = true;

        try {
            // Check if already backfilled globally
            if (function_exists('setting') && setting('traffic_source_backfilled', '0') === '1') {
                return;
            }

            $db = db();
            // Safe, controlled, idempotent backfill: ONLY update rows where traffic_source IS NULL or empty string
            // NEVER overwrite any existing verified traffic source!

            // 1. Backfill clicks where traffic_source is empty
            $db->exec("UPDATE clicks SET traffic_source = 'Facebook' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%facebook%' OR referer LIKE '%fb.me%' OR referer LIKE '%fb.com%' OR referer LIKE '%com.facebook%' OR user_agent LIKE '%FB_IAB%' OR user_agent LIKE '%FBAN%' OR user_agent LIKE '%FBAV%' OR user_agent LIKE '%FB4A%' OR user_agent LIKE '%FBIOS%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Telegram' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%t.me%' OR referer LIKE '%telegram%' OR referer LIKE '%org.telegram%' OR user_agent LIKE '%Telegram%')");
            $db->exec("UPDATE clicks SET traffic_source = 'WhatsApp' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%whatsapp%' OR referer LIKE '%l.wl.co%' OR user_agent LIKE '%WhatsApp%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Email (Gmail)' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%mail.google.com%' OR referer LIKE '%com.google.android.gm%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Email (Outlook)' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%outlook%' OR referer LIKE '%mail.live.com%' OR referer LIKE '%com.microsoft.office.outlook%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Email (Yahoo)' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%mail.yahoo%' OR referer LIKE '%yahoo.mobile.client.android.mail%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Instagram' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%instagram%' OR user_agent LIKE '%Instagram%')");
            $db->exec("UPDATE clicks SET traffic_source = 'TikTok' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%tiktok%' OR referer LIKE '%musically%' OR user_agent LIKE '%TikTok%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Twitter / X' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%twitter%' OR referer LIKE '%x.com%' OR referer LIKE '%t.co%' OR user_agent LIKE '%Twitter%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Discord' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%discord%' OR user_agent LIKE '%Discord%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Skype' WHERE (traffic_source IS NULL OR traffic_source = '') AND (referer LIKE '%skype%' OR user_agent LIKE '%Skype%')");
            $db->exec("UPDATE clicks SET traffic_source = 'Direct' WHERE traffic_source IS NULL OR traffic_source = ''");

            // 2. Sync conversions from clicks ONLY where conversion traffic_source is empty
            $db->exec("UPDATE conversions c JOIN clicks cl ON c.click_id = cl.click_id SET c.traffic_source = cl.traffic_source WHERE (c.traffic_source IS NULL OR c.traffic_source = '') AND cl.traffic_source IS NOT NULL AND cl.traffic_source != ''");
            $db->exec("UPDATE conversions SET traffic_source = 'Direct' WHERE traffic_source IS NULL OR traffic_source = ''");

            // Mark completed in settings table so this NEVER executes again on subsequent requests
            try {
                $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('traffic_source_backfilled', '1') ON DUPLICATE KEY UPDATE setting_value='1'")->execute();
            } catch (Exception $e) {}
        } catch (Exception $e) {}
    }
}
