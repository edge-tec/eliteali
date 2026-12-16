<?php
$db = db();
$mgId = $user['id'];

// Lazy-create fraud_score column on conversions if missing (older installs)
try { $db->query("SELECT fraud_score FROM conversions LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE conversions ADD COLUMN fraud_score TINYINT UNSIGNED NOT NULL DEFAULT 0"); } catch (Exception $e2) {} }

// Lazy-create device_name / device_model columns on clicks if missing (older installs)
try { $db->query("SELECT device_name FROM clicks LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE clicks ADD COLUMN device_name VARCHAR(100) DEFAULT NULL AFTER device"); } catch (Exception $e2) {} }
try { $db->query("SELECT device_model FROM clicks LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE clicks ADD COLUMN device_model VARCHAR(100) DEFAULT NULL AFTER device_name"); } catch (Exception $e2) {} }

// Lazy-create traffic_source column on clicks & conversions if missing (older installs)
try { $db->query("SELECT traffic_source FROM clicks LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE clicks ADD COLUMN traffic_source VARCHAR(100) DEFAULT NULL AFTER referer"); } catch (Exception $e2) {} }
try { $db->query("SELECT traffic_source FROM conversions LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE conversions ADD COLUMN traffic_source VARCHAR(100) DEFAULT NULL AFTER device"); } catch (Exception $e2) {} }

// Auto-heal / backfill traffic sources from referer and user-agent
Tracker::backfillTrafficSources();

// Affiliates assigned to this manager
$affListStmt = $db->prepare("SELECT id, username FROM users WHERE manager_id=? AND role='affiliate' ORDER BY username");
$affListStmt->execute([$mgId]);
$myAffiliates = $affListStmt->fetchAll();
$myAffIds = array_column($myAffiliates, 'id');

// Tabs (enforce view_conversions permission)
$canViewConvs = managerHasPerm($user, 'view_conversions');
$validTabs = $canViewConvs
    ? ['performance','clicks','conversions','rejected','pending','offer-reports','affiliate-reports','smartlink-clicks','fraud']
    : ['clicks','smartlink-clicks'];
$tab = $_GET['tab'] ?? ($canViewConvs ? 'performance' : 'clicks');
if (!in_array($tab, $validTabs, true)) $tab = $validTabs[0];

// Filters
$dateFrom    = $_GET['date_from']   ?? date('Y-m-01');
$dateTo      = $_GET['date_to']     ?? date('Y-m-d');
$offerId     = (int)($_GET['offer_id']    ?? 0);
$affiliateId = (int)($_GET['affiliate_id']?? 0);
$country     = trim($_GET['country']      ?? '');
$affSub1     = trim($_GET['aff_sub1']     ?? '');
$trafficSourceFilter = trim($_GET['traffic_source'] ?? '');
$limit       = (int)($_GET['limit']       ?? 100);
$page        = max(1, (int)($_GET['p']    ?? 1));
$search      = trim($_GET['search']       ?? '');
if (!in_array($limit, [25,50,100,250,500])) $limit = 100;
$offset = ($page - 1) * $limit;

// Date presets
$preset = $_GET['preset'] ?? '';
if ($preset) {
    switch ($preset) {
        case 'today':     $dateFrom = date('Y-m-d');              $dateTo = date('Y-m-d'); break;
        case 'yesterday': $dateFrom = date('Y-m-d', strtotime('-1 day')); $dateTo = $dateFrom; break;
        case '7days':     $dateFrom = date('Y-m-d', strtotime('-6 days')); $dateTo = date('Y-m-d'); break;
        case '15days':    $dateFrom = date('Y-m-d', strtotime('-14 days')); $dateTo = date('Y-m-d'); break;
        case 'month':     $dateFrom = date('Y-m-01'); $dateTo = date('Y-m-d'); break;
        case 'lastmonth': $dateFrom = date('Y-m-01', strtotime('first day of last month')); $dateTo = date('Y-m-t', strtotime('last day of last month')); break;
        case '90days':    $dateFrom = date('Y-m-d', strtotime('-89 days')); $dateTo = date('Y-m-d'); break;
        case 'year':      $dateFrom = date('Y-01-01'); $dateTo = date('Y-m-d'); break;
        case 'lastyear':  $dateFrom = (date('Y')-1).'-01-01'; $dateTo = (date('Y')-1).'-12-31'; break;
    }
}

// All offers for dropdown
$allOffers = $db->query("SELECT id, name FROM offers WHERE status='active' ORDER BY name")->fetchAll();

// Limit affiliate dropdown to manager's team
$allAffiliates = $myAffiliates;

// Resolve affiliate scope (manager can ONLY see their team)
$scopeAffIds = $myAffIds;
if ($affiliateId && in_array($affiliateId, $myAffIds)) $scopeAffIds = [$affiliateId];
$scopePlaceholders = empty($scopeAffIds) ? "0" : implode(',', array_fill(0, count($scopeAffIds), '?'));

// Build conversion WHERE
function mgrBuildConvWhere(string $dateFrom, string $dateTo, int $offerId, array $scopeAffIds, string $country, string $affSub1, string $trafficSource, string $search, &$params): string {
    $where = ["c.created_at >= ?", "c.created_at <= ?", "c.status != 'auto_hidden'"];
    $params = [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'];
    if (!empty($scopeAffIds)) {
        $ph = implode(',', array_fill(0, count($scopeAffIds), '?'));
        $where[] = "c.affiliate_id IN ($ph)";
        foreach ($scopeAffIds as $aid) $params[] = $aid;
    } else {
        $where[] = "1=0"; // No team => no data
    }
    if ($offerId)       { $where[] = "c.offer_id = ?";  $params[] = $offerId; }
    if ($country)       { $where[] = "c.country = ?";   $params[] = $country; }
    if ($affSub1)       { $where[] = "c.sub1 = ?";      $params[] = $affSub1; }
    if ($trafficSource) { $where[] = "(c.traffic_source = ? OR cl.traffic_source = ?)"; $params[] = $trafficSource; $params[] = $trafficSource; }
    if ($search)        { $where[] = "(c.click_id LIKE ? OR c.transaction_id LIKE ? OR o.name LIKE ? OR c.traffic_source LIKE ? OR cl.traffic_source LIKE ?)"; $s = "%$search%"; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; }
    return implode(' AND ', $where);
}

// CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="manager_report_' . $tab . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    $convTabs = ['performance','conversions','rejected','pending','fraud'];
    if (in_array($tab, $convTabs)) {
        $statusMap = ['performance'=>null,'conversions'=>'approved','rejected'=>'rejected','pending'=>'pending','fraud'=>null];
        $params = [];
        $extra = '';
        if ($statusMap[$tab]) { $extra = "c.status = ? AND "; $params[] = $statusMap[$tab]; }
        if ($tab === 'fraud') $extra = "(c.is_fraud=1 OR cl.is_fraud=1) AND ";
        $baseWhere = mgrBuildConvWhere($dateFrom, $dateTo, $offerId, $scopeAffIds, $country, $affSub1, $trafficSourceFilter, $search, $p2);
        $params = array_merge($params, $p2);
        $sql = "SELECT c.*, o.name offer_name, u.username aff_username, cl.user_agent cl_ua, cl.traffic_source cl_ts
                FROM conversions c
                LEFT JOIN offers o ON o.id = c.offer_id
                LEFT JOIN users u ON u.id = c.affiliate_id
                LEFT JOIN clicks cl ON cl.click_id = c.click_id
                WHERE {$extra}{$baseWhere} LIMIT 5000";
        $stmt = $db->prepare($sql); $stmt->execute($params); $rows = $stmt->fetchAll();
        fputcsv($out, ['Offer','Affiliate','Click ID','Conv ID','Status','Payout','Traffic Source','Country','Sub1','Sub2','TxnID','Date'], ',', '"', '\\');
        foreach ($rows as $r) {
            $ts = $r['traffic_source'] ?: ($r['cl_ts'] ?? Tracker::detectTrafficSource($r['cl_ua'] ?? null, ['sub1'=>$r['sub1']??'']));
            fputcsv($out, [$r['offer_name'],$r['aff_username'],$r['click_id'],$r['id'],$r['status'],$r['payout'],$ts,$r['country'],$r['sub1'],$r['sub2'],$r['transaction_id'],$r['created_at']], ',', '"', '\\');
        }
    } elseif ($tab === 'clicks') {
        fputcsv($out, ['Click ID','Aff Click ID','Offer','Affiliate','Traffic Source','IP','Country','OS','Browser','Device','Sub1','Sub2','Unique','Converted','Date'], ',', '"', '\\');
        if (!empty($scopeAffIds)) {
            $ph = implode(',', array_fill(0, count($scopeAffIds), '?'));
            $params = array_merge($scopeAffIds, [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
            $extra = '';
            if ($offerId) { $extra .= ' AND cl.offer_id=?'; $params[] = $offerId; }
            if ($country) { $extra .= ' AND cl.country=?'; $params[] = $country; }
            if ($affSub1) { $extra .= ' AND cl.sub1=?'; $params[] = $affSub1; }
            if ($trafficSourceFilter) { $extra .= ' AND cl.traffic_source=?'; $params[] = $trafficSourceFilter; }
            $stmt = $db->prepare("SELECT cl.*, o.name offer_name, u.username aff_username FROM clicks cl LEFT JOIN offers o ON o.id=cl.offer_id LEFT JOIN users u ON u.id=cl.affiliate_id WHERE cl.affiliate_id IN ($ph) AND cl.created_at>=? AND cl.created_at<=?{$extra} LIMIT 5000");
            $stmt->execute($params); $rows = $stmt->fetchAll();
            foreach ($rows as $r) {
                $ts = $r['traffic_source'] ?: Tracker::detectTrafficSource($r['user_agent'] ?? null, ['sub1'=>$r['sub1']??''], $r['smartlink_id']??null);
                fputcsv($out, [$r['click_id'],$r['aff_click_id'] ?? '',$r['offer_name'],$r['aff_username'],$ts,$r['ip'],$r['country'],$r['os'],$r['browser'],$r['device'],$r['sub1'],$r['sub2'],$r['is_unique']?'Yes':'No',$r['converted']?'Yes':'No',$r['created_at']], ',', '"', '\\');
            }
        }
    }
    fclose($out);
    exit;
}

// Fetch data per tab
$rows = []; $totalCount = $totalClicks = $totalConvs = 0; $totalRowCount = 0;
$convTabs = ['performance','conversions','rejected','pending'];

if (in_array($tab, $convTabs)) {
    $statusMap = ['performance'=>null,'conversions'=>'approved','rejected'=>'rejected','pending'=>'pending'];
    $statusFilter = $statusMap[$tab];
    $whereParams = [];
    if ($statusFilter) $whereParams[] = $statusFilter;
    $baseWhere = mgrBuildConvWhere($dateFrom, $dateTo, $offerId, $scopeAffIds, $country, $affSub1, $trafficSourceFilter, $search, $p2);
    $whereParams = array_merge($whereParams, $p2);
    $statusClause = $statusFilter ? "c.status = ? AND " : "";

    // Total count for pagination
    $cntStmt = $db->prepare("SELECT COUNT(*) FROM conversions c LEFT JOIN offers o ON o.id=c.offer_id LEFT JOIN users u ON u.id=c.affiliate_id LEFT JOIN clicks cl ON cl.click_id=c.click_id WHERE {$statusClause}{$baseWhere}");
    $cntStmt->execute($whereParams);
    $totalRowCount = (int)$cntStmt->fetchColumn();

    $sql = "SELECT c.*, o.name offer_name, u.username aff_username, cl.os cl_os, cl.browser cl_browser, cl.device cl_device, cl.device_name cl_device_name, cl.device_model cl_device_model, cl.sub1 cl_sub1, cl.sub2 cl_sub2
            FROM conversions c
            LEFT JOIN offers o ON o.id=c.offer_id
            LEFT JOIN users u ON u.id=c.affiliate_id
            LEFT JOIN clicks cl ON cl.click_id=c.click_id
            WHERE {$statusClause}{$baseWhere}
            ORDER BY c.created_at DESC LIMIT ? OFFSET ?";
    $whereParams[] = $limit;
    $whereParams[] = $offset;
    $stmt = $db->prepare($sql);
    $stmt->execute($whereParams);
    $rows = $stmt->fetchAll();

    $statParams = array_slice($whereParams, 0, -2);
    $statSql = "SELECT COUNT(*) cnt FROM conversions c LEFT JOIN offers o ON o.id=c.offer_id LEFT JOIN users u ON u.id=c.affiliate_id LEFT JOIN clicks cl ON cl.click_id=c.click_id WHERE {$statusClause}{$baseWhere}";
    $statStmt = $db->prepare($statSql);
    $statStmt->execute($statParams);
    $totalCount = (int)$statStmt->fetchColumn();

} elseif ($tab === 'fraud') {
    $whereParams = [];
    $baseWhere = mgrBuildConvWhere($dateFrom, $dateTo, $offerId, $scopeAffIds, $country, $affSub1, $trafficSourceFilter, $search, $p2);
    $whereParams = array_merge($whereParams, $p2);
    $sql = "SELECT c.*, o.name offer_name, u.username aff_username, cl.fraud_reason cl_fraud_reason, c.fraud_score cl_fraud_score
            FROM conversions c
            LEFT JOIN offers o ON o.id=c.offer_id
            LEFT JOIN users u ON u.id=c.affiliate_id
            LEFT JOIN clicks cl ON cl.click_id=c.click_id
            WHERE (c.is_fraud=1 OR cl.is_fraud=1) AND {$baseWhere}
            ORDER BY c.created_at DESC LIMIT ?";
    $whereParams[] = $limit;
    $stmt = $db->prepare($sql); $stmt->execute($whereParams); $rows = $stmt->fetchAll();
    $totalCount = count($rows);

} elseif ($tab === 'clicks') {
    $params = [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'];
    $extra = '';
    if (!empty($scopeAffIds)) {
        $ph = implode(',', array_fill(0, count($scopeAffIds), '?'));
        $extra = " AND cl.affiliate_id IN ($ph)";
        foreach ($scopeAffIds as $aid) $params[] = $aid;
    } else { $extra = ' AND 1=0'; }
    if ($offerId)  { $extra .= ' AND cl.offer_id=?'; $params[] = $offerId; }
    if ($country)  { $extra .= ' AND cl.country=?'; $params[] = $country; }
    if ($affSub1)  { $extra .= ' AND cl.sub1=?'; $params[] = $affSub1; }
    if ($trafficSourceFilter) { $extra .= ' AND cl.traffic_source=?'; $params[] = $trafficSourceFilter; }
    if ($search)   { $extra .= ' AND (cl.click_id LIKE ? OR cl.ip LIKE ?)'; $s="%$search%"; $params[]=$s; $params[]=$s; }

    $cntStmt = $db->prepare("SELECT COUNT(*) FROM clicks cl WHERE cl.created_at>=? AND cl.created_at<=?{$extra}");
    $cntStmt->execute($params);
    $totalRowCount = (int)$cntStmt->fetchColumn();

    $params[] = $limit;
    $params[] = $offset;
    $stmt = $db->prepare("SELECT cl.*, o.name offer_name, u.username aff_username FROM clicks cl LEFT JOIN offers o ON o.id=cl.offer_id LEFT JOIN users u ON u.id=cl.affiliate_id WHERE cl.created_at>=? AND cl.created_at<=?{$extra} ORDER BY cl.created_at DESC LIMIT ? OFFSET ?");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $totalCount = $totalRowCount;

} elseif ($tab === 'offer-reports') {
    $params = [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'];
    $extra = '';
    $extra2 = '';
    if (!empty($scopeAffIds)) {
        $ph = implode(',', array_fill(0, count($scopeAffIds), '?'));
        $extra = " AND cl.affiliate_id IN ($ph)";
        foreach ($scopeAffIds as $aid) $params[] = $aid;
        $params[] = $dateFrom.' 00:00:00';
        $params[] = $dateTo.' 23:59:59';
        $extra2 = " AND c.affiliate_id IN ($ph)";
        foreach ($scopeAffIds as $aid) $params[] = $aid;
    } else {
        $extra = ' AND 1=0';
        $params[] = $dateFrom.' 00:00:00';
        $params[] = $dateTo.' 23:59:59';
        $extra2 = ' AND 1=0';
    }

    if ($offerId) { $extra2 .= ' AND c.offer_id=?'; $params[] = $offerId; }

    $stmt = $db->prepare("SELECT o.id, o.name, o.category,
        COUNT(DISTINCT cl.id) total_clicks,
        COUNT(DISTINCT c.id) total_convs,
        COUNT(DISTINCT c.affiliate_id) aff_count
        FROM offers o
        LEFT JOIN clicks cl ON cl.offer_id=o.id AND cl.created_at>=? AND cl.created_at<=?{$extra}
        LEFT JOIN conversions c ON c.offer_id=o.id AND c.status!='auto_hidden' AND c.created_at>=? AND c.created_at<=?{$extra2}
        GROUP BY o.id HAVING (total_clicks>0 OR total_convs>0) ORDER BY total_convs DESC LIMIT ?");
    $params[] = $limit;
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $totalCount = count($rows);

} elseif ($tab === 'affiliate-reports') {
    if (empty($scopeAffIds)) { $rows = []; }
    else {
        $ph = implode(',', array_fill(0, count($scopeAffIds), '?'));
        $params = array_merge([$dateFrom.' 00:00:00', $dateTo.' 23:59:59'], $scopeAffIds, [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'], $scopeAffIds);
        $params[] = $limit;
        $stmt = $db->prepare("SELECT u.id, u.username, u.email, u.country,
            COUNT(DISTINCT cl.id) total_clicks,
            COUNT(DISTINCT c.id) total_convs,
            COUNT(DISTINCT CASE WHEN c.status='approved' THEN c.id END) approved_convs,
            COUNT(DISTINCT CASE WHEN c.status='pending' THEN c.id END) pending_convs,
            COUNT(DISTINCT CASE WHEN c.status='rejected' THEN c.id END) rejected_convs,
            COUNT(DISTINCT c.offer_id) offer_count
            FROM users u
            LEFT JOIN clicks cl ON cl.affiliate_id=u.id AND cl.created_at>=? AND cl.created_at<=? AND cl.affiliate_id IN ($ph)
            LEFT JOIN conversions c ON c.affiliate_id=u.id AND c.status!='auto_hidden' AND c.created_at>=? AND c.created_at<=? AND c.affiliate_id IN ($ph)
            WHERE u.id IN (" . implode(',', array_map('intval', $scopeAffIds)) . ")
            GROUP BY u.id ORDER BY total_convs DESC LIMIT ?");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    }
    $totalCount = count($rows);

} elseif ($tab === 'smartlink-clicks') {
    $params = [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'];
    $extra = '';
    if (!empty($scopeAffIds)) {
        $ph = implode(',', array_fill(0, count($scopeAffIds), '?'));
        $extra = " AND cl.affiliate_id IN ($ph)";
        foreach ($scopeAffIds as $aid) $params[] = $aid;
    } else { $extra = ' AND 1=0'; }
    $params[] = $limit;
    $stmt = $db->prepare("SELECT cl.*, sl.name sl_name, sl.slug sl_slug, o.name offer_name, u.username aff_username
        FROM clicks cl
        LEFT JOIN smartlinks sl ON sl.id=cl.smartlink_id
        LEFT JOIN offers o ON o.id=cl.offer_id
        LEFT JOIN users u ON u.id=cl.affiliate_id
        WHERE cl.smartlink_id IS NOT NULL AND cl.created_at>=? AND cl.created_at<=?{$extra}
        ORDER BY cl.created_at DESC LIMIT ?");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $totalCount = count($rows);
}

$totalPages = $totalRowCount > 0 ? (int)ceil($totalRowCount / $limit) : 1;
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Reports</h1>
    <p>Performance reports for your team. <?= count($myAffiliates) ?> affiliate<?= count($myAffiliates)==1?'':'s' ?> assigned.</p>
  </div>
  <div class="page-header-right">
    <a href="?<?= http_build_query(array_merge($_GET, ['export'=>'csv'])) ?>" class="btn btn-secondary btn-sm">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
      Export CSV
    </a>
  </div>
</div>

<!-- Date Presets -->
<div class="report-presets">
  <?php
  $presets = ['today'=>'Today','yesterday'=>'Yesterday','7days'=>'Last 7 Days','15days'=>'Last 15 Days','month'=>'This Month','lastmonth'=>'Last Month','90days'=>'Last 90 Days','year'=>'This Year','lastyear'=>'Last Year'];
  foreach ($presets as $k => $v):
    $active = ($preset === $k) ? ' preset-active' : '';
  ?>
  <a href="?<?= http_build_query(array_merge($_GET, ['preset'=>$k, 'date_from'=>'', 'date_to'=>''])) ?>" class="preset-btn<?= $active ?>"><?= $v ?></a>
  <?php endforeach; ?>
</div>

<!-- Filter Form -->
<form method="GET" action="/manager/reports" class="report-filter-form">
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <div class="filter-grid">
    <div class="filter-item"><label>From</label><input type="date" name="date_from" value="<?= e($dateFrom) ?>" class="form-control"></div>
    <div class="filter-item"><label>To</label><input type="date" name="date_to" value="<?= e($dateTo) ?>" class="form-control"></div>
    <div class="filter-item">
      <label>Offer</label>
      <select name="offer_id" class="form-control">
        <option value="">All Offers</option>
        <?php foreach ($allOffers as $o): ?>
        <option value="<?= $o['id'] ?>" <?= $offerId==$o['id']?'selected':'' ?>><?= e($o['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item">
      <label>Affiliate</label>
      <select name="affiliate_id" class="form-control">
        <option value="">All My Affiliates</option>
        <?php foreach ($allAffiliates as $a): ?>
        <option value="<?= $a['id'] ?>" <?= $affiliateId==$a['id']?'selected':'' ?>><?= e($a['username']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item"><label>Country</label><input type="text" name="country" value="<?= e($country) ?>" class="form-control" placeholder="e.g. US"></div>
    <div class="filter-item"><label>Sub1</label><input type="text" name="aff_sub1" value="<?= e($affSub1) ?>" class="form-control" placeholder="Sub1 value"></div>
    <div class="filter-item">
      <label>Traffic Source</label>
      <select name="traffic_source" class="form-control">
        <option value="">All Traffic Sources</option>
        <?php foreach (['Facebook','Google','TikTok','Telegram','Twitter / X','YouTube','Pinterest','LinkedIn','Reddit','Bing','Yahoo','Yandex','Email','Direct','SmartLink','API','Unknown'] as $src): ?>
        <option value="<?= $src ?>" <?= $trafficSourceFilter===$src?'selected':'' ?>><?= $src ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item">
      <label>Limit</label>
      <select name="limit" class="form-control">
        <?php foreach ([25,50,100,250,500] as $l): ?><option value="<?= $l ?>" <?= $limit==$l?'selected':'' ?>><?= $l ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item filter-search"><label>Search</label><input type="text" name="search" value="<?= e($search) ?>" class="form-control" placeholder="Click ID, Offer name..."></div>
    <div class="filter-item filter-apply"><label>&nbsp;</label><button type="submit" class="btn btn-primary">Apply Filters</button></div>
  </div>
</form>

<!-- Tabs -->
<div class="report-tabs">
  <?php
  $tabs = $canViewConvs ? [
    'performance'        => 'Performance',
    'clicks'             => 'Clicks',
    'conversions'        => 'Conversions',
    'rejected'           => 'Rejected',
    'pending'            => 'Pending',
    'fraud'              => 'Fraud',
    'offer-reports'      => 'Offer Reports',
    'affiliate-reports'  => 'Affiliate Reports',
    'smartlink-clicks'   => 'SmartLink Report',
  ] : [
    'clicks'             => 'Clicks',
    'smartlink-clicks'   => 'SmartLink Report',
  ];
  foreach ($tabs as $k => $v):
    $q = http_build_query(array_merge($_GET, ['tab'=>$k, 'p'=>1]));
  ?>
  <a href="?<?= $q ?>" class="report-tab<?= $tab===$k?' active':'' ?>"><?= $v ?></a>
  <?php endforeach; ?>
</div>

<!-- Stats Bar (no Revenue/Profit for Manager) -->
<?php if (in_array($tab, $convTabs) || $tab === 'fraud'): ?>
<div class="stats-bar">
  <div class="stat-item"><div class="stat-label">CONVERSIONS</div><div class="stat-value"><?= number_format($totalCount) ?></div></div>
</div>
<?php elseif ($tab === 'clicks'): ?>
<div class="stats-bar">
  <div class="stat-item"><div class="stat-label">TOTAL CLICKS</div><div class="stat-value"><?= number_format($totalCount) ?></div></div>
</div>
<?php endif; ?>

<!-- Table -->
<div class="card" style="margin-top:12px">
  <div class="card-header"><span class="card-title"><?= $tabs[$tab] ?></span><span style="font-size:12px;color:var(--text-muted)"><?= number_format($totalRowCount ?: $totalCount) ?> records</span></div>
  <div class="table-wrapper" style="overflow-x:auto">

  <?php if (in_array($tab, $convTabs) || $tab === 'fraud'): ?>
    <table class="data-table report-table">
      <thead><tr>
        <?php if ($tab==='fraud'): ?><th>FRAUD SCORE</th><th>REASON</th><?php endif; ?>
        <th>OFFER</th><th>AFFILIATE</th><th>TRAFFIC SOURCE</th><th>CLICK ID</th><th>CONV ID</th>
        <th>SUB1</th><th>SUB2</th><th>STATUS</th><th>COUNTRY</th>
        <th>OS</th><th>BROWSER</th><th>DEVICE</th><th>DEVICE NAME</th><th>DEVICE MODEL</th><th>DATE</th>
      </tr></thead>
      <tbody>
        <?php foreach ($rows as $r):
          $statusClass = ['approved'=>'success','pending'=>'warning','rejected'=>'danger','auto_hidden'=>'secondary'][$r['status']] ?? 'secondary';
          $fraudScore = (int)($r['cl_fraud_score'] ?? 0);
          $fraudColor = $fraudScore >= 70 ? 'var(--red)' : ($fraudScore >= 40 ? 'var(--yellow)' : 'var(--text-muted)');
        ?>
        <tr>
          <?php if ($tab==='fraud'): ?>
          <td><strong style="color:<?= $fraudColor ?>"><?= $fraudScore ?></strong></td>
          <td style="font-size:11px;color:var(--text-muted);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($r['cl_fraud_reason']??'') ?>"><?= e($r['cl_fraud_reason'] ?? '—') ?></td>
          <?php endif; ?>
          <td class="cell-primary"><?= e($r['offer_name'] ?? '—') ?></td>
          <td><?= e($r['aff_username'] ?? '—') ?></td>
          <td>
            <?php
              $ts = $r['traffic_source'] ?? '';
              if (empty($ts) || strtolower($ts) === 'unknown') $ts = $r['cl_traffic_source'] ?? '';
              if (empty($ts) || strtolower($ts) === 'unknown') $ts = Tracker::detectTrafficSource($r['cl_referer'] ?? null, ['sub1'=>$r['sub1']??$r['cl_sub1']??'', 'sub2'=>$r['sub2']??$r['cl_sub2']??''], $r['smartlink_id']??null);
            ?>
            <span class="badge badge-info" style="font-weight:600"><?= e($ts) ?></span>
          </td>
          <td class="mono" style="font-size:11px"><?= e(substr($r['click_id'] ?? '—', 0, 12)) ?>…</td>
          <td class="mono"><?= $r['id'] ?></td>
          <td><?= e($r['sub1'] ?? $r['cl_sub1'] ?? '—') ?></td>
          <td><?= e($r['sub2'] ?? $r['cl_sub2'] ?? '—') ?></td>
          <td><span class="badge badge-<?= $statusClass ?>"><?= e($r['status']) ?></span></td>
          <td><strong><?= e($r['country'] ?? '—') ?></strong></td>
          <td><?= e($r['cl_os'] ?? '—') ?></td>
          <td><?= e($r['cl_browser'] ?? '—') ?></td>
          <td><?= e($r['cl_device'] ?? '—') ?></td>
          <td><?= e($r['cl_device_name'] ?? '—') ?></td>
          <td><?= e($r['cl_device_model'] ?? '—') ?></td>
          <td class="text-muted" style="font-size:11px"><?= e($r['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="<?= $tab==='fraud'?17:15 ?>"><div class="empty-state" style="padding:32px"><p>No records found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

  <?php elseif ($tab === 'clicks'): ?>
    <table class="data-table report-table">
      <thead><tr>
        <th>CLICK ID</th><th>OFFER</th><th>AFFILIATE</th><th>TRAFFIC SOURCE</th><th>IP</th><th>COUNTRY</th>
        <th>OS</th><th>BROWSER</th><th>DEVICE</th><th>SUB1</th><th>SUB2</th>
        <th>UNIQUE</th><th>CONVERTED</th><th>DATE</th>
      </tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td class="mono" style="font-size:11px"><?= e($r['click_id']) ?></td>
          <td><?= e($r['offer_name'] ?? '—') ?></td>
          <td><?= e($r['aff_username'] ?? '—') ?></td>
          <td><span class="badge badge-info" style="font-weight:600"><?= e(($r['traffic_source'] ?? '') ?: Tracker::detectTrafficSource($r['user_agent'] ?? ($r['referer'] ?? null), ['sub1'=>$r['sub1']??''], $r['smartlink_id']??null)) ?></span></td>
          <td class="mono" style="font-size:11px"><?= e($r['ip']) ?></td>
          <td><strong><?= e($r['country'] ?? '—') ?></strong></td>
          <td><?= e($r['os'] ?? '—') ?></td>
          <td><?= e($r['browser'] ?? '—') ?></td>
          <td><?= e($r['device'] ?? '—') ?></td>
          <td><?= e($r['sub1'] ?? '—') ?></td>
          <td><?= e($r['sub2'] ?? '—') ?></td>
          <td><?= $r['is_unique'] ? '<span class="badge badge-success">Yes</span>' : '<span class="badge badge-secondary">No</span>' ?></td>
          <td><?= $r['converted'] ? '<span class="badge badge-success">Yes</span>' : '—' ?></td>
          <td class="text-muted" style="font-size:11px"><?= e($r['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="13"><div class="empty-state" style="padding:32px"><p>No clicks found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

  <?php elseif ($tab === 'offer-reports'): ?>
    <table class="data-table report-table">
      <thead><tr><th>OFFER</th><th>CATEGORY</th><th>CLICKS</th><th>CONVERSIONS</th><th>AFFILIATES</th><th>CR</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r):
          $cr = $r['total_clicks'] > 0 ? round($r['total_convs'] / $r['total_clicks'] * 100, 2) : 0;
        ?>
        <tr>
          <td class="cell-primary"><?= e($r['name']) ?></td>
          <td><?= e($r['category'] ?? '—') ?></td>
          <td><?= number_format($r['total_clicks']) ?></td>
          <td><?= number_format($r['total_convs']) ?></td>
          <td><?= $r['aff_count'] ?></td>
          <td><?= $cr ?>%</td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No data.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

  <?php elseif ($tab === 'affiliate-reports'): ?>
    <table class="data-table report-table">
      <thead><tr><th>AFFILIATE</th><th>EMAIL</th><th>COUNTRY</th><th>CLICKS</th><th>CONVS</th><th>APPROVED</th><th>PENDING</th><th>REJECTED</th><th>OFFERS</th><th>CR</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r):
          $cr = $r['total_clicks'] > 0 ? round($r['total_convs'] / $r['total_clicks'] * 100, 2) : 0;
        ?>
        <tr>
          <td class="cell-primary"><?= e($r['username']) ?></td>
          <td style="font-size:11px;color:var(--text-muted)"><?= e($r['email']) ?></td>
          <td><strong><?= e($r['country'] ?? '—') ?></strong></td>
          <td><?= number_format($r['total_clicks']) ?></td>
          <td><?= number_format($r['total_convs']) ?></td>
          <td class="text-success"><?= number_format($r['approved_convs']) ?></td>
          <td class="text-warning"><?= number_format($r['pending_convs']) ?></td>
          <td class="text-danger"><?= number_format($r['rejected_convs']) ?></td>
          <td><?= number_format($r['offer_count']) ?></td>
          <td><?= $cr ?>%</td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="10"><div class="empty-state" style="padding:32px"><p>No team data.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

  <?php elseif ($tab === 'smartlink-clicks'): ?>
    <table class="data-table report-table">
      <thead><tr><th>CLICK ID</th><th>SMARTLINK</th><th>OFFER</th><th>AFFILIATE</th><th>COUNTRY</th><th>DEVICE</th><th>DATE</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td class="mono" style="font-size:11px"><?= e(substr($r['click_id']??'—',0,14)) ?></td>
          <td><?= e($r['sl_name'] ?? '—') ?></td>
          <td><?= e($r['offer_name'] ?? '—') ?></td>
          <td><?= e($r['aff_username'] ?? '—') ?></td>
          <td><strong><?= e($r['country'] ?? '—') ?></strong></td>
          <td><?= e($r['device'] ?? '—') ?></td>
          <td class="text-muted" style="font-size:11px"><?= e($r['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No SmartLink clicks.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  <?php endif; ?>

  </div>
</div>

<?php if ($totalPages > 1): ?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:18px;flex-wrap:wrap">
  <?php for ($i = max(1, $page - 4); $i <= min($totalPages, $page + 4); $i++): ?>
  <a href="?<?= http_build_query(array_merge($_GET, ['p'=>$i])) ?>" class="btn btn-<?= $i===$page?'primary':'secondary' ?> btn-sm"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<style>
.report-presets { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:14px; }
.preset-btn { padding:5px 12px; border-radius:6px; font-size:12px; font-weight:500; background:var(--bg-secondary); color:var(--text-secondary); text-decoration:none; border:1px solid var(--border); transition:all .15s; }
.preset-btn:hover { background:var(--bg-tertiary); color:var(--text-primary); }
.preset-active { background:var(--primary)!important; color:#fff!important; border-color:var(--primary)!important; }
.report-filter-form { background:var(--bg-card); border:1px solid var(--border); border-radius:10px; padding:16px 20px; margin-bottom:14px; }
.filter-grid { display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end; }
.filter-item { display:flex; flex-direction:column; gap:4px; min-width:130px; flex:1; }
.filter-item label { font-size:11px; font-weight:600; color:var(--text-muted); text-transform:uppercase; letter-spacing:.4px; }
.filter-search { flex:2; min-width:200px; }
.filter-apply { flex:0 0 auto; min-width:auto; }
.report-tabs { display:flex; flex-wrap:wrap; gap:0; border-bottom:2px solid var(--border); overflow-x:auto; }
.report-tab { padding:10px 16px; font-size:13px; font-weight:500; color:var(--text-secondary); text-decoration:none; white-space:nowrap; border-bottom:2px solid transparent; margin-bottom:-2px; transition:all .15s; }
.report-tab:hover { color:var(--text-primary); background:var(--bg-secondary); }
.report-tab.active { color:var(--primary); border-bottom-color:var(--primary); font-weight:600; }
.stats-bar { display:flex; flex-wrap:wrap; gap:0; background:var(--bg-card); border:1px solid var(--border); border-top:none; }
.stat-item { flex:1; min-width:100px; padding:16px 20px; border-right:1px solid var(--border); text-align:center; }
.stat-item:last-child { border-right:none; }
.stat-label { font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase; letter-spacing:.6px; margin-bottom:6px; }
.stat-value { font-size:20px; font-weight:700; color:var(--text-primary); }
.report-table th { white-space:nowrap; font-size:10px; letter-spacing:.4px; }
.report-table td { font-size:12px; vertical-align:middle; }
</style>
