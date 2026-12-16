<?php
/**
 * RiskScoringEngine — Configurable Weighted Risk Scoring (0–100) with Category Caps & Overlap Dampening.
 *
 * Prevents false positives by:
 *  - Grouping signals into 4 independent categories with individual caps
 *  - Dampening overlapping signals (e.g. VPN + Datacenter overlap is dampened 50% so normal VPN users are not over-penalized)
 *  - Applying a multi-signal corroboration bonus ONLY when 2+ independent categories fire
 *  - Classifying every click into 5 transparent tiers with itemized score breakdown:
 *      0–19  : trusted     (Trusted Traffic)
 *      20–39 : low_risk    (Low Risk)
 *      40–59 : suspicious  (Suspicious Traffic)
 *      60–79 : high_risk   (High Risk)
 *      80–100: critical    (Critical Fraud Risk)
 */
class RiskScoringEngine
{
    public const DEFAULT_WEIGHTS = [
        // Category 1: Network & Anonymity
        'vpn_detected'                => ['category' => 'network',    'weight' => 30, 'label' => 'Commercial VPN detected'],
        'datacenter_ip'               => ['category' => 'network',    'weight' => 25, 'label' => 'Hosting / Datacenter IP'],
        'proxy_detected'              => ['category' => 'network',    'weight' => 35, 'label' => 'Proxy connection detected'],
        'socks_proxy_detected'        => ['category' => 'network',    'weight' => 40, 'label' => 'SOCKS4/SOCKS5 proxy detected'],
        'tor_exit_node'               => ['category' => 'network',    'weight' => 45, 'label' => 'Tor exit node detected'],
        'geo_inconsistency'           => ['category' => 'network',    'weight' => 18, 'label' => 'Geolocation header inconsistency'],

        // Category 2: Threat Intelligence & Reputation
        'active_ip_ban'               => ['category' => 'threat',     'weight' => 65, 'label' => 'Active IP blocklist ban'],
        'known_malicious_ip'          => ['category' => 'threat',     'weight' => 45, 'label' => 'Known malicious / abusive IP'],
        'suspicious_asn'              => ['category' => 'threat',     'weight' => 25, 'label' => 'Suspicious / threat-listed ASN'],

        // Category 3: Bot & Automation Detection
        'automation_framework'        => ['category' => 'automation', 'weight' => 50, 'label' => 'Selenium / Playwright / Puppeteer automation'],
        'js_webdriver_detected'       => ['category' => 'automation', 'weight' => 50, 'label' => 'JS WebDriver automation flag'],
        'headless_browser'            => ['category' => 'automation', 'weight' => 45, 'label' => 'Headless browser detected'],
        'known_bot_ua'                => ['category' => 'automation', 'weight' => 40, 'label' => 'Known bot / HTTP client User-Agent'],
        'empty_or_invalid_ua'         => ['category' => 'automation', 'weight' => 35, 'label' => 'Missing or malformed User-Agent'],
        'inconsistent_browser_signals'=> ['category' => 'automation', 'weight' => 30, 'label' => 'Conflicting browser / Sec-Ch-Ua signals'],
        'missing_browser_signals'     => ['category' => 'automation', 'weight' => 28, 'label' => 'Missing standard browser HTTP headers'],
        'suspicious_js_pattern'       => ['category' => 'automation', 'weight' => 25, 'label' => 'Suspicious JavaScript execution pattern'],
        'datacenter_automation'       => ['category' => 'automation', 'weight' => 20, 'label' => 'Datacenter-originated automation'],

        // Category 4: Behavioral Analysis
        'excessive_click_burst'       => ['category' => 'behavioral', 'weight' => 35, 'label' => 'Abnormal click frequency burst'],
        'fingerprint_farm'            => ['category' => 'behavioral', 'weight' => 35, 'label' => 'Repeated device fingerprint across IPs'],
        'geo_velocity_jump'           => ['category' => 'behavioral', 'weight' => 30, 'label' => 'Impossible geographic jump'],
        'repeated_ip_clicks'          => ['category' => 'behavioral', 'weight' => 20, 'label' => 'Repeated clicks from identical IP'],
        'affiliate_traffic_spike'     => ['category' => 'behavioral', 'weight' => 20, 'label' => 'Unnatural affiliate traffic spike'],
        'duplicate_offer_click'       => ['category' => 'behavioral', 'weight' => 15, 'label' => 'Duplicate click on same offer'],
    ];

    /** Per-category score ceilings to stop redundant signals in one bucket from over-scoring */
    private const CATEGORY_CAPS = [
        'network'    => 55,
        'threat'     => 65,
        'automation' => 70,
        'behavioral' => 55,
    ];

    /**
     * Compute weighted fraud score (0–100), risk tier, active category count, and itemized breakdown.
     *
     * @param string[] $signals
     * @param array    $weightOverrides Optional map of signal => weight
     * @return array
     */
    public function score(array $signals, array $weightOverrides = []): array
    {
        $uniqueSignals = array_values(array_unique($signals));
        $catTotals     = [];
        $breakdown     = [];

        // Overlap check: commercial VPNs almost always host on datacenter IPs
        $hasVpn = in_array('vpn_detected', $uniqueSignals, true);
        $hasTor = in_array('tor_exit_node', $uniqueSignals, true);
        $hasAutoFramework = in_array('automation_framework', $uniqueSignals, true) || in_array('headless_browser', $uniqueSignals, true);

        foreach ($uniqueSignals as $sig) {
            if (!isset(self::DEFAULT_WEIGHTS[$sig])) continue;
            $meta   = self::DEFAULT_WEIGHTS[$sig];
            $cat    = $meta['category'];
            $weight = isset($weightOverrides[$sig]) ? max(0, (int)$weightOverrides[$sig]) : $meta['weight'];

            // Overlap dampening to minimize false positives
            $dampened = false;
            if ($sig === 'datacenter_ip' && $hasVpn) {
                $weight   = (int)round($weight * 0.48); // VPN already implies datacenter egress
                $dampened = true;
            } elseif ($sig === 'proxy_detected' && $hasTor) {
                $weight   = (int)round($weight * 0.30); // Tor already accounts for anonymizing proxy
                $dampened = true;
            } elseif ($sig === 'missing_browser_signals' && $hasAutoFramework) {
                $weight   = (int)round($weight * 0.50);
                $dampened = true;
            }

            $catTotals[$cat] = ($catTotals[$cat] ?? 0) + $weight;
            $breakdown[] = [
                'signal'   => $sig,
                'category' => $cat,
                'label'    => $meta['label'],
                'weight'   => $weight,
                'dampened' => $dampened,
            ];
        }

        // Apply per-category caps
        $cappedSum = 0;
        $activeCategories = [];
        foreach ($catTotals as $cat => $sum) {
            $cap = self::CATEGORY_CAPS[$cat] ?? 50;
            $eff = min($cap, $sum);
            if ($eff > 0) {
                $activeCategories[] = $cat;
                $cappedSum += $eff;
            }
        }

        // Multi-signal corroboration bonus when >= 2 independent categories trigger
        $corroborationBonus = 0;
        $catCount = count($activeCategories);
        if ($catCount === 2) {
            $corroborationBonus = 12;
        } elseif ($catCount >= 3) {
            $corroborationBonus = 20;
        }

        $finalScore = min(100, max(0, $cappedSum + $corroborationBonus));
        $tier       = self::classifyTier($finalScore);

        return [
            'score'                => $finalScore,
            'tier'                 => $tier,
            'tier_label'           => self::tierLabel($tier),
            'active_categories'    => $activeCategories,
            'category_count'       => $catCount,
            'corroboration_bonus'  => $corroborationBonus,
            'breakdown'            => $breakdown,
        ];
    }

    public static function classifyTier(int $score): string
    {
        if ($score >= 80) return 'critical';
        if ($score >= 60) return 'high_risk';
        if ($score >= 40) return 'suspicious';
        if ($score >= 20) return 'low_risk';
        return 'trusted';
    }

    public static function tierLabel(string $tier): string
    {
        return [
            'trusted'    => 'Trusted Traffic',
            'low_risk'   => 'Low Risk',
            'suspicious' => 'Suspicious Traffic',
            'high_risk'  => 'High Risk',
            'critical'   => 'Critical Fraud Risk',
        ][$tier] ?? 'Unknown';
    }
}
