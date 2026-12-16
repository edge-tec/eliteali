<?php
$db = db();
$advId = $user['id'];

$s = $db->prepare("SELECT COUNT(*) FROM offers WHERE advertiser_id=? AND status='active'"); $s->execute([$advId]);
$activeOffers = (int)$s->fetchColumn();

$s = $db->prepare("SELECT COUNT(*) FROM conversions WHERE advertiser_id=? AND DATE(created_at)=CURDATE()"); $s->execute([$advId]);
$todayConversions = (int)$s->fetchColumn();

$s = $db->prepare("SELECT COALESCE(SUM(COALESCE(NULLIF(advertiser_payout,0), payout)),0) FROM conversions WHERE advertiser_id=? AND status IN ('approved','auto_hidden') AND YEAR(created_at)=YEAR(NOW()) AND MONTH(created_at)=MONTH(NOW())"); $s->execute([$advId]);
$monthSpend = (float)$s->fetchColumn();

$s = $db->prepare("SELECT COUNT(*) FROM campaigns c JOIN offers o ON c.offer_id=o.id WHERE o.advertiser_id=? AND c.status='active'"); $s->execute([$advId]);
$activeAffiliates = (int)$s->fetchColumn();

// Recent conversions
$convs = $db->prepare("SELECT c.*, o.name as offer_name, u.username as affiliate_name FROM conversions c JOIN offers o ON c.offer_id=o.id LEFT JOIN users u ON c.affiliate_id=u.id WHERE c.advertiser_id=? ORDER BY c.created_at DESC LIMIT 10");
$convs->execute([$advId]);
$recentConversions = $convs->fetchAll();

// Chart data
$chartRows = $db->prepare("SELECT DATE(created_at) as d, COUNT(*) as conversions, COALESCE(SUM(CASE WHEN status IN ('approved','auto_hidden') THEN COALESCE(NULLIF(advertiser_payout,0), payout) ELSE 0 END),0) as spend FROM conversions WHERE advertiser_id=? AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) GROUP BY DATE(created_at) ORDER BY d");
$chartRows->execute([$advId]);
$chartRows = $chartRows->fetchAll();
$chartLabels = array_map(fn($r) => date('M j', strtotime($r['d'])), $chartRows);
$chartRevenue = array_column($chartRows, 'spend');
$chartClicks = array_column($chartRows, 'conversions');
?>

<script>
window.chartData = {
  revenue: { labels: <?= json_encode($chartLabels) ?>, values: <?= json_encode($chartRevenue) ?>, clicks: <?= json_encode($chartClicks) ?> }
};
</script>

<div class="page-header">
  <div class="page-header-left"><h1>Advertiser Dashboard</h1><p>Welcome, <?= e($user['username']) ?>! Monitor your campaigns.</p></div>
  <a href="/advertiser/offers" class="btn btn-primary">Manage Offers</a>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr)">
  <div class="stat-card"><div class="stat-icon purple"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M20 7H4a2 2 0 00-2 2v10a2 2 0 002 2h16a2 2 0 002-2V9a2 2 0 00-2-2z"/></svg></div><div class="stat-value"><?= $activeOffers ?></div><div class="stat-label">Active Offers</div></div>
  <div class="stat-card"><div class="stat-icon cyan"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/></svg></div><div class="stat-value"><?= $activeAffiliates ?></div><div class="stat-label">Active Affiliates</div></div>
  <div class="stat-card"><div class="stat-icon green"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polyline points="9 11 12 14 22 4"/></svg></div><div class="stat-value"><?= number_format($todayConversions) ?></div><div class="stat-label">Today's Conversions</div></div>
  <div class="stat-card"><div class="stat-icon red"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/></svg></div><div class="stat-value"><?= formatMoney($monthSpend) ?></div><div class="stat-label">Monthly Spend</div></div>
</div>

<div class="card" style="margin:20px 0">
  <div class="card-header"><span class="card-title">Conversion & Spend (14 Days)</span></div>
  <div class="card-body"><div class="chart-container" style="height:220px"><canvas id="revenueChart"></canvas></div></div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Recent Conversions</span><a href="/advertiser/conversions" class="btn btn-secondary btn-sm">View All</a></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Offer</th><th>Affiliate</th><th>Payout</th><th>Status</th><th>Country</th><th>Time</th></tr></thead>
      <tbody>
        <?php foreach ($recentConversions as $c):
          $advCost = (float)($c['advertiser_payout'] ?? 0) > 0 ? (float)$c['advertiser_payout'] : (float)$c['payout'];
          $dispStatus = ($c['status'] === 'auto_hidden') ? 'approved' : $c['status'];
        ?>
        <tr>
          <td><?= e($c['offer_name']) ?></td>
          <td><?= e($c['affiliate_name'] ?? 'N/A') ?></td>
          <td class="text-success fw-600"><?= formatMoney($advCost) ?></td>
          <td><span class="badge badge-<?= e($dispStatus) ?>"><?= e($dispStatus) ?></span></td>
          <td><?= e($c['country'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= timeAgo($c['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($recentConversions)): ?><tr><td colspan="6"><div class="empty-state" style="padding:24px"><p>No conversions yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
