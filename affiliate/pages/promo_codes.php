<?php
require_once __DIR__ . '/../../core/migrations/v20261120_03_enterprise_promo_codes.php';
try { run_migration_v20261120_03(); } catch (Exception $e) {}

$db = db();
$affId = (int)$user['id'];
$st = $db->prepare("SELECT p.*, o.name AS offer_name, o.payout AS offer_payout FROM promo_codes p LEFT JOIN offers o ON o.id=p.offer_id WHERE p.affiliate_id=? ORDER BY p.id DESC");
$st->execute([$affId]);
$codes = $st->fetchAll();
?>
<div class="page-header">
  <div class="page-header-left">
    <h1>My Promo Codes</h1>
    <p>Share your unique coupon codes on YouTube, TikTok, Instagram, or offline campaigns for cookieless conversion attribution.</p>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Promo Code</th><th>Offer</th><th>Commission</th><th>Conversions</th><th>Expires</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($codes as $c): ?>
        <tr>
          <td class="mono fw-600" style="font-size:15px"><?= e($c['code']) ?></td>
          <td><?= e($c['offer_name'] ?? '#' . $c['offer_id']) ?></td>
          <td class="mono"><?= $c['commission_type'] === 'fixed' ? formatMoney((float)$c['commission_value']) : ($c['commission_type'] === 'revshare' ? $c['commission_value'] . '%' : formatMoney((float)$c['offer_payout'])) ?></td>
          <td class="mono"><?= (int)$c['conversion_count'] ?><?= $c['conversion_limit'] ? ' / ' . (int)$c['conversion_limit'] : '' ?></td>
          <td style="font-size:12px"><?= e($c['expires_at'] ?: 'No Expiry') ?></td>
          <td><span class="badge badge-<?= $c['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($c['status']) ?></span></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($codes)): ?><tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No promo codes assigned to your account yet. Contact your affiliate manager to request one.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
