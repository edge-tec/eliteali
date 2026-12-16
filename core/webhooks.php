<?php
// ─────────────────────────────────────────────────────────────────────────────
// Enterprise Webhook Dispatcher — HMAC-SHA256 Signed Event Delivery
// ─────────────────────────────────────────────────────────────────────────────

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/migrations/v20261119_03_enterprise_phase3.php';

class WebhookDispatcher {

    public const SUPPORTED_EVENTS = [
        'conversion.created'  => 'Conversion Created',
        'conversion.approved' => 'Conversion Approved',
        'conversion.rejected' => 'Conversion Rejected',
        'fraud.alert'         => 'High-Risk Fraud Alert',
        'payout.requested'    => 'Payout Requested',
    ];

    /**
     * Validate webhook URL scheme (HTTP/HTTPS only) and block internal/loopback/metadata IPs (SSRF guard).
     */
    public static function isAllowedUrl(string $url): bool {
        if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) return false;
        $host = strtolower($parts['host'] ?? '');
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0', '169.254.169.254'], true)) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        } else {
            // Guard against DNS records resolving to loopback/private/metadata IPs
            $resolvedIps = @gethostbynamel($host);
            if (is_array($resolvedIps)) {
                foreach ($resolvedIps as $rip) {
                    if (!filter_var($rip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    /**
     * Generate HMAC-SHA256 signature header value for a JSON payload.
     */
    public static function sign(string $payloadJson, string $secret): string {
        return 'sha256=' . hash_hmac('sha256', $payloadJson, $secret);
    }

    /**
     * Timing-safe verification of an incoming webhook signature header.
     */
    public static function verifySignature(string $payloadJson, string $signatureHeader, string $secret): bool {
        if ($signatureHeader === '' || $secret === '') return false;
        $expected = self::sign($payloadJson, $secret);
        return hash_equals($expected, $signatureHeader);
    }

    /**
     * Dispatch an event to all active subscribed webhooks.
     * Returns the count of webhooks attempted.
     */
    public static function dispatch(string $event, array $data, ?int $userId = null): int {
        try {
            run_migration_v20261119_03();
            $sql = "SELECT * FROM webhooks WHERE status='active'";
            $params = [];
            if ($userId !== null) {
                $sql .= " AND (user_id IS NULL OR user_id=?)";
                $params[] = $userId;
            }
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $webhooks = $stmt->fetchAll();
        } catch (Throwable $e) {
            return 0;
        }

        $attempted = 0;
        foreach ($webhooks as $wh) {
            $events = array_filter(array_map('trim', explode(',', (string)($wh['events'] ?? ''))));
            if (!in_array('*', $events, true) && !in_array($event, $events, true)) {
                continue;
            }
            self::sendSingle($wh, $event, $data);
            $attempted++;
        }
        return $attempted;
    }

    /**
     * Send a single signed webhook HTTP POST and log the delivery attempt.
     */
    public static function sendSingle(array $webhook, string $event, array $data): array {
        $deliveryId = bin2hex(random_bytes(8));
        $envelope = [
            'id'        => $deliveryId,
            'event'     => $event,
            'timestamp' => date('c'),
            'data'      => $data,
        ];
        $payloadJson = json_encode($envelope, JSON_UNESCAPED_SLASHES);
        $signature   = self::sign($payloadJson, (string)($webhook['secret'] ?? ''));

        $code = 0;
        $body = '';
        if (!self::isAllowedUrl((string)($webhook['url'] ?? ''))) {
            $body = 'BLOCKED: Disallowed or internal webhook URL';
        } elseif (function_exists('curl_init')) {
            try {
                $ch = curl_init((string)$webhook['url']);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $payloadJson,
                    CURLOPT_TIMEOUT        => 3,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_HTTPHEADER     => [
                        'Content-Type: application/json',
                        'User-Agent: EdgeCash-Webhook/3.0',
                        'X-EdgeCash-Event: ' . $event,
                        'X-EdgeCash-Delivery: ' . $deliveryId,
                        'X-EdgeCash-Signature: ' . $signature,
                    ],
                ]);
                $res = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $body = ($res === false) ? ('CURL_ERROR: ' . curl_error($ch)) : (string)$res;
                curl_close($ch);
            } catch (Throwable $e) {
                $body = 'EXCEPTION: ' . $e->getMessage();
            }
        }

        $status = ($code >= 200 && $code < 300) ? 'success' : 'failed';

        // Real-time Async Retry Queue fallback for failed outbound webhooks
        if ($status === 'failed' && self::isAllowedUrl((string)($webhook['url'] ?? ''))) {
            try {
                require_once __DIR__ . '/services/DeliveryQueueService.php';
                (new DeliveryQueueService(db()))->enqueue(
                    'webhook',
                    isset($webhook['id']) ? (int)$webhook['id'] : null,
                    (string)$webhook['url'],
                    'POST',
                    [
                        'Content-Type'         => 'application/json',
                        'User-Agent'           => 'EdgeCash-Webhook/3.0',
                        'X-EdgeCash-Event'     => $event,
                        'X-EdgeCash-Delivery'  => $deliveryId,
                        'X-EdgeCash-Signature' => $signature,
                    ],
                    $payloadJson,
                    5,
                    substr($body, 0, 500),
                    $code,
                    60
                );
            } catch (Throwable $qe) {}
        }

        try {
            db()->prepare("INSERT INTO webhook_logs (webhook_id, event, payload, response_code, response_body, status) VALUES (?,?,?,?,?,?)")
               ->execute([
                   $webhook['id'],
                   $event,
                   substr($payloadJson, 0, 2000),
                   $code,
                   substr($body, 0, 500),
                   $status,
               ]);
        } catch (Throwable $e) {}

        return [
            'ok'     => $status === 'success',
            'code'   => $code,
            'status' => $status,
            'body'   => $body,
        ];
    }
}
