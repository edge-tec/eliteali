<?php
$db = db();

// Lazy-add manager-related columns on users that may be missing on older installs
$managerColumnDefs = [
    'manager_id'               => "INT(11) DEFAULT NULL",
    'manager_commission_rate'  => "DECIMAL(5,2) NOT NULL DEFAULT 10.00",
    'referral_commission_rate' => "DECIMAL(5,2) NOT NULL DEFAULT 5.00",
    'manager_balance'          => "DECIMAL(15,4) NOT NULL DEFAULT 0.0000",
    'manager_permissions'      => "TEXT DEFAULT NULL",
    'monthly_revenue_target'   => "DECIMAL(15,2) NOT NULL DEFAULT 0.00",
    'monthly_conv_target'      => "INT(11) NOT NULL DEFAULT 0",
];
foreach ($managerColumnDefs as $col => $def) {
    try { $db->query("SELECT `$col` FROM users LIMIT 0"); }
    catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
}

// Widen the users.role ENUM to include 'manager' if it's missing (older installs).
// Checked via INFORMATION_SCHEMA so we only ALTER when needed (avoids table rebuild on every page load).
try {
    $colType = $db->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                           WHERE TABLE_SCHEMA = DATABASE()
                             AND TABLE_NAME   = 'users'
                             AND COLUMN_NAME  = 'role'")->fetchColumn();
    if ($colType && stripos($colType, "'manager'") === false) {
        $db->exec("ALTER TABLE users MODIFY COLUMN role ENUM('admin','affiliate','advertiser','manager') NOT NULL DEFAULT 'affiliate'");
    }
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/managers'); }
    $action = $_POST['action'] ?? '';
    $mId = (int)($_POST['id'] ?? 0);

    if ($action === 'create') {
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $commRate = max(0, min(100, (float)($_POST['manager_commission_rate'] ?? 10)));
        $refRate  = max(0, min(100, (float)($_POST['referral_commission_rate'] ?? 5)));
        $perms    = json_encode(array_keys(array_filter($_POST['permissions'] ?? [])));

        $telegram = trim($_POST['telegram'] ?? '');
        $skype    = trim($_POST['skype'] ?? '');
        $phone    = trim($_POST['phone'] ?? '');
        $revTarget  = max(0, round((float)($_POST['monthly_revenue_target'] ?? 0), 2));
        $convTarget = max(0, (int)($_POST['monthly_conv_target'] ?? 0));

        if (strlen($username) < 3 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            flash('danger', 'Invalid data. Username min 3, valid email, password min 8.');
            redirect('/admin/managers');
        }
        try {
            $refCode = strtoupper(substr(md5($username . time()), 0, 8));
            $db->prepare("INSERT INTO users (username, email, password, role, status, api_key, referral_code, manager_commission_rate, referral_commission_rate, manager_permissions, telegram, skype, phone, monthly_revenue_target, monthly_conv_target) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
               ->execute([$username, $email, password_hash($password, PASSWORD_BCRYPT), 'manager', 'active', generateApiKey(), $refCode, $commRate, $refRate, $perms, $telegram, $skype, $phone, $revTarget, $convTarget]);
            flash('success', 'Manager account created.');
        } catch (PDOException $e) {
            // SQLSTATE 23000 = integrity constraint violation (duplicate key)
            if ($e->getCode() === '23000') {
                flash('danger', 'Username or email already exists.');
            } else {
                flash('danger', 'Could not create manager: ' . $e->getMessage());
            }
        }
    } elseif ($action === 'edit' && $mId) {
        $commRate = max(0, min(100, (float)($_POST['manager_commission_rate'] ?? 10)));
        $refRate  = max(0, min(100, (float)($_POST['referral_commission_rate'] ?? 5)));
        $status   = in_array($_POST['status'] ?? '', ['active','suspended','banned']) ? $_POST['status'] : 'active';
        $perms    = json_encode(array_keys(array_filter($_POST['permissions'] ?? [])));
        $telegram = trim($_POST['telegram'] ?? '');
        $skype    = trim($_POST['skype'] ?? '');
        $phone    = trim($_POST['phone'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $revTarget  = max(0, round((float)($_POST['monthly_revenue_target'] ?? 0), 2));
        $convTarget = max(0, (int)($_POST['monthly_conv_target'] ?? 0));

        $db->prepare("UPDATE users SET manager_commission_rate=?, referral_commission_rate=?, status=?, manager_permissions=?, telegram=?, skype=?, phone=?, email=?, monthly_revenue_target=?, monthly_conv_target=? WHERE id=? AND role='manager'")
           ->execute([$commRate, $refRate, $status, $perms, $telegram, $skype, $phone, $email, $revTarget, $convTarget, $mId]);
        if (!empty($_POST['new_password']) && strlen($_POST['new_password']) >= 8) {
            $db->prepare("UPDATE users SET password=? WHERE id=?")->execute([password_hash($_POST['new_password'], PASSWORD_BCRYPT), $mId]);
        }
        flash('success', 'Manager updated.');
    } elseif ($action === 'reset_2fa' && $mId) {
        require_once __DIR__ . '/../../core/services/TwoFactorService.php';
        $res = (new TwoFactorService($db))->disableForUser($mId, 'manager', '', true);
        flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? '2FA reset for manager #' . $mId . '.' : ($res['error'] ?? 'Could not reset 2FA.'));
    } elseif ($action === 'set_default_manager') {
        $defMgrId = (int)($_POST['default_manager_id'] ?? 0);
        if ($defMgrId > 0) {
            $chk = $db->prepare("SELECT id, username FROM users WHERE id=? AND role='manager' AND status='active'");
            $chk->execute([$defMgrId]);
            $dm = $chk->fetch();
            if (!$dm) {
                flash('danger', 'Selected default manager is not an active manager.');
                redirect('/admin/managers');
            }
            $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('default_manager_id', ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")
               ->execute([(string)$defMgrId]);
            $alsoAssign = !empty($_POST['apply_to_unassigned']);
            $assignedCount = 0;
            if ($alsoAssign) {
                $upd = $db->prepare("UPDATE users SET manager_id=? WHERE role='affiliate' AND (manager_id IS NULL OR manager_id=0)");
                $upd->execute([$defMgrId]);
                $assignedCount = $upd->rowCount();
            }
            managerAuditLog($user, 'manager.set_default', 'setting', 'default_manager_id', null, ['default_manager_id' => $defMgrId, 'applied_unassigned' => $assignedCount], 'Set default account manager');
            flash('success', 'Default account manager set to ' . $dm['username'] . ($alsoAssign ? " (also assigned to {$assignedCount} unassigned affiliate(s))." : '.'));
        } else {
            $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('default_manager_id', '') ON DUPLICATE KEY UPDATE setting_value=''")
               ->execute();
            managerAuditLog($user, 'manager.set_default', 'setting', 'default_manager_id', null, ['default_manager_id' => null], 'Cleared default account manager');
            flash('success', 'Default account manager cleared.');
        }
    } elseif ($action === 'reassign_affiliates' && $mId) {
        $targetMgrId = (int)($_POST['target_manager_id'] ?? 0);
        if ($targetMgrId === $mId) {
            flash('warning', 'Source and destination manager cannot be the same.');
            redirect('/admin/managers');
        }
        if ($targetMgrId > 0) {
            $chk = $db->prepare("SELECT id, username FROM users WHERE id=? AND role='manager'");
            $chk->execute([$targetMgrId]);
            $destMgr = $chk->fetch();
            if (!$destMgr) {
                flash('danger', 'Destination manager not found.');
                redirect('/admin/managers');
            }
            $upd = $db->prepare("UPDATE users SET manager_id=? WHERE manager_id=? AND role='affiliate'");
            $upd->execute([$targetMgrId, $mId]);
            $moved = $upd->rowCount();
            managerAuditLog($user, 'manager.reassign_affiliates', 'manager', $mId, ['manager_id' => $mId], ['manager_id' => $targetMgrId, 'moved_count' => $moved], "Bulk transferred {$moved} affiliate(s) to manager #{$targetMgrId}");
            flash('success', "Transferred {$moved} affiliate(s) to " . $destMgr['username'] . '.');
        } else {
            $upd = $db->prepare("UPDATE users SET manager_id=NULL WHERE manager_id=? AND role='affiliate'");
            $upd->execute([$mId]);
            $moved = $upd->rowCount();
            managerAuditLog($user, 'manager.unassign_affiliates', 'manager', $mId, ['manager_id' => $mId], ['manager_id' => null, 'moved_count' => $moved], "Unassigned {$moved} affiliate(s) from manager #{$mId}");
            flash('success', "Unassigned {$moved} affiliate(s) from manager #{$mId}.");
        }
    } elseif ($action === 'delete' && $mId) {
        $db->prepare("UPDATE users SET manager_id=NULL WHERE manager_id=?")->execute([$mId]);
        $db->prepare("DELETE FROM users WHERE id=? AND role='manager'")->execute([$mId]);
        flash('success', 'Manager deleted.');
    }
    redirect('/admin/managers');
}

try {
    $managers = $db->query("SELECT u.*,
        (SELECT COUNT(*) FROM users WHERE manager_id=u.id) as affiliate_count,
        (SELECT COALESCE(SUM(commission_amount),0) FROM manager_commissions WHERE manager_id=u.id) as total_commission,
        (SELECT COALESCE(SUM(commission_amount),0) FROM manager_commissions WHERE manager_id=u.id AND status='pending') as pending_commission
        FROM users u WHERE u.role='manager' ORDER BY u.created_at DESC")->fetchAll();
} catch (PDOException $e) {
    $managers = $db->query("SELECT u.*, 0 as affiliate_count, 0 as total_commission, 0 as pending_commission FROM users u WHERE u.role='manager' ORDER BY u.created_at DESC")->fetchAll();
}

$defaultManagerId = (int)setting('default_manager_id', '0');
$unassignedAffCount = 0;
try {
    $unassignedAffCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='affiliate' AND (manager_id IS NULL OR manager_id=0)")->fetchColumn();
} catch (Exception $e) {}

$availablePerms = [
    'view_affiliates'        => 'View assigned affiliates',
    'edit_affiliates'        => 'Edit affiliate details & status',
    'approve_email'          => 'Approve email change requests',
    'view_conversions'       => 'View affiliate conversions & fraud',
    'send_notifications'     => 'Send notifications to affiliates',
    'view_payments'          => 'View affiliate payment requests',
    'manage_campaigns'       => 'Approve, reject, pause & resume campaigns',
    'set_custom_payout'      => 'Set custom affiliate payout bumps',
    'manage_fraud'           => 'Blacklist SubIDs, warn affiliates & escalate fraud',
    'impersonate_affiliates' => 'Login As assigned affiliates (troubleshooting)',
];
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Affiliate Managers</h1>
    <p>Create and manage account manager roles with configurable permissions.</p>
  </div>
  <button class="btn btn-primary" data-modal="createModal">+ New Manager</button>
</div>

<!-- Default Account Manager Card -->
<div class="card" style="margin-bottom:18px;border-left:3px solid var(--purple)">
  <div class="card-body" style="padding:14px 18px">
    <form method="POST" class="filter-bar" style="margin:0;padding:0;align-items:center;gap:12px" data-loading>
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="set_default_manager">
      <div style="flex:1;min-width:220px">
        <div style="font-size:13px;font-weight:700;margin-bottom:2px">Default Account Manager</div>
        <div style="font-size:12px;color:var(--text-muted)">Automatically assigned to every new affiliate who signs up without a manager recruit link.</div>
      </div>
      <select name="default_manager_id" class="form-select" style="width:220px">
        <option value="0">— None (Leave Unassigned) —</option>
        <?php foreach ($managers as $mOpt): if (($mOpt['status'] ?? '') !== 'active') continue; ?>
        <option value="<?= (int)$mOpt['id'] ?>" <?= $defaultManagerId === (int)$mOpt['id'] ? 'selected' : '' ?>><?= e($mOpt['username']) ?> (<?= e($mOpt['email']) ?>)</option>
        <?php endforeach; ?>
      </select>
      <?php if ($unassignedAffCount > 0): ?>
      <label class="form-check" style="margin:0;white-space:nowrap">
        <input type="checkbox" name="apply_to_unassigned" value="1">
        <div class="form-check-indicator"></div>
        <span class="form-check-label" style="font-size:12px">Also assign <?= number_format($unassignedAffCount) ?> unassigned affiliate(s)</span>
      </label>
      <?php endif; ?>
      <button type="submit" class="btn btn-primary btn-sm">Save Default</button>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Manager</th><th>Affiliates</th><th>Comm Rate</th><th>Total Commission</th><th>Pending</th><th>Balance</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($managers as $m): ?>
        <tr>
          <td class="text-muted mono">#<?= $m['id'] ?></td>
          <td>
            <div class="cell-primary">
              <?= e($m['username']) ?>
              <?php if ($defaultManagerId === (int)$m['id']): ?>
              <span class="badge badge-purple" style="font-size:10px;margin-left:6px">Default</span>
              <?php endif; ?>
            </div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($m['email']) ?></div>
          </td>
          <td><?= number_format($m['affiliate_count']) ?></td>
          <td><span class="badge badge-info"><?= $m['manager_commission_rate'] ?>%</span></td>
          <td class="text-success"><?= formatMoney((float)$m['total_commission']) ?></td>
          <td class="text-warning"><?= formatMoney((float)$m['pending_commission']) ?></td>
          <td class="text-success fw-600"><?= formatMoney((float)($m['manager_balance'] ?? 0)) ?></td>
          <td><span class="badge badge-<?= e($m['status']) ?>"><?= e($m['status']) ?></span></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <button class="btn btn-secondary btn-xs" onclick='editManager(<?= json_encode($m) ?>)'>Edit</button>
              <?php if ((int)$m['affiliate_count'] > 0): ?>
              <button class="btn btn-info btn-xs" onclick="openReassignModal(<?= (int)$m['id'] ?>, '<?= e(addslashes($m['username'])) ?>', <?= (int)$m['affiliate_count'] ?>)" title="Bulk transfer affiliates to another manager">Reassign</button>
              <?php endif; ?>
              <a href="/admin/impersonate?id=<?= $m['id'] ?>" class="btn btn-warning btn-xs">Login As</a>
              <?php if (!empty($m['two_fa_enabled'])): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reset_2fa"><input type="hidden" name="id" value="<?= $m['id'] ?>"><button class="btn btn-secondary btn-xs" data-confirm="Force-reset 2FA for <?= e($m['username']) ?>?">Reset 2FA</button></form>
              <?php endif; ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $m['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Delete this manager?">Del</button></form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($managers)): ?><tr><td colspan="9"><div class="empty-state" style="padding:32px"><p>No managers yet. Create one to get started.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Create Modal -->
<div class="modal-overlay" id="createModal">
  <div class="modal modal-lg">
    <div class="modal-header"><h3 class="modal-title">Create Manager Account</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="create">
        <div class="form-row">
          <div class="form-group"><label>Username *</label><input type="text" name="username" class="form-control" required></div>
          <div class="form-group"><label>Email *</label><input type="email" name="email" class="form-control" required></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Telegram Username</label><input type="text" name="telegram" class="form-control" placeholder="@username"></div>
          <div class="form-group"><label>Skype ID</label><input type="text" name="skype" class="form-control" placeholder="live:username"></div>
          <div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control" placeholder="+1..."></div>
        </div>
        <div class="form-group"><label>Password *</label><input type="password" name="password" class="form-control" placeholder="Min 8 characters" required></div>
        <div class="form-row">
          <div class="form-group">
            <label>Commission Rate (Net Profit %)</label>
            <input type="number" step="0.1" min="0" max="100" name="manager_commission_rate" class="form-control" value="10">
            <small style="color:var(--text-muted);font-size:11px">Manager earns this % of net profit (Advertiser Revenue − Affiliate Payout)</small>
          </div>
          <div class="form-group">
            <label>Referral Commission Rate (%)</label>
            <input type="number" step="0.1" min="0" max="100" name="referral_commission_rate" class="form-control" value="5">
            <small style="color:var(--text-muted);font-size:11px">Manager earns this % when their affiliates refer new users</small>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Monthly Revenue Target (USD)</label>
            <input type="number" step="10" min="0" name="monthly_revenue_target" class="form-control" value="0" placeholder="e.g. 5000">
          </div>
          <div class="form-group">
            <label>Monthly Conversion Target</label>
            <input type="number" step="1" min="0" name="monthly_conv_target" class="form-control" value="0" placeholder="e.g. 250">
          </div>
        </div>
        <div class="form-group">
          <label>Permissions</label>
          <div style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
            <?php foreach ($availablePerms as $pkey => $plabel): ?>
            <label class="form-check">
              <input type="checkbox" name="permissions[<?= $pkey ?>]" value="1" checked>
              <div class="form-check-indicator"></div>
              <span class="form-check-label"><?= $plabel ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Create Manager</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Edit Modal -->
<div class="modal-overlay" id="editManagerModal">
  <div class="modal modal-lg">
    <div class="modal-header"><h3 class="modal-title">Edit Manager</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="id" id="editMgrId">
        <div class="form-row">
          <div class="form-group"><label>Email *</label><input type="email" name="email" id="editMgrEmail" class="form-control" required></div>
          <div class="form-group"><label>Telegram Username</label><input type="text" name="telegram" id="editMgrTelegram" class="form-control" placeholder="@username"></div>
          <div class="form-group"><label>Skype ID</label><input type="text" name="skype" id="editMgrSkype" class="form-control" placeholder="live:username"></div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Commission Rate (Net Profit %)</label>
            <input type="number" step="0.1" min="0" max="100" name="manager_commission_rate" id="editMgrCommRate" class="form-control">
          </div>
          <div class="form-group">
            <label>Referral Commission Rate (%)</label>
            <input type="number" step="0.1" min="0" max="100" name="referral_commission_rate" id="editMgrRefRate" class="form-control">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Monthly Revenue Target (USD)</label>
            <input type="number" step="10" min="0" name="monthly_revenue_target" id="editMgrRevTarget" class="form-control" placeholder="0 = no target">
          </div>
          <div class="form-group">
            <label>Monthly Conversion Target</label>
            <input type="number" step="1" min="0" name="monthly_conv_target" id="editMgrConvTarget" class="form-control" placeholder="0 = no target">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Status</label>
            <select name="status" id="editMgrStatus" class="form-select">
              <option value="active">Active</option>
              <option value="suspended">Suspended</option>
              <option value="banned">Banned</option>
            </select>
          </div>
          <div class="form-group"><label>New Password <small style="color:var(--text-muted)">(blank = no change)</small></label><input type="password" name="new_password" class="form-control"></div>
        </div>
        <div class="form-group">
          <label>Permissions</label>
          <div style="display:flex;flex-direction:column;gap:10px;margin-top:8px" id="editMgrPerms">
            <?php foreach ($availablePerms as $pkey => $plabel): ?>
            <label class="form-check">
              <input type="checkbox" name="permissions[<?= $pkey ?>]" value="1" data-perm="<?= $pkey ?>">
              <div class="form-check-indicator"></div>
              <span class="form-check-label"><?= $plabel ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function editManager(m) {
  document.getElementById('editMgrId').value = m.id;
  if (document.getElementById('editMgrEmail')) document.getElementById('editMgrEmail').value = m.email || '';
  if (document.getElementById('editMgrTelegram')) document.getElementById('editMgrTelegram').value = m.telegram || '';
  if (document.getElementById('editMgrSkype')) document.getElementById('editMgrSkype').value = m.skype || '';
  document.getElementById('editMgrCommRate').value = m.manager_commission_rate || 10;
  document.getElementById('editMgrRefRate').value = m.referral_commission_rate || 5;
  if (document.getElementById('editMgrRevTarget')) document.getElementById('editMgrRevTarget').value = m.monthly_revenue_target || 0;
  if (document.getElementById('editMgrConvTarget')) document.getElementById('editMgrConvTarget').value = m.monthly_conv_target || 0;
  document.getElementById('editMgrStatus').value = m.status || 'active';

  const perms = m.manager_permissions ? JSON.parse(m.manager_permissions) : [];
  document.querySelectorAll('#editMgrPerms [data-perm]').forEach(cb => {
    cb.checked = perms.includes(cb.dataset.perm);
  });
  App.openModal('editManagerModal');
}

function openReassignModal(mgrId, mgrName, count) {
  document.getElementById('reassignSrcId').value = mgrId;
  document.getElementById('reassignInfo').innerHTML = 'Transfer all <strong>' + count + '</strong> affiliate(s) currently assigned to <strong>' + mgrName + '</strong> to another manager (or unassign them).';
  const sel = document.getElementById('reassignDestSel');
  Array.from(sel.options).forEach(opt => { opt.disabled = (Number(opt.value) === Number(mgrId)); });
  sel.value = '0';
  App.openModal('reassignModal');
}
</script>

<!-- Bulk Reassign Affiliates Modal -->
<div class="modal-overlay" id="reassignModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Bulk Reassign Affiliates</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <div class="alert alert-info" id="reassignInfo" style="font-size:13px;margin-bottom:14px"></div>
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="reassign_affiliates">
        <input type="hidden" name="id" id="reassignSrcId" value="">
        <div class="form-group">
          <label>Destination Manager</label>
          <select name="target_manager_id" id="reassignDestSel" class="form-select">
            <option value="0">— Unassign (No Manager) —</option>
            <?php foreach ($managers as $mOpt): ?>
            <option value="<?= (int)$mOpt['id'] ?>"><?= e($mOpt['username']) ?> (<?= e($mOpt['email']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Transfer Affiliates</button>
        </div>
      </form>
    </div>
  </div>
</div>
