<?php
$db = db();
require_once __DIR__ . '/../../core/webhooks.php';
require_once __DIR__ . '/../../core/migrations/v20261119_03_enterprise_phase3.php';
try { run_migration_v20261119_03(); } catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/webhooks'); }
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    if ($action === 'save') {
        $name   = trim($_POST['name'] ?? '');
        $url    = trim($_POST['url'] ?? '');
        $events = $_POST['events'] ?? ['conversion.created'];
        $eventsStr = implode(',', array_intersect($events, array_keys(WebhookDispatcher::SUPPORTED_EVENTS)));
        if (!$eventsStr) $eventsStr = 'conversion.created';

        if (!$name || !WebhookDispatcher::isAllowedUrl($url)) {
            flash('danger', 'Please provide a valid public HTTP/HTTPS webhook URL.');
            redirect('/admin/webhooks');
        }

        if ($id) {
            $db->prepare("UPDATE webhooks SET name=?, url=?, events=? WHERE id=?")->execute([$name, $url, $eventsStr, $id]);
            flash('success', 'Webhook updated.');
        } else {
            $secret = bin2hex(random_bytes(16));
            $db->prepare("INSERT INTO webhooks (user_id, name, url, events, secret, status) VALUES (?,?,?,?,?,'active')")
               ->execute([$user['id'], $name, $url, $eventsStr, $secret]);
            flash('success', 'Webhook created with HMAC-SHA256 signing secret.');
        }
    } elseif ($action === 'toggle' && $id) {
        $db->prepare("UPDATE webhooks SET status=CASE WHEN status='active' THEN 'paused' ELSE 'active' END WHERE id=?")->execute([$id]);
    } elseif ($action === 'delete' && $id) {
        $db->prepare("DELETE FROM webhook_logs WHERE webhook_id=?")->execute([$id]);
        $db->prepare("DELETE FROM webhooks WHERE id=?")->execute([$id]);
        flash('success', 'Webhook deleted.');
    } elseif ($action === 'test' && $id) {
        $wh = $db->prepare("SELECT * FROM webhooks WHERE id=?");
        $wh->execute([$id]);
        $whRow = $wh->fetch();
        if ($whRow) {
            $res = WebhookDispatcher::sendSingle($whRow, 'conversion.created', [
                'test'           => true,
                'conversion_id'  => 999999,
                'click_id'       => 'test_clk_' . bin2hex(random_bytes(4)),
                'payout'         => 15.00,
                'status'         => 'approved',
                'traffic_source' => 'Facebook',
                'goal_id'        => 'ftd',
            ]);
            if ($res['ok']) {
                flash('success', "Test webhook delivered! HTTP {$res['code']}");
            } else {
                flash('warning', "Test webhook failed (HTTP {$res['code']}): " . substr($res['body'], 0, 120));
            }
        }
    }
    redirect('/admin/webhooks');
}

$webhooks = $db->query("SELECT w.*, (SELECT COUNT(*) FROM webhook_logs l WHERE l.webhook_id=w.id AND l.status='success') AS ok_count, (SELECT COUNT(*) FROM webhook_logs l WHERE l.webhook_id=w.id AND l.status='failed') AS fail_count FROM webhooks w ORDER BY w.id DESC")->fetchAll();
$logs = $db->query("SELECT l.*, w.name AS webhook_name FROM webhook_logs l LEFT JOIN webhooks w ON l.webhook_id=w.id ORDER BY l.id DESC LIMIT 30")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Enterprise Webhooks</h1>
    <p>Real-time HMAC-SHA256 signed event delivery to Zapier, Slack, Discord, CRM, or custom backends.</p>
  </div>
  <button class="btn btn-primary" data-modal="whModal">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
    Add Webhook
  </button>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Configured Endpoints (<?= count($webhooks) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Name</th><th>Endpoint URL</th><th>Events</th><th>Signing Secret (HMAC-SHA256)</th><th>Deliveries</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
        <?php if (empty($webhooks)): ?>
        <tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No webhooks configured yet. Click <strong>Add Webhook</strong> to connect external automations.</p></div></td></tr>
        <?php else: ?>
        <?php foreach ($webhooks as $w): ?>
        <tr>
          <td class="cell-primary"><?= e($w['name']) ?></td>
          <td class="mono" style="font-size:11px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($w['url']) ?></td>
          <td>
            <?php foreach (explode(',', $w['events']) as $ev): ?>
            <span class="badge badge-info" style="font-size:10px;margin-right:2px"><?= e($ev) ?></span>
            <?php endforeach; ?>
          </td>
          <td>
            <div style="display:flex;align-items:center;gap:4px">
              <code style="font-size:11px;background:var(--bg-secondary);padding:2px 6px;border-radius:4px"><?= e(substr($w['secret'], 0, 12)) ?>...</code>
              <button type="button" class="btn btn-secondary btn-xs" onclick="navigator.clipboard.writeText('<?= e($w['secret']) ?>')">Copy</button>
            </div>
          </td>
          <td style="font-size:12px">
            <span class="text-success"><?= (int)$w['ok_count'] ?> ok</span> ·
            <span class="text-danger"><?= (int)$w['fail_count'] ?> fail</span>
          </td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= $w['id'] ?>">
              <button type="submit" class="badge badge-<?= e($w['status']) ?>" style="cursor:pointer;border:none"><?= e($w['status']) ?></button>
            </form>
          </td>
          <td>
            <div style="display:flex;gap:4px">
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="test">
                <input type="hidden" name="id" value="<?= $w['id'] ?>">
                <button type="submit" class="btn btn-secondary btn-xs">Test Ping</button>
              </form>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $w['id'] ?>">
                <button type="submit" class="btn btn-danger btn-xs" data-confirm="Delete this webhook?">Del</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Recent Delivery Logs</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Webhook</th><th>Event</th><th>HTTP Code</th><th>Status</th><th>Response</th><th>Time</th></tr></thead>
      <tbody>
        <?php if (empty($logs)): ?>
        <tr><td colspan="6"><div class="empty-state" style="padding:24px"><p>No webhook deliveries recorded yet.</p></div></td></tr>
        <?php else: ?>
        <?php foreach ($logs as $l): ?>
        <tr>
          <td class="cell-primary"><?= e($l['webhook_name'] ?: '#'.$l['webhook_id']) ?></td>
          <td><span class="badge badge-purple" style="font-size:10px"><?= e($l['event']) ?></span></td>
          <td class="mono"><?= (int)$l['response_code'] ?></td>
          <td><span class="badge badge-<?= $l['status']==='success'?'approved':'rejected' ?>"><?= e($l['status']) ?></span></td>
          <td class="mono text-muted" style="font-size:11px;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($l['response_body'] ?: '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= timeAgo($l['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add Webhook Modal -->
<div class="modal-overlay" id="whModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Add Enterprise Webhook</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="save">
        <div class="form-group">
          <label>Webhook Name *</label>
          <input type="text" name="name" class="form-control" required placeholder="e.g. Zapier CRM Sync">
        </div>
        <div class="form-group">
          <label>Endpoint URL (HTTPS recommended) *</label>
          <input type="url" name="url" class="form-control" required placeholder="https://hooks.zapier.com/hooks/catch/...">
        </div>
        <div class="form-group">
          <label>Subscribe to Events</label>
          <div style="display:flex;flex-direction:column;gap:8px;margin-top:6px">
            <?php foreach (WebhookDispatcher::SUPPORTED_EVENTS as $evKey => $evLabel): ?>
            <label class="form-check">
              <input type="checkbox" name="events[]" value="<?= e($evKey) ?>" <?= $evKey==='conversion.created'?'checked':'' ?>>
              <div class="form-check-indicator"></div>
              <span class="form-check-label"><code><?= e($evKey) ?></code> — <?= e($evLabel) ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Create Webhook</button>
        </div>
      </form>
    </div>
  </div>
</div>
