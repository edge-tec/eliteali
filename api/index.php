<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/functions.php';
sendSecurityHeaders();

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key, Authorization');
header('X-API-Version: 3.0');
header('X-RateLimit-Limit: 1000');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// Authenticate
$apiKey = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? '';
if (!$apiKey) {
    // Try Authorization: Bearer header
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (str_starts_with($auth, 'Bearer ')) $apiKey = substr($auth, 7);
}

$user = null;
if ($apiKey) {
    $s = db()->prepare("SELECT * FROM users WHERE api_key=? AND status='active'");
    $s->execute([$apiKey]);
    $user = $s->fetch() ?: null;
    if ($user) db()->prepare("UPDATE users SET last_login=NOW() WHERE id=?")->execute([$user['id']]);
}

function apiAuth(): array {
    global $user;
    if (!$user) {
        http_response_code(401);
        die(json_encode(['error' => 'Unauthorized - provide valid API key']));
    }
    return $user;
}

function apiAdmin(?string $requiredPerm = null): array {
    $user = apiAuth();
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        die(json_encode(['error' => 'Admin access required']));
    }
    if ($requiredPerm !== null && file_exists(__DIR__ . '/../core/services/AdminRbacService.php')) {
        require_once __DIR__ . '/../core/services/AdminRbacService.php';
        if (!(new AdminRbacService())->hasPermission($user, $requiredPerm)) {
            http_response_code(403);
            die(json_encode(['error' => 'Insufficient admin RBAC permission: ' . $requiredPerm]));
        }
    }
    return $user;
}

function apiResponse(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_PRETTY_PRINT);
    exit;
}

$endpoint = $_GET['endpoint'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$body = json_decode(file_get_contents('php://input'), true) ?? [];

// ── ROUTE ──
switch (true) {

    // GET /api/v1/status
    case $endpoint === 'status':
        apiResponse(['status' => 'ok', 'version' => '2.0', 'platform' => setting('site_name', 'eliteali.com'), 'time' => date('c')]);

    // ── AUTH ──

    // GET /api/v1/me
    case $endpoint === 'me' && $method === 'GET':
        $u = apiAuth();
        $mgrData = null;
        if (!empty($u['manager_id'])) {
            $mStmt = db()->prepare("SELECT id, username, first_name, last_name, email, phone, telegram, skype FROM users WHERE id=?");
            $mStmt->execute([$u['manager_id']]);
            $mRow = $mStmt->fetch();
            if ($mRow) {
                $mName = trim(($mRow['first_name'] ?? '') . ' ' . ($mRow['last_name'] ?? ''));
                $mgrData = [
                    'id'            => (int)$mRow['id'],
                    'name'          => $mName ?: $mRow['username'],
                    'username'      => $mRow['username'],
                    'email'         => $mRow['email'] ?? '',
                    'email_link'    => !empty($mRow['email']) ? 'mailto:' . $mRow['email'] : '',
                    'telegram'      => $mRow['telegram'] ?? '',
                    'telegram_link' => !empty($mRow['telegram']) ? 'https://t.me/' . ltrim($mRow['telegram'], '@') : '',
                    'skype'         => $mRow['skype'] ?? '',
                    'skype_link'    => !empty($mRow['skype']) ? 'skype:' . $mRow['skype'] . '?chat' : '',
                    'phone'         => $mRow['phone'] ?? '',
                ];
            }
        }
        apiResponse(['user' => ['id' => $u['id'], 'username' => $u['username'], 'email' => $u['email'], 'role' => $u['role'], 'balance' => $u['balance'], 'manager' => $mgrData]]);

    // GET /api/v1/manager
    case $endpoint === 'manager' && $method === 'GET':
        $u = apiAuth();
        $mgrData = null;
        if (!empty($u['manager_id'])) {
            $mStmt = db()->prepare("SELECT id, username, first_name, last_name, email, phone, telegram, skype FROM users WHERE id=?");
            $mStmt->execute([$u['manager_id']]);
            $mRow = $mStmt->fetch();
            if ($mRow) {
                $mName = trim(($mRow['first_name'] ?? '') . ' ' . ($mRow['last_name'] ?? ''));
                $mgrData = [
                    'id'            => (int)$mRow['id'],
                    'name'          => $mName ?: $mRow['username'],
                    'username'      => $mRow['username'],
                    'email'         => $mRow['email'] ?? '',
                    'email_link'    => !empty($mRow['email']) ? 'mailto:' . $mRow['email'] : '',
                    'telegram'      => $mRow['telegram'] ?? '',
                    'telegram_link' => !empty($mRow['telegram']) ? 'https://t.me/' . ltrim($mRow['telegram'], '@') : '',
                    'skype'         => $mRow['skype'] ?? '',
                    'skype_link'    => !empty($mRow['skype']) ? 'skype:' . $mRow['skype'] . '?chat' : '',
                    'phone'         => $mRow['phone'] ?? '',
                ];
            }
        }
        apiResponse(['manager' => $mgrData]);

    // ── OFFERS ──

    // GET /api/v1/offers
    case $endpoint === 'offers' && $method === 'GET':
        $u = apiAuth();
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        $where = ["o.status='active'"];
        $params = [];
        if ($u['role'] === 'affiliate') { $where[] = "o.visibility='public'"; }
        if (isset($_GET['category'])) { $where[] = 'o.category=?'; $params[] = $_GET['category']; }
        if (isset($_GET['payout_type'])) { $where[] = 'o.payout_type=?'; $params[] = $_GET['payout_type']; }
        $whereStr = implode(' AND ', $where);

        $s = db()->prepare("SELECT COUNT(*) FROM offers o WHERE $whereStr"); $s->execute($params);
        $total = (int)$s->fetchColumn();

        // Try the full SELECT with RevShare columns first; fall back to the legacy
        // shape if revshare_percentage / revenue don't exist on this install.
        try {
            $s = db()->prepare("SELECT id, name, description, payout, payout_type, revenue, revshare_percentage, category, geo_targets, device_targets, status FROM offers o WHERE $whereStr ORDER BY o.created_at DESC LIMIT $limit OFFSET $offset");
            $s->execute($params);
            $offers = $s->fetchAll();
        } catch (PDOException $e) {
            $s = db()->prepare("SELECT id, name, description, payout, payout_type, category, geo_targets, device_targets, status FROM offers o WHERE $whereStr ORDER BY o.created_at DESC LIMIT $limit OFFSET $offset");
            $s->execute($params);
            $offers = $s->fetchAll();
            foreach ($offers as &$o) { $o['revenue'] = 0; $o['revshare_percentage'] = 0; }
            unset($o);
        }
        // For RevShare offers, hide exact percentage from affiliate & manager roles.
        foreach ($offers as &$o) {
            if (($o['payout_type'] ?? '') === 'RevShare') {
                if (in_array($u['role'], ['affiliate', 'manager'], true)) {
                    $rsCalc = calculateRevSharePayout((float)($o['revenue'] ?? 0), (float)($o['revshare_percentage'] ?? 0));
                    unset($o['revshare_percentage']);
                    $o['payout_model']   = 'revshare';
                    $o['payout_display'] = $rsCalc > 0 ? formatMoney($rsCalc) : 'RevShare';
                } else {
                    $o['revshare_percentage'] = validateRevSharePercentage($o['revshare_percentage'] ?? 0);
                    $o['payout_model']        = 'revshare';
                    $o['payout_display']      = formatPercent((float)$o['revshare_percentage']) . ' of revenue';
                }
            } else {
                $o['payout_model']   = 'fixed';
                $o['payout_display'] = formatMoney((float)$o['payout']);
            }
        }
        unset($o);

        apiResponse(['total' => $total, 'page' => $page, 'limit' => $limit, 'offers' => $offers]);

    // ── CAMPAIGNS ──

    // GET /api/v1/campaigns
    case $endpoint === 'campaigns' && $method === 'GET':
        $u = apiAuth();
        $where = $u['role'] === 'admin' ? ['1=1'] : ['affiliate_id=?'];
        $params = $u['role'] === 'admin' ? [] : [$u['id']];

        $s = db()->prepare("SELECT c.*, o.name as offer_name, o.payout as offer_payout FROM campaigns c JOIN offers o ON c.offer_id=o.id WHERE " . implode(' AND ', $where) . " ORDER BY c.created_at DESC LIMIT 100");
        $s->execute($params);
        apiResponse(['campaigns' => $s->fetchAll()]);

    // POST /api/v1/campaigns (join offer)
    case $endpoint === 'campaigns' && $method === 'POST':
        $u = apiAuth();
        if ($u['role'] !== 'affiliate') apiResponse(['error' => 'Affiliates only'], 403);
        $offerId = (int)($body['offer_id'] ?? 0);
        if (!$offerId) apiResponse(['error' => 'offer_id required'], 400);

        $s = db()->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=?");
        $s->execute([$offerId, $u['id']]);
        if ($s->fetch()) apiResponse(['error' => 'Already running this offer'], 409);

        $s = db()->prepare("SELECT * FROM offers WHERE id=? AND status='active'");
        $s->execute([$offerId]);
        $offer = $s->fetch();
        if (!$offer) apiResponse(['error' => 'Offer not found'], 404);

        $status = $offer['require_approval'] ? 'pending' : 'active';
        db()->prepare("INSERT INTO campaigns (offer_id, affiliate_id, status) VALUES (?,?,?)")->execute([$offerId, $u['id'], $status]);
        $camId = db()->lastInsertId();
        apiResponse(['campaign_id' => $camId, 'status' => $status, 'tracking_link' => getTrackingDomain() . '/go/' . $camId], 201);

    // ── CONVERSIONS ──

    // GET /api/v1/conversions
    case $endpoint === 'conversions' && $method === 'GET':
        $u = apiAuth();
        if ($u['role'] === 'admin') {
            $where = ['1=1'];
            $params = [];
        } elseif ($u['role'] === 'affiliate') {
            $where = ["affiliate_id=?", "status!='auto_hidden'"];
            $params = [$u['id']];
        } elseif ($u['role'] === 'manager') {
            $where = ["affiliate_id IN (SELECT id FROM users WHERE manager_id=?)", "status!='auto_hidden'"];
            $params = [$u['id']];
        } else {
            $where = ["advertiser_id=?"];
            $params = [$u['id']];
        }

        $dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-7 days'));
        $dateTo = $_GET['to'] ?? date('Y-m-d');
        $where[] = 'DATE(created_at)>=?'; $params[] = $dateFrom;
        $where[] = 'DATE(created_at)<=?'; $params[] = $dateTo;

        if (isset($_GET['status'])) {
            if ($u['role'] === 'advertiser' && $_GET['status'] === 'approved') {
                $where[] = "status IN ('approved','auto_hidden')";
            } else {
                $where[] = 'status=?';
                $params[] = $_GET['status'];
            }
        }
        if (isset($_GET['traffic_source'])) { $where[] = 'traffic_source=?'; $params[] = $_GET['traffic_source']; }

        $s = db()->prepare("SELECT * FROM conversions WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC LIMIT 500");
        $s->execute($params);
        $convRows = $s->fetchAll();
        if ($u['role'] === 'advertiser') {
            foreach ($convRows as &$cr) {
                if (($cr['status'] ?? '') === 'auto_hidden') {
                    $cr['status'] = 'approved';
                }
            }
            unset($cr);
        }
        apiResponse(['conversions' => $convRows]);

    // POST /api/v1/conversions (manual conversion)
    case $endpoint === 'conversions' && $method === 'POST':
        $u = apiAuth();
        if (!in_array($u['role'], ['admin', 'advertiser'])) apiResponse(['error' => 'Not allowed'], 403);
        $clickId = trim((string)($body['click_id'] ?? ''));
        if (!$clickId) apiResponse(['error' => 'click_id required'], 400);

        // Enforce advertiser ownership on the click's offer (prevents cross-advertiser IDOR)
        if ($u['role'] === 'advertiser') {
            $ownChk = db()->prepare("SELECT cl.click_id FROM clicks cl JOIN offers o ON o.id=cl.offer_id WHERE cl.click_id=? AND o.advertiser_id=? LIMIT 1");
            $ownChk->execute([$clickId, $u['id']]);
            if (!$ownChk->fetch()) apiResponse(['error' => 'Click not found or not owned by this advertiser'], 403);
        }

        // Reject conversions on clicks blocked by the Fraud Engine
        try {
            $feChk = db()->prepare("SELECT action_taken FROM fraud_events WHERE click_id=? AND action_taken='block' LIMIT 1");
            $feChk->execute([$clickId]);
            if ($feChk->fetchColumn()) {
                apiResponse(['error' => 'Conversion rejected: source click was blocked by fraud protection'], 403);
            }
        } catch (Throwable $e) {}

        require_once __DIR__ . '/../core/tracker.php';
        $result = Tracker::processConversion($clickId, (float)($body['payout'] ?? 0), $body['transaction_id'] ?? '');
        if (!$result) apiResponse(['error' => 'Click not found'], 404);
        apiResponse(['conversion' => $result], 201);

    // ── STATS ──

    // GET /api/v1/stats
    case $endpoint === 'stats' && $method === 'GET':
        $u = apiAuth();
        $dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-7 days'));
        $dateTo = $_GET['to'] ?? date('Y-m-d');

        if ($u['role'] === 'admin') {
            $clickWhere = ['1=1'];
            $convWhere  = ['1=1'];
            $params = [];
        } elseif ($u['role'] === 'manager') {
            $clickWhere = ["affiliate_id IN (SELECT id FROM users WHERE manager_id=?)"];
            $convWhere  = ["affiliate_id IN (SELECT id FROM users WHERE manager_id=?)", "status!='auto_hidden'"];
            $params = [$u['id']];
        } elseif ($u['role'] === 'advertiser') {
            $clickWhere = ["offer_id IN (SELECT id FROM offers WHERE advertiser_id=?)"];
            $convWhere  = ["offer_id IN (SELECT id FROM offers WHERE advertiser_id=?)"];
            $params = [$u['id']];
        } else {
            $clickWhere = ["affiliate_id=?"];
            $convWhere  = ["affiliate_id=?", "status!='auto_hidden'"];
            $params = [$u['id']];
        }
        $params = array_merge([$dateFrom, $dateTo], $params);

        $s = db()->prepare("SELECT COUNT(*) FROM clicks WHERE DATE(created_at)>=? AND DATE(created_at)<=? AND " . implode(' AND ', $clickWhere));
        $s->execute($params);
        $clicks = (int)$s->fetchColumn();

        $s = db()->prepare("SELECT COUNT(*),COALESCE(SUM(payout),0) FROM conversions WHERE DATE(created_at)>=? AND DATE(created_at)<=? AND status='approved' AND " . implode(' AND ', $convWhere));
        $s->execute($params);
        [$convs, $revenue] = $s->fetch(PDO::FETCH_NUM);

        apiResponse(['from' => $dateFrom, 'to' => $dateTo, 'stats' => ['clicks' => $clicks, 'conversions' => (int)$convs, 'revenue' => (float)$revenue, 'epc' => $clicks > 0 ? round($revenue / $clicks, 4) : 0, 'cvr' => $clicks > 0 ? round($convs / $clicks * 100, 2) : 0]]);

    // ── CHAT ──
    case $endpoint === 'chat' && $method === 'GET':
        $u = apiAuth();
        $msgs = db()->prepare("SELECT cm.*, u.username FROM chat_messages cm JOIN users u ON cm.sender_id=u.id WHERE cm.receiver_id=? OR cm.sender_id=? ORDER BY cm.created_at DESC LIMIT 50");
        $msgs->execute([$u['id'], $u['id']]);
        $messages = array_reverse($msgs->fetchAll());
        foreach ($messages as &$m) $m['time_ago'] = timeAgo($m['created_at']);
        $unread = unreadMessages($u['id']);
        db()->prepare("UPDATE chat_messages SET is_read=1 WHERE receiver_id=?")->execute([$u['id']]);
        apiResponse(['messages' => $messages, 'unread' => $unread]);

    case $endpoint === 'chat' && $method === 'POST':
        $u = apiAuth();
        $msg = trim($body['message'] ?? '');
        if (!$msg || strlen($msg) > 1000) apiResponse(['error' => 'Invalid message'], 400);
        // Find admin to send to
        $adminStmt = db()->query("SELECT id FROM users WHERE role='admin' LIMIT 1");
        $admin = $adminStmt->fetch();
        db()->prepare("INSERT INTO chat_messages (sender_id, receiver_id, message) VALUES (?,?,?)")->execute([$u['id'], $admin['id'] ?? null, $msg]);
        apiResponse(['ok' => true]);

    // ── NOTIFICATIONS ──
    case $endpoint === 'notifications':
        $u = apiAuth();
        $s = db()->prepare("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 20");
        $s->execute([$u['id']]);
        $notifs = $s->fetchAll();
        foreach ($notifs as &$n) $n['time_ago'] = timeAgo($n['created_at']);
        apiResponse(['notifications' => $notifs, 'unread' => unreadNotifications($u['id'])]);

    // ── ENTERPRISE V3 ENDPOINTS ──

    // GET /api/v1/offers/{id}/goals
    case preg_match('#^offers/(\d+)/goals$#', $endpoint, $m) && $method === 'GET':
        $u = apiAuth();
        $offerId = (int)$m[1];
        $s = db()->prepare("SELECT id, goal_id, goal_name, payout, revenue, payout_type, status FROM offer_goals WHERE offer_id=? ORDER BY id ASC");
        $s->execute([$offerId]);
        apiResponse(['offer_id' => $offerId, 'goals' => $s->fetchAll()]);

    // GET /api/v1/reports/epc
    case $endpoint === 'reports/epc' && $method === 'GET':
        $u = apiAuth();
        $days = min(90, max(1, (int)($_GET['days'] ?? 7)));
        $whereAff = match ($u['role']) {
            'affiliate'  => "AND cl.affiliate_id=" . (int)$u['id'],
            'advertiser' => "AND o.advertiser_id=" . (int)$u['id'],
            'manager'    => "AND cl.affiliate_id IN (SELECT id FROM users WHERE manager_id=" . (int)$u['id'] . ")",
            default      => "",
        };
        $sql = "SELECT o.id AS offer_id, o.name AS offer_name,
                    COUNT(DISTINCT cl.id) AS clicks,
                    COUNT(DISTINCT cv.id) AS conversions,
                    COALESCE(SUM(cv.payout), 0) AS payout_total
                FROM offers o
                LEFT JOIN clicks cl ON cl.offer_id=o.id AND cl.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY) $whereAff
                LEFT JOIN conversions cv ON cv.click_id=cl.click_id AND cv.status='approved'
                WHERE o.status='active'
                GROUP BY o.id
                HAVING clicks > 0
                ORDER BY clicks DESC LIMIT 100";
        $s = db()->prepare($sql);
        $s->execute([$days]);
        $rows = $s->fetchAll();
        foreach ($rows as &$r) {
            $c = (int)$r['clicks'];
            $cv = (int)$r['conversions'];
            $p = (float)$r['payout_total'];
            $r['epc'] = $c > 0 ? round($p / $c, 4) : 0;
            $r['cr']  = $c > 0 ? round(($cv / $c) * 100, 2) : 0;
        }
        apiResponse(['days' => $days, 'report' => $rows]);

    // POST /api/v1/conversions/batch (Admin / Advertiser batch approve or reject)
    case $endpoint === 'conversions/batch' && $method === 'POST':
        $u = apiAuth();
        if (!in_array($u['role'], ['admin', 'advertiser'], true)) {
            apiResponse(['error' => 'Admin or Advertiser access required'], 403);
        }
        if ($u['role'] === 'admin') {
            apiAdmin('conversions');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $body['ids'] ?? []))));
        $newStatus = $body['status'] ?? '';
        if (empty($ids) || !in_array($newStatus, ['approved', 'rejected'], true)) {
            apiResponse(['error' => 'Provide ids array and status (approved|rejected)'], 400);
        }
        $pdo = db();
        $updated = 0;
        require_once __DIR__ . '/../core/tracker.php';
        foreach ($ids as $cid) {
            try {
                $pdo->beginTransaction();
                $selSql = $u['role'] === 'admin'
                    ? "SELECT c.*, COALESCE(NULLIF(c.advertiser_payout,0), o.revenue, o.payout, c.payout) AS adv_revenue FROM conversions c LEFT JOIN offers o ON o.id=c.offer_id WHERE c.id=? FOR UPDATE"
                    : "SELECT c.*, COALESCE(NULLIF(c.advertiser_payout,0), o.revenue, o.payout, c.payout) AS adv_revenue FROM conversions c LEFT JOIN offers o ON o.id=c.offer_id WHERE c.id=? AND c.advertiser_id=? FOR UPDATE";
                $st = $pdo->prepare($selSql);
                $st->execute($u['role'] === 'admin' ? [$cid] : [$cid, (int)$u['id']]);
                $conv = $st->fetch();
                if (!$conv || $conv['status'] === $newStatus) {
                    $pdo->rollBack();
                    continue;
                }
                if ($newStatus === 'approved' && $conv['status'] === 'pending') {
                    $pdo->prepare("UPDATE conversions SET status='approved', approved_by=?, approved_at=NOW() WHERE id=?")->execute([(int)$u['id'], $cid]);
                    if (!empty($conv['affiliate_id']) && empty($conv['balance_credited'])) {
                        $payoutAmt = (float)$conv['payout'];
                        $balRes = applyBalanceChange((int)$conv['affiliate_id'], $payoutAmt, 'Conversion approved (API)', 'conversion', $cid, 'Batch approved via API');
                        if (!empty($balRes['ok'])) {
                            $pdo->prepare("UPDATE users SET total_earned=total_earned+? WHERE id=?")->execute([$payoutAmt, $conv['affiliate_id']]);
                            $pdo->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$cid]);
                        }
                        processManagerCommission($cid, (int)$conv['affiliate_id'], $payoutAmt, (float)($conv['adv_revenue'] ?? $payoutAmt));
                        processReferralCommission($cid, (int)$conv['affiliate_id'], $payoutAmt);
                    }
                    $pdo->commit();
                    $updated++;
                    try { Tracker::refirePostbacks($cid); } catch (Throwable $e) {}
                } elseif ($newStatus === 'rejected') {
                    $pdo->prepare("UPDATE conversions SET status='rejected' WHERE id=?")->execute([$cid]);
                    if (!empty($conv['balance_credited']) && !empty($conv['affiliate_id'])) {
                        $payoutAmt = (float)$conv['payout'];
                        $balRes = applyBalanceChange((int)$conv['affiliate_id'], -$payoutAmt, 'Rejected conversion (API)', 'conversion', $cid, 'Batch rejected via API', true);
                        if (!empty($balRes['ok'])) {
                            $pdo->prepare("UPDATE users SET total_earned=GREATEST(0,total_earned-?) WHERE id=?")->execute([$payoutAmt, $conv['affiliate_id']]);
                            $pdo->prepare("UPDATE conversions SET balance_credited=0 WHERE id=?")->execute([$cid]);
                        }
                    }
                    $pdo->commit();
                    $updated++;
                    if (!empty($conv['advertiser_id']) && !empty($conv['billing_tx_id'])) {
                        try {
                            require_once __DIR__ . '/../core/services/AdvertiserWalletService.php';
                            (new AdvertiserWalletService($pdo))->refundConversion((int)$conv['advertiser_id'], $cid, (float)($conv['advertiser_payout'] ?? $conv['payout']), (int)$u['id'], (string)$u['role'], 'API batch rejected conversion #' . $cid);
                        } catch (Throwable $e) {}
                    }
                } else {
                    $pdo->rollBack();
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
        }
        apiResponse(['ok' => true, 'updated' => $updated, 'status' => $newStatus]);

    // GET /api/v1/webhooks
    case $endpoint === 'webhooks' && $method === 'GET':
        $u = apiAdmin();
        require_once __DIR__ . '/../core/migrations/v20261119_03_enterprise_phase3.php';
        try { run_migration_v20261119_03(); } catch (Exception $e) {}
        $s = db()->query("SELECT id, name, url, events, status, created_at FROM webhooks ORDER BY id DESC");
        apiResponse(['webhooks' => $s->fetchAll()]);

    // POST /api/v1/webhooks
    case $endpoint === 'webhooks' && $method === 'POST':
        $u = apiAdmin();
        require_once __DIR__ . '/../core/migrations/v20261119_03_enterprise_phase3.php';
        try { run_migration_v20261119_03(); } catch (Exception $e) {}
        $name = trim((string)($body['name'] ?? 'API Webhook'));
        $url  = trim((string)($body['url'] ?? ''));
        $events = trim((string)($body['events'] ?? 'conversion.created'));
        require_once __DIR__ . '/../core/webhooks.php';
        if (!WebhookDispatcher::isAllowedUrl($url)) {
            apiResponse(['error' => 'Valid public HTTP/HTTPS webhook URL required'], 400);
        }
        $secret = bin2hex(random_bytes(16));
        db()->prepare("INSERT INTO webhooks (user_id, name, url, events, secret, status) VALUES (?,?,?,?,?,'active')")
           ->execute([$u['id'], $name, $url, $events, $secret]);
        apiResponse(['id' => (int)db()->lastInsertId(), 'name' => $name, 'url' => $url, 'events' => $events, 'secret' => $secret], 201);

    // GET /api/v1/fraud/alerts
    case $endpoint === 'fraud/alerts' && $method === 'GET':
        $u = apiAdmin();
        $s = db()->query("SELECT id, click_id, offer_id, affiliate_id, payout, fraud_score, fraud_reasons, ip, country, created_at FROM conversions WHERE fraud_score >= 65 ORDER BY created_at DESC LIMIT 100");
        apiResponse(['alerts' => $s->fetchAll()]);

    // ── ULTRA-ENTERPRISE 8-MODULE API V3 ENDPOINTS ──

    // GET /api/v1/2fa/status
    case $endpoint === '2fa/status' && $method === 'GET':
        $u = apiAuth();
        require_once __DIR__ . '/../core/migrations/v20261120_01_enterprise_2fa_audit.php';
        require_once __DIR__ . '/../core/services/TwoFactorService.php';
        try { run_migration_v20261120_01(); } catch (Exception $e) {}
        $tfa = new TwoFactorService();
        apiResponse([
            'enabled'         => (bool)($u['two_fa_enabled'] ?? 0),
            'mandatory'       => $tfa->isRoleMandatory((string)$u['role']),
            'recovery_codes'  => $tfa->countRemainingRecoveryCodes((int)$u['id']),
            'trusted_devices' => count($tfa->listTrustedDevices((int)$u['id'])),
        ]);

    // GET /api/v1/audit-logs (Admin or Manager scoped)
    case $endpoint === 'audit-logs' && $method === 'GET':
        $u = apiAuth();
        if (!in_array($u['role'], ['admin', 'manager'], true)) apiResponse(['error' => 'Admin or Manager required'], 403);
        require_once __DIR__ . '/../core/migrations/v20261120_01_enterprise_2fa_audit.php';
        require_once __DIR__ . '/../core/services/AuditService.php';
        try { run_migration_v20261120_01(); } catch (Exception $e) {}
        $filters = [
            'q'             => $_GET['q'] ?? '',
            'actor_role'    => $_GET['role'] ?? '',
            'target_entity' => $_GET['entity'] ?? '',
            'date_from'     => $_GET['from'] ?? '',
            'date_to'       => $_GET['to'] ?? '',
        ];
        if ($u['role'] === 'manager') $filters['actor_id'] = (int)$u['id'];
        $res = (new AuditService())->search($filters, max(1, (int)($_GET['page'] ?? 1)), min(200, max(1, (int)($_GET['limit'] ?? 50))));
        apiResponse($res);

    // GET/POST /api/v1/fraud/subid-blacklist
    case $endpoint === 'fraud/subid-blacklist' && $method === 'GET':
        apiAdmin();
        require_once __DIR__ . '/../core/migrations/v20261120_02_enterprise_ctit_subid_fraud.php';
        try { run_migration_v20261120_02(); } catch (Exception $e) {}
        apiResponse(['rules' => db()->query("SELECT * FROM subid_blacklist ORDER BY id DESC LIMIT 200")->fetchAll()]);

    case $endpoint === 'fraud/subid-blacklist' && $method === 'POST':
        $u = apiAdmin('fraud');
        require_once __DIR__ . '/../core/migrations/v20261120_02_enterprise_ctit_subid_fraud.php';
        require_once __DIR__ . '/../core/services/CtitFraudService.php';
        try { run_migration_v20261120_02(); } catch (Exception $e) {}
        try {
            $id = (new CtitFraudService())->addBlacklistEntry($body, (int)$u['id'], $u['role']);
            apiResponse(['ok' => true, 'id' => $id], 201);
        } catch (Throwable $e) {
            apiResponse(['error' => $e->getMessage()], 400);
        }

    // GET/POST /api/v1/promo-codes
    case $endpoint === 'promo-codes' && $method === 'GET':
        $u = apiAuth();
        require_once __DIR__ . '/../core/migrations/v20261120_03_enterprise_promo_codes.php';
        try { run_migration_v20261120_03(); } catch (Exception $e) {}
        if ($u['role'] === 'admin') {
            apiResponse(['promo_codes' => db()->query("SELECT * FROM promo_codes ORDER BY id DESC LIMIT 200")->fetchAll()]);
        } elseif ($u['role'] === 'affiliate') {
            $s = db()->prepare("SELECT * FROM promo_codes WHERE affiliate_id=? ORDER BY id DESC");
            $s->execute([$u['id']]);
            apiResponse(['promo_codes' => $s->fetchAll()]);
        }
        apiResponse(['error' => 'Not permitted'], 403);

    case $endpoint === 'promo-codes' && $method === 'POST':
        $u = apiAdmin('offers');
        require_once __DIR__ . '/../core/migrations/v20261120_03_enterprise_promo_codes.php';
        require_once __DIR__ . '/../core/services/PromoCodeService.php';
        try { run_migration_v20261120_03(); } catch (Exception $e) {}
        try {
            $id = (new PromoCodeService())->create($body, (int)$u['id'], $u['role']);
            apiResponse(['ok' => true, 'id' => $id], 201);
        } catch (Throwable $e) {
            apiResponse(['error' => $e->getMessage()], 400);
        }

    // POST /api/v1/promo-codes/attribute
    case $endpoint === 'promo-codes/attribute' && $method === 'POST':
        $u = apiAuth();
        if (!in_array($u['role'], ['admin', 'advertiser'], true)) apiResponse(['error' => 'Admin or Advertiser required'], 403);
        require_once __DIR__ . '/../core/migrations/v20261120_03_enterprise_promo_codes.php';
        require_once __DIR__ . '/../core/services/PromoCodeService.php';
        try { run_migration_v20261120_03(); } catch (Exception $e) {}
        $promoSvc = new PromoCodeService();
        $promoCodeStr = trim((string)($body['promo_code'] ?? ''));
        // Prevent cross-advertiser IDOR on promo code attribution
        if ($u['role'] === 'advertiser') {
            $vCheck = $promoSvc->validateCode($promoCodeStr);
            $offerAdvId = (int)($vCheck['promo']['_offer']['advertiser_id'] ?? 0);
            if (empty($vCheck['valid']) || $offerAdvId !== (int)$u['id']) {
                apiResponse(['error' => 'Promo code not found or not owned by this advertiser'], 403);
            }
        }
        $res = $promoSvc->recordPromoConversion(
            $promoCodeStr,
            (float)($body['revenue'] ?? $body['payout'] ?? 0),
            (string)($body['transaction_id'] ?? '')
        );
        apiResponse($res, !empty($res['ok']) ? 201 : 400);

    // GET /api/v1/creatives (RBAC-scoped: affiliates only see active non-expired creatives for public offers or approved private campaigns)
    case $endpoint === 'creatives' && $method === 'GET':
        $u = apiAuth();
        require_once __DIR__ . '/../core/migrations/v20261120_04_enterprise_creatives.php';
        try { run_migration_v20261120_04(); } catch (Exception $e) {}
        $offerId = (int)($_GET['offer_id'] ?? 0);
        if (in_array($u['role'], ['admin', 'manager'], true)) {
            $sql = "SELECT id, offer_id, title, creative_type, format_size, width, height, file_path, geo_targets, device_targets, tags, expires_at, status FROM creatives WHERE status='active'" . ($offerId ? " AND offer_id=" . $offerId : "") . " ORDER BY id DESC LIMIT 100";
            apiResponse(['creatives' => db()->query($sql)->fetchAll()]);
        } elseif ($u['role'] === 'advertiser') {
            $sql = "SELECT cr.id, cr.offer_id, cr.title, cr.creative_type, cr.format_size, cr.width, cr.height, cr.file_path, cr.geo_targets, cr.device_targets, cr.tags, cr.expires_at, cr.status
                    FROM creatives cr JOIN offers o ON o.id=cr.offer_id
                    WHERE cr.status='active' AND o.advertiser_id=?" . ($offerId ? " AND cr.offer_id=" . $offerId : "") . " ORDER BY cr.id DESC LIMIT 100";
            $st = db()->prepare($sql);
            $st->execute([$u['id']]);
            apiResponse(['creatives' => $st->fetchAll()]);
        } else {
            // Affiliate: only public active offers OR private offers where affiliate has an active campaign
            $sql = "SELECT cr.id, cr.offer_id, cr.title, cr.creative_type, cr.format_size, cr.width, cr.height, cr.file_path, cr.geo_targets, cr.device_targets, cr.tags, cr.expires_at, cr.status
                    FROM creatives cr
                    JOIN offers o ON o.id=cr.offer_id
                    LEFT JOIN campaigns c ON c.offer_id=o.id AND c.affiliate_id=? AND c.status='active'
                    WHERE cr.status='active' AND o.status='active'
                      AND (cr.expires_at IS NULL OR cr.expires_at > NOW())
                      AND (o.visibility='public' OR c.id IS NOT NULL)" . ($offerId ? " AND cr.offer_id=" . $offerId : "") . "
                    ORDER BY cr.id DESC LIMIT 100";
            $st = db()->prepare($sql);
            $st->execute([$u['id']]);
            apiResponse(['creatives' => $st->fetchAll()]);
        }

    // GET /api/v1/offers/{id}/targeting
    case preg_match('#^offers/(\d+)/targeting$#', $endpoint, $m) && $method === 'GET':
        $u = apiAuth();
        $oid = (int)$m[1];
        $s = db()->prepare("SELECT id, advertiser_id, visibility, status, geo_targets, device_targets, os_targets, browser_targets, language_targets, language_exclude, isp_targets, schedule_start_at, schedule_end_at, schedule_timezone, dayparting_json, schedule_override FROM offers WHERE id=? LIMIT 1");
        $s->execute([$oid]);
        $row = $s->fetch();
        if (!$row) apiResponse(['error' => 'Offer not found'], 404);
        if ($u['role'] === 'advertiser' && (int)$row['advertiser_id'] !== (int)$u['id']) {
            apiResponse(['error' => 'Access denied for this offer'], 403);
        }
        if ($u['role'] === 'affiliate') {
            $allowed = ($row['status'] === 'active' && $row['visibility'] === 'public');
            if (!$allowed && $row['status'] === 'active') {
                $cs = db()->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=? AND status='active' LIMIT 1");
                $cs->execute([$oid, $u['id']]);
                $allowed = (bool)$cs->fetch();
            }
            if (!$allowed) apiResponse(['error' => 'Access denied for this offer'], 403);
        }
        unset($row['advertiser_id'], $row['visibility'], $row['status']);
        apiResponse(['targeting' => $row]);

    // GET /api/v1/advertiser/wallet
    case $endpoint === 'advertiser/wallet' && $method === 'GET':
        $u = apiAuth();
        if (!in_array($u['role'], ['admin', 'advertiser'], true)) apiResponse(['error' => 'Not allowed'], 403);
        require_once __DIR__ . '/../core/migrations/v20261120_06_enterprise_advertiser_wallet.php';
        require_once __DIR__ . '/../core/services/AdvertiserWalletService.php';
        try { run_migration_v20261120_06(); } catch (Exception $e) {}
        $advId = $u['role'] === 'admin' ? (int)($_GET['advertiser_id'] ?? 0) : (int)$u['id'];
        if (!$advId) apiResponse(['error' => 'advertiser_id required'], 400);
        $svc = new AdvertiserWalletService();
        apiResponse(['wallet' => $svc->ensureWallet($advId), 'reconciliation' => $svc->reconcileWallet($advId)]);

    // GET /api/v1/advertiser/invoices
    case $endpoint === 'advertiser/invoices' && $method === 'GET':
        $u = apiAuth();
        if (!in_array($u['role'], ['admin', 'advertiser'], true)) apiResponse(['error' => 'Not allowed'], 403);
        require_once __DIR__ . '/../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
        try { run_migration_v20261120_07(); } catch (Exception $e) {}
        if ($u['role'] === 'admin') {
            apiResponse(['invoices' => db()->query("SELECT * FROM advertiser_invoices ORDER BY id DESC LIMIT 100")->fetchAll()]);
        }
        $s = db()->prepare("SELECT * FROM advertiser_invoices WHERE advertiser_id=? ORDER BY id DESC LIMIT 100");
        $s->execute([$u['id']]);
        apiResponse(['invoices' => $s->fetchAll()]);

    // GET /api/v1/payouts/crypto
    case $endpoint === 'payouts/crypto' && $method === 'GET':
        $u = apiAuth();
        require_once __DIR__ . '/../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
        try { run_migration_v20261120_07(); } catch (Exception $e) {}
        if ($u['role'] === 'admin') {
            apiResponse(['payouts' => db()->query("SELECT * FROM crypto_payout_transactions ORDER BY id DESC LIMIT 100")->fetchAll()]);
        }
        $s = db()->prepare("SELECT * FROM crypto_payout_transactions WHERE affiliate_id=? ORDER BY id DESC LIMIT 100");
        $s->execute([$u['id']]);
        apiResponse(['payouts' => $s->fetchAll()]);

    // ── ADMIN ONLY ──

    // GET /api/v1/admin/affiliates
    case str_starts_with($endpoint, 'admin/') && $method === 'GET':
        $sub = substr($endpoint, 6);
        $reqPerm = ($sub === 'affiliates') ? 'users' : (($sub === 'fraud' || $sub === 'ip-intel') ? 'fraud' : 'system');
        $u = apiAdmin($reqPerm);
        if ($sub === 'affiliates') {
            $s = db()->query("SELECT id, username, email, status, balance, total_earned, created_at FROM users WHERE role='affiliate' ORDER BY created_at DESC LIMIT 100");
            apiResponse(['affiliates' => $s->fetchAll()]);
        } elseif ($sub === 'fraud') {
            require_once __DIR__ . '/../core/fraud_engine/FraudEngine.php';
            try { run_migration_v20261203_01(db()); } catch (Throwable $e) {}
            $days = max(1, min(90, (int)($_GET['days'] ?? 7)));
            $since = date('Y-m-d H:i:s', time() - $days * 86400);
            $summary = [
                'total_analyzed' => 0, 'fraud_detected' => 0, 'blocked' => 0,
                'bots' => 0, 'vpns' => 0, 'proxies' => 0, 'tors' => 0, 'datacenters' => 0,
                'avg_score' => 0.0, 'avg_latency_ms' => 0.0,
            ];
            $events = [];
            try {
                $st = db()->prepare(
                    "SELECT COUNT(*) total_analyzed,
                            SUM(CASE WHEN action_taken IN ('block','restrict') OR risk_score>=60 THEN 1 ELSE 0 END) fraud_detected,
                            SUM(CASE WHEN action_taken='block' THEN 1 ELSE 0 END) blocked,
                            SUM(is_bot) bots, SUM(is_vpn) vpns, SUM(is_proxy) proxies,
                            SUM(is_tor) tors, SUM(is_datacenter) datacenters,
                            ROUND(AVG(risk_score), 2) avg_score,
                            ROUND(AVG(latency_ms), 2) avg_latency_ms
                     FROM fraud_events WHERE created_at >= ?"
                );
                $st->execute([$since]);
                $row = $st->fetch();
                if ($row) {
                    foreach ($summary as $k => $_) {
                        $summary[$k] = is_float($summary[$k]) ? (float)($row[$k] ?? 0) : (int)($row[$k] ?? 0);
                    }
                }
                $ev = db()->prepare("SELECT * FROM fraud_events WHERE created_at >= ? ORDER BY id DESC LIMIT 200");
                $ev->execute([$since]);
                $events = $ev->fetchAll();
            } catch (Throwable $e) {}
            $legacyLogs = [];
            try {
                $legacyLogs = db()->query("SELECT * FROM fraud_logs ORDER BY created_at DESC LIMIT 200")->fetchAll();
            } catch (Throwable $e) {}
            apiResponse([
                'window_days'  => $days,
                'summary'      => $summary,
                'fraud_events' => $events,
                'fraud_logs'   => $legacyLogs,
            ]);
        } elseif ($sub === 'ip-intel') {
            $ip = trim((string)($_GET['ip'] ?? ''));
            if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
                apiResponse(['error' => 'Valid ?ip= parameter required'], 400);
            }
            require_once __DIR__ . '/../core/fraud_engine/FraudEngine.php';
            $engine = new FraudEngine(db(), true);
            apiResponse(['ip_intelligence' => $engine->inspectIp($ip)]);
        }
        apiResponse(['error' => 'Unknown admin endpoint'], 404);

    // ── DEFAULT ──
    default:
        apiResponse(['error' => 'Endpoint not found', 'available' => ['status', 'me', 'offers', 'offers/{id}/goals', 'campaigns', 'conversions', 'conversions/batch', 'stats', 'reports/epc', 'webhooks', 'fraud/alerts', 'chat', 'notifications', 'admin/affiliates', 'admin/fraud', 'admin/ip-intel']], 404);
}
