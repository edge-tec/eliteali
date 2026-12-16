<?php
require_once __DIR__ . '/../../core/migrations/v20261120_06_enterprise_advertiser_wallet.php';
require_once __DIR__ . '/../../core/services/AdvertiserWalletService.php';
try { run_migration_v20261120_06(); } catch (Exception $e) {}

$db = db();
$svc = new AdvertiserWalletService($db);
$advId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    try {
        if ($act === 'request_deposit') {
            $svc->requestDeposit(
                $advId,
                (float)($_POST['amount'] ?? 0),
                trim((string)($_POST['payment_method'] ?? 'wire')),
                trim((string)($_POST['reference_code'] ?? '')),
                trim((string)($_POST['notes'] ?? ''))
            );
            flash('success', 'Deposit request submitted for verification.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('/advertiser/wallet');
}

$wallet = $svc->ensureWallet($advId);
$acct = 'adv_wallet:' . $advId;
$txStmt = $db->prepare("SELECT * FROM ledger_entries WHERE debit_account=? OR credit_account=? ORDER BY id DESC LIMIT 100");
$txStmt->execute([$acct, $acct]);
$entries = $txStmt->fetchAll();

$depStmt = $db->prepare("SELECT * FROM advertiser_deposits WHERE advertiser_id=? ORDER BY id DESC LIMIT 30");
$depStmt->execute([$advId]);
$deposits = $depStmt->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Prepaid Wallet</h1>
    <p>Manage your prepaid balance, submit deposit verifications, and review your financial ledger.</p>
  </div>
</div>

<div class="stats-grid" style="margin-bottom:20px">
  <div class="stat-card"><div class="stat-label">Available Balance</div><div class="stat-value text-success"><?= formatMoney((float)$wallet['available_balance']) ?></div></div>
  <div class="stat-card"><div class="stat-label">Total Deposited</div><div class="stat-value"><?= formatMoney((float)$wallet['total_deposited']) ?></div></div>
  <div class="stat-card"><div class="stat-label">Total Spent</div><div class="stat-value"><?= formatMoney((float)$wallet['total_spent']) ?></div></div>
  <div class="stat-card"><div class="stat-label">Low-Balance Alert</div><div class="stat-value"><?= formatMoney((float)$wallet['low_balance_threshold']) ?></div></div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Submit Deposit Request</span></div>
  <div class="card-body">
    <form method="POST" class="form-row">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="request_deposit">
      <div class="form-group"><label>Amount (USD)</label><input type="number" step="0.01" min="10" name="amount" class="form-control" required></div>
      <div class="form-group">
        <label>Method</label>
        <select name="payment_method" class="form-select">
          <option value="wire">Bank Wire</option>
          <option value="usdt_trc20">USDT (TRC20)</option>
          <option value="usdt_erc20">USDT (ERC20)</option>
          <option value="stripe">Card / Gateway</option>
        </select>
      </div>
      <div class="form-group"><label>Transaction Reference</label><input type="text" name="reference_code" class="form-control" placeholder="TxHash / Wire Ref" required></div>
      <div class="form-group" style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary btn-sm">Submit Deposit</button></div>
    </form>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Deposit History</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Amount</th><th>Method</th><th>Reference</th><th>Status</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($deposits as $d): ?>
        <tr>
          <td class="mono">#<?= (int)$d['id'] ?></td>
          <td class="mono fw-600"><?= formatMoney((float)$d['amount']) ?></td>
          <td><?= e($d['payment_method']) ?></td>
          <td class="mono"><?= e($d['reference_code'] ?: '—') ?></td>
          <td><span class="badge badge-<?= e($d['status']) ?>"><?= e($d['status']) ?></span></td>
          <td style="font-size:12px"><?= e($d['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($deposits)): ?><tr><td colspan="6"><div class="empty-state" style="padding:20px"><p>No deposits yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Wallet Ledger History</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Tx ID</th><th>Type</th><th>Direction</th><th>Amount</th><th>Notes</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($entries as $eRow):
          $isCredit = ($eRow['credit_account'] === $acct);
        ?>
        <tr>
          <td class="mono" style="font-size:11px"><?= e($eRow['transaction_id']) ?></td>
          <td><span class="badge badge-info"><?= e($eRow['transaction_type']) ?></span></td>
          <td><span class="badge badge-<?= $isCredit ? 'active' : 'warning' ?>"><?= $isCredit ? 'Credit' : 'Debit' ?></span></td>
          <td class="mono fw-600 <?= $isCredit ? 'text-success' : 'text-danger' ?>"><?= $isCredit ? '+' : '-' ?><?= formatMoney((float)$eRow['amount']) ?></td>
          <td style="font-size:12px"><?= e($eRow['notes'] ?: '—') ?></td>
          <td style="font-size:12px"><?= e($eRow['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($entries)): ?><tr><td colspan="6"><div class="empty-state" style="padding:20px"><p>No transactions yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
