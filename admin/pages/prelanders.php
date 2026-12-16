<?php
// admin/pages/prelanders.php — Prelander template CRUD + offer assignment

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$id     = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

// ── POST HANDLERS ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf_token'] ?? '')) {

    if ($action === 'save') {
        $name    = trim($_POST['name'] ?? '');
        $desc    = trim($_POST['description'] ?? '');
        $html    = $_POST['html_content'] ?? '';
        $status  = in_array($_POST['status'] ?? 'active', ['active','inactive']) ? $_POST['status'] : 'active';
        if (!$name) { flash('danger', 'Name is required.'); redirect('/admin/prelanders'); }

        if ($id) {
            db()->prepare("UPDATE prelander_templates SET name=?, description=?, html_content=?, status=?, updated_at=NOW() WHERE id=?")->execute([$name, $desc, $html, $status, $id]);
            flash('success', 'Prelander template updated.');
        } else {
            db()->prepare("INSERT INTO prelander_templates (name, description, html_content, status) VALUES (?,?,?,?)")->execute([$name, $desc, $html, $status]);
            flash('success', 'Prelander template created.');
        }
        redirect('/admin/prelanders');
    }

    if ($action === 'delete' && $id) {
        // Remove from offers first
        db()->prepare("UPDATE offers SET prelander_id=NULL WHERE prelander_id=?")->execute([$id]);
        db()->prepare("DELETE FROM prelander_templates WHERE id=?")->execute([$id]);
        flash('success', 'Template deleted.');
        redirect('/admin/prelanders');
    }

    if ($action === 'assign-offer') {
        $offerId     = (int)($_POST['offer_id'] ?? 0);
        $prelanderId = (int)($_POST['prelander_id'] ?? 0);
        if ($offerId) {
            db()->prepare("UPDATE offers SET prelander_id=? WHERE id=?")->execute([$prelanderId ?: null, $offerId]);
            flash('success', 'Prelander assigned to offer.');
        }
        redirect('/admin/prelanders?tab=assign');
    }
}

$tab = $_GET['tab'] ?? 'list';

// Lazy-create prelander_templates table if it doesn't exist yet (older installs)
$tableExists = false;
try {
    db()->query("SELECT 1 FROM prelander_templates LIMIT 1");
    $tableExists = true;
} catch (Exception $e) {
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS `prelander_templates` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `name` VARCHAR(255) NOT NULL,
          `description` VARCHAR(512) DEFAULT NULL,
          `html_content` LONGTEXT NOT NULL,
          `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $tableExists = true;
    } catch (Exception $e2) {}
}

// Lazy-create prelander_id column on offers if missing
try { db()->query("SELECT prelander_id FROM offers LIMIT 0"); }
catch (Exception $e) { try { db()->exec("ALTER TABLE offers ADD COLUMN prelander_id INT DEFAULT NULL"); } catch (Exception $e2) {} }

if (!$tableExists) {
    echo '<div class="alert alert-warning" style="margin:24px">
        <strong>Table not ready.</strong> The <code>prelander_templates</code> table could not be created automatically. Please contact your server admin to run the database migration manually.
    </div>';
    return;
}

// Load all templates
$templates = [];
try {
    $templates = db()->query("SELECT * FROM prelander_templates ORDER BY created_at DESC")->fetchAll();
} catch (Exception $e) {}

// Load all offers with prelander info for assignment tab
$offers = [];
if ($tab === 'assign') {
    try {
        $offers = db()->query("SELECT o.id, o.name, o.payout, o.payout_type, o.status, o.prelander_id, pt.name as prelander_name FROM offers o LEFT JOIN prelander_templates pt ON o.prelander_id = pt.id ORDER BY o.name")->fetchAll();
    } catch (Exception $e) {}
}

// Load single template for edit
$editing = null;
if ($tab === 'edit' && $id) {
    try {
        $s = db()->prepare("SELECT * FROM prelander_templates WHERE id=? LIMIT 1");
        $s->execute([$id]);
        $editing = $s->fetch();
    } catch (Exception $e) { $editing = null; }
    if (!$editing) { redirect('/admin/prelanders'); }
}

$csrf = csrfToken();
?>
<div class="page-header">
  <div>
    <h1>Prelander Templates</h1>
    <p style="color:var(--text-muted);font-size:14px">Create landing page templates shown before the actual offer page</p>
  </div>
  <?php if ($tab === 'list'): ?>
  <a href="?tab=edit" class="btn btn-primary">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:6px"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
    New Template
  </a>
  <?php endif; ?>
</div>

<div style="display:flex;gap:8px;margin-bottom:24px;border-bottom:1px solid var(--border)">
  <?php foreach(['list'=>'Templates','assign'=>'Offer Assignment','edit'=>($editing?'Edit Template':'New Template')] as $t=>$lbl): ?>
  <?php if ($t==='edit' && $tab!=='edit') continue; ?>
  <a href="?tab=<?= $t ?><?= $t==='edit'&&$id?'&id='.$id:'' ?>" style="padding:8px 16px;font-size:13px;font-weight:600;border-radius:8px 8px 0 0;text-decoration:none;color:<?= $tab===$t?'var(--purple)':'var(--text-muted)' ?>;background:<?= $tab===$t?'var(--bg-card)':'transparent' ?>;border:<?= $tab===$t?'1px solid var(--border)':'1px solid transparent' ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'list'): ?>
<!-- TEMPLATE LIST -->
<?php if (empty($templates)): ?>
<div class="empty-state">
  <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
  <h3>No templates yet</h3>
  <p>Create your first prelander template to get started.</p>
  <a href="?tab=edit" class="btn btn-primary">Create Template</a>
</div>
<?php else: ?>
<div class="data-table-wrapper">
  <table class="data-table">
    <thead>
      <tr><th>Name</th><th>Description</th><th>Status</th><th>Offers Using</th><th>Updated</th><th>Actions</th></tr>
    </thead>
    <tbody>
    <?php foreach ($templates as $tpl): ?>
    <?php
      try {
          $oc = db()->prepare("SELECT COUNT(*) FROM offers WHERE prelander_id=?");
          $oc->execute([$tpl['id']]);
          $offerCount = (int)$oc->fetchColumn();
      } catch (Exception $e) { $offerCount = 0; }
    ?>
    <tr>
      <td><strong><?= e($tpl['name']) ?></strong></td>
      <td style="color:var(--text-muted);font-size:12px"><?= e(substr($tpl['description'] ?? '', 0, 80)) ?></td>
      <td><span class="badge badge-<?= $tpl['status']==='active'?'active':'inactive' ?>"><?= e($tpl['status']) ?></span></td>
      <td><span class="badge badge-admin"><?= $offerCount ?> offer<?= $offerCount!=1?'s':'' ?></span></td>
      <td style="font-size:12px;color:var(--text-muted)"><?= date('M j, Y', strtotime($tpl['updated_at'])) ?></td>
      <td>
        <div style="display:flex;gap:6px">
          <a href="?tab=edit&id=<?= $tpl['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
          <a href="/prelander/preview?prelander_id=<?= $tpl['id'] ?>" target="_blank" class="btn btn-secondary btn-sm">Preview</a>
          <form method="POST" style="display:inline">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= $tpl['id'] ?>">
            <button type="submit" class="btn btn-danger btn-sm" data-confirm="Delete '<?= e($tpl['name']) ?>'? Offers using it will lose their prelander.">Delete</button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php elseif ($tab === 'assign'): ?>
<!-- OFFER ASSIGNMENT -->
<div class="card">
  <div class="card-header"><div class="card-title">Assign Prelanders to Offers</div></div>
  <div class="card-body" style="padding:0">
    <?php if (empty($offers)): ?>
    <p style="padding:20px;color:var(--text-muted)">No offers found.</p>
    <?php else: ?>
    <div class="data-table-wrapper">
      <table class="data-table">
        <thead><tr><th>Offer</th><th>Payout</th><th>Status</th><th>Current Prelander</th><th>Assign</th></tr></thead>
        <tbody>
        <?php foreach ($offers as $off): ?>
        <tr>
          <td><strong><?= e($off['name']) ?></strong></td>
          <td><?= formatMoney((float)$off['payout']) ?> <span style="color:var(--text-muted);font-size:11px"><?= e($off['payout_type']) ?></span></td>
          <td><span class="badge badge-<?= $off['status']==='active'?'active':'inactive' ?>"><?= e($off['status']) ?></span></td>
          <td><?= $off['prelander_name'] ? '<span class="badge badge-admin">'.e($off['prelander_name']).'</span>' : '<span style="color:var(--text-muted)">None</span>' ?></td>
          <td>
            <form method="POST" style="display:flex;gap:8px;align-items:center">
              <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="assign-offer">
              <input type="hidden" name="offer_id" value="<?= $off['id'] ?>">
              <select name="prelander_id" class="form-select form-select-sm" style="width:180px">
                <option value="0">— No Prelander —</option>
                <?php foreach ($templates as $tpl): ?>
                <?php if ($tpl['status'] !== 'active') continue; ?>
                <option value="<?= $tpl['id'] ?>" <?= $off['prelander_id'] == $tpl['id'] ? 'selected' : '' ?>><?= e($tpl['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <button type="submit" class="btn btn-primary btn-sm">Save</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'edit'): ?>
<!-- CREATE / EDIT TEMPLATE -->
<div style="display:grid;grid-template-columns:1fr 320px;gap:20px;align-items:start">
  <div class="card">
    <div class="card-header"><div class="card-title"><?= $editing ? 'Edit Template: '.e($editing['name']) : 'New Prelander Template' ?></div></div>
    <div class="card-body">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <?php if ($editing): ?><input type="hidden" name="id" value="<?= $editing['id'] ?>"><?php endif; ?>

        <div class="form-group">
          <label class="form-label">Template Name *</label>
          <input type="text" name="name" class="form-control" value="<?= e($editing['name'] ?? '') ?>" placeholder="e.g. Weight Loss LP, Finance Offer Prelander" required>
        </div>
        <div class="form-group">
          <label class="form-label">Description</label>
          <input type="text" name="description" class="form-control" value="<?= e($editing['description'] ?? '') ?>" placeholder="Brief description…">
        </div>
        <div class="form-group">
          <label class="form-label" style="display:flex;justify-content:space-between">
            <span>HTML Content</span>
            <button type="button" class="btn btn-secondary btn-sm" onclick="insertTemplate()">Insert Sample</button>
          </label>
          <textarea name="html_content" id="htmlEditor" class="form-control" rows="24" style="font-family:'JetBrains Mono',monospace;font-size:12px;resize:vertical"><?= e($editing['html_content'] ?? '') ?></textarea>
        </div>
        <div class="form-group">
          <label class="form-label">Status</label>
          <select name="status" class="form-select">
            <option value="active" <?= ($editing['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="inactive" <?= ($editing['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
          </select>
        </div>
        <div style="display:flex;gap:10px">
          <button type="submit" class="btn btn-primary">Save Template</button>
          <a href="?tab=list" class="btn btn-secondary">Cancel</a>
        </div>
      </form>
    </div>
  </div>

  <!-- Token Reference Sidebar -->
  <div>
    <div class="card">
      <div class="card-header"><div class="card-title">Available Tokens</div></div>
      <div class="card-body">
        <p style="font-size:12px;color:var(--text-muted);margin-bottom:12px">Use these tokens in your HTML — they are replaced automatically when the prelander is served.</p>
        <div style="display:flex;flex-direction:column;gap:8px">
          <?php
          $tokens = [
            ['{{offer_name}}','The offer\'s name'],
            ['{{payout}}','Formatted payout amount'],
            ['{{payout_type}}','Payout type (CPA, CPL, etc.)'],
            ['{{cta_url}}','The Continue / CTA button URL'],
            ['{{affiliate_id}}','Affiliate\'s user ID'],
            ['{{site_name}}','Platform site name'],
          ];
          foreach ($tokens as [$tok,$desc]):
          ?>
          <div style="background:var(--bg-tertiary);border:1px solid var(--border);border-radius:8px;padding:10px 12px;cursor:pointer" onclick="insertToken('<?= $tok ?>')" title="Click to insert">
            <code style="font-size:11px;color:var(--purple-light)"><?= e($tok) ?></code>
            <div style="font-size:11px;color:var(--text-muted);margin-top:3px"><?= e($desc) ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="card" style="margin-top:16px">
      <div class="card-header"><div class="card-title">Tips</div></div>
      <div class="card-body" style="font-size:12px;color:var(--text-muted);line-height:1.7">
        <ul style="padding-left:16px;margin:0">
          <li>Write a full HTML page (include &lt;!DOCTYPE html&gt; etc.)</li>
          <li>The CTA button should link to <code style="color:var(--purple-light)">{{cta_url}}</code></li>
          <li>Keep it fast — no heavy scripts</li>
          <li>Test on mobile — most traffic is mobile</li>
          <li>Prelanders must be assigned to offers to take effect</li>
        </ul>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
function insertToken(tok) {
  var ta = document.getElementById('htmlEditor');
  if (!ta) return;
  var start = ta.selectionStart, end = ta.selectionEnd;
  ta.value = ta.value.slice(0, start) + tok + ta.value.slice(end);
  ta.selectionStart = ta.selectionEnd = start + tok.length;
  ta.focus();
}

function insertTemplate() {
  var ta = document.getElementById('htmlEditor');
  if (!ta || ta.value.trim()) { if (!confirm('Replace current content with sample template?')) return; }
  ta.value = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{offer_name}}</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: 'Inter', sans-serif; background: #0f172a; color: #f1f5f9; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
  .container { max-width: 600px; width: 100%; text-align: center; }
  .badge { background: #7c3aed22; color: #a78bfa; border: 1px solid #7c3aed44; border-radius: 20px; padding: 4px 16px; font-size: 13px; font-weight: 600; display: inline-block; margin-bottom: 20px; }
  h1 { font-size: 36px; font-weight: 800; margin-bottom: 16px; line-height: 1.2; }
  .payout { font-size: 48px; font-weight: 900; color: #10b981; margin: 24px 0; }
  p { color: #94a3b8; font-size: 16px; line-height: 1.7; margin-bottom: 24px; }
  .cta { display: inline-block; background: linear-gradient(135deg, #7c3aed, #a855f7); color: #fff; font-size: 18px; font-weight: 700; padding: 18px 48px; border-radius: 12px; text-decoration: none; box-shadow: 0 8px 32px rgba(124,58,237,.4); transition: transform .15s, box-shadow .15s; }
  .cta:hover { transform: translateY(-2px); box-shadow: 0 12px 40px rgba(124,58,237,.55); }
  .trust { margin-top: 28px; font-size: 12px; color: #475569; }
</style>
</head>
<body>
<div class="container">
  <div class="badge">{{payout_type}} Offer</div>
  <h1>Earn with<br>{{offer_name}}</h1>
  <div class="payout">{{payout}} per conversion</div>
  <p>Join thousands of affiliates already earning with this exclusive offer. High conversion rates, fast payouts, and dedicated support.</p>
  <a href="{{cta_url}}" class="cta">Get Started Now →</a>
  <div class="trust">✓ No deposit required &nbsp;·&nbsp; ✓ Instant approval &nbsp;·&nbsp; ✓ Fast payouts</div>
</div>
</body>
</html>`;
}
</script>
