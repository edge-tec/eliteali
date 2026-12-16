<?php
/**
 * Version-based, non-destructive upgrade runner.
 *
 *   Upgrade::status()         — list all migrations and which have been applied
 *   Upgrade::run('v...')      — apply one migration (with rollback on failure)
 *   Upgrade::runPending()     — apply every pending migration in order
 *   Upgrade::rollback('v...') — manually run a migration's down() block
 *
 * Each migration file lives in core/migrations/ and returns an array:
 *   return [
 *       'description' => '…',
 *       'up'   => ['SQL …', 'SQL …'],   // strings or callables(PDO $db)
 *       'down' => ['SQL …'],            // safe inverse — never DROP user data
 *   ];
 *
 * Design rules enforced by this runner:
 *   - never replays a migration that already succeeded
 *   - on failure, runs that migration's down() block and records status='failed'
 *   - keeps a permanent ledger in `schema_migrations` so re-running is safe
 *   - defaults to additive operations only — down() should not delete user data
 */
class Upgrade {

    private static function migrationsDir(): string {
        return __DIR__ . '/migrations/';
    }

    /** Lazy-create the ledger table on first use. */
    public static function ensureTable(): void {
        try {
            db()->exec("CREATE TABLE IF NOT EXISTS `schema_migrations` (
                `version` VARCHAR(64) NOT NULL,
                `name` VARCHAR(255) NOT NULL DEFAULT '',
                `description` VARCHAR(512) DEFAULT NULL,
                `status` ENUM('success','failed','rolled_back') NOT NULL DEFAULT 'success',
                `error_message` TEXT NULL,
                `duration_ms` INT NOT NULL DEFAULT 0,
                `executed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Exception $e) {}
    }

    /** Discover migration files on disk, ordered by filename. */
    public static function listAvailable(): array {
        $dir = self::migrationsDir();
        if (!is_dir($dir)) return [];
        $files = glob($dir . '*.php') ?: [];
        sort($files, SORT_STRING);
        $out = [];
        foreach ($files as $path) {
            $base = basename($path, '.php');
            // Filename pattern: v20260429_01_short_name.php  →  version = v20260429_01
            if (preg_match('/^(v[\d_]+)(?:_(.+))?$/i', $base, $m)) {
                $out[] = [
                    'version' => $m[1],
                    'name'    => $m[2] ?? $base,
                    'file'    => $path,
                ];
            }
        }
        return $out;
    }

    /** Build the merged view: every available migration + ledger row if any. */
    public static function status(): array {
        self::ensureTable();
        $applied = [];
        try {
            $rs = db()->query("SELECT version, name, description, status, error_message, duration_ms, executed_at FROM schema_migrations");
            foreach ($rs as $row) $applied[$row['version']] = $row;
        } catch (Exception $e) {}

        $available = self::listAvailable();
        foreach ($available as &$m) {
            $meta = self::loadMeta($m['file']);
            $m['description'] = $meta['description'] ?? '';
            $m['ledger']      = $applied[$m['version']] ?? null;
            $m['applied']     = isset($applied[$m['version']]) && $applied[$m['version']]['status'] === 'success';
        }
        unset($m);
        return $available;
    }

    public static function pending(): array {
        return array_values(array_filter(self::status(), fn($m) => !$m['applied']));
    }

    public static function run(string $version): array {
        self::ensureTable();
        $entry = self::find($version);
        if (!$entry) return ['ok' => false, 'message' => "Migration {$version} not found"];

        // Idempotency: don't re-run a successful migration
        $check = db()->prepare("SELECT status FROM schema_migrations WHERE version=?");
        $check->execute([$version]);
        $row = $check->fetch();
        if ($row && $row['status'] === 'success') {
            return ['ok' => true, 'message' => 'Already applied', 'skipped' => true];
        }

        $mig = require $entry['file'];
        if (!is_array($mig) || empty($mig['up'])) {
            return ['ok' => false, 'message' => 'Invalid migration: missing up()'];
        }

        $start = microtime(true);
        $applied = [];
        try {
            foreach ((array)$mig['up'] as $stmt) {
                self::execStmt($stmt);
                $applied[] = $stmt;
            }
            $duration = (int)((microtime(true) - $start) * 1000);
            self::recordLedger($version, $entry['name'], $mig['description'] ?? '', 'success', null, $duration);
            return ['ok' => true, 'message' => 'Applied successfully', 'duration_ms' => $duration];
        } catch (Exception $e) {
            // Fail-safe rollback: run down() to undo what was applied
            $rollbackErrors = self::tryRollback($mig['down'] ?? []);
            try { self::recordLedger($version, $entry['name'], $mig['description'] ?? '', 'failed', $e->getMessage(), 0); } catch (Exception $e2) {}
            return [
                'ok' => false,
                'message' => 'Migration failed and was rolled back',
                'error' => $e->getMessage(),
                'rollback_errors' => $rollbackErrors,
            ];
        }
    }

    public static function runPending(): array {
        $results = [];
        foreach (self::pending() as $m) {
            $r = self::run($m['version']);
            $r['version'] = $m['version'];
            $r['name'] = $m['name'];
            $results[] = $r;
            if (!$r['ok'] && empty($r['skipped'])) {
                // Stop on first hard failure — operator decides next step
                break;
            }
        }
        return $results;
    }

    public static function rollback(string $version): array {
        self::ensureTable();
        $entry = self::find($version);
        if (!$entry) return ['ok' => false, 'message' => "Migration {$version} not found"];

        $mig = require $entry['file'];
        $down = (array)($mig['down'] ?? []);
        if (empty($down)) {
            return ['ok' => false, 'message' => 'No rollback steps defined for ' . $version];
        }
        $errors = self::tryRollback($down);
        try {
            db()->prepare("UPDATE schema_migrations SET status='rolled_back', executed_at=NOW() WHERE version=?")
               ->execute([$version]);
        } catch (Exception $e) {}
        return [
            'ok' => empty($errors),
            'message' => empty($errors) ? 'Rolled back' : 'Rolled back with warnings',
            'errors' => $errors,
        ];
    }

    // ── Internal helpers ─────────────────────────────────────────────────

    private static function find(string $version): ?array {
        foreach (self::listAvailable() as $m) {
            if ($m['version'] === $version) return $m;
        }
        return null;
    }

    private static function loadMeta(string $file): array {
        // Loading the file returns its data; cache so we don't re-include repeatedly
        static $cache = [];
        if (!isset($cache[$file])) $cache[$file] = require $file;
        return is_array($cache[$file]) ? $cache[$file] : [];
    }

    /** A statement may be a raw SQL string or a callable(PDO). */
    private static function execStmt($stmt): void {
        if (is_callable($stmt)) {
            $stmt(db());
        } else {
            db()->exec((string)$stmt);
        }
    }

    private static function tryRollback(array $down): array {
        $errors = [];
        foreach ($down as $stmt) {
            try { self::execStmt($stmt); } catch (Exception $e) { $errors[] = $e->getMessage(); }
        }
        return $errors;
    }

    private static function recordLedger(string $version, string $name, string $description, string $status, ?string $error, int $durationMs): void {
        $sql = "INSERT INTO schema_migrations (version, name, description, status, error_message, duration_ms)
                VALUES (?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                    name=VALUES(name),
                    description=VALUES(description),
                    status=VALUES(status),
                    error_message=VALUES(error_message),
                    duration_ms=VALUES(duration_ms),
                    executed_at=NOW()";
        db()->prepare($sql)->execute([$version, $name, $description, $status, $error, $durationMs]);
    }
}
