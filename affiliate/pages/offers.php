<?php
$db = db();
$affId = $user['id'];
$search = trim($_GET['q'] ?? '');
$category = $_GET['cat'] ?? '';
$geo = $_GET['geo'] ?? '';
$favOnly = (($_GET['fav'] ?? '') === '1');

// Lazy-create affiliate_favorite_offers table
try {
    $db->exec("CREATE TABLE IF NOT EXISTS affiliate_favorite_offers (
        affiliate_id INT NOT NULL,
        offer_id INT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (affiliate_id, offer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Exception $e) {}

// AJAX endpoint for short link generation
if (($_GET['ajax'] ?? '') === 'shorten' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    if (!verifyCsrf($_POST['csrf'] ?? '')) { echo json_encode(['error' => 'CSRF — please reload the page']); exit; }
    $url = trim($_POST['url'] ?? '');
    if (!filter_var($url, FILTER_VALIDATE_URL)) { echo json_encode(['error' => 'Invalid URL']); exit; }
    if (!setting('shroolink_api_key', '')) { echo json_encode(['error' => 'URL shortener not configured. Ask admin to set the shroo.link API key in Settings.']); exit; }
    try {
        $existing = $db->prepare("SELECT short_url FROM short_urls WHERE affiliate_id=? AND original_url=? LIMIT 1");
        $existing->execute([$affId, $url]);
        $already = $existing->fetchColumn();
        if ($already) { echo json_encode(['short' => $already, 'cached' => true]); exit; }
        $short = shortenUrl($url, $affId);
        if ($short) {
            echo json_encode(['short' => $short]);
        } else {
            $err = function_exists('shortenUrlLastError') ? shortenUrlLastError() : '';
            echo json_encode(['error' => $err ?: 'Shortener API returned no short URL — check the API key and that shroo.link is reachable from this server']);
        }
    } catch (Exception $e) { echo json_encode(['error' => $e->getMessage()]); }
    exit;
}

// Request to join offer / Toggle favorite
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $postAction = $_POST['action'] ?? '';
    $offerId = (int)($_POST['offer_id'] ?? 0);
    if ($postAction === 'toggle_fav' && $offerId > 0) {
        try {
            $chk = $db->prepare("SELECT 1 FROM affiliate_favorite_offers WHERE affiliate_id=? AND offer_id=?");
            $chk->execute([$affId, $offerId]);
            if ($chk->fetch()) {
                $db->prepare("DELETE FROM affiliate_favorite_offers WHERE affiliate_id=? AND offer_id=?")->execute([$affId, $offerId]);
            } else {
                $db->prepare("INSERT IGNORE INTO affiliate_favorite_offers (affiliate_id, offer_id) VALUES (?,?)")->execute([$affId, $offerId]);
            }
        } catch (Exception $e) {}
        $qs = $_SERVER['QUERY_STRING'] ? ('?' . $_SERVER['QUERY_STRING']) : '';
        redirect('/affiliate/offers' . $qs);
    }
    // Check if campaign already exists
    $s = $db->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=?");
    $s->execute([$offerId, $affId]);
    if ($s->fetch()) {
        flash('warning', 'You are already running this offer.');
    } else {
        $s = $db->prepare("SELECT * FROM offers WHERE id=? AND status='active'");
        $s->execute([$offerId]);
        $offer = $s->fetch();
        if ($offer) {
            $status = $offer['require_approval'] ? 'pending' : 'active';
            $db->prepare("INSERT INTO campaigns (offer_id, affiliate_id, status) VALUES (?,?,?)")->execute([$offerId, $affId, $status]);
            if ($status === 'active') {
                flash('success', 'You are now running "' . $offer['name'] . '"!');
            } else {
                flash('info', 'Application submitted! Waiting for admin approval.');
                // Notify affiliate by email that their request was received
                try {
                    $reqUser = $db->prepare("SELECT * FROM users WHERE id=?"); $reqUser->execute([$affId]); $reqUser = $reqUser->fetch();
                    if ($reqUser) Mailer::sendOfferApprovalRequest($reqUser, $offer);
                } catch (Exception $e) {}
            }
        }
    }
    redirect('/affiliate/offers');
}

// Get user's campaigns
$myCampaignsStmt = $db->prepare("SELECT id, offer_id, status FROM campaigns WHERE affiliate_id=?");
$myCampaignsStmt->execute([$affId]);
$myCampaigns = [];
foreach ($myCampaignsStmt->fetchAll() as $c) $myCampaigns[(int)$c['offer_id']] = ['id' => (int)$c['id'], 'status' => $c['status']];
$myOfferIds = array_keys($myCampaigns);

// Today's clicks per campaign (for "X clicks today" status)
$clicksToday = [];
try {
    $cstmt = $db->prepare("SELECT campaign_id, COUNT(*) c FROM clicks WHERE affiliate_id=? AND DATE(created_at)=CURDATE() GROUP BY campaign_id");
    $cstmt->execute([$affId]);
    foreach ($cstmt->fetchAll() as $r) $clicksToday[(int)$r['campaign_id']] = (int)$r['c'];
} catch (Exception $e) {}

// Landing pages by offer
$lpByOffer = [];
try {
    foreach ($db->query("SELECT id, offer_id, name, url, is_default FROM offer_landing_pages ORDER BY offer_id, is_default DESC, sort_order ASC, id ASC")->fetchAll() as $lp) {
        $lpByOffer[(int)$lp['offer_id']][] = ['id' => (int)$lp['id'], 'name' => $lp['name'], 'url' => $lp['url'], 'is_default' => (int)$lp['is_default']];
    }
} catch (Exception $e) {}

// Tracking domains (admin-configured, type=tracking, active). Default = SITE_URL host.
$siteHost = parse_url(SITE_URL, PHP_URL_HOST) ?: $_SERVER['HTTP_HOST'] ?? 'localhost';
$trackingDomains = [['domain' => $siteHost, 'label' => $siteHost . ' — (Default)', 'is_default' => 1]];
try {
    foreach ($db->query("SELECT domain FROM domains WHERE type='tracking' AND status='active' ORDER BY domain")->fetchAll() as $d) {
        if ($d['domain'] === $siteHost) continue;
        $trackingDomains[] = ['domain' => $d['domain'], 'label' => $d['domain'], 'is_default' => 0];
    }
} catch (Exception $e) {}

// Existing short URLs for this affiliate (for instant display)
$shortByOriginal = [];
try {
    $sstmt = $db->prepare("SELECT original_url, short_url FROM short_urls WHERE affiliate_id=? ORDER BY id DESC LIMIT 200");
    $sstmt->execute([$affId]);
    foreach ($sstmt->fetchAll() as $r) {
        if (!isset($shortByOriginal[$r['original_url']])) $shortByOriginal[$r['original_url']] = $r['short_url'];
    }
} catch (Exception $e) {}

// Categories
$cats = $db->query("SELECT DISTINCT category FROM offers WHERE status='active' AND category != '' ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);

// Load affiliate's favorited offer IDs
$favOfferIds = [];
try {
    $fs = $db->prepare("SELECT offer_id FROM affiliate_favorite_offers WHERE affiliate_id=?");
    $fs->execute([$affId]);
    $favOfferIds = array_map('intval', $fs->fetchAll(PDO::FETCH_COLUMN));
} catch (Exception $e) {}
$favOfferSet = array_flip($favOfferIds);

// Build query — admins see all offers including private
$where = ["o.status='active'"];
if ($user['role'] !== 'admin') {
    $where[] = "o.visibility='public'";
}
$params = [];
if ($favOnly) {
    if (!empty($favOfferIds)) {
        $fph = implode(',', array_fill(0, count($favOfferIds), '?'));
        $where[] = "o.id IN ($fph)";
        $params = array_merge($params, $favOfferIds);
    } else {
        $where[] = "1=0";
    }
}
if ($search) { $where[] = '(o.name LIKE ? OR o.description LIKE ?)'; $params[] = "%$search%"; $params[] = "%$search%"; }
if ($category) { $where[] = 'o.category=?'; $params[] = $category; }
if ($geo) { $where[] = '(o.geo_targets=\'\' OR o.geo_targets IS NULL OR o.geo_targets LIKE ?)'; $params[] = "%$geo%"; }
$whereStr = implode(' AND ', $where);

$offers = $db->prepare("SELECT o.*, u.username as advertiser_name,
    (SELECT COUNT(*) FROM campaigns WHERE offer_id=o.id AND status='active') as affiliates_running,
    (SELECT COUNT(*) FROM clicks WHERE offer_id=o.id AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) as clicks_30d,
    (SELECT COUNT(*) FROM conversions WHERE offer_id=o.id AND status='approved' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) as convs_30d,
    (SELECT COALESCE(SUM(payout),0) FROM conversions WHERE offer_id=o.id AND status='approved' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) as payout_30d,
    (SELECT COUNT(*) FROM conversions WHERE offer_id=o.id AND status NOT IN ('rejected','auto_hidden') AND DATE(created_at)=CURDATE()) as convs_today
    FROM offers o LEFT JOIN users u ON o.advertiser_id=u.id WHERE $whereStr ORDER BY o.created_at DESC");
$offers->execute($params);
$offers = $offers->fetchAll();

// Resolve the effective payout this affiliate sees on each offer:
//   payout = (affiliate_payout_override OR offer.payout) × (1 + payout_modifier/100)
// Same precedence as the tracker, minus country/device/os rules (those depend on click context).
$affPayoutOverrides = [];
try {
    if ($offers) {
        $offerIds = array_map(fn($o) => (int)$o['id'], $offers);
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
    <h1>Browse Offers</h1>
    <p>Find offers to promote and start earning commissions.</p>
  </div>
</div>

<!-- Filters -->
<div class="card" style="margin-bottom:20px">
  <div class="card-body" style="padding:16px">
    <form method="GET" class="filter-bar">
      <div class="search-box flex-1">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
        <input type="text" name="q" class="form-control" placeholder="Search offers..." value="<?= e($search) ?>" style="padding-left:32px">
      </div>
      <select name="cat" class="form-select" style="width:160px">
        <option value="">All Categories</option>
        <?php foreach ($cats as $cat): ?><option value="<?= e($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>><?= e($cat) ?></option><?php endforeach; ?>
      </select>
      <input type="text" name="geo" class="form-control" placeholder="GEO (e.g. US)" value="<?= e($geo) ?>" style="width:120px">
      <label class="form-check" style="margin:0;white-space:nowrap">
        <input type="checkbox" name="fav" value="1" <?= $favOnly ? 'checked' : '' ?> onchange="this.form.submit()">
        <div class="form-check-indicator"></div>
        <span class="form-check-label" style="font-size:12px">&#9733; Favorites (<?= count($favOfferIds) ?>)</span>
      </label>
      <button type="submit" class="btn btn-primary btn-sm">Search</button>
      <a href="/affiliate/offers" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<!-- Offers Grid -->
<?php if (empty($offers)): ?>
<div class="empty-state" style="padding:60px">
  <svg viewBox="0 0 64 64"><path fill="none" stroke="currentColor" stroke-width="2" d="M32 8h24v48H8V8h24zM20 24h24M20 32h24M20 40h16"/></svg>
  <h3>No offers found</h3>
  <p>Try adjusting your search filters.</p>
</div>
<?php else: ?>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px">
  <?php foreach ($offers as $offer): ?>
  <?php
    $cam = $myCampaigns[$offer['id']] ?? null;
    $camStatus = $cam['status'] ?? null;
    $offerCode = 'OFF-' . str_pad($offer['id'], 4, '0', STR_PAD_LEFT);
    $previewUrl = !empty($offer['preview_url']) ? $offer['preview_url'] : '';
    $shortBaseLink = $cam ? (getTrackingDomain() . '/go/' . $cam['id']) : '';
    $shortUrl = $shortBaseLink ? ($shortByOriginal[$shortBaseLink] ?? '') : '';
    $clicksTodayCount = $cam ? ($clicksToday[$cam['id']] ?? 0) : 0;

    // Effective payout for this affiliate
    $isRevShareOffer = (($offer['payout_type'] ?? '') === 'RevShare');
    $hasOverride = isset($affPayoutOverrides[(int)$offer['id']]);
    $basePayout  = $hasOverride ? $affPayoutOverrides[(int)$offer['id']] : (float)$offer['payout'];
    $effPayout   = $basePayout * (1 + $affPayoutModifier / 100);
    $revSharePct = validateRevSharePercentage($offer['revshare_percentage'] ?? 0);
    // Estimated RevShare payout from the offer's configured revenue (display only).
    $revSharePreviewPayout = $isRevShareOffer
        ? calculateRevSharePayout((float)($offer['revenue'] ?? 0), $revSharePct)
        : 0.0;
  ?>
  <div class="card" style="overflow:visible">
    <div class="card-body" style="padding:14px 16px">

      <!-- Top badges -->
      <div style="display:flex;flex-wrap:wrap;gap:5px;margin-bottom:8px">
        <?php if (!empty($offer['offer_type'])): ?>
          <span class="badge" style="background:rgba(16,185,129,.15);color:var(--green);font-size:10px;font-weight:600">● <?= e($offer['offer_type']) ?></span>
        <?php endif; ?>
        <span class="badge" style="background:rgba(16,185,129,.15);color:var(--green);font-size:10px;font-weight:600">● <?= e($offer['payout_type']) ?></span>
        <?php if ($offer['require_approval']): ?>
          <span class="badge" style="background:rgba(245,158,11,.15);color:var(--yellow);font-size:10px;font-weight:600">● APPROVAL REQUIRED</span>
        <?php endif; ?>
        <?php if ($offer['category']): ?>
          <span class="badge" style="background:rgba(124,58,237,.15);color:var(--purple-light);font-size:10px;font-weight:600">● <?= e(strtoupper($offer['category'])) ?></span>
        <?php endif; ?>
      </div>

      <!-- Name + Favorite Star -->
      <?php
        $isFav = isset($favOfferSet[(int)$offer['id']]);
        $c30 = (int)($offer['clicks_30d'] ?? 0);
        $v30 = (int)($offer['convs_30d'] ?? 0);
        $p30 = (float)($offer['payout_30d'] ?? 0);
        $oCr = $c30 > 0 ? round($v30 / $c30 * 100, 2) : 0;
        $oEpc = $c30 > 0 ? ($p30 / $c30) : 0;
        $oCap = (int)($offer['daily_cap'] ?? 0);
        $oCapLeft = $oCap > 0 ? max(0, $oCap - (int)($offer['convs_today'] ?? 0)) : null;
      ?>
      <div style="display:flex;align-items:start;justify-content:space-between;gap:8px;margin-bottom:6px">
        <h3 style="font-size:14px;font-weight:700;line-height:1.3;flex:1"><?= e($offer['name']) ?></h3>
        <form method="POST" style="display:inline;flex-shrink:0">
          <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
          <input type="hidden" name="action" value="toggle_fav">
          <input type="hidden" name="offer_id" value="<?= (int)$offer['id'] ?>">
          <button type="submit" title="<?= $isFav ? 'Remove from favorites' : 'Save to favorites' ?>"
            style="background:none;border:none;cursor:pointer;font-size:17px;line-height:1;padding:2px 4px;color:<?= $isFav ? '#f59e0b' : 'var(--text-muted)' ?>">
            <?= $isFav ? '&#9733;' : '&#9734;' ?>
          </button>
        </form>
      </div>
      <div style="font-size:11px;color:var(--primary);font-weight:600;margin-bottom:8px;font-family:monospace"><?= $offerCode ?></div>

      <!-- 30d EPC / CR% / Cap Remaining -->
      <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-bottom:10px;padding:7px 8px;background:var(--bg-secondary);border-radius:8px;text-align:center">
        <div>
          <div style="font-size:12px;font-weight:700;color:var(--cyan)"><?= formatMoney($oEpc) ?></div>
          <div style="font-size:9px;color:var(--text-muted);text-transform:uppercase">30d EPC</div>
        </div>
        <div>
          <div style="font-size:12px;font-weight:700;color:var(--green)"><?= $oCr ?>%</div>
          <div style="font-size:9px;color:var(--text-muted);text-transform:uppercase">30d CR</div>
        </div>
        <div>
          <div style="font-size:12px;font-weight:700;color:<?= $oCapLeft !== null && $oCapLeft <= 5 ? 'var(--red)' : 'var(--text-primary)' ?>"><?= $oCapLeft !== null ? $oCapLeft . '/' . $oCap : 'Open' ?></div>
          <div style="font-size:9px;color:var(--text-muted);text-transform:uppercase">Cap Left</div>
        </div>
      </div>

      <!-- Description -->
      <?php if ($offer['description']): ?>
      <div style="margin-bottom:10px">
        <p id="desc-short-<?= $offer['id'] ?>" style="font-size:12px;color:var(--text-muted);margin:0;line-height:1.5;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden"><?= e($offer['description']) ?></p>
        <p id="desc-full-<?= $offer['id'] ?>" style="font-size:12px;color:var(--text-muted);margin:0;line-height:1.5;display:none"><?= e($offer['description']) ?></p>
        <?php if (strlen($offer['description']) > 120): ?>
        <button type="button" id="desc-btn-<?= $offer['id'] ?>" onclick="toggleOfferDesc(<?= $offer['id'] ?>)" style="background:none;border:none;padding:2px 0;margin-top:3px;font-size:11px;color:var(--primary);cursor:pointer;font-weight:600">See More Details ▼</button>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <!-- Expanded Offer Details (hidden by default) -->
      <div id="offer-details-<?= $offer['id'] ?>" style="display:none;background:var(--bg-secondary);border-radius:6px;padding:10px 12px;margin-bottom:10px;font-size:12px;border:1px solid var(--border)">
        <?php if ($offer['offer_type']): ?>
        <div style="margin-bottom:6px"><span style="color:var(--text-muted);font-weight:600">Type:</span> <span><?= e($offer['offer_type']) ?></span></div>
        <?php endif; ?>
        <?php if ($offer['payout_type']): ?>
        <div style="margin-bottom:6px"><span style="color:var(--text-muted);font-weight:600">Payout Type:</span> <span><?= e($offer['payout_type']) ?></span></div>
        <?php endif; ?>
        <?php if ($isRevShareOffer): ?>
        <div style="margin-bottom:6px"><span style="color:var(--text-muted);font-weight:600">Payout:</span> <span>RevShare</span></div>
        <?php endif; ?>
        <?php if ($offer['tracking_type']): ?>
        <div style="margin-bottom:6px"><span style="color:var(--text-muted);font-weight:600">Tracking:</span> <span><?= e(ucfirst($offer['tracking_type'])) ?></span></div>
        <?php endif; ?>
        <?php if ($offer['daily_cap']): ?>
        <div style="margin-bottom:6px"><span style="color:var(--text-muted);font-weight:600">Daily Cap:</span> <span><?= number_format($offer['daily_cap']) ?>/day</span></div>
        <?php endif; ?>
        <?php if ($offer['geo_targets']): ?>
        <div style="margin-bottom:6px"><span style="color:var(--text-muted);font-weight:600">GEO Targets:</span> <span><?= e($offer['geo_targets']) ?></span></div>
        <?php endif; ?>
        <?php if ($offer['device_targets']): ?>
        <div style="margin-bottom:6px"><span style="color:var(--text-muted);font-weight:600">Devices:</span> <span><?= e(ucwords(str_replace(',', ', ', $offer['device_targets']))) ?></span></div>
        <?php endif; ?>
        <?php if ($offer['category']): ?>
        <div style="margin-bottom:6px"><span style="color:var(--text-muted);font-weight:600">Category:</span> <span><?= e($offer['category']) ?></span></div>
        <?php endif; ?>
        <div style="margin-bottom:0"><span style="color:var(--text-muted);font-weight:600">Affiliates Running:</span> <span><?= (int)$offer['affiliates_running'] ?></span></div>
      </div>

      <?php if ($previewUrl): ?>
      <a href="<?= e($previewUrl) ?>" target="_blank" class="btn btn-secondary btn-xs" style="margin-bottom:10px;display:inline-flex;align-items:center;gap:5px">
        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
        Preview Offer
      </a>
      <?php endif; ?>

      <!-- Payout / Geo -->
      <div style="display:flex;gap:14px;margin-bottom:10px;font-size:11px">
        <div>
          <div style="color:var(--text-muted);font-weight:600;margin-bottom:3px">PAYOUT</div>
          <?php if ($isRevShareOffer): ?>
            <div style="color:var(--green);font-size:14px;font-weight:800">RevShare</div>
          <?php else: ?>
            <div style="color:var(--green);font-size:14px;font-weight:800"><?= formatMoney($effPayout) ?></div>
            <?php if ($hasOverride): ?>
              <div style="font-size:9px;color:var(--purple-light);font-weight:700;margin-top:2px">⭐ Custom Rate</div>
            <?php elseif ($affPayoutModifier != 0): ?>
              <div style="font-size:9px;color:var(--text-muted);margin-top:2px">
                base <?= formatMoney($offer['payout']) ?>
                <span style="color:<?= $affPayoutModifier > 0 ? 'var(--green)' : 'var(--red)' ?>">(<?= $affPayoutModifier > 0 ? '+' : '' ?><?= number_format($affPayoutModifier, 1) ?>%)</span>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
        <div style="flex:1">
          <div style="color:var(--text-muted);font-weight:600;margin-bottom:3px">GEO</div>
          <div style="display:flex;flex-wrap:wrap;gap:3px">
            <?php
              $geos = $offer['geo_targets'] ? array_filter(array_map('trim', explode(',', $offer['geo_targets']))) : [];
              if (empty($geos)) echo '<span style="font-size:11px;color:var(--text-muted)">🌍 Global</span>';
              foreach (array_slice($geos, 0, 6) as $g):
            ?>
              <span class="badge" style="background:var(--bg-secondary);font-size:10px" title="<?= e(countryName($g)) ?>"><?= countryFlag($g) ?> <?= e($g) ?></span>
            <?php endforeach; ?>
            <?php if (count($geos) > 6): ?><span style="font-size:10px;color:var(--text-muted);align-self:center">+<?= count($geos)-6 ?></span><?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Devices -->
      <?php if ($offer['device_targets']): ?>
      <div style="margin-bottom:10px">
        <div style="font-size:11px;color:var(--text-muted);font-weight:600;margin-bottom:3px">DEVICES</div>
        <div style="display:flex;flex-wrap:wrap;gap:4px">
          <?php foreach (explode(',', $offer['device_targets']) as $d): ?>
            <?php $d = trim($d); if (!$d) continue; ?>
            <span class="badge" style="background:var(--bg-secondary);font-size:10px"><?= e(ucfirst($d)) ?></span>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <!-- Daily cap line -->
      <div style="font-size:11px;color:var(--text-muted);padding:8px 0;border-top:1px solid var(--border);margin-bottom:10px">
        <?= $offer['affiliates_running'] ?> affiliates · <?= e($offer['tracking_type']) ?> tracking
        <?php if ($offer['daily_cap']): ?> · Cap: <?= $offer['daily_cap'] ?>/day<?php endif; ?>
      </div>

      <?php if ($cam && $camStatus === 'active'): ?>
        <!-- Active campaign — show short tracking link + Build + Short buttons -->
        <div style="display:flex;gap:4px;margin-bottom:8px">
          <input type="text" readonly value="<?= e($shortBaseLink) ?>" id="rowLink<?= $cam['id'] ?>" class="form-control" style="font-size:11px;font-family:monospace;flex:1">
          <button type="button" class="btn btn-secondary btn-sm" data-copy="rowLink<?= $cam['id'] ?>">Copy</button>
          <button type="button" class="btn btn-info btn-sm" style="background:var(--cyan);color:#fff;border:none"
            onclick='openLinkBuilder(<?= (int)$cam['id'] ?>, <?= json_encode($offer['name']) ?>, <?= json_encode($offerCode) ?>, <?= json_encode($lpByOffer[$offer['id']] ?? []) ?>, <?= json_encode($shortUrl) ?>)'>
            Build
          </button>
        </div>
        <?php if ($shortUrl): ?>
        <div style="display:flex;gap:4px;margin-bottom:8px;align-items:center">
          <span class="badge" style="background:rgba(124,58,237,.15);color:var(--purple-light);font-size:10px;font-weight:600;padding:4px 8px">⚡ Short</span>
          <input type="text" readonly value="<?= e($shortUrl) ?>" id="rowShort<?= $cam['id'] ?>" class="form-control" style="font-size:11px;font-family:monospace;flex:1">
          <button type="button" class="btn btn-secondary btn-xs" data-copy="rowShort<?= $cam['id'] ?>">Copy</button>
        </div>
        <?php endif; ?>
        <div style="font-size:11px;color:var(--green)">
          <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-1px;margin-right:3px"><polyline points="20 6 9 17 4 12"/></svg>
          Approved — <?= number_format($clicksTodayCount) ?> click<?= $clicksTodayCount==1?'':'s' ?> today
        </div>
      <?php elseif ($cam && $camStatus === 'pending'): ?>
        <span class="badge badge-pending" style="font-size:11px;display:block;text-align:center;padding:8px">⏱ Pending Approval</span>
      <?php else: ?>
        <form method="POST">
          <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
          <input type="hidden" name="offer_id" value="<?= $offer['id'] ?>">
          <button type="submit" class="btn btn-primary" style="width:100%">
            <?= $offer['require_approval'] ? 'Request Access' : 'Get Tracking Link' ?>
          </button>
        </form>
      <?php endif; ?>

    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Build Tracking Link Modal -->
<div class="modal-overlay" id="linkBuilderModal">
  <div class="modal modal-lg">
    <div class="modal-header" style="padding:14px 20px">
      <div>
        <h3 class="modal-title" style="display:flex;align-items:center;gap:8px;font-size:15px">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 000 1.4l1.6 1.6a1 1 0 001.4 0l3.77-3.77a6 6 0 01-7.94 7.94l-6.91 6.91a2.121 2.121 0 01-3-3l6.91-6.91a6 6 0 017.94-7.94l-3.76 3.76z"/></svg>
          Build Tracking Link <span id="lbOfferName" style="font-size:12px;color:var(--text-muted);font-weight:400"></span>
        </h3>
        <p style="font-size:11px;color:var(--text-muted);margin:4px 0 0">Add click_id, source &amp; sub parameters so conversions reach your tracker</p>
      </div>
      <button type="button" class="modal-close" onclick="closeLinkBuilder()">&times;</button>
    </div>
    <div class="modal-body" style="padding:16px 20px">
      <!-- Tracking Domain -->
      <div class="form-group" style="margin-bottom:12px">
        <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">TRACKING DOMAIN</label>
        <select id="lbDomain" class="form-select" onchange="updateLbPreview()" style="font-size:13px">
          <?php foreach ($trackingDomains as $td): ?>
            <option value="<?= e($td['domain']) ?>" <?= $td['is_default']?'selected':'' ?>><?= e($td['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <small style="font-size:11px;color:var(--text-muted)">Select which tracking domain to use for this link</small>
      </div>

      <!-- Base Tracking URL -->
      <div class="form-group" style="margin-bottom:14px">
        <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">BASE TRACKING URL</label>
        <input type="text" id="lbBaseUrl" class="form-control" readonly style="font-family:monospace;font-size:12px;background:var(--bg-secondary)">
      </div>

      <!-- Landing page (only shown when offer has multiple LPs) -->
      <div class="form-group" id="lbLpRow" style="margin-bottom:12px;display:none">
        <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">LANDING PAGE</label>
        <select id="lbLp" class="form-select" onchange="updateLbPreview()" style="font-size:13px"></select>
      </div>

      <!-- Click ID + Source -->
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px">
        <div class="form-group" style="margin:0">
          <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">
            CLICK ID <span style="background:rgba(239,68,68,.15);color:var(--red);font-size:9px;font-weight:700;padding:2px 6px;border-radius:3px;margin-left:4px">REQUIRED</span>
          </label>
          <input type="text" id="lbClickId" class="form-control lb-param" data-param="click_id" placeholder="e.g. {clickid} or ##CLI…" style="font-size:13px;font-family:monospace">
          <small style="font-size:10px;color:var(--red);line-height:1.3">Your tracker's click ID token is appended as <code>click_id=</code> &amp; returned as <code>{click_id}</code> in your global postback</small>
        </div>
        <div class="form-group" style="margin:0">
          <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">SOURCE <span style="font-weight:400;text-transform:none">(traffic source)</span></label>
          <input type="text" class="form-control lb-param" data-param="source" placeholder="e.g. facebook, push, native…" style="font-size:13px">
          <small style="font-size:10px;color:var(--text-muted)">Appended as <code>&amp;source=</code></small>
        </div>
      </div>

      <!-- Sub IDs grid -->
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px">
        <div class="form-group" style="margin:0">
          <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">SUB_ID_1 <span style="color:var(--text-muted);font-weight:400">→ stored in sub2</span></label>
          <input type="text" class="form-control lb-param" data-param="sub_id_1" placeholder="e.g. {affid} or {campaign}" style="font-size:13px">
          <small style="font-size:10px;color:var(--text-muted)">Appended as <code>&amp;sub_id_1=</code></small>
        </div>
        <div class="form-group" style="margin:0">
          <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">SUB_ID_2 <span style="color:var(--text-muted);font-weight:400">→ stored in sub3</span></label>
          <input type="text" class="form-control lb-param" data-param="sub_id_2" placeholder="e.g. {creative}" style="font-size:13px">
          <small style="font-size:10px;color:var(--text-muted)">Appended as <code>&amp;sub_id_2=</code></small>
        </div>
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;margin-bottom:14px">
        <div class="form-group" style="margin:0">
          <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">SUB_ID_3 <span style="color:var(--text-muted);font-weight:400">→ sub4</span></label>
          <input type="text" class="form-control lb-param" data-param="sub_id_3" placeholder="e.g. {keyword}" style="font-size:13px">
          <small style="font-size:10px;color:var(--text-muted)">Appended as <code>&amp;sub_id_3=</code></small>
        </div>
        <div class="form-group" style="margin:0">
          <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">SUB_ID_4 <span style="color:var(--text-muted);font-weight:400">→ sub5</span></label>
          <input type="text" class="form-control lb-param" data-param="sub_id_4" placeholder="e.g. {placement}" style="font-size:13px">
          <small style="font-size:10px;color:var(--text-muted)">Appended as <code>&amp;sub_id_4=</code></small>
        </div>
        <div class="form-group" style="margin:0">
          <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">SUB_ID_5 <span style="color:var(--text-muted);font-weight:400">→ extra</span></label>
          <input type="text" class="form-control lb-param" data-param="sub_id_5" placeholder="e.g. {zone}" style="font-size:13px">
          <small style="font-size:10px;color:var(--text-muted)">Appended as <code>&amp;sub_id_5=</code></small>
        </div>
      </div>

      <!-- Conversion flow info box -->
      <div style="background:rgba(124,58,237,.08);border:1px solid rgba(124,58,237,.2);border-radius:8px;padding:12px 14px;margin-bottom:14px;font-size:12px;line-height:1.6">
        <div style="font-weight:600;margin-bottom:6px;display:flex;align-items:center;gap:6px">
          <span>💡</span> How conversions reach your tracker
        </div>
        <div style="color:var(--text-secondary)">
          Advertiser fires conversion <span style="color:var(--text-muted)">→</span> Our tracker records it <span style="color:var(--text-muted)">→</span> Your global postback URL fires with <code>{click_id}</code> &amp; <code>{payout}</code> <span style="color:var(--text-muted)">→</span>
          <span style="color:var(--green)">✅ Conversion in your tracker</span>
        </div>
        <div style="margin-top:6px;font-size:11px;color:var(--text-muted)">Set up your global postback URL on the <a href="/affiliate/postbacks" style="color:var(--primary);font-weight:600">Postback Setup</a> page.</div>
      </div>

      <!-- Generated tracking link -->
      <div class="form-group" style="margin-bottom:12px">
        <label style="font-size:11px;font-weight:700;color:var(--green);letter-spacing:.5px">✅ GENERATED TRACKING LINK</label>
        <div style="display:flex;gap:6px;align-items:stretch">
          <input type="text" id="lbGenerated" class="form-control" readonly style="font-family:monospace;font-size:12px;border-color:var(--green);background:rgba(16,185,129,.05)">
        </div>
        <button type="button" class="btn btn-secondary btn-sm" data-copy="lbGenerated" style="margin-top:6px">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
          Copy
        </button>
      </div>

      <!-- Short link -->
      <div class="form-group" style="margin-bottom:12px">
        <label style="font-size:11px;font-weight:700;color:var(--text-muted);letter-spacing:.5px">⚡ SHORT LINK</label>
        <input type="text" id="lbShort" class="form-control" readonly placeholder="Click 'Generate Short Link' to shorten…" style="font-family:monospace;font-size:12px;background:var(--bg-secondary)">
        <button type="button" class="btn btn-info btn-sm" id="lbShortBtn" onclick="generateShort()" style="margin-top:6px;background:var(--purple);color:#fff;border:none">
          <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
          Shorten
        </button>
      </div>

      <!-- Quick presets -->
      <div style="margin-bottom:6px">
        <div style="font-size:11px;color:var(--text-muted);margin-bottom:6px">QUICK PRESETS — click to fill click ID field with your tracker's macro</div>
        <div style="display:flex;flex-wrap:wrap;gap:5px">
          <?php foreach (['{click_id}','{clickid}','[clickid]','##CLICKID##'] as $preset): ?>
            <button type="button" class="btn btn-secondary btn-xs" onclick="setClickId(<?= json_encode($preset) ?>)" style="font-family:monospace;font-size:11px"><?= e($preset) ?></button>
          <?php endforeach; ?>
        </div>
      </div>

    </div>
    <div class="modal-footer" style="padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:space-between;gap:8px">
      <button type="button" class="btn btn-secondary btn-sm" onclick="clearLbParams()">
        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 102.13-9.36L1 10"/></svg>
        Reset
      </button>
      <div style="display:flex;gap:6px">
        <button type="button" class="btn btn-primary btn-sm" data-copy="lbGenerated">Apply to Offer Link</button>
        <button type="button" class="btn btn-secondary btn-sm" onclick="closeLinkBuilder()">Close</button>
      </div>
    </div>
  </div>
</div>

<script>
let LB_CAMPAIGN_ID = 0;
let LB_OFFER_CODE = '';
let LB_LANDING_PAGES = [];
let LB_EXISTING_SHORT = '';
const LB_DEFAULT_HOST = <?= json_encode($siteHost) ?>;

function openLinkBuilder(campaignId, offerName, offerCode, lps, existingShort) {
  LB_CAMPAIGN_ID = campaignId;
  LB_OFFER_CODE = offerCode || '';
  LB_LANDING_PAGES = lps || [];
  LB_EXISTING_SHORT = existingShort || '';
  document.getElementById('lbOfferName').textContent = offerName ? '— ' + offerName + (offerCode ? ' (' + offerCode + ')' : '') : '';

  document.querySelectorAll('.lb-param').forEach(i => i.value = '');
  document.getElementById('lbShort').value = LB_EXISTING_SHORT;

  // Landing page selector
  const lpRow = document.getElementById('lbLpRow');
  const lpSel = document.getElementById('lbLp');
  if (LB_LANDING_PAGES.length > 0) {
    lpSel.innerHTML = '<option value="">Default (offer tracking URL)</option>';
    LB_LANDING_PAGES.forEach(lp => {
      const opt = document.createElement('option');
      opt.value = lp.id;
      opt.textContent = lp.name + (lp.is_default ? ' (default)' : '');
      lpSel.appendChild(opt);
    });
    lpRow.style.display = '';
  } else {
    lpRow.style.display = 'none';
  }

  updateLbPreview();
  document.getElementById('linkBuilderModal').classList.add('active');
}

function closeLinkBuilder() {
  document.getElementById('linkBuilderModal').classList.remove('active');
}

function clearLbParams() {
  document.querySelectorAll('.lb-param').forEach(i => i.value = '');
  const lpSel = document.getElementById('lbLp');
  if (lpSel) lpSel.value = '';
  document.getElementById('lbShort').value = '';
  updateLbPreview();
}

function setClickId(macro) {
  const inp = document.getElementById('lbClickId');
  inp.value = macro;
  updateLbPreview();
}

function buildBaseUrl() {
  const domain = document.getElementById('lbDomain').value || LB_DEFAULT_HOST;
  const proto = (location.protocol === 'https:' ? 'https://' : 'http://');
  return proto + domain + '/go/' + LB_CAMPAIGN_ID;
}

function updateLbPreview() {
  if (!LB_CAMPAIGN_ID) return;
  const base = buildBaseUrl();
  document.getElementById('lbBaseUrl').value = base;

  const params = {};
  document.querySelectorAll('.lb-param').forEach(inp => {
    const v = inp.value.trim();
    if (v) params[inp.dataset.param] = v;
  });

  const lpId = document.getElementById('lbLp')?.value;
  if (lpId) params.lp = lpId;

  let url = base;
  const keys = Object.keys(params);
  if (keys.length > 0) {
    // Build query string keeping macro placeholders ({click_id}, {aff_id}, etc.) unencoded
    // so the affiliate's upstream tracker can do its own token substitution.
    url += '?' + keys.map(k => {
      const key = encodeURIComponent(k);
      const val = String(params[k]).replace(/([^{}]+)|(\{[^{}]*\})/g, (_, plain, macro) =>
        macro ? macro : encodeURIComponent(plain)
      );
      return key + '=' + val;
    }).join('&');
  }
  document.getElementById('lbGenerated').value = url;
}

function generateShort() {
  const url = document.getElementById('lbGenerated').value;
  const btn = document.getElementById('lbShortBtn');
  const out = document.getElementById('lbShort');
  if (!url) return;
  btn.disabled = true;
  const orig = btn.innerHTML;
  btn.innerHTML = 'Shortening…';
  out.placeholder = 'Contacting shroo.link…';
  const fd = new FormData();
  fd.append('csrf', <?= json_encode(csrfToken()) ?>);
  fd.append('url', url);
  fetch('/affiliate/offers?ajax=shorten', { method: 'POST', body: fd })
    .then(r => r.text())
    .then(txt => {
      console.log('[shortener] response:', txt);
      let d;
      try { d = JSON.parse(txt); } catch (e) {
        out.placeholder = 'Server returned invalid response — see console';
        out.value = '';
        out.style.borderColor = 'var(--red)';
        return;
      }
      if (d.short) {
        out.value = d.short;
        out.style.borderColor = 'var(--green)';
        const markCopied = () => {
          btn.innerHTML = '✓ Copied!';
          setTimeout(() => { btn.innerHTML = orig; }, 2200);
        };
        const fallbackCopy = () => {
          try {
            out.focus();
            out.select();
            out.setSelectionRange(0, 99999);
            document.execCommand('copy');
            markCopied();
          } catch (e) {}
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(d.short).then(markCopied).catch(fallbackCopy);
        } else {
          fallbackCopy();
        }
      } else {
        out.value = '';
        out.placeholder = 'Failed: ' + (d.error || 'unknown error');
        out.style.borderColor = 'var(--red)';
        console.error('[shortener] failed:', d.error);
      }
    })
    .catch(err => {
      console.error('[shortener] network error', err);
      out.value = '';
      out.placeholder = 'Network error — ' + err.message;
      out.style.borderColor = 'var(--red)';
    })
    .finally(() => {
      btn.disabled = false;
      if (btn.innerHTML === 'Shortening…') btn.innerHTML = orig;
    });
}

document.querySelectorAll('.lb-param').forEach(i => i.addEventListener('input', updateLbPreview));

function toggleOfferDesc(offerId) {
  const shortEl = document.getElementById('desc-short-' + offerId);
  const fullEl  = document.getElementById('desc-full-' + offerId);
  const detailEl = document.getElementById('offer-details-' + offerId);
  const btn     = document.getElementById('desc-btn-' + offerId);
  const isOpen  = fullEl.style.display !== 'none';
  if (isOpen) {
    shortEl.style.display = '-webkit-box';
    fullEl.style.display  = 'none';
    if (detailEl) detailEl.style.display = 'none';
    btn.textContent = 'See More Details ▼';
  } else {
    shortEl.style.display = 'none';
    fullEl.style.display  = 'block';
    if (detailEl) detailEl.style.display = 'block';
    btn.textContent = 'See Less ▲';
  }
}
</script>
