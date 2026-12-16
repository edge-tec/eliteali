<?php
/**
 * SeoMetaGenerator
 * Automatic fallback generator for metadata, titles, keywords, OpenGraph, Twitter Cards, and schemas.
 */

class SeoMetaGenerator {
    /**
     * Auto-generate SEO Title if missing
     */
    public static function generateTitle(string $contentTitle = '', string $brandName = 'eliteali.com'): string {
        $cleanTitle = trim(strip_tags($contentTitle));
        if ($cleanTitle === '') {
            return $brandName . ' – Premium CPA Affiliate Platform';
        }
        if (stristr($cleanTitle, $brandName) !== false) {
            return $cleanTitle;
        }
        return $cleanTitle . ' | ' . $brandName;
    }

    /**
     * Auto-generate Meta Description from HTML/Text content
     */
    public static function generateDescription(string $content = '', int $maxLength = 160): string {
        $clean = trim(preg_replace('/\s+/', ' ', strip_tags($content)));
        if ($clean === '') {
            return 'Maximize your affiliate marketing revenue with high-converting offers, real-time analytics, and instant payments on ' . setting('brand_name', 'eliteali.com') . '.';
        }
        if (mb_strlen($clean) <= $maxLength) {
            return $clean;
        }
        return mb_substr($clean, 0, $maxLength - 3) . '...';
    }

    /**
     * Auto-generate focus & LSI keywords from text content
     */
    public static function generateKeywords(string $text = '', int $limit = 10): array {
        $stopWords = ['the','and','is','in','it','of','to','for','with','on','at','from','by','about','as','into','through','after','over','between','out','against','during','without','before','under','around','among'];
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9\s]/', '', strip_tags($text)));
        $words = explode(' ', $clean);
        $counts = [];

        foreach ($words as $w) {
            $w = trim($w);
            if (strlen($w) > 3 && !in_array($w, $stopWords, true)) {
                $counts[$w] = ($counts[$w] ?? 0) + 1;
            }
        }

        arsort($counts);
        return array_slice(array_keys($counts), 0, $limit);
    }

    /**
     * Generate canonical URL safely handling query parameters
     */
    public static function generateCanonical(string $path = ''): string {
        $siteUrl = rtrim(setting('website_url', defined('SITE_URL') ? SITE_URL : 'https://eliteali.com'), '/');
        $cleanPath = '/' . ltrim(parse_url($path, PHP_URL_PATH) ?? '', '/');
        if ($cleanPath === '//') $cleanPath = '/';
        return $siteUrl . $cleanPath;
    }

    /**
     * Generate OpenGraph tag array
     */
    public static function generateOpenGraph(array $meta): array {
        $siteUrl = rtrim(setting('website_url', defined('SITE_URL') ? SITE_URL : ''), '/');
        $defaultImg = setting('logo_path', '') ?: '/assets/img/favicon.png';
        $ogImage = $meta['og_image'] ?? (setting('og_image_default', '') ?: $defaultImg);
        if ($ogImage && !str_starts_with($ogImage, 'http')) {
            $ogImage = $siteUrl . '/' . ltrim($ogImage, '/');
        }

        return [
            'og:title' => $meta['og_title'] ?? $meta['seo_title'] ?? setting('site_title', 'eliteali.com'),
            'og:description' => $meta['og_description'] ?? $meta['meta_description'] ?? setting('site_description', ''),
            'og:type' => $meta['og_type'] ?? 'website',
            'og:url' => $meta['canonical_url'] ?? self::generateCanonical($_SERVER['REQUEST_URI'] ?? '/'),
            'og:image' => $ogImage,
            'og:site_name' => setting('brand_name', 'eliteali.com'),
            'og:locale' => setting('default_language', 'en') . '_' . setting('default_country', 'US'),
        ];
    }

    /**
     * Generate Twitter Card tag array
     */
    public static function generateTwitterCard(array $meta): array {
        $siteUrl = rtrim(setting('website_url', defined('SITE_URL') ? SITE_URL : ''), '/');
        $defaultImg = setting('logo_path', '') ?: '/assets/img/favicon.png';
        $twImage = $meta['twitter_image'] ?? $meta['og_image'] ?? (setting('twitter_image_default', '') ?: $defaultImg);
        if ($twImage && !str_starts_with($twImage, 'http')) {
            $twImage = $siteUrl . '/' . ltrim($twImage, '/');
        }

        return [
            'twitter:card' => 'summary_large_image',
            'twitter:site' => setting('twitter_username', '@eliteali'),
            'twitter:title' => $meta['twitter_title'] ?? $meta['seo_title'] ?? setting('site_title', 'eliteali.com'),
            'twitter:description' => $meta['twitter_description'] ?? $meta['meta_description'] ?? setting('site_description', ''),
            'twitter:image' => $twImage
        ];
    }
}
