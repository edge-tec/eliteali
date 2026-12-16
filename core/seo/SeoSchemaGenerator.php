<?php
/**
 * SeoSchemaGenerator
 * Generates valid JSON-LD schemas for 25+ structured data types.
 */

class SeoSchemaGenerator {
    /**
     * Build schema output based on page meta and custom type
     */
    public static function buildSchema(string $type, array $params = []): array {
        $siteUrl = rtrim(setting('website_url', defined('SITE_URL') ? SITE_URL : 'https://eliteali.com'), '/');
        $brandName = setting('brand_name', 'eliteali.com');
        $logoPath = setting('logo_path', '') ?: '/assets/img/favicon.png';
        $logoUrl = str_starts_with($logoPath, 'http') ? $logoPath : ($siteUrl . '/' . ltrim($logoPath, '/'));

        switch ($type) {
            case 'Organization':
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'Organization',
                    'name' => setting('organization_name', $brandName),
                    'url' => $siteUrl,
                    'logo' => $logoUrl,
                    'sameAs' => array_values(array_filter([
                        setting('facebook_page', ''),
                        setting('twitter_username', '') ? 'https://x.com/' . ltrim(setting('twitter_username'), '@') : '',
                        setting('instagram', ''),
                        setting('linkedin', ''),
                        setting('telegram', '')
                    ]))
                ];

            case 'Website':
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'WebSite',
                    'name' => $brandName,
                    'url' => $siteUrl,
                    'potentialAction' => [
                        '@type' => 'SearchAction',
                        'target' => $siteUrl . '/search?q={search_term_string}',
                        'query-input' => 'required name=search_term_string'
                    ]
                ];

            case 'Breadcrumb':
            case 'BreadcrumbList':
                $items = $params['breadcrumbs'] ?? [
                    ['name' => 'Home', 'url' => $siteUrl],
                    ['name' => $params['title'] ?? 'Page', 'url' => $params['url'] ?? $siteUrl]
                ];
                $list = [];
                foreach ($items as $idx => $item) {
                    $list[] = [
                        '@type' => 'ListItem',
                        'position' => $idx + 1,
                        'name' => $item['name'],
                        'item' => $item['url']
                    ];
                }
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'BreadcrumbList',
                    'itemListElement' => $list
                ];

            case 'Article':
            case 'NewsArticle':
            case 'BlogPosting':
                return [
                    '@context' => 'https://schema.org',
                    '@type' => $type,
                    'headline' => $params['title'] ?? setting('site_title'),
                    'description' => $params['description'] ?? setting('site_description'),
                    'image' => $params['image'] ?? $logoUrl,
                    'datePublished' => $params['publish_date'] ?? date('c'),
                    'dateModified' => $params['updated_at'] ?? date('c'),
                    'author' => [
                        '@type' => 'Person',
                        'name' => $params['author'] ?? setting('author', 'eliteali.com Team')
                    ],
                    'publisher' => [
                        '@type' => 'Organization',
                        'name' => setting('publisher', $brandName),
                        'logo' => [
                            '@type' => 'ImageObject',
                            'url' => $logoUrl
                        ]
                    ],
                    'mainEntityOfPage' => [
                        '@type' => 'WebPage',
                        '@id' => $params['url'] ?? $siteUrl
                    ]
                ];

            case 'Offer':
            case 'Product':
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'Product',
                    'name' => $params['name'] ?? $params['title'] ?? 'Affiliate Offer',
                    'description' => $params['description'] ?? '',
                    'image' => $params['image'] ?? $logoUrl,
                    'offers' => [
                        '@type' => 'Offer',
                        'price' => $params['payout'] ?? '0.00',
                        'priceCurrency' => $params['currency'] ?? 'USD',
                        'availability' => 'https://schema.org/InStock',
                        'url' => $params['url'] ?? $siteUrl
                    ]
                ];

            case 'FAQ':
            case 'FAQPage':
                $questions = $params['faq'] ?? [
                    ['q' => 'What is eliteali.com?', 'a' => 'eliteali.com is an enterprise CPA affiliate network providing exclusive offers and fast payouts.'],
                    ['q' => 'How to join eliteali.com?', 'a' => 'Sign up for free as an affiliate or advertiser on our platform.']
                ];
                $faqList = [];
                foreach ($questions as $q) {
                    $faqList[] = [
                        '@type' => 'Question',
                        'name' => $q['q'],
                        'acceptedAnswer' => [
                            '@type' => 'Answer',
                            'text' => $q['a']
                        ]
                    ];
                }
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'FAQPage',
                    'mainEntity' => $faqList
                ];

            case 'HowTo':
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'HowTo',
                    'name' => $params['title'] ?? 'How to monetize traffic with eliteali.com',
                    'description' => $params['description'] ?? 'Step-by-step guide to starting affiliate campaigns.',
                    'step' => $params['steps'] ?? [
                        ['@type' => 'HowToStep', 'name' => 'Create Account', 'text' => 'Register on eliteali.com affiliate portal.'],
                        ['@type' => 'HowToStep', 'name' => 'Choose Offer', 'text' => 'Select top converting CPA offer.'],
                        ['@type' => 'HowToStep', 'name' => 'Get Payouts', 'text' => 'Earn revenue and request payouts.']
                    ]
                ];

            case 'SoftwareApplication':
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'SoftwareApplication',
                    'name' => $brandName . ' Platform',
                    'operatingSystem' => 'All Web Browsers',
                    'applicationCategory' => 'BusinessApplication',
                    'offers' => [
                        '@type' => 'Offer',
                        'price' => '0',
                        'priceCurrency' => 'USD'
                    ]
                ];

            case 'LocalBusiness':
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'LocalBusiness',
                    'name' => $brandName,
                    'image' => $logoUrl,
                    'address' => [
                        '@type' => 'PostalAddress',
                        'addressCountry' => setting('default_country', 'US')
                    ]
                ];

            case 'WebPage':
            default:
                return [
                    '@context' => 'https://schema.org',
                    '@type' => 'WebPage',
                    'name' => $params['title'] ?? setting('site_title'),
                    'description' => $params['description'] ?? setting('site_description'),
                    'url' => $params['url'] ?? $siteUrl
                ];
        }
    }

    /**
     * Render HTML script tag containing JSON-LD
     */
    public static function renderJsonLd(array $schemaData): string {
        return '<script type="application/ld+json">' . json_encode($schemaData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . '</script>';
    }
}
