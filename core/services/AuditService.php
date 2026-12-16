<?php
/**
 * Enterprise Centralized Admin & Manager Audit Trail Service.
 * - Append-only records (no update/delete API)
 * - SHA-256 hash-chain tamper detection (entry_hash = sha256(prev_hash | payload))
 * - Automatic sensitive-data redaction (passwords, secrets, tokens, private keys, API keys)
 * - Request ID correlation across multi-step operations
 * - Filtering, pagination, CSV export, and chain integrity verification
 */
class AuditService {

    private PDO $db;
    private static ?string $currentRequestId = null;

    private const REDACT_KEYS = [
        'password', 'pass', 'passwd', 'secret', 'two_fa_secret', 'two_fa_secret_enc',
        'token', 'postback_token', 'api_key', 'api_secret', 'private_key', 'webhook_secret',
        'code_hash', 'csrf', 'authorization', 'recovery_code',
    ];

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
    }

    public static function requestId(): string {
        if (self::$currentRequestId === null) {
            self::$currentRequestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? ('req_' . bin2hex(random_bytes(12)));
        }
        return self::$currentRequestId;
    }

    /**
     * Recursively redact sensitive fields before persisting audit state snapshots.
     */
    public static function redact($data) {
        if (!is_array($data)) return $data;
        $clean = [];
        foreach ($data as $k => $v) {
            $lower = strtolower((string)$k);
            $shouldRedact = false;
            foreach (self::REDACT_KEYS as $rk) {
                if (str_contains($lower, $rk)) {
                    $shouldRedact = true;
                    break;
                }
            }
            if ($shouldRedact) {
                $clean[$k] = '[REDACTED]';
            } elseif (is_array($v)) {
                $clean[$k] = self::redact($v);
            } else {
                $clean[$k] = $v;
            }
        }
        return $clean;
    }

    /**
     * Compute deterministic SHA-256 hash for an audit record chained to the previous entry.
     */
    public static function computeHash(
        string $prevHash,
        ?int $actorId,
        string $actorRole,
        string $actionType,
        string $targetEntity,
        ?string $targetEntityId,
        ?string $prevJson,
        ?string $newJson,
        string $requestId,
        string $createdAt
    ): string {
        $canonical = implode('|', [
            $prevHash,
            (string)($actorId ?? 'null'),
            $actorRole,
            $actionType,
            $targetEntity,
            (string)($targetEntityId ?? ''),
            (string)($prevJson ?? ''),
            (string)($newJson ?? ''),
            $requestId,
            $createdAt,
        ]);
        return hash('sha256', $canonical);
    }

    /**
     * Append a new immutable audit record. Safe to call inside an active DB transaction.
     */
    public function log(
        ?int $actorId,
        string $actorRole,
        string $actionType,
        string $targetEntity,
        ?string $targetEntityId = null,
        ?array $previousState = null,
        ?array $newState = null,
        ?string $reason = null,
        ?string $ip = null,
        ?string $ua = null
    ): int {
        $prevJson = $previousState !== null ? json_encode(self::redact($previousState), JSON_UNESCAPED_SLASHES) : null;
        $newJson  = $newState !== null ? json_encode(self::redact($newState), JSON_UNESCAPED_SLASHES) : null;
        $ipAddr   = $ip ?? (function_exists('getClientIP') ? getClientIP() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
        $userAgt  = substr($ua ?? ($_SERVER['HTTP_USER_AGENT'] ?? 'CLI'), 0, 512);
        $reqId    = self::requestId();
        $now      = date('Y-m-d H:i:s');

        $prevHash = '';
        try {
            $last = $this->db->query("SELECT entry_hash FROM audit_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
            if ($last !== false) $prevHash = (string)$last;
        } catch (Exception $e) {}

        $entryHash = self::computeHash(
            $prevHash, $actorId, $actorRole, $actionType, $targetEntity,
            $targetEntityId, $prevJson, $newJson, $reqId, $now
        );

        $stmt = $this->db->prepare(
            "INSERT INTO audit_logs
             (actor_id, actor_role, action_type, target_entity, target_entity_id, previous_state, new_state, ip_address, user_agent, request_id, reason, prev_hash, entry_hash, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        );
        $stmt->execute([
            $actorId,
            substr($actorRole, 0, 32),
            substr($actionType, 0, 100),
            substr($targetEntity, 0, 80),
            $targetEntityId !== null ? substr($targetEntityId, 0, 64) : null,
            $prevJson,
            $newJson,
            substr($ipAddr, 0, 45),
            $userAgt,
            substr($reqId, 0, 64),
            $reason !== null ? substr($reason, 0, 500) : null,
            $prevHash,
            $entryHash,
            $now,
        ]);

        return (int)$this->db->lastInsertId();
    }

    /**
     * Verify hash-chain integrity across all (or a bounded window of) audit records.
     * Returns ['valid' => bool, 'checked' => int, 'broken_id' => ?int, 'reason' => ?string]
     */
    public function verifyChain(int $limit = 5000): array {
        $rows = $this->db->query("SELECT * FROM audit_logs ORDER BY id ASC LIMIT " . max(1, $limit))->fetchAll();
        $expectedPrev = '';
        $checked = 0;

        foreach ($rows as $r) {
            $checked++;
            if ((string)$r['prev_hash'] !== $expectedPrev) {
                return [
                    'valid'     => false,
                    'checked'   => $checked,
                    'broken_id' => (int)$r['id'],
                    'reason'    => 'prev_hash mismatch at audit_log #' . $r['id'],
                ];
            }
            $recomputed = self::computeHash(
                (string)$r['prev_hash'],
                $r['actor_id'] !== null ? (int)$r['actor_id'] : null,
                (string)$r['actor_role'],
                (string)$r['action_type'],
                (string)$r['target_entity'],
                $r['target_entity_id'] !== null ? (string)$r['target_entity_id'] : null,
                $r['previous_state'] !== null ? (string)$r['previous_state'] : null,
                $r['new_state'] !== null ? (string)$r['new_state'] : null,
                (string)$r['request_id'],
                (string)$r['created_at']
            );
            if (!hash_equals($recomputed, (string)$r['entry_hash'])) {
                return [
                    'valid'     => false,
                    'checked'   => $checked,
                    'broken_id' => (int)$r['id'],
                    'reason'    => 'entry_hash tampered at audit_log #' . $r['id'],
                ];
            }
            $expectedPrev = (string)$r['entry_hash'];
        }

        return ['valid' => true, 'checked' => $checked, 'broken_id' => null, 'reason' => null];
    }

    /**
     * Query audit logs with filters and pagination.
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 50): array {
        $where = ['1=1'];
        $params = [];

        if (!empty($filters['actor_id'])) {
            $where[] = 'actor_id=?';
            $params[] = (int)$filters['actor_id'];
        }
        if (!empty($filters['actor_role'])) {
            $where[] = 'actor_role=?';
            $params[] = (string)$filters['actor_role'];
        }
        if (!empty($filters['action_type'])) {
            $where[] = 'action_type LIKE ?';
            $params[] = '%' . $filters['action_type'] . '%';
        }
        if (!empty($filters['target_entity'])) {
            $where[] = 'target_entity=?';
            $params[] = (string)$filters['target_entity'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'created_at >= ?';
            $params[] = $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'created_at <= ?';
            $params[] = $filters['date_to'] . ' 23:59:59';
        }
        if (!empty($filters['q'])) {
            $q = '%' . $filters['q'] . '%';
            $where[] = '(action_type LIKE ? OR target_entity LIKE ? OR target_entity_id LIKE ? OR reason LIKE ? OR ip_address LIKE ? OR request_id LIKE ?)';
            array_push($params, $q, $q, $q, $q, $q, $q);
        }
        if (!empty($filters['financial_only'])) {
            $where[] = "(target_entity IN ('wallet','invoice','payment_request','balance','conversion','crypto_payout') OR action_type LIKE 'wallet.%' OR action_type LIKE 'payout.%' OR action_type LIKE 'invoice.%' OR action_type LIKE 'conversion.%')";
        }

        $whereSql = implode(' AND ', $where);
        $cnt = $this->db->prepare("SELECT COUNT(*) FROM audit_logs WHERE $whereSql");
        $cnt->execute($params);
        $total = (int)$cnt->fetchColumn();

        $limit = max(1, min(500, $perPage));
        $offset = max(0, ($page - 1) * $limit);

        $sql = "SELECT * FROM audit_logs WHERE $whereSql ORDER BY id DESC LIMIT $limit OFFSET $offset";
        $st = $this->db->prepare($sql);
        $st->execute($params);

        return [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $limit,
            'items'    => $st->fetchAll(),
        ];
    }
}
