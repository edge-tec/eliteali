<?php
/**
 * SeoRedirectEngine
 * Handles URL redirection (301, 302, 307, 410), logs 404 errors, and suggests automatic redirects.
 */

class SeoRedirectEngine {
    /**
     * Intercept request and execute redirect if match found in database
     */
    public static function handleRedirects(): void {
        $uri = '/' . ltrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
        $pdo = db();

        try {
            $stmt = $pdo->prepare("SELECT id, new_url, redirect_code FROM seo_redirects WHERE old_url=? LIMIT 1");
            $stmt->execute([$uri]);
            $redirect = $stmt->fetch();

            if ($redirect) {
                // Update hit counter
                $pdo->prepare("UPDATE seo_redirects SET total_hits = total_hits + 1, last_accessed = NOW() WHERE id=?")->execute([$redirect['id']]);

                $code = (int)$redirect['redirect_code'];
                if ($code === 410) {
                    http_response_code(410);
                    echo '<!DOCTYPE html><html><head><title>410 Gone</title></head><body><h1>410 Gone</h1><p>This resource has been permanently removed.</p></body></html>';
                    exit;
                }

                header("Location: " . $redirect['new_url'], true, $code);
                exit;
            }
        } catch (Exception $e) {}
    }

    /**
     * Log 404 Error request
     */
    public static function log404(string $urlPath): void {
        $pdo = db();
        $referer = $_SERVER['HTTP_REFERER'] ?? null;
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $ip = getClientIP();

        try {
            $stmt = $pdo->prepare("INSERT INTO seo_404_logs (url_path, referer, user_agent, ip_address, hits, created_at, updated_at)
                VALUES (?, ?, ?, ?, 1, NOW(), NOW())
                ON DUPLICATE KEY UPDATE hits = hits + 1, referer = COALESCE(VALUES(referer), referer), updated_at = NOW()");
            $stmt->execute([$urlPath, $referer, $ua, $ip]);
        } catch (Exception $e) {}
    }
}
