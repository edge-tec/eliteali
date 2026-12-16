<?php
$db   = db();
$mgId = (int)$user['id'];

$dateFrom  = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo    = $_GET['to']   ?? date('Y-m-d');
$affFilter = (int)($_GET['affiliate_id'] ?? 0);
$statusF   = $_GET['status'] ?? 'all';
if (!in_array($statusF, ['all', 'pending', 'paid'], true)) $statusF = 'all';

$affListStmt = $db->prepare("SELECT id, username FROM users WHERE manager_id=? ORDER BY username");
$affListStmt->execute([$mgId]);
$myAffs = $affListStmt->fetchAll();

$where  = ["mc.manager_id=?", "DATE(mc.created_at)>=?", "DATE(mc.created_at)<=?"];
$params = [$mgId, $dateFrom, $dateTo];
if ($affFilter > 0) { $where[] = "mc.affiliate_id=?"; $params[] = $affFilter; }
if ($statusF !== 'all') { $where[] = "mc.status=?"; $params[] = $statusF; }
$whereSql = implode(' AND ', $where);

// CSV Export
if (($_GET['export'] ?? '') === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="manager_commissions_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Affiliate', 'Source', 'Offer', 'Adv Revenue', 'Aff Payout', 'Net Profit', 'Rate %', 'Commission', 'Status', 'Date'], ',', '"', '\\');
    $expStmt = $db->prepare("SELECT mc.*, u.username as affiliate_name, u.referred_by, o.name as offer_name
        FROM manager_commissions mc
        LEFT JOIN users u ON u.id=mc.affiliate_id
        LEFT JOIN conversions cv ON cv.id=mc.conversion_id
        LEFT JOIN offers o ON o.id=cv.offer_id
        WHERE {$whereSql}
        ORDER BY mc.created_at DESC LIMIT 5000");
    $expStmt->execute($params);
    foreach ($expStmt->fetchAll() as $c) {
        $src = ((int)($c['referred_by'] ?? 0) === $mgId) ? 'Recruited Affiliate' : 'Assigned Affiliate';
        fputcsv($out, [
            $c['id'],
            $c['affiliate_name'] ?? '—',
            $src,
            $c['offer_name'] ?? '—',
            number_format((float)$c['advertiser_revenue'], 4, '.', ''),
            number_format((float)$c['affiliate_payout'], 4, '.', ''),
            number_format((float)$c['net_profit'], 4, '.', ''),
            $c['commission_rate'],
            number_format((float)$c['commission_amount'], 4, '.', ''),
            $c['status'],
            $c['created_at'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$commStmt = $db->prepare("SELECT mc.*, u.username as affiliate_name, u.referred_by, o.name as offer_name
    FROM manager_commissions mc
    LEFT JOIN users u ON u.id=mc.affiliate_id
    LEFT JOIN conversions cv ON cv.id=mc.conversion_id
    LEFT JOIN offers o ON o.id=cv.offer_id
    WHERE {$whereSql}
    ORDER BY mc.created_at DESC LIMIT 250");
$commStmt->execute($params);
$commissions = $commStmt->fetchAll();

// Period totals & breakdown (Assigned vs Recruited)
$sumStmt = $db->prepare("SELECT
    COALESCE(SUM(mc.commission_amount),0) AS period_total,
    COALESCE(SUM(CASE WHEN u.referred_by = ? THEN mc.commission_amount ELSE 0 END),0) AS recruited_total,
    COALESCE(SUM(CASE WHEN COALESCE(u.referred_by, 0) != ? THEN mc.commission_amount ELSE 0 END),0) AS assigned_total
    FROM manager_commissions mc
    LEFT JOIN users u ON u.id=mc.affiliate_id
    WHERE {$whereSql}");
$sumStmt->execute(array_merge([$mgId, $mgId], $params));
$sums = $sumStmt->fetch() ?: ['period_total' => 0, 'recruited_total' => 0, 'assigned_total' => 0];

$s = $db->prepare("SELECT COALESCE(SUM(commission_amount),0) FROM manager_commissions WHERE manager_id=? AND status='pending'");
$s->execute([$mgId]);
$pendingComm = (float)$s->fetchColumn();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>My Commissions</h1>
    <p>Net Profit mode: Commission = (Advertiser Revenue &minus; Affiliate Payout) &times; <?= $user['manager_commission_rate'] ?? 10 ?>% · Referral Rate: <?= $user['referral_commission_rate'] ?? 5 ?>%</p>
  </div>
  <a href="?<?= http_build_query(array_merge($_GET, ['export' => 'csv'])) ?>" class="btn btn-secondary btn-sm">Export CSV</a>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(5,1fr);margin-bottom:24px">
  <div class="stat-card"><div class="stat-value" style="font-size:20px"><?= formatMoney((float)$sums['period_total']) ?></div><div class="stat-label">Period Total</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px;color:var(--cyan)"><?= formatMoney((float)$sums['assigned_total']) ?></div><div class="stat-label">Assigned Team</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px;color:var(--purple)"><?= formatMoney((float)$sums['recruited_total']) ?></div><div class="stat-label">Recruited (Referral)</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px;color:var(--yellow)"><?= formatMoney($pendingComm) ?></div><div class="stat-label">Pending Payout</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px;color:var(--green)"><?= formatMoney((float)($user['manager_balance'] ?? 0)) ?></div><div class="stat-label">Current Balance</div></div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 20px">
    <form method="GET" class="filter-bar">
      <input type="date" name="from" value="<?= e($dateFrom) ?>" class="form-control" style="width:155px">
      <input type="date" name="to" value="<?= e($dateTo) ?>" class="form-control" style="width:155px">
      <select name="affiliate_id" class="form-select" style="width:165px">
        <option value="">All Affiliates</option>
        <?php foreach ($myAffs as $a): ?>
        <option value="<?= (int)$a['id'] ?>" <?= $affFilter === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['username']) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="status" class="form-select" style="width:140px">
        <option value="all" <?= $statusF === 'all' ? 'selected' : '' ?>>All Status</option>
        <option value="pending" <?= $statusF === 'pending' ? 'selected' : '' ?>>Pending</option>
        <option value="paid" <?= $statusF === 'paid' ? 'selected' : '' ?>>Paid</option>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/manager/commissions" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Affiliate</th><th>Source</th><th>Offer</th><th>Adv Revenue</th><th>Aff Payout</th><th>Net Profit</th><th>Rate</th><th>Commission</th><th>Status</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($commissions as $c): ?>
        <?php $isRecruited = ((int)($c['referred_by'] ?? 0) === $mgId); ?>
        <tr>
          <td class="cell-primary"><?= e($c['affiliate_name'] ?? '—') ?></td>
          <td><span class="badge badge-<?= $isRecruited ? 'purple' : 'info' ?>" style="font-size:10px"><?= $isRecruited ? 'Recruited' : 'Assigned' ?></span></td>
          <td class="text-muted"><?= e($c['offer_name'] ?? '—') ?></td>
          <td><?= formatMoney((float)$c['advertiser_revenue']) ?></td>
          <td><?= formatMoney((float)$c['affiliate_payout']) ?></td>
          <td class="text-success"><?= formatMoney((float)$c['net_profit']) ?></td>
          <td><?= $c['commission_rate'] ?>%</td>
          <td class="text-success fw-600"><?= formatMoney((float)$c['commission_amount']) ?></td>
          <td><span class="badge badge-<?= $c['status'] === 'paid' ? 'active' : 'pending' ?>"><?= e($c['status']) ?></span></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($c['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($commissions)): ?><tr><td colspan="10"><div class="empty-state" style="padding:32px"><p>No commissions match your filters.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
