<?php
$db   = db();
$mgId = (int)$user['id'];

$affStmt = $db->prepare("SELECT id, username, email FROM users WHERE manager_id=? AND role='affiliate' ORDER BY username");
$affStmt->execute([$mgId]);
$myAffs   = $affStmt->fetchAll();
$myAffIds = array_map('intval', array_column($myAffs, 'id'));

$testResult = $_SESSION['mgr_pb_test_result'] ?? null;
if ($testResult) unset($_SESSION['mgr_pb_test_result']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id     = (int)($_POST['id'] ?? 0);
        $affId  = (int)($_POST['affiliate_id'] ?? 0);
        $name   = trim($_POST['name'] ?? '');
        $url    = trim($_POST['url'] ?? '');
        $event  = in_array($_POST['event'] ?? '', ['conversion', 'approved', 'pending', 'rejected', 'click'], true) ? $_POST['event'] : 'conversion';
        $method = ($_POST['method'] ?? 'GET') === 'POST' ? 'POST' : 'GET';

        if (!in_array($affId, $myAffIds, true)) {
            flash('danger', 'Selected affiliate is not assigned to you.');
            redirect('/manager/postbacks');
        }
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            flash('danger', 'Valid HTTP/HTTPS postback URL is required.');
            redirect('/manager/postbacks');
        }

        if ($id > 0 && !empty($myAffIds)) {
            $ph = implode(',', array_fill(0, count($myAffIds), '?'));
            $upd = $db->prepare("UPDATE postbacks SET name=?, url=?, event=?, method=?, affiliate_id=? WHERE id=? AND affiliate_id IN ($ph)");
            $upd->execute(array_merge([$name, $url, $event, $method, $affId, $id], $myAffIds));
            managerAuditLog($user, 'postback.update', 'postback', $id, null, ['affiliate_id' => $affId, 'event' => $event, 'url' => $url], 'Manager updated affiliate postback');
            flash('success', 'Affiliate postback updated.');
        } else {
            $db->prepare("INSERT INTO postbacks (name, url, event, method, affiliate_id) VALUES (?,?,?,?,?)")
               ->execute([$name, $url, $event, $method, $affId]);
            $newId = (int)$db->lastInsertId();
            managerAuditLog($user, 'postback.create', 'postback', $newId, null, ['affiliate_id' => $affId, 'event' => $event, 'url' => $url], 'Manager created affiliate postback');
            notify($affId, 'Postback Configured by Manager', 'Your manager configured an S2S postback ("' . ($name ?: 'Postback #' . $newId) . '") on your account.', 'info');
            flash('success', 'Affiliate postback created.');
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0 && !empty($myAffIds)) {
            $ph = implode(',', array_fill(0, count($myAffIds), '?'));
            $del = $db->prepare("DELETE FROM postbacks WHERE id=? AND affiliate_id IN ($ph)");
            $del->execute(array_merge([$id], $myAffIds));
            if ($del->rowCount() > 0) {
                managerAuditLog($user, 'postback.delete', 'postback', $id, null, null, 'Manager deleted affiliate postback');
                flash('success', 'Postback deleted.');
            }
        }
    } elseif ($action === 'test_fire') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0 && !empty($myAffIds)) {
            $ph = implode(',', array_fill(0, count($myAffIds), '?'));
            $st = $db->prepare("SELECT pb.*, u.username AS aff_name FROM postbacks pb JOIN users u ON u.id=pb.affiliate_id WHERE pb.id=? AND pb.affiliate_id IN ($ph)");
            $st->execute(array_merge([$id], $myAffIds));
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
                    $_SESSION['mgr_pb_test_result'] = [
                        'ok' => false, 'http_code' => 0, 'url' => $testUrl,
                        'aff' => $pb['aff_name'], 'body' => 'Blocked: Destination resolves to a private/local IP address.',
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
                    $_SESSION['mgr_pb_test_result'] = [
                        'ok'        => $code >= 200 && $code < 300,
                        'http_code' => $code,
                        'url'       => $testUrl,
                        'aff'       => $pb['aff_name'],
                        'body'      => $err ? ('cURL Error: ' . $err) : substr((string)$resp, 0, 300),
                    ];
                    managerAuditLog($user, 'postback.test_fire', 'postback', $id, null, ['http_code' => $code, 'affiliate' => $pb['aff_name']], 'Fired live test S2S postback');
                }
            }
        }
    }
    redirect('/manager/postbacks');
}

$affFilter = (int)($_GET['affiliate_id'] ?? 0);
$postbacks = [];
if (!empty($myAffIds)) {
    $scope = ($affFilter > 0 && in_array($affFilter, $myAffIds, true)) ? [$affFilter] : $myAffIds;
    $ph = implode(',', array_fill(0, count($scope), '?'));
    $st = $db->prepare("SELECT pb.*, u.username AS affiliate_name FROM postbacks pb JOIN users u ON u.id=pb.affiliate_id WHERE pb.affiliate_id IN ($ph) ORDER BY pb.created_at DESC");
    $st->execute($scope);
    $postbacks = $st->fetchAll();
}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Affiliate Postbacks &amp; Live S2S Tester</h1>
    <p>Configure S2S postback URLs for your assigned affiliates and fire live test postbacks to verify HTTP responses.</p>
  </div>
  <?php if (!empty($myAffs)): ?>
  <button class="btn btn-primary" onclick="openAddPb()">+ Add Affiliate Postback</button>
  <?php endif; ?>
</div>

<?php if ($testResult): ?>
<div class="card" style="margin-bottom:18px;border-left:3px solid <?= $testResult['ok'] ? 'var(--green)' : 'var(--red)' ?>">
  <div class="card-body" style="padding:14px 18px">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px">
      <strong style="font-size:13px">Live Test Postback Result (<?= e($testResult['aff']) ?>)</strong>
      <span class="badge badge-<?= $testResult['ok'] ? 'active' : 'danger' ?>">HTTP <?= (int)$testResult['http_code'] ?></span>
    </div>
    <div class="mono" style="font-size:11px;color:var(--text-muted);word-break:break-all;margin-bottom:6px">URL: <?= e($testResult['url']) ?></div>
    <div style="font-size:12px;background:var(--bg-secondary);padding:8px 10px;border-radius:6px;word-break:break-word">Response: <?= e($testResult['body'] ?: '(empty response body)') ?></div>
  </div>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 16px">
    <form method="GET" class="filter-bar">
      <select name="affiliate_id" class="form-select" style="width:200px">
        <option value="">All My Affiliates</option>
        <?php foreach ($myAffs as $a): ?>
        <option value="<?= (int)$a['id'] ?>" <?= $affFilter === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['username']) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/manager/postbacks" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Affiliate</th><th>Name</th><th>Postback URL</th><th>Event</th><th>Method</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($postbacks as $pb): ?>
        <tr>
          <td class="cell-primary"><?= e($pb['affiliate_name']) ?></td>
          <td><?= e($pb['name'] ?: 'Unnamed') ?></td>
          <td class="mono" style="font-size:11px;max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($pb['url']) ?>"><?= e($pb['url']) ?></td>
          <td><span class="badge badge-info"><?= e($pb['event']) ?></span></td>
          <td class="text-muted"><?= e($pb['method']) ?></td>
          <td><span class="badge badge-<?= e($pb['status'] ?? 'active') ?>"><?= e($pb['status'] ?? 'active') ?></span></td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="test_fire">
                <input type="hidden" name="id" value="<?= (int)$pb['id'] ?>">
                <button type="submit" class="btn btn-success btn-xs">Test Fire</button>
              </form>
              <button type="button" class="btn btn-secondary btn-xs" onclick='openEditPb(<?= json_encode($pb) ?>)'>Edit</button>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$pb['id'] ?>">
                <button type="submit" class="btn btn-danger btn-xs" data-confirm="Delete this affiliate postback?">Del</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($postbacks)): ?>
        <tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No postbacks configured for your affiliates yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add / Edit Postback Modal -->
<div class="modal-overlay" id="mgrPbModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title" id="mgrPbTitle">Add Affiliate Postback</h3>
      <button type="button" class="modal-close" onclick="document.getElementById('mgrPbModal').classList.remove('open')">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" id="mgrPbForm" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="mpbId" value="">
        <div class="form-row">
          <div class="form-group">
            <label>Affiliate *</label>
            <select name="affiliate_id" id="mpbAff" class="form-select" required>
              <option value="">— Select Affiliate —</option>
              <?php foreach ($myAffs as $a): ?>
              <option value="<?= (int)$a['id'] ?>"><?= e($a['username']) ?> (<?= e($a['email']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Label / Name</label>
            <input type="text" name="name" id="mpbName" class="form-control" placeholder="e.g. Voluum Global Postback">
          </div>
        </div>
        <div class="form-group">
          <label>Postback URL * <small style="color:var(--text-muted)">(Macros: {click_id}, {payout}, {status}, {transaction_id}, {sub1})</small></label>
          <input type="url" name="url" id="mpbUrl" class="form-control mono" placeholder="https://tracker.example.com/postback?cid={click_id}&payout={payout}" required>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Trigger Event</label>
            <select name="event" id="mpbEvent" class="form-select">
              <option value="conversion">All Conversions</option>
              <option value="approved">Approved Only</option>
              <option value="pending">Pending</option>
              <option value="rejected">Rejected</option>
            </select>
          </div>
          <div class="form-group">
            <label>HTTP Method</label>
            <select name="method" id="mpbMethod" class="form-select">
              <option value="GET">GET</option>
              <option value="POST">POST</option>
            </select>
          </div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary" onclick="document.getElementById('mgrPbModal').classList.remove('open')">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Postback</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function openAddPb() {
  document.getElementById('mgrPbForm').reset();
  document.getElementById('mpbId').value = '';
  document.getElementById('mgrPbTitle').textContent = 'Add Affiliate Postback';
  document.getElementById('mgrPbModal').classList.add('open');
}
function openEditPb(pb) {
  document.getElementById('mpbId').value = pb.id;
  document.getElementById('mpbAff').value = pb.affiliate_id;
  document.getElementById('mpbName').value = pb.name || '';
  document.getElementById('mpbUrl').value = pb.url || '';
  document.getElementById('mpbEvent').value = pb.event || 'conversion';
  document.getElementById('mpbMethod').value = pb.method || 'GET';
  document.getElementById('mgrPbTitle').textContent = 'Edit Affiliate Postback #' + pb.id;
  document.getElementById('mgrPbModal').classList.add('open');
}
</script>
