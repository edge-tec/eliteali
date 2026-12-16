<?php
// admin/pages/theme_manager.php
require_once __DIR__ . '/../../core/theme.php';

$themes   = getAvailableThemes();
$action   = $_POST['action'] ?? '';
$isAjax   = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// Use the global updateSetting() from functions.php (setting_key / setting_value columns)

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrf($_POST['csrf_token'] ?? '')) {
    switch ($action) {
        case 'set-global':
            $t = $_POST['theme'] ?? 'default';
            if ($t === 'default' || isValidTheme($t)) updateSetting('global_theme', $t);
            break;

        case 'set-roles':
            foreach (['admin','affiliate','manager','advertiser'] as $role) {
                $t = $_POST['role_' . $role] ?? '';
                if ($t === '' || isValidTheme($t)) updateSetting('role_theme_' . $role, $t);
            }
            break;

        case 'set-user-override':
            $uid = (int)($_POST['user_id'] ?? 0);
            $t   = $_POST['theme'] ?? '';
            if ($uid && ($t === '' || isValidTheme($t))) {
                db()->prepare("UPDATE users SET theme_override=? WHERE id=?")->execute([$t ?: null, $uid]);
            }
            break;

        case 'toggle-user-theme':
            updateSetting('allow_user_theme', ($_POST['allow'] ?? '0') === '1' ? '1' : '0');
            break;
    }

    if ($isAjax) { while (ob_get_level()) ob_end_clean(); header('Content-Type: application/json'); echo json_encode(['ok' => true]); exit; }
    flash('success', 'Theme settings saved.');
    $backTab = $_GET['tab'] ?? 'global';
    redirect('/admin/theme-manager?tab=' . urlencode($backTab));
}

$globalTheme    = setting('global_theme', 'default');
$allowUserTheme = setting('allow_user_theme', '1');
$roleThemes     = [
    'admin'       => setting('role_theme_admin', ''),
    'affiliate'   => setting('role_theme_affiliate', ''),
    'manager'     => setting('role_theme_manager', ''),
    'advertiser'  => setting('role_theme_advertiser', ''),
];

$userSearch  = trim($_GET['q'] ?? '');
$searchResults = [];
if ($userSearch) {
    $s = db()->prepare("SELECT id, username, email, role, theme_override FROM users WHERE (username LIKE ? OR email LIKE ?) ORDER BY username LIMIT 25");
    $s->execute(["%$userSearch%", "%$userSearch%"]);
    $searchResults = $s->fetchAll();
}

$overrideUsers = [];
try {
    $overrideUsers = db()->query("SELECT id, username, email, role, theme_override FROM users WHERE theme_override IS NOT NULL AND theme_override != '' ORDER BY username")->fetchAll();
} catch (Exception $e) {}

$tab  = $_GET['tab'] ?? 'global';
$csrf = csrfToken();
?>
<div class="page-header">
  <div>
    <h1>Theme Manager</h1>
    <p style="color:var(--text-muted);font-size:14px">Control dashboard design globally, by role, or per user</p>
  </div>
</div>

<div style="display:flex;gap:8px;margin-bottom:24px;border-bottom:1px solid var(--border);padding-bottom:0">
  <?php foreach(['global'=>'Global Theme','per-role'=>'Per Role','per-user'=>'Per User','settings'=>'Settings'] as $t=>$lbl): ?>
  <a href="?tab=<?= $t ?>" style="padding:8px 16px;font-size:13px;font-weight:600;border-radius:8px 8px 0 0;text-decoration:none;color:<?= $tab===$t?'var(--purple)':'var(--text-muted)' ?>;background:<?= $tab===$t?'var(--bg-card)':'transparent' ?>;border:<?= $tab===$t?'1px solid var(--border)':'1px solid transparent' ?>;border-bottom:<?= $tab===$t?'1px solid var(--bg-card)':'none' ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'global'): ?>
<div class="card">
  <div class="card-header"><div class="card-title">Select Global Dashboard Theme</div></div>
  <div class="card-body">
    <p style="font-size:13px;color:var(--text-muted);margin-bottom:20px">Applies to all users unless overridden by role or individual user settings.</p>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:14px;margin-bottom:24px" id="themeSwatches">
    <?php foreach ($themes as $tid => $tmeta): ?>
    <?php $isActive = $globalTheme === $tid; ?>
    <div class="theme-swatch" data-theme="<?= e($tid) ?>" onclick="selectThemeSwatch(this,'<?= e($tid) ?>')"
      style="background:<?= e($tmeta['preview_gradient'] ?? 'linear-gradient(135deg,#1a1a2e,#16213e)') ?>;border-radius:12px;padding:18px 16px;cursor:pointer;border:2px solid <?= $isActive?'var(--purple)':'rgba(255,255,255,.08)' ?>;transition:all .2s;position:relative;overflow:hidden">
      <div style="width:30px;height:30px;border-radius:50%;background:<?= e($tmeta['accent_color'] ?? '#7c3aed') ?>;margin-bottom:10px;box-shadow:0 0 14px <?= e($tmeta['accent_color'] ?? '#7c3aed') ?>88"></div>
      <div style="font-weight:700;font-size:13px;color:#fff;margin-bottom:4px"><?= e($tmeta['name'] ?? ucfirst($tid)) ?></div>
      <div style="font-size:11px;color:rgba(255,255,255,.55);line-height:1.4"><?= e(substr($tmeta['description'] ?? '', 0, 60)) ?></div>
      <?php if ($isActive): ?>
      <div style="position:absolute;top:8px;right:8px;width:20px;height:20px;background:var(--purple);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:11px;color:#fff">✓</div>
      <?php endif; ?>
      <div style="position:absolute;bottom:0;left:0;right:0;height:3px;background:<?= e($tmeta['accent_color'] ?? '#7c3aed') ?>;opacity:<?= $isActive?'1':'.3' ?>"></div>
    </div>
    <?php endforeach; ?>
    </div>
    <form method="POST" id="globalThemeForm" style="display:flex;align-items:center;gap:14px">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="set-global">
      <input type="hidden" name="theme" id="selectedGlobalTheme" value="<?= e($globalTheme) ?>">
      <button type="submit" class="btn btn-primary">Apply Globally</button>
      <span style="font-size:13px;color:var(--text-muted)">Selected: <strong id="selectedThemeName"><?= e($themes[$globalTheme]['name'] ?? ucfirst($globalTheme)) ?></strong></span>
    </form>
  </div>
</div>

<?php elseif ($tab === 'per-role'): ?>
<div class="card">
  <div class="card-header"><div class="card-title">Per-Role Theme Overrides</div></div>
  <div class="card-body">
    <p style="font-size:13px;color:var(--text-muted);margin-bottom:20px">Set a specific theme per role. Leave empty to inherit the global theme.</p>
    <form method="POST">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="set-roles">
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px;margin-bottom:24px">
        <?php foreach(['admin'=>['👑','Admin'],'affiliate'=>['🔗','Affiliates'],'manager'=>['📋','Managers'],'advertiser'=>['📢','Advertisers']] as $role=>[$icon,$label]): ?>
        <div style="background:var(--bg-tertiary);border:1px solid var(--border);border-radius:10px;padding:16px">
          <div style="font-weight:600;margin-bottom:10px;font-size:14px"><?= $icon ?> <?= $label ?></div>
          <select name="role_<?= $role ?>" class="form-select form-select-sm">
            <option value="">— Inherit Global Theme —</option>
            <?php foreach ($themes as $tid => $tmeta): ?>
            <option value="<?= e($tid) ?>" <?= ($roleThemes[$role] ?? '') === $tid ? 'selected' : '' ?>><?= e($tmeta['name'] ?? ucfirst($tid)) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($roleThemes[$role]): ?>
          <div style="margin-top:8px;font-size:11px;color:var(--purple-light)">Active: <?= e($themes[$roleThemes[$role]]['name'] ?? $roleThemes[$role]) ?></div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <button type="submit" class="btn btn-primary">Save Role Themes</button>
    </form>
  </div>
</div>

<?php elseif ($tab === 'per-user'): ?>
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><div class="card-title">Per-User Theme Override</div></div>
  <div class="card-body">
    <p style="font-size:13px;color:var(--text-muted);margin-bottom:16px">Admin-set overrides take top priority and cannot be changed by the user.</p>
    <form method="GET" style="display:flex;gap:10px;margin-bottom:20px">
      <input type="hidden" name="tab" value="per-user">
      <input type="text" name="q" class="form-control" placeholder="Search by username or email…" value="<?= e($userSearch) ?>" style="max-width:380px">
      <button type="submit" class="btn btn-secondary">Search</button>
    </form>

    <?php if ($userSearch && empty($searchResults)): ?>
    <p style="color:var(--text-muted);font-size:13px">No users found for "<?= e($userSearch) ?>".</p>
    <?php elseif ($searchResults): ?>
    <div class="data-table-wrapper">
      <table class="data-table">
        <thead><tr><th>User</th><th>Role</th><th>Current Override</th><th>Set Theme</th></tr></thead>
        <tbody>
        <?php foreach ($searchResults as $u): ?>
        <tr>
          <td><strong><?= e($u['username']) ?></strong><br><span style="font-size:11px;color:var(--text-muted)"><?= e($u['email']) ?></span></td>
          <td><span class="badge badge-<?= e($u['role']) ?>"><?= e($u['role']) ?></span></td>
          <td><?= $u['theme_override'] ? '<span class="badge badge-admin">'.e($u['theme_override']).'</span>' : '<span style="color:var(--text-muted)">None</span>' ?></td>
          <td>
            <form method="POST" style="display:flex;gap:8px;align-items:center">
              <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="set-user-override">
              <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
              <select name="theme" class="form-select form-select-sm" style="width:180px">
                <option value="">— No Override —</option>
                <?php foreach ($themes as $tid => $tmeta): ?>
                <option value="<?= e($tid) ?>" <?= $u['theme_override'] === $tid ? 'selected' : '' ?>><?= e($tmeta['name'] ?? ucfirst($tid)) ?></option>
                <?php endforeach; ?>
              </select>
              <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <?php if ($overrideUsers): ?>
    <h4 style="margin-top:28px;margin-bottom:12px;font-size:14px;font-weight:600">Users with Active Overrides (<?= count($overrideUsers) ?>)</h4>
    <div class="data-table-wrapper">
      <table class="data-table">
        <thead><tr><th>User</th><th>Role</th><th>Override Theme</th><th>Remove</th></tr></thead>
        <tbody>
        <?php foreach ($overrideUsers as $u): ?>
        <tr>
          <td><strong><?= e($u['username']) ?></strong><br><span style="font-size:11px;color:var(--text-muted)"><?= e($u['email']) ?></span></td>
          <td><?= e($u['role']) ?></td>
          <td><span class="badge badge-admin"><?= e($themes[$u['theme_override']]['name'] ?? $u['theme_override']) ?></span></td>
          <td>
            <form method="POST" style="display:inline">
              <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="set-user-override">
              <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
              <input type="hidden" name="theme" value="">
              <button type="submit" class="btn btn-danger btn-sm" data-confirm="Remove override for <?= e($u['username']) ?>?">Remove</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?>
    <p style="color:var(--text-muted);margin-top:16px;font-size:13px">No active user overrides.</p>
    <?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'settings'): ?>
<div class="card">
  <div class="card-header"><div class="card-title">Theme Settings</div></div>
  <div class="card-body">
    <form method="POST">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="toggle-user-theme">
      <div style="display:flex;justify-content:space-between;align-items:center;padding:16px;background:var(--bg-tertiary);border-radius:10px;border:1px solid var(--border)">
        <div>
          <div style="font-weight:600;margin-bottom:4px">Allow Users to Choose Their Own Dashboard Theme</div>
          <div style="font-size:12px;color:var(--text-muted)">When enabled, affiliates and advertisers can select a preferred dashboard theme from their profile. Role and admin overrides still take priority.</div>
        </div>
        <div style="margin-left:24px;flex-shrink:0">
          <input type="hidden" name="allow" value="0">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
            <div style="position:relative;width:44px;height:24px">
              <input type="checkbox" name="allow" value="1" <?= $allowUserTheme==='1'?'checked':'' ?>
                onchange="this.previousElementSibling.style.background=this.checked?'var(--purple)':'var(--border)'"
                style="opacity:0;position:absolute;width:0;height:0">
              <div id="toggleBg" style="position:absolute;inset:0;border-radius:12px;background:<?= $allowUserTheme==='1'?'var(--purple)':'var(--border)' ?>;transition:.2s;cursor:pointer" onclick="var cb=this.nextElementSibling;cb.checked=!cb.checked;this.style.background=cb.checked?'var(--purple)':'var(--border)'"></div>
              <div style="position:absolute;top:3px;left:<?= $allowUserTheme==='1'?'23':'3' ?>px;width:18px;height:18px;background:#fff;border-radius:50%;transition:.2s;pointer-events:none" id="toggleKnob"></div>
            </div>
            <span style="font-size:13px;font-weight:600;color:var(--text-secondary)"><?= $allowUserTheme==='1'?'Enabled':'Disabled' ?></span>
          </label>
        </div>
      </div>
      <button type="submit" class="btn btn-primary" style="margin-top:16px">Save Settings</button>
    </form>
  </div>
</div>

<div class="card" style="margin-top:20px">
  <div class="card-header"><div class="card-title">Available Themes Summary</div></div>
  <div class="card-body">
    <div class="data-table-wrapper">
      <table class="data-table">
        <thead><tr><th>ID</th><th>Name</th><th>Accent</th><th>Description</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($themes as $tid => $tmeta): ?>
        <tr>
          <td><code><?= e($tid) ?></code></td>
          <td><strong><?= e($tmeta['name'] ?? ucfirst($tid)) ?></strong></td>
          <td><div style="width:20px;height:20px;border-radius:50%;background:<?= e($tmeta['accent_color'] ?? '#7c3aed') ?>;display:inline-block;vertical-align:middle;margin-right:6px"></div><?= e($tmeta['accent_color'] ?? '—') ?></td>
          <td style="font-size:12px;color:var(--text-muted)"><?= e($tmeta['description'] ?? '') ?></td>
          <td><span class="badge badge-active">Active</span></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
function selectThemeSwatch(el, themeId) {
  document.querySelectorAll('.theme-swatch').forEach(s => {
    s.style.borderColor = 'rgba(255,255,255,.08)';
    s.querySelector('div:last-child').style.opacity = '.3';
  });
  el.style.borderColor = 'var(--purple)';
  el.querySelector('div:last-child').style.opacity = '1';

  document.getElementById('selectedGlobalTheme').value = themeId;

  // Live preview: swap theme CSS
  document.documentElement.setAttribute('data-theme-id', themeId);
  var old = document.getElementById('liveThemeLink');
  if (old) old.remove();
  var link = document.createElement('link');
  link.id = 'liveThemeLink';
  link.rel = 'stylesheet';
  link.href = '/assets/themes/' + encodeURIComponent(themeId) + '/theme.css?v=' + Date.now();
  document.head.appendChild(link);

  // Update label using theme names map
  var names = <?= json_encode(array_map(fn($t) => $t['name'] ?? ucfirst($t['id']), $themes)) ?>;
  var el2 = document.getElementById('selectedThemeName');
  if (el2) el2.textContent = names[themeId] || themeId;
}
</script>
