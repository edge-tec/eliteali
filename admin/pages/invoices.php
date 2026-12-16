<?php
$db = db();

// ── Safe column migrations ─────────────────────────────────────────────────────
foreach ([
    "ALTER TABLE users ADD COLUMN IF NOT EXISTS payment_terms ENUM('weekly','net15','net30','monthly') NOT NULL DEFAULT 'net30'",
    "ALTER TABLE users ADD COLUMN IF NOT EXISTS min_payout DECIMAL(10,2) NOT NULL DEFAULT '200.00'",
    "ALTER TABLE payment_requests ADD COLUMN IF NOT EXISTS period_start DATE DEFAULT NULL",
    "ALTER TABLE payment_requests ADD COLUMN IF NOT EXISTS period_end DATE DEFAULT NULL",
    "ALTER TABLE payment_requests ADD COLUMN IF NOT EXISTS due_date DATE DEFAULT NULL",
    "ALTER TABLE payment_requests ADD COLUMN IF NOT EXISTS invoice_type VARCHAR(30) DEFAULT 'affiliate'",
    "ALTER TABLE payment_requests ADD COLUMN IF NOT EXISTS balance_deducted TINYINT(1) NOT NULL DEFAULT 0",
    "CREATE TABLE IF NOT EXISTS balance_transactions (
        id BIGINT NOT NULL AUTO_INCREMENT, user_id INT NOT NULL, amount DECIMAL(15,4) NOT NULL,
        type ENUM('credit','debit') NOT NULL, reason VARCHAR(80) NOT NULL,
        reference_type VARCHAR(40) DEFAULT NULL, reference_id INT DEFAULT NULL,
        balance_before DECIMAL(15,4) NOT NULL DEFAULT 0, balance_after DECIMAL(15,4) NOT NULL DEFAULT 0,
        notes VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY user_id (user_id), KEY reference (reference_type, reference_id), KEY created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
] as $sql) {
    try { $db->exec($sql); } catch (Exception $e) {}
}

// ── Sub-view ──────────────────────────────────────────────────────────────────
$view = $_GET['view'] ?? 'list';

// ── AJAX: Load offers for manual create invoice ───────────────────────────────
if ($view === 'load-offers' && isset($_GET['aff_id'])) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    $affId  = (int)$_GET['aff_id'];
    $from   = $_GET['period_start'] ?? date('Y-m-01');
    $to     = $_GET['period_end']   ?? date('Y-m-d');
    $rows = $db->prepare("SELECT o.name, c.offer_id,
        COUNT(c.id) as qty,
        COALESCE(SUM(c.payout),0) as total_payout
        FROM conversions c
        LEFT JOIN offers o ON o.id=c.offer_id
        WHERE c.affiliate_id=? AND c.status='approved'
          AND DATE(c.created_at) >= ? AND DATE(c.created_at) <= ?
        GROUP BY c.offer_id, o.name ORDER BY o.name");
    $rows->execute([$affId, $from, $to]);
    echo json_encode($rows->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// ── POST: Auto-generate invoices ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_action'] ?? '') === 'auto_generate') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger','Invalid CSRF'); redirect('/admin/invoices?view=auto'); }
    $selectedIds = array_map('intval', (array)($_POST['aff_ids'] ?? []));
    $dueOverride = $_POST['due_date_override'] ?? '';
    $genNotes    = trim($_POST['notes'] ?? '');
    $generated   = 0;
    $skipped     = 0;
    foreach ($selectedIds as $affId) {
        $aff = $db->prepare("SELECT * FROM users WHERE id=? AND role='affiliate' AND status='active'");
        $aff->execute([$affId]); $aff = $aff->fetch();
        if (!$aff) continue;
        $pStartOverride = $_POST['period_start_override'] ?? '';
        $pEndOverride   = $_POST['period_end_override'] ?? '';
        if ($pStartOverride && $pEndOverride) {
            $pStart = $pStartOverride;
            $pEnd   = $pEndOverride;
        } else {
            [$pStart, $pEnd] = calcPeriod($aff['payment_terms']);
        }

        // Amount = current balance (re-read balance live to avoid race)
        $amount = (float)$aff['balance'];
        if ($amount < (float)$aff['min_payout']) continue;
        $dueDate = $dueOverride ?: calcDueDate($aff['payment_terms'], $pEnd);
        $method  = $aff['payment_method'] ?? '';
        $details = $aff['payment_details'] ?? '';
        try {
            $db->beginTransaction();
            $db->prepare("INSERT INTO payment_requests (affiliate_id, amount, method, details, status, notes, period_start, period_end, due_date, invoice_type, balance_deducted, created_at)
                VALUES (?,?,?,?,'pending',?,?,?,?,'affiliate',1,NOW())")
               ->execute([$affId, $amount, $method, $details, $genNotes, $pStart, $pEnd, $dueDate]);
            $newReqId = (int)$db->lastInsertId();
            $res = applyBalanceChange((int)$affId, -$amount, 'Invoice generated', 'payment_request', $newReqId, 'Auto-generated invoice #' . $newReqId);
            if (!$res['ok']) { $db->rollBack(); $skipped++; continue; }
            $db->commit();
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            $skipped++; continue;
        }
        notify($affId, 'Invoice Generated', 'An invoice for ' . formatMoney($amount) . ' has been generated and deducted from your available balance for the period ' . $pStart . ' – ' . $pEnd . '.', 'info');
        // Send invoice generated email
        try { Mailer::sendInvoiceGenerated($aff, $amount, $pStart, $pEnd); } catch (Exception $e) {}
        $generated++;
    }
    flash('success', "Generated $generated invoice(s)" . ($skipped ? " — $skipped skipped (insufficient balance / error)." : '.'));
    redirect('/admin/invoices');
}

// ── POST: Manual create invoice ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_action'] ?? '') === 'create_invoice') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger','Invalid CSRF'); redirect('/admin/invoices?view=create'); }
    $affId      = (int)($_POST['aff_id'] ?? 0);
    $pStart     = $_POST['period_start'] ?? date('Y-m-01');
    $pEnd       = $_POST['period_end']   ?? date('Y-m-d');
    $dueDate    = $_POST['due_date'] ?? '';
    $invType    = in_array($_POST['invoice_type'] ?? '', ['affiliate','manager']) ? $_POST['invoice_type'] : 'affiliate';
    $invNotes   = trim($_POST['notes'] ?? '');
    $lineAmounts= (array)($_POST['line_amount'] ?? []);
    $amount     = array_sum(array_map('floatval', $lineAmounts));
    if ($affId && $amount > 0) {
        $aff = $db->prepare("SELECT * FROM users WHERE id=? AND role='affiliate'"); $aff->execute([$affId]); $aff = $aff->fetch();
        if (!$aff) { flash('danger', 'Affiliate not found.'); redirect('/admin/invoices'); }
        if ((float)$aff['balance'] < $amount) {
            flash('danger', 'Insufficient affiliate balance (' . formatMoney((float)$aff['balance']) . '). Cannot create invoice for ' . formatMoney($amount) . '.');
            redirect('/admin/invoices?view=create');
        }
        $method  = $aff['payment_method'] ?? '';
        $details = $aff['payment_details'] ?? '';
        if (!$dueDate) $dueDate = null;
        try {
            $db->beginTransaction();
            $db->prepare("INSERT INTO payment_requests (affiliate_id, amount, method, details, status, notes, period_start, period_end, due_date, invoice_type, balance_deducted, created_at)
                VALUES (?,?,?,?,'pending',?,?,?,?,'affiliate',1,NOW())")
               ->execute([$affId, $amount, $method, $details, $invNotes, $pStart, $pEnd, $dueDate]);
            $newReqId = (int)$db->lastInsertId();
            $res = applyBalanceChange((int)$affId, -$amount, 'Invoice generated', 'payment_request', $newReqId, 'Manual invoice #' . $newReqId);
            if (!$res['ok']) { $db->rollBack(); flash('danger', $res['message'] ?: 'Failed to create invoice.'); redirect('/admin/invoices?view=create'); }
            $db->commit();
            notify((int)$affId, 'Invoice Generated', 'An invoice for ' . formatMoney($amount) . ' has been generated and deducted from your available balance.', 'info');
            flash('success', 'Invoice created for ' . formatMoney($amount) . ' and deducted from affiliate balance.');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Failed to create invoice.');
        }
    } else {
        flash('danger', 'No affiliate selected or amount is zero.');
    }
    redirect('/admin/invoices');
}

// ── Helper: calculate period dates ────────────────────────────────────────────
function calcPeriod(string $terms): array {
    switch ($terms) {
        case 'weekly':
            $mon = date('Y-m-d', strtotime('monday this week'));
            $sun = date('Y-m-d', strtotime('sunday this week'));
            return [$mon, $sun];
        case 'net15':
            return [date('Y-m-d', strtotime('-15 days')), date('Y-m-d')];
        case 'monthly':
            return [date('Y-m-01'), date('Y-m-t')];
        default: // net30
            return [date('Y-m-d', strtotime('-30 days')), date('Y-m-d')];
    }
}

function calcDueDate(string $terms, string $periodEnd): string {
    switch ($terms) {
        case 'weekly':  return date('Y-m-d', strtotime($periodEnd . ' +7 days'));
        case 'net15':   return date('Y-m-d', strtotime($periodEnd . ' +15 days'));
        case 'monthly': return date('Y-m-d', strtotime($periodEnd . ' +30 days'));
        default:        return date('Y-m-d', strtotime($periodEnd . ' +30 days'));
    }
}

// ── Load affiliates for auto-generate preview ─────────────────────────────────
$paymentTermsLabels = ['weekly'=>'WEEKLY','net15'=>'NET15','net30'=>'NET30','monthly'=>'MONTHLY'];
$paymentTermsColors = ['weekly'=>'var(--green)','net15'=>'var(--cyan)','net30'=>'var(--purple)','monthly'=>'var(--orange,#f97316)'];

if ($view === 'auto') {
    $affiliates = $db->query("SELECT u.id, u.username, u.email, u.balance, u.min_payout, u.payment_terms, u.payment_method
        FROM users u WHERE u.role='affiliate' AND u.status='active' ORDER BY u.balance DESC")->fetchAll();
    $willGenerate = $belowThreshold = 0;
    $totalPayout = 0;
    $affRows = [];
    foreach ($affiliates as $aff) {
        [$pStart, $pEnd] = calcPeriod($aff['payment_terms']);
        $isEligible = ((float)$aff['balance'] >= (float)$aff['min_payout']);
        if (!$isEligible) {
            $status = 'below_threshold'; $belowThreshold++;
        } else {
            $status = 'will_generate'; $willGenerate++;
            $totalPayout += (float)$aff['balance'];
        }
        $affRows[] = array_merge($aff, ['period_start'=>$pStart,'period_end'=>$pEnd,'inv_status'=>$status]);
    }
}

// ── Load affiliates for create invoice dropdown ───────────────────────────────
if ($view === 'create') {
    $allAffiliates = $db->query("SELECT id, username, email FROM users WHERE role='affiliate' AND status='active' ORDER BY username")->fetchAll();
}

// ── Load invoice list ─────────────────────────────────────────────────────────
if ($view === 'list') {
    $filterStatus = $_GET['status'] ?? 'all';
    $filterStatus = in_array($filterStatus,['all','pending','processing','paid','rejected']) ? $filterStatus : 'all';
    $whereStr = $filterStatus !== 'all' ? "WHERE pr.status='$filterStatus'" : '';
    $invoices = $db->query("SELECT pr.*, u.username, u.email, u.first_name, u.last_name
        FROM payment_requests pr LEFT JOIN users u ON u.id=pr.affiliate_id
        $whereStr ORDER BY pr.created_at DESC LIMIT 200")->fetchAll();
    $totalInv     = (int)$db->query("SELECT COUNT(*) FROM payment_requests")->fetchColumn();
    $pendingInv   = (int)$db->query("SELECT COUNT(*) FROM payment_requests WHERE status='pending'")->fetchColumn();
    $paidInv      = (int)$db->query("SELECT COUNT(*) FROM payment_requests WHERE status='paid'")->fetchColumn();
    $pendingTotal = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM payment_requests WHERE status='pending'")->fetchColumn();
}
?>

<?php if ($view === 'list'): ?>
<!-- ═══════════════════════════ INVOICE LIST ═══════════════════════════════ -->
<div class="page-header">
  <div class="page-header-left">
    <h1>Invoices</h1>
    <p>Manage all affiliate payment invoices.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a href="/admin/invoices?view=auto" class="btn btn-primary">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14M4.93 4.93a10 10 0 0 0 0 14.14"/></svg>
      Auto-Generate
    </a>
    <a href="/admin/invoices?view=create" class="btn btn-secondary">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      Create Invoice
    </a>
  </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card"><div class="stat-icon purple"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/></svg></div><div class="stat-value"><?= number_format($totalInv) ?></div><div class="stat-label">Total Invoices</div></div>
  <div class="stat-card"><div class="stat-icon yellow"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg></div><div class="stat-value"><?= number_format($pendingInv) ?></div><div class="stat-label">Pending</div></div>
  <div class="stat-card"><div class="stat-icon green"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg></div><div class="stat-value"><?= number_format($paidInv) ?></div><div class="stat-label">Paid</div></div>
  <div class="stat-card"><div class="stat-icon cyan"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 100 7h5a3.5 3.5 0 110 7H6"/></svg></div><div class="stat-value"><?= formatMoney($pendingTotal) ?></div><div class="stat-label">Pending Amount</div></div>
</div>

<div class="card">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
    <div style="display:flex;gap:4px;flex-wrap:wrap">
      <?php foreach (['all'=>'All','pending'=>'Pending','processing'=>'Processing','paid'=>'Paid','rejected'=>'Rejected'] as $k=>$lbl): ?>
      <a href="/admin/invoices?status=<?= $k ?>" class="tab-btn <?= $filterStatus===$k?'active':'' ?>"><?= $lbl ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead><tr><th>Invoice #</th><th>Affiliate</th><th>Amount</th><th>Period</th><th>Method</th><th>Due Date</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
      <tbody>
        <?php if (empty($invoices)): ?>
        <tr><td colspan="9"><div class="empty-state" style="padding:40px"><p>No invoices yet. <a href="/admin/invoices?view=auto" class="btn btn-primary btn-sm">Auto-Generate</a> or <a href="/admin/invoices?view=create" class="btn btn-secondary btn-sm">Create Manually</a></p></div></td></tr>
        <?php else: foreach ($invoices as $inv):
          $statusClass = ['pending'=>'warning','processing'=>'info','paid'=>'success','rejected'=>'danger'][$inv['status']] ?? 'secondary';
          $invNum = 'INV-' . date('Y', strtotime($inv['created_at'])) . '-' . str_pad($inv['id'], 5, '0', STR_PAD_LEFT);
          $affName = trim(($inv['first_name']??'').' '.($inv['last_name']??'')) ?: $inv['username'];
        ?>
        <tr>
          <td data-label="Invoice #" class="mono cell-primary"><?= $invNum ?></td>
          <td data-label="Affiliate"><div style="font-weight:600"><?= e($affName) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($inv['email']) ?></div></td>
          <td data-label="Amount" class="text-success fw-600"><?= formatMoney($inv['amount']) ?></td>
          <td data-label="Period" style="font-size:12px;color:var(--text-muted)">
            <?php if ($inv['period_start']): ?>
              <?= date('M j', strtotime($inv['period_start'])) ?> – <?= date('M j, Y', strtotime($inv['period_end'])) ?>
            <?php else: ?>—<?php endif; ?>
          </td>
          <td data-label="Method" class="text-muted"><?= e($inv['method'] ?: '—') ?></td>
          <td data-label="Due Date" style="font-size:12px;color:var(--text-muted)"><?= $inv['due_date'] ? date('M j, Y', strtotime($inv['due_date'])) : '—' ?></td>
          <td data-label="Status"><span class="badge badge-<?= $statusClass ?>"><?= e($inv['status']) ?></span></td>
          <td data-label="Created" style="font-size:11px;color:var(--text-muted)"><?= date('M j, Y', strtotime($inv['created_at'])) ?></td>
          <td data-label="Actions">
            <div style="display:flex;gap:4px;flex-wrap:wrap;justify-content:flex-end">
              <a href="/admin/invoice?id=<?= $inv['id'] ?>&type=affiliate" target="_blank" class="btn btn-warning btn-xs">
                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/></svg>
                View
              </a>
            </div>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($view === 'auto'): ?>
<!-- ═══════════════════════════ AUTO-GENERATE ══════════════════════════════ -->
<div class="page-header">
  <div class="page-header-left">
    <h1>⚙ Auto-Generate Invoices</h1>
    <p>Generate invoices for all active affiliates who have reached their payment threshold.</p>
  </div>
  <a href="/admin/invoices" class="btn btn-secondary">← Back to Invoices</a>
</div>

<!-- Stats cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-bottom:20px">
  <div class="card" style="padding:20px;text-align:center;border-left:3px solid var(--green)">
    <div style="font-size:32px;margin-bottom:4px">✅</div>
    <div style="font-size:11px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px">WILL GENERATE</div>
    <div style="font-size:28px;font-weight:800;color:var(--text-primary);margin-top:4px"><?= $willGenerate ?></div>
  </div>
  <div class="card" style="padding:20px;text-align:center;border-left:3px solid var(--yellow)">
    <div style="font-size:32px;margin-bottom:4px">⚠️</div>
    <div style="font-size:11px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px">BELOW THRESHOLD</div>
    <div style="font-size:28px;font-weight:800;color:var(--text-primary);margin-top:4px"><?= $belowThreshold ?></div>
  </div>

  <div class="card" style="padding:20px;text-align:center;border-left:3px solid var(--primary)">
    <div style="font-size:32px;margin-bottom:4px">💰</div>
    <div style="font-size:11px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.5px">TOTAL PAYOUT</div>
    <div style="font-size:28px;font-weight:800;color:var(--text-primary);margin-top:4px"><?= formatMoney($totalPayout) ?></div>
  </div>
</div>

<!-- Info bar -->
<div style="background:rgba(59,130,246,.07);border:1px solid rgba(59,130,246,.2);border-radius:8px;padding:10px 16px;font-size:12px;color:var(--text-secondary);margin-bottom:20px">
  <strong>How it works:</strong> Invoices are generated based on each affiliate's <strong>payment terms</strong> (weekly / net-15 / net-30 / monthly) unless overridden below. Affiliates below their minimum payout threshold are skipped.
</div>

<form method="POST">
  <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
  <input type="hidden" name="_action" value="auto_generate">

  <!-- Table -->
  <div class="card" style="margin-bottom:16px">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
      <span class="card-title">Affiliate Preview</span>
      <div style="display:flex;gap:8px">
        <button type="button" class="btn btn-secondary btn-sm" onclick="selectAllEligible()">Select All Eligible</button>
        <button type="button" class="btn btn-secondary btn-sm" onclick="deselectAll()">Deselect All</button>
      </div>
    </div>
    <div class="table-wrapper">
      <table class="data-table" id="autoGenTable">
        <thead>
          <tr>
            <th style="width:36px"><input type="checkbox" id="selectAllChk" onchange="toggleAll(this)"></th>
            <th>AFFILIATE</th><th>EMAIL</th><th>BALANCE</th><th>THRESHOLD</th>
            <th>PAYMENT TERMS</th><th>PERIOD</th><th>STATUS</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($affRows as $aff):
            $isEligible = $aff['inv_status'] === 'will_generate';
            $rowStyle = $isEligible ? '' : 'opacity:.6';
          ?>
          <tr style="<?= $rowStyle ?>">
            <td>
              <?php if ($isEligible): ?>
              <input type="checkbox" name="aff_ids[]" value="<?= $aff['id'] ?>" class="aff-chk eligible-chk" checked>
              <?php else: ?>
              <input type="checkbox" disabled>
              <?php endif; ?>
            </td>
            <td class="cell-primary fw-600"><?= e($aff['username']) ?></td>
            <td style="font-size:12px;color:var(--text-muted)"><?= e($aff['email']) ?></td>
            <td class="fw-600 <?= (float)$aff['balance'] >= (float)$aff['min_payout'] ? 'text-success' : 'text-warning' ?>"><?= formatMoney($aff['balance']) ?></td>
            <td style="color:var(--text-muted)"><?= formatMoney($aff['min_payout']) ?></td>
            <td>
              <?php $tc = $paymentTermsColors[$aff['payment_terms']] ?? 'var(--text-muted)'; ?>
              <span style="display:inline-block;padding:2px 8px;border-radius:12px;font-size:11px;font-weight:700;background:color-mix(in srgb, <?= $tc ?> 15%, transparent);color:<?= $tc ?>;border:1px solid color-mix(in srgb, <?= $tc ?> 30%, transparent)">
                •<?= $paymentTermsLabels[$aff['payment_terms']] ?? strtoupper($aff['payment_terms']) ?>
              </span>
            </td>
            <td style="font-size:12px;color:var(--text-muted)"><?= $aff['period_start'] ?> – <?= $aff['period_end'] ?></td>
            <td>
              <?php if ($aff['inv_status'] === 'will_generate'): ?>
                <span style="color:var(--green);font-size:12px;font-weight:600">•✓ WILL GENERATE</span>

              <?php else: ?>
                <span style="color:var(--yellow);font-size:12px;font-weight:600">•BELOW THRESHOLD</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($affRows)): ?>
          <tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No active affiliates found.</p></div></td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Generation Options -->
  <div style="display:grid;grid-template-columns:300px 1fr;gap:16px;align-items:start">
    <div class="card" style="padding:20px">
      <h3 style="font-size:13px;font-weight:700;margin:0 0 14px">Generation Options</h3>
      <div class="form-group">
        <label style="font-size:12px;font-weight:600;color:var(--text-secondary)">Period Start Override <small style="font-weight:400;color:var(--text-muted)">(optional)</small></label>
        <input type="date" name="period_start_override" class="form-control">
      </div>
      <div class="form-group" style="margin-top:12px">
        <label style="font-size:12px;font-weight:600;color:var(--text-secondary)">Period End Override <small style="font-weight:400;color:var(--text-muted)">(optional)</small></label>
        <input type="date" name="period_end_override" class="form-control">
      </div>
      <div class="form-group" style="margin-top:12px">
        <label style="font-size:12px;font-weight:600;color:var(--text-secondary)">Due Date Override <small style="font-weight:400;color:var(--text-muted)">(optional — overrides per-term due date)</small></label>
        <input type="date" name="due_date_override" class="form-control" value="<?= date('Y-m-d') ?>">
      </div>
      <div class="form-group" style="margin-top:12px">
        <label style="font-size:12px;font-weight:600;color:var(--text-secondary)">Notes</label>
        <textarea name="notes" class="form-control" rows="3" placeholder="Optional notes added to each invoice…"></textarea>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px" onclick="return confirm('Generate invoices for all selected affiliates?')">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14M4.93 4.93a10 10 0 0 0 0 14.14"/></svg>
        Generate Invoices
      </button>
    </div>
    <div class="card" style="padding:20px">
      <h3 style="font-size:13px;font-weight:700;margin:0 0 10px">Summary</h3>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <div style="padding:12px;background:var(--bg-secondary);border-radius:6px;text-align:center">
          <div id="selectedCount" style="font-size:24px;font-weight:800"><?= $willGenerate ?></div>
          <div style="font-size:11px;color:var(--text-muted);text-transform:uppercase">Selected</div>
        </div>
        <div style="padding:12px;background:var(--bg-secondary);border-radius:6px;text-align:center">
          <div style="font-size:24px;font-weight:800;color:var(--green)"><?= formatMoney($totalPayout) ?></div>
          <div style="font-size:11px;color:var(--text-muted);text-transform:uppercase">Total Payout</div>
        </div>
      </div>
      <p style="font-size:12px;color:var(--text-muted);margin-top:12px">
        Only affiliates with status <strong>WILL GENERATE</strong> can be selected. Affiliates below their payment threshold are excluded.
      </p>
      <p style="font-size:12px;color:var(--text-muted)">
        To change an affiliate's <strong>payment terms</strong> or <strong>minimum payout threshold</strong>, edit them in the <a href="/admin/affiliates" style="color:var(--primary)">Affiliates</a> section.
      </p>
    </div>
  </div>
</form>

<script>
function toggleAll(chk) {
  document.querySelectorAll('.aff-chk').forEach(c => c.checked = chk.checked);
  updateCount();
}
function selectAllEligible() {
  document.querySelectorAll('.eligible-chk').forEach(c => c.checked = true);
  updateCount();
}
function deselectAll() {
  document.querySelectorAll('.aff-chk').forEach(c => c.checked = false);
  document.getElementById('selectAllChk').checked = false;
  updateCount();
}
function updateCount() {
  document.getElementById('selectedCount').textContent = document.querySelectorAll('.eligible-chk:checked').length;
}
document.querySelectorAll('.aff-chk').forEach(c => c.addEventListener('change', updateCount));
</script>

<?php elseif ($view === 'create'): ?>
<!-- ═══════════════════════════ CREATE INVOICE ═════════════════════════════ -->
<div class="page-header">
  <div class="page-header-left">
    <h1>Create Invoice</h1>
    <p>Auto-load offers by period, edit payouts, generate PDF &amp; send email.</p>
  </div>
  <a href="/admin/invoices" class="btn btn-secondary">← Back</a>
</div>

<form method="POST" id="createInvForm">
  <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
  <input type="hidden" name="_action" value="create_invoice">

  <!-- Step 1 -->
  <div class="card" style="margin-bottom:16px">
    <div style="background:var(--primary);padding:12px 20px;border-radius:var(--radius) var(--radius) 0 0;display:flex;align-items:center;gap:10px">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
      <span style="font-weight:700;color:#fff;font-size:14px">Step 1 — Select Affiliate &amp; Period</span>
    </div>
    <div class="card-body">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
        <div class="form-group">
          <label>Invoice Type</label>
          <select name="invoice_type" class="form-select">
            <option value="affiliate">Affiliate Payout</option>
            <option value="manager">Manager Commission</option>
          </select>
        </div>
        <div class="form-group">
          <label>Affiliate <span style="color:var(--danger)">*</span></label>
          <select name="aff_id" id="affSelect" class="form-select" required>
            <option value="">Select affiliate…</option>
            <?php foreach ($allAffiliates as $a): ?>
            <option value="<?= $a['id'] ?>"><?= e($a['username']) ?> — <?= e($a['email']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Period Start <span style="color:var(--danger)">*</span></label>
          <input type="date" name="period_start" id="periodStart" class="form-control" value="<?= date('Y-m-01') ?>" required>
        </div>
        <div class="form-group">
          <label>Period End <span style="color:var(--danger)">*</span></label>
          <input type="date" name="period_end" id="periodEnd" class="form-control" value="<?= date('Y-m-d') ?>" required>
        </div>
      </div>
      <button type="button" class="btn btn-primary" onclick="loadOffers()" id="loadOffersBtn">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-3.85"/></svg>
        Load Offers
      </button>
    </div>
  </div>

  <!-- Step 2 (shown after Load Offers) -->
  <div id="step2" style="display:none">
    <div class="card" style="margin-bottom:16px">
      <div style="background:var(--green);padding:12px 20px;border-radius:var(--radius) var(--radius) 0 0;display:flex;align-items:center;gap:10px">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg>
        <span style="font-weight:700;color:#fff;font-size:14px">Step 2 — Review Line Items &amp; Generate</span>
      </div>
      <div class="card-body">
        <div class="table-wrapper">
          <table class="data-table" id="lineItemsTable">
            <thead><tr><th>OFFER / DESCRIPTION</th><th style="width:80px">QTY</th><th style="width:140px">UNIT PRICE ($)</th><th style="width:140px">TOTAL ($)</th><th style="width:36px"></th></tr></thead>
            <tbody id="lineItemsBody"></tbody>
            <tfoot>
              <tr>
                <td colspan="3" style="text-align:right;font-weight:700;padding:12px 16px">TOTAL INVOICE AMOUNT</td>
                <td colspan="2" style="font-weight:800;font-size:16px;color:var(--green);padding:12px 16px" id="invTotal">$0.00</td>
              </tr>
            </tfoot>
          </table>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" onclick="addLineItem()" style="margin-top:10px">+ Add Line Item</button>
      </div>
    </div>

    <!-- Step 3: Options -->
    <div class="card" style="margin-bottom:16px">
      <div style="background:var(--bg-secondary);padding:12px 20px;border-radius:var(--radius) var(--radius) 0 0;border-bottom:1px solid var(--border)">
        <span style="font-weight:700;font-size:14px">Step 3 — Invoice Options</span>
      </div>
      <div class="card-body">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
          <div class="form-group">
            <label>Due Date</label>
            <input type="date" name="due_date" id="dueDate" class="form-control" value="<?= date('Y-m-d', strtotime('+30 days')) ?>">
          </div>
          <div class="form-group">
            <label>Notes</label>
            <input type="text" name="notes" class="form-control" placeholder="Optional notes for this invoice…">
          </div>
        </div>
        <div style="display:flex;gap:10px;margin-top:16px">
          <button type="submit" class="btn btn-primary btn-lg">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 01-2-2V5a2 2 0 012-2h11l5 5v11a2 2 0 01-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
            Save Invoice
          </button>
          <button type="button" class="btn btn-secondary btn-lg" onclick="previewInvoice()">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
            Preview PDF
          </button>
        </div>
      </div>
    </div>
  </div>
</form>

<script>
let lineIdx = 0;

function loadOffers() {
  const affId = document.getElementById('affSelect').value;
  const from  = document.getElementById('periodStart').value;
  const to    = document.getElementById('periodEnd').value;
  if (!affId) { alert('Please select an affiliate first.'); return; }
  const btn = document.getElementById('loadOffersBtn');
  btn.textContent = 'Loading…'; btn.disabled = true;

  fetch(`/admin/invoices?view=load-offers&aff_id=${affId}&period_start=${from}&period_end=${to}`)
    .then(r => r.json())
    .then(data => {
      const body = document.getElementById('lineItemsBody');
      body.innerHTML = '';
      lineIdx = 0;
      if (data.length === 0) {
        body.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:20px;color:var(--text-muted)">No approved conversions found for this period. You can add items manually below.</td></tr>';
      } else {
        data.forEach(row => addLineItemRow(row.name, row.qty, row.total_payout));
      }
      document.getElementById('step2').style.display = 'block';
      document.getElementById('step2').scrollIntoView({behavior:'smooth'});
      calcTotal();
    })
    .catch(() => alert('Failed to load offers. Please try again.'))
    .finally(() => { btn.textContent = '⟳ Load Offers'; btn.disabled = false; });
}

function addLineItemRow(name, qty, amount) {
  const body = document.getElementById('lineItemsBody');
  // Remove "no results" placeholder
  if (body.querySelector('td[colspan]')) body.innerHTML = '';
  const unit = qty > 0 ? (parseFloat(amount) / parseInt(qty)) : parseFloat(amount);
  const tr = document.createElement('tr');
  tr.dataset.idx = lineIdx;
  tr.innerHTML = `
    <td><input type="text" name="line_desc[]" class="form-control form-control-sm" value="${escHtml(name || '')}" placeholder="Description…"></td>
    <td><input type="number" name="line_qty[]" class="form-control form-control-sm line-qty" value="${qty || 1}" min="1" step="1" onchange="recalcRow(this)"></td>
    <td><input type="number" name="line_unit[]" class="form-control form-control-sm line-unit" value="${parseFloat(unit).toFixed(4)}" min="0" step="0.0001" onchange="recalcRow(this)"></td>
    <td><input type="number" name="line_amount[]" class="form-control form-control-sm line-amount fw-600" value="${parseFloat(amount).toFixed(4)}" min="0" step="0.0001" oninput="calcTotal()"></td>
    <td><button type="button" class="btn btn-danger btn-xs" onclick="this.closest('tr').remove();calcTotal()">✕</button></td>`;
  body.appendChild(tr);
  lineIdx++;
}

function addLineItem() {
  document.getElementById('step2').style.display = 'block';
  addLineItemRow('', 1, 0);
  calcTotal();
}

function recalcRow(el) {
  const tr = el.closest('tr');
  const qty  = parseFloat(tr.querySelector('.line-qty').value) || 1;
  const unit = parseFloat(tr.querySelector('.line-unit').value) || 0;
  tr.querySelector('.line-amount').value = (qty * unit).toFixed(4);
  calcTotal();
}

function calcTotal() {
  let total = 0;
  document.querySelectorAll('.line-amount').forEach(i => total += parseFloat(i.value) || 0);
  document.getElementById('invTotal').textContent = '$' + total.toFixed(2);
}

function previewInvoice() {
  const affId = document.getElementById('affSelect').value;
  if (!affId) { alert('Please select an affiliate.'); return; }
  window.open(`/admin/invoice?id=new&aff_id=${affId}`, '_blank');
}

function escHtml(s) {
  return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
</script>
<?php endif; ?>
