<?php
$db = db();
$mgId = $user['id'];
$search = trim($_GET['q'] ?? '');
$category = $_GET['cat'] ?? '';
$geo = $_GET['geo'] ?? '';
$visFilter = $_GET['visibility'] ?? 'all';
if (!in_array($visFilter, ['all', 'public', 'private'], true)) $visFilter = 'all';

// Affiliate IDs assigned to this manager (with CRM tags if available)
try {
    $mgAffStmt = $db->prepare("SELECT id, username, email, manager_tags FROM users WHERE manager_id=? AND role='affiliate' AND status='active' ORDER BY username");
    $mgAffStmt->execute([$mgId]);
    $linkAffiliates = $mgAffStmt->fetchAll();
} catch (Exception $e) {
    $mgAffStmt = $db->prepare("SELECT id, username, email FROM users WHERE manager_id=? AND role='affiliate' AND status='active' ORDER BY username");
    $mgAffStmt->execute([$mgId]);
    $linkAffiliates = $mgAffStmt->fetchAll();
}
$linkAffIds = array_column($linkAffiliates, 'id');
$crmTagsSet = [];
foreach ($linkAffiliates as $la) {
    foreach (explode(',', (string)($la['manager_tags'] ?? '')) as $tg) {
        $tg = trim($tg);
        if ($tg !== '') $crmTagsSet[$tg] = true;
    }
}
$crmTagsList = array_keys($crmTagsSet);
sort($crmTagsList);

// Handle Get Link & Pitch Offer POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    if (($_POST['action'] ?? '') === 'pitch_offer') {
        $oid        = (int)($_POST['offer_id'] ?? 0);
        $targetMode = trim($_POST['target_mode'] ?? 'all');
        $targetTag  = trim($_POST['target_tag'] ?? '');
        $targetAff  = (int)($_POST['target_affiliate_id'] ?? 0);
        $customNote = trim($_POST['pitch_note'] ?? '');
        $autoLink   = !empty($_POST['attach_link']);
        $sendEmail  = !empty($_POST['send_email']);

        $oStmt = $db->prepare("SELECT * FROM offers WHERE id=? AND status='active'");
        $oStmt->execute([$oid]);
        $pitchOffer = $oStmt->fetch();
        if (!$pitchOffer) { flash('danger', 'Offer not found.'); redirect('/manager/offers'); }

        $recipients = [];
        foreach ($linkAffiliates as $la) {
            if ($targetMode === 'all') {
                $recipients[] = $la;
            } elseif ($targetMode === 'tag' && $targetTag !== '') {
                $tags = array_map('trim', explode(',', (string)($la['manager_tags'] ?? '')));
                if (in_array($targetTag, $tags, true)) $recipients[] = $la;
            } elseif ($targetMode === 'single' && (int)$la['id'] === $targetAff) {
                $recipients[] = $la;
            }
        }

        if (empty($recipients)) {
            flash('warning', 'No active assigned affiliates matched that target.');
            redirect('/manager/offers');
        }

        $payoutStr = (($pitchOffer['payout_type'] ?? '') === 'RevShare')
            ? 'RevShare'
            : formatMoney((float)$pitchOffer['payout']) . ' ' . ($pitchOffer['payout_type'] ?? 'CPA');
        $geoStr = !empty($pitchOffer['geo_targets']) ? (' | GEOs: ' . $pitchOffer['geo_targets']) : '';

        $pitched = 0;
        foreach ($recipients as $rc) {
            $aid = (int)$rc['id'];
            $linkLine = '';
            if ($autoLink) {
                $cs = $db->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=?");
                $cs->execute([$oid, $aid]);
                $ex = $cs->fetch();
                if ($ex) {
                    $camId = (int)$ex['id'];
                } else {
                    $db->prepare("INSERT INTO campaigns (offer_id, affiliate_id, status, approved_by, approved_at) VALUES (?,?,?,?,NOW())")
                       ->execute([$oid, $aid, 'active', $mgId]);
                    $camId = (int)$db->lastInsertId();
                }
                $linkLine = "\nTracking Link: " . getTrackingDomain() . '/go/' . $camId;
            }
            $msg = "Recommended Offer: {$pitchOffer['name']} ({$payoutStr}{$geoStr})" . ($customNote !== '' ? "\n{$customNote}" : '') . $linkLine;
            notify($aid, 'Hot Offer Pitch: ' . $pitchOffer['name'], $msg, 'success');
            if ($sendEmail && !empty($rc['email']) && class_exists('Mailer')) {
                try {
                    Mailer::send((string)$rc['email'], (string)($rc['username'] ?? ''), 'Recommended Offer: ' . $pitchOffer['name'], nl2br(e($msg)), true);
                } catch (Throwable $e) {}
            }
            $pitched++;
        }
        managerAuditLog($user, 'offer.pitch', 'offer', $oid, null, ['mode' => $targetMode, 'tag' => $targetTag, 'recipients' => $pitched], 'Pitched offer to assigned affiliates');
        flash('success', "Offer pitched to {$pitched} affiliate(s).");
        redirect('/manager/offers');
    }
    if (($_POST['action'] ?? '') === 'get_link') {
        $oid = (int)($_POST['offer_id'] ?? 0);
        $aid = (int)($_POST['affiliate_id'] ?? 0);
        if (!$oid || !$aid) { flash('danger', 'Select an affiliate.'); redirect('/manager/offers'); }
        if (!in_array($aid, $linkAffIds)) { flash('danger', 'You can only generate links for your assigned affiliates.'); redirect('/manager/offers'); }

        $cs = $db->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=?");
        $cs->execute([$oid, $aid]); $existing = $cs->fetch();
        if ($existing) {
            $camId = (int)$existing['id'];
            $created = false;
        } else {
            $db->prepare("INSERT INTO campaigns (offer_id, affiliate_id, status, approved_by, approved_at) VALUES (?,?,?,?,NOW())")
               ->execute([$oid, $aid, 'active', $mgId]);
            $camId = (int)$db->lastInsertId();
            $created = true;
        }
        $aff = $db->prepare("SELECT username FROM users WHERE id=?"); $aff->execute([$aid]); $aff = $aff->fetch();
        $on  = $db->prepare("SELECT name FROM offers WHERE id=?"); $on->execute([$oid]); $on = $on->fetch();
        $_SESSION['generated_link'] = [
            'url'         => getTrackingDomain() . '/go/' . $camId,
            'affiliate'   => $aff['username'] ?? '#'.$aid,
            'offer'       => $on['name'] ?? '#'.$oid,
            'campaign_id' => $camId,
            'created'     => $created,
        ];
        redirect('/manager/offers');
    }
}

$generatedLink = $_SESSION['generated_link'] ?? null;
if ($generatedLink) unset($_SESSION['generated_link']);

$cats = $db->query("SELECT DISTINCT category FROM offers WHERE status='active' AND category != '' ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);

$where = ["o.status='active'"];
$params = [];
if ($visFilter === 'public')  { $where[] = "o.visibility='public'"; }
if ($visFilter === 'private') { $where[] = "(o.visibility!='public' OR o.require_approval=1)"; }
if ($search)   { $where[] = '(o.name LIKE ? OR o.description LIKE ?)'; $params[] = "%$search%"; $params[] = "%$search%"; }
if ($category) { $where[] = 'o.category=?'; $params[] = $category; }
if ($geo)      { $where[] = '(o.geo_targets=\'\' OR o.geo_targets IS NULL OR o.geo_targets LIKE ?)'; $params[] = "%$geo%"; }
$whereStr = implode(' AND ', $where);

$offers = $db->prepare("SELECT o.*, u.username as advertiser_name,
    (SELECT COUNT(*) FROM campaigns WHERE offer_id=o.id AND status='active') as affiliates_running,
    (SELECT COUNT(*) FROM clicks WHERE offer_id=o.id AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) as clicks_30d,
    (SELECT COUNT(*) FROM conversions WHERE offer_id=o.id AND status='approved' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) as convs_30d,
    (SELECT COALESCE(SUM(payout),0) FROM conversions WHERE offer_id=o.id AND status='approved' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) as payout_30d,
    (SELECT COUNT(*) FROM conversions WHERE offer_id=o.id AND status NOT IN ('rejected','auto_hidden') AND DATE(created_at)=CURDATE()) as convs_today
    FROM offers o
    LEFT JOIN users u ON o.advertiser_id=u.id
    WHERE $whereStr
    ORDER BY o.created_at DESC");
$offers->execute($params);
$offers = $offers->fetchAll();

// Fetch creatives & promo codes per offer (graceful if tables not installed)
$creativesByOffer = [];
$promoByOffer     = [];
if (!empty($offers)) {
    $offerIds = array_column($offers, 'id');
    $oph = implode(',', array_fill(0, count($offerIds), '?'));
    try {
        $cs = $db->prepare("SELECT id, offer_id, title, creative_type, format_size, width, height, file_path, file_mime, content_body, email_subject
            FROM creatives WHERE offer_id IN ($oph) AND status='active' ORDER BY id DESC");
        $cs->execute($offerIds);
        foreach ($cs->fetchAll() as $cr) {
            $creativesByOffer[(int)$cr['offer_id']][] = $cr;
        }
    } catch (Exception $e) {}
    try {
        $ps = $db->prepare("SELECT offer_id, code, description FROM promo_codes WHERE offer_id IN ($oph) AND status='active'");
        $ps->execute($offerIds);
        foreach ($ps->fetchAll() as $pr) {
            $promoByOffer[(int)$pr['offer_id']][] = $pr;
        }
    } catch (Exception $e) {}
}
?>

<?php if ($generatedLink): ?>
<div class="card" style="margin-bottom:16px;border-left:3px solid var(--green)">
  <div class="card-body" style="padding:14px 18px">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--green)" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
      <strong style="font-size:13px">Tracking Link Generated</strong>
      <span style="font-size:12px;color:var(--text-muted)">for <strong><?= e($generatedLink['affiliate']) ?></strong> · Offer: <strong><?= e($generatedLink['offer']) ?></strong></span>
      <span class="badge badge-<?= $generatedLink['created']?'info':'active' ?>" style="font-size:10px"><?= $generatedLink['created']?'New campaign':'Existing campaign' ?> #<?= $generatedLink['campaign_id'] ?></span>
    </div>
    <div class="copy-field">
      <input type="text" id="genLink" value="<?= e($generatedLink['url']) ?>" class="form-control" readonly style="font-family:monospace;font-size:12px">
      <button class="btn btn-primary btn-sm" data-copy="genLink">Copy</button>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Browse Offers</h1>
    <p>Public &amp; private offers with 30-day EPC, CR%, cap status, and instant link generation for your affiliates.</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-body" style="padding:16px">
    <form method="GET" class="filter-bar">
      <div class="search-box flex-1">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
        <input type="text" name="q" class="form-control" placeholder="Search offers..." value="<?= e($search) ?>" style="padding-left:32px">
      </div>
      <select name="visibility" class="form-select" style="width:155px">
        <option value="all" <?= $visFilter === 'all' ? 'selected' : '' ?>>All Visibility</option>
        <option value="public" <?= $visFilter === 'public' ? 'selected' : '' ?>>Public Only</option>
        <option value="private" <?= $visFilter === 'private' ? 'selected' : '' ?>>Private / Approval</option>
      </select>
      <select name="cat" class="form-select" style="width:160px">
        <option value="">All Categories</option>
        <?php foreach ($cats as $cat): ?><option value="<?= e($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>><?= e($cat) ?></option><?php endforeach; ?>
      </select>
      <input type="text" name="geo" class="form-control" placeholder="GEO (e.g. US)" value="<?= e($geo) ?>" style="width:120px">
      <button type="submit" class="btn btn-primary btn-sm">Search</button>
      <a href="/manager/offers" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<?php if (empty($offers)): ?>
<div class="empty-state" style="padding:60px">
  <svg viewBox="0 0 64 64"><path fill="none" stroke="currentColor" stroke-width="2" d="M32 8h24v48H8V8h24zM20 24h24M20 32h24M20 40h16"/></svg>
  <h3>No offers found</h3>
  <p>Try adjusting your search filters.</p>
</div>
<?php else: ?>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(330px,1fr));gap:16px">
  <?php foreach ($offers as $offer):
    $c30 = (int)$offer['clicks_30d'];
    $v30 = (int)$offer['convs_30d'];
    $p30 = (float)$offer['payout_30d'];
    $cr  = $c30 > 0 ? round($v30 / $c30 * 100, 2) : 0;
    $epc = $c30 > 0 ? $p30 / $c30 : 0;
    $cap = (int)($offer['daily_cap'] ?? 0);
    $capLeft = $cap > 0 ? max(0, $cap - (int)$offer['convs_today']) : null;
    $offerCreatives = $creativesByOffer[(int)$offer['id']] ?? [];
    $crCount = count($offerCreatives);
    $promos  = $promoByOffer[(int)$offer['id']] ?? [];
  ?>
  <div class="card">
    <div class="card-body">
      <div style="display:flex;align-items:start;justify-content:space-between;margin-bottom:12px">
        <div>
          <div style="font-size:11px;color:var(--text-muted);margin-bottom:4px">
            ID #<?= $offer['id'] ?>
            <?php if (($offer['visibility'] ?? 'public') !== 'public'): ?>
            <span class="badge badge-warning" style="font-size:9px;margin-left:4px">Private</span>
            <?php endif; ?>
          </div>
          <h3 style="font-size:15px;font-weight:700;margin-bottom:6px"><?= e($offer['name']) ?></h3>
          <div style="display:flex;flex-wrap:wrap;gap:4px">
            <?php if ($offer['category']): ?>
            <span class="badge badge-info" style="font-size:10px"><?= e($offer['category']) ?></span>
            <?php endif; ?>
            <?php if (!empty($offer['offer_type'])): ?>
            <span class="badge badge-admin" style="font-size:10px"><?= e($offer['offer_type']) ?></span>
            <?php endif; ?>
            <?php if ($crCount > 0): ?>
            <span class="badge badge-purple" style="font-size:10px"><?= $crCount ?> Creatives</span>
            <?php endif; ?>
            <?php if (!empty($promos)): ?>
            <span class="badge badge-active" style="font-size:10px"><?= count($promos) ?> Promo Code<?= count($promos) > 1 ? 's' : '' ?></span>
            <?php endif; ?>
          </div>
        </div>
        <div style="text-align:right">
          <?php if (($offer['payout_type'] ?? '') === 'RevShare'): ?>
            <div style="font-size:18px;font-weight:800;color:var(--green)">RevShare</div>
          <?php else: ?>
            <div style="font-size:22px;font-weight:800;color:var(--green)"><?= formatMoney($offer['payout']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($offer['payout_type']) ?></div>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($offer['description']): ?>
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px;line-height:1.5"><?= e(substr($offer['description'], 0, 120)) ?>...</p>
      <?php endif; ?>

      <!-- Mini Performance Metrics -->
      <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:12px;padding:8px 10px;background:var(--bg-secondary);border-radius:8px;text-align:center">
        <div>
          <div style="font-size:13px;font-weight:700;color:var(--cyan)"><?= formatMoney($epc) ?></div>
          <div style="font-size:10px;color:var(--text-muted)">30d EPC</div>
        </div>
        <div>
          <div style="font-size:13px;font-weight:700;color:var(--green)"><?= $cr ?>%</div>
          <div style="font-size:10px;color:var(--text-muted)">30d CR</div>
        </div>
        <div>
          <div style="font-size:13px;font-weight:700;color:<?= $capLeft !== null && $capLeft <= 5 ? 'var(--red)' : 'var(--text-primary)' ?>"><?= $capLeft !== null ? $capLeft . '/' . $cap : 'Open' ?></div>
          <div style="font-size:10px;color:var(--text-muted)">Cap Left</div>
        </div>
      </div>

      <?php if (!empty($promos)): ?>
      <div style="font-size:11px;margin-bottom:10px;padding:6px 10px;background:rgba(16,185,129,.08);border:1px solid rgba(16,185,129,.2);border-radius:6px">
        <strong style="color:var(--green)">Promo Codes:</strong>
        <?php foreach ($promos as $pm): ?>
        <span class="mono" style="margin-left:6px;padding:1px 5px;background:var(--bg-card);border-radius:4px"><?= e($pm['code']) ?></span>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:14px">
        <?php if ($offer['geo_targets']): ?>
        <?php foreach (explode(',', $offer['geo_targets']) as $g): ?>
        <?php $g = trim($g); if (!$g) continue; ?>
        <span class="badge badge-info" style="font-size:10px" title="<?= e(countryName($g)) ?>">
          <?= countryFlag($g) ?> <?= e($g) ?>
        </span>
        <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($offer['device_targets']): ?>
        <?php foreach (explode(',', $offer['device_targets']) as $d): ?>
        <?php $d = trim($d); if (!$d) continue; ?>
        <span class="badge badge-paused" style="font-size:10px"><?= e($d) ?></span>
        <?php endforeach; ?>
        <?php endif; ?>
      </div>

      <div style="font-size:11px;color:var(--text-muted);padding:10px 0;border-top:1px solid var(--border)">
        <?= $offer['affiliates_running'] ?> affiliates running · <?= e($offer['tracking_type']) ?> tracking
        <?php if ($offer['require_approval']): ?> · <span style="color:var(--yellow)">Approval Required</span><?php endif; ?>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <?php if (!empty($linkAffiliates)): ?>
        <button type="button" class="btn btn-success btn-sm" style="flex:1" onclick="openGetLink(<?= $offer['id'] ?>, '<?= e(addslashes($offer['name'])) ?>')">
          Get Link
        </button>
        <button type="button" class="btn btn-primary btn-sm" onclick="openPitchModal(<?= (int)$offer['id'] ?>, '<?= e(addslashes($offer['name'])) ?>')">
          Pitch
        </button>
        <?php endif; ?>
        <?php if ($crCount > 0): ?>
        <button type="button" class="btn btn-secondary btn-sm" onclick="openCreativesModal(<?= (int)$offer['id'] ?>, '<?= e(addslashes($offer['name'])) ?>')">
          Creatives (<?= $crCount ?>)
        </button>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($linkAffiliates)): ?>
<!-- Get Link Modal -->
<div class="modal-overlay" id="getLinkModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">Get Affiliate Tracking Link</h3>
      <button type="button" class="modal-close" onclick="closeGetLink()">&times;</button>
    </div>
    <div class="modal-body">
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px">
        Generate the tracking link for <strong id="glOfferName"></strong> as one of your assigned affiliates. If no campaign exists yet, one will be created and approved automatically.
      </p>
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="get_link">
        <input type="hidden" name="offer_id" id="glOfferId" value="">
        <div class="form-group">
          <label>Select Affiliate *</label>
          <select name="affiliate_id" id="glAffiliate" class="form-select" required>
            <option value="">— Choose an affiliate —</option>
            <?php foreach ($linkAffiliates as $la): ?>
            <option value="<?= $la['id'] ?>"><?= e($la['username']) ?><?= $la['email'] ? ' · ' . e($la['email']) : '' ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary" onclick="closeGetLink()">Cancel</button>
          <button type="submit" class="btn btn-primary">Generate Tracking Link</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function openGetLink(offerId, offerName) {
  document.getElementById('glOfferId').value = offerId;
  document.getElementById('glOfferName').textContent = offerName;
  document.getElementById('glAffiliate').value = '';
  document.getElementById('getLinkModal').classList.add('open');
}
function closeGetLink() {
  document.getElementById('getLinkModal').classList.remove('open');
}
function openPitchModal(offerId, offerName) {
  document.getElementById('ptOfferId').value = offerId;
  document.getElementById('ptOfferName').textContent = offerName;
  document.getElementById('pitchModal').classList.add('open');
}
function togglePitchTarget(mode) {
  document.getElementById('ptTagWrap').style.display = mode === 'tag' ? 'block' : 'none';
  document.getElementById('ptSingleWrap').style.display = mode === 'single' ? 'block' : 'none';
}
</script>

<!-- Pitch Offer Modal -->
<div class="modal-overlay" id="pitchModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title">Pitch Offer: <span id="ptOfferName"></span></h3>
      <button type="button" class="modal-close" onclick="document.getElementById('pitchModal').classList.remove('open')">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="pitch_offer">
        <input type="hidden" name="offer_id" id="ptOfferId" value="">
        <div class="form-group">
          <label>Target Audience</label>
          <select name="target_mode" class="form-select" onchange="togglePitchTarget(this.value)">
            <option value="all">All Active Assigned Affiliates (<?= count($linkAffiliates) ?>)</option>
            <?php if (!empty($crmTagsList)): ?><option value="tag">Specific CRM Tag</option><?php endif; ?>
            <option value="single">Single Affiliate</option>
          </select>
        </div>
        <div class="form-group" id="ptTagWrap" style="display:none">
          <label>Select CRM Tag</label>
          <select name="target_tag" class="form-select">
            <?php foreach ($crmTagsList as $tg): ?><option value="<?= e($tg) ?>"><?= e($tg) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group" id="ptSingleWrap" style="display:none">
          <label>Select Affiliate</label>
          <select name="target_affiliate_id" class="form-select">
            <?php foreach ($linkAffiliates as $la): ?><option value="<?= (int)$la['id'] ?>"><?= e($la['username']) ?> (<?= e($la['email']) ?>)</option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Custom Pitch Note</label>
          <textarea name="pitch_note" class="form-control" rows="3" placeholder="e.g. Strong CR on US mobile traffic — push volume this week for a payout bump!"></textarea>
        </div>
        <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:14px">
          <label class="form-check"><input type="checkbox" name="attach_link" value="1" checked><div class="form-check-indicator"></div><span class="form-check-label">Auto-approve &amp; attach personal tracking link</span></label>
          <label class="form-check"><input type="checkbox" name="send_email" value="1"><div class="form-check-indicator"></div><span class="form-check-label">Also send via Email</span></label>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:14px">
          <button type="button" class="btn btn-secondary" onclick="document.getElementById('pitchModal').classList.remove('open')">Cancel</button>
          <button type="submit" class="btn btn-primary">Send Offer Pitch</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Offer Creatives Viewer Modal -->
<div class="modal-overlay" id="creativesModal">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3 class="modal-title">Creatives: <span id="crModalOfferName"></span></h3>
      <button type="button" class="modal-close" onclick="document.getElementById('creativesModal').classList.remove('open')">&times;</button>
    </div>
    <div class="modal-body" id="crModalBody" style="max-height:70vh;overflow-y:auto"></div>
  </div>
</div>

<script>
const offerCreativesData = <?= json_encode($creativesByOffer, JSON_UNESCAPED_SLASHES) ?>;
const siteBaseUrl = <?= json_encode(rtrim((string)SITE_URL, '/')) ?>;

function escCr(s) {
  return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function openCreativesModal(offerId, offerName) {
  document.getElementById('crModalOfferName').textContent = offerName;
  const list = offerCreativesData[offerId] || [];
  const body = document.getElementById('crModalBody');
  if (!list.length) {
    body.innerHTML = '<div class="empty-state" style="padding:32px"><p>No active creatives available for this offer.</p></div>';
  } else {
    body.innerHTML = '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px">' + list.map(cr => {
      const url = cr.file_path ? (cr.file_path.startsWith('http') ? cr.file_path : siteBaseUrl + '/' + cr.file_path.replace(/^\/+/, '')) : '';
      const isImg = (cr.file_mime || '').startsWith('image/') || /\.(png|jpe?g|gif|webp|svg)$/i.test(url);
      const dims = (cr.width && cr.height) ? (cr.width + '×' + cr.height) : (cr.format_size || cr.creative_type || '');
      let preview = '';
      if (isImg && url) {
        preview = '<div style="background:var(--bg-secondary);border-radius:8px;padding:10px;text-align:center;margin-bottom:10px"><img src="' + escCr(url) + '" alt="' + escCr(cr.title) + '" style="max-width:100%;max-height:180px;border-radius:6px;object-fit:contain"></div>';
      } else if (cr.content_body) {
        preview = '<pre style="background:var(--bg-secondary);padding:10px;border-radius:8px;font-size:11px;max-height:140px;overflow:auto;white-space:pre-wrap;margin-bottom:10px">' + escCr(cr.content_body) + '</pre>';
      }
      const actions = url
        ? '<div class="copy-field" style="gap:4px"><input type="text" id="crUrl_' + cr.id + '" class="form-control mono" style="font-size:11px" value="' + escCr(url) + '" readonly><a href="' + escCr(url) + '" target="_blank" rel="noopener" class="btn btn-primary btn-xs">Open</a></div>'
        : '';
      return '<div class="card"><div class="card-body" style="padding:14px">' +
        '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">' +
          '<strong style="font-size:13px">' + escCr(cr.title) + '</strong>' +
          '<span class="badge badge-info" style="font-size:10px">' + escCr(dims) + '</span>' +
        '</div>' +
        (cr.email_subject ? '<div style="font-size:11px;color:var(--text-muted);margin-bottom:6px">Subject: ' + escCr(cr.email_subject) + '</div>' : '') +
        preview + actions +
      '</div></div>';
    }).join('') + '</div>';
  }
  document.getElementById('creativesModal').classList.add('open');
}
</script>
