<?php
$db = db();
$tab = $_GET['tab'] ?? 'country';

// Lazy-create rule tables and affiliate-cap columns if missing on older installs
try { $db->query("SELECT 1 FROM offer_payout_rules LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `offer_payout_rules` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `offer_id` INT NOT NULL,
          `rule_type` ENUM('country','device','os') NOT NULL DEFAULT 'country',
          `rule_value` VARCHAR(100) NOT NULL,
          `payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `revenue` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `offer_id` (`offer_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}
try { $db->query("SELECT 1 FROM affiliate_payout_overrides LIMIT 1"); }
catch (Exception $e) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `affiliate_payout_overrides` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `affiliate_id` INT NOT NULL,
          `offer_id` INT NOT NULL,
          `custom_payout` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `aff_offer` (`affiliate_id`, `offer_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e2) {}
}
$payoutMgmtCols = [
    'conversion_daily_cap'    => "INT DEFAULT NULL",
    'conversion_monthly_cap'  => "INT DEFAULT NULL",
    'payout_modifier'         => "DECIMAL(5,2) NOT NULL DEFAULT 0.00",
    'auto_hide_conversions'   => "TINYINT(1) NOT NULL DEFAULT 0",
];
foreach ($payoutMgmtCols as $c => $d) {
    try { $db->query("SELECT `$c` FROM users LIMIT 0"); }
    catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN `$c` $d"); } catch (Exception $e2) {} }
}
// One-time fix: normalize older device/os rule values that were stored uppercase
try { $db->exec("UPDATE offer_payout_rules SET rule_value = LOWER(rule_value) WHERE rule_type IN ('device','os') AND rule_value <> LOWER(rule_value)"); } catch (Exception $e) {}

// ── Handle form saves ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf'] ?? '')) {
    $act = $_POST['_action'] ?? '';

    // ── Country / Device / OS offer payout rules ──
    if ($act === 'save_offer_rule') {
        $offerId  = (int)($_POST['offer_id'] ?? 0);
        $type     = in_array($_POST['rule_type'] ?? '', ['country','device','os']) ? $_POST['rule_type'] : 'country';
        // Country uses uppercase ISO codes; device/os lowercase to match click storage
        $rawValue = trim($_POST['rule_value'] ?? '');
        $value    = $type === 'country' ? strtoupper($rawValue) : strtolower($rawValue);
        $payout   = max(0, (float)($_POST['payout'] ?? 0));
        $revenue  = max(0, (float)($_POST['revenue'] ?? 0));
        $status   = ($_POST['status'] ?? 'active') === 'paused' ? 'paused' : 'active';
        $ruleId   = (int)($_POST['rule_id'] ?? 0);
        try {
            if ($ruleId) {
                $db->prepare("UPDATE offer_payout_rules SET offer_id=?,rule_type=?,rule_value=?,payout=?,revenue=?,status=? WHERE id=?")
                   ->execute([$offerId,$type,$value,$payout,$revenue,$status,$ruleId]);
            } else {
                $db->prepare("INSERT INTO offer_payout_rules (offer_id,rule_type,rule_value,payout,revenue,status) VALUES (?,?,?,?,?,?)")
                   ->execute([$offerId,$type,$value,$payout,$revenue,$status]);
            }
            flash('success','Payout rule saved.');
        } catch (Exception $e) { flash('danger','Error: '.$e->getMessage()); }
        redirect('/admin/payout-management?tab='.$tab);
    }

    if ($act === 'delete_offer_rule') {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        if ($ruleId) { try { $db->prepare("DELETE FROM offer_payout_rules WHERE id=?")->execute([$ruleId]); flash('success','Rule deleted.'); } catch (Exception $e) {} }
        redirect('/admin/payout-management?tab='.$tab);
    }

    // ── Affiliate caps & payout modifier ──
    if ($act === 'save_affiliate_settings') {
        $affId      = (int)($_POST['affiliate_id'] ?? 0);
        $dailyCap   = $_POST['daily_cap'] !== '' ? (int)$_POST['daily_cap'] : null;
        $monthlyCap = $_POST['monthly_cap'] !== '' ? (int)$_POST['monthly_cap'] : null;
        $modifier   = (float)($_POST['payout_modifier'] ?? 0);
        $autoHide   = isset($_POST['auto_hide_conversions']) ? 1 : 0;
        try {
            $db->prepare("UPDATE users SET conversion_daily_cap=?, conversion_monthly_cap=?, payout_modifier=?, auto_hide_conversions=? WHERE id=? AND role='affiliate'")
               ->execute([$dailyCap, $monthlyCap, $modifier, $autoHide, $affId]);
            flash('success','Affiliate settings saved.');
        } catch (Exception $e) { flash('danger','Error: '.$e->getMessage()); }
        redirect('/admin/payout-management?tab=affiliate-caps');
    }

    // ── Affiliate payout overrides ──
    if ($act === 'save_aff_override') {
        $affId   = (int)($_POST['affiliate_id'] ?? 0);
        $offerId = (int)($_POST['offer_id'] ?? 0);
        $payout  = max(0, (float)($_POST['custom_payout'] ?? 0));
        try {
            $db->prepare("INSERT INTO affiliate_payout_overrides (affiliate_id, offer_id, custom_payout) VALUES (?,?,?) ON DUPLICATE KEY UPDATE custom_payout=?")
               ->execute([$affId, $offerId, $payout, $payout]);
            flash('success','Payout override saved.');
        } catch (Exception $e) { flash('danger','Error: '.$e->getMessage()); }
        redirect('/admin/payout-management?tab=aff-payouts');
    }

    if ($act === 'delete_aff_override') {
        $id = (int)($_POST['override_id'] ?? 0);
        if ($id) { try { $db->prepare("DELETE FROM affiliate_payout_overrides WHERE id=?")->execute([$id]); flash('success','Override deleted.'); } catch (Exception $e) {} }
        redirect('/admin/payout-management?tab=aff-payouts');
    }
}

// ── Load data ──
$offers = $db->query("SELECT id, name FROM offers WHERE status='active' ORDER BY name ASC")->fetchAll();
$affiliates = $db->query("SELECT id, username, email FROM users WHERE role='affiliate' AND status='active' ORDER BY username ASC")->fetchAll();

// Offer payout rules
try {
    $offerRules = $db->query("SELECT opr.*, o.name as offer_name FROM offer_payout_rules opr LEFT JOIN offers o ON opr.offer_id=o.id ORDER BY opr.rule_type, opr.rule_value ASC")->fetchAll();
} catch (Exception $e) { $offerRules = []; }

// Affiliate settings
try {
    $affSettings = $db->query("SELECT id, username, email, conversion_daily_cap, conversion_monthly_cap, payout_modifier, auto_hide_conversions FROM users WHERE role='affiliate' ORDER BY username ASC")->fetchAll();
} catch (Exception $e) { $affSettings = []; }

// Affiliate payout overrides
try {
    $affOverrides = $db->query("SELECT apo.*, u.username, o.name as offer_name FROM affiliate_payout_overrides apo JOIN users u ON apo.affiliate_id=u.id JOIN offers o ON apo.offer_id=o.id ORDER BY u.username, o.name")->fetchAll();
} catch (Exception $e) { $affOverrides = []; }

$flash = getFlash();
$editRule = null;
if (isset($_GET['edit_rule'])) {
    try {
        $s = $db->prepare("SELECT * FROM offer_payout_rules WHERE id=?");
        $s->execute([(int)$_GET['edit_rule']]);
        $editRule = $s->fetch();
    } catch (Exception $e) {}
}
$editAff = null;
if (isset($_GET['edit_aff'])) {
    foreach ($affSettings as $a) {
        if ($a['id'] == (int)$_GET['edit_aff']) { $editAff = $a; break; }
    }
}

$countryRules = array_filter($offerRules, fn($r) => $r['rule_type'] === 'country');
$deviceRules  = array_filter($offerRules, fn($r) => $r['rule_type'] === 'device');
$osRules      = array_filter($offerRules, fn($r) => $r['rule_type'] === 'os');
?>

<div class="page-header">
  <div class="page-header-left">
    <h1>Payout Management</h1>
    <p>Configure global and per-affiliate payout rules, daily caps, and conversion optimization.</p>
  </div>
</div>

<?php if ($flash): ?><div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['msg'] ?? $flash['message'] ?? '') ?></div><?php endif; ?>

<div class="tabs-nav" style="margin-bottom:24px">
  <a class="tab-btn <?= $tab==='country'?'active':'' ?>" href="?tab=country" style="text-decoration:none">🌍 Country Payouts</a>
  <a class="tab-btn <?= $tab==='device'?'active':'' ?>" href="?tab=device" style="text-decoration:none">📱 Device Payouts</a>
  <a class="tab-btn <?= $tab==='affiliate-caps'?'active':'' ?>" href="?tab=affiliate-caps" style="text-decoration:none">🔒 Affiliate Capping</a>
  <a class="tab-btn <?= $tab==='aff-payouts'?'active':'' ?>" href="?tab=aff-payouts" style="text-decoration:none">💰 Affiliate Payouts</a>
  <a class="tab-btn <?= $tab==='auto-hide'?'active':'' ?>" href="?tab=auto-hide" style="text-decoration:none">⚡ Auto-Hide</a>
</div>

<?php
// ──────────────────────────────────────────────────────
// COUNTRY / DEVICE / OS PAYOUT RULES (tabs 1,2,3)
// ──────────────────────────────────────────────────────
$ruleTypes = ['country' => $countryRules, 'device' => $deviceRules];
if (in_array($tab, ['country', 'device'])):
    $currentRules = $tab === 'country' ? $countryRules : $deviceRules;
    $ruleType     = $tab === 'country' ? 'country' : 'device';
    $placeholder  = $tab === 'country' ? 'US, GB, DE …' : 'mobile, desktop, tablet';
?>
<!-- Add / Edit Rule Form -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title"><?= $editRule ? 'Edit' : 'Add' ?> <?= ucfirst($ruleType) ?> Payout Rule</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="save_offer_rule">
      <input type="hidden" name="rule_id" value="<?= $editRule['id'] ?? 0 ?>">
      <input type="hidden" name="rule_type" value="<?= e($ruleType) ?>">
      <div class="form-row" style="grid-template-columns:1fr 1fr 1fr 1fr auto">
        <div class="form-group">
          <label>Offer</label>
          <select name="offer_id" class="form-select" required>
            <option value="">— Select Offer —</option>
            <?php foreach ($offers as $o): ?>
            <option value="<?= $o['id'] ?>" <?= (($editRule['offer_id'] ?? 0)==$o['id']) ? 'selected' : '' ?>><?= e($o['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label><?= ucfirst($ruleType) ?> Value</label>
          <input type="text" name="rule_value" class="form-control" placeholder="<?= e($placeholder) ?>" value="<?= e($editRule['rule_value'] ?? '') ?>" required>
        </div>
        <div class="form-group">
          <label>Affiliate Payout ($)</label>
          <input type="number" name="payout" class="form-control" step="0.0001" min="0" value="<?= e(number_format($editRule['payout'] ?? 0, 4, '.', '')) ?>" required>
        </div>
        <div class="form-group">
          <label>Advertiser Revenue ($)</label>
          <input type="number" name="revenue" class="form-control" step="0.0001" min="0" value="<?= e(number_format($editRule['revenue'] ?? 0, 4, '.', '')) ?>">
        </div>
        <div class="form-group">
          <label>Status</label>
          <select name="status" class="form-select">
            <option value="active" <?= ($editRule['status'] ?? 'active')==='active'?'selected':'' ?>>Active</option>
            <option value="paused" <?= ($editRule['status'] ?? '')==='paused'?'selected':'' ?>>Paused</option>
          </select>
        </div>
      </div>
      <button type="submit" class="btn btn-primary btn-sm"><?= $editRule ? 'Update Rule' : 'Add Rule' ?></button>
      <?php if ($editRule): ?><a href="?tab=<?= $tab ?>" class="btn btn-secondary btn-sm">Cancel</a><?php endif; ?>
    </form>
  </div>
</div>

<!-- Rules List -->
<div class="card">
  <div class="card-header"><span class="card-title"><?= ucfirst($ruleType) ?> Rules (<?= count($currentRules) ?>)</span></div>
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead>
        <tr>
          <th>Offer</th>
          <th><?= ucfirst($ruleType) ?></th>
          <th>Payout</th>
          <th>Revenue</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($currentRules as $r): ?>
        <tr>
          <td data-label="Offer" class="cell-primary"><?= e($r['offer_name'] ?? '—') ?></td>
          <td data-label="<?= ucfirst($ruleType) ?>">
            <?php if ($ruleType === 'country'): ?>
            <?= countryFlag($r['rule_value']) ?> <?= e($r['rule_value']) ?> <span style="font-size:11px;color:var(--text-muted)"><?= e(countryName($r['rule_value'])) ?></span>
            <?php else: ?>
            <?= e($r['rule_value']) ?>
            <?php endif; ?>
          </td>
          <td data-label="Payout" style="color:var(--green);font-weight:600"><?= formatMoney($r['payout']) ?></td>
          <td data-label="Revenue" style="color:var(--text-muted)"><?= formatMoney($r['revenue']) ?></td>
          <td data-label="Status"><span class="badge badge-<?= $r['status'] ?>"><?= e($r['status']) ?></span></td>
          <td data-label="Actions">
            <div style="display:flex;gap:4px">
              <a href="?tab=<?= $tab ?>&edit_rule=<?= $r['id'] ?>" class="btn btn-secondary btn-xs">Edit</a>
              <form method="POST" style="display:inline" onsubmit="return confirm('Delete this rule?')">
                <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                <input type="hidden" name="_action" value="delete_offer_rule">
                <input type="hidden" name="rule_id" value="<?= $r['id'] ?>">
                <button type="submit" class="btn btn-danger btn-xs">Delete</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($currentRules)): ?>
        <tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No <?= $ruleType ?> rules yet.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'affiliate-caps'): ?>
<!-- ──────────────────────────────────────────────────────
     AFFILIATE CAPS & PAYOUT MODIFIER
     ────────────────────────────────────────────────────── -->
<?php if ($editAff): ?>
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Edit: <?= e($editAff['username']) ?></span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="save_affiliate_settings">
      <input type="hidden" name="affiliate_id" value="<?= $editAff['id'] ?>">
      <div class="form-row" style="grid-template-columns:1fr 1fr 1fr">
        <div class="form-group">
          <label>Daily Conversion Cap</label>
          <input type="number" name="daily_cap" class="form-control" min="0" value="<?= e($editAff['conversion_daily_cap'] ?? '') ?>" placeholder="Unlimited">
          <small style="color:var(--text-muted);font-size:11px">Leave empty for no cap.</small>
        </div>
        <div class="form-group">
          <label>Monthly Conversion Cap</label>
          <input type="number" name="monthly_cap" class="form-control" min="0" value="<?= e($editAff['conversion_monthly_cap'] ?? '') ?>" placeholder="Unlimited">
          <small style="color:var(--text-muted);font-size:11px">Leave empty for no cap.</small>
        </div>
        <div class="form-group">
          <label>Payout Modifier (%)</label>
          <input type="number" name="payout_modifier" class="form-control" step="0.01" value="<?= e($editAff['payout_modifier'] ?? 0) ?>" placeholder="0">
          <small style="color:var(--text-muted);font-size:11px">+10 = 10% bonus. -10 = 10% cut.</small>
        </div>
      </div>
      <div class="form-group">
        <label class="form-check">
          <input type="checkbox" name="auto_hide_conversions" <?= $editAff['auto_hide_conversions'] ? 'checked' : '' ?>>
          <div class="form-check-indicator"></div>
          <span class="form-check-label">Auto-hide all conversions for this affiliate</span>
        </label>
      </div>
      <button type="submit" class="btn btn-primary btn-sm">Save</button>
      <a href="?tab=affiliate-caps" class="btn btn-secondary btn-sm">Cancel</a>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header"><span class="card-title">Affiliate Conversion Caps &amp; Payout Modifiers</span></div>
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead>
        <tr>
          <th>Affiliate</th>
          <th>Daily Cap</th>
          <th>Monthly Cap</th>
          <th>Payout Modifier</th>
          <th>Auto-Hide</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($affSettings as $a): ?>
        <tr>
          <td data-label="Affiliate">
            <div style="font-weight:600"><?= e($a['username']) ?></div>
            <div style="font-size:11px;color:var(--text-muted)"><?= e($a['email']) ?></div>
          </td>
          <td data-label="Daily Cap"><?= $a['conversion_daily_cap'] !== null ? number_format($a['conversion_daily_cap']) : '<span style="color:var(--text-muted)">Unlimited</span>' ?></td>
          <td data-label="Monthly Cap"><?= $a['conversion_monthly_cap'] !== null ? number_format($a['conversion_monthly_cap']) : '<span style="color:var(--text-muted)">Unlimited</span>' ?></td>
          <td data-label="Modifier">
            <?php $mod = (float)$a['payout_modifier']; ?>
            <span style="color:<?= $mod > 0 ? 'var(--green)' : ($mod < 0 ? 'var(--red)' : 'var(--text-muted)') ?>;font-weight:600">
              <?= $mod > 0 ? '+' : '' ?><?= number_format($mod, 2) ?>%
            </span>
          </td>
          <td data-label="Auto-Hide"><?= $a['auto_hide_conversions'] ? '<span class="badge badge-paused">On</span>' : '<span class="badge badge-active">Off</span>' ?></td>
          <td data-label="Actions">
            <a href="?tab=affiliate-caps&edit_aff=<?= $a['id'] ?>" class="btn btn-secondary btn-xs">Edit</a>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($affSettings)): ?>
        <tr><td colspan="6"><div class="empty-state" style="padding:32px"><p>No active affiliates found.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'aff-payouts'): ?>
<!-- ──────────────────────────────────────────────────────
     AFFILIATE PAYOUT OVERRIDES (per-affiliate per-offer)
     ────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Add / Update Affiliate Payout Override</span></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
      <input type="hidden" name="_action" value="save_aff_override">
      <div class="form-row" style="grid-template-columns:1fr 1fr 1fr auto">
        <div class="form-group">
          <label>Affiliate</label>
          <select name="affiliate_id" class="form-select" required>
            <option value="">— Select —</option>
            <?php foreach ($affiliates as $a): ?>
            <option value="<?= $a['id'] ?>"><?= e($a['username']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Offer</label>
          <select name="offer_id" class="form-select" required>
            <option value="">— Select —</option>
            <?php foreach ($offers as $o): ?>
            <option value="<?= $o['id'] ?>"><?= e($o['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Custom Payout ($)</label>
          <input type="number" name="custom_payout" class="form-control" step="0.0001" min="0" required>
        </div>
        <div class="form-group" style="align-self:flex-end">
          <button type="submit" class="btn btn-primary btn-sm">Save Override</button>
        </div>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Active Payout Overrides</span></div>
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead>
        <tr><th>Affiliate</th><th>Offer</th><th>Custom Payout</th><th>Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($affOverrides as $ov): ?>
        <tr>
          <td data-label="Affiliate"><?= e($ov['username']) ?></td>
          <td data-label="Offer"><?= e($ov['offer_name']) ?></td>
          <td data-label="Custom Payout" style="color:var(--green);font-weight:700"><?= formatMoney($ov['custom_payout']) ?></td>
          <td data-label="Actions">
            <form method="POST" style="display:inline" onsubmit="return confirm('Remove override?')">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="_action" value="delete_aff_override">
              <input type="hidden" name="override_id" value="<?= $ov['id'] ?>">
              <button type="submit" class="btn btn-danger btn-xs">Remove</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($affOverrides)): ?>
        <tr><td colspan="4"><div class="empty-state" style="padding:32px"><p>No overrides configured.</p></div></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'auto-hide'): ?>
<!-- ──────────────────────────────────────────────────────
     AUTO-HIDE QUICK OVERVIEW
     ────────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-header"><span class="card-title">Auto-Hide Conversion Settings</span></div>
  <div class="card-body">
    <p style="font-size:13px;color:var(--text-muted);margin-bottom:16px">
      Auto-hide sets conversions to <strong>auto_hidden</strong> status so affiliates don't see them.
      Rules are applied in priority order: global → offer-level → affiliate-level.
    </p>
    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:20px">
      <div class="card" style="background:var(--bg-secondary)">
        <div class="card-body">
          <div style="font-size:11px;color:var(--text-muted);margin-bottom:4px">GLOBAL SETTING</div>
          <div style="font-weight:700;font-size:15px">
            <?= setting('auto_hide_conversions','0')==='1' ? '<span style="color:var(--orange)">ON (all conversions)</span>' : '<span style="color:var(--green)">OFF</span>' ?>
          </div>
          <a href="/admin/settings" style="font-size:11px;color:var(--purple-light)">Configure in Settings →</a>
        </div>
      </div>
      <div class="card" style="background:var(--bg-secondary)">
        <div class="card-body">
          <div style="font-size:11px;color:var(--text-muted);margin-bottom:4px">OFFER-LEVEL RULES</div>
          <div style="font-weight:700;font-size:15px"><?= $db->query("SELECT COUNT(*) FROM offers WHERE auto_hide=1")->fetchColumn() ?> offers</div>
          <a href="/admin/offers" style="font-size:11px;color:var(--purple-light)">Configure per offer →</a>
        </div>
      </div>
      <div class="card" style="background:var(--bg-secondary)">
        <div class="card-body">
          <div style="font-size:11px;color:var(--text-muted);margin-bottom:4px">AFFILIATE-LEVEL</div>
          <?php try { $hideCount = $db->query("SELECT COUNT(*) FROM users WHERE role='affiliate' AND auto_hide_conversions=1")->fetchColumn(); } catch(Exception $e){$hideCount=0;} ?>
          <div style="font-weight:700;font-size:15px"><?= $hideCount ?> affiliates</div>
          <a href="?tab=affiliate-caps" style="font-size:11px;color:var(--purple-light)">Configure per affiliate →</a>
        </div>
      </div>
    </div>
    <h4 style="font-size:14px;font-weight:700;margin-bottom:12px">Affiliates with Auto-Hide Enabled</h4>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th>Affiliate</th><th>Email</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
          <?php
          try {
              $ah = $db->query("SELECT id, username, email, status FROM users WHERE role='affiliate' AND auto_hide_conversions=1 ORDER BY username")->fetchAll();
          } catch(Exception $e){ $ah = []; }
          foreach ($ah as $a): ?>
          <tr>
            <td><?= e($a['username']) ?></td>
            <td style="font-size:12px;color:var(--text-muted)"><?= e($a['email']) ?></td>
            <td><span class="badge badge-<?= $a['status'] ?>"><?= e($a['status']) ?></span></td>
            <td><a href="?tab=affiliate-caps&edit_aff=<?= $a['id'] ?>" class="btn btn-secondary btn-xs">Edit</a></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($ah)): ?><tr><td colspan="4"><div class="empty-state" style="padding:24px"><p>No affiliates with auto-hide enabled.</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>
