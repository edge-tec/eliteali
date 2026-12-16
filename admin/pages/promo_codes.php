<?php
require_once __DIR__ . '/../../core/migrations/v20261120_03_enterprise_promo_codes.php';
require_once __DIR__ . '/../../core/services/PromoCodeService.php';
try { run_migration_v20261120_03(); } catch (Exception $e) {}

$db = db();
$svc = new PromoCodeService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    try {
        if ($act === 'create') {
            $svc->create($_POST, (int)$user['id'], $user['role']);
            flash('success', 'Promo code created.');
        } elseif ($act === 'toggle') {
            $pid = (int)($_POST['id'] ?? 0);
            $newStatus = ($_POST['status'] ?? '') === 'active' ? 'paused' : 'active';
            $db->prepare("UPDATE promo_codes SET status=? WHERE id=?")->execute([$newStatus, $pid]);
            flash('success', 'Promo code status updated.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('/admin/promo-codes');
}

$offers = $db->query("SELECT id, name FROM offers WHERE status='active' ORDER BY name ASC")->fetchAll();
$affiliates = $db->query("SELECT id, username FROM users WHERE role='affiliate' AND status='active' ORDER BY username ASC")->fetchAll();
$codes = $db->query("SELECT p.*, u.username AS aff_name, o.name AS offer_name FROM promo_codes p LEFT JOIN users u ON u.id=p.affiliate_id LEFT JOIN offers o ON o.id=p.offer_id ORDER BY p.id DESC LIMIT 200")->fetchAll();
$logs = $db->query("SELECT * FROM promo_attribution_logs ORDER BY id DESC LIMIT 50")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Coupon &amp; Promo Code Attribution</h1>
    <p>Assign influencer/creator coupon codes for cookieless attribution via <code>/postback/?promo_code=CODE</code>.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Create Promo Code</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="create">
      <div class="form-row">
        <div class="form-group">
          <label>Promo Code</label>
          <input type="text" name="code" class="form-control" placeholder="e.g. MIZAN20" required>
        </div>
        <div class="form-group">
          <label>Affiliate</label>
          <select name="affiliate_id" class="form-select" required>
            <option value="">— Select Affiliate —</option>
            <?php foreach ($affiliates as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['username']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Offer</label>
          <select name="offer_id" class="form-select" required>
            <option value="">— Select Offer —</option>
            <?php foreach ($offers as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Commission Type</label>
          <select name="commission_type" class="form-select">
            <option value="offer_default">Offer Default</option>
            <option value="fixed">Fixed ($)</option>
            <option value="revshare">RevShare (%)</option>
          </select>
        </div>
        <div class="form-group">
          <label>Commission Value</label>
          <input type="number" step="0.01" name="commission_value" class="form-control" value="0">
        </div>
        <div class="form-group">
          <label>Conflict Resolution</label>
          <select name="conflict_policy" class="form-select">
            <option value="click_id_first">Click ID First (Default)</option>
            <option value="promo_first">Promo Code First</option>
            <option value="reject_conflict">Reject on Conflict</option>
          </select>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Start Date</label><input type="datetime-local" name="start_date" class="form-control"></div>
        <div class="form-group"><label>Expiration Date</label><input type="datetime-local" name="expires_at" class="form-control"></div>
        <div class="form-group"><label>Usage Limit</label><input type="number" name="usage_limit" class="form-control" placeholder="Unlimited"></div>
        <div class="form-group"><label>Conversion Limit</label><input type="number" name="conversion_limit" class="form-control" placeholder="Unlimited"></div>
      </div>
      <button type="submit" class="btn btn-primary btn-sm">Create Promo Code</button>
    </form>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Active Promo Codes (<?= count($codes) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Code</th><th>Affiliate</th><th>Offer</th><th>Commission</th><th>Usage / Convs</th><th>Expires</th><th>Policy</th><th>Status</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($codes as $c): ?>
        <tr>
          <td class="mono fw-600"><?= e($c['code']) ?></td>
          <td><?= e($c['aff_name'] ?? '#' . $c['affiliate_id']) ?></td>
          <td><?= e($c['offer_name'] ?? '#' . $c['offer_id']) ?></td>
          <td class="mono"><?= e($c['commission_type']) ?> <?= $c['commission_type'] !== 'offer_default' ? '(' . $c['commission_value'] . ')' : '' ?></td>
          <td class="mono"><?= (int)$c['usage_count'] ?><?= $c['usage_limit'] ? '/' . (int)$c['usage_limit'] : '' ?> · <?= (int)$c['conversion_count'] ?><?= $c['conversion_limit'] ? '/' . (int)$c['conversion_limit'] : '' ?></td>
          <td style="font-size:12px"><?= e($c['expires_at'] ?: 'Never') ?></td>
          <td><span class="badge badge-info"><?= e($c['conflict_policy']) ?></span></td>
          <td><span class="badge badge-<?= $c['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($c['status']) ?></span></td>
          <td>
            <form method="POST" style="margin:0">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="toggle">
              <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
              <input type="hidden" name="status" value="<?= e($c['status']) ?>">
              <button type="submit" class="btn btn-secondary btn-xs"><?= $c['status'] === 'active' ? 'Pause' : 'Activate' ?></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($codes)): ?><tr><td colspan="9"><div class="empty-state" style="padding:24px"><p>No promo codes yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Recent Attribution Decisions (<?= count($logs) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Code</th><th>Conv</th><th>Source</th><th>Conflict</th><th>Resolution</th><th>Notes</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($logs as $l): ?>
        <tr>
          <td class="mono">#<?= (int)$l['id'] ?></td>
          <td class="mono fw-600"><?= e($l['code']) ?></td>
          <td class="mono"><?= $l['conversion_id'] ? '#' . (int)$l['conversion_id'] : '—' ?></td>
          <td><span class="badge badge-purple"><?= e($l['attribution_source']) ?></span></td>
          <td><?= $l['conflict_detected'] ? '<span class="badge badge-warning">Yes</span>' : 'No' ?></td>
          <td class="mono" style="font-size:11px"><?= e($l['conflict_resolution'] ?: '—') ?></td>
          <td style="font-size:12px"><?= e($l['decision_notes'] ?: '—') ?></td>
          <td style="font-size:12px"><?= e($l['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
