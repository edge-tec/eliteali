<?php
/**
 * SeoManager
 * Main singleton & facade for the Enterprise SEO System.
 */

require_once __DIR__ . '/SeoMetaGenerator.php';
require_once __DIR__ . '/SeoSchemaGenerator.php';
require_once __DIR__ . '/SeoSitemapGenerator.php';
require_once __DIR__ . '/SeoRobotsManager.php';
require_once __DIR__ . '/SeoAiEngine.php';
require_once __DIR__ . '/SeoAuditAnalyzer.php';
require_once __DIR__ . '/SeoRedirectEngine.php';
require_once __DIR__ . '/SeoIndexingService.php';
require_once __DIR__ . '/SeoSpeedOptimizer.php';
require_once __DIR__ . '/SeoImageProcessor.php';
require_once __DIR__ . '/SeoInternalLinker.php';

class SeoManager {
    private static bool $initialized = false;
    private static ?array $settingsCache = null;

    /**
     * Automatically initialize database tables if missing
     */
    public static function initTables(): void {
        if (self::$initialized) return;
        self::$initialized = true;

        try {
            $pdo = db();
            $test = $pdo->query("SHOW TABLES LIKE 'seo_pages'")->fetch();
            if (!$test) {
                $migFile = __DIR__ . '/../migrations/v20260803_01_enterprise_seo_system.php';
                if (file_exists($migFile)) {
                    $func = require $migFile;
                    if (is_callable($func)) {
                        $func($pdo);
                    }
                }
            }
        } catch (Exception $e) {}
    }

    /**
     * Load global SEO settings
     */
    public static function getSettings(): array {
        self::initTables();
        if (self::$settingsCache !== null) {
            return self::$settingsCache;
        }

        self::$settingsCache = [];
        try {
            $stmt = db()->query("SELECT setting_key, setting_value FROM seo_settings");
            while ($row = $stmt->fetch()) {
                self::$settingsCache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Exception $e) {}

        return self::$settingsCache;
    }

    /**
     * Get specific global SEO setting with fallback
     */
    public static function getSetting(string $key, string $default = ''): string {
        $settings = self::getSettings();
        return $settings[$key] ?? setting($key, $default);
    }

    /**
     * Save/update global SEO setting
     */
    public static function saveSetting(string $key, string $value): void {
        try {
            $stmt = db()->prepare("INSERT INTO seo_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $stmt->execute([$key, $value]);
            self::$settingsCache[$key] = $value;
        } catch (Exception $e) {}
    }

    /**
     * Fetch SEO metadata for a specific URL path
     */
    public static function getPageMeta(string $urlPath): array {
        $path = '/' . ltrim(parse_url($urlPath, PHP_URL_PATH) ?? '/', '/');
        try {
            $stmt = db()->prepare("SELECT * FROM seo_pages WHERE url_path=? LIMIT 1");
            $stmt->execute([$path]);
            $row = $stmt->fetch();
            if ($row) return $row;
        } catch (Exception $e) {}

        return [];
    }

    /**
     * Save or update page SEO metadata
     */
    public static function savePageMeta(array $data): bool {
        $path = '/' . ltrim(parse_url($data['url_path'] ?? '/', PHP_URL_PATH) ?? '/', '/');
        $pdo = db();

        try {
            $stmt = $pdo->prepare("INSERT INTO seo_pages (
                url_path, page_type, target_id, seo_title, meta_description, focus_keyword,
                secondary_keywords, lsi_keywords, slug, canonical_url, robots, meta_author,
                og_title, og_description, og_image, twitter_title, twitter_description, twitter_image,
                schema_type, breadcrumb_title, custom_head_code, custom_footer_code, custom_css, custom_js,
                ai_summary, ai_tags, ai_categories, reading_time_min, priority, changefreq, overall_seo_score, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()
            ) ON DUPLICATE KEY UPDATE
                page_type = VALUES(page_type),
                target_id = VALUES(target_id),
                seo_title = VALUES(seo_title),
                meta_description = VALUES(meta_description),
                focus_keyword = VALUES(focus_keyword),
                secondary_keywords = VALUES(secondary_keywords),
                lsi_keywords = VALUES(lsi_keywords),
                slug = VALUES(slug),
                canonical_url = VALUES(canonical_url),
                robots = VALUES(robots),
                meta_author = VALUES(meta_author),
                og_title = VALUES(og_title),
                og_description = VALUES(og_description),
                og_image = VALUES(og_image),
                twitter_title = VALUES(twitter_title),
                twitter_description = VALUES(twitter_description),
                twitter_image = VALUES(twitter_image),
                schema_type = VALUES(schema_type),
                breadcrumb_title = VALUES(breadcrumb_title),
                custom_head_code = VALUES(custom_head_code),
                custom_footer_code = VALUES(custom_footer_code),
                custom_css = VALUES(custom_css),
                custom_js = VALUES(custom_js),
                ai_summary = VALUES(ai_summary),
                ai_tags = VALUES(ai_tags),
                ai_categories = VALUES(ai_categories),
                reading_time_min = VALUES(reading_time_min),
                priority = VALUES(priority),
                changefreq = VALUES(changefreq),
                overall_seo_score = VALUES(overall_seo_score),
                updated_at = NOW()");

            return $stmt->execute([
                $path,
                $data['page_type'] ?? 'custom',
                $data['target_id'] ?? null,
                $data['seo_title'] ?? null,
                $data['meta_description'] ?? null,
                $data['focus_keyword'] ?? null,
                $data['secondary_keywords'] ?? null,
                $data['lsi_keywords'] ?? null,
                $data['slug'] ?? null,
                $data['canonical_url'] ?? null,
                $data['robots'] ?? 'index, follow',
                $data['meta_author'] ?? null,
                $data['og_title'] ?? null,
                $data['og_description'] ?? null,
                $data['og_image'] ?? null,
                $data['twitter_title'] ?? null,
                $data['twitter_description'] ?? null,
                $data['twitter_image'] ?? null,
                $data['schema_type'] ?? 'WebPage',
                $data['breadcrumb_title'] ?? null,
                $data['custom_head_code'] ?? null,
                $data['custom_footer_code'] ?? null,
                $data['custom_css'] ?? null,
                $data['custom_js'] ?? null,
                $data['ai_summary'] ?? null,
                $data['ai_tags'] ?? null,
                $data['ai_categories'] ?? null,
                (int)($data['reading_time_min'] ?? 1),
                (float)($data['priority'] ?? 0.8),
                $data['changefreq'] ?? 'weekly',
                (int)($data['overall_seo_score'] ?? 0)
            ]);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Render full HTML `<head>` tag metadata, social tags, verification meta, tracking scripts, and JSON-LD schemas
     */
    public static function renderHead(string $pageTitle = '', string $pageDescription = '', string $urlPath = ''): void {
        $uri = $urlPath ?: ($_SERVER['REQUEST_URI'] ?? '/');
        $pageMeta = self::getPageMeta($uri);
        $settings = self::getSettings();

        $finalTitle = !empty($pageMeta['seo_title']) ? $pageMeta['seo_title'] : SeoMetaGenerator::generateTitle($pageTitle, self::getSetting('brand_name', 'eliteali.com'));
        $finalDesc = !empty($pageMeta['meta_description']) ? $pageMeta['meta_description'] : SeoMetaGenerator::generateDescription($pageDescription);
        $finalCanonical = !empty($pageMeta['canonical_url']) ? $pageMeta['canonical_url'] : SeoMetaGenerator::generateCanonical($uri);
        $finalRobots = !empty($pageMeta['robots']) ? $pageMeta['robots'] : self::getSetting('default_robots', 'index, follow');

        $ogTags = SeoMetaGenerator::generateOpenGraph(array_merge($pageMeta, ['seo_title' => $finalTitle, 'meta_description' => $finalDesc, 'canonical_url' => $finalCanonical]));
        $twTags = SeoMetaGenerator::generateTwitterCard(array_merge($pageMeta, ['seo_title' => $finalTitle, 'meta_description' => $finalDesc]));

        // Output tags
        echo '<!-- Enterprise SEO Engine by eliteali.com -->' . "\n";
        echo '<title>' . htmlspecialchars($finalTitle, ENT_QUOTES, 'UTF-8') . '</title>' . "\n";
        echo '<meta name="description" content="' . htmlspecialchars($finalDesc, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        if (!empty($pageMeta['focus_keyword'])) {
            echo '<meta name="keywords" content="' . htmlspecialchars($pageMeta['focus_keyword'] . ($pageMeta['secondary_keywords'] ? ', ' . $pageMeta['secondary_keywords'] : ''), ENT_QUOTES, 'UTF-8') . '">' . "\n";
        }
        echo '<meta name="robots" content="' . htmlspecialchars($finalRobots, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        echo '<link rel="canonical" href="' . htmlspecialchars($finalCanonical, ENT_QUOTES, 'UTF-8') . '">' . "\n";

        // Author / Publisher
        $author = $pageMeta['meta_author'] ?? self::getSetting('author', '');
        if ($author) echo '<meta name="author" content="' . htmlspecialchars($author, ENT_QUOTES, 'UTF-8') . '">' . "\n";

        // Verification tags
        if ($googleVer = self::getSetting('google_verification')) echo '<meta name="google-site-verification" content="' . htmlspecialchars($googleVer, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        if ($bingVer = self::getSetting('bing_verification')) echo '<meta name="msvalidate.01" content="' . htmlspecialchars($bingVer, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        if ($yandexVer = self::getSetting('yandex_verification')) echo '<meta name="yandex-verification" content="' . htmlspecialchars($yandexVer, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        if ($pinterestVer = self::getSetting('pinterest_verification')) echo '<meta name="p:domain_verify" content="' . htmlspecialchars($pinterestVer, ENT_QUOTES, 'UTF-8') . '">' . "\n";

        // Open Graph
        foreach ($ogTags as $k => $v) {
            if ($v) echo '<meta property="' . $k . '" content="' . htmlspecialchars($v, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        }

        // Twitter Cards
        foreach ($twTags as $k => $v) {
            if ($v) echo '<meta name="' . $k . '" content="' . htmlspecialchars($v, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        }

        // JSON-LD Schemas (WebPage + Organization + Custom Schema)
        $schemaType = $pageMeta['schema_type'] ?? 'WebPage';
        $webPageSchema = SeoSchemaGenerator::buildSchema('WebPage', ['title' => $finalTitle, 'description' => $finalDesc, 'url' => $finalCanonical]);
        $orgSchema = SeoSchemaGenerator::buildSchema('Organization');
        echo SeoSchemaGenerator::renderJsonLd($webPageSchema) . "\n";
        echo SeoSchemaGenerator::renderJsonLd($orgSchema) . "\n";

        if ($schemaType !== 'WebPage') {
            $customSchema = SeoSchemaGenerator::buildSchema($schemaType, ['title' => $finalTitle, 'description' => $finalDesc, 'url' => $finalCanonical]);
            echo SeoSchemaGenerator::renderJsonLd($customSchema) . "\n";
        }

        // Analytics Trackers (GA4, GTM, Meta Pixel, Clarity)
        if ($gaId = self::getSetting('google_analytics_id')) {
            echo "<!-- Google Analytics GA4 -->\n<script async src=\"https://www.googletagmanager.com/gtag/js?id=" . htmlspecialchars($gaId, ENT_QUOTES) . "\"></script>\n<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','" . htmlspecialchars($gaId, ENT_QUOTES) . "');</script>\n";
        }

        if ($gtmId = self::getSetting('google_tag_manager_id')) {
            echo "<!-- Google Tag Manager -->\n<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','" . htmlspecialchars($gtmId, ENT_QUOTES) . "');</script>\n";
        }

        if ($pixelId = self::getSetting('meta_pixel_id')) {
            echo "<!-- Meta Pixel -->\n<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','" . htmlspecialchars($pixelId, ENT_QUOTES) . "');fbq('track','PageView');</script>\n";
        }

        if ($clarityId = self::getSetting('microsoft_clarity_id')) {
            echo "<!-- Microsoft Clarity -->\n<script>(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};t=l.createElement(r);t.async=1;t.src=\"https://www.clarity.ms/tag/\"+i;y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);})(window,document,\"clarity\",\"script\",\"" . htmlspecialchars($clarityId, ENT_QUOTES) . "\");</script>\n";
        }

        // Custom head code & CSS
        if (!empty($pageMeta['custom_head_code'])) echo $pageMeta['custom_head_code'] . "\n";
        if (!empty($pageMeta['custom_css'])) echo '<style>' . $pageMeta['custom_css'] . '</style>' . "\n";
    }

    /**
     * Render custom footer scripts & JS
     */
    public static function renderFooter(string $urlPath = ''): void {
        $uri = $urlPath ?: ($_SERVER['REQUEST_URI'] ?? '/');
        $pageMeta = self::getPageMeta($uri);

        if (!empty($pageMeta['custom_footer_code'])) echo $pageMeta['custom_footer_code'] . "\n";
        if (!empty($pageMeta['custom_js'])) echo '<script>' . $pageMeta['custom_js'] . '</script>' . "\n";
    }
}
