<?php
/**
 * ReconciliationService — Advertiser Bulk CSV Conversion Reconciliation Engine.
 *
 * Accepts advertiser CSV sheets with:
 *   click_id,transaction_id,conversion_id,action,payout,advertiser_payout,reason
 * Actions: approve | reject | adjust
 * Supports Dry-Run Preview and Atomic Apply with accurate affiliate balance adjustments.
 */
require_once __DIR__ . '/../migrations/v20261204_01_enterprise_pro_ultra.php';

class ReconciliationService
{
    private PDO $db;

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? db();
        try { run_migration_v20261204_01($this->db); } catch (Throwable $e) {}
    }

    public function processCsv(string $csvText, string $filename, int $adminUserId, bool $dryRun = true, ?array $adminUser = null): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csvText)) ?: [];
        if (count($lines) < 2) {
            return ['ok' => false, 'error' => 'CSV must include a header row and at least one data row.'];
        }

        $header = array_map(fn($h) => strtolower(trim((string)$h, " \t\n\r\0\x0B\"'\xEF\xBB\xBF")), str_getcsv($lines[0], ',', '"', '\\'));
        $colIdx = array_flip($header);

        if (!isset($colIdx['action'])) {
            return ['ok' => false, 'error' => 'CSV header must include an "action" column (approve, reject, adjust).'];
        }
        if (!isset($colIdx['click_id']) && !isset($colIdx['transaction_id']) && !isset($colIdx['conversion_id'])) {
            return ['ok' => false, 'error' => 'CSV header must include at least one lookup column: click_id, transaction_id, or conversion_id.'];
        }

        $stats = [
            'ok'             => true,
            'dry_run'        => $dryRun,
            'total_rows'     => 0,
            'approved_count' => 0,
            'rejected_count' => 0,
            'adjusted_count' => 0,
            'skipped_count'  => 0,
            'payout_delta'   => 0.0,
            'rows'           => [],
        ];

        $inTx = false;
        if (!$dryRun) {
            $this->db->beginTransaction();
            $inTx = true;
        }

        try {
            for ($i = 1; $i < count($lines); $i++) {
                $rawLine = trim($lines[$i]);
                if ($rawLine === '') continue;
                $cols = str_getcsv($rawLine, ',', '"', '\\');
                $stats['total_rows']++;

                $clickId = isset($colIdx['click_id']) ? trim((string)($cols[$colIdx['click_id']] ?? '')) : '';
                $txId    = isset($colIdx['transaction_id']) ? trim((string)($cols[$colIdx['transaction_id']] ?? '')) : '';
                $convId  = isset($colIdx['conversion_id']) ? (int)($cols[$colIdx['conversion_id']] ?? 0) : 0;
                $action  = strtolower(trim((string)($cols[$colIdx['action']] ?? '')));
                $newPay  = isset($colIdx['payout']) && trim((string)($cols[$colIdx['payout']] ?? '')) !== '' ? (float)$cols[$colIdx['payout']] : null;
                $newRev  = isset($colIdx['advertiser_payout']) && trim((string)($cols[$colIdx['advertiser_payout']] ?? '')) !== '' ? (float)$cols[$colIdx['advertiser_payout']] : null;
                $reason  = isset($colIdx['reason']) ? trim((string)($cols[$colIdx['reason']] ?? '')) : 'CSV Reconciliation';

                if (!in_array($action, ['approve', 'reject', 'adjust'], true)) {
                    $stats['skipped_count']++;
                    $stats['rows'][] = ['line' => $i + 1, 'ref' => $clickId ?: ($txId ?: "#{$convId}"), 'status' => 'skipped', 'note' => "Invalid action '{$action}'"];
                    continue;
                }

                $conv = $this->findConversion($convId, $clickId, $txId);
                if (!$conv) {
                    $stats['skipped_count']++;
                    $stats['rows'][] = ['line' => $i + 1, 'ref' => $clickId ?: ($txId ?: "#{$convId}"), 'status' => 'skipped', 'note' => 'Conversion not found'];
                    continue;
                }

                $cid       = (int)$conv['id'];
                $affId     = (int)$conv['affiliate_id'];
                $curStatus = (string)$conv['status'];
                $curPayout = (float)$conv['payout'];
                $delta     = 0.0;

                if ($action === 'approve') {
                    if ($curStatus === 'approved') {
                        $stats['skipped_count']++;
                        $stats['rows'][] = ['line' => $i + 1, 'ref' => "#{$cid}", 'status' => 'skipped', 'note' => 'Already approved'];
                        continue;
                    }
                    $effPay = $newPay !== null ? max(0.0, $newPay) : $curPayout;
                    $delta  = $effPay;
                    if (!$dryRun) {
                        $this->db->prepare("UPDATE conversions SET status='approved', payout=? WHERE id=?")->execute([$effPay, $cid]);
                        if ($newRev !== null) {
                            try { $this->db->prepare("UPDATE conversions SET advertiser_payout=? WHERE id=?")->execute([max(0.0, $newRev), $cid]); } catch (Throwable $e) {}
                        }
                        if ($affId > 0 && $delta > 0) $this->adjustAffiliateBalance($affId, $delta, 'Approved conversion (CSV)', $cid, $reason);
                    }
                    $stats['approved_count']++;
                    $stats['payout_delta'] += $delta;
                    $stats['rows'][] = ['line' => $i + 1, 'ref' => "#{$cid}", 'status' => 'approved', 'delta' => $delta, 'note' => "{$curStatus} → approved"];
                } elseif ($action === 'reject') {
                    if ($curStatus === 'rejected') {
                        $stats['skipped_count']++;
                        $stats['rows'][] = ['line' => $i + 1, 'ref' => "#{$cid}", 'status' => 'skipped', 'note' => 'Already rejected'];
                        continue;
                    }
                    $delta = ($curStatus === 'approved') ? -$curPayout : 0.0;
                    if (!$dryRun) {
                        $this->db->prepare("UPDATE conversions SET status='rejected' WHERE id=?")->execute([$cid]);
                        if ($affId > 0 && $delta < 0) $this->adjustAffiliateBalance($affId, $delta, 'Rejected conversion', $cid, $reason);
                    }
                    $stats['rejected_count']++;
                    $stats['payout_delta'] += $delta;
                    $stats['rows'][] = ['line' => $i + 1, 'ref' => "#{$cid}", 'status' => 'rejected', 'delta' => $delta, 'note' => "{$curStatus} → rejected"];
                } elseif ($action === 'adjust') {
                    if ($newPay === null && $newRev === null) {
                        $stats['skipped_count']++;
                        $stats['rows'][] = ['line' => $i + 1, 'ref' => "#{$cid}", 'status' => 'skipped', 'note' => 'Missing payout/advertiser_payout value'];
                        continue;
                    }
                    $effPay = $newPay !== null ? max(0.0, $newPay) : $curPayout;
                    $delta  = ($curStatus === 'approved') ? round($effPay - $curPayout, 4) : 0.0;
                    if (!$dryRun) {
                        $this->db->prepare("UPDATE conversions SET payout=? WHERE id=?")->execute([$effPay, $cid]);
                        if ($newRev !== null) {
                            try { $this->db->prepare("UPDATE conversions SET advertiser_payout=? WHERE id=?")->execute([max(0.0, $newRev), $cid]); } catch (Throwable $e) {}
                        }
                        if ($affId > 0 && abs($delta) > 0.0001) $this->adjustAffiliateBalance($affId, $delta, 'Conversion payout adjustment (CSV)', $cid, $reason);
                    }
                    $stats['adjusted_count']++;
                    $stats['payout_delta'] += $delta;
                    $stats['rows'][] = ['line' => $i + 1, 'ref' => "#{$cid}", 'status' => 'adjusted', 'delta' => $delta, 'note' => sprintf('$%.2f → $%.2f', $curPayout, $effPay)];
                }
            }

            $stats['payout_delta'] = round($stats['payout_delta'], 4);

            if (!$dryRun) {
                $this->db->prepare(
                    "INSERT INTO conversion_reconciliation_batches
                     (filename, uploaded_by, total_rows, approved_count, rejected_count, adjusted_count, skipped_count, payout_delta, summary_json, created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?)"
                )->execute([
                    substr($filename, 0, 190), $adminUserId, $stats['total_rows'],
                    $stats['approved_count'], $stats['rejected_count'], $stats['adjusted_count'], $stats['skipped_count'],
                    $stats['payout_delta'], json_encode(array_slice($stats['rows'], 0, 200)), date('Y-m-d H:i:s'),
                ]);
                $stats['batch_id'] = (int)$this->db->lastInsertId();
                $this->db->commit();
                $inTx = false;

                if ($adminUser && function_exists('managerAuditLog')) {
                    managerAuditLog($adminUser, 'reconciliation.csv_apply', 'reconciliation_batch', $stats['batch_id'], null, [
                        'total' => $stats['total_rows'], 'approved' => $stats['approved_count'],
                        'rejected' => $stats['rejected_count'], 'adjusted' => $stats['adjusted_count'],
                        'payout_delta' => $stats['payout_delta'],
                    ], "Applied CSV reconciliation ({$filename})");
                }
            }
            return $stats;
        } catch (Throwable $e) {
            if ($inTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => 'Reconciliation failed: ' . $e->getMessage()];
        }
    }

    public function listBatches(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        try {
            return $this->db->query("SELECT * FROM conversion_reconciliation_batches ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }

    private function findConversion(int $convId, string $clickId, string $txId): ?array
    {
        if ($convId > 0) {
            $st = $this->db->prepare("SELECT * FROM conversions WHERE id=? LIMIT 1");
            $st->execute([$convId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r) return $r;
        }
        if ($clickId !== '') {
            $st = $this->db->prepare("SELECT * FROM conversions WHERE click_id=? ORDER BY id DESC LIMIT 1");
            $st->execute([$clickId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r) return $r;
        }
        if ($txId !== '') {
            $st = $this->db->prepare("SELECT * FROM conversions WHERE transaction_id=? ORDER BY id DESC LIMIT 1");
            $st->execute([$txId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r) return $r;
        }
        return null;
    }

    private function adjustAffiliateBalance(int $affId, float $delta, string $reason, int $convId, string $note): void
    {
        if (function_exists('applyBalanceChange')) {
            try {
                applyBalanceChange($affId, $delta, $reason, 'conversion', $convId, $note);
                return;
            } catch (Throwable $e) {}
        }
        $this->db->prepare("UPDATE users SET balance = balance + ? WHERE id=?")->execute([$delta, $affId]);
    }
}
