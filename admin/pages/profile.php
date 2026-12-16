<?php
$db = db();
require_once __DIR__ . '/../../core/services/AdminRbacService.php';
$rbac = new AdminRbacService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        flash('danger', 'Invalid CSRF token. Please try again.');
        redirect('/admin/profile');
    }

    $firstName = trim((string)($_POST['first_name'] ?? ''));
    $lastName  = trim((string)($_POST['last_name'] ?? ''));
    $company   = trim((string)($_POST['company'] ?? ''));
    $skype     = trim((string)($_POST['skype'] ?? ''));
    $telegram  = trim((string)($_POST['telegram'] ?? ''));
    $country   = trim((string)($_POST['country'] ?? ''));

    $db->prepare("UPDATE users SET first_name=?, last_name=?, company=?, skype=?, telegram=?, country=? WHERE id=?")
       ->execute([$firstName, $lastName, $company, $skype, $telegram, $country, $user['id']]);

    if (!empty($_POST['new_password'])) {
        $newPass = (string)$_POST['new_password'];
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (!password_verify((string)($_POST['current_password'] ?? ''), (string)$user['password'])) {
            flash('danger', 'Current password is incorrect.');
            redirect('/admin/profile');
        }
        if (strlen($newPass) < 8) {
            flash('danger', 'New password must be at least 8 characters.');
            redirect('/admin/profile');
        }
        if ($confirm !== '' && $newPass !== $confirm) {
            flash('danger', 'New password and confirmation do not match.');
            redirect('/admin/profile');
        }
        $db->prepare("UPDATE users SET password=? WHERE id=?")
           ->execute([password_hash($newPass, PASSWORD_BCRYPT), $user['id']]);
        if (function_exists('managerAuditLog')) {
            managerAuditLog($user, 'admin.password_change', 'user', (int)$user['id'], null, null, 'Admin updated account password');
        }
    }

    flash('success', 'Admin profile updated.');
    redirect('/admin/profile');
}

$s = $db->prepare("SELECT * FROM users WHERE id=?");
$s->execute([$user['id']]);
$user = $s->fetch() ?: $user;

$roleLabel = 'Super Admin (Full Access)';
if (!empty($user['admin_role_id'])) {
    try {
        $rs = $db->prepare("SELECT name FROM admin_staff_roles WHERE id=? LIMIT 1");
        $rs->execute([(int)$user['admin_role_id']]);
        $rn = $rs->fetchColumn();
        if ($rn) $roleLabel = (string)$rn;
    } catch (Throwable $e) {}
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Admin Profile</h1>
    <p>Manage your administrator account details, contact handles, and password.</p>
  </div>
  <div class="page-header-right">
    <a href="/admin/security" class="btn btn-secondary btn-sm">Security &amp; 2FA</a>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <span class="card-title">Account Settings</span>
    <span class="badge badge-info"><?= e($roleLabel) ?></span>
  </div>
  <div class="card-body">
    <form method="POST" data-loading>
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <div class="form-row">
        <div class="form-group">
          <label>Username</label>
          <input type="text" class="form-control" value="<?= e($user['username'] ?? '') ?>" disabled>
        </div>
        <div class="form-group">
          <label>Email</label>
          <input type="text" class="form-control" value="<?= e($user['email'] ?? '') ?>" disabled>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>First Name</label>
          <input type="text" name="first_name" class="form-control" value="<?= e($user['first_name'] ?? '') ?>">
        </div>
        <div class="form-group">
          <label>Last Name</label>
          <input type="text" name="last_name" class="form-control" value="<?= e($user['last_name'] ?? '') ?>">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Company / Department</label>
          <input type="text" name="company" class="form-control" value="<?= e($user['company'] ?? '') ?>">
        </div>
        <div class="form-group">
          <label>Country</label>
          <input type="text" name="country" class="form-control" value="<?= e($user['country'] ?? '') ?>">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Telegram</label>
          <input type="text" name="telegram" class="form-control" value="<?= e($user['telegram'] ?? '') ?>" placeholder="@username">
        </div>
        <div class="form-group">
          <label>Skype / Teams</label>
          <input type="text" name="skype" class="form-control" value="<?= e($user['skype'] ?? '') ?>">
        </div>
      </div>

      <hr style="border-color:var(--border);margin:18px 0">
      <h4 style="margin:0 0 12px;font-size:14px">Change Password (Optional)</h4>
      <div class="form-row">
        <div class="form-group">
          <label>Current Password</label>
          <input type="password" name="current_password" class="form-control" autocomplete="current-password">
        </div>
        <div class="form-group">
          <label>New Password (min 8 chars)</label>
          <input type="password" name="new_password" class="form-control" minlength="8" autocomplete="new-password">
        </div>
        <div class="form-group">
          <label>Confirm New Password</label>
          <input type="password" name="confirm_password" class="form-control" minlength="8" autocomplete="new-password">
        </div>
      </div>
      <button type="submit" class="btn btn-primary">Save Changes</button>
    </form>
  </div>
</div>
