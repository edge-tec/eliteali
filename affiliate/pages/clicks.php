<?php
$db = db();
$affId = $user['id'];
$dateFrom = $_GET['from'] ?? date('Y-m-d');
$dateTo = $_GET['to'] ?? date('Y-m-d');

$s = $db->prepare("SELECT cl.*, o.name as offer_name FROM clicks cl LEFT JOIN offers o ON cl.offer_id=o.id WHERE cl.affiliate_id=? AND DATE(cl.created_at)>=? AND DATE(cl.created_at)<=? ORDER BY cl.created_at DESC LIMIT 500");
$s->execute([$affId, $dateFrom, $dateTo]);
$clicks = $s->fetchAll();
$total = count($clicks);
$unique = count(array_filter($clicks, fn($c) => $c['is_unique']));
$fraud = count(array_filter($clicks, fn($c) => $c['is_fraud']));
?>

<div class="page-header">
  <div class="page-header-left"><h1>Click Log</h1><p>View all your tracked clicks.</p></div>
  <div style="display:flex;gap:8px">
    <span class="badge badge-info"><?= $total ?> total</span>
    <span class="badge badge-approved"><?= $unique ?> unique</span>
    <span class="badge badge-rejected"><?= $fraud ?> fraud</span>
  </div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px">
    <form method="GET" class="filter-bar">
      <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:150px">
      <input type="date" name="to" class="form-control" value="<?= e($dateTo) ?>" style="width:150px">
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Click ID</th><th>Aff Click ID</th><th>Offer</th><th>Traffic Source</th><th>IP</th><th>Country</th><th>Device</th><th>Sub1</th><th>Unique</th><th>Fraud</th><th>Converted</th><th>Time</th></tr></thead>
      <tbody>
        <?php foreach ($clicks as $cl): ?>
        <tr>
          <td class="mono text-muted" style="font-size:10px"><?= substr($cl['click_id'], 0, 16) ?>...</td>
          <td class="mono" style="font-size:11px;color:var(--purple-light)">
            <?= !empty($cl['aff_click_id']) ? e($cl['aff_click_id']) : '<span class="text-muted">—</span>' ?>
          </td>
          <td style="max-width:140px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:12px"><?= e($cl['offer_name'] ?? '—') ?></td>
          <?php
            $ts = $cl['traffic_source'] ?? '';
            if (empty($ts) || strtolower($ts) === 'unknown' || strtolower($ts) === 'direct') {
                $resolvedTs = Tracker::detectTrafficSource($cl['referer'] ?? null, ['sub1'=>$cl['sub1']??'', 'sub2'=>$cl['sub2']??''], $cl['smartlink_id']??null, $cl['user_agent'] ?? null);
                if (!empty($resolvedTs) && strtolower($resolvedTs) !== 'direct') {
                    $ts = $resolvedTs;
                } elseif (empty($ts)) {
                    $ts = 'Direct';
                }
            }
          ?>
          <td><span class="badge badge-info" style="font-size:10px;font-weight:600"><?= e($ts) ?></span></td>
          <td class="mono text-muted" style="font-size:11px"><?= e($cl['ip']) ?></td>
          <td><?= e($cl['country'] ?: '—') ?></td>
          <td><span class="badge badge-info" style="font-size:10px"><?= e($cl['device'] ?: '—') ?></span></td>
          <td class="mono text-muted" style="font-size:11px"><?= e($cl['sub1'] ?: '—') ?></td>
          <td><?= $cl['is_unique'] ? '<span style="color:var(--green)">✓</span>' : '—' ?></td>
          <td><?= $cl['is_fraud'] ? '<span style="color:var(--red)" title="' . e($cl['fraud_reason']) . '">⚠</span>' : '—' ?></td>
          <td><?= $cl['converted'] ? '<span style="color:var(--green)">✓</span>' : '—' ?></td>
          <td class="text-muted" style="font-size:11px"><?= date('H:i:s', strtotime($cl['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($clicks)): ?><tr><td colspan="12"><div class="empty-state" style="padding:32px"><p>No clicks found for selected date.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
