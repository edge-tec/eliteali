<?php
$db   = db();
$affId = $user['id'];
$requests = $db->prepare("SELECT * FROM payment_requests WHERE affiliate_id=? ORDER BY created_at DESC LIMIT 100");
$requests->execute([$affId]);
$requests = $requests->fetchAll();
$paymentMethods = [
    'paypal' => 'PayPal', 'payoneer' => 'Payoneer', 'wire' => 'Wire Transfer',
    'crypto_btc' => 'Bitcoin (BTC)', 'crypto_usdt' => 'USDT (TRC20)',
    'crypto_eth' => 'Ethereum (ETH)', 'webmoney' => 'WebMoney',
];
?>
<div class="page-header">
  <div class="page-header-left">
    <h1>Invoices</h1>
    <p>Download invoices for your payment requests.</p>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">All Invoices</span></div>
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead>
        <tr>
          <th>Invoice #</th>
          <th>Amount</th>
          <th>Method</th>
          <th>Status</th>
          <th>Date</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($requests as $r): ?>
        <tr>
          <td data-label="Invoice #" class="cell-primary mono">INV-<?= date('Y', strtotime($r['created_at'])) ?>-<?= str_pad($r['id'], 5, '0', STR_PAD_LEFT) ?></td>
          <td data-label="Amount" class="text-success fw-600"><?= formatMoney($r['amount']) ?></td>
          <td data-label="Method" class="text-muted"><?= e($paymentMethods[$r['method']] ?? $r['method'] ?: '—') ?></td>
          <td data-label="Status"><span class="badge badge-<?= e($r['status']) ?>"><?= e($r['status']) ?></span></td>
          <td data-label="Date" class="text-muted" style="font-size:12px"><?= date('M j, Y', strtotime($r['created_at'])) ?></td>
          <td data-label="Actions">
            <div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">
              <a href="/affiliate/invoice?id=<?= $r['id'] ?>" target="_blank" class="btn btn-warning btn-sm">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/><line x1="9" y1="15" x2="13" y2="15"/></svg>
                View Invoice
              </a>
              <a href="/affiliate/payment-receipt?id=<?= $r['id'] ?>" target="_blank" class="btn btn-secondary btn-sm">Receipt</a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($requests)): ?>
        <tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No invoices yet. Submit a payment request to generate one.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
