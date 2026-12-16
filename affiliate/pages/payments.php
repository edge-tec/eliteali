<?php
$db = db();
$affId = $user['id'];
$minPayout = (float)setting('min_payout', 200);
$balance = (float)$user['balance'];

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

// Ensure payment_methods table exists (lazy migration on first affiliate visit too)
try {
    $db->query("SELECT id FROM payment_methods LIMIT 1");
} catch (Exception $e) {
    $db->exec("
    CREATE TABLE IF NOT EXISTS `payment_methods` (
      `id` INT AUTO_INCREMENT PRIMARY KEY,
      `method_key` VARCHAR(50) NOT NULL UNIQUE,
      `label` VARCHAR(100) NOT NULL,
      `icon` VARCHAR(20) DEFAULT '💳',
      `field_type` ENUM('email','wire','crypto','custom') DEFAULT 'email',
      `crypto_currencies` VARCHAR(255) NULL,
      `custom_fields` TEXT NULL,
      `placeholder` VARCHAR(255) NULL,
      `status` ENUM('active','disabled') DEFAULT 'active',
      `is_system` TINYINT(1) DEFAULT 0,
      `sort_order` INT DEFAULT 0,
      `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $defaults = [
        ['paypal',   'PayPal',         '💳', 'email',  null,             null, 'Your PayPal email address',                  1, 10],
        ['payoneer', 'Payoneer',       '🏦', 'email',  null,             null, 'Your Payoneer email or account ID',          1, 20],
        ['wise',     'Wise',           '🟢', 'email',  null,             null, 'Your Wise account email',                    1, 30],
        ['wire',     'Wire Transfer',  '🏛️', 'wire',   null,             null, null,                                          1, 40],
        ['crypto',   'Cryptocurrency', '₿',  'crypto', 'USDT,BTC,LTC,ETH', null, 'Your wallet address',                      1, 50],
    ];
    $ins = $db->prepare("INSERT INTO payment_methods (method_key, label, icon, field_type, crypto_currencies, custom_fields, placeholder, is_system, sort_order) VALUES (?,?,?,?,?,?,?,?,?)");
    foreach ($defaults as $d) $ins->execute($d);
}

$methods = $db->query("SELECT * FROM payment_methods WHERE status='active' ORDER BY sort_order ASC, id ASC")->fetchAll();
$methodsByKey = [];
foreach ($methods as $m) $methodsByKey[$m['method_key']] = $m;

// Build details from POST based on selected method's field_type
function buildPaymentDetails(array $method, array $post): array {
    $payload = ['method' => $method['method_key']];
    switch ($method['field_type']) {
        case 'email':
            $payload['value'] = trim($post['pm_value'] ?? '');
            break;
        case 'wire':
            $payload['fields'] = [
                'name'           => trim($post['wire_name'] ?? ''),
                'bank_name'      => trim($post['wire_bank_name'] ?? ''),
                'address'        => trim($post['wire_address'] ?? ''),
                'swift'          => trim($post['wire_swift'] ?? ''),
                'account_number' => trim($post['wire_account'] ?? ''),
                'routing_number' => trim($post['wire_routing'] ?? ''),
            ];
            break;
        case 'crypto':
            $payload['currency'] = trim($post['crypto_currency'] ?? '');
            $payload['address']  = trim($post['crypto_address'] ?? '');
            break;
        case 'custom':
            $fields = [];
            foreach (parseCustomFieldDefs($method['custom_fields']) as $key => $label) {
                $fields[$key] = trim($post['custom_' . $key] ?? '');
            }
            $payload['fields'] = $fields;
            break;
    }
    return $payload;
}

function parseCustomFieldDefs(?string $defs): array {
    $out = [];
    if (!$defs) return $out;
    foreach (explode(',', $defs) as $piece) {
        $piece = trim($piece);
        if (!$piece) continue;
        $parts = explode(':', $piece, 2);
        $key = strtolower(preg_replace('/[^a-z0-9_]/i', '_', trim($parts[0])));
        $label = isset($parts[1]) ? trim($parts[1]) : ucfirst($key);
        if ($key) $out[$key] = $label;
    }
    return $out;
}

function paymentDetailsValid(array $method, array $payload): bool {
    if ($method['field_type'] === 'email')  return !empty($payload['value']);
    if ($method['field_type'] === 'crypto') {
        $curr = (string)($payload['currency'] ?? '');
        $addr = (string)($payload['address'] ?? '');
        if ($curr === '' || $addr === '') return false;
        return validateCryptoAddress($curr, $addr);
    }
    if ($method['field_type'] === 'wire') {
        $f = $payload['fields'] ?? [];
        return !empty($f['name']) && !empty($f['bank_name']) && !empty($f['account_number']);
    }
    if ($method['field_type'] === 'custom') {
        foreach (($payload['fields'] ?? []) as $v) if ($v) return true;
        return false;
    }
    return false;
}

function summarizePaymentDetails(array $method, array $payload): string {
    if ($method['field_type'] === 'email')  return $payload['value'] ?? '';
    if ($method['field_type'] === 'crypto') return ($payload['currency'] ?? '') . ': ' . ($payload['address'] ?? '');
    if ($method['field_type'] === 'wire') {
        $f = $payload['fields'] ?? [];
        return ($f['bank_name'] ?? '') . ' · ' . ($f['account_number'] ?? '');
    }
    if ($method['field_type'] === 'custom') {
        $bits = [];
        foreach (($payload['fields'] ?? []) as $k => $v) if ($v) $bits[] = $k . '=' . $v;
        return implode(' · ', $bits);
    }
    return '';
}

require_once __DIR__ . '/../../core/services/KycComplianceService.php';
$kycSvc     = new KycComplianceService($db);
$kycSummary = $kycSvc->getWithdrawableSummary((int)$affId);
$kycUnlocked = !empty($kycSummary['kyc_ok']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF token. Please refresh and try again.'); redirect('/affiliate/payments'); }
    if (!$kycUnlocked) {
        flash('danger', 'KYC verification is required to unlock payments. Please submit your National ID Card, Passport, or Driving License first.');
        redirect('/affiliate/kyc');
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'save_method') {
        $methodKey = trim($_POST['method'] ?? '');
        if (!isset($methodsByKey[$methodKey])) { flash('danger', 'Invalid payment method.'); redirect('/affiliate/payments'); }
        $method = $methodsByKey[$methodKey];
        $payload = buildPaymentDetails($method, $_POST);
        if (!paymentDetailsValid($method, $payload)) {
            $errMsg = $method['field_type'] === 'crypto'
                ? 'Invalid ' . e($payload['currency'] ?? 'Crypto') . ' wallet address format. Please double-check your address.'
                : 'Please fill in all required fields.';
            flash('danger', $errMsg);
            redirect('/affiliate/payments');
        }
        $db->prepare("UPDATE users SET payment_method=?, payment_details=? WHERE id=?")
           ->execute([$methodKey, json_encode($payload), $affId]);
        flash('success', 'Payment method saved.');
        redirect('/affiliate/payments');
    }

    if ($action === 'request') {
        $rawAmt = (float)($_POST['amount'] ?? 0);
        if (!is_finite($rawAmt) || $rawAmt <= 0) { flash('danger', 'Invalid withdrawal amount.'); redirect('/affiliate/payments'); }
        $amount = round($rawAmt, 4);
        if ($amount < $minPayout) { flash('danger', 'Minimum payout is ' . formatMoney($minPayout)); redirect('/affiliate/payments'); }
        try {
            require_once __DIR__ . '/../../core/services/KycComplianceService.php';
            $kycChk = (new KycComplianceService($db))->canWithdraw((int)$affId, $amount);
            if (!$kycChk['ok']) {
                flash('danger', $kycChk['error'] ?? 'Payout blocked by KYC / holdback policy.');
                redirect('/affiliate/payments');
            }
        } catch (Throwable $e) {}

        try {
            $db->beginTransaction();
            // Lock affiliate row to prevent concurrent double-withdrawal race conditions
            $uLock = $db->prepare("SELECT balance, payment_method, payment_details FROM users WHERE id=? FOR UPDATE");
            $uLock->execute([$affId]);
            $lockedUser = $uLock->fetch();
            $lockedBalance = (float)($lockedUser['balance'] ?? 0);
            if ($amount > $lockedBalance + 0.0001) {
                $db->rollBack();
                flash('danger', 'Insufficient balance.');
                redirect('/affiliate/payments');
            }
            $savedMethodKey = (string)($lockedUser['payment_method'] ?? '');
            if ($savedMethodKey === '' || !isset($methodsByKey[$savedMethodKey])) {
                $db->rollBack();
                flash('danger', 'Please save your payment method first.');
                redirect('/affiliate/payments');
            }
            $ps = $db->prepare("SELECT COUNT(*) FROM payment_requests WHERE affiliate_id=? AND status='pending'");
            $ps->execute([$affId]);
            if ((int)$ps->fetchColumn() > 0) {
                $db->rollBack();
                flash('danger', 'You already have a pending payment request.');
                redirect('/affiliate/payments');
            }

            $payload  = json_decode((string)($lockedUser['payment_details'] ?? ''), true) ?: [];
            $detailsForReq = summarizePaymentDetails($methodsByKey[$savedMethodKey], $payload);

            $db->prepare("INSERT INTO payment_requests (affiliate_id, amount, method, details, balance_deducted) VALUES (?,?,?,?,1)")
               ->execute([$affId, $amount, $savedMethodKey, $detailsForReq]);
            $reqId = (int)$db->lastInsertId();
            $res = applyBalanceChange($affId, -$amount, 'Withdrawal requested', 'payment_request', $reqId, 'Withdrawal request #' . $reqId);
            if (!$res['ok']) { $db->rollBack(); flash('danger', $res['message'] ?: 'Failed to deduct balance.'); redirect('/affiliate/payments'); }
            $db->commit();
            try {
                require_once __DIR__ . '/../../core/webhooks.php';
                WebhookDispatcher::dispatch('payout.requested', [
                    'request_id'   => $reqId,
                    'affiliate_id' => $affId,
                    'username'     => $user['username'] ?? '',
                    'amount'       => $amount,
                    'method'       => $savedMethodKey,
                    'details'      => $detailsForReq,
                ]);
            } catch (Throwable $e) {}
            flash('success', 'Payment request submitted. ' . formatMoney($amount) . ' deducted from balance. Processing time: 1–5 business days.');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Failed to submit payment request.');
        }
        redirect('/affiliate/payments');
    }
}

// Refresh user data
$s = $db->prepare("SELECT * FROM users WHERE id=?"); $s->execute([$affId]); $user = $s->fetch();
$savedDetails = json_decode($user['payment_details'] ?? '', true) ?: [];
$savedMethod  = $user['payment_method'] ?? '';

$s = $db->prepare("SELECT COALESCE(SUM(payout),0) FROM conversions WHERE affiliate_id=? AND status='approved'"); $s->execute([$affId]); $totalEarned = (float)$s->fetchColumn();
$s = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM payment_requests WHERE affiliate_id=? AND status='paid'"); $s->execute([$affId]); $totalPaid = (float)$s->fetchColumn();
$requests = $db->prepare("SELECT * FROM payment_requests WHERE affiliate_id=? ORDER BY created_at DESC LIMIT 50"); $requests->execute([$affId]); $requests = $requests->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Payments</h1>
    <p>Withdraw your earnings. Minimum payout: <?= formatMoney($minPayout) ?></p>
  </div>
  <?php if (!$kycUnlocked): ?>
  <a href="/affiliate/kyc" class="btn btn-warning">🔒 Verify KYC to Unlock Payments</a>
  <?php elseif ($balance >= $minPayout && $savedMethod): ?>
  <button class="btn btn-primary" data-modal="reqModal">Request Withdrawal</button>
  <?php endif; ?>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:24px">
  <div class="stat-card"><div class="stat-value" style="font-size:24px;color:var(--green)"><?= formatMoney($balance) ?></div><div class="stat-label">Available Balance</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:22px"><?= formatMoney($totalEarned) ?></div><div class="stat-label">Total Earned</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:22px"><?= formatMoney($totalPaid) ?></div><div class="stat-label">Total Paid</div></div>
</div>

<?php if (!$kycUnlocked): ?>
<!-- KYC Gate: Payment Method & Withdrawals Locked -->
<div class="card" style="margin-bottom:20px;border:1px solid rgba(245,158,11,0.45)">
  <div class="card-header">
    <span class="card-title">🔒 Payment Option Locked — KYC Verification Required</span>
    <span class="badge badge-<?= $kycSummary['kyc_status'] === 'pending' ? 'pending' : 'rejected' ?>" style="font-size:11px;text-transform:capitalize">
      KYC: <?= e($kycSummary['kyc_status']) ?>
    </span>
  </div>
  <div class="card-body" style="padding:28px 24px;text-align:center">
    <div style="width:58px;height:58px;margin:0 auto 14px;border-radius:16px;background:rgba(245,158,11,0.14);color:var(--yellow);display:flex;align-items:center;justify-content:center">
      <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
    </div>
    <?php if ($kycSummary['kyc_status'] === 'pending'): ?>
      <h3 style="margin:0 0 8px;font-size:18px">Your KYC Document is Under Review</h3>
      <p style="color:var(--text-secondary);max-width:520px;margin:0 auto 18px;font-size:13.5px">
        Thank you for submitting your identity verification. Our compliance team is reviewing your document — once approved, your <strong>Payment Method</strong> setup and <strong>Withdrawal</strong> options will unlock automatically.
      </p>
      <a href="/affiliate/kyc" class="btn btn-secondary">View KYC Submission Status</a>
    <?php else: ?>
      <h3 style="margin:0 0 8px;font-size:18px">Verify Your Identity to Unlock Payments</h3>
      <p style="color:var(--text-secondary);max-width:540px;margin:0 auto 18px;font-size:13.5px">
        To protect our network and comply with payout regulations, you must submit a clear copy of your <strong>National ID Card</strong>, <strong>Passport</strong>, or <strong>Driving License</strong> before setting up a payment method or requesting withdrawals.
      </p>
      <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-bottom:20px">
        <span class="badge badge-info" style="padding:6px 12px">🪪 National ID Card</span>
        <span class="badge badge-info" style="padding:6px 12px">🛂 Passport</span>
        <span class="badge badge-info" style="padding:6px 12px">🚗 Driving License</span>
      </div>
      <a href="/affiliate/kyc" class="btn btn-primary">Complete KYC Verification Now →</a>
    <?php endif; ?>
  </div>
</div>
<?php else: ?>
<!-- Payment Method Setup -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <span class="card-title">My Payment Method</span>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <?php if ($kycSummary['kyc_status'] === 'approved'): ?>
      <span class="badge badge-approved" style="font-size:11px">✓ KYC Verified</span>
      <?php endif; ?>
      <?php if ($savedMethod && isset($methodsByKey[$savedMethod])): ?>
      <span class="badge badge-active" style="font-size:11px"><?= e($methodsByKey[$savedMethod]['icon']) ?> <?= e($methodsByKey[$savedMethod]['label']) ?> · Saved</span>
      <?php else: ?>
      <span class="badge badge-paused" style="font-size:11px">Not configured</span>
      <?php endif; ?>
    </div>
  </div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="save_method">

      <div class="form-group">
        <label>Choose Payment Method</label>
        <select name="method" id="pmSelect" class="form-select" onchange="renderPmFields(this.value)" required>
          <option value="">— Select a method —</option>
          <?php foreach ($methods as $m): ?>
          <option value="<?= e($m['method_key']) ?>" <?= $savedMethod === $m['method_key'] ? 'selected' : '' ?>><?= e($m['icon']) ?> <?= e($m['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Email-type fields -->
      <div class="pm-fields" data-type="email" style="display:none">
        <div class="form-group">
          <label>Account / Email</label>
          <input type="text" name="pm_value" id="pmEmail" class="form-control" value="<?= e($savedDetails['value'] ?? '') ?>" placeholder="">
        </div>
      </div>

      <!-- Wire-type fields -->
      <div class="pm-fields" data-type="wire" style="display:none">
        <div class="form-row">
          <div class="form-group">
            <label>Account Holder Name *</label>
            <input type="text" name="wire_name" class="form-control" value="<?= e($savedDetails['fields']['name'] ?? '') ?>">
          </div>
          <div class="form-group">
            <label>Bank Name *</label>
            <input type="text" name="wire_bank_name" class="form-control" value="<?= e($savedDetails['fields']['bank_name'] ?? '') ?>">
          </div>
        </div>
        <div class="form-group">
          <label>Bank Address</label>
          <input type="text" name="wire_address" class="form-control" value="<?= e($savedDetails['fields']['address'] ?? '') ?>" placeholder="Street, City, Country">
        </div>
        <div class="form-row" style="grid-template-columns:1fr 1fr 1fr">
          <div class="form-group">
            <label>SWIFT / BIC</label>
            <input type="text" name="wire_swift" class="form-control" value="<?= e($savedDetails['fields']['swift'] ?? '') ?>">
          </div>
          <div class="form-group">
            <label>Account Number / IBAN *</label>
            <input type="text" name="wire_account" class="form-control" value="<?= e($savedDetails['fields']['account_number'] ?? '') ?>">
          </div>
          <div class="form-group">
            <label>Routing Number</label>
            <input type="text" name="wire_routing" class="form-control" value="<?= e($savedDetails['fields']['routing_number'] ?? '') ?>">
          </div>
        </div>
      </div>

      <!-- Crypto-type fields -->
      <div class="pm-fields" data-type="crypto" style="display:none">
        <div class="form-row">
          <div class="form-group">
            <label>Currency *</label>
            <select name="crypto_currency" id="cryptoCurrency" class="form-select"></select>
          </div>
          <div class="form-group" style="grid-column:span 2">
            <label>Wallet Address *</label>
            <input type="text" name="crypto_address" class="form-control" value="<?= e($savedDetails['address'] ?? '') ?>" placeholder="Your wallet address">
          </div>
        </div>
      </div>

      <!-- Custom-type fields (rendered via JS) -->
      <div class="pm-fields" data-type="custom" style="display:none">
        <div id="customFieldsContainer"></div>
      </div>

      <button type="submit" class="btn btn-primary">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
        Save Payment Method
      </button>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header"><span class="card-title">Payment History</span></div>
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead><tr><th>#</th><th>Amount</th><th>Method</th><th>Status</th><th>Notes</th><th>Requested</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($requests as $r): ?>
        <tr>
          <td data-label="#" class="text-muted mono">#<?= $r['id'] ?></td>
          <td data-label="Amount" class="text-success fw-600"><?= formatMoney($r['amount']) ?></td>
          <td data-label="Method" class="text-muted"><?= e($methodsByKey[$r['method']]['label'] ?? $r['method'] ?: '—') ?></td>
          <td data-label="Status"><span class="badge badge-<?= e($r['status']) ?>"><?= e($r['status']) ?></span></td>
          <td data-label="Notes" class="text-muted" style="font-size:12px;max-width:150px;overflow:hidden;text-overflow:ellipsis"><?= e($r['notes'] ?: '—') ?></td>
          <td data-label="Requested" class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($r['created_at'])) ?></td>
          <td data-label="Actions">
            <div style="display:flex;gap:4px;flex-wrap:wrap;justify-content:flex-end">
              <a href="/affiliate/payment-receipt?id=<?= $r['id'] ?>" target="_blank" class="btn btn-secondary btn-xs">Receipt</a>
              <a href="/affiliate/invoice?id=<?= $r['id'] ?>" target="_blank" class="btn btn-warning btn-xs">Invoice</a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($requests)): ?><tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No payment requests yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Request Modal -->
<div class="modal-overlay" id="reqModal">
  <div class="modal modal-lg">
    <div class="modal-header"><h3 class="modal-title">Request Withdrawal</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <div class="alert alert-info">
        Available: <strong><?= formatMoney($balance) ?></strong> · Minimum: <strong><?= formatMoney($minPayout) ?></strong>
        <?php if ($savedMethod && isset($methodsByKey[$savedMethod])): ?>
        <br>Method: <strong><?= e($methodsByKey[$savedMethod]['icon']) ?> <?= e($methodsByKey[$savedMethod]['label']) ?></strong> — <?= e(summarizePaymentDetails($methodsByKey[$savedMethod], $savedDetails)) ?>
        <?php endif; ?>
      </div>
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="request">
        <div class="form-group">
          <label>Amount *</label>
          <input type="number" step="0.01" min="<?= $minPayout ?>" max="<?= $balance ?>" name="amount" class="form-control" placeholder="<?= $minPayout ?>" required>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Submit Request</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
const PM_DEFS = <?= json_encode(array_map(function($m) {
    return [
        'key'        => $m['method_key'],
        'label'      => $m['label'],
        'type'       => $m['field_type'],
        'placeholder'=> $m['placeholder'],
        'currencies' => $m['crypto_currencies'] ? array_map('trim', explode(',', $m['crypto_currencies'])) : [],
        'custom'     => parseCustomFieldDefs($m['custom_fields']),
    ];
}, $methods)) ?>;
const SAVED_DETAILS = <?= json_encode($savedDetails) ?>;
const SAVED_METHOD  = <?= json_encode($savedMethod) ?>;

function renderPmFields(methodKey) {
  document.querySelectorAll('.pm-fields').forEach(el => el.style.display = 'none');
  if (!methodKey) return;
  const def = PM_DEFS.find(d => d.key === methodKey);
  if (!def) return;
  const wrap = document.querySelector('.pm-fields[data-type="' + def.type + '"]');
  if (!wrap) return;
  wrap.style.display = '';

  if (def.type === 'email') {
    const inp = document.getElementById('pmEmail');
    inp.placeholder = def.placeholder || 'Account / email';
    if (methodKey !== SAVED_METHOD) inp.value = '';
  }
  if (def.type === 'crypto') {
    const sel = document.getElementById('cryptoCurrency');
    sel.innerHTML = '';
    def.currencies.forEach(c => {
      const opt = document.createElement('option');
      opt.value = c; opt.textContent = c;
      if (methodKey === SAVED_METHOD && SAVED_DETAILS.currency === c) opt.selected = true;
      sel.appendChild(opt);
    });
  }
  if (def.type === 'custom') {
    const container = document.getElementById('customFieldsContainer');
    container.innerHTML = '';
    Object.entries(def.custom).forEach(([key, label]) => {
      const fg = document.createElement('div');
      fg.className = 'form-group';
      const savedVal = (methodKey === SAVED_METHOD && SAVED_DETAILS.fields && SAVED_DETAILS.fields[key]) || '';
      fg.innerHTML = '<label>' + label + '</label><input type="text" name="custom_' + key + '" class="form-control" value="' + escapeHtml(savedVal) + '">';
      container.appendChild(fg);
    });
  }
}

function escapeHtml(s) {
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

const pmSelEl = document.getElementById('pmSelect');
if (pmSelEl) renderPmFields(pmSelEl.value);
</script>
