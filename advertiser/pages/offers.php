<?php
$db = db();
$advId = $user['id'];

// Lazy-add revshare_percentage column if missing (older installs).
try { $db->query("SELECT revshare_percentage FROM offers LIMIT 0"); }
catch (Exception $e) {
    try { $db->exec("ALTER TABLE offers ADD COLUMN `revshare_percentage` DECIMAL(5,2) NOT NULL DEFAULT 0.00"); }
    catch (Exception $e2) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $payoutType = $_POST['payout_type'] ?? 'CPA';
        $isRev      = ($payoutType === 'RevShare');
        $rawPct     = $_POST['revshare_percentage'] ?? '';
        if ($isRev && ($rawPct === '' || !is_numeric($rawPct) || (float)$rawPct < 0 || (float)$rawPct > 100)) {
            flash('danger', 'RevShare percentage must be a number between 0 and 100.');
            redirect('/advertiser/offers');
        }
        $rsPct      = validateRevSharePercentage($rawPct);
        $payoutVal  = $isRev ? 0.0 : (float)($_POST['payout'] ?? 0);
        $revenueVal = (float)($_POST['revenue'] ?? 0);
        $data = [
            trim($_POST['name']),
            trim($_POST['description'] ?? ''),
            trim($_POST['preview_url'] ?? ''),
            normalizeRedirectUrl($_POST['tracking_url'] ?? ''),
            $payoutVal,
            $revenueVal,
            $rsPct,
            $payoutType,
            trim($_POST['category'] ?? ''),
            trim($_POST['geo_targets'] ?? ''),
            'pending',
            $_POST['daily_cap'] ?: null,
            $_POST['monthly_cap'] ?: null,
            trim($_POST['postback_url'] ?? ''),
        ];
        if ($id) {
            $db->prepare("UPDATE offers SET name=?, description=?, preview_url=?, tracking_url=?, payout=?, revenue=?, revshare_percentage=?, payout_type=?, category=?, geo_targets=?, status=?, daily_cap=?, monthly_cap=?, postback_url=? WHERE id=? AND advertiser_id=?")->execute(array_merge($data, [$id, $advId]));
        } else {
            $db->prepare("INSERT INTO offers (name, description, preview_url, tracking_url, payout, revenue, revshare_percentage, payout_type, category, geo_targets, status, daily_cap, monthly_cap, postback_url, advertiser_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute(array_merge($data, [$advId]));
        }
        flash('success', 'Offer saved. Admin will review it before activation.');
    }
    redirect('/advertiser/offers');
}

$offers = $db->prepare("SELECT o.*, (SELECT COUNT(*) FROM campaigns c WHERE c.offer_id=o.id AND c.status='active') as affiliates FROM offers o WHERE o.advertiser_id=? ORDER BY o.created_at DESC");
$offers->execute([$advId]);
$offers = $offers->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left"><h1>My Offers</h1><p>Create and manage your CPA offers.</p></div>
  <button class="btn btn-primary" data-modal="offerModal" onclick="document.getElementById('offerForm').reset();document.getElementById('offerId').value=''">
    + New Offer
  </button>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Offer</th><th>Payout</th><th>Type</th><th>Affiliates</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($offers as $o): ?>
        <tr>
          <td><div class="cell-primary"><?= e($o['name']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($o['category'] ?: '—') ?></div></td>
          <td class="text-success fw-600">
            <?php if (($o['payout_type'] ?? '') === 'RevShare'): ?>
              <?= formatPercent((float)($o['revshare_percentage'] ?? 0)) ?>
            <?php else: ?>
              <?= formatMoney($o['payout']) ?>
            <?php endif; ?>
          </td>
          <td><span class="badge badge-info"><?= e($o['payout_type']) ?></span></td>
          <td><?= $o['affiliates'] ?> running</td>
          <td><span class="badge badge-<?= e($o['status']) ?>"><?= e($o['status']) ?></span></td>
          <td>
            <button class="btn btn-secondary btn-xs" onclick='editOffer(<?= json_encode($o) ?>)'>Edit</button>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($offers)): ?><tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No offers yet. Create your first offer!</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal-overlay" id="offerModal">
  <div class="modal modal-lg">
    <div class="modal-header"><h3 class="modal-title">Create/Edit Offer</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading id="offerForm">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="offerId" value="">
        <div class="form-group"><label>Offer Name *</label><input type="text" name="name" id="offerName" class="form-control" required></div>
        <div class="form-group"><label>Tracking URL * <span style="font-weight:400;color:var(--text-muted)">(use <code>{click_id}</code> to pass our tracking ID to your landing page)</span></label><input type="url" name="tracking_url" id="offerUrl" class="form-control" placeholder="https://lander.com/?cid={click_id}" required></div>
        <div class="form-row">
          <div class="form-group"><label>Type</label>
            <select name="payout_type" id="offerPayoutType" class="form-select" onchange="advToggleRevShare()">
              <option>CPA</option>
              <option>CPL</option>
              <option>CPS</option>
              <option>CPC</option>
              <option>RevShare</option>
            </select>
          </div>
          <div class="form-group" id="advFixedPayoutGroup">
            <label>Payout ($)</label>
            <input type="number" step="0.01" min="0" name="payout" id="offerPayout" class="form-control" value="0">
          </div>
          <div class="form-group" id="advRevShareGroup" style="display:none">
            <label>RevShare % *</label>
            <input type="number" step="0.01" min="0" max="100" name="revshare_percentage" id="offerRevSharePct" class="form-control" value="0">
            <small style="color:var(--text-muted);font-size:11px">Affiliate payout = (Revenue × this %) ÷ 100. Must be 0–100.</small>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Advertiser Revenue ($) <small style="color:var(--text-muted)">(per conversion — required for RevShare)</small></label>
            <input type="number" step="0.01" min="0" name="revenue" id="offerRevenue" class="form-control" value="0">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Category</label><input type="text" name="category" id="offerCat" class="form-control"></div>
          <div class="form-group"><label>GEO Targets (e.g. US,GB)</label><input type="text" name="geo_targets" id="offerGeo" class="form-control"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Daily Cap</label><input type="number" name="daily_cap" id="offerDailyCap" class="form-control"></div>
          <div class="form-group"><label>Monthly Cap</label><input type="number" name="monthly_cap" id="offerMonthlyCap" class="form-control"></div>
        </div>
        <div class="form-group"><label>Preview URL</label><input type="url" name="preview_url" id="offerPreview" class="form-control"></div>

        <!-- S2S Postback instructions for the advertiser -->
        <div style="background:var(--bg-secondary);border:1px solid var(--border-color);border-radius:8px;padding:14px;margin-bottom:16px">
          <p style="font-size:12px;font-weight:600;color:var(--text-primary);margin:0 0 6px">📡 Your S2S Postback URL — fire this when a conversion happens</p>
          <p style="font-size:11px;color:var(--text-muted);margin:0 0 8px">Configure your tracker/network to fire this URL when a conversion is recorded on your side. Replace <code>{click_id}</code> with the value you received from our tracking URL.</p>
          <div style="display:flex;align-items:center;gap:8px">
            <code id="s2sPostbackUrl" style="flex:1;background:var(--bg-primary);border:1px solid var(--border-color);border-radius:6px;padding:8px 10px;font-size:11px;color:var(--cyan);word-break:break-all"><?= getTrackingDomain() ?>/postback/?click_id={click_id}&status=approved&payout={payout}&transaction_id={transaction_id}</code>
            <button type="button" class="btn btn-secondary btn-xs" onclick="navigator.clipboard.writeText(document.getElementById('s2sPostbackUrl').textContent)">Copy</button>
          </div>
          <p style="font-size:11px;color:var(--text-muted);margin:8px 0 0">Parameters: <code>click_id</code> (required), <code>status</code> (approved/pending/rejected), <code>payout</code>, <code>transaction_id</code> (for dedup)</p>
        </div>

        <div class="form-group">
          <label>Your Notification Postback URL <span style="font-weight:400;color:var(--text-muted)">(optional — we'll fire this URL to notify you when we record a conversion)</span></label>
          <input type="url" name="postback_url" id="offerPostback" class="form-control" placeholder="https://yoursystem.com/postback?tid={transaction_id}&status={status}">
          <small style="color:var(--text-muted)">Available macros: <code>{click_id}</code> <code>{transaction_id}</code> <code>{payout}</code> <code>{status}</code> <code>{sub1}</code>–<code>{sub5}</code></small>
        </div>
        <div class="form-group"><label>Description</label><textarea name="description" id="offerDesc" class="form-control" rows="3"></textarea></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Submit Offer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function advToggleRevShare() {
  var t   = document.getElementById('offerPayoutType').value;
  var isR = (t === 'RevShare');
  document.getElementById('advFixedPayoutGroup').style.display  = isR ? 'none' : '';
  document.getElementById('advRevShareGroup').style.display     = isR ? '' : 'none';
  document.getElementById('offerPayout').required = !isR;
  document.getElementById('offerRevSharePct').required = isR;
}
function editOffer(o) {
  document.getElementById('offerId').value = o.id;
  document.getElementById('offerName').value = o.name;
  document.getElementById('offerUrl').value = o.tracking_url;
  document.getElementById('offerPayout').value = o.payout;
  document.getElementById('offerPayoutType').value = o.payout_type;
  document.getElementById('offerRevSharePct').value = o.revshare_percentage || 0;
  document.getElementById('offerRevenue').value = o.revenue || 0;
  document.getElementById('offerCat').value = o.category || '';
  document.getElementById('offerGeo').value = o.geo_targets || '';
  document.getElementById('offerDailyCap').value = o.daily_cap || '';
  document.getElementById('offerMonthlyCap').value = o.monthly_cap || '';
  document.getElementById('offerPreview').value = o.preview_url || '';
  document.getElementById('offerPostback').value = o.postback_url || '';
  document.getElementById('offerDesc').value = o.description || '';
  advToggleRevShare();
  App.openModal('offerModal');
}
// Apply correct visibility on initial load (and on dropdown change above)
advToggleRevShare();
</script>
