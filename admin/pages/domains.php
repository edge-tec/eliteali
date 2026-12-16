<?php
require_once __DIR__ . '/../../core/services/DomainHealthService.php';
$db = db();
$healthSvc = new DomainHealthService($db);

// Lazy-create the domains table if missing (older installs)
try { $db->query("SELECT id FROM domains LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `domains` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `domain` VARCHAR(191) NOT NULL,
            `type` ENUM('tracking','landing','both') NOT NULL DEFAULT 'tracking',
            `affiliate_id` INT DEFAULT NULL,
            `ssl` TINYINT(1) NOT NULL DEFAULT 0,
            `status` ENUM('active','pending','inactive') NOT NULL DEFAULT 'pending',
            `default_redirect` VARCHAR(512) DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `domain` (`domain`),
            KEY `affiliate_id` (`affiliate_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF — reload the page'); redirect('/admin/domains'); }
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        // Normalize the domain: lowercase, strip protocol/path/whitespace
        $domain = strtolower(trim($_POST['domain'] ?? ''));
        $domain = preg_replace('#^https?://#', '', $domain);
        $domain = preg_replace('#/.*$#', '', $domain);
        $domain = trim($domain, '. ');

        if ($domain === '') {
            flash('danger', 'Domain is required.');
            redirect('/admin/domains');
        }
        // Basic domain format validation
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i', $domain)) {
            flash('danger', "Invalid domain format: $domain. Use a bare domain like track.example.com (no protocol, no path).");
            redirect('/admin/domains');
        }
        // Check if already exists
        $chk = $db->prepare("SELECT id FROM domains WHERE domain=? LIMIT 1");
        $chk->execute([$domain]);
        if ($chk->fetch()) {
            flash('warning', "Domain '$domain' is already registered.");
            redirect('/admin/domains');
        }

        $type = in_array($_POST['type'] ?? '', ['tracking','landing','both']) ? $_POST['type'] : 'tracking';
        $affId = !empty($_POST['affiliate_id']) ? (int)$_POST['affiliate_id'] : null;
        $ssl = isset($_POST['ssl']) ? 1 : 0;

        try {
            $db->prepare("INSERT INTO `domains` (`domain`, `type`, `affiliate_id`, `ssl`, `status`) VALUES (?,?,?,?,?)")
               ->execute([$domain, $type, $affId, $ssl, 'active']);
            $newDomId = (int)$db->lastInsertId();
            try { $healthSvc->checkDomain($domain, $newDomId); } catch (Throwable $he) {}
            flash('success', "Domain '$domain' added and DNS/SSL health probed in real time.");
        } catch (PDOException $e) {
            // 23000 = integrity constraint violation (UNIQUE)
            if ($e->getCode() === '23000') {
                flash('warning', "Domain '$domain' is already registered.");
            } else {
                flash('danger', 'Database error: ' . $e->getMessage());
            }
        }
    } elseif ($action === 'check_health_all') {
        $checked = $healthSvc->checkAllDomains();
        flash('success', 'DNS & SSL health check completed for ' . count($checked) . ' domain(s).');
    } elseif ($action === 'check_health_one') {
        $dHost = trim((string)($_POST['domain'] ?? ''));
        $dId   = !empty($_POST['id']) ? (int)$_POST['id'] : null;
        $r = $healthSvc->checkDomain($dHost, $dId);
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? "Checked {$r['domain']}: status={$r['health_status']}" : ($r['error'] ?? 'Check failed'));
    } elseif ($action === 'delete') {
        try {
            $db->prepare("DELETE FROM domains WHERE id=?")->execute([(int)$_POST['id']]);
            flash('success', 'Domain removed.');
        } catch (Exception $e) {
            flash('danger', 'Failed to delete: ' . $e->getMessage());
        }
    }
    redirect('/admin/domains');
}

try {
    $domains = $db->query("SELECT d.*, u.username as affiliate_name FROM domains d LEFT JOIN users u ON d.affiliate_id=u.id ORDER BY d.created_at DESC")->fetchAll();
} catch (Exception $e) { $domains = []; }
$affiliates = $db->query("SELECT id, username FROM users WHERE role='affiliate' AND status='active' ORDER BY username")->fetchAll();
$healthMap = $healthSvc->getHealthMap();
?>

<div class="page-header">
  <div class="page-header-left"><h1>Multi-Domain Management &amp; SSL Monitor</h1><p>Manage tracking domains with live DNS resolution and SSL certificate expiry monitoring.</p></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <form method="POST" style="display:inline">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="check_health_all">
      <button type="submit" class="btn btn-secondary btn-sm">🔍 Run DNS &amp; SSL Check</button>
    </form>
    <button class="btn btn-primary btn-sm" data-modal="addDomainModal">+ Add Domain</button>
  </div>
</div>

<div class="alert alert-info">
  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
  <div>Point your custom domains to this server's IP via DNS A record. Then add them here to enable tracking on those domains.</div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Domain</th><th>Type</th><th>Affiliate</th><th>DNS / SSL Health</th><th>Latency</th><th>Status</th><th>Added</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($domains as $d):
          $h = $healthMap[strtolower($d['domain'])] ?? null;
        ?>
        <tr>
          <td class="cell-primary mono"><?= e($d['domain']) ?></td>
          <td><span class="badge badge-<?= $d['type'] === 'tracking' ? 'info' : 'success' ?>"><?= e($d['type']) ?></span></td>
          <td><?= e($d['affiliate_name'] ?? 'Global') ?></td>
          <td>
            <?php if ($h):
              $hCls = ['healthy'=>'approved','warning'=>'pending','critical'=>'rejected'][$h['health_status']] ?? 'secondary';
            ?>
              <span class="badge badge-<?= $hCls ?>" style="font-size:10px"><?= strtoupper(e($h['health_status'])) ?></span>
              <?php if (!empty($h['ssl_valid']) && $h['ssl_days_left'] !== null): ?>
                <span style="font-size:11px;color:var(--green);margin-left:4px">🔒 <?= (int)$h['ssl_days_left'] ?>d left</span>
              <?php elseif (!empty($h['last_error'])): ?>
                <div style="font-size:10.5px;color:var(--red);margin-top:2px"><?= e(substr($h['last_error'], 0, 55)) ?></div>
              <?php endif; ?>
              <?php if (!empty($h['dns_records'])): ?>
                <div class="mono" style="font-size:10px;color:var(--text-muted)"><?= e(substr($h['dns_records'], 0, 40)) ?></div>
              <?php endif; ?>
            <?php else: ?>
              <span class="text-muted" style="font-size:11px"><?= $d['ssl'] ? '🔒 SSL (not probed)' : 'Not checked' ?></span>
            <?php endif; ?>
          </td>
          <td class="mono" style="font-size:12px"><?= ($h && $h['latency_ms']) ? ((int)$h['latency_ms'] . ' ms') : '—' ?></td>
          <td><span class="badge badge-<?= e($d['status']) ?>"><?= e($d['status']) ?></span></td>
          <td class="text-muted"><?= date('M j, Y', strtotime($d['created_at'])) ?></td>
          <td style="white-space:nowrap">
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="check_health_one">
              <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
              <input type="hidden" name="domain" value="<?= e($d['domain']) ?>">
              <button type="submit" class="btn btn-secondary btn-xs">Probe</button>
            </form>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $d['id'] ?>">
              <button class="btn btn-danger btn-xs" data-confirm="Remove domain <?= e($d['domain']) ?>?">Remove</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($domains)): ?><tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No custom domains added yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal-overlay" id="addDomainModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Add Domain</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="add">
        <div class="form-group">
          <label>Domain Name *</label>
          <input type="text" name="domain" class="form-control" placeholder="track.yourdomain.com" required>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Type</label>
            <select name="type" class="form-select">
              <option value="tracking">Tracking</option>
              <option value="landing">Landing</option>
              <option value="both">Both</option>
            </select>
          </div>
          <div class="form-group">
            <label>Assign to Affiliate (optional)</label>
            <select name="affiliate_id" class="form-select">
              <option value="">Global / All Affiliates</option>
              <?php foreach ($affiliates as $aff): ?><option value="<?= $aff['id'] ?>"><?= e($aff['username']) ?></option><?php endforeach; ?>
            </select>
          </div>
        </div>
        <label class="form-check">
          <input type="checkbox" name="ssl">
          <div class="form-check-indicator"></div>
          <span class="form-check-label">SSL Enabled (HTTPS)</span>
        </label>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Add Domain</button>
        </div>
      </form>
    </div>
  </div>
</div>
