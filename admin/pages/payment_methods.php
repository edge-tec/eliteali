<?php
$db = db();

// ── Migration: ensure payment_methods table exists & seed defaults ──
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

// ── Handle actions ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    if ($action === 'save') {
        $key       = strtolower(preg_replace('/[^a-z0-9_]/i', '_', trim($_POST['method_key'] ?? '')));
        $label     = trim($_POST['label'] ?? '');
        $icon      = trim($_POST['icon'] ?? '💳') ?: '💳';
        $fieldType = in_array($_POST['field_type'] ?? '', ['email','wire','crypto','custom']) ? $_POST['field_type'] : 'email';
        $cryptoCur = $fieldType === 'crypto' ? trim($_POST['crypto_currencies'] ?? '') : null;
        $customF   = $fieldType === 'custom' ? trim($_POST['custom_fields'] ?? '') : null;
        $placeh    = trim($_POST['placeholder'] ?? '') ?: null;
        $status    = ($_POST['status'] ?? 'active') === 'disabled' ? 'disabled' : 'active';

        if (!$key || !$label) { flash('danger', 'Method key and label are required.'); redirect('/admin/payment-methods'); }

        try {
            if ($id) {
                $db->prepare("UPDATE payment_methods SET method_key=?, label=?, icon=?, field_type=?, crypto_currencies=?, custom_fields=?, placeholder=?, status=? WHERE id=?")
                   ->execute([$key, $label, $icon, $fieldType, $cryptoCur, $customF, $placeh, $status, $id]);
                flash('success', 'Payment method updated.');
            } else {
                $db->prepare("INSERT INTO payment_methods (method_key, label, icon, field_type, crypto_currencies, custom_fields, placeholder, status) VALUES (?,?,?,?,?,?,?,?)")
                   ->execute([$key, $label, $icon, $fieldType, $cryptoCur, $customF, $placeh, $status]);
                flash('success', 'Payment method added.');
            }
        } catch (PDOException $e) {
            flash('danger', 'Error: method key may already exist.');
        }
        redirect('/admin/payment-methods');
    }

    if ($action === 'toggle' && $id) {
        $db->prepare("UPDATE payment_methods SET status = IF(status='active','disabled','active') WHERE id=?")->execute([$id]);
        flash('success', 'Status changed.');
        redirect('/admin/payment-methods');
    }

    if ($action === 'delete' && $id) {
        $row = $db->prepare("SELECT is_system FROM payment_methods WHERE id=?");
        $row->execute([$id]); $row = $row->fetch();
        if ($row && (int)$row['is_system'] === 1) {
            flash('warning', 'System methods cannot be deleted. You can disable them instead.');
        } else {
            $db->prepare("DELETE FROM payment_methods WHERE id=?")->execute([$id]);
            flash('success', 'Method deleted.');
        }
        redirect('/admin/payment-methods');
    }
}

$methods = $db->query("SELECT * FROM payment_methods ORDER BY sort_order ASC, id ASC")->fetchAll();

$editMethod = null;
if (isset($_GET['edit'])) {
    $s = $db->prepare("SELECT * FROM payment_methods WHERE id=?");
    $s->execute([(int)$_GET['edit']]);
    $editMethod = $s->fetch() ?: null;
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Payment Methods</h1>
    <p>Configure payment methods affiliates can choose for their payouts.</p>
  </div>
  <a href="?new=1" class="btn btn-primary">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
    Add Method
  </a>
</div>

<?php if ($editMethod || isset($_GET['new'])): ?>
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title"><?= $editMethod ? 'Edit' : 'Add' ?> Payment Method</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= $editMethod['id'] ?? 0 ?>">
      <div class="form-row" style="grid-template-columns:1fr 2fr 80px">
        <div class="form-group">
          <label>Method Key <small style="color:var(--text-muted)">(no spaces)</small></label>
          <input type="text" name="method_key" class="form-control" value="<?= e($editMethod['method_key'] ?? '') ?>" placeholder="e.g. paypal, btc" required <?= !empty($editMethod['is_system']) ? 'readonly' : '' ?>>
        </div>
        <div class="form-group">
          <label>Display Label</label>
          <input type="text" name="label" class="form-control" value="<?= e($editMethod['label'] ?? '') ?>" placeholder="e.g. PayPal" required>
        </div>
        <div class="form-group">
          <label>Icon</label>
          <input type="text" name="icon" class="form-control" value="<?= e($editMethod['icon'] ?? '💳') ?>" placeholder="💳" maxlength="4">
        </div>
      </div>
      <div class="form-row" style="grid-template-columns:1fr 1fr">
        <div class="form-group">
          <label>Field Type</label>
          <select name="field_type" class="form-select" id="fieldTypeSelect" onchange="toggleFieldExtras()">
            <?php foreach (['email'=>'Email / Account ID (single field)', 'wire'=>'Wire Transfer (structured fields)', 'crypto'=>'Cryptocurrency (currency dropdown + wallet)', 'custom'=>'Custom (define your own fields)'] as $v=>$l): ?>
            <option value="<?= $v ?>" <?= ($editMethod['field_type'] ?? 'email') === $v ? 'selected' : '' ?>><?= e($l) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Status</label>
          <select name="status" class="form-select">
            <option value="active"   <?= ($editMethod['status'] ?? 'active') === 'active'   ? 'selected' : '' ?>>Active</option>
            <option value="disabled" <?= ($editMethod['status'] ?? '')       === 'disabled' ? 'selected' : '' ?>>Disabled</option>
          </select>
        </div>
      </div>

      <div class="form-group" id="placeholderRow">
        <label>Placeholder Text</label>
        <input type="text" name="placeholder" class="form-control" value="<?= e($editMethod['placeholder'] ?? '') ?>" placeholder="e.g. Your PayPal email address">
      </div>

      <div class="form-group" id="cryptoRow" style="display:none">
        <label>Supported Currencies <small style="color:var(--text-muted)">(comma-separated, will appear as dropdown options)</small></label>
        <input type="text" name="crypto_currencies" class="form-control" value="<?= e($editMethod['crypto_currencies'] ?? 'USDT,BTC,LTC,ETH') ?>" placeholder="USDT,BTC,LTC,ETH">
      </div>

      <div class="form-group" id="customRow" style="display:none">
        <label>Custom Fields <small style="color:var(--text-muted)">(format: <code>key:Label</code>, comma-separated)</small></label>
        <textarea name="custom_fields" class="form-control" rows="2" placeholder="account_id:Account ID, full_name:Full Name"><?= e($editMethod['custom_fields'] ?? '') ?></textarea>
      </div>

      <div style="display:flex;gap:8px;margin-top:16px">
        <button type="submit" class="btn btn-primary"><?= $editMethod ? 'Update Method' : 'Add Method' ?></button>
        <a href="/admin/payment-methods" class="btn btn-secondary">Cancel</a>
      </div>
    </form>
  </div>
</div>
<script>
function toggleFieldExtras() {
  var t = document.getElementById('fieldTypeSelect').value;
  document.getElementById('placeholderRow').style.display = (t === 'email' || t === 'crypto') ? '' : 'none';
  document.getElementById('cryptoRow').style.display      = t === 'crypto' ? '' : 'none';
  document.getElementById('customRow').style.display      = t === 'custom' ? '' : 'none';
}
toggleFieldExtras();
</script>
<?php endif; ?>

<div class="card">
  <div class="card-header"><span class="card-title">Payment Methods (<?= count($methods) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th style="width:50px">Icon</th>
          <th>Label</th>
          <th>Key</th>
          <th>Field Type</th>
          <th>Details</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($methods as $m): ?>
        <tr>
          <td style="font-size:20px"><?= e($m['icon']) ?></td>
          <td><strong><?= e($m['label']) ?></strong>
            <?php if ($m['is_system']): ?><span class="badge badge-info" style="font-size:9px;margin-left:6px">SYSTEM</span><?php endif; ?>
          </td>
          <td class="mono" style="font-size:12px;color:var(--text-muted)"><?= e($m['method_key']) ?></td>
          <td><span class="badge badge-purple" style="font-size:10px"><?= e($m['field_type']) ?></span></td>
          <td style="font-size:12px;color:var(--text-muted);max-width:300px">
            <?php if ($m['field_type'] === 'crypto' && $m['crypto_currencies']): ?>
            <?= e($m['crypto_currencies']) ?>
            <?php elseif ($m['field_type'] === 'wire'): ?>
            Name, Bank, Address, SWIFT, Account, Routing
            <?php elseif ($m['field_type'] === 'custom' && $m['custom_fields']): ?>
            <?= e($m['custom_fields']) ?>
            <?php else: ?>
            <?= e($m['placeholder'] ?: '—') ?>
            <?php endif; ?>
          </td>
          <td><span class="badge badge-<?= $m['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($m['status']) ?></span></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <a href="?edit=<?= $m['id'] ?>" class="btn btn-secondary btn-xs">Edit</a>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="id" value="<?= $m['id'] ?>">
                <button type="submit" class="btn btn-warning btn-xs"><?= $m['status'] === 'active' ? 'Disable' : 'Enable' ?></button>
              </form>
              <?php if (!$m['is_system']): ?>
              <form method="POST" style="display:inline" onsubmit="return confirm('Delete this method? Affiliates currently using it will need to pick a new one.')">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $m['id'] ?>">
                <button type="submit" class="btn btn-danger btn-xs">Delete</button>
              </form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
