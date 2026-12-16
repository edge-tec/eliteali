<?php
require_once __DIR__ . '/../../core/migrations/v20261120_04_enterprise_creatives.php';
require_once __DIR__ . '/../../core/services/CreativeService.php';
try { run_migration_v20261120_04(); } catch (Exception $e) {}

$db = db();
$svc = new CreativeService($db);
$advId = (int)$user['id'];

$myOffersStmt = $db->prepare("SELECT id, name FROM offers WHERE advertiser_id=? ORDER BY name ASC");
$myOffersStmt->execute([$advId]);
$myOffers = $myOffersStmt->fetchAll();
$myOfferIds = array_map(fn($o) => (int)$o['id'], $myOffers);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    if ($act === 'create') {
        $offerId = (int)($_POST['offer_id'] ?? 0);
        if (!in_array($offerId, $myOfferIds, true)) {
            flash('danger', 'You can only upload creatives for your own offers.');
        } else {
            $fileInfo = null;
            if (!empty($_FILES['asset_file']['tmp_name']) && is_uploaded_file($_FILES['asset_file']['tmp_name'])) {
                $fileInfo = [
                    'name'  => (string)($_FILES['asset_file']['name'] ?? 'upload.bin'),
                    'bytes' => (string)file_get_contents($_FILES['asset_file']['tmp_name']),
                ];
            }
            $res = $svc->createCreative($_POST, $fileInfo, $advId, 'advertiser');
            flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'Creative uploaded for your offer.' : ($res['error'] ?? 'Upload failed.'));
        }
    } elseif ($act === 'archive') {
        $cid = (int)($_POST['id'] ?? 0);
        $newStatus = ($_POST['status'] ?? '') === 'active' ? 'archived' : 'active';
        $db->prepare("UPDATE creatives c JOIN offers o ON o.id=c.offer_id SET c.status=? WHERE c.id=? AND o.advertiser_id=?")
           ->execute([$newStatus, $cid, $advId]);
        flash('success', 'Creative status updated.');
    }
    redirect('/advertiser/creatives');
}

$crStmt = $db->prepare("SELECT c.*, o.name AS offer_name FROM creatives c JOIN offers o ON o.id=c.offer_id WHERE o.advertiser_id=? AND c.status != 'deleted' ORDER BY c.id DESC LIMIT 100");
$crStmt->execute([$advId]);
$creatives = $crStmt->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Offer Creatives &amp; Banners</h1>
    <p>Upload banners, HTML5 ZIPs, and email swipes for your advertiser offers.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Upload Creative for My Offer</span></div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="create">
      <div class="form-row">
        <div class="form-group">
          <label>My Offer</label>
          <select name="offer_id" class="form-select" required>
            <option value="">— Select Offer —</option>
            <?php foreach ($myOffers as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Title</label><input type="text" name="title" class="form-control" required></div>
        <div class="form-group">
          <label>Type</label>
          <select name="creative_type" class="form-select">
            <option value="banner">Banner Image</option>
            <option value="html5_zip">HTML5 ZIP</option>
            <option value="email_swipe">Email Swipe</option>
            <option value="text_ad">Text Ad</option>
          </select>
        </div>
        <div class="form-group">
          <label>Size</label>
          <select name="format_size" class="form-select">
            <?php foreach (CreativeService::STANDARD_SIZES as $sz): ?><option value="<?= e($sz) ?>"><?= e($sz) ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>File (max 10MB)</label><input type="file" name="asset_file" class="form-control"></div>
        <div class="form-group"><label>GEO Targets</label><input type="text" name="geo_targets" class="form-control" placeholder="US,CA"></div>
        <div class="form-group"><label>Device Targets</label><input type="text" name="device_targets" class="form-control" placeholder="mobile,desktop"></div>
      </div>
      <div class="form-group"><label>Email Swipe / Ad Copy (Optional)</label><textarea name="content_body" class="form-control" rows="2"></textarea></div>
      <button type="submit" class="btn btn-primary btn-sm">Upload Creative</button>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">My Offer Creatives (<?= count($creatives) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Title</th><th>Offer</th><th>Type / Size</th><th>Downloads</th><th>Status</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($creatives as $c): ?>
        <tr>
          <td class="mono">#<?= (int)$c['id'] ?></td>
          <td class="fw-600"><?= e($c['title']) ?></td>
          <td><?= e($c['offer_name']) ?></td>
          <td class="mono"><?= e($c['creative_type']) ?> / <?= e($c['format_size'] ?: '—') ?></td>
          <td class="mono"><?= (int)$c['download_count'] ?></td>
          <td><span class="badge badge-<?= $c['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($c['status']) ?></span></td>
          <td>
            <form method="POST" style="margin:0">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="archive">
              <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
              <input type="hidden" name="status" value="<?= e($c['status']) ?>">
              <button type="submit" class="btn btn-secondary btn-xs"><?= $c['status'] === 'active' ? 'Archive' : 'Restore' ?></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($creatives)): ?><tr><td colspan="7"><div class="empty-state" style="padding:24px"><p>No creatives uploaded for your offers yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
