<?php
require_once __DIR__ . '/AuditService.php';

/**
 * Enterprise Advertiser Prepaid Wallet & Immutable Double-Entry Ledger Service.
 *
 * Accounting separation:
 * - Advertiser prepaid wallets live strictly in `advertiser_wallets` + `ledger_entries`
 *   under account `adv_wallet:{advertiser_id}` (liability to advertiser until spent).
 * - Affiliate payable balances remain in `users.balance` + `balance_transactions`.
 *
 * Every wallet mutation posts a balanced double-entry row in `ledger_entries` with
 * a unique `idempotency_key` and atomic transaction + row locking (`FOR UPDATE` on MySQL).
 */
class AdvertiserWalletService {

    private PDO $db;
    private bool $isSqlite;

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
        $this->isSqlite = ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
    }

    public function ensureWallet(int $advertiserId, string $currency = 'USD'): array {
        $s = $this->db->prepare("SELECT * FROM advertiser_wallets WHERE advertiser_id=? LIMIT 1");
        $s->execute([$advertiserId]);
        $w = $s->fetch();
        if ($w) return $w;

        $this->db->prepare("INSERT INTO advertiser_wallets (advertiser_id, currency) VALUES (?,?)")
                 ->execute([$advertiserId, $currency]);
        $s->execute([$advertiserId]);
        return $s->fetch();
    }

    private function lockWallet(int $advertiserId): array {
        $this->ensureWallet($advertiserId);
        $sql = $this->isSqlite
            ? "SELECT * FROM advertiser_wallets WHERE advertiser_id=? LIMIT 1"
            : "SELECT * FROM advertiser_wallets WHERE advertiser_id=? FOR UPDATE";
        $s = $this->db->prepare($sql);
        $s->execute([$advertiserId]);
        return $s->fetch();
    }

    /**
     * Request a deposit (always starts as 'pending' — never credits on client-side redirect).
     */
    public function requestDeposit(int $advertiserId, float $amount, string $method = 'wire', string $refCode = '', string $notes = ''): int {
        $amount = round($amount, 4);
        if ($amount <= 0) {
            throw new InvalidArgumentException('Deposit amount must be positive.');
        }
        $this->ensureWallet($advertiserId);
        $stmt = $this->db->prepare(
            "INSERT INTO advertiser_deposits (advertiser_id, amount, payment_method, reference_code, status, notes)
             VALUES (?,?,?,?,'pending',?)"
        );
        $stmt->execute([$advertiserId, $amount, substr($method, 0, 50), $refCode ?: null, $notes ?: null]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Approve a pending deposit atomically, post double-entry ledger, and evaluate auto-resume.
     */
    public function approveDeposit(int $depositId, int $adminId, string $actorRole = 'admin', string $notes = ''): array {
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $sql = $this->isSqlite
                ? "SELECT * FROM advertiser_deposits WHERE id=? LIMIT 1"
                : "SELECT * FROM advertiser_deposits WHERE id=? FOR UPDATE";
            $s = $this->db->prepare($sql);
            $s->execute([$depositId]);
            $dep = $s->fetch();
            if (!$dep || $dep['status'] !== 'pending') {
                if ($ownTx) $this->db->rollBack();
                return ['ok' => false, 'error' => 'Deposit not found or already processed'];
            }

            $advId  = (int)$dep['advertiser_id'];
            $amount = round((float)$dep['amount'], 4);
            $idemKey = 'deposit_approve_' . $depositId;

            $credit = $this->creditWalletInternal($advId, $amount, 'deposit', 'advertiser_deposit', (string)$depositId, $idemKey, $notes ?: 'Approved deposit #' . $depositId, 'platform_cash_in');
            if (!$credit['ok']) {
                if ($ownTx) $this->db->rollBack();
                return $credit;
            }

            $this->db->prepare("UPDATE advertiser_deposits SET status='approved', approved_by=?, approved_at=?, notes=COALESCE(NULLIF(?,''), notes) WHERE id=?")
                     ->execute([$adminId, date('Y-m-d H:i:s'), $notes, $depositId]);

            $resumed = $this->evaluateAutoResumeOffers($advId);

            (new AuditService($this->db))->log($adminId, $actorRole, 'wallet.deposit_approved', 'wallet', (string)$advId, [
                'deposit_id' => $depositId, 'balance_before' => $credit['balance_before']
            ], [
                'deposit_id' => $depositId, 'amount' => $amount, 'balance_after' => $credit['balance_after'], 'offers_resumed' => $resumed
            ], $notes ?: 'Deposit approved');

            if ($ownTx) $this->db->commit();
            return ['ok' => true, 'transaction_id' => $credit['transaction_id'], 'balance' => $credit['balance_after'], 'offers_resumed' => $resumed];
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Direct verified credit (admin adjustment or verified payment gateway webhook).
     */
    public function creditWallet(int $advertiserId, float $amount, string $txType, string $refType, string $refId, string $idempotencyKey, int $actorId = 0, string $actorRole = 'system', string $notes = ''): array {
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $res = $this->creditWalletInternal($advertiserId, $amount, $txType, $refType, $refId, $idempotencyKey, $notes);
            if (!$res['ok']) {
                if ($ownTx) $this->db->rollBack();
                return $res;
            }
            $resumed = $this->evaluateAutoResumeOffers($advertiserId);
            if ($actorId > 0) {
                (new AuditService($this->db))->log($actorId, $actorRole, 'wallet.credit', 'wallet', (string)$advertiserId, [
                    'balance_before' => $res['balance_before']
                ], [
                    'amount' => $amount, 'balance_after' => $res['balance_after'], 'tx_id' => $res['transaction_id']
                ], $notes ?: $txType);
            }
            if ($ownTx) $this->db->commit();
            $res['offers_resumed'] = $resumed;
            return $res;
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function creditWalletInternal(int $advertiserId, float $amount, string $txType, string $refType, string $refId, string $idempotencyKey, string $notes = '', string $debitAccount = 'platform_cash_in'): array {
        $amount = round($amount, 4);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Credit amount must be positive'];

        // Idempotency check
        $chk = $this->db->prepare("SELECT transaction_id FROM ledger_entries WHERE idempotency_key=? LIMIT 1");
        $chk->execute([$idempotencyKey]);
        $existingTx = $chk->fetchColumn();
        if ($existingTx) {
            $w = $this->ensureWallet($advertiserId);
            return ['ok' => true, 'duplicate' => true, 'transaction_id' => (string)$existingTx, 'balance_before' => (float)$w['available_balance'], 'balance_after' => (float)$w['available_balance']];
        }

        $wallet = $this->lockWallet($advertiserId);
        $before = (float)$wallet['available_balance'];
        $after  = round($before + $amount, 4);
        $txId   = 'tx_' . bin2hex(random_bytes(12));

        $depInc = ($txType === 'deposit') ? $amount : 0.0;
        $this->db->prepare("UPDATE advertiser_wallets SET available_balance=?, total_deposited=total_deposited+?, low_balance_notified_at=NULL, updated_at=? WHERE advertiser_id=?")
                 ->execute([$after, $depInc, date('Y-m-d H:i:s'), $advertiserId]);

        // Double-entry: DR platform_cash_in (or refund_expense), CR adv_wallet:{id}
        $this->db->prepare(
            "INSERT INTO ledger_entries (transaction_id, debit_account, credit_account, amount, currency, reference_type, reference_id, transaction_type, status, idempotency_key, notes)
             VALUES (?,?,?,?,?,?,?,?,'posted',?,?)"
        )->execute([$txId, $debitAccount, 'adv_wallet:' . $advertiserId, $amount, $wallet['currency'] ?? 'USD', $refType, $refId, $txType, $idempotencyKey, $notes ?: null]);

        return ['ok' => true, 'duplicate' => false, 'transaction_id' => $txId, 'balance_before' => $before, 'balance_after' => $after];
    }

    /**
     * Charge an advertiser's prepaid wallet for an approved conversion.
     * - Atomic with FOR UPDATE lock
     * - Idempotent via `conv_charge_{conversionId}`
     * - Prevents negative balance (unless explicitly allowed)
     * - Triggers low-balance alert & automatic offer pausing when balance hits 0
     */
    public function chargeConversion(int $advertiserId, int $conversionId, float $chargeAmount, bool $allowNegative = false): array {
        $chargeAmount = round($chargeAmount, 4);
        if ($chargeAmount <= 0) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'zero_charge'];
        }

        $idemKey = 'conv_charge_' . $conversionId;

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            // Idempotency guard — prevent duplicate charges for the same conversion
            $chk = $this->db->prepare("SELECT transaction_id FROM ledger_entries WHERE idempotency_key=? LIMIT 1");
            $chk->execute([$idemKey]);
            $existingTx = $chk->fetchColumn();
            if ($existingTx) {
                $w = $this->ensureWallet($advertiserId);
                if ($ownTx) $this->db->commit();
                return ['ok' => true, 'duplicate' => true, 'transaction_id' => (string)$existingTx, 'balance' => (float)$w['available_balance'], 'paused_offers' => 0];
            }

            $wallet = $this->lockWallet($advertiserId);
            $before = (float)$wallet['available_balance'];
            $after  = round($before - $chargeAmount, 4);

            if (!$allowNegative && $after < 0) {
                // Insufficient balance: pause active offers if auto-pause is enabled, do not allow negative balance
                $paused = 0;
                if (!empty($wallet['auto_pause_enabled'])) {
                    $paused = $this->autoPauseAdvertiserOffers($advertiserId, 'wallet_depleted');
                }
                if ($ownTx) $this->db->commit();
                return [
                    'ok'            => false,
                    'error'         => 'INSUFFICIENT_ADVERTISER_BALANCE',
                    'balance'       => $before,
                    'required'      => $chargeAmount,
                    'paused_offers' => $paused,
                ];
            }

            $txId = 'tx_' . bin2hex(random_bytes(12));
            $this->db->prepare("UPDATE advertiser_wallets SET available_balance=?, total_spent=total_spent+?, updated_at=? WHERE advertiser_id=?")
                     ->execute([$after, $chargeAmount, date('Y-m-d H:i:s'), $advertiserId]);

            // Double-entry: DR adv_wallet:{id}, CR network_revenue
            $this->db->prepare(
                "INSERT INTO ledger_entries (transaction_id, debit_account, credit_account, amount, currency, reference_type, reference_id, transaction_type, status, idempotency_key, notes)
                 VALUES (?,?,?,?,?,?,?,?,'posted',?,?)"
            )->execute([$txId, 'adv_wallet:' . $advertiserId, 'network_revenue', $chargeAmount, $wallet['currency'] ?? 'USD', 'conversion', (string)$conversionId, 'conversion_charge', $idemKey, 'Conversion #' . $conversionId]);

            // Store billing reference on conversion row if column exists
            try {
                $this->db->prepare("UPDATE conversions SET billing_tx_id=?, billed_at=? WHERE id=?")
                         ->execute([$txId, date('Y-m-d H:i:s'), $conversionId]);
            } catch (Exception $e) {}

            // Evaluate low balance notification & zero-balance auto-pausing
            $pausedOffers = 0;
            $lowAlert = false;
            $threshold = (float)($wallet['low_balance_threshold'] ?? 50.0);

            if ($after <= 0.0 && !empty($wallet['auto_pause_enabled'])) {
                $pausedOffers = $this->autoPauseAdvertiserOffers($advertiserId, 'wallet_depleted');
            }
            if ($after <= $threshold && empty($wallet['low_balance_notified_at'])) {
                $lowAlert = true;
                $this->db->prepare("UPDATE advertiser_wallets SET low_balance_notified_at=? WHERE advertiser_id=?")
                         ->execute([date('Y-m-d H:i:s'), $advertiserId]);
                if (!$this->isSqlite && function_exists('notify') && defined('DB_HOST')) {
                    notify($advertiserId, 'Low Prepaid Wallet Balance', 'Your advertiser wallet balance is ' . formatMoney($after) . '. Please deposit funds to avoid offer pausing.', 'warning');
                }
            }

            if ($ownTx) $this->db->commit();
            return [
                'ok'             => true,
                'duplicate'      => false,
                'transaction_id' => $txId,
                'balance_before' => $before,
                'balance'        => $after,
                'low_alert'      => $lowAlert,
                'paused_offers'  => $pausedOffers,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Refund a previously billed conversion back to the advertiser's wallet (idempotent).
     */
    public function refundConversion(int $advertiserId, int $conversionId, float $amount, int $actorId = 0, string $actorRole = 'admin', string $reason = 'Conversion rejected/refunded'): array {
        $amount = round($amount, 4);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Invalid refund amount'];

        $idemKey = 'conv_refund_' . $conversionId;
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $res = $this->creditWalletInternal($advertiserId, $amount, 'conversion_refund', 'conversion', (string)$conversionId, $idemKey, $reason, 'network_revenue');
            if (!$res['ok']) {
                if ($ownTx) $this->db->rollBack();
                return $res;
            }
            if (empty($res['duplicate'])) {
                $this->db->prepare("UPDATE advertiser_wallets SET total_spent = CASE WHEN total_spent >= ? THEN total_spent - ? ELSE 0 END WHERE advertiser_id=?")
                         ->execute([$amount, $amount, $advertiserId]);
                (new AuditService($this->db))->log($actorId ?: null, $actorRole, 'wallet.conversion_refund', 'wallet', (string)$advertiserId, [
                    'balance_before' => $res['balance_before']
                ], [
                    'conversion_id' => $conversionId, 'refund_amount' => $amount, 'balance_after' => $res['balance_after']
                ], $reason);
            }
            if ($ownTx) $this->db->commit();
            return $res;
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Automatically pause ONLY active offers belonging to this advertiser when wallet is depleted.
     * Marks auto_paused_reason='wallet_depleted' so manual/fraud/expired pauses are distinguishable.
     */
    public function autoPauseAdvertiserOffers(int $advertiserId, string $reason = 'wallet_depleted'): int {
        $stmt = $this->db->prepare("UPDATE offers SET status='paused', auto_paused_reason=?, auto_paused_at=? WHERE advertiser_id=? AND status='active'");
        $stmt->execute([$reason, date('Y-m-d H:i:s'), $advertiserId]);
        $count = $stmt->rowCount();
        if ($count > 0) {
            try {
                (new AuditService($this->db))->log(null, 'system', 'offer.auto_paused_wallet', 'offer', 'adv:' . $advertiserId, null, ['paused_count' => $count, 'reason' => $reason], 'Auto-paused due to depleted wallet');
            } catch (Throwable $e) {}
            if (!$this->isSqlite && function_exists('notify') && defined('DB_HOST')) {
                notify($advertiserId, 'Offers Auto-Paused (Zero Balance)', "{$count} active offer(s) were automatically paused because your wallet balance reached \$0.00.", 'danger');
            }
        }
        return $count;
    }

    /**
     * Resume ONLY offers that were auto-paused due to 'wallet_depleted' once balance > 0.
     * NEVER resumes offers that were manually paused, fraud-suspended, expired, or admin-disabled.
     */
    public function evaluateAutoResumeOffers(int $advertiserId): int {
        $w = $this->ensureWallet($advertiserId);
        if ((float)$w['available_balance'] <= 0.0) return 0;

        $stmt = $this->db->prepare(
            "UPDATE offers SET status='active', auto_paused_reason=NULL, auto_paused_at=NULL
             WHERE advertiser_id=? AND status='paused' AND auto_paused_reason='wallet_depleted'"
        );
        $stmt->execute([$advertiserId]);
        $count = $stmt->rowCount();
        if ($count > 0) {
            try {
                (new AuditService($this->db))->log(null, 'system', 'offer.auto_resumed_wallet', 'offer', 'adv:' . $advertiserId, null, ['resumed_count' => $count], 'Auto-resumed after verified deposit');
            } catch (Throwable $e) {}
        }
        return $count;
    }

    /**
     * Admin manual debit adjustment (atomic, idempotent, prevents negative balance unless explicitly allowed).
     */
    public function debitAdjustment(int $advertiserId, float $amount, string $idempotencyKey, int $adminId, string $actorRole = 'admin', string $reason = 'Manual adjustment'): array {
        $amount = round($amount, 4);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Debit amount must be positive'];

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $chk = $this->db->prepare("SELECT transaction_id FROM ledger_entries WHERE idempotency_key=? LIMIT 1");
            $chk->execute([$idempotencyKey]);
            if ($existingTx = $chk->fetchColumn()) {
                $w = $this->ensureWallet($advertiserId);
                if ($ownTx) $this->db->commit();
                return ['ok' => true, 'duplicate' => true, 'transaction_id' => (string)$existingTx, 'balance' => (float)$w['available_balance']];
            }

            $wallet = $this->lockWallet($advertiserId);
            $before = (float)$wallet['available_balance'];
            $after  = round($before - $amount, 4);
            if ($after < 0) {
                if ($ownTx) $this->db->rollBack();
                return ['ok' => false, 'error' => 'INSUFFICIENT_ADVERTISER_BALANCE', 'balance' => $before];
            }

            $txId = 'tx_' . bin2hex(random_bytes(12));
            $this->db->prepare("UPDATE advertiser_wallets SET available_balance=?, updated_at=? WHERE advertiser_id=?")
                     ->execute([$after, date('Y-m-d H:i:s'), $advertiserId]);

            $this->db->prepare(
                "INSERT INTO ledger_entries (transaction_id, debit_account, credit_account, amount, currency, reference_type, reference_id, transaction_type, status, idempotency_key, notes)
                 VALUES (?,?,?,?,?,?,?,?,'posted',?,?)"
            )->execute([$txId, 'adv_wallet:' . $advertiserId, 'platform_adjustments', $amount, $wallet['currency'] ?? 'USD', 'manual_adjustment', (string)$adminId, 'manual_debit', $idempotencyKey, $reason]);

            (new AuditService($this->db))->log($adminId, $actorRole, 'wallet.manual_debit', 'wallet', (string)$advertiserId, [
                'balance_before' => $before
            ], [
                'amount' => $amount, 'balance_after' => $after, 'tx_id' => $txId
            ], $reason);

            if ($ownTx) $this->db->commit();
            return ['ok' => true, 'duplicate' => false, 'transaction_id' => $txId, 'balance_before' => $before, 'balance' => $after];
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Reserve funds from available_balance into reserved_balance (e.g. pending conversion hold).
     * Ledger-neutral until settled or released.
     */
    public function reserveBalance(int $advertiserId, float $amount): array {
        $amount = round($amount, 4);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Reservation amount must be positive'];

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $wallet = $this->lockWallet($advertiserId);
            $avail = (float)$wallet['available_balance'];
            $resv  = (float)($wallet['reserved_balance'] ?? 0);
            if ($avail < $amount) {
                if ($ownTx) $this->db->rollBack();
                return ['ok' => false, 'error' => 'INSUFFICIENT_ADVERTISER_BALANCE', 'available' => $avail];
            }
            $newAvail = round($avail - $amount, 4);
            $newResv  = round($resv + $amount, 4);
            $this->db->prepare("UPDATE advertiser_wallets SET available_balance=?, reserved_balance=?, updated_at=? WHERE advertiser_id=?")
                     ->execute([$newAvail, $newResv, date('Y-m-d H:i:s'), $advertiserId]);
            if ($ownTx) $this->db->commit();
            return ['ok' => true, 'available_balance' => $newAvail, 'reserved_balance' => $newResv];
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Release previously reserved funds back to available_balance.
     */
    public function releaseReservation(int $advertiserId, float $amount): array {
        $amount = round($amount, 4);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Release amount must be positive'];

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $wallet = $this->lockWallet($advertiserId);
            $avail = (float)$wallet['available_balance'];
            $resv  = (float)($wallet['reserved_balance'] ?? 0);
            if ($resv < $amount) {
                if ($ownTx) $this->db->rollBack();
                return ['ok' => false, 'error' => 'INSUFFICIENT_RESERVED_BALANCE', 'reserved' => $resv];
            }
            $newAvail = round($avail + $amount, 4);
            $newResv  = round($resv - $amount, 4);
            $this->db->prepare("UPDATE advertiser_wallets SET available_balance=?, reserved_balance=?, updated_at=? WHERE advertiser_id=?")
                     ->execute([$newAvail, $newResv, date('Y-m-d H:i:s'), $advertiserId]);
            if ($ownTx) $this->db->commit();
            return ['ok' => true, 'available_balance' => $newAvail, 'reserved_balance' => $newResv];
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Reconcile an advertiser's wallet (available_balance + reserved_balance) against the immutable double-entry ledger.
     * Credits to `adv_wallet:{id}` minus Debits from `adv_wallet:{id}` MUST equal `available_balance + reserved_balance`.
     */
    public function reconcileWallet(int $advertiserId): array {
        $account = 'adv_wallet:' . $advertiserId;
        $w = $this->ensureWallet($advertiserId);

        $crStmt = $this->db->prepare("SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE credit_account=? AND status='posted'");
        $crStmt->execute([$account]);
        $totalCredits = round((float)$crStmt->fetchColumn(), 4);

        $drStmt = $this->db->prepare("SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE debit_account=? AND status='posted'");
        $drStmt->execute([$account]);
        $totalDebits = round((float)$drStmt->fetchColumn(), 4);

        $ledgerBalance = round($totalCredits - $totalDebits, 4);
        $walletBalance = round((float)$w['available_balance'] + (float)($w['reserved_balance'] ?? 0), 4);
        $discrepancy   = round($walletBalance - $ledgerBalance, 4);

        return [
            'reconciled'       => abs($discrepancy) < 0.0001,
            'wallet_balance'   => $walletBalance,
            'available_balance'=> round((float)$w['available_balance'], 4),
            'reserved_balance' => round((float)($w['reserved_balance'] ?? 0), 4),
            'ledger_balance'   => $ledgerBalance,
            'total_credits'    => $totalCredits,
            'total_debits'     => $totalDebits,
            'discrepancy'      => $discrepancy,
        ];
    }
}
