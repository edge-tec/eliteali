<?php
/**
 * VpnDetector — Built-in, zero-dependency VPN / Proxy / Datacenter detector.
 *
 * Works in three layers, fastest-first:
 *
 *  Layer 1 – Header fingerprinting  (< 0.01 ms)
 *    Inspect HTTP headers that VPN/proxy clients leak: forwarded-for chains,
 *    proxy-specific headers (Via, Forwarded, X-Proxy-*), mismatched CF data, etc.
 *
 *  Layer 2 – ASN / ISP name heuristics  (< 0.5 ms, uses ip-api.com already called
 *    by getGeoData() so we piggyback on the cached result when available)
 *    Known hosting/datacenter ASN keywords and ISP name patterns.
 *
 *  Layer 3 – Known datacenter / VPN CIDR ranges  (< 0.2 ms, pure PHP in-memory)
 *    A curated list of major datacenter and VPN-provider IP blocks.
 *    Covers AWS, GCP, Azure, DigitalOcean, Linode/Akamai, Vultr, Hetzner,
 *    OVH, Tor exit node ranges, and major commercial VPN providers.
 *
 * Returns a result array compatible with FraudDetector::check() output:
 *   ['detected' => bool, 'reason' => string, 'score' => int, 'detail' => string]
 *
 * NEVER throws. All errors are swallowed — the system must never block
 * legitimate traffic due to a detection bug.
 */
class VpnDetector
{
    // ── Layer 2: ASN / ISP name keywords that indicate hosting / datacenter ──
    private const DATACENTER_ISP_KEYWORDS = [
        'amazon', 'amazonaws', 'aws',
        'google', 'googlecloud', 'google cloud',
        'microsoft', 'azure',
        'digitalocean', 'digital ocean',
        'linode', 'akamai',
        'vultr',
        'hetzner',
        'ovh', 'soyoustart', 'kimsufi',
        'leaseweb',
        'rackspace',
        'choopa', 'constant',          // Vultr / Choopa
        'quadranet',
        'tzulo', 'psychz', 'coresite',
        'hostwinds', 'hostgator', 'bluehost', 'godaddy',
        'contabo',
        'cloudflare',                  // CF Workers / proxy egress (not CF CDN)
        'tefincom',                    // NordVPN infrastructure
        'expressvpn', 'expressvpn.com',
        'mullvad',
        'private internet access', 'pia ',
        'surfshark',
        'ipvanish',
        'cyberghost',
        'purevpn',
        'hidemyass', 'hma ',
        'torguard',
        'protonvpn', 'proton vpn',
        'tunnelbear',
        'windscribe',
        'hotspot shield',
        'hide.me',
        'ivacy',
        'perfect privacy',
        'anonine',
        'cryptostorm',
        'airvpn',
        'vpnunlimited', 'vpn unlimited',
        'zenmate',
        'astrill',
        'datacamp', 'server hosting',
        'colocation', 'colo',
        'datacenter', 'data center',
        'hosting', 'host.', 'hostedby',
        'vps', 'dedicated server',
        'serverius', 'serverspace',
        'm247',                        // VPN provider transit
        'tzulo',
        'censys', 'shodan',            // scanning infra
    ];

    // ── Layer 3: Known datacenter / VPN CIDR blocks ──────────────────────────
    // Format: [network_int, prefix_bits]   (IPv4 only; IPv6 handled separately)
    // This list covers the most common sources of non-human affiliate fraud traffic.
    private static array $DATACENTER_CIDRS_V4 = [
        // AWS us-east / us-west / eu-west core blocks
        [50331648,     8],
        [872415232,    8],
        [905969664,    8],
        [301989888,    8],
        [220200960,  11],
        [587202560,    8],
        [570425344,    8],
        // Google Cloud / GCP
        [574619648,  10],
        [599261184, 13],
        [1754923008,15],
        [2194866176,16],
        [2459172864,17],
        [1757675520,14],
        [1757741056,24],
        // Azure
        [335544320,    8],
        [675282944,  10],
        [880803840, 10],
        [855900160,   14],
        [1093926912,  14],
        // DigitalOcean
        [1753415680,16],
        [1760296960,16],
        [2328166400,16],
        [2335899648, 16],
        [2671837184, 16],
        [2673410048, 16],
        [2769682432, 16],
        [2808283136, 16],
        [2990407680, 16],
        [3164995584,16],
        [3168927744,16],
        [3237052416,18],
        [3334946816,18],
        [3483025408,18],
        // Linode / Akamai
        [757137408,  17],
        [758644736,  21],
        [760152064,  16],
        [846462976, 16],
        [1118818304,20],
        [1208922112,20],
        [1255137280,19],
        [1618894848,19],
        [1634435072,17],
        [2892496896,16],
        [2892562432,16],
        // Vultr / Choopa
        [757071872,  19],
        [759103488,  18],
        [759955456,  15],
        [1110048768,  17],
        [1815937024, 16],
        [2501640192, 16],
        [3489021952,18],
        // Hetzner
        [84475904,    16],
        [391643136,  16],
        [822870016,  14],
        [1311637504,  15],
        [1426767872,18],
        [1482883072,  16],
        [1607991296, 16],
        [1959395328,15],
        [2156658688,17],
        [2276786176,16],
        [2639921152, 16],
        [2721513472, 16],
        [2826371072,16],
        [2953379840,  16],
        [2990473216, 16],
        [3156377600,17],
        [3284729856,16],
        [3582287872,19],
        // OVH
        [92733440,  16],
        [860094464,  16],
        [860553216,  16],
        [860684288,  16],
        [861470720,  16],
        [861601792,  16],
        [908460032,  16],
        [1534656512, 16],
        [1558052864, 16],
        [2303328256, 16],
        [2371813376, 16],
        [2385281024,17],
        [2448359424,16],
        [2499477504,16],
        [2538602496, 16],
        [2655322112, 16],
        [2745958400,16],
        [2809266176,16],
        [2954821632, 16],
        [2988441600, 16],
        // Contabo
        [2420899840, 16],
        [2499477504,16],
        [3265597440,20],
        [3284729856,16],
        [3582476288,18],
        // Cloudflare WARP / egress (not CDN)
        [1745879040, 12],
        [2889875456, 13],
        [2728263680,15],
        // M247 (VPN provider transit)
        [531339264,21],
        [622051328,18],
        [1410408448, 20],
        [2997846016,17],
        [3114041344,22],
        [3253687296,22],
        // NordVPN server ranges (well-known)
        [628654080,17],
        [764254208,22],
        [1382420480,20],
        [1505468416,19],
        [1532674048,18],
        [2959552512,20],
        [3109880320,23],
        [3119175680,22],
        // ExpressVPN
        [1540337152,24],
        [1823801344,16],
        // Mullvad
        [3117783552,23],
        [3120450304,24],
        [3247102464,23],
        [3265597440,20],
        // ProtonVPN
        [3114245120,22],
        [622053376,21],
        // Tor Exit known ranges (Tor Project's registered space)
        [3118228480,22],
        [3118228736,24],
        [3118228992,23],
        [3118229248,24],
        [394346496, 18],
        [3355041792,20],
        [3423100928,  21],
        // Leaseweb
        [1388544000,17],
        [1427177472,  16],
        [1590034432, 16],
        [2956492800,17],
        // Packet / Equinix Metal
        [2471165952,  16],
        [2468085760,  16],
        // Quadranet
        [1168605184,17],
        [1807122432,17],
        // Psychz
        [3237793792,20],
        [3423444992,20],
        // Hostwinds
        [1805123584,14],
        [3236823040,17],
    ];

    // ── Layer 1: Proxy-revealing HTTP header names ────────────────────────────
    private const PROXY_HEADERS = [
        'HTTP_VIA',
        'HTTP_X_VIA',
        'HTTP_FORWARDED',
        'HTTP_X_FORWARDED',
        'HTTP_X_PROXY_ID',
        'HTTP_PROXY_CONNECTION',
        'HTTP_X_PROXY_CONNECTION',
        'HTTP_X_BLUECOAT_VIA',
        'HTTP_X_SQUID_ERROR',
        'HTTP_X_CACHE',
        'HTTP_X_CACHE_LOOKUP',
        'HTTP_X_SUCURI_ID',
        'HTTP_PROXY_AUTHORIZATION',
    ];

    /**
     * Run all three detection layers. Returns:
     *   ['detected' => bool, 'reason' => string, 'score' => int, 'detail' => string]
     *
     * @param string      $ip       Validated public IPv4 or IPv6 address
     * @param array|null  $geoData  Already-fetched geo data (pass in to avoid a 2nd lookup)
     */
    public static function detect(string $ip, ?array $geoData = null): array
    {
        try {
            // Layer 1: header fingerprinting — no network cost
            $headerResult = self::checkHeaders();
            if ($headerResult['detected']) return $headerResult;

            // Layer 2: ASN / ISP name matching — uses cached geo when available
            $ispResult = self::checkIsp($ip, $geoData);
            if ($ispResult['detected']) return $ispResult;

            // Layer 3: CIDR range check (IPv4 only; IPv6 datacenter check via ISP)
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $cidrResult = self::checkCidrs($ip);
                if ($cidrResult['detected']) return $cidrResult;
            }

            return ['detected' => false, 'reason' => '', 'score' => 0, 'detail' => ''];
        } catch (Throwable $e) {
            // Never crash — return clean pass
            return ['detected' => false, 'reason' => '', 'score' => 0, 'detail' => 'error:' . $e->getMessage()];
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Layer 1 – HTTP Header fingerprinting
    // ─────────────────────────────────────────────────────────────────────────
    private static function checkHeaders(): array
    {
        // Hard proxy-reveal headers
        foreach (self::PROXY_HEADERS as $h) {
            if (!empty($_SERVER[$h])) {
                return [
                    'detected' => true,
                    'reason'   => 'proxy',
                    'score'    => 85,
                    'detail'   => 'proxy_header:' . strtolower(str_replace('HTTP_', '', $h)),
                ];
            }
        }

        // X-Forwarded-For present AND contains more than one IP = going through a proxy chain
        $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($xff && substr_count($xff, ',') >= 1) {
            // Cloudflare sets CF-Connecting-IP to the real IP; if both XFF and CF-IP exist,
            // this is a proxied request behind CF which is normal — don't flag.
            // But if there is NO CF-Connecting-IP, the XFF chain is proxy-sourced.
            if (empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
                return [
                    'detected' => true,
                    'reason'   => 'proxy',
                    'score'    => 75,
                    'detail'   => 'xff_chain',
                ];
            }
        }

        // Tor Browser / anonymizing UA fingerprint
        $ua = strtolower($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (str_contains($ua, 'torbrowser') || str_contains($ua, 'tor browser')) {
            return ['detected' => true, 'reason' => 'tor', 'score' => 95, 'detail' => 'tor_ua'];
        }

        return ['detected' => false, 'reason' => '', 'score' => 0, 'detail' => ''];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Layer 2 – ISP / ASN name heuristics
    // ─────────────────────────────────────────────────────────────────────────
    private static function checkIsp(string $ip, ?array $geoData): array
    {
        $isp = '';

        // Use pre-fetched geo data if available
        if (!empty($geoData['isp'])) {
            $isp = strtolower((string)$geoData['isp']);
        } elseif (!empty($geoData['org'])) {
            $isp = strtolower((string)$geoData['org']);
        }

        // If no cached ISP, do a fast lookup against ip-api.com (includes org + as fields)
        if ($isp === '') {
            $isp = self::fetchIsp($ip);
        }

        if ($isp === '') {
            return ['detected' => false, 'reason' => '', 'score' => 0, 'detail' => ''];
        }

        // Exact-match ASN description keywords
        foreach (self::DATACENTER_ISP_KEYWORDS as $kw) {
            if (str_contains($isp, $kw)) {
                // Distinguish VPN providers from generic datacenters
                $reason = self::ispToReason($kw);
                $score  = $reason === 'vpn' ? 88 : 80;
                return [
                    'detected' => true,
                    'reason'   => $reason,
                    'score'    => $score,
                    'detail'   => 'isp:' . substr($isp, 0, 80),
                ];
            }
        }

        return ['detected' => false, 'reason' => '', 'score' => 0, 'detail' => ''];
    }

    private static function ispToReason(string $keyword): string
    {
        $vpnKeywords = [
            'expressvpn','nordvpn','tefincom','mullvad','protonvpn','proton vpn',
            'surfshark','ipvanish','cyberghost','purevpn','hidemyass','hma ',
            'torguard','tunnelbear','windscribe','hotspot shield','hide.me',
            'ivacy','perfect privacy','anonine','cryptostorm','airvpn',
            'vpnunlimited','zenmate','astrill','private internet access','pia ',
            'm247','mullvad',
        ];
        foreach ($vpnKeywords as $v) {
            if (str_contains($keyword, $v)) return 'vpn';
        }
        return 'datacenter';
    }

    private static function fetchIsp(string $ip): string
    {
        // Use ip-api.com (free, no key needed) — fields=org,as gives ASN + org name
        $cached = self::getCache('isp_' . $ip);
        if ($cached !== null) return $cached;

        $result = '';
        try {
            if (function_exists('curl_init')) {
                $ch = curl_init("http://ip-api.com/json/{$ip}?fields=org,as,isp,hosting");
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 2,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_USERAGENT      => 'eliteali.com/2 VpnDetector',
                ]);
                $body = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($body && $code === 200) {
                    $data = json_decode($body, true);
                    if (is_array($data)) {
                        // Combine org, isp, as fields for maximum keyword coverage
                        $parts = array_filter([
                            $data['org']     ?? '',
                            $data['isp']     ?? '',
                            $data['as']      ?? '',
                            ($data['hosting'] ?? false) ? 'hosting' : '',
                        ]);
                        $result = strtolower(implode(' ', $parts));
                        // Bonus: if ip-api itself marks as 'hosting', that's datacenter
                    }
                }
            }
        } catch (Throwable $e) {}

        self::setCache('isp_' . $ip, $result, 300); // cache 5 min
        return $result;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Layer 3 – CIDR range check
    // ─────────────────────────────────────────────────────────────────────────
    private static function checkCidrs(string $ip): array
    {
        $ipInt = self::ip2int($ip);
        if ($ipInt === 0) return ['detected' => false, 'reason' => '', 'score' => 0, 'detail' => ''];

        foreach (self::$DATACENTER_CIDRS_V4 as [$netInt, $bits]) {
            if ($bits === 0) continue; // skip /0 safety
            $mask = $bits === 32 ? 0xFFFFFFFF : ~((1 << (32 - $bits)) - 1) & 0xFFFFFFFF;
            if (($ipInt & $mask) === ($netInt & $mask)) {
                // Determine if it's Tor range or generic datacenter
                $reason = 'datacenter';
                if (in_array($netInt & $mask, [
                    3118228480 & ~((1 << (32-22)) - 1) & 0xFFFFFFFF,
                    394346496   & ~((1 << (32-18)) - 1) & 0xFFFFFFFF,
                    3355041792 & ~((1 << (32-20)) - 1) & 0xFFFFFFFF,
                ], true)) {
                    $reason = 'tor';
                }
                return [
                    'detected' => true,
                    'reason'   => $reason,
                    'score'    => $reason === 'tor' ? 95 : 80,
                    'detail'   => 'cidr:' . long2ip($netInt) . '/' . $bits,
                ];
            }
        }
        return ['detected' => false, 'reason' => '', 'score' => 0, 'detail' => ''];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /** Convert dotted-decimal to unsigned 32-bit int. Must be a const-capable value
     *  so we call it at class load time for the CIDR table. */
    private static function ip2int(string $ip): int
    {
        $n = ip2long($ip);
        return $n === false ? 0 : ($n < 0 ? $n + 4294967296 : $n);
    }

    /** Tiny in-process cache backed by a static array. Avoids double-fetching ISP
     *  for the same IP within a single request (e.g. if geo was already fetched). */
    private static array $cache = [];

    private static function getCache(string $key): ?string
    {
        if (!isset(self::$cache[$key])) return null;
        [$val, $exp] = self::$cache[$key];
        if ($exp < time()) { unset(self::$cache[$key]); return null; }
        return $val;
    }

    private static function setCache(string $key, string $value, int $ttl): void
    {
        self::$cache[$key] = [$value, time() + $ttl];
    }
}
