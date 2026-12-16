<?php
$db = db();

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

// --- Active Tab ---
$tab = $_GET['tab'] ?? 'performance';
$validTabs = ['performance','clicks','conversions','rejected','pending','autohide','fraud','offer-reports','affiliate-reports','postback-log','smartlink-clicks','smartlink-conversions','smartlink-affiliates'];
if (!in_array($tab, $validTabs)) $tab = 'performance';

// --- Filters ---
$dateFrom   = $_GET['date_from']   ?? date('Y-m-01');
$dateTo     = $_GET['date_to']     ?? date('Y-m-d');
$offerId    = (int)($_GET['offer_id']    ?? 0);
$affiliateId= (int)($_GET['affiliate_id']?? 0);
$affCode    = trim($_GET['aff_code']     ?? '');
$country    = trim($_GET['country']      ?? '');
$affSub1    = trim($_GET['aff_sub1']     ?? '');
$trafficSourceFilter = trim($_GET['traffic_source'] ?? '');
$limit      = (int)($_GET['limit']       ?? 100);
$search     = trim($_GET['search']       ?? '');
if (!in_array($limit, [25,50,100,250,500])) $limit = 100;

// --- Date presets ---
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

// --- Load filter dropdowns ---
$allOffers = $db->query("SELECT id, name FROM offers ORDER BY name")->fetchAll();
$allAffiliates = $db->query("SELECT id, username FROM users WHERE role='affiliate' ORDER BY username")->fetchAll();

// --- Build base WHERE for conversions tabs ---
function buildConvWhere(string $dateFrom, string $dateTo, int $offerId, int $affiliateId, string $affCode, string $country, string $affSub1, string $trafficSource, string $search, &$params): string {
    $where = ["c.created_at >= ?", "c.created_at <= ?"];
    $params = [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'];
    if ($offerId)       { $where[] = "c.offer_id = ?";     $params[] = $offerId; }
    if ($affiliateId)   { $where[] = "c.affiliate_id = ?"; $params[] = $affiliateId; }
    if ($affCode)       { $where[] = "cl.sub1 = ?";        $params[] = $affCode; }
    if ($country)       { $where[] = "c.country = ?";      $params[] = $country; }
    if ($affSub1)       { $where[] = "c.sub1 = ?";         $params[] = $affSub1; }
    if ($trafficSource) { $where[] = "(c.traffic_source = ? OR cl.traffic_source = ?)"; $params[] = $trafficSource; $params[] = $trafficSource; }
    if ($search)        { $where[] = "(c.click_id LIKE ? OR c.transaction_id LIKE ? OR o.name LIKE ? OR c.traffic_source LIKE ? OR cl.traffic_source LIKE ?)"; $s = "%$search%"; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; }
    return implode(' AND ', $where);
}

// --- Export CSV ---
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="report_' . $tab . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    // Build appropriate export per tab - conversions tabs
    $convTabs = ['performance','conversions','rejected','pending','autohide'];
    if (in_array($tab, $convTabs)) {
        $statusMap = ['performance'=>null,'conversions'=>'approved','rejected'=>'rejected','pending'=>'pending','autohide'=>'auto_hidden'];
        $statusFilter = $statusMap[$tab];
        $params = [];
        $extra = $statusFilter ? "c.status = ? AND " : "";
        if ($statusFilter) $params[] = $statusFilter;
        $baseWhere = buildConvWhere($dateFrom, $dateTo, $offerId, $affiliateId, $affCode, $country, $affSub1, $trafficSourceFilter, $search, $p2);
        $params = array_merge($params, $p2);
        $sql = "SELECT c.*, o.name offer_name, u.username aff_username, cl.user_agent cl_ua, cl.os cl_os, cl.browser cl_browser, cl.device cl_device, cl.traffic_source cl_ts, cl.fraud_reason cl_fraud, cl.sub1 cl_sub1, cl.sub2 cl_sub2
                FROM conversions c
                LEFT JOIN offers o ON o.id = c.offer_id
                LEFT JOIN users u ON u.id = c.affiliate_id
                LEFT JOIN clicks cl ON cl.click_id = c.click_id
                WHERE {$extra}{$baseWhere} LIMIT 5000";
        $stmt = $db->prepare($sql); $stmt->execute($params); $rows = $stmt->fetchAll();
        fputcsv($out, ['Offer','Affiliate','Click ID','Conv ID','Status','Payout','Revenue','Profit','Traffic Source','Country','OS','Browser','Sub1','Sub2','TxnID','Postback','Converted At'], ',', '"', '\\');
        foreach ($rows as $r) {
            $profit = round(($r['advertiser_payout'] ?? 0) - $r['payout'], 4);
            $ts = $r['traffic_source'] ?: ($r['cl_ts'] ?? Tracker::detectTrafficSource($r['cl_ua'] ?? null, ['sub1'=>$r['sub1']??'']));
            fputcsv($out, [$r['offer_name'],$r['aff_username'],$r['click_id'],$r['id'],$r['status'],$r['payout'],$r['advertiser_payout']??0,$profit,$ts,$r['country'],$r['cl_os'],$r['cl_browser'],$r['sub1'],$r['sub2'],$r['transaction_id'],$r['postback_fired']?'Yes':'No',$r['created_at']], ',', '"', '\\');
        }
    } elseif ($tab === 'clicks') {
        $params = [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'];
        if ($offerId)     { $extra[] = "cl.offer_id=?"; $params[] = $offerId; }
        if ($affiliateId) { $extra[] = "cl.affiliate_id=?"; $params[] = $affiliateId; }
        if ($trafficSourceFilter) { $extra[] = "(cl.traffic_source=?)"; $params[] = $trafficSourceFilter; }
        $extraStr = isset($extra) ? ' AND '.implode(' AND ',$extra) : '';
        $stmt = $db->prepare("SELECT cl.*, o.name offer_name, u.username aff_username FROM clicks cl LEFT JOIN offers o ON o.id=cl.offer_id LEFT JOIN users u ON u.id=cl.affiliate_id WHERE cl.created_at>=? AND cl.created_at<=?{$extraStr} LIMIT 5000");
        $stmt->execute($params); $rows = $stmt->fetchAll();
        fputcsv($out, ['Click ID','Aff Click ID','Offer','Affiliate','Traffic Source','IP','Country','OS','Browser','Device','Sub1','Sub2','Unique','Fraud','Date'], ',', '"', '\\');
        foreach ($rows as $r) {
            $ts = $r['traffic_source'] ?: Tracker::detectTrafficSource($r['user_agent'] ?? null, ['sub1'=>$r['sub1']??''], $r['smartlink_id']??null);
            fputcsv($out, [$r['click_id'],$r['aff_click_id'] ?? '',$r['offer_name'],$r['aff_username'],$ts,$r['ip'],$r['country'],$r['os'],$r['browser'],$r['device'],$r['sub1'],$r['sub2'],$r['is_unique']?'Yes':'No',$r['is_fraud']?'Yes':'No',$r['created_at']], ',', '"', '\\');
        }
    }
    fclose($out);
    exit;
}

// --- Fetch data per tab ---
$rows = [];
$totalCount = 0;
$totalPayout = 0;
$totalRevenue = 0;
$totalProfit = 0;
$totalPostback = 0;
$totalClicks = 0;

$convTabs = ['performance','conversions','rejected','pending','autohide'];
if (in_array($tab, $convTabs)) {
    $statusMap = ['performance'=>null,'conversions'=>'approved','rejected'=>'rejected','pending'=>'pending','autohide'=>'auto_hidden'];
    $statusFilter = $statusMap[$tab];
    $whereParams = [];
    if ($statusFilter) $whereParams[] = $statusFilter;
    $baseWhere = buildConvWhere($dateFrom, $dateTo, $offerId, $affiliateId, $affCode, $country, $affSub1, $trafficSourceFilter, $search, $p2);
    $whereParams = array_merge($whereParams, $p2);
    $statusClause = $statusFilter ? "c.status = ? AND " : "";

    $sql = "SELECT c.*, o.name offer_name, o.category offer_category,
                   u.username aff_username,
                   cl.user_agent cl_ua, cl.os cl_os, cl.browser cl_browser,
                   cl.device cl_device, cl.device_name cl_device_name, cl.device_model cl_device_model,
                   cl.fraud_reason cl_fraud_reason, cl.traffic_source cl_traffic_source, cl.referer cl_referer,
                   cl.sub1 cl_sub1, cl.sub2 cl_sub2
            FROM conversions c
            LEFT JOIN offers o ON o.id = c.offer_id
            LEFT JOIN users u ON u.id = c.affiliate_id
            LEFT JOIN clicks cl ON cl.click_id = c.click_id
            WHERE {$statusClause}{$baseWhere}
            ORDER BY c.created_at DESC
            LIMIT ?";
    $whereParams[] = $limit;
    $stmt = $db->prepare($sql);
    $stmt->execute($whereParams);
    $rows = $stmt->fetchAll();

    // Stats
    $statParams = array_slice($whereParams, 0, -1);
    $statSql = "SELECT COUNT(*) cnt, COALESCE(SUM(c.payout),0) tot_payout, COALESCE(SUM(c.advertiser_payout),0) tot_rev, COALESCE(SUM(c.postback_fired),0) tot_pb
                FROM conversions c
                LEFT JOIN offers o ON o.id = c.offer_id
                LEFT JOIN users u ON u.id = c.affiliate_id
                LEFT JOIN clicks cl ON cl.click_id = c.click_id
                WHERE {$statusClause}{$baseWhere}";
    $statStmt = $db->prepare($statSql);
    $statStmt->execute($statParams);
    $stats = $statStmt->fetch();
    $totalCount   = $stats['cnt'];
    $totalPayout  = $stats['tot_payout'];
    $totalRevenue = $stats['tot_rev'];
    $totalProfit  = round($totalRevenue - $totalPayout, 4);
    $totalPostback = $stats['tot_pb'];

} elseif ($tab === 'clicks') {
    $params = [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'];
    $extra = [];
    if ($offerId)     { $extra[] = "cl.offer_id=?"; $params[] = $offerId; }
    if ($affiliateId) { $extra[] = "cl.affiliate_id=?"; $params[] = $affiliateId; }
    if ($country)     { $extra[] = "cl.country=?"; $params[] = $country; }
    if ($affSub1)     { $extra[] = "cl.sub1=?"; $params[] = $affSub1; }
    if ($trafficSourceFilter) { $extra[] = "(cl.traffic_source=?)"; $params[] = $trafficSourceFilter; }
    if ($search)      { $extra[] = "(cl.click_id LIKE ? OR cl.ip LIKE ? OR cl.traffic_source LIKE ?)"; $s="%$search%"; $params[]=$s; $params[]=$s; $params[]=$s; }
    $extraStr = $extra ? ' AND '.implode(' AND ',$extra) : '';

    $params[] = $limit;
    // Explicitly alias device_name / device_model so they always appear as named
    // keys even on rows inserted before the migration added these columns (NULL rows).
    $stmt = $db->prepare("
        SELECT
            cl.id, cl.click_id, cl.affiliate_id, cl.offer_id,
            cl.ip, cl.country, cl.os, cl.browser,
            cl.device,
            COALESCE(cl.traffic_source, '') AS traffic_source,
            cl.referer, cl.user_agent, cl.smartlink_id,
            COALESCE(cl.device_name,  '') AS device_name,
            COALESCE(cl.device_model, '') AS device_model,
            COALESCE(cl.aff_click_id, '') AS aff_click_id,
            cl.sub1, cl.sub2, cl.is_unique, cl.is_fraud, cl.fraud_reason,
            cl.converted, cl.created_at,
            o.name     AS offer_name,
            u.username AS aff_username
        FROM clicks cl
        LEFT JOIN offers o ON o.id = cl.offer_id
        LEFT JOIN users  u ON u.id = cl.affiliate_id
        WHERE cl.created_at>=? AND cl.created_at<=?{$extraStr}
        ORDER BY cl.created_at DESC LIMIT ?
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $statParams = array_slice($params, 0, -1);
    $statStmt = $db->prepare("SELECT COUNT(*) cnt FROM clicks cl WHERE cl.created_at>=? AND cl.created_at<=?{$extraStr}");
    $statStmt->execute($statParams);
    $totalCount = $statStmt->fetchColumn();

} elseif ($tab === 'offer-reports') {
    // Correlated subqueries prevent the cartesian product bug:
    // joining clicks AND conversions both on offer_id to the same offers row
    // multiplies every conversion row by every click row, inflating SUM(payout).
    $offerFilter = $offerId ? "AND o.id = $offerId" : '';
    $stmt = $db->prepare("
        SELECT
            o.id,
            o.name,
            o.category,
            (SELECT COUNT(*) FROM clicks cl
             WHERE cl.offer_id=o.id
               AND cl.created_at >= ? AND cl.created_at <= ?) AS total_clicks,
            (SELECT COUNT(*) FROM conversions c
             WHERE c.offer_id=o.id
               AND c.created_at >= ? AND c.created_at <= ?) AS total_convs,
            (SELECT COALESCE(SUM(c2.payout),0) FROM conversions c2
             WHERE c2.offer_id=o.id AND c2.status='approved'
               AND c2.created_at >= ? AND c2.created_at <= ?) AS tot_payout,
            (SELECT COALESCE(SUM(c3.advertiser_payout),0) FROM conversions c3
             WHERE c3.offer_id=o.id AND c3.status='approved'
               AND c3.created_at >= ? AND c3.created_at <= ?) AS tot_rev,
            (SELECT COUNT(DISTINCT c4.affiliate_id) FROM conversions c4
             WHERE c4.offer_id=o.id
               AND c4.created_at >= ? AND c4.created_at <= ?) AS aff_count
        FROM offers o
        WHERE 1=1 $offerFilter
        HAVING (total_clicks > 0 OR total_convs > 0)
        ORDER BY tot_rev DESC
        LIMIT ?
    ");
    $p2 = [
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // total_clicks
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // total_convs
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // tot_payout
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // tot_rev
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // aff_count
        $limit,
    ];
    $stmt->execute($p2);
    $rows = $stmt->fetchAll();
    $totalCount = count($rows);

} elseif ($tab === 'fraud') {
    $whereParams = [];
    $baseWhere = buildConvWhere($dateFrom, $dateTo, $offerId, $affiliateId, $affCode, $country, $affSub1, $search, $p2);
    $whereParams = array_merge($whereParams, $p2);

    $sql = "SELECT c.*, o.name offer_name, u.username aff_username,
                   cl.is_fraud cl_is_fraud, cl.fraud_reason cl_fraud_reason, c.fraud_score cl_fraud_score,
                   cl.os cl_os, cl.browser cl_browser, cl.device cl_device, cl.user_agent cl_ua,
                   cl.sub1 cl_sub1, cl.sub2 cl_sub2
            FROM conversions c
            LEFT JOIN offers o ON o.id = c.offer_id
            LEFT JOIN users u ON u.id = c.affiliate_id
            LEFT JOIN clicks cl ON cl.click_id = c.click_id
            WHERE (c.is_fraud=1 OR cl.is_fraud=1) AND {$baseWhere}
            ORDER BY c.created_at DESC LIMIT ?";
    $whereParams[] = $limit;
    $stmt = $db->prepare($sql);
    $stmt->execute($whereParams);
    $rows = $stmt->fetchAll();

    $statSql = "SELECT COUNT(*) cnt, COALESCE(SUM(c.payout),0) tot_payout, COALESCE(SUM(c.advertiser_payout),0) tot_rev
                FROM conversions c
                LEFT JOIN offers o ON o.id = c.offer_id
                LEFT JOIN users u ON u.id = c.affiliate_id
                LEFT JOIN clicks cl ON cl.click_id = c.click_id
                WHERE (c.is_fraud=1 OR cl.is_fraud=1) AND {$baseWhere}";
    $statStmt = $db->prepare($statSql);
    $statStmt->execute($p2);
    $st = $statStmt->fetch();
    $totalCount   = $st['cnt'];
    $totalPayout  = $st['tot_payout'];
    $totalRevenue = $st['tot_rev'];
    $totalProfit  = round($totalRevenue - $totalPayout, 4);

} elseif ($tab === 'affiliate-reports') {
    $affFilter = $affiliateId ? "AND u.id = $affiliateId" : '';
    $stmt = $db->prepare("
        SELECT
            u.id,
            u.username,
            u.email,
            u.country,
            (SELECT COUNT(*) FROM clicks cl
             WHERE cl.affiliate_id=u.id
               AND cl.created_at >= ? AND cl.created_at <= ?) AS total_clicks,
            (SELECT COUNT(*) FROM conversions c
             WHERE c.affiliate_id=u.id
               AND c.created_at >= ? AND c.created_at <= ?) AS total_convs,
            (SELECT COUNT(*) FROM conversions c WHERE c.affiliate_id=u.id AND c.status='approved'
               AND c.created_at >= ? AND c.created_at <= ?) AS approved_convs,
            (SELECT COUNT(*) FROM conversions c WHERE c.affiliate_id=u.id AND c.status='pending'
               AND c.created_at >= ? AND c.created_at <= ?) AS pending_convs,
            (SELECT COUNT(*) FROM conversions c WHERE c.affiliate_id=u.id AND c.status='rejected'
               AND c.created_at >= ? AND c.created_at <= ?) AS rejected_convs,
            (SELECT COALESCE(SUM(c2.payout),0) FROM conversions c2
             WHERE c2.affiliate_id=u.id AND c2.status='approved'
               AND c2.created_at >= ? AND c2.created_at <= ?) AS tot_payout,
            (SELECT COALESCE(SUM(c3.advertiser_payout),0) FROM conversions c3
             WHERE c3.affiliate_id=u.id AND c3.status='approved'
               AND c3.created_at >= ? AND c3.created_at <= ?) AS tot_rev,
            (SELECT COUNT(DISTINCT c4.offer_id) FROM conversions c4
             WHERE c4.affiliate_id=u.id
               AND c4.created_at >= ? AND c4.created_at <= ?) AS offer_count
        FROM users u
        WHERE u.role='affiliate' $affFilter
        HAVING (total_clicks > 0 OR total_convs > 0)
        ORDER BY tot_rev DESC
        LIMIT ?
    ");
    $p = [
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // total_clicks
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // total_convs
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // approved_convs
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // pending_convs
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // rejected_convs
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // tot_payout
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // tot_rev
        $dateFrom.' 00:00:00', $dateTo.' 23:59:59',   // offer_count
        $limit,
    ];
    $stmt->execute($p);
    $rows = $stmt->fetchAll();
    $totalCount = count($rows);

} elseif ($tab === 'postback-log') {
    $params = [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'];
    $extra = [];
    if ($search) { $extra[] = "(pl.url LIKE ? OR pl.response_body LIKE ?)"; $s="%$search%"; $params[]=$s; $params[]=$s; }
    $extraStr = $extra ? ' AND '.implode(' AND ',$extra) : '';
    $params[] = $limit;

    $stmt = $db->prepare("SELECT pl.*, c.click_id, c.affiliate_id, c.offer_id, o.name offer_name, u.username aff_username
        FROM postback_logs pl
        LEFT JOIN conversions c ON c.id=pl.conversion_id
        LEFT JOIN offers o ON o.id=c.offer_id
        LEFT JOIN users u ON u.id=c.affiliate_id
        WHERE pl.created_at>=? AND pl.created_at<=?{$extraStr}
        ORDER BY pl.created_at DESC LIMIT ?");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $totalCount = count($rows);

} elseif (in_array($tab, ['smartlink-clicks','smartlink-conversions','smartlink-affiliates'])) {
    $params = [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'];
    if ($affiliateId) { $extra[] = "sl.affiliate_id=?"; $params[] = $affiliateId; }
    $extraStr = isset($extra) ? ' AND '.implode(' AND ',$extra) : '';
    $params[] = $limit;

    if ($tab === 'smartlink-affiliates') {
        $stmt = $db->prepare("
            SELECT
                u.id, u.username, u.email,
                (SELECT COUNT(*) FROM clicks cl
                 WHERE cl.affiliate_id=u.id AND cl.smartlink_id IS NOT NULL
                   AND cl.created_at >= ? AND cl.created_at <= ?) AS total_clicks,
                (SELECT COUNT(*) FROM conversions c
                 WHERE c.affiliate_id=u.id
                   AND c.created_at >= ? AND c.created_at <= ?) AS total_convs,
                (SELECT COALESCE(SUM(c2.payout),0) FROM conversions c2
                 WHERE c2.affiliate_id=u.id AND c2.status='approved'
                   AND c2.created_at >= ? AND c2.created_at <= ?) AS tot_payout
            FROM users u
            WHERE u.role='affiliate'
            HAVING total_clicks > 0
            ORDER BY total_clicks DESC
            LIMIT ?
        ");
        $stmt->execute([$dateFrom.' 00:00:00', $dateTo.' 23:59:59', $dateFrom.' 00:00:00', $dateTo.' 23:59:59', $dateFrom.' 00:00:00', $dateTo.' 23:59:59', $limit]);
    } else {
        $convFilter = $tab === 'smartlink-conversions' ? "AND cl.smartlink_id IS NOT NULL AND c.id IS NOT NULL" : "";
        $stmt = $db->prepare("SELECT cl.*, sl.name sl_name, sl.slug sl_slug, o.name offer_name, u.username aff_username, c.id conv_id, c.payout conv_payout, c.status conv_status
            FROM clicks cl
            LEFT JOIN smartlinks sl ON sl.id=cl.smartlink_id
            LEFT JOIN offers o ON o.id=cl.offer_id
            LEFT JOIN users u ON u.id=cl.affiliate_id
            LEFT JOIN conversions c ON c.click_id=cl.click_id
            WHERE cl.smartlink_id IS NOT NULL AND cl.created_at>=? AND cl.created_at<=?{$extraStr} {$convFilter}
            ORDER BY cl.created_at DESC LIMIT ?");
        $stmt->execute($params);
    }
    $rows = $stmt->fetchAll();
    $totalCount = count($rows);
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Reports</h1>
    <p>Advanced analytics, conversions, clicks, and postback tracking.</p>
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
<form method="GET" action="/admin/reports" class="report-filter-form">
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <div class="filter-grid">
    <div class="filter-item">
      <label>From</label>
      <input type="date" name="date_from" value="<?= e($dateFrom) ?>" class="form-control">
    </div>
    <div class="filter-item">
      <label>To</label>
      <input type="date" name="date_to" value="<?= e($dateTo) ?>" class="form-control">
    </div>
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
        <option value="">All Affiliates</option>
        <?php foreach ($allAffiliates as $a): ?>
        <option value="<?= $a['id'] ?>" <?= $affiliateId==$a['id']?'selected':'' ?>><?= e($a['username']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item">
      <label>Aff Code / Sub1</label>
      <input type="text" name="aff_code" value="<?= e($affCode) ?>" class="form-control" placeholder="Sub1 value">
    </div>
    <div class="filter-item">
      <label>Country</label>
      <input type="text" name="country" value="<?= e($country) ?>" class="form-control" placeholder="e.g. US, GB">
    </div>
    <div class="filter-item">
      <label>Aff Sub 1</label>
      <input type="text" name="aff_sub1" value="<?= e($affSub1) ?>" class="form-control" placeholder="Aff Sub 1">
    </div>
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
        <?php foreach ([25,50,100,250,500] as $l): ?>
        <option value="<?= $l ?>" <?= $limit==$l?'selected':'' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item filter-search">
      <label>Search</label>
      <input type="text" name="search" value="<?= e($search) ?>" class="form-control" placeholder="Click ID, Offer name...">
    </div>
    <div class="filter-item filter-apply">
      <label>&nbsp;</label>
      <button type="submit" class="btn btn-primary">Apply Filters</button>
    </div>
  </div>
</form>

<!-- Tab Bar -->
<div class="report-tabs">
  <?php
  $tabs = [
    'performance'           => 'Performance',
    'clicks'                => 'Clicks',
    'conversions'           => 'Conversions',
    'rejected'              => 'Rejected',
    'pending'               => 'Pending',
    'autohide'              => 'Autohide',
    'fraud'                 => 'Fraud Conversions',
    'offer-reports'         => 'Offer Reports',
    'affiliate-reports'     => 'Affiliate Reports',
    'postback-log'          => 'Postback Log',
    'smartlink-clicks'      => 'SmartLink Clicks',
    'smartlink-conversions' => 'SmartLink Conversions',
    'smartlink-affiliates'  => 'SmartLink Affiliates',
  ];
  foreach ($tabs as $k => $v):
    $q = http_build_query(array_merge($_GET, ['tab'=>$k]));
  ?>
  <a href="?<?= $q ?>" class="report-tab<?= $tab===$k?' active':'' ?>"><?= $v ?></a>
  <?php endforeach; ?>
</div>

<!-- Stats Bar -->
<?php if (in_array($tab, ['performance','conversions','rejected','pending','autohide','fraud'])): ?>
<div class="stats-bar">
  <div class="stat-item">
    <div class="stat-label">COUNT</div>
    <div class="stat-value"><?= number_format($totalCount) ?></div>
  </div>
  <div class="stat-item">
    <div class="stat-label">PAYOUT</div>
    <div class="stat-value text-warning"><?= formatMoney($totalPayout) ?></div>
  </div>
  <div class="stat-item">
    <div class="stat-label">REVENUE</div>
    <div class="stat-value text-success"><?= formatMoney($totalRevenue) ?></div>
  </div>
  <div class="stat-item">
    <div class="stat-label">PROFIT</div>
    <div class="stat-value <?= $totalProfit >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatMoney($totalProfit) ?></div>
  </div>
  <div class="stat-item">
    <div class="stat-label">POSTBACK SENT</div>
    <div class="stat-value"><?= number_format($totalPostback) ?></div>
  </div>
</div>
<?php elseif ($tab === 'clicks'): ?>
<div class="stats-bar">
  <div class="stat-item"><div class="stat-label">TOTAL CLICKS</div><div class="stat-value"><?= number_format($totalCount) ?></div></div>
</div>
<?php endif; ?>

<!-- Table -->
<div class="card" style="margin-top:12px">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
    <span class="card-title"><?= $tabs[$tab] ?></span>
    <div style="display:flex;align-items:center;gap:10px">
      <span style="font-size:11px;color:var(--text-muted);opacity:.6">← scroll →</span>
      <span style="font-size:12px;color:var(--text-muted)"><?= number_format($totalCount) ?> record<?= $totalCount!=1?'s':'' ?></span>
    </div>
  </div>
  <div class="table-scroll-wrap">
  <div class="table-wrapper" style="overflow-x:auto;-webkit-overflow-scrolling:touch">

<?php if (in_array($tab, ['performance','conversions','rejected','pending','autohide','fraud'])): ?>
    <table class="data-table report-table">
      <thead>
        <tr>
          <?php if ($tab === 'fraud'): ?>
          <th>FRAUD SCORE</th><th>FRAUD REASON</th>
          <?php endif; ?>
          <th>OFFER</th><th>AFFILIATE</th><th>TRAFFIC SOURCE</th><th>CLICK ID</th><th>CONV ID</th>
          <th>AFF SUB 1</th><th>AFF SUB 2</th><th>STATUS</th><th>PAYOUT</th>
          <th>REVENUE</th><th>PROFIT</th><th>GOAL</th><th>TXN ID</th>
          <th>COUNTRY</th><th>OS</th><th>BROWSER</th><th>CONV IP</th>
          <th>USER AGENT</th><th>DEVICE</th><th>DEVICE NAME</th><th>DEVICE MODEL</th><th>CATEGORY</th>
          <th>FRAUD SCORE</th><th>POSTBACK</th><th>CONVERTED AT</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $profit = round(($r['advertiser_payout'] ?? 0) - $r['payout'], 4);
          $statusClass = ['approved'=>'success','pending'=>'warning','rejected'=>'danger','auto_hidden'=>'secondary','chargeback'=>'danger'][$r['status']] ?? 'secondary';
          $fraudScore = (int)($r['cl_fraud_score'] ?? 0);
          $fraudColor = $fraudScore >= 70 ? 'var(--red)' : ($fraudScore >= 40 ? 'var(--yellow)' : 'var(--text-muted)');
        ?>
        <tr>
          <?php if ($tab === 'fraud'): ?>
          <td style="min-width:80px"><strong style="color:<?= $fraudColor ?>;font-size:13px"><?= $fraudScore ?></strong></td>
          <td style="min-width:140px;font-size:11px;color:var(--text-muted);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($r['cl_fraud_reason'] ?? '') ?>"><?= e($r['cl_fraud_reason'] ?? '—') ?></td>
          <?php endif; ?>
          <td class="cell-primary" style="min-width:120px"><a href="/admin/offers/<?= $r['offer_id'] ?>" style="color:var(--primary)"><?= e($r['offer_name'] ?? '—') ?></a></td>
          <td style="min-width:100px"><a href="/admin/affiliates/<?= $r['affiliate_id'] ?>" style="color:var(--primary)"><?= e($r['aff_username'] ?? '—') ?></a></td>
          <td style="min-width:110px">
            <?php
              $ts = $r['traffic_source'] ?? '';
              if (empty($ts) || strtolower($ts) === 'unknown') $ts = $r['cl_traffic_source'] ?? '';
              if (empty($ts) || strtolower($ts) === 'unknown') $ts = Tracker::detectTrafficSource($r['cl_referer'] ?? null, ['sub1'=>$r['sub1']??$r['cl_sub1']??'', 'sub2'=>$r['sub2']??$r['cl_sub2']??''], $r['smartlink_id']??null);
            ?>
            <span class="badge badge-info" style="font-weight:600"><?= e($ts) ?></span>
          </td>
          <td class="mono" style="min-width:200px;font-size:11px;white-space:nowrap"><?= e($r['click_id'] ?? '—') ?></td>
          <td class="mono" style="min-width:60px"><?= $r['id'] ?></td>
          <td style="min-width:80px"><?= e($r['sub1'] ?? $r['cl_sub1'] ?? '—') ?></td>
          <td style="min-width:80px"><?= e($r['sub2'] ?? $r['cl_sub2'] ?? '—') ?></td>
          <td style="min-width:90px"><span class="badge badge-<?= $statusClass ?>"><?= e($r['status']) ?></span></td>
          <td class="text-warning fw-600" style="min-width:80px"><?= formatMoney($r['payout']) ?></td>
          <td class="text-success fw-600" style="min-width:80px"><?= formatMoney($r['advertiser_payout'] ?? 0) ?></td>
          <td class="<?= $profit >= 0 ? 'text-success' : 'text-danger' ?> fw-600" style="min-width:80px"><?= formatMoney($profit) ?></td>
          <td style="min-width:60px">—</td>
          <td class="mono" style="min-width:100px;font-size:11px"><?= e($r['transaction_id'] ?? '—') ?></td>
          <td style="min-width:50px"><strong><?= e($r['country'] ?? '—') ?></strong></td>
          <td style="min-width:70px"><?= e($r['cl_os'] ?? $r['os'] ?? '—') ?></td>
          <td style="min-width:80px"><?= e($r['cl_browser'] ?? '—') ?></td>
          <td class="mono" style="min-width:100px;font-size:11px"><?= e($r['ip'] ?? '—') ?></td>
          <td style="min-width:140px;font-size:11px;max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($r['cl_ua'] ?? '') ?>"><?= e(substr($r['cl_ua'] ?? '—', 0, 30)) ?></td>
          <td style="min-width:70px"><?= e($r['cl_device'] ?? $r['device'] ?? '—') ?></td>
          <td style="min-width:90px"><?= e($r['cl_device_name'] ?? '—') ?></td>
          <td style="min-width:100px"><?= e($r['cl_device_model'] ?? '—') ?></td>
          <td style="min-width:90px"><?= e($r['offer_category'] ?? '—') ?></td>
          <td style="min-width:80px"><?= $r['is_fraud'] ? '<span class="badge badge-danger">Fraud</span>' : '—' ?></td>
          <td style="min-width:80px"><?= $r['postback_fired'] ? '<span class="badge badge-success">Sent</span>' : '<span class="badge badge-secondary">No</span>' ?></td>
          <td class="text-muted" style="min-width:130px;font-size:11px"><?= e($r['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="<?= $tab==='fraud'?26:24 ?>"><div class="empty-state" style="padding:32px"><p>No records found for the selected filters.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

<?php elseif ($tab === 'clicks'): ?>
    <table class="data-table report-table">
      <thead>
        <tr>
          <th>CLICK ID</th><th>AFF CLICK ID</th><th>OFFER</th><th>AFFILIATE</th><th>TRAFFIC SOURCE</th><th>IP</th><th>COUNTRY</th>
          <th>OS</th><th>BROWSER</th><th>DEVICE</th><th>DEVICE NAME</th><th>DEVICE MODEL</th><th>SUB1</th><th>SUB2</th>
          <th>UNIQUE</th><th>FRAUD</th><th>CONVERTED</th><th>DATE</th><th>ACTION</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td class="mono" style="font-size:11px;min-width:130px"><?= e($r['click_id']) ?></td>
          <td class="mono" style="font-size:11px;min-width:130px;color:var(--purple-light)">
            <?= !empty($r['aff_click_id']) ? e($r['aff_click_id']) : '<span style="color:var(--text-muted)">—</span>' ?>
          </td>
          <td><?= e($r['offer_name'] ?? '—') ?></td>
          <td><a href="/admin/affiliates/<?= $r['affiliate_id'] ?>" style="color:var(--primary)"><?= e($r['aff_username'] ?? '—') ?></a></td>
          <td style="min-width:110px"><span class="badge badge-info" style="font-weight:600"><?= e(($r['traffic_source'] ?? '') ?: Tracker::detectTrafficSource($r['user_agent'] ?? ($r['referer'] ?? null), ['sub1'=>$r['sub1']??''], $r['smartlink_id']??null)) ?></span></td>
          <td class="mono" style="font-size:11px"><?= e($r['ip']) ?></td>
          <td><strong><?= e($r['country'] ?? '—') ?></strong></td>
          <td><?= e($r['os'] ?? '—') ?></td>
          <td><?= e($r['browser'] ?? '—') ?></td>
          <td><?= e($r['device'] ?? '—') ?></td>
          <td><?= e($r['device_name'] ?? '—') ?></td>
          <td><?= e($r['device_model'] ?? '—') ?></td>
          <td><?= e($r['sub1'] ?? '—') ?></td>
          <td><?= e($r['sub2'] ?? '—') ?></td>
          <td><?= $r['is_unique'] ? '<span class="badge badge-success">Yes</span>' : '<span class="badge badge-secondary">No</span>' ?></td>
          <td><?= $r['is_fraud'] ? '<span class="badge badge-danger">Yes</span>' : '—' ?></td>
          <td><?= $r['converted'] ? '<span class="badge badge-success">Yes</span>' : '—' ?></td>
          <td class="text-muted" style="font-size:11px"><?= e($r['created_at']) ?></td>
          <td>
            <?php if (!$r['converted']): ?>
            <form method="POST" action="/admin/clicks" data-confirm="Create a pending conversion for this click?">
              <input type="hidden" name="csrf"     value="<?= csrfToken() ?>">
              <input type="hidden" name="action"   value="quick_conversion">
              <input type="hidden" name="click_id" value="<?= e($r['click_id']) ?>">
              <button class="btn btn-success btn-xs" style="font-size:10px;white-space:nowrap">＋ Conv</button>
            </form>
            <?php else: ?><span class="badge badge-approved" style="font-size:10px;opacity:.65">Done</span><?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="18"><div class="empty-state" style="padding:32px"><p>No clicks found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

<?php elseif ($tab === 'offer-reports'): ?>
    <table class="data-table report-table">
      <thead>
        <tr>
          <th>OFFER</th><th>CATEGORY</th><th>TOTAL CLICKS</th><th>TOTAL CONVS</th>
          <th>AFFILIATES</th><th>PAYOUT</th><th>REVENUE</th><th>PROFIT</th><th>CR</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $profit = round($r['tot_rev'] - $r['tot_payout'], 4);
          $cr = $r['total_clicks'] > 0 ? round($r['total_convs'] / $r['total_clicks'] * 100, 2) : 0;
        ?>
        <tr>
          <td class="cell-primary"><a href="/admin/offers/<?= $r['id'] ?>" style="color:var(--primary)"><?= e($r['name']) ?></a></td>
          <td><?= e($r['category'] ?? '—') ?></td>
          <td><?= number_format($r['total_clicks']) ?></td>
          <td><?= number_format($r['total_convs']) ?></td>
          <td><?= $r['aff_count'] ?></td>
          <td class="text-warning fw-600"><?= formatMoney($r['tot_payout']) ?></td>
          <td class="text-success fw-600"><?= formatMoney($r['tot_rev']) ?></td>
          <td class="<?= $profit>=0?'text-success':'text-danger' ?> fw-600"><?= formatMoney($profit) ?></td>
          <td><?= $cr ?>%</td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="9"><div class="empty-state" style="padding:32px"><p>No offer data found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

<?php elseif ($tab === 'affiliate-reports'): ?>
    <table class="data-table report-table">
      <thead>
        <tr>
          <th>AFFILIATE</th><th>EMAIL</th><th>COUNTRY</th>
          <th>CLICKS</th><th>CONVS</th><th>APPROVED</th><th>PENDING</th><th>REJECTED</th>
          <th>OFFERS</th><th>PAYOUT</th><th>REVENUE</th><th>PROFIT</th><th>CR</th><th>EPC</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $profit = round($r['tot_rev'] - $r['tot_payout'], 4);
          $cr     = $r['total_clicks'] > 0 ? round($r['total_convs'] / $r['total_clicks'] * 100, 2) : 0;
          $epc    = $r['total_clicks'] > 0 ? round($r['tot_payout'] / $r['total_clicks'], 4) : 0;
        ?>
        <tr>
          <td class="cell-primary"><a href="/admin/affiliates/<?= $r['id'] ?>" style="color:var(--primary)"><?= e($r['username']) ?></a></td>
          <td style="font-size:11px;color:var(--text-muted)"><?= e($r['email']) ?></td>
          <td><strong><?= e($r['country'] ?? '—') ?></strong></td>
          <td><?= number_format($r['total_clicks']) ?></td>
          <td><?= number_format($r['total_convs']) ?></td>
          <td class="text-success"><?= number_format($r['approved_convs']) ?></td>
          <td class="text-warning"><?= number_format($r['pending_convs']) ?></td>
          <td class="text-danger"><?= number_format($r['rejected_convs']) ?></td>
          <td><?= number_format($r['offer_count']) ?></td>
          <td class="text-warning fw-600"><?= formatMoney($r['tot_payout']) ?></td>
          <td class="text-success fw-600"><?= formatMoney($r['tot_rev']) ?></td>
          <td class="<?= $profit>=0?'text-success':'text-danger' ?> fw-600"><?= formatMoney($profit) ?></td>
          <td><?= $cr ?>%</td>
          <td><?= formatMoney($epc) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="14"><div class="empty-state" style="padding:32px"><p>No affiliate data found for the selected period.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

<?php elseif ($tab === 'postback-log'): ?>
    <table class="data-table report-table">
      <thead>
        <tr>
          <th>ID</th><th>OFFER</th><th>AFFILIATE</th><th>CLICK ID</th>
          <th>URL</th><th>STATUS</th><th>RESPONSE CODE</th><th>REASON</th><th>DATE</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $pbStatusClass = ['success'=>'success','failed'=>'danger','pending'=>'warning'][$r['status']] ?? 'secondary';
          $isSelfLoop = strpos((string)($r['response_body'] ?? ''), 'BLOCKED: Self-referencing') !== false || strpos((string)($r['response_body'] ?? ''), 'BLOCKED: Global postback') !== false;
          $responseBody = (string)($r['response_body'] ?? '');
          $reasonHint = '';
          if ($isSelfLoop) {
              $reasonHint = '⚠️ Self-loop';
          } elseif ($r['response_code'] == 500) {
              $reasonHint = 'Server error';
          } elseif ($r['response_code'] == 404) {
              $reasonHint = 'Not found';
          } elseif ($r['response_code'] == 0 && $r['status'] === 'failed') {
              $reasonHint = strpos($responseBody, 'CURL_ERROR') !== false ? 'Network error' : 'Timeout';
          }
        ?>
        <tr<?= $isSelfLoop ? ' style="background:rgba(239,68,68,0.06)"' : '' ?>>
          <td class="mono"><?= $r['id'] ?></td>
          <td><?= e($r['offer_name'] ?? '—') ?></td>
          <td><?= e($r['aff_username'] ?? '—') ?></td>
          <td class="mono" style="font-size:11px;min-width:200px;white-space:nowrap"><?= e($r['click_id'] ?? '—') ?></td>
          <td style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:11px" title="<?= e($r['url'] ?? '') ?>"><?= e(substr($r['url'] ?? '—', 0, 60)) ?></td>
          <td><span class="badge badge-<?= $pbStatusClass ?>"><?= e($r['status']) ?></span></td>
          <td><?= $r['response_code'] ?: ($r['status'] === 'failed' ? '—' : '—') ?></td>
          <td style="font-size:11px;color:var(--text-muted)" title="<?= e($responseBody) ?>">
            <?php if ($isSelfLoop): ?>
              <span style="color:#ef4444;font-weight:600" title="<?= e($responseBody) ?>">⚠️ Self-loop – fix postback URL in <a href="/admin/postbacks" style="color:#ef4444">Postback Settings</a></span>
            <?php elseif ($reasonHint): ?>
              <span title="<?= e($responseBody) ?>"><?= e($reasonHint) ?></span>
            <?php else: ?>
              <span title="<?= e(substr($responseBody, 0, 200)) ?>"><?= e(substr($responseBody, 0, 40)) ?></span>
            <?php endif; ?>
          </td>
          <td class="text-muted" style="font-size:11px"><?= e($r['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="9"><div class="empty-state" style="padding:32px"><p>No postback logs found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

<?php elseif ($tab === 'smartlink-affiliates'): ?>
    <table class="data-table report-table">
      <thead>
        <tr><th>AFFILIATE</th><th>EMAIL</th><th>TOTAL CLICKS</th><th>TOTAL CONVS</th><th>PAYOUT</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td class="cell-primary"><a href="/admin/affiliates/<?= $r['id'] ?>" style="color:var(--primary)"><?= e($r['username']) ?></a></td>
          <td><?= e($r['email']) ?></td>
          <td><?= number_format($r['total_clicks']) ?></td>
          <td><?= number_format($r['total_convs']) ?></td>
          <td class="text-warning fw-600"><?= formatMoney($r['tot_payout']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="5"><div class="empty-state" style="padding:32px"><p>No SmartLink affiliate data found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>

<?php else: // smartlink-clicks / smartlink-conversions ?>
    <table class="data-table report-table">
      <thead>
        <tr>
          <th>CLICK ID</th><th>SMARTLINK</th><th>OFFER</th><th>AFFILIATE</th>
          <th>IP</th><th>COUNTRY</th><th>OS</th><th>BROWSER</th><th>DEVICE</th>
          <?php if ($tab === 'smartlink-conversions'): ?><th>CONV STATUS</th><th>CONV PAYOUT</th><?php endif; ?>
          <th>DATE</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $stClass = ['approved'=>'success','pending'=>'warning','rejected'=>'danger'][$r['conv_status'] ?? ''] ?? 'secondary';
        ?>
        <tr>
          <td class="mono" style="font-size:11px;min-width:200px;white-space:nowrap"><?= e($r['click_id'] ?? '—') ?></td>
          <td><?= e($r['sl_name'] ?? '—') ?></td>
          <td><?= e($r['offer_name'] ?? '—') ?></td>
          <td><?= e($r['aff_username'] ?? '—') ?></td>
          <td class="mono" style="font-size:11px"><?= e($r['ip'] ?? '—') ?></td>
          <td><strong><?= e($r['country'] ?? '—') ?></strong></td>
          <td><?= e($r['os'] ?? '—') ?></td>
          <td><?= e($r['browser'] ?? '—') ?></td>
          <td><?= e($r['device'] ?? '—') ?></td>
          <?php if ($tab === 'smartlink-conversions'): ?>
          <td><span class="badge badge-<?= $stClass ?>"><?= e($r['conv_status'] ?? '—') ?></span></td>
          <td class="text-warning fw-600"><?= formatMoney($r['conv_payout'] ?? 0) ?></td>
          <?php endif; ?>
          <td class="text-muted" style="font-size:11px"><?= e($r['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?><tr><td colspan="<?= $tab==='smartlink-conversions'?12:10 ?>"><div class="empty-state" style="padding:32px"><p>No SmartLink data found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
<?php endif; ?>

  </div>
  </div><!-- /.table-scroll-wrap -->
</div>

<script>
// Detect horizontal overflow and show scroll shadow + hint
(function(){
  var wrap = document.querySelector('.table-scroll-wrap');
  var tw   = wrap ? wrap.querySelector('.table-wrapper') : null;
  if (!tw) return;
  function check() {
    if (tw.scrollWidth > tw.clientWidth) {
      wrap.classList.add('has-overflow');
    } else {
      wrap.classList.remove('has-overflow');
    }
  }
  tw.addEventListener('scroll', check);
  window.addEventListener('resize', check);
  check();
})();
</script>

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
.filter-apply .btn { white-space:nowrap; }

.report-tabs { display:flex; flex-wrap:wrap; gap:0; border-bottom:2px solid var(--border); margin-bottom:0; overflow-x:auto; }
.report-tab { padding:10px 16px; font-size:13px; font-weight:500; color:var(--text-secondary); text-decoration:none; white-space:nowrap; border-bottom:2px solid transparent; margin-bottom:-2px; transition:all .15s; }
.report-tab:hover { color:var(--text-primary); background:var(--bg-secondary); }
.report-tab.active { color:var(--primary); border-bottom-color:var(--primary); font-weight:600; }

.stats-bar { display:flex; flex-wrap:wrap; gap:0; background:var(--bg-card); border:1px solid var(--border); border-top:none; border-bottom:none; }
.stat-item { flex:1; min-width:100px; padding:16px 20px; border-right:1px solid var(--border); text-align:center; }
.stat-item:last-child { border-right:none; }
.stat-label { font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase; letter-spacing:.6px; margin-bottom:6px; }
.stat-value { font-size:20px; font-weight:700; color:var(--text-primary); }

.report-table th { white-space:nowrap; font-size:10px; letter-spacing:.4px; }
.report-table td { font-size:12px; vertical-align:middle; white-space:nowrap; }

/* Scroll shadow hint — shows when content overflows right */
.table-scroll-wrap { position:relative; }
.table-scroll-wrap::after {
  content:'';
  position:absolute;
  top:0; right:0; bottom:0;
  width:40px;
  background:linear-gradient(to right, transparent, rgba(0,0,0,.18));
  pointer-events:none;
  border-radius:0 8px 8px 0;
  opacity:0;
  transition:opacity .2s;
}
.table-scroll-wrap.has-overflow::after { opacity:1; }

@media (max-width: 768px) {
  .filter-grid { gap:8px; }
  .filter-item { min-width:calc(50% - 8px); flex:0 0 calc(50% - 8px); }
  .filter-search, .filter-apply { flex:1 1 100%; min-width:100%; }
  .stat-item { min-width:50%; border-bottom:1px solid var(--border); }
  .report-tabs { gap:0; }
  .report-tab { padding:8px 12px; font-size:12px; }
  .stats-bar { flex-wrap:wrap; }
}
</style>
