<?php
$db = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    $camId = (int)($_POST['id'] ?? 0);
    if ($action === 'approve' && $camId) {
        $db->prepare("UPDATE campaigns SET status='active', approved_by=?, approved_at=NOW() WHERE id=?")->execute([$user['id'], $camId]);
        $s = $db->prepare("SELECT c.*, u.id as aff_id, u.username, u.email, o.id as offer_id, o.name as offer_name, o.payout, o.payout_type FROM campaigns c JOIN users u ON c.affiliate_id=u.id JOIN offers o ON c.offer_id=o.id WHERE c.id=?");
        $s->execute([$camId]);
        $cam = $s->fetch();
        if ($cam) {
            notify($cam['aff_id'], 'Campaign Approved', 'Your campaign for "' . $cam['offer_name'] . '" has been approved!', 'success');
            try { Mailer::sendOfferApproved(['username'=>$cam['username'],'email'=>$cam['email']], ['id'=>$cam['offer_id'],'name'=>$cam['offer_name']]); } catch (Exception $e) {}
        }
        flash('success', 'Campaign approved.');
    } elseif ($action === 'reject' && $camId) {
        $s = $db->prepare("SELECT c.*, u.username, u.email, o.id as offer_id, o.name as offer_name FROM campaigns c JOIN users u ON c.affiliate_id=u.id JOIN offers o ON c.offer_id=o.id WHERE c.id=?");
        $s->execute([$camId]);
        $cam = $s->fetch();
        $db->prepare("UPDATE campaigns SET status='rejected' WHERE id=?")->execute([$camId]);
        if ($cam) {
            notify((int)$cam['affiliate_id'], 'Campaign Rejected', 'Your campaign for "' . $cam['offer_name'] . '" has been declined.', 'danger');
            try { Mailer::sendOfferRejected(['username'=>$cam['username'],'email'=>$cam['email']], ['id'=>$cam['offer_id'],'name'=>$cam['offer_name']]); } catch (Exception $e) {}
        }
        flash('success', 'Campaign rejected.');
    } elseif ($action === 'pause' && $camId) {
        $db->prepare("UPDATE campaigns SET status='paused' WHERE id=?")->execute([$camId]);
    } elseif ($action === 'activate' && $camId) {
        $db->prepare("UPDATE campaigns SET status='active' WHERE id=?")->execute([$camId]);
    } elseif ($action === 'update_payout' && $camId) {
        $customPayout = $_POST['custom_payout'] ?: null;
        $db->prepare("UPDATE campaigns SET custom_payout=? WHERE id=?")->execute([$customPayout, $camId]);
        flash('success', 'Payout updated.');
    } elseif ($action === 'add') {
        $affId = (int)($_POST['affiliate_id'] ?? 0);
        $offId = (int)($_POST['offer_id'] ?? 0);
        if ($affId && $offId) {
            $existing = $db->prepare("SELECT id FROM campaigns WHERE affiliate_id=? AND offer_id=?");
            $existing->execute([$affId, $offId]);
            if ($existing->fetch()) {
                flash('warning', 'A campaign already exists for this affiliate and offer.');
            } else {
                $db->prepare("INSERT INTO campaigns (offer_id, affiliate_id, status, approved_by, approved_at) VALUES (?, ?, 'active', ?, NOW())")
                   ->execute([$offId, $affId, $user['id']]);
                flash('success', 'Tracking link (campaign) created successfully.');
            }
        } else {
            flash('danger', 'Please select both an affiliate and an offer.');
        }
    }
    redirect('/admin/campaigns');
}

$filterStatus = $_GET['status'] ?? 'all';
$filterStatus = in_array($filterStatus, ['all', 'active', 'pending', 'paused', 'rejected']) ? $filterStatus : 'all';
$where = $filterStatus !== 'all' ? "WHERE c.status='$filterStatus'" : '';

try {
    $campaigns = $db->query("SELECT c.*, o.name as offer_name, o.payout as offer_payout, o.payout_type, o.revshare_percentage as offer_revshare_percentage, u.username as affiliate_name, adv.username as advertiser_name,
        (SELECT COUNT(*) FROM clicks cl WHERE cl.campaign_id=c.id AND DATE(cl.created_at)=CURDATE()) as clicks_today,
        (SELECT COUNT(*) FROM conversions cv WHERE cv.campaign_id=c.id) as total_conversions,
        (SELECT COALESCE(SUM(cv.payout),0) FROM conversions cv WHERE cv.campaign_id=c.id AND cv.status='approved') as total_earned
        FROM campaigns c JOIN offers o ON c.offer_id=o.id JOIN users u ON c.affiliate_id=u.id LEFT JOIN users adv ON o.advertiser_id=adv.id $where ORDER BY c.created_at DESC LIMIT 200")->fetchAll();
} catch (PDOException $e) {
    $campaigns = $db->query("SELECT c.*, o.name as offer_name, o.payout as offer_payout, o.payout_type, 0 as offer_revshare_percentage, u.username as affiliate_name, adv.username as advertiser_name,
        (SELECT COUNT(*) FROM clicks cl WHERE cl.campaign_id=c.id AND DATE(cl.created_at)=CURDATE()) as clicks_today,
        (SELECT COUNT(*) FROM conversions cv WHERE cv.campaign_id=c.id) as total_conversions,
        (SELECT COALESCE(SUM(cv.payout),0) FROM conversions cv WHERE cv.campaign_id=c.id AND cv.status='approved') as total_earned
        FROM campaigns c JOIN offers o ON c.offer_id=o.id JOIN users u ON c.affiliate_id=u.id LEFT JOIN users adv ON o.advertiser_id=adv.id $where ORDER BY c.created_at DESC LIMIT 200")->fetchAll();
}

$pending = (int)$db->query("SELECT COUNT(*) FROM campaigns WHERE status='pending'")->fetchColumn();

// Fetch data for the 'Add Tracking Link' modal
$activeAffiliates = $db->query("SELECT id, username FROM users WHERE role='affiliate' AND status='active' ORDER BY username ASC")->fetchAll();
$activeOffers = $db->query("SELECT id, name FROM offers WHERE status='active' ORDER BY name ASC")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Campaigns</h1>
    <p>Manage offer-affiliate campaign assignments.</p>
  </div>
  <div style="display:flex; gap:10px; align-items:center;">
    <?php if ($pending): ?>
    <span style="padding:8px 14px;background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.2);border-radius:8px;font-size:13px;color:var(--yellow)"><?= $pending ?> pending approval</span>
    <?php endif; ?>
    <button class="btn btn-primary" data-modal="addCampaignModal">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      New Tracking Link
    </button>
  </div>
</div>

<div class="tabs" style="margin-bottom:16px">
  <?php foreach (['all' => 'All', 'active' => 'Active', 'pending' => 'Pending', 'paused' => 'Paused', 'rejected' => 'Rejected'] as $k => $l): ?>
  <a href="?status=<?= $k ?>" class="tab-btn <?= $filterStatus === $k ? 'active' : '' ?>"><?= $l ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Offer</th><th>Affiliate</th><th>Payout</th><th>Custom Payout</th><th>Status</th><th>Clicks Today</th><th>Total Convs</th><th>Total Earned</th><th>Tracking Link</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($campaigns as $c): ?>
        <?php $trackLink = getTrackingDomain() . '/go/' . $c['id']; ?>
        <tr>
          <td><div class="cell-primary"><?= e($c['offer_name']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($c['payout_type']) ?></div></td>
          <td><?= e($c['affiliate_name']) ?></td>
          <td class="text-success">
            <?php if (($c['payout_type'] ?? '') === 'RevShare'): ?>
              <?= formatPercent((float)($c['offer_revshare_percentage'] ?? 0)) ?>
            <?php else: ?>
              <?= formatMoney($c['offer_payout']) ?>
            <?php endif; ?>
          </td>
          <td>
            <form method="POST" style="display:flex;gap:4px;align-items:center" id="payoutForm<?= $c['id'] ?>">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="update_payout">
              <input type="hidden" name="id" value="<?= $c['id'] ?>">
              <input type="number" step="0.01" name="custom_payout" class="form-control" value="<?= $c['custom_payout'] ?: '' ?>" placeholder="Default" style="width:90px;font-size:12px">
              <button type="submit" class="btn btn-secondary btn-xs">Set</button>
            </form>
          </td>
          <td><span class="badge badge-<?= e($c['status']) ?>"><?= e($c['status']) ?></span></td>
          <td><?= number_format($c['clicks_today']) ?></td>
          <td><?= number_format($c['total_conversions']) ?></td>
          <td class="text-success"><?= formatMoney($c['total_earned']) ?></td>
          <td style="min-width:200px">
            <?php if ($c['status'] === 'active'): ?>
            <div class="copy-field" style="gap:4px">
              <input type="text" id="adm_link_<?= $c['id'] ?>" class="form-control" style="font-size:11px" value="<?= e($trackLink) ?>" readonly>
              <button class="btn btn-secondary btn-xs" data-copy="adm_link_<?= $c['id'] ?>">Copy</button>
            </div>
            <?php else: ?>
            <span style="font-size:11px;color:var(--text-muted)">—</span>
            <?php endif; ?>
          </td>
          <td>
            <div style="display:flex;gap:4px">
              <?php if ($c['status'] === 'pending'): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-success btn-xs">Approve</button></form>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-danger btn-xs">Reject</button></form>
              <?php elseif ($c['status'] === 'active'): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="pause"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-warning btn-xs">Pause</button></form>
              <?php elseif (in_array($c['status'], ['paused', 'rejected'])): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="activate"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-success btn-xs">Activate</button></form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($campaigns)): ?><tr><td colspan="10"><div class="empty-state" style="padding:32px"><p>No campaigns found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add Campaign / Tracking Link Modal -->
<div class="modal-overlay" id="addCampaignModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title">New Tracking Link</h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="add">
        
        <div class="form-group">
          <label>Affiliate *</label>
          <select name="affiliate_id" class="form-select" required>
            <option value="">— Select Affiliate —</option>
            <?php foreach ($activeAffiliates as $aff): ?>
            <option value="<?= $aff['id'] ?>"><?= e($aff['username']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        
        <div class="form-group">
          <label>Offer *</label>
          <select name="offer_id" class="form-select" required>
            <option value="">— Select Offer —</option>
            <?php foreach ($activeOffers as $off): ?>
            <option value="<?= $off['id'] ?>"><?= e($off['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        
        <div class="modal-footer" style="padding:0;border:none;margin-top:20px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Create Link</button>
        </div>
      </form>
    </div>
  </div>
</div>
