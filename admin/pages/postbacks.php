<?php
$db = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/postbacks'); }
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $data = [trim($_POST['name'] ?? ''), trim($_POST['url'] ?? ''), $_POST['event'] ?? 'conversion', $_POST['method'] ?? 'GET', isset($_POST['is_global']) ? 1 : 0, $_POST['affiliate_id'] ?: null];
        if ($id) {
            $db->prepare("UPDATE postbacks SET name=?, url=?, event=?, method=?, is_global=?, affiliate_id=? WHERE id=?")->execute(array_merge($data, [$id]));
        } else {
            $db->prepare("INSERT INTO postbacks (name, url, event, method, is_global, affiliate_id) VALUES (?,?,?,?,?,?)")->execute($data);
        }
        flash('success', 'Postback saved.');
    } elseif ($action === 'delete') {
        $db->prepare("DELETE FROM postbacks WHERE id=?")->execute([(int)$_POST['id']]);
        flash('success', 'Postback deleted.');
    } elseif ($action === 'toggle') {
        $db->prepare("UPDATE postbacks SET status=CASE WHEN status='active' THEN 'paused' ELSE 'active' END WHERE id=?")->execute([(int)$_POST['id']]);
    }
    redirect('/admin/postbacks');
}

$postbacks = $db->query("SELECT p.*, u.username as affiliate_name FROM postbacks p LEFT JOIN users u ON p.affiliate_id=u.id ORDER BY p.is_global DESC, p.created_at DESC")->fetchAll();
$affiliates = $db->query("SELECT id, username FROM users WHERE role='affiliate' AND status='active' ORDER BY username")->fetchAll();

// Recent postback logs
$logs = $db->query("SELECT pl.*, p.name as postback_name FROM postback_logs pl LEFT JOIN postbacks p ON pl.postback_id=p.id ORDER BY pl.created_at DESC LIMIT 20")->fetchAll();

// Global postback URL from settings
$globalPostbackUrl = setting('global_postback_url', '');
$postbackSecret    = setting('postback_secret', '');
$siteBase          = rtrim(SITE_URL, '/');

// Build the advertiser S2S endpoint URL (what advertisers fire TO us).
// Contract: only click_id and payout are accepted — keeps the integration
// minimal and avoids dropped conversions caused by mismatched optional params.
$advertiserEndpoint = getTrackingDomain() . '/postback/?click_id={click_id}&payout={payout}';

$macros = [
    '{click_id}'          => ['label' => 'Click ID',          'color' => 'var(--cyan)',    'desc' => 'Our internal click identifier — this is the value embedded in the advertiser\'s tracking URL via {click_id}. The advertiser must echo this back when firing their postback.'],
    '{aff_click_id}'      => ['label' => 'Affiliate Click ID','color' => 'var(--cyan)',    'desc' => 'The affiliate\'s own tracker click ID (passed as ?click_id= on the tracking link). Use this when firing back to affiliate trackers like Binom, Voluum, or Redtrack.'],
    '{payout}'            => ['label' => 'Payout',            'color' => 'var(--green)',   'desc' => 'Affiliate payout amount in USD (e.g. 5.0000). This is what the affiliate earns for this conversion.'],
    '{revenue}'           => ['label' => 'Revenue',           'color' => 'var(--green)',   'desc' => 'Advertiser revenue / cost (what you billed the advertiser). Useful for tracking profit margin.'],
    '{status}'            => ['label' => 'Status',            'color' => 'var(--yellow)',  'desc' => 'Conversion status: approved, pending, or rejected. Your tracker or network may need this to update the conversion state.'],
    '{transaction_id}'    => ['label' => 'Transaction ID',    'color' => 'var(--yellow)',  'desc' => 'Advertiser-supplied transaction or order ID. Used for deduplication — if the same transaction_id arrives twice, the second is ignored.'],
    '{affiliate_id}'      => ['label' => 'Affiliate ID',      'color' => 'var(--purple)',  'desc' => 'Numeric ID of the affiliate who generated this conversion in our system.'],
    '{offer_id}'          => ['label' => 'Offer ID',          'color' => 'var(--purple)',  'desc' => 'Numeric ID of the offer this conversion belongs to.'],
    '{campaign_id}'       => ['label' => 'Campaign ID',       'color' => 'var(--purple)',  'desc' => 'Numeric ID of the affiliate\'s campaign (offer + affiliate pairing).'],
    '{conversion_id}'     => ['label' => 'Conversion ID',     'color' => 'var(--purple)',  'desc' => 'Our internal conversion row ID in the database.'],
    '{sub1}'              => ['label' => 'Sub 1',             'color' => 'var(--text-muted)', 'desc' => 'Sub-parameter 1 passed in the original tracking link (e.g. ad set ID, creative ID).'],
    '{sub2}'              => ['label' => 'Sub 2',             'color' => 'var(--text-muted)', 'desc' => 'Sub-parameter 2 from the tracking link.'],
    '{sub3}'              => ['label' => 'Sub 3',             'color' => 'var(--text-muted)', 'desc' => 'Sub-parameter 3 from the tracking link.'],
    '{sub4}'              => ['label' => 'Sub 4',             'color' => 'var(--text-muted)', 'desc' => 'Sub-parameter 4 from the tracking link.'],
    '{sub5}'              => ['label' => 'Sub 5',             'color' => 'var(--text-muted)', 'desc' => 'Sub-parameter 5 from the tracking link.'],
    '{country}'           => ['label' => 'Country',           'color' => 'var(--text-muted)', 'desc' => 'ISO 3166-1 alpha-2 country code of the visitor (e.g. US, GB, DE).'],
    '{device}'            => ['label' => 'Device',            'color' => 'var(--text-muted)', 'desc' => 'Visitor device type: desktop, mobile, or tablet.'],
    '{traffic_source}'    => ['label' => 'Traffic Source',    'color' => 'var(--cyan)',       'desc' => 'Detected traffic source (e.g. Facebook, Telegram, WhatsApp, Email (Gmail), Direct).'],
    '{source}'            => ['label' => 'Source',            'color' => 'var(--cyan)',       'desc' => 'Alias for {traffic_source}.'],
    '{referer}'           => ['label' => 'Referer',           'color' => 'var(--text-muted)', 'desc' => 'HTTP Referer URL of the click.'],
];
?>

<div class="page-header">
  <div class="page-header-left"><h1>Postback System</h1><p>Manage global and per-affiliate postback URLs.</p></div>
  <button class="btn btn-primary" data-modal="pbModal" onclick="resetPbForm()">+ New Postback</button>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     GLOBAL POSTBACK SIDEBAR
     ═══════════════════════════════════════════════════════════════ -->
<div class="postbacks-layout" style="display:grid;grid-template-columns:1fr 380px;gap:20px;margin-bottom:20px;align-items:start">

  <!-- LEFT: main two-column grid (existing) -->
  <div style="display:flex;flex-direction:column;gap:20px;min-width:0">

    <div class="grid-2 postbacks-inner-grid" style="min-width:0">
    <div class="card" style="min-width:0">
      <div class="card-header"><span class="card-title">Postback URLs</span></div>
      <div class="table-wrapper">
        <table class="data-table data-table-cards">
          <thead><tr><th>Name</th><th>URL</th><th>Event</th><th>Type</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach ($postbacks as $pb): ?>
            <tr>
              <td data-label="Name" class="cell-primary"><?= e($pb['name'] ?: 'Unnamed') ?></td>
              <td data-label="URL" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:11px;font-family:monospace;color:var(--text-muted)"><?= e($pb['url']) ?></td>
              <td data-label="Event"><span class="badge badge-info"><?= e($pb['event']) ?></span></td>
              <td data-label="Type"><?= $pb['is_global'] ? '<span class="badge badge-purple">Global</span>' : '<span class="badge badge-affiliate">Affiliate: ' . e($pb['affiliate_name'] ?? '?') . '</span>' ?></td>
              <td data-label="Status">
                <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $pb['id'] ?>">
                <button type="submit" class="badge badge-<?= e($pb['status']) ?>" style="cursor:pointer;border:none"><?= e($pb['status']) ?></button></form>
              </td>
              <td data-label="Actions">
                <div style="display:flex;gap:4px">
                  <button class="btn btn-secondary btn-xs" onclick='editPb(<?= json_encode($pb) ?>)'>Edit</button>
                  <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $pb['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Delete postback?">Del</button></form>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($postbacks)): ?><tr><td colspan="6"><div class="empty-state" style="padding:24px"><p>No postbacks configured.</p></div></td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card" style="min-width:0">
      <div class="card-header"><span class="card-title">Recent Postback Logs</span></div>
      <div class="table-wrapper">
        <table class="data-table data-table-cards">
          <thead><tr><th>Postback</th><th>Code</th><th>Status</th><th>Time</th></tr></thead>
          <tbody>
            <?php foreach ($logs as $log): ?>
            <tr>
              <td data-label="Postback" style="max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($log['postback_name'] ?: '#' . $log['postback_id']) ?></td>
              <td data-label="Code" class="mono"><?= $log['response_code'] ?></td>
              <td data-label="Status"><span class="badge badge-<?= $log['status'] === 'success' ? 'approved' : 'rejected' ?>"><?= e($log['status']) ?></span></td>
              <td data-label="Time" class="text-muted" style="font-size:12px"><?= timeAgo($log['created_at']) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($logs)): ?><tr><td colspan="4"><div class="empty-state" style="padding:24px"><p>No logs yet.</p></div></td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    </div>

    <!-- Macro reference -->
    <div class="card">
      <div class="card-header"><span class="card-title">Available Postback Macros</span></div>
      <div class="card-body">
        <div style="display:flex;flex-wrap:wrap;gap:8px">
          <?php foreach ($macros as $macro => $info): ?>
          <span class="badge badge-info" data-tooltip="<?= e($info['desc']) ?>" style="cursor:help"><?= $macro ?></span>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

  </div><!-- end left column -->

  <!-- RIGHT: Global Postback Sidebar -->
  <div class="postbacks-sidebar" style="display:flex;flex-direction:column;gap:16px;position:sticky;top:80px;min-width:0">

    <!-- ── Card 1: Advertiser Inbound Endpoint ── -->
    <div class="card" style="border:1px solid rgba(124,58,237,0.35);background:linear-gradient(135deg,rgba(124,58,237,0.06) 0%,var(--bg-card) 100%)">
      <div class="card-header" style="border-bottom:1px solid rgba(124,58,237,0.2)">
        <span class="card-title" style="display:flex;align-items:center;gap:8px">
          <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:6px;background:rgba(124,58,237,0.2)">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--purple)" stroke-width="2.5"><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg>
          </span>
          Advertiser S2S Endpoint
        </span>
      </div>
      <div class="card-body" style="padding:14px">
        <p style="font-size:12px;color:var(--text-muted);margin:0 0 10px;line-height:1.5">
          This is the URL you give to <strong style="color:var(--text-primary)">advertisers</strong> to configure in their tracker. When their system records a conversion, it fires this URL to notify your network.
        </p>
        <div style="background:var(--bg-secondary);border:1px solid var(--border-color);border-radius:8px;padding:10px;margin-bottom:10px">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
            <span style="font-size:10px;font-weight:600;color:var(--text-muted);letter-spacing:0.05em;text-transform:uppercase">Postback URL</span>
            <button onclick="copyText('advertiserEndpoint','copyBtn1')" id="copyBtn1" style="background:rgba(124,58,237,0.15);border:1px solid rgba(124,58,237,0.3);color:var(--purple);border-radius:5px;padding:3px 10px;font-size:11px;cursor:pointer;font-weight:600;transition:all .15s" onmouseover="this.style.background='rgba(124,58,237,0.28)'" onmouseout="this.style.background='rgba(124,58,237,0.15)'">Copy</button>
          </div>
          <code id="advertiserEndpoint" style="display:block;font-size:11px;color:var(--cyan);word-break:break-all;line-height:1.6;font-family:'JetBrains Mono',monospace"><?= e($advertiserEndpoint) ?></code>
        </div>
        <div style="background:rgba(16,185,129,0.07);border:1px solid rgba(16,185,129,0.2);border-radius:7px;padding:9px 11px">
          <p style="font-size:11px;color:var(--text-muted);margin:0;line-height:1.55">
            <strong style="color:#10b981">Accepted params (only):</strong>
            <code style="color:var(--cyan);font-size:10px">click_id</code> ·
            <code style="color:var(--cyan);font-size:10px">payout</code><br>
            <span style="color:var(--text-muted);font-size:10px">Conversions are recorded immediately as <strong>approved</strong> and de-duplicated by <code>click_id</code>. The global postback then fires automatically with the same values.</span>
          </p>
        </div>
      </div>
    </div>

    <!-- ── Card 2: Your Global Postback URL ── -->
    <div class="card" style="border:1px solid rgba(6,182,212,0.35);background:linear-gradient(135deg,rgba(6,182,212,0.06) 0%,var(--bg-card) 100%)">
      <div class="card-header" style="border-bottom:1px solid rgba(6,182,212,0.2)">
        <span class="card-title" style="display:flex;align-items:center;gap:8px">
          <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:6px;background:rgba(6,182,212,0.2)">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--cyan)" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          </span>
          Your Global Postback URL
        </span>
        <a href="<?= e(SITE_URL) ?>/admin/settings#postback" class="btn btn-secondary btn-xs" style="margin-left:auto">Edit</a>
      </div>
      <div class="card-body" style="padding:14px">

        <?php if ($globalPostbackUrl): ?>
        <p style="font-size:12px;color:var(--text-muted);margin:0 0 10px;line-height:1.5">
          This URL is fired by <strong style="color:var(--text-primary)">your system</strong> on every approved conversion — for all affiliates simultaneously. Use it to ping your own tracking dashboard, analytics, or BI tool.
        </p>

        <div style="background:var(--bg-secondary);border:1px solid var(--border-color);border-radius:8px;padding:10px;margin-bottom:10px">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
            <span style="font-size:10px;font-weight:600;color:var(--text-muted);letter-spacing:0.05em;text-transform:uppercase">Global Postback URL</span>
            <button onclick="copyText('globalPostbackUrl','copyBtn2')" id="copyBtn2" style="background:rgba(6,182,212,0.15);border:1px solid rgba(6,182,212,0.3);color:var(--cyan);border-radius:5px;padding:3px 10px;font-size:11px;cursor:pointer;font-weight:600;transition:all .15s" onmouseover="this.style.background='rgba(6,182,212,0.28)'" onmouseout="this.style.background='rgba(6,182,212,0.15)'">Copy</button>
          </div>
          <code id="globalPostbackUrl" style="display:block;font-size:11px;color:var(--cyan);word-break:break-all;line-height:1.6;font-family:'JetBrains Mono',monospace"><?= e($globalPostbackUrl) ?></code>
        </div>

        <!-- Macro breakdown -->
        <div style="margin-bottom:10px">
          <p style="font-size:10px;font-weight:600;color:var(--text-muted);letter-spacing:0.05em;text-transform:uppercase;margin:0 0 7px">Macros in your URL</p>
          <?php
          $detectedMacros = [];
          foreach ($macros as $macro => $info) {
              if (str_contains($globalPostbackUrl, $macro)) {
                  $detectedMacros[$macro] = $info;
              }
          }
          if ($detectedMacros): ?>
          <div style="display:flex;flex-direction:column;gap:5px">
            <?php foreach ($detectedMacros as $macro => $info): ?>
            <div style="display:flex;align-items:flex-start;gap:8px;background:var(--bg-secondary);border-radius:6px;padding:6px 8px">
              <code style="font-size:10px;color:<?= $info['color'] ?>;white-space:nowrap;font-family:'JetBrains Mono',monospace;flex-shrink:0"><?= e($macro) ?></code>
              <span style="font-size:11px;color:var(--text-muted);line-height:1.4"><?= e($info['desc']) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
          <p style="font-size:11px;color:var(--text-muted);margin:0">No recognized macros found in your URL. Add macros like <code style="color:var(--cyan);font-size:10px">{click_id}</code> or <code style="color:var(--cyan);font-size:10px">{payout}</code> to pass conversion data.</p>
          <?php endif; ?>
        </div>

        <!-- Status badge -->
        <div style="display:flex;align-items:center;gap:6px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.2);border-radius:7px;padding:8px 10px">
          <span style="width:7px;height:7px;border-radius:50%;background:#10b981;box-shadow:0 0 6px #10b981;flex-shrink:0"></span>
          <span style="font-size:11px;color:#10b981;font-weight:600">Active</span>
          <span style="font-size:11px;color:var(--text-muted)">— fires on every non-hidden conversion for all affiliates</span>
        </div>

        <?php else: ?>

        <!-- Empty state -->
        <div style="text-align:center;padding:16px 8px">
          <div style="width:40px;height:40px;border-radius:12px;background:rgba(6,182,212,0.1);display:flex;align-items:center;justify-content:center;margin:0 auto 10px">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--cyan)" stroke-width="1.5" opacity="0.6"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
          </div>
          <p style="font-size:13px;font-weight:600;color:var(--text-primary);margin:0 0 4px">No global postback set</p>
          <p style="font-size:11px;color:var(--text-muted);margin:0 0 12px;line-height:1.5">A global postback fires your URL on every conversion network-wide — useful for pinging your own analytics or a master tracking dashboard.</p>
          <a href="<?= e(SITE_URL) ?>/admin/settings#postback" class="btn btn-primary btn-xs">Configure in Settings →</a>
        </div>

        <?php endif; ?>
      </div>
    </div>

    <!-- ── Card 3: How It Works ── -->
    <div class="card" style="border:1px solid rgba(245,158,11,0.25)">
      <div class="card-header" style="border-bottom:1px solid rgba(245,158,11,0.15)">
        <span class="card-title" style="display:flex;align-items:center;gap:8px">
          <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:6px;background:rgba(245,158,11,0.15)">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
          </span>
          How Postbacks Flow
        </span>
      </div>
      <div class="card-body" style="padding:14px">
        <div style="display:flex;flex-direction:column;gap:0">
          <?php
          $steps = [
              ['icon' => '1', 'color' => 'var(--cyan)', 'bg' => 'rgba(6,182,212,0.12)',
               'title' => 'Affiliate clicks tracking link',
               'body'  => 'Our system generates a unique <code>{click_id}</code> and appends it to the advertiser\'s destination URL.'],
              ['icon' => '2', 'color' => 'var(--purple)', 'bg' => 'rgba(124,58,237,0.12)',
               'title' => 'Advertiser records conversion',
               'body'  => 'The advertiser\'s tracker fires their postback to our endpoint (<code>/postback/</code>) with only <code>click_id</code> and <code>payout</code>.'],
              ['icon' => '3', 'color' => '#10b981', 'bg' => 'rgba(16,185,129,0.12)',
               'title' => 'We validate and record',
               'body'  => 'We validate the <code>click_id</code>, reject duplicates, write the conversion as <em>approved</em>, and credit the affiliate\'s balance instantly.'],
              ['icon' => '4', 'color' => 'var(--cyan)', 'bg' => 'rgba(6,182,212,0.12)',
               'title' => 'Global postback fires',
               'body'  => 'Your configured global postback URL is fired immediately with the same <code>click_id</code> and <code>payout</code> — sending the data to your affiliate tracker.'],
              ['icon' => '5', 'color' => '#f59e0b', 'bg' => 'rgba(245,158,11,0.12)',
               'title' => 'Everything is logged',
               'body'  => 'Each step (inbound receipt, validation result, outbound fire) lands in <strong>postback_logs</strong> for audit and troubleshooting.'],
          ];
          foreach ($steps as $i => $step):
              $isLast = $i === count($steps) - 1;
          ?>
          <div style="display:flex;gap:10px;<?= $isLast ? '' : 'padding-bottom:12px;border-bottom:1px solid var(--border-color);margin-bottom:12px' ?>">
            <div style="flex-shrink:0;width:22px;height:22px;border-radius:50%;background:<?= $step['bg'] ?>;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:<?= $step['color'] ?>;margin-top:1px"><?= $step['icon'] ?></div>
            <div>
              <p style="font-size:12px;font-weight:600;color:var(--text-primary);margin:0 0 2px"><?= $step['title'] ?></p>
              <p style="font-size:11px;color:var(--text-muted);margin:0;line-height:1.5"><?= $step['body'] ?></p>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

  </div><!-- end right sidebar -->
</div><!-- end outer grid -->

<!-- Postback Modal -->
<div class="modal-overlay" id="pbModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title" id="pbModalTitle">New Postback</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading id="pbForm">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="pbId" value="">
        <div class="form-group"><label>Name</label><input type="text" name="name" id="pbName" class="form-control" placeholder="e.g. Network Postback"></div>
        <div class="form-group"><label>Postback URL *</label><input type="url" name="url" id="pbUrl" class="form-control" placeholder="https://network.com/postback?cid={click_id}&payout={payout}" required></div>
        <div class="form-row">
          <div class="form-group">
            <label>Event</label>
            <select name="event" id="pbEvent" class="form-select"><option value="conversion">Conversion</option><option value="click">Click</option><option value="both">Both</option></select>
          </div>
          <div class="form-group">
            <label>Method</label>
            <select name="method" id="pbMethod" class="form-select"><option value="GET">GET</option><option value="POST">POST</option></select>
          </div>
        </div>
        <label class="form-check" style="margin-bottom:12px">
          <input type="checkbox" name="is_global" id="pbGlobal">
          <div class="form-check-indicator"></div>
          <span class="form-check-label">Global Postback (fires for all affiliates)</span>
        </label>
        <div class="form-group" id="pbAffiliateGroup">
          <label>Affiliate (if not global)</label>
          <select name="affiliate_id" id="pbAffiliate" class="form-select">
            <option value="">— Select Affiliate —</option>
            <?php foreach ($affiliates as $aff): ?><option value="<?= $aff['id'] ?>"><?= e($aff['username']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Postback</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function copyText(elementId, btnId) {
  const text = document.getElementById(elementId)?.textContent?.trim();
  if (!text) return;
  navigator.clipboard.writeText(text).then(() => {
    const btn = document.getElementById(btnId);
    if (!btn) return;
    const orig = btn.textContent;
    btn.textContent = '✓ Copied!';
    btn.style.background = 'rgba(16,185,129,0.2)';
    btn.style.borderColor = 'rgba(16,185,129,0.4)';
    btn.style.color = '#10b981';
    setTimeout(() => {
      btn.textContent = orig;
      btn.style.background = '';
      btn.style.borderColor = '';
      btn.style.color = '';
    }, 2000);
  }).catch(() => {
    // Fallback for older browsers
    const range = document.createRange();
    range.selectNode(document.getElementById(elementId));
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    document.execCommand('copy');
    window.getSelection().removeAllRanges();
  });
}
function resetPbForm() {
  document.getElementById('pbModalTitle').textContent = 'New Postback';
  document.getElementById('pbForm').reset();
  document.getElementById('pbId').value = '';
}
function editPb(pb) {
  document.getElementById('pbModalTitle').textContent = 'Edit Postback';
  document.getElementById('pbId').value = pb.id;
  document.getElementById('pbName').value = pb.name || '';
  document.getElementById('pbUrl').value = pb.url || '';
  document.getElementById('pbEvent').value = pb.event || 'conversion';
  document.getElementById('pbMethod').value = pb.method || 'GET';
  document.getElementById('pbGlobal').checked = pb.is_global == 1;
  document.getElementById('pbAffiliate').value = pb.affiliate_id || '';
  App.openModal('pbModal');
}
document.getElementById('pbGlobal')?.addEventListener('change', function() {
  document.getElementById('pbAffiliateGroup').style.display = this.checked ? 'none' : 'block';
});
</script>
