<?php
/**
 * FraudPolicyEngine — Automated Blocking, Filtering, Allowlist/Blocklist & Scope-Aware Rules Engine.
 *
 * Guarantees:
 *  - Allowlist (`ip_whitelist` + allow `fraud_rules`) always passes safely
 *  - Active IP bans & confirmed critical threats block immediately before advertiser redirect
 *  - Legitimate VPN/privacy users with NO secondary malicious/bot/behavioral signals are NEVER
 *    blindly blocked (protected by multi-signal enforcement unless admin explicitly overrides via rule)
 *  - Supports Global, Affiliate-specific, Offer-specific, and ASN-level rules
 *  - Supports automatic temporary IP bans for repeat critical offenders
 */
class FraudPolicyEngine
{
    private PDO $db;

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? db();
    }

    /**
     * Decide final enforcement action ('allow' | 'flag' | 'restrict' | 'block').
     *
     * @param array $scoreResult Output from RiskScoringEngine::score()
     * @param array $context     ['ip','affiliate_id','offer_id','asn','is_vpn','is_tor','is_proxy','is_bot','is_malicious','signals']
     * @param array $policyCfg   Optional config overrides
     * @return array ['action' => string, 'should_block' => bool, 'matched_rule' => ?string, 'auto_banned' => bool, 'reason' => string]
     */
    public function decide(array $scoreResult, array $context, array $policyCfg = []): array
    {
        $ip          = (string)($context['ip'] ?? '');
        $affId       = isset($context['affiliate_id']) ? (int)$context['affiliate_id'] : null;
        $offerId     = isset($context['offer_id']) ? (int)$context['offer_id'] : null;
        $asn         = strtoupper(trim((string)($context['asn'] ?? '')));
        $signals     = (array)($context['signals'] ?? []);
        $score       = (int)($scoreResult['score'] ?? 0);
        $catCount    = (int)($scoreResult['category_count'] ?? 0);

        $scoreOnly = isset($policyCfg['score_only_mode'])
            ? (bool)$policyCfg['score_only_mode']
            : (function_exists('setting') && setting('score_only_mode', '0') === '1');

        $blockThreshold    = (int)($policyCfg['block_threshold']    ?? (function_exists('setting') ? setting('fraud_block_threshold', '80') : 80));
        $restrictThreshold = (int)($policyCfg['restrict_threshold'] ?? (function_exists('setting') ? setting('fraud_restrict_threshold', '60') : 60));
        $flagThreshold     = (int)($policyCfg['flag_threshold']     ?? (function_exists('setting') ? setting('fraud_flag_threshold', '40') : 40));
        $highRiskAction    = (string)($policyCfg['high_risk_action'] ?? (function_exists('setting') ? setting('fraud_high_risk_action', 'restrict') : 'restrict'));
        $requireMultiSig   = isset($policyCfg['require_multi_signal'])
            ? (bool)$policyCfg['require_multi_signal']
            : (!function_exists('setting') || setting('fraud_require_multi_signal', '1') === '1');
        $autoTempBan       = isset($policyCfg['auto_temp_ban'])
            ? (bool)$policyCfg['auto_temp_ban']
            : (function_exists('setting') && setting('fraud_auto_temp_ban', '1') === '1');
        $tempBanMinutes    = max(5, (int)($policyCfg['temp_ban_minutes'] ?? (function_exists('setting') ? setting('fraud_temp_ban_minutes', '60') : 60)));

        // 1. Check active allowlist first (`ip_whitelist`)
        if ($this->isIpAllowlisted($ip)) {
            return [
                'action'       => 'allow',
                'should_block' => false,
                'matched_rule' => 'ip_allowlist',
                'auto_banned'  => false,
                'reason'       => 'IP is explicitly allowlisted',
            ];
        }

        // 2. Evaluate custom scoped rules (`fraud_rules`: allow / block / restrict / threshold_override)
        $rules = $this->loadMatchingRules($affId, $offerId, $asn);
        foreach ($rules as $rule) {
            $rType = (string)$rule['rule_type'];
            $rMin  = (int)$rule['min_score'];
            $rMulti = !empty($rule['require_multi_signal']);

            if ($rType === 'allow') {
                return [
                    'action'       => 'allow',
                    'should_block' => false,
                    'matched_rule' => 'rule#' . $rule['id'] . ':' . $rule['name'],
                    'auto_banned'  => false,
                    'reason'       => $rule['reason'] ?: ('Allowed by rule: ' . $rule['name']),
                ];
            }
            if ($rType === 'threshold_override' && $rMin > 0) {
                $blockThreshold = $rMin;
                $requireMultiSig = $rMulti;
                continue;
            }
            if ($score >= $rMin && (!$rMulti || $catCount >= 2 || in_array('active_ip_ban', $signals, true) || in_array('known_malicious_ip', $signals, true))) {
                $willBlock = ($rType === 'block') && !$scoreOnly;
                $autoBanned = false;
                if ($willBlock && !empty($rule['block_duration_minutes'])) {
                    $autoBanned = $this->applyTemporaryIpBan($ip, (int)$rule['block_duration_minutes'], 'Rule: ' . $rule['name']);
                }
                return [
                    'action'       => $scoreOnly ? 'flag' : $rType,
                    'should_block' => $willBlock,
                    'matched_rule' => 'rule#' . $rule['id'] . ':' . $rule['name'],
                    'auto_banned'  => $autoBanned,
                    'reason'       => $rule['reason'] ?: ('Matched rule: ' . $rule['name']),
                ];
            }
        }

        // 3. Confirmed Active IP Ban always blocks (unless score-only mode)
        if (in_array('active_ip_ban', $signals, true)) {
            return [
                'action'       => $scoreOnly ? 'flag' : 'block',
                'should_block' => !$scoreOnly,
                'matched_rule' => 'active_ip_ban',
                'auto_banned'  => false,
                'reason'       => 'IP is currently banned',
            ];
        }

        // 4. Legitimate VPN protection guard:
        // Never auto-block solely because a visitor uses a commercial VPN with no other malicious/bot/behavioral signals.
        $vpnOnlyTraffic = !empty($context['is_vpn'])
            && empty($context['is_bot'])
            && empty($context['is_tor'])
            && empty($context['is_malicious'])
            && empty($context['is_behavioral'])
            && $catCount <= 1;

        if ($vpnOnlyTraffic) {
            return [
                'action'       => $score >= $flagThreshold ? 'flag' : 'allow',
                'should_block' => false,
                'matched_rule' => 'vpn_privacy_protection',
                'auto_banned'  => false,
                'reason'       => 'Single-signal VPN traffic allowed & monitored (multi-signal policy)',
            ];
        }

        // 5. Tier-based Policy Evaluation
        $hasConfirmedThreat = in_array('known_malicious_ip', $signals, true)
            || in_array('automation_framework', $signals, true)
            || in_array('js_webdriver_detected', $signals, true)
            || in_array('headless_browser', $signals, true);

        if ($score >= $blockThreshold) {
            if ($requireMultiSig && $catCount < 2 && !$hasConfirmedThreat) {
                return [
                    'action'       => 'restrict',
                    'should_block' => false,
                    'matched_rule' => 'multi_signal_guard',
                    'auto_banned'  => false,
                    'reason'       => 'Critical score downgraded to restrict pending secondary corroborating signal',
                ];
            }
            $willBlock  = !$scoreOnly;
            $autoBanned = false;
            if ($willBlock && $autoTempBan && $score >= 85) {
                $autoBanned = $this->applyTemporaryIpBan($ip, $tempBanMinutes, "Auto-blocked critical fraud (score {$score})");
            }
            return [
                'action'       => $scoreOnly ? 'flag' : 'block',
                'should_block' => $willBlock,
                'matched_rule' => 'tier_critical_block',
                'auto_banned'  => $autoBanned,
                'reason'       => "Critical fraud risk score ({$score}/100)",
            ];
        }

        if ($score >= $restrictThreshold) {
            $willBlock = (!$scoreOnly && $highRiskAction === 'block' && ($catCount >= 2 || $hasConfirmedThreat));
            return [
                'action'       => $scoreOnly ? 'flag' : ($willBlock ? 'block' : 'restrict'),
                'should_block' => $willBlock,
                'matched_rule' => 'tier_high_risk',
                'auto_banned'  => false,
                'reason'       => "High risk traffic ({$score}/100)",
            ];
        }

        if ($score >= $flagThreshold) {
            return [
                'action'       => 'flag',
                'should_block' => false,
                'matched_rule' => 'tier_suspicious',
                'auto_banned'  => false,
                'reason'       => "Suspicious traffic flagged for monitoring ({$score}/100)",
            ];
        }

        return [
            'action'       => 'allow',
            'should_block' => false,
            'matched_rule' => null,
            'auto_banned'  => false,
            'reason'       => $score >= 20 ? 'Low-risk traffic allowed & monitored' : 'Trusted traffic',
        ];
    }

    private function isIpAllowlisted(string $ip): bool
    {
        if ($ip === '') return false;
        try {
            $st = $this->db->prepare("SELECT 1 FROM ip_whitelist WHERE ip=? AND status='active' LIMIT 1");
            $st->execute([$ip]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    private function loadMatchingRules(?int $affId, ?int $offerId, string $asn): array
    {
        try {
            $clauses = ["scope_type='global'"];
            $params  = [];
            if ($affId !== null && $affId > 0) {
                $clauses[] = "(scope_type='affiliate' AND scope_id=?)";
                $params[]  = $affId;
            }
            if ($offerId !== null && $offerId > 0) {
                $clauses[] = "(scope_type='offer' AND scope_id=?)";
                $params[]  = $offerId;
            }
            if ($asn !== '') {
                $clauses[] = "(scope_type='asn' AND UPPER(scope_value)=?)";
                $params[]  = strtoupper($asn);
            }
            $sql = "SELECT * FROM fraud_rules WHERE status='active' AND (" . implode(' OR ', $clauses) . ") ORDER BY priority ASC, id ASC";
            $st  = $this->db->prepare($sql);
            $st->execute($params);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }

    private function applyTemporaryIpBan(string $ip, int $minutes, string $reason): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        try {
            $expiresAt = date('Y-m-d H:i:s', time() + ($minutes * 60));
            $chk = $this->db->prepare("SELECT id FROM ip_bans WHERE ip=? LIMIT 1");
            $chk->execute([$ip]);
            if ($chk->fetchColumn()) {
                $this->db->prepare("UPDATE ip_bans SET reason=?, expires_at=? WHERE ip=?")->execute([substr($reason, 0, 250), $expiresAt, $ip]);
            } else {
                $this->db->prepare("INSERT INTO ip_bans (ip, reason, expires_at) VALUES (?,?,?)")->execute([$ip, substr($reason, 0, 250), $expiresAt]);
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
