<?php
$db = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/notifications'); }

    $title   = trim($_POST['title'] ?? '');
    $message = trim($_POST['message'] ?? '');
    $type    = in_array($_POST['type'] ?? '', ['info','success','warning','danger']) ? $_POST['type'] : 'info';
    $target  = $_POST['target'] ?? 'all';
    $link    = trim($_POST['link'] ?? '');

    if (!$title || !$message) { flash('danger', 'Title and message required.'); redirect('/admin/notifications'); }

    if ($target === 'all') {
        $recipients = $db->query("SELECT id FROM users WHERE status='active' AND role != 'admin'")->fetchAll(PDO::FETCH_COLUMN);
    } elseif (in_array($target, ['affiliate','advertiser','manager'])) {
        $s = $db->prepare("SELECT id FROM users WHERE role=? AND status='active'"); $s->execute([$target]);
        $recipients = $s->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $recipients = [(int)$target];
    }

    $sent = 0;
    foreach ($recipients as $uid) { notify((int)$uid, $title, $message, $type, $link); $sent++; }
    flash('success', "Notification sent to {$sent} user(s)."); redirect('/admin/notifications');
}

// Own admin notifications
$db->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$user['id']]);
$myNotifs = $db->prepare("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 50"); $myNotifs->execute([$user['id']]); $myNotifs = $myNotifs->fetchAll();

// All users for targeting
$allUsers = $db->query("SELECT id, username, role FROM users WHERE status='active' AND role != 'admin' ORDER BY username")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Send Notification</h1>
    <p>Send custom notifications to users, or view your own.</p>
  </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px">
  <div class="card">
    <div class="card-header"><span class="card-title">Compose Notification</span></div>
    <div class="card-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <div class="form-group">
          <label>Send To</label>
          <select name="target" class="form-select">
            <option value="all">All Users</option>
            <option value="affiliate">All Affiliates</option>
            <option value="advertiser">All Advertisers</option>
            <option value="manager">All Managers</option>
            <optgroup label="Specific User">
              <?php foreach ($allUsers as $u2): ?>
              <option value="<?= $u2['id'] ?>"><?= e($u2['username']) ?> (<?= e($u2['role']) ?>)</option>
              <?php endforeach; ?>
            </optgroup>
          </select>
        </div>
        <div class="form-group">
          <label>Type</label>
          <select name="type" class="form-select">
            <option value="info">Info</option>
            <option value="success">Success</option>
            <option value="warning">Warning</option>
            <option value="danger">Alert</option>
          </select>
        </div>
        <div class="form-group"><label>Title *</label><input type="text" name="title" class="form-control" required></div>
        <div class="form-group"><label>Message *</label><textarea name="message" class="form-control" rows="4" required></textarea></div>
        <div class="form-group"><label>Link (optional)</label><input type="text" name="link" class="form-control" placeholder="/affiliate/offers"></div>
        <button type="submit" class="btn btn-primary btn-block">Send Notification</button>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><span class="card-title">My Notifications</span></div>
    <div style="max-height:500px;overflow-y:auto">
      <?php foreach ($myNotifs as $n): ?>
      <div style="padding:14px 20px;border-bottom:1px solid var(--border);display:flex;gap:12px;align-items:flex-start">
        <div class="notif-dot <?= e($n['type']) ?>" style="width:10px;height:10px;border-radius:50%;flex-shrink:0;margin-top:4px"></div>
        <div style="flex:1">
          <div style="font-size:13px;font-weight:600"><?= e($n['title']) ?></div>
          <div style="font-size:12px;color:var(--text-secondary);margin-top:2px"><?= e($n['message']) ?></div>
          <div style="font-size:11px;color:var(--text-muted);margin-top:4px"><?= timeAgo($n['created_at']) ?></div>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (empty($myNotifs)): ?><div class="empty-state" style="padding:32px"><p>No notifications.</p></div><?php endif; ?>
    </div>
  </div>
</div>
