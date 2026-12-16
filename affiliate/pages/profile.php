<?php
$db = db();

// Lazy-add telegram_chat_id column if missing
try { $db->query("SELECT telegram_chat_id FROM users LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN telegram_chat_id VARCHAR(64) DEFAULT NULL"); } catch (Exception $e2) {} }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'profile') {
        $tgChatId = trim($_POST['telegram_chat_id'] ?? '');
        $db->prepare("UPDATE users SET first_name=?, last_name=?, company=?, skype=?, telegram=?, telegram_chat_id=?, country=? WHERE id=?")->execute([
            $_POST['first_name'] ?? '', $_POST['last_name'] ?? '', $_POST['company'] ?? '',
            $_POST['skype'] ?? '', $_POST['telegram'] ?? '', $tgChatId ?: null, $_POST['country'] ?? '',
            $user['id']
        ]);
        flash('success', 'Profile updated.');
    } elseif ($action === 'test_telegram') {
        $ok = sendManagerTelegramAlert((int)$user['id'], 'Test Alert Connected', 'Your Telegram Bot real-time conversion & payout alerts are active!');
        flash($ok ? 'success' : 'warning', $ok ? 'Test Telegram alert sent!' : 'Could not send Telegram alert. Verify your Chat ID is saved, you started the bot, and Admin configured the Bot Token.');
    } elseif ($action === 'password') {
        $current = $_POST['current_password'] ?? '';
        $new = $_POST['new_password'] ?? '';
        if (!password_verify($current, $user['password'])) {
            flash('danger', 'Current password is incorrect.');
        } elseif (strlen($new) < 8) {
            flash('danger', 'New password must be at least 8 characters.');
        } else {
            $db->prepare("UPDATE users SET password=? WHERE id=?")->execute([password_hash($new, PASSWORD_BCRYPT), $user['id']]);
            flash('success', 'Password changed successfully.');
        }
    }
    redirect('/affiliate/profile');
}

// Refresh user data
$s = $db->prepare("SELECT * FROM users WHERE id=?"); $s->execute([$user['id']]);
$user = $s->fetch();
?>

<div class="page-header">
  <div class="page-header-left"><h1>My Profile</h1><p>Manage your account settings.</p></div>
</div>

<div class="grid-2">
  <!-- Profile Form -->
  <div class="card">
    <div class="card-header"><span class="card-title">Account Information</span></div>
    <div class="card-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="profile">
        <div class="form-row">
          <div class="form-group"><label>First Name</label><input type="text" name="first_name" class="form-control" value="<?= e($user['first_name'] ?? '') ?>"></div>
          <div class="form-group"><label>Last Name</label><input type="text" name="last_name" class="form-control" value="<?= e($user['last_name'] ?? '') ?>"></div>
        </div>
        <div class="form-group"><label>Email</label><input type="text" class="form-control" value="<?= e($user['email']) ?>" disabled style="opacity:.6"></div>
        <div class="form-group"><label>Username</label><input type="text" class="form-control" value="<?= e($user['username']) ?>" disabled style="opacity:.6"></div>
        <div class="form-group"><label>Company</label><input type="text" name="company" class="form-control" value="<?= e($user['company'] ?? '') ?>"></div>
        <div class="form-row">
          <div class="form-group"><label>Skype</label><input type="text" name="skype" class="form-control" value="<?= e($user['skype'] ?? '') ?>"></div>
          <div class="form-group"><label>Telegram</label><input type="text" name="telegram" class="form-control" value="<?= e($user['telegram'] ?? '') ?>" placeholder="@username"></div>
        </div>
        <div class="form-group">
          <label>Telegram Chat ID <small style="color:var(--text-muted)">(receive instant conversion &amp; payout alerts via Telegram Bot)</small></label>
          <input type="text" name="telegram_chat_id" class="form-control mono" value="<?= e($user['telegram_chat_id'] ?? '') ?>" placeholder="e.g. 512345678">
        </div>
        <div class="form-group">
          <label>Country</label>
          <select name="country" class="form-select">
            <option value="">Select Country</option>
            <?php foreach (['US' => 'United States', 'GB' => 'United Kingdom', 'DE' => 'Germany', 'FR' => 'France', 'CA' => 'Canada', 'AU' => 'Australia', 'IN' => 'India', 'BR' => 'Brazil', 'RU' => 'Russia', 'UA' => 'Ukraine', 'PL' => 'Poland', 'TR' => 'Turkey', 'CN' => 'China', 'JP' => 'Japan', 'KR' => 'South Korea'] as $code => $name): ?>
            <option value="<?= $code ?>" <?= ($user['country'] ?? '') === $code ? 'selected' : '' ?>><?= $name ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="margin-top:8px;padding:10px 12px;background:var(--bg-secondary);border-radius:6px;font-size:12px;color:var(--text-muted)">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:-2px;margin-right:4px"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
          Payment method and withdrawal details are managed on the <a href="/affiliate/payments" style="color:var(--primary)">Payments</a> page.
        </div>
        <button type="submit" class="btn btn-primary" style="margin-top:14px">Save Profile</button>
      </form>
      <?php if (!empty($user['telegram_chat_id'])): ?>
      <form method="POST" style="margin-top:10px">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="test_telegram">
        <button type="submit" class="btn btn-secondary btn-sm">Send Test Telegram Alert</button>
      </form>
      <?php endif; ?>
    </div>
  </div>

  <div>
    <!-- API Key -->
    <div class="card" style="margin-bottom:20px">
      <div class="card-header"><span class="card-title">API Key</span></div>
      <div class="card-body">
        <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">Use this key to access the API.</p>
        <div class="copy-field">
          <input type="text" id="apiKeyInput" class="form-control" value="<?= e($user['api_key'] ?? '') ?>" readonly>
          <button class="btn btn-secondary" data-copy="apiKeyInput">Copy</button>
        </div>
      </div>
    </div>

    <!-- Change Password -->
    <div class="card">
      <div class="card-header"><span class="card-title">Change Password</span></div>
      <div class="card-body">
        <form method="POST" data-loading>
          <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
          <input type="hidden" name="action" value="password">
          <div class="form-group"><label>Current Password</label><input type="password" name="current_password" class="form-control" required></div>
          <div class="form-group"><label>New Password</label><input type="password" name="new_password" class="form-control" required minlength="8"></div>
          <button type="submit" class="btn btn-primary">Change Password</button>
        </form>
      </div>
    </div>
  </div>
</div>
