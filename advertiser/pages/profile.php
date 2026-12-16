<?php
$db = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        flash('danger', 'Invalid CSRF token. Please try again.');
        redirect('/advertiser/profile');
    }
    $db->prepare("UPDATE users SET first_name=?, last_name=?, company=?, skype=?, telegram=?, country=? WHERE id=?")->execute([
        trim((string)($_POST['first_name'] ?? '')), trim((string)($_POST['last_name'] ?? '')), trim((string)($_POST['company'] ?? '')),
        trim((string)($_POST['skype'] ?? '')), trim((string)($_POST['telegram'] ?? '')), trim((string)($_POST['country'] ?? '')),
        $user['id']
    ]);
    if (!empty($_POST['new_password'])) {
        if (strlen((string)$_POST['new_password']) < 8) {
            flash('danger', 'New password must be at least 8 characters.');
            redirect('/advertiser/profile');
        }
        if (password_verify((string)($_POST['current_password'] ?? ''), (string)$user['password'])) {
            $db->prepare("UPDATE users SET password=? WHERE id=?")->execute([password_hash((string)$_POST['new_password'], PASSWORD_BCRYPT), $user['id']]);
        } else {
            flash('danger', 'Current password is incorrect.');
            redirect('/advertiser/profile');
        }
    }
    flash('success', 'Profile updated.');
    redirect('/advertiser/profile');
}
$s = $db->prepare("SELECT * FROM users WHERE id=?"); $s->execute([$user['id']]); $user = $s->fetch();
?>

<div class="page-header"><div class="page-header-left"><h1>My Profile</h1></div></div>

<div class="card">
  <div class="card-header"><span class="card-title">Account Settings</span></div>
  <div class="card-body">
    <form method="POST" data-loading>
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <div class="form-row">
        <div class="form-group"><label>First Name</label><input type="text" name="first_name" class="form-control" value="<?= e($user['first_name'] ?? '') ?>"></div>
        <div class="form-group"><label>Last Name</label><input type="text" name="last_name" class="form-control" value="<?= e($user['last_name'] ?? '') ?>"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Email</label><input type="text" class="form-control" value="<?= e($user['email']) ?>" disabled></div>
        <div class="form-group"><label>Company</label><input type="text" name="company" class="form-control" value="<?= e($user['company'] ?? '') ?>"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Skype</label><input type="text" name="skype" class="form-control" value="<?= e($user['skype'] ?? '') ?>"></div>
        <div class="form-group"><label>Telegram</label><input type="text" name="telegram" class="form-control" value="<?= e($user['telegram'] ?? '') ?>"></div>
      </div>
      <hr style="border-color:var(--border);margin:16px 0">
      <div class="form-row">
        <div class="form-group"><label>Current Password</label><input type="password" name="current_password" class="form-control"></div>
        <div class="form-group"><label>New Password</label><input type="password" name="new_password" class="form-control"></div>
      </div>
      <button type="submit" class="btn btn-primary">Save Changes</button>
    </form>
  </div>
</div>
