<?php

function db(): PDO {
    static $pdo = null;
    static $tzSet = false;
    
    if (!$pdo) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            die(json_encode(['error' => 'Database connection failed']));
        }
    }
    
    // Apply globally configured timezone to PHP and MySQL session
    if (!$tzSet) {
        $tzSet = true;
        try {
            // Fetch directly to avoid circular call to setting()
            $stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key='timezone'");
            $tz = $stmt->fetchColumn();
            if ($tz) {
                date_default_timezone_set($tz);
                $dt = new DateTime('now', new DateTimeZone($tz));
                $offset = $dt->format('P'); // e.g. +02:00
                $pdo->exec("SET time_zone = '" . $offset . "'");
            }
        } catch (Exception $e) {
            // Ignore (e.g. during install when table doesn't exist)
        }
    }
    
    return $pdo;
}
function normalizeRedirectUrl(?string $url): string {
    $url = trim((string)$url);
    $url = str_replace(["\r", "\n", "\0"], '', $url);
    if ($url === '') {
        return '';
    }
    $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^(javascript|data|vbscript):#i', $url)) {
        return '';
    }
    if (!preg_match('#^https?://#i', $url)) {
        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        } else {
            $url = 'https://' . ltrim($url, '/');
        }
    }
    return $url;
}

function getTrackingDomain(): string {
    $domain = trim((string)setting('global_tracking_domain', ''));
    if ($domain !== '') {
        $domain = rtrim($domain, '/');
        if (!preg_match('#^https?://#i', $domain)) {
            $domain = 'https://' . ltrim($domain, '/');
        }
        return $domain;
    }
    return defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
}

function getLandingDomain(): string {
    $domain = trim((string)setting('global_landing_domain', ''));
    if ($domain !== '') {
        $domain = rtrim($domain, '/');
        if (!preg_match('#^https?://#i', $domain)) {
            $domain = 'https://' . ltrim($domain, '/');
        }
        return $domain;
    }
    return defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
}

function setting(string $key, $default = null) {
    if (!isset($GLOBALS['_ec_settings_cache']) || !is_array($GLOBALS['_ec_settings_cache'])) {
        $GLOBALS['_ec_settings_cache'] = [];
    }
    if (!array_key_exists($key, $GLOBALS['_ec_settings_cache'])) {
        try {
            $s = db()->prepare("SELECT setting_value FROM settings WHERE setting_key=?");
            $s->execute([$key]);
            $row = $s->fetch();
            $GLOBALS['_ec_settings_cache'][$key] = $row ? $row['setting_value'] : $default;
        } catch (Exception $e) {
            return $default;
        }
    }
    return $GLOBALS['_ec_settings_cache'][$key];
}

/** Bust the in-process settings cache for a specific key (or all keys if null). */
function clearSettingCache(?string $key = null): void {
    if ($key === null) {
        $GLOBALS['_ec_settings_cache'] = [];
    } elseif (isset($GLOBALS['_ec_settings_cache']) && is_array($GLOBALS['_ec_settings_cache'])) {
        unset($GLOBALS['_ec_settings_cache'][$key]);
    }
}

function updateSetting(string $key, $value): void {
    $s = db()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=?");
    $s->execute([$key, $value, $value]);
    if (!isset($GLOBALS['_ec_settings_cache']) || !is_array($GLOBALS['_ec_settings_cache'])) {
        $GLOBALS['_ec_settings_cache'] = [];
    }
    $GLOBALS['_ec_settings_cache'][$key] = $value;
}

function startSecureSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.cookie_httponly', '1');
    if (PHP_VERSION_ID >= 70300) {
        @session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_start();
}

function sendSecurityHeaders(): void {
    if (headers_sent()) return;
    @header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    if ($isHttps) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function currentUser(): ?array {
    if (!isset($_SESSION['user_id'])) return null;
    static $user = null;
    $sessionUid = (int)$_SESSION['user_id'];
    if (!$user || (int)$user['id'] !== $sessionUid) {
        // When an admin/manager is impersonating an account, allow viewing even if status is pending/suspended
        if (!empty($_SESSION['impersonated_by'])) {
            $s = db()->prepare("SELECT * FROM users WHERE id=? LIMIT 1");
        } else {
            $s = db()->prepare("SELECT * FROM users WHERE id=? AND status='active' LIMIT 1");
        }
        $s->execute([$sessionUid]);
        $user = $s->fetch() ?: null;
    }
    // Bump last_activity at most once per 60s per session
    if ($user && (empty($_SESSION['last_activity_ping']) || time() - (int)$_SESSION['last_activity_ping'] > 60)) {
        $_SESSION['last_activity_ping'] = time();
        try {
            db()->prepare("UPDATE users SET last_activity=NOW() WHERE id=?")->execute([$user['id']]);
        } catch (PDOException $e) {
            // Lazy-create the column if it's missing
            try { db()->exec("ALTER TABLE users ADD COLUMN last_activity DATETIME NULL DEFAULT NULL"); } catch (Exception $e2) {}
            try { db()->prepare("UPDATE users SET last_activity=NOW() WHERE id=?")->execute([$user['id']]); } catch (Exception $e2) {}
        }
    }
    return $user;
}

function requireLogin(string $role = ''): array {
    $user = currentUser();
    if (!$user) {
        header('Location: ' . SITE_URL . '/?login=1');
        exit;
    }
    if ($role && $user['role'] !== $role && $user['role'] !== 'admin') {
        header('Location: ' . SITE_URL . '/');
        exit;
    }
    return $user;
}

function requireRole(string ...$roles): array {
    $user = currentUser();
    if (!$user) {
        header('Location: ' . SITE_URL . '/?login=1');
        exit;
    }
    if ($user['role'] === 'admin') return $user;
    if (!in_array($user['role'], $roles)) {
        header('Location: ' . SITE_URL . '/');
        exit;
    }
    return $user;
}

function redirect(string $path): void {
    header('Location: ' . SITE_URL . $path);
    exit;
}

function e($str): string {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function flash(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function getFlash(): ?array {
    if (isset($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $f;
    }
    return null;
}

function generateId(int $len = 16): string {
    return bin2hex(random_bytes($len / 2));
}

function getClientIP(): string {
    $keys = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'];
    foreach ($keys as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = trim(explode(',', $_SERVER[$k])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function getGeoData(string $ip): array {
    $default = ['country' => 'XX', 'country_name' => 'Unknown', 'city' => 'Unknown', 'region' => 'Unknown', 'isp' => 'Unknown'];
    try {
        $url = "http://ip-api.com/json/{$ip}?fields=status,country,countryCode,regionName,city,isp";
        $ctx = stream_context_create(['http' => ['timeout' => 3]]);
        $res = @file_get_contents($url, false, $ctx);
        if ($res) {
            $data = json_decode($res, true);
            if ($data && $data['status'] === 'success') {
                return [
                    'country' => $data['countryCode'] ?? 'XX',
                    'country_name' => $data['country'] ?? 'Unknown',
                    'city' => $data['city'] ?? 'Unknown',
                    'region' => $data['regionName'] ?? 'Unknown',
                    'isp' => $data['isp'] ?? 'Unknown',
                ];
            }
        }
    } catch (Exception $e) {}
    return $default;
}

function parseUserAgent(string $ua): array {
    $device = 'desktop';
    if (preg_match('/Mobile|Android|iPhone|iPad|iPod|BlackBerry|Windows Phone/i', $ua)) {
        $device = preg_match('/iPad|Tablet/i', $ua) ? 'tablet' : 'mobile';
    }

    $os = 'Unknown';
    if (preg_match('/Windows NT/i', $ua)) $os = 'Windows';
    elseif (preg_match('/Mac OS X/i', $ua)) $os = 'macOS';
    elseif (preg_match('/Android/i', $ua)) $os = 'Android';
    elseif (preg_match('/iPhone|iPad|iPod/i', $ua)) $os = 'iOS';
    elseif (preg_match('/Linux/i', $ua)) $os = 'Linux';

    $browser = 'Unknown';
    if (preg_match('/Chrome\/[\d.]+/i', $ua)) $browser = 'Chrome';
    elseif (preg_match('/Firefox\/[\d.]+/i', $ua)) $browser = 'Firefox';
    elseif (preg_match('/Safari\/[\d.]+/i', $ua) && !preg_match('/Chrome/i', $ua)) $browser = 'Safari';
    elseif (preg_match('/MSIE|Trident/i', $ua)) $browser = 'IE';
    elseif (preg_match('/Edge\/[\d.]+/i', $ua)) $browser = 'Edge';
    elseif (preg_match('/OPR\/[\d.]+/i', $ua)) $browser = 'Opera';

    // Device name (brand) and model extraction
    $device_name  = '';
    $device_model = '';
    if (preg_match('/iPhone/i', $ua)) {
        $device_name = 'Apple';
        $device_model = 'iPhone';
    } elseif (preg_match('/iPad/i', $ua)) {
        $device_name = 'Apple';
        $device_model = 'iPad';
    } elseif (preg_match('/iPod/i', $ua)) {
        $device_name = 'Apple';
        $device_model = 'iPod';
    } elseif (preg_match('/\bSamsung[\s\-]?(SM-[A-Z0-9]+|Galaxy[^\s;)]*)/i', $ua, $m)) {
        $device_name  = 'Samsung';
        $device_model = trim(preg_replace('/\bSamsung[\s\-]?/i', '', $m[0]));
    } elseif (preg_match('/\bHuawei[\s\-]?([^\s;)]+)/i', $ua, $m)) {
        $device_name = 'Huawei'; $device_model = $m[1];
    } elseif (preg_match('/\bXiaomi[\s\-]?([^\s;)]+)/i', $ua, $m)) {
        $device_name = 'Xiaomi'; $device_model = $m[1];
    } elseif (preg_match('/\bRedmi[\s\-]?([^\s;)]+)/i', $ua, $m)) {
        $device_name = 'Xiaomi'; $device_model = 'Redmi ' . $m[1];
    } elseif (preg_match('/\bOPPO[\s\-]?([^\s;)]+)/i', $ua, $m)) {
        $device_name = 'OPPO'; $device_model = $m[1];
    } elseif (preg_match('/\bvivo[\s\-]?([^\s;)]+)/i', $ua, $m)) {
        $device_name = 'vivo'; $device_model = $m[1];
    } elseif (preg_match('/\bOnePlus[\s\-]?([^\s;)]+)/i', $ua, $m)) {
        $device_name = 'OnePlus'; $device_model = $m[1];
    } elseif (preg_match('/\bNokia[\s\-]?([^\s;)]+)/i', $ua, $m)) {
        $device_name = 'Nokia'; $device_model = $m[1];
    } elseif (preg_match('/\bMotorola[\s\-]?(moto[^\s;)]*)?/i', $ua, $m)) {
        $device_name = 'Motorola'; $device_model = $m[1] ?? '';
    } elseif (preg_match('/\bLG[\s\-]?([A-Z0-9\-]+)/i', $ua, $m)) {
        $device_name = 'LG'; $device_model = $m[1];
    } elseif (preg_match('/\bSony[\s\-]?(Xperia[^\s;)]*)/i', $ua, $m)) {
        $device_name = 'Sony'; $device_model = $m[1] ?? '';
    } elseif (preg_match('/\bWindows\b/i', $ua)) {
        $device_name = 'Windows PC';
    } elseif (preg_match('/\bMacintosh\b/i', $ua)) {
        $device_name = 'Mac';
    }

    // Generic Android fallback — try to extract model from UA string
    if ($device_name === '' && preg_match('/Android[^;]*;\s*([^;)\s][^;)]{1,40})\s*(?:Build|MIUI|[);])/i', $ua, $m)) {
        $raw = trim($m[1]);
        // Attempt brand/model split
        $parts = preg_split('/\s+/', $raw, 2);
        $device_name  = $parts[0] ?? $raw;
        $device_model = $parts[1] ?? '';
    }

    return [
        'device'       => $device,
        'os'           => $os,
        'browser'      => $browser,
        'device_name'  => $device_name,
        'device_model' => $device_model,
    ];
}

function isBot(string $ua): bool {
    $bots = ['bot','crawl','spider','slurp','fetch','wget','curl','python','java','libwww','perl','scrape','search','archiver','mediapartners'];
    $ua = strtolower($ua);
    foreach ($bots as $b) {
        if (strpos($ua, $b) !== false) return true;
    }
    return false;
}

function countryFlag(string $code): string {
    $code = strtoupper(trim($code));
    if (strlen($code) !== 2) return '';
    // Convert A-Z to Regional Indicator Symbols U+1F1E6–U+1F1FF
    $flag = mb_convert_encoding('&#' . (0x1F1A5 + ord($code[0])) . ';', 'UTF-8', 'HTML-ENTITIES')
          . mb_convert_encoding('&#' . (0x1F1A5 + ord($code[1])) . ';', 'UTF-8', 'HTML-ENTITIES');
    return $flag;
}

function countryName(string $code): string {
    static $names = [
        'AF'=>'Afghanistan','AL'=>'Albania','DZ'=>'Algeria','AR'=>'Argentina','AM'=>'Armenia',
        'AU'=>'Australia','AT'=>'Austria','AZ'=>'Azerbaijan','BH'=>'Bahrain','BD'=>'Bangladesh',
        'BY'=>'Belarus','BE'=>'Belgium','BR'=>'Brazil','BG'=>'Bulgaria','CA'=>'Canada',
        'CL'=>'Chile','CN'=>'China','CO'=>'Colombia','HR'=>'Croatia','CZ'=>'Czech Republic',
        'DK'=>'Denmark','EG'=>'Egypt','EE'=>'Estonia','FI'=>'Finland','FR'=>'France',
        'GE'=>'Georgia','DE'=>'Germany','GH'=>'Ghana','GR'=>'Greece','GT'=>'Guatemala',
        'HK'=>'Hong Kong','HU'=>'Hungary','IN'=>'India','ID'=>'Indonesia','IR'=>'Iran',
        'IQ'=>'Iraq','IE'=>'Ireland','IL'=>'Israel','IT'=>'Italy','JP'=>'Japan',
        'JO'=>'Jordan','KZ'=>'Kazakhstan','KE'=>'Kenya','KR'=>'South Korea','KW'=>'Kuwait',
        'LV'=>'Latvia','LB'=>'Lebanon','LT'=>'Lithuania','MY'=>'Malaysia','MX'=>'Mexico',
        'MA'=>'Morocco','NL'=>'Netherlands','NZ'=>'New Zealand','NG'=>'Nigeria','NO'=>'Norway',
        'OM'=>'Oman','PK'=>'Pakistan','PE'=>'Peru','PH'=>'Philippines','PL'=>'Poland',
        'PT'=>'Portugal','QA'=>'Qatar','RO'=>'Romania','RU'=>'Russia','SA'=>'Saudi Arabia',
        'RS'=>'Serbia','SG'=>'Singapore','SK'=>'Slovakia','ZA'=>'South Africa','ES'=>'Spain',
        'SE'=>'Sweden','CH'=>'Switzerland','SY'=>'Syria','TW'=>'Taiwan','TH'=>'Thailand',
        'TN'=>'Tunisia','TR'=>'Turkey','UA'=>'Ukraine','AE'=>'United Arab Emirates',
        'GB'=>'United Kingdom','US'=>'United States','UZ'=>'Uzbekistan','VN'=>'Vietnam',
        'YE'=>'Yemen','ZW'=>'Zimbabwe',
    ];
    return $names[strtoupper($code)] ?? strtoupper($code);
}

function formatMoney(float $amount, string $currency = ''): string {
    $currency = $currency ?: setting('currency', 'USD');
    $symbols = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'BTC' => '₿'];
    $sym = $symbols[$currency] ?? '$';
    return $sym . number_format($amount, 2);
}

/**
 * Clamp and validate a RevShare percentage to the 0–100 range.
 * Accepts numeric strings and floats; returns a float rounded to 2 decimals.
 */
function validateRevSharePercentage($value): float {
    if ($value === null || $value === '') return 0.0;
    $pct = (float)$value;
    if ($pct < 0)   $pct = 0.0;
    if ($pct > 100) $pct = 100.0;
    return round($pct, 2);
}

/**
 * Compute affiliate payout for a RevShare offer.
 *   payout = (revenue × percentage) / 100
 * Negative inputs are clamped to 0; percentage is clamped to 0–100.
 */
function calculateRevSharePayout(float $revenue, float $percent): float {
    if ($revenue < 0) $revenue = 0.0;
    $percent = validateRevSharePercentage($percent);
    return round(($revenue * $percent) / 100, 4);
}

/** Format a percentage value (0–100) for display. */
function formatPercent(float $value, int $decimals = 2): string {
    return number_format($value, $decimals) . '%';
}

function timeAgo(string $datetime): string {
    $diff = time() - strtotime($datetime);
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return date('M j, Y', strtotime($datetime));
}

function notify(int $userId, string $title, string $msg, string $type = 'info', string $link = ''): void {
    try {
        $s = db()->prepare("INSERT INTO notifications (user_id, title, message, type, link) VALUES (?,?,?,?,?)");
        $s->execute([$userId, $title, $msg, $type, $link]);
    } catch (Exception $e) {}
}

function unreadNotifications(int $userId): int {
    try {
        $s = db()->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0");
        $s->execute([$userId]);
        return (int)$s->fetchColumn();
    } catch (Exception $e) { return 0; }
}

function unreadMessages(int $userId): int {
    try {
        $s = db()->prepare("SELECT COUNT(*) FROM chat_messages WHERE receiver_id=? AND is_read=0");
        $s->execute([$userId]);
        return (int)$s->fetchColumn();
    } catch (Exception $e) { return 0; }
}

function generateApiKey(): string {
    return 'ac2_' . bin2hex(random_bytes(28));
}

function csrfToken(): string {
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verifyCsrf(string $token): bool {
    return isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

// ── Login Log ──
function logLogin(?int $userId, string $status = 'success', ?int $impersonatedBy = null): void {
    try {
        // Ensure user_id column allows null
        try {
            db()->exec("ALTER TABLE login_logs MODIFY COLUMN user_id INT DEFAULT NULL");
        } catch (Exception $e) {}
        $ip = getClientIP();
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $geo = getGeoData($ip);
        $s = db()->prepare("INSERT INTO login_logs (user_id, ip, user_agent, country, status, impersonated_by) VALUES (?,?,?,?,?,?)");
        $s->execute([$userId, $ip, substr($ua, 0, 512), $geo['country'], $status, $impersonatedBy]);
    } catch (Exception $e) {}
}

// ── Brute Force Protection ──
function checkLoginRateLimit(string $ip): bool {
    try {
        // Block after 5 failed attempts in the last 15 minutes
        $s = db()->prepare("SELECT COUNT(*) FROM login_logs WHERE ip=? AND status='failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        $s->execute([$ip]);
        $failedCount = (int)$s->fetchColumn();
        return $failedCount >= 5;
    } catch (Exception $e) { return false; }
}

// ── Registration Security ──
function checkRegistrationRateLimit(string $ip): bool {
    try {
        // Limit to 3 accounts per IP within 24 hours to prevent spam
        $s = db()->prepare("SELECT COUNT(*) FROM users WHERE ip_registered=? AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
        $s->execute([$ip]);
        $count = (int)$s->fetchColumn();
        return $count >= 3;
    } catch (Exception $e) { return false; }
}

function isDisposableEmail(string $email): bool {
    $domain = strtolower(substr(strrchr($email, "@"), 1));
    if (!$domain) return false;
    
    // Common disposable email domains
    $disposableDomains = [
        'mailinator.com', '10minutemail.com', 'guerrillamail.com', 'temp-mail.org', 
        'yopmail.com', 'throwawaymail.com', 'burnermail.io', 'tempmail.com',
        'sharklasers.com', 'getnada.com', 'maildrop.cc', 'dispostable.com',
        'tempail.com', 'nada.ltd', 'mohmal.com', 'emailondeck.com', 'minuteinbox.com'
    ];
    
    return in_array($domain, $disposableDomains, true);
}

// ── Fraud Score ──
function computeFraudScore(array $click): int {
    $score = 0;
    if ($click['is_fraud'] ?? false) $score += 50;
    if (strpos((string)($click['fraud_reason'] ?? ''), 'vpn') !== false) $score += 25;
    if (strpos((string)($click['fraud_reason'] ?? ''), 'bot') !== false) $score += 40;
    if (strpos((string)($click['fraud_reason'] ?? ''), 'duplicate') !== false) $score += 20;
    if (strpos((string)($click['fraud_reason'] ?? ''), 'proxy') !== false) $score += 20;
    if (strpos((string)($click['fraud_reason'] ?? ''), 'datacenter') !== false) $score += 15;
    return min(100, $score);
}

function fraudScoreBadge(int $score): string {
    if ($score === 0) return '<span class="badge badge-active">Clean (0)</span>';
    if ($score < 25) return '<span class="badge" style="background:rgba(16,185,129,.1);color:#10b981">Low (' . $score . ')</span>';
    if ($score < 50) return '<span class="badge badge-pending">Medium (' . $score . ')</span>';
    if ($score < 75) return '<span class="badge badge-warning">High (' . $score . ')</span>';
    return '<span class="badge badge-rejected">Critical (' . $score . ')</span>';
}

// ── Manager Commission (Net Profit Mode) ──
// ── Balance ledger ──
// Idempotent, atomic balance change with audit trail.
// $signedAmount > 0 = credit, < 0 = debit. Returns ['ok'=>bool,'message'=>?,'balance'=>float|null].
// $allowNegative=false enforces non-negative resulting balance for debits (insufficient-balance guard).
function applyBalanceChange(int $userId, float $signedAmount, string $reason, ?string $refType = null, ?int $refId = null, string $notes = '', bool $allowNegative = false): array {
    $signedAmount = round($signedAmount, 4);
    if ($signedAmount === 0.0) return ['ok' => true, 'message' => 'No change', 'balance' => null];

    $pdo = db();
    $type = $signedAmount > 0 ? 'credit' : 'debit';
    $abs  = abs($signedAmount);

    $own = false;
    if (!$pdo->inTransaction()) { $pdo->beginTransaction(); $own = true; }
    try {
        $s = $pdo->prepare("SELECT balance FROM users WHERE id=? FOR UPDATE");
        $s->execute([$userId]);
        $row = $s->fetch();
        if (!$row) {
            if ($own) $pdo->rollBack();
            return ['ok' => false, 'message' => 'User not found', 'balance' => null];
        }
        $before = (float)$row['balance'];
        $after  = $before + $signedAmount;
        if (!$allowNegative && $after < 0) {
            if ($own) $pdo->rollBack();
            return ['ok' => false, 'message' => 'Insufficient balance', 'balance' => $before];
        }
        $pdo->prepare("UPDATE users SET balance=? WHERE id=?")->execute([$after, $userId]);
        $pdo->prepare("INSERT INTO balance_transactions (user_id, amount, type, reason, reference_type, reference_id, balance_before, balance_after, notes) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$userId, $abs, $type, $reason, $refType, $refId, $before, $after, $notes ?: null]);
        if ($own) $pdo->commit();
        return ['ok' => true, 'message' => 'OK', 'balance' => $after];
    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'message' => $e->getMessage(), 'balance' => null];
    }
}

function processManagerCommission(int $conversionId, int $affiliateId, float $affiliatePayout, float $advertiserRevenue): void {
    try {
        $s = db()->prepare("SELECT u.manager_id, m.manager_commission_rate, m.id as mgr_id FROM users u LEFT JOIN users m ON m.id=u.manager_id WHERE u.id=? AND u.manager_id IS NOT NULL");
        $s->execute([$affiliateId]);
        $row = $s->fetch();
        if (!$row) return;

        $netProfit = $advertiserRevenue - $affiliatePayout;
        if ($netProfit <= 0) return;

        $rate = (float)$row['manager_commission_rate'];
        $commission = round($netProfit * $rate / 100, 4);

        $ins = db()->prepare("INSERT INTO manager_commissions (manager_id, affiliate_id, conversion_id, advertiser_revenue, affiliate_payout, net_profit, commission_rate, commission_amount) VALUES (?,?,?,?,?,?,?,?)");
        $ins->execute([$row['mgr_id'], $affiliateId, $conversionId, $advertiserRevenue, $affiliatePayout, $netProfit, $rate, $commission]);

        db()->prepare("UPDATE users SET manager_balance = manager_balance + ? WHERE id=?")->execute([$commission, $row['mgr_id']]);
    } catch (Exception $e) {}
}

// ── Referral Commission ──
function processReferralCommission(int $conversionId, int $affiliateId, float $payout): void {
    try {
        $s = db()->prepare("SELECT u.referred_by, r.referral_commission_rate FROM users u LEFT JOIN users r ON r.id=u.referred_by WHERE u.id=? AND u.referred_by IS NOT NULL");
        $s->execute([$affiliateId]);
        $row = $s->fetch();
        if (!$row) return;

        $rate = (float)($row['referral_commission_rate'] ?? 5.0);
        $commission = round($payout * $rate / 100, 4);

        $ins = db()->prepare("INSERT INTO referral_commissions (referrer_id, referred_id, conversion_id, amount, commission_rate, type) VALUES (?,?,?,?,?,'affiliate')");
        $ins->execute([$row['referred_by'], $affiliateId, $conversionId, $commission, $rate]);

        db()->prepare("UPDATE users SET balance = balance + ? WHERE id=?")->execute([$commission, $row['referred_by']]);
    } catch (Exception $e) {}
}

// ── URL Shortener (shroo.link) ──
// shroo.link runs GemPixel's Premium URL Shortener platform.
// API v2 endpoint: POST /api/url/add  — Authorization: Bearer {API_KEY}
// Response: {"error":0, "data":{"shorturl":"https://shroo.link/abc", ...}}
// API key is configured in Admin → Settings → Integrations.
// Sets $GLOBALS['shortenerLastError'] with a reason on failure.
function shortenUrl(string $url, int $affiliateId): ?string {
    $GLOBALS['shortenerLastError'] = '';

    $apiKey = setting('shroolink_api_key', '');
    if (!$apiKey) {
        $GLOBALS['shortenerLastError'] = 'No API key configured. Go to Admin → Settings → Integrations and enter your shroo.link API key.';
        return null;
    }

    // GemPixel Premium URL Shortener v2 API — correct endpoint is /api/url/add
    $endpoint = 'https://shroo.link/api/url/add';
    $headers  = [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    $body = json_encode(['url' => $url]);

    try {
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'mailszo.com/2.0',
        ]);
        $res     = curl_exec($ch);
        $code    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            $GLOBALS['shortenerLastError'] = 'Connection error: ' . $curlErr;
            return null;
        }

        $data = json_decode($res, true);

        // GemPixel v2 success response shape:
        // {"error":0, "data":{"id":1, "shorturl":"https://shroo.link/abc", "longurl":"...", ...}}
        // Error shape: {"error":1, "msg":"..."}
        $shortUrl = null;
        if (is_array($data)) {
            // API error reported explicitly
            if (!empty($data['error']) && $data['error'] != 0) {
                $errMsg = $data['msg'] ?? $data['message'] ?? 'API error code ' . $data['error'];
                $GLOBALS['shortenerLastError'] = 'shroo.link API error: ' . $errMsg;
                return null;
            }
            // Extract short URL from response
            $payload  = $data['data'] ?? $data;
            $shortUrl = (is_array($payload)
                ? ($payload['shorturl'] ?? $payload['short_url'] ?? $payload['shortUrl'] ?? $payload['link'] ?? null)
                : (is_string($payload) && filter_var($payload, FILTER_VALIDATE_URL) ? $payload : null))
                ?? $data['shorturl'] ?? $data['short_url'] ?? $data['shortUrl'] ?? $data['short'] ?? null;
        }
        // Plain-text URL response fallback
        if (!$shortUrl && is_string($res) && filter_var(trim($res), FILTER_VALIDATE_URL)) {
            $shortUrl = trim($res);
        }

        if ($shortUrl && filter_var($shortUrl, FILTER_VALIDATE_URL)) {
            try {
                $s = db()->prepare("INSERT INTO short_urls (affiliate_id, original_url, short_url, short_code) VALUES (?,?,?,?)");
                $shortCode = basename(parse_url($shortUrl, PHP_URL_PATH));
                $s->execute([$affiliateId, $url, $shortUrl, $shortCode]);
            } catch (Exception $e) { /* duplicate or table missing — ignore */ }
            return $shortUrl;
        }

        // Build a helpful error from the API response
        $apiMsg = '';
        if (is_array($data)) {
            $apiMsg = $data['msg'] ?? $data['message'] ?? '';
            if (!$apiMsg && isset($data['errors']) && is_array($data['errors'])) {
                $apiMsg = implode('; ', array_map('strval', array_values($data['errors'])));
            }
        }
        $GLOBALS['shortenerLastError'] = 'shroo.link API returned HTTP ' . $code
            . ($apiMsg ? ': ' . $apiMsg : ' — no short URL in response.')
            . ' Check your API key in Admin → Settings → Integrations.';
        return null;

    } catch (Exception $e) {
        $GLOBALS['shortenerLastError'] = 'Exception calling shroo.link: ' . $e->getMessage();
        return null;
    }
}

function shortenUrlLastError(): string {
    return $GLOBALS['shortenerLastError'] ?? '';
}

// ── PDF Receipt Generator ──
function generatePaymentReceiptHtml(array $payment, array $affiliate, string $type = 'affiliate'): string {
    $siteName = setting('site_name', 'mailszo.com');
    $siteUrl = setting('site_url', '');
    $logo = setting('logo_path', '');
    $date = date('F j, Y', strtotime($payment['created_at']));
    $refNo = strtoupper(substr(md5($payment['id'] . $payment['created_at']), 0, 10));

    ob_start();
    ?><!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Payment Receipt #<?= $payment['id'] ?></title>
<style>
  * { margin:0; padding:0; box-sizing:border-box; }
  body { font-family: Arial, sans-serif; background:#f8f9fa; color:#1a1a1a; padding:40px; }
  .receipt { max-width:700px; margin:0 auto; background:#fff; border-radius:12px; overflow:hidden; box-shadow:0 4px 24px rgba(0,0,0,.1); }
  .receipt-header { background:linear-gradient(135deg,#7c3aed,#06b6d4); color:#fff; padding:32px 40px; }
  .receipt-header h1 { font-size:24px; font-weight:800; letter-spacing:-0.5px; }
  .receipt-header p { opacity:.85; font-size:13px; margin-top:4px; }
  .receipt-meta { display:flex; justify-content:space-between; margin-top:20px; font-size:12px; }
  .receipt-meta div { opacity:.9; }
  .receipt-body { padding:40px; }
  .receipt-row { display:flex; justify-content:space-between; padding:14px 0; border-bottom:1px solid #f0f0f0; font-size:14px; }
  .receipt-row:last-child { border-bottom:none; }
  .receipt-row .label { color:#666; }
  .receipt-row .value { font-weight:600; }
  .receipt-total { background:#f8f0ff; border-radius:8px; padding:20px; margin-top:20px; display:flex; justify-content:space-between; align-items:center; }
  .receipt-total .label { font-size:13px; color:#7c3aed; font-weight:600; }
  .receipt-total .amount { font-size:28px; font-weight:800; color:#7c3aed; }
  .status-badge { display:inline-block; padding:4px 12px; border-radius:20px; font-size:12px; font-weight:600; }
  .status-paid { background:#d1fae5; color:#065f46; }
  .status-pending { background:#fef3c7; color:#92400e; }
  .status-rejected { background:#fee2e2; color:#991b1b; }
  .receipt-footer { padding:24px 40px; background:#f8f9fa; border-top:1px solid #f0f0f0; text-align:center; font-size:12px; color:#999; }
  @media print {
    body { background:#fff; padding:0; }
    .receipt { box-shadow:none; border-radius:0; }
    .no-print { display:none; }
  }
</style>
</head>
<body>
<div class="no-print" style="text-align:center;margin-bottom:24px">
  <button onclick="window.print()" style="background:linear-gradient(135deg,#7c3aed,#06b6d4);color:#fff;border:none;padding:10px 24px;border-radius:8px;cursor:pointer;font-size:14px;font-weight:600">Print / Save as PDF</button>
  <button onclick="window.close()" style="background:#f0f0f0;color:#333;border:none;padding:10px 24px;border-radius:8px;cursor:pointer;font-size:14px;margin-left:8px">Close</button>
</div>
<div class="receipt">
  <div class="receipt-header">
    <h1><?= htmlspecialchars($siteName) ?></h1>
    <p><?= htmlspecialchars($siteUrl) ?> &nbsp;·&nbsp; Payment Receipt</p>
    <div class="receipt-meta">
      <div><strong>Reference:</strong> #<?= $refNo ?></div>
      <div><strong>Date:</strong> <?= $date ?></div>
    </div>
  </div>
  <div class="receipt-body">
    <div class="receipt-row">
      <span class="label">Recipient</span>
      <span class="value"><?= htmlspecialchars($affiliate['username']) ?> (<?= htmlspecialchars($affiliate['email']) ?>)</span>
    </div>
    <div class="receipt-row">
      <span class="label">Payment Method</span>
      <span class="value"><?= htmlspecialchars($payment['method'] ?: '—') ?></span>
    </div>
    <div class="receipt-row">
      <span class="label">Payment Status</span>
      <span class="value"><span class="status-badge status-<?= $payment['status'] ?>"><?= ucfirst($payment['status']) ?></span></span>
    </div>
    <?php if (!empty($payment['notes'])): ?>
    <div class="receipt-row">
      <span class="label">Notes</span>
      <span class="value"><?= htmlspecialchars($payment['notes']) ?></span>
    </div>
    <?php endif; ?>
    <?php if (!empty($payment['processed_at'])): ?>
    <div class="receipt-row">
      <span class="label">Processed On</span>
      <span class="value"><?= date('F j, Y H:i', strtotime($payment['processed_at'])) ?></span>
    </div>
    <?php endif; ?>
    <div class="receipt-total">
      <span class="label">Total Amount</span>
      <span class="amount"><?= formatMoney((float)$payment['amount']) ?></span>
    </div>
  </div>
  <div class="receipt-footer">
    <p>This is an official payment receipt from <?= htmlspecialchars($siteName) ?>.</p>
    <p style="margin-top:4px">Receipt ID: PAY-<?= $payment['id'] ?> &nbsp;·&nbsp; Generated: <?= date('Y-m-d H:i:s') ?></p>
  </div>
</div>
</body>
</html><?php
    return ob_get_clean();
}

// ── Invoice Generator ──
function generateInvoiceHtml(array $payment, array $recipient, string $type = 'affiliate'): string {
    $siteName   = setting('site_name', 'mailszo.com');
    $siteUrl    = setting('site_url', '');
    $siteSlug   = strtolower(str_replace(' ', '', $siteName));
    $siteEmail  = setting('footer_contact_email') ?: ('support@' . (strpos($siteSlug, '.') !== false ? $siteSlug : $siteSlug . '.com'));
    $siteAddr   = setting('footer_contact_location', 'London, England');
    $logo       = setting('logo_path', '');

    $invoiceNo  = 'INV-' . date('Y', strtotime($payment['created_at'])) . '-' . str_pad($payment['id'], 5, '0', STR_PAD_LEFT);
    $issueDate  = date('F j, Y', strtotime($payment['created_at']));
    $dueDate    = date('F j, Y', strtotime($payment['created_at'] . ' +7 days'));
    $paidDate   = !empty($payment['processed_at']) ? date('F j, Y', strtotime($payment['processed_at'])) : null;
    $isPaid     = $payment['status'] === 'paid';
    $typeLabel  = $type === 'manager' ? 'Commission Payment' : 'Affiliate Earnings';
    $payMethods = ['paypal' => 'PayPal', 'payoneer' => 'Payoneer', 'wire' => 'Wire Transfer',
                   'crypto_btc' => 'Bitcoin (BTC)', 'crypto_usdt' => 'USDT (TRC20)',
                   'crypto_eth' => 'Ethereum (ETH)', 'webmoney' => 'WebMoney',
                   'skrill' => 'Skrill', 'ach' => 'ACH Transfer'];
    $methodLabel = $payMethods[$payment['method'] ?? ''] ?? ($payment['method'] ?: '—');
    $recipientName = trim(($recipient['first_name'] ?? '') . ' ' . ($recipient['last_name'] ?? '')) ?: $recipient['username'];

    ob_start(); ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Invoice <?= htmlspecialchars($invoiceNo) ?></title>
<style>
  *{margin:0;padding:0;box-sizing:border-box}
  body{font-family:'Segoe UI',Arial,sans-serif;background:#f4f6fa;color:#1a1a2e;font-size:14px;line-height:1.6;padding:32px 20px}
  .inv-wrap{max-width:780px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 4px 32px rgba(0,0,0,.1)}
  .inv-header{background:linear-gradient(135deg,#7c3aed 0%,#06b6d4 100%);color:#fff;padding:36px 44px;position:relative;overflow:hidden}
  .inv-header::before{content:'';position:absolute;top:-60px;right:-60px;width:200px;height:200px;border-radius:50%;background:rgba(255,255,255,.07)}
  .inv-header-row{display:flex;justify-content:space-between;align-items:flex-start}
  .inv-brand{font-size:26px;font-weight:800;letter-spacing:-0.5px}
  .inv-brand small{display:block;font-size:12px;font-weight:400;opacity:.75;margin-top:2px}
  .inv-meta{text-align:right}
  .inv-meta h2{font-size:28px;font-weight:900;letter-spacing:-1px;opacity:.95}
  .inv-meta p{font-size:12px;opacity:.8;margin-top:2px}
  .inv-status-badge{display:inline-block;padding:5px 16px;border-radius:20px;font-size:12px;font-weight:700;margin-top:10px;letter-spacing:.5px}
  .badge-paid{background:rgba(16,185,129,.25);color:#6ee7b7;border:1px solid rgba(16,185,129,.4)}
  .badge-pending{background:rgba(245,158,11,.25);color:#fde68a;border:1px solid rgba(245,158,11,.4)}
  .badge-rejected{background:rgba(239,68,68,.25);color:#fca5a5;border:1px solid rgba(239,68,68,.4)}
  .inv-body{padding:36px 44px}
  .inv-parties{display:grid;grid-template-columns:1fr 1fr;gap:32px;margin-bottom:32px;padding-bottom:28px;border-bottom:2px solid #f0f0f5}
  .inv-party-label{font-size:10px;font-weight:700;color:#7c3aed;text-transform:uppercase;letter-spacing:1px;margin-bottom:8px}
  .inv-party-name{font-size:16px;font-weight:700;color:#1a1a2e;margin-bottom:4px}
  .inv-party-detail{font-size:13px;color:#666;line-height:1.7}
  .inv-dates{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin-bottom:28px;padding:18px;background:#f8f8fc;border-radius:8px}
  .inv-date-item{text-align:center}
  .inv-date-label{font-size:10px;font-weight:700;color:#999;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px}
  .inv-date-val{font-size:13px;font-weight:600;color:#1a1a2e}
  .inv-table{width:100%;border-collapse:collapse;margin-bottom:24px}
  .inv-table thead th{background:#7c3aed;color:#fff;padding:10px 16px;text-align:left;font-size:11px;font-weight:600;letter-spacing:.5px;text-transform:uppercase}
  .inv-table thead th:last-child{text-align:right}
  .inv-table tbody td{padding:13px 16px;border-bottom:1px solid #f0f0f5;font-size:13px;color:#444}
  .inv-table tbody td:last-child{text-align:right;font-weight:600;color:#1a1a2e}
  .inv-table tfoot td{padding:10px 16px;font-size:13px}
  .inv-table tfoot tr.subtotal td{border-top:1px solid #f0f0f5;color:#666}
  .inv-table tfoot tr.total td{border-top:2px solid #7c3aed;font-size:16px;font-weight:800;color:#7c3aed;padding-top:14px}
  .inv-total-row td:last-child{font-size:20px}
  .inv-notes{background:#f8f8fc;border-radius:8px;padding:16px 20px;margin-top:16px;font-size:13px;color:#555;border-left:3px solid #7c3aed}
  .inv-footer{padding:20px 44px;background:#f8f8fc;border-top:1px solid #f0f0f5;display:flex;justify-content:space-between;align-items:center;font-size:12px;color:#999}
  .inv-footer a{color:#7c3aed;text-decoration:none}
  .inv-paid-stamp{position:absolute;top:50%;right:44px;transform:translateY(-50%) rotate(-15deg);border:3px solid rgba(16,185,129,.6);color:rgba(16,185,129,.8);font-size:32px;font-weight:900;padding:6px 16px;border-radius:4px;letter-spacing:3px;pointer-events:none;opacity:.5}
  .no-print{text-align:center;margin-bottom:24px;display:flex;gap:10px;justify-content:center}
  @media print{
    body{background:#fff;padding:0}
    .inv-wrap{box-shadow:none;border-radius:0}
    .no-print{display:none !important}
  }
  @media(max-width:600px){
    body{padding:0}
    .inv-header{padding:24px 20px}
    .inv-body{padding:20px}
    .inv-parties{grid-template-columns:1fr}
    .inv-dates{grid-template-columns:1fr 1fr}
    .inv-footer{flex-direction:column;gap:8px;text-align:center;padding:16px 20px}
    .inv-header-row{flex-direction:column;gap:12px}
    .inv-meta{text-align:left}
  }
</style>
</head>
<body>
<div class="no-print">
  <button onclick="window.print()" style="background:linear-gradient(135deg,#7c3aed,#06b6d4);color:#fff;border:none;padding:10px 28px;border-radius:8px;cursor:pointer;font-size:14px;font-weight:600;display:flex;align-items:center;gap:8px">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
    Print / Save as PDF
  </button>
  <button onclick="window.close()" style="background:#f0f0f0;color:#333;border:none;padding:10px 24px;border-radius:8px;cursor:pointer;font-size:14px">Close</button>
</div>
<div class="inv-wrap">
  <div class="inv-header">
    <div class="inv-header-row">
      <div>
        <?php if ($logo && file_exists($_SERVER['DOCUMENT_ROOT'] . $logo)): ?>
        <img src="<?= htmlspecialchars($logo) ?>" alt="<?= htmlspecialchars($siteName) ?>" style="max-height:40px;margin-bottom:8px;display:block">
        <?php else: ?>
        <div class="inv-brand"><?= htmlspecialchars($siteName) ?><small><?= htmlspecialchars($siteUrl) ?></small></div>
        <?php endif; ?>
      </div>
      <div class="inv-meta" style="position:relative">
        <h2>INVOICE</h2>
        <p><?= htmlspecialchars($invoiceNo) ?></p>
        <div class="inv-status-badge badge-<?= htmlspecialchars($payment['status']) ?>">
          <?= $isPaid ? '✓ PAID' : strtoupper($payment['status']) ?>
        </div>
      </div>
    </div>
  </div>

  <div class="inv-body">
    <div class="inv-parties">
      <div>
        <div class="inv-party-label">From</div>
        <div class="inv-party-name"><?= htmlspecialchars($siteName) ?></div>
        <div class="inv-party-detail">
          <?= htmlspecialchars($siteEmail) ?><br>
          <?= htmlspecialchars($siteAddr) ?>
        </div>
      </div>
      <div>
        <div class="inv-party-label">Bill To</div>
        <div class="inv-party-name"><?= htmlspecialchars($recipientName) ?></div>
        <div class="inv-party-detail">
          <?= htmlspecialchars($recipient['email'] ?? '') ?><br>
          <?= htmlspecialchars($recipient['username'] ?? '') ?> (<?= $type ?>)
        </div>
      </div>
    </div>

    <div class="inv-dates">
      <div class="inv-date-item">
        <div class="inv-date-label">Invoice Date</div>
        <div class="inv-date-val"><?= $issueDate ?></div>
      </div>
      <div class="inv-date-item">
        <div class="inv-date-label"><?= $isPaid ? 'Paid On' : 'Due Date' ?></div>
        <div class="inv-date-val"><?= $isPaid ? $paidDate : $dueDate ?></div>
      </div>
      <div class="inv-date-item">
        <div class="inv-date-label">Payment Method</div>
        <div class="inv-date-val"><?= htmlspecialchars($methodLabel) ?></div>
      </div>
    </div>

    <table class="inv-table">
      <thead>
        <tr>
          <th>#</th>
          <th>Description</th>
          <th>Period</th>
          <th>Amount</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td style="color:#999">01</td>
          <td><?= htmlspecialchars($typeLabel) ?></td>
          <td style="color:#999"><?= date('M Y', strtotime($payment['created_at'])) ?></td>
          <td><?= formatMoney((float)$payment['amount']) ?></td>
        </tr>
      </tbody>
      <tfoot>
        <tr class="subtotal">
          <td colspan="3" style="text-align:right;color:#999">Subtotal</td>
          <td style="text-align:right"><?= formatMoney((float)$payment['amount']) ?></td>
        </tr>
        <tr class="subtotal">
          <td colspan="3" style="text-align:right;color:#999">Tax</td>
          <td style="text-align:right;color:#999">$0.00</td>
        </tr>
        <tr class="total inv-total-row">
          <td colspan="3" style="text-align:right">Total Due</td>
          <td style="text-align:right"><?= formatMoney((float)$payment['amount']) ?></td>
        </tr>
      </tfoot>
    </table>

    <?php if (!empty($payment['notes'])): ?>
    <div class="inv-notes"><strong>Notes:</strong> <?= htmlspecialchars($payment['notes']) ?></div>
    <?php endif; ?>

    <?php if (!empty($payment['details'])): ?>
    <div class="inv-notes" style="margin-top:10px"><strong>Payment Details:</strong> <?= htmlspecialchars($payment['details']) ?></div>
    <?php endif; ?>
  </div>

  <div class="inv-footer">
    <span>Thank you for partnering with <?= htmlspecialchars($siteName) ?>.</span>
    <span>Invoice ID: <?= htmlspecialchars($invoiceNo) ?> &nbsp;·&nbsp; Generated: <?= date('Y-m-d H:i') ?></span>
  </div>
</div>
</body>
</html>
<?php
    return ob_get_clean();
}

// ── Brand helpers ──
function brandLogo(bool $forLogin = false): string {
    $key = $forLogin ? 'login_logo_path' : 'logo_path';
    $path = setting($key, '');
    if ($path && file_exists($_SERVER['DOCUMENT_ROOT'] . $path)) {
        return '<img src="' . e($path) . '" alt="' . e(setting('site_name', 'mailszo.com')) . '" style="max-height:40px">';
    }
    return '<span class="sidebar-logo">' . e(setting('site_name', 'mailszo.com')) . '</span>';
}

function brandFavicon(): string {
    $path = setting('favicon_path', '/assets/img/favicon.png');
    if ($path) return '<link rel="icon" href="' . e($path) . '">';
    return '';
}

// ── TOTP / 2FA ──
function totpGenerateSecret(): string {
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = '';
    for ($i = 0; $i < 16; $i++) {
        $secret .= $chars[random_int(0, 31)];
    }
    return $secret;
}

function totpBase32Decode(string $b32): string {
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32));
    $bin = '';
    foreach (str_split($b32) as $c) {
        $pos = strpos($chars, $c);
        if ($pos === false) continue;
        $bin .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    foreach (str_split($bin, 8) as $chunk) {
        if (strlen($chunk) === 8) $bytes .= chr(bindec($chunk));
    }
    return $bytes;
}

function totpCode(string $secret, ?int $timeStep = null): string {
    $time = $timeStep ?? floor(time() / 30);
    $key = totpBase32Decode($secret);
    $msg = pack('N*', 0) . pack('N*', $time);
    $hmac = hash_hmac('sha1', $msg, $key, true);
    $offset = ord($hmac[19]) & 0x0f;
    $otp = ((ord($hmac[$offset]) & 0x7f) << 24 |
            (ord($hmac[$offset + 1]) & 0xff) << 16 |
            (ord($hmac[$offset + 2]) & 0xff) << 8 |
            (ord($hmac[$offset + 3]) & 0xff)) % 1000000;
    return str_pad((string)$otp, 6, '0', STR_PAD_LEFT);
}

function totpVerify(string $secret, string $code, int $window = 1): bool {
    $time = floor(time() / 30);
    for ($t = $time - $window; $t <= $time + $window; $t++) {
        if (totpCode($secret, $t) === $code) return true;
    }
    return false;
}

function totpQrUrl(string $secret, string $account, string $issuer): string {
    $label = rawurlencode($issuer . ':' . $account);
    $params = http_build_query(['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => 30]);
    $otpauth = 'otpauth://totp/' . $label . '?' . $params;
    return 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' . rawurlencode($otpauth);
}

// ── Turnstile verification ──
function verifyTurnstile(string $token): bool {
    $secret = setting('turnstile_secret_key', '');
    if (!$secret) return true; // if not configured, skip verification
    if (empty($token)) return false;

    // Prefer cURL for robust networking and timeout control
    if (function_exists('curl_init')) {
        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'secret'   => $secret,
                'response' => $token,
                'remoteip' => getClientIP(),
            ]),
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $res = @curl_exec($ch);
        curl_close($ch);
        if ($res !== false) {
            $data = json_decode($res, true);
            return (bool)($data['success'] ?? false);
        }
    }

    // Fallback to stream context with @ error suppression to prevent PHP warnings on DNS failure
    try {
        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => getClientIP()]),
            'timeout' => 5,
        ]]);
        $res = @file_get_contents('https://challenges.cloudflare.com/turnstile/v0/siteverify', false, $ctx);
        if (!$res) return false;
        $data = json_decode($res, true);
        return (bool)($data['success'] ?? false);
    } catch (Throwable $e) {
        return false;
    }
}

// ── Enterprise Crypto Address Validation (TRC20, ERC20, BTC, LTC) ──
function validateCryptoAddress(string $network, string $address): bool {
    $address = trim($address);
    if ($address === '') return false;
    $net = strtoupper(trim($network));

    // TRC20 (Tron USDT / TRX): Base58, starts with T, 34 characters
    if (in_array($net, ['TRC20', 'TRX', 'USDT_TRC20', 'USDT-TRC20', 'TRON'], true)) {
        return (bool)preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address);
    }

    // ERC20 / EVM (Ethereum, BSC BEP20, Polygon, Arbitrum): 0x followed by 40 hex chars (42 chars total)
    if (in_array($net, ['ERC20', 'ETH', 'BEP20', 'BSC', 'POLYGON', 'MATIC', 'ARBITRUM', 'USDT_ERC20', 'USDT-ERC20'], true)) {
        return (bool)preg_match('/^0x[a-fA-F0-9]{40}$/', $address);
    }

    // BTC (Bitcoin): Legacy (1...), Nested SegWit (3...), Native SegWit (bc1...)
    if (in_array($net, ['BTC', 'BITCOIN'], true)) {
        return (bool)preg_match('/^(1[a-km-zA-HJ-NP-Z1-9]{25,34}|3[a-km-zA-HJ-NP-Z1-9]{25,34}|bc1[a-z0-9]{39,59})$/i', $address);
    }

    // LTC (Litecoin): L..., M..., 3..., or ltc1...
    if (in_array($net, ['LTC', 'LITECOIN'], true)) {
        return (bool)preg_match('/^([LM3][a-km-zA-HJ-NP-Z1-9]{26,33}|ltc1[a-z0-9]{39,59})$/i', $address);
    }

    // Generic 'crypto' or 'usdt' check: test all supported formats
    if (in_array($net, ['CRYPTO', 'USDT', 'COIN'], true)) {
        return (bool)(
            preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address) ||
            preg_match('/^0x[a-fA-F0-9]{40}$/', $address) ||
            preg_match('/^(1[a-km-zA-HJ-NP-Z1-9]{25,34}|3[a-km-zA-HJ-NP-Z1-9]{25,34}|bc1[a-z0-9]{39,59})$/i', $address) ||
            preg_match('/^([LM3][a-km-zA-HJ-NP-Z1-9]{26,33}|ltc1[a-z0-9]{39,59})$/i', $address)
        );
    }

    return strlen($address) >= 24 && strlen($address) <= 90;
}

function detectCryptoNetwork(string $address): ?string {
    $address = trim($address);
    if (preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address)) return 'TRC20';
    if (preg_match('/^0x[a-fA-F0-9]{40}$/', $address)) return 'ERC20';
    if (preg_match('/^(1[a-km-zA-HJ-NP-Z1-9]{25,34}|3[a-km-zA-HJ-NP-Z1-9]{25,34}|bc1[a-z0-9]{39,59})$/i', $address)) return 'BTC';
    if (preg_match('/^([LM3][a-km-zA-HJ-NP-Z1-9]{26,33}|ltc1[a-z0-9]{39,59})$/i', $address)) return 'LTC';
    return null;
}

// ── Manager Permission Helper ──
function managerHasPerm(array $user, string $perm): bool {
    if (($user['role'] ?? '') === 'admin') return true;
    if (!array_key_exists('manager_permissions', $user) || $user['manager_permissions'] === null) {
        return true; // Legacy manager record without explicit permissions JSON
    }
    $perms = json_decode((string)$user['manager_permissions'], true);
    if (!is_array($perms)) return false;
    return in_array($perm, $perms, true) || in_array('admin', $perms, true);
}

// ── Manager Audit Trail Helper ──
function managerAuditLog(array $user, string $actionType, string $targetEntity, $targetEntityId = null, ?array $prev = null, ?array $next = null, ?string $reason = null): void {
    try {
        require_once __DIR__ . '/migrations/v20261120_01_enterprise_2fa_audit.php';
        require_once __DIR__ . '/services/AuditService.php';
        try { run_migration_v20261120_01(); } catch (Exception $e) {}
        $audit = new AuditService(db());
        $audit->log(
            isset($user['id']) ? (int)$user['id'] : null,
            (string)($user['role'] ?? 'manager'),
            $actionType,
            $targetEntity,
            $targetEntityId !== null ? (string)$targetEntityId : null,
            $prev,
            $next,
            $reason
        );
    } catch (Exception $e) {
        // Non-fatal: never block manager workflow if audit table is unavailable
    }
}

// ── Manager Telegram Bot Real-Time Alert Helper ──
function sendManagerTelegramAlert(int $managerId, string $title, string $message): bool {
    try {
        $botToken = trim((string)setting('telegram_bot_token', ''));
        if ($botToken === '') $botToken = trim((string)getenv('TELEGRAM_BOT_TOKEN'));
        if ($botToken === '') return false;

        $st = db()->prepare("SELECT telegram_chat_id FROM users WHERE id=? LIMIT 1");
        $st->execute([$managerId]);
        $chatId = trim((string)$st->fetchColumn());
        if ($chatId === '') return false;

        $siteName = setting('site_name', 'mailszo.com');
        $text = "<b>[" . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . "] " . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . "</b>\n"
              . htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        $ch = curl_init('https://api.telegram.org/bot' . urlencode($botToken) . '/sendMessage');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_POSTFIELDS     => [
                'chat_id'                  => $chatId,
                'text'                     => $text,
                'parse_mode'               => 'HTML',
                'disable_web_page_preview' => 'true',
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code >= 200 && $code < 300 && $resp !== false;
    } catch (Throwable $e) {
        return false;
    }
}

// ── Enterprise SEO System Autoload ──
require_once __DIR__ . '/seo/SeoManager.php';

