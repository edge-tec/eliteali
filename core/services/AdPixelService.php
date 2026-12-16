<?php
require_once __DIR__ . '/CryptoVault.php';

/**
 * Enterprise Ad Platform Server-Side Conversion API (S2S Pixel) Dispatcher.
 * Supports:
 *  - Meta / Facebook Conversions API (CAPI v20.0)
 *  - TikTok Events API (v1.3)
 *  - Google Ads / GA4 Measurement Protocol
 *  - Snapchat Conversions API (v2)
 * Access tokens are encrypted at rest via CryptoVault.
 */
class AdPixelService {

    public const PLATFORMS = [
        'meta_capi'     => 'Meta / Facebook CAPI',
        'tiktok_events' => 'TikTok Events API',
        'google_ads'    => 'Google Ads / GA4 MP',
        'snapchat_capi' => 'Snapchat CAPI',
    ];

    private PDO $db;
    private $httpSender;

    public function __construct(?PDO $pdo = null, ?callable $httpSender = null) {
        $this->db = $pdo ?? db();
        $this->httpSender = $httpSender;
    }

    public function savePixel(array $data): int {
        $platform = array_key_exists($data['platform'] ?? '', self::PLATFORMS) ? $data['platform'] : 'meta_capi';
        $pixelId  = trim((string)($data['pixel_id'] ?? ''));
        $token    = trim((string)($data['access_token'] ?? ''));
        if ($pixelId === '') {
            throw new InvalidArgumentException('Pixel / Measurement ID is required.');
        }
        $affId   = !empty($data['affiliate_id']) ? (int)$data['affiliate_id'] : null;
        $offerId = !empty($data['offer_id']) ? (int)$data['offer_id'] : null;
        $event   = trim((string)($data['event_name'] ?? 'Purchase')) ?: 'Purchase';
        $testCd  = trim((string)($data['test_event_code'] ?? '')) ?: null;
        $encTok  = $token !== '' ? CryptoVault::encrypt($token) : null;

        $st = $this->db->prepare(
            "INSERT INTO ad_platform_pixels (affiliate_id, offer_id, platform, pixel_id, access_token_enc, event_name, test_event_code, status)
             VALUES (?,?,?,?,?,?,?,'active')"
        );
        $st->execute([$affId, $offerId, $platform, substr($pixelId, 0, 128), $encTok, substr($event, 0, 64), $testCd]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Build platform-specific S2S payload and endpoint URL.
     */
    public static function buildRequest(array $pixel, array $conv, string $token): array {
        $platform = (string)$pixel['platform'];
        $pixelId  = (string)$pixel['pixel_id'];
        $event    = (string)($pixel['event_name'] ?: 'Purchase');
        $value    = round((float)($conv['payout'] ?? 0), 2);
        $currency = strtoupper((string)($conv['currency'] ?? 'USD'));
        $eventId  = 'ec_conv_' . (string)($conv['conversion_id'] ?? $conv['click_id'] ?? bin2hex(random_bytes(4)));
        $ip       = (string)($conv['ip'] ?? '');
        $ua       = (string)($conv['user_agent'] ?? '');
        $clickId  = (string)($conv['click_id'] ?? '');
        $now      = time();

        if ($platform === 'meta_capi') {
            $body = [
                'data' => [[
                    'event_name'    => $event,
                    'event_time'    => $now,
                    'event_id'      => $eventId,
                    'action_source' => 'website',
                    'user_data'     => array_filter([
                        'client_ip_address' => $ip ?: null,
                        'client_user_agent' => $ua ?: null,
                        'fbc'               => !empty($conv['fbclid']) ? ('fb.1.' . $now . '.' . $conv['fbclid']) : null,
                        'external_id'       => $clickId ? [hash('sha256', $clickId)] : null,
                    ]),
                    'custom_data'   => ['currency' => $currency, 'value' => $value],
                ]],
            ];
            if (!empty($pixel['test_event_code'])) {
                $body['test_event_code'] = $pixel['test_event_code'];
            }
            return [
                'url'     => 'https://graph.facebook.com/v20.0/' . rawurlencode($pixelId) . '/events?access_token=' . rawurlencode($token),
                'headers' => ['Content-Type: application/json'],
                'body'    => json_encode($body, JSON_UNESCAPED_SLASHES),
            ];
        }

        if ($platform === 'tiktok_events') {
            $body = [
                'pixel_code' => $pixelId,
                'event'      => $event,
                'event_id'   => $eventId,
                'timestamp'  => gmdate('c', $now),
                'context'    => [
                    'ip'         => $ip,
                    'user_agent' => $ua,
                    'ad'         => array_filter(['callback' => $conv['ttclid'] ?? $clickId ?: null]),
                ],
                'properties' => ['currency' => $currency, 'value' => $value],
            ];
            if (!empty($pixel['test_event_code'])) {
                $body['test_event_code'] = $pixel['test_event_code'];
            }
            return [
                'url'     => 'https://business-api.tiktok.com/open_api/v1.3/pixel/track/',
                'headers' => ['Content-Type: application/json', 'Access-Token: ' . $token],
                'body'    => json_encode($body, JSON_UNESCAPED_SLASHES),
            ];
        }

        if ($platform === 'snapchat_capi') {
            $body = [
                'pixel_id'        => $pixelId,
                'event_type'      => strtoupper($event),
                'event_conversion_type' => 'WEB',
                'timestamp'       => (string)($now * 1000),
                'client_dedup_id' => $eventId,
                'hashed_ip_address' => $ip ? hash('sha256', $ip) : null,
                'price'           => (string)$value,
                'currency'        => $currency,
            ];
            return [
                'url'     => 'https://tr.snapchat.com/v2/conversion',
                'headers' => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
                'body'    => json_encode($body, JSON_UNESCAPED_SLASHES),
            ];
        }

        // Google Ads / GA4 Measurement Protocol
        $body = [
            'client_id' => $clickId ?: $eventId,
            'events'    => [[
                'name'   => strtolower($event),
                'params' => [
                    'currency'       => $currency,
                    'value'          => $value,
                    'transaction_id' => $eventId,
                ],
            ]],
        ];
        return [
            'url'     => 'https://www.google-analytics.com/mp/collect?measurement_id=' . rawurlencode($pixelId) . '&api_secret=' . rawurlencode($token),
            'headers' => ['Content-Type: application/json'],
            'body'    => json_encode($body, JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * Dispatch all matching active pixels for a conversion (affiliate-scoped or global, offer-scoped or all).
     */
    public function dispatchForConversion(array $conv): array {
        $affId   = (int)($conv['affiliate_id'] ?? 0);
        $offerId = (int)($conv['offer_id'] ?? 0);

        $st = $this->db->prepare(
            "SELECT * FROM ad_platform_pixels
             WHERE status='active'
               AND (affiliate_id IS NULL OR affiliate_id=?)
               AND (offer_id IS NULL OR offer_id=?)
             ORDER BY id ASC"
        );
        $st->execute([$affId, $offerId]);
        $pixels = $st->fetchAll();

        $results = [];
        foreach ($pixels as $px) {
            $token = CryptoVault::decrypt($px['access_token_enc'] ?? null) ?? '';
            if ($token === '') continue;

            $req = self::buildRequest($px, $conv, $token);
            $res = $this->sendHttp($req['url'], $req['headers'], (string)$req['body']);
            $ok  = $res['code'] >= 200 && $res['code'] < 300;

            try {
                $this->db->prepare(
                    "INSERT INTO ad_pixel_logs (pixel_config_id, conversion_id, platform, http_code, response_body, status)
                     VALUES (?,?,?,?,?,?)"
                )->execute([
                    (int)$px['id'],
                    !empty($conv['conversion_id']) ? (int)$conv['conversion_id'] : null,
                    (string)$px['platform'],
                    (int)$res['code'],
                    substr((string)$res['body'], 0, 1000),
                    $ok ? 'sent' : 'failed',
                ]);
            } catch (Throwable $e) {}

            $results[] = ['pixel_id' => (int)$px['id'], 'platform' => $px['platform'], 'ok' => $ok, 'code' => $res['code']];
        }
        return $results;
    }

    private function sendHttp(string $url, array $headers, string $body): array {
        if ($this->httpSender !== null) {
            return ($this->httpSender)($url, $headers, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = $resp === false ? curl_error($ch) : '';
        curl_close($ch);
        return ['code' => $code, 'body' => $err ?: (string)$resp];
    }
}
