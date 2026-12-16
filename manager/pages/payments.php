<?php
$db = db();
$mgId = $user['id'];
$canViewAffPayments = managerHasPerm($user, 'view_payments');
$paymentMethods = ['paypal' => 'PayPal', 'payoneer' => 'Payoneer', 'wire' => 'Wire Transfer', 'crypto_btc' => 'Bitcoin (BTC)', 'crypto_usdt' => 'USDT (TRC20)', 'crypto_eth' => 'Ethereum (ETH)', 'webmoney' => 'WebMoney'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'request') {
        $amount  = round((float)($_POST['amount'] ?? 0), 4);
        $method  = trim($_POST['method'] ?? '');
        $details = trim($_POST['details'] ?? '');

        if ($amount <= 0) { flash('danger', 'Invalid amount.'); redirect('/manager/payments'); }
        if (!array_key_exists($method, $paymentMethods)) { flash('danger', 'Invalid payment method.'); redirect('/manager/payments'); }

        try {
            $db->beginTransaction();
            // Lock manager's user row to prevent concurrent double-withdrawal race conditions
            $balStmt = $db->prepare("SELECT manager_balance FROM users WHERE id=? FOR UPDATE");
            $balStmt->execute([$mgId]);
            $lockedBalance = (float)$balStmt->fetchColumn();

            $pendStmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM manager_payment_requests WHERE manager_id=? AND status IN ('pending','processing')");
            $pendStmt->execute([$mgId]);
            $lockedPending = (float)$pendStmt->fetchColumn();

            $withdrawable = round(max(0.0, $lockedBalance - $lockedPending), 4);
            if ($amount > $withdrawable + 0.0001) {
                $db->rollBack();
                flash('danger', 'Insufficient available balance. Available to withdraw: ' . formatMoney($withdrawable) . ($lockedPending > 0 ? ' (' . formatMoney($lockedPending) . ' already pending)' : '') . '.');
                redirect('/manager/payments');
            }

            $db->prepare("INSERT INTO manager_payment_requests (manager_id, amount, method, details) VALUES (?,?,?,?)")
               ->execute([$mgId, $amount, $method, $details]);
            $newReqId = (int)$db->lastInsertId();
            $db->commit();
            managerAuditLog($user, 'manager_payment.request', 'manager_payment_request', $newReqId, null, ['amount' => $amount, 'method' => $method], 'Submitted commission withdrawal request');
            flash('success', 'Payment request submitted.');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Could not submit payment request. Please try again.');
        }
    }
    redirect('/manager/payments');
}

$balStmt = $db->prepare("SELECT manager_balance FROM users WHERE id=?");
$balStmt->execute([$mgId]);
$balance = (float)$balStmt->fetchColumn();

$pendStmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM manager_payment_requests WHERE manager_id=? AND status IN ('pending','processing')");
$pendStmt->execute([$mgId]);
$pendingAmount = (float)$pendStmt->fetchColumn();
$withdrawable  = max(0.0, $balance - $pendingAmount);

$requests = $db->prepare("SELECT * FROM manager_payment_requests WHERE manager_id=? ORDER BY created_at DESC LIMIT 50"); $requests->execute([$mgId]); $requests = $requests->fetchAll();

$stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM manager_payment_requests WHERE manager_id=? AND status='paid'");
$stmt->execute([$mgId]);
$totalPaidOut = (float)$stmt->fetchColumn();

$activeTab = ($_GET['tab'] ?? 'my') === 'affiliates' && $canViewAffPayments ? 'affiliates' : 'my';
$affPaymentRequests = [];
if ($activeTab === 'affiliates') {
    $affPayStmt = $db->prepare("SELECT pr.*, u.username AS affiliate_name, u.email AS affiliate_email
        FROM payment_requests pr
        JOIN users u ON u.id = pr.affiliate_id
        WHERE u.manager_id = ?
        ORDER BY pr.created_at DESC LIMIT 100");
    $affPayStmt->execute([$mgId]);
    $affPaymentRequests = $affPayStmt->fetchAll();
}
?>

<div class="page-header">
  <div class="page-header-left"><h1>Commission Payments</h1><p>Request withdrawal of your earned commissions<?= $canViewAffPayments ? ' and track your affiliates\' payment requests' : '' ?>.</p></div>
  <button class="btn btn-primary" data-modal="reqModal" <?= $withdrawable < 1 ? 'disabled title="No withdrawable balance available"' : '' ?>>Request Payment</button>
</div>

<?php if ($canViewAffPayments): ?>
<div class="tabs" style="margin-bottom:20px">
  <a href="/manager/payments?tab=my" class="tab-btn <?= $activeTab === 'my' ? 'active' : '' ?>">My Commission Withdrawals</a>
  <a href="/manager/payments?tab=affiliates" class="tab-btn <?= $activeTab === 'affiliates' ? 'active' : '' ?>">Affiliate Payment Requests</a>
</div>
<?php endif; ?>

<?php if ($activeTab === 'affiliates'): ?>
<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Affiliate</th><th>Amount</th><th>Method</th><th>Status</th><th>Notes</th><th>Requested</th></tr></thead>
      <tbody>
        <?php foreach ($affPaymentRequests as $apr): ?>
        <tr>
          <td class="text-muted mono">#<?= (int)$apr['id'] ?></td>
          <td>
            <div class="cell-primary"><?= e($apr['affiliate_name']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($apr['affiliate_email']) ?></div>
          </td>
          <td class="text-success fw-600"><?= formatMoney((float)$apr['amount']) ?></td>
          <td class="text-muted"><?= e($paymentMethods[$apr['method']] ?? ($apr['method'] ?: '—')) ?></td>
          <td><span class="badge badge-<?= e($apr['status']) ?>"><?= e($apr['status']) ?></span></td>
          <td class="text-muted" style="font-size:12px"><?= e($apr['notes'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($apr['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($affPaymentRequests)): ?><tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No payment requests from your affiliates yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php else: ?>
<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:24px">
  <div class="stat-card"><div class="stat-value" style="font-size:24px;color:var(--green)"><?= formatMoney($withdrawable) ?></div><div class="stat-label">Available to Withdraw</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:24px;color:var(--yellow)"><?= formatMoney($pendingAmount) ?></div><div class="stat-label">Pending Requests</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:24px"><?= formatMoney($totalPaidOut) ?></div><div class="stat-label">Total Paid Out</div></div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Amount</th><th>Method</th><th>Status</th><th>Notes</th><th>Requested</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($requests as $r): ?>
        <tr>
          <td class="text-muted mono">#<?= $r['id'] ?></td>
          <td class="text-success fw-600"><?= formatMoney($r['amount']) ?></td>
          <td class="text-muted"><?= e($paymentMethods[$r['method']] ?? $r['method'] ?: '—') ?></td>
          <td><span class="badge badge-<?= e($r['status']) ?>"><?= e($r['status']) ?></span></td>
          <td class="text-muted" style="font-size:12px"><?= e($r['notes'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($r['created_at'])) ?></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <a href="/manager/payment-receipt?id=<?= $r['id'] ?>" target="_blank" class="btn btn-secondary btn-xs">Receipt</a>
              <a href="/manager/invoice?id=<?= $r['id'] ?>" target="_blank" class="btn btn-warning btn-xs" title="Download Invoice">
                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/></svg> Invoice
              </a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($requests)): ?><tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No payment requests yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<div class="modal-overlay" id="reqModal">
  <div class="modal modal-lg">
    <div class="modal-header"><h3 class="modal-title">Request Commission Payment</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <div class="alert alert-info">Available to withdraw: <strong><?= formatMoney($withdrawable) ?></strong><?php if ($pendingAmount > 0): ?> &nbsp;(<?= formatMoney($pendingAmount) ?> currently pending)<?php endif; ?></div>
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="request">
        <div class="form-group"><label>Amount *</label><input type="number" step="0.01" min="1" max="<?= number_format($withdrawable, 2, '.', '') ?>" name="amount" class="form-control" placeholder="0.00" required></div>
        <div class="form-group">
          <label>Payment Method *</label>
          <select name="method" class="form-select" required>
            <option value="">— Select Method —</option>
            <?php $savedDefMethod = $user['default_payment_method'] ?? ''; ?>
            <?php foreach ($paymentMethods as $k => $v): ?><option value="<?= $k ?>" <?= $savedDefMethod === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Payment Details (wallet address, email, etc.)</label><textarea name="details" class="form-control" rows="3" placeholder="Your PayPal email, wallet address, bank details..."><?= e($user['default_payment_details'] ?? '') ?></textarea></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Submit Request</button>
        </div>
      </form>
    </div>
  </div>
</div>
