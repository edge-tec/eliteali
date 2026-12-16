<?php
require_once __DIR__ . '/../../core/migrations/v20261203_01_advanced_fraud_engine.php';
require_once __DIR__ . '/../../core/fraud_engine/FraudEngine.php';
try { run_migration_v20261203_01(); } catch (Throwable $e) {}

$db     = db();
$engine = new FraudEngine($db);

$tab      = $_GET['tab'] ?? 'events';
$validTabs = ['events', 'ip-intel', 'affiliates', 'rules'];
if (!in_array($tab, $validTabs, true)) $tab = 'events';

$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-7 days'));
$dateTo   = $_GET['to']   ?? date('Y-m-d');

// ── Handle Admin Actions (CSRF + AuditService logged) ───────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    $retTab = in_array($_POST['ret_tab'] ?? '', $validTabs, true) ? $_POST['ret_tab'] : $tab;

    if ($action === 'ban_ip') {
        $ip  = trim($_POST['ip'] ?? '');
        $dur = trim($_POST['duration'] ?? 'perm');
        $reason = trim($_POST['reason'] ?? 'Blocked via Fraud Command Center');
        if ($ip && filter_var($ip, FILTER_VALIDATE_IP)) {
            $expires = null;
            if ($dur === '60m')  $expires = date('Y-m-d H:i:s', time() + 3600);
            if ($dur === '24h')  $expires = date('Y-m-d H:i:s', time() + 86400);
            if ($dur === '7d')   $expires = date('Y-m-d H:i:s', time() + 604800);
            FraudDetector::banIP($ip, $reason, $user['id'], $expires);
            managerAuditLog($user, 'fraud.ban_ip', 'ip_ban', $ip, null, ['duration' => $dur, 'expires_at' => $expires], $reason);
            flash('success', "IP {$ip} banned" . ($expires ? " until {$expires}" : ' permanently') . '.');
        } else {
            flash('danger', 'Valid IP address is required.');
        }
    } elseif ($action === 'allowlist_ip') {
        $ip = trim($_POST['ip'] ?? '');
        if ($ip && filter_var($ip, FILTER_VALIDATE_IP)) {
            try {
                $db->prepare("INSERT IGNORE INTO ip_whitelist (ip, note, status) VALUES (?, 'Added from Fraud Command Center', 'active')")->execute([$ip]);
                $db->prepare("DELETE FROM ip_bans WHERE ip=?")->execute([$ip]);
                managerAuditLog($user, 'fraud.allowlist_ip', 'ip_whitelist', $ip, null, ['status' => 'active'], 'Allowlisted IP');
                flash('success', "IP {$ip} added to allowlist and removed from active bans.");
            } catch (Throwable $e) {
                flash('danger', 'Could not allowlist IP: ' . $e->getMessage());
            }
        }
    } elseif ($action === 'save_policy') {
        $policyKeys = [
            'fraud_enabled'                => !empty($_POST['fraud_enabled']) ? '1' : '0',
            'score_only_mode'              => !empty($_POST['score_only_mode']) ? '1' : '0',
            'fraud_require_multi_signal'   => !empty($_POST['fraud_require_multi_signal']) ? '1' : '0',
            'fraud_auto_temp_ban'          => !empty($_POST['fraud_auto_temp_ban']) ? '1' : '0',
            'fraud_mod_ip_intel'           => !empty($_POST['fraud_mod_ip_intel']) ? '1' : '0',
            'fraud_mod_bot'                => !empty($_POST['fraud_mod_bot']) ? '1' : '0',
            'fraud_mod_behavioral'         => !empty($_POST['fraud_mod_behavioral']) ? '1' : '0',
            'fraud_external_intel_enabled' => !empty($_POST['fraud_external_intel_enabled']) ? '1' : '0',
            'fraud_flag_threshold'         => (string)max(10, min(90, (int)($_POST['fraud_flag_threshold'] ?? 40))),
            'fraud_restrict_threshold'     => (string)max(20, min(95, (int)($_POST['fraud_restrict_threshold'] ?? 60))),
            'fraud_block_threshold'        => (string)max(40, min(100, (int)($_POST['fraud_block_threshold'] ?? 80))),
            'fraud_high_risk_action'       => in_array($_POST['fraud_high_risk_action'] ?? '', ['restrict', 'block'], true) ? $_POST['fraud_high_risk_action'] : 'restrict',
            'fraud_temp_ban_minutes'       => (string)max(5, min(43200, (int)($_POST['fraud_temp_ban_minutes'] ?? 60))),
            'fraud_burst_per_min'          => (string)max(2, min(200, (int)($_POST['fraud_burst_per_min'] ?? 8))),
            'fraud_repeat_ip_5min'         => (string)max(3, min(500, (int)($_POST['fraud_repeat_ip_5min'] ?? 15))),
            'fraud_event_retention_days'   => (string)max(7, min(365, (int)($_POST['fraud_event_retention_days'] ?? 90))),
            'fraud_redis_host'             => trim((string)($_POST['fraud_redis_host'] ?? '')),
            'fraud_redis_port'             => (string)max(1, min(65535, (int)($_POST['fraud_redis_port'] ?? 6379))),
            'abuseipdb_key'                => trim((string)($_POST['abuseipdb_key'] ?? '')),
        ];
        $up = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        foreach ($policyKeys as $k => $v) {
            $up->execute([$k, $v]);
        }
        managerAuditLog($user, 'fraud.policy_update', 'settings', 'fraud_engine', null, $policyKeys, 'Updated Enterprise Fraud Engine policy & thresholds');
        flash('success', 'Fraud Engine policy & module settings saved.');
    } elseif ($action === 'add_rule') {
        $name      = trim($_POST['name'] ?? '');
        $scopeType = in_array($_POST['scope_type'] ?? '', ['global', 'affiliate', 'offer', 'asn'], true) ? $_POST['scope_type'] : 'global';
        $scopeId   = in_array($scopeType, ['affiliate', 'offer'], true) ? ((int)($_POST['scope_id'] ?? 0) ?: null) : null;
        $scopeVal  = $scopeType === 'asn' ? strtoupper(trim((string)($_POST['scope_value'] ?? ''))) : null;
        $ruleType  = in_array($_POST['rule_type'] ?? '', ['block', 'allow', 'restrict', 'threshold_override'], true) ? $_POST['rule_type'] : 'block';
        $minScore  = max(0, min(100, (int)($_POST['min_score'] ?? 70)));
        $multiSig  = !empty($_POST['require_multi_signal']) ? 1 : 0;
        $banMins   = trim($_POST['block_duration_minutes'] ?? '') !== '' ? max(5, (int)$_POST['block_duration_minutes']) : null;
        $priority  = max(1, min(999, (int)($_POST['priority'] ?? 100)));
        $reason    = trim($_POST['reason'] ?? '');

        if ($name !== '') {
            $db->prepare("INSERT INTO fraud_rules (name, scope_type, scope_id, scope_value, rule_type, min_score, require_multi_signal, block_duration_minutes, priority, status, reason, created_by) VALUES (?,?,?,?,?,?,?,?,?,'active',?,?)")
               ->execute([$name, $scopeType, $scopeId, $scopeVal, $ruleType, $minScore, $multiSig, $banMins, $priority, $reason, $user['id']]);
            $rid = (int)$db->lastInsertId();
            managerAuditLog($user, 'fraud.rule_create', 'fraud_rule', $rid, null, ['name' => $name, 'scope' => $scopeType, 'type' => $ruleType, 'min_score' => $minScore], $reason);
            flash('success', "Fraud rule '{$name}' created.");
        }
    } elseif ($action === 'toggle_rule') {
        $rid = (int)($_POST['id'] ?? 0);
        if ($rid > 0) {
            $db->prepare("UPDATE fraud_rules SET status=CASE WHEN status='active' THEN 'disabled' ELSE 'active' END WHERE id=?")->execute([$rid]);
            managerAuditLog($user, 'fraud.rule_toggle', 'fraud_rule', $rid, null, null, 'Toggled fraud rule status');
            flash('success', 'Rule status updated.');
        }
    } elseif ($action === 'delete_rule') {
        $rid = (int)($_POST['id'] ?? 0);
        if ($rid > 0) {
            $db->prepare("DELETE FROM fraud_rules WHERE id=?")->execute([$rid]);
            managerAuditLog($user, 'fraud.rule_delete', 'fraud_rule', $rid, null, null, 'Deleted fraud rule');
            flash('success', 'Rule deleted.');
        }
    } elseif ($action === 'add_intel') {
        $indType = in_array($_POST['indicator_type'] ?? '', ['malicious_ip', 'tor_exit', 'asn', 'ip'], true) ? $_POST['indicator_type'] : 'malicious_ip';
        $indVal  = trim($_POST['indicator_value'] ?? '');
        $cat     = trim($_POST['category'] ?? 'malicious');
        $conf    = max(10, min(100, (int)($_POST['confidence'] ?? 90)));
        if ($indType === 'asn') $indVal = strtoupper($indVal);
        if ($indVal !== '') {
            $db->prepare("INSERT INTO fraud_threat_intel (indicator_type, indicator_value, category, confidence, source, status) VALUES (?,?,?,?,'admin_manual','active') ON DUPLICATE KEY UPDATE confidence=VALUES(confidence), status='active'")
               ->execute([$indType, $indVal, $cat, $conf]);
            managerAuditLog($user, 'fraud.intel_add', 'fraud_threat_intel', $indVal, null, ['type' => $indType, 'confidence' => $conf], 'Added threat intel indicator');
            flash('success', "Threat indicator {$indVal} added.");
        }
    } elseif ($action === 'delete_intel') {
        $tid = (int)($_POST['id'] ?? 0);
        if ($tid > 0) {
            $db->prepare("DELETE FROM fraud_threat_intel WHERE id=?")->execute([$tid]);
            flash('success', 'Threat indicator removed.');
        }
    }
    redirect('/admin/fraud?tab=' . $retTab . '&from=' . urlencode($dateFrom) . '&to=' . urlencode($dateTo));
}

// ── Real-Time KPI Summary (100% actual recorded fraud_events & ip_bans) ─────
$kpi = [
    'total_analyzed' => 0, 'fraud_detected' => 0, 'bots' => 0, 'vpns' => 0,
    'proxies' => 0, 'datacenters' => 0, 'blocked_events' => 0, 'blocked_ips' => 0,
    'suspicious_affs' => 0, 'fraud_rate' => 0.0, 'quality_pct' => 100.0, 'avg_latency' => 0.0,
];
try {
    $ks = $db->prepare("SELECT
        COUNT(*) AS total_analyzed,
        SUM(CASE WHEN risk_score >= 60 OR action_taken IN ('restrict','block') THEN 1 ELSE 0 END) AS fraud_detected,
        SUM(is_bot) AS bots,
        SUM(is_vpn) AS vpns,
        SUM(is_proxy) AS proxies,
        SUM(is_datacenter) AS datacenters,
        SUM(CASE WHEN action_taken='block' THEN 1 ELSE 0 END) AS blocked_events,
        COALESCE(AVG(latency_ms),0) AS avg_latency
        FROM fraud_events
        WHERE DATE(created_at) BETWEEN ? AND ?");
    $ks->execute([$dateFrom, $dateTo]);
    $kr = $ks->fetch() ?: [];
    $kpi['total_analyzed'] = (int)($kr['total_analyzed'] ?? 0);
    $kpi['fraud_detected'] = (int)($kr['fraud_detected'] ?? 0);
    $kpi['bots']           = (int)($kr['bots'] ?? 0);
    $kpi['vpns']           = (int)($kr['vpns'] ?? 0);
    $kpi['proxies']        = (int)($kr['proxies'] ?? 0);
    $kpi['datacenters']    = (int)($kr['datacenters'] ?? 0);
    $kpi['blocked_events'] = (int)($kr['blocked_events'] ?? 0);
    $kpi['avg_latency']    = round((float)($kr['avg_latency'] ?? 0), 2);

    if ($kpi['total_analyzed'] > 0) {
        $kpi['fraud_rate']  = round($kpi['fraud_detected'] / $kpi['total_analyzed'] * 100, 2);
        $kpi['quality_pct'] = round(max(0.0, 100.0 - $kpi['fraud_rate']), 2);
    }

    $kpi['blocked_ips'] = (int)$db->query("SELECT COUNT(*) FROM ip_bans WHERE expires_at IS NULL OR expires_at > NOW()")->fetchColumn();

    $sa = $db->prepare("SELECT COUNT(*) FROM (
        SELECT affiliate_id FROM fraud_events
        WHERE affiliate_id IS NOT NULL AND DATE(created_at) BETWEEN ? AND ?
        GROUP BY affiliate_id
        HAVING AVG(risk_score) >= 40 OR SUM(CASE WHEN risk_score >= 60 THEN 1 ELSE 0 END) >= 5
    ) t");
    $sa->execute([$dateFrom, $dateTo]);
    $kpi['suspicious_affs'] = (int)$sa->fetchColumn();
} catch (Throwable $e) {}

// On-demand IP Inspector
$inspectIp    = trim($_GET['inspect_ip'] ?? '');
$inspectRes   = ($inspectIp !== '' && filter_var($inspectIp, FILTER_VALIDATE_IP)) ? $engine->inspectIp($inspectIp) : null;
$redisActive  = FraudCache::isRedisActive();

// Tab-specific queries
$events = [];
$ipIntelRows = [];
$threatIntelRows = [];
$affAnalysis = [];
$fraudRules = [];

$tierFilter   = $_GET['tier'] ?? '';
$actionFilter = $_GET['act'] ?? '';
$ipSearch     = trim($_GET['ip'] ?? '');
$affFilter    = (int)($_GET['affiliate_id'] ?? 0);

if ($tab === 'events') {
    $ew = ["DATE(fe.created_at) BETWEEN ? AND ?"];
    $ep = [$dateFrom, $dateTo];
    if (in_array($tierFilter, ['trusted','low_risk','suspicious','high_risk','critical'], true)) { $ew[] = "fe.risk_tier=?"; $ep[] = $tierFilter; }
    if (in_array($actionFilter, ['allow','flag','restrict','block'], true)) { $ew[] = "fe.action_taken=?"; $ep[] = $actionFilter; }
    if ($ipSearch !== '') { $ew[] = "(fe.ip LIKE ? OR fe.click_id LIKE ? OR fe.asn LIKE ?)"; $lk = "%{$ipSearch}%"; array_push($ep, $lk, $lk, $lk); }
    if ($affFilter > 0)   { $ew[] = "fe.affiliate_id=?"; $ep[] = $affFilter; }
    $st = $db->prepare("SELECT fe.*, u.username AS aff_name, o.name AS offer_name
        FROM fraud_events fe
        LEFT JOIN users u ON u.id = fe.affiliate_id
        LEFT JOIN offers o ON o.id = fe.offer_id
        WHERE " . implode(' AND ', $ew) . "
        ORDER BY fe.id DESC LIMIT 150");
    $st->execute($ep);
    $events = $st->fetchAll();
} elseif ($tab === 'ip-intel') {
    $ipIntelRows = $db->query("SELECT * FROM fraud_ip_intelligence_cache ORDER BY updated_at DESC LIMIT 100")->fetchAll();
    $threatIntelRows = $db->query("SELECT * FROM fraud_threat_intel ORDER BY id DESC LIMIT 100")->fetchAll();
} elseif ($tab === 'affiliates') {
    $st = $db->prepare("SELECT fe.affiliate_id, u.username AS aff_name, u.status AS aff_status,
        COUNT(*) AS total_clicks,
        ROUND(AVG(fe.risk_score), 1) AS avg_score,
        SUM(fe.is_bot) AS bots,
        SUM(fe.is_vpn) AS vpns,
        SUM(fe.is_proxy) AS proxies,
        SUM(fe.is_datacenter) AS datacenters,
        SUM(CASE WHEN fe.action_taken='block' THEN 1 ELSE 0 END) AS blocked_clicks,
        SUM(CASE WHEN fe.risk_score >= 60 THEN 1 ELSE 0 END) AS high_risk_clicks
        FROM fraud_events fe
        JOIN users u ON u.id = fe.affiliate_id
        WHERE DATE(fe.created_at) BETWEEN ? AND ?
        GROUP BY fe.affiliate_id
        ORDER BY avg_score DESC, high_risk_clicks DESC LIMIT 100");
    $st->execute([$dateFrom, $dateTo]);
    $affAnalysis = $st->fetchAll();
} elseif ($tab === 'rules') {
    $fraudRules = $db->query("SELECT * FROM fraud_rules ORDER BY priority ASC, id DESC")->fetchAll();
}

$allAffOpts = $db->query("SELECT id, username FROM users WHERE role='affiliate' ORDER BY username")->fetchAll();
$allOfferOpts = $db->query("SELECT id, name FROM offers WHERE status='active' ORDER BY name")->fetchAll();

$tierColors = ['trusted' => 'active', 'low_risk' => 'info', 'suspicious' => 'pending', 'high_risk' => 'warning', 'critical' => 'danger'];
$actColors  = ['allow' => 'active', 'flag' => 'pending', 'restrict' => 'warning', 'block' => 'danger'];
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Advanced Fraud Detection &amp; Prevention Engine</h1>
    <p>Real-time IP intelligence, bot detection, behavioral analysis, weighted risk scoring &amp; automated blocking.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <span class="badge badge-<?= setting('fraud_enabled', '1') === '1' ? 'active' : 'danger' ?>">Engine: <?= setting('fraud_enabled', '1') === '1' ? 'ACTIVE' : 'DISABLED' ?></span>
    <span class="badge badge-<?= $redisActive ? 'active' : 'info' ?>">Cache: <?= $redisActive ? 'Redis + DB' : 'Memory + DB' ?></span>
    <span class="badge badge-purple">Avg Latency: <?= $kpi['avg_latency'] ?> ms</span>
    <button class="btn btn-danger btn-sm" data-modal="banIpModal">+ Ban IP</button>
  </div>
</div>

<!-- Date Range Bar -->
<form method="GET" class="filter-bar" style="margin-bottom:16px">
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:155px">
  <input type="date" name="to" class="form-control" value="<?= e($dateTo) ?>" style="width:155px">
  <button type="submit" class="btn btn-primary btn-sm">Apply Date Range</button>
</form>

<!-- 10 Enterprise KPI Cards -->
<div class="stats-grid" style="grid-template-columns:repeat(5,1fr);margin-bottom:16px">
  <div class="stat-card"><div class="stat-value" style="color:var(--cyan)"><?= number_format($kpi['total_analyzed']) ?></div><div class="stat-label">Clicks Analyzed</div></div>
  <div class="stat-card"><div class="stat-value" style="color:var(--red)"><?= number_format($kpi['fraud_detected']) ?></div><div class="stat-label">Fraud Detected</div></div>
  <div class="stat-card"><div class="stat-value" style="color:var(--red)"><?= number_format($kpi['bots']) ?></div><div class="stat-label">Bots Detected</div></div>
  <div class="stat-card"><div class="stat-value" style="color:var(--yellow)"><?= number_format($kpi['vpns']) ?></div><div class="stat-label">VPN Connections</div></div>
  <div class="stat-card"><div class="stat-value" style="color:var(--yellow)"><?= number_format($kpi['proxies']) ?></div><div class="stat-label">Proxy Connections</div></div>
</div>
<div class="stats-grid" style="grid-template-columns:repeat(5,1fr);margin-bottom:20px">
  <div class="stat-card"><div class="stat-value" style="color:var(--purple-light)"><?= number_format($kpi['datacenters']) ?></div><div class="stat-label">Datacenter Traffic</div></div>
  <div class="stat-card"><div class="stat-value" style="color:var(--red)"><?= number_format($kpi['blocked_ips']) ?></div><div class="stat-label">Blocked IPs (Active)</div></div>
  <div class="stat-card"><div class="stat-value" style="color:var(--yellow)"><?= number_format($kpi['suspicious_affs']) ?></div><div class="stat-label">Suspicious Affiliates</div></div>
  <div class="stat-card"><div class="stat-value" style="color:<?= $kpi['fraud_rate'] >= 20 ? 'var(--red)' : 'var(--yellow)' ?>"><?= $kpi['fraud_rate'] ?>%</div><div class="stat-label">Fraud Detection Rate</div></div>
  <div class="stat-card"><div class="stat-value" style="color:var(--green)"><?= $kpi['quality_pct'] ?>%</div><div class="stat-label">Traffic Quality</div></div>
</div>

<!-- Tabs -->
<div class="tabs" style="margin-bottom:18px">
  <a href="?tab=events&from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>" class="tab-btn <?= $tab === 'events' ? 'active' : '' ?>">Live Fraud Event Logs</a>
  <a href="?tab=ip-intel&from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>" class="tab-btn <?= $tab === 'ip-intel' ? 'active' : '' ?>">IP &amp; Threat Intelligence</a>
  <a href="?tab=affiliates&from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>" class="tab-btn <?= $tab === 'affiliates' ? 'active' : '' ?>">Affiliate Fraud Analysis</a>
  <a href="?tab=rules&from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>" class="tab-btn <?= $tab === 'rules' ? 'active' : '' ?>">Rules &amp; Policy Management</a>
</div>

<?php if ($tab === 'events'): ?>
<!-- Event Filters -->
<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 16px">
    <form method="GET" class="filter-bar" style="margin:0;padding:0">
      <input type="hidden" name="tab" value="events">
      <input type="hidden" name="from" value="<?= e($dateFrom) ?>">
      <input type="hidden" name="to" value="<?= e($dateTo) ?>">
      <input type="text" name="ip" class="form-control mono" placeholder="IP, Click ID, or ASN..." value="<?= e($ipSearch) ?>" style="width:190px">
      <select name="tier" class="form-select" style="width:150px">
        <option value="">All Risk Tiers</option>
        <?php foreach (['critical'=>'Critical (80-100)','high_risk'=>'High Risk (60-79)','suspicious'=>'Suspicious (40-59)','low_risk'=>'Low Risk (20-39)','trusted'=>'Trusted (0-19)'] as $tk => $tl): ?>
        <option value="<?= $tk ?>" <?= $tierFilter === $tk ? 'selected' : '' ?>><?= $tl ?></option>
        <?php endforeach; ?>
      </select>
      <select name="act" class="form-select" style="width:140px">
        <option value="">All Actions</option>
        <?php foreach (['block'=>'Blocked','restrict'=>'Restricted','flag'=>'Flagged','allow'=>'Allowed'] as $ak => $al): ?>
        <option value="<?= $ak ?>" <?= $actionFilter === $ak ? 'selected' : '' ?>><?= $al ?></option>
        <?php endforeach; ?>
      </select>
      <select name="affiliate_id" class="form-select" style="width:170px">
        <option value="">All Affiliates</option>
        <?php foreach ($allAffOpts as $ao): ?>
        <option value="<?= (int)$ao['id'] ?>" <?= $affFilter === (int)$ao['id'] ? 'selected' : '' ?>><?= e($ao['username']) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/admin/fraud?tab=events&from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th>Time / Click ID</th>
          <th>Affiliate / Offer</th>
          <th>IP / Geo / ASN</th>
          <th>Device &amp; Browser</th>
          <th>Risk Score</th>
          <th>Detection Signals</th>
          <th>Action</th>
          <th>Quick Control</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($events as $ev):
          $sigs = json_decode((string)$ev['signals_json'], true) ?: [];
        ?>
        <tr>
          <td>
            <div style="font-size:12px"><?= date('M j, H:i:s', strtotime($ev['created_at'])) ?></div>
            <div class="mono text-muted" style="font-size:10px"><?= e($ev['click_id'] ? substr($ev['click_id'], 0, 14) . '…' : '(blocked pre-click)') ?></div>
            <div style="font-size:10px;color:var(--text-muted)"><?= number_format((float)$ev['latency_ms'], 1) ?> ms</div>
          </td>
          <td>
            <div class="cell-primary"><?= e($ev['aff_name'] ?: ($ev['affiliate_id'] ? '#' . $ev['affiliate_id'] : '—')) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($ev['offer_name'] ?: ($ev['offer_id'] ? 'Offer #' . $ev['offer_id'] : '—')) ?></div>
          </td>
          <td>
            <div class="mono fw-600"><?= e($ev['ip']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e(($ev['country'] ?: '—') . ($ev['asn'] ? ' · ' . $ev['asn'] : '')) ?></div>
            <?php if (!empty($ev['isp'])): ?><div style="font-size:10px;color:var(--text-muted);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($ev['isp']) ?></div><?php endif; ?>
          </td>
          <td style="font-size:12px">
            <div><?= e(($ev['device'] ?: '—') . ' · ' . ($ev['os'] ?: '—')) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($ev['browser'] ?: '—') ?></div>
          </td>
          <td>
            <div class="mono fw-600" style="font-size:14px"><?= (int)$ev['risk_score'] ?>/100</div>
            <span class="badge badge-<?= $tierColors[$ev['risk_tier']] ?? 'info' ?>" style="font-size:10px"><?= e($ev['risk_tier']) ?></span>
          </td>
          <td style="max-width:220px">
            <?php if (!empty($sigs)): ?>
            <div style="display:flex;flex-wrap:wrap;gap:3px">
              <?php foreach (array_slice($sigs, 0, 5) as $sg): ?>
              <span class="badge badge-warning" style="font-size:9px"><?= e($sg) ?></span>
              <?php endforeach; ?>
            </div>
            <?php else: ?><span class="text-muted" style="font-size:11px">Clean</span><?php endif; ?>
          </td>
          <td><span class="badge badge-<?= $actColors[$ev['action_taken']] ?? 'info' ?>"><?= e(strtoupper($ev['action_taken'])) ?></span></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <a href="/admin/fraud?tab=ip-intel&inspect_ip=<?= urlencode($ev['ip']) ?>" class="btn btn-secondary btn-xs">Inspect</a>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="ret_tab" value="events"><input type="hidden" name="action" value="ban_ip"><input type="hidden" name="ip" value="<?= e($ev['ip']) ?>"><input type="hidden" name="duration" value="24h"><input type="hidden" name="reason" value="Manual 24h block from Fraud Event #<?= (int)$ev['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Ban <?= e($ev['ip']) ?> for 24 hours?">Ban 24h</button></form>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="ret_tab" value="events"><input type="hidden" name="action" value="allowlist_ip"><input type="hidden" name="ip" value="<?= e($ev['ip']) ?>"><button class="btn btn-success btn-xs" data-confirm="Allowlist <?= e($ev['ip']) ?>?">Allow</button></form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($events)): ?>
        <tr><td colspan="8"><div class="empty-state" style="padding:36px"><p>No fraud evaluation events recorded in this date range yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'ip-intel'): ?>
<!-- On-Demand IP Intelligence Inspector -->
<div class="card" style="margin-bottom:18px;border-left:3px solid var(--cyan)">
  <div class="card-header"><span class="card-title">Live IP Intelligence Inspector</span></div>
  <div class="card-body">
    <form method="GET" class="filter-bar" style="margin:0 0 14px 0;padding:0">
      <input type="hidden" name="tab" value="ip-intel">
      <input type="text" name="inspect_ip" class="form-control mono" placeholder="Enter any IPv4/IPv6 address (e.g. 185.220.101.1)" value="<?= e($inspectIp) ?>" style="max-width:320px" required>
      <button type="submit" class="btn btn-primary btn-sm">Analyze IP</button>
    </form>
    <?php if ($inspectRes): ?>
    <div class="stats-grid" style="grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:12px">
      <div style="background:var(--bg-secondary);padding:10px;border-radius:8px"><div style="font-size:11px;color:var(--text-muted)">Country / ASN</div><div class="fw-600"><?= e(($inspectRes['country'] ?: '—') . ' · ' . ($inspectRes['asn'] ?: '—')) ?></div></div>
      <div style="background:var(--bg-secondary);padding:10px;border-radius:8px"><div style="font-size:11px;color:var(--text-muted)">ISP / Org</div><div class="fw-600"><?= e($inspectRes['isp'] ?: $inspectRes['asn_org'] ?: '—') ?></div></div>
      <div style="background:var(--bg-secondary);padding:10px;border-radius:8px"><div style="font-size:11px;color:var(--text-muted)">Flags</div><div>
        <?= !empty($inspectRes['is_vpn']) ? '<span class="badge badge-warning">VPN</span> ' : '' ?>
        <?= !empty($inspectRes['is_proxy']) ? '<span class="badge badge-warning">Proxy</span> ' : '' ?>
        <?= !empty($inspectRes['is_tor']) ? '<span class="badge badge-danger">Tor</span> ' : '' ?>
        <?= !empty($inspectRes['is_datacenter']) ? '<span class="badge badge-info">Datacenter</span> ' : '' ?>
        <?= !empty($inspectRes['is_malicious']) ? '<span class="badge badge-danger">Malicious</span>' : '' ?>
        <?= empty($inspectRes['signals']) ? '<span class="badge badge-active">Clean Residential/ISP</span>' : '' ?>
      </div></div>
      <div style="background:var(--bg-secondary);padding:10px;border-radius:8px"><div style="font-size:11px;color:var(--text-muted)">Reputation Risk</div><div class="mono fw-600"><?= (int)($inspectRes['reputation_score'] ?? 0) ?>/100 (<?= e($inspectRes['provider'] ?? 'local') ?>)</div></div>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="grid-2">
  <div class="card">
    <div class="card-header"><span class="card-title">Cached IP Intelligence (<?= count($ipIntelRows) ?>)</span></div>
    <div class="table-wrapper" style="max-height:420px;overflow-y:auto">
      <table class="data-table">
        <thead><tr><th>IP</th><th>Country / ASN</th><th>Flags</th><th>Risk</th></tr></thead>
        <tbody>
          <?php foreach ($ipIntelRows as $ir): ?>
          <tr>
            <td class="mono"><?= e($ir['ip']) ?></td>
            <td style="font-size:12px"><?= e(($ir['country'] ?: '—') . ($ir['asn'] ? ' · ' . $ir['asn'] : '')) ?><div style="font-size:10px;color:var(--text-muted)"><?= e($ir['isp'] ?: '—') ?></div></td>
            <td>
              <?php if ($ir['is_malicious']): ?><span class="badge badge-danger" style="font-size:9px">MAL</span><?php endif; ?>
              <?php if ($ir['is_tor']): ?><span class="badge badge-danger" style="font-size:9px">TOR</span><?php endif; ?>
              <?php if ($ir['is_vpn']): ?><span class="badge badge-warning" style="font-size:9px">VPN</span><?php endif; ?>
              <?php if ($ir['is_proxy']): ?><span class="badge badge-warning" style="font-size:9px">PROXY</span><?php endif; ?>
              <?php if ($ir['is_datacenter']): ?><span class="badge badge-info" style="font-size:9px">DC</span><?php endif; ?>
            </td>
            <td class="mono"><?= (int)$ir['reputation_score'] ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($ipIntelRows)): ?><tr><td colspan="4"><div class="empty-state" style="padding:24px"><p>No cached IP profiles yet.</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><span class="card-title">Threat Intelligence Indicators (<?= count($threatIntelRows) ?>)</span><button class="btn btn-primary btn-xs" data-modal="addIntelModal">+ Add Indicator</button></div>
    <div class="table-wrapper" style="max-height:420px;overflow-y:auto">
      <table class="data-table">
        <thead><tr><th>Type</th><th>Indicator</th><th>Conf</th><th>Source</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($threatIntelRows as $ti): ?>
          <tr>
            <td><span class="badge badge-danger" style="font-size:10px"><?= e($ti['indicator_type']) ?></span></td>
            <td class="mono"><?= e($ti['indicator_value']) ?></td>
            <td class="mono"><?= (int)$ti['confidence'] ?>%</td>
            <td style="font-size:11px;color:var(--text-muted)"><?= e($ti['source']) ?></td>
            <td><form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="ret_tab" value="ip-intel"><input type="hidden" name="action" value="delete_intel"><input type="hidden" name="id" value="<?= (int)$ti['id'] ?>"><button class="btn btn-danger btn-xs">Del</button></form></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($threatIntelRows)): ?><tr><td colspan="5"><div class="empty-state" style="padding:24px"><p>No manual or synced threat indicators yet. Run <code>cron/update_fraud_intel.php</code> or add one above.</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php elseif ($tab === 'affiliates'): ?>
<div class="card">
  <div class="card-header"><span class="card-title">Affiliate-Wise Traffic Quality &amp; Fraud Analysis</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Affiliate</th><th>Clicks Analyzed</th><th>Avg Risk</th><th>Quality %</th><th>Bots</th><th>VPNs</th><th>Proxies</th><th>Datacenter</th><th>Blocked</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($affAnalysis as $aa):
          $tot = max(1, (int)$aa['total_clicks']);
          $qual = round(max(0, 100 - ((int)$aa['high_risk_clicks'] / $tot * 100)), 1);
          $avgS = (float)$aa['avg_score'];
        ?>
        <tr>
          <td class="cell-primary"><?= e($aa['aff_name']) ?> <span class="badge badge-<?= e($aa['aff_status']) ?>" style="font-size:9px"><?= e($aa['aff_status']) ?></span></td>
          <td><?= number_format((int)$aa['total_clicks']) ?></td>
          <td class="mono fw-600" style="color:<?= $avgS >= 60 ? 'var(--red)' : ($avgS >= 40 ? 'var(--yellow)' : 'var(--green)') ?>"><?= $avgS ?>/100</td>
          <td class="fw-600" style="color:<?= $qual >= 85 ? 'var(--green)' : ($qual >= 60 ? 'var(--yellow)' : 'var(--red)') ?>"><?= $qual ?>%</td>
          <td><?= number_format((int)$aa['bots']) ?></td>
          <td><?= number_format((int)$aa['vpns']) ?></td>
          <td><?= number_format((int)$aa['proxies']) ?></td>
          <td><?= number_format((int)$aa['datacenters']) ?></td>
          <td class="text-danger fw-600"><?= number_format((int)$aa['blocked_clicks']) ?></td>
          <td>
            <a href="/admin/fraud?tab=events&affiliate_id=<?= (int)$aa['affiliate_id'] ?>&from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>" class="btn btn-secondary btn-xs">View Events</a>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($affAnalysis)): ?><tr><td colspan="10"><div class="empty-state" style="padding:32px"><p>No affiliate fraud telemetry in this period.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'rules'): ?>
<!-- Engine Policy Configuration -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Global Fraud Engine Policy &amp; Thresholds</span></div>
  <div class="card-body">
    <form method="POST" data-loading>
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="ret_tab" value="rules">
      <input type="hidden" name="action" value="save_policy">

      <div class="stats-grid" style="grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px">
        <label class="form-check"><input type="checkbox" name="fraud_enabled" value="1" <?= setting('fraud_enabled', '1') === '1' ? 'checked' : '' ?>><div class="form-check-indicator"></div><span class="form-check-label">Master Engine Enabled</span></label>
        <label class="form-check"><input type="checkbox" name="score_only_mode" value="1" <?= setting('score_only_mode', '0') === '1' ? 'checked' : '' ?>><div class="form-check-indicator"></div><span class="form-check-label">Score-Only Monitor Mode</span></label>
        <label class="form-check"><input type="checkbox" name="fraud_require_multi_signal" value="1" <?= setting('fraud_require_multi_signal', '1') === '1' ? 'checked' : '' ?>><div class="form-check-indicator"></div><span class="form-check-label">Require Multi-Signal to Block</span></label>
        <label class="form-check"><input type="checkbox" name="fraud_auto_temp_ban" value="1" <?= setting('fraud_auto_temp_ban', '1') === '1' ? 'checked' : '' ?>><div class="form-check-indicator"></div><span class="form-check-label">Auto Temp-Ban Critical IPs (&ge;85)</span></label>
        <label class="form-check"><input type="checkbox" name="fraud_mod_ip_intel" value="1" <?= setting('fraud_mod_ip_intel', '1') === '1' ? 'checked' : '' ?>><div class="form-check-indicator"></div><span class="form-check-label">Module: IP Intelligence</span></label>
        <label class="form-check"><input type="checkbox" name="fraud_mod_bot" value="1" <?= setting('fraud_mod_bot', '1') === '1' ? 'checked' : '' ?>><div class="form-check-indicator"></div><span class="form-check-label">Module: Bot Detection</span></label>
        <label class="form-check"><input type="checkbox" name="fraud_mod_behavioral" value="1" <?= setting('fraud_mod_behavioral', '1') === '1' ? 'checked' : '' ?>><div class="form-check-indicator"></div><span class="form-check-label">Module: Behavioral Engine</span></label>
        <label class="form-check"><input type="checkbox" name="fraud_external_intel_enabled" value="1" <?= setting('fraud_external_intel_enabled', '1') === '1' ? 'checked' : '' ?>><div class="form-check-indicator"></div><span class="form-check-label">Cached External Intel APIs</span></label>
      </div>

      <div class="form-row">
        <div class="form-group"><label>Flag Threshold (Suspicious)</label><input type="number" name="fraud_flag_threshold" class="form-control" value="<?= (int)setting('fraud_flag_threshold', '40') ?>" min="10" max="90"></div>
        <div class="form-group"><label>Restrict Threshold (High Risk)</label><input type="number" name="fraud_restrict_threshold" class="form-control" value="<?= (int)setting('fraud_restrict_threshold', '60') ?>" min="20" max="95"></div>
        <div class="form-group"><label>Block Threshold (Critical)</label><input type="number" name="fraud_block_threshold" class="form-control" value="<?= (int)setting('fraud_block_threshold', '80') ?>" min="40" max="100"></div>
        <div class="form-group"><label>High-Risk Action (60–79)</label><select name="fraud_high_risk_action" class="form-select"><option value="restrict" <?= setting('fraud_high_risk_action', 'restrict') === 'restrict' ? 'selected' : '' ?>>Restrict &amp; Monitor</option><option value="block" <?= setting('fraud_high_risk_action', 'restrict') === 'block' ? 'selected' : '' ?>>Block (Multi-Signal)</option></select></div>
      </div>

      <div class="form-row">
        <div class="form-group"><label>Burst Limit (Clicks / 60s / IP)</label><input type="number" name="fraud_burst_per_min" class="form-control" value="<?= (int)setting('fraud_burst_per_min', '8') ?>"></div>
        <div class="form-group"><label>Repeat IP Limit (Clicks / 5m)</label><input type="number" name="fraud_repeat_ip_5min" class="form-control" value="<?= (int)setting('fraud_repeat_ip_5min', '15') ?>"></div>
        <div class="form-group"><label>Auto Temp-Ban Duration (mins)</label><input type="number" name="fraud_temp_ban_minutes" class="form-control" value="<?= (int)setting('fraud_temp_ban_minutes', '60') ?>"></div>
        <div class="form-group"><label>Event Retention (Days)</label><input type="number" name="fraud_event_retention_days" class="form-control" value="<?= (int)setting('fraud_event_retention_days', '90') ?>"></div>
      </div>

      <div class="form-row">
        <div class="form-group"><label>Redis Cache Host <small style="color:var(--text-muted)">(optional, e.g. 127.0.0.1)</small></label><input type="text" name="fraud_redis_host" class="form-control mono" value="<?= e(setting('fraud_redis_host', '')) ?>" placeholder="127.0.0.1"></div>
        <div class="form-group"><label>Redis Port</label><input type="number" name="fraud_redis_port" class="form-control mono" value="<?= (int)setting('fraud_redis_port', '6379') ?>"></div>
        <div class="form-group"><label>AbuseIPDB API Key <small style="color:var(--text-muted)">(optional)</small></label><input type="password" name="abuseipdb_key" class="form-control" value="<?= e(setting('abuseipdb_key', '')) ?>"></div>
      </div>

      <button type="submit" class="btn btn-primary">Save Engine Policy</button>
    </form>
  </div>
</div>

<!-- Scoped Fraud Rules -->
<div class="card">
  <div class="card-header">
    <span class="card-title">Scoped Fraud Rules (Global / Affiliate / Offer / ASN)</span>
    <button class="btn btn-primary btn-sm" data-modal="addRuleModal">+ Add Rule</button>
  </div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Priority</th><th>Name</th><th>Scope</th><th>Action</th><th>Min Score</th><th>Multi-Signal</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($fraudRules as $r): ?>
        <tr>
          <td class="mono"><?= (int)$r['priority'] ?></td>
          <td class="cell-primary"><?= e($r['name']) ?><div style="font-size:11px;color:var(--text-muted)"><?= e($r['reason'] ?: '') ?></div></td>
          <td><span class="badge badge-purple"><?= e($r['scope_type']) ?></span> <?= e($r['scope_id'] ? '#' . $r['scope_id'] : ($r['scope_value'] ?: 'All')) ?></td>
          <td><span class="badge badge-<?= $actColors[$r['rule_type']] ?? 'info' ?>"><?= e($r['rule_type']) ?></span></td>
          <td class="mono">&ge; <?= (int)$r['min_score'] ?></td>
          <td><?= !empty($r['require_multi_signal']) ? 'Yes' : 'No' ?></td>
          <td><span class="badge badge-<?= e($r['status']) ?>"><?= e($r['status']) ?></span></td>
          <td>
            <div style="display:flex;gap:4px">
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="ret_tab" value="rules"><input type="hidden" name="action" value="toggle_rule"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-secondary btn-xs">Toggle</button></form>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="ret_tab" value="rules"><input type="hidden" name="action" value="delete_rule"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Delete this rule?">Del</button></form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($fraudRules)): ?><tr><td colspan="8"><div class="empty-state" style="padding:24px"><p>No custom scoped rules defined yet. Global tier policy applies automatically.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- Ban IP Modal -->
<div class="modal-overlay" id="banIpModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Ban IP Address</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="ret_tab" value="<?= e($tab) ?>">
        <input type="hidden" name="action" value="ban_ip">
        <div class="form-group"><label>IP Address *</label><input type="text" name="ip" class="form-control mono" placeholder="e.g. 192.0.2.10" required></div>
        <div class="form-group"><label>Duration</label><select name="duration" class="form-select"><option value="60m">Temporary — 1 Hour</option><option value="24h">Temporary — 24 Hours</option><option value="7d">Temporary — 7 Days</option><option value="perm">Permanent Block</option></select></div>
        <div class="form-group"><label>Reason</label><input type="text" name="reason" class="form-control" value="Confirmed malicious traffic"></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-danger">Ban IP</button></div>
      </form>
    </div>
  </div>
</div>

<!-- Add Threat Intel Modal -->
<div class="modal-overlay" id="addIntelModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Add Threat Intelligence Indicator</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="ret_tab" value="ip-intel">
        <input type="hidden" name="action" value="add_intel">
        <div class="form-group"><label>Indicator Type</label><select name="indicator_type" class="form-select"><option value="malicious_ip">Malicious IP</option><option value="tor_exit">Tor Exit Node IP</option><option value="asn">Suspicious ASN (e.g. AS14061)</option></select></div>
        <div class="form-group"><label>Value *</label><input type="text" name="indicator_value" class="form-control mono" placeholder="IP address or AS12345" required></div>
        <div class="form-row">
          <div class="form-group"><label>Category</label><input type="text" name="category" class="form-control" value="malicious"></div>
          <div class="form-group"><label>Confidence %</label><input type="number" name="confidence" class="form-control" value="90" min="10" max="100"></div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-primary">Add Indicator</button></div>
      </form>
    </div>
  </div>
</div>

<!-- Add Fraud Rule Modal -->
<div class="modal-overlay" id="addRuleModal">
  <div class="modal modal-lg">
    <div class="modal-header"><h3 class="modal-title">Create Scoped Fraud Rule</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="ret_tab" value="rules">
        <input type="hidden" name="action" value="add_rule">
        <div class="form-row">
          <div class="form-group"><label>Rule Name *</label><input type="text" name="name" class="form-control" placeholder="e.g. Strict Block on Offer #12" required></div>
          <div class="form-group"><label>Priority <small style="color:var(--text-muted)">(lower runs first)</small></label><input type="number" name="priority" class="form-control" value="100"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Scope</label><select name="scope_type" class="form-select"><option value="global">Global</option><option value="affiliate">Affiliate ID</option><option value="offer">Offer ID</option><option value="asn">ASN Code</option></select></div>
          <div class="form-group"><label>Affiliate / Offer ID</label><input type="number" name="scope_id" class="form-control" placeholder="Numeric ID (if Affiliate/Offer)"></div>
          <div class="form-group"><label>ASN Value</label><input type="text" name="scope_value" class="form-control mono" placeholder="e.g. AS14061"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Rule Action</label><select name="rule_type" class="form-select"><option value="block">Block Traffic</option><option value="restrict">Restrict / Flag</option><option value="allow">Allow (Bypass)</option><option value="threshold_override">Threshold Override</option></select></div>
          <div class="form-group"><label>Min Risk Score</label><input type="number" name="min_score" class="form-control" value="70" min="0" max="100"></div>
          <div class="form-group"><label>Temp Ban Mins <small style="color:var(--text-muted)">(optional)</small></label><input type="number" name="block_duration_minutes" class="form-control" placeholder="e.g. 60"></div>
        </div>
        <div class="form-group"><label>Reason</label><input type="text" name="reason" class="form-control" placeholder="Why this rule exists..."></div>
        <label class="form-check"><input type="checkbox" name="require_multi_signal" value="1" checked><div class="form-check-indicator"></div><span class="form-check-label">Require 2+ independent signals (recommended to prevent false positives)</span></label>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px"><button type="button" class="btn btn-secondary modal-close">Cancel</button><button type="submit" class="btn btn-primary">Create Rule</button></div>
      </form>
    </div>
  </div>
</div>
