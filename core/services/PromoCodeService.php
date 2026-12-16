<?php
require_once __DIR__ . '/AuditService.php';

/**
 * Enterprise Coupon & Promo Code Attribution Service.
 * Supports cookieless influencer/creator attribution (e.g., MIZAN20) with
 * ownership validation, offer eligibility, expiration, usage/conversion limits,
 * duplicate prevention, and configurable attribution conflict resolution.
 */
class PromoCodeService {

    private PDO $db;

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
    }

    public static function normalizeCode(string $code): string {
        return strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '', trim($code)));
    }

    /**
     * Create a new unique promo code.
     */
    public function create(array $data, int $actorId = 0, string $actorRole = 'admin'): int {
        $code = self::normalizeCode((string)($data['code'] ?? ''));
        if (strlen($code) < 3 || strlen($code) > 64) {
            throw new InvalidArgumentException('Promo code must be 3–64 alphanumeric characters.');
        }
        $affiliateId  = (int)($data['affiliate_id'] ?? 0);
        $offerId      = (int)($data['offer_id'] ?? 0);
        $advertiserId = !empty($data['advertiser_id']) ? (int)$data['advertiser_id'] : null;
        if ($affiliateId <= 0 || $offerId <= 0) {
            throw new InvalidArgumentException('Valid affiliate_id and offer_id are required.');
        }

        // Auto-resolve advertiser_id from offer if omitted
        if ($advertiserId === null) {
            try {
                $s = $this->db->prepare("SELECT advertiser_id FROM offers WHERE id=? LIMIT 1");
                $s->execute([$offerId]);
                $adv = $s->fetchColumn();
                if ($adv) $advertiserId = (int)$adv;
            } catch (Exception $e) {}
        }

        $commType = in_array($data['commission_type'] ?? '', ['offer_default','fixed','revshare'], true) ? $data['commission_type'] : 'offer_default';
        $commVal  = max(0.0, (float)($data['commission_value'] ?? 0));
        $start    = !empty($data['start_date']) ? trim((string)$data['start_date']) : null;
        $expires  = !empty($data['expires_at']) ? trim((string)$data['expires_at']) : null;
        $useLim   = isset($data['usage_limit']) && $data['usage_limit'] !== '' ? (int)$data['usage_limit'] : null;
        $convLim  = isset($data['conversion_limit']) && $data['conversion_limit'] !== '' ? (int)$data['conversion_limit'] : null;
        $window   = max(1, (int)($data['attribution_window_days'] ?? 30));
        $policy   = in_array($data['conflict_policy'] ?? '', ['click_id_first','promo_first','reject_conflict'], true) ? $data['conflict_policy'] : 'click_id_first';
        $meta     = !empty($data['metadata']) ? json_encode($data['metadata'], JSON_UNESCAPED_SLASHES) : ($data['metadata_json'] ?? null);
        $status   = in_array($data['status'] ?? '', ['active','paused','expired'], true) ? $data['status'] : 'active';

        $stmt = $this->db->prepare(
            "INSERT INTO promo_codes
             (code, affiliate_id, offer_id, advertiser_id, commission_type, commission_value, start_date, expires_at, usage_limit, conversion_limit, attribution_window_days, conflict_policy, metadata_json, status, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        );
        $stmt->execute([
            $code, $affiliateId, $offerId, $advertiserId, $commType, $commVal,
            $start, $expires, $useLim, $convLim, $window, $policy, $meta, $status, $actorId ?: null
        ]);
        $id = (int)$this->db->lastInsertId();

        try {
            (new AuditService($this->db))->log($actorId ?: null, $actorRole, 'promo_code.created', 'promo_code', (string)$id, null, [
                'code' => $code, 'affiliate_id' => $affiliateId, 'offer_id' => $offerId, 'conflict_policy' => $policy,
            ], 'Promo code created');
        } catch (Throwable $e) {}

        return $id;
    }

    /**
     * Validate promo code eligibility at attribution time.
     * Returns ['valid' => bool, 'promo' => ?array, 'error' => ?string]
     */
    public function validateCode(string $rawCode, ?string $nowStr = null): array {
        $code = self::normalizeCode($rawCode);
        if ($code === '') {
            return ['valid' => false, 'promo' => null, 'error' => 'INVALID_PROMO_CODE'];
        }

        $s = $this->db->prepare("SELECT * FROM promo_codes WHERE code=? LIMIT 1");
        $s->execute([$code]);
        $promo = $s->fetch();
        if (!$promo) {
            return ['valid' => false, 'promo' => null, 'error' => 'PROMO_CODE_NOT_FOUND'];
        }

        if ($promo['status'] !== 'active') {
            return ['valid' => false, 'promo' => $promo, 'error' => 'PROMO_CODE_INACTIVE'];
        }

        $nowTs = $nowStr !== null ? strtotime($nowStr) : time();
        if (!empty($promo['start_date']) && strtotime((string)$promo['start_date']) > $nowTs) {
            return ['valid' => false, 'promo' => $promo, 'error' => 'PROMO_CODE_NOT_STARTED'];
        }
        if (!empty($promo['expires_at']) && strtotime((string)$promo['expires_at']) < $nowTs) {
            return ['valid' => false, 'promo' => $promo, 'error' => 'PROMO_CODE_EXPIRED'];
        }
        if ($promo['usage_limit'] !== null && (int)$promo['usage_count'] >= (int)$promo['usage_limit']) {
            return ['valid' => false, 'promo' => $promo, 'error' => 'PROMO_USAGE_LIMIT_REACHED'];
        }
        if ($promo['conversion_limit'] !== null && (int)$promo['conversion_count'] >= (int)$promo['conversion_limit']) {
            return ['valid' => false, 'promo' => $promo, 'error' => 'PROMO_CONVERSION_LIMIT_REACHED'];
        }

        // Validate affiliate is active and offer is active
        $aff = $this->db->prepare("SELECT id, status FROM users WHERE id=? LIMIT 1");
        $aff->execute([$promo['affiliate_id']]);
        $affRow = $aff->fetch();
        if (!$affRow || $affRow['status'] !== 'active') {
            return ['valid' => false, 'promo' => $promo, 'error' => 'PROMO_AFFILIATE_INACTIVE'];
        }

        $off = $this->db->prepare("SELECT * FROM offers WHERE id=? LIMIT 1");
        $off->execute([$promo['offer_id']]);
        $offRow = $off->fetch();
        if (!$offRow || $offRow['status'] !== 'active') {
            return ['valid' => false, 'promo' => $promo, 'error' => 'PROMO_OFFER_INACTIVE'];
        }

        $promo['_offer'] = $offRow;
        return ['valid' => true, 'promo' => $promo, 'error' => null];
    }

    /**
     * Resolve attribution conflict when both a valid click and a valid promo code exist
     * belonging to different affiliates or offers.
     * Never silently overwrites valid attribution — always returns explicit decision & logs it.
     */
    public function resolveConflict(?array $click, array $promo, ?string $policyOverride = null): array {
        $policy = $policyOverride ?: (string)($promo['conflict_policy'] ?? 'click_id_first');

        if (!$click) {
            return [
                'winner'              => 'promo_code',
                'affiliate_id'        => (int)$promo['affiliate_id'],
                'offer_id'            => (int)$promo['offer_id'],
                'conflict_detected'   => false,
                'conflict_resolution' => 'cookieless_promo',
                'notes'               => 'Attributed via cookieless promo code ' . $promo['code'],
            ];
        }

        $sameAffiliate = ((int)($click['affiliate_id'] ?? 0) === (int)$promo['affiliate_id']);
        $sameOffer     = ((int)($click['offer_id'] ?? 0) === (int)$promo['offer_id']);

        if ($sameAffiliate && $sameOffer) {
            return [
                'winner'              => 'click_and_promo',
                'affiliate_id'        => (int)$click['affiliate_id'],
                'offer_id'            => (int)$click['offer_id'],
                'conflict_detected'   => false,
                'conflict_resolution' => 'matched_both',
                'notes'               => 'Click and promo code belong to same affiliate and offer',
            ];
        }

        // Real conflict detected
        if ($policy === 'reject_conflict') {
            return [
                'winner'              => 'rejected',
                'affiliate_id'        => null,
                'offer_id'            => null,
                'conflict_detected'   => true,
                'conflict_resolution' => 'rejected_conflict',
                'notes'               => "Conflict between click aff#{$click['affiliate_id']} and promo aff#{$promo['affiliate_id']} — rejected per policy",
            ];
        }

        if ($policy === 'promo_first') {
            return [
                'winner'              => 'promo_code',
                'affiliate_id'        => (int)$promo['affiliate_id'],
                'offer_id'            => (int)$promo['offer_id'],
                'conflict_detected'   => true,
                'conflict_resolution' => 'promo_first_override',
                'notes'               => "Promo code {$promo['code']} (aff#{$promo['affiliate_id']}) took priority over click (aff#{$click['affiliate_id']}) per promo_first policy",
            ];
        }

        // Default: click_id_first — never overwrite valid click attribution
        return [
            'winner'              => 'click_id',
            'affiliate_id'        => (int)$click['affiliate_id'],
            'offer_id'            => (int)$click['offer_id'],
            'conflict_detected'   => true,
            'conflict_resolution' => 'click_id_preserved',
            'notes'               => "Valid click attribution (aff#{$click['affiliate_id']}) preserved over promo code {$promo['code']} (aff#{$promo['affiliate_id']})",
        ];
    }

    /**
     * Compute affiliate payout for a promo-attributed conversion.
     */
    public static function calculateCommission(array $promo, float $advertiserRevenue): float {
        $type = (string)($promo['commission_type'] ?? 'offer_default');
        $val  = (float)($promo['commission_value'] ?? 0);
        if ($type === 'fixed') {
            return round($val, 4);
        }
        if ($type === 'revshare') {
            $pct = max(0.0, min(100.0, $val));
            return round(($advertiserRevenue * $pct) / 100, 4);
        }
        // offer_default
        $offer = $promo['_offer'] ?? [];
        if (strcasecmp((string)($offer['payout_type'] ?? ''), 'RevShare') === 0) {
            $pct = max(0.0, min(100.0, (float)($offer['revshare_percentage'] ?? 0)));
            return round(($advertiserRevenue * $pct) / 100, 4);
        }
        return round((float)($offer['payout'] ?? 0), 4);
    }

    /**
     * Record a cookieless promo-code conversion atomically (with duplicate guard by transaction_id).
     */
    public function recordPromoConversion(string $rawCode, float $advertiserRevenue, string $transactionId = '', ?array $existingClick = null, ?string $policyOverride = null): array {
        $v = $this->validateCode($rawCode);
        if (!$v['valid']) {
            $this->logAttribution(null, self::normalizeCode($rawCode), null, $existingClick['click_id'] ?? null, null, null, 'rejected', false, $v['error'], 'Promo validation failed: ' . $v['error']);
            return ['ok' => false, 'error' => $v['error']];
        }
        $promo = $v['promo'];

        // Duplicate conversion check by transaction_id
        if ($transactionId !== '') {
            $dup = $this->db->prepare("SELECT id FROM conversions WHERE transaction_id=? LIMIT 1");
            $dup->execute([$transactionId]);
            $dupId = (int)($dup->fetchColumn() ?: 0);
            if ($dupId > 0) {
                return ['ok' => false, 'duplicate' => true, 'conversion_id' => $dupId, 'error' => 'DUPLICATE_CONVERSION'];
            }
        }

        $decision = $this->resolveConflict($existingClick, $promo, $policyOverride);
        if ($decision['winner'] === 'rejected') {
            $this->logAttribution((int)$promo['id'], $promo['code'], null, $existingClick['click_id'] ?? null, null, null, 'rejected', true, $decision['conflict_resolution'], $decision['notes']);
            return ['ok' => false, 'conflict' => true, 'error' => 'ATTRIBUTION_CONFLICT_REJECTED', 'decision' => $decision];
        }

        $affId   = (int)$decision['affiliate_id'];
        $offerId = (int)$decision['offer_id'];
        $advId   = (int)($promo['advertiser_id'] ?? ($promo['_offer']['advertiser_id'] ?? 0)) ?: null;
        $payout  = self::calculateCommission($promo, $advertiserRevenue);
        if ($advertiserRevenue <= 0 && !empty($promo['_offer']['revenue'])) {
            $advertiserRevenue = (float)$promo['_offer']['revenue'];
        }

        $source = $decision['winner'] === 'click_id' ? 'click' : 'promo_code';
        $clickIdVal = $existingClick['click_id'] ?? ('promo_' . strtolower($promo['code']) . '_' . bin2hex(random_bytes(6)));

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) $this->db->beginTransaction();
        try {
            $ins = $this->db->prepare(
                "INSERT INTO conversions (click_id, offer_id, affiliate_id, advertiser_id, payout, advertiser_payout, status, transaction_id, promo_code, attribution_source)
                 VALUES (?,?,?,?,?,?,'approved',?,?,?)"
            );
            $ins->execute([$clickIdVal, $offerId, $affId, $advId, $payout, $advertiserRevenue, $transactionId ?: null, $promo['code'], $source]);
            $convId = (int)$this->db->lastInsertId();

            // Increment usage & conversion counts atomically
            $this->db->prepare("UPDATE promo_codes SET usage_count = usage_count + 1, conversion_count = conversion_count + 1 WHERE id=?")
                     ->execute([$promo['id']]);

            // Credit affiliate balance
            if ($affId > 0 && $payout > 0) {
                $this->db->prepare("UPDATE users SET balance = balance + ?, total_earned = total_earned + ? WHERE id=?")
                         ->execute([$payout, $payout, $affId]);
                $this->db->prepare("UPDATE conversions SET balance_credited=1 WHERE id=?")->execute([$convId]);
            }

            $this->logAttribution(
                (int)$promo['id'], $promo['code'], $convId, $clickIdVal, $affId, $offerId,
                $source, (bool)$decision['conflict_detected'], $decision['conflict_resolution'], $decision['notes']
            );

            if ($ownTx) $this->db->commit();

            return [
                'ok'            => true,
                'conversion_id' => $convId,
                'affiliate_id'  => $affId,
                'offer_id'      => $offerId,
                'advertiser_id' => $advId,
                'payout'        => $payout,
                'revenue'       => $advertiserRevenue,
                'promo_code'    => $promo['code'],
                'source'        => $source,
                'decision'      => $decision,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) $this->db->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function logAttribution(
        ?int $promoId, string $code, ?int $convId, ?string $clickId, ?int $affId, ?int $offerId,
        string $source, bool $conflict, ?string $resolution, ?string $notes
    ): void {
        try {
            $this->db->prepare(
                "INSERT INTO promo_attribution_logs
                 (promo_code_id, code, conversion_id, click_id, affiliate_id, offer_id, attribution_source, conflict_detected, conflict_resolution, decision_notes)
                 VALUES (?,?,?,?,?,?,?,?,?,?)"
            )->execute([$promoId, $code, $convId, $clickId, $affId, $offerId, $source, $conflict ? 1 : 0, $resolution, $notes]);
        } catch (Exception $e) {}
    }
}
