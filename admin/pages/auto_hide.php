<?php
$db = db();

// ── Auto-create table if missing ─────────────────────────────────────────────
try {
    $db->query("SELECT 1 FROM auto_hide_rules LIMIT 1");
} catch (Exception $e) {
    $db->exec("CREATE TABLE IF NOT EXISTS `auto_hide_rules` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `name` VARCHAR(255) NOT NULL,
      `rule_type` ENUM('global','offer','affiliate') NOT NULL DEFAULT 'global',
      `target_id` INT DEFAULT NULL,
      `target_name` VARCHAR(255) DEFAULT NULL,
      `hide_percent` TINYINT UNSIGNED NOT NULL DEFAULT 10,
      `reason` VARCHAR(500) DEFAULT NULL,
      `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `status` (`status`),
      KEY `rule_type` (`rule_type`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ── POST actions ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) { flash('danger', 'Invalid CSRF token.'); redirect('/admin/auto-hide'); }

    $act = $_POST['action'] ?? '';

    // Create rule
    if ($act === 'create_rule') {
        $name       = trim($_POST['name'] ?? '');
        $ruleType   = in_array($_POST['rule_type'] ?? '', ['global','offer','affiliate']) ? $_POST['rule_type'] : 'global';
        $targetId   = (int)($_POST['target_id'] ?? 0);
        $hidePct    = min(100, max(1, (int)($_POST['hide_percent'] ?? 10)));
        $reason     = trim($_POST['reason'] ?? '');
        $retroactive= isset($_POST['retroactive']);

        if (!$name) { flash('danger', 'Rule name is required.'); redirect('/admin/auto-hide?tab=new'); }

        // Resolve target name
        $targetName = null;
        if ($ruleType === 'offer' && $targetId) {
            $s = $db->prepare("SELECT name FROM offers WHERE id=? LIMIT 1"); $s->execute([$targetId]);
            $targetName = $s->fetchColumn() ?: null;
        } elseif ($ruleType === 'affiliate' && $targetId) {
            $s = $db->prepare("SELECT username FROM users WHERE id=? AND role='affiliate' LIMIT 1"); $s->execute([$targetId]);
            $targetName = $s->fetchColumn() ?: null;
        }

        $db->prepare("INSERT INTO auto_hide_rules (name, rule_type, target_id, target_name, hide_percent, reason, status) VALUES (?,?,?,?,?,?,'inactive')")
           ->execute([$name, $ruleType, $targetId ?: null, $targetName, $hidePct, $reason ?: null]);
        $newRuleId = (int)$db->lastInsertId();

        // Apply retroactively
        if ($retroactive && $newRuleId) {
            try {
                if ($ruleType === 'global') {
                    $convs = $db->query("SELECT id, affiliate_id, payout, status FROM conversions WHERE status='approved' OR status='pending'")->fetchAll();
                } elseif ($ruleType === 'offer' && $targetId) {
                    $s = $db->prepare("SELECT c.id, c.affiliate_id, c.payout, c.status FROM conversions c JOIN campaigns ca ON c.campaign_id=ca.id WHERE ca.offer_id=? AND c.status IN ('approved','pending')"); $s->execute([$targetId]);
                    $convs = $s->fetchAll();
                } elseif ($ruleType === 'affiliate' && $targetId) {
                    $s = $db->prepare("SELECT id, affiliate_id, payout, status FROM conversions WHERE affiliate_id=? AND status IN ('approved','pending')"); $s->execute([$targetId]);
                    $convs = $s->fetchAll();
                } else { $convs = []; }

                $toHide = [];
                foreach ($convs as $c) {
                    if (rand(1, 100) <= $hidePct) $toHide[] = $c['id'];
                }
                if ($toHide) {
                    $ph = implode(',', array_fill(0, count($toHide), '?'));
                    $db->prepare("UPDATE conversions SET status='auto_hidden', balance_credited=0 WHERE id IN ($ph)")->execute($toHide);
                    // Deduct from affiliate balances & total_earned (only for previously approved conversions)
                    foreach ($convs as $c) {
                        if (in_array($c['id'], $toHide) && $c['affiliate_id'] && ($c['status'] ?? '') === 'approved') {
                            try { $db->prepare("UPDATE users SET balance=GREATEST(0,balance-?), total_earned=GREATEST(0,total_earned-?) WHERE id=?")->execute([$c['payout'], $c['payout'], $c['affiliate_id']]); } catch(Exception $e2) {}
                        }
                    }
                    flash('success', "Rule created and applied retroactively to " . count($toHide) . " conversions.");
                } else {
                    flash('success', 'Rule created. No existing conversions matched for retroactive hide.');
                }
            } catch (Exception $e) {
                flash('success', 'Rule created. Retroactive apply failed: ' . $e->getMessage());
            }
        } else {
            flash('success', 'Auto-hide rule created.');
        }
        redirect('/admin/auto-hide');
    }

    // Toggle status
    if ($act === 'toggle') {
        $rid = (int)($_POST['rule_id'] ?? 0);
        $s = $db->prepare("SELECT status FROM auto_hide_rules WHERE id=? LIMIT 1"); $s->execute([$rid]);
        $cur = $s->fetchColumn();
        $nxt = $cur === 'active' ? 'inactive' : 'active';
        $db->prepare("UPDATE auto_hide_rules SET status=? WHERE id=?")->execute([$nxt, $rid]);
        flash('success', 'Rule ' . ($nxt === 'active' ? 'enabled' : 'disabled') . '.');
        redirect('/admin/auto-hide');
    }

    // Delete rule
    if ($act === 'delete') {
        $rid = (int)($_POST['rule_id'] ?? 0);
        $db->prepare("DELETE FROM auto_hide_rules WHERE id=?")->execute([$rid]);
        flash('success', 'Rule deleted.');
        redirect('/admin/auto-hide');
    }

    // Unhide a conversion
    if ($act === 'unhide') {
        $cid = (int)($_POST['conv_id'] ?? 0);
        $db->prepare("UPDATE conversions SET status='pending' WHERE id=? AND status='auto_hidden'")->execute([$cid]);
        flash('success', 'Conversion unhidden.');
        redirect('/admin/auto-hide?tab=hidden');
    }
}

// ── Load data ─────────────────────────────────────────────────────────────────
$rules = $db->query("SELECT * FROM auto_hide_rules ORDER BY created_at DESC")->fetchAll();

$totalHidden  = 0; $payoutSaved = 0.0;
$activeRules  = 0; $totalRules  = count($rules);
try {
    $totalHidden = (int)$db->query("SELECT COUNT(*) FROM conversions WHERE status='auto_hidden'")->fetchColumn();
    $payoutSaved = (float)$db->query("SELECT COALESCE(SUM(payout),0) FROM conversions WHERE status='auto_hidden'")->fetchColumn();
} catch (Exception $e) {}
foreach ($rules as $r) { if ($r['status'] === 'active') $activeRules++; }

// Hidden conversions (paginated)
$hiddenConvs = [];
try {
    $hiddenConvs = $db->query("SELECT c.*, u.username as aff_username, o.name as offer_name
        FROM conversions c
        LEFT JOIN users u ON u.id=c.affiliate_id
        LEFT JOIN campaigns ca ON ca.id=c.campaign_id
        LEFT JOIN offers o ON o.id=ca.offer_id
        WHERE c.status='auto_hidden'
        ORDER BY c.created_at DESC LIMIT 100")->fetchAll();
} catch (Exception $e) {}

// Offers + affiliates for dropdowns
$offersForSelect = [];
$affsForSelect   = [];
try { $offersForSelect = $db->query("SELECT id, name FROM offers WHERE status='active' ORDER BY name")->fetchAll(); } catch(Exception $e) {}
try { $affsForSelect   = $db->query("SELECT id, username FROM users WHERE role='affiliate' AND status='active' ORDER BY username")->fetchAll(); } catch(Exception $e) {}

$activeTab = $_GET['tab'] ?? 'rules';
$flash = getFlash();
?>

<div class="page-header">
  <div class="page-header-left">
    <h1 style="display:flex;align-items:center;gap:10px">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="var(--red)" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
      Auto Hide Conversions
    </h1>
    <p>Automatically hide conversions from affiliates and managers based on rules.</p>
  </div>
</div>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(239,68,68,.12)"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg></div>
    <div><div class="stat-value"><?= number_format($totalHidden) ?></div><div class="stat-label">Total Hidden (All Time)</div></div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(245,158,11,.12)"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg></div>
    <div><div class="stat-value"><?= formatMoney($payoutSaved) ?></div><div class="stat-label">Payout Saved (All Time)</div></div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(6,182,212,.12)"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#06b6d4" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.07 4.93A10 10 0 1 1 4.93 19.07"/></svg></div>
    <div><div class="stat-value" style="color:var(--green)"><?= $activeRules ?></div><div class="stat-label">Active Rules</div></div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(124,58,237,.12)"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--purple-light)" stroke-width="2"><path d="M14.7 6.3a1 1 0 000 1.4l1.6 1.6a1 1 0 001.4 0l3.77-3.77a6 6 0 01-7.94 7.94l-6.91 6.91a2.12 2.12 0 01-3-3l6.91-6.91a6 6 0 017.94-7.94l-3.76 3.76z"/></svg></div>
    <div><div class="stat-value"><?= $totalRules ?></div><div class="stat-label">Total Rules</div></div>
  </div>
</div>

<!-- Info alert -->
<div class="alert" style="background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.25);color:var(--text-primary);margin-bottom:20px;font-size:13px">
  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2" style="flex-shrink:0"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
  <span><strong>Admin Only Feature</strong> — Hidden conversions are <strong>invisible</strong> to affiliates and managers. Their dashboards, reports, and payouts will not include hidden conversions. Only the admin panel shows and manages hidden conversions.</span>
</div>

<?php if ($flash): ?><div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['msg'] ?? $flash['message'] ?? '') ?></div><?php endif; ?>

<!-- Tabs -->
<div style="display:flex;gap:6px;margin-bottom:0">
  <a href="/admin/auto-hide?tab=rules"  class="btn <?= $activeTab==='rules'  ?'btn-primary':'btn-secondary' ?> btn-sm">&#9776; Rules</a>
  <a href="/admin/auto-hide?tab=hidden" class="btn <?= $activeTab==='hidden' ?'btn-primary':'btn-secondary' ?> btn-sm">
    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
    Hidden Conversions
    <?php if ($totalHidden > 0): ?><span class="nav-badge"><?= number_format($totalHidden) ?></span><?php endif; ?>
  </a>
  <a href="/admin/auto-hide?tab=new"   class="btn <?= $activeTab==='new'    ?'btn-primary':'btn-secondary' ?> btn-sm">+ New Rule</a>
</div>

<?php if ($activeTab === 'rules'): ?>
<!-- ── Rules Tab ───────────────────────────────────────────────────────────── -->
<div class="card" style="border-radius:0 var(--radius) var(--radius) var(--radius)">
  <div class="card-header"><span class="card-title">Auto-Hide Rules</span></div>
  <div class="table-wrapper">
    <table class="data-table" id="rulesTable">
      <thead>
        <tr>
          <th>Rule Name</th>
          <th>Type</th>
          <th>Target</th>
          <th>Hide %</th>
          <th>Reason</th>
          <th>Status</th>
          <th>Created</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rules)): ?>
        <tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No auto-hide rules yet. <a href="/admin/auto-hide?tab=new" style="color:var(--purple-light)">Create your first rule →</a></p></div></td></tr>
        <?php endif; ?>
        <?php foreach ($rules as $r): ?>
        <tr>
          <td class="cell-primary"><?= e($r['name']) ?></td>
          <td>
            <?php if ($r['rule_type'] === 'global'): ?>
            <span class="badge" style="background:rgba(124,58,237,.15);color:var(--purple-light)">●GLOBAL</span>
            <?php elseif ($r['rule_type'] === 'offer'): ?>
            <span class="badge" style="background:rgba(6,182,212,.15);color:var(--cyan)">●OFFER</span>
            <?php else: ?>
            <span class="badge" style="background:rgba(16,185,129,.15);color:var(--green)">●AFFILIATE</span>
            <?php endif; ?>
          </td>
          <td class="text-muted" style="font-size:12px">
            <?= $r['rule_type'] === 'global' ? 'All Conversions' : e($r['target_name'] ?? '—') ?>
          </td>
          <td style="font-weight:700;color:<?= $r['hide_percent'] >= 50 ? 'var(--red)' : 'var(--yellow)' ?>"><?= $r['hide_percent'] ?>.0%</td>
          <td class="text-muted" style="font-size:12px"><?= $r['reason'] ? e($r['reason']) : '—' ?></td>
          <td>
            <span style="display:inline-flex;align-items:center;gap:5px;font-size:12px;color:<?= $r['status']==='active' ? 'var(--green)' : 'var(--text-muted)' ?>">
              <svg width="8" height="8" viewBox="0 0 10 10"><circle cx="5" cy="5" r="4" fill="currentColor"/></svg>
              <?= strtoupper($r['status']) ?>
            </span>
          </td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y', strtotime($r['created_at'])) ?></td>
          <td>
            <div style="display:flex;gap:6px">
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="rule_id" value="<?= $r['id'] ?>">
                <button type="submit" class="btn btn-xs <?= $r['status']==='active' ? 'btn-warning' : 'btn-success' ?>">
                  <?= $r['status'] === 'active' ? 'Disable' : 'Enable' ?>
                </button>
              </form>
              <form method="POST" style="display:inline">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="rule_id" value="<?= $r['id'] ?>">
                <button type="submit" class="btn btn-danger btn-xs" data-confirm="Delete this rule? Hidden conversions will not be restored.">Delete</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($activeTab === 'hidden'): ?>
<!-- ── Hidden Conversions Tab ─────────────────────────────────────────────── -->
<div class="card" style="border-radius:0 var(--radius) var(--radius) var(--radius)">
  <div class="card-header">
    <span class="card-title">Hidden Conversions</span>
    <span class="text-muted" style="font-size:12px">Showing last 100 · <?= number_format($totalHidden) ?> total</span>
  </div>
  <div class="table-wrapper">
    <table class="data-table" id="hiddenTable">
      <thead>
        <tr>
          <th>ID</th>
          <th>Affiliate</th>
          <th>Offer</th>
          <th>Amount</th>
          <th>IP</th>
          <th>Hidden At</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($hiddenConvs)): ?>
        <tr><td colspan="7"><div class="empty-state" style="padding:32px"><p>No hidden conversions found.</p></div></td></tr>
        <?php endif; ?>
        <?php foreach ($hiddenConvs as $c): ?>
        <tr>
          <td class="text-muted" style="font-size:12px">#<?= $c['id'] ?></td>
          <td class="cell-primary"><?= e($c['aff_username'] ?? '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= e($c['offer_name'] ?? '—') ?></td>
          <td style="color:var(--yellow);font-weight:600"><?= formatMoney((float)($c['payout'] ?? 0)) ?></td>
          <td class="text-muted" style="font-size:12px"><?= e($c['ip'] ?? '—') ?></td>
          <td class="text-muted" style="font-size:12px"><?= date('M j, Y H:i', strtotime($c['created_at'])) ?></td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="unhide">
              <input type="hidden" name="conv_id" value="<?= $c['id'] ?>">
              <button type="submit" class="btn btn-secondary btn-xs" data-confirm="Restore this conversion to Pending status?">Unhide</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php else: ?>
<!-- ── New Rule Tab ───────────────────────────────────────────────────────── -->
<div class="card" style="border-radius:0 var(--radius) var(--radius) var(--radius)">
  <div class="card-header" style="background:linear-gradient(135deg,rgba(124,58,237,.15),rgba(6,182,212,.08));border-bottom:2px solid var(--purple)">
    <span class="card-title">+ Create New Auto-Hide Rule</span>
  </div>
  <div class="card-body">
    <form method="POST" id="newRuleForm">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="create_rule">

      <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:20px;margin-bottom:20px">
        <!-- Rule Name -->
        <div class="form-group" style="margin:0">
          <label class="form-label">Rule Name <span style="color:var(--red)">*</span></label>
          <input type="text" name="name" class="form-control" placeholder="e.g. Hide 20% – Offer XYZ" required>
        </div>

        <!-- Rule Type -->
        <div class="form-group" style="margin:0">
          <label class="form-label">Rule Type <span style="color:var(--red)">*</span></label>
          <select name="rule_type" class="form-select" id="ruleTypeSelect" onchange="updateTargetField()">
            <option value="global">Global — all conversions</option>
            <option value="offer">Offer — specific offer</option>
            <option value="affiliate">Affiliate — specific affiliate</option>
          </select>
        </div>

        <!-- Hide Percentage -->
        <div class="form-group" style="margin:0">
          <label class="form-label">Hide Percentage <span style="color:var(--red)">*</span></label>
          <div style="display:flex;align-items:center;gap:10px">
            <input type="number" name="hide_percent" id="hidePctNum" class="form-control" min="1" max="100" value="10" style="width:80px" oninput="document.getElementById('hidePctRange').value=this.value;updatePctLabel()">
            <input type="range" id="hidePctRange" min="1" max="100" value="10" style="flex:1;accent-color:var(--purple)" oninput="document.getElementById('hidePctNum').value=this.value;updatePctLabel()">
            <span id="hidePctLabel" style="font-weight:700;color:var(--orange);min-width:36px">10%</span>
          </div>
          <div style="font-size:11px;color:var(--text-muted);margin-top:4px">% of incoming conversions that will be hidden</div>
        </div>
      </div>

      <!-- Target selector (shown when rule type is offer or affiliate) -->
      <div id="targetField" style="display:none;margin-bottom:20px">
        <div class="form-group" style="margin:0">
          <label class="form-label" id="targetLabel">Target Offer</label>
          <select name="target_id" id="targetSelect" class="form-select">
            <option value="">— Select —</option>
            <?php foreach ($offersForSelect as $o): ?>
            <option value="<?= $o['id'] ?>" data-type="offer"><?= e($o['name']) ?></option>
            <?php endforeach; ?>
            <?php foreach ($affsForSelect as $a): ?>
            <option value="<?= $a['id'] ?>" data-type="affiliate" style="display:none"><?= e($a['username']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <!-- Internal Reason -->
      <div class="form-group" style="margin-bottom:20px">
        <label class="form-label">Internal Reason <span style="font-size:11px;color:var(--text-muted);font-weight:400">(admin only, not shown to affiliates)</span></label>
        <input type="text" name="reason" class="form-control" placeholder="e.g. Quality control, high fraud rate, advertiser request…">
      </div>

      <!-- Retroactive -->
      <div style="background:rgba(239,68,68,.06);border:1px solid rgba(239,68,68,.2);border-radius:var(--radius-sm);padding:14px 16px;margin-bottom:24px">
        <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer">
          <input type="checkbox" name="retroactive" value="1" style="margin-top:2px">
          <div>
            <div style="font-weight:600;font-size:13px;margin-bottom:3px">Apply to existing conversions retroactively</div>
            <div style="font-size:12px;color:var(--text-muted)">Will hide past conversions matching this rule at the set percentage. Affiliate balances will be adjusted. <span style="color:var(--red);font-weight:500">This cannot be undone automatically.</span></div>
          </div>
        </label>
      </div>

      <div style="display:flex;gap:10px">
        <button type="submit" class="btn btn-primary">Create Auto-Hide Rule</button>
        <a href="/admin/auto-hide" class="btn btn-secondary">Cancel</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
function updatePctLabel() {
  const v = document.getElementById('hidePctNum').value || 10;
  const lbl = document.getElementById('hidePctLabel');
  if (lbl) lbl.textContent = v + '%';
}

function updateTargetField() {
  const type = document.getElementById('ruleTypeSelect').value;
  const field  = document.getElementById('targetField');
  const label  = document.getElementById('targetLabel');
  const sel    = document.getElementById('targetSelect');
  if (type === 'global') {
    field.style.display = 'none';
  } else {
    field.style.display = '';
    label.textContent = type === 'offer' ? 'Target Offer' : 'Target Affiliate';
    // Show only relevant options
    sel.querySelectorAll('option[data-type]').forEach(o => {
      o.style.display = (o.dataset.type === type) ? '' : 'none';
    });
    sel.value = '';
  }
}
</script>
