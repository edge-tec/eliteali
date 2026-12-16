<?php
$db = db();
$mgId = (int)$user['id'];

// Lazy-add profile & payout default columns if missing
foreach ([
    'phone'                   => 'VARCHAR(50) DEFAULT NULL',
    'discord'                 => 'VARCHAR(100) DEFAULT NULL',
    'whatsapp'                => 'VARCHAR(50) DEFAULT NULL',
    'telegram_chat_id'        => 'VARCHAR(64) DEFAULT NULL',
    'timezone'                => "VARCHAR(64) DEFAULT 'UTC'",
    'default_payment_method'  => 'VARCHAR(50) DEFAULT NULL',
    'default_payment_details' => 'TEXT DEFAULT NULL',
] as $col => $def) {
    try { $db->query("SELECT `$col` FROM users LIMIT 0"); }
    catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
}

$paymentMethods = [
    'paypal' => 'PayPal', 'payoneer' => 'Payoneer', 'wire' => 'Wire Transfer',
    'crypto_btc' => 'Bitcoin (BTC)', 'crypto_usdt' => 'USDT (TRC20)',
    'crypto_eth' => 'Ethereum (ETH)', 'webmoney' => 'WebMoney',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? 'save_profile';

    if ($action === 'regen_api_key') {
        $newKey = generateApiKey();
        $db->prepare("UPDATE users SET api_key=? WHERE id=?")->execute([$newKey, $mgId]);
        flash('success', 'New API key generated.');
        redirect('/manager/profile');
    }

    if ($action === 'test_telegram') {
        $ok = sendManagerTelegramAlert($mgId, 'Test Alert Connected', 'Your Telegram Bot real-time alerts for eliteali.com Manager are working!');
        flash($ok ? 'success' : 'warning', $ok ? 'Test Telegram alert sent!' : 'Could not send Telegram alert. Make sure Admin configured the Telegram Bot Token and your Chat ID is saved & you started the bot.');
        redirect('/manager/profile');
    }

    $first    = trim($_POST['first_name'] ?? '');
    $last     = trim($_POST['last_name'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $skype    = trim($_POST['skype'] ?? '');
    $telegram = trim($_POST['telegram'] ?? '');
    $tgChatId = trim($_POST['telegram_chat_id'] ?? '');
    $whatsapp = trim($_POST['whatsapp'] ?? '');
    $discord  = trim($_POST['discord'] ?? '');
    $tz       = trim($_POST['timezone'] ?? 'UTC');
    if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) $tz = 'UTC';
    $theme    = ($_POST['theme'] ?? 'dark') === 'light' ? 'light' : 'dark';
    $defMeth  = trim($_POST['default_payment_method'] ?? '');
    if ($defMeth !== '' && !array_key_exists($defMeth, $paymentMethods)) $defMeth = '';
    $defDet   = trim($_POST['default_payment_details'] ?? '');

    $db->prepare("UPDATE users SET first_name=?, last_name=?, phone=?, skype=?, telegram=?, telegram_chat_id=?, whatsapp=?, discord=?, timezone=?, theme=?, default_payment_method=?, default_payment_details=? WHERE id=?")
       ->execute([$first, $last, $phone, $skype, $telegram, $tgChatId ?: null, $whatsapp, $discord, $tz, $theme, $defMeth ?: null, $defDet ?: null, $mgId]);

    if (!empty($_POST['new_password']) && strlen($_POST['new_password']) >= 8) {
        if (!empty($_POST['current_password']) && password_verify($_POST['current_password'], $user['password'])) {
            $db->prepare("UPDATE users SET password=? WHERE id=?")->execute([password_hash($_POST['new_password'], PASSWORD_BCRYPT), $mgId]);
            flash('success', 'Profile and password updated.');
        } else {
            flash('danger', 'Current password incorrect.');
            redirect('/manager/profile');
        }
    } else {
        flash('success', 'Profile & payout preferences updated.');
    }
    redirect('/manager/profile');
}

// Re-fetch fresh user record
$freshStmt = $db->prepare("SELECT * FROM users WHERE id=?");
$freshStmt->execute([$mgId]);
$u = $freshStmt->fetch() ?: $user;

// Fetch recent login history (graceful if table doesn't exist)
$loginLogs = [];
try {
    $ll = $db->prepare("SELECT * FROM login_logs WHERE user_id=? ORDER BY created_at DESC LIMIT 15");
    $ll->execute([$mgId]);
    $loginLogs = $ll->fetchAll();
} catch (Exception $e) {}

$commonTimezones = [
    'UTC', 'America/New_York', 'America/Chicago', 'America/Los_Angeles', 'Europe/London',
    'Europe/Berlin', 'Europe/Moscow', 'Asia/Dubai', 'Asia/Dhaka', 'Asia/Kolkata',
    'Asia/Bangkok', 'Asia/Singapore', 'Asia/Tokyo', 'Australia/Sydney',
];
$curTz = $u['timezone'] ?? 'UTC';
if (!in_array($curTz, $commonTimezones, true)) array_unshift($commonTimezones, $curTz);
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>My Profile &amp; Account</h1>
    <p>Update contact details shown to your affiliates, default payout method, API key, and login security.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Contact &amp; Payout Preferences</span></div>
  <div class="card-body">
    <form method="POST" data-loading>
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="save_profile">
      <div class="form-row">
        <div class="form-group"><label>First Name</label><input type="text" name="first_name" class="form-control" value="<?= e($u['first_name'] ?? '') ?>"></div>
        <div class="form-group"><label>Last Name</label><input type="text" name="last_name" class="form-control" value="<?= e($u['last_name'] ?? '') ?>"></div>
        <div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control" placeholder="+1..." value="<?= e($u['phone'] ?? '') ?>"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Telegram</label><input type="text" name="telegram" class="form-control" placeholder="@username" value="<?= e($u['telegram'] ?? '') ?>"></div>
        <div class="form-group"><label>Telegram Chat ID <small style="color:var(--text-muted)">(for instant bot alerts)</small></label><input type="text" name="telegram_chat_id" class="form-control mono" placeholder="e.g. 512345678" value="<?= e($u['telegram_chat_id'] ?? '') ?>"></div>
        <div class="form-group"><label>WhatsApp</label><input type="text" name="whatsapp" class="form-control" placeholder="+1..." value="<?= e($u['whatsapp'] ?? '') ?>"></div>
        <div class="form-group"><label>Skype</label><input type="text" name="skype" class="form-control" value="<?= e($u['skype'] ?? '') ?>"></div>
        <div class="form-group"><label>Discord</label><input type="text" name="discord" class="form-control" value="<?= e($u['discord'] ?? '') ?>"></div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Timezone</label>
          <select name="timezone" class="form-select">
            <?php foreach ($commonTimezones as $tzOpt): ?>
            <option value="<?= e($tzOpt) ?>" <?= $curTz === $tzOpt ? 'selected' : '' ?>><?= e($tzOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>UI Theme</label>
          <select name="theme" class="form-select">
            <option value="dark" <?= ($u['theme'] ?? 'dark') === 'dark' ? 'selected' : '' ?>>Dark</option>
            <option value="light" <?= ($u['theme'] ?? 'dark') === 'light' ? 'selected' : '' ?>>Light</option>
          </select>
        </div>
      </div>

      <hr style="border-color:var(--border);margin:20px 0">
      <h4 style="font-size:13px;font-weight:700;margin-bottom:12px">Saved Default Payout Method <small style="color:var(--text-muted);font-weight:400">(auto-fills when requesting commission withdrawals)</small></h4>
      <div class="form-row">
        <div class="form-group">
          <label>Default Method</label>
          <select name="default_payment_method" class="form-select">
            <option value="">— None —</option>
            <?php foreach ($paymentMethods as $pk => $pv): ?>
            <option value="<?= $pk ?>" <?= ($u['default_payment_method'] ?? '') === $pk ? 'selected' : '' ?>><?= e($pv) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group" style="flex:2">
          <label>Default Payment Details (Wallet / Email / Bank)</label>
          <input type="text" name="default_payment_details" class="form-control" placeholder="e.g. TRC20 wallet address or PayPal email" value="<?= e($u['default_payment_details'] ?? '') ?>">
        </div>
      </div>

      <hr style="border-color:var(--border);margin:20px 0">
      <h4 style="font-size:13px;font-weight:700;margin-bottom:12px">Change Password <small style="color:var(--text-muted);font-weight:400">(optional)</small></h4>
      <div class="form-row">
        <div class="form-group"><label>Current Password</label><input type="password" name="current_password" class="form-control"></div>
        <div class="form-group"><label>New Password</label><input type="password" name="new_password" class="form-control" placeholder="Min 8 characters"></div>
      </div>
      <button type="submit" class="btn btn-primary">Save Profile</button>
    </form>
    <?php if (!empty($u['telegram_chat_id'])): ?>
    <form method="POST" style="margin-top:12px">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="test_telegram">
      <button type="submit" class="btn btn-secondary btn-sm">Send Test Telegram Alert</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<!-- API Key -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">API Key</span></div>
  <div class="card-body">
    <p style="font-size:12px;color:var(--text-muted);margin-bottom:10px">Keep your API key private. Regenerating it will immediately invalidate the previous key.</p>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <div class="copy-field" style="flex:1;min-width:260px">
        <input type="text" id="mgrApiKey" class="form-control mono" value="<?= e($u['api_key'] ?? '') ?>" readonly style="font-size:12px">
        <button type="button" class="btn btn-secondary btn-sm" data-copy="mgrApiKey">Copy</button>
      </div>
      <form method="POST" style="display:inline">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="regen_api_key">
        <button type="submit" class="btn btn-warning btn-sm" data-confirm="Regenerate your API key? Existing integrations using the old key will stop working.">Regenerate Key</button>
      </form>
    </div>
  </div>
</div>

<!-- Recent Login History -->
<div class="card">
  <div class="card-header"><span class="card-title">Recent Login History</span><a href="/manager/security" class="btn btn-secondary btn-xs">Manage 2FA</a></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Date &amp; Time</th><th>IP Address</th><th>User Agent</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($loginLogs as $ll): ?>
        <tr>
          <td style="font-size:12px"><?= date('M j, Y H:i', strtotime($ll['created_at'])) ?></td>
          <td class="mono" style="font-size:12px"><?= e($ll['ip_address'] ?? $ll['ip'] ?? '—') ?></td>
          <td style="font-size:11px;color:var(--text-muted);max-width:340px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($ll['user_agent'] ?? '—') ?></td>
          <td><span class="badge badge-<?= ($ll['status'] ?? 'success') === 'success' ? 'active' : 'danger' ?>"><?= e($ll['status'] ?? 'success') ?></span></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($loginLogs)): ?>
        <tr><td colspan="4"><div class="empty-state" style="padding:24px"><p>No recent login records found.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
