<?php
$db   = db();
$mgId = (int)$user['id'];

$affStmt = $db->prepare("SELECT id, username FROM users WHERE manager_id=? AND role='affiliate' ORDER BY username");
$affStmt->execute([$mgId]);
$myAffs   = $affStmt->fetchAll();
$myAffIds = array_map('intval', array_column($myAffs, 'id'));

$clickQuery = trim($_GET['click_id'] ?? '');
$clickInfo  = null;
$convInfo   = [];
$pbLogs     = [];
$notFound   = false;

if ($clickQuery !== '' && !empty($myAffIds)) {
    $ph = implode(',', array_fill(0, count($myAffIds), '?'));
    $params = array_merge([$clickQuery], $myAffIds);
    $st = $db->prepare("SELECT cl.*, o.name AS offer_name, u.username AS aff_name
        FROM clicks cl
        LEFT JOIN offers o ON o.id = cl.offer_id
        LEFT JOIN users u ON u.id = cl.affiliate_id
        WHERE cl.click_id = ? AND cl.affiliate_id IN ($ph)
        LIMIT 1");
    $st->execute($params);
    $clickInfo = $st->fetch();

    if ($clickInfo) {
        $stCv = $db->prepare("SELECT * FROM conversions WHERE click_id = ? AND affiliate_id = ? AND status != 'auto_hidden' ORDER BY id DESC");
        $stCv->execute([$clickQuery, (int)$clickInfo['affiliate_id']]);
        $convInfo = $stCv->fetchAll();

        try {
            // Only load postback logs linked to non-hidden conversions (never expose auto_hidden logs to managers)
            $convIds = array_map('intval', array_column($convInfo, 'id'));
            if (!empty($convIds)) {
                $cph = implode(',', array_fill(0, count($convIds), '?'));
                $stPb = $db->prepare("SELECT pl.* FROM postback_logs pl
                    JOIN conversions c ON c.id = pl.conversion_id
                    WHERE pl.conversion_id IN ($cph) AND c.status != 'auto_hidden'
                    ORDER BY pl.id DESC LIMIT 20");
                $stPb->execute($convIds);
                $pbLogs = $stPb->fetchAll();
            }
        } catch (Exception $e) {}
    } else {
        $notFound = true;
    }
} elseif ($clickQuery !== '') {
    $notFound = true;
}

// Recent 15 clicks from manager's team for one-click inspection
$recentClicks = [];
if (!empty($myAffIds)) {
    $ph = implode(',', array_fill(0, count($myAffIds), '?'));
    $stRc = $db->prepare("SELECT cl.click_id, cl.ip, cl.country, cl.device, cl.sub1,
        (SELECT COUNT(*) FROM conversions c WHERE c.click_id = cl.click_id AND c.status != 'auto_hidden') AS visible_convs,
        cl.created_at, o.name AS offer_name, u.username AS aff_name
        FROM clicks cl
        LEFT JOIN offers o ON o.id = cl.offer_id
        LEFT JOIN users u ON u.id = cl.affiliate_id
        WHERE cl.affiliate_id IN ($ph)
        ORDER BY cl.id DESC LIMIT 15");
    $stRc->execute($myAffIds);
    $recentClicks = $stRc->fetchAll();
}

$samplePostbackUrl = rtrim((string)SITE_URL, '/') . '/postback?click_id=' . urlencode($clickQuery ?: '{click_id}') . '&payout={payout}&status=approved&txid={txid}';
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Tracking &amp; Postback Debugger</h1>
    <p>Inspect click lifecycles, conversion attribution, and S2S postback delivery for your assigned affiliates.</p>
  </div>
</div>

<div class="card" style="margin-bottom:18px">
  <div class="card-body" style="padding:16px">
    <form method="GET" class="filter-bar">
      <div class="search-box flex-1">
        <input type="text" name="click_id" class="form-control mono" placeholder="Enter Click ID from one of your affiliates..." value="<?= e($clickQuery) ?>">
      </div>
      <button type="submit" class="btn btn-primary btn-sm">Inspect Click</button>
      <?php if ($clickQuery !== ''): ?>
      <a href="/manager/tracking-debugger" class="btn btn-secondary btn-sm">Clear</a>
      <?php endif; ?>
    </form>
  </div>
</div>

<?php if ($notFound): ?>
<div class="alert alert-warning" style="margin-bottom:18px">No click found with ID <code><?= e($clickQuery) ?></code> under your assigned affiliates.</div>
<?php endif; ?>

<?php if ($clickInfo): ?>
<div class="grid-2" style="margin-bottom:18px">
  <div class="card">
    <div class="card-header"><span class="card-title">Click Metadata</span><span class="badge badge-<?= !empty($convInfo) ? 'active' : 'pending' ?>"><?= !empty($convInfo) ? 'Converted' : 'Not Converted' ?></span></div>
    <div class="card-body">
      <table style="width:100%;font-size:13px;border-collapse:collapse">
        <tr><td style="padding:5px 0;color:var(--text-muted);width:140px">Click ID</td><td class="mono"><?= e($clickInfo['click_id']) ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Affiliate</td><td class="cell-primary"><?= e($clickInfo['aff_name'] ?? ('#' . $clickInfo['affiliate_id'])) ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Offer</td><td><?= e($clickInfo['offer_name'] ?? ('#' . $clickInfo['offer_id'])) ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">IP / Country</td><td class="mono"><?= e($clickInfo['ip'] ?? '—') ?> · <?= e($clickInfo['country'] ?? '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Device / OS</td><td><?= e(($clickInfo['device'] ?? '—') . ' / ' . ($clickInfo['os'] ?? '—') . ' / ' . ($clickInfo['browser'] ?? '—')) ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Sub1 / Sub2</td><td class="mono"><?= e(($clickInfo['sub1'] ?: '—') . ' / ' . ($clickInfo['sub2'] ?: '—')) ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Traffic Source</td><td><?= e($clickInfo['traffic_source'] ?: '—') ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Unique / Fraud</td><td><?= !empty($clickInfo['is_unique']) ? 'Unique' : 'Duplicate' ?> · <?= !empty($clickInfo['is_fraud']) ? '<span style="color:var(--red)">Flagged</span>' : '<span style="color:var(--green)">Clean</span>' ?></td></tr>
        <tr><td style="padding:5px 0;color:var(--text-muted)">Timestamp</td><td><?= e($clickInfo['created_at']) ?></td></tr>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><span class="card-title">S2S Postback Test URL</span></div>
    <div class="card-body">
      <p style="font-size:12px;color:var(--text-muted);margin-bottom:10px">Share this format with the advertiser or test your affiliate's S2S conversion flow:</p>
      <div class="copy-field" style="margin-bottom:16px">
        <input type="text" id="pbSampleUrl" class="form-control mono" style="font-size:11px" value="<?= e($samplePostbackUrl) ?>" readonly>
        <button type="button" class="btn btn-secondary btn-xs" data-copy="pbSampleUrl">Copy</button>
      </div>

      <h4 style="font-size:12px;text-transform:uppercase;color:var(--text-muted);margin:14px 0 8px">Linked Conversions (<?= count($convInfo) ?>)</h4>
      <?php if (empty($convInfo)): ?>
      <p style="font-size:12px;color:var(--text-muted)">No conversion recorded for this click yet.</p>
      <?php else: ?>
      <table class="data-table" style="font-size:12px">
        <thead><tr><th>ID</th><th>Status</th><th>Payout</th><th>Revenue</th><th>CTIT</th></tr></thead>
        <tbody>
          <?php foreach ($convInfo as $cv): ?>
          <tr>
            <td class="mono">#<?= (int)$cv['id'] ?></td>
            <td><span class="badge badge-<?= e($cv['status']) ?>"><?= e($cv['status']) ?></span></td>
            <td><?= formatMoney((float)$cv['payout']) ?></td>
            <td><?= formatMoney((float)($cv['advertiser_payout'] ?? 0)) ?></td>
            <td class="mono"><?= isset($cv['ctit_seconds']) && $cv['ctit_seconds'] !== null ? (int)$cv['ctit_seconds'] . 's' : '—' ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if (!empty($pbLogs)): ?>
<div class="card" style="margin-bottom:18px">
  <div class="card-header"><span class="card-title">Outbound / Inbound Postback Logs (<?= count($pbLogs) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>HTTP</th><th>URL</th><th>Response</th><th>Time</th></tr></thead>
      <tbody>
        <?php foreach ($pbLogs as $pl):
          $pbCode = (int)($pl['response_code'] ?? $pl['http_code'] ?? $pl['status_code'] ?? 0);
        ?>
        <tr>
          <td class="mono">#<?= (int)$pl['id'] ?></td>
          <td><span class="badge badge-<?= ($pbCode >= 200 && $pbCode < 300) ? 'active' : 'danger' ?>"><?= $pbCode > 0 ? e((string)$pbCode) : '—' ?></span></td>
          <td class="mono" style="font-size:11px;max-width:320px;word-break:break-all"><?= e($pl['url'] ?? $pl['postback_url'] ?? '—') ?></td>
          <td style="font-size:11px;max-width:220px;word-break:break-word"><?= e(substr((string)($pl['response_body'] ?? $pl['response'] ?? '—'), 0, 120)) ?></td>
          <td style="font-size:11px" class="text-muted"><?= e($pl['created_at'] ?? '—') ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<div class="card">
  <div class="card-header"><span class="card-title">Recent Team Clicks (Quick Inspect)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Click ID</th><th>Affiliate</th><th>Offer</th><th>Country / Device</th><th>Sub1</th><th>Converted</th><th>Time</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($recentClicks as $rc): ?>
        <tr>
          <td class="mono" style="font-size:11px"><?= e($rc['click_id']) ?></td>
          <td class="cell-primary"><?= e($rc['aff_name']) ?></td>
          <td><?= e($rc['offer_name'] ?: '—') ?></td>
          <td style="font-size:12px"><?= e(($rc['country'] ?: '—') . ' · ' . ($rc['device'] ?: '—')) ?></td>
          <td class="mono" style="font-size:11px"><?= e($rc['sub1'] ?: '—') ?></td>
          <td><span class="badge badge-<?= !empty($rc['visible_convs']) ? 'active' : 'pending' ?>"><?= !empty($rc['visible_convs']) ? 'Yes' : 'No' ?></span></td>
          <td style="font-size:12px" class="text-muted"><?= timeAgo($rc['created_at']) ?></td>
          <td><a href="/manager/tracking-debugger?click_id=<?= urlencode($rc['click_id']) ?>" class="btn btn-secondary btn-xs">Inspect</a></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($recentClicks)): ?>
        <tr><td colspan="8"><div class="empty-state" style="padding:28px"><p>No clicks recorded for your affiliates yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
