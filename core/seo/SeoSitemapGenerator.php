<?php
/**
 * SeoSitemapGenerator
 * Automatic dynamic XML sitemap generation engine for posts, offers, categories, images, and legal pages.
 */

class SeoSitemapGenerator {
    /**
     * Render Sitemap Index or specific sub-sitemap
     */
    public static function handleRequest(string $type = 'index'): void {
        header('Content-Type: application/xml; charset=utf-8');
        header('X-Robots-Tag: noindex, follow');

        if ($type === 'index' || $type === 'xml') {
            echo self::generateMasterIndex();
            exit;
        }

        echo self::generateSubSitemap($type);
        exit;
    }

    /**
     * Generate master sitemap index (sitemap.xml)
     */
    public static function generateMasterIndex(): string {
        $siteUrl = rtrim(setting('website_url', defined('SITE_URL') ? SITE_URL : 'https://eliteali.com'), '/');
        $now = date('c');

        $subSitemaps = [
            'sitemap-pages.xml',
            'sitemap-offers.xml',
            'sitemap-categories.xml',
            'sitemap-blog.xml',
            'sitemap-images.xml'
        ];

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($subSitemaps as $sm) {
            $xml .= '  <sitemap>' . "\n";
            $xml .= '    <loc>' . htmlspecialchars($siteUrl . '/' . $sm, ENT_XML1) . '</loc>' . "\n";
            $xml .= '    <lastmod>' . $now . '</lastmod>' . "\n";
            $xml .= '  </sitemap>' . "\n";
        }

        $xml .= '</sitemapindex>';
        return $xml;
    }

    /**
     * Generate dynamic sub-sitemaps
     */
    public static function generateSubSitemap(string $type): string {
        $siteUrl = rtrim(setting('website_url', defined('SITE_URL') ? SITE_URL : 'https://eliteali.com'), '/');
        $pdo = db();

        $urls = [];

        if (str_contains($type, 'pages')) {
            $urls[] = ['loc' => $siteUrl . '/', 'priority' => '1.0', 'changefreq' => 'daily', 'lastmod' => date('c')];
            $urls[] = ['loc' => $siteUrl . '/terms-of-service', 'priority' => '0.5', 'changefreq' => 'monthly', 'lastmod' => date('c')];
            $urls[] = ['loc' => $siteUrl . '/privacy-policy', 'priority' => '0.5', 'changefreq' => 'monthly', 'lastmod' => date('c')];
            $urls[] = ['loc' => $siteUrl . '/affiliate-agreement', 'priority' => '0.5', 'changefreq' => 'monthly', 'lastmod' => date('c')];
            $urls[] = ['loc' => $siteUrl . '/anti-fraud-policy', 'priority' => '0.5', 'changefreq' => 'monthly', 'lastmod' => date('c')];
            $urls[] = ['loc' => $siteUrl . '/gdpr-compliance-policy', 'priority' => '0.5', 'changefreq' => 'monthly', 'lastmod' => date('c')];
            $urls[] = ['loc' => $siteUrl . '/refund-payment-policy', 'priority' => '0.5', 'changefreq' => 'monthly', 'lastmod' => date('c')];
            $urls[] = ['loc' => $siteUrl . '/cookie-policy', 'priority' => '0.5', 'changefreq' => 'monthly', 'lastmod' => date('c')];
            $urls[] = ['loc' => $siteUrl . '/dashboard-disclaimers', 'priority' => '0.5', 'changefreq' => 'monthly', 'lastmod' => date('c')];
        } elseif (str_contains($type, 'offers')) {
            try {
                $stmt = $pdo->query("SELECT id, name, created_at FROM offers WHERE status='active' ORDER BY id DESC LIMIT 5000");
                while ($row = $stmt->fetch()) {
                    $urls[] = [
                        'loc' => $siteUrl . '/offer/' . $row['id'],
                        'priority' => '0.8',
                        'changefreq' => 'weekly',
                        'lastmod' => date('c', strtotime($row['created_at'] ?? 'now'))
                    ];
                }
            } catch (Exception $e) {}
        } elseif (str_contains($type, 'categories')) {
            try {
                $stmt = $pdo->query("SELECT DISTINCT category FROM offers WHERE category IS NOT NULL AND category != ''");
                while ($row = $stmt->fetch()) {
                    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', trim($row['category'])));
                    $urls[] = [
                        'loc' => $siteUrl . '/category/' . $slug,
                        'priority' => '0.7',
                        'changefreq' => 'weekly',
                        'lastmod' => date('c')
                    ];
                }
            } catch (Exception $e) {}
        } elseif (str_contains($type, 'blog')) {
            try {
                $stmt = $pdo->query("SELECT id, title, created_at FROM news WHERE status='published' ORDER BY id DESC LIMIT 2000");
                while ($row = $stmt->fetch()) {
                    $urls[] = [
                        'loc' => $siteUrl . '/news/' . $row['id'],
                        'priority' => '0.7',
                        'changefreq' => 'monthly',
                        'lastmod' => date('c', strtotime($row['created_at'] ?? 'now'))
                    ];
                }
            } catch (Exception $e) {}
        }

        // Custom pages from database
        try {
            $cStmt = $pdo->prepare("SELECT url_path, priority, changefreq, updated_at FROM seo_pages WHERE robots NOT LIKE '%noindex%'");
            $cStmt->execute();
            while ($cRow = $cStmt->fetch()) {
                $urls[] = [
                    'loc' => str_starts_with($cRow['url_path'], 'http') ? $cRow['url_path'] : $siteUrl . '/' . ltrim($cRow['url_path'], '/'),
                    'priority' => $cRow['priority'] ?? '0.8',
                    'changefreq' => $cRow['changefreq'] ?? 'weekly',
                    'lastmod' => date('c', strtotime($cRow['updated_at'] ?? 'now'))
                ];
            }
        } catch (Exception $e) {}

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

        foreach ($urls as $u) {
            $xml .= '  <url>' . "\n";
            $xml .= '    <loc>' . htmlspecialchars($u['loc'], ENT_XML1) . '</loc>' . "\n";
            $xml .= '    <lastmod>' . $u['lastmod'] . '</lastmod>' . "\n";
            $xml .= '    <changefreq>' . $u['changefreq'] . '</changefreq>' . "\n";
            $xml .= '    <priority>' . $u['priority'] . '</priority>' . "\n";
            $xml .= '  </url>' . "\n";
        }

        $xml .= '</urlset>';
        return $xml;
    }
}
