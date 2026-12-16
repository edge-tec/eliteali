<?php
/**
 * Enterprise Multi-Currency & FX Conversion Service.
 * Allows offers to run in EUR/GBP/CAD/AUD/BDT/etc. while settling affiliate balances in USD/USDT.
 */
class CurrencyService {

    private PDO $db;

    public function __construct(?PDO $pdo = null) {
        $this->db = $pdo ?? db();
    }

    public function listRates(): array {
        try {
            return $this->db->query("SELECT * FROM currency_rates ORDER BY currency_code ASC")->fetchAll();
        } catch (Exception $e) {
            return [['currency_code' => 'USD', 'symbol' => '$', 'rate_to_usd' => 1.0]];
        }
    }

    public function upsertRate(string $code, float $rateToUsd, string $symbol = '$'): void {
        $code = strtoupper(preg_replace('/[^A-Z]/', '', $code));
        if (strlen($code) < 3 || $rateToUsd <= 0) {
            throw new InvalidArgumentException('Valid 3-letter currency code and positive rate_to_usd required.');
        }
        $chk = $this->db->prepare("SELECT id FROM currency_rates WHERE currency_code=? LIMIT 1");
        $chk->execute([$code]);
        if ($chk->fetch()) {
            $this->db->prepare("UPDATE currency_rates SET rate_to_usd=?, symbol=?, updated_at=? WHERE currency_code=?")
                     ->execute([round($rateToUsd, 6), substr($symbol, 0, 8), date('Y-m-d H:i:s'), $code]);
        } else {
            $this->db->prepare("INSERT INTO currency_rates (currency_code, symbol, rate_to_usd, updated_at) VALUES (?,?,?,?)")
                     ->execute([$code, substr($symbol, 0, 8), round($rateToUsd, 6), date('Y-m-d H:i:s')]);
        }
    }

    public function getRateToUsd(string $code): float {
        $code = strtoupper(trim($code));
        if ($code === '' || $code === 'USD') return 1.0;
        try {
            $st = $this->db->prepare("SELECT rate_to_usd FROM currency_rates WHERE currency_code=? LIMIT 1");
            $st->execute([$code]);
            $r = $st->fetchColumn();
            return ($r !== false && (float)$r > 0) ? (float)$r : 1.0;
        } catch (Exception $e) {
            return 1.0;
        }
    }

    public function convertToUsd(float $amount, string $fromCurrency): float {
        return round($amount * $this->getRateToUsd($fromCurrency), 4);
    }

    public function convert(float $amount, string $fromCurrency, string $toCurrency): float {
        $usd = $this->convertToUsd($amount, $fromCurrency);
        $toRate = $this->getRateToUsd($toCurrency);
        return $toRate > 0 ? round($usd / $toRate, 4) : $usd;
    }
}
