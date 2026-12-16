<?php
/**
 * DomainHealthService — Custom Tracking Domain DNS/CNAME & TLS/SSL Certificate Expiry Monitor.
 */
require_once __DIR__ . '/../migrations/v20261204_01_enterprise_pro_ultra.php';

class DomainHealthService
{
    private PDO $db;

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? db();
        try { run_migration_v20261204_01($this->db); } catch (Throwable $e) {}
    }

    /**
     * Check DNS resolution, SSL certificate validity/expiry, and HTTP reachability for a domain.
     * Supports optional $probe callable for deterministic offline unit tests.
     */
    public function checkDomain(string $domain, ?int $domainId = null, ?callable $probe = null): array
    {
        $clean = strtolower(trim(preg_replace('#^https?://#i', '', $domain)));
        $clean = explode('/', $clean)[0];
        $clean = explode(':', $clean)[0];
        if ($clean === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $clean)) {
            return ['ok' => false, 'error' => 'Invalid domain hostname'];
        }

        if ($probe !== null) {
            $res = $probe($clean);
        } else {
            $res = $this->liveProbe($clean);
        }

        $dnsOk    = !empty($res['dns_resolved']);
        $sslOk    = !empty($res['ssl_valid']);
        $daysLeft = isset($res['ssl_days_left']) ? (int)$res['ssl_days_left'] : null;
        $httpCode = isset($res['http_status']) ? (int)$res['http_status'] : null;

        if (!$dnsOk || !$sslOk || ($daysLeft !== null && $daysLeft <= 0)) {
            $health = 'critical';
        } elseif (($daysLeft !== null && $daysLeft <= 14) || ($httpCode !== null && $httpCode >= 500)) {
            $health = 'warning';
        } else {
            $health = 'healthy';
        }

        $now = date('Y-m-d H:i:s');
        try {
            $chk = $this->db->prepare("SELECT id FROM domain_health_checks WHERE domain=? LIMIT 1");
            $chk->execute([$clean]);
            if ($chk->fetchColumn()) {
                $this->db->prepare(
                    "UPDATE domain_health_checks
                     SET domain_id=?, dns_resolved=?, dns_records=?, ssl_valid=?, ssl_issuer=?, ssl_expires_at=?, ssl_days_left=?, http_status=?, latency_ms=?, health_status=?, last_error=?, checked_at=?
                     WHERE domain=?"
                )->execute([
                    $domainId, $dnsOk ? 1 : 0, substr((string)($res['dns_records'] ?? ''), 0, 500),
                    $sslOk ? 1 : 0, substr((string)($res['ssl_issuer'] ?? ''), 0, 190),
                    $res['ssl_expires_at'] ?? null, $daysLeft, $httpCode,
                    isset($res['latency_ms']) ? (int)$res['latency_ms'] : null,
                    $health, !empty($res['last_error']) ? substr((string)$res['last_error'], 0, 500) : null,
                    $now, $clean,
                ]);
            } else {
                $this->db->prepare(
                    "INSERT INTO domain_health_checks
                     (domain_id, domain, dns_resolved, dns_records, ssl_valid, ssl_issuer, ssl_expires_at, ssl_days_left, http_status, latency_ms, health_status, last_error, checked_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)"
                )->execute([
                    $domainId, $clean, $dnsOk ? 1 : 0, substr((string)($res['dns_records'] ?? ''), 0, 500),
                    $sslOk ? 1 : 0, substr((string)($res['ssl_issuer'] ?? ''), 0, 190),
                    $res['ssl_expires_at'] ?? null, $daysLeft, $httpCode,
                    isset($res['latency_ms']) ? (int)$res['latency_ms'] : null,
                    $health, !empty($res['last_error']) ? substr((string)$res['last_error'], 0, 500) : null,
                    $now,
                ]);
            }
        } catch (Throwable $e) {}

        return array_merge($res, [
            'ok'            => true,
            'domain'        => $clean,
            'health_status' => $health,
            'checked_at'    => $now,
        ]);
    }

    public function checkAllDomains(?callable $probe = null): array
    {
        $checked = [];
        $seen = [];
        try {
            $rows = $this->db->query("SELECT id, domain FROM domains ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $d = strtolower(trim((string)$r['domain']));
                if ($d !== '' && !isset($seen[$d])) {
                    $seen[$d] = true;
                    $checked[] = $this->checkDomain($d, (int)$r['id'], $probe);
                }
            }
        } catch (Throwable $e) {}

        // Also monitor primary SITE_URL host
        if (defined('SITE_URL') && SITE_URL !== '') {
            $host = strtolower((string)(parse_url(SITE_URL, PHP_URL_HOST) ?? ''));
            if ($host !== '' && !isset($seen[$host])) {
                $checked[] = $this->checkDomain($host, null, $probe);
            }
        }
        return $checked;
    }

    public function getHealthMap(): array
    {
        $map = [];
        try {
            foreach ($this->db->query("SELECT * FROM domain_health_checks") as $row) {
                $map[strtolower($row['domain'])] = $row;
            }
        } catch (Throwable $e) {}
        return $map;
    }

    private function liveProbe(string $host): array
    {
        $out = [
            'dns_resolved'   => false,
            'dns_records'    => '',
            'ssl_valid'      => false,
            'ssl_issuer'     => null,
            'ssl_expires_at' => null,
            'ssl_days_left'  => null,
            'http_status'    => null,
            'latency_ms'     => null,
            'last_error'     => null,
        ];

        // 1. DNS A + CNAME lookup
        $records = [];
        if (function_exists('dns_get_record')) {
            $a = @dns_get_record($host, DNS_A | DNS_CNAME) ?: [];
            foreach ($a as $rec) {
                if (!empty($rec['ip'])) $records[] = 'A:' . $rec['ip'];
                elseif (!empty($rec['target'])) $records[] = 'CNAME:' . $rec['target'];
            }
        }
        if (empty($records)) {
            $ip = @gethostbyname($host);
            if ($ip && $ip !== $host) $records[] = 'A:' . $ip;
        }
        $out['dns_resolved'] = !empty($records);
        $out['dns_records']  = implode(', ', array_slice($records, 0, 4));
        if (!$out['dns_resolved']) {
            $out['last_error'] = 'DNS resolution failed';
            return $out;
        }

        // 2. TLS/SSL certificate inspection
        $ctx = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'SNI_enabled'       => true,
                'peer_name'         => $host,
            ],
        ]);
        $t0 = microtime(true);
        $sock = @stream_socket_client("ssl://{$host}:443", $errno, $errstr, 4, STREAM_CLIENT_CONNECT, $ctx);
        if ($sock) {
            $params = stream_context_get_params($sock);
            $certRes = $params['options']['ssl']['peer_certificate'] ?? null;
            if ($certRes && function_exists('openssl_x509_parse')) {
                $parsed = @openssl_x509_parse($certRes);
                if (is_array($parsed) && !empty($parsed['validTo_time_t'])) {
                    $expTs = (int)$parsed['validTo_time_t'];
                    $days  = (int)floor(($expTs - time()) / 86400);
                    $out['ssl_valid']      = ($days > 0);
                    $out['ssl_expires_at'] = date('Y-m-d H:i:s', $expTs);
                    $out['ssl_days_left']  = $days;
                    $out['ssl_issuer']     = (string)($parsed['issuer']['O'] ?? $parsed['issuer']['CN'] ?? 'Unknown CA');
                }
            }
            fclose($sock);
        } else {
            $out['last_error'] = "SSL handshake failed: {$errstr}";
        }

        // 3. HTTPS Reachability & Latency
        if (function_exists('curl_init')) {
            $ch = curl_init("https://{$host}/");
            curl_setopt_array($ch, [
                CURLOPT_NOBODY         => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT      => 'eliteali.com-DomainMonitor/2.0',
            ]);
            @curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = (string)curl_error($ch);
            curl_close($ch);
            $out['http_status'] = $code ?: null;
            $out['latency_ms']  = (int)round((microtime(true) - $t0) * 1000);
            if ($code === 0 && $err !== '' && !$out['last_error']) {
                $out['last_error'] = $err;
            }
        }
        return $out;
    }
}
