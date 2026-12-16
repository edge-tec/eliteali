<?php
require_once __DIR__ . '/../../core/migrations/v20261120_02_enterprise_ctit_subid_fraud.php';
require_once __DIR__ . '/../../core/services/CtitFraudService.php';
try { run_migration_v20261120_02(); } catch (Exception $e) {}

$db = db();
$svc = new CtitFraudService($db);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="subid_blacklist_' . date('Ymd_His') . '.csv"');
    echo $svc->exportBlacklistCsv();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';
    try {
        if ($act === 'add_blacklist') {
            $svc->addBlacklistEntry($_POST, (int)$user['id'], $user['role']);
            flash('success', 'Sub-ID blacklist rule added.');
        } elseif ($act === 'toggle_blacklist') {
            $rid = (int)($_POST['id'] ?? 0);
            $newStatus = ($_POST['status'] ?? '') === 'active' ? 'disabled' : 'active';
            $db->prepare("UPDATE subid_blacklist SET status=? WHERE id=?")->execute([$newStatus, $rid]);
            flash('success', 'Blacklist rule status updated.');
        } elseif ($act === 'import_csv') {
            $csv = '';
            if (!empty($_FILES['csv_file']['tmp_name'])) {
                $csv = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
            } elseif (!empty($_POST['csv_text'])) {
                $csv = (string)$_POST['csv_text'];
            }
            $res = $svc->importBlacklistCsv($csv, (int)$user['id'], $user['role']);
            flash('success', "Imported {$res['imported']} rule(s), skipped {$res['skipped']}.");
        } elseif ($act === 'add_ctit_rule') {
            $svc->saveCtitRule($_POST, (int)$user['id'], $user['role']);
            flash('success', 'CTIT fraud policy saved.');
        } elseif ($act === 'toggle_ctit_rule') {
            $rid = (int)($_POST['id'] ?? 0);
            $newStatus = ($_POST['status'] ?? '') === 'active' ? 'paused' : 'active';
            $db->prepare("UPDATE ctit_rules SET status=? WHERE id=?")->execute([$newStatus, $rid]);
            flash('success', 'CTIT rule status updated.');
        } elseif ($act === 'review_decision') {
            $cid = (int)($_POST['conv_id'] ?? 0);
            $dec = ($_POST['decision'] ?? '') === 'approve' ? 'approved' : 'rejected';
            if ($cid > 0) {
                $cs = $db->prepare("SELECT * FROM conversions WHERE id=? LIMIT 1");
                $cs->execute([$cid]);
                $conv = $cs->fetch();
                if ($conv) {
                    $db->prepare("UPDATE conversions SET status=?, review_status=? WHERE id=?")
                       ->execute([$dec, $dec === 'approved' ? 'cleared' : 'rejected', $cid]);
                    if ($dec === 'rejected' && !empty($conv['advertiser_id']) && !empty($conv['billing_tx_id'])) {
                        try {
                            require_once __DIR__ . '/../../core/services/AdvertiserWalletService.php';
                            (new AdvertiserWalletService($db))->refundConversion((int)$conv['advertiser_id'], $cid, (float)($conv['advertiser_payout'] ?? $conv['payout']), (int)$user['id'], $user['role'], 'CTIT review rejection');
                        } catch (Throwable $e) {}
                    }
                    try {
                        (new AuditService($db))->log((int)$user['id'], $user['role'], 'conversion.ctit_review_' . $dec, 'conversion', (string)$cid, ['status' => $conv['status']], ['status' => $dec], 'Manual CTIT fraud review');
                    } catch (Throwable $e) {}
                    flash('success', "Conversion #{$cid} marked {$dec}.");
                }
            }
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('/admin/subid-blacklist');
}

$blacklist = $db->query("SELECT * FROM subid_blacklist ORDER BY id DESC LIMIT 200")->fetchAll();
$ctitRules = $db->query("SELECT * FROM ctit_rules ORDER BY id DESC LIMIT 100")->fetchAll();
$reviewQueue = [];
try {
    $reviewQueue = $db->query("SELECT id, click_id, offer_id, affiliate_id, payout, ctit_seconds, ctit_status, fraud_score, fraud_reasons, status, created_at FROM conversions WHERE ctit_status IN ('too_short','expired','anomalous_pattern') OR review_status='manual_review' ORDER BY id DESC LIMIT 50")->fetchAll();
} catch (Exception $e) {}
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>CTIT Fraud Protection &amp; Sub-ID Blacklist</h1>
    <p>Configure Click-to-Conversion Time thresholds, placement blacklists, and review flagged conversions.</p>
  </div>
  <div>
    <a href="/admin/subid-blacklist?export=csv" class="btn btn-secondary btn-sm">Export Blacklist CSV</a>
  </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(380px,1fr));gap:20px;margin-bottom:20px">
  <div class="card">
    <div class="card-header"><span class="card-title">Add Sub-ID Blacklist Rule</span></div>
    <div class="card-body">
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="add_blacklist">
        <div class="form-row">
          <div class="form-group">
            <label>Scope</label>
            <select name="scope_type" class="form-select">
              <option value="global">Global</option>
              <option value="affiliate">Affiliate</option>
              <option value="advertiser">Advertiser</option>
              <option value="offer">Offer</option>
            </select>
          </div>
          <div class="form-group">
            <label>Scope ID (optional)</label>
            <input type="number" name="scope_id" class="form-control" placeholder="ID for non-global">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Parameter</label>
            <select name="param_name" class="form-select">
              <?php foreach (CtitFraudService::SUPPORTED_PARAMS as $p): ?>
                <option value="<?= e($p) ?>"><?= e($p) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Match Type</label>
            <select name="match_type" class="form-select">
              <option value="exact">Exact Match</option>
              <option value="prefix">Prefix</option>
              <option value="wildcard">Wildcard (* / ?)</option>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Pattern / Value</label>
            <input type="text" name="pattern" class="form-control" placeholder="e.g. bad_pub_123 or bot_*" required>
          </div>
          <div class="form-group">
            <label>Action</label>
            <select name="action" class="form-select">
              <option value="block_click">Block Click</option>
              <option value="flag_conversion">Flag Conversion</option>
              <option value="reject_conversion">Reject Conversion</option>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Reason</label>
            <input type="text" name="reason" class="form-control" placeholder="Fraudulent placement">
          </div>
          <div class="form-group">
            <label>Expires At (optional)</label>
            <input type="datetime-local" name="expires_at" class="form-control">
          </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Add Blacklist Rule</button>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><span class="card-title">Add CTIT Threshold Policy</span></div>
    <div class="card-body">
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="_action" value="add_ctit_rule">
        <div class="form-row">
          <div class="form-group">
            <label>Scope</label>
            <select name="scope_type" class="form-select">
              <option value="global">Global</option>
              <option value="offer">Offer</option>
              <option value="advertiser">Advertiser</option>
              <option value="affiliate">Affiliate</option>
            </select>
          </div>
          <div class="form-group">
            <label>Scope ID</label>
            <input type="number" name="scope_id" class="form-control" placeholder="Blank for global">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Min CTIT (sec)</label>
            <input type="number" name="min_ctit_seconds" class="form-control" value="3" min="0">
          </div>
          <div class="form-group">
            <label>Max Attribution (sec)</label>
            <input type="number" name="max_attribution_seconds" class="form-control" value="2592000" min="60">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Short CTIT Action</label>
            <select name="action_short" class="form-select">
              <option value="flag">Flag</option>
              <option value="review">Manual Review</option>
              <option value="reject">Reject</option>
            </select>
          </div>
          <div class="form-group">
            <label>Expired Action</label>
            <select name="action_expired" class="form-select">
              <option value="flag">Flag</option>
              <option value="review">Manual Review</option>
              <option value="reject">Reject</option>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Fraud Score Penalty</label>
            <input type="number" name="score_penalty" class="form-control" value="35" min="0" max="100">
          </div>
          <div class="form-group">
            <label>Repeat Pattern Threshold</label>
            <input type="number" name="repeat_threshold" class="form-control" value="3" min="2" max="50">
          </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Save CTIT Policy</button>
      </form>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Bulk CSV Import (Sub-ID Blacklist)</span></div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="import_csv">
      <p style="font-size:12px;color:var(--text-muted);margin-bottom:8px">Format: <code>scope_type,scope_id,param_name,match_type,pattern,action,reason,expires_at</code></p>
      <textarea name="csv_text" class="form-control" rows="3" placeholder="global,,sub1,exact,bad_pub_99,block_click,Click farm,"></textarea>
      <div style="margin-top:8px;display:flex;gap:10px;align-items:center">
        <input type="file" name="csv_file" accept=".csv,text/csv">
        <button type="submit" class="btn btn-secondary btn-sm">Import CSV</button>
      </div>
    </form>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Active Sub-ID Blacklist (<?= count($blacklist) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Scope</th><th>Param</th><th>Match</th><th>Pattern</th><th>Action</th><th>Expires</th><th>Status</th><th>Toggle</th></tr></thead>
      <tbody>
        <?php foreach ($blacklist as $b): ?>
        <tr>
          <td class="mono">#<?= (int)$b['id'] ?></td>
          <td><?= e($b['scope_type']) ?><?= $b['scope_id'] ? ' #' . (int)$b['scope_id'] : '' ?></td>
          <td class="mono"><?= e($b['param_name']) ?></td>
          <td><?= e($b['match_type']) ?></td>
          <td class="mono fw-600"><?= e($b['pattern']) ?></td>
          <td><span class="badge badge-warning"><?= e($b['action']) ?></span></td>
          <td style="font-size:12px"><?= e($b['expires_at'] ?: 'Never') ?></td>
          <td><span class="badge badge-<?= $b['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($b['status']) ?></span></td>
          <td>
            <form method="POST" style="margin:0">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="toggle_blacklist">
              <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
              <input type="hidden" name="status" value="<?= e($b['status']) ?>">
              <button type="submit" class="btn btn-secondary btn-xs"><?= $b['status'] === 'active' ? 'Disable' : 'Enable' ?></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($blacklist)): ?><tr><td colspan="9"><div class="empty-state" style="padding:24px"><p>No Sub-ID blacklist entries.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">CTIT Policies (<?= count($ctitRules) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>ID</th><th>Scope</th><th>Min CTIT</th><th>Max Window</th><th>Short Action</th><th>Expired Action</th><th>Penalty</th><th>Status</th><th>Toggle</th></tr></thead>
      <tbody>
        <?php foreach ($ctitRules as $r): ?>
        <tr>
          <td class="mono">#<?= (int)$r['id'] ?></td>
          <td><?= e($r['scope_type']) ?><?= $r['scope_id'] ? ' #' . (int)$r['scope_id'] : '' ?></td>
          <td class="mono"><?= (int)$r['min_ctit_seconds'] ?>s</td>
          <td class="mono"><?= (int)$r['max_attribution_seconds'] ?>s</td>
          <td><span class="badge badge-warning"><?= e($r['action_short']) ?></span></td>
          <td><span class="badge badge-warning"><?= e($r['action_expired']) ?></span></td>
          <td class="mono">+<?= (int)$r['score_penalty'] ?></td>
          <td><span class="badge badge-<?= $r['status'] === 'active' ? 'active' : 'paused' ?>"><?= e($r['status']) ?></span></td>
          <td>
            <form method="POST" style="margin:0">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="toggle_ctit_rule">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <input type="hidden" name="status" value="<?= e($r['status']) ?>">
              <button type="submit" class="btn btn-secondary btn-xs"><?= $r['status'] === 'active' ? 'Pause' : 'Activate' ?></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">CTIT Anomaly &amp; Manual Review Queue (<?= count($reviewQueue) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Conv ID</th><th>Offer</th><th>Affiliate</th><th>CTIT</th><th>CTIT Status</th><th>Fraud Score</th><th>Status</th><th>Date</th><th>Review</th></tr></thead>
      <tbody>
        <?php foreach ($reviewQueue as $c): ?>
        <tr>
          <td class="mono">#<?= (int)$c['id'] ?></td>
          <td>#<?= (int)$c['offer_id'] ?></td>
          <td>#<?= (int)$c['affiliate_id'] ?></td>
          <td class="mono"><?= $c['ctit_seconds'] !== null ? (int)$c['ctit_seconds'] . 's' : '—' ?></td>
          <td><span class="badge badge-warning"><?= e($c['ctit_status'] ?: 'review') ?></span></td>
          <td class="mono"><?= (int)$c['fraud_score'] ?>/100</td>
          <td><span class="badge badge-<?= e($c['status']) ?>"><?= e($c['status']) ?></span></td>
          <td style="font-size:12px"><?= e($c['created_at']) ?></td>
          <td>
            <form method="POST" style="display:inline;margin:0">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="review_decision">
              <input type="hidden" name="conv_id" value="<?= (int)$c['id'] ?>">
              <button type="submit" name="decision" value="approve" class="btn btn-success btn-xs">Approve</button>
              <button type="submit" name="decision" value="reject" class="btn btn-danger btn-xs">Reject</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($reviewQueue)): ?><tr><td colspan="9"><div class="empty-state" style="padding:24px"><p>No conversions in manual review queue.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
