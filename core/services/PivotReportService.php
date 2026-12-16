<?php
/**
 * Enterprise Multi-Dimension Custom Pivot Report Builder.
 * Strictly whitelisted SQL dimensions (zero SQLi risk) supporting:
 *   offer, affiliate, country, device, sub1, sub2, traffic_source, date, hour
 * Computes Impressions, Clicks, CTR %, Conversions, CR %, Payout, Revenue, Profit, EPC, eCPM.
 */
class PivotReportService {

    public const ALLOWED_DIMENSIONS = [
        'offer'          => ['label' => 'Offer',          'expr' => "COALESCE(o.name, 'Offer #' || cl.offer_id)", 'mysql_expr' => "COALESCE(o.name, CONCAT('Offer #', cl.offer_id))"],
        'affiliate'      => ['label' => 'Affiliate',      'expr' => "COALESCE(u.username, 'Aff #' || cl.affiliate_id)", 'mysql_expr' => "COALESCE(u.username, CONCAT('Aff #', cl.affiliate_id))"],
        'country'        => ['label' => 'Country',        'expr' => "COALESCE(NULLIF(cl.country,''), 'Unknown')", 'mysql_expr' => "COALESCE(NULLIF(cl.country,''), 'Unknown')"],
        'device'         => ['label' => 'Device',         'expr' => "COALESCE(NULLIF(cl.device,''), 'Unknown')", 'mysql_expr' => "COALESCE(NULLIF(cl.device,''), 'Unknown')"],
        'sub1'           => ['label' => 'Sub1',           'expr' => "COALESCE(NULLIF(cl.sub1,''), '(empty)')", 'mysql_expr' => "COALESCE(NULLIF(cl.sub1,''), '(empty)')"],
        'sub2'           => ['label' => 'Sub2',           'expr' => "COALESCE(NULLIF(cl.sub2,''), '(empty)')", 'mysql_expr' => "COALESCE(NULLIF(cl.sub2,''), '(empty)')"],
        'traffic_source' => ['label' => 'Traffic Source', 'expr' => "COALESCE(NULLIF(cl.traffic_source,''), 'Direct')", 'mysql_expr' => "COALESCE(NULLIF(cl.traffic_source,''), 'Direct')"],
        'date'           => ['label' => 'Date',           'expr' => "substr(cl.created_at, 1, 10)", 'mysql_expr' => "DATE(cl.created_at)"],
        'hour'           => ['label' => 'Hour',           'expr' => "substr(cl.created_at, 12, 2)", 'mysql_expr' => "LPAD(HOUR(cl.created_at), 2, '0')"],
    ];

    private PDO $db;
    private bool $isSqlite;

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
        $this->isSqlite = ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
    }

    /**
     * Execute a multi-dimension pivot report for a date range.
     */
    public function run(array $dimensions, string $dateFrom, string $dateTo, int $limit = 200): array {
        $dims = array_values(array_unique(array_filter($dimensions, fn($d) => isset(self::ALLOWED_DIMENSIONS[$d]))));
        if (empty($dims)) $dims = ['offer'];
        $dims = array_slice($dims, 0, 4); // max 4 dimensions

        $selectParts = [];
        $groupParts  = [];
        foreach ($dims as $idx => $d) {
            $expr = $this->isSqlite ? self::ALLOWED_DIMENSIONS[$d]['expr'] : self::ALLOWED_DIMENSIONS[$d]['mysql_expr'];
            $alias = 'dim_' . $d;
            $selectParts[] = "{$expr} AS {$alias}";
            $groupParts[]  = $alias;
        }

        // Total impressions in period (by offer if offer dimension is included)
        $impByOffer = [];
        try {
            $ist = $this->db->prepare("SELECT offer_id, COUNT(*) AS cnt FROM impressions WHERE created_at >= ? AND created_at <= ? GROUP BY offer_id");
            $ist->execute([$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59']);
            foreach ($ist->fetchAll() as $ir) {
                $impByOffer[(int)$ir['offer_id']] = (int)$ir['cnt'];
            }
        } catch (Exception $e) {}

        $sql = "SELECT " . implode(', ', $selectParts) . ",
                       MAX(cl.offer_id) AS sample_offer_id,
                       COUNT(DISTINCT cl.id) AS clicks,
                       COUNT(DISTINCT cv.id) AS conversions,
                       COALESCE(SUM(cv.payout), 0) AS payout,
                       COALESCE(SUM(COALESCE(cv.advertiser_payout, cv.payout)), 0) AS revenue
                FROM clicks cl
                LEFT JOIN offers o ON o.id = cl.offer_id
                LEFT JOIN users u ON u.id = cl.affiliate_id
                LEFT JOIN conversions cv ON cv.click_id = cl.click_id AND cv.status = 'approved'
                WHERE cl.created_at >= ? AND cl.created_at <= ?
                GROUP BY " . implode(', ', $groupParts) . "
                ORDER BY revenue DESC, clicks DESC
                LIMIT " . max(1, min(500, $limit));

        $st = $this->db->prepare($sql);
        $st->execute([$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59']);
        $rows = $st->fetchAll();

        foreach ($rows as &$r) {
            $clicks = (int)$r['clicks'];
            $convs  = (int)$r['conversions'];
            $payout = round((float)$r['payout'], 4);
            $rev    = round((float)$r['revenue'], 4);
            $imps   = in_array('offer', $dims, true) ? ($impByOffer[(int)$r['sample_offer_id']] ?? 0) : 0;

            $r['impressions'] = $imps;
            $r['ctr']         = $imps > 0 ? round(($clicks / $imps) * 100, 2) : 0.0;
            $r['cr']          = $clicks > 0 ? round(($convs / $clicks) * 100, 2) : 0.0;
            $r['payout']      = $payout;
            $r['revenue']     = $rev;
            $r['profit']      = round($rev - $payout, 4);
            $r['epc']         = $clicks > 0 ? round($rev / $clicks, 4) : 0.0;
            $r['ecpm']        = $imps > 0 ? round(($rev / $imps) * 1000, 4) : 0.0;
        }
        unset($r);

        return ['dimensions' => $dims, 'rows' => $rows];
    }

    public function exportCsv(array $result): string {
        $dims = $result['dimensions'];
        $rows = $result['rows'];
        $fp = fopen('php://temp', 'r+');
        $headers = array_map(fn($d) => self::ALLOWED_DIMENSIONS[$d]['label'], $dims);
        array_push($headers, 'Impressions', 'Clicks', 'CTR %', 'Conversions', 'CR %', 'Payout', 'Revenue', 'Profit', 'EPC', 'eCPM');
        fputcsv($fp, $headers, ',', '"', '\\');
        foreach ($rows as $r) {
            $line = [];
            foreach ($dims as $d) $line[] = $r['dim_' . $d] ?? '';
            array_push($line, $r['impressions'], $r['clicks'], $r['ctr'], $r['conversions'], $r['cr'], $r['payout'], $r['revenue'], $r['profit'], $r['epc'], $r['ecpm']);
            fputcsv($fp, $line, ',', '"', '\\');
        }
        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }
}
