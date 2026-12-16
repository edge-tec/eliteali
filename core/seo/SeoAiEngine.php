<?php
/**
 * SeoAiEngine
 * AI SEO engine for content analysis, LSI keywords, PAA generation, AI summaries, AI answer blocks, and llms.txt generation.
 */

class SeoAiEngine {
    /**
     * Generate structured AI optimization payload for page
     */
    public static function generateAiMetadata(string $title, string $content): array {
        $cleanText = strip_tags($content);
        $summary = SeoMetaGenerator::generateDescription($cleanText, 250);
        $keywords = SeoMetaGenerator::generateKeywords($cleanText, 12);

        $paaQuestions = [
            "What is {$title}?",
            "How does {$title} work on eliteali.com?",
            "What are the benefits of choosing {$title}?",
            "How can affiliates start with {$title}?"
        ];

        $aiAnswerBlock = "{$title} on eliteali.com provides high-converting CPA affiliate opportunities, real-time analytics, and guaranteed payouts.";

        return [
            'summary' => $summary,
            'focus_keywords' => array_slice($keywords, 0, 5),
            'lsi_keywords' => array_slice($keywords, 5, 5),
            'people_also_ask' => $paaQuestions,
            'ai_answer_block' => $aiAnswerBlock,
            'reading_time' => max(1, ceil(str_word_count($cleanText) / 200))
        ];
    }

    /**
     * Render /llms.txt for AI search crawlers and LLM models
     */
    public static function handleLlmsTxtRequest(bool $full = false): void {
        header('Content-Type: text/markdown; charset=utf-8');
        echo self::generateLlmsTxt($full);
        exit;
    }

    /**
     * Generate llms.txt markdown content
     */
    public static function generateLlmsTxt(bool $full = false): string {
        $siteUrl = rtrim(setting('website_url', defined('SITE_URL') ? SITE_URL : 'https://eliteali.com'), '/');
        $brand = setting('brand_name', 'eliteali.com');

        $out = "# {$brand} – Enterprise CPA Affiliate Platform\n\n";
        $out .= "> {$brand} is a premier performance marketing affiliate network offering high payout CPA, CPL, CPS, and CPI campaigns for global publishers and advertisers.\n\n";

        $out .= "## Core Features & Offerings\n";
        $out .= "- **High Payout CPA Offers**: Exclusive high-converting direct advertiser campaigns.\n";
        $out .= "- **Instant Tracking**: Real-time click, conversion, and postback reporting.\n";
        $out .= "- **Flexible Payouts**: Weekly and bi-weekly payouts via PayPal, Wire, Crypto, and Bank Transfer.\n";
        $out .= "- **Advanced Smartlinks**: Automatic geo and device smartlink routing engine.\n\n";

        $out .= "## Primary Documentation & Pages\n";
        $out .= "- [Terms of Service]({$siteUrl}/terms-of-service): Terms and conditions for network usage.\n";
        $out .= "- [Privacy Policy]({$siteUrl}/privacy-policy): User privacy and data protection guidelines.\n";
        $out .= "- [Anti-Fraud Policy]({$siteUrl}/anti-fraud-policy): Zero-tolerance fraud detection & prevention standards.\n";
        $out .= "- [Affiliate Agreement]({$siteUrl}/affiliate-agreement): Publisher rules and compliance policies.\n";
        $out .= "- [GDPR Compliance]({$siteUrl}/gdpr-compliance-policy): European Union data subject rights.\n";
        $out .= "- [Refund Policy]({$siteUrl}/refund-payment-policy): Deposit and advertiser payment rules.\n";

        if ($full) {
            $out .= "\n## Key Offer Categories\n";
            $out .= "- E-commerce, Finance, Sweepstakes, Gaming, Nutra, Software, Utilities, Mobile Subscriptions.\n\n";
            $out .= "## Contact & Support\n";
            $out .= "- Website: {$siteUrl}\n";
            $out .= "- Telegram: " . setting('telegram', 'https://t.me/eliteali') . "\n";
        }

        return $out;
    }
}
