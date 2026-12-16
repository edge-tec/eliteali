<?php
$db = db();

// Lazy migration for ledger / idempotency
foreach ([
    "ALTER TABLE payment_requests ADD COLUMN IF NOT EXISTS balance_deducted TINYINT(1) NOT NULL DEFAULT 0",
    "CREATE TABLE IF NOT EXISTS balance_transactions (
        id BIGINT NOT NULL AUTO_INCREMENT, user_id INT NOT NULL, amount DECIMAL(15,4) NOT NULL,
        type ENUM('credit','debit') NOT NULL, reason VARCHAR(80) NOT NULL,
        reference_type VARCHAR(40) DEFAULT NULL, reference_id INT DEFAULT NULL,
        balance_before DECIMAL(15,4) NOT NULL DEFAULT 0, balance_after DECIMAL(15,4) NOT NULL DEFAULT 0,
        notes VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY user_id (user_id), KEY reference (reference_type, reference_id), KEY created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
] as $sql) { try { $db->exec($sql); } catch (Exception $e) {} }

// Handle CSV Export for USDT/Crypto mass payouts
if (isset($_GET['export']) && $_GET['export'] === 'usdt_csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="usdt_mass_payout_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Request_ID', 'Affiliate', 'Email', 'Amount_USD', 'Method', 'Network', 'Wallet_Address', 'Status', 'Date_Requested'], ',', '"', '\\');

    $q = $db->query("SELECT pr.*, u.username as affiliate_name, u.email as affiliate_email 
                     FROM payment_requests pr 
                     LEFT JOIN users u ON pr.affiliate_id=u.id 
                     WHERE pr.status='pending' AND (pr.method LIKE '%crypto%' OR pr.method LIKE '%usdt%' OR pr.details LIKE 'T%' OR pr.details LIKE '0x%')
                     ORDER BY pr.id ASC");
    while ($row = $q->fetch()) {
        $addr = trim((string)$row['details']);
        $detectedNet = detectCryptoNetwork($addr) ?: 'USDT_TRC20';
        fputcsv($out, [
            $row['id'],
            $row['affiliate_name'],
            $row['affiliate_email'],
            number_format((float)$row['amount'], 2, '.', ''),
            $row['method'] ?: 'crypto',
            $detectedNet,
            $addr,
            $row['status'],
            $row['created_at'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/payments'); }
    $action = $_POST['action'] ?? '';
    $reqId  = (int)($_POST['id'] ?? 0);

    if ($action === 'approve' && $reqId) {
        $approvedReq = null;
        try {
            $db->beginTransaction();
            $s = $db->prepare("SELECT * FROM payment_requests WHERE id=? FOR UPDATE");
            $s->execute([$reqId]);
            $req = $s->fetch();
            if ($req && $req['status'] === 'pending') {
                $db->prepare("UPDATE payment_requests SET status='paid', processed_by=?, processed_at=NOW(), notes=? WHERE id=? AND status='pending'")
                   ->execute([$user['id'], $_POST['notes'] ?? '', $reqId]);
                // Deduct only if not already deducted at invoice/request creation (legacy rows)
                if (empty($req['balance_deducted'])) {
                    $res = applyBalanceChange((int)$req['affiliate_id'], -(float)$req['amount'], 'Invoice paid', 'payment_request', $reqId, 'Payment processed for request #' . $reqId, true);
                    if ($res['ok']) {
                        $db->prepare("UPDATE payment_requests SET balance_deducted=1 WHERE id=?")->execute([$reqId]);
                    }
                }
                $db->commit();
                $approvedReq = $req;
            } else {
                $db->rollBack();
                flash('info', 'Payment request is no longer pending.');
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Failed to approve payment request.');
        }
        if ($approvedReq) {
            notify($approvedReq['affiliate_id'], 'Payment Processed', 'Your payment of ' . formatMoney($approvedReq['amount']) . ' has been processed.', 'success');
            if (function_exists('sendManagerTelegramAlert')) {
                sendManagerTelegramAlert((int)$approvedReq['affiliate_id'], 'Payment Processed', 'Your withdrawal of ' . formatMoney($approvedReq['amount']) . ' has been marked as paid!');
            }
            $paidUser = $db->prepare("SELECT * FROM users WHERE id=?"); $paidUser->execute([$approvedReq['affiliate_id']]); $paidUser = $paidUser->fetch();
            if ($paidUser) { try { Mailer::sendInvoicePaid($paidUser, (float)$approvedReq['amount']); } catch (Exception $e) {} }
            try {
                require_once __DIR__ . '/../../core/services/AuditService.php';
                (new AuditService($db))->log((int)$user['id'], (string)$user['role'], 'payout.approved', 'payment_request', (string)$reqId, ['status' => 'pending'], ['status' => 'paid', 'amount' => (float)$approvedReq['amount']], (string)($_POST['notes'] ?? 'Payment approved'));
            } catch (Throwable $e) {}
            flash('success', 'Payment marked as paid.');
        }
    } elseif ($action === 'queue_crypto' && $reqId) {
        $s = $db->prepare("SELECT * FROM payment_requests WHERE id=?"); $s->execute([$reqId]); $req = $s->fetch();
        if ($req && $req['status'] === 'pending') {
            require_once __DIR__ . '/../../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
            require_once __DIR__ . '/../../core/services/CryptoPayoutService.php';
            try { run_migration_v20261120_07(); } catch (Exception $e) {}
            $addr = trim((string)($req['details'] ?? ''));
            $net  = str_starts_with($addr, 'T') ? 'TRC20' : (str_starts_with($addr, '0x') ? 'ERC20' : 'TRC20');
            $cp   = new CryptoPayoutService($db);
            $res  = $cp->createReservedPayout((int)$req['affiliate_id'], (float)$req['amount'], $net, $addr, 'cryptomus', $reqId, 'pr_' . $reqId, 1.0);
            if ($res['ok']) {
                flash('success', 'Queued as Direct USDT Payout #' . $res['tx_id'] . '. Approve & Dispatch from Direct Crypto Payouts.');
                redirect('/admin/crypto-payouts');
            } else {
                flash('danger', 'Could not queue crypto payout: ' . ($res['error'] ?? 'Unknown error'));
            }
        }
    } elseif ($action === 'reject' && $reqId) {
        $rejectedReq = null;
        try {
            $db->beginTransaction();
            $s = $db->prepare("SELECT * FROM payment_requests WHERE id=? FOR UPDATE");
            $s->execute([$reqId]);
            $req = $s->fetch();
            if ($req && $req['status'] === 'pending') {
                $db->prepare("UPDATE payment_requests SET status='rejected', processed_by=?, processed_at=NOW(), notes=? WHERE id=? AND status='pending'")
                   ->execute([$user['id'], $_POST['notes'] ?? '', $reqId]);
                // Refund the previously deducted amount atomically (prevents double-refund races)
                if (!empty($req['balance_deducted'])) {
                    $res = applyBalanceChange((int)$req['affiliate_id'], (float)$req['amount'], 'Refund: rejected request', 'payment_request', $reqId, 'Refund for rejected request #' . $reqId);
                    if ($res['ok']) {
                        $db->prepare("UPDATE payment_requests SET balance_deducted=0 WHERE id=?")->execute([$reqId]);
                    }
                }
                $db->commit();
                $rejectedReq = $req;
            } else {
                $db->rollBack();
                flash('info', $req && $req['status'] === 'paid' ? 'Paid payment requests cannot be rejected.' : 'Payment request already processed.');
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Failed to reject payment request.');
        }
        if ($rejectedReq) {
            notify($rejectedReq['affiliate_id'], 'Payment Rejected', 'Your payment request of ' . formatMoney($rejectedReq['amount']) . ' was rejected. The amount has been returned to your balance.', 'danger');
            try {
                require_once __DIR__ . '/../../core/services/AuditService.php';
                (new AuditService($db))->log((int)$user['id'], (string)$user['role'], 'payout.rejected', 'payment_request', (string)$reqId, ['status' => $rejectedReq['status']], ['status' => 'rejected', 'amount' => (float)$rejectedReq['amount']], (string)($_POST['notes'] ?? 'Payment rejected'));
            } catch (Throwable $e) {}
            flash('success', 'Payment request rejected and balance refunded.');
        }
    }
    redirect('/admin/payments');
}

$filter = $_GET['filter'] ?? 'pending';
$filter = in_array($filter, ['all', 'pending', 'processing', 'paid', 'rejected']) ? $filter : 'pending';
$where  = $filter !== 'all' ? "WHERE pr.status=?" : '';
$params = $filter !== 'all' ? [$filter] : [];
$stmt = $db->prepare("SELECT pr.*, u.username as affiliate_name, u.email as affiliate_email FROM payment_requests pr LEFT JOIN users u ON pr.affiliate_id=u.id $where ORDER BY pr.created_at DESC LIMIT 200");
$stmt->execute($params);
$payments = $stmt->fetchAll();

$pending      = (int)$db->query("SELECT COUNT(*) FROM payment_requests WHERE status='pending'")->fetchColumn();
$totalPending = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM payment_requests WHERE status='pending'")->fetchColumn();
?>

<div class="page-header">
  <div class="page-header-left"><h1>Affiliate Payment Requests</h1><p>Manage affiliate withdrawal requests.</p></div>
  <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <a href="/admin/payments?export=usdt_csv" class="btn btn-secondary btn-sm" title="Export pending crypto/USDT payout requests for mass payment">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
      Export USDT (TRC20) CSV
    </a>
    <?php if ($pending > 0): ?>
    <div style="padding:8px 16px;background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.2);border-radius:8px;font-size:13px;color:var(--yellow)">
      <?= $pending ?> pending · <?= formatMoney($totalPending) ?> total
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="tabs" style="margin-bottom:20px">
  <?php foreach (['pending'=>'Pending','processing'=>'Processing','paid'=>'Paid','rejected'=>'Rejected','all'=>'All'] as $k=>$label): ?>
  <a href="/admin/payments?filter=<?= $k ?>" class="tab-btn <?= $filter===$k?'active':'' ?>"><?= $label ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead><tr><th>#</th><th>Affiliate</th><th>Amount</th><th>Method</th><th>Status</th><th>Requested</th><th>Notes</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($payments as $p): ?>
        <tr>
          <td data-label="#" class="text-muted mono">#<?= $p['id'] ?></td>
          <td data-label="Affiliate"><div class="cell-primary"><?= e($p['affiliate_name']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($p['affiliate_email']) ?></div></td>
          <td data-label="Amount"><span class="text-success fw-600 mono"><?= formatMoney($p['amount']) ?></span></td>
          <td data-label="Method" class="text-muted"><?= e($p['method'] ?: '—') ?></td>
          <td data-label="Status"><span class="badge badge-<?= e($p['status']) ?>"><?= e($p['status']) ?></span></td>
          <td data-label="Requested" class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($p['created_at'])) ?></td>
          <td data-label="Notes" class="text-muted" style="font-size:12px;max-width:150px;overflow:hidden;text-overflow:ellipsis"><?= e($p['notes'] ?: '—') ?></td>
          <td data-label="Actions">
            <div style="display:flex;gap:4px;flex-wrap:wrap;justify-content:flex-end">
              <a href="/admin/payment-pdf?id=<?= $p['id'] ?>&type=affiliate" target="_blank" class="btn btn-secondary btn-xs" title="Payment Receipt">
                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg> Receipt
              </a>
              <a href="/admin/invoice?id=<?= $p['id'] ?>&type=affiliate" target="_blank" class="btn btn-warning btn-xs" title="Generate Invoice">
                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/></svg> Invoice
              </a>
              <?php if ($p['status'] === 'pending'): ?>
              <button class="btn btn-success btn-xs" data-modal="approveModal<?= $p['id'] ?>">✓ Pay</button>
              <?php if (preg_match('/^(T[1-9A-HJ-NP-Za-km-z]{33}|0x[a-fA-F0-9]{40})$/', trim((string)($p['details'] ?? '')))): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="queue_crypto"><input type="hidden" name="id" value="<?= $p['id'] ?>"><button class="btn btn-primary btn-xs" title="Queue for Direct USDT Payout">USDT</button></form>
              <?php endif; ?>
              <button class="btn btn-danger btn-xs" data-modal="rejectModal<?= $p['id'] ?>">✗ Reject</button>
              <?php endif; ?>
            </div>

            <?php if ($p['status'] === 'pending'): ?>
            <div class="modal-overlay" id="approveModal<?= $p['id'] ?>">
              <div class="modal"><div class="modal-header"><h3 class="modal-title">Approve Payment</h3><button class="modal-close">&times;</button></div>
              <div class="modal-body">
                <p>Mark <strong><?= formatMoney($p['amount']) ?></strong> for <strong><?= e($p['affiliate_name']) ?></strong> as paid?</p>
                <?php if ($p['details']): ?><div class="alert alert-info" style="margin-top:12px;font-size:12px"><strong>Payment Details:</strong><br><?= e($p['details']) ?></div><?php endif; ?>
                <form method="POST" style="margin-top:16px" data-loading>
                  <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $p['id'] ?>">
                  <div class="form-group"><label>Payment Notes / TxID</label><textarea name="notes" class="form-control" rows="2" placeholder="Transaction ID, notes..."></textarea></div>
                  <div class="modal-footer" style="padding:0;border:none;margin-top:12px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-success">Mark as Paid</button></div>
                </form>
              </div></div>
            </div>
            <div class="modal-overlay" id="rejectModal<?= $p['id'] ?>">
              <div class="modal"><div class="modal-header"><h3 class="modal-title">Reject Payment</h3><button class="modal-close">&times;</button></div>
              <div class="modal-body">
                <form method="POST" data-loading>
                  <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= $p['id'] ?>">
                  <div class="form-group"><label>Rejection Reason</label><textarea name="notes" class="form-control" rows="2" required></textarea></div>
                  <div class="modal-footer" style="padding:0;border:none;margin-top:12px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
                </form>
              </div></div>
            </div>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($payments)): ?><tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No payment requests found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
