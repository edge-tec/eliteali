<?php
$db = db();
$siteUrl = SITE_URL;

// Regenerate API key
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $newKey = generateApiKey();
    $db->prepare("UPDATE users SET api_key=? WHERE id=?")->execute([$newKey, $user['id']]);
    $user['api_key'] = $newKey;
    flash('success', 'API key regenerated.');
    redirect('/affiliate/api');
}
?>

<div class="page-header">
  <div class="page-header-left"><h1>API Access</h1><p>Integrate with the platform using our REST API.</p></div>
</div>

<div class="grid-2">
  <div class="card">
    <div class="card-header"><span class="card-title">Your API Key</span></div>
    <div class="card-body">
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">Use this key to authenticate all API requests.</p>
      <div class="copy-field" style="margin-bottom:16px">
        <input type="text" id="apiKey" class="form-control" value="<?= e($user['api_key'] ?? '') ?>" readonly>
        <button class="btn btn-secondary" data-copy="apiKey">Copy</button>
      </div>
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <button type="submit" class="btn btn-warning btn-sm" data-confirm="Regenerate API key? Your old key will stop working immediately.">Regenerate Key</button>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><span class="card-title">Quick Start</span></div>
    <div class="card-body">
      <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">Include your API key in requests:</p>
      <div style="background:var(--bg-primary);border-radius:8px;padding:14px;font-family:monospace;font-size:12px;color:var(--cyan)">
        curl -H "X-API-Key: <?= e(substr($user['api_key'] ?? '', 0, 20)) ?>..." \<br>
        &nbsp;&nbsp;"<?= $siteUrl ?>/api/v1/stats"
      </div>
    </div>
  </div>
</div>

<div class="card" style="margin-top:20px">
  <div class="card-header"><span class="card-title">API Endpoints</span></div>
  <div class="card-body">
    <?php $endpoints = [
      ['GET', '/api/v1/status', 'Platform status', ''],
      ['GET', '/api/v1/me', 'Your account info', ''],
      ['GET', '/api/v1/offers', 'List available offers', '?page=1&limit=20&category=...'],
      ['GET', '/api/v1/campaigns', 'Your active campaigns', ''],
      ['POST', '/api/v1/campaigns', 'Join an offer', '{"offer_id": 1}'],
      ['GET', '/api/v1/conversions', 'Your conversions', '?from=2024-01-01&to=2024-01-31&status=approved'],
      ['GET', '/api/v1/stats', 'Performance stats', '?from=2024-01-01&to=2024-01-31'],
      ['GET', '/api/v1/notifications', 'Your notifications', ''],
    ]; ?>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Method</th><th>Endpoint</th><th>Description</th><th>Parameters</th></tr></thead>
        <tbody>
          <?php foreach ($endpoints as $ep): ?>
          <tr>
            <td><span class="badge" style="background:rgba(<?= $ep[0] === 'GET' ? '6,182,212' : '124,58,237' ?>,.15);color:var(--<?= $ep[0] === 'GET' ? 'cyan' : 'purple-light' ?>)"><?= $ep[0] ?></span></td>
            <td class="mono" style="font-size:12px"><?= e($ep[1]) ?></td>
            <td><?= e($ep[2]) ?></td>
            <td class="mono text-muted" style="font-size:11px"><?= e($ep[3] ?: '—') ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
