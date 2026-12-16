<?php
/**
 * FraudCache — Ultra-low-latency multi-tier cache for IP Intelligence & Velocity counters.
 * Tier 1: In-request PHP array (0.001ms)
 * Tier 2: Redis (optional, 150ms connect timeout + automatic circuit breaker)
 * Tier 3: APCu (optional, in-process shared memory)
 * Gracefully degrades with zero exceptions when Redis/APCu are not installed or offline.
 */
class FraudCache
{
    private static array $local = [];
    private static $redis = null;
    private static bool $redisAttempted = false;
    private static bool $redisHealthy   = false;

    private static function redis()
    {
        if (self::$redisAttempted) {
            return self::$redisHealthy ? self::$redis : null;
        }
        self::$redisAttempted = true;

        if (!class_exists('Redis')) {
            return null;
        }
        $host = '';
        if (function_exists('setting')) {
            $host = trim((string)setting('fraud_redis_host', ''));
        }
        if ($host === '') {
            $host = trim((string)(getenv('EDGECASH_REDIS_HOST') ?: getenv('REDIS_HOST') ?: ''));
        }
        if ($host === '') {
            return null;
        }
        $port = (int)(function_exists('setting') ? setting('fraud_redis_port', '6379') : (getenv('REDIS_PORT') ?: 6379));
        $pass = function_exists('setting') ? trim((string)setting('fraud_redis_pass', '')) : trim((string)(getenv('REDIS_PASSWORD') ?: ''));

        try {
            $r = new Redis();
            if ($r->connect($host, $port ?: 6379, 0.15)) {
                if ($pass !== '') {
                    $r->auth($pass);
                }
                $r->setOption(Redis::OPT_READ_TIMEOUT, 0.15);
                self::$redis        = $r;
                self::$redisHealthy = true;
                return $r;
            }
        } catch (Throwable $e) {
            self::$redisHealthy = false;
        }
        return null;
    }

    public static function get(string $key)
    {
        $now = time();
        if (isset(self::$local[$key]) && self::$local[$key]['exp'] >= $now) {
            return self::$local[$key]['val'];
        }
        $r = self::redis();
        if ($r !== null) {
            try {
                $raw = $r->get('ec_fraud:' . $key);
                if ($raw !== false && $raw !== null) {
                    $val = json_decode((string)$raw, true);
                    self::$local[$key] = ['val' => $val, 'exp' => $now + 60];
                    return $val;
                }
            } catch (Throwable $e) {
                self::$redisHealthy = false;
            }
        }
        if (function_exists('apcu_fetch')) {
            $ok = false;
            $val = @apcu_fetch('ec_fraud:' . $key, $ok);
            if ($ok) {
                self::$local[$key] = ['val' => $val, 'exp' => $now + 60];
                return $val;
            }
        }
        return null;
    }

    public static function set(string $key, $val, int $ttlSeconds = 3600): void
    {
        $ttl = max(5, $ttlSeconds);
        self::$local[$key] = ['val' => $val, 'exp' => time() + min($ttl, 300)];

        $r = self::redis();
        if ($r !== null) {
            try {
                $r->setex('ec_fraud:' . $key, $ttl, json_encode($val, JSON_UNESCAPED_SLASHES));
            } catch (Throwable $e) {
                self::$redisHealthy = false;
            }
        }
        if (function_exists('apcu_store')) {
            @apcu_store('ec_fraud:' . $key, $val, $ttl);
        }
    }

    /**
     * Increment a sliding-window counter in Redis/APCu when available.
     * Returns null if neither Redis nor APCu is active (caller falls back to DB table).
     */
    public static function incrWindow(string $key, int $windowSeconds): ?int
    {
        $r = self::redis();
        if ($r !== null) {
            try {
                $full = 'ec_fraud:cnt:' . $key;
                $cnt = (int)$r->incr($full);
                if ($cnt === 1) {
                    $r->expire($full, max(5, $windowSeconds));
                }
                return $cnt;
            } catch (Throwable $e) {
                self::$redisHealthy = false;
            }
        }
        return null;
    }

    public static function isRedisActive(): bool
    {
        return self::redis() !== null;
    }

    public static function flushLocal(): void
    {
        self::$local = [];
    }
}
