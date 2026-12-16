<?php
require_once __DIR__ . '/../../core/migrations/v20261121_01_phase5_ad_pixels_impressions_ab_tiers.php';
require_once __DIR__ . '/../../core/migrations/v20261121_02_phase5_currency_feeds_alerts_automation.php';
require_once __DIR__ . '/../../core/services/OfferFeedService.php';
require_once __DIR__ . '/../../core/services/CurrencyService.php';
require_once __DIR__ . '/../../core/services/PayoutTierService.php';
try { run_migration_v20261121_01(); run_migration_v20261121_02(); } catch (Exception $e) {}

$db = db();
$feedSvc = new OfferFeedService($db);
$currSvc = new CurrencyService($db);
$tierSvc = new PayoutTierService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    try {
        if ($act === 'add_feed') {
            $feedSvc->createFeed($_POST);
            flash('success', 'Offer feed configured (API key encrypted).');
        } elseif ($act === 'sync_feed') {
            $res = $feedSvc->syncFeed((int)($_POST['id'] ?? 0));
            flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? "Synced {$res['imported']} offer(s) from feed." : ($res['error'] ?? 'Sync failed'));
        } elseif ($act === 'save_rate') {
            $currSvc->upsertRate((string)($_POST['currency_code'] ?? ''), (float)($_POST['rate_to_usd'] ?? 1), (string)($_POST['symbol'] ?? '$'));
            flash('success', 'Currency FX rate saved.');
        } elseif ($act === 'add_tier') {
            $tierSvc->addTier(
                (int)($_POST['offer_id'] ?? 0),
                !empty($_POST['affiliate_id']) ? (int)$_POST['affiliate_id'] : null,
                (int)($_POST['min_conversions'] ?? 50),
                (float)($_POST['payout_amount'] ?? 0),
                (string)($_POST['period_type'] ?? 'monthly')
            );
            flash('success', 'Dynamic volume payout tier added.');
        } elseif ($act === 'delete_tier') {
            $db->prepare("DELETE FROM payout_tiers WHERE id=?")->execute([(int)($_POST['id'] ?? 0)]);
            flash('success', 'Payout tier deleted.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('/admin/offer-feeds');
}

$feeds = $db->query("SELECT * FROM offer_feeds ORDER BY id DESC")->fetchAll();
$rates = $currSvc->listRates();
$tiers = $db->query("SELECT t.*, o.name AS offer_name, u.username AS aff_name FROM payout_tiers t LEFT JOIN offers o ON o.id=t.offer_id LEFT JOIN users u ON u.id=t.affiliate_id ORDER BY t.id DESC LIMIT 100")->fetchAll();
$offers = $db->query("SELECT id, name FROM offers ORDER BY name ASC")->fetchAll();
$affiliates = $db->query("SELECT id, username FROM users WHERE role='affiliate' ORDER BY username ASC")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Offer Feeds, Multi-Currency FX &amp; Dynamic Payout Tiers</h1>
    <p>Sync external network offers (Everflow/Affise/Tune/JSON), manage FX rates, and configure volume-based payout bumps.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Add Demand / Offer Feed API (CPAPI)</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="add_feed">
      <div class="form-row">
        <div class="form-group"><label>Feed Name</label><input type="text" name="name" class="form-control" placeholder="e.g. Affise Partner Feed" required></div>
        <div class="form-group">
          <label>Network Format</label>
          <select name="network_type" class="form-select">
            <option value="everflow">Everflow</option>
            <option value="affise">Affise</option>
            <option value="tune">Tune / HasOffers</option>
            <option value="generic_json">Generic JSON</option>
          </select>
        </div>
        <div class="form-group"><label>API Endpoint URL</label><input type="url" name="api_url" class="form-control" placeholder="https://api.network.com/v3/offers" required></div>
        <div class="form-group"><label>API Key (Encrypted)</label><input type="password" name="api_key" class="form-control"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Network Margin (%)</label><input type="number" step="0.5" name="default_margin_pct" class="form-control" value="20"></div>
        <div class="form-group" style="display:flex;align-items:center;gap:8px;padding-top:24px"><label><input type="checkbox" name="auto_activate" value="1"> Auto-activate imported offers</label></div>
        <div class="form-group" style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary btn-sm">Add Feed</button></div>
      </div>
    </form>
  </div>
  <?php if (!empty($feeds)): ?>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Name</th><th>Format</th><th>Margin</th><th>Last Sync</th><th>Offers</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($feeds as $f): ?>
        <tr>
          <td class="fw-600"><?= e($f['name']) ?></td>
          <td><span class="badge badge-info"><?= e($f['network_type']) ?></span></td>
          <td class="mono"><?= (float)$f['default_margin_pct'] ?>%</td>
          <td style="font-size:12px"><?= e($f['last_synced_at'] ?: 'Never') ?></td>
          <td class="mono"><?= (int)$f['last_sync_count'] ?></td>
          <td>
            <form method="POST" style="margin:0"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="sync_feed"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="btn btn-success btn-xs">Sync Now</button></form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(380px,1fr));gap:20px">
  <div class="card">
    <div class="card-header"><span class="card-title">Multi-Currency FX Rates (to USD)</span></div>
    <div class="card-body">
      <form method="POST" style="display:flex;gap:8px;margin-bottom:14px">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="save_rate">
        <input type="text" name="currency_code" class="form-control" placeholder="EUR" maxlength="6" style="width:76px" required>
        <input type="text" name="symbol" class="form-control" placeholder="€" maxlength="4" style="width:54px" required>
        <input type="number" step="0.000001" name="rate_to_usd" class="form-control" placeholder="1.085" required>
        <button type="submit" class="btn btn-primary btn-sm">Save</button>
      </form>
      <table class="data-table">
        <thead><tr><th>Code</th><th>Symbol</th><th>1 Unit = USD</th></tr></thead>
        <tbody>
          <?php foreach ($rates as $rt): ?>
          <tr><td class="mono fw-600"><?= e($rt['currency_code']) ?></td><td><?= e($rt['symbol']) ?></td><td class="mono">$<?= number_format((float)$rt['rate_to_usd'], 6) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><span class="card-title">Dynamic Volume Payout Tiers</span></div>
    <div class="card-body">
      <form method="POST" style="margin-bottom:14px">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="add_tier">
        <div class="form-row">
          <div class="form-group">
            <label>Offer</label>
            <select name="offer_id" class="form-select" required>
              <?php foreach ($offers as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Affiliate (Optional)</label>
            <select name="affiliate_id" class="form-select">
              <option value="">All Affiliates</option>
              <?php foreach ($affiliates as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['username']) ?></option><?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Min Convs</label><input type="number" name="min_conversions" class="form-control" value="100" min="1" required></div>
          <div class="form-group"><label>New Payout ($)</label><input type="number" step="0.01" name="payout_amount" class="form-control" required></div>
          <div class="form-group">
            <label>Period</label>
            <select name="period_type" class="form-select"><option value="monthly">Monthly</option><option value="daily">Daily</option><option value="lifetime">Lifetime</option></select>
          </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Add Tier</button>
      </form>
      <table class="data-table">
        <thead><tr><th>Offer</th><th>Aff</th><th>Threshold</th><th>Payout</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($tiers as $t): ?>
          <tr>
            <td><?= e($t['offer_name'] ?? '#' . $t['offer_id']) ?></td>
            <td><?= e($t['aff_name'] ?: 'All') ?></td>
            <td class="mono">&ge;<?= (int)$t['min_conversions'] ?> (<?= e($t['period_type']) ?>)</td>
            <td class="mono text-success fw-600"><?= formatMoney((float)$t['payout_amount']) ?></td>
            <td><form method="POST" style="margin:0"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="delete_tier"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn btn-danger btn-xs">Del</button></form></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
