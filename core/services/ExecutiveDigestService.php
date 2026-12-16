<?php
/**
 * ExecutiveDigestService — Daily Executive Summary Report (Telegram + Admin Notification).
 */
class ExecutiveDigestService
{
    private PDO $db;

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? db();
    }

    public function buildDailyMetrics(?string $date = null): array
    {
        $day = $date ?: date('Y-m-d', strtotime('-1 day'));
        $start = $day . ' 00:00:00';
        $end   = $day . ' 23:59:59';

        $clicks = 0; $unique = 0; $convs = 0; $payout = 0.0; $revenue = 0.0;
        $fraudTotal = 0; $fraudBlocked = 0; $pendingPay = 0.0; $pendingKyc = 0; $sslAlerts = 0;

        try {
            $st = $this->db->prepare("SELECT COUNT(*), SUM(CASE WHEN is_unique=1 THEN 1 ELSE 0 END) FROM clicks WHERE created_at BETWEEN ? AND ?");
            $st->execute([$start, $end]);
            [$clicks, $unique] = array_map('intval', $st->fetch(PDO::FETCH_NUM) ?: [0, 0]);
        } catch (Throwable $e) {}

        try {
            $st = $this->db->prepare("SELECT COUNT(*), COALESCE(SUM(payout),0), COALESCE(SUM(advertiser_payout),0) FROM conversions WHERE status='approved' AND created_at BETWEEN ? AND ?");
            $st->execute([$start, $end]);
            $r = $st->fetch(PDO::FETCH_NUM) ?: [0, 0, 0];
            $convs   = (int)$r[0];
            $payout  = (float)$r[1];
            $revenue = (float)$r[2];
        } catch (Throwable $e) {}

        try {
            $st = $this->db->prepare("SELECT COUNT(*), SUM(CASE WHEN action_taken='block' THEN 1 ELSE 0 END) FROM fraud_events WHERE created_at BETWEEN ? AND ?");
            $st->execute([$start, $end]);
            $r = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
            $fraudTotal   = (int)$r[0];
            $fraudBlocked = (int)$r[1];
        } catch (Throwable $e) {}

        try {
            $pendingPay = (float)$this->db->query("SELECT COALESCE(SUM(amount),0) FROM payment_requests WHERE status='pending'")->fetchColumn();
        } catch (Throwable $e) {}

        try {
            $pendingKyc = (int)$this->db->query("SELECT COUNT(*) FROM affiliate_kyc_submissions WHERE status='pending'")->fetchColumn();
        } catch (Throwable $e) {}

        try {
            $sslAlerts = (int)$this->db->query("SELECT COUNT(*) FROM domain_health_checks WHERE health_status IN ('warning','critical')")->fetchColumn();
        } catch (Throwable $e) {}

        $profit = round($revenue - $payout, 2);
        $margin = $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0.0;
        $cr     = $clicks > 0 ? round(($convs / $clicks) * 100, 2) : 0.0;

        return [
            'date'          => $day,
            'clicks'        => $clicks,
            'unique_clicks' => $unique,
            'conversions'   => $convs,
            'cr_pct'        => $cr,
            'revenue'       => round($revenue, 2),
            'payout'        => round($payout, 2),
            'net_profit'    => $profit,
            'margin_pct'    => $margin,
            'fraud_checked' => $fraudTotal,
            'fraud_blocked' => $fraudBlocked,
            'pending_pay'   => round($pendingPay, 2),
            'pending_kyc'   => $pendingKyc,
            'ssl_alerts'    => $sslAlerts,
        ];
    }

    public function formatSummaryText(array $m): string
    {
        $site = function_exists('setting') ? setting('site_name', 'eliteali.com') : 'eliteali.com';
        return "[{$site}] Daily Executive Digest ({$m['date']})\n"
             . "Clicks: " . number_format($m['clicks']) . " (" . number_format($m['unique_clicks']) . " unique)\n"
             . "Conversions: " . number_format($m['conversions']) . " (CR {$m['cr_pct']}%)\n"
             . "Revenue: $" . number_format($m['revenue'], 2) . " | Payout: $" . number_format($m['payout'], 2) . "\n"
             . "Net Profit: $" . number_format($m['net_profit'], 2) . " (Margin {$m['margin_pct']}%)\n"
             . "Fraud Blocked: " . number_format($m['fraud_blocked']) . " / " . number_format($m['fraud_checked']) . "\n"
             . "Pending Payouts: $" . number_format($m['pending_pay'], 2) . " | Pending KYC: {$m['pending_kyc']} | Domain/SSL Alerts: {$m['ssl_alerts']}";
    }

    public function dispatchDailyDigest(?string $date = null): array
    {
        $m = $this->buildDailyMetrics($date);
        $text = $this->formatSummaryText($m);
        $sentTo = 0;

        try {
            $admins = $this->db->query("SELECT id FROM users WHERE role='admin' AND status='active'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($admins as $aid) {
                if (function_exists('notify')) {
                    notify((int)$aid, "Daily Executive Digest ({$m['date']})", $text, 'info', '/admin/analytics');
                    $sentTo++;
                }
                if (function_exists('sendManagerTelegramAlert')) {
                    sendManagerTelegramAlert((int)$aid, "Daily Executive Digest ({$m['date']})", $text);
                }
            }
        } catch (Throwable $e) {}

        return ['ok' => true, 'metrics' => $m, 'notified_admins' => $sentTo];
    }
}
