<?php
$db = db();
try { $db->query("SELECT payment_terms FROM users LIMIT 0"); } catch (Exception $e) {
    try { $db->exec("ALTER TABLE users ADD COLUMN payment_terms VARCHAR(20) NOT NULL DEFAULT 'net30'"); } catch (Exception $e2) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) { flash('danger', 'Invalid CSRF'); redirect('/admin/advertisers'); }
    $action = $_POST['action'] ?? '';
    $advId = (int)($_POST['id'] ?? 0);

    if ($action === 'add') {
        try {
            $terms = in_array($_POST['payment_terms'] ?? '', ['net7','net15','net30'], true) ? $_POST['payment_terms'] : 'net30';
            $s = $db->prepare("INSERT INTO users (username, email, password, role, status, api_key, company, payment_terms) VALUES (?,?,?,?,?,?,?,?)");
            $s->execute([$_POST['username'], $_POST['email'], password_hash($_POST['password'], PASSWORD_BCRYPT), 'advertiser', 'active', generateApiKey(), $_POST['company'] ?? '', $terms]);
            flash('success', 'Advertiser created.');
        } catch (PDOException $e) { flash('danger', 'Username or email already taken.'); }
    } elseif ($action === 'set_terms' && $advId) {
        $terms = in_array($_POST['payment_terms'] ?? '', ['net7','net15','net30'], true) ? $_POST['payment_terms'] : 'net30';
        $db->prepare("UPDATE users SET payment_terms=? WHERE id=? AND role='advertiser'")->execute([$terms, $advId]);
        flash('success', 'Advertiser billing terms updated to ' . strtoupper($terms) . '.');
    } elseif ($action === 'reset_2fa' && $advId) {
        require_once __DIR__ . '/../../core/services/TwoFactorService.php';
        $res = (new TwoFactorService($db))->disableForUser($advId, 'advertiser', '', true);
        flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? '2FA reset for advertiser #' . $advId . '.' : ($res['error'] ?? 'Could not reset 2FA.'));
    } elseif ($action === 'suspend' && $advId) {
        $db->prepare("UPDATE users SET status='suspended' WHERE id=? AND role='advertiser'")->execute([$advId]);
        flash('success', 'Advertiser suspended.');
    } elseif ($action === 'activate' && $advId) {
        $db->prepare("UPDATE users SET status='active' WHERE id=? AND role='advertiser'")->execute([$advId]);
        flash('success', 'Advertiser activated.');
    } elseif ($action === 'delete' && $advId) {
        $db->prepare("DELETE FROM users WHERE id=? AND role='advertiser'")->execute([$advId]);
        flash('success', 'Advertiser deleted.');
    }
    redirect('/admin/advertisers');
}

$advertisers = $db->query("SELECT u.*, (SELECT COUNT(*) FROM offers WHERE advertiser_id=u.id) as offer_count, (SELECT COUNT(*) FROM conversions WHERE advertiser_id=u.id AND status='approved') as total_conversions FROM users u WHERE u.role='advertiser' ORDER BY u.created_at DESC")->fetchAll();
?>

<div class="page-header">
  <div class="page-header-left"><h1>Advertisers</h1><p>Manage advertiser accounts.</p></div>
  <button class="btn btn-primary" data-modal="addAdvModal">+ Add Advertiser</button>
</div>

<div class="card">
  <div class="table-wrapper">
    <table class="data-table data-table-cards">
      <thead><tr><th>Advertiser</th><th>Company</th><th>Billing Terms</th><th>Offers</th><th>Conversions</th><th>Status</th><th>Joined</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($advertisers as $adv): ?>
        <tr>
          <td data-label="Advertiser">
            <div style="display:flex;align-items:center;gap:10px">
              <div class="avatar" style="background:linear-gradient(135deg,#ec4899,#8b5cf6)"><?= strtoupper(substr($adv['username'],0,1)) ?></div>
              <div><div class="cell-primary"><?= e($adv['username']) ?></div><div style="font-size:11px;color:var(--text-muted)"><?= e($adv['email']) ?></div></div>
            </div>
          </td>
          <td data-label="Company"><?= e($adv['company'] ?: '—') ?></td>
          <td data-label="Billing Terms">
            <form method="POST" style="display:flex;gap:4px;align-items:center;margin:0">
              <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
              <input type="hidden" name="action" value="set_terms">
              <input type="hidden" name="id" value="<?= $adv['id'] ?>">
              <select name="payment_terms" class="form-select" style="width:92px;padding:3px 6px;font-size:11px" onchange="this.form.submit()">
                <?php $curT = $adv['payment_terms'] ?? 'net30'; foreach (['net7'=>'Net-7','net15'=>'Net-15','net30'=>'Net-30'] as $tk=>$tl): ?>
                  <option value="<?= $tk ?>" <?= $curT === $tk ? 'selected' : '' ?>><?= $tl ?></option>
                <?php endforeach; ?>
              </select>
            </form>
          </td>
          <td data-label="Offers"><?= $adv['offer_count'] ?></td>
          <td data-label="Conversions"><?= number_format($adv['total_conversions']) ?></td>
          <td data-label="Status"><span class="badge badge-<?= e($adv['status']) ?>"><?= e($adv['status']) ?></span></td>
          <td data-label="Joined" class="text-muted"><?= date('M j, Y', strtotime($adv['created_at'])) ?></td>
          <td data-label="Actions">
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <a href="/admin/impersonate?id=<?= $adv['id'] ?>" class="btn btn-warning btn-xs">Login As</a>
              <?php if (!empty($adv['two_fa_enabled'])): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="reset_2fa"><input type="hidden" name="id" value="<?= $adv['id'] ?>"><button class="btn btn-secondary btn-xs" data-confirm="Force-reset 2FA for <?= e($adv['username']) ?>?">Reset 2FA</button></form>
              <?php endif; ?>
              <?php if ($adv['status'] === 'active'): ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="suspend"><input type="hidden" name="id" value="<?= $adv['id'] ?>"><button class="btn btn-warning btn-xs">Suspend</button></form>
              <?php else: ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="activate"><input type="hidden" name="id" value="<?= $adv['id'] ?>"><button class="btn btn-success btn-xs">Activate</button></form>
              <?php endif; ?>
              <form method="POST" style="display:inline"><input type="hidden" name="csrf" value="<?= csrfToken() ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $adv['id'] ?>"><button class="btn btn-danger btn-xs" data-confirm="Delete advertiser?">Del</button></form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($advertisers)): ?><tr><td colspan="8"><div class="empty-state" style="padding:32px"><p>No advertisers yet.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal-overlay" id="addAdvModal">
  <div class="modal">
    <div class="modal-header"><h3 class="modal-title">Add Advertiser</h3><button class="modal-close">&times;</button></div>
    <div class="modal-body">
      <form method="POST" data-loading>
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="add">
        <div class="form-group"><label>Username *</label><input type="text" name="username" class="form-control" required></div>
        <div class="form-group"><label>Company</label><input type="text" name="company" class="form-control"></div>
        <div class="form-group">
          <label>Billing Terms</label>
          <select name="payment_terms" class="form-select">
            <option value="net7">Net-7</option>
            <option value="net15">Net-15</option>
            <option value="net30" selected>Net-30</option>
          </select>
        </div>
        <div class="form-group"><label>Email *</label><input type="email" name="email" class="form-control" required></div>
        <div class="form-group"><label>Password *</label><input type="password" name="password" class="form-control" required minlength="8"></div>
        <div class="modal-footer" style="padding:0;border:none;margin-top:16px">
          <button type="button" class="btn btn-secondary modal-close">Cancel</button>
          <button type="submit" class="btn btn-primary">Create Advertiser</button>
        </div>
      </form>
    </div>
  </div>
</div>
