<?php
$db = db();
$affId = (int)$user['id'];

$pbTestResult = $_SESSION['aff_pb_test_result'] ?? null;
if ($pbTestResult) unset($_SESSION['aff_pb_test_result']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $url = trim($_POST['url'] ?? '');
        $event = $_POST['event'] ?? 'conversion';
        $method = $_POST['method'] ?? 'GET';
        if ($id) {
            $db->prepare("UPDATE postbacks SET name=?, url=?, event=?, method=? WHERE id=? AND affiliate_id=?")->execute([$name, $url, $event, $method, $id, $affId]);
        } else {
            $db->prepare("INSERT INTO postbacks (name, url, event, method, affiliate_id) VALUES (?,?,?,?,?)")->execute([$name, $url, $event, $method, $affId]);
        }
        flash('success', 'Postback saved.');
    } elseif ($action === 'delete') {
        $db->prepare("DELETE FROM postbacks WHERE id=? AND affiliate_id=?")->execute([(int)$_POST['id'], $affId]);
        flash('success', 'Postback deleted.');
    } elseif ($action === 'test_fire') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $db->prepare("SELECT * FROM postbacks WHERE id=? AND affiliate_id=? LIMIT 1");
        $st->execute([$id, $affId]);
        $pb = $st->fetch();
        if ($pb) {
            $macros = [
                '{click_id}'          => 'TEST_CLICK_' . time(),
                '{aff_click_id}'      => 'TEST_CLICK_' . time(),
                '{internal_click_id}' => 'INT_' . time(),
                '{payout}'            => '1.50',
                '{status}'            => 'approved',
                '{transaction_id}'    => 'TX_TEST_' . rand(1000, 9999),
                '{offer_id}'          => '1',
                '{campaign_id}'       => '1',
                '{conversion_id}'     => '999999',
                '{sub1}'              => 'test_sub1',
                '{sub2}'              => 'test_sub2',
                '{sub3}'              => '',
                '{sub4}'              => '',
                '{sub5}'              => '',
                '{country}'           => 'US',
                '{device}'            => 'mobile',
            ];
            $testUrl = str_replace(array_keys($macros), array_map('urlencode', array_values($macros)), (string)$pb['url']);
            $host = parse_url($testUrl, PHP_URL_HOST);
            $ip   = $host ? @gethostbyname($host) : '';
            $isPublic = $ip && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

            if (!$isPublic) {
                $_SESSION['aff_pb_test_result'] = [
                    'ok' => false, 'http_code' => 0, 'url' => $testUrl,
                    'name' => $pb['name'] ?: ('Postback #' . $pb['id']),
                    'body' => 'Blocked: Destination resolves to a private or local IP address.',
                ];
            } else {
                $ch = curl_init($testUrl);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_TIMEOUT        => 6,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_USERAGENT      => 'eliteali.com-PostbackTester/1.0',
                ]);
                if (($pb['method'] ?? 'GET') === 'POST') {
                    curl_setopt($ch, CURLOPT_POST, true);
                }
                $resp = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err  = curl_error($ch);
                curl_close($ch);
                $_SESSION['aff_pb_test_result'] = [
                    'ok'        => $code >= 200 && $code < 300,
                    'http_code' => $code,
                    'url'       => $testUrl,
                    'name'      => $pb['name'] ?: ('Postback #' . $pb['id']),
                    'body'      => $err ? ('cURL Error: ' . $err) : substr((string)$resp, 0, 300),
                ];
            }
        }
    }
    redirect('/affiliate/postbacks');
}

$postbacks = $db->prepare("SELECT * FROM postbacks WHERE affiliate_id=? ORDER BY created_at DESC");
$postbacks->execute([$affId]);
$postbacks = $postbacks->fetchAll();

// Fetch affiliate's recent postback delivery logs (excluding auto_hidden conversions)
$recentPbLogs = [];
try {
    $lgStmt = $db->prepare("SELECT pl.*, c.offer_id
        FROM postback_logs pl
        JOIN conversions c ON c.id = pl.conversion_id
        WHERE c.affiliate_id = ? AND c.status != 'auto_hidden'
        ORDER BY pl.id DESC LIMIT 25");
    $lgStmt->execute([$affId]);
    $recentPbLogs = $lgStmt->fetchAll();
} catch (Exception $e) {}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>My Postbacks</h1>
    <p>Set up postback URLs to receive conversion notifications.</p>
  </div>
  <button class="btn btn-primary" data-modal="pbModal" onclick="document.getElementById('pbForm').reset();document.getElementById('pbId').value=''">
    + Add Postback
  </button>
</div>

<?php if ($pbTestResult): ?>
<div class="card" style="margin-bottom:18px;border-left:3px solid <?= $pbTestResult['ok'] ? 'var(--green)' : 'var(--red)' ?>">
  <div class="card-body" style="padding:14px 18px">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px">
      <strong style="font-size:13px">Live Test Postback Result (<?= e($pbTestResult['name']) ?>)</strong>
      <span class="badge badge-<?= $pbTestResult['ok'] ? 'active' : 'danger' ?>">HTTP <?= (int)$pbTestResult['http_code'] ?></span>
    </div>
    <div class="mono" style="font-size:11px;color:var(--text-muted);word-break:break-all;margin-bottom:6px">URL: <?= e($pbTestResult['url']) ?></div>
    <div style="font-size:12px;background:var(--bg-secondary);padding:8px 10px;border-radius:6px;word-break:break-word">Response: <?= e($pbTestResult['body'] ?: '(empty response body)') ?></div>
  </div>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Postback Information</span></div>
  <div class="card-body">
    <p style="font-size:13px;color:var(--text-secondary);margin-bottom:12px">Configure your server-to-server postback URL below. We'll fire it when a conversion is confirmed.</p>
    <div style="display:flex;flex-wrap:wrap;gap:6px">
      <?php foreach ([
        '{click_id}'       => 'Your tracker\'s click ID (the value you passed as ?click_id= or ?cid= in your tracking link)',
        '{aff_click_id}'   => 'Same as {click_id} — your tracker\'s original click ID',
        '{internal_click_id}' => 'Our internal click ID (use this only if your tracker needs our click ID)',
        '{payout}'         => 'Affiliate payout amount',
        '{status}'         => 'Conversion status: approved, pending, or rejected',
        '{transaction_id}' => 'Advertiser transaction / order ID (if provided)',
        '{offer_id}'       => 'Offer ID',
        '{campaign_id}'    => 'Campaign ID',
        '{conversion_id}'  => 'Our internal conversion ID',
        '{sub1}'           => 'Sub-ID 1 (passed in your tracking link)',
        '{sub2}'           => 'Sub-ID 2',
        '{sub3}'           => 'Sub-ID 3',
        '{sub4}'           => 'Sub-ID 4',
        '{sub5}'           => 'Sub-ID 5',
        '{country}'        => 'Visitor country code (e.g. US)',
        '{device}'         => 'Device type: desktop, mobile, tablet',
      ] as $macro => $desc): ?>
      <span class="badge badge-info" data-tooltip="<?= htmlspecialchars((string)$desc, ENT_QUOTES, 'UTF-8') ?>" style="cursor:help"><?= e($macro) ?></span>
      <?php endforeach; ?>
    </div>
    <p style="font-size:12px;color:var(--text-muted);margin-top:10px">
      💡 <strong>Tip:</strong> Use <code>{click_id}</code> to pass back your own tracker's click ID. Make sure your tracking link includes <code>?click_id=YOUR_CLICK_ID_MACRO</code> so we can store and return it.
    </p>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead><tr><th>Name</th><th>URL</th><th>Event</th><th>Method</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($postbacks as $pb): ?>
        <tr>
          <td data-label="Name" class="cell-primary"><?= e($pb['name'] ?: 'Unnamed') ?></td>
          <td data-label="URL" style="max-width:250px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-family:monospace;font-size:11px;color:var(--text-muted)"><?= e($pb['url']) ?></td>
          <td data-label="Event"><span class="badge badge-info"><?= e($pb['event']) ?></span></td>
          <td data-label="Method" class="text-muted"><?= e($pb['method']) ?></td>
          <td data-label="Status"><span class="badge badge-<?= e($pb['status']) ?>"><?= e($pb['status']) ?></span></td>
          <td data-label="Actions">
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="test_fire">
                <input type="hidden" name="id" value="<?= (int)$pb['id'] ?>">
                <button class="btn btn-success btn-xs">Test Fire</button>
              </form>
              <button class="btn btn-secondary btn-xs" onclick='editPb(<?= json_encode($pb) ?>)'>Edit</button>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $pb['id'] ?>">
                <button class="btn btn-danger btn-xs" data-confirm="Delete this postback?">Del</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($postbacks)): ?><tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No postbacks configured yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card" style="margin-top:20px">
  <div class="card-header">
    <span class="card-title">Recent Postback Delivery Logs</span>
    <span style="font-size:12px;color:var(--text-muted)">Last 25 attempts</span>
  </div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Conv #</th><th>Status</th><th>HTTP</th><th>URL</th><th>Response</th><th>Time</th></tr></thead>
      <tbody>
        <?php foreach ($recentPbLogs as $lg): ?>
        <?php $hc = (int)($lg['http_code'] ?? $lg['status_code'] ?? 0); ?>
        <tr>
          <td class="mono">#<?= (int)($lg['conversion_id'] ?? 0) ?></td>
          <td><span class="badge badge-<?= ($lg['status'] ?? '') === 'success' ? 'active' : 'danger' ?>"><?= e($lg['status'] ?? '—') ?></span></td>
          <td class="mono"><?= $hc ?: '—' ?></td>
          <td class="mono" style="font-size:11px;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($lg['url'] ?? $lg['postback_url'] ?? '') ?>"><?= e($lg['url'] ?? $lg['postback_url'] ?? '—') ?></td>
          <td style="font-size:11px;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($lg['response'] ?? $lg['response_body'] ?? '') ?>"><?= e(substr((string)($lg['response'] ?? $lg['response_body'] ?? '—'), 0, 100)) ?></td>
          <td style="font-size:11px" class="text-muted"><?= !empty($lg['created_at']) ? timeAgo($lg['created_at']) : '—' ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($recentPbLogs)): ?>
        <tr><td colspan="6"><div class="empty-state" style="padding:24px"><p>No postback delivery logs yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal-overlay" id="pbModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Postback URL</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading id="pbForm">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="pbId" value="">
        <div class="form-group"><label>Name</label><input type="text" name="name" id="pbName" class="form-control" placeholder="e.g. My Network"></div>
        <div class="form-group"><label>Postback URL *</label><input type="url" name="url" id="pbUrl" class="form-control" placeholder="https://mytracker.com/postback?clickid={click_id}&payout={payout}&status={status}" required></div>
        <div class="form-row">
          <div class="form-group"><label>Event</label><select name="event" id="pbEvent" class="form-select"><option value="conversion">Conversion</option><option value="click">Click</option><option value="both">Both</option></select></div>
          <div class="form-group"><label>Method</label><select name="method" id="pbMethod" class="form-select"><option value="GET">GET</option><option value="POST">POST</option></select></div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Save</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function editPb(pb) {
  document.getElementById('pbId').value = pb.id;
  document.getElementById('pbName').value = pb.name || '';
  document.getElementById('pbUrl').value = pb.url || '';
  document.getElementById('pbEvent').value = pb.event || 'conversion';
  document.getElementById('pbMethod').value = pb.method || 'GET';
  App.openModal('pbModal');
}
</script>
