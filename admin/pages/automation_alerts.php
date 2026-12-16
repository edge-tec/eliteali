<?php
require_once __DIR__ . '/../../core/migrations/v20261121_02_phase5_currency_feeds_alerts_automation.php';
require_once __DIR__ . '/../../core/services/AlertAutomationService.php';
try { run_migration_v20261121_02(); } catch (Exception $e) {}

$db = db();
$svc = new AlertAutomationService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    try {
        if ($act === 'add_channel') {
            $svc->addChannel(
                trim((string)($_POST['name'] ?? '')),
                (string)($_POST['channel_type'] ?? 'telegram'),
                trim((string)($_POST['target_id'] ?? '')),
                trim((string)($_POST['secret'] ?? '')),
                trim((string)($_POST['events'] ?? 'cap_80,low_wallet,fraud_spike,big_conversion,auto_rule'))
            );
            flash('success', 'Alert channel saved (token/webhook encrypted).');
        } elseif ($act === 'test_alert') {
            $res = $svc->sendAlert('test', 'Test Notification', 'eliteali.com Telegram/Slack real-time alert integration is working!');
            flash($res['sent'] > 0 ? 'success' : 'warning', "Test alert sent={$res['sent']}, failed={$res['failed']}.");
        } elseif ($act === 'add_rule') {
            $svc->addRule($_POST);
            flash('success', 'Auto-optimization rule created.');
        } elseif ($act === 'run_rules') {
            $actions = $svc->evaluateRules();
            flash('info', 'Automation evaluation complete: ' . count($actions) . ' action(s) triggered.');
        } elseif ($act === 'toggle_rule') {
            $rid = (int)($_POST['id'] ?? 0);
            $newSt = ($_POST['status'] ?? '') === 'active' ? 'paused' : 'active';
            $db->prepare("UPDATE automation_rules SET status=? WHERE id=?")->execute([$newSt, $rid]);
            flash('success', 'Rule status updated.');
        } elseif ($act === 'send_digest_now') {
            require_once __DIR__ . '/../../core/services/ExecutiveDigestService.php';
            $dRes = (new ExecutiveDigestService($db))->dispatchDailyDigest(date('Y-m-d'));
            $m = $dRes['metrics'] ?? [];
            flash('success', sprintf(
                "Executive Digest dispatched to %d admin(s) — Today: %d clicks, %d convs, Revenue $%.2f, Net Profit $%.2f.",
                (int)($dRes['notified_admins'] ?? 0), (int)($m['clicks'] ?? 0), (int)($m['conversions'] ?? 0),
                (float)($m['revenue'] ?? 0), (float)($m['net_profit'] ?? 0)
            ));
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('/admin/automation-alerts');
}

$channels = $db->query("SELECT id, name, channel_type, target_id, events, status, created_at FROM alert_channels ORDER BY id DESC")->fetchAll();
$rules = $db->query("SELECT * FROM automation_rules ORDER BY id DESC")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Telegram/Slack Alerts &amp; Smart Automation Rules</h1>
    <p>Receive instant alerts for caps, fraud spikes &amp; big conversions, and auto-blacklist non-converting Sub-IDs.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <form method="POST" style="margin:0"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="send_digest_now"><button class="btn btn-secondary btn-sm">📊 Send Executive Digest Now</button></form>
    <form method="POST" style="margin:0"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="test_alert"><button class="btn btn-secondary btn-sm">Send Test Alert</button></form>
    <form method="POST" style="margin:0"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="run_rules"><button class="btn btn-primary btn-sm">Run Rules Now</button></form>
  </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(380px,1fr));gap:20px;margin-bottom:20px">
  <div class="card">
    <div class="card-header"><span class="card-title">Add Telegram / Slack Alert Channel</span></div>
    <div class="card-body">
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="add_channel">
        <div class="form-row">
          <div class="form-group"><label>Channel Name</label><input type="text" name="name" class="form-control" placeholder="Ops Telegram" required></div>
          <div class="form-group">
            <label>Type</label>
            <select name="channel_type" class="form-select"><option value="telegram">Telegram Bot</option><option value="slack">Slack Webhook</option></select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Telegram Chat ID (leave blank for Slack)</label><input type="text" name="target_id" class="form-control mono" placeholder="-1001234567890"></div>
          <div class="form-group"><label>Bot Token or Slack Webhook URL *</label><input type="password" name="secret" class="form-control" required></div>
        </div>
        <div class="form-group"><label>Events (CSV)</label><input type="text" name="events" class="form-control mono" value="cap_80,low_wallet,fraud_spike,big_conversion,auto_rule"></div>
        <button type="submit" class="btn btn-primary btn-sm">Save Alert Channel</button>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><span class="card-title">Add Auto-Optimization Rule</span></div>
    <div class="card-body">
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="add_rule">
        <div class="form-group"><label>Rule Name</label><input type="text" name="name" class="form-control" placeholder="Block dead Sub1 traffic (200 clicks / 0 convs)" required></div>
        <div class="form-row">
          <div class="form-group"><label>Min Clicks</label><input type="number" name="min_clicks" class="form-control" value="200" min="1"></div>
          <div class="form-group"><label>Max Conversions</label><input type="number" name="max_conversions" class="form-control" value="0" min="0"></div>
          <div class="form-group"><label>Lookback (Hours)</label><input type="number" name="lookback_hours" class="form-control" value="24" min="1"></div>
        </div>
        <div class="form-group">
          <label>Automated Action</label>
          <select name="action_type" class="form-select">
            <option value="blacklist_sub1">Auto-Blacklist Sub1 + Alert</option>
            <option value="alert_only">Alert Admin Only</option>
            <option value="pause_offer">Pause Offer + Alert</option>
          </select>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Create Rule</button>
      </form>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Configured Alert Channels (<?= count($channels) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Name</th><th>Type</th><th>Target</th><th>Subscribed Events</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($channels as $ch): ?>
        <tr>
          <td class="fw-600"><?= e($ch['name']) ?></td>
          <td><span class="badge badge-info"><?= strtoupper(e($ch['channel_type'])) ?></span></td>
          <td class="mono"><?= e($ch['target_id'] ?: 'Webhook') ?></td>
          <td class="mono" style="font-size:11px"><?= e($ch['events']) ?></td>
          <td><span class="badge badge-<?= e($ch['status']) ?>"><?= e($ch['status']) ?></span></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($channels)): ?><tr><td colspan="5"><div class="empty-state" style="padding:20px"><p>No alert channels configured yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Smart Auto-Optimization Rules (<?= count($rules) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Name</th><th>Condition</th><th>Action</th><th>Triggers</th><th>Last Run</th><th>Status</th><th>Toggle</th></tr></thead>
      <tbody>
        <?php foreach ($rules as $r): ?>
        <tr>
          <td class="fw-600"><?= e($r['name']) ?></td>
          <td class="mono">&ge;<?= (int)$r['min_clicks'] ?> clicks, &le;<?= (int)$r['max_conversions'] ?> convs (<?= (int)$r['lookback_hours'] ?>h)</td>
          <td><span class="badge badge-warning"><?= e($r['action_type']) ?></span></td>
          <td class="mono"><?= (int)$r['trigger_count'] ?></td>
          <td style="font-size:12px"><?= e($r['last_triggered_at'] ?: 'Never') ?></td>
          <td><span class="badge badge-<?= $r['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($r['status']) ?></span></td>
          <td>
            <form method="POST" style="margin:0"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="_action" value="toggle_rule"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="status" value="<?= e($r['status']) ?>"><button class="btn btn-secondary btn-xs"><?= $r['status'] === 'active' ? 'Pause' : 'Enable' ?></button></form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rules)): ?><tr><td colspan="7"><div class="empty-state" style="padding:20px"><p>No automation rules created yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
