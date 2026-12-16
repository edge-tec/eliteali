<?php
require_once __DIR__ . '/../../core/migrations/v20261121_01_phase5_ad_pixels_impressions_ab_tiers.php';
require_once __DIR__ . '/../../core/services/AdPixelService.php';
try { run_migration_v20261121_01(); } catch (Exception $e) {}

$db = db();
$svc = new AdPixelService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    try {
        if ($act === 'create') {
            $svc->savePixel($_POST);
            flash('success', 'Ad platform S2S pixel saved (token encrypted with AES-256-GCM).');
        } elseif ($act === 'toggle') {
            $pid = (int)($_POST['id'] ?? 0);
            $newSt = ($_POST['status'] ?? '') === 'active' ? 'paused' : 'active';
            $db->prepare("UPDATE ad_platform_pixels SET status=? WHERE id=?")->execute([$newSt, $pid]);
            flash('success', 'Pixel status updated.');
        } elseif ($act === 'delete') {
            $db->prepare("DELETE FROM ad_platform_pixels WHERE id=?")->execute([(int)($_POST['id'] ?? 0)]);
            flash('success', 'Pixel deleted.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('/admin/ad-pixels');
}

$offers = $db->query("SELECT id, name FROM offers ORDER BY name ASC")->fetchAll();
$affiliates = $db->query("SELECT id, username FROM users WHERE role='affiliate' ORDER BY username ASC")->fetchAll();
$pixels = $db->query("SELECT p.*, o.name AS offer_name, u.username AS aff_name FROM ad_platform_pixels p LEFT JOIN offers o ON o.id=p.offer_id LEFT JOIN users u ON u.id=p.affiliate_id ORDER BY p.id DESC LIMIT 100")->fetchAll();
$logs = $db->query("SELECT * FROM ad_pixel_logs ORDER BY id DESC LIMIT 50")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Ad Platform S2S Pixels (Meta CAPI / TikTok / Google / Snap)</h1>
    <p>Automatically fire Server-Side Conversion API events when conversions are approved. Tokens are encrypted at rest.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Add S2S Ad Platform Pixel</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="create">
      <div class="form-row">
        <div class="form-group">
          <label>Platform</label>
          <select name="platform" class="form-select">
            <?php foreach (AdPixelService::PLATFORMS as $k => $lbl): ?><option value="<?= e($k) ?>"><?= e($lbl) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Pixel / Measurement ID *</label><input type="text" name="pixel_id" class="form-control mono" placeholder="e.g. 123456789012345" required></div>
        <div class="form-group"><label>Access Token / API Secret *</label><input type="password" name="access_token" class="form-control" required></div>
        <div class="form-group"><label>Event Name</label><input type="text" name="event_name" class="form-control" value="Purchase" placeholder="Purchase / Lead / CompleteRegistration"></div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Affiliate Scope (Optional)</label>
          <select name="affiliate_id" class="form-select">
            <option value="">All Affiliates (Global)</option>
            <?php foreach ($affiliates as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['username']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Offer Scope (Optional)</label>
          <select name="offer_id" class="form-select">
            <option value="">All Offers</option>
            <?php foreach ($offers as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Test Event Code (Optional)</label><input type="text" name="test_event_code" class="form-control mono" placeholder="TEST12345"></div>
        <div class="form-group" style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary btn-sm">Save S2S Pixel</button></div>
      </div>
    </form>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Configured S2S Pixels (<?= count($pixels) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Platform</th><th>Pixel ID</th><th>Event</th><th>Affiliate</th><th>Offer</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($pixels as $px): ?>
        <tr>
          <td class="mono">#<?= (int)$px['id'] ?></td>
          <td><span class="badge badge-purple"><?= e(AdPixelService::PLATFORMS[$px['platform']] ?? $px['platform']) ?></span></td>
          <td class="mono"><?= e($px['pixel_id']) ?></td>
          <td class="mono"><?= e($px['event_name']) ?></td>
          <td><?= e($px['aff_name'] ?: 'Global') ?></td>
          <td><?= e($px['offer_name'] ?: 'All Offers') ?></td>
          <td><span class="badge badge-<?= $px['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($px['status']) ?></span></td>
          <td>
            <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="toggle"><input type="hidden" name="id" value="<?= (int)$px['id'] ?>"><input type="hidden" name="status" value="<?= e($px['status']) ?>"><button class="btn btn-secondary btn-xs"><?= $px['status'] === 'active' ? 'Pause' : 'Enable' ?></button></form>
            <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="delete"><input type="hidden" name="id" value="<?= (int)$px['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Delete pixel?">Del</button></form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($pixels)): ?><tr><td colspan="8"><div class="empty-state" style="padding:24px"><p>No S2S ad pixels configured yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Recent S2S Pixel Delivery Logs (<?= count($logs) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Pixel #</th><th>Conv #</th><th>Platform</th><th>HTTP</th><th>Status</th><th>Response</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($logs as $l): ?>
        <tr>
          <td class="mono">#<?= (int)$l['id'] ?></td>
          <td class="mono">#<?= (int)$l['pixel_config_id'] ?></td>
          <td class="mono"><?= $l['conversion_id'] ? '#' . (int)$l['conversion_id'] : '—' ?></td>
          <td><?= e($l['platform']) ?></td>
          <td class="mono"><?= (int)$l['http_code'] ?></td>
          <td><span class="badge badge-<?= $l['status'] === 'sent' ? 'active' : 'rejected' ?>"><?= e($l['status']) ?></span></td>
          <td style="font-size:11px;max-width:260px;overflow:hidden;text-overflow:ellipsis"><?= e($l['response_body'] ?: '—') ?></td>
          <td style="font-size:11px"><?= e($l['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($logs)): ?><tr><td colspan="8"><div class="empty-state" style="padding:20px"><p>No delivery logs yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
