<?php
$db = db();
$affId = $user['id'];

// ── AJAX: Stats endpoint with period filter ──────────────────────────────────
if (($_GET['ajax'] ?? '') === 'stats') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    $period = $_GET['period'] ?? 'today';

    switch ($period) {
        case 'yesterday':
            $dateWhere = "DATE(created_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)";
            break;
        case '7d':
            $dateWhere = "created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
            break;
        case '15d':
            $dateWhere = "created_at >= DATE_SUB(NOW(), INTERVAL 15 DAY)";
            break;
        case '30d':
            $dateWhere = "created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
            break;
        default:
            $period = 'today';
            $dateWhere = "DATE(created_at) = CURDATE()";
    }

    $s = $db->prepare("SELECT COUNT(*) FROM clicks WHERE affiliate_id=? AND $dateWhere");
    $s->execute([$affId]); $clicks = (int)$s->fetchColumn();

    $s = $db->prepare("SELECT COUNT(DISTINCT ip) FROM clicks WHERE affiliate_id=? AND $dateWhere");
    $s->execute([$affId]); $uniqueClicks = (int)$s->fetchColumn();

    $s = $db->prepare("SELECT COUNT(*) FROM conversions WHERE affiliate_id=? AND $dateWhere AND status NOT IN ('rejected','auto_hidden')");
    $s->execute([$affId]); $conversions = (int)$s->fetchColumn();

    $s = $db->prepare("SELECT COALESCE(SUM(payout),0) FROM conversions WHERE affiliate_id=? AND $dateWhere AND status='approved'");
    $s->execute([$affId]); $payout = (float)$s->fetchColumn();

    $s = $db->prepare("SELECT COUNT(*) FROM conversions WHERE affiliate_id=? AND status='pending'");
    $s->execute([$affId]); $pending = (int)$s->fetchColumn();

    echo json_encode([
        'clicks'        => number_format($clicks),
        'unique_clicks' => number_format($uniqueClicks),
        'conversions'   => number_format($conversions),
        'payout'        => '$' . number_format($payout, 2),
        'pending'       => number_format($pending),
    ]);
    exit;
}

// ── Default stats (today) ────────────────────────────────────────────────────
$s = $db->prepare("SELECT COUNT(*) FROM clicks WHERE affiliate_id=? AND DATE(created_at)=CURDATE()"); $s->execute([$affId]);
$todayClicks = (int)$s->fetchColumn();

$s = $db->prepare("SELECT COUNT(DISTINCT ip) FROM clicks WHERE affiliate_id=? AND DATE(created_at)=CURDATE()"); $s->execute([$affId]);
$uniqueClicks = (int)$s->fetchColumn();

$s = $db->prepare("SELECT COUNT(*) FROM conversions WHERE affiliate_id=? AND DATE(created_at)=CURDATE() AND status NOT IN ('rejected','auto_hidden')"); $s->execute([$affId]);
$todayConversions = (int)$s->fetchColumn();

$s = $db->prepare("SELECT COALESCE(SUM(payout),0) FROM conversions WHERE affiliate_id=? AND DATE(created_at)=CURDATE() AND status='approved'"); $s->execute([$affId]);
$todayPayout = (float)$s->fetchColumn();

$s = $db->prepare("SELECT COALESCE(SUM(payout),0) FROM conversions WHERE affiliate_id=? AND status='approved' AND YEAR(created_at)=YEAR(NOW()) AND MONTH(created_at)=MONTH(NOW())"); $s->execute([$affId]);
$monthRevenue = (float)$s->fetchColumn();

$s = $db->prepare("SELECT COUNT(*) FROM conversions WHERE affiliate_id=? AND status='pending'"); $s->execute([$affId]);
$pendingConversions = (int)$s->fetchColumn();

$s = $db->prepare("SELECT COUNT(*) FROM campaigns WHERE affiliate_id=? AND status='active'"); $s->execute([$affId]);
$activeCampaigns = (int)$s->fetchColumn();

// EPC & CVR (30 days)
$s = $db->prepare("SELECT COUNT(*) FROM clicks WHERE affiliate_id=? AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"); $s->execute([$affId]);
$monthClicks = (int)$s->fetchColumn();
$s = $db->prepare("SELECT COALESCE(SUM(payout),0) FROM conversions WHERE affiliate_id=? AND status='approved' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"); $s->execute([$affId]);
$monthRev = (float)$s->fetchColumn();
$epc = $monthClicks > 0 ? $monthRev / $monthClicks : 0;

$s = $db->prepare("SELECT COUNT(*) FROM conversions WHERE affiliate_id=? AND status!='auto_hidden' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"); $s->execute([$affId]);
$monthConvs = (int)$s->fetchColumn();
$cvr = $monthClicks > 0 ? round($monthConvs / $monthClicks * 100, 2) : 0;

// Performance trend (last 30 days)
$perfRows = $db->prepare("SELECT DATE(cl.created_at) as d, COUNT(cl.id) as clicks FROM clicks cl WHERE cl.affiliate_id=? AND cl.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(cl.created_at) ORDER BY d");
$perfRows->execute([$affId]);
$perfClicksByDay = [];
foreach ($perfRows->fetchAll() as $r) $perfClicksByDay[$r['d']] = (int)$r['clicks'];

$convPerfRows = $db->prepare("SELECT DATE(created_at) as d, COUNT(*) as convs, COALESCE(SUM(payout),0) as payout FROM conversions WHERE affiliate_id=? AND status!='auto_hidden' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(created_at)");
$convPerfRows->execute([$affId]);
$perfConvsByDay = $perfPayoutByDay = [];
foreach ($convPerfRows->fetchAll() as $r) { $perfConvsByDay[$r['d']] = (int)$r['convs']; $perfPayoutByDay[$r['d']] = (float)$r['payout']; }

$revPerfRows = $db->prepare("SELECT DATE(created_at) as d, COALESCE(SUM(payout),0) as rev FROM conversions WHERE affiliate_id=? AND status='approved' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(created_at)");
$revPerfRows->execute([$affId]);
$perfRevByDay = [];
foreach ($revPerfRows->fetchAll() as $r) $perfRevByDay[$r['d']] = (float)$r['rev'];

$perfLabels = $perfClicks = $perfConversions = $perfRevenue = $perfPayout = [];
for ($i = 29; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $perfLabels[]      = date('M j', strtotime($d));
    $perfClicks[]      = $perfClicksByDay[$d] ?? 0;
    $perfConversions[] = $perfConvsByDay[$d] ?? 0;
    $perfRevenue[]     = $perfRevByDay[$d] ?? 0;
    $perfPayout[]      = $perfPayoutByDay[$d] ?? 0;
}

// Hourly traffic today
$hourlyRows = $db->prepare("SELECT HOUR(created_at) as h, COUNT(*) as cnt FROM clicks WHERE affiliate_id=? AND DATE(created_at)=CURDATE() GROUP BY HOUR(created_at)");
$hourlyRows->execute([$affId]);
$hourlyByHour = [];
foreach ($hourlyRows->fetchAll() as $r) $hourlyByHour[(int)$r['h']] = (int)$r['cnt'];
$hourlyLabels = $hourlyClicks = [];
for ($h = 0; $h < 24; $h++) { $hourlyLabels[] = sprintf('%02d:00', $h); $hourlyClicks[] = $hourlyByHour[$h] ?? 0; }

// Conversion status
$convStatRows = $db->prepare("SELECT status, COUNT(*) as cnt FROM conversions WHERE affiliate_id=? AND status!='auto_hidden' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY status");
$convStatRows->execute([$affId]);
$convByStatus = array_column($convStatRows->fetchAll(), 'cnt', 'status');

// Recent conversions
$recentConversions = $db->prepare("SELECT c.*, o.name as offer_name FROM conversions c LEFT JOIN offers o ON c.offer_id=o.id WHERE c.affiliate_id=? AND c.status!='auto_hidden' ORDER BY c.created_at DESC LIMIT 10");
$recentConversions->execute([$affId]);
$recentConversions = $recentConversions->fetchAll();

// Assigned manager
$assignedManager = null;
if (!empty($user['manager_id'])) {
    try {
        $mgrStmt = $db->prepare("SELECT id, username, first_name, last_name, email, phone, telegram, skype FROM users WHERE id=? AND role='manager'");
        $mgrStmt->execute([$user['manager_id']]);
        $assignedManager = $mgrStmt->fetch() ?: null;
    } catch (Exception $e) {}
}

// Top campaigns by revenue
$topCampaigns = $db->prepare("SELECT cam.*, o.name as offer_name, COALESCE(SUM(cv.payout),0) as earned, COUNT(cv.id) as conversions FROM campaigns cam JOIN offers o ON cam.offer_id=o.id LEFT JOIN conversions cv ON cv.campaign_id=cam.id AND cv.status='approved' WHERE cam.affiliate_id=? AND cam.status='active' GROUP BY cam.id ORDER BY earned DESC LIMIT 5");
$topCampaigns->execute([$affId]);
$topCampaigns = $topCampaigns->fetchAll();
?>

<script>
window.chartData = {
  perf: {
    labels:      <?= json_encode($perfLabels) ?>,
    clicks:      <?= json_encode($perfClicks) ?>,
    conversions: <?= json_encode($perfConversions) ?>,
    revenue:     <?= json_encode($perfRevenue) ?>,
    payout:      <?= json_encode($perfPayout) ?>
  },
  hourly: {
    labels: <?= json_encode($hourlyLabels) ?>,
    clicks: <?= json_encode($hourlyClicks) ?>
  },
  conversions: {
    approved: <?= (int)($convByStatus['approved'] ?? 0) ?>,
    pending:  <?= (int)($convByStatus['pending']  ?? 0) ?>,
    rejected: <?= (int)($convByStatus['rejected'] ?? 0) ?>
  }
};
</script>

<div class="page-header">
  <div class="page-header-left">
    <h1>My Dashboard</h1>
    <p>Welcome back, <?= e($user['username']) ?>! Here's your performance overview.</p>
  </div>
  <a href="/affiliate/offers" class="btn btn-primary">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
    Browse Offers
  </a>
</div>

<!-- ── Date Period Filter ─────────────────────────────────────────────────── -->
<style>
@keyframes dashSpin { to { transform: rotate(360deg); } }
.dash-period-btn { padding:5px 14px;border-radius:20px;border:1px solid var(--border);background:transparent;color:var(--text-secondary);font-size:12px;font-weight:500;cursor:pointer;transition:all .18s; }
.dash-period-btn:hover, .dash-period-btn.active { background:var(--primary)!important;color:#fff!important;border-color:var(--primary)!important; }
</style>
<div id="dashPeriodBar" style="display:flex;align-items:center;gap:8px;margin-bottom:18px;flex-wrap:wrap">
  <span style="font-size:12px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px;margin-right:4px">Period:</span>
  <button class="dash-period-btn active" data-period="today">Today</button>
  <button class="dash-period-btn" data-period="yesterday">Yesterday</button>
  <button class="dash-period-btn" data-period="7d">Last 7 Days</button>
  <button class="dash-period-btn" data-period="15d">Last 15 Days</button>
  <button class="dash-period-btn" data-period="30d">Last 30 Days</button>
  <svg id="dashPeriodLoading" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2.5" style="display:none;margin-left:4px;animation:dashSpin 1s linear infinite"><path d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z" opacity=".2"/><path d="M21 12a9 9 0 00-9-9"/></svg>
  <span id="dashPeriodLabel" style="font-size:11px;color:var(--text-muted);margin-left:2px">Showing: Today</span>
</div>

<!-- ── Stats Grid ─────────────────────────────────────────────────────────── -->
<div class="stats-grid" style="margin-bottom:20px">
  <div class="stat-card">
    <div class="stat-icon green"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/></svg></div>
    <div class="stat-value"><?= formatMoney((float)$user['balance']) ?></div>
    <div class="stat-label">Available Balance</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon purple"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg></div>
    <div class="stat-value"><?= formatMoney($monthRevenue) ?></div>
    <div class="stat-label">Monthly Earnings</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon cyan"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/></svg></div>
    <div class="stat-value" id="statClicks"><?= number_format($todayClicks) ?></div>
    <div class="stat-label" id="statClicksLabel">Today's Clicks</div>
  </div>
  <div class="stat-card" style="border-left:3px solid #3b82f6">
    <div class="stat-icon" style="background:rgba(59,130,246,.12);color:#3b82f6">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
    </div>
    <div class="stat-value" id="statUniqueClicks" style="color:#3b82f6"><?= number_format($uniqueClicks) ?></div>
    <div class="stat-label" id="statUniqueClicksLabel">Unique Clicks</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon green"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg></div>
    <div class="stat-value" id="statConversions"><?= number_format($todayConversions) ?></div>
    <div class="stat-label" id="statConversionsLabel">Today's Conversions</div>
  </div>
  <div class="stat-card" style="border-left:3px solid #f97316">
    <div class="stat-icon" style="background:rgba(249,115,22,.12);color:#f97316">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/><circle cx="12" cy="12" r="2" fill="currentColor" stroke="none"/></svg>
    </div>
    <div class="stat-value" id="statPayout" style="color:#f97316"><?= formatMoney($todayPayout) ?></div>
    <div class="stat-label" id="statPayoutLabel">Today's Payout</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon yellow"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
    <div class="stat-value" id="statPending"><?= number_format($pendingConversions) ?></div>
    <div class="stat-label">Pending Conversions</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon purple"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg></div>
    <div class="stat-value"><?= number_format($activeCampaigns) ?></div>
    <div class="stat-label">Active Campaigns</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon cyan"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg></div>
    <div class="stat-value"><?= formatMoney($epc) ?></div>
    <div class="stat-label">EPC (30 Days)</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon green"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg></div>
    <div class="stat-value"><?= $cvr ?>%</div>
    <div class="stat-label">CVR (30 Days)</div>
  </div>
</div>

<script>
(function() {
  var periodLabels = { today:'Today', yesterday:'Yesterday', '7d':'Last 7 Days', '15d':'Last 15 Days', '30d':'Last 30 Days' };
  var labelMap = {
    today:     { clicks:"Today's Clicks",     conversions:"Today's Conversions",     payout:"Today's Payout" },
    yesterday: { clicks:"Yesterday's Clicks", conversions:"Yesterday's Conversions", payout:"Yesterday's Payout" },
    '7d':      { clicks:"Clicks (7 Days)",    conversions:"Conversions (7 Days)",    payout:"Payout (7 Days)" },
    '15d':     { clicks:"Clicks (15 Days)",   conversions:"Conversions (15 Days)",   payout:"Payout (15 Days)" },
    '30d':     { clicks:"Clicks (30 Days)",   conversions:"Conversions (30 Days)",   payout:"Payout (30 Days)" }
  };
  document.querySelectorAll('.dash-period-btn').forEach(function(btn) {
    btn.addEventListener('click', function() {
      var period = this.dataset.period;
      document.querySelectorAll('.dash-period-btn').forEach(function(b){ b.classList.remove('active'); });
      this.classList.add('active');
      document.getElementById('dashPeriodLoading').style.display = 'inline';
      document.getElementById('dashPeriodLabel').textContent = 'Loading...';
      fetch('/affiliate?ajax=stats&period=' + period)
        .then(function(r){ return r.json(); })
        .then(function(d) {
          document.getElementById('statClicks').textContent       = d.clicks;
          document.getElementById('statUniqueClicks').textContent = d.unique_clicks;
          document.getElementById('statConversions').textContent  = d.conversions;
          document.getElementById('statPayout').textContent       = d.payout;
          document.getElementById('statPending').textContent      = d.pending;
          var lm = labelMap[period] || labelMap.today;
          document.getElementById('statClicksLabel').textContent      = lm.clicks;
          document.getElementById('statConversionsLabel').textContent = lm.conversions;
          document.getElementById('statPayoutLabel').textContent      = lm.payout;
          document.getElementById('dashPeriodLabel').textContent = 'Showing: ' + (periodLabels[period] || period);
          document.getElementById('dashPeriodLoading').style.display = 'none';
        })
        .catch(function() {
          document.getElementById('dashPeriodLoading').style.display = 'none';
          document.getElementById('dashPeriodLabel').textContent = 'Error loading data';
        });
    });
  });
})();
</script>

<?php if ($assignedManager): ?>
<div class="card" style="margin-bottom:20px;border-left:3px solid var(--primary)">
  <div class="card-body" style="padding:16px 20px">
    <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">
      <div style="width:44px;height:44px;border-radius:50%;background:var(--primary);display:flex;align-items:center;justify-content:center;flex-shrink:0">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
      </div>
      <div style="flex:1;min-width:180px">
        <div style="font-size:11px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px">Your Account Manager</div>
        <div style="font-size:15px;font-weight:700;color:var(--text-primary)">
          <?php
            $mgrName = trim(($assignedManager['first_name'] ?? '') . ' ' . ($assignedManager['last_name'] ?? ''));
            echo e($mgrName ?: $assignedManager['username']);
          ?>
        </div>
        <?php if ($mgrName && $mgrName !== $assignedManager['username']): ?>
        <div style="font-size:12px;color:var(--text-muted)">@<?= e($assignedManager['username']) ?></div>
        <?php endif; ?>
      </div>
      <div style="display:flex;flex-wrap:wrap;gap:10px 24px">
        <?php if (!empty($assignedManager['email'])): ?>
        <div style="display:flex;align-items:center;gap:7px">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
          <a href="mailto:<?= e($assignedManager['email']) ?>" style="font-size:13px;color:var(--text-primary);text-decoration:none"><?= e($assignedManager['email']) ?></a>
        </div>
        <?php endif; ?>
        <?php if (!empty($assignedManager['phone'])): ?>
        <div style="display:flex;align-items:center;gap:7px">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07A19.5 19.5 0 013.07 9.81a19.79 19.79 0 01-3.07-8.68A2 2 0 012 .82h3a2 2 0 012 1.72c.127.96.361 1.903.7 2.81a2 2 0 01-.45 2.11L6.09 8.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0122 16.92z"/></svg>
          <span style="font-size:13px;color:var(--text-primary)"><?= e($assignedManager['phone']) ?></span>
        </div>
        <?php endif; ?>
        <?php if (!empty($assignedManager['telegram'])): ?>
        <div style="display:flex;align-items:center;gap:7px">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
          <a href="https://t.me/<?= e(ltrim($assignedManager['telegram'], '@')) ?>" target="_blank" style="font-size:13px;color:var(--text-primary);text-decoration:none"><?= e($assignedManager['telegram']) ?></a>
        </div>
        <?php endif; ?>
        <?php if (!empty($assignedManager['skype'])): ?>
        <div style="display:flex;align-items:center;gap:7px">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 14H9V8h2v8zm4 0h-2V8h2v8z"/></svg>
          <a href="skype:<?= e($assignedManager['skype']) ?>?chat" style="font-size:13px;color:var(--text-primary);text-decoration:none"><?= e($assignedManager['skype']) ?></a>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Performance Trend -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header" style="flex-wrap:wrap;gap:10px">
    <span class="card-title">Performance Trend</span>
    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
      <div style="width:1px;height:20px;background:var(--border);margin:0 2px"></div>
      <button data-perf-type="line" class="active"
        style="padding:4px 10px;border:1px solid var(--border);background:transparent;border-radius:6px;cursor:pointer;font-size:12px;color:var(--text-secondary);display:flex;align-items:center;gap:4px">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg> Line
      </button>
      <button data-perf-type="bar"
        style="padding:4px 10px;border:1px solid var(--border);background:transparent;border-radius:6px;cursor:pointer;font-size:12px;color:var(--text-secondary);display:flex;align-items:center;gap:4px">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="4" height="18"/><rect x="10" y="8" width="4" height="13"/><rect x="17" y="5" width="4" height="16"/></svg> Bar
      </button>
      <a href="/affiliate/reports" class="btn btn-secondary btn-sm" style="margin-left:4px">Full Report</a>
    </div>
  </div>
  <div class="card-body">
    <div class="chart-container" style="height:260px">
      <canvas id="perfTrendChart"></canvas>
    </div>
  </div>
</div>

<!-- Hourly + Conversion Status -->
<div class="grid-2" style="margin-bottom:20px">
  <div class="card">
    <div class="card-header">
      <span class="card-title">Hourly Traffic — Today</span>
      <span style="font-size:12px;color:var(--text-muted)">Clicks by hour</span>
    </div>
    <div class="card-body">
      <div class="chart-container" style="height:180px">
        <canvas id="hourlyChart"></canvas>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="card-header"><span class="card-title">Conversion Status</span></div>
    <div class="card-body">
      <div class="chart-container" style="height:180px">
        <canvas id="statusChart"></canvas>
      </div>
    </div>
  </div>
</div>

<div class="grid-2">
  <!-- Recent Conversions -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">Recent Conversions</span>
      <a href="/affiliate/conversions" class="btn btn-secondary btn-sm">View All</a>
    </div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Offer</th><th>Payout</th><th>Status</th><th>Time</th></tr></thead>
        <tbody>
          <?php if (empty($recentConversions)): ?>
          <tr><td colspan="4"><div class="empty-state" style="padding:24px"><p>No conversions yet. Start promoting offers!</p></div></td></tr>
          <?php else: ?>
          <?php foreach ($recentConversions as $c): ?>
          <tr>
            <td style="max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($c['offer_name'] ?? 'N/A') ?></td>
            <td><span class="text-success fw-600"><?= formatMoney($c['payout']) ?></span></td>
            <td><span class="badge badge-<?= e($c['status']) ?>"><?= e($c['status']) ?></span></td>
            <td class="text-muted" style="font-size:12px"><?= timeAgo($c['created_at']) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Top Campaigns -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">Top Campaigns (Earnings)</span>
      <a href="/affiliate/campaigns" class="btn btn-secondary btn-sm">View All</a>
    </div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Offer</th><th>Conversions</th><th>Earned</th></tr></thead>
        <tbody>
          <?php if (empty($topCampaigns)): ?>
          <tr><td colspan="3"><div class="empty-state" style="padding:24px"><p>No campaigns yet.</p></div></td></tr>
          <?php else: ?>
          <?php foreach ($topCampaigns as $cam): ?>
          <tr>
            <td class="cell-primary" style="max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($cam['offer_name']) ?></td>
            <td><?= number_format($cam['conversions']) ?></td>
            <td class="text-success fw-600"><?= formatMoney($cam['earned']) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php if ((float)$user['balance'] >= (float)setting('min_payout', 200)): ?>
<div class="alert alert-success" style="margin-top:20px">
  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/></svg>
  <div>You have <?= formatMoney((float)$user['balance']) ?> available for withdrawal! <a href="/affiliate/payments" style="color:var(--green);font-weight:600">Request Payment →</a></div>
</div>
<?php endif; ?>
