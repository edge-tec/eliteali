<?php
$db   = db();
$mgId = (int)$user['id'];

// Lazy-create conversion_adjustment_requests table
try {
    $db->exec("CREATE TABLE IF NOT EXISTS conversion_adjustment_requests (
        id INT NOT NULL AUTO_INCREMENT,
        conversion_id INT NOT NULL,
        manager_id INT NOT NULL,
        affiliate_id INT NOT NULL,
        requested_status ENUM('approved','rejected') NOT NULL DEFAULT 'approved',
        requested_payout DECIMAL(10,4) DEFAULT NULL,
        reason TEXT NOT NULL,
        status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        reviewed_by INT DEFAULT NULL,
        admin_notes TEXT DEFAULT NULL,
        reviewed_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY manager_id (manager_id),
        KEY status (status),
        KEY conversion_id (conversion_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'submit_dispute') {
        $convId    = (int)($_POST['conversion_id'] ?? 0);
        $reqStatus = in_array($_POST['requested_status'] ?? '', ['approved', 'rejected'], true) ? $_POST['requested_status'] : 'approved';
        $rawPayout = trim($_POST['requested_payout'] ?? '');
        $reqPayout = $rawPayout !== '' ? max(0, round((float)$rawPayout, 4)) : null;
        $reason    = trim($_POST['reason'] ?? '');

        if ($convId <= 0 || $reason === '') {
            flash('danger', 'Conversion ID and reason are required.');
            redirect('/manager/disputes');
        }

        // Verify conversion belongs to one of this manager's affiliates and is not auto_hidden
        $chk = $db->prepare("SELECT c.id, c.affiliate_id, c.status, c.payout, u.username AS aff_name, o.name AS offer_name
            FROM conversions c
            JOIN users u ON u.id = c.affiliate_id
            LEFT JOIN offers o ON o.id = c.offer_id
            WHERE c.id = ? AND u.manager_id = ? AND c.status != 'auto_hidden'");
        $chk->execute([$convId, $mgId]);
        $conv = $chk->fetch();

        if (!$conv) {
            flash('danger', 'Conversion #' . $convId . ' not found in your assigned team.');
            redirect('/manager/disputes');
        }

        // Prevent duplicate pending dispute for same conversion
        $dup = $db->prepare("SELECT id FROM conversion_adjustment_requests WHERE conversion_id=? AND status='pending' LIMIT 1");
        $dup->execute([$convId]);
        if ($dup->fetch()) {
            flash('warning', 'A pending dispute request already exists for Conversion #' . $convId . '.');
            redirect('/manager/disputes');
        }

        $ins = $db->prepare("INSERT INTO conversion_adjustment_requests (conversion_id, manager_id, affiliate_id, requested_status, requested_payout, reason) VALUES (?,?,?,?,?,?)");
        $ins->execute([$convId, $mgId, (int)$conv['affiliate_id'], $reqStatus, $reqPayout, $reason]);
        $reqId = (int)$db->lastInsertId();

        managerAuditLog($user, 'conversion.dispute_submit', 'conversion_adjustment_request', $reqId, ['status' => $conv['status'], 'payout' => $conv['payout']], ['requested_status' => $reqStatus, 'requested_payout' => $reqPayout], $reason);

        // Notify active admins
        try {
            $admins = $db->query("SELECT id FROM users WHERE role='admin' AND status='active'")->fetchAll(PDO::FETCH_COLUMN);
            $note = "Manager @{$user['username']} requested to mark Conv #{$convId} ({$conv['aff_name']} / " . ($conv['offer_name'] ?: 'Offer') . ") as {$reqStatus}" . ($reqPayout !== null ? " with payout " . formatMoney($reqPayout) : '') . ". Reason: {$reason}";
            foreach ($admins as $admId) {
                notify((int)$admId, 'Conversion Dispute Request #' . $reqId, $note, 'warning');
            }
        } catch (Exception $e) {}

        flash('success', 'Dispute request #' . $reqId . ' submitted for Admin review.');
        redirect('/manager/disputes');
    }
}

$disputes = $db->prepare("SELECT d.*, u.username AS aff_name, c.status AS current_conv_status, c.payout AS current_payout, o.name AS offer_name
    FROM conversion_adjustment_requests d
    LEFT JOIN users u ON u.id = d.affiliate_id
    LEFT JOIN conversions c ON c.id = d.conversion_id
    LEFT JOIN offers o ON o.id = c.offer_id
    WHERE d.manager_id = ?
    ORDER BY d.created_at DESC LIMIT 100");
$disputes->execute([$mgId]);
$disputes = $disputes->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Conversion Disputes &amp; Adjustments</h1>
    <p>Submit Maker-Checker conversion adjustment requests for Admin approval (pending/rejected disputes, payout corrections).</p>
  </div>
  <button class="btn btn-primary" data-modal="newDisputeModal">+ New Adjustment Request</button>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Conv ID</th><th>Affiliate / Offer</th><th>Current</th><th>Requested</th><th>Reason</th><th>Status</th><th>Admin Notes</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($disputes as $d): ?>
        <tr>
          <td class="mono text-muted">#<?= (int)$d['id'] ?></td>
          <td class="mono fw-600">#<?= (int)$d['conversion_id'] ?></td>
          <td>
            <div class="cell-primary"><?= e($d['aff_name'] ?? '—') ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($d['offer_name'] ?? '—') ?></div>
          </td>
          <td>
            <span class="badge badge-<?= e($d['current_conv_status'] ?? 'pending') ?>"><?= e($d['current_conv_status'] ?? '—') ?></span>
            <div style="font-size:11px;color:var(--text-muted)"><?= formatMoney((float)($d['current_payout'] ?? 0)) ?></div>
          </td>
          <td>
            <span class="badge badge-<?= $d['requested_status'] === 'approved' ? 'active' : 'rejected' ?>"><?= e($d['requested_status']) ?></span>
            <?php if ($d['requested_payout'] !== null): ?>
            <div style="font-size:11px;color:var(--green)"><?= formatMoney((float)$d['requested_payout']) ?></div>
            <?php endif; ?>
          </td>
          <td style="font-size:12px;max-width:220px"><?= e($d['reason']) ?></td>
          <td><span class="badge badge-<?= $d['status'] === 'approved' ? 'active' : ($d['status'] === 'pending' ? 'pending' : 'rejected') ?>"><?= e($d['status']) ?></span></td>
          <td style="font-size:12px;color:var(--text-muted);max-width:180px"><?= e($d['admin_notes'] ?: '—') ?></td>
          <td style="font-size:12px" class="text-muted"><?= date('M j, H:i', strtotime($d['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($disputes)): ?>
        <tr><td colspan="9"><div class="empty-state" style="padding:32px"><p>No conversion adjustment requests submitted yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- New Dispute Modal -->
<div class="modal-overlay" id="newDisputeModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">Submit Conversion Adjustment Request</h3>
      <button type="button" class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="submit_dispute">
        <div class="form-row">
          <div class="form-group">
            <label>Conversion ID *</label>
            <input type="number" name="conversion_id" class="form-control" placeholder="e.g. 1042" required>
          </div>
          <div class="form-group">
            <label>Requested Status *</label>
            <select name="requested_status" class="form-select">
              <option value="approved">Approve Conversion</option>
              <option value="rejected">Reject Conversion</option>
            </select>
          </div>
          <div class="form-group">
            <label>Adjusted Payout <small style="color:var(--text-muted)">(optional)</small></label>
            <input type="number" step="0.01" min="0" name="requested_payout" class="form-control" placeholder="Leave blank to keep">
          </div>
        </div>
        <div class="form-group">
          <label>Reason / Advertiser Proof *</label>
          <textarea name="reason" class="form-control" rows="4" placeholder="Provide advertiser confirmation, screenshot reference, or reason for adjustment..." required></textarea>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Submit for Admin Review</button>
        </div>
      </form>
    </div>
  </div>
</div>
