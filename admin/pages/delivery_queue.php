<?php
require_once __DIR__ . '/../../core/services/DeliveryQueueService.php';

$db  = db();
$svc = new DeliveryQueueService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['action'] ?? '';
    if ($act === 'process_now') {
        $r = $svc->processDue(50);
        flash('success', "Processed {$r['processed']} job(s): {$r['delivered']} delivered, {$r['rescheduled']} rescheduled, {$r['dead_letter']} dead-letter.");
    } elseif ($act === 'retry_one' && !empty($_POST['id'])) {
        $r = $svc->retryNow((int)$_POST['id']);
        flash($r['ok'] ? 'success' : 'warning', $r['ok'] ? "Job #{$_POST['id']} delivered (HTTP {$r['http_code']})." : "Retry failed: " . ($r['error'] ?? 'Unknown error'));
    } elseif ($act === 'requeue_dead') {
        $n = $svc->requeueDeadLetters();
        flash('success', "Re-queued {$n} dead-letter job(s) for immediate retry.");
    } elseif ($act === 'purge_delivered') {
        $n = $svc->purgeDelivered(7);
        flash('success', "Purged {$n} delivered job(s) older than 7 days.");
    }
    redirect('/admin/delivery-queue' . (!empty($_GET['status']) ? '?status=' . urlencode($_GET['status']) : ''));
}

$statusF = (string)($_GET['status'] ?? '');
$stats   = $svc->getStats();
$items   = $svc->listItems($statusF ?: null, 120);
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Async Postback &amp; Webhook Retry Queue</h1>
    <p>Exponential-backoff retry engine guaranteeing zero lost S2S conversions or webhooks during partner outages.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <form method="POST" style="display:inline">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="process_now">
      <button type="submit" class="btn btn-primary btn-sm">▶ Process Due Now</button>
    </form>
    <?php if ($stats['dead_letter'] > 0): ?>
    <form method="POST" style="display:inline">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="requeue_dead">
      <button type="submit" class="btn btn-warning btn-sm">↻ Re-queue Dead Letters (<?= $stats['dead_letter'] ?>)</button>
    </form>
    <?php endif; ?>
    <form method="POST" style="display:inline">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="purge_delivered">
      <button type="submit" class="btn btn-secondary btn-sm">🧹 Purge Old Delivered</button>
    </form>
  </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="stat-label">Pending Retries</div>
    <div class="stat-value" style="color:var(--yellow)"><?= number_format($stats['pending']) ?></div>
    <div class="stat-sub">Waiting for backoff window</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Delivered (24h)</div>
    <div class="stat-value" style="color:var(--green)"><?= number_format($stats['delivered_24h']) ?></div>
    <div class="stat-sub">Recovered successfully</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Dead Letter</div>
    <div class="stat-value" style="color:var(--red)"><?= number_format($stats['dead_letter']) ?></div>
    <div class="stat-sub">Exhausted max attempts</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Total Queued</div>
    <div class="stat-value"><?= number_format($stats['total']) ?></div>
    <div class="stat-sub">All recorded jobs</div>
  </div>
</div>

<div class="tabs" style="margin-bottom:16px">
  <?php foreach (['' => 'All', 'pending' => 'Pending', 'delivered' => 'Delivered', 'dead_letter' => 'Dead Letter'] as $k => $lbl): ?>
  <a href="/admin/delivery-queue<?= $k ? '?status=' . $k : '' ?>" class="tab-btn <?= $statusF === $k ? 'active' : '' ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th>#</th>
          <th>Type</th>
          <th>Target URL</th>
          <th>Status</th>
          <th>Attempts</th>
          <th>HTTP</th>
          <th>Next Retry</th>
          <th>Last Error</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($items)): ?>
        <tr><td colspan="9"><div class="empty-state" style="padding:36px"><p>Queue is clean — no matching jobs.</p></div></td></tr>
        <?php else: foreach ($items as $j):
          $bCls = ['pending'=>'pending','delivered'=>'approved','dead_letter'=>'rejected','processing'=>'info'][$j['status']] ?? 'secondary';
        ?>
        <tr>
          <td class="mono">#<?= (int)$j['id'] ?></td>
          <td><span class="badge badge-info"><?= e($j['delivery_type']) ?></span></td>
          <td class="mono" style="max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($j['target_url']) ?>"><?= e($j['target_url']) ?></td>
          <td><span class="badge badge-<?= $bCls ?>"><?= e($j['status']) ?></span></td>
          <td class="mono"><?= (int)$j['attempts'] ?> / <?= (int)$j['max_attempts'] ?></td>
          <td class="mono"><?= $j['last_http_code'] ? (int)$j['last_http_code'] : '—' ?></td>
          <td class="text-muted" style="font-size:12px"><?= $j['status'] === 'pending' ? e($j['next_retry_at']) : '—' ?></td>
          <td style="font-size:12px;color:var(--red);max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($j['last_error'] ?? '') ?>"><?= e($j['last_error'] ?: '—') ?></td>
          <td>
            <?php if ($j['status'] !== 'delivered'): ?>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="retry_one">
              <input type="hidden" name="id" value="<?= (int)$j['id'] ?>">
              <button type="submit" class="btn btn-primary btn-xs">Retry Now</button>
            </form>
            <?php else: ?>
            <span class="text-muted" style="font-size:11px">Done</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
