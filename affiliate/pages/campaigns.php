<?php
$db = db();
$affId = $user['id'];
$siteUrl = SITE_URL;

// revshare_percentage may be absent on legacy installs — try the full SELECT first and fall back
// to a query without the RevShare columns if those don't exist yet.
$baseSelect = "SELECT c.*, o.name as offer_name, o.payout as offer_payout, o.payout_type, %s, o.geo_targets, o.device_targets, o.tracking_url, u.username as advertiser_name,
    (SELECT COUNT(*) FROM clicks cl WHERE cl.campaign_id=c.id AND DATE(cl.created_at)=CURDATE()) as clicks_today,
    (SELECT COUNT(*) FROM conversions cv WHERE cv.campaign_id=c.id AND cv.status!='auto_hidden' AND DATE(cv.created_at)=CURDATE()) as convs_today,
    (SELECT COALESCE(SUM(cv.payout),0) FROM conversions cv WHERE cv.campaign_id=c.id AND cv.status='approved') as total_earned
    FROM campaigns c JOIN offers o ON c.offer_id=o.id LEFT JOIN users u ON o.advertiser_id=u.id WHERE c.affiliate_id=? ORDER BY c.created_at DESC";
try {
    $campaigns = $db->prepare(sprintf($baseSelect, "o.revenue as offer_revenue, o.revshare_percentage as offer_revshare_percentage"));
    $campaigns->execute([$affId]);
    $campaigns = $campaigns->fetchAll();
} catch (PDOException $e) {
    $campaigns = $db->prepare(sprintf($baseSelect, "0 as offer_revenue, 0 as offer_revshare_percentage"));
    $campaigns->execute([$affId]);
    $campaigns = $campaigns->fetchAll();
}

// Per-affiliate per-offer payout overrides + this affiliate's payout modifier %
// (matches the precedence in core/tracker.php so cards show what they will actually earn)
$affPayoutOverrides = [];
try {
    if ($campaigns) {
        $offerIds = array_unique(array_map(fn($c) => (int)$c['offer_id'], $campaigns));
        $ph = implode(',', array_fill(0, count($offerIds), '?'));
        $ovS = $db->prepare("SELECT offer_id, custom_payout FROM affiliate_payout_overrides WHERE affiliate_id=? AND offer_id IN ($ph)");
        $ovS->execute(array_merge([$affId], $offerIds));
        foreach ($ovS->fetchAll() as $r) $affPayoutOverrides[(int)$r['offer_id']] = (float)$r['custom_payout'];
    }
} catch (Exception $e) {}
$affPayoutModifier = 0.0;
try {
    $modS = $db->prepare("SELECT payout_modifier FROM users WHERE id=? LIMIT 1");
    $modS->execute([$affId]);
    $affPayoutModifier = (float)($modS->fetchColumn() ?: 0);
} catch (Exception $e) {}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>My Campaigns</h1>
    <p>Your active offer campaigns and tracking links.</p>
  </div>
  <a href="/affiliate/offers" class="btn btn-primary">Browse More Offers</a>
</div>

<?php if (empty($campaigns)): ?>
<div class="empty-state" style="padding:80px">
  <svg viewBox="0 0 64 64" width="64" height="64"><circle cx="32" cy="32" r="30" fill="none" stroke="currentColor" stroke-width="1.5"/><path fill="none" stroke="currentColor" stroke-width="1.5" d="M22 32h20M32 22v20"/></svg>
  <h3>No campaigns yet</h3>
  <p>Browse offers and start running campaigns to see your tracking links here.</p>
  <a href="/affiliate/offers" class="btn btn-primary" style="margin-top:16px">Browse Offers</a>
</div>
<?php else: ?>
<div style="display:flex;flex-direction:column;gap:16px">
  <?php foreach ($campaigns as $cam): ?>
  <?php
  // Affiliate-specific override > campaign custom payout > offer default; modifier always applied.
  // RevShare offers ignore the fixed-dollar payout and show the percentage instead.
  $isRev       = (($cam['payout_type'] ?? '') === 'RevShare');
  $rsPct       = validateRevSharePercentage($cam['offer_revshare_percentage'] ?? 0);
  $rsPreview   = $isRev ? calculateRevSharePayout((float)($cam['offer_revenue'] ?? 0), $rsPct) : 0.0;
  $hasOverride = isset($affPayoutOverrides[(int)$cam['offer_id']]);
  $basePayout  = $hasOverride
      ? $affPayoutOverrides[(int)$cam['offer_id']]
      : (float)($cam['custom_payout'] ?? $cam['offer_payout']);
  $payout = $basePayout * (1 + $affPayoutModifier / 100);
  $trackLink = getTrackingDomain() . '/go/' . $cam['id'];
  ?>
  <div class="card">
    <div style="padding:20px">
      <div style="display:flex;align-items:start;justify-content:space-between;flex-wrap:wrap;gap:12px">
        <div style="flex:1">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:6px">
            <h3 style="font-size:16px;font-weight:700"><?= e($cam['offer_name']) ?></h3>
            <span class="badge badge-<?= e($cam['status']) ?>"><?= e($cam['status']) ?></span>
          </div>
          <div style="display:flex;gap:16px;font-size:12px;color:var(--text-muted)">
            <span><?= e($cam['advertiser_name'] ?? 'Admin') ?></span>
            <span><?= e($cam['payout_type']) ?></span>
            <?php if ($cam['geo_targets']): ?><span>GEO: <?= e($cam['geo_targets']) ?></span><?php endif; ?>
          </div>
        </div>
        <div style="text-align:right">
          <?php if ($isRev): ?>
            <div style="font-size:22px;font-weight:800;color:var(--green)"><?= $rsPreview > 0 ? formatMoney($rsPreview) : 'RevShare' ?></div>
            <div style="font-size:11px;color:var(--text-muted)">RevShare payout</div>
          <?php else: ?>
            <div style="font-size:24px;font-weight:800;color:var(--green)"><?= formatMoney($payout) ?></div>
            <div style="font-size:11px;color:var(--text-muted)">per conversion</div>
            <?php if ($hasOverride): ?>
              <div style="font-size:10px;color:var(--purple-light);font-weight:700;margin-top:2px">⭐ Custom Rate</div>
            <?php elseif ($affPayoutModifier != 0): ?>
              <div style="font-size:10px;color:var(--text-muted);margin-top:2px">
                base <?= formatMoney($cam['custom_payout'] ?? $cam['offer_payout']) ?>
                <span style="color:<?= $affPayoutModifier > 0 ? 'var(--green)' : 'var(--red)' ?>">(<?= $affPayoutModifier > 0 ? '+' : '' ?><?= number_format($affPayoutModifier, 1) ?>%)</span>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>

      <!-- Quick Stats -->
      <div style="display:flex;gap:16px;margin:16px 0;padding:12px;background:var(--bg-secondary);border-radius:8px">
        <div style="text-align:center;flex:1">
          <div style="font-size:20px;font-weight:700"><?= number_format($cam['clicks_today']) ?></div>
          <div style="font-size:11px;color:var(--text-muted)">Clicks Today</div>
        </div>
        <div style="border-left:1px solid var(--border);flex:1;text-align:center">
          <div style="font-size:20px;font-weight:700"><?= number_format($cam['convs_today']) ?></div>
          <div style="font-size:11px;color:var(--text-muted)">Conversions Today</div>
        </div>
        <div style="border-left:1px solid var(--border);flex:1;text-align:center">
          <div style="font-size:20px;font-weight:700;color:var(--green)"><?= formatMoney($cam['total_earned']) ?></div>
          <div style="font-size:11px;color:var(--text-muted)">Total Earned</div>
        </div>
      </div>

      <!-- Tracking Link -->
      <?php if ($cam['status'] === 'active'): ?>
      <?php
        // Check if a short URL already exists for this tracking link
        $shortEntry = null;
        try {
            $ss = $db->prepare("SELECT * FROM short_urls WHERE affiliate_id=? AND original_url=? LIMIT 1");
            $ss->execute([$affId, $trackLink]);
            $shortEntry = $ss->fetch() ?: null;
        } catch (Exception $e) {}
      ?>
      <div>
        <label style="font-size:12px;color:var(--text-muted);font-weight:500;margin-bottom:6px;display:block">Your Tracking Link</label>
        <div class="copy-field">
          <input type="text" id="link_<?= $cam['id'] ?>" class="form-control" value="<?= e($trackLink) ?>" readonly>
          <button class="btn btn-secondary" data-copy="link_<?= $cam['id'] ?>">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
            Copy
          </button>
          <?php if (setting('shroolink_api_key')): ?>
          <form method="POST" action="/affiliate/shortener" style="display:inline">
            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
            <input type="hidden" name="url" value="<?= e($trackLink) ?>">
            <button type="submit" class="btn btn-secondary" title="Shorten this link">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
              Shorten
            </button>
          </form>
          <?php endif; ?>
        </div>
        <?php if ($shortEntry): ?>
        <div style="margin-top:8px">
          <label style="font-size:11px;color:var(--text-muted)">Short URL:</label>
          <div class="copy-field" style="margin-top:4px">
            <input type="text" id="short_<?= $cam['id'] ?>" class="form-control" style="font-size:12px" value="<?= e($shortEntry['short_url']) ?>" readonly>
            <button class="btn btn-secondary btn-xs" data-copy="short_<?= $cam['id'] ?>">Copy</button>
          </div>
        </div>
        <?php endif; ?>
        <div style="font-size:11px;color:var(--text-muted);margin-top:6px">
          Clean URL — use the <a href="/affiliate/offers" style="color:var(--primary)">Link Builder</a> on the offer card to add custom sub/aff/click parameters.
        </div>
      </div>
      <?php elseif ($cam['status'] === 'pending'): ?>
      <div class="alert alert-warning" style="margin-top:0">Your application is pending admin approval.</div>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
