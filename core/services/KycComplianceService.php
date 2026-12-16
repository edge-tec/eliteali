<?php
/**
 * KycComplianceService — Affiliate KYC Identity/Business Verification, Tax Forms (W-9/W-8BEN/VAT)
 * and Payout Holdback Period Enforcement.
 */
require_once __DIR__ . '/../migrations/v20261204_01_enterprise_pro_ultra.php';

class KycComplianceService
{
    private PDO $db;
    private string $uploadDir;
    private ?string $customUploadDir;
    public const MAX_DOC_BYTES = 8388608; // 8 MB

    public function __construct(?PDO $pdo = null, ?string $uploadDir = null)
    {
        $this->db = $pdo ?? db();
        try { run_migration_v20261204_01($this->db); } catch (Throwable $e) {}
        $this->customUploadDir = $uploadDir !== null ? rtrim($uploadDir, '/') : null;
        $this->uploadDir = $this->customUploadDir ?? rtrim(__DIR__ . '/../../uploads/kyc', '/');
    }

    public static function validateDocumentBytes(string $origName, string $bytes): array
    {
        if (strlen($bytes) === 0) return ['ok' => false, 'error' => 'Uploaded document is empty.'];
        if (strlen($bytes) > self::MAX_DOC_BYTES) return ['ok' => false, 'error' => 'Document exceeds 8 MB limit.'];
        if (str_contains($origName, '..') || str_contains($origName, '/') || str_contains($origName, '\\')) {
            return ['ok' => false, 'error' => 'Invalid filename.'];
        }
        $parts = explode('.', strtolower($origName));
        foreach (array_slice($parts, 1) as $part) {
            if (in_array($part, ['php', 'phtml', 'phar', 'sh', 'exe', 'js', 'html', 'svg', 'htaccess'], true)) {
                return ['ok' => false, 'error' => 'Disallowed file extension blocked.'];
            }
        }
        if (stripos($bytes, '<?php') !== false || stripos($bytes, '<?=') !== false) {
            return ['ok' => false, 'error' => 'Executable payload detected in upload.'];
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) return ['ok' => true, 'ext' => 'png', 'mime' => 'image/png'];
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) return ['ok' => true, 'ext' => 'jpg', 'mime' => 'image/jpeg'];
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') return ['ok' => true, 'ext' => 'webp', 'mime' => 'image/webp'];
        if (str_starts_with($bytes, '%PDF-')) return ['ok' => true, 'ext' => 'pdf', 'mime' => 'application/pdf'];
        return ['ok' => false, 'error' => 'Only valid PNG, JPG, WebP, or PDF documents are accepted.'];
    }

    /**
     * Store a validated KYC document in the first writable private KYC directory.
     */
    private function storeValidatedDocument(int $userId, string $side, array $fileInfo): array
    {
        $val = self::validateDocumentBytes((string)($fileInfo['name'] ?? 'doc.bin'), (string)$fileInfo['bytes']);
        if (!$val['ok']) return $val;

        $safeName = 'kyc_u' . $userId . '_' . $side . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $val['ext'];
        $appRoot  = realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2);

        $candidates = [];
        if ($this->customUploadDir !== null) {
            $candidates[] = ['dir' => $this->customUploadDir, 'prefix' => 'custom://'];
        } else {
            $candidates[] = ['dir' => $appRoot . '/uploads/kyc', 'prefix' => 'uploads/kyc/'];
            $candidates[] = ['dir' => $appRoot . '/storage/kyc', 'prefix' => 'storage/kyc/'];
            $candidates[] = ['dir' => rtrim(sys_get_temp_dir(), '/') . '/edgecash_kyc', 'prefix' => 'tmp://edgecash_kyc/'];
        }

        foreach ($candidates as $cand) {
            $dir = $cand['dir'];
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            if (!is_writable($dir)) {
                @chmod($dir, 0775);
            }
            if (is_dir($dir) && is_writable($dir)) {
                $dest = $dir . '/' . $safeName;
                if (@file_put_contents($dest, $fileInfo['bytes']) !== false) {
                    @chmod($dest, 0640);
                    return ['ok' => true, 'path' => $cand['prefix'] . $safeName];
                }
            }
        }
        return ['ok' => false, 'error' => 'Could not store uploaded KYC document. Please contact support or verify server write permissions on uploads/kyc and storage/kyc.'];
    }

    /**
     * Safely resolve a stored KYC document path strictly inside allowed private KYC directories.
     */
    public function resolveDocumentPath(string $storedPath): ?string
    {
        $storedPath = trim($storedPath);
        if ($storedPath === '' || str_contains($storedPath, '..')) return null;

        $appRoot = realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2);
        $allowedDirs = [];
        if ($this->customUploadDir !== null) {
            $rd = realpath($this->customUploadDir);
            if ($rd) $allowedDirs[] = $rd;
        }
        foreach ([$appRoot . '/uploads/kyc', $appRoot . '/storage/kyc', rtrim(sys_get_temp_dir(), '/') . '/edgecash_kyc'] as $d) {
            $rd = realpath($d);
            if ($rd) $allowedDirs[] = $rd;
        }

        if (str_starts_with($storedPath, 'custom://') && $this->customUploadDir !== null) {
            $abs = realpath($this->customUploadDir . '/' . basename(substr($storedPath, 9)));
        } elseif (str_starts_with($storedPath, 'tmp://edgecash_kyc/')) {
            $abs = realpath(rtrim(sys_get_temp_dir(), '/') . '/edgecash_kyc/' . basename(substr($storedPath, 19)));
        } else {
            $abs = realpath($appRoot . '/' . ltrim($storedPath, '/'));
        }

        if (!$abs || !is_file($abs)) return null;
        foreach ($allowedDirs as $base) {
            if (str_starts_with($abs, $base . DIRECTORY_SEPARATOR)) {
                return $abs;
            }
        }
        return null;
    }

    public function submitKyc(int $userId, array $data, ?array $fileInfo = null, ?array $backFileInfo = null, ?array $selfieFileInfo = null): array
    {
        $accountType = in_array($data['account_type'] ?? '', ['individual', 'company'], true) ? $data['account_type'] : 'individual';
        $legalName   = trim((string)($data['legal_name'] ?? ''));
        $country     = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($data['country'] ?? 'US')), 0, 2)) ?: 'US';
        $taxForm     = in_array($data['tax_form_type'] ?? '', ['W-9', 'W-8BEN', 'W-8BEN-E', 'VAT', 'OTHER'], true) ? $data['tax_form_type'] : 'W-8BEN';
        $taxIdRaw    = trim((string)($data['tax_id'] ?? ''));
        $idType      = in_array($data['id_type'] ?? '', ['national_id', 'passport', 'drivers_license', 'business_reg'], true) ? $data['id_type'] : 'national_id';
        $address     = trim((string)($data['address'] ?? ''));

        if ($legalName === '' || strlen($legalName) < 2) {
            return ['ok' => false, 'error' => 'Full legal name / business name is required.'];
        }

        // Block duplicate submission if one is already pending review
        try {
            $pend = $this->db->prepare("SELECT id FROM affiliate_kyc_submissions WHERE user_id=? AND status='pending' LIMIT 1");
            $pend->execute([$userId]);
            if ($pend->fetch()) {
                return ['ok' => false, 'error' => 'You already have a KYC verification pending review. Please wait for approval.'];
            }
        } catch (Throwable $e) {}

        $requiresBackSide = in_array($idType, ['national_id', 'drivers_license'], true);
        if (!$fileInfo || empty($fileInfo['bytes'])) {
            return ['ok' => false, 'error' => $requiresBackSide
                ? 'Please upload the FRONT side image of your National ID Card or Driving License.'
                : 'Please upload a clear photo/scan of your Passport (PNG, JPG, WebP, or PDF).'];
        }
        if ($requiresBackSide && (!$backFileInfo || empty($backFileInfo['bytes']))) {
            return ['ok' => false, 'error' => 'Please upload BOTH Front Side and Back Side images of your National ID Card or Driving License.'];
        }
        if (!$selfieFileInfo || empty($selfieFileInfo['bytes'])) {
            return ['ok' => false, 'error' => 'Please upload a clear Selfie photo (PNG, JPG, or WebP) for identity verification.'];
        }
        $selfieCheck = self::validateDocumentBytes((string)($selfieFileInfo['name'] ?? 'selfie.bin'), (string)$selfieFileInfo['bytes']);
        if (!$selfieCheck['ok']) {
            return $selfieCheck;
        }
        if (($selfieCheck['ext'] ?? '') === 'pdf') {
            return ['ok' => false, 'error' => 'Selfie must be an image file (PNG, JPG, or WebP), not a PDF.'];
        }

        $frontStored = $this->storeValidatedDocument($userId, 'front', $fileInfo);
        if (!$frontStored['ok']) return $frontStored;
        $docRelPath = $frontStored['path'];

        $docBackRelPath = null;
        if ($backFileInfo && !empty($backFileInfo['bytes'])) {
            $backStored = $this->storeValidatedDocument($userId, 'back', $backFileInfo);
            if (!$backStored['ok']) {
                // Clean up front file if back validation/storage fails
                $fAbs = $this->resolveDocumentPath($docRelPath);
                if ($fAbs) @unlink($fAbs);
                return $backStored;
            }
            $docBackRelPath = $backStored['path'];
        }

        $selfieStored = $this->storeValidatedDocument($userId, 'selfie', $selfieFileInfo);
        if (!$selfieStored['ok']) {
            $fAbs = $this->resolveDocumentPath($docRelPath);
            if ($fAbs) @unlink($fAbs);
            if ($docBackRelPath) {
                $bAbs = $this->resolveDocumentPath($docBackRelPath);
                if ($bAbs) @unlink($bAbs);
            }
            return $selfieStored;
        }
        $selfieRelPath = $selfieStored['path'];

        $taxLast4 = $taxIdRaw !== '' ? substr(preg_replace('/\s+/', '', $taxIdRaw), -4) : null;
        $taxEnc   = null;
        if ($taxIdRaw !== '') {
            if (file_exists(__DIR__ . '/CryptoVault.php')) {
                require_once __DIR__ . '/CryptoVault.php';
                try { $taxEnc = CryptoVault::encrypt($taxIdRaw); } catch (Throwable $e) { $taxEnc = base64_encode($taxIdRaw); }
            } else {
                $taxEnc = base64_encode($taxIdRaw);
            }
        }

        $now = date('Y-m-d H:i:s');
        $st = $this->db->prepare(
            "INSERT INTO affiliate_kyc_submissions
             (user_id, account_type, legal_name, country, tax_form_type, tax_id_last4, tax_id_enc, id_type, document_path, document_back_path, selfie_path, address, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)"
        );
        $st->execute([$userId, $accountType, substr($legalName, 0, 190), $country, $taxForm, $taxLast4, $taxEnc, $idType, $docRelPath, $docBackRelPath, $selfieRelPath, substr($address, 0, 1000), $now, $now]);
        $subId = (int)$this->db->lastInsertId();

        try {
            $this->db->prepare("UPDATE users SET kyc_status='pending' WHERE id=?")->execute([$userId]);
        } catch (Throwable $e) {}

        // Notify admins best-effort
        try {
            if (function_exists('notify')) {
                $admins = $this->db->query("SELECT id FROM users WHERE role='admin' AND status='active'")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($admins as $aid) {
                    notify((int)$aid, 'New KYC Verification Submitted', "Affiliate #{$userId} ({$legalName}) submitted {$taxForm} / {$idType} for review.", 'info', '/admin/kyc');
                }
            }
        } catch (Throwable $e) {}

        return ['ok' => true, 'id' => $subId];
    }

    public function reviewKyc(int $submissionId, string $decision, int $reviewerId, string $notes = '', ?array $reviewerUser = null): array
    {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            return ['ok' => false, 'error' => 'Invalid KYC review decision.'];
        }
        $st = $this->db->prepare("SELECT * FROM affiliate_kyc_submissions WHERE id=? LIMIT 1");
        $st->execute([$submissionId]);
        $sub = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sub) return ['ok' => false, 'error' => 'KYC submission not found.'];

        $now = date('Y-m-d H:i:s');
        $this->db->prepare(
            "UPDATE affiliate_kyc_submissions SET status=?, reviewer_id=?, review_notes=?, reviewed_at=?, updated_at=? WHERE id=?"
        )->execute([$decision, $reviewerId, substr(trim($notes), 0, 500), $now, $now, $submissionId]);

        $uid = (int)$sub['user_id'];
        try {
            $this->db->prepare("UPDATE users SET kyc_status=? WHERE id=?")->execute([$decision, $uid]);
        } catch (Throwable $e) {}

        if (function_exists('notify')) {
            $title = $decision === 'approved' ? 'KYC Verification Approved' : 'KYC Verification Needs Update';
            $msg   = $decision === 'approved'
                ? 'Your identity and tax compliance verification has been approved. Payouts are unlocked.'
                : ('Your KYC submission was declined: ' . ($notes ?: 'Please re-upload valid documentation.'));
            notify($uid, $title, $msg, $decision === 'approved' ? 'success' : 'warning', '/affiliate/kyc');
        }
        if ($reviewerUser && function_exists('managerAuditLog')) {
            managerAuditLog($reviewerUser, 'kyc.' . $decision, 'affiliate_kyc', $submissionId, ['status' => $sub['status']], ['status' => $decision, 'user_id' => $uid], $notes ?: "KYC {$decision}");
        }
        return ['ok' => true, 'user_id' => $uid, 'status' => $decision];
    }

    /**
     * Compute real balance, payout holdback (unmatured recent approved conversions),
     * matured withdrawable amount, and KYC status.
     */
    public function getWithdrawableSummary(int $userId): array
    {
        $uStmt = $this->db->prepare("SELECT id, balance, kyc_status, payout_hold_days FROM users WHERE id=? LIMIT 1");
        $uStmt->execute([$userId]);
        $u = $uStmt->fetch(PDO::FETCH_ASSOC) ?: ['balance' => 0, 'kyc_status' => 'unverified', 'payout_hold_days' => null];

        $balance   = (float)($u['balance'] ?? 0);
        $kycStatus = (string)($u['kyc_status'] ?? 'unverified');
        $globalHold = function_exists('setting') ? (int)setting('default_payout_hold_days', '0') : 0;
        $holdDays   = $u['payout_hold_days'] !== null && $u['payout_hold_days'] !== '' ? (int)$u['payout_hold_days'] : $globalHold;
        $holdDays   = max(0, min(90, $holdDays));

        $heldAmount = 0.0;
        if ($holdDays > 0) {
            $cutoff = date('Y-m-d H:i:s', time() - $holdDays * 86400);
            try {
                $hs = $this->db->prepare("SELECT COALESCE(SUM(payout),0) FROM conversions WHERE affiliate_id=? AND status='approved' AND created_at > ?");
                $hs->execute([$userId, $cutoff]);
                $heldAmount = min($balance, (float)$hs->fetchColumn());
            } catch (Throwable $e) {}
        }

        $kycRequired = !function_exists('setting') || setting('kyc_required_for_payout', '1') === '1';
        $matured     = max(0.0, round($balance - $heldAmount, 4));

        return [
            'total_balance'        => $balance,
            'hold_days'            => $holdDays,
            'held_balance'         => round($heldAmount, 4),
            'withdrawable_balance' => $matured,
            'kyc_status'           => $kycStatus,
            'kyc_required'         => $kycRequired,
            'kyc_ok'               => !$kycRequired || $kycStatus === 'approved',
        ];
    }

    public function canWithdraw(int $userId, float $requestedAmount): array
    {
        $sum = $this->getWithdrawableSummary($userId);
        if (!$sum['kyc_ok']) {
            return ['ok' => false, 'error' => 'KYC verification is required to unlock payments. Please submit your National ID Card, Passport, or Driving License first.', 'summary' => $sum];
        }
        if ($sum['hold_days'] > 0 && $requestedAmount > ($sum['withdrawable_balance'] + 0.0001)) {
            return [
                'ok'      => false,
                'error'   => sprintf('Payout holdback active (%d days): only $%.2f is matured for withdrawal ($%.2f still in holdback window).', $sum['hold_days'], $sum['withdrawable_balance'], $sum['held_balance']),
                'summary' => $sum,
            ];
        }
        return ['ok' => true, 'summary' => $sum];
    }
}
