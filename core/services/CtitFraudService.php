<?php
require_once __DIR__ . '/AuditService.php';

/**
 * Enterprise CTIT (Click-to-Conversion Time) Fraud Protection & Sub-ID Blacklist Engine.
 */
class CtitFraudService {

    private PDO $db;

    public const SUPPORTED_PARAMS = [
        'sub1', 'sub2', 'sub3', 'sub4', 'sub5', 'placement_id', 'campaign_id', 'any'
    ];

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
    }

    /**
     * Calculate Click-to-Conversion Time in seconds.
     */
    public static function calculateCtit(string $clickTime, ?string $conversionTime = null): int {
        $clickTs = strtotime($clickTime);
        $convTs  = $conversionTime !== null ? strtotime($conversionTime) : time();
        if ($clickTs === false || $convTs === false) return 0;
        return max(0, $convTs - $clickTs);
    }

    /**
     * Safe CTIT calculation that distinguishes missing, invalid, or future-skewed timestamps
     * from genuinely short CTIT (prevents false-positive short-CTIT rejections on missing timestamps).
     * Returns ['valid' => bool, 'ctit_seconds' => ?int, 'anomaly' => ?string]
     */
    public static function calculateCtitSafe(?string $clickTime, ?string $conversionTime = null): array {
        if ($clickTime === null || trim($clickTime) === '') {
            return ['valid' => false, 'ctit_seconds' => null, 'anomaly' => 'missing_click_timestamp'];
        }
        $clickTs = strtotime($clickTime);
        if ($clickTs === false) {
            return ['valid' => false, 'ctit_seconds' => null, 'anomaly' => 'invalid_click_timestamp'];
        }
        $convTs = $conversionTime !== null ? strtotime($conversionTime) : time();
        if ($convTs === false) {
            return ['valid' => false, 'ctit_seconds' => null, 'anomaly' => 'invalid_conversion_timestamp'];
        }
        $diff = $convTs - $clickTs;
        if ($diff < -5) {
            // Click timestamp is significantly in the future relative to conversion (clock skew / tampering)
            return ['valid' => false, 'ctit_seconds' => null, 'anomaly' => 'future_click_timestamp'];
        }
        return ['valid' => true, 'ctit_seconds' => max(0, $diff), 'anomaly' => null];
    }

    /**
     * Resolve effective CTIT policy with priority:
     *   1. Offer-specific
     *   2. Affiliate-specific
     *   3. Advertiser-specific
     *   4. Global default
     */
    public function resolvePolicy(?int $offerId = null, ?int $affiliateId = null, ?int $advertiserId = null): array {
        $default = [
            'scope_type'              => 'default',
            'min_ctit_seconds'        => 3,
            'max_attribution_seconds' => 2592000, // 30 days
            'action_short'            => 'flag',
            'action_expired'          => 'flag',
            'score_penalty'           => 35,
            'repeat_threshold'        => 3,
        ];

        $candidates = [];
        if ($offerId)      $candidates[] = ['offer', $offerId];
        if ($affiliateId)  $candidates[] = ['affiliate', $affiliateId];
        if ($advertiserId) $candidates[] = ['advertiser', $advertiserId];

        foreach ($candidates as [$scope, $sid]) {
            try {
                $s = $this->db->prepare("SELECT * FROM ctit_rules WHERE scope_type=? AND scope_id=? AND status='active' ORDER BY id DESC LIMIT 1");
                $s->execute([$scope, $sid]);
                $row = $s->fetch();
                if ($row) return $row;
            } catch (Exception $e) {}
        }

        try {
            $g = $this->db->query("SELECT * FROM ctit_rules WHERE scope_type='global' AND status='active' ORDER BY id DESC LIMIT 1")->fetch();
            if ($g) return $g;
        } catch (Exception $e) {}

        return $default;
    }

    /**
     * Evaluate CTIT for an incoming conversion.
     * Checks:
     *  - Extremely short CTIT (< min_ctit_seconds)
     *  - Expired attribution window (> max_attribution_seconds)
     *  - Repeated identical CTIT pattern anomaly (same affiliate + offer + identical CTIT >= repeat_threshold in last 24h)
     *
     * Returns ['ctit_seconds', 'ctit_status', 'action' ('pass'|'flag'|'review'|'reject'), 'score_delta', 'reasons', 'policy_scope']
     */
    public function evaluateCtit(int $ctitSeconds, array $context = []): array {
        $offerId      = isset($context['offer_id']) ? (int)$context['offer_id'] : null;
        $affiliateId  = isset($context['affiliate_id']) ? (int)$context['affiliate_id'] : null;
        $advertiserId = isset($context['advertiser_id']) ? (int)$context['advertiser_id'] : null;

        $policy = $this->resolvePolicy($offerId, $affiliateId, $advertiserId);
        $minCtit = (int)($policy['min_ctit_seconds'] ?? 3);
        $maxAttr = (int)($policy['max_attribution_seconds'] ?? 2592000);
        $penalty = (int)($policy['score_penalty'] ?? 35);
        $repeatThreshold = max(2, (int)($policy['repeat_threshold'] ?? 3));

        $reasons = [];
        $scoreDelta = 0;
        $action = 'pass';
        $status = 'normal';

        if ($minCtit > 0 && $ctitSeconds < $minCtit) {
            $reasons[] = "ctit_too_short({$ctitSeconds}s<{$minCtit}s)";
            $scoreDelta += $penalty;
            $status = 'too_short';
            $action = (string)($policy['action_short'] ?? 'flag');
        } elseif ($maxAttr > 0 && $ctitSeconds > $maxAttr) {
            $reasons[] = "ctit_expired({$ctitSeconds}s>{$maxAttr}s)";
            $scoreDelta += $penalty;
            $status = 'expired';
            $action = (string)($policy['action_expired'] ?? 'flag');
        }

        // Check repeated identical CTIT pattern (bot/scripted conversion farm detection)
        if ($affiliateId && $offerId) {
            try {
                $cutoff = date('Y-m-d H:i:s', time() - 86400);
                $st = $this->db->prepare(
                    "SELECT COUNT(*) FROM conversions
                     WHERE affiliate_id=? AND offer_id=? AND ctit_seconds=? AND created_at >= ?"
                );
                $st->execute([$affiliateId, $offerId, $ctitSeconds, $cutoff]);
                $repeatCount = (int)$st->fetchColumn();
                if ($repeatCount >= $repeatThreshold) {
                    $reasons[] = "ctit_repeated_pattern({$ctitSeconds}s x" . ($repeatCount + 1) . ")";
                    $scoreDelta += 25;
                    if ($status === 'normal') $status = 'anomalous_pattern';
                    if ($action === 'pass') $action = 'review';
                }
            } catch (Exception $e) {}
        }

        return [
            'ctit_seconds' => $ctitSeconds,
            'ctit_status'  => $status,
            'action'       => $action,
            'score_delta'  => min(100, $scoreDelta),
            'reasons'      => $reasons,
            'policy_scope' => $policy['scope_type'] ?? 'default',
        ];
    }

    /**
     * Save or update a CTIT rule.
     */
    public function saveCtitRule(array $data, int $actorId = 0, string $actorRole = 'admin'): int {
        $scopeType = in_array($data['scope_type'] ?? '', ['global','offer','advertiser','affiliate'], true) ? $data['scope_type'] : 'global';
        $scopeId   = $scopeType === 'global' ? null : ((int)($data['scope_id'] ?? 0) ?: null);
        $minCtit   = max(0, (int)($data['min_ctit_seconds'] ?? 3));
        $maxAttr   = max(60, (int)($data['max_attribution_seconds'] ?? 2592000));
        $actShort  = in_array($data['action_short'] ?? '', ['flag','review','reject'], true) ? $data['action_short'] : 'flag';
        $actExp    = in_array($data['action_expired'] ?? '', ['flag','review','reject'], true) ? $data['action_expired'] : 'flag';
        $penalty   = max(0, min(100, (int)($data['score_penalty'] ?? 35)));
        $repeatThr = max(2, min(50, (int)($data['repeat_threshold'] ?? 3)));
        $status    = ($data['status'] ?? 'active') === 'paused' ? 'paused' : 'active';

        $stmt = $this->db->prepare(
            "INSERT INTO ctit_rules (scope_type, scope_id, min_ctit_seconds, max_attribution_seconds, action_short, action_expired, score_penalty, repeat_threshold, status, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?)"
        );
        $stmt->execute([$scopeType, $scopeId, $minCtit, $maxAttr, $actShort, $actExp, $penalty, $repeatThr, $status, $actorId ?: null]);
        $id = (int)$this->db->lastInsertId();

        try {
            (new AuditService($this->db))->log($actorId ?: null, $actorRole, 'fraud.ctit_rule_created', 'fraud_rule', (string)$id, null, $data, 'CTIT rule created');
        } catch (Throwable $e) {}

        return $id;
    }

    /**
     * Evaluate incoming click/conversion parameters against active Sub-ID blacklist rules.
     * Supports global, affiliate, advertiser, and offer scopes, plus expiration.
     *
     * Returns ['matched' => bool, 'rule' => ?array, 'action' => ?string, 'param' => ?string, 'value' => ?string, 'reason' => ?string]
     */
    public function checkSubIdBlacklist(array $params, array $context = [], ?string $nowStr = null): array {
        $now = $nowStr ?? date('Y-m-d H:i:s');
        $affiliateId  = !empty($context['affiliate_id']) ? (int)$context['affiliate_id'] : null;
        $advertiserId = !empty($context['advertiser_id']) ? (int)$context['advertiser_id'] : null;
        $offerId      = !empty($context['offer_id']) ? (int)$context['offer_id'] : null;

        // Collect non-empty parameter values
        $paramMap = [];
        foreach (['sub1', 'sub2', 'sub3', 'sub4', 'sub5', 'placement_id', 'campaign_id'] as $k) {
            if (isset($params[$k]) && trim((string)$params[$k]) !== '') {
                $paramMap[$k] = trim((string)$params[$k]);
            }
        }
        if (empty($paramMap)) {
            return ['matched' => false, 'rule' => null, 'action' => null, 'param' => null, 'value' => null, 'reason' => null];
        }

        // Build scope filter
        $scopeClauses = ["scope_type = 'global'"];
        $bind = [$now];
        if ($affiliateId)  { $scopeClauses[] = "(scope_type = 'affiliate' AND scope_id = ?)";  $bind[] = $affiliateId; }
        if ($advertiserId) { $scopeClauses[] = "(scope_type = 'advertiser' AND scope_id = ?)"; $bind[] = $advertiserId; }
        if ($offerId)      { $scopeClauses[] = "(scope_type = 'offer' AND scope_id = ?)";      $bind[] = $offerId; }

        $sql = "SELECT * FROM subid_blacklist
                WHERE status = 'active'
                  AND (expires_at IS NULL OR expires_at > ?)
                  AND (" . implode(' OR ', $scopeClauses) . ")
                ORDER BY id ASC";
        try {
            $st = $this->db->prepare($sql);
            $st->execute($bind);
            $rules = $st->fetchAll();
        } catch (Exception $e) {
            return ['matched' => false, 'rule' => null, 'action' => null, 'param' => null, 'value' => null, 'reason' => null];
        }

        foreach ($rules as $rule) {
            $targetParam = (string)$rule['param_name'];
            $pattern     = (string)$rule['pattern'];
            $matchType   = (string)$rule['match_type'];

            $toCheck = $targetParam === 'any' ? $paramMap : (isset($paramMap[$targetParam]) ? [$targetParam => $paramMap[$targetParam]] : []);
            foreach ($toCheck as $pName => $pVal) {
                if (self::matchesPattern($pVal, $pattern, $matchType)) {
                    return [
                        'matched' => true,
                        'rule'    => $rule,
                        'action'  => (string)$rule['action'],
                        'param'   => $pName,
                        'value'   => $pVal,
                        'reason'  => (string)($rule['reason'] ?: "blacklisted_{$pName}:{$pattern}"),
                    ];
                }
            }
        }

        return ['matched' => false, 'rule' => null, 'action' => null, 'param' => null, 'value' => null, 'reason' => null];
    }

    /**
     * Controlled, ReDoS-safe pattern matching: exact, prefix, or glob wildcard (* and ?).
     */
    public static function matchesPattern(string $value, string $pattern, string $matchType = 'exact'): bool {
        $v = strtolower(trim($value));
        $p = strtolower(trim($pattern));
        if ($p === '') return false;

        return match ($matchType) {
            'exact'    => $v === $p,
            'prefix'   => str_starts_with($v, $p),
            'wildcard' => fnmatch($p, $v),
            default    => $v === $p,
        };
    }

    /**
     * Add a Sub-ID blacklist entry.
     */
    public function addBlacklistEntry(array $data, int $actorId = 0, string $actorRole = 'admin'): int {
        $scopeType = in_array($data['scope_type'] ?? '', ['global','affiliate','advertiser','offer'], true) ? $data['scope_type'] : 'global';
        $scopeId   = $scopeType === 'global' ? null : ((int)($data['scope_id'] ?? 0) ?: null);
        $paramName = in_array($data['param_name'] ?? '', self::SUPPORTED_PARAMS, true) ? $data['param_name'] : 'sub1';
        $matchType = in_array($data['match_type'] ?? '', ['exact','prefix','wildcard'], true) ? $data['match_type'] : 'exact';
        $pattern   = trim((string)($data['pattern'] ?? ''));
        if ($pattern === '') {
            throw new InvalidArgumentException('Blacklist pattern cannot be empty.');
        }
        $action    = in_array($data['action'] ?? '', ['block_click','flag_conversion','reject_conversion'], true) ? $data['action'] : 'block_click';
        $reason    = trim((string)($data['reason'] ?? ''));
        $expiresAt = !empty($data['expires_at']) ? trim((string)$data['expires_at']) : null;
        $status    = ($data['status'] ?? 'active') === 'disabled' ? 'disabled' : 'active';

        $stmt = $this->db->prepare(
            "INSERT INTO subid_blacklist (scope_type, scope_id, param_name, match_type, pattern, action, reason, created_by, expires_at, status)
             VALUES (?,?,?,?,?,?,?,?,?,?)"
        );
        $stmt->execute([$scopeType, $scopeId, $paramName, $matchType, substr($pattern, 0, 255), $action, substr($reason, 0, 255), $actorId ?: null, $expiresAt, $status]);
        $id = (int)$this->db->lastInsertId();

        try {
            (new AuditService($this->db))->log($actorId ?: null, $actorRole, 'fraud.subid_blacklist_added', 'subid_blacklist', (string)$id, null, [
                'scope_type' => $scopeType, 'scope_id' => $scopeId, 'param_name' => $paramName,
                'match_type' => $matchType, 'pattern' => $pattern, 'action' => $action,
            ], $reason ?: 'Sub-ID blacklist rule added');
        } catch (Throwable $e) {}

        return $id;
    }

    /**
     * Bulk import Sub-ID blacklist entries from CSV string.
     * Expected columns: scope_type,scope_id,param_name,match_type,pattern,action,reason,expires_at
     */
    public function importBlacklistCsv(string $csvContent, int $actorId = 0, string $actorRole = 'admin'): array {
        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent));
        $imported = 0;
        $skipped = 0;
        foreach ($lines as $idx => $line) {
            if (trim($line) === '') continue;
            $cols = str_getcsv($line, ',', '"', '\\');
            if ($idx === 0 && strtolower(trim((string)($cols[0] ?? ''))) === 'scope_type') {
                continue; // header row
            }
            $pattern = trim((string)($cols[4] ?? ''));
            if ($pattern === '') { $skipped++; continue; }
            try {
                $this->addBlacklistEntry([
                    'scope_type' => trim((string)($cols[0] ?? 'global')),
                    'scope_id'   => !empty($cols[1]) ? (int)$cols[1] : null,
                    'param_name' => trim((string)($cols[2] ?? 'sub1')),
                    'match_type' => trim((string)($cols[3] ?? 'exact')),
                    'pattern'    => $pattern,
                    'action'     => trim((string)($cols[5] ?? 'block_click')),
                    'reason'     => trim((string)($cols[6] ?? 'CSV bulk import')),
                    'expires_at' => !empty($cols[7]) ? trim((string)$cols[7]) : null,
                ], $actorId, $actorRole);
                $imported++;
            } catch (Throwable $e) {
                $skipped++;
            }
        }
        return ['imported' => $imported, 'skipped' => $skipped];
    }

    public function exportBlacklistCsv(): string {
        $rows = $this->db->query("SELECT scope_type, scope_id, param_name, match_type, pattern, action, reason, expires_at, status, created_at FROM subid_blacklist ORDER BY id DESC")->fetchAll();
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, ['scope_type', 'scope_id', 'param_name', 'match_type', 'pattern', 'action', 'reason', 'expires_at', 'status', 'created_at'], ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($fp, [$r['scope_type'], $r['scope_id'], $r['param_name'], $r['match_type'], $r['pattern'], $r['action'], $r['reason'], $r['expires_at'], $r['status'], $r['created_at']], ',', '"', '\\');
        }
        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);
        return (string)$csv;
    }
}
