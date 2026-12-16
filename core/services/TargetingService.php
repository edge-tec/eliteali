<?php
/**
 * Enterprise Offer Targeting & Dayparting Engine.
 * Evaluates GEO, Device, OS, Browser, Language (include/exclude), ISP/Carrier/ASN,
 * Start/End dates, and Timezone/DST-safe Weekday + Multi-Window Dayparting.
 */
class TargetingService {

    /**
     * Parse HTTP Accept-Language header into ordered primary language codes (e.g. ['en', 'fr']).
     */
    public static function parseAcceptLanguage(?string $header): array {
        if (!$header) return [];
        $langs = [];
        foreach (explode(',', $header) as $part) {
            $piece = trim(explode(';', $part)[0]);
            if ($piece === '' || $piece === '*') continue;
            $primary = strtolower(explode('-', str_replace('_', '-', $piece))[0]);
            if ($primary !== '' && !in_array($primary, $langs, true)) {
                $langs[] = $primary;
            }
        }
        return $langs;
    }

    /**
     * Normalize a comma-separated targeting list to lowercase trimmed items.
     */
    private static function parseList(?string $csv): array {
        if ($csv === null || trim($csv) === '') return [];
        $out = [];
        foreach (explode(',', $csv) as $item) {
            $t = strtolower(trim($item));
            if ($t !== '') $out[] = $t;
        }
        return $out;
    }

    /**
     * Evaluate all targeting and scheduling rules for an offer against a visitor context.
     *
     * $visitor keys:
     *  - country (e.g. 'US')
     *  - device  (e.g. 'mobile', 'desktop', 'tablet')
     *  - os      (e.g. 'iOS', 'Android', 'Windows', 'macOS', 'Linux')
     *  - browser (e.g. 'Chrome', 'Safari', 'Firefox', 'Edge', 'Opera')
     *  - accept_language (e.g. 'en-US,en;q=0.9') OR languages (array)
     *  - isp     (e.g. 'Verizon Wireless', 'AS7922 Comcast')
     *  - asn     (optional e.g. 'AS7922')
     *
     * Returns ['eligible' => bool, 'reason' => ?string, 'checks' => array]
     */
    public static function evaluate(array $offer, array $visitor, ?DateTimeInterface $now = null): array {
        $checks = [];

        // 1. GEO targeting
        $geoList = self::parseList($offer['geo_targets'] ?? null);
        if (!empty($geoList) && !in_array('all', $geoList, true)) {
            $vCountry = strtolower(trim((string)($visitor['country'] ?? '')));
            if ($vCountry === '' || !in_array($vCountry, $geoList, true)) {
                return ['eligible' => false, 'reason' => 'geo_mismatch', 'checks' => ['geo' => false]];
            }
        }
        $checks['geo'] = true;

        // 2. Device targeting
        $devList = self::parseList($offer['device_targets'] ?? null);
        if (!empty($devList) && !in_array('all', $devList, true)) {
            $vDev = strtolower(trim((string)($visitor['device'] ?? '')));
            if ($vDev === '' || !in_array($vDev, $devList, true)) {
                return ['eligible' => false, 'reason' => 'device_mismatch', 'checks' => array_merge($checks, ['device' => false])];
            }
        }
        $checks['device'] = true;

        // 3. OS targeting
        $osList = self::parseList($offer['os_targets'] ?? null);
        if (!empty($osList) && !in_array('all', $osList, true)) {
            $vOs = strtolower(trim((string)($visitor['os'] ?? '')));
            if ($vOs === '' || !in_array($vOs, $osList, true)) {
                return ['eligible' => false, 'reason' => 'os_mismatch', 'checks' => array_merge($checks, ['os' => false])];
            }
        }
        $checks['os'] = true;

        // 4. Browser targeting
        $browserList = self::parseList($offer['browser_targets'] ?? null);
        if (!empty($browserList) && !in_array('all', $browserList, true)) {
            $vBrowser = strtolower(trim((string)($visitor['browser'] ?? '')));
            if ($vBrowser === '' || !in_array($vBrowser, $browserList, true)) {
                return ['eligible' => false, 'reason' => 'browser_mismatch', 'checks' => array_merge($checks, ['browser' => false])];
            }
        }
        $checks['browser'] = true;

        // 5. Language targeting (include & exclude)
        $visitorLangs = !empty($visitor['languages']) && is_array($visitor['languages'])
            ? array_map('strtolower', $visitor['languages'])
            : self::parseAcceptLanguage($visitor['accept_language'] ?? ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null));

        $langExclude = self::parseList($offer['language_exclude'] ?? null);
        if (!empty($langExclude) && !empty($visitorLangs)) {
            // If visitor's primary preferred language is excluded, reject
            if (in_array($visitorLangs[0], $langExclude, true)) {
                return ['eligible' => false, 'reason' => 'language_excluded', 'checks' => array_merge($checks, ['language' => false])];
            }
        }

        $langInclude = self::parseList($offer['language_targets'] ?? null);
        if (!empty($langInclude) && !in_array('all', $langInclude, true)) {
            $matched = false;
            foreach ($visitorLangs as $vl) {
                if (in_array($vl, $langInclude, true)) { $matched = true; break; }
            }
            if (!$matched) {
                return ['eligible' => false, 'reason' => 'language_mismatch', 'checks' => array_merge($checks, ['language' => false])];
            }
        }
        $checks['language'] = true;

        // 6. ISP / Carrier / ASN targeting
        $ispList = self::parseList($offer['isp_targets'] ?? null);
        if (!empty($ispList) && !in_array('all', $ispList, true)) {
            $vIsp = strtolower(trim((string)($visitor['isp'] ?? '')));
            $vAsn = strtolower(trim((string)($visitor['asn'] ?? '')));
            $haystack = trim($vIsp . ' ' . $vAsn);
            $matched = false;
            foreach ($ispList as $targetIsp) {
                if ($haystack !== '' && str_contains($haystack, $targetIsp)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return ['eligible' => false, 'reason' => 'isp_mismatch', 'checks' => array_merge($checks, ['isp' => false])];
            }
        }
        $checks['isp'] = true;

        // 7. Offer Scheduling & Dayparting (DST-safe)
        $sched = self::evaluateSchedule($offer, $now);
        if (!$sched['eligible']) {
            return ['eligible' => false, 'reason' => $sched['reason'], 'checks' => array_merge($checks, ['schedule' => false])];
        }
        $checks['schedule'] = true;

        return ['eligible' => true, 'reason' => null, 'checks' => $checks];
    }

    /**
     * Evaluate offer start/end date, manual override, and weekday/time-window dayparting
     * in the offer's configured timezone (handles DST transitions accurately).
     */
    public static function evaluateSchedule(array $offer, ?DateTimeInterface $now = null): array {
        $override = (string)($offer['schedule_override'] ?? 'auto');
        if ($override === 'force_on') {
            return ['eligible' => true, 'reason' => null];
        }
        if ($override === 'force_off') {
            return ['eligible' => false, 'reason' => 'schedule_forced_off'];
        }

        $tzName = trim((string)($offer['schedule_timezone'] ?? 'UTC')) ?: 'UTC';
        try {
            $tz = new DateTimeZone($tzName);
        } catch (Exception $e) {
            $tz = new DateTimeZone('UTC');
        }

        $nowLocal = $now !== null
            ? (new DateTimeImmutable('@' . $now->getTimestamp()))->setTimezone($tz)
            : new DateTimeImmutable('now', $tz);

        // Start date check
        if (!empty($offer['schedule_start_at'])) {
            try {
                $startDt = new DateTimeImmutable((string)$offer['schedule_start_at'], $tz);
                if ($nowLocal < $startDt) {
                    return ['eligible' => false, 'reason' => 'schedule_not_started'];
                }
            } catch (Exception $e) {}
        }

        // End date check
        if (!empty($offer['schedule_end_at'])) {
            try {
                $endDt = new DateTimeImmutable((string)$offer['schedule_end_at'], $tz);
                if ($nowLocal > $endDt) {
                    return ['eligible' => false, 'reason' => 'schedule_expired'];
                }
            } catch (Exception $e) {}
        }

        // Dayparting windows check
        $rawDp = $offer['dayparting_json'] ?? null;
        if (!empty($rawDp)) {
            $windows = is_array($rawDp) ? $rawDp : json_decode((string)$rawDp, true);
            if (is_array($windows) && !empty($windows)) {
                $currentDow  = (int)$nowLocal->format('N'); // 1 (Mon) .. 7 (Sun)
                $currentTime = $nowLocal->format('H:i');

                $inAnyWindow = false;
                foreach ($windows as $win) {
                    $days  = array_map('intval', (array)($win['days'] ?? []));
                    $start = trim((string)($win['start'] ?? '00:00'));
                    $end   = trim((string)($win['end'] ?? '23:59'));

                    if (!empty($days) && !in_array($currentDow, $days, true)) {
                        continue;
                    }
                    if ($start <= $end) {
                        // Standard same-day window (e.g. 09:00 - 18:00)
                        if ($currentTime >= $start && $currentTime <= $end) {
                            $inAnyWindow = true;
                            break;
                        }
                    } else {
                        // Overnight window (e.g. 22:00 - 02:00)
                        if ($currentTime >= $start || $currentTime <= $end) {
                            $inAnyWindow = true;
                            break;
                        }
                    }
                }
                if (!$inAnyWindow) {
                    return ['eligible' => false, 'reason' => 'outside_dayparting_window'];
                }
            }
        }

        return ['eligible' => true, 'reason' => null];
    }
}
