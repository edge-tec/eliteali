<?php
$db = db();
$mgId = $user['id'];

// Check manager has permission
$canApprove = managerHasPerm($user, 'approve_email');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canApprove) {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/manager/email-changes'); }
    $action = $_POST['action'] ?? '';
    $reqId  = (int)($_POST['id'] ?? 0);

    if ($action === 'approve' && $reqId) {
        $s = $db->prepare("SELECT ecr.* FROM email_change_requests ecr JOIN users u ON u.id=ecr.user_id WHERE ecr.id=? AND u.manager_id=? AND ecr.status='pending'");
        $s->execute([$reqId, $mgId]); $req = $s->fetch();
        if ($req) {
            $dup = $db->prepare("SELECT id FROM users WHERE email=? AND id!=? LIMIT 1");
            $dup->execute([$req['new_email'], $req['user_id']]);
            if ($dup->fetch()) {
                flash('danger', 'Cannot approve: email "' . $req['new_email'] . '" is already registered to another account.');
            } else {
                try {
                    $db->prepare("UPDATE users SET email=? WHERE id=?")->execute([$req['new_email'], $req['user_id']]);
                    $db->prepare("UPDATE email_change_requests SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE id=?")->execute([$mgId, $reqId]);
                    managerAuditLog($user, 'email_change.approve', 'email_change_request', $reqId, ['status' => 'pending'], ['status' => 'approved', 'new_email' => $req['new_email']], 'Approved affiliate email change');
                    notify($req['user_id'], 'Email Changed', 'Your email has been updated to ' . $req['new_email'], 'success');
                    flash('success', 'Email change approved.');
                } catch (Exception $e) {
                    flash('danger', 'Failed to update email: ' . $e->getMessage());
                }
            }
        }
    } elseif ($action === 'reject' && $reqId) {
        $s = $db->prepare("SELECT ecr.* FROM email_change_requests ecr JOIN users u ON u.id=ecr.user_id WHERE ecr.id=? AND u.manager_id=? AND ecr.status='pending'");
        $s->execute([$reqId, $mgId]); $req = $s->fetch();
        if ($req) {
            $db->prepare("UPDATE email_change_requests SET status='rejected', reviewed_by=?, reviewed_at=NOW(), notes=? WHERE id=?")->execute([$mgId, trim($_POST['notes']??''), $reqId]);
            managerAuditLog($user, 'email_change.reject', 'email_change_request', $reqId, ['status' => 'pending'], ['status' => 'rejected'], trim($_POST['notes'] ?? 'Rejected by manager'));
            notify($req['user_id'], 'Email Change Rejected', trim($_POST['notes']??'Your request was rejected.'), 'danger');
            flash('success', 'Request rejected.');
        }
    }
    redirect('/manager/email-changes');
}

$s = $db->prepare("SELECT ecr.*, u.username, u.email as current_email
    FROM email_change_requests ecr
    JOIN users u ON u.id=ecr.user_id
    WHERE u.manager_id=?
    ORDER BY ecr.created_at DESC LIMIT 50");
$s->execute([$mgId]);
$requests = $s->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left"><h1>Email Change Requests</h1><p>Review email change requests from your affiliates.</p></div>
</div>

<?php if (!$canApprove): ?>
<div class="alert alert-warning">You do not have permission to approve/reject email changes. Contact your admin.</div>
<?php endif; ?>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Affiliate</th><th>Current Email</th><th>Requested Email</th><th>Status</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($requests as $req): ?>
        <tr>
          <td class="cell-primary"><?= e($req['username']) ?></td>
          <td style="font-size:12px;color:var(--text-muted)"><?= e($req['current_email']) ?></td>
          <td style="color:var(--cyan)"><?= e($req['new_email']) ?></td>
          <td><span class="badge badge-<?= $req['status']==='approved'?'active':($req['status']==='pending'?'pending':'rejected') ?>"><?= e($req['status']) ?></span></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($req['created_at'])) ?></td>
          <td>
            <?php if ($req['status'] === 'pending' && $canApprove): ?>
            <div style="display:flex;gap:4px">
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $req['id'] ?>"><button class="btn btn-success btn-xs" data-confirm="Approve change to <?= e($req['new_email']) ?>?">Approve</button></form>
              <button class="btn btn-danger btn-xs" data-modal="rej<?= $req['id'] ?>">Reject</button>
            </div>
            <div class="modal-overlay" id="rej<?= $req['id'] ?>">
              <div class="modal"><div class="modal-header"><h3 class="modal-title">Reject Request</h3><button class="modal-close">&times;</button></div>
              <div class="modal-body">
                <form method="POST" data-loading>
                  <input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= $req['id'] ?>">
                  <div class="form-group"><label>Reason</label><textarea name="notes" class="form-control" rows="2" required></textarea></div>
                  <div class="modal-footer" style="padding:0;border:none;margin-top:12px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
                </form>
              </div></div>
            </div>
            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($requests)): ?><tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No email change requests from your affiliates.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
