<?php
require_once __DIR__ . '/CryptoVault.php';
require_once __DIR__ . '/CtitFraudService.php';
require_once __DIR__ . '/AuditService.php';

/**
 * Enterprise Real-Time Telegram/Slack Alerting & Smart Auto-Optimization Rules Engine.
 */
class AlertAutomationService {

    private PDO $db;
    private $httpSender;

    public function __construct(?PDO $pdo = null, ?callable $httpSender = null) {
        $this->db = $pdo ?? db();
        $this->httpSender = $httpSender;
    }

    public function addChannel(string $name, string $type, string $targetId, string $secret, string $events = 'cap_80,low_wallet,fraud_spike,big_conversion,auto_rule'): int {
        $type = in_array($type, ['telegram', 'slack'], true) ? $type : 'telegram';
        if ($name === '' || $secret === '') {
            throw new InvalidArgumentException('Channel name and Bot Token / Webhook URL are required.');
        }
        $enc = CryptoVault::encrypt($secret);
        $st = $this->db->prepare(
            "INSERT INTO alert_channels (name, channel_type, target_id, secret_enc, events, status)
             VALUES (?,?,?,?,?,'active')"
        );
        $st->execute([substr($name, 0, 128), $type, substr($targetId, 0, 128), $enc, substr($events, 0, 255)]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Send an alert message to all active Telegram/Slack channels subscribed to `$eventType`.
     */
    public function sendAlert(string $eventType, string $title, string $message): array {
        $channels = $this->db->query("SELECT * FROM alert_channels WHERE status='active'")->fetchAll();
        $sent = 0;
        $failed = 0;
        $text = "[eliteali.com: {$title}]\n{$message}";

        foreach ($channels as $ch) {
            $subEvents = array_map('trim', explode(',', (string)$ch['events']));
            if ($eventType !== 'test' && !in_array($eventType, $subEvents, true) && !in_array('all', $subEvents, true)) {
                continue;
            }
            $secret = CryptoVault::decrypt($ch['secret_enc'] ?? null) ?? '';
            if ($secret === '') continue;

            if ($ch['channel_type'] === 'telegram') {
                $url = 'https://api.telegram.org/bot' . rawurlencode($secret) . '/sendMessage';
                $payload = json_encode(['chat_id' => (string)$ch['target_id'], 'text' => $text]);
            } else {
                $url = $secret; // Slack Incoming Webhook URL
                $payload = json_encode(['text' => $text]);
            }
            $ok = $this->postJson($url, (string)$payload);
            if ($ok) $sent++; else $failed++;
        }
        return ['sent' => $sent, 'failed' => $failed];
    }

    public function addRule(array $data): int {
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Rule name required.');
        $trigger = in_array($data['trigger_type'] ?? '', ['zero_conv_clicks','ctit_repeat','high_fraud_rate'], true) ? $data['trigger_type'] : 'zero_conv_clicks';
        $action  = in_array($data['action_type'] ?? '', ['blacklist_sub1','alert_only','pause_offer'], true) ? $data['action_type'] : 'blacklist_sub1';
        $minClk  = max(1, (int)($data['min_clicks'] ?? 200));
        $maxConv = max(0, (int)($data['max_conversions'] ?? 0));
        $hours   = max(1, min(720, (int)($data['lookback_hours'] ?? 24)));

        $st = $this->db->prepare(
            "INSERT INTO automation_rules (name, trigger_type, min_clicks, max_conversions, lookback_hours, action_type, status)
             VALUES (?,?,?,?,?,?,'active')"
        );
        $st->execute([$name, $trigger, $minClk, $maxConv, $hours, $action]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Evaluate all active auto-optimization rules against recent click/conversion traffic.
     * Example: If sub1 has >= 200 clicks and <= 0 conversions in 24h -> auto-blacklist sub1 & alert admin.
     */
    public function evaluateRules(): array {
        $rules = $this->db->query("SELECT * FROM automation_rules WHERE status='active' ORDER BY id ASC")->fetchAll();
        $actionsTaken = [];
        $ctitSvc = new CtitFraudService($this->db);

        foreach ($rules as $rule) {
            $cutoff = date('Y-m-d H:i:s', time() - ((int)$rule['lookback_hours'] * 3600));

            if ($rule['trigger_type'] === 'zero_conv_clicks') {
                $minClicks = (int)$rule['min_clicks'];
                $maxConvs  = (int)$rule['max_conversions'];
                $sql = "SELECT cl.sub1, cl.affiliate_id, cl.offer_id,
                               COUNT(DISTINCT cl.id) AS click_cnt,
                               COUNT(DISTINCT cv.id) AS conv_cnt
                        FROM clicks cl
                        LEFT JOIN conversions cv ON cv.click_id = cl.click_id AND cv.status = 'approved'
                        WHERE cl.sub1 IS NOT NULL AND cl.sub1 != '' AND cl.created_at >= ?
                        GROUP BY cl.sub1, cl.affiliate_id, cl.offer_id
                        HAVING COUNT(DISTINCT cl.id) >= {$minClicks} AND COUNT(DISTINCT cv.id) <= {$maxConvs}
                        LIMIT 25";
                $st = $this->db->prepare($sql);
                $st->execute([$cutoff]);
                $matches = $st->fetchAll();

                foreach ($matches as $m) {
                    $sub1 = (string)$m['sub1'];
                    $detail = "Rule '{$rule['name']}': sub1={$sub1} had {$m['click_cnt']} clicks & {$m['conv_cnt']} convs in {$rule['lookback_hours']}h";

                    if ($rule['action_type'] === 'blacklist_sub1') {
                        // Avoid duplicating an existing active rule for the same pattern
                        $dup = $this->db->prepare("SELECT id FROM subid_blacklist WHERE param_name='sub1' AND pattern=? AND status='active' LIMIT 1");
                        $dup->execute([$sub1]);
                        if (!$dup->fetch()) {
                            $ctitSvc->addBlacklistEntry([
                                'scope_type' => !empty($m['affiliate_id']) ? 'affiliate' : 'global',
                                'scope_id'   => !empty($m['affiliate_id']) ? (int)$m['affiliate_id'] : null,
                                'param_name' => 'sub1',
                                'match_type' => 'exact',
                                'pattern'    => $sub1,
                                'action'     => 'block_click',
                                'reason'     => $detail,
                            ], 0, 'automation');
                        }
                    } elseif ($rule['action_type'] === 'pause_offer' && !empty($m['offer_id'])) {
                        $this->db->prepare("UPDATE offers SET status='paused' WHERE id=? AND status='active'")->execute([(int)$m['offer_id']]);
                    }

                    $this->sendAlert('auto_rule', 'Auto-Optimization Triggered', $detail);
                    $this->db->prepare("UPDATE automation_rules SET last_triggered_at=?, trigger_count=trigger_count+1 WHERE id=?")
                             ->execute([date('Y-m-d H:i:s'), (int)$rule['id']]);
                    $actionsTaken[] = ['rule_id' => (int)$rule['id'], 'sub1' => $sub1, 'action' => $rule['action_type'], 'detail' => $detail];
                }
            }
        }
        return $actionsTaken;
    }

    private function postJson(string $url, string $body): bool {
        if ($this->httpSender !== null) {
            $r = ($this->httpSender)($url, $body);
            return (bool)$r;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $resp !== false && $code >= 200 && $code < 300;
    }
}
