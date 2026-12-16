<?php
$db = db();

// Lazy-create the table if the migration hasn't run yet
try { $db->exec("CREATE TABLE IF NOT EXISTS blocked_traffic_log (
    id BIGINT NOT NULL AUTO_INCREMENT,
    ip VARCHAR(45) NOT NULL,
    country VARCHAR(5) DEFAULT NULL,
    reason VARCHAR(64) NOT NULL,
    details VARCHAR(255) DEFAULT NULL,
    user_agent VARCHAR(512) DEFAULT NULL,
    campaign_id INT DEFAULT NULL,
    affiliate_id INT DEFAULT NULL,
    aff_click_id VARCHAR(128) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id), KEY ip (ip), KEY created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e) {}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    $ip = filter_var($_POST['ip'] ?? '', FILTER_VALIDATE_IP);

    if ($action === 'ban' && $ip) {
        require_once __DIR__ . '/../../core/fraud.php';
        FraudDetector::banIP($ip, 'Manually banned from blocked traffic log', $user['id']);
        flash('success', "IP {$ip} has been permanently banned.");

    } elseif ($action === 'whitelist' && $ip) {
        // Add to IP whitelist and enable whitelist if not already on
        try {
            $db->prepare("INSERT IGNORE INTO ip_whitelist (ip, note, status, created_by) VALUES (?, 'Added from blocked traffic log', 'active', ?)")
               ->execute([$ip, $user['id']]);
            // Auto-enable whitelist feature
            $db->prepare("INSERT INTO settings (k,v) VALUES ('ip_whitelist_enabled','1') ON DUPLICATE KEY UPDATE v='1'")->execute();
            flash('success', "IP {$ip} added to whitelist — it will bypass all fraud checks.");
        } catch (Exception $e) {
            // Lazy-create ip_whitelist table
            try {
                $db->exec("CREATE TABLE IF NOT EXISTS ip_whitelist (
                    id INT NOT NULL AUTO_INCREMENT, ip VARCHAR(45) NOT NULL UNIQUE,
                    note VARCHAR(255) DEFAULT NULL, status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                    created_by INT DEFAULT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id), KEY ip (ip)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                $db->prepare("INSERT IGNORE INTO ip_whitelist (ip, note, status, created_by) VALUES (?, 'Added from blocked traffic log', 'active', ?)")
                   ->execute([$ip, $user['id']]);
                flash('success', "IP {$ip} added to whitelist.");
            } catch (Exception $e2) {
                flash('error', 'Could not add to whitelist: ' . $e2->getMessage());
            }
        }

    } elseif ($action === 'clear_old') {
        $db->exec("DELETE FROM blocked_traffic_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)");
        flash('success', 'Cleared logs older than 90 days.');

    } elseif ($action === 'clear_ip' && $ip) {
        $db->prepare("DELETE FROM blocked_traffic_log WHERE ip=?")->execute([$ip]);
        flash('success', "Cleared all log entries for {$ip}.");
    }
    redirect('/admin/blocked-traffic');
}

// Quick-toggle: save block_proxy_vpn directly from this page
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_block_proxy_vpn']) && verifyCsrf($_POST['csrf'] ?? '')) {
    $newVal = ($_POST['toggle_block_proxy_vpn'] === '1') ? '1' : '0';
    try {
        $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('block_proxy_vpn', ?) ON DUPLICATE KEY UPDATE setting_value=?")->execute([$newVal, $newVal]);
        flash($newVal === '1' ? 'success' : 'info', $newVal === '1' ? '✅ VPN/Proxy blocking is now ACTIVE.' : 'ℹ️ VPN/Proxy blocking disabled. Traffic will not be blocked.');
    } catch (Exception $e) {
        flash('error', 'Could not save setting: ' . $e->getMessage());
    }
    redirect('/admin/blocked-traffic');
}

// Check if any API key is configured (required for VPN/proxy detection to work)
// Safe helper: fetch a single setting value from DB (0 = not set / empty)
$getSetting = static function(string $k) use ($db): string {
    try {
        $r = $db->prepare("SELECT setting_value FROM settings WHERE setting_key=?");
        $r->execute([$k]);
        return (string)($r->fetchColumn() ?: '');
    } catch (Exception $e) { return ''; }
};
$hasProxycheckKey = trim($getSetting('proxycheck_key')) !== '';
$hasIphubKey      = trim($getSetting('iphub_key'))       !== '';
$hasIpqsKey       = trim($getSetting('ipqs_key'))        !== '';
$hasAnyApiKey     = $hasProxycheckKey || $hasIphubKey || $hasIpqsKey;

// Check if fraud_vpn sub-toggle is enabled (default on)
$fraudVpnEnabled  = ($getSetting('fraud_vpn') ?: '1') === '1';

// Filters
$dateFrom     = $_GET['from']   ?? date('Y-m-d', strtotime('-7 days'));
$dateTo       = $_GET['to']     ?? date('Y-m-d');
$reasonFilter = $_GET['reason'] ?? '';
$ipFilter     = trim($_GET['ip'] ?? '');

$where  = ["DATE(created_at) >= ?", "DATE(created_at) <= ?"];
$params = [$dateFrom, $dateTo];
if ($reasonFilter) { $where[] = 'reason = ?'; $params[] = $reasonFilter; }
if ($ipFilter)     { $where[] = 'ip LIKE ?';  $params[] = $ipFilter . '%'; }
$whereStr = implode(' AND ', $where);

// Aggregates
$totals = $db->prepare("SELECT COUNT(*) AS total, COUNT(DISTINCT ip) AS unique_ips FROM blocked_traffic_log WHERE $whereStr");
$totals->execute($params);
$tot = $totals->fetch();

$today = $db->query("SELECT COUNT(*) FROM blocked_traffic_log WHERE DATE(created_at)=CURDATE()")->fetchColumn();

$byReason = $db->prepare("SELECT reason, COUNT(*) AS c FROM blocked_traffic_log WHERE $whereStr GROUP BY reason ORDER BY c DESC");
$byReason->execute($params);
$byReason = $byReason->fetchAll();

$byCountry = $db->prepare("SELECT country, COUNT(*) AS c FROM blocked_traffic_log WHERE $whereStr AND country IS NOT NULL GROUP BY country ORDER BY c DESC LIMIT 10");
$byCountry->execute($params);
$byCountry = $byCountry->fetchAll();

$byHour = $db->prepare("SELECT HOUR(created_at) AS h, COUNT(*) AS c FROM blocked_traffic_log WHERE $whereStr GROUP BY h ORDER BY h");
$byHour->execute($params);
$byHour = $byHour->fetchAll(PDO::FETCH_KEY_PAIR);

$rows = $db->prepare("SELECT * FROM blocked_traffic_log WHERE $whereStr ORDER BY created_at DESC LIMIT 300");
$rows->execute($params);
$rows = $rows->fetchAll();

// Block system status
$blockEnabled  = setting('block_proxy_vpn', '0') === '1';
$fraudEnabled  = setting('fraud_enabled', '1') === '1';
$scoreOnly     = setting('score_only_mode', '0') === '1';
$systemHealthy = $blockEnabled && $fraudEnabled && !$scoreOnly;

// Reason labels & icons
function reasonMeta(string $r): array {
    if (str_starts_with($r, 'ipqs_score_')) return ['🔴', 'IPQS Score', 'danger'];
    return match($r) {
        'vpn'              => ['🛡️', 'VPN',             'danger'],
        'proxy'            => ['🔀', 'Proxy',           'danger'],
        'tor'              => ['🧅', 'Tor',             'danger'],
        'datacenter'       => ['🏢', 'Datacenter',      'warning'],
        'bot'              => ['🤖', 'Bot',             'warning'],
        'suspicious_ua'    => ['❓', 'Suspicious UA',   'warning'],
        'blacklisted_ip'   => ['⛔', 'Banned IP',       'danger'],
        'ipqs_proxy'       => ['🔀', 'IPQS Proxy',      'danger'],
        'ipqs_active_vpn'  => ['🛡️', 'IPQS Active VPN', 'danger'],
        'ipqs_active_tor'  => ['🧅', 'IPQS Active Tor', 'danger'],
        'ipqs_recent_abuse'=> ['⚠️', 'IPQS Abuse',      'warning'],
        'ipqs_crawler'     => ['🕷️', 'IPQS Crawler',    'warning'],
        'duplicate'            => ['♻️', 'Duplicate Click',   'secondary'],
        'proxy_vpn_bot'        => ['🚫', 'Proxy/VPN/Bot',     'danger'],
        'vpn_detected'         => ['🛡️', 'VPN Detected',      'warning'],
        'proxy_detected'       => ['🔀', 'Proxy Detected',    'danger'],
        'socks_proxy_detected' => ['🔀', 'SOCKS Proxy',       'danger'],
        'tor_exit_node'        => ['🧅', 'Tor Exit Node',     'danger'],
        'datacenter_ip'        => ['🏢', 'Datacenter IP',     'warning'],
        'known_malicious_ip'   => ['☠️', 'Malicious IP',      'danger'],
        'active_ip_ban'        => ['⛔', 'Banned IP',         'danger'],
        'headless_browser'     => ['🤖', 'Headless Browser',  'danger'],
        'automation_framework' => ['🤖', 'Bot Automation',    'danger'],
        'js_webdriver_detected'=> ['🤖', 'WebDriver Bot',     'danger'],
        'known_bot_ua'         => ['🕷️', 'Known Bot UA',      'danger'],
        'excessive_click_burst'=> ['⚡', 'Click Burst',       'danger'],
        'fingerprint_farm'     => ['🧬', 'Fingerprint Farm',  'danger'],
        default                => ['🔸', htmlspecialchars((string)$r, ENT_QUOTES, 'UTF-8'), 'secondary'],
    };
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Blocked Traffic Log</h1>
    <p>Audit trail of clicks blocked by real-time Proxy / VPN / Tor / Datacenter / Bot detection. Every blocked request is recorded before the offer URL is revealed.</p>
  </div>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <a href="/admin/settings#tab-fraud" class="btn btn-secondary btn-sm">⚙️ Detection Settings</a>
    <form method="POST" style="display:inline">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="clear_old">
      <button class="btn btn-secondary btn-sm" data-confirm="Delete logs older than 90 days?">🗑 Clear &gt;90 days</button>
    </form>
  </div>
</div>

<!-- System Health Banner -->
<div style="margin-bottom:16px;padding:14px 18px;border-radius:10px;display:flex;align-items:center;gap:14px;
  background:<?= $systemHealthy ? 'rgba(16,185,129,.08)' : 'rgba(239,68,68,.08)' ?>;
  border:1px solid <?= $systemHealthy ? 'rgba(16,185,129,.3)' : 'rgba(239,68,68,.3)' ?>">
  <div style="font-size:22px"><?= $systemHealthy ? '✅' : '⚠️' ?></div>
  <div style="flex:1">
    <?php if ($systemHealthy): ?>
      <strong style="color:var(--green)">Blocking system is ACTIVE</strong>
      <span style="font-size:12px;color:var(--text-muted);margin-left:10px">VPN, Proxy, Tor, Datacenter and Bot traffic is being blocked in real-time at the click router.</span>
    <?php elseif (!$fraudEnabled): ?>
      <strong style="color:var(--red,#ef4444)">Fraud Detection is DISABLED</strong>
      <span style="font-size:12px;color:var(--text-muted);margin-left:10px">No blocking is active. Enable Fraud Detection in Settings → Fraud Detection.</span>
    <?php elseif (!$blockEnabled): ?>
      <strong style="color:var(--red,#ef4444)">Proxy/VPN Blocking is DISABLED</strong>
      <span style="font-size:12px;color:var(--text-muted);margin-left:10px">Traffic is flagged but not blocked. Enable the toggle in Settings → Fraud Detection.</span>
    <?php elseif ($scoreOnly): ?>
      <strong style="color:var(--warning,#f59e0b)">Score Only Mode — No blocking active</strong>
      <span style="font-size:12px;color:var(--text-muted);margin-left:10px">Disable Score Only Mode in Settings to activate real blocking.</span>
    <?php endif; ?>
  </div>
  <a href="/admin/settings#tab-fraud" class="btn btn-sm <?= $systemHealthy ? 'btn-secondary' : 'btn-primary' ?>" style="white-space:nowrap">
    <?= $systemHealthy ? 'View Settings' : '🔧 Fix Settings' ?>
  </a>
  <!-- Quick toggle -->
  <form method="POST" style="display:inline;margin-left:6px">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
    <input type="hidden" name="toggle_block_proxy_vpn" value="<?= $blockEnabled ? '0' : '1' ?>">
    <button class="btn btn-sm <?= $blockEnabled ? 'btn-danger' : 'btn-success' ?>"
            data-confirm="<?= $blockEnabled ? 'Disable VPN/Proxy blocking?' : 'Enable VPN/Proxy blocking? Make sure you have at least one API key configured.' ?>">
      <?= $blockEnabled ? '⏸ Disable Blocking' : '▶ Enable Blocking' ?>
    </button>
  </form>
</div>

<?php if ($blockEnabled && !$hasAnyApiKey): ?>
<!-- No API key — but built-in is active info banner -->
<div style="margin-bottom:14px;padding:14px 18px;border-radius:10px;display:flex;align-items:flex-start;gap:12px;
  background:rgba(16,185,129,.08);border:1px solid rgba(16,185,129,.3)">
  <div style="font-size:22px;line-height:1">🛡️</div>
  <div style="flex:1">
    <strong style="color:var(--green,#10b981)">Built-in VPN/Proxy detection is active</strong><br>
    <span style="font-size:13px;color:var(--text-muted)">
      No API keys are configured — the system is running its <strong>built-in detector</strong>
      which uses HTTP header analysis, ASN/ISP heuristics, and a curated database of
      datacenter and VPN provider IP ranges. This catches the majority of VPN, proxy,
      Tor, and datacenter traffic with no external calls.
      <br><br>
      For even higher accuracy, you can optionally add a free
      <strong>ProxyCheck.io</strong>, <strong>IPHub</strong>, or
      <strong>IPQualityScore</strong> API key — these supplement the built-in detection.
    </span>
    <div style="margin-top:10px">
      <a href="/admin/settings#tab-fraud" class="btn btn-secondary btn-sm">🔑 Add API Key (optional) →</a>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($blockEnabled && $hasAnyApiKey && !$fraudVpnEnabled): ?>
<!-- fraud_vpn sub-toggle disabled warning -->
<div style="margin-bottom:14px;padding:14px 18px;border-radius:10px;display:flex;align-items:flex-start;gap:12px;
  background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.4)">
  <div style="font-size:22px;line-height:1">⚠️</div>
  <div style="flex:1">
    <strong style="color:#d97706">VPN/Proxy check sub-toggle is disabled!</strong><br>
    <span style="font-size:13px;color:var(--text-muted)">
      The "Check VPN / Proxy / Tor" sub-option is turned off in Fraud Detection settings.
      Enable it so the APIs are actually called during traffic routing.
    </span>
    <div style="margin-top:10px">
      <a href="/admin/settings#tab-fraud" class="btn btn-warning btn-sm">🔧 Fix in Settings →</a>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Stats row -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:18px">
  <div class="stat-card">
    <div class="stat-icon red"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
    <div class="stat-value"><?= number_format((int)$tot['total']) ?></div>
    <div class="stat-label">Blocks in window</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon orange"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/></svg></div>
    <div class="stat-value"><?= number_format((int)$tot['unique_ips']) ?></div>
    <div class="stat-label">Unique IPs</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon yellow"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2L4 5v6c0 5 3.5 9 8 11 4.5-2 8-6 8-11V5l-8-3z"/></svg></div>
    <div class="stat-value"><?= number_format((int)$today) ?></div>
    <div class="stat-label">Blocked today</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon purple"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/></svg></div>
    <div class="stat-value"><?= count($byReason) ?></div>
    <div class="stat-label">Distinct reasons</div>
  </div>
</div>

<!-- Filters -->
<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px">
    <form method="GET" class="filter-bar">
      <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:160px">
      <input type="date" name="to"   class="form-control" value="<?= e($dateTo) ?>"   style="width:160px">
      <input type="text" name="ip"   class="form-control" placeholder="IP starts with…" value="<?= e($ipFilter) ?>" style="width:180px">
      <select name="reason" class="form-select" style="width:180px">
        <option value="">All reasons</option>
        <?php foreach ($byReason as $br):
          [$icon, $label] = reasonMeta($br['reason']); ?>
        <option value="<?= e($br['reason']) ?>" <?= $reasonFilter === $br['reason'] ? 'selected' : '' ?>>
          <?= $icon ?> <?= $label ?> (<?= $br['c'] ?>)
        </option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-primary btn-sm" type="submit">Filter</button>
      <a href="/admin/blocked-traffic" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<!-- Charts row -->
<div class="grid-2" style="margin-bottom:16px">
  <!-- Reasons breakdown -->
  <div class="card">
    <div class="card-header"><span class="card-title">Blocking Reasons</span></div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Reason</th><th>Count</th><th style="width:35%">Share</th></tr></thead>
        <tbody>
          <?php
          $maxC = max(1, max(array_column($byReason, 'c') ?: [1]));
          foreach ($byReason as $br):
            [$icon, $label, $cls] = reasonMeta($br['reason']);
            $pct = round($br['c'] / $maxC * 100);
          ?>
          <tr>
            <td><span class="badge badge-<?= $cls ?>"><?= $icon ?> <?= $label ?></span></td>
            <td><?= number_format($br['c']) ?></td>
            <td>
              <div style="background:var(--border);border-radius:4px;height:7px;width:100%">
                <div style="background:var(--red,#ef4444);border-radius:4px;height:7px;width:<?= $pct ?>%"></div>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($byReason)): ?><tr><td colspan="3"><div class="empty-state" style="padding:20px"><p>No blocks in window</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Countries -->
  <div class="card">
    <div class="card-header"><span class="card-title">Top Blocked Countries</span></div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Country</th><th>Count</th><th style="width:35%">Share</th></tr></thead>
        <tbody>
          <?php
          $maxCC = max(1, max(array_column($byCountry, 'c') ?: [1]));
          foreach ($byCountry as $bc):
            $pct = round($bc['c'] / $maxCC * 100);
          ?>
          <tr>
            <td class="mono cell-primary"><?= e($bc['country'] ?: '—') ?></td>
            <td><?= number_format($bc['c']) ?></td>
            <td>
              <div style="background:var(--border);border-radius:4px;height:7px;width:100%">
                <div style="background:var(--orange,#f97316);border-radius:4px;height:7px;width:<?= $pct ?>%"></div>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($byCountry)): ?><tr><td colspan="3"><div class="empty-state" style="padding:20px"><p>No country data</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- Hourly activity bar chart (pure CSS) -->
<?php if (!empty($byHour)): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><span class="card-title">Activity by Hour (window)</span></div>
  <div class="card-body" style="padding:14px 18px">
    <?php $maxH = max(1, max($byHour)); ?>
    <div style="display:flex;align-items:flex-end;gap:4px;height:60px">
      <?php for ($h = 0; $h < 24; $h++):
        $c   = $byHour[$h] ?? 0;
        $pct = max(4, round($c / $maxH * 100));
      ?>
      <div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:3px" title="<?= $h ?>:00 — <?= $c ?> blocks">
        <div style="width:100%;background:<?= $c > 0 ? 'rgba(239,68,68,.7)' : 'var(--border)' ?>;border-radius:3px 3px 0 0;height:<?= $pct ?>%"></div>
        <div style="font-size:9px;color:var(--text-muted)"><?= $h ?></div>
      </div>
      <?php endfor; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Detailed log table -->
<div class="card" style="margin-top:4px">
  <div class="card-header">
    <span class="card-title">Recent Blocks</span>
    <span style="font-size:12px;color:var(--text-muted)">Latest 300 entries — newest first</span>
  </div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th>Time</th>
          <th>IP</th>
          <th>Country</th>
          <th>Detection</th>
          <th>Details</th>
          <th>API Source</th>
          <th>Campaign</th>
          <th>User-Agent</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          [$icon, $label, $cls] = reasonMeta($r['reason']);
          // Infer API source from details string
          $details = $r['details'] ?? '';
          $apiSource = '—';
          if (str_contains($details, 'ipqs'))                                        $apiSource = 'IPQS';
          elseif (str_contains($details, 'proxycheck'))                              $apiSource = 'ProxyCheck';
          elseif (str_contains($details, 'iphub'))                                   $apiSource = 'IPHub';
          elseif (str_contains($details, 'builtin:'))                                $apiSource = 'Built-in';
          elseif (str_contains($details, 'cidr:'))                                   $apiSource = 'Built-in (CIDR)';
          elseif (str_contains($details, 'isp:'))                                    $apiSource = 'Built-in (ISP)';
          elseif (str_contains($details, 'proxy_header') || str_contains($details, 'xff_chain')) $apiSource = 'Built-in (Header)';
          elseif (in_array($r['reason'], ['bot','suspicious_ua']))                   $apiSource = 'UA Check';
          elseif ($r['reason'] === 'blacklisted_ip')                                 $apiSource = 'IP Bans';
          elseif (str_contains($details, 'vpn') || str_contains($details, 'proxy') || str_contains($details, 'tor')) $apiSource = 'ProxyCheck';
        ?>
        <tr>
          <td class="text-muted" style="font-size:12px;white-space:nowrap"><?= timeAgo($r['created_at']) ?></td>
          <td class="mono cell-primary" style="white-space:nowrap"><?= e($r['ip']) ?></td>
          <td class="mono"><?= e($r['country'] ?? '—') ?></td>
          <td><span class="badge badge-<?= $cls ?>"><?= $icon ?> <?= $label ?></span></td>
          <td class="text-muted" style="font-size:11px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($details) ?>"><?= e($details ?: '—') ?></td>
          <td><span style="font-size:11px;color:var(--text-muted)"><?= $apiSource ?></span></td>
          <td class="mono" style="font-size:12px"><?= $r['campaign_id'] ? '#' . (int)$r['campaign_id'] : '—' ?></td>
          <td class="text-muted" style="font-size:11px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($r['user_agent'] ?? '') ?>"><?= e(substr($r['user_agent'] ?? '—', 0, 70)) ?></td>
          <td style="white-space:nowrap">
            <!-- Ban IP -->
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf"   value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="ban">
              <input type="hidden" name="ip"     value="<?= e($r['ip']) ?>">
              <button class="btn btn-danger btn-xs" data-confirm="Permanently ban <?= e($r['ip']) ?>?" title="Ban IP">⛔</button>
            </form>
            <!-- Whitelist IP -->
            <form method="POST" style="display:inline;margin-left:3px">
              <input type="hidden" name="csrf"   value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="whitelist">
              <input type="hidden" name="ip"     value="<?= e($r['ip']) ?>">
              <button class="btn btn-secondary btn-xs" data-confirm="Add <?= e($r['ip']) ?> to whitelist? It will bypass all checks." title="Whitelist IP">✅</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
        <tr><td colspan="9">
          <div class="empty-state" style="padding:40px">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.2" style="opacity:.3"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            <p style="margin-top:10px">No blocks logged in this window.</p>
            <?php if (!$blockEnabled): ?>
            <a href="/admin/settings#tab-fraud" class="btn btn-primary btn-sm" style="margin-top:8px">Enable Blocking →</a>
            <?php endif; ?>
          </div>
        </td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
