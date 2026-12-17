<?php
$db = db();
$mgId = $user['id'];

// Affiliate IDs managed by this manager
$s2 = $db->prepare("SELECT id FROM users WHERE manager_id=?"); $s2->execute([$mgId]); $mgAffIds = array_map('intval', array_column($s2->fetchAll(), 'id'));

// ── Date-range resolver (drives the dashboard top filter + AJAX endpoint) ─
function mgrResolveDateRange(string $range, ?string $from = null, ?string $to = null): array {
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

function mgrRangeLabel(string $range, string $from, string $to): string {
    $names = [
        'today' => 'Today', 'yesterday' => 'Yesterday', 'last_7' => 'Last 7 days',
        'this_week' => 'This week', 'last_15' => 'Last 15 days', 'last_30' => 'Last 30 days',
        'this_month' => 'This month', 'last_90' => 'Last 90 days',
        'this_year' => 'This year', 'last_year' => 'Last year',
    ];
    if ($range === 'custom') return ($from === $to) ? $from : "$from → $to";
    return $names[$range] ?? 'Today';
}

// Resolve the manager-dashboard top filter
$mgrRange = $_GET['range'] ?? 'today';
[$mgrFrom, $mgrTo] = mgrResolveDateRange($mgrRange, $_GET['from'] ?? null, $_GET['to'] ?? null);
$mgrFilterAffId = (int)($_GET['affiliate_id'] ?? 0);
$mgrRangeLbl    = mgrRangeLabel($mgrRange, $mgrFrom, $mgrTo);

// ── AJAX: Unique Clicks counter (scoped to this manager's affiliates) ──────
if (($_GET['ajax'] ?? '') === 'unique_clicks') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    [$from, $to] = mgrResolveDateRange($_GET['range'] ?? 'today', $_GET['from'] ?? null, $_GET['to'] ?? null);
    $ajaxAffId = (int)($_GET['affiliate_id'] ?? 0);
    $scopeIds  = ($ajaxAffId > 0 && in_array($ajaxAffId, $mgAffIds, true)) ? [$ajaxAffId] : $mgAffIds;
    if (empty($scopeIds)) {
        echo json_encode(['count' => 0, 'total' => 0, 'pct' => 0, 'from' => $from, 'to' => $to]);
        exit;
    }
    $ph = implode(',', array_fill(0, count($scopeIds), '?'));
    try {
        $params = array_merge($scopeIds, [$from, $to]);
        $s = $db->prepare("SELECT COUNT(*) FROM clicks WHERE affiliate_id IN ($ph) AND is_unique=1 AND DATE(created_at) BETWEEN ? AND ?");
        $s->execute($params);
        $count = (int)$s->fetchColumn();
        $s2 = $db->prepare("SELECT COUNT(*) FROM clicks WHERE affiliate_id IN ($ph) AND DATE(created_at) BETWEEN ? AND ?");
        $s2->execute($params);
        $total = (int)$s2->fetchColumn();
        echo json_encode([
            'count' => $count,
            'total' => $total,
            'pct'   => $total > 0 ? round($count / $total * 100, 1) : 0,
            'from'  => $from,
            'to'    => $to,
        ]);
    } catch (Exception $e) {
        echo json_encode(['count' => 0, 'total' => 0, 'pct' => 0, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── Period-bound stats (driven by the dashboard top filter) ────────────────
// All queries are scoped to this manager's affiliates. If the filter narrows
// to a single affiliate, that ID must also be in $mgAffIds (otherwise it's
// silently ignored — managers can't peek at affiliates they don't own).
$mgrAffWhitelist = $mgAffIds;
if ($mgrFilterAffId > 0 && !in_array($mgrFilterAffId, $mgAffIds, true)) {
    $mgrFilterAffId = 0;
}
$activeAffIds = $mgrFilterAffId > 0 ? [$mgrFilterAffId] : $mgrAffWhitelist;

$periodClicks = $periodUnique = $periodConvs = $periodFraud = 0;
$periodRevenue = 0.0; // Affiliate Payout
$periodAdvRev  = 0.0; // Advertiser Revenue

if (!empty($activeAffIds)) {
    $ph = implode(',', array_fill(0, count($activeAffIds), '?'));
    $base = array_merge($activeAffIds, [$mgrFrom, $mgrTo]);

    $q = $db->prepare("SELECT COUNT(*) FROM clicks WHERE affiliate_id IN ($ph) AND DATE(created_at) BETWEEN ? AND ?");
    $q->execute($base); $periodClicks = (int)$q->fetchColumn();

    $q = $db->prepare("SELECT COUNT(*) FROM clicks WHERE affiliate_id IN ($ph) AND is_unique=1 AND DATE(created_at) BETWEEN ? AND ?");
    $q->execute($base); $periodUnique = (int)$q->fetchColumn();

    $q = $db->prepare("SELECT COUNT(*) FROM conversions WHERE affiliate_id IN ($ph) AND status NOT IN ('rejected','auto_hidden') AND DATE(created_at) BETWEEN ? AND ?");
    $q->execute($base); $periodConvs = (int)$q->fetchColumn();

    $q = $db->prepare("SELECT COALESCE(SUM(payout),0), COALESCE(SUM(advertiser_payout),0) FROM conversions WHERE affiliate_id IN ($ph) AND status='approved' AND DATE(created_at) BETWEEN ? AND ?");
    $q->execute($base);
    [$periodRevenue, $periodAdvRev] = array_map('floatval', $q->fetch(PDO::FETCH_NUM) ?: [0, 0]);
}
$periodUniquePct = $periodClicks > 0 ? round($periodUnique / $periodClicks * 100, 1) : 0;
$periodNetProfit = $periodAdvRev - $periodRevenue;
$periodMarginPct = $periodAdvRev > 0 ? round($periodNetProfit / $periodAdvRev * 100, 1) : 0;
$periodCR        = $periodClicks > 0 ? round($periodConvs / $periodClicks * 100, 2) : 0;
$periodEPC       = $periodClicks > 0 ? $periodRevenue / $periodClicks : 0;

// Top 5 Performing Affiliates (30d), Top 5 Offers (30d), and Dropping/Dormant Affiliates Alert
$topAffs30d   = [];
$topOffers30d = [];
$droppingAffs = [];
if (!empty($mgAffIds)) {
    $phAll = implode(',', array_fill(0, count($mgAffIds), '?'));
    $stTopA = $db->prepare("SELECT u.id, u.username,
        COUNT(c.id) AS convs,
        COALESCE(SUM(c.payout),0) AS aff_payout,
        COALESCE(SUM(c.advertiser_payout - c.payout),0) AS net_profit
        FROM conversions c
        JOIN users u ON u.id = c.affiliate_id
        WHERE c.affiliate_id IN ($phAll) AND c.status='approved' AND c.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY u.id ORDER BY aff_payout DESC LIMIT 5");
    $stTopA->execute($mgAffIds);
    $topAffs30d = $stTopA->fetchAll();

    $stTopO = $db->prepare("SELECT o.id, o.name,
        COUNT(c.id) AS convs,
        COALESCE(SUM(c.payout),0) AS aff_payout,
        COALESCE(SUM(c.advertiser_payout - c.payout),0) AS net_profit
        FROM conversions c
        JOIN offers o ON o.id = c.offer_id
        WHERE c.affiliate_id IN ($phAll) AND c.status='approved' AND c.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY o.id ORDER BY convs DESC LIMIT 5");
    $stTopO->execute($mgAffIds);
    $topOffers30d = $stTopO->fetchAll();

    // Retention Alert: affiliates whose clicks dropped >= 50% in last 7d vs prior 7d (min 10 prior clicks)
    try {
        $stDrop = $db->prepare("SELECT * FROM (
            SELECT u.id, u.username,
                SUM(CASE WHEN cl.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS clicks_7d,
                SUM(CASE WHEN cl.created_at < DATE_SUB(NOW(), INTERVAL 7 DAY) AND cl.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) THEN 1 ELSE 0 END) AS clicks_prev_7d
            FROM users u
            LEFT JOIN clicks cl ON cl.affiliate_id = u.id AND cl.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
            WHERE u.id IN ($phAll) AND u.status='active'
            GROUP BY u.id, u.username
        ) t
        WHERE t.clicks_prev_7d >= 10 AND t.clicks_7d <= (t.clicks_prev_7d * 0.5)
        ORDER BY (t.clicks_prev_7d - t.clicks_7d) DESC LIMIT 6");
        $stDrop->execute($mgAffIds);
        $droppingAffs = $stDrop->fetchAll();
    } catch (Exception $e) {
        $droppingAffs = [];
    }
}

// Manager Recruit Link
$dashRefCode = trim((string)($user['referral_code'] ?? ''));
$dashRecruitUrl = $dashRefCode !== '' ? (rtrim((string)SITE_URL, '/') . '/register?ref=' . urlencode($dashRefCode)) : '';

// Monthly KPI Targets Progress (This Month) & Manager Leaderboard
$monthRevTarget  = (float)($user['monthly_revenue_target'] ?? 0);
$monthConvTarget = (int)($user['monthly_conv_target'] ?? 0);
$thisMonthAdvRev = 0.0;
$thisMonthConvs  = 0;
if (!empty($mgAffIds)) {
    $phM = implode(',', array_fill(0, count($mgAffIds), '?'));
    $mStart = date('Y-m-01 00:00:00');
    $stMT = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(advertiser_payout),0) AS rev FROM conversions WHERE affiliate_id IN ($phM) AND status='approved' AND created_at >= ?");
    $stMT->execute(array_merge($mgAffIds, [$mStart]));
    $mtRow = $stMT->fetch();
    $thisMonthConvs  = (int)($mtRow['cnt'] ?? 0);
    $thisMonthAdvRev = (float)($mtRow['rev'] ?? 0);
}
$revPct  = $monthRevTarget > 0 ? min(100, round($thisMonthAdvRev / $monthRevTarget * 100, 1)) : 0;
$convPct = $monthConvTarget > 0 ? min(100, round($thisMonthConvs / $monthConvTarget * 100, 1)) : 0;

$leaderboard = [];
try {
    $lbStart = date('Y-m-01 00:00:00');
    $lbStmt = $db->prepare("SELECT m.id, m.username,
        COUNT(c.id) AS month_convs,
        COALESCE(SUM(c.advertiser_payout - c.payout), 0) AS month_profit,
        COALESCE(SUM(c.advertiser_payout), 0) AS month_rev
        FROM users m
        LEFT JOIN users a ON a.manager_id = m.id AND a.role = 'affiliate'
        LEFT JOIN conversions c ON c.affiliate_id = a.id AND c.status = 'approved' AND c.created_at >= ?
        WHERE m.role = 'manager' AND m.status = 'active'
        GROUP BY m.id
        ORDER BY month_profit DESC, month_convs DESC
        LIMIT 10");
    $lbStmt->execute([$lbStart]);
    $leaderboard = $lbStmt->fetchAll();
} catch (Exception $e) {}

$perfLabels = $perfClicks = $perfConversions = [];
$hourlyLabels = $hourlyClicks = [];
$convByStatus = [];

if (!empty($mgAffIds)) {
    $ph = implode(',', array_fill(0, count($mgAffIds), '?'));

    $clicksByDay = [];
    $s3 = $db->prepare("SELECT DATE(created_at) as d, COUNT(*) as cnt FROM clicks WHERE affiliate_id IN ($ph) AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(created_at)");
    $s3->execute($mgAffIds); foreach ($s3->fetchAll() as $r) $clicksByDay[$r['d']] = (int)$r['cnt'];

    $convsByDay = [];
    $s4 = $db->prepare("SELECT DATE(created_at) as d, COUNT(*) as cnt FROM conversions WHERE affiliate_id IN ($ph) AND status!='auto_hidden' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(created_at)");
    $s4->execute($mgAffIds); foreach ($s4->fetchAll() as $r) $convsByDay[$r['d']] = (int)$r['cnt'];

    for ($i = 29; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $perfLabels[]      = date('M j', strtotime($d));
        $perfClicks[]      = $clicksByDay[$d] ?? 0;
        $perfConversions[] = $convsByDay[$d] ?? 0;
    }

    $hourlyByHour = [];
    $s5 = $db->prepare("SELECT HOUR(created_at) as h, COUNT(*) as cnt FROM clicks WHERE affiliate_id IN ($ph) AND DATE(created_at)=CURDATE() GROUP BY HOUR(created_at)");
    $s5->execute($mgAffIds); foreach ($s5->fetchAll() as $r) $hourlyByHour[(int)$r['h']] = (int)$r['cnt'];
    for ($h = 0; $h < 24; $h++) { $hourlyLabels[] = sprintf('%02d:00', $h); $hourlyClicks[] = $hourlyByHour[$h] ?? 0; }

    $s6 = $db->prepare("SELECT status, COUNT(*) as cnt FROM conversions WHERE affiliate_id IN ($ph) AND status!='auto_hidden' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY status");
    $s6->execute($mgAffIds); $convByStatus = array_column($s6->fetchAll(), 'cnt', 'status');
} else {
    for ($i = 29; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $perfLabels[] = date('M j', strtotime($d)); $perfClicks[] = 0; $perfConversions[] = 0; }
    for ($h = 0; $h < 24; $h++) { $hourlyLabels[] = sprintf('%02d:00', $h); $hourlyClicks[] = 0; }
}

$totalAffs = 0; $totalComm = 0.0; $pendingComm = 0.0; $monthComm = 0.0;
$recentAffs = []; $recentComms = [];
try {
    $s = $db->prepare("SELECT COUNT(*) FROM users WHERE manager_id=?"); $s->execute([$mgId]); $totalAffs = (int)$s->fetchColumn();
} catch (Throwable $e) {}
try {
    $s = $db->prepare("SELECT COALESCE(SUM(commission_amount),0) FROM manager_commissions WHERE manager_id=?"); $s->execute([$mgId]); $totalComm = (float)$s->fetchColumn();
    $s = $db->prepare("SELECT COALESCE(SUM(commission_amount),0) FROM manager_commissions WHERE manager_id=? AND status='pending'"); $s->execute([$mgId]); $pendingComm = (float)$s->fetchColumn();
    $s = $db->prepare("SELECT COALESCE(SUM(commission_amount),0) FROM manager_commissions WHERE manager_id=? AND DATE(created_at)>=DATE_SUB(CURDATE(),INTERVAL 30 DAY)"); $s->execute([$mgId]); $monthComm = (float)$s->fetchColumn();
} catch (Throwable $e) {}
$balance = (float)($user['manager_balance'] ?? 0);

try {
    $recentAffs = $db->prepare("SELECT u.*, (SELECT COUNT(*) FROM conversions WHERE affiliate_id=u.id AND status='approved') as convs FROM users u WHERE u.manager_id=? ORDER BY u.created_at DESC LIMIT 5"); $recentAffs->execute([$mgId]); $recentAffs = $recentAffs->fetchAll();
} catch (Throwable $e) { $recentAffs = []; }
try {
    $recentComms = $db->prepare("SELECT mc.*, u.username as affiliate_name, o.name as offer_name FROM manager_commissions mc LEFT JOIN users u ON u.id=mc.affiliate_id LEFT JOIN conversions cv ON cv.id=mc.conversion_id LEFT JOIN offers o ON o.id=cv.offer_id WHERE mc.manager_id=? ORDER BY mc.created_at DESC LIMIT 10"); $recentComms->execute([$mgId]); $recentComms = $recentComms->fetchAll();
} catch (Throwable $e) { $recentComms = []; }
?>

<script>
window.chartData = {
  perf: {
    labels:      <?= json_encode($perfLabels) ?>,
    clicks:      <?= json_encode($perfClicks) ?>,
    conversions: <?= json_encode($perfConversions) ?>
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
    <div class="card-header"><span class="card-title">Conversion Status (30 Days)</span></div>
    <div class="card-body">
      <div class="chart-container" style="height:180px">
        <canvas id="statusChart"></canvas>
      </div>
    </div>
  </div>
</div>

<!-- ── Dashboard filter (date range + affiliate) ─────────────────────────── -->
<form method="get" action="/manager" id="mgrFilterForm"
      style="background:var(--bg-card);border:1px solid var(--border);border-radius:10px;padding:12px 14px;margin-bottom:18px;display:flex;flex-wrap:wrap;align-items:end;gap:10px">
  <div style="flex:1;min-width:160px">
    <label style="display:block;font-size:11px;color:var(--text-muted);margin-bottom:4px;font-weight:600;letter-spacing:.04em;text-transform:uppercase">Date range</label>
    <select name="range" id="mgrRange" class="form-select" style="height:34px;font-size:13px">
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
      <option value="<?= $rkey ?>" <?= $mgrRange === $rkey ? 'selected' : '' ?>><?= $rlabel ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div id="mgrCustomDates" style="display:<?= $mgrRange === 'custom' ? 'flex' : 'none' ?>;gap:8px;flex:1;min-width:240px">
    <div style="flex:1">
      <label style="display:block;font-size:11px;color:var(--text-muted);margin-bottom:4px;font-weight:600;letter-spacing:.04em;text-transform:uppercase">From</label>
      <input type="date" name="from" value="<?= e($mgrRange === 'custom' ? $mgrFrom : '') ?>" class="form-control" style="height:34px;font-size:13px">
    </div>
    <div style="flex:1">
      <label style="display:block;font-size:11px;color:var(--text-muted);margin-bottom:4px;font-weight:600;letter-spacing:.04em;text-transform:uppercase">To</label>
      <input type="date" name="to" value="<?= e($mgrRange === 'custom' ? $mgrTo : '') ?>" class="form-control" style="height:34px;font-size:13px">
    </div>
  </div>
  <div style="flex:1;min-width:200px">
    <label style="display:block;font-size:11px;color:var(--text-muted);margin-bottom:4px;font-weight:600;letter-spacing:.04em;text-transform:uppercase">Affiliate</label>
    <?php
    // Fetch this manager's affiliates for the dropdown
    $mgrAffOpts = [];
    if (!empty($mgAffIds)) {
        $ph = implode(',', array_fill(0, count($mgAffIds), '?'));
        $q = $db->prepare("SELECT id, username FROM users WHERE id IN ($ph) ORDER BY username ASC");
        $q->execute($mgAffIds);
        $mgrAffOpts = $q->fetchAll();
    }
    ?>
    <select name="affiliate_id" class="form-select" style="height:34px;font-size:13px">
      <option value="0">All affiliates</option>
      <?php foreach ($mgrAffOpts as $a): ?>
      <option value="<?= (int)$a['id'] ?>" <?= $mgrFilterAffId === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['username']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="display:flex;gap:6px">
    <button type="submit" class="btn btn-primary" style="height:34px">Apply</button>
    <?php if ($mgrRange !== 'today' || $mgrFilterAffId > 0): ?>
    <a href="/manager" class="btn btn-secondary" style="height:34px;display:inline-flex;align-items:center">Reset</a>
    <?php endif; ?>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('mgrRange');
  var box = document.getElementById('mgrCustomDates');
  if (!sel || !box) return;
  sel.addEventListener('change', function () {
    box.style.display = sel.value === 'custom' ? 'flex' : 'none';
  });
})();
</script>

<div class="stats-grid" style="grid-template-columns:repeat(5,1fr);margin-bottom:14px">
  <?php foreach ([
    ['My Balance', formatMoney($balance), 'green'],
    ['Total Affiliates', number_format($totalAffs), 'cyan'],
    ['This Month', formatMoney($monthComm), 'purple'],
    ['Pending Commission', formatMoney($pendingComm), 'yellow'],
    ['All-Time Commission', formatMoney($totalComm), 'green'],
  ] as [$label, $val, $color]): ?>
  <div class="stat-card"><div class="stat-value" style="font-size:20px;color:var(--<?= $color ?>)"><?= $val ?></div><div class="stat-label"><?= $label ?></div></div>
  <?php endforeach; ?>
</div>

<!-- Period-bound metrics (driven by the filter above) -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:14px">
  <div class="stat-card">
    <div class="stat-value" style="font-size:20px;color:var(--cyan)"><?= number_format($periodClicks) ?></div>
    <div class="stat-label">Clicks <span style="color:var(--text-muted);font-weight:500">(<?= e($mgrRangeLbl) ?>)</span></div>
  </div>
  <div class="stat-card">
    <div class="stat-value" style="font-size:20px;color:#6366f1"><?= number_format($periodUnique) ?></div>
    <div class="stat-label">Unique Clicks <span style="color:var(--text-muted);font-weight:500">(<?= $periodUniquePct ?>%)</span></div>
  </div>
  <div class="stat-card">
    <div class="stat-value" style="font-size:20px;color:var(--green)"><?= number_format($periodConvs) ?></div>
    <div class="stat-label">Conversions <span style="color:var(--text-muted);font-weight:500">(CR <?= $periodCR ?>%)</span></div>
  </div>
  <div class="stat-card">
    <div class="stat-value" style="font-size:20px;color:var(--purple)"><?= formatMoney($periodRevenue) ?></div>
    <div class="stat-label">Affiliate Payout <span style="color:var(--text-muted);font-weight:500">(EPC <?= formatMoney($periodEPC) ?>)</span></div>
  </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="stat-value" style="font-size:20px;color:var(--cyan)"><?= formatMoney($periodAdvRev) ?></div>
    <div class="stat-label">Advertiser Revenue <span style="color:var(--text-muted);font-weight:500">(<?= e($mgrRangeLbl) ?>)</span></div>
  </div>
  <div class="stat-card">
    <div class="stat-value" style="font-size:20px;color:<?= $periodNetProfit >= 0 ? 'var(--green)' : 'var(--red)' ?>"><?= formatMoney($periodNetProfit) ?></div>
    <div class="stat-label">Net Profit <span style="color:var(--text-muted);font-weight:500">(Margin <?= $periodMarginPct ?>%)</span></div>
  </div>
  <div class="stat-card" style="display:flex;flex-direction:column;justify-content:center">
    <div class="stat-label" style="margin-bottom:6px">Recruit Affiliate Link</div>
    <?php if ($dashRecruitUrl): ?>
    <div class="copy-field" style="gap:4px">
      <input type="text" id="dashRecruitInput" class="form-control" value="<?= e($dashRecruitUrl) ?>" readonly style="font-size:11px;font-family:monospace;height:30px">
      <button type="button" class="btn btn-primary btn-xs" data-copy="dashRecruitInput">Copy</button>
    </div>
    <?php else: ?>
    <a href="/manager/affiliates" class="btn btn-secondary btn-xs">Generate Link</a>
    <?php endif; ?>
  </div>
</div>

<?php if ($monthRevTarget > 0 || $monthConvTarget > 0 || count($leaderboard) > 1): ?>
<div class="grid-2" style="margin-bottom:20px">
  <?php if ($monthRevTarget > 0 || $monthConvTarget > 0): ?>
  <div class="card">
    <div class="card-header">
      <span class="card-title">Monthly KPI Targets (<?= date('F Y') ?>)</span>
      <span style="font-size:12px;color:var(--text-muted)">Approved traffic</span>
    </div>
    <div class="card-body" style="display:flex;flex-direction:column;gap:16px">
      <?php if ($monthRevTarget > 0): ?>
      <div>
        <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
          <span>Revenue Target</span>
          <strong><?= formatMoney($thisMonthAdvRev) ?> / <?= formatMoney($monthRevTarget) ?> <span style="color:<?= $revPct >= 100 ? 'var(--green)' : 'var(--cyan)' ?>">(<?= $revPct ?>%)</span></strong>
        </div>
        <div style="height:10px;background:var(--bg-secondary);border-radius:999px;overflow:hidden">
          <div style="height:100%;width:<?= $revPct ?>%;background:linear-gradient(90deg,var(--purple),var(--cyan));border-radius:999px;transition:width .4s ease"></div>
        </div>
      </div>
      <?php endif; ?>
      <?php if ($monthConvTarget > 0): ?>
      <div>
        <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
          <span>Conversion Target</span>
          <strong><?= number_format($thisMonthConvs) ?> / <?= number_format($monthConvTarget) ?> <span style="color:<?= $convPct >= 100 ? 'var(--green)' : 'var(--purple-light)' ?>">(<?= $convPct ?>%)</span></strong>
        </div>
        <div style="height:10px;background:var(--bg-secondary);border-radius:999px;overflow:hidden">
          <div style="height:100%;width:<?= $convPct ?>%;background:linear-gradient(90deg,#10b981,#34d399);border-radius:999px;transition:width .4s ease"></div>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!empty($leaderboard)): ?>
  <div class="card">
    <div class="card-header">
      <span class="card-title">Manager Leaderboard (<?= date('F Y') ?>)</span>
      <span style="font-size:12px;color:var(--text-muted)">Ranked by Net Profit</span>
    </div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Rank</th><th>Manager</th><th>Convs</th><th>Net Profit</th></tr></thead>
        <tbody>
          <?php foreach ($leaderboard as $idx => $lb): $isMe = ((int)$lb['id'] === (int)$mgId); ?>
          <tr <?= $isMe ? 'style="background:rgba(124,58,237,.1)"' : '' ?>>
            <td class="mono fw-600">#<?= $idx + 1 ?></td>
            <td class="cell-primary">
              <?= e($lb['username']) ?>
              <?php if ($isMe): ?><span class="badge badge-purple" style="font-size:10px;margin-left:6px">You</span><?php endif; ?>
            </td>
            <td><?= number_format((int)$lb['month_convs']) ?></td>
            <td class="text-success fw-600"><?= formatMoney((float)$lb['month_profit']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!empty($droppingAffs)): ?>
<div class="card" style="margin-bottom:20px;border-left:3px solid var(--yellow)">
  <div class="card-header">
    <span class="card-title" style="color:var(--yellow)">Retention Alert: Traffic Drop Detected (&ge;50% vs Prior 7 Days)</span>
    <span style="font-size:12px;color:var(--text-muted)">Follow up to prevent churn</span>
  </div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Affiliate</th><th>Prior 7d Clicks</th><th>Last 7d Clicks</th><th>Drop</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($droppingAffs as $da):
          $prev = (int)$da['clicks_prev_7d'];
          $cur  = (int)$da['clicks_7d'];
          $dropPct = $prev > 0 ? round((1 - ($cur / $prev)) * 100) : 0;
        ?>
        <tr>
          <td class="cell-primary"><?= e($da['username']) ?></td>
          <td><?= number_format($prev) ?></td>
          <td style="color:var(--red);font-weight:600"><?= number_format($cur) ?></td>
          <td><span class="badge badge-danger">-<?= $dropPct ?>%</span></td>
          <td><a href="/manager/chat?aff_id=<?= (int)$da['id'] ?>" class="btn btn-warning btn-xs">Follow Up</a></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-bottom:24px">
  <div class="card">
    <div class="card-header"><span class="card-title">Top 5 Performing Affiliates (30d)</span></div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Affiliate</th><th>Convs</th><th>Payout</th><th>Net Profit</th></tr></thead>
        <tbody>
          <?php foreach ($topAffs30d as $ta): ?>
          <tr>
            <td class="cell-primary"><?= e($ta['username']) ?></td>
            <td><?= number_format((int)$ta['convs']) ?></td>
            <td><?= formatMoney((float)$ta['aff_payout']) ?></td>
            <td class="text-success fw-600"><?= formatMoney((float)$ta['net_profit']) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($topAffs30d)): ?><tr><td colspan="4"><div class="empty-state" style="padding:20px"><p>No conversions in the last 30 days.</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <div class="card">
    <div class="card-header"><span class="card-title">Top 5 Offers (30d)</span></div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Offer</th><th>Convs</th><th>Payout</th><th>Net Profit</th></tr></thead>
        <tbody>
          <?php foreach ($topOffers30d as $to): ?>
          <tr>
            <td class="cell-primary"><?= e($to['name']) ?></td>
            <td><?= number_format((int)$to['convs']) ?></td>
            <td><?= formatMoney((float)$to['aff_payout']) ?></td>
            <td class="text-success fw-600"><?= formatMoney((float)$to['net_profit']) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($topOffers30d)): ?><tr><td colspan="4"><div class="empty-state" style="padding:20px"><p>No offer conversions in the last 30 days.</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px">
  <div class="card">
    <div class="card-header"><span class="card-title">My Affiliates</span><a href="/manager/affiliates" class="btn btn-secondary btn-xs">View All</a></div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Affiliate</th><th>Status</th><th>Conversions</th><th>Balance</th></tr></thead>
        <tbody>
          <?php foreach ($recentAffs as $a): ?>
          <tr>
            <td><div class="cell-primary"><?= e($a['username']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($a['email']) ?></div></td>
            <td><span class="badge badge-<?= e($a['status']) ?>"><?= e($a['status']) ?></span></td>
            <td><?= number_format($a['convs']) ?></td>
            <td class="text-success"><?= formatMoney((float)$a['balance']) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($recentAffs)): ?><tr><td colspan="4"><div class="empty-state" style="padding:20px"><p>No affiliates assigned yet.</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <div class="card">
    <div class="card-header"><span class="card-title">Recent Commissions</span><a href="/manager/commissions" class="btn btn-secondary btn-xs">View All</a></div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Affiliate</th><th>Net Profit</th><th>Commission</th><th>Status</th></tr></thead>
        <tbody>
          <?php foreach ($recentComms as $c): ?>
          <tr>
            <td class="cell-primary"><?= e($c['affiliate_name']??'—') ?></td>
            <td><?= formatMoney($c['net_profit']) ?></td>
            <td class="text-success"><?= formatMoney($c['commission_amount']) ?></td>
            <td><span class="badge badge-<?= $c['status']==='paid'?'active':'pending' ?>"><?= e($c['status']) ?></span></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($recentComms)): ?><tr><td colspan="4"><div class="empty-state" style="padding:20px"><p>No commissions yet.</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
