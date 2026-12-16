<?php
require_once __DIR__ . '/../../core/services/TargetingService.php';
require_once __DIR__ . '/../../core/services/CtitFraudService.php';
require_once __DIR__ . '/../../core/services/PayoutTierService.php';

$db = db();
$offers = $db->query("SELECT id, name, geo_targets, device_targets, os_targets, browser_targets, language_targets, language_exclude, isp_targets, schedule_start_at, schedule_end_at, schedule_timezone, dayparting_json, schedule_override, status FROM offers ORDER BY id DESC LIMIT 200")->fetchAll();

$simResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $offerId = (int)($_POST['offer_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM offers WHERE id=? LIMIT 1");
    $st->execute([$offerId]);
    $offer = $st->fetch();
    if ($offer) {
        $visitor = [
            'country'         => strtoupper(trim((string)($_POST['country'] ?? 'US'))),
            'device'          => strtolower(trim((string)($_POST['device'] ?? 'mobile'))),
            'os'              => trim((string)($_POST['os'] ?? 'iOS')),
            'browser'         => trim((string)($_POST['browser'] ?? 'Safari')),
            'accept_language' => trim((string)($_POST['accept_language'] ?? 'en-US,en;q=0.9')),
            'isp'             => trim((string)($_POST['isp'] ?? '')),
        ];
        $targetEval = TargetingService::evaluate($offer, $visitor);
        $subCheck = (new CtitFraudService($db))->checkSubIdBlacklist(
            ['sub1' => trim((string)($_POST['sub1'] ?? ''))],
            ['offer_id' => $offerId, 'affiliate_id' => (int)($_POST['affiliate_id'] ?? 0) ?: null]
        );
        $lpChoice = (new PayoutTierService($db))->selectWeightedLandingPage($offerId);
        $tierRes  = !empty($_POST['affiliate_id'])
            ? (new PayoutTierService($db))->resolveTieredPayout($offerId, (int)$_POST['affiliate_id'])
            : ['matched' => false, 'payout' => null];

        $simResult = [
            'offer'      => $offer,
            'targeting'  => $targetEval,
            'subid'      => $subCheck,
            'landing_lp' => $lpChoice,
            'tier'       => $tierRes,
            'imp_pixel'  => rtrim(SITE_URL, '/') . '/track/impression.php?offer_id=' . $offerId . '&aff_id=' . ((int)($_POST['affiliate_id'] ?? 1)),
            'pb_sample'  => rtrim(SITE_URL, '/') . '/postback/?click_id={click_id}&payout=' . (float)$offer['revenue'] . (!empty($offer['postback_token']) ? '&token=' . $offer['postback_token'] : ''),
        ];
    }
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Live Tracking &amp; Postback Debugger</h1>
    <p>Simulate visitor targeting, DST dayparting, Sub-ID blacklist, A/B landing page weights, and dynamic payout tiers in real time.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Simulate Click &amp; Attribution Pipeline</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <div class="form-row">
        <div class="form-group">
          <label>Offer *</label>
          <select name="offer_id" class="form-select" required>
            <?php foreach ($offers as $o): ?><option value="<?= (int)$o['id'] ?>" <?= (int)($_POST['offer_id'] ?? 0) === (int)$o['id'] ? 'selected' : '' ?>>#<?= (int)$o['id'] ?> — <?= e($o['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Country (ISO)</label><input type="text" name="country" class="form-control" value="<?= e($_POST['country'] ?? 'US') ?>"></div>
        <div class="form-group">
          <label>Device</label>
          <select name="device" class="form-select">
            <?php foreach (['mobile','desktop','tablet'] as $d): ?><option value="<?= $d ?>" <?= ($_POST['device'] ?? 'mobile') === $d ? 'selected' : '' ?>><?= ucfirst($d) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>OS</label><input type="text" name="os" class="form-control" value="<?= e($_POST['os'] ?? 'iOS') ?>"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Browser</label><input type="text" name="browser" class="form-control" value="<?= e($_POST['browser'] ?? 'Safari') ?>"></div>
        <div class="form-group"><label>Accept-Language</label><input type="text" name="accept_language" class="form-control" value="<?= e($_POST['accept_language'] ?? 'en-US,en;q=0.9') ?>"></div>
        <div class="form-group"><label>ISP / ASN</label><input type="text" name="isp" class="form-control" value="<?= e($_POST['isp'] ?? '') ?>" placeholder="Verizon / AS7922"></div>
        <div class="form-group"><label>Test Sub1 &amp; Affiliate ID</label><div style="display:flex;gap:6px"><input type="text" name="sub1" class="form-control" value="<?= e($_POST['sub1'] ?? '') ?>" placeholder="sub1"><input type="number" name="affiliate_id" class="form-control" style="max-width:90px" value="<?= e($_POST['affiliate_id'] ?? '') ?>" placeholder="Aff ID"></div></div>
      </div>
      <button type="submit" class="btn btn-primary btn-sm">Run Live Simulation</button>
    </form>
  </div>
</div>

<?php if ($simResult): ?>
<div class="card">
  <div class="card-header"><span class="card-title">Diagnostic Result — Offer #<?= (int)$simResult['offer']['id'] ?> (<?= e($simResult['offer']['name']) ?>)</span></div>
  <div class="card-body">
    <div class="stats-grid" style="margin-bottom:16px">
      <div class="stat-card"><div class="stat-label">Targeting &amp; Schedule</div><div class="stat-value" style="font-size:18px"><?= $simResult['targeting']['eligible'] ? 'PASS (Eligible)' : 'BLOCKED: ' . e($simResult['targeting']['reason']) ?></div></div>
      <div class="stat-card"><div class="stat-label">Sub-ID Blacklist</div><div class="stat-value" style="font-size:18px"><?= $simResult['subid']['matched'] ? 'MATCHED (' . e($simResult['subid']['action']) . ')' : 'CLEAN' ?></div></div>
      <div class="stat-card"><div class="stat-label">A/B Selected LP</div><div class="stat-value" style="font-size:14px"><?= $simResult['landing_lp'] ? e($simResult['landing_lp']['name']) . ' (w:' . (int)$simResult['landing_lp']['weight'] . ')' : 'Default Offer URL' ?></div></div>
      <div class="stat-card"><div class="stat-label">Dynamic Payout Tier</div><div class="stat-value" style="font-size:16px"><?= $simResult['tier']['matched'] ? formatMoney((float)$simResult['tier']['payout']) : 'Base: ' . formatMoney((float)$simResult['offer']['payout']) ?></div></div>
    </div>
    <div class="form-group">
      <label>View-Through Impression Pixel (1x1 GIF)</label>
      <input type="text" class="form-control mono" readonly value="<?= e('<img src="' . $simResult['imp_pixel'] . '" width="1" height="1" alt="" />') ?>" onclick="this.select()">
    </div>
    <div class="form-group">
      <label>Verified S2S Postback URL Template</label>
      <input type="text" class="form-control mono" readonly value="<?= e($simResult['pb_sample']) ?>" onclick="this.select()">
    </div>
  </div>
</div>
<?php endif; ?>
