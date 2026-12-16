<?php
require_once __DIR__ . '/CryptoVault.php';
require_once __DIR__ . '/AuditService.php';

/**
 * Enterprise Multi-Role Two-Factor Authentication Service.
 * Supports Admin, Affiliate, Advertiser, and Manager roles.
 * Features:
 * - RFC 6238 TOTP (Google Authenticator & Microsoft Authenticator compatible)
 * - AES-256-GCM encrypted secret storage (with transparent migration from legacy plaintext)
 * - OTP replay protection (single-use per time-step)
 * - Hashed backup recovery codes (Argon2/bcrypt via password_hash) + regeneration
 * - Trusted device tokens (SHA-256 hashed, 30-day expiry)
 * - Per-user & per-IP 2FA attempt rate limiting
 * - Suspicious login detection (new IP/country/UA) & security notifications
 * - Mandatory Admin 2FA + configurable mandatory Manager/Advertiser 2FA
 * - Recent authentication verification for sensitive changes
 */
class TwoFactorService {

    public const TRUSTED_DEVICE_COOKIE = 'ec_trusted_dev';
    public const TRUSTED_DEVICE_DAYS   = 30;
    public const MAX_ATTEMPTS_WINDOW   = 5;
    public const ATTEMPT_WINDOW_MINS   = 15;
    public const RECENT_AUTH_SECONDS   = 900; // 15 minutes

    private PDO $db;
    private bool $isSqlite;

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
        $this->isSqlite = ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
    }

    /**
     * Check whether 2FA is mandatory for a given role.
     * Admin 2FA is mandatory by default (configurable via setting, default '1').
     * Manager and Advertiser 2FA are configurable (default '0').
     */
    public function isRoleMandatory(string $role, ?callable $settingFn = null): bool {
        $get = $settingFn ?? function(string $k, string $d): string {
            if (!$this->isSqlite && function_exists('setting') && defined('DB_HOST')) {
                return (string)setting($k, $d);
            }
            try {
                $s = $this->db->prepare("SELECT setting_value FROM settings WHERE setting_key=? LIMIT 1");
                $s->execute([$k]);
                $v = $s->fetchColumn();
                return $v !== false ? (string)$v : $d;
            } catch (Exception $e) {
                return $d;
            }
        };
        return match ($role) {
            'admin'      => $get('enforce_2fa_admin', '1') === '1',
            'manager'    => $get('enforce_2fa_manager', '0') === '1',
            'advertiser' => $get('enforce_2fa_advertiser', '0') === '1',
            'affiliate'  => $get('enforce_2fa_affiliate', '0') === '1',
            default      => false,
        };
    }

    /**
     * Retrieve decrypted TOTP secret for a user (supports legacy plaintext seamlessly).
     */
    public function getDecryptedSecret(array $userRow): ?string {
        if (!empty($userRow['two_fa_secret_enc'])) {
            $dec = CryptoVault::decrypt((string)$userRow['two_fa_secret_enc']);
            if ($dec !== null && $dec !== '') return $dec;
        }
        if (!empty($userRow['two_fa_secret'])) {
            $raw = (string)$userRow['two_fa_secret'];
            if (CryptoVault::isEncrypted($raw)) {
                return CryptoVault::decrypt($raw);
            }
            return $raw; // Legacy plaintext — will be upgraded on next write
        }
        return null;
    }

    /**
     * Generate a new 160-bit Base32 TOTP secret (32 Base32 chars — stronger than 16 chars,
     * fully compatible with Google Authenticator & Microsoft Authenticator).
     */
    public static function generateSecret(int $length = 32): string {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= $chars[random_int(0, 31)];
        }
        return $secret;
    }

    /**
     * Compute TOTP code for a given secret and optional time step.
     */
    public static function computeCode(string $secret, ?int $timeStep = null): string {
        if (function_exists('totpCode')) {
            return totpCode($secret, $timeStep);
        }
        $time = $timeStep ?? (int)floor(time() / 30);
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret));
        $bin = '';
        foreach (str_split($b32) as $c) {
            $pos = strpos($chars, $c);
            if ($pos !== false) $bin .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bin, 8) as $chunk) {
            if (strlen($chunk) === 8) $key .= chr(bindec($chunk));
        }
        $msg = pack('N*', 0) . pack('N*', $time);
        $hmac = hash_hmac('sha1', $msg, $key, true);
        $offset = ord($hmac[19]) & 0x0f;
        $otp = ((ord($hmac[$offset]) & 0x7f) << 24
              | (ord($hmac[$offset + 1]) & 0xff) << 16
              | (ord($hmac[$offset + 2]) & 0xff) << 8
              | (ord($hmac[$offset + 3]) & 0xff)) % 1000000;
        return str_pad((string)$otp, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Verify a TOTP code with OTP replay protection (single-use per time-step).
     * Returns ['ok' => bool, 'error' => ?string, 'time_step' => ?int]
     */
    public function verifyTotpWithReplayGuard(int $userId, string $secret, string $code, int $window = 1, ?int $now = null): array {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) {
            return ['ok' => false, 'error' => 'Invalid 6-digit code format', 'time_step' => null];
        }

        $nowTs = $now ?? time();
        $currentStep = (int)floor($nowTs / 30);
        $matchedStep = null;

        for ($step = $currentStep - $window; $step <= $currentStep + $window; $step++) {
            $expected = self::computeCode($secret, $step);
            if (hash_equals($expected, $code)) {
                $matchedStep = $step;
                break;
            }
        }

        if ($matchedStep === null) {
            return ['ok' => false, 'error' => 'Invalid authenticator code', 'time_step' => null];
        }

        // Check replay table
        $chk = $this->db->prepare("SELECT id FROM user_2fa_used_tokens WHERE user_id=? AND time_step=? LIMIT 1");
        $chk->execute([$userId, $matchedStep]);
        if ($chk->fetch()) {
            return ['ok' => false, 'error' => 'OTP code already used (replay prevented)', 'time_step' => $matchedStep];
        }

        // Record used step (expires after 5 minutes)
        $expiresAt = date('Y-m-d H:i:s', $nowTs + 300);
        $codeHash = hash('sha256', $userId . ':' . $matchedStep . ':' . $code);
        try {
            $ins = $this->db->prepare("INSERT INTO user_2fa_used_tokens (user_id, time_step, code_hash, expires_at) VALUES (?,?,?,?)");
            $ins->execute([$userId, $matchedStep, $codeHash, $expiresAt]);
        } catch (PDOException $e) {
            // Unique constraint hit under race condition = replay
            return ['ok' => false, 'error' => 'OTP code already used (replay prevented)', 'time_step' => $matchedStep];
        }

        // Prune expired replay tokens best-effort
        try {
            $this->db->prepare("DELETE FROM user_2fa_used_tokens WHERE expires_at < ?")->execute([date('Y-m-d H:i:s', $nowTs)]);
        } catch (Exception $e) {}

        return ['ok' => true, 'error' => null, 'time_step' => $matchedStep];
    }

    /**
     * Enable 2FA for a user: encrypts secret, clears legacy plaintext, generates hashed recovery codes.
     * Returns ['ok' => bool, 'recovery_codes' => string[], 'error' => ?string]
     */
    public function enableForUser(int $userId, string $role, string $plainSecret, string $verificationCode): array {
        $verify = $this->verifyTotpWithReplayGuard($userId, $plainSecret, $verificationCode);
        if (!$verify['ok']) {
            return ['ok' => false, 'recovery_codes' => [], 'error' => $verify['error']];
        }

        $encrypted = CryptoVault::encrypt($plainSecret);
        $now = date('Y-m-d H:i:s');

        // Store encrypted secret and null out legacy plaintext column so no plaintext remains at rest
        $this->db->prepare("UPDATE users SET two_fa_secret_enc=?, two_fa_secret=NULL, two_fa_enabled=1, two_fa_confirmed_at=? WHERE id=?")
                 ->execute([$encrypted, $now, $userId]);

        $codes = $this->regenerateRecoveryCodes($userId, $role, false);

        (new AuditService($this->db))->log($userId, $role, '2fa.enabled', 'user', (string)$userId, ['two_fa_enabled' => 0], ['two_fa_enabled' => 1], 'User enrolled in 2FA');

        return ['ok' => true, 'recovery_codes' => $codes, 'error' => null];
    }

    /**
     * Disable 2FA for a user (requires valid TOTP or recovery code, and blocked if mandatory for role unless admin override).
     */
    public function disableForUser(int $userId, string $role, string $code, bool $adminOverride = false): array {
        if (!$adminOverride && $this->isRoleMandatory($role)) {
            return ['ok' => false, 'error' => '2FA is mandatory for your role and cannot be disabled.'];
        }

        $s = $this->db->prepare("SELECT * FROM users WHERE id=? LIMIT 1");
        $s->execute([$userId]);
        $u = $s->fetch();
        if (!$u || empty($u['two_fa_enabled'])) {
            return ['ok' => false, 'error' => '2FA is not enabled on this account.'];
        }

        if (!$adminOverride) {
            $secret = $this->getDecryptedSecret($u);
            $valid = false;
            if ($secret) {
                $res = $this->verifyTotpWithReplayGuard($userId, $secret, $code);
                $valid = $res['ok'];
            }
            if (!$valid) {
                $valid = $this->verifyAndConsumeRecoveryCode($userId, $code);
            }
            if (!$valid) {
                return ['ok' => false, 'error' => 'Invalid authenticator or recovery code.'];
            }
        }

        $this->db->prepare("UPDATE users SET two_fa_secret=NULL, two_fa_secret_enc=NULL, two_fa_enabled=0, two_fa_confirmed_at=NULL WHERE id=?")
                 ->execute([$userId]);
        $this->db->prepare("DELETE FROM user_2fa_recovery_codes WHERE user_id=?")->execute([$userId]);
        $this->db->prepare("DELETE FROM user_trusted_devices WHERE user_id=?")->execute([$userId]);

        (new AuditService($this->db))->log($userId, $role, '2fa.disabled', 'user', (string)$userId, ['two_fa_enabled' => 1], ['two_fa_enabled' => 0], $adminOverride ? 'Admin reset 2FA' : 'User disabled 2FA');

        return ['ok' => true, 'error' => null];
    }

    /**
     * Generate 10 high-entropy backup recovery codes (XXXX-XXXX), store only hashes, return plaintext once.
     */
    public function regenerateRecoveryCodes(int $userId, string $role = 'user', bool $audit = true): array {
        $this->db->prepare("DELETE FROM user_2fa_recovery_codes WHERE user_id=?")->execute([$userId]);

        $plainCodes = [];
        $ins = $this->db->prepare("INSERT INTO user_2fa_recovery_codes (user_id, code_hash) VALUES (?,?)");
        for ($i = 0; $i < 10; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(4)));
            $formatted = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
            $plainCodes[] = $formatted;
            $hash = password_hash($raw, PASSWORD_BCRYPT, ['cost' => 10]);
            $ins->execute([$userId, $hash]);
        }

        if ($audit) {
            (new AuditService($this->db))->log($userId, $role, '2fa.recovery_codes_regenerated', 'user', (string)$userId, null, ['codes_count' => 10], 'Recovery codes regenerated');
        }

        return $plainCodes;
    }

    /**
     * Verify a single-use recovery code and mark it consumed atomically.
     */
    public function verifyAndConsumeRecoveryCode(int $userId, string $inputCode): bool {
        $normalized = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $inputCode));
        if (strlen($normalized) !== 8) return false;

        $s = $this->db->prepare("SELECT id, code_hash FROM user_2fa_recovery_codes WHERE user_id=? AND used_at IS NULL");
        $s->execute([$userId]);
        $rows = $s->fetchAll();

        foreach ($rows as $row) {
            if (password_verify($normalized, $row['code_hash'])) {
                $upd = $this->db->prepare("UPDATE user_2fa_recovery_codes SET used_at=? WHERE id=? AND used_at IS NULL");
                $upd->execute([date('Y-m-d H:i:s'), $row['id']]);
                return $upd->rowCount() === 1;
            }
        }
        return false;
    }

    public function countRemainingRecoveryCodes(int $userId): int {
        $s = $this->db->prepare("SELECT COUNT(*) FROM user_2fa_recovery_codes WHERE user_id=? AND used_at IS NULL");
        $s->execute([$userId]);
        return (int)$s->fetchColumn();
    }

    /**
     * Rate-limit 2FA verification attempts per user and IP.
     */
    public function isRateLimited(int $userId, string $ip): bool {
        $cutoff = date('Y-m-d H:i:s', time() - (self::ATTEMPT_WINDOW_MINS * 60));
        $s = $this->db->prepare("SELECT COUNT(*) FROM user_2fa_attempts WHERE (user_id=? OR ip=?) AND success=0 AND attempted_at >= ?");
        $s->execute([$userId, $ip, $cutoff]);
        return (int)$s->fetchColumn() >= self::MAX_ATTEMPTS_WINDOW;
    }

    public function recordAttempt(int $userId, string $ip, bool $success): void {
        try {
            $this->db->prepare("INSERT INTO user_2fa_attempts (user_id, ip, success, attempted_at) VALUES (?,?,?,?)")
                     ->execute([$userId, $ip, $success ? 1 : 0, date('Y-m-d H:i:s')]);
        } catch (Exception $e) {}
    }

    /**
     * Full login 2FA verification (supports TOTP or recovery code, enforces rate limit & replay protection).
     */
    public function verifyLoginChallenge(int $userId, string $code, string $ip): array {
        if ($this->isRateLimited($userId, $ip)) {
            return ['ok' => false, 'method' => null, 'error' => 'Too many failed 2FA attempts. Please wait 15 minutes.'];
        }

        $s = $this->db->prepare("SELECT * FROM users WHERE id=? LIMIT 1");
        $s->execute([$userId]);
        $u = $s->fetch();
        if (!$u || empty($u['two_fa_enabled'])) {
            return ['ok' => false, 'method' => null, 'error' => '2FA not enabled'];
        }

        // Transparently migrate legacy plaintext secret to encrypted secret
        if (!empty($u['two_fa_secret']) && empty($u['two_fa_secret_enc'])) {
            try {
                $enc = CryptoVault::encrypt((string)$u['two_fa_secret']);
                $this->db->prepare("UPDATE users SET two_fa_secret_enc=?, two_fa_secret=NULL WHERE id=?")->execute([$enc, $userId]);
                $u['two_fa_secret_enc'] = $enc;
            } catch (Exception $e) {}
        }

        $secret = $this->getDecryptedSecret($u);
        $trimmed = trim($code);

        // Try 6-digit TOTP first
        if (preg_match('/^\d{6}$/', preg_replace('/\s+/', '', $trimmed)) && $secret) {
            $res = $this->verifyTotpWithReplayGuard($userId, $secret, $trimmed);
            $this->recordAttempt($userId, $ip, $res['ok']);
            if ($res['ok']) {
                return ['ok' => true, 'method' => 'totp', 'error' => null];
            }
            return ['ok' => false, 'method' => 'totp', 'error' => $res['error']];
        }

        // Fallback: try 8-char recovery code
        if ($this->verifyAndConsumeRecoveryCode($userId, $trimmed)) {
            $this->recordAttempt($userId, $ip, true);
            (new AuditService($this->db))->log($userId, (string)$u['role'], '2fa.recovery_code_used', 'user', (string)$userId, null, ['ip' => $ip], 'Login verified via backup recovery code');
            return ['ok' => true, 'method' => 'recovery_code', 'error' => null];
        }

        $this->recordAttempt($userId, $ip, false);
        return ['ok' => false, 'method' => null, 'error' => 'Invalid authenticator or recovery code.'];
    }

    /**
     * Trusted Device Management
     */
    public function createTrustedDevice(int $userId, string $ip, string $ua, string $label = ''): string {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + (self::TRUSTED_DEVICE_DAYS * 86400));
        if ($label === '') {
            $parsed = function_exists('parseUserAgent') ? parseUserAgent($ua) : ['browser' => 'Browser', 'os' => 'Device'];
            $label = trim(($parsed['browser'] ?? 'Browser') . ' on ' . ($parsed['os'] ?? 'Device'));
        }
        $this->db->prepare("INSERT INTO user_trusted_devices (user_id, token_hash, device_label, ip, user_agent, expires_at, last_used_at) VALUES (?,?,?,?,?,?,?)")
                 ->execute([$userId, $tokenHash, substr($label, 0, 191), $ip, substr($ua, 0, 512), $expiresAt, date('Y-m-d H:i:s')]);
        return $rawToken;
    }

    public function isTrustedDevice(int $userId, ?string $rawToken): bool {
        if (!$rawToken || strlen($rawToken) < 32) return false;
        $tokenHash = hash('sha256', $rawToken);
        $s = $this->db->prepare("SELECT id FROM user_trusted_devices WHERE user_id=? AND token_hash=? AND expires_at > ? LIMIT 1");
        $s->execute([$userId, $tokenHash, date('Y-m-d H:i:s')]);
        $row = $s->fetch();
        if ($row) {
            $this->db->prepare("UPDATE user_trusted_devices SET last_used_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $row['id']]);
            return true;
        }
        return false;
    }

    public function listTrustedDevices(int $userId): array {
        $s = $this->db->prepare("SELECT id, device_label, ip, expires_at, last_used_at, created_at FROM user_trusted_devices WHERE user_id=? AND expires_at > ? ORDER BY last_used_at DESC");
        $s->execute([$userId, date('Y-m-d H:i:s')]);
        return $s->fetchAll();
    }

    public function revokeTrustedDevice(int $userId, int $deviceId): bool {
        $s = $this->db->prepare("DELETE FROM user_trusted_devices WHERE id=? AND user_id=?");
        $s->execute([$deviceId, $userId]);
        return $s->rowCount() > 0;
    }

    public function revokeAllTrustedDevices(int $userId): int {
        $s = $this->db->prepare("DELETE FROM user_trusted_devices WHERE user_id=?");
        $s->execute([$userId]);
        return $s->rowCount();
    }

    /**
     * Detect suspicious login (new IP compared to last_login_ip) and trigger security notification.
     */
    public function detectSuspiciousLogin(array $userRow, string $currentIp, string $ua): bool {
        $lastIp = (string)($userRow['last_login_ip'] ?? '');
        if ($lastIp !== '' && $lastIp !== $currentIp) {
            if (function_exists('notify')) {
                notify(
                    (int)$userRow['id'],
                    'New Login Detected',
                    "Sign-in from new IP {$currentIp} (previous IP: {$lastIp}). If this wasn't you, change your password and revoke trusted devices immediately.",
                    'warning'
                );
            }
            (new AuditService($this->db))->log(
                (int)$userRow['id'],
                (string)($userRow['role'] ?? 'user'),
                'security.suspicious_login',
                'user',
                (string)$userRow['id'],
                ['ip' => $lastIp],
                ['ip' => $currentIp, 'ua' => substr($ua, 0, 200)],
                'Login from unrecognized IP address'
            );
            return true;
        }
        return false;
    }

    /**
     * Check whether the user authenticated recently enough for sensitive changes.
     */
    public static function hasRecentAuth(?int $sessionAuthAt = null, int $maxAgeSeconds = self::RECENT_AUTH_SECONDS): bool {
        $ts = $sessionAuthAt ?? (int)($_SESSION['auth_verified_at'] ?? 0);
        return $ts > 0 && (time() - $ts) <= $maxAgeSeconds;
    }
}
