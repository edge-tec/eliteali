<?php
/**
 * FraudEngine — Unified Enterprise In-House Fraud Detection & Prevention Orchestrator.
 *
 * Pipeline (executes in < 5ms on cached/local lookups):
 *  1. Check master kill-switch & allowlist
 *  2. Run IpIntelligenceService (Proxy, VPN, Tor, Datacenter, ASN, Reputation, Geo Consistency)
 *  3. Run BotDetectionService (Headless, Selenium/Playwright/Puppeteer, Header Forensics, JS Telemetry)
 *  4. Run BehavioralFraudService (Click bursts, Duplicate floods, Fingerprint farm, Geo jump, Affiliate spike)
 *  5. Run RiskScoringEngine (Weighted 0–100 score with category caps & overlap dampening)
 *  6. Run FraudPolicyEngine (Allow / Flag / Restrict / Block + Scoped rules + Auto temp-ban)
 *  7. Persist full evidence event in `fraud_events` (NEVER silently discard blocked clicks!)
 *  8. Return backward-compatible payload for `track/index.php`, `track/direct.php`, and `Tracker::processClick()`
 */
require_once __DIR__ . '/../migrations/v20261203_01_advanced_fraud_engine.php';
require_once __DIR__ . '/FraudCache.php';
require_once __DIR__ . '/IpIntelligenceService.php';
require_once __DIR__ . '/BotDetectionService.php';
require_once __DIR__ . '/BehavioralFraudService.php';
require_once __DIR__ . '/RiskScoringEngine.php';
require_once __DIR__ . '/FraudPolicyEngine.php';

class FraudEngine
{
    private PDO $db;
    private IpIntelligenceService $ipIntel;
    private BotDetectionService $botDetect;
    private BehavioralFraudService $behavioral;
    private RiskScoringEngine $scorer;
    private FraudPolicyEngine $policy;

    public function __construct(?PDO $pdo = null, bool $allowExternalLookup = true)
    {
        $this->db = $pdo ?? db();
        try { run_migration_v20261203_01($this->db); } catch (Throwable $e) {}
        $this->ipIntel    = new IpIntelligenceService($this->db, $allowExternalLookup);
        $this->botDetect  = new BotDetectionService();
        $this->behavioral = new BehavioralFraudService($this->db);
        $this->scorer     = new RiskScoringEngine();
        $this->policy     = new FraudPolicyEngine($this->db);
    }

    /**
     * Evaluate an incoming affiliate click end-to-end.
     *
     * @param array $context [
     *   'ip'           => string,
     *   'user_agent'   => string,
     *   'headers'      => array ($_SERVER or custom headers),
     *   'geo'          => array (optional pre-fetched geo ['country','isp','asn']),
     *   'ua_data'      => array (optional parsed UA ['device','browser','os']),
     *   'affiliate_id' => ?int,
     *   'offer_id'     => ?int,
     *   'campaign_id'  => ?int,
     *   'click_id'     => ?string,
     *   'js_signals'   => array (optional client JS telemetry),
     *   'policy_cfg'   => array (optional policy overrides for testing),
     *   'behavior_cfg' => array (optional behavioral overrides for testing),
     *   'record_event' => bool  (default true),
     * ]
     * @return array
     */
    public function evaluateClick(array $context): array
    {
        $t0 = microtime(true);

        $ip          = trim((string)($context['ip'] ?? ''));
        $ua          = (string)($context['user_agent'] ?? '');
        $headers     = is_array($context['headers'] ?? null) ? $context['headers'] : ($_SERVER ?? []);
        $geoHint     = is_array($context['geo'] ?? null) ? $context['geo'] : [];
        $uaData      = is_array($context['ua_data'] ?? null) ? $context['ua_data'] : (function_exists('parseUserAgent') ? parseUserAgent($ua) : ['device' => null, 'browser' => null, 'os' => null]);
        $affId       = isset($context['affiliate_id']) && $context['affiliate_id'] !== '' ? (int)$context['affiliate_id'] : null;
        $offerId     = isset($context['offer_id']) && $context['offer_id'] !== '' ? (int)$context['offer_id'] : null;
        $campaignId  = isset($context['campaign_id']) && $context['campaign_id'] !== '' ? (int)$context['campaign_id'] : null;
        $clickId     = !empty($context['click_id']) ? (string)$context['click_id'] : null;
        $jsSignals   = is_array($context['js_signals'] ?? null) ? $context['js_signals'] : [];
        $policyCfg   = is_array($context['policy_cfg'] ?? null) ? $context['policy_cfg'] : [];
        $behaviorCfg = is_array($context['behavior_cfg'] ?? null) ? $context['behavior_cfg'] : [];
        $recordEvent = array_key_exists('record_event', $context) ? (bool)$context['record_event'] : true;

        // Master kill-switch
        if (!isset($policyCfg['force_enabled']) && function_exists('setting') && setting('fraud_enabled', '1') !== '1') {
            return $this->disabledResult();
        }

        // Module toggles (configurable from Admin Fraud Rules Management)
        $modIpIntel    = !function_exists('setting') || setting('fraud_mod_ip_intel', '1') === '1';
        $modBot        = !function_exists('setting') || setting('fraud_mod_bot', '1') === '1';
        $modBehavioral = !function_exists('setting') || setting('fraud_mod_behavioral', '1') === '1';

        // 1. IP Intelligence
        $ipRes = $modIpIntel
            ? $this->ipIntel->analyze($ip, $headers, $geoHint)
            : ['ip' => $ip, 'country' => $geoHint['country'] ?? null, 'asn' => null, 'isp' => $geoHint['isp'] ?? null, 'is_proxy' => false, 'is_vpn' => false, 'is_tor' => false, 'is_datacenter' => false, 'is_malicious' => false, 'reputation_score' => 0, 'signals' => [], 'evidence' => []];

        // 2. Bot Detection
        $botRes = $modBot
            ? $this->botDetect->analyze($ua, $headers, $ipRes, $jsSignals)
            : ['is_bot' => false, 'signals' => [], 'evidence' => [], 'fingerprint_hash' => hash('sha256', $ua)];

        // 3. Behavioral Fraud Analysis
        $behRes = $modBehavioral
            ? $this->behavioral->analyze([
                'ip'               => $ip,
                'fingerprint_hash' => $botRes['fingerprint_hash'] ?? '',
                'affiliate_id'     => $affId,
                'offer_id'         => $offerId,
                'country'          => $ipRes['country'] ?? ($geoHint['country'] ?? null),
            ], $behaviorCfg)
            : ['is_behavioral' => false, 'signals' => [], 'evidence' => [], 'metrics' => []];

        // 4. Merge all signals & evidence
        $allSignals  = array_values(array_unique(array_merge($ipRes['signals'] ?? [], $botRes['signals'] ?? [], $behRes['signals'] ?? [])));
        $allEvidence = array_merge($ipRes['evidence'] ?? [], $botRes['evidence'] ?? [], $behRes['evidence'] ?? []);

        // 5. Weighted Risk Scoring (0–100)
        $scoreRes = $this->scorer->score($allSignals);

        // 6. Automated Policy Decision
        $decision = $this->policy->decide($scoreRes, [
            'ip'            => $ip,
            'affiliate_id'  => $affId,
            'offer_id'      => $offerId,
            'asn'           => $ipRes['asn'] ?? '',
            'is_vpn'        => !empty($ipRes['is_vpn']),
            'is_tor'        => !empty($ipRes['is_tor']),
            'is_proxy'      => !empty($ipRes['is_proxy']),
            'is_datacenter' => !empty($ipRes['is_datacenter']),
            'is_malicious'  => !empty($ipRes['is_malicious']),
            'is_bot'        => !empty($botRes['is_bot']),
            'is_behavioral' => !empty($behRes['is_behavioral']),
            'signals'       => $allSignals,
        ], $policyCfg);

        $latencyMs = round((microtime(true) - $t0) * 1000, 2);

        // 7. Persist immutable fraud telemetry event (BOTH allowed and blocked clicks recorded!)
        $eventId = null;
        if ($recordEvent) {
            $eventId = $this->recordFraudEvent([
                'click_id'         => $clickId,
                'affiliate_id'     => $affId,
                'offer_id'         => $offerId,
                'campaign_id'      => $campaignId,
                'ip'               => $ip,
                'country'          => $ipRes['country'] ?? ($geoHint['country'] ?? null),
                'asn'              => $ipRes['asn'] ?? null,
                'isp'              => $ipRes['isp'] ?? ($geoHint['isp'] ?? null),
                'device'           => $uaData['device'] ?? null,
                'browser'          => $uaData['browser'] ?? null,
                'os'               => $uaData['os'] ?? null,
                'fingerprint_hash' => $botRes['fingerprint_hash'] ?? null,
                'risk_score'       => $scoreRes['score'],
                'risk_tier'        => $scoreRes['tier'],
                'action_taken'     => $decision['action'],
                'is_bot'           => !empty($botRes['is_bot']) ? 1 : 0,
                'is_vpn'           => !empty($ipRes['is_vpn']) ? 1 : 0,
                'is_proxy'         => !empty($ipRes['is_proxy']) ? 1 : 0,
                'is_tor'           => !empty($ipRes['is_tor']) ? 1 : 0,
                'is_datacenter'    => !empty($ipRes['is_datacenter']) ? 1 : 0,
                'is_behavioral'    => !empty($behRes['is_behavioral']) ? 1 : 0,
                'signals_json'     => json_encode($allSignals, JSON_UNESCAPED_SLASHES),
                'evidence_json'    => json_encode([
                    'breakdown'    => $scoreRes['breakdown'],
                    'evidence'     => $allEvidence,
                    'matched_rule' => $decision['matched_rule'],
                    'reason'       => $decision['reason'],
                ], JSON_UNESCAPED_SLASHES),
                'latency_ms'       => $latencyMs,
            ]);
        }

        // Backward-compatible result keys so existing Tracker::processClick() works seamlessly
        $isFraud = $decision['should_block'] || in_array($decision['action'], ['block', 'restrict'], true) || $scoreRes['score'] >= 60;

        return [
            // Legacy FraudDetector compatible fields
            'is_fraud'         => $isFraud,
            'is_detected'      => !empty($allSignals),
            'whitelisted'      => $decision['matched_rule'] === 'ip_allowlist',
            'disabled'         => false,
            'reasons'          => $allSignals,
            'reason_string'    => implode(', ', $allSignals),
            'fraud_score'      => $scoreRes['score'],

            // Enterprise Fraud Engine fields
            'event_id'         => $eventId,
            'risk_score'       => $scoreRes['score'],
            'risk_tier'        => $scoreRes['tier'],
            'tier_label'       => $scoreRes['tier_label'],
            'action'           => $decision['action'],
            'should_block'     => $decision['should_block'],
            'matched_rule'     => $decision['matched_rule'],
            'decision_reason'  => $decision['reason'],
            'auto_banned'      => $decision['auto_banned'],
            'fingerprint_hash' => $botRes['fingerprint_hash'] ?? null,
            'ip_intel'         => $ipRes,
            'bot_analysis'     => $botRes,
            'behavioral'       => $behRes,
            'scoring'          => $scoreRes,
            'evidence'         => $allEvidence,
            'latency_ms'       => $latencyMs,
        ];
    }

    /**
     * Link a generated Click ID back to the recorded fraud_events row after Tracker::processClick().
     */
    public function attachClickId(?int $eventId, string $clickId): void
    {
        if (!$eventId || $clickId === '') return;
        try {
            $this->db->prepare("UPDATE fraud_events SET click_id=? WHERE id=?")->execute([$clickId, $eventId]);
        } catch (Throwable $e) {}
    }

    /**
     * On-demand IP intelligence lookup for Admin Dashboard Inspector.
     */
    public function inspectIp(string $ip): array
    {
        $geo = function_exists('getGeoData') ? getGeoData($ip) : [];
        return $this->ipIntel->analyze($ip, [], $geo);
    }

    private function recordFraudEvent(array $row): ?int
    {
        try {
            $st = $this->db->prepare(
                "INSERT INTO fraud_events
                 (click_id, affiliate_id, offer_id, campaign_id, ip, country, asn, isp, device, browser, os, fingerprint_hash,
                  risk_score, risk_tier, action_taken, is_bot, is_vpn, is_proxy, is_tor, is_datacenter, is_behavioral,
                  signals_json, evidence_json, latency_ms, created_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
            $st->execute([
                $row['click_id'], $row['affiliate_id'], $row['offer_id'], $row['campaign_id'],
                $row['ip'], $row['country'], $row['asn'], $row['isp'], $row['device'], $row['browser'], $row['os'],
                $row['fingerprint_hash'], $row['risk_score'], $row['risk_tier'], $row['action_taken'],
                $row['is_bot'], $row['is_vpn'], $row['is_proxy'], $row['is_tor'], $row['is_datacenter'], $row['is_behavioral'],
                $row['signals_json'], $row['evidence_json'], $row['latency_ms'], date('Y-m-d H:i:s'),
            ]);
            return (int)$this->db->lastInsertId();
        } catch (Throwable $e) {
            return null;
        }
    }

    private function disabledResult(): array
    {
        return [
            'is_fraud' => false, 'is_detected' => false, 'whitelisted' => false, 'disabled' => true,
            'reasons' => [], 'reason_string' => '', 'fraud_score' => 0,
            'event_id' => null, 'risk_score' => 0, 'risk_tier' => 'trusted', 'tier_label' => 'Trusted Traffic',
            'action' => 'allow', 'should_block' => false, 'matched_rule' => 'disabled',
            'decision_reason' => 'Fraud engine disabled', 'auto_banned' => false,
            'fingerprint_hash' => null, 'ip_intel' => [], 'bot_analysis' => [], 'behavioral' => [],
            'scoring' => ['score' => 0, 'tier' => 'trusted', 'breakdown' => []], 'evidence' => [], 'latency_ms' => 0,
        ];
    }
}
