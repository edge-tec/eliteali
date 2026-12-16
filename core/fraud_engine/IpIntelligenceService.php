<?php
/**
 * IpIntelligenceService — Enterprise IP Intelligence, Proxy, VPN, Tor, Datacenter & Reputation Engine.
 *
 * Evaluation order (fastest-first, zero blocking external calls on cache hit):
 *  1. Multi-tier cache (in-memory -> Redis -> APCu -> fraud_ip_intelligence_cache DB table)
 *  2. Local threat intelligence DB (`fraud_threat_intel` + `ip_bans`) for Tor exit nodes,
 *     malicious IPs, blacklisted CIDRs, and high-risk ASNs
 *  3. HTTP Proxy Header Forensics (HTTP/HTTPS/Transparent/Anonymous/Multi-hop XFF/SOCKS leaks)
 *  4. Built-in CIDR + ASN/ISP intelligence (VpnDetector + extended Commercial VPN / Residential Proxy / Hosting ASNs)
 *  5. Geolocation Consistency Analysis (Cloudflare CF-IPCountry vs GeoIP, Accept-Language vs GeoIP)
 *  6. Optional external IP intelligence enrichment (ProxyCheck, IPHub, IPQS, AbuseIPDB) ONLY on cache miss
 *     with strict short timeout and graceful offline fallback.
 */
require_once __DIR__ . '/FraudCache.php';
require_once __DIR__ . '/../vpn_detector.php';

class IpIntelligenceService
{
    private PDO $db;
    private bool $allowExternalLookup;

    /** Known high-risk hosting, bulletproof & commercial VPN ASNs */
    private const SUSPICIOUS_ASNS = [
        'AS16509' => ['type' => 'datacenter', 'org' => 'Amazon AWS'],
        'AS14618' => ['type' => 'datacenter', 'org' => 'Amazon AWS'],
        'AS15169' => ['type' => 'datacenter', 'org' => 'Google Cloud'],
        'AS396982'=> ['type' => 'datacenter', 'org' => 'Google Cloud'],
        'AS8075'  => ['type' => 'datacenter', 'org' => 'Microsoft Azure'],
        'AS14061' => ['type' => 'datacenter', 'org' => 'DigitalOcean'],
        'AS63949' => ['type' => 'datacenter', 'org' => 'Akamai / Linode'],
        'AS20473' => ['type' => 'datacenter', 'org' => 'Vultr / Constant'],
        'AS24940' => ['type' => 'datacenter', 'org' => 'Hetzner Online'],
        'AS16276' => ['type' => 'datacenter', 'org' => 'OVH SAS'],
        'AS60781' => ['type' => 'datacenter', 'org' => 'LeaseWeb'],
        'AS51167' => ['type' => 'datacenter', 'org' => 'Contabo'],
        'AS9009'  => ['type' => 'vpn',        'org' => 'M247 (Commercial VPN Transit)'],
        'AS212238'=> ['type' => 'vpn',        'org' => 'Datacamp / Commercial VPN'],
        'AS60068' => ['type' => 'vpn',        'org' => 'Datacamp / CDN77 VPN'],
        'AS136787'=> ['type' => 'vpn',        'org' => 'Tefincom / NordVPN'],
        'AS39351' => ['type' => 'vpn',        'org' => 'Mullvad / 31173 Services'],
        'AS209103'=> ['type' => 'vpn',        'org' => 'ProtonVPN'],
        'AS46562' => ['type' => 'proxy',      'org' => 'Performive / Proxy Infrastructure'],
        'AS36352' => ['type' => 'datacenter', 'org' => 'ColoCrossing'],
        'AS29802' => ['type' => 'datacenter', 'org' => 'HIVELOCITY'],
        'AS49981' => ['type' => 'datacenter', 'org' => 'WorldStream'],
        'AS197540'=> ['type' => 'datacenter', 'org' => 'Netcup'],
        'AS53667' => ['type' => 'tor',        'org' => 'FranTech / BuyVM (High Tor/Proxy)'],
    ];

    /** Commercial VPN ISP/Org keywords (distinct from generic hosting) */
    private const VPN_ORG_KEYWORDS = [
        'nordvpn', 'tefincom', 'expressvpn', 'mullvad', 'surfshark', 'protonvpn', 'proton ag',
        'private internet access', 'cyberghost', 'ipvanish', 'purevpn', 'windscribe', 'tunnelbear',
        'hotspot shield', 'hide.me', 'torguard', 'hidemyass', 'ivacy', 'astrill', 'airvpn',
        'zenmate', 'm247', 'vpn', 'wireguard', 'openvpn', 'datacamp limited',
    ];

    /** Known residential/commercial proxy network keywords */
    private const PROXY_ORG_KEYWORDS = [
        'luminati', 'bright data', 'oxylabs', 'smartproxy', 'packetstream', 'iproyal',
        'netnut', 'geosurf', 'soax', 'shifter', 'proxyrack', 'stormproxies', '911.re',
        'socks', 'anonymous proxy', 'web proxy', 'proxy server',
    ];

    /** Curated Tor exit node prefix / well-known indicators (supplemented by fraud_threat_intel cron) */
    private const TOR_ORG_KEYWORDS = [
        'tor exit', 'tor-exit', 'torproject', 'tor relay', 'zwiebelfreunde', 'quintex',
        'emerald onion', 'calyx institute', 'nos oignons', 'artikel 10', 'applied privacy',
    ];

    public function __construct(?PDO $pdo = null, bool $allowExternalLookup = true)
    {
        $this->db = $pdo ?? db();
        $this->allowExternalLookup = $allowExternalLookup;
    }

    /**
     * Analyze an IP + request headers and return a structured intelligence profile.
     *
     * @param string $ip
     * @param array  $headers  Normalized lowercase or $_SERVER-style headers
     * @param array  $geoHint  Optional pre-fetched geo data ['country','isp','asn','asn_org']
     * @return array
     */
    public function analyze(string $ip, array $headers = [], array $geoHint = []): array
    {
        $isPrivate = !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($isPrivate) {
            return $this->emptyProfile($ip, $geoHint, 'private');
        }

        // 1. Check multi-tier cache (Redis / APCu / local / DB)
        $base = $this->loadCached($ip);
        if ($base === null) {
            $base = $this->buildBaseIntelligence($ip, $geoHint);
            $this->saveCached($ip, $base);
        } else {
            // Merge any richer geoHint if cached country/isp was empty
            if (empty($base['country']) && !empty($geoHint['country'])) $base['country'] = strtoupper((string)$geoHint['country']);
            if (empty($base['isp']) && !empty($geoHint['isp'])) $base['isp'] = (string)$geoHint['isp'];
            if (empty($base['asn']) && !empty($geoHint['asn'])) $base['asn'] = strtoupper((string)$geoHint['asn']);
        }

        // 2. Always evaluate LIVE per-request signals (never cached across requests!)
        $signals  = $base['signals'] ?? [];
        $evidence = $base['evidence'] ?? [];

        // 2a. Local threat intel DB + ip_bans check (always fresh)
        $threatHit = $this->checkLocalThreatIntel($ip, $base['asn'] ?? '');
        if ($threatHit['is_malicious']) {
            $base['is_malicious']     = true;
            $base['reputation_score'] = max((int)$base['reputation_score'], (int)$threatHit['confidence']);
            $signals[]                = 'known_malicious_ip';
            $evidence['malicious_ip'] = $threatHit['detail'];
        }
        if ($threatHit['is_tor']) {
            $base['is_tor']   = true;
            $base['is_proxy'] = true;
            $base['proxy_type'] = 'tor';
            $signals[]        = 'tor_exit_node';
            $evidence['tor']  = $threatHit['detail'];
        }
        if ($threatHit['is_asn_blocked']) {
            $base['is_datacenter'] = true;
            $signals[]             = 'suspicious_asn';
            $evidence['asn_intel'] = $threatHit['detail'];
        }
        if ($threatHit['is_banned']) {
            $base['is_malicious'] = true;
            $signals[]            = 'active_ip_ban';
            $evidence['ip_ban']   = $threatHit['ban_reason'];
        }

        // 2b. Live HTTP Proxy Header Forensics (HTTP/HTTPS/SOCKS/Transparent/Anonymous)
        $hdrCheck = $this->inspectProxyHeaders($headers, $ip);
        if ($hdrCheck['detected']) {
            $base['is_proxy']   = true;
            $base['proxy_type'] = $base['proxy_type'] ?: $hdrCheck['proxy_type'];
            $signals[]          = $hdrCheck['signal'];
            $evidence['proxy_headers'] = $hdrCheck['detail'];
        }

        // 2c. Geolocation Inconsistency Check (CF-IPCountry vs GeoIP / Accept-Language mismatch)
        $geoCheck = $this->checkGeoConsistency($headers, $base['country'] ?? '');
        if ($geoCheck['inconsistent']) {
            $signals[] = 'geo_inconsistency';
            $evidence['geo_inconsistency'] = $geoCheck['detail'];
        }

        $base['signals']  = array_values(array_unique($signals));
        $base['evidence'] = $evidence;
        return $base;
    }

    private function buildBaseIntelligence(string $ip, array $geoHint): array
    {
        $profile = $this->emptyProfile($ip, $geoHint, 'local');
        $signals  = [];
        $evidence = [];

        // Extract ASN code if embedded in ISP/org (e.g. "AS14061 DigitalOcean, LLC")
        $isp    = trim((string)($geoHint['isp'] ?? ''));
        $asnOrg = trim((string)($geoHint['asn_org'] ?? $geoHint['org'] ?? $isp));
        $asn    = strtoupper(trim((string)($geoHint['asn'] ?? '')));
        if ($asn === '' && preg_match('/\b(AS\d{2,7})\b/i', $isp . ' ' . $asnOrg, $m)) {
            $asn = strtoupper($m[1]);
        }
        $profile['asn']     = $asn ?: null;
        $profile['asn_org'] = $asnOrg ?: null;
        $profile['isp']     = $isp ?: null;

        $combinedOrg = strtolower($isp . ' ' . $asnOrg);

        // Check known ASN catalog
        if ($asn !== '' && isset(self::SUSPICIOUS_ASNS[$asn])) {
            $meta = self::SUSPICIOUS_ASNS[$asn];
            $profile['asn_org'] = $profile['asn_org'] ?: $meta['org'];
            if ($meta['type'] === 'vpn') {
                $profile['is_vpn'] = true;
                $signals[] = 'vpn_detected';
                $evidence['asn'] = "{$asn} ({$meta['org']})";
            } elseif ($meta['type'] === 'proxy') {
                $profile['is_proxy']   = true;
                $profile['proxy_type'] = 'residential_or_commercial';
                $signals[] = 'proxy_detected';
                $evidence['asn'] = "{$asn} ({$meta['org']})";
            } elseif ($meta['type'] === 'tor') {
                $profile['is_tor']   = true;
                $profile['is_proxy'] = true;
                $profile['proxy_type'] = 'tor';
                $signals[] = 'tor_exit_node';
                $evidence['asn'] = "{$asn} ({$meta['org']})";
            } else {
                $profile['is_datacenter'] = true;
                $signals[] = 'datacenter_ip';
                $evidence['asn'] = "{$asn} ({$meta['org']})";
            }
        }

        // Keyword checks on ISP / ASN org
        if ($combinedOrg !== '') {
            foreach (self::TOR_ORG_KEYWORDS as $kw) {
                if (str_contains($combinedOrg, $kw)) {
                    $profile['is_tor']   = true;
                    $profile['is_proxy'] = true;
                    $profile['proxy_type'] = 'tor';
                    $signals[] = 'tor_exit_node';
                    $evidence['tor_org'] = $isp ?: $asnOrg;
                    break;
                }
            }
            foreach (self::VPN_ORG_KEYWORDS as $kw) {
                if (str_contains($combinedOrg, $kw)) {
                    $profile['is_vpn'] = true;
                    $signals[] = 'vpn_detected';
                    $evidence['vpn_org'] = $isp ?: $asnOrg;
                    break;
                }
            }
            foreach (self::PROXY_ORG_KEYWORDS as $kw) {
                if (str_contains($combinedOrg, $kw)) {
                    $isSocksOrg = str_contains($combinedOrg, 'socks');
                    $profile['is_proxy']   = true;
                    $profile['proxy_type'] = $isSocksOrg ? 'socks' : 'residential_proxy';
                    $signals[] = $isSocksOrg ? 'socks_proxy_detected' : 'proxy_detected';
                    $evidence['proxy_org'] = $isp ?: $asnOrg;
                    break;
                }
            }
        }

        // Piggyback on built-in VpnDetector CIDR & ISP heuristics (pure in-memory, <0.2ms)
        if (!class_exists('VpnDetector') && file_exists(__DIR__ . '/../vpn_detector.php')) {
            require_once __DIR__ . '/../vpn_detector.php';
        }
        if (class_exists('VpnDetector')) {
            try {
                $vd = VpnDetector::detect($ip, $geoHint);
                if (!empty($vd['detected'])) {
                    $r = (string)($vd['reason'] ?? '');
                    if ($r === 'tor') {
                        $profile['is_tor']   = true;
                        $profile['is_proxy'] = true;
                        $profile['proxy_type'] = 'tor';
                        $signals[] = 'tor_exit_node';
                        $evidence['cidr'] = $vd['detail'] ?? 'tor_cidr';
                    } elseif ($r === 'vpn') {
                        $profile['is_vpn'] = true;
                        $signals[] = 'vpn_detected';
                        $evidence['cidr'] = $vd['detail'] ?? 'vpn_cidr';
                    } elseif ($r === 'proxy') {
                        $profile['is_proxy']   = true;
                        $profile['proxy_type'] = $profile['proxy_type'] ?: 'http_proxy';
                        $signals[] = 'proxy_detected';
                        $evidence['cidr'] = $vd['detail'] ?? 'proxy_signal';
                    } elseif ($r === 'datacenter') {
                        $profile['is_datacenter'] = true;
                        $signals[] = 'datacenter_ip';
                        $evidence['cidr'] = $vd['detail'] ?? 'datacenter_cidr';
                    }
                }
            } catch (Throwable $e) {}
        }

        // Optional external intelligence enrichment (ONLY on cache miss, short timeout, graceful fallback)
        if ($this->allowExternalLookup && function_exists('setting') && setting('fraud_external_intel_enabled', '1') === '1') {
            $ext = $this->enrichFromExternalProviders($ip);
            if ($ext !== null) {
                $profile['provider'] = $ext['provider'];
                if (!empty($ext['country']) && empty($profile['country'])) $profile['country'] = $ext['country'];
                if (!empty($ext['asn']) && empty($profile['asn']))         $profile['asn'] = $ext['asn'];
                if (!empty($ext['isp']) && empty($profile['isp']))         $profile['isp'] = $ext['isp'];
                if (!empty($ext['is_vpn'])) {
                    $profile['is_vpn'] = true;
                    $signals[] = 'vpn_detected';
                }
                if (!empty($ext['is_proxy'])) {
                    $profile['is_proxy']   = true;
                    $profile['proxy_type'] = $ext['proxy_type'] ?: ($profile['proxy_type'] ?: 'proxy');
                    $signals[] = 'proxy_detected';
                }
                if (!empty($ext['is_tor'])) {
                    $profile['is_tor'] = true;
                    $signals[] = 'tor_exit_node';
                }
                if (!empty($ext['is_datacenter'])) {
                    $profile['is_datacenter'] = true;
                    $signals[] = 'datacenter_ip';
                }
                if (!empty($ext['is_malicious'])) {
                    $profile['is_malicious'] = true;
                    $signals[] = 'known_malicious_ip';
                }
                $profile['reputation_score'] = max((int)$profile['reputation_score'], (int)($ext['reputation_score'] ?? 0));
                $profile['abuse_reports']    = max((int)$profile['abuse_reports'], (int)($ext['abuse_reports'] ?? 0));
                $evidence['external_intel']  = $ext['summary'] ?? $ext['provider'];
            }
        }

        // Compute baseline IP reputation score (0-100) from intelligence flags
        $rep = (int)$profile['reputation_score'];
        if ($profile['is_malicious'])  $rep = max($rep, 85);
        if ($profile['is_tor'])        $rep = max($rep, 75);
        if ($profile['is_proxy'])      $rep = max($rep, 60);
        if ($profile['is_datacenter']) $rep = max($rep, 45);
        if ($profile['is_vpn'])        $rep = max($rep, 35);
        $profile['reputation_score'] = min(100, $rep);

        $profile['signals']  = array_values(array_unique($signals));
        $profile['evidence'] = $evidence;
        return $profile;
    }

    private function checkLocalThreatIntel(string $ip, string $asn): array
    {
        $res = ['is_malicious' => false, 'is_tor' => false, 'is_asn_blocked' => false, 'is_banned' => false, 'confidence' => 0, 'detail' => '', 'ban_reason' => ''];

        // Active ip_bans check
        try {
            $st = $this->db->prepare("SELECT reason FROM ip_bans WHERE ip=? AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP) LIMIT 1");
            $st->execute([$ip]);
            $ban = $st->fetchColumn();
            if ($ban !== false) {
                $res['is_banned']  = true;
                $res['ban_reason'] = (string)$ban ?: 'Active IP Ban';
            }
        } catch (Throwable $e) {}

        // fraud_threat_intel lookup (exact IP, tor_exit, malicious_ip, ASN)
        try {
            $vals = [$ip];
            $sql  = "SELECT indicator_type, indicator_value, category, confidence, source FROM fraud_threat_intel
                     WHERE status='active' AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)
                       AND ((indicator_type IN ('ip','malicious_ip','tor_exit') AND indicator_value = ?)";
            if ($asn !== '') {
                $sql .= " OR (indicator_type = 'asn' AND indicator_value = ?)";
                $vals[] = strtoupper($asn);
            }
            $sql .= ") LIMIT 10";
            $st = $this->db->prepare($sql);
            $st->execute($vals);
            foreach ($st->fetchAll() as $row) {
                $t = (string)$row['indicator_type'];
                $conf = (int)$row['confidence'];
                $src  = (string)$row['source'];
                if ($t === 'tor_exit' || $row['category'] === 'tor') {
                    $res['is_tor'] = true;
                    $res['detail'] = "Tor exit node ({$src})";
                } elseif ($t === 'asn') {
                    $res['is_asn_blocked'] = true;
                    $res['confidence']     = max($res['confidence'], $conf);
                    $res['detail']         = "Threat ASN {$row['indicator_value']} ({$src})";
                } else {
                    $res['is_malicious'] = true;
                    $res['confidence']   = max($res['confidence'], $conf);
                    $res['detail']       = "Threat Intel {$row['category']} ({$src})";
                }
            }
        } catch (Throwable $e) {}

        return $res;
    }

    private function inspectProxyHeaders(array $headers, string $ip): array
    {
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower(str_replace('_', '-', (string)$k))] = trim((string)$v);
        }

        // SOCKS / explicit proxy headers (inspect all so a generic Proxy-Connection doesn't mask a SOCKS Via header)
        $explicitProxyHeaders = ['http-x-proxy-id', 'x-proxy-id', 'http-proxy-connection', 'proxy-connection', 'http-via', 'via', 'http-forwarded', 'forwarded', 'http-client-ip', 'http-x-coming-from', 'http-x-bluecoat-via'];
        $matchedHeaders = [];
        $hasSocks = false;
        $hasAnon  = false;
        foreach ($explicitProxyHeaders as $pk) {
            if (!empty($h[$pk])) {
                $val = strtolower($h[$pk]);
                if (str_contains($val, 'socks')) $hasSocks = true;
                if (str_contains($val, 'anonymous') || str_contains($val, 'squid') || str_contains($val, 'privoxy')) $hasAnon = true;
                $matchedHeaders[] = "{$pk}: " . substr($h[$pk], 0, 80);
            }
        }
        if (!empty($matchedHeaders)) {
            $ptype = $hasSocks ? 'socks' : ($hasAnon ? 'anonymous_http' : 'http_transparent');
            return [
                'detected'   => true,
                'proxy_type' => $ptype,
                'signal'     => $hasSocks ? 'socks_proxy_detected' : 'proxy_detected',
                'detail'     => implode('; ', array_slice($matchedHeaders, 0, 3)),
            ];
        }

        // Multi-hop X-Forwarded-For with multiple distinct public IPs
        $xff = $h['http-x-forwarded-for'] ?? $h['x-forwarded-for'] ?? '';
        if ($xff !== '' && str_contains($xff, ',')) {
            $parts = array_values(array_filter(array_map('trim', explode(',', $xff))));
            $pubIps = [];
            foreach ($parts as $p) {
                if (filter_var($p, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    $pubIps[$p] = true;
                }
            }
            // Allow 1 hop for Cloudflare/CDN; >= 3 distinct public IPs strongly indicates proxy chaining
            if (count($pubIps) >= 3) {
                return [
                    'detected'   => true,
                    'proxy_type' => 'chained_http_proxy',
                    'signal'     => 'proxy_detected',
                    'detail'     => 'Multi-hop public X-Forwarded-For chain (' . count($pubIps) . ' hops)',
                ];
            }
        }

        return ['detected' => false, 'proxy_type' => null, 'signal' => '', 'detail' => ''];
    }

    private function checkGeoConsistency(array $headers, string $geoCountry): array
    {
        if ($geoCountry === '') return ['inconsistent' => false, 'detail' => ''];
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower(str_replace('_', '-', (string)$k))] = trim((string)$v);
        }
        $cfCountry = strtoupper($h['http-cf-ipcountry'] ?? $h['cf-ipcountry'] ?? '');
        if ($cfCountry !== '' && $cfCountry !== 'XX' && $cfCountry !== 'T1' && $cfCountry !== strtoupper($geoCountry)) {
            return [
                'inconsistent' => true,
                'detail'       => "CF-IPCountry ({$cfCountry}) != GeoIP ({$geoCountry})",
            ];
        }
        // Tor country code reported directly by Cloudflare
        if ($cfCountry === 'T1') {
            return [
                'inconsistent' => true,
                'detail'       => 'Cloudflare Tor network country marker (T1)',
            ];
        }
        return ['inconsistent' => false, 'detail' => ''];
    }

    /**
     * External provider lookup ONLY when API keys are configured and cache missed.
     * Strict 1.2s timeout — never stalls clicks if provider is slow/down.
     */
    private function enrichFromExternalProviders(string $ip): ?array
    {
        if (!function_exists('setting') || !function_exists('curl_init')) return null;

        // 1. ProxyCheck.io (fast, accurate residential proxy + VPN + ASN)
        $pcKey = trim((string)setting('proxycheck_key', ''));
        if ($pcKey !== '') {
            $resp = $this->httpGetJson("https://proxycheck.io/v2/{$ip}?key=" . urlencode($pcKey) . "&vpn=1&asn=1&risk=1");
            if (is_array($resp) && ($resp['status'] ?? '') === 'ok' && isset($resp[$ip]) && is_array($resp[$ip])) {
                $d = $resp[$ip];
                $isP = ($d['proxy'] ?? 'no') === 'yes';
                $type = strtolower((string)($d['type'] ?? ''));
                return [
                    'provider'         => 'proxycheck',
                    'country'          => strtoupper((string)($d['isocode'] ?? '')),
                    'asn'              => strtoupper((string)($d['asn'] ?? '')),
                    'isp'              => (string)($d['provider'] ?? ''),
                    'is_vpn'           => $type === 'vpn',
                    'is_proxy'         => $isP && $type !== 'vpn',
                    'proxy_type'       => $type ?: null,
                    'is_tor'           => $type === 'tor',
                    'is_datacenter'    => in_array($type, ['hosting', 'datacenter'], true),
                    'is_malicious'     => ((int)($d['risk'] ?? 0)) >= 80,
                    'reputation_score' => (int)($d['risk'] ?? 0),
                    'abuse_reports'    => 0,
                    'summary'          => "ProxyCheck risk=" . (int)($d['risk'] ?? 0) . " type=" . ($type ?: 'clean'),
                ];
            }
        }

        // 2. IPQualityScore (IPQS)
        $ipqsKey = trim((string)setting('ipqs_key', ''));
        if ($ipqsKey !== '') {
            $resp = $this->httpGetJson("https://ipqualityscore.com/api/json/ip/" . urlencode($ipqsKey) . "/{$ip}?strictness=1&fast=true");
            if (is_array($resp) && !empty($resp['success'])) {
                $score = (int)($resp['fraud_score'] ?? 0);
                return [
                    'provider'         => 'ipqs',
                    'country'          => strtoupper((string)($resp['country_code'] ?? '')),
                    'asn'              => !empty($resp['ASN']) ? ('AS' . $resp['ASN']) : '',
                    'isp'              => (string)($resp['ISP'] ?? ''),
                    'is_vpn'           => !empty($resp['vpn']) || !empty($resp['active_vpn']),
                    'is_proxy'         => !empty($resp['proxy']),
                    'proxy_type'       => !empty($resp['proxy']) ? 'ipqs_proxy' : null,
                    'is_tor'           => !empty($resp['tor']) || !empty($resp['active_tor']),
                    'is_datacenter'    => !empty($resp['host']) && str_contains(strtolower((string)($resp['ISP'] ?? '')), 'host'),
                    'is_malicious'     => !empty($resp['recent_abuse']) || $score >= 85,
                    'reputation_score' => $score,
                    'abuse_reports'    => !empty($resp['recent_abuse']) ? 1 : 0,
                    'summary'          => "IPQS score={$score}",
                ];
            }
        }

        // 3. AbuseIPDB (optional, for known malicious IP & abuse history)
        $abuseKey = trim((string)setting('abuseipdb_key', ''));
        if ($abuseKey !== '') {
            $resp = $this->httpGetJson("https://api.abuseipdb.com/api/v2/check?ipAddress=" . urlencode($ip) . "&maxAgeInDays=90", [
                'Key: ' . $abuseKey,
                'Accept: application/json',
            ]);
            if (is_array($resp) && isset($resp['data']) && is_array($resp['data'])) {
                $d = $resp['data'];
                $conf = (int)($d['abuseConfidenceScore'] ?? 0);
                $usage = strtolower((string)($d['usageType'] ?? ''));
                return [
                    'provider'         => 'abuseipdb',
                    'country'          => strtoupper((string)($d['countryCode'] ?? '')),
                    'asn'              => '',
                    'isp'              => (string)($d['isp'] ?? ''),
                    'is_vpn'           => false,
                    'is_proxy'         => false,
                    'proxy_type'       => null,
                    'is_tor'           => !empty($d['isTor']),
                    'is_datacenter'    => str_contains($usage, 'data center') || str_contains($usage, 'hosting'),
                    'is_malicious'     => $conf >= 60,
                    'reputation_score' => $conf,
                    'abuse_reports'    => (int)($d['totalReports'] ?? 0),
                    'summary'          => "AbuseIPDB conf={$conf}% reports=" . (int)($d['totalReports'] ?? 0),
                ];
            }
        }

        return null;
    }

    private function httpGetJson(string $url, array $headers = []): ?array
    {
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS     => 1200,
                CURLOPT_CONNECTTIMEOUT_MS => 600,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_USERAGENT      => 'eliteali.com-FraudEngine/2.0',
            ]);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($raw && $code >= 200 && $code < 300) {
                $dec = json_decode((string)$raw, true);
                return is_array($dec) ? $dec : null;
            }
        } catch (Throwable $e) {}
        return null;
    }

    private function loadCached(string $ip): ?array
    {
        $mem = FraudCache::get('ipintel:' . $ip);
        if (is_array($mem)) return $mem;

        try {
            $st = $this->db->prepare("SELECT * FROM fraud_ip_intelligence_cache WHERE ip=? AND expires_at > CURRENT_TIMESTAMP LIMIT 1");
            $st->execute([$ip]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $raw = !empty($row['raw_json']) ? json_decode((string)$row['raw_json'], true) : [];
                $profile = [
                    'ip'               => $row['ip'],
                    'country'          => $row['country'],
                    'asn'              => $row['asn'],
                    'asn_org'          => $row['asn_org'],
                    'isp'              => $row['isp'],
                    'is_proxy'         => (bool)$row['is_proxy'],
                    'proxy_type'       => $row['proxy_type'],
                    'is_vpn'           => (bool)$row['is_vpn'],
                    'is_tor'           => (bool)$row['is_tor'],
                    'is_datacenter'    => (bool)$row['is_datacenter'],
                    'is_malicious'     => (bool)$row['is_malicious'],
                    'reputation_score' => (int)$row['reputation_score'],
                    'abuse_reports'    => (int)$row['abuse_reports'],
                    'provider'         => $row['provider'],
                    'signals'          => is_array($raw['signals'] ?? null) ? $raw['signals'] : [],
                    'evidence'         => is_array($raw['evidence'] ?? null) ? $raw['evidence'] : [],
                ];
                FraudCache::set('ipintel:' . $ip, $profile, 1800);
                return $profile;
            }
        } catch (Throwable $e) {}
        return null;
    }

    private function saveCached(string $ip, array $p): void
    {
        $ttl = 21600; // 6 hours
        FraudCache::set('ipintel:' . $ip, $p, 1800);
        try {
            $exp = date('Y-m-d H:i:s', time() + $ttl);
            $rawJson = json_encode(['signals' => $p['signals'] ?? [], 'evidence' => $p['evidence'] ?? []], JSON_UNESCAPED_SLASHES);
            $isSqlite = ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
            $sql = $isSqlite
                ? "INSERT OR REPLACE INTO fraud_ip_intelligence_cache (ip, country, asn, asn_org, isp, is_proxy, proxy_type, is_vpn, is_tor, is_datacenter, is_malicious, reputation_score, abuse_reports, provider, raw_json, expires_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)"
                : "INSERT INTO fraud_ip_intelligence_cache (ip, country, asn, asn_org, isp, is_proxy, proxy_type, is_vpn, is_tor, is_datacenter, is_malicious, reputation_score, abuse_reports, provider, raw_json, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE country=VALUES(country), asn=VALUES(asn), asn_org=VALUES(asn_org), isp=VALUES(isp), is_proxy=VALUES(is_proxy), proxy_type=VALUES(proxy_type), is_vpn=VALUES(is_vpn), is_tor=VALUES(is_tor), is_datacenter=VALUES(is_datacenter), is_malicious=VALUES(is_malicious), reputation_score=VALUES(reputation_score), abuse_reports=VALUES(abuse_reports), provider=VALUES(provider), raw_json=VALUES(raw_json), expires_at=VALUES(expires_at)";
            $this->db->prepare($sql)->execute([
                $ip,
                $p['country'] ?? null,
                $p['asn'] ?? null,
                $p['asn_org'] ?? null,
                $p['isp'] ?? null,
                !empty($p['is_proxy']) ? 1 : 0,
                $p['proxy_type'] ?? null,
                !empty($p['is_vpn']) ? 1 : 0,
                !empty($p['is_tor']) ? 1 : 0,
                !empty($p['is_datacenter']) ? 1 : 0,
                !empty($p['is_malicious']) ? 1 : 0,
                (int)($p['reputation_score'] ?? 0),
                (int)($p['abuse_reports'] ?? 0),
                $p['provider'] ?? 'local',
                $rawJson,
                $exp,
            ]);
        } catch (Throwable $e) {}
    }

    private function emptyProfile(string $ip, array $geoHint, string $provider): array
    {
        return [
            'ip'               => $ip,
            'country'          => !empty($geoHint['country']) ? strtoupper((string)$geoHint['country']) : null,
            'asn'              => !empty($geoHint['asn']) ? strtoupper((string)$geoHint['asn']) : null,
            'asn_org'          => $geoHint['asn_org'] ?? null,
            'isp'              => $geoHint['isp'] ?? null,
            'is_proxy'         => false,
            'proxy_type'       => null,
            'is_vpn'           => false,
            'is_tor'           => false,
            'is_datacenter'    => false,
            'is_malicious'     => false,
            'reputation_score' => 0,
            'abuse_reports'    => 0,
            'provider'         => $provider,
            'signals'          => [],
            'evidence'         => [],
        ];
    }
}
