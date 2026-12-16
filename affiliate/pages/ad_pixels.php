<?php
require_once __DIR__ . '/../../core/migrations/v20261121_01_phase5_ad_pixels_impressions_ab_tiers.php';
require_once __DIR__ . '/../../core/services/AdPixelService.php';
try { run_migration_v20261121_01(); } catch (Exception $e) {}

$db = db();
$svc = new AdPixelService($db);
$affId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    try {
        if ($act === 'create') {
            $payload = $_POST;
            $payload['affiliate_id'] = $affId;
            $svc->savePixel($payload);
            flash('success', 'Your S2S ad pixel has been saved (access token encrypted).');
        } elseif ($act === 'delete') {
            $db->prepare("DELETE FROM ad_platform_pixels WHERE id=? AND affiliate_id=?")->execute([(int)($_POST['id'] ?? 0), $affId]);
            flash('success', 'Pixel removed.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('/affiliate/ad-pixels');
}

$offers = $db->query("SELECT id, name FROM offers WHERE status='active' ORDER BY name ASC")->fetchAll();
$st = $db->prepare("SELECT p.*, o.name AS offer_name FROM ad_platform_pixels p LEFT JOIN offers o ON o.id=p.offer_id WHERE p.affiliate_id=? ORDER BY p.id DESC");
$st->execute([$affId]);
$pixels = $st->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Ad Platform S2S Pixels (Meta CAPI / TikTok / Google / Snap)</h1>
    <p>Send server-side conversions directly to your Facebook Pixel (CAPI), TikTok Events API, Google Ads, or Snapchat CAPI.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Connect Your Ad Platform Pixel</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="create">
      <div class="form-row">
        <div class="form-group">
          <label>Ad Platform</label>
          <select name="platform" class="form-select">
            <?php foreach (AdPixelService::PLATFORMS as $k => $lbl): ?><option value="<?= e($k) ?>"><?= e($lbl) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Pixel / Measurement ID *</label><input type="text" name="pixel_id" class="form-control mono" required></div>
        <div class="form-group"><label>Access Token / API Secret *</label><input type="password" name="access_token" class="form-control" required></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Event Name</label><input type="text" name="event_name" class="form-control" value="Purchase"></div>
        <div class="form-group">
          <label>Offer (Optional)</label>
          <select name="offer_id" class="form-select">
            <option value="">All My Offers</option>
            <?php foreach ($offers as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Test Event Code (Optional)</label><input type="text" name="test_event_code" class="form-control mono"></div>
        <div class="form-group" style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary btn-sm">Save Pixel</button></div>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">My Connected S2S Pixels (<?= count($pixels) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Platform</th><th>Pixel ID</th><th>Event</th><th>Offer</th><th>Status</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($pixels as $px): ?>
        <tr>
          <td><span class="badge badge-purple"><?= e(AdPixelService::PLATFORMS[$px['platform']] ?? $px['platform']) ?></span></td>
          <td class="mono"><?= e($px['pixel_id']) ?></td>
          <td class="mono"><?= e($px['event_name']) ?></td>
          <td><?= e($px['offer_name'] ?: 'All Offers') ?></td>
          <td><span class="badge badge-<?= $px['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($px['status']) ?></span></td>
          <td><form method="POST" style="margin:0"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="delete"><input type="hidden" name="id" value="<?= (int)$px['id'] ?>"><button class="btn btn-danger btn-xs">Remove</button></form></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($pixels)): ?><tr><td colspan="6"><div class="empty-state" style="padding:24px"><p>No ad platform pixels connected yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
