<?php
require_once __DIR__ . '/../../core/services/AdminRbacService.php';

$db   = db();
$rbac = new AdminRbacService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['action'] ?? '';
    if ($act === 'create_role') {
        $r = $rbac->createRole((string)($_POST['name'] ?? ''), (string)($_POST['description'] ?? ''), (array)($_POST['perms'] ?? []));
        if ($r['ok'] && function_exists('managerAuditLog')) {
            managerAuditLog($user, 'rbac.create_role', 'admin_staff_role', $r['id'], null, ['name' => $_POST['name'], 'perms' => $_POST['perms'] ?? []], 'Created custom admin staff role');
        }
        flash($r['ok'] ? 'success' : 'danger', $r['ok'] ? 'Custom staff role created.' : ($r['error'] ?? 'Failed.'));
    } elseif ($act === 'assign_role') {
        $uid = (int)($_POST['staff_user_id'] ?? 0);
        $rid = (int)($_POST['admin_role_id'] ?? 0);
        if ($uid === (int)$user['id'] && $rid > 0) {
            flash('warning', 'For safety, you cannot downgrade your own Super Admin role.');
        } elseif ($uid > 0) {
            $rbac->assignStaffRole($uid, $rid ?: null);
            if (function_exists('managerAuditLog')) {
                managerAuditLog($user, 'rbac.assign_role', 'user', $uid, null, ['admin_role_id' => $rid ?: null], 'Updated admin staff RBAC role');
            }
            flash('success', "Updated staff role for admin #{$uid}.");
        }
    } elseif ($act === 'create_staff') {
        $uname = trim((string)($_POST['username'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $pass  = (string)($_POST['password'] ?? '');
        $rid   = (int)($_POST['admin_role_id'] ?? 0) ?: null;
        if ($uname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 8) {
            flash('danger', 'Valid username, email, and password (min 8 chars) required.');
        } else {
            $chk = $db->prepare("SELECT id FROM users WHERE email=? OR username=? LIMIT 1");
            $chk->execute([$email, $uname]);
            if ($chk->fetch()) {
                flash('danger', 'Username or email already exists.');
            } else {
                $db->prepare("INSERT INTO users (username, email, password, role, status, api_key, admin_role_id, created_at) VALUES (?,?,?,'admin','active',?,?,NOW())")
                   ->execute([$uname, $email, password_hash($pass, PASSWORD_BCRYPT), generateApiKey(), $rid]);
                $newId = (int)$db->lastInsertId();
                if (function_exists('managerAuditLog')) {
                    managerAuditLog($user, 'rbac.create_staff', 'user', $newId, null, ['username' => $uname, 'admin_role_id' => $rid], 'Created scoped admin staff user');
                }
                flash('success', "Admin staff account '{$uname}' created.");
            }
        }
    } elseif ($act === 'delete_role') {
        $rid = (int)($_POST['role_id'] ?? 0);
        if ($rid > 0) {
            $chk = $db->prepare("SELECT id, name, is_system FROM admin_staff_roles WHERE id=? LIMIT 1");
            $chk->execute([$rid]);
            $rRow = $chk->fetch();
            if (!$rRow) {
                flash('danger', 'Role not found.');
            } elseif (!empty($rRow['is_system'])) {
                flash('warning', 'Built-in system roles cannot be deleted.');
            } else {
                $db->prepare("UPDATE users SET admin_role_id=NULL WHERE admin_role_id=?")->execute([$rid]);
                $db->prepare("DELETE FROM admin_staff_roles WHERE id=? AND is_system=0")->execute([$rid]);
                if (function_exists('managerAuditLog')) {
                    managerAuditLog($user, 'rbac.delete_role', 'admin_staff_role', $rid, ['name' => $rRow['name']], null, 'Deleted custom admin staff role');
                }
                flash('success', "Custom role '{$rRow['name']}' deleted.");
            }
        }
    }
    redirect('/admin/staff-roles');
}

$roles = $rbac->listRoles();
$rolesById = [];
foreach ($roles as $r) $rolesById[(int)$r['id']] = $r;
$admins = $db->query("SELECT id, username, email, status, admin_role_id, last_login, created_at FROM users WHERE role='admin' ORDER BY id ASC")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Admin Staff &amp; Granular RBAC Roles</h1>
    <p>Assign scoped roles (Finance Officer, Fraud Analyst, Offer Manager, Support Agent) to protect sensitive controls.</p>
  </div>
</div>

<div class="grid-2" style="margin-bottom:20px">
  <!-- Create Staff Account -->
  <div class="card">
    <div class="card-header"><span class="card-title">Add Admin Staff Member</span></div>
    <div class="card-body">
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="create_staff">
        <div class="form-row">
          <div class="form-group"><label class="form-label">Username</label><input type="text" name="username" class="form-control" required></div>
          <div class="form-group"><label class="form-label">Email</label><input type="email" name="email" class="form-control" required></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">Password (min 8 chars)</label><input type="password" name="password" class="form-control" minlength="8" required></div>
          <div class="form-group">
            <label class="form-label">Assign RBAC Role</label>
            <select name="admin_role_id" class="form-select">
              <option value="0">Super Admin (Unrestricted)</option>
              <?php foreach ($roles as $r): ?>
              <option value="<?= (int)$r['id'] ?>"><?= e($r['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Create Staff Account</button>
      </form>
    </div>
  </div>

  <!-- Create Custom Role -->
  <div class="card">
    <div class="card-header"><span class="card-title">Create Custom RBAC Role</span></div>
    <div class="card-body">
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="create_role">
        <div class="form-row">
          <div class="form-group"><label class="form-label">Role Name</label><input type="text" name="name" class="form-control" placeholder="e.g. Junior Compliance Analyst" required></div>
          <div class="form-group"><label class="form-label">Description</label><input type="text" name="description" class="form-control" placeholder="Scope summary"></div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px;margin-bottom:14px">
          <?php foreach (AdminRbacService::PERMISSION_CATALOG as $pk => $plbl): ?>
          <label style="display:flex;align-items:center;gap:7px;font-size:12px;cursor:pointer">
            <input type="checkbox" name="perms[]" value="<?= e($pk) ?>" <?= $pk === 'dashboard' ? 'checked' : '' ?>>
            <span><?= e($plbl) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
        <button type="submit" class="btn btn-secondary btn-sm">Create Role</button>
      </form>
    </div>
  </div>
</div>

<!-- Admin Staff Table -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Admin Staff Directory (<?= count($admins) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Admin User</th><th>Current Role</th><th>Last Login</th><th>Change Role</th></tr></thead>
      <tbody>
        <?php foreach ($admins as $adm):
          $curRole = !empty($adm['admin_role_id']) && isset($rolesById[(int)$adm['admin_role_id']])
            ? $rolesById[(int)$adm['admin_role_id']]['name']
            : 'Super Admin (Full Access)';
        ?>
        <tr>
          <td class="mono">#<?= (int)$adm['id'] ?></td>
          <td><div class="cell-primary"><?= e($adm['username']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($adm['email']) ?></div></td>
          <td><span class="badge badge-info"><?= e($curRole) ?></span></td>
          <td class="text-muted" style="font-size:12px"><?= $adm['last_login'] ? timeAgo($adm['last_login']) : 'Never' ?></td>
          <td>
            <form method="POST" style="display:flex;gap:6px;align-items:center">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="assign_role">
              <input type="hidden" name="staff_user_id" value="<?= (int)$adm['id'] ?>">
              <select name="admin_role_id" class="form-select" style="width:190px;height:30px;font-size:12px">
                <option value="0" <?= empty($adm['admin_role_id']) ? 'selected' : '' ?>>Super Admin (Full)</option>
                <?php foreach ($roles as $r): ?>
                <option value="<?= (int)$r['id'] ?>" <?= (int)$adm['admin_role_id'] === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <button type="submit" class="btn btn-primary btn-xs">Save</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Role Matrix -->
<div class="card">
  <div class="card-header"><span class="card-title">Configured RBAC Roles (<?= count($roles) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Role</th><th>Description</th><th>Permissions</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($roles as $r):
          $ps = json_decode((string)$r['permissions_json'], true) ?: [];
        ?>
        <tr>
          <td><strong><?= e($r['name']) ?></strong> <?= !empty($r['is_system']) ? '<span class="badge badge-secondary" style="font-size:10px">system</span>' : '' ?></td>
          <td style="font-size:12px;color:var(--text-muted)"><?= e($r['description'] ?? '') ?></td>
          <td style="display:flex;gap:4px;flex-wrap:wrap">
            <?php foreach ($ps as $p): ?><span class="badge badge-info" style="font-size:10px"><?= e($p === '*' ? 'ALL (*)' : $p) ?></span><?php endforeach; ?>
          </td>
          <td>
            <?php if (empty($r['is_system'])): ?>
            <form method="POST" style="display:inline" onsubmit="return confirm('Delete custom role <?= e($r['name']) ?>?')">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="delete_role">
              <input type="hidden" name="role_id" value="<?= (int)$r['id'] ?>">
              <button type="submit" class="btn btn-danger btn-xs">Delete</button>
            </form>
            <?php else: ?>
            <span class="text-muted" style="font-size:11px">Protected</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
