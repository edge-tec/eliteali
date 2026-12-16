<?php
require_once __DIR__ . '/../../core/migrations/v20261121_01_phase5_ad_pixels_impressions_ab_tiers.php';
require_once __DIR__ . '/../../core/migrations/v20261121_02_phase5_currency_feeds_alerts_automation.php';
require_once __DIR__ . '/../../core/services/PivotReportService.php';
try { run_migration_v20261121_01(); run_migration_v20261121_02(); } catch (Exception $e) {}

$db = db();
$svc = new PivotReportService($db);

$selectedDims = $_GET['dims'] ?? ['offer', 'country'];
if (!is_array($selectedDims)) $selectedDims = [$selectedDims];
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-7 days'));
$dateTo   = $_GET['to'] ?? date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '') && ($_POST['_action'] ?? '') === 'save_view') {
    $vName = trim((string)($_POST['view_name'] ?? 'Custom Report'));
    $dimsJson = json_encode(array_values((array)($_POST['dims'] ?? ['offer'])));
    $db->prepare("INSERT INTO saved_pivot_reports (user_id, name, dimensions_json, metrics_json) VALUES (?,?,?,?)")
       ->execute([(int)$user['id'], substr($vName, 0, 128), $dimsJson, '["impressions","clicks","ctr","conversions","cr","payout","revenue","profit","epc","ecpm"]']);
    flash('success', 'Pivot report view saved.');
    redirect('/admin/pivot-reports?' . http_build_query(['dims' => $_POST['dims'] ?? ['offer'], 'from' => $dateFrom, 'to' => $dateTo]));
}

$result = $svc->run($selectedDims, $dateFrom, $dateTo, 300);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="pivot_report_' . date('Ymd_His') . '.csv"');
    echo $svc->exportCsv($result);
    exit;
}

$savedViews = [];
try {
    $sv = $db->prepare("SELECT * FROM saved_pivot_reports WHERE user_id=? ORDER BY id DESC LIMIT 20");
    $sv->execute([(int)$user['id']]);
    $savedViews = $sv->fetchAll();
} catch (Exception $e) {}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Custom Multi-Dimension Pivot Reports</h1>
    <p>Slice performance across Offer, Affiliate, Country, Device, Sub1/Sub2, Source, Date, and Hour with Impressions, CTR, eCPM, CR, EPC &amp; Profit.</p>
  </div>
  <div>
    <a href="/admin/pivot-reports?<?= http_build_query(array_merge($_GET, ['export' => 'csv'])) ?>" class="btn btn-primary btn-sm">Export CSV</a>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-body">
    <form method="GET" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end">
      <div>
        <label style="font-size:12px;display:block;margin-bottom:4px">Group By Dimensions (up to 4)</label>
        <div style="display:flex;flex-wrap:wrap;gap:8px">
          <?php foreach (PivotReportService::ALLOWED_DIMENSIONS as $dk => $meta): ?>
            <label style="font-size:12px;display:flex;align-items:center;gap:4px;background:var(--bg-secondary);padding:4px 8px;border-radius:6px;border:1px solid var(--border)">
              <input type="checkbox" name="dims[]" value="<?= e($dk) ?>" <?= in_array($dk, $result['dimensions'], true) ? 'checked' : '' ?>> <?= e($meta['label']) ?>
            </label>
          <?php endforeach; ?>
        </div>
      </div>
      <div><label style="font-size:12px">From</label><input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>"></div>
      <div><label style="font-size:12px">To</label><input type="date" name="to" class="form-control" value="<?= e($dateTo) ?>"></div>
      <button type="submit" class="btn btn-primary btn-sm">Run Pivot</button>
    </form>
    <?php if (!empty($savedViews)): ?>
    <div style="margin-top:12px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
      <span style="font-size:11px;color:var(--text-muted)">Saved Views:</span>
      <?php foreach ($savedViews as $sv): $svDims = json_decode($sv['dimensions_json'], true) ?: ['offer']; ?>
        <a href="/admin/pivot-reports?<?= http_build_query(['dims' => $svDims, 'from' => $dateFrom, 'to' => $dateTo]) ?>" class="btn btn-secondary btn-xs"><?= e($sv['name']) ?></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
    <span class="card-title">Results (<?= count($result['rows']) ?> rows)</span>
    <form method="POST" style="display:flex;gap:6px;margin:0">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="save_view">
      <?php foreach ($result['dimensions'] as $d): ?><input type="hidden" name="dims[]" value="<?= e($d) ?>"><?php endforeach; ?>
      <input type="text" name="view_name" class="form-control" style="width:160px;padding:3px 8px;font-size:12px" placeholder="Save view name..." required>
      <button type="submit" class="btn btn-secondary btn-xs">Save View</button>
    </form>
  </div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <?php foreach ($result['dimensions'] as $d): ?><th><?= e(PivotReportService::ALLOWED_DIMENSIONS[$d]['label']) ?></th><?php endforeach; ?>
          <th>Impr.</th><th>Clicks</th><th>CTR</th><th>Convs</th><th>CR</th><th>Payout</th><th>Revenue</th><th>Profit</th><th>EPC</th><th>eCPM</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($result['rows'] as $r): ?>
        <tr>
          <?php foreach ($result['dimensions'] as $d): ?><td class="fw-600"><?= e((string)($r['dim_' . $d] ?? '')) ?></td><?php endforeach; ?>
          <td class="mono"><?= number_format((int)$r['impressions']) ?></td>
          <td class="mono"><?= number_format((int)$r['clicks']) ?></td>
          <td class="mono"><?= number_format((float)$r['ctr'], 2) ?>%</td>
          <td class="mono"><?= number_format((int)$r['conversions']) ?></td>
          <td class="mono"><?= number_format((float)$r['cr'], 2) ?>%</td>
          <td class="mono"><?= formatMoney((float)$r['payout']) ?></td>
          <td class="mono"><?= formatMoney((float)$r['revenue']) ?></td>
          <td class="mono fw-600 <?= $r['profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatMoney((float)$r['profit']) ?></td>
          <td class="mono">$<?= number_format((float)$r['epc'], 3) ?></td>
          <td class="mono">$<?= number_format((float)$r['ecpm'], 2) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($result['rows'])): ?><tr><td colspan="<?= count($result['dimensions']) + 10 ?>"><div class="empty-state" style="padding:28px"><p>No traffic data found for selected date range.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
