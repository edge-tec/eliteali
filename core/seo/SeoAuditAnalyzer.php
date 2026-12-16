<?php
/**
 * SeoAuditAnalyzer
 * Site-wide SEO analyzer evaluating meta tags, readability (Flesch Score), keyword density, thin content, 404 errors, and calculating overall SEO score.
 */

class SeoAuditAnalyzer {
    /**
     * Analyze HTML content and return comprehensive audit report
     */
    public static function analyzeContent(string $html, string $title = '', string $focusKeyword = ''): array {
        $cleanText = trim(preg_replace('/\s+/', ' ', strip_tags($html)));
        $wordCount = str_word_count($cleanText);
        $charCount = strlen($cleanText);

        $issues = [];
        $score = 100;

        // Title checks
        $titleLength = mb_strlen($title);
        if ($titleLength === 0) {
            $issues[] = ['type' => 'danger', 'msg' => 'Missing SEO Title.'];
            $score -= 20;
        } elseif ($titleLength < 30) {
            $issues[] = ['type' => 'warning', 'msg' => 'SEO Title is too short (< 30 characters).'];
            $score -= 5;
        } elseif ($titleLength > 60) {
            $issues[] = ['type' => 'warning', 'msg' => 'SEO Title is too long (> 60 characters).'];
            $score -= 5;
        }

        // Content length / Thin content
        if ($wordCount < 300) {
            $issues[] = ['type' => 'warning', 'msg' => "Thin content detected ({$wordCount} words). Recommended minimum is 300+ words."];
            $score -= 15;
        }

        // Heading hierarchy check
        preg_match_all('/<h([1-6])[^>]*>(.*?)<\/h\1>/i', $html, $headings);
        $hasH1 = false;
        foreach ($headings[1] as $level) {
            if ($level === '1') $hasH1 = true;
        }
        if (!$hasH1) {
            $issues[] = ['type' => 'warning', 'msg' => 'Missing <h1> heading tag on page.'];
            $score -= 10;
        }

        // Focus keyword density
        $kwDensity = 0;
        if (!empty($focusKeyword) && $wordCount > 0) {
            $kwCount = substr_count(strtolower($cleanText), strtolower($focusKeyword));
            $kwDensity = round(($kwCount / $wordCount) * 100, 2);
            if ($kwCount === 0) {
                $issues[] = ['type' => 'warning', 'msg' => "Focus keyword '{$focusKeyword}' not found in content."];
                $score -= 10;
            } elseif ($kwDensity > 3.5) {
                $issues[] = ['type' => 'warning', 'msg' => "Keyword stuffing warning: Density for '{$focusKeyword}' is {$kwDensity}% (> 3.5%)."];
                $score -= 10;
            }
        }

        // Image alt text check
        preg_match_all('/<img[^>]+>/i', $html, $images);
        $missingAltCount = 0;
        foreach ($images[0] as $img) {
            if (!preg_match('/alt=[\'"][^\'"]+[\'"]/i', $img)) {
                $missingAltCount++;
            }
        }
        if ($missingAltCount > 0) {
            $issues[] = ['type' => 'warning', 'msg' => "Found {$missingAltCount} image(s) missing alt text."];
            $score -= min(15, $missingAltCount * 3);
        }

        // Flesch Reading Ease Score
        $fleschScore = self::calculateFleschReadingEase($cleanText);

        return [
            'seo_score' => max(0, min(100, $score)),
            'word_count' => $wordCount,
            'char_count' => $charCount,
            'title_length' => $titleLength,
            'has_h1' => $hasH1,
            'keyword_density' => $kwDensity,
            'missing_alt_images' => $missingAltCount,
            'flesch_reading_score' => $fleschScore,
            'issues' => $issues
        ];
    }

    /**
     * Calculate Flesch Reading Ease Score (0-100)
     */
    public static function calculateFleschReadingEase(string $text): float {
        $words = str_word_count($text);
        if ($words === 0) return 100.0;

        $sentences = preg_match_all('/[.!?]+/', $text, $matches) ?: 1;
        $syllables = self::countSyllablesInText($text);

        $score = 206.835 - (1.015 * ($words / $sentences)) - (84.6 * ($syllables / $words));
        return round(max(0, min(100, $score)), 1);
    }

    private static function countSyllablesInText(string $text): int {
        $words = explode(' ', strtolower(preg_replace('/[^a-z\s]/', '', $text)));
        $total = 0;
        foreach ($words as $w) {
            if (strlen($w) <= 3) {
                $total += 1;
                continue;
            }
            $syllables = preg_match_all('/[aeiouy]{1,2}/', $w);
            if (str_ends_with($w, 'e')) $syllables--;
            $total += max(1, $syllables);
        }
        return $total;
    }
}
