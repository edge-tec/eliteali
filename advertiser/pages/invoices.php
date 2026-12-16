<?php
require_once __DIR__ . '/../../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
require_once __DIR__ . '/../../core/services/InvoiceService.php';
try { run_migration_v20261120_07(); } catch (Exception $e) {}

$db = db();
$svc = new InvoiceService($db);
$advId = (int)$user['id'];

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="my_invoices_' . date('Ymd_His') . '.csv"');
    echo $svc->exportCsv($advId);
    exit;
}

if (isset($_GET['print'])) {
    $invId = (int)$_GET['print'];
    $s = $db->prepare("SELECT * FROM advertiser_invoices WHERE id=? AND advertiser_id=? LIMIT 1");
    $s->execute([$invId, $advId]);
    $inv = $s->fetch();
    if (!$inv) { http_response_code(404); die('Invoice not found'); }
    ob_end_clean();
    echo $svc->renderPrintableHtml($inv, $user);
    exit;
}

$st = $db->prepare("SELECT * FROM advertiser_invoices WHERE advertiser_id=? ORDER BY id DESC LIMIT 100");
$st->execute([$advId]);
$invoices = $st->fetchAll();
?>
<div class="page-header">
  <div class="page-header-left">
    <h1>Invoices &amp; Billing History</h1>
    <p>Download PDF/CSV billing statements for your advertiser campaigns.</p>
  </div>
  <div><a href="/advertiser/invoices?export=csv" class="btn btn-secondary btn-sm">Export CSV</a></div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Invoice #</th><th>Billing Period</th><th>Terms</th><th>Total Due</th><th>Paid</th><th>Due Date</th><th>Status</th><th>PDF</th></tr></thead>
      <tbody>
        <?php foreach ($invoices as $inv): ?>
        <tr>
          <td class="mono fw-600"><?= e($inv['invoice_number']) ?></td>
          <td style="font-size:12px"><?= e($inv['period_start']) ?> → <?= e($inv['period_end']) ?></td>
          <td><?= strtoupper(e($inv['payment_terms'])) ?></td>
          <td class="mono fw-600"><?= formatMoney((float)$inv['total_due']) ?></td>
          <td class="mono"><?= formatMoney((float)$inv['amount_paid']) ?></td>
          <td style="font-size:12px"><?= e($inv['due_date']) ?></td>
          <td><span class="badge badge-<?= e($inv['status']) ?>"><?= e($inv['status']) ?></span></td>
          <td><a href="/advertiser/invoices?print=<?= (int)$inv['id'] ?>" target="_blank" class="btn btn-secondary btn-xs">View / Print PDF</a></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($invoices)): ?><tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No invoices issued yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
