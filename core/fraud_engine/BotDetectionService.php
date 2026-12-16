<?php
/**
 * BotDetectionService — Multi-Signal Automated & Non-Human Traffic Detection Engine.
 *
 * Detects sophisticated automation beyond naive User-Agent checks:
 *  1. Headless browsers (HeadlessChrome, PhantomJS, SlimerJS, Electron headless)
 *  2. Browser automation frameworks (Selenium, WebDriver, Playwright, Puppeteer, Cypress)
 *  3. HTTP client libraries & scrapers (curl, python-requests, Go-http-client, axios, Scrapy, etc.)
 *  4. Browser header consistency forensics:
 *     - Missing Accept-Language / Accept headers on browser-claiming UAs
 *     - Modern Chrome/Edge (>= 95) missing Sec-Ch-Ua / Sec-Fetch-Mode headers
 *     - UA vs Sec-Ch-Ua brand/platform spoofing mismatch (e.g., claims Mobile Android UA with Windows Sec-Ch-Ua-Platform)
 *     - HTTP/1.0 protocol with modern browser UA
 *  5. Client-side JS execution telemetry signals (webdriver flag, zero-entropy plugins/timing when provided)
 *  6. Datacenter-originated automation correlation
 */
class BotDetectionService
{
    private const HEADLESS_PATTERNS = [
        'headlesschrome', 'headless', 'phantomjs', 'slimerjs', 'htmlunit', 'jsdom', 'zombie.js',
    ];

    private const AUTOMATION_FRAMEWORK_PATTERNS = [
        'selenium', 'webdriver', 'playwright', 'puppeteer', 'cypress', 'nightmare',
        'casperjs', 'chromedp', 'splash', 'mechanize', 'watir', 'taiko', 'katalon',
    ];

    private const KNOWN_BOT_CLIENTS = [
        'bot', 'crawler', 'spider', 'scraper', 'curl/', 'wget/', 'python-requests', 'python-urllib',
        'aiohttp', 'httpx', 'go-http-client', 'java/', 'apache-httpclient', 'okhttp', 'node-fetch',
        'axios/', 'undici', 'libwww-perl', 'scrapy', 'guzzlehttp', 'postmanruntime', 'insomnia/',
        'httpie', 'facebookexternalhit', 'googlebot', 'bingbot', 'yandexbot', 'baiduspider',
        'semrushbot', 'ahrefsbot', 'mj12bot', 'dotbot', 'petalbot', 'bytespider', 'gptbot',
        'claudebot', 'applebot', 'slackbot', 'discordbot', 'telegrambot', 'whatsapp/',
        'lighthouse', 'pagespeed', 'gtmetrix', 'pingdom', 'uptimerobot', 'zgrab', 'masscan', 'nikto',
    ];

    /**
     * Analyze request metadata for bot/automation indicators.
     *
     * @param string $ua
     * @param array  $headers    $_SERVER or normalized headers
     * @param array  $ipIntel    Output of IpIntelligenceService::analyze()
     * @param array  $jsSignals  Optional client-side JS telemetry (from prelander/direct JS)
     * @return array ['is_bot' => bool, 'signals' => string[], 'evidence' => array, 'fingerprint_hash' => string]
     */
    public function analyze(string $ua, array $headers = [], array $ipIntel = [], array $jsSignals = []): array
    {
        $uaTrim  = trim($ua);
        $uaLower = strtolower($uaTrim);
        $h = $this->normalizeHeaders($headers);

        $signals  = [];
        $evidence = [];

        // 1. Empty or impossibly short User-Agent
        if ($uaTrim === '' || strlen($uaTrim) < 12) {
            $signals[]       = 'empty_or_invalid_ua';
            $evidence['ua']  = 'Empty or malformed User-Agent (' . strlen($uaTrim) . ' chars)';
        }

        // 2. Headless browser indicators
        foreach (self::HEADLESS_PATTERNS as $pat) {
            if ($uaLower !== '' && str_contains($uaLower, $pat)) {
                $signals[]             = 'headless_browser';
                $evidence['headless']  = "Matched headless signature: {$pat}";
                break;
            }
        }

        // 3. Automation frameworks (Selenium / Playwright / Puppeteer / WebDriver)
        foreach (self::AUTOMATION_FRAMEWORK_PATTERNS as $pat) {
            if ($uaLower !== '' && str_contains($uaLower, $pat)) {
                $signals[]                = 'automation_framework';
                $evidence['automation']   = "Matched framework signature: {$pat}";
                break;
            }
        }

        // Check Sec-Ch-Ua header for HeadlessChrome brand leak even when UA is spoofed!
        $secChUa = strtolower($h['sec-ch-ua'] ?? '');
        if ($secChUa !== '' && (str_contains($secChUa, 'headless') || str_contains($secChUa, 'webdriver'))) {
            $signals[]                 = 'headless_browser';
            $evidence['sec_ch_ua_bot'] = 'Headless brand leaked in Sec-Ch-Ua: ' . substr($h['sec-ch-ua'], 0, 80);
        }

        // 4. Known bot / HTTP library User-Agents
        if (!in_array('headless_browser', $signals, true) && !in_array('automation_framework', $signals, true)) {
            foreach (self::KNOWN_BOT_CLIENTS as $pat) {
                if ($uaLower !== '' && str_contains($uaLower, $pat)) {
                    $signals[]          = 'known_bot_ua';
                    $evidence['bot_ua'] = "Matched bot/HTTP client: {$pat}";
                    break;
                }
            }
        }

        // 5. Behavioral HTTP Header Signal Consistency (catches bots with spoofed Chrome/Safari UAs!)
        $claimsBrowser = str_contains($uaLower, 'mozilla/5.0') && (str_contains($uaLower, 'chrome/') || str_contains($uaLower, 'safari/') || str_contains($uaLower, 'firefox/'));
        $hasHttpContext = !empty($h['server-protocol']) || !empty($h['accept']) || !empty($h['accept-language']) || !empty($h['accept-encoding']) || !empty($h['sec-fetch-mode']) || !empty($h['sec-ch-ua']) || !empty($h['via']) || !empty($h['proxy-connection']);

        if ($claimsBrowser && $hasHttpContext) {
            $missingSignals = [];
            if (empty($h['accept-language'])) $missingSignals[] = 'Accept-Language';
            if (empty($h['accept']))          $missingSignals[] = 'Accept';
            if (empty($h['accept-encoding'])) $missingSignals[] = 'Accept-Encoding';

            // Modern Desktop Chrome >= 95 almost always sends Sec-Fetch-Mode / Sec-Ch-Ua over HTTPS
            $isModernChrome = preg_match('/chrome\/(\d+)/', $uaLower, $cm) && (int)$cm[1] >= 95 && !str_contains($uaLower, 'crios');
            $isHttps = !empty($h['https']) && strtolower($h['https']) !== 'off';
            if ($isModernChrome && $isHttps && empty($h['sec-fetch-mode']) && empty($h['sec-ch-ua'])) {
                $missingSignals[] = 'Sec-Fetch/Sec-Ch-Ua';
            }

            if (count($missingSignals) >= 2) {
                $signals[]                    = 'missing_browser_signals';
                $evidence['header_anomalies'] = 'Browser UA missing standard signals: ' . implode(', ', $missingSignals);
            }

            // Platform Spoofing Mismatch: UA OS vs Sec-Ch-Ua-Platform header
            $secPlatform = strtolower(trim($h['sec-ch-ua-platform'] ?? '', "\"' "));
            if ($secPlatform !== '') {
                $uaSaysAndroid = str_contains($uaLower, 'android');
                $uaSaysWindows = str_contains($uaLower, 'windows nt');
                $uaSaysMac     = str_contains($uaLower, 'macintosh');
                $uaSaysLinux   = str_contains($uaLower, 'linux') && !$uaSaysAndroid;
                if (($uaSaysAndroid && in_array($secPlatform, ['windows', 'macos'], true))
                    || ($uaSaysWindows && in_array($secPlatform, ['android', 'ios', 'linux'], true))
                    || ($uaSaysMac && in_array($secPlatform, ['windows', 'android', 'linux'], true))
                    || ($uaSaysLinux && in_array($secPlatform, ['windows', 'macos', 'ios'], true))) {
                    $signals[]                 = 'inconsistent_browser_signals';
                    $evidence['ua_spoofing']   = "UA platform conflicts with Sec-Ch-Ua-Platform ({$secPlatform})";
                }
            }

            // Protocol anomaly: HTTP/1.0 with modern browser UA
            $proto = strtoupper($h['server-protocol'] ?? '');
            if ($proto === 'HTTP/1.0' && $isModernChrome) {
                $signals[]                = 'inconsistent_browser_signals';
                $evidence['http_version'] = 'Modern Chrome UA sent over legacy HTTP/1.0';
            }
        }

        // 6. Client-side JS execution telemetry (when passed by direct.php / prelander JS)
        if (!empty($jsSignals)) {
            if (!empty($jsSignals['webdriver']) || !empty($jsSignals['playwright']) || !empty($jsSignals['selenium'])) {
                $signals[]             = 'js_webdriver_detected';
                $evidence['js_exec']   = 'navigator.webdriver / automation hook detected';
            }
            $screenVal = strtolower(trim((string)($jsSignals['screen'] ?? '')));
            $badScreen = in_array($screenVal, ['0x0', '0x1', '1x0', '1x1'], true);
            $instantJs = isset($jsSignals['js_exec_ms']) && (float)$jsSignals['js_exec_ms'] <= 1.0 && !str_contains($uaLower, 'mobile');
            if ($badScreen || ($instantJs && (!isset($jsSignals['plugins']) || (int)$jsSignals['plugins'] === 0))) {
                $signals[]             = 'suspicious_js_pattern';
                $evidence['js_pattern']= $badScreen
                    ? "Impossible headless screen geometry ({$screenVal})"
                    : 'Sub-millisecond JS execution in empty desktop browser environment';
            }
        }

        // 7. Datacenter-originated automation correlation
        if (!empty($ipIntel['is_datacenter']) && !empty($signals)) {
            $signals[]                  = 'datacenter_automation';
            $evidence['dc_automation']  = 'Automation signal combined with datacenter IP (' . ($ipIntel['isp'] ?? $ipIntel['asn'] ?? 'datacenter') . ')';
        }

        $signals = array_values(array_unique($signals));
        $isBot   = !empty(array_intersect($signals, [
            'headless_browser', 'automation_framework', 'known_bot_ua',
            'js_webdriver_detected', 'empty_or_invalid_ua', 'datacenter_automation',
        ])) || count($signals) >= 2;

        // Privacy-conscious deterministic visitor fingerprint (SHA-256 hash, no PII stored)
        $fpSeed = implode('|', [
            $uaLower,
            strtolower($h['accept-language'] ?? ''),
            strtolower($h['sec-ch-ua'] ?? ''),
            strtolower($h['sec-ch-ua-platform'] ?? ''),
            (string)($jsSignals['screen'] ?? ''),
            (string)($jsSignals['tz'] ?? ''),
        ]);
        $fingerprintHash = hash('sha256', $fpSeed);

        return [
            'is_bot'           => $isBot,
            'signals'          => $signals,
            'evidence'         => $evidence,
            'fingerprint_hash' => $fingerprintHash,
        ];
    }

    private function normalizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            if (is_array($v)) continue;
            $key = strtolower(str_replace('_', '-', (string)$k));
            if (str_starts_with($key, 'http-')) {
                $key = substr($key, 5);
            }
            $out[$key] = trim((string)$v);
        }
        return $out;
    }
}
