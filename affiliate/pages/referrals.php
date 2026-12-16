<?php
$db = db();
$affId = $user['id'];

$refCode = $user['referral_code'] ?? '';
if (!$refCode) {
    $refCode = strtoupper(substr(md5($user['username'] . $user['id']), 0, 8));
    $db->prepare("UPDATE users SET referral_code=? WHERE id=?")->execute([$refCode, $affId]);
}

$refLink = setting('site_url', '') . '/register?ref=' . $refCode;

try {
    $referred = $db->prepare("SELECT u.username, u.email, u.status, u.created_at,
        (SELECT COUNT(*) FROM conversions WHERE affiliate_id=u.id AND status='approved') as convs,
        (SELECT COALESCE(SUM(amount),0) FROM referral_commissions WHERE referred_id=u.id AND referrer_id=?) as earned
        FROM users u WHERE u.referred_by=? ORDER BY u.created_at DESC LIMIT 50");
    $referred->execute([$affId, $affId]);
    $referred = $referred->fetchAll();
} catch (Exception $e) {
    // referral_commissions table may not exist yet — load without earnings column
    try {
        $s2 = $db->prepare("SELECT username, email, status, created_at, 0 as convs, 0 as earned FROM users WHERE referred_by=? ORDER BY created_at DESC LIMIT 50");
        $s2->execute([$affId]);
        $referred = $s2->fetchAll();
    } catch (Exception $e2) { $referred = []; }
}

$totalEarned = 0; $pendingEarned = 0;
try {
    $s = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM referral_commissions WHERE referrer_id=?"); $s->execute([$affId]); $totalEarned = (float)$s->fetchColumn();
    $s = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM referral_commissions WHERE referrer_id=? AND status='pending'"); $s->execute([$affId]); $pendingEarned = (float)$s->fetchColumn();
} catch (Exception $e) {}
$totalReferred = count($referred);
$commRate = (float)($user['referral_commission_rate'] ?? 5);
?>

<div class="page-header">
  <div class="page-header-left"><h1>Referral Program</h1><p>Earn <?= $commRate ?>% commission on every conversion from affiliates you refer.</p></div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:24px">
  <div class="stat-card"><div class="stat-value" style="font-size:22px"><?= $totalReferred ?></div><div class="stat-label">Referred Users</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:22px;color:var(--green)"><?= formatMoney($totalEarned) ?></div><div class="stat-label">Total Earned</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:22px;color:var(--yellow)"><?= formatMoney($pendingEarned) ?></div><div class="stat-label">Pending</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:22px;color:var(--cyan)"><?= $commRate ?>%</div><div class="stat-label">Commission Rate</div></div>
</div>

<div class="card" style="margin-bottom:24px">
  <div class="card-header"><span class="card-title">Your Referral Link</span></div>
  <div class="card-body">
    <p style="color:var(--text-secondary);margin-bottom:16px;font-size:13px">Share your unique referral link. When someone registers and generates conversions, you earn <?= $commRate ?>% of their payout automatically.</p>
    <div class="input-group">
      <input type="text" id="refLinkInput" class="form-control" value="<?= e($refLink) ?>" readonly>
      <button class="btn btn-primary" data-copy="refLinkInput">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
        Copy
      </button>
    </div>
    <div style="margin-top:12px;display:flex;gap:8px">
      <div style="padding:8px 14px;background:var(--bg-secondary);border-radius:var(--radius-sm);font-size:12px;color:var(--text-muted)">
        Your code: <strong style="color:var(--purple-light)"><?= e($refCode) ?></strong>
      </div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Referred Users</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Username</th><th>Email</th><th>Status</th><th>Conversions</th><th>Earned from Them</th><th>Joined</th></tr></thead>
      <tbody>
        <?php foreach ($referred as $r): ?>
        <tr>
          <td class="cell-primary"><?= e($r['username']) ?></td>
          <td class="text-muted" style="font-size:12px"><?= e($r['email']) ?></td>
          <td><span class="badge badge-<?= e($r['status']) ?>"><?= e($r['status']) ?></span></td>
          <td><?= number_format($r['convs']) ?></td>
          <td class="text-success fw-600"><?= formatMoney((float)$r['earned']) ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y', strtotime($r['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($referred)): ?><tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No referrals yet. Share your link to start earning!</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
