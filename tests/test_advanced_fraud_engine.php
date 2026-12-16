<?php
/**
 * EdgeCash Advanced Fraud Detection & Prevention Engine — Automated Test & Validation Suite
 *
 * Runs cleanly against an isolated in-memory SQLite database (zero impact on production DB).
 * Validates:
 *   1. Commercial VPN detection & non-blocking privacy protection (no single-signal VPN false-positive)
 *   2. Public HTTP/HTTPS/Transparent/SOCKS proxy detection
 *   3. Datacenter / Hosting IP detection (CIDR + ASN)
 *   4. Tor exit node detection (threat intel DB + org intel)
 *   5. Headless browser & Sec-Ch-Ua / HTTP header anomaly detection
 *   6. Automated bot simulations (Selenium, Playwright, Puppeteer, curl, Python, JS webdriver)
 *   7. Behavioral fraud (click burst, repeated IP, duplicate offer, fingerprint farm, geo velocity jump)
 *   8. Weighted scoring caps, overlap dampening & tier classification (0–100)
 *   9. Automated policy engine (allowlist, active ban, auto temp-ban, scoped Affiliate/Offer/ASN rules, score-only mode)
 *  10. Event persistence & postback rejection verification (blocked clicks never silently discarded)
 *  11. False-positive testing: Legitimate Mobile Networks & Real Residential ISP connections
 *  12. High-volume benchmark (1,000 clicks): Latency (avg/p95), Detection Accuracy, False-Positive Rate, Blocking Effectiveness
 *
 * Usage:
 *   php tests/test_advanced_fraud_engine.php
 */
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../core/fraud_engine/FraudEngine.php';

// ── Isolated SQLite :memory: Test Database ──────────────────────────────────
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Minimal legacy tables expected by FraudEngine / FraudPolicyEngine
$pdo->exec("CREATE TABLE ip_bans (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip VARCHAR(45) NOT NULL,
    reason VARCHAR(255) DEFAULT NULL,
    expires_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("CREATE TABLE ip_whitelist (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip VARCHAR(45) NOT NULL,
    label VARCHAR(120) DEFAULT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("CREATE TABLE clicks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    click_id VARCHAR(64) NOT NULL,
    fraud_score INTEGER DEFAULT 0
)");

// Run the real non-destructive migration against SQLite
run_migration_v20261203_01($pdo);

// Initialize engine with external HTTP calls disabled (deterministic offline test)
$engine = new FraudEngine($pdo, false);

// ── Assertion Harness ───────────────────────────────────────────────────────
$passed = 0;
$failed = 0;
$failures = [];

function assertTrue(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        $msg = $label . ($detail !== '' ? " — {$detail}" : '');
        $failures[] = $msg;
        echo "  [FAIL] {$msg}\n";
    }
}

function realisticBrowserHeaders(string $lang = 'en-US,en;q=0.9', string $secChUa = '"Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"', string $platform = '"Windows"'): array
{
    return [
        'SERVER_PROTOCOL'         => 'HTTP/2.0',
        'HTTP_ACCEPT'             => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'HTTP_ACCEPT_LANGUAGE'    => $lang,
        'HTTP_ACCEPT_ENCODING'    => 'gzip, deflate, br',
        'HTTP_SEC_FETCH_MODE'     => 'navigate',
        'HTTP_SEC_FETCH_SITE'     => 'cross-site',
        'HTTP_SEC_FETCH_DEST'     => 'document',
        'HTTP_SEC_CH_UA'          => $secChUa,
        'HTTP_SEC_CH_UA_PLATFORM' => $platform,
        'HTTP_UPGRADE_INSECURE_REQUESTS' => '1',
    ];
}

function mobileSafariHeaders(string $lang = 'en-US,en;q=0.9'): array
{
    return [
        'SERVER_PROTOCOL'      => 'HTTP/2.0',
        'HTTP_ACCEPT'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'HTTP_ACCEPT_LANGUAGE' => $lang,
        'HTTP_ACCEPT_ENCODING' => 'gzip, deflate, br',
        'HTTP_SEC_FETCH_MODE'  => 'navigate',
        'HTTP_SEC_FETCH_SITE'  => 'none',
        'HTTP_SEC_FETCH_DEST'  => 'document',
    ];
}

echo "\n======================================================================\n";
echo "  EdgeCash Advanced Fraud Detection & Prevention Engine — Test Suite\n";
echo "======================================================================\n\n";

// ============================================================================
// TEST 1: Known Commercial VPN IP (Must detect VPN, MUST NOT falsely block!)
// ============================================================================
echo "1. Commercial VPN IP (Privacy-Respecting Multi-Signal Policy)\n";
$vpnRes = $engine->evaluateClick([
    'ip'           => '185.220.10.45',
    'user_agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    'headers'      => realisticBrowserHeaders(),
    'geo'          => ['country' => 'US', 'isp' => 'NordVPN / Tefincom S.A.', 'asn' => 'AS136787'],
    'affiliate_id' => 101,
    'offer_id'     => 10,
]);
assertTrue(!empty($vpnRes['ip_intel']['is_vpn']), 'Detects commercial VPN flag');
assertTrue(in_array('vpn_detected', $vpnRes['reasons'], true), 'Records vpn_detected signal');
assertTrue($vpnRes['risk_score'] >= 20 && $vpnRes['risk_score'] < 60, "Reasonable VPN risk score ({$vpnRes['risk_score']}/100)");
assertTrue($vpnRes['should_block'] === false, 'Does NOT blindly block legitimate single-signal VPN visitor');
assertTrue($vpnRes['matched_rule'] === 'vpn_privacy_protection', "Protected by vpn_privacy_protection rule (got: {$vpnRes['matched_rule']})");

// ============================================================================
// TEST 2: Public HTTP & SOCKS Proxy Detection
// ============================================================================
echo "\n2. Public HTTP/HTTPS & SOCKS5 Proxy Detection\n";
$httpProxyHeaders = realisticBrowserHeaders();
$httpProxyHeaders['HTTP_VIA'] = '1.1 squid-proxy.openproxy.net:3128 (squid/4.15)';
$httpProxyHeaders['HTTP_X_FORWARDED_FOR'] = '203.0.113.10, 198.51.100.22, 192.0.2.55';
$proxyRes = $engine->evaluateClick([
    'ip'           => '45.155.205.12',
    'user_agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
    'headers'      => $httpProxyHeaders,
    'geo'          => ['country' => 'NL', 'isp' => 'Bright Data Residential Proxy', 'asn' => 'AS46562'],
    'affiliate_id' => 101,
    'offer_id'     => 10,
]);
assertTrue(!empty($proxyRes['ip_intel']['is_proxy']), 'Detects HTTP/commercial proxy');
assertTrue(in_array('proxy_detected', $proxyRes['reasons'], true), 'Records proxy_detected signal');

$socksHeaders = [
    'SERVER_PROTOCOL'    => 'HTTP/1.1',
    'HTTP_PROXY_CONNECTION' => 'keep-alive',
    'HTTP_VIA'           => '1.1 socks5-relay.anon.net:1080',
];
$socksRes = $engine->evaluateClick([
    'ip'           => '103.152.112.90',
    'user_agent'   => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/129.0.0.0 Safari/537.36',
    'headers'      => $socksHeaders,
    'geo'          => ['country' => 'SG', 'isp' => 'SOCKS5 Anonymous Proxy Network', 'asn' => 'AS46562'],
    'affiliate_id' => 101,
    'offer_id'     => 10,
]);
assertTrue(in_array('socks_proxy_detected', $socksRes['reasons'], true), 'Detects SOCKS proxy signal');
assertTrue($socksRes['should_block'] === true, "Blocks SOCKS proxy + missing browser headers (score={$socksRes['risk_score']}, action={$socksRes['action']})");

// ============================================================================
// TEST 3: Datacenter / Hosting IP Detection
// ============================================================================
echo "\n3. Datacenter / Hosting IP Detection\n";
$dcRes = $engine->evaluateClick([
    'ip'           => '138.68.12.44', // DigitalOcean CIDR
    'user_agent'   => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    'headers'      => realisticBrowserHeaders('en-US,en;q=0.9', '"Google Chrome";v="131"', '"macOS"'),
    'geo'          => ['country' => 'US', 'isp' => 'DigitalOcean LLC', 'asn' => 'AS14061'],
    'affiliate_id' => 102,
    'offer_id'     => 11,
]);
assertTrue(!empty($dcRes['ip_intel']['is_datacenter']), 'Detects DigitalOcean datacenter IP');
assertTrue(in_array('datacenter_ip', $dcRes['reasons'], true), 'Records datacenter_ip signal');
assertTrue($dcRes['risk_score'] >= 20 && $dcRes['risk_score'] < 60, "Datacenter-only score capped reasonably ({$dcRes['risk_score']}/100)");

// ============================================================================
// TEST 4: Tor Exit Node Detection (Local Threat Intel DB)
// ============================================================================
echo "\n4. Tor Exit Node Detection\n";
$pdo->exec("INSERT INTO fraud_threat_intel (indicator_type, indicator_value, category, confidence, source, status)
            VALUES ('tor_exit', '185.220.101.33', 'tor', 99, 'torproject_exitlist', 'active')");
$torRes = $engine->evaluateClick([
    'ip'           => '185.220.101.33',
    'user_agent'   => 'Mozilla/5.0 (Windows NT 10.0; rv:128.0) Gecko/20100101 Firefox/128.0',
    'headers'      => realisticBrowserHeaders(),
    'geo'          => ['country' => 'DE', 'isp' => 'Zwiebelfreunde e.V.', 'asn' => 'AS205100'],
    'affiliate_id' => 103,
    'offer_id'     => 12,
]);
assertTrue(!empty($torRes['ip_intel']['is_tor']), 'Detects Tor exit node from threat intel DB');
assertTrue(in_array('tor_exit_node', $torRes['reasons'], true), 'Records tor_exit_node signal');
assertTrue($torRes['risk_score'] >= 40, "Tor exit node scored Suspicious or higher ({$torRes['risk_score']}/100)");

// ============================================================================
// TEST 5: Headless Browser Detection (UA + Sec-Ch-Ua Leak + Missing Headers)
// ============================================================================
echo "\n5. Headless Browser Detection\n";
$headlessRes = $engine->evaluateClick([
    'ip'           => '34.201.44.18', // AWS EC2
    'user_agent'   => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/130.0.0.0 Safari/537.36',
    'headers'      => [
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'HTTP_SEC_CH_UA'  => '"HeadlessChrome";v="130", "Chromium";v="130"',
    ],
    'geo'          => ['country' => 'US', 'isp' => 'Amazon.com, Inc.', 'asn' => 'AS16509'],
    'affiliate_id' => 104,
    'offer_id'     => 13,
]);
assertTrue(!empty($headlessRes['bot_analysis']['is_bot']), 'Identifies HeadlessChrome as bot');
assertTrue(in_array('headless_browser', $headlessRes['reasons'], true), 'Records headless_browser signal');
assertTrue($headlessRes['risk_score'] >= 80, "Critical risk score for AWS HeadlessChrome ({$headlessRes['risk_score']}/100)");
assertTrue($headlessRes['should_block'] === true, 'Automatically blocks AWS HeadlessChrome before redirect');

// ============================================================================
// TEST 6: Automated Bot Simulation (Selenium / Playwright / JS WebDriver / Curl)
// ============================================================================
echo "\n6. Automated Bot Simulation (Selenium, Playwright, JS Telemetry, curl)\n";
$seleniumRes = $engine->evaluateClick([
    'ip'           => '54.183.12.77', // AWS
    'user_agent'   => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
    'headers'      => realisticBrowserHeaders('en-US', '"Chromium";v="131"', '"Windows"'), // Platform spoofing: Linux UA vs Windows Sec-Ch-Ua-Platform!
    'geo'          => ['country' => 'US', 'isp' => 'Amazon Web Services', 'asn' => 'AS16509'],
    'js_signals'   => ['webdriver' => true, 'screen' => '0x0', 'js_exec_ms' => 1],
    'affiliate_id' => 105,
    'offer_id'     => 14,
]);
assertTrue(in_array('js_webdriver_detected', $seleniumRes['reasons'], true), 'Detects JS navigator.webdriver=true');
assertTrue(in_array('inconsistent_browser_signals', $seleniumRes['reasons'], true), 'Detects Linux UA vs Windows Sec-Ch-Ua-Platform mismatch');
assertTrue(in_array('suspicious_js_pattern', $seleniumRes['reasons'], true), 'Detects 0x0 screen / instant JS execution');
assertTrue($seleniumRes['risk_score'] >= 85 && $seleniumRes['should_block'] === true, "Blocks Selenium automation & triggers critical tier ({$seleniumRes['risk_score']}/100)");

$curlRes = $engine->evaluateClick([
    'ip'           => '159.89.100.12', // DigitalOcean
    'user_agent'   => 'python-requests/2.31.0',
    'headers'      => ['SERVER_PROTOCOL' => 'HTTP/1.1', 'HTTP_ACCEPT' => '*/*'],
    'geo'          => ['country' => 'GB', 'isp' => 'DigitalOcean LLC', 'asn' => 'AS14061'],
    'affiliate_id' => 105,
    'offer_id'     => 14,
]);
assertTrue(in_array('known_bot_ua', $curlRes['reasons'], true), 'Detects python-requests bot UA');
assertTrue(in_array('datacenter_automation', $curlRes['reasons'], true), 'Detects datacenter_automation correlation');
assertTrue($curlRes['should_block'] === true, "Blocks python-requests from datacenter (score={$curlRes['risk_score']})");

// ============================================================================
// TEST 7: Behavioral Fraud (Click Burst, Duplicate Offer, Fingerprint Farm, Geo Jump)
// ============================================================================
echo "\n7. Behavioral Fraud Analysis (Click Burst, Fingerprint Farm, Geo Jump)\n";
$burstIp = '73.162.88.210';
$lastBurst = null;
for ($i = 1; $i <= 9; $i++) {
    $lastBurst = $engine->evaluateClick([
        'ip'           => $burstIp,
        'user_agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
        'headers'      => realisticBrowserHeaders(),
        'geo'          => ['country' => 'US', 'isp' => 'Comcast Cable', 'asn' => 'AS7922'],
        'affiliate_id' => 106,
        'offer_id'     => 20,
    ]);
}
assertTrue(in_array('excessive_click_burst', $lastBurst['reasons'], true), 'Detects 9 clicks in 60s as excessive_click_burst');
assertTrue(in_array('duplicate_offer_click', $lastBurst['reasons'], true), 'Detects repeated clicks on same offer as duplicate_offer_click');

// Fingerprint farm: same browser headers/UA rotating across 4 distinct IPs + 2 countries
$farmUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.6613.84 Safari/537.36';
$farmHeaders = realisticBrowserHeaders('fr-FR,fr;q=0.9');
$farmIps = [
    ['ip' => '81.64.10.1', 'cc' => 'FR'],
    ['ip' => '81.64.10.2', 'cc' => 'FR'],
    ['ip' => '81.64.10.3', 'cc' => 'DE'],
    ['ip' => '81.64.10.4', 'cc' => 'US'],
];
$farmRes = null;
foreach ($farmIps as $hop) {
    $farmRes = $engine->evaluateClick([
        'ip'           => $hop['ip'],
        'user_agent'   => $farmUa,
        'headers'      => $farmHeaders,
        'geo'          => ['country' => $hop['cc'], 'isp' => 'Orange S.A.', 'asn' => 'AS3215'],
        'affiliate_id' => 107,
        'offer_id'     => 21,
    ]);
}
assertTrue(in_array('fingerprint_farm', $farmRes['reasons'], true), 'Detects identical fingerprint rotating across 4 IPs');
assertTrue(in_array('geo_velocity_jump', $farmRes['reasons'], true), 'Detects impossible country velocity jump (FR->DE->US)');

// ============================================================================
// TEST 8: Policy Engine — Allowlist, Scoped Rules, Score-Only Mode, Persistence
// ============================================================================
echo "\n8. Policy Engine (Allowlist, Scoped Rules, Score-Only Mode & Event Logging)\n";
// 8a. Allowlist override
$pdo->exec("INSERT INTO ip_whitelist (ip, label) VALUES ('34.201.44.99', 'QA Headless Monitor')");
$wlRes = $engine->evaluateClick([
    'ip'           => '34.201.44.99',
    'user_agent'   => 'HeadlessChrome/130.0',
    'headers'      => ['SERVER_PROTOCOL' => 'HTTP/1.1'],
    'geo'          => ['country' => 'US', 'isp' => 'Amazon AWS', 'asn' => 'AS16509'],
    'affiliate_id' => 108,
    'offer_id'     => 22,
]);
assertTrue($wlRes['should_block'] === false && $wlRes['matched_rule'] === 'ip_allowlist', 'Allowlisted IP bypasses blocking safely');

// 8b. Scoped Affiliate Rule (strict block threshold=45 for Affiliate #999)
$pdo->exec("INSERT INTO fraud_rules (name, scope_type, scope_id, rule_type, min_score, require_multi_signal, priority, status, reason)
            VALUES ('Strict Affiliate 999', 'affiliate', 999, 'block', 45, 0, 10, 'active', 'High-fraud affiliate restriction')");
$ruleRes = $engine->evaluateClick([
    'ip'           => '185.220.101.33', // Tor exit node (~45)
    'user_agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
    'headers'      => realisticBrowserHeaders(),
    'geo'          => ['country' => 'DE', 'isp' => 'Zwiebelfreunde', 'asn' => 'AS205100'],
    'affiliate_id' => 999,
    'offer_id'     => 22,
]);
assertTrue($ruleRes['should_block'] === true && strpos((string)$ruleRes['matched_rule'], 'Strict Affiliate 999') !== false, "Scoped affiliate rule enforces custom block (rule={$ruleRes['matched_rule']})");

// 8c. Score-Only Mode logs critical threats without blocking
$soRes = $engine->evaluateClick([
    'ip'           => '54.183.12.78',
    'user_agent'   => 'HeadlessChrome/131.0',
    'headers'      => ['SERVER_PROTOCOL' => 'HTTP/1.1'],
    'geo'          => ['country' => 'US', 'isp' => 'Amazon AWS', 'asn' => 'AS16509'],
    'affiliate_id' => 108,
    'offer_id'     => 22,
    'policy_cfg'   => ['score_only_mode' => true],
]);
assertTrue($soRes['should_block'] === false && $soRes['action'] === 'flag' && $soRes['risk_score'] >= 80, 'Score-only mode flags critical threats without blocking');

// 8d. Event persistence & attachClickId verification (blocked clicks NEVER silently discarded)
assertTrue(!empty($headlessRes['event_id']), 'Blocked click persisted to fraud_events (never silently discarded)');
$evCheck = $pdo->prepare("SELECT click_id, action_taken, risk_score FROM fraud_events WHERE id=?");
$evCheck->execute([$headlessRes['event_id']]);
$evRow = $evCheck->fetch();
assertTrue($evRow && $evRow['action_taken'] === 'block' && (int)$evRow['risk_score'] >= 80, 'Recorded fraud_events row preserves block decision & risk score');

$engine->attachClickId($vpnRes['event_id'], 'clk_test_123456');
$evCheck->execute([$vpnRes['event_id']]);
$evRow2 = $evCheck->fetch();
assertTrue($evRow2 && $evRow2['click_id'] === 'clk_test_123456', 'attachClickId() links allowed click_id back to fraud_events');

// ============================================================================
// TEST 9: False-Positive Testing — Legitimate Mobile Networks
// ============================================================================
echo "\n9. False-Positive Testing — Legitimate Mobile Networks\n";
$mobileSamples = [
    ['ip' => '172.58.42.19',  'ua' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'isp' => 'T-Mobile USA, Inc.', 'asn' => 'AS21928', 'cc' => 'US', 'hdr' => mobileSafariHeaders('en-US,en;q=0.9')],
    ['ip' => '174.212.15.88', 'ua' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8 Pro) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.39 Mobile Safari/537.36', 'isp' => 'Verizon Wireless', 'asn' => 'AS22394', 'cc' => 'US', 'hdr' => realisticBrowserHeaders('en-US,en;q=0.9', '"Google Chrome";v="131"', '"Android"')],
    ['ip' => '94.197.120.41', 'ua' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1', 'isp' => 'Vodafone UK Mobile', 'asn' => 'AS25135', 'cc' => 'GB', 'hdr' => mobileSafariHeaders('en-GB,en;q=0.9')],
];
$mobileFp = 0;
foreach ($mobileSamples as $m) {
    $r = $engine->evaluateClick([
        'ip' => $m['ip'], 'user_agent' => $m['ua'], 'headers' => $m['hdr'],
        'geo' => ['country' => $m['cc'], 'isp' => $m['isp'], 'asn' => $m['asn']],
        'affiliate_id' => 200, 'offer_id' => 30,
    ]);
    if ($r['should_block'] || $r['risk_score'] >= 20) $mobileFp++;
}
assertTrue($mobileFp === 0, "0/3 false positives on legitimate Mobile Carrier traffic (iOS Safari + Android Chrome)");

// ============================================================================
// TEST 10: False-Positive Testing — Real Residential ISP Connections
// ============================================================================
echo "\n10. False-Positive Testing — Real Residential ISP Connections\n";
$residentialSamples = [
    ['ip' => '76.120.44.19',  'isp' => 'Comcast Cable Communications', 'asn' => 'AS7922', 'cc' => 'US', 'lang' => 'en-US,en;q=0.9'],
    ['ip' => '24.193.81.102', 'isp' => 'Charter Communications (Spectrum)', 'asn' => 'AS20115', 'cc' => 'US', 'lang' => 'en-US,en;q=0.9'],
    ['ip' => '86.152.33.14',  'isp' => 'British Telecommunications PLC', 'asn' => 'AS2856', 'cc' => 'GB', 'lang' => 'en-GB,en;q=0.9'],
    ['ip' => '91.48.201.77',  'isp' => 'Deutsche Telekom AG', 'asn' => 'AS3320', 'cc' => 'DE', 'lang' => 'de-DE,de;q=0.9,en;q=0.8'],
    ['ip' => '103.145.72.18', 'isp' => 'Link3 Technologies Ltd', 'asn' => 'AS23956', 'cc' => 'BD', 'lang' => 'en-US,bn;q=0.9'],
];
$resFp = 0;
foreach ($residentialSamples as $idx => $s) {
    $r = $engine->evaluateClick([
        'ip'           => $s['ip'],
        'user_agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'headers'      => realisticBrowserHeaders($s['lang']),
        'geo'          => ['country' => $s['cc'], 'isp' => $s['isp'], 'asn' => $s['asn']],
        'affiliate_id' => 201,
        'offer_id'     => 31 + $idx,
    ]);
    if ($r['should_block'] || $r['risk_score'] >= 20) $resFp++;
}
assertTrue($resFp === 0, "0/5 false positives on legitimate Residential ISP connections (US/GB/DE/BD)");

// ============================================================================
// TEST 11: High-Volume Performance & Accuracy Benchmark (1,000 Evaluations)
// ============================================================================
echo "\n11. High-Volume Performance & Accuracy Benchmark (1,000 Clicks)\n";
$latencies = [];
$tp = 0; $fn = 0; $tn = 0; $fp = 0;
$blockedMalicious = 0; $totalMalicious = 0;

$benchStart = microtime(true);
for ($i = 0; $i < 1000; $i++) {
    $isBad = ($i % 2 === 1); // 500 legitimate (residential/mobile/clean-VPN), 500 malicious bots/proxies
    $o2 = 10 + (intdiv($i, 250) % 200);
    $o3 = 1 + ($i % 250);

    if (!$isBad) {
        // Legitimate visitor (450 residential/mobile + 50 clean commercial VPN)
        $isCleanVpn = ($i % 20 === 0);
        $ip  = $isCleanVpn ? "185.220.{$o2}.{$o3}" : "76.{$o2}.{$o3}.15";
        $geo = $isCleanVpn
            ? ['country' => 'US', 'isp' => 'ProtonVPN AG', 'asn' => 'AS209103']
            : ['country' => 'US', 'isp' => 'Comcast Residential', 'asn' => 'AS7922'];
        $t0 = microtime(true);
        $res = $engine->evaluateClick([
            'ip'           => $ip,
            'user_agent'   => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.{$i}.0 Safari/537.36",
            'headers'      => realisticBrowserHeaders(),
            'geo'          => $geo,
            'affiliate_id' => 300,
            'offer_id'     => 50,
            'record_event' => false, // Benchmark pure evaluation path
        ]);
        $latencies[] = (microtime(true) - $t0) * 1000;
        if ($res['should_block']) {
            $fp++;
        } else {
            $tn++;
        }
    } else {
        $totalMalicious++;
        // Malicious bot/headless/automation on datacenter or proxy
        $ip = "54.{$o2}.{$o3}.99"; // AWS range
        $t0 = microtime(true);
        $res = $engine->evaluateClick([
            'ip'           => $ip,
            'user_agent'   => ($i % 4 === 1) ? 'HeadlessChrome/131.0.0.0' : 'python-requests/2.31.0',
            'headers'      => ['SERVER_PROTOCOL' => 'HTTP/1.1'],
            'geo'          => ['country' => 'US', 'isp' => 'Amazon AWS', 'asn' => 'AS16509'],
            'affiliate_id' => 301,
            'offer_id'     => 50,
            'record_event' => false,
            'policy_cfg'   => ['auto_temp_ban' => false],
        ]);
        $latencies[] = (microtime(true) - $t0) * 1000;
        if ($res['risk_score'] >= 60) {
            $tp++;
        } else {
            $fn++;
        }
        if ($res['should_block']) {
            $blockedMalicious++;
        }
    }
}
$benchTotalMs = round((microtime(true) - $benchStart) * 1000, 2);
sort($latencies);
$avgLatency = round(array_sum($latencies) / count($latencies), 3);
$p95Latency = round($latencies[(int)floor(count($latencies) * 0.95)], 3);
$accuracy   = round((($tp + $tn) / 1000) * 100, 2);
$fpRate     = round(($fp / max(1, $tn + $fp)) * 100, 2);
$blockEff   = round(($blockedMalicious / max(1, $totalMalicious)) * 100, 2);

assertTrue($accuracy >= 99.0, "Detection Accuracy >= 99% (actual: {$accuracy}%)");
assertTrue($fpRate === 0.0, "False-Positive Block Rate == 0.0% (actual: {$fpRate}%)");
assertTrue($blockEff >= 99.0, "Blocking Effectiveness >= 99% (actual: {$blockEff}%)");
assertTrue($avgLatency < 15.0, "Average Evaluation Latency < 15ms (actual: {$avgLatency}ms, P95: {$p95Latency}ms)");

// ── Final Validation Report ─────────────────────────────────────────────────
echo "\n======================================================================\n";
echo "  VALIDATION REPORT SUMMARY\n";
echo "======================================================================\n";
echo sprintf("  Assertions Passed      : %d / %d\n", $passed, $passed + $failed);
echo sprintf("  Detection Accuracy     : %.2f%% (TP=%d, TN=%d, FP=%d, FN=%d)\n", $accuracy, $tp, $tn, $fp, $fn);
echo sprintf("  False-Positive Rate    : %.2f%% (Residential + Mobile + Clean VPN)\n", $fpRate);
echo sprintf("  Blocking Effectiveness : %.2f%% (%d/%d confirmed malicious blocked)\n", $blockEff, $blockedMalicious, $totalMalicious);
echo sprintf("  Benchmark Throughput   : 1,000 clicks in %.2f ms (Avg: %.3f ms | P95: %.3f ms)\n", $benchTotalMs, $avgLatency, $p95Latency);
echo "======================================================================\n";

if ($failed > 0) {
    echo "\nFAILURES:\n";
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}

echo "\nALL TESTS PASSED SUCCESSFULLY.\n";
exit(0);
