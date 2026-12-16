<?php
$db = db();

// Lazy schema migration for balance ledger / idempotency flags
foreach ([
    "ALTER TABLE conversions ADD COLUMN IF NOT EXISTS balance_credited TINYINT(1) NOT NULL DEFAULT 0",
    "ALTER TABLE conversions ADD COLUMN IF NOT EXISTS traffic_source VARCHAR(100) DEFAULT NULL AFTER device",
    "ALTER TABLE payment_requests ADD COLUMN IF NOT EXISTS balance_deducted TINYINT(1) NOT NULL DEFAULT 0",
    "CREATE TABLE IF NOT EXISTS balance_transactions (
        id BIGINT NOT NULL AUTO_INCREMENT,
        user_id INT NOT NULL,
        amount DECIMAL(15,4) NOT NULL,
        type ENUM('credit','debit') NOT NULL,
        reason VARCHAR(80) NOT NULL,
        reference_type VARCHAR(40) DEFAULT NULL,
        reference_id INT DEFAULT NULL,
        balance_before DECIMAL(15,4) NOT NULL DEFAULT 0,
        balance_after DECIMAL(15,4) NOT NULL DEFAULT 0,
        notes VARCHAR(500) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY user_id (user_id), KEY reference (reference_type, reference_id), KEY created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
] as $sql) { try { $db->exec($sql); } catch (Exception $e) {} }

// Auto-heal / backfill traffic sources from referer and user-agent
Tracker::backfillTrafficSources();

$filterStatus = $_GET['status'] ?? 'all';
$search = trim($_GET['q'] ?? '');
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo = $_GET['to'] ?? date('Y-m-d');

// Handle bulk/single actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/conversions'); }
    $action = $_POST['action'] ?? '';
    $convId = (int)($_POST['id'] ?? 0);
    $bulkIds = array_map('intval', $_POST['bulk_ids'] ?? []);

    if ($action === 'approve_dispute' && $convId) {
        try {
            $dStmt = $db->prepare("SELECT * FROM conversion_adjustment_requests WHERE id=? AND status='pending'");
            $dStmt->execute([$convId]);
            $disp = $dStmt->fetch();
            if ($disp) {
                $db->beginTransaction();
                $cStmt = $db->prepare("SELECT * FROM conversions WHERE id=? FOR UPDATE");
                $cStmt->execute([$disp['conversion_id']]);
                $cv = $cStmt->fetch();
                if ($cv) {
                    $newSt = $disp['requested_status'];
                    $newPay = $disp['requested_payout'] !== null ? (float)$disp['requested_payout'] : (float)$cv['payout'];
                    $db->prepare("UPDATE conversions SET status=?, payout=? WHERE id=?")->execute([$newSt, $newPay, $cv['id']]);
                    if ($newSt === 'approved' && empty($cv['balance_credited']) && $newPay > 0) {
                        applyBalanceChange((int)$cv['affiliate_id'], $newPay, 'Conversion approved (dispute #' . $disp['id'] . ')', 'conversion', (int)$cv['id'], 'Approved via manager dispute');
                        $db->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$cv['id']]);
                    }
                }
                $admNotes = trim($_POST['admin_notes'] ?? 'Approved by admin');
                $db->prepare("UPDATE conversion_adjustment_requests SET status='approved', reviewed_by=?, admin_notes=?, reviewed_at=NOW() WHERE id=?")->execute([$user['id'], $admNotes, $disp['id']]);
                $db->commit();
                managerAuditLog($user, 'conversion.dispute_approve', 'conversion_adjustment_request', $disp['id'], ['status' => 'pending'], ['status' => 'approved', 'conversion_id' => $disp['conversion_id']], $admNotes);
                notify((int)$disp['manager_id'], 'Dispute #' . $disp['id'] . ' Approved', 'Your adjustment request for Conv #' . $disp['conversion_id'] . ' was approved by Admin.', 'success');
                if (function_exists('sendManagerTelegramAlert')) {
                    sendManagerTelegramAlert((int)$disp['manager_id'], 'Dispute #' . $disp['id'] . ' Approved', 'Your adjustment request for Conv #' . $disp['conversion_id'] . ' was approved by Admin.');
                }
                flash('success', 'Manager dispute #' . $disp['id'] . ' approved and applied.');
            }
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Failed to approve dispute: ' . $e->getMessage());
        }
        redirect('/admin/conversions?status=' . $filterStatus);
    } elseif ($action === 'reject_dispute' && $convId) {
        try {
            $dStmt = $db->prepare("SELECT * FROM conversion_adjustment_requests WHERE id=? AND status='pending'");
            $dStmt->execute([$convId]);
            $disp = $dStmt->fetch();
            if ($disp) {
                $admNotes = trim($_POST['admin_notes'] ?? 'Rejected by admin');
                $db->prepare("UPDATE conversion_adjustment_requests SET status='rejected', reviewed_by=?, admin_notes=?, reviewed_at=NOW() WHERE id=?")->execute([$user['id'], $admNotes, $disp['id']]);
                managerAuditLog($user, 'conversion.dispute_reject', 'conversion_adjustment_request', $disp['id'], ['status' => 'pending'], ['status' => 'rejected'], $admNotes);
                notify((int)$disp['manager_id'], 'Dispute #' . $disp['id'] . ' Rejected', 'Your adjustment request for Conv #' . $disp['conversion_id'] . ' was rejected. Notes: ' . $admNotes, 'danger');
                flash('success', 'Manager dispute #' . $disp['id'] . ' rejected.');
            }
        } catch (Exception $e) {}
        redirect('/admin/conversions?status=' . $filterStatus);
    } elseif ($action === 'mark_fraud' && $convId) {
        require_once __DIR__ . '/../../core/fraud.php';
        FraudDetector::markConversionFraud($convId, true, $user['id']);
        flash('warning', 'Conversion #' . $convId . ' marked as fraud and rejected.');
        redirect('/admin/conversions?status=' . $filterStatus);
    } elseif ($action === 'unmark_fraud' && $convId) {
        require_once __DIR__ . '/../../core/fraud.php';
        FraudDetector::markConversionFraud($convId, false, $user['id']);
        // Restore to pending for re-review
        db()->prepare("UPDATE conversions SET status='pending' WHERE id=? AND status='rejected'")->execute([$convId]);
        flash('success', 'Fraud mark removed from conversion #' . $convId . '. Restored to pending.');
        redirect('/admin/conversions?status=' . $filterStatus);
    } elseif ($action === 'approve' && $convId) {
        $s = $db->prepare("SELECT c.*, COALESCE(o.revenue, o.payout, c.payout) as adv_revenue FROM conversions c LEFT JOIN offers o ON c.offer_id=o.id WHERE c.id=?"); $s->execute([$convId]);
        $conv = $s->fetch();
        if ($conv && $conv['status'] === 'pending') {
            $db->prepare("UPDATE conversions SET status='approved', approved_by=?, approved_at=NOW() WHERE id=?")->execute([$user['id'], $convId]);
            if ($conv['affiliate_id'] && empty($conv['balance_credited'])) {
                $res = applyBalanceChange((int)$conv['affiliate_id'], (float)$conv['payout'], 'Conversion approved', 'conversion', (int)$convId, 'Approved conversion #' . $convId);
                if ($res['ok']) {
                    $db->prepare("UPDATE users SET total_earned=total_earned+? WHERE id=?")->execute([$conv['payout'], $conv['affiliate_id']]);
                    $db->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$convId]);
                }
                processManagerCommission((int)$convId, (int)$conv['affiliate_id'], (float)$conv['payout'], (float)$conv['adv_revenue']);
                processReferralCommission((int)$convId, (int)$conv['affiliate_id'], (float)$conv['payout']);
                notify($conv['affiliate_id'], 'Conversion Approved', 'Your conversion of ' . formatMoney($conv['payout']) . ' has been approved!', 'success');
            }
            // Fire postbacks automatically on approval
            require_once __DIR__ . '/../../core/tracker.php';
            Tracker::refirePostbacks($convId);
            try {
                require_once __DIR__ . '/../../core/services/AuditService.php';
                (new AuditService($db))->log((int)$user['id'], (string)$user['role'], 'conversion.approved', 'conversion', (string)$convId, ['status' => 'pending'], ['status' => 'approved', 'payout' => (float)$conv['payout']], 'Admin approved conversion');
            } catch (Throwable $e) {}
            flash('success', 'Conversion approved and postback fired.');
        }
    } elseif ($action === 'reject' && $convId) {
        $s = $db->prepare("SELECT * FROM conversions WHERE id=?"); $s->execute([$convId]);
        $conv = $s->fetch();
        if ($conv && $conv['status'] !== 'rejected') {
            $db->prepare("UPDATE conversions SET status='rejected' WHERE id=?")->execute([$convId]);
            // Reverse credit if previously approved
            if (!empty($conv['balance_credited']) && $conv['affiliate_id']) {
                $res = applyBalanceChange((int)$conv['affiliate_id'], -(float)$conv['payout'], 'Rejected conversion', 'conversion', (int)$convId, 'Reversal for rejected conversion #' . $convId, true);
                if ($res['ok']) {
                    $db->prepare("UPDATE users SET total_earned=GREATEST(0,total_earned-?) WHERE id=?")->execute([$conv['payout'], $conv['affiliate_id']]);
                    $db->prepare("UPDATE conversions SET balance_credited=0 WHERE id=?")->execute([$convId]);
                    notify((int)$conv['affiliate_id'], 'Conversion Rejected', 'Your previously approved conversion of ' . formatMoney($conv['payout']) . ' has been rejected. The amount was deducted from your balance.', 'warning');
                }
            }
            // Refund advertiser prepaid wallet if this conversion was billed to the wallet
            if (!empty($conv['advertiser_id']) && !empty($conv['billing_tx_id'])) {
                try {
                    require_once __DIR__ . '/../../core/services/AdvertiserWalletService.php';
                    (new AdvertiserWalletService($db))->refundConversion((int)$conv['advertiser_id'], $convId, (float)($conv['advertiser_payout'] ?? $conv['payout']), (int)$user['id'], (string)$user['role'], 'Admin rejected conversion #' . $convId);
                } catch (Throwable $e) {}
            }
            try {
                require_once __DIR__ . '/../../core/services/AuditService.php';
                (new AuditService($db))->log((int)$user['id'], (string)$user['role'], 'conversion.rejected', 'conversion', (string)$convId, ['status' => $conv['status']], ['status' => 'rejected', 'payout' => (float)$conv['payout']], 'Admin rejected conversion');
            } catch (Throwable $e) {}
            flash('success', 'Conversion rejected.');
        } else {
            flash('info', 'Conversion already rejected.');
        }
    } elseif ($action === 'manual_create') {
        // Feature 4+5: Admin manually creates a conversion using click_id
        require_once __DIR__ . '/../../core/tracker.php';
        $clickId  = trim($_POST['click_id'] ?? '');
        $payout   = (float)($_POST['payout'] ?? 0);
        $txId     = trim($_POST['transaction_id'] ?? '');
        $notes    = trim($_POST['notes'] ?? '');
        $autoApprove = !empty($_POST['auto_approve']);

        if (!$clickId) { flash('danger', 'Click ID is required.'); redirect('/admin/conversions'); }

        // Verify click exists
        $clickRow = $db->prepare("SELECT * FROM clicks WHERE click_id=?");
        $clickRow->execute([$clickId]);
        $click = $clickRow->fetch();
        if (!$click) { flash('danger', "Click ID '$clickId' not found."); redirect('/admin/conversions'); }

        // Resolve offer / campaign payout & advertiser payout (supports RevShare % of advertiser payout)
        $offerMeta = null;
        if ($click['offer_id']) {
            $oRow = $db->prepare("SELECT payout, revenue, payout_type, revshare_percentage FROM offers WHERE id=?");
            $oRow->execute([$click['offer_id']]);
            $offerMeta = $oRow->fetch() ?: null;
        }
        $advPayout = $offerMeta ? (float)($offerMeta['revenue'] ?: $offerMeta['payout']) : $payout;

        if (!$payout) {
            if ($offerMeta && strcasecmp((string)($offerMeta['payout_type'] ?? ''), 'RevShare') === 0) {
                $payout = calculateRevSharePayout($advPayout, (float)($offerMeta['revshare_percentage'] ?? 0));
            } else {
                if ($click['campaign_id']) {
                    $campRow = $db->prepare("SELECT c.custom_payout, o.payout FROM campaigns c JOIN offers o ON c.offer_id=o.id WHERE c.id=?");
                    $campRow->execute([$click['campaign_id']]);
                    $camp = $campRow->fetch();
                    $payout = $camp ? ((float)($camp['custom_payout'] ?: $camp['payout'])) : 0;
                }
                if (!$payout && $offerMeta) {
                    $payout = (float)$offerMeta['payout'];
                }
            }
        }

        $newStatus = $autoApprove ? 'approved' : 'pending';
        $manualTs  = (!empty($click['traffic_source']) && strtolower($click['traffic_source']) !== 'direct')
            ? $click['traffic_source']
            : Tracker::detectTrafficSource($click['referer'] ?? null, $click, $click['smartlink_id'] ?? null, $click['user_agent'] ?? null);
        $db->prepare("INSERT INTO conversions (click_id, campaign_id, offer_id, affiliate_id, advertiser_id, payout, advertiser_payout, status, transaction_id, ip, country, device, traffic_source, sub1, sub2, sub3, sub4, sub5, notes, postback_fired, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,NOW())")
            ->execute([
                $clickId,
                $click['campaign_id'],
                $click['offer_id'],
                $click['affiliate_id'],
                null,
                $payout,
                $advPayout,
                $newStatus,
                $txId ?: null,
                $click['ip'],
                $click['country'],
                $click['device'],
                $manualTs,
                $click['sub1'],
                $click['sub2'],
                $click['sub3'],
                $click['sub4'],
                $click['sub5'],
                $notes ?: null,
            ]);
        $newConvId = (int)$db->lastInsertId();

        if ($newStatus === 'approved' && $click['affiliate_id']) {
            $db->prepare("UPDATE conversions SET approved_by=?, approved_at=NOW() WHERE id=?")->execute([$user['id'], $newConvId]);
            $res = applyBalanceChange((int)$click['affiliate_id'], (float)$payout, 'Conversion approved', 'conversion', $newConvId, 'Manual conversion #' . $newConvId);
            if ($res['ok']) {
                $db->prepare("UPDATE users SET total_earned=total_earned+? WHERE id=?")->execute([$payout, $click['affiliate_id']]);
                $db->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$newConvId]);
            }
            processManagerCommission($newConvId, (int)$click['affiliate_id'], $payout, $advPayout);
            processReferralCommission($newConvId, (int)$click['affiliate_id'], $payout);
            notify($click['affiliate_id'], 'Conversion Approved', 'A manual conversion of ' . formatMoney($payout) . ' has been approved!', 'success');
            // Feature 5: Fire postback immediately
            Tracker::refirePostbacks($newConvId);
            flash('success', "Manual conversion #$newConvId created, approved, and postback fired.");
        } else {
            flash('success', "Manual conversion #$newConvId created (pending approval).");
        }
    } elseif ($action === 'refire' && $convId) {
        require_once __DIR__ . '/../../core/tracker.php';
        $r = Tracker::refirePostbacks($convId);
        if ($r['ok']) {
            flash('success', 'Refired ' . $r['fired'] . ' postback(s) — ' . $r['success'] . ' success, ' . $r['failed'] . ' failed.');
        } else {
            flash('danger', 'Refire failed: ' . ($r['message'] ?? 'unknown error'));
        }
    } elseif ($action === 'bulk_approve' && !empty($bulkIds)) {
        require_once __DIR__ . '/../../core/tracker.php';
        $placeholders = implode(',', array_fill(0, count($bulkIds), '?'));
        $s = $db->prepare("SELECT c.*, COALESCE(o.revenue, o.payout, c.payout) as adv_revenue FROM conversions c LEFT JOIN offers o ON c.offer_id=o.id WHERE c.id IN ($placeholders) AND c.status='pending'");
        $s->execute($bulkIds);
        $approved = 0;
        foreach ($s->fetchAll() as $conv) {
            $db->prepare("UPDATE conversions SET status='approved', approved_by=?, approved_at=NOW() WHERE id=?")->execute([$user['id'], $conv['id']]);
            if ($conv['affiliate_id'] && empty($conv['balance_credited'])) {
                $res = applyBalanceChange((int)$conv['affiliate_id'], (float)$conv['payout'], 'Conversion approved', 'conversion', (int)$conv['id'], 'Bulk approved conversion #' . $conv['id']);
                if ($res['ok']) {
                    $db->prepare("UPDATE users SET total_earned=total_earned+? WHERE id=?")->execute([$conv['payout'], $conv['affiliate_id']]);
                    $db->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$conv['id']]);
                }
                processManagerCommission((int)$conv['id'], (int)$conv['affiliate_id'], (float)$conv['payout'], (float)$conv['adv_revenue']);
                processReferralCommission((int)$conv['id'], (int)$conv['affiliate_id'], (float)$conv['payout']);
            }
            // Fire postbacks for each approved conversion
            Tracker::refirePostbacks((int)$conv['id']);
            $approved++;
        }
        flash('success', $approved . ' conversions approved and postbacks fired.');
    }
    redirect('/admin/conversions?status=' . $filterStatus);
}

$filterStatus = $_GET['status'] ?? 'all';
$search = trim($_GET['q'] ?? '');
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo = $_GET['to'] ?? date('Y-m-d');
$trafficSourceFilter = trim($_GET['traffic_source'] ?? '');

// Build query
$where = ["1=1"];
$params = [];
if ($filterStatus !== 'all') { $where[] = 'c.status=?'; $params[] = $filterStatus; }
if ($trafficSourceFilter) { $where[] = 'c.traffic_source=?'; $params[] = $trafficSourceFilter; }
if ($search) { $where[] = '(u.username LIKE ? OR o.name LIKE ? OR c.transaction_id LIKE ? OR c.traffic_source LIKE ?)'; $params = array_merge($params, ["%$search%", "%$search%", "%$search%", "%$search%"]); }
if ($dateFrom) { $where[] = 'DATE(c.created_at) >= ?'; $params[] = $dateFrom; }
if ($dateTo) { $where[] = 'DATE(c.created_at) <= ?'; $params[] = $dateTo; }
$whereStr = implode(' AND ', $where);

$totalStmt = $db->prepare("SELECT COUNT(*) FROM conversions c LEFT JOIN users u ON c.affiliate_id=u.id LEFT JOIN offers o ON c.offer_id=o.id WHERE $whereStr");
$totalStmt->execute($params);
$total = (int)$totalStmt->fetchColumn();
$totalRevenue = (function() use ($db, $whereStr, $params) {
    $s = $db->prepare("SELECT COALESCE(SUM(c.payout),0) FROM conversions c LEFT JOIN users u ON c.affiliate_id=u.id LEFT JOIN offers o ON c.offer_id=o.id WHERE $whereStr AND c.status='approved'");
    $s->execute($params);
    return (float)$s->fetchColumn();
})();

$perPage = 30;
$currentPage = max(1, (int)($_GET['p'] ?? 1));
$offset = ($currentPage - 1) * $perPage;

$stmt = $db->prepare("SELECT c.*, u.username as affiliate_name, o.name as offer_name, adv.username as advertiser_name,
        cl.referer as cl_referer, cl.user_agent as cl_ua, cl.traffic_source as cl_ts,
        COALESCE(c.fraud_score, 0) as fraud_score,
        COALESCE(c.fraud_reasons, '') as fraud_reasons,
        COALESCE(c.marked_fraud, 0) as marked_fraud,
        (SELECT COUNT(*) FROM postback_logs pl WHERE pl.conversion_id=c.id) AS postback_attempts,
        (SELECT COUNT(*) FROM postback_logs pl WHERE pl.conversion_id=c.id AND pl.status='success') AS postback_successes,
        (SELECT COUNT(*) FROM postback_logs pl WHERE pl.conversion_id=c.id AND pl.status='failed') AS postback_failures
    FROM conversions c
    LEFT JOIN users u ON c.affiliate_id=u.id
    LEFT JOIN offers o ON c.offer_id=o.id
    LEFT JOIN users adv ON c.advertiser_id=adv.id
    LEFT JOIN clicks cl ON c.click_id=cl.click_id
    WHERE $whereStr
    ORDER BY c.created_at DESC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$conversions = $stmt->fetchAll();

$statusCounts = [];
foreach (['all', 'pending', 'approved', 'rejected', 'auto_hidden'] as $st) {
    $q = $st === 'all'
        ? "SELECT COUNT(*) FROM conversions c WHERE DATE(c.created_at)>=? AND DATE(c.created_at)<=?"
        : "SELECT COUNT(*) FROM conversions c WHERE status='$st' AND DATE(c.created_at)>=? AND DATE(c.created_at)<=?";
    $s = $db->prepare($q); $s->execute([$dateFrom, $dateTo]);
    $statusCounts[$st] = (int)$s->fetchColumn();
}

$pendingDisputes = [];
try {
    $pendingDisputes = $db->query("SELECT d.*, m.username AS mgr_name, u.username AS aff_name, c.status AS cur_status, c.payout AS cur_payout
        FROM conversion_adjustment_requests d
        LEFT JOIN users m ON m.id = d.manager_id
        LEFT JOIN users u ON u.id = d.affiliate_id
        LEFT JOIN conversions c ON c.id = d.conversion_id
        WHERE d.status = 'pending'
        ORDER BY d.created_at DESC LIMIT 20")->fetchAll();
} catch (Exception $e) {}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Conversions</h1>
    <p>Track, approve, and manage all affiliate conversions.</p>
  </div>
  <div style="display:flex;gap:8px">
    <span style="display:flex;align-items:center;gap:6px;padding:8px 14px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.2);border-radius:8px;font-size:13px;color:#10b981">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/></svg>
      <?= formatMoney($totalRevenue) ?> approved
    </span>
    <button class="btn btn-primary btn-sm" data-modal="manualConvModal">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:5px"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      Manual Conversion
    </button>
  </div>
</div>

<!-- Filters -->
<?php if (!empty($pendingDisputes)): ?>
<div class="card" style="margin-bottom:16px;border-left:3px solid var(--yellow)">
  <div class="card-header">
    <span class="card-title" style="color:var(--yellow)">Pending Manager Conversion Disputes (<?= count($pendingDisputes) ?>)</span>
    <span style="font-size:12px;color:var(--text-muted)">Maker-Checker review queue</span>
  </div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>Manager</th><th>Conv / Affiliate</th><th>Current</th><th>Requested</th><th>Reason</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($pendingDisputes as $pd): ?>
        <tr>
          <td class="mono">#<?= (int)$pd['id'] ?></td>
          <td class="cell-primary"><?= e($pd['mgr_name'] ?? '—') ?></td>
          <td><span class="mono">#<?= (int)$pd['conversion_id'] ?></span> · <?= e($pd['aff_name'] ?? '—') ?></td>
          <td><span class="badge badge-<?= e($pd['cur_status'] ?? 'pending') ?>"><?= e($pd['cur_status'] ?? '—') ?></span> <?= formatMoney((float)($pd['cur_payout'] ?? 0)) ?></td>
          <td><span class="badge badge-<?= $pd['requested_status'] === 'approved' ? 'active' : 'rejected' ?>"><?= e($pd['requested_status']) ?></span> <?= $pd['requested_payout'] !== null ? formatMoney((float)$pd['requested_payout']) : '' ?></td>
          <td style="font-size:12px;max-width:240px"><?= e($pd['reason']) ?></td>
          <td>
            <div style="display:flex;gap:4px">
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="approve_dispute"><input type="hidden" name="id" value="<?= (int)$pd['id'] ?>"><button class="btn btn-success btn-xs" data-confirm="Approve dispute #<?= (int)$pd['id'] ?> and apply to Conv #<?= (int)$pd['conversion_id'] ?>?">Approve</button></form>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reject_dispute"><input type="hidden" name="id" value="<?= (int)$pd['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Reject dispute #<?= (int)$pd['id'] ?>?">Reject</button></form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:16px">
    <form method="GET" class="filter-bar">
      <div class="search-box">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
        <input type="text" name="q" class="form-control" placeholder="Search affiliate, offer, txid..." value="<?= e($search) ?>" style="padding-left:32px;width:240px">
      </div>
      <input type="hidden" name="status" value="<?= e($filterStatus) ?>">
      <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:160px">
      <input type="date" name="to" class="form-control" value="<?= e($dateTo) ?>" style="width:160px">
      <select name="traffic_source" class="form-select" style="width:160px">
        <option value="">All Sources</option>
        <?php foreach (['Facebook','Google','TikTok','Telegram','Twitter / X','YouTube','Pinterest','LinkedIn','Reddit','Bing','Yahoo','Yandex','Email','Direct','SmartLink','API','Unknown'] as $src): ?>
        <option value="<?= $src ?>" <?= $trafficSourceFilter===$src?'selected':'' ?>><?= $src ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/admin/conversions" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<!-- Status Tabs -->
<div class="tabs" style="margin-bottom:16px">
  <?php foreach (['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'auto_hidden' => 'Auto-Hidden'] as $k => $label): ?>
  <a href="?status=<?= $k ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>" class="tab-btn <?= $filterStatus === $k ? 'active' : '' ?>">
    <?= $label ?> <span style="background:rgba(255,255,255,.08);padding:1px 6px;border-radius:10px;font-size:11px"><?= $statusCounts[$k] ?></span>
  </a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="card-header">
    <form method="POST" id="bulkForm">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="bulk_approve">
      <button type="submit" class="btn btn-success btn-sm" <?= $filterStatus !== 'pending' ? 'disabled' : '' ?> onclick="collectBulkIds()">
        Bulk Approve Selected
      </button>
    </form>
    <span class="text-muted" style="font-size:13px"><?= $total ?> total conversions</span>
  </div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr>
        <th><input type="checkbox" id="selectAll" onclick="toggleAll(this)"></th>
        <th>ID</th>
        <th>Affiliate</th>
        <th>Offer</th>
        <th>Traffic Source</th>
        <th>Payout</th>
        <th>Status</th>
        <th title="Fraud Score (0-100)">🛡️ Score</th>
        <th>Postback</th>
        <th>Country</th>
        <th>Device</th>
        <th>Sub1</th>
        <th>Date</th>
        <th>Actions</th>
      </tr></thead>
      <tbody>
        <?php if (empty($conversions)): ?>
        <tr><td colspan="14"><div class="empty-state" style="padding:32px"><p>No conversions found.</p></div></td></tr>
        <?php else: ?>
        <?php foreach ($conversions as $c):
          $pbAttempts  = (int)($c['postback_attempts'] ?? 0);
          $pbSuccesses = (int)($c['postback_successes'] ?? 0);
          $pbFailures  = (int)($c['postback_failures'] ?? 0);
          if ($pbSuccesses > 0)        { $pbState = 'success'; $pbLabel = 'Fired'; }
          elseif ($pbAttempts === 0)   { $pbState = 'pending'; $pbLabel = 'Not sent'; }
          else                         { $pbState = 'failed';  $pbLabel = 'Failed (' . $pbFailures . ')'; }
          $canRefire = $c['status'] !== 'auto_hidden';
        ?>
        <tr>
          <td><input type="checkbox" class="conv-checkbox" value="<?= $c['id'] ?>"></td>
          <td class="text-muted mono">#<?= $c['id'] ?></td>
          <td class="cell-primary"><?= e($c['affiliate_name'] ?? 'N/A') ?></td>
          <td style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
            <?= e($c['offer_name'] ?? 'N/A') ?>
            <?php if (!empty($c['goal_name']) || !empty($c['goal_id'])): ?>
              <span class="badge badge-purple" style="font-size:9px;padding:1px 5px;margin-left:4px" title="Goal: <?= e($c['goal_id'] ?? '') ?>"><?= e($c['goal_name'] ?: $c['goal_id']) ?></span>
            <?php endif; ?>
          </td>
          <?php
            $ts = $c['traffic_source'] ?? '';
            if (empty($ts) || strtolower($ts) === 'unknown' || strtolower($ts) === 'direct') {
                $resolvedTs = (!empty($c['cl_ts']) && strtolower($c['cl_ts']) !== 'direct')
                    ? $c['cl_ts']
                    : Tracker::detectTrafficSource($c['cl_referer'] ?? null, ['sub1'=>$c['sub1']??'', 'sub2'=>$c['sub2']??''], null, $c['cl_ua'] ?? null);
                if (!empty($resolvedTs) && strtolower($resolvedTs) !== 'direct') {
                    $ts = $resolvedTs;
                } elseif (empty($ts)) {
                    $ts = 'Direct';
                }
            }
          ?>
          <td><span class="badge badge-info" style="font-size:10px;font-weight:600"><?= e($ts) ?></span></td>
          <td>
            <span class="text-success fw-600"><?= formatMoney($c['payout']) ?></span>
            <?php if (!empty($c['advertiser_payout']) && (float)$c['advertiser_payout'] > 0): ?>
            <div style="font-size:10px;color:var(--text-muted)">Adv: <?= formatMoney((float)$c['advertiser_payout']) ?></div>
            <?php endif; ?>
          </td>
          <td>
            <?php if (!empty($c['marked_fraud'])): ?>
              <span class="badge badge-rejected">🚨 FRAUD</span>
            <?php else: ?>
              <span class="badge badge-<?= e($c['status']) ?>"><?= e($c['status']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <?php
              $fs = (int)($c['fraud_score'] ?? 0);
              if ($fs >= 75) $fsColor = '#ef4444';
              elseif ($fs >= 50) $fsColor = '#f59e0b';
              elseif ($fs > 0)  $fsColor = '#10b981';
              else $fsColor = 'var(--text-muted)';
            ?>
            <span title="<?= e($c['fraud_reasons'] ?? 'No fraud signals') ?>" style="font-weight:<?= $fs >= 50 ? '700' : '400' ?>;color:<?= $fsColor ?>;font-size:12px;cursor:help">
              <?= $fs > 0 ? $fs : '—' ?>
            </span>
          </td>
          <td>
            <span class="badge badge-<?= $pbState === 'success' ? 'approved' : ($pbState === 'failed' ? 'rejected' : 'pending') ?>" style="font-size:10px"><?= $pbLabel ?></span>
          </td>
          <td><?= e($c['country'] ?: '—') ?></td>
          <td><?= e($c['device'] ?: '—') ?></td>
          <td class="text-muted mono" style="font-size:11px"><?= e($c['sub1'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j H:i', strtotime($c['created_at'])) ?></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <?php if ($c['status'] === 'pending'): ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                <button class="btn btn-success btn-xs" title="Approve">✓</button>
              </form>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                <button class="btn btn-danger btn-xs" title="Reject">✗</button>
              </form>
              <?php endif; ?>
              <?php if ($canRefire): ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="refire">
                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                <button class="btn btn-secondary btn-xs" data-confirm="Refire postback for conversion #<?= $c['id'] ?>?" title="Refire postback to affiliate tracker">↻ Refire</button>
              </form>
              <?php endif; ?>
              <?php if (empty($c['marked_fraud'])): ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="mark_fraud">
                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                <button class="btn btn-danger btn-xs" data-confirm="Mark conversion #<?= $c['id'] ?> as fraud and reject it?" title="Mark as fraud">🚨 Fraud</button>
              </form>
              <?php else: ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="unmark_fraud">
                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                <button class="btn btn-secondary btn-xs" title="Remove fraud mark">↩ Unmark</button>
              </form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
function toggleAll(cb) {
  document.querySelectorAll('.conv-checkbox').forEach(c => c.checked = cb.checked);
}
function collectBulkIds() {
  const form = document.getElementById('bulkForm');
  document.querySelectorAll('.conv-checkbox:checked').forEach(c => {
    const inp = document.createElement('input');
    inp.type = 'hidden'; inp.name = 'bulk_ids[]'; inp.value = c.value;
    form.appendChild(inp);
  });
}
</script>

<!-- Manual Conversion Modal (Feature 4 & 5) -->
<div class="modal-overlay" id="manualConvModal">
  <div class="modal modal-md">
    <div class="modal-header">
      <h3 class="modal-title">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:8px;vertical-align:-2px"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg>
        Create Manual Conversion
      </h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="manual_create">

        <div class="form-group">
          <label class="form-label">Click ID <span style="color:var(--red)">*</span></label>
          <input type="text" name="click_id" class="form-control" placeholder="Paste the click_id from the tracker" required style="font-family:monospace">
          <div style="font-size:11px;color:var(--text-muted);margin-top:4px">The system will look up the affiliate, offer, country and device from this click automatically.</div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Payout Override ($)</label>
            <input type="number" step="0.0001" min="0" name="payout" class="form-control" placeholder="Leave blank to use offer default">
          </div>
          <div class="form-group">
            <label class="form-label">Transaction ID</label>
            <input type="text" name="transaction_id" class="form-control" placeholder="Optional external txn ID">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Notes</label>
          <textarea name="notes" class="form-control" rows="2" placeholder="Optional admin notes about this manual conversion"></textarea>
        </div>

        <div class="form-group">
          <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer">
            <input type="checkbox" name="auto_approve" style="margin-top:2px" checked>
            <span>
              <strong>Auto-approve & fire postback immediately</strong>
              <div style="font-size:11px;color:var(--text-muted);margin-top:2px">When checked: balance is credited to the affiliate and postback URL is triggered right away using the click_id and payout.</div>
            </span>
          </label>
        </div>

        <div style="background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.2);border-radius:8px;padding:12px;font-size:12px;color:var(--text-muted);margin-bottom:16px">
          <strong style="color:#f59e0b">ℹ️ Postback behavior:</strong> If auto-approved, all active postbacks configured for the affiliate will be fired immediately with the click_id and payout as substitution tokens. If pending, use the Refire button after approving.
        </div>

        <div class="modal-footer" style="padding:0;border:none;margin-top:8px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:5px"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg>
            Create Conversion
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
