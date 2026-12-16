<?php
require_once __DIR__ . '/../../core/migrations/v20261120_01_enterprise_2fa_audit.php';
require_once __DIR__ . '/../../core/services/AuditService.php';
try { run_migration_v20261120_01(); } catch (Exception $e) {}

$db = db();
$audit = new AuditService($db);

$filters = [
    'q'              => trim($_GET['q'] ?? ''),
    'actor_role'     => trim($_GET['role'] ?? ''),
    'action_type'    => trim($_GET['action_type'] ?? ''),
    'target_entity'  => trim($_GET['entity'] ?? ''),
    'actor_id'       => (int)($_GET['actor_id'] ?? 0) ?: null,
    'date_from'      => trim($_GET['from'] ?? ''),
    'date_to'        => trim($_GET['to'] ?? ''),
    'financial_only' => !empty($_GET['financial']),
];
$page = max(1, (int)($_GET['p'] ?? 1));

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level()) ob_end_clean();
    $res = $audit->search($filters, 1, 500);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="eliteali_audit_logs_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Timestamp', 'Actor_ID', 'Role', 'Action', 'Entity', 'Entity_ID', 'IP', 'Request_ID', 'Reason', 'Entry_Hash'], ',', '"', '\\');
    foreach ($res['items'] as $r) {
        fputcsv($out, [
            $r['id'], $r['created_at'], $r['actor_id'], $r['actor_role'],
            $r['action_type'], $r['target_entity'], $r['target_entity_id'],
            $r['ip_address'], $r['request_id'], $r['reason'], $r['entry_hash'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$verifyResult = null;
if (isset($_GET['verify_chain'])) {
    $verifyResult = $audit->verifyChain(5000);
}

$result = $audit->search($filters, $page, 50);
$logs = $result['items'];
$total = $result['total'];
$totalPages = max(1, (int)ceil($total / 50));

// Map actor IDs to usernames
$actorNames = [];
try {
    foreach ($db->query("SELECT id, username FROM users")->fetchAll() as $uRow) {
        $actorNames[(int)$uRow['id']] = $uRow['username'];
    }
} catch (Exception $e) {}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Centralized Audit Trail</h1>
    <p>Append-only, hash-chained administrative and financial activity log (<?= number_format($total) ?> records).</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a href="/admin/audit-logs?verify_chain=1" class="btn btn-secondary btn-sm">Verify Integrity Chain</a>
    <a href="/admin/audit-logs?<?= http_build_query(array_merge($_GET, ['export' => 'csv'])) ?>" class="btn btn-primary btn-sm">Export CSV</a>
  </div>
</div>

<?php if ($verifyResult !== null): ?>
<div class="alert alert-<?= $verifyResult['valid'] ? 'success' : 'danger' ?>">
  <?php if ($verifyResult['valid']): ?>
    <strong>Integrity Verified:</strong> All <?= (int)$verifyResult['checked'] ?> audit log entries passed SHA-256 hash-chain verification. No tampering detected.
  <?php else: ?>
    <strong>Integrity Alert:</strong> <?= e($verifyResult['reason']) ?> (Checked <?= (int)$verifyResult['checked'] ?> entries).
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px">
    <form method="GET" class="filter-bar" style="flex-wrap:wrap;gap:8px">
      <input type="text" name="q" class="form-control" placeholder="Search action, entity, IP, request ID..." value="<?= e($filters['q']) ?>" style="min-width:200px">
      <select name="role" class="form-select" style="width:130px">
        <option value="">All Roles</option>
        <?php foreach (['admin','manager','advertiser','affiliate','system'] as $rOpt): ?>
          <option value="<?= $rOpt ?>" <?= $filters['actor_role'] === $rOpt ? 'selected' : '' ?>><?= ucfirst($rOpt) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="entity" class="form-select" style="width:150px">
        <option value="">All Entities</option>
        <?php foreach (['user','offer','conversion','wallet','invoice','payment_request','crypto_payout','promo_code','creative','fraud_rule','subid_blacklist','postback'] as $eOpt): ?>
          <option value="<?= $eOpt ?>" <?= $filters['target_entity'] === $eOpt ? 'selected' : '' ?>><?= e($eOpt) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="date" name="from" class="form-control" value="<?= e($filters['date_from']) ?>" style="width:140px">
      <input type="date" name="to" class="form-control" value="<?= e($filters['date_to']) ?>" style="width:140px">
      <label style="display:flex;align-items:center;gap:4px;font-size:12px">
        <input type="checkbox" name="financial" value="1" <?= $filters['financial_only'] ? 'checked' : '' ?>> Financial Only
      </label>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/admin/audit-logs" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead>
        <tr><th>ID</th><th>Timestamp</th><th>Actor</th><th>Action</th><th>Entity</th><th>IP</th><th>Reason</th><th>Details</th></tr>
      </thead>
      <tbody>
        <?php foreach ($logs as $row): ?>
        <tr>
          <td class="mono text-muted">#<?= (int)$row['id'] ?></td>
          <td class="text-muted" style="font-size:12px"><?= e($row['created_at']) ?></td>
          <td>
            <div class="fw-600"><?= e($actorNames[(int)$row['actor_id']] ?? ('#' . ($row['actor_id'] ?? 'sys'))) ?></div>
            <span class="badge badge-info" style="font-size:10px"><?= e($row['actor_role']) ?></span>
          </td>
          <td class="mono" style="font-size:12px"><?= e($row['action_type']) ?></td>
          <td><span class="badge badge-purple"><?= e($row['target_entity']) ?></span> <?= $row['target_entity_id'] ? '#' . e($row['target_entity_id']) : '' ?></td>
          <td class="mono" style="font-size:11px"><?= e($row['ip_address'] ?: '—') ?></td>
          <td style="font-size:12px;max-width:220px;overflow:hidden;text-overflow:ellipsis"><?= e($row['reason'] ?: '—') ?></td>
          <td>
            <details>
              <summary style="cursor:pointer;font-size:11px;color:var(--purple-light)">Inspect</summary>
              <div style="font-size:11px;margin-top:6px;max-width:360px;word-break:break-all">
                <div><strong>Req:</strong> <code><?= e($row['request_id']) ?></code></div>
                <div><strong>Hash:</strong> <code><?= e(substr((string)$row['entry_hash'], 0, 16)) ?>…</code></div>
                <?php if ($row['previous_state']): ?><div><strong>Before:</strong> <pre style="white-space:pre-wrap;font-size:10px"><?= e($row['previous_state']) ?></pre></div><?php endif; ?>
                <?php if ($row['new_state']): ?><div><strong>After:</strong> <pre style="white-space:pre-wrap;font-size:10px"><?= e($row['new_state']) ?></pre></div><?php endif; ?>
              </div>
            </details>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($logs)): ?>
        <tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No audit records match the current filter.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:6px;justify-content:center;margin-top:16px">
  <?php for ($i = max(1, $page - 3); $i <= min($totalPages, $page + 3); $i++): ?>
    <a href="/admin/audit-logs?<?= http_build_query(array_merge($_GET, ['p' => $i])) ?>" class="btn btn-xs <?= $i === $page ? 'btn-primary' : 'btn-secondary' ?>"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>
