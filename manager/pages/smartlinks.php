<?php
$db   = db();
$mgId = (int)$user['id'];
$siteUrl = SITE_URL;

// Assigned active affiliates for this manager
$affStmt = $db->prepare("SELECT id, username, email FROM users WHERE manager_id=? AND role='affiliate' ORDER BY username");
$affStmt->execute([$mgId]);
$myAffs  = $affStmt->fetchAll();
$affIds  = array_map('intval', array_column($myAffs, 'id'));

// Handle Create Custom Smartlink / Toggle Status
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_custom') {
        $affId    = (int)($_POST['affiliate_id'] ?? 0);
        $name     = trim($_POST['name'] ?? '');
        $rotation = in_array($_POST['rotation'] ?? '', ['weighted', 'round_robin', 'random', 'geo', 'device'], true) ? $_POST['rotation'] : 'weighted';
        $offerIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['offer_ids'] ?? [])))));

        if ($affId <= 0 || !in_array($affId, $affIds, true)) {
            flash('danger', 'Select one of your assigned affiliates.');
            redirect('/manager/smartlinks');
        }
        if ($name === '' || empty($offerIds)) {
            flash('danger', 'Smartlink name and at least one offer are required.');
            redirect('/manager/smartlinks');
        }

        $baseSlug = strtolower(trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name), '-'));
        if ($baseSlug === '') $baseSlug = 'sl-' . $affId;
        $slug = $baseSlug . '-' . substr(bin2hex(random_bytes(3)), 0, 6);

        try {
            $db->beginTransaction();
            $ins = $db->prepare("INSERT INTO smartlinks (affiliate_id, name, slug, type, rotation, status) VALUES (?,?,?,'custom',?,'active')");
            $ins->execute([$affId, $name, $slug, $rotation]);
            $smId = (int)$db->lastInsertId();

            $insOffer = $db->prepare("INSERT INTO smartlink_offers (smartlink_id, offer_id, weight) VALUES (?,?,100)");
            foreach ($offerIds as $oid) {
                $insOffer->execute([$smId, $oid]);
            }
            $db->commit();
            managerAuditLog($user, 'smartlink.create_custom', 'smartlink', $smId, null, ['affiliate_id' => $affId, 'slug' => $slug, 'offers' => count($offerIds)], 'Created custom smartlink for assigned affiliate');
            notify($affId, 'New Custom Smartlink Created', 'Your manager created a custom smartlink "' . $name . '" for your traffic.', 'success');
            flash('success', 'Custom smartlink "' . $name . '" created.');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Could not create smartlink: ' . $e->getMessage());
        }
        redirect('/manager/smartlinks');
    } elseif ($action === 'toggle_custom') {
        $smId = (int)($_POST['smartlink_id'] ?? 0);
        if ($smId > 0 && !empty($affIds)) {
            $ph = implode(',', array_fill(0, count($affIds), '?'));
            $chk = $db->prepare("SELECT id, status, name FROM smartlinks WHERE id=? AND type='custom' AND affiliate_id IN ($ph)");
            $chk->execute(array_merge([$smId], $affIds));
            $sl = $chk->fetch();
            if ($sl) {
                $newSt = $sl['status'] === 'active' ? 'paused' : 'active';
                $db->prepare("UPDATE smartlinks SET status=? WHERE id=?")->execute([$newSt, $smId]);
                managerAuditLog($user, 'smartlink.toggle', 'smartlink', $smId, ['status' => $sl['status']], ['status' => $newSt], 'Toggled custom smartlink status');
                flash('success', 'Smartlink "' . $sl['name'] . '" is now ' . $newSt . '.');
            }
        }
        redirect('/manager/smartlinks');
    }
}

// Smartlinks: all active global ones + custom ones (active or paused) belonging to managed affiliates
$where = [];
$params = [];
if (!empty($affIds)) {
    $ph = implode(',', array_fill(0, count($affIds), '?'));
    $where[] = "((sl.type='global' AND sl.status='active') OR (sl.type='custom' AND sl.affiliate_id IN ($ph)))";
    $params = array_merge($params, $affIds);
} else {
    $where[] = "(sl.type='global' AND sl.status='active')";
}
$whereStr = implode(' AND ', $where);

$mgClicksParams = [];
if (!empty($affIds)) {
    $ph2 = implode(',', array_fill(0, count($affIds), '?'));
    $mgClicksParams = $affIds;
    $mgClicksClicksAllTime = "(SELECT COUNT(*) FROM clicks WHERE smartlink_id=sl.id AND affiliate_id IN ($ph2))";
    $mgClicksClicksToday   = "(SELECT COUNT(*) FROM clicks WHERE smartlink_id=sl.id AND affiliate_id IN ($ph2) AND DATE(created_at)=CURDATE())";
} else {
    $mgClicksClicksAllTime = "0";
    $mgClicksClicksToday   = "0";
}

$smartlinks = $db->prepare("SELECT sl.*, u.username as affiliate_name,
    (SELECT COUNT(*) FROM smartlink_offers WHERE smartlink_id=sl.id) as offer_count,
    $mgClicksClicksAllTime as my_team_clicks,
    $mgClicksClicksToday   as my_team_clicks_today
    FROM smartlinks sl
    LEFT JOIN users u ON sl.affiliate_id=u.id
    WHERE $whereStr
    ORDER BY sl.type DESC, sl.created_at DESC");
$smartlinks->execute(array_merge($mgClicksParams, $mgClicksParams, $params));
$smartlinks = $smartlinks->fetchAll();

$activeOffers = $db->query("SELECT id, name, payout, geo_targets FROM offers WHERE status='active' ORDER BY name ASC")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Smartlinks</h1>
    <p>Generate affiliate-tagged smartlink URLs or create custom smartlinks for your managed affiliates.</p>
  </div>
  <?php if (!empty($myAffs) && !empty($activeOffers)): ?>
  <button type="button" class="btn btn-primary" data-modal="createSlModal">+ Create Custom Smartlink</button>
  <?php endif; ?>
</div>

<div class="alert alert-info" style="margin-bottom:20px">
  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
  <div>Smartlinks automatically route traffic to the best-performing offer based on GEO, device, and rotation rules. Click stats below reflect activity from <strong>your assigned affiliates</strong>.</div>
</div>

<?php if (empty($smartlinks)): ?>
<div class="empty-state" style="padding:80px">
  <svg viewBox="0 0 64 64" width="64" height="64"><path fill="none" stroke="currentColor" stroke-width="1.5" d="M30 34a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71M34 30a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>
  <h3>No smartlinks available</h3>
  <p>Create a custom smartlink for your affiliates or wait for global smartlinks.</p>
</div>
<?php else: ?>
<div style="display:flex;flex-direction:column;gap:16px">
  <?php foreach ($smartlinks as $sl): ?>
  <?php
    $baseSlUrl = getTrackingDomain() . '/s/' . $sl['slug'];
    $defaultAffId = $sl['type'] === 'custom' && !empty($sl['affiliate_id']) ? (int)$sl['affiliate_id'] : 0;
    $initialUrl = $defaultAffId > 0 ? ($baseSlUrl . '?aff_id=' . $defaultAffId . '&sub1={sub1}') : $baseSlUrl;
  ?>
  <div class="card">
    <div class="card-body">
      <div style="display:flex;align-items:start;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:16px">
        <div>
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;flex-wrap:wrap">
            <h3 style="font-size:16px;font-weight:700"><?= e($sl['name']) ?></h3>
            <span class="badge <?= $sl['type'] === 'global' ? 'badge-purple' : 'badge-info' ?>"><?= e($sl['type']) ?></span>
            <span class="badge badge-info" style="font-size:10px"><?= e($sl['rotation']) ?></span>
            <span class="badge badge-<?= e($sl['status']) ?>" style="font-size:10px"><?= e($sl['status']) ?></span>
            <?php if ($sl['type'] === 'custom' && $sl['affiliate_name']): ?>
            <span style="font-size:11px;color:var(--text-muted)">for @<?= e($sl['affiliate_name']) ?></span>
            <?php endif; ?>
          </div>
          <p style="font-size:13px;color:var(--text-muted);margin:0"><?= $sl['offer_count'] ?> offers in rotation</p>
        </div>
        <div style="display:flex;gap:18px;align-items:center;text-align:right">
          <div>
            <div style="font-size:18px;font-weight:700"><?= number_format($sl['my_team_clicks_today']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)">Team Clicks Today</div>
          </div>
          <div>
            <div style="font-size:18px;font-weight:700"><?= number_format($sl['my_team_clicks']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)">Team Clicks (All)</div>
          </div>
          <?php if ($sl['type'] === 'custom'): ?>
          <form method="POST" style="display:inline">
            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="toggle_custom">
            <input type="hidden" name="smartlink_id" value="<?= (int)$sl['id'] ?>">
            <button type="submit" class="btn btn-<?= $sl['status'] === 'active' ? 'warning' : 'success' ?> btn-xs"><?= $sl['status'] === 'active' ? 'Pause' : 'Resume' ?></button>
          </form>
          <?php endif; ?>
        </div>
      </div>

      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">
        <?php if ($sl['type'] === 'global' && !empty($myAffs)): ?>
        <div style="min-width:190px">
          <label style="font-size:11px;color:var(--text-muted);font-weight:600;margin-bottom:4px;display:block">Tag for Affiliate</label>
          <select class="form-select" style="height:36px;font-size:12px" onchange="updateSlUrl(<?= (int)$sl['id'] ?>, '<?= e(addslashes($baseSlUrl)) ?>', this.value)">
            <option value="">— Base Smartlink URL —</option>
            <?php foreach ($myAffs as $ma): ?>
            <option value="<?= (int)$ma['id'] ?>"><?= e($ma['username']) ?> (#<?= (int)$ma['id'] ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div style="flex:1;min-width:240px">
          <label style="font-size:11px;color:var(--text-muted);font-weight:600;margin-bottom:4px;display:block">Smartlink URL</label>
          <div class="copy-field">
            <input type="text" id="msl_<?= (int)$sl['id'] ?>" class="form-control mono" style="font-size:12px" value="<?= e($initialUrl) ?>" readonly>
            <button class="btn btn-secondary btn-sm" data-copy="msl_<?= (int)$sl['id'] ?>">Copy</button>
          </div>
        </div>
      </div>
      <p style="font-size:11px;color:var(--text-muted);margin-top:6px">Affiliates can append or replace <code>{sub1}</code>, <code>{sub2}</code> with their tracking macros.</p>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($myAffs) && !empty($activeOffers)): ?>
<!-- Create Custom Smartlink Modal -->
<div class="modal-overlay" id="createSlModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">Create Custom Smartlink</h3>
      <button type="button" class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="create_custom">
        <div class="form-row">
          <div class="form-group">
            <label>Affiliate *</label>
            <select name="affiliate_id" class="form-select" required>
              <option value="">— Select Affiliate —</option>
              <?php foreach ($myAffs as $ma): ?>
              <option value="<?= (int)$ma['id'] ?>"><?= e($ma['username']) ?> (<?= e($ma['email']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Rotation Mode</label>
            <select name="rotation" class="form-select">
              <option value="weighted">Weighted</option>
              <option value="round_robin">Round Robin</option>
              <option value="geo">GEO Targeted</option>
              <option value="device">Device Targeted</option>
              <option value="random">Random</option>
            </select>
          </div>
        </div>
        <div class="form-group">
          <label>Smartlink Name *</label>
          <input type="text" name="name" class="form-control" placeholder="e.g. US Mobile Dating Smartlink" required>
        </div>
        <div class="form-group">
          <label>Select Offers in Rotation *</label>
          <div style="max-height:220px;overflow-y:auto;border:1px solid var(--border);border-radius:8px;padding:10px;display:flex;flex-direction:column;gap:8px">
            <?php foreach ($activeOffers as $ao): ?>
            <label class="form-check" style="margin:0">
              <input type="checkbox" name="offer_ids[]" value="<?= (int)$ao['id'] ?>">
              <div class="form-check-indicator"></div>
              <span class="form-check-label" style="font-size:12px">
                <strong>#<?= (int)$ao['id'] ?> <?= e($ao['name']) ?></strong>
                <span style="color:var(--green);margin-left:6px"><?= formatMoney((float)$ao['payout']) ?></span>
                <?php if (!empty($ao['geo_targets'])): ?><span style="color:var(--text-muted);margin-left:6px">[<?= e($ao['geo_targets']) ?>]</span><?php endif; ?>
              </span>
            </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Create Smartlink</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
function updateSlUrl(slId, baseUrl, affId) {
  const inp = document.getElementById('msl_' + slId);
  if (!inp) return;
  inp.value = affId ? (baseUrl + '?aff_id=' + encodeURIComponent(affId) + '&sub1={sub1}') : baseUrl;
}
</script>
