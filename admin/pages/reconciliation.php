<?php
require_once __DIR__ . '/../../core/services/ReconciliationService.php';

$db  = db();
$svc = new ReconciliationService($db);

if (isset($_GET['sample']) && $_GET['sample'] === '1') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="eliteali_reconciliation_sample.csv"');
    echo "click_id,transaction_id,conversion_id,action,payout,advertiser_payout,reason\n";
    echo "clk_example_001,,0,approve,15.00,22.00,Advertiser confirmed sale\n";
    echo "clk_example_002,,0,reject,,,Chargeback / invalid lead\n";
    echo "clk_example_003,,0,adjust,12.50,18.00,Partial refund tier adjustment\n";
    exit;
}

$previewResult = null;
$rawCsvInput   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $dryRun = ($_POST['mode'] ?? 'preview') !== 'apply';
    $fname  = 'pasted_reconciliation.csv';
    if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        $fname = basename((string)($_FILES['csv_file']['name'] ?? 'upload.csv'));
        $rawCsvInput = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
    } else {
        $rawCsvInput = (string)($_POST['csv_text'] ?? '');
    }

    $res = $svc->processCsv($rawCsvInput, $fname, (int)$user['id'], $dryRun, $user);
    if (!$res['ok']) {
        flash('danger', $res['error'] ?? 'CSV processing failed.');
    } elseif ($dryRun) {
        $previewResult = $res;
    } else {
        flash('success', "Batch #{$res['batch_id']} applied: {$res['approved_count']} approved, {$res['rejected_count']} rejected, {$res['adjusted_count']} adjusted, {$res['skipped_count']} skipped (Net payout delta: " . formatMoney((float)$res['payout_delta']) . ").");
        redirect('/admin/reconciliation');
    }
}

$batches = [];
try {
    $batches = $db->query("SELECT b.*, u.username FROM conversion_reconciliation_batches b LEFT JOIN users u ON u.id=b.uploaded_by ORDER BY b.id DESC LIMIT 30")->fetchAll();
} catch (Throwable $e) {}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Bulk CSV Conversion Reconciliation</h1>
    <p>Upload advertiser reconciliation sheets to approve, reject, or adjust conversions &amp; affiliate balances atomically.</p>
  </div>
  <a href="/admin/reconciliation?sample=1" class="btn btn-secondary btn-sm">⬇ Download Sample CSV</a>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Upload or Paste Advertiser Reconciliation CSV</span></div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <div class="form-group">
        <label class="form-label">Upload CSV File (optional — or paste CSV below)</label>
        <input type="file" name="csv_file" accept=".csv,text/csv" class="form-control">
      </div>
      <div class="form-group">
        <label class="form-label">Or Paste CSV Data</label>
        <textarea name="csv_text" class="form-control mono" rows="6" placeholder="click_id,transaction_id,conversion_id,action,payout,advertiser_payout,reason&#10;clk_12345,,0,approve,15.00,22.00,Confirmed"><?= e($rawCsvInput) ?></textarea>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <button type="submit" name="mode" value="preview" class="btn btn-secondary btn-sm">🔍 Dry-Run Preview</button>
        <button type="submit" name="mode" value="apply" class="btn btn-primary btn-sm" data-confirm="Apply all reconciliation actions and update affiliate balances?">✓ Apply Reconciliation Live</button>
      </div>
    </form>
  </div>
</div>

<?php if ($previewResult): ?>
<div class="card" style="margin-bottom:20px;border-left:3px solid var(--ec-blue,#2563eb)">
  <div class="card-header">
    <span class="card-title">Dry-Run Preview (No Changes Written Yet)</span>
    <span class="badge badge-info">Net Payout Delta: <?= formatMoney((float)$previewResult['payout_delta']) ?></span>
  </div>
  <div class="card-body">
    <div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:14px">
      <div class="stat-card"><div class="stat-label">Would Approve</div><div class="stat-value" style="color:var(--green)"><?= (int)$previewResult['approved_count'] ?></div></div>
      <div class="stat-card"><div class="stat-label">Would Reject</div><div class="stat-value" style="color:var(--red)"><?= (int)$previewResult['rejected_count'] ?></div></div>
      <div class="stat-card"><div class="stat-label">Would Adjust</div><div class="stat-value" style="color:var(--yellow)"><?= (int)$previewResult['adjusted_count'] ?></div></div>
      <div class="stat-card"><div class="stat-label">Skipped</div><div class="stat-value"><?= (int)$previewResult['skipped_count'] ?></div></div>
    </div>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Line</th><th>Conversion Ref</th><th>Result</th><th>Balance Delta</th><th>Detail</th></tr></thead>
        <tbody>
          <?php foreach (array_slice($previewResult['rows'], 0, 50) as $pr): ?>
          <tr>
            <td class="mono">#<?= (int)$pr['line'] ?></td>
            <td class="mono"><?= e($pr['ref']) ?></td>
            <td><span class="badge badge-<?= $pr['status']==='approved'?'approved':($pr['status']==='rejected'?'rejected':'pending') ?>"><?= e($pr['status']) ?></span></td>
            <td class="mono"><?= isset($pr['delta']) ? formatMoney((float)$pr['delta']) : '—' ?></td>
            <td style="font-size:12px"><?= e($pr['note'] ?? '') ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header"><span class="card-title">Reconciliation Batch History</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Batch</th><th>File</th><th>Uploaded By</th><th>Rows</th><th>Approved</th><th>Rejected</th><th>Adjusted</th><th>Skipped</th><th>Payout Delta</th><th>Date</th></tr></thead>
      <tbody>
        <?php if (empty($batches)): ?>
        <tr><td colspan="10"><div class="empty-state" style="padding:30px"><p>No reconciliation batches applied yet.</p></div></td></tr>
        <?php else: foreach ($batches as $b): ?>
        <tr>
          <td class="mono">#<?= (int)$b['id'] ?></td>
          <td class="mono" style="font-size:12px"><?= e($b['filename']) ?></td>
          <td><?= e($b['username'] ?? 'Admin') ?></td>
          <td><?= (int)$b['total_rows'] ?></td>
          <td style="color:var(--green);font-weight:600"><?= (int)$b['approved_count'] ?></td>
          <td style="color:var(--red);font-weight:600"><?= (int)$b['rejected_count'] ?></td>
          <td style="color:var(--yellow);font-weight:600"><?= (int)$b['adjusted_count'] ?></td>
          <td class="text-muted"><?= (int)$b['skipped_count'] ?></td>
          <td class="mono"><?= formatMoney((float)$b['payout_delta']) ?></td>
          <td class="text-muted" style="font-size:12px"><?= e($b['created_at']) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
