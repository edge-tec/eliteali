<?php
$db = db();

// Lazy-create device_name / device_model columns on clicks if missing (older installs)
try { $db->query("SELECT device_name FROM clicks LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE clicks ADD COLUMN device_name VARCHAR(100) DEFAULT NULL AFTER device"); } catch (Exception $e2) {} }
try { $db->query("SELECT device_model FROM clicks LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE clicks ADD COLUMN device_model VARCHAR(100) DEFAULT NULL AFTER device_name"); } catch (Exception $e2) {} }
try { $db->query("SELECT traffic_source FROM clicks LIMIT 0"); }
catch (Exception $e) { try { $db->exec("ALTER TABLE clicks ADD COLUMN traffic_source VARCHAR(100) DEFAULT NULL AFTER referer"); } catch (Exception $e2) {} }

// Auto-heal / backfill traffic sources from referer and user-agent
Tracker::backfillTrafficSources();

// ── Handle "Create Conversion from Click" quick action ──────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF token.'); redirect('/admin/clicks'); }
    $action  = $_POST['action'] ?? '';
    $clickId = trim($_POST['click_id'] ?? '');

    if ($action === 'quick_conversion' && $clickId) {
        require_once __DIR__ . '/../../core/tracker.php';

        $clickRow = $db->prepare("SELECT * FROM clicks WHERE click_id=?");
        $clickRow->execute([$clickId]);
        $click = $clickRow->fetch();

        if (!$click) {
            flash('danger', "Click ID not found.");
        } else {
            $offerMeta = null;
            if ($click['offer_id']) {
                $oRow = $db->prepare("SELECT payout, revenue, payout_type, revshare_percentage FROM offers WHERE id=?");
                $oRow->execute([$click['offer_id']]);
                $offerMeta = $oRow->fetch() ?: null;
            }
            $advPayout = $offerMeta ? (float)($offerMeta['revenue'] ?: $offerMeta['payout']) : 0;
            $payout = 0;
            if ($offerMeta && strcasecmp((string)($offerMeta['payout_type'] ?? ''), 'RevShare') === 0) {
                $payout = calculateRevSharePayout($advPayout, (float)($offerMeta['revshare_percentage'] ?? 0));
            } else {
                if ($click['campaign_id']) {
                    $campRow = $db->prepare("SELECT c.custom_payout, o.payout FROM campaigns c JOIN offers o ON c.offer_id=o.id WHERE c.id=?");
                    $campRow->execute([$click['campaign_id']]);
                    $camp = $campRow->fetch();
                    $payout = $camp ? (float)($camp['custom_payout'] ?: $camp['payout']) : 0;
                }
                if (!$payout && $offerMeta) {
                    $payout = (float)$offerMeta['payout'];
                }
                if ($advPayout <= 0) $advPayout = $payout;
            }

            $db->prepare("INSERT INTO conversions
                (click_id, campaign_id, offer_id, affiliate_id, payout, advertiser_payout,
                 status, ip, country, device, sub1, sub2, sub3, sub4, sub5, notes, postback_fired, created_at)
                VALUES (?,?,?,?,?,?,'pending',?,?,?,?,?,?,?,?,?,0,NOW())")
                ->execute([
                    $clickId,
                    $click['campaign_id'],
                    $click['offer_id'],
                    $click['affiliate_id'],
                    $payout,
                    $advPayout,
                    $click['ip'],
                    $click['country'],
                    $click['device'],
                    $click['sub1'],
                    $click['sub2'],
                    $click['sub3'],
                    $click['sub4'],
                    $click['sub5'],
                    'Created from Clicks Log',
                ]);
            $newId = (int)$db->lastInsertId();
            flash('success', "Conversion #$newId created (pending). <a href=\"/admin/conversions\" style=\"color:inherit;text-decoration:underline\">View in Conversions &rarr;</a>");
        }
        redirect('/admin/clicks?from=' . urlencode($_POST['from'] ?? date('Y-m-d')) . '&to=' . urlencode($_POST['to'] ?? date('Y-m-d')));
    }
}

// ── Filters ──────────────────────────────────────────────────────────────────
$dateFrom        = $_GET['from']      ?? date('Y-m-d');
$dateTo          = $_GET['to']        ?? date('Y-m-d');
$affiliateFilter = (int)($_GET['affiliate'] ?? 0);
$fraudFilter     = $_GET['fraud']     ?? '';
$deviceFilter    = $_GET['device']    ?? '';
$trafficSourceFilter = trim($_GET['traffic_source'] ?? '');
$perPage         = 50;
$currentPage     = max(1, (int)($_GET['p'] ?? 1));
$offset          = ($currentPage - 1) * $perPage;

$where  = ["DATE(cl.created_at)>=?", "DATE(cl.created_at)<=?"];
$params = [$dateFrom, $dateTo];

if ($affiliateFilter)       { $where[] = 'cl.affiliate_id=?'; $params[] = $affiliateFilter; }
if ($fraudFilter === '1')   { $where[] = 'cl.is_fraud=1'; }
elseif ($fraudFilter==='0') { $where[] = 'cl.is_fraud=0'; }
if ($deviceFilter)          { $where[] = 'cl.device=?'; $params[] = $deviceFilter; }
if ($trafficSourceFilter)   { $where[] = 'cl.traffic_source=?'; $params[] = $trafficSourceFilter; }

$whereStr = implode(' AND ', $where);

$totalStmt = $db->prepare("SELECT COUNT(*) FROM clicks cl WHERE $whereStr");
$totalStmt->execute($params);
$total = (int)$totalStmt->fetchColumn();

// Explicitly select device_name / device_model so they always appear as named aliases.
// COALESCE(...,'') ensures the column returns '' even on older rows written before
// the migration added the column (those rows may have NULL).
$stmt = $db->prepare("
    SELECT
        cl.id, cl.click_id, cl.affiliate_id, cl.offer_id, cl.campaign_id, cl.smartlink_id,
        cl.ip, cl.country, cl.os, cl.browser, cl.referer, cl.user_agent,
        cl.device,
        COALESCE(cl.traffic_source, '') AS traffic_source,
        COALESCE(cl.device_name,  '') AS device_name,
        COALESCE(cl.device_model, '') AS device_model,
        cl.sub1, cl.sub2, cl.is_unique, cl.is_fraud, cl.fraud_reason,
        cl.converted, cl.created_at,
        u.username  AS affiliate_name,
        o.name      AS offer_name
    FROM clicks cl
    LEFT JOIN users  u ON cl.affiliate_id = u.id
    LEFT JOIN offers o ON cl.offer_id     = o.id
    WHERE $whereStr
    ORDER BY cl.created_at DESC
    LIMIT $perPage OFFSET $offset
");
$stmt->execute($params);
$clicks = $stmt->fetchAll();

$affiliates  = $db->query("SELECT id, username FROM users WHERE role='affiliate' ORDER BY username")->fetchAll();
$totalPages  = max(1, (int)ceil($total / $perPage));
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Clicks Log</h1>
    <p>All tracked clicks with full geo, device, browser data and quick conversion creation.</p>
  </div>
  <span style="padding:8px 16px;background:var(--bg-card);border:1px solid var(--border);border-radius:8px;font-size:13px;color:var(--text-secondary)">
    <?= number_format($total) ?> clicks found
  </span>
</div>

<!-- Filters -->
<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:16px">
    <form method="GET" class="filter-bar">
      <input type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>" style="width:160px">
      <input type="date" name="to"   class="form-control" value="<?= e($dateTo)   ?>" style="width:160px">
      <select name="affiliate" class="form-select" style="width:180px">
        <option value="">All Affiliates</option>
        <?php foreach ($affiliates as $aff): ?>
        <option value="<?= $aff['id'] ?>" <?= $affiliateFilter == $aff['id'] ? 'selected' : '' ?>><?= e($aff['username']) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="device" class="form-select" style="width:130px">
        <option value="">All Devices</option>
        <option value="desktop" <?= $deviceFilter==='desktop' ? 'selected':'' ?>>Desktop</option>
        <option value="mobile"  <?= $deviceFilter==='mobile'  ? 'selected':'' ?>>Mobile</option>
        <option value="tablet"  <?= $deviceFilter==='tablet'  ? 'selected':'' ?>>Tablet</option>
      </select>
      <select name="fraud" class="form-select" style="width:140px">
        <option value="">All Clicks</option>
        <option value="0" <?= $fraudFilter==='0' ? 'selected':'' ?>>Clean Only</option>
        <option value="1" <?= $fraudFilter==='1' ? 'selected':'' ?>>Fraud Only</option>
      </select>
      <select name="traffic_source" class="form-select" style="width:160px">
        <option value="">All Sources</option>
        <?php foreach (['Facebook','Google','TikTok','Telegram','Twitter / X','YouTube','Pinterest','LinkedIn','Reddit','Bing','Yahoo','Yandex','Email','Direct','SmartLink','API','Unknown'] as $src): ?>
        <option value="<?= $src ?>" <?= $trafficSourceFilter===$src?'selected':'' ?>><?= $src ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/admin/clicks" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<!-- Table -->
<div class="card">
  <div class="table-wrapper" style="overflow-x:auto">
    <table class="data-table" style="min-width:1500px">
      <thead>
        <tr>
          <th style="min-width:140px">CLICK ID</th>
          <th style="min-width:120px">OFFER</th>
          <th style="min-width:90px">AFFILIATE</th>
          <th style="min-width:110px">TRAFFIC SOURCE</th>
          <th style="min-width:125px">IP</th>
          <th style="min-width:55px">COUNTRY</th>
          <th style="min-width:75px">OS</th>
          <th style="min-width:80px">BROWSER</th>
          <th style="min-width:70px">DEVICE</th>
          <th style="min-width:105px">DEVICE NAME</th>
          <th style="min-width:115px">DEVICE MODEL</th>
          <th style="min-width:80px">SUB1</th>
          <th style="min-width:80px">SUB2</th>
          <th style="min-width:65px">UNIQUE</th>
          <th style="min-width:72px">FRAUD</th>
          <th style="min-width:85px">CONVERTED</th>
          <th style="min-width:68px">TIME</th>
          <th style="min-width:120px">ACTIONS</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($clicks as $cl):
          $dn = $cl['device_name'];
          $dm = $cl['device_model'];
        ?>
        <tr>
          <td class="mono" style="font-size:10px;user-select:all" title="<?= e($cl['click_id']) ?>">
            <?= e(substr($cl['click_id'], 0, 22)) ?>…
          </td>
          <td style="max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($cl['offer_name'] ?? '') ?>">
            <?= e($cl['offer_name'] ?? '—') ?>
          </td>
          <td>
            <a href="/admin/affiliates/<?= $cl['affiliate_id'] ?>" style="color:var(--primary)">
              <?= e($cl['affiliate_name'] ?? '—') ?>
            </a>
          </td>
          <td>
            <?php
              $ts = $cl['traffic_source'] ?? '';
              if (empty($ts) || strtolower($ts) === 'unknown' || strtolower($ts) === 'direct') {
                  $resolvedTs = Tracker::detectTrafficSource($cl['referer'] ?? null, ['sub1'=>$cl['sub1']??'', 'sub2'=>$cl['sub2']??''], $cl['smartlink_id']??null, $cl['user_agent'] ?? null);
                  if (!empty($resolvedTs) && strtolower($resolvedTs) !== 'direct') {
                      $ts = $resolvedTs;
                  } elseif (empty($ts)) {
                      $ts = 'Direct';
                  }
              }
            ?>
            <span class="badge badge-info" style="font-size:11px;font-weight:600"><?= e($ts) ?></span>
          </td>
          <td class="mono text-muted" style="font-size:11px"><?= e($cl['ip']) ?></td>
          <td><strong><?= e($cl['country'] ?: '—') ?></strong></td>
          <td style="font-size:12px"><?= e($cl['os'] ?: '—') ?></td>
          <td style="font-size:12px"><?= e($cl['browser'] ?: '—') ?></td>
          <td>
            <span class="badge badge-info" style="font-size:10px"><?= e($cl['device'] ?: '—') ?></span>
          </td>
          <!-- DEVICE NAME: populated for mobile/tablet, "—" for desktop (by design) -->
          <td style="font-size:12px">
            <?= $dn !== '' ? e($dn) : '<span class="text-muted">—</span>' ?>
          </td>
          <!-- DEVICE MODEL -->
          <td style="font-size:12px">
            <?= $dm !== '' ? e($dm) : '<span class="text-muted">—</span>' ?>
          </td>
          <td class="mono text-muted" style="font-size:11px"><?= e($cl['sub1'] ?: '—') ?></td>
          <td class="mono text-muted" style="font-size:11px"><?= e($cl['sub2'] ?: '—') ?></td>
          <td>
            <?= $cl['is_unique']
              ? '<span class="badge badge-approved" style="font-size:10px">✓</span>'
              : '<span class="badge badge-paused"   style="font-size:10px">—</span>' ?>
          </td>
          <td>
            <?php if ($cl['is_fraud']): ?>
            <span class="badge badge-rejected" style="font-size:10px;cursor:help"
                  title="<?= e($cl['fraud_reason'] ?? '') ?>">Fraud</span>
            <?php else: ?>
            <span class="badge badge-approved" style="font-size:10px">Clean</span>
            <?php endif; ?>
          </td>
          <td>
            <?= $cl['converted']
              ? '<span class="badge badge-approved" style="font-size:10px">✓ Yes</span>'
              : '<span class="text-muted" style="font-size:11px">—</span>' ?>
          </td>
          <td class="text-muted" style="font-size:11px"><?= date('H:i:s', strtotime($cl['created_at'])) ?></td>
          <td>
            <div style="display:flex;gap:4px;align-items:center;flex-wrap:wrap">
              <?php if (!$cl['converted']): ?>
              <form method="POST" style="display:inline"
                    data-confirm="Create a pending conversion for this click?">
                <input type="hidden" name="csrf"     value="<?= csrfToken() ?>">
                <input type="hidden" name="action"   value="quick_conversion">
                <input type="hidden" name="click_id" value="<?= e($cl['click_id']) ?>">
                <input type="hidden" name="from"     value="<?= e($dateFrom) ?>">
                <input type="hidden" name="to"       value="<?= e($dateTo) ?>">
                <button class="btn btn-success btn-xs" title="Create pending conversion from this click"
                        style="font-size:10px;padding:3px 8px;white-space:nowrap">
                  ＋ Conversion
                </button>
              </form>
              <?php else: ?>
              <span class="badge badge-approved" style="font-size:10px;opacity:.65">Converted</span>
              <?php endif; ?>
              <button class="btn btn-secondary btn-xs"
                      style="font-size:10px;padding:3px 7px"
                      title="Copy full Click ID"
                      onclick="navigator.clipboard.writeText('<?= e($cl['click_id']) ?>');this.textContent='✓ Copied';setTimeout(()=>this.textContent='Copy ID',1500)">
                Copy ID
              </button>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($clicks)): ?>
        <tr><td colspan="17">
          <div class="empty-state" style="padding:40px">
            <p>No clicks found for the selected filters.</p>
          </div>
        </td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <!-- Pagination -->
  <?php if ($totalPages > 1): ?>
  <div style="display:flex;justify-content:center;align-items:center;gap:6px;padding:16px;border-top:1px solid var(--border)">
    <?php
      $qBase = http_build_query(array_merge(array_filter(['from'=>$dateFrom,'to'=>$dateTo,'affiliate'=>$affiliateFilter,'device'=>$deviceFilter,'fraud'=>$fraudFilter]), []));
      for ($i = max(1, $currentPage-3); $i <= min($totalPages, $currentPage+3); $i++):
    ?>
    <a href="/admin/clicks?<?= $qBase ?>&p=<?= $i ?>"
       style="padding:4px 10px;border-radius:6px;font-size:13px;
              background:<?= $i===$currentPage ? 'var(--primary)' : 'var(--bg-card)' ?>;
              color:<?= $i===$currentPage ? '#fff' : 'var(--text-secondary)' ?>;
              border:1px solid <?= $i===$currentPage ? 'var(--primary)' : 'var(--border)' ?>">
      <?= $i ?>
    </a>
    <?php endfor; ?>
    <span style="font-size:12px;color:var(--text-muted);margin-left:6px">of <?= $totalPages ?> pages</span>
  </div>
  <?php endif; ?>
</div>

<!-- Explanatory note -->
<div style="margin-top:12px;font-size:12px;color:var(--text-muted);display:flex;align-items:flex-start;gap:6px">
  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0;margin-top:1px"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
  <span>
    <strong>DEVICE NAME / MODEL</strong> are populated for mobile &amp; tablet User-Agents
    (e.g. Samsung Galaxy, Apple iPhone). Desktop browsers intentionally omit brand/model from their
    User-Agent string — a dash (—) for desktop rows is expected, not missing data.
    The <strong>＋ Conversion</strong> button creates a <em>pending</em> conversion which an admin
    must approve in the <a href="/admin/conversions" style="color:var(--primary)">Conversions</a> page
    before the postback fires and the affiliate's balance is credited.
  </span>
</div>
