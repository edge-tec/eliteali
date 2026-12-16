<?php
require_once __DIR__ . '/../../core/upgrade.php';
$db = db();

// Apply / rollback handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'apply_one' && !empty($_POST['version'])) {
        $r = Upgrade::run((string)$_POST['version']);
        flash($r['ok'] ? 'success' : 'danger', ($r['ok'] ? '✓ ' : '✗ ') . ($r['message'] ?? ''));
    } elseif ($action === 'apply_all') {
        $results = Upgrade::runPending();
        $okCount = 0; $failed = 0;
        foreach ($results as $r) { if ($r['ok']) $okCount++; else $failed++; }
        if ($failed) {
            $last = $results[count($results)-1] ?? [];
            flash('danger', "Applied {$okCount}, failed at: " . ($last['version'] ?? '') . ' — ' . ($last['error'] ?? $last['message'] ?? 'Unknown error'));
        }
        elseif ($okCount === 0) flash('info', 'No pending migrations.');
        else flash('success', "Applied {$okCount} migration(s) successfully.");
    } elseif ($action === 'rollback' && !empty($_POST['version'])) {
        $r = Upgrade::rollback((string)$_POST['version']);
        flash($r['ok'] ? 'success' : 'danger', $r['message'] ?? 'Done');
    }
    redirect('/admin/upgrade');
}

$migrations = Upgrade::status();
$pendingCount = 0;
$failedCount = 0;
foreach ($migrations as $m) {
    if (!$m['applied']) $pendingCount++;
    if (!empty($m['ledger']) && $m['ledger']['status'] === 'failed') $failedCount++;
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>System Upgrades</h1>
    <p>Version-based migrations. Each one only adds new components — existing data is never deleted or overwritten.</p>
  </div>
  <?php if ($pendingCount > 0): ?>
  <form method="POST" style="display:inline">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
    <input type="hidden" name="action" value="apply_all">
    <button class="btn btn-primary" data-confirm="Apply <?= $pendingCount ?> pending migration(s)? Failed migrations roll back automatically.">▶ Apply All Pending (<?= $pendingCount ?>)</button>
  </form>
  <?php endif; ?>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:18px">
  <div class="stat-card">
    <div class="stat-icon green"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg></div>
    <div class="stat-value"><?= count($migrations) - $pendingCount ?></div>
    <div class="stat-label">Applied</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon orange"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
    <div class="stat-value"><?= $pendingCount ?></div>
    <div class="stat-label">Pending</div>
  </div>
  <div class="stat-card">
    <div class="stat-icon red"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></div>
    <div class="stat-value"><?= $failedCount ?></div>
    <div class="stat-label">Failed (need attention)</div>
  </div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:16px;background:rgba(124,58,237,.05);border-left:4px solid var(--purple);font-size:13px;line-height:1.7">
    <strong>How upgrades work:</strong><br>
    Each migration is a self-contained, versioned file in <code>core/migrations/</code>.
    The runner only applies migrations not yet recorded as <code>success</code>, so re-running is always safe.
    On any failure, the migration's <code>down()</code> block is executed automatically and the row is marked <code>failed</code>.
    Rollback steps are intentionally non-destructive: feature toggles flip OFF rather than dropping tables, so your data is preserved across rollbacks.
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">All Migrations</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Version</th><th>Description</th><th>Status</th><th>Last Run</th><th>Duration</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($migrations as $m):
          $status = $m['ledger']['status'] ?? 'pending';
          $cls = ['success'=>'approved','failed'=>'rejected','rolled_back'=>'pending','pending'=>'pending'][$status];
        ?>
        <tr>
          <td class="mono cell-primary"><?= e($m['version']) ?></td>
          <td>
            <div style="font-weight:500"><?= e($m['name']) ?></div>
            <div class="text-muted" style="font-size:12px;max-width:520px"><?= e($m['description']) ?></div>
            <?php if (!empty($m['ledger']['error_message'])): ?>
            <div style="font-size:11px;color:var(--red);margin-top:4px;padding:6px 8px;background:rgba(239,68,68,.08);border-radius:4px;font-family:monospace"><?= e($m['ledger']['error_message']) ?></div>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($m['applied']): ?>
              <span class="badge badge-approved">applied</span>
            <?php elseif ($status === 'failed'): ?>
              <span class="badge badge-rejected">failed</span>
            <?php elseif ($status === 'rolled_back'): ?>
              <span class="badge badge-pending">rolled back</span>
            <?php else: ?>
              <span class="badge badge-pending">pending</span>
            <?php endif; ?>
          </td>
          <td class="text-muted" style="font-size:12px"><?= !empty($m['ledger']['executed_at']) ? timeAgo($m['ledger']['executed_at']) : '—' ?></td>
          <td class="text-muted" style="font-size:12px"><?= !empty($m['ledger']['duration_ms']) ? $m['ledger']['duration_ms'] . ' ms' : '—' ?></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <?php if (!$m['applied']): ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="apply_one">
                <input type="hidden" name="version" value="<?= e($m['version']) ?>">
                <button class="btn btn-primary btn-xs">Apply</button>
              </form>
              <?php endif; ?>
              <?php if ($m['applied'] || $status === 'failed'): ?>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="rollback">
                <input type="hidden" name="version" value="<?= e($m['version']) ?>">
                <button class="btn btn-secondary btn-xs" data-confirm="Run rollback for <?= e($m['version']) ?>? Your data is preserved.">Rollback</button>
              </form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($migrations)): ?>
        <tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No migration files found. Drop versioned files into <code>core/migrations/</code> to add upgrades.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
