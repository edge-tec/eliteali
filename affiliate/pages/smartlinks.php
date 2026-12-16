<?php
$db = db();
$affId = $user['id'];
$siteUrl = SITE_URL;

// Get global smartlinks + affiliate's own smartlinks
$smartlinks = $db->prepare("SELECT sl.*, (SELECT COUNT(*) FROM clicks WHERE smartlink_id=sl.id AND affiliate_id=?) as my_clicks, (SELECT COUNT(*) FROM smartlink_offers WHERE smartlink_id=sl.id) as offer_count FROM smartlinks sl WHERE sl.status='active' AND (sl.type='global' OR (sl.type='custom' AND sl.affiliate_id=?)) ORDER BY sl.type DESC, sl.created_at DESC");
$smartlinks->execute([$affId, $affId]);
$smartlinks = $smartlinks->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Smartlinks</h1>
    <p>Use intelligent smartlinks that automatically route traffic to the best-performing offers.</p>
  </div>
</div>

<div class="alert alert-info" style="margin-bottom:20px">
  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
  <div>Smartlinks automatically select the best offer for each visitor based on their GEO, device, and the rotation settings. Just use the link below — no manual offer selection needed!</div>
</div>

<?php if (empty($smartlinks)): ?>
<div class="empty-state" style="padding:80px">
  <svg viewBox="0 0 64 64" width="64" height="64"><path fill="none" stroke="currentColor" stroke-width="1.5" d="M30 34a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71M34 30a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>
  <h3>No smartlinks available</h3>
  <p>Contact your manager to get a smartlink assigned to your account.</p>
</div>
<?php else: ?>
<div style="display:flex;flex-direction:column;gap:16px">
  <?php foreach ($smartlinks as $sl): ?>
  <?php $slUrl = getTrackingDomain() . '/s/' . $sl['slug']; ?>
  <div class="card">
    <div class="card-body">
      <div style="display:flex;align-items:start;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:16px">
        <div>
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
            <h3 style="font-size:16px;font-weight:700"><?= e($sl['name']) ?></h3>
            <span class="badge <?= $sl['type'] === 'global' ? 'badge-purple' : 'badge-info' ?>"><?= e($sl['type']) ?></span>
            <span class="badge badge-info" style="font-size:10px"><?= e($sl['rotation']) ?></span>
          </div>
          <p style="font-size:13px;color:var(--text-muted)"><?= $sl['offer_count'] ?> offers in rotation</p>
        </div>
        <div style="text-align:right">
          <div style="font-size:20px;font-weight:700"><?= number_format($sl['my_clicks']) ?></div>
          <div style="font-size:11px;color:var(--text-muted)">My Clicks (All Time)</div>
        </div>
      </div>
      <?php
        $slShort = null;
        try {
            $ss2 = $db->prepare("SELECT * FROM short_urls WHERE affiliate_id=? AND original_url=? LIMIT 1");
            $ss2->execute([$affId, $slUrl]);
            $slShort = $ss2->fetch() ?: null;
        } catch (Exception $e) {}
      ?>
      <label style="font-size:12px;color:var(--text-muted);font-weight:500;margin-bottom:6px;display:block">Your Smartlink URL</label>
      <div class="copy-field">
        <input type="text" id="sl_<?= $sl['id'] ?>" class="form-control" value="<?= e($slUrl) ?>" readonly>
        <button class="btn btn-secondary" data-copy="sl_<?= $sl['id'] ?>">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
          Copy
        </button>
        <?php if (setting('shroolink_api_key')): ?>
        <form method="POST" action="/affiliate/shortener" style="display:inline">
          <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
          <input type="hidden" name="url" value="<?= e($slUrl) ?>">
          <button type="submit" class="btn btn-secondary" title="Shorten this smartlink">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
            Shorten
          </button>
        </form>
        <?php endif; ?>
      </div>
      <?php if ($slShort): ?>
      <div style="margin-top:8px">
        <label style="font-size:11px;color:var(--text-muted)">Short URL:</label>
        <div class="copy-field" style="margin-top:4px">
          <input type="text" id="slshort_<?= $sl['id'] ?>" class="form-control" style="font-size:12px" value="<?= e($slShort['short_url']) ?>" readonly>
          <button class="btn btn-secondary btn-xs" data-copy="slshort_<?= $sl['id'] ?>">Copy</button>
        </div>
      </div>
      <?php endif; ?>
      <p style="font-size:11px;color:var(--text-muted);margin-top:6px">Replace {sub1}, {sub2} with your tracking values</p>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
