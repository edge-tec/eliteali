<?php
require_once __DIR__ . '/../../core/migrations/v20261120_01_enterprise_2fa_audit.php';
require_once __DIR__ . '/../../core/services/AuditService.php';
try { run_migration_v20261120_01(); } catch (Exception $e) {}

$db = db();
$audit = new AuditService($db);
$mgrId = (int)$user['id'];

$filters = [
    'actor_id' => $mgrId,
    'q'        => trim($_GET['q'] ?? ''),
    'date_from'=> trim($_GET['from'] ?? ''),
    'date_to'  => trim($_GET['to'] ?? ''),
];
$result = $audit->search($filters, max(1, (int)($_GET['p'] ?? 1)), 50);
$logs = $result['items'];
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>My Audit Activity</h1>
    <p>Immutable log of your administrative actions (<?= number_format($result['total']) ?> records).</p>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Timestamp</th><th>Action</th><th>Entity</th><th>IP</th><th>Reason</th></tr></thead>
      <tbody>
        <?php foreach ($logs as $row): ?>
        <tr>
          <td class="mono text-muted">#<?= (int)$row['id'] ?></td>
          <td style="font-size:12px" class="text-muted"><?= e($row['created_at']) ?></td>
          <td class="mono" style="font-size:12px"><?= e($row['action_type']) ?></td>
          <td><span class="badge badge-purple"><?= e($row['target_entity']) ?></span> <?= $row['target_entity_id'] ? '#' . e($row['target_entity_id']) : '' ?></td>
          <td class="mono" style="font-size:11px"><?= e($row['ip_address'] ?: '—') ?></td>
          <td style="font-size:12px"><?= e($row['reason'] ?: '—') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($logs)): ?>
        <tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No audit records yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
