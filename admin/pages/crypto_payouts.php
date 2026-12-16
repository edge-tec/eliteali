<?php
require_once __DIR__ . '/../../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
require_once __DIR__ . '/../../core/services/CryptoPayoutService.php';
try { run_migration_v20261120_07(); } catch (Exception $e) {}

$db = db();
$svc = new CryptoPayoutService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    if ($act === 'save_provider') {
        $pKey = in_array($_POST['provider_key'] ?? '', ['cryptomus', 'nowpayments'], true) ? $_POST['provider_key'] : 'cryptomus';
        $svc->saveProviderConfig(
            $pKey,
            $pKey === 'cryptomus' ? 'Cryptomus' : 'NOWPayments',
            trim((string)($_POST['api_key'] ?? '')),
            trim((string)($_POST['api_secret'] ?? '')),
            trim((string)($_POST['webhook_secret'] ?? '')),
            isset($_POST['is_enabled']),
            isset($_POST['sandbox_mode']),
            (int)$user['id']
        );
        flash('success', ucfirst($pKey) . ' encrypted credentials updated.');
    } elseif ($act === 'create_payout') {
        $affId   = (int)($_POST['affiliate_id'] ?? 0);
        $amount  = (float)($_POST['amount_usd'] ?? 0);
        $network = strtoupper(trim((string)($_POST['network'] ?? 'TRC20')));
        $wallet  = trim((string)($_POST['wallet_address'] ?? ''));
        $pKey    = in_array($_POST['provider_key'] ?? '', ['cryptomus', 'nowpayments'], true) ? $_POST['provider_key'] : 'cryptomus';
        $minPay  = (float)setting('min_payout', '50');
        $res = $svc->createReservedPayout($affId, $amount, $network, $wallet, $pKey, null, null, max(1.0, $minPay));
        flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'Direct USDT payout #' . $res['tx_id'] . ' reserved and queued for approval.' : ($res['error'] ?? 'Could not queue payout'));
    } elseif ($act === 'execute_payout') {
        $txId = (int)($_POST['tx_id'] ?? 0);
        $res = $svc->approveAndExecute($txId, (int)$user['id'], $user['role']);
        flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'Payout submitted to provider (' . ($res['provider_tx_id'] ?? '') . ').' : ($res['error'] ?? 'Execution failed'));
    }
    redirect('/admin/crypto-payouts');
}

$providers = $db->query("SELECT provider_key, display_name, supported_networks, is_enabled, sandbox_mode, (api_key_enc IS NOT NULL) AS has_key, updated_at FROM crypto_payout_providers ORDER BY id ASC")->fetchAll();
$affiliates = $db->query("SELECT id, username, balance FROM users WHERE role='affiliate' AND status='active' ORDER BY balance DESC, username ASC")->fetchAll();
$txs = $db->query("SELECT t.*, u.username AS aff_name FROM crypto_payout_transactions t LEFT JOIN users u ON u.id=t.affiliate_id ORDER BY t.id DESC LIMIT 100")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Direct USDT Crypto Payouts</h1>
    <p>Monitor TRC20/ERC20/BEP20 payouts via Cryptomus &amp; NOWPayments with encrypted credentials and blockchain settlement verification.</p>
  </div>
  <div>
    <a href="/admin/payments?export=usdt_csv" class="btn btn-secondary btn-sm">Legacy USDT CSV Export</a>
  </div>
</div>

<?php if (!empty($providers)): ?>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px;margin-bottom:20px">
  <?php foreach ($providers as $pr): ?>
  <div class="card">
    <div class="card-body" style="display:flex;justify-content:space-between;align-items:center">
      <div>
        <div class="fw-600"><?= e($pr['display_name'] ?: ucfirst($pr['provider_key'])) ?></div>
        <div style="font-size:11px;color:var(--text-muted)">Key: <?= $pr['has_key'] ? 'Configured (AES-256-GCM)' : 'Not set' ?> · <?= $pr['sandbox_mode'] ? 'Sandbox' : 'Live' ?></div>
      </div>
      <span class="badge badge-<?= $pr['is_enabled'] ? 'active' : 'paused' ?>"><?= $pr['is_enabled'] ? 'Enabled' : 'Disabled' ?></span>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Queue New Direct USDT Payout (Reserves Affiliate Balance)</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="create_payout">
      <div class="form-row">
        <div class="form-group">
          <label>Affiliate</label>
          <select name="affiliate_id" class="form-select" required>
            <option value="">— Select Affiliate —</option>
            <?php foreach ($affiliates as $af): ?>
              <option value="<?= (int)$af['id'] ?>"><?= e($af['username']) ?> (Bal: <?= formatMoney((float)$af['balance']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Provider</label>
          <select name="provider_key" class="form-select">
            <option value="cryptomus">Cryptomus</option>
            <option value="nowpayments">NOWPayments</option>
          </select>
        </div>
        <div class="form-group">
          <label>Network</label>
          <select name="network" class="form-select">
            <option value="TRC20">USDT (TRC20)</option>
            <option value="ERC20">USDT (ERC20)</option>
            <option value="BEP20">USDT (BEP20)</option>
          </select>
        </div>
        <div class="form-group"><label>Amount (USD)</label><input type="number" step="0.01" min="1" name="amount_usd" class="form-control" required></div>
      </div>
      <div class="form-row">
        <div class="form-group" style="grid-column:span 3"><label>USDT Wallet Address</label><input type="text" name="wallet_address" class="form-control mono" placeholder="T... (TRC20) or 0x... (ERC20/BEP20)" required></div>
        <div class="form-group" style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary btn-sm">Reserve &amp; Queue Payout</button></div>
      </div>
    </form>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Configure Crypto Payout Provider (AES-256-GCM Encrypted)</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="save_provider">
      <div class="form-row">
        <div class="form-group">
          <label>Provider</label>
          <select name="provider_key" class="form-select">
            <option value="cryptomus">Cryptomus (TRC20 / ERC20 / BEP20)</option>
            <option value="nowpayments">NOWPayments (TRC20 / ERC20 / BEP20)</option>
          </select>
        </div>
        <div class="form-group"><label>API Key / Merchant ID</label><input type="password" name="api_key" class="form-control" placeholder="Leave blank to keep existing"></div>
        <div class="form-group"><label>API / Payout Secret</label><input type="password" name="api_secret" class="form-control" placeholder="Leave blank to keep existing"></div>
        <div class="form-group"><label>Webhook Secret</label><input type="password" name="webhook_secret" class="form-control" placeholder="Leave blank to keep existing"></div>
      </div>
      <div style="display:flex;gap:16px;align-items:center">
        <label><input type="checkbox" name="is_enabled" value="1" checked> Enabled</label>
        <label><input type="checkbox" name="sandbox_mode" value="1"> Sandbox Mode</label>
        <button type="submit" class="btn btn-primary btn-sm">Save Encrypted Credentials</button>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">USDT Payout Transactions (<?= count($txs) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Affiliate</th><th>Provider</th><th>Network</th><th>Amount</th><th>Wallet</th><th>TxHash</th><th>Status</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($txs as $t): ?>
        <tr>
          <td class="mono">#<?= (int)$t['id'] ?></td>
          <td><?= e($t['aff_name'] ?? '#' . $t['affiliate_id']) ?></td>
          <td><?= e($t['provider_key']) ?></td>
          <td><span class="badge badge-purple"><?= e($t['network']) ?></span></td>
          <td class="mono fw-600"><?= formatMoney((float)$t['amount_usd']) ?></td>
          <td class="mono" style="font-size:11px;max-width:160px;overflow:hidden;text-overflow:ellipsis"><?= e($t['wallet_address']) ?></td>
          <td class="mono" style="font-size:11px"><?= $t['tx_hash'] ? e(substr($t['tx_hash'], 0, 14)) . '…' : '—' ?></td>
          <td><span class="badge badge-<?= e($t['status']) ?>"><?= e($t['status']) ?></span></td>
          <td>
            <?php if ($t['status'] === 'reserved'): ?>
            <form method="POST" style="margin:0">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="execute_payout">
              <input type="hidden" name="tx_id" value="<?= (int)$t['id'] ?>">
              <button type="submit" class="btn btn-success btn-xs">Approve &amp; Dispatch</button>
            </form>
            <?php else: ?>
              <span class="text-muted" style="font-size:11px"><?= e($t['failure_reason'] ?: '—') ?></span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($txs)): ?><tr><td colspan="9"><div class="empty-state" style="padding:24px"><p>No direct crypto payout transactions yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
