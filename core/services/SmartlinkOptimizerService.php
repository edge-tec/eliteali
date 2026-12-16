<?php
/**
 * SmartlinkOptimizerService — Epsilon-Greedy Auto-EPC Traffic Weight Optimizer.
 *
 * Analyzes trailing N-day Clicks & Approved Advertiser Revenue per offer inside each
 * active Smartlink, automatically allocating higher routing weight to higher-EPC offers
 * while reserving a 15% exploration floor so newly added offers continue receiving test clicks.
 */
require_once __DIR__ . '/../migrations/v20261204_01_enterprise_pro_ultra.php';

class SmartlinkOptimizerService
{
    private PDO $db;

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? db();
        try { run_migration_v20261204_01($this->db); } catch (Throwable $e) {}
    }

    public function optimizeAll(int $lookbackDays = 7, int $minClicks = 25): array
    {
        $since = date('Y-m-d H:i:s', time() - max(1, $lookbackDays) * 86400);
        $updated = [];

        try {
            $sls = $this->db->query("SELECT id, name FROM smartlinks WHERE status='active'")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return ['ok' => false, 'updated' => 0, 'details' => []];
        }

        foreach ($sls as $sl) {
            $slId = (int)$sl['id'];
            try {
                $offers = $this->db->prepare("SELECT id, offer_id, weight FROM smartlink_offers WHERE smartlink_id=?");
                $offers->execute([$slId]);
                $rows = $offers->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { continue; }

            if (count($rows) < 2) continue;

            $perf = [];
            $totalClicks = 0;
            $epcSum = 0.0;

            foreach ($rows as $row) {
                $oid = (int)$row['offer_id'];
                $cStmt = $this->db->prepare("SELECT COUNT(*) FROM clicks WHERE offer_id=? AND created_at >= ?");
                $cStmt->execute([$oid, $since]);
                $clicks = (int)$cStmt->fetchColumn();

                $rStmt = $this->db->prepare("SELECT COALESCE(SUM(advertiser_payout),0) FROM conversions WHERE offer_id=? AND status='approved' AND created_at >= ?");
                $rStmt->execute([$oid, $since]);
                $rev = (float)$rStmt->fetchColumn();

                $epc = $clicks > 0 ? ($rev / $clicks) : 0.0;
                $totalClicks += $clicks;
                $epcSum += $epc;

                $perf[] = [
                    'row_id'     => (int)$row['id'],
                    'offer_id'   => $oid,
                    'old_weight' => max(1, (int)$row['weight']),
                    'clicks'     => $clicks,
                    'revenue'    => $rev,
                    'epc'        => $epc,
                ];
            }

            if ($totalClicks < $minClicks || $epcSum <= 0.0) continue;

            // Epsilon-Greedy allocation: 15% uniform exploration floor + 85% proportional to EPC
            $n = count($perf);
            $explorePerOffer = (int)max(5, round(15 / $n));
            $exploitPool     = max(10, 100 - ($explorePerOffer * $n));

            foreach ($perf as $p) {
                $newWeight = $explorePerOffer + (int)round(($p['epc'] / $epcSum) * $exploitPool);
                $newWeight = max(5, min(100, $newWeight));
                if ($newWeight !== $p['old_weight']) {
                    $this->db->prepare("UPDATE smartlink_offers SET weight=? WHERE id=?")->execute([$newWeight, $p['row_id']]);
                    $this->db->prepare(
                        "INSERT INTO smartlink_epc_history (smartlink_id, offer_id, clicks_window, revenue_window, epc, old_weight, new_weight, created_at)
                         VALUES (?,?,?,?,?,?,?,?)"
                    )->execute([$slId, $p['offer_id'], $p['clicks'], $p['revenue'], round($p['epc'], 6), $p['old_weight'], $newWeight, date('Y-m-d H:i:s')]);
                    $updated[] = [
                        'smartlink_id' => $slId,
                        'offer_id'     => $p['offer_id'],
                        'epc'          => round($p['epc'], 4),
                        'old_weight'   => $p['old_weight'],
                        'new_weight'   => $newWeight,
                    ];
                }
            }
        }

        return ['ok' => true, 'updated' => count($updated), 'details' => $updated];
    }
}
