<?php
if (!managerHasPerm($user, 'view_affiliates')) {
    echo '<div class="page-header"><div class="page-header-left"><h1>My Affiliates</h1></div></div>';
    echo '<div class="alert alert-warning">You do not have permission to view assigned affiliates. Contact your admin.</div>';
    return;
}

$db = db();
$mgId = $user['id'];
$canEditAff     = managerHasPerm($user, 'edit_affiliates');
$canSendNotif   = managerHasPerm($user, 'send_notifications');
$canImpersonate = managerHasPerm($user, 'impersonate_affiliates');

// Lazy-add CRM columns for manager notes & tags on users
foreach ([
    'manager_notes' => 'TEXT DEFAULT NULL',
    'manager_tags'  => 'VARCHAR(255) DEFAULT NULL',
] as $col => $def) {
    try { $db->query("SELECT `$col` FROM users LIMIT 0"); }
    catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
}

// Ensure manager has a referral_code for recruiting affiliates
$myRefCode = trim((string)($user['referral_code'] ?? ''));
if ($myRefCode === '') {
    $myRefCode = strtoupper(substr(md5(($user['username'] ?? 'mgr') . $mgId . time()), 0, 8));
    try {
        $db->prepare("UPDATE users SET referral_code=? WHERE id=?")->execute([$myRefCode, $mgId]);
    } catch (Exception $e) {}
}
$recruitUrl = rtrim((string)SITE_URL, '/') . '/register?ref=' . urlencode($myRefCode);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'create_affiliate') {
        if (!$canEditAff) {
            flash('danger', 'You do not have permission to create affiliates.');
            redirect('/manager/affiliates');
        }
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $first    = trim($_POST['first_name'] ?? '');
        $last     = trim($_POST['last_name'] ?? '');
        $company  = trim($_POST['company'] ?? '');
        $country  = trim($_POST['country'] ?? '');
        $phone    = trim($_POST['phone'] ?? '');
        $telegram = trim($_POST['telegram'] ?? '');
        $skype    = trim($_POST['skype'] ?? '');
        $discord  = trim($_POST['discord'] ?? '');
        $status   = in_array($_POST['status'] ?? 'active', ['active', 'pending'], true) ? $_POST['status'] : 'active';

        if ($username === '' || !preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username)) {
            flash('danger', 'Username must be 3-50 characters (letters, numbers, _, ., -).');
            redirect('/manager/affiliates');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('danger', 'Please enter a valid email address.');
            redirect('/manager/affiliates');
        }
        if (strlen($password) < 6) {
            flash('danger', 'Password must be at least 6 characters.');
            redirect('/manager/affiliates');
        }

        $dup = $db->prepare("SELECT id FROM users WHERE username=? OR email=? LIMIT 1");
        $dup->execute([$username, $email]);
        if ($dup->fetch()) {
            flash('danger', 'Username or email already exists.');
            redirect('/manager/affiliates');
        }

        try {
            $apiKey  = function_exists('generateApiKey') ? generateApiKey() : bin2hex(random_bytes(24));
            $refCode = strtoupper(substr(md5($username . $mgId . microtime(true)), 0, 8));
            $ins = $db->prepare("INSERT INTO users
                (username, email, password, role, status, first_name, last_name, company, country, phone, telegram, skype, discord, api_key, referral_code, manager_id, referred_by)
                VALUES (?,?,?,'affiliate',?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $ins->execute([
                $username, $email, password_hash($password, PASSWORD_BCRYPT), $status,
                $first, $last, $company, $country, $phone, $telegram, $skype, $discord,
                $apiKey, $refCode, $mgId, $mgId
            ]);
            $newAffId = (int)$db->lastInsertId();
            managerAuditLog($user, 'affiliate.create', 'user', $newAffId, null, ['username' => $username, 'email' => $email, 'status' => $status], 'Manager created new affiliate');
            notify($newAffId, 'Welcome to ' . SITE_NAME, 'Your affiliate account has been created by your account manager.', 'success');
            flash('success', 'Affiliate "' . $username . '" created and assigned to your team.');
        } catch (Exception $e) {
            flash('danger', 'Failed to create affiliate: ' . $e->getMessage());
        }
        redirect('/manager/affiliates');
    } elseif ($action === 'approve_affiliate') {
        if (!$canEditAff) {
            flash('danger', 'You do not have permission to approve affiliates.');
            redirect('/manager/affiliates');
        }
        $affId = (int)($_POST['affiliate_id'] ?? 0);
        if ($affId > 0) {
            $st = $db->prepare("SELECT id, username, email, status FROM users WHERE id=? AND manager_id=? AND role='affiliate' LIMIT 1");
            $st->execute([$affId, $mgId]);
            $targetAff = $st->fetch();
            if ($targetAff) {
                $db->prepare("UPDATE users SET status='active' WHERE id=? AND manager_id=? AND role='affiliate'")->execute([$affId, $mgId]);
                managerAuditLog($user, 'affiliate.approve', 'user', $affId, ['status' => $targetAff['status']], ['status' => 'active'], 'Manager approved affiliate account');
                notify($affId, 'Account Approved!', 'Congratulations! Your affiliate account has been approved and is now active.', 'success');
                try {
                    if (class_exists('Mailer') && !empty($targetAff['email'])) {
                        Mailer::send($targetAff['email'], 'Your ' . SITE_NAME . ' Affiliate Account is Approved!', '<p>Hi ' . e($targetAff['username']) . ',</p><p>Your affiliate account has been approved by your manager. You can now log in and start promoting offers.</p>');
                    }
                } catch (Throwable $e) {}
                flash('success', 'Affiliate "' . $targetAff['username'] . '" has been approved.');
            } else {
                flash('danger', 'Affiliate not found or not assigned to you.');
            }
        }
        redirect('/manager/affiliates');
    } elseif ($action === 'reject_affiliate') {
        if (!$canEditAff) {
            flash('danger', 'You do not have permission to reject/suspend affiliates.');
            redirect('/manager/affiliates');
        }
        $affId = (int)($_POST['affiliate_id'] ?? 0);
        if ($affId > 0) {
            $st = $db->prepare("SELECT id, username, status FROM users WHERE id=? AND manager_id=? AND role='affiliate' LIMIT 1");
            $st->execute([$affId, $mgId]);
            $targetAff = $st->fetch();
            if ($targetAff) {
                $db->prepare("UPDATE users SET status='suspended' WHERE id=? AND manager_id=? AND role='affiliate'")->execute([$affId, $mgId]);
                managerAuditLog($user, 'affiliate.reject', 'user', $affId, ['status' => $targetAff['status']], ['status' => 'suspended'], 'Manager rejected/suspended affiliate account');
                notify($affId, 'Account Suspended', 'Your affiliate account application was not approved at this time. Please contact your manager for details.', 'danger');
                flash('success', 'Affiliate "' . $targetAff['username'] . '" marked as suspended.');
            } else {
                flash('danger', 'Affiliate not found or not assigned to you.');
            }
        }
        redirect('/manager/affiliates');
    } elseif ($action === 'edit_affiliate') {
        if (!$canEditAff) {
            flash('danger', 'You do not have permission to edit affiliates.');
            redirect('/manager/affiliates');
        }
        $affId    = (int)($_POST['affiliate_id'] ?? 0);
        $first    = trim($_POST['first_name'] ?? '');
        $last     = trim($_POST['last_name'] ?? '');
        $company  = trim($_POST['company'] ?? '');
        $phone    = trim($_POST['phone'] ?? '');
        $telegram = trim($_POST['telegram'] ?? '');
        $skype    = trim($_POST['skype'] ?? '');
        $discord  = trim($_POST['discord'] ?? '');
        $status   = in_array($_POST['status'] ?? '', ['active', 'pending', 'suspended'], true) ? $_POST['status'] : null;

        if ($affId > 0 && $status !== null) {
            $upd = $db->prepare("UPDATE users SET first_name=?, last_name=?, company=?, phone=?, telegram=?, skype=?, discord=?, status=? WHERE id=? AND manager_id=? AND role='affiliate'");
            $upd->execute([$first, $last, $company, $phone, $telegram, $skype, $discord, $status, $affId, $mgId]);
            if ($upd->rowCount() > 0) {
                managerAuditLog($user, 'affiliate.edit', 'user', $affId, null, ['status' => $status, 'company' => $company, 'telegram' => $telegram], 'Updated assigned affiliate details');
                flash('success', 'Affiliate details updated.');
            } else {
                flash('info', 'No changes saved (or affiliate is not assigned to you).');
            }
        }
        redirect('/manager/affiliates');
    } elseif ($action === 'save_crm') {
        $affId = (int)($_POST['affiliate_id'] ?? 0);
        $tags  = substr(trim($_POST['manager_tags'] ?? ''), 0, 255);
        $notes = trim($_POST['manager_notes'] ?? '');
        if ($affId > 0) {
            $upd = $db->prepare("UPDATE users SET manager_tags=?, manager_notes=? WHERE id=? AND manager_id=? AND role='affiliate'");
            $upd->execute([$tags, $notes, $affId, $mgId]);
            managerAuditLog($user, 'affiliate.crm_update', 'user', $affId, null, ['tags' => $tags], 'Updated internal CRM notes/tags');
            flash('success', 'CRM notes & tags saved.');
        }
        redirect('/manager/affiliates');
    } elseif ($action === 'send_notification') {
        if (!$canSendNotif) {
            flash('danger', 'You do not have permission to send notifications.');
            redirect('/manager/affiliates');
        }
        $target  = trim($_POST['target_affiliate_id'] ?? 'all');
        $title   = trim($_POST['notif_title'] ?? '');
        $message = trim($_POST['notif_message'] ?? '');
        $type    = in_array($_POST['notif_type'] ?? 'info', ['info', 'success', 'warning', 'danger'], true) ? $_POST['notif_type'] : 'info';

        if ($title === '' || $message === '') {
            flash('danger', 'Notification title and message are required.');
            redirect('/manager/affiliates');
        }

        if ($target === 'all') {
            $stmt = $db->prepare("SELECT id FROM users WHERE manager_id=? AND role='affiliate'");
            $stmt->execute([$mgId]);
            $targets = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $stmt = $db->prepare("SELECT id FROM users WHERE id=? AND manager_id=? AND role='affiliate'");
            $stmt->execute([(int)$target, $mgId]);
            $targets = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        $sent = 0;
        foreach ($targets as $tid) {
            notify((int)$tid, $title, $message, $type);
            $sent++;
        }
        if ($sent > 0) {
            managerAuditLog($user, 'affiliate.notify', 'notification', $target, null, ['recipients' => $sent, 'title' => $title, 'type' => $type], 'Sent manager notification');
        }
        flash($sent > 0 ? 'success' : 'warning', $sent > 0 ? "Notification sent to {$sent} affiliate(s)." : 'No matching assigned affiliate found.');
        redirect('/manager/affiliates');
    }
}

// Filters & Pagination
$q       = trim($_GET['q'] ?? '');
$statusF = $_GET['status'] ?? '';
if (!in_array($statusF, ['', 'active', 'pending', 'suspended', 'banned'], true)) $statusF = '';
$countryF = trim($_GET['country'] ?? '');
$tagF     = trim($_GET['tag'] ?? '');
$page     = max(1, (int)($_GET['p'] ?? 1));
$perPage  = 25;
$offset   = ($page - 1) * $perPage;

$where  = ["u.manager_id=?"];
$params = [$mgId];
if ($q !== '') {
    $where[] = "(u.username LIKE ? OR u.email LIKE ? OR u.company LIKE ? OR u.telegram LIKE ? OR u.manager_tags LIKE ?)";
    $like = "%$q%";
    array_push($params, $like, $like, $like, $like, $like);
}
if ($statusF !== '')  { $where[] = "u.status=?"; $params[] = $statusF; }
if ($countryF !== '') { $where[] = "u.country=?"; $params[] = $countryF; }
if ($tagF !== '')     { $where[] = "u.manager_tags LIKE ?"; $params[] = "%$tagF%"; }
$whereStr = implode(' AND ', $where);

$cntStmt = $db->prepare("SELECT COUNT(*) FROM users u WHERE $whereStr");
$cntStmt->execute($params);
$totalFiltered = (int)$cntStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalFiltered / $perPage));

$listParams = array_merge($params, [$perPage, $offset]);
$affStmt = $db->prepare("SELECT u.*,
    (SELECT COUNT(*) FROM clicks WHERE affiliate_id=u.id) as total_clicks,
    (SELECT COUNT(*) FROM conversions WHERE affiliate_id=u.id AND status='approved') as total_conversions,
    (SELECT COALESCE(SUM(payout),0) FROM conversions WHERE affiliate_id=u.id AND status='approved') as total_earned
    FROM users u WHERE $whereStr ORDER BY u.created_at DESC LIMIT ? OFFSET ?");
$affStmt->execute($listParams);
$affiliates = $affStmt->fetchAll();

// All assigned affiliates (for notification dropdown & counts)
$allAffStmt = $db->prepare("SELECT id, username, email, country FROM users WHERE manager_id=? ORDER BY username");
$allAffStmt->execute([$mgId]);
$allMyAffiliates = $allAffStmt->fetchAll();
$countries = array_values(array_unique(array_filter(array_column($allMyAffiliates, 'country'))));
sort($countries);

$recruitedStmt = $db->prepare("SELECT COUNT(*) FROM users WHERE referred_by=?");
$recruitedStmt->execute([$mgId]);
$recruitedCount = (int)$recruitedStmt->fetchColumn();

$pendingAffStmt = $db->prepare("SELECT COUNT(*) FROM users WHERE manager_id=? AND role='affiliate' AND status='pending'");
$pendingAffStmt->execute([$mgId]);
$pendingAffCount = (int)$pendingAffStmt->fetchColumn();

// Fetch registration answers for the listed affiliates (one query, grouped by user)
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
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>My Affiliates</h1>
    <p><?= count($allMyAffiliates) ?> assigned affiliates · <?= $recruitedCount ?> recruited via your invite link.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if ($canEditAff): ?>
    <button class="btn btn-success" data-modal="createAffModal">+ New Affiliate</button>
    <?php endif; ?>
    <?php if ($canSendNotif && !empty($allMyAffiliates)): ?>
    <button class="btn btn-primary" data-modal="sendNotifModal">Send Notification</button>
    <?php endif; ?>
  </div>
</div>

<?php if ($pendingAffCount > 0 && $canEditAff): ?>
<div class="alert alert-warning" style="margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
  <span><strong><?= $pendingAffCount ?> Pending Affiliate<?= $pendingAffCount > 1 ? 's' : '' ?></strong> waiting for your approval.</span>
  <a href="/manager/affiliates?status=pending" class="btn btn-warning btn-xs">Review Pending &rarr;</a>
</div>
<?php endif; ?>

<!-- Manager Recruit / Referral Link Card -->
<div class="card" style="margin-bottom:18px;border-left:3px solid var(--purple)">
  <div class="card-body" style="padding:14px 18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px">
    <div style="flex:1;min-width:240px">
      <div style="font-size:13px;font-weight:700;margin-bottom:3px">Recruit Affiliates Under Your Management</div>
      <div style="font-size:12px;color:var(--text-muted)">
        Share this invite link — new affiliates who sign up are automatically assigned to you. Referral Commission Rate: <strong style="color:var(--green)"><?= (float)($user['referral_commission_rate'] ?? 5) ?>%</strong>
      </div>
    </div>
    <div class="copy-field" style="flex:1;min-width:280px;max-width:460px">
      <input type="text" id="mgrRecruitLink" class="form-control" value="<?= e($recruitUrl) ?>" readonly style="font-family:monospace;font-size:12px">
      <button type="button" class="btn btn-primary btn-sm" data-copy="mgrRecruitLink">Copy Link</button>
    </div>
  </div>
</div>

<!-- Filter Bar -->
<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 16px">
    <form method="GET" class="filter-bar">
      <div class="search-box flex-1">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
        <input type="text" name="q" class="form-control" placeholder="Search username, email, company, telegram, tag..." value="<?= e($q) ?>" style="padding-left:32px">
      </div>
      <select name="status" class="form-select" style="width:140px">
        <option value="">All Status</option>
        <?php foreach (['active'=>'Active','pending'=>'Pending','suspended'=>'Suspended','banned'=>'Banned'] as $sk => $sl): ?>
        <option value="<?= $sk ?>" <?= $statusF === $sk ? 'selected' : '' ?>><?= $sl ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (!empty($countries)): ?>
      <select name="country" class="form-select" style="width:140px">
        <option value="">All Countries</option>
        <?php foreach ($countries as $c): ?>
        <option value="<?= e($c) ?>" <?= $countryF === $c ? 'selected' : '' ?>><?= e($c) ?></option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>
      <input type="text" name="tag" class="form-control" placeholder="Tag (e.g. VIP)" value="<?= e($tagF) ?>" style="width:130px">
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/manager/affiliates" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>#</th><th>User &amp; Tags</th><th>Status</th><th>Clicks</th><th>Convs</th><th>Earned</th><th>Balance</th><th>Joined</th><th>Last Login</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($affiliates as $aff): ?>
        <?php $tagsArr = array_values(array_filter(array_map('trim', explode(',', (string)($aff['manager_tags'] ?? ''))))); ?>
        <tr>
          <td class="text-muted mono">#<?= $aff['id'] ?></td>
          <td>
            <div class="cell-primary"><?= e($aff['username']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($aff['email']) ?></div>
            <?php if ($aff['company']): ?><div style="font-size:11px;color:var(--text-muted)"><?= e($aff['company']) ?></div><?php endif; ?>
            <?php if (!empty($tagsArr)): ?>
            <div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:4px">
              <?php foreach ($tagsArr as $tg): ?>
              <span class="badge badge-purple" style="font-size:10px"><?= e($tg) ?></span>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
          </td>
          <td><span class="badge badge-<?= e($aff['status']) ?>"><?= e($aff['status']) ?></span></td>
          <td><?= number_format($aff['total_clicks']) ?></td>
          <td><?= number_format($aff['total_conversions']) ?></td>
          <td class="text-success"><?= formatMoney((float)$aff['total_earned']) ?></td>
          <td class="text-success fw-600"><?= formatMoney((float)$aff['balance']) ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y', strtotime($aff['created_at'])) ?></td>
          <td class="text-muted" style="font-size:12px"><?= $aff['last_login'] ? timeAgo($aff['last_login']) : 'Never' ?></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <?php if ($canEditAff && ($aff['status'] ?? '') === 'pending'): ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="approve_affiliate">
                <input type="hidden" name="affiliate_id" value="<?= (int)$aff['id'] ?>">
                <button type="submit" class="btn btn-success btn-xs">Approve</button>
              </form>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="reject_affiliate">
                <input type="hidden" name="affiliate_id" value="<?= (int)$aff['id'] ?>">
                <button type="submit" class="btn btn-danger btn-xs" data-confirm="Reject/suspend this pending affiliate?">Reject</button>
              </form>
              <?php endif; ?>
              <button class="btn btn-secondary btn-xs" data-modal="viewAffModal<?= $aff['id'] ?>">View</button>
              <button class="btn btn-info btn-xs" data-modal="crmAffModal<?= $aff['id'] ?>" title="CRM Notes & Tags">CRM<?= !empty($aff['manager_notes']) ? ' *' : '' ?></button>
              <?php if ($canEditAff): ?>
              <button class="btn btn-primary btn-xs" data-modal="editAffModal<?= $aff['id'] ?>">Edit</button>
              <?php endif; ?>
              <?php if ($canImpersonate): ?>
              <a href="/manager/impersonate?id=<?= (int)$aff['id'] ?>" class="btn btn-warning btn-xs">Login As</a>
              <?php endif; ?>
              <a href="/manager/chat?aff_id=<?= (int)$aff['id'] ?>" class="btn btn-secondary btn-xs" title="Chat with affiliate">Chat</a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($affiliates)): ?><tr><td colspan="10"><div class="empty-state" style="padding:32px"><p>No affiliates match your criteria.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($totalPages > 1): ?>
  <div style="padding:12px 16px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;font-size:12px;color:var(--text-muted)">
    <span>Showing page <?= $page ?> of <?= $totalPages ?> (<?= number_format($totalFiltered) ?> affiliates)</span>
    <div style="display:flex;gap:6px">
      <?php if ($page > 1): ?>
      <a href="?<?= http_build_query(array_merge($_GET, ['p' => $page - 1])) ?>" class="btn btn-secondary btn-xs">&larr; Prev</a>
      <?php endif; ?>
      <?php if ($page < $totalPages): ?>
      <a href="?<?= http_build_query(array_merge($_GET, ['p' => $page + 1])) ?>" class="btn btn-secondary btn-xs">Next &rarr;</a>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php foreach ($affiliates as $aff): ?>
<!-- View Profile Modal -->
<div class="modal-overlay" id="viewAffModal<?= $aff['id'] ?>">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3 class="modal-title">Affiliate Profile: <?= e($aff['username']) ?> <span class="badge badge-<?= e($aff['status']) ?>" style="margin-left:8px;font-size:12px"><?= e($aff['status']) ?></span></h3>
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
        </div>
      </div>

      <!-- Personal Information -->
      <h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin:0 0 10px">Personal Information</h4>
      <table style="width:100%;font-size:13px;border-collapse:collapse;margin-bottom:18px">
        <tr><td style="padding:5px 0;color:var(--text-muted);width:200px">ID</td><td style="padding:5px 0"><strong>#<?= $aff['id'] ?></strong></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Username</td><td style="padding:5px 0"><?= e($aff['username']) ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Full Name</td><td style="padding:5px 0"><?= e(trim(($aff['first_name'] ?? '') . ' ' . ($aff['last_name'] ?? '')) ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Email</td><td style="padding:5px 0"><?= e($aff['email']) ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Company / Website</td><td style="padding:5px 0"><?= e($aff['company'] ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Country</td><td style="padding:5px 0"><?= e($aff['country'] ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Phone</td><td style="padding:5px 0"><?= e(($aff['phone'] ?? '') ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Street Address</td><td style="padding:5px 0"><?= e(($aff['street_address'] ?? '') ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Skype</td><td style="padding:5px 0"><?= e($aff['skype'] ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Telegram</td><td style="padding:5px 0"><?= e($aff['telegram'] ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Discord</td><td style="padding:5px 0"><?= e(($aff['discord'] ?? '') ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Joined</td><td style="padding:5px 0"><?= date('M j, Y H:i', strtotime($aff['created_at'])) ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Last Login</td><td style="padding:5px 0"><?= $aff['last_login'] ? timeAgo($aff['last_login']) : 'Never' ?></td></tr>
      </table>

      <!-- Marketing Profile (registration form fields) -->
      <?php
        $marketingFields = [
          'Target GEOs'             => $aff['target_geos']          ?? '',
          'Traffic Sources'         => $aff['traffic_sources']      ?? '',
          'Monthly Traffic Volume'  => $aff['traffic_volume']       ?? '',
          'Website / Portfolio'     => $aff['portfolio_url']        ?? '',
          'Marketing Experience'    => $aff['marketing_experience'] ?? '',
          'How They Heard About Us' => $aff['heard_about']          ?? '',
          'Primary Industry'        => $aff['primary_industry']     ?? '',
          'Monthly Budget'          => $aff['monthly_budget']       ?? '',
        ];
        $hasMarketing = false;
        foreach ($marketingFields as $v) { if (trim((string)$v) !== '') { $hasMarketing = true; break; } }
      ?>
      <?php if ($hasMarketing): ?>
      <div style="margin-top:8px;padding-top:16px;border-top:1px solid rgba(255,255,255,.08)">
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

      <!-- Registration Answers (custom admin questions) -->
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
        <?php if ($canEditAff && ($aff['status'] ?? '') === 'pending'): ?>
        <form method="POST" style="display:inline">
          <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
          <input type="hidden" name="action" value="approve_affiliate">
          <input type="hidden" name="affiliate_id" value="<?= (int)$aff['id'] ?>">
          <button type="submit" class="btn btn-success btn-sm">Approve Affiliate</button>
        </form>
        <form method="POST" style="display:inline">
          <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
          <input type="hidden" name="action" value="reject_affiliate">
          <input type="hidden" name="affiliate_id" value="<?= (int)$aff['id'] ?>">
          <button type="submit" class="btn btn-danger btn-sm" data-confirm="Reject/suspend this pending affiliate?">Reject</button>
        </form>
        <?php endif; ?>
        <button class="btn btn-secondary btn-sm modal-close">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- CRM Notes & Tags Modal -->
<div class="modal-overlay" id="crmAffModal<?= $aff['id'] ?>">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title">CRM Notes &amp; Tags: <?= e($aff['username']) ?></h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save_crm">
        <input type="hidden" name="affiliate_id" value="<?= (int)$aff['id'] ?>">
        <div class="form-group">
          <label>Tags <small style="color:var(--text-muted)">(comma separated, e.g. VIP, FB Media Buyer, High CR)</small></label>
          <input type="text" name="manager_tags" class="form-control" value="<?= e($aff['manager_tags'] ?? '') ?>" placeholder="VIP, Top Earner, Follow-up">
        </div>
        <div class="form-group">
          <label>Internal Private Notes <small style="color:var(--text-muted)">(not visible to affiliate)</small></label>
          <textarea name="manager_notes" class="form-control" rows="5" placeholder="Traffic quality notes, preferred verticals, payout negotiation history..."><?= e($aff['manager_notes'] ?? '') ?></textarea>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save CRM</button>
        </div>
      </form>
    </div>
  </div>
</div>

<?php if ($canEditAff): ?>
<!-- Edit Affiliate Modal -->
<div class="modal-overlay" id="editAffModal<?= $aff['id'] ?>">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">Edit Affiliate: <?= e($aff['username']) ?></h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="edit_affiliate">
        <input type="hidden" name="affiliate_id" value="<?= (int)$aff['id'] ?>">
        <div class="form-row">
          <div class="form-group"><label>First Name</label><input type="text" name="first_name" class="form-control" value="<?= e($aff['first_name'] ?? '') ?>"></div>
          <div class="form-group"><label>Last Name</label><input type="text" name="last_name" class="form-control" value="<?= e($aff['last_name'] ?? '') ?>"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Company / Website</label><input type="text" name="company" class="form-control" value="<?= e($aff['company'] ?? '') ?>"></div>
          <div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control" value="<?= e($aff['phone'] ?? '') ?>"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Telegram</label><input type="text" name="telegram" class="form-control" value="<?= e($aff['telegram'] ?? '') ?>"></div>
          <div class="form-group"><label>Skype</label><input type="text" name="skype" class="form-control" value="<?= e($aff['skype'] ?? '') ?>"></div>
          <div class="form-group"><label>Discord</label><input type="text" name="discord" class="form-control" value="<?= e($aff['discord'] ?? '') ?>"></div>
        </div>
        <div class="form-group">
          <label>Account Status</label>
          <select name="status" class="form-select">
            <option value="active" <?= ($aff['status'] ?? '') === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="pending" <?= ($aff['status'] ?? '') === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="suspended" <?= ($aff['status'] ?? '') === 'suspended' ? 'selected' : '' ?>>Suspended</option>
          </select>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>
<?php endforeach; ?>

<?php if ($canEditAff): ?>
<!-- Create New Affiliate Modal -->
<div class="modal-overlay" id="createAffModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">+ Create New Affiliate</h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="create_affiliate">
        <div class="form-row">
          <div class="form-group">
            <label>Username <span style="color:var(--red)">*</span></label>
            <input type="text" name="username" class="form-control" placeholder="e.g. media_buyer01" required>
          </div>
          <div class="form-group">
            <label>Email <span style="color:var(--red)">*</span></label>
            <input type="email" name="email" class="form-control" placeholder="affiliate@example.com" required>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Password <span style="color:var(--red)">*</span></label>
            <input type="password" name="password" class="form-control" minlength="6" placeholder="Min 6 characters" required>
          </div>
          <div class="form-group">
            <label>Account Status</label>
            <select name="status" class="form-select">
              <option value="active" selected>Active (Approved)</option>
              <option value="pending">Pending</option>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>First Name</label><input type="text" name="first_name" class="form-control"></div>
          <div class="form-group"><label>Last Name</label><input type="text" name="last_name" class="form-control"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Company / Website</label><input type="text" name="company" class="form-control"></div>
          <div class="form-group"><label>Country (2-letter)</label><input type="text" name="country" class="form-control" maxlength="5" placeholder="e.g. US, BD, GB"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Telegram</label><input type="text" name="telegram" class="form-control" placeholder="@username"></div>
          <div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control"></div>
          <div class="form-group"><label>Skype / Discord</label><input type="text" name="skype" class="form-control"></div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-success">Create Affiliate</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($canSendNotif && !empty($allMyAffiliates)): ?>
<!-- Send Notification Modal -->
<div class="modal-overlay" id="sendNotifModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">Send Notification to Affiliates</h3>
      <button class="modal-close">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="send_notification">
        <div class="form-row">
          <div class="form-group">
            <label>Recipient</label>
            <select name="target_affiliate_id" class="form-select">
              <option value="all">All My Assigned Affiliates (<?= count($allMyAffiliates) ?>)</option>
              <?php foreach ($allMyAffiliates as $affOpt): ?>
              <option value="<?= (int)$affOpt['id'] ?>"><?= e($affOpt['username']) ?> (<?= e($affOpt['email']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Type</label>
            <select name="notif_type" class="form-select">
              <option value="info">Info</option>
              <option value="success">Success</option>
              <option value="warning">Warning</option>
              <option value="danger">Alert</option>
            </select>
          </div>
        </div>
        <div class="form-group"><label>Title *</label><input type="text" name="notif_title" class="form-control" placeholder="e.g. New High-Converting Offer Live!" required></div>
        <div class="form-group"><label>Message *</label><textarea name="notif_message" class="form-control" rows="4" placeholder="Write your message for the affiliate(s)..." required></textarea></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Send Notification</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>
