<?php
$db = db();

// Ensure balance_transactions table exists (self-heals if migrate.php hasn't been run on this server).
try {
    $db->exec("CREATE TABLE IF NOT EXISTS `balance_transactions` (
      `id` BIGINT NOT NULL AUTO_INCREMENT,
      `user_id` INT NOT NULL,
      `amount` DECIMAL(15,4) NOT NULL,
      `type` ENUM('credit','debit') NOT NULL,
      `reason` VARCHAR(80) NOT NULL,
      `reference_type` VARCHAR(40) DEFAULT NULL,
      `reference_id` INT DEFAULT NULL,
      `balance_before` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
      `balance_after` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
      `notes` VARCHAR(500) DEFAULT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `user_id` (`user_id`),
      KEY `reference` (`reference_type`, `reference_id`),
      KEY `created_at` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) { /* ignore — query fallbacks below will handle missing table */ }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/affiliates'); }
    $action = $_POST['action'] ?? '';
    $aId = (int)($_POST['id'] ?? 0);

    if ($action === 'approve' && $aId) {
        $db->prepare("UPDATE users SET status='active' WHERE id=? AND role='affiliate'")->execute([$aId]);
        notify($aId, 'Account Approved', 'Your affiliate account has been approved. Welcome!', 'success', '/affiliate');
        // Send approval email
        $approvedUser = $db->prepare("SELECT * FROM users WHERE id=?"); $approvedUser->execute([$aId]); $approvedUser = $approvedUser->fetch();
        if ($approvedUser) { try { Mailer::sendAccountApproved($approvedUser); } catch (Exception $e) {} }
        flash('success', 'Affiliate approved.');
    } elseif ($action === 'suspend' && $aId) {
        $db->prepare("UPDATE users SET status='suspended' WHERE id=?")->execute([$aId]);
        flash('success', 'Affiliate suspended.');
    } elseif ($action === 'ban' && $aId) {
        $db->prepare("UPDATE users SET status='banned' WHERE id=?")->execute([$aId]);
        flash('success', 'User banned.');
    } elseif ($action === 'activate' && $aId) {
        $db->prepare("UPDATE users SET status='active' WHERE id=?")->execute([$aId]);
        flash('success', 'Account activated.');
    } elseif ($action === 'reset_2fa' && $aId) {
        require_once __DIR__ . '/../../core/services/TwoFactorService.php';
        $res = (new TwoFactorService($db))->disableForUser($aId, 'affiliate', '', true);
        flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? '2FA reset for affiliate #' . $aId . '.' : ($res['error'] ?? 'Could not reset 2FA.'));
    } elseif ($action === 'edit' && $aId) {
        $username  = trim($_POST['username'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name'] ?? '');
        $company   = trim($_POST['company'] ?? '');
        $country   = trim($_POST['country'] ?? '');
        $skype     = trim($_POST['skype'] ?? '');
        $telegram  = trim($_POST['telegram'] ?? '');
        $notes     = trim($_POST['notes'] ?? '');
        $balance   = (float)($_POST['balance'] ?? 0);
        $managerId = (int)($_POST['manager_id'] ?? 0) ?: null;
        $commType  = in_array($_POST['commission_type'] ?? '', ['cpa','revshare','both']) ? $_POST['commission_type'] : 'cpa';
        $status    = in_array($_POST['status'] ?? '', ['active','pending','suspended','banned']) ? $_POST['status'] : 'pending';
        $refRate       = max(0, min(100, (float)($_POST['referral_commission_rate'] ?? 5)));
        $payoutMod     = (float)($_POST['payout_modifier'] ?? 0);
        $dailyCap      = strlen(trim($_POST['conversion_daily_cap'] ?? '')) ? (int)$_POST['conversion_daily_cap'] : null;
        $monthlyCap    = strlen(trim($_POST['conversion_monthly_cap'] ?? '')) ? (int)$_POST['conversion_monthly_cap'] : null;
        $autoHideConv  = isset($_POST['auto_hide_conversions']) ? 1 : 0;
        $paymentTerms  = in_array($_POST['payment_terms'] ?? '', ['weekly','net15','net30','monthly']) ? $_POST['payment_terms'] : 'net30';
        $minPayout     = max(0, (float)($_POST['min_payout'] ?? 200));

        // Payment method/details (admin-side update)
        try {
            $pmKey = trim($_POST['payment_method'] ?? '');
            if ($pmKey !== '') {
                $pmStmt = $db->prepare("SELECT * FROM payment_methods WHERE method_key=? AND status='active'");
                $pmStmt->execute([$pmKey]);
                $pmRow = $pmStmt->fetch();
                if ($pmRow) {
                    $payload = ['method' => $pmKey];
                    switch ($pmRow['field_type']) {
                        case 'email':
                            $payload['value'] = trim($_POST['adm_pm_value'] ?? '');
                            break;
                        case 'wire':
                            $payload['fields'] = [
                                'name'           => trim($_POST['adm_wire_name'] ?? ''),
                                'bank_name'      => trim($_POST['adm_wire_bank_name'] ?? ''),
                                'address'        => trim($_POST['adm_wire_address'] ?? ''),
                                'swift'          => trim($_POST['adm_wire_swift'] ?? ''),
                                'account_number' => trim($_POST['adm_wire_account'] ?? ''),
                                'routing_number' => trim($_POST['adm_wire_routing'] ?? ''),
                            ];
                            break;
                        case 'crypto':
                            $payload['currency'] = trim($_POST['adm_crypto_currency'] ?? '');
                            $payload['address']  = trim($_POST['adm_crypto_address'] ?? '');
                            break;
                    }
                    $db->prepare("UPDATE users SET payment_method=?, payment_details=? WHERE id=?")
                       ->execute([$pmKey, json_encode($payload), $aId]);
                }
            }
        } catch (Exception $e) { /* silently ignore if payment_methods table not yet created */ }

        $chk = $db->prepare("SELECT id FROM users WHERE (email=? OR username=?) AND id!=?");
        $chk->execute([$email, $username, $aId]);
        if ($chk->fetch()) { flash('danger', 'Email or username already taken.'); redirect('/admin/affiliates'); }

        // Ensure manager_id column exists before updating
        try { $db->query("SELECT manager_id FROM users LIMIT 0"); }
        catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN manager_id INT(11) DEFAULT NULL"); } catch (Exception $e2) {} }

        // Try with newer columns first, fall back if migration hasn't run (preserving manager_id!)
        try {
            $db->prepare("UPDATE users SET username=?, email=?, first_name=?, last_name=?, company=?, country=?, skype=?, telegram=?, notes=?, balance=?, manager_id=?, commission_type=?, status=?, referral_commission_rate=?, payout_modifier=?, conversion_daily_cap=?, conversion_monthly_cap=?, auto_hide_conversions=?, payment_terms=?, min_payout=? WHERE id=?")
               ->execute([$username, $email, $firstName, $lastName, $company, $country, $skype, $telegram, $notes, $balance, $managerId, $commType, $status, $refRate, $payoutMod, $dailyCap, $monthlyCap, $autoHideConv, $paymentTerms, $minPayout, $aId]);
        } catch (PDOException $e) {
            try {
                $db->prepare("UPDATE users SET username=?, email=?, first_name=?, last_name=?, company=?, country=?, skype=?, telegram=?, notes=?, balance=?, manager_id=?, commission_type=?, status=?, auto_hide_conversions=? WHERE id=?")
                   ->execute([$username, $email, $firstName, $lastName, $company, $country, $skype, $telegram, $notes, $balance, $managerId, $commType, $status, $autoHideConv, $aId]);
            } catch (PDOException $e2) {
                $db->prepare("UPDATE users SET username=?, email=?, first_name=?, last_name=?, company=?, country=?, skype=?, telegram=?, notes=?, balance=?, commission_type=?, status=?, auto_hide_conversions=? WHERE id=?")
                   ->execute([$username, $email, $firstName, $lastName, $company, $country, $skype, $telegram, $notes, $balance, $commType, $status, $autoHideConv, $aId]);
            }
        }

        if (!empty($_POST['new_password']) && strlen($_POST['new_password']) >= 8) {
            $db->prepare("UPDATE users SET password=? WHERE id=?")->execute([password_hash($_POST['new_password'], PASSWORD_BCRYPT), $aId]);
        }
        flash('success', 'Affiliate updated.');
    } elseif ($action === 'create') {
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name'] ?? '');
        $status   = in_array($_POST['status'] ?? 'active', ['active','pending','suspended']) ? $_POST['status'] : 'active';

        if (!$username || !$email || strlen($password) < 8) {
            flash('danger', 'Username, email, and a password of at least 8 characters are required.');
            redirect('/admin/affiliates');
        }
        $chk = $db->prepare("SELECT id FROM users WHERE email=? OR username=?");
        $chk->execute([$email, $username]);
        if ($chk->fetch()) { flash('danger', 'Email or username already in use.'); redirect('/admin/affiliates'); }

        $apiKey = generateApiKey();
        $assignMgrId = (int)($_POST['manager_id'] ?? 0) ?: null;
        if ($assignMgrId === null) {
            $defMgr = (int)setting('default_manager_id', '0');
            if ($defMgr > 0) $assignMgrId = $defMgr;
        }
        // email_verified / manager_id columns may not exist on older installs; try with them first, fall back gracefully
        try {
            $db->prepare("INSERT INTO users (username, email, password, role, status, api_key, email_verified, first_name, last_name, manager_id, created_at) VALUES (?,?,?,?,?,?,1,?,?,?,NOW())")
               ->execute([$username, $email, password_hash($password, PASSWORD_BCRYPT), 'affiliate', $status, $apiKey, $firstName, $lastName, $assignMgrId]);
        } catch (PDOException $e) {
            try {
                $db->prepare("INSERT INTO users (username, email, password, role, status, api_key, email_verified, first_name, last_name, created_at) VALUES (?,?,?,?,?,?,1,?,?,NOW())")
                   ->execute([$username, $email, password_hash($password, PASSWORD_BCRYPT), 'affiliate', $status, $apiKey, $firstName, $lastName]);
            } catch (PDOException $e2) {
                $db->prepare("INSERT INTO users (username, email, password, role, status, api_key, first_name, last_name, created_at) VALUES (?,?,?,?,?,?,?,?,NOW())")
                   ->execute([$username, $email, password_hash($password, PASSWORD_BCRYPT), 'affiliate', $status, $apiKey, $firstName, $lastName]);
            }
        }
        $newId = (int)$db->lastInsertId();
        if ($newId && $status === 'active') {
            notify($newId, 'Welcome!', 'Your affiliate account has been created. Start exploring offers!', 'success', '/affiliate');
        }
        flash('success', "Affiliate account '$username' created successfully.");
    } elseif ($action === 'bulk_assign_manager') {
        // Ensure manager_id column exists
        try { $db->query("SELECT manager_id FROM users LIMIT 0"); }
        catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN manager_id INT(11) DEFAULT NULL"); } catch (Exception $e2) {} }

        $rawIds = [];
        if (!empty($_POST['affiliate_ids'])) {
            $rawIds = is_array($_POST['affiliate_ids']) ? $_POST['affiliate_ids'] : explode(',', (string)$_POST['affiliate_ids']);
        }
        if (empty($rawIds) && !empty($_POST['affiliate_ids_csv'])) {
            $rawIds = explode(',', (string)$_POST['affiliate_ids_csv']);
        }
        $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)$rawIds), fn($v) => $v > 0)));
        $rawMgr = trim((string)($_POST['bulk_manager_id'] ?? ''));

        if (empty($selectedIds)) {
            flash('warning', 'Please mark/select at least one affiliate first.');
        } elseif ($rawMgr === '') {
            flash('warning', 'Please select a manager from the dropdown first.');
        } else {
            $targetMgrId = (int)$rawMgr;
            $destMgrName = null;
            if ($targetMgrId > 0) {
                $mChk = $db->prepare("SELECT id, username FROM users WHERE id=? AND role='manager' AND status='active' LIMIT 1");
                $mChk->execute([$targetMgrId]);
                $mRow = $mChk->fetch();
                if (!$mRow) {
                    flash('danger', 'Selected manager is not an active manager.');
                    $retQs = trim((string)($_POST['return_qs'] ?? ''));
                    redirect('/admin/affiliates' . ($retQs !== '' ? '?' . ltrim($retQs, '?') : ''));
                }
                $destMgrName = $mRow['username'];
            }

            $ph = implode(',', array_fill(0, count($selectedIds), '?'));
            $upd = $db->prepare("UPDATE users SET manager_id=? WHERE role='affiliate' AND id IN ($ph)");
            $upd->execute(array_merge([$targetMgrId > 0 ? $targetMgrId : null], $selectedIds));
            $updatedCount = $upd->rowCount();

            try {
                if (function_exists('managerAuditLog')) {
                    managerAuditLog(
                        $user,
                        $targetMgrId > 0 ? 'affiliate.bulk_assign_manager' : 'affiliate.bulk_unassign_manager',
                        'user',
                        implode(',', array_slice($selectedIds, 0, 20)),
                        null,
                        ['manager_id' => $targetMgrId > 0 ? $targetMgrId : null, 'selected' => count($selectedIds), 'updated' => $updatedCount],
                        $targetMgrId > 0 ? "Bulk assigned {$updatedCount} affiliate(s) to manager {$destMgrName}" : "Bulk unassigned manager from {$updatedCount} affiliate(s)"
                    );
                }
            } catch (Throwable $e) {}

            if ($targetMgrId > 0 && $updatedCount > 0) {
                try {
                    $msg = "Admin assigned {$updatedCount} affiliate(s) to your account.";
                    notify($targetMgrId, 'New Affiliates Assigned', $msg, 'success', '/manager/affiliates');
                    if (function_exists('sendManagerTelegramAlert')) {
                        sendManagerTelegramAlert($targetMgrId, 'New Affiliates Assigned', $msg);
                    }
                } catch (Throwable $e) {}
            }

            flash('success', $targetMgrId > 0
                ? "Assigned " . count($selectedIds) . " selected affiliate(s) to manager {$destMgrName}."
                : "Removed manager from " . count($selectedIds) . " selected affiliate(s)."
            );
        }
        $retQs = trim((string)($_POST['return_qs'] ?? ''));
        redirect('/admin/affiliates' . ($retQs !== '' ? '?' . ltrim($retQs, '?') : ''));
    } elseif ($action === 'delete' && $aId) {
        $db->prepare("DELETE FROM users WHERE id=? AND role='affiliate'")->execute([$aId]);
        flash('success', 'Affiliate deleted.');
    } elseif ($action === 'send_notification' && $aId) {
        $title = trim($_POST['notif_title'] ?? '');
        $msg   = trim($_POST['notif_msg'] ?? '');
        if ($title && $msg) { notify($aId, $title, $msg, $_POST['notif_type'] ?? 'info'); flash('success', 'Notification sent.'); }
    }
    redirect('/admin/affiliates');
}

$search   = trim($_GET['q'] ?? '');
$statusF  = $_GET['status'] ?? 'all';
$statusF  = in_array($statusF, ['all','active','pending','suspended','banned']) ? $statusF : 'all';
$managerF = trim($_GET['manager'] ?? 'all');
$page2    = max(1, (int)($_GET['p'] ?? 1));
$perPage  = 25;
$offset   = ($page2 - 1) * $perPage;

// Detect optional schema bits so we can build a query that works on both fresh and migrated DBs.
$hasManagerId = false;
try {
    $hasManagerId = (bool)$db->query("SHOW COLUMNS FROM users LIKE 'manager_id'")->fetchColumn();
} catch (PDOException $e) { $hasManagerId = false; }

$where  = "WHERE u.role='affiliate'";
$params = [];
if ($statusF !== 'all') { $where .= ' AND u.status=?'; $params[] = $statusF; }
if ($hasManagerId && $managerF === 'unassigned') {
    $where .= ' AND (u.manager_id IS NULL OR u.manager_id=0)';
} elseif ($hasManagerId && ctype_digit($managerF) && (int)$managerF > 0) {
    $where .= ' AND u.manager_id=?';
    $params[] = (int)$managerF;
}
if ($search) { $where .= ' AND (u.username LIKE ? OR u.email LIKE ? OR u.company LIKE ?)'; $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%"; }

$totalStmt = $db->prepare("SELECT COUNT(*) FROM users u $where"); $totalStmt->execute($params); $total = (int)$totalStmt->fetchColumn();
$totalPages = (int)ceil($total / $perPage);

$hasBalanceTx = false;
try {
    $hasBalanceTx = (bool)$db->query("SHOW TABLES LIKE 'balance_transactions'")->fetchColumn();
} catch (PDOException $e) { $hasBalanceTx = false; }

$selectExtra = $hasManagerId ? ", m.username as manager_name" : ", NULL as manager_name";
$joinExtra   = $hasManagerId ? "LEFT JOIN users m ON m.id=u.manager_id" : "";
$rejectedDeducted = $hasBalanceTx
    ? "(SELECT COALESCE(SUM(amount),0) FROM balance_transactions WHERE user_id=u.id AND reason='Rejected conversion')"
    : "0";
$rejectedCount = $hasBalanceTx
    ? "(SELECT COUNT(*) FROM balance_transactions WHERE user_id=u.id AND reason='Rejected conversion')"
    : "0";

$stmt = $db->prepare("SELECT u.* $selectExtra,
    (SELECT COUNT(*) FROM clicks WHERE affiliate_id=u.id) as total_clicks,
    (SELECT COUNT(*) FROM conversions WHERE affiliate_id=u.id AND status='approved') as total_conversions,
    (SELECT COALESCE(SUM(payout),0) FROM conversions WHERE affiliate_id=u.id AND status='approved') as total_earned,
    $rejectedDeducted as total_rejected_deducted,
    $rejectedCount as total_rejected_count
    FROM users u $joinExtra
    $where ORDER BY u.created_at DESC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$affiliates = $stmt->fetchAll();

// Fetch registration answers for the affiliates shown on this page (one query, grouped by user)
$regAnswersByUser = [];
if ($affiliates) {
    $affIds = array_column($affiliates, 'id');
    $placeholders = implode(',', array_fill(0, count($affIds), '?'));
    try {
        $raStmt = $db->prepare("SELECT a.user_id, a.answer, q.question, q.field_type, q.sort_order, q.id AS question_id
                                FROM user_registration_answers a
                                JOIN registration_questions q ON q.id = a.question_id
                                WHERE a.user_id IN ($placeholders)
                                ORDER BY q.sort_order ASC, q.id ASC");
        $raStmt->execute($affIds);
        foreach ($raStmt->fetchAll() as $row) {
            $regAnswersByUser[(int)$row['user_id']][] = $row;
        }
    } catch (PDOException $e) { /* table may not exist yet — silently skip */ }
}

try {
    $managers = $db->query("SELECT id, username FROM users WHERE role='manager' AND status='active' ORDER BY username")->fetchAll();
} catch (PDOException $e) { $managers = []; }
try {
    $admPaymentMethods = $db->query("SELECT * FROM payment_methods WHERE status='active' ORDER BY sort_order ASC, id ASC")->fetchAll();
} catch (PDOException $e) { $admPaymentMethods = []; }
$pendingCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='affiliate' AND status='pending'")->fetchColumn();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Affiliates</h1>
    <p><?= number_format($total) ?> total<?= $pendingCount > 0 ? ' · <strong style="color:var(--yellow)">' . $pendingCount . ' pending approval</strong>' : '' ?></p>
  </div>
  <button class="btn btn-primary" data-modal="createAffModal">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:6px"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
    Create Affiliate
  </button>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 20px">
    <form method="GET" class="filter-bar">
      <input type="text" name="q" value="<?= e($search) ?>" class="form-control" placeholder="Search username, email, company..." style="width:240px">
      <select name="status" class="form-select" style="width:150px" onchange="this.form.submit()">
        <?php foreach (['all'=>'All Status','active'=>'Active','pending'=>'Pending','suspended'=>'Suspended','banned'=>'Banned'] as $k=>$l): ?>
        <option value="<?= $k ?>" <?= $statusF===$k?'selected':'' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
      <?php if ($hasManagerId): ?>
      <select name="manager" class="form-select" style="width:185px" onchange="this.form.submit()">
        <option value="all" <?= $managerF==='all'?'selected':'' ?>>All Managers</option>
        <option value="unassigned" <?= $managerF==='unassigned'?'selected':'' ?>>Unassigned Only</option>
        <?php foreach ($managers as $mOpt): ?>
        <option value="<?= (int)$mOpt['id'] ?>" <?= $managerF===(string)$mOpt['id']?'selected':'' ?>><?= e($mOpt['username']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>
      <button type="submit" class="btn btn-primary btn-sm">Search</button>
      <a href="/admin/affiliates" class="btn btn-secondary btn-sm">Clear</a>
    </form>
  </div>
</div>

<!-- Bulk Assign Manager Bar -->
<div class="card" id="bulkMgrBar" style="margin-bottom:16px;border-left:3px solid var(--purple)">
  <div class="card-body" style="padding:12px 18px">
    <form method="POST" action="/admin/affiliates" id="bulkAssignMgrForm" class="filter-bar" style="margin:0;padding:0;align-items:center;gap:10px;flex-wrap:wrap">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="bulk_assign_manager">
      <input type="hidden" name="affiliate_ids_csv" id="bulkAffIdsCsv" value="">
      <input type="hidden" name="return_qs" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
      <span class="badge badge-purple" id="bulkSelectedBadge" style="font-size:12px;padding:6px 10px">0 selected</span>
      <span style="font-size:12.5px;color:var(--text-muted)">Mark affiliates below and assign a manager in bulk:</span>
      <select name="bulk_manager_id" id="bulkManagerSelect" class="form-select" style="width:220px">
        <option value="">— Select Manager —</option>
        <?php foreach ($managers as $mOpt): ?>
        <option value="<?= (int)$mOpt['id'] ?>"><?= e($mOpt['username']) ?></option>
        <?php endforeach; ?>
        <option value="0">✕ Remove / Unassign Manager</option>
      </select>
      <button type="submit" id="bulkAssignBtn" class="btn btn-primary btn-sm" style="cursor:pointer">Assign Manager</button>
      <button type="button" id="bulkClearBtn" class="btn btn-secondary btn-xs" style="display:none" onclick="clearAffSelection()">Clear</button>
      <span id="bulkAssignMsg" style="font-size:12px;color:#f59e0b;font-weight:600;display:none"></span>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr>
        <th style="width:36px;text-align:center"><input type="checkbox" id="selectAllAffs" title="Select all on this page" style="cursor:pointer;width:16px;height:16px"></th>
        <th>#</th><th>User</th><th>Manager</th><th>Status</th>
        <th>Clicks</th><th>Convs</th><th>Earned</th><th>Balance</th>
        <th>Joined</th><th>Last Login</th><th>Actions</th>
      </tr></thead>
      <tbody>
        <?php foreach ($affiliates as $aff): ?>
        <tr>
          <td style="text-align:center"><input type="checkbox" class="aff-bulk-cb" form="bulkAssignMgrForm" name="affiliate_ids[]" value="<?= (int)$aff['id'] ?>" style="cursor:pointer;width:16px;height:16px"></td>
          <td class="text-muted mono">#<?= $aff['id'] ?></td>
          <td>
            <div class="cell-primary"><?= e($aff['username']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($aff['email']) ?></div>
            <?php if ($aff['company']): ?><div style="font-size:11px;color:var(--text-muted)"><?= e($aff['company']) ?></div><?php endif; ?>
          </td>
          <td><?= !empty($aff['manager_name']) ? '<span class="badge badge-info">' . e($aff['manager_name']) . '</span>' : '<span style="color:var(--text-muted)">—</span>' ?></td>
          <td><span class="badge badge-<?= e($aff['status']) ?>"><?= e($aff['status']) ?></span></td>
          <td><?= number_format($aff['total_clicks'] ?? 0) ?></td>
          <td><?= number_format($aff['total_conversions'] ?? 0) ?></td>
          <td class="text-success"><?= formatMoney((float)($aff['total_earned'] ?? 0)) ?></td>
          <td class="fw-600">
            <div class="text-success"><?= formatMoney((float)$aff['balance']) ?></div>
            <?php if ((float)($aff['total_rejected_deducted'] ?? 0) > 0): ?>
            <div title="Total deducted from <?= (int)$aff['total_rejected_count'] ?> rejected conversion(s)" style="font-size:11px;color:#ef4444;font-weight:500;margin-top:2px">
              −<?= formatMoney((float)$aff['total_rejected_deducted']) ?> rejected
            </div>
            <?php endif; ?>
          </td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y', strtotime($aff['created_at'])) ?></td>
          <td class="text-muted" style="font-size:12px"><?= $aff['last_login'] ? timeAgo($aff['last_login']) : 'Never' ?></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <button class="btn btn-info btn-xs" data-modal="viewModal<?= $aff['id'] ?>">View</button>
              <button class="btn btn-secondary btn-xs" data-modal="editModal<?= $aff['id'] ?>">Edit</button>
              <a href="/admin/impersonate?id=<?= $aff['id'] ?>" class="btn btn-warning btn-xs">Login As</a>
              <?php if ($aff['status'] === 'pending'): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $aff['id'] ?>"><button class="btn btn-success btn-xs">Approve</button></form>
              <?php elseif ($aff['status'] === 'active'): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="suspend"><input type="hidden" name="id" value="<?= $aff['id'] ?>"><button class="btn btn-warning btn-xs">Suspend</button></form>
              <?php else: ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="activate"><input type="hidden" name="id" value="<?= $aff['id'] ?>"><button class="btn btn-success btn-xs">Activate</button></form>
              <?php endif; ?>
              <?php if (!empty($aff['two_fa_enabled'])): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reset_2fa"><input type="hidden" name="id" value="<?= $aff['id'] ?>"><button class="btn btn-secondary btn-xs" data-confirm="Force-reset 2FA for <?= e($aff['username']) ?>?">Reset 2FA</button></form>
              <?php endif; ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $aff['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Delete <?= e($aff['username']) ?>?">Del</button></form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($affiliates)): ?><tr><td colspan="12"><div class="empty-state" style="padding:32px"><p>No affiliates found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($totalPages > 1): ?>
  <div style="padding:12px 16px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;font-size:12px;color:var(--text-muted)">
    <span>Page <?= $page2 ?> of <?= $totalPages ?> (<?= number_format($total) ?> affiliates)</span>
    <div style="display:flex;gap:6px">
      <?php if ($page2 > 1): ?>
      <a href="?<?= http_build_query(array_merge($_GET, ['p' => $page2 - 1])) ?>" class="btn btn-secondary btn-xs">&larr; Prev</a>
      <?php endif; ?>
      <?php if ($page2 < $totalPages): ?>
      <a href="?<?= http_build_query(array_merge($_GET, ['p' => $page2 + 1])) ?>" class="btn btn-secondary btn-xs">Next &rarr;</a>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<script>
(function() {
  var form      = document.getElementById('bulkAssignMgrForm');
  var selectAll = document.getElementById('selectAllAffs');
  var badge     = document.getElementById('bulkSelectedBadge');
  var assignBtn = document.getElementById('bulkAssignBtn');
  var clearBtn  = document.getElementById('bulkClearBtn');
  var csvInput  = document.getElementById('bulkAffIdsCsv');
  var mgrSelect = document.getElementById('bulkManagerSelect');
  var msgEl     = document.getElementById('bulkAssignMsg');

  function showWarn(text) {
    if (!msgEl) return;
    msgEl.textContent = text;
    msgEl.style.display = text ? 'inline' : 'none';
  }

  function getChecked() {
    return Array.from(document.querySelectorAll('.aff-bulk-cb:checked')).map(function(cb) { return cb.value; });
  }

  function syncUI() {
    var ids = getChecked();
    var all = document.querySelectorAll('.aff-bulk-cb');
    if (badge) badge.textContent = ids.length + ' selected';
    if (clearBtn) clearBtn.style.display = ids.length > 0 ? 'inline-flex' : 'none';
    if (csvInput) csvInput.value = ids.join(',');
    if (selectAll) {
      selectAll.checked = all.length > 0 && ids.length === all.length;
      selectAll.indeterminate = ids.length > 0 && ids.length < all.length;
    }
    if (ids.length > 0) showWarn('');
  }

  // Use event delegation so checkbox clicks always register reliably
  document.addEventListener('change', function(e) {
    if (!e.target) return;
    if (e.target.id === 'selectAllAffs') {
      var checked = !!e.target.checked;
      document.querySelectorAll('.aff-bulk-cb').forEach(function(cb) { cb.checked = checked; });
      syncUI();
    } else if (e.target.classList && e.target.classList.contains('aff-bulk-cb')) {
      syncUI();
    } else if (e.target.id === 'bulkManagerSelect') {
      showWarn('');
    }
  });

  if (form) {
    form.addEventListener('submit', function(e) {
      var ids = getChecked();
      if (!ids.length) {
        e.preventDefault();
        showWarn('Please check at least one affiliate below first.');
        return false;
      }
      if (mgrSelect && mgrSelect.value === '') {
        e.preventDefault();
        showWarn('Please select a manager from the dropdown.');
        mgrSelect.focus();
        return false;
      }
      if (csvInput) csvInput.value = ids.join(',');
      showWarn('');
      if (assignBtn) {
        assignBtn.textContent = 'Assigning...';
      }
      return true;
    });
  }

  window.clearAffSelection = function() {
    document.querySelectorAll('.aff-bulk-cb').forEach(function(cb) { cb.checked = false; });
    if (selectAll) { selectAll.checked = false; selectAll.indeterminate = false; }
    showWarn('');
    syncUI();
  };

  syncUI();
  window.addEventListener('pageshow', syncUI);
})();
</script>

<?php foreach ($affiliates as $aff): ?>
<!-- Edit Modal — outside table so browser renders it correctly -->
<div class="modal-overlay" id="editModal<?= $aff['id'] ?>">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3 class="modal-title">Edit Affiliate: <?= e($aff['username']) ?></h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="id" value="<?= $aff['id'] ?>">
        <div class="form-row">
          <div class="form-group"><label class="form-label">Username</label><input type="text" name="username" class="form-control" value="<?= e($aff['username']) ?>" required></div>
          <div class="form-group"><label class="form-label">Email</label><input type="email" name="email" class="form-control" value="<?= e($aff['email']) ?>" required></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">First Name</label><input type="text" name="first_name" class="form-control" value="<?= e($aff['first_name']??'') ?>"></div>
          <div class="form-group"><label class="form-label">Last Name</label><input type="text" name="last_name" class="form-control" value="<?= e($aff['last_name']??'') ?>"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">Company</label><input type="text" name="company" class="form-control" value="<?= e($aff['company']??'') ?>"></div>
          <div class="form-group"><label class="form-label">Country Code</label><input type="text" name="country" class="form-control" value="<?= e($aff['country']??'') ?>" placeholder="US, GB, DE…"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">Skype</label><input type="text" name="skype" class="form-control" value="<?= e($aff['skype']??'') ?>"></div>
          <div class="form-group"><label class="form-label">Telegram</label><input type="text" name="telegram" class="form-control" value="<?= e($aff['telegram']??'') ?>"></div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Status</label>
            <select name="status" class="form-select">
              <?php foreach (['active','pending','suspended','banned'] as $st): ?>
              <option value="<?= $st ?>" <?= $aff['status']===$st?'selected':'' ?>><?= ucfirst($st) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Assign Manager</label>
            <select name="manager_id" class="form-select">
              <option value="">— No Manager —</option>
              <?php foreach ($managers as $mgr): ?>
              <option value="<?= $mgr['id'] ?>" <?= $aff['manager_id']==$mgr['id']?'selected':'' ?>><?= e($mgr['username']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">Balance ($)</label><input type="number" step="0.01" name="balance" class="form-control" value="<?= $aff['balance'] ?>"></div>
          <div class="form-group">
            <label class="form-label">Commission Type</label>
            <select name="commission_type" class="form-select">
              <?php foreach (['cpa','revshare','both'] as $ct): ?>
              <option value="<?= $ct ?>" <?= ($aff['commission_type']??'cpa')===$ct?'selected':'' ?>><?= strtoupper($ct) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Payment Terms</label>
            <select name="payment_terms" class="form-select">
              <option value="weekly"  <?= ($aff['payment_terms']??'net30')==='weekly' ?'selected':'' ?>>Weekly</option>
              <option value="net15"   <?= ($aff['payment_terms']??'net30')==='net15'  ?'selected':'' ?>>NET15</option>
              <option value="net30"   <?= ($aff['payment_terms']??'net30')==='net30'  ?'selected':'' ?>>NET30</option>
              <option value="monthly" <?= ($aff['payment_terms']??'net30')==='monthly'?'selected':'' ?>>Monthly</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Min. Payout Threshold ($)</label>
            <input type="number" step="0.01" min="0" name="min_payout" class="form-control" value="<?= $aff['min_payout'] ?? 200 ?>" placeholder="200.00">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Referral Commission Rate (%)</label>
            <input type="number" step="0.1" min="0" max="100" name="referral_commission_rate" class="form-control" value="<?= $aff['referral_commission_rate']??5 ?>">
          </div>
          <div class="form-group">
            <label class="form-label">Payout Modifier (%)</label>
            <input type="number" step="0.01" name="payout_modifier" class="form-control" value="<?= $aff['payout_modifier']??0 ?>" placeholder="e.g. -10 or +5">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Daily Conversion Cap</label>
            <input type="number" min="0" name="conversion_daily_cap" class="form-control" value="<?= $aff['conversion_daily_cap']??'' ?>" placeholder="Blank = unlimited">
          </div>
          <div class="form-group">
            <label class="form-label">Monthly Conversion Cap</label>
            <input type="number" min="0" name="conversion_monthly_cap" class="form-control" value="<?= $aff['conversion_monthly_cap']??'' ?>" placeholder="Blank = unlimited">
          </div>
        </div>
        <?php
          $admSavedDetails = json_decode($aff['payment_details'] ?? '', true) ?: [];
          $admSavedMethod  = $aff['payment_method'] ?? '';
        ?>
        <div style="border-top:1px solid var(--border);margin:14px 0 4px"></div>
        <h4 style="font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin:6px 0 10px">Payment Method</h4>
        <?php if (empty($admPaymentMethods)): ?>
        <div class="alert alert-info" style="font-size:12px;padding:10px">
          No payment methods configured. <a href="/admin/payment-methods" style="color:var(--purple-light)">Configure payment methods →</a>
        </div>
        <?php else: ?>
        <div class="form-group">
          <label class="form-label">Method</label>
          <select name="payment_method" class="form-select adm-pm-select-<?= $aff['id'] ?>" data-aff="<?= $aff['id'] ?>">
            <option value="">— No method set —</option>
            <?php foreach ($admPaymentMethods as $pm): ?>
            <option value="<?= e($pm['method_key']) ?>" <?= $admSavedMethod === $pm['method_key'] ? 'selected' : '' ?>><?= e($pm['icon']) ?> <?= e($pm['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Email -->
        <div class="adm-pm-fields-<?= $aff['id'] ?>" data-type="email" style="display:none">
          <div class="form-group"><label class="form-label">Account / Email</label>
            <input type="text" name="adm_pm_value" class="form-control" value="<?= e($admSavedDetails['value'] ?? '') ?>"></div>
        </div>

        <!-- Wire -->
        <div class="adm-pm-fields-<?= $aff['id'] ?>" data-type="wire" style="display:none">
          <div class="form-row">
            <div class="form-group"><label class="form-label">Account Holder Name</label>
              <input type="text" name="adm_wire_name" class="form-control" value="<?= e($admSavedDetails['fields']['name'] ?? '') ?>"></div>
            <div class="form-group"><label class="form-label">Bank Name</label>
              <input type="text" name="adm_wire_bank_name" class="form-control" value="<?= e($admSavedDetails['fields']['bank_name'] ?? '') ?>"></div>
          </div>
          <div class="form-group"><label class="form-label">Bank Address</label>
            <input type="text" name="adm_wire_address" class="form-control" value="<?= e($admSavedDetails['fields']['address'] ?? '') ?>"></div>
          <div class="form-row" style="grid-template-columns:1fr 1fr 1fr">
            <div class="form-group"><label class="form-label">SWIFT / BIC</label>
              <input type="text" name="adm_wire_swift" class="form-control" value="<?= e($admSavedDetails['fields']['swift'] ?? '') ?>"></div>
            <div class="form-group"><label class="form-label">Account / IBAN</label>
              <input type="text" name="adm_wire_account" class="form-control" value="<?= e($admSavedDetails['fields']['account_number'] ?? '') ?>"></div>
            <div class="form-group"><label class="form-label">Routing</label>
              <input type="text" name="adm_wire_routing" class="form-control" value="<?= e($admSavedDetails['fields']['routing_number'] ?? '') ?>"></div>
          </div>
        </div>

        <!-- Crypto -->
        <div class="adm-pm-fields-<?= $aff['id'] ?>" data-type="crypto" style="display:none">
          <div class="form-row">
            <div class="form-group"><label class="form-label">Currency</label>
              <select name="adm_crypto_currency" class="form-select adm-crypto-cur-<?= $aff['id'] ?>"></select></div>
            <div class="form-group" style="grid-column:span 2"><label class="form-label">Wallet Address</label>
              <input type="text" name="adm_crypto_address" class="form-control" value="<?= e($admSavedDetails['address'] ?? '') ?>"></div>
          </div>
        </div>

        <script>
        (function(){
          var aff = <?= (int)$aff['id'] ?>;
          var defs = <?= json_encode(array_map(function($pm) {
              return ['key'=>$pm['method_key'], 'type'=>$pm['field_type'],
                      'currencies'=> $pm['crypto_currencies'] ? array_map('trim', explode(',', $pm['crypto_currencies'])) : []];
          }, $admPaymentMethods)) ?>;
          var savedCur = <?= json_encode($admSavedDetails['currency'] ?? '') ?>;
          var sel = document.querySelector('.adm-pm-select-' + aff);
          function render(key) {
            document.querySelectorAll('.adm-pm-fields-' + aff).forEach(function(el){ el.style.display='none'; });
            if (!key) return;
            var def = defs.find(function(d){return d.key===key;});
            if (!def) return;
            var w = document.querySelector('.adm-pm-fields-' + aff + '[data-type="' + def.type + '"]');
            if (w) w.style.display = '';
            if (def.type === 'crypto') {
              var cs = document.querySelector('.adm-crypto-cur-' + aff);
              cs.innerHTML = '';
              def.currencies.forEach(function(c){
                var o = document.createElement('option');
                o.value = c; o.textContent = c;
                if (c === savedCur) o.selected = true;
                cs.appendChild(o);
              });
            }
          }
          if (sel) {
            sel.addEventListener('change', function(){ render(this.value); });
            render(sel.value);
          }
        })();
        </script>
        <?php endif; ?>
        <div style="border-top:1px solid var(--border);margin:14px 0 4px"></div>
        <div class="form-group"><label class="form-label">New Password <small style="color:var(--text-muted)">(leave blank to keep current)</small></label><input type="password" name="new_password" class="form-control" placeholder="Min 8 characters"></div>
        <div class="form-group"><label class="form-label">Admin Notes</label><textarea name="notes" class="form-control" rows="2"><?= e($aff['notes']??'') ?></textarea></div>
        <div class="form-group">
          <label style="display:flex;align-items:center;gap:10px;cursor:pointer">
            <input type="checkbox" name="auto_hide_conversions" <?= !empty($aff['auto_hide_conversions']) ? 'checked' : '' ?>>
            <span>Auto-hide all conversions for this affiliate</span>
          </label>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:20px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endforeach; ?>

<?php foreach ($affiliates as $aff): ?>
<!-- View Modal -->
<div class="modal-overlay" id="viewModal<?= $aff['id'] ?>">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3 class="modal-title">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:8px;vertical-align:-2px"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        Affiliate Profile: <?= e($aff['username']) ?> <span class="badge badge-<?= e($aff['status']) ?>" style="margin-left:8px;font-size:12px"><?= e($aff['status']) ?></span>
      </h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">

      <!-- Stats Row -->
      <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:20px">
        <div style="background:rgba(99,102,241,.08);border:1px solid rgba(99,102,241,.2);border-radius:10px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:700;color:var(--primary)"><?= number_format($aff['total_clicks'] ?? 0) ?></div>
          <div style="font-size:11px;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px">Total Clicks</div>
        </div>
        <div style="background:rgba(16,185,129,.08);border:1px solid rgba(16,185,129,.2);border-radius:10px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:700;color:#10b981"><?= number_format($aff['total_conversions'] ?? 0) ?></div>
          <div style="font-size:11px;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px">Conversions</div>
        </div>
        <div style="background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.2);border-radius:10px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:700;color:#f59e0b"><?= formatMoney((float)($aff['total_earned'] ?? 0)) ?></div>
          <div style="font-size:11px;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px">Total Earned</div>
        </div>
        <div style="background:rgba(16,185,129,.08);border:1px solid rgba(16,185,129,.2);border-radius:10px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:700;color:#10b981"><?= formatMoney((float)$aff['balance']) ?></div>
          <div style="font-size:11px;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px">Balance</div>
          <?php if ((float)($aff['total_rejected_deducted'] ?? 0) > 0): ?>
          <div style="font-size:11px;color:#ef4444;font-weight:600;margin-top:4px">
            −<?= formatMoney((float)$aff['total_rejected_deducted']) ?> from <?= (int)$aff['total_rejected_count'] ?> rejected
          </div>
          <?php endif; ?>
        </div>
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
        <!-- Left column: Personal Info -->
        <div>
          <h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin:0 0 10px">Personal Information</h4>
          <table style="width:100%;font-size:13px;border-collapse:collapse">
            <tr><td style="padding:5px 0;color:var(--text-muted);width:140px">ID</td><td style="padding:5px 0"><strong>#<?= $aff['id'] ?></strong></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Username</td><td style="padding:5px 0"><?= e($aff['username']) ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Full Name</td><td style="padding:5px 0"><?= e(trim(($aff['first_name'] ?? '') . ' ' . ($aff['last_name'] ?? '')) ?: '—') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Email</td><td style="padding:5px 0"><?= e($aff['email']) ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Company</td><td style="padding:5px 0"><?= e($aff['company'] ?: '—') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Country</td><td style="padding:5px 0"><?= e($aff['country'] ?: '—') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Phone</td><td style="padding:5px 0"><?= e(($aff['phone'] ?? '') ?: '—') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Street Address</td><td style="padding:5px 0"><?= e(($aff['street_address'] ?? '') ?: '—') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Skype</td><td style="padding:5px 0"><?= e($aff['skype'] ?: '—') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Telegram</td><td style="padding:5px 0"><?= e($aff['telegram'] ?: '—') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Discord</td><td style="padding:5px 0"><?= e(($aff['discord'] ?? '') ?: '—') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Manager</td><td style="padding:5px 0"><?= !empty($aff['manager_name']) ? '<span class="badge badge-info">'.e($aff['manager_name']).'</span>' : '—' ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Joined</td><td style="padding:5px 0"><?= date('M j, Y H:i', strtotime($aff['created_at'])) ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Last Login</td><td style="padding:5px 0"><?= $aff['last_login'] ? timeAgo($aff['last_login']) : 'Never' ?></td></tr>
          </table>
        </div>

        <!-- Right column: Commission & Payment -->
        <div>
          <h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin:0 0 10px">Commission & Payment</h4>
          <table style="width:100%;font-size:13px;border-collapse:collapse">
            <tr><td style="padding:5px 0;color:var(--text-muted);width:160px">Commission Type</td><td style="padding:5px 0"><span class="badge badge-info"><?= strtoupper($aff['commission_type'] ?? 'CPA') ?></span></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Payment Terms</td><td style="padding:5px 0"><?= strtoupper($aff['payment_terms'] ?? 'NET30') ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Min. Payout</td><td style="padding:5px 0"><?= formatMoney((float)($aff['min_payout'] ?? 200)) ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Payout Modifier</td><td style="padding:5px 0"><?= (float)($aff['payout_modifier'] ?? 0) > 0 ? '+' : '' ?><?= $aff['payout_modifier'] ?? 0 ?>%</td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Referral Rate</td><td style="padding:5px 0"><?= $aff['referral_commission_rate'] ?? 5 ?>%</td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Daily Conv Cap</td><td style="padding:5px 0"><?= $aff['conversion_daily_cap'] ?? '—' ?></td></tr>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Monthly Conv Cap</td><td style="padding:5px 0"><?= $aff['conversion_monthly_cap'] ?? '—' ?></td></tr>
            <?php
              $pmDetails = json_decode($aff['payment_details'] ?? '', true) ?: [];
              $pmMethod  = $aff['payment_method'] ?? '';
            ?>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Payment Method</td><td style="padding:5px 0"><?= $pmMethod ? '<span class="badge badge-secondary">'.e(strtoupper($pmMethod)).'</span>' : '—' ?></td></tr>
            <?php if ($pmDetails): ?>
            <tr><td style="padding:5px 0;color:var(--text-muted)">Payment Details</td><td style="padding:5px 0;font-size:12px;word-break:break-all">
              <?php if (!empty($pmDetails['value'])): ?><?= e($pmDetails['value']) ?>
              <?php elseif (!empty($pmDetails['address'])): ?><?= e($pmDetails['currency'] ?? '') ?> — <?= e($pmDetails['address']) ?>
              <?php elseif (!empty($pmDetails['fields'])): ?>
                <?php foreach ($pmDetails['fields'] as $k => $v): if (!$v) continue; ?>
                <div><span style="color:var(--text-muted)"><?= ucwords(str_replace('_',' ',$k)) ?>:</span> <?= e($v) ?></div>
                <?php endforeach; ?>
              <?php endif; ?>
            </td></tr>
            <?php endif; ?>
          </table>

          <?php if (!empty($aff['notes'])): ?>
          <div style="margin-top:14px">
            <h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin:0 0 6px">Admin Notes</h4>
            <div style="background:rgba(0,0,0,.1);border-radius:6px;padding:10px;font-size:12px;color:var(--text-muted)"><?= nl2br(e($aff['notes'])) ?></div>
          </div>
          <?php endif; ?>

          <!-- API Key -->
          <div style="margin-top:14px">
            <h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin:0 0 6px">API Key</h4>
            <div style="background:rgba(0,0,0,.1);border-radius:6px;padding:8px;font-size:11px;font-family:monospace;word-break:break-all;color:var(--text-muted)"><?= e($aff['api_key'] ?? '—') ?></div>
          </div>
        </div>
      </div>

      <!-- Marketing Profile (registration form fields stored on users table) -->
      <?php
        $marketingFields = [
          'Target GEOs'           => $aff['target_geos']          ?? '',
          'Traffic Sources'       => $aff['traffic_sources']      ?? '',
          'Monthly Traffic Volume'=> $aff['traffic_volume']       ?? '',
          'Website / Portfolio'   => $aff['portfolio_url']        ?? '',
          'Marketing Experience'  => $aff['marketing_experience'] ?? '',
          'How They Heard About Us' => $aff['heard_about']        ?? '',
          'Primary Industry'      => $aff['primary_industry']     ?? '',
          'Monthly Budget'        => $aff['monthly_budget']       ?? '',
        ];
        $hasMarketing = false;
        foreach ($marketingFields as $v) { if (trim((string)$v) !== '') { $hasMarketing = true; break; } }
      ?>
      <?php if ($hasMarketing): ?>
      <div style="margin-top:20px;padding-top:16px;border-top:1px solid rgba(255,255,255,.08)">
        <h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin:0 0 10px">Marketing Profile</h4>
        <table style="width:100%;font-size:13px;border-collapse:collapse">
          <?php foreach ($marketingFields as $label => $val): if (trim((string)$val) === '') continue; ?>
          <tr>
            <td style="padding:6px 0;color:var(--text-muted);width:40%;vertical-align:top"><?= e($label) ?></td>
            <td style="padding:6px 0;vertical-align:top">
              <?php if ($label === 'Website / Portfolio' && filter_var($val, FILTER_VALIDATE_URL)): ?>
                <a href="<?= e($val) ?>" target="_blank" rel="noopener"><?= e($val) ?></a>
              <?php else: ?>
                <?= nl2br(e($val)) ?>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>
      <?php endif; ?>

      <!-- Registration Answers -->
      <?php $regAnswers = $regAnswersByUser[(int)$aff['id']] ?? []; ?>
      <?php if ($regAnswers): ?>
      <div style="margin-top:20px;padding-top:16px;border-top:1px solid rgba(255,255,255,.08)">
        <h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin:0 0 10px">Registration Answers</h4>
        <table style="width:100%;font-size:13px;border-collapse:collapse">
          <?php foreach ($regAnswers as $ra):
              $ans = (string)$ra['answer'];
              if ($ra['field_type'] === 'checkbox') {
                  $decoded = json_decode($ans, true);
                  if (is_array($decoded)) $ans = implode(', ', $decoded);
              }
          ?>
          <tr>
            <td style="padding:6px 0;color:var(--text-muted);width:40%;vertical-align:top"><?= e($ra['question']) ?></td>
            <td style="padding:6px 0;vertical-align:top"><?= $ans !== '' ? nl2br(e($ans)) : '<span style="color:var(--text-muted)">—</span>' ?></td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>
      <?php endif; ?>

      <div class="modal-footer" style="padding:0;border:none;margin-top:20px;justify-content:flex-start;gap:8px">
        <button class="btn btn-secondary btn-sm" data-modal="editModal<?= $aff['id'] ?>">Edit Affiliate</button>
        <a href="/admin/impersonate?id=<?= $aff['id'] ?>" class="btn btn-warning btn-sm">Login As</a>
        <button class="btn btn-secondary btn-sm modal-close">Close</button>
      </div>
    </div>
  </div>
</div>
<?php endforeach; ?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:20px;flex-wrap:wrap">
  <?php for ($i = 1; $i <= min($totalPages, 20); $i++): ?>
  <a href="?<?= http_build_query(array_merge($_GET, ['p' => $i])) ?>" class="btn btn-<?= $i===$page2?'primary':'secondary' ?> btn-sm"><?= $i ?></a>
  <?php endfor; ?>
</div>

<!-- Create Affiliate Modal -->
<div class="modal-overlay" id="createAffModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">Create Affiliate Account</h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="create">
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Username *</label>
            <input type="text" name="username" class="form-control" placeholder="e.g. john_doe" required>
          </div>
          <div class="form-group">
            <label class="form-label">Email *</label>
            <input type="email" name="email" class="form-control" placeholder="affiliate@example.com" required>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">First Name</label>
            <input type="text" name="first_name" class="form-control" placeholder="First name">
          </div>
          <div class="form-group">
            <label class="form-label">Last Name</label>
            <input type="text" name="last_name" class="form-control" placeholder="Last name">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Password * <small style="color:var(--text-muted)">(min 8 characters)</small></label>
            <input type="password" name="password" class="form-control" placeholder="Set account password" minlength="8" required>
          </div>
          <div class="form-group">
            <label class="form-label">Account Status</label>
            <select name="status" class="form-select">
              <option value="active">Active (can login immediately)</option>
              <option value="pending">Pending (needs approval)</option>
              <option value="suspended">Suspended</option>
            </select>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Assign Manager</label>
          <select name="manager_id" class="form-select">
            <option value="">— No Manager —</option>
            <?php foreach ($managers as $mgr): ?>
            <option value="<?= $mgr['id'] ?>"><?= e($mgr['username']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:20px">
          <button type="button" class="btn btn-secondary modal-close-btn">Cancel</button>
          <button type="submit" class="btn btn-primary">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:6px"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            Create Account
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
