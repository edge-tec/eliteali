<?php
$db   = db();
$mgId = (int)$user['id'];
$canViewConvs = managerHasPerm($user, 'view_conversions');

$affStmt = $db->prepare("SELECT id, username FROM users WHERE manager_id=? AND role='affiliate' ORDER BY username");
$affStmt->execute([$mgId]);
$myAffs   = $affStmt->fetchAll();
$myAffIds = array_map('intval', array_column($myAffs, 'id'));

$dimensions = [
    'date'           => ['label' => 'Date',           'click_expr' => 'DATE(cl.created_at)',        'conv_expr' => 'DATE(c.created_at)'],
    'affiliate'      => ['label' => 'Affiliate',      'click_expr' => 'u.username',                 'conv_expr' => 'u.username'],
    'offer'          => ['label' => 'Offer',          'click_expr' => 'o.name',                     'conv_expr' => 'o.name'],
    'country'        => ['label' => 'Country',        'click_expr' => "COALESCE(NULLIF(cl.country,''),'Unknown')",        'conv_expr' => "COALESCE(NULLIF(c.country,''),'Unknown')"],
    'device'         => ['label' => 'Device',         'click_expr' => "COALESCE(NULLIF(cl.device,''),'Unknown')",         'conv_expr' => "COALESCE(NULLIF(c.device,''),'Unknown')"],
    'os'             => ['label' => 'OS',             'click_expr' => "COALESCE(NULLIF(cl.os,''),'Unknown')",             'conv_expr' => "COALESCE(NULLIF(cl.os,''),'Unknown')"],
    'traffic_source' => ['label' => 'Traffic Source', 'click_expr' => "COALESCE(NULLIF(cl.traffic_source,''),'Unknown')", 'conv_expr' => "COALESCE(NULLIF(c.traffic_source,''),'Unknown')"],
    'sub1'           => ['label' => 'Sub1',           'click_expr' => "COALESCE(NULLIF(cl.sub1,''),'(none)')",            'conv_expr' => "COALESCE(NULLIF(c.sub1,''),'(none)')"],
];

$groupBy  = $_GET['group_by'] ?? 'date';
if (!isset($dimensions[$groupBy])) $groupBy = 'date';
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-13 days'));
$dateTo   = $_GET['to']   ?? date('Y-m-d');
$affFilter   = (int)($_GET['affiliate_id'] ?? 0);
$offerFilter = (int)($_GET['offer_id'] ?? 0);

$scopeAffIds = $myAffIds;
if ($affFilter > 0 && in_array($affFilter, $myAffIds, true)) {
    $scopeAffIds = [$affFilter];
}

$allOffers = $db->query("SELECT id, name FROM offers WHERE status='active' ORDER BY name")->fetchAll();

$rows = [];
$totals = ['clicks' => 0, 'unique_clicks' => 0, 'convs' => 0, 'payout' => 0.0, 'revenue' => 0.0, 'profit' => 0.0];

if (!empty($scopeAffIds)) {
    $ph = implode(',', array_fill(0, count($scopeAffIds), '?'));
    $dimClick = $dimensions[$groupBy]['click_expr'];
    $dimConv  = $dimensions[$groupBy]['conv_expr'];

    // 1. Clicks aggregated by dimension
    $clWhere  = ["cl.affiliate_id IN ($ph)", "cl.created_at >= ?", "cl.created_at <= ?"];
    $clParams = array_merge($scopeAffIds, [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59']);
    if ($offerFilter > 0) { $clWhere[] = "cl.offer_id = ?"; $clParams[] = $offerFilter; }

    $clSql = "SELECT {$dimClick} AS dim_key, COUNT(*) AS clicks, SUM(CASE WHEN cl.is_unique=1 THEN 1 ELSE 0 END) AS unique_clicks
              FROM clicks cl
              LEFT JOIN users u ON u.id = cl.affiliate_id
              LEFT JOIN offers o ON o.id = cl.offer_id
              WHERE " . implode(' AND ', $clWhere) . "
              GROUP BY dim_key";
    $stCl = $db->prepare($clSql);
    $stCl->execute($clParams);
    foreach ($stCl->fetchAll() as $r) {
        $k = (string)($r['dim_key'] ?? 'Unknown');
        $rows[$k] = [
            'dim'           => $k,
            'clicks'        => (int)$r['clicks'],
            'unique_clicks' => (int)$r['unique_clicks'],
            'convs'         => 0,
            'payout'        => 0.0,
            'revenue'       => 0.0,
            'profit'        => 0.0,
        ];
    }

    // 2. Conversions aggregated by dimension (if permitted)
    if ($canViewConvs) {
        $cvWhere  = ["c.affiliate_id IN ($ph)", "c.status='approved'", "c.created_at >= ?", "c.created_at <= ?"];
        $cvParams = array_merge($scopeAffIds, [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59']);
        if ($offerFilter > 0) { $cvWhere[] = "c.offer_id = ?"; $cvParams[] = $offerFilter; }

        $cvSql = "SELECT {$dimConv} AS dim_key, COUNT(*) AS convs, COALESCE(SUM(c.payout),0) AS payout, COALESCE(SUM(c.advertiser_payout),0) AS revenue
                  FROM conversions c
                  LEFT JOIN clicks cl ON cl.click_id = c.click_id
                  LEFT JOIN users u ON u.id = c.affiliate_id
                  LEFT JOIN offers o ON o.id = c.offer_id
                  WHERE " . implode(' AND ', $cvWhere) . "
                  GROUP BY dim_key";
        $stCv = $db->prepare($cvSql);
        $stCv->execute($cvParams);
        foreach ($stCv->fetchAll() as $r) {
            $k = (string)($r['dim_key'] ?? 'Unknown');
            if (!isset($rows[$k])) {
                $rows[$k] = ['dim' => $k, 'clicks' => 0, 'unique_clicks' => 0, 'convs' => 0, 'payout' => 0.0, 'revenue' => 0.0, 'profit' => 0.0];
            }
            $rows[$k]['convs']   = (int)$r['convs'];
            $rows[$k]['payout']  = (float)$r['payout'];
            $rows[$k]['revenue'] = (float)$r['revenue'];
            $rows[$k]['profit']  = (float)$r['revenue'] - (float)$r['payout'];
        }
    }

    // Sort: by date desc if date, else by revenue/clicks desc
    if ($groupBy === 'date') {
        krsort($rows);
    } else {
        uasort($rows, function ($a, $b) {
            if ($b['revenue'] != $a['revenue']) return $b['revenue'] <=> $a['revenue'];
            return $b['clicks'] <=> $a['clicks'];
        });
    }

    foreach ($rows as $r) {
        $totals['clicks']        += $r['clicks'];
        $totals['unique_clicks'] += $r['unique_clicks'];
        $totals['convs']         += $r['convs'];
        $totals['payout']        += $r['payout'];
        $totals['revenue']       += $r['revenue'];
        $totals['profit']        += $r['profit'];
    }
}

// CSV Export
if (($_GET['export'] ?? '') === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="manager_pivot_' . $groupBy . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    $header = [$dimensions[$groupBy]['label'], 'Clicks', 'Unique Clicks'];
    if ($canViewConvs) {
        $header = array_merge($header, ['Conversions', 'CR %', 'Affiliate Payout', 'Advertiser Revenue', 'Net Profit', 'Margin %', 'EPC']);
    }
    fputcsv($out, $header, ',', '"', '\\');
    foreach ($rows as $r) {
        $line = [$r['dim'], $r['clicks'], $r['unique_clicks']];
        if ($canViewConvs) {
            $cr     = $r['clicks'] > 0 ? round($r['convs'] / $r['clicks'] * 100, 2) : 0;
            $margin = $r['revenue'] > 0 ? round($r['profit'] / $r['revenue'] * 100, 1) : 0;
            $epc    = $r['clicks'] > 0 ? round($r['payout'] / $r['clicks'], 4) : 0;
            $line   = array_merge($line, [$r['convs'], $cr . '%', number_format($r['payout'], 2, '.', ''), number_format($r['revenue'], 2, '.', ''), number_format($r['profit'], 2, '.', ''), $margin . '%', number_format($epc, 4, '.', '')]);
        }
        fputcsv($out, $line, ',', '"', '\\');
    }
    fclose($out);
    exit;
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Pivot Reports (My Team)</h1>
    <p>Slice your assigned affiliates' performance by Date, Affiliate, Offer, Country, Device, OS, Traffic Source, or Sub1.</p>
  </div>
  <a href="?<?= http_build_query(array_merge($_GET, ['export' => 'csv'])) ?>" class="btn btn-secondary btn-sm">Export CSV</a>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 16px">
    <form method="GET" class="filter-bar">
      <select name="group_by" class="form-select" style="width:165px">
        <?php foreach ($dimensions as $dk => $dv): ?>
        <option value="<?= $dk ?>" <?= $groupBy === $dk ? 'selected' : '' ?>>Group by: <?= e($dv['label']) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="date" name="from" value="<?= e($dateFrom) ?>" class="form-control" style="width:150px">
      <input type="date" name="to" value="<?= e($dateTo) ?>" class="form-control" style="width:150px">
      <select name="affiliate_id" class="form-select" style="width:165px">
        <option value="">All My Affiliates</option>
        <?php foreach ($myAffs as $a): ?>
        <option value="<?= (int)$a['id'] ?>" <?= $affFilter === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['username']) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="offer_id" class="form-select" style="width:180px">
        <option value="">All Offers</option>
        <?php foreach ($allOffers as $o): ?>
        <option value="<?= (int)$o['id'] ?>" <?= $offerFilter === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Run Pivot</button>
      <a href="/manager/pivot-reports" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th><?= e($dimensions[$groupBy]['label']) ?></th>
          <th>Clicks</th>
          <th>Unique</th>
          <?php if ($canViewConvs): ?>
          <th>Convs</th>
          <th>CR%</th>
          <th>Aff Payout</th>
          <th>Adv Revenue</th>
          <th>Net Profit</th>
          <th>Margin</th>
          <th>EPC</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $cr     = $r['clicks'] > 0 ? round($r['convs'] / $r['clicks'] * 100, 2) : 0;
          $margin = $r['revenue'] > 0 ? round($r['profit'] / $r['revenue'] * 100, 1) : 0;
          $epc    = $r['clicks'] > 0 ? $r['payout'] / $r['clicks'] : 0;
        ?>
        <tr>
          <td class="cell-primary"><?= e($r['dim']) ?></td>
          <td><?= number_format($r['clicks']) ?></td>
          <td><?= number_format($r['unique_clicks']) ?></td>
          <?php if ($canViewConvs): ?>
          <td><?= number_format($r['convs']) ?></td>
          <td><?= $cr ?>%</td>
          <td><?= formatMoney($r['payout']) ?></td>
          <td><?= formatMoney($r['revenue']) ?></td>
          <td class="<?= $r['profit'] >= 0 ? 'text-success' : 'text-danger' ?> fw-600"><?= formatMoney($r['profit']) ?></td>
          <td><?= $margin ?>%</td>
          <td class="mono"><?= formatMoney($epc) ?></td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
        <tr><td colspan="<?= $canViewConvs ? 10 : 3 ?>"><div class="empty-state" style="padding:32px"><p>No data for the selected period and filters.</p></div></td></tr>
        <?php else: ?>
        <?php
          $tCr     = $totals['clicks'] > 0 ? round($totals['convs'] / $totals['clicks'] * 100, 2) : 0;
          $tMargin = $totals['revenue'] > 0 ? round($totals['profit'] / $totals['revenue'] * 100, 1) : 0;
          $tEpc    = $totals['clicks'] > 0 ? $totals['payout'] / $totals['clicks'] : 0;
        ?>
        <tr style="font-weight:700;background:var(--bg-secondary)">
          <td>TOTAL (<?= count($rows) ?> rows)</td>
          <td><?= number_format($totals['clicks']) ?></td>
          <td><?= number_format($totals['unique_clicks']) ?></td>
          <?php if ($canViewConvs): ?>
          <td><?= number_format($totals['convs']) ?></td>
          <td><?= $tCr ?>%</td>
          <td><?= formatMoney($totals['payout']) ?></td>
          <td><?= formatMoney($totals['revenue']) ?></td>
          <td class="<?= $totals['profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatMoney($totals['profit']) ?></td>
          <td><?= $tMargin ?>%</td>
          <td class="mono"><?= formatMoney($tEpc) ?></td>
          <?php endif; ?>
        </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
