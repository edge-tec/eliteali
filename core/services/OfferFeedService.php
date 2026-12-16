<?php
require_once __DIR__ . '/CryptoVault.php';

/**
 * Enterprise Offer Feed / Demand API Importer (Affise CPAPI / Everflow / Tune / Generic JSON).
 * Synchronizes external network offers with configurable network margin % and encrypted API keys.
 */
class OfferFeedService {

    private PDO $db;
    private $httpFetcher;

    public function __construct(?PDO $pdo = null, ?callable $httpFetcher = null) {
        $this->db = $pdo ?? db();
        $this->httpFetcher = $httpFetcher;
    }

    public function createFeed(array $data): int {
        $name = trim((string)($data['name'] ?? ''));
        $url  = trim((string)($data['api_url'] ?? ''));
        $type = in_array($data['network_type'] ?? '', ['everflow','affise','tune','generic_json'], true) ? $data['network_type'] : 'generic_json';
        if ($name === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Valid feed name and API URL required.');
        }
        $key    = trim((string)($data['api_key'] ?? ''));
        $encKey = $key !== '' ? CryptoVault::encrypt($key) : null;
        $margin = max(0.0, min(90.0, (float)($data['default_margin_pct'] ?? 20.0)));
        $autoAct = !empty($data['auto_activate']) ? 1 : 0;

        $st = $this->db->prepare(
            "INSERT INTO offer_feeds (name, network_type, api_url, api_key_enc, default_margin_pct, auto_activate, status)
             VALUES (?,?,?,?,?,?,'active')"
        );
        $st->execute([$name, $type, $url, $encKey, $margin, $autoAct]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Normalize external network JSON payload (Everflow, Affise, Tune, or Generic) into eliteali.com offer rows.
     */
    public static function normalizeOffers(string $networkType, array $payload): array {
        $rawList = [];
        if ($networkType === 'everflow') {
            $rawList = $payload['offers'] ?? $payload['data'] ?? [];
        } elseif ($networkType === 'affise') {
            $rawList = $payload['offers'] ?? [];
        } elseif ($networkType === 'tune') {
            $rawList = isset($payload['response']['data']) ? array_values($payload['response']['data']) : ($payload['offers'] ?? []);
        } else {
            $rawList = $payload['offers'] ?? $payload['data'] ?? (array_is_list($payload) ? $payload : []);
        }

        $out = [];
        foreach ($rawList as $item) {
            if (!is_array($item)) continue;
            // Tune wraps each row under 'Offer'
            $row = isset($item['Offer']) && is_array($item['Offer']) ? $item['Offer'] : $item;
            $name = trim((string)($row['name'] ?? $row['title'] ?? ''));
            $url  = trim((string)($row['tracking_url'] ?? $row['preview_url'] ?? $row['url'] ?? $row['link'] ?? ''));
            $rev  = (float)($row['revenue'] ?? $row['payout'] ?? $row['default_payout'] ?? 0);
            if ($name === '' || $url === '') continue;

            $geos = $row['geo_targets'] ?? $row['countries'] ?? '';
            if (is_array($geos)) $geos = implode(',', $geos);

            $out[] = [
                'name'        => substr($name, 0, 255),
                'url'         => substr($url, 0, 1000),
                'revenue'     => round($rev, 4),
                'currency'    => strtoupper(substr((string)($row['currency'] ?? 'USD'), 0, 10)),
                'geo_targets' => strtoupper(trim((string)$geos)) ?: null,
                'category'    => substr(trim((string)($row['category'] ?? 'Feed Import')), 0, 80),
            ];
        }
        return $out;
    }

    /**
     * Execute feed sync and upsert offers with network margin applied.
     */
    public function syncFeed(int $feedId): array {
        $st = $this->db->prepare("SELECT * FROM offer_feeds WHERE id=? LIMIT 1");
        $st->execute([$feedId]);
        $feed = $st->fetch();
        if (!$feed) return ['ok' => false, 'error' => 'Feed not found'];

        $apiKey = CryptoVault::decrypt($feed['api_key_enc'] ?? null) ?? '';
        $raw = $this->fetchUrl((string)$feed['api_url'], $apiKey, (string)$feed['network_type']);
        if (!$raw['ok']) return ['ok' => false, 'error' => $raw['error']];

        $decoded = json_decode((string)$raw['body'], true);
        if (!is_array($decoded)) return ['ok' => false, 'error' => 'Invalid JSON response from feed'];

        $offers = self::normalizeOffers((string)$feed['network_type'], $decoded);
        $marginPct = (float)$feed['default_margin_pct'];
        $status = !empty($feed['auto_activate']) ? 'active' : 'paused';
        $imported = 0;

        foreach ($offers as $o) {
            $payout = round($o['revenue'] * (1 - ($marginPct / 100)), 4);
            $chk = $this->db->prepare("SELECT id FROM offers WHERE name=? LIMIT 1");
            $chk->execute([$o['name']]);
            $existingId = $chk->fetchColumn();
            if ($existingId) {
                $this->db->prepare("UPDATE offers SET url=?, revenue=?, payout=?, geo_targets=? WHERE id=?")
                         ->execute([$o['url'], $o['revenue'], $payout, $o['geo_targets'], $existingId]);
            } else {
                $this->db->prepare("INSERT INTO offers (name, url, payout, revenue, payout_type, category, geo_targets, status) VALUES (?,?,?,?,'CPA',?,?,?)")
                         ->execute([$o['name'], $o['url'], $payout, $o['revenue'], $o['category'], $o['geo_targets'], $status]);
            }
            $imported++;
        }

        $this->db->prepare("UPDATE offer_feeds SET last_synced_at=?, last_sync_count=? WHERE id=?")
                 ->execute([date('Y-m-d H:i:s'), $imported, $feedId]);

        return ['ok' => true, 'imported' => $imported];
    }

    private function fetchUrl(string $url, string $apiKey, string $networkType): array {
        if ($this->httpFetcher !== null) {
            return ($this->httpFetcher)($url, $apiKey, $networkType);
        }
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            if ($networkType === 'everflow') $headers[] = 'X-Eflow-API-Key: ' . $apiKey;
            elseif ($networkType === 'affise') $headers[] = 'API-Key: ' . $apiKey;
            else $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        if ($body === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => $err ?: ('HTTP ' . $code)];
        }
        return ['ok' => true, 'body' => (string)$body];
    }
}
