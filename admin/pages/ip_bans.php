<?php
$db = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'ban') {
        $ip = trim($_POST['ip'] ?? '');
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            FraudDetector::banIP($ip, $_POST['reason'] ?? 'Manual ban', $user['id'], $_POST['expires'] ?: null);
            flash('success', "IP $ip has been banned.");
        } else { flash('danger', 'Invalid IP address.'); }
    } elseif ($action === 'unban') {
        $db->prepare("DELETE FROM ip_bans WHERE id=?")->execute([(int)$_POST['id']]);
        flash('success', 'IP unbanned.');
    }
    redirect('/admin/ip-bans');
}

$bans = $db->query("SELECT ib.*, u.username as banned_by_name FROM ip_bans ib LEFT JOIN users u ON ib.banned_by=u.id ORDER BY ib.created_at DESC")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left"><h1>IP Ban List</h1><p>Block malicious IP addresses from accessing the platform.</p></div>
  <button class="btn btn-danger" data-modal="banModal">+ Ban IP</button>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>IP Address</th><th>Reason</th><th>Banned By</th><th>Expires</th><th>Banned At</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($bans as $ban): ?>
        <tr>
          <td class="mono cell-primary"><?= e($ban['ip']) ?></td>
          <td><?= e($ban['reason'] ?: '—') ?></td>
          <td><?= e($ban['banned_by_name'] ?? 'System') ?></td>
          <td class="text-muted"><?= $ban['expires_at'] ? date('M j, Y H:i', strtotime($ban['expires_at'])) : '<span class="badge badge-rejected">Permanent</span>' ?></td>
          <td class="text-muted" style="font-size:12px"><?= timeAgo($ban['created_at']) ?></td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="unban">
              <input type="hidden" name="id" value="<?= $ban['id'] ?>">
              <button class="btn btn-success btn-xs" data-confirm="Unban IP <?= e($ban['ip']) ?>?">Unban</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($bans)): ?><tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No IPs banned yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal-overlay" id="banModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Ban IP Address</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="ban">
        <div class="form-group"><label>IP Address *</label><input type="text" name="ip" class="form-control" placeholder="1.2.3.4" required></div>
        <div class="form-group"><label>Reason</label><input type="text" name="reason" class="form-control" value="Manual ban"></div>
        <div class="form-group"><label>Expires At (blank = permanent)</label><input type="datetime-local" name="expires" class="form-control"></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-danger">Ban IP</button>
        </div>
      </form>
    </div>
  </div>
</div>
