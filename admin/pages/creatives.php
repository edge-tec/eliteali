<?php
require_once __DIR__ . '/../../core/migrations/v20261120_04_enterprise_creatives.php';
require_once __DIR__ . '/../../core/services/CreativeService.php';
try { run_migration_v20261120_04(); } catch (Exception $e) {}

$db = db();
$svc = new CreativeService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    if ($act === 'create') {
        $fileInfo = null;
        if (!empty($_FILES['asset_file']['tmp_name']) && is_uploaded_file($_FILES['asset_file']['tmp_name'])) {
            $fileInfo = [
                'name'  => (string)($_FILES['asset_file']['name'] ?? 'upload.bin'),
                'bytes' => (string)file_get_contents($_FILES['asset_file']['tmp_name']),
            ];
        }
        $res = $svc->createCreative($_POST, $fileInfo, (int)$user['id'], $user['role']);
        if ($res['ok']) {
            flash('success', 'Creative uploaded and published.');
        } else {
            flash('danger', $res['error'] ?? 'Upload failed.');
        }
    } elseif ($act === 'archive') {
        $cid = (int)($_POST['id'] ?? 0);
        $newStatus = ($_POST['status'] ?? '') === 'active' ? 'archived' : 'active';
        $db->prepare("UPDATE creatives SET status=? WHERE id=?")->execute([$newStatus, $cid]);
        flash('success', 'Creative status updated.');
    }
    redirect('/admin/creatives');
}

$offers = $db->query("SELECT id, name FROM offers ORDER BY name ASC")->fetchAll();
$creatives = $db->query("SELECT c.*, o.name AS offer_name FROM creatives c LEFT JOIN offers o ON o.id=c.offer_id WHERE c.status != 'deleted' ORDER BY c.id DESC LIMIT 200")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Enterprise Creatives &amp; Banners Library</h1>
    <p>Upload validated banners (PNG/JPG/WebP/GIF), HTML5 ZIPs, email swipes, and text ads with offer, GEO, and device controls.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Upload / Add Creative Asset</span></div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="create">
      <div class="form-row">
        <div class="form-group">
          <label>Offer</label>
          <select name="offer_id" class="form-select" required>
            <option value="">— Select Offer —</option>
            <?php foreach ($offers as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Title</label>
          <input type="text" name="title" class="form-control" placeholder="e.g. Summer Promo 300x250" required>
        </div>
        <div class="form-group">
          <label>Type</label>
          <select name="creative_type" class="form-select">
            <option value="banner">Banner Image (PNG/JPG/WebP/GIF)</option>
            <option value="html5_zip">HTML5 ZIP Package</option>
            <option value="email_swipe">Email Marketing Swipe</option>
            <option value="text_ad">Text Advertisement</option>
            <option value="landing_asset">Landing Page Asset</option>
          </select>
        </div>
        <div class="form-group">
          <label>Banner Size</label>
          <select name="format_size" class="form-select">
            <?php foreach (CreativeService::STANDARD_SIZES as $sz): ?><option value="<?= e($sz) ?>"><?= e($sz) ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Asset File (max 10MB)</label><input type="file" name="asset_file" class="form-control"></div>
        <div class="form-group"><label>GEO Targets (e.g. US,CA)</label><input type="text" name="geo_targets" class="form-control" placeholder="All GEOs"></div>
        <div class="form-group"><label>Device Targets</label><input type="text" name="device_targets" class="form-control" placeholder="mobile,desktop"></div>
        <div class="form-group"><label>Expires At</label><input type="datetime-local" name="expires_at" class="form-control"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Email Subject (for swipes)</label><input type="text" name="email_subject" class="form-control"></div>
        <div class="form-group"><label>Tags</label><input type="text" name="tags" class="form-control" placeholder="finance,high-ctr"></div>
      </div>
      <div class="form-group">
        <label>Swipe / Text Ad Content (HTML sanitized automatically)</label>
        <textarea name="content_body" class="form-control" rows="3" placeholder="Optional email swipe body or ad copy..."></textarea>
      </div>
      <button type="submit" class="btn btn-primary btn-sm">Publish Creative</button>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Creative Assets (<?= count($creatives) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Preview</th><th>Title</th><th>Offer</th><th>Type / Size</th><th>Targeting</th><th>Downloads</th><th>Status</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($creatives as $c): ?>
        <tr>
          <td class="mono">#<?= (int)$c['id'] ?></td>
          <td>
            <?php if ($c['creative_type'] === 'banner' && !empty($c['file_path'])): ?>
              <img src="<?= e($c['file_path']) ?>" alt="" style="max-width:72px;max-height:48px;border-radius:4px;border:1px solid var(--border)">
            <?php else: ?>
              <span class="badge badge-info"><?= e($c['creative_type']) ?></span>
            <?php endif; ?>
          </td>
          <td><div class="fw-600"><?= e($c['title']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($c['tags'] ?: '') ?></div></td>
          <td><?= e($c['offer_name'] ?? '#' . $c['offer_id']) ?></td>
          <td class="mono"><?= e($c['format_size'] ?: '—') ?></td>
          <td style="font-size:11px"><?= e($c['geo_targets'] ?: 'ALL') ?> / <?= e($c['device_targets'] ?: 'ALL') ?></td>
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
        <?php if (empty($creatives)): ?><tr><td colspan="9"><div class="empty-state" style="padding:24px"><p>No creatives uploaded yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
