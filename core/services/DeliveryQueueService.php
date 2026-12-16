<?php
/**
 * DeliveryQueueService — Async Outbound Postback & Webhook Retry Queue with Exponential Backoff.
 *
 * Guarantees zero lost conversions or webhooks during transient network/5xx outages:
 *  - Backoff schedule: 1m → 5m → 15m → 60m → 360m (configurable max_attempts)
 *  - Moves permanently failing URLs to `dead_letter` for Admin inspection & 1-click Retry
 *  - Prevents self-loops via `X-Postback-Source: EdgeCash` header
 */
require_once __DIR__ . '/../migrations/v20261204_01_enterprise_pro_ultra.php';

class DeliveryQueueService
{
    private PDO $db;
    private const BACKOFF_SECONDS = [60, 300, 900, 3600, 21600];

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? db();
        try { run_migration_v20261204_01($this->db); } catch (Throwable $e) {}
    }

    public function enqueue(
        string $deliveryType,
        ?int $referenceId,
        string $targetUrl,
        string $httpMethod = 'GET',
        array $headers = [],
        ?string $payloadBody = null,
        int $maxAttempts = 5,
        ?string $initialError = null,
        ?int $initialHttpCode = null,
        int $delaySeconds = 60
    ): ?int {
        $targetUrl = trim($targetUrl);
        if ($targetUrl === '' || !preg_match('#^https?://#i', $targetUrl)) {
            return null;
        }
        $method = strtoupper($httpMethod) === 'POST' ? 'POST' : 'GET';
        $nextAt = date('Y-m-d H:i:s', time() + max(0, $delaySeconds));
        try {
            $st = $this->db->prepare(
                "INSERT INTO outbound_delivery_queue
                 (delivery_type, reference_id, target_url, http_method, headers_json, payload_body, status, attempts, max_attempts, next_retry_at, last_http_code, last_error, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?, ?, ?)"
            );
            $st->execute([
                $deliveryType,
                $referenceId,
                substr($targetUrl, 0, 2000),
                $method,
                !empty($headers) ? json_encode($headers, JSON_UNESCAPED_SLASHES) : null,
                $payloadBody,
                max(1, min(10, $maxAttempts)),
                $nextAt,
                $initialHttpCode,
                $initialError ? substr($initialError, 0, 500) : null,
                date('Y-m-d H:i:s'),
            ]);
            return (int)$this->db->lastInsertId();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Process all pending jobs whose next_retry_at <= now.
     * Optional $transport callable($url, $method, $headers, $body) for deterministic unit testing.
     */
    public function processDue(int $limit = 50, ?callable $transport = null): array
    {
        $now = date('Y-m-d H:i:s');
        $st = $this->db->prepare(
            "SELECT * FROM outbound_delivery_queue
             WHERE status='pending' AND next_retry_at <= ?
             ORDER BY id ASC LIMIT " . max(1, min(200, $limit))
        );
        $st->execute([$now]);
        $jobs = $st->fetchAll(PDO::FETCH_ASSOC);

        $summary = ['processed' => 0, 'delivered' => 0, 'rescheduled' => 0, 'dead_letter' => 0];
        foreach ($jobs as $job) {
            $res = $this->deliverJob($job, $transport);
            $summary['processed']++;
            if ($res['status'] === 'delivered') $summary['delivered']++;
            elseif ($res['status'] === 'dead_letter') $summary['dead_letter']++;
            else $summary['rescheduled']++;
        }
        return $summary;
    }

    public function retryNow(int $id, ?callable $transport = null): array
    {
        $st = $this->db->prepare("SELECT * FROM outbound_delivery_queue WHERE id=? LIMIT 1");
        $st->execute([$id]);
        $job = $st->fetch(PDO::FETCH_ASSOC);
        if (!$job) return ['ok' => false, 'error' => 'Queue job not found'];
        return $this->deliverJob($job, $transport);
    }

    public function requeueDeadLetters(): int
    {
        $now = date('Y-m-d H:i:s');
        $st = $this->db->prepare(
            "UPDATE outbound_delivery_queue
             SET status='pending', attempts=0, next_retry_at=?, last_error=NULL
             WHERE status='dead_letter'"
        );
        $st->execute([$now]);
        return $st->rowCount();
    }

    public function purgeDelivered(int $olderThanDays = 14): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(1, $olderThanDays) * 86400);
        $st = $this->db->prepare("DELETE FROM outbound_delivery_queue WHERE status='delivered' AND created_at < ?");
        $st->execute([$cutoff]);
        return $st->rowCount();
    }

    public function getStats(): array
    {
        $since24h = date('Y-m-d H:i:s', time() - 86400);
        $out = ['pending' => 0, 'delivered_24h' => 0, 'dead_letter' => 0, 'total' => 0];
        try {
            $out['pending']       = (int)$this->db->query("SELECT COUNT(*) FROM outbound_delivery_queue WHERE status='pending'")->fetchColumn();
            $out['dead_letter']   = (int)$this->db->query("SELECT COUNT(*) FROM outbound_delivery_queue WHERE status='dead_letter'")->fetchColumn();
            $out['total']         = (int)$this->db->query("SELECT COUNT(*) FROM outbound_delivery_queue")->fetchColumn();
            $st = $this->db->prepare("SELECT COUNT(*) FROM outbound_delivery_queue WHERE status='delivered' AND completed_at >= ?");
            $st->execute([$since24h]);
            $out['delivered_24h'] = (int)$st->fetchColumn();
        } catch (Throwable $e) {}
        return $out;
    }

    public function listItems(?string $status = null, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        if ($status && in_array($status, ['pending', 'processing', 'delivered', 'dead_letter'], true)) {
            $st = $this->db->prepare("SELECT * FROM outbound_delivery_queue WHERE status=? ORDER BY id DESC LIMIT {$limit}");
            $st->execute([$status]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        }
        return $this->db->query("SELECT * FROM outbound_delivery_queue ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function deliverJob(array $job, ?callable $transport = null): array
    {
        $id       = (int)$job['id'];
        $attempts = (int)$job['attempts'] + 1;
        $maxAtt   = max(1, (int)$job['max_attempts']);
        $headers  = $job['headers_json'] ? (json_decode((string)$job['headers_json'], true) ?: []) : [];

        if ($transport !== null) {
            $resp = $transport($job['target_url'], $job['http_method'], $headers, $job['payload_body']);
        } else {
            $resp = $this->httpSend($job['target_url'], $job['http_method'], $headers, $job['payload_body']);
        }

        $code = (int)($resp['code'] ?? $resp['http_code'] ?? 0);
        $body = substr((string)($resp['body'] ?? ''), 0, 500);
        $err  = (string)($resp['error'] ?? '');

        if ($code >= 200 && $code < 300) {
            $now = date('Y-m-d H:i:s');
            $this->db->prepare(
                "UPDATE outbound_delivery_queue
                 SET status='delivered', attempts=?, last_http_code=?, last_response=?, last_error=NULL, completed_at=?
                 WHERE id=?"
            )->execute([$attempts, $code, $body, $now, $id]);
            return ['ok' => true, 'status' => 'delivered', 'http_code' => $code];
        }

        $isDead = ($attempts >= $maxAtt);
        $newStatus = $isDead ? 'dead_letter' : 'pending';
        $delayIdx  = min($attempts - 1, count(self::BACKOFF_SECONDS) - 1);
        $nextAt    = date('Y-m-d H:i:s', time() + self::BACKOFF_SECONDS[$delayIdx]);
        $errMsg    = $err !== '' ? $err : "HTTP {$code}";

        $this->db->prepare(
            "UPDATE outbound_delivery_queue
             SET status=?, attempts=?, next_retry_at=?, last_http_code=?, last_response=?, last_error=?
             WHERE id=?"
        )->execute([$newStatus, $attempts, $nextAt, $code, $body, substr($errMsg, 0, 500), $id]);

        return ['ok' => false, 'status' => $newStatus, 'http_code' => $code, 'error' => $errMsg];
    }

    private function httpSend(string $url, string $method, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['code' => 0, 'body' => '', 'error' => 'cURL extension unavailable'];
        }
        $ch = curl_init($url);
        $hdrLines = ['X-Postback-Source: EdgeCash'];
        foreach ($headers as $k => $v) {
            $hdrLines[] = is_int($k) ? (string)$v : "{$k}: {$v}";
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_HTTPHEADER     => $hdrLines,
            CURLOPT_USERAGENT      => 'eliteali.com-DeliveryQueue/2.0',
        ];
        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body ?? '';
        }
        curl_setopt_array($ch, $opts);
        $respBody = @curl_exec($ch);
        $code     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = (string)curl_error($ch);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($respBody) ? $respBody : '', 'error' => $err];
    }
}
