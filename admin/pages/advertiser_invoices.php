<?php
require_once __DIR__ . '/../../core/migrations/v20261120_07_enterprise_invoicing_crypto_payout.php';
require_once __DIR__ . '/../../core/services/InvoiceService.php';
try { run_migration_v20261120_07(); } catch (Exception $e) {}

$db = db();
$svc = new InvoiceService($db);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="advertiser_invoices_' . date('Ymd_His') . '.csv"');
    echo $svc->exportCsv();
    exit;
}

if (isset($_GET['print'])) {
    $invId = (int)$_GET['print'];
    $s = $db->prepare("SELECT * FROM advertiser_invoices WHERE id=? LIMIT 1");
    $s->execute([$invId]);
    $inv = $s->fetch();
    if (!$inv) { http_response_code(404); die('Invoice not found'); }
    $au = $db->prepare("SELECT id, username, email FROM users WHERE id=? LIMIT 1");
    $au->execute([$inv['advertiser_id']]);
    $adv = $au->fetch() ?: [];
    ob_end_clean();
    echo $svc->renderPrintableHtml($inv, $adv);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    if ($act === 'generate') {
        $res = $svc->generateForAdvertiser(
            (int)($_POST['advertiser_id'] ?? 0),
            trim((string)($_POST['period_start'] ?? date('Y-m-01'))),
            trim((string)($_POST['period_end'] ?? date('Y-m-d'))),
            trim((string)($_POST['payment_terms'] ?? 'net30')),
            (float)($_POST['tax_rate'] ?? 0),
            (float)($_POST['adjustments'] ?? 0),
            (int)($_POST['custom_days'] ?? 30),
            (int)$user['id'],
            $user['role']
        );
        if ($res['ok']) {
            flash('success', 'Invoice ' . $res['invoice_number'] . ' generated (' . formatMoney($res['total_due']) . ').');
        } else {
            flash('danger', $res['error'] ?? 'Could not generate invoice.');
        }
    } elseif ($act === 'mark_paid') {
        $invId = (int)($_POST['invoice_id'] ?? 0);
        $amt   = (float)($_POST['amount_paid'] ?? 0);
        if ($svc->markPaid($invId, $amt, (int)$user['id'], $user['role'], trim((string)($_POST['notes'] ?? '')))) {
            flash('success', 'Invoice marked as paid.');
        } else {
            flash('danger', 'Unable to mark invoice paid.');
        }
    } elseif ($act === 'check_overdue') {
        $cnt = $svc->processOverdueInvoices();
        flash('info', "Overdue check complete: {$cnt} invoice(s) marked overdue and notified.");
    }
    redirect('/admin/advertiser-invoices');
}

$advertisers = $db->query("SELECT id, username, email FROM users WHERE role='advertiser' ORDER BY username ASC")->fetchAll();
$invoices = $db->query("SELECT i.*, u.username AS adv_name FROM advertiser_invoices i LEFT JOIN users u ON u.id=i.advertiser_id ORDER BY i.id DESC LIMIT 200")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Automated Advertiser Invoicing</h1>
    <p>Generate Net-7, Net-15, Net-30, or custom billing period invoices (separate from affiliate payouts).</p>
  </div>
  <div style="display:flex;gap:8px">
    <form method="POST" style="margin:0">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="check_overdue">
      <button type="submit" class="btn btn-warning btn-sm">Run Overdue Check</button>
    </form>
    <a href="/admin/advertiser-invoices?export=csv" class="btn btn-secondary btn-sm">Export CSV</a>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Generate Advertiser Invoice</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="generate">
      <div class="form-row">
        <div class="form-group">
          <label>Advertiser</label>
          <select name="advertiser_id" class="form-select" required>
            <option value="">— Select Advertiser —</option>
            <?php foreach ($advertisers as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['username']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Period Start</label><input type="date" name="period_start" class="form-control" value="<?= date('Y-m-01') ?>" required></div>
        <div class="form-group"><label>Period End</label><input type="date" name="period_end" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
        <div class="form-group">
          <label>Terms</label>
          <select name="payment_terms" class="form-select">
            <option value="net7">Net-7</option>
            <option value="net15">Net-15</option>
            <option value="net30" selected>Net-30</option>
            <option value="custom">Custom</option>
          </select>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Tax Rate (%)</label><input type="number" step="0.01" name="tax_rate" class="form-control" value="0"></div>
        <div class="form-group"><label>Adjustments ($)</label><input type="number" step="0.01" name="adjustments" class="form-control" value="0"></div>
        <div class="form-group"><label>Custom Days (if Custom)</label><input type="number" name="custom_days" class="form-control" value="30"></div>
        <div class="form-group" style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary btn-sm">Generate Invoice</button></div>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Advertiser Invoices (<?= count($invoices) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Invoice #</th><th>Advertiser</th><th>Period</th><th>Terms</th><th>Total Due</th><th>Due Date</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($invoices as $inv): ?>
        <tr>
          <td class="mono fw-600"><?= e($inv['invoice_number']) ?></td>
          <td><?= e($inv['adv_name'] ?? '#' . $inv['advertiser_id']) ?></td>
          <td style="font-size:12px"><?= e($inv['period_start']) ?> → <?= e($inv['period_end']) ?></td>
          <td><span class="badge badge-info"><?= strtoupper(e($inv['payment_terms'])) ?></span></td>
          <td class="mono fw-600"><?= formatMoney((float)$inv['total_due']) ?></td>
          <td style="font-size:12px"><?= e($inv['due_date']) ?></td>
          <td><span class="badge badge-<?= e($inv['status']) ?>"><?= e($inv['status']) ?></span></td>
          <td>
            <a href="/admin/advertiser-invoices?print=<?= (int)$inv['id'] ?>" target="_blank" class="btn btn-secondary btn-xs">PDF</a>
            <?php if (in_array($inv['status'], ['issued','overdue'], true)): ?>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="mark_paid">
              <input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>">
              <input type="hidden" name="amount_paid" value="<?= (float)$inv['total_due'] ?>">
              <button type="submit" class="btn btn-success btn-xs">Mark Paid</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($invoices)): ?><tr><td colspan="8"><div class="empty-state" style="padding:24px"><p>No advertiser invoices generated yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
