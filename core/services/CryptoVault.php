<?php
/**
 * Enterprise AES-256-GCM Secret Vault.
 * Encrypts sensitive secrets at rest (2FA TOTP seeds, crypto payout API keys).
 * Never stores plaintext secrets in the database.
 */
class CryptoVault {

    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'ecv1:';
    private static bool $fallbackWarned = false;

    /**
     * Derive a 32-byte encryption key from APP_KEY / ENCRYPTION_KEY / config constants.
     */
    private static function deriveKey(?string $overrideKey = null): string {
        if ($overrideKey !== null && $overrideKey !== '') {
            return hash('sha256', $overrideKey, true);
        }
        $envKey = getenv('EDGECASH_APP_KEY') ?: getenv('APP_KEY') ?: '';
        if ($envKey !== '') {
            return hash('sha256', $envKey, true);
        }
        if (defined('APP_KEY') && APP_KEY !== '') {
            return hash('sha256', (string)APP_KEY, true);
        }
        // Deterministic installation-bound fallback derived from config constants (never hardcoded public literal alone)
        if (!self::$fallbackWarned) {
            self::$fallbackWarned = true;
            error_log('[CryptoVault] WARNING: APP_KEY / EDGECASH_APP_KEY is not configured; using installation-bound fallback key. Configure a 32+ byte APP_KEY in production.');
        }
        $material = (defined('DB_NAME') ? DB_NAME : 'edgecash')
            . '|' . (defined('DB_USER') ? DB_USER : 'local')
            . '|' . (defined('DB_PASS') ? DB_PASS : '')
            . '|' . (defined('SITE_URL') ? SITE_URL : '')
            . '|edgecash-vault-v1';
        return hash('sha256', $material, true);
    }

    /**
     * Inspect key configuration and strength without EVER returning key material.
     */
    public static function getKeyStatus(?string $overrideKey = null): array {
        if ($overrideKey !== null && $overrideKey !== '') {
            $len = strlen($overrideKey);
            return ['configured' => true, 'source' => 'override', 'byte_length' => $len, 'strong' => $len >= 32, 'using_fallback' => false];
        }
        $envKey = getenv('EDGECASH_APP_KEY') ?: getenv('APP_KEY') ?: '';
        if ($envKey !== '') {
            $len = strlen($envKey);
            return ['configured' => true, 'source' => 'env', 'byte_length' => $len, 'strong' => $len >= 32, 'using_fallback' => false];
        }
        if (defined('APP_KEY') && APP_KEY !== '') {
            $len = strlen((string)APP_KEY);
            return ['configured' => true, 'source' => 'config', 'byte_length' => $len, 'strong' => $len >= 32, 'using_fallback' => false];
        }
        return ['configured' => false, 'source' => 'fallback', 'byte_length' => 0, 'strong' => false, 'using_fallback' => true];
    }

    public static function validateKeyStrength(?string $overrideKey = null): bool {
        $st = self::getKeyStatus($overrideKey);
        return $st['configured'] && $st['strong'];
    }

    public static function encrypt(string $plaintext, ?string $overrideKey = null): string {
        if ($plaintext === '') return '';
        $key = self::deriveKey($overrideKey);
        $ivLen = openssl_cipher_iv_length(self::CIPHER);
        $iv = random_bytes($ivLen);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('CryptoVault encryption failed');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(?string $encoded, ?string $overrideKey = null): ?string {
        if ($encoded === null || $encoded === '') return null;
        if (!str_starts_with($encoded, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(substr($encoded, strlen(self::PREFIX)), true);
        if ($raw === false) return null;
        $ivLen = openssl_cipher_iv_length(self::CIPHER);
        if (strlen($raw) < $ivLen + 16 + 1) return null;

        $iv = substr($raw, 0, $ivLen);
        $tag = substr($raw, $ivLen, 16);
        $ciphertext = substr($raw, $ivLen + 16);

        $key = self::deriveKey($overrideKey);
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plaintext === false ? null : $plaintext;
    }

    public static function isEncrypted(?string $value): bool {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }
}
