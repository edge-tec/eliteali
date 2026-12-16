<?php
$db = db();

// Lazy-create email_change_requests table if missing (older installs)
try { $db->query("SELECT 1 FROM email_change_requests LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `email_change_requests` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `user_id` INT NOT NULL,
          `old_email` VARCHAR(191) NOT NULL,
          `new_email` VARCHAR(191) NOT NULL,
          `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
          `reviewed_by` INT DEFAULT NULL,
          `reviewed_at` DATETIME DEFAULT NULL,
          `notes` TEXT DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/email-changes'); }
    $action = $_POST['action'] ?? '';
    $reqId  = (int)($_POST['id'] ?? 0);

    if ($action === 'approve' && $reqId) {
        $s = $db->prepare("SELECT * FROM email_change_requests WHERE id=? AND status='pending'"); $s->execute([$reqId]); $req = $s->fetch();
        if ($req) {
            $db->prepare("UPDATE users SET email=? WHERE id=?")->execute([$req['new_email'], $req['user_id']]);
            $db->prepare("UPDATE email_change_requests SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE id=?")->execute([$user['id'], $reqId]);
            notify($req['user_id'], 'Email Changed', 'Your email has been updated to ' . $req['new_email'], 'success');
            flash('success', 'Email change approved.');
        }
    } elseif ($action === 'reject' && $reqId) {
        $notes = trim($_POST['notes'] ?? '');
        $db->prepare("UPDATE email_change_requests SET status='rejected', reviewed_by=?, reviewed_at=NOW(), notes=? WHERE id=?")->execute([$user['id'], $notes, $reqId]);
        $s = $db->prepare("SELECT user_id FROM email_change_requests WHERE id=?"); $s->execute([$reqId]); $req = $s->fetch();
        if ($req) notify($req['user_id'], 'Email Change Rejected', $notes ?: 'Your email change request was rejected.', 'danger');
        flash('success', 'Request rejected.');
    }
    redirect('/admin/email-changes');
}

$filter = $_GET['filter'] ?? 'pending';
$filter = in_array($filter, ['all','pending','approved','rejected']) ? $filter : 'pending';
$where  = $filter !== 'all' ? "WHERE ecr.status='$filter'" : '';

$requests = []; $pendingCount = 0;
try {
    $requests = $db->query("SELECT ecr.*, u.username, u.email as current_email, rev.username as reviewer_name
        FROM email_change_requests ecr
        LEFT JOIN users u ON u.id=ecr.user_id
        LEFT JOIN users rev ON rev.id=ecr.reviewed_by
        $where ORDER BY ecr.created_at DESC LIMIT 100")->fetchAll();
    $pendingCount = (int)$db->query("SELECT COUNT(*) FROM email_change_requests WHERE status='pending'")->fetchColumn();
} catch (PDOException $e) {
    flash('warning', 'Could not load email change requests. The database user may lack CREATE TABLE permission — please contact your server admin.');
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Email Change Requests</h1>
    <p>Review affiliate email change requests<?= $pendingCount > 0 ? ' · <strong style="color:var(--yellow)">' . $pendingCount . ' pending</strong>' : '' ?></p>
  </div>
</div>

<div class="tabs" style="margin-bottom:20px">
  <?php foreach (['pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected','all'=>'All'] as $k=>$l): ?>
  <a href="?filter=<?= $k ?>" class="tab-btn <?= $filter===$k?'active':'' ?>"><?= $l ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Affiliate</th><th>Current Email</th><th>Requested Email</th><th>Status</th><th>Reviewed By</th><th>Requested</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($requests as $req): ?>
        <tr>
          <td class="text-muted mono">#<?= $req['id'] ?></td>
          <td class="cell-primary"><?= e($req['username'] ?? '—') ?></td>
          <td style="font-size:12px;color:var(--text-muted)"><?= e($req['current_email'] ?? $req['old_email']) ?></td>
          <td style="font-size:13px;color:var(--cyan)"><?= e($req['new_email']) ?></td>
          <td><span class="badge badge-<?= $req['status']==='approved'?'active':($req['status']==='pending'?'pending':'rejected') ?>"><?= e($req['status']) ?></span></td>
          <td class="text-muted"><?= e($req['reviewer_name'] ?? '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($req['created_at'])) ?></td>
          <td>
            <?php if ($req['status'] === 'pending'): ?>
            <div style="display:flex;gap:4px">
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $req['id'] ?>"><button class="btn btn-success btn-xs" data-confirm="Approve email change to <?= e($req['new_email']) ?>?">Approve</button></form>
              <button class="btn btn-danger btn-xs" data-modal="rejectModal<?= $req['id'] ?>">Reject</button>
            </div>
            <div class="modal-overlay" id="rejectModal<?= $req['id'] ?>">
              <div class="modal"><div class="modal-header"><h3 class="modal-title">Reject Email Change</h3><button class="modal-close">&times;</button></div>
              <div class="modal-body">
                <form method="POST" data-loading>
                  <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= $req['id'] ?>">
                  <div class="form-group"><label>Reason (shown to affiliate)</label><textarea name="notes" class="form-control" rows="3" required></textarea></div>
                  <div class="modal-footer" style="padding:0;border:none;margin-top:12px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
                </form>
              </div></div>
            </div>
            <?php else: ?>
            <span class="text-muted">—</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($requests)): ?><tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No requests found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
