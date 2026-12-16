<?php
if (!managerHasPerm($user, 'view_conversions')) {
    echo '<div class="page-header"><div class="page-header-left"><h1>Fraud Monitoring</h1></div></div>';
    echo '<div class="alert alert-warning">You do not have permission to view affiliate conversions or fraud monitoring. Contact your admin.</div>';
    return;
}
require_once __DIR__ . '/../../core/migrations/v20261120_02_enterprise_ctit_subid_fraud.php';
require_once __DIR__ . '/../../core/services/CtitFraudService.php';
try { run_migration_v20261120_02(); } catch (Exception $e) {}

$db    = db();
$mgrId = (int)$user['id'];
$svc   = new CtitFraudService($db);
$canManageFraud = managerHasPerm($user, 'manage_fraud');

// Handle fraud actions (Warn Affiliate, Escalate to Admin, Blacklist SubID)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    if (!$canManageFraud) {
        flash('danger', 'You do not have permission to perform fraud enforcement actions.');
        redirect('/manager/fraud');
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'warn_affiliate') {
        $affId = (int)($_POST['affiliate_id'] ?? 0);
        $convId = (int)($_POST['conversion_id'] ?? 0);
        $msg = trim($_POST['message'] ?? '');
        $chk = $db->prepare("SELECT id, username FROM users WHERE id=? AND manager_id=? AND role='affiliate'");
        $chk->execute([$affId, $mgrId]);
        $aff = $chk->fetch();
        if ($aff && $msg !== '') {
            notify($affId, 'Traffic Quality Warning (Conv #' . $convId . ')', $msg, 'warning');
            managerAuditLog($user, 'fraud.warn_affiliate', 'user', $affId, null, ['conversion_id' => $convId, 'message' => $msg], 'Sent traffic quality warning');
            flash('success', 'Warning sent to ' . $aff['username'] . '.');
        } else {
            flash('danger', 'Could not send warning. Verify affiliate and message.');
        }
    } elseif ($action === 'escalate_admin') {
        $convId = (int)($_POST['conversion_id'] ?? 0);
        $notes  = trim($_POST['notes'] ?? '');
        $chk = $db->prepare("SELECT c.id, c.offer_id, c.fraud_score, c.ctit_status, u.username AS aff_name, o.name AS offer_name
            FROM conversions c
            JOIN users u ON u.id = c.affiliate_id
            LEFT JOIN offers o ON o.id = c.offer_id
            WHERE c.id = ? AND u.manager_id = ? AND c.status != 'auto_hidden'");
        $chk->execute([$convId, $mgrId]);
        $conv = $chk->fetch();
        if ($conv) {
            $admins = $db->query("SELECT id FROM users WHERE role='admin' AND status='active'")->fetchAll(PDO::FETCH_COLUMN);
            $summary = "Manager @{$user['username']} escalated Conv #{$conv['id']} (Affiliate: {$conv['aff_name']}, Offer: " . ($conv['offer_name'] ?: '#' . $conv['offer_id']) . ", Score: {$conv['fraud_score']}/100, CTIT: " . ($conv['ctit_status'] ?: 'n/a') . "). " . ($notes ? "Notes: {$notes}" : '');
            foreach ($admins as $admId) {
                notify((int)$admId, 'Fraud Escalation: Conv #' . $conv['id'], $summary, 'danger');
            }
            managerAuditLog($user, 'fraud.escalate_admin', 'conversion', $conv['id'], null, ['affiliate' => $conv['aff_name'], 'fraud_score' => $conv['fraud_score']], $notes ?: 'Escalated suspicious conversion to Admin');
            flash('success', 'Escalated conversion #' . $conv['id'] . ' to Admin.');
        } else {
            flash('danger', 'Conversion not found in your team.');
        }
    } elseif ($action === 'blacklist_subid') {
        $affId   = (int)($_POST['affiliate_id'] ?? 0);
        $pattern = trim($_POST['pattern'] ?? '');
        $ruleAct = in_array($_POST['rule_action'] ?? '', ['block_click', 'flag_conversion', 'reject_conversion'], true) ? $_POST['rule_action'] : 'block_click';
        $reason  = trim($_POST['reason'] ?? 'Blocked by manager due to fraud monitoring');

        $chk = $db->prepare("SELECT id, username FROM users WHERE id=? AND manager_id=? AND role='affiliate'");
        $chk->execute([$affId, $mgrId]);
        $aff = $chk->fetch();
        if ($aff && $pattern !== '') {
            try {
                $svc->addBlacklistEntry([
                    'scope_type' => 'affiliate',
                    'scope_id'   => $affId,
                    'param_name' => 'sub1',
                    'match_type' => 'exact',
                    'pattern'    => $pattern,
                    'action'     => $ruleAct,
                    'reason'     => $reason,
                    'status'     => 'active',
                ], $mgrId, 'manager');
                managerAuditLog($user, 'fraud.blacklist_subid', 'subid_blacklist', $affId, null, ['affiliate' => $aff['username'], 'sub1' => $pattern, 'rule_action' => $ruleAct], $reason);
                flash('success', "Sub1 '{$pattern}' blacklisted for {$aff['username']}.");
            } catch (Exception $e) {
                flash('danger', 'Failed to add SubID blacklist: ' . $e->getMessage());
            }
        } else {
            flash('danger', 'Invalid affiliate or empty SubID pattern.');
        }
    }
    redirect('/manager/fraud');
}

// Filters
$affFilter = (int)($_GET['affiliate_id'] ?? 0);
$minScore  = max(0, min(100, (int)($_GET['min_score'] ?? 50)));
$dateFrom  = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo    = $_GET['to']   ?? date('Y-m-d');

$affListStmt = $db->prepare("SELECT id, username FROM users WHERE manager_id=? AND role='affiliate' ORDER BY username");
$affListStmt->execute([$mgrId]);
$myAffs = $affListStmt->fetchAll();

$flagged = [];
try {
    $where  = ["u.manager_id = ?", "c.status != 'auto_hidden'", "DATE(c.created_at) BETWEEN ? AND ?", "(c.fraud_score >= ? OR c.ctit_status IN ('too_short','expired','anomalous_pattern'))"];
    $params = [$mgrId, $dateFrom, $dateTo, $minScore];
    if ($affFilter > 0) {
        $where[]  = "c.affiliate_id = ?";
        $params[] = $affFilter;
    }
    $whereSql = implode(' AND ', $where);
    $st = $db->prepare("SELECT c.id, c.offer_id, o.name AS offer_name, c.affiliate_id, u.username AS aff_name, c.payout, c.sub1, c.ctit_seconds, c.ctit_status, c.fraud_score, c.fraud_reasons, c.status, c.created_at
                        FROM conversions c
                        JOIN users u ON u.id = c.affiliate_id
                        LEFT JOIN offers o ON o.id = c.offer_id
                        WHERE {$whereSql}
                        ORDER BY c.id DESC LIMIT 150");
    $st->execute($params);
    $flagged = $st->fetchAll();
} catch (Exception $e) {}
?>
<div class="page-header">
  <div class="page-header-left">
    <h1>Fraud Monitoring (My Affiliates)</h1>
    <p>Inspect CTIT anomalies and high fraud-score traffic, blacklist bad SubIDs, warn affiliates, or escalate to Admin.</p>
  </div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-body" style="padding:14px 16px">
    <form method="GET" class="filter-bar">
      <select name="affiliate_id" class="form-select" style="width:170px">
        <option value="">All My Affiliates</option>
        <?php foreach ($myAffs as $a): ?>
        <option value="<?= (int)$a['id'] ?>" <?= $affFilter === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['username']) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="date" name="from" value="<?= e($dateFrom) ?>" class="form-control" style="width:150px">
      <input type="date" name="to" value="<?= e($dateTo) ?>" class="form-control" style="width:150px">
      <select name="min_score" class="form-select" style="width:150px">
        <?php foreach ([30=>'Score >= 30', 50=>'Score >= 50', 70=>'Score >= 70', 85=>'Score >= 85'] as $sv => $sl): ?>
        <option value="<?= $sv ?>" <?= $minScore === $sv ? 'selected' : '' ?>><?= $sl ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <a href="/manager/fraud" class="btn btn-secondary btn-sm">Reset</a>
    </form>
  </div>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table">
      <thead><tr><th>Conv ID</th><th>Affiliate</th><th>Offer</th><th>Sub1</th><th>CTIT</th><th>Score &amp; Reasons</th><th>Status</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($flagged as $c): ?>
        <?php
          $reasonsText = '';
          if (!empty($c['fraud_reasons'])) {
              $dec = json_decode((string)$c['fraud_reasons'], true);
              $reasonsText = is_array($dec) ? implode(', ', $dec) : (string)$c['fraud_reasons'];
          }
        ?>
        <tr>
          <td class="mono">#<?= (int)$c['id'] ?></td>
          <td class="cell-primary"><?= e($c['aff_name']) ?></td>
          <td>
            <div><?= e($c['offer_name'] ?: ('Offer #' . (int)$c['offer_id'])) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= formatMoney((float)$c['payout']) ?></div>
          </td>
          <td class="mono" style="font-size:11px"><?= e($c['sub1'] ?: '—') ?></td>
          <td>
            <div class="mono"><?= $c['ctit_seconds'] !== null ? (int)$c['ctit_seconds'] . 's' : '—' ?></div>
            <?php if (!empty($c['ctit_status'])): ?><span class="badge badge-warning" style="font-size:10px"><?= e($c['ctit_status']) ?></span><?php endif; ?>
          </td>
          <td style="max-width:220px">
            <div class="mono fw-600" style="color:<?= (int)$c['fraud_score'] >= 75 ? 'var(--red)' : 'var(--yellow)' ?>"><?= (int)$c['fraud_score'] ?>/100</div>
            <?php if ($reasonsText !== ''): ?>
            <div style="font-size:11px;color:var(--text-muted);white-space:normal"><?= e($reasonsText) ?></div>
            <?php endif; ?>
          </td>
          <td><span class="badge badge-<?= e($c['status']) ?>"><?= e($c['status']) ?></span></td>
          <td style="font-size:12px" class="text-muted"><?= date('M j, H:i', strtotime($c['created_at'])) ?></td>
          <td>
            <?php if ($canManageFraud): ?>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <?php if (!empty($c['sub1'])): ?>
              <button type="button" class="btn btn-danger btn-xs" onclick="openBlacklistModal(<?= (int)$c['affiliate_id'] ?>, '<?= e(addslashes($c['aff_name'])) ?>', '<?= e(addslashes($c['sub1'])) ?>')">Block Sub1</button>
              <?php endif; ?>
              <button type="button" class="btn btn-warning btn-xs" onclick="openWarnModal(<?= (int)$c['affiliate_id'] ?>, <?= (int)$c['id'] ?>, '<?= e(addslashes($c['aff_name'])) ?>')">Warn</button>
              <button type="button" class="btn btn-secondary btn-xs" onclick="openEscalateModal(<?= (int)$c['id'] ?>)">Escalate</button>
            </div>
            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($flagged)): ?><tr><td colspan="9"><div class="empty-state" style="padding:32px"><p>No high-risk or CTIT-flagged conversions for your affiliates in this range.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Blacklist Sub1 Modal -->
<div class="modal-overlay" id="blModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Blacklist Affiliate Sub1</h3><button type="button" class="modal-close" onclick="document.getElementById('blModal').classList.remove('open')">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="blacklist_subid">
        <input type="hidden" name="affiliate_id" id="blAffId">
        <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">Block traffic from affiliate <strong id="blAffName"></strong> matching Sub1:</p>
        <div class="form-group"><label>Sub1 Pattern *</label><input type="text" name="pattern" id="blPattern" class="form-control mono" required></div>
        <div class="form-group">
          <label>Enforcement Action</label>
          <select name="rule_action" class="form-select">
            <option value="block_click">Block Click</option>
            <option value="flag_conversion">Flag Conversion</option>
            <option value="reject_conversion">Auto-Reject Conversion</option>
          </select>
        </div>
        <div class="form-group"><label>Reason</label><input type="text" name="reason" class="form-control" value="Suspicious traffic flagged by manager"></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:14px">
          <button type="button" class="btn btn-secondary" onclick="document.getElementById('blModal').classList.remove('open')">Cancel</button>
          <button type="submit" class="btn btn-danger">Add Blacklist Rule</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Warn Affiliate Modal -->
<div class="modal-overlay" id="warnModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Warn Affiliate</h3><button type="button" class="modal-close" onclick="document.getElementById('warnModal').classList.remove('open')">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="warn_affiliate">
        <input type="hidden" name="affiliate_id" id="wAffId">
        <input type="hidden" name="conversion_id" id="wConvId">
        <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">Send a traffic quality warning to <strong id="wAffName"></strong>:</p>
        <div class="form-group"><label>Warning Message *</label><textarea name="message" id="wMsg" class="form-control" rows="4" required></textarea></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:14px">
          <button type="button" class="btn btn-secondary" onclick="document.getElementById('warnModal').classList.remove('open')">Cancel</button>
          <button type="submit" class="btn btn-warning">Send Warning</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Escalate to Admin Modal -->
<div class="modal-overlay" id="escModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Escalate to Admin</h3><button type="button" class="modal-close" onclick="document.getElementById('escModal').classList.remove('open')">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="escalate_admin">
        <input type="hidden" name="conversion_id" id="eConvId">
        <div class="form-group"><label>Notes for Admin</label><textarea name="notes" class="form-control" rows="3" placeholder="Explain why this conversion/affiliate needs admin review..."></textarea></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:14px">
          <button type="button" class="btn btn-secondary" onclick="document.getElementById('escModal').classList.remove('open')">Cancel</button>
          <button type="submit" class="btn btn-primary">Escalate</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
function openBlacklistModal(affId, affName, sub1) {
  document.getElementById('blAffId').value = affId;
  document.getElementById('blAffName').textContent = affName;
  document.getElementById('blPattern').value = sub1;
  document.getElementById('blModal').classList.add('open');
}
function openWarnModal(affId, convId, affName) {
  document.getElementById('wAffId').value = affId;
  document.getElementById('wConvId').value = convId;
  document.getElementById('wAffName').textContent = affName;
  document.getElementById('wMsg').value = 'We noticed suspicious traffic patterns on conversion #' + convId + '. Please review your traffic source and SubIDs immediately to avoid account suspension.';
  document.getElementById('warnModal').classList.add('open');
}
function openEscalateModal(convId) {
  document.getElementById('eConvId').value = convId;
  document.getElementById('escModal').classList.add('open');
}
</script>
