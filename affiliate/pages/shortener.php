<?php
$db = db();
$affId = $user['id'];

$apiKey = setting('shroolink_api_key', '');

$_returnTo = '/affiliate/shortener';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $url = trim($_POST['url'] ?? '');
    // Detect if request came from campaigns or smartlinks page to redirect back
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if (str_contains($referer, '/affiliate/campaigns')) $_returnTo = '/affiliate/campaigns';
    elseif (str_contains($referer, '/affiliate/smartlinks')) $_returnTo = '/affiliate/smartlinks';

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        flash('danger', 'Please enter a valid URL.');
    } elseif (!$apiKey) {
        flash('danger', 'URL shortener is not configured. Contact admin.');
    } else {
        // Avoid creating duplicate — check if already shortened
        $existing = $db->prepare("SELECT short_url FROM short_urls WHERE affiliate_id=? AND original_url=? LIMIT 1");
        $existing->execute([$affId, $url]);
        $already = $existing->fetchColumn();
        if ($already) {
            $_SESSION['auto_copy_short_url'] = $already;
            flash('success', 'Already shortened (copied): ' . $already);
        } else {
            $short = shortenUrl($url, $affId);
            if ($short) {
                $_SESSION['auto_copy_short_url'] = $short;
                flash('success', 'URL shortened & copied: ' . $short);
            } else {
                flash('danger', 'Failed to shorten URL. Please try again.');
            }
        }
    }
    redirect($_returnTo);
}

try {
    $myUrls = $db->prepare("SELECT * FROM short_urls WHERE affiliate_id=? ORDER BY created_at DESC LIMIT 50");
    $myUrls->execute([$affId]);
    $myUrls = $myUrls->fetchAll();
} catch (Exception $e) { $myUrls = []; }

$enabled = (bool)$apiKey;
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>URL Shortener</h1>
    <p>Shorten your tracking links using <strong>shroo.link</strong>.</p>
  </div>
</div>

<?php if (!$enabled): ?>
<div class="alert alert-warning">URL shortener is not enabled. Contact your admin to configure the shroo.link API key.</div>
<?php endif; ?>

<div class="card" style="margin-bottom:24px">
  <div class="card-body">
    <form method="POST" data-loading>
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <div style="display:flex;gap:12px;align-items:flex-end">
        <div class="form-group" style="flex:1;margin:0">
          <label>URL to Shorten</label>
          <input type="url" name="url" class="form-control" placeholder="https://yoursite.com/go/campaign123?sub1=traffic_source" required <?= !$enabled ? 'disabled' : '' ?>>
        </div>
        <button type="submit" class="btn btn-primary" <?= !$enabled ? 'disabled' : '' ?>>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
          Shorten URL
        </button>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">My Short URLs</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Original URL</th><th>Short URL</th><th>Created</th><th>Copy</th></tr></thead>
      <tbody>
        <?php foreach ($myUrls as $su): ?>
        <tr>
          <td style="max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:12px;color:var(--text-muted)"><?= e($su['original_url']) ?></td>
          <td>
            <input type="text" id="su<?= $su['id'] ?>" value="<?= e($su['short_url'] ?? '') ?>" class="form-control" style="width:200px;font-size:12px" readonly>
          </td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($su['created_at'])) ?></td>
          <td>
            <button class="btn btn-secondary btn-xs" data-copy="su<?= $su['id'] ?>">Copy</button>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($myUrls)): ?><tr><td colspan="4"><div class="empty-state" style="padding:32px"><p>No shortened URLs yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
