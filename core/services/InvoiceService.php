<?php
require_once __DIR__ . '/AuditService.php';

/**
 * Enterprise Automated Advertiser Invoicing Service.
 * Completely separate from affiliate payout scheduling.
 * Supports Net-7, Net-15, Net-30, and Custom terms with duplicate-safe
 * billing-period unique constraints, conversion line-item breakdown,
 * refunds/adjustments, tax calculation, HTML/PDF & CSV export, and overdue reminders.
 */
class InvoiceService {

    private PDO $db;

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
    }

    public static function calculateDueDate(string $periodEnd, string $terms, int $customDays = 30): string {
        $days = match ($terms) {
            'net7'   => 7,
            'net15'  => 15,
            'net30'  => 30,
            'custom' => max(1, $customDays),
            default  => 30,
        };
        return date('Y-m-d', strtotime($periodEnd . " +{$days} days"));
    }

    /**
     * Generate a duplicate-safe advertiser invoice for a billing period.
     * Enforces UNIQUE(advertiser_id, period_start, period_end).
     */
    public function generateForAdvertiser(
        int $advertiserId,
        string $periodStart,
        string $periodEnd,
        string $terms = 'net30',
        float $taxRate = 0.0,
        float $adjustments = 0.0,
        int $customDays = 30,
        int $actorId = 0,
        string $actorRole = 'system'
    ): array {
        // Duplicate check
        $dup = $this->db->prepare("SELECT id, invoice_number FROM advertiser_invoices WHERE advertiser_id=? AND period_start=? AND period_end=? LIMIT 1");
        $dup->execute([$advertiserId, $periodStart, $periodEnd]);
        $existing = $dup->fetch();
        if ($existing) {
            return ['ok' => false, 'duplicate' => true, 'invoice_id' => (int)$existing['id'], 'invoice_number' => $existing['invoice_number'], 'error' => 'DUPLICATE_BILLING_PERIOD'];
        }

        // Aggregate approved conversions for this advertiser in the period
        $st = $this->db->prepare(
            "SELECT c.offer_id, COALESCE(o.name, CONCAT('Offer #', c.offer_id)) AS offer_name,
                    COUNT(c.id) AS conv_count,
                    COALESCE(SUM(COALESCE(c.advertiser_payout, c.payout)), 0) AS total_charge
             FROM conversions c
             LEFT JOIN offers o ON o.id = c.offer_id
             WHERE c.advertiser_id = ? AND c.status = 'approved'
               AND c.created_at >= ? AND c.created_at <= ?
             GROUP BY c.offer_id, o.name"
        );
        // SQLite compatibility: CONCAT may not exist in SQLite
        $isSqlite = ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
        if ($isSqlite) {
            $st = $this->db->prepare(
                "SELECT c.offer_id, COALESCE(o.name, 'Offer #' || c.offer_id) AS offer_name,
                        COUNT(c.id) AS conv_count,
                        COALESCE(SUM(COALESCE(c.advertiser_payout, c.payout)), 0) AS total_charge
                 FROM conversions c
                 LEFT JOIN offers o ON o.id = c.offer_id
                 WHERE c.advertiser_id = ? AND c.status = 'approved'
                   AND c.created_at >= ? AND c.created_at <= ?
                 GROUP BY c.offer_id, o.name"
            );
        }
        $st->execute([$advertiserId, $periodStart . ' 00:00:00', $periodEnd . ' 23:59:59']);
        $lineItems = $st->fetchAll();

        $subtotal = 0.0;
        foreach ($lineItems as $li) {
            $subtotal += (float)$li['total_charge'];
        }
        $subtotal = round($subtotal, 4);

        // Compute refunds from rejected/chargeback conversions in period
        $refStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(COALESCE(advertiser_payout, payout)), 0)
             FROM conversions
             WHERE advertiser_id=? AND status='chargeback' AND created_at >= ? AND created_at <= ?"
        );
        $refStmt->execute([$advertiserId, $periodStart . ' 00:00:00', $periodEnd . ' 23:59:59']);
        $refundsTotal = round((float)$refStmt->fetchColumn(), 4);

        $netTaxable = max(0.0, round($subtotal - $refundsTotal + $adjustments, 4));
        $taxRate    = max(0.0, min(50.0, round($taxRate, 2)));
        $taxAmount  = round($netTaxable * $taxRate / 100, 4);
        $totalDue   = round($netTaxable + $taxAmount, 4);

        $dueDate = self::calculateDueDate($periodEnd, $terms, $customDays);
        $invNumber = 'ADV-' . date('Ym', strtotime($periodEnd)) . '-' . $advertiserId . '-' . strtoupper(bin2hex(random_bytes(3)));

        $ins = $this->db->prepare(
            "INSERT INTO advertiser_invoices
             (invoice_number, advertiser_id, payment_terms, period_start, period_end, subtotal, refunds_total, adjustments_total, tax_rate, tax_amount, total_due, amount_paid, currency, due_date, status, line_items_json)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,0,'USD',?,'issued',?)"
        );
        $ins->execute([
            $invNumber, $advertiserId, $terms, $periodStart, $periodEnd,
            $subtotal, $refundsTotal, round($adjustments, 4), $taxRate, $taxAmount, $totalDue,
            $dueDate, json_encode($lineItems, JSON_UNESCAPED_SLASHES)
        ]);
        $invId = (int)$this->db->lastInsertId();

        try {
            (new AuditService($this->db))->log($actorId ?: null, $actorRole, 'invoice.generated', 'invoice', (string)$invId, null, [
                'invoice_number' => $invNumber, 'advertiser_id' => $advertiserId, 'total_due' => $totalDue, 'terms' => $terms, 'due_date' => $dueDate,
            ], 'Advertiser invoice generated');
        } catch (Throwable $e) {}

        return [
            'ok'             => true,
            'invoice_id'     => $invId,
            'invoice_number' => $invNumber,
            'subtotal'       => $subtotal,
            'refunds_total'  => $refundsTotal,
            'tax_amount'     => $taxAmount,
            'total_due'      => $totalDue,
            'due_date'       => $dueDate,
            'line_items'     => $lineItems,
        ];
    }

    /**
     * Mark an advertiser invoice as paid.
     */
    public function markPaid(int $invoiceId, float $amountPaid, int $adminId, string $actorRole = 'admin', string $notes = ''): bool {
        $s = $this->db->prepare("SELECT * FROM advertiser_invoices WHERE id=? LIMIT 1");
        $s->execute([$invoiceId]);
        $inv = $s->fetch();
        if (!$inv || $inv['status'] === 'paid' || $inv['status'] === 'void') return false;

        $this->db->prepare("UPDATE advertiser_invoices SET status='paid', amount_paid=?, notes=COALESCE(NULLIF(?,''), notes) WHERE id=?")
                 ->execute([round($amountPaid, 4), $notes, $invoiceId]);

        try {
            (new AuditService($this->db))->log($adminId, $actorRole, 'invoice.paid', 'invoice', (string)$invoiceId, ['status' => $inv['status']], ['status' => 'paid', 'amount_paid' => $amountPaid], $notes ?: 'Invoice paid');
        } catch (Throwable $e) {}
        return true;
    }

    /**
     * Detect overdue invoices and transition status to 'overdue'. Returns count updated.
     */
    public function processOverdueInvoices(?string $today = null): int {
        $todayStr = $today ?? date('Y-m-d');
        $st = $this->db->prepare("SELECT id, advertiser_id, invoice_number, total_due, due_date FROM advertiser_invoices WHERE status='issued' AND due_date < ?");
        $st->execute([$todayStr]);
        $rows = $st->fetchAll();

        $count = 0;
        $upd = $this->db->prepare("UPDATE advertiser_invoices SET status='overdue', last_reminder_at=? WHERE id=?");
        foreach ($rows as $r) {
            $upd->execute([date('Y-m-d H:i:s'), $r['id']]);
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' && function_exists('notify') && defined('DB_HOST')) {
                notify((int)$r['advertiser_id'], 'Invoice Overdue: ' . $r['invoice_number'], 'Invoice ' . $r['invoice_number'] . ' for ' . formatMoney((float)$r['total_due']) . ' was due on ' . $r['due_date'] . '.', 'danger');
            }
            $count++;
        }
        return $count;
    }

    public function exportCsv(?int $advertiserId = null): string {
        $sql = $advertiserId
            ? "SELECT * FROM advertiser_invoices WHERE advertiser_id=? ORDER BY id DESC"
            : "SELECT * FROM advertiser_invoices ORDER BY id DESC";
        $st = $this->db->prepare($sql);
        $st->execute($advertiserId ? [$advertiserId] : []);
        $rows = $st->fetchAll();

        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, ['Invoice_Number', 'Advertiser_ID', 'Terms', 'Period_Start', 'Period_End', 'Subtotal', 'Refunds', 'Tax', 'Total_Due', 'Amount_Paid', 'Due_Date', 'Status'], ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($fp, [
                $r['invoice_number'], $r['advertiser_id'], $r['payment_terms'],
                $r['period_start'], $r['period_end'], $r['subtotal'], $r['refunds_total'],
                $r['tax_amount'], $r['total_due'], $r['amount_paid'], $r['due_date'], $r['status'],
            ], ',', '"', '\\');
        }
        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }

    public function renderPrintableHtml(array $invoice, array $advertiser): string {
        $siteName = function_exists('setting') ? setting('site_name', 'eliteali.com') : 'eliteali.com';
        $items = json_decode((string)($invoice['line_items_json'] ?? '[]'), true) ?: [];
        ob_start();
        ?><!DOCTYPE html>
<html><head><meta charset="UTF-8"><title>Invoice <?= htmlspecialchars($invoice['invoice_number']) ?></title>
<style>body{font-family:Arial,sans-serif;padding:32px;color:#111}table{width:100%;border-collapse:collapse;margin:20px 0}th,td{border-bottom:1px solid #ddd;padding:10px;text-align:left}.right{text-align:right}.total{font-size:18px;font-weight:700}@media print{.no-print{display:none}}</style>
</head><body>
<div class="no-print" style="margin-bottom:16px"><button onclick="window.print()">Print / Save PDF</button></div>
<h1><?= htmlspecialchars($siteName) ?> — Advertiser Invoice</h1>
<p><strong>Invoice #:</strong> <?= htmlspecialchars($invoice['invoice_number']) ?> | <strong>Status:</strong> <?= strtoupper(htmlspecialchars($invoice['status'])) ?></p>
<p><strong>Advertiser:</strong> <?= htmlspecialchars($advertiser['username'] ?? ('#' . $invoice['advertiser_id'])) ?> (<?= htmlspecialchars($advertiser['email'] ?? '') ?>)</p>
<p><strong>Billing Period:</strong> <?= htmlspecialchars($invoice['period_start']) ?> to <?= htmlspecialchars($invoice['period_end']) ?> | <strong>Terms:</strong> <?= strtoupper(htmlspecialchars($invoice['payment_terms'])) ?> | <strong>Due:</strong> <?= htmlspecialchars($invoice['due_date']) ?></p>
<table><thead><tr><th>Offer</th><th class="right">Approved Conversions</th><th class="right">Charge (USD)</th></tr></thead><tbody>
<?php foreach ($items as $li): ?>
<tr><td><?= htmlspecialchars($li['offer_name'] ?? '') ?></td><td class="right"><?= (int)($li['conv_count'] ?? 0) ?></td><td class="right">$<?= number_format((float)($li['total_charge'] ?? 0), 2) ?></td></tr>
<?php endforeach; ?>
</tbody><tfoot>
<tr><td colspan="2" class="right">Subtotal</td><td class="right">$<?= number_format((float)$invoice['subtotal'], 2) ?></td></tr>
<tr><td colspan="2" class="right">Refunds</td><td class="right">-$<?= number_format((float)$invoice['refunds_total'], 2) ?></td></tr>
<tr><td colspan="2" class="right">Tax (<?= (float)$invoice['tax_rate'] ?>%)</td><td class="right">$<?= number_format((float)$invoice['tax_amount'], 2) ?></td></tr>
<tr class="total"><td colspan="2" class="right">Total Due</td><td class="right">$<?= number_format((float)$invoice['total_due'], 2) ?></td></tr>
</tfoot></table></body></html><?php
        return (string)ob_get_clean();
    }
}
