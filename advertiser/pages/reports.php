<?php
$db = db();
$advId = $user['id'];
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo = $_GET['to'] ?? date('Y-m-d');
$groupBy = $_GET['group'] ?? 'day';

$groupSql = $groupBy === 'offer' ? 'o.name' : ($groupBy === 'country' ? 'c.country' : 'DATE(c.created_at)');
$labelField = $groupBy === 'offer' ? 'o.name as label' : ($groupBy === 'country' ? 'c.country as label' : 'DATE(c.created_at) as label');

$s = $db->prepare("SELECT $labelField, COUNT(*) as conversions, COALESCE(SUM(CASE WHEN c.status IN ('approved','auto_hidden') THEN COALESCE(NULLIF(c.advertiser_payout,0), c.payout) ELSE 0 END),0) as spend FROM conversions c LEFT JOIN offers o ON c.offer_id=o.id WHERE c.advertiser_id=? AND DATE(c.created_at)>=? AND DATE(c.created_at)<=? GROUP BY $groupSql ORDER BY label ASC LIMIT 100");
$s->execute([$advId, $dateFrom, $dateTo]);
$rows = $s->fetchAll();

$s = $db->prepare("SELECT COUNT(*),COALESCE(SUM(COALESCE(NULLIF(advertiser_payout,0), payout)),0) FROM conversions WHERE advertiser_id=? AND DATE(created_at)>=? AND DATE(created_at)<=? AND status IN ('approved','auto_hidden')");
$s->execute([$advId, $dateFrom, $dateTo]);
[$totalConvs, $totalSpend] = $s->fetch(PDO::FETCH_NUM);
?>

<div class="page-header">
  <div class="page-header-left"><h1>Reports</h1></div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px">
    <form method="GET" class="filter-bar">
      <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:160px">
      <input type="date" name="to" class="form-control" value="<?= e($dateTo) ?>" style="width:160px">
      <select name="group" class="form-select" style="width:160px">
        <option value="day" <?= $groupBy === 'day' ? 'selected' : '' ?>>By Day</option>
        <option value="offer" <?= $groupBy === 'offer' ? 'selected' : '' ?>>By Offer</option>
        <option value="country" <?= $groupBy === 'country' ? 'selected' : '' ?>>By Country</option>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Apply</button>
      <div style="margin-left:auto;display:flex;gap:16px;font-size:13px">
        <span>Conversions: <strong><?= number_format($totalConvs) ?></strong></span>
        <span>Total Spend: <strong class="text-danger"><?= formatMoney($totalSpend) ?></strong></span>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th><?= ucfirst($groupBy) ?></th><th>Conversions</th><th>Spend</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr><td class="cell-primary"><?= e($r['label'] ?: 'Unknown') ?></td><td><?= number_format($r['conversions']) ?></td><td class="text-danger fw-600"><?= formatMoney($r['spend']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="3"><div class="empty-state" style="padding:32px"><p>No data available.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
