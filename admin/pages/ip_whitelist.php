<?php
$db = db();

// Lazy-create the table for installs that haven't run the v20260429_01 migration.
try { $db->exec("CREATE TABLE IF NOT EXISTS ip_whitelist (
    id INT NOT NULL AUTO_INCREMENT,
    ip VARCHAR(45) NOT NULL,
    label VARCHAR(255) DEFAULT NULL,
    note VARCHAR(512) DEFAULT NULL,
    status ENUM('active','disabled') NOT NULL DEFAULT 'active',
    created_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id), UNIQUE KEY ip (ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $ip = trim($_POST['ip'] ?? '');
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            try {
                $db->prepare("INSERT INTO ip_whitelist (ip, label, note, created_by) VALUES (?,?,?,?)
                              ON DUPLICATE KEY UPDATE label=VALUES(label), note=VALUES(note), status='active'")
                   ->execute([$ip, trim($_POST['label'] ?? ''), trim($_POST['note'] ?? ''), $user['id']]);
                flash('success', "IP {$ip} whitelisted.");
            } catch (Exception $e) { flash('danger', 'Failed: ' . $e->getMessage()); }
        } else {
            flash('danger', 'Invalid IP address.');
        }
    } elseif ($action === 'toggle') {
        $db->prepare("UPDATE ip_whitelist SET status=CASE WHEN status='active' THEN 'disabled' ELSE 'active' END WHERE id=?")
           ->execute([(int)$_POST['id']]);
    } elseif ($action === 'delete') {
        $db->prepare("DELETE FROM ip_whitelist WHERE id=?")->execute([(int)$_POST['id']]);
        flash('success', 'Whitelist entry removed.');
    }
    redirect('/admin/ip-whitelist');
}

$rows = $db->query("SELECT w.*, u.username FROM ip_whitelist w LEFT JOIN users u ON w.created_by=u.id ORDER BY w.created_at DESC LIMIT 500")->fetchAll();
$enabled = setting('ip_whitelist_enabled', '0') === '1';
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>IP Whitelist</h1>
    <p>Trusted IPs that bypass all fraud-detection checks (your office, QA, partner integrations).</p>
  </div>
  <button class="btn btn-primary" data-modal="addWhiteModal">+ Add IP</button>
</div>

<div class="card" style="margin-bottom:16px;border-left:4px solid <?= $enabled ? 'var(--green)' : 'var(--orange)' ?>">
  <div class="card-body" style="display:flex;align-items:center;gap:14px;padding:14px 18px">
    <div style="font-size:22px"><?= $enabled ? '🟢' : '🟡' ?></div>
    <div style="flex:1">
      <strong>Whitelist is <?= $enabled ? 'ENABLED' : 'DISABLED' ?></strong>
      <div style="font-size:12.5px;color:var(--text-muted);margin-top:2px">
        <?= $enabled
            ? 'Active entries below currently bypass fraud detection.'
            : 'Entries here are stored but ignored. Toggle on in <a href="/admin/settings#tab-fraud" style="color:var(--purple-light)">Fraud Settings</a>.' ?>
      </div>
    </div>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>IP</th><th>Label</th><th>Note</th><th>Status</th><th>Added by</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td class="mono cell-primary"><?= e($r['ip']) ?></td>
          <td><?= e($r['label'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px;max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($r['note'] ?: '—') ?></td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= $r['id'] ?>">
              <button class="badge badge-<?= $r['status'] === 'active' ? 'approved' : 'pending' ?>" style="cursor:pointer;border:none"><?= e($r['status']) ?></button>
            </form>
          </td>
          <td class="text-muted"><?= e($r['username'] ?? '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= timeAgo($r['created_at']) ?></td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $r['id'] ?>">
              <button class="btn btn-danger btn-xs" data-confirm="Remove <?= e($r['ip']) ?> from whitelist?">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
        <tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No whitelisted IPs yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal-overlay" id="addWhiteModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Whitelist IP</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="add">
        <div class="form-group"><label>IP Address *</label><input type="text" name="ip" class="form-control" placeholder="203.0.113.5" required></div>
        <div class="form-group"><label>Label</label><input type="text" name="label" class="form-control" placeholder="Office VPN"></div>
        <div class="form-group"><label>Note</label><input type="text" name="note" class="form-control" placeholder="Trusted internal traffic"></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Add to Whitelist</button>
        </div>
      </form>
    </div>
  </div>
</div>
