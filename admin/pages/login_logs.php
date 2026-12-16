<?php
$db = db();

// Lazy-create login_logs table if missing (older installs)
try { $db->query("SELECT 1 FROM login_logs LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `login_logs` (
          `id` BIGINT NOT NULL AUTO_INCREMENT,
          `user_id` INT NOT NULL,
          `ip` VARCHAR(45) DEFAULT NULL,
          `user_agent` VARCHAR(512) DEFAULT NULL,
          `country` VARCHAR(5) DEFAULT NULL,
          `status` ENUM('success','failed') NOT NULL DEFAULT 'success',
          `impersonated_by` INT DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `user_id` (`user_id`),
          KEY `created_at` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}

// Lazy-create users.last_activity / last_login_ip columns if missing
try { $db->query("SELECT last_activity FROM users LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN last_activity DATETIME NULL DEFAULT NULL"); } catch (Exception $e2) {} }
try { $db->query("SELECT last_login_ip FROM users LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN last_login_ip VARCHAR(45) DEFAULT NULL"); } catch (Exception $e2) {} }

$search  = trim($_GET['q'] ?? '');
$statusF = $_GET['status'] ?? 'all';
$statusF = in_array($statusF, ['all','success','failed']) ? $statusF : 'all';
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-7 days'));
$dateTo   = $_GET['to']   ?? date('Y-m-d');
$page2   = max(1, (int)($_GET['p'] ?? 1));
$perPage = 50;
$offset  = ($page2 - 1) * $perPage;

$where  = 'WHERE DATE(ll.created_at)>=? AND DATE(ll.created_at)<=?';
$params = [$dateFrom, $dateTo];
if ($statusF !== 'all') { $where .= ' AND ll.status=?'; $params[] = $statusF; }
if ($search) { $where .= ' AND (u.username LIKE ? OR u.email LIKE ? OR ll.ip LIKE ?)'; $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%"; }

$logs = []; $total = 0; $totalPages = 1; $todayTotal = 0; $todayFailed = 0;
try {
    $totalStmt = $db->prepare("SELECT COUNT(*) FROM login_logs ll LEFT JOIN users u ON u.id=ll.user_id $where");
    $totalStmt->execute($params); $total = (int)$totalStmt->fetchColumn();
    $totalPages = (int)ceil($total / $perPage);

    $ls = $db->prepare("SELECT ll.*, u.username, u.email, u.role, imp.username as impersonated_by_name
        FROM login_logs ll
        LEFT JOIN users u ON u.id=ll.user_id
        LEFT JOIN users imp ON imp.id=ll.impersonated_by
        $where ORDER BY ll.created_at DESC LIMIT $perPage OFFSET $offset");
    $ls->execute($params); $logs = $ls->fetchAll();

    $s = $db->prepare("SELECT COUNT(*) FROM login_logs WHERE DATE(created_at)=CURDATE()"); $s->execute(); $todayTotal = (int)$s->fetchColumn();
    $s = $db->prepare("SELECT COUNT(*) FROM login_logs WHERE DATE(created_at)=CURDATE() AND status='failed'"); $s->execute(); $todayFailed = (int)$s->fetchColumn();
} catch (PDOException $e) {
    flash('warning', 'Could not load login logs. The database user may lack CREATE TABLE permission — please contact your server admin.');
}

// ── Live Active Users (active within last 5 minutes) ──
$liveUsers = [];
$onlineNow = $onlineAffiliates = $onlineManagers = 0;
try {
    $liveStmt = $db->query("SELECT id, username, email, role, country, last_activity, last_login_ip
        FROM users
        WHERE last_activity IS NOT NULL
          AND last_activity >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
          AND status='active'
        ORDER BY last_activity DESC LIMIT 100");
    $liveUsers = $liveStmt->fetchAll();
    foreach ($liveUsers as $lu) {
        $onlineNow++;
        if ($lu['role'] === 'affiliate') $onlineAffiliates++;
        elseif ($lu['role'] === 'manager') $onlineManagers++;
    }
} catch (PDOException $e) {
    // last_activity column may not exist yet — auto-created on next user request
}

$liveTab = $_GET['live_tab'] ?? 'all';
if (!in_array($liveTab, ['all','affiliate','manager','admin','advertiser'])) $liveTab = 'all';
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Login Logs</h1>
    <p>Track all login attempts and impersonation events.</p>
  </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:24px">
  <div class="stat-card" style="border-left:3px solid var(--green)">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
      <span style="width:8px;height:8px;border-radius:50%;background:var(--green);box-shadow:0 0 0 4px rgba(16,185,129,.18);animation:pulse 1.6s ease-in-out infinite"></span>
      <div class="stat-value" style="font-size:20px;color:var(--green)"><?= number_format($onlineNow) ?></div>
    </div>
    <div class="stat-label">Online Now <span style="color:var(--text-muted);font-weight:400">(last 5 min)</span></div>
  </div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px"><?= number_format($todayTotal) ?></div><div class="stat-label">Today's Logins</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px;color:var(--red)"><?= number_format($todayFailed) ?></div><div class="stat-label">Failed Today</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px"><?= number_format($total) ?></div><div class="stat-label">Period Total</div></div>
</div>

<style>
@keyframes pulse { 0%,100% { opacity:1 } 50% { opacity:.4 } }
.live-row td { vertical-align:middle }
</style>

<!-- Live Active Users -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
    <div style="display:flex;align-items:center;gap:10px">
      <span style="width:8px;height:8px;border-radius:50%;background:var(--green);box-shadow:0 0 0 4px rgba(16,185,129,.18);animation:pulse 1.6s ease-in-out infinite"></span>
      <span class="card-title">Live Active Users</span>
      <span style="font-size:11px;color:var(--text-muted)">Auto-refreshes every 30s</span>
    </div>
    <div style="display:flex;gap:6px;align-items:center">
      <?php
      $tabs = ['all'=>'All ('.$onlineNow.')','affiliate'=>'Affiliates ('.$onlineAffiliates.')','manager'=>'Managers ('.$onlineManagers.')'];
      foreach ($tabs as $k => $l):
        $url = http_build_query(array_merge($_GET, ['live_tab'=>$k]));
      ?>
      <a href="?<?= $url ?>" style="padding:4px 12px;border:1px solid var(--border);border-radius:6px;font-size:12px;text-decoration:none;color:<?= $liveTab===$k?'#fff':'var(--text-secondary)' ?>;background:<?= $liveTab===$k?'var(--primary)':'transparent' ?>"><?= e($l) ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>User</th><th>Role</th><th>IP</th><th>Country</th><th>Active Since</th><th>Status</th></tr></thead>
      <tbody>
        <?php
        $shownLive = 0;
        foreach ($liveUsers as $lu):
          if ($liveTab !== 'all' && $lu['role'] !== $liveTab) continue;
          $shownLive++;
          $secsAgo = time() - strtotime($lu['last_activity']);
          $idle = $secsAgo > 120 ? 'Idle' : 'Active';
          $idleColor = $secsAgo > 120 ? 'var(--yellow)' : 'var(--green)';
        ?>
        <tr class="live-row">
          <td>
            <div style="display:flex;align-items:center;gap:10px">
              <span style="width:8px;height:8px;border-radius:50%;background:<?= $idleColor ?>;flex-shrink:0"></span>
              <div>
                <div class="cell-primary"><?= e($lu['username']) ?></div>
                <div style="font-size:11px;color:var(--text-muted)"><?= e($lu['email']) ?></div>
              </div>
            </div>
          </td>
          <td><span class="badge badge-<?= e($lu['role']) ?>"><?= e($lu['role']) ?></span></td>
          <td class="mono" style="font-size:12px"><?= e($lu['last_login_ip'] ?? '—') ?></td>
          <td class="text-muted"><?= e($lu['country'] ?? '—') ?></td>
          <td style="font-size:12px;color:var(--text-muted)">
            <?php
            if ($secsAgo < 60) echo $secsAgo . 's ago';
            elseif ($secsAgo < 3600) echo floor($secsAgo / 60) . 'm ' . ($secsAgo % 60) . 's ago';
            else echo date('H:i:s', strtotime($lu['last_activity']));
            ?>
          </td>
          <td><span style="color:<?= $idleColor ?>;font-size:12px;font-weight:600"><?= $idle ?></span></td>
        </tr>
        <?php endforeach; ?>
        <?php if ($shownLive === 0): ?>
        <tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No <?= $liveTab === 'all' ? 'users' : $liveTab . 's' ?> currently online.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
// Auto-refresh the live users section every 30 seconds (preserves filters in URL)
setTimeout(function() { location.reload(); }, 30000);
</script>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 20px">
    <form method="GET" class="filter-bar">
      <input type="text" name="q" value="<?= e($search) ?>" class="form-control" placeholder="Search username, email, IP..." style="width:220px">
      <input type="date" name="from" value="<?= e($dateFrom) ?>" class="form-control" style="width:150px">
      <input type="date" name="to" value="<?= e($dateTo) ?>" class="form-control" style="width:150px">
      <select name="status" class="form-select" style="width:130px" onchange="this.form.submit()">
        <option value="all" <?= $statusF==='all'?'selected':'' ?>>All</option>
        <option value="success" <?= $statusF==='success'?'selected':'' ?>>Success</option>
        <option value="failed" <?= $statusF==='failed'?'selected':'' ?>>Failed</option>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>User</th><th>Role</th><th>IP</th><th>Country</th><th>Status</th><th>Impersonated By</th><th>Time</th></tr></thead>
      <tbody>
        <?php foreach ($logs as $log): ?>
        <tr>
          <td class="text-muted mono">#<?= $log['id'] ?></td>
          <td>
            <div class="cell-primary"><?= e($log['username'] ?? 'Unknown') ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($log['email'] ?? '') ?></div>
          </td>
          <td><span class="badge badge-<?= e($log['role'] ?? 'affiliate') ?>"><?= e($log['role'] ?? '—') ?></span></td>
          <td class="mono" style="font-size:12px"><?= e($log['ip'] ?? '—') ?></td>
          <td class="text-muted"><?= e($log['country'] ?? '—') ?></td>
          <td><span class="badge badge-<?= $log['status']==='success'?'active':'rejected' ?>"><?= e($log['status']) ?></span></td>
          <td><?= $log['impersonated_by_name'] ? '<span class="badge badge-warning">' . e($log['impersonated_by_name']) . '</span>' : '<span class="text-muted">—</span>' ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i:s', strtotime($log['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($logs)): ?><tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No login logs found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($totalPages > 1): ?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:20px;flex-wrap:wrap">
  <?php for ($i = 1; $i <= min($totalPages, 15); $i++): ?>
  <a href="?<?= http_build_query(array_merge($_GET, ['p' => $i])) ?>" class="btn btn-<?= $i===$page2?'primary':'secondary' ?> btn-sm"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>
