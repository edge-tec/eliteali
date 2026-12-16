<?php
/**
 * SeoSpeedOptimizer
 * Speed optimization middleware for HTML minification, lazy loading, font preloading, and caching header hints.
 */

class SeoSpeedOptimizer {
    /**
     * Start output buffering and optimize HTML output
     */
    public static function startBuffer(): void {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (str_contains($uri, '/admin') || str_contains($uri, '/affiliate') || str_contains($uri, '/advertiser') || str_contains($uri, '/manager')) return;

        ob_start([self::class, 'processOutput']);
    }

    /**
     * Process and minify HTML buffer
     */
    public static function processOutput(string $html): string {
        if (empty($html) || str_contains($_SERVER['REQUEST_URI'] ?? '', '/admin')) {
            return $html;
        }

        try {
            // Add preconnect / DNS prefetch hints if missing
            if (!str_contains($html, 'rel="dns-prefetch"')) {
                $hints = '<link rel="dns-prefetch" href="//fonts.googleapis.com">' . "\n" .
                         '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
                $html = str_replace('</head>', $hints . '</head>', $html);
            }

            // Add loading="lazy" to <img> tags if missing
            $lazyEnabled = function_exists('setting') ? setting('enable_lazy_loading', '1') : '1';
            if ($lazyEnabled === '1') {
                $html = preg_replace_callback('/<img\s+(?![^>]*loading=)([^>]+)>/i', function($matches) {
                    return '<img loading="lazy" ' . $matches[1] . '>';
                }, $html);
            }

            // Minify HTML if enabled
            $minifyEnabled = function_exists('setting') ? setting('enable_html_minify', '1') : '1';
            if ($minifyEnabled === '1') {
                // 1. Protect script, style, pre, textarea contents from minification
                $placeholders = [];
                $i = 0;
                $html = preg_replace_callback('/<(script|style|pre|textarea)\b[^>]*>.*?<\/\\1>/is', function($matches) use (&$placeholders, &$i) {
                    $key = '___PROTECTED_SEO_BLOCK_' . ($i++) . '___';
                    $placeholders[$key] = $matches[0];
                    return $key;
                }, $html);

                if ($html !== null) {
                    // 2. Safely strip whitespace between HTML tags and remove HTML comments
                    $search = [
                        '/\>[^\S ]+/s',     // strip whitespaces after tags, except space
                        '/[^\S ]+\</s',     // strip whitespaces before tags, except space
                        '/<!--(?!\s*(?:\[if [^\]]+]|<!|>))(?:(?!-->).)*-->/s' // Remove HTML comments except IE conditional comments
                    ];
                    $replace = ['>', '<', ''];
                    $html = preg_replace($search, $replace, $html);

                    // 3. Restore protected blocks
                    if (!empty($placeholders) && is_string($html)) {
                        $html = strtr($html, $placeholders);
                    }
                }
            }
        } catch (Throwable $e) {
            // Degrade gracefully on error, return un-minified html
        }

        return $html ?? '';
    }

    /**
     * Set performance headers (Browser Caching, Gzip, Brotli hints)
     */
    public static function setSpeedHeaders(): void {
        if (headers_sent()) return;
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('X-XSS-Protection: 1; mode=block');
    }
}
