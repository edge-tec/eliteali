<?php
/**
 * Enterprise Dynamic / Volume-Based Payout Tiers & A/B Split-Test Landing Page Selector.
 */
class PayoutTierService {

    private PDO $db;

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
    }

    /**
     * Create a dynamic payout tier (e.g. >= 100 monthly conversions -> $15.00 payout).
     */
    public function addTier(int $offerId, ?int $affiliateId, int $minConversions, float $payoutAmount, string $periodType = 'monthly'): int {
        if ($offerId <= 0 || $minConversions < 1 || $payoutAmount <= 0) {
            throw new InvalidArgumentException('Valid offer_id, min_conversions (>=1), and payout_amount (>0) required.');
        }
        $period = in_array($periodType, ['daily', 'monthly', 'lifetime'], true) ? $periodType : 'monthly';
        $st = $this->db->prepare(
            "INSERT INTO payout_tiers (offer_id, affiliate_id, min_conversions, payout_amount, period_type, status)
             VALUES (?,?,?,?,?,'active')"
        );
        $st->execute([$offerId, $affiliateId ?: null, $minConversions, round($payoutAmount, 4), $period]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Resolve the highest matching dynamic payout tier for an affiliate on an offer.
     * Priority: Affiliate-specific tier > Global offer tier, highest min_conversions reached.
     * Returns ['matched' => bool, 'payout' => ?float, 'tier' => ?array, 'conv_count' => int]
     */
    public function resolveTieredPayout(int $offerId, int $affiliateId): array {
        if ($offerId <= 0 || $affiliateId <= 0) {
            return ['matched' => false, 'payout' => null, 'tier' => null, 'conv_count' => 0];
        }
        try {
            $st = $this->db->prepare(
                "SELECT * FROM payout_tiers
                 WHERE offer_id=? AND status='active' AND (affiliate_id=? OR affiliate_id IS NULL)
                 ORDER BY (affiliate_id IS NOT NULL) DESC, min_conversions DESC"
            );
            $st->execute([$offerId, $affiliateId]);
            $tiers = $st->fetchAll();
        } catch (Exception $e) {
            return ['matched' => false, 'payout' => null, 'tier' => null, 'conv_count' => 0];
        }
        if (empty($tiers)) {
            return ['matched' => false, 'payout' => null, 'tier' => null, 'conv_count' => 0];
        }

        $counts = [];
        foreach ($tiers as $tier) {
            $period = (string)$tier['period_type'];
            if (!isset($counts[$period])) {
                $counts[$period] = $this->countApprovedConversions($offerId, $affiliateId, $period);
            }
            // Include the incoming conversion (+1) when evaluating threshold
            if (($counts[$period] + 1) >= (int)$tier['min_conversions']) {
                return [
                    'matched'    => true,
                    'payout'     => round((float)$tier['payout_amount'], 4),
                    'tier'       => $tier,
                    'conv_count' => $counts[$period] + 1,
                ];
            }
        }
        return ['matched' => false, 'payout' => null, 'tier' => null, 'conv_count' => 0];
    }

    private function countApprovedConversions(int $offerId, int $affiliateId, string $period): int {
        $whereDate = '';
        $params = [$offerId, $affiliateId];
        if ($period === 'daily') {
            $whereDate = " AND created_at >= ?";
            $params[] = date('Y-m-d 00:00:00');
        } elseif ($period === 'monthly') {
            $whereDate = " AND created_at >= ?";
            $params[] = date('Y-m-01 00:00:00');
        }
        $st = $this->db->prepare("SELECT COUNT(*) FROM conversions WHERE offer_id=? AND affiliate_id=? AND status='approved'{$whereDate}");
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    /**
     * Weighted A/B Split-Testing Landing Page Selector.
     * Selects a landing page proportionally to its `weight` column (e.g. 70/30 or 50/50).
     */
    public function selectWeightedLandingPage(int $offerId, ?int $deterministicRoll = null): ?array {
        try {
            $st = $this->db->prepare("SELECT id, name, url, is_default, COALESCE(weight, 100) AS weight FROM offer_landing_pages WHERE offer_id=? ORDER BY sort_order ASC, id ASC");
            $st->execute([$offerId]);
            $pages = $st->fetchAll();
        } catch (Exception $e) {
            return null;
        }
        if (empty($pages)) return null;
        if (count($pages) === 1) return $pages[0];

        $totalWeight = 0;
        foreach ($pages as $p) {
            $totalWeight += max(1, (int)$p['weight']);
        }
        $roll = $deterministicRoll !== null
            ? max(1, min($totalWeight, $deterministicRoll))
            : random_int(1, $totalWeight);

        $acc = 0;
        foreach ($pages as $p) {
            $acc += max(1, (int)$p['weight']);
            if ($roll <= $acc) {
                return $p;
            }
        }
        return $pages[0];
    }
}
