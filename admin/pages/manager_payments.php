<?php
$db = db();

// Lazy-create manager_payment_requests / manager_commissions tables if missing (older installs)
try { $db->query("SELECT 1 FROM manager_payment_requests LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `manager_payment_requests` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `manager_id` INT NOT NULL,
          `amount` DECIMAL(15,4) NOT NULL,
          `method` VARCHAR(50) DEFAULT NULL,
          `details` TEXT DEFAULT NULL,
          `status` ENUM('pending','processing','paid','rejected') NOT NULL DEFAULT 'pending',
          `notes` TEXT DEFAULT NULL,
          `pdf_path` VARCHAR(255) DEFAULT NULL,
          `processed_by` INT DEFAULT NULL,
          `processed_at` DATETIME DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}
try { $db->query("SELECT 1 FROM manager_commissions LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `manager_commissions` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `manager_id` INT NOT NULL,
          `affiliate_id` INT NOT NULL,
          `conversion_id` INT NOT NULL,
          `advertiser_revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `affiliate_payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `net_profit` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 10.00,
          `commission_amount` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `status` ENUM('pending','paid') NOT NULL DEFAULT 'pending',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `manager_id` (`manager_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}
// Lazy-create users.manager_balance column if missing
try { $db->query("SELECT manager_balance FROM users LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN manager_balance DECIMAL(15,4) NOT NULL DEFAULT 0.0000"); } catch (Exception $e2) {} }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/manager-payments'); }
    $action = $_POST['action'] ?? '';
    $reqId  = (int)($_POST['id'] ?? 0);

    if ($action === 'approve' && $reqId) {
        try {
            $db->beginTransaction();
            $s = $db->prepare("SELECT * FROM manager_payment_requests WHERE id=? FOR UPDATE");
            $s->execute([$reqId]);
            $req = $s->fetch();
            if ($req && $req['status'] === 'pending') {
                $deduct = $db->prepare("UPDATE users SET manager_balance=manager_balance-? WHERE id=? AND manager_balance>=?");
                $deduct->execute([$req['amount'], $req['manager_id'], $req['amount']]);
                if ($deduct->rowCount() === 0) {
                    $db->rollBack();
                    flash('danger', 'Cannot approve: manager has insufficient balance for this request.');
                    redirect('/admin/manager-payments');
                }
                $db->prepare("UPDATE manager_payment_requests SET status='paid', processed_by=?, processed_at=NOW(), notes=? WHERE id=?")->execute([$user['id'], $_POST['notes'] ?? '', $reqId]);
                // Mark commissions as paid
                $db->prepare("UPDATE manager_commissions SET status='paid' WHERE manager_id=? AND status='pending' AND created_at<=?")->execute([$req['manager_id'], $req['created_at']]);
                $db->commit();
                notify($req['manager_id'], 'Commission Payment Processed', 'Your commission payment of ' . formatMoney($req['amount']) . ' has been processed.', 'success');
                flash('success', 'Manager payment processed.');
            } else {
                $db->rollBack();
            }
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Failed to process payment: ' . $e->getMessage());
        }
    } elseif ($action === 'reject' && $reqId) {
        $db->prepare("UPDATE manager_payment_requests SET status='rejected', processed_by=?, processed_at=NOW(), notes=? WHERE id=?")->execute([$user['id'], $_POST['notes'] ?? '', $reqId]);
        $s = $db->prepare("SELECT manager_id, amount FROM manager_payment_requests WHERE id=?"); $s->execute([$reqId]); $pr = $s->fetch();
        if ($pr) notify($pr['manager_id'], 'Commission Payment Rejected', 'Your commission payment request of ' . formatMoney($pr['amount']) . ' was rejected.', 'danger');
        flash('success', 'Payment rejected.');
    }
    redirect('/admin/manager-payments');
}

$filter = $_GET['filter'] ?? 'pending';
$filter = in_array($filter, ['all','pending','processing','paid','rejected']) ? $filter : 'pending';
$where  = $filter !== 'all' ? "WHERE pr.status=?" : '';
$params = $filter !== 'all' ? [$filter] : [];
$payments = []; $pending = 0; $totalPending = 0.0;
try {
    $stmt = $db->prepare("SELECT pr.*, u.username as manager_name, u.email as manager_email FROM manager_payment_requests pr LEFT JOIN users u ON pr.manager_id=u.id $where ORDER BY pr.created_at DESC LIMIT 100");
    $stmt->execute($params);
    $payments = $stmt->fetchAll();
    $pending      = (int)$db->query("SELECT COUNT(*) FROM manager_payment_requests WHERE status='pending'")->fetchColumn();
    $totalPending = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM manager_payment_requests WHERE status='pending'")->fetchColumn();
} catch (PDOException $e) {
    flash('warning', 'Could not load manager payments. The database user may lack CREATE TABLE permission — please contact your server admin.');
}
?>

<div class="page-header">
  <div class="page-header-left"><h1>Manager Commission Payments</h1><p>Process manager commission withdrawals.</p></div>
  <?php if ($pending > 0): ?>
  <div style="padding:8px 16px;background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.2);border-radius:8px;font-size:13px;color:var(--yellow)">
    <?= $pending ?> pending · <?= formatMoney($totalPending) ?>
  </div>
  <?php endif; ?>
</div>

<div class="tabs" style="margin-bottom:20px">
  <?php foreach (['pending'=>'Pending','processing'=>'Processing','paid'=>'Paid','rejected'=>'Rejected','all'=>'All'] as $k=>$l): ?>
  <a href="/admin/manager-payments?filter=<?= $k ?>" class="tab-btn <?= $filter===$k?'active':'' ?>"><?= $l ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Manager</th><th>Amount</th><th>Method</th><th>Status</th><th>Requested</th><th>Notes</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($payments as $p): ?>
        <tr>
          <td class="text-muted mono">#<?= $p['id'] ?></td>
          <td><div class="cell-primary"><?= e($p['manager_name']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($p['manager_email']) ?></div></td>
          <td class="text-success fw-600"><?= formatMoney($p['amount']) ?></td>
          <td class="text-muted"><?= e($p['method'] ?: '—') ?></td>
          <td><span class="badge badge-<?= e($p['status']) ?>"><?= e($p['status']) ?></span></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($p['created_at'])) ?></td>
          <td class="text-muted" style="font-size:12px;max-width:150px"><?= e($p['notes'] ?: '—') ?></td>
          <td>
            <div style="display:flex;gap:4px">
              <a href="/admin/payment-pdf?id=<?= $p['id'] ?>&type=manager" target="_blank" class="btn btn-secondary btn-xs">Receipt</a>
              <a href="/admin/invoice?id=<?= $p['id'] ?>&type=manager" target="_blank" class="btn btn-warning btn-xs">Invoice</a>
              <?php if ($p['status'] === 'pending'): ?>
              <button class="btn btn-success btn-xs" data-modal="mgrApprove<?= $p['id'] ?>">Pay</button>
              <button class="btn btn-danger btn-xs" data-modal="mgrReject<?= $p['id'] ?>">Reject</button>

              <div class="modal-overlay" id="mgrApprove<?= $p['id'] ?>">
                <div class="modal"><div class="modal-header"><h3 class="modal-title">Approve Commission Payment</h3><button class="modal-close">&times;</button></div>
                <div class="modal-body">
                  <p>Mark <strong><?= formatMoney($p['amount']) ?></strong> commission for <strong><?= e($p['manager_name']) ?></strong> as paid?</p>
                  <?php if ($p['details']): ?><div class="alert alert-info" style="margin-top:12px;font-size:12px"><?= e($p['details']) ?></div><?php endif; ?>
                  <form method="POST" style="margin-top:16px" data-loading>
                    <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $p['id'] ?>">
                    <div class="form-group"><label>Notes / TxID</label><textarea name="notes" class="form-control" rows="2"></textarea></div>
                    <div class="modal-footer" style="padding:0;border:none;margin-top:12px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-success">Confirm Payment</button></div>
                  </form>
                </div></div>
              </div>
              <div class="modal-overlay" id="mgrReject<?= $p['id'] ?>">
                <div class="modal"><div class="modal-header"><h3 class="modal-title">Reject Payment</h3><button class="modal-close">&times;</button></div>
                <div class="modal-body">
                  <form method="POST" data-loading>
                    <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= $p['id'] ?>">
                    <div class="form-group"><label>Reason</label><textarea name="notes" class="form-control" rows="2" required></textarea></div>
                    <div class="modal-footer" style="padding:0;border:none;margin-top:12px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
                  </form>
                </div></div>
              </div>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($payments)): ?><tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No manager payment requests found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
