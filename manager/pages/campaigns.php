<?php
$db = db();
$mgId = $user['id'];
$siteUrl = SITE_URL;
$canManageCampaigns = managerHasPerm($user, 'manage_campaigns');
$canSetCustomPayout = managerHasPerm($user, 'set_custom_payout');

// Handle campaign approval / status / custom payout actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    $camId  = (int)($_POST['campaign_id'] ?? 0);

    if (in_array($action, ['approve', 'reject', 'pause', 'resume', 'custom_cap'], true) && !$canManageCampaigns) {
        flash('danger', 'You do not have permission to manage campaign statuses or caps.');
        redirect('/manager/campaigns');
    }
    if ($action === 'custom_payout' && !$canSetCustomPayout) {
        flash('danger', 'You do not have permission to set custom affiliate payouts.');
        redirect('/manager/campaigns');
    }

    if ($camId > 0) {
        // Verify campaign belongs to one of this manager's assigned affiliates
        $chk = $db->prepare("SELECT c.*, o.name AS offer_name, o.revenue AS offer_revenue, o.payout AS offer_payout, o.payout_type AS offer_payout_type, u.username AS aff_username
            FROM campaigns c
            JOIN users u ON u.id = c.affiliate_id
            JOIN offers o ON o.id = c.offer_id
            WHERE c.id = ? AND u.manager_id = ?");
        $chk->execute([$camId, $mgId]);
        $cam = $chk->fetch();

        if (!$cam) {
            flash('danger', 'Campaign not found or not assigned to your affiliates.');
            redirect('/manager/campaigns');
        }

        if ($action === 'approve') {
            $db->prepare("UPDATE campaigns SET status='active', approved_by=?, approved_at=NOW() WHERE id=?")->execute([$mgId, $camId]);
            managerAuditLog($user, 'campaign.approve', 'campaign', $camId, ['status' => $cam['status']], ['status' => 'active'], 'Approved campaign for ' . $cam['aff_username']);
            notify((int)$cam['affiliate_id'], 'Campaign Approved', 'Your campaign for "' . $cam['offer_name'] . '" has been approved by your manager.', 'success');
            flash('success', 'Campaign #' . $camId . ' approved.');
        } elseif ($action === 'reject') {
            $db->prepare("UPDATE campaigns SET status='rejected' WHERE id=?")->execute([$camId]);
            managerAuditLog($user, 'campaign.reject', 'campaign', $camId, ['status' => $cam['status']], ['status' => 'rejected'], 'Rejected campaign for ' . $cam['aff_username']);
            notify((int)$cam['affiliate_id'], 'Campaign Rejected', 'Your campaign request for "' . $cam['offer_name'] . '" was rejected.', 'danger');
            flash('success', 'Campaign #' . $camId . ' rejected.');
        } elseif ($action === 'pause') {
            $db->prepare("UPDATE campaigns SET status='paused' WHERE id=?")->execute([$camId]);
            managerAuditLog($user, 'campaign.pause', 'campaign', $camId, ['status' => $cam['status']], ['status' => 'paused'], 'Paused campaign for ' . $cam['aff_username']);
            notify((int)$cam['affiliate_id'], 'Campaign Paused', 'Your campaign for "' . $cam['offer_name'] . '" has been paused by your manager.', 'warning');
            flash('success', 'Campaign #' . $camId . ' paused.');
        } elseif ($action === 'resume') {
            $db->prepare("UPDATE campaigns SET status='active' WHERE id=?")->execute([$camId]);
            managerAuditLog($user, 'campaign.resume', 'campaign', $camId, ['status' => $cam['status']], ['status' => 'active'], 'Resumed campaign for ' . $cam['aff_username']);
            notify((int)$cam['affiliate_id'], 'Campaign Resumed', 'Your campaign for "' . $cam['offer_name'] . '" is now active again.', 'success');
            flash('success', 'Campaign #' . $camId . ' resumed.');
        } elseif ($action === 'custom_payout') {
            if (($cam['offer_payout_type'] ?? '') === 'RevShare') {
                flash('warning', 'Custom flat payout cannot be set on RevShare offers.');
                redirect('/manager/campaigns');
            }
            $rawPayout = trim($_POST['custom_payout'] ?? '');
            if ($rawPayout === '') {
                $db->prepare("UPDATE campaigns SET custom_payout=NULL WHERE id=?")->execute([$camId]);
                managerAuditLog($user, 'campaign.custom_payout', 'campaign', $camId, ['custom_payout' => $cam['custom_payout']], ['custom_payout' => null], 'Reset custom payout to offer default');
                flash('success', 'Custom payout reset to offer default.');
            } else {
                $newPayout = round((float)$rawPayout, 4);
                $maxRev    = (float)($cam['offer_revenue'] ?? 0);
                if ($newPayout < 0) {
                    flash('danger', 'Custom payout cannot be negative.');
                } elseif ($maxRev > 0 && $newPayout > $maxRev) {
                    flash('danger', 'Custom payout (' . formatMoney($newPayout) . ') cannot exceed advertiser revenue (' . formatMoney($maxRev) . ').');
                } else {
                    $db->prepare("UPDATE campaigns SET custom_payout=? WHERE id=?")->execute([$newPayout, $camId]);
                    managerAuditLog($user, 'campaign.custom_payout', 'campaign', $camId, ['custom_payout' => $cam['custom_payout']], ['custom_payout' => $newPayout], 'Set custom payout for ' . $cam['aff_username']);
                    notify((int)$cam['affiliate_id'], 'Payout Updated', 'Your payout for "' . $cam['offer_name'] . '" has been updated to ' . formatMoney($newPayout) . '.', 'success');
                    flash('success', 'Custom payout set to ' . formatMoney($newPayout) . ' for ' . $cam['aff_username'] . '.');
                }
            }
        } elseif ($action === 'custom_cap') {
            $rawCap = trim($_POST['daily_cap'] ?? '');
            $newCap = $rawCap === '' ? null : max(0, (int)$rawCap);
            if ($newCap === 0) $newCap = null;
            $db->prepare("UPDATE campaigns SET daily_cap=? WHERE id=?")->execute([$newCap, $camId]);
            managerAuditLog($user, 'campaign.custom_cap', 'campaign', $camId, ['daily_cap' => $cam['daily_cap'] ?? null], ['daily_cap' => $newCap], 'Updated custom daily cap for ' . $cam['aff_username']);
            $capMsg = $newCap !== null ? ('Your daily conversion cap for "' . $cam['offer_name'] . '" has been set to ' . $newCap . '/day.') : ('Your custom daily cap for "' . $cam['offer_name'] . '" has been reset to the offer default.');
            notify((int)$cam['affiliate_id'], 'Daily Cap Updated', $capMsg, 'info');
            flash('success', $newCap !== null ? ("Custom daily cap set to {$newCap}/day for " . $cam['aff_username'] . '.') : 'Custom daily cap reset to offer default.');
        }
    }
    redirect('/manager/campaigns');
}

$filterStatus = $_GET['status'] ?? 'all';
if (!in_array($filterStatus, ['all', 'active', 'pending', 'paused', 'rejected'])) $filterStatus = 'all';
$affFilter = (int)($_GET['aff'] ?? 0);

// All affiliates assigned to this manager
$affIds = $db->prepare("SELECT id FROM users WHERE manager_id=?");
$affIds->execute([$mgId]);
$affIds = array_column($affIds->fetchAll(), 'id');

$campaigns = [];
$pendingCount = 0;
if (!empty($affIds)) {
    $placeholders = implode(',', array_fill(0, count($affIds), '?'));

    $pcStmt = $db->prepare("SELECT COUNT(*) FROM campaigns WHERE affiliate_id IN ($placeholders) AND status='pending'");
    $pcStmt->execute($affIds);
    $pendingCount = (int)$pcStmt->fetchColumn();

    $where = ["c.affiliate_id IN ($placeholders)"];
    $params = $affIds;

    if ($filterStatus !== 'all') { $where[] = "c.status=?"; $params[] = $filterStatus; }
    if ($affFilter > 0 && in_array($affFilter, $affIds)) { $where[] = "c.affiliate_id=?"; $params[] = $affFilter; }

    $whereStr = implode(' AND ', $where);
    $stmt = $db->prepare("SELECT c.*, o.name as offer_name, o.payout as offer_payout, o.revenue as offer_revenue, o.revshare_percentage as offer_revshare_percentage, o.payout_type,
        u.username as affiliate_name,
        (SELECT COUNT(*) FROM clicks cl WHERE cl.campaign_id=c.id AND DATE(cl.created_at)=CURDATE()) as clicks_today,
        (SELECT COUNT(*) FROM conversions cv WHERE cv.campaign_id=c.id AND cv.status!='auto_hidden') as total_conversions
        FROM campaigns c
        JOIN offers o ON c.offer_id=o.id
        JOIN users u ON c.affiliate_id=u.id
        WHERE $whereStr
        ORDER BY FIELD(c.status,'pending','active','paused','rejected'), c.created_at DESC LIMIT 500");
    $stmt->execute($params);
    $campaigns = $stmt->fetchAll();
}

// Affiliate list for filter dropdown
$affList = $db->prepare("SELECT id, username FROM users WHERE manager_id=? ORDER BY username");
$affList->execute([$mgId]);
$affList = $affList->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Affiliate Campaigns</h1>
    <p>Approve offer requests, set custom payout bumps, and manage tracking links for your affiliates.</p>
  </div>
  <?php if ($pendingCount > 0): ?>
  <a href="/manager/campaigns?status=pending" class="btn btn-warning btn-sm"><?= $pendingCount ?> Pending Approval</a>
  <?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 16px">
    <form method="GET" class="filter-bar">
      <select name="status" class="form-select" style="width:140px">
        <?php foreach (['all' => 'All Status', 'pending' => 'Pending', 'active' => 'Active', 'paused' => 'Paused', 'rejected' => 'Rejected'] as $k => $l): ?>
        <option value="<?= $k ?>" <?= $filterStatus === $k ? 'selected' : '' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (!empty($affList)): ?>
      <select name="aff" class="form-select" style="width:160px">
        <option value="">All Affiliates</option>
        <?php foreach ($affList as $a): ?>
        <option value="<?= $a['id'] ?>" <?= $affFilter === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['username']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/manager/campaigns" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th>Offer</th>
          <th>Affiliate</th>
          <th>Payout / Rev</th>
          <th>Status</th>
          <th>Clicks Today</th>
          <th>Total Convs</th>
          <th>Tracking Link</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($campaigns as $c): ?>
        <?php $trackLink = getTrackingDomain() . '/go/' . $c['id']; ?>
        <?php $effPayout = $c['custom_payout'] !== null ? (float)$c['custom_payout'] : (float)$c['offer_payout']; ?>
        <tr>
          <td>
            <div class="cell-primary"><?= e($c['offer_name']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)">
              <?= e($c['payout_type']) ?>
              <?php if (!empty($c['daily_cap'])): ?>
              · <span class="badge badge-warning" style="font-size:9px">Cap: <?= (int)$c['daily_cap'] ?>/day</span>
              <?php endif; ?>
            </div>
          </td>
          <td class="cell-primary"><?= e($c['affiliate_name']) ?></td>
          <td>
            <?php if (($c['payout_type'] ?? '') === 'RevShare'): ?>
            <div class="text-success fw-600">RevShare</div>
            <?php else: ?>
            <div class="text-success fw-600">
              <?= formatMoney($effPayout) ?>
              <?php if ($c['custom_payout'] !== null): ?>
              <span class="badge badge-purple" style="font-size:9px;margin-left:4px">Custom</span>
              <?php endif; ?>
            </div>
            <?php if (!empty($c['offer_revenue'])): ?>
            <div style="font-size:11px;color:var(--text-muted)">Rev: <?= formatMoney((float)$c['offer_revenue']) ?></div>
            <?php endif; ?>
            <?php endif; ?>
          </td>
          <td><span class="badge badge-<?= e($c['status']) ?>"><?= e($c['status']) ?></span></td>
          <td><?= number_format($c['clicks_today']) ?></td>
          <td><?= number_format($c['total_conversions']) ?></td>
          <td style="min-width:200px">
            <?php if ($c['status'] === 'active'): ?>
            <div class="copy-field" style="gap:4px">
              <input type="text" id="mgr_link_<?= $c['id'] ?>" class="form-control" style="font-size:11px" value="<?= e($trackLink) ?>" readonly>
              <button class="btn btn-secondary btn-xs" data-copy="mgr_link_<?= $c['id'] ?>">Copy</button>
            </div>
            <?php else: ?>
            <span style="font-size:11px;color:var(--text-muted)">Not active</span>
            <?php endif; ?>
          </td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <?php if ($canManageCampaigns): ?>
                <?php if ($c['status'] === 'pending'): ?>
                <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>"><button class="btn btn-success btn-xs">Approve</button></form>
                <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Reject this campaign request?">Reject</button></form>
                <?php elseif ($c['status'] === 'active'): ?>
                <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="pause"><input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>"><button class="btn btn-warning btn-xs">Pause</button></form>
                <?php elseif ($c['status'] === 'paused'): ?>
                <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="resume"><input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>"><button class="btn btn-success btn-xs">Resume</button></form>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($canManageCampaigns): ?>
              <button type="button" class="btn btn-info btn-xs" onclick="openCapModal(<?= (int)$c['id'] ?>, '<?= e(addslashes($c['offer_name'])) ?>', '<?= e(addslashes($c['affiliate_name'])) ?>', '<?= !empty($c['daily_cap']) ? (int)$c['daily_cap'] : '' ?>')">Cap</button>
              <?php endif; ?>
              <?php if ($canSetCustomPayout && ($c['payout_type'] ?? '') !== 'RevShare'): ?>
              <button type="button" class="btn btn-secondary btn-xs" onclick="openPayoutModal(<?= (int)$c['id'] ?>, '<?= e(addslashes($c['offer_name'])) ?>', '<?= e(addslashes($c['affiliate_name'])) ?>', '<?= $c['custom_payout'] !== null ? number_format((float)$c['custom_payout'], 2, '.', '') : '' ?>', <?= (float)$c['offer_payout'] ?>, <?= (float)($c['offer_revenue'] ?? 0) ?>)">Payout</button>
              <?php endif; ?>
              <?php if (!$canManageCampaigns && !$canSetCustomPayout): ?><span class="text-muted">—</span><?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($campaigns)): ?>
        <tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No campaigns found.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Custom Payout Modal -->
<div class="modal-overlay" id="payoutModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title">Custom Payout Bump</h3>
      <button type="button" class="modal-close" onclick="closePayoutModal()">&times;</button>
    </div>
    <div class="modal-body">
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px">
        Set a custom affiliate payout for <strong id="pmAff"></strong> on <strong id="pmOffer"></strong>.
      </p>
      <div class="alert alert-info" style="font-size:12px;margin-bottom:14px" id="pmInfo"></div>
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="custom_payout">
        <input type="hidden" name="campaign_id" id="pmCamId" value="">
        <div class="form-group">
          <label>Custom Payout (USD) <small style="color:var(--text-muted)">(leave blank to reset to default)</small></label>
          <input type="number" step="0.01" min="0" name="custom_payout" id="pmInput" class="form-control" placeholder="e.g. 4.50">
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary" onclick="closePayoutModal()">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Payout</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function openPayoutModal(camId, offer, aff, curCustom, defPayout, advRev) {
  document.getElementById('pmCamId').value = camId;
  document.getElementById('pmOffer').textContent = offer;
  document.getElementById('pmAff').textContent = aff;
  document.getElementById('pmInput').value = curCustom;
  if (advRev > 0) document.getElementById('pmInput').max = advRev;
  else document.getElementById('pmInput').removeAttribute('max');
  document.getElementById('pmInfo').innerHTML = 'Default Offer Payout: <strong>$' + defPayout.toFixed(2) + '</strong>' + (advRev > 0 ? ' · Max Allowed (Advertiser Rev): <strong>$' + advRev.toFixed(2) + '</strong>' : '');
  document.getElementById('payoutModal').classList.add('open');
}
function closePayoutModal() {
  document.getElementById('payoutModal').classList.remove('open');
}
function openCapModal(camId, offer, aff, curCap) {
  document.getElementById('cmCamId').value = camId;
  document.getElementById('cmOffer').textContent = offer;
  document.getElementById('cmAff').textContent = aff;
  document.getElementById('cmInput').value = curCap;
  document.getElementById('capModal').classList.add('open');
}
</script>

<!-- Custom Daily Cap Modal -->
<div class="modal-overlay" id="capModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title">Affiliate Test / Daily Cap</h3>
      <button type="button" class="modal-close" onclick="document.getElementById('capModal').classList.remove('open')">&times;</button>
    </div>
    <div class="modal-body">
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px">
        Set a custom daily conversion cap for <strong id="cmAff"></strong> on <strong id="cmOffer"></strong>.
      </p>
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="custom_cap">
        <input type="hidden" name="campaign_id" id="cmCamId" value="">
        <div class="form-group">
          <label>Daily Cap <small style="color:var(--text-muted)">(leave blank or 0 to reset to offer default)</small></label>
          <input type="number" step="1" min="0" name="daily_cap" id="cmInput" class="form-control" placeholder="e.g. 20">
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary" onclick="document.getElementById('capModal').classList.remove('open')">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Cap</button>
        </div>
      </form>
    </div>
  </div>
</div>
