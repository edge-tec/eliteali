<?php
/**
 * SeoIndexingService
 * IndexNow API integration, Google Indexing API queue submission, and Search Engine ping service.
 */

class SeoIndexingService {
    /**
     * Submit URL to IndexNow API (Bing, Yandex, Seznam, Naver)
     */
    public static function submitIndexNow(string $url): array {
        $apiKey = setting('indexnow_api_key', '');
        if (empty($apiKey)) {
            return ['success' => false, 'message' => 'IndexNow API Key not configured.'];
        }

        $host = parse_url($url, PHP_URL_HOST) ?? parse_url(defined('SITE_URL') ? SITE_URL : '', PHP_URL_HOST);
        $endpoint = 'https://api.indexnow.org/indexnow';

        $payload = [
            'host' => $host,
            'key' => $apiKey,
            'keyLocation' => (defined('SITE_URL') ? SITE_URL : '') . '/' . $apiKey . '.txt',
            'urlList' => [$url]
        ];

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $success = ($httpCode === 200 || $httpCode === 202);

        // Queue log entry
        try {
            $pdo = db();
            $stmt = $pdo->prepare("INSERT INTO seo_index_queue (url, engine, action_type, status, response_code, response_body, processed_at) VALUES (?, 'indexnow', 'URL_UPDATED', ?, ?, ?, NOW())");
            $stmt->execute([$url, $success ? 'submitted' : 'failed', $httpCode, substr((string)$response, 0, 500)]);
        } catch (Exception $e) {}

        return [
            'success' => $success,
            'code' => $httpCode,
            'response' => $response
        ];
    }

    /**
     * Ping Google & Bing Sitemaps
     */
    public static function pingSitemaps(): array {
        $siteUrl = rtrim(setting('website_url', defined('SITE_URL') ? SITE_URL : 'https://eliteali.com'), '/');
        $sitemapUrl = urlencode($siteUrl . '/sitemap.xml');

        $pingUrls = [
            'google' => "https://www.google.com/ping?sitemap={$sitemapUrl}",
            'bing' => "https://www.bing.com/ping?sitemap={$sitemapUrl}"
        ];

        $results = [];
        foreach ($pingUrls as $engine => $pingUrl) {
            $ch = curl_init($pingUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_USERAGENT => 'eliteali.com-SEO-Engine/1.0'
            ]);
            curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $results[$engine] = $code;
        }

        return $results;
    }
}
