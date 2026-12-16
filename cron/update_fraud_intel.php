<?php
/**
 * Cron Worker: eliteali.com Fraud Threat Intelligence Sync & Data Retention Cleanup.
 *
 * Responsibilities:
 *  1. Sync live Tor Project exit node IP list into `fraud_threat_intel`
 *  2. Sync public malicious IP blocklist (FireHOL Level 1 / optional custom feed) into `fraud_threat_intel`
 *  3. Prune expired `fraud_ip_intelligence_cache` rows
 *  4. Prune expired temporary `ip_bans` rows
 *  5. Prune stale `fraud_visitor_velocity` rows (> 24h)
 *  6. Enforce configurable `fraud_events` retention policy (`fraud_event_retention_days`, default 90d)
 *
 * Recommended cron schedule (aaPanel):
 *   Every 6 hours:  0 0,6,12,18 * * * php /www/wwwroot/eliteali.com/cron/update_fraud_intel.php
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$lockFile = sys_get_temp_dir() . '/edgecash_cron_fraud_intel.lock';
$lockFp = @fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo "[" . date('c') . "] SKIPPED: Another update_fraud_intel.php process holds the lock.\n";
    exit(0);
}

/**
 * Fetch a plain-text IP feed over HTTPS with strict timeouts.
 */
function fetchThreatFeedLines(string $url, int $timeoutSec = 10): array
{
    $body = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => $timeoutSec,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_USERAGENT      => 'eliteali.com-FraudIntel/2.0',
        ]);
        $res = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (is_string($res) && $code >= 200 && $code < 300) {
            $body = $res;
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'timeout'    => $timeoutSec,
                'user_agent' => 'eliteali.com-FraudIntel/2.0',
            ],
        ]);
        $res = @file_get_contents($url, false, $ctx);
        if (is_string($res)) $body = $res;
    }

    if ($body === null || trim($body) === '') {
        return [];
    }
    return preg_split('/\r\n|\r|\n/', $body) ?: [];
}

/**
 * Replace active rows for a given source with freshly validated IP/CIDR indicators.
 */
function syncThreatFeed(PDO $db, string $source, string $indicatorType, string $category, int $confidence, array $rawLines, int $maxEntries = 10000): int
{
    $valid = [];
    foreach ($rawLines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || $line[0] === ';') continue;
        // Strip inline comments
        $parts = preg_split('/[\s;#]+/', $line);
        $token = trim((string)($parts[0] ?? ''));
        if ($token === '') continue;

        if ($indicatorType === 'cidr') {
            if (strpos($token, '/') !== false) {
                [$net, $mask] = explode('/', $token, 2);
                if (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ctype_digit($mask) && (int)$mask >= 8 && (int)$mask <= 32) {
                    $valid[$token] = true;
                }
            }
        } else {
            if (filter_var($token, FILTER_VALIDATE_IP)) {
                $valid[$token] = true;
            }
        }

        if (count($valid) >= $maxEntries) break;
    }

    if (empty($valid)) {
        return 0;
    }

    $expiresAt = date('Y-m-d H:i:s', time() + 72 * 3600);
    $now = date('Y-m-d H:i:s');

    $db->beginTransaction();
    try {
        $del = $db->prepare("DELETE FROM fraud_threat_intel WHERE source=? AND indicator_type=?");
        $del->execute([$source, $indicatorType]);

        $ins = $db->prepare(
            "INSERT INTO fraud_threat_intel
             (indicator_type, indicator_value, category, confidence, source, notes, expires_at, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?)"
        );
        $count = 0;
        foreach (array_keys($valid) as $val) {
            $ins->execute([
                $indicatorType,
                $val,
                $category,
                $confidence,
                $source,
                "Auto-synced from {$source}",
                $expiresAt,
                $now,
            ]);
            $count++;
        }
        $db->commit();
        return $count;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

try {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../core/functions.php';
    require_once __DIR__ . '/../core/migrations/v20261203_01_advanced_fraud_engine.php';

    $db = db();
    run_migration_v20261203_01($db);

    $stats = [
        'tor_exits_synced'     => 0,
        'malicious_ips_synced' => 0,
        'cache_pruned'         => 0,
        'velocity_pruned'      => 0,
        'temp_bans_pruned'     => 0,
        'events_pruned'        => 0,
        'expired_intel_pruned' => 0,
    ];

    // 1. Sync Tor Project official exit node list
    try {
        $torLines = fetchThreatFeedLines('https://check.torproject.org/torbulkexitlist', 12);
        if (!empty($torLines)) {
            $stats['tor_exits_synced'] = syncThreatFeed(
                $db, 'torproject_exitlist', 'tor_exit', 'tor', 98, $torLines, 5000
            );
        }
    } catch (Throwable $e) {
        error_log('[cron:update_fraud_intel] Tor sync warning: ' . $e->getMessage());
    }

    // 2. Sync optional malicious IP feed (default: ipsum level 3+ high-confidence abusers, or custom URL via setting)
    $malFeedUrl = trim((string)setting('fraud_malicious_feed_url', 'https://raw.githubusercontent.com/stamparm/ipsum/master/levels/3.txt'));
    if ($malFeedUrl !== '' && stripos($malFeedUrl, 'https://') === 0) {
        try {
            $malLines = fetchThreatFeedLines($malFeedUrl, 15);
            if (!empty($malLines)) {
                $stats['malicious_ips_synced'] = syncThreatFeed(
                    $db, 'ipsum_l3', 'ip', 'malicious', 90, $malLines, 15000
                );
            }
        } catch (Throwable $e) {
            error_log('[cron:update_fraud_intel] Malicious feed sync warning: ' . $e->getMessage());
        }
    }

    $now = date('Y-m-d H:i:s');

    // 3. Prune expired IP intelligence cache
    try {
        $st = $db->prepare("DELETE FROM fraud_ip_intelligence_cache WHERE expires_at < ?");
        $st->execute([$now]);
        $stats['cache_pruned'] = $st->rowCount();
    } catch (Throwable $e) {}

    // 4. Prune expired threat intel rows
    try {
        $st = $db->prepare("DELETE FROM fraud_threat_intel WHERE expires_at IS NOT NULL AND expires_at < ?");
        $st->execute([$now]);
        $stats['expired_intel_pruned'] = $st->rowCount();
    } catch (Throwable $e) {}

    // 5. Prune stale behavioral velocity rows older than 24 hours
    try {
        $cutoff24h = date('Y-m-d H:i:s', time() - 86400);
        $st = $db->prepare("DELETE FROM fraud_visitor_velocity WHERE created_at < ?");
        $st->execute([$cutoff24h]);
        $stats['velocity_pruned'] = $st->rowCount();
    } catch (Throwable $e) {}

    // 6. Prune expired temporary IP bans
    try {
        $st = $db->prepare("DELETE FROM ip_bans WHERE expires_at IS NOT NULL AND expires_at < ?");
        $st->execute([$now]);
        $stats['temp_bans_pruned'] = $st->rowCount();
    } catch (Throwable $e) {}

    // 7. Enforce fraud_events retention window (default 90 days)
    $retentionDays = max(7, min(730, (int)setting('fraud_event_retention_days', '90')));
    try {
        $cutoffRet = date('Y-m-d H:i:s', time() - ($retentionDays * 86400));
        $st = $db->prepare("DELETE FROM fraud_events WHERE created_at < ?");
        $st->execute([$cutoffRet]);
        $stats['events_pruned'] = $st->rowCount();
    } catch (Throwable $e) {}

    echo "[" . date('c') . "] Fraud intel sync & retention complete: " . json_encode($stats) . "\n";
} catch (Throwable $e) {
    error_log('[cron:update_fraud_intel] FATAL: ' . $e->getMessage());
    fwrite(STDERR, "[" . date('c') . "] FATAL: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
