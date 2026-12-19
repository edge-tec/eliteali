<?php
$db = db();

// Lazy-run Enterprise Phase 2 migration
require_once __DIR__ . '/../../core/migrations/v20261119_02_enterprise_phase2.php';
try { run_migration_v20261119_02(); } catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/smartlinks'); }
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $name = trim($_POST['name'] ?? '');
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9_-]/', '-', $_POST['slug'] ?? $name)));
        $affiliateId = (int)($_POST['affiliate_id'] ?? 0) ?: null;
        $type = $_POST['type'] ?? 'custom';
        $rotation = $_POST['rotation'] ?? 'weighted';
        $fallbackUrl = normalizeRedirectUrl($_POST['fallback_url'] ?? '') ?: null;
        $id = (int)($_POST['id'] ?? 0);

        if ($id) {
            $db->prepare("UPDATE smartlinks SET name=?, slug=?, affiliate_id=?, type=?, rotation=?, fallback_url=? WHERE id=?")->execute([$name, $slug, $affiliateId, $type, $rotation, $fallbackUrl, $id]);
            $smId = $id;
        } else {
            $db->prepare("INSERT INTO smartlinks (name, slug, affiliate_id, type, rotation, fallback_url) VALUES (?,?,?,?,?,?)")->execute([$name, $slug, $affiliateId, $type, $rotation, $fallbackUrl]);
            $smId = $db->lastInsertId();
        }

        // Save offer assignments
        if ($smId) {
            $db->prepare("DELETE FROM smartlink_offers WHERE smartlink_id=?")->execute([$smId]);
            $offerIds = $_POST['offer_ids'] ?? [];
            $weights = $_POST['weights'] ?? [];
            foreach ($offerIds as $i => $offerId) {
                if ($offerId) {
                    $db->prepare("INSERT INTO smartlink_offers (smartlink_id, offer_id, weight) VALUES (?,?,?)")->execute([$smId, $offerId, $weights[$i] ?? 100]);
                }
            }
        }
        flash('success', 'Smartlink saved.');
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $db->prepare("DELETE FROM smartlinks WHERE id=?")->execute([$id]);
        $db->prepare("DELETE FROM smartlink_offers WHERE smartlink_id=?")->execute([$id]);
        flash('success', 'Smartlink deleted.');
    } elseif ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $db->prepare("UPDATE smartlinks SET status=CASE WHEN status='active' THEN 'paused' ELSE 'active' END WHERE id=?")->execute([$id]);
    } elseif ($action === 'optimize_epc') {
        try {
            require_once __DIR__ . '/../../core/services/SmartlinkOptimizerService.php';
            $optRes = (new SmartlinkOptimizerService($db))->optimizeAll(7, 10);
            $upd = (int)($optRes['updated'] ?? 0);
            flash('success', $upd > 0
                ? "Smartlink Auto-EPC AI optimized {$upd} offer routing weight(s) based on live 7-day EPC."
                : 'Smartlink Auto-EPC AI checked all active smartlinks — weights are already optimal or awaiting sufficient clicks.');
        } catch (Throwable $e) {
            flash('danger', 'EPC optimization failed: ' . $e->getMessage());
        }
    }
    redirect('/admin/smartlinks');
}

$smartlinks = $db->query("SELECT sl.*, u.username as affiliate_name, (SELECT COUNT(*) FROM smartlink_offers WHERE smartlink_id=sl.id) as offer_count, (SELECT COUNT(*) FROM clicks WHERE smartlink_id=sl.id AND DATE(created_at)=CURDATE()) as clicks_today FROM smartlinks sl LEFT JOIN users u ON sl.affiliate_id=u.id ORDER BY sl.created_at DESC")->fetchAll();

$slOffersMap = [];
try {
    foreach ($db->query("SELECT smartlink_id, offer_id, weight FROM smartlink_offers ORDER BY id ASC")->fetchAll() as $row) {
        $slOffersMap[(int)$row['smartlink_id']][] = ['offer_id' => (int)$row['offer_id'], 'weight' => (int)$row['weight']];
    }
} catch (Exception $e) {}

$affiliates = $db->query("SELECT id, username FROM users WHERE role='affiliate' AND status='active' ORDER BY username")->fetchAll();
$activeOffers = $db->query("SELECT id, name, payout FROM offers WHERE status='active' ORDER BY name")->fetchAll();
$siteUrl = SITE_URL;
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Smartlinks</h1>
    <p>Create global and custom smartlinks with intelligent offer rotation.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <form method="POST" style="margin:0">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="optimize_epc">
      <button type="submit" class="btn btn-secondary">⚡ Auto-Optimize EPC Weights</button>
    </form>
    <button class="btn btn-primary" data-modal="slModal" onclick="resetSLForm()">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      New Smartlink
    </button>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr>
        <th>Name</th>
        <th>Type</th>
        <th>Affiliate</th>
        <th>Offers</th>
        <th>Rotation</th>
        <th>Status</th>
        <th>Today Clicks</th>
        <th>Tracking URL</th>
        <th>Actions</th>
      </tr></thead>
      <tbody>
        <?php if (empty($smartlinks)): ?>
        <tr><td colspan="9"><div class="empty-state" style="padding:32px"><p>No smartlinks yet. Create your first smartlink!</p></div></td></tr>
        <?php else: ?>
        <?php foreach ($smartlinks as $sl): ?>
        <?php $slUrl = getTrackingDomain() . '/s/' . $sl['slug']; ?>
        <tr>
          <td class="cell-primary"><?= e($sl['name']) ?></td>
          <td><span class="badge <?= $sl['type'] === 'global' ? 'badge-purple' : 'badge-info' ?>"><?= e($sl['type']) ?></span></td>
          <td class="text-muted"><?= e($sl['affiliate_name'] ?? 'Global') ?></td>
          <td><?= $sl['offer_count'] ?> offers</td>
          <td class="text-muted" style="font-size:12px"><?= e($sl['rotation']) ?></td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= $sl['id'] ?>">
              <button type="submit" class="badge badge-<?= e($sl['status']) ?>" style="cursor:pointer;border:none"><?= e($sl['status']) ?></button>
            </form>
          </td>
          <td><?= number_format($sl['clicks_today']) ?></td>
          <td>
            <div class="copy-field" style="max-width:260px">
              <input type="text" id="link_<?= $sl['id'] ?>" class="form-control" value="<?= e($slUrl) ?>" readonly style="font-size:11px">
              <button class="btn btn-secondary btn-sm" data-copy="link_<?= $sl['id'] ?>">Copy</button>
            </div>
          </td>
          <td>
            <div style="display:flex;gap:4px">
              <button class="btn btn-secondary btn-xs" onclick='editSL(<?= json_encode($sl) ?>)'>Edit</button>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $sl['id'] ?>">
                <button class="btn btn-danger btn-xs" data-confirm="Delete this smartlink?">Del</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Smartlink Modal -->
<div class="modal-overlay" id="slModal">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3 class="modal-title" id="slModalTitle">New Smartlink</h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading id="slForm">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="slId" value="">

        <div class="form-row">
          <div class="form-group">
            <label>Smartlink Name *</label>
            <input type="text" name="name" id="slName" class="form-control" required>
          </div>
          <div class="form-group">
            <label>Slug (URL-friendly) *</label>
            <input type="text" name="slug" id="slSlug" class="form-control" pattern="[a-zA-Z0-9_-]+" required>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Type</label>
            <select name="type" id="slType" class="form-select">
              <option value="global">Global (all affiliates)</option>
              <option value="custom">Custom (specific affiliate)</option>
            </select>
          </div>
          <div class="form-group">
            <label>Affiliate (for custom type)</label>
            <select name="affiliate_id" id="slAffiliate" class="form-select">
              <option value="">— Select Affiliate —</option>
              <?php foreach ($affiliates as $aff): ?>
              <option value="<?= $aff['id'] ?>"><?= e($aff['username']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Rotation & Optimization Algorithm</label>
            <select name="rotation" id="slRotation" class="form-select">
              <option value="epc_auto">⚡ Auto-Optimize (Highest EPC)</option>
              <option value="cr_auto">🎯 Auto-Optimize (Highest CR %)</option>
              <option value="weighted">Weighted Random</option>
              <option value="round_robin">Round Robin</option>
              <option value="random">Pure Random</option>
              <option value="geo">Geo-based Priority</option>
              <option value="device">Device-based Priority</option>
            </select>
          </div>
          <div class="form-group">
            <label>Fallback URL <small style="color:var(--text-muted)">(when all offers cap/mismatch)</small></label>
            <input type="url" name="fallback_url" id="slFallbackUrl" class="form-control" placeholder="https://example.com/fallback">
          </div>
        </div>

        <div class="card" style="margin-top:8px">
          <div class="card-header">
            <span class="card-title">Offers Rotation</span>
            <button type="button" class="btn btn-secondary btn-sm" onclick="addOfferRow()">+ Add Offer</button>
          </div>
          <div class="card-body">
            <div id="offerRows">
              <div class="form-row offer-row" style="align-items:end;grid-template-columns:1fr 120px auto">
                <div class="form-group" style="margin-bottom:0">
                  <label>Offer</label>
                  <select name="offer_ids[]" class="form-select">
                    <option value="">— Select Offer —</option>
                    <?php foreach ($activeOffers as $o): ?>
                    <option value="<?= $o['id'] ?>"><?= e($o['name']) ?> (<?= formatMoney($o['payout']) ?>)</option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="form-group" style="margin-bottom:0">
                  <label>Weight (%)</label>
                  <input type="number" name="weights[]" class="form-control" value="100" min="1" max="1000">
                </div>
                <button type="button" class="btn btn-danger btn-sm btn-icon" onclick="this.closest('.offer-row').remove()">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
              </div>
            </div>
          </div>
        </div>

        <div class="modal-footer" style="padding:0;border:none;margin-top:20px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Smartlink</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
const offerOptions = <?= json_encode($activeOffers) ?>;

function resetSLForm() {
  document.getElementById('slModalTitle').textContent = 'New Smartlink';
  document.getElementById('slForm').reset();
  document.getElementById('slId').value = '';
  document.getElementById('offerRows').innerHTML = getOfferRow();
}

function getOfferRow(offerId = '', weight = 100) {
  const opts = offerOptions.map(o => `<option value="${o.id}" ${o.id == offerId ? 'selected' : ''}>${o.name} ($${parseFloat(o.payout).toFixed(2)})</option>`).join('');
  return `<div class="form-row offer-row" style="align-items:end;grid-template-columns:1fr 120px auto;margin-bottom:10px">
    <div class="form-group" style="margin-bottom:0">
      <label>Offer</label>
      <select name="offer_ids[]" class="form-select"><option value="">— Select Offer —</option>${opts}</select>
    </div>
    <div class="form-group" style="margin-bottom:0">
      <label>Weight</label>
      <input type="number" name="weights[]" class="form-control" value="${weight}" min="1" max="1000">
    </div>
    <button type="button" class="btn btn-danger btn-sm btn-icon" onclick="this.closest('.offer-row').remove()" style="margin-top:20px">
      <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
    </button>
  </div>`;
}

function addOfferRow() {
  document.getElementById('offerRows').insertAdjacentHTML('beforeend', getOfferRow());
}

const slOffersMap = <?= json_encode($slOffersMap) ?>;

function editSL(sl) {
  document.getElementById('slModalTitle').textContent = 'Edit Smartlink';
  document.getElementById('slId').value = sl.id;
  document.getElementById('slName').value = sl.name;
  document.getElementById('slSlug').value = sl.slug;
  document.getElementById('slType').value = sl.type;
  document.getElementById('slAffiliate').value = sl.affiliate_id || '';
  document.getElementById('slRotation').value = sl.rotation;
  document.getElementById('slFallbackUrl').value = sl.fallback_url || '';
  const assigned = slOffersMap[sl.id] || [];
  document.getElementById('offerRows').innerHTML = assigned.length
    ? assigned.map(o => getOfferRow(o.offer_id, o.weight)).join('')
    : getOfferRow();
  App.openModal('slModal');
}

// Auto-slug from name
document.getElementById('slName')?.addEventListener('input', function() {
  const slug = document.getElementById('slId').value;
  if (!slug) {
    document.getElementById('slSlug').value = this.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
  }
});
</script>
