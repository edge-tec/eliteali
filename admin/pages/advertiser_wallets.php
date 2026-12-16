<?php
require_once __DIR__ . '/../../core/migrations/v20261120_06_enterprise_advertiser_wallet.php';
require_once __DIR__ . '/../../core/services/AdvertiserWalletService.php';
try { run_migration_v20261120_06(); } catch (Exception $e) {}

$db = db();
$walletSvc = new AdvertiserWalletService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    if ($act === 'approve_deposit') {
        $depId = (int)($_POST['deposit_id'] ?? 0);
        $res = $walletSvc->approveDeposit($depId, (int)$user['id'], $user['role'], trim((string)($_POST['notes'] ?? '')));
        flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'Deposit approved and wallet credited.' : ($res['error'] ?? 'Failed'));
    } elseif ($act === 'reject_deposit') {
        $depId = (int)($_POST['deposit_id'] ?? 0);
        $db->prepare("UPDATE advertiser_deposits SET status='rejected', approved_by=?, approved_at=NOW(), notes=? WHERE id=? AND status='pending'")
           ->execute([(int)$user['id'], trim((string)($_POST['notes'] ?? 'Rejected by admin')), $depId]);
        flash('info', 'Deposit rejected.');
    } elseif ($act === 'manual_adjustment') {
        $advId = (int)($_POST['advertiser_id'] ?? 0);
        $dir   = ($_POST['direction'] ?? 'credit') === 'debit' ? 'debit' : 'credit';
        $amt   = (float)($_POST['amount'] ?? 0);
        $notes = trim((string)($_POST['notes'] ?? 'Manual admin adjustment'));
        $idem  = 'admin_adj_' . $dir . '_' . $advId . '_' . bin2hex(random_bytes(6));
        if ($dir === 'debit') {
            $res = $walletSvc->debitAdjustment($advId, $amt, $idem, (int)$user['id'], $user['role'], $notes);
            flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'Advertiser wallet debited.' : ($res['error'] ?? 'Failed'));
        } else {
            $res = $walletSvc->creditWallet($advId, $amt, 'deposit', 'manual_adjustment', (string)$user['id'], $idem, (int)$user['id'], $user['role'], $notes);
            flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'Advertiser wallet credited.' : ($res['error'] ?? 'Failed'));
        }
    } elseif ($act === 'update_wallet_settings') {
        $advId = (int)($_POST['advertiser_id'] ?? 0);
        $thr   = max(0.0, (float)($_POST['low_balance_threshold'] ?? 50));
        $autoP = isset($_POST['auto_pause_enabled']) ? 1 : 0;
        if ($advId > 0) {
            $walletSvc->ensureWallet($advId);
            $db->prepare("UPDATE advertiser_wallets SET low_balance_threshold=?, auto_pause_enabled=?, updated_at=NOW() WHERE advertiser_id=?")
               ->execute([$thr, $autoP, $advId]);
            flash('success', 'Wallet threshold & auto-pause settings updated.');
        }
    }
    redirect('/admin/advertiser-wallets');
}

$advertisers = $db->query("SELECT u.id, u.username, u.email, COALESCE(w.available_balance,0) AS available_balance, COALESCE(w.reserved_balance,0) AS reserved_balance, COALESCE(w.total_deposited,0) AS total_deposited, COALESCE(w.total_spent,0) AS total_spent, COALESCE(w.low_balance_threshold,50) AS low_balance_threshold, COALESCE(w.auto_pause_enabled,1) AS auto_pause_enabled
    FROM users u LEFT JOIN advertiser_wallets w ON w.advertiser_id=u.id WHERE u.role='advertiser' ORDER BY u.id DESC")->fetchAll();
$pendingDeposits = $db->query("SELECT d.*, u.username AS adv_name FROM advertiser_deposits d LEFT JOIN users u ON u.id=d.advertiser_id WHERE d.status='pending' ORDER BY d.id ASC")->fetchAll();
$ledger = $db->query("SELECT * FROM ledger_entries ORDER BY id DESC LIMIT 50")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Advertiser Prepaid Wallets &amp; Double-Entry Ledger</h1>
    <p>Manage advertiser deposits, monitor wallet balances, and verify double-entry ledger reconciliation.</p>
  </div>
</div>

<?php if (!empty($pendingDeposits)): ?>
<div class="card" style="margin-bottom:20px;border:1px solid var(--yellow)">
  <div class="card-header"><span class="card-title">Pending Deposit Approvals (<?= count($pendingDeposits) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Advertiser</th><th>Amount</th><th>Method</th><th>Reference</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($pendingDeposits as $d): ?>
        <tr>
          <td class="mono">#<?= (int)$d['id'] ?></td>
          <td><?= e($d['adv_name'] ?? '#' . $d['advertiser_id']) ?></td>
          <td class="mono fw-600 text-success"><?= formatMoney((float)$d['amount']) ?></td>
          <td><?= e($d['payment_method']) ?></td>
          <td class="mono"><?= e($d['reference_code'] ?: '—') ?></td>
          <td style="font-size:12px"><?= e($d['created_at']) ?></td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="approve_deposit">
              <input type="hidden" name="deposit_id" value="<?= (int)$d['id'] ?>">
              <button type="submit" class="btn btn-success btn-xs">Approve &amp; Credit</button>
            </form>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="reject_deposit">
              <input type="hidden" name="deposit_id" value="<?= (int)$d['id'] ?>">
              <button type="submit" class="btn btn-danger btn-xs">Reject</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Manual Deposit / Debit Adjustment</span></div>
  <div class="card-body">
    <form method="POST" class="form-row">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="manual_adjustment">
      <div class="form-group">
        <label>Advertiser</label>
        <select name="advertiser_id" class="form-select" required>
          <option value="">— Select Advertiser —</option>
          <?php foreach ($advertisers as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['username']) ?> (<?= formatMoney((float)$a['available_balance']) ?>)</option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label>Type</label>
        <select name="direction" class="form-select">
          <option value="credit">Credit (+ Add Funds)</option>
          <option value="debit">Debit (- Deduct Funds)</option>
        </select>
      </div>
      <div class="form-group"><label>Amount (USD)</label><input type="number" step="0.01" min="0.01" name="amount" class="form-control" required></div>
      <div class="form-group"><label>Reason / Reference</label><input type="text" name="notes" class="form-control" placeholder="Wire ref / Chargeback..." required></div>
      <div class="form-group" style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary btn-sm">Apply Adjustment</button></div>
    </form>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Advertiser Wallets (<?= count($advertisers) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Advertiser</th><th>Available</th><th>Reserved</th><th>Total Deposited</th><th>Total Spent</th><th>Threshold &amp; Auto-Pause</th><th>Reconciliation</th></tr></thead>
      <tbody>
        <?php foreach ($advertisers as $a):
          $rec = $walletSvc->reconcileWallet((int)$a['id']);
        ?>
        <tr>
          <td><div class="fw-600"><?= e($a['username']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($a['email']) ?></div></td>
          <td class="mono fw-600 <?= (float)$a['available_balance'] <= (float)$a['low_balance_threshold'] ? 'text-danger' : 'text-success' ?>"><?= formatMoney((float)$a['available_balance']) ?></td>
          <td class="mono"><?= formatMoney((float)($a['reserved_balance'] ?? 0)) ?></td>
          <td class="mono"><?= formatMoney((float)$a['total_deposited']) ?></td>
          <td class="mono"><?= formatMoney((float)$a['total_spent']) ?></td>
          <td>
            <form method="POST" style="display:flex;gap:6px;align-items:center;margin:0">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="update_wallet_settings">
              <input type="hidden" name="advertiser_id" value="<?= (int)$a['id'] ?>">
              <input type="number" step="1" min="0" name="low_balance_threshold" value="<?= (float)$a['low_balance_threshold'] ?>" class="form-control" style="width:76px;padding:3px 6px;font-size:12px" title="Low balance alert ($)">
              <label style="font-size:11px;display:flex;align-items:center;gap:3px"><input type="checkbox" name="auto_pause_enabled" value="1" <?= $a['auto_pause_enabled'] ? 'checked' : '' ?>> Auto-Pause</label>
              <button type="submit" class="btn btn-secondary btn-xs">Save</button>
            </form>
          </td>
          <td><span class="badge badge-<?= $rec['reconciled'] ? 'active' : 'rejected' ?>"><?= $rec['reconciled'] ? 'Balanced' : 'Diff: ' . $rec['discrepancy'] ?></span></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Immutable Double-Entry Ledger (Latest 50)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Tx ID</th><th>Debit</th><th>Credit</th><th>Amount</th><th>Type</th><th>Ref</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($ledger as $l): ?>
        <tr>
          <td class="mono" style="font-size:11px"><?= e($l['transaction_id']) ?></td>
          <td class="mono" style="font-size:11px"><?= e($l['debit_account']) ?></td>
          <td class="mono" style="font-size:11px"><?= e($l['credit_account']) ?></td>
          <td class="mono fw-600"><?= formatMoney((float)$l['amount']) ?></td>
          <td><span class="badge badge-info"><?= e($l['transaction_type']) ?></span></td>
          <td class="mono" style="font-size:11px"><?= e(($l['reference_type'] ?? '') . ':' . ($l['reference_id'] ?? '')) ?></td>
          <td style="font-size:11px"><?= e($l['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
