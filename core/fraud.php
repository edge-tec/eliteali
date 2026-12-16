<?php

require_once __DIR__ . '/vpn_detector.php';

class FraudDetector {

    private string $ip;
    private string $ua;
    private ?int $affiliateId;
    private array $reasons = [];
    private int $fraudScore = 0;
    public  string $vpnDetail = '';   // set by checkVPN() for log detail

    public function __construct(string $ip, string $ua, ?int $affiliateId = null) {
        $this->ip = $ip;
        $this->ua = $ua;
        $this->affiliateId = $affiliateId;
    }

    /**
     * Run all fraud checks and return a result array.
     *
     * When score_only_mode is ON, is_fraud is always false so no click or
     * redirect is blocked — scores are recorded for admin review only.
     */
    public function check(): array {
        // Master kill-switch — when fraud detection is disabled in admin
        // settings, every traffic source passes through unflagged.
        if (setting('fraud_enabled', '1') !== '1') {
            return [
                'is_fraud'     => false,
                'reasons'      => [],
                'reason_string'=> '',
                'fraud_score'  => 0,
                'disabled'     => true,
            ];
        }

        // IP whitelist short-circuits all checks
        if (self::isWhitelisted($this->ip)) {
            return [
                'is_fraud'      => false,
                'reasons'       => [],
                'reason_string' => '',
                'fraud_score'   => 0,
                'whitelisted'   => true,
            ];
        }

        $this->checkIpBan();
        $this->checkBot();
        $this->checkVPN();
        $this->checkIpqs();
        $this->checkDuplicateClick();

        $scoreOnly = setting('score_only_mode', '0') === '1';

        return [
            // In Score Only Mode we report detections but never mark as fraud
            // so the blocking logic in track/index.php never fires.
            'is_fraud'      => $scoreOnly ? false : !empty($this->reasons),
            'is_detected'   => !empty($this->reasons),   // raw detection result regardless of mode
            'score_only'    => $scoreOnly,
            'reasons'       => $this->reasons,
            'reason_string' => implode(', ', $this->reasons),
            'fraud_score'   => $this->fraudScore,
        ];
    }

    /** Returns true when an active whitelist row exists for this IP and the
     *  whitelist feature is enabled. Cheap enough to call on the hot path. */
    public static function isWhitelisted(string $ip): bool {
        if (setting('ip_whitelist_enabled', '0') !== '1') return false;
        try {
            $s = db()->prepare("SELECT id FROM ip_whitelist WHERE ip=? AND status='active' LIMIT 1");
            $s->execute([$ip]);
            return (bool)$s->fetch();
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Was the most recent fraud check tripped by a proxy / VPN / Tor / Bot reason?
     * Used by track/index.php when the "block_proxy_vpn" toggle is on.
     * Now includes bot and datacenter reasons for comprehensive blocking.
     */
    public static function isProxyOrBotReason(array $reasons): bool {
        $blockableReasons = [
            'vpn', 'tor', 'proxy', 'datacenter',
            'ipqs_proxy', 'ipqs_active_vpn', 'ipqs_active_tor',
            'bot', 'suspicious_ua', 'blacklisted_ip',
            // Advanced FraudEngine signals
            'vpn_detected', 'proxy_detected', 'socks_proxy_detected', 'tor_exit_node',
            'datacenter_ip', 'headless_browser', 'automation_framework', 'known_bot_ua',
            'js_webdriver_detected', 'known_malicious_ip', 'active_ip_ban', 'datacenter_automation',
        ];
        foreach ($reasons as $r) {
            if (in_array($r, $blockableReasons, true)) return true;
            // Also catch dynamic score reasons like 'ipqs_score_85'
            if (str_starts_with((string)$r, 'ipqs_score_')) return true;
        }
        return false;
    }

    /** Legacy alias for backward compat — delegates to isProxyOrBotReason */
    public static function isProxyReason(array $reasons): bool {
        return self::isProxyOrBotReason($reasons);
    }

    /** Append a row to blocked_traffic_log. Lazy-creates the table on the
     *  first call so the feature works on systems that haven't run migrations yet. */
    public static function logBlocked(array $row): void {
        $cols = ['ip','country','reason','details','user_agent','campaign_id','affiliate_id','aff_click_id'];
        $values = [];
        foreach ($cols as $c) $values[] = $row[$c] ?? null;
        $sql = "INSERT INTO blocked_traffic_log (ip, country, reason, details, user_agent, campaign_id, affiliate_id, aff_click_id) VALUES (?,?,?,?,?,?,?,?)";
        try {
            db()->prepare($sql)->execute($values);
        } catch (PDOException $e) {
            try {
                db()->exec("CREATE TABLE IF NOT EXISTS blocked_traffic_log (
                    id BIGINT NOT NULL AUTO_INCREMENT,
                    ip VARCHAR(45) NOT NULL,
                    country VARCHAR(5) DEFAULT NULL,
                    reason VARCHAR(64) NOT NULL,
                    details VARCHAR(255) DEFAULT NULL,
                    user_agent VARCHAR(512) DEFAULT NULL,
                    campaign_id INT DEFAULT NULL,
                    affiliate_id INT DEFAULT NULL,
                    aff_click_id VARCHAR(128) DEFAULT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id), KEY ip (ip), KEY created_at (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                db()->prepare($sql)->execute($values);
            } catch (Exception $e2) {}
        }
    }

    /**
     * Evaluate a conversion for fraud and optionally auto-block it.
     *
     * When auto_block_fraud_conv is ON and the conversion's fraud_score is at or
     * above fraud_conv_threshold, the conversion is rejected immediately and the
     * function returns true (caller should stop processing / postback).
     *
     * Returns: ['blocked' => bool, 'score' => int, 'reasons' => string, 'action' => string]
     */
    public static function evaluateConversion(int $convId, int $clickFraudScore, string $reasons): array {
        $scoreOnly = setting('score_only_mode', '0') === '1';
        $autoBlock = setting('auto_block_fraud_conv', '0') === '1';
        $threshold = (int)setting('fraud_conv_threshold', '70');

        // Always persist score + reasons on the conversion row
        try {
            db()->prepare("UPDATE conversions SET fraud_score=?, fraud_reasons=? WHERE id=?")
                 ->execute([$clickFraudScore, $reasons ?: null, $convId]);
        } catch (Exception $e) {
            // Lazy-add columns if migration hasn't run yet
            try {
                db()->exec("ALTER TABLE conversions ADD COLUMN IF NOT EXISTS fraud_score TINYINT UNSIGNED NOT NULL DEFAULT 0");
                db()->exec("ALTER TABLE conversions ADD COLUMN IF NOT EXISTS fraud_reasons VARCHAR(512) DEFAULT NULL");
                db()->prepare("UPDATE conversions SET fraud_score=?, fraud_reasons=? WHERE id=?")
                     ->execute([$clickFraudScore, $reasons ?: null, $convId]);
            } catch (Exception $e2) {}
        }

        if ($scoreOnly) {
            return ['blocked' => false, 'score' => $clickFraudScore, 'reasons' => $reasons, 'action' => 'score_only'];
        }

        if ($autoBlock && $threshold > 0 && $clickFraudScore >= $threshold) {
            try {
                db()->prepare("UPDATE conversions SET status='rejected', notes=CONCAT(COALESCE(notes,''), ' [Auto-blocked: fraud score ', ?, ']') WHERE id=? AND status='pending'")
                     ->execute([$clickFraudScore, $convId]);
            } catch (Exception $e) {}
            return ['blocked' => true, 'score' => $clickFraudScore, 'reasons' => $reasons, 'action' => 'auto_blocked'];
        }

        return ['blocked' => false, 'score' => $clickFraudScore, 'reasons' => $reasons, 'action' => 'passed'];
    }

    /**
     * Allow admin to manually mark/unmark a conversion as fraud.
     * Sets the marked_fraud flag and updates notes. Does NOT change status.
     */
    public static function markConversionFraud(int $convId, bool $isFraud, int $adminId): bool {
        try {
            if ($isFraud) {
                // Reverse balance credit if previously approved (idempotent)
                $s = db()->prepare("SELECT affiliate_id, payout, balance_credited, status FROM conversions WHERE id=?");
                $s->execute([$convId]);
                $conv = $s->fetch();
                db()->prepare("UPDATE conversions SET marked_fraud=1, marked_fraud_at=NOW(), marked_fraud_by=?,
                               notes=CONCAT(COALESCE(notes,''), ' [Marked fraud by admin #', ?, ']'),
                               status='rejected'
                               WHERE id=?")
                     ->execute([$adminId, $adminId, $convId]);
                if ($conv && !empty($conv['balance_credited']) && !empty($conv['affiliate_id'])) {
                    $res = applyBalanceChange((int)$conv['affiliate_id'], -(float)$conv['payout'], 'Rejected conversion', 'conversion', $convId, 'Fraud reversal for conversion #' . $convId, true);
                    if ($res['ok']) {
                        db()->prepare("UPDATE users SET total_earned=GREATEST(0,total_earned-?) WHERE id=?")->execute([$conv['payout'], $conv['affiliate_id']]);
                        db()->prepare("UPDATE conversions SET balance_credited=0 WHERE id=?")->execute([$convId]);
                    }
                }
            } else {
                db()->prepare("UPDATE conversions SET marked_fraud=0, marked_fraud_at=NULL, marked_fraud_by=NULL WHERE id=?")
                     ->execute([$convId]);
            }
            return true;
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Test connectivity for a given third-party fraud API.
     * Returns ['ok' => bool, 'status' => 'active|inactive|error', 'message' => string, 'latency_ms' => int].
     */
    public static function testApi(string $api, ?string $key = null): array {
        $key = $key ?? '';
        $start = microtime(true);
        $sample = '8.8.8.8';
        $api = strtolower($api);

        if ($key === '') {
            return ['ok' => false, 'status' => 'inactive', 'message' => 'No API key configured', 'latency_ms' => 0];
        }

        $url = '';
        $headers = [];
        switch ($api) {
            case 'ipqs':
            case 'ipqualityscore':
                $url = 'https://www.ipqualityscore.com/api/json/ip/' . urlencode($key) . '/' . urlencode($sample) . '?strictness=1&fast=true';
                break;
            case 'proxycheck':
                $url = "https://proxycheck.io/v2/{$sample}?key=" . urlencode($key) . "&vpn=1";
                break;
            case 'iphub':
                $url = "https://v2.api.iphub.info/ip/{$sample}";
                $headers[] = 'X-Key: ' . $key;
                break;
            default:
                return ['ok' => false, 'status' => 'error', 'message' => 'Unknown API: ' . $api, 'latency_ms' => 0];
        }

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 'error', 'message' => 'cURL extension not available', 'latency_ms' => 0];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        $latency = (int)((microtime(true) - $start) * 1000);

        if ($body === false || $err) {
            return ['ok' => false, 'status' => 'error', 'message' => 'Network error: ' . ($err ?: 'no response'), 'latency_ms' => $latency];
        }
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'status' => 'error', 'message' => 'HTTP ' . $code . ' from ' . $api, 'latency_ms' => $latency];
        }

        $data = json_decode((string)$body, true);
        if (!is_array($data)) {
            return ['ok' => false, 'status' => 'error', 'message' => 'Non-JSON response', 'latency_ms' => $latency];
        }

        switch ($api) {
            case 'ipqs':
            case 'ipqualityscore':
                if (empty($data['success'])) {
                    return ['ok' => false, 'status' => 'error', 'message' => $data['message'] ?? 'IPQS rejected the request', 'latency_ms' => $latency];
                }
                $msg = sprintf('OK — sample fraud_score %d, country %s', (int)($data['fraud_score'] ?? 0), $data['country_code'] ?? '?');
                break;
            case 'proxycheck':
                $status = (string)($data['status'] ?? '');
                if ($status !== 'ok') {
                    return ['ok' => false, 'status' => 'error', 'message' => $data['message'] ?? ('proxycheck.io status: ' . $status), 'latency_ms' => $latency];
                }
                $proxy = $data[$sample]['proxy'] ?? '?';
                $msg = "OK — proxy={$proxy}";
                break;
            case 'iphub':
                if (!isset($data['ip'])) {
                    return ['ok' => false, 'status' => 'error', 'message' => $data['error'] ?? 'IPHub rejected the request', 'latency_ms' => $latency];
                }
                $msg = 'OK — block=' . (int)($data['block'] ?? 0);
                break;
            default:
                $msg = 'OK';
        }

        return ['ok' => true, 'status' => 'active', 'message' => $msg, 'latency_ms' => $latency];
    }

    /** Persist the result of a Test API call so the UI can show last-tested badges. */
    public static function recordApiStatus(string $api, array $result, ?int $userId = null): void {
        $sql = "INSERT INTO fraud_api_status (api, status, message, latency_ms, tested_by) VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE status=VALUES(status), message=VALUES(message),
                    latency_ms=VALUES(latency_ms), tested_at=NOW(), tested_by=VALUES(tested_by)";
        try {
            db()->prepare($sql)->execute([
                $api,
                $result['status'] ?? 'untested',
                substr((string)($result['message'] ?? ''), 0, 500),
                (int)($result['latency_ms'] ?? 0),
                $userId,
            ]);
        } catch (PDOException $e) {
            try {
                db()->exec("CREATE TABLE IF NOT EXISTS fraud_api_status (
                    api VARCHAR(50) NOT NULL,
                    status ENUM('active','inactive','error','untested') NOT NULL DEFAULT 'untested',
                    message VARCHAR(512) DEFAULT NULL,
                    latency_ms INT NOT NULL DEFAULT 0,
                    tested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    tested_by INT DEFAULT NULL,
                    PRIMARY KEY (api)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                db()->prepare($sql)->execute([
                    $api,
                    $result['status'] ?? 'untested',
                    substr((string)($result['message'] ?? ''), 0, 500),
                    (int)($result['latency_ms'] ?? 0),
                    $userId,
                ]);
            } catch (Exception $e2) {}
        }
    }

    public static function getApiStatuses(): array {
        try {
            $rows = db()->query("SELECT * FROM fraud_api_status")->fetchAll();
            $out = [];
            foreach ($rows as $r) $out[$r['api']] = $r;
            return $out;
        } catch (Exception $e) {
            return [];
        }
    }

    private function checkIpBan(): void {
        $s = db()->prepare("SELECT id FROM ip_bans WHERE ip=? AND (expires_at IS NULL OR expires_at > NOW())");
        $s->execute([$this->ip]);
        if ($s->fetch()) {
            $this->reasons[] = 'blacklisted_ip';
            $this->fraudScore = max($this->fraudScore, 100);
        }
    }

    private function checkBot(): void {
        if (setting('fraud_bot', '1') !== '1') return;

        if (isBot($this->ua)) {
            $this->reasons[] = 'bot';
            $this->fraudScore = max($this->fraudScore, 90);
            return;
        }

        if (empty($this->ua) || strlen($this->ua) < 10) {
            $this->reasons[] = 'suspicious_ua';
            $this->fraudScore = max($this->fraudScore, 75);
        }
    }

    private function checkVPN(): void {
        if (setting('fraud_vpn', '1') !== '1') return;

        // ── Layer 0: Built-in detection (works with NO API keys configured) ──────
        // Uses header fingerprinting, ASN/ISP heuristics, and a curated CIDR table
        // of known VPN providers and datacenter ranges. No external calls required.
        // Passes cached geo data in so no extra HTTP request is needed when geo
        // has already been resolved earlier in the request lifecycle.
        $builtIn = VpnDetector::detect($this->ip);
        if ($builtIn['detected']) {
            $reason = $builtIn['reason'] ?: 'proxy';
            if (!in_array($reason, $this->reasons, true)) {
                $this->reasons[]  = $reason;
                $this->fraudScore = max($this->fraudScore, (int)($builtIn['score'] ?? 80));
            }
            // Tag detail source so admin log shows it came from built-in
            if (!empty($builtIn['detail'])) {
                // Store detail for logging — picked up in track/index.php detail string
                $this->vpnDetail = 'builtin:' . $builtIn['detail'];
            }
        }

        // ── Layer 1: ProxyCheck.io (API key optional — enriches built-in result) ─
        $apiKey = setting('proxycheck_key', '');
        if ($apiKey && function_exists('curl_init')) {
            $url = "https://proxycheck.io/v2/{$this->ip}?key={$apiKey}&vpn=1&asn=1&risk=1";
            $res = self::curlGet($url);
            if ($res !== false) {
                $data = json_decode($res, true);
                if (is_array($data) && isset($data[$this->ip])) {
                    $ipData  = $data[$this->ip];
                    $isProxy = ($ipData['proxy'] ?? '') === 'yes';
                    $type    = strtolower((string)($ipData['type'] ?? ''));
                    if ($isProxy) {
                        if ($type === 'tor') {
                            if (!in_array('tor', $this->reasons, true))         $this->reasons[] = 'tor';
                            $this->fraudScore = max($this->fraudScore, 95);
                        } elseif ($type === 'vpn') {
                            if (!in_array('vpn', $this->reasons, true))         $this->reasons[] = 'vpn';
                            $this->fraudScore = max($this->fraudScore, 88);
                        } elseif (in_array($type, ['hosting', 'datacenter', 'server'], true)) {
                            if (!in_array('datacenter', $this->reasons, true))  $this->reasons[] = 'datacenter';
                            $this->fraudScore = max($this->fraudScore, 80);
                        } else {
                            if (!in_array('proxy', $this->reasons, true))       $this->reasons[] = 'proxy';
                            $this->fraudScore = max($this->fraudScore, 85);
                        }
                    }
                }
            }
        }

        // ── Layer 2: IPHub fallback ───────────────────────────────────────────────
        $alreadyFlagged = array_intersect(['vpn','proxy','tor','datacenter'], $this->reasons);
        if (empty($alreadyFlagged)) {
            $iphubKey = setting('iphub_key', '');
            if ($iphubKey && function_exists('curl_init')) {
                $url = "https://v2.api.iphub.info/ip/{$this->ip}";
                $res = self::curlGet($url, ['X-Key: ' . $iphubKey]);
                if ($res !== false) {
                    $data = json_decode($res, true);
                    if (is_array($data)) {
                        $block = (int)($data['block'] ?? -1);
                        if ($block === 1) {
                            $this->reasons[]  = 'datacenter';
                            $this->fraudScore = max($this->fraudScore, 78);
                        } elseif ($block >= 2) {
                            $this->reasons[]  = 'vpn';
                            $this->fraudScore = max($this->fraudScore, 85);
                        }
                    }
                }
            }
        }
    }

    /**
     * Shared cURL helper used by VPN and IPQS checks.
     * Returns response body string on success, false on any error.
     * Never throws — all errors are suppressed so a bad API never blocks traffic.
     */
    private static function curlGet(string $url, array $headers = []): string|false {
        if (!function_exists('curl_init')) return false;
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_USERAGENT      => 'eliteali.com/2 FraudDetector',
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            if ($body === false || $err || $code < 200 || $code >= 300) return false;
            return (string)$body;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Return 24-hour blocking summary for dashboard widgets.
     * Returns ['total' => int, 'unique_ips' => int, 'top_reason' => string]
     */
    public static function getBlockingStats24h(): array {
        try {
            $row = db()->query(
                "SELECT COUNT(*) AS total, COUNT(DISTINCT ip) AS unique_ips FROM blocked_traffic_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)"
            )->fetch();
            $top = db()->query(
                "SELECT reason FROM blocked_traffic_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) GROUP BY reason ORDER BY COUNT(*) DESC LIMIT 1"
            )->fetchColumn();
            return [
                'total'      => (int)($row['total'] ?? 0),
                'unique_ips' => (int)($row['unique_ips'] ?? 0),
                'top_reason' => (string)($top ?: ''),
            ];
        } catch (Exception $e) {
            return ['total' => 0, 'unique_ips' => 0, 'top_reason' => ''];
        }
    }

    /**
     * IPQualityScore — rich fraud detection.
     * Returns a 0–100 fraud_score plus VPN/proxy/tor/bot/abuse flags.
     */
    private function checkIpqs(): void {
        $apiKey = setting('ipqs_key', '');
        if (!$apiKey) return;
        $threshold = (int)setting('ipqs_threshold', '75');
        if ($threshold < 1 || $threshold > 100) $threshold = 75;

        try {
            $url = 'https://www.ipqualityscore.com/api/json/ip/' . urlencode($apiKey) . '/' . urlencode($this->ip)
                 . '?strictness=1&allow_public_access_points=true&fast=true&mobile=true';
            $res = self::curlGet($url);
            if (!$res) return;
            $data = json_decode($res, true);
            if (!is_array($data) || empty($data['success'])) return;

            $score = (int)($data['fraud_score'] ?? 0);
            $this->fraudScore = max($this->fraudScore, $score);

            if ($score >= $threshold)              { $this->reasons[] = 'ipqs_score_' . $score; }
            if (!empty($data['proxy']))             $this->reasons[] = 'ipqs_proxy';
            if (!empty($data['vpn']) && !in_array('vpn', $this->reasons))        $this->reasons[] = 'vpn';
            if (!empty($data['tor'])  && !in_array('tor', $this->reasons))       $this->reasons[] = 'tor';
            if (!empty($data['active_vpn']))        $this->reasons[] = 'ipqs_active_vpn';
            if (!empty($data['active_tor']))        $this->reasons[] = 'ipqs_active_tor';
            if (!empty($data['recent_abuse']))      $this->reasons[] = 'ipqs_recent_abuse';
            if (!empty($data['bot_status']) && !in_array('bot', $this->reasons)) $this->reasons[] = 'bot';
            if (!empty($data['is_crawler']))        $this->reasons[] = 'ipqs_crawler';
        } catch (Exception $e) {
            // Silent fail — never block traffic on API outage
        }
    }

    private function checkDuplicateClick(): void {
        if (setting('fraud_duplicate', '1') !== '1') return;

        $window = (int)setting('fraud_duplicate_window', '24');
        $s = db()->prepare("SELECT id FROM clicks WHERE ip=? AND affiliate_id=? AND created_at > DATE_SUB(NOW(), INTERVAL ? HOUR) LIMIT 1");
        $s->execute([$this->ip, $this->affiliateId, $window]);
        if ($s->fetch()) {
            $this->reasons[] = 'duplicate';
            $this->fraudScore = max($this->fraudScore, 60);
        }
    }

    public function checkConversionFraud(int $conversionId, string $transactionId): bool {
        if ($transactionId) {
            $s = db()->prepare("SELECT id FROM conversions WHERE transaction_id=? AND id!=?");
            $s->execute([$transactionId, $conversionId]);
            if ($s->fetch()) return true;
        }
        return false;
    }

    public static function logFraud(string $clickId, string $ip, ?int $affiliateId, string $type, string $details = ''): void {
        try {
            $s = db()->prepare("INSERT INTO fraud_logs (click_id, ip, affiliate_id, type, details) VALUES (?,?,?,?,?)");
            $s->execute([$clickId, $ip, $affiliateId, $type, $details]);
        } catch (Exception $e) {}
    }

    public static function banIP(string $ip, string $reason, int $bannedBy, ?string $expiresAt = null): bool {
        try {
            $s = db()->prepare("INSERT INTO ip_bans (ip, reason, banned_by, expires_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE reason=?, banned_by=?, expires_at=?");
            $s->execute([$ip, $reason, $bannedBy, $expiresAt, $reason, $bannedBy, $expiresAt]);
            return true;
        } catch (Exception $e) {
            return false;
        }
    }

    public static function checkRateLimit(string $ip, int $limit = 100, int $window = 60): bool {
        $s = db()->prepare("SELECT COUNT(*) FROM clicks WHERE ip=? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)");
        $s->execute([$ip, $window]);
        return (int)$s->fetchColumn() > $limit;
    }

    /**
     * Classify fraud score into enterprise risk tiers.
     */
    public static function getRiskLevel(int $score): string {
        if ($score >= 85) return 'critical';
        if ($score >= 65) return 'high';
        if ($score >= 35) return 'medium';
        return 'low';
    }

    /**
     * Trigger real-time admin alert and outbound fraud.alert webhook for critical-risk traffic.
     */
    public static function triggerHighRiskAlert(array $context, int $score, array $reasons = []): void {
        if ($score < 85) return;
        try {
            $adminId = db()->query("SELECT id FROM users WHERE role='admin' ORDER BY id ASC LIMIT 1")->fetchColumn();
            if ($adminId && function_exists('notify')) {
                $reasonStr = implode(', ', array_slice($reasons, 0, 5));
                notify((int)$adminId, 'Critical Fraud Alert', "High-risk traffic detected (Score: {$score}/100). Reasons: {$reasonStr}", 'danger');
            }
            require_once __DIR__ . '/webhooks.php';
            WebhookDispatcher::dispatch('fraud.alert', [
                'risk_level' => self::getRiskLevel($score),
                'score'      => $score,
                'reasons'    => $reasons,
                'context'    => $context,
            ]);
        } catch (Throwable $e) {}
    }
}
