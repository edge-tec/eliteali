<?php
$db = db();
$advId = $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/advertiser/conversions'); }
    $action = $_POST['action'] ?? '';
    $convId = (int)($_POST['id'] ?? 0);
    if (in_array($action, ['approve', 'reject'], true) && $convId) {
        $newStatus = $action === 'approve' ? 'approved' : 'rejected';
        try {
            $db->beginTransaction();
            $st = $db->prepare("SELECT * FROM conversions WHERE id=? AND advertiser_id=? FOR UPDATE");
            $st->execute([$convId, $advId]);
            $conv = $st->fetch();
            if ($conv && $conv['status'] === 'pending') {
                $upd = $db->prepare("UPDATE conversions SET status=? WHERE id=? AND advertiser_id=? AND status='pending'");
                $upd->execute([$newStatus, $convId, $advId]);
                if ($upd->rowCount() === 1 && $newStatus === 'approved' && !empty($conv['affiliate_id']) && empty($conv['balance_credited'])) {
                    $payoutAmt = (float)$conv['payout'];
                    if (function_exists('applyBalanceChange')) {
                        $balRes = applyBalanceChange((int)$conv['affiliate_id'], $payoutAmt, 'Conversion approved', 'conversion', $convId, 'Approved by advertiser #' . $advId);
                        if (empty($balRes['ok'])) {
                            throw new RuntimeException($balRes['message'] ?? 'Balance credit failed');
                        }
                        $db->prepare("UPDATE users SET total_earned=total_earned+? WHERE id=?")
                           ->execute([$payoutAmt, $conv['affiliate_id']]);
                    } else {
                        $db->prepare("UPDATE users SET balance=balance+?, total_earned=total_earned+? WHERE id=?")
                           ->execute([$payoutAmt, $payoutAmt, $conv['affiliate_id']]);
                    }
                    $db->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$convId]);
                    $advRev = (float)($conv['advertiser_payout'] ?? $payoutAmt);
                    if (function_exists('processManagerCommission')) {
                        processManagerCommission($convId, (int)$conv['affiliate_id'], $payoutAmt, $advRev);
                    }
                    if (function_exists('processReferralCommission')) {
                        processReferralCommission($convId, (int)$conv['affiliate_id'], $payoutAmt);
                    }
                }
                $db->commit();
                if ($newStatus === 'approved') {
                    try {
                        require_once __DIR__ . '/../../core/tracker.php';
                        Tracker::refirePostbacks($convId);
                    } catch (Throwable $e) {}
                }
                if ($newStatus === 'rejected' && !empty($conv['billing_tx_id'])) {
                    try {
                        require_once __DIR__ . '/../../core/services/AdvertiserWalletService.php';
                        (new AdvertiserWalletService($db))->refundConversion($advId, $convId, (float)($conv['advertiser_payout'] ?? $conv['payout']), $advId, 'advertiser', 'Advertiser rejected conversion #' . $convId);
                    } catch (Throwable $e) {}
                }
                try {
                    require_once __DIR__ . '/../../core/webhooks.php';
                    WebhookDispatcher::dispatch('conversion.' . $newStatus, [
                        'conversion_id' => $convId,
                        'offer_id'      => (int)$conv['offer_id'],
                        'affiliate_id'  => (int)$conv['affiliate_id'],
                        'payout'        => (float)$conv['payout'],
                        'status'        => $newStatus,
                    ]);
                } catch (Throwable $e) {}
                flash('success', 'Conversion #' . $convId . ' marked as ' . $newStatus . '.');
            } else {
                $db->rollBack();
                flash('info', 'Conversion #' . $convId . ' is already processed or not found.');
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash('danger', 'Failed to process conversion #' . $convId . ': ' . $e->getMessage());
        }
    }
    redirect('/advertiser/conversions');
}

$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo = $_GET['to'] ?? date('Y-m-d');
$filterStatus = $_GET['status'] ?? 'all';

$where = ["c.advertiser_id=?", "DATE(c.created_at)>=?", "DATE(c.created_at)<=?"];
$params = [$advId, $dateFrom, $dateTo];
if ($filterStatus === 'approved') {
    $where[] = "c.status IN ('approved','auto_hidden')";
} elseif ($filterStatus !== 'all') {
    $where[] = 'c.status=?';
    $params[] = $filterStatus;
}
$whereStr = implode(' AND ', $where);

$s = $db->prepare("SELECT c.*, o.name as offer_name, u.username as affiliate_name FROM conversions c LEFT JOIN offers o ON c.offer_id=o.id LEFT JOIN users u ON c.affiliate_id=u.id WHERE $whereStr ORDER BY c.created_at DESC LIMIT 500");
$s->execute($params);
$conversions = $s->fetchAll();

$s = $db->prepare("SELECT COALESCE(SUM(COALESCE(NULLIF(c.advertiser_payout,0), c.payout)),0) FROM conversions c WHERE c.advertiser_id=? AND c.status IN ('approved','auto_hidden') AND DATE(c.created_at)>=? AND DATE(c.created_at)<=?");
$s->execute([$advId, $dateFrom, $dateTo]);
$totalSpend = (float)$s->fetchColumn();
?>

<div class="page-header">
  <div class="page-header-left"><h1>Conversions</h1><p>Track all conversions for your offers.</p></div>
  <span style="padding:8px 14px;background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.2);border-radius:8px;font-size:13px;color:var(--red);font-weight:600">Spend: <?= formatMoney($totalSpend) ?></span>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px">
    <form method="GET" class="filter-bar">
      <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:150px">
      <input type="date" name="to" class="form-control" value="<?= e($dateTo) ?>" style="width:150px">
      <select name="status" class="form-select" style="width:150px">
        <option value="all">All</option>
        <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Pending</option>
        <option value="approved" <?= $filterStatus === 'approved' ? 'selected' : '' ?>>Approved</option>
        <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Rejected</option>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Offer</th><th>Traffic Source</th><th>Affiliate</th><th>Payout</th><th>Status</th><th>Fraud</th><th>Country</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($conversions as $c):
          $fs = (int)($c['fraud_score'] ?? 0);
          $fsColor = $fs >= 75 ? '#ef4444' : ($fs >= 50 ? '#f59e0b' : ($fs > 0 ? '#10b981' : 'var(--text-muted)'));
        ?>
        <tr>
          <td class="text-muted mono">#<?= $c['id'] ?></td>
          <td>
            <?= e($c['offer_name'] ?? 'N/A') ?>
            <?php if (!empty($c['goal_name']) || !empty($c['goal_id'])): ?>
              <span class="badge badge-purple" style="font-size:9px;padding:1px 5px;margin-left:4px"><?= e($c['goal_name'] ?: $c['goal_id']) ?></span>
            <?php endif; ?>
          </td>
          <td><span class="badge badge-info" style="font-size:10px"><?= e($c['traffic_source'] ?: 'Direct') ?></span></td>
          <td><?= e($c['affiliate_name'] ?? 'N/A') ?></td>
          <?php
            $advCost = (float)($c['advertiser_payout'] ?? 0) > 0 ? (float)$c['advertiser_payout'] : (float)$c['payout'];
            $dispStatus = ($c['status'] === 'auto_hidden') ? 'approved' : $c['status'];
          ?>
          <td class="text-success fw-600"><?= formatMoney($advCost) ?></td>
          <td><span class="badge badge-<?= e($dispStatus) ?>"><?= e($dispStatus) ?></span></td>
          <td class="mono" style="font-size:11px;color:<?= $fsColor ?>;font-weight:600"><?= $fs > 0 ? $fs . '/100' : '—' ?></td>
          <td><?= e($c['country'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j H:i', strtotime($c['created_at'])) ?></td>
          <td>
            <?php if ($c['status'] === 'pending'): ?>
            <div style="display:flex;gap:4px">
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                <button type="submit" class="btn btn-success btn-xs">✓</button>
              </form>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                <button type="submit" class="btn btn-danger btn-xs">✗</button>
              </form>
            </div>
            <?php else: ?>
              <span class="text-muted" style="font-size:11px">—</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($conversions)): ?><tr><td colspan="10"><div class="empty-state" style="padding:32px"><p>No conversions found.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
