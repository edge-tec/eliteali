<?php
// Admin Dashboard Stats
$db = db();

// ── Date-range resolver (drives the dashboard top filter + AJAX endpoint) ─
// Maps a preset key to [startDate, endDate] in Y-m-d. Custom ranges are read
// from $_GET['from'] and $_GET['to'] (validated to YYYY-MM-DD).
function resolveDateRange(string $range, ?string $from = null, ?string $to = null): array {
    $today = date('Y-m-d');
    switch ($range) {
        case 'today':       return [$today, $today];
        case 'yesterday':   $y = date('Y-m-d', strtotime('-1 day')); return [$y, $y];
        case 'last_7':      return [date('Y-m-d', strtotime('-6 days')), $today];
        case 'this_week':   return [date('Y-m-d', strtotime('monday this week')), $today];
        case 'last_15':     return [date('Y-m-d', strtotime('-14 days')), $today];
        case 'last_30':     return [date('Y-m-d', strtotime('-29 days')), $today];
        case 'this_month':  return [date('Y-m-01'), $today];
        case 'last_90':     return [date('Y-m-d', strtotime('-89 days')), $today];
        case 'this_year':   return [date('Y-01-01'), $today];
        case 'last_year':   return [(date('Y') - 1) . '-01-01', (date('Y') - 1) . '-12-31'];
        case 'custom':
            $f = (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$from)) ? $from : $today;
            $t = (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$to))   ? $to   : $today;
            if ($f > $t) [$f, $t] = [$t, $f];
            return [$f, $t];
        default:            return [$today, $today];
    }
}

// Human-readable label for the chosen preset (used in stat-card sub-labels).
function rangeLabel(string $range, string $from, string $to): string {
    $names = [
        'today' => 'Today', 'yesterday' => 'Yesterday', 'last_7' => 'Last 7 days',
        'this_week' => 'This week', 'last_15' => 'Last 15 days', 'last_30' => 'Last 30 days',
        'this_month' => 'This month', 'last_90' => 'Last 90 days',
        'this_year' => 'This year', 'last_year' => 'Last year',
    ];
    if ($range === 'custom') return ($from === $to) ? $from : "$from → $to";
    return $names[$range] ?? 'Today';
}

// ── AJAX: Unique Clicks counter for the dashboard card ───────────────────────
// Kept for backward compatibility; the dashboard now reloads the page on
// filter change instead, so this endpoint is only used by external callers.
if (($_GET['ajax'] ?? '') === 'unique_clicks') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    [$from, $to] = resolveDateRange($_GET['range'] ?? 'today', $_GET['from'] ?? null, $_GET['to'] ?? null);
    $affId  = (int)($_GET['affiliate_id'] ?? 0);
    $extra  = $affId > 0 ? " AND affiliate_id = ?" : '';
    $params = $affId > 0 ? [$from, $to, $affId] : [$from, $to];
    try {
        $s = $db->prepare("SELECT COUNT(*) FROM clicks WHERE is_unique=1 AND DATE(created_at) BETWEEN ? AND ?$extra");
        $s->execute($params);
        $count = (int)$s->fetchColumn();
        $s2 = $db->prepare("SELECT COUNT(*) FROM clicks WHERE DATE(created_at) BETWEEN ? AND ?$extra");
        $s2->execute($params);
        $totalClicks = (int)$s2->fetchColumn();
        echo json_encode([
            'count' => $count,
            'total' => $totalClicks,
            'pct'   => $totalClicks > 0 ? round($count / $totalClicks * 100, 1) : 0,
            'from'  => $from,
            'to'    => $to,
        ]);
    } catch (Exception $e) {
        echo json_encode(['count' => 0, 'total' => 0, 'pct' => 0, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Quick-toggle fraud settings from dashboard ─────────────────────────
if (($_GET['ajax'] ?? '') === 'fraud_toggle') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf($_POST['csrf'] ?? '')) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid CSRF token — please reload the page']);
        exit;
    }
    $key = $_POST['key'] ?? $_GET['key'] ?? '';
    $allowed = ['score_only_mode', 'auto_block_fraud_conv'];
    if (!in_array($key, $allowed, true)) { echo json_encode(['error'=>'invalid key']); exit; }
    $current = setting($key, '0');
    $newVal  = $current === '1' ? '0' : '1';
    try {
        updateSetting($key, $newVal);
        echo json_encode(['success'=>true, 'new_value'=>$newVal]);
    } catch (Exception $e) {
        echo json_encode(['error'=>$e->getMessage()]);
    }
    exit;
}

// ── Read top-level dashboard filter ─────────────────────────────────────────
$dashRange = $_GET['range'] ?? 'today';
[$dashFrom, $dashTo] = resolveDateRange($dashRange, $_GET['from'] ?? null, $_GET['to'] ?? null);
$dashAffId    = (int)($_GET['affiliate_id'] ?? 0);
$dashRangeLbl = rangeLabel($dashRange, $dashFrom, $dashTo);

// Build a reusable WHERE fragment + params array for any clicks/conversions/
// fraud_logs query that should respect the dashboard filter.
function dashFilter(string $from, string $to, int $affId, bool $hasAffiliateCol = true): array {
    $where  = ["DATE(created_at) BETWEEN ? AND ?"];
    $params = [$from, $to];
    if ($affId > 0 && $hasAffiliateCol) { $where[] = "affiliate_id = ?"; $params[] = $affId; }
    return [implode(' AND ', $where), $params];
}

[$wClicks,  $pClicks]  = dashFilter($dashFrom, $dashTo, $dashAffId, true);
[$wConvs,   $pConvs]   = dashFilter($dashFrom, $dashTo, $dashAffId, true);
[$wFraudEv, $pFraudEv] = dashFilter($dashFrom, $dashTo, $dashAffId, true);
[$wFraud,   $pFraud]   = dashFilter($dashFrom, $dashTo, $dashAffId, false); // legacy fraud_logs has no affiliate_id

// Period-bound counts (drive the stat-grid cards)
$qc = $db->prepare("SELECT COUNT(*) FROM clicks WHERE $wClicks");                          $qc->execute($pClicks); $periodClicks = (int)$qc->fetchColumn();
$qu = $db->prepare("SELECT COUNT(*) FROM clicks WHERE is_unique=1 AND $wClicks");          $qu->execute($pClicks); $periodUnique = (int)$qu->fetchColumn();
$qcv = $db->prepare("SELECT COUNT(*) FROM conversions WHERE status!='rejected' AND $wConvs");$qcv->execute($pConvs); $periodConvs = (int)$qcv->fetchColumn();
$qrev = $db->prepare("SELECT COALESCE(SUM(payout),0) FROM conversions WHERE status='approved' AND $wConvs"); $qrev->execute($pConvs); $periodRevenue = (float)$qrev->fetchColumn();
$periodFraud = 0;
try {
    $qfe = $db->prepare("SELECT COUNT(*) FROM fraud_events WHERE (action_taken IN ('block','restrict') OR risk_score>=60) AND $wFraudEv");
    $qfe->execute($pFraudEv);
    $periodFraud = (int)$qfe->fetchColumn();
} catch (Throwable $e) {
    try {
        $qfr = $db->prepare("SELECT COUNT(*) FROM fraud_logs WHERE $wFraud");
        $qfr->execute($pFraud);
        $periodFraud = (int)$qfr->fetchColumn();
    } catch (Throwable $e2) {}
}

// Summary stats — non-time-bound metrics stay as-is so they reflect overall state
$stats = [
    'total_affiliates'    => $db->query("SELECT COUNT(*) FROM users WHERE role='affiliate'")->fetchColumn(),
    'active_affiliates'   => $db->query("SELECT COUNT(*) FROM users WHERE role='affiliate' AND status='active'")->fetchColumn(),
    'total_advertisers'   => $db->query("SELECT COUNT(*) FROM users WHERE role='advertiser'")->fetchColumn(),
    'total_offers'        => $db->query("SELECT COUNT(*) FROM offers WHERE status='active'")->fetchColumn(),
    'period_clicks'       => $periodClicks,
    'period_unique'       => $periodUnique,
    'period_conversions'  => $periodConvs,
    'period_revenue'      => $periodRevenue,
    'period_fraud'        => $periodFraud,
    'pending_conversions' => $db->query("SELECT COUNT(*) FROM conversions WHERE status='pending'")->fetchColumn(),
    'pending_affiliates'  => $db->query("SELECT COUNT(*) FROM users WHERE role='affiliate' AND status='pending'")->fetchColumn(),
    'pending_payments'    => $db->query("SELECT COUNT(*) FROM payment_requests WHERE status='pending'")->fetchColumn(),
];

// Pre-compute the unique-clicks % for the small inline label
$periodUniquePct = $periodClicks > 0 ? round($periodUnique / $periodClicks * 100, 1) : 0;

// Affiliate list for the filter dropdown (active affiliates only)
$dashAffList = $db->query("SELECT id, username FROM users WHERE role='affiliate' AND status='active' ORDER BY username ASC LIMIT 500")->fetchAll();

// Performance trend (last 30 days)
$adminClicksByDay = [];
foreach ($db->query("SELECT DATE(created_at) as d, COUNT(*) as cnt FROM clicks WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(created_at)")->fetchAll() as $r)
    $adminClicksByDay[$r['d']] = (int)$r['cnt'];

$adminConvsByDay = $adminPayoutByDay = [];
foreach ($db->query("SELECT DATE(created_at) as d, COUNT(*) as convs, COALESCE(SUM(payout),0) as payout FROM conversions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(created_at)")->fetchAll() as $r)
    { $adminConvsByDay[$r['d']] = (int)$r['convs']; $adminPayoutByDay[$r['d']] = (float)$r['payout']; }

$adminRevByDay = [];
foreach ($db->query("SELECT DATE(created_at) as d, COALESCE(SUM(payout),0) as rev FROM conversions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND status='approved' GROUP BY DATE(created_at)")->fetchAll() as $r)
    $adminRevByDay[$r['d']] = (float)$r['rev'];

$perfLabels = $perfClicks = $perfConversions = $perfRevenue = $perfPayout = [];
for ($i = 29; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $perfLabels[]      = date('M j', strtotime($d));
    $perfClicks[]      = $adminClicksByDay[$d] ?? 0;
    $perfConversions[] = $adminConvsByDay[$d] ?? 0;
    $perfRevenue[]     = $adminRevByDay[$d] ?? 0;
    $perfPayout[]      = $adminPayoutByDay[$d] ?? 0;
}

// Hourly traffic today
$hourlyByHour = [];
foreach ($db->query("SELECT HOUR(created_at) as h, COUNT(*) as cnt FROM clicks WHERE DATE(created_at)=CURDATE() GROUP BY HOUR(created_at)")->fetchAll() as $r)
    $hourlyByHour[(int)$r['h']] = (int)$r['cnt'];
$hourlyLabels = $hourlyClicks = [];
for ($h = 0; $h < 24; $h++) { $hourlyLabels[] = sprintf('%02d:00', $h); $hourlyClicks[] = $hourlyByHour[$h] ?? 0; }

// Geo breakdown
$geoRows = $db->query("SELECT country, COUNT(*) as cnt FROM clicks WHERE country IS NOT NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY country ORDER BY cnt DESC LIMIT 7")->fetchAll();
$geoLabels = array_map(fn($r) => $r['country'] ?: 'Unknown', $geoRows);
$geoValues = array_column($geoRows, 'cnt');

// Device breakdown
$deviceRows = $db->query("SELECT device, COUNT(*) as cnt FROM clicks WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY device ORDER BY cnt DESC")->fetchAll();
$deviceLabels = array_column($deviceRows, 'device');
$deviceValues = array_column($deviceRows, 'cnt');

// Conversion status — respects the dashboard filter
$qcs = $db->prepare("SELECT status, COUNT(*) as cnt FROM conversions WHERE $wConvs GROUP BY status");
$qcs->execute($pConvs);
$convStats = $qcs->fetchAll();
$convByStatus = array_column($convStats, 'cnt', 'status');

// Recent conversions
$recentConversions = $db->query("
    SELECT c.*, u.username as affiliate_name, o.name as offer_name
    FROM conversions c
    LEFT JOIN users u ON c.affiliate_id=u.id
    LEFT JOIN offers o ON c.offer_id=o.id
    ORDER BY c.created_at DESC LIMIT 10
")->fetchAll();

// Top affiliates — respects the dashboard filter (date + optional affiliate)
$topAffSql = "SELECT u.username, COUNT(c.id) as convs, COALESCE(SUM(c.payout),0) as revenue
              FROM conversions c
              JOIN users u ON c.affiliate_id=u.id
              WHERE c.status='approved' AND DATE(c.created_at) BETWEEN ? AND ?";
$topAffParams = [$dashFrom, $dashTo];
if ($dashAffId > 0) { $topAffSql .= " AND c.affiliate_id = ?"; $topAffParams[] = $dashAffId; }
$topAffSql .= " GROUP BY c.affiliate_id ORDER BY revenue DESC LIMIT 5";
$qta = $db->prepare($topAffSql);
$qta->execute($topAffParams);
$topAffiliates = $qta->fetchAll();

// Top offers — pre-aggregated subqueries prevent click x conversion Cartesian multiplication
$affWhere = $dashAffId > 0 ? " AND affiliate_id = ?" : "";
$topOffSql = "SELECT o.id, o.name,
              COALESCE(cl.clicks, 0) AS clicks,
              COALESCE(cv.convs, 0) AS convs,
              COALESCE(cv.revenue, 0) AS revenue
              FROM offers o
              LEFT JOIN (
                  SELECT offer_id, COUNT(*) AS clicks
                  FROM clicks
                  WHERE DATE(created_at) BETWEEN ? AND ?{$affWhere}
                  GROUP BY offer_id
              ) cl ON cl.offer_id = o.id
              LEFT JOIN (
                  SELECT offer_id, COUNT(*) AS convs, COALESCE(SUM(payout), 0) AS revenue
                  FROM conversions
                  WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?{$affWhere}
                  GROUP BY offer_id
              ) cv ON cv.offer_id = o.id
              WHERE COALESCE(cl.clicks, 0) > 0 OR COALESCE(cv.convs, 0) > 0
              ORDER BY revenue DESC, clicks DESC LIMIT 5";
$topOffParams = $dashAffId > 0
    ? [$dashFrom, $dashTo, $dashAffId, $dashFrom, $dashTo, $dashAffId]
    : [$dashFrom, $dashTo, $dashFrom, $dashTo];
$topOffers = [];
try {
    $qto = $db->prepare($topOffSql);
    $qto->execute($topOffParams);
    $topOffers = $qto->fetchAll();
} catch (Exception $e) { $topOffers = []; }

$periodCR       = $periodClicks > 0 ? round($periodConvs / $periodClicks * 100, 2) : 0;
$approvedConvs  = (int)($convByStatus['approved'] ?? 0);
$pendingConvsP  = (int)($convByStatus['pending']  ?? 0);
$rejectedConvs  = (int)($convByStatus['rejected'] ?? 0);
$convStatusTot  = max(1, $approvedConvs + $pendingConvsP + $rejectedConvs);
$geoTotal       = max(1, array_sum($geoValues));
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
  geo: {
    labels: <?= json_encode($geoLabels) ?>,
    values: <?= json_encode($geoValues) ?>
  },
  devices: {
    labels: <?= json_encode($deviceLabels) ?>,
    values: <?= json_encode($deviceValues) ?>
  },
  conversions: {
    approved: <?= (int)($convByStatus['approved'] ?? 0) ?>,
    pending:  <?= (int)($convByStatus['pending']  ?? 0) ?>,
    rejected: <?= (int)($convByStatus['rejected'] ?? 0) ?>
  }
};
</script>

<div class="ec-welcome-bar">
  <div>
    <h1 class="ec-welcome-title"><span>&#x1F44B;</span> Welcome Back, <?= e($user['username']) ?>!</h1>
    <p class="ec-welcome-sub">Here's what's happening with your affiliate network · Showing <strong><?= e($dashRangeLbl) ?></strong><?= $dashAffId > 0 ? ' · affiliate filter active' : '' ?>.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if ($stats['pending_affiliates'] > 0): ?>
    <a href="/admin/affiliates?filter=pending" class="btn btn-warning btn-sm">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
      <?= $stats['pending_affiliates'] ?> Pending Affiliates
    </a>
    <?php endif; ?>
    <?php if ($stats['pending_payments'] > 0): ?>
    <a href="/admin/payments?filter=pending" class="btn btn-warning btn-sm">
      <?= $stats['pending_payments'] ?> Payment Requests
    </a>
    <?php endif; ?>
  </div>
</div>

<!-- ── Dashboard filter (date range + affiliate) ─────────────────────────── -->
<form method="get" action="/admin" id="dashFilterForm" class="ec-filter-bar">
  <div style="flex:1;min-width:160px">
    <label style="display:block;font-size:11px;color:var(--text-muted);margin-bottom:4px;font-weight:700;letter-spacing:.04em;text-transform:uppercase">Date Range</label>
    <select name="range" id="dashRange" class="form-select" style="height:36px;font-size:13px">
      <?php foreach ([
        'today'      => 'Today',
        'yesterday'  => 'Yesterday',
        'last_7'     => 'Last 7 days',
        'this_week'  => 'This week',
        'last_15'    => 'Last 15 days',
        'last_30'    => 'Last 30 days',
        'this_month' => 'This month',
        'last_90'    => 'Last 90 days',
        'this_year'  => 'This year',
        'last_year'  => 'Last year',
        'custom'     => 'Custom…',
      ] as $rkey => $rlabel): ?>
      <option value="<?= $rkey ?>" <?= $dashRange === $rkey ? 'selected' : '' ?>><?= $rlabel ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div id="dashCustomDates" style="display:<?= $dashRange === 'custom' ? 'flex' : 'none' ?>;gap:8px;flex:1;min-width:240px">
    <div style="flex:1">
      <label style="display:block;font-size:11px;color:var(--text-muted);margin-bottom:4px;font-weight:700;letter-spacing:.04em;text-transform:uppercase">From</label>
      <input type="date" name="from" value="<?= e($dashRange === 'custom' ? $dashFrom : '') ?>" class="form-control" style="height:36px;font-size:13px">
    </div>
    <div style="flex:1">
      <label style="display:block;font-size:11px;color:var(--text-muted);margin-bottom:4px;font-weight:700;letter-spacing:.04em;text-transform:uppercase">To</label>
      <input type="date" name="to" value="<?= e($dashRange === 'custom' ? $dashTo : '') ?>" class="form-control" style="height:36px;font-size:13px">
    </div>
  </div>
  <div style="flex:1;min-width:200px">
    <label style="display:block;font-size:11px;color:var(--text-muted);margin-bottom:4px;font-weight:700;letter-spacing:.04em;text-transform:uppercase">Affiliate</label>
    <select name="affiliate_id" class="form-select" style="height:36px;font-size:13px">
      <option value="0">All affiliates</option>
      <?php foreach ($dashAffList as $a): ?>
      <option value="<?= (int)$a['id'] ?>" <?= $dashAffId === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['username']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="display:flex;gap:8px">
    <button type="submit" class="btn btn-primary" style="height:36px;padding:0 18px">Apply</button>
    <?php if ($dashRange !== 'today' || $dashAffId > 0): ?>
    <a href="/admin" class="btn btn-secondary" style="height:36px;display:inline-flex;align-items:center">Reset</a>
    <?php endif; ?>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('dashRange');
  var box = document.getElementById('dashCustomDates');
  if (!sel || !box) return;
  sel.addEventListener('change', function () {
    box.style.display = sel.value === 'custom' ? 'flex' : 'none';
  });
})();
</script>

<!-- ── Pastel KPI Cards (100% Real DB Metrics) ───────────────────────────── -->
<?php
$sparkBlue   = '<svg class="ec-kpi-spark" viewBox="0 0 100 40" fill="none"><path d="M0 36 L18 28 L35 32 L54 16 L72 22 L100 6 L100 40 L0 40 Z" fill="rgba(37,99,235,0.22)"/><path d="M0 36 L18 28 L35 32 L54 16 L72 22 L100 6" stroke="#2563eb" stroke-width="2"/></svg>';
$sparkGreen  = '<svg class="ec-kpi-spark" viewBox="0 0 100 40" fill="none"><path d="M0 34 L20 26 L40 29 L60 15 L80 18 L100 5 L100 40 L0 40 Z" fill="rgba(16,185,129,0.22)"/><path d="M0 34 L20 26 L40 29 L60 15 L80 18 L100 5" stroke="#10b981" stroke-width="2"/></svg>';
$sparkPurple = '<svg class="ec-kpi-spark" viewBox="0 0 100 40" fill="none"><path d="M0 35 L22 29 L42 22 L62 25 L82 12 L100 7 L100 40 L0 40 Z" fill="rgba(124,58,237,0.22)"/><path d="M0 35 L22 29 L42 22 L62 25 L82 12 L100 7" stroke="#7c3aed" stroke-width="2"/></svg>';
$sparkAmber  = '<svg class="ec-kpi-spark" viewBox="0 0 100 40" fill="none"><path d="M0 34 L24 27 L44 31 L65 18 L84 21 L100 9 L100 40 L0 40 Z" fill="rgba(245,158,11,0.22)"/><path d="M0 34 L24 27 L44 31 L65 18 L84 21 L100 9" stroke="#f59e0b" stroke-width="2"/></svg>';
$sparkCyan   = '<svg class="ec-kpi-spark" viewBox="0 0 100 40" fill="none"><path d="M0 35 L20 30 L42 24 L64 26 L84 14 L100 8 L100 40 L0 40 Z" fill="rgba(6,182,212,0.22)"/><path d="M0 35 L20 30 L42 24 L64 26 L84 14 L100 8" stroke="#06b6d4" stroke-width="2"/></svg>';
?>
<div class="ec-kpi-grid">
  <div class="ec-kpi-card kpi-blue">
    <div class="ec-kpi-icon">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/></svg>
    </div>
    <div class="ec-kpi-body">
      <div class="ec-kpi-label">Total Clicks (<?= e($dashRangeLbl) ?>)</div>
      <div class="ec-kpi-val"><?= number_format($stats['period_clicks']) ?></div>
      <div class="ec-kpi-meta" style="color:#2563eb"><?= number_format($stats['period_unique']) ?> unique (<?= $periodUniquePct ?>%)</div>
    </div>
    <?= $sparkBlue ?>
  </div>

  <div class="ec-kpi-card kpi-green">
    <div class="ec-kpi-icon">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg>
    </div>
    <div class="ec-kpi-body">
      <div class="ec-kpi-label">Conversions (<?= e($dashRangeLbl) ?>)</div>
      <div class="ec-kpi-val"><?= number_format($stats['period_conversions']) ?></div>
      <div class="ec-kpi-meta" style="color:#059669">CR <?= $periodCR ?>%</div>
    </div>
    <?= $sparkGreen ?>
  </div>

  <div class="ec-kpi-card kpi-purple">
    <div class="ec-kpi-icon">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/></svg>
    </div>
    <div class="ec-kpi-body">
      <div class="ec-kpi-label">Total Revenue (<?= e($dashRangeLbl) ?>)</div>
      <div class="ec-kpi-val"><?= formatMoney((float)$stats['period_revenue']) ?></div>
      <div class="ec-kpi-meta" style="color:#7c3aed">Approved payouts</div>
    </div>
    <?= $sparkPurple ?>
  </div>

  <div class="ec-kpi-card kpi-amber">
    <div class="ec-kpi-icon">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
    </div>
    <div class="ec-kpi-body">
      <div class="ec-kpi-label">Pending Conversions</div>
      <div class="ec-kpi-val"><?= number_format($stats['pending_conversions']) ?></div>
      <div class="ec-kpi-meta"><a href="/admin/conversions?status=pending" class="ec-view-link">Review queue &rarr;</a></div>
    </div>
    <?= $sparkAmber ?>
  </div>

  <div class="ec-kpi-card kpi-indigo">
    <div class="ec-kpi-icon">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
    </div>
    <div class="ec-kpi-body">
      <div class="ec-kpi-label">Unique Clicks (<?= e($dashRangeLbl) ?>)</div>
      <div class="ec-kpi-val"><?= number_format($stats['period_unique']) ?></div>
      <div class="ec-kpi-meta"><?= $periodUniquePct ?>% uniqueness</div>
    </div>
  </div>

  <div class="ec-kpi-card kpi-cyan">
    <div class="ec-kpi-icon">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>
    </div>
    <div class="ec-kpi-body">
      <div class="ec-kpi-label">Active Affiliates</div>
      <div class="ec-kpi-val"><?= number_format($stats['active_affiliates']) ?></div>
      <div class="ec-kpi-meta"><a href="/admin/affiliates" class="ec-view-link">Manage affiliates &rarr;</a></div>
    </div>
    <?= $sparkCyan ?>
  </div>

  <div class="ec-kpi-card kpi-teal">
    <div class="ec-kpi-icon">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 00-2-2h-4a2 2 0 00-2 2v16"/></svg>
    </div>
    <div class="ec-kpi-body">
      <div class="ec-kpi-label">Active Offers</div>
      <div class="ec-kpi-val"><?= number_format($stats['total_offers']) ?></div>
      <div class="ec-kpi-meta"><a href="/admin/offers" class="ec-view-link">View offers &rarr;</a></div>
    </div>
  </div>

  <div class="ec-kpi-card kpi-red">
    <div class="ec-kpi-icon">
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
    </div>
    <div class="ec-kpi-body">
      <div class="ec-kpi-label">Fraud Events (<?= e($dashRangeLbl) ?>)</div>
      <div class="ec-kpi-val"><?= number_format($stats['period_fraud']) ?></div>
      <div class="ec-kpi-meta"><a href="/admin/fraud" class="ec-view-link">Fraud monitor &rarr;</a></div>
    </div>
  </div>
</div>

<!-- ── Fraud Quick-Settings (Existing Live Controls) ─────────────────────── -->
<?php
$scoreOnlyMode   = setting('score_only_mode', '0') === '1';
$autoBlockFraud  = setting('auto_block_fraud_conv', '0') === '1';
$fraudConvThresh = (int)setting('fraud_conv_threshold', '70');
?>
<style>
.fraud-toggle-card { display:flex;align-items:center;gap:14px;padding:14px 18px;background:var(--bg-card);border:1px solid var(--border);border-radius:14px;box-shadow:var(--shadow);transition:border-color .2s; }
.fraud-toggle-switch { position:relative;display:inline-flex;align-items:center;cursor:pointer;user-select:none; }
.fraud-toggle-switch input { position:absolute;opacity:0;width:0;height:0; }
.fraud-toggle-track { width:44px;height:24px;border-radius:12px;background:var(--border-light);transition:background .2s;position:relative;flex-shrink:0; }
.fraud-toggle-track::after { content:'';position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:#fff;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.25); }
.fraud-toggle-switch input:checked + .fraud-toggle-track { background:#2563eb; }
.fraud-toggle-switch input:checked + .fraud-toggle-track::after { transform:translateX(20px); }
.fraud-toggle-card.on { border-color:rgba(16,185,129,.45); }
.fraud-toggle-card.warn-on { border-color:rgba(245,158,11,.45); }
</style>
<div class="ec-fraud-row">
  <div class="fraud-toggle-card <?= $scoreOnlyMode ? 'warn-on' : '' ?>" id="scoreOnlyCard">
    <div style="font-size:20px">&#x2696;&#xFE0F;</div>
    <div style="flex:1;min-width:0">
      <div style="font-weight:700;font-size:13.5px;color:var(--text-primary)">Score Only Mode</div>
      <div style="font-size:12px;color:var(--text-muted);margin-top:2px">When ON — fraud scores recorded, no traffic blocked</div>
      <div id="scoreOnlyStatus" style="font-size:11px;margin-top:4px;font-weight:600;color:<?= $scoreOnlyMode ? '#d97706' : 'var(--text-muted)' ?>">
        <?= $scoreOnlyMode ? '&#x26A0;&#xFE0F; SCORE ONLY &mdash; No blocking active' : 'Disabled (blocking active)' ?>
      </div>
    </div>
    <label class="fraud-toggle-switch">
      <input type="checkbox" id="scoreOnlyToggle" <?= $scoreOnlyMode ? 'checked' : '' ?> onchange="fraudToggle('score_only_mode','scoreOnlyToggle','scoreOnlyStatus','scoreOnlyCard')">
      <span class="fraud-toggle-track"></span>
    </label>
  </div>
  <div class="fraud-toggle-card <?= $autoBlockFraud ? 'on' : '' ?>" id="autoBlockCard">
    <div style="font-size:20px">&#x1F6AB;</div>
    <div style="flex:1;min-width:0">
      <div style="font-weight:700;font-size:13.5px;color:var(--text-primary)">Auto-Block Fraud Conversions</div>
      <div style="font-size:12px;color:var(--text-muted);margin-top:2px">Auto-reject conversions with fraud score &ge; <strong><?= $fraudConvThresh ?></strong></div>
      <div id="autoBlockStatus" style="font-size:11px;margin-top:4px;font-weight:600;color:<?= $autoBlockFraud ? '#059669' : 'var(--text-muted)' ?>">
        <?= $autoBlockFraud ? '&#x2705; Active &mdash; high-fraud conversions auto-rejected' : 'Disabled' ?>
      </div>
    </div>
    <label class="fraud-toggle-switch">
      <input type="checkbox" id="autoBlockToggle" <?= $autoBlockFraud ? 'checked' : '' ?> onchange="fraudToggle('auto_block_fraud_conv','autoBlockToggle','autoBlockStatus','autoBlockCard')">
      <span class="fraud-toggle-track"></span>
    </label>
  </div>
</div>
<script>
function fraudToggle(key, toggleId, statusId, cardId) {
  var t = document.getElementById(toggleId), s = document.getElementById(statusId), c = document.getElementById(cardId);
  t.disabled = true;
  var fd = new FormData();
  fd.append('csrf', <?= json_encode(csrfToken()) ?>);
  fd.append('key', key);
  fetch('/admin?ajax=fraud_toggle', { method: 'POST', body: fd }).then(function(r){ return r.json(); }).then(function(d) {
    t.disabled = false;
    if (d.error) { alert('Error: ' + d.error); t.checked = !t.checked; return; }
    var on = d.new_value === '1';
    t.checked = on;
    if (key === 'score_only_mode') {
      s.innerHTML = on ? '&#x26A0;&#xFE0F; SCORE ONLY &mdash; No blocking active' : 'Disabled (blocking active)';
      s.style.color = on ? '#d97706' : 'var(--text-muted)';
      c.classList.toggle('warn-on', on); c.classList.remove('on');
    } else {
      s.innerHTML = on ? '&#x2705; Active &mdash; high-fraud conversions auto-rejected' : 'Disabled';
      s.style.color = on ? '#059669' : 'var(--text-muted)';
      c.classList.toggle('on', on);
    }
  }).catch(function() { t.disabled = false; t.checked = !t.checked; });
}
</script>

<!-- ── Main Row: Performance Overview (8fr) + Traffic by Country (4fr) ───── -->
<div class="ec-row-main">
  <div class="card">
    <div class="card-header">
      <span class="card-title">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
        Performance Overview (30 Days)
      </span>
      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
        <button data-perf-type="line" class="ec-pill-btn active">Line</button>
        <button data-perf-type="bar" class="ec-pill-btn">Bar</button>
        <a href="/admin/analytics" class="ec-pill-btn">Full Report &rarr;</a>
      </div>
    </div>
    <div class="card-body">
      <div class="chart-container" style="height:270px">
        <canvas id="perfTrendChart"></canvas>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <span class="card-title">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/></svg>
        Traffic by Country (7D)
      </span>
      <a href="/admin/clicks" class="ec-view-link">View All &rarr;</a>
    </div>
    <div class="card-body">
      <?php if (empty($geoRows)): ?>
        <div class="empty-state" style="padding:36px 0"><p>No country traffic yet</p></div>
      <?php else: ?>
        <div class="ec-bar-list">
          <?php foreach ($geoRows as $gr):
            $gPct = round(((int)$gr['cnt'] / $geoTotal) * 100, 1);
            $gCode = strtoupper($gr['country'] ?: 'XX');
          ?>
          <div class="ec-bar-row">
            <div class="ec-bar-top">
              <span class="ec-bar-name">
                <span style="display:inline-block;padding:2px 6px;border-radius:5px;background:var(--bg-input);border:1px solid var(--border);font-size:11px;font-weight:700"><?= e($gCode) ?></span>
                <span><?= number_format((int)$gr['cnt']) ?> clicks</span>
              </span>
              <span class="ec-bar-val"><?= $gPct ?>%</span>
            </div>
            <div class="ec-bar-track">
              <div class="ec-bar-fill" style="width:<?= max(4, min(100, $gPct)) ?>%"></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- ── Middle 3-Column Row: Hourly Traffic + Conversion Funnel + Status ─── -->
<div class="ec-row-3">
  <div class="card">
    <div class="card-header">
      <span class="card-title">Hourly Traffic — Today</span>
      <span style="font-size:12px;color:var(--text-muted)">Clicks / hr</span>
    </div>
    <div class="card-body">
      <div class="chart-container" style="height:210px">
        <canvas id="hourlyChart"></canvas>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <span class="card-title">Conversion Funnel</span>
      <a href="/admin/analytics" class="ec-view-link">Details &rarr;</a>
    </div>
    <div class="card-body">
      <?php
        $fClicks   = max(1, (int)$stats['period_clicks']);
        $fUniqueW  = $stats['period_clicks'] > 0 ? max(18, round($stats['period_unique'] / $fClicks * 100)) : 20;
        $fConvW    = $stats['period_clicks'] > 0 ? max(14, round($stats['period_conversions'] / $fClicks * 100)) : 14;
        $fAppW     = $stats['period_clicks'] > 0 ? max(12, round($approvedConvs / $fClicks * 100)) : 12;
      ?>
      <div class="ec-funnel">
        <div class="ec-funnel-step">
          <div class="ec-funnel-bar-wrap">
            <div class="ec-funnel-bar" style="width:100%;background:linear-gradient(90deg,#2563eb,#3b82f6)">100%</div>
          </div>
          <div class="ec-funnel-meta"><span>Total Clicks</span><strong><?= number_format($stats['period_clicks']) ?></strong></div>
        </div>
        <div class="ec-funnel-step">
          <div class="ec-funnel-bar-wrap">
            <div class="ec-funnel-bar" style="width:<?= $fUniqueW ?>%;background:linear-gradient(90deg,#0284c7,#38bdf8)"><?= $periodUniquePct ?>%</div>
          </div>
          <div class="ec-funnel-meta"><span>Unique Clicks</span><strong><?= number_format($stats['period_unique']) ?></strong></div>
        </div>
        <div class="ec-funnel-step">
          <div class="ec-funnel-bar-wrap">
            <div class="ec-funnel-bar" style="width:<?= $fConvW ?>%;background:linear-gradient(90deg,#10b981,#34d399)"><?= $periodCR ?>%</div>
          </div>
          <div class="ec-funnel-meta"><span>Conversions</span><strong><?= number_format($stats['period_conversions']) ?></strong></div>
        </div>
        <div class="ec-funnel-step">
          <div class="ec-funnel-bar-wrap">
            <div class="ec-funnel-bar" style="width:<?= $fAppW ?>%;background:linear-gradient(90deg,#f59e0b,#fbbf24)"><?= $stats['period_clicks'] > 0 ? round($approvedConvs / $fClicks * 100, 1) : 0 ?>%</div>
          </div>
          <div class="ec-funnel-meta"><span>Approved</span><strong><?= number_format($approvedConvs) ?></strong></div>
        </div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <span class="card-title">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2"><polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/></svg>
        Conversion Status
      </span>
      <span style="font-size:12px;color:var(--text-muted)"><?= e($dashRangeLbl) ?></span>
    </div>
    <div class="card-body" style="display:flex;align-items:center;gap:18px;flex-wrap:wrap;justify-content:center">
      <div class="ec-donut-wrap" style="width:165px;height:165px;flex-shrink:0">
        <canvas id="statusChart"></canvas>
        <div class="ec-donut-center">
          <strong><?= $periodCR ?>%</strong>
          <span>Conv. Rate</span>
        </div>
      </div>
      <div style="flex:1;min-width:130px;display:flex;flex-direction:column;gap:12px;font-size:13px">
        <div style="display:flex;align-items:center;justify-content:space-between">
          <span style="display:flex;align-items:center;gap:8px;color:var(--text-secondary)"><span style="width:9px;height:9px;border-radius:50%;background:#10b981"></span>Approved</span>
          <strong class="ec-num"><?= round($approvedConvs / $convStatusTot * 100, 1) ?>%</strong>
        </div>
        <div style="display:flex;align-items:center;justify-content:space-between">
          <span style="display:flex;align-items:center;gap:8px;color:var(--text-secondary)"><span style="width:9px;height:9px;border-radius:50%;background:#f59e0b"></span>Pending</span>
          <strong class="ec-num"><?= round($pendingConvsP / $convStatusTot * 100, 1) ?>%</strong>
        </div>
        <div style="display:flex;align-items:center;justify-content:space-between">
          <span style="display:flex;align-items:center;gap:8px;color:var(--text-secondary)"><span style="width:9px;height:9px;border-radius:50%;background:#ef4444"></span>Rejected</span>
          <strong class="ec-num"><?= round($rejectedConvs / $convStatusTot * 100, 1) ?>%</strong>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ── Bottom Row 1: Top Offers + Recent Conversions ─────────────────────── -->
<div class="ec-row-2">
  <div class="card">
    <div class="card-header">
      <span class="card-title">Top Offers (<?= e($dashRangeLbl) ?>)</span>
      <a href="/admin/offers" class="ec-view-link">View All &rarr;</a>
    </div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr>
          <th>#</th>
          <th>Offer</th>
          <th>Clicks</th>
          <th>Conv.</th>
          <th>CR</th>
          <th>Revenue</th>
        </tr></thead>
        <tbody>
          <?php if (empty($topOffers)): ?>
          <tr><td colspan="6"><div class="empty-state" style="padding:24px"><p>No offer activity in this period</p></div></td></tr>
          <?php else: ?>
          <?php foreach ($topOffers as $idx => $of):
            $oClicks = (int)$of['clicks'];
            $oConvs  = (int)$of['convs'];
            $oCr     = $oClicks > 0 ? round($oConvs / $oClicks * 100, 2) : 0;
          ?>
          <tr>
            <td style="font-weight:700;color:var(--text-muted)"><?= $idx + 1 ?></td>
            <td class="cell-primary"><?= e(substr($of['name'] ?? 'Offer', 0, 28)) ?></td>
            <td><?= number_format($oClicks) ?></td>
            <td><?= number_format($oConvs) ?></td>
            <td><?= $oCr ?>%</td>
            <td><span class="text-success fw-600"><?= formatMoney((float)$of['revenue']) ?></span></td>
          </tr>
          <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <span class="card-title">Recent Conversions</span>
      <a href="/admin/conversions" class="ec-view-link">View All &rarr;</a>
    </div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr>
          <th>Affiliate</th>
          <th>Offer</th>
          <th>Payout</th>
          <th>Status</th>
          <th>Time</th>
        </tr></thead>
        <tbody>
          <?php if (empty($recentConversions)): ?>
          <tr><td colspan="5"><div class="empty-state" style="padding:24px"><p>No conversions yet</p></div></td></tr>
          <?php else: ?>
          <?php foreach ($recentConversions as $c): ?>
          <tr>
            <td class="cell-primary"><?= e($c['affiliate_name'] ?? 'N/A') ?></td>
            <td><?= e(substr($c['offer_name'] ?? 'N/A', 0, 22)) ?></td>
            <td><span class="text-success fw-600"><?= formatMoney($c['payout']) ?></span></td>
            <td><span class="badge badge-<?= e($c['status']) ?>"><?= e($c['status']) ?></span></td>
            <td class="text-muted"><?= timeAgo($c['created_at']) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ── Bottom Row 2: Top Affiliates + Traffic by Device ─────────────────── -->
<div class="ec-row-2">
  <div class="card">
    <div class="card-header">
      <span class="card-title">Top Affiliates (<?= e($dashRangeLbl) ?>)</span>
      <a href="/admin/affiliates" class="ec-view-link">View All &rarr;</a>
    </div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr>
          <th>Affiliate</th>
          <th>Conversions</th>
          <th>Revenue</th>
        </tr></thead>
        <tbody>
          <?php if (empty($topAffiliates)): ?>
          <tr><td colspan="3"><div class="empty-state" style="padding:24px"><p>No data yet</p></div></td></tr>
          <?php else: ?>
          <?php foreach ($topAffiliates as $aff): ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:8px">
                <div class="avatar" style="width:28px;height:28px;font-size:11px"><?= strtoupper(substr($aff['username'], 0, 1)) ?></div>
                <span class="cell-primary"><?= e($aff['username']) ?></span>
              </div>
            </td>
            <td><?= number_format($aff['convs']) ?></td>
            <td><span class="text-success fw-600"><?= formatMoney($aff['revenue']) ?></span></td>
          </tr>
          <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <span class="card-title">Traffic by Device (7 Days)</span>
      <a href="/admin/clicks" class="ec-view-link">View All &rarr;</a>
    </div>
    <div class="card-body">
      <div class="chart-container" style="height:200px">
        <canvas id="deviceChart"></canvas>
      </div>
    </div>
  </div>
</div>

