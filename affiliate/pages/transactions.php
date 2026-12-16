<?php
$db = db();
$affId = $user['id'];

// Lazy migration
foreach ([
    "CREATE TABLE IF NOT EXISTS balance_transactions (
        id BIGINT NOT NULL AUTO_INCREMENT, user_id INT NOT NULL, amount DECIMAL(15,4) NOT NULL,
        type ENUM('credit','debit') NOT NULL, reason VARCHAR(80) NOT NULL,
        reference_type VARCHAR(40) DEFAULT NULL, reference_id INT DEFAULT NULL,
        balance_before DECIMAL(15,4) NOT NULL DEFAULT 0, balance_after DECIMAL(15,4) NOT NULL DEFAULT 0,
        notes VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY user_id (user_id), KEY reference (reference_type, reference_id), KEY created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
] as $sql) { try { $db->exec($sql); } catch (Exception $e) {} }

$filter = $_GET['filter'] ?? 'all';
$where  = ['user_id = ?'];
$params = [$affId];
if ($filter === 'credits')  { $where[] = "type='credit'"; }
if ($filter === 'debits')   { $where[] = "type='debit'"; }
if ($filter === 'rejected') { $where[] = "reason='Rejected conversion'"; }
$whereStr = implode(' AND ', $where);

$rows = $db->prepare("SELECT * FROM balance_transactions WHERE $whereStr ORDER BY created_at DESC, id DESC LIMIT 200");
$rows->execute($params);
$rows = $rows->fetchAll();

// Refresh user balance after any recent activity
$s = $db->prepare("SELECT balance, total_earned FROM users WHERE id=?"); $s->execute([$affId]);
$u = $s->fetch();
$balance = (float)($u['balance'] ?? 0);
$totalEarned = (float)($u['total_earned'] ?? 0);

// Aggregate stats
$stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM balance_transactions WHERE user_id=? AND type='credit'");
$stmt->execute([$affId]);
$totalCredit = (float)$stmt->fetchColumn();

$stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM balance_transactions WHERE user_id=? AND type='debit'");
$stmt->execute([$affId]);
$totalDebit = (float)$stmt->fetchColumn();

$stmt = $db->prepare("SELECT COUNT(*) FROM balance_transactions WHERE user_id=? AND reason='Rejected conversion'");
$stmt->execute([$affId]);
$rejectedCount = (int)$stmt->fetchColumn();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Transactions</h1>
    <p>Real-time history of every balance change on your account.</p>
  </div>
  <div style="padding:8px 16px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.2);border-radius:8px;font-size:13px;color:#10b981">
    Available Balance: <strong><?= formatMoney($balance) ?></strong>
  </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card"><div class="stat-value" style="font-size:22px;color:var(--green)"><?= formatMoney($balance) ?></div><div class="stat-label">Available Balance</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px"><?= formatMoney($totalCredit) ?></div><div class="stat-label">Total Credits</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px;color:var(--red,#ef4444)"><?= formatMoney($totalDebit) ?></div><div class="stat-label">Total Debits</div></div>
  <div class="stat-card"><div class="stat-value" style="font-size:20px"><?= number_format($rejectedCount) ?></div><div class="stat-label">Rejected Conversions</div></div>
</div>

<div class="tabs" style="margin-bottom:16px">
  <?php foreach (['all'=>'All','credits'=>'Credits','debits'=>'Debits','rejected'=>'Rejected Conversions'] as $k=>$lbl): ?>
  <a href="?filter=<?= $k ?>" class="tab-btn <?= $filter===$k?'active':'' ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Transaction History</span></div>
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead>
        <tr>
          <th>Date</th>
          <th>Reason</th>
          <th>Reference</th>
          <th>Type</th>
          <th>Amount</th>
          <th>Balance After</th>
          <th>Notes</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $isRejected = $r['reason'] === 'Rejected conversion';
          $signColor  = $r['type'] === 'credit' ? 'var(--green)' : ($isRejected ? '#ef4444' : 'var(--red,#ef4444)');
          $sign       = $r['type'] === 'credit' ? '+' : '−';
          $refLabel   = $r['reference_type'] ? strtoupper(str_replace('_', ' ', $r['reference_type'])) . ' #' . (int)$r['reference_id'] : '—';
        ?>
        <tr>
          <td data-label="Date" class="text-muted" style="font-size:12px;white-space:nowrap"><?= date('M j, Y H:i', strtotime($r['created_at'])) ?></td>
          <td data-label="Reason">
            <?php if ($isRejected): ?>
              <span class="badge badge-rejected" style="font-size:10px;margin-right:6px">REJECTED CONVERSION</span>
            <?php endif; ?>
            <span><?= e($r['reason']) ?></span>
          </td>
          <td data-label="Reference" class="mono text-muted" style="font-size:12px"><?= $refLabel ?></td>
          <td data-label="Type"><span class="badge badge-<?= $r['type']==='credit'?'approved':'rejected' ?>" style="font-size:10px"><?= strtoupper($r['type']) ?></span></td>
          <td data-label="Amount" class="fw-600 mono" style="color:<?= $signColor ?>"><?= $sign ?><?= formatMoney((float)$r['amount']) ?></td>
          <td data-label="Balance After" class="text-muted mono"><?= formatMoney((float)$r['balance_after']) ?></td>
          <td data-label="Notes" class="text-muted" style="font-size:12px;max-width:240px;overflow:hidden;text-overflow:ellipsis"><?= e($r['notes'] ?: '—') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
        <tr><td colspan="7"><div class="empty-state" style="padding:40px"><p>No transactions yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
