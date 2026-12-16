<?php
require_once __DIR__ . '/../../core/migrations/v20261120_03_enterprise_promo_codes.php';
try { run_migration_v20261120_03(); } catch (Exception $e) {}

$db = db();
$advId = (int)$user['id'];

$st = $db->prepare("SELECT p.*, o.name AS offer_name, u.username AS aff_name
                    FROM promo_codes p
                    JOIN offers o ON o.id=p.offer_id
                    LEFT JOIN users u ON u.id=p.affiliate_id
                    WHERE o.advertiser_id=?
                    ORDER BY p.id DESC LIMIT 200");
$st->execute([$advId]);
$codes = $st->fetchAll();
?>
<div class="page-header">
  <div class="page-header-left">
    <h1>Offer Promo Codes</h1>
    <p>Active influencer &amp; affiliate coupon codes attributed to your offers via <code>/postback/?promo_code=CODE</code>.</p>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Code</th><th>Offer</th><th>Affiliate</th><th>Usage / Conversions</th><th>Conflict Policy</th><th>Expires</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($codes as $c): ?>
        <tr>
          <td class="mono fw-600"><?= e($c['code']) ?></td>
          <td><?= e($c['offer_name']) ?></td>
          <td><?= e($c['aff_name'] ?? '#' . $c['affiliate_id']) ?></td>
          <td class="mono"><?= (int)$c['usage_count'] ?><?= $c['usage_limit'] ? '/' . (int)$c['usage_limit'] : '' ?> · <?= (int)$c['conversion_count'] ?><?= $c['conversion_limit'] ? '/' . (int)$c['conversion_limit'] : '' ?></td>
          <td><span class="badge badge-info"><?= e($c['conflict_policy']) ?></span></td>
          <td style="font-size:12px"><?= e($c['expires_at'] ?: 'Never') ?></td>
          <td><span class="badge badge-<?= $c['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($c['status']) ?></span></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($codes)): ?><tr><td colspan="7"><div class="empty-state" style="padding:28px"><p>No promo codes assigned to your offers yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
