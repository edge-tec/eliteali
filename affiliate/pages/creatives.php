<?php
require_once __DIR__ . '/../../core/migrations/v20261120_04_enterprise_creatives.php';
require_once __DIR__ . '/../../core/services/CreativeService.php';
try { run_migration_v20261120_04(); } catch (Exception $e) {}

$db = db();
$svc = new CreativeService($db);
$affId = (int)$user['id'];

// Authorized download endpoint
if (isset($_GET['download'])) {
    $cid = (int)$_GET['download'];
    if (!$svc->canAffiliateAccess($cid, $affId)) {
        http_response_code(403);
        die('Unauthorized creative download.');
    }
    $st = $db->prepare("SELECT * FROM creatives WHERE id=? LIMIT 1");
    $st->execute([$cid]);
    $cr = $st->fetch();
    if (!$cr || empty($cr['file_path'])) {
        http_response_code(404);
        die('Asset file not found.');
    }
    $abs = $svc->resolveSafeFilePath((string)$cr['file_path']);
    if (!$abs || !is_file($abs)) {
        http_response_code(404);
        die('Asset file missing.');
    }
    $db->prepare("UPDATE creatives SET download_count = download_count + 1 WHERE id=?")->execute([$cid]);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . ($cr['file_mime'] ?: 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . basename($abs) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($abs);
    exit;
}

$filterOffer = (int)($_GET['offer_id'] ?? 0);
$filterType  = trim($_GET['type'] ?? '');

$where = ["cr.status='active'", "o.status='active'", "(cr.expires_at IS NULL OR cr.expires_at > NOW())",
          "(o.visibility='public' OR EXISTS (SELECT 1 FROM campaigns cam WHERE cam.offer_id=o.id AND cam.affiliate_id=? AND cam.status='active'))"];
$params = [$affId];
if ($filterOffer) { $where[] = 'cr.offer_id=?'; $params[] = $filterOffer; }
if ($filterType)  { $where[] = 'cr.creative_type=?'; $params[] = $filterType; }

$st = $db->prepare("SELECT cr.*, o.name AS offer_name,
    (SELECT cam.id FROM campaigns cam WHERE cam.offer_id=o.id AND cam.affiliate_id=? AND cam.status='active' LIMIT 1) AS camp_id
    FROM creatives cr
    JOIN offers o ON o.id=cr.offer_id
    WHERE " . implode(' AND ', $where) . " ORDER BY cr.id DESC LIMIT 100");
$st->execute(array_merge([$affId], $params));
$creatives = $st->fetchAll();

$trackingDomain = getTrackingDomain();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Creatives &amp; Banners Library</h1>
    <p>Download approved banners, copy HTML embed codes with your tracking link, and grab email marketing swipes.</p>
  </div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:12px">
    <form method="GET" class="filter-bar">
      <select name="type" class="form-select" style="width:180px">
        <option value="">All Formats</option>
        <?php foreach (['banner'=>'Banner','html5_zip'=>'HTML5 ZIP','email_swipe'=>'Email Swipe','text_ad'=>'Text Ad','landing_asset'=>'Landing Asset'] as $k=>$lbl): ?>
          <option value="<?= $k ?>" <?= $filterType === $k ? 'selected' : '' ?>><?= $lbl ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    </form>
  </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px">
  <?php foreach ($creatives as $c):
    $trackLink = !empty($c['camp_id']) ? ($trackingDomain . '/go/' . $c['camp_id']) : ($trackingDomain . '/affiliate/offers');
    $embedCode = CreativeService::buildEmbedCode($c, $trackLink, SITE_URL);
  ?>
  <div class="card">
    <div class="card-body">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
        <strong><?= e($c['title']) ?></strong>
        <span class="badge badge-purple"><?= e($c['format_size'] ?: $c['creative_type']) ?></span>
      </div>
      <div style="font-size:12px;color:var(--text-muted);margin-bottom:10px">Offer: <?= e($c['offer_name']) ?></div>
      <?php if ($c['creative_type'] === 'banner' && !empty($c['file_path'])): ?>
        <div style="text-align:center;margin-bottom:10px;background:var(--bg-secondary);padding:10px;border-radius:6px">
          <img src="<?= e($c['file_path']) ?>" alt="<?= e($c['title']) ?>" style="max-width:100%;max-height:160px;object-fit:contain">
        </div>
      <?php elseif (!empty($c['content_body'])): ?>
        <div style="background:var(--bg-secondary);padding:10px;border-radius:6px;font-size:12px;margin-bottom:10px;max-height:120px;overflow:auto">
          <?php if ($c['email_subject']): ?><div><strong>Subject:</strong> <?= e($c['email_subject']) ?></div><?php endif; ?>
          <div style="margin-top:4px"><?= e(strip_tags($c['content_body'])) ?></div>
        </div>
      <?php endif; ?>
      <div class="form-group" style="margin-bottom:8px">
        <label style="font-size:11px">HTML Embed Code</label>
        <input type="text" class="form-control mono" style="font-size:11px" readonly value="<?= e($embedCode) ?>" onclick="this.select()">
      </div>
      <div class="form-group" style="margin-bottom:8px">
        <label style="font-size:11px">View-Through Impression Pixel (1x1 GIF)</label>
        <input type="text" class="form-control mono" style="font-size:11px" readonly value="<?= e('<img src="' . rtrim(SITE_URL, '/') . '/track/impression.php?offer_id=' . (int)$c['offer_id'] . '&aff_id=' . $affId . '&creative_id=' . (int)$c['id'] . '" width="1" height="1" alt="" />') ?>" onclick="this.select()">
      </div>
      <div style="display:flex;gap:8px">
        <?php if (!empty($c['file_path'])): ?>
          <a href="/affiliate/creatives?download=<?= (int)$c['id'] ?>" class="btn btn-primary btn-xs">Download Asset</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
  <?php if (empty($creatives)): ?>
    <div class="card"><div class="empty-state" style="padding:32px"><p>No active creatives available for your offers yet.</p></div></div>
  <?php endif; ?>
</div>
