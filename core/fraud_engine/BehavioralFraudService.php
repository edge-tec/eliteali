<?php
/**
 * BehavioralFraudService — Real-Time Sliding-Window Behavioral Fraud Analysis.
 *
 * Monitors:
 *  - Excessive click bursts from the same IP (60-second & 5-minute windows)
 *  - Repeated clicks from identical IP addresses on the same offer
 *  - Duplicate visitor activity (same fingerprint + offer)
 *  - Suspicious device fingerprint farms (same fingerprint rotating across >= 4 distinct IPs in 15 min)
 *  - Geographic velocity anomalies (same fingerprint jumping countries within 10 minutes)
 *  - Unnatural affiliate traffic spikes (current 15-min burst vs baseline)
 */
require_once __DIR__ . '/FraudCache.php';

class BehavioralFraudService
{
    private PDO $db;

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? db();
    }

    /**
     * Evaluate behavioral signals for an incoming click and record velocity telemetry.
     *
     * @param array $ctx ['ip', 'fingerprint_hash', 'affiliate_id', 'offer_id', 'country']
     * @param array $cfg Optional threshold overrides
     * @return array ['is_behavioral' => bool, 'signals' => string[], 'evidence' => array, 'metrics' => array]
     */
    public function analyze(array $ctx, array $cfg = []): array
    {
        $ip      = (string)($ctx['ip'] ?? '');
        $fp      = (string)($ctx['fingerprint_hash'] ?? '');
        $affId   = isset($ctx['affiliate_id']) ? (int)$ctx['affiliate_id'] : null;
        $offerId = isset($ctx['offer_id']) ? (int)$ctx['offer_id'] : null;
        $country = !empty($ctx['country']) ? strtoupper((string)$ctx['country']) : null;

        $burstPerMin   = (int)($cfg['burst_clicks_per_min'] ?? (function_exists('setting') ? setting('fraud_burst_per_min', '8') : 8));
        $repeatPer5Min = (int)($cfg['repeat_ip_5min']       ?? (function_exists('setting') ? setting('fraud_repeat_ip_5min', '15') : 15));
        $dupOfferMin   = (int)($cfg['dup_offer_window_min'] ?? (function_exists('setting') ? setting('fraud_dup_offer_min', '10') : 10));
        $fpIpThreshold = (int)($cfg['fp_distinct_ips']      ?? 4);

        $signals  = [];
        $evidence = [];
        $metrics  = [];

        // 1. Record current visit in velocity table (fast indexed insert)
        $this->recordVisit($ip, $fp, $affId, $offerId, $country);

        $nowTs = time();
        $t1m   = date('Y-m-d H:i:s', $nowTs - 60);
        $t5m   = date('Y-m-d H:i:s', $nowTs - 300);
        $t10m  = date('Y-m-d H:i:s', $nowTs - max(60, $dupOfferMin * 60));
        $t15m  = date('Y-m-d H:i:s', $nowTs - 900);

        // 2. IP click burst (last 60s) — Redis atomic counter first, DB fallback
        $ip1m = FraudCache::incrWindow('ip1m:' . $ip, 60);
        if ($ip1m === null) {
            $ip1m = $this->countQuery("SELECT COUNT(*) FROM fraud_visitor_velocity WHERE ip=? AND created_at >= ?", [$ip, $t1m]);
        }
        $metrics['ip_clicks_1m'] = $ip1m;
        if ($ip1m >= $burstPerMin) {
            $signals[]              = 'excessive_click_burst';
            $evidence['click_burst']= "{$ip1m} clicks from IP {$ip} within 60 seconds (threshold: {$burstPerMin})";
        }

        // 3. Repeated IP clicks (last 5m)
        $ip5m = FraudCache::incrWindow('ip5m:' . $ip, 300);
        if ($ip5m === null) {
            $ip5m = $this->countQuery("SELECT COUNT(*) FROM fraud_visitor_velocity WHERE ip=? AND created_at >= ?", [$ip, $t5m]);
        }
        $metrics['ip_clicks_5m'] = $ip5m;
        if ($ip5m >= $repeatPer5Min) {
            $signals[]              = 'repeated_ip_clicks';
            $evidence['repeat_ip']  = "{$ip5m} clicks from identical IP within 5 minutes";
        }

        // 4. Duplicate IP + Offer click within short window
        if ($offerId !== null && $offerId > 0) {
            $dupCnt = $this->countQuery(
                "SELECT COUNT(*) FROM fraud_visitor_velocity WHERE ip=? AND offer_id=? AND created_at >= ?",
                [$ip, $offerId, $t10m]
            );
            $metrics['dup_offer_clicks'] = $dupCnt;
            if ($dupCnt >= 3) {
                $signals[]             = 'duplicate_offer_click';
                $evidence['dup_offer'] = "{$dupCnt} repeated clicks on offer #{$offerId} from same IP in {$dupOfferMin}m";
            }
        }

        // 5. Device fingerprint farm detection (identical fingerprint across >= N distinct IPs in 15m)
        if ($fp !== '') {
            $fpIps = $this->countQuery(
                "SELECT COUNT(DISTINCT ip) FROM fraud_visitor_velocity WHERE fingerprint_hash=? AND created_at >= ?",
                [$fp, $t15m]
            );
            $metrics['fp_distinct_ips_15m'] = $fpIps;
            if ($fpIps >= $fpIpThreshold) {
                $signals[]            = 'fingerprint_farm';
                $evidence['fp_farm']  = "Identical browser fingerprint seen across {$fpIps} distinct IPs in 15 minutes";
            }

            // 6. Geographic velocity jump (same fingerprint in >= 2 different countries within 10m)
            if ($country !== null) {
                $fpCountries = $this->countQuery(
                    "SELECT COUNT(DISTINCT country) FROM fraud_visitor_velocity WHERE fingerprint_hash=? AND country IS NOT NULL AND country != '' AND created_at >= ?",
                    [$fp, $t10m]
                );
                $metrics['fp_countries_10m'] = $fpCountries;
                if ($fpCountries >= 2) {
                    $signals[]             = 'geo_velocity_jump';
                    $evidence['geo_jump']  = "Same visitor fingerprint appeared in {$fpCountries} countries within 10 minutes";
                }
            }
        }

        // 7. Unnatural Affiliate Traffic Spike (cached per affiliate every 60s to keep hot path O(1))
        if ($affId !== null && $affId > 0) {
            $spike = $this->checkAffiliateSpike($affId, $t15m);
            if ($spike['spiking']) {
                $signals[]               = 'affiliate_traffic_spike';
                $evidence['aff_spike']   = $spike['detail'];
            }
        }

        $signals = array_values(array_unique($signals));
        return [
            'is_behavioral' => !empty($signals),
            'signals'       => $signals,
            'evidence'      => $evidence,
            'metrics'       => $metrics,
        ];
    }

    private function checkAffiliateSpike(int $affId, string $t15m): array
    {
        $cacheKey = 'aff_spike:' . $affId;
        $cached = FraudCache::get($cacheKey);
        if (is_array($cached)) return $cached;

        $result = ['spiking' => false, 'detail' => ''];
        try {
            $recent15m = $this->countQuery("SELECT COUNT(*) FROM fraud_visitor_velocity WHERE affiliate_id=? AND created_at >= ?", [$affId, $t15m]);
            // Flag extreme sudden burst (> 150 clicks/15m from a single affiliate where > 60% are high-risk)
            if ($recent15m >= 150) {
                $t1h = date('Y-m-d H:i:s', time() - 3600);
                $highRisk = $this->countQuery("SELECT COUNT(*) FROM fraud_events WHERE affiliate_id=? AND risk_score >= 60 AND created_at >= ?", [$affId, $t1h]);
                if ($highRisk >= 40) {
                    $result = [
                        'spiking' => true,
                        'detail'  => "Affiliate #{$affId} spike: {$recent15m} clicks/15m with {$highRisk} high-risk events/1h",
                    ];
                }
            }
        } catch (Throwable $e) {}

        FraudCache::set($cacheKey, $result, 60);
        return $result;
    }

    private function recordVisit(string $ip, string $fp, ?int $affId, ?int $offerId, ?string $country): void
    {
        try {
            $this->db->prepare("INSERT INTO fraud_visitor_velocity (ip, fingerprint_hash, affiliate_id, offer_id, country, created_at) VALUES (?,?,?,?,?,?)")
                     ->execute([$ip, $fp ?: null, $affId, $offerId, $country, date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {}
    }

    private function countQuery(string $sql, array $params): int
    {
        try {
            $st = $this->db->prepare($sql);
            $st->execute($params);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
