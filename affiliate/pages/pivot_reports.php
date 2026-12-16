<?php
$db    = db();
$affId = (int)$user['id'];

$dimensions = [
    'date'           => ['label' => 'Date',           'click_expr' => 'DATE(cl.created_at)',                               'conv_expr' => 'DATE(c.created_at)'],
    'offer'          => ['label' => 'Offer',          'click_expr' => 'o.name',                                            'conv_expr' => 'o.name'],
    'country'        => ['label' => 'Country',        'click_expr' => "COALESCE(NULLIF(cl.country,''),'Unknown')",         'conv_expr' => "COALESCE(NULLIF(c.country,''),'Unknown')"],
    'device'         => ['label' => 'Device',         'click_expr' => "COALESCE(NULLIF(cl.device,''),'Unknown')",          'conv_expr' => "COALESCE(NULLIF(c.device,''),'Unknown')"],
    'os'             => ['label' => 'OS',             'click_expr' => "COALESCE(NULLIF(cl.os,''),'Unknown')",              'conv_expr' => "COALESCE(NULLIF(c.os,''),'Unknown')"],
    'traffic_source' => ['label' => 'Traffic Source', 'click_expr' => "COALESCE(NULLIF(cl.traffic_source,''),'Unknown')",  'conv_expr' => "COALESCE(NULLIF(c.traffic_source,''),'Unknown')"],
    'sub1'           => ['label' => 'Sub1',           'click_expr' => "COALESCE(NULLIF(cl.sub1,''),'(none)')",             'conv_expr' => "COALESCE(NULLIF(c.sub1,''),'(none)')"],
    'sub2'           => ['label' => 'Sub2',           'click_expr' => "COALESCE(NULLIF(cl.sub2,''),'(none)')",             'conv_expr' => "COALESCE(NULLIF(c.sub2,''),'(none)')"],
    'sub3'           => ['label' => 'Sub3',           'click_expr' => "COALESCE(NULLIF(cl.sub3,''),'(none)')",             'conv_expr' => "COALESCE(NULLIF(c.sub3,''),'(none)')"],
];

$groupBy     = $_GET['group_by'] ?? 'sub1';
if (!isset($dimensions[$groupBy])) $groupBy = 'sub1';
$dateFrom    = $_GET['from'] ?? date('Y-m-d', strtotime('-13 days'));
$dateTo      = $_GET['to']   ?? date('Y-m-d');
$offerFilter = (int)($_GET['offer_id'] ?? 0);

$myOffersStmt = $db->prepare("SELECT DISTINCT o.id, o.name FROM offers o JOIN campaigns c ON c.offer_id=o.id WHERE c.affiliate_id=? ORDER BY o.name");
$myOffersStmt->execute([$affId]);
$myOffers = $myOffersStmt->fetchAll();

$dimClick = $dimensions[$groupBy]['click_expr'];
$dimConv  = $dimensions[$groupBy]['conv_expr'];

$rows = [];
$totals = ['clicks' => 0, 'unique_clicks' => 0, 'convs' => 0, 'pending' => 0, 'payout' => 0.0];

// 1. Clicks aggregated by dimension
$clWhere  = ["cl.affiliate_id = ?", "cl.created_at >= ?", "cl.created_at <= ?"];
$clParams = [$affId, $dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'];
if ($offerFilter > 0) { $clWhere[] = "cl.offer_id = ?"; $clParams[] = $offerFilter; }

$stCl = $db->prepare("SELECT {$dimClick} AS dim_key, COUNT(*) AS clicks, SUM(CASE WHEN cl.is_unique=1 THEN 1 ELSE 0 END) AS unique_clicks
    FROM clicks cl
    LEFT JOIN offers o ON o.id = cl.offer_id
    WHERE " . implode(' AND ', $clWhere) . "
    GROUP BY dim_key");
$stCl->execute($clParams);
foreach ($stCl->fetchAll() as $r) {
    $k = (string)($r['dim_key'] ?? 'Unknown');
    $rows[$k] = [
        'dim'           => $k,
        'clicks'        => (int)$r['clicks'],
        'unique_clicks' => (int)$r['unique_clicks'],
        'convs'         => 0,
        'pending'       => 0,
        'payout'        => 0.0,
    ];
}

// 2. Conversions aggregated by dimension (strictly excluding auto_hidden)
$cvWhere  = ["c.affiliate_id = ?", "c.status != 'auto_hidden'", "c.created_at >= ?", "c.created_at <= ?"];
$cvParams = [$affId, $dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'];
if ($offerFilter > 0) { $cvWhere[] = "c.offer_id = ?"; $cvParams[] = $offerFilter; }

$stCv = $db->prepare("SELECT {$dimConv} AS dim_key,
    SUM(CASE WHEN c.status='approved' THEN 1 ELSE 0 END) AS approved_convs,
    SUM(CASE WHEN c.status='pending' THEN 1 ELSE 0 END) AS pending_convs,
    COALESCE(SUM(CASE WHEN c.status='approved' THEN c.payout ELSE 0 END), 0) AS payout
    FROM conversions c
    LEFT JOIN clicks cl ON cl.click_id = c.click_id
    LEFT JOIN offers o ON o.id = c.offer_id
    WHERE " . implode(' AND ', $cvWhere) . "
    GROUP BY dim_key");
$stCv->execute($cvParams);
foreach ($stCv->fetchAll() as $r) {
    $k = (string)($r['dim_key'] ?? 'Unknown');
    if (!isset($rows[$k])) {
        $rows[$k] = ['dim' => $k, 'clicks' => 0, 'unique_clicks' => 0, 'convs' => 0, 'pending' => 0, 'payout' => 0.0];
    }
    $rows[$k]['convs']   = (int)$r['approved_convs'];
    $rows[$k]['pending'] = (int)$r['pending_convs'];
    $rows[$k]['payout']  = (float)$r['payout'];
}

if ($groupBy === 'date') {
    krsort($rows);
} else {
    uasort($rows, function ($a, $b) {
        if ($b['payout'] != $a['payout']) return $b['payout'] <=> $a['payout'];
        return $b['clicks'] <=> $a['clicks'];
    });
}

foreach ($rows as $r) {
    $totals['clicks']        += $r['clicks'];
    $totals['unique_clicks'] += $r['unique_clicks'];
    $totals['convs']         += $r['convs'];
    $totals['pending']       += $r['pending'];
    $totals['payout']        += $r['payout'];
}

// CSV Export
if (($_GET['export'] ?? '') === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="affiliate_pivot_' . $groupBy . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [$dimensions[$groupBy]['label'], 'Clicks', 'Unique Clicks', 'Approved Convs', 'Pending Convs', 'CR %', 'Earnings', 'EPC'], ',', '"', '\\');
    foreach ($rows as $r) {
        $cr  = $r['clicks'] > 0 ? round($r['convs'] / $r['clicks'] * 100, 2) : 0;
        $epc = $r['clicks'] > 0 ? round($r['payout'] / $r['clicks'], 4) : 0;
        fputcsv($out, [$r['dim'], $r['clicks'], $r['unique_clicks'], $r['convs'], $r['pending'], $cr . '%', number_format($r['payout'], 2, '.', ''), number_format($epc, 4, '.', '')], ',', '"', '\\');
    }
    fclose($out);
    exit;
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Pivot Reports (SubID &amp; Breakdown)</h1>
    <p>Analyze your EPC, CR%, and earnings by Sub1–Sub3, Offer, Country, Device, OS, Traffic Source, or Date.</p>
  </div>
  <a href="?<?= http_build_query(array_merge($_GET, ['export' => 'csv'])) ?>" class="btn btn-secondary btn-sm">Export CSV</a>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 16px">
    <form method="GET" class="filter-bar">
      <select name="group_by" class="form-select" style="width:170px">
        <?php foreach ($dimensions as $dk => $dv): ?>
        <option value="<?= $dk ?>" <?= $groupBy === $dk ? 'selected' : '' ?>>Group by: <?= e($dv['label']) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="date" name="from" value="<?= e($dateFrom) ?>" class="form-control" style="width:150px">
      <input type="date" name="to" value="<?= e($dateTo) ?>" class="form-control" style="width:150px">
      <select name="offer_id" class="form-select" style="width:185px">
        <option value="">All My Offers</option>
        <?php foreach ($myOffers as $o): ?>
        <option value="<?= (int)$o['id'] ?>" <?= $offerFilter === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Run Pivot</button>
      <a href="/affiliate/pivot-reports" class="btn btn-secondary btn-sm">Reset</a>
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
          <th>Approved</th>
          <th>Pending</th>
          <th>CR%</th>
          <th>Earnings</th>
          <th>EPC</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $cr  = $r['clicks'] > 0 ? round($r['convs'] / $r['clicks'] * 100, 2) : 0;
          $epc = $r['clicks'] > 0 ? $r['payout'] / $r['clicks'] : 0;
        ?>
        <tr>
          <td class="cell-primary"><?= e($r['dim']) ?></td>
          <td><?= number_format($r['clicks']) ?></td>
          <td><?= number_format($r['unique_clicks']) ?></td>
          <td class="text-success fw-600"><?= number_format($r['convs']) ?></td>
          <td class="text-warning"><?= number_format($r['pending']) ?></td>
          <td><?= $cr ?>%</td>
          <td class="text-success fw-600"><?= formatMoney($r['payout']) ?></td>
          <td class="mono"><?= formatMoney($epc) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
        <tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No traffic or conversions in this period.</p></div></td></tr>
        <?php else: ?>
        <?php
          $tCr  = $totals['clicks'] > 0 ? round($totals['convs'] / $totals['clicks'] * 100, 2) : 0;
          $tEpc = $totals['clicks'] > 0 ? $totals['payout'] / $totals['clicks'] : 0;
        ?>
        <tr style="font-weight:700;background:var(--bg-secondary)">
          <td>TOTAL (<?= count($rows) ?> rows)</td>
          <td><?= number_format($totals['clicks']) ?></td>
          <td><?= number_format($totals['unique_clicks']) ?></td>
          <td class="text-success"><?= number_format($totals['convs']) ?></td>
          <td class="text-warning"><?= number_format($totals['pending']) ?></td>
          <td><?= $tCr ?>%</td>
          <td class="text-success"><?= formatMoney($totals['payout']) ?></td>
          <td class="mono"><?= formatMoney($tEpc) ?></td>
        </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
