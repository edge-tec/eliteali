<?php
/**
 * SeoImageProcessor
 * Automatic Image SEO optimization, missing alt text generation, and WebP handling.
 */

class SeoImageProcessor {
    /**
     * Generate fallback alt text for image based on filename or page context
     */
    public static function generateAltText(string $imageUrl, string $pageTitle = ''): string {
        $filename = pathinfo(parse_url($imageUrl, PHP_URL_PATH) ?? '', PATHINFO_FILENAME);
        $cleanName = ucfirst(trim(str_replace(['-', '_', '%20'], ' ', $filename)));

        if (!empty($cleanName) && strlen($cleanName) > 2 && !is_numeric($cleanName)) {
            return $cleanName;
        }

        if (!empty($pageTitle)) {
            return $pageTitle . ' – Image';
        }

        return setting('brand_name', 'eliteali.com') . ' Asset';
    }
}
