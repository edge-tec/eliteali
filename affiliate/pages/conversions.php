<?php
$db = db();
$affId = $user['id'];
$filterStatus = $_GET['status'] ?? 'all';
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo = $_GET['to'] ?? date('Y-m-d');

// Refire failed postback for one of the affiliate's own conversions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'refire') {
        $convId = (int)($_POST['id'] ?? 0);
        // Make sure the conversion belongs to this affiliate
        $check = $db->prepare("SELECT id FROM conversions WHERE id=? AND affiliate_id=? AND status!='auto_hidden'");
        $check->execute([$convId, $affId]);
        if (!$check->fetch()) {
            flash('danger', 'Conversion not found.');
        } else {
            require_once __DIR__ . '/../../core/tracker.php';
            $r = Tracker::refirePostbacks($convId);
            if ($r['ok']) {
                flash('success', 'Refired ' . $r['fired'] . ' postback(s) — ' . $r['success'] . ' success, ' . $r['failed'] . ' failed.');
            } else {
                flash('danger', 'Refire failed: ' . ($r['message'] ?? 'unknown error'));
            }
        }
        redirect('/affiliate/conversions');
    }
}

$where = ["c.affiliate_id=?", "DATE(c.created_at)>=?", "DATE(c.created_at)<=?"];
$params = [$affId, $dateFrom, $dateTo];
if ($filterStatus !== 'all') { $where[] = 'c.status=?'; $params[] = $filterStatus; }
$whereStr = implode(' AND ', $where);

// Affiliates only see non-auto_hidden conversions
$where[] = "c.status != 'auto_hidden'";
$whereStr = implode(' AND ', $where);

$stmt = $db->prepare("SELECT c.*, o.name as offer_name,
        cl.referer as cl_referer, cl.user_agent as cl_ua, cl.traffic_source as cl_ts,
        (SELECT COUNT(*) FROM postback_logs pl WHERE pl.conversion_id=c.id) AS postback_attempts,
        (SELECT COUNT(*) FROM postback_logs pl WHERE pl.conversion_id=c.id AND pl.status='success') AS postback_successes,
        (SELECT COUNT(*) FROM postback_logs pl WHERE pl.conversion_id=c.id AND pl.status='failed') AS postback_failures
    FROM conversions c
    LEFT JOIN offers o ON c.offer_id=o.id
    LEFT JOIN clicks cl ON c.click_id=cl.click_id
    WHERE $whereStr ORDER BY c.created_at DESC LIMIT 200");
$stmt->execute($params);
$conversions = $stmt->fetchAll();

$s = $db->prepare("SELECT COALESCE(SUM(payout),0) FROM conversions c WHERE c.affiliate_id=? AND c.status='approved' AND DATE(c.created_at)>=? AND DATE(c.created_at)<=?");
$s->execute([$affId, $dateFrom, $dateTo]);
$totalApproved = (float)$s->fetchColumn();
?>

<div class="page-header">
  <div class="page-header-left"><h1>My Conversions</h1><p>Track all your conversion events.</p></div>
  <span style="padding:8px 14px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.2);border-radius:8px;font-size:13px;color:var(--green);font-weight:600"><?= formatMoney($totalApproved) ?> approved</span>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px">
    <form method="GET" class="filter-bar">
      <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:150px">
      <input type="date" name="to" class="form-control" value="<?= e($dateTo) ?>" style="width:150px">
      <select name="status" class="form-select" style="width:150px">
        <option value="all">All Statuses</option>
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
      <thead><tr><th>#</th><th>Offer</th><th>Traffic Source</th><th>Payout</th><th>Status</th><th>Postback</th><th>Country</th><th>Device</th><th>Sub1</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($conversions as $c):
          $pbAttempts  = (int)($c['postback_attempts'] ?? 0);
          $pbSuccesses = (int)($c['postback_successes'] ?? 0);
          $pbFailures  = (int)($c['postback_failures'] ?? 0);
          if ($pbSuccesses > 0)        { $pbState = 'approved'; $pbLabel = 'Fired'; }
          elseif ($pbAttempts === 0)   { $pbState = 'pending';  $pbLabel = 'Not sent'; }
          else                         { $pbState = 'rejected'; $pbLabel = 'Failed'; }
          $canRefire = $c['status'] !== 'auto_hidden';
        ?>
        <tr>
          <td class="text-muted mono">#<?= $c['id'] ?></td>
          <td style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
            <?= e($c['offer_name'] ?? '—') ?>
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
          <td><span class="fw-600 text-success"><?= formatMoney($c['payout']) ?></span></td>
          <td><span class="badge badge-<?= e($c['status']) ?>"><?= e($c['status']) ?></span></td>
          <td><span class="badge badge-<?= $pbState ?>" style="font-size:10px"><?= $pbLabel ?></span></td>
          <td><?= e($c['country'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= e($c['device'] ?: '—') ?></td>
          <td class="mono text-muted" style="font-size:11px"><?= e($c['sub1'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j H:i', strtotime($c['created_at'])) ?></td>
          <td>
            <?php if ($canRefire): ?>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="refire">
              <input type="hidden" name="id" value="<?= $c['id'] ?>">
              <button class="btn btn-secondary btn-xs" data-confirm="Refire postback for conversion #<?= $c['id'] ?>?" title="Re-send conversion postback to your tracker">↻ Refire</button>
            </form>
            <?php else: ?>
            <span class="text-muted" style="font-size:11px">—</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($conversions)): ?><tr><td colspan="10"><div class="empty-state" style="padding:32px"><p>No conversions found for selected period.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
