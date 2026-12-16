<?php
$db = db();
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo = $_GET['to'] ?? date('Y-m-d');
$groupBy = $_GET['group'] ?? 'day';

$groupSql = $groupBy === 'hour' ? 'DATE_FORMAT(created_at, \'%Y-%m-%d %H:00\')' : 'DATE(created_at)';
$labelFormat = $groupBy === 'hour' ? 'H:i' : 'M j';

// Traffic overview
$trafficRows = $db->prepare("SELECT $groupSql as d, COUNT(*) as clicks, COUNT(CASE WHEN is_unique=1 THEN 1 END) as uniques, COUNT(CASE WHEN is_fraud=1 THEN 1 END) as fraud, COUNT(CASE WHEN converted=1 THEN 1 END) as converted FROM clicks WHERE DATE(created_at)>=? AND DATE(created_at)<=? GROUP BY d ORDER BY d");
$trafficRows->execute([$dateFrom, $dateTo]);
$trafficRows = $trafficRows->fetchAll();

$revenueRows = $db->prepare("SELECT DATE(created_at) as d, COALESCE(SUM(payout),0) as rev, COUNT(*) as convs FROM conversions WHERE DATE(created_at)>=? AND DATE(created_at)<=? AND status='approved' GROUP BY DATE(created_at)");
$revenueRows->execute([$dateFrom, $dateTo]);
$revByDay = array_column($revenueRows->fetchAll(), null, 'd');

$chartLabels = $chartClicks = $chartRevenue = $chartFraud = [];
foreach ($trafficRows as $r) {
    $chartLabels[] = date($labelFormat, strtotime($r['d']));
    $chartClicks[] = (int)$r['clicks'];
    $chartFraud[] = (int)$r['fraud'];
    $chartRevenue[] = (float)($revByDay[$r['d']]['rev'] ?? 0);
}

// Country breakdown
$countries = $db->prepare("SELECT country, COUNT(*) as cnt FROM clicks WHERE DATE(created_at)>=? AND DATE(created_at)<=? GROUP BY country ORDER BY cnt DESC LIMIT 10");
$countries->execute([$dateFrom, $dateTo]);
$countries = $countries->fetchAll();

// Offer performance — use subqueries to count clicks and conversions independently
// to avoid the cross-join row-multiplication bug that inflates both counts when
// an offer has both clicks and conversions joined directly to it.
$offerPerf = $db->prepare("
    SELECT
        o.name,
        COALESCE(cl.clicks, 0)          AS clicks,
        COALESCE(cv.conversions, 0)     AS conversions,
        COALESCE(cv.revenue, 0)         AS revenue
    FROM offers o
    LEFT JOIN (
        SELECT offer_id, COUNT(*) AS clicks
        FROM clicks
        WHERE DATE(created_at) >= ? AND DATE(created_at) <= ?
        GROUP BY offer_id
    ) cl ON cl.offer_id = o.id
    LEFT JOIN (
        SELECT offer_id, COUNT(*) AS conversions, COALESCE(SUM(payout), 0) AS revenue
        FROM conversions
        WHERE status = 'approved'
          AND DATE(created_at) >= ? AND DATE(created_at) <= ?
        GROUP BY offer_id
    ) cv ON cv.offer_id = o.id
    WHERE cl.clicks IS NOT NULL OR cv.conversions IS NOT NULL
    ORDER BY revenue DESC
    LIMIT 10
");
$offerPerf->execute([$dateFrom, $dateTo, $dateFrom, $dateTo]);
$offerPerf = $offerPerf->fetchAll();

$totalClicks = array_sum($chartClicks);
$totalFraud = array_sum($chartFraud);
$totalRevenue = array_sum($chartRevenue);
$fraudRate = $totalClicks > 0 ? round($totalFraud / $totalClicks * 100, 2) : 0;
?>

<script>
window.chartData = {
  revenue: {
    labels: <?= json_encode($chartLabels) ?>,
    values: <?= json_encode($chartRevenue) ?>,
    clicks: <?= json_encode($chartClicks) ?>,
    fraud:  <?= json_encode($chartFraud) ?>
  },
  geo: {
    labels: <?= json_encode(array_column($countries, 'country')) ?>,
    values: <?= json_encode(array_column($countries, 'cnt')) ?>
  }
};
</script>

<div class="page-header">
  <div class="page-header-left"><h1>Analytics</h1><p>In-depth traffic and revenue analytics.</p></div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-body" style="padding:14px">
    <form method="GET" class="filter-bar">
      <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:160px">
      <input type="date" name="to" class="form-control" value="<?= e($dateTo) ?>" style="width:160px">
      <select name="group" class="form-select" style="width:140px">
        <option value="day" <?= $groupBy === 'day' ? 'selected' : '' ?>>By Day</option>
        <option value="hour" <?= $groupBy === 'hour' ? 'selected' : '' ?>>By Hour</option>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Apply</button>
      <div style="display:flex;gap:16px;margin-left:auto;font-size:13px;color:var(--text-muted)">
        <span>Clicks: <strong class="text-primary"><?= number_format($totalClicks) ?></strong></span>
        <span>Revenue: <strong class="text-success"><?= formatMoney($totalRevenue) ?></strong></span>
        <span>Fraud: <strong class="text-danger"><?= $fraudRate ?>%</strong></span>
      </div>
    </form>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
    <span class="card-title">Traffic &amp; Revenue Overview</span>
    <div style="display:flex;gap:6px;align-items:center">
      <!-- Metric buttons -->
      <div style="display:flex;gap:4px;margin-right:8px">
        <button class="btn btn-sm btn-outline rev-metric-btn active" data-rev-metric="clicks" style="font-size:11px;padding:3px 10px">Clicks</button>
        <button class="btn btn-sm btn-outline rev-metric-btn" data-rev-metric="revenue" style="font-size:11px;padding:3px 10px">Revenue</button>
        <button class="btn btn-sm btn-outline rev-metric-btn" data-rev-metric="fraud" style="font-size:11px;padding:3px 10px">Fraud</button>
      </div>
      <!-- Chart type buttons -->
      <div style="display:flex;gap:4px">
        <button class="btn btn-sm btn-outline rev-type-btn active" data-rev-type="line" title="Line View" style="padding:3px 9px">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
        </button>
        <button class="btn btn-sm btn-outline rev-type-btn" data-rev-type="bar" title="Bar View" style="padding:3px 9px">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="12" width="4" height="10"/><rect x="10" y="6" width="4" height="16"/><rect x="17" y="2" width="4" height="20"/></svg>
        </button>
      </div>
    </div>
  </div>
  <div class="card-body"><div class="chart-container" style="height:280px"><canvas id="revenueChart"></canvas></div></div>
</div>

<div class="grid-2" style="margin-bottom:20px">
  <div class="card">
    <div class="card-header"><span class="card-title">Top Countries</span></div>
    <div class="card-body" style="padding:16px">
      <div class="chart-container" style="height:200px"><canvas id="geoChart"></canvas></div>
    </div>
  </div>
  <div class="card">
    <div class="card-header"><span class="card-title">Country Details</span></div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Country</th><th>Clicks</th><th>Share</th></tr></thead>
        <tbody>
          <?php foreach ($countries as $c): ?>
          <tr>
            <td class="cell-primary"><?= e(countryName($c['country'] ?: 'Unknown')) ?> (<?= e($c['country'] ?: '??') ?>)</td>
            <td><?= number_format($c['cnt']) ?></td>
            <td>
              <div style="display:flex;align-items:center;gap:8px">
                <?php $pct = $totalClicks > 0 ? round($c['cnt'] / $totalClicks * 100, 1) : 0; ?>
                <div class="progress-bar" style="flex:1"><div class="progress-fill" style="width:<?= $pct ?>%"></div></div>
                <span style="font-size:11px;color:var(--text-muted);white-space:nowrap"><?= $pct ?>%</span>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Offer Performance</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Offer</th><th>Clicks</th><th>Conversions</th><th>CVR</th><th>Revenue</th><th>EPC</th></tr></thead>
      <tbody>
        <?php foreach ($offerPerf as $o): ?>
        <?php $cvr = $o['clicks'] > 0 ? round($o['conversions'] / $o['clicks'] * 100, 2) : 0;
              $epc = $o['clicks'] > 0 ? $o['revenue'] / $o['clicks'] : 0; ?>
        <tr>
          <td class="cell-primary"><?= e($o['name']) ?></td>
          <td><?= number_format($o['clicks']) ?></td>
          <td><?= number_format($o['conversions']) ?></td>
          <td><?= $cvr ?>%</td>
          <td class="text-success fw-600"><?= formatMoney($o['revenue']) ?></td>
          <td><?= formatMoney($epc) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($offerPerf)): ?><tr><td colspan="6"><div class="empty-state" style="padding:24px"><p>No data available.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
